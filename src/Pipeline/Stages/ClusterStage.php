<?php
declare(strict_types=1);

namespace Phpdup\Pipeline\Stages;

use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Parallel\PairScoreWorker;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Pipeline\CooperativeStageInterface;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Similarity\EditCostModel;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;
use Phpdup\Util\CountPhrase;
use Phpdup\Util\MemoryDebug;
use Symfony\Component\Console\Output\OutputInterface;

final class ClusterStage implements CooperativeStageInterface
{
    /** Build the cluster-cache config-key from the fields that drive clustering output. */
    private function cacheConfigKey(\Phpdup\Cli\Config $config): string
    {
        return sha1(serialize([
            $config->similarityThreshold,
            $config->treeThreshold,
            $config->maxDocumentFrequency,
            $config->optionalBlocksEnabled,
            $config->optionalBlocksContainment,
            $config->optionalBlocksMinOverlap,
            $config->optionalBlocksMaxPerCluster,
            $config->optionalBlocksMinSegmentLength,
            $this->exactOnly,
            // lazy_ast affects whether Block::$ast is null when clusters are cached.
            // A run with lazy_ast=false will have populated ASTs; reusing a
            // lazy_ast=true cache entry (or vice-versa) causes RefactorStage to
            // either load stale nulls or miss required ASTs depending on mode.
            $config->lazyAst,
            // ngram_size changes each block's fingerprint and thus candidate pairs
            // and Jaccard scores — the cached clusters must be invalidated.
            $config->ngramSize,
            // Item 1.1 (§5a): same argument as ngram_size, one notch more
            // load-bearing — the mode rewrites bag keys AND TED labels,
            // so tier assignment (jaccard vs containment) and edge scores
            // genuinely differ between modes. A numbered cluster set
            // served to an un-numbered run would silently under-report
            // the drifted pairs the mode exists to find.
            $config->fingerprintIdMode,
            // Item 1.2: the TED-size cap decides which jaccard-passing pairs
            // get a real APTED verdict vs a 'jaccard-unverified' edge — edge
            // sets (and thus cluster membership) genuinely differ between
            // caps, so a cluster cache written under one cap must never be
            // served to a run under another.
            $config->maxTedSize,
            // shell-004: the TED cost model rescales every APTED verdict in
            // the jaccard lane — edge scores (and cluster similarity) move
            // between 'default' and 'semantic', so the cluster cache must
            // not serve across models. Same argument as maxTedSize, one
            // notch earlier in the chain. Key-namespace change only: no
            // PARSER_VERSION bump (fingerprintIdMode precedent).
            $config->tedWeights,
            // shell-019: the IR tier and the ML-pair oracle swap the very
            // verdict engine that produced every edge score — buildClusterer
            // and the pair scorer (scoreCandidateWindows since once-S33)
            // consume all four
            // knobs. A snapshot warmed under --scorer=ir (or a different
            // ir/ml threshold, or a different ml endpoint whose answers
            // shaped the edge set) must never replay into a run wired
            // otherwise: same law as ngram_size above, and the pair-score
            // worker's own batch key already binds all of them — the
            // cluster cache had no business omitting them. Completes the
            // five-knob binding (tedWeights rode in via shell-004).
            // Key-namespace change only: no PARSER_VERSION bump
            // (fingerprintIdMode precedent).
            $config->scorer,
            $config->irThreshold,
            $config->mlPairUrl,
            $config->mlPairThreshold,
            // once-026 (HIGH, warm-cache replay): --low-memory rewrites the
            // bag species every stored Block carries (CompactNgramBag's
            // int-keyed 63-bit form vs the 64-bit-hex one) and folds the
            // canonical AST through the shared node pool — buildClusterer
            // and the pair scorer compute Jaccard/candidate tiers and
            // containment verdicts over exactly those bags, so a snapshot
            // warmed under one species must never replay into a run wired
            // the other way. The IndexStore key already binds the flag
            // (shell-027); omitting it HERE left the second half of the
            // cache chain open — the same species-separation law as
            // fingerprintIdMode above, one store over. Key-namespace change
            // only: no PARSER_VERSION bump (fingerprintIdMode precedent).
            // The consequence is a one-time invalidation of every existing
            // .cluster snapshot: its header config_key was computed WITHOUT
            // this field, so ClusterCache::load() misses cleanly at the
            // gate (mirroring shell-S18's IndexStore header posture) and the
            // run recomputes into a fresh save — nothing crashes, nothing
            // serves mixed-species edges. Disclosed in the lane report.
            $config->lowMemory,
            // Item 1.4 (§5b): the medoid-ball split knobs reshape cluster
            // membership, count and reported similarity. Bound to the very
            // constants buildClusterer() hands the Clusterer, so flipping a
            // knob invalidates every cached (pre-split) cluster set.
            Clusterer::DEFAULT_SPLIT_CLUSTERS,
            Clusterer::DEFAULT_MIN_SPLIT_SIZE,
            // Fix-review M-1 (defense in depth, mirroring the IndexStore
            // key): the kind set changes which blocks — hence which corpus
            // tokens and cluster memberships — exist at all. corpus_hash
            // already catches every real divergence (a kinds flip changes
            // the block token list); binding the run's kind set makes the
            // invariant local and explicit instead of an emergent property
            // of the token hash, which matters now that script-kind clusters
            // carry non-relocatable members. Key-namespace change only: no
            // PARSER_VERSION bump (fingerprintIdMode precedent).
            $config->allowedKinds,
            // Item 1.2 (three-key law, cluster leg): the window posture
            // decides whether oversized bodies contribute 'window' blocks
            // to the pool at all, so cached cluster sets genuinely differ
            // between postures — the same argument as allowedKinds above
            // (which it pairs with: both shape the block population, not
            // just the scoring). Key-namespace change only: no
            // PARSER_VERSION bump (fingerprintIdMode precedent); the
            // consequence is a one-time invalidation of every existing
            // .cluster snapshot, disclosed in the lane report.
            $config->windowOversized,
            // Item 5.2 .gitignore leg (W2a): same three-key-law argument —
            // honor_gitignore shapes the block population (files absent from
            // the scan are absent from every cluster), so the pair store's
            // key must move with it. Prophylactic binding, key-namespace
            // change only: no PARSER_VERSION bump (fingerprintIdMode
            // precedent); one-time invalidation of existing .cluster
            // snapshots, disclosed in the lane report.
            $config->honorGitignore,
            // Item 3.4 (S4): --symbols changes WHICH pairs enter scoring,
            // so armed runs mint different cluster sets — the key must move
            // with it (prophylactic binding, key-namespace change only, no
            // PARSER_VERSION bump; flipping invalidates warm .cluster
            // stores once).
            $config->symbolsForced,
            // once-S163 (ruling 2b): --lsh-tier changes WHICH pairs enter
            // scoring, so armed runs mint different cluster sets — the key
            // must move with it (prophylactic binding, key-namespace change
            // only, no PARSER_VERSION bump; flipping invalidates warm
            // .cluster stores once — same voice as symbolsForced above).
            // NOT bound into the pair-score batch key: per-pair verdicts
            // are tier-invariant (the scorer sees the same live bags
            // whichever door proposed the pair).
            $config->lshTier,
        ]));
    }

