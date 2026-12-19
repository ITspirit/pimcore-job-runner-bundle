<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\User;
use Pimcore\Test\KernelTestCase;

/** #[JobParameter] fields and starting from an element's context menu (bundle ADR 0007). */
final class JobParametersTest extends KernelTestCase
{
    private const string COMMAND = 'job-runner:demo-parameters';

    /** @var list<int> */
    private array $runIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        TestClass::ensure();
    }

    protected function tearDown(): void
    {
        foreach ($this->runIds as $id) {
            $this->service(RunRepository::class)->delete($id);
        }
        DataObject::getByPath('/job-runner-parameters-test')?->delete();
        Db::get()->executeStatement('DELETE FROM generic_execution_engine_job_run WHERE jobName = ?', ['Parameters test']);
        parent::tearDown();
    }

    public function testTheCommandsAttributesDescribeTheFields(): void
    {
        $parameters = array_column($this->service(CommandCatalog::class)->parameters(self::COMMAND), null, 'name');

        self::assertSame('Mode', $parameters['mode']['label']);
        self::assertTrue($parameters['mode']['required']);
        self::assertSame(['type' => 'select', 'options' => [['value' => 'full', 'label' => 'Full export'], ['value' => 'delta', 'label' => 'Changes only']]], $parameters['mode']['input']);
        self::assertSame(['type' => 'number', 'min' => 1, 'max' => 1000], $parameters['limit']['input']);
        self::assertSame(['type' => 'folder', 'elementType' => 'asset'], $parameters['folder']['input']);
        self::assertContains(['value' => TestClass::NAME, 'label' => TestClass::NAME], $parameters['class']['input']['options']);
        self::assertContains('en', array_column($parameters['language']['input']['options'], 'value'));
        self::assertSame('array', $parameters['language']['type']);
    }

    public function testElementsAndFoldersTheStarterMayNotSeeAreRejected(): void
    {
        $object = DataObject\Service::createFolderByPath('/job-runner-parameters-test');
        $user = User::create(['parentId' => 0, 'name' => 'job-runner-parameters-test', 'active' => true]); // no workspaces: sees nothing
        try {
            foreach ([['element' => $object->getId()], ['folder' => '/job-runner-parameters-test']] as $values) {
                try {
                    $this->start(['mode' => 'full', ...$values], (int) $user->getId());
                    self::fail('Started with an element the user may not see');
                } catch (InvalidInput $e) {
                    self::assertSame('job-runner.error.parameter-invalid', $e->getMessage());
                }
            }
            $this->start(['mode' => 'full', 'element' => $object->getId()]); // scheduled (no user): not checked
        } finally {
            $user->delete();
        }
    }

    public function testElementsFoldersAndUploadsAreResolvedForTheCommand(): void
    {
        $object = DataObject\Service::createFolderByPath('/job-runner-parameters-test');
        $source = (string) tempnam(sys_get_temp_dir(), 'job-runner-upload');
        file_put_contents($source, 'abc');
        $token = $this->service(RunFiles::class)->storeUpload($source, 'Import (1).csv');
        unlink($source);

        $run = $this->start(['mode' => 'full', 'element' => $object->getId(), 'folder' => '/', 'file' => $token]);

        $context = $this->service(RunRepository::class)->context($run);
        self::assertContains('--element='.$object->getId(), $context['arguments']);
        self::assertContains('--folder=/', $context['arguments']);
        self::assertContains('--file='.$this->service(RunFiles::class)->uploadPath($token), $context['arguments']);
        self::assertSame($token, $context['values']['file']); // run again uses the upload again
        self::assertStringEndsWith('/Import _1_.csv', (string) $this->service(RunFiles::class)->uploadPath($token));

        foreach ([['element' => \PHP_INT_MAX], ['folder' => '/no-such-folder'], ['file' => 'abc/def.csv']] as $values) {
            try {
                $this->start(['mode' => 'full', ...$values]);
                self::fail('Accepted '.json_encode($values));
            } catch (InvalidInput $e) {
                self::assertSame('job-runner.error.parameter-invalid', $e->getMessage());
            }
        }
    }

    public function testAFixedUploadOfTheDefinitionReachesTheCommandAsItsPath(): void
    {
        $source = (string) tempnam(sys_get_temp_dir(), 'job-runner-upload');
        file_put_contents($source, 'abc');
        $token = $this->service(RunFiles::class)->storeUpload($source, 'fixed.csv');
        unlink($source);
        $path = (string) $this->service(RunFiles::class)->uploadPath($token);
        $definition = $this->definition(['parameters' => ['mode' => ['value' => 'full'], 'file' => ['value' => $token, 'fixed' => true], 'limit' => ['value' => '7', 'fixed' => true]]]);

        // what the starter gives for a fixed parameter does not count - not even its check
        $run = UnqueuedAgent::starter()->start($definition, null, ['file' => 'no/such-upload.csv', 'limit' => '500']);
        $this->runIds[] = $run;

        $context = $this->service(RunRepository::class)->context($run);
        self::assertContains('--file='.$path, $context['arguments']);
        self::assertNotContains('--file='.$token, $context['arguments']);
        self::assertContains('--limit=7', $context['arguments']);
        // the same values for every kind of job: JobContext::effectiveParameters()
        self::assertSame($path, $context['effective']['file']);
        self::assertSame('7', $context['effective']['limit']);
        self::assertSame('full', $context['effective']['mode']);
        self::assertSame($context['effective'], $this->service(\Itspirit\JobRunnerBundle\JobContext::class)->forRun($run)->effectiveParameters());
    }

    public function testAJobStartsForTheElementOfItsContextMenu(): void
    {
        $folder = DataObject\Service::createFolderByPath('/job-runner-parameters-test');
        $definition = $this->definition(['context' => ['types' => ['object'], 'parameter' => 'element'], 'parameters' => ['mode' => ['value' => 'delta']]]);
        self::assertTrue($definition->offersFor($folder));
        self::assertFalse($this->definition(['context' => ['types' => ['object'], 'classes' => [TestClass::NAME], 'parameter' => 'element']])->offersFor($folder));
        self::assertFalse($definition->offersFor(Asset::getById(1) ?? self::fail('No asset root')));

        $run = UnqueuedAgent::starter()->start($definition, null, element: $folder);
        $this->runIds[] = $run;

        $context = $this->service(RunRepository::class)->context($run);
        self::assertEquals(['type' => 'object', 'id' => $folder->getId(), 'path' => '/job-runner-parameters-test'], $context['element']);
        self::assertContains('--element='.$folder->getId(), $context['arguments']);
        self::assertContains('--mode=delta', $context['arguments']);

        $this->expectExceptionMessage('job-runner.error.context-invalid');
        UnqueuedAgent::starter()->start($definition, null, element: Asset::getById(1));
    }

    /** @param array<string, mixed> $values */
    private function start(array $values, ?int $userId = null): int
    {
        $run = UnqueuedAgent::starter()->start($this->definition(), $userId, $values);
        $this->runIds[] = $run;

        return $run;
    }

    /** @param array<string, mixed> $data */
    private function definition(array $data = []): JobDefinition
    {
        return JobDefinition::fromArray('parameters-test', ['name' => 'Parameters test', 'command' => self::COMMAND, 'maxParallel' => 0, ...$data]);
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
