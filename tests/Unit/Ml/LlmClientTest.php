<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use Phpdup\Ml\LlmClient;
use Phpdup\Ml\MlPairClient;
use PHPUnit\Framework\TestCase;

/**
 * Item 8.2 — the client is the wire contract: relabelled SSRF admission,
 * strict decode guards on both passes, env-only bearer, and null-on-
 * failure everywhere. Every test here runs through the injectable
 * transport seam; the once-S14 transport-family pins are the only
 * sockets this family opens, and only loopback ones (forked one-shot
 * servers, pcntl-guarded).
 */
final class LlmClientTest extends TestCase
{
    private ?string $savedToken;

    protected function setUp(): void
    {
        $this->savedToken = getenv(LlmClient::TOKEN_ENV) === false ? null : (string) getenv(LlmClient::TOKEN_ENV);
    }

    protected function tearDown(): void
    {
        if ($this->savedToken === null) {
            putenv(LlmClient::TOKEN_ENV);
        } else {
            putenv(LlmClient::TOKEN_ENV . '=' . $this->savedToken);
        }
    }

    /** @param (callable(string,string,list<string>): ?string)|null $transport */
    private function client(callable $transport, string $token = 'sekret'): LlmClient
    {
        return new LlmClient('https://llm.example/v1', 'm1', $token, false, 5, $transport);
    }

    public function testAdmissionRefusalsSpeakTheLlmKeyNames(): void
    {
        $garbage = LlmClient::urlAdmissionError('not a url', false);
        $this->assertNotNull($garbage);
        $this->assertStringContainsString('llm_url', $garbage);
        $this->assertStringNotContainsString('ml_pair', $garbage, 'an operator must never read a foreign key name in an llm_url refusal');

        $private = LlmClient::urlAdmissionError('http://10.0.0.5:8080', false);
        $this->assertNotNull($private, 'the shared address matrix still refuses private ranges');
        $this->assertStringContainsString('llm_allow_private', $private);
        $this->assertStringContainsString('set the root config key llm_allow_private', $private,
            'the guidance sentence survives the relabel intact and imperative');
        $this->assertStringContainsString('point llm_url at a public address', $private,
            'the URL lever lands in the llm spelling, CLI parenthetical and all');
        $this->assertStringNotContainsString('(CLI:', $private, 'no pair CLI parenthetical may leak into an llm refusal (no argv spelling exists for llm_*)');
        $this->assertStringNotContainsString('--ml-pair-', $private, 'llm_* are config-file keys; no CLI hint (phantom or otherwise) may surface');
        $this->assertStringNotContainsString('ml_pair', $private);

        $this->assertNull(LlmClient::urlAdmissionError('https://llm.example/v1', false), 'a public https endpoint sails the door');
        $this->assertNull(LlmClient::urlAdmissionError('http://10.0.0.5:8080', true), 'the explicit opt-in admits the private sidecar');
    }

    public function testTokenIsEnvOnlyAndBlankMeansUnset(): void
    {
        putenv(LlmClient::TOKEN_ENV);
        $this->assertNull(LlmClient::tokenFromEnv());
        putenv(LlmClient::TOKEN_ENV . '=   ');
        $this->assertNull(LlmClient::tokenFromEnv(), 'a whitespace-only bearer is never sent');
        putenv(LlmClient::TOKEN_ENV . '= abc ');
        $this->assertSame('abc', LlmClient::tokenFromEnv(), 'pasted tokens survive surrounding whitespace');
    }