    /** Yield to the runtime every N edges streamed from the pair-score workers. */
    private const YIELD_EVERY = 256;

    /**
     * Minimum resident candidate pairs before the fork pool is worth its
     * startup cost — the threshold the batch path compared against the full
     * generated list; the windowed driver compares it against the pairs
     * generated SO FAR (equal once the stream closes or one window proves the
     * floor). Pre-once-S33 this was the inline magic in chooseScoringTask().
     */
    private const PARALLEL_MIN_PAIRS = 64;

    /**
     * Upper bound on candidate pairs held in RAM at once (once-S33,
     * php-dup-finder-once-037). ~230 bytes per pair tuple puts the resident
     * window near 60 MB — the pair-count budget now bounds ENUMERATION, while
     * this constant (not the budget) bounds the resident list, so a
     * 60,000,000-pair storm halts with the loud CandidateBudgetException at
     * ~60 MB of candidates instead of needing ~14 GB of free RAM to hear it.
     * Injectable (constructor) for tests; production callers never pass it.
     */
    public const CANDIDATE_WINDOW = 262_144;

    private readonly ProgressListener $listener;

    public function __construct(
        private readonly bool $exactOnly,
        private readonly int $maxMemoryMb = 0,
        ?ProgressListener $listener = null,
        private readonly bool $useClusterCache = true,
        private readonly int $candidateWindow = self::CANDIDATE_WINDOW,
    ) {
        $this->listener = $listener ?? new NullProgressListener();
    }

