<?php

declare(strict_types=1);

namespace Perfbase\Symfony\DependencyInjection\Compiler;

use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Doctrine\SchemaListener;
use Perfbase\Symfony\Schedule\PerfbaseSchedule;
use Perfbase\Symfony\Schedule\SendBufferedTraces;
use Perfbase\Symfony\Schedule\SendBufferedTracesHandler;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Connects buffered sending to the Doctrine and Scheduler of the application,
 * both optional. It runs before the passes that read their tags.
 */
class BufferingPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(Sending::class)) {
            return;
        }

        /** @var array{sending: array{mode: mixed, database: array{connection: mixed}}} $config */
        $config = $container->getParameter('perfbase.config');
        $settings = $config['sending'];

        $sending = $container->getDefinition(Sending::class);

        $connection = self::connection($container, (string) $settings['database']['connection']);
        if ($connection !== null) {
            $sending->setArgument('$connection', self::lazy($connection));

            if (class_exists(\Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs::class)) {
                $container->setDefinition(SchemaListener::class, (new Definition(SchemaListener::class, [
                    new Reference(Sending::class),
                    self::lazy($connection),
                ]))->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema']));
            }
        } elseif ($settings['mode'] === Sending::DATABASE) {
            // A mode from an environment variable is not known here; it is checked when used.
            // The connection cannot come from one: its service is chosen now.
            $name = $container->resolveEnvPlaceholders((string) $settings['database']['connection']);
            throw new LogicException(
                'perfbase.sending.mode is "database" but there is no Doctrine DBAL connection'
                . ($name !== '' ? ' named "' . $name . '"' : '')
                . '. Run "composer require doctrine/doctrine-bundle" and configure doctrine.dbal,'
                . ' or use the mode "file" or "sync".'
            );
        }

        // Without Messenger the Scheduler refuses to build, so both have to be there.
        if (
            $settings['mode'] !== Sending::SYNC
            && interface_exists(\Symfony\Component\Scheduler\ScheduleProviderInterface::class)
            && $container->has('messenger.default_bus')
            && $container->has('scheduler.messenger_transport_factory')
        ) {
            $container->setDefinition(PerfbaseSchedule::class, (new Definition(PerfbaseSchedule::class, [
                new Reference(Sending::class),
            ]))->addTag('scheduler.schedule_provider', ['name' => 'perfbase']));
            $container->setDefinition(SendBufferedTracesHandler::class, (new Definition(SendBufferedTracesHandler::class, [
                new Reference(Sending::class),
            ]))->addTag('messenger.message_handler', ['handles' => SendBufferedTraces::class]));
        }
    }

    private static function lazy(string $id): ServiceClosureArgument
    {
        return new ServiceClosureArgument(new Reference($id));
    }

    /**
     * The service of a connection given by its Doctrine name or as a service id.
     */
    private static function connection(ContainerBuilder $container, string $name): ?string
    {
        if (!class_exists(\Doctrine\DBAL\Connection::class)) {
            return null;
        }

        $candidates = $name === ''
            ? ['doctrine.dbal.default_connection', 'database_connection']
            : [sprintf('doctrine.dbal.%s_connection', $name), $name];

        foreach ($candidates as $id) {
            if ($container->has($id)) {
                return $id;
            }
        }

        return null;
    }
}
