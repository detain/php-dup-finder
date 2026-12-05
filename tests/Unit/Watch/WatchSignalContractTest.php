<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

use Phpdup\Cli\Config;
use Phpdup\Cli\SignalHandler;
use Phpdup\Pipeline\Pipeline;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Watch\WatchRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S13 (php-dup-finder-once-032/152/153): the watch signal contract.
 *
 * Three legs, one family:
 *   - once-152 — SIGTERM in the boot window. SignalHandler::install()
 *       with armTermination:true puts SIGTERM on the SAME press-counting
 *       closure as SIGINT, so a kill -TERM before (or between) the loop's
 *       own listeners exist unwinds cooperatively instead of raw-dying
 *       the parent with the pool already forked. Pinned at the class seam
 *       (T1/T2), at the WatchRunner boot seam (T3), and end-to-end by the
 *       spawn legs' teardown posture.
 *   - once-153 — teardown symmetry. Every loop addSignal(INT/TERM) gets
 *       its removeSignal in the finally, so two sequential watch programs
 *       in one process leave no listeners on the singleton loop's
 *       SignalsHandler (census via reflection — the observable seam).
 *   - once-032 — all three reproduction routes honor SIGINT: direct
 *       kill -INT, `timeout -s INT`, and a Ctrl-C-shaped process-group
 *       delivery (setsid leader + kill(-pgid, 2), exactly what a terminal
 *       VINTR sends to the foreground group). Each spawns the real
 *       bin/phpdup and asserts the documented exit-0 + stopping line.
 *
 * Delivery tests run in forked children (SignalHandlerTest idiom): an
 * exit(130) can never kill the phpunit worker, a broken contract shows up
 * as a wrong child code instead of collateral damage, and pcntl_alarm(20)
 * caps a wedged child by signal (red) instead of hanging the suite. The
 * signal numbers are raw POSIX ints per the ServeCommand reaping doctrine
 * — this file must load on pcntl-less boxes to report its skips, so no
 * SIGINT/SIGTERM constants appear anywhere below.
 */
final class WatchSignalContractTest extends TestCase
{
    /** Raw POSIX numbers (ext-pcntl constants not required at load time). */
    private const SIGNAL_INT = 2;
    private const SIGNAL_TERM = 15;

    private const STOPPING_LINE = 'watch mode stopping';

    /**
     * @return null|array{0: bool, 1: int|callable, 2: int|callable}
     */
    private ?array $entrySignalState = null;

