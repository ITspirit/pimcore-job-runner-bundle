<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Itspirit\JobRunnerBundle\Attribute\JobParameter;

/**
 * Turns start values into command line arguments: "--name=value" options,
 * "--name" flags, arrays repeated, then "--" and the positional arguments in
 * their order - after "--" a value starting with "-" stays a value and cannot
 * add options (e.g. --env, or ones the definition fixed or hid).
 * Fixed values of the definition win over given ones; everything is
 * validated against the command's parameters.
 *
 * @phpstan-import-type Override from \Itspirit\JobRunnerBundle\Definition\JobDefinition
 */
final class CommandLine
{
    /**
     * @param list<array{name: string, kind: string, type: string, required: bool, default: mixed, description: string, input?: array<string, mixed>}> $parameters of the command (CommandCatalog::parameters())
     * @param array<string, Override>                                                                                  $overrides  of the definition
     * @param array<string, mixed>                                                                                     $values     from the start form or the input object
     *
     * @return list<string>
     */
    public static function build(array $parameters, array $overrides, array $values): array
    {
        $values = self::values($parameters, $overrides, $values);
        $positional = [];
        $options = [];
        $missing = null;
        foreach ($parameters as $parameter) {
            $name = $parameter['name'];
            $value = $values[$name] ?? null;
            if ('argument' === $parameter['kind']) {
                if (null === $value) {
                    $missing ??= $name;
                    continue;
                }
                if (null !== $missing) {
                    // A later argument can only be given if the earlier ones are.
                    throw new InvalidInput('job-runner.error.parameter-required', ['name' => $missing]);
                }
                array_push($positional, ...(array) $value);
                continue;
            }
            if (true === $value) {
                $options[] = '--'.$name;
            } elseif (\is_string($value)) {
                $options[] = '--'.$name.'='.$value;
            } elseif (\is_array($value)) {
                foreach ($value as $item) {
                    $options[] = '--'.$name.'='.$item;
                }
            }
        }

        return [] === $positional ? $options : [...$options, '--', ...$positional];
    }

    /**
     * The values with the definition's fixed parameters applied: a fixed value
     * replaces what was given, fixed without a value removes it. JobStarter
     * does this first, so that what it checks and resolves (elements, folders,
     * uploads) is what the command gets (ADR-0022).
     *
     * @param list<array{name: string, ...}> $parameters
     * @param array<string, Override>        $overrides
     * @param array<string, mixed>           $values
     *
     * @return array<string, mixed>
     */
    public static function withFixed(array $parameters, array $overrides, array $values): array
    {
        foreach (array_column($parameters, 'name') as $name) {
            if (!($overrides[$name]['fixed'] ?? false)) {
                continue;
            }
            if (isset($overrides[$name]['value'])) {
                $values[$name] = $overrides[$name]['value'];
            } else {
                unset($values[$name]);
            }
        }

        return $values;
    }

    /**
     * The values that apply: fixed values of the definition win, everything
     * normalized and checked (required, field of the #[JobParameter]); not
     * given values are left out. Job classes get these instead of a command
     * line.
     *
     * @param list<array{name: string, kind: string, type: string, required: bool, default: mixed, description: string, input?: array<string, mixed>}> $parameters
     * @param array<string, Override>                                                                                                                 $overrides
     * @param array<string, mixed>                                                                                                                    $values
     *
     * @return array<string, bool|string|list<string>>
     */
    public static function values(array $parameters, array $overrides, array $values): array
    {
        $known = array_column($parameters, 'name');
        foreach (array_keys($values) as $name) {
            if (!\in_array($name, $known, true)) {
                throw new InvalidInput('job-runner.error.parameter-unknown', ['name' => (string) $name]);
            }
        }

        $result = [];
        foreach ($parameters as $parameter) {
            $name = $parameter['name'];
            $value = ($overrides[$name]['fixed'] ?? false) ? ($overrides[$name]['value'] ?? null) : ($values[$name] ?? null);
            $value = self::normalize($value, $parameter['type'], $name);
            if (null === $value || [] === $value || false === $value) {
                if ($parameter['required']) {
                    throw new InvalidInput('job-runner.error.parameter-required', ['name' => $name]);
                }
                continue;
            }
            foreach (\is_string($value) ? [$value] : (\is_array($value) ? $value : []) as $item) {
                self::check($item, $parameter['input'] ?? [], $name);
            }
            $result[$name] = $value;
        }

        return $result;
    }

    /** @return bool|string|list<string>|null null/[]/false = not given */
    private static function normalize(mixed $value, string $type, string $name): bool|string|array|null
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if ('flag' === $type) {
            if (!\is_bool($value) && !\in_array($value, [0, 1, '0', '1'], true)) {
                throw new InvalidInput('job-runner.error.parameter-invalid', ['name' => $name]);
            }

            return (bool) $value;
        }
        if ('array' === $type) {
            $items = \is_array($value) ? $value : [$value];
            $items = array_map(static fn ($item) => self::scalar($item, $name), array_values($items));

            return array_values(array_filter($items, static fn (string $item) => '' !== $item));
        }

        return self::scalar($value, $name);
    }

    /**
     * Value against the #[JobParameter] field: one of the options, a number
     * in range, a date, an element id, a folder path, the pattern.
     *
     * @param array<string, mixed> $input
     */
    private static function check(string $value, array $input, string $name): void
    {
        $valid = match ($input['type'] ?? JobParameter::TEXT) {
            JobParameter::SELECT, JobParameter::CLASS_NAME, JobParameter::LANGUAGE => \in_array($value, array_column($input['options'] ?? [], 'value'), true),
            JobParameter::NUMBER => is_numeric($value) && (!isset($input['min']) || $value >= $input['min']) && (!isset($input['max']) || $value <= $input['max']),
            JobParameter::DATE => false !== ($date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value)) && $date->format('Y-m-d') === $value,
            JobParameter::ELEMENT => ctype_digit($value),
            JobParameter::FOLDER => str_starts_with($value, '/'),
            default => true,
        };
        if ($valid && isset($input['pattern'])) {
            $valid = 1 === @preg_match('{'.$input['pattern'].'}u', $value);
        }
        if (!$valid) {
            throw new InvalidInput('job-runner.error.parameter-invalid', ['name' => $name]);
        }
    }

    private static function scalar(mixed $value, string $name): string
    {
        if (\is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (!\is_scalar($value)) {
            throw new InvalidInput('job-runner.error.parameter-invalid', ['name' => $name]);
        }

        return trim((string) $value);
    }
}
