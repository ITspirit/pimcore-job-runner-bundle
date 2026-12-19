<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\Attribute\JobParameter;
use Itspirit\JobRunnerBundle\Attribute\JobStep as JobStepAttribute;
use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Job\JobInterface;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Enums\SelectionProcessingMode;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service;
use Pimcore\Model\User;
use Symfony\Component\Lock\LockFactory;

/**
 * Starts a job as run of Pimcore's Generic Execution Engine (execution
 * context job_runner): one step that runs the command, handled by the worker
 * of the transport job_runner. The run keeps definition, values, input object
 * and the resulting command line in its context, so later changes of the
 * definition do not change it.
 */
final class JobStarter
{
    public const string EXECUTION_CONTEXT = 'job_runner';

    /** Owner of runs started without a user (the engine needs one): Pimcore's system user. */
    public const int SYSTEM_USER = 0;

    public function __construct(
        private readonly JobExecutionAgentInterface $agent,
        private readonly RunRepository $runs,
        private readonly CommandCatalog $commands,
        private readonly LockFactory $locks,
        private readonly RunFiles $files,
    ) {
    }

    /**
     * @param array<string, mixed> $values start form values by parameter name (ignored with an input class)
     * @param Concrete|null        $input     input object, required if the definition has an input class
     * @param bool                 $scheduled started by the definition's schedule
     * @param ElementInterface|null $element  started from the element's context menu: its id is the
     *                                        value of the definition's context parameter
     * @param int|null              $previousRun started as follow-up job of this run (ADR-0009)
     * @param list<Concrete>|null   $selection   objects selected in a listing - the elements of a
     *                                           job class instead of its elements() (ADR-0011)
     *
     * @return int id of the run
     *
     * @throws InvalidInput
     */
    public function start(JobDefinition $definition, ?int $userId, array $values = [], ?Concrete $input = null, bool $scheduled = false, ?ElementInterface $element = null, ?int $previousRun = null, ?array $selection = null): int
    {
        if (!$definition->active) {
            throw new InvalidInput('job-runner.error.inactive');
        }
        $parameters = $this->commands->parameters($definition->command);
        // Values of the definition are the defaults - only for parameters the command still has.
        $defaults = array_intersect_key(
            array_filter(array_map(static fn (array $override) => $override['value'] ?? null, $definition->parameters), static fn ($value) => null !== $value),
            array_flip(array_column($parameters, 'name')),
        );

        $snapshot = null;
        if ('' !== $definition->inputClass) {
            if (null === $input || $input->getClassName() !== $definition->inputClass) {
                throw new InvalidInput('job-runner.error.input-missing', ['class' => $definition->inputClass]);
            }
            if ([] !== $missing = InputObject::missingMandatory($input)) {
                throw new InvalidInput('job-runner.error.input-incomplete', ['fields' => implode(', ', $missing)]);
            }
            $snapshot = InputObject::snapshot($input);
            $values = InputObject::commandValues($snapshot['values'], $parameters);
        }
        if (null !== $element) {
            if (!$definition->offersFor($element)) {
                throw new InvalidInput('job-runner.error.context-invalid');
            }
            $values[$definition->context['parameter']] = $element->getId();
        }
        // One order for all kinds of jobs (ADR-0022): the values that apply (defaults, given, fixed ones of the definition) -
        // checked and resolved (elements, folders, uploads) - normalized. Only the result reaches the command, job class or action.
        // Elements and folders the starter gave must be visible to them (not checked for the definition's own values and starts without a user).
        $applying = CommandLine::withFixed($parameters, $definition->parameters, [...$defaults, ...$values]);
        $given = array_values(array_filter(array_keys($values), static fn ($name) => !($definition->parameters[$name]['fixed'] ?? false)));
        $resolved = $this->resolve($parameters, $applying, null === $userId ? null : User::getById($userId), $given);
        $effective = CommandLine::values($parameters, [], $resolved);
        $type = $this->commands->type($definition->command);
        if (null !== $selection) {
            if ('job' !== $type || [] === $selection || [] !== array_filter($selection, static fn (Concrete $object) => !$definition->offersSelection($object))) {
                throw new InvalidInput('job-runner.error.selection-invalid');
            }
            $selection = array_map(static fn (Concrete $object) => new ElementDescriptor('object', (int) $object->getId()), $selection);
        }
        $arguments = 'command' === $type ? [...$definition->argumentList(), ...CommandLine::build($parameters, [], $resolved)] : [];
        [$steps, $elements, $total] = match ($type) {
            'command', 'shell' => [[new JobStep('run_command', RunCommandMessage::class, '', ['command' => $definition->command, 'arguments' => $arguments])], [], null],
            'job' => $this->jobSteps($definition->command, $this->commands->job($definition->command) ?? throw new \LogicException('Job class is gone'), $effective, $selection),
            default => [[new JobStep('run_action', RunActionMessage::class, '', ['action' => $definition->command, 'values' => $effective])], [], null],
        };

        // Counting and starting under a lock: parallel starts must not both pass the limit.
        $lock = $this->locks->createLock('job-runner-start-'.$definition->id, 30);
        $lock->acquire(true);
        try {
            if ($definition->maxParallel > 0 && $this->runs->activeCount($definition->id) >= $definition->maxParallel) {
                throw new InvalidInput('job-runner.error.max-parallel', ['max' => (string) $definition->maxParallel]);
            }
            // What the workers need at once is stored with the run before its first message goes out.
            $previous = null === $previousRun ? [] : ($this->runs->context($previousRun) ?? []);
            $environment = [
                'definition' => $definition->id,
                'name' => $definition->name,
                'timeout' => $definition->timeout,
                'chainDepth' => null === $previousRun ? 0 : 1 + (int) ($previous['chainDepth'] ?? 0),
                // first run of a chain of follow-up jobs (ADR-0019)
                'chain' => null === $previousRun ? null : (int) ($previous['chain'] ?? $previousRun),
                // stored with the run in the statement that creates it: what tells a resumed report that
                // this follow-up job was started, even if this process dies before the next line (ADR-0026)
                'previous' => $previousRun,
            ];
            $run = $this->agent->startJobExecution(new Job($definition->name, $steps, $elements, $environment), $userId ?? self::SYSTEM_USER, self::EXECUTION_CONTEXT);
            $this->runs->register($run->getId(), $definition->id, $userId ?? self::SYSTEM_USER, time(), $environment['chain'], $previousRun);
            // Merged, not set: the worker may already have started the step.
            $this->runs->mergeContext($run->getId(), array_filter([
                'definition' => $definition->id,
                'name' => $definition->name,
                'command' => $definition->command,
                'arguments' => $arguments,
                'progress' => null === $total ? null : ['total' => $total],
                'values' => null === $snapshot ? $values : null,
                // what the command, job class or action really got (JobContext::effectiveParameters())
                'effective' => $effective,
                'input' => $snapshot,
                'timeout' => $definition->timeout ?: null,
                'scheduled' => $scheduled ?: null,
                'selection' => null === $selection ? null : array_map(static fn (ElementDescriptor $object) => $object->getId(), $selection),
                'element' => null === $element ? null : ['type' => Service::getElementType($element), 'id' => $element->getId(), 'path' => $element->getRealFullPath()],
                'previous' => $previousRun,
                'chainDepth' => $environment['chainDepth'] ?: null,
                'chain' => $environment['chain'],
            ], static fn ($value) => null !== $value));
        } finally {
            $lock->release();
        }

        return $run->getId();
    }

