<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * once-S18 (php-dup-finder-once-040): the dispatch ack arms its socket
 * write timeout BEFORE the frame's first byte goes out, RESUMES short
 * writes under one wall-clock deadline, and never false-refuses a worker
 * that is merely slow — while a wedged exchange now refuses within budget
 * with a distinct dispatch-refusal line on the operator channel.
 *
 * The pre-cure shape (a single unarmed @fwrite whose strict length check
 * returned null on any short write, with the read timeout armed only
 * afterwards) had two faces of the same hole: a worker that stopped
 * draining could park the accept loop forever — no armed timeout meant the
 * write never returned, dying the "never frozen" boot promise inside the
 * kernel — and any environment that DID force a short write made the naive
 * check refuse a live worker mid-frame.
 *
 * Pins, mirroring the repo's two established harness idioms (Application's
 * real unix-socket legs in ApplicationTest, the forked child + reaped
 * funnel in AnalysisWorkerStallDeadlineTest):
 *
 *  - capped socketpair + stall-then-drain child: the write loop survives
 *    the stall, completes the frame byte-exactly (idempotent resume, no
 *    duplicated fragment) — a refuse-on-short-write mutant fails here;
 *  - capped pair + wedged holder: `write-timeout` refusal at the deadline,
 *    logged with `at=<written>/<total>`;
 *  - capped pair + dead peer: fast refusal, reason NOT `write-timeout`
 *    (distinct reasons: `peer-hangup`/`write-error` vs the wedge);
 *  - real un-accepted unix listener (backlog live, nobody answering): the
 *    once-002 BUFFERED verdict survives the slice loop — `''`, the channel
 *    held, never a false null/500;
 *  - full-path wedged exchange over the real transport, frame calibrated
 *    past this box's kernel absorb: null + `write-timeout` log + bounded
 *    elapsed + no held channel (pre-cure this leg parks forever; a
 *    pcntl_alarm belt makes that death loud);
 *  - full-path live slow worker through `POST /jobs`: 202 and the row
 *    reaches running — the acceptance promise restated end to end;
 *  - structural belt: every write site is deadline-armed before its first
 *    byte, and the bare-unarmed @fwrite the finding named is gone.
 *
 * Note on payload sizes: the host-tuned unix backlog here absorbs ~16 MiB
 * of an un-accepted connection, and Application::handle() itself caps
 * bodies at MAX_BODY_BYTES (16 MiB) — so the wedge legs dial past the cap
 * by driving exchangeAck/writeFrameUnderDeadline directly (transport
 * legality aside, on a stock runner with rmem_default of 212 KiB even
 * transport-legal frames saturate; this box merely needs the bigger
 * payload, nothing more).
 */
final class ApplicationSlowWorkerAckTest extends TestCase
{
    /** A mint-shaped job id (16 lowercase hex), per AnalysisWorker::JOB_ID_PATTERN. */
    private const HEX_ID = '0123456789abcdef';

    /** @var string per-test results dir (0700), mirroring the live-channel legs */
    private string $resultDir = '';

    /** @var list<resource> streams/listeners to close after each test */
    private array $streams = [];

    /** @var list<\Socket> raw socket endpoints to release after each test */
    private array $sockets = [];

    /** @var int|null forked child still alive at assertion time (reaped in tearDown) */
    private ?int $childPid = null;

    private ?string $errorLogFile = null;

    private string $previousErrorLog = '';

