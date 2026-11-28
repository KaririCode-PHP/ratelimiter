# SPEC-001: kariricode/rate-limiter 4.0.0

| Field | Value |
|---|---|
| Status | Implemented — quality evidence PENDING ([QD-V433](../quality/QD-V433-COMPLIANCE.md)) |
| Version | 4.0.0 |
| Date | 2026-10-02 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Governing documents | KaririCode Spec V4.3.3 · ARFA 1.3 (level 1) · OWASP ASVS 5.0 (level 2) · kariricode/contract ^2.11 |
| Decisions | ADR-001 · ADR-002 · ADR-003 · ADR-004 · ADR-005 · ADR-006 · ADR-007 |

## 1. Scope

The component decides, without blocking, whether the work identified by a key may proceed now, and keeps the state of that decision in Redis so every PHP process and server shares it. It provides five admission rules, two stores, three quota policies, a PSR-15 middleware and PSR-14 events.

Out of scope: queuing or delaying work (the caller decides what a denial means), concurrency limits (in-flight counting), metrics computation (Observability consumes the events), and multi-key atomic limits (G-07).

## 2. Terminology

| Term | Meaning |
|---|---|
| key | caller-chosen partition, e.g. an account ID or client address; never stored in clear |
| cost | units one request consumes; `attempt()` requires `cost ≥ 1` |
| need | `max(cost, 1)`: a peek (`cost = 0`) is evaluated as a one-unit request |
| capacity | largest cost a request can ever be admitted with: `burst` for buckets, `limit` for windows |
| quota | `limit` units per `period`, with bursts up to `burst` (`Quota`) |
| retryAfter | time until the same request can succeed, assuming no other traffic |
| resetAfter | time until the quota is fully restored, assuming no other traffic |
| degraded | the store did not answer and `FailureMode` decided (ADR-003) |

Times inside algorithms are integer milliseconds; the public decision rounds them up to whole seconds.

## 3. Public API

### 3.1 Contract (`kariricode/contract` ^2.11)

| Interface | Member | Semantics |
|---|---|---|
| `Resilience\RateLimiter` | `attempt(string $key, int $cost = 1): RateLimitDecision` | consumes `cost` units when allowed, nothing when denied |
| | `peek(string $key): RateLimitDecision` | answers for one unit, consumes nothing, emits no evaluation event |
| | `reset(string $key): void` | restores the full quota; throws when the store is unavailable |
| `Resilience\RateLimitDecision` | `bool $allowed { get; }` | the admission |
| | `int $limit { get; }` | capacity under the quota applied |
| | `int $remaining { get; }` | whole units left after this decision, `0 ≤ remaining ≤ limit` |
| | `int $retryAfter { get; }` | seconds; `0` when allowed, `≥ 1` when denied |
| | `int $resetAfter { get; }` | seconds until the full quota is back |

### 3.2 Component API

| Type | Construction | Notes |
|---|---|---|
| `Core\RateLimiter` | `(name, algorithm, quotas, store, secret, onStoreFailure = FailClosed, events = null)`; `capacityFor(key)` | `name` matches `[a-z0-9][a-z0-9_-]{0,63}` (RL-8332); `capacityFor()` is the query that avoids RL-8301 (E-034) |
| `ValueObject\KeySecret` | `(string $secret)` | at least 32 bytes (RL-8334); `digest(key)` is HMAC-SHA-256; the value never leaves the object (ADR-005) |
| `ValueObject\RateLimitResult` | `allowed()`, `denied()`, `degraded()` | adds `bool $degraded` to the contract |
| `ValueObject\Quota` | `of(limit, periodSeconds, burst = limit)`, `perSecond/perMinute/perHour/perDay`, `scaled(factor)` | every value ≥ 1 (RL-8330); a scale factor finite and above 0 (RL-8331) |
| `Core\RateLimiterRegistry` | `new RateLimiterRegistry(api: $a, login: $b)` | `get()` throws RL-8320 for unknown names |
| `Provider\RateLimiterServiceProvider` | `(Closure(): RateLimiterRegistry)` | implements the contract's `DI\ServiceProvider`; binds the registry as a lazy singleton |
| `Integration\Http\RateLimitMiddleware` | `(limiter, keyOf, headers, responses, streams, cost = 1)` | typed against the contract; `cost ≥ 1` (RL-8337) |
| `Integration\Http\RateLimitHeaders` | `(policy, windowSeconds, legacy = false)` | policy name as above (RL-8332); `windowSeconds ≥ 1` (RL-8336) |

## 4. Admission rules

