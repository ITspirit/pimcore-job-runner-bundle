<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Schedule\ScheduleTickHandler;
use PHPUnit\Framework\TestCase;

final class ScheduleTickHandlerTest extends TestCase
{
    public function testAJobIsDueWhenItsCronTimeLiesSinceTheLastTick(): void
    {
        $daily = $this->definition('0 3 * * *');
        $at = static fn (string $time) => new \DateTimeImmutable('2026-12-10 '.$time);

        self::assertTrue(ScheduleTickHandler::isDue($daily, $at('02:59:00'), $at('03:00:02')));
        self::assertFalse(ScheduleTickHandler::isDue($daily, $at('03:00:02'), $at('03:01:00')));
        // worker away for an hour: started once
        self::assertTrue(ScheduleTickHandler::isDue($daily, $at('02:30:00'), $at('03:30:00')));
        self::assertFalse(ScheduleTickHandler::isDue($this->definition('0 3 * * *', false), $at('02:59:00'), $at('03:00:02')));
        self::assertFalse(ScheduleTickHandler::isDue($this->definition('no cron'), $at('02:59:00'), $at('03:00:02')));
    }

    public function testNextRunOnlyWithAnActiveSchedule(): void
    {
        self::assertGreaterThan(time(), ScheduleTickHandler::nextRun($this->definition('*/5 * * * *')));
        self::assertNull(ScheduleTickHandler::nextRun($this->definition('*/5 * * * *', false)));
        self::assertNull(ScheduleTickHandler::nextRun($this->definition('')));
    }

    private function definition(string $cron, bool $enabled = true): JobDefinition
    {
        return JobDefinition::fromArray('x', ['name' => 'X', 'command' => 'app:x', 'schedule' => ['cron' => $cron, 'enabled' => $enabled]]);
    }
}
