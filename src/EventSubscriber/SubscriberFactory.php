<?php

declare(strict_types=1);

namespace Perfbase\Symfony\EventSubscriber;

use Closure;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Throwable;

/**
 * Makes the subscribers, or ones that do nothing when that fails.
 *
 * Symfony reads the environment variables of the configuration while it makes
 * a service, and throws for one that is missing or that `%env(float:...)%`
 * cannot read. The application must not stop because of that.
 *
 * @internal
 */
class SubscriberFactory
{
    public static function http(Closure $subscriber, bool $debug, bool $logErrors): HttpProfilerSubscriber
    {
        try {
            return $subscriber();
        } catch (Throwable $throwable) {
            $errorHandler = new PerfbaseErrorHandler($debug, $logErrors);
            $errorHandler->handle($throwable, 'configuration');

            return new HttpProfilerSubscriber([], '', '', new PerfbaseClientProvider([], $errorHandler), $errorHandler);
        }
    }

    public static function console(Closure $subscriber, bool $debug, bool $logErrors): ConsoleProfilerSubscriber
    {
        try {
            return $subscriber();
        } catch (Throwable $throwable) {
            $errorHandler = new PerfbaseErrorHandler($debug, $logErrors);
            $errorHandler->handle($throwable, 'configuration');

            return new ConsoleProfilerSubscriber([], '', '', new PerfbaseClientProvider([], $errorHandler), $errorHandler);
        }
    }
}
