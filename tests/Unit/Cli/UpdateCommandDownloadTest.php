<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\UpdateCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * E-23 legs (php-dup-finder-once-083/152/154/163): the update transport is
 * consolidated onto Util/Http, and the download venue now walks redirect
 * chains itself — one hop per dial — re-running admission on every
 * EFFECTIVE url before that hop's stream is opened.
 *
 * The security spine pinned here is the attack class once-152 names:
 * a payload-admitted url that 3xx-redirects to file:// (scheme move onto
 * the local filesystem) or hops host/port on loopback (the internal-
 * network pivot). Both must be refused BEFORE a byte is requested from
 * the redirected target — the port-hop leg proves it with a live canary
 * listener that records every dial it receives, and asserts the record
 * stays empty.
 *
 * Every leg dials ONLY a forked 127.0.0.1 server (never api.github.com,
 * never the internet); the fork/accept/reap harness mirrors
 * tests/Unit/Cli/UpdateCommandTest.php's once-S91 discipline. The seam
 * admits ONLY the forked-loopback http prefix at the venue gate — the
 * file:// fixture idiom is deliberately NOT admitted here, because the
 * whole point of these legs is the REAL venue grammar judging a
 * redirect to a file stream. The asset trust door is never overridden:
 * hops that change authority face the real https-and-trusted-host law.
 */
final class UpdateCommandDownloadTest extends TestCase
{
    /** @var string|null */
    private ?string $scratch = null;

    protected function tearDown(): void
    {
        if ($this->scratch !== null && is_dir($this->scratch)) {
            foreach (glob($this->scratch . '/*') ?: [] as $file) {
                @unlink((string) $file);
            }
            @rmdir($this->scratch);
        }
        $this->scratch = null;
    }

    // -- the redirect attack class (E-23 spine) --------------------------------

