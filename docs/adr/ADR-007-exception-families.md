# ADR-007: Exception families and messages without rejected values

| Field | Value |
|---|---|
| Status | Accepted; amended by ADR-009 (2026-11-27): the exceptions extend the kariricode/exception bases and the codes live in `RlCode` |
| Date | 2026-10-02 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-003 (what fails closed) · ADR-004 (contract) · SPEC-001 §8 |

## Context

`kariricode/contract` 2.11.0 added six exception families under `Exception\ExceptionInterface` — `Validation`, `NotFound`, `Configuration`, `Protocol`, `ContainerFailure`, `Runtime` — so an edge can map any ecosystem exception to a response (422, 404, 500, 503) without knowing the component. Spec V4.3.3 §8.4 asks every exception to implement exactly one. Errata E-047 forbids repeating rejected values in exception messages, because messages reach logs.

The first 4.0.0 design had one `InvalidArgumentException` for both caller mistakes (a cost of 0) and configuration mistakes (an invalid limiter name), a marker interface instead of a base class, and messages such as `Invalid limiter name "…"` or `got -3`.

## Decision

An abstract `RateLimiterException` (extends `\RuntimeException`) with four final classes, as KC CircuitBreaker and KC Observability do:

| Class | Family | Codes | Raised for |
|---|---|---|---|
| `ValidationException` | `Validation` | 8300–8302 | a cost below 1, a cost above capacity, a `RateLimitResult` outside its invariants |
| `StoreUnavailableException` | `Runtime` | 8310–8312 | unreachable store, error reply, malformed reply |
| `UnknownLimiterException` | `NotFound` | 8320 | `RateLimiterRegistry::get()` of an unregistered name |
| `ConfigurationException` | `Configuration` | 8330–8337 | quota, scale factor, names, tiers, secret, floor, window, middleware cost |

Codes stay in the ecosystem range 8300–8399; 8300, 8301 and 8310–8320 keep the meaning kariricode/contract 2.10.1 documents. Messages carry `[RL_83xx]`, name the setting and the rule, and never the value. A Redis error reply keeps only its leading class (`WRONGTYPE`, `OOM`, `READONLY`), since the rest can name keys or hosts. Every class has a private constructor behind named factories. The fail-fast cost check is paired with `RateLimiter::capacityFor()`, so a caller can avoid 8301 (E-034).

## Alternatives Considered

| Alternative | Why not |
|---|---|
| One exception class implementing several families | the spec asks for exactly one family per exception; the edge could not choose a status |
| Keep the marker interface instead of a base class | both work; the base class shares the message format and matches the sibling components |
| Echo the value for easier debugging | E-047; the field name and the rule are enough to find the call |
| New codes for every factory, reshuffling 8300–8320 | the contract's documentation already cites 8300, 8301 and 8310–8320 |

## Consequences

- An edge that only knows the contract maps a cost error to 422, a configuration error to 500, an unreachable store to 503 and an unknown limiter to 404.
- `catch (RateLimiterException $e)` still catches everything from this package.
- `SourceConformanceTest` checks one family per exception, the code range, the README table, and that no message repeats a sentinel value planted in every rejecting path.

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P4 Protocol Agnosticism | families carry no transport data; the edge maps them |
| P5 Continuous Observability | stable integer codes, greppable prefixes, no personal data in messages |

## References

- Spec V4.3.3 §8.4 (exception families), E-034 (fail-fast paired with a query), E-047 (no rejected values in messages).
- kariricode/contract 2.11.0 ADR-005 and SPEC-001 §2.3; its ADR-004 amendment (rate-limiter codes).
- KC CircuitBreaker 4.0.0 and KC Observability exception layouts.
- [`src/Exception/`](../../src/Exception/) · [SPEC-001](../spec/SPEC-001-rate-limiter.md) §8.
