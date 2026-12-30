<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Unit\Lifecycle;

use Perfbase\Symfony\Lifecycle\HttpRequestLifecycle;
use Perfbase\Symfony\Support\PerfbaseClientProvider;
use Perfbase\Symfony\Support\PerfbaseErrorHandler;
use Perfbase\Symfony\Tests\Fixtures\RecordingPerfbaseClient;
use Perfbase\Symfony\Tests\Fixtures\TestUser;
use Perfbase\Symfony\Tests\Fixtures\TestUserWithoutId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

class HttpRequestLifecycleTest extends TestCase
{
    public function test_http_url_keeps_operation_parameters_and_redacts_credentials(): void
    {
        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('https://example.com/ajax.php?method=example&api_key=abc&page=2', 'GET'),
            null,
            null,
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $this->config(),
            'test',
            '1.2.3',
            null
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        // Symfony normalises the query string (parameters sorted by name).
        self::assertSame(
            'https://example.com/ajax.php?api_key=REDACTED&method=example&page=2',
            $client->attributes['http_url']
        );
    }

    public function test_start_and_stop_profile_http_request(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('https://example.com/articles/42?token=secret', 'GET'),
            '/articles/{id}',
            'app_article',
            'App\\Controller\\ArticleController::show',
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $this->config(),
            'test',
            '1.2.3',
            $this->makeTokenStorage(new InMemoryUser('user-123', 'password'))
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponseStatusCode(201);
        $lifecycle->stopProfiling();

        self::assertSame(['http'], $client->startedSpans);
        self::assertSame(['http'], $client->stoppedSpans);
        self::assertSame(1, $client->submitCalls);
        self::assertSame('GET /articles/{id}', $client->attributes['action']);
        self::assertSame('https://example.com/articles/42?token=REDACTED', $client->attributes['http_url']);
        self::assertSame('201', $client->attributes['http_status_code']);
        self::assertSame('user-123', $client->attributes['user_id']);
        self::assertSame('http', $client->attributes['source']);
    }

    /**
     * @return array<string, array{UserInterface, string|null}>
     */
    public static function users(): array
    {
        $id = static function (string $value): object {
            return new class ($value) {
                private string $value;

                public function __construct(string $value)
                {
                    $this->value = $value;
                }

                public function __toString(): string
                {
                    return $this->value;
                }
            };
        };

        return [
            'a number' => [new TestUser(42), '42'],
            'the number 0' => [new TestUser(0), '0'],
            'text' => [new TestUser('customer-7'), 'customer-7'],
            'a UUID object' => [
                new TestUser($id('0190d5f1-7c1e-7e10-8f8a-2f6f0f8f1b11')),
                '0190d5f1-7c1e-7e10-8f8a-2f6f0f8f1b11',
            ],
            'an id beats a login name' => [new TestUser(42, 'jane'), '42'],
            'no id yet' => [new TestUser(null, 'jane'), 'jane'],
            'an empty id' => [new TestUser('', 'jane'), 'jane'],
            'an id that is a list' => [new TestUser([1], 'jane'), 'jane'],
            'no id and an e-mail address' => [new TestUser(null), null],
            'an e-mail address as id' => [new TestUser('jane@example.com'), null],
            'an e-mail address in an object' => [new TestUser($id('jane@example.com')), null],
            'an e-mail address without a dot' => [new TestUser(null, 'jane@localhost'), null],
            'getId() fails' => [new TestUser(new \LogicException('no id')), null],
            'getId() fails, with a login name' => [new TestUser(new \LogicException('no id'), 'jane'), 'jane'],
            'without getId()' => [new InMemoryUser('jane', null), 'jane'],
            'without getId(), an e-mail address' => [new InMemoryUser('jane@example.com', null), null],
        ];
    }

    /**
     * @dataProvider users
     */
    public function test_user_id_is_an_id_and_never_an_email_address(UserInterface $user, ?string $expected): void
    {
        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('/articles/42', 'GET'),
            '/articles/{id}',
            'app_article',
            null,
            $this->makeProvider($client),
            // Nothing may be thrown in debug mode either.
            new PerfbaseErrorHandler(true, true),
            $this->config(),
            'test',
            '1.2.3',
            $this->makeTokenStorage($user)
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        self::assertSame(1, $client->submitCalls);
        self::assertSame($expected, $client->attributes['user_id'] ?? null);
        self::assertStringNotContainsString('jane@', implode(' ', $client->attributes));
    }

    public function test_a_get_id_that_is_not_public_is_not_called(): void
    {
        $user = new class ('jane') extends TestUserWithoutId {
            /** @param array<mixed> $arguments */
            public function __call(string $name, array $arguments): string
            {
                return 'from __call';
            }

            protected function getId(): int
            {
                return 42;
            }
        };
        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('/articles/42', 'GET'),
            null,
            null,
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(true, true),
            $this->config(),
            'test',
            '1.2.3',
            $this->makeTokenStorage($user)
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        self::assertSame('jane', $client->attributes['user_id']);
    }

