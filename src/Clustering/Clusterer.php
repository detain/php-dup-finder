<?php
declare(strict_types=1);

namespace Phpdup\Clustering;

use Phpdup\Clustering\MatchTier;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Index\BloomCandidateIndex;
use Phpdup\Index\LshIndex;
use Phpdup\Index\NgramInvertedIndex;
use Phpdup\Index\SymbolIndex;
use Phpdup\Ml\BatchPairScorer;
use Phpdup\Ml\MlClient;
use Phpdup\Ml\MlPairClient;
use Phpdup\Ml\PairScorer;
use Phpdup\Reporting\FindingId;
use Phpdup\Semantic\ControlFlowGraph;
use Phpdup\Similarity\BehaviouralSimilarity;
use Phpdup\Similarity\ContainmentSimilarity;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;
use Phpdup\Util\MemoryDebug;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Two-phase clustering:
 *
 *   1. Hash buckets — blocks with identical structuralHash form an
 *      exact-clone cluster. No similarity computation needed; cheap.
 *
 *   2. Near-duplicate edges — for each block, pull candidates from the
 *      n-gram inverted index (rare-gram filter) and score each by
 *      Jaccard. A pair at or above similarityThreshold is refined by
 *      bounded tree-edit-distance: confirming above treeThreshold it
 *      becomes a 'jaccard'-tier edge weighted min(jac, ted); refuted,
 *      it is no longer dead (engine-S15) — the genuinely different
 *      IR / behavioural / ML lenses still weigh it, while the bag-subset
 *      containment arm stays reserved for Jaccard-rejected pairs
 *      (a tree refutation must not be reversed by the same bag
 *      evidence that gated the pair in). Survivors become
 *      similarity edges; union-find + the medoid-ball split form
 *      clusters. Phase-1 exact buckets are re-added unless an emitted
 *      exact cluster already carries the whole bucket (engine-S15,
 *      php-dup-finder-engine-054).
 *
 * If a non-null `edges` parameter is passed to `cluster()`, phase 2
 * pair scoring is skipped and the supplied edges are used directly —
 * this is the integration point for the parallel pair-scoring path.
 */
final class Clusterer
{
    private readonly ContainmentSimilarity $containment;
    private readonly ?BehaviouralSimilarity $behavioural;

    /**
     * @param list<string> $scanRoots configured scan roots for id minting (ClusterStage passes Config::$paths)
     */
    public function __construct(
        private readonly JaccardSimilarity $similarity,
        private readonly TreeEditDistance $tree,
        private readonly float $similarityThreshold = 0.80,
        private readonly float $treeThreshold = 0.85,
        private readonly float $maxDocumentFrequency = 0.01,
        private readonly bool $exactOnly = false,
        // Type-3 "near-subset" detection: when Jaccard fails but the smaller bag is
        // contained in the larger above this threshold AND the size ratio between
        // them is above minOverlap, accept the pair anyway. Disabled = legacy
        // Jaccard-only behaviour.
        private readonly bool $optionalBlocksEnabled = true,
        private readonly float $containmentThreshold = 0.85,
        private readonly float $optionalBlocksMinOverlap = 0.6,
        // IR-tier (option 5 of the retired ORM/DB-semantic-dedup plan;
        // cascade wiring documented in docs/algorithms/clustering.md):
        // when enabled, after the AST-level Jaccard / TED / containment
        // chain rejects a pair, fall back to multiset-Jaccard over the
        // pre-computed IR token bags ({@see Block::$irBag}). Pairs at
        // or above $irThreshold emit edges weighted by the IR
        // similarity. The IR bag is null when lifting failed for
        // either block; in that case the IR tier is silently skipped
        // (per the plan's risk-mitigation note).
        private readonly bool $irScoring = false,
        private readonly float $irThreshold = 0.85,
        // ML pair-tier (option 6). When non-null, the very last
        // chance for a pair to form an edge: phpdup posts the
        // PairFeatures vector to the configured /score-pair sidecar
        // and accepts pairs at or above $mlPairThreshold. The
        // sidecar returns null on transport failure so unavailability
        // never breaks the run; this is the same fail-graceful
        // contract as the IR lifter (per the plan's risk-mitigation
        // note).
        private readonly ?PairScorer $mlPairClient = null,
        private readonly float $mlPairThreshold = 0.80,
        // Item 1.4 (ruling §5b): single-linkage union-find chains loosely
        // related blocks (the 167-guard storm: one cluster, reported 0.80,
        // first-vs-last members scoring 0.00). When ON (the decided
        // default) each component is partitioned post-union-find by a
        // greedy medoid-ball pass that consumes ONLY the already
        // materialized edges — zero new pair scoring.
        private readonly bool $splitClusters = self::DEFAULT_SPLIT_CLUSTERS,
        private readonly int $minSplitSize = self::DEFAULT_MIN_SPLIT_SIZE,
        // phpver-fix: configured scan roots, threaded to every FindingId
        // mint so member paths enter the hash in scan-relative canonical
        // form — the property that keeps ids portable across machines
        // (golden snapshots are regenerated on runners, not laptops).
        private readonly array $scanRoots = [],
        // Item 1.1 (§5a) R-4 guard. Un-numbering merges identifier
        // variants, which concentrates gram postings: a pair whose
        // numbered bags shared only rare grams can, after the merge,
        // share ONLY grams that cross the max_df cutoff — and then the
        // inverted index never proposes it, an edge that exists today
        // silently disappears (measured: tests/Fixtures/{exact,optional}
        // lose a real containment-accepted pair exactly this way). The
        // guard re-projects the numbered mode's candidate stream into
        // the un-numbered run: scoring stays fully un-numbered (all
        // scores are monotone ≥, so every injected pair is at worst
        // judged on better inputs), while candidate generation can
        // never lose a pair that today's run even considered. The
        // numbered bag species is recomputed here from $block->canonical
        // (cheap, parent-side, once per run) because the live bags were
        // already rewritten by the mode. Inert — byte-identical — when
        // the mode is 'numbered'.
        private readonly bool $unnumberedCandidateGuard = false,
        private readonly int $candidateGuardNgramSize = 5,
        // Item 1.2: node-count cap for the APTED/TED pass. A jaccard-tier
        // pair whose LARGER member exceeds it skips tree judgment entirely
        // and rides on bag similarity alone, stamped MatchTier::JaccardUnverified.
        // Default equals the extraction ceiling, so nothing gates out of the
        // box — every historical score stays byte-identical.
        private readonly int $maxTedSize = self::DEFAULT_MAX_TED_SIZE,
        // engine-010 (engine-S10): AGGREGATE bound on the serial TED tier.
        // maxTedSize caps one pair; it is silent on the family — many
        // just-under-cap near-identical pairs charge their quadratic cost
        // one verdict at a time and together dominate the run (the finding:
        // 397 blocks near the 800-node cap, pairwise scoring exceeded 400 s
        // without finishing). scorePairsSerially accumulates the node
        // product of every pair it actually sends to APTED and halts loudly
        // when the sum would cross this budget. Internal default with NO
        // user-facing flag per the plan's [OWNER] direction: below the
        // budget the scoring is pair-for-pair identical, so every corpus
        // that completes today (measured: this repo's 4,090 blocks charge
        // 715,006 units in total — see TedSizeGateTest) is untouched.
        private readonly int $maxTedCost = self::DEFAULT_MAX_TED_COST,
        // Item 0.5 (F3, improve_logic_info.md §3 "The 80 GB memory story"):
        // the multiset upper-bound pre-test inside candidate generation.
        // Σ_v min(A(v),B(v)) is an exact upper bound on the two bags'
        // intersection, so a pair whose bound cannot reach either scoring
        // threshold can be dropped BEFORE the intersection walk — measured
        // 42-46× fewer scored pairs on the storm corpora, 0 of 640k true
        // edges lost (§3's census; re-proven losslessly in
        // {@see \Phpdup\Tests\Unit\Clustering\CandidateMassFilterTest}).
        // Default ON; the config-only escape key candidate_mass_filter
        // restores the pre-F3 enumeration. The filter
        // is INERT whenever a non-bag lens could still mint an edge for a
        // killed pair — IR scoring, the behavioural tier or the ML sidecar
        // (§3's bound is about
        // the ngram bags only) — and guard-injected pairs bypass it (R-4:
        // pairs the numbered lane alone proposes enter untested; the
        // injection dedup uses the RAW base list, so a bound-killed base
        // twin is not resurrected — outcome-equal, the scorer judges live
        // bags in both modes and would reject that pair anyway).
        private readonly bool $candidateMassFilter = true,
        // Item 3.4 (--symbols): a built SymbolIndex whose forced pairs are
        // INJECTED into the candidate stream ahead of the natural one. The
        // doc's letter (improve_logic.md:260-261) is "feed these pairs to
        // the comparison regardless of similarity... report the measured
        // similarity": forced pairs bypass the bag/df PREFILTERS (inverted
        // index, maxDocumentFrequency, the F3 mass bound, the fragment
        // suppression rules — none of which they enter through) but NOT the
        // scoring — every forced pair is compared downstream at its real
        // similarity, and a below-floor pair contributes evidence, never an
        // edge. Null (default) = the stream is byte-identical to today's;
        // the parameter is trailing so every existing construction is
        // untouched (§5f trailing-param posture).
        private readonly ?SymbolIndex $forcedSymbols = null,
        // once-S163 (owner ruling 2b): opt-in LSH candidate tier. True:
        // generateCandidatePairs() additionally builds the MinHash band
        // index (LshIndex) and the Bloom-filter index (BloomCandidateIndex)
        // over the same BlockIndex and merges their candidate lists into
        // each block's stream AFTER the base df/F3 lane and the §5a R-4
        // guard merge. Tier pairs bypass the df/F3 doors — they enter
        // through a different door, the guard-injection precedent — but ride
        // the SAME fragment suppression, canonical (lo,hi) key, shared
        // $seen exactly-once map and $candidateBudget in the same loop, so
        // the budget law holds by placement and the scorer judges every
        // pair at its real similarity (evidence, never a forced edge).
        // False (default): neither index is constructed; the stream is
        // byte-identical (§5f trailing-param posture — every existing
        // construction untouched).
        private readonly bool $lshTier = false,
        // engine-S05 (php-dup-finder-engine-004): how many ML-fallthrough
        // candidates the serial lane buffers before one batch flush. The
        // fork lane already amortizes one scoreBatch() per resident window
        // (ClusterStage::CANDIDATE_WINDOW pairs per dispatch); the serial
        // lane used to pay one synchronous round-trip per pair. Chunking
        // mirrors the fork window (DEFAULT_ML_BATCH_CHUNK), and the seam
        // is injectable so the multi-chunk flush law is unit-testable at
        // fixture scale. Trailing param (§5f posture): every existing
        // construction is untouched.
        private readonly int $mlBatchChunk = self::DEFAULT_ML_BATCH_CHUNK,
        // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b): when
        // true, a pair the structural/IR lenses rejected is judged by
        // {@see BehaviouralSimilarity} over the canonical ASTs, with the
        // {@see ControlFlowGraph} shape band armed. Same cascade seat as
        // the IR tier (option 5) above, and the twin of PairScoreWorker's
        // arming flag — BOTH engines emit MatchTier::Behavioural edges
        // weighted by the score. The threshold is an internal default
        // with NO user-facing flag per the plan's [OWNER] direction
        // (the $maxTedCost precedent): a `--scorer=behavioural` run is
        // the entire opt-in. Default OFF: unarmed runs are byte-
        // identical (§5f trailing-param posture — every existing
        // construction untouched).
        private readonly bool $behaviouralScoring = false,
        private readonly float $behaviouralThreshold = self::DEFAULT_BEHAVIOURAL_THRESHOLD,
        // E-22 (php-dup-finder-once-061): byte ceiling for one serial-lane
        // ML batch flush. The count cap (mlBatchChunk) sizes chunks by
        // ENTRIES while the transport caps RESPONSE bytes at
        // {@see MlClient::MAX_RESPONSE_BYTES} — one oversized chunk's
        // answer is refused whole and every pair in it fell back to
        // per-pair dialling (the storm once-S70's latch cannot catch:
        // the endpoint answers, too big). A real MlPairClient's chunks are
        // now additionally flushed when the measured per-pair vector
        // bytes (estimateEntryBytes — same encoding the batch body rides)
        // would push the projected request over this budget, so the
        // response stays under the same ceiling the transport enforces:
        // the floor(cap / min-entry-bytes) page, computed per pair
        // instead of from a corpus-wide minimum. The count cap stays as
        // the ceiling-lane bound and the sizing lane for scorers without
        // a measurable encoding (bare test doubles — their byte estimate
        // is inert 0, keeping engine-S05's chunk-shape pins intact).
        // Trailing param (§5f posture): every existing construction is
        // untouched.
        private readonly int $mlBatchBytes = self::ML_BATCH_BYTE_BUDGET,
    ) {
        if ($this->minSplitSize < 2) {
            throw new \InvalidArgumentException(sprintf(
                'minSplitSize must be >= 2 (a medoid ball needs a medoid plus at least one member); got %d.',
                $this->minSplitSize,
            ));
        }
        if ($this->maxTedSize < 1) {
            throw new \InvalidArgumentException(sprintf(
                'maxTedSize must be >= 1 (0 or negative would gate every TED pair); got %d.',
                $this->maxTedSize,
            ));
        }
        if ($this->maxTedCost < 1) {
            throw new \InvalidArgumentException(sprintf(
                'maxTedCost must be >= 1 (0 or negative would refuse every TED pair); got %d. Use Clusterer::UNLIMITED_TED_COST to disable the guard.',
                $this->maxTedCost,
            ));
        }
        if ($this->mlBatchChunk < 1) {
            throw new \InvalidArgumentException(sprintf(
                'mlBatchChunk must be >= 1 (0 or negative would never fill a batch chunk, starving the flush); got %d.',
                $this->mlBatchChunk,
            ));
        }
        if ($this->mlBatchBytes < 1) {
            throw new \InvalidArgumentException(sprintf(
                'mlBatchBytes must be >= 1 (a zero or negative byte budget would flush every ML chunk before it could hold a pair); got %d.',
                $this->mlBatchBytes,
            ));
        }
        // Fail-loud only when armed: the parameter is dead weight in an
        // unarmed run, and an unarmed construction must stay byte-for-byte
        // the historical object (§5f inertness).
        if ($this->behaviouralScoring
            && (!is_finite($this->behaviouralThreshold)
                || $this->behaviouralThreshold < 0.0
                || $this->behaviouralThreshold > 1.0)) {
            throw new \InvalidArgumentException(sprintf(
                'behaviouralThreshold must be a finite value in [0, 1] (behavioural scores live in [0, 1]) when behavioural scoring is enabled; got %s.',
                var_export($this->behaviouralThreshold, true),
            ));
        }
        $this->containment = new ContainmentSimilarity();
        // Inert-mount doctrine (fix1, mirroring PairScoreWorker's null
        // ternary): an unarmed run constructs NOTHING Tier-4 — neither
        // the scorer, nor its CFG shape band, nor the promoted
        // summarizer/tagger default-args. The scoring arm below gates
        // on this slot, so the null posture and the behaviouralScoring
        // flag decide the same pairs the same way, and ADR-0003's
        // "Default runs never construct either class" is true by
        // construction.
        $this->behavioural = $this->behaviouralScoring
            ? new BehaviouralSimilarity(cfg: new ControlFlowGraph())
            : null;
    }

