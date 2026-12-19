<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

use Doctrine\DBAL\Connection;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Pimcore\Model\User;

/**
 * Read access to the runs of the Job Runner: Generic Execution Engine runs
 * with execution context job_runner. Lists, counts and clean-up go through
 * the bundle's own index table job_runner_run (definition, owner, creation,
 * chain - ADR-0019): the engine's table has the definition only inside its
 * JSON context, which no index can cover.
 */
final class RunRepository
{
    private const string TABLE = 'generic_execution_engine_job_run';

    /** One row per run, removed with the run (foreign key, ON DELETE CASCADE). */
    public const string INDEX_TABLE = 'job_runner_run';

    /** States of runs that have not ended. */
    private const string ACTIVE_STATES = "('running', 'not_started')";

    /** Rows deleted per statement. */
    private const int DELETE_CHUNK = 500;

    /**
     * What a run's row is read with: not the serialized job (with all
     * selected elements) nor the engine's log, the context without the ids
     * of a listing selection (their number only) - and no column the engine
     * added later (jobName), the name is in the context.
     */
    private const string COLUMNS = "r.id, r.state, r.ownerId, r.creationDate, r.modificationDate, JSON_REMOVE(COALESCE(r.context, '{}'), '$.selection') AS context, JSON_LENGTH(r.context, '$.selection') AS selectionCount";

    /** Runs not handled by a worker for this long (queued, between steps) count as lost. */
    public const int LOST_AFTER = 86400;

    /** Uploads for file parameters: who uploaded how much when (quota, ADR-0023). */
    public const string UPLOAD_TABLE = 'job_runner_upload';

    /** A report of a run's end that was begun but not finished is taken up again after this many seconds (ADR-0023). */
    public const int REPORT_RETRY_AFTER = 600;

    /** ... at most this often: a report that kills its worker every time must not do so forever. */
    public const int REPORT_ATTEMPTS = 3;

    /** Reports are taken up again for runs that ended (were last changed) within this time - whenever they started. */
    public const int REPORT_MAX_AGE = 30 * 86400;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Creates the index table and fills it from the existing runs (installer
     * and migration; may run again).
     */
    public static function createIndexTable(Connection $db): void
    {
        foreach (self::indexTableSql() as $sql) {
            $db->executeStatement($sql);
        }
        foreach ([...self::upgradeSql($db), ...self::backfillSql()] as $sql) {
            $db->executeStatement($sql);
        }
    }

