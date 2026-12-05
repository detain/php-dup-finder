<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\UpdateCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * once-S43 (php-dup-finder-once-110, absorbing once-S09/once-025) — pins on
 * the self-update transports' wall-clock TOTAL deadlines and byte ceiling,
 * driven over forked loopback HTTP servers so the REAL arms run (the house
 * discipline once-S91 established: no substituted fetch, no network group).
 *
 * Lives under tests/Unit/Util/ (the once-S43 lane lock) rather than the
 * src/Cli mirror: it pins the UpdateCommand CLASS's transport contract
 * through a subclass seam, not its CLI behaviour — that stays in
 * tests/Unit/Cli/UpdateCommandTest.php, which this file deliberately does
 * not touch. The deadline/ceiling parameters are optional seam overrides
 * (same pattern as the once-S91 releasesSeam/downloadSeam), so every call
 * site keeps its original shape.
 *
 * Arm note: fetchJson/downloadFile select the >= 8.4 loop and the
 * pre-8.4 lazily-loaded helper internally (function_exists branch); the
 * assertions below are deliberately arm-agnostic — both transports refuse
 * a slow-drip IN-CALL since the shared read loop landed (once-189), which
 * is exactly what the elapsed bounds prove on every host. Deadline
 * injection goes through the protected override properties (the seam
 * class below) rather than extra parameters: the out-of-lock subclasses
 * in tests/Unit/Cli/UpdateCommandTest.php override fetchJson()/
 * downloadFile() at their exact original arity, which pins the real
 * signatures — the once-S43 contract keeps that legacy compatible (a
 * guard pin below re-asserts it in words by construction).
 *
 * Hermetic: ephemeral loopback ports, 127.0.0.1 literals, poll-until-
 * deadline reaping. The fork harness is mirrored per transport file (house
 * pattern: MlClientTest, MlPairClientTest, HttpTest each own a copy).
 */
final class UpdateCommandTransportTest extends TestCase
{
    private const CAP_GRACE = 3.0;

