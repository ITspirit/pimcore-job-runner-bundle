<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Normalizer\NormalizerInterface;

/**
 * A DataObject as input of a run (ADR-0003): its field values normalized
 * (Pimcore's NormalizerInterface - relations become {type, id}), stored in
 * the run; fields named like a parameter of the command (case and "-"/"_"
 * ignored) are also passed on the command line.
 */
final class InputObject
{
    /** @return array{id: int, class: string, path: string, values: array<string, mixed>} */
    public static function snapshot(Concrete $object): array
    {
        $values = [];
        foreach ($object->getClass()->getFieldDefinitions() as $name => $definition) {
            if (!$definition instanceof NormalizerInterface || $definition instanceof CalculatedValue || $definition instanceof ReverseObjectRelation) {
                continue;
            }
            $values[$name] = $definition->normalize($object->get($name), ['object' => $object, 'fieldname' => $name]);
        }

        return ['id' => (int) $object->getId(), 'class' => $object->getClassName(), 'path' => $object->getRealFullPath(), 'values' => $values];
    }

    /** Titles of mandatory fields without value (top level). @return list<string> */
    public static function missingMandatory(Concrete $object): array
    {
        $missing = [];
        foreach ($object->getClass()->getFieldDefinitions() as $name => $definition) {
            if ($definition->getMandatory() && $definition->isEmpty($object->get($name))) {
                $missing[] = $definition->getTitle() ?: $name;
            }
        }

        return $missing;
    }

    /**
     * Values for the command line: for every parameter a field with the same
     * name; relations as ids. Values that cannot be passed are left out.
     *
     * @param array<string, mixed>        $values     normalized (snapshot()['values'])
     * @param list<array{name: string}>   $parameters
     *
     * @return array<string, mixed>
     */
    public static function commandValues(array $values, array $parameters): array
    {
        $fields = [];
        foreach ($values as $name => $value) {
            $fields[self::key((string) $name)] = $value;
        }
        $result = [];
        foreach ($parameters as $parameter) {
            $value = self::plain($fields[self::key($parameter['name'])] ?? null);
            if (null !== $value && '' !== $value && [] !== $value) { // empty: the definition's default applies
                $result[$parameter['name']] = $value;
            }
        }

        return $result;
    }

    private static function key(string $name): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', $name) ?? $name);
    }

    /** @return bool|int|float|string|list<int|float|string>|null */
    private static function plain(mixed $value): bool|int|float|string|array|null
    {
        if (null === $value || \is_scalar($value)) {
            return $value;
        }
        if (!\is_array($value)) {
            return null;
        }
        if (isset($value['id']) && \is_scalar($value['id'])) {
            return $value['id'];
        }
        $items = [];
        foreach ($value as $item) {
            $item = self::plain($item);
            if (\is_array($item) || \is_bool($item)) {
                return null;
            }
            if (null !== $item) {
                $items[] = $item;
            }
        }

        return array_is_list($value) ? $items : null;
    }
}
