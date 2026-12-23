<?php
declare(strict_types=1);

namespace Phpdup\Similarity;

use PhpParser\Node;
use Phpdup\Fingerprint\ShapeletSketch;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\IdentifierIds;

/**
 * Tree edit distance using a Zhang-Shasha base with APTED-style heavy-path
 * decomposition and bounded early termination.
 *
 * Why not pure top-down with sequence-DP?
 *   The previous TreeEditDistance was a Selkow-style top-down recursion
 *   with O(n*m) sequence DP at every level. Worst-case it touches each
 *   sub-pair multiple times. This class:
 *
 *     1. linearises both trees into post-order arrays once, in the
 *        nodes' physical source order (siblings keep their statement
 *        sequence — see flatten()),
 *     2. precomputes the leftmost-leaf descendant for every node,
 *     3. identifies key-roots (Zhang-Shasha) — only those start a
 *        tree-distance DP, cutting redundant work,
 *     4. bounds the DP with an early-exit budget so that pairs too
 *        far apart to clear the similarity threshold stop filling
 *        cells once their running minimum passes it.
 *
 *     A legitimate APTED heavy-path optimisation reorders only the
 *     key-root TRAVERSAL order, never the serialized label sequence:
 *     Zhang-Shasha models ORDERED trees, so the sibling sequence is the
 *     statement sequence and permuting it silently erases source order
 *     (engine-007). We therefore keep physical order throughout.
 *
 * Per-pair inputs are memoised keyed by object identity of the tree root
 * (engine-009): the Clusterer scores a k-member component as ~k²/2 pairs
 * and every pair re-presented the same two immutable canonical trees, so
 * nodeCount/sketch/flatten/worstCost were recomputed once per pair.
 *
 * LIFETIME CONTRACT (engine-S33 / engine-035): all four memos are
 * \WeakMap — an entry lives exactly as long as its keyed root is alive
 * elsewhere, NOT as long as this instance. The accumulation law this
 * fixes: scoring inputs are per-analysis ASTs, but a distance object can
 * outlive them. The CLI hides the hazard behind a one-client-per-process
 * lifecycle (ClusterStage builds exactly one per run; PairScoreWorker
 * one per batch call), while serve/watch embedders keep a long-lived
 * instance across analyze() runs — and there the previous
 * \SplObjectStorage shape (strong keys) pinned EVERY canonical root
 * ever scored for the whole process lifetime, entries for trees the
 * pipeline had already released never becoming collectable. WeakMap
 * removes that retention: a dropped root dies on the next sweep, its
 * four entries evaporate with it, and the instance keeps serving the
 * roots the caller still retains — warm and bit-identical. The pins
 * (testDroppedRootsAreCollectableWhileRetainedOnesStayWarm +
 * testMemoValuesRetainNoNodeReference) prove the leak class is gone,
 * not merely bounded.
 *
 * WeakMap is chosen over the fallback clear() seam (the shape
 * CanonicalNodePool::clear() uses for the process-wide pool) because a
 * WeakMap entry only survives via its VALUE if the value references the
 * key — and no memo value here touches a node: countMemo/sketchMemo/
 * depthMemo hold ints/bools, tupleMemo holds scalar label/ll/kr/cost
 * lists. Every memo admits the weak shape, so no per-memo carve-out and
 * no embedder reset-ordering contract are needed. Object-identity
 * keying also subsumes the engine-009 `spl_object_id` recycling
 * defence — no id is ever stored, and an entry can never outlive its
 * own key to be seen by a recycled one.
 *
 * The memo caches INPUTS only — it can never answer a pair. Every entry
 * path, cold or cache-warm, runs the same budget-band gate before the
 * tuple/sketch memos can serve anything (engine-S09 r1, MEDIUM-1: one
 * gate for both paths, so an over-budget pair is refused identically
 * whether or not its inputs were already memoised).
 *
 * SELF-DEFENCE CEILING (engine-007): the caller-side max_ted_size gate
 * is a CONFIG value, and a raised knob hands this decoder trees it has
 * no obligation to survive — a near-identical pair just under a raised
 * cap pays the full key-root cross-product (quadratic time AND
 * quadratic treedist memory: every substituted row materialises a
 * whole m-wide array) and has measured past 120 s / fatal RSS on the
 * lane box. The decoder therefore defends itself: any pair with a
 * member larger than MAX_NODES is refused with REFUSE and a counted
 * pre-DP gate refusal BEFORE any DP allocation (the check rides
 * countOf()'s memoised node count, so it costs an O(n) walk at most,
 * once per distinct root). MAX_NODES is 4× the DEFAULT max_ted_size —
 * default postures (where the 800-node extraction ceiling already
 * bounds every block) never see it fire, which is why every golden and
 * every in-cap verdict stays bit-identical; it is strictly the
 * raised-knob hazard that self-defends here.
 *
 * The DP itself is budget-banded (engine-009, second half): cells whose
 * positional lower bound |r − c| already exceeds the budget cannot lie
 * on an accepting alignment, so they are never computed and read back as
 * the saturation value — and, since engine-S08 (engine-010), they are
 * never even allocated: forestDp's grid fills the band window, not the
 * matrix. Every cell is held in the capped domain
 * min(true, budget + 1), which is exact for every result the class
 * reports: a pair accepted above threshold carries its true cost
 * unchanged. A band-exceeding pair is never reported as a laundered
 * truncated number — ted() hands back the explicit OVER_BUDGET sentinel
 * and similarity() refuses it with the same constant the gates use
 * (engine-S09 r1, MEDIUM-2: explicit refusal, never silent truncation,
 * matching the engine-S01 df-cap house style).
 *
 * Returns a normalised similarity in [0, 1]:
 *     sim = 1 - TED(a,b) / max(cost-sum(a), cost-sum(b))
 * — the denominator is the larger of the two weighted cost sums
 * (engine-003), order-independent like the distance itself; under the
 * default unit model cost sum ≡ node count, so this is the familiar
 * 1 − TED/max(|a|,|b|).
 */
