<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * In-memory stand-in for the native extension: like the real one, it keeps
 * every call and attribute until reset() is called.
 */
class BufferingExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public ?string $failingAttribute = null;
    public bool $failingStart = false;

    /** Stands for a function the profiler saw being called. */
    public function record(string $function): void
    {
        $this->calls[] = $function;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        if ($this->failingStart) {
            $this->record('halfStarted');
            throw new \RuntimeException('start failed');
        }
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '0.1.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($key === $this->failingAttribute) {
            throw new \RuntimeException('attribute refused');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}
