<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Buffer;

use Perfbase\Symfony\Buffer\Uploader;
use RuntimeException;

/**
 * perfbase:sync in real processes against a real HTTP server.
 */
class ProcessTest extends BufferTestCase
{
    /** @var array<int, resource> */
    private array $processes = [];

    private string $ingestDirectory = '';

    private int $port = 0;

    /** @var array<string, mixed>|null */
    private ?array $database = null;

    /** @return array<string, array{string}> */
    public static function backends(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql'], 'file' => ['file']];
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }

        parent::tearDown();
    }

    /**
     * @dataProvider backends
     */
    public function testBytesArriveAsStored(string $backend): void
    {
        $this->useBackend($backend);
        $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
        foreach ($payloads as $payload) {
            $this->buffer()->store($payload, '1.2.3', 7);
            usleep(2000);
        }
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertSame('PBB1', $requests[0]['magic']);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame('/v1/submit', $requests[0]['path']);
        self::assertSame('Bearer key-one', $requests[0]['authorization']);
        self::assertSame('application/vnd.perfbase.batch', $requests[0]['type']);
        self::assertGreaterThan(300000, (int) $requests[0]['length']);
        self::assertEqualsCanonicalizing(array_map('sha1', $payloads), array_column($requests[0]['traces'], 'sha1'));
        $header = $requests[0]['traces'][0]['header'];
        self::assertSame(['id', 'w', 'v', 't'], array_keys($header));
        self::assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
        self::assertSame(0, $this->buffer()->count());
    }

    /** The way without symfony/http-client. */
    public function testCurlSendsTheSameAndGivesUpWhenNothingAnswers(): void
    {
        $this->startIngest();
        $uploader = new class () extends Uploader {
            /**
             * @param resource $body
             * @return array{0: int, 1: string}|null
             */
            public function curl(string $url, $body, int $length): ?array
            {
                return $this->withCurl($url, ['Content-Type' => 'application/vnd.perfbase.batch'], $body, $length, 2, 10, null);
            }
        };
        $body = fopen('php://temp', 'w+b');
        self::assertNotFalse($body);
        $header = '{"id":"x"}';
        $payload = random_bytes(3000000);
        fwrite($body, 'PBB1' . pack('N', strlen($header)) . $header . pack('N', strlen($payload)) . $payload);
        $length = (int) ftell($body);
        rewind($body);

        $answer = $uploader->curl("http://127.0.0.1:$this->port/v1/submit", $body, $length);

        self::assertSame([200, '{"results":[{"id":"x","status":202}]}'], $answer);
        self::assertSame('POST', $this->requests()[0]['method']);
        self::assertSame((string) $length, $this->requests()[0]['length']);
        self::assertSame(sha1($payload), $this->requests()[0]['traces'][0]['sha1']);
        rewind($body);
        self::assertNull($uploader->curl('http://127.0.0.1:' . $this->freePort() . '/v1/submit', $body, $length));
    }

    /**
     * @dataProvider backends
     */
    public function testTwoRunsAtOnceNeverSendATraceTwice(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedMany(1500);
        $this->startIngest();
        file_put_contents($this->ingestDirectory . '/delay', '100');
        // One server process, so it takes one request at a time; the runs still overlap.
        $gate = $this->directory . '/go';
        $first = $this->startSync('key-one', $gate);
        $second = $this->startSync('key-two', $gate);
        $this->waitFor(static function () use ($gate): bool {
            return count(glob($gate . '-*') ?: []) === 2;
        });
        touch($gate);

        self::assertSame(0, $this->finish($first), $this->log('key-one'));
        self::assertSame(0, $this->finish($second), $this->log('key-two'));

        $ids = [];
        $senders = [];
        foreach ($this->requests() as $request) {
            $senders[$request['authorization']] = true;
            foreach ($request['traces'] as $trace) {
                $ids[] = $trace['header']['id'];
            }
        }
        self::assertCount(2, $senders, 'Both runs must have sent something.');
        self::assertCount(1500, $ids);
        self::assertCount(1500, array_unique($ids));
        self::assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testARunKilledWhileSendingLosesNothing(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedMany(150);
        $this->startIngest();
        file_put_contents($this->ingestDirectory . '/delay', '20000');

        $victim = $this->startSync('key-one');
        $this->waitFor(function (): bool {
            return $this->requests() !== [];
        });
        proc_terminate($victim, 9);
        $this->finish($victim);

        self::assertSame(150, $this->buffer()->count());

        // A fresh server, as the old one is still waiting.
        proc_terminate($this->processes[0], 9);
        $this->startIngest();
        unlink($this->ingestDirectory . '/delay');

        // The claim of the dead run still holds: only the other 50 are free.
        self::assertSame(0, $this->finish($this->startSync('key-two')));
        self::assertSame(100, $this->buffer()->count());

        if ($backend === 'file') {
            foreach (glob($this->directory . '/buffer/*.claim-*') ?: [] as $file) {
                rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        } else {
            $this->connection()->executeStatement('UPDATE perfbase_traces SET claimed_until = ?', [time() - 1]);
        }

        self::assertSame(0, $this->finish($this->startSync('key-three')));
        self::assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testIngestThatIsAwayKeepsEverything(string $backend): void
    {
        $this->useBackend($backend);
        $this->buffer()->store('trace', '1.0.0', 1);
        $this->port = $this->freePort();

        self::assertSame(1, $this->finish($this->startSync('key-one')));

        self::assertSame(['trace'], array_column($this->waiting(), 'payload'));
        self::assertStringContainsString('no answer from the ingest', $this->log('key-one'));
    }

    /**
     * A process of its own, so that only sending is measured.
     *
     * @dataProvider backends
     */
    public function testSendingAFullRequestHoldsEachPayloadOnce(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        $this->seedMany(100, static function (): string {
            return random_bytes(160 * 1024);
        });
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        self::assertCount(100, $this->requests()[0]['traces']);
        $peak = preg_match('/peak=(\d+)/', $this->log('key-one'), $match) === 1 ? (int) $match[1] : 0;
        self::assertGreaterThan(0, $peak, $this->log('key-one'));
        if (getenv('PERFBASE_TEST_SHOW_PEAK')) {
            fwrite(STDERR, sprintf("\n%s: peak %.1f MB\n", $backend, $peak / 1048576));
        }
        // 16 MB of payloads, held once: the body goes to disk as it is built.
        self::assertLessThan(36 * 1048576, $peak);
    }

    /**
     * The ingest limits the whole body, not the payloads in it.
     *
     * @dataProvider backends
     */
    public function testTheFramingCountsTowardsTheSizeOfARequest(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        // 96 bytes under 16 MB together, so only the framing takes them over.
        $payloads = [];
        for ($i = 0; $i < 16; $i++) {
            $payloads[] = random_bytes(1048570);
            $this->buffer()->store($payloads[$i], '1.0.0', 1);
        }
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        $requests = $this->requests();
        self::assertCount(2, $requests);
        $sent = [];
        foreach ($requests as $request) {
            $sent = array_merge($sent, array_column($request['traces'], 'sha1'));
        }
        self::assertEqualsCanonicalizing(array_map('sha1', $payloads), $sent);
        self::assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testATraceTooLargeForAnyRequestDoesNotBlockTheOthers(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        // Fits the limit alone, not with the framing around it.
        $this->buffer()->store(str_repeat('x', 16 * 1048576 - 50), '1.0.0', 1);
        sleep(1);
        $this->buffer()->store('second', '1.0.0', 1);
        $this->buffer()->store('third', '1.0.0', 1);
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertEqualsCanonicalizing([sha1('second'), sha1('third')], array_column($requests[0]['traces'], 'sha1'));
        self::assertSame(0, $this->buffer()->count());
        self::assertMatchesRegularExpression(
            '/log: Perfbase: the ingest refused trace [0-9a-f-]{36} \(413\), it is deleted\./',
            $this->log('key-one')
        );
    }

    /** One transaction, as a commit for each row is slow on a busy machine. */
    private function seedMany(int $count, ?callable $payload = null): void
    {
        if ($this->database !== null) {
            $this->connection()->beginTransaction();
        }
        $buffer = $this->buffer();
        for ($i = 0; $i < $count; $i++) {
            $buffer->store($payload === null ? "trace-$i" : $payload(), '1.0.0', 1);
        }
        if ($this->database !== null) {
            $this->connection()->commit();
        }
        self::assertSame($count, $buffer->count());
    }

    private function useBackend(string $backend): void
    {
        if ($backend === 'file') {
            $this->mode = 'file';
            $this->database = null;

            return;
        }

        $this->database = $this->useDatabase($backend);
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private function startIngest(): void
    {
        $this->ingestDirectory = $this->directory . '/ingest';
        if (!is_dir($this->ingestDirectory)) {
            mkdir($this->ingestDirectory, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[0] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port", __DIR__ . '/../Fixtures/bin/ingest.php'],
            ['INGEST_DIR' => $this->ingestDirectory],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** @return resource */
    private function startSync(string $apiKey, string $gate = '')
    {
        $options = [
            'dir' => $this->directory . '/app-' . $apiKey,
            'http' => true,
            'perfbase' => [
                'api_key' => $apiKey,
                'sending' => [
                    'mode' => $this->mode,
                    'file' => ['path' => $this->directory . '/buffer'],
                ],
            ],
        ];
        if ($this->database !== null) {
            $options['dbal'] = $this->database;
        }
        if (!is_dir($options['dir'])) {
            mkdir($options['dir'], 0700);
        }

        return $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'memory_limit=' . (getenv('PERFBASE_TEST_WORKER_MEMORY') ?: '128M'), __DIR__ . '/../Fixtures/bin/worker.php'],
            [
                'PERFBASE_WORKER' => (string) json_encode(['url' => "http://127.0.0.1:$this->port", 'options' => $options]),
                'PERFBASE_WORKER_GATE' => $gate,
            ],
            $apiKey
        );
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    private function start(array $command, array $environment, string $name)
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open($command, [1 => $output, 2 => $output], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }

        return $process;
    }

    private function log(string $name): string
    {
        return (string) @file_get_contents($this->directory . "/$name.log");
    }

    /** @param resource $process */
    private function finish($process): int
    {
        $code = -1;
        $this->waitFor(static function () use ($process, &$code): bool {
            // PHP 7.4 declares that this can fail.
            $status = array_merge(['exitcode' => -1, 'running' => false], (array) proc_get_status($process));
            $code = (int) $status['exitcode'];

            return !$status['running'];
        });

        return $code;
    }

    private function waitFor(callable $condition): void
    {
        $until = microtime(true) + 120;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                self::fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingestDirectory . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }
}