final class AptedDistance
{
    /**
     * The one refusal value this class reports. Both refusal paths — the
     * over-budget gates and the band-exceeding DP (via OVER_BUDGET) —
     * return it, so a cold computation and a memo-warm lookup can never
     * disagree on a rejected pair (engine-S09 r1, MEDIUM-1/MEDIUM-2).
     */
    public const REFUSE = 0.0;

    /**
     * Self-defence ceiling (engine-007): the largest post-order node
     * count this decoder will run a DP for, per tree. Derived constant,
     * one source of truth pinned by tests: 4 × Clusterer::DEFAULT_MAX_TED_SIZE
     * (800) = 3200. The default max_block_size extraction ceiling (800)
     * keeps every production pair fourfold under it, so the ceiling is
     * inert except under a raised max_ted_size knob — exactly the
     * hazard posture it defends. Refusing above it is a counted pre-DP
     * gate refusal (see diagnostics()['gate']).
     */
    public const MAX_NODES = 3200;

    /**
     * Sentinel returned by ted() when the true edit distance exceeds the
     * budget band. Engine-S09 r1 (MEDIUM-2) made this explicit: it lives
     * in the negative domain, strictly below every legitimate cost and
     * every reachable saturation value (min budget = 0 → cap ≥ 1), so it
     * can never be mistaken for — or arithmetically laundered into — a
     * distance. similarity() maps it to REFUSE.
     */
    private const OVER_BUDGET = -1;

    private readonly EditCostModel $costModel;
    private readonly int $scaler;
    private readonly bool $unnumbered;
    private readonly int $maxNodes;

    // engine-S09 r1 (LOW-3): hit-vs-cold and gate-vs-band refusals must
    // be observable, or the shared-gate pins (MEDIUM-1/MEDIUM-2) cannot
    // be written non-vacuously. Plain additive ints — the instance's only
    // state that grows with use, and it is O(counters) not O(trees)
    // (engine-S33: the memos themselves die with their keys); see
    // diagnostics().
    /** @var int DP-input tuple memo lookups served from a cached entry */
    private int $tupleMemoHits = 0;
    /** @var int DP-input tuple memo lookups that computed a fresh entry */
    private int $tupleMemoCold = 0;
    /** @var int pairs refused by a pre-DP gate (size delta / sketch bound / depth pre-flight / node-count ceiling) */
    private int $gateRefusals = 0;
    /** @var int pairs refused because their true distance exceeded the budget band */
    private int $bandRefusals = 0;

    /** @var \WeakMap<Node, int> post-order node count per live tree root */
    private \WeakMap $countMemo;

    /** @var \WeakMap<Node, int> 64-bit shapelet sketch per live tree root */
    private \WeakMap $sketchMemo;

    /** @var \WeakMap<Node, bool> depth pre-flight verdict per live tree root (engine-017) */
    private \WeakMap $depthMemo;

    /** @var \WeakMap<Node, array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int}> */
    private \WeakMap $tupleMemo;

