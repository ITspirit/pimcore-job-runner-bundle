<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\FollowUpStarter;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Test\KernelTestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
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
        foreach (['report-test', 'report-test-next', 'report-test-other'] as $id) {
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

    public function testARunOfSeveralDaysIsReportedLikeAnyOther(): void
    {
        $run = $this->endedRun();
        $started = time() - 5 * 86400;
        Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET creationDate = ? WHERE id = ?', [$started, $run]);
        Db::get()->executeStatement('UPDATE job_runner_run SET created = ? WHERE id = ?', [$started, $run]);

        self::assertSame([], $this->runs->claimReport($run));
        $this->leftUnfinished($run);

        self::assertContains($run, $this->runs->unreported(time() - RunRepository::REPORT_MAX_AGE, -1), 'what counts is when it ended, not when it started');
        // ended longer ago than reports are taken up again
        Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET modificationDate = ? WHERE id = ?', [time() - RunRepository::REPORT_MAX_AGE - 60, $run]);
        self::assertNotContains($run, $this->runs->unreported(time() - RunRepository::REPORT_MAX_AGE, -1));
    }

    public function testAFollowUpJobWhoseStarterDiedBeforeRegisteringItIsStillKnown(): void
    {
        $repository = new JobDefinitionRepository();
        $next = JobDefinition::fromArray('report-test-next', ['name' => self::NAME.' next', 'command' => 'job-runner:demo', 'maxParallel' => 0]);
        $first = JobDefinition::fromArray('report-test', ['name' => self::NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'next' => [['job' => $next->id, 'when' => 'always']]]);
        $repository->save($next);
        $repository->save($first);
        $starter = UnqueuedAgent::starter();
        $run = $starter->start($first, null);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id = ?", [$run]);
        self::assertFalse($this->runs->followUpStarted($run, $next->id));

        // the engine created the follow-up run, then the process died: no index row, no context
        $followUp = $starter->start($next, null, previousRun: $run);
        Db::get()->executeStatement('DELETE FROM job_runner_run WHERE id = ?', [$followUp]);
        Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET context = NULL WHERE id = ?', [$followUp]);

        self::assertFalse($this->runs->followUpStarted($run, 'another-job'));
        self::assertTrue($this->runs->followUpStarted($run, $next->id), 'the run itself says what it follows');
        self::assertSame(['previous' => $run, 'definition' => $next->id, 'chain' => $run], array_map(static fn ($value) => is_numeric($value) ? (int) $value : $value, Db::get()->fetchAssociative('SELECT previous, definition, chain FROM job_runner_run WHERE id = ?', [$followUp]) ?: []));

        // the same if the run got a row without its previous run (it ended and was reported meanwhile)
        Db::get()->executeStatement('UPDATE job_runner_run SET previous = NULL WHERE id = ?', [$followUp]);
        self::assertTrue($this->runs->followUpStarted($run, $next->id));

        $catalog = \Pimcore::getContainer()->get(CommandCatalog::class);
        $log = \Pimcore::getContainer()->get(RunLog::class);
        $translator = \Pimcore::getContainer()->get(TranslatorInterface::class);
        \assert($catalog instanceof CommandCatalog && $log instanceof RunLog && $translator instanceof TranslatorInterface);
        Db::get()->executeStatement('DELETE FROM job_runner_run WHERE id = ?', [$followUp]);
        (new FollowUpStarter($repository, $starter, $catalog, $this->runs, $log, $translator, new LockFactory(new InMemoryStore())))->start($this->runs->get($run) ?? self::fail('No run'));
        self::assertSame(1, (int) Db::get()->fetchOne('SELECT COUNT(*) FROM generic_execution_engine_job_run WHERE jobName = ?', [self::NAME.' next']), 'not started a second time');
    }

    public function testAFollowUpJobThatCouldNotBeStartedIsReportedToTheCallerAndStartedByTheNextAttempt(): void
    {
        $repository = new JobDefinitionRepository();
        // the lock of the first follow-up job cannot be taken at first
        $limited = JobDefinition::fromArray('report-test-next', ['name' => self::NAME.' next', 'command' => 'job-runner:demo', 'maxParallel' => 5]);
        $other = JobDefinition::fromArray('report-test-other', ['name' => self::NAME.' other', 'command' => 'job-runner:demo', 'maxParallel' => 0]);
        $first = JobDefinition::fromArray('report-test', ['name' => self::NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'next' => [['job' => $limited->id, 'when' => 'always'], ['job' => $other->id, 'when' => 'always']]]);
        array_map($repository->save(...), [$limited, $other, $first]);
        $store = new class implements PersistingStoreInterface {
            public bool $down = true;
            private InMemoryStore $store;

            public function __construct()
            {
                $this->store = new InMemoryStore();
            }

            public function save(Key $key): void
            {
                if ($this->down && str_contains((string) $key, 'report-test-next')) {
                    throw new LockAcquiringException('Lock store not reachable');
                }
                $this->store->save($key);
            }

            public function delete(Key $key): void
            {
                $this->store->delete($key);
            }

            public function exists(Key $key): bool
            {
                return $this->store->exists($key);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->store->putOffExpiration($key, $ttl);
            }
        };
        $container = \Pimcore::getContainer();
        $catalog = $container->get(CommandCatalog::class);
        $log = $container->get(RunLog::class);
        $translator = $container->get(TranslatorInterface::class);
        $files = $container->get(RunFiles::class);
        \assert($catalog instanceof CommandCatalog && $log instanceof RunLog && $translator instanceof TranslatorInterface && $files instanceof RunFiles);
        $agent = (new \ReflectionProperty(JobStarter::class, 'agent'))->getValue(UnqueuedAgent::starter());
        $starter = new JobStarter($agent, $this->runs, $catalog, new LockFactory($store), $files);
        $followUps = new FollowUpStarter($repository, $starter, $catalog, $this->runs, $log, $translator, new LockFactory(new InMemoryStore()));
        $run = UnqueuedAgent::starter()->start($first, null);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id = ?", [$run]);
        $ended = $this->runs->get($run) ?? self::fail('No run');

        try {
            $followUps->start($ended);
            self::fail('A follow-up job that could not be started went unnoticed');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(self::NAME.' next', $e->getMessage());
            self::assertStringContainsString('Failed to acquire', $e->getMessage());
            self::assertStringNotContainsString(self::NAME.' other', $e->getMessage());
        }
        self::assertFalse($this->runs->followUpStarted($run, $limited->id));
        self::assertTrue($this->runs->followUpStarted($run, $other->id), 'the other follow-up job is started all the same');
        self::assertStringContainsString('could not be started, it is tried again', (string) file_get_contents($log->path($run)));

        $store->down = false;
        $followUps->start($ended); // the next attempt of the report

        self::assertTrue($this->runs->followUpStarted($run, $limited->id));
        self::assertSame(1, (int) Db::get()->fetchOne('SELECT COUNT(*) FROM job_runner_run WHERE previous = ? AND definition = ?', [$run, $other->id]), 'and not a second time');
    }

    public function testAPartThatFailedIsTriedAgainAndTheOthersAreNotRepeated(): void
    {
        $flaky = new class extends AbstractLogger {
            public bool $broken = true;
            public int $calls = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($this->broken) {
                    throw new \RuntimeException('Connection refused');
                }
                ++$this->calls;
            }
        };
        $steady = new class extends AbstractLogger {
            public int $calls = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ++$this->calls;
            }
        };
        $notifier = $this->notifierWithChannels(['flaky' => $flaky, 'steady' => $steady]);
        $logger = ['level' => 'info', 'states' => []];
        (new JobDefinitionRepository())->save(JobDefinition::fromArray('report-test', ['name' => self::NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'loggers' => [
            ['type' => 'monolog', 'channel' => 'flaky'] + $logger,
            ['type' => 'monolog', 'channel' => 'steady'] + $logger,
        ]]));
        $run = $this->endedRun();

        $notifier->notify($run);

        self::assertSame(['logger monolog'], $this->runs->get($run)['reportFailed'] ?? null, 'what failed is said with the run');
        self::assertNull(Db::get()->fetchOne('SELECT reportDone FROM job_runner_run WHERE id = ?', [$run]), 'the report stays open');
        self::assertGreaterThan(0, $calls = $steady->calls);
        $this->leftUnfinished($run);
        self::assertContains($run, $this->runs->unreported(time() - 3600, -1));

        $flaky->broken = false;
        $notifier->notify($run);

        self::assertGreaterThan(0, $flaky->calls, 'tried again');
        self::assertSame($calls, $steady->calls, 'what succeeded is not repeated');
        self::assertNull($this->runs->get($run)['reportFailed'] ?? null);
        self::assertNotNull(Db::get()->fetchOne('SELECT reportDone FROM job_runner_run WHERE id = ?', [$run]));

        // a part that never succeeds: given up after the attempts, the run keeps saying what is missing
        $flaky->broken = true;
        $never = $this->endedRun();
        for ($attempt = 1; $attempt <= RunRepository::REPORT_ATTEMPTS; ++$attempt) {
            $notifier->notify($never);
            $this->leftUnfinished($never);
        }
        $notifier->notify($never);
        self::assertContains($never, $this->runs->abandonedReports(time() - 3600));
        self::assertSame(['logger monolog'], $this->runs->get($never)['reportFailed'] ?? null);
    }

    public function testAnIndexTableOfTheFirstVersionIsUpgradedWithWhatTheRunsSay(): void
    {
        $db = Db::get();
        $reported = $this->endedRun();
        $open = $this->endedRun();
        $this->runs->mergeContext($reported, ['notified' => true, 'previous' => $open]);
        $old = $this->endedRun(); // ended days ago and never reported: history, not something to report after an update
        $db->executeStatement('UPDATE generic_execution_engine_job_run SET modificationDate = ? WHERE id = ?', [time() - 3 * 86400, $old]);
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
        self::assertNull($this->runs->claimReport($old));
    }

    /**
     * The notifier of the application with other monolog channels.
     *
     * @param array<string, LoggerInterface> $channels
     */
    private function notifierWithChannels(array $channels): RunNotifier
    {
        $original = \Pimcore::getContainer()->get(RunNotifier::class);
        self::assertInstanceOf(RunNotifier::class, $original);
        $class = new \ReflectionClass(RunNotifier::class);
        $notifier = $class->newInstanceWithoutConstructor();
        foreach ($class->getProperties() as $property) {
            $property->setValue($notifier, 'channels' === $property->getName() ? new ServiceLocator(array_map(static fn (LoggerInterface $logger) => static fn () => $logger, $channels)) : $property->getValue($original));
        }

        return $notifier;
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
