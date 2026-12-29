<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Perfbase\SDK\Config;
use Perfbase\SDK\Exception\PerfbaseInvalidConfigException;
use RuntimeException;
use Throwable;

/**
 * One run of perfbase:sync: sends what is waiting, oldest first.
 */
class Sender
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    private Sending $sending;

    private ?string $error = null;
    private int $sent = 0;

    public function __construct(Sending $sending)
    {
        $this->sending = $sending;
    }

    /**
     * @return bool False when sending failed; the traces are then kept
     */
    public function run(TraceBuffer $buffer): bool
    {
        $this->error = null;
        $this->sent = 0;

        try {
            $this->send($buffer, $this->sending->sdkConfig());
        } catch (PerfbaseInvalidConfigException $e) {
            $this->failed($e->getMessage() . '. The traces are kept.');
        } catch (BufferException $e) {
            $this->failed($e->getMessage());
        } catch (TableNotFoundException $e) {
            $this->failed('the table is missing, run perfbase:setup or your migrations.');
        } catch (Throwable $e) {
            $this->failed(sprintf('sending failed (%s), the traces are kept.', get_class($e)));
        }

        return $this->error === null;
    }

    public function sent(): int
    {
        return $this->sent;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    private function send(TraceBuffer $buffer, Config $config): void
    {
        $started = time();
        $token = bin2hex(random_bytes(16));

        $expired = $buffer->expire(time() - $this->sending->maxAgeSeconds());
        if ($expired > 0) {
            $this->sending->log(sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    $this->sending->log(sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces !== [] && !$this->sendBatch($buffer, $config, $traces)) {
                    return;
                }
            }
        } finally {
            // What was not accepted waits for the next run.
            $buffer->release($token);
            $buffer->renewCachedBytes();
        }
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return bool False when the run has to stop
     */
    private function sendBatch(TraceBuffer $buffer, Config $config, array &$traces): bool
    {
        $body = $this->body($traces);
        $stat = fstat($body);
        $length = $stat === false ? 0 : (int) $stat['size'];

        // The configured timeout is made for one trace: here it bounds the connecting only.
        $response = $this->sending->uploader()->post(
            rtrim($config->getApiUrl(), '/') . '/v1/submit',
            [
                'Authorization' => 'Bearer ' . $config->getApiKey(),
                'Content-Type' => 'application/vnd.perfbase.batch',
            ],
            $body,
            $length,
            $config->getTimeout(),
            self::UPLOAD_SECONDS,
            $config->getProxy()
        );

        if ($response === null) {
            $this->failed('no answer from the ingest, the traces are kept.');

            return false;
        }

        [$code, $content] = $response;
        $decoded = $code === 200 ? json_decode($content, true) : null;
        $results = is_array($decoded) ? ($decoded['results'] ?? null) : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($code === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if (!is_array($results)) {
            $this->failed(sprintf('the ingest answered %d, the traces are kept.', $code));

            return false;
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $status = $statuses[$trace['id']] ?? null;

            if ($status === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($status, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                $this->sending->log(sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $status));
            }
        }

        $buffer->delete(array_merge($accepted, $refused));
        $this->sent += count($accepted);

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            $this->failed('the ingest took no trace, they are kept.');

            return false;
        }

        return true;
    }

    /**
     * The request body, in a stream that goes to disk beyond 2 MB. Each payload
     * is let go once written, so it is never held twice.
     *
     * @param array<int, array<string, mixed>> $traces
     * @return resource
     */
    private function body(array &$traces)
    {
        $body = fopen('php://temp', 'w+b');
        if ($body === false) {
            throw new RuntimeException('No room to build the request');
        }
        $write = static function (string $bytes) use ($body): void {
            if (@fwrite($body, $bytes) !== strlen($bytes)) {
                throw new BufferException('No room to build the request, the traces are kept.');
            }
        };

        $write('PBB1');
        foreach ($traces as $i => $trace) {
            $header = (string) json_encode([
                'id' => $trace['id'],
                'w' => $trace['w'],
                'v' => $trace['v'],
                't' => $trace['t'],
            ]);
            $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
            $write($trace['payload']);
            unset($traces[$i]['payload'], $trace);
        }
        rewind($body);

        return $body;
    }

    private function failed(string $message): void
    {
        $this->error = $message;
        $this->sending->log($message);
    }
}
