<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Tui\Msg\RestartPipelineMsg;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use Phpdup\Watch\FileWatcher;
use ReflectionMethod;
use ReflectionProperty;
use SplFileInfo;
use SugarCraft\Cli\Theme;
use SugarCraft\Core\Program;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S29 (php-dup-finder-once-053 + once-154 consumer half) pins: the TUI
 * watch leg's drop arm is a RE-ENQUEUE arm.
 *
 * The failure these pins hold down: `if (!$analysisComplete) return;` in
 * runWatchTui's consumer vanished every change window that landed mid-run.
 * FileWatcher.flush() rebases the snapshot BEFORE dispatching, so the next
 * window's diff never re-sees the dropped paths — the tree stayed
 * un-analyzed until some unrelated future edit woke the leg (the class
 * docblock's "nothing mid-run is lost" promise was false here).
 *
 * The cure, pinned at the real seam (the reflection-into-Command convention
 * of CommandTuiWatchExcludeTest / ScanningStageTest: private leg internals
 * driven where they live, never re-simulated): wireTuiWatchConsumer()
 * installs the consumer + the completion watcher on a watcher built
 * THROUGH makeTuiFileWatcher's own fire-by-hand test seam (fake loop +
 * BACKEND_POLL — BACKEND_AUTO would pick live inotify on this host and the
 * fake loop would deafen it, a vacuous green).
 *
 * Mutation reading: with the pre-cure drop arm (bare `return;`) the replay
 * is never armed, so every "lands after completion" assert below reads
 * zero where it expects one — the replay pin cannot pass on the old code.
 *
 * $program->send() on a never-run Program queues into Program::$pending
 * (its documented not-running posture), which these pins census through
 * reflection — the restart count IS the observable: dispatching a
 * RestartPipelineMsg IS the leg's whole "re-analyze" act, and the model
 * consuming it (restart → buildIterator) is PhpdupModel's own pinned
 * contract, not this step's.
 */
