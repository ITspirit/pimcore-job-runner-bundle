<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\JobContext;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\User;
use Pimcore\Test\KernelTestCase;

/** What a command reports through JobContext ends up in its run (bundle ADR 0004). */
final class JobContextTest extends KernelTestCase
{
    private int $run;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->run = UnqueuedAgent::starter()->start(new JobDefinition('job-context-test', 'Test job', 'job-runner:demo', '', '', [], []), null, ['greeting' => 'Hi']);
    }

    protected function tearDown(): void
    {
        putenv(JobContext::RUN_ID_VARIABLE);
        Db::get()->delete('generic_execution_engine_job_run', ['id' => $this->run]);
        @unlink($this->service(RunLog::class)->path($this->run));
        array_map('unlink', glob(\PIMCORE_PROJECT_ROOT.'/var/job-runner/'.$this->run.'/*') ?: []);
        @rmdir(\PIMCORE_PROJECT_ROOT.'/var/job-runner/'.$this->run);
        parent::tearDown();
    }

    public function testProgressMessagesWarningsAndResultsAreStoredInTheRun(): void
    {
        putenv(JobContext::RUN_ID_VARIABLE.'='.$this->run);
        $job = $this->context();
        $file = (string) tempnam(sys_get_temp_dir(), 'job-context-test');
        file_put_contents($file, 'a;b');

        self::assertSame($this->run, $job->runId());
        self::assertSame(['greeting' => 'Hi'], $job->input());
        $job->total(2);
        $job->message('First');
        $job->advance();
        $job->advance(); // done = total: written at once
        $job->warning('Skipped one');
        $job->addFile($file, 'result.csv');
        $job->addElement(DataObject::getById(1) ?? self::fail('No root object'));
        unlink($file);

        $run = $this->service(RunRepository::class)->get($this->run);
        self::assertEquals(['done' => 2, 'total' => 2], $run['progress']);
        self::assertSame('First', $run['message']);
        self::assertSame(['Skipped one'], $run['warnings']);
        self::assertSame(1, $run['warningCount']);
        self::assertEquals([
            ['name' => 'result.csv', 'size' => 3, 'type' => 'file', 'label' => 'result.csv'],
            ['id' => 1, 'type' => 'object', 'label' => '/'],
        ], $run['artifacts']);
        self::assertSame('a;b', file_get_contents((string) $this->service(RunFiles::class)->path($this->run, 'result.csv')));
        self::assertStringContainsString('! Warning: Skipped one', $this->service(RunLog::class)->readFrom($this->run, 0)[0]);
    }

    public function testOutsideTheJobRunnerNothingHappens(): void
    {
        $job = $this->context();

        self::assertNull($job->runId());
        self::assertSame([], $job->input());
        self::assertNull($job->inputObject());
        $job->total(1);
        $job->message('x');
        $job->warning('x');
        $job->addFile('/does/not/exist');
        $job->flush();

        self::assertNull($this->service(RunRepository::class)->get($this->run)['progress']);
    }

    /** A new instance per test: the container's one keeps its state. */
    public function testOnlyAKnownStarterOrTheSystemMayTouchAnElement(): void
    {
        $element = DataObject::getById(1) ?? self::fail('No root object');
        $job = $this->context();
        self::assertTrue($job->starterMay($element), 'outside a run nobody started it through the Job Runner');

        putenv(JobContext::RUN_ID_VARIABLE.'='.$this->run);
        self::assertTrue($this->context()->starterMay($element), 'a run of the system');

        $user = User::create(['parentId' => 0, 'name' => 'job-context-test', 'active' => true, 'admin' => true]);
        try {
            Db::get()->update('generic_execution_engine_job_run', ['ownerId' => $user->getId()], ['id' => $this->run]);
            self::assertTrue($this->context()->starterMay($element), 'an active user who may');
            $user->setActive(false)->save();
            self::assertFalse($this->context()->starterMay($element), 'a deactivated user');
        } finally {
            $user->delete();
        }
        self::assertFalse($this->context()->starterMay($element), 'a deleted user');
        Db::get()->update('generic_execution_engine_job_run', ['ownerId' => null], ['id' => $this->run]);
        self::assertFalse($this->context()->starterMay($element), 'a run without an owner');
        putenv(JobContext::RUN_ID_VARIABLE.'=999999999');
        self::assertFalse($this->context()->starterMay($element), 'a run that cannot be found');
    }

    private function context(): JobContext
    {
        return new JobContext($this->service(RunRepository::class), $this->service(RunLog::class), $this->service(RunFiles::class));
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
