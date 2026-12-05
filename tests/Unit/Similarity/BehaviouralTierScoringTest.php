<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Similarity;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Semantic\ControlFlowGraph;
use Phpdup\Similarity\BehaviouralSimilarity;

/**
 * once-S162 — the CFG-shape band of {@see BehaviouralSimilarity}, the
 * fifth evidence band that rides the `--scorer=behavioural` arming.
 *
 * The unarmed four-band formula is pinned byte-identically by the
 * S31a catalog tests (BehaviouralSimilarityTest); THIS file pins the
 * armed side: the band's counter-vector law, its band-local empty
 * skip, and the unarmed-invariance of every path that does not
 * inject a graph.
 *
 * All expected values were MEASURED against the shipped scoring
 * classes at this commit (not hand-derived): the pins are the truth
 * of the cascade, and a normalizer/walk drift that moves a number
 * must move the law too — so it fails here, visibly.
 */
final class BehaviouralTierScoringTest extends TestCase
{
    private BehaviouralSimilarity $unarmed;

    private BehaviouralSimilarity $armed;

    protected function setUp(): void
    {
        $this->unarmed = new BehaviouralSimilarity();
        $this->armed   = new BehaviouralSimilarity(cfg: new ControlFlowGraph());
    }

    /**
     * Full-chain canonical: parse → extract → aggressive-normalize
     * (the pipeline's own posture — every canonical fed to the scorer
     * in production rode this chain before scoring).
     *
     * @return list<Node>
     */
    private function canon(string ...$code): array
    {
        $out = [];
        foreach ($code as $i => $src) {
            $stmts = (new AstParser())->parseCode($src);
            $this->assertNotNull($stmts, "fixture #{$i} must parse");
            $block = (new BlockExtractor(minSize: 1, maxSize: 100000))->extract("probe{$i}.php", $stmts)[0];
            (new Normalizer(mode: 'aggressive'))->normalize($block);
            $out[] = $block->canonical;
        }
        return $out;
    }

    public function testBothZeroShapeVectorsSkipTheBandEntirely(): void
    {
        // The band-local empty law applied to the CFG band: control flow
        // on NEITHER side (echo-only straight-line pairs: zero branches,
        // loops, returns, throws, catches — spread == 0) contributes no
        // weight and no evidence; arming the graph is a strict no-op
        // here, not a pull toward 1.0.
        [$a, $b] = $this->canon(
            "<?php\nfunction s1(\$p) {\n    \$q = \$p + 1;\n    echo \$q;\n}\n",
            "<?php\nfunction s2(\$p) {\n    \$q = \$p + 2;\n    echo \$q;\n}\n",
        );

        $off = $this->unarmed->similarity($a, $b);
        $on  = $this->armed->similarity($a, $b);
        $this->assertSame($off, $on, 'a skipped band must leave the float byte-identical');
        $this->assertSame(1.0, $on, 'measured baseline of this pair (identical var/side-effect bands)');
    }

    public function testShapeMatchLiftsAPartiallyDivergentPair(): void
    {
        // foreach vs for accumulator: the normalized call sets and var
        // sets differ (one side uses count()), so the unarmed formula
        // lands mid-range; the CFG vectors are EQUAL (one loop, one
        // branch, one return each) and the band contributes 1.0.
        [$a, $b] = $this->canon(
            "<?php\nfunction sum_foreach(\$items) {\n    \$total = 0;\n    foreach (\$items as \$value) {\n        if (\$value > 0) {\n            \$total = \$total + \$value;\n        }\n    }\n    return \$total;\n}\n",
            "<?php\nfunction sum_for(\$items) {\n    \$total = 0;\n    for (\$index = 0; \$index < count(\$items); \$index++) {\n        \$value = \$items[\$index];\n        if (\$value > 0) {\n            \$total = \$total + \$value;\n        }\n    }\n    return \$total;\n}\n",
        );

        $off = $this->unarmed->similarity($a, $b);
        $on  = $this->armed->similarity($a, $b);
        $this->assertEqualsWithDelta(0.625, $off, 1e-9, 'measured unarmed baseline (var/call/return/side bands)');
        $this->assertEqualsWithDelta(0.6785714285714286, $on, 1e-9, 'measured armed pull-up: identical shape vectors band at 1.0');
        $this->assertGreaterThan($off, $on);
    }

