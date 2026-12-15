<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('job_runner');
        $tree->getRootNode()
            ->children()
                ->arrayNode('allowed_commands')
                    ->info('Console commands a job may run, as shell patterns (fnmatch), e.g. "app:*".')
                    ->scalarPrototype()->end()
                    ->defaultValue(['app:*'])
                ->end()
                ->arrayNode('definitions')
                    ->info('Jobs defined here (by id) are read-only in Studio - same keys as an export; users/roles by name, the scheduled input object by path.')
                    ->useAttributeAsKey('id')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->ignoreExtraKeys(false)
                        ->children()
                            ->scalarNode('name')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('command')->isRequired()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('shell_commands')
                    ->info('Programs a job may run (ADR-0009), by name: the command line as list, never extended by a job.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->arrayNode('command')->isRequired()->requiresAtLeastOneElement()->scalarPrototype()->end()->end()
                            ->scalarNode('description')->defaultValue('')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('webhooks')
                    ->info('HTTP requests a job may send (ADR-0009), by name; secrets via %env()%. A status other than 2xx fails the run.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('url')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('method')->defaultValue('POST')->end()
                            ->arrayNode('headers')->useAttributeAsKey('name')->normalizeKeys(false)->scalarPrototype()->end()->end()
                            ->scalarNode('body')->defaultNull()->end()
                            ->booleanNode('log_response')->info('Write the beginning of the answer to the run\'s log (it may contain tokens, visible to everyone who sees the job\'s runs).')->defaultFalse()->end()
                            ->scalarNode('description')->defaultValue('')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('messages')
                    ->info('Messenger messages a job may dispatch (ADR-0009), by name: the class, created from the start form values (its #[JobParameter] attributes, constructor arguments of the same name).')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('class')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('description')->defaultValue('')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('sidebar_icons')
                    ->info('Job Runner icons in Studio\'s sidebars (the menu in the main navigation stays): left = the menu, right = opens the overview.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('left')->defaultTrue()->end()
                        ->booleanNode('right')->defaultTrue()->end()
                    ->end()
                ->end()
                ->integerNode('max_log_size')
                    ->info('A run\'s log stops growing at this many MB (a last line says so), 0 = no limit.')
                    ->min(0)
                    ->defaultValue(100)
                ->end()
                ->arrayNode('email_domains')
                    ->info('Domains e-mail loggers may send to (e.g. "example.com"), empty = any.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->integerNode('keep_days')
                    ->info('Runs of jobs that no longer exist older than this many days are deleted (maintenance), 0 = keep. Runs of existing jobs: their cleanup setting.')
                    ->min(0)
                    ->defaultValue(30)
                ->end()
            ->end();

        return $tree;
    }
}
