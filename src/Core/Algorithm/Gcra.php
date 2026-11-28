<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Algorithm;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * GCRA, the Generic Cell Rate Algorithm in virtual-scheduling form (ITU-T
 * I.371): one number per key, the theoretical arrival time (TAT). Admits
 * Quota::$burst back-to-back units, then one every period/limit; with burst 1
 * it spaces requests evenly, the smoothing 3.1's "LeakyBucket" promised but,
 * being a meter, could not deliver.
 *
 * Preconditions: absolute millisecond timestamps sit near 1.8e12, where a
 * double resolves about 2.4e-4 ms, so a decision exactly at a boundary may
 * differ from real arithmetic by less than 1 ms, identically in Lua and PHP
 * (SPEC-001 §4.6).
 *
 * Thread-safety: stateless; atomicity comes from the store.
 *
 * Side effects: none in PHP; the script writes the TAT when units are consumed.
 *
 * Example: `Quota::perSecond(10, burst: 1)` with `new Gcra()` admits one request every 100 ms.
 *
 * References: ITU-T Recommendation I.371; SPEC-001 §4.2.
 */
final readonly class Gcra implements Algorithm
{
    private const float EPSILON = 1e-6;

    private const string SCRIPT = <<<'LUA'
        local burst = tonumber(ARGV[1])
        local interval = tonumber(ARGV[3]) / tonumber(ARGV[2])
        local cost = tonumber(ARGV[4])
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        local tat = tonumber(redis.call('GET', KEYS[1]))
        if tat == nil or tat < now then
            tat = now
        end
        local horizon = burst * interval
        local need = math.max(cost, 1)
        local allowed = 0
        if tat + need * interval - horizon <= now + 1e-6 then
            allowed = 1
            if cost > 0 then
                tat = tat + cost * interval
                redis.call('SET', KEYS[1], tat, 'PX', math.ceil(tat - now) + 1000)
            end
        end
        local retry = 0
        if allowed == 0 then
            retry = math.ceil(tat + need * interval - horizon - now)
        end
        local remaining = math.floor((horizon - (tat - now)) / interval + 1e-6)
        return {allowed, math.max(0, remaining), retry, math.ceil(tat - now)}
        LUA;

    #[\Override]
    public function name(): string
    {
        return 'gcra';
    }

    #[\Override]
    public function capacity(Quota $quota): int
    {
        return $quota->burst;
    }

    #[\Override]
    public function script(): string
    {
        return self::SCRIPT;
    }

    #[\Override]
    public function arguments(Quota $quota, int $cost): array
    {
        return [$quota->burst, $quota->limit, $quota->periodMs, $cost];
    }

    #[\Override]
    public function evaluate(AlgorithmState $state, Quota $quota, int $cost, int $nowMs): Evaluation
    {
        // Doubles throughout, like Lua 5.1 numbers, so both executors round alike.
        $now = (float) $nowMs;
        $interval = (float) $quota->periodMs / (float) $quota->limit;
        $horizon = (float) $quota->burst * $interval;
        $tat = max($now, $state->number('tat') ?? $now);
        $need = (float) max($cost, 1);
        $allowed = $tat + $need * $interval - $horizon <= $now + self::EPSILON;
        if ($allowed && $cost > 0) {
            $tat += (float) $cost * $interval;
        }
        $resetAfterMs = (int) ceil($tat - $now);

        return new Evaluation(
            allowed: $allowed,
            remaining: max(0, (int) floor(($horizon - ($tat - $now)) / $interval + self::EPSILON)),
            retryAfterMs: $allowed ? 0 : (int) ceil($tat + $need * $interval - $horizon - $now),
            resetAfterMs: $resetAfterMs,
            state: ['tat' => $tat],
            ttlMs: $resetAfterMs + 1_000,
        );
    }
}
