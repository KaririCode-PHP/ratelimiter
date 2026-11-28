# Changelog

## [4.0.0] — Unreleased

Rewrite of 3.1 against Spec V4.3.3 / ARFA 1.3, implementing `KaririCode\Contract\Resilience\RateLimiter` from `kariricode/contract` 2.11. 3.1 could not run (see Fixed); this list is the upgrade guide.

### Breaking
- Implements the contract's `RateLimiter`; results expose `allowed`, `limit`, `remaining`, `retryAfter`, `resetAfter` as properties.
- Requires `kariricode/contract` ^2.11 (not on Packagist yet; see README §2).
- `RateLimiter(name, algorithm, quotas, store, secret, onStoreFailure, events)`; the `namespace` parameter is gone. `secret` is a required `KeySecret` (≥ 32 bytes) that keys every key digest.
- `check()` → `peek()`. `attemptBulk()` removed: it consumed partially when a later key was denied.
- Denials never throw: `throwOnExceeded` and `RateLimitExceededException` removed.
- `LeakyBucketAlgorithm` → `Gcra`; algorithm classes drop the `Algorithm` suffix.
- Storage key `rl:{name}:{algorithm}:{HMAC-SHA-256}`: 3.1 counters are ignored.
- Exceptions: abstract `RateLimiterException` with four final classes, one contract family each — `ValidationException`, `ConfigurationException`, `StoreUnavailableException` (Runtime), `UnknownLimiterException` (NotFound). Codes are integers in the ecosystem range 8300–8399 with a `[RL_83xx]` message prefix; messages never repeat the rejected value.
- `RateLimiterServiceProvider` implements `KaririCode\Contract\DI\ServiceProvider`.
- Array configuration and `RateLimiterConfigValidator` removed; quotas are `Quota` objects.

### Fixed
- Compile error: property hooks on the readonly `RateLimitResult` (now Spec erratum E-040).
- `RedisRateLimitStorage` wrote to a readonly property on every call.
- phpredis `eval`/`evalSha` called with a wrong signature; the NOSCRIPT fallback could never run.
- Default namespace built from dotted limiter names was rejected by the validator (boot failure).
- `check()` read the wrong Redis type for fixed window, sliding window and sliding log.
- Negative `remaining` from the sliding window broke every denial above the limit.
- `CacheRateLimitStorage` could never be constructed.
- Application clock inside scripts; fixed 3600 s token-bucket TTL; keys derived inside Lua (Cluster); sliding-log member collisions; implicitly nullable parameters (deprecated in PHP 8.4).

### Removed (and where it lives now)
- Metrics collector, Prometheus export, event subscriber → Observability consumes `RateLimitEvaluated`.
- `RateLimitResultSerializer`, `toJson()` → `Integration\Http\RateLimitHeaders`; other formats belong to consumers.
- `RateLimitFlowStep`, `AsyncRateLimiter` → ProcessorPipeline decorator typed against the contract.
- `CacheRateLimitStorage`, `PipelineCapable`, `LuaScriptCapable`, `RedisPipeline` → `RateLimitStore` port.
- `#[RateLimit]`, `#[RateLimitBy]` (no reader existed), `AlgorithmType` (unmeasured figures), `AdaptiveStrategy` (unused).

### Added
- `Gcra`; stateless `AdaptiveQuota` with the `LoadSignal` port; `FailureMode`; PSR-14 events; IETF `RateLimit`/`RateLimit-Policy` fields; `RateLimiterRegistry`; `RateLimiter::capacityFor()`; Lua↔PHP equivalence suite; conformance suite.
- `KeySecret`: keyed digests (HMAC-SHA-256) for storage keys and events; the secret stays out of debug output, traces and serialization.
- `InMemoryStore` evicts expired keys and implements `Countable`.
- Quality gate as in KC CircuitBreaker: `composer complexity` (with a shrink-only baseline and the named-argument rule), `composer security` (validate, secret scan with self-test, audit, fail-closed group), `composer sbom`; GitHub Actions against Redis 5.0 and 7.4.
