<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Cli\ServeCommand;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;

/**
 * sh-04 (covers shell-004): the serve response leg writes through a
 * deadline-bounded, writability-gated cursor loop
 * ({@see ServeCommand::writeUnderDeadline()}) instead of the old direct
 * `@fwrite` whose return was discarded. That discard was the finding: a
 * client that NEVER READS filled the send buffer and parked the serial
 * serve worker on a blocking send for as long as the kernel refused to
 * drain it, and a short write on a partially full buffer silently
 * truncated the frame with no trace.
 *
 * The legs below are the acceptance probes, hermetic over unix
 * socketpairs — never a bound port, the fleet's serve suites own those
 * (ServeTotalDeadlineTest harness law):
 *
 *  - a planted big-body response (sized past this box's measured
 *    absorb, the transport-honest saturation calibration shell-S05
 *    established) driven at a client that writes the request and then
 *    never reads: handleClient() RETURNS inside ~the write budget with
 *    a `response-write-incomplete: write-timeout` log note, and the
 *    same command instance serves the next, honest client promptly —
 *    the daemon is never parked (the write direction of the shell-S04
 *    two-bound posture: slice-bounded gate, wall-clock budget, one
 *    already-started slice worst-case overrun);
 *  - a slow-but-live reader drains the same oversized frame through
 *    many short-write resumes and receives it BYTE-EXACT — the cursor
 *    resumes at the unwritten offset and an append-only frame can
 *    never replay bytes;
 *  - a client that hangs up mid-frame is refused FAST with a
 *    `peer-hangup`/`write-error` note, never disguised as a slow one;
 *  - a zero-seam budget still delivers its refusal frame — the floor law
 *    bounds the FIRST attempt at one slice instead of refusing the write
 *    outright (ServeTotalDeadlineTest's 408 pin, re-proved in-lane);
 *  - the structural pins keep both former `@fwrite` sites (writeResponse
 *    and writeStatus) routed through the one venue.
 *
 * Every forked child rides the triple belt (SIGTERM wake from the
 * parent, alarm self-kill, bounded SIGKILL reap), so a broken leg fails
 * late — it can never hang the suite.
 */
final class ServeCommandWriteTest extends TestCase
{
    /** Seamed write budget for the stalled legs (worst-case test cost ~2x). */
    private const DEADLINE_SEAM_SECONDS = 2;

    /** Child self-kill alarm — the child can never outlive its test. */
    private const CHILD_ALARM_SECONDS = 6;

    /** Bytes past the measured absorb — the kernel grows buffers under load. */
    private const STALL_SLACK_BYTES = 1024 * 1024;

    /** Calibration chunk (mirrors the shell-S05 writability discipline). */
    private const CALIB_CHUNK_BYTES = 1024 * 1024;

    /** Process-wide cache: the box's absorb is measured once per suite process. */
    private static ?int $absorb = null;

