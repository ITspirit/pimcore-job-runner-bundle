<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\FollowUpStarter;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\PublishServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UserTopicServiceInterface;
use Pimcore\Mail;
use Pimcore\Model\DataObject;
use Pimcore\Model\Notification\Service\NotificationService;
use Pimcore\Model\User;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reports the end of a run, once:
 *
 * - message "job-runner.run-ended" to all open Studio pages (Mercure; ids and
 *   state only) - the plugin passes it on as browser event
 *   "job-runner:run-ended" for own scripts (ADR-0007);
 * - starts the follow-up jobs of the definition (ADR-0009);
 * - runs the loggers of the definition in their order (ADR-0012): a logger
 *   reacts if the run ended in one of its states and has entries of at least
 *   its level (info: always), gets the log entries of that level and above,
 *   and with "stop" (for its stop states) no logger after it runs. Levels of the log lines: "!" =
 *   error, "! Warning: " = warning, other lines info; a failed run counts as
 *   error, one with warnings as warning.
 */
final class RunNotifier
{
    /** Component of the application logger entries. */
    public const string LOG_COMPONENT = 'job-runner';

    /** Type of the Mercure message at the end of a run. */
    public const string RUN_ENDED = 'job-runner.run-ended';

    /** Most log entries passed on by one logger (the last ones). */
    private const int MAX_ENTRIES = 200;

    /** Where the console logger writes - the worker's output. */
    private string $console = 'php://stdout';

    /**
     * @param ContainerInterface $channels monolog loggers by channel name
     */
    public function __construct(
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly JobDefinitionRepository $definitions,
        private readonly NotificationService $notifications,
        private readonly TranslatorInterface $translator,
        private readonly PublishServiceInterface $publisher,
        private readonly FollowUpStarter $followUps,
        private readonly LoggerInterface $logger,
        private readonly ContainerInterface $channels,
        private readonly JobRunRepositoryInterface $jobRuns,
        private readonly UserTopicServiceInterface $userTopics,
        private readonly ?LoggerInterface $applicationLogger = null,
        private readonly EmailRecipientPolicy $emails = new EmailRecipientPolicy(),
    ) {
    }

