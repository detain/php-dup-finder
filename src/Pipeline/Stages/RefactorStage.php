<?php
declare(strict_types=1);

namespace Phpdup\Pipeline\Stages;

use Phpdup\Extraction\BlockAstLoader;
use Phpdup\Parallel\RefactorWorker;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\CooperativeStageInterface;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\ParameterSynthesizer;
use Phpdup\Refactor\PatternRecognizer;
use Phpdup\Refactor\SignatureBuilder;
use Symfony\Component\Console\Output\OutputInterface;

final class RefactorStage implements CooperativeStageInterface
{
    /** Yield every N clusters refactored so the TUI can repaint. */
    private const YIELD_EVERY = 4;

    /** Minimum cluster count before parallel refactor is worth the fork overhead. */
    private const PARALLEL_MIN_CLUSTERS = 8;

    private readonly ProgressListener $listener;

    /**
     * output-S57 honest tail narration. Cluster positions routed through
     * representatives by the member-cap law (AntiUnifier::MAX_UNIFY_MEMBERS),
     * collected during processing and emitted after the run — in cluster
     * order, so serial and fork runs narrate byte-identically (the same
     * parity posture as the enrichment merge). Positions, not ids: co-id
     * twins are separate clusters and each narrates its own routing.
     *
     * @var array<int, true>
     */
    private array $routedPositions = [];

    public function __construct(
        private readonly bool $useCache,
        ?ProgressListener $listener = null,
    ) {
        $this->listener = $listener ?? new NullProgressListener();
    }

    #[\Override]
    public function name(): Stage
    {
        return Stage::Refactoring;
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
        if (!$state->clusters) {
            return;
        }

        $config = $state->config;

        $tRefactor = microtime(true);
        $loader = $config->lazyAst
            ? new BlockAstLoader(new AstCache($this->useCache ? $config->cacheDir : ''), new AstParser(), $config)
            : null;

        $total = count($state->clusters);
        $this->routedPositions = [];
        $state->refactoredClusters = 0;

        $state->currentTask = sprintf('Anti-unifying %d clusters', $total);
        if ($state->isCancelled()) {
            return;
        }
        yield Stage::Refactoring;

        $workers     = $config->workers > 0 ? $config->workers : WorkerPool::detectCpuCount();
        $useParallel = $total >= self::PARALLEL_MIN_CLUSTERS
            && $workers > 1
            && WorkerPool::isAvailable();

        // [M-2] rebase once, up front, whenever the lazy loader exists.
        // A warm cluster-cache replay hands back member blocks whose line
        // ranges predate any comment/blank drift in the file (structuralHash
        // is comment-invariant, so the cache hit itself is correct by
        // design). The sweep re-anchors every unloaded, content-bound member
        // with the same content-binding + order-preserving law the per-block
        // path enforces — on the PARENT, BEFORE FORKING. Serial and every
        // worker count therefore share ONE deterministic assignment
        // (fork-vs-serial parity by construction), children inherit fresh
        // ranges (their own resolves degrade to no-op strict hits), and the
        // parent never has to trust a child's private positional guess —
        // the wire is scalar-only and the ledger is per-process. A starved
        // content twin throws HERE: before any report render and before
        // --apply writes, so the loud spine still means zero side effects.
        //
        // [m-2] run provenance first: a run that did NOT replay the
        // cluster cache has no stale ranges by construction — every
        // structuralHash and every member line range was minted from the
        // current bytes inside this very process — so the content re-proof
        // (whose whole job is policing replayed-snapshot positions) is
        // switched off for the run via trustFreshScan(), inherited by any
        // forked workers exactly like the sweep's own work. Warm replay
        // never announces and keeps the full law.
        if (!$state->clustersReplayed) {
            $loader?->trustFreshScan();
        }
        $loader?->rebaseClusters($state->clusters, $state->blocks);

        // once-S07 (php-dup-finder-once-023): the drain that makes the
        // engine-040 half-A promise real. Until now the relocated-degrade
        // notes existed only on the loader (relocationDegrades() had zero
        // consumers outside the class), so a starved member vanished from
        // the run silently while --apply wrote the cluster around the hole
        // it named. The sweep's drops now ride the run's scan-notes carrier
        // — the once-S37 channel the FileScanner skip notes already travel
        // on, surfaced by ReportStage into summary.scan_notes — so the
        // poison stays named on every surface, serial and fork alike.
        // The drain sits BEFORE the serial/fork split on purpose:
        // rebaseClusters() is the ONLY mint site of these notes and it ran
        // on the parent above (children inherit fresh ranges and mint
        // none), so both paths drain the same list exactly once. Plain
        // strings; they never ride a worker wire (Socketpair law).
        foreach ($loader?->relocationDegrades() ?? [] as $note) {
            $state->scanNotes[] = $note;
        }

        if ($useParallel) {
            yield from $this->iterParallel($state, $loader, $workers, $total);
        } else {
            yield from $this->iterSerial($state, $loader, $total);
        }

        // once-S69 (php-dup-finder-once-140): a throwing plugin on the
        // reload legs is contained per-call inside Normalizer::runPlugins
        // (no more exit 255 on BlockAstLoader's renormalisation) and its
        // reason lands on the loader's pluginSkipNotes seam — minted DURING
        // the walk above, after the sweep drain, so it gets its own drain
        // onto the same once-S37 carrier. Deduped because a warm sweep may
        // already have surfaced an identical note earlier in the run. In
        // the fork zone the identical containment runs per file inside
        // every child (same Normalizer class — behavior parity by
        // construction); a child's own notes stay in-process, as the
        // Socketpair law forbids strings the wire does not already carry.
        foreach ($loader?->pluginSkipNotes() ?? [] as $note) {
            if (!in_array($note, $state->scanNotes, true)) {
                $state->scanNotes[] = $note;
            }
        }

        // output-S57: honest tail narration for every cluster whose
        // members were capped into representatives — emitted after the
        // walk loop, in cluster order, from the positions recorded while
        // processing. Cancelled runs narrate only what actually unified.
        $this->narrateRoutedClusters($state, $output);

        $state->timings['refactor'] = microtime(true) - $tRefactor;
        $state->currentTask = sprintf('Refactored %d clusters', $total);
    }

