<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\JobContext;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Handler\AbstractAutomationActionHandler;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Model\Element\Service;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs a step of a job class inside the worker (ADR-0008): for each element
 * (one message per element, any worker) or once. An element that fails
 * becomes a warning and the others go on (run "finished with errors"); a step
 * run once that fails fails the run.
 */
#[AsMessageHandler]
final class RunJobStepHandler extends AbstractAutomationActionHandler
{
    public function __construct(
        private readonly CommandCatalog $catalog,
        private readonly JobContext $context,
        private readonly RunLog $log,
        private readonly RunRepository $runs,
    ) {
        parent::__construct();
    }

    public function __invoke(RunJobStepMessage $message): void
    {
        $runId = $message->getJobRunId();
        if (JobRunStates::RUNNING !== $this->jobRunRepository->getJobRunById($runId, true)->getState()) {
            return;
        }
        $timeout = 60 * (int) ($this->getEnvironmentVariables($message)['timeout'] ?? 0);
        if ($timeout > 0 && time() - (int) ($this->runs->get($runId)['created'] ?? time()) > $timeout) {
            $this->log->append($runId, \sprintf('Timeout after %d minutes - remaining steps skipped.', $timeout / 60), true);
            $this->runs->markFailed($runId, \sprintf('Timeout after %d minutes.', $timeout / 60));

            return;
        }
        $this->runs->handling($runId, 1);
        try {
            $config = $this->getCurrentJobStepConfig($message);
            $job = $this->catalog->job($config['job']) ?? throw new \RuntimeException(\sprintf('Job class "%s" does not exist (anymore).', $config['job']));
            $context = $this->context->forRun($runId, $config['values']);
            $method = $config['method'];

            if (!$config['forEachElement']) {
                $this->log->append($runId, \sprintf('Step %s', $method));
                try {
                    $job->{$method}($context);
                } catch (\Throwable $e) {
                    $this->log->append($runId, \sprintf('Step %s failed: %s', $method, $e->getMessage()), true);

                    throw $e;
                } finally {
                    $context->advance();
                    $context->flush();
                }

                return;
            }

            $descriptor = $message->getElement();
            if (null === $descriptor) {
                return; // no elements
            }
            $element = Service::getElementById($descriptor->getType(), $descriptor->getId());
            try {
                if (null === $element) {
                    throw new \RuntimeException('it no longer exists');
                }
                $job->{$method}($element, $context);
            } catch (\Throwable $e) {
                $context->warning(\sprintf('%s %s: %s', $descriptor->getType(), $element?->getRealFullPath() ?? $descriptor->getId(), $e->getMessage()));
            } finally {
                $context->advance();
                $context->flush();
            }
        } finally {
            $this->runs->handling($runId, -1);
        }
    }

    protected function configureStep(): void
    {
        $this->stepConfiguration->setRequired(['job', 'method', 'forEachElement', 'values']);
        $this->stepConfiguration->setAllowedTypes('job', 'string');
        $this->stepConfiguration->setAllowedTypes('method', 'string');
        $this->stepConfiguration->setAllowedTypes('forEachElement', 'bool');
        $this->stepConfiguration->setAllowedTypes('values', 'array');
    }
}
