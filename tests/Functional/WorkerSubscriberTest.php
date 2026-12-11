<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\EventSubscriber\WorkerSubscriber;
use Itspirit\JobRunnerBundle\Execution\RunCommandMessage;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Test\KernelTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Steps of deleted runs are dropped; runs with warnings end "finished with errors" (bundle ADR 0003/0004). */
final class WorkerSubscriberTest extends KernelTestCase
{
    private InMemoryTransport $transport;

    private WorkerSubscriber $subscriber;

    private RunRepository $runs;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $runs = \Pimcore::getContainer()->get(RunRepository::class);
        self::assertInstanceOf(RunRepository::class, $runs);
        $this->runs = $runs;
        $this->transport = new InMemoryTransport();
        $transport = $this->transport;
        $notifier = \Pimcore::getContainer()->get(RunNotifier::class);
        self::assertInstanceOf(RunNotifier::class, $notifier);
        $this->subscriber = new WorkerSubscriber($runs, $notifier, new ServiceLocator(['job_runner' => static fn () => $transport]), new NullLogger());
    }

    public function testStepsOfMissingRunsAreRejectedOthersHandled(): void
    {
        $orphan = new WorkerMessageReceivedEvent(new Envelope(new RunCommandMessage(\PHP_INT_MAX, 0), [new TransportMessageIdStamp(1)]), 'job_runner');
        $this->subscriber->onReceived($orphan);
        self::assertFalse($orphan->shouldHandle());
        self::assertCount(1, $this->transport->getRejected());

        $other = new WorkerMessageReceivedEvent(new Envelope(new \stdClass()), 'job_runner');
        $this->subscriber->onReceived($other);
        self::assertTrue($other->shouldHandle());
    }

    public function testFinishedRunsWithWarningsEndFinishedWithErrors(): void
    {
        $definition = new JobDefinition('worker-subscriber-test', 'Test job', 'job-runner:demo', maxParallel: 0);
        $withWarnings = UnqueuedAgent::starter()->start($definition, null);
        $clean = UnqueuedAgent::starter()->start($definition, null);
        try {
            $this->runs->mergeContext($withWarnings, ['warningCount' => 2]);
            Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id IN (?, ?)", [$withWarnings, $clean]);

            foreach ([$withWarnings, $clean] as $id) {
                $this->subscriber->onHandled(new WorkerMessageHandledEvent(new Envelope(new RunCommandMessage($id, 0)), 'job_runner'));
            }

            self::assertSame('finished_with_errors', $this->runs->get($withWarnings)['state']);
            self::assertSame('finished', $this->runs->get($clean)['state']);
        } finally {
            Db::get()->executeStatement('DELETE FROM generic_execution_engine_job_run WHERE id IN (?, ?)', [$withWarnings, $clean]);
        }
    }
}
