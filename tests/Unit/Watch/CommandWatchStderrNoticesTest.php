<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;

/**
 * E-04 (once-013) pins: the plain-CLI --watch lane's FileWatcher notices
 * reach STDERR — visibly, at default verbosity, and never on stdout.
 *
 * The bug: dispatch()'s headless watch arm wired a \Psr\Log\NullLogger
 * into WatchRunner, so the watcher's whole notice surface (inotify
 * missing → poll fallback at FileWatcher :306, the backend census at
 * :835/:931, the skip/degrade warnings) was silently discarded on plain
 * CLI. A host without inotify ran the polling backend forever with zero
 * evidence; the TUI lane (makeTuiFileWatcher) already had a ConsoleLogger
 * — this lane was the one NullLogger left behind.
 *
 * The cure rides the agreed stderr venue (the same ConsoleOutputInterface
 * door the ReportStage census line, the Pager degrade notes, the
 * CompletionCommand refusals and UpdateCommand use):
 *   $stderr  = $output instanceof ConsoleOutputInterface
 *                ? $output->getErrorOutput() : $output;
 *   $logger  = new ConsoleLogger($stderr, [NOTICE => NORMAL, INFO => NORMAL]);
 * The map is load-bearing, not decoration: FileWatcher's fallback notices
 * ARE info-level lines, and ConsoleLogger's DEFAULT map gates INFO behind
 * -vv — without the override the notices would stay invisible at default
 * verbosity, which is the exact defect this step removes.
 *
 * Driving idiom: the spawn legs of WatchSignalContractTest /
 * CommandWatchExitTest — the real bin/phpdup in a child process with
 * SEPARATE stdout/stderr pipes, marker-gated waits, a raw POSIX int 2
 * for SIGINT (this file must load on pcntl-less boxes to report its
 * skip), bounded everywhere so a broken contract is a red, never a hang.
 *
 * Mutation reading:
 *  - revert the arm to NullLogger → both legs lose the stderr notice → red;
 *  - drop the INFO/NOTICE verbosity override → at default verbosity (no
 *    -v in the spawn) ConsoleLogger's own map hides the info lines → red;
 *  - route the logger to $output (stdout) instead of getErrorOutput() →
 *    the stdout cleanliness asserts go red → red;
 *  - move the logger to a stderr that is not the paired ConsoleOutput
 *    error stream → leg 2's literal fallback sentences still land, but
 *    leg 1's host-backend census line is the venue proof for the same
 *    door — both legs flip together on any re-plumbing of the venue.
 */
final class CommandWatchStderrNoticesTest extends TestCase
{
    /** Raw POSIX number (ext-pcntl constants not required at load time). */
    private const SIGNAL_INT = 2;

    private string $fix = '';

