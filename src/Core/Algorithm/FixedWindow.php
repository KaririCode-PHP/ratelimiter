<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Algorithm;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Fixed window: at most Quota::$limit units per period aligned to the epoch.
 * The cheapest state, one counter, at the price of up to 2 × limit within a
 * few milliseconds across a window boundary; prefer SlidingWindow where that
 * matters.
 *
 * Preconditions: windows are aligned to multiples of the period since the
 * Unix epoch, in Redis TIME.
 *
 * Thread-safety: stateless; atomicity comes from the store.
 *
 * Side effects: none in PHP; the script writes `window` and `count` when
 * units are consumed.
 *
 * Example: `new FixedWindow()` with `Quota::perHour(1_000)` for an internal job queue.
 *
 * References: SPEC-001 §4.3.
 */
final readonly class FixedWindow implements Algorithm
{
    private const string SCRIPT = <<<'LUA'
        local limit = tonumber(ARGV[1])
        local period = tonumber(ARGV[2])
        local cost = tonumber(ARGV[3])
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        local window = math.floor(now / period)
        local state = redis.call('HMGET', KEYS[1], 'window', 'count')
        local count = tonumber(state[2]) or 0
        if tonumber(state[1]) ~= window then
            count = 0
        end
        local left = (window + 1) * period - now
        local need = math.max(cost, 1)
        local allowed = 0
        if count + need <= limit then
            allowed = 1
            if cost > 0 then
                count = count + cost
                redis.call('HSET', KEYS[1], 'window', window, 'count', count)
                redis.call('PEXPIRE', KEYS[1], left + 1000)
            end
        end
        local retry = 0
        if allowed == 0 then
            retry = left
        end
        local reset = 0
        if count > 0 then
            reset = left
        end
        return {allowed, math.max(0, limit - count), retry, reset}
        LUA;

    #[\Override]
    public function name(): string
    {
        return 'fixed_window';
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
        $window = intdiv($nowMs, $quota->periodMs);
        $count = $state->number('window') === (float) $window ? (int) ($state->number('count') ?? 0.0) : 0;
        $left = ($window + 1) * $quota->periodMs - $nowMs;
        $need = max($cost, 1);
        $allowed = $count + $need <= $quota->limit;
        if ($allowed && $cost > 0) {
            $count += $cost;
        }

        return new Evaluation(
            allowed: $allowed,
            remaining: max(0, $quota->limit - $count),
            retryAfterMs: $allowed ? 0 : $left,
            resetAfterMs: $count > 0 ? $left : 0,
            state: ['window' => $window, 'count' => $count],
            ttlMs: $left + 1_000,
        );
    }
}
