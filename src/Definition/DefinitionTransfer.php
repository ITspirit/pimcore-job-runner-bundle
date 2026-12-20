<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Definition;

use Pimcore\Model\DataObject;
use Pimcore\Model\User;

/**
 * Definitions between systems (export/import) and in the configuration: ids
 * differ per system, so users and roles are written as names and the
 * scheduled input object as path; import resolves them on the target system.
 */
final class DefinitionTransfer
{
    /** @return array<string, mixed> */
    public static function export(JobDefinition $definition): array
    {
        $data = $definition->toArray();
        unset($data['readOnly']);
        $data['loggers'] = array_map(static fn (array $logger) => isset($logger['recipients']) ? ['recipients' => self::names($logger['recipients'])] + $logger : $logger, $definition->loggers);
        // Unresolved names stay in the lists, ids without a user or role as "#<id>": the limit must not get lost on the way.
        $data['access'] = [
            'view' => [...self::names($definition->access['view'], true), ...$definition->accessUnresolved['view']],
            'execute' => [...self::names($definition->access['execute'], true), ...$definition->accessUnresolved['execute']],
        ];
        unset($data['accessUnresolved']);
        if (null !== $definition->schedule['input']) {
            $data['schedule']['input'] = DataObject::getById($definition->schedule['input'])?->getRealFullPath();
        }

        return $data;
    }

    /**
     * Data for JobDefinition::fromArray(): names of users/roles and the input
     * path replaced by ids (ids are kept if they exist here).
     *
     * Entries of the access lists that are no user or role on this system
     * are kept as "accessUnresolved": an access list that lost entries must
     * not become "everyone" (ADR-0021). The caller decides what to do with
     * them (import: refuse, configuration: the list stays a limit).
     *
     * @param array<string, mixed> $data
     *
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<string>} data, what was not found, what of it in access lists
     */
    public static function import(array $data): array
    {
        $unknown = [];
        $ids = static function (mixed $entries) use (&$unknown): array {
            $ids = [];
            foreach ((array) $entries as $entry) {
                if (is_numeric($entry) && null !== User\AbstractUser::getById((int) $entry)) {
                    $ids[] = (int) $entry;
                } elseif (is_numeric($entry)) {
                    $unknown[] = '#'.(int) $entry;
                } elseif (null !== $id = (User::getByName((string) $entry) ?? User\Role::getByName((string) $entry))?->getId()) {
                    $ids[] = $id;
                } else {
                    $unknown[] = (string) $entry;
                }
            }

            return $ids;
        };
        if (\is_array($data['notify'] ?? null)) { // before ADR-0012
            $data['notify']['recipients'] = $ids($data['notify']['recipients'] ?? []);
        }
        if (\is_array($data['loggers'] ?? null)) {
            $data['loggers'] = array_map(static fn ($logger) => \is_array($logger) && isset($logger['recipients']) ? ['recipients' => $ids($logger['recipients'])] + $logger : $logger, $data['loggers']);
        }
        $accessUnknown = [];
        unset($data['accessUnresolved']);
        if (\is_array($data['access'] ?? null)) {
            $others = $unknown;
            $unknown = [];
            $access = [];
            foreach (['view', 'execute'] as $list) {
                $before = \count($unknown);
                $access[$list] = $ids($data['access'][$list] ?? []);
                $data['accessUnresolved'][$list] = \array_slice($unknown, $before);
            }
            $data['access'] = $access;
            $accessUnknown = $unknown;
            $unknown = [...$others, ...$unknown];
        }
        $input = $data['schedule']['input'] ?? null;
        if (\is_string($input) && '' !== $input && !is_numeric($input)) {
            $data['schedule']['input'] = DataObject::getByPath($input)?->getId();
            if (null === $data['schedule']['input']) {
                $unknown[] = $input;
            }
        }
        unset($data['readOnly']);

        return [$data, $unknown, $accessUnknown];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<string>
     */
    private static function names(array $ids, bool $keepMissing = false): array
    {
        return array_values(array_filter(array_map(static fn (int $id) => User\AbstractUser::getById($id)?->getName() ?? ($keepMissing ? '#'.$id : null), $ids)));
    }
}