    public function __construct(?EditCostModel $costModel = null, bool $unnumbered = false, int $maxNodes = self::MAX_NODES)
    {
        if ($maxNodes < 1) {
            throw new \InvalidArgumentException(
                'maxNodes must be >= 1 (0 or negative would refuse every DP pair); got ' . $maxNodes . '.',
            );
        }
        $this->costModel = $costModel ?? new EditCostModel(EditCostModel::MODEL_DEFAULT);
        $this->maxNodes  = $maxNodes;
        // Quantise per-node costs to small ints so the DP can stay
        // int-only. Scaler 2 covers the semantic-model {0.5, 1, 1.5, 2}
        // exactly as {1, 2, 3, 4}.
        $this->scaler = $this->costModel->model === EditCostModel::MODEL_DEFAULT ? 1 : 2;
        // Item 1.1 (§5a): un-number the `__V1`-style labels too, in
        // lockstep with NgramFingerprint's bag mode. Coarser labels can
        // only lower the edit cost (TED similarity is monotone ≥ the
        // numbered score), so every J-tier transition is an
        // improvement. false = byte-identical legacy behaviour.
        $this->unnumbered = $unnumbered;
        $this->countMemo  = new \WeakMap();
        $this->sketchMemo = new \WeakMap();
        $this->depthMemo  = new \WeakMap();
        $this->tupleMemo  = new \WeakMap();
    }

    /**
     * Test/profiling probe: has this instance already memoised the DP
     * inputs (flatten tuple) for the given tree root? engine-009's
     * acceptance pins the object-identity caching through this. engine-S33
     * narrows the honest claim: an entry exists exactly while the root is
     * alive, so this probes the live-entry window, not instance history.
     */
    public function hasMemoisedInputs(Node $node): bool
    {
        // WeakMap/ArrayAccess probe — offsetExists() over isset() for
        // identical semantics at every memo call site (engine-009 shape).
        return $this->tupleMemo->offsetExists($node);
    }

    /**
     * engine-S09 r1 (LOW-3): make the memo paths and the two refusal
     * sources observable. "hits" counts tuple-memo lookups served from a
     * cached entry, "cold" counts lookups that computed a fresh entry;
     * "gate" counts pre-DP refusals (size delta / sketch bound / depth
     * pre-flight / engine-007 node-count ceiling), "band" counts
     * OVER_BUDGET refusals from the banded DP. A pin that must prove a
     * cache-hit pair went through the SAME gate as a cold one reads
     * these instead of trusting a symmetric 0.0 == 0.0.
     *
     * @return array{hits: int, cold: int, gate: int, band: int}
     */
    public function diagnostics(): array
    {
        return [
            'hits' => $this->tupleMemoHits,
            'cold' => $this->tupleMemoCold,
            'gate' => $this->gateRefusals,
            'band' => $this->bandRefusals,
        ];
    }

