<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Support;

use Perfbase\SDK\Config;
use Perfbase\SDK\FeatureFlags;
use Perfbase\SDK\Perfbase;

class PerfbaseClientProvider
{
    private const DEFAULT_API_URL = 'https://ingress.perfbase.cloud';

    /** @var array<string, mixed> */
    private array $config;

    private PerfbaseErrorHandler $errorHandler;

    /** @var callable */
    private $clientFactory;

    private ?Perfbase $client = null;
    private bool $initialized = false;

    /**
     * @param array<string, mixed> $config
     * @param callable|null $clientFactory
     */
    public function __construct(array $config, PerfbaseErrorHandler $errorHandler, $clientFactory = null)
    {
        $this->config = $config;
        $this->errorHandler = $errorHandler;
        $this->clientFactory = $clientFactory ?? static function (Config $config): Perfbase {
            return new Perfbase($config);
        };
    }

    public function getClient(): ?Perfbase
    {
        if ($this->initialized) {
            return $this->client;
        }

        $this->initialized = true;

        try {
            $sdkConfig = self::sdkConfig($this->config);

            $factory = $this->clientFactory;
            $client = $factory($sdkConfig);

            if (!$client instanceof Perfbase) {
                throw new \RuntimeException('Perfbase client factory must return a Perfbase instance.');
            }

            $this->client = $client;
        } catch (\Throwable $throwable) {
            $this->client = null;
            $this->errorHandler->handle($throwable, 'sdk_init');
        }

        return $this->client;
    }

    /**
     * The SDK's configuration from the bundle's. A value from an environment
     * variable is a string, and the default counts when it is empty.
     *
     * @param array<string, mixed> $config
     */
    public static function sdkConfig(array $config): Config
    {
        return Config::fromArray([
            'api_key' => (string) ($config['api_key'] ?? ''),
            'api_url' => (string) ($config['api_url'] ?? '') ?: self::DEFAULT_API_URL,
            'flags' => self::wholeNumber($config, 'flags', array_key_exists('flags', $config) ? FeatureFlags::DefaultFlags : 0),
            'timeout' => self::wholeNumber($config, 'timeout', 10),
            'proxy' => self::normalizeProxy($config['proxy'] ?? null),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function wholeNumber(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? '';
        if ($value === '') {
            return $default;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false) {
            throw new \RuntimeException(sprintf(
                'Configured perfbase %s must be a whole number, not %s.',
                $key,
                (string) json_encode($value)
            ));
        }

        return $number;
    }

    /**
     * @param mixed $proxy
     */
    private static function normalizeProxy($proxy): ?string
    {
        if (!is_string($proxy) || $proxy === '') {
            return null;
        }

        return $proxy;
    }
}
