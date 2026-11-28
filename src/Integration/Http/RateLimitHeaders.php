<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Integration\Http;

use KaririCode\Contract\Resilience\RateLimitDecision;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use Psr\Http\Message\ResponseInterface;

/**
 * Writes a decision into response fields, so clients can pace themselves
 * instead of discovering the limit by failing.
 *
 * Fields: RateLimit-Policy and RateLimit from
 * draft-ietf-httpapi-ratelimit-headers-11 (a draft; revisit when it becomes
 * an RFC), Retry-After on denials (RFC 9110 §10.2.3) and, opt-in, the legacy
 * X-RateLimit-Limit and X-RateLimit-Remaining. `q` is the decision's limit
 * (bucket capacity or window limit); `t` is the time to a full quota while
 * allowed and the same instant as Retry-After on a denial, because the draft
 * (§6) says Retry-After should not point earlier than the end of the
 * effective window.
 *
 * Preconditions: the policy name matches [a-z0-9][a-z0-9_-]{0,63}; the window
 * is at least 1 second.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; returns new response instances (PSR-7).
 *
 * Example: `(new RateLimitHeaders(policy: 'api', windowSeconds: 60))->apply($response, $decision)`
 *
 * References: draft-ietf-httpapi-ratelimit-headers-11; RFC 9110 §10.2.3; SPEC-001 §9.
 */
final readonly class RateLimitHeaders
{
    private const string POLICY = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    /** @throws ConfigurationException 8332 for an invalid policy name, 8336 for a window below 1 second */
    public function __construct(
        private string $policy,
        private int $windowSeconds,
        private bool $legacy = false,
    ) {
        if (preg_match(self::POLICY, $policy) !== 1) {
            throw ConfigurationException::invalidName('header policy name');
        }
        if ($windowSeconds < 1) {
            throw ConfigurationException::invalidWindow();
        }
    }

    public function apply(ResponseInterface $response, RateLimitDecision $decision): ResponseInterface
    {
        $response = $response
            ->withHeader('RateLimit-Policy', sprintf('"%s";q=%d;w=%d', $this->policy, $decision->limit, $this->windowSeconds))
            ->withHeader('RateLimit', sprintf(
                '"%s";r=%d;t=%d',
                $this->policy,
                $decision->remaining,
                $decision->allowed ? $decision->resetAfter : $decision->retryAfter,
            ));

        if (!$decision->allowed) {
            $response = $response->withHeader('Retry-After', (string) $decision->retryAfter);
        }

        return $this->legacy
            ? $response
                ->withHeader('X-RateLimit-Limit', (string) $decision->limit)
                ->withHeader('X-RateLimit-Remaining', (string) $decision->remaining)
            : $response;
    }
}
