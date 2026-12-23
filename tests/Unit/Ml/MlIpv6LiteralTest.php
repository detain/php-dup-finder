<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\Block;
use Phpdup\Ml\MlClient;
use Phpdup\Ml\MlPairClient;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\LineRange;

/**
 * eng-08 (php-dup-finder-engine-005): IPv6-literal ML endpoints must
 * actually dial.
 *
 * Pre-cure, MlClient::curlPinEntries() and ::pinnedStreamRequest() ran
 * the isHeaderUnsafeHost() label screen BEFORE the canonical-literal
 * test. IPv6 literal text legitimately carries colons, so every v6
 * host the gates had just admitted — `[::1]` under the
 * ml_pair_allow_private opt-in, `2001:db8::1` even under the default
 * posture — was refused again at the transport door. The symptom is
 * the silent one the finding names: a correctly configured, correctly
 * admitted sidecar that never receives a byte and reports 'idle' for
 * the life of the run. The cure hoists the inet_pton literal arm above
 * the screen (it mints no header from host bytes; the screen binds only
 * the named-host rewrite arms), and MlClientTest's pin matrices carry
 * the reordered statics.
 *
 * Proof venue: a forked one-shot HTTP listener bound to the IPv6
 * loopback (stream_socket_server('tcp://[::1]:0'), markTestSkipped
 * when the box has no v6 loopback). The capture file the child writes
 * holds the RAW request bytes — request-line and Host header arriving
 * over v6 are asserted from those bytes, never inferred from a client-
 * side non-null. No external network is dialled anywhere here: the
 * public-literal rows stay at the static-pin level, the dial rows ride
 * loopback only under the documented private opt-in.
 *
 * LlmClient and MlPairClient ride these same MlClient statics (their
 * seam tests live in MlPairClientTest / LlmClientTest — verified
 * ride, not duplicated here); this file adds the missing END-TO-END
 * evidence that the hoisted arm actually connects.
 */
final class MlIpv6LiteralTest extends TestCase
{
    // ------------------------------------------------------------------
    // Gate -> transport integration: the decision shapes the real
    // doors emit must take the passthrough arms.
    // ------------------------------------------------------------------

    /**
     * MlClient::gateUrl accepts a canonical public IPv6 literal (its
     * matrix row 'accept [2001:db8::1]'); the transports it feeds must
     * therefore answer that decision with a dial plan, not null. This
     * is the gate-vs-transport half of the bug: both halves were green
     * alone, the seam between them silently refused.
     */
    public function testDefaultGateV6LiteralDecisionTakesBothPassthroughArms(): void
    {
        $decision = MlClient::gateUrl('https://[2001:db8::1]/score');
        self::assertNotNull($decision, 'the gate row that admits [2001:db8::1] is a given');

        self::assertSame(
            [],
            MlClient::curlPinEntries($decision),
            'curl leg: v6 literal dials directly, nothing to pin (pre-cure this null-refused)',
        );

        $pin = MlClient::pinnedStreamRequest('https://[2001:db8::1]/score', $decision);
        self::assertNotNull($pin, 'stream leg: v6 literal takes the passthrough (pre-cure null)');
        self::assertSame('https://[2001:db8::1]/score', $pin['url'], 'the bracketed authority rides untouched');
        self::assertSame("Content-Type: application/json\r\n", $pin['header']);
        self::assertNull($pin['peer_name'], 'no rewrite means no certificate-identity override either');
    }

    /**
     * The pair door's opted-in loopback shape — the exact topology the
     * E-71 allow-private opt-in exists for. Admission stays policy-gated
     * (default posture must STILL refuse [::1] after this cure: the fix
     * moved the literal arm, not the refused-address matrix).
     */
    public function testPairDoorLoopbackV6Shapes(): void
    {
        $url = 'http://[::1]:9123/score-pair';
        self::assertNull(
            MlPairClient::pairEndpointDecision($url, false),
            'loopback v6 without the opt-in still refuses at the door — engine-005 touched no policy',
        );

        $decision = MlPairClient::pairEndpointDecision($url, true);
        self::assertNotNull($decision, 'opted-in [::1] passes the door');
        self::assertSame('::1', $decision['host']);
        self::assertSame(9123, $decision['port']);
        self::assertSame(['::1'], $decision['addresses']);

        self::assertSame([], MlClient::curlPinEntries($decision));
        $pin = MlClient::pinnedStreamRequest($url, $decision);
        self::assertNotNull($pin);
        self::assertSame($url, $pin['url']);
    }

