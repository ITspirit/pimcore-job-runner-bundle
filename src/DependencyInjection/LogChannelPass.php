<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\DependencyInjection;

use Itspirit\JobRunnerBundle\Controller\JobRunnerController;
use Itspirit\JobRunnerBundle\Run\RunNotifier;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The monolog channels (services monolog.logger.<channel>) a "monolog"
 * logger of a definition can write to (ADR-0012): as locator for the
 * notifier, as names for the editor.
 */
final class LogChannelPass implements CompilerPassInterface
{
    private const string PREFIX = 'monolog.logger.';

    public function process(ContainerBuilder $container): void
    {
        $channels = [];
        foreach (array_merge($container->getServiceIds(), array_keys($container->getAliases())) as $id) {
            if (str_starts_with($id, self::PREFIX)) {
                $channels[substr($id, \strlen(self::PREFIX))] = new Reference($id);
            }
        }
        ksort($channels);
        if ($container->hasDefinition(RunNotifier::class)) {
            $container->getDefinition(RunNotifier::class)->setArgument('$channels', ServiceLocatorTagPass::register($container, $channels));
        }
        if ($container->hasDefinition(JobRunnerController::class)) {
            $container->getDefinition(JobRunnerController::class)->setArgument('$logChannels', array_keys($channels));
        }
    }
}
