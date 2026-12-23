<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;

/**
 * once-070 + once-165 (PD-BENCH-04/05): bench/feature-matrix.md ships two
 * self-describing numbers, and both rotted before any belt watched them —
 * "12 output formats" against fifteen shipped reporter classes, and a
 * "PHP 8.x support ✓ (8.1+)" cell against the ^8.3 floor composer.json
 * imposes. Buyers act on the matrix; a stale number there is a shipped
 * defect, so each figure is pinned to the live source it describes.
 *
 * (The plan queues this step under "docs/FEATURES.md" — the consolidator's
 * name for the feature matrix. The document's true home is
 * bench/feature-matrix.md; the finding's :96/:76 cites land on its claims
 * byte-exactly, so this belt reads the real file and no new doc is minted.)
 *
 * Pin 1 — format census. The "ships N output formats" claim must equal the
 * reporter-file census of src/Reporting/*Reporter.php, and must appear
 * EXACTLY once so a stale second copy cannot hide beside a fresh one.
 * Adding a reporter without refreshing the matrix turns this RED.
 *
 * Pin 2 — floor cross-read. The matrix's "PHP 8.x support ✓ (v+)" cell
 * must state the same major.minor floor as composer.json's "php" require
 * (a single-caret ^X.Y constraint — any other shape fails loud rather
 * than being silently tolerated).
 *
 * Anti-vacuity: both patterns must MATCH the document — a rewrite that
 * drops the claim phrasing fails on the match count instead of passing
 * with nothing pinned.
 */
final class FeatureMatrixCensusBeltTest extends TestCase
{
    public function testMatrixFormatCountEqualsTheReporterFileCensus(): void
    {
        $reporters = glob(self::root() . '/src/Reporting/*Reporter.php');
        $this->assertIsArray($reporters, 'the reporter census must read src/Reporting/');

        $claimed = self::captured(
            self::matrix(),
            '/ships (\d+) output formats/',
            'the feature matrix must claim its format count exactly once (phrase: "ships N output formats")',
        );

        $this->assertSame(
            count($reporters),
            (int) $claimed,
            'the matrix "ships N output formats" count must equal the src/Reporting/*Reporter.php census ('
                . count($reporters) . ' reporters on disk); refresh the matrix in step with the roster',
        );
    }

    public function testMatrixPhpFloorEqualsTheComposerConstraint(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(self::root() . '/composer.json'),
            false,
            512,
            JSON_THROW_ON_ERROR
        );
        $constraint = $manifest->require->php ?? null;
        $this->assertIsString($constraint, 'composer.json must carry a "php" require constraint');

        $floored = self::captured(
            $constraint,
            '/^\^(\d+\.\d+)$/',
            'the composer php floor must be a single-caret ^X.Y constraint (re-derive this belt if the shape changes)',
        );

        $advertised = self::captured(
            self::matrix(),
            '/^\| PHP 8\.x support\s*\|\s*✓ \((\d+\.\d+)\+\)/m',
            'the feature matrix must carry exactly one "PHP 8.x support" row with a "✓ (X.Y+)" phpdup cell',
        );

        $this->assertSame(
            $floored,
            $advertised,
            'the matrix-advertised PHP floor must equal the composer.json constraint (users install on '
                . 'what the matrix claims; the shipped floor is ^' . $floored . ')',
        );
    }

    /**
     * Parse exactly one capture-1 out of a pattern that must match exactly
     * once — zero matches (phrasing deleted) and several matches (a stale
     * duplicate claim) both fail loud before any value is trusted.
     */
    private static function captured(string $subject, string $pattern, string $why): string
    {
        $matched = preg_match_all($pattern, $subject, $groups);
        self::assertSame(1, $matched, $why);

        return (string) $groups[1][0];
    }

    private static function matrix(): string
    {
        $contents = file_get_contents(self::root() . '/bench/feature-matrix.md');
        self::assertIsString($contents, 'the feature matrix must be readable at bench/feature-matrix.md');

        return $contents;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
