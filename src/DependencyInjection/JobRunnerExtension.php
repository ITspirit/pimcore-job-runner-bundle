<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\DependencyInjection;

use Itspirit\JobRunnerBundle\Attribute\AsJob;
use Itspirit\JobRunnerBundle\Attribute\ParameterOptions;
use Itspirit\JobRunnerBundle\Command\DemoCommand;
use Itspirit\JobRunnerBundle\Command\DemoParametersCommand;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Execution\RunActionMessage;
use Itspirit\JobRunnerBundle\Execution\RunCommandMessage;
use Itspirit\JobRunnerBundle\Execution\RunJobStepMessage;
use Itspirit\JobRunnerBundle\Job\DemoJob;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class JobRunnerExtension extends Extension implements PrependExtensionInterface
{
    public const string TRANSPORT = 'job_runner';

    /** Own monolog channel, e.g. for a log file of the runs (ADR-0012). */
    public const string LOG_CHANNEL = 'job_runner';

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('job_runner.allowed_commands', $config['allowed_commands']);
        $container->setParameter('job_runner.keep_days', $config['keep_days']);
        $container->setParameter('job_runner.max_log_bytes', $config['max_log_size'] * 1024 * 1024);
        $container->setParameter('job_runner.email_domains', array_values(array_map(static fn (string $domain) => strtolower(ltrim(trim($domain), '@')), $config['email_domains'])));
        $container->setParameter('job_runner.max_upload_bytes', $config['max_upload_size'] * 1024 * 1024);
        $container->setParameter('job_runner.uploads_total_bytes', $config['uploads_total_size'] * 1024 * 1024);
        $container->setParameter('job_runner.sidebar_icons', $config['sidebar_icons']);
        $container->setParameter('job_runner.definitions', $config['definitions']);
        $container->setParameter('job_runner.actions', [
            ...array_combine(array_map(static fn ($name) => 'shell:'.$name, array_keys($config['shell_commands'])), array_map(static fn (array $action) => ['type' => 'shell', ...$action], $config['shell_commands'])),
            ...array_combine(array_map(static fn ($name) => 'webhook:'.$name, array_keys($config['webhooks'])), array_map(static fn (array $action) => ['type' => 'webhook', ...$action], $config['webhooks'])),
            ...array_combine(array_map(static fn ($name) => 'message:'.$name, array_keys($config['messages'])), array_map(static fn (array $action) => ['type' => 'message', ...$action], $config['messages'])),
        ]);
        $container->registerForAutoconfiguration(ParameterOptions::class)->addTag('job_runner.parameter_options');
        $container->registerAttributeForAutoconfiguration(AsJob::class, static function (ChildDefinition $definition, AsJob $job): void {
            $definition->addTag('job_runner.job', ['name' => $job->name]);
        });
        (new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config')))->load('services.yaml');
        // The demos read objects and write their paths to the log: only where they are asked for (ADR-0022).
        if (!$config['enable_demo_jobs']) {
            foreach ([DemoCommand::class, DemoParametersCommand::class, DemoJob::class] as $demo) {
                $container->removeDefinition($demo);
            }
        }
    }

    /**
     * Own messenger transport (a worker must consume "job_runner" - long jobs
     * do not block Pimcore's queues; no retries, a job is not repeated
     * automatically) and the execution context of the runs: stop on the
     * first error, messages in the domain "studio".
     */
    public function prepend(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('framework', ['messenger' => [
            'transports' => [self::TRANSPORT => [
                'dsn' => '%pimcore.messenger.transport_dsn_prefix%'.self::TRANSPORT,
                'retry_strategy' => ['max_retries' => 0],
            ]],
            'routing' => [RunCommandMessage::class => self::TRANSPORT, RunJobStepMessage::class => self::TRANSPORT, RunActionMessage::class => self::TRANSPORT],
        ]]);
        // Database changes of updates: bin/console doctrine:migrations:migrate --prefix=Itspirit\\JobRunnerBundle
        if ($container->hasExtension('doctrine_migrations')) {
            $container->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => ['Itspirit\\JobRunnerBundle\\Migrations' => '@JobRunnerBundle/src/Migrations']]);
        }
        if ($container->hasExtension('monolog')) {
            $container->prependExtensionConfig('monolog', ['channels' => [self::LOG_CHANNEL]]);
        }
        $container->prependExtensionConfig('pimcore_generic_execution_engine', ['execution_context' => [
            JobStarter::EXECUTION_CONTEXT => ['translations_domain' => 'studio', 'error_handling' => 'stop_on_first_error'],
        ]]);
    }
}
