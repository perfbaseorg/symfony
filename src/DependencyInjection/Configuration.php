<?php

declare(strict_types=1);

namespace Perfbase\Symfony\DependencyInjection;

use Perfbase\SDK\FeatureFlags;
use Perfbase\Symfony\Buffer\Sending;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    /** An environment variable, as the container builder and as debug:config write it. */
    private const ENVIRONMENT_VARIABLE = '/env_[a-f0-9]{16}_\w+_[a-f0-9]{32}|%env\(/i';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('perfbase');

        $rootNode = $treeBuilder->getRootNode();
        $rootNode
            ->validate()
                ->always(static function (array $config): array {
                    self::refuseWrongValues($config);

                    return $config;
                })
            ->end();

        $children = $rootNode->children();

        $children
            ->booleanNode('enabled')->defaultFalse()->end()
            ->booleanNode('debug')->defaultFalse()->end()
            ->booleanNode('log_errors')->defaultTrue()->end()
            // Nodes with a type or a check of their own refuse environment
            // variables, or check an empty value in their place. So these take
            // anything, and refuseWrongValues() looks at them.
            ->variableNode('api_key')->defaultValue('')->end()
            ->variableNode('api_url')->defaultValue('https://ingress.perfbase.cloud')->end()
            ->variableNode('sample_rate')->defaultValue(0.1)->end()
            ->arrayNode('profile_http_status_codes')
                ->integerPrototype()
                    ->min(100)
                    ->max(599)
                ->end()
                ->defaultValue(array_merge(range(200, 299), range(500, 599)))
            ->end()
            ->variableNode('timeout')->defaultValue(10)->end()
            ->variableNode('proxy')->defaultNull()->end()
            ->variableNode('flags')->defaultValue(FeatureFlags::DefaultFlags)->end()
            ->variableNode('app_version')->defaultValue('')->end();

        $children
            ->arrayNode('include')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('http')
                        ->scalarPrototype()->cannotBeEmpty()->end()
                        ->defaultValue(['*'])
                    ->end()
                    ->arrayNode('console')
                        ->scalarPrototype()->cannotBeEmpty()->end()
                        ->defaultValue(['*'])
                    ->end()
                ->end()
            ->end();

        $children
            ->arrayNode('exclude')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('http')
                        ->scalarPrototype()->cannotBeEmpty()->end()
                        ->defaultValue([])
                    ->end()
                    // Long-running workers never finish, so a command-level
                    // trace would grow until the process exits.
                    ->arrayNode('console')
                        ->scalarPrototype()->cannotBeEmpty()->end()
                        ->defaultValue(['messenger:consume'])
                    ->end()
                ->end()
            ->end();

        // Values are read when used, so that they can come from the environment.
        $children
            ->arrayNode('sending')
                ->addDefaultsIfNotSet()
                ->children()
                    ->variableNode('mode')->defaultValue('sync')->end()
                    ->variableNode('every_minutes')->defaultValue(1)->end()
                    ->variableNode('max_megabytes')->defaultValue(100)->end()
                    ->variableNode('max_age_hours')->defaultValue(24)->end()
                    ->arrayNode('database')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('connection')->defaultNull()->end()
                            ->variableNode('table')->defaultValue('perfbase_traces')->end()
                        ->end()
                    ->end()
                    ->arrayNode('file')
                        ->addDefaultsIfNotSet()
                        ->children()
                            // Not under var/cache: cache:clear must not delete traces.
                            ->variableNode('path')->defaultValue('%kernel.project_dir%/var/perfbase')->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    /**
     * Refuses wrong fixed values while the container is built. What an
     * environment variable holds is only known when it is used, and checked then.
     *
     * @param array<string, mixed> $config
     */
    private static function refuseWrongValues(array $config): void
    {
        $sending = $config['sending'];
        $timeout = $config['timeout'];
        $flags = $config['flags'];
        $rate = $config['sample_rate'];

        foreach ([
            ['api_key', $config['api_key'], self::isSimple($config['api_key']), 'a string'],
            ['api_url', $config['api_url'], self::isUrl($config['api_url']), 'a valid URL'],
            ['sample_rate', $rate, (is_int($rate) || is_float($rate)) && $rate >= 0 && $rate <= 1, 'a number between 0.0 and 1.0'],
            ['timeout', $timeout, is_int($timeout) && $timeout >= 1, 'a whole number of at least 1'],
            ['proxy', $config['proxy'], $config['proxy'] === null || self::isUrl($config['proxy']), 'null or a valid URL'],
            ['flags', $flags, is_int($flags) && $flags >= 0, 'a whole number of at least 0'],
            ['app_version', $config['app_version'], self::isSimple($config['app_version']), 'a string'],
            ['sending.mode', $sending['mode'], self::isSimple($sending['mode']), 'sync, database or file'],
            ['sending.every_minutes', $sending['every_minutes'], self::isSimple($sending['every_minutes']), 'a number'],
            ['sending.max_megabytes', $sending['max_megabytes'], self::isSimple($sending['max_megabytes']), 'a number'],
            ['sending.max_age_hours', $sending['max_age_hours'], self::isSimple($sending['max_age_hours']), 'a number'],
            ['sending.database.table', $sending['database']['table'], Sending::isTableName($sending['database']['table']), 'a table name'],
            ['sending.file.path', $sending['file']['path'], self::isSimple($sending['file']['path']), 'a folder'],
        ] as [$option, $value, $valid, $expected]) {
            $isVariable = is_string($value) && preg_match(self::ENVIRONMENT_VARIABLE, $value) === 1;

            if (!$valid && !$isVariable) {
                throw new \InvalidArgumentException(sprintf('The "perfbase.%s" option must be %s.', $option, $expected));
            }
        }

        if ($config['enabled'] && trim((string) $config['api_key']) === '') {
            throw new \InvalidArgumentException('The "perfbase.api_key" option must be configured when "perfbase.enabled" is true.');
        }
    }

    /**
     * @param mixed $value
     */
    private static function isSimple($value): bool
    {
        return $value === null || is_scalar($value);
    }

    /**
     * @param mixed $value
     */
    private static function isUrl($value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }
}
