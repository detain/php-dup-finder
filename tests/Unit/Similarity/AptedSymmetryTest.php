<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Similarity;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Similarity\AptedDistance;
use Phpdup\Similarity\EditCostModel;

/**
 * engine-003 (eng-04) — cross-orientation symmetry of TED similarity.
 *
 * The raw ordered-tree edit distance is symmetric by construction:
 * insert/delete charge the moved node's own cost and substitution
 * charges max(costA, costB). The OLD normalisation broke that: sim
 * divided by the cost sum of whichever tree had MORE NODES (equal
 * counts: the first argument's sum won the `>=` tie), so under the
 * semantic model — where cost sum and node count disagree (calls 2.0,
 * control 1.5, literals 0.5) — similarity(a, b) != similarity(b, a)
 * and the banded budget ceil((1-t) * worst) inherited the same skew.
 * Because the Clusterer passes every pair in strcmp-ascending block-id
 * order, the accept/reject verdict was decided by which block's id
 * sorted first — file-path rename sensitivity.
 *
 * The fix: worst = max(cost-sum(a), cost-sum(b)) — a symmetric
 * denominator for a symmetric distance. These pins:
 *   - the finding's t=0.76 flip case, both orientations equal and both
 *     ACCEPT (pre-fix (a,b)=0.77778 ACCEPT vs (b,a)=0.75000 REJECT);
 *   - the seeded property: >= 200 random tree pairs, all four
 *     configurations (default/semantic × numbered/unnumbered), four
 *     thresholds, assertSame(similarity(a,b), similarity(b,a)) —
 *     determinism from mt_srand, so the corpus is frozen, not random
 *     per run;
 *   - non-vacuity witnesses: the roster must actually contain
 *     unequal-sum pairs (the orientation-sensitive shape the old code
 *     broke on) and strictly-interior accepted scores (the equality is
 *     compared on real values, not only on 0.0/1.0 bookends).
 *
 * The default lane provably cannot move (cost sum == node count makes
 * max() the identity of the old ternary) — that identity is what keeps
 * the three frozen goldens byte-identical; it is witnessed here on the
 * seeded corpus and derived in reviews/exec/eng-04.impl.md.
 */
final class AptedSymmetryTest extends TestCase
{
    /**
     * The finding's evidence pair, verbatim. Post-fix both orientations
     * normalise by the larger cost sum (27 scaled units, d = 6):
     * similarity == 1 - 6/27 == 0.7777... >= 0.76 on BOTH arms — the
     * flip is gone because the orientation no longer picks the
     * denominator. Pre-fix on this base: (a,b)=0.77777778 (node-count
     * tie sent it to A's sum 27) while (b,a)=0.75000000 (A's sum of 24
     * — B is one node-cheaper by weight at equal size), i.e. ACCEPT
     * versus REJECT at the same 0.76 threshold.
     */
    public function testFindingFlipCaseIsOrderIndependentAtTheZero76Threshold(): void
    {
        $a = $this->canonical('<?php function q1($a) { $b = $a->m(); return $b; }');
        $b = $this->canonical('<?php function q2($a) { $b = $a[\'k\']; return $b; }');
        $semantic = new EditCostModel(EditCostModel::MODEL_SEMANTIC);

        $ab = (new AptedDistance($semantic))->similarity($a, $b, 0.76);
        $ba = (new AptedDistance($semantic))->similarity($b, $a, 0.76);

        $this->assertSame($ab, $ba, 'engine-003 flip case: both orientations must answer identically');
        $this->assertSame(1.0 - 6.0 / 27.0, $ab, 'both arms ride the MAX cost sum (27), d = 6');
        $this->assertGreaterThanOrEqual(0.76, $ab, 'the agreed verdict at 0.76 is ACCEPT on both arms');
        $this->assertGreaterThanOrEqual(0.76, $ba, 'the agreed verdict at 0.76 is ACCEPT on both arms');

        // The band asymmetry from the finding (t=0.8: value vs
        // OVER_BUDGET refusal) is the same defect class: equal answers.
        $ab8 = (new AptedDistance($semantic))->similarity($a, $b, 0.80);
        $ba8 = (new AptedDistance($semantic))->similarity($b, $a, 0.80);
        $this->assertSame($ab8, $ba8, 'engine-003: the banded refusal must also be orientation-free');

        // And the mutation witness lives here: reverting to the
        // node-count-selected ternary re-introduces the 0.75000000/0.77777778
        // split and fails the assertSame directly above on the (b,a) arm.
    }

