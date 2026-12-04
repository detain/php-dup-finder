<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Watch\FileChangeType;
use Phpdup\Watch\FileWatcher;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use ReflectionMethod;
use SplFileInfo;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S05 (php-dup-finder-once-021) pins: the TUI --watch leg's FileWatcher
 * must be born under the SAME exclude view the pipeline scans with
 * (Command::makeTuiFileWatcher passing $config->exclude as the 7th ctor
 * argument, the analogue of WatchRunner's per-dispatch applyExcludes).
 *
 * The failure these pins hold down: a glob-free leg watcher plus a
 * post-run syncFromFileList seed of the pipeline's exclude-shaped file
 * list leaves every excluded PHP file out of the snapshot — each poll
 * tick then enumerates it back in as a phantom Created batch, dispatching
 * a re-analysis, whose callback re-seeds, and the storm repeats forever.
 * Every consumer dispatch on this leg means `$reload++;
 * RestartPipelineMsg` in Command's watch callback, so "zero dispatches
 * from vendor/ Created events" is exactly "zero re-analysis dispatches".
 *
 * The reflection-into-Command convention is ScanningStageTest's
 * driveDispatch() (538): private leg internals pinned at the real seam,
 * not a re-simulated copy. $loop + $backend args on the seam exist so the
 * flush is fire-by-hand deterministic on the poll backend (BACKEND_AUTO
 * would pick live inotify on this host and the fake loop would deafen it —
 * a vacuous green). Tests 1 and 2 approach the wiring from both sides:
 * vendor churn must go invisible under a vendor glob, and a CUSTOM glob
 * must bind while vendor stays watchable — so what the watcher honors is
 * provably the CONFIG's view, never a hidden default or blanket silence.
 */
final class CommandTuiWatchExcludeTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_s05_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $path) {
            if ($path->isLink()) {
                @unlink((string) $path);
            } elseif ($path->isDir()) {
                @rmdir((string) $path);
            } else {
                @unlink((string) $path);
            }
        }
        @rmdir($dir);
    }

    private function createFile(string $rel, string $content = "<?php\n"): string
    {
        $abs = $this->tmpDir . '/' . $rel;
        $dir = dirname($abs);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($abs, $content);
        clearstatcache();
        return $abs;
    }

    /**
     * Drive the leg's private construction seam exactly as runWatchTui()
     * does, with the two test-knob substitutions documented on the seam:
     * fire-by-hand loop + forced poll backend.
     *
     * @param list<string> $exclude
     */
    private function legWatcher(array $exclude, TuiLegTestLoop $loop): FileWatcher
    {
        $config = new Config(paths: [$this->tmpDir], exclude: $exclude);
        $seam = new ReflectionMethod(Command::class, 'makeTuiFileWatcher');

        $watcher = $seam->invoke(
            new Command(),
            $config,
            new NullOutput(),
            $loop,
            FileWatcher::BACKEND_POLL,
        );
        $this->assertInstanceOf(FileWatcher::class, $watcher);
        return $watcher;
    }

    /**
     * @param list<array{0:string,1:FileChangeType,2:array<string,FileChangeType>}> $dispatches
     */
    private function capture(FileWatcher $watcher, array &$dispatches): void
    {
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatches): void {
            $dispatches[] = [$path, $type, $batch];
        });
    }

    /**
     * Acceptance 2 (the storm scenario, leg-faithful): watcher built via
     * the seam under the vendor exclude glob, seeded the way the leg's
     * callback seeds it (syncFromFileList of the exclude-shaped pipeline
     * list).
     * Created events under vendor/ must produce ZERO re-analysis
     * dispatches — while a watched-tree creation still wakes exactly one
     * (the cure narrows the view, it does not deafen the watcher).
     *
     * Mutation: drop the 7th ctor argument in makeTuiFileWatcher() and the
     * re-seeded snapshot no longer matches the watcher's (now glob-free)
     * enumeration — the vendor files resurface as phantom Created and the
     * "still 1 dispatch" assert catches it.
     */
    public function testVendorCreatedNeverDispatchesUnderTheConfiguredView(): void
    {
        $this->createFile('a.php');
        $this->createFile('vendor/pkg/loaded.php');

        $loop = new TuiLegTestLoop();
        $watcher = $this->legWatcher(['**/vendor/**'], $loop);
        $dispatches = [];
        $this->capture($watcher, $dispatches);

        // First flush: only the watched tree is watchable under the view.
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches, 'the boot Created batch must dispatch once');
        $this->assertSame(
            [$this->tmpDir . '/a.php'],
            array_keys($dispatches[0][2]),
            'vendor/ must never enter the batch under the config view',
        );

        // The leg's post-run rebase: seed the pipeline's exclude-shaped
        // list (what Command's callback feeds from $model->state->files).
        $watcher->syncFromFileList([new SplFileInfo($this->tmpDir . '/a.php')]);

        // Storm bait: a NEW PHP file appears under vendor/ — the exact
        // shape the glob-free leg watcher used to re-enumerate as phantom
        // Created on every tick.
        $this->createFile('vendor/pkg/fresh.php');
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches,
            'Created events under vendor/ must produce zero re-analysis dispatches');

        // Not-deaf guard: a watched-tree creation still wakes the leg.
        $this->createFile('b.php');
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(2, $dispatches, 'non-excluded creations keep re-analyzing');
        $this->assertSame([$this->tmpDir . '/b.php'], array_keys($dispatches[1][2]));
    }

    /**
     * Discriminating half: the view the leg watcher honors is exactly
     * $config->exclude, not a baked-in vendor default — with a CUSTOM glob
     * the vendor tree stays fully watchable (Created batches include it)
     * while the fake excluded path never enters a batch.
     *
     * Mutation: passing Config::defaults() excludes (or any non-config
     * list) here instead of $config->exclude fails the vendor-visible
     * assert; passing nothing fails the skipped-invisible assert.
     */
    public function testTheAdoptedViewIsTheConfigListNotAHiddenDefault(): void
    {
        $this->createFile('a.php');
        $this->createFile('vendor/pkg/loaded.php'); // watchable under THIS config

        $loop = new TuiLegTestLoop();
        $watcher = $this->legWatcher(['**/skipped-tree/**'], $loop);
        $dispatches = [];
        $this->capture($watcher, $dispatches);

        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches);
        // Batch key order is enumeration (readdir) order — compare as sets.
        $this->assertEqualsCanonicalizing(
            [$this->tmpDir . '/a.php', $this->tmpDir . '/vendor/pkg/loaded.php'],
            array_keys($dispatches[0][2]),
            'the custom view excludes nothing else — vendor stays watchable',
        );

        // Fake excluded path: Created under it must never dispatch.
        $this->createFile('skipped-tree/x.php');
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches,
            'the config glob binds through the seam — the fake excluded path stays invisible');

        // And churn under vendor/ (still watchable now) DOES wake: proof
        // the silence above came from the config view, not from muting.
        $this->createFile('vendor/pkg/two.php');
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(2, $dispatches);
        $this->assertSame([$this->tmpDir . '/vendor/pkg/two.php'], array_keys($dispatches[1][2]));
    }
}

