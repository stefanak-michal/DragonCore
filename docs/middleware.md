# Middleware

Middleware wraps controller method execution, allowing you to run logic before and/or after the action. For the controller method signature and the role of `Request` and `Response`, see [controllers](controllers.md).

## Interface

Every middleware must implement `\Dragon\middleware\IMiddleware`:

Calling `$next()` passes control to the next middleware in the stack, or to the controller method if there are no more middleware layers. Code placed before `$next()` runs on the way in (incoming), code placed after runs on the way out (outgoing).

## Registering middleware

Preferred way is to use middleware as attribute on the class or on the method.

Another option is add method `public function middleware(): array` into controller and it has to return array of middleware instances, each implementing `IMiddleware` interface. 

Execution flow when application `run()` is called is following:

1. Middlewares set via controller attributes. 
2. Instantiating controller (which means that __construct is called).
3. Middlewares returned by `middleware()` method if it's defined.
4. Middlewares set via method attributes.

Even if a middleware is defined in the pipeline multiple times, it's called only once (on the first occurence).

## Example

```php
use Dragon\controllers\IController;
use Dragon\http\Request;
use Dragon\http\Response;

#[Session]
class Homepage implements IController
{
    #[Render]
    public function index(Request $request, Response $response): Response
    {
        \Dragon\View::gi()->set('msg', 'Hello!');

        return $response;
    }
}
```

The same `Request` and `Response` objects are passed through the pipeline into the controller action. Middleware can inspect request data before the action runs and can also modify the response returned by the controller.

## Middleware dependency

It is possible to define that one middleware depends on another one. For that reason attribute `RequiresMiddleware` has to be used. Then if we want to use middleware with dependency, before it the dependency has to be added. Otherwise it will generate runtime exception.

### Example

```php
// Middleware definition

use Dragon\middleware\CustomCallbackMiddleware;
use Dragon\middleware\RequiresMiddleware;
use Dragon\middleware\Session;

#[RequiresMiddleware(Session::class)]
class Csrf extends CustomCallbackMiddleware {
    // ...content
}

// Inside of controller
public function middleware(): array
{
    return [
        new \Dragon\middleware\Session(), // session has to be first, because it's required by Csrf
        new \Dragon\middleware\Csrf()
    ];
}
```

## Custom callback middleware

`\Dragon\middleware\CustomCallbackMiddleware` is an abstract base class (implementing `IMiddleware`) for guard middlewares that reject requests with a default error response, while allowing callers to override that response with a custom callback.

Its constructor accepts an optional `?callable $callback = null` with signature `callable(Request, Response): Response` and normalizes it into a `protected readonly ?Closure $callback` property.

Because DragonCore targets PHP 8.5+, you can pass a `static` closure or a callable directly inside middleware attributes:

```php
use Dragon\controllers\IController;
use Dragon\http\Request;
use Dragon\http\Response;
use Dragon\middleware\Ajax;
use Dragon\middleware\Csrf;
use Dragon\middleware\Session;
use Dragon\middleware\Throttle;

#[Session]
class ApiController implements IController
{
    #[Ajax(static function (Request $request, Response $response): Response {
        return $response->status(403)->json(['error' => 'AJAX request required']);
    })]
    #[Csrf([self::class, 'onCsrfError'])]
    #[Throttle(cooldown: 5)]
    public function save(Request $request, Response $response): Response
    {
        return $response->json(['saved' => true]);
    }

    public static function onCsrfError(Request $request, Response $response): Response
    {
        return $response->status(403)->json(['error' => 'Invalid CSRF token']);
    }
}
```

## Built-in middlewares

All built-in middlewares live in `\Dragon\middleware` and can be used as class attributes, method attributes, or instances returned from `middleware()`.

### `Session`

Starts the PHP session before the controller action runs. Required before any middleware that reads or writes session state (`Csrf`, `Throttle`).

### `Render`

Runs after the controller action, renders the active `\Dragon\View` (auto-resolving the template path if not set), and writes the resulting HTML into `Response`. In debug mode it also injects the debug toolbar and displays a backtrace page for `3xx` redirects.

### `Cors`

Sets Cross-Origin Resource Sharing headers and short-circuits `OPTIONS` preflight requests with a `204` response.

Constructor options:
- `string|string[] $allowedOrigin = '*'`
- `string[] $allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']`
- `string[] $allowedHeaders = ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-Token']`
- `int $maxAge = 86400` (preflight cache duration in seconds)
- `bool $allowCredentials = false`

### `Csrf`

- Requires: `Session`
- Extends: `CustomCallbackMiddleware`

Generates a session token under `_csrf_token` and validates it on state-changing requests (`POST`, `PUT`, `PATCH`, `DELETE`) via the `_csrf_token` form field or the `X-CSRF-Token` request header.

On mismatch, it returns `403` with body `CSRF token mismatch`, or invokes the custom callback if provided.

Static helpers:
- `Csrf::token(): string` returns the current session token.
- `Csrf::field(): string` returns an HTML hidden `<input>` containing the token.

### `Ajax`

- Extends: `CustomCallbackMiddleware`

Ensures the incoming request is an AJAX / Fetch request via `$request->isAjax()`, which checks `X-Requested-With: XMLHttpRequest` as well as browser Fetch Metadata headers (`Sec-Fetch-Dest: empty` with `Sec-Fetch-Mode: cors` or `same-origin`).

Non-AJAX requests return `400` with body `AJAX request required`, or invoke the custom callback if provided.

If used on a cross-origin endpoint together with `Cors`, place `#[Cors]` before `#[Ajax]` so `OPTIONS` preflight requests are handled first.

### `Throttle`

- Requires: `Session`
- Extends: `CustomCallbackMiddleware`

Rate-limits requests per session using the `_throttle_last_attempt` session key.

Constructor options:
- `int $cooldown = 2` (cooldown interval in seconds)
- `array<RequestMethod|string> $methods = [RequestMethod::POST]` (HTTP methods to throttle; pass an empty array `[]` to throttle all methods)
- `?callable $callback = null` (optional custom response callback)

When a request arrives within the cooldown window of the last allowed attempt, `Throttle` sets a `Retry-After` response header (in seconds) and returns `429` with body `Too many requests. Please try again later.`, or invokes the custom callback if provided. Rejected requests do not extend the cooldown timer.
