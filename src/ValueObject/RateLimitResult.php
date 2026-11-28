<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\ValueObject;

use KaririCode\Contract\Resilience\RateLimitDecision;
use KaririCode\RateLimiter\Exception\ValidationException;

/**
 * Answer of one admission check. Only the named constructors build it, so a
 * denial without a retry hint, or an allowance with one, cannot exist.
 * Readonly promoted properties satisfy the get-only properties of the
 * contract's RateLimitDecision; a property hook would not compile on a
 * readonly class (E-040).
 *
 * Preconditions: limit >= 1 and 0 <= remaining <= limit; times arrive in
 * milliseconds and are rounded up to whole seconds.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $decision = RateLimitResult::denied(limit: 10, remaining: 0, retryAfterMs: 2_500, resetAfterMs: 9_000);
 *     $decision->retryAfter; // 3
 *
 * References: kariricode/contract 2.11.0 (Resilience\RateLimitDecision); Spec V4.3.3 E-040; SPEC-001 §3.
 */
final readonly class RateLimitResult implements RateLimitDecision
{
    private function __construct(
        public bool $allowed,
        public int $limit,
        public int $remaining,
        public int $retryAfter,
        public int $resetAfter,
        public bool $degraded,
    ) {}

    /** @throws ValidationException 8302 when the values break the invariants */
    public static function allowed(int $limit, int $remaining, int $resetAfterMs): self
    {
        self::guard(limit: $limit, remaining: $remaining, resetAfterMs: $resetAfterMs);

        return new self(
            allowed: true,
            limit: $limit,
            remaining: $remaining,
            retryAfter: 0,
            resetAfter: self::seconds($resetAfterMs),
            degraded: false,
        );
    }

    /** @throws ValidationException 8302 when the values break the invariants */
    public static function denied(int $limit, int $remaining, int $retryAfterMs, int $resetAfterMs): self
    {
        self::guard(limit: $limit, remaining: $remaining, resetAfterMs: $resetAfterMs);

        return new self(
            allowed: false,
            limit: $limit,
            remaining: $remaining,
            retryAfter: max(1, self::seconds($retryAfterMs)),
            resetAfter: self::seconds($resetAfterMs),
            degraded: false,
        );
    }

    /** Answer produced by FailureMode when the store could not be consulted. */
    public static function degraded(bool $allowed, int $limit): self
    {
        return new self(
            allowed: $allowed,
            limit: max(1, $limit),
            remaining: 0,
            retryAfter: $allowed ? 0 : 1,
            resetAfter: 1,
            degraded: true,
        );
    }

    private static function guard(int $limit, int $remaining, int $resetAfterMs): void
    {
        if ($limit < 1 || $remaining < 0 || $remaining > $limit || $resetAfterMs < 0) {
            throw ValidationException::invalidDecision();
        }
    }

    private static function seconds(int $milliseconds): int
    {
        return intdiv(max(0, $milliseconds) + 999, 1_000);
    }
}
