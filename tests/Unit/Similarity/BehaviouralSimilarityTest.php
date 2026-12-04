<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Similarity;

use PHPUnit\Framework\TestCase;
use Phpdup\Parsing\AstParser;
use Phpdup\Semantic\DataflowSummarizer;
use Phpdup\Similarity\BehaviouralSimilarity;

final class BehaviouralSimilarityTest extends TestCase
{
    public function testIdenticalBodiesScoreHigh(): void
    {
        $a = $this->stmts('<?php function f($x) { return $x + 1; }');
        $b = $this->stmts('<?php function g($x) { return $x + 1; }');
        $this->assertGreaterThan(0.8, (new BehaviouralSimilarity())->similarity($a, $b));
    }

    public function testForeachVsArrayReduceShareSomeBehaviour(): void
    {
        $a = $this->stmts('<?php function s($items) { $sum = 0; foreach ($items as $i) { $sum += $i; } return $sum; }');
        $b = $this->stmts('<?php function s($items) { return array_reduce($items, fn($a, $b) => $a + $b, 0); }');
        $sim = (new BehaviouralSimilarity())->similarity($a, $b);
        $this->assertGreaterThan(0.0, $sim, 'should detect some similarity even with different control flow');
    }

    public function testWildlyDifferentBodiesScoreLow(): void
    {
        $a = $this->stmts('<?php function add($x, $y) { return $x + $y; }');
        $b = $this->stmts('<?php function send($payload) { $http->post("/api", $payload); echo "ok"; }');
        $this->assertLessThan(0.3, (new BehaviouralSimilarity())->similarity($a, $b));
    }

    public function testSummariserCapturesCallsAndSideEffects(): void
    {
        $node = $this->stmts('<?php function f($x) { $logger->log("hi"); return $x + 1; }');
        $summary = (new DataflowSummarizer())->summarize($node);
        $this->assertArrayHasKey('log', $summary['calls']);
        $this->assertTrue($summary['sideEffects']);
    }

    public function testDbTagBoostsScoreForCrossLibraryReads(): void
    {
        // Two functions doing the same single-read operation across
        // different DB libraries should score *higher* than the
        // baseline call-name Jaccard alone — the DB op-tag band
        // collapses the library/extension swap.
        $eloquent = $this->stmts('<?php function f($id) { return User::find($id); }');
        $pdo      = $this->stmts('<?php function f($pdo, $id) {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$id]);
            return $stmt->fetch();
        }');
        $sim = (new BehaviouralSimilarity())->similarity($eloquent, $pdo);
        // Bare AST signal (call names like find vs prepare) gives a
        // very low score; the tag band lifts it materially.
        $this->assertGreaterThan(0.2, $sim,
            'cross-library DB reads should score noticeably above zero with the tag band');
    }

    public function testNonDbBlocksAreUnaffectedByTagBand(): void
    {
        // Pure-arithmetic blocks have empty tag bags, so under the
        // band-local empty convention (engine-015) the DB band is
        // SKIPPED entirely — it contributes neither a free 2/8 floor
        // nor any weight. Identical pure functions still score high
        // on the evidence bands, distinct ones still score low.
        $a = $this->stmts('<?php function add($x, $y) { return $x + $y; }');
        $b = $this->stmts('<?php function send($p) { $http->post("/api", $p); echo "ok"; }');
        // Different shapes score zero on every live band (vars/calls
        // disjoint, returns Plus vs none, side-effect flags differ);
        // the skipped tag band gifts nothing.
        $this->assertLessThan(0.55, (new BehaviouralSimilarity())->similarity($a, $b));
    }

    public function testAllEmptyPairScoresZeroNotOne(): void
    {
        // Written law (engine-015): two no-op blocks carry no
        // behavioural evidence at all — every bag band is skipped
        // and the pair scores 0.0 "no evidence", never the old
        // 1.0 "identical behaviour" the empty-empty convention
        // gifted (each of the five bands hit its ceiling).
        $a = $this->stmts('<?php function f(): void {}');
        $b = $this->stmts('<?php function g(): void {}');
        $sim = (new BehaviouralSimilarity())->similarity($a, $b);
        $this->assertSame(0.0, $sim, 'all-bands-empty must score 0.0 ("no evidence")');
        $this->assertLessThan(1.0, $sim, 'an evidence-free pair must never claim identity');
    }

    public function testNonDbPairScoresOverRemainingWeights(): void
    {
        // Acceptance pin: DB bags both empty (band skipped) while
        // other bands carry evidence → score = evidence over the
        // REMAINING weights only. vars {x} vs {y} scores 0.0 (w1);
        // calls both empty → skipped; returns [Plus] vs [Plus]
        // scores 1.0 (w2); side-effect flags agree (w1) → 3.0 / 4.0.
        // The old /8 normalisation sat this pair at 0.875 on the
        // strength of the free 0.25 tag-band floor — now removed.
        $a = $this->stmts('<?php function f($x) { return $x + 1; }');
        $b = $this->stmts('<?php function g($y) { return $y + 2; }');
        $this->assertSame(0.75, (new BehaviouralSimilarity())->similarity($a, $b));
    }

    public function testOneSidedDbEvidenceStaysLiveAndPenalisesThePair(): void
    {
        // The band is skipped only when BOTH bags are empty: a DB
        // reader paired against pure arithmetic keeps the tag band
        // live at weight 2, scoring zero on it. Every band is live
        // here (vars/calls/returns/tags all non-empty on at least
        // one side, flag always defined) → 1.0 (flag agreement) / 8.
        $db   = $this->stmts('<?php function r($id) { return User::find($id); }');
        $pure = $this->stmts('<?php function a($x, $y) { return $x + $y; }');
        $this->assertSame(1.0 / 8.0, (new BehaviouralSimilarity())->similarity($db, $pure));
    }

    private function stmts(string $code): \PhpParser\Node
    {
        $stmts = (new AstParser())->parseCode($code);
        return $stmts[0];
    }
}
