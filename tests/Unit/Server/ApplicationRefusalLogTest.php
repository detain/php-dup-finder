<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;

/**
 * once-066 (E-31): the request-gate refusals answered the client but left
 * NO server-side trace. {@see Application}'s only refusal voice was
 * logDispatchRefusal's — dispatch-scoped — so a hostile port-scan, a
 * DNS-rebinding burst or a wave of bad bearer guesses read as perfect
 * silence in the operator log.
 *
 * The cure: exactly one `phpdup serve: refusal:` line per gate refusal,
 * carrying the verdict token and the TCP peer. Two laws bind the shape:
 *
 *  - NEVER log attempted token bytes. A refused bearer header is by
 *    definition an unverified claim; echoing it would leak a live attack
 *    dictionary (and every guessed secret) into the operator channel.
 *    Pins below assert the capture carries no bearer substring and no
 *    guessed-token substring, even though the guess was in the request.
 *  - Silence off the refusals. Accepted traffic and route-level answers
 *    (404 unknown route, the healthz verdict) mint no refusal lines.
 *
 * Gate order is production order (bearer door, then Host → Origin →
 * Content-Type trust), so a request failing BOTH gates mints only the
 * 401 — one line per refusal, never one per gate consulted.
 *
 * The wire shapes are re-pinned alongside (401 plain, 400/403/415 JSON)
 * so the audit leg can never drift into changing what the client sees.
 */
final class ApplicationRefusalLogTest extends TestCase
{
    /** A guessed secret planted in the refused header; must never reach the log. */
    private const GUESSED_TOKEN = 'never-log-supersecret-guess-066';

    /** The configured secret; likewise must never reach the log. */
    private const REAL_TOKEN = 'configured-secret-never-logged-066';

    /** @var list<string> Loopback authorities for the trust-gate legs. */
    private const AUTHORITIES = ['127.0.0.1:8080'];

    private string $previousErrorLog;
    private string $errorLogFile;