Common to all rules: `need = max(cost, 1)`; state is persisted only when `cost > 0` and the request is allowed; at every write the key's TTL equals `resetAfter + 1000 ms`, the instant from which the stored state answers exactly like a fresh key (verified in `AlgorithmContractTest`).

### 4.1 TokenBucket (`token_bucket`)

Capacity `C = burst`, refill rate `r = limit / period` units per ms. Fresh state: `tokens = C`.

| Quantity | Definition |
|---|---|
| refill | `tokens' = min(C, tokens + max(0, now − ts) · r)` |
| admission | `tokens' + 10⁻⁹ ≥ need`; then `tokens'' = max(0, tokens' − cost)`, `ts = now` |
| remaining | `⌊tokens'' + 10⁻⁹⌋` |
| retryAfter | `⌈(need − tokens') / r⌉` |
| resetAfter | `⌈(C − tokens'') / r⌉` |

### 4.2 Gcra (`gcra`)

Generic Cell Rate Algorithm, virtual-scheduling form (ITU-T I.371). Emission interval `T = period / limit`, tolerance `τ = burst · T`, theoretical arrival time `tat' = max(now, tat)`.

| Quantity | Definition |
|---|---|
| admission | `tat' + need · T − τ ≤ now`; then `tat'' = tat' + cost · T` |
| remaining | `max(0, ⌊(τ − (tat'' − now)) / T⌋)` |
| retryAfter | `⌈tat' + need · T − τ − now⌉` |
| resetAfter | `⌈tat'' − now⌉` |

With `burst = 1` requests are spaced exactly `T` apart.

### 4.3 FixedWindow (`fixed_window`)

Window index `w = ⌊now / period⌋`, time left `left = (w + 1) · period − now`; `count` is reset when the stored window differs from `w`.

| Quantity | Definition |
|---|---|
| admission | `count + need ≤ limit`; then `count' = count + cost` |
| remaining | `max(0, limit − count')` |
| retryAfter | `left` |
| resetAfter | `left` if `count' > 0`, else `0` |

Up to `2 · limit` units can pass within a few milliseconds across a boundary (`AlgorithmEdgeCasesTest`).

### 4.4 SlidingWindow (`sliding_window`)

Counters `current` (window `w`) and `previous` (window `w − 1`), rolled forward when the stored window is `w − 1` and cleared when it is anything else. Estimate `e = previous · left / period + current`.

| Quantity | Definition |
|---|---|
| admission | `e + need ≤ limit + 10⁻⁹`; then `current += cost` |
| remaining | `max(0, ⌊limit − e⌋)` after the admission |
| retryAfter | with `room = limit − need − current`: `left − room · period / previous` if `room ≥ 0` and `previous > 0`; else `left + max(0, period · (1 − (limit − need) / current))`; rounded up |
| resetAfter | `left + period` if `current > 0`; `left` if only `previous > 0`; else `0` |

The estimate assumes the previous window's traffic was evenly spread; `retryAfter` is exact under that assumption, and never more than 1 ms late (seeded property check).

### 4.5 SlidingWindowLog (`sliding_log`)

One timestamp per admitted unit; entries stamped at or before `now − period` are dropped on every call.

| Quantity | Definition |
|---|---|
| admission | `n + need ≤ limit`, `n` = entries in the trailing period; then `cost` entries at `now` |
| remaining | `max(0, limit − n')` |
| retryAfter | the `(n + need − limit)`-th oldest entry `+ period − now` |
| resetAfter | newest entry `+ period − now`, or `0` when empty |

Exact, at O(limit) memory per key. Redis members are `{nonce}:{i}` with a 16-hex nonce from `random_bytes(8)` per request, so requests in the same millisecond never overwrite each other.

### 4.6 Numeric model

Both executors compute in IEEE-754 doubles (Lua 5.1 numbers; the PHP reference casts explicitly) and convert to integers only at the reply, so they round alike. The token bucket and sliding window compare small magnitudes, where their `10⁻⁹` tolerance absorbs refill rounding. GCRA compares absolute millisecond timestamps (about 1.8 × 10¹²), whose spacing as doubles is about 2.4 × 10⁻⁴ ms: its `10⁻⁶` tolerance is below that resolution, so a decision exactly at a boundary may differ from real-number arithmetic by less than one millisecond — identically in Lua and PHP.

## 5. Execution

### 5.1 Script protocol

`KEYS[1]` is the only key a script touches; `ARGV` is `Algorithm::arguments()`, and every argument is read; the clock is `redis.call('TIME')`, read once; the reply is `{allowed, remaining, retryAfterMs, resetAfterMs}` as integers. `AlgorithmContractTest` checks the key and argument rules on the script text.

