<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

/**
 * One file per trace: a JSON header line, then the payload.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 */
class FileBuffer extends TraceBuffer
{
    private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

    private string $directory;

    public function __construct(Sending $sending, string $directory)
    {
        parent::__construct($sending);
        $this->directory = $directory;
    }

    protected function scope(): string
    {
        // Each server has its own files, while the cache may be shared.
        return gethostname() . '|' . $this->directory;
    }

    protected function write(array $header, string $payload): void
    {
        $this->createDirectory();

        $line = json_encode($header + ['s' => strlen($payload)]) . "\n";
        $temporary = $this->directory . '/' . $header['id'] . '.tmp';
        $name = number_format(microtime(true), 6, '', '') . '-' . $header['id'] . '.trace';

        try {
            $handle = @fopen($temporary, 'xb');
            if ($handle === false) {
                throw new BufferException('Cannot write to the trace folder');
            }
            @chmod($temporary, 0600);
            // In two parts, so that the payload is not copied.
            $written = @fwrite($handle, $line) === strlen($line)
                && @fwrite($handle, $payload) === strlen($payload);
            $written = @fclose($handle) && $written;

            if (!$written || !@rename($temporary, $this->directory . '/' . $name)) {
                throw new BufferException('Cannot write to the trace folder');
            }
        } finally {
            // Still there only if something above failed.
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach (array_keys($this->files()) as $path) {
            // Another run may have taken it in the meantime.
            $bytes += (int) @filesize($path);
        }

        return $bytes;
    }

    public function newest(): ?string
    {
        $path = array_key_last($this->files());
        $content = $path === null ? false : @file_get_contents($path);
        $header = $content === false ? false : strpos($content, "\n");

        return $content === false || $header === false ? null : (string) substr($content, $header + 1);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $traces = [];
        $damaged = 0;
        $bytes = self::BODY_BYTES;
        $claimed = 0;

        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token || $file['until'] > $now) {
                continue;
            }

            // The file's size, a little more than its payload's.
            $bytes += self::bytesInRequest((int) @filesize($path));
            if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
                break;
            }

            $mine = $this->directory . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
            if (!@rename($path, $mine)) {
                continue;
            }
            $claimed++;

            $handle = @fopen($mine, 'rb');
            if ($handle === false) {
                continue; // Unreadable is not damaged: leave it.
            }

            // Read in two parts, so that the payload is in memory once.
            $header = json_decode((string) fgets($handle, 1024), true);
            $payload = (string) stream_get_contents($handle);
            fclose($handle);

            if (
                !is_array($header)
                || !self::validHeader($header['id'] ?? null, $header['w'] ?? null, $header['v'] ?? null, $header['t'] ?? null)
                || $payload === ''
                || ($header['s'] ?? null) !== strlen($payload)
            ) {
                @unlink($mine);
                $damaged++;
                continue;
            }

            $traces[] = ['key' => $mine, 'payload' => $payload] + $header;
        }

        return $claimed === 0 ? null : ['traces' => $traces, 'damaged' => $damaged];
    }

    public function release(string $token): void
    {
        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token) {
                @rename($path, $this->directory . '/' . $file['name']);
            }
        }
    }

    public function delete(array $keys): void
    {
        foreach ($keys as $key) {
            @unlink((string) $key);
        }
    }

    public function expire(int $before): int
    {
        $expired = 0;
        foreach ($this->files() as $path => $file) {
            if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
                $expired++;
            }
        }

        // Left behind by a process that was killed while writing.
        foreach ($this->temporaryFiles() as $path) {
            if ((int) @filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }

        return $expired;
    }

    public function clear(): int
    {
        $cleared = 0;
        foreach (array_keys($this->files()) as $path) {
            $cleared += @unlink($path) ? 1 : 0;
        }
        foreach ($this->temporaryFiles() as $path) {
            @unlink($path);
        }

        return $cleared;
    }

    private function createDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        // Another request may create it at the same moment.
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new BufferException('Cannot create the trace folder');
        }

        @chmod($this->directory, 0700);
        @file_put_contents($this->directory . '/.gitignore', "*\n");
    }

    /**
     * Waiting traces, oldest first, keyed by path.
     *
     * @return array<string, array{name: string, time: int, until: int, token: string}>
     */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $names = @scandir($this->directory);
        if ($names === false) {
            throw new BufferException('Cannot read the trace folder. Run perfbase:sync as the user of your app.');
        }

        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $files[$this->directory . '/' . $name] = [
                    'name' => $match[1],
                    'time' => (int) substr($match[2], 0, -6),
                    'until' => (int) ($match[3] ?? 0),
                    'token' => $match[4] ?? '',
                ];
            }
        }

        return $files;
    }

    /** @return array<int, string> */
    private function temporaryFiles(): array
    {
        $paths = [];
        foreach (is_dir($this->directory) ? (@scandir($this->directory) ?: []) : [] as $name) {
            if (substr($name, -4) === '.tmp') {
                $paths[] = $this->directory . '/' . $name;
            }
        }

        return $paths;
    }
}
