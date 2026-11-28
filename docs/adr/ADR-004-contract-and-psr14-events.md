# ADR-004: Contract in kariricode/contract, observability through PSR-14 events

| Field | Value |
|---|---|
| Status | Accepted — amended 2026-10-02: the contract shipped (2.10.0, 2.11.0) and this package consumes it |
| Date | 2026-09-30 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-003 (failure events) · ADR-007 (exception families) · SPEC-001 §3 and §10 |

## Context

Four ecosystem components already called a rate limiter, each in its own way:

| Consumer | How it reached 3.1 |
|---|---|
| Observability `RateLimitedLogger` | `?object $rateLimiter` and a call to `attempt()` |
| DataFlow | `method_exists()` probing |
| Authenticator | a private bridge with `check()` / `recordFailure()` |
| ProcessorPipeline | stopped: no API to type against |

Spec V4.3.3 §31 requires coupling between components to go through `kariricode/contract`, which holds interfaces only. Version 3.1 also carried its own metrics collector, Prometheus exporter and event subscriber — work that belongs to Observability, and per-process counters are meaningless under PHP-FPM anyway.

## Decision

**Contract.** The port this package first shipped in a `contract-proposal/` folder entered `kariricode/contract` 2.10.0 with the same signatures (checked by Reflection in KC Contract):

| Interface | Members |
|---|---|
| `Resilience\RateLimiter` | `attempt(string $key, int $cost = 1)`, `peek(string $key)`, `reset(string $key)` — `reset()` throws a `\RuntimeException` when the store cannot be reached |
| `Resilience\RateLimitDecision` | get-only properties `allowed`, `limit`, `remaining`, `retryAfter`, `resetAfter` |

The package requires `kariricode/contract` ^2.11, which adds what the rest of this design uses: the exception families (ADR-007) and `DI\ServiceProvider` / `DI\BindableContainer`, which `RateLimiterServiceProvider` implements. The proposal folder and the framework stubs are gone. `RateLimitResult` satisfies the decision's properties with readonly promoted properties (E-040). Consumers, the PSR-15 middleware and the registry are typed against the contract, never against `Core\RateLimiter`; `ArfaConformanceTest` checks those signatures.

**Events.** The limiter reports through an optional PSR-14 dispatcher and computes no metrics:

| Event | When | Payload |
|---|---|---|
| `RateLimitEvaluated` | after every `attempt()` | limiter, algorithm, 16-hex prefix of the keyed digest, cost, result, duration in ns |
| `RateLimitStoreFailed` | when `FailureMode` decided instead of the store | limiter, mode, exception class, code |

Observability maps them to counters, logs and spans. `peek()` emits no `RateLimitEvaluated`: it is a question, not an admission.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Consumers depend on `kariricode/rate-limiter` directly | breaks the rule that components couple through the contract, and invites cycles |
| Keep shipping the interfaces from this package | two packages would serve `KaririCode\Contract\Resilience` once the contract is installed |
| Getter methods on the decision | ceremony the spec's antipattern list rejects; properties read the same |
| Callbacks or a custom listener interface | non-standard; PSR-14 is already how the ecosystem dispatches |
| Keep the metrics collector inside the limiter | duplicates Observability; per-process counters reset on every FPM request |

## Consequences

- Authenticator (ADR-007 there), DataFlow and Observability already type against the port; ProcessorPipeline types its decorators against it. None of them depends on this package.
- `kariricode/contract` 2.11.0 is not on Packagist yet: development installs it from a path repository, and the lock file waits for the tag (QD-V433 §5).
- Applications that build limiters must now pass a `KeySecret` (ADR-005); code that only receives the port is unaffected.
- Events carry the first 16 hex digits of the key's HMAC-SHA-256 under the application's `KeySecret`, never the key (ADR-005). Observability can correlate a key across events but cannot recover it without the secret.
- Event dispatch is synchronous; a slow listener adds its time to every `attempt()`.

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P1 Immutable State | decisions and events are `final readonly` value objects |
| P4 Protocol Agnosticism | consumers see an interface, not Redis or HTTP |
| P5 Continuous Observability | one event per admission and per fallback, consumed by Observability for logs, metrics and traces |

## References

- Spec V4.3.3 §31 (ecosystem integration), §18 (antipatterns), E-040.
- kariricode/contract SPEC-001 §2.2 (2.10.0), §2.3 (2.11.0) and §8.4–§8.5 (migration tables); its ADR-004 and ADR-005.
- PSR-14 Event Dispatcher; PHP 8.4 property hooks RFC (interface properties).
- [SPEC-001](../spec/SPEC-001-rate-limiter.md) §3 and §10.
