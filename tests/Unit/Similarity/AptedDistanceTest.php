<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Similarity;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Parsing\AstParser;
use Phpdup\Similarity\AptedDistance;
use Phpdup\Similarity\EditCostModel;
use Phpdup\Similarity\TreeEditDistance;

final class AptedDistanceTest extends TestCase
{
    public function testIdenticalTreesAreSimilarityOne(): void
    {
        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $sim = (new AptedDistance())->similarity($a, $a);
        $this->assertEqualsWithDelta(1.0, $sim, 0.001);
    }

    public function testRenamedVariablesAreFullySimilarUnderAggressiveNormalization(): void
    {
        $a = $this->canonical('<?php function f($items) { $sum = 0; foreach ($items as $i) { $sum += $i; } return $sum; }');
        $b = $this->canonical('<?php function g($entries) { $total = 0; foreach ($entries as $e) { $total += $e; } return $total; }');
        $this->assertEqualsWithDelta(1.0, (new AptedDistance())->similarity($a, $b), 0.001);
    }

    public function testCompletelyDifferentTreesAreLowSimilarity(): void
    {
        $a = $this->canonical('<?php function f($x) { return $x * 2; }');
        $b = $this->canonical('<?php function g($items) { foreach ($items as $i) { for ($j = 0; $j < 10; $j++) { echo $i + $j; } } }');
        $sim = (new AptedDistance())->similarity($a, $b);
        $this->assertLessThan(0.5, $sim, "unrelated trees produced similarity $sim");
    }

    public function testBoundedDistanceShortCircuitsBelowThreshold(): void
    {
        $a = $this->canonical('<?php function f($x) { return $x * 2; }');
        $b = $this->canonical('<?php function g($items) { foreach ($items as $i) { for ($j = 0; $j < 10; $j++) { echo $i + $j; } } }');
        $sim = (new AptedDistance())->similarity($a, $b, 0.95);
        $this->assertSame(0.0, $sim, 'pair below threshold must short-circuit to 0.0');
    }

    public function testNearDuplicatesScoreHighButNotPerfect(): void
    {
        // Same shape, different literal value (under aggressive both literals → 0
        // so they should fully match — this asserts canonicalisation
        // is doing its job before TED).
        $a = $this->canonical('<?php function f($u, $s) { if ($s > 10) { send("admin", $u); } }');
        $b = $this->canonical('<?php function g($u, $s) { if ($s > 99) { send("editor", $u); } }');
        $sim = (new AptedDistance())->similarity($a, $b);
        $this->assertGreaterThan(0.95, $sim, "expected high similarity for parameterizable variants, got $sim");
    }

    public function testSimilarityIsDeterministicAcrossMultipleCalls(): void
    {
        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $b = $this->canonical('<?php function g($y) { if ($y > 20) { return "x"; } return "y"; }');

        $sim1 = (new AptedDistance())->similarity($a, $b);
        $sim2 = (new AptedDistance())->similarity($a, $b);
        $sim3 = (new AptedDistance())->similarity($a, $b);

        $this->assertEquals($sim1, $sim2, 'similarity must be deterministic across calls');
        $this->assertEquals($sim2, $sim3, 'similarity must be deterministic across calls');
    }

    public function testNoMemoryLeakFromRepeatedSimilarityCalls(): void
    {
        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $b = $this->canonical('<?php function g($y) { if ($y > 20) { return "x"; } return "y"; }');

        $apted = new AptedDistance();

        $memBefore = memory_get_usage(true);
        for ($i = 0; $i < 1000; $i++) {
            $apted->similarity($a, $b);
        }
        $memAfter = memory_get_usage(true);

        $growth = $memAfter - $memBefore;
        $this->assertLessThanOrEqual(
            4 * 1024 * 1024,
            $growth,
            'Repeated similarity() calls should not cause significant memory growth'
        );
    }

    public function testDifferentParserInstancesProduceSameSimilarity(): void
    {
        $code = '<?php function f($x) { return $x * 2; }';

        $a1 = $this->canonical($code);
        $a2 = $this->canonical($code);

        $b1 = $this->canonical('<?php function g($y) { return $y * 3; }');
        $b2 = $this->canonical('<?php function h($z) { return $z * 3; }');

        $sim1 = (new AptedDistance())->similarity($a1, $b1);
        $sim2 = (new AptedDistance())->similarity($a2, $b2);
        $this->assertEquals($sim1, $sim2, 'same tree structure must give same similarity');
    }

