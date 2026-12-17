<?php

namespace Tests\middleware;

use Dragon\helpers\Session;
use Dragon\http\Request;
use Dragon\http\RequestMethod;
use Dragon\http\Response;
use Dragon\middleware\Throttle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * ThrottleTest
 *
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ThrottleTest extends TestCase
{
    private const SESSION_KEY = '_throttle_last_attempt';

    private array $serverBackup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->serverBackup = $_SERVER;

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/';

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        session_unset();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $_SERVER = $this->serverBackup;

        parent::tearDown();
    }

    private function makeNext(?bool &$called = null): callable
    {
        $called = false;
        return function (Response $response) use (&$called): Response {
            $called = true;
            return $response->status(204);
        };
    }

    public static function customCallbackHandler(Request $request, Response $response): Response
    {
        return $response->status(429)->json(['error' => 'throttled', 'method' => $request->method->value]);
    }

    #[DataProvider('defaultThrottleProvider')]
    public function testDefaultThrottleBehavior(?float $ageSeconds, RequestMethod $method, int $expectedStatus, bool $expectNextCalled): void
    {
        $_SERVER['REQUEST_METHOD'] = $method->value;
        if ($ageSeconds !== null) {
            Session::set(self::SESSION_KEY, microtime(true) - $ageSeconds);
        }

        $response = (new Throttle())->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame($expectedStatus, $response->getStatus());
        $this->assertSame($expectNextCalled, $called);
    }

    public static function defaultThrottleProvider(): iterable
    {
        yield 'first POST' => [null, RequestMethod::POST, 204, true];
        yield 'immediate POST' => [0.0, RequestMethod::POST, 429, false];
        yield 'POST inside 2s cooldown' => [1.5, RequestMethod::POST, 429, false];
        yield 'POST right after 2s cooldown' => [2.01, RequestMethod::POST, 204, true];
        yield 'older POST' => [5.0, RequestMethod::POST, 204, true];
        yield 'GET is not throttled by default' => [0.0, RequestMethod::GET, 204, true];
        yield 'PUT is not throttled by default' => [0.0, RequestMethod::PUT, 204, true];
    }

    public function testAllowedPostStoresTimestampInPrefixedSessionKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        (new Throttle())->handle(new Request(), new Response(), $this->makeNext());

        $this->assertTrue(Session::has(self::SESSION_KEY));
        $this->assertIsFloat(Session::get(self::SESSION_KEY));
    }

    public function testRejectedPostDoesNotResetLastAttemptTimestamp(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $originalTimestamp = microtime(true) - 1.0;
        Session::set(self::SESSION_KEY, $originalTimestamp);

        $response = (new Throttle())->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(429, $response->getStatus());
        $this->assertFalse($called);
        $this->assertSame($originalTimestamp, Session::get(self::SESSION_KEY));
    }

    public function testDefaultRejectedResponseSetsBodyAndRetryAfterHeader(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Session::set(self::SESSION_KEY, microtime(true) - 0.5);

        $response = (new Throttle(cooldown: 5))->handle(new Request(), new Response(), $this->makeNext());

        $this->assertSame(429, $response->getStatus());
        $this->assertSame('Too many requests. Please try again later.', $response->getBody());
        $this->assertSame('5', $response->getHeaders()['Retry-After'] ?? null);
    }

    public function testRetryAfterRoundsUpWithMinimumOfOneSecond(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Session::set(self::SESSION_KEY, microtime(true) - 4.8);

        $response = (new Throttle(cooldown: 5))->handle(new Request(), new Response(), $this->makeNext());

        $this->assertSame(429, $response->getStatus());
        $this->assertSame('1', $response->getHeaders()['Retry-After'] ?? null);
    }

    public function testCustomCooldownInterval(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $throttle = new Throttle(cooldown: 10);

        Session::set(self::SESSION_KEY, microtime(true) - 5.0);
        $blocked = $throttle->handle(new Request(), new Response(), $this->makeNext($calledBlocked));
        $this->assertSame(429, $blocked->getStatus());
        $this->assertFalse($calledBlocked);

        Session::set(self::SESSION_KEY, microtime(true) - 10.1);
        $allowed = $throttle->handle(new Request(), new Response(), $this->makeNext($calledAllowed));
        $this->assertSame(204, $allowed->getStatus());
        $this->assertTrue($calledAllowed);
    }

    public function testCustomMethodsSupportEnumAndString(): void
    {
        $throttle = new Throttle(cooldown: 5, methods: [RequestMethod::PUT, 'delete']);
        Session::set(self::SESSION_KEY, microtime(true));

        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $this->assertSame(429, $throttle->handle(new Request(), new Response(), $this->makeNext())->getStatus());

        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $this->assertSame(429, $throttle->handle(new Request(), new Response(), $this->makeNext())->getStatus());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertSame(204, $throttle->handle(new Request(), new Response(), $this->makeNext())->getStatus());
    }

    public function testEmptyMethodsArrayThrottlesAllMethods(): void
    {
        $throttle = new Throttle(cooldown: 5, methods: []);
        Session::set(self::SESSION_KEY, microtime(true));

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $response = $throttle->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(429, $response->getStatus());
        $this->assertFalse($called);
    }

    public function testNonNumericSessionValueDoesNotBlockRequest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Session::set(self::SESSION_KEY, 'invalid');

        $response = (new Throttle())->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(204, $response->getStatus());
        $this->assertTrue($called);
        $this->assertIsFloat(Session::get(self::SESSION_KEY));
    }

    public function testCustomClosureCallbackOverridesThrottledResponse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Session::set(self::SESSION_KEY, microtime(true));

        $throttle = new Throttle(
            cooldown: 3,
            callback: static fn(Request $request, Response $response): Response => $response
                ->status(429)
                ->body('Slow down on ' . $request->uri),
        );

        $response = $throttle->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(429, $response->getStatus());
        $this->assertSame('Slow down on /', $response->getBody());
        $this->assertArrayHasKey('Retry-After', $response->getHeaders());
        $this->assertFalse($called);
    }

    public function testCustomArrayCallableOverridesThrottledResponse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Session::set(self::SESSION_KEY, microtime(true));

        $throttle = new Throttle(callback: [self::class, 'customCallbackHandler']);

        $response = $throttle->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(429, $response->getStatus());
        $this->assertSame('{"error":"throttled","method":"POST"}', $response->getBody());
        $this->assertArrayHasKey('Retry-After', $response->getHeaders());
        $this->assertFalse($called);
    }

    public function testCustomCallbackIsNotInvokedWhenAllowed(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $callbackCalled = false;

        $throttle = new Throttle(
            callback: static function (Request $request, Response $response) use (&$callbackCalled): Response {
                $callbackCalled = true;
                return $response->status(429);
            },
        );

        $response = $throttle->handle(new Request(), new Response(), $this->makeNext($nextCalled));

        $this->assertSame(204, $response->getStatus());
        $this->assertTrue($nextCalled);
        $this->assertFalse($callbackCalled);
    }
}
