<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Watch;

use PHPUnit\Framework\TestCase;

/**
 * TUI-06 (once-S196 / php-dup-finder-once-223) pins: `--watch --tui` exits
 * with the FINAL pass's code — a halt in the last pass no longer rides out
 * as success.
 *
 * The bug: runWatchTui()'s tail returned TuiRunner::runWatchProgram()'s
 * historical graceful-stop status, a constant 0, so a watch session left
 * halted at stop time still scored exit 0. The cure reads the halt through
 * the ONE TUI exit authority, PhpdupModel::exitCode() (once-S07 grammar:
 * halted pass = runtime error = 1, clean/never-halted = 0) — the same tail
 * runWithModel() returns through. beginRun() clears pipelineError on every
 * restart, so the read is exactly the final pass's code.
 *
 * Signal codes never pass through this return and are not re-derived here
 * (f137 coordination): the second SIGINT press exits 130 inside
 * SignalHandler itself (once-S75 contract); the first press stops
 * cooperatively and lands on the pinned clean path.
 *
 * Driving idiom: the real runWatchTui() tail cannot run in-process (one
 * STDIN per test run — the same law that made TuiRunnerTest's S98 pin a
 * subprocess), so each pin boots a child that enters the private seam via
 * reflection (the CommandWatchReplayTest convention: drive leg internals
 * where they live) over piped stdio, with a live model whose pass halts
 * (generator throws) or completes clean (generator returns). The HALT pin
 * is marker-gated: 'q' is written only after the child's rendered bytes
 * carry the halt message — proof pipelineError was set BEFORE the quit, so
 * the cooperative-stop race of driveLiveTui's fixed-delay timer cannot
 * flake the nonzero assertion. The child echoes 'WEXIT:<code>' on stderr
 * and exits with the seam's return, so the pin asserts the exit VALUE (1),
 * not just != 0.
 *
 * Mutation reading: revert the tail to the bare constant-0 return and the
 * halt pin reddens (child exits 0, WEXIT:0, proc status 0); the clean pin
 * stays green either way — that is the contract's regression direction:
 * genuine success keeps exit 0. Remove the pipelineError clear in
 * PhpdupModel::beginRun() instead and the third pin reddens (the halted
 * latch survives the restart, WEXIT:1 where the pin asserts WEXIT:0) while
 * both single-pass pins stay green — neither ever exercises the clear. That
 * is the stale-halt leak once-223 must not re-grow: a halt in an EARLIER
 * pass must never leak into the exit read of a clean FINAL pass.
 *
 * The restart pin walks the whole session shape the two single-pass pins
 * each freeze one frame of: pass 1 halts, a real file event in the scan
 * root drives the leg's own FileWatcher consumer into a real
 * RestartPipelineMsg (arm provenance: CommandWatchReplayTest pins the
 * consumer in isolation; here it runs as built, so the halt → restart →
 * clean → stop composition is proven end-to-end through the command tail),
 * pass 2 completes clean, the cooperative quit then reads exit 0.
 */
final class CommandWatchExitTest extends TestCase
{
    private const HALT_MARKER  = 'S196HALTSEAM';
    private const PASS2_MARKER = 'S196PASS2DONE';

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_s196_test_' . uniqid('', true);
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

    public function testFinalPassHaltExitsWithThePassCodeNotZero(): void
    {
        [$exit, $stdout, $stderr] = $this->driveWatchTuiChild(halt: true);

        $this->assertStringContainsString(
            self::HALT_MARKER,
            $stdout,
            'the halt was on screen before the cooperative quit',
        );
        $this->assertStringContainsString('WEXIT:1', $stderr, 'runWatchTui returned 1 — the final pass code');
        $this->assertSame(1, $exit, 'a watch session ending on a halted pass exits 1, never 0');
    }

    public function testCleanUserStopStillExitsZero(): void
    {
        [$exit, $stdout, $stderr] = $this->driveWatchTuiChild(halt: false);

        $this->assertStringNotContainsString(
            self::HALT_MARKER,
            $stdout,
            'the clean leg never halts',
        );
        $this->assertStringContainsString('WEXIT:0', $stderr, 'runWatchTui returned 0 on the graceful stop');
        $this->assertSame(0, $exit, 'the once-223 cure must not move genuine success off exit 0');
    }

    public function testHaltedFirstPassDoesNotLeakIntoCleanPassExitCode(): void
    {
        [$exit, $stdout, $stderr] = $this->driveWatchTuiRestartChild();

        $this->assertStringContainsString(
            self::HALT_MARKER,
            $stdout,
            'pass one halted on screen before the restart was armed',
        );
        $this->assertStringContainsString(
            self::PASS2_MARKER,
            $stderr,
            'the watcher-driven restart ran a second pass that completed clean',
        );
        $this->assertStringContainsString(
            'WEXIT:0',
            $stderr,
            'runWatchTui returned 0 — beginRun() cleared the halt, the final pass owns the code',
        );
        $this->assertSame(0, $exit, 'a halt earlier in the session must not leak into a clean final pass exit');
    }

