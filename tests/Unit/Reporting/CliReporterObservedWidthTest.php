<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\Hole;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\Report;
use SugarCraft\Core\Util\Width;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-S61 (once-130): the OBSERVED summariser truncates in display cells
 * through SugarCraft's Width — the single width oracle the TUI already
 * consumes via ViewState::displayWidth — instead of codepoint math. Wide
 * (CJK), zero-width (combining-mark) and mixed classes all fit the
 * announced budgets; ASCII keeps byte-exact legacy behaviour.
 */
final class CliReporterObservedWidthTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string)sys_get_temp_dir() . '/phpdup-observed-width-' . uniqid('', true);
        mkdir($this->tmp, 0o775, true);
        CliReporter::setWidthProbe(static fn(): int => 400);
    }

    protected function tearDown(): void
    {
        CliReporter::setWidthProbe(null);
        foreach (glob($this->tmp . '/*') ?: [] as $f) {
            @unlink((string)$f);
        }
        @rmdir($this->tmp);
    }

    public function testWideClassFitsCellBudgets(): void
    {
        $cjk = str_repeat('漢', 45); // 45 codepoints, 90 display cells
        $out = $this->summarize([$cjk]);

        // Pre-fix the mb path called this 40 "chars" and painted 77 cells;
        // the Width oracle cuts at 18 whole clusters (36 cells) plus '...'.
        $this->assertSame(str_repeat('漢', 18) . '...', $out);
        $this->assertLessThanOrEqual(40, Width::string($out), 'per-value gate measures cells');
        $this->assertLessThanOrEqual(60, Width::string($out), 'total gate measures cells');
    }

    public function testZeroWidthClassPassesUntruncated(): void
    {
        // 61 codepoints, 1 display cell: the old codepoint gate saw length
        // 61 and severed the combining marks at 37; the cell oracle sees one
        // cell and keeps the run whole.
        $combining = 'a' . str_repeat("\u{0301}", 60);
        $this->assertSame($combining, $this->summarize([$combining]));
    }

    public function testMixedClassNeverStrandsACluster(): void
    {
        // base+mark / wide / ascii segments: 4 cells each, cut lands on a
        // cluster boundary so no combining mark is orphaned before the dots.
        $mixed = str_repeat("e\u{0301}漢x", 40);
        $out   = $this->summarize([$mixed]);

        $this->assertLessThanOrEqual(40, Width::string($out));
        $this->assertStringEndsWith('...', $out);
        $head = substr($out, 0, -3);
        $this->assertTrue(str_starts_with($mixed, $head), 'cut lands on a cluster boundary — never mid-base-sequence');
    }

    public function testTotalGateCutsJoinedWideRunAtTheEllipsisBoundary(): void
    {
        $values = [];
        for ($i = 0; $i < 6; $i++) {
            $values[] = str_repeat('漢', 5) . (string)$i; // 11 cells each, under the per-value gate
        }
        $out = $this->summarize($values);

        $this->assertStringEndsWith('…', $out, 'joined run exceeds the 60-cell total and is cut');
        $this->assertLessThanOrEqual(60, Width::string($out));
    }

    public function testAsciiClassKeepsByteExactLegacyBehaviour(): void
    {
        $this->assertSame(str_repeat('x', 37) . '...', $this->summarize([str_repeat('x', 45)]));

        $joined = $this->summarize([str_repeat('y', 15), str_repeat('z', 15), str_repeat('w', 15)]);
        $this->assertSame(str_repeat('y', 15) . ', ' . str_repeat('z', 15) . ', ' . str_repeat('w', 15), $joined);
    }

    public function testHundredRowTableKeepsEveryObservedCellInsideItsBudget(): void
    {
        $cluster = $this->pairCluster();
        for ($i = 0; $i < 100; $i++) {
            $hole                = new Hole('__P' . $i, 'subtree', [str_repeat('漢', 44) . $i]);
            $hole->suggestedName = 'p' . $i;
            $cluster->holes[]    = $hole;
        }

        $rendered = $this->render($cluster, 1.0);
        $rows     = array_values(array_filter(explode("\n", $rendered), static fn(string $l): bool => str_contains($l, '漢')));
        $this->assertCount(100, $rows, 'every planted hole paints a table row');

        foreach ($rows as $row) {
            $cells = array_map('trim', explode('│', $row));
            $observed = (string)array_slice($cells, -2, 1)[0]; // last cell before the closing border
            $this->assertNotSame('', $observed);
            // Pre-fix each of these cells painted 77 cells against a budget
            // of 60; the Width oracle keeps every one of the 100 inside.
            $this->assertLessThanOrEqual(60, Width::string($observed), "OBSERVED cell for {$cells[1]} leaks its budget");
        }
    }

    public function testMbTruncationMathIsGoneFromTheReporter(): void
    {
        $src = (string)file_get_contents((new \ReflectionClass(CliReporter::class))->getFileName());
        $this->assertSame(
            0,
            preg_match('/\bmb_(strlen|substr)\b/', $this->codeOnly($src)),
            'Width is the single truncation oracle in CliReporter — no codepoint math may survive',
        );
    }

    /** @param list<string> $values */
    private function summarize(array $values, int $maxLen = 60): string
    {
        $method = new \ReflectionMethod(CliReporter::class, 'summarizeObserved');
        $method->setAccessible(true);

        return (string)$method->invoke(new CliReporter(), $values, $maxLen, 'subtree', false);
    }

    private function render(Cluster $cluster, float $maxHoleCoverage): string
    {
        $config = new Config(paths: [$this->tmp], exclude: [], maxHoleCoverage: $maxHoleCoverage);
        $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);
        (new CliReporter())->render($this->report($cluster, $config), $out);
        return $out->fetch();
    }

    private function report(Cluster $cluster, Config $config): Report
    {
        $cluster->signature = 'function extracted($v): mixed';
        $cluster->impact    = 2;

        return new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: $config,
        );
    }

    private function pairCluster(): Cluster
    {
        $blocks = [];
        foreach (['if ($s > 1) { send($u); }', 'if ($s > 2) { send($v); }'] as $i => $code) {
            $file  = $this->tmp . "/m{$i}.php";
            file_put_contents($file, "<?php\n" . $code . "\n");
            $stmts     = (new AstParser())->parseCode((string)file_get_contents($file));
            $extracted = (new BlockExtractor(minSize: 1))->extract($file, $stmts);
            $this->assertNotEmpty($extracted);
            $block       = $extracted[0];
            $block->id   = "BLK{$i}";
            $block->name = 'm' . $i;
            $blocks[]    = $block;
        }
        $cluster        = new Cluster('PAIR', $blocks, 0.9, false);
        $cluster->pairs = [[
            'blockA' => 'BLK0', 'blockB' => 'BLK1', 'matchTier' => 'jaccard', 'matchScore' => 0.9,
        ]];
        (new AntiUnifier())->unify($cluster);

        return $cluster;
    }

    /** Concatenate every non-comment token — prose may name the corpse, code may not wear it. */
    private function codeOnly(string $src): string
    {
        $code = '';
        foreach (token_get_all($src) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }
        return $code;
    }
}