    /**
     * Item 1.4 (ruling §5b): greedy medoid-ball split of union-find
     * components. Default ON — the single-linkage chain noise IS the bug
     * being fixed; the off-switch exists for bisecting split complaints.
     */
    public const DEFAULT_SPLIT_CLUSTERS = true;

    /**
     * Smallest medoid ball allowed to stand as its own cluster. Balls
     * below the floor dissolve into the residue pool, which re-forms as
     * one cluster under pre-split (single-linkage) semantics — the
     * "tighten the knobs" seam of §5b. At the default 2 the pool only
     * ever collects blocks that had no edge left among the remaining
     * members.
     */
    public const DEFAULT_MIN_SPLIT_SIZE = 2;

    /**
     * Item 1.2: default node-count cap for the APTED/TED pass. 800 is the
     * extraction ceiling (Config::$maxBlockSize default), so NO block can
     * exceed it and the gate is inert at the default — pairs are judged
     * exactly as before, goldens byte-identical. Lowering the cap trades
     * structural certainty for wall time and memory on huge-function
     * corpora. A pinned unit test keeps this value equal to the Config
     * default (candidate-budget precedent).
     *
     * engine-S10 cap-default review (the plan's open owner row: 800 →
     * 300–400?): KEPT AT 800. Three reasons, recorded because the plan
     * flagged the change as customer-feel: (1) §240 does not mandate a
     * golden re-pin, and dropping under the extraction ceiling would flip
     * real near-cap pairs to jaccard-unverified verdicts — a silent,
     * unmandated behaviour change; (2) engine-S09's band + memoization
     * already cut the pre-fix cost point (the old "161 s / 1.2 GB"
     * full-grid figure predates that step — measured post-S09 here: one
     * near-identical 728×734 pair ≈ 2.3 s, no 1.2 GB grid); (3) the
     * residual gap the cap cannot close — many just-under-cap pairs whose
     * SUM runs away — is now bounded by DEFAULT_MAX_TED_COST below, which
     * halts the storm loudly instead of silently downgrading every large
     * pair's verdict. A future owner ruling may still lower this cap; the
     * inertness triangle (Config default == this const == both engines'
     * fallbacks == extraction ceiling) is pinned in
     * {@see \Phpdup\Tests\Unit\Clustering\TedSizeGateTest}.
     */
    public const DEFAULT_MAX_TED_SIZE = 800;

    /**
     * engine-010 (engine-S10): aggregate APTED-cost budget for pair
     * scoring — the per-pair-count twin of MAX_CANDIDATE_PAIRS.
     *
     * once-S39 (php-dup-finder-once-063): the guard reaches BOTH scoring
     * engines now. The serial {@see scorePairsSerially()} has charged it
     * since engine-S10; the fork twin
     * {@see \Phpdup\Parallel\PairScoreWorker::score()} charges the same
     * units at the same program point per worker instance (the in-process
     * twin leg — the CLI serial fallback and the resident-window loop —
     * scores every window through ONE worker, so there the ledger is the
     * exact run-wide aggregate, identical to the serial semantics; under
     * a fork pool each child enforces the full budget on its own slice,
     * the first breach kills the run loudly through the pool's __error
     * transport, and the scope law is documented on the worker).
     *
     * The candidate budget bounds how MANY pairs are enumerated; nothing
     * bounded what they COST: one 47 KB file of 3k nested ifs yielded 397
     * blocks near the 800-node cap, pairwise near-identical, and phase-2
     * scoring exceeded 400 s without finishing (rc=124, RSS flat). Each
     * such pair is at or under maxTedSize, so the per-pair cap sees
     * nothing; the cost is the SUM of the quadratic per-verdict grids.
     *
     * Unit: cumulative NODE-PRODUCT — every pair actually sent to
     * APTED charges size(a)×size(b), the pair's DP grid shape. The
     * accumulation never consults a clock, so scored edges stay a pure
     * function of the corpus (TUI/serve golden-stability law).
     *
     * Sized against measurement, the MAX_CANDIDATE_PAIRS house way: the
     * largest real corpus scanned through this rule on the lane box
     * (phpdup's own src/, 4,090 blocks / 407,377 candidates) charged
     * 715,006 units — a ~140× headroom under this budget; while the
     * finding's storm mass (~78k judged pairs × ~640k units ≈ 5.0e10)
     * sits ~500× ABOVE it and halts at under 0.2% of its enumeration
     * (~187 full-size verdicts ≈ 7–20 min serial wall at the measured
     * 2.3–6 s per cap-size pair). Breaching halts loudly via the shared
     * {@see aggregateBudgetHalt()} text —
     * identical wording from either engine; below it, scoring is
     * pair-for-pair identical to the unguarded loop — every corpus that
     * completes today is untouched.
     */
    public const DEFAULT_MAX_TED_COST = 100_000_000;

    /** Sentinel for {@see $maxTedCost} meaning "no aggregate cap". */
    public const UNLIMITED_TED_COST = PHP_INT_MAX;

    /**
     * Tier-4 (behavioural) acceptance floor — once-S162, owner ruling
     * 2026-12-03 arm b. Internal default with NO CLI flag and NO config
     * key per the plan's [OWNER] direction (the engine-S10 maxTedCost
     * precedent): arming a run is `--scorer=behavioural`, full stop.
     *
     * 0.85 mirrors the strict opt-in posture of the IR tier's internal
     * default (type-4 false-positive risk is materially higher than the
     * structural tiers' — the retired S31a ledger's warning, honoured by
     * the arming gate + this floor). The two scoring engines default to
     * this one constant (PairScoreWorker::score() mirrors
     * Clusterer::scorePairsSerially()); the library seam {@see
     * $behaviouralThreshold} accepts any finite [0, 1] value, validated
     * fail-loud in the constructor when armed.
     */
    public const DEFAULT_BEHAVIOURAL_THRESHOLD = 0.85;

    /**
     * Safety budget on total candidate-pair output of
     * {@see generateCandidatePairs()} (item 0.5 — the pair-COUNT guard).
     *
     * Erratum (E1): this block previously labelled itself the "F3 gen-loop
     * guard". F3 is the Σmin multiset upper-bound filter (improve_logic_info.md
     * §3), a DIFFERENT lever that drops unwinnable pairs before scoring;
     * the budget below only bounds how many pairs the loop may yield at
     * all. With the filter armed the budget counts SURVIVORS (pairs it
     * yields, hence pairs the scorer will be asked to judge) — the storm
     * this guard exists for is exactly the stream the filter shortens.
     *
     * Rare-gram posting unions make pair count quadratic inside a clone
     * family: measured corpora stay at 787-882 pairs/block (18.8M pairs on
     * 23,895 blocks for phlix) while the observed storm hit 2,400-3,400
     * pairs/block and died at 80 GB / ~320M pairs enumerated. The budget
     * caps ENUMERATION at 60M pairs — ~3× the largest corpus ever
     * completed, ~5× below the death zone. Since once-S33 the caller-side
     * resident list no longer rides this number: ClusterStage streams the
     * generator in bounded windows (ClusterStage::CANDIDATE_WINDOW, ~60 MB),
     * so the guard fires at budget+1 pairs WITHOUT needing a budget-sized
     * RAM spare (pre-once-S33 the stage materialized first — the guard was
     * decorative at exactly the sizes it exists for). Breaching the budget
     * halts with a loud {@see CandidateBudgetException} instead of an OOM;
     * below it the enumeration is pair-for-pair identical to the unguarded
     * loop.
     */
    public const MAX_CANDIDATE_PAIRS = 60_000_000;

    /** Sentinel budget for {@see generateCandidatePairs()} meaning "no cap". */
    public const UNLIMITED_CANDIDATE_PAIRS = PHP_INT_MAX;

    /**
     * engine-S05 (php-dup-finder-engine-004): ML-candidate batch size for
     * the SERIAL pair-scoring lane. The fork lane scores each resident
     * window through PairScoreWorker, which collects the window's ML
     * fallthroughs and answers them with ONE scoreBatch() call
     * (amortized HTTP round-trips since option-6 wiring). The serial lane
     * buffered nothing — every fallthrough pair paid its own synchronous
     * /score-pair round-trip. It now chunks fallthroughs at this size,
     * mirroring the fork window: {@see \Phpdup\Pipeline\Stages\ClusterStage::CANDIDATE_WINDOW}
     * is the one window number, and a pinned test keeps the two values
     * equal (drift trap: this const cannot reference ClusterStage without
     * inverting the Pipeline→Clustering dependency edge).
     *
     * E-22 (php-dup-finder-once-061): this count cap alone let a full
     * chunk mint a sidecar answer larger than the transport's response
     * ceiling, and that refusal degraded every pair in the chunk to a
     * per-pair dial. It now bounds only the ceiling-lane entry count;
     * {@see self::ML_BATCH_BYTE_BUDGET} bounds the same flush in bytes.
     */
    public const DEFAULT_ML_BATCH_CHUNK = 262_144;