    public function testRedirectToFileTargetIsRefusedBeforeAnyOpen(): void
    {
        // The payload-admitted url 3xx-redirects to a file:// read. The
        // venue scheme gate must judge the EFFECTIVE url and refuse; the
        // sentinel file is never opened, the destination never created.
        $secret = $this->scratchFile('sentinel-target.txt');
        file_put_contents($secret, 'SENTINEL-PASSWD-BYTES');
        $responder = static function (string $request) use ($secret): string {
            return "HTTP/1.1 302 Found\r\nLocation: file://" . $secret . "\r\n"
                . "Content-Length: 4\r\n\r\nRING";
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 1);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $ok = (new E23DownloadSeam())->download("http://127.0.0.1:$port/start", $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a redirect onto a file stream is refused');
        $this->assertStringContainsString('Download refused: redirect hop', $messages);
        $this->assertStringContainsString('scheme "file"', $messages,
            'the venue grammar names the EFFECTIVE url\'s scheme, not the payload\'s');
        $this->assertStringContainsString('Nothing further was fetched or written.', $messages);
        $this->assertFileDoesNotExist($dest, 'the refused hop never reached the destination open');
        $this->assertStringEqualsFile($secret, 'SENTINEL-PASSWD-BYTES',
            'the redirected-to file was never opened, touched or truncated');
    }

    public function testRedirectToAnotherLoopbackPortIsRefusedBeforeAnyDial(): void
    {
        // The port hop (once-152's pivot shape): admission is per-authority,
        // so a same-host, different-port redirect is a host move to the
        // trust model (http://127.0.0.1:PORT is the authority) and must
        // face the real asset door — which refuses. The canary listener on
        // the target port records ANY inbound dial: the empty record is
        // the proof that refusal lands BEFORE a byte was requested.
        $marker = $this->scratchFile('canary-was-dialed.flag');
        $canary = $this->startCanaryListener($marker);

        $responder = function (string $request) use ($canary): string {
            if (str_contains($request, 'GET /final')) {
                // Must never be served: reaching this arm is itself a
                // failure of the gate (the canary would also have flagged).
                return "HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nEVIL12";
            }
            return "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:" . $canary['port'] . "/final\r\n"
                . "Content-Length: 4\r\n\r\nRING";
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 1);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $ok = (new E23DownloadSeam())->download("http://127.0.0.1:$port/start", $dest, $io);
            $messages = self::flatten($buffer->fetch());
            clearstatcache();
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a redirect that changes the authority is refused by the real door');
        $this->assertStringContainsString('Download refused: redirect hop', $messages);
        $this->assertStringContainsString('not a trusted release-asset target', $messages,
            'the DOOR grammar (not just the venue scheme law) judges the hop');
        $this->assertStringContainsString('http://127.0.0.1', $messages);
        $this->assertFileDoesNotExist($dest);
        $this->assertFileDoesNotExist($marker,
            'THE E-23 SPINE: the refused hop was never dialed — zero bytes requested from the target');
        $this->stopCanaryListener($canary);
    }

    public function testSameAuthorityRelativeRedirectStillCompletes(): void
    {
        // The continuation law: a path-only hop inside the already-admitted
        // authority is followed (this is how GitHub's own redirects are
        // shaped), and the FINAL reply's declaration binds the transfer.
        $finalBody = str_repeat('e', 512);
        $responder = static function (string $request) use ($finalBody): string {
            if (str_contains($request, 'GET /final')) {
                return "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
                    . 'Content-Length: ' . strlen($finalBody) . "\r\n\r\n" . $finalBody;
            }
            return "HTTP/1.1 301 Moved Permanently\r\nLocation: /final\r\n"
                . "Content-Length: 4\r\n\r\nRING";
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 2);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $ok = (new E23DownloadSeam())->download("http://127.0.0.1:$port/start", $dest, $io);
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertTrue($ok, 'a same-authority hop is followed without re-asking the door');
        $this->assertSame($finalBody, (string) file_get_contents($dest),
            'the bytes carried are exactly the final hop\'s body');
    }

    // -- the status-shape legs (once-163 cure) --------------------------------

    public function testNon2xxTerminalReplyNamesStatusAndRetryAfter(): void
    {
        // ignore_errors surfaces the error reply as headers the client
        // judges (the plan's duplicated-shape cure): the refusal names the
        // HTTP status and the Retry-After guidance — mirroring the
        // metadata leg's apiStatusMessage() posture — and the error body
        // is never written as artifact bytes.
        $responder = static fn(string $request): string =>
            "HTTP/1.1 403 Forbidden\r\nRetry-After: 61\r\nContent-Type: application/json\r\n"
            . "Content-Length: 19\r\n\r\n{\"message\":\"limit\"}";

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 1);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $ok = (new E23DownloadSeam())->download("http://127.0.0.1:$port/phpdup.phar", $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a 403 reply never completes a download');
        $this->assertStringContainsString('Download refused: the server answered HTTP 403', $messages);
        $this->assertStringContainsString('Retry after 61s', $messages,
            'the Retry-After guidance rides the refusal (single Http::parseRetryAfter venue)');
        $this->assertStringContainsString('not read as artifact bytes', $messages);
        $this->assertFileDoesNotExist($dest, 'the error reply was never written');
    }

    public function testRedirectWithoutUsableLocationIsRefused(): void
    {
        $responder = static fn(string $request): string =>
            "HTTP/1.1 301 Moved Permanently\r\nContent-Length: 4\r\n\r\nRING";

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 1);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $ok = (new E23DownloadSeam())->download("http://127.0.0.1:$port/start", $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok);
        $this->assertStringContainsString('without a usable Location', $messages,
            'a redirect that names no target is stated, never guessed');
        $this->assertFileDoesNotExist($dest);
    }

