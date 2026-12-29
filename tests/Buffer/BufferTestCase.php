<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Buffer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\Symfony\Buffer\DatabaseBuffer;
use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Buffer\TraceBuffer;
use Perfbase\Symfony\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Perfbase\Symfony\Tests\Fixtures\BufferingExtension;
use Perfbase\Symfony\Tests\Fixtures\CollectingLogger;
use Perfbase\Symfony\Tests\Fixtures\ScriptedHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class BufferTestCase extends TestCase
{
    protected string $directory;
    protected string $mode = 'database';

    /** @var array<string, mixed> */
    protected array $settings = [];

    protected CollectingLogger $logger;
    protected ArrayAdapter $cache;
    protected ?Connection $connection = null;
    protected ?MockHttpClient $ingest = null;
    protected BufferingExtension $extension;
    protected ScriptedHttpClient $sdkHttp;
    protected PerfbaseClientProvider $provider;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        $this->logger = new CollectingLogger();
        $this->cache = new ArrayAdapter();
        $this->connection = null;
        $this->ingest = null;
        $this->settings = [];
        $this->useFakeExtension();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->connection->close();
        }
        self::remove($this->directory);
    }

    protected function useFakeExtension(): void
    {
        $this->extension = new BufferingExtension();
        $this->sdkHttp = new ScriptedHttpClient();
        $extension = $this->extension;
        $http = $this->sdkHttp;
        $this->provider = new PerfbaseClientProvider(
            ['api_key' => 'test-key', 'api_url' => 'https://ingest.test'],
            new PerfbaseErrorHandler(false, false),
            static function (Config $config) use ($extension, $http): Perfbase {
                return new Perfbase($config, $extension, new ApiClient($config, $http));
            }
        );
    }

    /**
     * @param array<string, mixed> $config Overrides of the bundle's config
     */
    protected function sending(array $config = [], bool $debug = false): Sending
    {
        $config = array_replace_recursive([
            'api_key' => 'test-key',
            'api_url' => 'https://ingest.test',
            'timeout' => 5,
            'sending' => [
                'mode' => $this->mode,
                'file' => ['path' => $this->directory . '/buffer'],
            ],
        ], ['sending' => $this->settings], $config);

        return new Sending(
            $config,
            $debug,
            true,
            function () {
                return $this->logger;
            },
            function () {
                return $this->cache;
            },
            function () {
                return $this->connection();
            },
            function () {
                return $this->ingest;
            },
            $this->extension
        );
    }

    protected function connection(): Connection
    {
        if ($this->connection === null) {
            $this->useDatabase('sqlite');
        }
        self::assertNotNull($this->connection);

        return $this->connection;
    }

    /**
     * A fresh table on SQLite, or on MySQL or PostgreSQL when
     * PERFBASE_TEST_MYSQL_HOST / PERFBASE_TEST_PGSQL_HOST is set (database,
     * user and password `perfbase`).
     *
     * @return array<string, mixed> The connection's parameters
     */
    protected function useDatabase(string $backend): array
    {
        $parameters = $this->databaseParameters($backend);
        if ($parameters === null) {
            self::markTestSkipped("No $backend server given.");
        }

        if ($this->connection !== null) {
            $this->connection->close();
        }
        $this->connection = DriverManager::getConnection($parameters);
        $this->connection->executeStatement('DROP TABLE IF EXISTS perfbase_traces');
        (new DatabaseBuffer($this->sending(['sending' => ['mode' => 'database']]), $this->connection(), 'perfbase_traces'))
            ->createTable();

        return $parameters;
    }

    /** @return array<string, mixed>|null */
    protected function databaseParameters(string $backend): ?array
    {
        if ($backend === 'sqlite') {
            return ['driver' => 'pdo_sqlite', 'path' => $this->directory . '/buffer.sqlite'];
        }

        $host = getenv('PERFBASE_TEST_' . strtoupper($backend) . '_HOST');

        return $host ? [
            'driver' => 'pdo_' . $backend,
            'host' => $host,
            'port' => (int) (getenv('PERFBASE_TEST_' . strtoupper($backend) . '_PORT') ?: ($backend === 'mysql' ? 3306 : 5432)),
            'dbname' => 'perfbase',
            'user' => 'perfbase',
            'password' => 'perfbase',
            'charset' => $backend === 'mysql' ? 'utf8mb4' : 'utf8',
        ] : null;
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = $this->sending()->buffer();
        self::assertNotNull($buffer);

        return $buffer;
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    protected function seedTraces(int $count): void
    {
        $buffer = $this->buffer();
        for ($i = 0; $i < $count; $i++) {
            $buffer->store("trace-$i", '1.0.0', 1);
        }
        self::assertSame($count, $buffer->count());
    }

    /**
     * One profiled console command that calls one function.
     */
    protected function runCommand(
        string $name,
        string $function,
        ?\Throwable $exception = null,
        bool $debug = false
    ): void {
        $lifecycle = new ConsoleCommandLifecycle(
            $name,
            $this->provider,
            new PerfbaseErrorHandler($debug, false),
            ['enabled' => true, 'sample_rate' => 1.0],
            'test',
            '1.0.0'
        );
        $lifecycle->setSending($this->sending([], $debug));
        $lifecycle->startProfiling();
        $this->extension->record($function);
        if ($exception !== null) {
            $lifecycle->setException($exception);
        }
        $lifecycle->stopProfiling();
    }

    /**
     * The request body, read back.
     *
     * @return array<int, array{header: array<string, mixed>, payload: string}>
     */
    public static function parseBatch(string $body): array
    {
        self::assertSame('PBB1', substr($body, 0, 4));
        $offset = 4;
        $next = static function () use ($body, &$offset): string {
            $length = (int) (unpack('N', substr($body, $offset, 4)) ?: [1 => -1])[1];
            $part = substr($body, $offset + 4, $length);
            self::assertSame($length, strlen($part));
            $offset += 4 + $length;

            return $part;
        };

        $traces = [];
        while ($offset < strlen($body)) {
            $traces[] = ['header' => json_decode($next(), true), 'payload' => $next()];
        }

        return $traces;
    }

    /**
     * The body of a request made to the mock client.
     *
     * @param array<string, mixed> $options
     */
    protected static function body(array $options): string
    {
        $body = $options['body'];
        if (is_resource($body)) {
            return (string) stream_get_contents($body);
        }
        if ($body instanceof \Closure) {
            $data = '';
            while (($chunk = $body(65536)) !== '') {
                $data .= $chunk;
            }

            return $data;
        }

        return (string) $body;
    }

    protected static function answer(string $content, int $status = 200): MockResponse
    {
        return new MockResponse($content, ['http_code' => $status]);
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    /** @return array<int, string> */
    protected function files(): array
    {
        return glob($this->directory . '/buffer/*.trace*') ?: [];
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
