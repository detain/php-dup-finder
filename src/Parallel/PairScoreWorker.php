<?php
declare(strict_types=1);

namespace Phpdup\Parallel;

use Phpdup\Clustering\Clusterer;
use Phpdup\Clustering\MatchTier;
use Phpdup\Index\BlockIndex;
use Phpdup\Ml\MlPairClient;
use Phpdup\Semantic\ControlFlowGraph;
use Phpdup\Similarity\BehaviouralSimilarity;
use Phpdup\Similarity\ContainmentSimilarity;
use Phpdup\Similarity\EditCostModel;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;

/**
 * Worker routine for parallelized candidate-pair scoring.
 *
 * Each fork-child inherits the parent's BlockIndex via copy-on-write
 * memory (no serialization), processes its assigned chunk of (a_id,
 * b_id) candidate pairs through Jaccard + bounded TED (and the type-3
 * containment fallback when enabled, then the IR / behavioural / ML
 * last-chance lenses when armed), and emits the surviving edges
 * back to the master via the WorkerPool framing channel. The master
 * combines edges and runs union-find serially.
 *
 * Edge format: {a_id, b_id, similarity, tier} — tier strings funnel
 * through the MatchTier vocabulary via self::edge() (shell-S46), so
 * nothing outside that enum can ever reach the wire.
 *
 * Rate-limit economics (once-S45, php-dup-finder-once-111): when the
 * ML pair sidecar answers 429 (Too Many Requests), this worker honors
 * the hint with a BOUNDED, JITTERED backoff and a single retry per
 * logical operation (batch, then each individual pair) — and stops
 * asking once its per-instance budgets are spent. Before this, a
 * throttled batch fell through to the individual retry loop with no
 * wait at all, so every candidate pair hammered the sidecar that had
 * just asked for space (the "rate-limited sidecar that ate the run",
 * INTEG-06). The budgets below are per worker INSTANCE, mirroring the
 * memoized client's own lifetime: they survive the resident-window
 * chunk loop, so a long run can never accumulate unbounded retry
 * sleep. All backoff state is plain scalars — Socketpair-Law safe.
 *
 * Aggregate APTED budget (once-S39, php-dup-finder-once-063): the same
 * per-instance ledger pattern now also carries the engine-S10 aggregate
 * safety budget — every pair this scorer actually sends to APTED charges
 * size(a)×size(b) node-pairs BEFORE the verdict is paid, and the pair
 * that would cross $maxTedCost halts loudly with the serial engine's own
 * message (Clusterer::aggregateBudgetHalt(), shared by construction).
 * The CLI never reaches the serial scorer — before this parameter the
 * documented aggregate cap existed only where the CLI could not go. The
 * per-leg scope law (in-process = exact run-wide aggregate; fork pool =
 * per-child, first breach kills the run via the pool's __error transport)
 * is documented on the ledger field.
 */
final class PairScoreWorker
{
    public const TIER_EXACT_HASH = 'exact-hash';
    public const TIER_JACCARD = 'jaccard';
    // Item 1.2: paired with the jaccard gate below. Spelled IDENTICALLY to
    // \Phpdup\Clustering\MatchTier::JaccardUnverified->value — the two
    // vocabularies drift-trap tests must pin equal (they do, by pin).
    public const TIER_JACCARD_UNVERIFIED = 'jaccard-unverified';
    public const TIER_CONTAINMENT = 'containment';
    public const TIER_IR = 'ir';
    public const TIER_ML = 'ml';
    // Tier-4 opt-in (once-S162): spelled IDENTICALLY to
    // \Phpdup\Clustering\MatchTier::Behavioural->value — the two
    // vocabularies are pinned equal as SETS by the tier belt test.
    public const TIER_BEHAVIOURAL = 'behavioural';

    // -----------------------------------------------------------------
    // once-S45 (php-dup-finder-once-111): rate-limit backoff bounds.
    // Plain public consts on the worker (no TIER_ prefix — the tier
    // belt's set-equality census ignores them; and MlPairClient's own
    // zero-constant census forbids minting these there).
    // -----------------------------------------------------------------

