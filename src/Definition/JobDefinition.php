<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Definition;

use Itspirit\JobRunnerBundle\Installer;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service;
use Pimcore\Model\User;

/**
 * A job: which console command runs with which arguments. Stored as JSON in
 * Pimcore's settings store (see JobDefinitionRepository).
 *
 * - $parameters: overrides of the command's arguments/options by name -
 *   label, value (default in the start form, or the value if fixed), fixed
 *   (not shown in the start form; fixed without value = never passed)
 * - $presets: named sets of start form values
 * - $inputClass: DataObject class whose objects are the input instead of the
 *   start form (ADR-0003)
 * - $schedule: cron expression, active, preset (form jobs) or input object
 *   (input class jobs) of scheduled starts (ADR-0005)
 * - $maxParallel: runs (queued or running) at the same time, 0 = unlimited
 * - $timeout: minutes after which the command is stopped, 0 = none
 * - $loggers: what reports the end of a run, in this order (ADR-0012): each
 *   with the run states and the minimum level it reacts to, "stop" skips the
 *   following ones (if it reacted and the run ended in one of "stopStates",
 *   none = any); types notification (Studio: starter, users/roles), email,
 *   console, application_logger, monolog (a channel)
 * - $access: users/roles (ids) who may see / start the job, empty = everyone
 *   with the permission (ADR-0006)
 * - $accessUnresolved: names of the access lists of a configured definition
 *   that are no user or role on this system - such a list stays a limit
 *   (nobody is added by it) and never counts as "everyone" (ADR-0021)
 * - $context: start from the context menu of elements of these types
 *   (object/asset/document; objects of these classes, empty = all) - the
 *   element's id goes into the parameter (ADR-0007)
 * - $readOnly: defined in the configuration (job_runner.definitions), not
 *   editable in Studio
 * - $group: jobs of a group are listed together (and as a submenu of the
 *   shortcuts), '' = no group
 * - $shortcut: offered in the main navigation, starts the job (ADR-0010)
 * - $selection: job classes only - offered for the objects selected in a
 *   data object listing (of these classes, empty = all), they replace the
 *   job's elements() (ADR-0011)
 * - $active: an inactive job is not started at all - not by hand, schedule,
 *   context menu, selection, shortcut or as follow-up job (ADR-0013)
 * - $cleanup: ended runs (of these states, none = all) older than "days"
 *   are deleted by the maintenance, the newest "keep" runs of the job stay;
 *   days 0 = never (ADR-0014)
 *
 * @phpstan-type Override array{label?: string, value?: mixed, fixed?: bool}
 * @phpstan-type Preset array{name: string, values: array<string, mixed>}
 * @phpstan-type Schedule array{cron: string, enabled: bool, preset: string, input: int|null}
 * @phpstan-type Logger array{type: string, states: list<string>, level: string, stop: bool, stopStates: list<string>, starter?: bool, recipients?: list<int>, to?: list<string>, subject?: string, headline?: string, text?: string, channel?: string}
 * @phpstan-type Access array{view: list<int>, execute: list<int>}
 * @phpstan-type UnresolvedAccess array{view: list<string>, execute: list<string>}
 * @phpstan-type Context array{types: list<string>, classes: list<string>, parameter: string}
 * @phpstan-type Selection array{enabled: bool, classes: list<string>}
 * @phpstan-type FollowUp array{job: string, when: string, passValues: bool}
 * @phpstan-type Cleanup array{states: list<string>, days: int, keep: int}
 */
