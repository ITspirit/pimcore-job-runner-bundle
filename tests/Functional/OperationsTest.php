<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Command\StartCommand;
use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use Itspirit\JobRunnerBundle\Maintenance\MaintenanceTask;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Itspirit\JobRunnerBundle\Schedule\ScheduleTickHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Pimcore\Db;
use Pimcore\Model\User;
use Pimcore\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Parallel runs, watchdog, clean-up and notifications (bundle ADR 0005). */
final class OperationsTest extends KernelTestCase
{
    private const string DEFINITION = 'operations-test';

    /** @var list<int> */
    private array $runIds = [];

    private RunRepository $runs;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->runs = $this->service(RunRepository::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->runIds as $id) {
            $this->runs->delete($id);
            @unlink($this->service(RunLog::class)->path($id));
        }
        Db::get()->executeStatement('DELETE FROM notifications WHERE title LIKE ?', ['%"Operations test"%']);
        (new JobDefinitionRepository())->delete(self::DEFINITION);
        parent::tearDown();
    }

    public function testTheStartCommandStartsAJobByNameWithItsValues(): void
    {
        $this->definition();
        $tester = new CommandTester(new StartCommand(new JobDefinitionRepository(), UnqueuedAgent::starter(), $this->runs, $this->service(RunLog::class), $this->service(TranslatorInterface::class)));

        self::assertSame(0, $tester->execute(['job' => 'Operations test', '--value' => ['seconds=0', 'tag=a', 'tag=b', 'warn']]));
        self::assertSame(1, preg_match('/Run (\d+) of "Operations test" started/', $tester->getDisplay(), $match));
        $this->runIds[] = (int) $match[1];
        self::assertEquals(['seconds' => '0', 'tag' => ['a', 'b'], 'warn' => true], $this->runs->context((int) $match[1])['values']);

        self::assertSame(1, $tester->execute(['job' => 'no-such-job']));
        self::assertSame(1, $tester->execute(['job' => self::DEFINITION, '--user' => 'no-such-user']));
        (new JobDefinitionRepository())->save(JobDefinition::fromArray(self::DEFINITION, ['name' => 'Operations test', 'command' => 'job-runner:demo', 'active' => false]));
        self::assertSame(1, $tester->execute(['job' => self::DEFINITION]));
        self::assertStringContainsString('The job is inactive.', $tester->getDisplay());
    }

    public function testMaxParallelRunsLimitTheStart(): void
    {
        $one = $this->definition(['maxParallel' => 1, 'timeout' => 5]);
        $first = $this->start($one);
        self::assertSame(5, $this->runs->context($first)['timeout'] ?? null);

        try {
            $this->start($one);
            self::fail('Second run started');
        } catch (InvalidInput $e) {
            self::assertSame(['job-runner.error.max-parallel', ['max' => '1']], [$e->getMessage(), $e->params]);
        }

        $this->start($this->definition(['maxParallel' => 0]));
        self::assertSame(2, $this->runs->activeCount(self::DEFINITION));
    }

    public function testTheWatchdogFailsRunsWithoutHeartbeatAndReportsThemOnce(): void
    {
        $admin = (int) User::getByName('admin')?->getId();
        $definition = $this->definition();
        $dead = $this->start($definition, $admin);
        $alive = $this->start($definition, $admin);
        $queued = $this->start($definition, $admin);
        $waiting = $this->start($definition, $admin); // between steps, behind other runs
        $lost = $this->start($definition, $admin);
        $this->runs->handling($dead, 1);
        $this->runs->mergeContext($dead, ['heartbeat' => time() - 3600]); // handled, but silent
        $this->runs->handling($alive, 1);
        $this->runs->handling($waiting, 1);
        $this->runs->handling($waiting, -1);
        $this->runs->mergeContext($waiting, ['heartbeat' => time() - 3600]);
        Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET modificationDate = ? WHERE id = ?', [time() - RunRepository::LOST_AFTER - 60, $lost]);

        $this->maintenance(0)->execute();
        $this->maintenance(0)->execute();

        $run = $this->runs->get($dead);
        self::assertSame('failed', $run['state']);
        self::assertStringContainsString('No sign of life', (string) $run['error']);
        self::assertSame('failed', $this->runs->get($lost)['state']);
        self::assertSame('running', $this->runs->get($alive)['state']);
        self::assertSame('running', $this->runs->get($queued)['state']);
        self::assertSame('running', $this->runs->get($waiting)['state']);
        $this->runs->handling($alive, -1);
        self::assertSame(0, $this->runs->context($alive)['handling'] ?? null);
        self::assertSame(1, $this->notifications($admin, $dead));
    }

    public function testEndedRunsAreDeletedAsTheJobsCleanupSays(): void
    {
        $definition = $this->definition(['cleanup' => ['states' => [], 'days' => 7, 'keep' => 1]]);
        $old = $this->start($definition);
        $oldFailed = $this->start($definition);
        $running = $this->start($definition);
        $newestOld = $this->start($definition); // the newest ended run: kept although old
        $this->service(RunLog::class)->append($old, 'log');
        $file = (string) tempnam(sys_get_temp_dir(), 'job-runner-test');
        $this->service(RunFiles::class)->store($old, $file, 'result.txt');
        unlink($file);
        $this->ended([$old, $running, $newestOld], 'finished', 10);
        $this->ended([$oldFailed], 'failed', 10);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'running' WHERE id = ?", [$running]);

        $this->definition(['cleanup' => ['states' => ['finished'], 'days' => 7, 'keep' => 1]]);
        $this->maintenance(0)->execute();
        self::assertNull($this->runs->get($old));
        self::assertFileDoesNotExist($this->service(RunLog::class)->path($old));
        self::assertNull($this->service(RunFiles::class)->path($old, 'result.txt'));
        self::assertNotNull($this->runs->get($oldFailed)); // state not listed
        self::assertNotNull($this->runs->get($running));
        self::assertNotNull($this->runs->get($newestOld));

        $this->definition(['cleanup' => ['states' => [], 'days' => 0, 'keep' => 0]]); // never
        $this->maintenance(0)->execute();
        self::assertNotNull($this->runs->get($newestOld));
        $this->definition(['cleanup' => ['states' => [], 'days' => 7, 'keep' => 0]]);
        $this->maintenance(0)->execute();
        self::assertNull($this->runs->get($newestOld));
        self::assertNull($this->runs->get($oldFailed));
    }

    public function testLogsAndFilesOfRunsThatAreGoneAreDeleted(): void
    {
        $log = $this->service(RunLog::class);
        $gone = 2_000_000_000; // no such run
        $log->append($gone, 'left over');
        $file = (string) tempnam(sys_get_temp_dir(), 'job-runner-test');
        $this->service(RunFiles::class)->store($gone, $file, 'result.txt');
        unlink($file);
        touch($log->path($gone), time() - 2 * 86400);
        touch(\dirname((string) $this->service(RunFiles::class)->path($gone, 'result.txt')), time() - 2 * 86400);
        $run = $this->start($this->definition());
        $log->append($run, 'still there');
        touch($log->path($run), time() - 2 * 86400);

        $this->maintenance(0)->execute();

        self::assertFileDoesNotExist($log->path($gone));
        self::assertNull($this->service(RunFiles::class)->path($gone, 'result.txt'));
        self::assertFileExists($log->path($run));
    }

    public function testRunsOfDeletedJobsAreDeletedAfterTheKeepDays(): void
    {
        $definition = $this->definition(['cleanup' => ['states' => [], 'days' => 0, 'keep' => 0]]);
        $run = $this->start($definition);
        $this->ended([$run], 'finished', 10);
        $this->maintenance(7)->execute();
        self::assertNotNull($this->runs->get($run)); // job exists, keeps its runs

        (new JobDefinitionRepository())->delete(self::DEFINITION);
        $this->maintenance(7)->execute();
        self::assertNull($this->runs->get($run));
    }

    public function testCleanupDefaultsToThirtyDaysKeepingThree(): void
    {
        self::assertSame(['states' => [], 'days' => 30, 'keep' => 3], $this->definition()->cleanup);
    }

    public function testRecipientsAreNotifiedAsTheDefinitionSays(): void
    {
        $admin = (int) User::getByName('admin')?->getId();
        $notifier = $this->service(RunNotifier::class);
        $errorsOnly = $this->definition(['loggers' => [['type' => 'notification', 'states' => ['failed', 'finished_with_errors'], 'recipients' => [$admin]]]]);
        $finished = $this->start($errorsOnly);
        $failed = $this->start($errorsOnly);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = IF(id = ?, 'finished', 'failed') WHERE id IN (?, ?)", [$finished, $finished, $failed]);

        $notifier->notify($finished);
        $notifier->notify($failed);
        $notifier->notify($failed);

        self::assertSame(0, $this->notifications($admin, $finished));
        self::assertSame(1, $this->notifications($admin, $failed));
    }

    public function testWithoutLoggersConfiguredTheStarterIsNotified(): void
    {
        $admin = (int) User::getByName('admin')?->getId();
        $run = $this->start($this->definition(), $admin);
        $notifier = $this->service(RunNotifier::class);

        $notifier->notify($run); // still running: nothing yet
        self::assertSame(0, $this->notifications($admin, $run));

        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'cancelled' WHERE id = ?", [$run]);
        $notifier->notify($run);
        self::assertSame(1, $this->notifications($admin, $run));
    }

    public function testLoggersRunInOrderWithTheirLevelAndStop(): void
    {
        $admin = (int) User::getByName('admin')?->getId();
        $run = $this->start($this->definition(['loggers' => [
            ['type' => 'console', 'level' => 'warning', 'stop' => true, 'stopStates' => ['failed']], // run not failed: goes on
            ['type' => 'monolog', 'channel' => 'job_runner', 'states' => ['finished_with_errors'], 'stop' => true],
            ['type' => 'notification', 'recipients' => [$admin]], // after "stop": not run
        ]]));
        $log = $this->service(RunLog::class);
        $log->append($run, 'Visiting 3 objects');
        $log->append($run, 'Warning: object 2 skipped', true);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished_with_errors' WHERE id = ?", [$run]);

        $notifier = $this->service(RunNotifier::class);
        $console = (string) tempnam(sys_get_temp_dir(), 'job-runner-console');
        (new \ReflectionProperty($notifier, 'console'))->setValue($notifier, $console);
        $channel = (new \ReflectionProperty($notifier, 'channels'))->getValue($notifier)->get('job_runner');
        self::assertInstanceOf(Logger::class, $channel);
        $records = new TestHandler();
        $channel->pushHandler($records);
        try {
            $notifier->notify($run);
        } finally {
            $channel->popHandler();
            (new \ReflectionProperty($notifier, 'console'))->setValue($notifier, 'php://stdout');
        }

        $output = (string) file_get_contents($console);
        unlink($console);
        self::assertStringContainsString('warning: Warning: object 2 skipped', $output);
        self::assertStringNotContainsString('Visiting 3 objects', $output); // level warning
        self::assertTrue($records->hasInfoThatContains('Visiting 3 objects'));
        self::assertTrue($records->hasWarningThatContains('Warning: object 2 skipped'));
        self::assertSame(0, $this->notifications($admin, $run));
    }

    public function testAnInactiveJobIsNotStartedAndNotScheduled(): void
    {
        $definition = $this->definition(['active' => false, 'schedule' => ['enabled' => true, 'cron' => '* * * * *']]);
        self::assertNull(ScheduleTickHandler::nextRun($definition));
        self::assertFalse(ScheduleTickHandler::isDue($definition, new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable()));
        self::assertFalse($definition->canExecute(User::getByName('admin') ?? self::fail('no admin')));
        try {
            $this->start($definition);
            self::fail('Inactive job started');
        } catch (InvalidInput $e) {
            self::assertSame('job-runner.error.inactive', $e->getMessage());
        }
        self::assertNotNull(ScheduleTickHandler::nextRun($this->definition(['schedule' => ['enabled' => true, 'cron' => '* * * * *']])));
    }

    /** @param list<int> $ids */
    private function ended(array $ids, string $state, int $daysAgo): void
    {
        foreach ($ids as $id) {
            Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET state = ?, modificationDate = ? WHERE id = ?', [$state, time() - $daysAgo * 86400, $id]);
        }
    }

    /** @param array<string, mixed> $data */
    private function definition(array $data = []): JobDefinition
    {
        $definition = JobDefinition::fromArray(self::DEFINITION, ['name' => 'Operations test', 'command' => 'job-runner:demo', 'maxParallel' => 0, ...$data]);
        (new JobDefinitionRepository())->save($definition);

        return $definition;
    }

    private function start(JobDefinition $definition, ?int $userId = null): int
    {
        $id = UnqueuedAgent::starter()->start($definition, $userId);
        $this->runIds[] = $id;

        return $id;
    }

    private function maintenance(int $keepDays): MaintenanceTask
    {
        return new MaintenanceTask($this->runs, $this->service(RunLog::class), $this->service(RunFiles::class), $this->service(RunNotifier::class), new JobDefinitionRepository(), $keepDays);
    }

    private function notifications(int $recipient, int $run): int
    {
        return (int) Db::get()->fetchOne('SELECT COUNT(*) FROM notifications WHERE recipient = ? AND title LIKE ?', [$recipient, '%(#'.$run.')%']);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = \Pimcore::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