    /**
     * Reports the end of the run once. Nothing here throws: each part (Studio
     * message, follow-up jobs, every logger) fails on its own and is logged -
     * a worker must not stop because of a report (ADR-0019).
     *
     * The report is taken, its parts are noted as they succeed, then it is
     * marked complete. If the worker dies in between or a part fails (a mail
     * server that is not reachable), the report stays open: the maintenance
     * task takes it again and does the parts that are missing, up to
     * RunRepository::REPORT_ATTEMPTS times (ADR-0023, ADR-0026). What failed
     * is stored with the run ("reportFailed") and shown in Studio.
     *
     * A part runs at least once and, having succeeded, not again; a mail may
     * be sent twice if the worker died while sending it. A follow-up job is
     * created once per run - which is not "its command takes effect once":
     * follow-up jobs that write elsewhere should be idempotent.
     */
    public function notify(int $runId): void
    {
        try {
            if (null === ($done = $this->runs->claimReport($runId)) || null === $run = $this->runs->get($runId)) {
                return;
            }
            if (null === $run['definition']) {
                // Ended before the starter wrote the context (fast worker): what it needs is stored with the run.
                $environment = $this->jobRuns->getJobRunById($runId)->getJob()?->getEnvironmentData() ?? [];
                $this->runs->mergeContext($runId, array_filter(array_intersect_key($environment, ['definition' => true, 'name' => true, 'chainDepth' => true, 'chain' => true, 'previous' => true]), static fn ($value) => null !== $value));
                $run = $this->runs->get($runId) ?? $run;
            }
        } catch (\Throwable $e) {
            $this->failed('reading the run', $runId, $e);

            return;
        }
        /** @var list<string> $failed parts that failed in this attempt */
        $failed = [];
        // Only to the starter's own Studio topic (as Studio sends its own "job finished"); runs without a starter (schedule) send none.
        if ($run['ownerId'] > 0) {
            $this->part($runId, $done, $failed, 'studio', 'Studio message', fn () => $this->publisher->publish($this->userTopics->getUserTopic($run['ownerId']), ['type' => self::RUN_ENDED, 'run' => $runId, 'definition' => $run['definition'], 'state' => $run['state'], 'owner' => $run['ownerId']]));
        }
        // Not noted as a whole: each follow-up job is started once (FollowUpStarter asks whether the run started it already).
        try {
            $this->followUps->start($run);
        } catch (\Throwable $e) {
            $failed[] = 'follow-up jobs';
            $this->failed('the follow-up jobs', $runId, $e);
        }

        try {
            $loggers = $this->definitions->get((string) $run['definition'])->loggers ?? JobDefinition::DEFAULT_LOGGERS;
            $entries = $this->entries($run);
            $maxLevel = $this->maxLevel($run, $entries);
        } catch (\Throwable $e) {
            $this->failed('the loggers', $runId, $e);
            $this->complete($runId, $run, [...$failed, 'loggers']);

            return;
        }
        foreach ($loggers as $index => $logger) {
            if (!JobDefinition::triggers($logger, (string) $run['state'], $maxLevel)) {
                continue;
            }
            $level = array_search($logger['level'], JobDefinition::LOG_LEVELS, true);
            $passed = \array_slice(array_values(array_filter($entries, static fn (array $entry) => array_search($entry['level'], JobDefinition::LOG_LEVELS, true) >= $level)), -self::MAX_ENTRIES);
            $this->part($runId, $done, $failed, 'logger'.$index, 'logger '.$logger['type'], fn () => match ($logger['type']) {
                'notification' => $this->notification($run, $logger),
                'email' => $this->mail($run, $logger, $passed),
                'console' => $this->consoleLog($run, $passed),
                'application_logger' => $this->applicationLog($run, $passed),
                'monolog' => $this->channelLog($run, $logger, $passed),
                default => null,
            });
            if (JobDefinition::stops($logger, (string) $run['state'])) {
                break;
            }
        }
        $this->complete($runId, $run, $failed);
    }

    /**
     * One part of the report: skipped if an earlier attempt did it, noted when
     * it succeeded. A part that failed is not noted - it is tried again with
     * the next attempt (ADR-0026) - and named in $failed.
     *
     * @param list<string> $done
     * @param list<string> $failed
     */
    private function part(int $runId, array $done, array &$failed, string $key, string $what, callable $do): void
    {
        if (\in_array($key, $done, true)) {
            return;
        }
        try {
            $do();
        } catch (\Throwable $e) {
            $failed[] = $what;
            $this->failed($what, $runId, $e);

            return;
        }
        try {
            $this->runs->reportPartDone($runId, $key);
        } catch (\Throwable $e) {
            $this->failed('noting '.$what, $runId, $e);
        }
    }

    /**
     * Marks the report complete if no part failed. Otherwise it stays open for
     * the next attempt, and the run says what is missing.
     *
     * @param array<string, mixed> $run
     * @param list<string>         $failed
     */
    private function complete(int $runId, array $run, array $failed): void
    {
        try {
            if ([] !== $failed) {
                $this->runs->mergeContext($runId, ['reportFailed' => array_values(array_unique($failed))]);

                return;
            }
            if (null !== $run['reportFailed']) {
                $this->runs->mergeContext($runId, ['reportFailed' => null]); // an earlier attempt failed, this one did the rest
            }
            $this->runs->reportDone($runId);
        } catch (\Throwable $e) {
            $this->failed('completing the report', $runId, $e);
        }
    }

    private function failed(string $what, int $runId, \Throwable $e): void
    {
        $this->logger->error('Job Runner: end of run {run} - {what} failed: {error}', ['run' => $runId, 'what' => $what, 'error' => $e->getMessage(), 'exception' => $e]);
    }

