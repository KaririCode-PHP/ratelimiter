# ADR-008: Quality gates through KaririCode Devkit, with the root configs

| Field | Value |
|---|---|
| Status | Accepted; amended 2026-12-02 (KaririCode Devkit 1.3.1); supersedes ADR-006 in how the tools are installed and run, and in the lock file |
| Date | 2026-11-27 |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Component | `kariricode/rate-limiter` 4.0.0 |
| Related | ADR-006 (gates and budgets) · [QD-V433](../quality/QD-V433-COMPLIANCE.md) · SPEC-001 §13 |

## Context

ADR-006 took the toolchain KC CircuitBreaker used at the time: the tools in `require-dev`, a package-local `tools/complexity.php` that also checked named arguments, cognitive complexity in a separate `phpstan-complexity.neon`, and a lock file that waited for `kariricode/contract` 2.11.0 on Packagist. It rejected KaririCode Devkit as the only toolchain, because kcode then generated its own configs instead of the root ones the specification keeps.

Both reasons are gone:

- kcode 1.2.x runs the configs a component commits when `devkit.php` sets `'root_configs' => true`, and installs the versions it pins into `.kcode/`, with a lock of its own. kariricode/router, exception, async-primitives, circuit-breaker and the transport packages run their gates this way and share one `tools/complexity.php`.
- `kariricode/contract` 2.11.0 and 2.12.x are on Packagist.

## Decision

| Item | Before (ADR-006) | Now |
|---|---|---|
| Tools | `require-dev` | `devkit.php` pins PHPUnit 11.5.56, PHPStan 2.3.7 with tomasvotruba/cognitive-complexity 1.2.0, Psalm 6.19.1, PHP-CS-Fixer 3.95.27 and Infection 0.35.5 |
| `require-dev` | the whole toolchain | `nyholm/psr7` ^1.8.2 only: the middleware tests need a PSR-7 and PSR-17 implementation, and it shares `psr/http-message` and `psr/http-factory` with the runtime, so it resolves in the same tree. 1.8.0 and 1.8.1 declare implicitly nullable parameters, which PHP 8.4 deprecates and the suite fails on |
| `composer phpstan` | level max on `src` and `tests` | level max on `src` and `tests`; the cognitive rule runs in the same pass and now reaches the tests |
| `composer psalm` | level 1 on `src` | unchanged; phpredis is read through reflection, because Psalm's stub names the second parameter of `eval()` and `evalSha()` `$keys` where phpredis 6 says `$args`, the name `RedisStore` passes |
| `composer complexity` | local checker: cyclomatic, nesting, parameters with a baseline of five constructors, named arguments | the ecosystem checker: cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4. It exempts the constructor of a readonly class whose parameters are all promoted, so the baseline is empty |
| Named arguments | `tools/complexity.php` | `SourceConformanceTest`, with the same rule: a method call, static call or `new` with three or more arguments names all of them, spreads aside |
| Mutation testing | `composer infection`, every thread | `composer mutation`, one thread (below) |
| `composer security` | validate, secret scan with its self-test, `composer audit --locked`, fail-closed group | the same, plus an audit of `.kcode/composer.lock` |
| `composer check` | style, PHPStan, Psalm, complexity, tests, conformance, security | `cs-check`, `phpstan`, `psalm`, `complexity`, `test` (unit, integration, conformance), `mutation` |
| `composer.lock` | waiting for the contract on Packagist | committed with the runtime and `nyholm/psr7`, resolved from Packagist with a clean Composer home; still `export-ignore` |
| Error-code range | `RL-8300–8399` | `RL 8300–8399`, as the other components write it |
| Test suites | `Unit`, `Integration`, `Conformance` | `unit`, `integration`, `conformance`, run in random order |

Infection runs one thread because the Redis integration tests flush database 15, which every process shares. Parallel mutant runs fail each other's tests and count equivalent mutants as killed; kariricode/circuit-breaker measured four such mutants in its first CI run.

CI installs kcode by version and SHA-256. The gates run on PHP 8.4 against Redis 7.4; the suites run again against Redis 5.0, the documented minimum, and on PHP 8.5 with the lowest versions the constraints allow. Redis images are pinned by digest, actions by commit SHA. Pull requests run dependency review.

Amended 2026-12-02: the complexity check, the secret scan and the SBOM
run from KaririCode Devkit 1.3.1 (`kcode complexity`, `kcode secret:scan`,
`kcode sbom`), which ships them since 1.3.0. The copies in `tools/` are
gone, `tools/complexity-baseline.json` lists the accepted breaches, CI
pins kcode 1.3.1 by version and SHA-256, and the tool versions pinned in
`devkit.php` do not change.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the tools in `require-dev` | their dependencies would enter the component's lock and audit surface, and versions would drift between components |
| Keep the package's own complexity checker and its baseline | the shared checker makes the budgets read the same in every component; its exemption was an alternative ADR-006 called equally valid, and the ecosystem settled on it |
| Keep mutation testing on every thread | faster, but the score would include mutants killed by test interference and could hide a real survivor |

## Consequences

- The same gates, with the same commands, as the other components.
- `composer install` alone does not bring the tools; contributors install kcode once (CONTRIBUTING.md).
- Five constructors with more than four parameters are accepted by the rule instead of the baseline: `RateLimiter` (7), `RateLimitEvaluated` (6), `RateLimitMiddleware` (6), `Evaluation` (6) and `RateLimitResult` (6), all readonly classes with promoted parameters.
- One mutation thread makes `composer mutation` slower.

## ARFA 1.3

Tooling decides no runtime behaviour. The conformance suite and the fail-closed group, which keep P1, P4 and P5 enforceable, run in `composer check` and in `composer security`.

## References

- Spec V4.3.3 §13, §19, §29.1, §30 and §32.
- ADR-006 (the gates and their budgets).
- kariricode/circuit-breaker ADR-005 and kariricode/async-primitives ADR-008 (the same move).
- KaririCode Devkit 1.3.1: https://github.com/KaririCode-PHP/devkit/releases/tag/v1.3.1
