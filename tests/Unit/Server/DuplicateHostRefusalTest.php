<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ServeCommand;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;

/**
 * shell-032 (sh-30): duplicate Host authorities must refuse 400 — never
 * last-wins, never first-wins silently.
 *
 * The pre-step hole: extractHeaders() OVERWRITES earlier occurrences, so
 * `Host: evil.test` + `Host: 127.0.0.1` handed the once-046 allow-list
 * verdict the LAST value — a DNS-rebinding pair sailed through on
 * whichever authority happened to trail while an upstream reader of the
 * same wire voted on the other. Posture (RFC 9110 7.3): a Host is not a
 * repeatable field, and a recipient that sees a non-repeatable field
 * more than once with different values may reject the message with 400
 * — this daemon does, at the HTTP door, for every bind, before the
 * trust verdict (or anything else) consumes a merged value.
 *
 * The scan is anchored like the shell-033/shell-024 Content-Length
 * collectors (so `X-Host:` / `Hostings:` decoys never count) and counts
 * `Host:` lines that arrive as obs-fold continuations — the field-name
 * trim in extractHeaders() keys that fold as a real second occurrence,
 * which makes it the same overwrite wearing whitespace. Agreeing
 * repeats act as one field (mirroring the Content-Length posture) and a
 * lone field — benign folds included — keeps its verdict untouched.
 *
 * Harness mirrors the serve socketpair idiom (NoContentLengthPost411Test::
 * drive, ServeCommandContentLengthGateTest): everything is hermetic
 * through a unix socketpair with the far end left OPEN — never a bound
 * port. The live-TCP acceptance probes ran in /tmp during the lane
 * (raw echo in reviews/exec/sh-30.impl.md).
 */
final class DuplicateHostRefusalTest extends TestCase
{
    // ------------------------------------------------------------------
    // the acceptance probes: distinct duplicates refuse 400
    // ------------------------------------------------------------------

    public function testDistinctDuplicateHostRefused400NotLastWins(): void
    {
        // THE headline (the finding's own pair): pre-step, last-wins left
        // `127.0.0.1` in the keyed header, the trust gate trusted it, and
        // /healthz answered 200 to a request the client addressed to
        // evil.test. Post-step the pair refuses before extraction — the
        // refusal body names the shape, never the attempted bytes
        // (no-echo law).
        [$raw, $elapsed] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: evil.test\r\nHost: 127.0.0.1\r\n\r\n",
            self::armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('{"error":"conflicting Host headers"}', $raw);
        $this->assertStringNotContainsString('evil.test', $raw, 'the refusal never echoes attempted authority bytes');
        $this->assertStringNotContainsString('200', $raw, 'a distinct Host pair must never reach a 200');
        $this->assertStringNotContainsString(
            'ok',
            substr($raw, (int) strpos($raw, "\r\n\r\n")),
            'the healthz body must not ship'
        );
        $this->assertLessThan(0.5, $elapsed, 'the refusal lands before any body byte is awaited');
    }