    public function testBearerHeaderRidesOnlyWhenTokenExists(): void
    {
        $seen = [];
        $transport = static function (string $url, string $body, array $headers) use (&$seen): ?string {
            $seen[] = [$url, $headers];

            return '{"annotations":[]}';
        };

        $this->client($transport)->annotateBatch([['finding_id' => 'F1']]);
        $this->assertSame('https://llm.example/v1/annotate', $seen[0][0], 'the batch rides the /annotate endpoint');
        // once-S82: the seam receives exactly what the real legs send,
        // and that now starts with the stable transport identity — the
        // bearer rides AFTER it, only when a token exists.
        $identity = MlPairClient::transportHeaders('llm-audit');
        $this->assertSame(array_merge($identity, ['Authorization: Bearer sekret']), $seen[0][1]);

        $seen = [];
        $noToken = new LlmClient('https://llm.example/v1', 'm1', null, false, 5, $transport);
        $noToken->annotateBatch([['finding_id' => 'F1']]);
        $this->assertSame($identity, $seen[0][1], 'no credential configured => identity header only, zero Authorization lines');

        $seen = [];
        $blank = new LlmClient('https://llm.example/v1', 'm1', '', false, 5, $transport);
        $blank->annotateBatch([['finding_id' => 'F1']]);
        $this->assertSame($identity, $seen[0][1], 'a blank bearer is never sent (the client normalizes the ctor too, not just the env reader) — and the identity leg rides regardless');
        $this->assertFalse($blank->hasToken());
    }

    public function testAnnotateBatchNormalizesDedupesAndDropsGarbageRows(): void
    {
        $packs = [['finding_id' => 'F1'], ['finding_id' => 'F2'], ['finding_id' => 'F3']];
        $response = json_encode([
            'annotations' => [
                ['finding_id' => 'F1', 'title' => ' T ', 'proposal' => 'P', 'risk' => ' MEDIUM ', 'effort' => ' m ', 'intentional' => true],
                ['finding_id' => 'F1', 'title' => 'dup', 'proposal' => 'd', 'risk' => 'low', 'effort' => 'S', 'intentional' => false],
                ['finding_id' => 'F2', 'title' => 'x', 'proposal' => 'y', 'risk' => 'extreme', 'effort' => 'S', 'intentional' => false],
                ['finding_id' => 'F3', 'title' => 'x', 'proposal' => 'y', 'risk' => 'low', 'effort' => 'XL', 'intentional' => 'yes'],
                'not-an-array',
                ['title' => 'missing id', 'proposal' => 'p', 'risk' => 'low', 'effort' => 'S', 'intentional' => false],
            ],
        ]);
        $rows = $this->client(static fn (): ?string => $response)->annotateBatch($packs);

        $this->assertNotNull($rows);
        $this->assertCount(1, $rows, 'garbage rows lose only themselves; the dedup keeps the first verdict per finding');
        $this->assertSame([
            'finding_id' => 'F1', 'title' => 'T', 'proposal' => 'P', 'risk' => 'medium', 'effort' => 'M', 'intentional' => true,
        ], $rows[0], 'risk lower-cases, effort upper-cases, title trims — the vocabularies are the guard');
    }

    public function testAnnotateBatchRefusesUnusableTransports(): void
    {
        $packs = [['finding_id' => 'F1']];

        $this->assertNull($this->client(static fn (): ?string => null)->annotateBatch($packs), 'transport failure is null, never an exception');
        $this->assertNull($this->client(static fn (): ?string => '][')->annotateBatch($packs), 'non-JSON bodies are refusals');
        $this->assertNull($this->client(static fn (): ?string => '{"wrong":"shape"}')->annotateBatch($packs));
        $this->assertNull($this->client(static fn (): ?string => '{"annotations":[]}')->annotateBatch($packs), 'an empty verdict set is a miss, not a success');
        $this->assertNull($this->client(static fn (): ?string => '{"annotations":"scalar"}')->annotateBatch($packs));
    }

    public function testAnnotateRequestCarriesModelTempZeroAndPacks(): void
    {
        $captured = null;
        $transport = static function (string $url, string $body, array $headers) use (&$captured): ?string {
            $captured = json_decode($body, true);

            return '{"annotations":[{"finding_id":"F1","title":"t","proposal":"p","risk":"low","effort":"S","intentional":false}]}';
        };

        $this->client($transport)->annotateBatch([['finding_id' => 'F1', 'rank' => 1]]);
        $this->assertNotNull($captured);
        $this->assertSame('m1', $captured['model']);
        $this->assertSame(0, $captured['temperature'], 'the §8.2 ruling pins temperature 0');
        $this->assertIsString($captured['instructions']);
        $this->assertSame('F1', $captured['packs'][0]['finding_id']);
        $this->assertSame(['finding_id' => 'F1', 'rank' => 1], $captured['packs'][0]['pack'], 'the pack document rides whole (the builder already capped it)');
    }

