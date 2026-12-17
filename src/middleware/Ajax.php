<?php

namespace Dragon\middleware;

use Attribute;
use Dragon\http\Request;
use Dragon\http\Response;

/**
 * Class Ajax
 * Ensures the incoming request is an AJAX request.
 * Responds with 400 (or invokes the custom callback if provided) for non-AJAX requests.
 *
 * @package Dragon\middleware
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class Ajax extends CustomCallbackMiddleware
{
    public function handle(Request $request, Response $response, callable $next): Response
    {
        if (!$request->isAjax()) {
            return $this->callback !== null
                ? ($this->callback)($request, $response)
                : $response->status(400)->body('AJAX request required');
        }

        return $next($response);
    }
}