    public function testFoldedDuplicateHostRefused400(): void
    {
        // The obs-fold spelling of the same overwrite: RFC 7230 3.2.4
        // transfers the fold line onto the field before it, and the
        // name-trim in extractHeaders() keys it as a second `host`
        // occurrence anyway — pre-step it won last-wins exactly like the
        // line-start pair. The scan counts it; the pair refuses.
        [$raw, $elapsed] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: evil.test\r\n Host: 127.0.0.1\r\n\r\n",
            self::armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('{"error":"conflicting Host headers"}', $raw);
        $this->assertStringNotContainsString('evil.test', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    public function testTabFoldedAndWeirdSpellingPairsRefused400(): void
    {
        // Same-field parity: every spelling that overwrites the `host`
        // key under extractHeaders() is an occurrence here — tab folds,
        // lowercase names, and the space-before-colon shape (the field-
        // name trim lands on `host` there too).
        $shapes = [
            'tab-fold'       => "GET /healthz HTTP/1.1\r\nHost: evil.test\r\n\thost: 127.0.0.1\r\n\r\n",
            'lowercase'      => "GET /healthz HTTP/1.1\r\nhost: evil.test\r\nHOST: 127.0.0.1\r\n\r\n",
            'space-before-:' => "GET /healthz HTTP/1.1\r\nHost: evil.test\r\nHost : 127.0.0.1\r\n\r\n",
        ];

        foreach ($shapes as $label => $request) {
            [$raw] = $this->drive($request, self::armedApp());
            $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw, "shape '{$label}' must refuse");
            $this->assertStringContainsString('conflicting Host headers', $raw, "shape '{$label}' names the header");
            $this->assertStringNotContainsString('evil.test', $raw, "shape '{$label}' stays echo-free");
        }
    }

    public function testDistinctPairRefusedEvenWithoutTheTrustGate(): void
    {
        // The refusal is unconditional: a public bind keeps the once-046
        // allow-list unenforced, but the wire still never gets to the
        // application on a split authority — the ambiguity is the defect,
        // not the (absent) verdict it would have fooled.
        [$raw] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: evil.test\r\nHost: 127.0.0.1\r\n\r\n",
            new Application(new JobQueue())
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('{"error":"conflicting Host headers"}', $raw);
        $this->assertStringNotContainsString('200', $raw);
    }

    // ------------------------------------------------------------------
    // unchanged posture: agreeing repeats, lone fields, decoys
    // ------------------------------------------------------------------

    public function testAgreeingDuplicateHostsActAsOneField(): void
    {
        // The shell-033 mirror law: repeats that spell the same value
        // act as one field and are served exactly as before.
        [$raw] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: 127.0.0.1\r\nHost: 127.0.0.1\r\n\r\n",
            self::armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 200', $raw);
        $this->assertStringNotContainsString('conflicting Host', $raw);
        $this->assertStringContainsString('ok', substr($raw, (int) strpos($raw, "\r\n\r\n")));
    }

    public function testSingleHostWithBenignFoldKeepsTodaysVerdict(): void
    {
        // Acceptance line 2: a lone Host carrying a benign obs-fold
        // continuation is NOT a duplicate — the fold bytes never spell a
        // second authority, extractHeaders keys the field alone, and the
        // trust verdict is exactly what it was pre-step: served.
        $shapes = [
            'value-fold'  => "GET /healthz HTTP/1.1\r\nHost: 127.0.0.1\r\n   folded-junk\r\n\r\n",
            'decoy-fold'  => "GET /healthz HTTP/1.1\r\nX-Note: hi\r\n   Hostish-not-host\r\nHost: 127.0.0.1\r\n\r\n",
        ];

        foreach ($shapes as $label => $request) {
            [$raw] = $this->drive($request, self::armedApp());
            $this->assertStringStartsWith('HTTP/1.1 200', $raw, "shape '{$label}' stays served");
            $this->assertStringNotContainsString('conflicting Host', $raw, "shape '{$label}' is not a pair");
        }
    }

    public function testDecoyNamesNeverCount(): void
    {
        // The anchoring law is untouched: `X-Host:` and `Hostings:`
        // occurrences are not Host fields AT ALL — not even for the new
        // duplicate count. Decoys beside a lone real authority (repeated
        // in agreement) keep the pre-step 200 verdict.
        [$raw] = $this->drive(
            "GET /healthz HTTP/1.1\r\nX-Host: evil.test\r\nHostings: nope\r\nHost: 127.0.0.1\r\nHost: 127.0.0.1\r\n\r\n",
            self::armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 200', $raw);
        $this->assertStringNotContainsString('conflicting Host', $raw);
    }

    public function testForeignSingleHostKeepsTheTrustVerdictVoice(): void
    {
        // A lone foreign authority is still the trust gate's verdict,
        // not the new pair refusal — the two 400 voices stay distinct
        // and neither moved.
        [$raw] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: evil.test\r\n\r\n",
            self::armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('Host is not the address this server is bound to', $raw);
        $this->assertStringNotContainsString('conflicting Host headers', $raw);
    }

    public function testContentLengthRefusalsKeepTheirPlaceAhead(): void
    {
        // Order law with the neighbouring shells: the framing family
        // (shell-024 shape, shell-033 conflict, shell-030 411) still
        // decides FIRST — a request carrying BOTH poison framing and a
        // Host pair answers with the framing voice, byte-for-byte the
        // old verdicts.
        [$shape] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: evil.test\r\nHost: 127.0.0.1\r\nContent-Length: -5\r\n\r\n",
            self::armedApp()
        );
        $this->assertStringContainsString('invalid Content-Length', $shape);
        $this->assertStringNotContainsString('conflicting Host headers', $shape);

        [$conflict] = $this->drive(
            "GET /healthz HTTP/1.1\r\nHost: evil.test\r\nHost: 127.0.0.1\r\nContent-Length: 12\r\nContent-Length: 13\r\n\r\n",
            self::armedApp()
        );
        $this->assertStringContainsString('conflicting Content-Length headers', $conflict);
        $this->assertStringNotContainsString('conflicting Host headers', $conflict);
    }

    // ------------------------------------------------------------------
    // collector unit half: line-order values, decoys and folds
    // ------------------------------------------------------------------

    public function testCollectorCountsEveryOverwritingSpellingInLineOrder(): void
    {
        $collect = new \ReflectionMethod(ServeCommand::class, 'hostValues');

        $this->assertSame([], $collect->invoke(null, "GET /healthz HTTP/1.1\nX-Note: hi"));
        $this->assertSame(['x'], $collect->invoke(null, 'Host: x'));
        $this->assertSame(['x', 'y'], $collect->invoke(null, "Host: x\nHost: y"));
        $this->assertSame(['x', 'x'], $collect->invoke(null, "Host: x\n Host: x"));
        $this->assertSame(['x', 'y'], $collect->invoke(null, "host : x\n\thost: y"));
        $this->assertSame(['x'], $collect->invoke(null, "Host:\tx \n   folded"));
        $this->assertSame(['', 'x'], $collect->invoke(null, "Host:\nHost: x"));
    }

    public function testCollectorIgnoresDecoysAndNonHostFolds(): void
    {
        $collect = new \ReflectionMethod(ServeCommand::class, 'hostValues');

        $this->assertSame(['x'], $collect->invoke(null, "X-Host: evil\nHost: x\nHostings: nope"));
        $this->assertSame(['x'], $collect->invoke(null, "X-Note: hi\n   folded\nHost: x"));
        $this->assertSame(['x'], $collect->invoke(null, "X-Note: hi\n   Host-ish junk\nHost: x"));
        // The empty-value pair is still a pair of occurrences; the
        // distinctness is decided by the caller on the returned list.
        $this->assertSame(['x', ''], $collect->invoke(null, "Host: x\nHost:"));
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * The loopback `serve` posture once-S42 wires: the bound authority
     * is the allow-list, and the pre-step pair rode it with last-wins.
     */
    private static function armedApp(): Application
    {
        return new Application(new JobQueue(), trustedAuthorities: ['127.0.0.1']);
    }

    /**
     * Drive one handleClient() call over a real socketpair whose far end
     * stays OPEN after the request was written — the response can only
     * come from the parser's own verdict, never from an EOF shortcut.
     *
     * @return array{0:string,1:float}
     */
    private function drive(string $request, Application $app): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;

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