    public function test_empty_filters_from_the_environment_give_the_default(): void
    {
        $client = new RecordingPerfbaseClient();
        $config = $this->config();
        $config['include']['http'] = [''];

        $lifecycle = new HttpRequestLifecycle(
            Request::create('/articles/42', 'GET'),
            null,
            null,
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $config,
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        self::assertSame(1, $client->submitCalls);
    }

    public function test_excluded_http_request_is_not_profiled(): void
    {
        $client = new RecordingPerfbaseClient();
        $config = $this->config();
        $config['exclude']['http'] = ['/admin*'];

        $lifecycle = new HttpRequestLifecycle(
            Request::create('/admin/users', 'GET'),
            null,
            null,
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $config,
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        self::assertSame([], $client->startedSpans);
        self::assertSame(0, $client->submitCalls);
    }

    public function test_disabled_http_profiling_is_not_started(): void
    {
        $client = new RecordingPerfbaseClient();
        $config = $this->config();
        $config['enabled'] = false;

        $lifecycle = new HttpRequestLifecycle(
            Request::create('/articles/42', 'GET'),
            '/articles/{id}',
            'app_article',
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $config,
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();

        self::assertFalse($lifecycle->hasStarted());
        self::assertSame([], $client->startedSpans);
    }

    public function test_exception_attribute_is_submitted(): void
    {
        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('/articles/42', 'GET'),
            '/articles/{id}',
            'app_article',
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $this->config(),
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();
        $lifecycle->setException(new \RuntimeException('boom'));
        $lifecycle->stopProfiling();

        self::assertSame(\RuntimeException::class, $client->attributes['exception']);
    }

    public function test_disallowed_http_status_code_is_not_submitted_by_default(): void
    {
        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('/missing', 'GET'),
            '/missing',
            'app_missing',
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $this->config(),
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponseStatusCode(404);
        $lifecycle->stopProfiling();

        self::assertSame(['http'], $client->startedSpans);
        self::assertSame(['http'], $client->stoppedSpans);
        self::assertSame('404', $client->attributes['http_status_code']);
        self::assertSame(0, $client->submitCalls);
        self::assertSame(1, $client->resetCalls);
    }

    public function test_custom_allowed_http_status_code_is_submitted(): void
    {
        $client = new RecordingPerfbaseClient();
        $config = $this->config();
        $config['profile_http_status_codes'] = [200, 404];

        $lifecycle = new HttpRequestLifecycle(
            Request::create('/missing', 'GET'),
            '/missing',
            'app_missing',
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $config,
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponseStatusCode(404);
        $lifecycle->stopProfiling();

        self::assertSame(1, $client->submitCalls);
        self::assertSame(0, $client->resetCalls);
    }

    public function test_server_error_status_code_is_submitted_by_default(): void
    {
        $client = new RecordingPerfbaseClient();
        $lifecycle = new HttpRequestLifecycle(
            Request::create('/explode', 'GET'),
            '/explode',
            'app_explode',
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $this->config(),
            'test',
            '1.2.3'
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponseStatusCode(500);
        $lifecycle->stopProfiling();

        self::assertSame(1, $client->submitCalls);
        self::assertSame(0, $client->resetCalls);
        self::assertSame('500', $client->attributes['http_status_code']);
    }

    public function test_string_token_user_does_not_break_trace_submission(): void
    {
        $returnType = (new \ReflectionMethod(TokenInterface::class, 'getUser'))->getReturnType();
        if ($returnType instanceof \ReflectionNamedType && $returnType->getName() === \Symfony\Component\Security\Core\User\UserInterface::class) {
            $this->markTestSkipped('Installed Symfony version does not allow string token users.');
        }

        $client = new RecordingPerfbaseClient();
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn('anon.');

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);

        $lifecycle = new HttpRequestLifecycle(
            Request::create('/articles/42', 'GET'),
            '/articles/{id}',
            'app_article',
            null,
            $this->makeProvider($client),
            new PerfbaseErrorHandler(false, false),
            $this->config(),
            'test',
            '1.2.3',
            $tokenStorage
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        self::assertFalse($lifecycle->hasStarted());
        self::assertSame(['http'], $client->startedSpans);
        self::assertSame(['http'], $client->stoppedSpans);
        self::assertSame(1, $client->submitCalls);
        self::assertArrayNotHasKey('user_id', $client->attributes);
    }

    private function makeProvider(RecordingPerfbaseClient $client): PerfbaseClientProvider
    {
        return new PerfbaseClientProvider(
            [
                'api_key' => 'test-key',
                'api_url' => 'https://receiver.perfbase.local',
                'flags' => 0,
                'timeout' => 10,
                'proxy' => null,
            ],
            new PerfbaseErrorHandler(false, false),
            static function () use ($client) {
                return $client;
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return [
            'enabled' => true,
            'sample_rate' => 1.0,
            'profile_http_status_codes' => array_merge(range(200, 299), range(500, 599)),
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
            ],
        ];
    }

    private function makeTokenStorage(UserInterface $user): TokenStorageInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);

        return $tokenStorage;
    }
}