    #[\Override]
    public function name(): Stage
    {
        return Stage::Clustering;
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
        if (!$state->blocks) {
            return;
        }

        $config = $state->config;

        // Persistent cluster cache: a full-corpus snapshot keyed on
        // the sorted file|structuralHash token list (hashed to
        // corpus_hash) plus the config key. Block ids are NOT in the
        // key — they left when ids became content-derived; the pre-v4
        // story that named ids in the key is retired (see
        // docs/algorithms/clustering.md, "Cache" + dated errata).
        // Re-runs with no changes hit the cache and skip clustering
        // entirely. Any change invalidates wholesale (the safer
        // choice — partial edge invalidation comes later if it earns
        // its complexity).
        //
        // shell-018 (posture pinned by shell-S30): the snapshot is keyed
        // on the block set as it exists BEFORE expandToCloneCohort()
        // filters it. A --diff-base run carries the full scanned set at
        // this point, so the old load-first path HITTED the warm
        // full-corpus snapshot and replayed clusters from files outside
        // the changed-file cohort — and its miss path SAVED the
        // post-expansion token set, clobbering the shared snapshot under
        // a key no full run reproduces. The cluster cache is therefore
        // not consulted at all under --diff-base; the per-file
        // IndexStore caching upstream is unaffected (it is scope-free by
        // construction).
        $clusterCache = ($this->useClusterCache && $config->incremental && !$this->exactOnly
            && $state->diffBaseFiles === null)
            ? new ClusterCache($config->cacheDir, $this->cacheConfigKey($config))
            : null;
        if ($clusterCache !== null) {
            $cached = $clusterCache->load($state->blocks);
            if ($cached !== null) {
                $state->clusters = $cached;
                // once-S06 (php-dup-finder-once-022): the block index is
                // REPORT-TIME evidence, not clustering work — the replay
                // skips the CLUSTERING, it must never skip the index. The
                // two consumers that read $state->index (ReportStage's
                // DeclaredTwinAnalyzer, and the --symbols mount of
                // SymbolDuplicationAnalyzer) are both guarded on
                // `$state->index !== null`, so returning before buildIndex()
                // made a warm replay silently emit an empty declared_twins
                // table and zero symbol findings where a cold run of the
                // SAME bytes emitted both — the 237-file empirical pair
                // pinned in WarmReplayReportParityTest. The index is built
                // over this run's freshly scanned blocks (the same set
                // whose file|structuralHash tokens just produced the corpus
                // hash the snapshot was served on), so every content-derived
                // id and retained bag it carries is identical to the cold
                // one BY CONSTRUCTION — the parity below is a law, not a
                // coincidence of unchanged bytes.
                $this->buildIndex($state, $output);
                // Positions in the replayed objects are only as fresh as the
                // run that cached them: announce the replay so downstream
                // lazy AST anchoring knows the bytes moved on disk since.
                $state->clustersReplayed = true;
                $state->currentTask = sprintf('Reused %d clusters from cache (corpus unchanged)', count($cached));
                $state->stageProgress = 1.0;
                $state->timings['cluster'] = 0.0;
                $output->writeln(sprintf(
                    "<info>phpdup</info> reused %d clusters from cache (corpus unchanged since last run)",
                    count($cached),
                ));
                yield Stage::Clustering;
                return;
            }
        }

        // Build block index with progress reporting
        $state->currentTask = 'Building block index';
        yield Stage::Clustering;

        // Expand the file set to the clone cohort: all files that share
        // n-gram fingerprints with the --diff-base changed files.
        // shell-S27 (php-dup-finder-shell-028): the expansion builds the
        // run's ONE BlockIndex over the PRE-filter block set (the cohort
        // verdicts genuinely need the full corpus), derives everything
        // against it, then narrows that same index to the cohort in place
        // — instead of the old shape: a throwaway full-corpus tmpIndex
        // (+ its own inverted build) discarded after the verdicts, plus a
        // second fresh BlockIndex here over the filtered set. Stage-side
        // index constructions drop 3→2 (BlockIndex×2 + inverted →
        // BlockIndex + inverted). The remaining inverted build inside
        // Clusterer::generateCandidatePairs() is the engine-side leg of
        // the chain (injection is engine-S37's contract, out of this
        // step's locks) — untouched here.
        $index = $state->diffBaseFiles !== null && $state->diffBaseFiles !== []
            ? $this->expandToCloneCohort($state, $output)
            : null;
        $index ??= $this->buildIndex($state, $output);

        // Release ASTs if lazy loading is enabled
        $state->currentTask = 'Releasing source ASTs to free memory';
        if ($config->lazyAst) {
            yield Stage::Clustering;
            $this->unloadAsts($state);
        }

        $tCluster = microtime(true);
        // Item 3.4 (--symbols): build the forced-symbol index over the FINAL
        // BlockIndex — after cohort expansion, master-side (the residency
        // point the idiom/mining passes share; SOCKETPAIR law satisfied at
        // construction: nothing crosses the worker wire).
        $symbols = null;
        if ($config->symbolsForced) {
            $symbols = new \Phpdup\Index\SymbolIndex();
            $symbols->build($index);
        }
        $clusterer = $this->buildClusterer($config, $symbols, $state);

        if (!$this->exactOnly) {
            // Generate candidate pairs with progress reporting
            $state->currentTask = 'Generating candidate pairs (n-gram inverted index)';
            yield Stage::Clustering;

            // once-S33 (php-dup-finder-once-037): the candidate stream is NO
            // LONGER fully materialized before scoring starts. scoreCandidate-
            // Windows() drains the generator into a bounded resident window,
            // scores that window through the very same PairScoreWorker /
            // 256-pair units / YIELD_EVERY pump the old batch loop used, then
            // clears and refills. The pair-count budget inside
            // Clusterer::generateCandidatePairs() therefore halts a storm
            // while the resident list is O(min(budget, CANDIDATE_WINDOW))
            // instead of O(budget) — at the production default (60M pairs ≈
            // 14 GB of tuples) that is the difference between the loud
            // CandidateBudgetException the docs promise and QA-H1's OOM
            // kill (exit 255) before the count was ever reached. Runs under
            // the budget produce byte-identical scoring: the window split is
            // purely a consumption-order change (pinned in
            // GenerationBudgetTest; edge-order independence rides the
            // engine-S11 permutations law).
            foreach ($this->scoreCandidateWindows($clusterer, $index, $config, $state, $output) as $_) {
                // Each yield is Stage::Clustering for TUI repaint. We consume
                // it here (no additional yield) to avoid doubling.
                // shell-042 (aborted-run accounting): breaking at this
                // boundary abandons the remaining pairs, so edges and
                // scoredPairs can fall short of candidatePairs on an
                // aborted run. Partial report by design.
                if ($state->isCancelled()) {
                    break;
                }
            }
        }

        // Form clusters with progress reporting
        $state->currentTask = 'Forming clusters from edges';
        $state->stageProgress = 0.97;
        yield Stage::Clustering;
        $this->formClusters($state->edges, $clusterer, $index, $state, $output, $tCluster, $clusterCache);
    }

    /**
     * The non-cohort index build: one BlockIndex over the run's (already
     * final) block list, published onto the state. The cohort path takes
     * the same venues (indexBlocks()/publishIndex()) — BlockIndex gets
     * constructed at exactly ONE site in this file (shell-S27 absence
     * belt), and every run constructs exactly one index
     * (construction-census pin in ClusterStageTest).
     */
    private function buildIndex(PipelineState $state, OutputInterface $output): BlockIndex
    {
        $index = $this->indexBlocks($state->blocks);
        $this->publishIndex($state, $index, $output);

        return $index;
    }