    /**
     * @param Node $a
     * @param Node $b
     * @param float $threshold  abort as soon as the running cost passes
     *                          (1 − threshold) × max(cost-sum(a), cost-sum(b))
     *                          (engine-003: the denominator is the max of
     *                          both weighted cost sums, never the
     *                          node-count-selected one — under unit costs
     *                          the two coincide, under semantic weights
     *                          only the max keeps sim order-free); returns 0
     */
    public function similarity(Node $a, Node $b, float $threshold = 0.0): float
    {
        // engine-S15 (engine-017): depth pre-flight, FIRST gate at the
        // public entry. flatten()/ted() recurse per child slot and this
        // class used to survive deep input only by caller convention
        // (the BlockExtractor prune + 800-node ceiling). The decoder now
        // defends itself: an input nesting deeper than the one shared
        // budget CacheBlob::MAX_DEPTH is refused here — iteratively, via
        // CacheBlob::exceedsDepth, so the refusal check itself can never
        // reach the C stack — and never enters the recursive walks. The
        // refuse value is REFUSE, the same skip grammar
        // Clusterer/PairScoreWorker already apply to gate refusals.
        if ($this->depthExceeded($a) || $this->depthExceeded($b)) {
            $this->gateRefusals++;
            return self::REFUSE;
        }

        // The ONE budget-band gate (engine-S09 r1, MEDIUM-1): evaluated at
        // the top of EVERY entry path — cold or memo-warm — before the
        // tuple/sketch memos can serve a pair. A pair of over-budget
        // trees (size delta beyond what the threshold permits) is refused
        // here and never reaches the DP inputs, so the cache can never
        // answer a pair the cold path refuses, nor vice-versa. The sizes
        // ride countOf()'s input cache (engine-009): a memo count equals
        // a fresh walk by construction — the trees are immutable while
        // referenced — and testRefusalGateServesCacheHitPairsIdentically-
        // ToCold pins gate-equality through the diagnostics seam.
        $sa = $this->countOf($a);
        $sb = $this->countOf($b);
        if ($sa === 0 || $sb === 0) {
            return $sa === $sb ? 1.0 : self::REFUSE;
        }

        // engine-007 self-defence ceiling: a member larger than MAX_NODES
        // is refused BEFORE any DP allocation — no flatten tuple, no
        // treedist row, nothing. The caller-side max_ted_size gate is
        // config (a raised knob admits monsters); this decoder answers
        // for itself. Counted through the same gateRefusals seam as the
        // other pre-DP gates, and evaluated on every entry path (cold or
        // memo-warm) exactly like them: countOf() is memoised, so the
        // warm repeat costs an O(1) probe and refuses identically.
        // In-cap pairs (every default-posture pair — the 800-node
        // extraction ceiling keeps them fourfold under) are untouched,
        // bit for bit.
        if ($sa > $this->maxNodes || $sb > $this->maxNodes) {
            $this->gateRefusals++;
            return self::REFUSE;
        }

        $worstUpfront = max($sa, $sb);
        $sizeBudget = (int)ceil((1.0 - $threshold) * $worstUpfront);
        if (abs($sa - $sb) > $sizeBudget) {
            $this->gateRefusals++;
            return self::REFUSE;
        }

        // Tier-2 pre-filter: shapelet sketch. A 64-bit (node-type, depth)
        // histogram fingerprint; if Jaccard-by-popcount of the two
        // sketches falls below the threshold, the trees can't possibly
        // be that similar by tree-edit either. ~10 ALU ops vs O(n²) DP.
        // A sketch-gate refusal likewise never touches the tuple memo.
        if ($threshold > 0.0) {
            $skA = $this->sketchOf($a);
            $skB = $this->sketchOf($b);
            // Loose bound: tree-edit similarity is upper-bounded by the
            // fraction of overlapping (type,depth) buckets present in both
            // trees. A bucket overlap below threshold/2 leaves no room.
            if (ShapeletSketch::overlap($skA, $skB) < $threshold / 2.0) {
                $this->gateRefusals++;
                return self::REFUSE;
            }
        }

        $ta = $this->tupleOf($a);
        $tb = $this->tupleOf($b);
        $n = count($ta['labels']);
        $m = count($tb['labels']);
        if ($n === 0 || $m === 0) {
            return $n === $m ? 1.0 : self::REFUSE;
        }

        // Normalisation denominator (engine-003): the MAX of the two
        // trees' cost sums. The raw distance IS symmetric — insertion
        // and deletion charge the node's own cost, substitution charges
        // max(costA, costB) — so symmetry of the verdict is fully
        // decided by making the denominator order-free too. The previous
        // orientation-selected `$n >= $m ? $ta['worst'] : $tb['worst']`
        // picked the sum of whichever tree had MORE NODES (equal counts:
        // the first argument wins the tie), which under the semantic
        // model is not the larger sum (a node-cheap/call-heavy tree can
        // out-sum a node-rich/literal-cheap one), so sim(a,b) != sim(b,a)
        // and the banded budget inherited the same skew — accept/reject
        // verdicts depended on which block id sorted first.
        //
        // DEFAULT-MODEL IDENTITY (the golden zero-diff proof): with unit
        // costs tupleOf() sums n nodes at 1 scaled unit each, so
        // ta['worst'] === n and tb['worst'] === m; the old ternary then
        // evaluates to max(n, m) and max($ta['worst'], $tb['worst'])
        // evaluates to the same integer. Budget, DP and final division
        // are bit-identical on the default lane; only the semantic lane
        // moves (intended: id-ordering sensitivity dies).
        $worst = max($ta['worst'], $tb['worst']);
        $budget = (int)ceil((1.0 - $threshold) * $worst);

        $cost = $this->ted($ta, $tb, $budget);
        if ($cost === self::OVER_BUDGET) {
            // MEDIUM-2: the band truncated the computation — the true
            // distance exceeds the budget. Report the explicit refusal,
            // never a normalisation of the saturation value.
            $this->bandRefusals++;
            return self::REFUSE;
        }
        return 1.0 - ($cost / $worst);
    }

    /**
     * Memoised post-order node count (engine-009). The canonical trees
     * the Clusterer hands us are immutable for the run, so the walk runs
     * once per distinct root object instead of once per candidate pair —
     * and via the WeakMap, only for as long as that root is alive
     * (engine-S33 lifetime contract).
     */
    private function countOf(Node $node): int
    {
        if ($this->countMemo->offsetExists($node)) {
            return $this->countMemo[$node];
        }
        $count = AstSerializer::nodeCount($node);
        $this->countMemo[$node] = $count;
        return $count;
    }

