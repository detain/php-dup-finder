<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\ScanningStage;
use ReflectionClass;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * E-07 (php-dup-finder-once-026): ScanningStage is a cooperative stage, so
 * the soft-cancel contract (CooperativeStageInterface docblock /
 * PipelineState::isCancelled — "MUST consult between yields and break out
 * cleanly") binds its walk. These pins prove the walk stops MID-ROOT at the
 * yield-interval boundary — never post-sort — and that a cancel armed after
 * the last boundary still short-circuits the sort/dedupe/summary tail.
 */
final class ScanningStageCancelTest extends TestCase
{
    /** @var list<string> scratch trees to remove in tearDown */
    private array $tmpDirs = [];

    private int $dirSeq = 0;

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            self::rrmdir($dir);
        }
        $this->tmpDirs = [];
    }

    /**
     * The headline acceptance: cancel armed mid-root-1 stops the walk at the
     * next yield interval (worst-case lag YIELD_EVERY files), NOT after the
     * full tree is walked and the dead list sorted/deduped. Reverting the
     * yield-arm poll reddens this pin: the walk runs to 192 discoveries and
     * the tail fills $state->files.
     */
    public function testCancelArmedMidRootStopsTheWalkAtTheNextYieldBoundary(): void
    {
        $interval = $this->yieldInterval();
        $roots    = $this->makeRoots(3, 4 * $interval); // 12 intervals' worth of files
        $config   = Config::defaults($roots);
        $state    = new PipelineState($config);
        $output   = new BufferedOutput();

        $gen = (new ScanningStage())->iter($state, $output);

        // Pump: first tick walks to the interval-1 boundary and suspends at
        // its yield; the cancel is armed there (mid-root-1, roots 2 and 3
        // never touched).
        $this->assertTrue($gen->valid(), 'the walk yields at the first interval boundary');
        $this->assertSame(Stage::Scanning, $gen->current());
        $this->assertSame($interval, $state->totalFiles, 'one interval of files walked before the first yield');

        $state->cancellation->cancel();

        // Resuming (next() is the drive; valid() never resumes) notices the
        // flag at the NEXT interval boundary and breaks out of both loops —
        // exactly one batch of lag, then the pre-sort re-check returns the
        // generator.
        $gen->next();
        $this->assertFalse($gen->valid(), 'a cancelled walk ends after at most one more interval');
        $this->assertSame(2 * $interval, $state->totalFiles, 'worst-case cancel lag is one YIELD_EVERY batch, not the remaining roots');

        // "not post-sort": the sort/dedupe/state-assignment/summary tail is
        // dead work on an abandoned run — it never ran.
        $this->assertSame([], $state->files, 'a mid-root cancel skips the sort/dedupe tail entirely');
        $this->assertSame($interval, $state->scannedFiles, 'progress books only reached the last completed interval');
        $this->assertStringNotContainsString('scanning', $output->fetch(), 'the completion summary never prints for an aborted walk');
    }

    /**
     * The other leg: the walk finishes ALL roots with the flag armed only at
     * the last interval boundary (after that arm's poll ran) — the re-check
     * before sort short-circuits the tail. Removing just that re-check
     * reddens this pin (files would fill with the whole tree).
     */
    public function testCancelArmedAtTheLastBoundaryShortCircuitsTheSortTail(): void
    {
        $interval = $this->yieldInterval();
        $roots    = $this->makeRoots(1, 2 * $interval); // exactly two full intervals
        $config   = Config::defaults($roots);
        $state    = new PipelineState($config);

        // The listener arms the cancel from INSIDE the final interval's
        // onFileScanned call — after that boundary's poll already passed,
        // so only the pre-sort re-check can stop the tail.
        $listener = new CancelAtCallListener($state, 2);
        $gen      = (new ScanningStage($listener))->iter($state, new BufferedOutput());

        while ($gen->valid()) {
            $gen->next();
        }

        $this->assertTrue($state->isCancelled());
        $this->assertSame(2 * $interval, $state->totalFiles, 'the walk itself completed');
        $this->assertSame([], $state->files, 'the pre-sort re-check skips the tail the abandoned pipeline never consumes');
    }

    /**
     * Control: an uncancelled run walks every root and lands its sorted,
     * deduped file list — the two new polls read a false flag and the stage
     * stays byte-identical to its pre-E-07 shape.
     */
    public function testUncancelledWalkCompletesAndSortsAsBefore(): void
    {
        $interval = $this->yieldInterval();
        $roots    = $this->makeRoots(3, 4 * $interval);
        $config   = Config::defaults($roots);
        $state    = new PipelineState($config);
        $output   = new BufferedOutput();

        $gen = (new ScanningStage())->iter($state, $output);
        $yields = 0;
        while ($gen->valid()) {
            $this->assertSame(Stage::Scanning, $gen->current());
            $yields++;
            $gen->next();
        }

        $total = 3 * 4 * $interval;
        $this->assertSame(intdiv($total, $interval), $yields, 'every interval still yields');
        $this->assertCount($total, $state->files);
        $sorted = $state->files;
        sort($sorted);
        $this->assertSame($sorted, $state->files, 'the completion path still hands downstream a sorted list');
        $this->assertSame($total, $state->totalFiles);
        $this->assertSame($total, $state->scannedFiles);
        $this->assertStringContainsString('scanning 3 path(s)', $output->fetch());
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function yieldInterval(): int
    {
        $value = (new ReflectionClass(ScanningStage::class))->getConstant('YIELD_EVERY');
        $this->assertIsInt($value);
        return $value;
    }

    /**
     * Mint $roots scratch directories each holding $perRoot distinct .php
     * files. Discovery is a flat count — block content never matters here.
     *
     * @return list<string>
     */
    private function makeRoots(int $roots, int $perRoot): array
    {
        $base = sys_get_temp_dir() . '/phpdup-e07-' . getmypid() . '-' . ++$this->dirSeq . '-' . bin2hex(random_bytes(4));
        mkdir($base, 0o777, true);
        $this->tmpDirs[] = $base;

        $paths = [];
        for ($r = 0; $r < $roots; $r++) {
            $dir = $base . '/root' . $r;
            mkdir($dir, 0o777, true);
            for ($f = 0; $f < $perRoot; $f++) {
                file_put_contents($dir . '/f' . $f . '.php', "<?php\n// fixture " . $r . '/' . $f . "\n");
            }
            $paths[] = $dir;
        }
        return $paths;
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::rrmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}

/**
 * Arms the run's cancellation the Nth time onFileScanned fires (and ignores
 * every other event) — the venue for timing a cancel from inside a yield
 * arm's bookkeeping, i.e. strictly AFTER that boundary's own poll ran.
 */
final class CancelAtCallListener implements ProgressListener
{
    private int $calls = 0;

    public function __construct(
        private readonly PipelineState $state,
        private readonly int $armOnCall,
    ) {}

    #[\Override]
    public function onStageStart(Stage $stage): void {}

    #[\Override]
    public function onStageEnd(Stage $stage): void {}

    #[\Override]
    public function onFileScanned(int $scanned, int $total): void
    {
        if (++$this->calls === $this->armOnCall) {
            $this->state->cancellation->cancel();
        }
    }

    #[\Override]
    public function onFilePreprocessed(int $processed, int $reused, int $errors): void {}

    #[\Override]
    public function onPairScored(int $scored, int $total): void {}

    #[\Override]
    public function onClusterRefactored(int $refactored, int $total): void {}
}
