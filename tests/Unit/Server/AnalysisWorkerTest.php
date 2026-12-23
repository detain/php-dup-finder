<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Cli\ServeCommand;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Server\AnalysisWorker;
use PHPUnit\Framework\TestCase;

/**
 * once-S46 (php-dup-finder-once-050): worker death mid-stream ≠ success.
 *
 * The finding's server-side shape: streams that END EARLY (EOF without the
 * sentinel, writes that stop short) were tolerated — a partial frame ending
 * at the peer's EOF was trusted and run (or silently dropped), and a short
 * result write was renamed into place and read as a COMPLETE answer. Both
 * trust boundaries of AnalysisWorker are pinned here:
 *
 *  - read leg: a RUN frame is complete only once its newline sentinel was
 *    consumed; EOF-without-terminator fails loudly with the byte count;
 *    a frame delivered whole then closed stays trusted (and is pinned as
 *    such, so the refusal leg cannot overfire);
 *  - publish leg: the result file appears only after the write status
 *    (returned count AND on-disk size) vouches for every byte; any partial
 *    stream is refused with a "partial" marker and leaves no litter — the
 *    consumer that trusts file-presence (Application reconcile, once-S02)
 *    can never see a truncated file as completion.
 *
 * ApplicationTest keeps its own wire pins (ids, admission, acks); this file
 * is the home of the death-mid-stream discipline for the worker class.
 *
 * Since shell-S04 (php-dup-finder-shell-002) it also homes the FIRST-BYTE
 * grace pins: the worker leg of the serve tier's two-bound posture — a
 * silent connection released inside the 500 ms grace (never the 5 s read
 * budget, never the 60 s default_socket_timeout park), the handover to
 * the per-chunk budget once bytes arrive, and the acceptance regression
 * of a real framed job acked behind a zero-byte staller.
 */
final class AnalysisWorkerTest extends TestCase
{
    /** A mint-shaped job id (16 lowercase hex), per AnalysisWorker::JOB_ID_PATTERN. */
    private const HEX_ID = '0123456789abcdef';

    /** Socket path never bound — handleClient() takes the client stream directly. */
    private const UNUSED_SOCK = '/tmp/phpdup-once-s46-defence-unused.sock';

    /** @var string per-test results dir (0700), mirroring ApplicationTest's wire harness */
    private string $resultDir = '';

    /** @var list<resource> streams to close after each test */
    private array $streams = [];

