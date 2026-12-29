<?php

declare(strict_types=1);

namespace Perfbase\Symfony;

use Perfbase\Symfony\DependencyInjection\Compiler\BufferingPass;
use Perfbase\Symfony\DependencyInjection\Compiler\SendingServicesPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class PerfbaseBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        // Before Messenger and Scheduler read their tags.
        $container->addCompilerPass(new BufferingPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);
        // After FrameworkBundle has added its default logger.
        $container->addCompilerPass(new SendingServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -64);
    }
}
