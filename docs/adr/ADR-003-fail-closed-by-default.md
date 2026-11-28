# ADR-003: Fail closed by default

| Field | Value |
|---|---|
| Status | Accepted |
| Date | 2026-09-30 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-002 (how failures are detected) · ADR-004 (how they are reported) · SPEC-001 §8 |

## Context

When Redis is down, slow or answers with an error, the limiter still has to answer `attempt()`. Two answers are possible, and each is right for some limiters:

- A login, MFA or password-reset limiter exists to stop brute force. Admitting everything while Redis is down disables that protection exactly when an attacker may be causing the outage.
- A limiter that only shapes load on a cheap public endpoint may prefer to keep serving.

Spec V4.3.3 (§8.3) requires security decisions to resolve to the safe state and to emit an event, and lists a `catch` that fails open among its prohibited antipatterns (OWASP Top 10:2025 A10, Mishandling of Exceptional Conditions). It also forbids exceptions as control flow, and 3.1 threw `RateLimitExceededException` for ordinary denials.

## Decision

`Enum\FailureMode` is chosen per limiter; the default is `FailClosed`.

| Situation | FailClosed (default) | FailOpen (explicit) |
|---|---|---|
| `attempt()` / `peek()` with the store down | denied, `degraded: true`, `retryAfter: 1` | allowed, `degraded: true`, `retryAfter: 0` |
| event | `RateLimitStoreFailed` (mode, exception class, code) | same |
| `reset()` with the store down | `StoreUnavailableException` (family `Runtime`) propagates | same |

A denial caused by the quota is a value (`allowed: false`), never an exception. Exceptions remain for caller errors (RL-8300–8302, family `Validation`), configuration errors (RL-8330–8337, `Configuration`), unknown limiters (RL-8320, `NotFound`) and a `reset()` that could not run — pretending a quota was restored would be a silent lie.

The only `catch` blocks in `src/` either rethrow as a typed exception or hand the decision to `FailureMode`; `SourceConformanceTest` enforces it.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Fail open by default | protection disappears silently for every limiter whose author did not think about outages |
| Throw from `attempt()` | pushes the same decision onto every caller, as exception-driven control flow |
| Per-process fallback counters | under PHP-FPM each request starts from zero, so the fallback limits nothing |
| Retry inside the limiter | adds latency to every request during an outage; timeouts belong to the connection |

## Consequences

- A store outage turns fail-closed limiters into `429` for everyone, with `Retry-After: 1` so well-behaved clients come back quickly. Operators alert on `RateLimitStoreFailed` and choose `FailOpen` for limiters that do not guard a security path (README §9).
- `RateLimitResult::$degraded` lets consumers tell an outage from an exhausted quota.
- The event carries the exception class and code only; messages can contain host names and are kept out of telemetry.
- `RedisStoreTest::testTimeoutsFailClosedAndSurfaceFromReset` verifies the path against a real server paused with `CLIENT PAUSE`.

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P1 Immutable State | the degraded answer is an ordinary immutable `RateLimitResult` |
| P5 Continuous Observability | every fallback decision emits `RateLimitStoreFailed` |

## References

- Spec V4.3.3 — §8.3 fail-closed rule for security decisions; §18 prohibited antipatterns "catch that fails open" and "exceptions for control flow".
- OWASP Top 10:2025 — A10 Mishandling of Exceptional Conditions.
- OWASP ASVS 5.0 — V2.4.1 anti-automation controls (level 2); V6.3.1 brute-force controls, which the Authenticator builds on this limiter.
- [`src/Enum/FailureMode.php`](../../src/Enum/FailureMode.php) · [SPEC-001](../spec/SPEC-001-rate-limiter.md) §8.