### 5.2 RedisStore

`EVALSHA`, then `EVAL` on NOSCRIPT; error replies, malformed replies and connection failures become `StoreUnavailableException` (ADR-002). Requirements: ext-redis ≥ 6.0, Redis ≥ 5.0, a connection without `OPT_SERIALIZER`. `clear()` is a single `DEL`.

On coroutine runtimes (ARFA level 2) a `\Redis` connection must not be shared by concurrent coroutines: build one store per borrowed connection.

### 5.3 InMemoryStore

Runs `Algorithm::evaluate()` over process memory with a PSR-20 clock: exact and, under a frozen clock, deterministic. It is not shared between processes — under PHP-FPM every request would start with a full quota. Only admitted consumption is stored; expired entries are swept whenever the map reaches twice its size after the previous sweep (at least 1024 entries), so memory stays within about twice the keys written during one TTL at amortised O(1) cost. `count()` reports the entries held (G-10, closed).

## 6. Storage

| Rule | Redis type | Fields |
|---|---|---|
| `token_bucket` | hash | `tokens`, `ts` |
| `gcra` | string | theoretical arrival time |
| `fixed_window` | hash | `window`, `count` |
| `sliding_window` | hash | `window`, `current`, `previous` |
| `sliding_log` | sorted set | member `{nonce}:{i}`, score = ms |

Key: `rl:{limiter}:{algorithm}:{HMAC-SHA-256(secret, key)}` — 64 hex digits (ADR-002, ADR-005). Numbers written from Lua keep full double precision. A peek or a denial writes nothing, except that the log's pruning of expired entries runs on every call; it changes no answer, and a log emptied by pruning disappears.

## 7. Quota policies

| Policy | Rule |
|---|---|
| `FixedQuota` | the same `Quota` for every key |
| `TieredQuota` | `tiers[tierOf(key)]`, read on every call; unknown tiers get `fallback`, which must exist (RL-8333) and should be the most restrictive tier |
| `AdaptiveQuota` | `base.quotaFor(key).scaled(1 − (1 − floor) · p)`, with pressure `p` clamped to `[0, 1]`, non-finite readings counted as `1`, and `floor ∈ (0, 1]` (RL-8335); stateless |

`scaled()` floors `limit` and `burst` and never goes below 1. Under saturation, costs above `floor × capacity` become caller errors (RL-8301), so keep request costs at or below that.

## 8. Failure model and error codes

Denials are values (`allowed: false`). Exceptions are reserved for caller and configuration errors, an unknown registry name, and a `reset()` that could not run. Codes come from 8300–8399, the block CODE-BLOCKS.md of kariricode/exception registers for the RateLimiter under the prefix RL; they are the cases of `RlCode`, and `$e->errorCode` carries the case. Each exception extends the kariricode/exception base of exactly one family of kariricode/contract 2.11 (Spec V4.3.3 §8.4, ADR-007, ADR-009). Messages start with `[RL_83xx]`, name the setting and the rule, and never repeat the rejected value (E-047).

| Code | Class (family) | Factory | Raised when |
|---|---|---|---|
| RL-8300 | `ValidationException` (Validation) | `invalidCost` | `attempt()` with a cost below 1 |
| RL-8301 | `ValidationException` (Validation) | `costAboveCapacity` | `cost > capacityFor(key)`, before the store is touched |
| RL-8302 | `ValidationException` (Validation) | `invalidDecision` | `RateLimitResult` with limit < 1, remaining outside [0, limit] or a negative reset |
| RL-8310 | `StoreUnavailableException` (Runtime) | `unreachable` | connection error or timeout; `previous` is the `RedisException` |
| RL-8311 | `StoreUnavailableException` (Runtime) | `commandRejected` | Redis error reply; only its leading class (`WRONGTYPE`, `OOM`…) is kept |
| RL-8312 | `StoreUnavailableException` (Runtime) | `malformedReply` | reply is not four integers |
| RL-8320 | `UnknownLimiterException` (NotFound) | `notRegistered` | `RateLimiterRegistry::get()` of an unregistered name; `has()` avoids it (E-036) |
| RL-8330 | `ConfigurationException` (Configuration) | `invalidQuota` | quota limit, period or burst below 1 |
| RL-8331 | `ConfigurationException` (Configuration) | `invalidScaleFactor` | `Quota::scaled()` with a factor that is not finite and above 0 |
| RL-8332 | `ConfigurationException` (Configuration) | `invalidName` | limiter or header policy name |
| RL-8333 | `ConfigurationException` (Configuration) | `invalidTiers` | the fallback tier is not defined |
| RL-8334 | `ConfigurationException` (Configuration) | `weakSecret` | a `KeySecret` shorter than 32 bytes |
| RL-8335 | `ConfigurationException` (Configuration) | `invalidFloor` | an `AdaptiveQuota` floor outside (0, 1] |
| RL-8336 | `ConfigurationException` (Configuration) | `invalidWindow` | a `RateLimitHeaders` window below 1 second |
| RL-8337 | `ConfigurationException` (Configuration) | `invalidCostSetting` | a `RateLimitMiddleware` cost below 1 |

