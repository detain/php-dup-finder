<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PhpParser\Node\Stmt\Nop;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\PlacementAdvisor;
use Phpdup\Refactor\WindowApplyRefusal;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * once-S21c (once-043 leg c) — sentence-level count grammar for the
 * Refactor surfaces riding the Util\CountPhrase seam.
 *
 * PlacementAdvisor arms that consume the seam are pinned on both sides
 * (singular at one, plural above); the two HELD sites are pinned too, so
 * a half-move cannot pass unnoticed: the optional-segment arm is
 * byte-locked into tests/Golden/optional-near-dups.json (retires with the
 * golden re-pin window), and the S47 family base keeps its frozen
 * 'member(s)' template (ApplyRefusalFamilyBeltTest is the n=2 evidence;
 * the n=1 side is pinned here). Zero arms are the byte-controls.
 */
final class RefactorCountGrammarTest extends TestCase
{
    protected function tearDown(): void
    {
        PlacementAdvisor::armAdoptionProbe(null);
    }

    // ---- PlacementAdvisor: seam-consumed arms, both sides -----------------

    public function testZeroHoleArmStaysTheTerseMoveByteControl(): void
    {
        $advice = (new PlacementAdvisor([]))->advise($this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        ));

        $this->assertSame('move', $advice['shape']);
        $this->assertStringContainsString('No holes: the members are text-equivalent', $advice['rationale']);
    }

    public function testParameterizedArmSingularizesAtOne(): void
    {
        $cluster = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $cluster->holes[] = new Hole('__P0', 'identifier', ['$u', '$v']);

        $advice = (new PlacementAdvisor([]))->advise($cluster);

        $this->assertStringContainsString(
            '1 hole over identifiers/names — an ordinary parameterized extraction.',
            $advice['rationale'],
        );
        $this->assertStringNotContainsString('hole(s)', $advice['rationale']);
    }

    public function testParameterizedArmPluralizesAboveOne(): void
    {
        $cluster = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $cluster->holes[] = new Hole('__P0', 'identifier', ['$u', '$v']);
        $cluster->holes[] = new Hole('__P1', 'identifier', ['$w', '$w']);

        $advice = (new PlacementAdvisor([]))->advise($cluster);

        $this->assertStringContainsString(
            '2 holes over identifiers/names — an ordinary parameterized extraction.',
            $advice['rationale'],
        );
    }

    public function testLiteralArmSingularizesAtOne(): void
    {
        $cluster = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $cluster->holes[] = new Hole('__P0', 'literal', ['7', '7']);

        $advice = (new PlacementAdvisor([]))->advise($cluster);

        $this->assertStringContainsString(
            'Every hole is a literal (1 distinct observed value) —',
            $advice['rationale'],
        );
    }

    public function testLiteralArmKeepsTheGoldenPluralBytes(): void
    {
        $cluster = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $cluster->holes[] = new Hole('__P0', 'literal', ['10', '20']);
        $cluster->holes[] = new Hole('__P1', 'literal', ["'a'", "'b'", "'a'"]);
        $cluster->holes[] = new Hole('__P2', 'literal', ['3', '4', '5']);

        $advice = (new PlacementAdvisor([]))->advise($cluster);

        // Same construction the golden rationale carries verbatim
        // (sql-exact/notify-exact embed distinct-value counts > 1).
        $this->assertStringContainsString(
            'Every hole is a literal (7 distinct observed values) —',
            $advice['rationale'],
        );
    }

    public function testSubtreeArmSingularizesAtOne(): void
    {
        $cluster = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $cluster->holes[] = new Hole('__P0', 'subtree', ['if ($s > 1)', 'for (;;)']);

        $advice = (new PlacementAdvisor([]))->advise($cluster);

        $this->assertStringContainsString('1 of 1 hole replace whole subtrees —', $advice['rationale']);
    }

    public function testSubtreeArmKeepsPluralBytesAboveOne(): void
    {
        $cluster = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $cluster->holes[] = new Hole('__P0', 'subtree', ['if ($s > 1)', 'for (;;)']);
        $cluster->holes[] = new Hole('__P1', 'subtree', ['while ($j) {', 'do {']);
        $cluster->holes[] = new Hole('__P2', 'identifier', ['$u', '$v']);

        $advice = (new PlacementAdvisor([]))->advise($cluster);

        $this->assertStringContainsString('2 of 3 holes replace whole subtrees —', $advice['rationale']);
    }

    // ---- HELD sites: bytes-locked both ways (guard against half-moves) ----

    public function testOptionalArmHoldsItsGoldenPinnedBytesAndSingularBreach(): void
    {
        $one  = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $one->holes[] = new Hole('__P0', 'optional_block', ['<absent>', '$m->flush();']);
        $many = $this->cluster(
            $this->member('/r/src/A.php', 'Acme\\X', 'Alpha'),
            $this->member('/r/src/B.php', 'Acme\\X', 'Beta'),
        );
        $many->holes[] = new Hole('__P0', 'optional_block', ['<absent>', '$m->flush();']);
        $many->holes[] = new Hole('__P1', 'optional_block', ['<absent>', 'x();']);

        // HELD on purpose on both sides: the n=2 bytes are literally welded
        // into tests/Golden/optional-near-dups.json ('2 optional segment(s)
        // differ in presence...'), and the seam cannot re-emit that shape.
        // The arm retires with the golden re-pin window (once-S77 chain),
        // never silently — this pin is the tripwire for a half-move.
        $this->assertStringContainsString(
            '1 optional segment(s) differ in presence, not content — one function with defaulted parameters covers the family.',
            (new PlacementAdvisor([]))->advise($one)['rationale'],
        );
        $this->assertStringContainsString(
            '2 optional segment(s) differ in presence, not content — one function with defaulted parameters covers the family.',
            (new PlacementAdvisor([]))->advise($many)['rationale'],
        );
    }

    public function testFamilyBaseHoldsMemberSuffixOnBothSides(): void
    {
        $one  = new Cluster('C-g1', [
            $this->kindBlock('window', 'm1'),
            $this->kindBlock('function', 'helper'),
        ], 1.0, false);
        $many = new Cluster('C-g1', [
            $this->kindBlock('window', 'm1'),
            $this->kindBlock('window', 'm2'),
            $this->kindBlock('function', 'helper'),
        ], 1.0, false);

        // HELD site: the S47 fold shipped byte-for-byte and 433c2f1 froze
        // the refusal grammar; ApplyRefusalFamilyBeltTest pins the n=2
        // side, this pins the n=1 side — both stay '(s)' until the
        // family's template moves together with every consumer pin.
        $this->assertStringContainsString(
            'refused cluster C-g1, which carries 1 window-kind member(s).',
            WindowApplyRefusal::forCluster($one, 'Grammar')->getMessage(),
        );
        $this->assertStringContainsString(
            'refused cluster C-g1, which carries 2 window-kind member(s).',
            WindowApplyRefusal::forCluster($many, 'Grammar')->getMessage(),
        );
    }

    // ---- harness (mirrors PlacementAdvisorTest) ---------------------------

    private function cluster(Block ...$members): Cluster
    {
        return new Cluster('T', $members, 0.9, false);
    }

    private function member(string $file, string $namespace, string $class): Block
    {
        return new Block($file, new LineRange(1, 3), 'method', $namespace, $class, 'run', new Nop());
    }

    private function kindBlock(string $kind, string $name): Block
    {
        return new Block('x.php', new LineRange(3, 9), $kind, null, null, $name, new Nop());
    }
}
