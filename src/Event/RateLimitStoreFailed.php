<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Event;

use KaririCode\RateLimiter\Enum\FailureMode;

/**
 * Record of a decision made by FailureMode because the store could not
 * answer; operators alert on it, since every fail-closed limiter is denying
 * while it repeats.
 *
 * Preconditions: carries the exception class and code only; messages can
 * hold backend details.
 *
 * Thread-safety: immutable; dispatched synchronously before the matching
 * RateLimitEvaluated.
 *
 * Side effects: none.
 *
 * Example: `fn(RateLimitStoreFailed $e) => $alerts->raise("rate limiter {$e->limiter} degraded", $e->code)`
 *
 * References: ADR-003; SPEC-001 §10.
 */
final readonly class RateLimitStoreFailed
{
    public function __construct(
        public string $limiter,
        public FailureMode $mode,
        public string $failure,
        public int $code,
    ) {}
}
