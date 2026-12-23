<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ServeCommand;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;

/**
 * shell-031 (sh-29): the body-read loop armed for EVERY method.
 *
 * The pre-step hole: `GET /healthz` carrying an announced
 * `Content-Length: 999999` entered the body wait, sat in the read
 * window until the deadline (or the total budget) answered 408 —
 * turning a request that has a known, instant verdict into a stall.
 * RFC 9110 §9.3 defines no request payload for GET/HEAD/OPTIONS/DELETE,
 * so an announced length beside one of them describes bytes that are
 * never coming. The fix gates the arming on {@see ServeCommand::methodCarriesBody()}:
 * the four body-less verbs DISCARD the announced field and are answered
 * from the header section alone; POST/PUT/PATCH and every unrecognised
 * verb fail CLOSED to the wait.
 *
 * Half (b) of the finding — the missing total-connection deadline — is
 * E-30's shipped fix (CLIENT_REQUEST_DEADLINE_SECONDS, anchored at
 * accept, clamping both raw-read loops). This file does NOT
 * re-implement it; its dribble/truncation legs below RE-VERIFY that
 * E-30's arm already bounds the body-wait the surviving methods keep.
 *
 * Harness mirrors the two serve socketpair idioms (ServeCommandTest::
 * driveClient, ServeCommandContentLengthGateTest::drive): everything is
 * hermetic through a unix socketpair and the readTimeoutSeconds /
 * requestDeadlineSeconds seams — NEVER a bound port (the live-TCP
 * acceptance probe ran in /tmp during the lane, raw echo in
 * reviews/exec/sh-29.impl.md).
 */
final class BodylessMethodNoWaitTest extends TestCase
{
    // ------------------------------------------------------------------
    // half (a): body-less methods never arm the body-wait
    // ------------------------------------------------------------------

    public function testBodylessGetWithHugeAnnouncedLengthAnswers200Promptly(): void
    {
        // THE acceptance probe, hermetic: GET /healthz with
        // Content-Length: 999999 and the client end left OPEN. Pre-sh-29
        // this sat in the body read until the window expired (408); now
        // the announced field is discarded for the body-less verb and
        // the header section alone answers 200. The 0.5 s ceiling is
        // 5000x under the seamed window — a resurrected arming cannot
        // pass by answering early; it can only fail by waiting.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$raw, $elapsed] = $this->drive(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\nContent-Length: 999999\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 200 OK', $raw);
        $this->assertStringEndsWith('ok', $raw);
        $this->assertLessThan(0.5, $elapsed, 'a body-less GET with a lying Content-Length must never wait');
    }

    public function testHeadOptionsDeleteWithAnnouncedLengthNeverWait(): void
    {
        // The other three body-less verbs share the law. On this route
        // table they answer 404 before the arming regardless, so the
        // pin that matters for them is the promptness ceiling: none of
        // them may sit in a body read on the strength of a length that
        // their method can never carry. (HEAD rides /healthz directly;
        // OPTIONS and DELETE answer through their own refusals.)
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        foreach (['HEAD', 'OPTIONS', 'DELETE'] as $method) {
            [$raw, $elapsed] = $this->drive(
                $command,
                "$method /healthz HTTP/1.1\r\nHost: x\r\nContent-Length: 999999\r\n\r\n"
            );
            $this->assertNotSame('', $raw, "$method answered nothing");
            $this->assertStringNotContainsString('408', substr($raw, 0, 40), "$method must never reach the timeout arm");
            $this->assertLessThan(0.5, $elapsed, "$method with an announced length must not sit in the body wait");
        }
    }

