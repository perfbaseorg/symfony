<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

use Perfbase\SDK\Config;
use Perfbase\Symfony\Buffer\Sending;

/** The SDK only takes https; the test ingest speaks plain http. */
class HttpSending extends Sending
{
    /** Set by the worker process. */
    public static string $apiUrl = '';

    public function sdkConfig(): Config
    {
        $config = parent::sdkConfig();
        $property = new \ReflectionProperty(Config::class, 'api_url');
        $property->setAccessible(true);
        $property->setValue($config, self::$apiUrl);

        return $config;
    }
}