    protected function setUp(): void
    {
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal_get_handler')) {
            $this->entrySignalState = [
                pcntl_async_signals(),
                pcntl_signal_get_handler(self::SIGNAL_INT),
                pcntl_signal_get_handler(self::SIGNAL_TERM),
            ];
        }
    }

    protected function tearDown(): void
    {
        if ($this->entrySignalState === null) {
            return;
        }
        [$entryAsync, $entryInt, $entryTerm] = $this->entrySignalState;
        $this->entrySignalState = null;

        // once-S93 leave-as-found fence (SignalHandlerTest precedent): the
        // verdict is computed BEFORE the repair so the fence can actually
        // fail. A leak here means a scope in this file closed over state it
        // does not own.
        $leakedAsync  = pcntl_async_signals() !== $entryAsync;
        $leakedInt    = pcntl_signal_get_handler(self::SIGNAL_INT) !== $entryInt;
        $leakedTerm   = pcntl_signal_get_handler(self::SIGNAL_TERM) !== $entryTerm;
        if ($leakedAsync) {
            pcntl_async_signals($entryAsync);
        }
        if ($leakedInt) {
            pcntl_signal(self::SIGNAL_INT, is_int($entryInt) ? $entryInt : SIG_DFL);
        }
        if ($leakedTerm) {
            pcntl_signal(self::SIGNAL_TERM, is_int($entryTerm) ? $entryTerm : SIG_DFL);
        }
        $this->assertFalse($leakedAsync || $leakedInt || $leakedTerm, 'an arm in this file left the signal environment changed');
    }

    private function requireSignals(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_signal_get_handler')
            || !function_exists('pcntl_fork')
            || !function_exists('pcntl_waitpid')
            || !function_exists('posix_kill')
            || !function_exists('posix_getpid')
        ) {
            $this->markTestSkipped('pcntl/posix unavailable — signal contract cannot be exercised here');
        }
    }

    /**
     * Forked-child harness (SignalHandlerTest::forkChild lineage) with a
     * hard cap: the child sets pcntl_alarm(20) as its first act, so a
     * contract that wedges Loop::run() dies by SIGALRM (the parent sees
     * signal 14 and the assertion goes red) instead of hanging the suite.
     *
     * @return array{code:?int, signal:?int}
     */
    private function forkChild(\Closure $child): array
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->fail('pcntl_fork failed — the contract cannot be observed');
        }
        if ($pid === 0) {
            pcntl_alarm(20);
            $child();
            exit(99); // sentinel: the child fell through the contract
        }
        $status = 0;
        pcntl_waitpid($pid, $status);
        return [
            'code'   => pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null,
            'signal' => pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null,
        ];
    }

    /**
     * The singleton loop's listener census for the two watch signals —
     * the observable seam acceptance 3 names. StreamSelectLoop keeps its
     * SignalsHandler private; reflection is the only honest read.
     *
     * @return array{int: int, term: int}
     */
    private function loopSignalCounts(): array
    {
        $loop = Loop::get();
        $prop = new \ReflectionProperty($loop, 'signals');
        $prop->setAccessible(true);
        /** @var object $handler */
        $handler = $prop->getValue($loop);
        return [
            'int'  => $handler->count(self::SIGNAL_INT),
            'term' => $handler->count(self::SIGNAL_TERM),
        ];
    }

    private function freshState(string $root): PipelineState
    {
        return new PipelineState(Config::defaults([$root]));
    }

    /**
     * The pcntl disposition as a JSON-safe token: the int code (0 = DFL)
     * or an honest 'armed' marker — encoding a live callable would throw
     * before the census assertion can even report the breakage.
     */
    private static function dispositionCode(int $signal): int|string
    {
        $disp = pcntl_signal_get_handler($signal);
        return is_int($disp) ? $disp : 'armed';
    }

    // ── once-152: the SignalHandler-side arm ───────────────────────────

    public function testArmTerminationPutsSigtermOnTheSameSink(): void
    {
        $this->requireSignals();
        $file = tempnam(sys_get_temp_dir(), 's13-arm-');
        self::assertIsString($file);

        $outcome = $this->forkChild(function () use ($file): void {
            // Establish — never inherit — the baseline (suite order can
            // carry foreign dispositions, the once-090 pollution class).
            pcntl_signal(self::SIGNAL_INT, SIG_DFL);
            pcntl_signal(self::SIGNAL_TERM, SIG_DFL);
            pcntl_async_signals(false);

            $state   = new PipelineState(Config::defaults([sys_get_temp_dir()]));
            $restore = SignalHandler::install($state, armTermination: true);
            $armed   = is_callable(pcntl_signal_get_handler(self::SIGNAL_TERM));
            posix_kill(posix_getpid(), self::SIGNAL_TERM); // press 1 — cooperative
            $sunk    = $state->isCancelled();
            $restore();
            $termAfter = pcntl_signal_get_handler(self::SIGNAL_TERM);
            file_put_contents($file, json_encode([
                'armed'     => $armed,
                'sunk'      => $sunk,
                // Reaching the write at all is the alive leg: an unarmed
                // SIGTERM would have killed the child before it.
                'alive'     => true,
                'restored'  => is_int($termAfter) && $termAfter === 0, // SIG_DFL again
            ]));
            exit(0);
        });

        $this->assertSame(0, $outcome['code'], 'child completed the arm probe (signal 15 here = TERM was never armed and raw-killed the child, the once-152 death)');
        $seen = json_decode((string) file_get_contents($file), true);
        unlink($file);
        self::assertIsArray($seen);
        $this->assertTrue($seen['armed'], 'armTermination:true replaces the SIGTERM default disposition inside the scope');
        $this->assertTrue($seen['sunk'], 'the first SIGTERM press runs the cooperative sink');
        $this->assertTrue($seen['alive'], 'a single SIGTERM press leaves the process alive (graceful, not a raw death)');
        $this->assertTrue($seen['restored'], 'the restorer returns the SIGTERM disposition to as-found');
    }

    public function testTerminationPressesShareTheReaperAndExit130(): void
    {
        $this->requireSignals();
        $pidFile = tempnam(sys_get_temp_dir(), 's13-reap-');
        self::assertIsString($pidFile);

        $outcome = $this->forkChild(function () use ($pidFile): void {
            $restore = SignalHandler::install($this->freshState(sys_get_temp_dir()), armTermination: true);

            $kid = pcntl_fork();
            if ($kid === -1) {
                exit(97);
            }
            if ($kid === 0) {
                usleep(20_000_000); // 20 s sleeper: outlives every bound below
                exit(11);
            }

            file_put_contents($pidFile, json_encode(['c' => $kid]));
            posix_kill(posix_getpid(), self::SIGNAL_TERM); // press 1 — cooperative
            posix_kill(posix_getpid(), self::SIGNAL_TERM); // press 2 — must never return
            exit(98); // reached only if the reaper ignored TERM (the old gap)
        });

        $this->assertSame(130, $outcome['code'], 'the second SIGTERM press exits 130 through the shared closure (98 = press 2 never fired, the once-152 gap; null/signal 15 = raw death)');
        $this->assertNull($outcome['signal'], 'exit 130 is our honest code, not an uncaught SIGTERM');

        $pids = json_decode((string) file_get_contents($pidFile), true);
        unlink($pidFile);
        self::assertIsArray($pids);
        $kid = (int) $pids['c'];

        $deadline = microtime(true) + 2.0;
        $alive    = true;
        while (microtime(true) < $deadline) {
            $alive = posix_kill($kid, 0);
            if (!$alive) {
                break;
            }
            usleep(10_000);
        }
        $this->assertFalse($alive, 'no-orphan-children (once-S74 precedent): the SIGTERM second press must reap direct children before dying too');
        $zStatus = 0;
        pcntl_waitpid($kid, $zStatus, WNOHANG);
    }

    // ── once-152: the WatchRunner boot-window seam ─────────────────────

    public function testBootWindowSigtermStopsRunGracefully(): void
    {
        $this->requireSignals();
        $root = sys_get_temp_dir() . '/s13-boot-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);

        $outcome = $this->forkChild(function () use ($root): void {
            pcntl_signal(self::SIGNAL_INT, SIG_DFL);
            pcntl_signal(self::SIGNAL_TERM, SIG_DFL);
            pcntl_async_signals(false);

            // The finding's exact vector: a SIGTERM landing inside the
            // boot dispatch — the window between the :127 install and the
            // loop listeners — with the pool seam already reachable. The
            // rebuild closure is the boot dispatch's first leg, so the
            // self-kill fires squarely in that window.
            $first = true;
            $runner = new WatchRunner(
                new Pipeline([]),
                static function () use ($root, &$first): PipelineState {
                    if ($first) {
                        $first = false;
                        posix_kill(posix_getpid(), self::SIGNAL_TERM);
                    }
                    return new PipelineState(Config::defaults([$root]));
                },
                new BufferedOutput(),
                new NullLogger(),
                $root,
            );
            exit($runner->run()); // 0 = graceful stop-and-return, the contract
        });

        $this->assertSame(0, $outcome['code'], 'run() returns 0 after a SIGTERM taken during boot (null + signal 15 = the raw-death orphan vector once-152 documents)');
        $this->assertNull($outcome['signal'], 'the boot-window SIGTERM is handled, not a signal death');
        rmdir($root);
    }

    // ── once-153: teardown symmetry on the singleton loop ──────────────

    public function testSequentialRunsLeaveNoSignalListenersOnSingletonLoop(): void
    {
        $this->requireSignals();
        $file = tempnam(sys_get_temp_dir(), 's13-leak-');
        self::assertIsString($file);

        // The runner roots must EXIST: FileWatcher's enumeration walks them
        // at boot and a missing root is a degraded-census note, not a skip.
        $rootA = sys_get_temp_dir() . '/s13-leak-a-' . bin2hex(random_bytes(4));
        $rootB = sys_get_temp_dir() . '/s13-leak-b-' . bin2hex(random_bytes(4));
        mkdir($rootA, 0o777, true);
        mkdir($rootB, 0o777, true);

        $outcome = $this->forkChild(function () use ($file, $rootA, $rootB): void {
            // Materialize the loop singleton BEFORE establishing the
            // baseline: StreamSelectLoop's constructor flips
            // pcntl_async_signals(true) as a third-party arm, and the
            // scope-restoration census below must be measured against the
            // environment the watch scopes actually walk into — not a
            // flip that happens mid-test by touching the loop first.
            Loop::get();
            pcntl_signal(self::SIGNAL_INT, SIG_DFL);
            pcntl_signal(self::SIGNAL_TERM, SIG_DFL);
            pcntl_async_signals(false);

            $makeRunner = static function (string $root): WatchRunner {
                return new WatchRunner(
                    new Pipeline([]),
                    static function () use ($root): PipelineState {
                        return new PipelineState(Config::defaults([$root]));
                    },
                    new BufferedOutput(),
                    new NullLogger(),
                    $root,
                );
            };

            // Each run is ended the honest way: a loop timer presses
            // SIGINT while Loop::run() blocks, the scope sink funnels it
            // through $stop, the loop unwinds and run() returns.
            Loop::addTimer(0.25, static function (): void {
                posix_kill(posix_getpid(), self::SIGNAL_INT);
            });
            $code1 = $makeRunner($rootA)->run();
            $census1 = $this->loopSignalCounts();

            Loop::addTimer(0.25, static function (): void {
                posix_kill(posix_getpid(), self::SIGNAL_INT);
            });
            $code2 = $makeRunner($rootB)->run();
            $census2 = $this->loopSignalCounts();

            file_put_contents($file, json_encode([
                'code1'   => $code1,
                'census1' => $census1,
                'code2'   => $code2,
                'census2' => $census2,
                'dispInt'  => self::dispositionCode(self::SIGNAL_INT),
                'dispTerm' => self::dispositionCode(self::SIGNAL_TERM),
                'async'   => pcntl_async_signals(),
            ]));
            exit(0);
        });

        $this->assertSame(0, $outcome['code'], 'both watch programs ran to completion in one child');
        $seen = json_decode((string) file_get_contents($file), true);
        unlink($file);
        self::assertIsArray($seen);

        $this->assertSame(0, $seen['code1'], 'first run() returns the graceful 0');
        $this->assertSame(
            ['int' => 0, 'term' => 0],
            $seen['census1'],
            'after run 1 the singleton loop holds NO leftover SIGINT/SIGTERM listeners (once-153: the old code left both $stop closures registered forever)'
        );
        $this->assertSame(0, $seen['code2'], 'second run() returns the graceful 0 too');
        $this->assertSame(
            ['int' => 0, 'term' => 0],
            $seen['census2'],
            'after run 2 the census is still zero — repeated watch programs neither grow nor strand listeners'
        );
        $this->assertSame(0, $seen['dispInt'], 'SIGINT disposition is back at the child baseline (SIG_DFL = int 0)');
        $this->assertSame(0, $seen['dispTerm'], 'SIGTERM disposition is back at the child baseline');
        $this->assertFalse($seen['async'], 'async dispatch mode is back at the child baseline');
        @rmdir($rootA);
        @rmdir($rootB);
    }

    // ── once-032: the three reproduction routes, real process ──────────

    /**
     * @return array{exit: ?int, combined: string, timedOut: bool}
     */
    private function spawnWatch(string $route): array
    {
        $bin = dirname(__DIR__, 3) . '/bin/phpdup';
        $this->assertFileExists($bin, 'the spawn legs need the real entrypoint');

        $fix  = sys_get_temp_dir() . '/s13-' . $route . '-' . bin2hex(random_bytes(4));
        mkdir($fix . '/src', 0o777, true);
        file_put_contents($fix . '/src/a.php', "<?php\nfunction s13_fixture(): int\n{\n    return 1;\n}\n");
        $cache = $fix . '/cache';
        $cfg   = $fix . '/cfg.json';
        mkdir($cache, 0o775, true);
        file_put_contents($cfg, (string) json_encode(['cache_dir' => $cache]));
        $cleanup = static function () use ($fix): void {
            if (!is_dir($fix)) {
                return;
            }
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($fix, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($fix);
        };
        register_shutdown_function($cleanup);

        $args = ['analyze', $fix, '--watch', '--plain', '-c', $cfg];
        $cmd  = match ($route) {
            // The finding's literal route 2: timeout fires its INT at the
            // 5 s mark, comfortably after the announce leg (bounded at
            // 4.5 s below), so the signal lands on the idle loop — the
            // exact window once-032 had ignoring SIGINT.
            'timeout' => array_merge(['timeout', '-s', 'INT', '5'], [PHP_BINARY, $bin], $args),
            // setsid puts the child in its own session with pid == pgid
            // (exec, no fork, because proc_open's child is not a leader),
            // which is what the kill(-pid) Ctrl-C shape below requires.
            'pgrp'    => array_merge(['setsid'], [PHP_BINARY, $bin], $args),
            default   => array_merge([PHP_BINARY, $bin], $args),
        };

        $proc = proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3)
        );
        $this->assertIsResource($proc, 'proc_open refused the watch spawn');

        $pid = proc_get_status($proc)['pid'];
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        // Wait for the boot announce — proof the process is IN the idle
        // loop before the signal (delivering INT mid-boot would test the
        // boot arm, which legs T1-T3 pin on purpose instead).
        $combined = '';
        $deadline = microtime(true) + 4.5;
        while (microtime(true) < $deadline && !str_contains($combined, 'watching')) {
            $combined .= (string) fread($pipes[1], 4096);
            $combined .= (string) fread($pipes[2], 4096);
            if (!proc_get_status($proc)['running']) {
                break; // died before ever announcing — the assertions below report it
            }
            usleep(20_000);
        }

        // The signal itself, per route — all three must be HONORED.
        if ($route === 'pgrp') {
            // Interactive Ctrl-C shape: the terminal VINTR path sends
            // SIGINT to the whole foreground PROCESS GROUP, so the kill
            // targets -pid (the group), not one process.
            $this->assertSame(1, (int) posix_kill(-$pid, self::SIGNAL_INT), 'Ctrl-C-shaped group kill reached the session');
        } elseif ($route === 'kill') {
            $this->assertSame(1, (int) posix_kill($pid, self::SIGNAL_INT), 'kill -INT leg reached the process');
        }
        // 'timeout' arms nothing: its own timer is the sender.

        // Bound the wait-for-exit so a refusal to stop is a red, never a hang.
        $deadline = microtime(true) + 12.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
            $combined .= (string) fread($pipes[1], 4096);
            $combined .= (string) fread($pipes[2], 4096);
            usleep(20_000);
        }
        $status   = proc_get_status($proc);
        $timedOut = $status['running'];
        if ($timedOut) {
            proc_terminate($proc, 9);
        }
        $combined .= (string) stream_get_contents($pipes[1]);
        $combined .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = $timedOut ? null : proc_close($proc);
        $cleanup();
        return ['exit' => $exit, 'combined' => $combined, 'timedOut' => $timedOut];
    }

    public function testKillIntStopsRealWatchProcess(): void
    {
        $this->requireSignals();
        $result = $this->spawnWatch('kill');
        $this->assertFalse($result['timedOut'], 'direct kill -INT stopped the process within the bound (once-032: the finding had it stay running)');
        $this->assertStringContainsString('watching', $result['combined'], 'the spawn really entered watch mode');
        $this->assertStringContainsString(self::STOPPING_LINE, $result['combined'], 'the SIGINT ran the same $stop closure as SIGTERM');
        $this->assertSame(0, $result['exit'], 'the graceful SIGINT teardown returns the documented 0 (WatchRunner class head)');
    }

    public function testTimeoutSigIntStopsRealWatchProcess(): void
    {
        $this->requireSignals();
        if (!$this->binaryExists('timeout')) {
            $this->markTestSkipped('timeout(1) unavailable — reproduction route cannot be exercised');
        }
        $result = $this->spawnWatch('timeout');
        $this->assertFalse($result['timedOut'], 'timeout -s INT stopped the process (once-032 route 2)');
        $this->assertStringContainsString(self::STOPPING_LINE, $result['combined'], 'the timer-delivered SIGINT ran the graceful stop');
        $this->assertSame(124, $result['exit'], 'timeout(1) reports 124 once its INT was honored (the same code shape for a SIGKILL escalation is impossible without -k, so 124 + the stopping line = the INT did the work)');
    }

    public function testCtrlCShapedGroupSignalStopsRealWatchProcess(): void
    {
        $this->requireSignals();
        if (!$this->binaryExists('setsid')) {
            $this->markTestSkipped('setsid(1) unavailable — foreground-group route cannot be exercised');
        }
        $result = $this->spawnWatch('pgrp');
        $this->assertFalse($result['timedOut'], 'a Ctrl-C-shaped SIGINT to the foreground group stopped the process (once-032 route 1, the interactive leg)');
        $this->assertStringContainsString(self::STOPPING_LINE, $result['combined'], 'the group-delivered SIGINT ran the graceful stop');
        $this->assertSame(0, $result['exit'], 'and the documented exit-0 contract holds under the interactive delivery shape');
    }

    private function binaryExists(string $binary): bool
    {
        $out = @shell_exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null');
        return is_string($out) && trim($out) !== '';
    }
}
