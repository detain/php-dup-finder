# ADR 0005 — Upstream homesteading: adopt-what-exists (owner ruling b)

**Status**: accepted
**Date**: 2026-12

## Context

The `once__UPSTREAM` scout (finding family `php-dup-finder-once-142`,
UP-01..UP-15) censused machinery phpdup ships privately that either
duplicates fleet doctrine or is fleet property still without a library
home. The owner gate for the list was ruled on 2026-12-03 (plan
§`once-S166`, OWNER_GATES row 11):

> **b — adopt existing upstream equivalents in this program**
> (Pager, FileWatcher re-fork, detectCpuCount, cancelled-bool,
> framing-codec)

Ruling b replaces the planned default (`file-upstream-issue-and-adapt`,
which would have left today's behavior untouched). Its operative word
is **existing**: each item is executed against what the pinned vendor
checkout actually carries today — adopting the equivalent where it
exists, recording honestly where it does not, and inventing no folds
(census law). Every disposition below was re-derived from disk at lane
start, not from the scout's prose.

The pins named throughout are phpdup's own composer-pinned dev-master
checkouts (`vendor/sugarcraft/*`, per the vcs block in `composer.json`):

| package | pin |
|---|---|
| `sugarcraft/sugar-core` | `dev-master#743716bf50c6a515115c4ed4dd57ee3f006093b4` |
| `sugarcraft/sugar-cli` | `dev-master#9db5a262eff06aa93fcc357928657e38d8dbb75d` |
| `sugarcraft/sugar-async` | `dev-master#4775672b027a2ce7e6eb3b845d61f8962db8e281` |

## Decision — one arm per item

### UP-10 · cancelled bool → sugar-async `CancellationSource` — ADOPTED (code)

`PipelineState::$cancelled` (a raw public bool ~40-ish read sites poll,
set by three sinks) is replaced by the fleet's cancellation
vocabulary: `SugarCraft\Async\CancellationSource` (token view:
`CancellationToken`), pinned above. The state object now carries
`public CancellationSource $cancellation`, and the poll sites keep
their bool shape through the read seam `PipelineState::isCancelled()`
— exactly the scout's "one-line swaps" posture.

- Sinks (write `cancel()`): `SignalHandler::install()`'s
  PipelineState arm, `WatchRunner` (boot latch + live-state +
  per-pass adopt), `TuiRunner::runProgramScoped()`.
- Reads (`isCancelled()`): `Pipeline::iter()`, `PreprocessStage`,
  `ClusterStage`, `RefactorStage`, `Command::execute()`'s
  cancelled-verdict, and the pool cancel probes built from the
  state.
- `composer.json`: `sugarcraft/sugar-async` is declared as a direct
  requirement (pin above). It was already installed transitively
  (via `sugar-forms`), so this makes an existing use honest rather
  than adding a new fetch surface.

**Observable behavior**: unchanged for every existing route — first
SIGINT still unwinds cooperative stages and renders the partial
report with the `phpdup: cancelled by user` notice (exit 130
verdict); the second press still reaps direct children and exits 130.
`cancel()` is idempotent, so the double-press taxonomy cannot
disagree with itself. **New capability**: family code (and future
phpdup consumers) can `onCancel()`-subscribe to a phpdup run, and a
sugar-async-side `Retry`/`Timeouts` holder given the token can cancel
the pipeline — the composition the raw bool forbade. Pinned by
`PipelineTest::testCancellationRidesTheSugarAsyncSourceVocabulary()`
(source type, idempotence, exactly-once callback).

### UP-07 · framing-codec cap split → one truth — ADOPTED (code)

The pool frame ceiling is no longer a local number:
`Framing::MAX_FRAME_BYTES` is defined as
`SugarCraft\Async\ForkChannel::MAX_FRAME_BYTES` (16 MiB, pin above),
so "one dialect, one cap, one home" is a code fact across the family,
not just inside phpdup (where once-S74 had already unified the two
phpdup readers). Belt:
`WorkerPoolTest::testPoolFrameCeilingIsTheSugarAsyncForkChannelCeiling()`
pins numeric identity with the upstream constant, the structural
`Framing.php` source line (no local literal may re-fork), and the
agreement with `Application::MAX_BODY_BYTES` — the serve layer's HTTP
admission already carried the same 16 MiB, so both phpdup wire
ceilings and the family codec now hold one number.

**Observable behavior**: the pool's refusal threshold moves from
256 MiB down to 16 MiB, both directions (encode refuses oversized
records; the drain refuses oversized announcements during header parsing).
Legitimate pool records are per-block/per-pair/per-cluster rows —
kilobytes to low megabytes — so no real shape changes verdict; the
change lands entirely on synthetic oversize. One consequence had to
be re-homed honestly: the shell-S13 slow-reader torture pin sized
its fixture at *twice the measured kernel queue + 4 MiB*, which on an
autotuned host (queues observed at 16.4 MiB here) is by definition
now an ILLEGAL frame. The pin keeps its purpose (would-block and
partial-write traversals) by pinning both socketpair queues small via
`ext-sockets` before measuring, making the fixture deterministic and
sub-cap on every host, with a stated-skip arm on hosts where neither
pinning nor sub-cap framing is possible. It was never widened, and
it never will be from app side — that is the point of the adoption.

### UP-04 · `src/Cli/Pager.php` — no upstream equivalent exists; retain (adopt fate)

The scout's claim was re-derived on the pinned checkouts: `sugar-cli`
@9db5a26 ships AutoWidth/Banner/Frame/HelpText/Logo/Section/Stage/
StatusLine/Theme(+Builder) — no pager; `sugar-widgets`' `Paginator` is
a TUI pagination state machine (dots/pages), not a `$PAGER`
integration; `symfony/console` carries no pager either. There is
nothing to adopt today, so ruling b's only executable arm is the one
the acceptance names: **Pager's fate is adopt — keep it in-tree, not
delete** — which resolves the once-010 (f10) detail-pane dependency:
the scroll/paginate remediation family (e.g. once-S61's clamp
neighborhood `PhpdupModel.php:654-665`) may build on Pager's survival
instead of a deletion. **Observable behavior: none** (file untouched,
321 L as-is). The `sugar-cli` pager venue proposal stays an upstream
conversation item; had it existed, this step would have moved Pager
onto it, and the retained class is already shaped for that move (the
scout rated it the family's reference implementation).

### UP-05 · `src/Watch/FileWatcher.php` — premise refresh: the upstream watcher venue now exists; retain; the row is the proposal inventory

Refreshed 2026-12-23 (once-081), re-derived from disk at lane start
per this document's own law. The row used to open by claiming no
vendor library ships a file watcher. Upstream sugar-async landed a
file-watch primitive on 2026-12-09 (`409365d6af`): the `Watcher`
interface (`on(string $path, callable $onChange)`, `watch()`,
`stop()`; a manual `tick()` for the polling family) and the
stat-based `PollingWatcher`. The claim survives only in the narrow,
adoption-governing sense: phpdup's pinned copy does not carry those
classes — `composer.lock` holds sugar-async at
`dev-master#7e15ddcd77577d519facffa36b330b67aa04aa60` (3d5b6c0's
vendor-drift refresh moved the pin past the S166-era number in the
table above), and the installed src greps zero for
`interface Watcher`, `class PollingWatcher` or
`class InotifyWatcher`. The watcher cannot adopt a venue that is
not on disk, and deleting the file would break
`phpdup analyze --watch` outright, so the file stays **retained**
under the adopt fate.

What the refresh changes is the contribution target. The real gap
inventory between the fleet and phpdup's 985-line
`src/Watch/FileWatcher.php` is five gaps — each a documented row,
each a propose-upstream, none funded by this step:

1. **Subtree semantics on the `Watcher` contract.** Upstream `on()`
   is per-path; the contract carries no subtree coverage. phpdup's
   law — the kernel watch set covers the scan root and every
   existing watchable subdirectory, follows directory creation
   under watched parents, and adopts whole-moved directories by
   walking an `IN_MOVED_TO` arrival to the start-time depth (the
   `FileWatcher` class docblock) — is the design offered upstream.
2. **The inotify tier.** Upstream ships the polling leg alone;
   `Watcher.php`'s own docblock records that "no inotify binding
   exists anywhere in this repo today" and reserves the
   push-driven `InotifyWatcher` seat whose observable semantics
   must preserve the three `PollingWatcher` laws (a burst
   coalesces to one callback per changed path per generation; the
   baseline is state-never-event; creation and deletion both
   signal with the post-change state). phpdup already runs
   recursive inotify behind a named backend seam
   (`FileWatcher::BACKEND_INOTIFY`) — one offer funds this tier
   and the gap-1 recursion law together.
3. **`killAllDirectChildren` on sugar-core's
   `Util/Proc/BoundedShutdown`.** The pinned class carries
   `terminateBounded`/`terminateAndAwaitExit`/`escalate`/
   `waitBounded`/`hasExited`/`reapIfExited` — and no
   direct-children census arm (vendor grep: zero). The
   no-orphan /proc-PPID walk private to `SignalHandler`
   duplicates that arithmetic (once-200); the arm proposal is
   upstream's, and the fold waits for its landing. The migration
   venue was booked at **once-S106** — the BoundedShutdown
   adoption step that locked
   `WorkerPool`/`ServeCommand`/`SignalHandler` for exactly this
   family — which has since LANDED its bounded-drain leg: the
   cited `SignalHandler::reapDirectChildren()` docblock records
   the adoption PARTIALLY LANDED (the shared-poll drain now rides
   the vendor's `waitBounded`). The /proc census arm itself stays
   in-tree, queued on the upstream arm landing, per once-200.
   This row books the proposal and funds nothing; the census runs
   exactly as before.
4. **`Style::sgrParams` on sugar-style `Style`.** No such member
   exists upstream — the identifier appears in the vendor tree
   only as local variables inside `sugar-cellbuffer`'s private
   CSI scanner. phpdup hand-parses the SGR fold at its
   trusted-span seam (`ViewState::trustedStyle()` — probe
   render, CSI-run fold, fail-safe to `''`), and candy-code and
   candy-top hand-roll the same parser (once-201). The venue
   proposal is upstream's; the local half of once-201 — the
   `countNoun` → `CountPhrase` fold with its obsolete defensive
   comment — is funded in its own program step, not here.
5. **`Util/Cpu::count` on sugar-core.** The venue does not exist
   at the pin (UP-06's honest zero), and the arithmetic lives in
   three repositories — phpdup's `WorkerPool::detectCpuCount()`,
   candy-code's `Workflows/CpuCount`, candy-top's `HostInfo`.
   Propose one `Cpu::count` home upstream; the three folds ride
   future pin refreshes, funded nowhere in this program.

`Debounced`/`AsyncOps::debounce` (pin above) remain recorded as the
engine for the coalescing leg — the hint→debounce→diff loop — the
moment phpdup rides a family watcher venue instead of its own loop
(ride-not-invent, unchanged from the original row).

**Observable behavior: none.** Documentation-only refresh — no
vendor or composer change, no edit to `FileWatcher`, `SignalHandler`
or `ViewState`. Every fold named above rides upstream acceptance
and a scheduled step: once-S106 for the census arm, the pin refresh
for the watcher and `Cpu` legs, and once-201's own local fold for
the countNoun half.

### UP-06 · `detectCpuCount` third copy — honest zero (recorded, no fold)

Re-derived at lane start per the acceptance rule: `grep -rn "function
detectCpuCount" src/` finds exactly **ONE** definition
(`src/Parallel/WorkerPool.php:340`; its cgroup/cpuinfo helpers are
private statics of the same class). The second and third fleet copies
the scout named (candy-code `Workflows/CpuCount`, candy-top
`HostInfo`) live in **other repositories** — not src/ fold targets —
and the sugar-core `Util/Cpu` venue does not exist at the pinned
commit. There is nothing to adopt or fold here; recording this as a
decision (rather than inventing a merge) is what the census law
demands. **Observable behavior: none.**

## Consequences

- `SugarCraft\Async` moves from hidden-transitive to declared-direct;
  the cancellation and framing items above are the only consumers so
  far, and both name their pin in ADR + composer.
- A cross-check guard belongs to any future cap edit: the belt tests
  make `256 * 1024` in `Framing.php` and any local `MAX_FRAME_BYTES`
  literal reds, so a silent re-split is structurally impossible
  without editing this ADR's claim first.
- The retain dispositions (UP-04/UP-05) are decisions, not
  deferrals-by-accident: each names the exact upstream venue it would
  adopt the moment that venue is on disk and adequate. The refresh
  moved UP-05 off the no-venue axis — there the venue is real but
  its pinned copy absent and its contract short of the subtree
  semantics and the inotify tier, so the row now reads as the
  five-gap proposal inventory. once-S106 has since landed its leg
  on the real-but-incomplete venue — the bounded drain now rides
  the vendor's `waitBounded` — while the /proc census arm stays
  queued on the upstream `killAllDirectChildren` landing, per
  once-200.
- Follow-up implementations ride their own steps (S106 for the
  census/BoundedShutdown family; once-010's remediation family builds
  on Pager's survival), per acceptance item 3.
