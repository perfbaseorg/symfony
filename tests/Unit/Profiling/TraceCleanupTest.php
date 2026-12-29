<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Unit\Profiling;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use Perfbase\Symfony\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Symfony\Lifecycle\HttpRequestLifecycle;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Perfbase\Symfony\Tests\Fixtures\BufferingExtension;
use Perfbase\Symfony\Tests\Fixtures\ScriptedHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class TraceCleanupTest extends TestCase
{
    private const CONFIG = ['enabled' => true, 'sample_rate' => 1.0];

    private BufferingExtension $extension;
    private ScriptedHttpClient $http;
    private PerfbaseClientProvider $provider;

    protected function setUp(): void
    {
        $this->useScript([]);
    }

    public function test_next_trace_is_clean_after_a_refused_upload(): void
    {
        $this->useScript([SubmitResult::permanentFailure(429, 'quota exceeded')]);

        $this->runCommand('app:first', 'firstJob');
        $this->runCommand('app:second', 'secondJob');

        $this->assertOnlySecondJob();
    }

    public function test_next_trace_is_clean_after_an_upload_that_throws(): void
    {
        $this->useScript([new \RuntimeException('network down')]);

        $this->runCommand('app:first', 'firstJob');
        $this->runCommand('app:second', 'secondJob');

        $this->assertOnlySecondJob();
    }

    public function test_extension_is_empty_when_a_rejected_upload_is_rethrown_in_debug_mode(): void
    {
        $this->useScript([SubmitResult::permanentFailure(429, 'quota exceeded')]);

        try {
            $this->runCommand('app:first', 'firstJob', true);
            self::fail('Expected the failure to be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertExtensionIsEmpty();
        }
    }

    public function test_extension_is_empty_when_starting_the_span_throws(): void
    {
        $this->extension->failingStart = true;

        $this->command('app:first')->startProfiling();

        $this->assertExtensionIsEmpty();
    }

    public function test_extension_is_empty_when_setting_an_attribute_throws(): void
    {
        $this->extension->failingAttribute = 'action';

        $this->runCommand('app:first', 'firstJob');

        $this->assertExtensionIsEmpty();
        self::assertSame([], $this->http->traces);
    }

    public function test_extension_is_empty_when_the_span_does_not_stop(): void
    {
        $lifecycle = $this->command('app:first');
        $lifecycle->startProfiling();
        $this->extension->record('firstJob');
        $client = $this->provider->getClient();
        self::assertNotNull($client);
        $client->stopTraceSpan('cli');

        $lifecycle->stopProfiling();

        $this->assertExtensionIsEmpty();
    }

    public function test_command_run_inside_a_request_does_not_wipe_the_request_trace(): void
    {
        $request = new HttpRequestLifecycle(
            Request::create('/reports'),
            null,
            null,
            null,
            $this->provider,
            new PerfbaseErrorHandler(false, false),
            self::CONFIG,
            'test',
            '1.0.0'
        );

        $request->startProfiling();
        $this->extension->record('beforeCommand');
        $this->runCommand('app:inner', 'innerJob');
        $this->extension->record('afterCommand');
        $request->stopProfiling();

        self::assertCount(1, $this->http->traces);
        self::assertSame(['beforeCommand', 'innerJob', 'afterCommand'], $this->http->traces[0]['calls']);
        self::assertSame('http', $this->http->traces[0]['attributes']['source']);
        $this->assertExtensionIsEmpty();
    }

    public function test_exception_attribute_holds_the_class_name_only(): void
    {
        $lifecycle = $this->command('app:first');
        $lifecycle->startProfiling();
        $lifecycle->setException(new \InvalidArgumentException(
            'No user markerA1@example.test for token tok_markerB2abc'
        ));
        $lifecycle->stopProfiling();

        $attributes = $this->http->traces[0]['attributes'];

        foreach ($attributes as $value) {
            self::assertStringNotContainsString('markerA1@example.test', $value);
            self::assertStringNotContainsString('tok_markerB2', $value);
        }

        self::assertSame(\InvalidArgumentException::class, $attributes['exception']);
    }

    public function test_name_of_an_anonymous_exception_holds_no_path(): void
    {
        $lifecycle = $this->command('app:first');
        $lifecycle->startProfiling();
        $lifecycle->setException(new class ('x') extends \RuntimeException {
        });
        $lifecycle->stopProfiling();

        self::assertStringEndsWith('@anonymous', $this->http->traces[0]['attributes']['exception']);
    }

    /**
     * @param array<int, SubmitResult|\Throwable> $script
     */
    private function useScript(array $script): void
    {
        $this->extension = new BufferingExtension();
        $this->http = new ScriptedHttpClient($script);

        $extension = $this->extension;
        $http = $this->http;

        $this->provider = new PerfbaseClientProvider(
            ['api_key' => 'test-key', 'api_url' => 'https://receiver.perfbase.local'],
            new PerfbaseErrorHandler(false, false),
            static function (Config $config) use ($extension, $http): Perfbase {
                return new Perfbase($config, $extension, new ApiClient($config, $http));
            }
        );
    }

    private function command(string $name, bool $debug = false): ConsoleCommandLifecycle
    {
        return new ConsoleCommandLifecycle(
            $name,
            $this->provider,
            new PerfbaseErrorHandler($debug, false),
            self::CONFIG,
            'test',
            '1.0.0'
        );
    }

    private function runCommand(string $name, string $function, bool $debug = false): void
    {
        $lifecycle = $this->command($name, $debug);
        $lifecycle->startProfiling();
        $this->extension->record($function);
        $lifecycle->stopProfiling();
    }

    private function assertOnlySecondJob(): void
    {
        self::assertCount(2, $this->http->traces);
        self::assertSame(['secondJob'], $this->http->traces[1]['calls']);
        self::assertSame('app:second', $this->http->traces[1]['attributes']['action']);
        self::assertStringNotContainsString('app:first', (string) json_encode($this->http->traces[1]));
    }

    private function assertExtensionIsEmpty(): void
    {
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
    }
}
