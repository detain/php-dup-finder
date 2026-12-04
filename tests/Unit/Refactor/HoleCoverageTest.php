<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PHPUnit\Framework\TestCase;
use PhpParser\PrettyPrinter\Standard;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\HoleCoverage;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\ClusterScope;
use Phpdup\Reporting\RefactorPatchReporter;

/**
 * Item 5.4(c): the coverage measurement + fragment span + canonical
 * template resolution feeding the re-expression posture.
 */
final class HoleCoverageTest extends TestCase
{
    public function testCoverageIsZeroWithoutHoles(): void
    {
        $cluster = $this->clusterFor([
            'function a() { x(); y(); }',
            'function a() { x(); y(); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $this->assertSame([], $cluster->holes);
        $this->assertEqualsWithDelta(0.0, HoleCoverage::coverage($cluster), 0.0001);
    }

    public function testCoverageIsOneForWholeTemplateHole(): void
    {
        // Two structurally different bodies (fallback array hole) leave the
        // divergence... use directly-conflicting statement classes instead:
        // `echo 1;` vs `x();` at stmts/0 → class mismatch → subtree hole
        // over that stmt only, so coverage < 1. The clean whole-template
        // hole is a single-member-free trick: hand-set it.
        $cluster         = $this->clusterFor([
            'function a() { x(); y(); }',
            'function a() { x(); y(); }',
        ]);
        (new AntiUnifier())->unify($cluster);
        $cluster->holePaths = ['__P9' => []];

        $this->assertEqualsWithDelta(1.0, HoleCoverage::coverage($cluster), 0.0001);
        $this->assertNull(HoleCoverage::fragmentSpan($cluster));
    }

    public function testPartialHoleCoverageSitsBetween(): void
    {
        // Same skeleton, one literal hole deep inside stmt 0's condition of a
        // 3-statement body → strictly between 0 and 1.
        $cluster = $this->clusterFor([
            'function a($s) { if ($s > 1) { x(); } y(); z(); }',
            'function a($s) { if ($s > 2) { x(); } y(); z(); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $this->assertNotEmpty($cluster->holes);
        $coverage = HoleCoverage::coverage($cluster);
        $this->assertNotNull($coverage);
        $this->assertGreaterThan(0.0, $coverage);
        $this->assertLessThan(0.5, $coverage, 'one literal deep in stmts/0 is a small fraction of the body');
    }

    public function testFragmentSpanSkipsHoleTouchedStatements(): void
    {
        // Hole lives inside the FIRST top-level statement; the run of
        // untouched statements is the tail pair.
        $cluster = $this->clusterFor([
            'function a($s) { if ($s > 1) { x(); } y(); z(); }',
            'function a($s) { if ($s > 2) { x(); } y(); z(); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $span = HoleCoverage::fragmentSpan($cluster);
        $this->assertNotNull($span);
        $this->assertSame(1, $span['start'], 'stmts/0 is hole-touched; the run starts at index 1');
        $this->assertSame(2, $span['length'], 'y(); z(); remain hole-free');
    }

    public function testCoverageNullWithoutGeneralizedAst(): void
    {
        $cluster = new Cluster('NOAST', [], 1.0, false);
        $this->assertNull(HoleCoverage::coverage($cluster));
        $this->assertNull(HoleCoverage::fragmentSpan($cluster));
        $this->assertNull(HoleCoverage::canonicalTemplate($cluster));
    }

    public function testCanonicalTemplatePrefersTheMedoid(): void
    {
        $members = $this->blocks([
            'function a() { x(); }',
            'function b() { y(); }',
        ]);
        $cluster                 = new Cluster('MED', $members, 1.0, false);
        $cluster->medoidId       = $members[1]->id;

        $this->assertSame($members[1], HoleCoverage::canonicalTemplate($cluster));

        // Unrecorded medoid (residue clusters) → historical members[0].
        $cluster->medoidId = null;
        $this->assertSame($members[0], HoleCoverage::canonicalTemplate($cluster));

        // Dangling medoid id (member not in this cluster) → members[0], never null.
        $cluster->medoidId = 'ghost-id';
        $this->assertSame($members[0], HoleCoverage::canonicalTemplate($cluster));
    }

    public function testRootStmtsRoundTrip(): void
    {
        $cluster = $this->clusterFor(['function a() { x(); y(); }', 'function a() { x(); y(); }']);
        (new AntiUnifier())->unify($cluster);

        $this->assertCount(2, HoleCoverage::rootStmts($cluster));
        // Non-stmt root (the parsed Function_ IS a stmt with stmts; an Expr
        // root would yield []) — exercise the empty path:
        $cluster->generalizedAst = null;
        $this->assertSame([], HoleCoverage::rootStmts($cluster));
    }

    // ── output-S26 (php-dup-finder-output-018): degraded surface ─────────────

    public function testDegradedSurfaceReportsNothingOnCleanEvidence(): void
    {
        $cluster = $this->clusterFor([
            'function a() { x(); y(); }',
            'function a() { x(); y(); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $cluster->holes = [
            new Hole('__A', 'literal', ['1', '2'], false),
        ];

        $this->assertFalse(HoleCoverage::isDegraded($cluster));
        $this->assertSame([], HoleCoverage::degradedHoles($cluster));
    }

    public function testDegradedSurfaceListsExactlyTheDegradedHoles(): void
    {
        $cluster = $this->clusterFor([
            'function a() { x(); y(); }',
            'function a() { x(); y(); }',
        ]);

        $clean  = new Hole('__A', 'literal', ['1', '2'], false);
        $broken = new Hole('__B', 'subtree', ['m();', ''], true);
        $cluster->holes = [$clean, $broken];

        $this->assertTrue(HoleCoverage::isDegraded($cluster));
        // Object identity: reporters get the very holes to annotate, not copies.
        $this->assertSame([$broken], HoleCoverage::degradedHoles($cluster));
    }

    public function testDegradedSurfaceFromRealUnificationOfMisrecordClass(): void
    {
        // End-to-end: the collision shape from output-018 (a value hole at
        // stmts/1 plus a short member whose slot content is unrecoverable)
        // must be discoverable through this surface alone.
        $cluster = $this->clusterFor([
            'function h($x) { k(); m(); }',
            'function h($x) { k(); return 5; }',
            'function h($x) { k(); q(); }',
            'function h($x) { k(); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $this->assertTrue(HoleCoverage::isDegraded($cluster));
        $degraded = HoleCoverage::degradedHoles($cluster);
        $this->assertCount(1, $degraded);
        $this->assertSame('__P0', $degraded[0]->placeholder);
        $this->assertSame(['m();', 'return 5;', 'q();', ''], $degraded[0]->observedValues);
    }

    /** @param list<string> $functions */
    private function clusterFor(array $functions): Cluster
    {
        return new Cluster('TEST', $this->blocks($functions), 1.0, false);
    }

    // ── once-S35 (php-dup-finder-once-039): full-kind backfill + id-keyed remap ──

    public function testCallAndIdentifierHolesGetObservedPathBackfillNotOptionalOnly(): void
    {
        // The finding's first leg: value holes (a diverging CALL name and a
        // diverging IDENTIFIER argument) must backfill prior members from
        // the observed walk — seed repr where a member walked this exact
        // path cleanly — the old bookkeeping covered optional_block only.
        // Ids BLK0/1/2 are stamped by the helper: PreprocessStage assigns
        // ids in the real pipeline, and the remap addresses by them.
        $cluster = $this->clusterFor([
            'function s35_a($x) { f1(); k($x); }',
            'function s35_b($x) { f2(); k($x); }',
            'function s35_c($x) { f1(); k($y); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $holes = [];
        foreach ($cluster->holes as $h) {
            $holes[$h->placeholder] = [$h->kind, $h->observedValues, $h->isDegraded()];
        }

        // Seed is member 0 (all sizes equal — the first ranked candidate
        // wins ties), so every row here is walk-observed or honest
        // seed-repr backfill: no MISSING fabrication on clean paths.
        $this->assertSame(
            ['__P0' => ['name',       ['f1', 'f2', 'f1'], false],
             '__P1' => ['identifier', ['$x', '$x', '$y'], false]],
            $holes,
            'call/identifier holes carry one backfilled row per prior member — the row count never trails the member count',
        );

        // holePaths wire: the holes' template-relative paths persist and
        // stay keyed by placeholder, whatever the row remap does.
        $this->assertSame(['__P0', '__P1'], array_keys($cluster->holePaths));
        foreach ($cluster->holes as $h) {
            $this->assertArrayHasKey($h->placeholder, $cluster->holePaths);
            $this->assertNotEmpty($cluster->holePaths[$h->placeholder]);
        }
    }

    public function testSeedReorderKeepsRowsAlignedByMemberId(): void
    {
        // The finding's second leg: when the winning seed is NOT member 0
        // (here the biggest member, cluster index 2), every hole's rows
        // must land beside the member that actually produced them. The
        // remap addresses rows by member id (ctx->localMemberIds recorded
        // at walk time) in one pass over all holes.
        $codes = [
            'function s35_r0($x) { g(1); }',
            'function s35_r1($x) { g(2); }',
            'function s35_r2($x) { g(3); h(); }',
        ];
        $cluster = $this->clusterFor($codes); // ids BLK0, BLK1, BLK2 — unique
        (new AntiUnifier())->unify($cluster);

        // The fixture must truly reorder: the template IS the last member.
        $printer = new Standard();
        $this->assertSame(
            trim($printer->prettyPrint([$cluster->members[2]->ast])),
            trim($printer->prettyPrint([$cluster->generalizedAst])),
            'seed must be cluster index 2 for this to exercise the reorder',
        );

        // Members 0/1 are shorter than the seed template: their slots are
        // verified-absent (degraded by the dropped k(1)/k(2) extras), the
        // seed owns both segments. Row i belongs to member i, addressed by
        // the BLK ids — the '' rows are members 0 and 1's own absence.
        $rows = [];
        foreach ($cluster->holes as $h) {
            $rows[$h->placeholder] = $h->observedValues;
        }
        $this->assertSame(
            ['__O0' => ['', '', 'g(3);'], '__O1' => ['', '', 'h();']],
            $rows,
        );
        foreach ($cluster->holes as $h) {
            $this->assertSame(3, count($h->observedValues), $h->placeholder . ' stays dense');
        }
    }

    public function testIdlessClusterFallsBackToTheKnownTranspositionIdentically(): void
    {
        // Belt on belt: the same reorder run WITHOUT member ids (fixtures
        // built outside PreprocessStage) must produce byte-identical hole
        // rows and holePaths — the positional 0↔seedIdx fallback and the
        // id-addressed remap agree wherever ids are derivable, so no
        // consumer (S44/S46/S48 apply chain, reporters) can see a shift.
        $codes = [
            'function s35_r0($x) { g(1); }',
            'function s35_r1($x) { g(2); }',
            'function s35_r2($x) { g(3); h(); }',
        ];

        $stamped = $this->clusterFor($codes);
        (new AntiUnifier())->unify($stamped);

        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $plain     = [];
        foreach ($codes as $i => $code) {
            $extracted = $extractor->extract("test{$i}.php", $parser->parseCode('<?php ' . $code));
            $this->assertNotEmpty($extracted);
            $plain[] = $extracted[0]; // id stays '' — unstamped
        }
        $unstamped = new Cluster('TEST', $plain, 1.0, false);
        (new AntiUnifier())->unify($unstamped);

        $harvest = static function (Cluster $c): array {
            $out = [];
            foreach ($c->holes as $h) {
                $out[$h->placeholder] = [$h->kind, $h->observedValues, $h->isDegraded()];
            }
            return [$out, $c->holePaths];
        };
        $this->assertSame($harvest($stamped), $harvest($unstamped));
    }

    // ── output-S17 (php-dup-finder-output-026): shared lazy/memo coverage ────

    public function testCoverageLazyAnswersZeroWithoutTallyOnHolelessTemplate(): void
    {
        // Guarded arm: the provable-zero shortcut mirroring
        // JsonReporter::coverageOf (output-S41) — a template with NO hole
        // paths can only tally [total ≥ 1, covered = 0]. Neutering the
        // shortcut makes the counter read 1, not 0; the VALUE stays 0.0
        // either way, so the counter is the arm that carries the finding.
        $cluster = $this->clusterFor([
            'function a() { x(); y(); }',
            'function a() { x(); y(); }',
        ]);
        (new AntiUnifier())->unify($cluster);
        $this->assertSame([], $cluster->holePaths, 'fixture must be hole-less for this arm');
        $this->assertInstanceOf(\PhpParser\Node::class, $cluster->generalizedAst);

        HoleCoverage::beginRun();
        $this->assertSame(0, HoleCoverage::coverageTallies(), 'beginRun() zeroes the tally counter');
        $this->assertSame(0.0, HoleCoverage::coverageLazy($cluster));
        $this->assertSame(0, HoleCoverage::coverageTallies(), 'the lazy arm dispatched NO tally walk');
        // Behaviour-identical: the walk the shortcut skipped answers the same.
        $this->assertSame(HoleCoverage::coverage($cluster), HoleCoverage::coverageLazy($cluster));
    }

    public function testCoverageLazyPaysOneTallyPerClusterAcrossReporterInstantiations(): void
    {
        // Guarded arm: the run memo serving two fresh reporter
        // instantiations (--refactor-patch + --apply at ReportStage's
        // sink legs, and the CLI buffer + final renders). Without the
        // memo the second counter assert reads 2 (the finding's repeat
        // pattern), not 1.
        $cluster = $this->clusterFor([
            'function a($s) { if ($s > 1) { x(); } y(); z(); }',
            'function a($s) { if ($s > 2) { x(); } y(); z(); }',
        ]);
        (new AntiUnifier())->unify($cluster);
        $this->assertNotSame([], $cluster->holePaths, 'this arm needs hole paths present');
        $expected = HoleCoverage::coverage($cluster);
        $this->assertNotNull($expected);
        $this->assertGreaterThan(0.0, $expected);

        HoleCoverage::beginRun();
        $first = HoleCoverage::coverageLazy($cluster); // instance A
        $this->assertSame(1, HoleCoverage::coverageTallies(), 'the first read walks the template once');
        $second = HoleCoverage::coverageLazy($cluster); // instance B, same run
        $this->assertSame(1, HoleCoverage::coverageTallies(),
            'later reads inside the window ride the memo — at most one tally per cluster per run');
        $this->assertSame($expected, $first, 'a memo miss serves exactly the fresh-walk answer');
        $this->assertSame($first, $second, 'a memo hit is byte-equal to the compute');
    }

    public function testCoverageLazyNullAstDelegatesAndRidesTheMemo(): void
    {
        // Guarded arm: the no-template case stays the CALLEE'S answer,
        // not the lazy one (mirrors JsonReporterWindowTest's null-
        // delegation pin) — and the null rides the memo like any float,
        // so the per-cluster-per-window dispatch total is still one.
        $cluster = new Cluster('NOAST', [], 1.0, false);
        $cluster->holePaths = ['__P0' => [0]]; // holes WITHOUT an AST: delegation is mandatory

        HoleCoverage::beginRun();
        $this->assertNull(HoleCoverage::coverageLazy($cluster));
        $this->assertSame(1, HoleCoverage::coverageTallies(), 'the null answer counts as the dispatched compute it is');
        $this->assertNull(HoleCoverage::coverageLazy($cluster));
        $this->assertSame(1, HoleCoverage::coverageTallies(), 'the memo serves the null too');
    }

    public function testCoverageMemoWindowSwapInvalidatesStaleAnswers(): void
    {
        // Guarded arm: the beginRun() invalidation — THE determinism
        // contract (ClusterScope's restamp arm, template half: a Watch
        // re-unification hands the SAME Cluster object to the next run
        // with rewritten evidence). r1 Finding 1 cure: run 2 keeps
        // holePaths NON-EMPTY on a different geometry (whole-template
        // hole), so the provable-zero arm CANNOT answer and the memo is
        // genuinely consulted — the only path to 1.0 is a memo miss
        // dispatching a fresh walk. A memo that survives the window
        // swap (neutered to ??= instead of =) serves run 1's small
        // fraction and this pin goes RED on the stale value AND on the
        // missing recompute dispatch.
        $cluster = $this->clusterFor([
            'function a($s) { if ($s > 1) { x(); } y(); z(); }',
            'function a($s) { if ($s > 2) { x(); } y(); z(); }',
        ]);
        (new AntiUnifier())->unify($cluster);
        $this->assertNotSame([], $cluster->holePaths);

        HoleCoverage::beginRun();
        $run1 = HoleCoverage::coverageLazy($cluster);
        $this->assertNotNull($run1);
        $this->assertGreaterThan(0.0, $run1, 'run 1 measures the holes it was given');
        $this->assertLessThan(1.0, $run1, 'the two windows must answer distinct values (staleness stays visible)');

        // In-process rewrite of the evidence (public-mutable by design):
        // non-empty hole paths, different geometry — the root path covers
        // the whole template (shape pinned by testCoverageIsOneForWholeTemplateHole).
        $cluster->holePaths = ['__P9' => []];

        HoleCoverage::beginRun(); // run 2 opens
        $this->assertSame(0, HoleCoverage::coverageTallies(), 'the swap zeroes the counter');
        $this->assertSame(1.0, HoleCoverage::coverageLazy($cluster),
            'run 2 answers the NEW geometry — no previous-run fraction leaks across the window boundary');
        $this->assertSame(1, HoleCoverage::coverageTallies(),
            'the fresh answer rode a dispatched recompute — the memo was genuinely invalidated');
    }

    public function testClusterScopeBeginRunInvalidatesTheCoverageMemo(): void
    {
        // Chain pin (output-S17 fix1, r1 Finding 1): the PRODUCTION
        // window-opener is ClusterScope::beginRun() — ReportStage::run()
        // calls it, never HoleCoverage::beginRun() directly. Both run
        // memos must open AND invalidate on that chain (the lockstep
        // law the S17 carrier wrote into ClusterScope). A concurrent or
        // future lane dropping the chained call (the S13-style beginRun
        // rewire) leaves every direct-call pin green while cluster-cache
        // replay / Watch / Server re-entry serves a previous run's
        // coverage into the CLI honesty stance and the F1b apply-refusal
        // gate — this pin reddens on the chain instead.
        $cluster = $this->clusterFor([
            'function a($s) { if ($s > 1) { x(); } y(); z(); }',
            'function a($s) { if ($s > 2) { x(); } y(); z(); }',
        ]);
        (new AntiUnifier())->unify($cluster);
        $this->assertNotSame([], $cluster->holePaths);

        ClusterScope::beginRun(); // the entry the report path actually takes
        $run1 = HoleCoverage::coverageLazy($cluster);
        $this->assertNotNull($run1);
        $this->assertGreaterThan(0.0, $run1, 'run 1 measures the holes it was given');
        $this->assertLessThan(1.0, $run1, 'the two windows must answer distinct values');
        $this->assertSame(1, HoleCoverage::coverageTallies(),
            'the chain-opened window starts from a zeroed counter and dispatches exactly one tally');

        // Window re-entry with rewritten evidence, through the production opener.
        $cluster->holePaths = ['__P9' => []];
        ClusterScope::beginRun();
        $this->assertSame(0, HoleCoverage::coverageTallies(),
            'ClusterScope::beginRun resets the coverage counter through the chain, not a direct call');
        $this->assertSame(1.0, HoleCoverage::coverageLazy($cluster),
            'the chain-invalidated memo answers the new geometry, never the stale fraction');
        $this->assertSame(1, HoleCoverage::coverageTallies(),
            'the recompute rode the memo-miss seam — one dispatched tally through the chain');
    }

    public function testClusterScopeBeginRunBodyCarriesTheCoverageChain(): void
    {
        // Chain pin, source-doctrine arm (S34 precedent, same shape as
        // the grep-gone pin below — a counter alone cannot prove WHERE
        // the reset is wired): the production opener's body must
        // literally dispatch HoleCoverage::beginRun(). Deleting the call
        // line reddens the functional chain pin above; deleting the
        // chain while faking the reset elsewhere still cannot pass both
        // arms across the real ReportStage wiring.
        $method = new \ReflectionMethod(ClusterScope::class, 'beginRun');
        $lines  = file((string) $method->getDeclaringClass()->getFileName());
        $this->assertIsArray($lines);
        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
        $this->assertSame(1, substr_count($body, 'HoleCoverage::beginRun()'),
            'ClusterScope::beginRun() carries exactly one coverage-memo reset (both run memos open together)');
    }

    public function testReportConsumersCallTheSharedHelperNotTheRawWalker(): void
    {
        // output-S17 grep-gone invariant (source-level arm, S34 doctrine:
        // a counter cannot reach this). Neither report surface may
        // dispatch a raw coverage() walk — the string must be absent from
        // both files, docblocks included; both carry the named helper.
        $expectations = [
            CliReporter::class           => 1, // the per-cluster stance arm
            RefactorPatchReporter::class => 2, // the F1b gate + its @see prose
        ];
        foreach ($expectations as $class => $lazySites) {
            $src = (string)file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertSame(0, substr_count($src, 'HoleCoverage::coverage('),
                $class . ': the raw coverage dispatch must be gone (grep-gone invariant)');
            $this->assertSame($lazySites, substr_count($src, 'HoleCoverage::coverageLazy('),
                $class . ': exactly the named helper sites, no more, no less');
        }
        $own = (string)file_get_contents((new \ReflectionClass(HoleCoverage::class))->getFileName());
        $this->assertSame(1, substr_count($own, 'self::coverage($cluster)'),
            'HoleCoverage dispatches the walker from exactly one seam (compute)');
    }

    /** @param list<string> $functions @return list<Block> */
    private function blocks(array $functions): array
    {
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = [];
        foreach ($functions as $i => $code) {
            $stmts     = $parser->parseCode('<?php ' . $code);
            $extracted = $extractor->extract("test{$i}.php", $stmts);
            $this->assertNotEmpty($extracted);
            // Block ids are assigned by PreprocessStage in the real pipeline;
            // stamp deterministic stand-ins so id-keyed logic is testable.
            $extracted[0]->id = 'BLK' . $i;
            $blocks[] = $extracted[0];
        }
        return $blocks;
    }
}
