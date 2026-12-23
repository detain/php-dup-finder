<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\Hole;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\ClusterScope;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-S21a (php-dup-finder-once-043, leg a): every headline count phrase
 * in CliReporter routes through the CountPhrase seam. Each venue carries
 * two arms: the singular case the old inline grammar got wrong ('1 files'
 * was the violation family), and a plural/zero control proving the swept
 * sites render the SAME bytes they produced before the sweep.
 */
final class CliReporterCountGrammarTest extends TestCase
{
    private function block(string $file, int $line = 1): Block
    {
        return new Block($file, new LineRange($line, $line), 'method', null, null, 'm', new Nop());
    }

    /** @param list<Block> $members */
    private function cluster(string $id, array $members, int $impact = 1): Cluster
    {
        $c = new Cluster($id, $members, 0.9, false);
        $c->signature = 'function extracted($v): mixed';
        $c->impact = $impact;
        foreach ($members as $i => $b) {
            $b->id = $id . '_' . $i;
        }
        return $c;
    }

    /** @param list<Cluster> $clusters */
    private function render(
        array $clusters,
        int $files,
        int $blocks,
        ?string $verbosity = CliReporter::VERBOSITY_CLUSTERS,
        bool $decorated = false,
        ?array $rollups = null,
        ?array $vendored = null,
        ?array $scopeCounts = null,
        array $baselineAppendix = [],
        ?int $skippedFiles = null,
        int $parseErrors = 0,
        array $scanNotes = [],
    ): string {
        $out = new BufferedOutput(
            OutputInterface::VERBOSITY_NORMAL,
            $decorated,
        );
        $reporter = $verbosity === null
            ? new CliReporter()
            : new CliReporter($verbosity);
        $reporter->render(new Report(
            files: $files,
            blocks: $blocks,
            parseErrors: $parseErrors,
            clusters: $clusters,
            config: Config::defaults(['/tmp']),
            skippedFiles: $skippedFiles,
            baselineAppendix: $baselineAppendix,
            vendoredDuplicates: $vendored,
            rollups: $rollups,
            scopeCounts: $scopeCounts,
            scanNotes: $scanNotes,
        ), $out);
        return $out->fetch();
    }

    /** One member, one line — a cluster whose duplicated total is 1. */
    private function singleCluster(): Cluster
    {
        return $this->cluster('S1', [$this->block('/x/a.php')], 3);
    }

    // ── banner + trailer (V1/V3) ───────────────────────────────────────

    public function testBannerSingularizesEveryCountedNoun(): void
    {
        $text = $this->render([$this->singleCluster()], files: 1, blocks: 1, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY);
        self::assertStringContainsString('1 file · 1 block · 1 cluster · 1 duplicated line · 3 total impact', $text);
    }

    public function testTrailerSingularizesAndKeepsImpactMassNoun(): void
    {
        $text = $this->render([$this->singleCluster()], files: 1, blocks: 1, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY);
        self::assertStringContainsString('summary  1 cluster · 1 duplicated line · 3 total impact', $text);
    }

    public function testBannerPluralControlIsByteIdenticalToPreSweep(): void
    {
        // /dev/shm/s21a/before-report.txt V1n captured pre-sweep:
        // '2 files · 2 blocks · 2 clusters · 4 duplicated lines · 0 total impact'
        $text = $this->render(
            [$this->cluster('C0', [$this->block('/x/a.php'), $this->block('/x/a.php', 2)], 0),
             $this->cluster('C1', [$this->block('/x/b.php'), $this->block('/x/b.php', 2)], 0)],
            files: 2,
            blocks: 2,
            verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY,
        );
        self::assertStringContainsString('2 files · 2 blocks · 2 clusters · 4 duplicated lines · 0 total impact', $text);
        self::assertStringContainsString('summary  2 clusters · 4 duplicated lines · 0 total impact', $text);
    }

