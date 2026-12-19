<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Model\User;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Starts the follow-up jobs of a run that ended (ADR-0009): as its owner, with
 * the values of the run for parameters of the same name if wanted. What
 * happened is written to the ended run's log. The owner must be allowed to
 * start the follow-up job; a chain stops after MAX_DEPTH jobs in a row and
 * after MAX_CHAIN_RUNS runs in all (ADR-0019).
 */
final class FollowUpStarter
{
    /** Chains longer than this stop - a job may follow itself. */
    public const int MAX_DEPTH = 10;

    /** A chain that started this many runs (a job following several jobs, or itself twice) starts no more. */
    public const int MAX_CHAIN_RUNS = 100;

    public function __construct(
        private readonly JobDefinitionRepository $definitions,
        private readonly JobStarter $starter,
        private readonly CommandCatalog $commands,
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly TranslatorInterface $translator,
        private readonly ?LockFactory $locks = null,
    ) {
    }

    /**
     * Starts the follow-up jobs of the ended run.
     *
     * What is decided - the job does not exist, is paused, the starter may
     * not start it, its input is refused, the chain is at its limit - is
     * written to the run's log and done with. What went wrong unexpectedly
     * (database, lock store, transport) is thrown after the other follow-up
     * jobs were tried: the caller leaves the report open and it is tried
     * again; jobs that were started are not started twice (ADR-0026).
     *
     * @param array<string, mixed> $run RunRepository::get()
     *
     * @throws \RuntimeException a follow-up job could not be started for a reason that may pass
     */
    public function start(array $run): void
    {
        $followUps = $this->definitions->get((string) $run['definition'])?->followUps((string) $run['state']) ?? [];
        if ([] === $followUps) {
            return;
        }
        $context = $this->runs->context($run['id']) ?? [];
        if ((int) ($context['chainDepth'] ?? 0) >= self::MAX_DEPTH) {
            $this->log->append($run['id'], \sprintf('Follow-up jobs not started: chain longer than %d jobs.', self::MAX_DEPTH), true);

            return;
        }
        $chain = (int) ($context['chain'] ?? $run['id']);
        $owner = $run['ownerId'] > 0 ? User::getById((int) $run['ownerId']) : null;
        $failed = [];
        foreach ($followUps as $followUp) {
            $definition = $this->definitions->get($followUp['job']);
            if (null === $definition) {
                $this->log->append($run['id'], \sprintf('Follow-up job "%s" does not exist.', $followUp['job']), true);
                continue;
            }
            // Counting and starting under one lock per chain: runs of a chain ending at the same time on several
            // workers must not pass the limit together, and a report taken up again must not start a job twice (ADR-0023).
            $lock = null;
            try {
                $lock = $this->locks?->createLock('job-runner-chain-'.$chain, 60);
                $lock?->acquire(true);
                if (!$this->startOne($run, $followUp, $definition, $chain, $owner)) {
                    break;
                }
            } catch (\Throwable $e) {
                // the others are still tried; the report of the run stays open because of this one
                $failed[] = \sprintf('"%s": %s', $definition->name, $e->getMessage());
                $this->log->append($run['id'], \sprintf('Follow-up job "%s" could not be started, it is tried again: %s', $definition->name, $e->getMessage()), true);
            } finally {
                try {
                    $lock?->release();
                } catch (\Throwable) {
                    // expires on its own
                }
            }
        }
        if ([] !== $failed) {
            throw new \RuntimeException('Follow-up jobs not started: '.implode('; ', $failed));
        }
    }

    /**
     * @param array<string, mixed>                           $run
     * @param array{job: string, when: string, passValues: bool} $followUp
     *
     * @return bool false: the chain is at its limit, nothing more is started
     *
     * @throws \Throwable what is no decision about the job (InvalidInput) but a failure
     */
    private function startOne(array $run, array $followUp, JobDefinition $definition, int $chain, ?User $owner): bool
    {
        if ($this->runs->followUpStarted((int) $run['id'], $definition->id)) {
            return true; // by an earlier attempt to report the run
        }
        if ($this->runs->chainCount($chain) >= self::MAX_CHAIN_RUNS) {
            $this->log->append($run['id'], \sprintf('Follow-up jobs not started: the chain already started %d runs.', self::MAX_CHAIN_RUNS), true);

            return false;
        }
        // The starter of the run must be allowed to start the follow-up job (its access list); runs without a starter (schedules) start it as configured.
        if ($run['ownerId'] > 0 && $definition->active && (null === $owner || !$owner->isActive() || !$definition->canExecute($owner))) {
            $this->log->append($run['id'], \sprintf('Follow-up job "%s" not started: %s may not start it.', $definition->name, $owner?->getName() ?? 'the starter'), true);

            return true;
        }
        try {
            $values = $followUp['passValues'] ? $this->values($run, $definition->command) : [];
            $id = $this->starter->start($definition, $run['ownerId'] > 0 ? $run['ownerId'] : null, $values, previousRun: $run['id']);
            $this->log->append($run['id'], \sprintf('Follow-up job "%s" started: run %d', $definition->name, $id));
        } catch (InvalidInput $e) {
            // a paused (inactive) follow-up job is intended, not an error of this run
            $inactive = 'job-runner.error.inactive' === $e->getMessage();
            $this->log->append($run['id'], \sprintf('Follow-up job "%s" not started: %s', $definition->name, $e->text($this->translator)), !$inactive);
        }
        // anything else is not caught here: start() notes it and the report is tried again

        return true;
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
