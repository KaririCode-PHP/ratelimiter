# ADR-005: Keyed digests for caller keys

| Field | Value |
|---|---|
| Status | Accepted — amends ADR-002 (key layout) and ADR-004 (event digest) |
| Date | 2026-09-30 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-002 · ADR-004 · SPEC-001 §6 and §10 · [THREAT-MODEL](../security/THREAT-MODEL.md) |

## Context

Caller keys are often personal data or close to it: a client IP address, an account ID, a CPF. The first 4.0.0 design never stored them in clear, but replaced them with an unkeyed SHA-256 — in the Redis key and, truncated to 16 hex digits, in `RateLimitEvaluated`.

An unkeyed hash of a small input space is reversible by enumeration. There are about 4.3 × 10⁹ IPv4 addresses and 10⁹ CPF bases; hashing all of them takes minutes on one CPU core and less on a GPU. Anyone who can list the Redis keys, or read the telemetry that carries the digest, could therefore recover which clients were limited. The authenticator component reached the same conclusion for device fingerprints and moved to HMAC.

## Decision

Every digest of a caller key is `HMAC-SHA-256(secret, key)` (RFC 2104), computed by the value object `KeySecret`:

| Use | Value |
|---|---|
| Redis key | `rl:{limiter}:{algorithm}:{64 hex digits}` |
| `RateLimitEvaluated::$keyDigest` | the first 16 of those hex digits |

`RateLimiter` takes a required `secret: KeySecret` parameter. The secret:

- must be at least 32 bytes — the hash output length, below which RFC 2104 §3 strongly discourages keys (RL-8334);
- is held in a PHP `\SensitiveParameterValue`, so `var_dump()`, `print_r()`, `var_export()`, JSON encoding and stack traces never show it, and `serialize()` refuses the object;
- never leaves `KeySecret`: there is no getter, only `digest()`.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep unkeyed SHA-256 | reversible by enumeration for exactly the keys a rate limiter sees most |
| A random secret generated per process | every process would hash differently, so processes would stop sharing quotas — the limiter would silently stop limiting |
| A secret stored in Redis itself | whoever can list the keys can read it; it only protects telemetry |
| Encrypting keys instead of hashing | needs decryption keys nobody needs; a keyed hash is enough for lookup and correlation |
| Making the secret optional | an insecure default that most deployments would keep |

## Consequences

- The digests cannot be matched to candidate keys without the secret; the threat model's key-enumeration entry moves from open to mitigated (THREAT-MODEL T4).
- Every process sharing a store must be configured with the same secret; a mismatch behaves like separate quotas per process group.
- Rotating the secret moves every key to a new Redis key: all quotas restart full, once. Old keys expire through their TTL; nothing is left behind.
- Construction needs one more argument, including in tests. The API change lands before the first 4.0.0 release.
- Observability can still correlate one key across events (same secret, same digest); correlating across deployments with different secrets is impossible by design.

## ARFA 1.3

| Principle | Effect of this decision |
|---|---|
| P1 Immutable State | `KeySecret` is a `final readonly` value object; its secret cannot change after construction |
| P5 Continuous Observability | events keep a stable correlation token without carrying personal data |

## References

- RFC 2104, *HMAC: Keyed-Hashing for Message Authentication*, §3 (key length).
- PHP RFC *Redacting parameters in back traces* (PHP 8.2) — `#[\SensitiveParameter]`, `SensitiveParameterValue`.
- OWASP Top 10:2025 — A04 Cryptographic Failures, A09 Security Logging and Alerting Failures.
- [`src/ValueObject/KeySecret.php`](../../src/ValueObject/KeySecret.php) · [SPEC-001](../spec/SPEC-001-rate-limiter.md) §6 and §10.
