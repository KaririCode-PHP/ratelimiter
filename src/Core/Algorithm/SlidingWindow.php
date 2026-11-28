<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Algorithm;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Sliding window counter: weighs the previous window's count by how much of
 * it still overlaps the trailing period. O(1) state and no boundary doubling;
 * it assumes the previous window's traffic was evenly spread, so it can
 * differ slightly from an exact rolling count (use SlidingWindowLog when
 * exactness matters).
 *
 * Preconditions: retryAfter is exact under the same estimate and never more
 * than 1 ms late (seeded property check in AlgorithmContractTest).
 *
 * Thread-safety: stateless; atomicity comes from the store.
 *
 * Side effects: none in PHP; the script writes `window`, `current` and
 * `previous` when units are consumed.
 *
 * Example: `new SlidingWindow()` with `Quota::perMinute(100)` for a strict public API.
 *
 * References: SPEC-001 §4.4.
 */
final readonly class SlidingWindow implements Algorithm
{
    private const float EPSILON = 1e-9;

    private const string SCRIPT = <<<'LUA'
        local limit = tonumber(ARGV[1])
        local period = tonumber(ARGV[2])
        local cost = tonumber(ARGV[3])
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        local window = math.floor(now / period)
        local state = redis.call('HMGET', KEYS[1], 'window', 'current', 'previous')
        local stored = tonumber(state[1])
        local current = tonumber(state[2]) or 0
        local previous = tonumber(state[3]) or 0
        if stored == window - 1 then
            previous = current
            current = 0
        elseif stored ~= window then
            previous = 0
            current = 0
        end
        local left = (window + 1) * period - now
        local estimate = previous * left / period + current
        local need = math.max(cost, 1)
        local allowed = 0
        if estimate + need <= limit + 1e-9 then
            allowed = 1
            if cost > 0 then
                current = current + cost
                estimate = estimate + cost
                redis.call('HSET', KEYS[1], 'window', window, 'current', current, 'previous', previous)
                redis.call('PEXPIRE', KEYS[1], left + period + 1000)
            end
        end
        local retry = 0
        if allowed == 0 then
            local slack = (limit - need - current) * period
            if slack >= 0 and previous > 0 then
                retry = left - slack / previous
            elseif current > 0 then
                retry = left + math.max(0, -slack / current)
            else
                retry = left
            end
        end
        local reset = 0
        if current > 0 then
            reset = left + period
        elseif previous > 0 then
            reset = left
        end
        return {allowed, math.max(0, math.floor(limit - estimate + 1e-9)), math.ceil(math.max(0, retry)), math.ceil(reset)}
        LUA;

    #[\Override]
    public function name(): string
    {
        return 'sliding_window';
    }

    #[\Override]
    public function capacity(Quota $quota): int
    {
        return $quota->limit;
    }

    #[\Override]
    public function script(): string
    {
        return self::SCRIPT;
    }

    #[\Override]
    public function arguments(Quota $quota, int $cost): array
    {
        return [$quota->limit, $quota->periodMs, $cost];
    }

    #[\Override]
    public function evaluate(AlgorithmState $state, Quota $quota, int $cost, int $nowMs): Evaluation
    {
        // Doubles throughout, like Lua 5.1 numbers, so both executors round alike.
        $limit = (float) $quota->limit;
        $period = (float) $quota->periodMs;
        $window = intdiv($nowMs, $quota->periodMs);
        $stored = $state->number('window');
        $current = $state->number('current') ?? 0.0;
        $previous = $state->number('previous') ?? 0.0;
        if ($stored === (float) ($window - 1)) {
            [$previous, $current] = [$current, 0.0];
        } elseif ($stored !== (float) $window) {
            [$previous, $current] = [0.0, 0.0];
        }

        $left = (float) (($window + 1) * $quota->periodMs - $nowMs);
        $estimate = $previous * $left / $period + $current;
        $need = (float) max($cost, 1);
        $allowed = $estimate + $need <= $limit + self::EPSILON;
        if ($allowed && $cost > 0) {
            $current += (float) $cost;
            $estimate += (float) $cost;
        }

        return new Evaluation(
            allowed: $allowed,
            remaining: max(0, (int) floor($limit - $estimate + self::EPSILON)),
            retryAfterMs: $allowed ? 0 : self::retryAfterMs(
                slack: ($limit - $need - $current) * $period,
                left: $left,
                current: $current,
                previous: $previous,
            ),
            resetAfterMs: (int) match (true) {
                $current > 0.0 => $left + $period,
                $previous > 0.0 => $left,
                default => 0.0,
            },
            state: ['window' => $window, 'current' => $current, 'previous' => $previous],
            ttlMs: (int) ($left + $period) + 1_000,
        );
    }

    /**
     * Least wait until estimate + need <= limit, assuming no other traffic.
     *
     * $slack = (limit − need − current) × period, in unit·ms. When it is not
     * negative, only the previous window's weight is in the way, and it drains
     * at previous/period units per ms. When it is negative the current window
     * alone is too full: wait for the next window, where current becomes the
     * previous count and drains in turn.
     */
    private static function retryAfterMs(float $slack, float $left, float $current, float $previous): int
    {
        $wait = match (true) {
            $slack >= 0.0 && $previous > 0.0 => $left - $slack / $previous,
            $current > 0.0 => $left + max(0.0, -$slack / $current),
            default => $left,
        };

        return (int) ceil(max(0.0, $wait));
    }
}