    private ?int $childPid = null;

    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        if ($this->childPid !== null) {
            $this->reapChild($this->childPid);
            $this->childPid = null;
        }
        foreach ($this->tmpDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tmpDirs = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Behavioural legs — the acceptance probes
    // ------------------------------------------------------------------

    public function testNeverReadingClientIsCutAtTheWriteDeadlineAndNeverParksTheLoop(): void
    {
        // THE finding, reproduced end-to-end: a GET of a planted
        // oversized job result against a child that writes its request
        // and then never reads. Pre-sh-04 the discarded @fwrite parked
        // handleClient() on the blocking send (only the child's alarm
        // ended it, unbounded by any serve budget). Now the leg rides
        // the writability gate and the re-anchored write budget: it
        // RETURNS at ~the seam with a distinct log note, and the SAME
        // command instance serves an honest client immediately after.
        $this->requireForkHarness();

        $command = new ServeCommand();
        $command->requestDeadlineSeconds = self::DEADLINE_SEAM_SECONDS;

        [$app, $id, , ] = $this->bigResultApp($this->absorb());
        $request = "GET /api/jobs/{$id}/result HTTP/1.1\r\nHost: x\r\n\r\n";

        [$elapsed, $log] = $this->driveStalled($command, $app, $request);

        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'the write budget must be SPENT, not skipped — an early release is a different bug');
        $this->assertLessThan(5.0, $elapsed, 'the stalled writer must be cut at the write deadline (~2x seam with scheduling slack), never parked');
        $this->assertMatchesRegularExpression(
            '/response-write-incomplete: write-timeout at=\d+\/\d+$/',
            $log,
            'the abandoned response leg surfaces exactly one log note with its offset'
        );
        $this->assertMatchesRegularExpression(
            '/response-write-incomplete: write-timeout at=[1-9]\d*\//',
            $log,
            'the cursor reached a real offset before the wedge refused it'
        );

        // "the daemon NOT parked": the next complete client on the same
        // instance is served inside a fraction of the budget.
        [$next, $nextElapsed] = $this->driveComplete($command, "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 200', $next);
        $this->assertStringEndsWith('ok', $next);
        $this->assertLessThan(0.5, $nextElapsed, 'the next client pays nothing for the reader that never read');
    }

    public function testSlowButLiveReaderDrainsTheOversizedFrameByteExactly(): void
    {
        // The short-write resume law: the same oversized body over a
        // socketpair a live child drains steadily. Many gate cycles are
        // unavoidable (the frame far exceeds the buffer), so this leg
        // IS the truncated-write regression probe: the child must
        // receive every byte, once, in order — and the leg must finish
        // well inside the write budget a wedged reader would spend.
        $this->requireForkHarness();

        $command = new ServeCommand();
        $command->requestDeadlineSeconds = self::DEADLINE_SEAM_SECONDS;

        [$app, $id, $frame, ] = $this->bigResultApp($this->absorb());
        $request   = "GET /api/jobs/{$id}/result HTTP/1.1\r\nHost: x\r\n\r\n";
        $capture   = $this->scratchDir('drain') . '/capture.bin';

        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair, 'stream_socket_pair unavailable');
        [$client, $peer] = $pair;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(self::CHILD_ALARM_SECONDS);
            fclose($peer);
            $this->writeOrFail($client, $request);
            $fp = fopen($capture, 'wb');
            $this->assertIsResource($fp);
            $raw = stream_get_contents($client);
            $this->assertIsString($raw);
            fwrite($fp, $raw);
            fclose($fp);
            exit(0);
        }
        $this->childPid = $pid;

        $logFile = $this->captureBegin();
        $start   = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;
        $log     = $this->captureEnd($logFile);

        @fclose($peer);
        $this->reapChild($pid);
        $this->childPid = null;
        fclose($client);

