# ADR 0001 — Cooperative pipeline architecture

**Status**: accepted
**Date**: 2026-04
**Amended**:

- 2026-11-22 (once-S68 doc-truth wave: live per-stage `YIELD_EVERY`
  values replace the "16-64" band; cancellation-contract census added
  below — the Decision records what was decided, the note records what
  ships).
- 2026-12-04 (once-S121 doc-truth, once-017 + once-065: the
  `ClusterStage` yield unit is streamed rows/batches, not edges; the
  cancellation census fixed — a cancelled clustering run discards its
  partials, nothing is persisted).
- 2026-12-23 (E-67, once-112 + once-145: the cancellation vocabulary
  moves to the `isCancelled()` seam — the raw public `cancelled` bool
  this document originally named retired into the once-S166
  `CancellationSource` + `PipelineState::isCancelled()` pairing (UP-10,
  ADR-0005); the Status note is re-censused and its ScanningStage row
  refreshed (E-07 landed the mid-loop poll); the amendment ledger now
  closes under a single header).

## Context

phpdup runs a 5-stage pipeline: Scanning → Preprocessing → Clustering
→ Refactoring → Reporting. Each stage is non-trivially long-running
on real corpora (10s of seconds for medium projects). The TUI
(`src/Tui/PhpdupModel.php`) needs to repaint progress while the
pipeline is mid-stage; the watch-mode runner needs to interrupt and
restart cleanly when files change; the SIGINT handler needs to
flip a soft-cancel flag and have the pipeline check it without busy-
spinning.

## Decision

Stages implement two interfaces:

```
StageInterface             — name(), run(state, output): void
CooperativeStageInterface  — adds iter(state, output): \Generator
```

Cooperative stages `yield Stage::<self>` periodically (every
`YIELD_EVERY` units of work). The band is a per-stage tuning, not a
shared constant — the live values (verified 2026-11):
`ScanningStage::YIELD_EVERY = 16` files, `PreprocessStage = 32`
files/records, `ClusterStage = 256` streamed rows off the pair-score
workers (edges plus progress bookkeeping rows; the serial leg counts
scored-pair batches instead), `RefactorStage = 4` refactored
clusters. Each tracks its unit's cost per yield: a file take or a
streamed row is cheap (batch widely), a cluster's
anti-unification pass is the expensive one (yield early). The
original text said "typically 16-64" (2026-04); by
2026-11 two of four stages sat outside that band through deliberate
re-tuning, and the constant was renamed into uniform spelling
(`ScanningStage` `YIELD_INTERVAL` → `YIELD_EVERY`, shell-S37) to
match this ADR's vocabulary — the code aligned to the ADR, the band
never did. The `Pipeline::iter()` generator forwards yields to its
caller, who can:

- repaint the TUI between yields
- check `state->isCancelled()` and short-circuit to Reporting — the
  hard guarantee is the PIPELINE boundary (`Pipeline::iter()` skips
  every remaining stage except Reporting once the flag is set; the
  flag is the once-S166 `CancellationSource`, read through the
  `isCancelled()` seam — the raw bool the original text named no
  longer exists); a cancel landing mid-stage only takes effect early
  in the stages that themselves consult the seam (census below)
- inspect mid-run progress via `state->currentTask`,
  `state->stageProgress`, etc.

Non-cooperative stages just implement `run()`; the cooperative
runner falls through to `run()` for them.

## Alternatives considered

- **Threads / multiprocessing**: PHP doesn't ship a thread API at
  the userland level. Forking via pcntl works for parallel work
  inside a stage but doesn't help with mid-stage UI updates from
  the parent.
- **Event-loop / promises** (ReactPHP, Amp): would require a major
  rewrite. The TUI already uses ReactPHP for input handling but the
  pipeline benefits from being driveable synchronously too (CI use,
  tests).
- **Polling thread**: too imprecise; misses fast stages, lags slow
  ones.

The Generator approach is the lightest-weight pattern that buys us
all three needs.

## Consequences

- Every long-running stage must implement `CooperativeStageInterface`
  to be friendly to the TUI / SIGINT / watch.
- `run()` always works as a fallback — call sites that don't need
  yields use it directly.
- Generator overhead is negligible vs the work each stage does.

## Status note — cancellation, as shipped 2026-12 (re-verified 2026-12-23, E-67)

Verified census of `$state->isCancelled()` readers inside the stage
loops (the raw bool this census first catalogued now rides the
once-S166 `CancellationSource`; every read site below goes through
the seam):

- **PreprocessStage** consults it between yields in both its serial
  and streaming legs, and hands the worker pool a cancel predicate
  (`$state->isCancelled()` polled between records, shell-S12 law).
- **ClusterStage** consults it at four mid-loop sites (the windowed
  consume loop in `iter()`; the streamed-row and serial-batch
  scoring legs plus the window-refill guard in
  `scoreCandidateWindows()`) plus the pool predicate, and once more
  at the `formClusters()` entry. On early exit it persists NOTHING:
  `formClusters()` returns before `$state->clusters` is assigned
  (the cancelled → return guard), so a cancelled run ends with no
  cluster set at all. The partial `edges`/`scoredPairs` survive on
  the state only as aborted-run counters (shell-042 accounting),
  never as a reportable cluster set. The older text here made the
  opposite claim (partial persistence shipped under the shell-S37
  caveat); that never matched the code. Prose now chases code:
  cancellation discards partials — if the product later wants
  partial persistence it re-opens as its own step.
- **RefactorStage** consults it between yields in the serial and
  streaming legs, pool predicate included.
- **ScanningStage** used to be the one stage that yielded without
  ever reading the seam — the walk waited out every remaining root
  (precisely the duration the Context calls unbounded) plus the
  sort/dedupe tail before `Pipeline::iter()`'s between-stage
  checkpoint noticed a cancel. That row closed: since E-07 (once-026,
  `80c7461`) the walk polls `isCancelled()` at every `YIELD_EVERY`
  boundary — worst-case lag one batch, the stop lands mid-root — and
  re-checks before the tail, so an abandoned scan never pays for
  sorting a list the pipeline will not consume. The former text
  claimed the opposite (flag-blind walk, fix riding a later lane,
  filed under a finding id since renumbered — the live id for this
  defect is once-026); prose now chases code, and the weak point the
  2026-11 census named is closed.

With the E-07 leg landed, read the Decision's "check
state->isCancelled() and short-circuit to Reporting" as the boundary
guarantee plus all four long-running stages beating it from the
inside.