    /**
     * The run's log lines with time and level.
     *
     * @param array<string, mixed> $run
     *
     * @return list<array{time: string, level: string, text: string}>
     */
    private function entries(array $run): array
    {
        $entries = [];
        foreach (explode("\n", $this->log->readFrom((int) $run['id'], 0)[0]) as $line) {
            if (1 !== preg_match('/^(\S+ \S+) ([|!]) (.*)$/', $line, $match)) {
                continue;
            }
            $level = '|' === $match[2] ? 'info' : (str_starts_with($match[3], 'Warning: ') ? 'warning' : 'error');
            $entries[] = ['time' => $match[1], 'level' => $level, 'text' => $match[3]];
        }

        return $entries;
    }

    /**
     * Highest level of the run: of its entries, error if it failed, warning if it has warnings.
     *
     * @param array<string, mixed>                                      $run
     * @param list<array{time: string, level: string, text: string}> $entries
     */
    private function maxLevel(array $run, array $entries): string
    {
        $levels = array_column($entries, 'level');
        if ('failed' === $run['state'] || null !== $run['error'] || \in_array('error', $levels, true)) {
            return 'error';
        }

        return $run['warningCount'] > 0 || 'finished_with_errors' === $run['state'] || \in_array('warning', $levels, true) ? 'warning' : 'info';
    }

    /**
     * Studio notification to the starter and the recipients (users, members of roles).
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $logger
     */
    private function notification(array $run, array $logger): void
    {
        $userIds = [...(($logger['starter'] ?? false) && $run['ownerId'] > 0 ? [$run['ownerId']] : []), ...$this->users($logger['recipients'] ?? [])];
        $element = isset($run['input']['id']) ? DataObject::getById($run['input']['id']) : null;
        foreach (array_unique($userIds) as $userId) {
            $language = User::getById($userId)?->getLanguage() ?: 'en';
            $this->notifications->sendToUser($userId, 0, $this->title($run, $language), $this->text($run, $language), $element);
        }
    }

    /**
     * @param array<string, mixed>                                      $run
     * @param list<array{time: string, level: string, text: string}> $entries
     */
    private function consoleLog(array $run, array $entries): void
    {
        $lines = ['[job-runner] '.$this->title($run, 'en'), ...array_map(static fn (array $entry) => '[job-runner] '.$entry['time'].' '.$entry['level'].': '.$entry['text'], $entries)];
        file_put_contents($this->console, implode("\n", $lines)."\n", \FILE_APPEND);
    }

    /**
     * One entry: level of the run, its summary and the entries.
     *
     * @param array<string, mixed>                                      $run
     * @param list<array{time: string, level: string, text: string}> $entries
     */
    private function applicationLog(array $run, array $entries): void
    {
        if (null === $this->applicationLogger) {
            return;
        }
        $element = isset($run['input']['id']) ? DataObject::getById($run['input']['id']) : null;
        $context = ['component' => self::LOG_COMPONENT] + (null === $element ? [] : ['relatedObject' => $element]);
        $message = $this->title($run, 'en').': '.$this->text($run, 'en').implode('', array_map(static fn (array $entry) => "\n".$entry['time'].' '.$entry['text'], $entries));
        $this->applicationLogger->log($this->runLevel($run), $message, $context);
    }

    /**
     * The summary at the run's level, then every entry at its level.
     *
     * @param array<string, mixed>                                      $run
     * @param array<string, mixed>                                      $logger
     * @param list<array{time: string, level: string, text: string}> $entries
     */
    private function channelLog(array $run, array $logger, array $entries): void
    {
        if (!$this->channels->has($logger['channel'] ?? '')) {
            $this->logger->warning('Job Runner: monolog channel {channel} does not exist', ['channel' => $logger['channel'] ?? '']);

            return;
        }
        $channel = $this->channels->get($logger['channel']);
        \assert($channel instanceof LoggerInterface);
        $context = ['run' => $run['id'], 'job' => $run['name']];
        $channel->log($this->runLevel($run), $this->title($run, 'en').': '.$this->text($run, 'en'), $context);
        foreach ($entries as $entry) {
            $channel->log($entry['level'], $entry['text'], $context + ['time' => $entry['time']]);
        }
    }

