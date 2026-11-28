# ADR-009: Exceptions on the kariricode/exception bases, codes in RlCode

| Field | Value |
|---|---|
| Status | Accepted; amends ADR-007 (families, codes and messages stay as ADR-007 set them) |
| Date | 2026-11-27 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-007 (families and messages) · ADR-008 (toolchain) · SPEC-001 §8 |

## Context

ADR-007 built the exceptions on an abstract `RateLimiterException` (extends `\RuntimeException`) with four final classes, the codes as class constants and a local `tagged()` for the `[RL_83xx]` prefix.

kariricode/exception 2.0 now provides that machinery for every component:

- abstract bases for the six families, each extending the matching SPL exception and implementing its kariricode/contract family;
- the `ErrorCode` interface for a code enum, with `prefix()` and `block()`, and `ErrorCodeTable`, which checks that every case sits in the block;
- the `[PREFIX_code]` message prefix;
- CODE-BLOCKS.md, the registry of record for code blocks (Spec V4.3.3 §8.4). It lists 8300–8399 for kariricode/rate-limiter under the prefix RL, status claimed.

kariricode/circuit-breaker (its ADR-006) and kariricode/async-primitives (its ADR-007) made the same move.

## Decision

`RlCode`, an int-backed enum implementing `ErrorCode`, holds the codes: prefix RL, block 8300–8399, the same fifteen numbers ADR-007 set.

| Range | Area | Cases |
|---|---|---|
| 8300–8309 | caller error | `InvalidCost` 8300, `CostAboveCapacity` 8301, `InvalidDecision` 8302 |
| 8310–8319 | store failure | `StoreUnreachable` 8310, `CommandRejected` 8311, `MalformedReply` 8312 |
| 8320–8329 | registry lookup | `UnknownLimiter` 8320 |
| 8330–8339 | configuration | `InvalidQuota` 8330, `InvalidScaleFactor` 8331, `InvalidName` 8332, `InvalidTiers` 8333, `WeakSecret` 8334, `InvalidFloor` 8335, `InvalidWindow` 8336, `InvalidCostSetting` 8337 |

8340–8399 stays free.

The four exceptions extend the family bases and keep their families:

| Exception | Base (kariricode/exception) | Family | SPL parent |
|---|---|---|---|
| `ValidationException` | `ValidationException` | Validation | `\DomainException` |
| `StoreUnavailableException` | `RuntimeException` | Runtime | `\RuntimeException` |
| `UnknownLimiterException` | `NotFoundException` | NotFound | `\OutOfBoundsException` |
| `ConfigurationException` | `ConfigurationException` | Configuration | `\InvalidArgumentException` |

`RateLimiterException`, the code constants and `tagged()` are removed. Each class keeps a private constructor (code, message and, for the store, the previous exception) behind its named factories. Message wording and the `[RL_83xx]` prefix do not change. `$e->errorCode` is the `RlCode` case; `getCode()` still returns the number.

`RlCode` is the one backed enum besides the pure ones E-003 asks for, because `ErrorCode` extends `BackedEnum`. `CodeBlockRegistryTest` reads `vendor/kariricode/exception/CODE-BLOCKS.md` and checks the RL row, the block and the layout above. The row moves from claimed to released, in kariricode/exception, when 4.0.0 is tagged.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep `RateLimiterException` between the bases and the four classes | a class has one parent, and it has to be the family base; a second abstract level would carry nothing a handler uses |
| Turn `RateLimiterException` into a marker interface for a package-wide catch | the family decides what a handler does; `$e->errorCode instanceof RlCode` already identifies this package, and the sibling components dropped their package roots |
| Keep the codes as class constants | two places would define the codes, and the registry check would read constants by reflection |

## Consequences

- An edge maps the families as before: 422 for a caller error, 503 for an unreachable store, 404 for an unknown limiter, 500 for configuration.
- `catch (RateLimiterException $e)` no longer exists; catch a family, or check `$e->errorCode instanceof RlCode`.
- The SPL parent follows the family. `ValidationException`, `UnknownLimiterException` and `ConfigurationException` extended `\RuntimeException` and now extend `\DomainException`, `\OutOfBoundsException` and `\InvalidArgumentException`; a handler that caught `\RuntimeException` for them catches the family instead.
- `kariricode/exception` ^2.0.2 is a runtime dependency.
- 4.0.0 was never released with the constants, so no consumer breaks.

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P4 Protocol Agnosticism | unchanged: exceptions carry codes and families, never HTTP data |
| P5 Continuous Observability | one table of codes, checked against the registry; `errorCode->name` gives logs a readable label |

## References

- Spec V4.3.3 §8.1, §8.4 and errata E-003, E-047.
- kariricode/exception 2.0.2: `ErrorCode`, `ErrorCodeTable`, the family bases and [CODE-BLOCKS.md](https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md).
- ADR-007; kariricode/circuit-breaker ADR-006; kariricode/async-primitives ADR-007.
- [`src/Exception/`](../../src/Exception/) · [SPEC-001](../spec/SPEC-001-rate-limiter.md) §8.
