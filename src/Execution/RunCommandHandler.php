<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\JobContext;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Handler\AbstractAutomationActionHandler;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the command of a job run as own process (bin/console), writes its
 * output line by line into the run log, and stops it when the run is
 * cancelled or its timeout is reached. A non-zero exit code fails the run
 * (the exception is the message the Generic Execution Engine stores). A
 * heartbeat in the run's context shows the watchdog that the run is alive.
 * If the worker is told to stop (SIGTERM/SIGINT, e.g. on a deployment), the
 * command is stopped and the run fails - Symfony ends a command that gets
 * the signal with exit code 0, which would look like success.
 */
#[AsMessageHandler]
final class RunCommandHandler extends AbstractAutomationActionHandler
{
    /** How often the handler looks whether the run was cancelled (seconds). */
    private const float CANCEL_CHECK_INTERVAL = 2.0;

    /** How often the handler writes its heartbeat (seconds). */
    public const int HEARTBEAT_INTERVAL = 60;

    public function __construct(
        private readonly RunLog $log,
        private readonly RunRepository $runs,
        private readonly CommandCatalog $commands,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    /** The worker got a stop signal: the running command must not end as success. */
    private bool $stopping = false;

    #[AsEventListener(ConsoleEvents::SIGNAL)]
    public function onSignal(ConsoleSignalEvent $event): void
    {
        if (\in_array($event->getHandlingSignal(), [\SIGTERM, \SIGINT, \SIGQUIT], true)) {
            $this->stopping = true;
        }
    }

    public function __invoke(RunCommandMessage $message): void
    {
        $runId = $message->getJobRunId();
        if (!$this->isActive($runId)) {
            return;
        }
        $this->runs->handling($runId, 1);
        try {
            $config = $this->getCurrentJobStepConfig($message);
            // A shell command of the configuration runs as configured (ADR-0009).
            $shell = $this->commands->action($config['command']);
            $commandLine = 'shell' === ($shell['type'] ?? null)
                ? $shell['command']
                : [(new PhpExecutableFinder())->find() ?: 'php', $this->projectDir.'/bin/console', $config['command'], '--no-interaction', ...$config['arguments']];

            $process = new Process($commandLine, $this->projectDir, [JobContext::RUN_ID_VARIABLE => (string) $runId], null, null);
            $process->disableOutput(); // the output goes to the log by the callback, Process must not keep it too
            // Without the arguments: fixed values of the definition are only shown to who defines jobs (ADR-0019);
            // a shell command by its configured name, its command line may hold paths or credentials (ADR-0022).
            $this->log->append($runId, \sprintf('Start: %s', null === $shell ? 'bin/console '.$config['command'] : $config['command']));
            $lines = new LogLines(fn (string $text, bool $error) => $this->log->append($runId, $text, $error));
            $process->start(static fn (string $type, string $output) => $lines->add($output, Process::ERR === $type));
            $this->runs->mergeContext($runId, ['pid' => $process->getPid(), 'host' => gethostname() ?: null, 'heartbeat' => time()]);
            $timeout = 60 * (int) ($this->getEnvironmentVariables($message)['timeout'] ?? 0);

            $started = $lastCheck = $lastHeartbeat = microtime(true);
            while ($process->isRunning()) {
                // short pauses while the command writes (its pipe must not fill up), longer ones while it is quiet
                usleep($lines->received() ? 10_000 : 200_000);
                if ($this->stopping) {
                    $process->stop(10);
                    break;
                }
                if (microtime(true) - $lastCheck < self::CANCEL_CHECK_INTERVAL) {
                    continue;
                }
                $lastCheck = microtime(true);
                if (!$this->isActive($runId)) {
                    $process->stop(10);
                    $lines->flush();
                    $this->log->append($runId, 'Cancelled - process stopped.');

                    return;
                }
                if ($timeout > 0 && $lastCheck - $started > $timeout) {
                    $process->stop(10);
                    $lines->flush();
                    $this->log->append($runId, \sprintf('Timeout after %d minutes - process stopped.', $timeout / 60), true);

                    throw new \RuntimeException(\sprintf('Timeout after %d minutes.', $timeout / 60));
                }
                if ($lastCheck - $lastHeartbeat >= self::HEARTBEAT_INTERVAL) {
                    $lastHeartbeat = $lastCheck;
                    $this->runs->mergeContext($runId, ['heartbeat' => time()]);
                }
            }

            $lines->flush();
            $exitCode = (int) $process->getExitCode();
            $this->log->append($runId, \sprintf('End: exit code %d', $exitCode));
            $this->runs->mergeContext($runId, ['exitCode' => $exitCode]);
            if ($this->stopping) {
                $this->log->append($runId, 'The worker was stopped while the command was running - run failed.', true);

                throw new \RuntimeException('The worker was stopped while the command was running.');
            }
            if (0 !== $exitCode) {
                throw new \RuntimeException(\sprintf('Command failed with exit code %d.', $exitCode));
            }
        } finally {
            $this->runs->handling($runId, -1);
            $this->stopping = false; // a stop signal belongs to the command it arrived during, not to a next one
        }
    }

    protected function configureStep(): void
    {
        $this->stepConfiguration->setRequired(['command', 'arguments']);
        $this->stepConfiguration->setAllowedTypes('command', 'string');
        $this->stepConfiguration->setAllowedTypes('arguments', 'string[]');
    }

    /** @phpstan-impure the state changes while the command runs (cancel) */
    private function isActive(int $runId): bool
    {
        return JobRunStates::RUNNING->value === $this->runs->state($runId);
    }
}