    private function iterSerial(PipelineState $state, ?BlockAstLoader $loader, int $total): \Generator
    {
        $config = $state->config;
        $antiUnifier = new AntiUnifier(
            $loader,
            $config->optionalBlocksEnabled,
            $config->optionalBlocksMaxPerCluster,
            $config->optionalBlocksMinSegmentLength,
        );
        $synth      = new ParameterSynthesizer();
        $sigBuilder = new SignatureBuilder();
        $patterns   = new PatternRecognizer();

        $sinceYield = 0;
        foreach ($state->clusters as $i => $cluster) {
            $antiUnifier->unify($cluster);
            // output-S57: the cap is a pure function of the member count,
            // so the stage records routing without peeking at the walk.
            if (count($cluster->members) > AntiUnifier::MAX_UNIFY_MEMBERS) {
                $this->routedPositions[$i] = true;
            }
            $synth->synthesize($cluster);
            $sigBuilder->buildSignature($cluster);
            $patterns->tag($cluster);

            $state->refactoredClusters = $i + 1;
            $this->listener->onClusterRefactored($state->refactoredClusters, $total);

            if (++$sinceYield >= self::YIELD_EVERY) {
                $sinceYield = 0;
                if ($state->isCancelled()) {
                    break;
                }
                $state->stageProgress = $total > 0
                    ? min(0.99, $state->refactoredClusters / $total)
                    : 0.0;
                $state->currentTask = sprintf(
                    'Refactoring clusters (%d / %d)',
                    $state->refactoredClusters, $total,
                );
                yield Stage::Refactoring;
            }
        }
    }