    /** @param array<string, mixed> $run */
    private function runLevel(array $run): string
    {
        return match ($run['state']) {
            'failed' => LogLevel::ERROR,
            'finished' => LogLevel::INFO,
            default => LogLevel::WARNING,
        };
    }

    /**
     * Ids of the active users among $ids and of the members of the roles among them.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function users(array $ids): array
    {
        $users = [];
        foreach ($ids as $id) {
            $user = User\AbstractUser::getById($id);
            if ($user instanceof User && $user->isActive()) {
                $users[] = $id;
            } elseif ($user instanceof User\Role) {
                $members = new User\Listing();
                $members->setCondition('active = 1 AND FIND_IN_SET(?, roles)', [$id]);
                foreach ($members->getUsers() as $member) {
                    $users[] = (int) $member->getId();
                }
            }
        }

        return $users;
    }

    /** @param array<string, mixed> $run */
    private function title(array $run, string $language): string
    {
        return $this->translator->trans('job-runner.notification.title', [
            '{{name}}' => $run['name'],
            '{{run}}' => $run['id'],
            '{{state}}' => $this->translator->trans('job-runner.state.'.$run['state'], [], 'studio', $language),
        ], 'studio', $language);
    }

    /** @param array<string, mixed> $run */
    private function text(array $run, string $language): string
    {
        $lines = [
            $this->translator->trans('job-runner.notification.duration', ['{{minutes}}' => round(($run['modified'] - $run['created']) / 60, 1)], 'studio', $language),
        ];
        if (null !== $run['error']) {
            $lines[] = $run['error'];
        }
        if ($run['warningCount'] > 0) {
            $lines[] = $this->translator->trans('job-runner.warnings', ['{{count}}' => $run['warningCount']], 'studio', $language);
        }

        return implode("\n", $lines);
    }

    /**
     * E-mail: subject and headline (default: the summary title), text, the
     * summary, the command and the entries. Placeholders {job}, {run},
     * {state}, {user} in subject, headline and text.
     *
     * @param array<string, mixed>                                      $run
     * @param array<string, mixed>                                      $logger
     * @param list<array{time: string, level: string, text: string}> $entries
     */
    private function mail(array $run, array $logger, array $entries): void
    {
        // Checked again here: the check when saving never saw configured or older definitions (ADR-0022).
        [$to, $refused] = $this->emails->split(array_values(array_map('strval', $logger['to'] ?? [])));
        if ([] !== $refused) {
            $this->logger->error('Job Runner: run {run} is not reported by e-mail to {refused}: not an address of job_runner.email_domains.', ['run' => $run['id'], 'refused' => implode(', ', $refused)]);
            $this->log->append((int) $run['id'], \sprintf('E-mail not sent to %d address(es): not allowed by job_runner.email_domains.', \count($refused)), true);
        }
        if ([] === $to) {
            return;
        }
        $replace = [
            '{job}' => $run['name'],
            '{run}' => (string) $run['id'],
            '{state}' => $this->translator->trans('job-runner.state.'.$run['state'], [], 'studio', 'en'),
            '{user}' => (string) ($run['owner'] ?? ''),
        ];
        $title = $this->title($run, 'en');
        $subject = strtr('' !== ($logger['subject'] ?? '') ? $logger['subject'] : $title, $replace);
        $headline = strtr('' !== ($logger['headline'] ?? '') ? $logger['headline'] : $title, $replace);
        $text = strtr((string) ($logger['text'] ?? ''), $replace);
        $body = $headline."\n".str_repeat('=', min(80, mb_strlen($headline)))."\n\n"
            .('' !== trim($text) ? trim($text)."\n\n" : '')
            .$this->text($run, 'en')
            ."\n\n".$run['commandName']
            .([] === $entries ? '' : "\n\n--- Log ---\n".implode("\n", array_map(static fn (array $entry) => $entry['time'].' '.('info' === $entry['level'] ? '' : strtoupper($entry['level']).' ').$entry['text'], $entries)));
        $mail = new Mail();
        $mail->to(...$to);
        $mail->subject($subject);
        $mail->text($body);
        $mail->send();
    }
}