    public function testFetchJsonRefusesSlowDripInCall(): void
    {
        [$pid, $port, $server] = $this->forkDribbleHttpServer(array_fill(0, 21, 'x'), 0.3);
        try {
            $deadlineNs = (int) hrtime(true) + 1 * 1_000_000_000;
            $start      = microtime(true);
            $result     = (new S43TransportSeam())->callFetchJson("http://127.0.0.1:$port/releases/latest", [], $deadlineNs);
            $elapsed    = microtime(true) - $start;

            self::assertNull($result['json'], 'a drip past the total deadline must never surface plausible release data (once-S46 doctrine)');
            self::assertNull($result['status'], 'a refused transfer reports no status, not a laundered 200');
            self::assertNull($result['retryAfter']);
            // The fixture drip runs ~6.3s end to end; only an in-call abort
            // from the shared deadline loop can land inside this window —
            // the pre-once-S43 leg read the whole transfer first.
            self::assertLessThan(self::CAP_GRACE, $elapsed, 'the metadata GET must abort IN-CALL at the total deadline (once-110)');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testFetchJsonFileSchemeSeamStillDecodesWithoutHttpLayer(): void
    {
        // Once-S09's eradication moved the file:// seam through the same
        // transport arms: a header-less scheme keeps its contract (json
        // trusted, status null) and no warning fires where the wrapper
        // never binds the response-header symbol (failOnNotice guard).
        $path = tempnam(sys_get_temp_dir(), 's43fetch') . '.json';
        self::assertNotFalse(file_put_contents($path, '{"tag_name":"v9.9.9"}'));
        try {
            $result = (new S43TransportSeam())->callFetchJson('file://' . $path, []);
            self::assertNull($result['status']);
            self::assertSame(['tag_name' => 'v9.9.9'], $result['json']);
            self::assertNull($result['retryAfter']);
        } finally {
            @unlink($path);
        }
    }

    public function testDownloadFileRefusesSlowDripAndNamesTheDeadline(): void
    {
        [$pid, $port, $server] = $this->forkDribbleHttpServer(array_fill(0, 21, 'p'), 0.3);
        $dest = tempnam(sys_get_temp_dir(), 's43dl');
        try {
            [$io, $buffer] = $this->silentIo();
            $deadlineNs = (int) hrtime(true) + 1 * 1_000_000_000;
            $start      = microtime(true);
            $ok         = (new S43TransportSeam())->callDownloadFile("http://127.0.0.1:$port/phpdup.phar", (string) $dest, $io, $deadlineNs);
            $elapsed    = microtime(true) - $start;

            self::assertFalse($ok, 'a drip past the total deadline must never look like a completed download (shell-017 contract)');
            // Window-expiry aborts are attributed to the deadline (once-110
            // arm in pipeStream); the interrupted wording only survives a
            // sub-millisecond wrapper race — both are honest refusals, the
            // elapsed bound below is the load-bearing in-call proof.
            self::assertMatchesRegularExpression('/deadline|interrupted/', $buffer->fetch());
            self::assertLessThan(self::CAP_GRACE, $elapsed, 'the copy loop must abort IN-CALL (once-110)');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
            @unlink((string) $dest);
        }
    }

    public function testDownloadFileCompletesHonestTransferUnderDeadline(): void
    {
        // The happy path with the new parameters threaded: a single-slice
        // zero-gap drip IS a plain complete response; Content-Length must
        // still be satisfied byte-exactly (shell-017).
        $body = str_repeat('Q', 512);
        [$pid, $port, $server] = $this->forkDribbleHttpServer([$body], 0.0);
        $dest = tempnam(sys_get_temp_dir(), 's43ok');
        try {
            [$io] = $this->silentIo();
            self::assertTrue((new S43TransportSeam())->callDownloadFile("http://127.0.0.1:$port/phpdup.phar", (string) $dest, $io));
            self::assertSame($body, file_get_contents((string) $dest));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
            @unlink((string) $dest);
        }
    }

    public function testPipeStreamByteCapRefusesWithoutWritingExcess(): void
    {
        $in     = fopen('php://temp', 'r+');
        $dest   = tempnam(sys_get_temp_dir(), 's43cap');
        $out    = fopen((string) $dest, 'wb');
        self::assertIsResource($in);
        self::assertIsResource($out);
        fwrite($in, str_repeat('Z', 10));
        rewind($in);
        [$io, $buffer] = $this->silentIo();

        // pipeStream owns the destination close on every path; the file
        // itself is the observable: nothing over the ceiling may be in it.
        self::assertFalse((new S43TransportSeam())->callPipeStream($in, $out, null, $io, null, 5));
        self::assertSame('', (string) file_get_contents((string) $dest));
        self::assertStringContainsString('ceiling', $buffer->fetch());
        fclose($in);
        @unlink((string) $dest);
    }

    public function testPipeStreamExpiredDeadlineRefusesImmediately(): void
    {
        $in     = fopen('php://temp', 'r+');
        $dest   = tempnam(sys_get_temp_dir(), 's43dlx');
        $out    = fopen((string) $dest, 'wb');
        self::assertIsResource($in);
        self::assertIsResource($out);
        fwrite($in, 'data');
        rewind($in);
        [$io, $buffer] = $this->silentIo();

        $start = microtime(true);
        self::assertFalse((new S43TransportSeam())->callPipeStream($in, $out, null, $io, (int) hrtime(true) - 1, null));
        self::assertLessThan(0.5, microtime(true) - $start, 'a spent deadline must abort at the first loop turn');
        self::assertStringContainsString('deadline', $buffer->fetch());
        fclose($in);
        @unlink((string) $dest);
    }

    public function testPipeStreamFourArgSeamKeepsItsOriginalContract(): void
    {
        // The out-of-lock downloadSeam (tests/Unit/Cli) still passes four
        // args; the optional bounds must not change the honest-completion
        // verdict for a plain copy.
        $in     = fopen('php://temp', 'r+');
        $dest   = tempnam(sys_get_temp_dir(), 's43ok2');
        $out    = fopen((string) $dest, 'wb');
        self::assertIsResource($in);
        self::assertIsResource($out);
        fwrite($in, 'payload');
        rewind($in);
        [$io] = $this->silentIo();

        self::assertTrue((new S43TransportSeam())->callPipeStream($in, $out, 7, $io));
        self::assertSame('payload', file_get_contents((string) $dest));
        fclose($in);
        @unlink((string) $dest);
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * @return array{0: SymfonyStyle, 1: BufferedOutput}
     */
    private function silentIo(): array
    {
        $buffer = new BufferedOutput();
        return [new SymfonyStyle(new ArrayInput([]), $buffer), $buffer];
    }

    /**
     * One-shot server dribbling the body slice-by-slice with a fixed gap
     * (a single zero-gap slice is a plain complete response). The client
     * side needs no reader: every byte fits the socket buffer, so the
     * child always finishes by serving.
     *
     * @param list<string> $slices
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkDribbleHttpServer(array $slices, float $gapSec, int $acceptTimeoutSec = 8): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            self::markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('forked HTTP server reaper requires posix_kill');
        }
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            self::markTestSkipped("loopback bind unavailable: $errstr");
        }
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(0, $port);

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($server);
            self::markTestSkipped('pcntl_fork failed');
        }
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $conn = @stream_socket_accept($server, $acceptTimeoutSec);
            if ($conn === false) {
                fclose($server);
                exit(1);
            }
            stream_set_timeout($conn, $acceptTimeoutSec);
            $request = '';
            while (!str_contains($request, "\r\n\r\n")) {
                $chunk = fread($conn, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $request .= $chunk;
            }
            $body = implode('', $slices);
            @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n");
            fflush($conn);
            foreach ($slices as $slice) {
                if ($gapSec > 0.0) {
                    usleep((int) round($gapSec * 1_000_000));
                }
                @fwrite($conn, $slice);
                fflush($conn);
            }
            fclose($conn);
            fclose($server);
            exit(0);
        }
        return [$pid, $port, $server];
    }

    /**
     * Bounded reap (poll-until-deadline, house discipline).
     */
    private function reapForkedHttpServer(int $pid): void
    {
        $status   = 0;
        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            $reaped = pcntl_waitpid($pid, $status, WNOHANG);
            if ($reaped === $pid) {
                return;
            }
            if ($reaped === -1) {
                self::fail("pcntl_waitpid failed for forked server $pid");
            }
            usleep(20_000);
        }
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        self::fail("forked HTTP server $pid never finished — client stalled or never connected");
    }
}

/**
 * Protected-method seam (house pattern of S91UpdateCommand/TestUpdateCommand
 * in tests/Unit/Cli): exposes the transports with their optional once-S43
 * parameters so the pins drive the REAL arms.
 */
final class S43TransportSeam extends UpdateCommand
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int|null, json: array<string, mixed>|null, retryAfter: int|null}
     */
    public function callFetchJson(string $url, array $headers = [], ?int $deadlineNs = null): array
    {
        $this->fetchDeadlineOverride = $deadlineNs;
        try {
            return $this->fetchJson($url, $headers);
        } finally {
            $this->fetchDeadlineOverride = null;
        }
    }

    public function callDownloadFile(string $url, string $dest, SymfonyStyle $io, ?int $deadlineNs = null): bool
    {
        $this->downloadDeadlineOverride = $deadlineNs;
        try {
            return $this->downloadFile($url, $dest, $io);
        } finally {
            $this->downloadDeadlineOverride = null;
        }
    }

    /**
     * shell-S39 test seam (mirrors the idiom in UpdateCommandTest): the
     * file:// fixture idiom and the forked-loopback http wire legs pass;
     * every other URL faces the REAL venue scheme grammar.
     */
    #[\Override]
    protected function downloadSchemeRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') || str_starts_with($url, 'http://127.0.0.1:')
            ? null
            : parent::downloadSchemeRefusal($url);
    }

    /**
     * @param resource $inHandle
     * @param resource $outHandle
     */
    public function callPipeStream($inHandle, $outHandle, ?int $expectedBytes, SymfonyStyle $io, ?int $deadlineNs = null, ?int $maxBytes = null): bool
    {
        return $this->pipeStream($inHandle, $outHandle, $expectedBytes, $io, $deadlineNs, $maxBytes);
    }
}
