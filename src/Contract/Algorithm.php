<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Contract;

use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * One admission rule written twice: script() runs atomically inside Redis,
 * evaluate() is the PHP reference that InMemoryStore runs and that the
 * equivalence suite compares with the script (ADR-001).
 *
 * Preconditions: script() touches KEYS[1] only, reads every element of
 * arguments() as ARGV, takes the clock from Redis TIME and replies
 * {allowed, remaining, retryAfterMs, resetAfterMs} as integers. Cost 0 is a
 * peek, evaluated as a one-unit request. Times are milliseconds.
 *
 * Thread-safety: implementations hold no state; one instance can serve every
 * limiter, process and coroutine.
 *
 * Side effects: evaluate() has none. The script writes KEYS[1] only when the
 * cost is above 0 and the request is admitted; the sliding log also drops
 * expired entries on every call.
 *
 * Example:
 *
 *     $evaluation = (new TokenBucket())->evaluate(state: new AlgorithmState(), quota: Quota::perMinute(10), cost: 1, nowMs: 0);
 *
 * References: ADR-001; SPEC-001 §4 and §5.1.
 */
interface Algorithm
{
    /** Stable identifier; part of the storage key, so changing it resets state. */
    public function name(): string;

    /** Largest cost a single request can ever be admitted with. */
    public function capacity(Quota $quota): int;

    public function script(): string;

    /** @return list<int|string> */
    public function arguments(Quota $quota, int $cost): array;

    public function evaluate(AlgorithmState $state, Quota $quota, int $cost, int $nowMs): Evaluation;
}
