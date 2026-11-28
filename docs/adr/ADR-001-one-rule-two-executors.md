# ADR-001: One rule, two executors

| Field | Value |
|---|---|
| Status | Accepted |
| Date | 2026-09-30 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-002 (how Redis runs the script) · SPEC-001 §4–§5 |

## Context

An admission decision has to read and update shared state in one atomic step, from any number of PHP-FPM processes and servers. Redis runs a Lua script without interleaving other commands, which gives that atomicity in one round trip.

Lua inside Redis is also the hardest place to test. Version 3.1 showed the cost: its in-memory storage simulated two of the five scripts and chose which one to simulate by searching the Lua source for text; the other three were untested outside Redis, and `check()` read the wrong Redis type for three algorithms without any test noticing.

## Decision

Every algorithm implements `Contract\Algorithm` and carries the same rule twice, over the same state:

| Executor | Method | Runs in | Used by |
|---|---|---|---|
| Lua | `script()` + `arguments()` | Redis, atomically | `RedisStore` |
| PHP reference | `evaluate(AlgorithmState, Quota, cost, nowMs)` | the PHP process | `InMemoryStore`, unit tests, the equivalence suite |

Both follow one protocol (SPEC-001 §5.1): `KEYS[1]` is the only key; the reply is `{allowed, remaining, retryAfterMs, resetAfterMs}`; state is written only when `cost > 0` and the request is allowed; `cost = 0` is a peek evaluated as a one-unit request. The PHP reference computes in doubles, as Lua 5.1 numbers do, so both round the same way.

The rule is proven equal on both sides by `tests/Integration/RedisStoreTest`: it seeds identical state in Redis and in PHP, reads Redis `TIME` just before and just after the script, and requires the script's answer and the state it wrote to lie between the PHP answers at those two instants (every output is monotonic in time). A second test runs the same request sequence through `RedisStore` and `InMemoryStore`.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Lua only, tested through a mocked `\Redis` | the tests would check the mock, not the rule; a double of a concrete class also breaks the doubles policy of the testing standard |
| PHP only, with `WATCH`/`MULTI` optimistic transactions | retries under contention, several round trips per decision, and still a second code path for the in-memory mode |
| A Redis module such as `CL.THROTTLE` (redis-cell) | not available on most managed Redis services; one algorithm only |
| Generating Lua from the PHP rule | a compiler to maintain for five short scripts |

## Consequences

- Unit tests run without Redis, under a frozen PSR-20 clock, and cover properties no fixed example reaches (seeded random traffic in `AlgorithmContractTest`).
- `InMemoryStore` is exact, not an approximation, for tests, CLI tools and single-process workers.
- Every change to a rule is made twice. The equivalence suite turns a divergence into a failing test, but only where Redis is available (integration layer).
- Keeping the executors equal has already changed the PHP side once: the log's reset uses the newest entry by value, as `ZRANGE -1 -1` does in Lua, instead of the last array element; the two differ when the clock moves backwards.

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P1 Immutable State | `evaluate()` returns a new `Evaluation`; state is data, never mutated in place |
| P4 Protocol Agnosticism | the rule knows neither Redis nor HTTP; stores execute it |
| P5 Continuous Observability | both executors produce the same `RateLimitResult`, so events mean the same thing in every mode |

## References

- Redis documentation, *Scripting with Lua* — atomic execution of scripts.
- ADR-002 — clock, key and script loading.
- [SPEC-001](../spec/SPEC-001-rate-limiter.md) §4 (formulas) and §5 (execution).
- [`tests/Integration/RedisStoreTest.php`](../../tests/Integration/RedisStoreTest.php) — the equivalence suite.
