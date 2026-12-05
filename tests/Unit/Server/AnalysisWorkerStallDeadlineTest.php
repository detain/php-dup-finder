<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\AnalysisWorker;
use PHPUnit\Framework\TestCase;

/**
 * once-S30 (php-dup-finder-once-054): a silent client cannot pin the
 * worker forever.
 *
 * The finding: the accepted RUN-frame socket carried NO read deadline —
 * a client that connects and stops responding parks the serial accept
 * loop indefinitely (the Framing contract "serve always answers within
 * budget" was true of the HTTP leg via the serve layer's f40/shell-S04
 * deadlines but silent on this worker channel). The fix arms a
 * per-read deadline on both legs — the accept site in run() and the
 * frame reader in handleClient (so inline-driven harnesses carry the
 * budget too) — and counts deadline firings: CONSECUTIVE_TIMEOUT_LIMIT
 * stalls back to back, with no completed dispatch between them, exit
 * the loop through the worker's single clean-exit funnel.
 *
 * Pins here, mirroring the two harness idioms of the worker suite
 * (AnalysisWorkerTest socketpair + WorkerPoolTest forked loopback):
 *
 *  - inline socketpair: a stalled first byte is RELEASED within the
 *    budget, not blocked on forever (since shell-S04's two-bound mirror
 *    the completely-silent shape rides the 500 ms first-byte grace —
 *    still far inside every budget bound here); a stalled partial frame
 *    answers the same loud byte marker an EOF truncation does, is
 *    counted, and carries the `timed_out` vouch (the read itself ended
 *    on the armed deadline); the EOF arms (probe, truncation, past-cap
 *    flood, refused but complete frame) return NOT-stall — the streak
 *    counts stalls, never traffic;
 *  - real forked run() over a unix socket: three stalled loopback
 *    clients fire the reaper, the worker exits cleanly (status 0) and
 *    its socket file is unlinked by the exit funnel; a completed
 *    dispatch between the stalls resets the streak and the loop keeps
 *    serving;
 *  - structural belts: the deadline math has exactly one home, both
 *    legs arm it, and production never installs the seam.
 */
final class AnalysisWorkerStallDeadlineTest extends TestCase
{
    /** A mint-shaped job id (16 lowercase hex), per AnalysisWorker::JOB_ID_PATTERN. */
    private const HEX_ID = '0123456789abcdef';

    /** Socket path never bound — handleClient() takes the client stream directly. */
    private const UNUSED_SOCK = '/tmp/phpdup-once-s30-defence-unused.sock';

    /** Sub-second seam for every stall pin; a real deadline, just a small budget. */
    private const STALL_SEAM_MS = 150;

    /** @var string per-test results dir (0700), mirroring AnalysisWorkerTest's harness */
    private string $resultDir = '';

    /** @var list<resource> streams to close after each test */
    private array $streams = [];

    /** @var int|null forked worker child still alive at assertion time (reaped in tearDown) */
    private ?int $childPid = null;

    protected function setUp(): void
    {
        $this->resultDir = sys_get_temp_dir() . '/phpdup-once-s30-' . uniqid() . '-results';
        mkdir($this->resultDir, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            // Some pins close their client leg explicitly (mirroring
            // run()'s finally arm); a dead resource must never poison
            // the sweep.
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        $this->streams = [];
        if ($this->childPid !== null) {
            if (@posix_kill($this->childPid, SIGKILL)) {
                $status = 0;
                $deadline = microtime(true) + 5.0;
                while (pcntl_waitpid($this->childPid, $status, WNOHANG) === 0 && microtime(true) < $deadline) {
                    usleep(10000);
                }
            }
            $this->childPid = null;
        }
        if ($this->resultDir !== '' && is_dir($this->resultDir)) {
            foreach (glob($this->resultDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->resultDir);
        }
    }

    private function requireForkHarness(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || !defined('SIGKILL')) {
            $this->markTestSkipped('fork/posix harness unavailable');
        }
    }

    /**
     * @return array{0: resource, 1: resource} worker-facing, test-facing ends
     */
    private function makePair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        stream_set_timeout($pair[1], 5);
        foreach ($pair as $stream) {
            $this->streams[] = $stream;
        }
        return $pair;
    }