    public function testRedirectChainStopsAtTheClientCeiling(): void
    {
        // Every hop stays same-authority (the continuation law), so the
        // ONLY thing that may stop a ladder is this client's own ceiling:
        // 5 hops are followed, the 6th hop decision is refused and names
        // the ceiling — before E-23 this shape died as a silent fopen
        // failure with no stated policy.
        $hops = 0;
        $responder = static function (string $request) use (&$hops): string {
            $hops++;
            return "HTTP/1.1 302 Found\r\nLocation: /hop$hops\r\n"
                . "Content-Length: 4\r\n\r\nRING";
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 8, 6);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $ok = (new E23DownloadSeam())->download("http://127.0.0.1:$port/start", $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a redirect ladder stops at this client');
        $this->assertStringContainsString('Download refused: the redirect chain passed 5 hops', $messages);
        $this->assertStringContainsString('redirect ceiling', $messages);
        $this->assertFileDoesNotExist($dest);
    }

    // -- chain budget across hops (E-23 fix 1, r1 F1) ------------------------

    public function testChainDeadlineRefusesBeforeDialingTheNextHop(): void
    {
        // A hop whose reply arrives AFTER the shared chain deadline must
        // not spend another dial: the top-of-loop consult refuses before
        // hop 2 is requested at all. The slow responder stalls hop 1's
        // header phase past a 0.3s budget; hop 2's arm records (marker)
        // every request it receives, so the empty marker is the positive
        // zero-dial proof — the same discipline as the canary legs.
        $hop2Dialed = $this->scratchFile('hop2-was-dialed.flag');
        $responder = static function (string $request) use ($hop2Dialed): string {
            if (str_contains($request, 'GET /slow')) {
                file_put_contents($hop2Dialed, 'dialed');
                return "HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nSLOWOK";
            }
            usleep(1_000_000); // stall hop 1's reply past the chain budget
            return "HTTP/1.1 302 Found\r\nLocation: /slow\r\n"
                . "Content-Length: 4\r\n\r\nRING";
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 2);
        $dest = $this->scratchFile('artifact.phar');
        $io   = $this->style($buffer);
        try {
            $deadlineNs = (int) hrtime(true) + 300_000_000;
            $start      = microtime(true);
            $ok         = (new E23DownloadSeam())->downloadWithDeadline(
                "http://127.0.0.1:$port/start", $dest, $io, $deadlineNs);
            $elapsed = microtime(true) - $start;
            $messages = self::flatten($buffer->fetch());
            clearstatcache();
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a chain that passed its budget never dials the next hop');
        $this->assertStringContainsString('Download refused: the redirect chain passed its wall-clock deadline', $messages);
        $this->assertStringContainsString('before the next hop was dialed', $messages);
        $this->assertStringContainsString('Nothing further was fetched or written.', $messages);
        $this->assertFileDoesNotExist($dest);
        $this->assertFileDoesNotExist($hop2Dialed,
            'THE r1 F1 SPINE: hop 2 was refused before the dial — the stalled chain costs zero extra requests');
        $this->assertLessThan(4.0, $elapsed, 'the refusal lands in-call, not on the next hop\'s windows');
    }

    // -- target resolution + hop-admission units (no servers) ----------------

    public function testRedirectTargetResolvesHonestShapesOnly(): void
    {
        $seam = new E23DownloadSeam();

        $this->assertSame('http://h:8080/final',
            $seam->redirectProbe('http://h:8080/a/b/start', ['Location: /final']),
            'root-relative resolves against the base authority (port preserved)');
        $this->assertSame('https://h/a/b/other/final',
            $seam->redirectProbe('https://h/a/b/start', ['Location: other/final']),
            'path-relative resolves against the base directory');
        $this->assertSame('https://other/x',
            $seam->redirectProbe('https://h/start', ['Location: https://other/x']),
            'an absolute hop passes through verbatim — the gates judge it, never repair it');

        $this->assertNull($seam->redirectProbe('https://h/start', []),
            'no Location is no target');
        $this->assertNull($seam->redirectProbe('https://h/start',
            ['Location: /one', 'Location: /two']),
            'repeated Location lines refuse resolution — never pick a winner');
        $this->assertNull($seam->redirectProbe('https://h/start', ['Location: //evil/x']),
            'protocol-relative targets are not this client\'s scheme to guess');
        $this->assertNull($seam->redirectProbe('https://h/start', ["Location: /spaced\x09tail"]),
            'control bytes surviving trim() never feed a dial');
        $this->assertNull($seam->redirectProbe("https://exa\nmple/x", ['Location: /fine']),
            'a control-byte-contaminated base is never resolved against — a mangled host the '
            . 'payload never literally named must not become a dial target');
    }

    public function testHopAdmissionFollowsSameAuthorityAndReGatesEveryMove(): void
    {
        $seam = new E23DownloadSeam();

        $this->assertNull($seam->hopVerdict('http://127.0.0.1:8080/start', 'http://127.0.0.1:8080/final'),
            'same authority: admission already covers the hop');
        $this->assertNull($seam->hopVerdict('http://127.0.0.1:8080/START', 'http://127.0.0.1:8080/final'),
            'authority compare is scheme/host-case-insensitive like the wrapper\'s own scoping');

        $fileMove = $seam->hopVerdict('http://127.0.0.1:8080/start', 'file:///etc/passwd');
        $this->assertIsString($fileMove);
        $this->assertStringContainsString('scheme "file"', $fileMove);

        $portMove = $seam->hopVerdict('http://127.0.0.1:8080/start', 'http://127.0.0.1:9999/final');
        $this->assertIsString($portMove);
        $this->assertStringContainsString('not a trusted release-asset target', $portMove);

        $schemeDowngrade = $seam->hopVerdict('https://objects.githubusercontent.com/a', 'http://objects.githubusercontent.com/a');
        $this->assertIsString($schemeDowngrade, 'the plain-http downgrade is refused even on a trusted host name');
        $this->assertStringContainsString('scheme "http"', $schemeDowngrade,
            'the venue scheme gate fires first — the downgrade never even reaches the door');

        $hostMove = $seam->hopVerdict('https://objects.githubusercontent.com/a', 'https://evil.example/a');
        $this->assertIsString($hostMove);
        $this->assertStringContainsString('points at https://evil.example', $hostMove,
            'only the normalized scheme://host is echoed — never the raw target');

        $garbageBase = $seam->hopVerdict("https://exa\nmple/a", 'https://objects.githubusercontent.com/b');
        $this->assertNull($garbageBase,
            'a control-byte-contaminated FROM can never establish same-authority (parse_url '
            . 'silently underscores the host) — the hop falls through to the full gates, which '
            . 'admit the trusted target on its own merits; and redirectTarget refuses to BUILD '
            . 'any target from such a base (pinned separately above)');
    }

    // -- consolidation censuses (the venue-level promises) -------------------

    public function testUpdateVenueCarriesNoRawTransportAndRoutesThroughHttp(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/UpdateCommand.php');
        $this->assertIsString($source);

        // once-083: no raw stream transport remains in the file — not in
        // code, not even in prose (the structural pin in
        // UpdateCommandTest::testVenueGateAnchoredAheadOfEveryOpenInRealSource
        // checks the same absence against the live arm).
        $this->assertStringNotContainsString('stream_context_create', $source);
        $this->assertStringNotContainsString('LegacyStreamPost', $source);
        $this->assertStringNotContainsString('http_get_last_response_headers', $source,
            'the wrapper header read lives only in Util/Http now (zero mentions even in prose)');

        // The shared venues are actually used.
        $this->assertStringContainsString('Http::streamGetDetailed', $source);
        $this->assertStringContainsString('Http::streamGetOpen', $source);
        $this->assertStringContainsString('Http::parseRetryAfter', $source);
        $this->assertStringContainsString('Http::declaredBodyLength', $source);

        // once-154: Retry-After and declared-length parsing are single-
        // sourced in Http — the private copies are gone.
        $this->assertStringNotContainsString('private static function parseRetryAfter', $source);
        $this->assertStringNotContainsString('private static function declaredBodyLength', $source);
        $this->assertStringNotContainsString('self::parseRetryAfter', $source);
        $this->assertStringNotContainsString('self::declaredBodyLength', $source);
    }

    public function testE21RefusalGrammarsSurviveTheMigrationByteIdentical(): void
    {
        // E-21 (php-dup-finder-once-060) hardened the shape guards and
        // refusal wording on this very transport; the consolidation may
        // not move a single byte of that voice.
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/UpdateCommand.php');
        $this->assertIsString($source);

        $this->assertStringContainsString(
            "'The release API reply is malformed metadata: field \"%s\" must be %s %s (%s given). %s'",
            $source, 'the malformed-metadata format line is byte-identical');
        $this->assertStringContainsString('Nothing was downloaded or installed.', $source);
        $this->assertStringContainsString('Nothing was fetched or written.', $source);
        $this->assertStringContainsString('Nothing was opened or written.', $source,
            'the entry-venue refusal tail is untouched');
        $this->assertStringContainsString(
            '(partial content); this client never requests ranges.', $source,
            'the once-S91 partial-content refusal is byte-identical');
        $this->assertStringContainsString(
            'is not a trusted release-asset target: this client downloads only https URLs ',
            $source, 'the once-S44 door sentence first half is byte-identical');
        $this->assertStringContainsString(
            'whose host is exactly %s — this asset points at %s.', $source,
            'the once-S44 door sentence second half is byte-identical');
        $this->assertStringContainsString(
            'this venue downloads only over the literal lowercase https:// scheme', $source,
            'the shell-S39 venue sentence is byte-identical');
    }

    // -- harness (mirrors UpdateCommandTest's once-S91 discipline) -----------

    /**
     * Forked one-shot-per-connection loopback server. $responseFor decides
     * the reply from the request bytes; the child serves $serveCount
     * connections (accept-timeout guarded) and exits.
     *
     * @return array{0: int, 1: int, 2: resource} [pid, port, listening socket]
     */
    private function forkHttpServer(callable $responseFor, int $acceptTimeoutSec = 5, int $serveCount = 1): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('forked HTTP server reaper requires posix_kill');
        }
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("loopback bind unavailable: $errstr");
        }
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($server);
            $this->markTestSkipped('pcntl_fork failed');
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
                @fwrite($conn, $responseFor($request));
                fclose($conn);
            }
            fclose($server);
            exit($served > 0 ? 0 : 1);
        }
        return [$pid, $port, $server];
    }

    /**
     * Bounded reap (poll-until-deadline, house discipline): anything else
     * is a hung transport — kill and fail loudly.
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
                $this->fail("pcntl_waitpid failed for forked server $pid");
            }
            usleep(20_000);
        }
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        $this->fail("forked HTTP server $pid never finished — client stalled or never connected");
    }

    /**
     * Canary listener: a forked child that accepts ONE connection and, if
     * one ever arrives, writes $markerPath from inside the child. The
     * marker's absence is positive proof nothing dialed the target port —
     * for a file:// hop there is nothing to dial; for the authority hop
     * this is the whole E-23 promise made observable.
     *
     * @return array{pid: int, port: int, socket: resource, marker: string}
     */
    private function startCanaryListener(string $markerPath): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid') || !function_exists('posix_kill')) {
            $this->markTestSkipped('canary listener requires pcntl_fork/pcntl_waitpid/posix_kill');
        }
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("loopback bind unavailable: $errstr");
        }
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($server);
            $this->markTestSkipped('pcntl_fork failed');
        }
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $conn = @stream_socket_accept($server, 8);
            if ($conn !== false) {
                file_put_contents($markerPath, 'dialed');
                fclose($conn);
            }
            fclose($server);
            exit(0);
        }
        return ['pid' => $pid, 'port' => $port, 'socket' => $server, 'marker' => $markerPath];
    }

    /** @param array{pid: int, port: int, socket: resource, marker: string} $canary */
    private function stopCanaryListener(array $canary): void
    {
        fclose($canary['socket']);
        $this->reapForkedHttpServer($canary['pid']);
    }

    private function scratchFile(string $name): string
    {
        if ($this->scratch === null) {
            $this->scratch = sys_get_temp_dir() . '/phpdup-e23-' . bin2hex(random_bytes(6));
            mkdir($this->scratch, 0700);
        }
        return $this->scratch . '/' . $name;
    }

    private function style(BufferedOutput &$buffer = null): SymfonyStyle
    {
        $buffer ??= new BufferedOutput();
        return new SymfonyStyle(new ArrayInput([]), $buffer);
    }

    /**
     * SymfonyStyle wraps error blocks at the terminal width; flatten the
     * whitespace so a promise can be pinned as a whole sentence (the words
     * are the contract, the line breaks are decoration).
     */
    private static function flatten(string $messages): string
    {
        return (string) preg_replace('/\s+/', ' ', $messages);
    }
}

