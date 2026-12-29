<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\PerfbaseBundle;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * An application with what buffered sending can use: a logger, an HTTP client
 * and, as asked for, Doctrine, its ORM and the Scheduler.
 */
class BufferKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public static ?HttpClientInterface $client = null;

    /** @var array<string, mixed> */
    private array $options;

    /**
     * @param array<string, mixed> $options dir, perfbase, and optionally dbal, orm, scheduler, http, mock
     */
    public function __construct(array $options)
    {
        parent::__construct('test', false);
        $this->options = $options;
    }

    public static function client(): HttpClientInterface
    {
        return self::$client ?? new MockHttpClient();
    }

    public function registerBundles(): iterable
    {
        $bundles = [new FrameworkBundle(), new PerfbaseBundle()];
        if (isset($this->options['dbal'])) {
            $bundles[] = new DoctrineBundle();
        }

        return $bundles;
    }

    public function getProjectDir(): string
    {
        return (string) $this->options['dir'];
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/' . md5(serialize($this->options));
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir() . '/var/log';
    }

    public function process(ContainerBuilder $container): void
    {
        if (($this->options['http'] ?? false) === true) {
            $container->getDefinition(Sending::class)->setClass(HttpSending::class);
        }
        $container->getDefinition(Sending::class)->setPublic(true);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $framework = ['secret' => 'perfbase-test-secret', 'test' => true, 'router' => ['utf8' => true]];
        if ($this->options['scheduler'] ?? false) {
            $framework['messenger'] = ['enabled' => true];
            $framework['scheduler'] = ['enabled' => true];
        }
        $container->extension('framework', $framework);

        if (isset($this->options['dbal'])) {
            $doctrine = ['dbal' => $this->options['dbal']];
            if ($this->options['orm'] ?? false) {
                $doctrine['orm'] = [];
            }
            $container->extension('doctrine', $doctrine);
        }

        $container->extension('perfbase', array_replace_recursive([
            'enabled' => true,
            'api_key' => 'test-api-key',
            // Nothing the tests send may leave the machine.
            'api_url' => 'https://ingest.invalid',
            'sample_rate' => 1.0,
            'include' => ['http' => ['*'], 'console' => ['*']],
            'exclude' => ['http' => [], 'console' => []],
        ], (array) $this->options['perfbase']));

        $services = $container->services();
        // FrameworkBundle leaves its clock out while symfony/clock is only a dev
        // requirement, as it is here; an application with the Scheduler has it.
        if ($this->options['scheduler'] ?? false) {
            $services->set('clock', 'Symfony\\Component\\Clock\\Clock');
        }
        // The test's own client, as the application's: it wins over FrameworkBundle's.
        if ($this->options['mock'] ?? false) {
            $services->set('http_client', HttpClientInterface::class)->factory([self::class, 'client'])->public();
        }
        $services->set('logger', CollectingLogger::class)->public();
        $services->set(PerfbaseClientProvider::class, TestPerfbaseClientProvider::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
