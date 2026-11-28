<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Algorithm;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Sliding log: one timestamp per admitted unit, counted over the trailing
 * period, exact at O(limit) memory per key. Members carry a per-request nonce
 * from random_bytes(), so concurrent requests in the same millisecond never
 * overwrite each other (3.1 used "now:i" and undercounted).
 *
 * Preconditions: keep limits small (logins, MFA, password resets); memory
 * grows with the limit.
 *
 * Thread-safety: stateless; atomicity comes from the store.
 *
 * Side effects: none in PHP; the script adds entries when units are consumed
 * and drops expired entries on every call.
 *
 * Example: `new SlidingWindowLog()` with `Quota::of(5, 900)` for login attempts.
 *
 * References: SPEC-001 §4.5.
 */
final readonly class SlidingWindowLog implements Algorithm
{
    private const string SCRIPT = <<<'LUA'
        local limit = tonumber(ARGV[1])
        local period = tonumber(ARGV[2])
        local cost = tonumber(ARGV[3])
        local nonce = ARGV[4]
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - period)
        local count = redis.call('ZCARD', KEYS[1])
        local need = math.max(cost, 1)
        local allowed = 0
        if count + need <= limit then
            allowed = 1
            if cost > 0 then
                for i = 1, cost do
                    redis.call('ZADD', KEYS[1], now, nonce .. ':' .. i)
                end
                redis.call('PEXPIRE', KEYS[1], period + 1000)
                count = count + cost
            end
        end
        local retry = 0
        if allowed == 0 then
            local rank = count + need - limit - 1
            local entry = redis.call('ZRANGE', KEYS[1], rank, rank, 'WITHSCORES')
            retry = tonumber(entry[2]) + period - now
        end
        local reset = 0
        if count > 0 then
            local newest = redis.call('ZRANGE', KEYS[1], -1, -1, 'WITHSCORES')
            reset = tonumber(newest[2]) + period - now
        end
        return {allowed, math.max(0, limit - count), retry, reset}
        LUA;

    #[\Override]
    public function name(): string
    {
        return 'sliding_log';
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
        return [$quota->limit, $quota->periodMs, $cost, bin2hex(random_bytes(8))];
    }

    #[\Override]
    public function evaluate(AlgorithmState $state, Quota $quota, int $cost, int $nowMs): Evaluation
    {
        $horizon = $nowMs - $quota->periodMs;
        $log = array_values(array_filter(
            $state->timestamps('log'),
            static fn(int $at): bool => $at > $horizon,
        ));
        sort($log);
        $need = max($cost, 1);
        $allowed = count($log) + $need <= $quota->limit;
        if ($allowed && $cost > 0) {
            array_push($log, ...array_fill(0, $cost, $nowMs));
        }
        $count = count($log);

        return new Evaluation(
            allowed: $allowed,
            remaining: max(0, $quota->limit - $count),
            // Denied means count + need > limit: the blocking entry is the
            // (count + need - limit)-th oldest, as ZRANGE rank does in Lua.
            retryAfterMs: $allowed ? 0 : $log[max(0, $count + $need - $quota->limit - 1)] + $quota->periodMs - $nowMs,
            resetAfterMs: $log === [] ? 0 : max($log) + $quota->periodMs - $nowMs,
            state: ['log' => $log],
            ttlMs: $quota->periodMs + 1_000,
        );
    }
}
