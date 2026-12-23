---
name: add-pipeline-stage
description: Adds a new cooperative stage in src/Pipeline/Stages/ following the Scanning→Preprocess→Cluster→Refactor→Report family: StageInterface vs CooperativeStageInterface choice, the YIELD_EVERY constant family and the newer cost-not-count YIELD_BUDGET_SECONDS pump idiom, ProgressListener wiring with NullProgressListener fallback, PipelineState field additions, and threading into Command's buildPipelineFactory() stages array in canonical order. Use when user says 'add pipeline stage', 'new pipeline phase', 'extend the pipeline', or 'add a stage between X and Y'. Do NOT use for modifying existing stages (edit them in place), adding reporters (use add-reporter), or adding new Clusterer sub-phases (those go inside ClusterStage::iter()).
paths:
  - src/Pipeline/Stages/**
  - src/Pipeline/Stage.php
  - src/Pipeline/PipelineState.php
  - src/Pipeline/Pipeline.php
  - src/Pipeline/ProgressListener.php
  - src/Cli/Command.php
  - tests/Unit/Pipeline/Stages/**
---
# add-pipeline-stage

phpdup runs a fixed-order, fully cooperative 5-stage pipeline. Adding a stage means: declaring it in the `Stage` enum, writing the stage class under `src/Pipeline/Stages/`, adding fields to `src/Pipeline/PipelineState.php`, and inserting it into the `stages:` array inside `src/Cli/Command.php`'s `buildPipelineFactory()`. This skill replicates the patterns live in `ScanningStage`, `PreprocessStage`, `ClusterStage`, `RefactorStage`, and `ReportStage`.

## Critical

- **All five shipped stages are cooperative — `ReportStage` included.** Since once-S72 (php-dup-finder-once-087) the reporting tail runs through `CooperativeStageInterface` (`final class ReportStage implements CooperativeStageInterface`), so the TUI repaints during restamp/rank/coherence/architecture/sink work instead of freezing at the end. A plain `StageInterface` (synchronous `run()`, no `iter()`) is still supported by the driver — `Pipeline::iter()` does an `instanceof` check and calls `run()` as one chunk — but NO stage in `src/Pipeline/Stages/` uses that posture today. Default to cooperative for anything with loop-shaped or multi-unit work.
- **There are TWO sanctioned yield disciplines.** The count-capped family is named `YIELD_EVERY` — a `private const YIELD_EVERY` in each count-capped stage — and the time-budgeted variant is `YIELD_BUDGET_SECONDS` (currently `ReportStage` only, `src/Pipeline/Stages/ReportStage.php:115`). No other yield-knob name exists in `src/`; do not invent one. `YIELD_EVERY` real values: `ScanningStage` 16 (per file), `PreprocessStage` 32 (per cache lookup / worker record), `ClusterStage` 256 (per **streamed row off the pair-score workers** — edges plus progress-bookkeeping rows, per ADR-0001's 2026-12-04 amendment; the serial fallback leg counts scored-pair batches), `RefactorStage` 4 (per cluster synthesis — heavy unit). Pick the discipline of the closest neighbour; new stages default to `YIELD_EVERY` unless their per-unit cost is wildly uneven (then read the `ReportStage` pump idiom below).
- **Yield accounting follows COST, not raw item counts** (the once-S72 law, stated in the `CooperativeStageInterface` docblock): units of wildly different work share no honest constant count. When your stage's per-unit cost spans orders of magnitude — like the report sinks — use the `ReportStage` pump idiom instead of `YIELD_EVERY`: a wall-clock budget `private const YIELD_BUDGET_SECONDS = 0.025` with the deadline RE-ANCHORED AFTER EACH YIELD (`$pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;` right after `yield`), so driver time between pumps is never charged to the stage. Fast phases then yield rarely, slow phases often. Count-capped `YIELD_EVERY` stages keep their contracts; budgeting is the newer tool.
- **Cooperative stages MUST yield `Stage::<Self>` enum cases — nothing else.** The `iter()` return type is `\Generator<int, Stage>` (see `src/Pipeline/CooperativeStageInterface`). The yielded value is the stage the work belongs to; drivers use it for sanity checks and multiplexing. Yielding a string or int passes static analysis and breaks the TUI driver.
- **Cooperative stages are `final` with `declare(strict_types=1);`**, namespace `Phpdup\Pipeline\Stages`, and mark `name()`/`run()`/`iter()` with `#[\Override]` (the convention on all five live stages). Psalm runs at errorLevel 6, PHPStan at level 6 over `src/`.
- **Never branch on whether a `ProgressListener` is null.** Constructor takes `?ProgressListener $listener = null` and assigns `$this->listener = $listener ?? new NullProgressListener();` (canonical: `ScanningStage` constructor). Call `$this->listener->onXxx(...)` unconditionally.
- **Honor the soft-cancel contract.** Cooperative loops consult `$state->cancelled` between yields and break out cleanly so the Reporting stage can produce a partial report — `PreprocessStage`, `ClusterStage` and `RefactorStage` all do this, and their parallel venues hand `WorkerPool`/`runStreaming` a closure returning `$state->cancelled` (shell-S12) so workers poll it too. The ONE sanctioned exception is `ReportStage` itself: producing the partial report IS its job, so it runs regardless. `Pipeline::iter()` codifies the same exemption by skipping every non-Reporting stage once cancelled.
- **Stage order is load-bearing.** `Pipeline::iter()` walks `$stages` in array order; downstream stages read state written by upstream stages. Never insert a stage that reads `$state->blocks` before `PreprocessStage`, or `$state->clusters` before `ClusterStage`'s output. Canonical order is fixed: Scanning → Preprocessing → Clustering → Refactoring → Reporting; nothing goes after Reporting.
- **Mutate `PipelineState` directly — do not store cross-run state on `$this`.** Stages are constructed once per pipeline build and Watch/Server re-entry rebuilds generators against a fresh state; `ReportStage`'s pump state is deliberately in-generator-locals ("a Watch/Server re-entry builds a fresh generator, never inherits a stale window").
- **`composer.lock` is tracked** (since once-S127) — regenerate via `composer update` and stage it whenever `composer.json` changes. **PHP 8.3 floor** — no standalone `:null` return type; use `:void`, `?T`, or unions.

## Instructions

### Step 1 — Decide cooperative vs synchronous

Almost always cooperative (`CooperativeStageInterface`): file walks (`ScanningStage`), per-file/per-block work (`PreprocessStage`), pair/edge streaming (`ClusterStage`), per-cluster synthesis (`RefactorStage`), and the whole reporting tail (`ReportStage`). In cooperative form `run()` is only a synchronous drain:

```php
public function run(PipelineState $state, OutputInterface $output): void
{
    foreach ($this->iter($state, $output) as $_) {
        // synchronous drain — pattern from ScanningStage::run
    }
}
```

Implement plain `StageInterface` (just `name()` + `run()`, work done inline) only for genuinely atomic steps with no repaint value — no shipped stage does this today, so justify it in review.

Decide the yield rhythm while you're here: uniform cheap units → `YIELD_EVERY` with the neighbour's bucket; wildly variable per-unit cost (anything touching artifact sinks or thousands of clusters) → the `ReportStage` `YIELD_BUDGET_SECONDS` re-anchor idiom.

**Verify before proceeding:** open the closest existing analogue under `src/Pipeline/Stages/` and confirm the interface and yield shape you chose.

### Step 2 — Add the case to the `Stage` enum

Edit `src/Pipeline/Stage.php`. Add the case in canonical position, then update **all four** members: the case list, `label()`, `index()` (sequential from 0, no gaps), and `ordered()`. Case values are lowercase snake (`case Indexing = 'indexing';`) — `--stage` parsing runs `Stage::tryFrom(strtolower(...))`, and `tests/Unit/Pipeline/StageTest.php` pins `index()`-vs-`ordered()` agreement and the canonical lowercase values.

```php
case Indexing      = 'indexing';
// label():   self::Indexing      => 'Indexing',
// index():   self::Indexing      => 2,  (and bump Clustering to 3, Refactoring to 4, Reporting to 5)
// ordered(): include self::Indexing in the right slot
```

Then update the two `--stage` touchpoints in `src/Cli/Command.php`: the `addOption('stage', ...)` help string hardcodes the value list (`scanning|preprocessing|clustering|refactoring|reporting`) — add yours; the refusal message is built live from `Stage::ordered()` so it self-heals.

**Verify:** `vendor/bin/phpunit tests/Unit/Pipeline/StageTest.php` green before continuing.

### Step 3 — Add fields to `src/Pipeline/PipelineState.php`

`PipelineState` is a deliberate plain mutable record — public fields, no getters/setters. Constructor is `__construct(public readonly Config $config)`; everything else is a defaulted public property. Follow existing conventions:

- Collections: `/** @var list<Foo> */ public array $foos = [];`
- Counters/optional outputs: `public int $xxxTotal = 0;`, `public ?Foo $xxx = null;`
- Timings: add `['xxx' => 0.0]` to the `$timings` array initializer — today it carries `preprocess`, `cluster`, `refactor` (Scanning and Reporting do not mint timing keys). Record deltas in your stage with `microtime(true)` brackets, mirroring `ClusterStage`'s `$state->timings['cluster']` writes.
- Reuse the live TUI fields rather than duplicating them: `$stage`, `$stageProgress` (0.0–1.0; the driver owns the 0.0/1.0 bookend writes, mid-stage values are yours), `$currentTask` (free-text label shown live), `$rssBytes`/`$peakBytes`, `$stageStartTime`, `$runStartedAt` (stamped by `Pipeline::iter()`), and the debug venue `$state->debug($output, ...)` / `pushDebugMessage()`.

Do NOT add a stage-object reference or a `?XxxStage` field — stages communicate only through data.

**Verify:** `vendor/bin/psalm src/Pipeline/PipelineState.php` clean.

### Step 4 — Add a `ProgressListener` method (only if you need per-unit TUI updates)

Existing hooks in `src/Pipeline/ProgressListener.php`: `onStageStart(Stage)`, `onStageEnd(Stage)` (both fired automatically by `Pipeline::iter()` — skip this step entirely if they cover you), `onFileScanned`, `onFilePreprocessed`, `onPairScored`, `onClusterRefactored`. If none fits, add `public function onXxx(int $done, int $total): void;` to the interface, a no-op to `src/Pipeline/NullProgressListener.php`, and a real state mutation to `src/Tui/PhpdupModel.php` (copy its `onPairScored` implementation shape).

**Verify:** `vendor/bin/phpstan analyse` — it flags every missing implementation across `ProgressListener` implementors.

### Step 5 — Write the stage class

Create `src/Pipeline/Stages/XxxStage.php`. Cooperative scaffold with the `YIELD_EVERY` family shape (copied from the live `ScanningStage`/`RefactorStage` loops):

```php
<?php
declare(strict_types=1);

