# KaririCode\RateLimiter

Atomic, distributed rate limiting for PHP 8.4. Each decision is one Redis script over one key, timed by the Redis clock; the same rules run in PHP for tests and single-process workers. Implements the ecosystem port `KaririCode\Contract\Resilience\RateLimiter`.

| Package | ARFA | ASVS | Spec | Errors |
|---|---|---|---|---|
| `kariricode/rate-limiter` 4.0.0 | 1.3 · level 1 | 5.0 · level 2 | V4.3.3 | RL 8300–8399 |

## 1. Why

Version 3.1 could not run (compile error in `RateLimitResult`, wrong phpredis calls, provider failing at boot — see CHANGELOG), and every consumer in the ecosystem reached it through duck typing. 4.0.0 implements the typed port from `kariricode/contract`, keeps all state in Redis so decisions hold under PHP-FPM, returns denials as values and fails closed by default.

## 2. Installation

```bash
composer require kariricode/rate-limiter
```

PHP ^8.4, `kariricode/contract` ^2.11 (the `Resilience` ports, the exception families and the DI interfaces) and `kariricode/exception` ^2.0.2 (the family bases and the code table). `RedisStore` needs ext-redis ≥ 6.0 and Redis ≥ 5.0 (scripts read `TIME`, which needs effects replication; CI runs the Redis suite on 5.0.14 and 7.4).

Every limiter needs a `KeySecret`: at least 32 bytes, the same in every process that shares the store, kept outside the code (e.g. `bin2hex(random_bytes(32))` in the environment). It keys the digests that replace raw keys in Redis and in events.

## 3. Quick Start

```php
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\Store\RedisStore;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;

$redis = new \Redis();
$redis->connect('127.0.0.1', 6379);

$limiter = new RateLimiter(
    name: 'api',
    algorithm: new TokenBucket(),
    quotas: new FixedQuota(Quota::perMinute(600, burst: 60)),
    store: new RedisStore($redis),
    secret: new KeySecret((string) getenv('RATE_LIMIT_SECRET')),
);

$decision = $limiter->attempt($accountId);

if (!$decision->allowed) {
    // Retry in $decision->retryAfter seconds; nothing was consumed.
}
```

`peek()` answers the same question without consuming; `reset()` restores the quota; `capacityFor($key)` is the largest cost `attempt()` can ever admit for that key.

## 4. Algorithms

| Class | Capacity | State per key | Use when | Watch out |
|---|---|---|---|---|
| `TokenBucket` | burst | hash | APIs that tolerate short bursts | — |
| `Gcra` | burst | one number | smooth traffic; `burst: 1` spaces requests evenly | — |
| `FixedWindow` | limit | hash | cheap internal limits | up to 2× limit across a window boundary |
| `SlidingWindow` | limit | hash | strict public APIs | estimate assumes the previous window was evenly spread |
| `SlidingWindowLog` | limit | sorted set | exact counting (audit, MFA) | memory grows with the limit |

No throughput figures are published: none has been measured yet (SPEC-001 G-08).

## 5. Stores

- `RedisStore(\Redis)` — atomic across processes and servers; EVALSHA with EVAL fallback; Redis Cluster safe (one key per script). Use a connection without `OPT_SERIALIZER`, and one connection per coroutine on persistent runtimes.
- `InMemoryStore(ClockInterface)` — exact PHP reference for tests, CLI and single-process workers. Not shared: under PHP-FPM every request would start with a full quota. Expired keys are evicted as the map grows, so memory stays within about twice the keys written during one TTL.

## 6. Quota Policies

```php
use KaririCode\RateLimiter\Core\Policy\AdaptiveQuota;
use KaririCode\RateLimiter\Core\Policy\TieredQuota;

$plans = new TieredQuota(
    tiers: ['free' => Quota::perHour(100), 'pro' => Quota::perHour(10_000)],
    tierOf: fn(string $accountId): string => $accounts->planOf($accountId),
    fallback: 'free',
);

$adaptive = new AdaptiveQuota(base: $plans, signal: $loadSignal, floor: 0.25);
```

