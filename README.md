# phpdup — AST-based PHP duplicate-logic detector

> A semantic clone detector and refactoring assistant for PHP codebases.
> Behaves more like an "extract function" advisor than a copy/paste finder.

[![CI](https://github.com/detain/php-dup-finder/actions/workflows/ci.yml/badge.svg)](https://github.com/detain/php-dup-finder/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/php-dup-finder/branch/master/graph/badge.svg)](https://app.codecov.io/gh/detain/php-dup-finder)
[![PHP Version](https://img.shields.io/badge/php-%5E8.3-blue.svg)](https://www.php.net)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

`phpdup` parses every file in a PHP codebase into an Abstract Syntax
Tree, normalizes those ASTs into a canonical form, and finds clusters
of **parameterizable duplication** — places where the *shape* of the
code repeats and only literals, identifiers, method names, table
names, or *whole optional segments of code* vary.

For each cluster it doesn't just point at the duplicates, it tells you
**what the abstraction would look like** — its parameter list, types,
and a suggested function name — ready to drop into a refactor. Duplicated
shapes are how drift starts: every bug fix, policy change, or security
patch must be repeated across all N copies, and any copy missed becomes a
latent divergence.

![phpdup CLI scanning a fixture corpus](docs/media/cli-basic.gif)

Concretely: `tests/Fixtures/notify` holds three copies of one idea —
`notifyHigh`, `notifyMid`, `notifyLow`, each mailing a different role
string behind a different `$score` threshold — and one scan reports them
as a single cluster. The output below is this build's real stdout from
a checkout of this repo. What was trimmed, by class: elided as `…` —
the scan-progress preamble with its headline count box and the
"showing top N" notice, and the machine-specific member-location table
(absolute paths); cut at the closing fence — the run's advisory tail
(`placement:`, `patterns:`, the `✓ confidence · safety` verdict) and
the closing `✓ summary` / `ℹ files` footer rows:

```text
$ bin/phpdup analyze tests/Fixtures/notify --plain
…

── Cluster #1   similarity 1.00   impact 36   members 3   EXACT ────────────────
…

── Suggested abstraction ───────────────────────────────────────────────────────
┌───────────────────────────────────────────────────────────────────────────────────────┐
│  function notifyByThreshold($user, int $score, int $threshold, string $value): mixed  │
└───────────────────────────────────────────────────────────────────────────────────────┘

── Holes ───────────────────────────────────────────────────────────────────────
╭────────────┬────────┬─────────┬────────────────────────────────╮
│ PARAM      │ TYPE   │ KIND    │ OBSERVED                       │
├────────────┼────────┼─────────┼────────────────────────────────┤
│ $threshold │ int    │ literal │ 10, 20, 30                     │
│ $value     │ string │ literal │ 'admin', 'moderator', 'editor' │
╰────────────┴────────┴─────────┴────────────────────────────────╯
```

The "Suggested abstraction" box is the function signature phpdup is
recommending you extract; the "Holes" table lists every parameter with
its inferred type and the values observed across cluster members — the
threshold and the role string *are the parameters of the abstraction*,
ready to apply. Compare with classic copy/paste detectors, which only
highlight the duplication.

The GIF is one deliberately capped demo — `--limit=2` over
`tests/Fixtures`, so it shows two clusters. A real run is bigger: a
self-scan of phpdup's own tree, `bin/phpdup analyze src`, ends with
`266 files · 8710 blocks · 108 clusters · 6387 duplicated lines ·
4320 total impact`, its largest cluster an EXACT match on 58 members
(impact 171), and the CLI prints the top 50 by impact (`--limit`).
Across src/ and bin/ the sources carry 25,418 brace characters — the
brace-posture belt re-measures that count at runtime and fails if the
stated figure drifts. These figures are not hand-transcribed: they
were re-measured live on 2026-12-26 at the RIDER-B landing (base `37d506b6`) with the
verbatim command
`bin/phpdup analyze src --no-cache --no-incremental --json <file>`
(single cold run, raw JSON archived outside the repo). They supersede
the 2026-12-24 closeout figures (8709 blocks · 105 clusters · 6278
duplicated lines · 4226 total impact): the repo-wide brace sweep is
the only src/ change between the two measurements, and braced bodies
move the near-duplicate families these counters report (clusters +3,
duplicated lines +109, impact +94, blocks +1). The committed raw
artifact `bench/results/self-scan-b6dd9010.json` (recorded 2026-12-23
at tip `b6dd9010`, byte-identical across two cold runs) remains the
evidence chain for the figures as of that tip (provenance law:
[`bench/results/README.md`](bench/results/README.md)).

---

## Quick start

### Prerequisites

**Platform.** phpdup runs on **PHP 8.3 or newer** — the floor is
`"php": "^8.3"` in [`composer.json`](composer.json), and the CI matrix
tests 8.3, 8.4 and 8.5. Two extensions are hard requirements:
**`ext-hash`** and **`ext-mbstring`** sit in `composer.json`'s `require`
(not `suggest`), so `composer install` refuses without them — and a phar
run needs them in the host PHP as well.

**Feature-gating extensions.** Five more change what a run can do without
ever blocking it:

| Extension | Gates | Without it |
|-----------|-------|------------|
| `ext-pcntl` + `ext-posix` | the forked worker pool (`--workers`/`-j`) and the cooperative SIGINT/SIGTERM handling | phpdup prints a serial-fallback notice at default verbosity and scans in-process on one core (same results, no speedup) |
| `ext-curl` | outbound HTTP for the `--ml-pair-url` sidecar and `phpdup audit` LLM batches | both legs ride PHP's stream transport instead — curl is the arm with the richer error reporting |
| `ext-gmp` | the n-gram similarity popcount fast path | a byte-table fallback runs automatically |
| `ext-inotify` | kernel file events behind `--watch` | the watcher falls back to polling |

The serve-tier deep dive for the fallback notices and worker posture is
[`docs/SERVER.md`](docs/SERVER.md#concurrency-posture) ("Concurrency
posture"); `composer.json`'s `suggest` block carries the accelerator
notes.

**A cold-cache install is a long step.** From source, `composer install`
downloads the whole locked graph — a little over 100 packages, including
the pinned `sugarcraft/*` dist-zips fetched from GitHub. `composer.lock`
is committed (since once-S127), so every clone installs exactly the same
dependency bytes: no per-clone re-resolution and no drift between
machines. The download itself is still a multi-minute first step — plan
around it.

### Install

> **Status (verified cold-shell, 2026-12-05):** the `v1.0.0` release now
> carries `phpdup.phar` and its `phpdup.phar.sha256` sidecar — attached
> 2026-12-05 on owner ruling and re-attached the same day at the fix1 tip,
> commit `afc3f44` (the default-cache posture under the phar was repaired in
> that fix; earlier builds red-flagged any run that found clusters).
> The phar URLs below work verbatim in a clean shell. The release
> **workflow**'s additional attachments — the tag-bound signed manifest and
> signature that `phpdup self:update` verifies
> ([docs/RELEASE.md](docs/RELEASE.md)) — arrive with the next `v*` tag;
> until then the upgrade path is re-downloading the two files below, not
> `self:update`.

**PHAR (recommended).** The build is self-contained: every runtime
dependency is bundled and nothing is downloaded at run time. It needs host
PHP 8.3+ with `ext-hash` and `ext-mbstring` (see Prerequisites above):

```bash
curl -sSLO https://github.com/detain/php-dup-finder/releases/latest/download/phpdup.phar
curl -sSLO https://github.com/detain/php-dup-finder/releases/latest/download/phpdup.phar.sha256
sha256sum --check phpdup.phar.sha256    # sidecar format: "<hash>  phpdup.phar"
sudo install -m 755 phpdup.phar /usr/local/bin/phpdup   # one step: copy with mode 0755, root-owned
phpdup --version                        # sanity check: "phpdup 1.0.0"
```

Without root: `mv phpdup.phar ~/.local/bin/phpdup && chmod +x ~/.local/bin/phpdup`
— any directory on your `PATH` works the same. The `chmod` is mandatory, not
cosmetic: the release asset lands mode 0644/0664 and `mv` preserves it, so
without the bit the very next command dies with *Permission denied*.

**Windows (PowerShell).** The POSIX recipe above leans on `curl`, `sha256sum`
and `install(1)`, none of which is guaranteed on Windows; this route needs
only stock PowerShell and a `php` on `PATH`:

```powershell
Invoke-WebRequest -UseBasicParsing https://github.com/detain/php-dup-finder/releases/latest/download/phpdup.phar -OutFile phpdup.phar
Invoke-WebRequest -UseBasicParsing https://github.com/detain/php-dup-finder/releases/latest/download/phpdup.phar.sha256 -OutFile phpdup.phar.sha256
if ((Get-FileHash phpdup.phar).Hash -ieq (Get-Content phpdup.phar.sha256).Split(' ')[0]) { 'sha256 OK' } else { throw 'phpdup.phar checksum mismatch' }
php phpdup.phar --version      # sanity check: "phpdup 1.0.0"
```

`-ieq` because `Get-FileHash` prints uppercase hex while the sidecar is
lowercase. NTFS has no executable bit to set, so the artifact runs through
the interpreter (`php phpdup.phar …`); to get a bare `phpdup` verb, drop a
`phpdup.cmd` shim (`@php "%~dp0phpdup.phar" %*`) in a directory on `PATH`
next to the phar.

Caches: a run writes its disk caches under `cache_dir`, which defaults to the
relative `.phpdup-cache` materialised against the current working directory.
Under a read-only cwd that directory cannot be created. The analysis stores
degrade quietly — an uncreatable (or untrusted) cache dir is a run-wide miss,
never an error — but one end-of-run write is mandatory: `clusters.list`, the
cluster-id index, is placed unless the scan found no clusters. So a read-only
cwd fails loudly (exit 1, `creating directory ... failed: the parent
directory denies write access (Permission denied) — run from a writable
location or address the path under one`) whenever it finds duplicates, and
exits 0 with the cache silently
unused when it finds none. Run from a writable directory, or point
`cache_dir` at an absolute path in the root `phpdup.json` (no `--cache-dir`
CLI flag exists).

The sidecar confirms the download arrived intact; it authenticates nothing.
On reproducibility: `composer.lock` is tracked (once-S127), and two builds
of the same tree were compared — every packaged file came out
byte-identical except the build instant `build-phar.php` stamps into
`dist-info.json`, so the archive as a whole is **not** byte-reproducible
across builds. The published hash therefore pins the identity of *the
attached build*; a rebuild from the same tree reproduces its contents, not
its checksum.

The artifact's bootstrap is a build-time pairing the launcher bytes freeze:
`build-phar.php` embeds the real dispatch script as the in-archive file
`phpdup-stub.php` and generates the kernel-visible stub to load exactly that
name, and `phpdup-stub.php` in turn requires `phar://<the running
archive>/vendor/autoload.php` — the autoloader must sit at the archive root
under that exact name. A bare `php -r` repack (a fresh `Phar` object with
the entries copied out) does not carry the custom launcher: the regenerated
default stub looks for an `index.php` that phpdup does not ship, so the
clone fails `phar error: "index.php" is not a file in phar` and the build
metadata (version/dist-info stamps) rides along into the void. To change an
artifact, rebuild it (`php -d phar.readonly=0 build-phar.php`) and check it
against the tree with `composer verify:phar`. Do not confuse
`phpdup-stub.php` with `_autoload.php` — the latter is the bootstrap
`--apply` lands beside the extracted abstractions under `Refactored/` (see
[docs/CLI.md](docs/CLI.md)), and nothing in a phar loads it.

**Composer — not yet a one-line route (measured 2026-12-05).**
`composer require detain/php-dup-finder` fails in a fresh stable project
before anything installs: Packagist lists exactly one version, `v1.0.0`,
whose metadata requires the `sugarcraft/*` libraries at plain `dev-master`,
and a `minimum-stability: stable` root refuses them. At the repo tip those
dependencies are 15 `dev-master#<sha>` pins — pinned dev versions are no
more transitive than floating ones. Re-syncing Packagist cannot help while
the only tag's tree is the pre-once-S11 May code, which additionally fatals
at report time on the renamed `SugarCraft\*` classes (once-S14) — even a
stability-flagged resolve lands on dead code. The composer channel opens
when `sugarcraft/*` ships resolvable tags and phpdup is re-tagged on top;
until then, the choice is the phar above or **from source**:

```bash
git clone https://github.com/detain/php-dup-finder.git
cd php-dup-finder && composer install
```

Then run the CLI from the checkout via its launcher — e.g. a smoke-test
self-scan, `bin/phpdup analyze src` (phpdup's own tree, from inside the
checkout). The Analyze/View sections below keep the installed spelling;
substitute this launcher for `phpdup` there, and point it at a path in
**your** project instead.
To upgrade a source install: `git pull && composer install`.

### Analyze

**Command spelling.** Everything below uses the installed spelling,
`phpdup` — the phar dropped on your `PATH` (or the Windows `phpdup.cmd`
shim above). Running from a source checkout, substitute the launcher
`bin/phpdup` for `phpdup` on every line: artifact and checkout register
the identical command surface (the launch-parity belt pins the stub and
`bin/phpdup` against each other), so the spellings differ only in where
the code lives.

`app/` below is a placeholder — replace it with the directory (or file)
in **your** project that you want scanned. A path that does not exist is
refused loudly (`phpdup: path not found`, exit 2) rather than silently
scanning nothing, so a pasted example cannot give a false-clean run.

```bash
# Scan and see top clusters in CLI
phpdup analyze app/

# Multi-format output: JSON + HTML report (report names below are
# examples — do not write the JSON report to `phpdup.json`; that is the
# config file `phpdup init` owns)
phpdup analyze app/ --json dupes.json --html phpdup-report --min-impact 30

# CI gate (exact clones only). --min-impact only filters the report — a
# scan that finds clusters still exits 0 — so gate with --fail-on-impact
# (exit 3 when the largest single cluster's impact >= N; same per-cluster
# maximum formula as the shipped GitHub action) or --max-clusters
# (exit 3 when the cluster count exceeds N).
phpdup analyze app/ --exact-only --fail-on-impact 50
```

**Zero clusters is a verdict, not a diagnosis.** A run that reports
`no clusters above threshold — clean.` may have found a genuinely
clone-free corpus — or thresholds tuned for a differently-shaped tree:
`--auto-tune` probes the corpus and picks size-appropriate defaults,
and lowering `--min-impact` surfaces smaller families (the CLI prints
this hint under the clean verdict too).

### Project config (`phpdup.json`)

`phpdup init` scaffolds a config file in the current directory, baked from
the profile it auto-detects (`GENERIC` when no framework marker is present
— pass `--profile=<name>` to choose one). Edit it afterwards; every field
is listed in [`docs/CLI.md`](docs/CLI.md#configuration-file) and in the
machine-readable [`docs/config-schema.json`](docs/config-schema.json).

**A root `phpdup.json` is never auto-discovered.** Settings reach a run
only through `-c`/`--config`, and no environment variable supplies a config
path either. Without the flag, the file `init` wrote is inert — you get the
built-in defaults, not your settings (`src/Cli/ConfigLoader.php`: the
config layer runs only when `--config` names a file). So carry the flag on
every command the config is meant to steer — the gate included. Run the
flow from your project root (`init` writes to the current directory); in a
source checkout substitute `bin/phpdup` per the command-spelling convention
above:

```bash
phpdup init                                        # writes ./phpdup.json (current directory)
phpdup analyze -c phpdup.json --validate-config    # schema-check it: exit 2 names the offending key
phpdup analyze app/ -c phpdup.json                 # scan with your settings
phpdup analyze app/ -c phpdup.json --exact-only --fail-on-impact 50   # gate CI on them
```

The one config phpdup *does* find on its own is a dot-prefixed
`.phpdup.json` **inside the tree being scanned** — a per-directory override
admitted only for the keys that make sense per subtree (`exclude`,
`exclude_reset`, `min_block_size`, `max_block_size`, `normalization_mode`,
`ngram_size`, `kinds`, `db_aware`, `trinity_collapse`, `low_memory`); a
root-only key in one of those files is refused loudly (exit 2), never
silently ignored.

For a key several layers name, the highest tier that speaks wins:
**CLI flag > `-c` config file > `--profile` tier > built-in defaults** — see
[`docs/CLI.md`](docs/CLI.md#configuration-precedence).

### View report

```bash
# Open HTML report in browser
xdg-open phpdup-report/index.html   # Linux
open phpdup-report/index.html       # macOS

# Or query the JSON report written above
jq '.clusters | length' dupes.json
```

Windows has both routes:

```bat
start phpdup-report\index.html                    REM Windows (cmd)
```

```powershell
Invoke-Item phpdup-report\index.html              # Windows (PowerShell)
```

---

## Key CLI flags

| Flag | Default | Description |
|------|---------|-------------|
| `--config`, `-c` | — | Load settings from a JSON config file — a root `phpdup.json` is **not** auto-discovered, so name it (`-c phpdup.json`); see [Project config](#project-config-phpdupjson) |
| `--json FILE` | — | Structured JSON report |
| `--html DIR` | — | Interactive HTML report |
| `--min-impact N` | `20` | Minimum cluster impact to include — the *removable duplicated lines* quantity (per-file interval-union coverage of the members × (members−1)/members), the line count a refactor could delete, not an AST-node count. Default `20` measures 20 removable lines |
| `--min-block-size N` | `8` | Minimum AST node count per block |
| `--kinds K1,K2` | all | Block kinds to analyze: `method`, `closure`, `function`, `if`, `for`, etc. |
| `--exact-only` | off | Skip near-duplicate detection (fast Type-1 only) |
| `--optional-blocks on/off` | `on` | Enable Type-3 / optional-segment detection |
| `--mode strict/default/aggressive` | `aggressive` | Normalization strictness |
| `--similarity N` | `0.80` | Jaccard threshold for near-duplicate phase |
| `--db-aware` | off | Enable ORM-aware semantic deduplication (Eloquent, Doctrine, PDO, etc.) |
| `--workers N`, `-j` | `0` | Worker count (`0` = auto-detect from CPU cores) |
| `--auto-tune` | off | Probe corpus and pick size-appropriate defaults |
| `--tui` | off | Show interactive SugarCraft dashboard |
| `--watch` | off | Re-run analysis on file changes (inotify-preferred; poll fallback when the inotify extension is unavailable) |

**Text-kind disclosure posture.** When the text tier is armed (`--kinds`
naming it), phpdup folds non-PHP files into matchable blocks:
admit-roster: js mjs cjs jsx ts tsx json tpl twig yaml yml sh bash zsh css scss html

These are secret-dense classes by nature (deploy YAML, shell scripts,
configs, templates). Blanking governs MATCHING only — the folded evidence
carries the blanked projection — while every surface that embeds member
source text (HTML source panes, the JSON source/evidence payloads,
`--patch`/`--diff`, evidence packs, audit markdown) re-reads the file and
publishes its ORIGINAL bytes: a password planted in a scanned `.yaml`
appears verbatim in the report. That is the ruled posture — disclosure,
not redaction (roster-S64, OWNER ruling 2026-12-03; there is no redaction
knob). SARIF and GitLab SAST outputs embed no source text at all, only the
raw file path and line coordinates. Where the report mints strings
(cluster names, the fold stream) the scrubbed class is the stream-forging
control bytes only (NUL/LF/CR/ESC) — other control bytes in a minted name
ride raw, and the fold stream's control-free status comes from the
tokenizer gate; secrets are scrubbed nowhere. A report written over a
secret-dense tree contains those secrets — ship and store it like the
sources it quotes. The text-tier entry in
[`docs/CLI.md`](docs/CLI.md#block-kinds) states the same posture in full.

Full reference: [`docs/CLI.md`](docs/CLI.md)

---

## Documentation

| Topic | File |
|-------|------|
| CLI flag reference | [`docs/CLI.md`](docs/CLI.md) |
| HTTP API server (`phpdup serve`) | [`docs/SERVER.md`](docs/SERVER.md) |
| CI/CD integration recipes | [`docs/CI.md`](docs/CI.md) |
| JSON config schema | [`docs/config-schema.json`](docs/config-schema.json) |
| ML pair-similarity sidecar | [`docs/ML.md`](docs/ML.md) |
| ML training corpus format | [`docs/ml-corpus-format.md`](docs/ml-corpus-format.md) |
| Release & distribution process | [`docs/RELEASE.md`](docs/RELEASE.md) |
| Playground front-end | [`docs/PLAYGROUND.md`](docs/PLAYGROUND.md) |
| JetBrains IDE plugin contract | [`docs/JETBRAINS_PLUGIN.md`](docs/JETBRAINS_PLUGIN.md) |
| Plugin extension surfaces | [`docs/PLUGINS.md`](docs/PLUGINS.md) |
| Contributing — dev setup, QA gates, full docs map (ADRs, tutorials, agent skills) | [`CONTRIBUTING.md`](CONTRIBUTING.md) |

---

## Table of contents

The long-form guide sections were moved into the docs tree; this index maps
each topic to where it actually lives. Every link is checked in CI.

- [Quick start](#quick-start) — install the phar, or from source
- [Key CLI flags](#key-cli-flags) — the everyday table
- [Project config](#project-config-phpdupjson) — `phpdup init`, and the `-c` the file needs to bind
- [CLI reference](docs/CLI.md#cli-reference) — full flag and sub-command reference
- [Sub-commands](docs/CLI.md#sub-commands) — `analyze` / `audit` / `serve` / `init` / `self:update` / `completion`
- [Tuning & Type-3 detection](docs/CLI.md#tuning) — thresholds, normalization modes, `--optional-blocks`, `--db-aware`, `--trinity-collapse`
- [Output formats](docs/CLI.md#output) — JSON, HTML, SARIF, GitLab SAST, diff, checkstyle, CSV, Prometheus, time-series, Graphviz, PlantUML, refactor patches, PHPUnit skeletons
- [File counters](docs/CLI.md#what-the-file-counters-mean) — scan signals, skips, exclude typos, parse failures
- [Runtime flags](docs/CLI.md#runtime) — workers, memory ceiling, cache toggles
- [Cache retention and pruning](docs/CLI.md#cache-retention-and-pruning) — content-addressed disk cache, documented rm-based reclaim
- [TUI and watch mode](docs/CLI.md#tui--watch) — `--tui`, `--theme`, `--watch`, keyboard shortcuts
- [CI baseline gate](docs/CLI.md#ci--baseline) — `--baseline` / `--baseline-out`, incremental exit-code 4 workflow
- [Config validation](docs/CLI.md#validation) — `--validate-config`
- [Self-update](docs/CLI.md#selfupdate--options) — `phpdup self:update` and the signed-manifest contract
- [Exit codes](docs/CLI.md#exit-codes) — the one source-of-truth table: `0` / `1` / `2` / `3` / `4` / `130`
- [Configuration file](docs/CLI.md#configuration-file) — `phpdup.json` fields (+ machine-readable schema above)
- [Configuration precedence](docs/CLI.md#configuration-precedence) — per-directory overrides, project profiles
- [`exclude` glob dialect](docs/CLI.md#exclude-stacks--the-glob-dialect) — how exclude lists stack
- [Examples](docs/CLI.md#examples) — threshold-gated, CRUD, optional segments, strategy dispatch
- [`phpdup serve` REST API](docs/SERVER.md#routes) — health, sync/async analyze, job polling
- [Server security](docs/SERVER.md#security) — bind defaults, bearer token, path confinement
- [Clustering algorithm](docs/algorithms/clustering.md#clustering-algorithm) — phases, medoid-ball split, complexity
- [Anti-unification](docs/algorithms/anti-unification.md#anti-unification-algorithm) — hole typing
- [Architecture](docs/adr/0001-cooperative-pipeline.md) — cooperative-pipeline ADR (with 0002/0003 siblings)
- [CI integration](docs/CI.md) — composite action (tool ref is pinned by you:
  required `version` input, no floating `master` default since once-S103),
  GitLab/Jenkins/Circle/Travis recipes
- [Tutorials](docs/tutorials/refactoring-10k-lines.md) — 10k-line walkthrough; also [Laravel in practice](docs/tutorials/laravel.md) and the [anti-unification deep dive](docs/tutorials/anti-unification-deep-dive.md)
- [Contributing](CONTRIBUTING.md) — dev setup, test/QA gates, and the full docs map: [ADRs](docs/adr/0001-cooperative-pipeline.md), tutorials, agent skills
- [Benchmarks](bench/README.md) — comparative harness, feature matrix, committed raw results (`bench/results/`)
- [License](#license) — MIT

---

## License

MIT — see [`LICENSE`](LICENSE)