    /** Memoised shapelet sketch (engine-009); see countOf() for the immutability contract. */
    private function sketchOf(Node $node): int
    {
        if ($this->sketchMemo->offsetExists($node)) {
            return $this->sketchMemo[$node];
        }
        $sketch = ShapeletSketch::sketch($node);
        $this->sketchMemo[$node] = $sketch;
        return $sketch;
    }

    /**
     * Memoised depth pre-flight verdict (engine-017): one iterative walk
     * per distinct root object against the shared budget
     * CacheBlob::MAX_DEPTH, not one per candidate pair — same engine-009
     * memo rationale as countOf()/sketchOf(), same immutability contract.
     */
    private function depthExceeded(Node $node): bool
    {
        if ($this->depthMemo->offsetExists($node)) {
            return $this->depthMemo[$node];
        }
        $over = CacheBlob::exceedsDepth([$node]);
        $this->depthMemo[$node] = $over;
        return $over;
    }

    /**
     * Memoised per-tree DP inputs (engine-009): the flatten tuple plus
     * the scaled per-label insert/delete costs and their sum (worstCost).
     * Cost quantisation depends on this instance's cost model and the
     * label stream on its `unnumbered` mode, which is exactly why the
     * memo lives on the instance rather than in a shared table.
     *
     * @return array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int}
     */
    private function tupleOf(Node $node): array
    {
        if ($this->tupleMemo->offsetExists($node)) {
            $this->tupleMemoHits++;
            return $this->tupleMemo[$node];
        }
        $this->tupleMemoCold++;
        $tuple = $this->flatten($node);
        $costs = [];
        $sum = 0;
        foreach ($tuple['labels'] as $label) {
            $cost = (int)round($this->costModel->cost($label) * $this->scaler);
            $costs[] = $cost;
            $sum += $cost;
        }
        $tuple['costs'] = $costs;
        $tuple['worst'] = max(1, $sum);
        $this->tupleMemo[$node] = $tuple;
        return $tuple;
    }

    /**
     * Run a Zhang-Shasha tree-edit-distance with bounded early exit.
     *
     * Budget early-exit is applied at this level: after each forestDp()
     * call returns the minimum cell value of the completed submatrix, if
     * that minimum exceeds the budget we return the OVER_BUDGET sentinel
     * immediately (engine-S09 r1, MEDIUM-2: an explicit refusal, not the
     * saturation value laundered through the acceptance comparison).
     * This ensures all treedist band cells for the current key-root pair
     * are written before the abort decision is made.
     *
     * The grid is band-sliced (engine-009's band, engine-S08's
     * allocation): the original `array_fill(0, $n, array_fill(0, $m, 0))`
     * paid a full n·m hash table on every pair — ~0.55M entries at the
     * 800-node gate size the Clusterer admits — for cells the band never
     * touches. engine-S08 (engine-010) narrows the forestDp window
     * itself: a per-key-root call no longer fills rows×cols cells, only
     * the rows×(2·budget+1) cells the band loop can ever read (plus the
     * two O(rows)/O(cols) base vectors). A cell missing from its row's
     * slice reads as the saturation value $cap, which is exactly what
     * the dense grid held there: unwritten cells are out-of-band by
     * construction and therefore exceed the budget.
     *
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T1
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T2
     */
    private function ted(array $T1, array $T2, int $budget): int
    {
        $n = count($T1['labels']); $m = count($T2['labels']);
        $cap = $budget + 1;

        // treedist[i][j] = distance between subtree rooted at i and subtree rooted at j;
        // a null row means "no cell of this row was ever in band", i.e. reads are $cap.
        /** @var array<int,array<int,int>|null> $treedist */
        $treedist = [];

        // For each pair of key-roots, compute forest distances; persist tree distances.
        foreach ($T1['kr'] as $i) {
            foreach ($T2['kr'] as $j) {
                $rowMin = $this->forestDp($i, $j, $T1, $T2, $treedist, $budget, $cap);
                if ($rowMin > $budget) {
                    // MEDIUM-2: the true distance exceeded the band — hand
                    // back the explicit refusal sentinel, never $cap (which
                    // is a capped DISTANCE value and must not travel the
                    // acceptance arithmetic).
                    return self::OVER_BUDGET;
                }
            }
        }
        $final = $treedist[$n - 1][$m - 1] ?? $cap;
        return $final > $budget ? self::OVER_BUDGET : $final;
    }

