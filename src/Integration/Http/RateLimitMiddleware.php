<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Integration\Http;

use KaririCode\Contract\Resilience\RateLimiter;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 edge adapter (ARFA P4): turns HTTP requests into keys and decisions
 * into responses, so the core never sees HTTP. A denial becomes 429 (RFC 6585
 * §4) with an RFC 9457 problem body; every response carries the rate-limit
 * fields.
 *
 * Preconditions: $keyOf picks the partition. Take client addresses from
 * REMOTE_ADDR or a trusted-proxy resolver, never from a raw X-Forwarded-For,
 * which a client can forge to get a fresh quota on every request. The cost is
 * at least 1.
 *
 * Thread-safety: immutable; safe to share when the limiter is.
 *
 * Side effects: consumes quota through the limiter on every request; calls the
 * next handler only when admitted.
 *
 * Example:
 *
 *     $middleware = new RateLimitMiddleware(limiter: $limiter, keyOf: $clientAddress, headers: new RateLimitHeaders(policy: 'api', windowSeconds: 60), responses: $psr17, streams: $psr17);
 *
 * References: PSR-15; RFC 6585 §4; RFC 9457; ARFA 1.3 P4; SPEC-001 §9.
 */
final readonly class RateLimitMiddleware implements MiddlewareInterface
{
    /**
     * @param \Closure(ServerRequestInterface): string $keyOf
     *
     * @throws ConfigurationException 8337 when $cost is below 1
     */
    public function __construct(
        private RateLimiter $limiter,
        private \Closure $keyOf,
        private RateLimitHeaders $headers,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private int $cost = 1,
    ) {
        if ($cost < 1) {
            throw ConfigurationException::invalidCostSetting();
        }
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $decision = $this->limiter->attempt(($this->keyOf)($request), $this->cost);
        if ($decision->allowed) {
            return $this->headers->apply($handler->handle($request), $decision);
        }

        $problem = json_encode([
            'type' => 'about:blank',
            'title' => 'Too Many Requests',
            'status' => 429,
            'detail' => sprintf('Retry after %d second(s).', $decision->retryAfter),
        ], JSON_THROW_ON_ERROR);

        return $this->headers->apply(
            $this->responses->createResponse(429)
                ->withHeader('Content-Type', 'application/problem+json')
                ->withBody($this->streams->createStream($problem)),
            $decision,
        );
    }
}
