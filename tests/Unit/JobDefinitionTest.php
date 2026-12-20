<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use PHPUnit\Framework\TestCase;

final class JobDefinitionTest extends TestCase
{
    public function testLoggersAreNormalizedAndOldNotifySettingsBecomeLoggers(): void
    {
        $loggers = JobDefinition::fromArray('x', ['loggers' => [
            ['type' => 'email', 'states' => ['failed', 'nonsense'], 'level' => 'loud', 'stop' => 1, 'stopStates' => ['failed', 'x'], 'to' => [' a@example.com ', ''], 'subject' => ' S ', 'channel' => 'x'],
            ['type' => 'monolog', 'channel' => ' app '],
            ['type' => 'unknown'],
            'x',
        ]])->loggers;
        self::assertSame([
            ['type' => 'email', 'states' => ['failed'], 'level' => 'info', 'stop' => true, 'stopStates' => ['failed'], 'to' => ['a@example.com'], 'subject' => 'S', 'headline' => '', 'text' => ''],
            ['type' => 'monolog', 'states' => [], 'level' => 'info', 'stop' => false, 'stopStates' => [], 'channel' => 'app'],
        ], $loggers);
        self::assertSame([], JobDefinition::fromArray('x', ['loggers' => []])->loggers);

        // before ADR-0012: "notify"
        $errors = ['finished_with_errors', 'failed'];
        self::assertSame([
            ...JobDefinition::DEFAULT_LOGGERS,
            ['type' => 'notification', 'states' => $errors, 'level' => 'info', 'stop' => false, 'stopStates' => [], 'starter' => false, 'recipients' => [3, 5]],
            ['type' => 'email', 'states' => $errors, 'level' => 'info', 'stop' => false, 'stopStates' => [], 'to' => ['a@example.com'], 'subject' => '', 'headline' => '', 'text' => ''],
            ['type' => 'application_logger', 'states' => $errors, 'level' => 'info', 'stop' => false, 'stopStates' => []],
        ], JobDefinition::fromArray('x', ['notify' => ['when' => 'errors', 'recipients' => [3, '5', 'x'], 'emails' => [' a@example.com '], 'applicationLogger' => 1]])->loggers);
        self::assertSame(JobDefinition::DEFAULT_LOGGERS, JobDefinition::fromArray('x', ['notify' => ['when' => 'never', 'recipients' => [3]]])->loggers);
    }

    public function testALoggerReactsToItsStatesAndLevel(): void
    {
        $logger = ['type' => 'console', 'states' => ['failed', 'finished_with_errors'], 'level' => 'warning', 'stop' => false, 'stopStates' => []];
        self::assertTrue(JobDefinition::triggers($logger, 'failed', 'error'));
        self::assertTrue(JobDefinition::triggers($logger, 'finished_with_errors', 'warning'));
        self::assertFalse(JobDefinition::triggers($logger, 'finished_with_errors', 'info'));
        self::assertFalse(JobDefinition::triggers($logger, 'finished', 'error'));
        self::assertTrue(JobDefinition::triggers(['states' => [], 'level' => 'info'] + $logger, 'cancelled', 'info'));

        self::assertFalse(JobDefinition::stops($logger, 'failed'));
        self::assertTrue(JobDefinition::stops(['stop' => true] + $logger, 'failed')); // no stop states = any
        self::assertTrue(JobDefinition::stops(['stop' => true, 'stopStates' => ['failed']] + $logger, 'failed'));
        self::assertFalse(JobDefinition::stops(['stop' => true, 'stopStates' => ['failed']] + $logger, 'finished_with_errors'));
    }