    /**
     * Forest-distance DP for the (key_root_a, key_root_b) pair.
     * Mutates $treedist in place. Returns the minimum entry written
     * to the matrix on this iteration so the caller can early-abort.
     *
     * CAPPED DOMAIN (engine-009): every cell holds min(true, $cap).
     * Each insert/delete costs at least one scaled unit, so a cell can
     * never sit below the positional lower bound |r − c| (triangle
     * argument over the alignment path, using TED(x, y) ≥ |size(x) −
     * size(y)| for the subtree jumps). Cells outside the band
     * |r − c| ≤ budget therefore exceed the budget and are never
     * computed — they sit in the row's saturation fill and read back as
     * $cap, which is their exact capped value. Every accepting alignment
     * (final cost ≤ budget) lies wholly inside the band, so reported
     * distances stay exact and only rejected pairs saturate — and those
     * report 0.0 similarity either way.
     *
     * CRITICAL INVARIANT: all band cells of the treedist submatrix for
     * this key-root pair (i.e., all in-band rows from $iL to $i and all
     * in-band columns from $jL to $j) are unconditionally written before
     * this method returns, regardless of whether the budget is exceeded.
     * This prevents stale cells from poisoning later key-root
     * computations via the Zhang-Shasha recurrence below. Early-abort
     * decision is made ONLY at the ted() level, after this method
     * returns.
     *
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T1
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T2
     * @param array<int,array<int,int>|null> $treedist lazily materialised rows
     */
    private function forestDp(
        int $i,
        int $j,
        array $T1,
        array $T2,
        array &$treedist,
        int $budget,
        int $cap,
    ): int {
        $LL1 = $T1['ll'];       $L1 = $T1['labels'];  $C1 = $T1['costs'];
        $LL2 = $T2['ll'];       $L2 = $T2['labels'];  $C2 = $T2['costs'];
        $iL = $LL1[$i];
        $jL = $LL2[$j];
        $rows = $i - $iL + 2;   // +2 because we need an extra "empty forest" row at index 0
        $cols = $j - $jL + 2;
        $lastCol = $cols - 1;
        $m2 = count($L2);

        // engine-S08 (engine-010): band-slice allocation. The dense
        // `array_fill(0, $rows, array_fill(0, $cols, $cap))` this
        // replaces filled rows×cols cells on every key-root call, while
        // the band loop below only ever computes rows×(2·budget+1) of
        // them — at production thresholds the fill touched 3–6× the
        // cells ever read, so allocation, not computation, set the
        // wall-time floor. Each row now materialises exactly its band
        // window as a packed slice:
        //
        //   lo(r) = max(1, r − budget),  hi(r) = min(lastCol, r + budget)
        //   $band[r][c − lo(r)] = cell (r, c) for c ∈ lo(r)..hi(r)
        //
        // plus the base column $fd0[r] (cell (r, 0): the saturated
        // insert-cost prefix) and row 0's in-band cells, stored as
        // $band[0]. The offset-indexed read rule is the plain probe
        // `$slice[$c − $lo] ?? $cap` — a column missing from the window
        // reads the saturation value, which is EXACTLY what the dense
        // grid held there. Out-of-band cells were never loop-written in
        // the dense grid (they kept the array_fill $cap), and the only
        // other never-looped cells — the base row 0 beyond its band —
        // saturate to $cap identically because every scaled insert cost
        // is ≥ 1 (prefix ≥ c ≥ budget + 1 = $cap). Every read therefore
        // returns the identical integer the dense grid returned:
        // behaviour is preserved cell for cell, and the dense-reference
        // equivalence pin in AptedDistanceTest replays that proof over a
        // seeded fixture set. The slice grid is call-local (fresh arrays
        // per key-root call), so per-row lazy saturation can never read
        // a stale cell from a previous call — the hazard the
        // shared-scratch alternative would have to defend. The
        // `max(0, …)` witnesses — in the base loops and (since once-S83,
        // at the source of the last five baseline InvalidArrayOffset
        // entries, retiring psalm-baseline.xml) on the band loop's
        // $abs_i/$abs_j definitions — assert non-negativity for psalm:
        // both expressions are mathematically ≥ 0 (iL/jL are leftmost-leaf
        // indices, and $r/$c start at 1) but psalm can't prove it from
        // the loop bounds alone. max(0, …) is a runtime no-op here; it
        // only narrows the inferred offset to int<0, max>, which is what
        // the list-shaped $L1/$L2/$LL1/$LL2 reads demand.
        /** @var array<int, int> $fd0 cell (r, 0) for every row (base column) */
        $fd0 = [0];
        /** @var array<int, array<int, int>> $band row r → packed cells for its band window */
        $band = [];
        // Windowed copies of the memoised costs, indexed by the local
        // (positive) row/column so the inner loop never offsets by a
        // derived index — same shape the pre-engine-009 loop used, only
        // without re-quantising labels (that is what tupleOf() caches).
        $costA = [];
        $run = 0;
        for ($r = 1; $r < $rows; $r++) {
            $absI = max(0, $iL + $r - 1);
            $costA[$r] = $C1[$absI];
            $run += $costA[$r];
            if ($run > $cap) {
                $run = $cap;
            }
            $fd0[$r] = $run;
        }
        // No loop ever reads a B cost past the last row's window edge:
        // c ≤ cHi(rows − 1) = min(lastCol, rows − 1 + budget).
        $needB = $rows - 1 + $budget;
        if ($needB > $lastCol) {
            $needB = $lastCol;
        }
        $costB = [];
        $run = 0;
        $rowZero = [];
        for ($c = 1; $c <= $needB; $c++) {
            $absJ = max(0, $jL + $c - 1);
            $costB[$c] = $C2[$absJ];
            $run += $costB[$c];
            if ($run > $cap) {
                $run = $cap;
            }
            if ($c <= $budget) {   // row 0's window is columns [1, min(lastCol, budget)]
                $rowZero[] = $run;
            }
        }
        $band[0] = $rowZero;

        // A row whose whole band is empty holds only cells with
        // |r − c| > budget, i.e. values ≥ $cap; starting each row's
        // running minimum at $cap reproduces the old exact-domain min()
        // without visiting those cells (its slice stays empty and every
        // read of it saturates).
        $observedMin = $cap;
        for ($r = 1; $r < $rows; $r++) {
            $abs_i = max(0, $iL + $r - 1);
            $costA_r = $costA[$r];
            $cLo = $r - $budget;
            if ($cLo < 1) {
                $cLo = 1;
            }
            $cHi = $r + $budget;
            if ($cHi > $lastCol) {
                $cHi = $lastCol;
            }

            $above = $band[$r - 1];
            $loA = $r - 1 - $budget;   // lo(r − 1) = max(1, (r − 1) − budget)
            if ($loA < 1) {
                $loA = 1;
            }
            // Rolling cell (r, c − 1): the dense grid's left-neighbour
            // read — the base column at the window's left edge, and
            // out-of-band saturation one step before it.
            $left = $cLo === 1 ? $fd0[$r] : $cap;
            // engine-009 band: only |r − c| ≤ budget can host a cell at or
            // under budget; everything else is already known > budget.
            $rowAligned = $LL1[$abs_i] === $iL;
            $prevR = $rowAligned ? 0 : $LL1[$abs_i] - $iL;
            $prevLo = $prevR - $budget;  // lo(prevR) = max(1, prevR − budget)
            if ($prevLo < 1) {
                $prevLo = 1;
            }
            $slice = [];
            $tdRow =& $treedist[$abs_i];   // null until this row's first write
            $rowMin = $cap;
            for ($c = $cLo; $c <= $cHi; $c++) {
                $abs_j = max(0, $jL + $c - 1);
                $costB_c = $costB[$c];

                $del = ($above[$c - $loA] ?? $cap) + $costA_r;
                $ins = $left + $costB_c;

                if ($rowAligned && $LL2[$abs_j] === $jL) {
                    // Substitution cost: 0 if labels match, max(costA, costB) otherwise.
                    $subCost = $L1[$abs_i] === $L2[$abs_j] ? 0 : ($costA_r > $costB_c ? $costA_r : $costB_c);
                    // Cell (r − 1, c − 1): the base column when c == 1,
                    // otherwise always inside the above row's window.
                    $sub = ($c === 1 ? $fd0[$r - 1] : ($above[$c - 1 - $loA] ?? $cap)) + $subCost;
                    $best = self::min3($del, $ins, $sub);
                    if ($best > $cap) {
                        $best = $cap;
                    }
                    $slice[] = $best;
                    if ($tdRow === null) {
                        $tdRow = array_fill(0, $m2, $cap);
                    }
                    $tdRow[$abs_j] = $best;
                } else {
                    // Zhang-Shasha forest jump into cell (prevR, ll) of
                    // the same sliced grid: base column, window offset,
                    // or $cap when the cell lies out of that row's band.
                    $ll = $LL2[$abs_j] - $jL;
                    $sub = ($ll === 0 ? $fd0[$prevR] : ($band[$prevR][$ll - $prevLo] ?? $cap))
                        + ($tdRow === null ? $cap : $tdRow[$abs_j]);
                    $best = self::min3($del, $ins, $sub);
                    if ($best > $cap) {
                        $best = $cap;
                    }
                    $slice[] = $best;
                }
                $left = $best;
                if ($best < $rowMin) {
                    $rowMin = $best;
                }
            }
            unset($tdRow);
            $band[$r] = $slice;
            if ($rowMin < $observedMin) {
                $observedMin = $rowMin;
            }
        }
        return $observedMin;
    }