namespace Phpdup\Pipeline\Stages;

use Phpdup\Pipeline\CooperativeStageInterface;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Symfony\Component\Console\Output\OutputInterface;

final class XxxStage implements CooperativeStageInterface
{
    /** Yield to the runtime after every N units so the TUI can repaint. */
    private const YIELD_EVERY = 32;

    private readonly ProgressListener $listener;

    public function __construct(
        // user-tunable config FIRST (mirroring neighbouring stage ctors) ...
        ?ProgressListener $listener = null,
    ) {
        $this->listener = $listener ?? new NullProgressListener();
    }

    #[\Override]
    public function name(): Stage
    {
        return Stage::Xxx;
    }

    #[\Override]
    public function run(PipelineState $state, OutputInterface $output): void
    {
        foreach ($this->iter($state, $output) as $_) {
            // synchronous drain
        }
    }

    #[\Override]
    public function iter(PipelineState $state, OutputInterface $output): \Generator
    {
        if ($state->blocks === []) {
            return; // early-return on missing prerequisite — see ClusterStage
        }

        $t0 = microtime(true);
        $state->currentTask = 'Indexing blocks';
        $sinceYield = 0;

        foreach ($state->blocks as $i => $block) {
            // ... do work, mutate $state->xxx ...

            if ($state->cancelled) {
                break; // soft-cancel: leave a consistent partial state for ReportStage
            }

            $this->listener->onXxx($i + 1, count($state->blocks));
            if (++$sinceYield >= self::YIELD_EVERY) {
                $sinceYield = 0;
                $state->stageProgress = min(0.999, ($i + 1) / max(1, count($state->blocks)));
                yield Stage::Xxx;
            }
        }

        $state->timings['xxx'] = microtime(true) - $t0;
        $output->writeln(sprintf('<info>phpdup</info> indexed %d block(s)', $i + 1));
    }
}
```

Conventions copied from the live stages:

- Output prefix is exactly `<info>phpdup</info>`.
- Early-return via plain `return;` when the prerequisite product is absent — `ClusterStage::iter()` does `if (!$state->blocks) { return; }`. (Caution: `ReportStage` deliberately does NOT short-circuit on empty blocks any more — only `$state->files === []` — because a files-but-zero-comparable-blocks run must still print the verdict and write `--json`. Do not copy the old blocks-guard reflex into report-adjacent code.)
- `$state->currentTask` is set before each long sub-phase so the TUI label changes at the next pump (every `ClusterStage` phase does this: 'Building block index', 'Generating candidate pairs…', 'Forming clusters from edges').
- If the stage fans out to `WorkerPool`/`runStreaming`, pass the cancel probe (`fn(): bool => $state->cancelled`) the way `PreprocessStage`/`ClusterStage`/`RefactorStage` do (shell-S12) — the pool polls it between tasks.
- If per-unit cost is wildly uneven, replace the `YIELD_EVERY` counter with the `ReportStage` cost pump instead:

```php
private const YIELD_BUDGET_SECONDS = 0.025; // doc it: bounds each pump inside the repaint cadence
// constructor trailing param: ?\Closure $pumpClock = null → $this->pumpClock = $pumpClock ?? static fn(): float => microtime(true);
$pump    = $this->pumpClock;
$pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
// ... per unit:
if ($pump() >= $pumpDue) {
    yield Stage::Xxx;
    $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS; // RE-ANCHOR AFTER the yield: driver repaint time is not the stage's debt
}
```

The injectable clock is what lets pins exercise both postures (frozen clock → zero yields; hot clock → yield per checkpoint) — follow `ReportStage::$pumpClock` if you take this route.

**Verify:** `vendor/bin/phpstan analyse` and `vendor/bin/psalm` both clean for the new file.

### Step 6 — Thread it into `Command::buildPipelineFactory()`

In `src/Cli/Command.php`, find `buildPipelineFactory(array $opts): \Closure` — it returns `static function (?ProgressListener $listener) use ($opts): Pipeline` whose `new Pipeline(...)` call carries `stages: [...]` in canonical order plus `stopAfter: $opts['stopAfter']` and `listener: $listener`. Insert the construction in the correct slot, `$listener` last after the positional config args, mirroring the neighbours (compare how `PreprocessStage` takes `useCache/showStats/listener/maxMemoryMb/pluginExclusionNotes` positionally while `ReportStage` takes its long sink list by named args from `$opts['reportArgs']`):

```php
stages: [
    new ScanningStage($listener),
    new PreprocessStage($opts['useCache'], $opts['showStats'], $listener, $opts['maxMemoryMb'], $opts['pluginExclusionNotes']),
    new XxxStage($someArg, $listener),   // ← new, in canonical slot
    new ClusterStage($opts['exactOnly'], $opts['maxMemoryMb'], $listener),
    new RefactorStage($opts['useCache'], $listener),
    new ReportStage(/* named reportArgs */),
],
```

If the stage needs a CLI flag, add it via the `add-cli-flag` skill in a separate pass (it threads `Command` → `ConfigLoader` → `Config`); non-user-tunable behavior is a constructor literal. Add the `use Phpdup\Pipeline\Stages\XxxStage;` import. Note: the Watch (`src/Watch/`) and Server (`src/Server/`) drivers build their pipelines the same way — grep for `new ClusterStage(` to find every assembly site that needs your stage slotted.

**Verify:** `bin/phpdup analyze tests/Fixtures/sql` runs end-to-end, shows your stage's output line, and `bin/phpdup analyze --stage <your-case-value> tests/Fixtures/sql` halts after it (the `--stage` vocabulary derives from `Stage::tryFrom`, Step 2).

### Step 7 — Add the unit test

Create `tests/Unit/Pipeline/Stages/XxxStageTest.php` mirroring the neighbours (see `ScanningStageTest::testReportsName` / `testPopulatesFilesAndCounters`): `final class ... extends TestCase`, namespace `Phpdup\Tests\Unit\Pipeline\Stages`, `NullOutput`, hand-built `new PipelineState(Config::defaults([fixtureDir]))`, no TUI, no whole-pipeline run.

At minimum:

```php
public function testReportsName(): void
{
    $this->assertSame(Stage::Xxx, (new XxxStage(false))->name());
}

public function testNoOpOnEmptyInput(): void
{
    $state = new PipelineState(Config::defaults([__DIR__ . '/../../../Fixtures/sql']));
    (new XxxStage(false))->run($state, new NullOutput());
    $this->assertSame([], $state->xxx); // post-state untouched by an empty-input run
}

public function testYieldsStageValuesDuringIter(): void
{
    $state = /* populate prerequisite state with real fixture blocks */;
    $yielded = iterator_to_array((new XxxStage(false))->iter($state, new NullOutput()), false);
    $this->assertNotEmpty($yielded);
    $this->assertContainsOnlyInstancesOf(Stage::class, $yielded);
}

public function testRespectsCancelled(): void
{
    $state->cancelled = true; // expect the loop to break out with a partial, consistent state
}
```

Add positive tests that hand-build the prerequisite state and assert the exact post-state; `phpunit.xml` sets `failOnWarning`/`failOnNotice`, so keep output quiet and free of deprecations.

**Verify:** `vendor/bin/phpunit --testsuite Unit --filter XxxStage` passes.

### Step 8 — Full QA gate

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/psalm
```

If the stage changes final report shape (clusters, counts, JSON payload), `tests/Golden/*` will move: audit the diff, then refresh deliberately with `UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --testsuite Golden` — and a cluster-/summary-shape change additionally requires the `JsonSchemaSpec::SCHEMA_VERSION` bump per AGENTS.md. Never mass-refresh snapshots to make a failure disappear.

## Examples

### User says: "Add an indexing stage between preprocess and cluster that builds a BlockIndex up-front"

1. `Stage`: insert `case Indexing = 'indexing';` between `Clustering` neighbours' slots — here index 2, renumbering Clustering→3, Refactoring→4, Reporting→5 in `index()` and `ordered()`; add the `label()` arm. Update the `--stage` help string in `Command::configure()`.
2. `PipelineState`: `$state->index` already exists (`public ?BlockIndex $index = null;`) — reuse it; add `'indexing' => 0.0` to `$timings` if `--stats` should show the phase.
3. `ProgressListener`: no existing hook fits → `onBlockIndexed(int $indexed, int $total): void` + `NullProgressListener` no-op + `PhpdupModel` mutation.
4. Stage class: `YIELD_EVERY = 32` (per-block work mirrors `PreprocessStage`'s bucket), early-return on `!$state->blocks`, soft-cancel check in the loop.
5. `buildPipelineFactory()`: slot `new IndexingStage($listener)` between `PreprocessStage` and `ClusterStage`; check the Watch/Server assembly sites.
6. Test: `testReportsName`, empty-input no-op, yields-`Stage::Indexing`, respects-cancel.

Result: a new live-repaint phase; `bin/phpdup analyze --stage indexing src/` halts after building the index and still writes whatever the stage committed to `$state`.

## Common Issues

- **TUI freezes mid-stage / progress bar doesn't move** → your loop never yields, or yields too coarsely. Confirm (a) `iter()` is `@return \Generator<int, Stage>`, (b) every `yield` emits `Stage::YourCase` — never an int or string, (c) the `YIELD_EVERY` bucket matches the closest neighbour stage. If per-unit cost is uneven, switch to the `ReportStage` `$pumpDue` re-anchor idiom (Step 5).
- **`testIndexMatchesOrderedPosition` fails** → `index()` has a gap/duplicate or `ordered()` disagrees with `index()` after your insertion. Renumber sequentially from 0 and keep both lists in the same pipeline order.
- **`--stage yourcase` is rejected** → the value must equal the enum's string value (`Stage::tryFrom(strtolower(...))`); check the spelling and confirm you updated the `addOption('stage')` help list so the docs match the parser.
- **`PipelineState::$xxx` undefined when the downstream stage runs** → your early-return fired before initializing the field; give every field a safe default in its declaration (`public array $xxx = [];`), the way `ClusterStage`'s `!$state->blocks` guard is safe because `$state->clusters` defaults to `[]`.
- **Run hangs at a `^C`** → your cooperative loop never consults `$state->cancelled` (or you run through `WorkerPool` without the cancel-probe closure). Break out between yields; only `ReportStage` is exempt.
- **Stage runs its work twice in tests** → for cooperative stages `run()` must be ONLY the drain `foreach ($this->iter(...) as $_) {}` — never duplicate the body in both.
- **Golden snapshots diff with no logical reason** → your stage made output order non-deterministic (e.g. forgot `sort($files)` after a walk — see `ScanningStage`'s deliberate sort). Sort before writing to `$state`; do not re-pin goldens over churn.
- **`ArgumentCountError` / named-arg typo on `new Pipeline(...)` in `buildPipelineFactory()`** → the constructor is `(array $stages, ?Stage $stopAfter = null, ?ProgressListener $listener = null)` and the call site uses named args; a wrong name silently degrades to a missing positional.
- **`composer.lock` shows in `git status`** → you changed `composer.json`: run `composer update` and stage the lock — it is tracked (since once-S127).