    /**
     * E-22 (php-dup-finder-once-061): byte budget for one serial-lane ML
     * batch flush — the request the chunk encodes must keep its answer
     * under the transport ceiling, so this is that very constant:
     * {@see MlClient::MAX_RESPONSE_BYTES}. The chunking rule is
     * floor(cap / min-entry-bytes) made per-pair exact: every buffered
     * pair pays its measured vector bytes, so no flush projects a
     * request whose named-form response can exceed the cap (the sidecar
     * answers one verdict entry per requested pair — request and
     * response grow in the same pair count, and the client-side entry
     * bytes bound the vector JSON the request carries; the transport
     * still owns the response-side refusal, paged inside
     * {@see MlPairClient::scoreBatch()} for the fork lane this seam
     * cannot reach).
     */
    public const ML_BATCH_BYTE_BUDGET = MlClient::MAX_RESPONSE_BYTES;

    /**
     * Envelope slack inside {@see self::ML_BATCH_BYTE_BUDGET}: the
     * `{"pairs":[` … `]}` wrapper (12 bytes) plus headroom. Each entry's
     * own separating comma is budgeted with the entry (estimate + 1),
     * so the projected total is never below the real request body the
     * batch encoding will produce.
     */
    private const ML_BATCH_ENVELOPE_RESERVE = 64;

    /**
     * eng-01 (engine-001, once-015): the ONE candidate-budget admission,
     * shared by the near-dup generator lane and the phase-1 exact mint.
     * null = the run's default cap (self::MAX_CANDIDATE_PAIRS); a positive
     * value arms the guard at exactly that pair count; the
     * UNLIMITED_CANDIDATE_PAIRS sentinel disables it. A non-positive value
     * is refused with the identical voice in both lanes — the admission
     * that was inline here is what the exact lane never consulted, and
     * duplicating its wording across the two guards is how a halt message
     * starts to lie about which knob it wants.
     */
    private static function resolveCandidateBudget(?int $maxCandidatePairs): int
    {
        $candidateBudget = $maxCandidatePairs ?? self::MAX_CANDIDATE_PAIRS;
        if ($candidateBudget < 1) {
            throw new \InvalidArgumentException(sprintf(
                'Candidate budget must be >= 1; got %d. Use Clusterer::UNLIMITED_CANDIDATE_PAIRS to disable the guard.',
                $candidateBudget,
            ));
        }
        return $candidateBudget;
    }