Unknown tiers fall back to the most restrictive tier. `AdaptiveQuota` is stateless and reads a `LoadSignal` on every call — ARFA P3, meaningful on level-2 runtimes (Swoole, RoadRunner, FrankenPHP workers).

## 7. HTTP Integration

```php
use KaririCode\RateLimiter\Integration\Http\RateLimitHeaders;
use KaririCode\RateLimiter\Integration\Http\RateLimitMiddleware;

$middleware = new RateLimitMiddleware(
    limiter: $limiter,
    keyOf: static function (ServerRequestInterface $request): string {
        $address = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($address) ? $address : 'unknown';
    },
    headers: new RateLimitHeaders(policy: 'api', windowSeconds: 60),
    responses: $psr17Factory,
    streams: $psr17Factory,
);
```

Responses carry `RateLimit-Policy` and `RateLimit` (draft-ietf-httpapi-ratelimit-headers-11, not yet an RFC). Denials are `429` with `Retry-After` and an RFC 9457 problem body, and their `RateLimit` window `t` ends with `Retry-After` (draft §6); `legacy: true` adds `X-RateLimit-Limit`/`X-RateLimit-Remaining`. Never key on raw `X-Forwarded-For`: clients forge it to get a fresh quota per request.

## 8. Observability

Every `attempt()` dispatches `RateLimitEvaluated` (limiter, algorithm, the first 16 hex digits of the keyed digest, cost, result, duration in ns); store failures dispatch `RateLimitStoreFailed`. Raw keys never leave the limiter. With KaririCode\Observability:

```php
use KaririCode\RateLimiter\Event\RateLimitEvaluated;

$dispatcher->addListener(RateLimitEvaluated::class, function (RateLimitEvaluated $event) use ($registry): void {
    $registry->increment('rate_limit.decisions', 1.0, [
        'limiter' => $event->limiter,
        'outcome' => $event->result->allowed ? 'allowed' : 'denied',
    ]);
});
```

## 9. Configuration

```php
use KaririCode\RateLimiter\Core\Algorithm\SlidingWindowLog;
use KaririCode\RateLimiter\Core\RateLimiterRegistry;
use KaririCode\RateLimiter\Enum\FailureMode;
use KaririCode\RateLimiter\Provider\RateLimiterServiceProvider;

$provider = new RateLimiterServiceProvider(static function (): RateLimiterRegistry {
    $redis = new \Redis();
    $redis->connect('127.0.0.1', 6379);
    $store = new RedisStore($redis);
    $secret = new KeySecret((string) getenv('RATE_LIMIT_SECRET'));

    return new RateLimiterRegistry(
        api: new RateLimiter(
            name: 'api',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(600, burst: 60)),
            store: $store,
            secret: $secret,
            onStoreFailure: FailureMode::FailOpen,
        ),
        login: new RateLimiter(
            name: 'login',
            algorithm: new SlidingWindowLog(),
            quotas: new FixedQuota(Quota::of(5, 900)),
            store: $store,
            secret: $secret,
        ),
    );
});
```

The provider implements `KaririCode\Contract\DI\ServiceProvider`. `FailureMode::FailClosed` (default) denies while the store is down; choose `FailOpen` only for limiters that do not protect a security path.

## 10. Error Codes

Codes come from block 8300–8399, which CODE-BLOCKS.md of `kariricode/exception` registers for the RateLimiter under the prefix RL. `$e->errorCode` is the `RlCode` case and `getCode()` its integer; messages start with `[RL_83xx]` and never repeat the rejected value (Spec V4.3.3 E-047). Each exception extends the `kariricode/exception` base of one family of `kariricode/contract` 2.11 (ADR-009).

