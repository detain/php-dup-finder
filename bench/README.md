# Benchmark suite

End-to-end comparative benchmark harness for phpdup vs alternative
PHP duplicate-detection tools. Runs every available tool against
every corpus, computes precision/recall/F1 against a synthetic
ground truth, and emits markdown results.

```
bench/
├── corpora.php              # download / regenerate corpora
├── run.php                  # execute every tool on every corpus
├── text-tier-acceptance.php # keyed native text-tier gate + interim jscpd comparator
├── refactor-locality-guard.php # sh-03 warm fork-vs-serial wall guard for the locality-chunked refactor dispatch
├── score.php                # precision/recall/F1 vs ground truth
├── comparative.php          # one-shot quick comparison
├── run-all.sh               # one-liner: corpora → tools → results
├── feature-matrix.md        # hand-curated capability matrix
├── corpora/
│   ├── synthetic-fuzz/
│   │   └── .ground-truth.json    # known duplication topology
│   ├── text-twins/
│   │   └── .ground-truth.json    # JS/.tpl/YAML twin families (text tier)
│   └── …                          # downloaded OSS corpora (.gitignored)
├── tools/                   # auto-downloaded (.gitignored)
└── results/                 # per-run output (.gitignored; labelled
                             # exemplars committed with git add -f,
                             # see results/README.md law 5)
    ├── latest.md
    ├── detection-rate.md
    └── <label>.json
```

## One-liner

```bash
bench/run-all.sh
```

That's the whole benchmark loop:

1. Download `phpcpd.phar` (≈3 MB) into `bench/tools/`.
2. `npm install jscpd@4` into `bench/tools/node_modules/`.
3. Shallow-clone the OSS corpora (Symfony Console, Laravel HTTP,
   PHPUnit, WordPress core).
4. Generate the synthetic-fuzz corpus (deterministic — `generateSynthetic`
   plants fixed structural families, no randomness) and
   the text-twins corpus (deterministic — `generateTextTwins`: JS/.tpl/
   YAML twin families with a committed answer key; pins block
   `[text-twins]`).
5. Run every tool on every corpus with a per-tool wall-time cap.
6. Score detection rate against `.ground-truth.json`.

Steps that can't run on the host (no network, no node, etc.) are
skipped — the harness reports `—` for that tool's column instead of
failing.

Output:

- `bench/results/latest.md` — wall time / RSS / cluster count per
  (tool, corpus).
- `bench/results/detection-rate.md` — precision / recall / F1 on the
  synthetic corpus.

## Running individual pieces

```bash
# Just download / refresh corpora.
php bench/corpora.php
php bench/corpora.php --refresh   # force re-clone
php bench/corpora.php --list      # show plan, exit
php bench/corpora.php --text-twins-only  # plant/verify the text-tier corpus only;
                                         # host-scoped [reports]/host-repo verifiers
                                         # are exempt under this flag (dev boxes with
                                         # unrelated host-file churn can run the exact
                                         # CI command) — all tree pins still enforce

# Run only one corpus across all tools.
php bench/run.php --corpus=synthetic-fuzz --label=initial

# Score a specific run.
php bench/score.php bench/results/initial.json

# Text-tier acceptance (7.1): native keyed-recall gate + informational
# jscpd comparator columns. The gate fails (exit 1) on any miss/false
# positive; the comparator is never a gate. Binary resolution order:
# --jscpd=PATH, $JSCPD_BIN, bench/tools/node_modules/.bin/jscpd, PATH;
# anything < 5.x (or absent) prints an honest [skip] and the leg stays
# green. CI materializes the pinned Rust build per bench/corpus-pins.txt
# [jscpd-rust] and skips green when the download is unreachable.
php bench/text-tier-acceptance.php                      # auto-discover
php bench/text-tier-acceptance.php --no-jscpd           # comparator off
php bench/text-tier-acceptance.php --jscpd=/path/jscpd  # explicit ≥5 binary
php bench/text-tier-acceptance.php --corpus=DIR         # alternative planted root
php bench/text-tier-acceptance.php --out=evidence.json  # machine-readable
```

## Tools probed

| Tool        | Source                       | Auto-installed by run-all.sh |
|-------------|------------------------------|------------------------------|
| **phpdup**  | `bin/phpdup` (this repo)     | always                       |
| phpdup-text | `bin/phpdup --kinds text`    | always (row appears only on PHP-free corpora) |
| phpcpd      | `bench/tools/phpcpd.phar`    | downloads from `phar.phpunit.de` |
| pmd-cpd     | system `pmd cpd`             | no — install separately      |
| jscpd       | `bench/tools/node_modules/.bin/jscpd` | `npm install jscpd@4` |
| simian      | system `simian`              | no — commercial              |

