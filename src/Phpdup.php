<?php
declare(strict_types=1);

namespace Phpdup;

use Phpdup\Cli\Config;
use Phpdup\Pipeline\Pipeline;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Reporting\Ranker;
use Phpdup\Reporting\Report;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fluent-builder facade for invoking phpdup from another PHP app.
 *
 * The CLI is a thin wrapper around the same primitives: ScanningStage,
 * PreprocessStage, ClusterStage, RefactorStage, Ranker. This class is
 * the SDK-friendly surface that hides the stage wiring and returns a
 * Report directly.
 *
 * Example:
 *
 *   $report = (new Phpdup())
 *       ->paths(['src/'])
 *       ->minBlockSize(8)
 *       ->similarity(0.85)
 *       ->minImpact(20)
 *       ->run();
 *
 *   foreach ($report->clusters as $cluster) {
 *       echo $cluster->id, ' impact=', $cluster->impact, "\n";
 *   }
 *
 * The fluent setters are immutable copies so you can fork
 * configurations without mutating shared state.
 *
 * Defaults are NOT re-stated here (once-S46, php-dup-finder-once-113):
 * every knob the caller leaves unset resolves at run() time from
 * {@see Config::defaults()}, so the facade can never drift from the
 * CLI's truth. {@see \Phpdup\Tests\Unit\PhpdupFacadeDefaultsBeltTest}
 * pins that contract field-by-field.
 *
 * ONE PIPELINE PER PROCESS (shell-020): the pipeline is single-flight
 * per PHP process — exactly one run() may be in flight at any moment.
 * The stages below keep run-scoped state in process-wide statics that
 * open (reset) a fresh window at each run boundary, so two interleaved
 * runs in one process would let run A read run B's freshly reset
 * windows. Callers who need concurrency fork a child process and keep
 * one pipeline in flight inside it — the serve tier isolates its
 * daemon behind a forked bin/phpdup-worker child (AnalysisWorker) that
 * runs the full analysis pipeline serially, one job at a time in its
 * own process; WorkerPool stage-slice children likewise own their own
 * process-wide windows. The run-scoped static inventory this contract
 * covers:
 *
 *   - RefactorStage::$releasedAsts — the shell-S49 AST-release ledger
 *     window; reset to a fresh list at the top of every refactor
 *     iter(), facade runs included (the facade's list carries
 *     RefactorStage).
 *   - PatternRecognizer::$factsMemo (+ $factsWalkCount) — the
 *     output-S13 run-scoped facts window; a fresh window opens at every
 *     PatternRecognizer construction — once per refactor run in
 *     RefactorStage's serial arm, per batch for the parallel arm
 *     (RefactorWorker — in each forked child, or in the parent when
 *     the pool serializes a small chunk count). Two interleaved
 *     refactor runs in one process: run B's constructor discards run
 *     A's memo — the same freshly-reset-window hazard this paragraph
 *     describes, on the facade's own stage path.
 *   - ClusterScope::$spreadMemo and ClusterScope::$memberWalkCount —
 *     the scope-spread memo; opened by ClusterScope::beginRun() (called
 *     from ReportStage), which chain-resets HoleCoverage::beginRun()'s
 *     coverage memo so both run memos always open together. Window
 *     opens ride ReportStage, and ReportStage is seated only on the
 *     five-stage CLI analyze pipeline: the four-stage facade list and
 *     the serve tier's PipelineFactory::analysisPipeline both lack it,
 *     so on facade and serve processes these windows never open and
 *     reads ride the null-window pure-compute path there.
 *   - PlacementAdvisor::$adoptionRows — the 3.2 adoption ledger;
 *     armed (or disarmed with null) by armAdoptionProbe() on every
 *     pipeline run through ReportStage — likewise CLI-analyze-only,
 *     never armed on a facade or serve process.
 *   - SignalHandler::$applyInterrupted — the once-S67 apply-interrupt
 *     record; cleared when a fresh apply scope opens in install()
 *     (the CLI/watch/TUI scopes — serve is not one of them, its
 *     bin/phpdup-worker child wires raw pcntl_signal to stop(); the
 *     facade never installs one, so on a facade-only process the
 *     record stays unopened).
 *
 * In short: the four-stage facade and serve legs reset exactly two
 * windows per run ($releasedAsts, $factsMemo); the ReportStage-side
 * windows (spread/coverage, adoption) open only on the five-stage CLI
 * analyze pipeline, and the apply-interrupt record only on the
 * CLI/watch/TUI scopes named above.
 *
 * The SerializedClassAllowList memos are NOT part of the window set:
 * they are per-process class-table derivations (immutable value, same
 * answer every run) plus pure-observability seam counters — they never
 * race between runs. Moving the run-scoped statics above onto
 * PipelineState is a separate multi-file refactor (escalated to the
 * program's Deferred list); until then this contract stays document,
 * not enforcement: one Phpdup::run() per process at a time.
 */
final class Phpdup
{
    /** @var list<string> */
    private array $paths = [];
    private ?int $minBlockSize = null;
    private ?int $maxBlockSize = null;
    private ?string $normalizationMode = null;
    private ?float $similarityThreshold = null;
    private ?float $treeThreshold = null;
    private ?int $minClusterImpact = null;
    private ?bool $lazyAst = null;
    private ?int $workers = null;
    // Facade-level STAGE-WIRING flags, not Config knobs: Config carries no
    // counterpart for either (they select stage constructor arguments, see
    // run()). They are deliberately literal — there is nothing to drift from.
    private bool $exactOnly = false;
    private bool $useCache = true;

    /** @param list<string> $paths */
    public function paths(array $paths): self
    {
        $clone = clone $this;
        $clone->paths = array_values($paths);
        return $clone;
    }

    public function minBlockSize(int $n): self
    {
        $clone = clone $this;
        $clone->minBlockSize = $n;
        return $clone;
    }

    public function maxBlockSize(int $n): self
    {
        $clone = clone $this;
        $clone->maxBlockSize = $n;
        return $clone;
    }

    public function normalization(string $mode): self
    {
        $clone = clone $this;
        $clone->normalizationMode = $mode;
        return $clone;
    }

    public function similarity(float $jaccardThreshold): self
    {
        $clone = clone $this;
        $clone->similarityThreshold = $jaccardThreshold;
        return $clone;
    }

    public function treeThreshold(float $tedThreshold): self
    {
        $clone = clone $this;
        $clone->treeThreshold = $tedThreshold;
        return $clone;
    }

    public function minImpact(int $n): self
    {
        $clone = clone $this;
        $clone->minClusterImpact = $n;
        return $clone;
    }

    public function exactOnly(bool $on = true): self
    {
        $clone = clone $this;
        $clone->exactOnly = $on;
        return $clone;
    }

    public function workers(int $n): self
    {
        $clone = clone $this;
        $clone->workers = $n;
        return $clone;
    }

    public function noCache(): self
    {
        $clone = clone $this;
        $clone->useCache = false;
        return $clone;
    }

    public function noLazyAst(): self
    {
        $clone = clone $this;
        $clone->lazyAst = false;
        return $clone;
    }

    /**
     * Run the pipeline and return the final Report. Output goes to a
     * NullOutput by default; pass a custom OutputInterface to surface
     * progress messages.
     *
     * @throws \InvalidArgumentException when no paths were configured —
     *                                  an empty scan is always a caller mistake,
     *                                  never a silent empty report
     */
    public function run(?OutputInterface $output = null): Report
    {
        if ($this->paths === []) {
            throw new \InvalidArgumentException(
                "phpdup: at least one path is required. Configure the facade with "
                . "\$phpdup->paths(['src/']) — one or more files or directories — before calling run()."
            );
        }

        $output ??= new NullOutput();

        // Single source of truth for every default (once-S46): the facade
        // resolves only what the caller explicitly set; everything else is
        // taken from the Config::defaults() instance built for these paths.
        $defaults = Config::defaults($this->paths);
        $config = new Config(
            paths:               $defaults->paths,
            exclude:             $defaults->exclude,
            minBlockSize:        $this->minBlockSize ?? $defaults->minBlockSize,
            maxBlockSize:        $this->maxBlockSize ?? $defaults->maxBlockSize,
            normalizationMode:   $this->normalizationMode ?? $defaults->normalizationMode,
            similarityThreshold: $this->similarityThreshold ?? $defaults->similarityThreshold,
            treeThreshold:       $this->treeThreshold ?? $defaults->treeThreshold,
            minClusterImpact:    $this->minClusterImpact ?? $defaults->minClusterImpact,
            workers:             $this->workers ?? $defaults->workers,
            lazyAst:             $this->lazyAst ?? $defaults->lazyAst,
        );

        $state = new PipelineState($config);
        // Facade-local 4-stage list: this surface returns a Report directly
        // (no ReportStage emit). Same wiring-clone family as the server pair,
        // to be converged under the shared driver of once-S84 (once-191).
        $pipeline = new Pipeline(stages: [
            new ScanningStage(),
            new PreprocessStage(useCache: $this->useCache),
            new ClusterStage(exactOnly: $this->exactOnly),
            new RefactorStage(useCache: $this->useCache),
        ]);
        $pipeline->run($state, $output);

        $clusters = (new Ranker($config->minClusterImpact))->rank($state->clusters);
        return new Report(
            files:       count($state->files),
            blocks:      count($state->blocks),
            parseErrors: $state->parseErrors,
            clusters:    $clusters,
            config:      $config,
        );
    }
}