/**
 * E-23 harness: the REAL downloadFile legs (the hop loop, the Http
 * consolidation, the status refusals all run unmodified). Only the venue
 * scheme gate is steered, and only to admit the forked-loopback http
 * prefix — never file://, because these pins exist to watch the real
 * grammar judge a redirect to a file stream. The asset trust door is
 * the production one.
 */
class E23DownloadSeam extends UpdateCommand
{
    /** Public pass-through so the pins can drive the real downloadFile. */
    public function download(string $url, string $dest, SymfonyStyle $io): bool
    {
        return $this->downloadFile($url, $dest, $io);
    }

    /** @param list<string> $headers */
    public function redirectProbe(string $from, array $headers): ?string
    {
        return $this->redirectTarget($from, $headers);
    }

    public function hopVerdict(string $from, string $to): ?string
    {
        return $this->redirectHopRefusal($from, $to);
    }

    /** Real downloadFile with the chain-budget seam threaded (E-23 fix 1). */
    public function downloadWithDeadline(string $url, string $dest, SymfonyStyle $io, int $deadlineNs): bool
    {
        $this->downloadDeadlineOverride = $deadlineNs;
        try {
            return $this->downloadFile($url, $dest, $io);
        } finally {
            $this->downloadDeadlineOverride = null;
        }
    }

    #[\Override]
    protected function downloadSchemeRefusal(string $url): ?string
    {
        return str_starts_with($url, 'http://127.0.0.1:')
            ? null
            : parent::downloadSchemeRefusal($url);
    }
}
