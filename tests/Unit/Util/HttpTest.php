<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\Http;

/**
 * once-S89 (php-dup-finder-once-112) — direct pins on the shared JSON
 * POST transport the two Ml clients collapsed onto.
 *
 * The clients' own suites (tests/Unit/Ml/*) keep their era pins and now
 * drive Util\Http THROUGH the reflection seams; this file tests the
 * helper on its own contract: refusals dial nothing (honest-fail, the
 * once-S46 doctrine — a null verdict must never be a plausible empty
 * one), the pin shapes are honored on the wire, the byte ceiling is
 * exact, non-2xx is refused, and — the structural half of the twin
 * collapse — no file on the always-compiled transport path carries a
 * compiled read of the PHP 8.5-deprecated response-header magic
 * variable (the divergence bug once-112 caught: MlClient's stream leg
 * kept the never-taken ternary mention its twin had isolated behind
 * LegacyStreamPost; the collapse left exactly ONE correct leg — and
 * since once-S43 (php-dup-finder-once-189, absorbing once-S09/once-025)
 * that isolated helper is the single magic-read home for EVERY wrapper
 * dial in the tree, Ml transport and self-update alike, its deadline
 * loop shared with this class through {@see Http::readStreamUntil()}).
 *
 * Hermetic by construction: forked loopback one-shot HTTP servers on
 * ephemeral ports (the house harness, mirrored from MlClientTest),
 * poll-until-deadline reaping, no fixed sleeps, no resolver traffic
 * (every dial target is the 127.0.0.1 literal), no live network.
 */
final class HttpTest extends TestCase
{
    /** Small explicit cap: Http takes the ceiling as a parameter (once-S89 layering — the policy constant stays with the Ml clients). */
    private const CAP = 64;

