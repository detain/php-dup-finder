<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\UpdateCommand;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * shell-S24 pins (php-dup-finder-shell-025): the release-metadata fetch
 * in UpdateCommand::fetchJson() is byte-capped. Before this fix the leg
 * read the reply with {@see Http::NO_BYTE_CAP} on BOTH transport arms,
 * so a lying or hostile endpoint could stream an unbounded body straight
 * into the update process's memory over the metadata call.
 *
 * The contract pinned here:
 *   - a reply that DECLARES a Content-Length over the ceiling is refused
 *     on the >= 8.4 arm before any body byte is read (pin 1 times this:
 *     the client refuses inside the first drip tick, not at drip end);
 *   - an undeclared (or lying) body stops after cap+1 bytes — the read
 *     is memory-bounded — and the whole reply is refused, never
 *     truncated or decoded (pin 2 measures the bound, pin 4 the
 *     cap+1 decision);
 *   - a valid envelope AT the cap still decodes (pin 3 — the boundary
 *     distinction that a naive `strlen >= cap` cure would break);
 *   - seam transports (file://) keep working within cap and are capped
 *     by the PRODUCTION constant, not just by the test seam (pins 5-6);
 *   - the refusal surfaces LOUDLY at the user interface with the cap in
 *     bytes, and the internal constant is NOT named (E-50 once-098:
 *     argv-facing copy never leaks internal identifiers — pin 7 drives
 *     the real execute()).
 *
 * Mutation reasoning: pins 1, 2, 4, 6, 7 all FAIL on the pre-fix code
 * (no refusal key exists, the read is uncapped); pin 3 fails the naive
 * off-by-one cure; pin 5 is the required acceptance regression lock
 * ("valid within-cap envelope still decodes") and passes either way.
 *
 * The forked servers are the house fixtures (loopback socket pair +
 * /tmp files; nothing here dials anything but 127.0.0.1 or a local
 * file). The dribble servers are force-killed in cleanup: the in-call
 * refusal and the elapsed assertion already prove the CLIENT left the
 * stream first — waiting a full drip would just tax the suite.
 */
final class UpdateCommandFetchCapTest extends TestCase
{
    /** Seam cap used by the socket pins — deliberately tiny so the drip shapes stay cheap. */
    private const SMALL_CAP = 64;

    /** Production ceiling the class must mint (acceptance: named MAX_BODY_BYTES-posture constant). */
    private const PRODUCTION_CAP = 4_194_304;

    private string $scratchDir = '';

    #[\Override]
    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/s24fetchcap-' . bin2hex(random_bytes(6));
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $this->scratchDir = $dir;
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->scratchDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->scratchDir);
    }

    // ------------------------------------------------------------------
    // Pin 1 — declared over-cap: refused in-call, loudly, without
    //         ever waiting on the advertised drip.
    // ------------------------------------------------------------------

    public function testDeclaredOversizeDribbleIsRefusedInCallWithoutReadingBody(): void
    {
        $body = str_repeat('A', 500); // 70 slices of 500 = 35_000 declared bytes
        [$pid, $port, $server] = $this->forkRawHttpServer(
            "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n",
            array_fill(0, 70, $body),
            0.05,
        );

        $start  = microtime(true);
        $result = (new S24CapSeam())->callFetchJson("http://127.0.0.1:$port/releases/latest", self::SMALL_CAP);
        $elapsed = microtime(true) - $start;
        $this->forceReap($pid);
        fclose($server);

        self::assertNotNull($result['refusal'], 'an over-cap Content-Length must be refused, not streamed');
        self::assertNull($result['json']);
        self::assertSame(200, $result['status'], 'the refusal is still honest about the status layer');
        self::assertStringContainsString('64-byte metadata ceiling', (string) $result['refusal']);
        self::assertStringNotContainsString('MAX_BODY_BYTES', (string) $result['refusal'],
            'E-50 once-098: the refusal is argv-facing copy — the human ceiling is named, the internal constant is not');
        // The drip runs ~3.5s in total; a client that refuses at the
        // header never waits past the first tick. (>= 8.4 arm refuses at
        // header time; the pre-8.4 arm stops at cap+1 bytes, so both are
        // far inside the drip's own length. The uncapped pre-fix read
        // took the whole 3.5s and produced no refusal at all.)
        self::assertLessThan(2.0, $elapsed, 'the cap decision must be in-call, not at stream end');
    }

    // ------------------------------------------------------------------
    // Pin 2 — undeclared over-cap: memory-bounded read, whole refusal.
    // ------------------------------------------------------------------

    public function testUndeclaredOversizeBodyIsRefusedWithMemoryBoundedRead(): void
    {
        $chunk = str_repeat('B', 8192);
        [$pid, $port, $server] = $this->forkRawHttpServer(
            // No Content-Length at all: Connection: close frames the body,
            // so ONLY the capped read can bound the client.
            "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n",
            array_fill(0, 512, $chunk), // 4 MiB of never-declared body
            0.0,
        );

        $before = memory_get_usage();
        $start  = microtime(true);
        $result = (new S24CapSeam())->callFetchJson("http://127.0.0.1:$port/releases/latest", self::SMALL_CAP);
        $elapsed = microtime(true) - $start;
        $delta   = memory_get_usage() - $before;
        $this->forceReap($pid);
        fclose($server);

        self::assertNotNull($result['refusal'], 'a 4 MiB undeclared body must be refused whole');
        self::assertNull($result['json']);
        self::assertStringContainsString('64-byte metadata ceiling', (string) $result['refusal']);
        // Pre-fix the read was uncapped and this delta was multi-MB; the
        // capped loop requests exactly cap+1 bytes ( shrinking its chunk
        // ask to the remaining room), so the buffer cannot follow the
        // stream.
        self::assertLessThan(500_000, $delta, 'the metadata read must stay memory-bounded at cap+1');
        self::assertLessThan(3.0, $elapsed, 'the client must stop at the ceiling, not at the stream end');
    }

    // ------------------------------------------------------------------
    // Pins 3/4 — the cap+1 boundary: AT the cap decodes, ONE OVER is
    //           refused whole (even though it is a perfectly valid body).
    // ------------------------------------------------------------------

    public function testBodyExactlyAtCapStillDecodes(): void
    {
        $body = $this->jsonEnvelopeOfLength(self::SMALL_CAP);
        [$pid, $port, $server] = $this->forkRawHttpServer(
            "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n",
            [$body],
            0.0,
        );

        $result = (new S24CapSeam())->callFetchJson("http://127.0.0.1:$port/releases/latest", self::SMALL_CAP);
        $this->reapForkedHttpServer($pid);
        fclose($server);

        self::assertSame(200, $result['status']);
        self::assertNull($result['refusal'] ?? null, 'exactly-at-cap is within cap, not over it');
        self::assertIsArray($result['json'], 'a cap-length valid envelope must still decode');
        self::assertSame('v1.2.3', $result['json']['tag_name'] ?? null);
    }

    public function testBodyOneByteOverCapIsRefusedWholeEvenWhenValid(): void
    {
        $body = $this->jsonEnvelopeOfLength(self::SMALL_CAP + 1);
        [$pid, $port, $server] = $this->forkRawHttpServer(
            "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n",
            [$body],
            0.0,
        );

        $result = (new S24CapSeam())->callFetchJson("http://127.0.0.1:$port/releases/latest", self::SMALL_CAP);
        $this->reapForkedHttpServer($pid);
        fclose($server);

        // The byte the read goes one past exists ONLY to tell cap from
        // cap+1 — so a valid 65-byte body shares the oversized verdict:
        // honest metadata below the ceiling, nothing of it decoded above.
        self::assertNotNull($result['refusal']);
        self::assertStringContainsString('64-byte metadata ceiling', (string) $result['refusal']);
        self::assertNull($result['json']);
    }

    // ------------------------------------------------------------------
    // Pin 5 — seam transport (file://) within cap still decodes.
    // ------------------------------------------------------------------

    public function testFileSchemeWithinCapStillDecodes(): void
    {
        $path = $this->scratchFile('small.json');
        file_put_contents($path, '{"tag_name":"v1.2.3"}');

        $result = (new S24CapSeam())->callFetchJson('file://' . $path, self::SMALL_CAP);

        self::assertNull($result['status'], 'file:// keeps its no-HTTP-layer contract');
        self::assertNull($result['refusal'] ?? null);
        self::assertIsArray($result['json']);
        self::assertSame('v1.2.3', $result['json']['tag_name'] ?? null);
    }

    // ------------------------------------------------------------------
    // Pin 6 — the ceiling itself: named constant, production default.
    // ------------------------------------------------------------------

    public function testProductionCeilingIsTheNamedConstantAndBindsWithoutTheSeam(): void
    {
        $reflection = new ReflectionClass(UpdateCommand::class);
        $constant   = $reflection->getReflectionConstant('MAX_BODY_BYTES');
        self::assertNotNull($constant, 'shell-S24 must mint the named ceiling constant');
        self::assertTrue($constant->isPrivate(), 'the ceiling is class posture, not public surface');
        self::assertSame(self::PRODUCTION_CAP, $constant->getValue());

        // 5 MiB of VALID release-shaped JSON over the production default
        // (seam null): uncapped pre-fix code decoded it happily; the
        // capped read stops at cap+1 and refuses whole, naming the
        // production bytes in the refusal.
        $path = $this->scratchFile('big.json');
        file_put_contents($path, $this->jsonEnvelopeOfLength(5 * 1024 * 1024));

        $result = (new S24CapSeam())->callFetchJson('file://' . $path, null);
        self::assertNotNull($result['refusal'], 'the production default must cap even without the seam');
        self::assertNull($result['json']);
        self::assertStringContainsString('4,194,304-byte metadata ceiling', (string) $result['refusal']);
        self::assertStringNotContainsString('MAX_BODY_BYTES', (string) $result['refusal'],
            'E-50 once-098: the production-cap refusal names the bytes, not the constant');
    }

    // ------------------------------------------------------------------
    // Pin 7 — the user surface: execute() refuses loudly, exit 1.
    // ------------------------------------------------------------------

    public function testExecuteRefusesOversizedMetadataLoudlyAtTheUserSurface(): void
    {
        $path = $this->scratchFile('oversize-release.json');
        // A perfectly well-formed release envelope one cap over: pre-fix
        // this flowed into the release logic (the laundering class this
        // whole transport already refuses on status); post-fix it never
        // fully reads.
        file_put_contents($path, $this->jsonEnvelopeOfLength(self::PRODUCTION_CAP + 1));

        $command                  = new S24Command();
        $command->apiUrl          = 'file://' . $path;
        $command->fakePharPath    = $this->scratchFile('fake.phar');
        file_put_contents($command->fakePharPath, 'not-a-phar');

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $printed = $output->fetch();

        self::assertSame(1, $exit);
        // Single-token assertions: the Symfony error block wraps, so the
        // pins name fragments that cannot be split by a line break.
        self::assertStringNotContainsString('MAX_BODY_BYTES', $printed,
            'E-50 once-098: the user surface carries the human-formatted ceiling, never the internal constant');
        self::assertStringContainsString('4,194,304', $printed);
        self::assertStringContainsString('metadata', $printed);
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * Valid release-shaped JSON body of EXACTLY $bytes — the boundary
     * pins need whole-byte control, and the self-assert makes a miscount
     * fail loudly instead of quietly testing the wrong edge.
     */
    private function jsonEnvelopeOfLength(int $bytes): string
    {
        $prefix = '{"tag_name":"v1.2.3","pad":"';
        $suffix = '"}';
        $pad    = $bytes - strlen($prefix) - strlen($suffix);
        self::assertGreaterThan(0, $pad);
        $body = $prefix . str_repeat('p', $pad) . $suffix;
        self::assertSame($bytes, strlen($body));
        self::assertIsArray(json_decode($body, true), 'the boundary fixture must itself be valid JSON');

        return $body;
    }

    private function scratchFile(string $name): string
    {
        return $this->scratchDir . '/' . $name;
    }

    /**
     * One-shot loopback server writing the RAW header text verbatim (so
     * a pin can omit Content-Length entirely), then the slices with
     * $gapSec between writes — the forkDribbleHttpServer shape from
     * tests/Unit/Util/UpdateCommandTransportTest.php, header-side free.
     *
     * @param list<string> $slices
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkRawHttpServer(string $headerText, array $slices, float $gapSec, int $acceptTimeoutSec = 8): array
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
            @fwrite($conn, $headerText);
            fflush($conn);
            foreach ($slices as $slice) {
                if ($gapSec > 0.0) {
                    usleep((int) round($gapSec * 1_000_000));
                }
                $written = @fwrite($conn, $slice);
                fflush($conn);
                if ($written === false || $written === 0) {
                    // The over-cap client left the stream — that IS the
                    // point; the child must finish for the reap.
                    break;
                }
            }
            fclose($conn);
            fclose($server);
            exit(0);
        }
        return [$pid, $port, $server];
    }

    /**
     * Bounded reap (poll-until-deadline, house discipline) — for the
     * zero-gap single-shot servers that always finish by serving.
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

    /**
     * Drip-server cleanup: the assertions already ran, and the client
     * demonstrably left the stream first (in-call refusal + elapsed), so
     * the remaining drip seconds are suite tax, not evidence.
     */
    private function forceReap(int $pid): void
    {
        $status = 0;
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
    }
}

