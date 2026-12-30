<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Unit\Support;

use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Perfbase\Symfony\Tests\Fixtures\RecordingPerfbaseClient;
use PHPUnit\Framework\TestCase;

class PerfbaseClientProviderTest extends TestCase
{
    /**
     * @return mixed
     */
    private function getConfigValue(\Perfbase\SDK\Config $config, string $propertyName)
    {
        $reflection = new \ReflectionClass($config);
        $property = $reflection->getProperty($propertyName);

        // A no-op since PHP 8.1 and deprecated since 8.5; needed for 7.4 and 8.0.
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property->getValue($config);
    }

    public function test_valid_config_returns_cached_client(): void
    {
        $created = 0;
        $expectedClient = new RecordingPerfbaseClient();

        $provider = new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
                'api_url' => 'https://receiver.perfbase.local',
                'flags' => 0,
                'timeout' => 10,
                'proxy' => null,
            ],
            new PerfbaseErrorHandler(false, false),
            static function () use (&$created, $expectedClient) {
                $created++;
                return $expectedClient;
            }
        );

        $first = $provider->getClient();
        $second = $provider->getClient();

        self::assertSame($expectedClient, $first);
        self::assertSame($first, $second);
        self::assertSame(1, $created);
    }

    public function test_proxy_is_forwarded_when_present(): void
    {
        $capturedProxy = null;

        $provider = new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
                'api_url' => 'https://receiver.perfbase.local',
                'flags' => 0,
                'timeout' => 10,
                'proxy' => 'http://proxy.local:8080',
            ],
            new PerfbaseErrorHandler(false, false),
            function (\Perfbase\SDK\Config $config) use (&$capturedProxy) {
                $capturedProxy = $this->getConfigValue($config, 'proxy');
                return new RecordingPerfbaseClient();
            }
        );

        $provider->getClient();

        self::assertSame('http://proxy.local:8080', $capturedProxy);
    }

    public function test_factory_must_return_perfbase_instance(): void
    {
        $provider = new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
                'api_url' => 'https://receiver.perfbase.local',
                'flags' => 0,
                'timeout' => 10,
                'proxy' => '',
            ],
            new PerfbaseErrorHandler(false, false),
            static function () {
                return new \stdClass();
            }
        );

        self::assertNull($provider->getClient());
    }

    public function test_default_sdk_config_values_are_applied(): void
    {
        $capturedConfig = null;

        $provider = new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
            ],
            new PerfbaseErrorHandler(false, false),
            static function (\Perfbase\SDK\Config $config) use (&$capturedConfig) {
                $capturedConfig = $config;
                return new RecordingPerfbaseClient();
            }
        );

        $provider->getClient();

        self::assertInstanceOf(\Perfbase\SDK\Config::class, $capturedConfig);
        self::assertSame('https://ingress.perfbase.cloud', $this->getConfigValue($capturedConfig, 'api_url'));
        self::assertSame(0, $this->getConfigValue($capturedConfig, 'flags'));
        self::assertSame(10, $this->getConfigValue($capturedConfig, 'timeout'));
        self::assertNull($this->getConfigValue($capturedConfig, 'proxy'));
    }

    public function test_text_from_environment_variables_is_read(): void
    {
        $config = PerfbaseClientProvider::sdkConfig([
            'api_key' => 'test-key',
            'api_url' => 'https://receiver.perfbase.local',
            'flags' => '8',
            'timeout' => '3',
            'proxy' => 'http://proxy.local:8080',
        ]);

        self::assertSame('https://receiver.perfbase.local', $config->getApiUrl());
        self::assertSame(8, $config->getFlags());
        self::assertSame(3, $config->getTimeout());
        self::assertSame('http://proxy.local:8080', $config->getProxy());
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function emptyValues(): array
    {
        return ['empty' => [''], 'not set, with default::' => [null]];
    }

    /**
     * @dataProvider emptyValues
     */
    public function test_empty_environment_variables_give_the_defaults(?string $empty): void
    {
        $config = PerfbaseClientProvider::sdkConfig([
            'api_key' => 'test-key',
            'api_url' => $empty,
            'flags' => $empty,
            'timeout' => $empty,
            'proxy' => $empty,
        ]);

        self::assertSame('https://ingress.perfbase.cloud', $config->getApiUrl());
        self::assertSame(\Perfbase\SDK\FeatureFlags::DefaultFlags, $config->getFlags());
        self::assertSame(10, $config->getTimeout());
        self::assertNull($config->getProxy());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function wrongValues(): array
    {
        return [
            'timeout' => [['timeout' => '10s'], 'perfbase timeout must be a whole number, not "10s"'],
            'flags' => [['flags' => 'all'], 'perfbase flags must be a whole number, not "all"'],
            'api_url' => [['api_url' => 'not-a-url'], 'API URL is not valid'],
        ];
    }

    /**
     * @dataProvider wrongValues
     * @param array<string, string> $values
     */
    public function test_wrong_environment_variables_are_explained_and_degrade_to_null(array $values, string $message): void
    {
        $config = $values + ['api_key' => 'test-key'];

        self::assertNull((new PerfbaseClientProvider($config, new PerfbaseErrorHandler(false, false)))->getClient());

        $this->expectExceptionMessage($message);
        PerfbaseClientProvider::sdkConfig($config);
    }

    public function test_default_factory_can_boot_real_sdk_client(): void
    {
        if (!extension_loaded('perfbase')) {
            $this->markTestSkipped('Requires the native Perfbase extension to be loaded.');
        }

        $provider = new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
                'api_url' => 'https://receiver.perfbase.local',
            ],
            new PerfbaseErrorHandler(false, false)
        );

        self::assertInstanceOf(\Perfbase\SDK\Perfbase::class, $provider->getClient());
    }

    public function test_invalid_config_degrades_to_null(): void
    {
        $provider = new PerfbaseClientProvider(
            [
                'api_key' => '',
                'api_url' => 'https://receiver.perfbase.local',
                'flags' => 0,
                'timeout' => 10,
                'proxy' => null,
            ],
            new PerfbaseErrorHandler(false, false)
        );

        self::assertNull($provider->getClient());
    }

    public function test_factory_failure_degrades_to_null(): void
    {
        $provider = new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
                'api_url' => 'https://receiver.perfbase.local',
                'flags' => 0,
                'timeout' => 10,
                'proxy' => null,
            ],
            new PerfbaseErrorHandler(false, false),
            static function (): void {
                throw new \RuntimeException('extension unavailable');
            }
        );

        self::assertNull($provider->getClient());
    }
}