    /**
     * The seeded property: every generated pair, every configuration,
     * every threshold answers identically under swapped orientation —
     * on a fresh instance AND on a shared memo-warm instance (the
     * tuple memo must not reintroduce an order dependence).
     */
    public function testSeededTreePairsAreSymmetricAcrossOrientationsAndModels(): void
    {
        $trees = [];
        foreach (self::treeSpecs() as $idx => [$seed, $budget]) {
            mt_srand($seed);
            $trees[$idx] = self::growTree($budget);
        }

        $shared = [];
        foreach (self::configs() as $config => [$model, $unnumbered]) {
            $shared[$config] = new AptedDistance($model, $unnumbered);
        }

        $arms = 0;
        $interior = 0;
        $unequalSumPairs = 0;
        $tupleOf = new \ReflectionMethod(AptedDistance::class, 'tupleOf');
        $tupleOf->setAccessible(true);

        foreach (self::configs() as $config => [$model, $unnumbered]) {
            $probe = new AptedDistance($model, $unnumbered);
            foreach ($trees as $i => $treeA) {
                foreach ($trees as $j => $treeB) {
                    if ($j <= $i) {
                        continue;
                    }
                    $arms++;
                    if ($config === 'semantic'
                        && $tupleOf->invoke($probe, $treeA)['worst'] !== $tupleOf->invoke($probe, $treeB)['worst']) {
                        $unequalSumPairs++;
                    }
                    $fresh = new AptedDistance($model, $unnumbered);
                    foreach ([0.0, 0.5, 0.76, 0.9] as $threshold) {
                        $freshAB = $fresh->similarity($treeA, $treeB, $threshold);
                        $freshBA = $fresh->similarity($treeB, $treeA, $threshold);
                        $this->assertSame(
                            $freshAB,
                            $freshBA,
                            "engine-003: seeded pair t$i~t$j [$config] at $threshold is orientation-asymmetric"
                        );
                        if ($freshAB > AptedDistance::REFUSE && $freshAB < 1.0) {
                            $interior++;
                        }
                        // The memo-warm leg rides the shared instance at
                        // the two verdict-shaping thresholds: the exact
                        // arm (t=0.0, widest band) and the flip-case
                        // band (0.76). Cold/warm symmetry on every other
                        // threshold adds nothing the per-arm
                        // fresh-instance equality does not already pin.
                        if ($threshold === 0.0 || $threshold === 0.76) {
                            $warmAB = $shared[$config]->similarity($treeA, $treeB, $threshold);
                            $warmBA = $shared[$config]->similarity($treeB, $treeA, $threshold);
                            $this->assertSame(
                                $warmAB,
                                $warmBA,
                                "engine-003: memo-warm pair t$i~t$j [$config] at $threshold is orientation-asymmetric"
                            );
                            $this->assertSame($freshAB, $warmAB, 'memo-warm must equal cold');
                        }
                    }
                }
            }
        }

        // The property roster: 22 trees ⇒ 231 pairs, >= the 200 the
        // acceptance demands.
        $this->assertGreaterThanOrEqual(200, $arms, 'seeded pair roster must reach 200 pairs');
        // Non-vacuity 1: the semantic lane must actually carry pairs the
        // OLD denominator selection disagreed on (unequal cost sums) —
        // without them every pair would be equal-sum and the symmetry
        // pin could pass on a corpus that never exercised the fix.
        $this->assertGreaterThanOrEqual(50, $unequalSumPairs, 'semantic roster must carry unequal-cost-sum pairs');
        // Non-vacuity 2: at least some equalities are on strictly
        // interior values, not only saturation bookends.
        $this->assertGreaterThan(0, $interior, 'no arm produced an accepted score strictly inside (0,1) — symmetry compared only constants');
    }

    /**
     * The default lane keeps the pre-fix scores EXACTLY (identity
     * proof): unit costs make worst == node count, so max() selects the
     * same integer the old ternary did. Witnessed on the seeded corpus:
     * every default-config orientation pair equals the value computed
     * from the node-count formula 1 - d/max(n,m) reproduced through the
     * threshold-0 exact arm of the same class (which cannot have moved
     * the denominator unless the sums moved — this pins that the sums
     * ARE the counts).
     */
    public function testDefaultModelWorstEqualsNodeCountOnTheSeededCorpus(): void
    {
        $tupleOf = new \ReflectionMethod(AptedDistance::class, 'tupleOf');
        $tupleOf->setAccessible(true);
        $d = new AptedDistance();
        $checked = 0;
        foreach (self::treeSpecs() as [$seed, $budget]) {
            mt_srand($seed);
            $tree = self::growTree($budget);
            $tuple = $tupleOf->invoke($d, $tree);
            $n = count($tuple['labels']);
            $this->assertSame(
                $n,
                $tuple['worst'],
                'default model: per-node cost is exactly 1 scaled unit, so the cost sum IS the node count'
            );
            $checked++;
        }
        $this->assertSame(count(self::treeSpecs()), $checked);
        $this->assertGreaterThan(0, $checked);
    }

