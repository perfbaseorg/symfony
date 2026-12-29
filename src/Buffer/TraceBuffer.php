<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

use Closure;
use Throwable;

/**
 * Finished traces that wait for `perfbase:sync`.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** Around each payload: two lengths, and a header of 1024 bytes at most. */
    private const FRAME_BYTES = 1032;

    protected Sending $sending;

    public function __construct(Sending $sending)
    {
        $this->sending = $sending;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            $this->isolated(function () use ($payload, $extensionVersion, $wireVersion): void {
                if ($this->cachedBytes() + strlen($payload) > $this->sending->maxBytes()) {
                    $this->sending->logOnce(
                        'full.' . md5($this->scope()),
                        'the trace buffer is full, new traces are dropped. Is perfbase:sync running?'
                    );

                    return;
                }

                $this->write([
                    'id' => self::uuid(),
                    'w' => $wireVersion,
                    'v' => $extensionVersion,
                    't' => gmdate('Y-m-d\TH:i:s\Z'),
                ], $payload);
            });
        } catch (Throwable $e) {
            if ($this->sending->debug()) {
                throw $e;
            }

            $this->sending->log(sprintf('a trace could not be stored (%s).', self::reason($e)));
        }
    }

    /** What may be said about a failure: a database error, for one, quotes the whole trace. */
    public static function reason(Throwable $e): string
    {
        return $e instanceof BufferException ? $e->getMessage() : get_class($e);
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewCachedBytes(): void
    {
        try {
            $pool = $this->sending->cache();
            if ($pool !== null) {
                $pool->save($pool->getItem($this->bytesKey())->set($this->bytes())->expiresAfter(10));
            }
        } catch (Throwable $e) {
            // The cache only saves time.
        }
    }

    /** Run the storing of a trace so that its failure stays its own. */
    protected function isolated(Closure $store): void
    {
        $store();
    }

    /** What a trace adds to the body of a request, at most. */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    /**
     * Whether a stored header can go into a request. A request with a broken
     * one would be refused as a whole, again at every run.
     *
     * @param mixed $id
     * @param mixed $wireVersion
     * @param mixed $version
     * @param mixed $createdAt
     */
    protected static function validHeader($id, $wireVersion, $version, $createdAt): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/D', $id) === 1
            && is_int($wireVersion) && $wireVersion > 0 && $wireVersion <= 65535
            && is_string($version) && preg_match('/^[\x20-\x7e]{1,64}$/D', $version) === 1
            && is_string($createdAt) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $createdAt) === 1;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function cachedBytes(): int
    {
        try {
            $pool = $this->sending->cache();
            if ($pool !== null) {
                $item = $pool->getItem($this->bytesKey());
                if ($item->isHit()) {
                    return (int) $item->get();
                }
                $bytes = $this->bytes();
                $pool->save($item->set($bytes)->expiresAfter(10));

                return $bytes;
            }
        } catch (Throwable $e) {
            // Add up without the cache.
        }

        return $this->bytes();
    }

    private function bytesKey(): string
    {
        return 'perfbase.bytes.' . md5($this->scope());
    }

    /** What the total size belongs to, so that two stores never share it. */
    abstract protected function scope(): string;

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /** The payload of the trace that came last, left where it is. */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /** Free again whatever is still claimed with this token. */
    abstract public function release(string $token): void;

    /** @param array<int, int|string> $keys */
    abstract public function delete(array $keys): void;

    /** Delete unclaimed traces older than the given time, return how many. */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
