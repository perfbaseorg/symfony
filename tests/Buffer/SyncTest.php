<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Buffer;

use Perfbase\Symfony\Buffer\Sender;
use Perfbase\Symfony\Command\ClearCommand;
use Perfbase\Symfony\Command\SetupCommand;
use Perfbase\Symfony\Command\SyncCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class SyncTest extends BufferTestCase
{
    /** @var list<array<int, array{header: array<string, mixed>, payload: string}>> */
    private array $requests = [];

    /** @var array<int, array<string, mixed>> */
    private array $options = [];

    private string $output = '';

    /**
     * @dataProvider stores
     */
    public function testSendsOldestFirstInRequestsOfAHundred(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(250);
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertSame([100, 100, 50], array_map('count', $this->requests));
        $payloads = array_column(array_merge(...$this->requests), 'payload');
        self::assertSame('trace-0', $payloads[0]);
        self::assertSame('trace-249', $payloads[249]);
        self::assertSame(['id', 'w', 'v', 't'], array_keys($this->requests[0][0]['header']));
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString('Sent 250 traces.', $this->output);
        self::assertSame('POST', $this->options[0]['method']);
        self::assertSame('https://ingest.test/v1/submit', $this->options[0]['url']);
        $headers = $this->options[0]['headers'];
        self::assertContains('Authorization: Bearer test-key', $headers);
        self::assertContains('Content-Type: application/vnd.perfbase.batch', $headers);
    }

    public function testTheBulkRequestHasAMinuteAndFollowsNoRedirect(): void
    {
        $this->seedTraces(1);
        $this->fakeIngest();

        $this->sync();

        self::assertSame(60.0, (float) $this->options[0]['timeout']);
        self::assertSame(60.0, (float) $this->options[0]['max_duration']);
        self::assertSame(0, $this->options[0]['max_redirects']);
    }

    /**
     * @dataProvider stores
     */
    public function testARequestHoldsAtMostSixteenMegabytes(string $mode): void
    {
        $this->mode = $mode;
        ini_set('memory_limit', '512M');
        $buffer = $this->buffer();
        foreach (['a', 'b', 'c'] as $letter) {
            $buffer->store(str_repeat($letter, 7 * 1048576), '1.0.0', 1);
            sleep(1);
        }
        $this->fakeIngest();

        self::assertSame(0, $this->sync());
        self::assertSame([2, 1], array_map('count', $this->requests));
    }

    /**
     * @dataProvider stores
     */
    public function testNothingWaitingAndDryRun(string $mode): void
    {
        $this->mode = $mode;
        $this->fakeIngest();

        self::assertSame(0, $this->sync());
        self::assertStringContainsString('Sent 0 traces.', $this->output);

        $this->seedTraces(2);
        self::assertSame(0, $this->sync(['--dry-run' => true]));
        self::assertStringContainsString('2 traces waiting (', $this->output);
        self::assertSame(2, $this->buffer()->count());
        self::assertSame([], $this->requests);
    }

    /**
     * @dataProvider stores
     */
    public function testEachTraceIsKeptOrDeletedByItsAnswer(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(8);
        // In order of the traces; null means the answer does not name it.
        $statuses = [202, 400, 413, 415, 422, 429, 503, null];
        $this->fakeIngest(static function (array $trace) use ($statuses): ?int {
            return $statuses[(int) substr($trace['payload'], 6)];
        });

        self::assertSame(0, $this->sync());

        self::assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
        self::assertCount(4, $this->logger->lines);
        self::assertStringNotContainsString('trace-1', implode('', $this->logger->lines));
    }

    /** @return array<string, array{string, int}> */
    public static function outages(): array
    {
        $cases = [];
        foreach (['database', 'file'] as $mode) {
            foreach (['no answer' => 0, 'server error' => 500, 'month full' => 429, 'key refused' => 401, 'forbidden' => 403] as $name => $status) {
                $cases["$mode, $name"] = [$mode, $status];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider outages
     */
    public function testRequestThatFailsKeepsEverythingAndStops(string $mode, int $status): void
    {
        $this->mode = $mode;
        $this->seedTraces(150);
        $calls = 0;
        $this->ingest = new MockHttpClient(static function () use ($status, &$calls): MockResponse {
            $calls++;
            if ($status === 0) {
                return new MockResponse('', ['error' => 'Connection refused']);
            }

            return self::answer('nope', $status);
        });

        self::assertSame(1, $this->sync());

        self::assertSame(1, $calls);
        self::assertCount(150, $this->waiting());
        self::assertCount(1, $this->logger->lines);
    }

    public function testAnswerThatTakesNoTraceStopsTheRun(): void
    {
        $this->seedTraces(150);
        $this->fakeIngest(static function (): int {
            return 429;
        });

        self::assertSame(1, $this->sync());
        self::assertCount(1, $this->requests);
        self::assertCount(150, $this->waiting());
    }

    public function testAnswerWithoutResultsKeepsEverything(): void
    {
        $this->seedTraces(2);
        $this->ingest = new MockHttpClient(self::answer('<html>hello</html>'));

        self::assertSame(1, $this->sync());
        self::assertCount(2, $this->waiting());
    }

    /**
     * @dataProvider stores
     */
    public function testARunAfterAFailedOneSendsEverything(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(2);
        $this->ingest = new MockHttpClient(self::answer('', 500));
        self::assertSame(1, $this->sync());

        $this->fakeIngest();
        self::assertSame(0, $this->sync());
        self::assertCount(2, $this->requests[0]);
    }

    /**
     * @dataProvider stores
     */
    public function testMissingKeyKeepsEverything(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(2);
        $sender = new Sender($this->sending(['api_key' => '']));

        self::assertFalse($sender->run($this->buffer()));

        self::assertSame('API key is required. The traces are kept.', $sender->error());
        self::assertCount(2, $this->waiting());
    }

    /**
     * @dataProvider stores
     */
    public function testOldTracesAreDeletedUnsent(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(3);
        $this->fakeIngest();
        $this->settings = ['max_age_hours' => 1];

        if ($mode === 'database') {
            $this->connection()->executeStatement(
                'UPDATE perfbase_traces SET created_at = ? WHERE id <= 2',
                [gmdate('Y-m-d\TH:i:s\Z', time() - 7200)]
            );
        } else {
            foreach (array_slice($this->files(), 0, 2) as $file) {
                rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
            }
        }

        self::assertSame(0, $this->sync());

        self::assertCount(1, $this->requests[0]);
        self::assertStringContainsString('deleted 2 traces', $this->logger->lines[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testDamagedRowsAreRemovedAndTheOthersSent(): void
    {
        $this->seedTraces(6);
        $connection = $this->connection();
        $connection->executeStatement("UPDATE perfbase_traces SET payload = '!!!' WHERE id = 1");
        $connection->executeStatement('UPDATE perfbase_traces SET size = 999 WHERE id = 2');
        $connection->executeStatement('UPDATE perfbase_traces SET wire_version = 0 WHERE id = 3');
        // Headers the ingest would refuse the whole request for.
        $connection->executeStatement("UPDATE perfbase_traces SET extension_version = x'ff' WHERE id = 4");
        $connection->executeStatement("UPDATE perfbase_traces SET uuid = 'nonsense' WHERE id = 5");
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertSame(['trace-5'], array_column($this->requests[0], 'payload'));
        self::assertStringContainsString('removed 5 damaged', $this->logger->lines[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testDamagedFilesAreRemovedAndTheOthersSent(): void
    {
        $this->mode = 'file';
        $this->seedTraces(4);
        $files = $this->files();
        file_put_contents($files[0], '');
        file_put_contents($files[1], "not json\nabc");
        file_put_contents($files[2], substr((string) file_get_contents($files[2]), 0, -2));
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertCount(1, $this->requests[0]);
        self::assertStringContainsString('removed 3 damaged', $this->logger->lines[0]);
        self::assertSame([], $this->files());
    }

    /**
     * @dataProvider stores
     */
    public function testClaimOfADeadRunRunsOut(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(2);
        $this->buffer()->claim('dead');
        $this->fakeIngest();

        self::assertSame(0, $this->sync());
        self::assertCount(0, $this->requests);

        if ($mode === 'database') {
            self::assertEqualsWithDelta(
                time() + 120,
                (int) $this->connection()->fetchOne('SELECT MAX(claimed_until) FROM perfbase_traces'),
                5
            );
            $this->connection()->executeStatement('UPDATE perfbase_traces SET claimed_until = ?', [time() - 1]);
        } else {
            foreach ($this->files() as $file) {
                rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        }

        self::assertSame(0, $this->sync());
        self::assertCount(2, $this->requests[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testMissingTableIsSaidSo(): void
    {
        $this->connection()->executeStatement('DROP TABLE perfbase_traces');

        self::assertSame(1, $this->sync());
        self::assertStringContainsString('run perfbase:setup', $this->output);
    }

    /**
     * @dataProvider stores
     */
    public function testClearAsksUnlessForced(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(3);

        $this->command(new ClearCommand($this->sending()), [], ['no']);
        self::assertStringContainsString('Delete 3 waiting traces unsent?', $this->output);
        self::assertSame(3, $this->buffer()->count());

        // Without a person to ask, nothing goes.
        $tester = new CommandTester(new ClearCommand($this->sending()));
        $tester->execute([], ['interactive' => false]);
        self::assertCount(3, $this->waiting());

        $this->command(new ClearCommand($this->sending()), ['--force' => true]);
        self::assertStringContainsString('Deleted 3 traces.', $this->output);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testCommandsInSyncModeSayThatNothingIsBuffered(): void
    {
        $this->mode = 'sync';
        foreach ([new SyncCommand($this->sending()), new ClearCommand($this->sending())] as $command) {
            self::assertSame(0, $this->command($command));
            self::assertStringContainsString('nothing is buffered', $this->output);
        }
        self::assertSame(0, $this->command(new SetupCommand($this->sending())));
    }

    public function testCommandsFailWhenTheModeCannotBeUsed(): void
    {
        $this->mode = 'file';
        $this->settings = ['file' => ['path' => 'relative']];

        foreach ([new SyncCommand($this->sending()), new ClearCommand($this->sending())] as $command) {
            self::assertSame(1, $this->command($command));
            self::assertStringContainsString('cannot be used', $this->output);
        }
    }

    public function testSetupCreatesTheTableOnceAndShowsItsSql(): void
    {
        $this->connection()->executeStatement('DROP TABLE perfbase_traces');

        $this->command(new SetupCommand($this->sending()), ['--dump-sql' => true]);
        self::assertStringContainsString('CREATE TABLE perfbase_traces', $this->output);

        $this->command(new SetupCommand($this->sending()));
        self::assertStringContainsString('The table was created.', $this->output);
        $this->command(new SetupCommand($this->sending()));
        self::assertStringContainsString('there already', $this->output);
    }

    /**
     * @dataProvider stores
     */
    public function testATraceWithAHeaderTheIngestCannotReadIsDropped(string $mode): void
    {
        $this->mode = $mode;
        $this->seedTraces(2);
        $this->buffer()->store('long', str_repeat('9', 2000), 1);
        $bad = 1;
        if ($mode === 'database') {
            // Not UTF-8, so no JSON can be made of it. A file cannot hold this and still be read.
            $this->buffer()->store('bytes', '1.0.0', 1);
            $this->connection()->executeStatement(
                'UPDATE perfbase_traces SET extension_version = ? WHERE payload = ?',
                ["1.0\xff", base64_encode('bytes')]
            );
            $bad++;
        }
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertSame(['trace-0', 'trace-1'], array_column($this->requests[0], 'payload'));
        self::assertSame(0, $this->buffer()->count());
        self::assertSame(["Perfbase: removed $bad damaged traces."], $this->logger->lines);
    }

    public function testTheAdviceOfAFolderThatCannotBeReadReachesTheOperator(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read every folder.');
        }
        $this->mode = 'file';
        $this->buffer()->store('secretPayload', '1.0.0', 1);
        chmod($this->directory . '/buffer', 0);

        try {
            foreach ([[], ['--dry-run' => true]] as $input) {
                $this->logger->lines = [];
                self::assertSame(1, $this->sync($input));

                foreach ([$this->output, implode('', $this->logger->lines)] as $shown) {
                    self::assertStringContainsString('Run perfbase:sync as the user of your app.', $shown);
                    self::assertStringNotContainsString('secretPayload', $shown);
                }
            }
        } finally {
            chmod($this->directory . '/buffer', 0700);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function sync(array $input = []): int
    {
        return $this->command(new SyncCommand($this->sending()), $input);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $answers
     */
    private function command(Command $command, array $input = [], array $answers = []): int
    {
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $code = $tester->execute($input);
        $this->output = $tester->getDisplay();

        return $code;
    }

    private function fakeIngest(?callable $status = null): void
    {
        $this->ingest = new MockHttpClient(function (string $method, string $url, array $options) use ($status): MockResponse {
            $this->options[] = ['method' => $method, 'url' => $url] + $options;
            $this->requests[] = $traces = self::parseBatch(self::body($options));
            $results = [];
            foreach ($traces as $trace) {
                $code = $status === null ? 202 : $status($trace);
                if ($code !== null) {
                    $results[] = ['id' => $trace['header']['id'], 'status' => $code];
                }
            }

            return self::answer((string) json_encode(['results' => $results]));
        });
    }
}
