<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Answers with the scripted results in order, then 202. A scripted throwable
 * is thrown.
 */
class ScriptedHttpClient implements HttpClientInterface
{
    /** @var array<int, array{calls: array<int, string>, attributes: array<string, string>}> */
    public array $traces = [];

    /** @var array<int, SubmitResult|\Throwable> */
    private array $script;

    /**
     * @param array<int, SubmitResult|\Throwable> $script
     */
    public function __construct(array $script = [])
    {
        $this->script = $script;
    }

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->traces[] = json_decode($options['body'], true);
        $next = array_shift($this->script);

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next ?? SubmitResult::success(202);
    }
}
