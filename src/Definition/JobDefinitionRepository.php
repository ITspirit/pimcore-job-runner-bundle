<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Definition;

use Pimcore\Db;
use Pimcore\Model\Tool\SettingsStore;

/**
 * Job definitions in Pimcore's settings store (scope job_runner_definition,
 * JSON per definition) - so they can be moved between systems like other
 * settings store entries.
 */
final class JobDefinitionRepository
{
    public const string SCOPE = 'job_runner_definition';

    /** Table of Pimcore's settings store (read directly for all definitions at once). */
    private const string SETTINGS_TABLE = 'settings_store';

    /**
     * @param array<string, array<string, mixed>> $configured definitions of the configuration
     *                                                         (job_runner.definitions) by id - read-only
     */
    public function __construct(private readonly array $configured = [])
    {
    }

    /**
     * All definitions - the stored ones read in one query (lists, schedule
     * ticks and the maintenance task call this often).
     *
     * @return list<JobDefinition> sorted by name
     */
    public function all(): array
    {
        $definitions = [];
        foreach (array_keys($this->configured) as $id) {
            $definitions[(string) $id] = $this->configuredDefinition((string) $id);
        }
        $stored = Db::get()->fetchAllKeyValue('SELECT id, data FROM '.self::SETTINGS_TABLE.' WHERE scope = ?', [self::SCOPE]);
        foreach ($stored as $id => $data) {
            $definitions[(string) $id] ??= self::stored((string) $id, $data);
        }
        $definitions = array_values(array_filter($definitions));
        usort($definitions, static fn (JobDefinition $a, JobDefinition $b) => strnatcasecmp($a->name, $b->name));

        return $definitions;
    }

    public function get(string $id): ?JobDefinition
    {
        if (isset($this->configured[$id])) {
            return $this->configuredDefinition($id);
        }

        return self::stored($id, SettingsStore::get($id, self::SCOPE)?->getData());
    }

    private function configuredDefinition(string $id): JobDefinition
    {
        return JobDefinition::fromArray($id, ['readOnly' => true] + DefinitionTransfer::import($this->configured[$id])[0]);
    }

    private static function stored(string $id, mixed $data): ?JobDefinition
    {
        $data = \is_string($data) ? json_decode($data, true) : null;

        return \is_array($data) ? JobDefinition::fromArray($id, $data) : null;
    }

    public function save(JobDefinition $definition): void
    {
        $data = $definition->toArray();
        unset($data['id'], $data['readOnly']);
        SettingsStore::set($definition->id, json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), SettingsStore::TYPE_STRING, self::SCOPE);
    }

    public function delete(string $id): void
    {
        SettingsStore::delete($id, self::SCOPE);
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
