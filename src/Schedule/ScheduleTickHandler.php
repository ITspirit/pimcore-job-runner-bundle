<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Schedule;

use Cron\CronExpression;
use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Tool\TmpStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Starts every scheduled job whose cron expression was due since the last
 * tick - once, even if the worker was away for longer (no catch-up of every
 * missed time). Scheduled runs have no user, the values of the chosen preset
 * or the chosen input object.
 */
#[AsMessageHandler]
final class ScheduleTickHandler
{
    private const string CHECKED = 'job_runner_schedule_checked';

    /** Jobs the tick from the last checked time started: [since, list of job ids]. */
    private const string STARTED = 'job_runner_schedule_started';

    public function __construct(
        private readonly JobDefinitionRepository $definitions,
        private readonly JobStarter $starter,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(ScheduleTick $tick): void
    {
        $now = new \DateTimeImmutable();
        $checked = TmpStore::get(self::CHECKED)?->getData();
        $since = \is_int($checked) ? (new \DateTimeImmutable())->setTimestamp($checked) : $now->modify('-1 minute');
        // The time is moved on after the starts: a tick that broke off (worker killed) is repeated by the next
        // one from the same time - without the jobs it already started (ADR-0019).
        $started = $this->startedSince($since);
        foreach ($this->definitions->all() as $definition) {
            if (!\in_array($definition->id, $started, true) && self::isDue($definition, $since, $now)) {
                $this->start($definition);
                $started[] = $definition->id;
                TmpStore::set(self::STARTED, [$since->getTimestamp(), $started], null, 86400);
            }
        }
        TmpStore::set(self::CHECKED, $now->getTimestamp(), null, 86400);
    }

    /**
     * Jobs a tick from $since already started.
     *
     * @return list<string>
     */
    private function startedSince(\DateTimeImmutable $since): array
    {
        $data = TmpStore::get(self::STARTED)?->getData();

        return \is_array($data) && ($data[0] ?? null) === $since->getTimestamp() && \is_array($data[1] ?? null) ? array_values(array_map('strval', $data[1])) : [];
    }

    /** Whether the definition's schedule had a time in ($since, $now]. */
    public static function isDue(JobDefinition $definition, \DateTimeImmutable $since, \DateTimeImmutable $now): bool
    {
        if (!$definition->active || !$definition->schedule['enabled'] || !CronExpression::isValidExpression($definition->schedule['cron'])) {
            return false;
        }

        return (new CronExpression($definition->schedule['cron']))->getNextRunDate($since) <= $now;
    }

    /** Next start of the definition, null without an active schedule. */
    public static function nextRun(JobDefinition $definition): ?int
    {
        if (!$definition->active || !$definition->schedule['enabled'] || !CronExpression::isValidExpression($definition->schedule['cron'])) {
            return null;
        }

        return (new CronExpression($definition->schedule['cron']))->getNextRunDate()->getTimestamp();
    }

    private function start(JobDefinition $definition): void
    {
        try {
            $input = null === $definition->schedule['input'] ? null : Concrete::getById($definition->schedule['input']);
            $run = $this->starter->start($definition, null, $definition->presetValues($definition->schedule['preset']), $input, true);
            $this->logger->info('Job Runner: scheduled start of "{job}" as run {run}.', ['job' => $definition->name, 'run' => $run]);
        } catch (\Throwable $e) {
            $this->logger->error('Job Runner: scheduled start of "{job}" failed: {error}', ['job' => $definition->name, 'error' => $e instanceof InvalidInput ? $e->text($this->translator) : $e->getMessage()]);
        }
    }
}