| Code | `RlCode` case | Exception (family) | Factory | Meaning |
|---|---|---|---|---|
| RL-8300 | `InvalidCost` | `ValidationException` (Validation) | `invalidCost` | `attempt()` with a cost below 1 |
| RL-8301 | `CostAboveCapacity` | `ValidationException` (Validation) | `costAboveCapacity` | the cost can never be admitted; check `capacityFor()` first |
| RL-8302 | `InvalidDecision` | `ValidationException` (Validation) | `invalidDecision` | a `RateLimitResult` outside its invariants |
| RL-8310 | `StoreUnreachable` | `StoreUnavailableException` (Runtime) | `unreachable` | connection error or timeout |
| RL-8311 | `CommandRejected` | `StoreUnavailableException` (Runtime) | `commandRejected` | Redis error reply (only its class is kept) |
| RL-8312 | `MalformedReply` | `StoreUnavailableException` (Runtime) | `malformedReply` | unexpected script reply |
| RL-8320 | `UnknownLimiter` | `UnknownLimiterException` (NotFound) | `notRegistered` | registry lookup of an unregistered name |
| RL-8330 | `InvalidQuota` | `ConfigurationException` (Configuration) | `invalidQuota` | quota limit, period or burst below 1 |
| RL-8331 | `InvalidScaleFactor` | `ConfigurationException` (Configuration) | `invalidScaleFactor` | `Quota::scaled()` factor not finite and above 0 |
| RL-8332 | `InvalidName` | `ConfigurationException` (Configuration) | `invalidName` | limiter or header policy name |
| RL-8333 | `InvalidTiers` | `ConfigurationException` (Configuration) | `invalidTiers` | the fallback tier is not defined |
| RL-8334 | `WeakSecret` | `ConfigurationException` (Configuration) | `weakSecret` | `KeySecret` shorter than 32 bytes |
| RL-8335 | `InvalidFloor` | `ConfigurationException` (Configuration) | `invalidFloor` | `AdaptiveQuota` floor outside (0, 1] |
| RL-8336 | `InvalidWindow` | `ConfigurationException` (Configuration) | `invalidWindow` | `RateLimitHeaders` window below 1 second |
| RL-8337 | `InvalidCostSetting` | `ConfigurationException` (Configuration) | `invalidCostSetting` | `RateLimitMiddleware` cost below 1 |

## 11. Ecosystem Position

```
      kariricode/contract ^2.11  Resilience\RateLimiter · RateLimitDecision · Exception\* · DI\*
          ▲ implements                    ▲ typed against
  kariricode/rate-limiter        Authenticator · DataFlow · Observability · ProcessorPipeline
    │ PSR-14 events ───────────▶ Observability (metrics · logs · traces)
    │ PSR-15 middleware ───────▶ HTTP pipelines
    └ \Redis (phpredis) ───────▶ Redis >= 5.0
```

Consumers that only receive the port (DataFlow, ProcessorPipeline, Observability's `RateLimitedLogger`) need nothing from this package. Applications that build limiters pass a `KeySecret` (§2); one limiter per policy, e.g. the Authenticator's IP and principal limiters built with `Quota::of(20, 900)` and `SlidingWindowLog`.

## 12. Architecture

| Path | Files | Role |
|---|---|---|
| `src/Contract` | 4 | ports: Algorithm, RateLimitStore, QuotaPolicy, LoadSignal |
| `src/ValueObject` | 5 | Quota, RateLimitResult, Evaluation, AlgorithmState, KeySecret |
| `src/Core` | 3 | RateLimiter, RateLimiterRegistry, SystemClock |
| `src/Core/Algorithm` | 5 | TokenBucket, Gcra, FixedWindow, SlidingWindow, SlidingWindowLog |
| `src/Core/Store` | 2 | RedisStore, InMemoryStore |
| `src/Core/Policy` | 3 | FixedQuota, TieredQuota, AdaptiveQuota |
| `src/Enum` | 1 | FailureMode |
| `src/Event` | 2 | RateLimitEvaluated, RateLimitStoreFailed |
| `src/Exception` | 5 | RlCode + 4 exceptions on the kariricode/exception bases |
| `src/Integration/Http` | 2 | RateLimitMiddleware, RateLimitHeaders |
| `src/Provider` | 1 | RateLimiterServiceProvider |
| `tests` | 19 | Unit, Integration (Redis), Conformance |
| `tools` | 4 | the ecosystem complexity checker and its baseline, secret scan, SBOM |

Details: [docs/README.md](docs/README.md). Quality gates and measured results: [QD-V433](docs/quality/QD-V433-COMPLIANCE.md). Working on the package: [CONTRIBUTING.md](CONTRIBUTING.md). Security policy: [SECURITY.md](SECURITY.md).

## 13. License

MIT — see [LICENSE](LICENSE).
