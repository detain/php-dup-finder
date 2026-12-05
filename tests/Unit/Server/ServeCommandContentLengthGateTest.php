<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ServeCommand;

/**
 * shell-S23 (php-dup-finder-shell-024): malformed Content-Length SHAPES
 * refuse with 400 `invalid Content-Length` instead of demoting to absent.
 *
 * The pre-step hole: the anchored collector only COUNTED lines whose
 * value was a plain digit run, so `Content-Length: -5`, `Content-Length:
 * twelve`, an empty value, or an obs-fold continuation riding the field
 * silently looked like "no Content-Length at all" — the size gate skipped
 * its read, the body vanished, and routes that do not need a body (like
 * GET /healthz) answered 200 to a request whose framing lied. The daemon
 * cannot interpret a shape it was never shown to parse, so it refuses
 * beside the conflicting-values arm instead of guessing (RFC 7230 3.3.3
 * duplicate handling extended to the value grammar itself).
 *
 * Wire half via the same live-socketpair pattern as
 * tests/Unit/Cli/ServeCommandTest.php::driveClient (hermetic through the
 * readTimeoutSeconds seam; the client end never closes early, so anything
 * answered was answered by the parser, not by EOF). Well-formed arms
 * assert the byte-identical posture: decoy names, agreeing duplicates,
 * conflicts, and normal framed requests keep their exact pre-step verdicts.
 */
final class ServeCommandContentLengthGateTest extends TestCase
{
    // ------------------------------------------------------------------
    // the negative shapes: 400 naming the header, never a 200
    // ------------------------------------------------------------------

    public function testNegativeContentLengthIsRefused400NotDemoted(): void
    {
        // The acceptance shape: `Content-Length: -5`. Pre-step this rode
        // the collector's miss as "absent" and GET /healthz answered 200
        // to a lying frame. Now the occurrence is SEEN and refused.
        [$raw, $elapsed] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: x\r\nContent-Length: -5\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('invalid Content-Length', $raw);
        $this->assertStringNotContainsString('200', $raw, 'a negative framing must never reach a 200');
        $this->assertStringNotContainsString('ok', substr($raw, (int) strpos($raw, "\r\n\r\n")), 'the healthz body must not ship');
        $this->assertLessThan(0.5, $elapsed, 'the refusal lands before any body byte is awaited');
    }