final readonly class JobDefinition
{
    /**
     * @param array<string, Override> $parameters
     * @param list<Preset>            $presets
     * @param Schedule                $schedule
     * @param list<Logger>            $loggers
     * @param Access                  $access
     * @param Context                 $context
     * @param list<FollowUp>          $next     jobs started when a run of this one ends (ADR-0009)
     * @param Selection               $selection
     * @param Cleanup                 $cleanup
     * @param UnresolvedAccess        $accessUnresolved
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $command,
        public string $arguments = '',
        public string $description = '',
        public array $parameters = [],
        public array $presets = [],
        public string $inputClass = '',
        public array $schedule = self::NO_SCHEDULE,
        public int $maxParallel = 1,
        public int $timeout = 0,
        public array $loggers = self::DEFAULT_LOGGERS,
        public array $access = self::NO_ACCESS_LIMIT,
        public bool $readOnly = false,
        public array $context = self::NO_CONTEXT,
        public array $next = [],
        public string $group = '',
        public bool $shortcut = false,
        public array $selection = self::NO_SELECTION,
        public bool $active = true,
        public array $cleanup = self::DEFAULT_CLEANUP,
        public array $accessUnresolved = self::NO_ACCESS_LIMIT,
    ) {
    }

    /** @var Context */
    public const array NO_CONTEXT = ['types' => [], 'classes' => [], 'parameter' => ''];

    /** @var Cleanup */
    public const array DEFAULT_CLEANUP = ['states' => [], 'days' => 30, 'keep' => 3];

    /** @var Selection */
    public const array NO_SELECTION = ['enabled' => false, 'classes' => []];

    public const array CONTEXT_TYPES = ['object', 'asset', 'document'];

    /** @var Access */
    public const array NO_ACCESS_LIMIT = ['view' => [], 'execute' => []];

    /** Entry of the unresolved access lists of a definition whose "access" was malformed: nobody is on it. */
    public const string INVALID_ACCESS = '(invalid access list)';

    /** What a definition may consist of - in an export, an import and the configuration ("notify": before ADR-0012). */
    public const array KEYS = ['id', 'name', 'command', 'arguments', 'description', 'parameters', 'presets', 'inputClass', 'schedule', 'maxParallel', 'timeout', 'loggers', 'notify', 'access', 'readOnly', 'context', 'next', 'group', 'shortcut', 'selection', 'active', 'cleanup', 'accessUnresolved'];

    /** @var Schedule */
    public const array NO_SCHEDULE = ['cron' => '', 'enabled' => false, 'preset' => '', 'input' => null];

    public const array LOGGER_TYPES = ['notification', 'email', 'console', 'application_logger', 'monolog'];

    /** End states of a run a logger can react to (none listed = all). */
    public const array RUN_END_STATES = ['finished', 'finished_with_errors', 'failed', 'cancelled'];

    /** Levels of log entries, lowest first. */
    public const array LOG_LEVELS = ['info', 'warning', 'error'];

    /** @var list<Logger> Without loggers configured: the starter gets a Studio notification. */
    public const array DEFAULT_LOGGERS = [['type' => 'notification', 'states' => [], 'level' => 'info', 'stop' => false, 'stopStates' => [], 'starter' => true, 'recipients' => []]];

    /** When a follow-up job starts: the run finished without errors, with errors / failed, or both. */
    public const array FOLLOW_UP_WHEN = ['success', 'error', 'always'];

    /** @param array<string, mixed> $data */
    public static function fromArray(string $id, array $data): self
    {
        $parameters = [];
        foreach (\is_array($data['parameters'] ?? null) ? $data['parameters'] : [] as $name => $override) {
            if (!\is_array($override)) {
                continue;
            }
            $override = array_filter([
                'label' => trim((string) ($override['label'] ?? '')),
                'value' => $override['value'] ?? null,
                'fixed' => (bool) ($override['fixed'] ?? false),
            ], static fn ($value) => '' !== $value && null !== $value && false !== $value && [] !== $value);
            if ([] !== $override) {
                $parameters[(string) $name] = $override;
            }
        }
        $schedule = \is_array($data['schedule'] ?? null) ? $data['schedule'] : [];
        // Access lists that are not what they should be never mean "everyone" (ADR-0025): a
        // malformed value locks the job, names that are no ids stay as unresolved entries.
        $access = ['view' => [], 'execute' => []];
        $unresolved = ['view' => self::names($data['accessUnresolved']['view'] ?? []), 'execute' => self::names($data['accessUnresolved']['execute'] ?? [])];
        if (null !== self::accessError($data['access'] ?? null)) {
            $unresolved = ['view' => [...$unresolved['view'], self::INVALID_ACCESS], 'execute' => [...$unresolved['execute'], self::INVALID_ACCESS]];
        } else {
            foreach (['view', 'execute'] as $list) {
                foreach ($data['access'][$list] ?? [] as $entry) {
                    if (\is_int($entry) || (\is_string($entry) && ctype_digit($entry))) {
                        $access[$list][] = (int) $entry;
                    } else {
                        $unresolved[$list][] = trim((string) $entry);
                    }
                }
                $access[$list] = array_values(array_unique($access[$list]));
                $unresolved[$list] = array_values(array_unique($unresolved[$list]));
            }
        }
        $context = \is_array($data['context'] ?? null) ? $data['context'] : [];
        $selection = \is_array($data['selection'] ?? null) ? $data['selection'] : [];
        $presets = [];
        foreach (\is_array($data['presets'] ?? null) ? $data['presets'] : [] as $preset) {
            if (\is_array($preset) && '' !== trim((string) ($preset['name'] ?? '')) && \is_array($preset['values'] ?? null)) {
                $presets[] = ['name' => trim((string) $preset['name']), 'values' => $preset['values']];
            }
        }

        return new self(
            $id,
            trim((string) ($data['name'] ?? '')),
            trim((string) ($data['command'] ?? '')),
            trim((string) ($data['arguments'] ?? '')),
            trim((string) ($data['description'] ?? '')),
            $parameters,
            $presets,
            trim((string) ($data['inputClass'] ?? '')),
            [
                'cron' => trim((string) ($schedule['cron'] ?? '')),
                'enabled' => (bool) ($schedule['enabled'] ?? false),
                'preset' => trim((string) ($schedule['preset'] ?? '')),
                'input' => isset($schedule['input']) && '' !== $schedule['input'] ? (int) $schedule['input'] : null,
            ],
            max(0, (int) ($data['maxParallel'] ?? 1)),
            max(0, (int) ($data['timeout'] ?? 0)),
            self::loggers($data),
            $access,
            (bool) ($data['readOnly'] ?? false),
            [
                'types' => array_values(array_intersect(self::CONTEXT_TYPES, (array) ($context['types'] ?? []))),
                'classes' => self::names($context['classes'] ?? []),
                'parameter' => trim((string) ($context['parameter'] ?? '')),
            ],
            self::followUpList($data['next'] ?? null),
            trim((string) ($data['group'] ?? '')),
            (bool) ($data['shortcut'] ?? false),
            ['enabled' => (bool) ($selection['enabled'] ?? false), 'classes' => self::names($selection['classes'] ?? [])],
            (bool) ($data['active'] ?? true),
            \is_array($data['cleanup'] ?? null) ? [
                'states' => array_values(array_intersect(self::RUN_END_STATES, (array) ($data['cleanup']['states'] ?? []))),
                'days' => max(0, (int) ($data['cleanup']['days'] ?? 0)),
                'keep' => max(0, (int) ($data['cleanup']['keep'] ?? 0)),
            ] : self::DEFAULT_CLEANUP,
            $unresolved,
        );
    }

    /**
     * What is wrong with the value of "access", null if nothing: it is absent
     * or a map with nothing but "view" and "execute", each a list of user/role
     * ids or (not with $idsOnly) names. A misspelt key or a plain value would
     * otherwise be read as "no limit" (ADR-0025).
     */
    public static function accessError(mixed $access, bool $idsOnly = false): ?string
    {
        if (null === $access) {
            return null;
        }
        if (!\is_array($access)) {
            return 'must be a map with the lists "view" and "execute", got '.get_debug_type($access);
        }
        if ([] !== $unknown = array_diff(array_map('strval', array_keys($access)), ['view', 'execute'])) {
            return 'unknown key "'.implode('", "', $unknown).'" - allowed are "view" and "execute"';
        }
        foreach ($access as $list => $entries) {
            if (!\is_array($entries) || !array_is_list($entries)) {
                return '"'.$list.'" must be a list of users or roles';
            }
            foreach ($entries as $entry) {
                $isId = \is_int($entry) || (\is_string($entry) && ctype_digit($entry));
                if (!$isId && ($idsOnly || !\is_string($entry) || '' === trim($entry))) {
                    return '"'.$list.'" must list '.($idsOnly ? 'ids of users or roles' : 'names or ids of users or roles');
                }
            }
        }

        return null;
    }

    /**
     * Keys of $data that are no key of a definition - a misspelt "access" or
     * "active" must not go unnoticed (ADR-0025).
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    public static function unknownKeys(array $data): array
    {
        return array_values(array_diff(array_map('strval', array_keys($data)), self::KEYS));
    }

    /**
     * Whether the user sees the job and its runs: definers and job runner admins always,
     * otherwise everyone with job_runner_view if no one is listed, else those
     * listed to see or to start it. A list with names that could not be
     * resolved is not "no one listed": it admits only who else is on it.
     */
    public function canView(User $user): bool
    {
        if ($user->isAllowed(Installer::DEFINE) || $user->isAllowed(Installer::ADMIN)) {
            return true;
        }

        return $user->isAllowed(Installer::VIEW)
            && ((!$this->limits('view') && !$this->limits('execute')) || self::lists($user, [...$this->access['view'], ...$this->access['execute']]));
    }

    /** Whether the user may start the job: active, job_runner_execute (with job_runner_view - the runs need it), and listed if anyone is listed to start it. */
    public function canExecute(User $user): bool
    {
        if (!$this->active || !$user->isAllowed(Installer::EXECUTE) || !$user->isAllowed(Installer::VIEW)) {
            return false;
        }
        if ($user->isAllowed(Installer::ADMIN)) {
            return true;
        }

        return $this->limits('execute') ? self::lists($user, $this->access['execute']) : $this->canView($user);
    }

    /** Whether the access list limits who may see / start the job - also if none of its entries exists on this system. */
    private function limits(string $list): bool
    {
        return [] !== $this->access[$list] || [] !== $this->accessUnresolved[$list];
    }

    /** Whether an access list names users or roles that do not exist on this system. */
    public function hasUnresolvedAccess(): bool
    {
        return [] !== $this->accessUnresolved['view'] || [] !== $this->accessUnresolved['execute'];
    }

    /** Whether the job is offered in the context menu of the element. */
    public function offersFor(ElementInterface $element): bool
    {
        if ('' === $this->context['parameter'] || !\in_array(Service::getElementType($element), $this->context['types'], true)) {
            return false;
        }

        return [] === $this->context['classes'] || ($element instanceof Concrete && \in_array($element->getClassName(), $this->context['classes'], true));
    }

    /** Whether the job is offered for objects of this class selected in a listing. */
    public function offersSelection(Concrete $object): bool
    {
        return $this->selection['enabled'] && ([] === $this->selection['classes'] || \in_array($object->getClassName(), $this->selection['classes'], true));
    }

    /**
     * The loggers, normalized - each with the keys of its type. Definitions of
     * before ADR-0012 have "notify" instead: the starter's notification, and
     * on errors (or always) recipients, e-mails and application logger.
     *
     * @param array<string, mixed> $data
     *
     * @return list<Logger>
     */
    private static function loggers(array $data): array
    {
        if (!\is_array($data['loggers'] ?? null)) {
            $notify = \is_array($data['notify'] ?? null) ? $data['notify'] : [];
            $states = 'always' === ($notify['when'] ?? 'errors') ? [] : ['finished_with_errors', 'failed'];
            $data['loggers'] = [
                ...self::DEFAULT_LOGGERS,
                ...('never' === ($notify['when'] ?? 'errors') ? [] : array_values(array_filter([
                    [] !== ($notify['recipients'] ?? []) ? ['type' => 'notification', 'states' => $states, 'starter' => false, 'recipients' => $notify['recipients']] : null,
                    [] !== ($notify['emails'] ?? []) ? ['type' => 'email', 'states' => $states, 'to' => $notify['emails']] : null,
                    ($notify['applicationLogger'] ?? false) ? ['type' => 'application_logger', 'states' => $states] : null,
                ]))),
            ];
        }
        $loggers = [];
        foreach ($data['loggers'] as $logger) {
            if (!\is_array($logger) || !\in_array($logger['type'] ?? null, self::LOGGER_TYPES, true)) {
                continue;
            }
            $loggers[] = [
                'type' => $logger['type'],
                'states' => array_values(array_intersect(self::RUN_END_STATES, (array) ($logger['states'] ?? []))),
                'level' => \in_array($logger['level'] ?? null, self::LOG_LEVELS, true) ? $logger['level'] : 'info',
                'stop' => (bool) ($logger['stop'] ?? false),
                'stopStates' => array_values(array_intersect(self::RUN_END_STATES, (array) ($logger['stopStates'] ?? []))),
                ...match ($logger['type']) {
                    'notification' => ['starter' => (bool) ($logger['starter'] ?? false), 'recipients' => self::ids($logger['recipients'] ?? [])],
                    'email' => [
                        'to' => self::names($logger['to'] ?? []),
                        'subject' => trim((string) ($logger['subject'] ?? '')),
                        'headline' => trim((string) ($logger['headline'] ?? '')),
                        'text' => (string) ($logger['text'] ?? ''),
                    ],
                    'monolog' => ['channel' => trim((string) ($logger['channel'] ?? ''))],
                    default => [],
                },
            ];
        }

        return $loggers;
    }

    /**
     * Whether the logger reacts to a run that ended in $state with entries up to $maxLevel.
     *
     * @param Logger $logger
     */
    public static function triggers(array $logger, string $state, string $maxLevel): bool
    {
        return ([] === $logger['states'] || \in_array($state, $logger['states'], true))
            && array_search($maxLevel, self::LOG_LEVELS, true) >= array_search($logger['level'], self::LOG_LEVELS, true);
    }

    /**
     * Whether no logger after this one runs: it reacted, "stop" is set and the
     * run ended in one of its "stopStates" (none = any).
     *
     * @param Logger $logger
     */
    public static function stops(array $logger, string $state): bool
    {
        return $logger['stop'] && ([] === $logger['stopStates'] || \in_array($state, $logger['stopStates'], true));
    }

    /** @return list<string> */
    private static function names(mixed $names): array
    {
        return array_values(array_filter(array_map(static fn ($name) => trim((string) $name), (array) $names)));
    }

    /** @param list<int> $ids */
    private static function lists(User $user, array $ids): bool
    {
        return \in_array($user->getId(), $ids, true) || [] !== array_intersect(array_map('intval', $user->getRoles()), $ids);
    }

    /** @return list<int> */
    private static function ids(mixed $ids): array
    {
        return array_values(array_unique(array_map('intval', array_filter((array) $ids, 'is_numeric'))));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'command' => $this->command,
            'arguments' => $this->arguments,
            'description' => $this->description,
            'parameters' => $this->parameters,
            'presets' => $this->presets,
            'inputClass' => $this->inputClass,
            'schedule' => $this->schedule,
            'maxParallel' => $this->maxParallel,
            'timeout' => $this->timeout,
            'loggers' => $this->loggers,
            'access' => $this->access,
            'readOnly' => $this->readOnly,
            'context' => $this->context,
            'next' => $this->next,
            'group' => $this->group,
            'shortcut' => $this->shortcut,
            'selection' => $this->selection,
            'active' => $this->active,
            'cleanup' => $this->cleanup,
            'accessUnresolved' => $this->accessUnresolved,
        ];
    }

    /** Values of the preset $name ([] if there is none). @return array<string, mixed> */
    public function presetValues(string $name): array
    {
        foreach ($this->presets as $preset) {
            if ($preset['name'] === $name) {
                return $preset['values'];
            }
        }

        return [];
    }

    /**
     * The same definition with the preset $name set to $values (replaced if it exists).
     *
     * @param array<string, mixed> $values
     */
    public function withPreset(string $name, array $values): self
    {
        $presets = array_values(array_filter($this->presets, static fn (array $preset) => $preset['name'] !== $name));
        $presets[] = ['name' => $name, 'values' => $values];
        usort($presets, static fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));

        return self::fromArray($this->id, ['presets' => $presets] + $this->toArray());
    }

    public function withoutPreset(string $name): self
    {
        $presets = array_values(array_filter($this->presets, static fn (array $preset) => $preset['name'] !== $name));

        return self::fromArray($this->id, ['presets' => $presets] + $this->toArray());
    }

    /**
     * Follow-up jobs of the data: each job once per "when" (ADR-0019).
     *
     * @return list<FollowUp>
     */
    private static function followUpList(mixed $next): array
    {
        $list = [];
        foreach (\is_array($next) ? $next : [] as $entry) {
            $job = \is_array($entry) ? trim((string) ($entry['job'] ?? '')) : '';
            if ('' === $job) {
                continue;
            }
            $when = \in_array($entry['when'] ?? null, self::FOLLOW_UP_WHEN, true) ? $entry['when'] : 'success';
            $list[$job."\0".$when] ??= ['job' => $job, 'when' => $when, 'passValues' => (bool) ($entry['passValues'] ?? false)];
        }

        return array_values($list);
    }

    /**
     * The follow-up jobs for a run that ended in $state (none after cancelling),
     * each job once.
     *
     * @return list<FollowUp>
     */
    public function followUps(string $state): array
    {
        $kind = match ($state) {
            'finished' => 'success',
            'finished_with_errors', 'failed' => 'error',
            default => null,
        };

        $followUps = [];
        foreach (null === $kind ? [] : $this->next as $next) {
            if (\in_array($next['when'], [$kind, 'always'], true)) {
                $followUps[$next['job']] ??= $next;
            }
        }

        return array_values($followUps);
    }

    /**
     * The fixed arguments as list, split like a shell does: whitespace
     * separates, double quotes group ("--title=a b" stays one argument).
     *
     * @return list<string>
     */
    public function argumentList(): array
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/', $this->arguments, $matches, \PREG_SET_ORDER);

        return array_map(static fn (array $match) => isset($match[2]) ? $match[2] : stripcslashes($match[1]), $matches);
    }
}
