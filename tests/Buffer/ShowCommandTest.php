<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Buffer;

use Perfbase\Symfony\Command\ShowCommand;
use Perfbase\Symfony\EventSubscriber\ConsoleProfilerSubscriber;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Perfbase\Symfony\Support\TraceText;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * perfbase:show in a console that fires its events, as an application's does.
 */
class ShowCommandTest extends BufferTestCase
{
    private float $sampleRate = 1.0;

    /** @var array<int, string> */
    private array $excluded = [];

    /**
     * @return array{int, string}
     * @param array<string, string> $options
     */
    private function console(string $name, array $options = [], bool $withDecoder = true): array
    {
        $GLOBALS['perfbase_test_no_decoder'] = !$withDecoder;
        require_once dirname(__DIR__) . '/Fixtures/decode.php';

        $sending = $this->sending();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ConsoleProfilerSubscriber(
            ['enabled' => true, 'sample_rate' => $this->sampleRate, 'exclude' => ['console' => $this->excluded]],
            'test',
            '1.0.0',
            $this->provider,
            new PerfbaseErrorHandler(false, false),
            $sending
        ));
        $application = new Application();
        $application->setDispatcher($dispatcher);
        $application->setAutoExit(false);

        $extension = $this->extension;
        $import = new Command('orders:import');
        $import->addOption('limit', null, InputOption::VALUE_REQUIRED);
        $import->setCode(static function (InputInterface $input, OutputInterface $output) use ($extension): int {
            $extension->record('import of ' . $input->getOption('limit'));
            $output->writeln('imported');

            return 3;
        });
        $failing = new Command('orders:fail');
        $failing->setCode(static function () use ($extension): int {
            $extension->record('call before the failure');
            throw new \RuntimeException('import failed');
        });
        $application->addCommands([new ShowCommand($sending), $import, $failing]);

        $output = new BufferedOutput();
        $status = $application->run(new ArrayInput(['command' => $name] + $options), $output);

        return [$status, $output->fetch()];
    }

    /**
     * @return array{int, string}
     * @param array<string, string> $options
     */
    private function show(array $options = [], bool $withDecoder = true): array
    {
        return $this->console('perfbase:show', $options, $withDecoder);
    }

    /**
     * @dataProvider modes
     */
    public function testRunsACommandAndPrintsItsTraceUnsent(string $mode): void
    {
        $this->mode = $mode;
        $this->sampleRate = 0.0;

        [$status, $text] = $this->show(['--run' => 'orders:import --limit=5']);

        self::assertSame(3, $status, 'The status of the command itself');
        self::assertStringContainsString("imported\n", $text);
        self::assertStringContainsString('calls: import of 5', $text);
        self::assertStringContainsString('  action: orders:import', $text);
        self::assertStringNotContainsString('action: perfbase:show', $text);
        self::assertSame([], $this->sdkHttp->traces, 'Nothing is sent');
        if ($mode !== 'sync') {
            self::assertSame(0, $this->buffer()->count(), 'Nothing is kept');
        }
        self::assertSame([], $this->extension->calls, 'Nothing is left for the next trace');
    }

    public function testACommandThatIsLeftOutIsNamedAsSuch(): void
    {
        $this->excluded = ['orders:*'];

        [$status, $text] = $this->show(['--run' => 'orders:import']);

        self::assertSame(1, $status);
        self::assertStringContainsString('Nothing was recorded', $text);
    }

    public function testACommandThatThrowsStillPrintsItsTrace(): void
    {
        [$status, $text] = $this->show(['--run' => 'orders:fail']);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('calls: call before the failure', $text);
        self::assertStringContainsString('  exception: RuntimeException', $text);
        self::assertStringContainsString('import failed', $text);
        self::assertSame([], $this->sdkHttp->traces);

        $this->mode = 'sync';
        $this->console('orders:import');
        self::assertCount(1, $this->sdkHttp->traces, 'The next trace is sent as usual');
    }

    public function testTracesAreSentAgainAfterwards(): void
    {
        $this->mode = 'sync';
        $this->show(['--run' => 'orders:import']);
        $this->runCommand('next', 'call of the next job');

        self::assertCount(1, $this->sdkHttp->traces);
        self::assertSame(['call of the next job'], $this->sdkHttp->traces[0]['calls']);
    }

    /**
     * @dataProvider stores
     */
    public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void
    {
        $this->mode = $mode;
        self::assertStringContainsString('No trace is waiting', $this->show()[1]);

        $this->runCommand('first', 'older call');
        usleep(2000);
        $this->runCommand('second', 'newer call');

        [$status, $text] = $this->show();
        self::assertSame(0, $status);
        self::assertStringContainsString('newer call', $text);
        self::assertStringNotContainsString('older call', $text);
        self::assertSame(2, $this->buffer()->count());
        self::assertCount(2, $this->waiting(), 'Neither claimed nor damaged');
    }

    /**
     * @dataProvider databases
     */
    public function testTheNewestRowIsFoundOnEveryDatabase(string $backend): void
    {
        $this->useDatabase($backend);
        $this->buffer()->store((string) json_encode(['calls' => ['older call']]), '1.0.0', 1);
        $this->buffer()->store((string) json_encode(['calls' => ['newer call']]), '1.0.0', 1);

        self::assertSame("calls: newer call\n", $this->show()[1]);
    }

    /** @return array<string, array{string}> */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        $this->mode = 'sync';

        [$status, $text] = $this->show();

        self::assertSame(1, $status);
        self::assertStringContainsString('--run=', $text);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAnExtensionThatCannotDecodeIsNamed(): void
    {
        [$status, $text] = $this->show(['--run' => 'orders:import'], false);

        self::assertSame(1, $status);
        self::assertStringContainsString('Update it', $text);
        self::assertStringNotContainsString('imported', $text);
    }

    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            self::markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        self::assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        self::assertStringContainsString('calls of "real":', $text);
        self::assertStringContainsString('usleep', $text);
    }

    public function testATraceReadsAsText(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        self::assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }
}