    public function testDisjointControlFlowShapeDilutesAPerfectPair(): void
    {
        // if/else-max vs ternary-max: all four baseline bands agree at
        // 1.0 (same vars, no calls, same return shape, both pure) but
        // the CFG vectors differ (one branch vs none) — the band scores
        // 1 - 1/3 and dilutes the perfect pair.
        [$a, $b] = $this->canon(
            "<?php\nfunction maxif(\$a, \$b) {\n    if (\$a > \$b) { \$m = \$a; } else { \$m = \$b; }\n    return \$m;\n}\n",
            "<?php\nfunction maxter(\$a, \$b) {\n    \$m = \$a < \$b ? \$b : \$a;\n    return \$m;\n}\n",
        );

        $this->assertSame(1.0, $this->unarmed->similarity($a, $b));
        $this->assertEqualsWithDelta(0.9333333333333333, $this->armed->similarity($a, $b), 1e-12);
    }

    public function testOneSidedStructureScoresZeroOnTheBandAndPenalises(): void
    {
        // Band-local empty law's one-sided clause: structure on one
        // side only is EVIDENCE FOR DISLIKE — the band contributes
        // 1 - delta/spread, here (1+1 shared returns vs branches asym):
        // 0.9524 dilutes the perfect baseline.
        [$a, $b] = $this->canon(
            "<?php\nfunction plain(\$x) {\n    \$y = abs(\$x);\n    return \$y;\n}\n",
            "<?php\nfunction guarded(\$x) {\n    if (\$x > 0) { \$y = abs(\$x); } else { \$y = 0 - \$x; }\n    return \$y;\n}\n",
        );

        $this->assertSame(1.0, $this->unarmed->similarity($a, $b));
        $this->assertEqualsWithDelta(0.9523809523809524, $this->armed->similarity($a, $b), 1e-12);
    }

    public function testNoOpPairsStayZeroEvidenceEvenArmed(): void
    {
        // Written law (engine-015) survives the fifth band: two no-op
        // blocks carry no bag AND no control-flow evidence — every
        // band is skipped, so the pair scores 0.0 "no claim", never a
        // vacuous 1.0. This is the both-empty spread guard in action.
        [$a, $b] = $this->canon(
            "<?php\nfunction noop_a(): void { }\n",
            "<?php\nfunction noop_b(): void { }\n",
        );

        $this->assertSame(0.0, $this->unarmed->similarity($a, $b));
        $this->assertSame(0.0, $this->armed->similarity($a, $b));
    }

    public function testUnarmedInstancesNeverConsultTheGraph(): void
    {
        // Byte-identity of the DEFAULT path at the class seam: the same
        // divergent pair the armed instance dilutes above scores its
        // legacy four-band value when NO graph is injected — and the
        // two-arg constructor posture (summarizer/dbTagger) is
        // unchanged for every existing caller.
        [$a, $b] = $this->canon(
            "<?php\nfunction maxif(\$a, \$b) {\n    if (\$a > \$b) { \$m = \$a; } else { \$m = \$b; }\n    return \$m;\n}\n",
            "<?php\nfunction maxter(\$a, \$b) {\n    \$m = \$a < \$b ? \$b : \$a;\n    return \$m;\n}\n",
        );
        $legacy = new BehaviouralSimilarity(new \Phpdup\Semantic\DataflowSummarizer(), new \Phpdup\Semantic\DbOperationTagger());

        $this->assertSame(1.0, $legacy->similarity($a, $b));
        $this->assertSame(1.0, $this->unarmed->similarity($a, $b));
    }

    public function testReturnLiteralPlaceholdersStillFormTheArmedLane(): void
    {
        // The fork belt's B-A/B-B synthetic shape: raw (un-normalized)
        // single-return placeholders are behaviourally identical under
        // both instances — return-shape, side-effect and CFG vectors
        // all agree — which is exactly why the armed fork arm accepts
        // them (PairScoreWorkerTierBeltTest::testBehaviouralLaneEmits...).
        $a = new Return_(new String_('B-A'));
        $b = new Return_(new String_('B-B'));

        $this->assertSame(1.0, $this->unarmed->similarity($a, $b));
        $this->assertSame(1.0, $this->armed->similarity($a, $b));
    }
}