Sub-ranges: 8300–8309 Validation, 8310–8319 Runtime, 8320–8329 NotFound, 8330–8339 Configuration; the rest is reserved. 8300, 8301 and 8310–8320 keep the meaning kariricode/contract 2.10.1 documents. `StoreUnavailableException` never escapes `attempt()` or `peek()`: `FailureMode` answers instead (ADR-003). It is a `\RuntimeException`, as the contract's `reset()` declares.

## 9. HTTP mapping

Fields from draft-ietf-httpapi-ratelimit-headers-11 (May 2026, work in progress), isolated in `RateLimitHeaders`:

| Field | Value |
|---|---|
| `RateLimit-Policy` | `"{policy}";q={limit};w={windowSeconds}` |
| `RateLimit` | `"{policy}";r={remaining};t={t}` — `t = resetAfter` when allowed; `t = retryAfter` when denied, because the draft (§6) says `Retry-After` should not point earlier than the end of the effective window |
| `Retry-After` | on denials only, in seconds (RFC 9110 §10.2.3) |
| `X-RateLimit-Limit`, `X-RateLimit-Remaining` | only with `legacy: true`; no `X-RateLimit-Reset`, whose meaning varies between implementations |

A denial is `429` (RFC 6585 §4) with an RFC 9457 body: `type: about:blank`, `title: Too Many Requests`, `status`, `detail`. The draft defines a `quota-exceeded` problem type with a `violated-policies` member; adopting it waits for the IANA registration (G-06).

Partition keys come from `keyOf`. Use `REMOTE_ADDR` or a trusted-proxy resolver; a raw `X-Forwarded-For` lets a client buy a fresh quota per request (`RateLimitMiddlewareTest`).

## 10. Observability

| Event | Fields |
|---|---|
| `RateLimitEvaluated` | `limiter`, `algorithm`, `keyDigest` (first 16 hex digits of the keyed digest, ADR-005), `cost`, `result`, `durationNs` |
| `RateLimitStoreFailed` | `limiter`, `mode`, `failure` (exception class), `code` |

Exactly one `RateLimitEvaluated` per `attempt()`, including degraded ones; `RateLimitStoreFailed` precedes it when the store failed. Dispatch is synchronous. No exception message reaches an event.

## 11. ARFA 1.3 and ASVS 5.0

| ARFA principle | Level 1 requirement | How it is met |
|---|---|---|
| P1 Immutable State | required | `final readonly` values and events; pure `evaluate()` |
| P2 Reactive Flow | level 2 | not provided; a ProcessorPipeline decorator (G-02) |
| P3 Adaptive Context | level 2 | `AdaptiveQuota` + `LoadSignal`, stateless |
| P4 Protocol Agnosticism | required | HTTP in `Integration/Http` only; phpredis in `RedisStore` only |
| P5 Continuous Observability | required | §10 |

State safety for persistent runtimes: no static properties anywhere in `src/` (SourceConformanceTest); `RateLimiter` holds no per-request state and can be a shared singleton; see §5.2 for connections.

ASVS level 2 is declared for the component as the mechanism behind these requirements; verifying them remains the application's job:

| Requirement | Level | Role of this component |
|---|---|---|
| V2.4.1 anti-automation controls against excessive calls, quota exhaustion and costly operations | 2 | the control itself |
| V6.3.1 controls against credential stuffing and brute force | 1 | the limiter behind Authenticator's attempt counting |
| V6.1.1 documentation of rate-limiting configuration | 1 | README §9 and this section list every setting; the application documents its own values |

Security notes: fail closed by default (ADR-003); raw keys are never stored or emitted, and their digests are keyed (ADR-005); messages never repeat rejected input (E-047, ADR-007); randomness from `random_bytes()`; no `unserialize()`, no shell, no dynamic code. The threat model, the fail-closed suite and the supply-chain checklist are in [THREAT-MODEL](../security/THREAT-MODEL.md).

## 12. Property hooks on readonly classes (E-040)

