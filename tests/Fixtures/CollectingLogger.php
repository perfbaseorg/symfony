<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

use Psr\Log\AbstractLogger;

class CollectingLogger extends AbstractLogger
{
    /** @var array<int, string> */
    public array $lines = [];

    /**
     * Without types: psr/log 1, 2 and 3 declare the method differently.
     *
     * @param mixed $level
     * @param mixed $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->lines[] = (string) $message . ($context === [] ? '' : ' ' . json_encode($context));
    }
}
