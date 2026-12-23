<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Phpdup;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * E-25 (once-058): the scanned-LINES denominator at its commit seam —
 * PipelineState::$scannedLines is set by ScanningStage over its DEDUPED
 * survivors, never by an abandoned walk (the E-07 cancel tails return
 * before the commit, so the field keeps its null "untracked" spelling),
 * and the CLI-side producers that finish always carry a measured int.
 */
final class ScanningStageLinesTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $f) {
                /** @var \SplFileInfo $f */
                if ($f->isDir()) {
                    @rmdir($f->getPathname());
                } else {
                    @chmod($f->getPathname(), 0644);
                    @unlink($f->getPathname());
                }
            }
            @rmdir($dir);
        }
        $this->tmpDirs = [];
    }

    private function tmpRoot(): string
    {
        $dir = sys_get_temp_dir() . '/e25-stage-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    /**
     * The independent yard-stick: the fleet newline law applied directly
     * to the file bytes the state lists (a given file set, counted from
     * scratch — zero shared code with the census under test).
     */
    private function countedFromDisk(array $paths): int
    {
        $sum = 0;
        foreach ($paths as $p) {
            $body     = (string) file_get_contents($p);
            $sum     += $body === '' ? 0 : substr_count($body, "\n") + (str_ends_with($body, "\n") ? 0 : 1);
        }
        return $sum;
    }

    public function testCompletedScanCommitsTheDenominatorOverCommittedFiles(): void
    {
        $dir = $this->tmpRoot();
        mkdir("$dir/sub");
        file_put_contents("$dir/a.php", "<?php\n\$a;\n\$b;\n");            // 3
        file_put_contents("$dir/sub/b.php", "<?php\n\$c;");                 // 2
        file_put_contents("$dir/notes.txt", "ignored entirely\n");          // not a candidate

        $state = new PipelineState(Config::defaults([$dir]));
        (new ScanningStage())->run($state, new NullOutput());

        $this->assertNotNull($state->scannedLines);
        $this->assertSame(
            $this->countedFromDisk($state->files),
            $state->scannedLines,
            'the denominator is exactly the newline-law sum over the committed file list',
        );
        $this->assertSame(5, $state->scannedLines);
    }

    public function testOverlappingRootsCountSharedFilesOnce(): void
    {
        $dir = $this->tmpRoot();
        mkdir("$dir/sub");
        file_put_contents("$dir/a.php", "<?php\n\$a;\n");                   // 2
        file_put_contents("$dir/sub/b.php", "<?php\n\$b;\n\$c;\n");         // 3, seen TWICE

        $state = new PipelineState(Config::defaults([$dir, "$dir/sub"]));
        (new ScanningStage())->run($state, new NullOutput());

        $this->assertNotNull($state->scannedLines);
        $this->assertSame(
            $this->countedFromDisk($state->files),
            $state->scannedLines,
            'dedup survivors define the denominator — the overlap cannot double-count lines',
        );
        $this->assertSame(5, $state->scannedLines, '2 + 3, not 2 + 3 + 3');
    }

    public function testEmptyCorpusIsATrackedZeroNotNull(): void
    {
        $dir = $this->tmpRoot();
        file_put_contents("$dir/readme.txt", "no candidates here\n");

        $state = new PipelineState(Config::defaults([$dir]));
        (new ScanningStage())->run($state, new NullOutput());

        $this->assertSame(0, $state->scannedLines, 'a completed empty scan states zero');
        $this->assertSame([], $state->scanNotes, 'no census notes for refused-by-extension files');
    }

    public function testCancelledWalkNeverCommitsADenominator(): void
    {
        $dir = $this->tmpRoot();
        for ($i = 0; $i < 40; $i++) {
            file_put_contents(sprintf("$dir/f%02d.php", $i), "<?php\n\$x;\n");
        }

        $state = new PipelineState(Config::defaults([$dir]));
        $gen   = (new ScanningStage())->iter($state, new BufferedOutput());
        $gen->current();                       // first yield interval happened
        $state->cancellation->cancel();        // arm the cancel mid-walk
        while ($gen->valid()) {
            $gen->next();
        }

        $this->assertSame([], $state->files, 'the E-07 law: a cancelled walk skips the commit tail');
        $this->assertNull(
            $state->scannedLines,
            'a partial walk reports ABSENCE, never a partial denominator dressed as the truth',
        );
    }

    public function testFacadeProducerIsAStagedHandBuilderNullNotNullZero(): void
    {
        $dir = $this->tmpRoot();
        file_put_contents("$dir/a.php", "<?php\n\$a;\n\$b;\n\$c;\n\$d;\n\$e;\n"); // 6

        // The library facade runs ScanningStage (its own PipelineState would
        // carry the int), but its Report is a HAND-BUILDER that leaves the
        // carrier unthreaded — the once-S37 staged posture shared with
        // Application::buildServeReport (their scan_notes/parse_failures/
        // clusters_replayed carriers sit unthreaded for the same reason).
        // null here is the producer declining to vouch at its own seam,
        // never a lost measurement presented as zero.
        $report = (new Phpdup())->paths([$dir])->noCache()->noLazyAst()->run();
        $this->assertNull($report->scannedLines, 'staged hand-builder: unthreaded, honestly null');
    }
}
