<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Ml\MlPairClient;
use Phpdup\Parallel\PairScoreWorker;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\LineRange;
use Phpdup\Util\Http;
use PHPUnit\Framework\TestCase;

/**
 * once-S45 (php-dup-finder-once-111): the ML pair tier must honor
 * 429/Retry-After with ONE bounded capture + worker-level backoff —
 * never a retry storm burning the run.
 *
 * Three legs, one cadence:
 *  1. Util\Http's DETAILED transports surface the status and parsed
 *     Retry-After on non-2xx (the plain ?string transports keep their
 *     exact null-body doctrine — pinned as thin delegates here);
 *  2. MlPairClient classifies a stream-leg 429 as an ANSWERING endpoint
 *     (the pre-detailed transport collapsed it into "silence-to-date",
 *     the false-unreachable shape named in the finding) and stamps
 *     lastCallRateLimited()/lastRetryAfterSec() for consumers;
 *  3. PairScoreWorker spends at most ONE retry per logical operation
 *     (batch, then each pair) and stops hammering when its budgets are
 *     spent — the pinned dial sequence over a scripted fork server IS
 *     the mutation-reading cadence proof: loosening any bound explodes
 *     the recorded request log, removing the backoff collapses it.
 *
 * The loopback harness mirrors MlPairClientTest's forkHttpServer shape
 * (house pattern: each transport file owns its server); the scripted
 * variant numbers each request and appends the request line to a log
 * file so the PARENT can count the exact dial cadence after the reap.
 */
final class MlPair429BackoffTest extends TestCase
{
    // -----------------------------------------------------------------
    // Leg 1 — Util\Http detailed transports.
    // -----------------------------------------------------------------

