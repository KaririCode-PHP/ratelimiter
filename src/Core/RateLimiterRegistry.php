<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core;

use KaririCode\Contract\Resilience\RateLimiter as RateLimiterContract;
use KaririCode\RateLimiter\Exception\UnknownLimiterException;

/**
 * Immutable name-to-limiter map, built once at boot and shared through the
 * container, so application code asks for a policy by name ("login", "api")
 * instead of wiring limiters by hand.
 *
 * Preconditions: built with named arguments; positional arguments would be
 * registered under 0, 1, 2...
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Example: `(new RateLimiterRegistry(api: $api, login: $login))->get('login')->peek($username)`
 *
 * References: Spec V4.3.3 E-036 (get() throws NotFound, has() avoids it); SPEC-001 §3.
 */
final readonly class RateLimiterRegistry
{
    /** @var array<int|string, RateLimiterContract> */
    private array $limiters;

    public function __construct(RateLimiterContract ...$limiters)
    {
        $this->limiters = $limiters;
    }

    /** @throws UnknownLimiterException 8320 when no limiter has that name */
    public function get(string $name): RateLimiterContract
    {
        return $this->limiters[$name] ?? throw UnknownLimiterException::notRegistered();
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->limiters);
    }
}
