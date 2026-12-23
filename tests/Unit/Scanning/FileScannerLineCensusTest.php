<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Scanning;

use PHPUnit\Framework\TestCase;
use Phpdup\Scanning\FileScanner;

/**
 * E-25 (once-058): the scanner's line census — the per-path counts that
 * feed summary.total_lines. Newline law is the fleet's (one line per
 * "\n", plus one for a non-empty unterminated tail — the same arithmetic
 * RollupAnalyzer::countLines applies to report-side excerpts, so the
 * denominator and the numerators never disagree about what a line is).
 *
 * The census-failure note leg (a file that passes the walk's readable
 * filter but whose fopen fails a moment later) is a pure race: no
 * deterministic injection point exists between admission gates and the
 * census on a regular file, so it is disclosed race-only rather than
 * pinned. The unreadable-BEFORE-admission case is the historical
 * noteSkip leg — no census entry — covered by the never-admitted null
 * arm: an excluded/unreadable file is exactly as uncounted as any path
 * the walk never offered.
 */
final class FileScannerLineCensusTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    private int $seq = 0;

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @chmod($f, 0644);
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->tmpDirs = [];
    }

    private function dir(): string
    {
        $dir = sys_get_temp_dir() . '/e25-census-' . getmypid() . '-' . (++$this->seq) . '-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    public function testCensusCountsEveryAdmittedPathWithTheNewlineLaw(): void
    {
        $dir  = $this->dir();
        // tail without newline: 3 lines
        file_put_contents("$dir/a.php", "<?php\n\$x;\n\$y;");
        // terminated: 3 lines
        file_put_contents("$dir/b.php", "<?php\n\$x;\n\$y;\n");
        // empty file: 0 lines, still a counted entry (tracked zero)
        file_put_contents("$dir/c.php", '');
        // CRLF counts per "\n" (the law is byte-level, like every report
        // side): two terminators + unterminated tail = 3 lines
        file_put_contents("$dir/d.php", "<?php\r\n\$x;\r\n\$y;");
        // a lone newline is exactly one (empty) line
        file_put_contents("$dir/e.php", "\n");

        $scanner = new FileScanner([]);
        $seen    = iterator_to_array($scanner->scan($dir), false);
        $this->assertCount(5, $seen);

        $this->assertSame(3, $scanner->linesFor("$dir/a.php"));
        $this->assertSame(3, $scanner->linesFor("$dir/b.php"));
        $this->assertSame(0, $scanner->linesFor("$dir/c.php"));
        $this->assertSame(3, $scanner->linesFor("$dir/d.php"));
        $this->assertSame(1, $scanner->linesFor("$dir/e.php"));
        $this->assertSame([], $scanner->skipNotes(), 'a healthy census is silent');
    }

    public function testNamedFileRootIsCountedAtAdmission(): void
    {
        $dir  = $this->dir();
        $file = "$dir/single.php";
        file_put_contents($file, "<?php\n\$a;\n");

        $scanner = new FileScanner([]);
        $seen    = iterator_to_array($scanner->scan($file), false);
        $this->assertSame([$file], $seen);
        $this->assertSame(2, $scanner->linesFor($file), 'the named-file leg admits with a census too');
    }

    public function testNeverAdmittedPathsCarryNoEntry(): void
    {
        $dir = $this->dir();
        file_put_contents("$dir/kept.php", "<?php\n");
        file_put_contents("$dir/dropped.txt", "not a candidate\n");
        // excluded branch: refused before admission, never counted
        file_put_contents("$dir/gone.php", "<?php\n<?php\n<?php\n");

        $scanner = new FileScanner(['**/gone.php']);
        $seen    = iterator_to_array($scanner->scan($dir), false);
        $this->assertContains("$dir/kept.php", $seen);
        $this->assertNotContains("$dir/gone.php", $seen);

        $this->assertNull($scanner->linesFor("$dir/dropped.txt"));
        $this->assertNull($scanner->linesFor("$dir/gone.php"));
        $this->assertNull($scanner->linesFor("$dir/nonexistent.php"));
    }

    public function testTextTierAdmissionsAreCountedToo(): void
    {
        $dir  = $this->dir();
        file_put_contents("$dir/app.js", "let a=1;\nlet b=2;\n");
        file_put_contents("$dir/quiet.py", "print(1)\n"); // not in the shipped tier

        $scanner = new FileScanner([], true, [], false, ['js']);
        $seen    = iterator_to_array($scanner->scan($dir), false);
        $this->assertSame(["$dir/app.js"], $seen, 'armed tier admits js only');
        $this->assertSame(2, $scanner->linesFor("$dir/app.js"));
        $this->assertNull($scanner->linesFor("$dir/quiet.py"));
    }

    public function testStreamedCensusSurvivesAMultiChunkBody(): void
    {
        // larger than the 8 KiB chunk so a newline straddling the chunk
        // seam (and the last-chunk terminator rule) is exercised
        $dir     = $this->dir();
        $payload = "<?php\n" . str_repeat("\$x;\n", 4000) . "\$tail;";
        file_put_contents("$dir/big.php", $payload);

        $scanner = new FileScanner([]);
        iterator_to_array($scanner->scan($dir), false);
        $this->assertSame(
            substr_count($payload, "\n") + 1, // unterminated tail
            $scanner->linesFor("$dir/big.php"),
            'chunk seams neither lose nor double-count a newline',
        );
    }

    public function testLineCountMatchesTheReportSideLaw(): void
    {
        // The denominator's unit MUST be the unit every report-side line
        // arithmetic already uses (RollupAnalyzer::countLines): one law,
        // two venues — never a numerator/denominator dialect drift that
        // would make density lie at the boundary cases.
        $dir  = $this->dir();
        $bodies = [
            "<?php\n\$a;\n\$b;\n",
            "<?php\n\$a;\n\$b;",
            '',
            "\n\n",
            "\n",
            "abc",
            "\nabc",
            "abc\n",
        ];
        foreach ($bodies as $i => $body) {
            file_put_contents("$dir/f$i.php", $body);
        }
        $scanner = new FileScanner([]);
        foreach (iterator_to_array($scanner->scan($dir), false) as $path) {
            $i      = (int) preg_replace('/.*\/f(\d+)\.php$/', '$1', $path);
            $body   = $bodies[$i];
            $wanted = $body === '' ? 0 : substr_count($body, "\n") + (str_ends_with($body, "\n") ? 0 : 1);
            $this->assertSame($wanted, $scanner->linesFor($path), $path);
        }
    }
}