    /**
     * Boot a child process that enters the private runWatchTui() seam with a
     * live model built through buildLiveModel (iterator factory adopting the
     * seed pair — once-S72 posture), send the cooperative 'q' once the leg
     * is observably in its end state, and return (exitCode, stdout, stderr).
     *
     * @return array{0:int,1:string,2:string}
     */
    private function driveWatchTuiChild(bool $halt): array
    {
        $root   = dirname(__DIR__, 3);
        $marker = self::HALT_MARKER;
        $body   = $halt
            ? 'yield \Phpdup\Pipeline\Stage::Scanning;' . "\n"
                . '        throw new \RuntimeException(' . var_export($marker, true) . ');'
            : 'yield \Phpdup\Pipeline\Stage::Scanning;';

        $child = '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . var_export($root . '/vendor/autoload.php', true) . ';' . "\n"
            . '$config = new Phpdup\\Cli\\Config(paths: [' . var_export($this->tmpDir, true) . '], exclude: []);' . "\n"
            . '$factory = static function () use ($config): array {' . "\n"
            . '    $gen = (static function (): \Generator {' . "\n"
            . '        ' . $body . "\n"
            . '    })();' . "\n"
            . '    return [$gen, new Phpdup\\Pipeline\\PipelineState($config)];' . "\n"
            . '};' . "\n"
            . '$model = (new Phpdup\\Tui\\TuiRunner())->buildLiveModel(' . var_export('plain', true) . ', $factory);' . "\n"
            . '$seam = new ReflectionMethod(Phpdup\\Cli\\Command::class, ' . var_export('runWatchTui', true) . ');' . "\n"
            . '$status = $seam->invoke(' . "\n"
            . '    new Phpdup\\Cli\\Command(),' . "\n"
            . '    $model,' . "\n"
            . '    new Phpdup\\Tui\\TuiRunner(),' . "\n"
            . '    $config,' . "\n"
            . '    new Symfony\\Component\\Console\\Output\\NullOutput(),' . "\n"
            . ');' . "\n"
            . 'fwrite(STDERR, ' . var_export('WEXIT:', true) . ' . $status);' . "\n"
            . 'exit($status);' . "\n";
        $childPath = $this->tmpDir . '/tui-watch-child.php';
        file_put_contents($childPath, $child);

        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=512M', $childPath],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root
        );
        $this->assertIsResource($proc, 'child boot must spawn');

        $stdout   = '';
        $stderr   = '';
        $quitSent = false;
        $deadline = microtime(true) + 15.0;