    protected function setUp(): void
    {
        $this->previousErrorLog = (string) ini_get('error_log');
        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'phpdup-e31-log-');
        ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        @unlink($this->errorLogFile);
    }

    public function testBearerRefusalMintsExactlyOneLineCarryingVerdictAndPeer(): void
    {
        $app = new Application(new JobQueue(), null, self::REAL_TOKEN);

        $response = $app->handle('GET', '/healthz', '', [], '203.0.113.9:54321');

        $this->assertSame(401, $response['status'], 'the wire answer is unmoved');
        $lines = $this->refusalLines();
        $this->assertCount(1, $lines, 'one refusal, one line');
        $this->assertSame(
            'phpdup serve: refusal: 401 unauthorized peer=203.0.113.9:54321',
            $lines[0],
            'the voice is verdict + peer, exactly'
        );
    }

    public function testBearerRefusalNeverLogsTheAttemptedTokenBytes(): void
    {
        $app = new Application(new JobQueue(), null, self::REAL_TOKEN);

        $response = $app->handle(
            'GET',
            '/healthz',
            '',
            ['authorization' => 'Bearer ' . self::GUESSED_TOKEN],
            '198.51.100.7:40000'
        );

        $this->assertSame(401, $response['status']);
        $this->assertCount(1, $this->refusalLines(), 'a presented-but-wrong header is still one refusal');

        $capture = $this->capturedLog();
        $this->assertStringNotContainsString(self::GUESSED_TOKEN, $capture, 'the guess stays out of the operator log');
        $this->assertStringNotContainsString(self::REAL_TOKEN, $capture, 'the configured secret is never echoed');
        $this->assertStringNotContainsString('bearer', strtolower($capture), 'no bearer substring survives in the capture');
    }

    public function testHostRefusalMintsExactlyOneLine(): void
    {
        $app = new Application(new JobQueue(), null, null, null, null, false, 1, self::AUTHORITIES);

        $response = $app->handle(
            'GET',
            '/healthz',
            '',
            ['host' => 'evil.example'],
            '198.51.100.7:40001'
        );

        $this->assertSame(400, $response['status'], 'the Host verdict body is unmoved');
        $lines = $this->refusalLines();
        $this->assertCount(1, $lines);
        $this->assertSame('phpdup serve: refusal: 400 host peer=198.51.100.7:40001', $lines[0]);
    }

    public function testOriginRefusalMintsExactlyOneLine(): void
    {
        $app = new Application(new JobQueue(), null, null, null, null, false, 1, self::AUTHORITIES);

        $response = $app->handle(
            'GET',
            '/healthz',
            '',
            ['host' => '127.0.0.1:8080', 'origin' => 'http://evil.example'],
            '198.51.100.7:40002'
        );

        $this->assertSame(403, $response['status'], 'the Origin verdict body is unmoved');
        $lines = $this->refusalLines();
        $this->assertCount(1, $lines);
        $this->assertSame('phpdup serve: refusal: 403 origin peer=198.51.100.7:40002', $lines[0]);
    }

    public function testContentTypeRefusalMintsExactlyOneLine(): void
    {
        $app = new Application(new JobQueue(), null, null, null, null, false, 1, self::AUTHORITIES);

        $response = $app->handle(
            'POST',
            '/jobs',
            '{}',
            ['host' => '127.0.0.1:8080', 'content-type' => 'text/plain'],
            '198.51.100.7:40003'
        );

        $this->assertSame(415, $response['status'], 'the Content-Type verdict body is unmoved');
        $lines = $this->refusalLines();
        $this->assertCount(1, $lines);
        $this->assertSame('phpdup serve: refusal: 415 content-type peer=198.51.100.7:40003', $lines[0]);
    }

    public function testUnknownPeerRendersAsTheNamedUnknownNotAMissingField(): void
    {
        $app = new Application(new JobQueue(), null, self::REAL_TOKEN);

        $response = $app->handle('GET', '/healthz', '', [], null);

        $this->assertSame(401, $response['status']);
        $lines = $this->refusalLines();
        $this->assertCount(1, $lines);
        $this->assertSame('phpdup serve: refusal: 401 unauthorized peer=unknown', $lines[0]);
    }

    public function testRequestFailingBothGatesMintsOnlyTheBearerLine(): void
    {
        // Bearer door precedes the trust gate; the audit follows the gates,
        // so a request wrong on both counts is ONE refusal, voiced 401.
        $app = new Application(new JobQueue(), null, self::REAL_TOKEN, null, null, false, 1, self::AUTHORITIES);

        $response = $app->handle(
            'GET',
            '/healthz',
            '',
            ['authorization' => 'Bearer ' . self::GUESSED_TOKEN, 'host' => 'evil.example'],
            '203.0.113.9:55555'
        );

        $this->assertSame(401, $response['status']);
        $lines = $this->refusalLines();
        $this->assertCount(1, $lines, 'one refusal per request, never one per gate consulted');
        $this->assertStringContainsString('401 unauthorized', $lines[0]);
        $this->assertStringNotContainsString(self::GUESSED_TOKEN, $this->capturedLog());
    }

    public function testAcceptedTrafficMintsNoRefusalLines(): void
    {
        $app = new Application(new JobQueue(), null, self::REAL_TOKEN, null, null, false, 1, self::AUTHORITIES);

        $response = $app->handle(
            'GET',
            '/healthz',
            '',
            ['authorization' => 'Bearer ' . self::REAL_TOKEN, 'host' => '127.0.0.1:8080'],
            '127.0.0.1:40000'
        );

        $this->assertSame(200, $response['status'], 'the fully-gated probe still reads ok');
        $this->assertSame([], $this->refusalLines(), 'success stays silent');
        $this->assertSame('', trim($this->capturedLog()), 'and mints no operator noise at all');
    }

    public function testRouteLevelAnswersOutsideTheGatesMintNoRefusalLines(): void
    {
        // A 404 unknown route passed the gates and is not a refusal — the
        // audit leg stays scoped to the four gate classes, the wire answer
        // rides on silently.
        $app = new Application(new JobQueue(), null, self::REAL_TOKEN);

        $response = $app->handle(
            'GET',
            '/nope',
            '',
            ['authorization' => 'Bearer ' . self::REAL_TOKEN],
            '127.0.0.1:40001'
        );

        $this->assertSame(404, $response['status']);
        $this->assertSame([], $this->refusalLines());
    }

    private function capturedLog(): string
    {
        clearstatcache();
        return (string) file_get_contents($this->errorLogFile);
    }

    /**
     * Every refusal-audit line of the capture, timestamp prefix removed
     * (a file-bound error_log decorates each entry; the dispatch-refusal
     * pins in ApplicationTest ride the same fact with an anchored regex —
     * here the voice is asserted verbatim after the decoration).
     *
     * @return list<string>
     */
    private function refusalLines(): array
    {
        $lines = preg_split('/\r?\n/', $this->capturedLog());
        if ($lines === false) {
            return [];
        }

        $refusals = [];
        foreach ($lines as $line) {
            if (!str_contains($line, 'phpdup serve: refusal: ')) {
                continue;
            }
            $refusals[] = preg_replace('/^\[[^\]]*\] /', '', $line) ?? $line;
        }

        return $refusals;
    }
}