    public function testFoldedContinuationOnContentLengthIsRefused400(): void
    {
        // The other acceptance shape: an obs-fold continuation (RFC 7230
        // 3.2.4) riding the field. Unfolding here would invent a value
        // ("12" below reads as `512` to an unfolding reader, `5` to the
        // digit-run collector, absent to extractHeaders skipping the
        // colon-less line) — three readers, three bodies. Ambiguity is
        // exactly what the daemon must not size a request by.
        [$raw, $elapsed] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n   12\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('invalid Content-Length', $raw);
        $this->assertStringNotContainsString('200', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    public function testFoldedEmptyValueContinuationIsRefused400(): void
    {
        // `Content-Length:` with the digits only on the fold line — the
        // shape a naive "join then parse" reader would accept as 5.
        [$raw] = $this->drive(
            "GET /healthz HTTP/1.1\r\nContent-Length:\r\n   5\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('invalid Content-Length', $raw);
    }

    public function testNonDigitAndEmptyRemaindersAreRefused400(): void
    {
        $shapes = [
            'word'          => "POST /analyze HTTP/1.1\r\nContent-Length: twelve\r\n\r\n{}",
            'hex-guess'     => "POST /analyze HTTP/1.1\r\nContent-Length: 0x12\r\n\r\n{}",
            'space-joined'  => "POST /analyze HTTP/1.1\r\nContent-Length: 10 20\r\n\r\n{}",
            'empty-value'   => "POST /analyze HTTP/1.1\r\nContent-Length:\r\n\r\n{}",
            'sign-upfront'  => "POST /analyze HTTP/1.1\r\nContent-Length: +12\r\n\r\n{}",
        ];

        foreach ($shapes as $label => $request) {
            [$raw] = $this->drive($request);
            $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw, "shape '{$label}' must refuse");
            $this->assertStringContainsString('invalid Content-Length', $raw, "shape '{$label}' names the header");
            $this->assertStringNotContainsString('invalid JSON', $raw, "shape '{$label}' never reaches the application");
            $this->assertStringNotContainsString('paths must be a non-empty array', $raw, "shape '{$label}' never reaches the application");
        }
    }

    public function testGarbageTabOnlyFoldLineAfterFieldIsRefused400(): void
    {
        // A fold line carrying no payload is still a fold: two readers,
        // two field values (`12` vs `12` + nothing) already diverge on
        // whether the line belongs at all. Refuse with the field, not
        // around it.
        [$raw] = $this->drive(
            "GET /healthz HTTP/1.1\r\nContent-Length: 12\r\n\t \r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('invalid Content-Length', $raw);
    }

    // ------------------------------------------------------------------
    // precedence and pairing with the pre-existing refusals
    // ------------------------------------------------------------------

    public function testConflictingValidValuesKeepTheConflictVerdict(): void
    {
        // Byte-identical posture (acceptance line 2): two well-formed
        // distinct values still answer the shell-033 conflict body, not
        // the new shape body.
        [$raw] = $this->drive(
            "POST /analyze HTTP/1.1\r\nContent-Length: 12\r\nContent-Length: 13\r\n\r\n{\"paths\":[]}x"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('conflicting Content-Length headers', $raw);
        $this->assertStringNotContainsString('invalid Content-Length', $raw);
    }

    public function testMalformedShapeDecidesBeforeAValueConflict(): void
    {
        // A block holding BOTH a conflict and a malformed occurrence
        // refuses on the shape: the daemon never got two values to
        // compare, it got one value and a parse failure.
        [$raw] = $this->drive(
            "POST /analyze HTTP/1.1\r\nContent-Length: 12\r\nContent-Length: 13\r\nContent-Length: -1\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('invalid Content-Length', $raw);
        $this->assertStringNotContainsString('conflicting', $raw);
    }

    // ------------------------------------------------------------------
    // well-formed posture: byte-identical behavior (acceptance line 2)
    // ------------------------------------------------------------------

    public function testDecoyNamesWithMalformedLookalikeValuesStayBenign(): void
    {
        // The anchoring law is untouched: `X-Content-Length:`/
        // `Content-Lengthings:` occurrences never reach the gate AT ALL —
        // not even the new shape check. A poison-decoy `-5` beside a real
        // well-formed field must still be served on the real value.
        [$raw, $elapsed] = $this->drive(
            "POST /analyze HTTP/1.1\r\nX-Content-Length: -5\r\nContent-Lengthings: nonsense\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringNotContainsString('invalid Content-Length', $raw, 'decoy occurrences are not occurrences');
        $this->assertStringContainsString('paths must be a non-empty array', $raw, 'the application answers as before');
        $this->assertLessThan(0.5, $elapsed);
    }

    public function testFoldOnAnotherFieldDoesNotPoisonTheContentLength(): void
    {
        // The fold rule belongs to the Content-Length field alone: an
        // obs-fold continuation riding an unrelated header must not
        // refuse a well-formed frame beside it.
        [$raw] = $this->drive(
            "POST /analyze HTTP/1.1\r\nX-Note: hi\r\n   folded-continuation\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringNotContainsString('invalid Content-Length', $raw);
        $this->assertStringContainsString('paths must be a non-empty array', $raw);
    }

    public function testWellFormedFramedRequestIsServedUnchanged(): void
    {
        // The positive control, LF and CRLF flavours: padding, tab
        // separators, and agreeing duplicates keep sizing the body
        // exactly as the pre-step collector did.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue(), null, 'sekrit');

        foreach ([
            "POST /analyze HTTP/1.1\nAuthorization: Bearer sekrit\nContent-Length:   12 \n\n{\"paths\":[]}",
            "POST /analyze HTTP/1.1\r\nAuthorization: Bearer sekrit\r\nContent-Length:\t12\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}",
        ] as $request) {
            [$raw] = $this->drive($request, $command, $app);
            $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
            $this->assertStringNotContainsString('invalid Content-Length', $raw);
            $this->assertStringNotContainsString('conflicting Content-Length', $raw);
            $this->assertStringContainsString('paths must be a non-empty array', $raw);
        }
    }

    // ------------------------------------------------------------------
    // collector unit half: null IS the verdict channel
    // ------------------------------------------------------------------

    public function testCollectorReportsMalformedBlocksAsNullAndWellFormedAsValues(): void
    {
        $collect = new \ReflectionMethod(ServeCommand::class, 'contentLengths');

        $this->assertNull($collect->invoke(null, 'Content-Length: -5'));
        $this->assertNull($collect->invoke(null, "Content-Length: 5\n   12"));
        $this->assertNull($collect->invoke(null, "Content-Length: 12x\nHost: x"));
        $this->assertNull($collect->invoke(null, "Content-Length:\n  \n"));
    }

    public function testCollectorKeepsAcceptingTheWellFormedDigitRuns(): void
    {
        $collect = new \ReflectionMethod(ServeCommand::class, 'contentLengths');

        $this->assertSame([0], $collect->invoke(null, 'Content-Length: 0'));
        $this->assertSame([12, 12], $collect->invoke(null, "Content-Length: 12\ncontent-length: 12"));
        $this->assertSame([], $collect->invoke(null, "GET /healthz HTTP/1.1\nHost: x"));
        // A colon-less fold riding a NON-Content-Length field changes nothing:
        $this->assertSame([7], $collect->invoke(null, "X-Note: hi\n   folded\nContent-Length: 7"));
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * Drive one handleClient() call over a real socketpair whose far end
     * stays OPEN after the request was written — the response can only
     * come from the parser's own verdict, never from an EOF shortcut.
     *
     * @return array{0:string,1:float}
     */
    private function drive(string $request, ?ServeCommand $command = null, ?object $app = null): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $command ??= (function (): ServeCommand {
            $c = new ServeCommand();
            $c->readTimeoutSeconds = 1;
            return $c;
        })();
        $app ??= new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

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
