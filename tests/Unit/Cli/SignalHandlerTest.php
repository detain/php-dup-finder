<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Config;
use Phpdup\Cli\SignalHandler;
use Phpdup\Pipeline\Pipeline;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Watch\FileChangeType;
use Phpdup\Watch\WatchRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S75 (php-dup-finder-once-090): the scoped SIGINT contract.
 *
 * Every signal DELIVERY test runs in a forked child so an exit(130) can
 * never kill the phpunit worker, and so a broken contract has to show up
 * as a wrong child exit code (red) instead of collateral damage. The
 * box running CI has pcntl + posix + fork; the skips below are
 * portability statements for pcntl-less machines, never evasions.
 *
 * Arms pinned here, one named test each (red-before-green per the
 * once-S75 brief):
 *   - scope opens (async armed, disposition replaced):
 *       testScopeArmsAsyncAndReplacesDispositionInsideTheScope
 *   - scope closes (async + handler return to as-found — the plan's
 *       literal "pcntl_async_signals(false) after scope, handler
 *       restored" — and the S93 leave-as-found dependency):
 *       testAsyncModeAndHandlerReturnToAsFoundAfterScope
 *   - first press = cooperative sink (state or closure), process lives:
 *       testFirstPressCancelsPipelineStateNotProcess
 *       testFirstPressInvokesClosureSinkExactlyOnce
 *   - second press exits 130 NOW (within one loop iteration, never
 *       after a third press — the old false docblock):
 *       testSecondPressExits130ImmediatelyNotAfterAThird
 *   - press counts are per-scope (the old process-global $count bug):
 *       testPressCountsArePerScopeNotProcessGlobal
 *   - the second press reaps direct children before dying (once-S74
 *       no-orphan-children precedent):
 *       testSecondPressReapsDirectChildrenWithinBound
 *   - the no-/proc fallback SIGKILLs a pool-supplied pid roster before
 *       re-raising, and keeps the adopt shape when no roster was named
 *       (once-179, E-17 — census-probe seam forces the portable leg):
 *       testFallbackPressWithoutProcSigKillsPoolSuppliedPids
 *       testFallbackPressWithoutProcAndProviderKeepsTheAdoptShape
 *   - the TUI layering contract (scope stacked over sugar-core Program's
 *       own arm, entry snapshot gets the last word):
 *       testCaptureEnvironmentGivesTheLastWordOverStackedArms
 *   - restorers are idempotent (double-close safe):
 *       testRestorersAreIdempotentUnderDoubleClose
 *   - the watch gate boots no new pass behind an unwinding loop:
 *       testWatchGateBootsNoNewPassAfterCancelRequest
 */
final class SignalHandlerTest extends TestCase
{
    /**
     * Entry snapshot taken by the once-S93 leave-as-found fence:
     * [pcntl_async_signals() mode, SIGINT disposition] — null on
     * pcntl-less boxes where the fence has nothing to fence.
     *
     * @var null|array{0: bool, 1: int|callable}
     */
    private ?array $s93EntrySignalState = null;

    protected function setUp(): void
    {
        // once-S93 (once-116 'leaves pcntl_async_signals as found'): the
        // class-level fence under the per-test restorers once-S75 landed.
        // Whatever the process enters with — async-signal mode plus the
        // SIGINT disposition — must be exactly what it carries out, and
        // that is asserted for EVERY arm in this file, not just the ones
        // that remember to finally().
        if (
            function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler')
            && defined('SIGINT')
        ) {
            $this->s93EntrySignalState = [
                pcntl_async_signals(),
                pcntl_signal_get_handler(SIGINT),
            ];
        }
    }

    protected function tearDown(): void
    {
        if ($this->s93EntrySignalState === null) {
            return;
        }
        [$entryAsync, $entryHandler] = $this->s93EntrySignalState;
        $this->s93EntrySignalState = null;

        // The verdict is computed from the state AS FOUND, BEFORE the
        // repair — asserting on the repaired value could never fail, and
        // a fence that cannot fail is the exact vacuity this step is here
        // to remove.
        $leakedAsync = pcntl_async_signals() !== $entryAsync;
        $leakedHandler = pcntl_signal_get_handler(SIGINT) !== $entryHandler;
        if ($leakedAsync) {
            pcntl_async_signals($entryAsync);
        }
        if ($leakedHandler) {
            pcntl_signal(SIGINT, $entryHandler);
        }
        $this->assertFalse(
            $leakedAsync,
            'an arm in this file left pcntl_async_signals flipped (once-S93 leave-as-found fence)'
        );
        $this->assertFalse(
            $leakedHandler,
            'an arm in this file left the SIGINT disposition changed (once-S93 leave-as-found fence)'
        );
    }

    private function requireSignals(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_signal_get_handler')
            || !function_exists('pcntl_fork')
            || !function_exists('posix_kill')
            || !function_exists('posix_getpid')
        ) {
            $this->markTestSkipped('pcntl/posix unavailable — signal contract cannot be exercised here');
        }
    }

    /**
     * Run $child in a forked process and reap it. Never returns in the
     * child: whatever code the child reaches with exit() (or the 99
     * fall-through sentinel) is the answer the parent asserts on.
     *
     * @return array{code:?int, signal:?int, elapsed:float}
     */
    private function forkChild(\Closure $child): array
    {
        $before = microtime(true);
        $pid    = pcntl_fork();
        if ($pid === -1) {
            $this->fail('pcntl_fork failed — the contract cannot be observed');
        }
        if ($pid === 0) {
            $child();
            exit(99); // sentinel: the child fell through the contract
        }
        $status = 0;
        pcntl_waitpid($pid, $status);
        return [
            'code'    => pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null,
            'signal'  => pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null,
            'elapsed' => microtime(true) - $before,
        ];
    }

    private function freshState(): PipelineState
    {
        return new PipelineState(Config::defaults([sys_get_temp_dir()]));
    }

    // ── scope opens / closes ───────────────────────────────────────────

    public function testScopeArmsAsyncAndReplacesDispositionInsideTheScope(): void
    {
        $this->requireSignals();

        $file = tempnam(sys_get_temp_dir(), 's75-arm-');
        self::assertIsString($file);

        $outcome = $this->forkChild(function () use ($file): void {
            // Establish — never inherit — the process-global signal
            // environment: full-suite runs walk in with foreign async
            // mode/handlers (the pollution once-090 documents), so the
            // as-found below is the baseline THIS probe set.
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            $entryDisp = pcntl_signal_get_handler(SIGINT);
            $restore   = SignalHandler::install($this->freshState());
            $inAsync   = pcntl_async_signals();
            $inDisp    = pcntl_signal_get_handler(SIGINT);
            $restore();
            file_put_contents($file, json_encode([
                // The child established this baseline (never assumed suite state):
                'entryDefault' => $entryDisp === 0,
                // Inside the scope async dispatch is live and the
                // disposition is OURS (a callable), not the default.
                'inAsync'      => $inAsync === true,
                'inScoped'     => is_callable($inDisp) && !is_int($inDisp),
            ]));
            exit(0);
        });

        $this->assertSame(0, $outcome['code'], 'child completed the arm probe');
        $seen = json_decode((string) file_get_contents($file), true);
        unlink($file);

        $this->assertTrue($seen['entryDefault'], 'baseline established by the child reads back SIG_DFL (int 0)');
        $this->assertTrue($seen['inAsync'], 'install() switches async dispatch on INSIDE the scope');
        $this->assertTrue($seen['inScoped'], 'install() replaces the SIGINT disposition with the scope handler');
    }

    public function testAsyncModeAndHandlerReturnToAsFoundAfterScope(): void
    {
        $this->requireSignals();

        $file = tempnam(sys_get_temp_dir(), 's75-close-');
        self::assertIsString($file);

        $outcome = $this->forkChild(function () use ($file): void {
            // Set, don't assume: suite order can pollute async mode
            // globally (once-090's own finding class). The plan's
            // literal "async false after scope" is probed from a
            // baseline this child owns.
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            $entryAsync = pcntl_async_signals();
            $entryDisp  = pcntl_signal_get_handler(SIGINT);
            $restore    = SignalHandler::install($this->freshState());
            $restore();
            $postAsync = pcntl_async_signals();
            $postDisp  = pcntl_signal_get_handler(SIGINT);
            // A second close must not flip anything again.
            $restore();
            file_put_contents($file, json_encode([
                // The plan's literal acceptance: async mode is FALSE
                // again after the scope closes, and the disposition the
                // caller found is back (S93 depends on this as-found).
                'asyncWasOff'   => $entryAsync === false,
                'asyncRestored' => $postAsync === false,
                'dispRestored'  => $postDisp === $entryDisp,
                'stillRestored' => pcntl_async_signals() === false && pcntl_signal_get_handler(SIGINT) === $entryDisp,
            ]));
            exit(0);
        });

        $this->assertSame(0, $outcome['code'], 'child completed the close probe');
        $seen = json_decode((string) file_get_contents($file), true);
        unlink($file);

        $this->assertTrue($seen['asyncWasOff'], 'baseline established by the child: async off at entry');
        $this->assertTrue($seen['asyncRestored'], 'pcntl_async_signals(false) after scope — the restorer returns async mode to as-found');
        $this->assertTrue($seen['dispRestored'], 'handler restored: the scope leaves the disposition it found');
        $this->assertTrue($seen['stillRestored'], 'idempotent restorer: the second close changes nothing');
    }

    // ── first press: cooperative sink, process lives ───────────────────

    public function testFirstPressCancelsPipelineStateNotProcess(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(function (): void {
            $state   = $this->freshState();
            $restore = SignalHandler::install($state);
            posix_kill(posix_getpid(), SIGINT);
            $cancelled = $state->isCancelled();
            $restore();
            exit($cancelled ? 0 : 91); // 91 = sink never ran
        });

        $this->assertSame(
            0,
            $outcome['code'],
            'first SIGINT cancels PipelineState->cancellation and lets the process live '
            . '(91 = handler never cancelled, 130 = it exited too early, 99 = fell through)'
        );
    }

    public function testFirstPressInvokesClosureSinkExactlyOnce(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(function (): void {
            $hits    = 0;
            $restore = SignalHandler::install(static function (int $signo) use (&$hits): void {
                $hits += $signo === SIGINT ? 1 : 0;
            });
            posix_kill(posix_getpid(), SIGINT);
            $seen = $hits;
            $restore();
            exit($seen === 1 ? 0 : 92); // 92 = sink fired 0 or 2+ times
        });

        $this->assertSame(
            0,
            $outcome['code'],
            'closure sinks receive the first press exactly once, with the signal number '
            . '(92 = wrong fire count, 130 = second-press path fired on a single press)'
        );
    }

    // ── second press: exits now, honestly, and leaves no orphans ───────

    public function testSecondPressExits130ImmediatelyNotAfterAThird(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(function (): void {
            $restore = SignalHandler::install($this->freshState());
            posix_kill(posix_getpid(), SIGINT); // press 1 — cooperative
            posix_kill(posix_getpid(), SIGINT); // press 2 — must never return
            exit(94);                            // 94 = second press did not exit (the old bug)
        });

        $this->assertSame(
            130,
            $outcome['code'],
            'the second SIGINT exits 130 from inside the scope — the old contract died only on a THIRD press (94), the old asyncless shape was killed by signal (signal arm), laundering success would be 0'
        );
        $this->assertNull($outcome['signal'], 'exit 130 is OUR honest code, not an uncaught signal death');
        $this->assertLessThan(2.0, $outcome['elapsed'], 'second press lands within one loop iteration — exit now, not after a delayed stop');
    }

    public function testPressCountsArePerScopeNotProcessGlobal(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(function (): void {
            $a       = $this->freshState();
            $closeA  = SignalHandler::install($a);
            posix_kill(posix_getpid(), SIGINT); // press 1 of scope A
            $closeA();

            $b      = $this->freshState();
            $closeB = SignalHandler::install($b);
            posix_kill(posix_getpid(), SIGINT); // press 1 of scope B — must NOT inherit A's count
            $closeB();

            exit(($a->isCancelled() && $b->isCancelled()) ? 7 : 95); // 95 = a sink missed
        });

        $this->assertSame(
            7,
            $outcome['code'],
            'a fresh scope starts its own press count — with the old process-global counter this child had already spent its first press and died 130 on B press 1 (130), never 7'
        );
    }

    public function testSecondPressReapsDirectChildrenWithinBound(): void
    {
        $this->requireSignals();

        $pidFile = tempnam(sys_get_temp_dir(), 's75-reap-');
        self::assertIsString($pidFile);

        $outcome = $this->forkChild(function () use ($pidFile): void {
            $restore = SignalHandler::install($this->freshState());

            $kid = pcntl_fork();
            if ($kid === -1) {
                exit(97); // fork failure sentinel — parent must notice
            }
            if ($kid === 0) {
                usleep(20_000_000); // 20 s sleeper: outlives every generous bound below
                exit(11);
            }

            file_put_contents($pidFile, json_encode(['h' => posix_getpid(), 'c' => $kid]));
            posix_kill(posix_getpid(), SIGINT);
            posix_kill(posix_getpid(), SIGINT);
            exit(98);
        });

        $this->assertSame(0, $outcome['code'] === 97 ? 97 : 0, 'the helper forked its child (97 = fork failed)');
        $this->assertSame(130, $outcome['code'], 'the armed helper died via the second-press contract');

        $pids = json_decode((string) file_get_contents($pidFile), true);
        unlink($pidFile);
        self::assertIsArray($pids);
        $kid = (int) $pids['c'];

        // The helper exited already; its SIGKILL sweep + bounded drain ran
        // before that exit. Census the orphan window NOW.
        $deadline = microtime(true) + 2.0;
        $alive    = true;
        while (microtime(true) < $deadline) {
            $alive = posix_kill($kid, 0);
            if (!$alive) {
                break;
            }
            usleep(10_000);
        }

        $this->assertFalse(
            $alive,
            'no-orphan-children (once-S74 precedent): the second press must SIGKILL direct children '
            . 'before exit — the 20 s sleeper is still alive after 2 s, so the sweep never ran'
        );

        // Do not reap the (already dead) kid ourselves twice; harmless if gone.
        if (function_exists('pcntl_waitpid')) {
            $status = 0;
            pcntl_waitpid($kid, $status, WNOHANG);
        }
    }

    /**
     * E-17 (php-dup-finder-once-179): the no-/proc second press is no
     * longer purely self-directed — a scope that supplied a childPids
     * provider gets its pool children SIGKILLed best-effort BEFORE the
     * fallback re-raise. The census probe seam forces the fallback leg on
     * this Linux box; SIGTERM presses ride armTermination so the same test
     * also pins TERM reaching the reaper through the portable branch.
     * (Red-before-green: pre-E-17 this branch SIGKILLed nothing — the kid
     * below survived the whole exchange and the assertion on its death
     * could only fail.)
     */
    public function testFallbackPressWithoutProcSigKillsPoolSuppliedPids(): void
    {
        $this->requireSignals();
        if (!defined('SIGTERM')) {
            $this->markTestSkipped('SIGTERM undefined — no TERM-press surface here');
        }

        $pidFile = tempnam(sys_get_temp_dir(), 'e17-fb-');
        self::assertIsString($pidFile);

        try {
            $outcome = $this->forkChild(function () use ($pidFile): void {
                SignalHandler::setProcCensusProbe(static fn (): bool => false);

                $kid = -1;
                $restore = SignalHandler::install(
                    $this->freshState(),
                    armTermination: true,
                    childPids: static function () use (&$kid): array {
                        return [$kid];
                    },
                );

                $forked = pcntl_fork();
                if ($forked === -1) {
                    $restore();
                    SignalHandler::setProcCensusProbe(null);
                    exit(97); // fork failure sentinel — parent must notice
                }
                if ($forked === 0) {
                    usleep(20_000_000); // 20 s sleeper: outlives every generous bound below
                    exit(11);
                }
                $kid = $forked;

                file_put_contents($pidFile, json_encode(['c' => $kid]));
                posix_kill(posix_getpid(), SIGTERM);
                posix_kill(posix_getpid(), SIGTERM);
                $restore();
                SignalHandler::setProcCensusProbe(null);
                exit(98);
            });
        } finally {
            SignalHandler::setProcCensusProbe(null);
        }

        $this->assertSame(0, $outcome['code'] === 97 ? 97 : 0, 'the helper forked its child (97 = fork failed)');
        $this->assertSame(
            2,
            $outcome['signal'],
            'the forced no-/proc fallback still dies by re-raised SIGINT — shell-reported 130 (signal 2 here)'
        );

        $pids = json_decode((string) file_get_contents($pidFile), true);
        unlink($pidFile);
        self::assertIsArray($pids);
        $kid = (int) $pids['c'];

        // The helper died via the re-raise; the provider sweep ran in the
        // same dispatch, BEFORE it. Census the orphan window now.
        $deadline = microtime(true) + 2.0;
        $alive    = true;
        while (microtime(true) < $deadline) {
            $alive = posix_kill($kid, 0);
            if (!$alive) {
                break;
            }
            usleep(10_000);
        }

        $this->assertFalse(
            $alive,
            'once-179: the no-/proc second press must SIGKILL the pool-supplied pids before '
            . 're-raising — the 20 s sleeper is still alive after 2 s, so the sweep never ran'
        );

        if (function_exists('pcntl_waitpid')) {
            $status = 0;
            pcntl_waitpid($kid, $status, WNOHANG);
        }
    }

    /**
     * once-179 non-vacuity counterpart: with NO provider the fallback is
     * byte-identical to the shipped once-S13 shape — re-raise and let init
     * adopt. This test is only meaningful beside the sweep test above: it
     * proves that test's kid died from the provider list, not from some
     * blanket census on the fallback leg (the fallback cannot enumerate —
     * that is the whole premise).
     */
    public function testFallbackPressWithoutProcAndProviderKeepsTheAdoptShape(): void
    {
        $this->requireSignals();

        $pidFile = tempnam(sys_get_temp_dir(), 'e17-fbn-');
        self::assertIsString($pidFile);

        try {
            $outcome = $this->forkChild(function () use ($pidFile): void {
                SignalHandler::setProcCensusProbe(static fn (): bool => false);
                $restore = SignalHandler::install($this->freshState());

                $kid = pcntl_fork();
                if ($kid === -1) {
                    $restore();
                    SignalHandler::setProcCensusProbe(null);
                    exit(97);
                }
                if ($kid === 0) {
                    usleep(20_000_000);
                    exit(11);
                }

                file_put_contents($pidFile, json_encode(['c' => $kid]));
                posix_kill(posix_getpid(), SIGINT);
                posix_kill(posix_getpid(), SIGINT);
                $restore();
                SignalHandler::setProcCensusProbe(null);
                exit(98);
            });
        } finally {
            SignalHandler::setProcCensusProbe(null);
        }

        $this->assertSame(0, $outcome['code'] === 97 ? 97 : 0, 'the helper forked its child (97 = fork failed)');
        $this->assertSame(2, $outcome['signal'], 'the provider-less fallback re-raises SIGINT exactly as shipped');

        $pids = json_decode((string) file_get_contents($pidFile), true);
        unlink($pidFile);
        self::assertIsArray($pids);
        $kid = (int) $pids['c'];

        // Immediate census: with no roster to sweep, the sleeper must be
        // ALIVE (init adopted it). Then clean it up — fleet hygiene, this
        // is OUR orphan by construction.
        $this->assertTrue(
            posix_kill($kid, 0),
            'once-179 belt: a provider-less scope must not touch children it never named — '
            . 'the sweep is provider-list driven, not a blanket kill'
        );
        @posix_kill($kid, SIGKILL);
        if (function_exists('pcntl_waitpid')) {
            $status = 0;
            pcntl_waitpid($kid, $status, WNOHANG);
        }
    }

    // ── the TUI layering surface ───────────────────────────────────────

    public function testCaptureEnvironmentGivesTheLastWordOverStackedArms(): void
    {
        $this->requireSignals();

        $entryDisp  = pcntl_signal_get_handler(SIGINT);
        $entryAsync = pcntl_async_signals();

        $foreign = static function (): void {
        }; // stands in for sugar-core Program's arm

        try {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);

            // The TuiRunner sequence: snapshot at method entry, BEFORE the
            // program installs its own cooperative arm + async mode.
            $outer = SignalHandler::captureEnvironment();

            pcntl_signal(SIGINT, $foreign);   // Program::run() arming...
            pcntl_async_signals(true);         // ...and its async switch

            $scoped = SignalHandler::install($this->freshState()); // first-tick timer scope

            $this->assertTrue(pcntl_async_signals(), 'the stacked scope owns async while open');
            $this->assertNotSame($foreign, pcntl_signal_get_handler(SIGINT), 'the stacked scope displaces the foreign arm');

            $scoped();
            $this->assertSame($foreign, pcntl_signal_get_handler(SIGINT), 'stacked scope unwinds to the arm it covered (LIFO)');
            $this->assertTrue(pcntl_async_signals(), 'inner scope returns async to what the foreign owner had set');

            $outer();
            $this->assertSame(0, pcntl_signal_get_handler(SIGINT), 'the entry snapshot — last word — returns the disposition its call site walked into (TuiRunner: exactly what Command saw)');
            $this->assertSame(false, pcntl_async_signals(), 'and its async mode too (the S93 leave-as-found dependency)');
        } finally {
            pcntl_signal(SIGINT, is_int($entryDisp) ? $entryDisp : SIG_DFL);
            pcntl_async_signals($entryAsync);
        }
    }

    public function testRestorersAreIdempotentUnderDoubleClose(): void
    {
        $this->requireSignals();

        $entryDisp  = pcntl_signal_get_handler(SIGINT);
        $entryAsync = pcntl_async_signals();

        try {
            $scoped = SignalHandler::install($this->freshState());
            $scoped();

            // A late second close must be a true no-op — it may never
            // replay its restoration over state the caller re-armed in
            // between (an unguarded restorer would clobber this foreign
            // arm back to the scope's as-found values).
            pcntl_signal(SIGINT, static function (): void {
            });
            pcntl_async_signals(true);
            $foreignDisp  = pcntl_signal_get_handler(SIGINT);
            $scoped();
            $this->assertSame($foreignDisp, pcntl_signal_get_handler(SIGINT), 'a re-called install restorer is inert — it does not overwrite a later foreign arm');
            $this->assertTrue(pcntl_async_signals(), '...and leaves async mode where the caller put it');
            pcntl_async_signals($entryAsync);
            pcntl_signal(SIGINT, is_int($entryDisp) ? $entryDisp : SIG_DFL);

            $outer = SignalHandler::captureEnvironment();
            $outer();
            $outer();
            $this->assertSame($entryDisp, pcntl_signal_get_handler(SIGINT), 're-calling the capture restorer changes nothing further');
        } finally {
            pcntl_signal(SIGINT, is_int($entryDisp) ? $entryDisp : SIG_DFL);
            pcntl_async_signals($entryAsync);
        }
    }

    // ── the watch gate (run()-side leg, observable without the loop) ───

    public function testWatchGateBootsNoNewPassAfterCancelRequest(): void
    {
        // A NARROW fixture root — the watcher resyncs its own enumeration
        // and sys_get_temp_dir() would walk every lane tree under /tmp.
        $root = sys_get_temp_dir() . '/s75-watchgate-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);

        $built  = 0;
        $runner = new WatchRunner(
            new Pipeline([]),
            static function () use (&$built, $root): PipelineState {
                $built++;
                return new PipelineState(Config::defaults([$root]));
            },
            new BufferedOutput(),
            new NullLogger(),
            $root,
        );

        // Gate closed: an event boots exactly one pass (baseline so the
        // pin below cannot pass vacuously on a dead counter).
        $runner->handleChange('a.php', FileChangeType::Modified, []);
        $this->assertSame(1, $built, 'uncancelled events dispatch normally (probe sanity)');

        // The once-S75 sink sets this on the first press while the loop is
        // unwinding; no NEW pass may boot behind it.
        $gate = new \ReflectionProperty(WatchRunner::class, 'cancelRequested');
        $gate->setAccessible(true);
        $gate->setValue($runner, true);

        $runner->handleChange('b.php', FileChangeType::Modified, []);
        $this->assertSame(
            1,
            $built,
            'after cancelRequested the watch gate boots no new pass — without the early return this is 2'
        );
        rmdir($root);
    }
}
