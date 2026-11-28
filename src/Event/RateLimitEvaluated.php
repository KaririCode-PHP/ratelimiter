<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Event;

use KaririCode\RateLimiter\ValueObject\RateLimitResult;

/**
 * Record of one admission decision, dispatched after every attempt(), from
 * which Observability derives metrics, logs and spans (ARFA P5).
 *
 * Preconditions: keyDigest is the first 16 hex digits of the key's keyed
 * digest (KeySecret), never the key; durationNs measures the whole decision,
 * store round trip included.
 *
 * Thread-safety: immutable; dispatched synchronously on the calling thread,
 * so a listener can read the current trace context.
 *
 * Side effects: none.
 *
 * Example: `$dispatcher->addListener(RateLimitEvaluated::class, fn(RateLimitEvaluated $e) => $metrics->increment('rate_limit.decisions'))`
 *
 * References: ADR-004; ADR-005; SPEC-001 §10.
 */
final readonly class RateLimitEvaluated
{
    public function __construct(
        public string $limiter,
        public string $algorithm,
        public string $keyDigest,
        public int $cost,
        public RateLimitResult $result,
        public int $durationNs,
    ) {}
}