final class CommandWatchReplayTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_s29_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*.php') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpDir);
        }
    }

    private function createFile(string $rel, string $content = "<?php\n"): string
    {
        $abs = $this->tmpDir . '/' . $rel;
        file_put_contents($abs, $content);
        clearstatcache();
        return $abs;
    }

    /**
     * Drive the leg exactly as runWatchTui() does — construction seam
     * first, consumer seam second — returning every live handle the pins
     * poke: watcher, fake loop, model (whose viewState the pins flip to
     * simulate the analysis finishing), program (whose pending queue is
     * the restart census) and the teardown closure runWatchTui defers to.
     *
     * @return array{0:FileWatcher,1:ReplayTestLoop,2:PhpdupModel,3:Program,4:\Closure}
     */
    private function leg(): array
    {
        $config = new Config(paths: [$this->tmpDir], exclude: []);
        $loop = new ReplayTestLoop();

        // The S05-pinned construction seam, knob-substituted as documented
        // on it: fire-by-hand loop + forced poll backend.
        $construction = new ReflectionMethod(Command::class, 'makeTuiFileWatcher');
        $watcher = $construction->invoke(new Command(), $config, new NullOutput(), $loop, FileWatcher::BACKEND_POLL);
        $this->assertInstanceOf(FileWatcher::class, $watcher);

        $state = new PipelineState($config);
        $view = new ViewState();
        $model = new PhpdupModel($state, $view, Theme::plain());

        $program = (new TuiRunner())->makeProgram($model, useAltScreen: false, loop: $loop);

        $seam = new ReflectionMethod(Command::class, 'wireTuiWatchConsumer');
        $teardown = $seam->invoke(new Command(), $model, $program, $watcher, $loop);
        $this->assertInstanceOf(\Closure::class, $teardown);

        return [$watcher, $loop, $model, $program, $teardown];
    }

    /** @return list<object> the messages send() queued on the not-running Program */
    private function pendingMsgs(Program $program): array
    {
        $prop = new ReflectionProperty(Program::class, 'pending');
        /** @var list<object> $pending */
        $pending = $prop->getValue($program);
        return $pending;
    }

    /**
     * Acceptance 1 (the once-053 replay, "exactly once"): an edit arriving
     * while analysisComplete=false no longer vanishes — nothing dispatches
     * DURING the run, and the moment the run completes the deferred window
     * is re-dispatched: exactly ONE restart message, ledger cleared by the
     * shared rebase, and no second replay behind it.
     */
    public function testDeferredEditReplaysExactlyOnceOnCompletion(): void
    {
        [$watcher, $loop, $model, $program] = $this->leg();

        // A run is in flight; its scan found nothing yet.
        $model->viewState->analysisComplete = false;
        $a = $this->createFile('a.php');

        // Poll tick + debounced flush: the window dispatches INTO the busy
        // leg — the defer arm must not restart, must not lose.
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([], $this->pendingMsgs($program), 'no restart while the analysis is in flight');
        $this->assertSame([$a], array_keys($watcher->pendingChanges()), 'the window lives in the deferred ledger');

        // The completion watcher holds while the run is not over, however
        // many wakeups pass.
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([], $this->pendingMsgs($program));

        // Analysis completes: the deferred paths are re-dispatched.
        $model->state->files = [$a]; // what the finished run enumerated
        $model->viewState->analysisComplete = true;
        $loop->firePeriodic();
        $loop->fireTimers();

        $pending = $this->pendingMsgs($program);
        $this->assertCount(1, $pending, 'the dropped window lands as exactly one restart');
        $this->assertInstanceOf(RestartPipelineMsg::class, $pending[0]);
        $this->assertSame(1, $pending[0]->reload);

        // The replay rode the SAME body as a live dispatch: its rebase
        // cleared the ledger (which is also what disarms the watcher).
        $this->assertSame([], $watcher->pendingChanges());

        // ... and stays a one-shot: further wakeups replay nothing more.
        $loop->firePeriodic();
        $loop->fireTimers();
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $this->pendingMsgs($program), 'the window is never replayed twice');
    }

    /**
     * A second pause defers afresh and replays again — the completion
     * watcher is per-window, not a boot-once gadget; reload ids stay
     * strictly sequential across the two cycles.
     */
    public function testSecondPauseReplaysAgainWithNextReloadId(): void
    {
        [$watcher, $loop, $model, $program] = $this->leg();
        $a = $this->createFile('a.php');

        // Cycle 1.
        $model->viewState->analysisComplete = false;
        $loop->firePeriodic();
        $loop->fireTimers();
        $model->state->files = [$a];
        $model->viewState->analysisComplete = true;
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $this->pendingMsgs($program));

        // Cycle 2: the model re-runs (a new file joins the enumeration,
        // the way a live restart re-scans), then a fresh edit lands mid-run.
        $b = $this->createFile('b.php');
        $model->state->files = [$a, $b];
        $model->viewState->analysisComplete = false;
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $this->pendingMsgs($program), 'still nothing dispatched during the pause');
        $this->assertArrayHasKey($b, $watcher->pendingChanges());

        $model->viewState->analysisComplete = true;
        $loop->firePeriodic();
        $loop->fireTimers();

        $pending = $this->pendingMsgs($program);
        $this->assertCount(2, $pending);
        $this->assertSame(2, $pending[1]->reload, 'the second replay rides the next reload id');
        $this->assertSame([], $watcher->pendingChanges());
    }

    /**
     * A live dispatch (idle leg) arms nothing: no completion watcher is
     * left ticking behind a window that already landed, so the cure adds
     * zero loop edges to the normal rhythm.
     */
    public function testLiveDispatchLeavesNoCompletionWatcherArmed(): void
    {
        [$watcher, $loop, $model, $program, $teardown] = $this->leg();
        $a = $this->createFile('a.php');

        // Idle leg = the run before this window is over and enumerated a.php.
        $model->state->files = [$a];
        $model->viewState->analysisComplete = true;

        // The flush dispatches the restart inline (pre-existing
        // behavior, now through the shared body).
        $loop->firePeriodic();
        $loop->fireTimers();
        $pending = $this->pendingMsgs($program);
        $this->assertCount(1, $pending);
        $this->assertSame(1, $pending[0]->reload);
        $this->assertSame([], $watcher->pendingChanges(), 'the live dispatch rebases the ledger away');

        // Nothing armed beyond the backend's own single poll timer, and
        // the teardown is a clean no-op on a never-deferred leg.
        $this->assertSame(1, $loop->countPeriodics(), 'no replay watcher exists without a deferred window');
        $teardown();
        $this->assertSame(1, $loop->countPeriodics());
    }

    /**
     * Teardown contract: an ARMED completion watcher does not survive the
     * leg (the singleton loop must never inherit it — TuiRunner's own
     * timer-teardown law) — after it, completion wakes nothing.
     */
    public function testTeardownDisarmsAPendingReplay(): void
    {
        [$watcher, $loop, $model, $program, $teardown] = $this->leg();
        $a = $this->createFile('a.php');

        $model->viewState->analysisComplete = false;
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([$a], array_keys($watcher->pendingChanges()), 'window deferred');
        $this->assertSame(2, $loop->countPeriodics(), 'completion watcher armed behind the poll timer');

        $teardown();
        $this->assertSame(1, $loop->countPeriodics(), 'the leg owns its watcher away');

        // The run "completes" after the leg is gone: no orphan replay.
        $model->state->files = [$a];
        $model->viewState->analysisComplete = true;
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([], $this->pendingMsgs($program), 'a torn-down leg never replays');
    }
}