    private function iterParallel(PipelineState $state, ?BlockAstLoader $loader, int $workers, int $total): \Generator
    {
        $config = $state->config;
        $state->currentTask = sprintf(
            'Refactoring %d clusters across %d workers', $total, $workers,
        );
        if ($state->isCancelled()) {
            return;
        }
        yield Stage::Refactoring;

        // Build an id -> clusters map up front so worker enrichments can be
        // applied back to the parent's Cluster instances in O(1).
        //
        // once-S102 (php-dup-finder-once-127, DET-06): ids are content-
        // derived (minted via Reporting\FindingId::forMembers() in
        // Clusterer) and the stage cannot prove
        // them unique — a hand-built or cache-replayed state may carry the
        // same content at several positions under one id. The map therefore
        // keeps every co-id twin and applies each
        // enrichment record to ALL of them — that is exactly
        // what the positional serial loop does (it enriches every twin it
        // walks past). The previous last-write-wins map silently left the
        // earlier twins raw under fork while serial enriched them, the one
        // real fork-vs-serial merge divergence; the parity tests in
        // tests/Unit/Parallel/RefactorWorkerTest.php pin the broadcast.
        $twinsById = [];
        // output-S57: positions per id, so routing narration lands on the
        // same broadcast set the enrichment merge applies to (co-id twins).
        /** @var array<string, list<int>> */
        $positionsById = [];
        foreach ($state->clusters as $pos => $cluster) {
            $twinsById[$cluster->id][] = $cluster;
            $positionsById[$cluster->id][] = $pos;
        }

        $worker = new RefactorWorker(
            $loader,
            $config->optionalBlocksEnabled,
            $config->optionalBlocksMaxPerCluster,
            $config->optionalBlocksMinSegmentLength,
        );

        $task = static function (array $clusters) use ($worker): \Generator {
            foreach (array_chunk($clusters, 4) as $chunk) {
                foreach ($worker->process($chunk) as $enrichment) {
                    yield $enrichment;
                }
            }
        };

        $pool       = new WorkerPool(workers: $workers);
        $sinceYield = 0;
        // shell-S12 (shell-041): same mid-stream contract as the other two
        // runStreaming callers — the pool sees state->isCancelled() even while
        // every refactor child is busy (or wedged) and no record arrives.
        $cancel = static function () use ($state): bool {
            return $state->isCancelled();
        };
        foreach ($pool->runStreaming($state->clusters, $task, $cancel) as $enrichment) {
            $cid = $enrichment['id'] ?? null;
            if ($cid !== null && isset($twinsById[$cid])) {
                foreach ($twinsById[$cid] as $cluster) {
                    $cluster->generalizedAst = $enrichment['generalizedAst'];
                    $cluster->holes          = $enrichment['holes'];
                    $cluster->holePaths      = $enrichment['holePaths'];
                    $cluster->signature      = $enrichment['signature'];
                    $cluster->patternTags    = $enrichment['patternTags'];
                }
                // output-S57: the worker capped every co-id twin it
                // enriched (the routing law is a pure function of member
                // count, so all twins share it).
                foreach ($positionsById[$cid] as $pos) {
                    if (count($state->clusters[$pos]->members) > AntiUnifier::MAX_UNIFY_MEMBERS) {
                        $this->routedPositions[$pos] = true;
                    }
                }
            }

            $state->refactoredClusters++;
            $this->listener->onClusterRefactored($state->refactoredClusters, $total);

            if (++$sinceYield >= self::YIELD_EVERY) {
                $sinceYield = 0;
                // SignalHandler cancels $state->cancellation on ^C, outside
                // PHPStan's control-flow model — the read is a method call,
                // so no alwaysFalse narrowing to ignore any more.
                if ($state->isCancelled()) {
                    break;
                }
                $state->stageProgress = $total > 0
                    ? min(0.99, $state->refactoredClusters / $total)
                    : 0.0;
                $state->currentTask = sprintf(
                    'Refactoring clusters (%d / %d)',
                    $state->refactoredClusters, $total,
                );
                yield Stage::Refactoring;
            }
        }
        // No post-merge rebasing here: the [M-2] sweep already ran on the
        // parent BEFORE forking (see iter()), so both children and parent
        // started from identical fresh ranges and the merged scalars need
        // no positional repair.
    }

    /**
     * Honest tail narration for member-capped clusters (output-S57).
     *
     * The cap never bites at current corpus sizes (golden max cluster is
     * 3 members against {@see AntiUnifier::MAX_UNIFY_MEMBERS}), so normal
     * runs stay byte-identical; whenever a cluster IS routed through
     * representatives the disclosure prints on the run's output, per
     * cluster, in cluster order — serial and fork paths recorded the same
     * positions, so the two narrate identically. Cancelled runs narrate
     * only what actually unified. The narration is UNCONDITIONAL (like
     * the --stats block's facts, and never hidden behind verbosity):
     * a routed cluster changes what evidence backs the signature, every
     * reader of the report gets to know. --stats therefore surfaces the
     * cap, and so does every other run — the doctrine here is the
     * engine-S10 one: caps fail visible, never laundered into quiet
     * success.
     */
    private function narrateRoutedClusters(PipelineState $state, OutputInterface $output): void
    {
        if ($this->routedPositions === []) {
            return;
        }

        $tailTotal = 0;
        foreach ($state->clusters as $pos => $cluster) {
            if (!isset($this->routedPositions[$pos])) {
                continue;
            }
            $members = count($cluster->members);
            $reps    = AntiUnifier::representativeCount($members);
            $tail    = $members - $reps;
            $tailTotal += $tail;
            $output->writeln(sprintf(
                '  refactor: cluster %s: %d members, %d used as representatives (%d counted tail — unobserved members carry gap rows; evidence degraded, --apply refuses)',
                $cluster->id, $members, $reps, $tail,
            ));
        }

        $output->writeln(sprintf(
            '  refactor cap: %d members/cluster — %d cluster(s) routed through representatives (%d counted-tail members)',
            AntiUnifier::MAX_UNIFY_MEMBERS,
            count($this->routedPositions),
            $tailTotal,
        ));

        $this->routedPositions = [];
    }
}