    public function testMergeThemesStrictGuards(): void
    {
        $annotated = [['finding_id' => 'F1', 'title' => 't', 'risk' => 'low', 'effort' => 'S', 'intentional' => false]];

        $good = '{"themes":[{"name":"retry","label":"outbound HTTP retry","members":["F1"]}],"summary":"s","landing_order":["retry"]}';
        $merged = $this->client(static fn (): ?string => $good)->mergeThemes($annotated);
        $this->assertNotNull($merged);
        $this->assertSame('outbound HTTP retry', $merged['themes'][0]['label'], 'the semantic label the docs deferred to 8.2 lands here');
        $this->assertSame('s', $merged['summary']);
        $this->assertSame(['retry'], $merged['landing_order']);

        $missingLabel = '{"themes":[{"name":"retry","members":["F1"]}],"summary":"s","landing_order":[]}';
        $merged = $this->client(static fn (): ?string => $missingLabel)->mergeThemes($annotated);
        $this->assertNotNull($merged);
        $this->assertSame('', $merged['themes'][0]['label'], 'a bare name without a phrase is still a usable theme (label degrades to empty, never fabricated)');

        foreach ([
            'garbage',
            '{"themes":"scalar","summary":"s","landing_order":[]}',
            '{"themes":[{"name":"t","members":["F1"]}],"summary":"s"}',
            '{"themes":[{"members":["F1"]}],"summary":"s","landing_order":[]}',
            '{"themes":[{"name":"t","members":[42]}],"summary":"s","landing_order":[]}',
            '{"themes":[{"name":"t","members":["F1"]}],"summary":"s","landing_order":[""]} ',
            '{"themes":[{"name":"","members":["F1"]}],"summary":"s","landing_order":[]}',
        ] as $i => $bad) {
            $this->assertNull(
                $this->client(static fn (): ?string => (string) $bad)->mergeThemes($annotated),
                'theme shape violation ' . $i . ' must refuse the whole pass (half-trusted groupings mislead the schedule)',
            );
        }
    }

    public function testEndpointUrlAndHostAccessors(): void
    {
        $client = $this->client(static fn (): ?string => null);
        $this->assertSame('https://llm.example/v1/themes', LlmClient::endpointUrl('https://llm.example/v1/', '/themes'));
        $this->assertSame('llm.example', $client->host());
        $this->assertSame('m1', $client->model());
        $this->assertTrue($client->hasToken());
        $this->assertFalse((new LlmClient('https://LLM.Example/x', '', null))->hasToken());
        $this->assertSame('llm.example', (new LlmClient('https://LLM.Example/x'))->host(), 'cache scoping lower-cases the host');
        $this->assertSame('', (new LlmClient('garbage'))->host(), 'unparseable => no host claim');
    }

    public function testAnnotationRowValidGatesCachedEntries(): void
    {
        $this->assertTrue(LlmClient::annotationRowValid([
            'finding_id' => 'F1', 'title' => 't', 'proposal' => 'p', 'risk' => 'low', 'effort' => 'S', 'intentional' => true,
        ]));
        $this->assertFalse(LlmClient::annotationRowValid(['finding_id' => 'F1', 'title' => 't', 'proposal' => 'p', 'risk' => 'nope', 'effort' => 'S', 'intentional' => true]), 'a hand-edited cache file is a miss');
        $this->assertFalse(LlmClient::annotationRowValid(['finding_id' => '', 'title' => 't', 'proposal' => 'p', 'risk' => 'low', 'effort' => 'S', 'intentional' => true]));
    }

    public function testBatchAndResponseCeilings(): void
    {
        $this->assertSame(20, LlmClient::BATCH_SIZE, 'the letter batches; 20 packs/request is the shipped ceiling');
        $this->assertSame(4_194_304, LlmClient::MAX_RESPONSE_BYTES, 'own ceiling (not the 1 MiB ml-pair sidecar cap): batch verdicts are bigger than pair scores — disclosed in the report');
    }

