# Changelog

## [Unreleased]

## [4.0.0] — 2026-11-27

Rewrite of 3.1 against Spec V4.3.3 / ARFA 1.3, implementing `KaririCode\Contract\Resilience\RateLimiter` from `kariricode/contract` 2.11. 3.1 could not run (see Fixed); this list is the upgrade guide.

### Breaking
- Implements the contract's `RateLimiter`; results expose `allowed`, `limit`, `remaining`, `retryAfter`, `resetAfter` as properties.
- Requires `kariricode/contract` ^2.11 and `kariricode/exception` ^2.0.2.
- `RateLimiter(name, algorithm, quotas, store, secret, onStoreFailure, events)`; the `namespace` parameter is gone. `secret` is a required `KeySecret` (≥ 32 bytes) that keys every key digest.
- `check()` → `peek()`. `attemptBulk()` removed: it consumed partially when a later key was denied.
- Denials never throw: `throwOnExceeded` and `RateLimitExceededException` removed.
- `LeakyBucketAlgorithm` → `Gcra`; algorithm classes drop the `Algorithm` suffix.
- Storage key `rl:{name}:{algorithm}:{HMAC-SHA-256}`: 3.1 counters are ignored.
- Exceptions: four final classes on the `kariricode/exception` 2.0 family bases, one contract family each — `ValidationException` (Validation, `\DomainException`), `ConfigurationException` (Configuration, `\InvalidArgumentException`), `StoreUnavailableException` (Runtime), `UnknownLimiterException` (NotFound, `\OutOfBoundsException`). Codes are `RlCode` cases in block 8300–8399 (prefix RL), as CODE-BLOCKS.md of `kariricode/exception` registers it; `$e->errorCode` is the case and `getCode()` its integer. Messages start with `[RL_83xx]` and never repeat the rejected value (ADR-007, ADR-009).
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
- `RlCode`, the code table, checked against the registry by `CodeBlockRegistryTest`.
- Quality gates through KaririCode Devkit with the committed configs (ADR-008): `composer complexity` (the ecosystem checker), the named-argument rule in the conformance suite, `composer mutation` (one thread), `composer security` (validate, audit of the runtime and toolchain locks, secret scan with self-test, fail-closed group), `composer sbom`; `composer.lock` committed. GitHub Actions run the gates against Redis 7.4 and the suites against Redis 5.0 and on PHP 8.5 with the lowest dependencies.