        while (microtime(true) < $deadline) {
            if (!$quitSent) {
                // Halt arm: wait for the on-screen proof the pass halted
                // before quitting (marker-gated, no fixed-delay race).
                // Clean arm: any rendered byte means the Program booted;
                // a never-halting leg exits 0 from any point of this window.
                $ready = $halt
                    ? str_contains($stdout, $marker)
                    : $stdout !== '';
                if ($ready) {
                    fwrite($pipes[0], 'q');
                    fclose($pipes[0]);
                    $pipes[0] = null;
                    $quitSent = true;
                }
            }

            $status = proc_get_status($proc);
            if ($quitSent && !$status['running']) {
                break;
            }

            $read = array_filter([$pipes[1], $pipes[2]]);
            if ($read === []) {
                break;
            }
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }
        }

        if (!$quitSent) {
            fclose($pipes[0]);
        }
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertTrue(
            $quitSent,
            "quit never armed within 15 s; stdout tail: " . substr($stdout, -400) . " stderr: " . $stderr,
        );

        return [$exitCode, $stdout, $stderr];
    }

    /**
     * Boot the halt → restart → clean child for the stale-halt leak pin. The
     * factory counts invocations (once-S72 posture: every restart rides the
     * SAME factory the init run did): pass 1 yields Scanning then throws the
     * halt marker; pass 2 yields Scanning, writes PASS2_MARKER to stderr as
     * it resumes (proof beginRun() ran and the second generator pumped), and
     * completes; any further pass (the consumer's snapshot-collapse rebase
     * can wake a repeat restart — each one clean, so none re-halts) just
     * yields. The parent gate order is marker-deterministic, never a timer:
     * HALT_MARKER on screen → create a .php file IN THE SCAN ROOT (tmpDir
     * IS the root, and FileWatcher's poll/inotify wake then dispatches the
     * restart through wireTuiWatchConsumer's live arm while
     * analysisComplete is true) → PASS2_MARKER on stderr → write 'q'. The
     * restart is therefore the leg's own real event path, not a hand-poked
     * seam message; 15 s bounds the failure path only (wake latency is
     * debounce 0.25 s on inotify, ≤1.75 s on the poll backend).
     *
     * @return array{0:int,1:string,2:string}
     */
    private function driveWatchTuiRestartChild(): array
    {
        $root     = dirname(__DIR__, 3);
        $marker   = self::HALT_MARKER;
        $passDone = self::PASS2_MARKER;

        $child = '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . var_export($root . '/vendor/autoload.php', true) . ';' . "\n"
            . '$config = new Phpdup\\Cli\\Config(paths: [' . var_export($this->tmpDir, true) . '], exclude: []);' . "\n"
            . '$factory = static function () use ($config): array {' . "\n"
            . '    static $pass = 0;' . "\n"
            . '    $pass++;' . "\n"
            . '    if ($pass === 1) {' . "\n"
            . '        $gen = (static function (): \Generator {' . "\n"
            . '            yield \Phpdup\Pipeline\Stage::Scanning;' . "\n"
            . '            throw new \RuntimeException(' . var_export($marker, true) . ');' . "\n"
            . '        })();' . "\n"
            . '    } elseif ($pass === 2) {' . "\n"
            . '        $gen = (static function (): \Generator {' . "\n"
            . '            yield \Phpdup\Pipeline\Stage::Scanning;' . "\n"
            . '            fwrite(STDERR, ' . var_export($passDone, true) . ');' . "\n"
            . '        })();' . "\n"
            . '    } else {' . "\n"
            . '        $gen = (static function (): \Generator {' . "\n"
            . '            yield \Phpdup\Pipeline\Stage::Scanning;' . "\n"
            . '        })();' . "\n"
            . '    }' . "\n"
            . '    return [$gen, new Phpdup\\Pipeline\\PipelineState($config)];' . "\n"
            . '};' . "\n"
            . '$model = (new Phpdup\\Tui\\TuiRunner())->buildLiveModel(' . var_export('plain', true) . ', $factory);' . "\n"
            . '$seam = new ReflectionMethod(Phpdup\\Cli\\Command::class, ' . var_export('runWatchTui', true) . ');' . "\n"
            . '$status = $seam->invoke(' . "\n"
            . '    new Phpdup\\Cli\\Command(),' . "\n"
            . '    $model,' . "\n"
            . '    new Phpdup\\Tui\\TuiRunner(),' . "\n"
            . '    $config,' . "\n"
            . '    new Symfony\\Component\\Console\\Output\\NullOutput(),' . "\n"
            . ');' . "\n"
            . 'fwrite(STDERR, ' . var_export('WEXIT:', true) . ' . $status);' . "\n"
            . 'exit($status);' . "\n";
        $childPath = $this->tmpDir . '/tui-watch-restart-child.php';
        file_put_contents($childPath, $child);

        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=512M', $childPath],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root
        );
        $this->assertIsResource($proc, 'child boot must spawn');

        $stdout    = '';
        $stderr    = '';
        $triggered = false;
        $quitSent  = false;
        $deadline  = microtime(true) + 15.0;

        while (microtime(true) < $deadline) {
            if (!$triggered && str_contains($stdout, $marker)) {
                // Pass one is observably halted (analysisComplete true);
                // this creation is the change window the live arm restarts
                // on — same clearstatcache posture as the ReplayTest ids.
                file_put_contents($this->tmpDir . '/s196-restart-trigger.php', "<?php\n");
                clearstatcache();
                $triggered = true;
            }
            if ($triggered && !$quitSent && str_contains($stderr, $passDone)) {
                // The restarted pass is observably pumping clean — the
                // generator body wrote its marker as it resumed after
                // beginRun() cleared the halt facts. Quit cooperatively.
                fwrite($pipes[0], 'q');
                fclose($pipes[0]);
                $pipes[0] = null;
                $quitSent = true;
            }

            $status = proc_get_status($proc);
            if ($quitSent && !$status['running']) {
                break;
            }

            $read = array_filter([$pipes[1], $pipes[2]]);
            if ($read === []) {
                break;
            }
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }
        }

        if (!$quitSent && $pipes[0] !== null) {
            fclose($pipes[0]);
        }
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertTrue(
            $triggered,
            "halt never rendered within 15 s; stdout tail: " . substr($stdout, -400) . " stderr: " . $stderr,
        );
        $this->assertTrue(
            $quitSent,
            "restarted pass never completed within 15 s; stdout tail: " . substr($stdout, -400) . " stderr: " . $stderr,
        );

        return [$exitCode, $stdout, $stderr];
    }
}
