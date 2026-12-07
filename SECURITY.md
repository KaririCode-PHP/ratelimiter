# Security Policy

Report vulnerabilities privately, through GitHub's [security advisories](https://github.com/KaririCode-PHP/rate-limiter/security/advisories/new) or to walmir.silva@kariricode.org, not in a public issue. Include the affected version, a description and, if possible, a reproduction.

Supported version: the latest 4.x release.

Security-relevant behaviour of this package:

- fail closed by default: while the store is down, a limiter denies and dispatches `RateLimitStoreFailed` (ADR-003);
- caller keys never reach Redis or events in clear: they are digested with HMAC-SHA-256 under the application's `KeySecret` (ADR-005);
- the secret never appears in dumps, logs, traces or serialized output;
- exception messages state the broken rule and never repeat the rejected input (Spec V4.3.3 E-047);
- denials are values, not exceptions; every `catch` in `src/` rethrows or defers to `FailureMode` (conformance suite).

Threat model: [docs/security/THREAT-MODEL.md](docs/security/THREAT-MODEL.md). Quality and supply-chain status: [docs/quality/QD-V433-COMPLIANCE.md](docs/quality/QD-V433-COMPLIANCE.md).

## ASVS 5.0 requirement map

The target is level 2. ASVS verifies applications, so each row names what
the package does and what stays with the application; the threat model
gives the reasoning. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V11.4.1 approved hashes | 1 | caller keys are digested with HMAC-SHA-256 under the `KeySecret` before they reach Redis or an event (ADR-005); a short secret is refused without being echoed | — | `testDigestIsHmacSha256UnderTheSecret`, `testDifferentSecretsGiveUnrelatedDigests`, `testShortSecretsAreRejectedWithoutEchoingThem` |
| V2.3.4 concurrent updates | 2 | each decision is one Lua script that reads Redis time and touches one key, so concurrent requests cannot spend the same quota twice; the in-memory store gives the same decisions | — | `testLuaScriptAgreesWithThePhpReference`, `testScriptReadsRedisTimeTouchesOnlyKeys1AndUsesEveryArgument`, `testEachDecisionTouchesOneKeyThatExpires`, `testRedisStoreAndInMemoryStoreGiveTheSameDecisions` |
| V2.4.1 anti-automation | 2 | token bucket, GCRA, fixed and sliding windows and a sliding log bound how often a key may act; `RateLimitMiddleware` answers a denial with 429, `Retry-After` and a problem body; a cost that can never be admitted is refused without touching the store | choose the limit and the key of each route; take client addresses from REMOTE_ADDR or a trusted-proxy resolver, never from a raw `X-Forwarded-For` | `testDenialIs429WithRetryAfterAndAProblemBody`, `testFreshKeyAdmitsExactlyItsCapacityAtOneInstant`, `testGcraAdmitsTheBurstBackToBackThenOnePerInterval`, `testSlidingLogCountsExactlyOverTheTrailingPeriod`, `testRejectsCostsThatCanNeverBeAdmittedWithoutTouchingTheStore` |
| V13.3.1 secrets management | 2 | `KeySecret` holds the value in a `SensitiveParameterValue`: it cannot be serialized and stays out of dumps, JSON and stack traces | read the secret from the environment or a secret store | `testTheSecretCannotBeSerialized`, `testTheSecretNeverAppearsInDebugOutputOrJson`, `testTheSecretStaysOutOfStackTraces` |
| V14.2.2 sensitive data in server-side caches | 2 | the storage key holds the HMAC of the caller key (an address, a user id), never the key itself, and separates algorithms; a key expires once its quota is back | — | `testStorageKeyHashesTheCallerKeyAndSeparatesAlgorithms`, `testKeyExpiresOneSecondAfterItsQuotaIsBack` |
| V15.1.2 SBOM | 2 | `composer.lock` committed; `composer sbom` writes CycloneDX 1.5; the locks are audited | keep the application's own inventory | `composer security`, `composer sbom` |
| V16.2.5 sensitive data in logs | 2 | every attempt dispatches one event, carrying the digest, never the raw key | — | `testEveryAttemptDispatchesOneEvaluatedEventWithoutTheRawKey`, `testP5EveryAttemptIsObservableWithoutTheRawKey` |
| V16.4.1 log injection | 2 | exception messages state the broken rule and never repeat the rejected value (E-047) | — | `testMessagesNeverRepeatTheRejectedValue` |
| V16.5.2 external resource failures | 2 | a store failure is typed, keeps its cause and dispatches `RateLimitStoreFailed`; a command Redis rejected keeps only its error class | — | `testAnUnreachableStoreKeepsTheCauseAndARejectedCommandOnlyItsErrorClass`, `testStoreFailuresAreTypedWithoutLeakingIntoTheDomain` |
| V16.5.3 fail securely | 2 | while the store is down a limiter denies with a retry hint (fail closed, ADR-003); failing open takes an explicit `FailureMode`; every `catch` in `src/` rethrows or defers to it | decide per limiter whether availability outweighs the limit | `testStoreFailureFailsClosedByDefault`, `testStoreOutageFailsClosedAt429`, `testFailOpenAdmitsOnlyWhenChosenExplicitly`, `testCatchBlocksNeverFailOpenSilently` |

Shared state across requests on persistent runtimes: the package has no
property hooks and no mutable static state
(`testNoPropertyHooksAndNoMutableStaticState`).