    /**
     * The GEE steps of a job class (#[JobStep] methods in their order), its
     * elements and the number of step calls - the run's progress (ADR-0008).
     *
     * @param array<string, mixed>          $values
     * @param list<ElementDescriptor>|null $selection replaces the job's elements()
     *
     * @return array{list<JobStep>, list<ElementDescriptor>, int}
     */
    private function jobSteps(string $name, JobInterface $job, array $values, ?array $selection = null): array
    {
        $elements = $selection ?? [];
        foreach (null === $selection ? $job->elements($values) : [] as $element) {
            $elements[] = $element instanceof ElementDescriptor ? $element : new ElementDescriptor((string) Service::getElementType($element), (int) $element->getId());
        }
        $steps = [];
        $total = 0;
        foreach ((new \ReflectionClass($job))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $attribute = ($method->getAttributes(JobStepAttribute::class)[0] ?? null)?->newInstance();
            if (null === $attribute) {
                continue;
            }
            $steps[] = new JobStep(
                $method->getName(),
                RunJobStepMessage::class,
                '',
                ['job' => $name, 'method' => $method->getName(), 'forEachElement' => $attribute->forEachElement, 'values' => $values],
                $attribute->forEachElement ? SelectionProcessingMode::FOR_EACH : SelectionProcessingMode::ONCE,
            );
            $total += $attribute->forEachElement ? \count($elements) : 1;
        }
        if ([] === $steps) {
            throw new \LogicException(\sprintf('Job class %s has no #[JobStep] method.', $job::class));
        }

        return [$steps, $elements, $total];
    }

