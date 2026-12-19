<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\FollowUpStarter;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The report of a run's end survives a worker that dies in it; the index table of the first version is upgraded (ADR-0023). */
final class RunReportTest extends KernelTestCase
{
    private const string NAME = 'Report test';

    private RunRepository $runs;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $runs = \Pimcore::getContainer()->get(RunRepository::class);
        self::assertInstanceOf(RunRepository::class, $runs);
        $this->runs = $runs;
    }

    protected function tearDown(): void
    {
        $log = \Pimcore::getContainer()->get(RunLog::class);
        \assert($log instanceof RunLog);
        foreach (Db::get()->fetchFirstColumn('SELECT id FROM generic_execution_engine_job_run WHERE jobName LIKE ?', [self::NAME.'%']) as $id) {
            $this->runs->delete((int) $id);
            @unlink($log->path((int) $id));
        }
        foreach (['report-test', 'report-test-next'] as $id) {
            (new JobDefinitionRepository())->delete($id);
        }
        parent::tearDown();
    }

    public function testAReportIsTakenOnceAndAgainOnlyAfterItWasLeftUnfinished(): void
    {
        $run = $this->endedRun();

        self::assertNull($this->runs->claimReport($this->runIn('running')), 'a running run has nothing to report');
        self::assertSame([], $this->runs->claimReport($run));
        self::assertNull($this->runs->claimReport($run), 'someone is at it');
        self::assertNotContains($run, $this->runs->unreported(time() - 3600, -1));

        // the worker died after the first part: later the report is taken again, with what was done
        $this->runs->reportPartDone($run, 'studio');
        $this->runs->reportPartDone($run, 'logger0');
        $this->leftUnfinished($run);
        self::assertContains($run, $this->runs->unreported(time() - 3600, -1));
        self::assertSame(['studio', 'logger0'], $this->runs->claimReport($run));

        $this->runs->reportDone($run);
        $this->leftUnfinished($run);
        self::assertNull($this->runs->claimReport($run), 'complete');
        self::assertNotContains($run, $this->runs->unreported(time() - 3600, -1));
    }

    public function testAReportThatNeverFinishesIsGivenUp(): void
    {
        $run = $this->endedRun();
        for ($attempt = 1; $attempt <= RunRepository::REPORT_ATTEMPTS; ++$attempt) {
            self::assertSame([], $this->runs->claimReport($run), 'attempt '.$attempt);
            $this->leftUnfinished($run);
        }

        self::assertNull($this->runs->claimReport($run));
        self::assertNotContains($run, $this->runs->unreported(time() - 3600, -1));
        self::assertContains($run, $this->runs->abandonedReports(time() - 3600));
        $this->runs->abandonReport($run);
        self::assertNotContains($run, $this->runs->abandonedReports(time() - 3600));
    }

    public function testTheNotifierCompletesTheReportAndDoesNotRepeatIt(): void
    {
        $notifier = \Pimcore::getContainer()->get(RunNotifier::class);
        self::assertInstanceOf(RunNotifier::class, $notifier);
        $run = $this->endedRun();

        $notifier->notify($run);

        self::assertNotNull(Db::get()->fetchOne('SELECT reportDone FROM job_runner_run WHERE id = ?', [$run]));
        self::assertNull($this->runs->claimReport($run));
        $this->leftUnfinished($run);
        self::assertNull($this->runs->claimReport($run));
    }

    public function testAFollowUpJobIsStartedOnceHoweverOftenTheReportIsTaken(): void
    {
        $repository = new JobDefinitionRepository();
        $next = JobDefinition::fromArray('report-test-next', ['name' => self::NAME.' next', 'command' => 'job-runner:demo', 'maxParallel' => 0]);
        $first = JobDefinition::fromArray('report-test', ['name' => self::NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'next' => [['job' => $next->id, 'when' => 'always']]]);
        $repository->save($next);
        $repository->save($first);
        $starter = UnqueuedAgent::starter();
        $catalog = \Pimcore::getContainer()->get(CommandCatalog::class);
        $log = \Pimcore::getContainer()->get(RunLog::class);
        $translator = \Pimcore::getContainer()->get(TranslatorInterface::class);
        \assert($catalog instanceof CommandCatalog && $log instanceof RunLog && $translator instanceof TranslatorInterface);
        $followUps = new FollowUpStarter($repository, $starter, $catalog, $this->runs, $log, $translator, new LockFactory(new InMemoryStore()));
        $run = $starter->start($first, null);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id = ?", [$run]);
        $ended = $this->runs->get($run) ?? self::fail('No run');

        $followUps->start($ended);
        $followUps->start($ended); // the report was taken again

        self::assertSame(1, (int) Db::get()->fetchOne('SELECT COUNT(*) FROM job_runner_run WHERE previous = ? AND definition = ?', [$run, $next->id]));
        self::assertTrue($this->runs->followUpStarted($run, $next->id));
        self::assertSame(1, substr_count((string) file_get_contents($log->path($run)), 'Follow-up job "'.self::NAME.' next" started'));
    }

    public function testAnIndexTableOfTheFirstVersionIsUpgradedWithWhatTheRunsSay(): void
    {
        $db = Db::get();
        $reported = $this->endedRun();
        $open = $this->endedRun();
        $this->runs->mergeContext($reported, ['notified' => true, 'previous' => $open]);
        $db->executeStatement('ALTER TABLE job_runner_run DROP KEY previous, DROP KEY report, DROP previous, DROP reportClaimed, DROP reportDone, DROP reportAttempts, DROP reportParts');
        try {
            self::assertCount(2, RunRepository::upgradeSql($db));
        } finally {
            RunRepository::createIndexTable($db);
        }

        self::assertSame([], RunRepository::upgradeSql($db), 'nothing to do the second time');
        $row = $db->fetchAssociative('SELECT previous, reportDone FROM job_runner_run WHERE id = ?', [$reported]) ?: self::fail('No row');
        self::assertSame($open, (int) $row['previous']);
        self::assertNotNull($row['reportDone'], 'reported before the upgrade: not reported again');
        self::assertNull($this->runs->claimReport($reported));
        self::assertSame([], $this->runs->claimReport($open));
    }

    private function endedRun(): int
    {
        return $this->runIn('finished');
    }

    private function runIn(string $state): int
    {
        $run = UnqueuedAgent::starter()->start(new JobDefinition('report-test', self::NAME, 'job-runner:demo', maxParallel: 0), null);
        Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET state = ? WHERE id = ?', [$state, $run]);

        return $run;
    }

    /** As if the report was begun long ago and its worker died. */
    private function leftUnfinished(int $run): void
    {
        Db::get()->executeStatement('UPDATE job_runner_run SET reportClaimed = ? WHERE id = ?', [time() - RunRepository::REPORT_RETRY_AFTER - 1, $run]);
    }
}