    private static function min3(int $a, int $b, int $c): int
    {
        $m = $a;
        if ($b < $m) $m = $b;
        if ($c < $m) $m = $c;
        return $m;
    }

    /**
     * Linearise a node's subtree to the arrays Zhang-Shasha needs:
     *   labels[i]  — label of post-order node i
     *   ll[i]      — index of leftmost-leaf descendant of i
     *   kr         — sorted list of key-root indices
     *
     * Children are emitted in their physical source order. The sibling
     * sequence is the statement sequence, so reordering it (an earlier
     * size-sort) permuted the comparison model and made statement-
     * permuted clones score edit distance 0 (engine-007). Any heavy-
     * path-style speedup belongs to key-root traversal order only, not
     * to this serialized sequence.
     *
     * @return array{labels: list<string>, ll: list<int>, kr: list<int>}
     */
    private function flatten(Node $root): array
    {
        $labels = [];
        $ll = [];
        $hasLeftSibling = [];
        $unnumbered = $this->unnumbered;

        // Visit children in physical source order; the walk returns a
        // tuple (leftmost-leaf-index, own-post-order-index) of the node
        // it just placed.
        $walk = static function (Node $node, bool $hasLeft) use (&$walk, &$labels, &$ll, &$hasLeftSibling, $unnumbered): array {
            $children = self::orderedChildren($node);

            $myLeftmost = null;
            foreach ($children as $idx => $child) {
                $childInfo = $walk($child, $idx > 0);
                if ($idx === 0) {
                    $myLeftmost = $childInfo['leftmost'];
                }
                // Record whether the child node itself has a left sibling.
                $hasLeftSibling[$childInfo['idx']] = $idx > 0;
            }

            $labels[] = self::labelOf($node, $unnumbered);
            $myIdx = count($labels) - 1;
            $hasLeftSibling[$myIdx] = $hasLeft;
            $ll[$myIdx] = $myLeftmost ?? $myIdx;
            return ['leftmost' => $ll[$myIdx], 'idx' => $myIdx];
        };
        $walk($root, false); // the root has no left sibling

        $n = count($labels);
        $kr = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i === $n - 1 || ($hasLeftSibling[$i] ?? false)) {
                $kr[] = $i;
            }
        }
        sort($kr);

        return ['labels' => $labels, 'll' => $ll, 'kr' => $kr];
    }

    /** @return list<Node> */
    private static function orderedChildren(Node $node): array
    {
        $children = [];
        foreach ($node->getSubNodeNames() as $sub) {
            $val = $node->$sub;
            if ($val instanceof Node) {
                $children[] = $val;
            } elseif (is_array($val)) {
                foreach ($val as $v) {
                    if ($v instanceof Node) {
                        $children[] = $v;
                    }
                }
            }
        }
        return $children;
    }

    private static function labelOf(Node $node, bool $unnumbered = false): string
    {
        $type = AstSerializer::shortType($node);
        $scalar = AstSerializer::scalarPart($node);
        if ($scalar === null) {
            // engine-S11 (engine-013): a by-ref or spread Arg/Param must
            // not be a free relabel to the TED lens. The label now
            // carries the very TYPE_APPEND fragment walk() puts in the
            // serializer stream — one AstSerializer::propTag() source,
            // no duplicated flag branch — so `f($x)` vs `f(&$x)` and
            // `f(...$xs)` vs `f($xs)` charge a substitution. Full-sweep
            // arm (every composite, not just Arg/Param): the /tmp golden
            // measurement came back zero-delta, so the finding's primary
            // fix ships in full (reviews/exec/engine-S11.impl.md). The
            // serializer stream is unchanged (walk still owns propTag),
            // so the exact tier — which always saw the flags — holds.
            $label = $type . AstSerializer::propTag($node);
        } else {
            $label = $type . '|' . $scalar;
        }
        // Engine-S02a: name stamps fold in both modes (similarity tiers
        // are vocabulary-agnostic by aggressive mode's contract); the
        // first-occurrence counters stay behind the item-1.1 knob, in
        // lockstep with NgramFingerprint via this shared helper.
        $label = IdentifierIds::foldStamps($label);
        return $unnumbered ? IdentifierIds::strip($label) : $label;
    }
}
