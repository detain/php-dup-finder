# Refactoring 10K lines of duplicated code

A walkthrough on a legacy PHP codebase. Every figure quoted
throughout this tutorial comes from a synthetic lab extract — 140
files carrying ≈9.4K duplicated lines across 56 clusters — run on
the current build. These are illustrative sample-run numbers, not
benchmark claims: the extract itself is not a committed `bench/`
artifact, so your corpus will differ. The walkthrough's working
goal (illustrative as well, not a measured outcome): shrink the
project by ≈15% via mechanical refactor of the highest-impact
clusters phpdup finds. Commands run from your project root;
`bin/phpdup` stands for the phpdup launcher however you installed it —
the checkout path or the phar on your `PATH`.

## 1. Profile the corpus

```bash
bin/phpdup analyze src/ --auto-tune --plain --summary-only
```

`--auto-tune` probes the corpus file count first, then picks the
three size knobs — `min_block_size`, `max_df`, and
`min_cluster_impact` (the CLI flag is `--min-impact`). Suggestions
fill gaps only: a knob you set explicitly is never overwritten, and
the printed rationale claims only what was actually applied. On the
140-file lab extract the tuner relaxes all three (under 200 files is
the `tiny` band); the `--summary-only` line at the end gives the
headline numbers:

```
phpdup auto-tune: tiny corpus (140 files): relaxing min_block_size=4, min_cluster_impact=0 (--min-impact), max_df=0.5 so small/fixture trees report findings instead of empty output.
✓ summary  56 clusters · 9354 duplicated lines · 9018 total impact
```

(With a bigger tree the same line switches band, e.g. `small corpus
(1500 files): keeping defaults — they target the small/medium
real-world band already.` The `duplicated lines` total sums per
cluster, so members shared across clusters are counted once per
cluster — on copy-heavy trees it can exceed the corpus's own line
count, as it does here (9354 over 6959).)

## 2. Generate the actionable artifacts

```bash
bin/phpdup analyze src/ --auto-tune \
    --html report/                  \
    --refactor-patch  refactor-patches/   \
    --refactor-tests  refactor-tests/     \
    --diff            cluster-diffs/      \
    --csv             clusters.csv        \
    --timeseries      history.jsonl
```

You now have:

- A static HTML site to browse (`report/index.html`).
- One **patch file per cluster** (`refactor-patches/*.patch`).
- One **PHPUnit test skeleton per cluster** (`refactor-tests/*.php`).
- Per-cluster unified diffs (`cluster-diffs/*.diff`) for rapid
  side-by-side review.
- A spreadsheet-friendly CSV (`clusters.csv`) for stakeholders.
- A JSONL history line for tracking duplicate debt over time.

## 3. Sort by **safety**, not just impact

The default sort is `impact:desc` — most code saved at the top. But
the *first* cluster you should refactor isn't the biggest, it's the
**safest big one**. There is no `safety` sort key; the safety-leaning
key is `confidence` — the Ranker's [0..1] "how safe does this
abstraction look" score. Re-rank by confidence:

```bash
bin/phpdup analyze src/ --auto-tune --sort confidence:desc --limit 20 --plain
```

Look at the trailer line on each cluster — a lab-extract run
illustrates both a green and an amber case:

```
  ✓ confidence 1.00 · safety 1.00
  ⚠ confidence 0.82 · safety 1.00
```

Anything ≥ 0.85 is mechanically refactor-able. Anything < 0.6 needs
a human in the loop. To have phpdup drop sub-threshold clusters for
you, add `--min-safety 0.85` — it filters on the trailer's `safety`
number.

## 4. Apply patches

```bash
git apply refactor-patches/F46d4a27a470b5c28.patch
```

If the patch's header says **MANUAL REVIEW REQUIRED**, skip it and
move on — the cluster uses `$this`, closures, or generators that
phpdup conservatively refuses to mechanically rewrite.

## 5. Verify with the auto-generated tests

```bash
cp refactor-tests/ClusterF46d4a27a470b5c28Test.php tests/Refactored/
vendor/bin/phpunit tests/Refactored/ClusterF46d4a27a470b5c28Test.php
```

The tests start as `markTestIncomplete` placeholders. Fill in the
expected return value for each provider row and re-run.

## 6. Track progress

```bash
bin/phpdup analyze src/ --auto-tune --timeseries history.jsonl
```

Each run appends a JSON line with cluster count, duplicated-line
total, and the commit SHA. Pipe to a dashboard:

```bash
jq -s 'sort_by(.timestamp) | map({sha:.commit_sha, lines:.duplicated_lines})' history.jsonl
```

Watch the `lines` number drop as you land refactor PRs.

## 7. Wire the regression check into CI

Add `.github/actions/phpdup` to your workflow with a `fail-on-impact`
gate so a *new* high-impact cluster (introduced after the cleanup)
fails the build:

```yaml
- uses: detain/php-dup-finder/.github/actions/phpdup@<full-commit-sha>   # tag once released — never a floating branch ref
  with:
    paths: src
    version: <full-commit-sha>   # REQUIRED since once-S103 (no 'master' default; branch refs warn)
    fail-on-impact: 100
```

Both `@<full-commit-sha>` placeholders must name the same
immutable ref: a released tag once the release workflow publishes one,
or — the only runnable choice today — a full commit SHA at or after the
once-S11 pin migration (see `docs/CI.md`, "Consumer composite action").

The team can keep shipping; phpdup catches re-introduced duplication
before it lands.

## TL;DR

1. `--auto-tune` to set sensible defaults for your corpus.
2. `--refactor-patch` + `--refactor-tests` for actionable artifacts.
3. Sort by confidence, not impact — `--sort confidence:desc` (there is
   no `safety` sort key).
4. Track over time with `--timeseries`.
5. Gate against regressions with the GitHub Action's
   `fail-on-impact`.

Repeat weekly. A common shape — illustrative, not a benchmarked
promise — is a large drop in duplicate-line count on the first
cleanup pass, with subsequent passes harvesting the long tail.
