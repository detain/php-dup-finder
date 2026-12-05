<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PhpParser\Node;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Cli\Config;
use Phpdup\Extraction\Block;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ReportStage;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-S62 (php-dup-finder-once-131): the artifact-sink announcers and the
 * scope-demote line interpolate argv-derived bytes into writeln() lines.
 * Both must funnel through the Markup::escape choke exactly once: the
 * printed line shows the ORIGINAL path bytes, never a swallowed tag and
 * never a double-escape residue.
 */
final class ReportStageAnnounceEscapeTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-s62-announce-' . uniqid();
        mkdir($this->tmp . '/cache', 0o775, true);
        mkdir($this->tmp . '/sinks', 0o775, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmp);
        }
    }

    /**
     * The json sink announcer carries the raw --json argv target. With a
     * bracket-bearing target the pre-S62 shape let Symfony consume the
     * `<info>` pair as markup; the choke renders the bytes literally.
     */
    public function testJsonSinkAnnouncePrintsBracketedTargetOnce(): void
    {
        $target = $this->tmp . '/sinks/out<error>x.json';
        $expected = 'phpdup json report → ' . $target;

        foreach ([true, false] as $decorated) {
            $posture = $decorated ? 'decorated' : 'plain';
            $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);

            $this->runStage([$this->cleanCluster()], scope: 'all', jsonFile: $target, output: $out);

            $lines = array_values(array_filter(
                explode("\n", str_replace("\r", '', $out->fetch())),
                static fn(string $line): bool => str_contains($line, 'json report'),
            ));
            $this->assertCount(1, $lines, "announce renders exactly once ($posture)");
            // The INTENDED <info>phpdup</info> prefix is styled ANSI in the
            // decorated posture; the target's escaped markup must render as
            // literal bytes in BOTH postures — compare the visible text.
            $visible = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $lines[0]);
            $this->assertSame($expected, $visible, "target bytes round-trip the formatter ($posture)");
            $this->assertStringNotContainsString('&lt;', $lines[0], "no entities residue class ($posture)");
            $this->assertStringNotContainsString('\\<', $lines[0], "no un-restored escape residue ($posture)");
        }
    }

    /**
     * The demote line interpolates $config->scope. A repo label containing
     * markup is legal on disk (the scope-miss pin proves the same byte
     * class on the hint line); the demote sink must print it literally.
     */
    public function testDemoteLinePrintsBracketedScopeOnce(): void
    {
        $scope = 'repo<x>name';
        // once-S21b: the seam renders the head noun singular ('cluster',
        // never 'cluster(s)'); the line-arm count stays fixture-agnostic.
        $expectedBits = 'phpdup: --scope=' . $scope . ' demoted 1 vendored-duplicate cluster,';

        foreach ([true, false] as $decorated) {
            $posture = $decorated ? 'decorated' : 'plain';
            $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);

            $report = $this->runStage($this->vendoredCorpus($scope), scope: $scope, jsonFile: null, output: $out);

            self::assertNotNull($report->vendoredDuplicates, "demote fired under the armed scope ($posture)");
            // The section header in the report body also says 'demoted' —
            // the announcer line is the one carrying the scope token.
            $lines = array_values(array_filter(
                explode("\n", str_replace("\r", '', $out->fetch())),
                static fn(string $line): bool => str_contains($line, 'vendored-duplicate cluster'),
            ));
            $this->assertCount(1, $lines, "demote line renders exactly once ($posture)");
            $this->assertStringStartsWith($expectedBits, $lines[0], "scope bytes ride the line literally ($posture)");
            $this->assertStringNotContainsString('&lt;', $lines[0], "no entities residue class ($posture)");
        }
    }

    /**
     * Fresh objects per run — rank mutates in place, and the two postures
     * must not share a consumed-tag accident.
     *
     * @param list<Cluster> $clusters
     */
    private function runStage(array $clusters, string $scope, ?string $jsonFile, OutputInterface $output): Report
    {
        $root = $scope === 'all' ? $this->tmp . '/sinks' : $this->tmp . '/' . $scope;
        $config = new Config(
            paths:            [$root],
            exclude:          [],
            cacheDir:         $this->tmp . '/cache',
            minClusterImpact: 0,
            scope:            $scope,
            jsonReportFile:   $jsonFile,
        );
        $state = new PipelineState($config);
        $state->clusters = $clusters;
        $state->files    = ['x.php'];
        $state->blocks   = $clusters[0]->members;

        (new ReportStage(limit: 50, showStats: false))->run($state, $output);

        self::assertNotNull($state->report);
        return $state->report;
    }

    private function cleanCluster(): Cluster
    {
        return new Cluster('CLEAN', [
            $this->member($this->tmp . '/sinks/P1.php'),
            $this->member($this->tmp . '/sinks/P2.php'),
        ], 0.9, false);
    }

    /**
     * Vendored↔vendored pair under the bracketed repo root (the shape
     * ReportStageVendoredTest's corpus demotes): both members sit in a
     * vendor/ path so the section arms and the demote line fires.
     *
     * @return list<Cluster>
     */
    private function vendoredCorpus(string $rootName): array
    {
        $base = $this->tmp . '/' . $rootName;

        return [
            new Cluster('VEND', [
                $this->member($base . '/vendor/acme/pkg/A.php'),
                $this->member($base . '/vendor/acme/pkg/B.php'),
            ], 0.95, false),
            new Cluster('CLEAN', [
                $this->member($base . '/src/P1.php'),
                $this->member($base . '/src/P2.php'),
            ], 0.9, false),
        ];
    }

    private function member(string $file): Block
    {
        return new Block(
            file:      $file,
            range:     new LineRange(1, 12),
            kind:      'method',
            namespace: 'Ns',
            class:     null,
            name:      'm',
            ast:       new Node\Stmt\Nop(),
        );
    }
}
