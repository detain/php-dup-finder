---
paths:
  - src/Pipeline/**
  - tests/Unit/Pipeline/**
---

# Pipeline stages

- Implement `Phpdup\Pipeline\StageInterface` (just `name(): Stage` + `run(...)`). For live TUI progress also implement `CooperativeStageInterface::iter(): \Generator` and have `run()` simply drain `iter()` (see every stage in `src/Pipeline/Stages/`).
- Cooperative stages must `yield Stage::<Self>` periodically using a `YIELD_EVERY` constant (16-64 typical) so `src/Tui/PhpdupModel.php` can repaint between pumps. Known deviations and why: `ClusterStage::YIELD_EVERY = 256` counts pair-score edges (256-pair task units streamed from the workers), not records; `RefactorStage::YIELD_EVERY = 4` yields every 4 clusters because per-cluster anti-unification is expensive; `ReportStage` has no count constant — it yields on a time budget, `YIELD_BUDGET_SECONDS = 0.025` (25 ms bounding each pump inside the 500 ms acceptance cadence).
- Mutate `Phpdup\Pipeline\PipelineState` directly — `$state->blocks`, `$state->clusters`, `$state->timings[<key>]`, `$state->currentTask`, `$state->stageProgress`. Do not store private state across runs.
- Notify progress via `$this->listener->onXxx(...)` (see `src/Pipeline/ProgressListener.php`); accept `?ProgressListener` in the constructor and fall back to `NullProgressListener` when null.
- Append the stage in `src/Cli/Command.php::execute()`'s `$buildPipeline` closure in canonical order: Scanning → Preprocessing → Clustering → Refactoring → Reporting. Update `Stage` enum if introducing a new phase.
- Track per-stage timing as `$state->timings['<short>'] = microtime(true) - $t0;`. Keys actually written today: `preprocess` (`PreprocessStage`), `cluster` (`ClusterStage` — its cache short-circuit records an honest `0.0`), `refactor` (`RefactorStage`). Scanning and Reporting are the exempt pair: neither writes a timings key, and `PhpdupModel::onStageEnd()` (`src/Tui/PhpdupModel.php:172-176`) deliberately plots no sparkline bar for them instead of the fake 0.0s it once drew (once-S96). Do not "fill in" the exemption — if a new stage is measured, mint its key AND add its `onStageEnd()` match arm so rule and consumer stay in step.
- File accounting must balance: `$state->reusedFiles + $state->processedFiles + $state->skippedFiles + $state->parseErrors` equals the scanned file count — `PreprocessStage` puts every fresh file in exactly one bucket, and `ReportStage` short-circuits only when `$state->files === []`.
