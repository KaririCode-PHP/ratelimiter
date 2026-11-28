# ADR-002: Redis clock, one key per limiter, NOSCRIPT fallback

| Field | Value |
|---|---|
| Status | Accepted — the key digest is amended by ADR-005 |
| Date | 2026-09-30 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-001 · ADR-003 · ADR-005 (keyed digest) · SPEC-001 §5–§6 |

## Context

Version 3.1 had four defects in how it used Redis:

1. **Clock.** Each application node sent its own `now` to the script, so clock skew between servers changed decisions.
2. **Keys.** Scripts built extra key names inside Lua instead of receiving them in `KEYS`. Redis Cluster routes a script by its declared keys, so undeclared keys can live on another node.
3. **Calls.** `evalSha($sha, $keys, ...$args)` does not match phpredis, which takes one argument array and a key count.
4. **Cache misses.** The NOSCRIPT fallback waited for an exception. phpredis reports an error reply as a `false` return plus `getLastError()`, so the fallback never ran — and Redis empties its script cache on restart and on failover.

Measured in this repository (phpredis 6.3.0, Redis 7.0.15; the integration suite also passes on Redis 5.0.14): EVALSHA of an unknown script returns `false` with `NOSCRIPT No matching script. Please use EVAL.` in `getLastError()`; a `WRONGTYPE` error inside a script also returns `false`; a read timeout and a lost connection throw `RedisException`.

## Decision

**Clock.** Scripts read `redis.call('TIME')` and work in milliseconds. Every node therefore shares one clock. Writing after `TIME` is safe because scripts are replicated by their effects — the default since Redis 5.0 and the only mode since 7.0 — so replicas apply the written values instead of re-running the script. Minimum server: Redis 5.0.

**Keys.** One Redis key per (limiter, algorithm, caller key), passed as `KEYS[1]` and never derived inside Lua:

```
rl:{limiter name}:{algorithm name}:{HMAC-SHA-256(secret, caller key)}
```

The limiter name is restricted to `[a-z0-9][a-z0-9_-]{0,63}`, so it cannot inject `:` into the layout. Raw caller keys never reach Redis, and the digest is keyed with the application's `KeySecret` (ADR-005). Changing an algorithm starts from a fresh key instead of misreading another algorithm's state.

**Loading and errors.** `RedisStore::run()`:

| phpredis outcome | Action | Result |
|---|---|---|
| array of 4 integers | validate | `RateLimitResult` |
| `false` + `NOSCRIPT…` | clear the error, `EVAL` (which caches the script) | as above |
| `false` + any other error | clear the error | `StoreUnavailableException` RL-8311 |
| any other reply shape | — | `StoreUnavailableException` RL-8312 |
| `RedisException` | — | `StoreUnavailableException` RL-8310 |

**Expiry.** A write sets the key's TTL to the moment its state becomes indistinguishable from a fresh key, plus one second (SPEC-001 §4). Peeks and denials write nothing, so they never extend a key's life.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Application clock with NTP discipline | skew is still non-zero and differs per node; decisions would still depend on which server answered |
| `SCRIPT LOAD` at boot only | the cache is lost on restart and failover; a fallback is needed anyway |
| Redis Functions (`FUNCTION LOAD`, Redis 7) | survive restarts, but need Redis ≥ 7.0 and a deployment step; the EVALSHA/EVAL pair works from 5.0 |
| Several keys per limiter with a hash tag | not needed: every algorithm fits its state in one key |
| Storing the raw caller key | leaks identifiers (IPs, account IDs) into Redis |

## Consequences

- Decisions are consistent across application nodes, and every script is valid on Redis Cluster.
- One round trip per decision; a second one only after the script cache was lost.
- The connection must not use `OPT_SERIALIZER`: arguments are sent raw.
- `TIME` belongs to whichever Redis node answers. A failover to a node with a different clock moves time for every key at once. Backwards jumps are mostly conservative: the token bucket never refills on negative elapsed time, GCRA's arrival time stays ahead of the clock (longer waits), and the log keeps counting entries stamped in the future. The window counters are the exception: they treat any other window index as a new window, so a backwards jump across a boundary can admit one extra window's worth.
- Listing the keys reveals digests only; without the `KeySecret` they cannot be matched to candidate keys (ADR-005).

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P1 Immutable State | the script receives state and returns a value; `RedisStore` is `final readonly` |
| P4 Protocol Agnosticism | phpredis is confined to `RedisStore` (checked by ArfaConformanceTest) |
| P5 Continuous Observability | every failure has a typed code that `RateLimitStoreFailed` carries |

## References

- Redis documentation, *Scripting with Lua* and *EVAL* — declared keys, script cache, effects replication, `TIME`.
- Redis Cluster specification — key slots and multi-key operations.
- phpredis documentation — `eval`, `evalSha`, `getLastError`, `clearLastError`.
- [`src/Core/Store/RedisStore.php`](../../src/Core/Store/RedisStore.php) · [SPEC-001](../spec/SPEC-001-rate-limiter.md) §5–§6.