    /**
     * @return array<int, array{0: int, 1: int}> [seed, node-budget] per tree
     */
    private static function treeSpecs(): array
    {
        $specs = [];
        $budgets = [5, 7, 9, 12, 15, 18, 6, 8, 10, 13, 16, 20,
                    7, 9, 11, 14, 17, 5, 8, 12, 19, 6];
        foreach ($budgets as $idx => $budget) {
            $specs[$idx] = [201 + $idx, $budget];
        }
        return $specs;
    }

    /**
     * @return array<string, array{0: ?EditCostModel, 1: bool}>
     */
    private static function configs(): array
    {
        $semantic = new EditCostModel(EditCostModel::MODEL_SEMANTIC);
        return [
            'default'    => [null, false],
            'semantic'   => [$semantic, false],
            'unnumbered' => [null, true],
            'sem-unnum'  => [$semantic, true],
        ];
    }

    /**
     * Deterministic seeded tree generator over an ordinary php-parser
     * expression alphabet (flatten() walks getSubNodeNames(), so any
     * Node subgraph is a valid Zhang-Shasha input). Literal-cheap and
     * call-expensive nodes are both in play, so the semantic cost sums
     * disagree with node counts across the corpus — exactly the shape
     * the old orientation-selected denominator broke on.
     */
    private static function growTree(int $budget): \PhpParser\Node
    {
        if ($budget <= 2) {
            switch (mt_rand(1, 6)) {
                case 1:
                case 2:
                    return new \PhpParser\Node\Expr\Variable(['x', 'y', 'z'][mt_rand(0, 2)]);
                case 3:
                    return new \PhpParser\Node\Scalar\Int_(mt_rand(0, 3));
                case 4:
                    return new \PhpParser\Node\Scalar\String_(['a', 'b'][mt_rand(0, 1)]);
                case 5:
                    return new \PhpParser\Node\Expr\ConstFetch(new \PhpParser\Node\Name(['true', 'null'][mt_rand(0, 1)]));
                default:
                    return new \PhpParser\Node\Expr\Variable(['x', 'y', 'z'][mt_rand(0, 2)]);
            }
        }
        switch (mt_rand(1, 7)) {
            case 1:
            case 2:
                $ops = [
                    \PhpParser\Node\Expr\BinaryOp\Mul::class,
                    \PhpParser\Node\Expr\BinaryOp\Plus::class,
                    \PhpParser\Node\Expr\BinaryOp\Concat::class,
                    \PhpParser\Node\Expr\BinaryOp\Equal::class,
                ];
                $k = mt_rand(1, intdiv($budget - 1, 2));
                $cls = $ops[mt_rand(0, 3)];
                return new $cls(self::growTree($k), self::growTree($budget - 1 - $k));
            case 3:
                $argc = mt_rand(1, min(3, max(1, intdiv($budget - 1, 2))));
                $args = [];
                $left = $budget - 1;
                for ($a = 0; $a < $argc; $a++) {
                    $k = $a === $argc - 1 ? max(1, $left) : max(1, intdiv($left, $argc - $a));
                    $args[] = new \PhpParser\Node\Arg(self::growTree($k));
                    $left -= $k;
                }
                return new \PhpParser\Node\Expr\FuncCall(new \PhpParser\Node\Name('f' . mt_rand(1, 3)), $args);
            case 4:
                return new \PhpParser\Node\Expr\MethodCall(
                    new \PhpParser\Node\Expr\Variable(['x', 'y'][mt_rand(0, 1)]),
                    'm' . mt_rand(1, 3),
                    $budget >= 4 ? [new \PhpParser\Node\Arg(self::growTree($budget - 3))] : []
                );
            case 5:
                $cnt = mt_rand(1, min(3, max(1, intdiv($budget - 1, 2))));
                $items = [];
                $left = $budget - 1;
                for ($a = 0; $a < $cnt; $a++) {
                    $k = $a === $cnt - 1 ? max(1, $left) : max(1, intdiv($left, $cnt - $a));
                    $items[] = new \PhpParser\Node\ArrayItem(self::growTree($k));
                    $left -= $k;
                }
                return new \PhpParser\Node\Expr\Array_($items);
            case 6:
                return new \PhpParser\Node\Expr\Assign(
                    new \PhpParser\Node\Expr\Variable(['x', 'y'][mt_rand(0, 1)]),
                    self::growTree($budget - 2)
                );
            default:
                return new \PhpParser\Node\Expr\BooleanNot(self::growTree($budget - 1));
        }
    }

    private function canonical(string $code, string $mode = 'aggressive'): \PhpParser\Node
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $stmts = $parser->parseCode($code);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        (new Normalizer($mode))->normalize($blocks[0]);
        return $blocks[0]->canonical;
    }
}
