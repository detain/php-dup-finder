<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Reporting\GraphvizReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\ControlText;
use Phpdup\Util\LineRange;

/**
 * output-S28: per-format split of the former GraphReportersTest (php-dup-finder-output-032).
 * Methods moved verbatim; the DOT pins formerly shared this file with the PlantUML ones.
 */
final class GraphvizReporterTest extends TestCase
{
    public function testGraphvizEmitsValidDigraph(): void
    {
        // output-S56b: synthetic 2-member carrier for the retired sql
        // fixture — the edge regex needs at least one file→cluster arc,
        // which a two-member cluster guarantees.
        $report = $this->syntheticReport('G1', ['/scan/alpha.php', '/scan/beta.php']);
        $dot = (new GraphvizReporter())->build($report);

        $this->assertStringStartsWith('digraph phpdup {', $dot);
        $this->assertStringEndsWith("}\n", $dot);
        $this->assertMatchesRegularExpression('/^\s*n_[a-f0-9]{12} -> n_[a-f0-9]{12};/m', $dot);
    }

    public function testGraphvizEmptyReportProducesValidEmptyGraph(): void
    {
        $dot = (new GraphvizReporter())->build(
            new Report(0, 0, 0, [], Config::defaults([])),
        );
        $this->assertStringStartsWith('digraph phpdup {', $dot);
        $this->assertStringEndsWith("}\n", $dot);
    }

    // ── output-047/052: escaping arms for quoted-label formats ──────────────

    public function testDotLabelRoundTripsAdversarialBasename(): void
    {
        $evilFile  = '/scan/x/a"b' . "\n" . 'c.php';
        $report    = $this->syntheticReport('DOT', [$evilFile, '/scan/y/ok.php']);
        $dot       = (new GraphvizReporter())->build($report);

        // The basename reaches the wire ONLY as a DOT-escaped sequence —
        // never a raw LF that could split the quoted label.
        $this->assertStringContainsString('label="a\\"b\\nc.php"', $dot);

        // Every emitted label is one physical line with no raw control byte.
        preg_match_all('/label="((?:\\\\.|[^"\\\\])*?)"/', $dot, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $label) {
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0b-\x1f\x7f]/', $label);
        }

        // Round-trip: DOT's own unescaping recovers the original basename.
        $adversarial = (static function (array $labels): string {
            foreach ($labels as $l) {
                if (str_contains($l, '\\nc.php')) {
                    return $l;
                }
            }
            return '';
        })($m[1]);
        $this->assertNotSame('', $adversarial, 'the adversarial basename must appear as a label');
        $unescaped = preg_replace_callback(
            '/\\\\(.)/',
            static fn(array $c): string => match ($c[1]) { 'n' => "\n", 'r' => "\r", 't' => "\t", default => $c[1] },
            $adversarial,
        );
        $this->assertSame(basename($evilFile), $unescaped);
    }

    public function testDotSubstitutesUnescapableBytes(): void
    {
        $report = $this->syntheticReport('DOTNUL', ["/s/a\x00b\x1bc.php", '/s/ok.php']);
        $dot    = (new GraphvizReporter())->build($report);
        $this->assertStringNotContainsString("\x00", $dot);
        $this->assertStringNotContainsString("\x1b", $dot);
        $this->assertStringContainsString(ControlText::SUBSTITUTE, $dot);
    }

    /** @param list<string> $files */
    private function syntheticReport(string $id, array $files): Report
    {
        $members = [];
        foreach ($files as $f) {
            $stmts    = (new AstParser())->parseCode('<?php $x;');
            $members[] = new Block(
                file: $f,
                range: new LineRange(1, 1),
                kind: 'method',
                namespace: null, class: null, name: null,
                ast: $stmts[0],
            );
        }
        $cluster = new Cluster($id, $members, 1.0, false);
        return new Report(
            files: count($files), blocks: count($files), parseErrors: 0,
            clusters: [$cluster], config: Config::defaults([]),
        );
    }
}
