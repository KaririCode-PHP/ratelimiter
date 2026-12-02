# Threat Model — kariricode/rate-limiter 4.0.0

What the component protects, what can go wrong, what stops it, and what is left to the application. Reporting policy: [SECURITY.md](../../SECURITY.md).

## Assets and trust boundaries

| Asset | Property at risk | Where it lives |
|---|---|---|
| Quota state | integrity: a client that could reset it would bypass the limit | Redis keys `rl:*` |
| Caller keys (IP addresses, account IDs, CPFs) | confidentiality | never stored; keyed digests only |
| `KeySecret` | confidentiality: it protects the digests | application configuration |
| The protected operation | availability: login, MFA, costly endpoints | the application |

| Actor | Trust |
|---|---|
| Remote client | untrusted: controls requests and headers |
| Application | trusted: chooses keys, quotas, secret and failure mode |
| Redis | trusted infrastructure that can fail or lag; its operators can list keys |
| Telemetry pipeline and log readers | semi-trusted readers of events and exception messages |

## Threats

| # | Threat | Mitigation | Evidence | Residual risk |
|---|---|---|---|---|
| T1 | A client forges its partition key (e.g. `X-Forwarded-For`) to get a fresh quota per request | `keyOf` documented to use `REMOTE_ADDR` or a trusted-proxy resolver | `RateLimitMiddlewareTest` | the application's `keyOf` |
| T2 | Concurrent requests race past the limit | one atomic Lua script over one key per decision | ADR-001, ADR-002; Redis suite | none known for single-key limits; multi-key limits are not offered (SPEC-001 G-07) |
| T3 | Taking the store down disables protection | `FailClosed` by default; `RateLimitStoreFailed` on every fallback | ADR-003; fail-closed group | limiters configured `FailOpen` |
| T4 | Recovering caller keys from Redis keys or telemetry by hashing candidates | HMAC-SHA-256 with `KeySecret` | ADR-005; `KeySecretTest`, `RateLimiterTest` | compromise of the secret |
| T5 | The secret leaks through dumps, logs, traces or serialization | `SensitiveParameterValue`; no getter | `KeySecretTest` | reflection or a process memory dump |
| T6 | Rejected input (names, costs, keys, Redis error text naming keys or hosts) reaches logs through exception messages | generic messages; only the Redis error class is kept (E-047) | `SourceConformanceTest::testMessagesNeverRepeatTheRejectedValue` | — |
| T7 | A limiter name injects `:` and collides with another key layout | name restricted to `[a-z0-9][a-z0-9_-]{0,63}`; caller keys digested | `RateLimiterTest` | — |
| T8 | Many distinct keys exhaust memory | Redis: every key has a TTL; `InMemoryStore`: expired keys evicted as the map doubles | `InMemoryStoreTest` | keys that are all live within one TTL; the sliding log costs O(limit) per key |
| T9 | Clock skew or jumps change decisions | Redis `TIME` is the only clock | ADR-002 | a failover to a node with another clock; window counters can admit one extra window on a backward jump |
| T10 | Clients return together after a shared `Retry-After` | per-key retry times | — | no jitter yet (SPEC-001 G-09) |
| T11 | Rate-limit fields disclose capacity (draft §8.2) | fields show one key's own quota only | — | the middleware always sends them; omit it where that matters |
| T12 | A compromised dependency or CI action | runtime: `kariricode/contract` and PSR interface packages only; SBOM; audit; actions pinned by SHA, images by digest; checkout without persisted credentials | supply-chain checklist | lock file and signed tag pending (QD-V433 §5) |

## ASVS 5.0 scope (level 2 declared)

| Requirement | Level | Role of this component |
|---|---|---|
| V2.4.1 anti-automation controls against excessive calls, quota exhaustion and costly operations | 2 | the control |
| V6.3.1 controls against credential stuffing and brute force | 1 | the limiter behind the Authenticator's attempt counting |
| V6.1.1 documentation of how rate limiting is configured | 1 | README §9 and SPEC-001 list every setting |

V2.4.x was confirmed against OWASP's ASVS 5.0 taxonomy; the V6 identifiers come from a secondary summary and should be checked against the standard's text before an assessment relies on them.

## Fail-closed suite

`composer security` runs the PHPUnit group `fail-closed`, together with `composer validate --strict`, the secret scan and its self-test, and `composer audit --locked`:

| Tests (methods) | What they prove |
|---|---|
| `RateLimiterTest` (7) | fail-closed default, explicit fail-open, peek and reset under outage, key redaction in events, keyed storage keys, name validation |
| `RateLimitMiddlewareTest` (2) | outage answers `429`; a forged `X-Forwarded-For` does not reset the quota |
| `RedisStoreTest` (3) | timeouts fail closed; error and malformed replies are rejected |
| `KeySecretTest` (6) | HMAC, minimum length, no leak through output, serialization or traces |
| `InMemoryStoreTest` (1) | expired keys are evicted |
| `AlgorithmEdgeCasesTest` (1) | sliding-log members cannot collide |
| Conformance (4) | no fail-open `catch`, no weak randomness or debug output, events without raw keys, messages without rejected values |

## Supply-chain checklist (Spec V4.3.3 §32)

| Item | Status |
|---|---|
| `composer.lock` committed | yes: runtime and `nyholm/psr7`, resolved from Packagist (ADR-008); kept out of the dist archive |
| SBOM | `composer sbom` writes `sbom.cdx.json` (CycloneDX 1.5); runtime components are `kariricode/contract`, `kariricode/exception` and the PSR interface packages |
| Dependencies pinned | runtime: locked in `composer.lock`; toolchain: exact versions in `devkit.php`, locked in `.kcode/composer.lock` and audited by `composer security`; kcode pinned by version and SHA-256 in CI |
| CI actions and images | pinned by commit SHA and image digest; checkout without persisted credentials |
| Release signed | release-time step (`git tag -s`); not verifiable before a release |
| Secret scanning | `kcode secret:scan` with its self-test: clean |