/**
 * Self-contained deterministic LoopInterface double — the classes declared
 * inside FileWatcherTest.php / WatchRunnerTest.php are not autoloadable
 * from here (tests autoload is PSR-4, no classmap), so, per that files'
 * own stated convention, this file carries its own collision-free twin
 * with the same fire-by-hand semantics.
 */
final class TuiLegTestTimer implements TimerInterface
{
    public bool $cancelled = false;

    /** @param callable $callback */
    public function __construct(
        private readonly float $interval,
        private $callback,
        private readonly bool $periodic,
    ) {}

    public function getInterval(): float
    {
        return $this->interval;
    }

    /** @return callable */
    public function getCallback()
    {
        return $this->callback;
    }

    public function isPeriodic(): bool
    {
        return $this->periodic;
    }
}

final class TuiLegTestLoop implements LoopInterface
{
    /** @var list<TuiLegTestTimer> */
    private array $oneShot = [];

    /** @var list<TuiLegTestTimer> */
    private array $periodic = [];

    public function firePeriodic(): void
    {
        foreach ($this->periodic as $timer) {
            if (!$timer->cancelled) {
                ($timer->getCallback())();
            }
        }
    }

    /** Fire all armed one-shot timers once (then forget them, like a real loop). */
    public function fireTimers(): void
    {
        $due = $this->oneShot;
        $this->oneShot = [];
        foreach ($due as $timer) {
            if (!$timer->cancelled) {
                ($timer->getCallback())();
            }
        }
    }

    public function addTimer($interval, $callback): TimerInterface
    {
        $timer = new TuiLegTestTimer((float)$interval, $callback, false);
        $this->oneShot[] = $timer;
        return $timer;
    }

    public function addPeriodicTimer($interval, $callback): TimerInterface
    {
        $timer = new TuiLegTestTimer((float)$interval, $callback, true);
        $this->periodic[] = $timer;
        return $timer;
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        if ($timer instanceof TuiLegTestTimer) {
            $timer->cancelled = true;
        }
        $this->oneShot = array_values(array_filter(
            $this->oneShot,
            static fn(TuiLegTestTimer $t): bool => $t !== $timer,
        ));
        $this->periodic = array_values(array_filter(
            $this->periodic,
            static fn(TuiLegTestTimer $t): bool => $t !== $timer,
        ));
    }

    public function addReadStream($stream, $listener): void {}
    public function addWriteStream($stream, $listener): void {}
    public function removeReadStream($stream): void {}
    public function removeWriteStream($stream): void {}
    public function futureTick($listener): void {}
    public function addSignal($signal, $listener): void {}
    public function removeSignal($signal, $listener): void {}
    public function run(): void {}
    public function stop(): void {}
}