    public function testZeroCountsStayPluralInBannerAndTrailer(): void
    {
        // The empty-cluster path prints the clean verdict, not the trailer
        // summary (pre-sweep posture unchanged); the banner carries the
        // zeros and keeps every noun plural.
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY);
        self::assertStringContainsString('0 files · 0 blocks · 0 clusters · 0 duplicated lines · 0 total impact', $text);
    }

    // ── topline (V2) ───────────────────────────────────────────────────

    public function testToplineSingularizesClusterCount(): void
    {
        $text = $this->render([$this->singleCluster()], files: 1, blocks: 1);
        self::assertStringContainsString('1 cluster; showing top 1 (sorted by impact)', $text);
    }

    public function testToplinePluralControl(): void
    {
        $text = $this->render(
            [$this->cluster('C0', [$this->block('/x/a.php')]), $this->cluster('C1', [$this->block('/x/b.php')])],
            files: 2,
            blocks: 2,
        );
        self::assertStringContainsString('2 clusters; showing top 2', $text);
    }

    // ── uncomparable leg (V2b) ─────────────────────────────────────────

    public function testUncomparableDenominatorAgrees(): void
    {
        $text = $this->render([], files: 1, blocks: 0, skippedFiles: 1, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY);
        self::assertStringContainsString('but 1 of 1 file produced nothing comparable', $text);
    }

    public function testUncomparablePluralControl(): void
    {
        $text = $this->render([], files: 2, blocks: 0, skippedFiles: 1, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY);
        self::assertStringContainsString('but 1 of 2 files produced nothing comparable', $text);
    }

    // ── baseline appendix overflow (V3 files tail) ─────────────────────

    public function testAppendixFileOverflowSingularizes(): void
    {
        $rows = [[
            'finding_id' => 'F1',
            'status' => 'accepted',
            'source' => 'registry',
            'members' => 2,
            'impact' => 5,
            'files' => ['/x/a.php', '/x/b.php', '/x/c.php', '/x/d.php'],
        ]];
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, baselineAppendix: $rows);
        self::assertStringContainsString('/x/a.php, /x/b.php, /x/c.php (+1 file)', $text);
    }

    public function testAppendixFileOverflowPluralControl(): void
    {
        $rows = [[
            'finding_id' => 'F1',
            'status' => 'accepted',
            'source' => 'registry',
            'members' => 2,
            'impact' => 5,
            'files' => ['/x/a.php', '/x/b.php', '/x/c.php', '/x/d.php', '/x/e.php'],
        ]];
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, baselineAppendix: $rows);
        // Pre-sweep capture V3: '(/+2 files)' — byte-identical modulo path.
        self::assertStringContainsString('/x/a.php, /x/b.php, /x/c.php (+2 files)', $text);
    }

    // ── rollups (V4) ───────────────────────────────────────────────────

    private function rollups(int $n): array
    {
        return ['totals' => [
            'files' => $n,
            'comparable_lines' => $n,
            'declarations' => $n,
            'call_sites' => $n,
            'twin_file_pairs' => $n,
            'mirrored_directories' => $n,
        ]];
    }

    public function testRollupLineSingularizesAllSixNouns(): void
    {
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, rollups: $this->rollups(1));
        self::assertStringContainsString(
            'rollups  1 file · 1 comparable line · 1 declaration · 1 call site · 1 twin file pair · 1 mirrored dir',
            $text,
        );
    }

    public function testRollupLinePluralControl(): void
    {
        // Pre-sweep capture V4 (all-ones rendered '1 files · 1 comparable lines
        // ...'): n=2 reproduces every pre-sweep plural byte-for-byte.
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, rollups: $this->rollups(2));
        self::assertStringContainsString(
            'rollups  2 files · 2 comparable lines · 2 declarations · 2 call sites · 2 twin file pairs · 2 mirrored dirs',
            $text,
        );
    }

    public function testRollupLineZeroControl(): void
    {
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, rollups: $this->rollups(0));
        self::assertStringContainsString(
            'rollups  0 files · 0 comparable lines · 0 declarations · 0 call sites · 0 twin file pairs · 0 mirrored dirs',
            $text,
        );
    }

    // ── vendored trailer (V5) ──────────────────────────────────────────

    public function testVendoredTrailerSingularizes(): void
    {
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, vendored: [
            'clusters' => 1, 'lines' => 1, 'omitted' => 1, 'rows' => [],
        ]);
        self::assertStringContainsString('vendored  1 cluster · 1 line demoted to the vendored_duplicates section · 1 beyond the row cap', $text);
    }

    public function testVendoredTrailerPluralControl(): void
    {
        // Existing CliReporterVendoredTrailerTest pins reproduce exactly:
        self::assertStringContainsString(
            'vendored  2 clusters · 340 lines demoted to the vendored_duplicates section',
            $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, vendored: [
                'clusters' => 2, 'lines' => 340, 'omitted' => 0, 'rows' => [],
            ]),
        );
    }

    // ── scope-labels census (V6) ───────────────────────────────────────

    public function testScopeIdentitySingularizes(): void
    {
        $text = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, scopeCounts: [
            ClusterScope::LADDER_INTRA_FILE => 1,
            ClusterScope::LADDER_INTRA_PACKAGE => 0,
            ClusterScope::LADDER_CROSS_PACKAGE => 0,
            ClusterScope::LADDER_CROSS_REPO => 0,
        ]);
        self::assertStringContainsString('(of 1 reported cluster)', $text);
        // Bucket labels stay fixed columnar adjectives:
        self::assertStringContainsString('scope-labels  1 intra-file · 0 intra-package', $text);
    }

    public function testScopeIdentityZeroAndPluralControls(): void
    {
        $zero = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, scopeCounts: [
            ClusterScope::LADDER_INTRA_FILE => 0,
            ClusterScope::LADDER_INTRA_PACKAGE => 0,
            ClusterScope::LADDER_CROSS_PACKAGE => 0,
            ClusterScope::LADDER_CROSS_REPO => 0,
        ]);
        self::assertStringContainsString('(of 0 reported clusters)', $zero);

        $plural = $this->render([], files: 0, blocks: 0, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY, scopeCounts: [
            ClusterScope::LADDER_INTRA_FILE => 1,
            ClusterScope::LADDER_INTRA_PACKAGE => 1,
            ClusterScope::LADDER_CROSS_PACKAGE => 0,
            ClusterScope::LADDER_CROSS_REPO => 0,
        ]);
        self::assertStringContainsString('(of 2 reported clusters)', $plural);
    }

    // ── structural-gap hole note (V7) ──────────────────────────────────

    public function testHoleNoteSingularizes(): void
    {
        $cluster = $this->singleCluster();
        $cluster->holes[] = new Hole('__P1', 'subtree', ['', "'kept'"], true);
        $text = $this->render([$cluster], files: 1, blocks: 1, verbosity: null);
        self::assertStringContainsString(
            '1 hole had members with no node at the hole path — shown as (gap); the signature rests on partial evidence.',
            $text,
        );
    }

    public function testHoleNotePluralControl(): void
    {
        $cluster = $this->singleCluster();
        $cluster->holes[] = new Hole('__P1', 'subtree', ['', "'kept'"], true);
        $cluster->holes[] = new Hole('__P2', 'optional_block', ["'k();'", Hole::MISSING], true);
        $text = $this->render([$cluster], files: 1, blocks: 1, verbosity: null);
        // Pre-sweep capture V7 plural form byte-identical at n>=2:
        self::assertStringContainsString('2 holes had members with no node at the hole path', $text);
    }

    // ── decorated output rides the announcers untouched (Markup law) ───

    public function testDecoratedArmsPreservePhrasesAndMarkupChoke(): void
    {
        $text = $this->render([$this->singleCluster()], files: 1, blocks: 1, verbosity: CliReporter::VERBOSITY_CLUSTERS, decorated: true);
        self::assertStringContainsString('1 file · 1 block · 1 cluster · 1 duplicated line', $text);
        self::assertStringContainsString('1 cluster; showing top 1', $text);
        self::assertStringContainsString("\033[", $text, 'decorated arm really renders SGR codes');
        self::assertStringNotContainsString('<info>', $text, 'Markup tags never leak into styled output');
    }

    // ── scan-note census (E-03, once-067) ──────────────────────────────

    /**
     * E-03 (once-067): the console census of the scan-note channel routes
     * its count phrase through the seam — "1 scan note", never the lazy
     * "1 scan note(s)" family the plan text's shorthand might tempt.
     */
    public function testScanNoteCensusSingularizes(): void
    {
        $text = $this->render(
            [], files: 1, blocks: 1,
            verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY,
            scanNotes: ['skipped unreadable path /x (permission denied)'],
        );
        self::assertStringContainsString('1 scan note — pass --json to read them', $text);
        self::assertStringNotContainsString('1 scan notes', $text);
    }

    public function testScanNoteCensusPluralControl(): void
    {
        $text = $this->render(
            [], files: 1, blocks: 1,
            verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY,
            scanNotes: ['note one', 'note two', 'note three'],
        );
        self::assertStringContainsString('3 scan notes — pass --json to read them', $text);
    }

    /**
     * S87 conditional-only posture: an empty channel prints no census
     * line at all — the zero case stays silent (the count never reaches
     * the phrase, so the zero-stays-plural law does not apply here).
     */
    public function testEmptyScanNoteChannelPrintsNoCensus(): void
    {
        $text = $this->render([], files: 1, blocks: 1, verbosity: CliReporter::VERBOSITY_SUMMARY_ONLY);
        self::assertStringNotContainsString('scan note', $text, 'a run with no notes says nothing about notes');
    }

    // ── source-shape guard: retired formats gone, seam wired ───────────

    public function testReporterSourceCarriesNoRetiredInlineGrammars(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/src/Reporting/CliReporter.php');
        foreach ([
            '%d files · %d blocks',
            '%d of %d files',
            '%d cluster(s); showing',
            'summary  %d clusters',
            '(+%d files)',
            '%d files · %d comparable lines',
            '%d clusters · %d lines demoted',
            '(of %d reported clusters)',
            '%d hole(s) had members',
            // E-03 extends the law to its own venue: the census prose in the
            // plan reads "N scan note(s)" — the lazy -(s) spelling is the
            // retired family, the seam is the one legal composer.
            '%d scan note(s)',
        ] as $retired) {
            self::assertStringNotContainsString(
                $retired,
                $src,
                "once-S21a retired the inline format '{$retired}'",
            );
        }
        self::assertSame(
            // E-03 (once-067) adds the census seam call — the tenth venue.
            22,
            substr_count($src, 'CountPhrase::'),
            '19 swept seam calls (the nine venues) + the two legacy files() announcers + the E-03 census',
        );
    }
}
