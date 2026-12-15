<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Handler\AbstractAutomationActionHandler;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends a webhook or dispatches a message of the configuration (ADR-0009).
 * A webhook answered with a status other than 2xx fails the run - its URL is
 * logged without credentials and query, its answer only with log_response; a message
 * ends the run when it is dispatched (its handler runs on its own transport,
 * unless that is synchronous).
 */
#[AsMessageHandler]
final class RunActionHandler extends AbstractAutomationActionHandler
{
    /** Response bodies are logged up to this length. */
    private const int LOGGED_BODY = 2000;

    public function __construct(
        private readonly CommandCatalog $commands,
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly HttpClientInterface $http,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    public function __invoke(RunActionMessage $message): void
    {
        $runId = $message->getJobRunId();
        if (JobRunStates::RUNNING->value !== $this->runs->state($runId)) {
            return;
        }
        $config = $this->getCurrentJobStepConfig($message);
        $action = $this->commands->action($config['action']) ?? throw new \RuntimeException(\sprintf('"%s" is not configured (anymore).', $config['action']));
        $timeout = 60 * (int) ($this->getEnvironmentVariables($message)['timeout'] ?? 0);
        // a webhook cannot report while it waits for the answer: the watchdog waits as long (without timeout: an hour)
        $this->runs->handling($runId, 1, 'webhook' === $action['type'] ? ($timeout ?: 3600) : 0);
        try {
            if ('webhook' === $action['type']) {
                $this->log->append($runId, \sprintf('%s %s', $action['method'], self::loggedUrl($action['url'])));
                $response = $this->http->request($action['method'], $action['url'], array_filter([
                    'headers' => $action['headers'],
                    'body' => $action['body'],
                    'timeout' => $timeout > 0 ? $timeout : null,
                    'max_duration' => $timeout > 0 ? $timeout : null,
                ], static fn ($value) => null !== $value && [] !== $value));
                $status = $response->getStatusCode();
                // The answer only if the configuration wants it (it may carry tokens), and only its beginning.
                $body = ($action['log_response'] ?? false) ? $this->beginning($response) : '';
                $response->cancel();
                $this->log->append($runId, \sprintf('Status %d%s', $status, '' === $body ? '' : ': '.$body), $status >= 300);
                if ($status < 200 || $status >= 300) {
                    throw new \RuntimeException(\sprintf('Webhook answered with status %d.', $status));
                }

                return;
            }

            $this->bus->dispatch(self::message($action['class'], $config['values']));
            $this->log->append($runId, \sprintf('Dispatched %s', $action['class']));
        } finally {
            $this->runs->handling($runId, -1);
        }
    }

    /**
     * The URL as logged: scheme, host, port and path - no user, password,
     * query or fragment, they may carry credentials (ADR-0019).
     */
    public static function loggedUrl(string $url): string
    {
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['host'])) {
            return '(URL not shown)';
        }

        return ($parts['scheme'] ?? 'https').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }

    /** At most LOGGED_BODY characters of the answer - the rest is not read. */
    private function beginning(ResponseInterface $response): string
    {
        $body = '';
        foreach ($this->http->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (\strlen($body) >= 4 * self::LOGGED_BODY) {
                break;
            }
        }

        return mb_substr(mb_scrub($body, 'UTF-8'), 0, self::LOGGED_BODY);
    }

    /**
     * The message, its constructor arguments from the values of the same name -
     * converted to int, float or bool where the argument wants it.
     *
     * @param array<string, mixed> $values
     */
    public static function message(string $class, array $values): object
    {
        $arguments = [];
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            if (!\array_key_exists($parameter->getName(), $values)) {
                continue;
            }
            $value = $values[$parameter->getName()];
            $type = $parameter->getType() instanceof \ReflectionNamedType ? $parameter->getType()->getName() : null;
            $arguments[$parameter->getName()] = match ($type) {
                'int' => (int) $value,
                'float' => (float) $value,
                'bool' => (bool) $value,
                default => $value,
            };
        }

        return new $class(...$arguments);
    }

    protected function configureStep(): void
    {
        $this->stepConfiguration->setRequired(['action', 'values']);
        $this->stepConfiguration->setAllowedTypes('action', 'string');
        $this->stepConfiguration->setAllowedTypes('values', 'array');
    }
}
