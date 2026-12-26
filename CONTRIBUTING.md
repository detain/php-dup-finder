# Contributing to phpdup

GitHub's contribution entry point for this repo. The canonical technical
guide is [`AGENTS.md`](AGENTS.md) — this file summarises the contributor
obligations and indexes the long-form docs so they are reachable from a
single page. Where the two overlap, `AGENTS.md` governs.

## Development setup

- PHP `^8.3` and Composer.
- `composer install --no-interaction`
- `bin/phpdup analyze src` as a self-scan sanity check (multi-minute on
  first run — the AST caches make repeats fast).
- `composer.lock` is **tracked** (since once-S127) — if you change `composer.json`, regenerate the lock (`composer update`) and stage it with the change.

## Tests

Four PHPUnit suites, as defined in [`phpunit.xml`](phpunit.xml): `Unit`
(`tests/Unit/`, mirrors `src/`), `Integration` (`tests/Integration/`),
`Golden`, `Fuzz`. The process-spawning legs (git-CLI children, the
forking worker pools) live under `Integration`: the watch-exit child
moved under Integration (E-82), lightening `Unit` toward an in-process
fast loop (residual spawn legs tracked for follow-up).

```bash
vendor/bin/phpunit                                       # all suites
vendor/bin/phpunit --testsuite Unit                      # fast edit loop
vendor/bin/phpunit --testsuite Integration               # process-spawning legs
UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --testsuite Golden # refresh tests/Golden/*.json
```

`phpunit.xml` sets `failOnWarning` and `failOnNotice` — any deprecation
fails the build. Reporter tests build a synthetic `Report` with `Cluster`
and `Block` instances and never run the pipeline. Use `NullOutput` when
invoking stages directly.

## QA gates

Every gate CI runs must stay green on a PR:

```bash
vendor/bin/phpstan analyse   # phpstan.neon — level 6, src/ only
vendor/bin/psalm             # psalm.xml  — errorLevel 6, src/ only
```

- Psalm runs with no committed baseline — new findings must be fixed, not
  suppressed.
- `declare(strict_types=1);` on line one, `final` classes by default,
  constructor promotion + `readonly` where possible.
- PSR-12 holds exception-less: every control body in `src/` and `bin/` is
  braced (one-line guards included) and `use` import blocks precede
  executable code — the repo deliberately ships no `.php-cs-fixer`/`phpcs`
  config; the posture is kept by the brace-posture belt
  (`tests/Unit/Style/StyleBracePostureBeltTest.php`) plus review (sh-14
  swept the CLI/parallel/persistence hot files; RIDER-A sh-14/R-3 swept
  the repo-wide remainder). Alternative-syntax template legs
  (`if():`-style, `HtmlReporter`) are an exempt class — brace-converting
  them would move rendered report lines — and the belt pins that
  exemption roster by count.
- Any cluster- or `summary`-shape change in `JsonReporter::build()`
  requires a `JsonSchemaSpec::SCHEMA_VERSION` bump and a Golden
  regeneration (see "Schema bumps" in `AGENTS.md`).
- Opt-in keys that never appear in a default payload are not version
  events — the carve-out is documented on `JsonSchemaSpec` itself.
- Local links in `README.md` are resolved fail-loud by the `docs-links`
  CI job: every markdown link target you add must exist, and any
  hash-fragment must match a real heading.
- Extension surfaces have fixed wiring recipes in "Adding things" in
  `AGENTS.md` (six-site CLI flag rule, reporter/pipeline-stage
  registration, block kinds, pattern tags, DB symbol packs, normalization
  plugins, architectural analyzers).

## Agent skills

The same recipes ship as machine-readable skills under `.claude/skills/`
— 20 in total. The seven phpdup-specific ones:

