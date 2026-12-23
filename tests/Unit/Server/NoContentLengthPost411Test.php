<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ServeCommand;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;

/**
 * shell-030 (sh-28): a POST/PUT-shaped request with NO Content-Length
 * must be refused where it belongs — 411 Length Required, BEFORE the
 * pre-buffered tail is absorbed and before the application is consulted.
 *
 * The pre-step hole: handleClient seeded `$expected` from the body-less
 * default (no Content-Length → null) and then pre-buffered the arriving
 * tail anyway — a `POST /jobs` whose JSON rode the same first read was
 * consumed and ACCEPTED (202 + job id) on bytes the transport never
 * framed, and a request whose tail had not arrived yet dispatched as an
 * accidental empty body. RFC 9110 15.5.12 reserves 411 for exactly the
 * "server refuses to accept without a defined Content-Length" verdict;
 * the explanatory JSON body keeps the house refusal voice of the
 * neighbouring Content-Length shape/conflict refusals.
 *
 * The gate reuses shell-031's {@see ServeCommand} methodCarriesBody():
 * the body-less GET/HEAD/OPTIONS/DELETE arm (sh-29) is untouched, and
 * unrecognised verbs fail CLOSED into the requirement.
 *
 * Harness mirrors the serve socketpair idiom (BodylessMethodNoWaitTest::
 * drive, ServeCommandContentLengthGateTest): everything is hermetic
 * through a unix socketpair with the far end left OPEN — never a bound
 * port. The live-TCP acceptance probe ran in /tmp during the lane (raw
 * echo in reviews/exec/sh-28.impl.md).
 */
final class NoContentLengthPost411Test extends TestCase
{
    // ------------------------------------------------------------------
    // the acceptance probes
    // ------------------------------------------------------------------

    public function testPostJobsNoContentLengthRefused411NoJobAccepted(): void
    {
        // THE headline: `POST /jobs` with Content-Type + body bytes and
        // NO Content-Length. The body rides the same write as the headers
        // (the pre-step consume path: a job accepted on pre-buffered
        // tail). Post-step: 411 from the transport, the queue stays
        // empty, and the refusal is prompt — the read window is never
        // entered.
        $queue = new JobQueue();
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$raw, $elapsed] = $this->drive(
            $command,
            "POST /jobs HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\n\r\n{\"paths\":[\"tests/Fixtures/notify\"]}",
            new Application($queue)
        );

