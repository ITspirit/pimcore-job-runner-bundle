<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use Itspirit\JobRunnerBundle\Execution\RunCommandHandler;
use Itspirit\JobRunnerBundle\Execution\RunCommandMessage;
use Itspirit\JobRunnerBundle\JobContext;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Definitions in the settings store, start as Generic Execution Engine run,
 * the handler running the command (bundle ADR 0002). The handler is called directly
 * - without the worker the engine does not advance the state.
 */
final class JobRunTest extends KernelTestCase
{
    /** @var list<int> */
    private array $runs = [];

    protected function tearDown(): void
    {
        $db = Db::get();
        foreach ($this->runs as $id) {
            $db->delete('generic_execution_engine_job_run', ['id' => $id]);
            @unlink($this->service(RunLog::class)->path($id));
            array_map('unlink', glob(\PIMCORE_PROJECT_ROOT.'/var/job-runner/'.$id.'/*') ?: []);
            @rmdir(\PIMCORE_PROJECT_ROOT.'/var/job-runner/'.$id);
        }
        (new JobDefinitionRepository())->delete('test-definition');
        DataObject::getByPath('/job-runner-test')?->delete();
        putenv(JobContext::RUN_ID_VARIABLE);
        parent::tearDown();
    }

    public function testDefinitionsAreStoredInTheSettingsStore(): void
    {
        self::bootKernel();
        $repository = new JobDefinitionRepository();
        $repository->save(new JobDefinition('test-definition', 'Ü Test', 'job-runner:demo', '--seconds=0', 'desc'));

        self::assertSame('Ü Test', $repository->get('test-definition')?->name);
        self::assertContains('test-definition', array_map(static fn (JobDefinition $d) => $d->id, $repository->all()));

        $repository->delete('test-definition');
        self::assertNull($repository->get('test-definition'));
    }

    public function testOnlyAllowedCommandsAreOffered(): void
    {
        self::bootKernel();
        $commands = $this->service(CommandCatalog::class);

        self::assertArrayHasKey('job-runner:demo', $commands->commands());
        self::assertArrayNotHasKey('cache:clear', $commands->commands());
        self::assertFalse($commands->isAllowed('doctrine:database:drop'));

        $this->expectException(\InvalidArgumentException::class);
        UnqueuedAgent::starter()->start(new JobDefinition('x', 'X', 'cache:clear'), null);
    }

    public function testParametersOfTheCommandWithoutGlobalOptions(): void
    {
        self::bootKernel();

        $parameters = array_column($this->service(CommandCatalog::class)->parameters('job-runner:demo'), null, 'name');

        self::assertSame(['greeting', 'seconds', 'tag', 'warn', 'fail'], array_keys($parameters));
        self::assertSame(['argument', 'value', false, 'Hello'], [$parameters['greeting']['kind'], $parameters['greeting']['type'], $parameters['greeting']['required'], $parameters['greeting']['default']]);
        self::assertSame('array', $parameters['tag']['type']);
        self::assertSame('flag', $parameters['fail']['type']);
    }

    public function testValuesOverridesAndDefaultsMakeTheCommandLine(): void
    {
        self::bootKernel();
        $definition = new JobDefinition('test-definition', 'Test job', 'job-runner:demo', '--seconds=0', '', [
            'greeting' => ['value' => 'Hi'],
            'fail' => ['fixed' => true],
        ]);

        $id = UnqueuedAgent::starter()->start($definition, null, ['tag' => ['a', 'b'], 'fail' => true]);
        $this->runs[] = $id;

        $run = $this->service(RunRepository::class)->get($id);
        self::assertSame('job-runner:demo --seconds=0 --tag=a --tag=b -- Hi', $run['command']);
        self::assertEquals(['tag' => ['a', 'b'], 'fail' => true], $run['values']);

        $this->handle($id);
        self::assertStringContainsString('| Tags: a, b', $this->log($id));
    }