    public function testFromArrayTrimsAndToArrayRoundTrips(): void
    {
        $definition = JobDefinition::fromArray('abc', ['name' => ' Import ', 'command' => ' app:import ', 'arguments' => ' --all ', 'unknown' => 1]);

        self::assertSame(['id' => 'abc', 'name' => 'Import', 'command' => 'app:import', 'arguments' => '--all', 'description' => '', 'parameters' => [], 'presets' => [], 'inputClass' => '', 'schedule' => JobDefinition::NO_SCHEDULE, 'maxParallel' => 1, 'timeout' => 0, 'loggers' => JobDefinition::DEFAULT_LOGGERS, 'access' => JobDefinition::NO_ACCESS_LIMIT, 'readOnly' => false, 'context' => JobDefinition::NO_CONTEXT, 'next' => [], 'group' => '', 'shortcut' => false, 'selection' => JobDefinition::NO_SELECTION, 'active' => true, 'cleanup' => JobDefinition::DEFAULT_CLEANUP, 'accessUnresolved' => JobDefinition::NO_ACCESS_LIMIT], $definition->toArray());
    }

    public function testScheduleLimitsAndNotificationAreNormalized(): void
    {
        $definition = JobDefinition::fromArray('abc', [
            'schedule' => ['cron' => ' 0 3 * * * ', 'enabled' => 1, 'preset' => ' Small ', 'input' => '42'],
            'maxParallel' => -2,
            'timeout' => '15',
            'presets' => [['name' => 'Small', 'values' => ['limit' => 1]]],
        ]);

        self::assertSame(['cron' => '0 3 * * *', 'enabled' => true, 'preset' => 'Small', 'input' => 42], $definition->schedule);
        self::assertSame(0, $definition->maxParallel);
        self::assertSame(15, $definition->timeout);
        self::assertSame(['states' => ['failed'], 'days' => 0, 'keep' => 2], JobDefinition::fromArray('x', ['cleanup' => ['states' => ['failed', 'running'], 'days' => -4, 'keep' => '2']])->cleanup);
        self::assertSame(['limit' => 1], $definition->presetValues('Small'));
        self::assertSame([], $definition->presetValues('missing'));
        self::assertSame(['view' => [], 'execute' => []], $definition->access);
        $named = JobDefinition::fromArray('x', ['access' => ['view' => ['7', 'x'], 'execute' => [1, 2, 2]]]);
        self::assertSame(['view' => [7], 'execute' => [1, 2]], $named->access);
        self::assertSame(['view' => ['x'], 'execute' => []], $named->accessUnresolved, 'a name is no id - and not "nobody listed" either');
        self::assertSame(
            [['job' => 'b', 'when' => 'success', 'passValues' => true], ['job' => 'c', 'when' => 'error', 'passValues' => false]],
            JobDefinition::fromArray('x', ['next' => [['job' => ' b ', 'when' => 'nonsense', 'passValues' => 1], ['job' => 'c', 'when' => 'error'], ['job' => ''], 'x']])->next,
        );
        self::assertSame(['types' => ['object', 'asset'], 'classes' => ['Product'], 'parameter' => 'id'], JobDefinition::fromArray('x', ['context' => ['types' => ['asset', 'object', 'folder'], 'classes' => [' Product ', ''], 'parameter' => ' id ']])->context);
        $grouped = JobDefinition::fromArray('x', ['group' => ' Imports ', 'shortcut' => 1]);
        self::assertSame('Imports', $grouped->group);
        self::assertTrue($grouped->shortcut);
        self::assertSame(['enabled' => true, 'classes' => ['Product']], JobDefinition::fromArray('x', ['selection' => ['enabled' => 1, 'classes' => [' Product ', '']]])->selection);
        // presets keep the rest of the definition
        self::assertSame($definition->schedule, $definition->withPreset('Big', [])->schedule);
    }

    public function testEmptyOverridesAndInvalidPresetsAreDropped(): void
    {
        $definition = JobDefinition::fromArray('abc', [
            'parameters' => ['limit' => ['label' => ' Limit ', 'value' => '5', 'fixed' => true], 'empty' => ['label' => '', 'value' => null, 'fixed' => false], 'broken' => 'x'],
            'presets' => [['name' => ' Small ', 'values' => ['limit' => 1]], ['name' => '', 'values' => []], ['name' => 'no values']],
            'inputClass' => 'Input',
        ]);

        self::assertSame(['limit' => ['label' => 'Limit', 'value' => '5', 'fixed' => true]], $definition->parameters);
        self::assertSame([['name' => 'Small', 'values' => ['limit' => 1]]], $definition->presets);
        self::assertSame('Input', $definition->inputClass);
    }

