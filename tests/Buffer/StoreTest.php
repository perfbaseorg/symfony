<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Buffer;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Symfony\Buffer\FileBuffer;
use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class StoreTest extends BufferTestCase
{
    /**
     * @dataProvider stores
     */
    public function testFinishedTraceIsStoredAndNotSent(string $mode): void
    {
        $this->mode = $mode;

        $this->runCommand('app:first', 'firstJob');

        self::assertSame([], $this->sdkHttp->traces);
        $traces = $this->waiting();
        self::assertCount(1, $traces);
        $payload = json_decode($traces[0]['payload'], true);
        self::assertSame(['firstJob'], $payload['calls']);
        self::assertSame('0', $payload['attributes']['feature_flags']);
        self::assertSame(1, $traces[0]['w']);
        self::assertSame('0.1.0', $traces[0]['v']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $traces[0]['id']);
        self::assertEqualsWithDelta(time(), strtotime($traces[0]['t']), 5);
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->logger->lines);
    }

    public function testSyncSendsAsBeforeAndBuildsNothing(): void
    {
        $never = static function (): void {
            throw new \LogicException('sync mode must not create this');
        };
        $lifecycle = new ConsoleCommandLifecycle(
            'app:first',
            $this->provider,
            new PerfbaseErrorHandler(true, false),
            ['enabled' => true, 'sample_rate' => 1.0],
            'test',
            '1.0.0'
        );
        $lifecycle->setSending(new Sending(['sending' => ['mode' => 'sync']], false, true, $never, $never, $never, $never));
        $lifecycle->startProfiling();
        $this->extension->record('firstJob');
        $lifecycle->stopProfiling();

        self::assertCount(1, $this->sdkHttp->traces);
        self::assertSame(['firstJob'], $this->sdkHttp->traces[0]['calls']);
        self::assertSame([], $this->files());
    }

    /**
     * @dataProvider modes
     */
    public function testSecondJobHoldsNothingOfTheFirst(string $mode): void
    {
        $this->mode = $mode;

        $this->runCommand('app:first', 'firstJob');
        $this->runCommand('app:second', 'secondJob');

        $payloads = $mode === 'sync'
            ? $this->sdkHttp->traces
            : array_map(static function (array $trace): array {
                return json_decode($trace['payload'], true);
            }, $this->waiting());
        self::assertCount(2, $payloads);
        usort($payloads, static function (array $a, array $b): int {
            return strcmp($a['attributes']['action'], $b['attributes']['action']);
        });
        self::assertSame(['secondJob'], $payloads[1]['calls']);
        self::assertStringNotContainsString('app:first', (string) json_encode($payloads[1]));
    }

    /**
     * @dataProvider modes
     */
    public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void
    {
        $this->mode = $mode;

        $this->runCommand('app:first', 'job', new \RuntimeException('No user ada@example.test, token tok_4f9a'));

        $stored = $mode === 'sync'
            ? (string) json_encode($this->sdkHttp->traces)
            : implode('', array_column($this->waiting(), 'payload'));
        self::assertStringContainsString('RuntimeException', $stored);
        foreach ([$stored, implode('', $this->logger->lines)] as $text) {
            self::assertStringNotContainsString('ada@example.test', $text);
            self::assertStringNotContainsString('tok_4f9a', $text);
        }
    }

    /** @return array<string, array{string}> */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    /**
     * @dataProvider databases
     */
    public function testAFailedInsertNeitherBreaksTheAppNorItsTransactionNorLogsTheTrace(string $backend): void
    {
        $this->useDatabase($backend);
        $connection = $this->connection();
        $connection->executeStatement('DROP TABLE IF EXISTS app_orders');
        $connection->executeStatement('CREATE TABLE app_orders (id INTEGER)');
        // Makes the INSERT fail while the SUM before it still works.
        $connection->executeStatement('DROP TABLE perfbase_traces');
        $connection->executeStatement('CREATE TABLE perfbase_traces (size INTEGER)');

        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO app_orders VALUES (1)');
        $this->runCommand('app:first', 'secretFunctionName');
        $connection->executeStatement('INSERT INTO app_orders VALUES (2)');
        $connection->commit();

        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM app_orders'));
        self::assertCount(1, $this->logger->lines);
        self::assertMatchesRegularExpression('/^Perfbase: a trace could not be stored \(Doctrine\\\\[A-Za-z\\\\]+\)\.$/', $this->logger->lines[0]);
        self::assertSame([], $this->extension->calls);
        $connection->executeStatement('DROP TABLE app_orders');
    }

    /**
     * @dataProvider databases
     */
    public function testATraceStoredInsideTheAppsTransactionGoesWithIt(string $backend): void
    {
        $this->useDatabase($backend);
        $connection = $this->connection();

        $connection->beginTransaction();
        $this->runCommand('app:first', 'job');
        $connection->commit();
        self::assertSame(1, $this->buffer()->count());

        // Rolled back with it too, which the README says.
        $connection->beginTransaction();
        $this->runCommand('app:second', 'job');
        $connection->rollBack();
        self::assertSame(1, $this->buffer()->count());
        self::assertSame([], $this->logger->lines);
    }

    /**
     * @dataProvider stores
     */
    public function testFullBufferDropsTheTraceAndLogsOnce(string $mode): void
    {
        $this->mode = $mode;
        $this->settings = ['max_megabytes' => 1];
        $buffer = $this->buffer();
        $buffer->store(str_repeat('x', 900000), '1.0.0', 1);
        $this->cache->clear();

        $buffer->store(str_repeat('x', 900000), '1.0.0', 1);
        $buffer->store(str_repeat('x', 900000), '1.0.0', 1);

        self::assertSame(1, $buffer->count());
        self::assertCount(1, $this->logger->lines);
        self::assertStringContainsString('buffer is full', $this->logger->lines[0]);
    }

    public function testOneTraceLargerThanTheWholeBufferIsDropped(): void
    {
        $this->mode = 'file';
        $this->settings = ['max_megabytes' => 1];

        $this->buffer()->store(str_repeat('x', 2 * 1048576), '1.0.0', 1);

        self::assertSame([], $this->files());
    }

    public function testSizeIsNotAddedUpOnEveryRequest(): void
    {
        $this->mode = 'file';
        $this->settings = ['max_megabytes' => 1];
        $buffer = $this->buffer();
        $buffer->store('small', '1.0.0', 1);
        // The total is remembered: a file added behind its back is not seen yet.
        file_put_contents($this->directory . '/buffer/' . str_repeat('1', 16) . '-ab.trace', str_repeat('x', 2000000));

        $buffer->store('second', '1.0.0', 1);
        self::assertCount(3, $this->files());

        $buffer->renewCachedBytes();
        $buffer->store('third', '1.0.0', 1);
        self::assertCount(3, $this->files());
    }

    /**
     * @dataProvider stores
     */
    public function testCacheThatIsDownDoesNotMatter(string $mode): void
    {
        $this->mode = $mode;
        // Without a pool at all, and with one whose service cannot be built.
        $sending = new Sending(
            ['sending' => ['mode' => $mode, 'file' => ['path' => $this->directory . '/buffer']]],
            false,
            true,
            function () {
                return $this->logger;
            },
            static function (): void {
                throw new \RuntimeException('cache is down');
            },
            function () {
                return $this->connection();
            }
        );
        $buffer = $sending->buffer();
        self::assertNotNull($buffer);

        $buffer->store('trace', '1.0.0', 1);
        $buffer->renewCachedBytes();

        self::assertSame(1, $buffer->count());
        self::assertSame([], $this->logger->lines);
    }

    public function testServersSharingACacheDoNotShareTheTotalOfTheirFiles(): void
    {
        $this->mode = 'file';
        $this->settings = ['max_megabytes' => 1];
        $first = new FileBuffer($this->sending(), $this->directory . '/one');
        $second = new FileBuffer($this->sending(), $this->directory . '/two');
        $first->store(str_repeat('x', 900000), '1.0.0', 1);
        $first->renewCachedBytes();

        $second->store(str_repeat('x', 900000), '1.0.0', 1);

        self::assertSame(1, $second->count());
    }

    public function testFilesAreReadableByTheirOwnerOnly(): void
    {
        $this->mode = 'file';
        $umask = umask(0);
        try {
            $this->buffer()->store('trace', '1.0.0', 1);
        } finally {
            umask($umask);
        }

        self::assertSame(0700, fileperms($this->directory . '/buffer') & 0777);
        self::assertSame(0600, fileperms($this->files()[0]) & 0777);
        self::assertSame("*\n", file_get_contents($this->directory . '/buffer/.gitignore'));
    }

    public function testFolderThatCannotBeWrittenLosesTheTraceOnly(): void
    {
        $this->mode = 'file';
        file_put_contents($this->directory . '/buffer', 'a file where the folder should be');

        $this->runCommand('app:first', 'job');

        self::assertCount(1, $this->logger->lines);
        self::assertStringContainsString('could not be stored', $this->logger->lines[0]);
        self::assertSame([], $this->extension->calls);
    }

    public function testDiskThatFillsUpLeavesNoPartOfATrace(): void
    {
        $directory = getenv('PERFBASE_TEST_FULL_DISK');
        if (!$directory) {
            self::markTestSkipped('Set PERFBASE_TEST_FULL_DISK to a folder on a volume of about 1 MB.');
        }
        $this->mode = 'file';
        $this->settings = ['file' => ['path' => $directory . '/buffer']];

        $this->buffer()->store(str_repeat('x', 4 * 1048576), '1.0.0', 1);

        self::assertStringContainsString('could not be stored', $this->logger->lines[0]);
        self::assertSame([], array_values(array_diff((array) scandir($directory . '/buffer'), ['.', '..', '.gitignore'])));
    }

    /** @return array<string, array{mixed}> */
    public static function oldSettings(): array
    {
        return ['no sending at all' => [null], 'empty' => [[]]];
    }

    /**
     * @dataProvider oldSettings
     * @param mixed $settings
     */
    public function testSettingsWithoutTheNewOnesKeepWorking($settings): void
    {
        $sending = new Sending($settings === null ? [] : ['sending' => $settings]);

        self::assertNull($sending->buffer());
        self::assertSame(100 * 1048576, $sending->maxBytes());
        self::assertSame(86400, $sending->maxAgeSeconds());
    }

    public function testUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->mode = 'redis';

        $this->runCommand('app:first', 'job');
        $this->runCommand('app:second', 'job');

        self::assertCount(2, $this->sdkHttp->traces);
        self::assertSame(['Perfbase: unknown perfbase.sending.mode, using sync. Use sync, database or file.'], $this->logger->lines);
    }

    public function testUnknownModeIsThrownInDebugAndLeavesTheExtensionEmpty(): void
    {
        $this->mode = 'sometimes';

        try {
            $this->runCommand('app:first', 'job', null, true);
            self::fail('Expected an exception.');
        } catch (PerfbaseException $exception) {
            self::assertStringContainsString('unknown perfbase.sending.mode', $exception->getMessage());
        }

        self::assertSame([], $this->extension->calls);
    }

    public function testARelativeFolderIsRefusedAndTracesAreSentAtOnce(): void
    {
        $this->mode = 'file';
        $this->settings = ['file' => ['path' => 'var/perfbase']];

        $this->runCommand('app:first', 'job');

        self::assertCount(1, $this->sdkHttp->traces);
        self::assertStringContainsString('must be an absolute path', $this->logger->lines[0]);
    }

    /** @return array<string, array{string, string, int}> */
    public static function wrongNumbers(): array
    {
        return [
            'max_megabytes' => ['max_megabytes', 'maxBytes', 100 * 1048576],
            'max_age_hours' => ['max_age_hours', 'maxAgeSeconds', 86400],
            'every_minutes' => ['every_minutes', 'everyMinutes', 1],
        ];
    }

    /**
     * @dataProvider wrongNumbers
     */
    public function testAWordForANumberIsReportedAndTheDefaultCounts(string $setting, string $method, int $default): void
    {
        $this->settings = [$setting => 'many'];
        $sending = $this->sending();

        self::assertSame($default, $sending->$method());
        self::assertCount(1, $this->logger->lines);
        self::assertStringContainsString('perfbase.sending.' . $setting . ' must be a number', $this->logger->lines[0]);
    }

    /**
     * @dataProvider stores
     */
    public function testOwnCommandsAreNeverProfiled(string $mode): void
    {
        $this->mode = $mode;

        foreach (['perfbase:sync', 'perfbase:clear', 'perfbase:setup'] as $command) {
            $this->runCommand($command, 'job');
        }

        self::assertSame(0, $this->buffer()->count());
        self::assertSame([], $this->sdkHttp->traces);
    }

    public function testACacheThatThrowsWhenReadDoesNotMatter(): void
    {
        $this->mode = 'file';
        $this->cache = new class () extends ArrayAdapter {
            public function hasItem($key): bool
            {
                throw new \RuntimeException('cache is down');
            }
        };

        $this->runCommand('app:first', 'job');

        self::assertSame(1, $this->buffer()->count());
    }
}