    protected function tearDown(): void
    {
        if ($this->fix !== '' && is_dir($this->fix)) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->fix, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->fix);
        }
        $this->fix = '';
    }

    private function requireSignals(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('posix_kill')
            || !function_exists('pcntl_async_signals')
        ) {
            $this->markTestSkipped('pcntl/posix unavailable — the SIGINT teardown leg cannot run here');
        }
    }

    /**
     * A tiny one-file corpus + cache_dir config OUTSIDE the repo — the
     * spawnWatch fixture posture of WatchSignalContractTest.
     */
    private function makeFixture(): string
    {
        $root = $this->fix = sys_get_temp_dir() . '/phpdup_e04_' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/a.php', "<?php\nfunction e04_fixture(): int\n{\n    return 1;\n}\n");
        mkdir($root . '/cache', 0o775, true);
        file_put_contents($root . '/cfg.json', (string) json_encode(['cache_dir' => $root . '/cache']));

        return $root;
    }

    /**
     * Spawn the plain-CLI watch lane with SPLIT streams and run it through
     * the documented teardown (SIGINT → 'watch mode stopping' → exit 0).
     *
     * $readyNames the stderr byte the leg waits for BEFORE sending the
     * signal — the notices are emitted synchronously inside watch(), so
     * observing them on the pipe is also proof the lane really entered
     * the watcher (stdout's 'watching' announce precedes them and proves
     * less).
     *
     * @param list<string> $argv       full child argv after PHP flags
     * @param list<string> $phpFlags   e.g. ['-d', 'memory_limit=512M'] or the -n sim
     * @param string       $readyName  substring awaited on STDERR
     *
     * @return array{exit: ?int, stdout: string, stderr: string, timedOut: bool, sawReady: bool}
     */
    private function spawnPlainWatch(array $phpFlags, array $argv, string $readyName): array
    {
        $proc = proc_open(
            array_merge([PHP_BINARY], $phpFlags, $argv),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3)
        );
        $this->assertIsResource($proc, 'child boot must spawn');

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $sawReady = false;

        // Phase 1: wait (bounded) for the watcher notice to surface ON STDERR.
        $deadline = microtime(true) + 6.0;
        while (microtime(true) < $deadline) {
            $stdout .= (string) fread($pipes[1], 8192);
            $stderr .= (string) fread($pipes[2], 8192);
            if (str_contains($stderr, $readyName)) {
                $sawReady = true;
                break;
            }
            if (!proc_get_status($proc)['running']) {
                break; // died before noticing — the assertions below report it
            }
            usleep(20_000);
        }

        // The cooperative stop, then a bounded wait-for-exit draining both
        // pipes — a refusal to stop is a red (proc_terminate), never a hang.
        $pid = proc_get_status($proc)['pid'];
        if (proc_get_status($proc)['running']) {
            $this->assertSame(1, (int) posix_kill($pid, self::SIGNAL_INT), 'SIGINT reached the watch child');
        }
        $deadline = microtime(true) + 12.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
            $stdout .= (string) fread($pipes[1], 8192);
            $stderr .= (string) fread($pipes[2], 8192);
            usleep(20_000);
        }
        $status   = proc_get_status($proc);
        $timedOut = $status['running'];
        if ($timedOut) {
            proc_terminate($proc, 9);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = $timedOut ? null : proc_close($proc);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'timedOut' => $timedOut, 'sawReady' => $sawReady];
    }

    /**
     * Leg 1 — the host's real backend: whatever census line the extension
     * probe decides on ('using inotify backend' where ext-inotify loads,
     'inotify not available' + polling census where it does not), the
     * [info]-labelled notice lands on STDERR at DEFAULT verbosity (no -v
     * in the spawn), and STDOUT never sees a FileWatcher byte.
     */
    public function testPlainWatchBackendCensusRidesStderrNotStdout(): void
    {
        $this->requireSignals();
        $root = $this->makeFixture();
        $bin  = dirname(__DIR__, 3) . '/bin/phpdup';
        $this->assertFileExists($bin, 'the spawn legs need the real entrypoint');

        $expected = function_exists('inotify_init')
            ? '[info] FileWatcher: using inotify backend'
            : '[info] FileWatcher: inotify not available, using polling backend';

        $result = $this->spawnPlainWatch(
            ['-d', 'memory_limit=512M'],
            [$bin, 'analyze', $root, '--watch', '--plain', '-c', $root . '/cfg.json'],
            $expected,
        );

        $this->assertTrue($result['sawReady'], "the backend census notice must reach STDERR at default verbosity (stderr tail: " . substr($result['stderr'], -400) . ')');
        $this->assertFalse($result['timedOut'], 'the SIGINT stopped the child within the bound');
        $this->assertStringNotContainsString('FileWatcher', $result['stdout'], 'stdout stays the analysis render — no watcher bytes cross the stream');
        $this->assertStringContainsString('watch mode stopping', $result['stdout'], 'the graceful stop line is still a stdout render');
        $this->assertSame(0, $result['exit'], 'the documented graceful SIGINT exit-0 contract is unmoved by the logger swap');
    }

    /**
     * Leg 2 — the literal finding sentence on a host-simulated
     * inotify-missing box: `php -n` (shared extensions from the conf.d
     * scan dir are off, so ext-inotify is genuinely absent — the exact
     * function_exists('inotify_init') seam FileWatcher's AUTO backend
     * consults) with the tokenizer re-loaded so the parse tier works.
     * The fallback notice ('inotify not available, using polling
     * backend') AND the polling census ('using polling backend') must
     * both surface on STDERR; stdout stays clean.
     *
     * Self-calibrating: if the -n sim cannot produce the state the leg
     * names (tokenizer not loadable as a shared module, or inotify
     * compiled statically into the SAPI), the leg skips — it never
     * passes on a wrong premise.
     */
    public function testPollFallbackNoticeReachesStderrOnInotifylessHost(): void
    {
        $this->requireSignals();

        $probe = proc_open(
            [PHP_BINARY, '-n', '-d', 'extension=tokenizer', '-r',
                'echo function_exists("token_get_all") ? "T" : "t"; echo function_exists("inotify_init") ? "I" : "i";'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $probePipes
        );
        $this->assertIsResource($probe, 'the sim probe must spawn');
        $probeOut = (string) stream_get_contents($probePipes[1]);
        fclose($probePipes[1]);
        $probeCode = proc_close($probe);
        if ($probeCode !== 0 || $probeOut !== 'Ti') {
            $this->markTestSkipped(
                'php -n cannot simulate an inotify-less-but-parseable host here (probe answered '
                . var_export($probeOut, true) . ' rc=' . $probeCode . ') — token_get_all must load and inotify_init must be absent'
            );
        }

        $root = $this->makeFixture();
        $bin  = dirname(__DIR__, 3) . '/bin/phpdup';

        $result = $this->spawnPlainWatch(
            ['-n', '-d', 'extension=tokenizer', '-d', 'memory_limit=512M'],
            [$bin, 'analyze', $root, '--watch', '--plain', '-c', $root . '/cfg.json'],
            '[info] FileWatcher: inotify not available, using polling backend',
        );

        $this->assertTrue($result['sawReady'], "the poll-fallback notice must reach STDERR on the simulated host (stderr tail: " . substr($result['stderr'], -400) . ')');
        $this->assertStringContainsString(
            '[info] FileWatcher: using polling backend (interval=',
            $result['stderr'],
            'the polling census line follows the fallback notice on the same venue'
        );
        $this->assertFalse($result['timedOut'], 'the SIGINT stopped the sim child within the bound');
        $this->assertStringNotContainsString('FileWatcher', $result['stdout'], 'not even the fallback sentences cross to stdout');
        $this->assertSame(0, $result['exit'], 'the exit-0 contract holds on the sim host too');
    }
}
