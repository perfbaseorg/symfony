<?php

declare(strict_types=1);

use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Command\ClearCommand;
use Perfbase\Symfony\Command\SetupCommand;
use Perfbase\Symfony\Command\ShowCommand;
use Perfbase\Symfony\Command\SyncCommand;
use Perfbase\Symfony\EventSubscriber\ConsoleProfilerSubscriber;
use Perfbase\Symfony\EventSubscriber\HttpProfilerSubscriber;
use Perfbase\Symfony\EventSubscriber\SubscriberFactory;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    $services->set(PerfbaseErrorHandler::class)
        ->arg('$debug', param('perfbase.debug'))
        ->arg('$logErrors', param('perfbase.log_errors'));

    $services->set(PerfbaseClientProvider::class)
        ->arg('$config', param('perfbase.config'));

    // BufferingPass adds what the application has of logger, cache, HTTP client and Doctrine.
    $services->set(Sending::class)
        ->autowire(false)
        ->arg('$config', param('perfbase.config'))
        ->arg('$debug', param('perfbase.debug'))
        ->arg('$logErrors', param('perfbase.log_errors'))
        // Older releases want every argument before the one that is set.
        ->arg('$logger', null)
        ->arg('$cache', null)
        ->arg('$connection', null)
        ->arg('$httpClient', null);

    foreach (['perfbase:sync' => SyncCommand::class, 'perfbase:clear' => ClearCommand::class, 'perfbase:setup' => SetupCommand::class, 'perfbase:show' => ShowCommand::class] as $name => $command) {
        $services->set($command)
            ->autoconfigure(false)
            ->tag('console.command', ['command' => $name]);
    }

    // SubscriberFactory makes these two from the ones below. The extension sets
    // $debug and $logErrors.
    $services->set(HttpProfilerSubscriber::class)
        ->autowire(false)
        ->factory([SubscriberFactory::class, 'http'])
        ->arg('$subscriber', service_closure('perfbase.http_subscriber'));

    $services->set(ConsoleProfilerSubscriber::class)
        ->autowire(false)
        ->factory([SubscriberFactory::class, 'console'])
        ->arg('$subscriber', service_closure('perfbase.console_subscriber'));

    $services->set('perfbase.http_subscriber', HttpProfilerSubscriber::class)
        ->autoconfigure(false)
        ->arg('$config', param('perfbase.config'))
        ->arg('$environment', param('kernel.environment'))
        ->arg('$appVersion', param('perfbase.app_version'))
        ->arg('$router', service('router')->nullOnInvalid())
        ->arg('$tokenStorage', service('security.token_storage')->nullOnInvalid())
        ->arg('$sending', service(Sending::class));

    $services->set('perfbase.console_subscriber', ConsoleProfilerSubscriber::class)
        ->autoconfigure(false)
        ->arg('$config', param('perfbase.config'))
        ->arg('$environment', param('kernel.environment'))
        ->arg('$appVersion', param('perfbase.app_version'))
        ->arg('$sending', service(Sending::class));
};
