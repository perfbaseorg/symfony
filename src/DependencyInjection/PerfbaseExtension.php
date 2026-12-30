<?php

declare(strict_types=1);

namespace Perfbase\Symfony\DependencyInjection;

use Perfbase\Symfony\EventSubscriber\ConsoleProfilerSubscriber;
use Perfbase\Symfony\EventSubscriber\HttpProfilerSubscriber;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

class PerfbaseExtension extends Extension
{
    /**
     * @param array<int, array<string, mixed>> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        // For a path from an environment variable that is empty.
        $config['sending']['file']['default_path'] = '%kernel.project_dir%/var/perfbase';

        $container->setParameter('perfbase.config', $config);
        $container->setParameter('perfbase.debug', $config['debug']);
        $container->setParameter('perfbase.log_errors', $config['log_errors']);
        $container->setParameter('perfbase.app_version', $config['app_version']);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.php');

        // How to report a variable that cannot be read must not itself depend
        // on one, so only fixed values count here. With profiling switched off
        // there is nothing to report.
        $on = $config['enabled'] !== false;
        foreach ([HttpProfilerSubscriber::class, ConsoleProfilerSubscriber::class] as $subscriber) {
            $container->getDefinition($subscriber)
                ->setArgument('$debug', $on && $config['debug'] === true)
                ->setArgument('$logErrors', $on && $config['log_errors'] !== false);
        }
    }
}
