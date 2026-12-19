<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Command\DemoCommand;
use Itspirit\JobRunnerBundle\Command\DemoParametersCommand;
use Itspirit\JobRunnerBundle\Command\StartCommand;
use Itspirit\JobRunnerBundle\DependencyInjection\JobRunnerExtension;
use Itspirit\JobRunnerBundle\Job\DemoJob;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class JobRunnerExtensionTest extends TestCase
{
    public function testTheDemosAreOnlyRegisteredIfEnabled(): void
    {
        $default = new ContainerBuilder();
        (new JobRunnerExtension())->load([], $default);
        $enabled = new ContainerBuilder();
        (new JobRunnerExtension())->load([['enable_demo_jobs' => true]], $enabled);

        foreach ([DemoCommand::class, DemoParametersCommand::class, DemoJob::class] as $demo) {
            self::assertFalse($default->hasDefinition($demo), $demo);
            self::assertTrue($enabled->hasDefinition($demo), $demo);
        }
        self::assertTrue($default->hasDefinition(StartCommand::class));
    }
}