    protected function setUp(): void
    {
        $this->resultDir = sys_get_temp_dir() . '/phpdup-once-s46-' . uniqid() . '-results';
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
        if ($this->resultDir !== '' && is_dir($this->resultDir)) {
            foreach (glob($this->resultDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->resultDir);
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
     * Drive one raw byte-buffer through the worker's line handler over a
     * socketpair and return the worker's single reply line ('' when silent).
     *
     * The caller writes BEFORE this runs (so handleClient reads a settled
     * buffer), and may half-close the test end first to simulate a peer
     * that died mid-frame.
     */
    private function drive($client, $controller, string $unusedSock): string
    {
        $handleClient = new \ReflectionMethod(AnalysisWorker::class, 'handleClient');
        try {
            $handleClient->invoke(new AnalysisWorker($unusedSock, $this->resultDir, null), $client);
        } catch (\Throwable $e) {
            $this->fail('handleClient must never throw: ' . $e->getMessage());
        }
        $ack = fgets($controller);
        return $ack === false ? '' : rtrim($ack, "\r\n");
    }

    // ------------------------------------------------------------------
    // Read leg: EOF without the newline sentinel is a partial stream.
    // ------------------------------------------------------------------

    public function testPartialFrameEndingAtPeerEofIsRefusedWithByteMarker(): void
    {
        // The finding's "23 of 40 records then EOF" mapped onto the RUN
        // frame: a truncated stream must fail LOUDLY, naming the bytes it
        // did get, with the shell-022 no-echo discipline (FAIL 0, no raw id).
        [$client, $controller] = $this->makePair();
        $partial = 'RUN ' . self::HEX_ID . ' {"paths": ["a.ph';
        fwrite($controller, $partial);
        // Sender death: the write half closes, no newline was ever sent.
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $reply = $this->drive($client, $controller, self::UNUSED_SOCK);

        $this->assertStringStartsWith('FAIL 0 incomplete RUN frame: stream ended after ', $reply);
        $this->assertStringContainsString((string)strlen($partial) . ' bytes', $reply);
        $this->assertStringContainsString('without the newline terminator', $reply);
        // The partial token must never re-enter the frame.
        $this->assertStringNotContainsString(self::HEX_ID, $reply);
        // Refusal is from the sentinel leg, not a coincidental content error.
        $this->assertStringNotContainsString('invalid JSON', $reply);
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testFrameCompleteButForItsNewlineIsNeverSilentlyTrusted(): void
    {
        // The historic silent-0 trust: content that decodes and admits fine,
        // missing ONLY the terminating newline because the dispatcher died
        // between the last payload byte and its flush of `\n`. Before
        // once-S46 this exact buffer was acked `OK` and the full pipeline
        // ran on half a frame — the silent-success the finding names. Here
        // it is a frame that WOULD be admitted if read as whole (a refused
        // key would surface as admission FAIL — see the companion pin
        // below); as a sentinel-less stream it must answer the terminator
        // marker instead, acknowledge nothing, run nothing, write nothing.
        [$client, $controller] = $this->makePair();
        $frame = 'RUN ' . self::HEX_ID . ' {"paths":["a.php"],"ml_pair_url":"http://x.invalid/"}';
        fwrite($controller, $frame);
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $reply = $this->drive($client, $controller, self::UNUSED_SOCK);

        $this->assertStringStartsWith('FAIL 0 incomplete RUN frame', $reply);
        $this->assertStringContainsString('without the newline terminator', $reply);
        $this->assertStringNotContainsString('OK ' . self::HEX_ID, $reply);
        // Admission never ran: no "must not set" refusal, no accepted job.
        $this->assertStringNotContainsString('must not set', $reply);
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testCompleteFrameWithDeliveredSentinelStaysTrustedPastPeerDeath(): void
    {
        // The refusal leg must not overfire: a frame whose newline WAS
        // consumed is complete even when the sender dies right after it
        // (socket_shutdown of the write half — clean EOF). It proceeds to
        // admission, which refuses the refused key with its own named
        // reason — proving the read leg trusted the sentinel, not the EOF.
        [$client, $controller] = $this->makePair();
        $frame = 'RUN ' . self::HEX_ID . ' {"paths":["a.php"],"ml_pair_url":"http://x.invalid/"}' . "\n";
        fwrite($controller, $frame);
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $reply = $this->drive($client, $controller, self::UNUSED_SOCK);

        $this->assertStringStartsWith('FAIL ' . self::HEX_ID . ' RUN frame must not set', $reply);
        $this->assertStringContainsString('ml_pair_url', $reply);
        $this->assertStringNotContainsString('incomplete RUN frame', $reply);
    }

    public function testEmptyConnectionStillEndsSilently(): void
    {
        // Probe posture (documented deliberate leg): a connection that
        // carries no bytes names no job — the worker answers nothing and
        // stays alive for the next dispatch (once-050's fix targets
        // PARTIAL streams, not bare connects).
        [$client, $controller] = $this->makePair();
        stream_socket_shutdown($controller, STREAM_SHUT_WR);

        $reply = $this->drive($client, $controller, self::UNUSED_SOCK);

        $this->assertSame('', $reply);
    }

    // ------------------------------------------------------------------
    // Publish leg: write status checked, partial streams never rename.
    // ------------------------------------------------------------------

    /**
     * Invoke the private publish leg over a controlled result string.
     */
    private function publish(AnalysisWorker $worker, string $jobId, string $encoded): ?string
    {
        $publishResult = new \ReflectionMethod(AnalysisWorker::class, 'publishResult');
        /** @var string|null $reason */
        $reason = $publishResult->invoke($worker, $jobId, $encoded);
        return $reason;
    }

    /** A result payload of exactly 40 bytes, for the 23-of-40 marker pins. */
    private function fortyByteResult(): string
    {
        $encoded = '{"clusters":[' . str_repeat('x', 25) . ']}';
        $this->assertSame(40, strlen($encoded)); // self-pin: the literals below assume 40
        return $encoded;
    }
    public function testGreenPublishLandsExactBytesAndNoLitter(): void
    {
        $encoded = $this->fortyByteResult();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);

        $this->assertNull($this->publish($worker, self::HEX_ID, $encoded));
        $landed = $this->resultDir . '/' . self::HEX_ID . '.json';
        $this->assertFileExists($landed);
        $this->assertSame($encoded, (string)file_get_contents($landed));
        // Exactly one file in the dir: the temp was renamed, nothing left.
        $this->assertSame([$landed], glob($this->resultDir . '/*') ?: []);
    }

    public function testShortWriteIsRefusedWithPartialMarker(): void
    {
        // "23 of 40 records then EOF" verbatim: a writer that streams part
        // of the result and stops without an error must NEVER see the
        // partial temp renamed into the completion slot. The old `=== false`
        // posture accepted this as success.
        $encoded = $this->fortyByteResult();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->resultWriter = static function (string $tmp, string $bytes): int {
            /** @var int */
            return file_put_contents($tmp, substr($bytes, 0, 23));
        };

        $reason = $this->publish($worker, self::HEX_ID, $encoded);

        $this->assertSame('partial result write: 23 of 40 bytes', $reason);
        $this->assertFileDoesNotExist($this->resultDir . '/' . self::HEX_ID . '.json');
        // No litter: the truncated temp is unlinked on the refusal path.
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testLyingFullStatusIsCaughtBySizeCheckEvenOnCleanEof(): void
    {
        // Status is checked even on a CLEAN end: the writer returns the full
        // byte count (no error, "happy EOF") while the on-disk temp holds
        // fewer bytes. The count-only posture would have renamed the short
        // file into completion; the size verification catches the lie.
        $encoded = $this->fortyByteResult();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->resultWriter = static function (string $tmp, string $bytes): int {
            file_put_contents($tmp, substr($bytes, 0, 30));
            return strlen($bytes);
        };

        $reason = $this->publish($worker, self::HEX_ID, $encoded);

        $this->assertSame('partial result write: landed 30 of 40 bytes', $reason);
        $this->assertFileDoesNotExist($this->resultDir . '/' . self::HEX_ID . '.json');
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testFalseStatusKeepsTheLegacyReason(): void
    {
        // The pre-existing consumer-visible string (pinned end-to-end by
        // ApplicationTest's write-failure test) survives the return-shape
        // change unchanged for the honest-error arm.
        $encoded = $this->fortyByteResult();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->resultWriter = static fn(string $tmp, string $bytes): int|false => false;

        $this->assertSame('failed to write result file', $this->publish($worker, self::HEX_ID, $encoded));
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testMidResultWriteSurfacesAsErrFrameWithPartialMarker(): void
    {
        // Full acceptance path, socket-visible: admitted frame gets its
        // accept-ack, then the job runs and the result write dies mid-stream
        // (23 bytes of a larger payload). The consumer that held the channel
        // (once-S02's reader) sees ERR naming the partial byte marker, and
        // no result file exists for the presence-based reconcile to trust.
        // Before this step the same short write RENAMED a partial file into
        // completion and the worker answered NOTHING (silent false truth).
        $root = sys_get_temp_dir() . '/phpdup-once-s46-job-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/a.php', '<?php echo 1;');
        $cwd = getcwd();
        chdir($root);

        try {
            [$client, $controller] = $this->makePair();
            $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, $root);
            $worker->resultWriter = static function (string $tmp, string $bytes): int {
                /** @var int */
                return file_put_contents($tmp, substr($bytes, 0, 23));
            };

            $handleClient = new \ReflectionMethod(AnalysisWorker::class, 'handleClient');
            fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths":["a.php"]}' . "\n");
            $handleClient->invoke($worker, $client);

            $accept = rtrim((string)fgets($controller), "\r\n");
            $second = rtrim((string)fgets($controller), "\r\n");

            $this->assertSame('OK ' . self::HEX_ID, $accept);
            $this->assertStringStartsWith('ERR ' . self::HEX_ID . ' partial result write: ', $second);
            $this->assertMatchesRegularExpression('/partial result write: \d+ of \d+ bytes/', $second);

            $this->assertFileDoesNotExist($this->resultDir . '/' . self::HEX_ID . '.json');
            $this->assertSame([], glob($this->resultDir . '/*') ?: []);
        } finally {
            chdir($cwd);
            @unlink($root . '/a.php');
            @rmdir($root);
        }
    }

    // ------------------------------------------------------------------
    // shell-S04: the first-byte grace — the worker leg of the serve
    // tier's two-bound posture (php-dup-finder-shell-002).
    // ------------------------------------------------------------------

    /** The id minted by the forked-job pin (second mint shape, disjoint from HEX_ID). */
    private const JOB_HEX_ID = 'fedcba9876543210';

    private function requireForkHarness(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || !defined('SIGKILL')) {
            $this->markTestSkipped('fork/posix harness unavailable');
        }
    }

    /**
     * Drive the private handler and hand back its stall verdict (the
     * once-S30 bool the reaper counts — mirrors the stall suite's idiom;
     * {@see self::drive()} above returns the reply line instead).
     */
    private function handleVerdict(AnalysisWorker $worker, $client): bool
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

    /**
     * Connect to the worker's unix socket once the listener exists
     * (bind-then-listen makes a refused connect transient), arming the
     * parent-side read budget so a pinned accept loop surfaces as a test
     * failure, never as a hang.
     *
     * @return resource
     */
    private function connectUntilListening(string $sockPath, float $readTimeoutSeconds)
    {
        $deadline = microtime(true) + 10.0;
        $errstr   = '';
        do {
            $errno = 0;
            $conn  = @stream_socket_client('unix://' . $sockPath, $errno, $errstr, 0.5);
            if (is_resource($conn)) {
                stream_set_timeout($conn, (int) $readTimeoutSeconds);
                $this->streams[] = $conn;
                return $conn;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail("worker socket never came up: {$errstr}");
    }

    public function testSilentConnectionIsReleasedByTheFirstByteGraceNotTheReadBudget(): void
    {
        // Acceptance leg 1, production posture: a connection that sends
        // NOTHING costs the serial loop the 500 ms grace, not one full
        // 5 s read budget — and never the ~60 s default_socket_timeout
        // park the finding names. The grace release is the SAME shape the
        // stalled-empty frame read already produced: silent drop, stall
        // counted, `timed_out` raised by the peek read itself.
        [$client, $controller] = $this->makePair();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        // Deliberately: no seam, no write, no shutdown — a real silent peer.

        $start   = microtime(true);
        $stalled = $this->handleVerdict($worker, $client);
        $elapsed = microtime(true) - $start;

        $this->assertTrue($stalled, 'a grace-expired zero-byte connection is the stall the reaper counts');
        $this->assertGreaterThanOrEqual(0.30, $elapsed, 'the 500 ms grace window actually elapsed (no coincidental early return)');
        $this->assertLessThan(2.0, $elapsed, 'released on the 500 ms first-byte grace, not the 5 s read budget');
        $this->assertFalse(stream_get_meta_data($client)['timed_out'],
            'the select-bounded grace never needed a read: select returning 0 IS the window evidence, '
            . 'and the armed 5 s deadline stayed unspent — the mid-frame vouch lives in the stall suite');

        fclose($client); // run()'s finally arm, reproduced for the inline drive
        $reply = fgets($controller);
        $this->assertSame('', $reply === false ? '' : rtrim($reply, "\r\n"),
            'no new wire frames: the grace expiry reuses the zero-byte drop');
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testFirstArrivingByteHandsOverToTheInterChunkBudget(): void
    {
        // "extended per arrived chunk": once a byte is in flight the READ
        // budget governs every later gap, so a slow-but-live dispatcher
        // is never cut off on the short grace. Seam the read budget to
        // 150 ms and leave the grace at production 500 ms: a stalled
        // partial frame ending in well under the grace window can only
        // have been governed by the handover.
        [$client, $controller] = $this->makePair();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->clientReadTimeoutMs = 150;
        $partial = 'RUN ' . self::HEX_ID . ' {"paths": ["a.ph';
        fwrite($controller, $partial);
        // No shutdown: the peer delivered a first chunk, then goes silent.

        $start   = microtime(true);
        $stalled = $this->handleVerdict($worker, $client);
        $elapsed = microtime(true) - $start;

        $this->assertTrue($stalled, 'a stalled partial frame is still a stall');
        $this->assertLessThan(0.45, $elapsed,
            'the partial stalled on the 150 ms read budget, NOT the 500 ms production grace — the handover is live');
        fclose($client);
        $reply = fgets($controller);
        $this->assertIsString($reply, 'the mid-frame stall keeps its loud byte marker');
        $this->assertStringStartsWith('FAIL 0 incomplete RUN frame: stream ended after ' . strlen($partial), $reply);
        $this->assertSame([], glob($this->resultDir . '/*') ?: []);
    }

    public function testTwoBoundPostureMirrorsTheServeTierConstantsAndArmsOneHome(): void
    {
        // The structural mirror the acceptance names: same numbers as the
        // serve tier, grace strictly shorter than the read budget, the
        // deadline math keeps its ONE home (the once-S30 taxonomy belt
        // stays whole), and the grace arms exactly once — in the frame
        // reader, so inline-driven harnesses carry it (the accept belt
        // keeps the read-deadline arming leg untouched).
        $this->assertSame(ServeCommand::CLIENT_FIRST_BYTE_TIMEOUT_MS, AnalysisWorker::CLIENT_FIRST_BYTE_TIMEOUT_MS,
            'one first-byte grace across both tiers');
        $this->assertSame(ServeCommand::CLIENT_READ_TIMEOUT_SECONDS * 1000, AnalysisWorker::CLIENT_READ_TIMEOUT_MS,
            'one inter-chunk budget across both tiers');
        $this->assertLessThan(AnalysisWorker::CLIENT_READ_TIMEOUT_MS, AnalysisWorker::CLIENT_FIRST_BYTE_TIMEOUT_MS,
            'two bounds, not one: the grace must stay the short leg');

        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $this->assertNull($worker->clientFirstByteTimeoutMs, 'production never installs the grace seam');

        $src = (string) file_get_contents((string) (new \ReflectionClass(AnalysisWorker::class))->getFileName());
        $this->assertSame(1, substr_count($src, 'stream_set_timeout($client,'),
            'the once-S30 read deadline keeps its ONE math home (the grace is a select window, not a second arm)');
        $this->assertSame(2, substr_count($src, '$this->applyReadDeadline($client);'),
            'both legacy legs still arm it: the accept site and the frame reader (belt verbatim)');
        $this->assertSame(1, substr_count($src, '$this->firstByteDeadlineMs();'),
            'the grace seam is read exactly once: the frame reader, before the select');
        $this->assertSame(1, substr_count($src, '@stream_select($graceReaders, $graceWrite, $graceExcept,'),
            'the first-byte wait is the select window — provably bounded, unlike a blocking peek');
        $this->assertStringNotContainsString('stream_socket_recvfrom($', $src,
            'no peek-call survives here: recvfrom bypasses stream timeouts (it hung a production-posture pin on first drive)');
    }

    public function testNonPositiveGraceSeamFailsFastThroughTheCrashProofArm(): void
    {
        // Same posture as the read-seam pin in the stall suite, naming
        // THIS seam: a mis-set grace is a programming error surfaced by
        // handleClient's crash-proof contract, never a silent stall.
        [$client, $controller] = $this->makePair();
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $worker->clientFirstByteTimeoutMs = 0;
        fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths": ["a.ph');

        $stalled = $this->handleVerdict($worker, $client);

        $this->assertFalse($stalled, 'the crash arm is not a stall');
        fclose($client);
        $reply = fgets($controller);
        $this->assertStringContainsString('clientFirstByteTimeoutMs must be a positive', (string) $reply);
    }

    public function testZeroByteStallerBehindARealFramedJobIsAckedWellUnderTheSocketTimeout(): void
    {
        // The acceptance regression, end to end on a REAL unix socket in
        // the PRODUCTION posture (no seams): connect and send zero bytes,
        // then a real framed job. The job's ack arrives in well under
        // default_socket_timeout — bounded ceiling, not the ~60 s pin the
        // finding names and not even one 5 s read budget — and the
        // staller itself comes back CLOSED by the worker (EOF), never a
        // parent-side timeout: the accept loop was released, not pinned.
        $this->requireForkHarness();
        $root = sys_get_temp_dir() . '/phpdup-shell-s04-job-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/a.php', '<?php echo 1;');
        $sock = $root . '/worker.sock';

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            chdir($root);
            // Production constants: this pin's whole point is the real
            // grace window doing the releasing.
            $worker = new AnalysisWorker($sock, $this->resultDir, $root);
            $worker->run();
            exit(0);
        }

        try {
            $staller = $this->connectUntilListening($sock, 3.0);
            // Silence: nothing is ever written on this connection.

            $start = microtime(true);
            $job   = $this->connectUntilListening($sock, 12.0);
            fwrite($job, 'RUN ' . self::JOB_HEX_ID . ' {"paths":["a.php"]}' . "\n");
            $ack     = fgets($job);
            $elapsed = microtime(true) - $start;

            $this->assertSame('OK ' . self::JOB_HEX_ID, $ack === false ? '' : rtrim($ack, "\r\n"),
                'the real framed job behind a zero-byte staller must be admitted and acked');
            $this->assertGreaterThanOrEqual(0.1, $elapsed,
                'the ack followed a real grace window, not a coincidental ordering');
            $this->assertLessThan(10.0, $elapsed,
                'well under default_socket_timeout: the staller cost the loop one grace, never a pin');

            // The stalled channel: closed by the WORKER inside the grace
            // (EOF on the parent side). A parent-side timed_out here
            // would mean the loop never came back for it — the pin.
            $held = @fread($staller, 1);
            $this->assertTrue($held === false || $held === '', 'a stalled connection carries no answer bytes');
            $this->assertNotSame(true, stream_get_meta_data($staller)['timed_out'],
                'the worker must close a stalled client inside its grace — a parent-side timeout means the accept loop is pinned');

            // The accept-ack precedes the pipeline (the whole async fix), so
            // completion is the result FILE — poll for it with its own bound.
            $expected = $this->resultDir . '/' . self::JOB_HEX_ID . '.json';
            $deadline = microtime(true) + 5.0;
            $landed   = [];
            do {
                $landed = glob($this->resultDir . '/*') ?: [];
                if ($landed === [$expected]) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertSame([$expected], $landed,
                'the job ran whole after the staller was released — no temp litter');
        } finally {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, SIGKILL); // the child sits in accept after the job; no funnel on a kill (once-S44 posture), so the sock unlink below is ours
                $deadline = microtime(true) + 5.0;
                $status   = 0;
                while (pcntl_waitpid($pid, $status, WNOHANG) !== $pid) {
                    if (microtime(true) >= $deadline) {
                        break; // the collect race is not what this test pins
                    }
                    usleep(10000);
                }
            }
            // The streams live in $this->streams too (tearDown sweeps them);
            // these guards only cover a throw BEFORE the helper registered.
            if (isset($staller) && is_resource($staller)) {
                @fclose($staller);
            }
            if (isset($job) && is_resource($job)) {
                @fclose($job);
            }
            @unlink($sock);
            @unlink($root . '/a.php');
            @rmdir($root);
        }
    }

    public function testSelectErrorFallsThroughToTheArmedRead(): void
    {
        // The fail-open degrade, pinned structurally: a select ERROR
        // (false, not the 0 timeout — EINTR from stop(), a transport
        // anomaly) must hand the connection to the once-S30 armed read,
        // never release it as a grace stall. The grace releases ONLY on
        // the strict === 0 comparison, and the inter-chunk budget is
        // armed BEFORE the grace selects, so every fallthrough lands on
        // a bounded read — the posture the orphan watchdog takes without
        // ext-posix, made belt-visible here. (An EOF-carrying silent peer
        // is READABLE — select reports it, the historic probe legs keep
        // their byte-identical answers; the live stall/error arms of the
        // select itself are not drivable from a socketpair without
        // racing, so this belt reads the shape, and the timing pins
        // above drive the two real outcomes.)
        $src = (string) file_get_contents((string) (new \ReflectionClass(AnalysisWorker::class))->getFileName());
        $selectLines = array_values(array_filter(
            explode("\n", $src),
            static fn(string $line): bool => str_contains($line, '@stream_select(')
        ));
        $this->assertCount(1, $selectLines, 'one select window in the class');
        $this->assertStringContainsString('=== 0)', (string) reset($selectLines),
            'only a select TIMEOUT releases; false (error/EINTR) proceeds to the armed deadline');
        $armPos = strpos($src, '$this->applyReadDeadline($client);', (int) strpos($src, 'private function handleClient'));
        $gracePos = strpos($src, '$this->firstByteDeadlineMs();');
        $this->assertIsInt($armPos);
        $this->assertIsInt($gracePos);
        $this->assertLessThan($gracePos, $armPos, 'the inter-chunk budget is armed BEFORE the grace selects');
        $this->assertSame(2, substr_count($src, '$this->applyReadDeadline($client);'),
            'the once-S30 belt survives the mirror: accept site + frame reader, unchanged');
    }

    // ------------------------------------------------------------------
    // E-34 (php-dup-finder-once-093): the daemon-death watchdog rides
    // INSIDE the job body — every stage pulse consults the verdict, the
    // first flipped pulse cancels through the fleet's once-S166
    // vocabulary, and a cancelled run never publishes.
    // ------------------------------------------------------------------

    /**
     * Build a one-cluster scratch corpus (the once-S84 parity fixture:
     * exactly one clone family) with its own results dir.
     *
     * @return array{root: string, results: string, corpus: string}
     */
    private function e34Scratch(string $tag): array
    {
        $corpus = (string) file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/notify/Notify.php');
        $root = sys_get_temp_dir() . '/phpdup-e34-' . $tag . '-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/dup.php', $corpus);
        $results = $root . '/results';
        mkdir($results, 0700);
        return ['root' => $root, 'results' => $results, 'corpus' => $corpus];
    }

    public function testParentDeathMidJobAbortsWithinOneStagePulseAndNeverPublishes(): void
    {
        // The finding's shape verbatim: the scan, preprocess and CLUSTER
        // legs have all landed their work (a long Cluster stage is exactly
        // where the historic worker kept burning after the socket died);
        // the daemon-death flag flips on the first pulse of the Refactor
        // stage. The job must abort there — and the finished-looking
        // partial result must still NEVER publish: completion is the
        // result file's atomic appearance (once-S46), and an aborted job
        // produces no file, no temp litter, only the advisory ERR frame.
        $s = $this->e34Scratch('abort');

        $probeCalls     = 0;
        $callsAtFlip    = null;
        $flipStage      = null;
        $blocksAtFlip   = null;
        $clustersAtFlip = null;

        $cwd = getcwd();
        chdir($s['root']);
        try {
            [$client, $controller] = $this->makePair();
            $worker = new AnalysisWorker(self::UNUSED_SOCK, $s['results'], $s['root']);
            $worker->jobDeathProbe =
                static function (PipelineState $state) use (&$probeCalls, &$callsAtFlip, &$flipStage, &$blocksAtFlip, &$clustersAtFlip): bool {
                    $probeCalls++;
                    if ($state->stage === Stage::Refactoring) {
                        $flipStage      = $state->stage;
                        $blocksAtFlip   = $state->blocks;
                        $clustersAtFlip = $state->clusters;
                        $callsAtFlip    = $probeCalls;

                        return true; // the daemon died on THIS pulse
                    }

                    return false;
                };

            $handleClient = new \ReflectionMethod(AnalysisWorker::class, 'handleClient');
            fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths":["dup.php"]}' . "\n");
            $stalled = $handleClient->invoke($worker, $client);

            $accept = rtrim((string) fgets($controller), "\r\n");
            $second = rtrim((string) fgets($controller), "\r\n");

            $this->assertSame('OK ' . self::HEX_ID, $accept,
                'admission still acks (shell-032 contract unchanged); the abort is a post-accept death');
            $this->assertStringStartsWith('ERR ' . self::HEX_ID . ' job aborted: worker parent died mid-run', $second);
            $this->assertFalse($stalled, 'an aborted job is a completed dispatch, never a stall the reaper counts');

            // Mid-job proof (not a pre-work skip): at the flip the run had
            // ALREADY produced blocks and the one-cluster family — the
            // window the historic bug burned through.
            $this->assertSame(Stage::Refactoring, $flipStage, 'the flip lands inside the job, at the Refactor pulse');
            $this->assertIsArray($blocksAtFlip);
            $this->assertNotEmpty($blocksAtFlip, 'premise: PreprocessStage had already delivered its blocks');
            $this->assertIsArray($clustersAtFlip);
            $this->assertNotEmpty($clustersAtFlip, 'premise: ClusterStage had already delivered its families');

            // Within-one-pulse proof: the watchdog never spoke again after
            // the abort fired (the isCancelled guard) — flag and abort
            // share exactly one stage pulse.
            $this->assertNotNull($callsAtFlip);
            $this->assertSame($callsAtFlip, $probeCalls,
                'no watchdog consult after the cancel — the abort took effect on the pulse that saw the flip');

            // Atomicity: the partial run publishes NOTHING at all.
            $this->assertSame([], glob($s['results'] . '/*') ?: [],
                'no result file, no temp litter — the reconcile fails on absence, never on half a body');
        } finally {
            chdir($cwd);
            exec('rm -rf ' . escapeshellarg($s['root']));
        }
    }

    public function testLiveWatchdogOnEveryPulseLeavesTheJobPathUntouched(): void
    {
        // The un-flipped arm: a watchdog that answers "alive" on every
        // pulse must not change the historic success shape by one byte
        // (the sealed once-S84 parity pin holds the sync/async agreement;
        // this pin guards the seam itself). The consult rides MULTIPLE
        // pulses — one per generator pause point, not a single poll.
        $s = $this->e34Scratch('alive');

        $probeCalls = 0;

        $cwd = getcwd();
        chdir($s['root']);
        try {
            [$client, $controller] = $this->makePair();
            $worker = new AnalysisWorker(self::UNUSED_SOCK, $s['results'], $s['root']);
            $worker->jobDeathProbe = static function (PipelineState $state) use (&$probeCalls): bool {
                $probeCalls++;

                return false; // the daemon lives: never abort
            };

            $handleClient = new \ReflectionMethod(AnalysisWorker::class, 'handleClient');
            fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths":["dup.php"]}' . "\n");
            $stalled = $handleClient->invoke($worker, $client);

            $accept = rtrim((string) fgets($controller), "\r\n");
            fclose($client); // run()'s finally arm, reproduced for the inline drive
            $second = fgets($controller);

            $this->assertFalse($stalled);
            $this->assertSame('OK ' . self::HEX_ID, $accept);
            $this->assertFalse($second, 'a live-watchdog job emits no second frame — no ERR on the success path');

            $landed = $s['results'] . '/' . self::HEX_ID . '.json';
            $this->assertFileExists($landed);
            $body = (string) file_get_contents($landed);
            $this->assertIsArray(json_decode($body, true));
            // Non-vacuity: the watchdog that never fired must not have
            // cost the run a single result — the one-cluster family of the
            // parity corpus answers exactly as it did before the pump.
            $this->assertStringContainsString('"clusters":1', $body,
                'a live-watchdog job must still deliver the full report the historic drain produced');

            // Pipeline::iter yields a pre- and post-stage frame for each of
            // the four roster stages — the seam saw at least that many.
            $this->assertGreaterThanOrEqual(8, $probeCalls,
                'the watchdog rides every stage pulse, not one opportunistic poll');
        } finally {
            chdir($cwd);
            exec('rm -rf ' . escapeshellarg($s['root']));
        }
    }

    public function testRealDaemonDeathAbortsTheJobWithoutTheSeam(): void
    {
        // The production-posture arm of the acceptance: NO seam. The
        // worker carries a servePid no kernel can name (4194305 is above
        // the hard PID_MAX_LIMIT, so it can never exist — this needs no
        // fork), the unseamed parentHasDied() watchdog therefore reads
        // DEATH on the job very first pulse, and the run aborts before a
        // byte of analysis matters. The accept-ack already fired (async
        // contract); what must never happen is a publish.
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('ext-posix required for the daemon-pid leg');
        }
        $deadPid = 4194305;
        $this->assertFalse(@posix_kill($deadPid, 0), 'premise: the chosen pid can never be live');

        $s = $this->e34Scratch('real');

        $cwd = getcwd();
        chdir($s['root']);
        try {
            [$client, $controller] = $this->makePair();
            $worker = new AnalysisWorker(self::UNUSED_SOCK, $s['results'], $s['root'], servePid: $deadPid);

            $handleClient = new \ReflectionMethod(AnalysisWorker::class, 'handleClient');
            fwrite($controller, 'RUN ' . self::HEX_ID . ' {"paths":["dup.php"]}' . "\n");
            $stalled = $handleClient->invoke($worker, $client);

            $accept = rtrim((string) fgets($controller), "\r\n");
            $second = rtrim((string) fgets($controller), "\r\n");

            $this->assertFalse($stalled);
            $this->assertSame('OK ' . self::HEX_ID, $accept);
            $this->assertStringStartsWith('ERR ' . self::HEX_ID . ' job aborted: worker parent died mid-run', $second);
            $this->assertSame([], glob($s['results'] . '/*') ?: []);
        } finally {
            chdir($cwd);
            exec('rm -rf ' . escapeshellarg($s['root']));
        }
    }

    public function testMidJobWatchdogRidesTheFleetCancelVocabularyBelt(): void
    {
        // Structural belt (same idiom as the two-bound posture pin): the
        // abort fires through the ONE fleet cancellation vocabulary
        // exactly once, the consult is a single guarded site, and the job
        // body drives the cooperative generator — the old synchronous
        // drain must not return.
        $worker = new AnalysisWorker(self::UNUSED_SOCK, $this->resultDir, null);
        $this->assertNull($worker->jobDeathProbe, 'production never installs the death seam');

        $src = (string) file_get_contents((string) (new \ReflectionClass(AnalysisWorker::class))->getFileName());
        $this->assertSame(1, substr_count($src, '$state->cancellation->cancel();'),
            'the mid-job abort fires through PipelineState::cancellation exactly once — no second cancel vocabulary');
        $this->assertSame(1, substr_count($src, '$this->jobIsDead($state)'),
            'one guarded consult site: the pump asks the watchdog once per pulse, nowhere else');
        $this->assertStringNotContainsString('->run($state, $out)', $src,
            'the job body no longer drains the pipeline synchronously — the per-pulse pump replaces it (once-093)');
        $this->assertSame(1, substr_count($src, '$pipeline->iter($state, $out)'),
            'the cooperative generator is the single drive shape');
    }
}
