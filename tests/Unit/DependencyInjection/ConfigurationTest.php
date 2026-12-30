<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Unit\DependencyInjection;

use Perfbase\Symfony\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class ConfigurationTest extends TestCase
{
    public function test_configuration_exposes_perfbase_tree_builder(): void
    {
        $configuration = new Configuration();

        self::assertSame('perfbase', $configuration->getConfigTreeBuilder()->buildTree()->getName());
    }

    public function test_configuration_defaults_are_applied(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[]]);

        self::assertFalse($config['enabled']);
        self::assertSame(0.1, $config['sample_rate']);
        self::assertSame(array_merge(range(200, 299), range(500, 599)), $config['profile_http_status_codes']);
        self::assertSame(['*'], $config['include']['http']);
        self::assertSame(['messenger:consume'], $config['exclude']['console']);
    }

    public function test_default_flags_leave_out_the_process_list_and_describe_the_server(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);

        self::assertSame(33028193, $config['flags']);
    }

    public function test_configuration_accepts_custom_values(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'profile_http_status_codes' => [200, 404],
            'include' => [
                'http' => ['GET /health'],
                'console' => ['app:*'],
            ],
        ]]);

        self::assertTrue($config['enabled']);
        self::assertSame('test-key', $config['api_key']);
        self::assertSame([200, 404], $config['profile_http_status_codes']);
        self::assertSame(['GET /health'], $config['include']['http']);
        self::assertSame(['app:*'], $config['include']['console']);
    }

    public function test_enabled_configuration_requires_api_key(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'enabled' => true,
            'api_key' => '',
        ]]);
    }

    public function test_sample_rate_must_be_between_zero_and_one(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'sample_rate' => 1.5,
        ]]);
    }

    public function test_timeout_must_be_positive(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'timeout' => 0,
        ]]);
    }

    public function test_api_url_must_be_valid(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'api_url' => 'not-a-url',
        ]]);
    }

    public function test_proxy_must_be_null_or_valid_url(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'proxy' => '',
        ]]);
    }

    public function test_filter_entries_must_not_be_empty(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'include' => [
                'http' => [''],
            ],
        ]]);
    }

    public function test_profile_http_status_codes_must_be_valid_http_status_codes(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'profile_http_status_codes' => [99],
        ]]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongFixedValues(): array
    {
        return [
            'no URL' => [['api_url' => 'not-a-url'], 'The "perfbase.api_url" option must be a valid URL.'],
            'empty URL' => [['api_url' => ''], 'The "perfbase.api_url" option must be a valid URL.'],
            'no proxy URL' => [['proxy' => 'not-a-url'], 'The "perfbase.proxy" option must be null or a valid URL.'],
            'a word as sample rate' => [['sample_rate' => 'often'], 'The "perfbase.sample_rate" option'],
            'a negative sample rate' => [['sample_rate' => -0.1], 'The "perfbase.sample_rate" option'],
            'a word as timeout' => [['timeout' => 'long'], 'The "perfbase.timeout" option'],
            'negative flags' => [['flags' => -1], 'The "perfbase.flags" option'],
            'a list as key' => [['api_key' => ['key']], 'The "perfbase.api_key" option'],
            'a list as mode' => [['sending' => ['mode' => ['file']]], 'The "perfbase.sending.mode" option'],
            'SQL as table' => [
                ['sending' => ['database' => ['table' => 'traces; drop table users']]],
                'The "perfbase.sending.database.table" option must be a table name.',
            ],
        ];
    }

    /**
     * @dataProvider wrongFixedValues
     * @param array<string, mixed> $values
     */
    public function test_wrong_fixed_values_are_refused_by_name(array $values, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new Processor())->processConfiguration(new Configuration(), [$values]);
    }
}