    public function testDiscardIsMethodScopedNotRouteScoped(): void
    {
        // The same lying header on a route the daemon serves normally
        // still answers 200 promptly — and the refusal paths that fire
        // BEFORE the arming (the shell-024 shape gate on a body-less
        // verb) keep their exact verdicts: -5 on GET is still 400
        // invalid Content-Length, not a silently discarded 200. The
        // discard lives at the arming site ONLY.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$shape, $shapeElapsed] = $this->drive(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\nContent-Length: -5\r\n\r\n"
        );
        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $shape);
        $this->assertStringContainsString('invalid Content-Length', $shape);
        $this->assertLessThan(0.5, $shapeElapsed);

        [$conflict] = $this->drive(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\nContent-Length: 12\r\nContent-Length: 13\r\n\r\n"
        );
        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $conflict);
        $this->assertStringContainsString('conflicting Content-Length headers', $conflict);
    }

    // ------------------------------------------------------------------
    // methods that DO carry bodies keep today's posture, byte-for-byte
    // ------------------------------------------------------------------

    public function testPostWithHonestContentLengthStillReadsItsBody(): void
    {
        // The other half of the acceptance: a real POST with an
        // announced length still has its payload consumed — the
        // application's own admission verdict ('paths must be a
        // non-empty array') is the proof that the body arrived intact
        // and was handed over. The gate sits on the arming of the
        // WAIT, never on the reading of honest traffic.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 5;

        [$raw, $elapsed] = $this->drive(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer sekrit\r\nContent-Type: application/json\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('paths must be a non-empty array', $raw);
        $this->assertLessThan(0.5, $elapsed, 'a complete POST body must not wait for more');
    }

    public function testPostTruncatedBodyStillTakesTheExistingTimeoutArms(): void
    {
        // method-with-body + truncation, unchanged: POST announces 999
        // bytes, the socketpair stays open, nothing follows. This MUST
        // still ride the per-read window to 408 — the gate may not
        // swallow an honest body-carrying method's wait. The 1 s seam
        // keeps the leg fast; a shrunken gate that discarded POST's
        // length too would answer 400 (empty body invalid JSON) or 202
        // instantly and fail the 408 prefix assertion below.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$raw, $elapsed] = $this->drive(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer sekrit\r\nContent-Type: application/json\r\nContent-Length: 999\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertGreaterThanOrEqual(0.9, $elapsed, 'the window was really spent');
        $this->assertLessThan(3.0, $elapsed, 'the seamed 1 s window owns this release, not the 10 s total');
    }

    // ------------------------------------------------------------------
    // half (b) verification: E-30's total-deadline bounds the SURVIVING
    // body-wait — a dribbling POST is cut at the total budget, and the
    // queue serves the next client promptly (re-anchors the finding's
    // second half without re-implementing it)
    // ------------------------------------------------------------------

    public function testE30TotalDeadlineAlreadyCutsADribblingBodyWait(): void
    {
        // sh-29 half (b) says "no total-connection deadline" was part
        // of the finding; E-30 (bbf64bb) shipped the answer. This leg
        // RE-VERIFIES it rather than re-implementing: a POST whose
        // announced body dribbles one byte every 150 ms keeps every
        // per-read window fresh, so ONLY a total budget anchored at
        // accept can release it. Seam the total to 2 s, the window to
        // the shipped 5 s: if the surviving arming lacked E-30's clamp,
        // this leg would run to the child's alarm (~6 s ceiling) — the
        // 5 s ceiling below can only be met by the total deadline.
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_alarm') || !defined('SIGALRM') || !defined('SIG_DFL')) {
            $this->markTestSkipped('fork/alarm harness unavailable');
        }

        $command = new ServeCommand();
        $command->requestDeadlineSeconds = 2;

        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(6);
            fclose($peer);
            $write = static function (string $bytes) use ($client): bool {
                $w = @fwrite($client, $bytes);
                return $w !== false && $w !== 0;
            };
            if (!$write("POST /analyze HTTP/1.1\r\nHost: x\r\nContent-Length: 300\r\n\r\n")) {
                exit(0);
            }
            for ($i = 0; $i < 300; $i++) {
                usleep(150_000);
                if (!$write('x')) {
                    exit(0);
                }
            }
            exit(0);
        }

        $app = new Application(new JobQueue());
        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        @fclose($peer);
        $status = 0;
        $reap = microtime(true) + 5.0;
        while (microtime(true) < $reap) {
            $collected = @pcntl_waitpid($pid, $status, WNOHANG);
            if ($collected === $pid || $collected === -1) {
                break;
            }
            usleep(10_000);
        }
        @posix_kill($pid, SIGKILL);
        @pcntl_waitpid($pid, $status, WNOHANG);

        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw, 'the surviving body-wait is bounded by E-30\'s total deadline');
        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'the budget was spent, not skipped');
        $this->assertLessThan(5.0, $elapsed, 'the cut is the total deadline (~2x seam), NOT the 5 s per-read window');

        // And the queue serves the next client promptly after the cut —
        // E-30's second acceptance half, re-run through this lane's
        // harness on a body-less request (its own instant verdict).
        [$next, $nextElapsed] = $this->drive($command, "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 200', $next);
        $this->assertLessThan(0.5, $nextElapsed);
    }

    // ------------------------------------------------------------------
    // structural pin: the arming gate is a method check, not a value
    // demotion (the shell-024 lesson: never silently reinterpret framing)
    // ------------------------------------------------------------------

    public function testGateSitsOnMethodIdentityAndDiscardsAfterAllRefusals(): void
    {
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function handleClient($client, Application $app): void');
        $this->assertIsInt($start);
        $method = substr($src, $start, (int)strpos($src, "\n    }", $start) - $start);

        // The wait arms only behind the method gate...
        $gate = strpos($method, 'self::methodCarriesBody($method)');
        $this->assertIsInt($gate, 'the body-wait must be gated on the method');
        // ...which appears AFTER both Content-Length refusals (shape +
        // conflict) so a lying-but-wellformed field on GET still decides
        // by METHOD, and every refusal that answers by VALUE stays ahead
        // of the discard.
        $shape = strpos($method, "invalid Content-Length");
        $conflict = strpos($method, "conflicting Content-Length headers");
        $this->assertIsInt($shape);
        $this->assertIsInt($conflict);
        $this->assertLessThan($gate, $shape);
        $this->assertLessThan($gate, $conflict);

        // The helper is a deny-list of the RFC 9110 body-less verbs —
        // unknown verbs fail CLOSED (they keep the wait).
        $helper = substr(
            $src,
            (int)strpos($src, 'private static function methodCarriesBody'),
            (int)strpos($src, "\n    }", (int)strpos($src, 'private static function methodCarriesBody')) - (int)strpos($src, 'private static function methodCarriesBody')
        );
        $this->assertStringContainsString("'GET'", $helper);
        $this->assertStringContainsString("'HEAD'", $helper);
        $this->assertStringContainsString("'OPTIONS'", $helper);
        $this->assertStringContainsString("'DELETE'", $helper);
        $this->assertStringContainsString('!in_array', $helper);
    }

    public function testShippedDefaultsHoldAcrossTheGate(): void
    {
        // No default drifts: the read window and the total deadline are
        // the documented constants (the same pin ServeTotalDeadlineTest
        // runs for its own arm — re-asserted here because this step
        // edits the SAME method region).
        $this->assertSame(5, ServeCommand::CLIENT_READ_TIMEOUT_SECONDS);
        $this->assertSame(15, ServeCommand::CLIENT_REQUEST_DEADLINE_SECONDS);
        $this->assertSame(500, ServeCommand::CLIENT_FIRST_BYTE_TIMEOUT_MS);
    }

    // ------------------------------------------------------------------
    // helper
    // ------------------------------------------------------------------

    /**
     * Drive one handleClient() over a unix socketpair whose far end stays
     * OPEN after $request was written: anything answered was answered by
     * the parser's own verdict (or a deadline), never by a client EOF.
     *
     * @return array{0:string,1:float}
     */
    private function drive(ServeCommand $command, string $request, ?Application $app = null): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $app ??= new Application(new JobQueue());

        $this->assertNotFalse(@fwrite($client, $request));

        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        fclose($peer);
        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        return [$raw, $elapsed];
    }
}
