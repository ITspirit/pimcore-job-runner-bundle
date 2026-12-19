<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Controller;

use Cron\CronExpression;
use Itspirit\JobRunnerBundle\Attribute\JobParameter;
use Itspirit\JobRunnerBundle\Definition\DefinitionTransfer;
use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\CommandCatalog;
use Itspirit\JobRunnerBundle\Execution\CommandLine;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Installer;
use Itspirit\JobRunnerBundle\Run\EmailRecipientPolicy;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Itspirit\JobRunnerBundle\Run\RunView;
use Itspirit\JobRunnerBundle\Schedule\ScheduleTickHandler;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\User;
use Pimcore\Security\User\User as SecurityUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Studio API of the Job Runner. Permissions: job_runner_view (see),
 * job_runner_execute (start, cancel own runs), job_runner_define (edit
 * definitions and presets), job_runner_admin (everything, cancel any run).
 * Errors of the start input are 400 {message: translation key, params}.
 */
#[Route('/job-runner', name: 'job_runner_')] // below Studio's API prefix (config/routes.yaml)
final class JobRunnerController extends AbstractController
{
    /** Folder below which new input objects are created (one subfolder per job). */
    public const string INPUT_FOLDER = '/Job Runner';

    private const int MAX_INPUTS = 500;

    /** Pages of MAX_INPUTS objects read at most for the input objects of a start form (permissions are checked in PHP). */
    private const int MAX_INPUT_PAGES = 20;

    /** Objects selected in a listing a job can be started for at once. */
    public const int MAX_SELECTION = 10000;

    /** Runs deleted by one "delete runs" request - the rest with the next one. */
    public const int MAX_DELETE = 5000;

    /** Uploads for file parameters per user within a day. */
    public const int MAX_UPLOADS_PER_DAY = 50;

    /** Runs shown per list of the overview. */
    private const int OVERVIEW_LIST = 5;

    public function __construct(
        private readonly JobDefinitionRepository $definitions,
        private readonly CommandCatalog $commands,
        private readonly JobStarter $starter,
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly RunFiles $files,
        private readonly JobExecutionAgentInterface $agent,
        /** @var list<string> monolog channels for loggers of type monolog (LogChannelPass) */
        private readonly array $logChannels = [],
        /** @var array{left: bool, right: bool} Job Runner icons in Studio's sidebars (job_runner.sidebar_icons) */
        private readonly array $sidebarIcons = ['left' => true, 'right' => true],
        private readonly EmailRecipientPolicy $emails = new EmailRecipientPolicy(),
        private readonly ?LockFactory $locks = null,
        /** @var int largest upload in bytes, 0 = PHP's limits only (job_runner.max_upload_size) */
        private readonly int $maxUploadBytes = 0,
        /** @var int bytes all kept uploads may take, 0 = no limit (job_runner.uploads_total_size) */
        private readonly int $uploadsTotalBytes = 0,
    ) {
    }

    /** Whether a cron expression is valid, and its next 3 times (Unix timestamps). */
    #[Route('/cron', name: 'cron', methods: ['GET'])]
    public function cron(Request $request): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $expression = trim((string) $request->query->get('expression', ''));
        if (!CronExpression::isValidExpression($expression)) {
            return new JsonResponse(['valid' => false, 'next' => []]);
        }

