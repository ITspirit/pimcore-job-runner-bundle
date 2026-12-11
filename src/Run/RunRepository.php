<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

use Doctrine\DBAL\Connection;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Pimcore\Model\User;

/**
 * Read access to the runs of the Job Runner: Generic Execution Engine runs
 * with execution context job_runner.
 */
final class RunRepository
{
    private const string TABLE = 'generic_execution_engine_job_run';

    /**
     * What a run's row is read with: not the serialized job (with all
     * selected elements) nor the engine's log, the context without the ids
     * of a listing selection (their number only) - and no column the engine
     * added later (jobName), the name is in the context.
     */
    private const string COLUMNS = "id, state, ownerId, creationDate, modificationDate, JSON_REMOVE(COALESCE(context, '{}'), '$.selection') AS context, JSON_LENGTH(context, '$.selection') AS selectionCount";

    /** Runs not handled by a worker for this long (queued, between steps) count as lost. */
    public const int LOST_AFTER = 86400;

    public function __construct(private readonly Connection $db)
    {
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
        $rows = $this->db->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM '.self::TABLE.$where.' ORDER BY id DESC LIMIT '.max(1, min($limit, 1000)).' OFFSET '.max(0, $offset), $params);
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

        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.self::TABLE.$where, $params);
    }

    /**
     * @param array{owner: int, definitions: list<string>}|null $visibleTo
     *
     * @return array{string, list<mixed>}
     */
    private function where(?string $definitionId, ?array $visibleTo): array
    {
        $sql = ' WHERE executionContext = ?';
        $params = [JobStarter::EXECUTION_CONTEXT];
        if (null !== $visibleTo) {
            $definitions = $visibleTo['definitions'] ?: [''];
            $sql .= ' AND (ownerId = ? OR JSON_UNQUOTE(JSON_EXTRACT(context, \'$.definition\')) IN ('.implode(', ', array_fill(0, \count($definitions), '?')).'))';
            $params = [...$params, $visibleTo['owner'], ...$definitions];
        }
        if (null !== $definitionId) {
            $sql .= ' AND JSON_UNQUOTE(JSON_EXTRACT(context, \'$.definition\')) = ?';
            $params[] = $definitionId;
        }

        return [$sql, $params];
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
                $context['progress'] = [
                    'total' => $total ?? (int) ($context['progress']['total'] ?? 0),
                    'done' => (null === $total ? (int) ($context['progress']['done'] ?? 0) : 0) + $advance,
                ];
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
            'SELECT COUNT(*) FROM '.self::TABLE." WHERE executionContext = ? AND state IN ('running', 'not_started') AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.definition')) = ?",
            [JobStarter::EXECUTION_CONTEXT, $definitionId],
        );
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
     * Whether the end of the run still has to be reported - true only once
     * per run, whoever asks (worker, watchdog).
     */
    public function claimNotification(int $id): bool
    {
        return $this->db->executeStatement(
            'UPDATE '.self::TABLE." SET context = JSON_SET(COALESCE(context, '{}'), '$.notified', true) WHERE id = ? AND state NOT IN ('running', 'not_started') AND JSON_EXTRACT(context, '$.notified') IS NULL",
            [$id],
        ) > 0;
    }

    /**
     * Ended runs of the definition (null = of all) in the states (none =
     * all), last changed before $before.
     *
     * @param list<string> $states
     *
     * @return list<int>
     */
    public function ended(?string $definitionId, array $states = [], int $before = \PHP_INT_MAX): array
    {
        return array_values(array_map(
            static fn (array $run) => $run['id'],
            array_filter($this->endedRuns(), static fn (array $run) => (null === $definitionId || $run['definition'] === $definitionId)
                && $run['modified'] < $before && ([] === $states || \in_array($run['state'], $states, true))),
        ));
    }

    /**
     * All ended runs, newest first, in one query (clean-up).
     *
     * @return list<array{id: int, state: string, modified: int, definition: string}>
     */
    public function endedRuns(): array
    {
        return array_map(static fn (array $row) => ['id' => (int) $row['id'], 'state' => (string) $row['state'], 'modified' => (int) $row['modificationDate'], 'definition' => (string) $row['definition']], $this->db->fetchAllAssociative(
            "SELECT id, state, modificationDate, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(context, '$.definition')), '') AS definition FROM ".self::TABLE." WHERE executionContext = ? AND state NOT IN ('running', 'not_started') ORDER BY id DESC",
            [JobStarter::EXECUTION_CONTEXT],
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
        $this->db->delete('generic_execution_engine_error_log', ['jobRunId' => $id]);
        $this->db->delete(self::TABLE, ['id' => $id, 'executionContext' => JobStarter::EXECUTION_CONTEXT]);
    }

    /** @return array<string, mixed>|null */
    public function get(int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT '.self::COLUMNS.' FROM '.self::TABLE.' WHERE id = ? AND executionContext = ?', [$id, JobStarter::EXECUTION_CONTEXT]);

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
            'command' => trim(($context['command'] ?? '').' '.implode(' ', $context['arguments'] ?? [])),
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
            'input' => isset($context['input']) ? ['id' => $context['input']['id'], 'path' => $context['input']['path'], 'class' => $context['input']['class']] : null,
            'ownerId' => null === $row['ownerId'] ? null : (int) $row['ownerId'],
            'owner' => $owner?->getName(),
            'created' => (int) $row['creationDate'],
            'modified' => (int) $row['modificationDate'],
        ];
    }
}