        $this->assertLessThan(self::DEADLINE_SEAM_SECONDS, $elapsed, 'a draining reader must never be cut by the writability gate it is emptying');
        $this->assertSame($frame, file_get_contents($capture), 'the resumed cursor must land every byte once, in order — no truncation, no replay');
        $this->assertStringNotContainsString('response-write-incomplete', $log, 'a completed frame owes no log note');
    }

    public function testHungUpPeerIsRefusedFastAndNeverMasqueradesAsASlowOne(): void
    {
        // A child that writes its complete request and CLOSES instantly.
        // The hang-up must be REAL: fork duplicated BOTH ends into the
        // parent, so the parent first drops its own copy of the client
        // end and reaps the child — until the last reference dies, the
        // "hung-up" socket is just a live, enormous queue that swallows
        // the whole frame instead of refusing it (probed on this box:
        // one 16.5 MB write accepted, select forever readable-as-writable).
        // With the peer genuinely gone, the gate still says writable
        // (Linux wakes writers on error) and the very next @fwrite
        // answers the transport failure — the leg fails on cause, fast,
        // with the same refusal voice as the wedge but a distinct reason.
        $this->requireForkHarness();

        $command = new ServeCommand();
        $command->requestDeadlineSeconds = self::DEADLINE_SEAM_SECONDS;

        [$app, $id, ] = $this->bigResultApp($this->absorb());
        $request = "GET /api/jobs/{$id}/result HTTP/1.1\r\nHost: x\r\n\r\n";

        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair, 'stream_socket_pair unavailable');
        [$client, $peer] = $pair;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(self::CHILD_ALARM_SECONDS);
            fclose($peer);
            $this->writeOrFail($client, $request);
            fclose($client);
            exit(0);
        }

        fclose($client);
        $waitStatus = 0;
        $this->assertSame($pid, pcntl_waitpid($pid, $waitStatus), 'the hang-up child must be reaped before the leg drives');

        $logFile = $this->captureBegin();
        $start   = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;
        $log     = $this->captureEnd($logFile);

        @fclose($peer);

        $this->assertLessThan(1.5, $elapsed, 'a dead pipe must fail on transport, not ride the clock');
        $this->assertMatchesRegularExpression(
            '/response-write-incomplete: (peer-hangup|write-error) at=\d+\/\d+$/',
            $log,
            'the hang-up leg owes its own distinct refusal note'
        );
        $this->assertStringNotContainsString('write-timeout', $log, 'a hung-up peer must not masquerade as a slow one');
    }

    public function testHealthySmallResponsesRideTheVenueWithoutPayingTheGate(): void
    {
        // The cost law for honest traffic: a complete small client —
        // both write venues in one run (200 through writeResponse, 400
        // through writeStatus) — is served instantly, byte-exact, with
        // an empty operator note. The cursor loop admits a frame that
        // fits the buffer in ONE write, exactly as the discarded
        // @fwrite did, and only pays when the kernel says no.
        $command = new ServeCommand();

        [$ok, $okElapsed] = $this->driveComplete($command, "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $ok);
        $this->assertMatchesRegularExpression('/HTTP\/1\.1 200 OK\r\n.*\r\n\r\nok$/s', $ok);
        $this->assertLessThan(0.5, $okElapsed);

        [$bad, $badElapsed] = $this->driveComplete($command, "BOGUS-REQUEST-LINE\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 400', $bad);
        $this->assertLessThan(0.5, $badElapsed);

        // driveComplete leaves no log capture open: the notes above (if
        // any had fired) would have gone to the SAPI channel; this leg
        // re-runs the 200 under capture to prove the venue is silent.
        $logFile = $this->captureBegin();
        [$again, ] = $this->driveComplete($command, "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n");
        $log = $this->captureEnd($logFile);
        $this->assertStringStartsWith('HTTP/1.1 200', $again);
        $this->assertSame('', $log, 'a healthy response leg owes zero operator notes');
    }

    public function testZeroSeamBudgetStillDeliversTheRefusalFrameInsideOneSlice(): void
    {
        // The floor law: a spent budget (0 s seam) may refuse RESUMPTIONS
        // but never the delivery itself — the 408 that announces the
        // expired clock must reach the honest client, bounded by one
        // armed slice, with nothing logged. Pre-floor, the venue cut the
        // frame at armWriteWindow and served silence (caught by
        // ServeTotalDeadlineTest's pin; re-proved here in-lane).
        $command = new ServeCommand();
        $command->requestDeadlineSeconds = 0;

        $logFile = $this->captureBegin();
        [$raw, $elapsed] = $this->driveComplete($command, "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n");
        $log = $this->captureEnd($logFile);

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertLessThan(1.0, $elapsed, 'the first-attempt slice bounds it, no more');
        $this->assertSame('', $log, 'a refusal frame delivered whole owes no write note');
    }

    // ------------------------------------------------------------------
    // Structural pins — both ex-discard sites are routed through the venue
    // ------------------------------------------------------------------

    public function testBothFormerFwriteSitesRouteThroughTheDeadlineVenue(): void
    {
        // shell-004 names TWO sites (writeResponse :1378-era, writeStatus
        // :1864-era). Neither may hold a bare fwrite again, and both must
        // hand their frame to the one cursor venue.
        $writeResponse = $this->methodSource('private function writeResponse($client, array $response): void');
        $writeStatus   = $this->methodSource('private function writeStatus($client, int $code, string $reason, string $body = \'\'): void');

        foreach (['writeResponse' => $writeResponse, 'writeStatus' => $writeStatus] as $name => $method) {
            $this->assertStringContainsString(
                '$this->writeUnderDeadline($client,',
                $method,
                "{$name} must route its frame through the deadline cursor"
            );
            $this->assertStringNotContainsString('@fwrite(', $method, "{$name} must not discard a bare fwrite again");
        }

        // The whole class now owns exactly ONE @fwrite on the client end —
        // inside the cursor, writing the UNWRITTEN SUFFIX only.
        $src = (string) file_get_contents((new \ReflectionClass(ServeCommand::class))->getFileName());
        $this->assertSame(1, substr_count($src, '@fwrite($client,'), 'the response legs must share the one gated write venue');
    }

    public function testCursorGatesWritabilityBeforeEveryWriteAndResumesAtOffset(): void
    {
        // Code-inspection pin for the doctrine: the gate is asked BEFORE
        // each attempt (select first, fwrite after), the write hands only
        // the suffix past the cursor, and the budget falls back to the
        // documented constant through the existing seam.
        $venue = $this->methodSource('private function writeUnderDeadline($client, string $payload): bool');

        // Presence BEFORE order: without these, removing the gate call
        // entirely makes the position compares pass vacuously
        // ((int) strpos-false is 0, and 0 < anything). The kernel-first
        // law must be un-removable, not merely ordered.
        $this->assertStringContainsString(
            'self::socketWritable(',
            $venue,
            'the cursor must ask the kernel before feeding bytes — the gate is not optional'
        );
        $this->assertStringContainsString(
            'self::armWriteWindow(',
            $venue,
            'the cursor must arm its slice through the budget helper'
        );
        $this->assertLessThan(
            (int) strpos($venue, '@fwrite('),
            (int) strpos($venue, 'self::socketWritable('),
            'the kernel is asked before the socket is fed'
        );
        $this->assertLessThan(
            (int) strpos($venue, 'self::socketWritable('),
            (int) strpos($venue, 'self::armWriteWindow('),
            'the window is armed before the gate consults it'
        );
        $this->assertStringContainsString('substr($payload, $written)', $venue, 'a resumed write starts at the unwritten offset');
        $this->assertStringContainsString(
            '$this->requestDeadlineSeconds ?? self::CLIENT_REQUEST_DEADLINE_SECONDS',
            $venue,
            'the write leg re-anchors the existing request knob at write start'
        );
        $this->assertStringContainsString('stream_select(', $this->methodSource('private static function socketWritable($client, float $deadline): ?bool'), 'the gate is a pure select slice');
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * Fork a client that writes its request and then NEVER reads, drive
     * handleClient() on the daemon end, capture the operator channel.
     *
     * @return array{0:float,1:string} handleClient wall-seconds + captured log text
     */
    private function driveStalled(ServeCommand $command, Application $app, string $request): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair, 'stream_socket_pair unavailable');
        [$client, $peer] = $pair;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static function (int $signal): void {
                exit(0);
            });
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(self::CHILD_ALARM_SECONDS);
            fclose($peer);
            $this->writeOrFail($client, $request);
            // The wedge: alive, holding the end, reading NOTHING. Ticked
            // sleeps so the SIGTERM wake lands fast; the alarm belts the
            // loop itself.
            for ($tick = 0; $tick < 50; $tick++) {
                usleep(100_000);
            }
            exit(0);
        }
        $this->childPid = $pid;

        $logFile = $this->captureBegin();
        $start   = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;
        $log     = $this->captureEnd($logFile);

        @fclose($peer);
        @posix_kill($pid, SIGTERM);
        $this->reapChild($pid);
        $this->childPid = null;
        fclose($client);

        return [$elapsed, $log];
    }

    /**
     * Drive one complete, well-behaved client over a socketpair
     * (ServeTotalDeadlineTest::driveComplete idiom — copy-local, the
     * sibling file is outside this lane's locks).
     *
     * @return array{0:string,1:float} raw response + handleClient wall-seconds
     */
    private function driveComplete(ServeCommand $command, string $request): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair, 'stream_socket_pair unavailable');
        [$client, $peer] = $pair;

        $this->assertNotFalse(@fwrite($client, $request));

        $app = new Application(new JobQueue());
        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        @fclose($peer);
        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        return [$raw, $elapsed];
    }

    /**
     * Plant a job whose result file exceeds this box's unix-socket
     * absorb: the GET of its result is the oversized frame the
     * acceptance legs need, served VERBATIM by the /api/jobs/{id}/result
     * route. Also spells the exact wire frame the drain leg compares.
     *
     * @return array{0:Application,1:string,2:string,3:string} app, job id, full HTTP frame, raw body
     */
    private function bigResultApp(int $absorb): array
    {
        $dir   = $this->scratchDir('results');
        $queue = new JobQueue();
        $id    = $queue->enqueue(['paths' => []]);
        $body  = str_repeat('D', $absorb + self::STALL_SLACK_BYTES);
        $this->assertNotFalse(file_put_contents($dir . '/' . $id . '.json', $body));

        $app = new Application($queue, null, null, null, $dir);

        // The stamp Application::handle() adds after routing (once-S195)
        // rides every wire frame, so the byte-exact spelling names it.
        $frame = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n"
            . "X-Content-Type-Options: nosniff\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n"
            . $body;

        return [$app, $id, $frame, $body];
    }

    /** This box's socketpair absorb, measured once per suite process. */
    private function absorb(): int
    {
        if (self::$absorb === null) {
            self::$absorb = $this->calibrateSocketpairAbsorb();
        }

        return self::$absorb;
    }

    /**
     * Bytes an un-drained unix socketpair absorbs before its writer
     * blocks — the transport-honest sizing the shell-S05 calibration
     * established, read over a pair instead of a listener so the craft
     * stays hermetic to this file's venue.
     */
    private function calibrateSocketpairAbsorb(): int
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair, 'calibration pair needed');
        [$writer, $holder] = $pair;

        stream_set_timeout($writer, 0, 200000);
        $chunk    = str_repeat('B', self::CALIB_CHUNK_BYTES);
        $absorbed = 0;
        do {
            $written = @fwrite($writer, $chunk);
            if ($written === false) {
                break;
            }
            $absorbed += $written;
        } while ($written === strlen($chunk) && !stream_get_meta_data($writer)['timed_out'] && $absorbed < 64 * 1024 * 1024);

        @fclose($writer);
        @fclose($holder);

        $this->assertGreaterThan(0, $absorbed, 'calibration must measure a real absorb');

        return $absorbed;
    }

    /** One honest write check inside a forked child: a dead peer answers 0/false. */
    private function writeOrFail($stream, string $bytes): void
    {
        $written = @fwrite($stream, $bytes);
        if ($written === false || $written === 0) {
            exit(0);
        }
    }

    /** Route error_log into a capture file; the caller closes it with captureEnd(). */
    private function captureBegin(): string
    {
        $file = $this->scratchDir('logs') . '/operator-' . count($this->tmpDirs) . '-' . uniqid('', true) . '.log';
        $this->assertNotFalse(touch($file));
        $GLOBALS['__sh04_capture_prev'] = ini_set('error_log', $file);

        return $file;
    }

    /** Restore the operator channel and return everything the leg logged. */
    private function captureEnd(string $file): string
    {
        ini_set('error_log', (string) ($GLOBALS['__sh04_capture_prev'] ?? ''));
        unset($GLOBALS['__sh04_capture_prev']);

        return (string) file_get_contents($file);
    }

    /** @param string $signature exact method head to locate */
    private function methodSource(string $signature): string
    {
        $src   = (string) file_get_contents((new \ReflectionClass(ServeCommand::class))->getFileName());
        $start = strpos($src, $signature);
        $this->assertIsInt($start, "method {$signature} must exist");
        $end   = strpos($src, "\n    }", $start);
        $this->assertIsInt($end, "method end for {$signature}");

        return substr($src, $start, $end - $start);
    }

    /**
     * Bounded reap: the child self-kills (alarm) or is woken (SIGTERM);
     * the SIGKILL belt + 5 s ceiling guarantee a broken leg can never
     * hang the suite past its own ~2x-seam budget.
     */
    private function reapChild(int $pid): void
    {
        $status   = 0;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $collected = @pcntl_waitpid($pid, $status, WNOHANG);
            if ($collected === $pid || $collected === -1) {
                return;
            }
            usleep(10_000);
        }
        @posix_kill($pid, SIGKILL);
        @pcntl_waitpid($pid, $status, WNOHANG);
    }

    /** @return string a private 0700 scratch dir, removed in tearDown */
    private function scratchDir(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-sh04-' . $tag . '-' . uniqid('', true);
        $this->assertNotFalse(mkdir($dir, 0700));
        $this->tmpDirs[] = $dir;

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach ((array) glob($dir . '/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($dir);
    }

    private function requireForkHarness(): void
    {
        if (
            !function_exists('pcntl_fork') || !function_exists('pcntl_alarm')
            || !function_exists('pcntl_async_signals') || !function_exists('posix_kill')
            || !defined('SIGALRM') || !defined('SIGTERM') || !defined('SIG_DFL')
        ) {
            $this->markTestSkipped('fork/posix harness unavailable');
        }
    }
}
