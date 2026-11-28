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