    protected function setUp(): void
    {
        $this->resultDir = sys_get_temp_dir() . '/phpdup-once-s18-' . uniqid() . '-results';
        mkdir($this->resultDir, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        $this->streams = [];
        foreach ($this->sockets as $socket) {
            @socket_close($socket);
        }
        $this->sockets = [];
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
        if ($this->errorLogFile !== null) {
            ini_set('error_log', $this->previousErrorLog);
            @unlink($this->errorLogFile);
            $this->errorLogFile = null;
        }
        if ($this->resultDir !== '' && is_dir($this->resultDir)) {
            foreach (glob($this->resultDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->resultDir);
        }
    }

    public function testStalledButLiveWorkerFrameCompletesAcrossShortWrites(): void
    {
        // Acceptance-1, hermetic: a worker that stops draining for longer
        // than one armed slice, then resumes. The write loop must SURVIVE
        // the stall — every byte on the wire, exactly once — instead of
        // refusing. The naive strict-length check (and any mutant that
        // treats a short write as fatal) fails this pin at the slice
        // boundary; a resume-from-zero mutant fails the byte-exact
        // capture (the worker would see the replayed fragment, never the
        // frame terminator at all).
        $this->requireForkHarness();
        [$write, $reader] = $this->tinyPair();

        $capture = $this->resultDir . '/drained.bin';
        $pid     = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            // Hold the read end; the parent's write end lives in its
            // exported stream and its Socket object is invalid after
            // socket_export_stream — touching it here is a TypeError.
            usleep(700000);                   // stall past one armed slice
            $data = '';
            while (strpos($data, "\n") === false) {
                $chunk = @socket_read($reader, 4096);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $data .= $chunk;
            }
            file_put_contents($capture, $data);
            exit(0);
        }
        $this->childPid = $pid;

        $message  = $this->frame(100 * 1024);
        $start    = microtime(true);
        $deadline = $start + 4.0;
        $done     = $this->writeFrame($write, $message, 'job-live', $deadline);
        $elapsed  = microtime(true) - $start;

        $this->assertTrue($done, 'a stalled-then-live worker must complete the frame, never a refusal');
        $this->assertGreaterThanOrEqual(0.6, $elapsed, 'the frame must have been forced past at least one short-write slice');
        $this->assertLessThan(3.5, $elapsed, 'the resume loop stays inside the window');

        $this->assertSame(0, $this->awaitChildExit($pid), 'the draining child exited cleanly');
        $this->assertSame(
            $message,
            file_get_contents($capture),
            'the worker saw exactly one idempotent frame — no duplication, no lost bytes'
        );
    }

    public function testWedgedWorkerRefusesWithWriteTimeoutAtTheDeadline(): void
    {
        // A worker that never drains at all is the genuine wedge the
        // deadline exists for: refuse within the window (not forever, not
        // never), and leave a distinct dispatch-refusal line on the
        // operator channel quantifying how far the frame got.
        $this->requireForkHarness();
        [$write, $reader] = $this->tinyPair();

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            usleep(2000000); // holds the read end open, never reads a byte
            exit(0);
        }
        $this->childPid = $pid;
        unset($reader); // the wedged holder is the child; the fd lives in $this->sockets

        $logFile  = $this->startErrorLogCapture();
        $message  = $this->frame(100 * 1024);
        $start    = microtime(true);
        $deadline = $start + 1.0;
        $done     = $this->writeFrame($write, $message, 'job-wedged', $deadline);
        $elapsed  = microtime(true) - $start;

        $this->assertFalse($done, 'a worker that never drains must be refused, not waited on forever');
        $this->assertGreaterThanOrEqual(0.5, $elapsed, 'the refused exchange actually consumed its armed window');
        $this->assertLessThan(3.5, $elapsed, 'the refusal lands within the window, not an unbounded park');

        $log = (string) file_get_contents($logFile);
        $this->assertMatchesRegularExpression(
            '/dispatch-refusal: write-timeout job=job-wedged at=\d+\/' . preg_quote((string) strlen($message), '/') . '$/',
            $log,
            'the wedge refusal names its distinct reason and the frame progress'
        );
        $this->assertSame(0, $this->awaitChildExit($pid));
    }

    public function testDeadPeerMidFrameRefusesFastWithADistinctReason(): void
    {
        // EPIPE is not a slow worker: a dead peer must refuse promptly and
        // with a reason that distinguishes it from the wedge — the
        // acceptance demands DISTINCT reasons, and conflating death with
        // timeout poisons the operator channel.
        $this->requireForkHarness();
        [$write, $reader] = $this->tinyPair();

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            @socket_close($reader); // peer fully gone — close the only read endpoint copy that matters
            exit(0);
        }
        $this->childPid = $pid;
        $this->assertSame(0, $this->awaitChildExit($pid), 'the dead-peer child exits before the write starts');
        // The parent must drop its OWN copy of the read end: until the last
        // fd on that endpoint closes, the socket has a live peer and the
        // write would sail into a kernel void instead of raising EPIPE.
        @socket_close($this->sockets[0]);
        $this->sockets = []; // keep the tearDown sweep off the closed endpoint

        $logFile  = $this->startErrorLogCapture();
        $message  = $this->frame(100 * 1024);
        $start    = microtime(true);
        $deadline = $start + 3.0;
        $done     = $this->writeFrame($write, $message, 'job-dead', $deadline);
        $elapsed  = microtime(true) - $start;

        $this->assertFalse($done, 'writing to a dead peer must be refused');
        $this->assertLessThan(1.0, $elapsed, 'EPIPE is immediate — the window must not be burned on a corpse');

