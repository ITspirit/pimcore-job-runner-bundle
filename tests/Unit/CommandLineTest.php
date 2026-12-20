<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Execution\CommandLine;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandLineTest extends TestCase
{
    private const array PARAMETERS = [
        ['name' => 'source', 'kind' => 'argument', 'type' => 'value', 'required' => true, 'default' => null, 'description' => ''],
        ['name' => 'ids', 'kind' => 'argument', 'type' => 'array', 'required' => false, 'default' => [], 'description' => ''],
        ['name' => 'limit', 'kind' => 'option', 'type' => 'value', 'required' => false, 'default' => '10', 'description' => ''],
        ['name' => 'tag', 'kind' => 'option', 'type' => 'array', 'required' => false, 'default' => [], 'description' => ''],
        ['name' => 'dry-run', 'kind' => 'option', 'type' => 'flag', 'required' => false, 'default' => false, 'description' => ''],
        ['name' => 'env-name', 'kind' => 'option', 'type' => 'value', 'required' => false, 'default' => null, 'description' => ''],
    ];

    public function testArgumentsInOrderThenOptions(): void
    {
        $arguments = CommandLine::build(self::PARAMETERS, [], [
            'dry-run' => true,
            'tag' => ['a b', '', 'c'],
            'limit' => 5,
            'ids' => [1, '2'],
            'source' => ' file.csv ',
        ]);

        self::assertSame(['--limit=5', '--tag=a b', '--tag=c', '--dry-run', '--', 'file.csv', '1', '2'], $arguments);
    }

    public function testJobClassesGetTheValuesThatApply(): void
    {
        self::assertSame(
            ['source' => 'fixed', 'ids' => ['1'], 'dry-run' => true],
            CommandLine::values(self::PARAMETERS, ['source' => ['value' => 'fixed', 'fixed' => true]], ['source' => 'x', 'ids' => [1], 'limit' => '', 'dry-run' => true]),
        );
    }

    public function testFixedParametersAreAppliedBeforeValuesAreResolved(): void
    {
        $overrides = ['limit' => ['value' => '99', 'fixed' => true], 'env-name' => ['fixed' => true], 'tag' => ['value' => ['d']], 'gone' => ['value' => 'x', 'fixed' => true]];

        // a fixed value replaces the given one, fixed without value removes it, a default (not fixed) does nothing here;
        // fixed parameters the command no longer has are ignored
        self::assertSame(
            ['source' => 'x', 'limit' => '99'],
            CommandLine::withFixed(self::PARAMETERS, $overrides, ['source' => 'x', 'limit' => '1', 'env-name' => 'prod']),
        );
    }

    public function testEmptyValuesAndFalseFlagsAreNotPassed(): void
    {
        self::assertSame(['--', 'x'], CommandLine::build(self::PARAMETERS, [], ['source' => 'x', 'limit' => '', 'dry-run' => false, 'tag' => []]));

        // a value starting with "-" stays a value - after "--"
        self::assertSame(['--', '--force'], CommandLine::build(self::PARAMETERS, [], ['source' => '--force']));
    }

    public function testFixedValuesWinAndFixedWithoutValueIsNeverPassed(): void
    {
        $overrides = ['limit' => ['value' => '99', 'fixed' => true], 'env-name' => ['fixed' => true], 'tag' => ['value' => ['d'], 'label' => 'Tags']];

        $arguments = CommandLine::build(self::PARAMETERS, $overrides, ['source' => 'x', 'limit' => '1', 'env-name' => 'prod']);

        self::assertSame(['--limit=99', '--', 'x'], $arguments);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function invalidValues(): iterable
    {
        yield 'unknown' => [['source' => 'x', 'nope' => 1], 'job-runner.error.parameter-unknown', 'nope'];
        yield 'required missing' => [['limit' => '1'], 'job-runner.error.parameter-required', 'source'];
        yield 'flag not boolean' => [['source' => 'x', 'dry-run' => 'yes'], 'job-runner.error.parameter-invalid', 'dry-run'];
        yield 'value not scalar' => [['source' => ['x']], 'job-runner.error.parameter-invalid', 'source'];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('invalidValues')]
    public function testInvalidValuesAreRejected(array $values, string $key, string $name): void
    {
        try {
            CommandLine::build(self::PARAMETERS, [], $values);
            self::fail('No InvalidInput');
        } catch (InvalidInput $e) {
            self::assertSame($key, $e->getMessage());
            self::assertSame(['name' => $name], $e->params);
        }
    }

    public function testALaterArgumentNeedsTheEarlierOnes(): void
    {
        $parameters = [
            ['name' => 'first', 'kind' => 'argument', 'type' => 'value', 'required' => false, 'default' => null, 'description' => ''],
            ['name' => 'second', 'kind' => 'argument', 'type' => 'value', 'required' => false, 'default' => null, 'description' => ''],
        ];
        self::assertSame(['--', 'a'], CommandLine::build($parameters, [], ['first' => 'a']));

        $this->expectExceptionMessage('job-runner.error.parameter-required');
        CommandLine::build($parameters, [], ['second' => 'b']);
    }

    public function testValuesAreCheckedAgainstTheFieldOfTheJobParameter(): void
    {
        $option = static fn (string $type, array $input) => ['name' => 'x', 'kind' => 'option', 'type' => $type, 'required' => false, 'default' => null, 'description' => '', 'input' => $input];
        $valid = [
            [$option('value', ['type' => 'select', 'options' => [['value' => 'full', 'label' => 'Full']]]), 'full'],
            [$option('array', ['type' => 'language', 'options' => [['value' => 'de', 'label' => 'de'], ['value' => 'en', 'label' => 'en']]]), ['de', 'en']],
            [$option('value', ['type' => 'number', 'min' => 1, 'max' => 10]), '10'],
            [$option('value', ['type' => 'date']), '2026-02-28'],
            [$option('value', ['type' => 'element']), 12],
            [$option('value', ['type' => 'folder']), '/Products'],
            [$option('value', ['type' => 'text', 'pattern' => '^[A-Z]{3}$']), 'ABC'],
        ];
        foreach ($valid as [$parameter, $value]) {
            self::assertNotSame([], CommandLine::build([$parameter], [], ['x' => $value]));
        }

        $invalid = [
            [$option('value', ['type' => 'select', 'options' => [['value' => 'full', 'label' => 'Full']]]), 'other'],
            [$option('array', ['type' => 'language', 'options' => [['value' => 'de', 'label' => 'de']]]), ['de', 'fr']],
            [$option('value', ['type' => 'number', 'min' => 1, 'max' => 10]), '11'],
            [$option('value', ['type' => 'number']), 'ten'],
            [$option('value', ['type' => 'date']), '2026-02-30'],
            [$option('value', ['type' => 'element']), 'abc'],
            [$option('value', ['type' => 'folder']), 'Products'],
            [$option('value', ['type' => 'text', 'pattern' => '^[A-Z]{3}$']), 'abcd'],
        ];
        foreach ($invalid as [$parameter, $value]) {
            try {
                CommandLine::build([$parameter], [], ['x' => $value]);
                self::fail('Accepted '.json_encode($value));
            } catch (InvalidInput $e) {
                self::assertSame('job-runner.error.parameter-invalid', $e->getMessage());
            }
        }
    }
}
