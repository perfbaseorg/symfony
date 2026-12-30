<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Profiling;

use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;

abstract class AbstractProfiler
{
    protected PerfbaseClientProvider $clientProvider;
    protected PerfbaseErrorHandler $errorHandler;

    /** @var array<string, mixed> */
    protected array $config;

    /** @var array<string, string> */
    protected array $attributes = [];

    protected string $environment;
    protected string $appVersion;
    protected string $spanName;

    private ?Perfbase $client = null;
    private bool $started = false;
    private ?Sending $sending = null;

    /**
     * Span names currently owned by a profiling lifecycle, per process,
     * mapped to the client that started them.
     *
     * The extension holds one trace per process: submitting or resetting
     * clears everything in it. So while a lifecycle owns a span, a nested one
     * on the same client (a command running another command, or one run
     * inside a request) does not start, and its calls stay in the outer trace.
     * @var array<string, Perfbase>
     */
    private static array $spanOwners = [];

    /** @var array<int, string>|null The traces of capture() while it runs. */
    private static ?array $captured = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        string $spanName,
        PerfbaseClientProvider $clientProvider,
        PerfbaseErrorHandler $errorHandler,
        array $config,
        string $environment,
        string $appVersion
    ) {
        $this->spanName = $spanName;
        $this->clientProvider = $clientProvider;
        $this->errorHandler = $errorHandler;
        $this->config = $config;
        $this->environment = $environment;
        $this->appVersion = $appVersion;
    }

    /**
     * The `perfbase.sending` settings; without them traces are sent at once.
     */
    public function setSending(?Sending $sending): void
    {
        $this->sending = $sending;
    }

    public function startProfiling(): void
    {
        if ($this->started) {
            return;
        }

        $spanOpened = false;

        try {
            $this->client = $this->clientProvider->getClient();
            if ($this->client === null) {
                return;
            }

            if (in_array($this->client, self::$spanOwners, true)) {
                return;
            }

            if ((self::$captured === null && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
                return;
            }

            if (!$this->client->isExtensionAvailable()) {
                return;
            }

            $spanOpened = true;
            $this->client->startTraceSpan($this->spanName);
            self::$spanOwners[$this->spanName] = $this->client;
            $this->setDefaultAttributes();
            $this->started = true;
        } catch (\Throwable $throwable) {
            $this->started = false;
            if ($spanOpened) {
                $this->discardTrace();
            }
            $this->errorHandler->handle($throwable, 'start_profiling');
        }
    }

    /**
     * Gives up the span and clears whatever the extension still holds, so that
     * nothing of this trace ends up in the next one.
     */
    private function discardTrace(bool $reset = true): void
    {
        if ($this->client === null) {
            return;
        }

        if (isset(self::$spanOwners[$this->spanName]) && self::$spanOwners[$this->spanName] === $this->client) {
            unset(self::$spanOwners[$this->spanName]);
        }

        if (!$reset) {
            return;
        }

        try {
            $this->client->reset();
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'reset_trace');
        }
    }

    public function stopProfiling(): void
    {
        if (!$this->started || $this->client === null) {
            return;
        }

        $alreadyReset = false;

        try {
            foreach ($this->attributes as $key => $value) {
                $this->client->setAttribute($key, $value);
            }

            if (!$this->client->stopTraceSpan($this->spanName)) {
                return;
            }

            if (!$this->shouldSubmitTrace()) {
                return;
            }

            if (self::$captured !== null) {
                // take() leaves the extension empty, whatever happens.
                $alreadyReset = true;
                self::$captured[] = ($this->sending ?? new Sending([]))->take($this->client)['payload'];

                return;
            }

            $sending = $this->sending;
            $buffer = $sending === null ? null : $sending->buffer();
            if ($sending !== null && $buffer !== null) {
                // record() leaves the extension empty, whatever happens.
                $alreadyReset = true;
                $sending->record($buffer, $this->client);

                return;
            }

            $result = $this->client->submitTrace();
            // The SDK resets after a successful upload and keeps the trace otherwise.
            $alreadyReset = $result->isSuccess();

            if (!$result->isSuccess()) {
                $this->errorHandler->handle(
                    new \RuntimeException(sprintf(
                        'Trace submission failed (%s): %s',
                        $result->getStatus(),
                        $result->getMessage()
                    )),
                    'submit_trace'
                );
            }
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'stop_profiling');
        } finally {
            $this->started = false;
            $this->discardTrace(!$alreadyReset);
        }
    }

    /**
     * Run something and return its traces instead of sending them. Nothing is
     * left out by the sample rate.
     *
     * @internal
     * @return array<int, string>
     */
    public static function capture(callable $run): array
    {
        self::$captured = [];

        try {
            $run();

            return self::$captured ?? [];
        } finally {
            self::$captured = null;
        }
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    public function setException(\Throwable $throwable): void
    {
        // The class only: a message can hold personal data or secrets. The name
        // of an anonymous class goes on with a NUL byte and a file path.
        $this->setAttribute('exception', explode("\0", get_class($throwable))[0]);
    }

    public function setExitCode(int $exitCode): void
    {
        $this->setAttribute('exit_code', (string) $exitCode);
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    /**
     * Entries from environment variables can be empty: when none is left, the
     * default counts. A list that is empty in the configuration stays empty.
     *
     * @param mixed $filters
     * @param array<string> $default
     * @return array<string>
     */
    protected function normalizeFilters($filters, array $default = []): array
    {
        if (!is_array($filters)) {
            return [];
        }

        $normalized = array_values(array_filter($filters, static function ($filter): bool {
            return is_string($filter) && $filter !== '';
        }));

        return $normalized === [] && $filters !== [] ? $default : $normalized;
    }

    protected function setDefaultAttributes(): void
    {
        $this->setAttributes([
            'hostname' => gethostname() ?: '',
            'environment' => $this->environment,
            'app_version' => $this->appVersion,
            'php_version' => phpversion() ?: '',
        ]);
    }

    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config['sample_rate'] ?? 0.1;

        // An environment variable that is empty.
        if ($sampleRate === '') {
            $sampleRate = 0.1;
        }

        if (!is_numeric($sampleRate)) {
            throw new \RuntimeException('Configured perfbase sample_rate must be numeric.');
        }

        $sampleRate = (float) $sampleRate;

        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \RuntimeException('Configured perfbase sample_rate must be between 0.0 and 1.0.');
        }

        if ($sampleRate === 1.0) {
            return true;
        }

        if ($sampleRate === 0.0) {
            return false;
        }

        return (mt_rand() / mt_getrandmax()) <= $sampleRate;
    }

    abstract protected function shouldProfile(): bool;

    protected function shouldSubmitTrace(): bool
    {
        return true;
    }
}
