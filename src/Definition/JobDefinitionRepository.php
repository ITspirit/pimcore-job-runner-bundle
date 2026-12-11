<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Definition;

use Pimcore\Model\Tool\SettingsStore;

/**
 * Job definitions in Pimcore's settings store (scope job_runner_definition,
 * JSON per definition) - so they can be moved between systems like other
 * settings store entries.
 */
final class JobDefinitionRepository
{
    public const string SCOPE = 'job_runner_definition';

    /**
     * @param array<string, array<string, mixed>> $configured definitions of the configuration
     *                                                         (job_runner.definitions) by id - read-only
     */
    public function __construct(private readonly array $configured = [])
    {
    }

    /** @return list<JobDefinition> sorted by name */
    public function all(): array
    {
        $ids = array_unique([...array_map('strval', array_keys($this->configured)), ...SettingsStore::getIdsByScope(self::SCOPE)]);
        $definitions = array_values(array_filter(array_map($this->get(...), $ids)));
        usort($definitions, static fn (JobDefinition $a, JobDefinition $b) => strnatcasecmp($a->name, $b->name));

        return $definitions;
    }

    public function get(string $id): ?JobDefinition
    {
        if (isset($this->configured[$id])) {
            return JobDefinition::fromArray($id, ['readOnly' => true] + DefinitionTransfer::import($this->configured[$id])[0]);
        }
        $data = SettingsStore::get($id, self::SCOPE)?->getData();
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
