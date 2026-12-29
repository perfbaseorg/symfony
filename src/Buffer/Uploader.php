<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * One POST of a bulk body: with Symfony's HttpClient when the app has it, with
 * ext-curl (which perfbase/php-sdk requires) when not.
 */
class Uploader
{
    /** @var mixed The app's `http_client` service, if it has one */
    private $client;

    /**
     * @param mixed $client
     */
    public function __construct($client = null)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, string> $headers
     * @param resource $body
     * @return array{0: int, 1: string}|null Status and body, or null when there was no answer
     */
    public function post(
        string $url,
        array $headers,
        $body,
        int $length,
        int $connectTimeout,
        int $timeout,
        ?string $proxy
    ): ?array {
        $headers['Content-Length'] = (string) $length;

        try {
            if (class_exists(HttpClient::class) || $this->client instanceof HttpClientInterface) {
                return $this->withHttpClient($url, $headers, $body, $connectTimeout, $timeout, $proxy);
            }

            return $this->withCurl($url, $headers, $body, $length, $connectTimeout, $timeout, $proxy);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @param array<string, string> $headers
     * @param resource $body
     * @return array{0: int, 1: string}
     */
    private function withHttpClient(
        string $url,
        array $headers,
        $body,
        int $connectTimeout,
        int $timeout,
        ?string $proxy
    ): array {
        $client = $this->client instanceof HttpClientInterface ? $this->client : HttpClient::create();

        $options = [
            'headers' => $headers,
            'body' => $body,
            'max_redirects' => 0,
            'timeout' => $timeout,
            'max_duration' => $timeout,
        ];
        if ($proxy !== null) {
            $options['proxy'] = $proxy;
        }
        // Older releases cannot limit connecting alone, and refuse the curl option
        // for it; there the limit of the whole upload is the only one.
        if (array_key_exists('max_connect_duration', HttpClientInterface::OPTIONS_DEFAULTS)) {
            $options['max_connect_duration'] = $connectTimeout;
        }

        $response = $client->request('POST', $url, $options);

        return [$response->getStatusCode(), $response->getContent(false)];
    }

    /**
     * @param array<string, string> $headers
     * @param resource $body
     * @return array{0: int, 1: string}|null
     */
    protected function withCurl(
        string $url,
        array $headers,
        $body,
        int $length,
        int $connectTimeout,
        int $timeout,
        ?string $proxy
    ): ?array {
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            return null;
        }

        curl_setopt_array($curl, [
            // An upload reads from the stream; the method stays POST.
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILE => $body,
            CURLOPT_INFILESIZE => $length,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        if ($proxy !== null) {
            curl_setopt($curl, CURLOPT_PROXY, $proxy);
        }

        $answer = curl_exec($curl);

        return is_string($answer) ? [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer] : null;
    }
}