    /**
     * What an index table of the first version (ADR-0019) lacks: the previous
     * run of a follow-up job and the state of the report of the run's end
     * (ADR-0023) - with what the existing runs say about both. Nothing for a
     * table that has them.
     *
     * @return list<string>
     */
    public static function upgradeSql(Connection $db): array
    {
        // no table yet: indexTableSql() creates it complete
        if ([] === $db->fetchAllAssociative("SHOW TABLES LIKE '".self::INDEX_TABLE."'") || [] !== $db->fetchAllAssociative('SHOW COLUMNS FROM '.self::INDEX_TABLE." LIKE 'reportDone'")) {
            return [];
        }

        return [
            'ALTER TABLE '.self::INDEX_TABLE.'
                ADD previous INT UNSIGNED NULL,
                ADD reportClaimed INT NULL,
                ADD reportDone INT NULL,
                ADD reportAttempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                ADD reportParts VARCHAR(2000) NOT NULL DEFAULT \'\',
                ADD KEY previous (previous, definition),
                ADD KEY report (reportDone, created)',
            'UPDATE '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id
                SET j.previous = CAST(JSON_EXTRACT(r.context, \'$.previous\') AS UNSIGNED),
                    j.reportDone = IF(r.state NOT IN '.self::ACTIVE_STATES.' AND (JSON_EXTRACT(r.context, \'$.notified\') IS NOT NULL OR r.modificationDate < UNIX_TIMESTAMP() - 86400), r.modificationDate, NULL)',
        ];
    }

    /** @return list<string> */
    public static function indexTableSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS '.self::INDEX_TABLE.' (
                id INT UNSIGNED NOT NULL,
                definition VARCHAR(190) NOT NULL DEFAULT \'\',
                ownerId INT NULL,
                created INT NOT NULL DEFAULT 0,
                chain INT UNSIGNED NULL,
                previous INT UNSIGNED NULL,
                reportClaimed INT NULL,
                reportDone INT NULL,
                reportAttempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                reportParts VARCHAR(2000) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY definition_id (definition, id),
                KEY owner_id (ownerId, id),
                KEY created (created),
                KEY chain (chain),
                KEY previous (previous, definition),
                KEY report (reportDone, created),
                CONSTRAINT fk_'.self::INDEX_TABLE.'_id FOREIGN KEY (id) REFERENCES '.self::TABLE.' (id) ON DELETE CASCADE
            ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS '.self::UPLOAD_TABLE.' (
                token VARCHAR(190) NOT NULL,
                ownerId INT NOT NULL,
                size BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created INT NOT NULL,
                PRIMARY KEY (token),
                KEY owner_created (ownerId, created),
                KEY created (created)
            ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * Rows for the runs that have none - after the table has all its columns.
     *
     * @return list<string>
     */
    public static function backfillSql(): array
    {
        return [
            // Runs that were reported or ended more than a day ago count as reported: the report looks for
            // open ones whatever their age (ADR-0026), and an installation must not report its history.
            'INSERT IGNORE INTO '.self::INDEX_TABLE.' (id, definition, ownerId, created, chain, reportDone)
                SELECT id, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(context, \'$.definition\')), \'\'), ownerId, creationDate, CAST(JSON_EXTRACT(context, \'$.chain\') AS UNSIGNED),
                    IF(state NOT IN '.self::ACTIVE_STATES.' AND (JSON_EXTRACT(context, \'$.notified\') IS NOT NULL OR modificationDate < UNIX_TIMESTAMP() - 86400), modificationDate, NULL)
                FROM '.self::TABLE.' WHERE executionContext = \''.JobStarter::EXECUTION_CONTEXT.'\'',
        ];
    }

    /**
     * Index row of a new run - written by the starter under its lock, before
     * the limit of the next start is counted.
     */
    public function register(int $id, string $definitionId, int $ownerId, int $created, ?int $chain, ?int $previous = null): void
    {
        // "on duplicate": a fast worker may have ended the run and asked for its report already (claimReport())
        $this->db->executeStatement(
            'INSERT INTO '.self::INDEX_TABLE.' (id, definition, ownerId, created, chain, previous) VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE definition = VALUES(definition), ownerId = VALUES(ownerId), chain = VALUES(chain), previous = VALUES(previous)',
            [$id, $definitionId, $ownerId, $created, $chain, $previous],
        );
    }

    /**
     * Whether the run already started the job as a follow-up job - a report
     * taken up again must not start it twice.
     *
     * The index row says so. A starter that died between creating the run and
     * writing that row left none: then the run itself says it - the engine
     * stores "previous" and "definition" with it in the statement that creates
     * it (the job's environment data). Such a run gets its row here (ADR-0026).
     */
    public function followUpStarted(int $previous, string $definitionId): bool
    {
        if (false !== $this->db->fetchOne('SELECT 1 FROM '.self::INDEX_TABLE.' WHERE previous = ? AND definition = ? LIMIT 1', [$previous, $definitionId])) {
            return true;
        }
        // only runs created after $previous whose row is missing or does not know its previous run
        $unregistered = $this->db->fetchOne(
            'SELECT r.id FROM '.self::TABLE.' r LEFT JOIN '.self::INDEX_TABLE.' j ON j.id = r.id
                WHERE r.id > ? AND r.executionContext = ? AND (j.id IS NULL OR j.previous IS NULL) AND JSON_VALID(r.serializedJob)
                    AND CAST(JSON_EXTRACT(r.serializedJob, \'$.environmentData.previous\') AS UNSIGNED) = ?
                    AND JSON_UNQUOTE(JSON_EXTRACT(r.serializedJob, \'$.environmentData.definition\')) = ?
                ORDER BY r.id LIMIT 1',
            [$previous, JobStarter::EXECUTION_CONTEXT, $previous, $definitionId],
        );
        if (false === $unregistered) {
            return false;
        }
        $this->db->executeStatement(
            'INSERT INTO '.self::INDEX_TABLE.' (id, definition, ownerId, created, chain, previous)
                SELECT id, ?, ownerId, creationDate, CAST(JSON_EXTRACT(serializedJob, \'$.environmentData.chain\') AS UNSIGNED), ? FROM '.self::TABLE.' WHERE id = ?
                ON DUPLICATE KEY UPDATE definition = VALUES(definition), chain = VALUES(chain), previous = VALUES(previous)',
            [$definitionId, $previous, (int) $unregistered],
        );

        return true;
    }

    /**
     * @param array{owner: int, definitions: list<string>}|null $visibleTo only runs of the owner or of these
     *                                                                      definitions (null = all)
     *
     * @return list<array<string, mixed>> newest first
     */
    public function list(?string $definitionId = null, int $limit = 100, ?array $visibleTo = null, int $offset = 0): array
    {
        [$where, $params] = $this->where($definitionId, $visibleTo);
        $rows = $this->db->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id'.$where.' ORDER BY j.id DESC LIMIT '.max(1, min($limit, 1000)).' OFFSET '.max(0, $offset), $params);

        return $this->withErrors($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withErrors(array $rows): array
    {
        $errors = $this->errors(array_map(static fn (array $row) => (int) $row['id'], $rows));

        return array_map(fn (array $row) => $this->toArray($row, $errors[(int) $row['id']] ?? null), $rows);
    }

    /**
     * Number of runs list() pages through.
     *
     * @param array{owner: int, definitions: list<string>}|null $visibleTo
     */
    public function count(?string $definitionId = null, ?array $visibleTo = null): int
    {
        [$where, $params] = $this->where($definitionId, $visibleTo);

        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.self::INDEX_TABLE.' j'.$where, $params);
    }

    /**
     * Running and queued runs (newest first) and their numbers by state.
     *
     * @param array{owner: int, definitions: list<string>}|null $visibleTo
     *
     * @return array{runs: list<array<string, mixed>>, running: int, queued: int}
     */
    public function active(int $limit, ?array $visibleTo = null): array
    {
        [$where, $params] = $this->where(null, $visibleTo);
        $where .= ('' === $where ? ' WHERE' : ' AND').' r.state IN '.self::ACTIVE_STATES;
        $counts = $this->db->fetchAllKeyValue('SELECT r.state, COUNT(*) FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id'.$where.' GROUP BY r.state', $params);
        $rows = $this->db->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id'.$where.' ORDER BY j.id DESC LIMIT '.max(1, $limit), $params);

        return ['runs' => $this->withErrors($rows), 'running' => (int) ($counts['running'] ?? 0), 'queued' => (int) ($counts['not_started'] ?? 0)];
    }

    /**
     * Runs created since $since that ended with errors (failed, finished with
     * errors), newest first, and their number.
     *
     * @param array{owner: int, definitions: list<string>}|null $visibleTo
     *
     * @return array{runs: list<array<string, mixed>>, count: int}
     */
    public function failedSince(int $since, int $limit, ?array $visibleTo = null): array
    {
        [$where, $params] = $this->where(null, $visibleTo);
        $where .= ('' === $where ? ' WHERE' : ' AND')." j.created >= ? AND r.state IN ('failed', 'finished_with_errors')";
        $params[] = $since;
        $count = (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id'.$where, $params);
        $rows = $this->db->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id'.$where.' ORDER BY j.id DESC LIMIT '.max(1, $limit), $params);

        return ['runs' => $this->withErrors($rows), 'count' => $count];
    }

    /**
     * @param array{owner: int, definitions: list<string>}|null $visibleTo
     *
     * @return array{string, list<mixed>}
     */
    private function where(?string $definitionId, ?array $visibleTo): array
    {
        $conditions = [];
        $params = [];
        if (null !== $visibleTo) {
            $definitions = $visibleTo['definitions'] ?: [''];
            $conditions[] = '(j.ownerId = ? OR j.definition IN ('.implode(', ', array_fill(0, \count($definitions), '?')).'))';
            $params = [$visibleTo['owner'], ...$definitions];
        }
        if (null !== $definitionId) {
            $conditions[] = 'j.definition = ?';
            $params[] = $definitionId;
        }

        return [[] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions), $params];
    }

    /**
     * Context the run was started with (definition, values, input snapshot,
     * command line, ...).
     *
     * @return array<string, mixed>|null
     */
    public function context(int $id): ?array
    {
        $context = $this->db->fetchOne('SELECT context FROM '.self::TABLE.' WHERE id = ? AND executionContext = ?', [$id, JobStarter::EXECUTION_CONTEXT]);

        return false === $context ? null : (json_decode((string) $context, true) ?: []);
    }

    /**
     * Sets keys of the run's context in one statement (JSON merge patch, null
     * removes a key) - starter, handler and the command's JobContext write
     * concurrently, each its own keys.
     *
     * @param array<string, mixed> $values
     */
    public function mergeContext(int $id, array $values): void
    {
        $this->db->executeStatement(
            'UPDATE '.self::TABLE." SET context = JSON_MERGE_PATCH(COALESCE(context, '{}'), ?) WHERE id = ?",
            [json_encode($values, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION), $id],
        );
    }

    /**
     * What a JobContext reports, added to the stored values under a row lock -
     * several workers report on the same run at the same time: a new total
     * resets the progress, advance adds to it, warnings and artifacts are
     * appended (warnings kept up to $maxWarnings), the message and the
     * heartbeat are replaced. (Read and written in PHP: MySQL and MariaDB
     * differ in their JSON functions.)
     *
     * @param list<string>               $warnings
     * @param list<array<string, mixed>> $artifacts
     */
    public function report(int $id, ?int $total, int $advance, ?string $message, array $warnings, array $artifacts, int $maxWarnings): void
    {
        $this->db->transactional(function () use ($id, $total, $advance, $message, $warnings, $artifacts, $maxWarnings): void {
            $stored = $this->db->fetchOne('SELECT context FROM '.self::TABLE.' WHERE id = ? FOR UPDATE', [$id]);
            if (false === $stored) {
                return;
            }
            $context = json_decode((string) $stored, true) ?: [];
            if (null !== $total || $advance > 0) {
                $newTotal = $total ?? (int) ($context['progress']['total'] ?? 0);
                $done = (null === $total ? (int) ($context['progress']['done'] ?? 0) : 0) + $advance;
                // a late report of a worker after the run was completed (completeProgress()) does not go beyond the total
                $context['progress'] = ['total' => $newTotal, 'done' => $newTotal > 0 ? min($newTotal, $done) : $done];
            }
            if (null !== $message) {
                $context['message'] = $message;
            }
            if ([] !== $warnings) {
                $context['warningCount'] = (int) ($context['warningCount'] ?? 0) + \count($warnings);
                $context['warnings'] = \array_slice([...($context['warnings'] ?? []), ...$warnings], 0, $maxWarnings);
            }
            if ([] !== $artifacts) {
                $context['artifacts'] = [...($context['artifacts'] ?? []), ...$artifacts];
            }
            $context['heartbeat'] = time();
            $this->db->executeStatement('UPDATE '.self::TABLE.' SET context = ? WHERE id = ?', [json_encode($context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION), $id]);
        });
    }

    /**
     * A worker starts (+1) or ends (-1) handling a message of the run. Only
     * while one is at it the heartbeat must go on (watchdog); $quietFor
     * moves the heartbeat ahead for a handler that cannot report meanwhile
     * (e.g. a webhook waiting for its answer).
     */
    public function handling(int $id, int $delta, int $quietFor = 0): void
    {
        $this->db->executeStatement(
            'UPDATE '.self::TABLE." SET context = JSON_SET(COALESCE(context, '{}'), '$.handling', GREATEST(0, CAST(COALESCE(JSON_EXTRACT(context, '$.handling'), 0) AS SIGNED) + CAST(? AS SIGNED))".($delta > 0 ? ", '$.heartbeat', CAST(? AS SIGNED)" : '').') WHERE id = ?',
            $delta > 0 ? [$delta, time() + $quietFor, $id] : [$delta, $id],
        );
    }

    /** A finished run whose command reported warnings: finished_with_errors. */
    public function markFinishedWithErrors(int $id): void
    {
        $this->db->executeStatement('UPDATE '.self::TABLE." SET state = 'finished_with_errors' WHERE id = ? AND state = 'finished'", [$id]);
    }

    /** Runs of the definition that have not ended yet (queued or running). */
    public function activeCount(string $definitionId): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id WHERE j.definition = ? AND r.state IN '.self::ACTIVE_STATES,
            [$definitionId],
        );
    }

    /** State of the run (null if it does not exist) - a cheap read for handlers and cancel checks. */
    public function state(int $id): ?string
    {
        $state = $this->db->fetchOne('SELECT state FROM '.self::TABLE.' WHERE id = ?', [$id]);

        return false === $state ? null : (string) $state;
    }

    /** Creation time of the run (Unix timestamp), null if it does not exist. */
    public function created(int $id): ?int
    {
        $created = $this->db->fetchOne('SELECT creationDate FROM '.self::TABLE.' WHERE id = ?', [$id]);

        return false === $created ? null : (int) $created;
    }

    /** Number of warnings the run reported. */
    public function warningCount(int $id): int
    {
        return (int) $this->db->fetchOne("SELECT CAST(COALESCE(JSON_EXTRACT(context, '$.warningCount'), 0) AS SIGNED) FROM ".self::TABLE.' WHERE id = ?', [$id]);
    }

    /**
     * A run that finished: its progress complete (job class steps on several
     * workers report their last steps with a delay, ADR-0019).
     */
    public function completeProgress(int $id): void
    {
        $this->db->executeStatement(
            'UPDATE '.self::TABLE." SET context = JSON_SET(context, '$.progress.done', JSON_EXTRACT(context, '$.progress.total')) WHERE id = ? AND state IN ('finished', 'finished_with_errors') AND JSON_EXTRACT(context, '$.progress.total') IS NOT NULL",
            [$id],
        );
    }

    /** Runs of the chain that begins with run $root (follow-up jobs, ADR-0019). */
    public function chainCount(int $root): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.self::INDEX_TABLE.' WHERE chain = ?', [$root]);
    }

    /**
     * Runs that ended since $since - whenever they were started - whose end
     * was not reported completely, and that have not changed for $quietFor
     * seconds (a worker may still be at it) - reported by the maintenance task.
     *
     * @return list<int>
     */
    public function unreported(int $since, int $quietFor = 300): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT j.id FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id
                WHERE j.reportDone IS NULL AND j.reportAttempts < ? AND (j.reportClaimed IS NULL OR j.reportClaimed < ?)
                    AND r.state NOT IN '.self::ACTIVE_STATES.' AND r.modificationDate >= ? AND r.modificationDate < ? ORDER BY j.id LIMIT 500',
            [self::REPORT_ATTEMPTS, time() - self::REPORT_RETRY_AFTER, $since, time() - $quietFor],
        ));
    }

    /**
     * Runs whose report was begun REPORT_ATTEMPTS times and never finished -
     * given up; the maintenance task says so once.
     *
     * @return list<int>
     */
    public function abandonedReports(int $since): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT j.id FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id
                WHERE j.reportDone IS NULL AND j.reportAttempts >= ? AND j.reportClaimed < ? AND r.modificationDate >= ? ORDER BY j.id LIMIT 100',
            [self::REPORT_ATTEMPTS, time() - self::REPORT_RETRY_AFTER, $since],
        ));
    }

    /**
     * Running runs that are dead: a worker is handling them but gave no sign
     * of life since $before (crashed, container restarted), or none has
     * handled them for LOST_AFTER (message lost). Runs waiting in the queue or
     * between steps of a job class are not dead.
     *
     * @return list<int>
     */
    public function stale(int $before): array
    {
        $handling = "CAST(COALESCE(JSON_EXTRACT(context, '$.handling'), 0) AS SIGNED)";
        $heartbeat = "CAST(COALESCE(JSON_EXTRACT(context, '$.heartbeat'), 0) AS SIGNED)";

        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT id FROM '.self::TABLE." WHERE executionContext = ? AND state = 'running' AND (($handling > 0 AND $heartbeat < ?) OR ($handling = 0 AND GREATEST(modificationDate, $heartbeat) < ?))",
            [JobStarter::EXECUTION_CONTEXT, $before, time() - self::LOST_AFTER],
        ));
    }

    /** Fails a running run with $message as its error (shown like the engine's errors). */
    public function markFailed(int $id, string $message): void
    {
        if ($this->db->executeStatement('UPDATE '.self::TABLE." SET state = 'failed', modificationDate = ? WHERE id = ? AND state = 'running'", [time(), $id]) > 0) {
            $this->db->insert('generic_execution_engine_error_log', ['jobRunId' => $id, 'stepNumber' => 0, 'errorMessage' => $message]);
        }
    }

    /**
     * Takes the report of the run's end, whoever asks (worker, watchdog,
     * maintenance): null if the run has not ended, the report is complete or
     * someone else is at it; otherwise the parts already done - empty the
     * first time. A report that was begun and not finished (the worker died)
     * can be taken again after REPORT_RETRY_AFTER, REPORT_ATTEMPTS times in
     * all (ADR-0023).
     *
     * @return list<string>|null
     */
    public function claimReport(int $id): ?array
    {
        // A run that ended before its starter registered it has no row yet.
        $this->db->executeStatement(
            'INSERT IGNORE INTO '.self::INDEX_TABLE.' (id, definition, ownerId, created)
                SELECT id, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(context, \'$.definition\')), \'\'), ownerId, creationDate FROM '.self::TABLE.' WHERE id = ? AND executionContext = ?',
            [$id, JobStarter::EXECUTION_CONTEXT],
        );
        $now = time();
        $claimed = $this->db->executeStatement(
            'UPDATE '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id SET j.reportClaimed = ?, j.reportAttempts = j.reportAttempts + 1
                WHERE j.id = ? AND j.reportDone IS NULL AND j.reportAttempts < ? AND (j.reportClaimed IS NULL OR j.reportClaimed < ?) AND r.state NOT IN '.self::ACTIVE_STATES,
            [$now, $id, self::REPORT_ATTEMPTS, $now - self::REPORT_RETRY_AFTER],
        );
        if (0 === $claimed) {
            return null;
        }

        return array_values(array_filter(explode(',', (string) $this->db->fetchOne('SELECT reportParts FROM '.self::INDEX_TABLE.' WHERE id = ?', [$id]))));
    }

    /** A part of the report (Studio message, follow-up jobs, a logger) was done - it is not repeated if the report is taken up again. */
    public function reportPartDone(int $id, string $part): void
    {
        $this->db->executeStatement('UPDATE '.self::INDEX_TABLE." SET reportParts = CONCAT(reportParts, ?, ',') WHERE id = ?", [$part, $id]);
    }

    /** The report of the run's end is complete. */
    public function reportDone(int $id): void
    {
        $this->db->executeStatement('UPDATE '.self::INDEX_TABLE.' SET reportDone = ? WHERE id = ?', [time(), $id]);
    }

    /** Stops further attempts to report the run (given up, said once). */
    public function abandonReport(int $id): void
    {
        $this->db->executeStatement('UPDATE '.self::INDEX_TABLE.' SET reportDone = 0 WHERE id = ?', [$id]);
    }

    /**
     * Notes an upload (quota per user and in all, ADR-0023).
     */
    public function addUpload(string $token, int $ownerId, int $size): void
    {
        $this->db->executeStatement('INSERT INTO '.self::UPLOAD_TABLE.' (token, ownerId, size, created) VALUES (?, ?, ?, ?)', [$token, $ownerId, $size, time()]);
    }

    /** @return array{count: int, bytes: int} uploads of the user since $since */
    public function uploadsOf(int $ownerId, int $since): array
    {
        $row = $this->db->fetchNumeric('SELECT COUNT(*), COALESCE(SUM(size), 0) FROM '.self::UPLOAD_TABLE.' WHERE ownerId = ? AND created >= ?', [$ownerId, $since]) ?: [0, 0];

        return ['count' => (int) $row[0], 'bytes' => (int) $row[1]];
    }

    /** Bytes of all uploads kept. */
    public function uploadBytes(): int
    {
        return (int) $this->db->fetchOne('SELECT COALESCE(SUM(size), 0) FROM '.self::UPLOAD_TABLE);
    }

    public function deleteUploadsBefore(int $before): void
    {
        $this->db->executeStatement('DELETE FROM '.self::UPLOAD_TABLE.' WHERE created < ?', [$before]);
    }

    /**
     * Ended runs of the definition (null = of all) in the states (none =
     * all), last changed before $before - at most $limit, oldest first.
     *
     * @param list<string> $states
     *
     * @return list<int>
     */
    public function ended(?string $definitionId, array $states = [], int $before = \PHP_INT_MAX, int $limit = 1000): array
    {
        $sql = 'SELECT j.id FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id WHERE r.state NOT IN '.self::ACTIVE_STATES.' AND r.modificationDate < ?';
        $params = [min($before, 2_147_483_647)];
        if (null !== $definitionId) {
            $sql .= ' AND j.definition = ?';
            $params[] = $definitionId;
        }
        if ([] !== $states) {
            $sql .= ' AND r.state IN ('.implode(', ', array_fill(0, \count($states), '?')).')';
            $params = [...$params, ...$states];
        }

        return array_map('intval', $this->db->fetchFirstColumn($sql.' ORDER BY j.id LIMIT '.max(1, $limit), $params));
    }

    /**
     * What the clean-up of a job deletes (ADR-0014): its ended runs except the
     * newest $keep, of the states (none = all), last changed before $before -
     * at most $limit, oldest first.
     *
     * @param list<string> $states
     *
     * @return list<int>
     */
    public function cleanupCandidates(string $definitionId, array $states, int $before, int $keep, int $limit): array
    {
        // The newest $keep ended runs stay, whatever their state and age.
        $sql = 'SELECT t.id FROM (SELECT j.id, r.state, r.modificationDate FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id'
            .' WHERE j.definition = ? AND r.state NOT IN '.self::ACTIVE_STATES.' ORDER BY j.id DESC LIMIT 2147483647 OFFSET '.max(0, $keep).') t WHERE t.modificationDate < ?';
        $params = [$definitionId, $before];
        if ([] !== $states) {
            $sql .= ' AND t.state IN ('.implode(', ', array_fill(0, \count($states), '?')).')';
            $params = [...$params, ...$states];
        }

        return array_map('intval', $this->db->fetchFirstColumn($sql.' ORDER BY t.id LIMIT '.max(1, $limit), $params));
    }

    /**
     * Ended runs of jobs other than $definitionIds (deleted jobs), last
     * changed before $before - at most $limit, oldest first.
     *
     * @param list<string> $definitionIds
     *
     * @return list<int>
     */
    public function endedOfOtherJobs(array $definitionIds, int $before, int $limit): array
    {
        $definitionIds = $definitionIds ?: [''];

        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT j.id FROM '.self::INDEX_TABLE.' j JOIN '.self::TABLE.' r ON r.id = j.id WHERE j.definition NOT IN ('.implode(', ', array_fill(0, \count($definitionIds), '?')).') AND r.state NOT IN '.self::ACTIVE_STATES.' AND r.modificationDate < ? ORDER BY j.id LIMIT '.max(1, $limit),
            [...$definitionIds, $before],
        ));
    }

    /**
     * Which of the run ids exist (any execution context - only to find files of deleted runs).
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function existing(array $ids): array
    {
        $existing = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $existing = [...$existing, ...array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM '.self::TABLE.' WHERE id IN ('.implode(', ', array_fill(0, \count($chunk), '?')).')', $chunk))];
        }

        return $existing;
    }

    public function delete(int $id): void
    {
        $this->deleteMany([$id]);
    }

    /**
     * Deletes the runs (of the Job Runner) with their errors and index rows,
     * a few hundred per statement.
     *
     * @param list<int> $ids
     */
    public function deleteMany(array $ids): void
    {
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $in = implode(', ', array_fill(0, \count($chunk), '?'));
            $this->db->executeStatement('DELETE FROM generic_execution_engine_error_log WHERE jobRunId IN ('.$in.')', $chunk);
            $this->db->executeStatement('DELETE FROM '.self::INDEX_TABLE.' WHERE id IN ('.$in.')', $chunk);
            $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE id IN ('.$in.') AND executionContext = ?', [...$chunk, JobStarter::EXECUTION_CONTEXT]);
        }
    }

    /** @return array<string, mixed>|null */
    public function get(int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT '.self::COLUMNS.' FROM '.self::TABLE.' r WHERE r.id = ? AND r.executionContext = ?', [$id, JobStarter::EXECUTION_CONTEXT]);

        return false === $row ? null : $this->toArray($row, $this->errors([$id])[$id] ?? null);
    }

    /**
     * Last error of each run, without the stack trace the engine adds in dev.
     *
     * @param list<int> $ids
     *
     * @return array<int, string>
     */
    private function errors(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $errors = [];
        foreach ($this->db->fetchAllAssociative('SELECT jobRunId, errorMessage FROM generic_execution_engine_error_log WHERE jobRunId IN ('.implode(', ', array_fill(0, \count($ids), '?')).') ORDER BY id', $ids) as $row) {
            if (null !== $row['errorMessage']) {
                $errors[(int) $row['jobRunId']] = trim(explode(' Stack trace:', (string) $row['errorMessage'])[0]);
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toArray(array $row, ?string $error): array
    {
        $context = json_decode((string) $row['context'], true) ?: [];
        $owner = null === $row['ownerId'] ? null : User::getById((int) $row['ownerId']);

        return [
            'id' => (int) $row['id'],
            'name' => (string) ($context['name'] ?? ''),
            'definition' => $context['definition'] ?? null,
            // the command line - with fixed arguments, only for who defines jobs (controller)
            'command' => trim(($context['command'] ?? '').' '.implode(' ', $context['arguments'] ?? [])),
            'commandName' => (string) ($context['command'] ?? ''),
            'state' => $row['state'],
            'error' => $error,
            'exitCode' => $context['exitCode'] ?? null,
            'values' => $context['values'] ?? [],
            'progress' => $context['progress'] ?? null,
            'message' => $context['message'] ?? null,
            'warnings' => $context['warnings'] ?? [],
            'warningCount' => $context['warningCount'] ?? 0,
            'artifacts' => $context['artifacts'] ?? [],
            'scheduled' => $context['scheduled'] ?? false,
            'element' => $context['element'] ?? null,
            'selection' => null === $row['selectionCount'] ? null : (int) $row['selectionCount'],
            'previous' => $context['previous'] ?? null,
            // parts of the report of its end that failed (ADR-0026), null if none
            'reportFailed' => $context['reportFailed'] ?? null,
            'input' => isset($context['input']) ? ['id' => $context['input']['id'], 'path' => $context['input']['path'], 'class' => $context['input']['class']] : null,
            'ownerId' => null === $row['ownerId'] ? null : (int) $row['ownerId'],
            'owner' => $owner?->getName(),
            'created' => (int) $row['creationDate'],
            'modified' => (int) $row['modificationDate'],
        ];
    }
}
