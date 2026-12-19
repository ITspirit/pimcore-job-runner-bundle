<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Controller\JobRunnerController;
use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\DependencyInjection\Configuration;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Installer;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\User as PimcoreUser;
use Pimcore\Security\User\User;
use Pimcore\Test\KernelTestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** Studio API of the Job Runner: permissions, start form, presets, run again, input objects (bundle ADR 0002/0003). */
final class JobRunnerControllerTest extends KernelTestCase
{
    private const string JOB_NAME = 'job-runner-controller-test';

    private const string SELECTION_FOLDER = '/job-runner-selection-test';

    private ?PimcoreUser $user = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->cleanUp();
        TestClass::ensure();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testViewersSeeButCannotStartOrDefine(): void
    {
        $controller = $this->controller([Installer::VIEW]);
        (new JobDefinitionRepository())->save(JobDefinition::fromArray('viewer-test', ['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'arguments' => '--secret=1', 'parameters' => ['greeting' => ['value' => 'token', 'fixed' => true]], 'loggers' => [['type' => 'email', 'to' => ['ops@example.com']]]]));

        self::assertSame(['execute' => false, 'define' => false, 'admin' => false], $this->json($controller->definitions())['permissions']);
        // fixed arguments and values, e-mail addresses and access lists only for who defines jobs
        $seen = array_column($this->json($controller->definitions())['definitions'], null, 'id')['viewer-test'];
        self::assertSame(['', [], []], [$seen['arguments'], $seen['parameters'], $seen['loggers']]);
        self::assertSame('--secret=1', array_column($this->json($this->controller([Installer::VIEW, Installer::DEFINE], name: self::JOB_NAME.'-2')->definitions())['definitions'], null, 'id')['viewer-test']['arguments']);
        foreach ([
            fn () => $controller->start(new Request(), 'x'),
            fn () => $controller->saveDefinition($this->request(['name' => 'x'])),
            fn () => $controller->form('x'),
        ] as $call) {
            try {
                $call();
                self::fail('Allowed without permission');
            } catch (AccessDeniedHttpException) {
            }
        }
    }

    public function testStartFormPresetsAndRunAgain(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE]);
        $id = $this->json($controller->saveDefinition($this->request([
            'name' => self::JOB_NAME,
            'command' => 'job-runner:demo',
            'maxParallel' => 0,
            'arguments' => '--seconds=0',
            'parameters' => ['seconds' => ['fixed' => true], 'greeting' => ['label' => 'Greeting', 'value' => 'Hi']],
        ])))['id'];

        $form = $this->json($controller->form($id));
        self::assertSame(['greeting', 'tag', 'warn', 'fail'], array_column($form['parameters'], 'name'));
        self::assertSame(['Greeting', 'Hi'], [$form['parameters'][0]['label'], $form['parameters'][0]['default']]);

        $invalid = $controller->savePreset($this->request(['name' => 'Bad', 'values' => ['nope' => 1]]), $id);
        self::assertSame(400, $invalid->getStatusCode());
        self::assertSame(['message' => 'job-runner.error.parameter-unknown', 'params' => ['name' => 'nope']], $this->json($invalid));
        self::assertSame([['name' => 'Tagged', 'values' => ['tag' => ['x']]]], $this->json($controller->savePreset($this->request(['name' => 'Tagged', 'values' => ['tag' => ['x']]]), $id)));

        $run = $this->json($controller->start($this->request(['values' => ['tag' => ['x']]]), $id))['run'];
        $again = $this->json($controller->rerun($run))['run'];
        self::assertNotSame($run, $again);
        self::assertEquals(['tag' => ['x']], $this->json($controller->run(new Request(), $again))['values']);
        self::assertSame('job-runner:demo --seconds=0 --tag=x -- Hi', $this->json($controller->run(new Request(), $again))['command']);
    }

    public function testInputObjectsAreCreatedInTheJobsFolderAndOffered(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], admin: true);
        $id = $this->json($controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo',
            'maxParallel' => 0, 'inputClass' => TestClass::NAME])))['id'];

        $input = $this->json($controller->createInput($this->request(['key' => 'Mine']), $id));

        self::assertSame(JobRunnerController::INPUT_FOLDER.'/'.self::JOB_NAME.'/Mine', $input['path']);
        $form = $this->json($controller->form($id));
        self::assertSame([], $form['parameters']);
        self::assertContains($input['id'], array_column($form['inputs'], 'id'));
        self::assertSame('job-runner.error.input-incomplete', $this->json($controller->start($this->request(['input' => $input['id']]), $id))['message']);
        self::assertSame([['id' => $id, 'name' => self::JOB_NAME, 'inputClass' => TestClass::NAME]], array_values(array_filter($this->json($controller->inputJobs()), static fn (array $job) => $job['id'] === $id)));
    }

    public function testAccessPerJobLimitsWhoSeesAndStartsJobsAndRuns(): void
    {
        $role = PimcoreUser\Role::create(['parentId' => 0, 'name' => self::JOB_NAME]);
        $definer = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], roles: [(int) $role->getId()]);
        $limited = $this->json($definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'access' => ['execute' => [$role->getId()]]])))['id'];
        $open = $this->json($definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'arguments' => '--seconds=0'])))['id'];
        $limitedRun = $this->json($definer->start(new Request(), $limited))['run'];

        $outsider = $this->controller([Installer::VIEW, Installer::EXECUTE], name: self::JOB_NAME.'-2');
        $visible = array_column($this->json($outsider->definitions())['definitions'], 'id');
        self::assertContains($open, $visible);
        self::assertNotContains($limited, $visible);
        $ownRun = $this->json($outsider->start(new Request(), $open))['run'];
        // the command line with the fixed arguments only for who defines jobs (ADR-0019)
        self::assertSame('job-runner:demo', $this->json($outsider->run(new Request(), $ownRun))['command']);
        self::assertSame('job-runner:demo --seconds=0', $this->json($definer->run(new Request(), $ownRun))['command']);
        self::assertSame(['job-runner:demo'], array_values(array_unique(array_column($this->json($outsider->runs(new Request()))['runs'], 'command'))));
        $runs = array_column($this->json($outsider->runs(new Request()))['runs'], 'id');
        self::assertContains($ownRun, $runs);
        self::assertNotContains($limitedRun, $runs);
        // pages: limit/offset, total of all visible runs
        $page = $this->json($outsider->runs(new Request(['limit' => 1, 'offset' => 0])));
        self::assertSame(\count($runs), $page['total']);
        self::assertNull($this->json($outsider->runs(new Request(['limit' => 1, 'count' => '0'])))['total']);
        self::assertSame([$runs[0]], array_column($page['runs'], 'id'));
        self::assertCount(\count($runs) - 1, $this->json($outsider->runs(new Request(['limit' => 100, 'offset' => 1])))['runs']);
        foreach ([fn () => $outsider->start(new Request(), $limited), fn () => $outsider->rerun($limitedRun)] as $call) {
            try {
                $call();
                self::fail('Started without access');
            } catch (AccessDeniedHttpException) {
            }
        }
        try {
            $outsider->run(new Request(), $limitedRun);
            self::fail('Run of a hidden job shown');
        } catch (NotFoundHttpException) {
        }

        $member = $this->controller([Installer::VIEW, Installer::EXECUTE], roles: [(int) $role->getId()], name: self::JOB_NAME.'-2');
        $definitions = array_column($this->json($member->definitions())['definitions'], null, 'id');
        self::assertTrue($definitions[$limited]['canExecute']);
        self::assertIsInt($this->json($member->start(new Request(), $limited))['run']);
    }

    public function testConfiguredJobsAreReadOnlyAndJobsMoveByExportAndImport(): void
    {
        $configured = ['configured-test' => ['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'loggers' => [['type' => 'notification', 'recipients' => ['admin']]], 'access' => ['execute' => ['admin']]]];
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], configured: $configured);
        $admin = (int) PimcoreUser::getByName('admin')?->getId();

        $definition = array_column($this->json($controller->definitions())['definitions'], null, 'id')['configured-test'];
        self::assertTrue($definition['readOnly']);
        self::assertSame([$admin], $definition['loggers'][0]['recipients']);
        foreach ([
            fn () => $controller->saveDefinition($this->request(['name' => 'x', 'command' => 'job-runner:demo']), 'configured-test'),
            fn () => $controller->deleteDefinition('configured-test'),
            fn () => $controller->savePreset($this->request(['name' => 'p', 'values' => []]), 'configured-test'),
            fn () => $controller->importDefinitions($this->request(['id' => 'configured-test', 'name' => 'x', 'command' => 'job-runner:demo'])),
        ] as $call) {
            try {
                $call();
                self::fail('Configured job changed');
            } catch (ConflictHttpException $e) {
                self::assertSame('job-runner.error.read-only', $e->getMessage());
            }
        }

        $export = $this->json($controller->exportDefinition('configured-test'));
        self::assertSame(['admin'], $export['loggers'][0]['recipients']);
        self::assertSame(['view' => [], 'execute' => ['admin']], $export['access']);
        self::assertArrayNotHasKey('readOnly', $export);

        $export['loggers'][0]['recipients'][] = 'no-such-user';
        $result = $this->json($controller->importDefinitions($this->request([['id' => 'imported-test'] + $export])));
        self::assertSame(['imported' => [self::JOB_NAME], 'unknown' => ['no-such-user']], $result);
        $imported = (new JobDefinitionRepository())->get('imported-test');
        self::assertNotNull($imported);
        self::assertFalse($imported->readOnly);
        self::assertSame([$admin], $imported->loggers[0]['recipients'] ?? null);
        self::assertSame([$admin], $imported->access['execute']);
        (new JobDefinitionRepository())->delete('imported-test');
    }

    public function testAccessListsWithUnknownUsersOrRolesNeverOpenAJobToEveryone(): void
    {
        $role = PimcoreUser\Role::create(['parentId' => 0, 'name' => self::JOB_NAME.'-role']); // not the name of a user: names are looked up as user first
        // configured jobs: the names that do not exist (yet) stay a limit, the others keep working
        $configured = [
            'configured-test' => ['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'access' => ['execute' => ['no-such-role']]],
            'configured-test-2' => ['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'access' => ['execute' => ['no-such-role', self::JOB_NAME.'-role']]],
            'configured-test-3' => ['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'access' => ['view' => ['no-such-role']]],
        ];
        $definer = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], configured: $configured);
        $seen = array_column($this->json($definer->definitions())['definitions'], null, 'id');
        self::assertSame(['view' => [], 'execute' => ['no-such-role']], $seen['configured-test']['accessUnresolved']);
        self::assertSame(['view' => [], 'execute' => [(int) $role->getId()]], $seen['configured-test-2']['access']);
        self::assertSame(['view' => [], 'execute' => [self::JOB_NAME.'-role', 'no-such-role']], $this->json($definer->exportDefinition('configured-test-2'))['access']); // existing ones first

        $outsider = $this->controller([Installer::VIEW, Installer::EXECUTE], name: self::JOB_NAME.'-2', configured: $configured);
        self::assertSame([], array_intersect(array_keys($configured), array_column($this->json($outsider->definitions())['definitions'], 'id')));
        foreach (array_keys($configured) as $id) {
            try {
                $outsider->start(new Request(), $id);
                self::fail('Started '.$id.' without access');
            } catch (AccessDeniedHttpException|NotFoundHttpException) {
            }
        }
        $member = $this->controller([Installer::VIEW, Installer::EXECUTE], roles: [(int) $role->getId()], name: self::JOB_NAME.'-2', configured: $configured);
        $forMember = array_column($this->json($member->definitions())['definitions'], null, 'id');
        self::assertSame(['configured-test-2'], array_values(array_intersect(array_keys($configured), array_keys($forMember))));
        self::assertTrue($forMember['configured-test-2']['canExecute']);
        self::assertSame(JobDefinition::NO_ACCESS_LIMIT, $forMember['configured-test-2']['accessUnresolved']);

        // import: refused as a whole, nothing is saved
        $refused = $definer->importDefinitions($this->request([
            ['id' => 'imported-test', 'name' => self::JOB_NAME, 'command' => 'job-runner:demo'],
            ['id' => 'imported-test-2', 'name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'access' => ['execute' => ['no-such-role', self::JOB_NAME.'-role'], 'view' => [999999]]],
        ]));
        self::assertSame(400, $refused->getStatusCode());
        self::assertSame(['message' => 'job-runner.error.import-access-unknown', 'params' => ['names' => '#999999, no-such-role']], $this->json($refused));
        self::assertNull((new JobDefinitionRepository())->get('imported-test'));
        self::assertNull((new JobDefinitionRepository())->get('imported-test-2'));

        // access lists of the wrong shape and misspelt keys: refused, not read as "no limit" (ADR-0025)
        foreach ([['access' => ['execut' => [self::JOB_NAME.'-role']]], ['access' => self::JOB_NAME.'-role'], ['access' => ['execute' => self::JOB_NAME.'-role']]] as $malformed) {
            try {
                $definer->importDefinitions($this->request(['id' => 'imported-test', 'name' => self::JOB_NAME, 'command' => 'job-runner:demo'] + $malformed));
                self::fail('Imported '.json_encode($malformed));
            } catch (BadRequestHttpException $e) {
                self::assertSame('job-runner.error.access-invalid', $e->getMessage());
            }
            try {
                $definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo'] + $malformed));
                self::fail('Saved '.json_encode($malformed));
            } catch (BadRequestHttpException $e) {
                self::assertSame('job-runner.error.access-invalid', $e->getMessage());
            }
        }
        try {
            $definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'access' => ['execute' => [self::JOB_NAME.'-role']]]));
            self::fail('Saved an access list of names: Studio sends ids');
        } catch (BadRequestHttpException $e) {
            self::assertSame('job-runner.error.access-invalid', $e->getMessage());
        }
        $misspelt = $definer->importDefinitions($this->request(['id' => 'imported-test', 'name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'acess' => ['execute' => [self::JOB_NAME.'-role']]]));
        self::assertSame(['message' => 'job-runner.error.import-keys-unknown', 'params' => ['names' => 'acess']], $this->json($misspelt));
        self::assertNull((new JobDefinitionRepository())->get('imported-test'));

        // a user or role deleted later: the list keeps limiting the job, the export keeps the entry
        $leaving = PimcoreUser::create(['parentId' => 0, 'name' => self::JOB_NAME.'-3', 'active' => true]);
        $leavingId = (int) $leaving->getId();
        $id = $this->json($definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0, 'access' => ['execute' => [$leavingId]]])))['id'];
        $leaving->delete();
        self::assertNotContains($id, array_column($this->json($outsider->definitions())['definitions'], 'id'));
        $export = $this->json($definer->exportDefinition($id));
        self::assertSame(['view' => [], 'execute' => ['#'.$leavingId]], $export['access']);
        self::assertSame(400, $definer->importDefinitions($this->request(['id' => 'imported-test'] + $export))->getStatusCode());
    }

    public function testContextJobsUploadsAndStartingForAnElement(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], admin: true);
        try {
            $controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo-parameters', 'context' => ['types' => ['object'], 'parameter' => 'nope']]));
            self::fail('Saved with unknown context parameter');
        } catch (BadRequestHttpException $e) {
            self::assertSame('job-runner.error.context-parameter', $e->getMessage());
        }
        $id = $this->json($controller->saveDefinition($this->request([
            'name' => self::JOB_NAME, 'command' => 'job-runner:demo-parameters', 'maxParallel' => 0,
            'context' => ['types' => ['object'], 'parameter' => 'element'], 'parameters' => ['mode' => ['value' => 'full']],
        ])))['id'];

        self::assertContains($id, array_column($this->json($controller->contextJobs()), 'id'));

        $run = $this->json($controller->start($this->request(['element' => ['type' => 'object', 'id' => 1]]), $id))['run'];
        self::assertSame('/', $this->json($controller->run(new Request(), $run))['element']['path']);

        $file = (string) tempnam(sys_get_temp_dir(), 'job-runner-upload');
        file_put_contents($file, 'x');
        $request = new Request();
        $request->files->set('file', new UploadedFile($file, 'list.csv', null, null, true));
        $upload = $this->json($controller->upload($request));
        self::assertSame('list.csv', $upload['name']);
        self::assertNotNull(\Pimcore::getContainer()->get(RunFiles::class)->uploadPath($upload['token']));
        @unlink($file);
    }

    public function testUploadsBelongToTheUserAndToAJobWithAFileField(): void
    {
        $definer = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE]);
        $withFile = $this->json($definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo-parameters', 'maxParallel' => 0, 'parameters' => ['mode' => ['value' => 'full']]])))['id'];
        $withoutFile = $this->json($definer->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0])))['id'];
        $uploader = $this->controller([Installer::VIEW, Installer::EXECUTE], name: self::JOB_NAME.'-2');
        $upload = function (JobRunnerController $controller, ?string $definition): JsonResponse {
            $file = (string) tempnam(sys_get_temp_dir(), 'job-runner-upload');
            file_put_contents($file, 'x');
            $request = new Request(null === $definition ? [] : ['definition' => $definition]);
            $request->files->set('file', new UploadedFile($file, 'list.csv', null, null, true));

            return $controller->upload($request);
        };

        foreach ([[null, AccessDeniedHttpException::class], [$withoutFile, BadRequestHttpException::class]] as [$definition, $exception]) {
            try {
                $upload($uploader, $definition);
                self::fail('Upload accepted');
            } catch (AccessDeniedHttpException|BadRequestHttpException $e) {
                self::assertInstanceOf($exception, $e);
            }
        }
        $token = $this->json($upload($uploader, $withFile))['token'];

        // limits: type of the field, size of a file, space of all uploads (ADR-0023)
        $typed = function (JobRunnerController $controller, string $name, string $content = 'x') use ($withFile): JsonResponse {
            $file = (string) tempnam(sys_get_temp_dir(), 'job-runner-upload');
            file_put_contents($file, $content);
            $request = new Request(['definition' => $withFile, 'parameter' => 'file']);
            $request->files->set('file', new UploadedFile($file, $name, null, null, true));

            return $controller->upload($request);
        };
        self::assertSame(['message' => 'job-runner.error.upload-type', 'params' => ['types' => 'csv, txt']], $this->json($typed($uploader, 'script.php')));
        self::assertSame(['message' => 'job-runner.error.upload-type', 'params' => ['types' => 'csv, txt']], $this->json($typed($uploader, 'list.csv.exe')));
        $small = $this->controller([Installer::VIEW, Installer::EXECUTE], name: self::JOB_NAME.'-2', maxUploadBytes: 3);
        self::assertSame('job-runner.error.upload-too-large', $this->json($typed($small, 'list.csv', 'four'))['message']);
        self::assertArrayHasKey('token', $this->json($typed($small, 'list.csv', 'abc')));
        $used = \Pimcore::getContainer()->get(RunRepository::class)->uploadBytes();
        $full = $this->controller([Installer::VIEW, Installer::EXECUTE], name: self::JOB_NAME.'-2', uploadsTotalBytes: $used + 1);
        try {
            $typed($full, 'list.csv', 'ab');
            self::fail('Upload beyond the space for uploads accepted');
        } catch (BadRequestHttpException $e) {
            self::assertSame('job-runner.error.upload-space', $e->getMessage());
        }
        self::assertArrayHasKey('token', $this->json($typed($full, 'list.csv', 'a')));

        self::assertIsInt($this->json($uploader->start($this->request(['values' => ['file' => $token]]), $withFile))['run']);
        $other = $definer->start($this->request(['values' => ['file' => $token]]), $withFile); // someone else's upload
        self::assertSame(400, $other->getStatusCode());
        self::assertSame('job-runner.error.parameter-invalid', $this->json($other)['message']);
    }

    public function testTheOverviewCountsRunningQueuedAndFailedRuns(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE]);
        $id = $this->json($controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0])))['id'];
        $before = $this->json($controller->overview());
        $runs = [];
        foreach (['running', 'failed', 'not_started'] as $state) {
            $runs[$state] = $this->json($controller->start(new Request(), $id))['run'];
            Db::get()->executeStatement('UPDATE generic_execution_engine_job_run SET state = ? WHERE id = ?', [$state, $runs[$state]]);
        }

        $overview = $this->json($controller->overview());
        self::assertSame($before['running'] + 1, $overview['running']);
        self::assertSame($before['queued'] + 1, $overview['queued']);
        self::assertSame($before['errors'] + 1, $overview['errors']);
        self::assertSame($runs['failed'], $overview['recentErrors'][0]['id']);
        self::assertContains($runs['not_started'], array_column($overview['active'], 'id'));
    }

    public function testAdminsDeleteEndedRunsByStateJobAndAge(): void
    {
        try {
            $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE])->deleteRuns($this->request(['states' => ['finished']]));
            self::fail('Deleted without job_runner_admin');
        } catch (AccessDeniedHttpException) {
        }
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE, Installer::ADMIN]);
        try {
            $controller->deleteRuns($this->request(['states' => []]));
            self::fail('Deleted without states');
        } catch (BadRequestHttpException $e) {
            self::assertSame('job-runner.error.states-missing', $e->getMessage());
        }

        $id = $this->json($controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'maxParallel' => 0])))['id'];
        $definition = (new JobDefinitionRepository())->get($id) ?? self::fail('not saved');
        $runs = [UnqueuedAgent::starter()->start($definition, null), UnqueuedAgent::starter()->start($definition, null), UnqueuedAgent::starter()->start($definition, null)];
        $db = Db::get();
        $db->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished', modificationDate = ? WHERE id = ?", [time() - 5 * 86400, $runs[0]]);
        $db->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'finished' WHERE id = ?", [$runs[1]]);
        $db->executeStatement("UPDATE generic_execution_engine_job_run SET state = 'failed' WHERE id = ?", [$runs[2]]);

        self::assertSame(['deleted' => 1, 'more' => false], $this->json($controller->deleteRuns($this->request(['states' => ['finished'], 'definition' => $id, 'days' => 3]))));
        self::assertSame(['deleted' => 1, 'more' => false], $this->json($controller->deleteRuns($this->request(['states' => ['finished', 'cancelled'], 'definition' => $id]))));
        $repository = new RunRepository($db);
        self::assertNull($repository->get($runs[1]));
        self::assertNotNull($repository->get($runs[2]));
        $repository->delete($runs[2]);
    }

    public function testSidebarIconsAreOnByDefaultAndToldToStudio(): void
    {
        self::assertSame(['left' => true, 'right' => true], \Pimcore::getContainer()?->getParameter('job_runner.sidebar_icons'));
        self::assertSame(['left' => true, 'right' => true], $this->json($this->controller([Installer::VIEW])->definitions())['sidebarIcons']);
        $processed = (new Processor())->processConfiguration(new Configuration(), [['sidebar_icons' => ['left' => false]]]);
        self::assertSame(['left' => false, 'right' => true], $processed['sidebar_icons']);
    }

    public function testCronExpressionsAreChecked(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::DEFINE]);
        $valid = $this->json($controller->cron(new Request(['expression' => ' 0 3 * * * '])));
        self::assertTrue($valid['valid']);
        self::assertCount(3, $valid['next']);
        self::assertSame('03:00', date('H:i', $valid['next'][0]));
        self::assertSame(['valid' => false, 'next' => []], $this->json($controller->cron(new Request(['expression' => '61 * * *']))));
    }

    public function testLoggersAreCheckedOnSave(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], logChannels: ['app', 'job_runner']);
        foreach ([
            'job-runner.error.email-missing' => ['type' => 'email', 'to' => []],
            'job-runner.error.email-invalid' => ['type' => 'email', 'to' => ['no mail']],
            'job-runner.error.log-channel' => ['type' => 'monolog', 'channel' => 'nope'],
        ] as $error => $logger) {
            try {
                $controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'loggers' => [$logger]]));
                self::fail('Saved: '.$error);
            } catch (BadRequestHttpException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }
        self::assertSame(['app', 'job_runner'], $this->json($controller->logChannels()));
        $id = $this->json($controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'loggers' => [['type' => 'monolog', 'channel' => 'job_runner']]])))['id'];
        self::assertSame('job_runner', (new JobDefinitionRepository())->get($id)?->loggers[0]['channel'] ?? null);
    }

    public function testJobClassesStartForTheObjectsSelectedInAListing(): void
    {
        $controller = $this->controller([Installer::VIEW, Installer::EXECUTE, Installer::DEFINE], admin: true);
        try {
            $controller->saveDefinition($this->request(['name' => self::JOB_NAME, 'command' => 'job-runner:demo', 'selection' => ['enabled' => true]]));
            self::fail('Saved a command for selections');
        } catch (BadRequestHttpException $e) {
            self::assertSame('job-runner.error.selection-job-only', $e->getMessage());
        }
        $id = $this->json($controller->saveDefinition($this->request([
            'name' => self::JOB_NAME, 'command' => 'job-runner:demo-job', 'maxParallel' => 0,
            'selection' => ['enabled' => true, 'classes' => [TestClass::NAME]],
        ])))['id'];
        self::assertContains(['id' => $id, 'name' => self::JOB_NAME, 'classes' => [TestClass::NAME]], $this->json($controller->selectionJobs()));

        $folder = DataObject\Service::createFolderByPath(self::SELECTION_FOLDER);
        $ids = [];
        foreach (['a', 'b'] as $key) {
            $plant = TestClass::create($folder, $key, $key);
            $ids[] = (int) $plant->getId();
        }

        $response = $controller->start($this->request(['selection' => $ids, 'values' => ['folder' => '/']]), $id);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $run = $this->json($response)['run'];
        $context = \Pimcore::getContainer()->get(RunRepository::class)->context($run);
        self::assertSame($ids, $context['selection']);
        self::assertEquals(['total' => 4], $context['progress']); // prepare + 2 selected objects + finish, not elements()
        $again = $this->json($controller->rerun($run))['run'];
        self::assertSame($ids, \Pimcore::getContainer()->get(RunRepository::class)->context($again)['selection']);

        // only objects of the job's classes
        $response = $controller->start($this->request(['selection' => [$folder->getId()], 'values' => ['folder' => '/']]), $id);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('job-runner.error.selection-invalid', $this->json($response)['message']);
    }

    /**
     * @param list<string>                        $permissions
     * @param list<int>                           $roles
     * @param array<string, array<string, mixed>> $configured  definitions of the configuration
     * @param list<string>                        $logChannels
     */
    private function controller(array $permissions, bool $admin = false, array $roles = [], string $name = self::JOB_NAME, array $configured = [], array $logChannels = [], int $maxUploadBytes = 0, int $uploadsTotalBytes = 0): JobRunnerController
    {
        $pimcoreUser = PimcoreUser::getByName($name) ?? PimcoreUser::create(['parentId' => 0, 'name' => $name, 'active' => true, 'admin' => $admin]);
        $pimcoreUser->setPermissions($permissions);
        $pimcoreUser->setRoles($roles);
        $pimcoreUser->save();
        $this->user ??= $pimcoreUser;
        $user = new User($pimcoreUser);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'test', $user->getRoles()));
        $container = new Container();
        $container->set('security.token_storage', $tokenStorage);
        $starter = UnqueuedAgent::starter();
        $service = static fn (string $class) => \Pimcore::getContainer()->get($class);
        $controller = new JobRunnerController(
            new JobDefinitionRepository($configured),
            $service(CommandCatalog::class),
            $starter,
            $service(RunRepository::class),
            $service(RunLog::class),
            $service(RunFiles::class),
            (new \ReflectionProperty(JobStarter::class, 'agent'))->getValue($starter),
            $logChannels,
            locks: new LockFactory(new InMemoryStore()),
            maxUploadBytes: $maxUploadBytes,
            uploadsTotalBytes: $uploadsTotalBytes,
        );
        $controller->setContainer($container);

        return $controller;
    }

    /** @param array<mixed> $data */
    private function request(array $data): Request
    {
        return new Request([], [], [], [], [], [], json_encode($data, \JSON_THROW_ON_ERROR));
    }

    /** @return array<mixed> */
    private function json(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function cleanUp(): void
    {
        $repository = new JobDefinitionRepository();
        foreach ($repository->all() as $definition) {
            if (self::JOB_NAME === $definition->name) {
                $repository->delete($definition->id);
                Db::get()->executeStatement("DELETE FROM generic_execution_engine_job_run WHERE executionContext = 'job_runner' AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.definition')) = ?", [$definition->id]);
            }
        }
        DataObject::getByPath(JobRunnerController::INPUT_FOLDER.'/'.self::JOB_NAME)?->delete();
        DataObject::getByPath(self::SELECTION_FOLDER)?->delete();
        PimcoreUser::getByName(self::JOB_NAME)?->delete();
        PimcoreUser::getByName(self::JOB_NAME.'-2')?->delete();
        PimcoreUser::getByName(self::JOB_NAME.'-3')?->delete();
        Db::get()->executeStatement('DELETE FROM job_runner_upload');
        (new JobDefinitionRepository())->delete('imported-test');
        (new JobDefinitionRepository())->delete('imported-test-2');
        PimcoreUser\Role::getByName(self::JOB_NAME)?->delete();
        PimcoreUser\Role::getByName(self::JOB_NAME.'-role')?->delete();
        Db::get()->executeStatement("DELETE FROM generic_execution_engine_job_run WHERE executionContext = 'job_runner' AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.definition')) = 'configured-test'");
        $this->user = null;
    }
}