    /**
     * Generate the candidate-pair list (a_id, b_id) for parallel scoring.
     *
     * Used when the caller wants to dispatch pair scoring to a worker
     * pool: it builds (or is handed, engine-S37) the inverted index,
     * walks each block's candidates, and yields each pair exactly once
     * (canonicalized so a_id < b_id).
     *
     * Returns a Generator to avoid materializing the full list in memory —
     * honored only if the CONSUMER streams it: ClusterStage's windowed
     * driver (once-S33) scores max(CANDIDATE_WINDOW, PARALLEL_MIN_PAIRS)
     * pairs at a time; a caller that iterator_to_array()s this generator
     * re-introduces the full materialization the guard was made to survive.
     * Deduplication is PERMANENT (engine-S12, php-dup-finder-engine-014):
     * a pair key is emitted at most once for the life of the enumeration.
     * The old SEEN_CAP window cleared the whole map past 200k entries,
     * which resurrected already-emitted pairs, double-counted them
     * against the candidate budget, and let a weaker lane re-report a
     * pair a stronger lane had found — reported match_tier/similarity
     * evidence became arrival-order dependent. The map now holds one
     * entry per emitted pair, so the candidate budget itself — the
     * existing fail-loud guard at pair number budget+1 — bounds its
     * growth; the scored work downstream is charged against the same
     * quantity either way.
     *
     * Output is hard-capped by the candidate budget: yielding pair number
     * $maxCandidatePairs + 1 throws instead. The cap never reorders, skips
     * or duplicates pairs below it, so any run that completes under the
     * guard produces exactly what the uncapped loop would have. The F3
     * mass-bound filter (when armed) does drop pairs below the cap — only
     * ones the scorer provably cannot turn into an edge — so the EMITTED
     * stream stays a subsequence of the unfiltered enumeration and the
     * resulting edge set stays byte-identical to it.
     *
     * @param int|null $maxCandidatePairs total pairs this enumeration may
     *        yield; null = self::MAX_CANDIDATE_PAIRS (use
     *        self::UNLIMITED_CANDIDATE_PAIRS to disable the guard).
     * @param NgramInvertedIndex|null $inverted engine-S37 (PERF-out[third-index-build]):
     *        the injection seam for the diff-cohort chain — a pre-built
     *        rare-gram index for EXACTLY the same block membership and
     *        insertion order as $index (what the self-build branch below
     *        would have produced). Null (default) = self-build, so every
     *        library caller is byte-unchanged. An injected index is used
     *        VERBATIM, never validated: build() fixes the df cap on its own
     *        blockCount and postings never forget an id, so handing an index
     *        built over a since-narrowed BlockIndex (stale postings, looser
     *        cap) would widen the stream — that is the caller's contract
     *        breach, not the engine's (pinned as a demonstration leg in
     *        {@see \Phpdup\Tests\Unit\Clustering\CandidateIndexInjectionTest}).
     *        Census: NgramInvertedIndex::seamCounters()['builds'] (the
     *        shell-S27 observability seam) must not move across an injected
     *        call; the §5a guard lane's own build is outside this seam and
     *        still counts when armed.
     * @return \Generator<array{0:string,1:string}>
     */
    public function generateCandidatePairs(
        BlockIndex $index,
        ?OutputInterface $output = null,
        ?int $maxCandidatePairs = null,
        ?NgramInvertedIndex $inverted = null,
    ): \Generator {
        $totalBlocks = $index->size();
        $candidateBudget = self::resolveCandidateBudget($maxCandidatePairs);
        // engine-S37: the build (and its progress chatter) is the self-build
        // leg only; an injected index rides the enumeration verbatim. The
        // progress callback stays defined for both the self-build here and
        // the §5a guard build below (which this seam never touches).
        $progressCallback = static function (int $indexed, int $total) use ($output): void {
            if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG && $indexed % 5000 === 0) {
                $output->writeln(sprintf('ngram-index: indexed %d / %d blocks [%s]', $indexed, $total, MemoryDebug::getMemoryUsage()));
            }
        };
        if ($inverted === null) {
            if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
                $output->writeln(sprintf('ngram-index: building inverted index for %d blocks [%s]', $totalBlocks, MemoryDebug::getMemoryUsage()));
            }
            $inverted = new NgramInvertedIndex();
            $inverted->build($index, $progressCallback);
        } elseif ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            // engine-S37 census note: the diff-cohort chain proves ONE
            // inverted build per run by reading this line (or the seam
            // counter) — an injected leg never enters the build branch.
            $output->writeln(sprintf('ngram-index: reusing injected inverted index for %d blocks [%s]', $totalBlocks, MemoryDebug::getMemoryUsage()));
        }

        // §5a R-4 guard: build the numbered-bag projection once (parent
        // side; workers only ever score the pair list produced below).
        $guardInverted = null;
        $guardIndex = null;
        if ($this->unnumberedCandidateGuard) {
            $guardIndex = new BlockIndex();
            $fp = new \Phpdup\Fingerprint\NgramFingerprint($this->candidateGuardNgramSize);
            foreach ($index->all() as $b) {
                // Block::$canonical is a non-nullable typed property with no
                // default: `=== null` here was statically dead (the value is
                // either a Node or unset), and on a block that never went
                // through Normalizer the ACCESS itself threw
                // "Error: Typed property Block::$canonical must not be
                // accessed before initialization" — the guard turned its
                // intended skip into a fatal. isset() is the honest shape:
                // false for an uninitialized typed property, never fatal.
                // (engine-023)
                if (!isset($b->canonical)) {
                    continue; // no tree to re-derive the numbered species from
                }
                $view = clone $b;
                $view->ngramBag = $fp->fingerprint($b->canonical);
                $guardIndex->add($view);
            }
            $guardInverted = new NgramInvertedIndex();
            $guardInverted->build($guardIndex, $progressCallback);
        }

        if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            $output->writeln(sprintf('ngram-index: inverted index built [%s]', MemoryDebug::getMemoryUsage()));
            $output->writeln(sprintf('ngram-index: enumerating candidate pairs for %d blocks', $totalBlocks));
        }

        // once-S163 (owner ruling 2b): the opt-in second pair door. Both
        // tier indexes iterate $index->all() in insertion order and return
        // insertion-ordered candidate lists, so the merged stream stays
        // deterministic; the pair-score batch key needs no binding (per-pair
        // verdicts are tier-invariant — the scorer sees the same live bags
        // whichever door proposed the pair). Construction happens ONLY when
        // armed: the default run pays zero here, byte-identical.
        $lsh = null;
        $bloom = null;
        $tierAdds = 0;
        if ($this->lshTier) {
            $lsh = new LshIndex();
            $lsh->build($index);
            $bloom = new BloomCandidateIndex();
            $bloom->build($index);
            if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
                $output->writeln(sprintf('lsh-tier: MinHash band index + Bloom candidate index built for %d blocks [%s]', $totalBlocks, MemoryDebug::getMemoryUsage()));
            }
        }

        // F3 pre-test arming (item 0.5): the bound speaks about the ngram
        // bags only. The IR tier ($irBag token species), the behavioural
        // tier (canonical-AST dataflow overlap) and the ML sidecar
        // (external features) can mint an edge for a pair the bag bound
        // kills — with any of them configured the filter stays INERT (byte-
        // identical pre-F3 enumeration). Guard-injected pairs bypass it too
        // (the §5a R-4 law below); the kill test applies to base candidates.
        $massFilterArmed = $this->candidateMassFilter
            && !$this->irScoring
            && !$this->behaviouralScoring
            && $this->mlPairClient === null;
        $filterKills = 0;
        // Census basis: a kill is one PRE-DEDUP candidate touch, so the kept
        // side of the denominator counts on the same basis — a kept pair that
        // gets a reverse-side re-touch would otherwise drift the total away
        // from what the enumeration actually proposed.
        $filterKeptTouches = 0;

        // Permanent emitted-pair key set (engine-S12). Every yield marks
        // its canonical key here and every lane checks it before yielding,
        // so no pair key ever re-enters the scored stream — the exactly-
        // once law the candidate budget and the first-wins edge map both
        // rest on. One entry per emitted pair bounds growth by the budget
        // (the run's existing fail-loud work cap); the wholesale SEEN_CAP
        // clear this replaces bought its window by forgetting emitted keys
        // and re-emitting them.
        $seen = [];
        $yieldCount = 0;
        $blockNum = 0;

        // Item 3.4 (--symbols): forced pairs ride the stream, not the
        // heuristics. They bypass every prefilter below (that is the whole
        // point — same-name pairs the bag/df doors never open for) but join
        // the SAME scored lane: each yields exactly like a natural pair and
        // is judged by the regular scoring pass at its real similarity.
        // Yielded FIRST so the ON-stream has a deterministic sorted prefix;
        // they share the base $seen map, so a pair the natural stream would
        // also propose is consumed once at its forced slot (outcome-equal,
        // budget counts each pair once). Forced pairs are named-declaration
        // pairs only — the fragment suppression rules can never apply to
        // them — and they are not touched by the F3 bound (a bound kill is
        // a prefilter, which the doc explicitly overrides for this lane).
        if ($this->forcedSymbols !== null) {
            $forcedRows = $this->forcedSymbols->forcedPairs();
            if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG && $forcedRows !== []) {
                $output->writeln(sprintf('symbols: injecting %d forced candidate pairs', count($forcedRows)));
            }
            foreach ($forcedRows as [$lo, $hi]) {
                $key = $lo . '|' . $hi;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $yieldCount++;
                if ($yieldCount > $candidateBudget) {
                    // engine-024 honesty: the sweep has not enumerated a block
                    // yet ($blockNum is 0 here), so the block-census template
                    // would report a meaningless "0 of N blocks (0.0%)" halt.
                    // This overflow is forced-lane arithmetic — count the
                    // forced pairs instead.
                    throw CandidateBudgetException::exceededForced(
                        $candidateBudget,
                        $yieldCount - 1,
                        count($forcedRows),
                    );
                }
                yield [$lo, $hi];
            }
        }

        // Item 2.1 (R-4-analogous fragment discipline): same-file fragment
        // runs whose line ranges OVERLAP are nested/adjacent windows of one
        // statement list — structure, not duplication evidence. The
        // suppression pass deliberately keeps a falling-support chain apart
        // (5,4,3… sites); merging chain members through the ngram tier
        // (nested bags share most mass) would dilute every row of it. Such
        // pairs therefore never enter the stream. The extent map is built
        // ONLY when the run actually minted fragments — default corpora pay
        // one scan and a null check, and the enumeration is byte-identical.
        // The guard is an exclusion inside the SAME stream: removals only
        // shrink it, so E1's budget/mass-bound subsequence law holds.
        $fragExtent = null;
        $allExtent = null;
        foreach ($index->all() as $b) {
            if ($b->kind === \Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND) {
                $fragExtent = [];
                $allExtent = [];
                break;
            }
        }
        if ($fragExtent !== null) {
            foreach ($index->all() as $b) {
                $allExtent[$b->id] = [$b->file, $b->range->start, $b->range->end];
                if ($b->kind !== \Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND) {
                    continue;
                }
                $fragExtent[$b->id] = [$b->file, $b->range->start, $b->range->end, $b->fragmentKey];
            }
        }

        foreach ($index->all() as $a) {
            $blockNum++;
            $own = null;
            if ($massFilterArmed) {
                $own = $inverted->candidatesWithSharedMass($a, $this->maxDocumentFrequency);
                $candidates = $own['ids'];
                // F3 kill lane runs over the BASE suggestions only; the
                // guard merge below dedups against the RAW base list, so a
                // bound-killed base twin is not resurrected through the
                // numbered lane. That is outcome-equal, not a loss: the
                // scorer judges live bags in BOTH modes, so a pair the
                // bound kills fails the scorer's own gates too — the kill
                // removes a verdict the run would only have reconfirmed.
                // The bypass that matters is preserved exactly: pairs the
                // base never proposed (the numbered-lane-only class R-4
                // exists for) enter untested at their guard slot.
                $kept = [];
                foreach ($candidates as $i => $bid) {
                    if ($this->massBoundAllows($a, $own, $i, $index)) {
                        $kept[] = $bid;
                    } else {
                        $filterKills++;
                    }
                }
                $filterKeptTouches += count($kept);
                $guardDedup = $candidates;
                $candidates = $kept;
            } else {
                $candidates = $inverted->candidatesFor($a, $this->maxDocumentFrequency);
                $guardDedup = $candidates;
            }
            if ($guardInverted !== null && $guardIndex !== null) {
                $view = $guardIndex->get($a->id);
                if ($view !== null) {
                    $seenLocal = array_fill_keys($guardDedup, true);
                    foreach ($guardInverted->candidatesFor($view, $this->maxDocumentFrequency) as $gid) {
                        if (!isset($seenLocal[$gid])) {
                            $candidates[] = $gid;
                        }
                    }
                }
            }
            if ($lsh !== null && $bloom !== null) {
                // once-S163 (owner ruling 2b): the tier lanes merge in
                // BEHIND the base list and the guard lane, with the guard's
                // own dedup discipline — the local exclusion basis is the
                // RAW merged id set ($guardDedup carries the pre-kill base
                // when the F3 bound is armed, so a bound-killed base twin
                // is not resurrected through the tier door; outcome-equal
                // per the R-4 comment above, and the shared $seen map keeps
                // global exactly-once regardless). The appended ids then
                // ride the SAME fragment suppression, canonical (lo,hi)
                // split, $seen check and budget count as natural pairs —
                // the budget law holds by placement, the tier never needs
                // its own exceeded() voice.
                $seenLocal = array_fill_keys($guardDedup, true);
                foreach ($candidates as $cid) {
                    $seenLocal[$cid] = true;
                }
                foreach ($lsh->candidatesFor($a) as $tid) {
                    if (!isset($seenLocal[$tid])) {
                        $seenLocal[$tid] = true;
                        $candidates[] = $tid;
                        $tierAdds++;
                    }
                }
                foreach ($bloom->candidatesFor($a) as $tid) {
                    if (!isset($seenLocal[$tid])) {
                        $seenLocal[$tid] = true;
                        $candidates[] = $tid;
                        $tierAdds++;
                    }
                }
            }
            // engine-043: $a->id is invariant across the candidate sweep and
            // the canonical (lo, hi) split is computed ONCE per pair — the
            // old loop ran strcmp three times per candidate (key + two
            // ternaries) inside the hottest generator in the pipeline. The
            // yielded tuple is exactly what the dedup key encodes.
            $aId = $a->id;
            foreach ($candidates as $bid) {
                if ($fragExtent !== null) {
                    $fa2 = $fragExtent[$aId] ?? null;
                    $fb2 = $fragExtent[$bid] ?? null;
                    if ($fa2 !== null && $fb2 !== null) {
                        $ka = $fa2[3];
                        $kb = $fb2[3];
                        // (i) same-file overlapping runs: one list, nested
                        // windows — structure, never duplication evidence.
                        // (ii) key prefix/suffix nesting: one run literally
                        // extends the other (the §5c nested-family class) —
                        // the suppression pass keeps the chain apart by
                        // design; an ngram edge (nested bags share mass,
                        // ~0.9 here) would re-dilute every row of it.
                        // Exact-key twins ($ka === $kb) stay allowed: that
                        // is the finding.
                        if (
                            ($fa2[0] === $fb2[0] && $fa2[1] <= $fb2[2] && $fb2[1] <= $fa2[2])
                            || str_starts_with($kb, $ka . '~')
                            || str_starts_with($ka, $kb . '~')
                            || str_ends_with($kb, '~' . $ka)
                            || str_ends_with($ka, '~' . $kb)
                        ) {
                            continue;
                        }
                    } elseif ($fa2 !== null || $fb2 !== null) {
                        // (iii) fragment against a same-file host run whose
                        // range it overlaps: the window is a cut OF that
                        // block — the splitComponent machinery already
                        // surfaces the block families; an ngram edge here
                        // only pulls fragments into declaration components
                        // and dilutes the stitched rows.
                        $frag = $fa2 ?? $fb2;
                        $other = $fa2 !== null ? ($allExtent[$bid] ?? null) : ($allExtent[$aId] ?? null);
                        if ($frag !== null && $other !== null
                            && $frag[0] === $other[0] && $frag[1] <= $other[2] && $other[1] <= $frag[2]) {
                            continue;
                        }
                    }
                }
                if (strcmp($aId, $bid) < 0) {
                    $lo = $aId;
                    $hi = $bid;
                } else {
                    $lo = $bid;
                    $hi = $aId;
                }
                $key = $lo . '|' . $hi;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $yieldCount++;
                if ($yieldCount > $candidateBudget) {
                    // Fail loud, not OOM: the (budget+1)-th pair is exactly
                    // where a storm run would otherwise keep growing without
                    // bound. Nothing before this line was reordered or lost.
                    throw CandidateBudgetException::exceeded($candidateBudget, $blockNum, $totalBlocks);
                }
                yield [$lo, $hi];
            }
            if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG && $blockNum % 5000 === 0) {
                $output->writeln(sprintf('ngram-index: processed %d / %d blocks, %d candidates found [%s]', $blockNum, $totalBlocks, $yieldCount, MemoryDebug::getMemoryUsage()));
            }
        }

        if ($output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            $output->writeln(sprintf('ngram-index: enumeration complete, %d candidate pairs found [%s]', $yieldCount, MemoryDebug::getMemoryUsage()));
            if ($this->lshTier) {
                // once-S163 census line, mirroring the symbols injection
                // voice: counts the tier-lane appends (global re-dedup by
                // $seen happens downstream, same basis as the forced lane).
                $output->writeln(sprintf('lsh-tier: injecting %d additional candidate pairs (MinHash bands + Bloom overlap)', $tierAdds));
            }
            if ($massFilterArmed) {
                $touches = $filterKeptTouches + $filterKills;
                $output->writeln(sprintf(
                    'ngram-index: F3 mass-bound filter skipped %d of %d candidate touches (%.1f%%, bound test replaces the intersection walk)',
                    $filterKills,
                    $touches,
                    $touches > 0 ? 100 * $filterKills / $touches : 0.0,
                ));
            }
        }
    }

    /**
     * F3 (item 0.5): relative epsilon on the bound comparisons. Σmin is an
     * integer sum while the thresholds turn it into floats; a pair is killed
     * only when its UPPER BOUND misses every required mass by more than this
     * margin — never on a float hairline. The algebraic boundary of a double
     * with masses of any realistic corpus size sits trillions of ulps inside
     * this slack, so a pair whose true intersection could reach the gate can
     * never be killed by rounding.
     */
    private const BOUND_EPSILON = 1e-9;

    /**
     * The F3 kill test for one base candidate.
     *
     * Mirror of the scorer's acceptance gates over the SAME arithmetic the
     * scoring chain applies (src/Similarity/JaccardSimilarity + the
     * containment arm of scorePairsSerially): a pair can mint an edge only
     * if I/(S−I) ≥ similarityThreshold with S = mass_a + mass_b (the union
     * Σmax equals S−I exactly), or the containment lens is armed with
     * I ≥ containmentThreshold·mass_min ∧ mass_min/mass_max ≥ minOverlap.
     * I is the TRUE multiset intersection; the index hands this method its
     * upper bound ub = min(mass_min, shared + min(skipped_a, skipped_b)).
     * If ub misses every required mass, no I ≤ ub can reach one — the pair
     * is dead under full scoring too, so dropping it here loses no edge.
     * The one bag-blind lane the scorer runs, the exact-hash short-circuit,
     * gets its veto before any kill. KEEP verdicts are never final: kept
     * pairs go to the real scorer exactly as before, so the ON stream's edge
     * set is identical to OFF's by construction, not by trust.
     *
     * @param array{ids: list<string>, shared: list<int>, mass: list<int>,
     *               skipped: list<int>, ownMass: int, ownSkipped: int} $own
     *        the candidatesWithSharedMass() shape; $i indexes it.
     */
    private function massBoundAllows(Block $a, array $own, int $i, BlockIndex $index): bool
    {
        $massA   = $own['ownMass'];
        $massB   = $own['mass'][$i];
        $massMin = min($massA, $massB);
        $massMax = max($massA, $massB);
        $ub      = min($massMin, $own['shared'][$i] + min($own['ownSkipped'], $own['skipped'][$i]));

        $needJ = $this->similarityThreshold * ($massA + $massB) / (1.0 + $this->similarityThreshold);
        if ($ub + self::BOUND_EPSILON * max(1.0, $needJ) >= $needJ) {
            return true; // the Jaccard arm could still accept — let the scorer decide
        }

        if ($this->optionalBlocksEnabled) {
            $needC = $this->containmentThreshold * $massMin;
            $ratio = $massMax > 0 ? $massMin / $massMax : 0.0;
            if ($ub + self::BOUND_EPSILON * max(1.0, $needC) >= $needC
                && $ratio + self::BOUND_EPSILON >= $this->optionalBlocksMinOverlap
            ) {
                return true; // the containment arm could still accept
            }
        }

        // Bag-blind lane: an exact structuralHash match short-circuits to a
        // 1.0 edge BEFORE any bag comparison in both engines. The index can
        // propose such a pair with bags that under-report the hash (library
        // fixtures do exactly this) — the hash veto outranks the bound.
        $b = $index->get($own['ids'][$i]);
        return $b === null || $a->structuralHash === $b->structuralHash;
    }

    /**
     * Cluster blocks via hash-buckets (exact) then similarity edges (near-duplicate).
     *
     * Phase 2 cluster similarity is computed in O(edges) time via a running
     * per-component minimum maintained during union-find traversal — NOT by
     * re-scanning all member pairs (which would be O(Σk²) for component size k).
     * Pair materialization (Cluster::$pairs) is likewise edge-bucket driven
     * (engine-029): the union pass files every distinct edge under its final
     * union-find root once, and each component emits its pairs from that
     * bucket in O(members + edges) — the old per-component k²/2 member-pair
     * rescan is gone. Emission order is unchanged: (lower member index,
     * higher member index), never edge arrival order.
     *
     * The running minimum is stored in the $componentMinSim array keyed by
     * union-find root. For a new inter-component edge (aId, bId, sim):
     *   - roots $rx and $ry are captured BEFORE union so the pre-union
     *     condition is meaningful.
     *   - newRoot = union($aId, $bId).
     *   - componentMinSim[newRoot] = min(componentMinSim[$rx] ?? 1.0,
     *                                   componentMinSim[$ry] ?? 1.0, sim).
     *
     * For intra-component edges (already same root), the running min is
     * updated in-place: componentMinSim[root] = min(componentMinSim[root], sim).
     *
     * At cluster emission time, similarity = componentMinSim[root] (O(1) lookup)
     * instead of the O(k²) pair-scan that was here before.
     *
     * @param list<array{0:string,1:string,2:float,3:string}>|null $edges  pre-computed
     *        edges from a parallel scoring run; null means score serially.
     * @param int|null $maxCandidatePairs eng-01 (engine-001, once-015): the
     *        SAME candidate-budget quantity {@see generateCandidatePairs()}
     *        bounds the near-dup stream by, now charging the phase-1 exact
     *        mint. Every C(n,2) ladder is counted against one running total;
     *        the bucket whose mint would carry the run past pair number
     *        budget+1 halts with a loud {@see CandidateBudgetException}
     *        BEFORE a single row of its ladder is allocated — the bill is
     *        pure arithmetic (the 16.5 GB rerun died because the old guard
     *        read it only after the materialization). null =
     *        self::MAX_CANDIDATE_PAIRS; UNLIMITED_CANDIDATE_PAIRS disables
     *        the guard — the identical sentinel law as the generator lane.
     *        Below the cap the mint stays pair-for-pair identical: the
     *        guard never reorders, truncates, or skips a bucket that fits.
     * @return list<Cluster>
     * @throws \RuntimeException if a supplied edge references a block id absent from $index
     * @throws CandidateBudgetException if the exact-bucket mint breaches the budget
     */
    public function cluster(BlockIndex $index, ?array $edges = null, ?int $maxCandidatePairs = null): array
    {
        $clusters = [];
        $candidateBudget = self::resolveCandidateBudget($maxCandidatePairs);

        // Phase 1: hash buckets — always done serially, dirt cheap.
        // eng-01: the ladder mint is budget-charged like the near lane's
        // yield stream. $mintedPairs is the running bill; $blocksVisited
        // is the halt census (members of multi-member buckets the sweep
        // considered, the halting bucket included).
        $mintedPairs = 0;
        $blocksVisited = 0;
        foreach ($index->hashBuckets() as $hash => $blocks) {
            $members = count($blocks);
            if ($members < 2) {
                continue;
            }
            // C(n,2) computed WITHOUT minting it — halving before the
            // multiply so the product cannot overflow at any bucket size a
            // machine could physically hold.
            $rows = $members % 2 === 0
                ? intdiv($members, 2) * ($members - 1)
                : $members * intdiv($members - 1, 2);
            $blocksVisited += $members;
            if ($rows > $candidateBudget - $mintedPairs) {
                // Fail loud, not OOM: this bucket owns would-be pair
                // number budget+1 of the minted stream — the exact twin of
                // the near lane's throw at yield budget+1. engine-024
                // honesty: the census counts members the phase-1 sweep
                // considered, so a first-bucket halt still reports an
                // on-sweep position, never a vacuous "0 of N".
                throw CandidateBudgetException::exceeded(
                    $candidateBudget,
                    $blocksVisited,
                    $index->size(),
                );
            }
            $cluster = new Cluster(
                // Item 4.4: the canonical FindingId recipe replaces the old
                // 'X' + bucket-hash-prefix stream — external identity is one
                // content derivation everywhere, mint sites included.
                id: FindingId::forMembers($blocks, $this->scanRoots),
                members: $blocks,
                similarity: 1.0,
                exact: true,
            );
            // output-S30 (owner ruling 2026-12-03, PDD-PD-DETECT-09 CLOSED):
            // the old buildExactPairs() stub kept exact buckets pair-less
            // because no scoring pass ever ran for them — but that made the
            // HIGHEST-confidence class under-count adjacency for every
            // machine consumer. The bucket now mints its own C(n,2) all-pairs
            // ladder, MatchTier::ExactHash at 1.0 (the tier string the score
            // lane already stamps on intra-component exact pairs). Membership
            // legs are untouched by the mint (only $cluster->pairs rides);
            // --exact-only and the full path both emit the ladder.
            $cluster->pairs = $this->mintExactPairs($blocks);
            $clusters[] = $cluster;
            $mintedPairs += $rows;
        }

        if ($this->exactOnly) {
            return $clusters;
        }

        // Phase 2: edges (either supplied externally or computed serially)
        $uf = new UnionFind();
        // engine-S26 (engine-027): dense id registry — every block id gets
        // one int position, seeded in the same walk that populates the
        // union-find. Membership check AND the int-composed pair key below
        // both read this map, so the per-edge string-key/payload copies are
        // gone: the edge tuples arrive ONCE (shared $edges store) and every
        // downstream structure indexes them by position instead of
        // re-boxing the payload.
        /** @var array<string, int> $idRegistry */
        $idRegistry = [];
        foreach ($index->all() as $b) {
            $uf->add($b->id);
            $idRegistry[$b->id] ??= count($idRegistry);
        }
        // engine-S12 first-wins dedup, now as int-composed canonical pair
        // key -> position in the shared $edges list (engine-S26). The
        // key is composed from dense registry positions: one unordered
        // pair maps to exactly one integer key (lo * $registrySize + hi
        // with lo < hi, collision-free because hi < $registrySize), and
        // the per-edge string concatenation the old 'lo|hi' key allocated
        // is gone.
        /** @var array<int, int> $edgeIndexOf */
        $edgeIndexOf = [];

        if ($edges === null) {
            $edges = $this->scorePairsSerially($index);
        }
        $registrySize = count($idRegistry);
        // Accumulate per-component running minimum similarity during union — O(edges).
        // This replaces the O(Σk²) brute-force pair scan that was here before.
        //
        // $componentMinSim[$root] holds the minimum edge similarity seen so far
        // for every edge whose endpoints belong to the component whose current
        // union-find root is $root.  The array is updated in two patterns:
        //
        //   (a) Inter-component edge: roots $rx/$ry are captured BEFORE union()
        //       so we can read the sub-components' existing running minima.
        //       After union() we initialise the new root's entry from the three
        //       candidates: min(componentMinSim[$rx], componentMinSim[$ry], sim).
        //
        //   (b) Intra-component edge: the two nodes are already in the same
        //       component.  union() is still called (its rank logic may change the
        //       stored root) and we update the running min in-place with the
        //       possibly-lower similarity of this new edge.
        //
        // At cluster-emission time similarity is a simple O(1) lookup instead
        // of scanning all O(k²) member pairs in a component of size k.
        $componentMinSim = [];
        foreach ($edges as $i => [$aId, $bId, $sim, $tier]) {
            // engine-049: externally supplied edges are a trust seam — the
            // parallel pair-scoring path (and any future persistent edge
            // store) hands these ids straight to the union-find. An id
            // absent from the index used to hit UnionFind::find()'s
            // unguarded `$this->parent[$x]` read: undefined-array-key
            // warning, then a TypeError through the strict `: string`
            // return, either way poisoning the forest with ""-keyed
            // state. Fail loud at the seam instead — the documented
            // style of this file (cf. the lone-residue LogicException in
            // splitComponent()) — naming the offending id. The $idRegistry
            // is seeded from $index immediately above, so a null position
            // is exactly "absent from the index"; well-formed edge lists
            // (PairScoreWorker mints them from the same-run index today)
            // never notice the guard, goldens included.
            $posA = $idRegistry[$aId] ?? null;
            $posB = $idRegistry[$bId] ?? null;
            $unknown = $posA === null ? $aId : ($posB === null ? $bId : null);
            if ($unknown !== null) {
                throw new \RuntimeException(sprintf(
                    'edge references unknown block id %s: every edge endpoint must be a block present in the index.',
                    $unknown,
                ));
            }
            // Orientation-agnostic int-composed key over the dense id
            // registry (engine-S26): the lo/hi split is now decided by
            // registry position instead of a strcmp string comparison —
            // both are deterministic functions of the unordered pair, so
            // orientation-inverted arrivals still compose the SAME key
            // and the canonicalization property the old string key
            // provided is preserved. An inverted arrival must
            // not silently vanish from the distinct-edge set: since item
            // 1.4, Cluster::$pairs is the medoid-ball splitter's SOLE
            // input, so a dropped edge would be a dropped adjacency.
            // engine-S12 (php-dup-finder-engine-014): a pair key seen
            // twice — any mix of orientations, from any supplier — keeps
            // the FIRST-arrival edge, the law MatchTier's docblock always
            // stated and the old writer contradicted ("keeps the
            // last-arrival edge"). A re-arrival is the same adjacency
            // re-offered, so it is skipped outright: it never overwrites
            // the tier/score evidence, never re-touches the union-find,
            // and never re-charges the running min — which keeps the
            // reported cluster similarity arrival-order-free too. The
            // candidate stream can no longer emit a duplicate key (its
            // dedup set is permanent), so this arm only fires on
            // externally supplied edge lists — the engine-049 trust
            // seam's domain. The stored value is the arrival's position in
            // the shared $edges list — the payload is never re-boxed
            // (engine-S26).
            $key = $posA < $posB
                ? $posA * $registrySize + $posB
                : $posB * $registrySize + $posA;
            if (isset($edgeIndexOf[$key])) {
                continue; // first wins (engine-S12 law)
            }
            $edgeIndexOf[$key] = $i;
            // Capture roots BEFORE union so the pre-union condition is meaningful.
            $rx = $uf->find($aId);
            $ry = $uf->find($bId);
            if ($rx !== $ry) {
                // Different components: merge and initialise the running min from
                // both sub-components plus the new edge.
                $minRx = $componentMinSim[$rx] ?? 1.0;
                $minRy = $componentMinSim[$ry] ?? 1.0;
                $uf->union($aId, $bId);
                $newRoot = $uf->find($aId);
                $componentMinSim[$newRoot] = min($minRx, $minRy, $sim);
            } else {
                // Same component already: the earlier union recorded the correct
                // running min, but this edge may have a lower similarity — update it.
                $uf->union($aId, $bId);
                $root = $uf->find($aId);
                $componentMinSim[$root] = min($componentMinSim[$root] ?? 1.0, $sim);
            }
        }

        // engine-029: bucket the materialized edges under their FINAL
        // union-find root once path compression has settled — one find()
        // per distinct edge, O(edges) for the whole corpus. This replaces
        // the per-component k²/2 member-pair rescan buildPairsFromEdges
        // used to run against the edge table directly. engine-S26: the
        // bucket carries the shared-list position, not a payload copy.
        /** @var array<array-key, list<int>> $edgesByRoot */
        $edgesByRoot = [];
        foreach ($edgeIndexOf as $edgePos) {
            $edgesByRoot[$uf->find($edges[$edgePos][0])][] = $edgePos;
        }

        // Components → clusters
        $byComponent = [];
        foreach ($index->all() as $b) {
            $root = $uf->find($b->id);
            $byComponent[$root][] = $b;
        }

        $merged = [];
        // engine-S15 (engine-054): replaces the old $emittedBlocks bookkeeping
        // + "suppress the phase-1 bucket whenever all its members got emitted
        // somewhere" filter, which silently dropped the type-1 headline —
        // byte-identical copies riding in a component whose split ball also
        // holds a 90% lookalike were reported ONLY as a near-dup (exact=false)
        // cluster. New rule: a phase-1 exact bucket is suppressed only when
        // some emitted cluster marked exact=true already carries the WHOLE
        // bucket (the old dedupe role); otherwise — riding in a weaker
        // cluster, split across groups, or unemitted — the bucket is emitted
        // non-suppressively and the exact tier survives. Triadic-closure
        // tightening of ball membership is a documented NON-GOAL of this
        // step (scope guard per plan §150 fix note; the min(a,b) re-anchoring
        // was struck as a non-issue by the consolidators).
        /** @var array<string, list<array<string, bool>>> $emittedExactGroups structuralHash → member-id sets of emitted exact=true groups */
        $emittedExactGroups = [];
        foreach ($byComponent as $root => $members) {
            if (count($members) < 2) {
                continue;
            }
            $h = $members[0]->structuralHash;
            $allIdenticalHash = true;
            foreach ($members as $m) {
                if ($m->structuralHash !== $h) {
                    $allIdenticalHash = false;
                    break;
                }
            }
            // Use the pre-computed running min accumulated during union instead of
            // re-scanning all member pairs — O(1) instead of O(k²).
            $minSim = $componentMinSim[$root] ?? 1.0;
            $component = new Cluster(
                // Item 4.4: canonical FindingId (was the item-1.4
                // contentClusterId stopgap — same sorted-content basis,
                // now the single F… stream; never the union-find root,
                // which is edge-arrival-order dependent).
                id: FindingId::forMembers($members, $this->scanRoots),
                members: $members,
                similarity: $allIdenticalHash ? 1.0 : $minSim,
                exact: $allIdenticalHash,
            );
            $component->pairs = $this->buildPairsFromEdges($members, $edgesByRoot[$root] ?? [], $edges);

            $groups = $this->splitClusters
                ? $this->splitComponent($component, $minSim)
                : [$component];

            foreach ($groups as $group) {
                $merged[] = $group;
                if ($group->exact) {
                    $idSet = [];
                    foreach ($group->members as $m) {
                        $idSet[$m->id] = true;
                    }
                    $emittedExactGroups[$group->members[0]->structuralHash][] = $idSet;
                }
            }
        }

        $finalClusters = $merged;
        foreach ($clusters as $c) {
            // An exact bucket's members all share its structuralHash, and
            // every emitted exact=true group is itself drawn from that same
            // bucket (allIdenticalHash), so "some exact group covers the
            // bucket" is exactly "some exact group IS the bucket" — the pure
            // duplicate case the old suppression handled. Everything else —
            // partial emission, ride-in-90%, cross-ball splits — keeps the
            // bucket's own exact headline (engine-054).
            $covered = false;
            foreach ($emittedExactGroups[$c->members[0]->structuralHash] ?? [] as $exactGroupIds) {
                $missing = false;
                foreach ($c->members as $m) {
                    if (!isset($exactGroupIds[$m->id])) {
                        $missing = true;
                        break;
                    }
                }
                if (!$missing) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $finalClusters[] = $c;
            }
        }
        return $finalClusters;
    }

    // (Item 1.4's contentClusterId() stopgap was minted here; item 4.4
    // replaced it wholesale with Reporting\FindingId — the sorted-content
    // element shape survived, the md5/C… stream did not.)

    /**
     * output-S30 (PD-DETECT-09): the C(n,2) all-pairs ladder of one
     * ExactHash/1.0 bucket, minted without the scoring pass — structural
     * identity IS the evidence, so every member pair is accepted at the
     * exact-hash tier with score 1.0. Rows carry the SAME shape the scoring
     * lane emits ({blockA, blockB, matchTier, matchScore}), in canonical
     * (low, high) id order (strcmp-ascending endpoints), so consumers can
     * join pair adjacency for the highest-confidence class exactly as they
     * already do for type-2/3. The ladder is pure adjacency — it cannot move
     * cluster membership, ids, or similarity. eng-01 (engine-001, once-015):
     * the old "exact buckets are small per the finding" sentence was an
     * assumption, not a check — a mega-bucket minted its whole C(n,2) list
     * before any budget saw it (the 16.5 GB rerun). The size law is enforced
     * by the caller: cluster() computes each bucket's ladder count
     * arithmetically and charges it to the candidate budget BEFORE this
     * method is ever entered, so a mint here only runs for a bucket that fits.
     *
     * @param list<Block> $blocks
     * @return list<array{blockA:string,blockB:string,matchTier:string,matchScore:float}>
     */
    private function mintExactPairs(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $b) {
            $ids[] = $b->id;
        }
        sort($ids, SORT_STRING);

        $pairs = [];
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $pairs[] = [
                    'blockA'     => $ids[$i],
                    'blockB'     => $ids[$j],
                    'matchTier'  => MatchTier::ExactHash->value,
                    'matchScore' => 1.0,
                ];
            }
        }
        return $pairs;
    }

    /**
     * Greedy medoid-ball split of one union-find component (item 1.4,
     * ruling §5b) — post-union-find, consuming ONLY the materialized
     * {@see Cluster::$pairs}. Edge existence already encodes the
     * tier-composite gate actually used to accept the pair (Jaccard arm,
     * containment arm, IR, ML), so membership runs on that composite —
     * never CoherenceAnalyzer's raw-Jaccard basis, which would false-split
     * containment-bridged pairs (filing 06 Demo C).
     *
     * Loop until the component is consumed:
     *   1. medoid = the member with the most still-remaining neighbours
     *      (degree desc, then structuralHash asc, then scan order — fully
     *      deterministic, so the partition never depends on edge arrival
     *      order);
     *   2. ball = medoid + those neighbours. Every ball member is, by
     *      construction, edge-adjacent to its medoid at or above the tier
     *      floor — "no member below its medoid threshold" holds by shape,
     *      and every group is connected through above-floor edges (each
     *      member joins the group via its medoid edge, or — residue
     *      stragglers — via its best accepted intra-group edge);
     *   3. a ball below minSplitSize dissolves into the residue pool.
     *
     * Residue handling (§5b "old behavior preserved" escape hatch):
     *   - >= 2 members  -> one residue cluster with pre-split semantics,
     *     including the legacy weakest-edge-on-connecting-path similarity;
     *   - exactly 1     -> attached to the group holding its strongest
     *     edge (ties -> earliest group), contributing that edge's score as
     *     its group-link. (A residue member's neighbours can only live in
     *     surviving groups: an edge to another residue would have kept
     *     both in the remaining graph.)
     *
     * Reported per-group similarity = the weakest member-vs-medoid
     * (or member-group-link for an attached straggler) edge — §5b's
     * "similarity corrected to the per-member-vs-medoid score".
     * `pairs` are filtered to each group's members; cross-ball edges —
     * the single-linkage bridges — drop out of the sub-cluster evidence.
     *
     * Cost is set algebra over already-materialized edges: zero new pair
     * scoring. Measured ~11 ms for filing 06's 167-member storm component.
     *
     * @param Cluster $component   component cluster with members + pairs populated
     * @param float   $legacyMinSim the component's pre-split running-min similarity
     * @return list<Cluster>
     */
    private function splitComponent(Cluster $component, float $legacyMinSim): array
    {
        $byId = [];
        foreach ($component->members as $m) {
            $byId[$m->id] = $m;
        }

        /** @var array<string, array<string, float>> $adjacency */
        $adjacency = [];
        foreach ($byId as $id => $_) {
            $adjacency[$id] = [];
        }
        foreach ($component->pairs as $pair) {
            $a = $pair['blockA'];
            $b = $pair['blockB'];
            if (!isset($byId[$a]) || !isset($byId[$b])) {
                continue;
            }
            $adjacency[$a][$b] = $pair['matchScore'];
            $adjacency[$b][$a] = $pair['matchScore'];
        }

        $remaining = $byId;

        // engine-052: incremental "still-remaining neighbours" counters for
        // the medoid pick, replacing the per-round O(k²) rescan. Init is
        // exact because every adjacency key is a member of $byId (the pairs
        // loop above skips non-member endpoints), so at the start every
        // neighbour is still remaining. Invariant maintained below: for
        // every id present in $remaining, $remainingDegree[$id] equals the
        // old scan's per-round count of neighbours present in $remaining
        // (pinned by the property unit in ClustererMedoidSplitTest).
        /** @var array<string, int> $remainingDegree */
        $remainingDegree = [];
        foreach ($adjacency as $id => $neighbours) {
            $remainingDegree[$id] = count($neighbours);
        }

        /** @var list<array{medoid: string|null, members: list<Block>, anchors: array<string, float>}> $groups */
        $groups = [];
        /** @var list<Block> $residue */
        $residue = [];

        while ($remaining !== []) {
            $medoidId = $this->pickMedoid($remaining, $remainingDegree);
            $ball     = [$medoidId => $remaining[$medoidId]];
            $anchors  = [];
            $removed  = [];
            unset($remaining[$medoidId]);
            $removed[] = $medoidId;
            foreach (array_keys($adjacency[$medoidId]) as $neighbourId) {
                if (!isset($remaining[$neighbourId])) {
                    continue;
                }
                $ball[$neighbourId]     = $remaining[$neighbourId];
                $anchors[$neighbourId]  = $adjacency[$medoidId][$neighbourId];
                unset($remaining[$neighbourId]);
                $removed[] = $neighbourId;
            }
            // Decrement AFTER the whole ball left $remaining: every edge
            // lost by a removed member hits exactly one still-remaining
            // endpoint (adjacency is symmetric, so the removed endpoints'
            // mutual edges are already absent from $remaining and are
            // skipped). Counting each lost edge once keeps the invariant.
            foreach ($removed as $removedId) {
                foreach (array_keys($adjacency[$removedId]) as $neighbourId) {
                    if (isset($remaining[$neighbourId])) {
                        $remainingDegree[$neighbourId]--;
                    }
                }
            }
            if (count($ball) >= $this->minSplitSize) {
                $groups[] = ['medoid' => $medoidId, 'members' => array_values($ball), 'anchors' => $anchors];
                continue;
            }
            foreach ($ball as $m) {
                $residue[] = $m;
            }
        }

        if (count($residue) >= 2) {
            $groups[] = ['medoid' => null, 'members' => $residue, 'anchors' => []];
        } elseif ($residue !== []) {
            $straggler  = $residue[0];
            $bestGroup  = null;
            $bestTether = -1.0;
            foreach ($groups as $gi => $group) {
                if ($group['medoid'] === null) {
                    continue;
                }
                foreach ($group['members'] as $peer) {
                    $score = $adjacency[$straggler->id][$peer->id] ?? null;
                    if ($score !== null && $score > $bestTether) {
                        $bestTether = $score;
                        $bestGroup  = $gi;
                    }
                }
            }
            // Unreachable by the residue invariant above (a residue
            // member's neighbours all live in surviving groups — an edge
            // to another residue would have kept both in the remaining
            // graph). If it ever fires the partition assumption broke, so
            // fail loud instead of silently dropping a block out of the
            // coverage (the emitted-exact-group ledger cannot notice it:
            // it only gates X-bucket re-adds, and is fed only by groups
            // already partitioned from the component — a dropped member
            // here lands in no group at all).
            if ($bestGroup === null) {
                throw new \LogicException(sprintf(
                    'medoid-ball split: lone residue block %s has no accepted edge into any surviving group; partition invariant broken.',
                    $straggler->id,
                ));
            }
            $groups[$bestGroup]['members'][]                  = $straggler;
            $groups[$bestGroup]['anchors'][$straggler->id]    = $bestTether;
        }

        $memberToGroup = [];
        foreach ($groups as $gi => $group) {
            foreach ($group['members'] as $m) {
                $memberToGroup[$m->id] = $gi;
            }
        }
        $groupPairs = array_fill(0, count($groups), []);
        foreach ($component->pairs as $pair) {
            $ga = $memberToGroup[$pair['blockA']] ?? null;
            $gb = $memberToGroup[$pair['blockB']] ?? null;
            if ($ga !== null && $ga === $gb) {
                $groupPairs[$ga][] = $pair;
            }
        }

        $clusters = [];
        foreach ($groups as $gi => $group) {
            $members = $group['members'];
            usort($members, static fn (Block $a, Block $b): int => strcmp($a->id, $b->id));

            if ($group['medoid'] === null) {
                $similarity = $legacyMinSim; // residue cluster: pre-split semantics
            } else {
                $similarity = 1.0;
                foreach ($group['anchors'] as $anchorScore) {
                    $similarity = min($similarity, $anchorScore);
                }
            }

            $h                = $members[0]->structuralHash;
            $allIdenticalHash = true;
            foreach ($members as $m) {
                if ($m->structuralHash !== $h) {
                    $allIdenticalHash = false;
                    break;
                }
            }
            if ($allIdenticalHash) {
                $similarity = 1.0;
            }

            $cluster          = new Cluster(
                id:         FindingId::forMembers($members, $this->scanRoots),
                members:    $members,
                similarity: $similarity,
                exact:      $allIdenticalHash,
            );
            $cluster->pairs    = $groupPairs[$gi];
            $cluster->medoidId = $group['medoid'];
            $clusters[]        = $cluster;
        }
        return $clusters;
    }

    /**
     * Deterministic medoid pick: highest count of still-remaining
     * neighbours; ties broken by structuralHash ascending (then scan
     * order for equal hashes). Id-arrival order never leaks in.
     *
     * engine-052: the neighbour count arrives pre-maintained from
     * splitComponent's incremental degree counters — O(k) per round
     * instead of the old O(k²) rescan over every remaining member's
     * adjacency list. The selection logic (max degree, hash tie-break,
     * first-wins on equal hash) is byte-identical to the old scan's.
     *
     * @param array<string, Block> $remaining
     * @param array<string, int>   $remainingDegree
     */
    private function pickMedoid(array $remaining, array $remainingDegree): string
    {
        $bestId   = '';
        $bestDeg  = -1;
        $bestHash = null;
        foreach ($remaining as $id => $block) {
            $deg = $remainingDegree[$id];
            if ($deg > $bestDeg
                || ($deg === $bestDeg && ($bestHash === null || strcmp($block->structuralHash, $bestHash) < 0))
            ) {
                $bestId   = $id;
                $bestDeg  = $deg;
                $bestHash = $block->structuralHash;
            }
        }
        return $bestId;
    }

    /**
     * once-S39 (php-dup-finder-once-063): the ONE aggregate-budget halt
     * text, shared by every engine that enforces the guard. Serial
     * {@see scorePairsSerially()} and the fork twin
     * {@see \Phpdup\Parallel\PairScoreWorker::score()} both throw this
     * exact string, so a breach reads identically no matter which leg
     * hit it — the parity pin asserts the two messages byte-equal.
     */
    public static function aggregateBudgetHalt(
        int $budget,
        int $verdictsJudged,
        int $unitsCharged,
        int $pairCost,
        string $aId,
        int $aSize,
        string $bId,
        int $bSize,
    ): string {
        return sprintf(
            'APTED scoring exceeded its aggregate safety budget of %s node-pairs'
            . " (halted before paying for the pair that would breach it: %s verdicts"
            . ' already judged, %s units charged, this pair alone costs %s — %s (%d nodes)'
            . ' x %s (%d nodes)). The corpus holds a family of large near-identical'
            . ' blocks whose cost together dominates the run; no single pair breaks'
            . ' max_ted_size, so the per-pair cap alone cannot bound it.' . "\n"
            . 'Ways forward: scan a narrower path (or exclude the family\'s directories'
            . ' via the config "exclude" list); lower the config key max_ted_size so'
            . ' large members ride the jaccard-unverified tier; or, when embedding phpdup'
            . ' as a library, construct the scorer with a larger maxTedCost (an unlimited'
            . ' cost disables the aggregate guard).',
            number_format($budget),
            number_format($verdictsJudged),
            number_format($unitsCharged),
            number_format($pairCost),
            $aId,
            $aSize,
            $bId,
            $bSize,
        );
    }

    /**
     * Score every candidate pair in-process and return the edge list.
     *
     * engine-010 (engine-S10): the APTED lane is the one quadratic cost
     * site in this loop, so it runs behind an aggregate budget: each pair
     * actually judged charges size(a)×size(b) node-pairs, and the scoring
     * halts loudly — before paying for the pair that would cross the
     * budget — once the cumulative charge would exceed $maxTedCost. This
     * is a fail-fast guard, not a filter: below the budget (i.e. on every
     * corpus that completes today — measured headroom ~140×) the edge
     * list is pair-for-pair identical to the unguarded loop, in order.
     * The clock never enters the accumulator, so edges stay a pure
     * function of the corpus.
     *
     * once-S39 (php-dup-finder-once-063): the fork twin in
     * {@see \Phpdup\Parallel\PairScoreWorker::score()} charges the same
     * units at the same program point and halts with the same message —
     * {@see aggregateBudgetHalt()} is the one text authority, so the
     * engines cannot drift their wording apart (parity pinned in
     * {@see \Phpdup\Tests\Unit\Clustering\TedSizeGateTest}).
     *
     * engine-S05 (php-dup-finder-engine-004): the ML tier is no longer a
     * per-pair synchronous round-trip. Fallthrough pairs are buffered and
     * flushed in chunks of $mlBatchChunk (mirroring the fork window), each
     * flush ONE scoreBatch() call when the scorer implements
     * {@see BatchPairScorer}; per-pair {@see PairScorer::score()} remains
     * the degradation lane (capability-less scorer, or a batch that
     * returned null whole). E-22 (php-dup-finder-once-061): a scorer that
     * can measure its wire shape (a real {@see MlPairClient}) flushes
     * EARLY whenever the next pair's measured vector bytes would push the
     * projected request past $mlBatchBytes, so a chunk's sidecar answer
     * stays under the response ceiling the transports enforce instead of
     * voiding whole and storming the per-pair lane. Edges an ML flush accepts trail the inline
     * edges of their chunk inside the $edges store; no downstream consumer
     * reads edge arrival order (unique candidate pair keys make the
     * engine-S12 first-wins dedup inert, union-find and the running-min
     * ledger commute, and cluster emission re-sorts by member position —
     * engine-S26), so the batched and degraded lanes yield byte-equal
     * CLUSTER output for the same scores (pinned in
     * {@see \Phpdup\Tests\Unit\Clustering\MlPairTierClustererTest}).
     *
     * @return list<array{0:string,1:string,2:float,3:string}>
     */
    private function scorePairsSerially(BlockIndex $index): array
    {
        $pairs = $this->generateCandidatePairs($index);
        $edges = [];
        // engine-010: cumulative node-product charged for APTED verdicts.
        $tedCost = 0;
        $tedVerdicts = 0;
        // engine-S05: buffered ML-fallthrough candidates awaiting a batch
        // flush — [blockA, blockB, aId, bId] per pair, in loop order.
        /** @var list<array{0: Block, 1: Block, 2: string, 3: string}> $mlBuffer */
        $mlBuffer = [];
        // E-22 (php-dup-finder-once-061): the wire bytes the buffered
        // vectors already occupy (each entry's estimate + its separating
        // comma), reset with the buffer on every flush.
        $bufferedBytes = 0;
        // The one flush venue: count-cap, byte-budget and final-partial
        // lanes all empty the buffer through here so the byte tracker can
        // never outlive the pairs it was counted for.
        $flushMlBuffer = function () use (&$mlBuffer, &$bufferedBytes, &$edges): void {
            if ($mlBuffer === []) {
                return;
            }
            foreach ($this->scoreMlChunk($mlBuffer) as $mlEdge) {
                $edges[] = $mlEdge;
            }
            $mlBuffer = [];
            $bufferedBytes = 0;
        };
        foreach ($pairs as [$aId, $bId]) {
            $a = $index->get($aId);
            $b = $index->get($bId);
            if ($a === null || $b === null) {
                continue;
            }
            if ($a->structuralHash === $b->structuralHash) {
                // Exact hash pairs — structurally identical; tier is ExactHash.
                // These don't go through similarity scoring.
                $edges[] = [$aId, $bId, 1.0, MatchTier::ExactHash->value];
                continue;
            }
            $bagA = $a->ngramBag ?? [];
            $bagB = $b->ngramBag ?? [];
            $jac = $this->similarity->similarity($bagA, $bagB);
            // engine-S15 (engine-056 item 2): lane marker for "the bag gate
            // accepted, the tree lens refuted" — see the cascade below.
            $tedRefuted = false;
            if ($jac >= $this->similarityThreshold) {
                // Item 1.2: TED cost gate. When the pair's LARGER member
                // exceeds max_ted_size, its APTED verdict is by far the
                // most expensive one the loop can pay (post-S09 measured:
                // ~2.3-6 s per cap-size near-identical pair, was 161 s /
                // 1.2 GB on the old full-grid DP) — so the pair rides
                // on the jaccard verdict alone, honestly stamped as
                // structurally UNVERIFIED instead of silently dropped or
                // pretending TED judged it.
                // once-028 (docblock truth): the tail of this comment used
                // to promise the twin is "mirrored byte-for-byte" while the
                // fork zone still hardcoded the DEFAULT edit-cost model —
                // the two engines gated identically but scored the gate
                // survivors with different cost tables under --ted-weights,
                // so the claim was false until shell-S14 threaded the model
                // into PairScoreWorker. The real mirror, precisely: the
                // TIER_JACCARD_UNVERIFIED branch of PairScoreWorker::score()
                // (whose tier constant is spelled identically to
                // MatchTier::JaccardUnverified->value — drift trap), with
                // both engines fed one Config by ClusterStage
                // (buildClusterer() vs scorePairs()). Parity is carried by
                // tests, not prose: PairScoreWorkerTedParityTest pins the
                // forked stage against this path, and ClustererTest's
                // weights-specific serial arms pin cost-model
                // discrimination here plus raw serial-vs-fork-zone byte
                // identity up to the in-process twin (fork transport parity
                // stays normalised per shell-S14) under non-default weights.
                if (max($a->size, $b->size) > $this->maxTedSize) {
                    $edges[] = [$aId, $bId, $jac, MatchTier::JaccardUnverified->value];
                    continue;
                }
                // engine-010 (engine-S10): the per-pair cap above sees a
                // single monster; it is silent on the FAMILY — many just-
                // under-cap near-identical pairs each pay a quadratic
                // verdict, and the sum is what once ran the cluster stage
                // past 400 s without finishing. Charge each verdict's DP
                // grid shape (size(a) x size(b) node-pairs, deterministic,
                // no clock) BEFORE paying for it, and halt loudly on the
                // pair that would cross the aggregate budget instead.
                // 64-bit-safe by construction: the running sum never
                // exceeds budget + one grid, ≤ 60M pairs × 800².
                $pairCost = $a->size * $b->size;
                if ($tedCost + $pairCost > $this->maxTedCost) {
                    throw new \RuntimeException(self::aggregateBudgetHalt(
                        $this->maxTedCost,
                        $tedVerdicts,
                        $tedCost,
                        $pairCost,
                        $aId,
                        $a->size,
                        $bId,
                        $b->size,
                    ));
                }
                $tedCost += $pairCost;
                $tedVerdicts++;
                $tedSim = $this->tree->similarity($a->canonical, $b->canonical, $this->treeThreshold);
                if ($tedSim >= $this->treeThreshold) {
                    // engine-S15 (engine-056 item 1, delete branch): the
                    // confirmed pair keeps MatchTier::Jaccard — first-wins
                    // says the tier records the lens that FOUND the match
                    // (the bag gate), and the TED verdict lives in the
                    // weight min(jac, tedSim). No engine mints a phantom
                    // 'ted' tier; the enum case was deleted with this note.
                    $edges[] = [$aId, $bId, min($jac, $tedSim), MatchTier::Jaccard->value];
                    continue;
                }
                // engine-S15 (engine-056 item 2): a TED REJECT used to
                // `continue` past every remaining arm — the structural
                // lens alone decided the pair's fate, so a Jaccard-pass +
                // TED-fail pair was dead even though the genuinely
                // different lenses below never got to weigh it (the
                // structurally-similar-but-AST-divergent class the IR
                // tier exists for: under --scorer=ir / --ml-pair-url the
                // pair can now mint an edge; previously unreachable).
                // The BAG-subset arm, though, is deliberately skipped for
                // this lane: containment >= jaccard holds for every pair,
                // and these pairs already passed the Jaccard floor —
                // letting the same bag evidence re-acclaim what the tree
                // refuted would mute the tree tier on every nested-shape
                // pair (the rung-ladder corpus of the parity tests is
                // exactly that shape; measured). Keeping containment out
                // preserves the S08a/engine-007 law that a structural
                // refutation stands against bag restatement, while still
                // opening the two lenses the finding names.
                $tedRefuted = true;
            }
            // The containment lens below weighs pairs the Jaccard gate
            // REJECTED (engine-S15: not the ones it accepted and the tree
            // lens refuted — see $tedRefuted above). Type-3 / "near-subset"
            // path: if the smaller
            // bag is contained in the larger above $containmentThreshold AND the
            // bags are at least $optionalBlocksMinOverlap comparable in size, mark
            // it a near-duplicate-with-optional-segments and let AntiUnifier handle
            // the LCS alignment. Edge similarity is the containment score so the
            // Ranker can still distinguish strong subsets from marginal ones.
            $cont = null;
            if ($this->optionalBlocksEnabled && !$tedRefuted) {
                // engine-S14 (engine-035): one merged pass — similarity()
                // already summed both bags, sizeRatio() re-summed them
                // right after. Same tuples, half the walks.
                $metrics = $this->containment->containmentAndSizeRatio($bagA, $bagB);
                $cont    = $metrics['containment'];
                if ($cont >= $this->containmentThreshold && $metrics['sizeRatio'] >= $this->optionalBlocksMinOverlap) {
                    $edges[] = [$aId, $bId, $cont, MatchTier::Containment->value];
                    continue;
                }
            }
            // IR-tier fallback (option 5). Compares pre-computed IR
            // token bags by multiset Jaccard. Skipped when either bag
            // is null (i.e. the lift failed) so an unliftable shape
            // never silently boosts a pair.
            if ($this->irScoring && $a->irBag !== null && $b->irBag !== null) {
                $irSim = $this->similarity->similarity($a->irBag, $b->irBag);
                if ($irSim >= $this->irThreshold) {
                    $edges[] = [$aId, $bId, $irSim, MatchTier::Ir->value];
                    continue;
                }
            }
            // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b):
            // a pair the structural/IR lenses rejected is judged by
            // behavioural overlap over the CANONICAL ASTs (dataflow /
            // DB-tag / side-effect / CFG bands — the type-4 dimension the
            // bags cannot see). The edge weight is the behavioural score
            // so the Ranker distinguishes strong from marginal matches —
            // same tier semantics as the IR arm above.
            // Tier-4 behavioural lens (once-S162): last structural
            // reject before the ML buffer. The isset() posture mirrors
            // the IR arm's lift-failure skip — a block whose canonical
            // was never normalized carries no behavioural evidence;
            // skipping keeps the default disqualification semantics
            // (synthetic test shapes used to die at the bag gate with
            // zero downstream contact; the arm must not add a fatal
            // where there was silence). Production blocks always ride
            // a normalized canonical.
            if ($this->behavioural !== null && isset($a->canonical, $b->canonical)) {
                $behSim = $this->behavioural->similarity($a->canonical, $b->canonical);
                if ($behSim >= $this->behaviouralThreshold) {
                    $edges[] = [$aId, $bId, $behSim, MatchTier::Behavioural->value];
                    continue;
                }
            }
            // ML pair-tier (option 6). Last-chance scoring against
            // an external model. Returns null on transport failure
            // so unavailability never breaks the run. engine-S05
            // (engine-004): the candidate is buffered, not dialled —
            // one batched round-trip per chunk replaces one per pair.
            // E-22 (php-dup-finder-once-061): a real MlPairClient's
            // chunk additionally flushes on the BYTE budget — the
            // measured vector encoding of this pair (same bytes the
            // batch body will carry) joined to the buffer must keep
            // the projected request under the transport's response
            // ceiling, or the sidecar's answer would be refused whole
            // and every pair in the chunk would pay the per-pair
            // fallback storm. Bare scorers estimate 0 and keep the
            // engine-S05 count-only lane byte-identically.
            if ($this->mlPairClient !== null) {
                $entryBytes = $this->mlPairClient instanceof MlPairClient
                    ? $this->mlPairClient->estimateEntryBytes($a, $b)
                    : 0;
                if ($entryBytes > 0
                    && $mlBuffer !== []
                    && self::ML_BATCH_ENVELOPE_RESERVE + $bufferedBytes + $entryBytes + 1 > $this->mlBatchBytes) {
                    $flushMlBuffer();
                }
                $mlBuffer[] = [$a, $b, $aId, $bId];
                $bufferedBytes += $entryBytes + 1;
                if (count($mlBuffer) >= $this->mlBatchChunk) {
                    $flushMlBuffer();
                }
            }
        }
        // engine-S05: the final PARTIAL chunk flushes before return — no
        // buffered pair is ever silently dropped.
        $flushMlBuffer();
        return $edges;
    }

    /**
     * Score one buffered chunk of ML-fallthrough pairs (engine-S05).
     *
     * Batched lane: a scorer implementing {@see BatchPairScorer} answers
     * the whole chunk with ONE scoreBatch() call — the fork window's
     * shape. Per-pair {@see PairScorer::score()} is the degradation lane
     * and stays first-class: it serves capability-less scorers (older
     * transports, bare test doubles) and a batch whose verdict came back
     * null whole (transport failure), exactly as PairScoreWorker's
     * "Batch failed — fall back to individual scoring" arm does.
     *
     * Chunk-internal verdict order is positional (the BatchPairScorer
     * contract voids any misaligned response whole), so both lanes accept
     * the same edges for the same scores.
     *
     * @param list<array{0: Block, 1: Block, 2: string, 3: string}> $chunk
     * @return list<array{0:string,1:string,2:float,3:string}>
     */
    private function scoreMlChunk(array $chunk): array
    {
        $scorer = $this->mlPairClient;
        if ($scorer === null || $chunk === []) {
            return [];
        }
        $verdicts = null;
        if ($scorer instanceof BatchPairScorer) {
            $verdicts = $scorer->scoreBatch(array_map(
                static fn(array $c): array => [$c[0], $c[1]],
                $chunk,
            ));
        }
        $out = [];
        if ($verdicts === null) {
            // Degradation lane: per-pair scoring (capability-less scorer,
            // or a batch refused whole). Null verdicts skip their pair.
            foreach ($chunk as [$a, $b, $aId, $bId]) {
                $mlScore = $scorer->score($a, $b);
                if ($mlScore !== null && $mlScore['similarity'] >= $this->mlPairThreshold) {
                    $out[] = [$aId, $bId, $mlScore['similarity'], MatchTier::Ml->value];
                }
            }
            return $out;
        }
        foreach ($chunk as $idx => $c) {
            $mlScore = $verdicts[$idx] ?? null;
            if ($mlScore !== null && $mlScore['similarity'] >= $this->mlPairThreshold) {
                $out[] = [$c[2], $c[3], $mlScore['similarity'], MatchTier::Ml->value];
            }
        }
        return $out;
    }

    /**
     * Build the pairs list for one component from ITS edge bucket.
     *
     * engine-029: the old version re-scanned every unordered member pair
     * (k²/2 strcmp keys per component) and looked each one up in the
     * global edge table. Components are BUILT from edges, so cluster()
     * now hands over the component's own bucket, accumulated in O(edges)
     * during the post-union pass; this method sweeps it twice over
     * member positions and never touches non-edge pairs at all.
     *
     * engine-S26 (engine-027): the bucket arrives as positions into the
     * shared $edges store (the single materialization of each edge tuple)
     * rather than per-edge payload copies, and the sweep rows carry
     * (lo position, edge position) int pairs — the payload is read from
     * the store only at emission, so no edge pays the assoc-array and
     * row-array re-boxing the old buckets did.
     *
     * Emission order is byte-identical to the old member-pair scan:
     * pairs sorted by (lower member index, higher member index) with
     * blockA/blockB following that member order — never edge arrival
     * order. Sweep 1 files each edge under its higher-index endpoint;
     * sweep 2 reads the high endpoints ascending, which lands every
     * low-endpoint row already sorted by its high partner. Only pairs
     * with a recorded edge are emitted — edges that failed the scoring
     * thresholds never reach the bucket.
     *
     * @param list<Block> $members
     * @param list<int> $componentEdgeIndexes positions into the shared $edges store
     * @param list<array{0:string,1:string,2:float,3:string}> $edges the shared edge store
     * @return list<array{blockA: string, blockB: string, matchTier: string, matchScore: float}>
     */
    private function buildPairsFromEdges(array $members, array $componentEdgeIndexes, array $edges): array
    {
        $position = [];
        foreach ($members as $i => $m) {
            $position[$m->id] = $i;
        }

        // Sweep 1: file each edge under its higher member position.
        /** @var array<int, list<array{0:int,1:int}>> $byHigh */
        $byHigh = [];
        foreach ($componentEdgeIndexes as $edgePos) {
            [$aId, $bId] = $edges[$edgePos];
            // Fail-loud belt (engine-049 posture): the bucket is fed only
            // ids unioned into this component, so a miss is an invariant
            // break — refuse instead of silently dropping the pair via a
            // null-vs-null position comparison below.
            if (!isset($position[$aId], $position[$bId])) {
                throw new \LogicException(sprintf('edge bucket leaked a foreign id %s|%s into component emission', $aId, $bId));
            }
            $ia = $position[$aId];
            $ib = $position[$bId];
            if ($ia === $ib) {
                // Self-edge: the pair generator never yields one and the
                // old i<j scan could not look one up either — belt, drop.
                continue;
            }
            if ($ia < $ib) {
                $byHigh[$ib][] = [$ia, $edgePos];
            } else {
                $byHigh[$ia][] = [$ib, $edgePos];
            }
        }

        // Sweep 2: ascending high endpoints ⇒ low buckets arrive hi-sorted.
        /** @var array<int, list<array{0:int,1:int}>> $byLow */
        $byLow = [];
        $count = count($members);
        for ($hi = 0; $hi < $count; $hi++) {
            foreach ($byHigh[$hi] ?? [] as $row) {
                $byLow[$row[0]][] = [$hi, $row[1]];
            }
        }

        // Emit (low, high) lexicographic — the old scan's exact order.
        $pairs = [];
        for ($lo = 0; $lo < $count; $lo++) {
            foreach ($byLow[$lo] ?? [] as [$hi, $edgePos]) {
                $pairs[] = [
                    'blockA'     => $members[$lo]->id,
                    'blockB'     => $members[$hi]->id,
                    'matchTier'  => $edges[$edgePos][3],
                    'matchScore' => $edges[$edgePos][2],
                ];
            }
        }
        return $pairs;
    }
}