    public function testCurlDetailedLegSurfacesStatusAndRetryAfterOnNon2xx(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('curl transport requires ext-curl');
        }
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string => self::throttleResponse(2),
            1,
        );
        try {
            $result = Http::curlPostDetailed(
                "http://127.0.0.1:$port/score-pair",
                '{}',
                [],
                null,
                3,
                1 << 20,
            );
            self::assertNull($result['body'], 'the null-body doctrine of the plain leg is unchanged');
            self::assertSame(429, $result['status'], 'the refusal must say WHICH refusal it was');
            self::assertSame(2, $result['retryAfterSec'], 'the hint survives the transport now');
            // The plain delegate answers with exactly the same null —
            // one doctrine, two surfaces.
            self::assertNull(Http::curlPost(
                "http://127.0.0.1:$port/score-pair",
                '{}',
                [],
                null,
                3,
                1 << 20,
            ));
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    public function testStreamDetailedLegSurfacesStatusAndRetryAfterOnNon2xx(): void
    {
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string => self::throttleResponse(2),
            1,
        );
        try {
            $pin = [
                'url'       => "http://127.0.0.1:$port/score-pair",
                'header'    => "Host: 127.0.0.1\r\nContent-Type: application/json\r\n",
                'peer_name' => null,
            ];
            $result = Http::streamPostDetailed($pin, '{}', 3, 1 << 20);
            self::assertNull($result['body'], 'a throttled response body never surfaces as a verdict');
            self::assertSame(429, $result['status']);
            self::assertSame(2, $result['retryAfterSec']);
            self::assertNull(Http::streamPost($pin, '{}', 3, 1 << 20));
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    public function testDetailedTransportsKeepOkBodiesAndRefusalStatuses(): void
    {
        // 2xx still surfaces the body (status stamped, hint null); a
        // pin-null refusal dials nothing and answers status 0 — the
        // "no status line ever arrived" shape stays unforgeable.
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string => self::okJsonResponse('{"similarity":0.5,"confidence":0.5}'),
            1,
        );
        try {
            $result = Http::streamPostDetailed(
                ['url' => "http://127.0.0.1:$port/score-pair", 'header' => "Host: 127.0.0.1\r\n", 'peer_name' => null],
                '{}',
                3,
                1 << 20,
            );
            self::assertIsString($result['body']);
            self::assertSame(200, $result['status']);
            self::assertNull($result['retryAfterSec']);
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
        $refused = Http::curlPostDetailed('http://127.0.0.1:1/x', '{}', null, null, 1, 1 << 20);
        self::assertSame(['body' => null, 'status' => 0, 'retryAfterSec' => null], $refused);
        $refused = Http::streamPostDetailed(null, '{}', 1, 1 << 20);
        self::assertSame(['body' => null, 'status' => 0, 'retryAfterSec' => null], $refused);
    }

    /**
     * @dataProvider retryAfterGrammarProvider
     *
     * @param array<string> $headers
     */
    public function testParseRetryAfterGrammar(array $headers, ?int $expected): void
    {
        // guard-drift (2026-12-14, CI repair): the future-date arm used to
        // bake gmdate(time() + 3600) at DATA-PROVIDER COLLECTION time,
        // while the parse leg runs at test-execution time — in a 15-minute
        // full-suite run that gap reaches minutes and the fixed ±60 band
        // flips RED (observed shortfall 190s on run 48088067023, the
        // baseline's 11th failure). The sentinel re-mints inside the test,
        // collapsing mint→parse to the same second; the ±60 band keeps its
        // full discriminating power (past-clamp, junk and negative arms
        // are untouched, and any parser error on the future arm still
        // lands outside the band — measured drift is now sub-second).
        $headers = array_map(
            static fn (string $h): string => $h === 'Retry-After: @FUTURE@'
                ? 'Retry-After: ' . gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT'
                : $h,
            $headers,
        );
        $delta = abs($expected ?? 0) > 3000 ? 60 : 0; // HTTP-date arms age during the run
        $actual = Http::parseRetryAfter($headers);
        if ($delta === 0) {
            self::assertSame($expected, $actual);
            return;
        }
        self::assertIsInt($actual);
        self::assertGreaterThanOrEqual($expected - $delta, $actual);
        self::assertLessThanOrEqual($expected + $delta, $actual);
    }

    /** @return array<string,array{0:array<string>,1:?int}> */
    public static function retryAfterGrammarProvider(): array
    {
        return [
            'delta seconds'          => [['HTTP/1.1 429 Too Many Requests', 'Retry-After: 7'], 7],
            'zero delta'             => [['Retry-After: 0'], 0],
            'case-insensitive name'  => [['RETRY-AFTER:   12'], 12],
            'curl-style CRLF line'   => [["Retry-After: 7\r\n"], 7],
            // sentinel, re-minted at test time — see the guard-drift note
            // in testParseRetryAfterGrammar (collection-time baking aged).
            'http-date future'       => [['Retry-After: @FUTURE@'], 3600],
            'http-date past clamps'  => [['Retry-After: Wed, 21 Oct 2015 07:28:00 GMT'], 0],
            'junk value'             => [['Retry-After: soon'], null],
            'negative delta'         => [['Retry-After: -5'], null],
            'header absent'          => [['HTTP/1.1 503', 'Content-Length: 0'], null],
            'first line wins'        => [['Retry-After: 5', 'Retry-After: 9'], 5],
        ];
    }

    // -----------------------------------------------------------------
    // Leg 2 — client classification + stamps.
    // -----------------------------------------------------------------

    public function testStreamLegFirstAnswer429NeverLatchesUnreachable(): void
    {
        // The exact pre-fix false shape on this machine's blind side:
        // the stream leg collapsed a 429 into "no response received"
        // and the very first reply could kill the tier for the run.
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string => $n === 1
                ? self::throttleResponse(2)
                : '', // second dial: accepted, then headerless death (status 0)
            2,
        );
        try {
            $client   = new MlPairClient('http://ml.invalid', timeoutSec: 2, allowPrivate: true);
            $decision = ['host' => 'ml.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']];
            $notice   = $this->captureErrorStream($client);

            $resp = (new \ReflectionMethod($client, 'postJsonStream'))
                ->invoke($client, "http://ml.invalid:$port/score-pair", '{}', $decision);
            self::assertNull($resp, 'the body policy is unchanged: a throttle verdict is still null');
            self::assertTrue($client->lastCallRateLimited(), 'but the shape now surfaces: 429');
            self::assertSame(2, $client->lastRetryAfterSec());
            self::assertSame(429, $client->lastHttpStatus());
            (new \ReflectionMethod($client, 'classifyLiveness'))->invoke($client, $resp);
            self::assertFalse(self::isDegraded($client), 'a 429 is reachability PROOF, never a latch');
            self::assertSame('reachable', $client->connectionStatus());

            // And once REACHED, a later header-less null keeps the
            // per-pair tolerance (old doctrine preserved for the
            // genuinely-silent shape).
            $resp2 = (new \ReflectionMethod($client, 'postJsonStream'))
                ->invoke($client, "http://ml.invalid:$port/score-pair", '{}', $decision);
            self::assertNull($resp2);
            self::assertFalse($client->lastCallRateLimited(), 'the headerless dial resets the shape: no stale 429');
            self::assertSame(0, $client->lastHttpStatus());
            (new \ReflectionMethod($client, 'classifyLiveness'))->invoke($client, $resp2);
            self::assertFalse(self::isDegraded($client));
            self::assertSame('', $this->drainNotice($notice), 'a throttling sidecar must not shout unreachable');
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    public function testCurlLegFirstAnswer429StampsRateLimited(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('curl transport requires ext-curl');
        }
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string => self::throttleResponse(2),
            1,
        );
        try {
            $client   = new MlPairClient('http://ml.invalid', timeoutSec: 2, allowPrivate: true);
            $decision = ['host' => 'ml.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']];

            $resp = (new \ReflectionMethod($client, 'postJsonCurl'))
                ->invoke($client, "http://ml.invalid:$port/score-pair", '{}', $decision);
            self::assertNull($resp);
            self::assertTrue($client->lastCallRateLimited());
            self::assertSame(2, $client->lastRetryAfterSec());
            (new \ReflectionMethod($client, 'classifyLiveness'))->invoke($client, $resp);
            self::assertFalse(self::isDegraded($client));
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    // -----------------------------------------------------------------
    // Leg 3 — worker bounded retry cadence (the mutation-reading pins).
    // -----------------------------------------------------------------

    public function testWorkerSingleBoundedRetryThenRecovers(): void
    {
        // Script: batch throttles TWICE (first refusal — with a REAL
        // one-second hint that must show up on the wall clock — plus
        // its one bounded retry), then the individual path throttles
        // once and its one retry answers 200. The ONLY shape that can
        // produce that sequence is batch-retry-then-pair-retry; a
        // second batch retry, no backoff, or a skipped actual sleep
        // changes the recorded request sequence / wall-time census.
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static function (string $request, int $n): string {
                if ($n === 1) {
                    return self::throttleResponse(1);
                }
                if ($n <= 3) {
                    return self::throttleResponse(0);
                }
                return self::okJsonResponse('{"similarity":0.9,"confidence":0.8}');
            },
            6,
        );
        try {
            $index = new BlockIndex();
            [$a, $b] = $this->addDivergentBlocks($index, 2);
            $this->scriptedPort = $port;
            $worker = $this->makeWorker($index);
            $t0     = microtime(true);
            $edges  = $worker->score([[$a->id, $b->id]]);
            $wall   = microtime(true) - $t0;

            self::assertCount(1, $edges, 'the retry recovered the verdict');
            self::assertSame([$a->id, $b->id, 0.9, 'ml'], $edges[0]);

            $logLines = $this->readLog($log);
            self::assertSame(
                ['score-batch', 'score-batch', 'score-pair', 'score-pair'],
                $logLines,
                'exactly one bounded retry per logical operation — batch, then the pair; never more',
            );
            $state = $this->workerBackoffState($worker);
            self::assertSame(2, $state['retries'], 'two backoffs spent: the batch retry and the pair retry');
            self::assertGreaterThanOrEqual(
                PairScoreWorker::MAX_BACKOFF_SEC - 1.0 + PairScoreWorker::MIN_BACKOFF_SEC * 2,
                $state['slept'],
                'the one-second Retry-After hint was honored (1.0 base + floors), not ignored',
            );
            self::assertLessThanOrEqual(
                PairScoreWorker::MAX_BACKOFF_SEC - 1.0 + PairScoreWorker::BACKOFF_JITTER_SEC + 0.2,
                $state['slept'],
                'waited, but bounded — the hint ride never escapes the cap+jitter band (a 999s hint would sit this arm red too)',
            );
            self::assertGreaterThanOrEqual(
                $state['slept'] - 0.05,
                $wall,
                'the budgeted wait is ACTUALLY spent on the clock before the retry — the counter alone must not read as waiting (mutation M3)',
            );
            self::assertFalse($this->clientDegraded($worker), 'a recovering throttled tier never latches unreachable');
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    public function testWorkerStopsHammeringPersistentThrottleWithinBudget(): void
    {
        // Always-429 sidecar, five candidate pairs, retry budget four:
        // batch gets its one retry (spend 1), then individual pairs
        // spend retries 2-4, and the loop BREAKS the moment a rate-
        // limited verdict arrives with zero budget — pair 5 is never
        // dialled at all. Removing the budget check explodes the log
        // past 8; removing the per-operation one-retry structure
        // changes the sequence.
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string => self::throttleResponse(0),
            14,
        );
        try {
            $index = new BlockIndex();
            $blocks = $this->addDivergentBlocks($index, 10);
            $pairs = [];
            for ($i = 0; $i < 5; $i++) {
                $pairs[] = [$blocks[$i * 2]->id, $blocks[$i * 2 + 1]->id];
            }
            $this->scriptedPort = $port;
            $worker = $this->makeWorker($index);
            $edges  = $worker->score($pairs);

            self::assertSame([], $edges, 'a throttled-all-run tier contributes no ML edges');
            $logLines = $this->readLog($log);
            self::assertSame(
                array_merge(
                    ['score-batch', 'score-batch'],
                    array_fill(0, 6, 'score-pair'),
                ),
                $logLines,
                'exactly 8 dials: batch + its one retry, then three pairs at one retry each, then STOP — pair 4 and 5 ride the AST tiers in silence',
            );
            $state = $this->workerBackoffState($worker);
            self::assertSame(PairScoreWorker::RATE_LIMIT_RETRY_BUDGET, $state['retries']);
            self::assertLessThanOrEqual(PairScoreWorker::RATE_LIMIT_SLEEP_BUDGET_SEC, $state['slept']);
            self::assertFalse($this->clientDegraded($worker), 'budget exhaustion stops the hammering, it never fakes unreachable');
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    public function testWorkerDoesNotBackoffNon429Failures(): void
    {
        // A 500 is NOT a throttle: no sleep, no retry, the old
        // batch-miss -> per-pair fallback shape preserved (the cadence
        // census: every dial answers 500, exactly two dials happen —
        // batch + pair fallback, zero budget spent).
        [$pid, $port, $server, $log] = $this->forkScriptedServer(
            static fn(string $request, int $n): string =>
                "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 2\r\n\r\nno",
            4,
        );
        try {
            $index = new BlockIndex();
            [$a, $b] = $this->addDivergentBlocks($index, 2);
            $this->scriptedPort = $port;
            $worker = $this->makeWorker($index);
            $edges  = $worker->score([[$a->id, $b->id]]);

            self::assertSame([], $edges);
            self::assertSame(['score-batch', 'score-pair'], $this->readLog($log));
            $state = $this->workerBackoffState($worker);
            self::assertSame(0, $state['retries'], 'non-429 verdicts pay zero retry budget');
            self::assertSame(0.0, $state['slept']);
        } finally {
            fclose($server);
            $this->reapForkedServer($pid);
            @unlink($log);
        }
    }

    public function testBackoffDelayShapeIsBoundedAndJittered(): void
    {
        // Pure math: hint honored, capped, floored by jitter, clamped
        // to the remaining budget. The cap arms are the finding's
        // "no retry storm burning the run" arithmetic.
        $delay = PairScoreWorker::backoffDelaySec(null, 10.0);
        self::assertGreaterThanOrEqual(
            PairScoreWorker::DEFAULT_BACKOFF_SEC + PairScoreWorker::MIN_BACKOFF_SEC,
            $delay,
        );
        self::assertLessThanOrEqual(
            PairScoreWorker::DEFAULT_BACKOFF_SEC + PairScoreWorker::BACKOFF_JITTER_SEC,
            $delay,
        );

        $delay = PairScoreWorker::backoffDelaySec(999, 10.0);
        self::assertGreaterThanOrEqual(PairScoreWorker::MAX_BACKOFF_SEC + PairScoreWorker::MIN_BACKOFF_SEC, $delay);
        self::assertLessThanOrEqual(PairScoreWorker::MAX_BACKOFF_SEC + PairScoreWorker::BACKOFF_JITTER_SEC, $delay);

        $delay = PairScoreWorker::backoffDelaySec(0, 10.0);
        self::assertGreaterThanOrEqual(PairScoreWorker::MIN_BACKOFF_SEC, $delay);
        self::assertLessThanOrEqual(PairScoreWorker::BACKOFF_JITTER_SEC, $delay);

        $delay = PairScoreWorker::backoffDelaySec(-3, 10.0);
        self::assertGreaterThanOrEqual(PairScoreWorker::MIN_BACKOFF_SEC, $delay, 'a nonsensical negative hint floors at zero wait + jitter');

        self::assertSame(0.5, PairScoreWorker::backoffDelaySec(2, 0.5), 'the sleep never exceeds the budget remaining');
        self::assertSame(0.0, PairScoreWorker::backoffDelaySec(7, 0.0));
        self::assertSame(0.0, PairScoreWorker::backoffDelaySec(null, -1.0));

        $seen = [];
        for ($i = 0; $i < 40; $i++) {
            $seen[(string) PairScoreWorker::backoffDelaySec(0, 10.0)] = true;
        }
        self::assertGreaterThan(1, count($seen), 'jitter is real — fork siblings cannot wake in lockstep on one hint');
        foreach (array_keys($seen) as $value) {
            $v = (float) $value;
            self::assertGreaterThanOrEqual(PairScoreWorker::MIN_BACKOFF_SEC, $v);
            self::assertLessThanOrEqual(PairScoreWorker::BACKOFF_JITTER_SEC, $v);
        }
    }

    // -----------------------------------------------------------------
    // Fixtures & harness.
    // -----------------------------------------------------------------

    private function makeWorker(BlockIndex $index): PairScoreWorker
    {
        // Thresholds sit at 0.99/0.99 with containment/IR tiers off so
        // EVERY pair that reaches this worker falls through the AST
        // tiers to the ML candidate list — the tier under test.
        return new PairScoreWorker(
            index: $index,
            similarityThreshold: 0.99,
            treeThreshold: 0.99,
            optionalBlocksEnabled: false,
            mlPairUrl: 'http://127.0.0.1:' . $this->scriptedPort,
            mlPairThreshold: 0.80,
            mlPairTimeoutSec: 3,
            mlPairAllowPrivate: true,
        );
    }

    private int $scriptedPort = 0;

    /**
     * N distinct minimal blocks (literal distinct structuralHash so
     * the exact-hash tier never fires, distinct one-key ngramBags so
     * jaccard sits at 0.0) — each consecutive pair becomes an ML
     * candidate.
     *
     * @return list<Block>
     */
    private function addDivergentBlocks(BlockIndex $index, int $count): array
    {
                $blocks = [];
        for ($i = 0; $i < $count; $i++) {
            $stmts = (new AstParser())->parseCode('<?php function f' . $i . '() { return ' . $i . '; }');
            $block = new Block(
                file: 's45.php',
                range: new LineRange(1, 1),
                kind: 'function',
                namespace: null,
                class: null,
                name: 'f' . $i,
                ast: $stmts[0],
            );
            (new \Phpdup\Normalization\Normalizer(mode: 'aggressive'))->normalize($block);
            $block->id             = 's45-b' . $i;
            $block->structuralHash = 's45-hash-' . $i;
            $block->ngramBag       = ['s45-ngram-' . $i => 1];
            $index->add($block);
            $blocks[] = $block;
        }
        return $blocks;
    }

    /**
     * Scripted loopback server: forkHttpServer's wire mechanics plus
     * (a) a 1-based request number handed to $respondFor and (b) an
     * append-only request log — the dial-cadence census. Child-local
     * $n counts across the connection loop of the single child.
     *
     * @param callable(string,int):string $respondFor
     * @return array{0:int,1:int,2:resource,3:string} [pid, port, listener, logFile]
     */
    private function forkScriptedServer(callable $respondFor, int $serveCount): array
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
        $logFile = tempnam(sys_get_temp_dir(), 'phpdup-s45-log-');
        self::assertIsString($logFile);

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
                $conn = @stream_socket_accept($server, 8);
                if ($conn === false) {
                    break;
                }
                $served++;
                stream_set_timeout($conn, 8);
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
                $line = strtok($request, "\r\n");
                $path = is_string($line) ? (string) (explode(' ', $line)[1] ?? '?') : '?';
                file_put_contents($logFile, ltrim($path, '/') . "\n", FILE_APPEND);
                $response = $respondFor($request, $served);
                if ($response !== '') {
                    @fwrite($conn, $response);
                }
                fclose($conn);
            }
            fclose($server);
            exit($served > 0 ? 0 : 1);
        }
        return [$pid, $port, $server, $logFile];
    }

    /** @return list<string> */
    private function readLog(string $logFile): array
    {
        clearstatcache();
        $raw = file_get_contents($logFile);
        self::assertIsString($raw, 'the scripted server must have logged the dial sequence');
        $lines = array_values(array_filter(explode("\n", $raw), static fn(string $l): bool => $l !== ''));
        return array_map(
            static fn(string $l): string => str_contains($l, 'score-batch') ? 'score-batch' : (str_contains($l, 'score-pair') ? 'score-pair' : $l),
            $lines,
        );
    }

    private function reapForkedServer(int $pid): void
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
        self::fail("forked scripted server $pid never finished — client stalled or the cadence ran away");
    }

    /** @return array{retries:int, slept:float} */
    private function workerBackoffState(PairScoreWorker $worker): array
    {
        return [
            'retries' => (int) (new \ReflectionProperty($worker, 'rateLimitRetriesSpent'))->getValue($worker),
            'slept'   => (float) (new \ReflectionProperty($worker, 'rateLimitSleepSpent'))->getValue($worker),
        ];
    }

    private function clientDegraded(PairScoreWorker $worker): bool
    {
        $client = (new \ReflectionProperty($worker, 'mlPairClient'))->getValue($worker);
        self::assertInstanceOf(MlPairClient::class, $client);
        return self::isDegraded($client);
    }

    // -- response builders ------------------------------------------------

    private static function throttleResponse(int $retryAfterSec): string
    {
        $body = 'wait';
        return "HTTP/1.1 429 Too Many Requests\r\nRetry-After: $retryAfterSec\r\nContent-Length: "
            . strlen($body) . "\r\n\r\n" . $body;
    }

    private static function okJsonResponse(string $json): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: "
            . strlen($json) . "\r\n\r\n" . $json;
    }

    // -- client helpers (mirrors of MlPairClientTest's private ones) ------

    /** @return resource */
    private function captureErrorStream(MlPairClient $client)
    {
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        (new \ReflectionProperty($client, 'errorStream'))->setValue($client, $stream);
        return $stream;
    }

    /** @param resource $stream */
    private function drainNotice($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }

    private static function isDegraded(MlPairClient $client): bool
    {
        return (new \ReflectionProperty($client, 'degraded'))->getValue($client);
    }
}
