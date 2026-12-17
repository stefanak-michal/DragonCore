<?php

namespace Dragon\middleware;

use Closure;
use Dragon\http\Request;
use Dragon\http\Response;

/**
 * Class CustomCallbackMiddleware
 * Abstract base class for middleware that accepts an optional custom callback
 * to override the default response when the middleware intercepts or rejects a request.
 * Normalizes any provided callable into a Closure for subclasses to invoke.
 *
 * @package Dragon\middleware
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
abstract class CustomCallbackMiddleware implements IMiddleware
{
    /** @var (Closure(Request, Response): Response)|null */
    protected readonly ?Closure $callback;

    /**
     * @param (callable(Request, Response): Response)|null $callback
     */
    public function __construct(?callable $callback = null)
    {
        $this->callback = match (true) {
            $callback === null => null,
            $callback instanceof Closure => $callback,
            default => Closure::fromCallable($callback),
        };
    }
}
