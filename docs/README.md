# KaririCode\RateLimiter — Documentation

Where each decision about `kariricode/rate-limiter` 4.0.0 is written down, and how to verify it. The package follows KaririCode Spec V4.3.3 and ARFA 1.3 level 1, and implements `KaririCode\Contract\Resilience\RateLimiter` from `kariricode/contract` ^2.11.

## Architecture

```
          attempt(key, cost) · peek(key) · reset(key) · capacityFor(key)
                          │
     ┌────────────────────▼─────────────────────┐
     │ Core\RateLimiter                          │ name · FailureMode · PSR-14
     │   quota    = QuotaPolicy::quotaFor(key)   │ Fixed · Tiered · Adaptive
     │   capacity = Algorithm::capacity(quota)   │ cost > capacity → RL-8301
     │   key      = rl:{name}:{algorithm}:{HMAC(secret, key)}   (ADR-005)
     └──────────┬──────────────────────┬─────────┘
                │ RateLimitStore       │
     ┌──────────▼─────────┐  ┌─────────▼──────────┐
     │ RedisStore         │  │ InMemoryStore      │
     │ EVALSHA→EVAL · TIME│  │ PHP · PSR-20 clock │
     │ one key per script │  │ tests, CLI         │
     └──────────┬─────────┘  └─────────┬──────────┘
                └──── Algorithm ───────┘
                 script() ≡ evaluate()        (ADR-001)
     store down → FailureMode (default FailClosed) + RateLimitStoreFailed (ADR-003)
     every attempt → RateLimitEvaluated → Observability                   (ADR-004)
     errors → one contract family each, [RL_83xx], no rejected values     (ADR-007)
```

## Documents

| Document | Question it answers |
|---|---|
| [ADR-001](adr/ADR-001-one-rule-two-executors.md) | Why every rule exists twice (Lua and PHP) and what keeps both equal |
| [ADR-002](adr/ADR-002-redis-clock-single-key-noscript.md) | Which clock, which key and which script-loading path Redis uses |
| [ADR-003](adr/ADR-003-fail-closed-by-default.md) | What the limiter answers while the store is down |
| [ADR-004](adr/ADR-004-contract-and-psr14-events.md) | How consumers and Observability couple to the limiter |
| [ADR-005](adr/ADR-005-keyed-key-digests.md) | Why caller keys are digested with a secret, and what happens when it rotates |
| [ADR-006](adr/ADR-006-quality-gate-tooling.md) | Which tools implement the quality gate and how budgets are counted |
| [ADR-007](adr/ADR-007-exception-families.md) | Which contract family each exception belongs to, and what messages may say |
| [SPEC-001](spec/SPEC-001-rate-limiter.md) | Normative behaviour: formulas, keys, errors, HTTP fields, gaps |
| [THREAT-MODEL](security/THREAT-MODEL.md) | Threats, ASVS scope, fail-closed suite, supply-chain checklist |
| [QD-V433](quality/QD-V433-COMPLIANCE.md) | Spec V4.3.3 gate evidence — status **PENDING** |
| [SECURITY](../SECURITY.md) | How to report a vulnerability |

## ARFA 1.3 — declared level 1

| Principle | Status | Evidence |
|---|---|---|
| P1 Immutable State | met | value objects and events are `final readonly`; `Algorithm::evaluate()` is a pure function of state and time |
| P2 Reactive Flow | level 2 | not in this package; ProcessorPipeline's decorators are typed against the port |
| P3 Adaptive Context | level 2 | `AdaptiveQuota` + `LoadSignal` exist and are stateless; meaningful on persistent runtimes |
| P4 Protocol Agnosticism | met | HTTP only under `src/Integration/Http`; phpredis only in `RedisStore` (ArfaConformanceTest) |
| P5 Continuous Observability | met | `RateLimitEvaluated` per attempt, `RateLimitStoreFailed` per store failure; keys reduced to a keyed digest |

## Layout

```
kariricode-rate-limiter/
├── src/
│   ├── Contract/            Algorithm · RateLimitStore · QuotaPolicy · LoadSignal
│   ├── ValueObject/         Quota · RateLimitResult · Evaluation · AlgorithmState · KeySecret
│   ├── Core/                RateLimiter · RateLimiterRegistry · SystemClock
│   │   ├── Algorithm/       TokenBucket · Gcra · FixedWindow · SlidingWindow · SlidingWindowLog
│   │   ├── Store/           RedisStore · InMemoryStore
│   │   └── Policy/          FixedQuota · TieredQuota · AdaptiveQuota
│   ├── Enum/                FailureMode
│   ├── Event/               RateLimitEvaluated · RateLimitStoreFailed
│   ├── Exception/           RateLimiterException + Validation, Configuration, StoreUnavailable, UnknownLimiter
│   ├── Integration/Http/    RateLimitMiddleware · RateLimitHeaders
│   └── Provider/            RateLimiterServiceProvider (contract DI\ServiceProvider)
├── tests/
│   ├── Support/             FrozenClock · RecordingDispatcher · FailingStore · RecordingStore
│   ├── Unit/                one class under test per file; doubles only at interfaces
│   ├── Integration/         RedisStoreTest — Lua against the PHP reference, database 15
│   └── Conformance/         SourceConformanceTest · ArfaConformanceTest
├── tools/                   complexity budgets and baseline · secret scan · SBOM
├── .github/workflows/       CI: gates against Redis 5.0 and 7.4, mutation
└── docs/                    this folder
```

## Test layers

| Layer | Files | What it proves |
|---|---|---|
| Unit | 10 test classes | the five rules (including seeded property checks), limiter, stores, policies, HTTP edge, provider, value objects |
| Integration | `RedisStoreTest` | the Lua scripts give the PHP reference's answers against a real Redis; NOSCRIPT, error replies, timeouts |
| Conformance | 2 test classes | Spec V4.3.3 source rules (families, E-047, C1–C5) and ARFA 1.3 level-1 principles, including every ADR/SPEC reference |

## Running the gate

```bash
composer config repositories.kariricode-contract path ../contract   # until contract 2.11.0 is on Packagist
composer install
REDIS_HOST=127.0.0.1 composer check    # style, PHPStan, Psalm, complexity, tests, conformance, security
REDIS_HOST=127.0.0.1 composer infection
composer sbom                          # writes sbom.cdx.json (CycloneDX 1.5)
```

Database 15 of `REDIS_HOST` is flushed by the Redis suite. Without `REDIS_HOST`, the Redis tests are skipped. How each budget is counted: ADR-006.

## References

- ITU-T Recommendation I.371, *Traffic control and congestion control in B-ISDN* — GCRA.
- Redis documentation, *Scripting with Lua* and *EVAL* — atomicity, `TIME`, script cache, declared keys.
- R. Polli, A. Martinez, D. Miller, *RateLimit header fields for HTTP*, draft-ietf-httpapi-ratelimit-headers-11 (May 2026) — work in progress.
- RFC 2104 (HMAC) · RFC 6585 §4 (429) · RFC 9110 §10.2.3 (Retry-After) · RFC 9457 (Problem Details).
- OWASP ASVS 5.0 · OWASP Top 10:2025.
- PSR-14 (Event Dispatcher) · PSR-15 (HTTP Handlers) · PSR-20 (Clock).
- KaririCode Spec V4.3.3 · ARFA 1.3 · kariricode/contract 2.11.0.