    // ------------------------------------------------------------------
    // End-to-end: the opted-in pair client DIALS the v6 listener.
    // ------------------------------------------------------------------

    /**
     * Headline acceptance (finding-prescribed): bytes ARRIVE and
     * connectionStatus() leaves 'idle'. Every stage of the pre-cure
     * silence is pinned here — status starts 'idle', the verdict comes
     * back through score()'s real transport dispatch, the capture file
     * proves the listener was actually talked to, the child's exit 0
     * proves it accepted the v6 connection, and 'reachable' proves the
     * liveness classifier saw the same success the operator gets.
     */
    public function testOptedInPairClientDialsV6LoopbackAndLeavesIdle(): void
    {
        $capture = $this->capturePath();
        [$pid, $port, $server] = $this->forkV6HttpServer(
            static fn(string $request): string => self::jsonResponse('{"similarity":0.9,"confidence":0.7}'),
            captureFile: $capture,
        );
        $status = -1;
        try {
            $client = new MlPairClient("http://[::1]:$port", timeoutSec: 3, allowPrivate: true);
            self::assertSame('idle', $client->connectionStatus(), 'before the first call the tier reads idle');

            $verdict = $client->score($this->makeBlock(), $this->makeBlock());

            self::assertIsArray($verdict, 'an opted-in v6-loopback sidecar must be dialled, not refused');
            self::assertSame(0.9, $verdict['similarity']);
            self::assertSame(0.7, $verdict['confidence']);
            self::assertSame(
                'reachable',
                $client->connectionStatus(),
                'the schema-1.8 ml_status source must leave idle on a successful v6 dial',
            );
        } finally {
            pcntl_waitpid($pid, $status);
            fclose($server);
        }
        self::assertSame(0, pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1,
            'the v6 listener must have accepted and served the connection');

        $raw = (string) @file_get_contents($capture);
        @unlink($capture);
        self::assertStringContainsString('POST /score-pair', $raw, 'the request line must arrive over v6');
        self::assertStringContainsString('Host: [::1]:' . $port, $raw, 'the bracketed authority must arrive verbatim');
        self::assertStringContainsString('"feature_version"', $raw, 'the real feature body must arrive');
    }

    /**
     * Leg-deterministic twin of the dial proof: both private seams are
     * driven directly (MlPairClientTest's engine-S19b idiom) with the
     * door's own decision, so the stream wrapper is pinned even on a
     * box where curl exists and would otherwise shadow it. Two accepts,
     * one per leg; each returns the echoed request line so the bytes
     * are asserted from the wire, not from a non-null.
     */
    public function testBothTransportLegsDialTheBracketedLiteral(): void
    {
        [$pid, $port, $server] = $this->forkV6HttpServer(
            static fn(string $request): string => self::echoResponse($request),
            serveCount: 2,
        );
        try {
            $url      = "http://[::1]:$port/score-pair";
            $decision = MlPairClient::pairEndpointDecision($url, true);
            self::assertNotNull($decision);

            $client = new MlPairClient($url, timeoutSec: 3, allowPrivate: true);

            $stream = new \ReflectionMethod($client, 'postJsonStream');
            $resp   = $stream->invoke($client, $url, '{}', $decision);
            self::assertIsString($resp, 'the stream leg must dial the bracketed literal, not null-refuse');
            self::assertStringContainsString('POST /score-pair', $resp, 'the echoed request line proves arrival');

            if (function_exists('curl_init')) {
                $curl = new \ReflectionMethod($client, 'postJsonCurl');
                $resp = $curl->invoke($client, $url, '{}', $decision);
                self::assertIsString($resp, 'the curl leg must dial the bracketed literal, not null-refuse');
                self::assertStringContainsString('POST /score-pair', $resp, 'the echoed request line proves arrival');
            }
            // Exit 0 = the v6 listener accepted (both legs above each
            // echo-proof their own arrival; serveCount 2 lets the
            // child take the second dial without an accept timeout).
            self::assertSame(0, $this->reapForkedV6Server($pid), 'the v6 listener accepted the dial(s)');
        } finally {
            fclose($server);
        }
    }

