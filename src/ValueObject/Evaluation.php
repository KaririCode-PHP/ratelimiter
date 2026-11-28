<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\ValueObject;

/**
 * What Algorithm::evaluate() decided, in milliseconds, together with the
 * state a store persists when units were consumed and the TTL after which
 * that state answers exactly like a fresh key.
 *
 * Preconditions: remaining and every time are >= 0; whenever units were
 * consumed, ttlMs equals resetAfterMs + 1000 (AlgorithmContractTest).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `$evaluation->result(10)` turns it into the public RateLimitResult for a capacity of 10.
 *
 * References: ADR-001; SPEC-001 §4.
 */
final readonly class Evaluation
{
    /** @param array<string, int|float|list<int>> $state */
    public function __construct(
        public bool $allowed,
        public int $remaining,
        public int $retryAfterMs,
        public int $resetAfterMs,
        public array $state,
        public int $ttlMs,
    ) {}

    public function result(int $limit): RateLimitResult
    {
        $remaining = min($this->remaining, $limit);

        return $this->allowed
            ? RateLimitResult::allowed(limit: $limit, remaining: $remaining, resetAfterMs: $this->resetAfterMs)
            : RateLimitResult::denied(
                limit: $limit,
                remaining: $remaining,
                retryAfterMs: $this->retryAfterMs,
                resetAfterMs: $this->resetAfterMs,
            );
    }
}
