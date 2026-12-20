<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Run\RunView;
use PHPUnit\Framework\TestCase;

final class RunViewTest extends TestCase
{
    private const array RUN = [
        'id' => 7, 'name' => 'Import', 'definition' => 'abc', 'command' => 'app:import --token=fixed -- file.csv', 'commandName' => 'app:import',
        'state' => 'finished', 'error' => null, 'exitCode' => 0, 'values' => ['file' => 'file.csv'], 'progress' => null, 'message' => null,
        'warnings' => [], 'warningCount' => 0, 'artifacts' => [], 'scheduled' => false, 'element' => null, 'selection' => null, 'previous' => null, 'reportFailed' => null,
        'input' => null, 'ownerId' => 2, 'owner' => 'editor', 'created' => 1, 'modified' => 2,
    ];

    public function testTheCommandLineWithArgumentsIsOnlyForWhoDefinesJobs(): void
    {
        self::assertSame('app:import --token=fixed -- file.csv', RunView::of(self::RUN, true)['command']);

        $view = RunView::of(self::RUN, false);
        self::assertSame('app:import', $view['command']);
        self::assertStringNotContainsString('fixed', json_encode($view, \JSON_THROW_ON_ERROR));
    }

    public function testOnlyTheListedFieldsAreReturned(): void
    {
        $view = RunView::of([...self::RUN, 'arguments' => ['--token=fixed'], 'internal' => 'x'], true);

        self::assertEqualsCanonicalizing(array_keys(self::RUN), array_keys($view));
    }
}
