<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\FollowUpStarter;
use Itspirit\JobRunnerBundle\Execution\RunActionHandler;
use Itspirit\JobRunnerBundle\Execution\RunActionMessage;
use Itspirit\JobRunnerBundle\Execution\RunCommandHandler;
use Itspirit\JobRunnerBundle\Execution\RunCommandMessage;
use Itspirit\JobRunnerBundle\Installer;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Model\User;
use Pimcore\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Follow-up jobs, shell commands, webhooks and messages (bundle ADR 0009). */
final class ChainsAndActionsTest extends KernelTestCase
{
    private const array ACTIONS = [
        'shell:hello' => ['type' => 'shell', 'command' => ['echo', 'hello from the shell'], 'description' => 'Says hello'],
        'shell:fail' => ['type' => 'shell', 'command' => ['false'], 'description' => ''],
        'webhook:build' => ['type' => 'webhook', 'url' => 'https://ci.example.org/build', 'method' => 'POST', 'headers' => ['X-Token' => 'secret'], 'body' => '{"x":1}', 'log_response' => true, 'description' => ''],
        'webhook:quiet' => ['type' => 'webhook', 'url' => 'https://user:pass@ci.example.org/build?token=abc', 'method' => 'POST', 'headers' => [], 'body' => null, 'log_response' => false, 'description' => ''],
        'message:test' => ['type' => 'message', 'class' => TestMessage::class, 'description' => 'Test message'],
    ];

