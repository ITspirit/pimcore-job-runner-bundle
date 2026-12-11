<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Maintenance;

use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\RunCommandHandler;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Maintenance\TaskInterface;

/**
 * Pimcore maintenance task "job_runner":
 *
 * - watchdog: a running run without heartbeat for a while (worker crashed,
 *   container restarted) fails and is reported;
 * - clean-up: ended runs as the job's "cleanup" says (ADR-0014), runs of
 *   jobs that no longer exist after job_runner.keep_days - each with its log
 *   and result files; logs and files whose run is gone; uploads for "file"
 *   parameters after UPLOAD_DAYS.
 */
final class MaintenanceTask implements TaskInterface
{
    /** Missing heartbeats after which a run counts as dead. */
    private const int STALE_AFTER = 5 * RunCommandHandler::HEARTBEAT_INTERVAL;

    /** Uploads for "file" parameters are kept this long (a run uses its file when it runs). */
    public const int UPLOAD_DAYS = 30;

    public function __construct(
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly RunFiles $files,
        private readonly RunNotifier $notifier,
        private readonly JobDefinitionRepository $definitions,
        private readonly int $keepDays,
    ) {
    }

    public function execute(): void
    {
        foreach ($this->runs->stale(time() - self::STALE_AFTER) as $id) {
            $this->log->append($id, 'Watchdog: no sign of life from the worker (or never handled) - run failed.', true);
            $this->runs->markFailed($id, 'No sign of life from the worker (crashed or restarted), or the run was never handled.');
            $this->notifier->notify($id);
        }

        // One query for all ended runs, then per job in PHP.
        $byDefinition = [];
        foreach ($this->runs->endedRuns() as $run) {
            $byDefinition[$run['definition']][] = $run;
        }
        foreach ($this->definitions->all() as $definition) {
            $runs = $byDefinition[$definition->id] ?? [];
            unset($byDefinition[$definition->id]);
            $cleanup = $definition->cleanup;
            if ($cleanup['days'] > 0) {
                $before = time() - $cleanup['days'] * 86400;
                $this->delete(array_column(array_filter(\array_slice($runs, $cleanup['keep']), static fn (array $run) => $run['modified'] < $before && ([] === $cleanup['states'] || \in_array($run['state'], $cleanup['states'], true))), 'id'));
            }
        }
        if ($this->keepDays > 0) { // runs of jobs that no longer exist
            $before = time() - $this->keepDays * 86400;
            $this->delete(array_column(array_filter(array_merge(...array_values($byDefinition)), static fn (array $run) => $run['modified'] < $before), 'id'));
        }

        // Logs and files of runs deleted otherwise (e.g. by the engine's own clean-up).
        $before = time() - 86400;
        $ids = array_values(array_unique([...$this->log->runIds($before), ...$this->files->runIds($before)]));
        $this->delete(array_values(array_diff($ids, $this->runs->existing($ids))));

        $this->files->deleteUploadsBefore(time() - self::UPLOAD_DAYS * 86400);
    }

    /**
     * Deletes the runs with their log and result files.
     *
     * @param list<int> $ids
     */
    private function delete(array $ids): void
    {
        foreach ($ids as $id) {
            $this->runs->delete($id);
            @unlink($this->log->path($id));
            $this->files->delete($id);
        }
    }
}
