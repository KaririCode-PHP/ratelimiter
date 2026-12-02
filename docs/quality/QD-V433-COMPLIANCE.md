# QD-V433-COMPLIANCE: kariricode/rate-limiter 4.0.0

- **Status: PENDING**
- **Date:** 2026-11-27
- **Component:** kariricode/rate-limiter 4.0.0; kariricode/contract ^2.11 (2.12.1 locked); kariricode/exception 2.0.2
- **Standards:** KaririCode Spec V4.3.3 §29.1 (gates) and §32 (supply chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every automated gate of §29.1 passes on a local run. The status stays PENDING until the blocking item of §5 is closed, a green CI run on GitHub; it then turns PASS, and FAIL if a gate fails. PASS covers the automated gates; the human review of gates G2 and G3 is tracked in §5. No score is assigned (E-006).

Toolchain amended 2026-12-02: the complexity check, the secret scan and
the SBOM run from KaririCode Devkit 1.3.1 (`kcode complexity`,
`kcode secret:scan` with its self-test, `kcode sbom`), and CI pins kcode
1.3.1 by version and SHA-256. The copies in `tools/` are gone; the tool
versions pinned in `devkit.php` do not change.

## 1. Gates (Spec V4.3.3 §29.1)

All numbers come from local runs on 2026-11-27 (§2), not from CI.

| Gate | Command | Result |
|---|---|---|
| Code style | `composer cs-check` | PER-CS 3.0 set (applies the PER-CS 3.1 points of E-045/E-046): 0 of 57 files to fix |
| Static analysis | `composer phpstan` | level max over `src/`, `tests/` and `tools/`: 0 errors |
| Type coverage | `composer psalm` | error level 1 over `src/`: 0 errors, 100% of types inferred |
| Complexity | `composer complexity`, `composer phpstan` | 114 methods: cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 (§3); cognitive ≤ 15 in `src/`, `tests/` and `tools/` |
| Named arguments | `composer test-conformance` | no method call, static call or `new` in `src/` with three or more arguments leaves one positional |
| Tests | `composer test` | 262 tests, 74,267 assertions: unit 195, Redis integration 44, conformance 23; run with `--fail-on-skipped` against Redis 7.0.15 |
| Conformance | `composer test-conformance` | 23 tests (`SourceConformanceTest`, `ArfaConformanceTest`, `CodeBlockRegistryTest`), 10,305 assertions: OK |
| Security | `composer security` | `validate --strict`: valid · `audit --locked`: no advisories in the runtime lock or in `.kcode/composer.lock` · secret scan: self-test found its planted key, tree clean · group `fail-closed`: 33 tests OK |
| Mutation | `REDIS_HOST=… composer mutation` | 582 mutants: 529 killed, 53 escaped (§4), none uncovered; MSI and covered-code MSI 90.89%; threshold 80% each; one thread (ADR-008) |
| Coverage | PHPUnit + PCOV, unit + integration | 99.74% of lines (378/379), 99.05% of methods (104/105) |
| SBOM | `composer sbom` | `sbom.cdx.json`, CycloneDX 1.5: 8 runtime components (`kariricode/contract` 2.12.1, `kariricode/exception` 2.0.2 and six PSR interface packages), 113 development |
| Declarations | `extra.kariricode` (gate G4, E-044) | `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3, `error-code-range` RL 8300–8399 |

The Redis suite ran on 5.0.14 and 7.0.15 in the review of 2026-10-02; this run had Redis 7.0.15 only, and CI runs it on 5.0.14 and 7.4.

The suites also pass against the lowest versions the constraints allow (`composer update --prefer-lowest`: `kariricode/contract` 2.11.0, `nyholm/psr7` 1.8.2), on PHP 8.4 locally; CI runs them on PHP 8.5. `nyholm/psr7` 1.8.0 and 1.8.1 fail the suite with PHP 8.4 deprecations, hence the ^1.8.2 floor (ADR-008).

## 2. Environment

PHP 8.4.28 (NTS) · ext-redis 6.3.0 · PCOV 1.0.12 · Redis 7.0.15 · KaririCode Devkit 1.2.2 with the root configs (ADR-008): PHPUnit 11.5.56 · PHPStan 2.3.7 + tomasvotruba/cognitive-complexity 1.2.0 · Psalm 6.19.1 · PHP-CS-Fixer 3.95.27 · Infection 0.35.5 · nikic/php-parser 5.9.0.

`composer.lock` holds the runtime and `nyholm/psr7`, resolved from Packagist with a clean Composer home.

## 3. Complexity Baseline

`tools/complexity-baseline.json` is empty. The ecosystem checker exempts the constructor of a readonly class whose parameters are all promoted, as a parameter object; that covers the five constructors the previous baseline listed:

| Method | Parameters | Role |
|---|---|---|
| `RateLimiter::__construct` | 7 | composition root of a limiter: four collaborators, the key secret and two defaulted policies, always passed by name |
| `RateLimitResult::__construct` | 6 | private, behind `allowed()`, `denied()` and `degraded()`, none with more than four parameters |
| `Evaluation::__construct` | 6 | the record an algorithm returns; one published field per parameter, built with named arguments |
| `RateLimitEvaluated::__construct` | 6 | event record; one published field per parameter |
| `RateLimitMiddleware::__construct` | 6 | PSR-15 edge: limiter, key function, headers, two PSR-17 factories and a defaulted cost |

The baseline can only shrink: the checker fails on a breach it does not list and on an entry that no longer breaches.

## 4. Escaped Mutants

53 mutants survive; each class below changes nothing a caller can observe.

| Class | Count | Why it is equivalent |
|---|---|---|
| `(float)`, `(int)` and `(string)` casts removed | 24 | PHP promotes or converts the operand anyway; the casts exist for Psalm's strict operands and for parity with Lua doubles |
| boundary comparisons and constants in the five algorithms | 18 | `cost > 0` versus `>= 0` only adds zero units; the tolerances sit below double resolution at millisecond timestamps (SPEC-001 §4.6); the remaining arms and offsets are unreachable for any state the rules produce |
| `InMemoryStore` sweep schedule and persistence condition | 7 | they change when expired entries are dropped, or whether a no-op state is stored, never a decision |
| `RedisStore` NOSCRIPT and reply handling | 2 | the retry condition and the clamp differ only for replies the scripts never produce |
| `RateLimiter::peek()` cost and the `RateLimitResult` rounding floor | 2 | a peek is evaluated as one unit whether it passes 0 or -1; the floor never binds for the times the rules produce |

The 582 mutants include the two of `RlCode::block()`, both killed.

## 5. Open Items

This blocks PASS:

| # | Item | Closes when |
|---|---|---|
| 1 | The CI workflow (gates against Redis 7.4; the suites against Redis 5.0 and on PHP 8.5 with the lowest dependencies) has not run on GitHub | `KaririCode-PHP/rate-limiter` exists and a run on `main` is green |

These do not block PASS and are tracked here:

| # | Item | Note |
|---|---|---|
| 2 | Release tag `v4.0.0` | a release created from the GitHub UI is not signed; `git tag -s v4.0.0` with the maintainer's key signs it (§32) |
| 3 | The RL row of CODE-BLOCKS.md in `kariricode/exception` says claimed | moves to released, in that package, once `v4.0.0` is tagged |
| 4 | Independent review for P0 findings (gate G3) and of the C1–C5 docblocks (gate G2, which the conformance suite checks only for presence) | a second reviewer signs off; it is a human gate, outside what this report measures |

Feature gaps are tracked in SPEC-001 §13 (G-06 to G-09).