    /** @var list<string> */
    private array $definitionIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $runs = $this->service(RunRepository::class);
        foreach (Db::get()->fetchFirstColumn("SELECT id FROM generic_execution_engine_job_run WHERE jobName LIKE 'Chain test%'") as $id) {
            $runs->delete((int) $id);
            // the ids come again in a fresh database: a log left behind would be read by the next run of the tests
            @unlink($this->service(RunLog::class)->path((int) $id));
        }
        foreach ($this->definitionIds as $id) {
            $this->service(JobDefinitionRepository::class)->delete($id);
        }
        parent::tearDown();
    }

    public function testActionsOfTheConfigurationAreOfferedWithTheirType(): void
    {
        $catalog = UnqueuedAgent::catalog(self::ACTIONS);
        self::assertSame('Says hello', $catalog->commands()['shell:hello']);
        self::assertSame('shell', $catalog->type('shell:hello'));
        self::assertSame('webhook', $catalog->type('webhook:build'));
        self::assertSame('job', $catalog->type('job-runner:demo-job'));
        self::assertSame('command', $catalog->type('job-runner:demo'));
        self::assertSame([], $catalog->parameters('shell:hello'));
        self::assertSame(['limit', 'full'], array_column($catalog->parameters('message:test'), 'name'));
    }

    public function testAShellCommandRunsAsConfigured(): void
    {
        $catalog = UnqueuedAgent::catalog(self::ACTIONS);
        $handler = UnqueuedAgent::wire(new RunCommandHandler($this->service(RunLog::class), $this->service(RunRepository::class), $catalog, \Pimcore::getContainer()->getParameter('kernel.project_dir')));

        $run = UnqueuedAgent::starter($catalog)->start($this->definition('shell', 'shell:hello', ['arguments' => '--ignored']), null);
        $handler(new RunCommandMessage($run, 0));

        $log = $this->log($run);
        self::assertStringContainsString('Start: shell:hello', $log); // by its name: the configured command line is not logged
        self::assertStringNotContainsString('Start: echo', $log);
        self::assertStringContainsString('| hello from the shell', $log);
        self::assertStringNotContainsString('--ignored', $log);
    }

    public function testAWebhookIsSentAndAFailingStatusFailsTheRun(): void
    {
        $catalog = UnqueuedAgent::catalog(self::ACTIONS);
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, $options['body']];

            return new MockResponse(1 === \count($requests) ? 'queued' : 'nope', ['http_code' => 1 === \count($requests) ? 201 : 500]);
        });
        $handler = UnqueuedAgent::wire(new RunActionHandler($catalog, $this->service(RunRepository::class), $this->service(RunLog::class), $http, new MessageBus()));
        $definition = $this->definition('webhook', 'webhook:build');

        $run = UnqueuedAgent::starter($catalog)->start($definition, null);
        $handler(new RunActionMessage($run, 0));
        self::assertSame([['POST', 'https://ci.example.org/build', '{"x":1}']], $requests);
        self::assertStringContainsString('Status 201: queued', $this->log($run));

        $run = UnqueuedAgent::starter($catalog)->start($definition, null);
        $this->expectExceptionMessage('Webhook answered with status 500.');
        $handler(new RunActionMessage($run, 0));
    }

    public function testAWebhookLogsNeitherCredentialsNorItsAnswerUnlessConfigured(): void
    {
        $catalog = UnqueuedAgent::catalog(self::ACTIONS);
        $http = new MockHttpClient(static fn () => new MockResponse('{"token":"t0p-s3cret"}', ['http_code' => 200]));
        $handler = UnqueuedAgent::wire(new RunActionHandler($catalog, $this->service(RunRepository::class), $this->service(RunLog::class), $http, new MessageBus()));

        $run = UnqueuedAgent::starter($catalog)->start($this->definition('quiet', 'webhook:quiet'), null);
        $handler(new RunActionMessage($run, 0));

        $log = $this->log($run);
        self::assertStringContainsString('POST https://ci.example.org/build', $log);
        self::assertStringContainsString('Status 200', $log);
        foreach (['pass', 'token=abc', 't0p-s3cret'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
    }

    public function testAMessageIsCreatedFromTheValuesAndDispatched(): void
    {
        $catalog = UnqueuedAgent::catalog(self::ACTIONS);
        $dispatched = [];
        $bus = new MessageBus([new class($dispatched) implements MiddlewareInterface {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->dispatched[] = $envelope->getMessage();

                return $envelope;
            }
        }]);
        $handler = UnqueuedAgent::wire(new RunActionHandler($catalog, $this->service(RunRepository::class), $this->service(RunLog::class), new MockHttpClient(), $bus));

        $run = UnqueuedAgent::starter($catalog)->start($this->definition('message', 'message:test'), null, ['limit' => '25', 'full' => true]);
        $handler(new RunActionMessage($run, 0));

        self::assertEquals([new TestMessage(25, true)], $dispatched);
        self::assertStringContainsString('Dispatched '.TestMessage::class, $this->log($run));
    }

    public function testFollowUpJobsStartByTheResultWithTheValuesOfTheRun(): void
    {
        $repository = $this->service(JobDefinitionRepository::class);
        $onSuccess = $this->definition('next-ok', 'job-runner:demo-parameters');
        $onError = $this->definition('next-error', 'job-runner:demo');
        $paused = $this->definition('next-paused', 'job-runner:demo', ['active' => false]);
        $first = $this->definition('first', 'job-runner:demo-parameters', ['next' => [
            ['job' => $onSuccess->id, 'when' => 'success', 'passValues' => true],
            ['job' => $onError->id, 'when' => 'error'],
            ['job' => 'no-such-job', 'when' => 'always'],
            ['job' => $paused->id, 'when' => 'always'],
        ]]);
        foreach ([$onSuccess, $onError, $paused, $first] as $definition) {
            $repository->save($definition);
        }
        $starter = UnqueuedAgent::starter();
        $followUps = new FollowUpStarter($repository, $starter, \Pimcore::getContainer()->get(\Itspirit\JobRunnerBundle\Execution\CommandCatalog::class), $this->service(RunRepository::class), $this->service(RunLog::class), $this->service(TranslatorInterface::class));

        $run = $starter->start($first, null, ['mode' => 'delta', 'limit' => '5']);
        Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id = ?", [$run]);
        $followUps->start($this->service(RunRepository::class)->get($run) ?? self::fail('No run'));

        $next = (int) Db::get()->fetchOne('SELECT id FROM generic_execution_engine_job_run WHERE jobName = ?', ['Chain test next-ok']);
        $context = $this->service(RunRepository::class)->context($next) ?? self::fail('Follow-up not started');
        self::assertSame($run, $context['previous']);
        self::assertSame(1, $context['chainDepth']);
        self::assertEquals(['mode' => 'delta', 'limit' => '5'], $context['values']);
        self::assertFalse(Db::get()->fetchOne('SELECT id FROM generic_execution_engine_job_run WHERE jobName = ?', ['Chain test next-error']));
        $log = $this->log($run);
        self::assertStringContainsString('Follow-up job "Chain test next-ok" started: run '.$next, $log);
        self::assertStringContainsString('Follow-up job "no-such-job" does not exist.', $log);
        // a paused job is skipped with a readable reason, as info - not an error of this run
        self::assertStringContainsString(' | Follow-up job "Chain test next-paused" not started: The job is inactive.', $log);

        self::assertSame([], $first->followUps('cancelled'));
        self::assertSame(['next-error', 'no-such-job', 'next-paused'], array_column($first->followUps('finished_with_errors'), 'job'));
    }

    public function testFollowUpJobsNeedTheStartersPermission(): void
    {
        $repository = $this->service(JobDefinitionRepository::class);
        $user = User::getByName('chain-test-user') ?? User::create(['parentId' => 0, 'name' => 'chain-test-user', 'active' => true]);
        $user->setPermissions([Installer::VIEW, Installer::EXECUTE]);
        $user->save();
        try {
            $restricted = $this->definition('restricted', 'job-runner:demo', ['access' => ['execute' => [(int) User::getByName('admin')?->getId()]]]);
            $open = $this->definition('open', 'job-runner:demo');
            $first = $this->definition('starts-both', 'job-runner:demo', ['next' => [['job' => $restricted->id, 'when' => 'always'], ['job' => $open->id, 'when' => 'always']]]);
            foreach ([$restricted, $open, $first] as $definition) {
                $repository->save($definition);
            }
            $starter = UnqueuedAgent::starter();
            $runs = $this->service(RunRepository::class);
            $followUps = new FollowUpStarter($repository, $starter, \Pimcore::getContainer()->get(\Itspirit\JobRunnerBundle\Execution\CommandCatalog::class), $runs, $this->service(RunLog::class), $this->service(TranslatorInterface::class));

            $run = $starter->start($first, (int) $user->getId());
            Db::get()->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id = ?", [$run]);
            $followUps->start($runs->get($run) ?? self::fail('No run'));

            $log = $this->log($run);
            self::assertStringContainsString('Follow-up job "Chain test restricted" not started: chain-test-user may not start it.', $log);
            self::assertStringContainsString('Follow-up job "Chain test open" started', $log);
            self::assertSame(1, $runs->chainCount($run));
        } finally {
            $user->delete();
        }
    }

    private function definition(string $id, string $command, array $data = []): JobDefinition
    {
        $this->definitionIds[] = $id;

        return JobDefinition::fromArray($id, ['name' => 'Chain test '.$id, 'command' => $command, 'maxParallel' => 0, ...$data]);
    }

    private function log(int $run): string
    {
        return (string) @file_get_contents($this->service(RunLog::class)->path($run));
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
        \assert($service instanceof $class);

        return $service;
    }
}