The first version of this specification proposed an erratum: the Spec's Value Object example declared a `get` hook inside a `final readonly class`, which PHP 8.4 rejects at compile time. Spec V4.3.3 made it binding as **E-040**: no hook on a `readonly` property; a value object exposes derived values through query methods, and the alternative form with hooks lives in a `final class` whose stored properties are `readonly` one by one.

Evidence, PHP 8.4.26 in this repository's toolchain:

```php
final readonly class Email
{
    public function __construct(public string $address) {}
    public string $domain { get => substr(strrchr($this->address, '@'), 1); }
}
// PHP Fatal error:  Hooked properties cannot be readonly
```

This component declares no hooks (SourceConformanceTest). `RateLimitResult` satisfies the contract's `{ get; }` properties with readonly promoted properties, which PHP 8.4 accepts. 3.1's `RateLimitResult` failed to load for this reason. The Template component's quality report lists `get` hooks on readonly classes (`RenderResult::$mimeType`, `TemplateSource::$cacheKey`) and should be checked against E-040.

## 13. Gaps

| ID | Gap | Status |
|---|---|---|
| **G-01** | `kariricode/contract` 2.11.0 published | closed — 2.11.0 and 2.12.x are on Packagist; `composer.lock` resolves from Packagist and is committed (ADR-008) |
| **G-02** | Consumers typed against the port | closed — Authenticator, DataFlow, Observability and ProcessorPipeline type against `Resilience\RateLimiter` in their own packages; applications that build limiters pass a `KeySecret` (ADR-005) |
| **G-03** | `composer complexity` with the tool the ecosystem uses | closed — the ecosystem's `tools/complexity.php`, the cognitive-complexity rule in PHPStan and the named-argument rule in the conformance suite (ADR-008) |
| **G-04** | Error codes checked against the ecosystem map | closed — 8300–8399, checked against CODE-BLOCKS.md by `CodeBlockRegistryTest` (§8, ADR-009) |
| **G-05** | Keyed digests for storage keys and event digests | closed — HMAC-SHA-256 with `KeySecret` (ADR-005) |
| **G-06** | Adopt the draft's `quota-exceeded` problem type and `violated-policies` | open — the registration is still pending in the draft |
| **G-07** | Atomic multi-key limit, replacing 3.1's `attemptBulk()` | open — needs keys in one hash slot and a combined script; the Authenticator charges two limiters in sequence meanwhile |
| **G-08** | Measure throughput and latency | open — no figure has been measured, so none is published |
| **G-09** | Jitter on the effective window (draft §8.5) | open — clients told the same `t` can return together |
| **G-10** | Eviction in `InMemoryStore` | closed — expired keys are swept as the map doubles (§5.3) |

## 14. File inventory

| Area | Files |
|---|---|
| `src/` | 33: Contract 4, ValueObject 5, Core 3, Core/Algorithm 5, Core/Store 2, Core/Policy 3, Enum 1, Event 2, Exception 5 (`RlCode` and four exceptions), Integration/Http 2, Provider 1 |
| `tests/` | 19: Support 4, Unit 11, Integration 1, Conformance 3 |
| `tools/` | 4: the ecosystem complexity checker and its baseline, secret scan, SBOM |
| `docs/` | 13: the documentation map, nine ADRs, this SPEC, QD-V433, the threat model |
| `.github/workflows/` | 1: CI, the gates against Redis 7.4, the suites against Redis 5.0 and on PHP 8.5 with the lowest dependencies |
| root | README, CHANGELOG, CONTRIBUTING, LICENSE, SECURITY, composer.json, composer.lock, devkit.php and the tool configurations |

## 15. References

- ITU-T Recommendation I.371 — Generic Cell Rate Algorithm.
- Redis documentation — *Scripting with Lua*, *EVAL*, Redis Cluster specification.
- draft-ietf-httpapi-ratelimit-headers-11, *RateLimit header fields for HTTP*, IETF, May 2026 (work in progress).
- RFC 2104 (HMAC) · RFC 6585 §4 · RFC 9110 §10.2.3 · RFC 9457 · RFC 9651 (Structured Field Values).
- OWASP ASVS 5.0 (V2.4, V6.1, V6.3) · OWASP Top 10:2025.
- PHP 8.4 property hooks RFC · PSR-14 · PSR-15 · PSR-20.
- KaririCode Spec V4.3.3 (§8.4, §13, §17, §18, §29, §31, §32; errata E-034, E-036, E-040, E-044, E-047) · ARFA 1.3.
- kariricode/contract 2.11.0: SPEC-001 §2.2–§2.3 and §8.4–§8.5; ADR-004 and ADR-005.
