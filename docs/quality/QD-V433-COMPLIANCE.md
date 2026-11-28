# QD-V433-COMPLIANCE: kariricode/rate-limiter 4.0.0

- **Status: PENDING**
- **Date:** 2026-10-02
- **Component:** kariricode/rate-limiter 4.0.0 (unreleased); kariricode/contract 2.11.0 (local fixture)
- **Standards:** KaririCode Spec V4.3.3 §29.1 (gates) and §32 (supply chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every gate of §29.1 passes on a local run. The status stays PENDING until the open items of §5 are closed; it turns PASS when §5 is empty, and FAIL if a gate fails. No score is assigned (E-006).

## 1. Gates (Spec V4.3.3 §29.1)

All numbers come from one local run on 2026-10-02 (§2), not from CI.

| Gate | Command | Result |
|---|---|---|
| Code style | `composer cs-check` | PER-CS 3.0 set (applies the PER-CS 3.1 points of E-045/E-046): 0 of 54 files to fix |
| Static analysis | `composer phpstan` | level max over `src/` and `tests/`: 0 errors |
| Type coverage | `composer psalm` | error level 1 over `src/`: 0 errors, 100% of types inferred |
| Complexity | `composer complexity` | 113 methods: cyclomatic ≤ 10, nesting ≤ 3, no call with 3+ positional arguments, cognitive ≤ 15; parameters ≤ 4 except the 5 baselined constructors of §3 |
| Tests | `composer test` | Unit + Integration: 222 tests, 63,900 assertions: OK (with Redis) |
| Conformance | `composer test-conformance` | 19 tests, 10,249 assertions: OK |
| Security | `composer security` | `validate --strict`: valid · secret scan: self-test found its planted key, tree clean · `audit --locked`: no advisories · group `fail-closed`: 33 tests OK |
| Mutation | `REDIS_HOST=… composer infection` | MSI and covered-code MSI 90.85% (526 of 579 mutants killed, 53 escaped, none uncovered); threshold 80% each |
| Coverage | PHPUnit + PCOV, Unit + Integration | 99.74% of lines (377/378), 99.04% of methods |
| Redis versions | Integration suite | 44 tests green on Redis 5.0.14 (documented minimum) and 7.0.15; all skip cleanly without `REDIS_HOST` |
| SBOM | `composer sbom` | `sbom.cdx.json`, CycloneDX 1.5: 7 runtime components (kariricode/contract and six PSR interface packages), 108 development |
| Declarations | `extra.kariricode` (gate G4, E-044) | `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3 |

The suites also pass on PHPUnit 12.5.37 (checked in a scratch copy); the package stays on 11.5, like the sibling circuit-breaker (ADR-006).

## 2. Environment

Ubuntu 24.04 · PHP 8.4.26 (NTS) · ext-redis 6.3.0 · PCOV 1.0.12 · Redis 7.0.15 and 5.0.14 · Composer 2.10.3 · PHPUnit 11.5.56 · PHPStan 2.2.16 + tomasvotruba/cognitive-complexity 1.2.0 · Psalm 6.19.1 · PHP-CS-Fixer 3.95.27 · Infection 0.35.5 · nikic/php-parser 5.9.0.

`kariricode/contract` resolves to a local fixture with the exact 2.11.0 signatures of the `Resilience`, `Exception` and `DI` namespaces, installed from a path repository, because 2.9–2.11 are not on Packagist yet (the latest published is 2.8.6).

## 3. Complexity Baseline

`tools/complexity-baseline.json` accepts five breaches of the parameter budget. The baseline can only shrink: the tool fails on a new breach, on a changed count and on an entry that no longer breaches.

| Method | Parameters | Why it stays |
|---|---|---|
| `RateLimiter::__construct` | 7 | composition root of a limiter: four collaborators, the key secret and two defaulted policies, always passed by name |
| `RateLimitResult::__construct` | 6 | private, behind `allowed()`, `denied()` and `degraded()`, none with more than four parameters |
| `Evaluation::__construct` | 6 | the record an algorithm returns; one published field per parameter, built with named arguments |
| `RateLimitEvaluated::__construct` | 6 | event record; one published field per parameter |
| `RateLimitMiddleware::__construct` | 6 | PSR-15 edge: limiter, key function, headers, two PSR-17 factories and a defaulted cost |

## 4. Escaped Mutants

53 mutants survive; each class below changes nothing a caller can observe.

| Class | Count | Why it is equivalent |
|---|---|---|
| `(float)`, `(int)` and `(string)` casts removed | 24 | PHP promotes or converts the operand anyway; the casts exist for Psalm's strict operands and for parity with Lua doubles |
| boundary comparisons and constants in the five algorithms | 18 | `cost > 0` versus `>= 0` only adds zero units; the tolerances sit below double resolution at millisecond timestamps (SPEC-001 §4.6); the remaining arms and offsets are unreachable for any state the rules produce |
| `InMemoryStore` sweep schedule and persistence condition | 7 | they change when expired entries are dropped, or whether a no-op state is stored, never a decision |
| `RedisStore` NOSCRIPT and reply handling | 2 | the retry condition and the clamp differ only for replies the scripts never produce |
| `RateLimiter::peek()` cost and the `RateLimitResult` rounding floor | 2 | a peek is evaluated as one unit whether it passes 0 or -1; the floor never binds for the times the rules produce |

## 5. Open Items

These block PASS:

| # | Item | Closes when |
|---|---|---|
| 1 | `kariricode/contract` 2.11.0 is not on Packagist; `composer.lock` resolves it from a local path, so the lock is not committed and not distributed (`.gitattributes`) | the 2.11.0 tag is published and the lock is regenerated and committed |
| 2 | The CI workflow (`.github/workflows/ci.yml`, Redis 5.0 and 7.4) has not run on GitHub | a green run exists |
| 3 | Release signing (§32) | `git tag -s v4.0.0` with the maintainer's key |
| 4 | Independent review for P0 findings (gate G3) and of the C1–C5 docblocks (gate G2, checked only for presence by the conformance suite) | a second reviewer signs off |

Feature gaps that do not block PASS are tracked in SPEC-001 §13 (G-06 to G-09).
