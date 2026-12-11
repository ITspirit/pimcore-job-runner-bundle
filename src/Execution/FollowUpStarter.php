<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Starts the follow-up jobs of a run that ended (ADR-0009): as its owner, with
 * the values of the run for parameters of the same name if wanted. What
 * happened is written to the ended run's log.
 */
final class FollowUpStarter
{
    /** Chains longer than this stop - a job may follow itself. */
    public const int MAX_DEPTH = 10;

    public function __construct(
        private readonly JobDefinitionRepository $definitions,
        private readonly JobStarter $starter,
        private readonly CommandCatalog $commands,
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @param array<string, mixed> $run RunRepository::get() */
    public function start(array $run): void
    {
        $followUps = $this->definitions->get((string) $run['definition'])?->followUps((string) $run['state']) ?? [];
        if ([] === $followUps) {
            return;
        }
        if ((int) ($this->runs->context($run['id'])['chainDepth'] ?? 0) >= self::MAX_DEPTH) {
            $this->log->append($run['id'], \sprintf('Follow-up jobs not started: chain longer than %d jobs.', self::MAX_DEPTH), true);

            return;
        }
        foreach ($followUps as $followUp) {
            $definition = $this->definitions->get($followUp['job']);
            if (null === $definition) {
                $this->log->append($run['id'], \sprintf('Follow-up job "%s" does not exist.', $followUp['job']), true);
                continue;
            }
            try {
                $values = $followUp['passValues'] ? $this->values($run, $definition->command) : [];
                $id = $this->starter->start($definition, $run['ownerId'] > 0 ? $run['ownerId'] : null, $values, previousRun: $run['id']);
                $this->log->append($run['id'], \sprintf('Follow-up job "%s" started: run %d', $definition->name, $id));
            } catch (InvalidInput $e) {
                // a paused (inactive) follow-up job is intended, not an error of this run
                $inactive = 'job-runner.error.inactive' === $e->getMessage();
                $this->log->append($run['id'], \sprintf('Follow-up job "%s" not started: %s', $definition->name, $e->text($this->translator)), !$inactive);
            } catch (\Throwable $e) {
                $this->log->append($run['id'], \sprintf('Follow-up job "%s" not started: %s', $definition->name, $e->getMessage()), true);
            }
        }
    }

    /**
     * Start form values of the run (or the fields of its input object) the
     * follow-up job has parameters for.
     *
     * @param array<string, mixed> $run
     *
     * @return array<string, mixed>
     */
    private function values(array $run, string $command): array
    {
        $context = $this->runs->context($run['id']) ?? [];
        $values = $context['input']['values'] ?? $context['values'] ?? [];

        return array_intersect_key($values, array_flip(array_column($this->commands->parameters($command), 'name')));
    }
}
