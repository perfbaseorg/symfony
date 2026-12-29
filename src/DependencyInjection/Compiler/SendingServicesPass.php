<?php

declare(strict_types=1);

namespace Perfbase\Symfony\DependencyInjection\Compiler;

use Perfbase\Symfony\Buffer\Sending;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives buffered sending the logger, the cache and the HTTP client, where the
 * application has them. It runs late: FrameworkBundle adds its own logger in a
 * pass too.
 */
class SendingServicesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(Sending::class)) {
            return;
        }

        $sending = $container->getDefinition(Sending::class);
        foreach (['$logger' => 'logger', '$cache' => 'cache.app', '$httpClient' => 'http_client'] as $argument => $id) {
            // Only what is there: Symfony 5.4.0 cannot dump a closure of a missing service.
            if ($container->has($id)) {
                $sending->setArgument($argument, new ServiceClosureArgument(new Reference($id)));
            }
        }
    }
}
