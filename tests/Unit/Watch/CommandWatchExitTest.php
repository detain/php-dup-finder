<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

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
 * genuine success keeps exit 0.
 */
final class CommandWatchExitTest extends TestCase
{
    private const HALT_MARKER = 'S196HALTSEAM';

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
}