| Skill | Wires |
|-------|-------|
| [`add-cli-flag`](.claude/skills/add-cli-flag/SKILL.md) | new CLI flag across `Command`/`ConfigLoader`/`Config`/schema/docs |
| [`add-reporter`](.claude/skills/add-reporter/SKILL.md) | new output format under `src/Reporting/` + `ReportStage` + flag |
| [`add-pipeline-stage`](.claude/skills/add-pipeline-stage/SKILL.md) | new cooperative stage in `src/Pipeline/Stages/` |
| [`add-pattern-tag`](.claude/skills/add-pattern-tag/SKILL.md) | new pattern-recognizer tag on `PatternRecognizer` |
| [`add-phpunit-test`](.claude/skills/add-phpunit-test/SKILL.md) | PHPUnit 10.5 unit test mirroring `src/` layout |
| [`add-language-profile`](.claude/skills/add-language-profile/SKILL.md) | framework tuning profile + detection test |
| [`add-db-symbol-pack`](.claude/skills/add-db-symbol-pack/SKILL.md) | ORM/DB-aware symbol pack + `KNOWN_PROFILES` entry |

The remaining thirteen are general-purpose PHP/TUI/skill-management
guides (`php-best-practices`, `phpunit-skill`, `phpstan-fixer`,
`building-tui-apps`, …); `.opencode/skills/` mirrors a subset for OpenCode.

## Documentation map

### Reference

| Topic | File |
|-------|------|
| CLI flag & sub-command reference | [`docs/CLI.md`](docs/CLI.md) |
| HTTP API server (`phpdup serve`) | [`docs/SERVER.md`](docs/SERVER.md) |
| CI/CD integration recipes | [`docs/CI.md`](docs/CI.md) |
| JSON config schema | [`docs/config-schema.json`](docs/config-schema.json) |
| ML pair-similarity sidecar | [`docs/ML.md`](docs/ML.md) |
| ML training corpus format | [`docs/ml-corpus-format.md`](docs/ml-corpus-format.md) |
| Plugin extension surfaces | [`docs/PLUGINS.md`](docs/PLUGINS.md) |
| Release & distribution process | [`docs/RELEASE.md`](docs/RELEASE.md) |
| Playground front-end | [`docs/PLAYGROUND.md`](docs/PLAYGROUND.md) |
| JetBrains IDE plugin contract | [`docs/JETBRAINS_PLUGIN.md`](docs/JETBRAINS_PLUGIN.md) |
| Benchmark harness & results | [`bench/README.md`](bench/README.md) |

### Architecture decision records

| ADR | Decision |
|-----|----------|
| [0001](docs/adr/0001-cooperative-pipeline.md) | Cooperative pipeline architecture (stages yield between pumps for live TUI repaint) |
| [0002](docs/adr/0002-anti-unification.md) | Path-based anti-unification (hole extraction) |
| [0003](docs/adr/0003-similarity-stack.md) | Three-tier similarity stack (hash → Jaccard/APTED → IR/ML) |
| [0004](docs/adr/0004-agent-tool-surface.md) | Agent tool surface on the HTTP server (MCP tools) |
| [0005](docs/adr/0005-upstream-homesteading.md) | Upstream homesteading: adopt-what-exists |

### Algorithms

| Topic | File |
|-------|------|
| Clustering | [`docs/algorithms/clustering.md`](docs/algorithms/clustering.md) |
| Anti-unification | [`docs/algorithms/anti-unification.md`](docs/algorithms/anti-unification.md) |

### Tutorials

| Tutorial | File |
|----------|------|
| Refactoring 10K lines of duplicated code | [`docs/tutorials/refactoring-10k-lines.md`](docs/tutorials/refactoring-10k-lines.md) |
| phpdup on Laravel projects | [`docs/tutorials/laravel.md`](docs/tutorials/laravel.md) |
| Anti-unification deep dive | [`docs/tutorials/anti-unification-deep-dive.md`](docs/tutorials/anti-unification-deep-dive.md) |

## License

By contributing you agree that your contributions are licensed under the
MIT license — see [`LICENSE`](LICENSE).
