<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use Phpdup\Ml\LlmClient;
use Phpdup\Ml\MlClient;
use Phpdup\Ml\MlPairClient;
use Phpdup\Util\Version;
use PHPUnit\Framework\TestCase;

/**
 * once-S82 (php-dup-finder-once-188) — the ML pair/llm transports send
 * a User-Agent policy. once-153 extends the family: the wire proof now
 * covers every outbound leg of all three clients — MlPairClient's curl
 * seam AND stream seam, LlmClient's curl leg AND stream leg, and
 * MlClient's safety curl leg AND stream leg — arriving at a real
 * loopback listener with exactly
 * ONE User-Agent line, `phpdup/<Version::STRING> <tier>`, never the
 * per-host transport defaults (`curl/8.x`, `PHP/8.x`). The seam census
 * over all three source files reads the threading as DATA, so a leg
 * that quietly drops the header again REDS here even before behavior
 * runs.
 *
 * Hermetic: forked one-shot loopback servers only (pcntl-guarded), a
 * deliberate copy of MlPairClientTest's/LlmClientTest's helper
 * discipline — test files cannot share code without a new unlocked
 * fixture. No live network.
 */
final class MlUserAgentPolicyTest extends TestCase
{
    private static function expectedUa(string $tier): string
    {
        return 'phpdup/' . Version::STRING . ' ' . $tier;
    }