    /**
     * Drive one stalled/live client through the private handler and hand
     * back its stall verdict (mirrors AnalysisWorkerTest's inline drive,
     * plus the bool once-S30 added to the contract).
     */
    private function invokeHandle(AnalysisWorker $worker, $client): bool
    {
        $handleClient = new \ReflectionMethod(AnalysisWorker::class, 'handleClient');
        try {
            /** @var bool $stalled */
            $stalled = $handleClient->invoke($worker, $client);
        } catch (\Throwable $e) {
            $this->fail('handleClient must never throw: ' . $e->getMessage());
        }
        $this->assertIsBool($stalled);
        return $stalled;
    }

    /** Read whatever the (now-closed-by-worker) controller end received; '' when silent. */
    private function drainLine($controller): string
    {
        $line = @fgets($controller);
        return $line === false ? '' : rtrim($line, "\r\n");
    }

    /**
     * A worker with the stall seam installed; production posture (null
     * seam) is pinned separately.
     */
    private function stalledArmedWorker(): AnalysisWorker
    {
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->clientReadTimeoutMs = self::STALL_SEAM_MS;
        return $worker;
    }

    // ------------------------------------------------------------------
    // Inline socketpair: the deadline legs, one connection at a time.
    // ------------------------------------------------------------------

    public function testSilentStalledClientIsReleasedByTheDeadlineNotPinnedForever(): void
    {
        // The finding's core shape: a client connects and says NOTHING.
        // Pre-once-S30 the frame read blocked forever and the serial
        // worker loop went down with it. With the deadline armed, the
        // read returns inside the (seamed, 150 ms) budget, the handler
        // reports a stall, and no frame is answered (a connection
        // carrying no bytes still names no job).
        [$client, $controller] = $this->makePair();
        // Deliberately: no write, no shutdown — the peer just sits there.

        $start = microtime(true);
        $stalled = $this->invokeHandle($this->stalledArmedWorker(), $client);
        $elapsed = microtime(true) - $start;

        $this->assertTrue($stalled, 'a deadline/grace-ended silence is the stall the reaper counts');
        // shell-S04 moved the zero-byte measurement from the armed READ
        // (5 s production, 150 ms seamed) to the first-byte GRACE window
        // (500 ms production, select-bounded): the release is even sooner,
        // and the stream is never read, so the `timed_out` vouch now
        // belongs to the mid-frame leg below, where the deadline itself
        // ends the read. Bounds here stay the once-S30 promises: waited
        // for a real window, nowhere near a pin.
        $this->assertGreaterThanOrEqual(0.10, $elapsed, 'the budget governs, not a coincidental early return');
        $this->assertLessThan(3.0, $elapsed, 'the stalled connection ended within the production first-byte grace');

        fclose($client); // run()'s finally arm, reproduced for the inline drive
        $this->assertSame('', $this->drainLine($controller), 'a nameless stalled connection is answered with nothing');
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testMidFrameStallFailsLoudWithByteMarkerAndCountsAsAStall(): void
    {
        // The stalled sibling of AnalysisWorkerTest's EOF-truncation pin:
        // a partial frame with the peer still (silently) OPEN. The loud
        // byte-marker refusal must survive the stall arm — the answer
        // the client gets is unchanged, only the COUNTING is new.
        [$client, $controller] = $this->makePair();
        $partial = 'RUN ' . self::HEX_ID . ' {"paths": ["a.ph';
        fwrite($controller, $partial);
        // No shutdown: the peer keeps the connection open and stops.

        $stalled = $this->invokeHandle($this->stalledArmedWorker(), $client);

        $this->assertTrue($stalled, 'a stalled partial frame is a stall, not traffic');
        $this->assertTrue(stream_get_meta_data($client)['timed_out'] === true,
            'the armed read deadline, not an EOF, ended the partial frame — the stream layer vouches it '
            . '(this is the vouch shell-S04 moved here from the zero-byte pin: bytes flow, so the read itself runs)');
        fclose($client);

        $reply = $this->drainLine($controller);
        $this->assertStringStartsWith('FAIL 0 incomplete RUN frame: stream ended after ', $reply);
        $this->assertStringContainsString((string) strlen($partial) . ' bytes', $reply);
        $this->assertStringContainsString('without the newline terminator', $reply);
        $this->assertStringNotContainsString(self::HEX_ID, $reply, 'shell-022: the partial token never re-enters the frame');
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testCleanEofTruncationStaysTrafficNotAStall(): void
    {
        // The streak must count deadline firings ONLY. An EOF-ended
        // partial frame is answered by the SAME loud refusal leg — but
        // `eof` is not `timed_out`, and once-S46's refuse posture must
        // never start feeding the reaper.
        [$client, $controller] = $this->makePair();
        fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths": ["a.ph');
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $stalled = $this->invokeHandle($this->stalledArmedWorker(), $client);

        $this->assertFalse($stalled, 'EOF truncation is traffic; the refusal leg predates the reaper');
        fclose($client);
        $this->assertStringStartsWith('FAIL 0 incomplete RUN frame', $this->drainLine($controller));
    }

    public function testEmptyEofConnectionProbeStaysTrafficNotAStall(): void
    {
        // socketHasLiveListener's zero-byte connect-and-close must
        // never count toward the reaper: reclaim probes are life-sign
        // traffic, and a reclaim storm cannot be laundered into worker
        // suicide. (The stalled sibling — empty connection held open —
        // IS a stall: pinned above.)
        [$client, $controller] = $this->makePair();
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $stalled = $this->invokeHandle($this->stalledArmedWorker(), $client);

        $this->assertFalse($stalled);
        fclose($client);
        $this->assertSame('', $this->drainLine($controller), 'the documented silent-probe posture stands');
    }

    public function testPastCapFloodIsTrafficNotAStall(): void
    {
        // A peer streaming endlessly past the cap ends reads by arriving
        // too MUCH, never by idling: the historic REQUEST_TOO_LONG_ACK
        // arm answers and the stall verdict stays false.
        [$client, $controller] = $this->makePair();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null, 64);
        $worker->clientReadTimeoutMs = self::STALL_SEAM_MS;
        fwrite($controller, 'RUN ' . str_repeat('a', 200));
        // No terminator, connection held open — accumulation must exit
        // on the cap, so even the open-ended connection never idles.

        $stalled = $this->invokeHandle($worker, $client);

        $this->assertFalse($stalled, 'a cap flood is answered by the cap leg, not the deadline leg');
        fclose($client);
        $this->assertSame(rtrim(AnalysisWorker::REQUEST_TOO_LONG_ACK, "\n"), $this->drainLine($controller));
    }

    public function testCompletedFrameIsTrafficNotAStall(): void
    {
        // The reset-input leg every loop pin leans on: a frame that
        // arrives whole is a completed dispatch for the streak's
        // purposes, even when admission refuses it (refused key =>
        // FAIL line, pipeline untouched).
        [$client, $controller] = $this->makePair();
        fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths":["a.php"],"ml_pair_url":"http://x.invalid/"}' . "\n");
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $stalled = $this->invokeHandle($this->stalledArmedWorker(), $client);

        $this->assertFalse($stalled);
        fclose($client);
        $reply = $this->drainLine($controller);
        $this->assertStringStartsWith('FAIL ' . self::HEX_ID . ' RUN frame must not set', $reply);
    }

    public function testNonPositiveDeadlineSeamFailsFastThroughTheCrashProofArm(): void
    {
        // A mis-set seam is a programming error named at the use site
        // (fail-fast law), and handleClient's crash-proof contract holds:
        // the throw surfaces as the worker-error frame, never as a dead
        // loop or a stall verdict.
        [$client, $controller] = $this->makePair();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->clientReadTimeoutMs = 0;

        $stalled = $this->invokeHandle($worker, $client);

        $this->assertFalse($stalled, 'the crash arm is not a stall');
        fclose($client);
        $this->assertStringContainsString(
            'clientReadTimeoutMs must be a positive',
            $this->drainLine($controller)
        );
    }

    // ------------------------------------------------------------------
    // Real loopback run(): the reaper over the actual accept loop.
    // ------------------------------------------------------------------

    /**
     * Connect to the worker's unix socket once the listener exists
     * (bind-then-listen makes a refused connect transient), and hand
     * back the open client end.
     *
     * @return resource
     */
    private function connectToWorker(string $sockPath)
    {
        $deadline = microtime(true) + 10.0;
        do {
            $errno = 0;
            $errstr = '';
            $conn = @stream_socket_client('unix://' . $sockPath, $errno, $errstr, 0.5);
            if (is_resource($conn)) {
                stream_set_timeout($conn, 3);
                $this->streams[] = $conn;
                return $conn;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail("worker socket never came up: {$errstr}");
    }

    /** Assert the held-open stalled connection was RELEASED by the worker, not pinned. */
    private function assertReleasedWithinBudget($conn): void
    {
        $chunk = @fread($conn, 1);
        $this->assertTrue($chunk === false || $chunk === '',
            'a stalled connection carries no answer bytes');
        $this->assertNotSame(
            true,
            stream_get_meta_data($conn)['timed_out'] === true,
            'the WORKER must close a stalled client inside its read budget — '
            . 'a parent-side timeout means the accept loop is pinned (once-054 bug shape)'
        );
    }

    /** Reap the forked worker child with its exit status; fail loudly past the deadline. */
    private function awaitChildExit(int $pid): int
    {
        $status = 0;
        $deadline = microtime(true) + 10.0;
        while (true) {
            $collected = pcntl_waitpid($pid, $status, WNOHANG);
            $this->assertNotSame(-1, $collected, 'waitpid failed while awaiting the worker child');
            if ($collected === $pid) {
                $this->childPid = null;
                $this->assertTrue(pcntl_wifexited($status), 'the reaper must EXIT the loop, not die of a signal');
                return pcntl_wexitstatus($status);
            }
            if (microtime(true) >= $deadline) {
                posix_kill($pid, SIGKILL);
                $this->fail('the worker never exited after CONSECUTIVE_TIMEOUT_LIMIT stalled clients — the reaper leg is dead code');
            }
            usleep(10000);
        }
    }

    public function testStalledLoopbackClientsTripTheReaperAndExitTheWorkerCleanly(): void
    {
        // The acceptance pin: stalled clients on a real unix socket —
        // back to back, no completed dispatch between them — release
        // one by one inside the deadline, and the CONSECUTIVE_TIMEOUT_LIMIT
        // -th one ends run() through the single exit funnel: clean
        // status-0 exit AND the worker's socket file unlinked by that
        // same finally (the daemon's next reclaim classifies a dead
        // name, never a live-looking pin).
        $this->requireForkHarness();
        $sock = sys_get_temp_dir() . '/phpdup-once-s30-reaper-' . uniqid('', true) . '.sock';

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $worker = new AnalysisWorker($sock, $this->resultDir, null);
            $worker->clientReadTimeoutMs = self::STALL_SEAM_MS;
            $worker->run();
            exit(0);
        }
        $this->childPid = $pid;

        // Three stalls (== CONSECUTIVE_TIMEOUT_LIMIT), each released by
        // the deadline BEFORE this leg proceeds, so the streak is
        // genuinely back-to-back.
        for ($round = 1; $round <= AnalysisWorker::CONSECUTIVE_TIMEOUT_LIMIT; $round++) {
            $conn = $this->connectToWorker($sock);
            // Silence: nothing is written and the connection is held open.
            $this->assertReleasedWithinBudget($conn);
            @fclose($conn);
        }

        $this->assertSame(0, $this->awaitChildExit($pid), 'the reaper exits through the clean funnel');
        $this->assertFileDoesNotExist($sock, 'run()\'s finally released the socket file — the funnel, not a kill');
        $this->assertSame([], glob($this->resultDir . '/*') ?: [], 'a stalled channel never wrote a result');
    }

    public function testCompletedDispatchBetweenStallsResetsTheStreak(): void
    {
        // One staller is traffic (the deadline heals it, the loop keeps
        // serving); only the UNBROKEN run is a lifecycle failure. Two
        // stalls, one completed dispatch (admitted frame answered, even
        // with a refusal line), two more stalls — 4 total > the limit of
        // 3, but no streak of 3 ever forms, so the worker must still be
        // alive and still be listening at the end.
        $this->requireForkHarness();
        $sock = sys_get_temp_dir() . '/phpdup-once-s30-reset-' . uniqid('', true) . '.sock';

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $worker = new AnalysisWorker($sock, $this->resultDir, null);
            $worker->clientReadTimeoutMs = self::STALL_SEAM_MS;
            $worker->run();
            exit(0);
        }
        $this->childPid = $pid;

        for ($round = 1; $round <= 2; $round++) {
            $conn = $this->connectToWorker($sock);
            $this->assertReleasedWithinBudget($conn);
            @fclose($conn);
        }

        // The reset leg: a complete RUN frame (refused-key shape, so no
        // pipeline) gets its FAIL line back — a completed dispatch.
        $conn = $this->connectToWorker($sock);
        fwrite($conn, 'RUN ' . self::HEX_ID . ' {"paths":["a.php"],"ml_pair_url":"http://x.invalid/"}' . "\n");
        $reply = fgets($conn);
        $this->assertIsString($reply, 'the good frame must be answered');
        $this->assertStringStartsWith('FAIL ' . self::HEX_ID . ' RUN frame must not set', $reply);
        @fclose($conn);

        for ($round = 1; $round <= 2; $round++) {
            $conn = $this->connectToWorker($sock);
            $this->assertReleasedWithinBudget($conn);
            @fclose($conn);
        }

        $status = 0;
        $this->assertSame(
            0,
            pcntl_waitpid($pid, $status, WNOHANG),
            'stall-good-stall(2): the streak reset means no reaper — the worker must still be serving'
        );
        $this->assertFileExists($sock, 'a live worker still owns the socket name');

        // End the healthy child explicitly: a child killed by a signal
        // runs NO funnel (the once-S44 SIGKILL posture — the socket
        // survives precisely so the next bind can classify it), so the
        // unlink here is the test cleaning its own kill's leftover, and
        // the file-exists check above stands as the pin.
        posix_kill($pid, SIGKILL);
        $status = 0;
        $deadline = microtime(true) + 5.0;
        while (pcntl_waitpid($pid, $status, WNOHANG) !== $pid) {
            if (microtime(true) >= $deadline) {
                break; // the collect race is not what this test pins
            }
            usleep(10000);
        }
        $this->childPid = null;
        $this->assertTrue(pcntl_wifsignaled($status), 'the healthy child was reaped by our SIGKILL, not by any exit');
        @unlink($sock);
    }

    // ------------------------------------------------------------------
    // Structural belts: one math, two arms, production posture.
    // ------------------------------------------------------------------

    public function testDeadlineIsArmedOnBothLegsWithASingleMathHome(): void
    {
        // The acceptance names both sites; the once-S46 taxonomy law
        // keeps them ONE number: the stream_set_timeout math lives in
        // applyReadDeadline() only, called by run()'s accept belt and
        // handleClient's reader re-arm.
        $src = (string) file_get_contents((string) (new \ReflectionClass(AnalysisWorker::class))->getFileName());

        $this->assertSame(1, substr_count($src, 'stream_set_timeout($client,'),
            'the deadline math has exactly one home in the class');
        $this->assertSame(2, substr_count($src, '$this->applyReadDeadline($client);'),
            'both legs arm it: the accept site and the frame reader');
        $this->assertStringContainsString('stream_get_meta_data($client)[\'timed_out\']', $src,
            'the stall verdict reads the stream layer\'s own flag (EOF never impersonates it)');
    }

    public function testProductionBudgetsAreTheDocumentedNumbersAndTheSeamIsUninstalled(): void
    {
        // 5 s mirrors DISPATCH_ACK_TIMEOUT_SECONDS / CLIENT_READ_TIMEOUT_
        // SECONDS (one order of patience across the serve channel); the
        // reaper limit is a small lifecycle fuse, and the seam is a
        // test-only posture by default.
        $this->assertSame(5_000, AnalysisWorker::CLIENT_READ_TIMEOUT_MS);
        $this->assertSame(3, AnalysisWorker::CONSECUTIVE_TIMEOUT_LIMIT);

        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $this->assertNull($worker->clientReadTimeoutMs, 'production never installs the deadline seam');
    }
}