The PHP-only detectors (phpdup structural tier, phpcpd, pmd-cpd,
jscpd's `php:php` matrix row, simian) are shape-skipped on corpora
with zero `.php` files; on the text-twins corpus the matrix keeps a
vacuous comparator out of the table. The text-vs-jscpd comparison for
that corpus is the keyed leg below, which uses the self-contained
jscpd 5.x Rust binary pinned in `corpus-pins.txt` `[jscpd-rust]`.

Missing tools show `—` in the results table; the harness never
errors out because of an absent tool.

Poisoned runs are disclosed, never laundered (once-S11 / PD-BENCH-01,
mirroring `comparative.php`'s M-1 table). A tool run is poisoned when it
exits outside its per-tool ok set: phpdup and phpdup-text accept **only**
rc 0 — the CLI exits 0 even with findings and rc 1 means a runtime error
(`docs/CLI.md`, "Exit codes") — while phpcpd, pmd-cpd, jscpd and simian
also accept rc 1 (their "duplicates found" convention); timeout's 124
and 137 are always poisoned. A poisoned row carries the reason in the
`Error` column of `latest.md` and **nothing measurable**: wall, peak and
clusters are nulled (a partial sample of a killed or crashed run is not a
measurement), the output parse is skipped, and `bench/score.php` excludes
such rows from detection scoring with a `[skip]` disclosure line.

## Detection-rate scoring

The synthetic corpus has a known duplication plan planted by the
`bench/corpora.php` planter and written to `.ground-truth.json` at
generation time. `bench/score.php` judges each tool's reported clusters
against that ground truth with family-granular, containment-aware
scoring: a reported cluster is a true positive when at least 0.6 of its
members are explainable by one family, and a family counts as detected
when one cluster tolerance-matches at least 0.6 of its planted
occurrences, one-to-one within ±2 lines
(`Phpdup\Testing\BenchmarkScoreCalculator`), then emits per-tool
precision / recall / F1 numbers. (once-115: the member-set Jaccard ratio
an earlier revision of this section advertised is `jaccardOnMembers()`,
a retained public helper — `score()` does not consult it.)

This is the single most-honest comparison we can make: for the
synthetic corpus we know the right answer, so any tool's miss / false
positive is mechanically measurable. The OSS corpora are *speed*
benchmarks only — there's no ground truth there.

With no file argument, `bench/score.php` picks the generation to score
by the run JSON's own provenance — `generated_at` newest first, ties by
name, `phpdup_sha` recorded and compared (`bench/run.php` stamps the
pair since once-S93). File mtime is never consulted: copies, restores
and checkouts make it lie, and a stale generation wearing a fresh mtime
must never become the scored one. Rejected candidates and
foreign-generation losers are printed as `[skip]` / `[warn]` lines and
reproduced in the `detection-rate.md` provenance footer.

The text-twins corpus carries the same style of answer key
(`.ground-truth.json` with 4 keyed families: JS type-1/2 trio, renamed
`.tpl` pair, `.yml`↔`.yaml` pair, and a cross-language `.js`↔`.tpl`
family, plus negative controls). `bench/text-tier-acceptance.php`
gates the NATIVE `--kinds text` tier against it — keyed recall must be
exact — and prints the interim jscpd comparator's caught-families /
pairs / recall / f1 / blind spots as informational columns only.

## Feature matrix

`feature-matrix.md` is the hand-curated capability comparison —
where phpdup wins, where it loses, what each tool does that the
others don't. Updated by hand as new features land.

## Adding a tool

1. Implement `Tool<Name>` invocation logic at the bottom of
   `bench/run.php` (look for the existing `runPhpdup` / `runPhpcpd`
   functions for the pattern).
2. Add a row to `feature-matrix.md`.
3. Add an install step to `run-all.sh`.

## Adding a corpus

1. Add an entry to `corpusPlan()` in `bench/corpora.php` (`name`/`url`/
   `ref`/`sparse`/`max_mb` — a public clone target) and commit an
   `[oss-<name>]` pin block in `bench/corpus-pins.txt`; materialization
   refuses an unpinned entry. The locally-planted corpora
   (`synthetic-fuzz`, `text-twins`) are the planter functions there, not
   plan entries. Don't pick anything > 50 MB; the harness clones shallowly
   but huge repos still take minutes to fetch.
2. Run `php bench/corpora.php`.

## CI

The benchmark suite is intentionally not part of `vendor/bin/phpunit`
— it shells out to external tools and downloads corpora. `latest.md`
and `detection-rate.md` are gitignored working renderings and are NOT
"committed periodically" (an old claim in this section, contradicted by
`bench/results/README.md`): published figures are backed by the
LABELLED raw JSONs committed there with `git add -f`, and `detection-rate.md`
regenerates on every `bench/score.php` run with a provenance footer
naming the exact raw file, both shas and both timestamps (once-S93).
The matrix itself isn't gated.

One leg IS gated: the CI job `text-tier-bench`
(.github/workflows/ci.yml, see docs/CI.md) runs
`bench/text-tier-acceptance.php` — the keyed native text-tier recall
must be exact. The jscpd comparator there is informational: its
pinned Rust binary is fetched on a graceful skip, so an unreachable
download or a missing tool never false-reddens the leg.
`tests/Integration/TextTierBenchAcceptanceTest.php` belts the same
gate (with the comparator deterministically skipped) inside the
ordinary Integration suite.
