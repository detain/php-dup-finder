<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use Phpdup\Watch\FileWatcher;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Cli\Theme;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * sh-15 (php-dup-finder-shell-015) pins: the watch lanes hoist the
 * established getcwd() false-guard.
 *
 * The bug: both watch seats spelled the scan root as
 * `$config->paths[0] ?? getcwd()`. With empty paths (reachable when
 * neither argv nor the config file supplies paths) and an unlinked
 * working directory, getcwd() returns false and that false flowed into
 * FileWatcher's / WatchRunner's string-typed $scanRoot — a raw TypeError
 * crash with no diagnosis, where every other getcwd() seat in Command.php
 * (the apply-dir leg, absoluteArgvScanRoots) already takes an explicit
 * false arm. The cure routes both legs through ONE watchScanRoot() and
 * refuses with the named fix ("pass an explicit path") at exit 2, the
 * usage-refusal family of this door.
 *
 * Driving idiom: the reflection-into-Command convention of
 * CommandTuiWatchExcludeTest / CommandWatchReplayTest / ScanningStageTest
 * — private leg internals pinned where they live, never re-simulated.
 * The dead-cwd state is produced for real (chdir into a freshly unlinked
 * directory; on Linux getcwd() then answers false) inside a fenced window
 * with a guaranteed chdir back + a leak assert, the once-S93 posture
 * ApplicationTest adopted for this exact hazard class.
 *
 * Mutation reading: revert watchScanRoot() to the bare `?? getcwd()` and
 * pins 1/2/5 die with a TypeError instead of the refusal, pin 4 still
 * passes (an explicit root never consulted cwd before either); revert the
 * cwd-fallback itself (e.g. return null whenever paths are empty) and
 * pin 3 reddens — the live-cwd empty-paths run keeps TODAY's verdict, the
 * watcher roots at the working directory exactly as before.
 */
final class CommandWatchCwdRefusalTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $entry = getcwd();
        $this->assertNotFalse($entry, 'entry CWD is unreadable — this class needs a working directory');
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_sh15_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            foreach ((array) glob($this->tmpDir . '/*') as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpDir);
        }
    }

    /**
     * Run $leg with the process working directory UNLINKED (getcwd()
     * then answers false on Linux), restoring the entry CWD afterwards.
     *
     * @template T
     * @param callable(): T $leg
     * @return T
     */
    private function withDeadCwd(callable $leg): mixed
    {
        $entry = (string) getcwd();
        $doomed = $this->tmpDir . '/doomed-cwd';
        mkdir($doomed, 0777, true);
        chdir($doomed);
        @rmdir($doomed);
        $this->assertFalse(getcwd(), 'the fence is armed: getcwd() must fail on the unlinked CWD');
        try {
            return $leg();
        } finally {
            chdir($entry);
            $this->assertSame($entry, getcwd(), 'a leak out of the dead-CWD fence would poison every sibling (once-S93 law)');
        }
    }

    /**
     * The headless `--watch` lane refuses with the named fix and exits 2
     * BEFORE the pipeline is built — the throwing $buildPipeline closure
     * proves zero construction on the refusal path, and reaching the
     * blocking WatchRunner::run() is structurally impossible (the test
     * would hang, never silently pass).
     */
    public function testHeadlessWatchRefusesWhenCwdUnavailableAndNoPathGiven(): void
    {
        $refused = false;
        $buildPipeline = static function () use (&$refused) {
            $refused = true;
            throw new \LogicException('the refusal must precede any pipeline construction');
        };

        $output = new BufferedOutput();
        $exit = $this->withDeadCwd(fn (): int => (new ReflectionMethod(Command::class, 'dispatch'))->invoke(
            new Command(),
            new ArrayInput([]),
            $output,
            new Config(paths: [], exclude: []),
            $buildPipeline,
            ['tuiMode' => false, 'watchMode' => true],
            null,
        ));

        $this->assertSame(2, $exit, 'the cwd refusal joins the usage-refusal family at exit 2');
        $this->assertFalse($refused, 'no pipeline is built when the root cannot be resolved');
        $this->assertStringContainsString('watch refused', $output->fetch());
    }

    /**
     * The refusal names the remedy, not just the fault: "cwd is
     * unavailable — pass an explicit path". Both watch lanes print the
     * single-sourced WATCH_ROOT_REFUSAL const, so pinning the wording once
     * pins the family; the TUI seam carries the identical bytes.
     */
    public function testTuiWatcherSeamRefusesWithTheNamedFixAndReturnsNull(): void
    {
        $output = new BufferedOutput();
        $watcher = $this->withDeadCwd(fn (): ?FileWatcher => (new ReflectionMethod(Command::class, 'makeTuiFileWatcher'))->invoke(
            new Command(),
            new Config(paths: [], exclude: []),
            $output,
            null,
            FileWatcher::BACKEND_POLL,
        ));

        $this->assertNull($watcher, 'the seam returns null instead of feeding false into FileWatcher\'s string $scanRoot');
        $this->assertStringContainsString('phpdup: watch refused — cwd is unavailable — pass an explicit path to watch', $output->fetch());
    }

    /**
     * Today's verdict, byte-held: an empty-paths run WITH a live cwd still
     * resolves to the working directory (the fallback is only dead when
     * getcwd() actually fails). Pinned at the one resolution authority both
     * lanes share.
     */
    public function testLiveCwdWithEmptyPathsStillResolvesToTheWorkingDirectory(): void
    {
        $root = (new ReflectionMethod(Command::class, 'watchScanRoot'))->invoke(
            new Command(),
            new Config(paths: [], exclude: []),
        );

        $this->assertSame(getcwd(), $root, 'the live-cwd fallback keeps scanning the working directory');
    }

    /**
     * An explicit path wins even when the cwd is dead — the refusal arms
     * only on the null answer, never on a run that named its root. The
     * constructed watcher carries the explicit root.
     */
    public function testExplicitPathWinsEvenWhenTheCwdIsUnavailable(): void
    {
        $root = $this->withDeadCwd(fn (): ?string => (new ReflectionMethod(Command::class, 'watchScanRoot'))->invoke(
            new Command(),
            new Config(paths: [$this->tmpDir], exclude: []),
        ));
        $this->assertSame($this->tmpDir, $root);

        $watcher = $this->withDeadCwd(fn (): ?FileWatcher => (new ReflectionMethod(Command::class, 'makeTuiFileWatcher'))->invoke(
            new Command(),
            new Config(paths: [$this->tmpDir], exclude: []),
            new BufferedOutput(),
            null,
            FileWatcher::BACKEND_POLL,
        ));
        $this->assertInstanceOf(FileWatcher::class, $watcher);
        $this->assertSame($this->tmpDir, (new ReflectionProperty(FileWatcher::class, 'scanRoot'))->getValue($watcher));
    }

    /**
     * The --watch --tui leg turns the seam's null into its exit code
     * BEFORE the program runs: runWatchTui returns 2 carrying the same
     * refusal bytes (makeProgram is construction-only, so the never-run
     * Program never touches the terminal — CommandWatchReplayTest's
     * live-Program convention applies unchanged).
     */
    public function testWatchTuiLegExitsOnTheRefusalBeforeTheProgramRuns(): void
    {
        $config = new Config(paths: [], exclude: []);
        $output = new BufferedOutput();
        $exit = $this->withDeadCwd(fn (): int => (new ReflectionMethod(Command::class, 'runWatchTui'))->invoke(
            new Command(),
            new PhpdupModel(new PipelineState($config), new ViewState(), Theme::plain()),
            new TuiRunner(),
            $config,
            $output,
        ));

        $this->assertSame(2, $exit, 'the watch-TUI leg refuses at exit 2, never crashing in FileWatcher');
        $this->assertStringContainsString('watch refused — cwd is unavailable', $output->fetch());
    }
}
