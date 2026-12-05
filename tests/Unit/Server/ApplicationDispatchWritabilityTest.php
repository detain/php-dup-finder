<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * shell-S05 (php-dup-finder-shell-003): the serve→worker dispatch write is
 * no longer a blind `@fwrite` — every write attempt is gated on a
 * stream_select WRITABILITY slice bounded by the dispatch ack window
 * (the write direction of the shell-S04 doctrine: select takes its own
 * microseconds budget and provably cannot outlive it, so a wedged,
 * never-reading worker cannot park the accept loop inside the kernel past
 * the bound).
 *
 * The pin set, mirroring the repo's established dispatch harnesses
 * (ApplicationSlowWorkerAckTest's real-transport/calibration idioms,
 * ApplicationTest's seamed-window idiom):
 *
 *  - full dispatch-path wedge over a REAL never-drained transport:
 *    `dispatchToWorker` answers the loud DISPATCH_REJECTED verdict inside
 *    the seamed window with the existing `write-timeout` refusal line,
 *    and the SERIAL continuation leg proves the accept loop kept serving
 *    (a second dispatch right after still resolves inside its own window
 *    and lands its once-002 BUFFERED admission);
 *  - valid-frame path byte-unchanged: a live worker that answers `OK`
 *    captures the RUN frame byte-exactly through the gate and the
 *    dispatch settles ACCEPTED — no false refusal, no duplicated or
 *    reordered fragment;
 *  - structural belts: the gate precedes every write attempt, select is
 *    the gate's only wait, the ack read keeps its window installed AFTER
 *    the write (acceptance-2 position law), and the bare blind write the
 *    finding named stays dead.
 *
 * Mutation reading (why the belt, not just the timing, carries the fix):
 * on THIS kernel series a blind `@fwrite` also happens to return inside
 * its armed slice (SO_SNDTIMEO is honoured on AF_UNIX streams), so the
 * stall pins alone could not distinguish gated from blind locally. The
 * gate's teeth are the PROOF: select is bound by its own explicit budget
 * and cannot outlive it, while a parked blocking send lives inside one
 * kernel call whose timeout arming is a documented-read-side promise the
 * finding refused to trust. Reverting the gate to a blind `@fwrite`
 * reddens testWritabilityGatePrecedesEveryWriteAttempt deterministically
 * (the gate call vanishes from the write loop), and reddening
 * testValidFrameStillAcksByteExactly guards the gate never mutates the
 * healthy path. See reviews/exec/shell-S05.impl.md.
 */
final class ApplicationDispatchWritabilityTest extends TestCase
{
    /** A mint-shaped job id (16 lowercase hex), per AnalysisWorker::JOB_ID_PATTERN. */
    private const HEX_ID = '0123456789abcdef';

    /** Slack past the measured absorb — the kernel grows buffers under load. */
    private const WEDGE_SLACK_BYTES = 8 * 1024 * 1024;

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
        $this->resultDir = sys_get_temp_dir() . '/phpdup-shell-s05-' . uniqid() . '-results';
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
        if ($this->childPid !== null && function_exists('pcntl_waitpid')) {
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

    public function testWedgedDispatchRefusesAndSerialDispatchContinues(): void
    {
        // Acceptance-1 at the dispatch door: a worker transport whose peer
        // never reads (live listener, nobody accepting/draining — the
        // backlog is its incoming queue) cannot block dispatch past the
        // seamed window. The frame is sized past THIS box's measured
        // absorb, so the saturation is transport-honest; the verdict is
        // the existing loud DISPATCH_REJECTED, quantified on the operator
        // channel; and a second dispatch right after proves the accept
        // loop kept serving serially.
        $absorb = $this->calibrateUnacceptedBacklog();

        $sockPath = sys_get_temp_dir() . '/phpdup-s05-wedge-' . uniqid('', true) . '.sock';
        $listener = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
        $this->assertIsResource($listener, "listener needed: {$errstr}");
        $this->streams[] = $listener; // held but never accepted — the wedged shape

        $app = $this->makeApp($sockPath);
        $app->dispatchAckTimeoutSeconds = 1;

        $logFile = $this->startErrorLogCapture();
        $config  = $this->config($absorb + self::WEDGE_SLACK_BYTES);
        $total   = strlen($this->wireFrame(self::HEX_ID, $config));

        // Regression breaker: the pre-cure blind write parks inside one
        // C-level send no PHP handler can interleave; the DEFAULT SIGALRM
        // action kills the process so a stall dies loudly instead of
        // hanging the suite. Post-gate the bound returns far earlier.
        $breakable = function_exists('pcntl_alarm') && defined('SIGALRM');
        if ($breakable) {
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(8);
        }

        try {
            $start1   = microtime(true);
            $verdict1 = $this->dispatchToWorker($app, self::HEX_ID, $config);
            $elapsed1 = microtime(true) - $start1;

            $this->assertSame(
                $this->constant('DISPATCH_REJECTED'),
                $verdict1,
                'a wedged never-reading worker must settle as the loud dispatch rejection'
            );
            $this->assertGreaterThanOrEqual(0.9, $elapsed1, 'the refused dispatch genuinely spent its window');
            $this->assertLessThan(2.5, $elapsed1, 'the gate refuses AT the bound, never past it');

            // Serial continuation: the very same app + transport answers a
            // right-following dispatch inside its OWN window — the loop is
            // alive. The small frame drains into the (freed) backlog of the
            // live listener nobody read, which is an admission: BUFFERED,
            // never a parked kernel wait.
            $start2   = microtime(true);
            $verdict2 = $this->dispatchToWorker($app, strrev(self::HEX_ID), $this->config(512));
            $elapsed2 = microtime(true) - $start2;

            $this->assertSame($this->constant('DISPATCH_BUFFERED'), $verdict2, 'the accept loop kept serving');
            $this->assertLessThan(2.5, $elapsed2, 'the continuation dispatch stays inside its own seamed window');
        } finally {
            if ($breakable) {
                pcntl_alarm(0);
            }
        }

        $log = (string) file_get_contents($logFile);
        $this->assertMatchesRegularExpression(
            '/dispatch-refusal: write-timeout job=' . self::HEX_ID . ' at=\d+\/' . preg_quote((string) $total, '/') . '$/',
            $log,
            'the wedge refusal rides the existing loud venue with frame progress'
        );
        $this->assertStringNotContainsString(
            'job=' . strrev(self::HEX_ID),
            $log,
            'the continuation leg is an admission, not a second refusal'
        );

        $channels = (new ReflectionProperty(Application::class, 'asyncChannels'))->getValue($app);
        $this->assertIsResource($channels[strrev(self::HEX_ID)] ?? null, 'the buffered channel stays held for the late verdict');
        $this->streams[] = $channels[strrev(self::HEX_ID)];
        $this->assertArrayNotHasKey(self::HEX_ID, $channels, 'a refused dispatch holds no channel');
    }

    public function testValidFrameStillAcksByteExactlyThroughTheGate(): void
    {
        // Acceptance-1's "no behavior change for valid frames", end to end
        // at the dispatch door: a real worker accepts, reads the RUN frame,
        // and answers OK — the gate admits each slice immediately, the
        // worker sees the frame byte-exactly (one line, no duplication),
        // and the verdict is ACCEPTED inside a fraction of the window.
        $this->requireForkHarness();

        $sockPath = sys_get_temp_dir() . '/phpdup-s05-live-' . uniqid('', true) . '.sock';
        $listener = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
        $this->assertIsResource($listener, "listener needed: {$errstr}");
        $this->streams[] = $listener;

        $capture = $this->resultDir . '/frame.capture';
        $pid     = pcntl_fork();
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
            file_put_contents($capture, $frame . "\n");
            $parts = explode(' ', $frame, 3);
            if (($parts[0] ?? '') !== 'RUN' || ($parts[1] ?? '') === '') {
                exit(3);
            }
            @fwrite($client, 'OK ' . $parts[1] . "\n");
            @fclose($client);
            exit(0);
        }
        $this->childPid = $pid;

        try {
            $app = $this->makeApp($sockPath);
            $app->dispatchAckTimeoutSeconds = 3;

            $config   = $this->config(64 * 1024);
            $start    = microtime(true);
            $verdict  = $this->dispatchToWorker($app, self::HEX_ID, $config);
            $elapsed  = microtime(true) - $start;

            $this->assertSame($this->constant('DISPATCH_ACCEPTED'), $verdict, 'a live answering worker is accepted through the gate exactly as before it');
            $this->assertLessThan(2.5, $elapsed, 'the gate adds no wait to the healthy path');

            $this->assertSame(0, $this->awaitChildExit($pid), 'the worker child completed its ack turn');
            $this->assertSame(
                $this->wireFrame(self::HEX_ID, $config),
                (string) file_get_contents($capture),
                'the worker saw exactly one byte-identical RUN frame — the gate never fragments or replays'
            );
        } finally {
            @unlink($sockPath);
        }
    }

    public function testWritabilityGatePrecedesEveryWriteAttempt(): void
    {
        // Structural belt — the deterministic mutation discriminator (see
        // the class docblock): reverting the gate to a blind `@fwrite`
        // removes the gate call from the write loop and reddens this pin
        // even where the stall timing happens to stay bounded.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Server/Application.php');

        $writer = $this->methodBelt($src, 'writeFrameUnderDeadline');
        $this->assertIsInt(strpos($writer, 'socketWritable('), 'the write loop must gate on writability');
        $this->assertLessThan(
            strpos($writer, '@fwrite('),
            strpos($writer, 'socketWritable('),
            'every @fwrite attempt is preceded by the select-writability gate'
        );
        $this->assertLessThan(
            strpos($writer, '@fwrite('),
            strpos($writer, 'armStreamWindow('),
            'the once-S18 slice arming still precedes the first byte (belt retained)'
        );
        $this->assertGreaterThanOrEqual(2, substr_count($writer, 'logDispatchRefusal('), 'every abandoned leg still reports a distinct reason');

        $gate = $this->methodBelt($src, 'socketWritable');
        $this->assertStringContainsString('stream_select(', $gate, 'the gate IS a select-writability wait');
        $this->assertStringContainsString('ACK_ARM_SLICE_SECONDS', $gate, 'the gate shares the slice subdivision');
        $this->assertStringNotContainsString('usleep', $gate, 'the gate never busy-sleeps');
        $this->assertStringNotContainsString('sleep(', $gate, 'the gate never busy-sleeps');
        $this->assertStringNotContainsString('@fwrite', $gate, 'the gate only asks, never writes');

        $exchange = $this->methodBelt($src, 'exchangeAck');
        $this->assertStringNotContainsString('@fwrite(', $exchange, 'no bare write may reappear beside the deadline');
        $writeCall  = strpos($exchange, 'writeFrameUnderDeadline(');
        $readWindow = strpos($exchange, 'armStreamWindow(', $writeCall === false ? 0 : $writeCall);
        $this->assertIsInt($writeCall, 'exchangeAck must push the frame through the armed helper');
        $this->assertIsInt($readWindow, 'the ack read must ride the window');
        $this->assertLessThan($readWindow, $writeCall, 'the read-deadline install keeps its position AFTER the write (acceptance-2)');
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    private function requireForkHarness(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || !defined('SIGKILL')) {
            $this->markTestSkipped('fork/posix harness unavailable');
        }
    }

    /** Bytes an un-accepted unix listener absorbs before its writer blocks. */
    private function calibrateUnacceptedBacklog(): int
    {
        $sockPath = sys_get_temp_dir() . '/phpdup-s05-calib-' . uniqid('', true) . '.sock';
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

        $this->assertGreaterThan(0, $absorbed, 'calibration must measure a real absorb');

        return $absorbed;
    }

    /** @return Application async-mode app wired to the given worker socket */
    private function makeApp(string $sockPath): Application
    {
        return new Application(new JobQueue(), null, null, $sockPath, $this->resultDir);
    }

    /** A junk-padded RUN frame payload (the config JSON the wire carries). */
    private function config(int $junkBytes): string
    {
        return '{"paths":["src"],"junk":"' . str_repeat('A', $junkBytes) . '"}';
    }

    /** The exact bytes dispatchToWorker composes for a jobId + config pair. */
    private function wireFrame(string $jobId, string $configJson): string
    {
        return "RUN {$jobId} {$configJson}\n";
    }

    private function dispatchToWorker(Application $app, string $jobId, string $configJson): string
    {
        $method = new ReflectionMethod(Application::class, 'dispatchToWorker');

        return (string) $method->invoke($app, $jobId, $configJson);
    }

    /** @return mixed the value of a private Application verdict constant */
    private function constant(string $name)
    {
        return (new ReflectionClass(Application::class))->getReflectionConstant($name)?->getValue();
    }

    private function startErrorLogCapture(): string
    {
        $file                   = (string) tempnam(sys_get_temp_dir(), 'phpdup-s05-log-');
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
