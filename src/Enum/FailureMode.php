<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Enum;

/**
 * What a limiter answers when its store cannot be consulted. FailClosed, the
 * default, denies, as security paths require; FailOpen admits, trading
 * protection for availability on limiters that only shape load.
 *
 * Preconditions: chosen per limiter at construction.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none here; RateLimiter dispatches RateLimitStoreFailed in
 * both modes.
 *
 * Example: `new RateLimiter(..., onStoreFailure: FailureMode::FailOpen)`
 *
 * References: ADR-003; Spec V4.3.3 §8.3 (fail closed); OWASP Top 10:2025 A10.
 */
enum FailureMode
{
    case FailClosed;
    case FailOpen;
}