    /**
     * The response reflector: measures the User-Agent LINES that
     * actually arrived (count + first value), so the "replace, never
     * duplicate" property the docs promise is asserted on real bytes,
     * not on the caller's intent.
     */
    private static function echoResponse(string $body, string $contentType = 'text/plain'): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: $contentType\r\nContent-Length: "
            . strlen($body) . "\r\n\r\n" . $body;
    }

    private static function userAgentProbe(string $request): string
    {
        $count = preg_match_all('/^User-Agent: (.*)$/mi', $request, $m);

        return 'UA=' . trim((string) ($m[1][0] ?? 'MISSING')) . '|COUNT=' . $count;
    }

    private static function uaReflector(string $request): string
    {
        return self::echoResponse(self::userAgentProbe($request));
    }

    /**
     * One-shot loopback HTTP server in a forked child (copy of the
     * house helper; the child drains headers + declared body before
     * answering so keep-alive clients hand over the complete request).
     *
     * @param callable(string): string $responseFor
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkHttpServer(callable $responseFor, int $acceptTimeoutSec = 5): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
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
            $conn = @stream_socket_accept($server, $acceptTimeoutSec);
            if ($conn !== false) {
                stream_set_timeout($conn, $acceptTimeoutSec);
                $request = '';
                while (!str_contains($request, "\r\n\r\n")) {
                    $chunk = fread($conn, 8192);
                    if ($chunk === false || $chunk === '' || (stream_get_meta_data($conn)['timed_out'] ?? false)) {
                        exit(1);
                    }
                    $request .= $chunk;
                }
                if (preg_match('/^Content-Length: (\d+)$/mi', $request, $m) === 1) {
                    $remaining = (int) $m[1];
                    while ($remaining > 0) {
                        $chunk = fread($conn, min(8192, $remaining));
                        if ($chunk === false || $chunk === '' || (stream_get_meta_data($conn)['timed_out'] ?? false)) {
                            break;
                        }
                        $remaining -= strlen($chunk);
                    }
                }
                @fwrite($conn, $responseFor($request));
                fclose($conn);
            }
            fclose($server);
            exit(0);
        }

        return [$pid, $port, $server];
    }

    private function reapForkedHttpServer(int $pid): void
    {
        $status = 0;
        \pcntl_waitpid($pid, $status);
    }

    // -----------------------------------------------------------------
    // The builder itself: stable, versioned, tier-qualified.
    // -----------------------------------------------------------------

    /**
     * Code-only census of qualified call sites: docblock mentions are
     * T_DOC_COMMENT — invisible here — mirroring the house MAX_RESPONSE_
     * BYTES census, so prose about the header can never impersonate a
     * threading leg.
     *
     * @param string $file   source file to read as data
     * @param string $name   method name token to count
     * @param string $owner  the qualifying token before the scope
     *                       operator: 'self' or a class name like
     *                       'MlPairClient' (for Owner::name), or
     *                       '$this' (for $this->name)
     */
    private static function countQualifiedCallTokens(string $file, string $name, string $owner): int
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $code = []; // list<string> of non-whitespace, non-comment token texts
        foreach ($tokens as $token) {
            if (is_array($token)) {
                if ($token[0] === T_WHITESPACE || $token[0] === T_DOC_COMMENT || $token[0] === T_COMMENT) {
                    continue;
                }
                $code[] = $token[1];
            } else {
                $code[] = $token;
            }
        }
        $scopeOp = $owner === '$this' ? '->' : '::';
        $count   = 0;
        for ($i = 1; $i < count($code); $i++) {
            if ($code[$i] === $name && $code[$i - 1] === $scopeOp && $i >= 2 && $code[$i - 2] === $owner) {
                $count++;
            }
        }

        return $count;
    }

    public function testTransportHeadersBuilderShape(): void
    {
        $pair = MlPairClient::transportHeaders();
        $this->assertSame(['User-Agent: ' . self::expectedUa('ml-pair')], $pair, 'the default tier is the pair client');
        $this->assertSame($pair, MlPairClient::transportHeaders('ml-pair'), 'explicit tier matches the default (one spelling)');
        $this->assertSame(
            ['User-Agent: ' . self::expectedUa('llm-audit')],
            MlPairClient::transportHeaders('llm-audit'),
            'the llm tier rides the same builder — one authority, no second format to drift',
        );
        $this->assertSame(
            ['User-Agent: ' . self::expectedUa('ml-safety')],
            MlPairClient::transportHeaders('ml-safety'),
            'the safety tier (once-153) rides the same builder — one format for all three tiers',
        );
        $this->assertStringContainsString(
            self::expectedUa('ml-pair'),
            implode('|', MlPairClient::transportHeaders()),
            'the identity is byte-stable across calls and carries the single-source version',
        );

        $pairFile = dirname(__DIR__, 3) . '/src/Ml/MlPairClient.php';
        $this->assertSame(
            2,
            self::countQualifiedCallTokens($pairFile, 'transportHeaders', 'self'),
            'exactly two call sites — the pair client dials only through its curl seam and its stream seam, and BOTH thread the identity',
        );
        $llmFile = dirname(__DIR__, 3) . '/src/Ml/LlmClient.php';
        $this->assertSame(
            3,
            self::countQualifiedCallTokens($llmFile, 'wireHeaders', '$this'),
            'the llm identity merges at exactly three doors: the curl leg, the stream leg, and the injected transport seam',
        );
        $safetyFile = dirname(__DIR__, 3) . '/src/Ml/MlClient.php';
        $this->assertSame(
            2,
            self::countQualifiedCallTokens($safetyFile, 'transportHeaders', 'MlPairClient'),
            'the safety client threads the shared builder at exactly two legs — once-153 closed the identity-free /score dialer',
        );
    }

    // -----------------------------------------------------------------
    // Wire proofs: real bytes at a real listener, one line per leg.
    // -----------------------------------------------------------------

    public function testPairStreamLegSendsExactlyOneIdentityHeader(): void
    {
        [$pid, $port, $server] = $this->forkHttpServer(
            static fn (string $request): string => self::uaReflector($request),
        );
        try {
            $client   = new MlPairClient("http://pair.invalid:$port", timeoutSec: 3, allowPrivate: true);
            $decision = ['host' => 'pair.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']];
            $body     = (new \ReflectionMethod($client, 'postJsonStream'))
                ->invoke($client, "http://pair.invalid:$port/score-pair", '{}', $decision);

            $this->assertIsString($body, 'the seam returns the echoed probe on success');
            $this->assertSame(
                'UA=' . self::expectedUa('ml-pair') . '|COUNT=1',
                $body,
                'the stream leg must send exactly one User-Agent — ours, not the wrapper PHP-default beside it',
            );
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testPairCurlLegSendsExactlyOneIdentityHeader(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl leg pin requires ext-curl');
        }
        [$pid, $port, $server] = $this->forkHttpServer(
            static fn (string $request): string => self::uaReflector($request),
        );
        try {
            $client   = new MlPairClient("http://pair.invalid:$port", timeoutSec: 3, allowPrivate: true);
            $decision = ['host' => 'pair.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']];
            $body     = (new \ReflectionMethod($client, 'postJsonCurl'))
                ->invoke($client, "http://pair.invalid:$port/score-pair", '{}', $decision);

            $this->assertIsString($body);
            $this->assertSame(
                'UA=' . self::expectedUa('ml-pair') . '|COUNT=1',
                $body,
                'the curl leg must send exactly one User-Agent — the CURLOPT_HTTPHEADER entry replaces libcurl\'s curl/x default',
            );
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testSafetyStreamLegSendsExactlyOneIdentityHeader(): void
    {
        // once-153 wire proof: the safety dial is greppable like every
        // other phpdup leg — one User-Agent line, our ml-safety value,
        // no PHP/x wrapper default beside it.
        [$pid, $port, $server] = $this->forkHttpServer(
            static fn (string $request): string => self::uaReflector($request),
        );
        try {
            $client   = new MlClient('http://safety.invalid', timeoutSec: 3);
            $decision = ['host' => 'safety.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']];
            $body     = (new \ReflectionMethod($client, 'postJsonStream'))
                ->invoke($client, "http://safety.invalid:$port/score", '{}', $decision);

            $this->assertIsString($body, 'the seam returns the echoed probe on success');
            $this->assertSame(
                'UA=' . self::expectedUa('ml-safety') . '|COUNT=1',
                $body,
                'the safety stream leg must send exactly one User-Agent — ours, not the wrapper PHP-default beside it',
            );
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testSafetyCurlLegSendsExactlyOneIdentityHeader(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl leg pin requires ext-curl');
        }
        [$pid, $port, $server] = $this->forkHttpServer(
            static fn (string $request): string => self::uaReflector($request),
        );
        try {
            $client   = new MlClient('http://safety.invalid', timeoutSec: 3);
            $decision = ['host' => 'safety.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']];
            $body     = (new \ReflectionMethod($client, 'postJsonCurl'))
                ->invoke($client, "http://safety.invalid:$port/score", '{}', $decision);

            $this->assertIsString($body);
            $this->assertSame(
                'UA=' . self::expectedUa('ml-safety') . '|COUNT=1',
                $body,
                'the safety curl leg must send exactly one User-Agent — the CURLOPT_HTTPHEADER entry replaces libcurl\'s curl/x default',
            );
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    /**
     * @return callable(string): string
     */
    private function llmEchoServerResponseFor(): callable
    {
        return static function (string $request): string {
            $body = json_encode([
                'annotations' => [[
                    'finding_id' => 'F1', 'title' => self::userAgentProbe($request), 'proposal' => 'p',
                    'risk' => 'low', 'effort' => 'S', 'intentional' => false,
                ]],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: "
                . strlen($body) . "\r\n\r\n" . $body;
        };
    }

    public function testLlmStreamLegSendsExactlyOneIdentityHeader(): void
    {
        [$pid, $port, $server] = $this->forkHttpServer($this->llmEchoServerResponseFor());
        try {
            $client = new LlmClient(
                'http://127.0.0.1:' . $port, 'm1', 'sekret', true, 3,
                null,                                // no transport seam — real legs only
                static fn (): bool => false,         // force the stream degrade
            );
            $rows = $client->annotateBatch([['finding_id' => 'F1']]);

            $this->assertNotNull($rows);
            $this->assertSame(
                'UA=' . self::expectedUa('llm-audit') . '|COUNT=1',
                $rows[0]['title'],
                'the llm stream leg carries the llm-audit identity, once, beside the bearer',
            );
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testLlmCurlLegSendsExactlyOneIdentityHeader(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl leg pin requires ext-curl');
        }
        [$pid, $port, $server] = $this->forkHttpServer($this->llmEchoServerResponseFor());
        try {
            $client = new LlmClient(
                'http://127.0.0.1:' . $port, 'm1', 'sekret', true, 3,
                null,                                // no transport seam — real legs only
                static fn (): bool => true,          // gate open: the curl leg dials
            );
            $rows = $client->annotateBatch([['finding_id' => 'F1']]);

            $this->assertNotNull($rows);
            $this->assertSame(
                'UA=' . self::expectedUa('llm-audit') . '|COUNT=1',
                $rows[0]['title'],
                'the llm curl leg carries the same identity (and bearer) over cURL',
            );
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testLlmBearerStillRidesAfterTheIdentityLeg(): void
    {
        // The identity must not displace the credential contract: token
        // present => Authorization line rides (after the UA); absent =>
        // it is simply not there. Seam-level proof; the wire-level proof
        // of both lines riding together is the stream/curl pins above.
        $seen = [];
        $transport = static function (string $url, string $body, array $headers) use (&$seen): ?string {
            $seen[] = $headers;

            return '{"annotations":[]}';
        };
        $client = new LlmClient('https://llm.example/v1', 'm1', 'sekret', false, 5, $transport);
        $client->annotateBatch([['finding_id' => 'F1']]);

        $this->assertSame('User-Agent: ' . self::expectedUa('llm-audit'), $seen[0][0], 'identity is the FIRST header line');
        $this->assertContains('Authorization: Bearer sekret', $seen[0], 'the bearer still rides the same request');

        $seen = [];
        $anon = new LlmClient('https://llm.example/v1', 'm1', null, false, 5, $transport);
        $anon->annotateBatch([['finding_id' => 'F1']]);
        $this->assertSame(['User-Agent: ' . self::expectedUa('llm-audit')], $seen[0], 'no token => identity only, zero Authorization lines');
    }

    public function testDocsCarryTheSidecarLogMatch(): void
    {
        // The acceptance names the doc leg: an operator must be able to
        // find the match string in docs/ML.md without reading source.
        $docs = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/ML.md');
        $this->assertStringContainsString('Transport identity', $docs);
        $this->assertStringContainsString('phpdup/', $docs, 'the access-log match prefix is spelled in the doc');
        $this->assertStringContainsString('ml-pair', $docs, 'the pair tier token is spelled in the doc');
        $this->assertStringContainsString('llm-audit', $docs, 'the audit tier token is spelled in the doc');
        $this->assertStringContainsString('ml-safety', $docs, 'the safety tier token (once-153) is spelled in the doc');
        $this->assertStringContainsString('POST /score-pair' . "\n" . 'Content-Type: application/json' . "\n" . 'User-Agent: phpdup/', $docs, 'the pair request example shows the header on the wire block');
        $this->assertStringContainsString('POST /score' . "\n" . 'Content-Type: application/json' . "\n" . 'User-Agent: phpdup/<version> ml-safety', $docs, 'the safety request example shows the header on the wire block');
    }
}
