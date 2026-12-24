<?php
declare(strict_types=1);

namespace Phpdup\Pipeline\Stages;

use Phpdup\Architecture\Analyzers\AntiPatternAnalyzer;
use Phpdup\Architecture\Analyzers\DesignPatternAnalyzer;
use Phpdup\Architecture\Analyzers\DriftAnalyzer;
use Phpdup\Architecture\Analyzers\SolidAnalyzer;
use Phpdup\Cli\Pager;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockAstLoader;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Pipeline\CooperativeStageInterface;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Refactor\ApplyRefusal;
use Phpdup\Refactor\FunctionNameRegistry;
use Phpdup\Refactor\ReplayedRangesApplyRefusal;
use Phpdup\Reporting\AuditMdReporter;
use Phpdup\Reporting\BaselineFilter;
use Phpdup\Reporting\BaselineStaleDoorException;
use Phpdup\Reporting\BaselineStore;
use Phpdup\Reporting\CheckstyleReporter;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\ClusterScope;
use Phpdup\Reporting\CoherenceAnalyzer;
use Phpdup\Reporting\CsvReporter;
use Phpdup\Reporting\DeclaredTwinAnalyzer;
use Phpdup\Reporting\DiffReporter;
use Phpdup\Reporting\EvidencePackBuilder;
use Phpdup\Reporting\GitLabSastReporter;
use Phpdup\Reporting\GraphvizReporter;
use Phpdup\Reporting\HtmlReporter;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\PlantumlReporter;
use Phpdup\Reporting\PrometheusReporter;
use Phpdup\Reporting\Ranker;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Reporting\RefactorTestReporter;
use Phpdup\Reporting\RollupAnalyzer;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\SarifReporter;
use Phpdup\Reporting\ScanWindow;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Reporting\TimeseriesReporter;
use Phpdup\Reporting\ThemeAnalyzer;
use Phpdup\Reporting\WritesReportFile;
use Phpdup\Util\CountPhrase;
use Phpdup\Util\Markup;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-S72 (php-dup-finder-once-087): the reporting stage is COOPERATIVE.
 *
 * It used to run the whole reporter stack — restamps, ranking, coherence,
 * architecture, twin verification, the CLI body, and every artifact sink —
 * inside ONE pump after the final Cluster/Refactor yield: the TUI's finish
 * freeze, seconds of dead keys and a motionless spinner while the tail
 * rendered. It now implements {@see CooperativeStageInterface}: the same
 * statement sequence, threaded through a generator that pauses at
 * cost-bounded checkpoints so the driver can repaint between units.
 *
 * Yield accounting is on COST, not count (the finding's core ask): each
 * checkpoint compares a monotone clock against a deadline {@see
 * self::YIELD_BUDGET_SECONDS} after the previous yield, so cheap phases
 * never pump and slow phases pump at their own pace. The clock is
 * injectable ({@see self::$pumpClock}) so pins exercise both counterfactual
 * postures deterministically; production reads wall time. External pump
 * time is never charged to the stage: the window is re-anchored AFTER each
 * yield resumes, so a repaint between pumps cannot cascade extra yields.
 * Checkpoints sit BETWEEN units, so a single unit that itself outlasts the
 * budget (one giant cluster through the architecture pass is the known case)
 * can still stretch one pump: unit granularity is the floor this design
 * cannot cross without owning the analyzers' internals.
 *
 * Deliberate deviation from the soft-cancel law: cooperative stages break
 * out cleanly when {@see PipelineState::$cancellation} is set, but ReportStage
 * NEVER aborts — it is precisely the partial report that a cancel is meant
 * to deliver (Pipeline::iter() codifies the same exemption by skipping
 * every OTHER stage once cancelled). The once-S75 SIGINT contract keeps the
 * run interruptible anyway: the second press kills the program between
 * pumps, and every checkpoint here is a pump boundary.
 *
 * Carrier-integrity law (the #1 regression class for this conversion): the
 * once-S37 scan-signal carriers (scanNotes / parseFailures /
 * clustersReplayed) and every payload mutation are built by EXACTLY ONE
 * statement sequence — yields are pause points, never re-orderings. The
 * synchronous entry {@see run()} drains this generator, so the CLI, the
 * library callers and Watch/Server re-entry see byte-identical semantics to
 * the pre-conversion body; the live {@see Pipeline::iter()} driver consumes
 * the yields between repaints. Proven pin-wise in PipelineTest (frozen vs
 * hot pump clock, run-vs-iter sink byte equality) and by the golden fleet
 * byte-freezing the 1.7-era conversion — regenerated once at the sanctioned
 * schema-1.8 emit and byte-frozen ever since.
 */
final class ReportStage implements CooperativeStageInterface
{
    /**
     * once-S37 (php-dup-finder-once-061): the stage's own clusters.list
     * refresh rides the same loud-writing venue as every report sink.
     */
    use WritesReportFile;

    /**
     * Wall-clock window a reporting unit may run before the stage offers a
     * repaint to its driver. 25 ms bounds each pump well inside the 500 ms
     * acceptance cadence while keeping yield (and pipelineFrame bookkeeping)
     * overhead negligible on fast corpora.
     */
    private const YIELD_BUDGET_SECONDS = 0.025;

    /**
     * Monotone clock behind the yield budget. Injectable so pins freeze (no
     * yields, ever) or run hot (a yield at every checkpoint) without
     * sleeping; production defaults to wall time like every other timer on
     * the pipeline.
     *
     * @var \Closure(): float
     */
    private readonly \Closure $pumpClock;

    /**
     * shell-S18 (php-dup-finder-shell-019): the same listener seam every
     * stage accepts per .claude/rules/pipeline-stages.md:12. The reporting
     * phase mints no record ticks of its own — its progress rides the
     * cooperative pumps (once-S72) and its stage boundaries are announced
     * by the Pipeline driver, which fires onStageStart/onStageEnd for this
     * stage like for any other. The seam stands so a future report-phase
     * tick threads through the same venue, and so the stage honours the
     * NullProgressListener posture: it never branches on whether anyone
     * is listening.
     *
     * @phpstan-ignore property.onlyWritten (rule-mandated seam; the reporting phase mints no record ticks of its own — its sole reader today is the five-stage reflection pin in ReportStageTest, the MlClient::parseStatusCode precedent)
     */
    private readonly ProgressListener $listener;

    public function __construct(
        private readonly int $limit,
        private readonly bool $showStats,
        private readonly ?string $sarifFile = null,
        private readonly ?string $gitlabSastFile = null,
        private readonly ?string $diffDir = null,
        private readonly ?string $patchFile = null,
        private readonly ?string $applyDir = null,
        private readonly bool $applyDryRun = true,
        private readonly ?string $checkstyleFile = null,
        private readonly ?string $csvFile = null,
        private readonly ?string $prometheusFile = null,
        private readonly ?string $timeseriesFile = null,
        private readonly string $cliVerbosity = CliReporter::VERBOSITY_FULL,
        private readonly float $minSafety = 0.0,
        private readonly ?string $graphvizFile = null,
        private readonly ?string $plantumlFile = null,
        private readonly string $pagerMode = Pager::MODE_NEVER,
        private readonly ?string $refactorPatchDir = null,
        private readonly ?string $refactorTestsDir = null,
        private readonly ?string $evidencePacksDir = null,
        private readonly ?string $auditMdFile = null,
        ?\Closure $pumpClock = null,
        ?ProgressListener $listener = null,
    ) {
        $this->pumpClock = $pumpClock ?? static fn(): float => microtime(true);
        $this->listener  = $listener ?? new NullProgressListener();
    }

    #[\Override]
    public function name(): Stage
    {
        return Stage::Reporting;
    }

    #[\Override]
    public function run(PipelineState $state, OutputInterface $output): void
    {
        // once-S72: one body. The synchronous entry drains the cooperative
        // generator exactly as Pipeline::run() drains the whole pipeline —
        // the yields are pure pause points no sync caller observes.
        foreach ($this->iter($state, $output) as $_) {
        }
    }

    /**
     * Cooperative drive of the report tail: every unit below is one of the
     * original synchronous run() steps, in the original order, with a
     * cost-bounded yield checkpoint interleaved where real work happens.
     *
     * @return \Generator<int, Stage>
     */
    #[\Override]
    public function iter(PipelineState $state, OutputInterface $output): \Generator
    {
        // 0.6: the old guard was `if (!$state->blocks) return;` which masked
        // the entire skip surface — a corpus whose files all parse into zero
        // comparable blocks (or all error) produced no Report, no CLI
        // verdict, and never wrote --json at all. A run with files but no
        // blocks is exactly the case the new counters exist to report, so
        // only "the scanner found no files" short-circuited.
        //
        // E-12 (php-dup-finder-once-087): even that last short-circuit is
        // gone. Skipping every file (all excluded, an empty directory, an
        // all-unreadable tree) is exactly the surface the scan-note census
        // exists to report, and a demanded sink is a promise: --json/--html
        // used to stay unwritten while the run looked clean, so CI consumed
        // a missing file. A zero-files run now walks the full body with an
        // empty cluster set — the Report carries the honest counters and the
        // scan notes, every demanded sink lands, and the CLI verdict
        // renders. Whether the run may CALL THAT CLEAN is the exit-code
        // decision: once-183's all-skipped refusal lives in Command's
        // post-pipeline door (files==0 with skip notes refuses at exit 2,
        // AFTER the sinks landed — the empty report is the evidence the
        // refusal points at).

        $config = $state->config;

        // once-S72 pump state (locals only — a Watch/Server re-entry builds a
        // fresh generator, never inherits a stale window).
        $pump       = $this->pumpClock;
        $pumpDue    = $pump() + self::YIELD_BUDGET_SECONDS;
        $unitsDone  = 0;
        $unitTotal  = max(1, 6 + 2 * count($state->clusters) + $this->activeSinkCount());

        // output-S42 (php-dup-finder-output-059): open the run-scoped
        // spread memo window before the restamp below mutates any member
        // and before any consumer (Ranker, SafetyScorer via it, the
        // --scope filter, the JSON 'scope') reads. Watch/Server and
        // cluster-cache replay re-enter run() in the same process, so
        // invalidation must sit on THIS side of the walk — the memo then
        // serves every reader of this run from exactly one compute per
        // cluster, and no spread of a previous run's roots can leak.
        // See the ClusterScope determinism law.
        ClusterScope::beginRun();

        // Item 5.1: labels are run context. Blocks reached here via the
        // normal path were stamped by PreprocessStage from this run's
        // roots; cluster-cache replay, however, deserializes whole
        // Cluster objects whose members carry the ROOTS OF THE SAVING
        // RUN. Restamp every cluster member so repo/scope as reported
        // (and as scored per-repo/typed) always speaks for this run.
        //
        // Item 5.2 (W2b): the vendored mark rides the identical law —
        // a cached blob may restore a stale $vendored (whole-object
        // serialization, the P1 Hole safe-direction precedent), and the
        // restamp here overwrites it from THIS run's roots before the
        // scope demotion below reads one. That is why no PARSER_VERSION
        // or cluster-cache key binds the marker.
        // Item 5.1 (package leg): Block::$package rides the identical law —
        // the repo-labels resolver stamps repo + package together on every
        // member, so a replayed blob's stale (or ''-defaulted) package
        // label never reaches the armed payload or the ladder filter.
        $vendorMarker = \Phpdup\Scanning\VendorMarker::forRoots($config->paths);
        $repoLabels   = \Phpdup\Scanning\RepoLabels::forRoots($config->paths);
        $state->currentTask = 'restamping cluster labels';
        foreach ($state->clusters as $cluster) {
            $repoLabels->stampAllBlocks($cluster->members);
            $vendorMarker->stampAll($cluster->members);
            if ($pump() >= $pumpDue) {
                $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
                yield Stage::Reporting;
                $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
            }
        }

        // Item 5.2 (W2b): lock fail-open notes ride the same skip-with-
        // note channel; the run usually saw them already at the
        // PreprocessStage stamp (same roots, same wording), so this
        // merge only adds what is genuinely new — a library-driven
        // ReportStage over hand-built state is the case that still
        // surfaces its corrupt lock instead of swallowing it.
        foreach ($vendorMarker->notes() as $note) {
            if (!in_array($note, $state->scanNotes, true)) {
                $state->scanNotes[] = $note;
            }
        }
        // Item 5.1: composer-manifest fail-open notes ride the same
        // skip-with-note channel (same dedup law; the run usually saw them
        // already at the PreprocessStage stamp, so this merge only adds what
        // is genuinely new — a library-driven ReportStage over hand-built
        // state is the case that still surfaces its corrupt manifest).
        foreach ($repoLabels->notes() as $note) {
            if (!in_array($note, $state->scanNotes, true)) {
                $state->scanNotes[] = $note;
            }
        }
        // E-03 (once-012): the counted cache-write failures (once-S52/S89)
        // reach the channel here — see the drain block at the report-tail
        // join, immediately above the Report construction, for WHY the
        // position is late (the --history arm below counts into the SAME
        // tally and must speak in the SAME cycle).

        if ($this->showStats) {
            $output->writeln('  timings (s):');
            foreach ($state->timings as $k => $v) {
                $output->writeln(sprintf('    %-12s %6.2f', $k, $v));
            }
            $output->writeln(sprintf(
                '  workers: %d (pcntl %s)',
                $config->workers > 0 ? $config->workers : WorkerPool::detectCpuCount(),
                WorkerPool::isAvailable() ? 'available' : 'unavailable',
            ));
        }

        $state->currentTask = 'ranking clusters';
        if ($pump() >= $pumpDue) {
            $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
            yield Stage::Reporting;
            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
        }

        // Item 6.3 (demand-armed): fold subsumed clone families under
        // their maximal ancestors BEFORE ranking, per the corrected
        // placement (improve_logic_info.md §6.3 — ReportStage pre-
        // Ranker, after the 1.4 medoid-ball split which ClusterStage
        // already ran). Subsumed families leave the ranked/payload set
        // entirely — inner clones annotate the outer family (its own
        // lines already cover theirs) instead of multiplying cluster
        // counts, total_impact and rank slots. Armed ONLY on the
        // idiom_mining demand knob (the census-class posture the
        // statement-fragment nesting rides; no new key): default runs —
        // every golden, CI smoke and library route — skip this block
        // byte-identically. The fold shares ONE suppression rule with
        // 2.1/3.1/7.2c (NestedFamilySuppression::keepMaximal), never a
        // second copy.
        $rankInput = $state->clusters;
        if ($config->idiomMining) {
            $rankInput = (new \Phpdup\Reporting\SubsumptionFolder())->fold($state->clusters)['maximal'];
        }

        $clusters = (new Ranker(
            minImpact:  $config->minClusterImpact,
            sort:       \Phpdup\Reporting\ClusterSort::parse($config->sort),
            minSafety:  $this->minSafety,
            scoreMode:  $config->scoreMode,
        ))->rank($rankInput);

        // Item 5.1: --scope filters between rank and report (order
        // pinned): gates and reporters both see the filtered set, so a
        // CI --fail-on-impact/--max-clusters run with --scope measures
        // exactly the slice it reports. 'all' (default) is a no-op.
        $preFilter = $clusters;
        $clusters = ClusterScope::filter($clusters, $config->scope);

        if ($clusters === [] && $preFilter !== []
            && !in_array($config->scope, [
                ClusterScope::FILTER_ALL,
                ClusterScope::FILTER_SINGLE,
                ClusterScope::FILTER_MULTI,
                // Item 5.1: the ladder words are closed-set values too —
                // each can legitimately match zero clusters, so none earns
                // a hint (same law as single/multi above).
                ClusterScope::LADDER_INTRA_FILE,
                ClusterScope::LADDER_INTRA_PACKAGE,
                ClusterScope::LADDER_CROSS_PACKAGE,
                ClusterScope::LADDER_CROSS_REPO,
            ], true)) {
            // Review m-2: an open-set scope is a free-form repo label, so a
            // typo empties the report silently (exit 0, zero clusters). One
            // hint line on stderr names the labels this run actually
            // produced — friendly, no usage dump. The closed-set words
            // single/multi can legitimately match zero clusters in a
            // one-cohort run, so they never earn a hint.
            $labels = [];
            foreach ($preFilter as $c) {
                foreach ($c->members as $m) {
                    if ($m->repo !== '') {
                        $labels[$m->repo] = true;
                    }
                }
            }
            ksort($labels);
            if ($labels !== []) {
                $hint = sprintf(
                    'phpdup: --scope=%s matched no clusters; repo labels present in this run: %s',
                    // shell-S08 (php-dup-finder-shell-009): both tokens are
                    // free-form bytes — --scope is user input, repo labels
                    // are filesystem-derived — so both are markup material
                    // at this writeln sink. shell-S34 escape law, routed
                    // through the once-S62 choke Markup::escape.
                    Markup::escape($config->scope),
                    Markup::escape(implode(', ', array_keys($labels))),
                );
                // True stderr on the CLI (ConsoleOutput); every other host
                // (TUI, NullOutput tests) keeps the passed stream unchanged.
                $target = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
                $target->writeln($hint);
            }
        }

        // Item 5.2 (W2b): auto-demote vendored↔vendored under --scope
        // (info-doc §5.2 ruling). Runs AFTER the label-miss hint above
        // (a demotion-emptied slice is not a typo'd label — the hint
        // already spoke for the set that matched), and BEFORE everything
        // downstream, so coherence/architecture/history/name-registry/
        // gates all measure the first-party slice the report then shows
        // — the doc's exact complaint is vendor-polluted scope
        // denominators. Fully-vendored clusters move to the conditional
        // `summary.vendored_duplicates` section; mixed clusters are not
        // vendored↔vendored and stay in the main report. An armed scope
        // run over a vendored-free corpus is an identity partition
        // (zero-shaped section); the unarmed path never builds the split
        // at all — $vendoredDuplicates stays null, the key never opens,
        // goldens byte-hold.
        $vendoredDuplicates = null;
        if ($config->scope !== ClusterScope::FILTER_ALL) {
            $vendoredSplit      = \Phpdup\Reporting\VendoredSection::split($clusters, $vendorMarker);
            $clusters           = $vendoredSplit['main'];
            $vendoredDuplicates = $vendoredSplit['section'];
            if ($vendoredDuplicates['clusters'] > 0) {
                // One honest visibility line (scope-hint lineage): the
                // slice shrank and the reader is told where the rows
                // went. Same error-output routing as the label hint.
                $demoteLine = sprintf(
                    // once-S21b: both counts ride the CountPhrase seam
                    // (compound phrase idiom per the seam docblock — the
                    // head noun inflects).
                    'phpdup: --scope=%s demoted %s, %s, to the report\'s vendored_duplicates section',
                    // once-S62: --scope is user bytes; same markup material
                    // as the label-hint sink above (shell-S08/S34 law).
                    Markup::escape($config->scope),
                    CountPhrase::phrase($vendoredDuplicates['clusters'], 'vendored-duplicate cluster'),
                    CountPhrase::phrase($vendoredDuplicates['lines'], 'line'),
                );
                $demoteTarget = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
                $demoteTarget->writeln($demoteLine);
            }
        }

        // Coherence analysis: flag outlier members (low mean pairwise
        // similarity to the rest of their cluster). Reporters surface
        // these via Cluster::$outlierMemberIds.
        $state->currentTask = 'analyzing cluster coherence';
        if ($pump() >= $pumpDue) {
            $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
            yield Stage::Reporting;
            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
        }
        $clusters = (new CoherenceAnalyzer())->analyze($clusters);

        // Architectural analysis: emit Finding[] per cluster covering
        // SOLID violations, design-pattern matches, and anti-patterns.
        $state->currentTask = 'analyzing architecture';
        // item 4.1 (r1 M-1): the drift analyzer consumes the config-carried
        // drift_flags vocabulary (root phpdup.json key or the --profile
        // tier). Empty vocab — every run without either, incl. Golden and
        // the CI/smoke legs — keeps it inert and reports byte-identical;
        // --profile generic (or auto, which falls back to generic) arms
        // the four shipped predicates.
        $analyzers = [new SolidAnalyzer(), new DesignPatternAnalyzer(), new AntiPatternAnalyzer(), new DriftAnalyzer($config->driftVocabulary)];
        // Item 3.4 (S4): the duplicate-symbol evidence analyzer is mounted
        // ONLY when --symbols arms the run — same inert-mount posture as
        // DriftAnalyzer, and the same reason: a non-armed run (every frozen
        // Golden, every default corpus) must not construct it at all, so
        // the payload is byte-identical. It re-builds the SymbolIndex over
        // the run's final BlockIndex — same inputs, same deterministic pair
        // list the ClusterStage injection consumed (law pinned in
        // SymbolIndexTest) — and files one finding per forced pair involving
        // a cluster member, with the measured similarities.
        if ($config->symbolsForced && $state->index !== null) {
            $symbolIndex = new \Phpdup\Index\SymbolIndex();
            $symbolIndex->build($state->index);
            $analyzers[] = new \Phpdup\Architecture\Analyzers\SymbolDuplicationAnalyzer(
                symbols: $symbolIndex,
                similarityThreshold: $config->similarityThreshold,
            );
        }
        // shell-S49 controlled re-load (law home: RefactorStage::
        // releaseMemberAsts — referenced, never copy-pasted, per one-061).
        // The refactor seam detached non-final members' ASTs; the walk
        // below consumes them (SolidAnalyzer reads $m->ast), so re-serve
        // exactly the ledger blocks that are members of THIS report's
        // clusters through BlockAstLoader before it, and hand the release
        // back after it. Intersecting against the run's own members is the
        // cross-run wall: the ledger is a run-scoped static and a previous
        // abandoned run's entries can never point at files this state does
        // not own. Already-attached members are skipped — the attached set
        // the analyzers see is therefore exactly what it was before this
        // step existed, on every lane (eager serial/fork, lazy serial,
        // fork-lazy parent, warm replay), which is the behaviour-identity
        // contract of acceptance-1.
        //
        // The loader carries no disk cache (AstCache(''): ReportStage has
        // no useCache seam to honour and the release must not invent a
        // config surface) and mirrors the [m-2] provenance law of
        // RefactorStage::iter — trustFreshScan() on a run that did not
        // replay the cluster cache, so a fresh-run re-load is a strict
        // identity hit on current bytes, never a candidate re-proof.
        // Notes minted by these legs (once-S69 plugin containment, once-
        // S07 relocation degrade) drain onto the once-S37 carrier with the
        // same in-array dedup iter() applies: on stable bytes the notes
        // are identical strings to ones already drained during refactor,
        // so the payload never sees a duplicate — only a genuine mid-run
        // source mutation adds one, and it arrives loud.
        $released    = RefactorStage::releaseLedger();
        $rehydrated  = [];
        // O-12 (b): one report-tier AstParser for the whole stage, minted
        // by the first leg that needs it — the release-ledger reload
        // loader assigns it and the rollup sweep adopts whatever it finds
        // through ??=, so both legs ride the same instance. AstParser
        // keeps no per-file state beyond $lastError (every parse resets
        // it), and the two legs run sequentially in this generator, so
        // sharing is behavior-identical.
        $reportParser = null;
        if ($released !== []) {
            /** @var array<int, Block> $pending */
            $pending = [];
            foreach ($released as $block) {
                $pending[spl_object_id($block)] = $block;
            }
            /** @var array<int, Block> $rehydrate */
            $rehydrate = [];
            foreach ($clusters as $c) {
                foreach ($c->members as $m) {
                    if ($m->ast === null && isset($pending[spl_object_id($m)])) {
                        $rehydrate[spl_object_id($m)] = $m;
                    }
                }
            }
            if ($rehydrate !== []) {
                // O-12 (b): first minter of the stage parser — the rollup leg adopts it.
                $reportParser = new AstParser();
                $reloadLoader = new BlockAstLoader(new AstCache(''), $reportParser, $config);
                if (!$state->clustersReplayed) {
                    $reloadLoader->trustFreshScan();
                }
                $sinceReload = 0;
                foreach ($rehydrate as $m) {
                    try {
                        $reloadLoader->resolve($m);
                        $rehydrated[] = $m;
                    } catch (ApplyRefusal $e) {
                        // The typed refusals (script/window/fragment/text/
                        // html legs of resolve()) are deliberate loud gates
                        // — they keep propagating, never laundered here.
                        throw $e;
                    } catch (\RuntimeException $e) {
                        // guard-drift (2026-12-14, CI repair): engine-040
                        // half A's law — a relocation miss skips with a
                        // named degrade note, never kills the run — was
                        // enforced in the refactor-side escalation sweep
                        // (rebaseClusters) but the shell-S49 re-serve leg
                        // (2e212b8) called resolve() bare, so a served-
                        // from-cache tree that the file's current bytes no
                        // longer carry (a --trust-in-root-cache poisoned
                        // blob; same class as any mid-run byte loss) died
                        // with the loud RuntimeException the sweep had
                        // closed — ConfigLoaderTest's planted-cache trust
                        // leg reproduced it. The member stays unloaded:
                        // every downstream analyzer/sink rides its
                        // pre-existing unloaded-member lane (SolidAnalyzer
                        // :83 reads $m->ast === null as a skip), and the
                        // note joins the once-S37 carrier through the same
                        // in-array dedup as the two drains below. The
                        // loader's per-block throw (BlockAstLoader.php:456)
                        // stays the strict-path backstop for every direct
                        // caller — containment lives at this consumer.
                        $note = 'BlockAstLoader: relocated-degrade: skipped re-serve of '
                            . $e->getMessage();
                        if (!in_array($note, $state->scanNotes, true)) {
                            $state->scanNotes[] = $note;
                        }
                    }
                    if (++$sinceReload >= 8) {
                        $sinceReload = 0;
                        if ($pump() >= $pumpDue) {
                            yield Stage::Reporting;
                            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
                        }
                    }
                }
                foreach ($reloadLoader->pluginSkipNotes() as $note) {
                    if (!in_array($note, $state->scanNotes, true)) {
                        $state->scanNotes[] = $note;
                    }
                }
                foreach ($reloadLoader->relocationDegrades() as $note) {
                    if (!in_array($note, $state->scanNotes, true)) {
                        $state->scanNotes[] = $note;
                    }
                }
            }
        }
        foreach ($clusters as $c) {
            $findings = [];
            foreach ($analyzers as $a) {
                foreach ($a->analyze($c) as $f) {
                    $findings[] = $f;
                }
            }
            $c->architecturalFindings = $findings;
            if ($pump() >= $pumpDue) {
                $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
                yield Stage::Reporting;
                $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
            }
        }
        // shell-S49: the analyzers have consumed the re-served trees — hand
        // the release back to the rest of the run. Every downstream member-
        // AST touch is a re-parse/self-hydration lane already first-class
        // today for the fork-lazy parent (RefactorPatchReporter's located-
        // node verdict fallback, ApplyExtractor's hydration), and those
        // lanes answer from the same current bytes the attachment was
        // parsed from, so the report payload is unaffected by the detach.
        foreach ($rehydrated as $m) {
            if ($m->ast !== null) {
                $m->unloadAst();
            }
        }

        // Item 4.3: declared-twin verification — measure every doc-comment
        // twin claim in the corpus against the retained content. Drifted
        // claimant clusters gain a warning Finding here (rendered through
        // the existing architectural-findings surface); the full table
        // rides the Report as `declared_twins`. Needs the block index;
        // without one (library-invoked ReportStage on hand-built state)
        // the pass is honestly empty, never faked.
        //
        // output-S34 (php-dup-finder-output-017): the pass is comment-
        // token level — it loads no parsed trees and needs no disk cache,
        // so no cacheDir seam is wired and a --no-cache run pays the same
        // one lex pass per corpus file as a warm one.
        //
        // output-038 + output-S11: one SourceTextStore per report run,
        // constructed here — before the twin pass, which rides it for its
        // vocabulary-gate reads (single-read law) — and before every
        // artifact sink below, which shares the same instance: each
        // scanned file is read at most once per run, reads are
        // mtime/size-revalidated, and a symlink planted toward an
        // out-of-root target is refused AT THE READ with a FileScanner-
        // style skip note instead of having its content embedded in a
        // shareable artifact (SEC-06 read-side half). Never reused across
        // runs (Watch/Server re-enter run()).
        $sourceText = new \Phpdup\Reporting\SourceTextStore($config->paths);

        $state->currentTask = 'verifying declared twins';
        if ($pump() >= $pumpDue) {
            $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
            yield Stage::Reporting;
            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
        }
        $declaredTwins = [];
        if ($state->index !== null) {
            $twinAnalyzer = new DeclaredTwinAnalyzer(
                index: $state->index,
                similarityThreshold: $config->similarityThreshold,
                store: $sourceText,
            );
            $declaredTwins = $twinAnalyzer->analyze($clusters);
            $twinAnalyzer->annotateClusters($clusters, $declaredTwins);
        }

        // W4-B fix (M3): cross-cluster name uniqueness. Runs here — the
        // merge point after ranking and the single post-worker name-decision
        // point — because SignatureBuilder produces names inside forked
        // workers with no shared state. The fresh per-run() instance keeps
        // claims within this report payload only; NEVER make it static
        // (Watch/Server re-run the pipeline in-process; see the P4
        // PipelineState lifecycle law and the class docblock).
        $state->currentTask = 'resolving function names';
        if ($pump() >= $pumpDue) {
            $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
            yield Stage::Reporting;
            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
        }
        (new FunctionNameRegistry())->resolve($clusters);

        // Item 4.4 APPLY half: accepted-finding disposition. The ranked
        // full set stays on $state->clusters (gates, max-clusters, the
        // cluster-id cache and the baseline hash comparison all keep
        // their view); only the REPORT payload splits into main findings
        // plus the appendix of suppressions. With no decisions in play
        // (no registry dispositions, no accepted list, no directives)
        // this is a passthrough and the report is byte-unchanged.
        $mainClusters = $clusters;
        $baselineAppendix = [];
        $directiveRows = array_values(array_filter(
            $declaredTwins,
            static fn(array $row): bool => ($row['kind'] ?? null) === 'directive',
        ));
        if ($config->accepted !== [] || $directiveRows !== [] || $config->baselineFile !== null) {
            $registryDispositions = [];
            if ($config->baselineFile !== null) {
                try {
                    $registryDispositions = (new BaselineStore(scanRoots: $config->paths))
                        ->readDispositions($config->baselineFile);
                } catch (BaselineStaleDoorException $e) {
                    // M-1 (E4 r1): a door-level corrupt baseline must not
                    // pre-empt the curated gate door below, which names the
                    // same repair at exit 2 AFTER the report renders (the
                    // base 940efc8 shape), and must not kill a --baseline-out
                    // refresh that exists precisely to heal the file. Only
                    // the door arms are deferred; record-level garbage still
                    // dies loudly right here. The deferral is never silent:
                    // registry suppressions genuinely do not apply without
                    // the file, and the class law says an un-applied decision
                    // must never pass unnoticed. sh-19 (php-dup-finder-shell-
                    // 019): deferred by TYPE now — an unrelated code-2
                    // RuntimeException is no longer mistaken for the door by
                    // getCode() === 2; it propagates untouched.
                    $output->writeln('<comment>phpdup: warning: ' . Markup::escape($e->getMessage())
                        . ' — registry dispositions not applied this run</comment>');
                }
            }
            if ($registryDispositions !== [] || $config->accepted !== [] || $directiveRows !== []) {
                $baselineFilter = new BaselineFilter(scanRoots: $config->paths);
                $split = $baselineFilter->split($clusters, $registryDispositions, $config->accepted, $directiveRows);
                $mainClusters = $split['main'];
                $baselineAppendix = $split['appendix'];
            }
        }

        // Item 4.2 (git-history correlation): opt-in blame/log sidecar.
        // Runs on the SAME cluster set the report carries (post-baseline-
        // split $mainClusters — suppressed appendix rows are not report
        // claims and get no history) and AFTER the architecture pass, so
        // a 4.1 DriftAnalyzer finding on the cluster is visible to the
        // corroboration leg of the lone-fix message. Armed-only: the
        // default path takes zero new yields, git never runs, and the
        // report byte-shape is untouched (§8.4 opt-in zero churn). Every
        // git failure mode fails open to unmeasurable rows + scan notes
        // (skip-with-note law; exit code never moves, BaselineStore's
        // code-2 door below is untouched by this block).
        $clusterHistory = null;
        if ($config->history) {
            $state->currentTask = 'correlating git history';
            if ($pump() >= $pumpDue) {
                $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
                yield Stage::Reporting;
                $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
            }
            $historyAnalyzer = new \Phpdup\Git\ClusterHistoryAnalyzer($config);
            $clusterHistory  = $historyAnalyzer->correlate($mainClusters);
            $historyAnalyzer->annotateClusters($mainClusters);
            foreach ($clusterHistory->notes as $note) {
                $state->scanNotes[] = $note;
            }
        }
        // Item 2.2 (ROLLUP): corpus-awareness rollups — per-file token
        // facts, both-direction twin file pairs and mirrored directory
        // pairs — ARMED ONLY (config->corpus_rollups, the idiom_census
        // conditional-key family): an unarmed run never runs the analyzer
        // and the summary key is absent, so every default payload stays
        // byte-identical and the goldens stay frozen (no version event).
        // Report-stage recompute (f08 §2): nothing persists, so no cache
        // key binds the knob and no Block field is added; the pass is
        // read-only over clusters (the §5f payload-rides-trailing-param
        // seam below carries it). Synchronous like the twin analyzer
        // mounted above — the whole-corpus AST sweep is the armed run's
        // disclosed price (cooperative chunk-yield is a named follow-up).
        // The FULL ranked set feeds the analyzer (4.4's split suppresses
        // REPORTED findings; suppressed duplication still measures corpus
        // density, and $state->clusters keeps its full view likewise).
        $rollups = null;
        if ($config->corpusRollups) {
            $state->currentTask = 'rolling up corpus awareness';
            $rollups = (new RollupAnalyzer(relRoots: $config->paths, parser: $reportParser ??= new AstParser()))->analyze(
                $clusters,
                $state->blocks,
                $state->files,
            );
            if ($pump() >= $pumpDue) {
                $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
                yield Stage::Reporting;
                $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
            }
        }

        // Item 6.4 (THEME): finding themes — shared callee vocabulary
        // and directory groups over the REPORTED findings — ARMED ONLY
        // (config->themes, the rollups conditional-key family): an
        // unarmed run never runs the analyzer and the summary key is
        // absent, so every default payload stays byte-identical and the
        // goldens stay frozen (no version event). Report-stage recompute
        // (§5f trailing-param seam): nothing persists, no cache key
        // binds the knob, no Block field is added. Unlike the rollup —
        // which measures corpus DENSITY over the FULL ranked set —
        // themes group the findings a summary reader actually sees, so
        // $mainClusters feeds them (4.4-suppressed rows live in the
        // appendix, not the summary). The vocabulary reads the EXISTING
        // call-sequence census when call_sequence is armed and degrades
        // to pattern tags alone otherwise (basis.call_census) — no new
        // mining pass, the §5c one-walker law holds.
        $themes = null;
        if ($config->themes) {
            $state->currentTask = 'theming findings';
            $themes = (new ThemeAnalyzer(relRoots: $config->paths))->analyze(
                $mainClusters,
                $state->sequenceIndex?->callCensus(),
            );
            if ($pump() >= $pumpDue) {
                $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
                yield Stage::Reporting;
                $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
            }
        }

        // Item 5.1 (scope-counts leg): the ladder census over the REPORTED
        // set — ARMED ONLY (config->scope_labels, the idiom_census/
        // vendored_duplicates/rollups conditional-key family): an unarmed
        // run computes nothing and the key is absent, so every default
        // payload stays byte-identical and the goldens stay frozen (no
        // version event, MINE-D §4). Pure report-stage read over the member
        // facts restamped above — the run-window memo makes it one walk per
        // cluster; nothing persists, no cache key binds it.
        $scopeCounts = null;
        if ($config->scopeLabels) {
            $scopeCounts = ClusterScope::counts($mainClusters);
        }

        // once-S59: carry the run's real wall-clock window on the Report.
        // A state driven by Pipeline::iter() knows when the scan began; a
        // hand-driven stage run (library-style callers) does not, and then
        // the Report honestly carries no window instead of a fabricated one.
        $scanWindow = $state->runStartedAt !== null
            ? new ScanWindow(
                startedAt: $state->runStartedAt,
                endedAt:   microtime(true),
            )
            : null;

        // E-03 (once-012): the counted cache-write failures drain onto the
        // run's scan-note channel HERE — ONE aggregate row per cycle — at
        // the report-tail join, immediately before the Report carrier is
        // built. The position is load-bearing (E-03 fix round 1): the
        // --history sidecar arm above publishes through HistoryCache,
        // whose refused-0600 chmods count into this very tally, so an
        // earlier drain would silently drop the cycle's history-leg
        // failures (the once-012 crime on a new leg). Every counted
        // writer INSIDE this stage's body — index/cluster stores upstream,
        // the history sidecar here — has now run; the report sinks below
        // ride the loud WritesReportFile venue (they throw, they are not
        // counted). The verb is DRAIN, not read: after the note lands the
        // process tally is reset, so a Watch/Server re-entry that re-runs
        // this stage over a shared process counts only the failures its
        // own cycle minted — never a stale aggregate repeated with a
        // grown number. The in_array guard keeps idempotence for a
        // library caller that runs this stage twice over one state while
        // the counter was reset in between (the note is already on the
        // channel; it must not double).
        //
        // TWO NAMED OUT-OF-DRAIN LANES, stated honestly:
        //  - SERVE: the lane runs the FOUR-stage PipelineFactory::
        //    analysisPipeline — no ReportStage — so a serve worker's
        //    tally is never drained or reset and its payload (built
        //    straight from $state->scanNotes) carries no cache-failure
        //    note. Wiring that lane is a named rider.
        //  - AUDIT: `phpdup audit` mints counted failures through
        //    LlmPackCache::put()'s lockMode leg AFTER the pipeline (and
        //    this drain) has returned; AuditCommand owns a separate
        //    output contract (--audit=FILE) and is outside this step's
        //    scope, so the audit lane is a second named rider — proposed
        //    future step: drain-or-appendix at the AuditCommand tail.
        // This step claims only the five-stage report surface; nothing
        // on either rider lane silently speaks a drain it never runs.
        $cacheFailure = CacheBlob::failureNote();
        if ($cacheFailure !== null) {
            if (!in_array($cacheFailure, $state->scanNotes, true)) {
                $state->scanNotes[] = $cacheFailure;
            }
            CacheBlob::resetWriteFailures();
        }

        $report = new Report(
            files: count($state->files),
            blocks: count($state->blocks),
            parseErrors: $state->parseErrors,
            clusters: $mainClusters,
            config: $config,
            reusedFiles: $state->reusedFiles,
            processedFiles: $state->processedFiles,
            skippedFiles: $state->skippedFiles,
            declaredTwins: $declaredTwins,
            scanWindow: $scanWindow,
            // once-S37 fix-1 (r1-granted carrier threading, plan §37):
            // the run's real scan-signal channels cross the state→Report
            // seam here so the schema-1.8 emit commit has data to report
            // and nothing to invent. The CLI has already surfaced all
            // three honestly (r0 rounds); E2's schema-1.8 commit opened
            // the JSON emit (summary.scan_notes / parse_failures /
            // clusters_replayed / blocks_oversized / ml_status) exactly
            // as this seam was staged for. once-S72: this single
            // construction site is the whole carrier path — yields
            // interleave the phases, they never re-build or re-order it.
            scanNotes: $state->scanNotes,
            parseFailures: $state->parseFailures,
            clustersReplayed: $state->clustersReplayed,
            // E2 schema-1.8: the oversized counter and the ML status join
            // the same state→Report seam; JsonReporter now READS all five
            // carriers (the old 1.7 freeze prose is history).
            oversizedBlocks: $state->oversizedBlocks,
            mlStatus: $state->mlConnectionStatus,
            // Item 4.4 APPLY half: accepted findings suppressed from the
            // main payload, enumerated here (renderers draw the appendix
            // only when rows exist; JsonReporter's top-level 'baseline'
            // section is this carrier's schema-1.8 consumer leg).
            baselineAppendix: $baselineAppendix,
            // Item 3.1 ingestion (MINE-D): the idiom census crosses the
            // same state→Report seam as the carriers above, straight from
            // the SequenceIndex attach point. null whenever no census was
            // armed (idiomCensus() is null on an unarmed index, and the
            // index itself is null when neither demand ever fired) — the
            // reporter's conditional key is what keeps default payloads
            // byte-identical.
            idiomCensus: $state->sequenceIndex?->idiomCensus(),
            // Item 4.2: the git sidecar crossed the same seam — null on
            // the unarmed path, so every default payload stays byte-
            // identical and the conditional key never opens unasked.
            clusterHistory: $clusterHistory,
            // Item 5.2 (W2b): the demoted vendored rows cross the same
            // seam — null whenever scope was not armed (the section was
            // never asked for), a zero-shaped array when it was armed
            // over a vendored-free corpus (measured, not fabricated).
            vendoredDuplicates: $vendoredDuplicates,
            // Items 3.5/3.3 (MINE-E): same state→Report seam, same
            // null-means-unarmed posture — the two new conditional
            // summary keys ride this carrier pair.
            callSequences: $state->sequenceIndex?->callCensus(),
            literalCensus: $state->sequenceIndex?->literalCensus(),
            // E-ROLLUP (item 2.2): the corpus-awareness payload rides the
            // same state→Report seam (RollupAnalyzer's own read of
            // clusters/blocks/files — the stage holds no rollup state).
            // null on every unarmed run — the reporter's conditional key
            // is what keeps default payloads byte-identical.
            rollups: $rollups,
            // E-THEME (item 6.4): the theming payload rides the same
            // state→Report seam (ThemeAnalyzer's own read of the
            // reported clusters plus the census snapshot — the stage
            // holds no theme state). null on every unarmed run — the
            // reporter's conditional key keeps default payloads
            // byte-identical.
            themes: $themes,
            // Item 5.1 (scope-counts leg): the ladder census rides the same
            // state→Report seam — null on every unarmed run; the sum
            // identity with count($mainClusters) is structural (ClusterScope
            // ::counts buckets every cluster into exactly one rung).
            scopeCounts: $scopeCounts,
            // E-25 (once-058): the scanned-lines denominator crosses the
            // same state→Report seam as every carrier above — a committed
            // int when ScanningStage finished, null on a cancelled run
            // (the E-07 tails never assign it), never invented here.
            scannedLines: $state->scannedLines,
        );
        $state->report   = $report;
        $state->clusters = $clusters;

        // Item 5.3 (W3): arm the placement advisor's 3.2 adoption probe
        // for THIS run. The reporters construct PlacementAdvisor inside
        // their build paths, so the ledger rows cross as a documented
        // per-run arm — ReportStage is the only writer and re-arms on
        // every run (helper_adoption unarmed ⇒ null ⇒ byte-identical
        // conservative payloads), so a stale arm cannot leak across
        // runs even in the long-lived `serve` workers.
        \Phpdup\Refactor\PlacementAdvisor::armAdoptionProbe($state->sequenceIndex?->helperAdoption()?->rows());

        // Cache cluster ids so the `phpdup completion` drill-down can
        // suggest them. One id per line; refreshed when the id list
        // changes, so stale ids age out automatically without a
        // per-run rewrite (shell-S40).
        $state->currentTask = 'writing cluster-id cache';
        if ($pump() >= $pumpDue) {
            $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
            yield Stage::Reporting;
            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
        }
        $this->writeClusterIdCache($config->cacheDir, $clusters);

        // output-038: the run's SourceTextStore was constructed above,
        // before the declared-twin pass (output-S11 moved it there so the
        // analyzer rides the same single-read instance); every sink below
        // shares that one instance.

        // once-S06 (php-dup-finder-once-006): the pager is a CONSOLE-only
        // affordance. Pager::send proc_opens $PAGER with its stdout on the
        // process's own STDOUT (fd 1) — the payload bypasses whatever
        // OutputInterface was handed to this stage. Any non-console sink
        // (the TUI's discard sink from Command::dispatch, a buffer in a
        // library caller) that still spawned a pager would have the report
        // body written AROUND the abstraction — inside sugar-core's alt
        // screen that is precisely the terminal-corruption class this step
        // closes. Gate the branch on the sink that actually shares the
        // console stream; every other sink renders inline below, and the
        // file reporters still write their artifacts either way. The TUI
        // dispatch additionally pins pagerMode to MODE_NEVER at the
        // factory — the Command-side half of the same seam once-S76's
        // Pager no-TTY posture builds on.
        $state->currentTask = 'rendering report body';
        if ($pump() >= $pumpDue) {
            $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
            yield Stage::Reporting;
            $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
        }
        if ($this->pagerMode !== Pager::MODE_NEVER && $output instanceof ConsoleOutputInterface) {
            $buf = new \Symfony\Component\Console\Output\BufferedOutput(
                $output->getVerbosity(),
                $output->isDecorated(),
                $output->getFormatter(),
            );
            (new CliReporter($this->cliVerbosity))->render($report, $buf, $this->limit);
            $payload = $buf->fetch();
            $lines = substr_count($payload, "\n");
            if (Pager::shouldPage($this->pagerMode, $lines)) {
                Pager::send($payload, $output);
            } else {
                // E-01 (php-dup-finder-once-018): $payload has already
                // crossed the formatter exactly once — right here, in the
                // buffer, over the CliReporter arms that escape-then-format
                // every scanned byte. Re-writing it under OUTPUT_NORMAL
                // would run the formatter a SECOND time over final report
                // text, re-parsing planted `<fg=red>`/`<href=` literals from
                // scanned identifiers as markup (SGR/OSC-8 at the sink, or
                // a throw). The direct write is therefore raw, and so are
                // every payload leg inside Pager::send.
                $output->write($payload, false, OutputInterface::OUTPUT_RAW);
            }
        } else {
            (new CliReporter($this->cliVerbosity))->render($report, $output, $this->limit);
        }

        // once-S72 sink cadence: every enabled artifact writer announces the
        // sink it is about to perform, then pays the cost-check, so a large
        // tree streams its report tail across repaints instead of arriving
        // as one multi-second freeze after the last cluster row. The writes
        // themselves stay in the original order, one per sink.
        //
        // once-S47 (php-dup-finder-once-114): the seventeen legs that spoke
        // that shape became ONE table ({@see reportSinkTable()}) plus the
        // loop below. The table order IS the write order, row-for-row the
        // original sequence; the gate, the task line, the pump checkpoint,
        // the write and the announce all keep their exact bytes and exact
        // position in the pump stream. A disabled sink still skips every
        // observable (currentTask untouched, no pump paid, no line written,
        // reporter never constructed) exactly as the dropped if-blocks did.
        foreach ($this->reportSinkTable($report, $sourceText, $state) as $sink) {
            if ($sink['target'] === null) {
                continue;
            }
            $state->currentTask = $sink['task'];
            if ($pump() >= $pumpDue) {
                $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
                yield Stage::Reporting;
                $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
            }
            $output->writeln(($sink['emit'])($sink['target']));
        }
    }

    /**
     * once-S47 (php-dup-finder-once-114) — the seventeen artifact-sink legs
     * of the report tail as ONE table. Each row is the whole shape one leg
     * spoke: the target it gates on (null ⇒ the leg is absent: no task
     * name, no pump, no announce, no reporter construction — the inert-
     * mount posture the un-armed run has always had, and what keeps the
     * goldens byte-frozen), the currentTask label the TUI reads, and the
     * emit closure that performs the write and returns the announce line.
     *
     * ORDER LAW: the row sequence is the original block sequence, verbatim
     * (json, html, sarif, gitlab-sast, diff, patch, checkstyle, csv,
     * prometheus, timeseries, graphviz, plantuml, refactor-patch, apply,
     * refactor-tests, evidence-packs, audit-md). Sink order is observable
     * output order and pump-timeline order; reordering rows reorders both.
     * Reporters are constructed inside their closure at emit time — the
     * table literal mints seventeen small closures and nothing else.
     *
     * The json/html targets ride the Config (per-run values); every other
     * target is a constructor property (per-instance wiring). Adding a
     * sink means adding one row here AND a matching entry in
     * {@see self::activeSinkCount()} unless it is config-sourced — that
     * counter never counted json/html (pre-fold quirk, display-scale only,
     * kept byte-identical on purpose).
     *
     * @return list<array{task: string, target: string|null, emit: \Closure(string): string}>
     */
    private function reportSinkTable(Report $report, SourceTextStore $sourceText, PipelineState $state): array
    {
        $config = $state->config;

        return [
            [
                'task' => 'writing json report',
                'target' => $config->jsonReportFile,
                'emit' => static function (string $target) use ($report, $sourceText): string {
                    (new JsonReporter($sourceText))->writeTo($report, $target);

                    return "<info>phpdup</info> json report → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing html report',
                'target' => $config->htmlReportDir,
                'emit' => static function (string $target) use ($report, $sourceText): string {
                    (new HtmlReporter($sourceText))->writeTo($report, $target);

                    return "<info>phpdup</info> html report → " . Markup::escape($target) . "/index.html";
                },
            ],
            [
                'task' => 'writing sarif report',
                'target' => $this->sarifFile,
                'emit' => static function (string $target) use ($report): string {
                    (new SarifReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> sarif report → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing gitlab-sast report',
                'target' => $this->gitlabSastFile,
                'emit' => static function (string $target) use ($report): string {
                    (new GitLabSastReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> gitlab-sast report → " . Markup::escape($target);
                },
            ],
            [
                // Every leg owns its own DiffReporter construction — the
                // original two blocks built two instances; kept.
                'task' => 'writing diff reports',
                'target' => $this->diffDir,
                'emit' => static function (string $target) use ($report, $sourceText): string {
                    (new DiffReporter($sourceText))->writeDir($report, $target);

                    return "<info>phpdup</info> diff reports → " . Markup::escape($target) . "/";
                },
            ],
            [
                'task' => 'writing cumulative patch',
                'target' => $this->patchFile,
                'emit' => static function (string $target) use ($report, $sourceText): string {
                    (new DiffReporter($sourceText))->writePatch($report, $target);

                    return "<info>phpdup</info> cumulative patch → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing checkstyle report',
                'target' => $this->checkstyleFile,
                'emit' => static function (string $target) use ($report): string {
                    (new CheckstyleReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> checkstyle report → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing csv report',
                'target' => $this->csvFile,
                'emit' => static function (string $target) use ($report): string {
                    (new CsvReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> csv report → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing prometheus report',
                'target' => $this->prometheusFile,
                'emit' => static function (string $target) use ($report): string {
                    (new PrometheusReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> prometheus report → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing timeseries record',
                'target' => $this->timeseriesFile,
                'emit' => static function (string $target) use ($report): string {
                    (new TimeseriesReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> timeseries record appended → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing graphviz dot',
                'target' => $this->graphvizFile,
                'emit' => static function (string $target) use ($report): string {
                    (new GraphvizReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> graphviz dot → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing plantuml file',
                'target' => $this->plantumlFile,
                'emit' => static function (string $target) use ($report): string {
                    (new PlantumlReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> plantuml file → " . Markup::escape($target);
                },
            ],
            [
                'task' => 'writing refactor patches',
                'target' => $this->refactorPatchDir,
                'emit' => static function (string $target) use ($report, $sourceText): string {
                    (new RefactorPatchReporter($sourceText))->writeTo($report, $target);

                    return "<info>phpdup</info> refactor patches → " . Markup::escape($target) . "/";
                },
            ],
            [
                'task' => 'writing apply output',
                'target' => $this->applyDir,
                'emit' => function (string $target) use ($report, $sourceText, $state): string {
                    // shell-S48 (OUT[apply-replayed-ranges]) — the sink
                    // choke. The analyze driver refuses at the Reporting
                    // PRE-stage seam (and at the --stage fallback) so this
                    // leg never runs under replay there; this guard is the
                    // door itself for EVERY other driver that reaches the
                    // apply sink with replayed ranges — the watch runner's
                    // typed-halt row, the TUI's toast halt, and any future
                    // sink-ordering that separates the warning seam from
                    // this write. BEFORE the reporter, before the dry-run
                    // preview diff, before ApplyExtractor and every atomic
                    // writer: a replayed run's member line ranges are the
                    // saving run's bytes, and neither posture may anchor on
                    // them. The family voice rides each driver's own
                    // typed-halt surface; zero bytes either way.
                    if ($state->clustersReplayed) {
                        throw ReplayedRangesApplyRefusal::forReplay();
                    }
                    // output-S05 (php-dup-finder-output-005): thread the
                    // confinement roots — the leg src/Cli/Command.php's
                    // once-S29 comment promised ('threading the root
                    // itself from Config is the next holder's leg') and
                    // never landed. $target is the absolutized apply
                    // directory (the shell seam absolutizes it; the
                    // extractor re-absolutizes idempotently) and
                    // $report->config->paths the declared scan roots —
                    // the plain-parameter route, no Config key. The
                    // extractor confines generated/backup trees to the
                    // apply root and member rewrites to the scan roots,
                    // per-component link-walking every path in every mode.
                    (new RefactorPatchReporter(
                        $sourceText,
                        applyConfinementRoot: $target,
                        scanConfinementRoots: $report->config->paths,
                    ))->writeTo($report, $target, apply: true, dryRun: $this->applyDryRun);
                    // output-022 (Phase-4 outside merge): announce the artifact the
                    // chosen branch actually wrote — F1a dry-run emits the scaffold
                    // diff, F1b emits the human summary (markdown, never a `.diff`).
                    $applyArtifact = $this->applyDryRun
                        ? RefactorPatchReporter::APPLY_DIFF_FILE
                        : RefactorPatchReporter::APPLY_SUMMARY_FILE;
                    $applyLabel = $this->applyDryRun ? 'diff' : 'summary';

                    return "<info>phpdup</info> apply {$applyLabel} → " . Markup::escape($target) . "/{$applyArtifact}";
                },
            ],
            [
                'task' => 'writing refactor test skeletons',
                'target' => $this->refactorTestsDir,
                'emit' => static function (string $target) use ($report): string {
                    (new RefactorTestReporter())->writeTo($report, $target);

                    return "<info>phpdup</info> refactor test skeletons → " . Markup::escape($target) . "/";
                },
            ],
            [
                // Item 8.1: standalone per-finding evidence packs. Rides the
                // shared per-run SourceTextStore (output-038 single-read law)
                // and the SAME 3.2 adoption rows PlacementAdvisor was armed
                // with upstream — one join source, never a re-mine. The rows
                // are read at emit time, exactly where the leg read them.
                'task' => 'writing evidence packs',
                'target' => $this->evidencePacksDir,
                'emit' => static function (string $target) use ($report, $sourceText, $state): string {
                    (new EvidencePackBuilder($sourceText, $state->sequenceIndex?->helperAdoption()?->rows()))
                        ->writeTo($report, $target);

                    return "<info>phpdup</info> evidence packs → " . Markup::escape($target) . "/";
                },
            ],
            [
                // Item 6.1: the whole-analysis markdown digest. Rides the
                // shared per-run SourceTextStore (output-038 single-read law)
                // and the SAME 3.2 adoption rows the pack sink above consumed
                // — one join source, never a re-mine. File sink only: the JSON
                // report and every default output stay byte-identical.
                'task' => 'writing audit markdown',
                'target' => $this->auditMdFile,
                'emit' => static function (string $target) use ($report, $sourceText, $state): string {
                    (new AuditMdReporter($sourceText, $state->sequenceIndex?->helperAdoption()?->rows()))
                        ->writeTo($report, $target);

                    return "<info>phpdup</info> audit markdown → " . Markup::escape($target);
                },
            ],
        ];
    }

    /**
     * How many artifact sinks this instance will actually run — the rough
     * size of one report-tail pump sequence, used only to scale the
     * display-side stageProgress fraction (never the payload).
     */
    private function activeSinkCount(): int
    {
        $sinks = [
            $this->sarifFile,
            $this->gitlabSastFile,
            $this->diffDir,
            $this->patchFile,
            $this->applyDir,
            $this->checkstyleFile,
            $this->csvFile,
            $this->prometheusFile,
            $this->timeseriesFile,
            $this->graphvizFile,
            $this->plantumlFile,
            $this->refactorPatchDir,
            $this->refactorTestsDir,
            $this->evidencePacksDir,
            $this->auditMdFile,
        ];
        $active = 0;
        foreach ($sinks as $sink) {
            if ($sink !== null) {
                $active++;
            }
        }
        return $active;
    }

    /**
     * Refresh the cluster-id cache. shell-S40 (php-dup-finder-shell-051)
     * removes the unconditional per-run I/O: the payload is built first
     * and compared against the current file, an identical list is not
     * rewritten, and a zero-cluster run over a cache dir that does not
     * exist yet creates neither the dir nor an empty list — nothing was
     * recorded before, nothing is recorded now, so the state is
     * unchanged. A stale non-empty list IS still aged out: the empty
     * payload differs from it and lands as a truncate.
     *
     * once-S37 (php-dup-finder-once-061): the truncate/refresh leg sinks
     * through the shared {@see WritesReportFile} venue, exactly like every
     * other report writer. The historic suppressed `@mkdir` + unchecked
     * raw-write pair reported success over a disk that took
     * none of the bytes — the side-list silently vanished while the run
     * printed its verdict. A refused directory or a short write now
     * raises {@see \Phpdup\Reporting\ReportWriteException} naming the
     * target, and the stage stops loudly instead of succeeding falsely.
     * The compare-probe reads above stay @-suppressed on purpose: their
     * only job is seeding the skip decision, and any read miss that
     * matters is re-surfaced by the loud write leg beneath it.
     *
     * @param list<\Phpdup\Clustering\Cluster> $clusters
     */
    private function writeClusterIdCache(string $cacheDir, array $clusters): void
    {
        if ($cacheDir === '') {
            return;
        }
        $payload = '';
        foreach ($clusters as $c) {
            $payload .= $c->id . "\n";
        }
        $path = $cacheDir . '/clusters.list';
        $current = @is_file($path) ? @file_get_contents($path) : null;
        if ($current === $payload) {
            return; // content-skip (shell-S40): nothing to rewrite
        }
        if ($current === null && $payload === '') {
            return; // never recorded, nothing to record (shell-S40)
        }
        $this->writeFile($path, $payload);
    }
}
