<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Algorithm;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Token bucket: holds up to Quota::$burst tokens and refills $limit tokens per
 * period, so short bursts pass while the long-run rate stays bounded.
 *
 * Preconditions: the key's TTL is the time to refill to full, plus one
 * second; after it an expired key and a full bucket answer alike, so expiry
 * never grants extra capacity (the fixed 3600 s TTL of 3.1 did whenever a
 * full refill took longer than an hour). A clock that moves backwards never
 * refills.
 *
 * Thread-safety: stateless; atomicity comes from the store.
 *
 * Side effects: none in PHP; the script writes `tokens` and `ts` when units
 * are consumed.
 *
 * Example: `new RateLimiter(name: 'api', algorithm: new TokenBucket(), quotas: new FixedQuota(Quota::perMinute(600, burst: 60)), store: $store, secret: $secret)`
 *
 * References: SPEC-001 §4.1; ADR-001.
 */
final readonly class TokenBucket implements Algorithm
{
    private const float EPSILON = 1e-9;

    private const string SCRIPT = <<<'LUA'
        local capacity = tonumber(ARGV[1])
        local rate = tonumber(ARGV[2]) / tonumber(ARGV[3])
        local cost = tonumber(ARGV[4])
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        local state = redis.call('HMGET', KEYS[1], 'tokens', 'ts')
        local tokens = tonumber(state[1])
        local ts = tonumber(state[2])
        if tokens == nil or ts == nil then
            tokens = capacity
            ts = now
        end
        tokens = math.min(capacity, tokens + math.max(0, now - ts) * rate)
        local need = math.max(cost, 1)
        local allowed = 0
        if tokens + 1e-9 >= need then
            allowed = 1
            if cost > 0 then
                tokens = math.max(0, tokens - cost)
                redis.call('HSET', KEYS[1], 'tokens', tokens, 'ts', now)
                redis.call('PEXPIRE', KEYS[1], math.ceil((capacity - tokens) / rate) + 1000)
            end
        end
        local retry = 0
        if allowed == 0 then
            retry = math.ceil((need - tokens) / rate)
        end
        return {allowed, math.floor(tokens + 1e-9), retry, math.ceil((capacity - tokens) / rate)}
        LUA;

    #[\Override]
    public function name(): string
    {
        return 'token_bucket';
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
        $capacity = (float) $quota->burst;
        $rate = (float) $quota->limit / (float) $quota->periodMs;
        $tokens = $state->number('tokens');
        $since = $state->number('ts');
        if ($tokens === null || $since === null) {
            $tokens = $capacity;
            $since = $now;
        }
        $tokens = min($capacity, $tokens + max(0.0, $now - $since) * $rate);

        $need = (float) max($cost, 1);
        $allowed = $tokens + self::EPSILON >= $need;
        if ($allowed && $cost > 0) {
            $tokens = max(0.0, $tokens - (float) $cost);
        }
        $resetAfterMs = (int) ceil(($capacity - $tokens) / $rate);

        return new Evaluation(
            allowed: $allowed,
            remaining: (int) floor($tokens + self::EPSILON),
            retryAfterMs: $allowed ? 0 : (int) ceil(($need - $tokens) / $rate),
            resetAfterMs: $resetAfterMs,
            state: ['tokens' => $tokens, 'ts' => $nowMs],
            ttlMs: $resetAfterMs + 1_000,
        );
    }
}