    // =====================================================================
    // once-S14 (php-dup-finder-once-033) — the ext-curl gate.
    //
    // A curl-less host must ride the documented stream degrade, not a
    // fatal in Http::curlPost's curl_init(). Production selection reads
    // function_exists('curl_init') exactly like MlClient.php:609 /
    // MlPairClient.php:934; the constructor seam lets a pin force the
    // curl-less branch without uninstalling the extension, so the
    // chooser itself — not just the leg — is exercised end-to-end
    // against a forked loopback server.
    // =====================================================================

    public function testCurlGateDefaultReadsHostTruth(): void
    {
        // The seam's production default IS the sibling selection: an
        // omitted argument resolves to function_exists('curl_init'),
        // so an un-forced client on this host picks the same leg the
        // siblings would.
        $client = new LlmClient('https://llm.example/v1', 'm1', 'sekret');
        $seam   = new \ReflectionProperty($client, 'curlAvailable');

        $this->assertSame(function_exists('curl_init'), $seam->getValue($client)(), 'the un-forced gate mirrors the host truth');
    }

    public function testCurlLessHostCompletesRequestViaStreamLeg(): void
    {
        // The acceptance pin: seam-forced curl-less, transport seam
        // ABSENT (real legs dial), and the full annotateBatch request
        // completes over the stream path — bearer and all. The child
        // echoes the Authorization line it received back inside the
        // verdict title, so the returned row proves the real stream
        // transport carried the real request, not any seam shortcut.
        [$pid, $port, $server] = $this->forkHttpServer(static function (string $request): string {
            $auth   = preg_match('/^Authorization: (.*)$/mi', $request, $m) === 1 ? trim($m[1]) : 'MISSING';
            // Leg fingerprints measured on this repo's transports: the
            // curl leg always carries 'Accept: */*' and no Connection:
            // line; PHP's stream wrapper always sends 'Connection:
            // close' and no Accept:. The echo lets the parent prove
            // WHICH transport dialled, independent of host curl builds.
            $accept = preg_match('/^Accept: (.*)$/mi', $request, $a) === 1 ? trim($a[1]) : 'none';
            $conn   = preg_match('/^Connection: (.*)$/mi', $request, $c) === 1 ? strtolower(trim($c[1])) : 'none';
            $body   = json_encode([
                'annotations' => [[
                    'finding_id' => 'F1', 'title' => $auth . '|ACCEPT=' . $accept . '|CONN=' . $conn, 'proposal' => 'p',
                    'risk' => 'low', 'effort' => 'S', 'intentional' => false,
                ]],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return 'HTTP/1.1 200 OK' . "\r\n" . "Content-Type: application/json\r\n"
                . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
        });
        try {
            $client = new LlmClient(
                'http://127.0.0.1:' . $port, 'm1', 'sekret', true, 3,
                null,                                    // no transport seam — real legs only
                static fn (): bool => false,             // the curl-less host, seam-forced
            );
            $rows = $client->annotateBatch([['finding_id' => 'F1']]);

            $this->assertNotNull($rows, 'a curl-less host must COMPLETE the request via the stream degrade, never fatal (once-033)');
            $this->assertCount(1, $rows);
            $this->assertStringContainsString('Bearer sekret', $rows[0]['title'], 'the bearer rode the stream leg end to end');
            // Leg discriminator: if the gate were ignored and curl
            // dialled, ACCEPT would carry '*/*' and CONN would be
            // 'none' — the stream fingerprint (no Accept, Connection:
            // close) must be what comes back.
            $this->assertStringContainsString('ACCEPT=none', $rows[0]['title'], 'the completion must ride the STREAM leg — curl always ships an Accept header');
            $this->assertStringContainsString('CONN=close', $rows[0]['title'], 'PHP stream wrappers always send Connection: close — its absence means curl dialled');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlLessDegradeKeepsNullOnFailureContract(): void
    {
        // The stream path degrades the SAME way every other leg of this
        // client does: garbage back is a null, never an exception and
        // never a fatal — the audit ships un-annotated with a note.
        [$pid, $port, $server] = $this->forkHttpServer(
            static fn (string $request): string => "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\n][??"
        );
        try {
            $client = new LlmClient(
                'http://127.0.0.1:' . $port, 'm1', null, true, 3,
                null,
                static fn (): bool => false,
            );

            $this->assertNull($client->annotateBatch([['finding_id' => 'F1']]), 'a non-JSON stream reply is a miss, not a crash');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testCurlPostRidesOnlyTheGatedHelper(): void
    {
        // The once-033 grep-ban as a belt: every `Http::curlPost` mention
        // in the client must live inside postCurl() — the helper reached
        // only under the ext-curl gate. A future inline call in the
        // chooser (or anywhere else) re-fats the curl-less host and must
        // fail here first.
        $src   = (string) file_get_contents((new \ReflectionClass(LlmClient::class))->getFileName());
        $total = substr_count($src, 'Http::curlPost(');
        $this->assertSame(1, $total, 'the file owns exactly one curl call site');

        $start = strpos($src, 'private function postCurl');
        $this->assertIsInt($start, 'the gated helper must exist');
        $end   = strpos($src, 'private function ', $start + strlen('private function postCurl'));
        $body  = substr($src, $start, ($end === false ? strlen($src) : $end) - $start);
        $this->assertStringContainsString('Http::curlPost(', $body, 'the single call site must sit inside postCurl()');
    }

    /**
     * One-shot loopback HTTP server in a forked child — a deliberate
     * copy of MlPairClientTest's helper of the same name (test files
     * cannot share code without a new unlocked fixture).
     *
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
                    $remaining = (int) $m[1];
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

    // ------------------------------------------------------------------
    // shell-S50: the OUTBOUND body rides the shared venue's record voice
    // (encode before any dial; invalid UTF-8 crosses substituted), and the
    // class substitution cannot save (INF-class) is refused BY NAME on the
    // operator channel with the transport never opened — a named refusal,
    // never a half-open request, never a silent null.
    // ------------------------------------------------------------------

    public function testOutboundRequestBodySubstitutesInvalidUtf8BeforeSend(): void
    {
        $captured = null;
        $called   = 0;
        $client   = $this->client(static function (string $url, string $body, array $headers) use (&$captured, &$called): ?string {
            $called++;
            $captured = $body;

            return null; // answer like an unreachable endpoint: null decodes to the degrade path
        });

        $this->assertNull($client->annotateBatch([['finding_id' => 'F1', 'excerpt' => "x\xB1\x31y"]]));
        $this->assertSame(1, $called, 'a substitutable body still dials — refusal is for the unsavable class only');

        // The raw hostile byte never crosses the wire: UNESCAPED_UNICODE
        // means the replacement lands as literal U+FFFD bytes, and the
        // transport payload is valid UTF-8 end to end (a strict decode
        // proves it — the endpoint is not asked to accept garbage).
        $this->assertIsString($captured);
        $this->assertStringContainsString('x' . "\xEF\xBF\xBD" . '1y', $captured);
        $this->assertStringNotContainsString("\xB1", $captured);
        $this->assertNotNull(json_decode($captured, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testUnencodableRequestBodyRefusesByNameBeforeAnyTransportDial(): void
    {
        // json_decode('1e999') reaches persisted payloads as float(INF);
        // substitution cannot save it. The leg keeps its never-fatal audit
        // contract (null → the command's degrade note) but the REASON now
        // rides the operator channel — the old silent `=== false → null`
        // laundered it. Encode happens before the transport: half-open is
        // structurally impossible.
        $logFile = sys_get_temp_dir() . '/phpdup_s50_llmlog_' . uniqid('t', true) . '.log';
        $dialled = false;
        $client  = $this->client(static function (string $url, string $body, array $headers) use (&$dialled): ?string {
            $dialled = true;

            return null;
        });

        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $this->assertNull($client->annotateBatch([['finding_id' => 'F1', 'rank' => INF]]));
            $this->assertFalse($dialled, 'no request may open for an unencodable body');

            $this->assertFileExists($logFile);
            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('phpdup audit: LLM request body for /annotate is not wire-encodable', $logged);
            $this->assertStringContainsString('Inf and NaN cannot be JSON encoded', $logged);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($logFile);
        }
    }
}