        return new JsonResponse(['valid' => true, 'next' => array_map(static fn (\DateTime $date) => $date->getTimestamp(), (new CronExpression($expression))->getMultipleRunDates(3))]);
    }

    /** Monolog channels a logger can write to. */
    #[Route('/log-channels', name: 'log_channels', methods: ['GET'])]
    public function logChannels(): JsonResponse
    {
        $this->user(Installer::DEFINE);

        return new JsonResponse($this->logChannels);
    }

    /** Definitions plus what the user may do (the UI shows buttons accordingly). */
    #[Route('/definitions', name: 'definitions', methods: ['GET'])]
    public function definitions(): JsonResponse
    {
        $user = $this->user(Installer::VIEW);
        $visible = array_filter($this->definitions->all(), static fn (JobDefinition $definition) => $definition->canView($user));

        return new JsonResponse([
            'definitions' => array_values(array_map(static fn (JobDefinition $definition) => [
                ...$definition->toArray(),
                // only who defines jobs sees fixed arguments and values, presets, loggers (e-mail addresses) and access lists (the start form gets what it needs from /form)
                ...(self::defines($user) ? [] : ['arguments' => '', 'parameters' => [], 'presets' => [], 'loggers' => [], 'access' => JobDefinition::NO_ACCESS_LIMIT, 'accessUnresolved' => JobDefinition::NO_ACCESS_LIMIT]),
                'nextRun' => ScheduleTickHandler::nextRun($definition),
                'canExecute' => $definition->canExecute($user),
            ], $visible)),
            'userId' => $user->getId(),
            'permissions' => [
                'execute' => $user->isAllowed(Installer::EXECUTE),
                'define' => $user->isAllowed(Installer::DEFINE),
                'admin' => $user->isAllowed(Installer::ADMIN),
            ],
            'sidebarIcons' => $this->sidebarIcons,
        ]);
    }

    /** Active users and roles a definition can notify. */
    #[Route('/recipients', name: 'recipients', methods: ['GET'])]
    public function recipients(): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $recipients = [];
        foreach ((new User\Listing())->load() as $user) {
            if ($user->isActive() && '' !== (string) $user->getName() && 'system' !== $user->getName()) {
                $recipients[] = ['id' => $user->getId(), 'type' => 'user', 'name' => $user->getName()];
            }
        }
        foreach ((new User\Role\Listing())->load() as $role) {
            $recipients[] = ['id' => $role->getId(), 'type' => 'role', 'name' => $role->getName()];
        }

        return new JsonResponse($recipients);
    }

    /** Commands a definition may use (job_runner.allowed_commands). */
    #[Route('/commands', name: 'commands', methods: ['GET'])]
    public function commands(): JsonResponse
    {
        $this->user(Installer::DEFINE);

        return new JsonResponse(array_map(fn (string $name, string $description) => ['name' => $name, 'description' => $description, 'type' => $this->commands->type($name)], array_keys($this->commands->commands()), $this->commands->commands()));
    }

    /** Arguments and options of a command (?command=...). */
    #[Route('/commands/parameters', name: 'command_parameters', methods: ['GET'])]
    public function commandParameters(Request $request): JsonResponse
    {
        $this->user(Installer::DEFINE);

        return $this->invalidInputAware(fn () => $this->commands->parameters((string) $request->query->get('command')));
    }

    /** DataObject classes that can be the input of a job. */
    #[Route('/classes', name: 'classes', methods: ['GET'])]
    public function classes(): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $names = array_map(static fn (ClassDefinition $class) => $class->getName(), (new ClassDefinition\Listing())->load());
        sort($names, \SORT_NATURAL | \SORT_FLAG_CASE);

        return new JsonResponse($names);
    }

    #[Route('/definitions', name: 'definition_create', methods: ['POST'])]
    #[Route('/definitions/{id}', name: 'definition_update', methods: ['PUT'])]
    public function saveDefinition(Request $request, ?string $id = null): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $existing = null === $id ? null : $this->editable($id);
        $data = $request->toArray();
        $data['presets'] = $existing->presets ?? []; // presets have their own endpoints
        unset($data['readOnly'], $data['accessUnresolved']);
        // Studio sends ids; anything else must not be read as "no limit" (ADR-0025)
        if (null !== JobDefinition::accessError($data['access'] ?? null, idsOnly: true)) {
            throw new BadRequestHttpException('job-runner.error.access-invalid');
        }
        $definition = JobDefinition::fromArray($id ?? JobDefinitionRepository::newId(), $data);
        $this->validate($definition);
        $this->definitions->save($definition);

        return new JsonResponse($definition->toArray());
    }

    /** Download of the definition as JSON - users/roles by name, input object by path (DefinitionTransfer). */
    #[Route('/definitions/{id}/export', name: 'definition_export', methods: ['GET'])]
    public function exportDefinition(string $id): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $definition = $this->definition($id);
        $response = new JsonResponse(DefinitionTransfer::export($definition), 200, [], false);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'job-'.ElementService::getValidKey($definition->name, 'asset').'.json',
            'job-'.$definition->id.'.json',
        ));

        return $response;
    }

    /**
     * Import of exported definitions (one or a list): an existing job with the
     * same id is replaced, unless it comes from the configuration. Users,
     * roles and input objects not found on this system are left out and named.
     */
    #[Route('/definitions/import', name: 'definition_import', methods: ['POST'])]
    public function importDefinitions(Request $request): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $data = $request->toArray();
        // Everything is checked before anything is saved (ADR-0021).
        $definitions = [];
        $unknown = [];
        $accessUnknown = [];
        foreach (array_is_list($data) ? $data : [$data] as $entry) {
            if (!\is_array($entry)) {
                throw new BadRequestHttpException('job-runner.error.import-invalid');
            }
            // The same rules as for the configuration: no unknown keys, access lists of the right shape (ADR-0025).
            if ([] !== $keys = JobDefinition::unknownKeys($entry)) {
                return new JsonResponse(['message' => 'job-runner.error.import-keys-unknown', 'params' => ['names' => implode(', ', $keys)]], 400);
            }
            if (null !== JobDefinition::accessError($entry['access'] ?? null)) {
                throw new BadRequestHttpException('job-runner.error.access-invalid');
            }
            [$entry, $missing, $missingAccess] = DefinitionTransfer::import($entry);
            $id = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) ($entry['id'] ?? '')) ?: JobDefinitionRepository::newId();
            if ($this->definitions->get($id)?->readOnly) {
                throw new ConflictHttpException('job-runner.error.read-only');
            }
            $definition = JobDefinition::fromArray($id, $entry);
            $this->validate($definition, forImport: true);
            $definitions[] = $definition;
            $unknown = [...$unknown, ...$missing];
            $accessUnknown = [...$accessUnknown, ...$missingAccess];
        }
        // An access list that lost entries would open the job to everyone: such an import is refused.
        if ([] !== $accessUnknown) {
            return new JsonResponse(['message' => 'job-runner.error.import-access-unknown', 'params' => ['names' => implode(', ', array_unique($accessUnknown))]], 400);
        }
        foreach ($definitions as $definition) {
            $this->definitions->save($definition);
        }

        return new JsonResponse(['imported' => array_map(static fn (JobDefinition $definition) => $definition->name, $definitions), 'unknown' => array_values(array_unique($unknown))]);
    }

    /** Rules of a saved definition - errors as translation keys. */
    private function validate(JobDefinition $definition, bool $forImport = false): void
    {
        if ('' === $definition->name) {
            throw new BadRequestHttpException('job-runner.error.name-missing');
        }
        if (!\array_key_exists($definition->command, $this->commands->commands())) {
            throw new BadRequestHttpException('job-runner.error.command-not-allowed');
        }
        if ('' !== $definition->inputClass && null === ClassDefinition::getByName($definition->inputClass)) {
            throw new BadRequestHttpException('job-runner.error.class-unknown');
        }
        $schedule = $definition->schedule;
        if ('' !== $schedule['cron'] && !CronExpression::isValidExpression($schedule['cron'])) {
            throw new BadRequestHttpException('job-runner.error.cron-invalid');
        }
        if ($schedule['enabled'] && !$forImport && ('' === $schedule['cron'] || ('' !== $definition->inputClass && null === $schedule['input']))) {
            throw new BadRequestHttpException('job-runner.error.schedule-incomplete');
        }
        if ($definition->selection['enabled'] && 'job' !== $this->commands->type($definition->command)) {
            throw new BadRequestHttpException('job-runner.error.selection-job-only');
        }
        if ([] !== $definition->context['types'] && !\in_array($definition->context['parameter'], array_column($this->commands->parameters($definition->command), 'name'), true)) {
            throw new BadRequestHttpException('job-runner.error.context-parameter');
        }
        foreach ($definition->next as $next) {
            // An import may bring the follow-up job along later.
            if (!$forImport && $next['job'] !== $definition->id && null === $this->definitions->get($next['job'])) {
                throw new BadRequestHttpException('job-runner.error.follow-up-unknown');
            }
        }
        foreach ($definition->loggers as $logger) {
            foreach ($logger['to'] ?? [] as $email) {
                if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                    throw new BadRequestHttpException('job-runner.error.email-invalid');
                }
                if (!$this->emails->allows($email)) {
                    throw new BadRequestHttpException('job-runner.error.email-domain');
                }
            }
            if ('email' === $logger['type'] && [] === ($logger['to'] ?? [])) {
                throw new BadRequestHttpException('job-runner.error.email-missing');
            }
            if ('monolog' === $logger['type'] && !\in_array($logger['channel'] ?? '', $this->logChannels, true)) {
                throw new BadRequestHttpException('job-runner.error.log-channel');
            }
        }
    }

    #[Route('/definitions/{id}', name: 'definition_delete', methods: ['DELETE'])]
    public function deleteDefinition(string $id): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $this->editable($id);
        $this->definitions->delete($id);

        return new JsonResponse(['deleted' => $id]);
    }

    /**
     * What the start dialog shows: the parameters not fixed by the definition
     * (label and default from the definition), presets, or - with an input
     * class - the input objects the user may see.
     */
    #[Route('/definitions/{id}/form', name: 'form', methods: ['GET'])]
    public function form(string $id): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $definition = $this->executable($id, $user);

        return $this->invalidInputAware(function () use ($definition, $user) {
            $parameters = [];
            foreach ($this->commands->parameters($definition->command) as $parameter) {
                $override = $definition->parameters[$parameter['name']] ?? [];
                if (!($override['fixed'] ?? false)) {
                    $parameters[] = [...$parameter, 'label' => $override['label'] ?? $parameter['label'], 'default' => $override['value'] ?? $parameter['default']];
                }
            }

            return [
                'name' => $definition->name,
                'description' => $definition->description,
                'parameters' => '' === $definition->inputClass ? $parameters : [],
                'presets' => $definition->presets,
                'inputClass' => $definition->inputClass,
                'inputs' => '' === $definition->inputClass ? [] : $this->inputs($definition->inputClass, $user),
            ];
        });
    }

    /** Body {values: {name: value}}, {input: object id} and/or {element: {type, id}} (context menu). */
    #[Route('/definitions/{id}/start', name: 'start', methods: ['POST'])]
    public function start(Request $request, string $id): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $definition = $this->executable($id, $user);
        $data = '' === $request->getContent() ? [] : $request->toArray();

        return $this->invalidInputAware(fn () => ['run' => $this->starter->start(
            $definition,
            $user->getId(),
            \is_array($data['values'] ?? null) ? $data['values'] : [],
            isset($data['input']) ? $this->input((int) $data['input'], $user) : null,
            element: isset($data['element']['type'], $data['element']['id']) ? $this->contextElement((string) $data['element']['type'], (int) $data['element']['id'], $user) : null,
            selection: \is_array($data['selection'] ?? null) ? $this->selection($data['selection'], $user) : null,
        )]);
    }

    /** Saves the values as preset (replaces one with the same name). Body {name, values}. */
    #[Route('/definitions/{id}/presets', name: 'preset_save', methods: ['POST'])]
    public function savePreset(Request $request, string $id): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $definition = $this->editable($id);
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $values = \is_array($data['values'] ?? null) ? $data['values'] : [];
        if ('' === $name) {
            throw new BadRequestHttpException('job-runner.error.name-missing');
        }

        return $this->invalidInputAware(function () use ($definition, $name, $values) {
            // Unknown or invalid values are rejected like on start.
            $parameters = $this->commands->parameters($definition->command);
            CommandLine::build(array_map(static fn (array $p) => [...$p, 'required' => false], $parameters), $definition->parameters, $values);
            $this->definitions->save($definition = $definition->withPreset($name, $values));

            return $definition->presets;
        });
    }

    #[Route('/definitions/{id}/presets/{name}', name: 'preset_delete', methods: ['DELETE'])]
    public function deletePreset(string $id, string $name): JsonResponse
    {
        $this->user(Installer::DEFINE);
        $this->definitions->save($definition = $this->editable($id)->withoutPreset($name));

        return new JsonResponse($definition->presets);
    }

    /**
     * Creates an (unpublished) input object in /Job Runner/<job name>/ to be
     * filled in the object editor. Body {key} (optional, default: date/time).
     */
    #[Route('/definitions/{id}/inputs', name: 'input_create', methods: ['POST'])]
    public function createInput(Request $request, string $id): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $definition = $this->executable($id, $user);
        $class = ClassDefinition::getByName($definition->inputClass) ?? throw new BadRequestHttpException('job-runner.error.class-unknown');
        $path = self::INPUT_FOLDER.'/'.ElementService::getValidKey($definition->name, 'object');
        if (!$this->nearestFolder($path)->isAllowed('create', $user)) {
            throw new AccessDeniedHttpException();
        }
        $key = trim((string) ($request->getContent() === '' ? '' : ($request->toArray()['key'] ?? '')));

        $className = 'Pimcore\\Model\\DataObject\\'.ucfirst($class->getName());
        /** @var Concrete $object */
        $object = new $className();
        $object->setParent(DataObject\Service::createFolderByPath($path));
        $object->setKey(ElementService::getValidKey('' === $key ? date('Y-m-d H-i-s') : $key, 'object'));
        $object->setKey(DataObject\Service::getUniqueKey($object));
        $object->setPublished(false);
        $object->setUserOwner((int) $user->getId());
        $object->setUserModification((int) $user->getId());
        $object->save();

        return new JsonResponse(['id' => $object->getId(), 'path' => $object->getRealFullPath()]);
    }

    /** Jobs with an input class - for "Start job" in the object editor. */
    /** Jobs the user may start for the objects selected in a listing (job classes, ADR-0011). */
    #[Route('/selection-jobs', name: 'selection_jobs', methods: ['GET'])]
    public function selectionJobs(): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $jobs = array_filter($this->definitions->all(), fn (JobDefinition $d) => $d->selection['enabled'] && 'job' === $this->commands->type($d->command) && $d->canExecute($user));

        return new JsonResponse(array_values(array_map(static fn (JobDefinition $d) => ['id' => $d->id, 'name' => $d->name, 'classes' => $d->selection['classes']], $jobs)));
    }

    /** Jobs the user may start from the context menu of elements (definitions with a context). */
    #[Route('/context-jobs', name: 'context_jobs', methods: ['GET'])]
    public function contextJobs(): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $jobs = array_filter($this->definitions->all(), static fn (JobDefinition $d) => [] !== $d->context['types'] && '' !== $d->context['parameter'] && $d->canExecute($user));

        return new JsonResponse(array_values(array_map(static fn (JobDefinition $d) => ['id' => $d->id, 'name' => $d->name, 'context' => $d->context], $jobs)));
    }

    /**
     * File for a "file" parameter: returns the token that is the parameter's
     * value. The upload belongs to the user (only they can start a job with
     * it, ADR-0019): ?definition= a job the user may start that has a file
     * parameter - or none, for who defines jobs (default values).
     */
    #[Route('/uploads', name: 'upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $definitionId = (string) $request->query->get('definition', '');
        if ('' === $definitionId) {
            if (!self::defines($user)) {
                throw new AccessDeniedHttpException();
            }
            $fileParameters = null;
        } else {
            $definition = $this->executable($definitionId, $user);
            $fileParameters = array_filter($this->commands->parameters($definition->command), static fn (array $parameter) => JobParameter::FILE === ($parameter['input']['type'] ?? null));
            if ([] === $fileParameters) {
                throw new BadRequestHttpException('job-runner.error.upload-not-expected');
            }
        }
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new BadRequestHttpException('job-runner.error.upload-failed');
        }
        // The types of the field it is for (?parameter=), else of any file field of the job; the start checks its field again.
        if (null !== $fileParameters) {
            $name = (string) $request->query->get('parameter', '');
            $fields = array_filter($fileParameters, static fn (array $parameter) => '' === $name || $parameter['name'] === $name);
            $allowed = array_filter($fields, static fn (array $parameter) => RunFiles::hasType($file->getClientOriginalName(), $parameter['input']['fileTypes'] ?? []));
            if ([] === $allowed) {
                return new JsonResponse(['message' => 'job-runner.error.upload-type', 'params' => ['types' => implode(', ', array_unique(array_merge(...array_values(array_map(static fn (array $parameter) => $parameter['input']['fileTypes'] ?? [], $fields)))))]], 400);
            }
        }
        $size = (int) $file->getSize();
        if ($this->maxUploadBytes > 0 && $size > $this->maxUploadBytes) {
            return new JsonResponse(['message' => 'job-runner.error.upload-too-large', 'params' => ['max' => (string) (int) ($this->maxUploadBytes / 1048576)]], 400);
        }
        // Counting and storing under a lock: parallel uploads must not pass the limits together (ADR-0023).
        $lock = $this->locks?->createLock('job-runner-uploads', 60);
        $lock?->acquire(true);
        try {
            if ($this->runs->uploadsOf((int) $user->getId(), time() - 86400)['count'] >= self::MAX_UPLOADS_PER_DAY) {
                throw new BadRequestHttpException('job-runner.error.upload-limit');
            }
            if ($this->uploadsTotalBytes > 0 && $this->runs->uploadBytes() + $size > $this->uploadsTotalBytes) {
                throw new BadRequestHttpException('job-runner.error.upload-space');
            }
            $token = $this->files->storeUpload($file->getPathname(), $file->getClientOriginalName(), (int) $user->getId());
            try {
                $this->runs->addUpload($token, (int) $user->getId(), $size);
            } catch (\Throwable $e) {
                // not counted for the quota: then it must not stay either (ADR-0025)
                $this->files->deleteUpload($token);
                throw $e;
            }
        } finally {
            $lock?->release();
        }

        return new JsonResponse(['token' => $token, 'name' => $file->getClientOriginalName()]);
    }

    #[Route('/input-jobs', name: 'input_jobs', methods: ['GET'])]
    public function inputJobs(): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $jobs = array_filter($this->definitions->all(), static fn (JobDefinition $definition) => '' !== $definition->inputClass && $definition->canExecute($user));

        return new JsonResponse(array_values(array_map(static fn (JobDefinition $d) => ['id' => $d->id, 'name' => $d->name, 'inputClass' => $d->inputClass], $jobs)));
    }

    /** Runs, newest first: ?limit=&offset=&definition=; ?count=0 leaves out the total (automatic reloads). */
    #[Route('/runs', name: 'runs', methods: ['GET'])]
    public function runs(Request $request): JsonResponse
    {
        $user = $this->user(Installer::VIEW);
        $definition = $request->query->get('definition') ?: null;
        $visibleTo = $this->visibleTo($user);

        return new JsonResponse([
            'runs' => $this->forUser($this->runs->list($definition, $request->query->getInt('limit', 100), $visibleTo, $request->query->getInt('offset')), $user),
            'total' => '0' === $request->query->get('count') ? null : $this->runs->count($definition, $visibleTo),
        ]);
    }

    /**
     * What the overview shows: running and queued runs, runs with errors of
     * the last 24 hours (a few of each and their numbers) - for the runs the
     * user sees.
     */
    #[Route('/overview', name: 'overview', methods: ['GET'])]
    public function overview(): JsonResponse
    {
        $user = $this->user(Installer::VIEW);
        $visibleTo = $this->visibleTo($user);
        $active = $this->runs->active(self::OVERVIEW_LIST, $visibleTo);
        $failed = $this->runs->failedSince(time() - 86400, self::OVERVIEW_LIST, $visibleTo);

        return new JsonResponse([
            'running' => $active['running'],
            'queued' => $active['queued'],
            'active' => $this->forUser($active['runs'], $user),
            'errors' => $failed['count'],
            'recentErrors' => $this->forUser($failed['runs'], $user),
        ]);
    }

    /**
     * Runs only of the jobs the user sees, and own runs - null: all (definers, admins).
     *
     * @return array{owner: int, definitions: list<string>}|null
     */
    private function visibleTo(User $user): ?array
    {
        if (self::defines($user)) {
            return null;
        }
        $visible = array_map(static fn (JobDefinition $definition) => $definition->id, array_filter($this->definitions->all(), static fn (JobDefinition $definition) => $definition->canView($user)));

        return ['owner' => (int) $user->getId(), 'definitions' => array_values($visible)];
    }

    /**
     * Runs as the user may see them: the command line (with fixed arguments
     * and values of the definition) only for who defines jobs, others get the
     * command's name (ADR-0019).
     *
     * @param list<array<string, mixed>> $runs
     *
     * @return list<array<string, mixed>>
     */
    private function forUser(array $runs, User $user): array
    {
        $defines = self::defines($user);

        return array_map(static fn (array $run) => RunView::of($run, $defines), $runs);
    }

    private static function defines(User $user): bool
    {
        return $user->isAllowed(Installer::DEFINE) || $user->isAllowed(Installer::ADMIN);
    }

    /**
     * Deletes ended runs with log and result files (job runner admins only,
     * regardless of the jobs' cleanup settings): {states (at least one),
     * definition (null = all jobs), days (older than, 0 = any age)} - the
     * oldest MAX_DELETE at a time ("more": call again).
     */
    #[Route('/runs/delete', name: 'runs_delete', methods: ['POST'])]
    public function deleteRuns(Request $request): JsonResponse
    {
        $this->user(Installer::ADMIN);
        $data = $request->toArray();
        $states = array_values(array_intersect(JobDefinition::RUN_END_STATES, (array) ($data['states'] ?? [])));
        if ([] === $states) {
            throw new BadRequestHttpException('job-runner.error.states-missing');
        }
        $days = max(0, (int) ($data['days'] ?? 0));
        $ids = $this->runs->ended(($data['definition'] ?? null) ?: null, $states, 0 === $days ? \PHP_INT_MAX : time() - $days * 86400, self::MAX_DELETE + 1);
        $more = \count($ids) > self::MAX_DELETE;
        $ids = \array_slice($ids, 0, self::MAX_DELETE);
        $this->runs->deleteMany($ids);
        foreach ($ids as $id) {
            @unlink($this->log->path($id));
            $this->files->delete($id);
        }

        return new JsonResponse(['deleted' => \count($ids), 'more' => $more]);
    }

    /**
     * A run with its log: from byte ?since= on (the part written since the
     * last call, for following a running log), at first the last 512 KB - the
     * download has all. logOffset is the "since" of the next call.
     */
    #[Route('/runs/{id}', name: 'run', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function run(Request $request, int $id): JsonResponse
    {
        $run = $this->visibleRun($id);
        [$log, $offset] = $this->log->readFrom($id, max(0, $request->query->getInt('since')));

        return new JsonResponse([...$this->forUser([$run], $this->user(Installer::VIEW))[0], 'log' => mb_scrub($log, 'UTF-8'), 'logOffset' => $offset]);
    }

    /** A result file of the run (JobContext::addFile()). */
    #[Route('/runs/{id}/files/{name}', name: 'run_file', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function downloadFile(int $id, string $name): BinaryFileResponse
    {
        $this->visibleRun($id);
        $path = $this->files->path($id, $name);
        if (null === $path) {
            throw new NotFoundHttpException();
        }
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, (string) preg_replace('/[^\x20-\x7e]/', '_', $name));

        return $response;
    }

    #[Route('/runs/{id}/log', name: 'run_log', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function downloadLog(int $id): BinaryFileResponse
    {
        $this->visibleRun($id);
        if (!is_file($this->log->path($id))) {
            throw new NotFoundHttpException();
        }
        $response = new BinaryFileResponse($this->log->path($id), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, \sprintf('job-run-%d.log', $id));

        return $response;
    }

    /** Own runs with job_runner_execute, any run with job_runner_admin. */
    #[Route('/runs/{id}/cancel', name: 'run_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(int $id): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $run = $this->runs->get($id) ?? throw new NotFoundHttpException();
        if ($run['ownerId'] !== $user->getId() && !$user->isAllowed(Installer::ADMIN)) {
            throw new AccessDeniedHttpException();
        }
        if ('running' !== $run['state']) {
            throw new ConflictHttpException('job-runner.error.not-running');
        }
        $this->agent->cancelJobRun($id);

        return new JsonResponse(['cancelled' => $id]);
    }

    /**
     * Starts the job of a run again with the same values / input object (its
     * current state) and the current definition.
     */
    #[Route('/runs/{id}/rerun', name: 'run_rerun', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rerun(int $id): JsonResponse
    {
        $user = $this->user(Installer::EXECUTE);
        $context = $this->runs->context($id) ?? throw new NotFoundHttpException();
        $definition = $this->definitions->get((string) ($context['definition'] ?? '')) ?? throw new NotFoundHttpException('job-runner.error.job-deleted');
        if (!$definition->canExecute($user)) {
            throw new AccessDeniedHttpException();
        }

        return $this->invalidInputAware(fn () => ['run' => $this->starter->start(
            $definition,
            $user->getId(),
            $context['values'] ?? [],
            isset($context['input']['id']) ? $this->input((int) $context['input']['id'], $user) : null,
            selection: isset($context['selection']) ? $this->selection($context['selection'], $user) : null,
        )]);
    }

    private function definition(string $id): JobDefinition
    {
        return $this->definitions->get($id) ?? throw new NotFoundHttpException();
    }

    /** Element the user may see (context menu start). */
    private function contextElement(string $type, int $id, User $user): ElementInterface
    {
        $element = \in_array($type, JobDefinition::CONTEXT_TYPES, true) ? ElementService::getElementById($type, $id) : null;
        if (null === $element || !$element->isAllowed('view', $user)) {
            throw new InvalidInput('job-runner.error.context-invalid');
        }

        return $element;
    }

    /**
     * Selected objects the user may see - ids of deleted ones are left out.
     *
     * @param array<mixed> $ids
     *
     * @return list<Concrete>
     */
    private function selection(array $ids, User $user): array
    {
        if (\count($ids) > self::MAX_SELECTION) {
            throw new InvalidInput('job-runner.error.selection-too-large', ['max' => (string) self::MAX_SELECTION]);
        }
        $objects = [];
        foreach ($ids as $id) {
            $object = Concrete::getById((int) $id);
            if (null !== $object && $object->isAllowed('view', $user)) {
                $objects[] = $object;
            }
        }

        return $objects;
    }

    /** The definition if the user may start it. */
    private function executable(string $id, User $user): JobDefinition
    {
        $definition = $this->definition($id);
        if (!$definition->canExecute($user)) {
            throw new AccessDeniedHttpException();
        }

        return $definition;
    }

    /** The definition if it can be changed in Studio (not from the configuration). */
    private function editable(string $id): JobDefinition
    {
        $definition = $this->definition($id);
        if ($definition->readOnly) {
            throw new ConflictHttpException('job-runner.error.read-only');
        }

        return $definition;
    }

    /**
     * The run if the user may see it: own runs, runs of jobs the user sees;
     * runs of deleted jobs only definers and admins.
     *
     * @return array<string, mixed>
     */
    private function visibleRun(int $id): array
    {
        $user = $this->user(Installer::VIEW);
        $run = $this->runs->get($id) ?? throw new NotFoundHttpException();
        $definition = $this->definitions->get((string) $run['definition']);
        $visible = $run['ownerId'] === $user->getId()
            || (null !== $definition && $definition->canView($user))
            || $user->isAllowed(Installer::DEFINE) || $user->isAllowed(Installer::ADMIN);
        if (!$visible) {
            throw new NotFoundHttpException();
        }

        return $run;
    }

    /** @return list<array{id: int, path: string, published: bool, modified: int}> objects of the class the user may see */
    private function inputs(string $class, User $user): array
    {
        $listingClass = 'Pimcore\\Model\\DataObject\\'.ucfirst($class).'\\Listing';
        if (!class_exists($listingClass)) {
            return [];
        }
        // Up to MAX_INPUTS the user may see - page by page, the permission filter is not in SQL.
        $inputs = [];
        for ($offset = 0, $page = 0; \count($inputs) < self::MAX_INPUTS && $page < self::MAX_INPUT_PAGES; $offset += self::MAX_INPUTS, ++$page) {
            /** @var DataObject\Listing\Concrete $listing */
            $listing = new $listingClass();
            $listing->setUnpublished(true);
            $listing->setOrderKey(['path', 'key']);
            $listing->setLimit(self::MAX_INPUTS);
            $listing->setOffset($offset);
            $objects = $listing->load();
            foreach ($objects as $object) {
                if (\count($inputs) < self::MAX_INPUTS && $object->isAllowed('view', $user)) {
                    $inputs[] = ['id' => (int) $object->getId(), 'path' => $object->getRealFullPath(), 'published' => $object->isPublished(), 'modified' => (int) $object->getModificationDate()];
                }
            }
            if (\count($objects) < self::MAX_INPUTS) {
                break;
            }
        }

        return $inputs;
    }

    private function input(int $id, User $user): Concrete
    {
        $object = Concrete::getById($id);
        if (!$object instanceof Concrete) {
            throw new InvalidInput('job-runner.error.input-missing', ['class' => '']);
        }
        if (!$object->isAllowed('view', $user)) {
            throw new AccessDeniedHttpException();
        }

        return $object;
    }

    /** The folder itself or its nearest existing parent (for the create permission). */
    private function nearestFolder(string $path): DataObject\AbstractObject
    {
        while (!($folder = DataObject::getByPath($path)) instanceof DataObject\AbstractObject) {
            $path = \dirname($path);
        }

        return $folder;
    }

    /** JSON of the callback's result; InvalidInput as 400 {message, params}. */
    private function invalidInputAware(callable $callback): JsonResponse
    {
        try {
            return new JsonResponse($callback());
        } catch (InvalidInput $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'params' => $e->params], 400);
        }
    }

    private function user(string $permission): User
    {
        $user = $this->getUser();
        if (!$user instanceof SecurityUser || !$user->getUser()->isAllowed($permission)) {
            throw new AccessDeniedHttpException();
        }

        return $user->getUser();
    }
}