    /**
     * The single BlockIndex construction venue of this stage.
     *
     * @param list<Block> $blocks
     */
    private function indexBlocks(array $blocks): BlockIndex
    {
        $index = new BlockIndex();
        foreach ($blocks as $b) {
            $index->add($b);
        }

        return $index;
    }

    /**
     * Hand the run's index to the state and announce it (the debug line
     * counts the run's final block set, matching the published index on
     * every path: non-cohort builds over $state->blocks directly; the
     * cohort path publishes only after the in-place trim).
     */
    private function publishIndex(PipelineState $state, BlockIndex $index, OutputInterface $output): void
    {
        $state->index = $index;
        $state->debug($output, sprintf('clustering: built block index with %d blocks [%s]', count($state->blocks), MemoryDebug::getMemoryUsage()));
    }

    private function unloadAsts(PipelineState $state): void
    {
        foreach ($state->blocks as $b) {
            // Fix-review M-1: a 'script' fold's extracted AST IS its only
            // copy — it is synthetic (no parse-tree node), so the loader
            // can never hand one back (its refusal branch is the loud
            // backstop, not a remedy). Unloading a fold therefore destroys
            // it and makes plain `--kinds script` abort at RefactorStage.
            // Folds are small (max_block_size bound) — keeping them loaded
            // is cheap and philosophically right: never unload what can
            // never be reloaded. Item 1.2: 'window' cuts join the exemption
            // on the identical argument (this site is the replay/serial-
            // sourced twin; PreprocessWorker carries the matching fresh-run
            // guard). Item 2.1: 'fragment' runs join for the same reason —
            // the loader REFUSES to relocate them, so unloading would
            // strand the RefactorStage that needs their ASTs for holes.
            if ($b->kind === 'script' || $b->kind === \Phpdup\Extraction\BlockExtractor::WINDOW_KIND
                || $b->kind === \Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND
                // Item 7.1: 'text' folds join the exemption on the identical
                // argument — the synthetic InlineHTML over the blanked stream
                // is the block's ONLY copy (the file behind it is not PHP; the
                // loader answers any load ask with the typed refusal). Folds
                // are bounded by the run's own harvest floors — keeping them
                // loaded is cheap, and unloading would destroy the plain
                // `--kinds text` report run at RefactorStage's rebase sweep.
                || $b->kind === \Phpdup\Extraction\BlockExtractor::TEXT_KIND) {
                continue;
            }
            $b->unloadAst();
        }
    }

