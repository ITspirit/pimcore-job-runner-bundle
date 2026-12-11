<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Schedule;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * One tick per minute instead of one entry per definition: changed schedules
 * apply at once, without restarting the worker that consumes
 * "scheduler_job_runner". The lock keeps several workers from ticking twice.
 */
#[AsSchedule('job_runner')]
final class JobSchedule implements ScheduleProviderInterface
{
    public function __construct(private readonly LockFactory $locks)
    {
    }

    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->add(RecurringMessage::cron('* * * * *', new ScheduleTick()))
            ->lock($this->locks->createLock('job-runner-schedule'));
    }
}
