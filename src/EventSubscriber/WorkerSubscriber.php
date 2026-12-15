<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\EventSubscriber;

use Itspirit\JobRunnerBundle\Execution\RunActionMessage;
use Itspirit\JobRunnerBundle\Execution\RunCommandMessage;
use Itspirit\JobRunnerBundle\Execution\RunJobStepMessage;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Around the worker's handling of a run's step:
 *
 * - drops a queued step whose run no longer exists (deleted, e.g. hidden in
 *   Studio's background jobs) before it is handled: the Generic Execution
 *   Engine would otherwise throw after handling it and stop the worker -
 *   again and again, since the message stays in the queue;
 * - after the engine finished a run (its listener has priority 0) whose
 *   command reported warnings: "finished with errors" - the engine only
 *   knows failed steps;
 * - completes the progress of a finished run (job class steps report with a
 *   delay, ADR-0019);
 * - then reports the end of the run (RunNotifier; the maintenance task
 *   reports runs whose end was missed here).
 */
final class WorkerSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RunRepository $runs,
        private readonly RunNotifier $notifier,
        #[Autowire(service: 'messenger.receiver_locator')]
        private readonly ContainerInterface $receivers,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageReceivedEvent::class => 'onReceived',
            WorkerMessageHandledEvent::class => ['onHandled', -10],
            WorkerMessageFailedEvent::class => ['onFailed', -10],
        ];
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!self::isRunMessage($message) || null !== $this->runs->state($message->getJobRunId())) {
            return;
        }
        $event->shouldHandle(false);
        $receiver = $this->receivers->get($event->getReceiverName());
        if ($receiver instanceof ReceiverInterface) {
            $receiver->reject($event->getEnvelope());
        }
        $this->logger->warning('Job Runner: run {run} no longer exists - its queued step was dropped.', ['run' => $message->getJobRunId()]);
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!self::isRunMessage($message)) {
            return;
        }
        $id = $message->getJobRunId();
        try {
            // A job class has many messages: only the last one ends the run.
            if (\in_array($this->runs->state($id), ['running', 'not_started', null], true)) {
                return;
            }
            if ($this->runs->warningCount($id) > 0) {
                $this->runs->markFinishedWithErrors($id);
            }
            $this->runs->completeProgress($id);
        } catch (\Throwable $e) {
            // never stop the worker - the maintenance task reports the run later
            $this->logger->error('Job Runner: end of run {run} could not be processed: {error}', ['run' => $id, 'error' => $e->getMessage(), 'exception' => $e]);

            return;
        }
        $this->notifier->notify($id);
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (self::isRunMessage($message) && !$event->willRetry()) {
            $this->notifier->notify($message->getJobRunId());
        }
    }

    /** The messages of a run's steps. */
    private static function isRunMessage(object $message): bool
    {
        return $message instanceof RunCommandMessage || $message instanceof RunJobStepMessage || $message instanceof RunActionMessage;
    }
}