    /**
     * Values of element, folder and file parameters as the command gets them:
     * elements must exist (and be of an allowed class), folders be folders,
     * uploads become the path of the uploaded file.
     *
     * @param list<array<string, mixed>> $parameters
     * @param array<string, mixed>       $values
     * @param list<string|int>           $given      names of the values the starter gave
     *
     * @return array<string, mixed>
     */
    private function resolve(array $parameters, array $values, ?User $user, array $given): array
    {
        foreach ($parameters as $parameter) {
            $name = $parameter['name'];
            $input = $parameter['input'] ?? [];
            if (!isset($values[$name]) || '' === $values[$name] || [] === $values[$name]) {
                continue;
            }
            $checkFor = \in_array($name, $given, true) ? $user : null;
            $resolved = [];
            foreach ((array) $values[$name] as $value) {
                $resolved[] = match ($input['type'] ?? null) {
                    JobParameter::ELEMENT => $this->element($input, $value, $name, $checkFor)->getId(),
                    JobParameter::FOLDER => $this->folder($input, $value, $name, $checkFor),
                    // an upload the starter gave must be their own (ADR-0019)
                    JobParameter::FILE => $this->upload($input, (string) $value, $name, $checkFor),
                    default => $value,
                };
            }
            $values[$name] = \is_array($values[$name]) ? $resolved : $resolved[0];
        }

        return $values;
    }

    /**
     * Path of the upload: the starter's own (ADR-0019) and of a type the parameter allows (ADR-0023).
     *
     * @param array<string, mixed> $input
     */
    private function upload(array $input, string $token, string $name, ?User $user): string
    {
        $path = $this->files->uploadPath($token, $user?->getId());
        if (null === $path || !RunFiles::hasType($path, $input['fileTypes'] ?? [])) {
            throw new InvalidInput('job-runner.error.parameter-invalid', ['name' => $name]);
        }

        return $path;
    }

    /** @param array<string, mixed> $input */
    private function element(array $input, mixed $id, string $name, ?User $user): ElementInterface
    {
        $element = is_numeric($id) ? Service::getElementById($input['elementType'] ?? 'object', (int) $id) : null;
        $classes = $input['classes'] ?? [];
        if (null === $element || ([] !== $classes && !($element instanceof Concrete && \in_array($element->getClassName(), $classes, true))) || (null !== $user && !$element->isAllowed('view', $user))) {
            throw new InvalidInput('job-runner.error.parameter-invalid', ['name' => $name]);
        }

        return $element;
    }

    /** @param array<string, mixed> $input */
    private function folder(array $input, mixed $path, string $name, ?User $user): string
    {
        $folder = Service::getElementByPath($input['elementType'] ?? 'object', (string) $path);
        if (null === $folder || 'folder' !== $folder->getType() || (null !== $user && !$folder->isAllowed('view', $user))) {
            throw new InvalidInput('job-runner.error.parameter-invalid', ['name' => $name]);
        }

        return $folder->getRealFullPath();
    }
}