    public function testPresetsAreReplacedByNameAndSorted(): void
    {
        $definition = (new JobDefinition('x', 'X', 'app:x'))
            ->withPreset('b', ['limit' => 1])
            ->withPreset('a', ['limit' => 2])
            ->withPreset('b', ['limit' => 3]);

        self::assertSame([['name' => 'a', 'values' => ['limit' => 2]], ['name' => 'b', 'values' => ['limit' => 3]]], $definition->presets);
        self::assertSame([['name' => 'b', 'values' => ['limit' => 3]]], $definition->withoutPreset('a')->presets);
    }

    public function testArgumentListSplitsLikeAShell(): void
    {
        $definition = new JobDefinition('x', 'X', 'app:x', '12  --limit=5 "--title=a b" "say \"hi\""');

        self::assertSame(['12', '--limit=5', '--title=a b', 'say "hi"'], $definition->argumentList());
        self::assertSame([], (new JobDefinition('x', 'X', 'app:x'))->argumentList());
    }

    public function testAFollowUpJobIsStartedOnceEvenIfListedSeveralTimes(): void
    {
        $definition = JobDefinition::fromArray('a', ['name' => 'A', 'command' => 'app:a', 'next' => [
            ['job' => 'b', 'when' => 'success'],
            ['job' => 'b', 'when' => 'success'],
            ['job' => 'b', 'when' => 'always'],
            ['job' => 'c', 'when' => 'error'],
        ]]);

        self::assertCount(3, $definition->next);
        self::assertSame(['b'], array_column($definition->followUps('finished'), 'job'));
        self::assertSame(['b', 'c'], array_column($definition->followUps('failed'), 'job'));
        self::assertSame([], $definition->followUps('cancelled'));
    }

    public function testAnAccessValueOfTheWrongShapeIsAnErrorAndNeverMeansEveryone(): void
    {
        foreach ([null, [], ['view' => []], ['execute' => ['editors', 7, '8']], ['view' => ['#12'], 'execute' => []]] as $valid) {
            self::assertNull(JobDefinition::accessError($valid), json_encode($valid) ?: '');
        }
        $invalid = [
            'a plain value' => 'editors',
            'a list' => ['editors'],
            'a misspelt key' => ['execut' => ['editors']],
            'a plain value as list' => ['execute' => 'editors'],
            'a map as list' => ['execute' => ['a' => 'editors']],
            'an empty name' => ['view' => [' ']],
            'a nested value' => ['view' => [['editors']]],
            'a boolean' => ['view' => [true]],
        ];
        foreach ($invalid as $what => $access) {
            self::assertNotNull(JobDefinition::accessError($access), $what);
            // whoever reads it anyway (stored data): locked, not open
            $definition = JobDefinition::fromArray('x', ['name' => 'x', 'command' => 'app:x', 'access' => $access]);
            self::assertSame(JobDefinition::NO_ACCESS_LIMIT, $definition->access, $what);
            self::assertSame(['view' => [JobDefinition::INVALID_ACCESS], 'execute' => [JobDefinition::INVALID_ACCESS]], $definition->accessUnresolved, $what);
            self::assertTrue($definition->hasUnresolvedAccess(), $what);
        }
        self::assertStringContainsString('"execut"', (string) JobDefinition::accessError(['execut' => ['editors']]));
        self::assertNull(JobDefinition::accessError(['execute' => [7, '8']], idsOnly: true));
        self::assertNotNull(JobDefinition::accessError(['execute' => ['editors']], idsOnly: true));
    }

    public function testKeysADefinitionDoesNotHaveAreFound(): void
    {
        self::assertSame([], JobDefinition::unknownKeys(JobDefinition::fromArray('x', ['name' => 'x', 'command' => 'app:x'])->toArray()));
        self::assertSame([], JobDefinition::unknownKeys(['name' => 'x', 'notify' => []]));
        self::assertSame(['acess', 'activ'], JobDefinition::unknownKeys(['name' => 'x', 'acess' => [], 'activ' => false]));
    }
}
