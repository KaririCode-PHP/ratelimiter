# Contributing

## Gates

```bash
composer install     # from composer.lock: the runtime and nyholm/psr7
kcode init           # install the toolchain pinned in devkit.php into .kcode/
export REDIS_HOST=127.0.0.1
composer check       # cs-check, phpstan (max), psalm (1), complexity, the three suites, mutation
composer security    # validate, audit of the runtime and toolchain locks, secret scan, fail-closed group
composer sbom        # CycloneDX 1.5 SBOM
```

[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`) installs the tools and runs this repository's configs (ADR-008). Install 1.2.2 and check it against its published SHA-256. Mutation testing needs PCOV or Xdebug and runs one thread, because the Redis suite flushes database 15 of `REDIS_HOST`. Without `REDIS_HOST` the Redis tests are skipped locally; CI fails on a skipped test.

## Code rules (KaririCode Spec V4.3.3)

- **Files.** `declare(strict_types=1)`, one type per file, PSR-4, PER Coding Style.
- **Type docblocks.** A summary sentence, then preconditions, thread-safety, side effects, an example and references (§17); the conformance suite checks the markers.
- **Types.** Concrete classes are final, and readonly unless `SourceConformanceTest` lists them; no property hooks in readonly classes (E-040); no mutable static state; enums are pure, except the code table `RlCode`.
- **Calls.** A method call, static call or `new` with three or more arguments names them (§30).
- **Time.** Algorithms take time from the store: Redis `TIME`, or the PSR-20 clock of `InMemoryStore` (ADR-002).
- **Complexity.** Cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 (§13). `tools/complexity-baseline.json` lists accepted breaches with their reasons; it is empty and may only stay so.
- **Exceptions.** A failure is one of the four exceptions, built by a named constructor with an `RlCode` case (ADR-009). Messages state the rule, never the rejected value (E-047). A new code takes the next free number in its range and is never reused.
- **Rules in two executors.** A change to an algorithm changes its Lua script and its PHP evaluation together; the Redis suite compares them (ADR-001).
- **Tests.** Every bug fix ships with a test that fails without it.

## Decisions and releases

- **ADRs** go in `docs/adr/` with the field table (Status, Date, Authors, Component, Related) and the sections Context, Decision, Alternatives Considered, Consequences, ARFA 1.3 and References. An accepted ADR stays as written; a changed decision gets a new ADR.
- **Commits** follow Conventional Commits.
- **Releases** follow Semantic Versioning. Tags should be signed (`git tag -s`); releases created from the GitHub UI are not, for now.