        $this->assertStringStartsWith('HTTP/1.1 411 Length Required', $raw);
        $this->assertStringContainsString('{"error":"Content-Length is required"}', $raw);
        $this->assertStringNotContainsString('job_id', $raw, 'the 411 voice never admits a job');
        $this->assertSame([], $queue->list(), 'no job may enter the queue through an unframed POST');
        $this->assertLessThan(0.5, $elapsed, 'the refusal fires before any read window');
    }

    public function testHonestContentLengthPostJobsStillAccepted(): void
    {
        // The other half of the acceptance line: the SAME request, framed
        // honestly, still answers 202 and the job really enters the queue
        // — proof the queue observation above discriminates (without it,
        // assertion 4 would vacuously pass for every request shape).
        $queue = new JobQueue();
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 5;

        $body = '{"paths":["tests/Fixtures/notify"]}';
        [$raw, $elapsed] = $this->drive(
            $command,
            "POST /jobs HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body,
            new Application($queue)
        );

        $this->assertStringStartsWith('HTTP/1.1 202 Accepted', $raw);
        $this->assertStringContainsString('job_id', $raw);
        $this->assertCount(1, $queue->list());
        $this->assertLessThan(0.5, $elapsed, 'a complete POST body must not wait for more');
    }

    public function testNoContentLengthGetHealthzUnchanged(): void
    {
        // Body-less GET keeps today's arm: no CL, no body, instant 200 —
        // the 411 law never reaches verbs that carry no payload.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$raw, $elapsed] = $this->drive(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 200 OK', $raw);
        $this->assertStringEndsWith('ok', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    // ------------------------------------------------------------------
    // neighbours of the new arm keep their exact verdicts
    // ------------------------------------------------------------------

    public function testExplicitZeroLengthStaysAFramedEmptyBody(): void
    {
        // `Content-Length: 0` IS framing: it dispatches to the
        // application (empty body → the app's own 400 verdict on the
        // missing paths), never the transport 411. The gate fires on
        // ABSENCE only.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$raw, $elapsed] = $this->drive(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('paths must be a non-empty array', $raw, 'the application itself must own this verdict');
        $this->assertStringNotContainsString('411', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    public function testTransferEncodingRefusalStillSpeaksFirst(): void
    {
        // A chunked POST carries no Content-Length either — the 411 guard
        // must not shadow the shell-047 Transfer-Encoding refusal that
        // sits ahead of it (same bytes, pre-step verdict stays).
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->requestDeadlineSeconds = 10;

        [$raw] = $this->drive(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n24\r\n{\"paths\":[\"src\"]}\r\n0\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('Transfer-Encoding is not supported', $raw);
    }

    // ------------------------------------------------------------------
    // structural pins: WHERE the arm sits and WHAT it consults
    // ------------------------------------------------------------------

    public function testRefusalSitsBeforeTailAbsorptionAndTrustVerdict(): void
    {
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function handleClient($client, Application $app): void');
        $this->assertIsInt($start);
        $method = substr($src, $start, (int)strpos($src, "\n    }", $start) - $start);

        $refuse = strpos($method, '411,');
        $this->assertIsInt($refuse, 'the 411 refusal must exist in handleClient');

        // After the whole framing family (TE, shape, conflict) — those
        // speak for the bytes that DID arrive with a framing header.
        $this->assertLessThan($refuse, (int)strpos($method, 'Transfer-Encoding is not supported'));
        $this->assertLessThan($refuse, (int)strpos($method, 'invalid Content-Length'));
        $this->assertLessThan($refuse, (int)strpos($method, 'conflicting Content-Length headers'));

        // Before the tail is extracted from the buffer, before the trust
        // gate sees a byte, and before the body-read arming: "refuse
        // BEFORE absorbing the tail" is a POSITION law — the refusal
        // sits BELOW each of these three later landmarks, so the
        // landmark positions bound the refusal position from ABOVE.
        $this->assertLessThan((int)strpos($method, '$body = $end === null'), $refuse);
        $this->assertLessThan((int)strpos($method, 'Application::requestTrustViolation'), $refuse);
        $this->assertLessThan((int)strpos($method, 'while (strlen($body) < $expected'), $refuse);

        // The gate consults shell-031's method identity — not a route
        // list, not a content-type sniff.
        $arm = strpos($method, 'self::methodCarriesBody($method)', (int)strpos($method, 'invalid Content-Length'));
        $this->assertIsInt($arm);
        $this->assertLessThan($refuse, $arm, 'the refusal immediately follows the method gate');

        // The reason phrase is single-sourced through HTTP_REASON.
        $this->assertStringContainsString("411 => 'Length Required'", $src);
        $this->assertStringContainsString('self::HTTP_REASON[411]', $method);
    }

    public function testMethodGateFailsClosedForUnroutableVerbs(): void
    {
        // PUT/PATCH are not on today's route table (they answer 404 at
        // the allow-list BEFORE this arm); the law must already bind the
        // moment any one of them is routed. methodCarriesBody is the
        // shared gate — unknown verbs fail CLOSED.
        $gate = new \ReflectionMethod(ServeCommand::class, 'methodCarriesBody');
        $gate->setAccessible(true);

        foreach (['POST', 'PUT', 'PATCH', 'TRACE', 'FROB'] as $verb) {
            $this->assertTrue($gate->invoke(null, $verb), "$verb must carry the 411 requirement");
        }
        foreach (['GET', 'HEAD', 'OPTIONS', 'DELETE'] as $verb) {
            $this->assertFalse($gate->invoke(null, $verb), "$verb keeps today\'s body-less arm");
        }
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