/** @internal */
final class UnionFind
{
    /** @var array<string,string> */
    private array $parent = [];
    /** @var array<string,int> */
    private array $rank = [];

    public function add(string $x): void
    {
        if (!isset($this->parent[$x])) {
            $this->parent[$x] = $x;
            $this->rank[$x] = 0;
        }
    }

    /**
     * engine-049: membership query for callers that validate ids before
     * touching the forest — Clusterer::cluster() guards its externally
     * supplied edge endpoints with this at the seam.
     */
    public function contains(string $x): bool
    {
        return isset($this->parent[$x]);
    }

    /**
     * @throws \LogicException if $x was never added. The old shape read
     *         `$this->parent[$x]` on an undefined key: an
     *         undefined-array-key warning, then null→"" coercion through
     *         the strict `: string` return (TypeError under
     *         declare(strict_types=1)), and either way the forest got
     *         poisoned with state keyed off the empty string. An
     *         "impossible id" now fails loud like the rest of this file
     *         instead of degrading to undefined behavior. union()
     *         inherits the guard through its find() calls.
     */
    public function find(string $x): string
    {
        if (!isset($this->parent[$x])) {
            throw new \LogicException(sprintf(
                'UnionFind::find() called with id %s that was never added.',
                $x,
            ));
        }
        while ($this->parent[$x] !== $x) {
            $this->parent[$x] = $this->parent[$this->parent[$x]];
            $x = $this->parent[$x];
        }
        return $x;
    }

    public function union(string $x, string $y): void
    {
        $rx = $this->find($x);
        $ry = $this->find($y);
        if ($rx === $ry) {
            return;
        }
        if ($this->rank[$rx] < $this->rank[$ry]) {
            $this->parent[$rx] = $ry;
        } elseif ($this->rank[$rx] > $this->rank[$ry]) {
            $this->parent[$ry] = $rx;
        } else {
            $this->parent[$ry] = $rx;
            $this->rank[$rx]++;
        }
    }
}
