<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\RunJobStepHandler;
use Itspirit\JobRunnerBundle\Execution\RunJobStepMessage;
use Itspirit\JobRunnerBundle\Job\DemoJob;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Test\KernelTestCase;

/** Job classes: steps once and for each element in the workers (bundle ADR 0008). */
final class JobClassTest extends KernelTestCase
{
    private const string JOB = 'job-runner:demo-job';

    private ?int $run = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        if (null !== $this->run) {
            $this->service(RunRepository::class)->delete($this->run);
        }
        DataObject::getByPath('/job-runner-class-test')?->delete();
        Db::get()->executeStatement('DELETE FROM generic_execution_engine_job_run WHERE jobName = ?', ['Job class test']);
        parent::tearDown();
    }

    public function testAJobClassIsOfferedWithItsParameters(): void
    {
        $catalog = $this->service(CommandCatalog::class);
        self::assertArrayHasKey(self::JOB, $catalog->commands());
        self::assertInstanceOf(DemoJob::class, $catalog->job(self::JOB));
        self::assertNull($catalog->job('job-runner:demo'));

        $parameters = array_column($catalog->parameters(self::JOB), null, 'name');
        self::assertSame(['folder', 'limit', 'seconds'], array_keys($parameters));
        self::assertSame('option', $parameters['folder']['kind']);
        self::assertTrue($parameters['folder']['required']);
        self::assertSame('/', $parameters['folder']['default']);
        self::assertSame(['type' => 'folder', 'elementType' => 'object'], $parameters['folder']['input']);
    }

    public function testStepsRunOnceAndForEachElementAndFailingElementsBecomeWarnings(): void
    {
        $folder = DataObject\Service::createFolderByPath('/job-runner-class-test');
        $first = DataObject\Service::createFolderByPath('/job-runner-class-test/a');
        $second = DataObject\Service::createFolderByPath('/job-runner-class-test/b');

        $definition = JobDefinition::fromArray('class-test', ['name' => 'Job class test', 'command' => self::JOB, 'maxParallel' => 0, 'parameters' => ['limit' => ['value' => '10']]]);
        $this->run = UnqueuedAgent::starter()->start($definition, null, ['folder' => $folder->getFullPath()]);
        $runs = $this->service(RunRepository::class);

        $context = $runs->context($this->run);
        self::assertSame([], $context['arguments']);
        self::assertEquals(['total' => 4], $context['progress']); // prepare + 2 objects + finish

        $second->delete(); // fails in the step for each element
        $handler = $this->service(RunJobStepHandler::class);
        $handler(new RunJobStepMessage($this->run, 0));
        foreach ([$first, $second] as $object) {
            $handler(new RunJobStepMessage($this->run, 1, new ElementDescriptor('object', (int) $object->getId())));
        }
        $handler(new RunJobStepMessage($this->run, 2));

        $run = $runs->get($this->run) ?? self::fail('Run is gone');
        self::assertEquals(['total' => 4, 'done' => 4], $run['progress']);
        self::assertSame('Done', $run['message']);
        self::assertSame(1, $run['warningCount']);
        self::assertStringContainsString('no longer exists', $run['warnings'][0]);
        $log = (string) file_get_contents($this->service(RunLog::class)->path($this->run));
        self::assertStringContainsString('Step prepare', $log);
        self::assertStringContainsString('/job-runner-class-test/a', $log);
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
