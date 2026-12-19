<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Maintenance;

use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\RunCommandHandler;
use Itspirit\JobRunnerBundle\JobContext;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Maintenance\TaskInterface;
use Psr\Log\LoggerInterface;

/**
 * Pimcore maintenance task "job_runner":
 *
 * - watchdog: a running run without heartbeat for a while (worker crashed,
 *   container restarted) fails and is reported; its command, if still running
 *   on this host, is stopped;
 * - reports ended runs whose end the worker missed (ADR-0019);
 * - clean-up: ended runs as the job's "cleanup" says (ADR-0014), runs of
 *   jobs that no longer exist after job_runner.keep_days - each with its log
 *   and result files; logs and files whose run is gone; uploads for "file"
 *   parameters after UPLOAD_DAYS. At most MAX_DELETE runs per call, the rest
 *   follows with the next ones.
 *
 * Each part and each run fails on its own (logged) - the others go on.
 */
final class MaintenanceTask implements TaskInterface
{
    /** Missing heartbeats after which a run counts as dead. */
    private const int STALE_AFTER = 5 * RunCommandHandler::HEARTBEAT_INTERVAL;

    /** Uploads for "file" parameters are kept this long (a run uses its file when it runs). */
    public const int UPLOAD_DAYS = 30;

    /** Runs deleted per call at most. */
    public const int MAX_DELETE = 2000;

    public function __construct(
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly RunFiles $files,
        private readonly RunNotifier $notifier,
        private readonly JobDefinitionRepository $definitions,
        private readonly int $keepDays,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function execute(): void
    {
        $this->safely('watchdog', function (): void {
            foreach ($this->runs->stale(time() - self::STALE_AFTER) as $id) {
                $this->safely('watchdog of run '.$id, function () use ($id): void {
                    $this->log->append($id, 'Watchdog: no sign of life from the worker (or never handled) - run failed.', true);
                    if ($this->stopOrphan($id)) {
                        $this->log->append($id, 'Watchdog: the command was still running on this host without its worker - stopped.', true);
                    }
                    $this->runs->markFailed($id, 'No sign of life from the worker (crashed or restarted), or the run was never handled.');
                    $this->notifier->notify($id);
                });
            }
        });
        $this->safely('late reports', function (): void {
            // by the end of the run, not its start: a run of several days is reported like any other (ADR-0026)
            foreach ($this->runs->unreported(time() - RunRepository::REPORT_MAX_AGE) as $id) {
                $this->notifier->notify($id);
            }
            // begun several times and never finished: something in it kills the worker - said once, not tried forever
            foreach ($this->runs->abandonedReports(time() - RunRepository::REPORT_MAX_AGE) as $id) {
                $this->runs->abandonReport($id);
                $missing = implode(', ', $this->runs->get($id)['reportFailed'] ?? []);
                $this->log->append($id, 'The end of this run could not be reported completely'.('' === $missing ? ' (follow-up jobs, loggers)' : ': '.$missing).' - the report failed '.RunRepository::REPORT_ATTEMPTS.' times and is not tried again.', true);
                $this->logger?->error('Job Runner: the end of run {run} could not be reported completely, giving up after {attempts} attempts.', ['run' => $id, 'attempts' => RunRepository::REPORT_ATTEMPTS]);
            }
        });
        $this->safely('clean-up', $this->cleanUp(...));
        $this->safely('uploads', function (): void {
            $this->files->deleteUploadsBefore(time() - self::UPLOAD_DAYS * 86400);
            $this->runs->deleteUploadsBefore(time() - self::UPLOAD_DAYS * 86400);
        });
    }

    private function cleanUp(): void
    {
        $budget = self::MAX_DELETE;
        $definitions = $this->definitions->all();
        foreach ($definitions as $definition) {
            $cleanup = $definition->cleanup;
            if ($cleanup['days'] > 0 && $budget > 0) {
                $budget -= $this->delete($this->runs->cleanupCandidates($definition->id, $cleanup['states'], time() - $cleanup['days'] * 86400, $cleanup['keep'], $budget));
            }
        }
        if ($this->keepDays > 0 && $budget > 0) { // runs of jobs that no longer exist
            $budget -= $this->delete($this->runs->endedOfOtherJobs(array_map(static fn ($definition) => $definition->id, $definitions), time() - $this->keepDays * 86400, $budget));
        }

        // Logs and files of runs deleted otherwise (e.g. by the engine's own clean-up).
        $before = time() - 86400;
        $ids = array_values(array_unique([...$this->log->runIds($before), ...$this->files->runIds($before)]));
        $gone = array_values(array_diff($ids, $this->runs->existing($ids)));
        foreach ($gone as $id) {
            @unlink($this->log->path($id));
            $this->files->delete($id);
        }
    }

    /**
     * Deletes the runs with their log and result files.
     *
     * @param list<int> $ids
     *
     * @return int how many
     */
    private function delete(array $ids): int
    {
        $this->runs->deleteMany($ids);
        foreach ($ids as $id) {
            @unlink($this->log->path($id));
            $this->files->delete($id);
        }

        return \count($ids);
    }

    /**
     * Stops the command of a dead run if it still runs on this host (its
     * worker was killed): only the process that carries the run's id in its
     * environment - a process id may have been given to another process.
     */
    private function stopOrphan(int $id): bool
    {
        $context = $this->runs->context($id) ?? [];
        $pid = (int) ($context['pid'] ?? 0);
        if ($pid <= 0 || ($context['host'] ?? null) !== gethostname() || !\function_exists('posix_kill')) {
            return false;
        }
        $environment = @file_get_contents('/proc/'.$pid.'/environ');
        if (false === $environment || !\in_array(JobContext::RUN_ID_VARIABLE.'='.$id, explode("\0", $environment), true)) {
            return false;
        }

        return posix_kill($pid, \SIGTERM);
    }

    private function safely(string $what, callable $part): void
    {
        try {
            $part();
        } catch (\Throwable $e) {
            $this->logger?->error('Job Runner maintenance: {what} failed: {error}', ['what' => $what, 'error' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