    /** Ceiling for one backoff WAIT (the hint is honored, then bounded). */
    public const MAX_BACKOFF_SEC = 2.0;

    /** Wait used when a 429 arrives with no usable Retry-After hint. */
    public const DEFAULT_BACKOFF_SEC = 1.0;

    /** Upper bound of the uniform jitter ADDED to each bounded wait. */
    public const BACKOFF_JITTER_SEC = 0.2;

    /** Floor of every actual wait — guarantees jitter is never drawn as 0. */
    public const MIN_BACKOFF_SEC = 0.01;

    /** Total backoff sleep one worker instance spends before it stops retrying. */
    public const RATE_LIMIT_SLEEP_BUDGET_SEC = 5.0;

    /** Total backoff RETRIES (batch + individual) one worker instance spends. */
    public const RATE_LIMIT_RETRY_BUDGET = 4;

    private ?MlPairClient $mlPairClient = null;

    /**
     * once-S45 backoff state (per worker INSTANCE, like the memoized
     * client): retries and seconds of rate-limit sleep spent so far.
     * Plain scalars, never serialized anywhere — the fork zone gets
     * them by inheritance exactly like the client memo.
     */
    private int $rateLimitRetriesSpent = 0;

    private float $rateLimitSleepSpent = 0.0;

    /**
     * once-S39 (php-dup-finder-once-063): aggregate APTED-charge ledger,
     * per worker INSTANCE like the once-S45 backoff budgets above (same
     * fork-inheritance economics: plain scalars, never serialized).
     *
     * Scope law — what "aggregate" means on each leg:
     *  - in-process twin (CLI serial fallback + resident-window loop):
     *    ONE worker instance scores the whole run, so the ledger is the
     *    EXACT run-wide aggregate — identical semantics to the serial
     *    Clusterer::scorePairsSerially() guard, down to the message
     *    (Clusterer::aggregateBudgetHalt() is the shared text authority).
     *  - fork pool: each child inherits its slice and enforces the FULL
     *    budget on its own ledger; the first breach throws in the child
     *    and WorkerPool's __error transport kills the run loudly master-
     *    side. Sound against serial (a child breaches only when its
     *    slice alone crossed the budget, which serial would also halt
     *    on), bounded but not pair-exact: the run-wide worst case is
     *    workers × budget before any child trips. Budget values below
     *    that width are the operator's lever to tighten the fork leg.
     *
     * Like the serial engine, this is a fail-fast guard, NOT a filter:
     * below budget the edge list is pair-for-pair identical to the
     * unguarded loop, so the default (unset budget == the pinned
     * constant, ~140× measured headroom) changes nothing for any corpus
     * that completes today — zero golden churn.
     */
    private int $tedCostCharged = 0;

    private int $tedVerdictsJudged = 0;

