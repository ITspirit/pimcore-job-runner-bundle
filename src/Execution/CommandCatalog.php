<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\Attribute\AsJob;
use Itspirit\JobRunnerBundle\Attribute\JobParameter;
use Itspirit\JobRunnerBundle\Job\JobInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Tool;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The console commands a job may run: only names matching the configured
 * patterns (job_runner.allowed_commands, e.g. "app:*") - otherwise everyone
 * allowed to define jobs could run any command (doctrine:*, cache:*, ...).
 * Aliases do not count, and job-runner:start is never allowed.
 */
final class CommandCatalog
{
    /**
     * Never a job, whatever the patterns say: job-runner:start without --user
     * starts any job without permission checks (ADR-0019).
     */
    public const array NEVER_ALLOWED = ['job-runner:start'];

    /** @var array<string, string>|null name => description */
    private ?array $commands = null;

    private ?Application $application = null;

    /**
     * @param list<string>                       $allowedCommands shell patterns (fnmatch)
     * @param ContainerInterface       $optionProviders services of #[JobParameter(provider: ...)] (ParameterOptions)
     * @param ServiceProviderInterface $jobs            job classes by #[AsJob] name (JobInterface)
     * @param array<string, array<string, mixed>> $actions shell commands, webhooks, messages of the configuration by "<type>:<name>" (ADR-0009)
     */
    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly array $allowedCommands,
        private readonly ContainerInterface $optionProviders,
        private readonly ServiceProviderInterface $jobs,
        private readonly array $actions = [],
    ) {
    }

    /**
     * What runs: command (console command), job (job class), shell, webhook
     * or message.
     */
    public function type(string $name): string
    {
        return $this->actions[$name]['type'] ?? (null !== $this->job($name) ? 'job' : 'command');
    }

    /**
     * Shell command, webhook or message of the configuration, null for others.
     *
     * @return array<string, mixed>|null
     */
    public function action(string $name): ?array
    {
        return $this->actions[$name] ?? null;
    }

    /** The job class registered under the name, null for console commands. */
    public function job(string $name): ?JobInterface
    {
        $job = $this->jobs->has($name) ? $this->jobs->get($name) : null;

        return $job instanceof JobInterface ? $job : null;
    }

    /**
     * Allowed commands and all job classes (registered on purpose, ADR-0008).
     *
     * @return array<string, string> name => description, sorted by name
     */
    public function commands(): array
    {
        if (null === $this->commands) {
            $this->commands = [];
            foreach ($this->application()->all() as $name => $command) {
                // a command once, by its name - not by an alias that happens to match a pattern (ADR-0019)
                if ($name === $command->getName() && !$command->isHidden() && $this->isAllowed($name)) {
                    $this->commands[$name] = $command->getDescription();
                }
            }
            foreach ($this->jobs->getProvidedServices() as $name => $class) {
                $attribute = class_exists($class) ? ((new \ReflectionClass($class))->getAttributes(AsJob::class)[0] ?? null) : null;
                $this->commands[(string) $name] = $attribute?->newInstance()->description ?? '';
            }
            foreach ($this->actions as $name => $action) {
                $this->commands[$name] = (string) $action['description'];
            }
            ksort($this->commands);
        }

        return $this->commands;
    }

    /**
     * Arguments and options of an allowed command, without the global ones of
     * the console (--env, --verbose, ...) - what a start form can ask for;
     * refined by the command's #[JobParameter] attributes (label, input:
     * field type, options, element type, classes, pattern, min/max).
     *
     * @return list<array{name: string, kind: 'argument'|'option', type: 'flag'|'value'|'array', required: bool, default: mixed, description: string, label: string, input: array<string, mixed>}>
     */
    public function parameters(string $command): array
    {
        if (!\array_key_exists($command, $this->commands())) {
            throw new InvalidInput('job-runner.error.command-not-allowed');
        }
        if (null !== $job = $this->job($command)) {
            return $this->jobParameters($command, $job);
        }
        if (null !== $action = $this->action($command)) {
            return 'message' === $action['type'] && class_exists($action['class']) ? $this->jobParameters($command, $action['class']) : [];
        }
        try {
            $instance = $this->application()->find($command);
        } catch (CommandNotFoundException) {
            throw new InvalidInput('job-runner.error.command-not-allowed');
        }
        $definition = $instance->getDefinition();
        $attributes = [];
        $class = new \ReflectionClass($instance instanceof LazyCommand ? $instance->getCommand() : $instance);
        foreach ($class->getAttributes(JobParameter::class) as $attribute) {
            $attributes[$attribute->newInstance()->name] = $attribute->newInstance();
        }
        $global = $this->application()->getDefinition();

        $parameters = [];
        foreach ($definition->getArguments() as $argument) {
            if ($global->hasArgument($argument->getName())) {
                continue;
            }
            $parameters[] = [
                'name' => $argument->getName(),
                'kind' => 'argument',
                'type' => $argument->isArray() ? 'array' : 'value',
                'required' => $argument->isRequired(),
                'default' => $argument->getDefault(),
                'description' => $argument->getDescription(),
            ];
        }
        foreach ($definition->getOptions() as $option) {
            if ($global->hasOption($option->getName())) {
                continue;
            }
            $parameters[] = [
                'name' => $option->getName(),
                'kind' => 'option',
                'type' => !$option->acceptValue() || $option->isNegatable() ? 'flag' : ($option->isArray() ? 'array' : 'value'),
                'required' => false,
                'default' => $option->getDefault(),
                'description' => $option->getDescription(),
            ];
        }

        foreach ($parameters as &$parameter) {
            $attribute = $attributes[$parameter['name']] ?? null;
            $parameter['label'] = $attribute->label ?? '';
            $parameter['description'] = '' !== ($attribute->description ?? '') ? $attribute->description : $parameter['description'];
            $parameter['required'] = $attribute->required ?? $parameter['required'];
            $parameter['input'] = null === $attribute ? ['type' => JobParameter::TEXT] : $this->input($command, $attribute);
        }

        return $parameters;
    }

    /**
     * Parameters of a job or message class: its #[JobParameter] attributes (all options).
     *
     * @return list<array{name: string, kind: 'argument'|'option', type: 'flag'|'value'|'array', required: bool, default: mixed, description: string, label: string, input: array<string, mixed>}>
     */
    private function jobParameters(string $name, object|string $class): array
    {
        $parameters = [];
        foreach ((new \ReflectionClass($class))->getAttributes(JobParameter::class) as $attribute) {
            $parameter = $attribute->newInstance();
            $parameters[] = [
                'name' => $parameter->name,
                'kind' => 'option',
                'type' => JobParameter::BOOL === $parameter->type ? 'flag' : ($parameter->multiple ? 'array' : 'value'),
                'required' => $parameter->required ?? false,
                'default' => $parameter->default ?? (JobParameter::BOOL === $parameter->type ? false : ($parameter->multiple ? [] : null)),
                'description' => $parameter->description,
                'label' => $parameter->label ?? '',
                'input' => $this->input($name, $parameter),
            ];
        }

        return $parameters;
    }

    /** @return array<string, mixed> field of the start form (options as list of {value, label}) */
    private function input(string $command, JobParameter $attribute): array
    {
        $options = match ($attribute->type) {
            JobParameter::SELECT => null === $attribute->provider
                ? $attribute->options
                : $this->optionProviders->get($attribute->provider)->options($command, $attribute->name),
            JobParameter::CLASS_NAME => array_map(static fn (ClassDefinition $class) => (string) $class->getName(), (new ClassDefinition\Listing())->load()),
            JobParameter::LANGUAGE => Tool::getValidLanguages(),
            default => [],
        };
        if (array_is_list($options)) {
            $options = array_combine(array_map('strval', $options), array_map('strval', $options));
        }

        return array_filter([
            'type' => $attribute->type,
            'options' => array_map(static fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($options), $options),
            'elementType' => \in_array($attribute->type, [JobParameter::ELEMENT, JobParameter::FOLDER], true) ? $attribute->elementType : null,
            'classes' => $attribute->classes,
            'pattern' => $attribute->pattern,
            'min' => $attribute->min,
            'max' => $attribute->max,
            'fileTypes' => JobParameter::FILE === $attribute->type ? array_map(static fn (string $type) => strtolower(ltrim($type, '.')), $attribute->fileTypes) : [],
        ], static fn ($value) => null !== $value && [] !== $value);
    }

    public function isAllowed(string $name): bool
    {
        if (\in_array($name, self::NEVER_ALLOWED, true)) {
            return false;
        }
        foreach ($this->allowedCommands as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    private function application(): Application
    {
        if (null === $this->application) {
            $this->application = new Application($this->kernel);
            $this->application->setAutoExit(false);
        }

        return $this->application;
    }
}