    /**
     * @param \Phpdup\Cli\Config              $config  run configuration
     * @param \Phpdup\Index\SymbolIndex|null  $symbols forced-symbol index (item 3.4)
     * @param PipelineState|null              $state   per-run state; when given (the
     *                                                 production path from iter()), the
     *                                                 master-side ML client is written
     *                                                 onto $state->mlPairClient so
     *                                                 formClusters() can read the
     *                                                 connection status after clustering.
     */
    private function buildClusterer(\Phpdup\Cli\Config $config, ?\Phpdup\Index\SymbolIndex $symbols = null, ?PipelineState $state = null): Clusterer
    {
        // once-S70 design (surface at 1.8): summary.ml_status reports the
        // MASTER-side client (worker-side dials in the fork zone never
        // cross back over the scalar row wire; the field's semantics are
        // honestly that narrow). shell-S19 (php-dup-finder-shell-020):
        // the client rides the run's PipelineState instead of a
        // stage-instance property — per-run connection state belongs
        // with the per-run state, so a stage object held across runs
        // cannot leak one run's client into another's status read. The
        // optional $state param keeps the reflection callers that build
        // a bare Clusterer (no run) working unchanged.
        $mlPairClient = $config->mlPairUrl !== ''
            // once-S08 (once-024): the opt-in flag was admitted at the
            // Config door but never reached this client, so an explicitly
            // allowed loopback sidecar still refused at the dial gate and
            // the run died silent ('idle' status, zero accepts).
            ? new \Phpdup\Ml\MlPairClient(
                baseUrl: $config->mlPairUrl,
                allowPrivate: $config->mlPairAllowPrivate,
            )
            : null;
        if ($state !== null) {
            $state->mlPairClient = $mlPairClient;
        }
        return new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(new EditCostModel($config->tedWeights), $config->fingerprintIdsUnnumbered()),
            similarityThreshold: $config->similarityThreshold,
            treeThreshold: $config->treeThreshold,
            maxDocumentFrequency: $config->maxDocumentFrequency,
            exactOnly: $this->exactOnly,
            optionalBlocksEnabled:    $config->optionalBlocksEnabled,
            containmentThreshold:     $config->optionalBlocksContainment,
            optionalBlocksMinOverlap: $config->optionalBlocksMinOverlap,
            irScoring:                $config->scorer === 'ir',
            irThreshold:              $config->irThreshold,
            mlPairClient:             $mlPairClient,
            mlPairThreshold:          $config->mlPairThreshold,
            // Item 1.4 (§5b): split knobs — same constants the cache
            // config-key binds on, one source of truth.
            splitClusters:            Clusterer::DEFAULT_SPLIT_CLUSTERS,
            minSplitSize:             Clusterer::DEFAULT_MIN_SPLIT_SIZE,
            // phpver-fix: ids are minted scan-relatively; the roots come
            // straight from the run's configured paths.
            scanRoots:                $config->paths,
            // §5a R-4 candidate guard (see Clusterer ctor): live only in
            // un-numbered mode; injects the numbered run's candidate
            // stream so no pair today's run would even consider can be
            // lost to df-cap concentration.
            unnumberedCandidateGuard: $config->fingerprintIdsUnnumbered(),
            candidateGuardNgramSize:  $config->ngramSize,
            // Item 1.2: root-only TED-size cap (config file 'max_ted_size').
            maxTedSize:               $config->maxTedSize,
            // Item 0.5 (F3): mass-bound filter escape hatch (config file
            // 'candidate_mass_filter', root-only). Both scoring engines
            // consume the SAME parent-side candidate stream (the fork zone
            // only scores dispatched pairs), so this stance cannot fork
            // verdicts — the twin law holds by placement.
            candidateMassFilter:      $config->candidateMassFilter,
            // Item 3.4 (S4): forced-symbol injection (null = stream
            // unchanged; ClusterStage builds it when symbols_forced arms).
            forcedSymbols:            $symbols,
            // once-S163 (ruling 2b): opt-in LSH/Bloom candidate tier
            // (false = stream byte-identical; Clusterer builds both tier
            // indexes itself when armed — no stage-side construction).
            lshTier:                  $config->lshTier,
            // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b):
            // armed by the scorer value alone; the threshold rides the
            // internal default (Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD
            // — no config key, no CLI flag, per the plan direction).
            behaviouralScoring:       $config->scorer === 'behavioural',
        );
    }

    /**
     * Drive candidate generation and pair scoring as a stream of bounded
     * resident windows (once-S33, php-dup-finder-once-037 — the scale guard
     * made real). Yields Stage::Clustering for cooperative scheduling;
     * counters ride $state and scored edges are stored in $state->edges.
     *
     * Before this step the shipped CLI materialized the ENTIRE candidate-pair
     * list here (iterator_to_array) before scoring a single pair. The
     * pair-count budget inside {@see Clusterer::generateCandidatePairs()}
     * throws at pair number (budget+1), so a storm run had to grow the
     * resident list to exactly that budget first: at the production default
     * (60M pairs, ~230 bytes per tuple) that is ~14 GB. QA-H1's vendor-scale
     * corpus (80,716 blocks) died OOM exit 255 before the guard could count
     * that far — the loud halt was only audible on a box with a budget-sized
     * spare RAM, which is what made the advertised guard decorative for the
     * dominant cost. The finding's prescription, implemented here: stream the
     * pairs at seeding time so the budget counts BEFORE materialization.
     *
     * The generator is now drained into a resident window of at most
     * max({@see CANDIDATE_WINDOW}, {@see PARALLEL_MIN_PAIRS}) pairs; the
     * window is scored (fork pool or serial chunk loop — the same
     * PairScoreWorker, the same 256-pair task units, the same YIELD_EVERY
     * pump and shell-042 cancel blocks as the old batch path), released, and
     * refilled. Resident candidate memory is O(min(budget, window)):
     *   - a breach at or below the window (every `--candidate-budget` value
     *     under 262,144 — including the once-037 acceptance storm of a
     *     4,000-block family at budget 50,000) throws during the FIRST fill,
     *     before a single pair is scored, exactly like the old pre-scoring
     *     generation halt;
     *   - a breach above the window throws the moment generation reaches
     *     budget+1; earlier windows were already scored (the interleaving
     *     tax of streaming), while memory still never outruns the window.
     *     Wall-clock protection for that class is engine-S10's aggregate
     *     APTED budget on the serial engine — its fork-twin transport row
     *     lives in src/Parallel/*, outside this step's locks (lane report).
     *   - every corpus that COMPLETES under the budget scores the exact same
     *     pairs in the exact same 256-unit order: windows are consecutive
     *     prefixes of one deterministic stream (byte-identity pinned in
     *     GenerationBudgetTest; edge arrival-order independence per the
     *     engine-S11 permutations law).
     *
     * @return \Generator<int, mixed>
     */
    private function scoreCandidateWindows(Clusterer $clusterer, BlockIndex $index, \Phpdup\Cli\Config $config, PipelineState $state, OutputInterface $output): \Generator
    {
        $stream = $clusterer->generateCandidatePairs(
            $index,
            $output,
            // Config 0 is the documented "unlimited" sentinel (--candidate-budget 0);
            // any positive value arms the guard at exactly that pair count.
            $state->config->candidateBudget === 0
                ? Clusterer::UNLIMITED_CANDIDATE_PAIRS
                : $state->config->candidateBudget,
        );

        $state->debug($output, sprintf('clustering: building n-gram inverted index for %d blocks [%s]', count($state->blocks), MemoryDebug::getMemoryUsage()));

        $window = max(1, $this->candidateWindow);
        // The decision to go parallel needs the same threshold the batch path
        // compared against the FINAL total. Until the stream closes (or the
        // buffer proves ≥ PARALLEL_MIN_PAIRS) the total is unknown, so the
        // first fill runs until generation completes or the buffer reaches
        // the threshold — whichever comes first. With the production window
        // (≥ threshold) this degenerates to exactly one window, byte-for-byte
        // the old "count first, then decide" arithmetic.
        $fillCeil = max($window, self::PARALLEL_MIN_PAIRS);

        /** @var list<array{0: string, 1: string}> $pending */
        $pending = [];
        $generationDone = false;
        $decided = false;
        $useParallel = false;
        $workers = $config->workers > 0 ? $config->workers : WorkerPool::detectCpuCount();
        $scoreWorker = null;
        $pool = null;
        $sinceYield = 0;
        $tCluster = microtime(true);
        $lastDebugOutput = microtime(true);

        while (!$generationDone) {
            // ————————————————————————— fill one resident window —————————————————————————
            // A budget breach raises CandidateBudgetException right here, at
            // seeding time, mid-fill: the (budget+1)-th generated pair never
            // enters $pending, and the list never grows past the window.
            while (true) {
                if (!$stream->valid()) {
                    $generationDone = true;
                    break;
                }
                // Generator::current() is typed TValue|null by the engines
                // (it answers null on a closed iterator); valid() was just
                // true, so the pair is there — the belt keeps the shape
                // honest for static analysis.
                $pair = $stream->current();
                if (!is_array($pair)) {
                    $generationDone = true;
                    break;
                }
                $pending[] = $pair;
                $state->candidatePairs++;
                $stream->next();
                if (count($pending) >= $fillCeil) {
                    break;
                }
            }

            if (!$decided) {
                $decided = true;
                $state->debug($output, sprintf('clustering: generated %d candidate pairs [%s]', $state->candidatePairs, MemoryDebug::getMemoryUsage()));
                $state->scoredPairs = 0;
                if ($state->candidatePairs === 0) {
                    // The batch path announced (0, 0) to the listener and then
                    // skipped the whole scoring block silently; same shape here.
                    $this->listener->onPairScored(0, 0);
                    return;
                }
                $this->listener->onPairScored(0, $state->candidatePairs);
                $state->edges = []; // the batch path reset the edge slate here (scorePairs)
                $useParallel = $state->candidatePairs >= self::PARALLEL_MIN_PAIRS && $workers > 1 && WorkerPool::isAvailable();
                $state->currentTask = $this->chooseScoringTask($state, $output, $useParallel, $workers, $generationDone);
                $state->debug($output, sprintf(
                    'clustering: scoring began at %s [%s]',
                    date('H:i:s'),
                    MemoryDebug::getMemoryUsage(),
                ));
                yield Stage::Clustering;
            }

            // ————————————————————— score this resident window —————————————————————
            $scoreWorker ??= new PairScoreWorker(
                index: $index,
                similarityThreshold: $config->similarityThreshold,
                treeThreshold: $config->treeThreshold,
                optionalBlocksEnabled: $config->optionalBlocksEnabled,
                containmentThreshold: $config->optionalBlocksContainment,
                optionalBlocksMinOverlap: $config->optionalBlocksMinOverlap,
                irScoring: $config->scorer === 'ir',
                irThreshold: $config->irThreshold,
                mlPairUrl: $config->mlPairUrl,
                mlPairThreshold: $config->mlPairThreshold,
                // Item 1.1 (§5a): the parallel twin must see the exact same
                // label mode the serial Clusterer gets, or clusters fork
                // with worker count (the classic heisenbug class).
                unnumbered: $config->fingerprintIdsUnnumbered(),
                // Item 1.2: same twin law for the TED-size cap — serial and
                // fork-zone scoring must gate the identical pairs identically.
                maxTedSize: $config->maxTedSize,
                // shell-004: same twin law for the TED cost model — before
                // this the fork zone hardcoded 'default' while buildClusterer
                // (above) honoured --ted-weights, so a non-default model made
                // edge scores fork with worker count.
                tedWeights: $config->tedWeights,
                // once-S08: same twin law for the ML opt-in — before this
                // the fork-zone client hardcoded allowPrivate:false while
                // buildClusterer (above) could admit a loopback sidecar, so
                // parallel scoring silently idled where serial scored.
                mlPairAllowPrivate: $config->mlPairAllowPrivate,
                // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b):
                // same twin law as the IR arm above — the fork scorer the
                // CLI always uses must arm exactly where the serial
                // Clusterer arms, or behavioural edges fork with the lane.
                // Threshold rides the internal default (no config key).
                behaviouralScoring: $config->scorer === 'behavioural',
            );

            if ($useParallel) {
                // once-S33: the pool's task transport is per-array — the
                // streamed shape re-pools per window (worker forks are the
                // price of the bounded list; the pair results are identical:
                // each worker scores its 256-unit chunks exactly as before).
                $pool ??= new WorkerPool(workers: $workers);
                $task = static function (array $pairs) use ($scoreWorker): \Generator {
                    foreach (array_chunk($pairs, 256) as $chunk) {
                        $scored = $scoreWorker->score($chunk);
                        yield ['__progress' => count($chunk)];
                        foreach ($scored as $edge) {
                            yield $edge;
                        }
                    }
                };
                // shell-S12 (shell-041): the pool polls state->isCancelled()
                // between select wake-ups, so a stall during scoring no
                // longer waits for the next arriving record to abort.
                $cancel = static function () use ($state): bool {
                    return $state->isCancelled();
                };
                foreach ($pool->runStreaming($pending, $task, $cancel) as $row) {
                    if (is_array($row) && isset($row['__progress'])) {
                        $state->scoredPairs += (int)$row['__progress'];
                    } else {
                        /** @var array{0: string, 1: string, 2: float, 3: string} $row */
                        $state->edges[] = $row;
                    }
                    if (++$sinceYield >= self::YIELD_EVERY) {
                        $sinceYield = 0;
                        // shell-042 (aborted-run accounting): breaking at this
                        // yield boundary abandons the remaining streamed rows;
                        // scoredPairs/edges can fall short of candidatePairs on
                        // an aborted run. Partial report by design.
                        if ($state->isCancelled()) {
                            break;
                        }
                        $this->updateScoringProgress($state, $output);
                        yield Stage::Clustering;
                    }
                    $this->emitHeartbeat($state, $output, $tCluster, $lastDebugOutput);
                }
            } else {
                $batchSize = 256;
                foreach (array_chunk($pending, $batchSize) as $chunk) {
                    foreach ($scoreWorker->score($chunk) as $edge) {
                        $state->edges[] = $edge;
                    }
                    $state->scoredPairs += count($chunk);
                    $sinceYield += count($chunk);
                    if ($sinceYield >= self::YIELD_EVERY) {
                        $sinceYield = 0;
                        // shell-042 (aborted-run accounting): breaking at this
                        // yield boundary abandons the remaining chunks;
                        // scoredPairs/edges can fall short of candidatePairs on
                        // an aborted run. Partial report by design.
                        if ($state->isCancelled()) {
                            break;
                        }
                        $this->updateScoringProgress($state, $output);
                        yield Stage::Clustering;
                    }
                    $this->emitHeartbeat($state, $output, $tCluster, $lastDebugOutput);
                }
            }

            // Release the resident window before the next fill: this is where
            // the once-037 memory bound actually lands — the old code carried
            // every pair from generation to formClusters.
            $pending = [];

            // shell-042 (same aborted-run law, one notch out): the batch path
            // had nothing left to abandon once its single loop broke — the
            // windowed path must NOT refill-and-rescore after a cancel slipped
            // between windows, or aborting stops meaning "stop scoring".
            if ($state->isCancelled()) {
                break;
            }

            // A closed stream ends the loop through the while condition.
        }

        $this->listener->onPairScored($state->candidatePairs, $state->candidatePairs);
    }

    /**
     * One-time scoring-mode announcement (debug line + currentTask label).
     *
     * The batch path knew the final total here; the windowed path may decide
     * mid-generation, so an unfinished stream labels the count as a lower
     * bound ("<N>+"). For every corpus that fits one window (everything the
     * tool completes today at these sizes, incl. all golden suites) the
     * strings are byte-identical to the old ones.
     */
    private function chooseScoringTask(PipelineState $state, OutputInterface $output, bool $useParallel, int $workers, bool $generationDone): string
    {
        $known = $state->candidatePairs;
        $countLabel = $generationDone ? (string)$known : $known . '+';
        if ($useParallel) {
            $pairsPerWorker = (int)ceil($known / $workers);
            $msg = sprintf(
                'clustering: starting parallel scoring: %s pairs across %d workers (~%d pairs/worker) [%s]',
                $countLabel,
                $workers,
                $pairsPerWorker,
                MemoryDebug::getMemoryUsage(),
            );
        } else {
            $fallbackReason = $workers <= 1
                ? 'workers <= 1'
                : (!WorkerPool::isAvailable() ? 'pcntl not available' : 'candidate pairs < 64');
            $msg = sprintf(
                'clustering: starting serial scoring (%s): %s pairs [%s]',
                $fallbackReason,
                $countLabel,
                MemoryDebug::getMemoryUsage(),
            );
        }
        $state->debug($output, $msg);

        return $useParallel
            ? sprintf('Scoring %s candidate pairs across %d workers', $countLabel, $workers)
            : sprintf('Scoring %s candidate pairs', $countLabel);
    }

    private function updateScoringProgress(PipelineState $state, OutputInterface $output): void
    {
        $denom = max(1, $state->candidatePairs);
        $state->stageProgress = min(0.95, $state->scoredPairs / $denom);
        $state->sampleMemory();
        $this->listener->onPairScored($state->scoredPairs, $state->candidatePairs);
        $state->currentTask = sprintf(
            'Scoring candidate pairs (%d / %d)',
            $state->scoredPairs, $state->candidatePairs,
        );
    }

    private function emitHeartbeat(PipelineState $state, OutputInterface $output, float $tCluster, float &$lastDebugOutput): void
    {
        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            $now = microtime(true);
            if ($now - $lastDebugOutput >= 5.0) {
                $lastDebugOutput = $now;
                $elapsed = round($now - $tCluster, 1);
                $denom = max(1, $state->candidatePairs);
                $pct = $state->scoredPairs > 0
                    ? sprintf(' (%.1f%%)', 100 * $state->scoredPairs / $denom)
                    : '';
                $state->debug($output, sprintf(
                    'clustering: scoring heartbeat%s | %d / %d pairs | %s elapsed [%s]',
                    $pct,
                    $state->scoredPairs,
                    $state->candidatePairs,
                    $elapsed . 's',
                    MemoryDebug::getMemoryUsage(),
                ));
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string, 2: float, 3: string}> $edges
     */
    private function formClusters(array $edges, Clusterer $clusterer, BlockIndex $index, PipelineState $state, OutputInterface $output, float $tCluster, ?ClusterCache $clusterCache): void
    {
        if ($state->isCancelled()) {
            return;
        }

        $state->debug($output, sprintf('clustering: forming clusters from %d edges [%s]', count($edges), MemoryDebug::getMemoryUsage()));
        /** @var list<array{0: string, 1: string, 2: float, 3: string}> $edges */
        $state->clusters = $clusterer->cluster($index, $edges);
        // 1.8 carrier: what the master's ML machinery ended the run as
        // (off/idle/reachable/unreachable), null when no client was wired
        // (no ml_pair_url, or a cluster-cache replay that never scored).
        // shell-S19: the client rides $state (no stage-instance carrier).
        $state->mlConnectionStatus = $state->mlPairClient?->connectionStatus();
        $state->timings['cluster'] = microtime(true) - $tCluster;
        $state->currentTask = sprintf('Built %d clusters', count($state->clusters));

        if ($clusterCache !== null) {
            $clusterCache->save($state->blocks, $state->clusters);
        }

        if ($this->maxMemoryMb > 0) {
            $rssMb = (int)floor(memory_get_peak_usage(true) / (1024 * 1024));
            if ($rssMb > $this->maxMemoryMb) {
                $output->writeln(sprintf(
                    "<comment>phpdup: peak RSS %d MB exceeded --max-memory=%d during clustering. Consider --exact-only.</comment>",
                    $rssMb, $this->maxMemoryMb,
                ));
            }
        }
    }

    /**
     * Expand $state->files to include all files that share n-gram
     * fingerprints with the --diff-base changed files (the "clone cohort"),
     * and return the run's block index — already narrowed to the cohort.
     *
     * shell-S27 (php-dup-finder-shell-028): the cohort verdicts are defined
     * over the FULL corpus (a related file earns its seat by sharing grams
     * with the changed files' blocks), so the expansion needs a full
     * inverted index — but it used to get one the wasteful way: a throwaway
     * BlockIndex built over every scanned block, its own inverted build,
     * then a SECOND fresh BlockIndex over the filtered set in iter() anyway
     * — two full-corpus add-walks and two three-view structures where one
     * does both jobs. Now: build the ONE index over $state->blocks BEFORE
     * filtering, derive every verdict against it (candidatesFor + the
     * id-keyed file lookup), then filter $state->blocks and narrow the SAME
     * index in place (BlockIndex::retain keeps the three views' insertion
     * order and drops emptied hash buckets, so the trims are
     * indistinguishable from the old fresh build over the filtered array —
     * pinned by the diff-base JSON byte-identity and the ordering-behaviour
     * legs in ClusterStageTest).
     *
     * Returns null when there is nothing to expand (the empty-corpus
     * guard); the caller then takes the plain buildIndex() — the shape the
     * old code produced for that guard too.
     */
    private function expandToCloneCohort(PipelineState $state, OutputInterface $output): ?BlockIndex
    {
        $diffBaseFiles = $state->diffBaseFiles;
        if ($diffBaseFiles === null || $diffBaseFiles === []) {
            return null;
        }

        $diffBaseFileSet = array_flip($diffBaseFiles);

        // Collect fingerprints from all blocks in diffBaseFiles.
        // We need the inverted index built from ALL blocks to find
        // files that share fingerprints with these.
        $allBlocks = $state->blocks;
        if ($allBlocks === []) {
            return null;
        }

        // The run's ONE BlockIndex, built over the pre-filter corpus: it
        // serves every cohort verdict here and becomes the published index
        // after the in-place trim below (no tmpIndex, no second build).
        $index = $this->indexBlocks($allBlocks);

        // One inverted index over it, for the verdicts only — the
        // candidate-stream inverted build is the engine's own leg
        // (Clusterer::generateCandidatePairs, engine-S37's injection note).
        $inverted = new \Phpdup\Index\NgramInvertedIndex();
        $inverted->build($index);

        // Find all block IDs that share n-grams with diffBaseFiles blocks.
        $cohortBlockIds = [];
        foreach ($allBlocks as $b) {
            if (!isset($diffBaseFileSet[$b->file])) {
                continue;
            }
            $candidates = $inverted->candidatesFor($b, $state->config->maxDocumentFrequency);
            foreach ($candidates as $candidateId) {
                $cohortBlockIds[$candidateId] = true;
            }
        }

        // Collect all file paths from the candidate blocks — id-keyed
        // lookup against the same single index (the old tmpIndex leg).
        $cohortFiles = $diffBaseFiles; // Start with the changed files.
        foreach (array_keys($cohortBlockIds) as $blockId) {
            $block = $index->get($blockId);
            if ($block !== null && !isset($diffBaseFileSet[$block->file])) {
                $cohortFiles[] = $block->file;
            }
        }

        // Deduplicate and update $state->files.
        $cohortFiles = array_values(array_unique($cohortFiles));
        $state->files = $cohortFiles;

        // In-place filter: the block list and the single index narrow to
        // the cohort together, so every downstream consumer (SymbolIndex,
        // generateCandidatePairs, cluster(), ReportStage via $state->index)
        // sees exactly the cohort-only index the old fresh build handed
        // them. $index->all() is the insertion-order survivor list the old
        // $filteredBlocks loop collected, one walk instead of two.
        $cohortFileSet = array_flip($cohortFiles);
        $inCohort = static fn (Block $b): bool => isset($cohortFileSet[$b->file]);
        $index->retain($inCohort);
        $state->blocks = $index->all();

        $addedCount = count($cohortFiles) - count($diffBaseFiles);
        $state->debug($output, sprintf(
            'clustering: clone cohort expanded from %d changed files to %d total files (+%d sharing fingerprints)',
            count($diffBaseFiles),
            count($cohortFiles),
            $addedCount,
        ));
        $output->writeln(sprintf(
            "<info>phpdup</info> clone cohort: %d changed + %d related = %s total",
            count($diffBaseFiles),
            $addedCount,
            CountPhrase::files(count($cohortFiles)),
        ));

        // Publish after the cohort lines — the old flow emitted the
        // 'built block index' debug exactly here (expand, then build).
        $this->publishIndex($state, $index, $output);

        return $index;
    }
}
