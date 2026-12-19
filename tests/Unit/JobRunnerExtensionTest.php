<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Command\DemoCommand;
use Itspirit\JobRunnerBundle\Command\DemoParametersCommand;
use Itspirit\JobRunnerBundle\Command\StartCommand;
use Itspirit\JobRunnerBundle\DependencyInjection\JobRunnerExtension;
use Itspirit\JobRunnerBundle\Job\DemoJob;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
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

    public function testAMisspeltAccessListOfAConfiguredJobIsAConfigurationError(): void
    {
        $load = static function (array $definition): ContainerBuilder {
            $container = new ContainerBuilder();
            (new JobRunnerExtension())->load([['definitions' => ['nightly' => ['name' => 'Nightly', 'command' => 'app:import'] + $definition]]], $container);

            return $container;
        };
        $valid = ['access' => ['view' => ['editors'], 'execute' => ['finance_admins', 12]], 'schedule' => ['cron' => '0 3 * * *'], 'maxParallel' => 2];
        self::assertSame($valid['access'], $load($valid)->getParameter('job_runner.definitions')['nightly']['access']);
        $load(['access' => ['execute' => []]]);
        $load([]);

        $invalid = [
            'access: editors' => [['access' => 'editors'], '"access" must be a map'],
            'execut' => [['access' => ['execut' => ['editors']]], 'unknown key "execut"'],
            'execute: editors' => [['access' => ['execute' => 'editors']], '"execute" must be a list'],
            'acess' => [['acess' => ['execute' => ['editors']]], 'Unknown key "acess"'],
        ];
        foreach ($invalid as $what => [$definition, $message]) {
            try {
                $load($definition);
                self::fail('Accepted: '.$what);
            } catch (InvalidConfigurationException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $what);
                self::assertStringContainsString('job_runner.definitions.nightly', $e->getMessage(), $what);
            }
        }
    }
}
