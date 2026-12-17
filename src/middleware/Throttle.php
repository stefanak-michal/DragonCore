<?php

namespace Dragon\middleware;

use Attribute;
use Dragon\http\Request;
use Dragon\http\Response;
use Dragon\http\RequestMethod;
use Dragon\helpers\Session as SessionHelper;

/**
 * Class Throttle
 * Rate-limits configured HTTP methods using the session.
 * Responds with 429 and a Retry-After header (or invokes the custom callback if provided)
 * when requests occur within the configured cooldown interval of the previous allowed attempt.
 *
 * @package Dragon\middleware
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
#[RequiresMiddleware(Session::class)]
class Throttle extends CustomCallbackMiddleware
{
    /**
     * Session key for storing the last allowed attempt timestamp
     *
     * @var string
     */
    private const string SESSION_KEY = '_throttle_last_attempt';

    /**
     * @param int $cooldown Cooldown interval in seconds
     * @param array<RequestMethod|string> $methods HTTP methods to throttle (empty array throttles all methods)
     * @param (callable(Request, Response): Response)|null $callback
     */
    public function __construct(
        private readonly int $cooldown = 2,
        private readonly array $methods = [RequestMethod::POST],
        ?callable $callback = null,
    ) {
        parent::__construct($callback);
    }

    public function handle(Request $request, Response $response, callable $next): Response
    {
        $shouldThrottle = empty($this->methods)
            || array_any(
                $this->methods,
                static fn(RequestMethod|string $method): bool => $request->isMethod($method),
            );

        if ($shouldThrottle) {
            $now = microtime(true);
            $lastAttempt = SessionHelper::get(self::SESSION_KEY);

            if (is_numeric($lastAttempt) && ($now - (float)$lastAttempt) < $this->cooldown) {
                $retryAfter = max(1, (int)ceil($this->cooldown - ($now - (float)$lastAttempt)));
                $response->header('Retry-After', (string)$retryAfter);

                return $this->callback !== null
                    ? ($this->callback)($request, $response)
                    : $response->status(429)->body('Too many requests. Please try again later.');
            }

            SessionHelper::set(self::SESSION_KEY, $now);
        }

        return $next($response);
    }
}