    public function testAnInputObjectIsRequiredCompleteAndStoredWithTheRun(): void
    {
        self::bootKernel();
        $definition = new JobDefinition('test-definition', 'Test job', 'job-runner:demo', '--seconds=0', '', [], [], TestClass::NAME);
        $plant = TestClass::create(DataObject\Service::createFolderByPath('/job-runner-test'), 'input', null, false);

        foreach ([null, $plant] as $input) {
            try {
                UnqueuedAgent::starter()->start($definition, null, [], $input);
                self::fail('Started without (complete) input');
            } catch (InvalidInput $e) {
                self::assertSame(null === $input ? 'job-runner.error.input-missing' : 'job-runner.error.input-incomplete', $e->getMessage());
            }
        }

        $plant->setValue('code', '1000');
        $plant->save();
        $id = UnqueuedAgent::starter()->start($definition, null, ['ignored' => 1], $plant);
        $this->runs[] = $id;

        self::assertEquals(['id' => $plant->getId(), 'path' => '/job-runner-test/input', 'class' => TestClass::NAME], $this->service(RunRepository::class)->get($id)['input']);
        putenv(JobContext::RUN_ID_VARIABLE.'='.$id);
        self::assertSame('1000', $this->service(JobContext::class)->input()['code']);
        self::assertSame($plant->getId(), $this->service(JobContext::class)->inputObject()?->getId());
    }

    public function testASuccessfulCommandIsLogged(): void
    {
        self::bootKernel();
        $id = $this->start('--seconds=1');

        $this->handle($id);

        $run = $this->service(RunRepository::class)->get($id);
        self::assertSame('Test job', $run['name']);
        self::assertSame('test-definition', $run['definition']);
        self::assertSame('job-runner:demo --seconds=1', $run['command']);
        self::assertSame(0, $run['exitCode']);
        $log = $this->log($id);
        self::assertStringContainsString('| Step 1 of 1', $log);
        self::assertStringContainsString('| Done.', $log);
        self::assertStringContainsString('| End: exit code 0', $log);
        // JobContext of the demo command
        self::assertEquals(['done' => 1, 'total' => 1], $run['progress']);
        self::assertSame('Done', $run['message']);
        self::assertEquals([['name' => 'demo-result.txt', 'size' => 37, 'type' => 'file', 'label' => 'demo-result.txt']], $run['artifacts']);
        self::assertStringContainsString('Steps: 1', (string) file_get_contents((string) $this->service(RunFiles::class)->path($id, 'demo-result.txt')));
        self::assertContains($id, array_column($this->service(RunRepository::class)->list('test-definition'), 'id'));
    }

    public function testAFailingCommandFailsTheRun(): void
    {
        self::bootKernel();
        $id = $this->start('--seconds=0 --fail');

        try {
            $this->handle($id);
            self::fail('No exception for exit code 1');
        } catch (\Throwable $e) {
            self::assertStringContainsString('exit code 1', $e->getMessage());
        }

        self::assertSame(1, $this->service(RunRepository::class)->get($id)['exitCode']);
        self::assertStringContainsString('! Demo error', $this->log($id));
    }

    public function testARunStoppedWithTheWorkerFails(): void
    {
        self::bootKernel();
        $id = $this->start('--seconds=30');
        $handler = $this->service(RunCommandHandler::class);
        $handler->onSignal(new ConsoleSignalEvent(new Command('messenger:consume'), new ArrayInput([]), new NullOutput(), \SIGTERM));

        $started = microtime(true);
        try {
            $this->handle($id);
            self::fail('Stopped run ended without error');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('worker was stopped', $e->getMessage());
        } finally {
            (new \ReflectionProperty($handler, 'stopping'))->setValue($handler, false); // shared service
        }
        self::assertLessThan(15, microtime(true) - $started);
        self::assertStringContainsString('! The worker was stopped', $this->log($id));
    }

    public function testACancelledRunDoesNotStart(): void
    {
        self::bootKernel();
        $id = $this->start('--seconds=0');
        Db::get()->update('generic_execution_engine_job_run', ['state' => 'cancelled'], ['id' => $id]);

        $this->handle($id);

        self::assertSame('', $this->log($id));
    }

    private function log(int $id): string
    {
        return $this->service(RunLog::class)->readFrom($id, 0)[0];
    }

    private function start(string $arguments): int
    {
        $id = UnqueuedAgent::starter()->start(new JobDefinition('test-definition', 'Test job', 'job-runner:demo', $arguments), null);
        $this->runs[] = $id;

        return $id;
    }

    private function handle(int $id): void
    {
        ($this->service(RunCommandHandler::class))(new RunCommandMessage($id, 0));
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
