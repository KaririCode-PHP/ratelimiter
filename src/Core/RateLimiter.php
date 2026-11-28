<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core;

use KaririCode\Contract\Resilience\RateLimiter as RateLimiterContract;
use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Contract\QuotaPolicy;
use KaririCode\RateLimiter\Contract\RateLimitStore;
use KaririCode\RateLimiter\Enum\FailureMode;
use KaririCode\RateLimiter\Event\RateLimitEvaluated;
use KaririCode\RateLimiter\Event\RateLimitStoreFailed;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\Exception\StoreUnavailableException;
use KaririCode\RateLimiter\Exception\ValidationException;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Named admission point that implements the ecosystem's RateLimiter port:
 * resolves the quota for a key, runs the algorithm atomically in the store
 * and reports every attempt as a PSR-14 event.
 *
 * Preconditions: the name matches [a-z0-9][a-z0-9_-]{0,63}; attempt() takes a
 * cost between 1 and capacityFor($key). The storage key is
 * `rl:{name}:{algorithm}:{HMAC-SHA-256(secret, key)}`, so raw keys never
 * reach the store or the events, and a new algorithm never reads another's
 * state.
 *
 * Thread-safety: holds no per-request state; one instance can be shared by
 * every request and coroutine, as long as its store's connection can.
 *
 * Side effects: attempt() consumes quota in the store and dispatches
 * RateLimitEvaluated; peek() and attempt() dispatch RateLimitStoreFailed when
 * FailureMode decides; reset() deletes the key's state.
 *
 * Example:
 *
 *     $limiter = new RateLimiter(name: 'api', algorithm: new TokenBucket(), quotas: new FixedQuota(Quota::perMinute(600, burst: 60)), store: new RedisStore($redis), secret: $secret);
 *     $limiter->attempt($accountId)->allowed;
 *
 * References: kariricode/contract 2.11.0 (Resilience\RateLimiter); ADR-002; ADR-003; ADR-005; SPEC-001 §3.
 */
final readonly class RateLimiter implements RateLimiterContract
{
    private const string NAME = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    /** @throws ConfigurationException 8332 when the name cannot be part of a storage key */
    public function __construct(
        private string $name,
        private Algorithm $algorithm,
        private QuotaPolicy $quotas,
        private RateLimitStore $store,
        private KeySecret $secret,
        private FailureMode $onStoreFailure = FailureMode::FailClosed,
        private ?EventDispatcherInterface $events = null,
    ) {
        if (preg_match(self::NAME, $name) !== 1) {
            throw ConfigurationException::invalidName('limiter name');
        }
    }

    /** @throws ValidationException 8300 when $cost < 1, 8301 when it exceeds capacityFor($key) */
    #[\Override]
    public function attempt(string $key, int $cost = 1): RateLimitResult
    {
        if ($cost < 1) {
            throw ValidationException::invalidCost();
        }

        $started = (int) hrtime(true);
        $digest = $this->secret->digest($key);
        $result = $this->decide(key: $key, digest: $digest, cost: $cost);

        $this->events?->dispatch(new RateLimitEvaluated(
            limiter: $this->name,
            algorithm: $this->algorithm->name(),
            keyDigest: substr($digest, 0, 16),
            cost: $cost,
            result: $result,
            durationNs: (int) hrtime(true) - $started,
        ));

        return $result;
    }

    #[\Override]
    public function peek(string $key): RateLimitResult
    {
        return $this->decide(key: $key, digest: $this->secret->digest($key), cost: 0);
    }

    /** @throws StoreUnavailableException 8310–8312 when the store cannot delete the state */
    #[\Override]
    public function reset(string $key): void
    {
        $this->store->clear($this->storageKey($this->secret->digest($key)));
    }

    /** Largest cost attempt() can ever admit for $key now; check it to avoid 8301 (E-034). */
    public function capacityFor(string $key): int
    {
        return $this->algorithm->capacity($this->quotas->quotaFor($key));
    }

    private function decide(string $key, string $digest, int $cost): RateLimitResult
    {
        $quota = $this->quotas->quotaFor($key);
        $capacity = $this->algorithm->capacity($quota);
        if ($cost > $capacity) {
            throw ValidationException::costAboveCapacity();
        }

        try {
            return $this->store->evaluate(
                key: $this->storageKey($digest),
                algorithm: $this->algorithm,
                quota: $quota,
                cost: $cost,
            );
        } catch (StoreUnavailableException $failure) {
            $this->events?->dispatch(new RateLimitStoreFailed(
                limiter: $this->name,
                mode: $this->onStoreFailure,
                failure: $failure::class,
                code: $failure->getCode(),
            ));

            return RateLimitResult::degraded(
                allowed: $this->onStoreFailure === FailureMode::FailOpen,
                limit: $capacity,
            );
        }
    }

    private function storageKey(string $digest): string
    {
        return sprintf('rl:%s:%s:%s', $this->name, $this->algorithm->name(), $digest);
    }
}
