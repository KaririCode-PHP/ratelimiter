# ADR-006: Quality-gate tooling and measurement choices

| Field | Value |
|---|---|
| Status | Accepted — amended 2026-10-02 to the toolchain KC CircuitBreaker uses under Spec V4.3.3; superseded by ADR-008 (2026-11-27) in how the tools are installed and run, and in the lock file |
| Date | 2026-09-30 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | [QD-V433](../quality/QD-V433-COMPLIANCE.md) · [THREAT-MODEL](../security/THREAT-MODEL.md) · SPEC-001 §13 |

## Context

Spec V4.3.3 verifies quality by automation (E-006): a fixed list of composer commands (§29.1), complexity budgets (§13: cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4), named arguments at three or more parameters, and a supply-chain gate (§32). KC CircuitBreaker, the sibling resilience package, was revised against V4.3.3 first; diverging readings of one specification would make the two packages incomparable. Where KaririCode Devkit's conventions differ from the specification on component tooling, the specification prevails.

## Decision

The commands follow KC CircuitBreaker:

| Command | Implementation | Pass criterion |
|---|---|---|
| `composer cs-check` | PHP-CS-Fixer `@PER-CS3x0` (+ risky) over `src`, `tests`, `tools` | clean |
| `composer phpstan` | PHPStan level max over `src` + `tests` | 0 errors |
| `composer psalm` | Psalm 6, error level 1, over `src` | 0 errors |
| `composer complexity` | `tools/complexity.php` (nikic/php-parser) and `phpstan-complexity.neon` (tomasvotruba/cognitive-complexity) | cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 or in the baseline, calls with 3+ arguments fully named |
| `composer test` | PHPUnit 11.5, suites Unit and Integration; warnings, notices, deprecations and risky tests fail | green; CI adds `--fail-on-skipped` against a real Redis |
| `composer test-conformance` | PHPUnit, suite Conformance | green |
| `composer infection` | Infection 0.35 over Unit + Integration | MSI ≥ 80 and covered-code MSI ≥ 80 |
| `composer security` | `composer validate --strict`, `tools/secret-scan.php --self-test` and scan, `composer audit --locked`, PHPUnit group `fail-closed` | all clean |
| `composer sbom` | `tools/sbom.php` → `sbom.cdx.json` (CycloneDX 1.5) | generated |

`composer check` chains style, PHPStan, Psalm, complexity, tests, conformance and security. `.github/workflows/ci.yml` runs the gate against Redis 5.0 (the documented minimum) and 7.4 and a separate mutation job, with `permissions: contents: read`, checkout without persisted credentials, actions pinned by commit SHA and images by digest.

Measurement choices:

- **Cyclomatic complexity counts a `switch` or `match` as one decision.** The spec calls a flat multi-arm `match` high-cyclomatic but low-cognitive, and acceptable.
- **Parameter breaches live in `tools/complexity-baseline.json`, which can only shrink.** The tool fails on a new breach, a changed count or an entry that no longer breaches. Five constructors are accepted, each justified in QD-V433 §3; every other method is held to four.
- **Named arguments.** A method call, static call or `new` with three or more arguments names all of them (spreads excepted); built-in functions such as `sprintf()` are exempt, since their variadics cannot be named.
- **Mutation testing includes the integration suite**, the only one that reaches `RedisStore`.
- **The lock file is versioned but not distributed** (`export-ignore`), and committed only once `kariricode/contract` 2.11.0 is on Packagist: a lock resolved against a local path repository would break every install.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Exempting every constructor of a readonly class (KC Console, KC DependencyInjection) | equally valid reading; the shrink-only baseline is the sibling package's and names each breach |
| Cognitive complexity in the main PHPStan run | it would mix a budget into the type check; KC CircuitBreaker keeps it in `composer complexity` |
| PHPMD for complexity | KC Console found its parser does not cover PHP 8.4 property hooks; its parameter rule would also count constructors |
| PHPUnit 12.5 (KC Authorization, KC DependencyInjection) | the sibling resilience package stays on 11.5; the suite passes on both |
| `kariricode/devkit` (`kcode`) as the only toolchain | conflicts with the root configuration files the specification keeps |

## Consequences

- Budgets, naming and supply-chain checks run on every change, with the same commands locally and in CI.
- `composer infection` and the Redis cases of `composer test` and `composer security` need `REDIS_HOST`; without it, those tests are skipped and `RedisStore` mutants count as uncovered.
- CI cannot install until `kariricode/contract` 2.11.0 is published, which is why the QD stays PENDING.

## ARFA 1.3

Tooling does not change runtime behaviour. It keeps P1, P4 and P5 enforceable: the conformance and fail-closed groups run in `composer check`.

## References

- Spec V4.3.3 §13, §17, §18, §29, §32; errata E-044, E-045, E-046, E-047.
- KC CircuitBreaker 4.0.0 quality gate and QD-V433; KC Authorization and KC DependencyInjection toolchain ADRs.
- T. McCabe, *A Complexity Measure* (1976) · G. A. Campbell, *Cognitive Complexity* (SonarSource, 2018).
- CycloneDX 1.5 specification · CVE-2025-30066 (why actions are pinned by SHA).