        $log = (string) file_get_contents($logFile);
        $this->assertMatchesRegularExpression('/dispatch-refusal: (peer-hangup|write-error) job=job-dead/', $log);
        $this->assertStringNotContainsString('write-timeout', $log, 'a dead peer must not masquerade as a slow one');
    }

    public function testBusyLiveListenerSettlesBufferedAndHoldsTheChannel(): void
    {
        // once-002's BUFFERED verdict, restated over the real transport
        // with the slice loop in place: a live kernel queue that absorbs
        // the frame but answers nothing inside the window is an admission
        // — '' with the channel held — never a false refusal. A mutant
        // that treats an expiring read slice as fatal fails here.
        $sockPath = sys_get_temp_dir() . '/phpdup-once-s18-busy-' . uniqid('', true) . '.sock';
        $listener = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
        $this->assertIsResource($listener, "listener needed: {$errstr}");
        $this->streams[] = $listener;

        try {
            $app                    = $this->makeApp($sockPath);
            $app->dispatchAckTimeoutSeconds = 1;

            $start    = microtime(true);
            $response = $this->exchangeAck($app, self::HEX_ID, $this->frame(512));
            $elapsed  = microtime(true) - $start;

            $this->assertSame('', $response, 'a busy live worker is an admission, not a null');
            $this->assertGreaterThanOrEqual(0.9, $elapsed, 'the ack window was genuinely spent');
            $this->assertLessThan(3.5, $elapsed, 'the buffered verdict lands inside the seamed budget');

            $channels = (new ReflectionProperty(Application::class, 'asyncChannels'))->getValue($app);
            $this->assertIsResource($channels[self::HEX_ID] ?? null, 'the buffered channel stays held for the late verdict');
            $this->streams[] = $channels[self::HEX_ID];
        } finally {
            @unlink($sockPath);
        }
    }

    public function testFullPathWedgedExchangeRefusesAtTheDeadlineEndToEnd(): void
    {
        // The acceptance-2 leg end to end: exchangeAck over a REAL unix
        // connection whose kernel absorb is exhausted stays inside the
        // deadline (this is exactly where the pre-cure code parked forever
        // — no timeout was armed before the first byte), logs the distinct
        // wedge reason, and holds nothing back. The frame is sized past the
        // measured absorb of an un-accepted listener on THIS box, so the
        // saturation is transport-honest, not contrived.
        $this->requireForkHarness();
        $absorb = $this->calibrateUnacceptedBacklog();

        $sockPath = sys_get_temp_dir() . '/phpdup-once-s18-wedge-' . uniqid('', true) . '.sock';
        $listener = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
        $this->assertIsResource($listener, "listener needed: {$errstr}");
        $this->streams[] = $listener; // held but never accepted — the wedged shape

        $app = $this->makeApp($sockPath);
        $app->dispatchAckTimeoutSeconds = 1;

        $logFile = $this->startErrorLogCapture();
        $message = $this->frame($absorb + 8 * 1024 * 1024);

        // Best-effort pre-cure breaker: the old unarmed fwrite parks inside
        // one C-level call that no PHP signal handler can interleave — but
        // the DEFAULT SIGALRM action kills the process, so a regression
        // dies loudly in CI instead of hanging the suite. Post-cure the
        // deadline returns well before 8s and the alarm is cancelled.
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_alarm(8);

        try {
            $start    = microtime(true);
            $response = $this->exchangeAck($app, self::HEX_ID, $message);
            $elapsed  = microtime(true) - $start;
        } finally {
            pcntl_alarm(0);
            @unlink($sockPath);
        }

        $this->assertNull($response, 'a wedged exchange must refuse');
        $this->assertLessThan(4.0, $elapsed, 'the refusal is bounded by the seamed window, never the park');

        $log = (string) file_get_contents($logFile);
        $this->assertMatchesRegularExpression(
            '/dispatch-refusal: write-timeout job=' . self::HEX_ID . ' at=\d+\/' . preg_quote((string) strlen($message), '/') . '$/',
            $log,
            'the full-path wedge reports the distinct reason with real progress'
        );

        $channels = (new ReflectionProperty(Application::class, 'asyncChannels'))->getValue($app);
        $this->assertSame([], $channels, 'a refused dispatch holds no channel');
    }

    public function testHandlePathAdmitsLiveSlowWorkerThroughPostJobs(): void
    {
        // Acceptance-1 end to end through POST /jobs: a real worker accepts,
        // drains a 1 MiB RUN frame, and answers OK. The dispatcher must see
        // the accept inside the budget (202, pending→running on the ack) —
        // the no-false-refusal promise at the API surface, where every past
        // short-write regression would first show a wrong 500.
        $sockPath = sys_get_temp_dir() . '/phpdup-once-s18-live-' . uniqid('', true) . '.sock';
        $listener = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
        $this->assertIsResource($listener, "listener needed: {$errstr}");
        $this->streams[] = $listener;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $client = @stream_socket_accept($listener, 10);
            if ($client === false) {
                exit(1);
            }
            $frame = @stream_get_line($client, 16 * 1024 * 1024, "\n");
            if (!is_string($frame)) {
                exit(2);
            }
            $parts = explode(' ', $frame, 3);
            if (($parts[0] ?? '') !== 'RUN' || ($parts[1] ?? '') === '') {
                exit(3);
            }
            @fwrite($client, 'OK ' . $parts[1] . "\n");
            // Publish BEFORE the close: once-002's held-channel semantics
            // read a result-first close as success and a bare close as
            // worker death — the child must not be the second shape.
            file_put_contents($this->resultDir . '/' . $parts[1] . '.json', json_encode([
                'files' => 1, 'blocks' => 2, 'clusters' => 1, 'config' => [],
            ]));
            @fclose($client);
            exit(0);
        }
        $this->childPid = $pid;

        try {
            $app                          = $this->makeApp($sockPath);
            $app->dispatchAckTimeoutSeconds = 3;

            $start    = microtime(true);
            $response = $app->handle('POST', '/jobs', $this->handleBody(1024 * 1024), []);
            $elapsed  = microtime(true) - $start;

            $this->assertSame(202, $response['status'], 'a live worker draining at its own pace is never refused');
            $this->assertLessThan(6.0, $elapsed, 'the accept loop keeps serving within budget');
            $id = json_decode($response['body'], true)['job_id'];

            $this->assertSame(0, $this->awaitChildExit($pid), 'the worker child completed its ack turn');

            $poll = json_decode($app->handle('GET', '/jobs/' . $id, '', [])['body'], true);
            $this->assertSame(
                JobQueue::STATUS_COMPLETED,
                $poll['status'],
                'the ack landed inside the window and the published result settled as success — never a dispatch refusal'
            );
            $this->assertStringNotContainsString('failed to dispatch', (string) ($poll['error'] ?? ''));
        } finally {
            @unlink($sockPath);
        }
    }

    public function testEveryWriteIsDeadlineArmedBeforeItsFirstByte(): void
    {
        // Structural belt, mirroring the worker suite's deadline-math belts:
        // the finding was an UNARMED write — so the shape itself is pinned.
        // The loop arms before every fwrite attempt; exchangeAck writes
        // only THROUGH the armed helper; and the fatal single-attempt
        // strict-length check the finding named is gone for good.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Server/Application.php');

        $writer  = $this->methodBelt($src, 'writeFrameUnderDeadline');
        $this->assertLessThan(
            strpos($writer, '@fwrite('),
            strpos($writer, 'armStreamWindow('),
            'the write loop arms the timeout before the first byte goes out'
        );
        $this->assertGreaterThanOrEqual(2, substr_count($writer, 'logDispatchRefusal('), 'every abandoned leg reports a distinct reason');

        $exchange = $this->methodBelt($src, 'exchangeAck');
        $this->assertStringNotContainsString('@fwrite(', $exchange, 'no bare write may reappear beside the deadline');
        $this->assertStringContainsString('writeFrameUnderDeadline(', $exchange);
        $this->assertStringContainsString('armStreamWindow(', $exchange, 'the ack read rides the same window');
        $this->assertStringNotContainsString('$written !== strlen(', $src, 'the naive strict-length refusal stays dead');
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    private function requireForkHarness(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || !defined('SIGKILL')) {
            $this->markTestSkipped('fork/posix harness unavailable');
        }
        if (!function_exists('socket_create_pair')) {
            $this->markTestSkipped('sockets extension unavailable');
        }
    }

    /**
     * @return array{0: resource, 1: \Socket} parent-facing write stream, child-facing read end
     */
    private function tinyPair(): array
    {
        $pair = [];
        $made = @socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
        $this->assertTrue($made, 'socket_create_pair needed for the capped pair');
        // On this kernel series the in-flight cap of an AF_UNIX stream is
        // bound by the WRITE side's SO_SNDBUF (the reader's SO_RCVBUF is
        // measured but does not bind), so both ends are squeezed: ~1 KiB
        // options land at the SOCK_* floors of a couple of pages, forcing
        // genuine short writes without waiting on this host's 16 MiB
        // tuned backlog. (The int option shape is ['so' => N] — a bare
        // int is silently ignored.)
        socket_set_option($pair[0], SOL_SOCKET, SO_SNDBUF, ['so' => 1024]);
        socket_set_option($pair[1], SOL_SOCKET, SO_RCVBUF, ['so' => 1024]);
        // Only the reader end stays tracked: socket_export_stream() hands
        // the WRITE end's fd to the stream, and the Socket object becomes
        // invalid — closing it (in a fork child or the tearDown sweep) is
        // a TypeError.
        $this->sockets = [$pair[1]];
        $write = socket_export_stream($pair[0]);
        $this->assertIsResource($write);
        // The exported stream arrives non-blocking; the whole harness is
        // about blocking semantics under an ARMED timeout (short writes,
        // timed_out legs), so re-arm blocking like Application's real
        // client socket has it.
        stream_set_blocking($write, true);
        $this->streams[] = $write;
        return [$write, $pair[1]];
    }

    private function writeFrame($stream, string $message, string $jobId, float $deadline): bool
    {
        $method = new ReflectionMethod(Application::class, 'writeFrameUnderDeadline');

        return (bool) $method->invoke($this->bareApp(), $stream, $message, $jobId, $deadline);
    }

    private function exchangeAck(Application $app, string $jobId, string $message): ?string
    {
        $method = new ReflectionMethod(Application::class, 'exchangeAck');

        return $method->invoke($app, $jobId, $message);
    }

    private function bareApp(): Application
    {
        return new Application(new JobQueue(), null, null, null, $this->resultDir);
    }

    private function makeApp(string $sockPath): Application
    {
        return new Application(new JobQueue(), null, null, $sockPath, $this->resultDir);
    }

    /** One RUN frame with the payload padded to N junk bytes. */
    private function frame(int $junkBytes): string
    {
        return 'RUN ' . self::HEX_ID . ' {"paths":["src"],"junk":"' . str_repeat('A', $junkBytes) . "\"}\n";
    }

    /** A request body of the same shape, for the handle()-level leg. */
    private function handleBody(int $junkBytes): string
    {
        return '{"paths":["src"],"junk":"' . str_repeat('A', $junkBytes) . '"}';
    }

    /**
     * Bytes an un-accepted unix listener absorbs before its writer blocks
     * (slice-timed 1 MiB probes on a sacrificial socket), plus one chunk of
     * slack — the honest frame size to wedge past on THIS box.
     */
    private function calibrateUnacceptedBacklog(): int
    {
        $sockPath = sys_get_temp_dir() . '/phpdup-once-s18-calib-' . uniqid('', true) . '.sock';
        $listener = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
        $this->assertIsResource($listener, "calibration listener needed: {$errstr}");
        $conn = @stream_socket_client('unix://' . $sockPath, $errno, $errstr, 1);
        $this->assertIsResource($conn, "calibration connect needed: {$errstr}");

        stream_set_timeout($conn, 0, 200000);
        $absorbed = 0;
        $chunk    = str_repeat('B', 1024 * 1024);
        do {
            $written = @fwrite($conn, $chunk);
            if ($written === false) {
                break;
            }
            $absorbed += $written;
        } while ($written === strlen($chunk) && !stream_get_meta_data($conn)['timed_out'] && $absorbed < 64 * 1024 * 1024);

        @fclose($conn);
        @fclose($listener);
        @unlink($sockPath);

        return $absorbed;
    }

    private function startErrorLogCapture(): string
    {
        $file                 = (string) tempnam(sys_get_temp_dir(), 'phpdup-s18-log-');
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $file);
        $this->errorLogFile = $file;
        return $file;
    }

    /**
     * @return int the child's exit status
     */
    private function awaitChildExit(int $pid, float $budgetSeconds = 15.0): int
    {
        $deadline = microtime(true) + $budgetSeconds;
        while (true) {
            $status = 0;
            $reaped = pcntl_waitpid($pid, $status, WNOHANG);
            if ($reaped === $pid) {
                $this->childPid = null;

                return pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            }
            if (microtime(true) >= $deadline) {
                $this->fail('forked harness child never exited within budget');
            }
            usleep(10000);
        }
    }

    /** Extract one method's source by its unique signature line. */
    private function methodBelt(string $src, string $name): string
    {
        $start = strpos($src, 'function ' . $name);
        $this->assertIsInt($start, "{$name} must exist");
        $end = strpos($src, "\n    }\n", $start);
        $this->assertIsInt($end, "{$name} body end");

        return substr($src, $start, $end - $start);
    }
}
