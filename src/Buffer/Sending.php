<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

use Closure;
use Perfbase\SDK\Config;
use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Psr\Cache\CacheItemPoolInterface;
use Throwable;

/**
 * The `perfbase.sending` settings and what follows from them.
 *
 * The services are given as closures, so that in `sync` mode none of them is
 * created.
 */
class Sending
{
    public const SYNC = 'sync';
    public const DATABASE = 'database';
    public const FILE = 'file';

    /** @var array<string, mixed> */
    private array $config;

    private bool $debug;
    private bool $logErrors;
    private ?Closure $logger;
    private ?Closure $cache;
    private ?Closure $connection;
    private ?Closure $httpClient;
    private ?ExtensionInterface $extension;

    /** @var array<string, int> */
    private static array $reportedAt = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        array $config,
        bool $debug = false,
        bool $logErrors = true,
        ?Closure $logger = null,
        ?Closure $cache = null,
        ?Closure $connection = null,
        ?Closure $httpClient = null,
        ?ExtensionInterface $extension = null
    ) {
        $this->config = $config;
        $this->debug = $debug;
        $this->logErrors = $logErrors;
        $this->logger = $logger;
        $this->cache = $cache;
        $this->connection = $connection;
        $this->httpClient = $httpClient;
        $this->extension = $extension;
    }

    /**
     * The configured mode, `sync` for anything unknown.
     */
    public function mode(): string
    {
        $mode = $this->setting('mode');

        return $mode === self::DATABASE || $mode === self::FILE ? $mode : self::SYNC;
    }

    /**
     * The store of the configured mode, or null when traces are sent at once.
     */
    public function buffer(): ?TraceBuffer
    {
        $mode = $this->mode();

        if ($mode === self::SYNC) {
            $configured = $this->setting('mode');
            if ($configured !== null && $configured !== '' && $configured !== self::SYNC) {
                $this->misconfigured('unknown perfbase.sending.mode, using sync. Use sync, database or file.');
            }

            return null;
        }

        if ($mode === self::FILE) {
            $path = $this->setting('path', 'file') ?: $this->setting('default_path', 'file');
            // A relative path would be inside the web folder for a web request.
            if (!is_string($path) || preg_match('~^([/\\\\]|[A-Za-z]:|[a-z]+://)~', $path) !== 1) {
                $this->misconfigured('perfbase.sending.file.path must be an absolute path, using sync.');

                return null;
            }

            return new FileBuffer($this, rtrim($path, '/\\'));
        }

        try {
            $connection = $this->connection === null ? null : ($this->connection)();
        } catch (Throwable $e) {
            $this->misconfigured(sprintf('the database connection failed (%s), using sync.', get_class($e)));

            return null;
        }

        if (!$connection instanceof \Doctrine\DBAL\Connection) {
            $this->misconfigured('perfbase.sending.mode "database" needs a Doctrine DBAL connection, using sync.');

            return null;
        }

        $table = $this->table();
        if ($table === null) {
            $this->misconfigured('perfbase.sending.database.table must be a table name, using sync.');

            return null;
        }

        return new DatabaseBuffer($this, $connection, $table);
    }

    /**
     * The table of the mode `database`, or null when the setting is no table name.
     */
    public function table(): ?string
    {
        $table = $this->setting('table', 'database') ?? '';

        if ($table === '') {
            return 'perfbase_traces';
        }

        return self::isTableName($table) ? $table : null;
    }

    /**
     * It goes into SQL as it is.
     *
     * @internal
     * @param mixed $table
     * @phpstan-assert-if-true string $table
     */
    public static function isTableName($table): bool
    {
        return is_string($table) && preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/D', $table) === 1;
    }

    /**
     * Take the finished trace from the extension and keep it for perfbase:sync.
     * The extension is empty afterwards, whatever happens.
     */
    public function record(TraceBuffer $buffer, Perfbase $client): void
    {
        $trace = $this->take($client);

        $buffer->store($trace['payload'], $trace['version'], $trace['wire']);
    }

    /**
     * Take the finished trace from the extension, which is empty afterwards,
     * whatever happens.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    public function take(Perfbase $client): array
    {
        $extension = $this->extension ?? new PerfbaseExtension();

        try {
            // As submitTrace() does, so that both ways record the same.
            $client->setAttribute('feature_flags', (string) $extension->getFlags());
            $payload = $client->getTraceData();
            $version = $extension->getVersion();
            $wireVersion = $extension->getWireVersion();
        } finally {
            $client->reset();
        }

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new PerfbaseException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Minutes between two runs of the schedule, 0 to leave it to the developer.
     */
    public function everyMinutes(): int
    {
        $every = $this->setting('every_minutes') ?? '';

        if ($every === '') {
            return 1;
        }

        if (!is_numeric($every)) {
            $this->misconfigured('perfbase.sending.every_minutes must be a number, using 1.');

            return 1;
        }

        return $every > 0 ? (int) ceil((float) $every) : 0;
    }

    public function maxBytes(): int
    {
        return (int) ($this->positive('max_megabytes', 100) * 1048576);
    }

    public function maxAgeSeconds(): int
    {
        return (int) ($this->positive('max_age_hours', 24) * 3600);
    }

    public function sdkConfig(): Config
    {
        return PerfbaseClientProvider::sdkConfig($this->config);
    }

    public function uploader(): Uploader
    {
        $client = $this->httpClient === null ? null : ($this->httpClient)();

        return new Uploader($client);
    }

    public function debug(): bool
    {
        return $this->debug;
    }

    public function cache(): ?CacheItemPoolInterface
    {
        try {
            $pool = $this->cache === null ? null : ($this->cache)();
        } catch (Throwable $e) {
            return null;
        }

        return $pool instanceof CacheItemPoolInterface ? $pool : null;
    }

    public function log(string $message): void
    {
        if (!$this->logErrors) {
            return;
        }

        try {
            $logger = $this->logger === null ? null : ($this->logger)();
            if ($logger instanceof \Psr\Log\LoggerInterface) {
                $logger->warning('Perfbase: ' . $message);

                return;
            }
        } catch (Throwable $e) {
            // The PHP error log is left.
        }

        error_log('Perfbase: ' . $message);
    }

    /** Log a message at most once an hour. */
    public function logOnce(string $key, string $message): void
    {
        $last = self::$reportedAt[$key] ?? 0;
        if (time() - $last < 3600) {
            return;
        }
        self::$reportedAt[$key] = time();

        try {
            $pool = $this->cache();
            if ($pool !== null) {
                $item = $pool->getItem('perfbase.logged.' . $key);
                if ($item->isHit()) {
                    return;
                }
                $pool->save($item->set(true)->expiresAfter(3600));
            }
        } catch (Throwable $e) {
            // Without the cache: once per process.
        }

        $this->log($message);
    }

    private function misconfigured(string $message): void
    {
        if ($this->debug) {
            throw new PerfbaseException($message);
        }

        $this->logOnce(md5($message), $message);
    }

    private function positive(string $key, int $default): float
    {
        $value = $this->setting($key) ?? '';

        if (is_numeric($value) && $value > 0) {
            return (float) $value;
        }

        // Empty is an environment variable without a value.
        if ($value !== '') {
            $this->misconfigured(sprintf('perfbase.sending.%s must be a number above 0, using %d.', $key, $default));
        }

        return (float) $default;
    }

    /**
     * @return mixed
     */
    private function setting(string $key, ?string $group = null)
    {
        $settings = $this->config['sending'] ?? [];
        if ($group !== null) {
            $settings = is_array($settings) ? ($settings[$group] ?? []) : [];
        }

        return is_array($settings) ? ($settings[$key] ?? null) : null;
    }
}