/**
 * Protected-method seam (house pattern of S43TransportSeam in
 * tests/Unit/Util): exposes fetchJson with the shell-S24 cap override so
 * the pins drive the REAL transport arms at cheap tiny ceilings. The cap
 * is steered per call and reset in the finally, mirroring the deadline
 * seam's discipline — production code never sets the property.
 */
final class S24CapSeam extends UpdateCommand
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int|null, json: array<string, mixed>|null, retryAfter: int|null, refusal?: string|null}
     */
    public function callFetchJson(string $url, ?int $cap, array $headers = []): array
    {
        $this->fetchCapOverride = $cap;
        try {
            return $this->fetchJson($url, $headers);
        } finally {
            $this->fetchCapOverride = null;
        }
    }
}

/**
 * Environment-steered harness (S91UpdateCommand shape): REAL execute(),
 * REAL fetchJson over the seam URL — the refusal must be loud at the
 * user surface, which only the full command path can show. Nothing here
 * dials anything but 127.0.0.1/local files.
 */
final class S24Command extends UpdateCommand
{
    public string $fakePharPath = '';

    public string $apiUrl = '';

    #[\Override]
    protected function releasesApiUrl(): string
    {
        return $this->apiUrl;
    }

    #[\Override]
    protected function runningPharPath(): string
    {
        return $this->fakePharPath;
    }

    #[\Override]
    protected function runningVersion(): string
    {
        return '0.0.0';
    }

    #[\Override]
    protected function githubToken(): string
    {
        return '';
    }
}