/**
 * Self-contained deterministic LoopInterface double — the classes declared
 * inside FileWatcherTest.php / CommandTuiWatchExcludeTest.php are not
 * autoloadable from here (tests autoload is PSR-4, no classmap), so, per
 * those files' own stated convention, this file carries its own
 * collision-free twin — plus the periodic census arm-3/teardown pins read.
 */
final class ReplayTestTimer implements \React\EventLoop\TimerInterface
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

final class ReplayTestLoop implements \React\EventLoop\LoopInterface
{
    /** @var list<ReplayTestTimer> */
    private array $oneShot = [];

    /** @var list<ReplayTestTimer> */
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

    /** Live periodic timers (cancelled ones drop out of the set immediately). */
    public function countPeriodics(): int
    {
        return count($this->periodic);
    }

    public function addTimer($interval, $callback): \React\EventLoop\TimerInterface
    {
        $timer = new ReplayTestTimer((float) $interval, $callback, false);
        $this->oneShot[] = $timer;
        return $timer;
    }

    public function addPeriodicTimer($interval, $callback): \React\EventLoop\TimerInterface
    {
        $timer = new ReplayTestTimer((float) $interval, $callback, true);
        $this->periodic[] = $timer;
        return $timer;
    }

    public function cancelTimer(\React\EventLoop\TimerInterface $timer): void
    {
        if ($timer instanceof ReplayTestTimer) {
            $timer->cancelled = true;
        }
        $this->oneShot = array_values(array_filter(
            $this->oneShot,
            static fn(ReplayTestTimer $t): bool => $t !== $timer,
        ));
        $this->periodic = array_values(array_filter(
            $this->periodic,
            static fn(ReplayTestTimer $t): bool => $t !== $timer,
        ));
    }

    public function futureTick($listener): void {}
    public function addSignal($signal, $listener): void {}
    public function removeSignal($signal, $listener): void {}
    public function addReadStream($stream, $listener): void {}
    public function addWriteStream($stream, $listener): void {}
    public function removeReadStream($stream): void {}
    public function removeWriteStream($stream): void {}
    public function run(): void {}
    public function stop(): void {}
}