    // ==================================================================
    // Venue helpers
    // ==================================================================

    private function makeBlock(): Block
    {
        $stmts = (new AstParser())->parseCode('<?php function f() { return 1; }');
        $block = new Block(
            file: 'test.php',
            range: new LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: 'f',
            ast: $stmts[0],
        );
        // Normalize so $canonical is initialised before feature
        // extraction runs against it (MlPairClientTest idiom).
        (new \Phpdup\Normalization\Normalizer(mode: 'aggressive'))->normalize($block);
        return $block;
    }

    private function capturePath(): string
    {
        return sys_get_temp_dir() . '/phpdup-eng08-v6-' . bin2hex(random_bytes(6)) . '.request';
    }

    /**
     * JSON 200 answer (MlPairConfigWiringTest::forkJsonServer shape).
     */
    private static function jsonResponse(string $body): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: "
            . strlen($body) . "\r\n\r\n" . $body;
    }

    /**
     * Reflect the first request line so a client-side assert can read
     * the exact bytes that arrived (MlClientTest::echoResponseFor shape).
     */
    private static function echoResponse(string $request): string
    {
        $line = strtok($request, "\r\n");
        $host = preg_match('/^Host: .*$/mi', $request, $m) === 1 ? rtrim($m[0], "\r") : '(none)';
        $text = ($line === false ? '' : $line) . "\n" . $host;
        return "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: "
            . strlen($text) . "\r\n\r\n" . $text;
    }

    /**
     * One-shot IPv6-loopback HTTP server in a forked child — the exact
     * MlClientTest::forkHttpServer discipline, bound to [::1] instead
     * (that is the whole point: the pre-cure transports could not reach
     * THIS listener). The child exits 0 after serving >=1 request, 1
     * after serving none within the accept timeout; when $captureFile
     * is given each accepted request's raw bytes are appended to it
     * (the parent reads the file only after the reap, so ordering is
     * race-free).
     *
     * @param callable(string): string $responseFor
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkV6HttpServer(
        callable $responseFor,
        int $acceptTimeoutSec = 5,
        int $serveCount = 1,
        ?string $captureFile = null,
    ): array {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            self::markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }
        $server = @stream_socket_server('tcp://[::1]:0', $errno, $errstr);
        if ($server === false) {
            self::markTestSkipped("IPv6 loopback bind unavailable: $errstr");
        }
        $name = (string) stream_socket_get_name($server, false);
        $pos  = strrpos($name, ':');
        self::assertNotFalse($pos, 'v6 socket name must carry the bound port');
        $port = (int) substr($name, $pos + 1);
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
                    $remaining = (int) $m[1];
                    while ($remaining > 0) {
                        $chunk = fread($conn, min(8192, $remaining));
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        $remaining -= strlen($chunk);
                    }
                }
                if ($captureFile !== null) {
                    @file_put_contents($captureFile, $request . "\n----\n", FILE_APPEND);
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
     * Bounded reap (MlClientTest::reapForkedHttpServer shape) returning
     * the exit status so callers can assert "served" (0) vs "timeout"
     * (1) after their last dial. Kills a stalled child rather than
     * hanging the suite.
     */
    private function reapForkedV6Server(int $pid): int
    {
        $status   = 0;
        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            $reaped = pcntl_waitpid($pid, $status, WNOHANG);
            if ($reaped === $pid) {
                return pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            }
            if ($reaped === -1) {
                self::fail("pcntl_waitpid failed for forked v6 server $pid");
            }
            usleep(20_000);
        }
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        self::fail("forked v6 HTTP server $pid never finished — client stalled or never connected");
    }
}
