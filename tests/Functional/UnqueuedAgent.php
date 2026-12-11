<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Execution\RunCommandHandler;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Handler\AbstractAutomationActionHandler;
use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Messages\GenericExecutionEngineMessageInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Creates runs like the Generic Execution Engine but does not queue their
 * step: tests run in the dev environment, whose worker would otherwise pick
 * up the test runs. Tests call the handler themselves.
 */
final class UnqueuedAgent implements JobExecutionAgentInterface
{
    public function __construct(private readonly JobRunRepositoryInterface $runs)
    {
    }

    /** The application's JobStarter with this agent (and another catalog). */
    public static function starter(?CommandCatalog $catalog = null): JobStarter
    {
        $container = \Pimcore::getContainer();
        // The engine's repository, as the handler got it injected.
        $jobRuns = (new \ReflectionProperty(AbstractAutomationActionHandler::class, 'jobRunRepository'))->getValue($container->get(RunCommandHandler::class));
        $runs = $container->get(RunRepository::class);
        $commands = $catalog ?? $container->get(CommandCatalog::class);
        \assert($jobRuns instanceof JobRunRepositoryInterface && $runs instanceof RunRepository && $commands instanceof CommandCatalog);

        $files = $container->get(RunFiles::class);
        \assert($files instanceof RunFiles);

        return new JobStarter(new self($jobRuns), $runs, $commands, new LockFactory(new InMemoryStore()), $files);
    }

    /**
     * The application's catalog with shell commands, webhooks and messages
     * as in the configuration (by "<type>:<name>").
     *
     * @param array<string, array<string, mixed>> $actions
     */
    public static function catalog(array $actions): CommandCatalog
    {
        $catalog = \Pimcore::getContainer()->get(CommandCatalog::class);
        $value = static fn (string $property) => (new \ReflectionProperty(CommandCatalog::class, $property))->getValue($catalog);

        return new CommandCatalog($value('kernel'), $value('allowedCommands'), $value('optionProviders'), $value('jobs'), $actions);
    }

    /**
     * A handler created by a test, with the engine's services the container
     * injects by setters.
     *
     * @template T of AbstractAutomationActionHandler
     *
     * @param T $handler
     *
     * @return T
     */
    public static function wire(AbstractAutomationActionHandler $handler): AbstractAutomationActionHandler
    {
        $wired = \Pimcore::getContainer()->get(RunCommandHandler::class);
        foreach ((new \ReflectionClass(AbstractAutomationActionHandler::class))->getProperties() as $property) {
            if (!$property->isStatic() && $property->isInitialized($wired) && 'stepConfiguration' !== $property->getName()) {
                $property->setValue($handler, $property->getValue($wired));
            }
        }

        return $handler;
    }

    public function startJobExecution(Job $job, ?int $ownerId, string $executionContext = 'default'): JobRun
    {
        $run = $this->runs->createFromJob($job, $ownerId);
        $run->setExecutionContext($executionContext);
        $run->setState(JobRunStates::RUNNING);
        $run->setCurrentStep(0);

        return $this->runs->update($run);
    }

    public function continueJobMessageExecution(GenericExecutionEngineMessageInterface $message, ?\Throwable $throwable = null): void
    {
    }

    public function isInteractionAllowed(int $jobRunId, int $ownerId): bool
    {
        return true;
    }

    public function cancelJobRun(int $jobRunId): void
    {
        $run = $this->runs->getJobRunById($jobRunId, true);
        $run->setState(JobRunStates::CANCELLED);
        $this->runs->update($run);
    }

    public function rerunJobRun(int $jobRunId, ?int $ownerId): void
    {
        throw new \LogicException('Not used by the Job Runner');
    }

    public function isRunning(int $jobRunId): bool
    {
        return JobRunStates::RUNNING === $this->runs->getJobRunById($jobRunId, true)->getState();
    }
}
