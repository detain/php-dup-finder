<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;
use Phpdup\Testing\BenchmarkResultsRenderer;

final class BenchmarkResultsRendererTest extends TestCase
{
    public function testRenderRunMarkdownEmitsHeaderAndTableHeader(): void
    {
        $rows = [[
            'corpus'   => 'sample',
            'files'    => 5,
            'tool'     => 'phpdup',
            'wall_s'   => 1.23,
            'peak_mb'  => 64.0,
            'clusters' => 7,
            'extra'    => ['impact' => 219, 'top_tags' => 'sql-builder/crud-handler'],
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('# Comparative benchmark', $md);
        self::assertStringContainsString('## Corpus: `sample`', $md);
        self::assertStringContainsString('| Tool | Error | Wall (s) | Peak RSS (MB) | Clusters | Notes |', $md);
        // Ok rows carry '—' in the Error column (once-S11).
        self::assertStringContainsString('| phpdup | — | 1.23 | 64.0 | 7 |', $md);
        self::assertStringContainsString('impact=219', $md);
        self::assertStringContainsString('5 PHP files', $md);
    }

    public function testNullValuesRenderAsEmDash(): void
    {
        $rows = [[
            'corpus'   => 'corpus-x',
            'files'    => null,
            'tool'     => 'phpcpd',
            'wall_s'   => null,
            'peak_mb'  => null,
            'clusters' => null,
            'extra'    => [],
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('| phpcpd | — | — | — | — | — |', $md);
        // Header without files-count parenthetical.
        self::assertStringNotContainsString('(0 PHP files)', $md);
    }

    public function testArrayValuedExtrasAreSkippedFromNotes(): void
    {
        $rows = [[
            'corpus'   => 'c',
            'files'    => 1,
            'tool'     => 't',
            'wall_s'   => 0.1,
            'peak_mb'  => 1.0,
            'clusters' => 0,
            'extra'    => ['members' => [[['file' => 'a.php', 'start' => 1, 'end' => 2]]], 'note' => 'ok'],
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('note=ok', $md);
        self::assertStringNotContainsString('members=', $md);
    }

    public function testEmptyRowsRendersFallbackBody(): void
    {
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown([]);
        self::assertStringContainsString('# Comparative benchmark', $md);
        self::assertStringContainsString('_(no results)_', $md);
    }

    public function testDetectionRateMarkdownTableShape(): void
    {
        $scores = [[
            'tool'         => 'phpdup',
            'precision'    => 1.0,
            'recall'       => 0.75,
            'f1'           => 0.857,
            'tp'           => 3,
            'fp'           => 0,
            'fn'           => 1,
            'reported'     => 3,
            'ground_truth' => 4,
        ]];
        $md = (new BenchmarkResultsRenderer())->renderDetectionRateMarkdown($scores);
        self::assertStringContainsString('# Detection-rate scoring', $md);
        self::assertStringContainsString('| Tool | Precision | Recall | F1 | TP | FP | FN |', $md);
        self::assertStringContainsString('| phpdup | 1.00 | 0.75 |', $md);
    }

    public function testDetectionRateEmptyShowsExplanatoryFallback(): void
    {
        $md = (new BenchmarkResultsRenderer())->renderDetectionRateMarkdown([]);
        self::assertStringContainsString('# Detection-rate scoring', $md);
        self::assertStringContainsString('(no scores;', $md);
    }

    public function testDetectionRateHeaderAttributesTheRealPlanterAndTheLiveRule(): void
    {
        // once-S48 (php-dup-finder-once-115): provenance tells the truth.
        // The corpus is planted by the bench/corpora.php planter, and
        // scoring is the family-granular containment-aware rule — the
        // retired FuzzCorpusGenerator attribution and the member-set
        // Jaccard framing (which score() does not consult) must never
        // creep back into the rendered header.
        $md = (new BenchmarkResultsRenderer())->renderDetectionRateMarkdown([]);
        self::assertStringContainsString('planted by the `bench/corpora.php` planter', $md);
        self::assertStringContainsString('family-granular and containment-aware', $md);
        self::assertStringContainsString('one-to-one within ±2 lines', $md);
        self::assertStringNotContainsString('FuzzCorpusGenerator', $md);
        self::assertStringNotContainsString('Jaccard', $md);
    }

    public function testRunMarkdownGroupsRowsByCorpus(): void
    {
        $rows = [
            ['corpus' => 'A', 'files' => 1, 'tool' => 'phpdup', 'wall_s' => 0.1, 'peak_mb' => 1.0, 'clusters' => 1, 'extra' => []],
            ['corpus' => 'B', 'files' => 2, 'tool' => 'phpdup', 'wall_s' => 0.2, 'peak_mb' => 2.0, 'clusters' => 2, 'extra' => []],
            ['corpus' => 'A', 'files' => 1, 'tool' => 'phpcpd', 'wall_s' => 0.3, 'peak_mb' => 3.0, 'clusters' => 0, 'extra' => []],
        ];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        // Two corpus headers, in input order.
        $aPos = strpos($md, '## Corpus: `A`');
        $bPos = strpos($md, '## Corpus: `B`');
        self::assertNotFalse($aPos);
        self::assertNotFalse($bPos);
        self::assertLessThan($bPos, $aPos);
    }

    public function testPipeInToolNameAndNotesRendersEscapedAndColumnCountHolds(): void
    {
        $rows = [[
            'corpus'   => 'sample',
            'files'    => 5,
            'tool'     => 'php|dup',
            'wall_s'   => 1.23,
            'peak_mb'  => 64.0,
            'clusters' => 7,
            'extra'    => ['filter' => 'a|b'],
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('| php\\|dup | — | 1.23 | 64.0 | 7 | filter=a\\|b |', $md);
        $header = self::findRow($md, 'Tool');
        $data = self::findRow($md, 'php\\|dup');
        self::assertNotSame('', $data);
        self::assertSame(self::columnCount($header), self::columnCount($data));
    }

    public function testDetectionRatePipeInToolNameRendersEscapedAndColumnCountHolds(): void
    {
        $scores = [[
            'tool'         => 'php|cpd',
            'precision'    => 1.0,
            'recall'       => 0.5,
            'f1'           => 0.667,
            'tp'           => 2,
            'fp'           => 0,
            'fn'           => 2,
            'reported'     => 2,
            'ground_truth' => 4,
        ]];
        $md = (new BenchmarkResultsRenderer())->renderDetectionRateMarkdown($scores);
        self::assertStringContainsString('| php\\|cpd | 1.00 | 0.50 | 0.67 |', $md);
        $header = self::findRow($md, 'Precision');
        $data = self::findRow($md, 'php\\|cpd');
        self::assertNotSame('', $data);
        self::assertSame(self::columnCount($header), self::columnCount($data));
    }

    public function testNamesWithoutPipesAreEmittedUnchanged(): void
    {
        $rows = [[
            'corpus'   => 'sample',
            'files'    => 1,
            'tool'     => 'phpdup',
            'wall_s'   => 0.5,
            'peak_mb'  => 10.0,
            'clusters' => 1,
            'extra'    => ['note' => 'ok'],
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('| phpdup | — | 0.50 | 10.0 | 1 | note=ok |', $md);
        self::assertStringNotContainsString('\\|', $md);
    }

    public function testPoisonedExitRowCarriesErrorAndNoMetrics(): void
    {
        // once-S11: a crashed tool (phpdup rc 1 = runtime error) must
        // show the reason and zero measurements — never an OK row.
        $rows = [[
            'corpus'   => 'synthetic-fuzz',
            'files'    => 12,
            'tool'     => 'phpdup',
            'wall_s'   => null,
            'peak_mb'  => null,
            'clusters' => null,
            'extra'    => [],
            'error'    => 'exit-1',
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('| phpdup | exit-1 | — | — | — | — |', $md);
        self::assertStringNotContainsString('| phpdup | 0.00', $md);
        $header = self::findRow($md, 'Tool');
        $data   = self::findRow($md, 'exit-1');
        self::assertNotSame('', $data);
        self::assertSame(self::columnCount($header), self::columnCount($data));
    }

    public function testTimeoutRowCarriesErrorReason(): void
    {
        $rows = [[
            'corpus'   => 'sample',
            'files'    => 4,
            'tool'     => 'phpcpd',
            'wall_s'   => null,
            'peak_mb'  => null,
            'clusters' => null,
            'extra'    => [],
            'error'    => 'timeout-180s',
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('| phpcpd | timeout-180s | — | — | — | — |', $md);
    }

    public function testErrorPipesAreEscapedInErrorColumn(): void
    {
        $rows = [[
            'corpus'   => 'sample',
            'files'    => 1,
            'tool'     => 't',
            'wall_s'   => null,
            'peak_mb'  => null,
            'clusters' => null,
            'extra'    => [],
            'error'    => 'exit-1|poisoned',
        ]];
        $md = (new BenchmarkResultsRenderer())->renderRunMarkdown($rows);
        self::assertStringContainsString('exit-1\\|poisoned', $md);
        $header = self::findRow($md, 'Tool');
        $data   = self::findRow($md, 'exit-1');
        self::assertNotSame('', $data);
        self::assertSame(self::columnCount($header), self::columnCount($data));
    }

    /** First markdown table row (line starting with '|') containing $needle. */
    private static function findRow(string $md, string $needle): string
    {
        foreach (explode("\n", $md) as $line) {
            if (str_starts_with($line, '|') && str_contains($line, $needle)) {
                return $line;
            }
        }
        return '';
    }

    /**
     * Cell count of a table row: an escaped '\|' is content, an unescaped
     * '|' is a column delimiter.
     */
    private static function columnCount(string $row): int
    {
        return substr_count(str_replace('\\|', '', $row), '|') - 1;
    }
}