    private static function requireCurl(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('ext-curl not loaded; curl seam untestable here');
        }
    }

    // =====================================================================
    // Honest refusal: pins/pin null → no body AND no dial.
    // =====================================================================

    public function testCurlPinningRefusalDialsNothing(): void
    {
        self::requireCurl();
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse(), 2);
        try {
            self::assertNull(Http::curlPost("http://127.0.0.1:$port/score", '{}', null, null, 2, self::CAP));
            $this->assertNoConnectionArrived($server);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testStreamPinningRefusalDialsNothing(): void
    {
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse(), 2);
        try {
            self::assertNull(Http::streamPost(null, '{}', 2, self::CAP));
            $this->assertNoConnectionArrived($server);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    // =====================================================================
    // curl leg: fresh handle, literal pins, cap, status, reuse contract.
    // =====================================================================

    public function testCurlPostRoundTripsWithEmptyPinsOnLiteralHost(): void
    {
        self::requireCurl();
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse());
        try {
            $resp = Http::curlPost("http://127.0.0.1:$port/score", '{"pairs":[]}', [], null, 3, 1_048_576);
            self::assertIsString($resp, 'fresh-handle curl dial of a literal host failed');
            self::assertStringContainsString('POST /score', $resp);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlPostRefusesNon2xx(): void
    {
        self::requireCurl();
        $response = "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 6\r\n\r\nnope!!";
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $r): string => $response, 5, 1);
        try {
            self::assertNull(Http::curlPost("http://127.0.0.1:$port/score", '{}', [], null, 3, self::CAP));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlAcceptsBodyExactlyAtCap(): void
    {
        self::requireCurl();
        $at  = str_repeat('A', self::CAP);
        $resp = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($at) . "\r\n\r\n" . $at;
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $r): string => $resp, 5, 1);
        try {
            self::assertSame($at, Http::curlPost("http://127.0.0.1:$port/score", '{}', [], null, 3, self::CAP));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlRefusesBodyOneByteOverCap(): void
    {
        self::requireCurl();
        $over  = str_repeat('B', self::CAP + 1);
        $resp = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($over) . "\r\n\r\n" . $over;
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $r): string => $resp, 5, 1);
        try {
            self::assertNull(Http::curlPost("http://127.0.0.1:$port/score", '{}', [], null, 3, self::CAP));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlPostReusesProvidedHandleWithoutStateBleed(): void
    {
        self::requireCurl();
        $ch = curl_init();
        self::assertNotFalse($ch);
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse(), 5, 2);
        try {
            $a = Http::curlPost("http://127.0.0.1:$port/first", '{}', [], $ch, 3, self::CAP);
            $b = Http::curlPost("http://127.0.0.1:$port/second", '{}', [], $ch, 3, self::CAP);
            // Every per-request option is re-applied on the shared handle:
            // the second call must see the SECOND path, not the first.
            self::assertIsString($a);
            self::assertStringContainsString('POST /first', $a);
            self::assertIsString($b);
            self::assertStringContainsString('POST /second', $b);
            self::assertStringNotContainsString('/first', $b);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlPostPinsNamedHostToCheckedAddress(): void
    {
        self::requireCurl();
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse());
        try {
            // The resolver is never consulted for ml.invalid: the pin
            // entry preloads the checked 127.0.0.1 for host:port.
            $pins = ['ml.invalid:' . $port . ':127.0.0.1'];
            $resp = Http::curlPost("http://ml.invalid:$port/score-pair", '{}', $pins, null, 3, self::CAP);
            self::assertIsString($resp, 'pinned curl dial of the checked address failed');
            self::assertStringContainsString('POST /score-pair', $resp);
            self::assertStringContainsString("Host: ml.invalid:$port", $resp);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    // =====================================================================
    // stream leg: pin record honored, cap, status.
    // =====================================================================

    public function testStreamPostRewrittenPinCarriesExplicitHostHeader(): void
    {
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse(), 5, 1);
        try {
            // Exactly the shape MlClient::pinnedStreamRequest mints for a
            // named host: URL points at the checked address, authority
            // travels in the header (RFC 9112 §3.2).
            $pin  = [
                'url'       => "http://127.0.0.1:$port/score-batch",
                'header'    => "Content-Type: application/json\r\nHost: ml.invalid:$port\r\n",
                'peer_name' => null,
            ];
            $resp = Http::streamPost($pin, '{}', 3, self::CAP + 1024);
            self::assertIsString($resp, 'pinned stream rewrite to the checked address failed');
            self::assertStringContainsString('POST /score-batch', $resp);
            self::assertStringContainsString("Host: ml.invalid:$port", $resp);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testStreamPostRefusesNon2xx(): void
    {
        $response = "HTTP/1.1 404 Not Found\r\nContent-Length: 3\r\n\r\nnop";
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $r): string => $response, 5, 1);
        try {
            $pin  = ['url' => "http://127.0.0.1:$port/score", 'header' => "Content-Type: application/json\r\n", 'peer_name' => null];
            self::assertNull(Http::streamPost($pin, '{}', 3, self::CAP));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testStreamBoundedReadCapIsExact(): void
    {
        // The ceiling is passed as $maxReadBytes+1 to the wrapper read:
        // a cap-length body survives, a longer one is refused whole.
        $at = str_repeat('C', self::CAP);
        $ok = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($at) . "\r\n\r\n" . $at;
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $r): string => $ok, 5, 1);
        try {
            $pin = ['url' => "http://127.0.0.1:$port/score", 'header' => "Content-Type: application/json\r\n", 'peer_name' => null];
            self::assertSame($at, Http::streamPost($pin, '{}', 3, self::CAP));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $big = str_repeat('D', self::CAP + 1);
        $resp = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($big) . "\r\n\r\n" . $big;
        [$pid2, $port2, $server2] = $this->forkHttpServer(static fn(string $r): string => $resp, 5, 1);
        try {
            $pin2 = ['url' => "http://127.0.0.1:$port2/score", 'header' => "Content-Type: application/json\r\n", 'peer_name' => null];
            self::assertNull(Http::streamPost($pin2, '{}', 3, self::CAP), 'over-cap body must be refused whole, never truncated-then-returned');
        } finally {
            fclose($server2);
            $this->reapForkedHttpServer($pid2);
        }
    }

    // =====================================================================
    // engine-013: request-header smuggling guard. A CR or LF byte in a
    // caller-supplied header throws at the Http choke point BEFORE any
    // dial, on both legs of the family; the plain delegates ride their
    // detailed twins, so the pins below cover all four entry points.
    // Deliberately NO requireCurl() on the curl pins: the guard binds
    // ahead of curl_init(), so it holds on a curl-less host too (and
    // its absence would itself be the mutation signal).
    // =====================================================================

    public function testStreamLegRefusesCrlfBearerWithoutDialing(): void
    {
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse(), 2);
        try {
            $pin = ['url' => "http://127.0.0.1:$port/score", 'header' => "Content-Type: application/json\r\n", 'peer_name' => null];
            $this->expectException(\InvalidArgumentException::class);
            // The exact finding shape: an Authorization line whose value
            // carries a CRLF, smuggling a second header after it (the
            // LlmClient tokenFromEnv leg rides the transport verbatim).
            Http::streamPost($pin, '{}', 2, self::CAP, ['Authorization: Bearer x' . "\r\n" . 'X-Injected: 1']);
        } finally {
            $this->assertNoConnectionArrived($server);
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testStreamLegRefusesBareCarriageReturn(): void
    {
        // The guard is /[\r\n]/ — a lone CR is a line break to the
        // wrapper as well, refused just the same, and on the detailed
        // leg directly.
        $this->expectException(\InvalidArgumentException::class);
        Http::streamPostDetailed(null, '{}', 2, self::CAP, ['X-Trace: a' . "\r" . 'b']);
    }

    public function testCurlLegRefusesNewlineBearerWithoutHandleOrDial(): void
    {
        [$pid, $port, $server] = $this->forkHttpServer(self::echoResponse(), 2);
        try {
            $this->expectException(\InvalidArgumentException::class);
            Http::curlPost("http://127.0.0.1:$port/score", '{}', [], null, 2, self::CAP, ['Authorization: Bearer x' . "\n" . 'X-Injected: 1']);
        } finally {
            $this->assertNoConnectionArrived($server);
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testSmugglingGuardPrecedesPinningRefusal(): void
    {
        // The guard is a caller-contract check, not a transport event:
        // it fires even on the arm that would have returned its null
        // without dialing — a forged header must never be masked behind
        // a plausible refusal, on either leg.
        $this->expectException(\InvalidArgumentException::class);
        Http::curlPostDetailed('http://127.0.0.1:9/score', '{}', null, null, 2, self::CAP, ["X-Trace: a\rb"]);
    }

    public function testStreamPostCarriesCleanMultiHeaderBlock(): void
    {
        // Full-request echo (not the first-line+Host reflector): the
        // clean entries must arrive as SEPARATE legitimate header
        // lines — proof the guard leaves the historical concat
        // semantics byte-identical for CR/LF-free callers.
        $echoAll = static function (string $request): string {
            return "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($request) . "\r\n\r\n" . $request;
        };
        [$pid, $port, $server] = $this->forkHttpServer($echoAll, 5, 1);
        try {
            $pin = [
                'url'       => "http://127.0.0.1:$port/score",
                'header'    => "Content-Type: application/json\r\nHost: ml.invalid:$port\r\n",
                'peer_name' => null,
            ];
            $resp = Http::streamPost($pin, '{}', 3, 1_048_576, ['Authorization: Bearer t0ken', 'User-Agent: phpdup/test ml-pair']);
            self::assertIsString($resp, 'clean multi-header stream dial failed');
            $split = strpos($resp, "\r\n\r\n");
            self::assertIsInt($split, 'echoed request must carry the header/body separator');
            $head = substr($resp, 0, $split);
            // Echoed request lines end CRLF: PCRE multiline $ binds
            // before the \n, so the \r must be matched explicitly.
            self::assertMatchesRegularExpression('/^Authorization: Bearer t0ken\r?$/mi', $head);
            self::assertMatchesRegularExpression('/^User-Agent: phpdup\/test ml-pair\r?$/mi', $head);
            self::assertSame(1, preg_match_all('/^Authorization:/mi', $head), 'the bearer must arrive as exactly one header line');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlPostCarriesCleanMultiHeaderBlock(): void
    {
        self::requireCurl();
        $echoAll = static function (string $request): string {
            return "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($request) . "\r\n\r\n" . $request;
        };
        [$pid, $port, $server] = $this->forkHttpServer($echoAll, 5, 1);
        try {
            $resp = Http::curlPost("http://127.0.0.1:$port/score", '{"pairs":[]}', [], null, 3, 1_048_576, ['Authorization: Bearer t0ken', 'X-Trace-Id: abc123']);
            self::assertIsString($resp, 'clean multi-header curl dial failed');
            self::assertMatchesRegularExpression('/^Authorization: Bearer t0ken\r?$/mi', $resp);
            self::assertMatchesRegularExpression('/^X-Trace-Id: abc123\r?$/mi', $resp);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    // =====================================================================
    // Total-deadline enforcement, arm-agnostic (php-dup-finder-once-189,
    // once-S43): once-S92 could only promise in-call refusal on the
    // >= 8.4 arm — the pre-8.4 arm's single stream_get_contents had no
    // deadline loop, so a slow-drip endpoint held the dial for the whole
    // transfer and was refused only at return granularity. Both arms now
    // read through ONE shared loop (Http::readStreamUntil, reached on the
    // legacy arm inside the lazily-loaded helper), so the pin below is
    // deliberately arm-agnostic: it must hold on every host, and its
    // elapsed bound is what distinguishes in-call refusal from the old
    // late refusal — a full drip runs ~6.3s, only an in-call abort lands
    // inside the 3s window.
    // =====================================================================

    public function testStreamPostRefusesSlowDripInCall(): void
    {
        [$pid, $port, $server] = $this->forkDribbleHttpServer(array_fill(0, 21, 'x'), 0.3);
        try {
            $pin = ['url' => "http://127.0.0.1:$port/score", 'header' => "Content-Type: application/json\r\n", 'peer_name' => null];
            $start = microtime(true);
            self::assertNull(
                Http::streamPost($pin, '{}', 1, self::CAP),
                'a drip that overshoots the total deadline must never surface a body',
            );
            $elapsed = microtime(true) - $start;
            self::assertLessThan(3.0, $elapsed, 'refusal must come IN-CALL from the shared deadline loop on both arms (once-189)');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    // =====================================================================
    // The shared read loop on its own contract (once-S43 extraction of
    // what readStreamWithDeadline always was; the seam keeps delegating,
    // and these pins hold the shape for BOTH callers, helper included —
    // the MlPairClientTest socketpair pins continue to govern the
    // deadline behaviour through the seam).
    // =====================================================================

    public function testSharedReadLoopUncappedArmReadsToEof(): void
    {
        $data   = str_repeat('E', 20_000); // several 8192-byte loop turns
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);
        self::assertSame($data, Http::readStreamUntil($stream, Http::NO_BYTE_CAP, null));
        fclose($stream);
    }

    public function testSharedReadLoopKeepsThePlusOneCapPosture(): void
    {
        // An over-cap stream hands back exactly $max + 1 bytes so the
        // caller's whole-body refusal still distinguishes exactly-at-cap
        // from larger — never a truncated "success".
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('F', 200));
        rewind($stream);
        self::assertSame(65, strlen((string) Http::readStreamUntil($stream, 64, null)));
        fclose($stream);
    }

    /**
     * One-shot server that dribbles the body out slice-by-slice with a
     * fixed gap — the shape the plain forkHttpServer's single fwrite
     * cannot express. Content-Length names the full body, so a complete
     * read is only ever reachable after the whole drip. Mirrors the
     * harness idiom in tests/Unit/Ml/MlPairClientTest.php (house pattern:
     * each transport file owns its loopback harness).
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
            if (preg_match('/^Content-Length: (\d+)$/mi', $request, $m) === 1) {
                $remaining = (int)$m[1];
                while ($remaining > 0) {
                    $chunk = fread($conn, min(8192, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $remaining -= strlen($chunk);
                }
            }
            $body = implode('', $slices);
            @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n");
            fflush($conn);
            foreach ($slices as $slice) {
                usleep((int) round($gapSec * 1_000_000));
                @fwrite($conn, $slice);
                fflush($conn);
            }
            fclose($conn);
            fclose($server);
            exit(0);
        }
        return [$pid, $port, $server];
    }

    // =====================================================================
    // Shared status-line parser (the twins' byte-identical 8 lines, now
    // one function; matrix mirrors both clients' era providers).
    // =====================================================================

    /**
     * @dataProvider httpCodeProvider
     * @param list<string> $headers
     */
    public function testParseStatusCode(array $headers, int $expectedCode): void
    {
        self::assertSame($expectedCode, Http::parseStatusCode($headers));
    }

    /** @return array<string,array{0:list<string>,1:int}> */
    public static function httpCodeProvider(): array
    {
        return [
            '200 OK'           => [['HTTP/1.1 200 OK', 'Content-Type: application/json'], 200],
            '204 No Content'   => [['HTTP/1.1 204 No Content'], 204],
            '299 OK'           => [['HTTP/1.1 299 OK'], 299],
            '400 Bad Request'  => [['HTTP/1.1 400 Bad Request'], 400],
            '500 Internal Err' => [['HTTP/1.1 500 Internal Server Error'], 500],
            'HTTP/2 200'       => [['HTTP/2 200 OK'], 200],
            'no headers'       => [[], 0],
            'no HTTP prefix'   => [['Content-Type: application/json'], 0],
        ];
    }

    // =====================================================================
    // Structural half of once-112's divergence fix, widened by once-S43
    // (once-025/once-189): the deprecated magic-variable READ may exist
    // compiled only inside the lazily loaded legacy helper — every file
    // on the always-compiled path (both clients, Util\Http, the eagerly
    // booted update command, the bin/phpdup entry, and this test) must
    // carry ZERO. The roster omission is exactly how the sweep that
    // cured MlClient first missed UpdateCommand. Counted at token level
    // (T_VARIABLE only), so prose mentions in docblocks and the needle
    // built below are invisible to nothing and safe for 8.5.
    // =====================================================================

    public function testNoCompiledMagicVariableReadOnAlwaysLoadedPath(): void
    {
        $needle = '$' . 'http_response_header';
        $root   = dirname(__DIR__, 3);

        foreach (
            [
                'src/Util/Http.php',
                'src/Ml/MlClient.php',
                'src/Ml/MlPairClient.php',
                'src/Cli/UpdateCommand.php',
                'bin/phpdup',
                'tests/Unit/Util/HttpTest.php',
                'tests/Unit/Util/UpdateCommandTransportTest.php',
            ] as $relative
        ) {
            $file = $root . '/' . $relative;
            self::assertFileExists($file);
            self::assertSame(
                0,
                $this->countCompiledVariableReads($file, $needle),
                "$relative must not compile a read of the PHP 8.5-deprecated response-header magic variable"
            );
        }

        // The helper keeps exactly the compiled reads that power the
        // pre-8.4 branches — request() (the whole-body leg: Ml transport
        // + update metadata) and open() (the handle+headers leg: the
        // download, once-S43) — and remains referenced ONLY from
        // function_exists branches PHP >= 8.4 never executes (see
        // Util\Http::streamPost and the update transports' arms). Two
        // reads since once-S43; the isolation discipline is unchanged.
        self::assertSame(
            2,
            $this->countCompiledVariableReads($root . '/src/Ml/LegacyStreamPost.php', $needle),
            'the legacy helper must keep exactly its two compiled reads — the transports have no other pre-8.4 header path'
        );
    }

    /**
     * T_VARIABLE occurrences only: comments are stripped by the tokenizer
     * itself and quoted needles never become variable tokens.
     */
    private function countCompiledVariableReads(string $file, string $needle): int
    {
        $count  = 0;
        $tokens = token_get_all((string) file_get_contents($file));
        foreach ($tokens as $token) {
            if (is_array($token) && $token[0] === T_VARIABLE && $token[1] === $needle) {
                $count++;
            }
        }
        return $count;
    }

    // =====================================================================
    // House fork-loopback harness (mirrors MlClientTest; pcntl-guarded).
    // =====================================================================

    /**
     * Response reflecting the first request line + Host header — bytes
     * only a client that actually talked to the listener can observe.
     *
     * @return callable(string): string
     */
    private static function echoResponse(): callable
    {
        return static function (string $request): string {
            $line = strtok($request, "\r\n");
            $host = preg_match('/^Host: .*$/mi', $request, $m) === 1 ? rtrim($m[0], "\r") : '(none)';
            $body = ($line === false ? '' : $line) . "\n" . $host;
            return "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        };
    }

    /**
     * @param callable(string): string $responseFor
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkHttpServer(callable $responseFor, int $acceptTimeoutSec = 5, int $serveCount = 1): array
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
            $served = 0;
            for ($i = 0; $i < $serveCount; $i++) {
                $conn = @stream_socket_accept($server, $acceptTimeoutSec);
                if ($conn === false) {
                    break;
                }
                $served++;
                stream_set_timeout($conn, $acceptTimeoutSec);
                $request = '';
                while (!str_contains($request, "\r\n\r\n")) {
                    $chunk = fread($conn, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $request .= $chunk;
                }
                if (preg_match('/^Content-Length: (\d+)$/mi', $request, $m) === 1) {
                    $remaining = (int)$m[1];
                    while ($remaining > 0) {
                        $chunk = fread($conn, min(8192, $remaining));
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        $remaining -= strlen($chunk);
                    }
                }
                @fwrite($conn, $responseFor($request));
                fclose($conn);
            }
            fclose($server);
            exit($served > 0 ? 0 : 1);
        }
        return [$pid, $port, $server];
    }

    /**
     * Bounded reap (poll-until-deadline, house discipline): the child
     * finishes by serving or by accept-timeout. Anything else is a hung
     * transport — kill and fail loudly.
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
     * Negative control: nothing in the accept queue → no dial attempted.
     *
     * @param resource $server
     */
    private function assertNoConnectionArrived($server): void
    {
        $read = [$server];
        $w    = null;
        $e    = null;
        self::assertSame(
            0,
            stream_select($read, $w, $e, 0, 50_000),
            'transport attempted a connection it must refuse'
        );
    }
}