    public function __construct(
        private readonly BlockIndex $index,
        private readonly float $similarityThreshold,
        private readonly float $treeThreshold,
        private readonly bool $optionalBlocksEnabled = true,
        private readonly float $containmentThreshold = 0.85,
        private readonly float $optionalBlocksMinOverlap = 0.6,
        // IR-tier fallback — see {@see \Phpdup\Clustering\Clusterer}
        // for the full rationale. Mirrors the serial scorer there.
        private readonly bool $irScoring = false,
        private readonly float $irThreshold = 0.85,
        // ML pair-tier (option 6). Pass an empty string to disable.
        // The client itself is constructed lazily inside the worker
        // process so each fork gets its own curl handle without the
        // master serialising one. engine-S21 (php-dup-finder-engine-032)
        // makes that isolation hold by construction: the client memoizes
        // one gate decision per instance and rides one keep-alive curl
        // handle whose pid guard re-initialises it in any process that
        // inherited the client across pcntl_fork — so even the
        // individual-retry-after-batch-miss path below pays no per-pair
        // resolver walk, no per-pair curl_init, and no per-pair
        // TCP/TLS handshake (while the sidecar keeps the connection up).
        private readonly string $mlPairUrl = '',
        private readonly float $mlPairThreshold = 0.80,
        private readonly int $mlPairTimeoutSec = 5,
        // once-S08 (once-024): ML private-range opt-in — MUST mirror the
        // serial Clusterer's MlPairClient wiring (ClusterStage threads the
        // same Config value into both; without it the fork-zone client
        // silently refused a loopback sidecar the master-side scorer
        // admitted). Plain bool → safe under the Socketpair Law.
        private readonly bool $mlPairAllowPrivate = false,
        // Item 1.1 (§5a): un-numbered TED-label mode; MUST mirror the
        // serial Clusterer's TreeEditDistance wiring (bags arrive
        // pre-stripped via the blocks themselves — the label side is the
        // half this constructor carries). Plain bool → safe under the
        // Socketpair Law (no non-scalar ever crosses to the worker).
        private readonly bool $unnumbered = false,
        // Item 1.2: TED cost gate — MUST mirror the serial Clusterer's
        // max_ted_size wiring exactly (dual-engine parity; ClusterStage
        // threads the same Config value into both). Plain int → safe under
        // the Socketpair Law (no non-scalar ever crosses to the worker).
        private readonly int $maxTedSize = Clusterer::DEFAULT_MAX_TED_SIZE,
        // shell-004: TED cost model — MUST mirror the serial Clusterer's
        // EditCostModel wiring (ClusterStage::buildClusterer() threads the
        // same Config value into both). Before this parameter the fork
        // zone hardcoded the default model, so under `--ted-weights` edge
        // scores (and hence clusters) forked with worker count. Plain
        // string model id → safe under the Socketpair Law.
        private readonly string $tedWeights = EditCostModel::MODEL_DEFAULT,
        // once-S39 (php-dup-finder-once-063): aggregate APTED-cost budget
        // — MUST mirror the serial Clusterer's maxTedCost knob (same unit,
        // same charge point, same halt text via Clusterer::aggregateBudgetHalt()).
        // The engine-S10 guard existed only on the serial scorer the CLI
        // never reaches; this parameter puts it on the scorer the CLI
        // ALWAYS uses (fork pool and in-process twin). Plain int → safe
        // under the Socketpair Law.
        private readonly int $maxTedCost = Clusterer::DEFAULT_MAX_TED_COST,
        // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b) — MUST
        // mirror the serial Clusterer's behaviouralScoring wiring
        // (ClusterStage threads the same Config value into both; without it
        // the fork lane — the scorer the CLI always uses — would silently
        // drop behavioural edges the serial twin mints). Plain bool + plain
        // float → safe under the Socketpair Law.
        private readonly bool $behaviouralScoring = false,
        private readonly float $behaviouralThreshold = Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD,
    ) {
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
        if (!in_array($this->tedWeights, EditCostModel::MODELS, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown tedWeights model for the fork-zone scorer: %s (known: %s).',
                $this->tedWeights,
                implode(', ', EditCostModel::MODELS),
            ));
        }
        // Fail-loud only when armed (the serial Clusterer's twin law):
        // an unarmed construction is byte-for-byte the historical object.
        if ($this->behaviouralScoring
            && (!is_finite($this->behaviouralThreshold)
                || $this->behaviouralThreshold < 0.0
                || $this->behaviouralThreshold > 1.0)) {
            throw new \InvalidArgumentException(sprintf(
                'behaviouralThreshold must be a finite value in [0, 1] (behavioural scores live in [0, 1]) when behavioural scoring is enabled; got %s.',
                var_export($this->behaviouralThreshold, true),
            ));
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<array{0: string, 1: string, 2: float, 3: string}>
     */
    public function score(array $pairs): array
    {
        $jaccard     = new JaccardSimilarity();
        // Pre-warm ML client in the child process before entering the
        // scoring loop. The ??= memo makes this ONE client per worker
        // run — batch AND the per-pair retries below share it, so the
        // engine-S21 instance economics (single gate decision, single
        // pid-guarded keep-alive handle) cover the retry path too.
        // (Runs after pcntl_fork in WorkerPool; per-fork isolation is
        // additionally enforced inside the client's handle guard.)
        $client = $this->mlPairUrl !== '' ? ($this->mlPairClient ??= new MlPairClient(
            baseUrl: $this->mlPairUrl,
            timeoutSec: $this->mlPairTimeoutSec,
            // once-S08: the opt-in now reaches the dial gate here too —
            // default false keeps every legacy construction refusing.
            allowPrivate: $this->mlPairAllowPrivate,
        )) : null;
        $ted         = new TreeEditDistance(new EditCostModel($this->tedWeights), $this->unnumbered);
        $containment = new ContainmentSimilarity();
        // Tier-4 opt-in (once-S162): the CFG shape band rides armed runs
        // alone; an unarmed worker never constructs either object.
        $behavioural = $this->behaviouralScoring
            ? new BehaviouralSimilarity(cfg: new ControlFlowGraph())
            : null;
        $edges       = [];
        // Collect ML candidates for batch scoring (avoids per-pair HTTP latency).
        $mlCandidates = []; // list<array{0: Block, 1: Block, 2: string, 3: string}>
        foreach ($pairs as [$aId, $bId]) {
            $a = $this->index->get($aId);
            $b = $this->index->get($bId);
            if ($a === null || $b === null) {
                continue;
            }

            // identical canonical hash: skip refinement, emit the trivial edge
            if ($a->structuralHash === $b->structuralHash) {
                $edges[] = self::edge($aId, $bId, 1.0, self::TIER_EXACT_HASH);
                continue;
            }
            $bagA = $a->ngramBag ?? [];
            $bagB = $b->ngramBag ?? [];
            $jac  = $jaccard->similarity($bagA, $bagB);
            if ($jac >= $this->similarityThreshold) {
                // Item 1.2: TED cost gate — byte-for-byte the same shape as
                // Clusterer::scorePairsSerially(). Over-cap pairs never build
                // an APTED matrix; they ride the jaccard verdict alone,
                // stamped jaccard-unverified.
                if (max($a->size, $b->size) > $this->maxTedSize) {
                    $edges[] = self::edge($aId, $bId, $jac, self::TIER_JACCARD_UNVERIFIED);
                    continue;
                }
                // once-S39 (php-dup-finder-once-063): the aggregate APTED
                // budget, byte-for-byte the same shape as the serial
                // scorePairsSerially() charge — size(a)×size(b) node-pairs
                // taken BEFORE paying for the verdict, loud halt on the
                // pair that would cross $maxTedCost, shared message via
                // Clusterer::aggregateBudgetHalt(). Gated pairs above
                // (exact-hash collapses, size-gated rides) never reach
                // this line, so they never charge — same as serial.
                $pairCost = $a->size * $b->size;
                if ($this->tedCostCharged + $pairCost > $this->maxTedCost) {
                    throw new \RuntimeException(Clusterer::aggregateBudgetHalt(
                        $this->maxTedCost,
                        $this->tedVerdictsJudged,
                        $this->tedCostCharged,
                        $pairCost,
                        $aId,
                        $a->size,
                        $bId,
                        $b->size,
                    ));
                }
                $this->tedCostCharged += $pairCost;
                $this->tedVerdictsJudged++;
                $tedSim = $ted->similarity($a->canonical, $b->canonical, $this->treeThreshold);
                if ($tedSim < $this->treeThreshold) {
                    continue;
                }
                $edges[] = self::edge($aId, $bId, min($jac, $tedSim), self::TIER_JACCARD);
                continue;
            }
            // Jaccard rejected — try the type-3 / containment path.
            if ($this->optionalBlocksEnabled) {
                $cont  = $containment->similarity($bagA, $bagB);
                $ratio = $containment->sizeRatio($bagA, $bagB);
                if ($cont >= $this->containmentThreshold && $ratio >= $this->optionalBlocksMinOverlap) {
                    $edges[] = self::edge($aId, $bId, $cont, self::TIER_CONTAINMENT);
                    continue;
                }
            }
            // IR-tier fallback (option 5). Mirrors the Clusterer::scorePairsSerially
            // logic: lift-rejected pairs (irBag == null on either side)
            // are silently skipped so unliftable shapes don't pollute
            // the cluster set.
            if ($this->irScoring && $a->irBag !== null && $b->irBag !== null) {
                $irSim = $jaccard->similarity($a->irBag, $b->irBag);
                if ($irSim >= $this->irThreshold) {
                    $edges[] = self::edge($aId, $bId, $irSim, self::TIER_IR);
                    continue;
                }
            }
            // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b):
            // mirrors the serial Clusterer::scorePairsSerially() arm
            // byte-for-byte — a pair the structural/IR lenses rejected is
            // judged by behavioural overlap over the CANONICAL ASTs, the
            // edge weight being the behavioural score. Constructed once
            // per score() call beside the other locals; unarmed runs pay
            // nothing (the null never executes). isset() mirrors the
            // serial arm's lift-failure skip (IR precedent): a synthetic
            // block without a normalized canonical carries no behavioural
            // evidence — skip, never fatal.
            if ($behavioural !== null && isset($a->canonical, $b->canonical)) {
                $behSim = $behavioural->similarity($a->canonical, $b->canonical);
                if ($behSim >= $this->behaviouralThreshold) {
                    $edges[] = self::edge($aId, $bId, $behSim, self::TIER_BEHAVIOURAL);
                    continue;
                }
            }
            // ML pair-tier (option 6). Collect for batch scoring to amortize HTTP overhead.
            if ($client !== null) {
                $mlCandidates[] = [$a, $b, $aId, $bId];
            }
        }

        // Batch ML scoring — single HTTP round-trip for all candidates.
        // Falls back to individual scoring if batch endpoint is
        // unavailable. once-S45 (php-dup-finder-once-111): a 429 batch
        // refusal gets ONE bounded, jittered retry after honoring the
        // Retry-After hint; the individual fallback gets the same
        // single-retry cadence per pair while the worker's budgets
        // last — and BREAKS out of the loop the moment a rate-limited
        // verdict arrives with no budget left, so a persistently
        // throttling sidecar is never hammered by the whole candidate
        // list.
        if ($mlCandidates !== []) {
            // Extract just the Block pairs for the batch API.
            $mlBlockPairs = array_map(
                static fn(array $c): array => [$c[0], $c[1]],
                $mlCandidates,
            );
            $batchResults = $client->scoreBatch($mlBlockPairs);
            if ($batchResults === null && $this->mlRetryAllowed($client)) {
                $this->backoffOnRateLimit($client);
                $batchResults = $client->scoreBatch($mlBlockPairs);
            }
            if ($batchResults !== null) {
                foreach ($mlCandidates as $idx => [$a, $b, $aId, $bId]) {
                    $mlScore = $batchResults[$idx] ?? null;
                    if ($mlScore !== null && $mlScore['similarity'] >= $this->mlPairThreshold) {
                        $edges[] = self::edge($aId, $bId, $mlScore['similarity'], self::TIER_ML);
                    }
                }
            } else {
                // Batch failed — fall back to individual scoring.
                foreach ($mlCandidates as [$a, $b, $aId, $bId]) {
                    $mlScore = $client->score($a, $b);
                    if ($mlScore === null && $client->lastCallRateLimited()) {
                        if (!$this->mlRetryAllowed($client)) {
                            break; // throttling sidecar, zero budget: stop hammering
                        }
                        $this->backoffOnRateLimit($client);
                        $mlScore = $client->score($a, $b);
                        if ($mlScore === null && $client->lastCallRateLimited() && !$this->mlRetryAllowed($client)) {
                            break;
                        }
                    }
                    if ($mlScore !== null && $mlScore['similarity'] >= $this->mlPairThreshold) {
                        $edges[] = self::edge($aId, $bId, $mlScore['similarity'], self::TIER_ML);
                    }
                }
            }
        }

        return $edges;
    }

    /**
     * once-S45: may this rate-limited operation spend one backoff+retry?
     * True only while BOTH per-instance budgets (retry count, sleep
     * seconds) still have room; the client itself must be reporting a
     * 429 — every other null verdict is a quality/reachability shape
     * the once-S70 machinery already owns.
     */
    private function mlRetryAllowed(MlPairClient $client): bool
    {
        return $client->lastCallRateLimited()
            && $this->rateLimitRetriesSpent < self::RATE_LIMIT_RETRY_BUDGET
            && $this->rateLimitSleepSpent < self::RATE_LIMIT_SLEEP_BUDGET_SEC;
    }

    /**
     * once-S45: pay one backoff — count the retry, compute the bounded
     * jittered delay from the sidecar's hint, sleep it, and charge the
     * run's sleep budget. The delay never exceeds the budget remaining,
     * so the worker's total rate-limit sleep is capped by
     * RATE_LIMIT_SLEEP_BUDGET_SEC no matter how many 429s arrive.
     */
    private function backoffOnRateLimit(MlPairClient $client): void
    {
        $this->rateLimitRetriesSpent++;
        $delay = self::backoffDelaySec(
            $client->lastRetryAfterSec(),
            self::RATE_LIMIT_SLEEP_BUDGET_SEC - $this->rateLimitSleepSpent,
        );
        $this->rateLimitSleepSpent += $delay;
        if ($delay > 0.0) {
            usleep((int) round($delay * 1_000_000));
        }
    }

    /**
     * once-S45: the pure backoff shape — hint honored, then bounded,
     * then jittered, then clamped to the run's remaining sleep budget:
     *
     * - no/absent hint    → DEFAULT_BACKOFF_SEC base;
     * - hint above the cap → MAX_BACKOFF_SEC base (the sidecar asked
     *   for space; we give a bounded measure of it, never an
     *   unbounded sleep that burns the run — the Retry-After token
     *   carries no promise a fork pool may keep);
     * - jitter ∈ [MIN_BACKOFF_SEC, BACKOFF_JITTER_SEC] is ADDED so the
     *   several fork children never wake in lockstep on the same hint
     *   (thundering herd back into the throttling endpoint).
     *
     * Total is then min()'d against $remainingBudgetSec, making
     * over-sleeping the run budget structurally impossible. Public as
     * the deterministic pin seam (the randomness is the jitter draw
     * only); mutation-reading cadence is pinned end-to-end in
     * tests/Unit/Ml/MlPair429BackoffTest.php.
     */
    public static function backoffDelaySec(?int $retryAfterSec, float $remainingBudgetSec): float
    {
        if ($remainingBudgetSec <= 0.0) {
            return 0.0;
        }
        $base   = $retryAfterSec === null
            ? self::DEFAULT_BACKOFF_SEC
            : min((float) max(0, $retryAfterSec), self::MAX_BACKOFF_SEC);
        $jitter = self::MIN_BACKOFF_SEC
            + (random_int(0, 1_000_000) / 1_000_000) * (self::BACKOFF_JITTER_SEC - self::MIN_BACKOFF_SEC);
        return min($base + $jitter, $remainingBudgetSec);
    }

    /**
     * once-S39: read the aggregate TED ledger — [units charged, verdicts
     * judged]. The pin seam for the serial-vs-fork-twin budget parity
     * (below-budget runs must show identical totals from both engines;
     * exact-hash and size-gated rides must show zero charge).
     *
     * @return array{0:int,1:int}
     */
    public function aggregateTedLedger(): array
    {
        return [$this->tedCostCharged, $this->tedVerdictsJudged];
    }

    /**
     * shell-S46: the single emit seam. Every tier this worker frames onto
     * the wire MUST round-trip the canonical \Phpdup\Clustering\MatchTier
     * vocabulary — MatchTier::from() raises ValueError for anything else,
     * so a future arm minting a drifting tier fails LOUD where it is
     * produced: in the fork child (WorkerPool's exit-status contract turns
     * a mid-chunk child death into a hard master-side error) or straight
     * through score() in the in-process zone. A stranded string can never
     * silently reach the parent's edge map.
     *
     * @return array{0: string, 1: string, 2: float, 3: string}
     */
    private static function edge(string $aId, string $bId, float $similarity, string $tier): array
    {
        MatchTier::from($tier);

        return [$aId, $bId, $similarity, $tier];
    }
}