    public function testTreeEditDistanceWithBudgetExceededNeverUnderestimates(): void
    {
        $a = $this->canonical('<?php
        class A {
            public function f($x) { return $x + 1; }
            public function g($x) { return $x + 2; }
            public function h($x) { return $x + 3; }
        }');
        $b = $this->canonical('<?php
        class B {
            public function p($y) { return $y * 1; }
            public function q($y) { return $y * 2; }
            public function r($y) { return $y * 3; }
        }');

        $sim = (new AptedDistance())->similarity($a, $b, 0.99);

        $this->assertLessThan(
            0.95,
            $sim,
            "Very different trees must not get falsely inflated similarity near 1.0"
        );
    }

    public function testForestDpCompletesAllCellsBeforeBudgetCheck(): void
    {
        $codeA = '<?php
        function foo($a, $b, $c, $d, $e) {
            if ($a) { return 1; }
            if ($b) { return 2; }
            if ($c) { return 3; }
            if ($d) { return 4; }
            return 5;
        }';
        $codeB = '<?php
        function bar($w, $x, $y, $z) {
            if ($w) { return 10; }
            if ($x) { return 20; }
            if ($y) { return 30; }
            return 40;
        }';

        $a = $this->canonical($codeA);
        $b = $this->canonical($codeB);

        $sim = (new AptedDistance())->similarity($a, $b);
        $this->assertLessThan(
            0.95,
            $sim,
            "Structurally different functions must not get falsely inflated similarity near 1.0"
        );
    }

    /**
     * engine-007 (S08a) — flatten() must not reorder siblings by
     * subtree size. The reviewer's canonical repro: `{ $u=1;
     * if($u){g();} }` against its statement-permuted form used to
     * score TED similarity 1.0000 (edit distance 0) because the size
     * sort collapsed the two trees to the same canonical sequence.
     * With physical child order restored the permuted pair is a real
     * edit and scores strictly below one.
     */
    public function testPermutedStatementsScoreBelowOne(): void
    {
        $a = $this->canonical('<?php function f() { $u = 1; if ($u) { g(); } }');
        $b = $this->canonical('<?php function f() { if ($u) { g(); } $u = 1; }');

        $sim = (new AptedDistance())->similarity($a, $b);
        $this->assertLessThan(
            1.0000,
            $sim,
            "statement-permuted bodies must charge edit distance, got $sim (engine-007 regression)"
        );
        $this->assertGreaterThan(0.0, $sim, 'a permutation of the same body is not totally unrelated');
    }

    /**
     * engine-007 (S08a) — swapped UNEQUAL-size siblings must yield a
     * positive distance, never 1.0. The old size-sort pulled the
     * small statement in front of the large one in both trees, so a
     * size-skewed reordering was silently erased; order now survives.
     */
    public function testSwappedUnequalSizeSiblingsHavePositiveDistance(): void
    {
        $a = $this->canonical('<?php function f() { $x = 1; if ($c) { g(); h(); } }');
        $b = $this->canonical('<?php function f() { if ($c) { g(); h(); } $x = 1; }');

        $sim = (new AptedDistance())->similarity($a, $b);
        $this->assertLessThan(1.0, $sim, 'size-skewed swap must not collapse to identity');
        $this->assertGreaterThan(0.0, $sim, 'size-skewed swap is still the same statement multiset');
    }

    /**
     * engine-007 (S08a) — the order-sensitive structuralHash and the
     * TED similarity must never DISAGREE on identical-multiset bodies.
     * structuralHash is a pre-order token stream (order matters); TED
     * is an ordered-tree distance (statement order matters). For a body
     * and its permutation, "identical" must mean the same thing to both.
     */
    public function testStructuralHashOrderAgreesWithTedOrder(): void
    {
        $hasher = new SubtreeHasher();

        $base = '<?php function f() { $u = 1; if ($u) { g(); } }';
        $perm = '<?php function f() { if ($u) { g(); } $u = 1; }';

        $nBase = $this->canonical($base);
        $nPerm = $this->canonical($perm);

        // Same statement order → hash-equal AND TED-identical.
        $nBase2 = $this->canonical($base);
        $this->assertSame($hasher->hash($nBase), $hasher->hash($nBase2), 'same order → same hash');
        $this->assertEqualsWithDelta(
            1.0,
            (new AptedDistance())->similarity($nBase, $nBase2),
            1e-9,
            'same order → TED identity (hash and TED agree: duplicate)'
        );

        // Permuted order → hash-different AND TED-not-identity.
        $this->assertNotSame(
            $hasher->hash($nBase),
            $hasher->hash($nPerm),
            'structuralHash is order-sensitive (pre-order tokens)'
        );
        $this->assertLessThan(
            1.0,
            (new AptedDistance())->similarity($nBase, $nPerm),
            'TED charges the permutation too (hash and TED agree: not a duplicate)'
        );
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

    // ------------------------------------------------------------------
    // engine-009 — per-pair input memoisation + budget-banded DP
    // ------------------------------------------------------------------

    /**
     * Fixture roster for the engine-009 property pins: pairs chosen so the
     * band actually prunes (size-skewed near-dupes at production-like
     * thresholds) and so the memo actually gets shared (node `A` recurs in
     * three pairs).
     *
     * @return array<string, array{0: string, 1: string}> code-pair keyed by label
     */
    private static function engine009Pairs(): array
    {
        $a = '<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }';
        return [
            // Pure near-dupe: renamed vars, equal shape → sim 1.0.
            'renamed-dupe' => [
                '<?php function f($items) { $sum = 0; foreach ($items as $i) { $sum += $i; } return $sum; }',
                '<?php function g($entries) { $total = 0; foreach ($entries as $e) { $total += $e; } return $total; }',
            ],
            // Statement permutation (engine-007 shape): real edit distance.
            'permuted' => [
                '<?php function f() { $u = 1; if ($u) { g(); } }',
                '<?php function f() { if ($u) { g(); } $u = 1; }',
            ],
            // Size-skewed pair: forces the |r − c| band to bound real work.
            'size-skew' => [
                '<?php function f($a, $b, $c, $d, $e) { if ($a) { return 1; } if ($b) { return 2; } if ($c) { return 3; } if ($d) { return 4; } if ($e) { return 5; } return 6; }',
                '<?php function g($w, $x, $y) { if ($w) { return 10; } if ($x) { return 20; } return 30; }',
            ],
            // Same trunk, unrelated tails: the DP must saturate, never mis-report.
            'shared-prefix' => [$a, '<?php function g($y) { return $y * 3; }'],
            // Structurally unrelated: budget abort path.
            'unrelated' => [
                '<?php function f($x) { return $x * 2; }',
                '<?php function g($items) { foreach ($items as $i) { for ($j = 0; $j < 10; $j++) { echo $i + $j; } } }',
            ],
        ];
    }

    /**
     * engine-009 acceptance: memoised vs unmemoised results identical,
     * property-tested across the fixture roster at four thresholds. A
     * fresh instance per measurement is the unmemoised baseline (cold
     * flatten/worstCost); the shared instance's second call is fully
     * memo-warm.
     *
     * Fix-round-1 (r1 LOW-2): the bare cold==warm compare is vacuous on
     * a cache-warm pair (both sides could be 0.0 refusals with no memo
     * activity at all). Every warm measurement now also asserts — via
     * the diagnostics seam — that the warm call either PASSED the shared
     * gate and was served from the tuple memo (hits delta 2, zero cold
     * work), or was refused BY THE GATE itself (gate delta 1, no tuple
     * memo lookups). A warm call that silently re-computed, or a refusal
     * that leaked through the memo, cannot satisfy either disjunct.
     */
    public function testMemoisedResultsMatchUnmemoisedAcrossFixturePairs(): void
    {
        $shared = new AptedDistance();
        $refusedSeen = 0;
        $acceptedSeen = 0;
        foreach (self::engine009Pairs() as $name => [$codeA, $codeB]) {
            $a = $this->canonical($codeA);
            $b = $this->canonical($codeB);
            foreach ([0.0, 0.5, 0.85, 0.99] as $threshold) {
                $cold = (new AptedDistance())->similarity($a, $b, $threshold);
                // Prime the shared memo on this pair, then read it warm.
                $shared->similarity($a, $b, $threshold);
                $before = $shared->diagnostics();
                $warm = $shared->similarity($a, $b, $threshold);
                $after = $shared->diagnostics();
                $this->assertSame(
                    $cold,
                    $warm,
                    "memoised similarity must be bit-identical to cold for pair '$name' at threshold $threshold"
                );
                $this->assertWarmPathExplained($before, $after, $name);
                if ($warm === AptedDistance::REFUSE) {
                    $refusedSeen++;
                } else {
                    $acceptedSeen++;
                }
            }
        }
        // The roster must exercise BOTH warm paths, or the parity above
        // is a coincidence of one of them.
        $this->assertGreaterThan(0, $acceptedSeen, 'roster never produced an accepted warm pair');
        $this->assertGreaterThan(0, $refusedSeen, 'roster never produced a refused warm pair');
    }

    /**
     * engine-S09 r1 (LOW-3/MEDIUM-1 support): the diagnostics seam must
     * actually separate memo hits from cold computation — the pin below
     * is non-vacuous only because this holds.
     */
    public function testDiagnosticsSeparateMemoHitFromColdComputation(): void
    {
        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $b = $this->canonical('<?php function g($y) { return $y * 3; }');

        $d = new AptedDistance();
        $this->assertSame(
            ['hits' => 0, 'cold' => 0, 'gate' => 0, 'band' => 0],
            $d->diagnostics(),
            'fresh instance reports no memo activity'
        );

        $d->similarity($a, $b, 0.0);
        $first = $d->diagnostics();
        $this->assertSame(2, $first['cold'], 'first pass computes both tuples cold');
        $this->assertSame(0, $first['hits'], 'first pass cannot hit an empty memo');

        $d->similarity($a, $b, 0.0);
        $second = $d->diagnostics();
        $this->assertSame(2, $second['hits'] - $first['hits'], 'warm pass must serve both tuples from the memo');
        $this->assertSame($first['cold'], $second['cold'], 'warm pass must not recompute any tuple');
    }

    /**
     * engine-S09 r1, MEDIUM-1 — the budget-band gate is ONE gate for both
     * entry paths: a cache-hit pair composed of over-budget trees gets
     * the same explicit refusal as the cold computation, and the tuple
     * memo is never reached by a gate-refused pair (no cache bypass in
     * either direction).
     */
    public function testRefusalGateServesCacheHitPairsIdenticallyToCold(): void
    {
        // 30- and 32-condition functions: 122 vs 130 nodes, |Δ| = 8 — far
        // over the budget ceil(0.01 × 130) = 1 at threshold 0.99.
        $big = $this->canonical('<?php function f() { ' . $this->conditions(30) . ' }');
        $bigger = $this->canonical('<?php function g() { ' . $this->conditions(32) . ' }');

        $coldSim = (new AptedDistance())->similarity($big, $bigger, 0.99);

        $warm = new AptedDistance();
        $warm->similarity($big, $bigger, 0.99);
        $warmSim = $warm->similarity($big, $bigger, 0.99);

        $this->assertSame(
            AptedDistance::REFUSE,
            $coldSim,
            'over-budget pair must be refused explicitly on the cold path'
        );
        $this->assertSame($coldSim, $warmSim, 'cache-hit pair must get the SAME refusal as cold');

        $diag = $warm->diagnostics();
        // The gate answered — the pair never reached the tuple memo, so a
        // cache-hit over-budget pair CANNOT be served from cache around
        // the gate (hits stay 0 and the gate counter moved on the second,
        // already-memo-warm call).
        $this->assertSame(2, $diag['gate'], 'both entries must have run the shared gate');
        $this->assertSame(0, $diag['hits'], 'gate-refused pairs must never read the tuple memo');
        $this->assertSame(0, $diag['cold'], 'gate-refused pairs must never compute tuple memo entries');
        $this->assertFalse(
            $warm->hasMemoisedInputs($big),
            'a gate-refused pair must not even PRIME the tuple memo (r1 MEDIUM-1 leak)'
        );
    }

    /**
     * engine-S09 r1, MEDIUM-2 (+LOW-1) — a band-exceeding pair is an
     * EXPLICIT refusal with its own observable counter; it is never a
     * saturation value laundered through the acceptance arithmetic, and
     * the refusal is identical on cold and cache-hit entries. The DP
     * band is applied AFTER the tuple memo (by design — memoised inputs
     * are what the DP consumes), so the pins here read the band counter
     * rather than a bare 0.0 == 0.0:
     *
     * Hand-checked truth table (default cost model, unit costs;
     * worst = nodes of the larger tree at t=0.99 ⇒ budget 1):
     *   permuted pair  : d = 8 > 1  ⇒ REFUSE (no truncated 1−8/11)
     *   op-swap pair   : d = 1 ≤ 1  ⇒ ACCEPTED, exact 1 − 1/8 = 0.875
     *   op-swap-bad    : d = 2 > 1  ⇒ REFUSE (no truncated 1−2/8 = 0.75)
     *   exact arm      : threshold 0.0 (no band) reproduces 1 − d/worst.
     */
    public function testBandExceedIsExplicitRefusalNotTruncatedDistance(): void
    {
        // d = 8: the `$u = 1;` assignment (4 canonical nodes) leaves its
        // slot and re-enters after the if-block — an ordered-tree distance
        // charges the full subtree move (delete 4 + insert 4). Both trees
        // are 11 nodes, so worst = 11 and the exact arm must read 1 − 8/11.
        $permA = $this->canonical('<?php function f() { $u = 1; if ($u) { g(); } }');
        $permB = $this->canonical('<?php function f() { if ($u) { g(); } $u = 1; }');
        // d = 1: a single label substitution (mul → plus); 8 nodes each.
        $opA = $this->canonical('<?php function f($x) { return $x * 2; }');
        $opB = $this->canonical('<?php function g($y) { return $y + 2; }');
        // d = 2: mul → plus plus the literal `$x`/`$y` variable slot
        // difference surviving normalisation; 8 nodes each.
        $badA = $this->canonical('<?php function f($x) { return $x * 2; }');
        $badB = $this->canonical('<?php function g($y) { return $y + $x; }');

        $exactPerm = (new AptedDistance())->similarity($permA, $permB, 0.0);
        $this->assertEqualsWithDelta(1.0 - 8.0 / 11.0, $exactPerm, 1e-12, 'exact arm: hand-derived d = 8, worst = 11');

        // Warm instance: prime the memo, then measure refusal — a
        // cache-hit pair must saturate the band identically to cold.
        $d = new AptedDistance();
        $d->similarity($permA, $permB, 0.99);
        $warmPerm = $d->similarity($permA, $permB, 0.99);
        $afterPerm = $d->diagnostics();

        $this->assertSame(AptedDistance::REFUSE, $warmPerm, 'band-exceeding pair must be REFUSED, not truncated');
        $this->assertLessThanOrEqual(
            AptedDistance::REFUSE,
            $warmPerm,
            'a refused pair must never report a positive laundered similarity'
        );
        $this->assertSame(
            (new AptedDistance())->similarity($permA, $permB, 0.99),
            $warmPerm,
            'cold and cache-hit band refusals must be identical'
        );
        $this->assertSame(2, $afterPerm['band'], 'both band refusals (cold + warm) must be counted explicitly');
        $this->assertSame(2, $afterPerm['hits'], 'the warm refusal must have come through the memo, not around it');
        $this->assertSame(0, $afterPerm['gate'], 'this pair is refused by the DP band, not the size gate');

        // Accepted arm: the exact value must survive, band counter silent.
        $accepted = $d->similarity($opA, $opB, 0.99);
        $this->assertSame(1.0 - 1.0 / 8.0, $accepted, 'accepted pair must report its hand-derived exact distance');
        $this->assertSame(
            (new AptedDistance())->similarity($opA, $opB, 0.0),
            $accepted,
            'accepted banded value must equal the exact (threshold-0) DP'
        );

        // Third band row: d = 2 also refuses (no 0.75 truncation).
        $badSim = $d->similarity($badA, $badB, 0.99);
        $this->assertSame(AptedDistance::REFUSE, $badSim, 'd = 2 > budget 1 must refuse, not report 1 − 2/8');
        $this->assertSame(3, $d->diagnostics()['band'], 'every band refusal is counted');
    }

    /**
     * engine-S09 r1, LOW-3 — on a symmetric pair the memo-hit answer and
     * the cold answer are the SAME value, so a value-only pin cannot see
     * which path ran; the diagnostics seam makes hit-vs-cold observable
     * and this pins it.
     */
    public function testCacheHitRefusalIsObservableNotSilentlySymmetric(): void
    {
        $a = $this->canonical('<?php function h($z) { return $z; }');
        $b = $this->canonical('<?php function i() { echo 1; echo 2; echo 3; echo 4; echo 5; }');

        $d = new AptedDistance();
        $coldFirst = $d->similarity($a, $b, 0.5);
        $afterCold = $d->diagnostics();
        $warmSecond = $d->similarity($a, $b, 0.5);
        $afterWarm = $d->diagnostics();

        $this->assertSame($coldFirst, $warmSecond, 'symmetric pair: hit and cold answer identically');
        $this->assertSame(0, $afterCold['hits'], 'the first entry was computed cold');
        $this->assertSame(2, $afterCold['cold'], 'both tuples computed cold on first entry');
        $this->assertSame(2, $afterWarm['hits'] - $afterCold['hits'], 'the second entry was served from the memo');
        $this->assertSame(0, $afterWarm['cold'] - $afterCold['cold'], 'the memo entry performed no cold work');
        $this->assertSame(
            $afterCold['band'] + 1,
            $afterWarm['band'],
            'the refusal must be re-declared (counted) on the cache-hit entry, never skipped'
        );
    }

    /** @return string N stacked `if ($c$i) { return $i; }` conditions */
    private function conditions(int $count): string
    {
        $out = '';
        for ($i = 1; $i <= $count; $i++) {
            $out .= "if (\$c$i) { return $i; }\n";
        }
        return $out;
    }

    /**
     * Assert one warm similarity() call explained its path through the
     * shared gate (r1 MEDIUM-1/LOW-2/LOW-3 support):
     *   gate-refused entry ⇒ gate delta 1, no tuple memo traffic;
     *   DP-reached entry   ⇒ exactly 2 tuple-memo hits (pair already
     *                        primed), no cold tuple computation.
     */
    private function assertWarmPathExplained(array $before, array $after, string $what): void
    {
        $dh = $after['hits'] - $before['hits'];
        $dc = $after['cold'] - $before['cold'];
        $dg = $after['gate'] - $before['gate'];
        if ($dg === 1) {
            $this->assertSame(0, $dh, "gate-refused pair '$what' must not read the tuple memo");
            $this->assertSame(0, $dc, "gate-refused pair '$what' must not compute tuples");
            return;
        }
        $this->assertSame(2, $dh, "warm pair '$what' must be served from the primed tuple memo");
        $this->assertSame(0, $dc, "warm pair '$what' must not recompute any tuple");
    }

    /**
     * engine-S09 acceptance: the object-identity probe. Inputs are
     * computed once per distinct node object — cached while that node is
     * alive, and (engine-S33) released with it, never held past the
     * root's lifetime by the instance. A node shared across different
     * pairs rides the same entry.
     *
     * Fix-round-1 (r1 LOW-2): strengthened with the diagnostics seam so
     * the reuse claim is count-verified, not inferred from a value.
     */
    public function testRepeatedCallsReuseMemoisedInputs(): void
    {
        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $b = $this->canonical('<?php function g($y) { return $y * 3; }');

        $d = new AptedDistance();
        $this->assertFalse($d->hasMemoisedInputs($a), 'fresh instance must not claim cached inputs');
        $this->assertFalse($d->hasMemoisedInputs($b));

        $d->similarity($a, $b);

        $this->assertTrue($d->hasMemoisedInputs($a), 'similarity() must memoise both trees (object identity)');
        $this->assertTrue($d->hasMemoisedInputs($b));
        $this->assertSame(2, $d->diagnostics()['cold'], 'first pass must have computed exactly two tuples');

        // A third tree seen with the SAME `a` reuses a's entry — proven by
        // result equality against the cold path plus the warm flag AND a
        // hits delta of exactly 1 (a from memo, c computed).
        $c = $this->canonical('<?php function h($z) { foreach ($z as $q) { echo $q; } }');
        $before = $d->diagnostics();
        $warm = $d->similarity($a, $c);
        $after = $d->diagnostics();
        $cold = (new AptedDistance())->similarity($a, $c);
        $this->assertSame($cold, $warm, 'cross-pair memo reuse must not perturb results');
        $this->assertSame(1, $after['hits'] - $before['hits'], 'node a must ride its existing entry');
        $this->assertSame(1, $after['cold'] - $before['cold'], 'node c must be computed once');
        $this->assertTrue($d->hasMemoisedInputs($c));

        // The memo is per-run instance state, never a shared table: a new
        // instance must not inherit another instance's cached tuple
        // (different cost model / unnumbered mode would otherwise leak).
        $this->assertFalse((new AptedDistance())->hasMemoisedInputs($a));
    }

    // ------------------------------------------------------------------
    // engine-S33 (engine-035) — WeakMap memos: dropped roots collect
    // ------------------------------------------------------------------

    /**
     * engine-S33 acceptance: the memo leak-class pin. Hold ONE
     * TreeEditDistance across analyses (the serve/watch embedder
     * lifecycle), score tree A, DROP root A, force a GC sweep, and score
     * many others: with the old strong SplObjectStorage keys A's whole
     * AST would be pinned for the instance's life and unreachable from
     * anywhere else; with WeakMap keys the root must be collectable
     * while the instance keeps serving the roots the caller retained.
     * The retained pair's answers stay memo-served (tuple-memo hit, zero
     * cold recomputation) and bit-identical after the sweep — the
     * same-values half of the acceptance.
     */
    public function testDroppedRootsAreCollectableWhileRetainedOnesStayWarm(): void
    {
        $ted = new TreeEditDistance();
        $apted = (new \ReflectionProperty(TreeEditDistance::class, 'apted'))->getValue($ted);
        $this->assertInstanceOf(AptedDistance::class, $apted);

        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $b = $this->canonical('<?php function g($y) { if ($y > 20) { return "x"; } return "y"; }');
        $c = $this->canonical('<?php function h($z) { foreach ($z as $q) { echo $q; } }');

        // Prime all three roots through the held instance.
        $apted->similarity($a, $b, 0.0);
        $this->assertTrue($apted->hasMemoisedInputs($a), 'live root must memoise while held');
        $apted->similarity($b, $c, 0.0);

        // Drop A, force the sweep the acceptance names. gc_collect_cycles
        // may itself collect zero (the refcount release already freed an
        // acyclic AST) — the WeakReference probe is the assertion.
        $weakA = \WeakReference::create($a);
        unset($a);
        gc_collect_cycles();
        $this->assertNull(
            $weakA->get(),
            'engine-035 leak class: a dropped root must be collectable while the scoring instance lives on'
        );

        // "Score many others" — throwaway analyses through the SAME
        // instance, each pair fully dropped after its call.
        $weakChurn = [];
        for ($i = 0; $i < 40; $i++) {
            $x = $this->canonical("<?php function u$i(\$v$i) { \$w$i = $i + 1; return \$w$i * 2; }");
            $y = $this->canonical("<?php function v$i(\$q$i) { if (\$q$i) { return $i; } return " . ($i + 2) . '; }');
            $weakChurn[$i] = \WeakReference::create($x);
            $apted->similarity($x, $y, 0.0);
            unset($x, $y);
        }
        gc_collect_cycles();
        $stillPinned = 0;
        foreach ($weakChurn as $w) {
            if ($w->get() !== null) {
                $stillPinned++;
            }
        }
        $this->assertSame(0, $stillPinned, 'no churned root may survive its drop — the embedder accumulation class');

        // The retained half: b and c are still held by this test, so
        // their entries must have survived every sweep and still serve.
        $this->assertTrue($apted->hasMemoisedInputs($b), 'retained root must stay memo-warm across the sweeps');
        $this->assertTrue($apted->hasMemoisedInputs($c));
        $before = $apted->diagnostics();
        $again = $apted->similarity($b, $c, 0.0);
        $after = $apted->diagnostics();
        $this->assertSame(2, $after['hits'] - $before['hits'], 'the retained pair must ride its cached tuples');
        $this->assertSame(0, $after['cold'] - $before['cold'], 'a retained tuple must never be recomputed by the churn');
        $this->assertSame(
            (new AptedDistance())->similarity($b, $c, 0.0),
            $again,
            'the post-GC memo answer must equal a fresh cold computation (same ints, both halves)'
        );
        // And the value from before the sweeps is unchanged — the memo
        // answer survives GC for its live key bit-identically.
        $before2 = $apted->diagnostics();
        $this->assertSame($again, $apted->similarity($b, $c, 0.0));
        $this->assertSame(2, $apted->diagnostics()['hits'] - $before2['hits']);
    }

    /**
     * engine-S33 contract half: the four memos share one key object per
     * tree (the root), so one WeakReference on a DROPPED root is the
     * census for the entire memo set — a single strong key in any of
     * them would keep this probe alive. This is also the mutation-proof
     * assertion: reverting any one memo to SplObjectStorage turns the
     * first scenario red here. The second half is per-shape: the entry
     * must still EXIST (and answer the same ints) while its root is
     * retained, so the weak keys cannot be silently downgrading the
     * cache to always-cold.
     */
    public function testMemoValuesRetainNoNodeReference(): void
    {
        // Node-free values are what make the WeakMap shape valid for ALL
        // four memos (see the class LIFETIME CONTRACT): count/sketch/
        // depth hold ints/bools, tuple holds scalar label/ll/kr/cost
        // lists. Verify the tuple shape structurally, on the actual
        // stored value, via the same reflection seam the S08 pins use.
        $d = new AptedDistance();
        $root = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $tupleOf = new \ReflectionMethod(AptedDistance::class, 'tupleOf');
        $tupleOf->setAccessible(true);
        $tuple = $tupleOf->invoke($d, $root);

        foreach ($tuple as $key => $value) {
            $this->assertIsNotObject($value, "tuple memo field '$key' must not hold an object (WeakMap value law)");
            if (is_array($value)) {
                foreach ($value as $item) {
                    $this->assertIsNotObject(
                        $item,
                        "tuple memo field '$key' must hold scalars only (WeakMap value law)"
                    );
                }
            }
        }
        $weakRoot = \WeakReference::create($root);
        $this->assertTrue($d->hasMemoisedInputs($root), 'entry exists for the live root');
        unset($root);
        gc_collect_cycles();
        $this->assertNull($weakRoot->get(), 'dropped root must not be pinned by its own cached tuple');
    }

    /**
     * engine-009 (banded DP): an accepted pair reports the EXACT distance
     * the full DP would have computed for the same configuration; a
     * rejected pair terminates at the explicit REFUSE contract. The
     * threshold-0.0 run is the no-pruning oracle per configuration:
     * budget = worstCost ≥ every positional bound, so its band covers
     * the whole matrix.
     *
     * Fix-round-1 (r1 LOW-2): the rejection arm used to be a bare
     * `exact < threshold` which stays green even if the banded path
     * short-circuited the tuple memo entirely. The rejected arm now
     * re-runs through a shared instance and asserts the refusal is the
     * explicit REFUSE constant — gate or band, each refusal is counted.
     *
     * Fix-round-2 (r1 MEDIUM-1, fresh verdict): the loop ran only the
     * DEFAULT model — precisely the axis on which the band is inaudible,
     * because uniform unit costs make every budget abort sound. The
     * tight-band rejection is observable on the semantic axis, so the
     * property loop now runs all four configurations (default/semantic ×
     * numbered/unnumbered) with per-config oracles and per-config shared
     * instances. A rejection whose config-matched oracle is ≥ threshold
     * is the inherited LOW-1 reject-but-exact class: tolerated here ONLY
     * as the frozen documented set (band-path provenance, cold==warm
     * parity, explicit REFUSE — never a truncated fraction), never as a
     * correct score. Budget policy belongs to engine-S10.
     */
    public function testBandPruneKeepsAcceptedDistancesExact(): void
    {
        $falseRejections = [];
        foreach (self::costModelConfigs() as $config => [$model, $unnumbered]) {
            $shared = new AptedDistance($model, $unnumbered);
            foreach (self::engine009Pairs() as $name => [$codeA, $codeB]) {
                $a = $this->canonical($codeA);
                $b = $this->canonical($codeB);
                $exact = (new AptedDistance($model, $unnumbered))->similarity($a, $b, 0.0);
                foreach ([0.5, 0.85, 0.99, 0.999] as $threshold) {
                    $gated = (new AptedDistance($model, $unnumbered))->similarity($a, $b, $threshold);
                    if ($gated > 0.0) {
                        $this->assertSame(
                            $exact,
                            $gated,
                            "banded pair '$name' [$config] at $threshold accepted a distance the exact DP disagrees with"
                        );
                        continue;
                    }
                    $this->assertSame(
                        AptedDistance::REFUSE,
                        $gated,
                        "banded pair '$name' [$config] at $threshold must return the explicit refusal constant"
                    );
                    // And the shared (warm) instance must refuse the same
                    // way, having actually run the gate/DP (not skipped).
                    $before = $shared->diagnostics();
                    $warmGated = $shared->similarity($a, $b, $threshold);
                    $after = $shared->diagnostics();
                    $gateDelta = $after['gate'] - $before['gate'];
                    $bandDelta = $after['band'] - $before['band'];
                    $hitsDelta = $after['hits'] - $before['hits'];
                    $this->assertSame(AptedDistance::REFUSE, $warmGated);
                    $this->assertTrue(
                        $gateDelta === 1 || $bandDelta === 1 || $hitsDelta === 2,
                        "warm rejection of '$name' [$config] at $threshold was not explained by gate, band or memo traffic"
                    );
                    if ($exact >= $threshold) {
                        // LOW-1 reject-but-exact: legitimate ONLY inside
                        // the frozen documented set pinned at the end of
                        // this loop and explained by
                        // testSemanticTightBandFalseRejectionsAreExactlyTheDocumentedLowOneSet.
                        // Anything else is band drift and must not be
                        // laundered as healthy.
                        $falseRejections[] = "$config/$name@$threshold";
                        $this->assertSame(
                            1,
                            $bandDelta,
                            "LOW-1 tolerance only holds for the banded-DP refusal path on '$name' [$config] at $threshold, not a size/sketch gate"
                        );
                    } else {
                        $this->assertLessThan(
                            $threshold,
                            $exact,
                            "banded pair '$name' [$config] at $threshold rejected a pair the exact DP scores at or above it"
                        );
                    }
                }
            }
        }
        $this->assertSame(
            self::LOW_ONE_FALSE_REJECTIONS,
            $falseRejections,
            'reject-but-exact cells must be EXACTLY the documented frozen LOW-1 set — no new cell band-drifted into a false rejection, and none silently vanished (engine-S10 owns that change)'
        );
    }

    /**
     * The four cost-model configurations the class admits (fix-round-2,
     * r1 MEDIUM-1: the property loops must run the axis on which the
     * band rejection is observable). EditCostModel is immutable, so one
     * semantic instance may be shared across constructions — the memo
     * lives on the AptedDistance instance, never on the model.
     *
     * @return array<string, array{0: ?EditCostModel, 1: bool}>
     */
    private static function costModelConfigs(): array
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
     * The COMPLETE reject-but-exact cell set this fixture roster
     * produces (config/pair@threshold, in loop-construction order).
     * Every cell is identical old-vs-new: the shape pre-dates
     * engine-S09 and the 7,644-value pre-S09↔S09 differential had zero
     * mismatches (fresh verdict CRUX-2/LOW-1). Frozen, not endorsed —
     * DO NOT grow it; engine-S10 retires it by ruling budget policy.
     */
    private const LOW_ONE_FALSE_REJECTIONS = [
        'semantic/renamed-dupe@0.99',
        'semantic/renamed-dupe@0.999',
        'sem-unnum/renamed-dupe@0.99',
        'sem-unnum/renamed-dupe@0.999',
    ];

    /**
     * Fix-round-2 (r1 MEDIUM-1 + LOW-1, fresh verdict 2026-11-21) — the
     * semantic-axis tight-band rejection of the renamed-dupe roster
     * pair is the documented LOW-1 FALSE rejection: the pair's exact
     * model is 1.0 while the banded arm answers 0.0, because ted()'s
     * keyroot rowMin abort treats a subproblem minimum as a global
     * lower bound — false under semantic's non-uniform costs. The fresh
     * verdict proves the shape PRE-EXISTS engine-S09 (instrumented
     * parent echo `GATE dp cost=2 budget=1 worst=35 n=17 m=17` at
     * 2bdc926; engine-S09 preserves it 1:1, 0 mismatches across the
     * differential's 7,644 arms). This pin freezes the refusal CONTRACT
     * and the exact cell set — every exceed terminates at explicit
     * REFUSE via the band path, cold and cache-warm alike (r1 §LOW-2
     * refutes any "truncated fraction" framing) — it does NOT freeze
     * the score as correct. TODO(engine-S10): when budget policy is
     * ruled these cells move to accepted-at-exact-1.0 and this pin +
     * LOW_ONE_FALSE_REJECTIONS update with the ruling; until then the
     * rejection must be identical to the pre-S09 behavior pinned here.
     */
    public function testSemanticTightBandFalseRejectionsAreExactlyTheDocumentedLowOneSet(): void
    {
        $dupe = self::engine009Pairs()['renamed-dupe'];
        $a = $this->canonical($dupe[0]);
        $b = $this->canonical($dupe[1]);
        $observed = [];
        foreach (self::costModelConfigs() as $config => [$model, $unnumbered]) {
            $exact = (new AptedDistance($model, $unnumbered))->similarity($a, $b, 0.0);
            foreach ([0.5, 0.85, 0.99, 0.999] as $threshold) {
                $cold = (new AptedDistance($model, $unnumbered))->similarity($a, $b, $threshold);
                if ($cold !== AptedDistance::REFUSE || $exact < $threshold) {
                    continue; // accepted (value exactness pinned by the band-exactness loop) or healthy refusal
                }
                $observed[] = "$config/renamed-dupe@$threshold";
                $this->assertSame(1.0, $exact, "$config exact oracle for renamed-dupe is the 1.0 the band refused to report");
                $warm = new AptedDistance($model, $unnumbered);
                $warm->similarity($a, $b, $threshold);                    // cold pass primes the input memo
                $before = $warm->diagnostics();
                $warmSim = $warm->similarity($a, $b, $threshold);         // cache-warm entry
                $after = $warm->diagnostics();
                $this->assertSame(
                    AptedDistance::REFUSE,
                    $warmSim,
                    "cache-warm LOW-1 cell '$config'@$threshold must refuse identically to cold (one gate, both paths)"
                );
                $this->assertSame(1, $after['band'] - $before['band'], 'the LOW-1 refusal is the banded-DP path, not a size/sketch gate');
                $this->assertSame(0, $after['gate'] - $before['gate'], 'a LOW-1 cell must not consume a gate refusal');
                $this->assertGreaterThanOrEqual(2, $after['hits'] - $before['hits'], 'the cache-warm refusal ran on memoised inputs, not around them');
            }
        }
        $this->assertSame(
            self::LOW_ONE_FALSE_REJECTIONS,
            $observed,
            'renamed-dupe reject-but-exact cells must be EXACTLY the frozen LOW-1 set (parity with pre-S09 per the verdict differential) — TODO(engine-S10)'
        );
    }

    /**
     * engine-S09 r1, LOW-1 — the fixture roster's banded arm must carry
     * real signal: at least one pair is refused by the size gate, one by
     * the band, and the accepted arms equal the exact DP. A roster that
     * only ever hit one refusal path would make the parity tests green by
     * coincidence; this pins the mix.
     */
    public function testRosterExercisesDistinctRefusalPaths(): void
    {
        $d = new AptedDistance();
        $gate = 0;
        $band = 0;
        foreach (self::engine009Pairs() as [$codeA, $codeB]) {
            $a = $this->canonical($codeA);
            $b = $this->canonical($codeB);
            $d->similarity($a, $b, 0.99); // tight: refuses must come from gate or band
        }
        $diag = $d->diagnostics();
        $this->assertGreaterThanOrEqual(1, $diag['gate'], 'roster must exercise the shared gate path');
        $this->assertGreaterThanOrEqual(1, $diag['band'], 'roster must exercise the band-refusal path');
    }

    /**
     * engine-009: the memo must never cross cost-model or unnumbered-mode
     * boundaries — each configuration keeps its own tuples, and cold and
     * warm agree per instance.
     *
     * Fix-round-1 (r1 LOW-2): every configuration arm now asserts the
     * warm call ran on the memo (hits delta 2), so the cross-instance
     * inequality cannot be the artifact of an unexercised code path it
     * was before.
     *
     * Fix-round-2 (r1 MEDIUM-1, fresh verdict): the tail used to be
     * assertNotSame($gated['default'], $gated['semantic']) — green only
     * thanks to the LOW-1 false-rejection asymmetry (see tail). The
     * isolation claim stands on the per-config warm pins; the tail now
     * states each arm's contract instead of freezing the asymmetry.
     */
    public function testMemoRespectsInstanceConfiguration(): void
    {
        $a = $this->canonical('<?php function f($x) { if ($x > 10) { return "a"; } return "b"; }');
        $b = $this->canonical('<?php function g($y) { if ($y > 20) { return "x"; } return "y"; }');

        $semantic = new EditCostModel(EditCostModel::MODEL_SEMANTIC);
        $configs = [
            'default'    => [null, false],
            'semantic'   => [$semantic, false],
            'unnumbered' => [null, true],
        ];
        $gated = [];
        $exact = [];
        foreach ($configs as $label => [$model, $unnumbered]) {
            $cold = (new AptedDistance($model, $unnumbered))->similarity($a, $b, 0.0);
            $exact[$label] = $cold;
            $warm = new AptedDistance($model, $unnumbered);
            $warm->similarity($a, $b, 0.0);
            $before = $warm->diagnostics();
            $warmSim = $warm->similarity($a, $b, 0.0);
            $after = $warm->diagnostics();
            $this->assertSame($cold, $warmSim, "memo must be consistent for '$label'");
            $this->assertSame(2, $after['hits'] - $before['hits'], "warm arm for '$label' must be memo-served");
            $this->assertSame($before['cold'], $after['cold'], "warm arm for '$label' must not recompute");
            $this->assertGreaterThan(0.0, $cold, "fixture pair must score above zero for '$label'");
            $gated[$label] = (new AptedDistance($model, $unnumbered))->similarity($a, $b, 0.99);
        }
        // Fix-round-2 (fresh r1 MEDIUM-1): the tail here used to read
        // assertNotSame($gated['default'], $gated['semantic']) — a
        // divergence that passed BECAUSE the semantic arm is an unsound
        // pre-S09 LOW-1 false rejection of this exact-1.0 pair, which is
        // exactly what "freezes the unsound value as expected behavior".
        // Each arm is now pinned to its own contract instead, and the
        // cost-model separation follows from the pins, not from the
        // asymmetry:
        //   default arm: accepted at its exact value 1.0 (uniform unit
        //     costs make every budget abort sound — the exact-model 1.0
        //     sibling);
        //   semantic arm: terminates at the explicit REFUSE/0.0 — never
        //     a truncated or laundered fraction (fresh verdict §LOW-2:
        //     no path in this class reports a truncated non-zero score).
        // LOW-1 provenance (reviews/exec/engine-S09-r1.md, 2026-11-21):
        // ted()'s keyroot rowMin abort predates engine-S09 — the verdict's
        // instrumented parent echo `GATE dp cost=2 budget=1 worst=35
        // n=17 m=17` at 2bdc926 shows the parent refusing this exact
        // shape, and engine-S09 preserved it 1:1 (7,644-bit-comparison
        // differential, 0 mismatches). Budget policy belongs to
        // engine-S10 — TODO(engine-S10): when S10 rules, the arms follow
        // the ruling and the REFUSE line below updates with it; this pin
        // freezes the refusal CONTRACT, not an endorsement of the score.
        $this->assertSame(1.0, $exact['default'], 'exact oracle (threshold 0.0) for the default config is 1.0');
        $this->assertSame(1.0, $exact['semantic'], 'exact oracle for the semantic config is the 1.0 the banded arm refuses to report');
        $this->assertSame(1.0, $gated['default'], 'default model accepts the exact-1.0 pair even at the tight threshold (sound uniform-cost budget)');
        $this->assertSame(
            AptedDistance::REFUSE,
            $gated['semantic'],
            'semantic tight-band arm must terminate at the explicit refusal/0.0 contract (LOW-1 pre-existing false rejection — never a truncated fraction)'
        );
    }

    // ------------------------------------------------------------------
    // engine-S08 (engine-010) — band-slice allocation equivalence pins
    // ------------------------------------------------------------------

    /**
     * Deterministic alphabet for the seeded fixture trees: ordinary
     * php-parser expression nodes only (no parse round-trip needed —
     * flatten() walks getSubNodeNames(), so any Node subgraph is a valid
     * Zhang-Shasha input).
     *
     * @return array<int, array{0: int, 1: int}> [seed, node-budget] per tree
     */
    private static function engineS08TreeSpecs(): array
    {
        return [
            [101, 8], [102, 11], [103, 14], [104, 7],
            [105, 10], [106, 13], [107, 9], [108, 12],
        ];
    }

    private static function growExpression(int $budget): \PhpParser\Node
    {
        if ($budget <= 2) {
            // Leaves: variables and literals drawn from a small vocab so
            // unrelated trees still collide on labels sometimes.
            switch (mt_rand(1, 5)) {
                case 1: return new \PhpParser\Node\Expr\Variable(['x', 'y', 'z'][mt_rand(0, 2)]);
                case 2: return new \PhpParser\Node\Scalar\Int_(mt_rand(0, 3));
                case 3: return new \PhpParser\Node\Scalar\String_(['a', 'b'][mt_rand(0, 1)]);
                case 4: return new \PhpParser\Node\Expr\ConstFetch(new \PhpParser\Node\Name(['true', 'null'][mt_rand(0, 1)]));
                default: return new \PhpParser\Node\Expr\Variable(['x', 'y', 'z'][mt_rand(0, 2)]);
            }
        }
        switch (mt_rand(1, 6)) {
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
                return new $cls(self::growExpression($k), self::growExpression($budget - 1 - $k));
            case 3:
                $argc = mt_rand(1, min(3, max(1, intdiv($budget - 1, 2))));
                $args = [];
                $left = $budget - 1;
                for ($a = 0; $a < $argc; $a++) {
                    $k = $a === $argc - 1 ? max(1, $left) : max(1, intdiv($left, $argc - $a));
                    $args[] = new \PhpParser\Node\Arg(self::growExpression($k));
                    $left -= $k;
                }
                return new \PhpParser\Node\Expr\FuncCall(new \PhpParser\Node\Name('f' . mt_rand(1, 3)), $args);
            case 4:
                $cnt = mt_rand(1, min(3, max(1, intdiv($budget - 1, 2))));
                $items = [];
                $left = $budget - 1;
                for ($a = 0; $a < $cnt; $a++) {
                    $k = $a === $cnt - 1 ? max(1, $left) : max(1, intdiv($left, $cnt - $a));
                    $items[] = new \PhpParser\Node\ArrayItem(self::growExpression($k));
                    $left -= $k;
                }
                return new \PhpParser\Node\Expr\Array_($items);
            case 5:
                return new \PhpParser\Node\Expr\Assign(
                    new \PhpParser\Node\Expr\Variable(['x', 'y'][mt_rand(0, 1)]),
                    self::growExpression($budget - 2)
                );
            default:
                return new \PhpParser\Node\Expr\BooleanNot(self::growExpression($budget - 1));
        }
    }

    /**
     * @return array<int, array{0: string, 1: \PhpParser\Node, 2: \PhpParser\Node}> label + tree pair
     */
    private static function engineS08Pairs(): array
    {
        $trees = [];
        foreach (self::engineS08TreeSpecs() as $idx => [$seed, $budget]) {
            mt_srand($seed);
            $trees[$idx] = self::growExpression($budget);
        }
        $pairs = [];
        foreach ([[0, 0], [1, 1], [2, 2], [3, 3], [0, 1], [1, 2], [2, 3], [3, 4], [4, 5], [5, 6], [6, 7], [0, 7]] as $pi => [$x, $y]) {
            $pairs[$pi] = ["t$x~t$y", $trees[$x], $trees[$y]];
        }
        return $pairs;
    }

    /**
     * Deep-copy the tree (see deepCopyNode) and rename the first
     * Variable (or bump the first Int_) so the copy is the same shape at
     * the same depths with exactly one differing leaf label: TED = 1,
     * the sketch gate (which buckets (type, depth)) stays silent, and
     * the accepted score sits strictly inside (0, 1). Returns null if no
     * mutable leaf exists.
     */
    private static function leafRenamedCopy(\PhpParser\Node $root): ?\PhpParser\Node
    {
        $copy = self::deepCopyNode($root);
        $stack = [$copy];
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node instanceof \PhpParser\Node\Expr\Variable && is_string($node->name)) {
                $node->name = 'zz';
                return $copy;
            }
            if ($node instanceof \PhpParser\Node\Scalar\Int_) {
                $node->value = $node->value + 7;
                return $copy;
            }
            foreach ($node->getSubNodeNames() as $sub) {
                $val = $node->$sub;
                if ($val instanceof \PhpParser\Node) {
                    $stack[] = $val;
                } elseif (is_array($val)) {
                    foreach ($val as $v) {
                        if ($v instanceof \PhpParser\Node) {
                            $stack[] = $v;
                        }
                    }
                }
            }
        }
        return null;
    }

    /**
     * Deep-copy a node subtree. php-parser v5 dropped NodeAbstract's
     * deep __clone (plain `clone` is SHALLOW — children stay shared), so
     * the test rebuilds its own copy over the generator's closed node
     * alphabet; any other node fails loudly rather than silently
     * aliasing. flatten() only walks subnodes, so attribute bags do not
     * need to survive.
     */
    private static function deepCopyNode(\PhpParser\Node $node): \PhpParser\Node
    {
        $copy = static fn (\PhpParser\Node $n): \PhpParser\Node => self::deepCopyNode($n);
        if ($node instanceof \PhpParser\Node\Expr\Variable) {
            return new \PhpParser\Node\Expr\Variable($node->name);
        }
        if ($node instanceof \PhpParser\Node\Scalar\Int_) {
            return new \PhpParser\Node\Scalar\Int_($node->value);
        }
        if ($node instanceof \PhpParser\Node\Scalar\String_) {
            return new \PhpParser\Node\Scalar\String_($node->value);
        }
        if ($node instanceof \PhpParser\Node\Name) {
            $cls = $node::class;
            return new $cls($node->toString());
        }
        if ($node instanceof \PhpParser\Node\Expr\ConstFetch) {
            return new \PhpParser\Node\Expr\ConstFetch($copy($node->name));
        }
        if ($node instanceof \PhpParser\Node\Arg) {
            return new \PhpParser\Node\Arg($copy($node->value));
        }
        if ($node instanceof \PhpParser\Node\ArrayItem) {
            return new \PhpParser\Node\ArrayItem($copy($node->value));
        }
        if ($node instanceof \PhpParser\Node\Expr\Array_) {
            return new \PhpParser\Node\Expr\Array_(array_map($copy, $node->items));
        }
        if ($node instanceof \PhpParser\Node\Expr\FuncCall) {
            return new \PhpParser\Node\Expr\FuncCall($copy($node->name), array_map($copy, $node->args));
        }
        if ($node instanceof \PhpParser\Node\Expr\Assign) {
            return new \PhpParser\Node\Expr\Assign($copy($node->var), $copy($node->expr));
        }
        if ($node instanceof \PhpParser\Node\Expr\BooleanNot) {
            return new \PhpParser\Node\Expr\BooleanNot($copy($node->expr));
        }
        if ($node instanceof \PhpParser\Node\Expr\BinaryOp\Mul
            || $node instanceof \PhpParser\Node\Expr\BinaryOp\Plus
            || $node instanceof \PhpParser\Node\Expr\BinaryOp\Concat
            || $node instanceof \PhpParser\Node\Expr\BinaryOp\Equal) {
            $cls = $node::class;
            return new $cls($copy($node->left), $copy($node->right));
        }
        throw new \LogicException('deepCopyNode: unexpected node ' . $node::class);
    }

    /**
     * Faithful transcription of the PRE-engine-S08 dense algorithm (the
     * rows×cols `array_fill` grid, verbatim from the engine-S08 review
     * base): the offset-indexed band slice must return the identical
     * integer for every read, so a differential over this reference on
     * the seeded fixture set IS the accessor-agreement proof — any slice
     * arithmetic bug moves a read, which moves a cell, which moves this
     * returned cost.
     *
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T1
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T2
     */
    private static function denseForestDp(int $i, int $j, array $T1, array $T2, array &$treedist, int $budget, int $cap): int
    {
        $LL1 = $T1['ll'];       $L1 = $T1['labels'];  $C1 = $T1['costs'];
        $LL2 = $T2['ll'];       $L2 = $T2['labels'];  $C2 = $T2['costs'];
        $iL = $LL1[$i];
        $jL = $LL2[$j];
        $rows = $i - $iL + 2;
        $cols = $j - $jL + 2;
        $lastCol = $cols - 1;
        $m2 = count($L2);

        $fd = array_fill(0, $rows, array_fill(0, $cols, $cap));
        $fd[0][0] = 0;
        $costA = [];
        $run = 0;
        for ($r = 1; $r < $rows; $r++) {
            $absI = max(0, $iL + $r - 1);
            $costA[$r] = $C1[$absI];
            $run += $costA[$r];
            if ($run > $cap) {
                $run = $cap;
            }
            $fd[$r][0] = $run;
        }
        $costB = [];
        $run = 0;
        for ($c = 1; $c < $cols; $c++) {
            $absJ = max(0, $jL + $c - 1);
            $costB[$c] = $C2[$absJ];
            $run += $costB[$c];
            if ($run > $cap) {
                $run = $cap;
            }
            $fd[0][$c] = $run;
        }

        $observedMin = $cap;
        for ($r = 1; $r < $rows; $r++) {
            $abs_i = $iL + $r - 1;
            $costA_r = $costA[$r];
            $cLo = max(1, $r - $budget);
            $cHi = min($lastCol, $r + $budget);

            $rowRef = $fd[$r];
            $above = $fd[$r - 1];
            $rowAligned = $LL1[$abs_i] === $iL;
            $prevR = $rowAligned ? 0 : $LL1[$abs_i] - $iL;
            $tdRow = $treedist[$abs_i] ?? null;
            $rowMin = $cap;
            for ($c = $cLo; $c <= $cHi; $c++) {
                $abs_j = $jL + $c - 1;
                $costB_c = $costB[$c];

                $del = $above[$c] + $costA_r;
                $ins = $rowRef[$c - 1] + $costB_c;

                if ($rowAligned && $LL2[$abs_j] === $jL) {
                    $subCost = $L1[$abs_i] === $L2[$abs_j] ? 0 : ($costA_r > $costB_c ? $costA_r : $costB_c);
                    $sub = $above[$c - 1] + $subCost;
                    $best = min($del, $ins, $sub);
                    if ($best > $cap) {
                        $best = $cap;
                    }
                    $rowRef[$c] = $best;
                    if ($tdRow === null) {
                        $tdRow = array_fill(0, $m2, $cap);
                    }
                    $tdRow[$abs_j] = $best;
                } else {
                    $sub = $fd[$prevR][$LL2[$abs_j] - $jL] + ($tdRow === null ? $cap : $tdRow[$abs_j]);
                    $best = min($del, $ins, $sub);
                    if ($best > $cap) {
                        $best = $cap;
                    }
                    $rowRef[$c] = $best;
                }
                if ($best < $rowMin) {
                    $rowMin = $best;
                }
            }
            $fd[$r] = $rowRef;
            if ($tdRow !== null) {
                $treedist[$abs_i] = $tdRow;
            }
            if ($rowMin < $observedMin) {
                $observedMin = $rowMin;
            }
        }
        return $observedMin;
    }

    /**
     * Dense ted() wrapper mirroring the pre-S08 key-root loop (OVER_BUDGET
     * sentinel = -1, same as the class's private constant).
     *
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T1
     * @param array{labels: list<string>, ll: list<int>, kr: list<int>, costs: list<int>, worst: int} $T2
     */
    private static function denseTed(array $T1, array $T2, int $budget): int
    {
        $n = count($T1['labels']);
        $m = count($T2['labels']);
        $cap = $budget + 1;
        $treedist = [];
        foreach ($T1['kr'] as $i) {
            foreach ($T2['kr'] as $j) {
                $rowMin = self::denseForestDp($i, $j, $T1, $T2, $treedist, $budget, $cap);
                if ($rowMin > $budget) {
                    return -1; // OVER_BUDGET
                }
            }
        }
        $final = $treedist[$n - 1][$m - 1] ?? $cap;
        return $final > $budget ? -1 : $final;
    }

    /**
     * engine-S08 acceptance 2 — the offset-indexed band-slice accessor
     * agrees with the dense reference on a seeded fixture set: every
     * (pair × threshold × cost-config) arm replays the production ted()
     * (reflection-invoked on the SAME memoised tuples the class feeds
     * itself) against the transcribed dense grid, and the returned costs
     * must be bit-identical — in-band equality is the stored-cell
     * equality, out-of-band equality is the accessor's `?? $cap`
     * saturation matching the dense grid's never-written array_fill
     * cells. Non-vacuity: the roster must contain narrow-band arms that
     * both ACCEPT (exact value survives the slice) and saturate to
     * OVER_BUDGET (the refusal path is slice-sensitive too), and the
     * public threshold-0.0 similarity must equal the dense-derived score.
     */
    public function testBandSliceAccessorAgreesWithDenseReferenceOnSeededFixtures(): void
    {
        $semantic = new EditCostModel(EditCostModel::MODEL_SEMANTIC);
        $configs = [
            'default'    => [null, false],
            'semantic'   => [$semantic, false],
            'unnumbered' => [null, true],
            'sem-unnum'  => [$semantic, true],
        ];
        $tupleOf = new \ReflectionMethod(AptedDistance::class, 'tupleOf');
        $tupleOf->setAccessible(true);
        $ted = new \ReflectionMethod(AptedDistance::class, 'ted');
        $ted->setAccessible(true);

        $arms = 0;
        $narrowArms = 0;
        $narrowAccepted = 0;
        $narrowRefused = 0;
        foreach ($configs as $config => [$model, $unnumbered]) {
            $d = new AptedDistance($model, $unnumbered);
            foreach (self::engineS08Pairs() as [$label, $a, $b]) {
                $t1 = $tupleOf->invoke($d, $a);
                $t2 = $tupleOf->invoke($d, $b);
                $n = count($t1['labels']);
                $m = count($t2['labels']);
                // eng-04 mirror: production normalises by the MAX of
                // both cost sums (engine-003 symmetry), not the
                // node-count-selected one. This transcribed reference
                // must feed ted()/the public seam the same denominator
                // the class computes, or the differential compares
                // different budgets. Under the default config max() is
                // the identity of the old ternary (worst ≡ node count);
                // on the semantic configs this is the whole point.
                $worst = max($t1['worst'], $t2['worst']);
                foreach ([0.0, 0.5, 0.85, 0.95, 0.99] as $threshold) {
                    $budget = (int)ceil((1.0 - $threshold) * $worst);
                    $sliceCost = $ted->invoke($d, $t1, $t2, $budget);
                    $denseCost = self::denseTed($t1, $t2, $budget);
                    $this->assertSame(
                        $denseCost,
                        $sliceCost,
                        "band slice disagrees with the dense reference: '$label' [$config] at threshold $threshold"
                    );
                    $arms++;
                    // Narrow = the slice window is genuinely smaller than
                    // the matrix (rows×(2·budget+1) < rows×cols for some
                    // row), i.e. this arm actually exercised saturation.
                    if ($budget < max($n, $m)) {
                        $narrowArms++;
                        if ($sliceCost === -1) {
                            $narrowRefused++;
                        } elseif ($budget < min($n, $m)) {
                            $narrowAccepted++;
                        }
                    }
                }

                // Public seam at threshold 0.0 (no sketch gate, budget =
                // worst ⇒ the widest band the class admits): the reported
                // similarity must equal the dense-derived score on both
                // arms — accepted value or explicit refusal (an unrelated
                // small-tree pair's true distance can exceed the larger
                // tree's cost sum, and the class documents refusal there,
                // never a laundered fraction).
                $public = $d->similarity($a, $b, 0.0);
                $exactDense = self::denseTed($t1, $t2, $worst);
                $this->assertSame(
                    $exactDense === -1 ? AptedDistance::REFUSE : 1.0 - $exactDense / $worst,
                    $public,
                    "public threshold-0.0 seam for '$label' [$config] disagrees with the dense reference"
                );
            }
        }
        $this->assertGreaterThanOrEqual(200, $arms, 'seeded fixture set must be this large');
        $this->assertGreaterThan(0, $narrowArms, 'roster never produced a band narrower than the matrix (vacuous saturation pin)');
        $this->assertGreaterThan(0, $narrowAccepted, 'no narrow-band arm was ACCEPTED — the exact-value side of the slice is unexercised');
        $this->assertGreaterThan(0, $narrowRefused, 'no narrow-band arm saturated to OVER_BUDGET — the refusal side of the slice is unexercised');
    }

    /**
     * eng-06 belt (engine-017; adopted per reviews/exec/eng-06-r1.md) —
     * persisted m-wide packed seeding is measured-cheapest at ~1.0
     * occupancy; do not re-litigate sparse rows.
     *
     * eng-06 tried seeding the persisted treedist rows sparse (empty
     * array + `?? $cap` read-back on the forest-jump leg) and closed
     * honest-zero: at the shapes production actually generates the
     * substitution legs genuinely write 99.75–100% of every touched
     * row's columns (fillFraction 0.9975–1.0), and hash-seeded rows
     * cost strictly MORE peak memory (+16.4–16.8 MB at the 804-node
     * cap-shaped pair, three independent harnesses) than the packed
     * `array_fill(0, $m2, $cap)` seeding, verdicts byte-identical
     * across shapes. The src/docs hunk (1783866, local-only) stayed
     * DISCARDED: eng-05's "every substituted row materialises a whole
     * m-wide array" clause remains TRUE of shipping code.
     *
     * What the halted lane contributed is the two shape-agnostic arms
     * the r1 verdict endorsed, ported here: (a) the 80-arm
     * ted-vs-denseTed/denseForestDp differential over recorded fixture
     * pairs, and (b) the hand-replayed key-root census-equality arm
     * with its vacuity-guard pair fully restored (r-d-r1 M2): rows
     * must exist AND at least one row must carry the exact m-wide
     * packed shape AND no row may be narrower than m — the adopted
     * posture pins that the PACKED seeding observably ran (the WIP
     * witness asserted the opposite polarity because it rode the
     * discarded sparse src; shipping code must show packed rows).
     *
     * The differential is SELF-PROVING (r-d-r1 M1): every (config,
     * pair) arm recomputes forestDp's band-window admission from the
     * same tuple the class consumes — row r loops columns
     * [max(1, r−budget), min(lastCol, r+budget)], so a call clamps
     * strictly inside its full row iff budget sits under the widest
     * key-root span (kr − ll[kr]) on either side — pre-asserts the
     * th=0.99 budget fits under that span ceiling (if a fixture ever
     * drifted below the ceiling the arm would silently run
     * dense==dense and this pre-assertion fails by name), and counts
     * the arms that genuinely admitted clamped windows. At landing
     * 58/80 arms drove a narrowed window against the transcription's
     * full grid — two different code paths, not a tautology. Gutting
     * the packed seeding trips the restored guard pair by name; the
     * forest-jump leg's bare `$tdRow[$abs_j]` read additionally fails
     * loud (undefined-key warnings under failOnWarning) and shifts
     * verdicts the differential compares against denseTed. Rows,
     * columns, budgets: all recorded fixtures, no wall-clock input.
     */
    public function testPackedKeyrootRowsEqualLegacyDenseRowsOnRecordedFixturePair(): void
    {
        $semantic = new EditCostModel(EditCostModel::MODEL_SEMANTIC);
        $configs = [
            'default'    => [null, false],
            'semantic'   => [$semantic, false],
            'unnumbered' => [null, true],
            'sem-unnum'  => [$semantic, true],
        ];
        $tupleOf = new \ReflectionMethod(AptedDistance::class, 'tupleOf');
        $tupleOf->setAccessible(true);
        $ted = new \ReflectionMethod(AptedDistance::class, 'ted');
        $ted->setAccessible(true);

        $recorded = ['t0~t1', 't1~t2', 't2~t3', 't0~t7'];
        $pairRoster = [];
        foreach (self::engineS08Pairs() as [$label, $a, $b]) {
            if (in_array($label, $recorded, true)) {
                $pairRoster[] = [$label, $a, $b];
            }
        }
        $this->assertCount(count($recorded), $pairRoster, 'recorded fixture pair roster drifted');

        $arms = 0;
        $narrowArms = 0;
        $clampedArms = 0;
        foreach ($configs as $config => [$model, $unnumbered]) {
            $d = new AptedDistance($model, $unnumbered);
            foreach ($pairRoster as [$label, $a, $b]) {
                $t1 = $tupleOf->invoke($d, $a);
                $t2 = $tupleOf->invoke($d, $b);
                $m = count($t2['labels']);
                $worst = max($t1['worst'], $t2['worst']);   // eng-04 denominator
                // forestDp's band-window admission, recomputed from the
                // same tuple (r-d-r1 M1 self-proof): row r loops columns
                // [max(1, r−budget), min(lastCol, r+budget)], so some
                // call clamps strictly inside its row iff budget is
                // under the widest key-root span (kr − ll[kr]) either
                // side of the kr × kr loop ted() runs.
                $span = 0;
                foreach ($t1['kr'] as $ki) {
                    $span = max($span, $ki - $t1['ll'][$ki]);
                }
                foreach ($t2['kr'] as $kj) {
                    $span = max($span, $kj - $t2['ll'][$kj]);
                }
                $narrowBudget = (int)ceil(0.01 * $worst);
                $this->assertGreaterThan(
                    $narrowBudget,
                    $span,
                    "fixture '$label' [$config] sits under the band ceiling: widest key-root span $span cannot host a window narrower than the th=0.99 budget $narrowBudget — the differential would silently run dense==dense"
                );
                foreach ([0.0, 0.5, 0.85, 0.95, 0.99] as $threshold) {
                    $budget = (int)ceil((1.0 - $threshold) * $worst);
                    $this->assertSame(
                        self::denseTed($t1, $t2, $budget),
                        $ted->invoke($d, $t1, $t2, $budget),
                        "packed key-root rows disagree with the legacy dense transcription: '$label' [$config] at threshold $threshold"
                    );
                    $arms++;
                    if ($budget < $m) {
                        $narrowArms++;
                    }
                    if ($budget < $span) {
                        $clampedArms++;
                    }
                }
            }
        }
        $this->assertGreaterThanOrEqual(80, $arms, 'fixture roster must arm every differential above');
        $this->assertGreaterThan(0, $narrowArms, 'no arm had a band narrower than the matrix (vacuous packed-seeding pin)');
        $this->assertGreaterThan(0, $clampedArms, 'no differential arm admitted a clamped forestDp window (vacuous band pin — every arm ran dense==dense)');

        // Hand-replayed census-equality arm, default config, narrow band
        // (0.85): replay ted()'s key-root loop through forestDp (the very
        // method whose seeding is under belt) so the materialised
        // $treedist rows stay observable, then census them. The replay
        // must agree with denseTed — same verdict through the same seams.
        $d = new AptedDistance();
        $t1 = $tupleOf->invoke($d, $pairRoster[0][1]);
        $t2 = $tupleOf->invoke($d, $pairRoster[0][2]);
        $worst = max($t1['worst'], $t2['worst']);
        $budget = (int)ceil(0.15 * $worst);
        $cap = $budget + 1;
        $m2 = count($t2['labels']);
        $forestDp = new \ReflectionMethod(AptedDistance::class, 'forestDp');
        $forestDp->setAccessible(true);
        $treedist = [];
        $treedistRef = &$treedist;   // invokeArgs by-reference slot: the
                                     // rows must mutate in MY frame — an
                                     // invoke() would detach them and the
                                     // final-cell read below would run on
                                     // an always-empty matrix.
        $replayVerdict = -1;   // -1 mirrors denseTed's OVER_BUDGET encoding
        $done = false;
        foreach ($t1['kr'] as $i) {
            foreach ($t2['kr'] as $j) {
                $rowMin = $forestDp->invokeArgs($d, [$i, $j, $t1, $t2, &$treedistRef, $budget, $cap]);
                if ($rowMin > $budget) {
                    $replayVerdict = -1;
                    $done = true;
                    break 2;
                }
            }
        }
        if (!$done) {
            $final = $treedist[count($t1['labels']) - 1][$m2 - 1] ?? $cap;
            $replayVerdict = $final > $budget ? -1 : $final;
        }
        $this->assertSame(
            self::denseTed($t1, $t2, $budget),
            $replayVerdict,
            'hand-replayed key-root loop disagrees with the legacy dense transcription'
        );
        // Restored census vacuity guards (r-d-r1 M2): the WIP's pair was
        // materialised>0 AND narrow>0 (its polarity only held on the
        // discarded sparse src). Shipping posture inverts the shape
        // half: packed rows MUST exist, narrow rows MUST NOT — gutting
        // the m-wide seeding trips both new guards by name.
        $materialised = 0;
        $packedRows = 0;
        $narrowRows = 0;
        foreach ($treedist as $row) {
            if ($row === null) {
                continue;
            }
            $materialised++;
            if (count($row) === $m2) {
                $packedRows++;
            } elseif (count($row) < $m2) {
                $narrowRows++;
            }
        }
        $this->assertGreaterThan(0, $materialised, 'no treedist row was ever materialised (vacuous census)');
        $this->assertGreaterThan(0, $packedRows, 'no materialised row carries the exact m-wide packed shape — packed seeding never ran (vacuous packed-shape pin)');
        $this->assertSame(0, $narrowRows, 'a materialised row is narrower than the m-wide packed seeding — the sparse shape is back; do not re-litigate it (eng-06-r1.md)');
    }

    /**
     * engine-S08 notes — "per-row lazy saturation must never read a
     * stale cell from a previous call". The chosen shape keeps the slice
     * grid call-local (fresh $band/$fd0 per forestDp invocation), so the
     * hazard is structural rather than temporal; this pin proves it at
     * the observable seam: interleaving pairs (including pairs that
     * share tree objects through the instance memos) in two opposite
     * orders on two instances must answer identically. A scratch grid
     * that bled cells between calls, or a memo-sensitive slice bound to
     * per-call state wrongly, would order-perturb these scores.
     */
    public function testBandSliceScoresAreOrderIndependentAcrossInterleavedPairs(): void
    {
        $trees = [];
        foreach (self::engineS08TreeSpecs() as $idx => [$seed, $budget]) {
            mt_srand($seed);
            $trees[$idx] = self::growExpression($budget);
        }
        // Pairs deliberately share nodes (t0 twice, t1 twice, …) so both
        // the tuple memos AND the per-call grids are warm in mixed order.
        $pairDefs = [[0, 0], [0, 1], [1, 2], [2, 3], [3, 4], [4, 5], [5, 6], [6, 7], [0, 7], [1, 1], [2, 2], [7, 7]];
        $pairs = [];
        foreach ($pairDefs as $k => [$x, $y]) {
            $pairs["p$k"] = [$trees[$x], $trees[$y]];
        }
        // Mutation arms give NON-degenerate accepted scores (cost 1 under
        // a narrow band, same-size so the sketch gate stays silent), so
        // order-independence is pinned on real values, not only on
        // 1.0/0.0 saturation bookends.
        foreach ([0, 3, 5, 7] as $k) {
            $mut = self::leafRenamedCopy($trees[$k]);
            if ($mut !== null) {
                $pairs["m$k"] = [$trees[$k], $mut];
            }
        }

        $keysForward = array_keys($pairs);
        $resultsA = [];
        $resultsB = [];
        $dA = new AptedDistance();
        $dB = new AptedDistance();
        foreach ($keysForward as $key) {
            [$a, $b] = $pairs[$key];
            $resultsA[$key] = $dA->similarity($a, $b, 0.85);
        }
        foreach (array_reverse($keysForward) as $key) {
            [$a, $b] = $pairs[$key];
            $resultsB[$key] = $dB->similarity($a, $b, 0.85);
        }
        ksort($resultsA);
        ksort($resultsB);
        $this->assertSame(
            $resultsA,
            $resultsB,
            'band-slice scores must not depend on the interleaving order of prior key-root calls'
        );
        // Non-vacuity: at least one pair sits strictly between the
        // saturation bookends, so the comparison above actually has
        // band-sensitive values to lose.
        $interior = 0;
        foreach ($resultsA as $sim) {
            if ($sim > AptedDistance::REFUSE && $sim < 1.0) {
                $interior++;
            }
        }
        $this->assertGreaterThan(0, $interior, 'roster has no accepted non-perfect score (order pin would be vacuous)');

        // Re-running each pair warm on the SAME instance must also be
        // stable (second call = memo-warm inputs, fresh grids).
        foreach ($keysForward as $key) {
            [$a, $b] = $pairs[$key];
            $this->assertSame(
                $resultsA[$key],
                $dA->similarity($a, $b, 0.85),
                "memo-warm re-run of '$key' must reproduce the cold answer"
            );
        }
    }

    // ------------------------------------------------------------------
    // engine-S11 (engine-013) — TED labels carry the ref/spread flags
    // ------------------------------------------------------------------

    /**
     * engine-013 acceptance 1 — a by-ref call argument is no longer a
     * free relabel to the TED lens. `f($x)` vs `f(&$x)`: both trees are
     * 7 canonical nodes (function, param-less decl trunk, the call, the
     * Arg, the Name, two Variables — the block root folds the wrapper),
     * every label but the Arg's now differs (`Arg#false#false` against
     * `Arg#true#false`), so the exact DP charges exactly one unit-cost
     * substitution: similarity = 1 − 1/7. The pre-fix score was 1.0
     * (the flags lived only in the serializer stream), measured on the
     * HEAD base and recorded in reviews/exec/engine-S11.impl.md.
     */
    public function testByRefCallArgumentChargesASubstitution(): void
    {
        $a = $this->canonical('<?php function f() { g($x); }');
        $b = $this->canonical('<?php function f() { g(&$x); }');

        $sim = (new AptedDistance())->similarity($a, $b, 0.0);
        $this->assertLessThan(1.0, $sim, 'a by-ref argument must not be a 0-cost substitution (engine-013)');
        $this->assertSame(1.0 - 1.0 / 7.0, $sim, 'exactly the one Arg label substitution is charged');
    }

    /**
     * engine-013 acceptance 1 — the spread form likewise: `f(...$xs)`
     * vs `f($xs)` is the same single-Arg trunk with `Arg#false#true`
     * against `Arg#false#false`, so 1 − 1/7, never the pre-fix 1.0.
     */
    public function testSpreadCallArgumentChargesASubstitution(): void
    {
        $a = $this->canonical('<?php function f() { g(...$xs); }');
        $b = $this->canonical('<?php function f() { g($xs); }');

        $sim = (new AptedDistance())->similarity($a, $b, 0.0);
        $this->assertLessThan(1.0, $sim, 'a spread argument must not be a 0-cost substitution (engine-013)');
        $this->assertSame(1.0 - 1.0 / 7.0, $sim, 'exactly the one Arg label substitution is charged');
    }

    /**
     * engine-013 acceptance 1 — the parameter side of the same pair of
     * flags: `f(&$x)` vs `f($x)` (`Param#0#true#false` against
     * `Param#0#false#false`) and the variadic form (`...$xs` vs `$xs`,
     * `Param#0#false#true` against `Param#0#false#false`). Both trees
     * are 6 canonical nodes; one substitution each ⇒ 1 − 1/6.
     */
    public function testByRefAndVariadicParametersChargeASubstitution(): void
    {
        $refA = $this->canonical('<?php function f($x) { return $x; }');
        $refB = $this->canonical('<?php function f(&$x) { return $x; }');
        $varA = $this->canonical('<?php function f(...$xs) { return $xs; }');
        $varB = $this->canonical('<?php function f($xs) { return $xs; }');

        $this->assertLessThan(
            1.0,
            (new AptedDistance())->similarity($refA, $refB, 0.0),
            'a by-ref parameter must not be a 0-cost substitution (engine-013)'
        );
        $this->assertSame(1.0 - 1.0 / 6.0, (new AptedDistance())->similarity($refA, $refB, 0.0));
        $this->assertLessThan(
            1.0,
            (new AptedDistance())->similarity($varA, $varB, 0.0),
            'a variadic parameter must not be a 0-cost substitution (engine-013)'
        );
        $this->assertSame(1.0 - 1.0 / 6.0, (new AptedDistance())->similarity($varA, $varB, 0.0));
    }

    /**
     * engine-013 acceptance 1 (second half) + acceptance 4 — a pair
     * with no reference-carrying nodes keeps its PRIOR score, exact
     * values captured on the HEAD base before the label change and
     * pinned here on every cost configuration (op-swap 0.875 = the
     * exact d = 1 arm of the S09 truth table, permuted = 1 − 8/11):
     * identical flags on both sides serialize to identical fragments,
     * so the substitution structure is untouched. The golden suite
     * (three snapshots) is the corpus-scale proof of the same law and
     * stayed byte-identical under the shipped arm.
     */
    public function testPairWithoutFlagDivergenceKeepsItsPriorScoreExactly(): void
    {
        $configs = self::costModelConfigs();

        $opA = $this->canonical('<?php function f($x) { return $x * 2; }');
        $opB = $this->canonical('<?php function g($y) { return $y + 2; }');
        $permA = $this->canonical('<?php function f() { $u = 1; if ($u) { g(); } }');
        $permB = $this->canonical('<?php function f() { if ($u) { g(); } $u = 1; }');
        $plainA = $this->canonical('<?php function f($a, $b) { return g($a) + h($b); }');
        $plainB = $this->canonical('<?php function f($x, $y) { return g($x) + h($y); }');

        // HEAD-prior exact values (both sides) per cost configuration —
        // captured on the unpatched base before the label change
        // (reviews/exec/engine-S11.impl.md, score table row 'op-swap' /
        // 'permuted' / 'plain-arg'): identical flags on both trees
        // serialize to identical fragments, so the substitution
        // structure — and every score here — is untouched.
        $prior = [
            'default'    => [0.875, 1.0 - 8.0 / 11.0],
            'semantic'   => [0.875, 0.46153846153846156],
            'unnumbered' => [0.875, 1.0 - 8.0 / 11.0],
            'sem-unnum'  => [0.875, 0.46153846153846156],
        ];
        foreach ($configs as $config => [$model, $unnumbered]) {
            $d = new AptedDistance($model, $unnumbered);
            [$opPrior, $permPrior] = $prior[$config];
            $this->assertSame($opPrior, $d->similarity($opA, $opB, 0.0), "op-swap pair moved under config '$config'");
            $this->assertSame(
                $permPrior,
                $d->similarity($permA, $permB, 0.0),
                "permuted pair moved under config '$config'"
            );
            $this->assertEqualsWithDelta(
                1.0,
                $d->similarity($plainA, $plainB, 0.0),
                1e-12,
                "flag-free near-dupe moved under config '$config'"
            );
        }
    }

    /**
     * engine-013 acceptance 4 — the exact tier already saw the flags
     * (the serializer stream carried `Arg#true#false` while the label
     * was a bare `Arg`), and this step does not move the serializer
     * bytes: walk() and labelOf() both consume AstSerializer::propTag,
     * and the token fragments stay exactly what they were. The pins:
     * the by-ref call pair's structural hashes differ (no false EXACT
     * was ever possible), and propTag is the byte-exact fragment
     * source for both flag states.
     */
    public function testExactTierAlreadyCarriedTheFlagsAndKeepsItsStreamBytes(): void
    {
        $hasher = new SubtreeHasher();
        $a = $this->canonical('<?php function f() { g($x); }');
        $b = $this->canonical('<?php function f() { g(&$x); }');

        $this->assertNotSame(
            $hasher->hash($a),
            $hasher->hash($b),
            'exact tier distinguishes by-ref before and after engine-S11 (no 0-cost false EXACT)'
        );
        $tokensA = \Phpdup\Util\AstSerializer::tokens($a);
        $tokensB = \Phpdup\Util\AstSerializer::tokens($b);
        $this->assertContains('Arg#false#false(', $tokensA, 'walk() still emits the serializer fragment via propTag');
        $this->assertContains('Arg#true#false(', $tokensB, 'the by-ref serializer byte is unchanged by engine-S11');

        // propTag is the single fragment: one TYPE_APPEND per scalar
        // sub-node value, in sub-node-name order — the exact bytes
        // walk() appends. Param carries flags:int too.
        $plainArg = new \PhpParser\Node\Arg(new \PhpParser\Node\Expr\Variable('x'));
        $this->assertSame('#false#false', \Phpdup\Util\AstSerializer::propTag($plainArg));
        $refArg = new \PhpParser\Node\Arg(new \PhpParser\Node\Expr\Variable('x'), true, false);
        $this->assertSame('#true#false', \Phpdup\Util\AstSerializer::propTag($refArg));
        $plainParam = new \PhpParser\Node\Param(new \PhpParser\Node\Expr\Variable('x'));
        $this->assertSame('#0#false#false', \Phpdup\Util\AstSerializer::propTag($plainParam));
    }

    /**
     * engine-S11 shipped-arm disclosure — the FULL sweep (the finding's
     * primary arm): every composite label carries propTag, not just
     * Arg/Param, so a visibility-divergent pair of otherwise identical
     * methods now charges real distance too (`Stmt_ClassMethod#1`
     * against `Stmt_ClassMethod#4` plus the promoted-flag effect on
     * `Param`). Pre-fix this pair was 1.0; the /tmp golden measurement
     * under the shipped arm came back zero-delta on all three
     * snapshots (the fixtures carry no flag divergence), which is why
     * no tests/Golden change rides this commit.
     */
    public function testFullSweepArmCarriesFlagsBeyondArgAndParam(): void
    {
        $pub = $this->canonical('<?php class K { public function m() { return 1; } }');
        $priv = $this->canonical('<?php class K { private function m() { return 1; } }');

        $sim = (new AptedDistance())->similarity($pub, $priv, 0.0);
        $this->assertLessThan(1.0, $sim, 'the full-sweep arm charges visibility-divergent method labels');
        $this->assertSame(0.75, $sim, 'prior 1.0 (HEAD) → 0.75, disclosed in reviews/exec/engine-S11.impl.md');
    }
}
