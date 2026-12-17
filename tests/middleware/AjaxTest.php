<?php

namespace Tests\middleware;

use Dragon\http\Request;
use Dragon\http\Response;
use Dragon\middleware\Ajax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * AjaxTest
 *
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class AjaxTest extends TestCase
{
    private array $serverBackup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->serverBackup = $_SERVER;

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        unset(
            $_SERVER['HTTP_X_REQUESTED_WITH'],
            $_SERVER['HTTP_SEC_FETCH_DEST'],
            $_SERVER['HTTP_SEC_FETCH_MODE'],
        );
    }

    protected function tearDown(): void
    {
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
        return $response->status(403)->json(['error' => 'ajax_only', 'uri' => $request->uri]);
    }

    #[DataProvider('ajaxHeadersProvider')]
    public function testAjaxMiddlewareEvaluatesHeaders(array $headers, int $expectedStatus, bool $expectNextCalled): void
    {
        $request = new Request();
        $request->headers = $headers;

        $response = (new Ajax())->handle($request, new Response(), $this->makeNext($called));

        $this->assertSame($expectedStatus, $response->getStatus());
        $this->assertSame($expectNextCalled, $called);
    }

    public static function ajaxHeadersProvider(): iterable
    {
        yield 'X-Requested-With valid' => [['X-Requested-With' => 'XMLHttpRequest'], 204, true];
        yield 'X-Requested-With case insensitive' => [['X-Requested-With' => 'xmlhttprequest'], 204, true];
        yield 'Fetch Metadata cors + empty' => [['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors'], 204, true];
        yield 'Fetch Metadata same-origin + empty' => [['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'same-origin'], 204, true];
        yield 'missing headers' => [[], 400, false];
        yield 'wrong X-Requested-With value' => [['X-Requested-With' => 'fetch'], 400, false];
        yield 'browser navigation' => [['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'], 400, false];
        yield 'Fetch Metadata no-cors' => [['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'no-cors'], 400, false];
    }

    public function testDefaultRejectedResponseBody(): void
    {
        $response = (new Ajax())->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(400, $response->getStatus());
        $this->assertSame('AJAX request required', $response->getBody());
        $this->assertFalse($called);
    }

    public function testCustomClosureCallbackOverridesRejectedResponse(): void
    {
        $middleware = new Ajax(
            static fn(Request $request, Response $response): Response => $response
                ->status(403)
                ->body('Custom rejected: ' . $request->uri),
        );

        $response = $middleware->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame('Custom rejected: /', $response->getBody());
        $this->assertFalse($called);
    }

    public function testCustomArrayCallableOverridesRejectedResponse(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/data';
        $middleware = new Ajax([self::class, 'customCallbackHandler']);

        $response = $middleware->handle(new Request(), new Response(), $this->makeNext($called));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame('{"error":"ajax_only","uri":"\/api\/data"}', $response->getBody());
        $this->assertFalse($called);
    }

    public function testCustomCallbackIsNotInvokedForValidAjaxRequest(): void
    {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $callbackCalled = false;

        $middleware = new Ajax(
            static function (Request $request, Response $response) use (&$callbackCalled): Response {
                $callbackCalled = true;
                return $response->status(403);
            },
        );

        $response = $middleware->handle(new Request(), new Response(), $this->makeNext($nextCalled));

        $this->assertSame(204, $response->getStatus());
        $this->assertTrue($nextCalled);
        $this->assertFalse($callbackCalled);
    }
}
