<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Buffer;

use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Buffer\TraceBuffer;
use Perfbase\Symfony\Schedule\PerfbaseSchedule;
use Perfbase\Symfony\Schedule\SendBufferedTraces;
use Perfbase\Symfony\Tests\Fixtures\BufferKernel;
use Perfbase\Symfony\Tests\Fixtures\CollectingLogger;
use Perfbase\Symfony\Tests\Fixtures\RecordingPerfbaseClient;
use Perfbase\Symfony\Tests\Fixtures\TestPerfbaseClientProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The bundle inside an application, with Doctrine and the Scheduler.
 */
class BundleTest extends BufferTestCase
{
    /** @var array<int, BufferKernel> */
    private array $kernels = [];

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        $this->kernels = [];
        TestPerfbaseClientProvider::$client = null;
        BufferKernel::$client = null;
        parent::tearDown();
    }

    public function testDatabaseModeFromTheTableToTheIngest(): void
    {
        $kernel = $this->boot([
            'dbal' => ['driver' => 'pdo_sqlite', 'path' => $this->directory . '/app.sqlite'],
            'perfbase' => ['sending' => ['mode' => 'database']],
            'mock' => true,
        ]);
        $sent = [];
        BufferKernel::$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = self::parseBatch(self::body($options));
            $results = array_map(static function (array $trace): array {
                return ['id' => $trace['header']['id'], 'status' => 202];
            }, $sent);

            return self::answer((string) json_encode(['results' => $results]));
        });
        $sending = $this->sendingOf($kernel);
        $tester = $this->tester($kernel);

        self::assertSame(0, $tester->run(['command' => 'perfbase:setup']), $tester->getDisplay());
        $buffer = $this->stored($sending);
        $buffer->store('trace', '1.0.0', 1);
        self::assertSame(0, $tester->run(['command' => 'perfbase:sync']), $tester->getDisplay());

        self::assertSame(['trace'], array_column($sent, 'payload'));
        self::assertSame(0, $buffer->count());
    }

    public function testDatabaseModeWithoutDoctrineStopsTheBuildAndSaysWhatToDo(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('composer require doctrine/doctrine-bundle');

        $this->boot(['perfbase' => ['sending' => ['mode' => 'database']]]);
    }

    public function testAModeFromTheEnvironmentIsCheckedWhenUsed(): void
    {
        $_ENV['PERFBASE_TEST_MODE'] = 'database';
        try {
            $kernel = $this->boot(['perfbase' => ['sending' => ['mode' => '%env(PERFBASE_TEST_MODE)%']]]);
            $services = $this->services($kernel);

            self::assertNull($this->sendingOf($kernel)->buffer());
            $logger = $services->get('logger');
            self::assertInstanceOf(CollectingLogger::class, $logger);
            self::assertStringContainsString('needs a Doctrine DBAL connection', $logger->lines[0]);
        } finally {
            unset($_ENV['PERFBASE_TEST_MODE']);
        }
    }

    public function testTheDefaultFolderIsInVarAndSurvivesCacheClear(): void
    {
        $kernel = $this->boot(['perfbase' => ['sending' => ['mode' => 'file']]]);
        $sending = $this->sendingOf($kernel);
        $this->stored($sending)->store('trace', '1.0.0', 1);

        self::assertCount(1, glob($this->directory . '/var/perfbase/*.trace') ?: []);

        $tester = $this->tester($kernel);
        self::assertSame(0, $tester->run(['command' => 'cache:clear']), $tester->getDisplay());
        self::assertCount(1, glob($this->directory . '/var/perfbase/*.trace') ?: []);
    }

    public function testTheCommandsAreThereAndNotProfiledWhileOthersAre(): void
    {
        $client = new RecordingPerfbaseClient();
        TestPerfbaseClientProvider::$client = $client;
        $tester = $this->tester($this->boot(['perfbase' => []]));

        foreach (['perfbase:sync', 'perfbase:clear', 'perfbase:setup'] as $command) {
            self::assertSame(0, $tester->run(['command' => $command]), $tester->getDisplay());
        }
        self::assertSame([], $client->startedSpans);

        $tester->run(['command' => 'about']);
        self::assertSame(1, $client->submitCalls);
    }

    public function testShowIsThereAndNotProfiled(): void
    {
        require_once dirname(__DIR__) . '/Fixtures/decode.php';
        $client = new RecordingPerfbaseClient();
        TestPerfbaseClientProvider::$client = $client;
        $tester = $this->tester($this->boot(['perfbase' => []]));

        self::assertSame(1, $tester->run(['command' => 'perfbase:show']), $tester->getDisplay());
        self::assertStringContainsString('--run=', $tester->getDisplay());
        self::assertSame([], $client->startedSpans);
    }

    public function testTheOrmKnowsTheTableSoThatMigrationsKeepIt(): void
    {
        if (!class_exists(\Doctrine\ORM\Tools\SchemaTool::class)) {
            self::markTestSkipped('doctrine/orm is not installed.');
        }
        $kernel = $this->boot([
            'dbal' => ['driver' => 'pdo_sqlite', 'path' => $this->directory . '/app.sqlite'],
            'orm' => true,
            'perfbase' => ['sending' => ['mode' => 'database']],
        ]);
        $entityManager = $this->services($kernel)->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(\Doctrine\ORM\EntityManagerInterface::class, $entityManager);
        $tool = new \Doctrine\ORM\Tools\SchemaTool($entityManager);

        self::assertStringContainsString('perfbase_traces', implode(';', $tool->getCreateSchemaSql([])));
    }

    public function testTheSchedulerSendsEveryMinute(): void
    {
        $this->needScheduler();
        $kernel = $this->boot(['scheduler' => true, 'perfbase' => ['sending' => ['mode' => 'file']]]);
        $container = $this->services($kernel);

        $messages = $this->messages($kernel);
        self::assertCount(1, $messages);
        self::assertStringContainsString('every 60 seconds', (string) $messages[0]->getTrigger());
        $receivers = $container->get('messenger.receiver_locator');
        self::assertInstanceOf(\Psr\Container\ContainerInterface::class, $receivers);
        self::assertTrue($receivers->has('scheduler_perfbase'));

        // The handler runs a sync, which finds the old trace to delete.
        $this->stored($this->sendingOf($kernel))->store('trace', '1.0.0', 1);
        foreach (glob($this->directory . '/var/perfbase/*.trace') ?: [] as $file) {
            rename($file, dirname($file) . '/' . (time() - 90000) . '000000' . substr(basename($file), 16));
        }
        $bus = $container->get('messenger.default_bus');
        self::assertInstanceOf(\Symfony\Component\Messenger\MessageBusInterface::class, $bus);
        $bus->dispatch(new SendBufferedTraces());

        self::assertSame([], glob($this->directory . '/var/perfbase/*.trace*'));
    }

    /** @return array<string, array{array<string, mixed>, int}> */
    public static function schedules(): array
    {
        return [
            'left to the developer' => [['mode' => 'file', 'every_minutes' => 0], 0],
            'every five minutes' => [['mode' => 'file', 'every_minutes' => 5], 1],
        ];
    }

    /**
     * @dataProvider schedules
     * @param array<string, mixed> $settings
     */
    public function testEveryMinutesIsHonoured(array $settings, int $messages): void
    {
        $this->needScheduler();
        $kernel = $this->boot(['scheduler' => true, 'perfbase' => ['sending' => $settings]]);

        self::assertCount($messages, $this->messages($kernel));
    }

    public function testSyncModeAddsNoSchedule(): void
    {
        $this->needScheduler();
        $kernel = $this->boot(['scheduler' => true, 'perfbase' => []]);

        self::assertFalse($this->services($kernel)->has(PerfbaseSchedule::class));
    }

    private function sendingOf(BufferKernel $kernel): Sending
    {
        $sending = $this->services($kernel)->get(Sending::class);
        self::assertInstanceOf(Sending::class, $sending);

        return $sending;
    }

    private function stored(Sending $sending): TraceBuffer
    {
        $buffer = $sending->buffer();
        self::assertNotNull($buffer);

        return $buffer;
    }

    /** @return array<mixed> */
    private function messages(BufferKernel $kernel): array
    {
        $schedule = $this->services($kernel)->get(PerfbaseSchedule::class);
        self::assertInstanceOf(PerfbaseSchedule::class, $schedule);

        return $schedule->getSchedule()->getRecurringMessages();
    }

    /** The container that also hands out private services. */
    private function services(BufferKernel $kernel): TestContainer
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(TestContainer::class, $container);

        return $container;
    }

    private function needScheduler(): void
    {
        if (!interface_exists(ScheduleProviderInterface::class)) {
            self::markTestSkipped('symfony/scheduler is not installed.');
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function boot(array $options): BufferKernel
    {
        $kernel = new BufferKernel($options + ['dir' => $this->directory]);
        $kernel->boot();

        return $this->kernels[] = $kernel;
    }

    private function tester(BufferKernel $kernel): ApplicationTester
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }
}
