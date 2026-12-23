<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Index\BlockIndex;
use Phpdup\Ml\BatchPairScorer;
use Phpdup\Ml\MlClient;
use Phpdup\Ml\MlPairClient;
use Phpdup\Ml\PairScorer;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;

/**
 * E-22 (php-dup-finder-once-061): ML batch chunks are sized in BYTES.
 *
 * The finding: the serial lane flushed its ML buffer at
 * Clusterer::DEFAULT_ML_BATCH_CHUNK (a COUNT of entries) while the
 * transport caps a sidecar ANSWER at MlClient::MAX_RESPONSE_BYTES (one
 * MiB). A full chunk's answer — the named verdict form tops out around
 * 26k pairs — was refused whole by both transports, scoreBatch answered
 * null, and every pair in the chunk paid the per-pair fallback dialling
 * (the storm once-S70's latch cannot catch, because the endpoint DOES
 * answer). The fix rides two lanes:
 *
 * - the serial lane: Clusterer's flush now respects $mlBatchBytes,
 *   projecting each buffered pair's MEASURED vector encoding
 *   (MlPairClient::estimateEntryBytes — the same bytes the batch body
 *   carries) against the budget, so the sidecar's answer stays under
 *   the cap the transport enforces (the floor(cap / min-entry-bytes)
 *   page of the finding, made per-pair exact);
 * - the fork lane: PairScoreWorker owns chunk sizes this seam cannot
 *   reach, so MlPairClient::scoreBatch itself halving-pages a request
 *   whose ANSWER failed on size (transport cap-abort under a 2xx
 *   status, or a sidecar 413), merging positionally aligned pages —
 *   non-size failures (connect death, 429, junk-200) keep their
 *   established shapes, pinned green in MlPairClientTest.
 *
 * The sidecar here is a loopback HTTP server forked exactly in
 * MlPairClientTest's discipline (ephemeral 127.0.0.1:0, Content-Length
 * framed reads, counted accepts, reap-what-you-spawned); it transcripts
 * every request to a file so the parent can count batch events, entry
 * totals, request/response bytes and per-pair fallback dials. The
 * corpus's pair count is computed from its block count — 250 blocks
 * generate the 31_125 fallthrough pairs whose count-sized answer is the
 * storm, and whose byte-sized paging is the acceptance transcript.
 */
final class MlBatchChunkCapTest extends TestCase
{
    /** The reference sidecar's request-body bound (tools/ml-sidecar-example.php). */
    private const SIDECAR_REQUEST_CAP = 1_048_576;

    /**
     * Named-form verdict entries top the 1 MiB response cap at roughly
     * this pair count (the finding's 26-28k band); the storm double
     * refuses answers above it, standing in for the transport's cap
     * abort on the old count-only posture.
     */
    private const STORM_ANSWER_MAX_BATCH = 26_000;

    // -----------------------------------------------------------------
    // seam pins
    // -----------------------------------------------------------------

    public function testByteBudgetBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mlBatchBytes must be >= 1');

        new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            mlBatchBytes: 0,
        );
    }

    public function testByteBudgetDefaultsToTheTransportResponseCeiling(): void
    {
        // The one ceiling, referenced not restated (MlPairClient owns
        // no cap constant — the token census pins that): the serial
        // chunk budget IS the transport's response cap.
        $this->assertSame(MlClient::MAX_RESPONSE_BYTES, Clusterer::ML_BATCH_BYTE_BUDGET);
    }

    // -----------------------------------------------------------------
    // the OLD posture: count sizing, storm outcome (deterministic, no
    // socket — the double's null answer IS the transport-cap shape)
    // -----------------------------------------------------------------

    public function testCountOnlySizingStormsThePerPairLaneWhenTheChunkAnswerCannotFit(): void
    {
        $blocks = $this->corpus(250);
        $double = $this->stormDouble(self::STORM_ANSWER_MAX_BATCH);

        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.99,
            treeThreshold: 0.99,
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            irScoring: false,
            mlPairClient: $double,
            mlPairThreshold: 0.80,
            // production default: the count cap alone, byte lane inert
            // for a scorer that cannot measure its encoding (the
            // engine-S05 chunk-shape pins rely on exactly this).
        );

        $clusterer->cluster($this->index($blocks));

        $totalPairs = (250 * 249) / 2;
        // The old posture in one line: the whole fallthrough stream
        // flushed as ONE over-capable chunk whose void answer sent
        // every single pair down the per-pair lane (once-061's storm).
        $this->assertSame([$totalPairs], $double->batchSizes, 'count sizing let the chunk grow to the full pair stream');
        $this->assertSame($totalPairs, $double->perPairCalls, 'the voided chunk degraded to one per-pair dial per pair');
    }

    // -----------------------------------------------------------------
    // the NEW posture, serial lane, live sidecar: byte-sized chunks,
    // every response capped, zero fallback dials, nothing dropped
    // -----------------------------------------------------------------

    public function testByteSizedChunksUnderLiveSidecarKeepEveryResponseCappedWithZeroFallbackDials(): void
    {
        $this->skipWithoutFork();
        $transcript = (string) tempnam(sys_get_temp_dir(), 'phpdup-e22-serial-');
        [$pid, $port, $server] = $this->forkMlSidecar(
            $this->flatResponder(self::SIDECAR_REQUEST_CAP),
            $transcript,
            maxRequests: 40,
        );
        $client = new MlPairClient("http://127.0.0.1:$port", timeoutSec: 60, allowPrivate: true);
        try {
            $blocks = $this->corpus(250);
            $clusterer = new Clusterer(
                similarity: new JaccardSimilarity(),
                tree: new TreeEditDistance(),
                similarityThreshold: 0.99,
                treeThreshold: 0.99,
                maxDocumentFrequency: 1.0,
                optionalBlocksEnabled: false,
                irScoring: false,
                mlPairClient: $client,
                mlPairThreshold: 0.80,
            );
            $clusters = $clusterer->cluster($this->index($blocks));

            $events = $this->readTranscript($transcript);
            $this->assertNotEmpty($events, 'the sidecar transcripted nothing — the child died before accepting the first dial');
            $batchEvents = array_values(array_filter($events, static fn(array $e): bool => $e['route'] === 'batch'));
            $pairEvents  = array_values(array_filter($events, static fn(array $e): bool => $e['route'] === 'pair'));

            $this->assertGreaterThanOrEqual(2, count($batchEvents), 'the byte budget must page the stream into multiple chunks (one count-sized mega-chunk was the finding)');
            $this->assertSame([], $pairEvents, 'every pair was answered IN ITS BATCH — zero per-pair fallback dials (the storm)');
            $this->assertSame((250 * 249) / 2, array_sum(array_column($batchEvents, 'entries')), 'every fallthrough pair reached a batch page — no buffered chunk was dropped');
            foreach ($batchEvents as $event) {
                $this->assertLessThanOrEqual(self::SIDECAR_REQUEST_CAP, $event['requestBytes'], 'byte-sized requests never breach the sidecar body bound');
                $this->assertLessThan(MlClient::MAX_RESPONSE_BYTES, $event['responseBytes'], 'every chunk stayed answerable under the transport response cap');
                $this->assertSame(200, $event['status'], 'no size refusal was even attempted (the 413 lane stays unexercised when the flush sizes correctly)');
            }

            // Consumption belt: every verdict the sidecar answered was
            // positionally real — with a uniform 0.91 all 250 members
            // joined one ML-tier component.
            $this->assertNotEmpty($clusters);
            $memberIds = [];
            foreach ($clusters as $cluster) {
                foreach ($cluster->members as $member) {
                    $memberIds[$member->id] = true;
                }
            }
            $this->assertCount(250, $memberIds, 'no block fell out of the clustering through a lost chunk');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
            $this->dumpThenUnlink($transcript);
        }
    }

    public function testTinyByteBudgetPagesTheSerialLaneIntoMoreChunksWithoutMovingVerdicts(): void
    {
        $this->skipWithoutFork();
        $transcript = (string) tempnam(sys_get_temp_dir(), 'phpdup-e22-tiny-');
        [$pid, $port, $server] = $this->forkMlSidecar(
            $this->flatResponder(1_000_000),
            $transcript,
            maxRequests: 10,
        );
        $client = new MlPairClient("http://127.0.0.1:$port", timeoutSec: 60, allowPrivate: true);
        try {
            $blocks = $this->corpus(4);
            $clusterer = new Clusterer(
                similarity: new JaccardSimilarity(),
                tree: new TreeEditDistance(),
                similarityThreshold: 0.99,
                treeThreshold: 0.99,
                maxDocumentFrequency: 1.0,
                optionalBlocksEnabled: false,
                irScoring: false,
                mlPairClient: $client,
                mlPairThreshold: 0.80,
                mlBatchBytes: 700,
            );
            $clusterer->cluster($this->index($blocks));

            $events = $this->readTranscript($transcript);
            $this->assertNotEmpty($events, 'the sidecar transcripted nothing — the child died before accepting the first dial');
            $batchEvents = array_values(array_filter($events, static fn(array $e): bool => $e['route'] === 'batch'));
            $pairEvents  = array_values(array_filter($events, static fn(array $e): bool => $e['route'] === 'pair'));

            $this->assertGreaterThanOrEqual(2, count($batchEvents), 'a 700-byte budget cannot hold six combined vectors in one chunk');
            $this->assertSame((4 * 3) / 2, array_sum(array_column($batchEvents, 'entries')), 'the sum of the page sizes equals the pair stream');
            foreach ($batchEvents as $event) {
                $this->assertLessThanOrEqual(700, $event['requestBytes'], 'the projection bound is measured in actual request bytes');
            }
            $this->assertSame([], $pairEvents, 'paging the flush must not change the batch lane answer quality');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
            $this->dumpThenUnlink($transcript);
        }
    }

    // -----------------------------------------------------------------
    // the NEW posture, fork lane (PairScoreWorker's chunk sizes live
    // behind this client seam): scoreBatch pages its own oversized
    // answers by halving, aligned merges, zero per-pair storms
    // -----------------------------------------------------------------

    public function testSidecarRefusedOversizedRequestIsHalvingPagedWithPositionallyAlignedMerge(): void
    {
        $this->skipWithoutFork();
        $transcript = (string) tempnam(sys_get_temp_dir(), 'phpdup-e22-413-');
        [$pid, $port, $server] = $this->forkMlSidecar(
            $this->ratioResponder(self::SIDECAR_REQUEST_CAP),
            $transcript,
            maxRequests: 300,
        );
        $client = new MlPairClient("http://127.0.0.1:$port", timeoutSec: 60, allowPrivate: true);
        try {
            $blocks = $this->corpus(150);
            [$pairs, $expectedRatios] = $this->pairStream($blocks);

            $verdicts = $client->scoreBatch($pairs);

            $this->assertIsArray($verdicts, 'the fork lane must NOT hand the worker a void batch (per-pair storm) when the size refusal is all that went wrong');
            $this->assertCount(count($pairs), $verdicts, 'halving pages merge back to the full positionally aligned list');
            foreach ($verdicts as $i => $verdict) {
                $this->assertIsArray($verdict);
                $this->assertSame($expectedRatios[$i], $verdict['similarity'], "page merge slid the verdict at position $i (alignment is the engine-S20 contract)");
            }

            $events = $this->readTranscript($transcript);
            $statuses = array_column($events, 'status');
            $this->assertContains(413, $statuses, 'the mega request really did breach the sidecar bound — the paging rescue is what answered, not luck');
            $this->assertStringNotContainsString('route=pair', (string) file_get_contents($transcript), 'zero per-pair fallback dials while paging succeeded');
            foreach ($events as $event) {
                if ($event['status'] === 200) {
                    $this->assertLessThan(MlClient::MAX_RESPONSE_BYTES, $event['responseBytes'], 'every page answered under the transport cap');
                }
            }
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
            $this->dumpThenUnlink($transcript);
        }
    }

    public function testTransportCapAbortOfAnOversizedAnswerIsPagedNotStormed(): void
    {
        $this->skipWithoutFork();
        // The response-side shape of the same finding: the REQUEST
        // fits (generous server bound) but the ANSWER would run past
        // 1 MiB — the transports refuse the body mid-transfer (curl
        // write-abort / stream over-cap refusal) under an arrived 2xx
        // status. batchAnswerWasCapped owns that as a size failure and
        // halves; the endpoint stays 'reachable' (once-S70's rule).
        $transcript = (string) tempnam(sys_get_temp_dir(), 'phpdup-e22-pad-');
        [$pid, $port, $server] = $this->forkMlSidecar(
            $this->paddedFlatResponder(requestCap: 8_000_000, padBytes: 200),
            $transcript,
            maxRequests: 300,
        );
        $client = new MlPairClient("http://127.0.0.1:$port", timeoutSec: 60, allowPrivate: true);
        try {
            $blocks = $this->corpus(150);
            [$pairs] = $this->pairStream($blocks);

            $verdicts = $client->scoreBatch($pairs);

            $this->assertIsArray($verdicts, 'an over-cap aborted ANSWER pages instead of voiding into the per-pair lane');
            $this->assertCount(count($pairs), $verdicts);
            $this->assertSame('reachable', $client->connectionStatus(), 'size refusals are liveness proof, never the unreachable latch');

            $events = $this->readTranscript($transcript);
            $oversized = array_filter($events, static fn(array $e): bool => $e['status'] === 200 && $e['responseBytes'] > MlClient::MAX_RESPONSE_BYTES);
            $this->assertNotEmpty($oversized, 'the first page really did intend an over-cap answer (the transport refused it)');
            $this->assertSame(0, count(array_filter($events, static fn(array $e): bool => $e['route'] === 'pair')), 'zero per-pair fallback dials');
            $pages = array_values(array_filter($events, static fn(array $e): bool => $e['status'] === 200));
            $smallest = min(array_column($pages, 'responseBytes'));
            $this->assertLessThan(MlClient::MAX_RESPONSE_BYTES, $smallest, 'paging landed at least one cap-compliant page');
            $accepted = array_sum(array_map(
                static fn(array $e): int => $e['status'] === 200 && $e['responseBytes'] <= MlClient::MAX_RESPONSE_BYTES ? $e['entries'] : 0,
                $events,
            ));
            $this->assertGreaterThan(0, $accepted, 'the merged list is composed of cap-compliant pages');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
            $this->dumpThenUnlink($transcript);
        }
    }

    // -----------------------------------------------------------------
    // corpus builders
    // -----------------------------------------------------------------

    /**
     * n distinct-shape blocks sharing an n-gram spine: every pair is an
     * inverted-index candidate, no pair clears the 0.99 bag gate, no
     * pair collapses on structural hash (forced distinct) — so the
     * whole C(n,2) stream falls through to the ML arm (the shape the
     * finding priced: one count-sized flush of 31_125 pairs). Sizes 1..n
     * make every pair's block_size_ratio content-distinct enough for
     * the alignment belt.
     *
     * @return list<Block>
     */
    private function corpus(int $n): array
    {
        $blocks = [];
        for ($i = 0; $i < $n; $i++) {
            $code = '<?php function f' . $i . '($p) { $q = trim($p); $x = strlen($q); return $x + ' . $i . '; }';
            $stmts = (new AstParser())->parseCode($code);
            $this->assertNotNull($stmts);
            $block = (new BlockExtractor(minSize: 1, maxSize: 100000))->extract('test.php', $stmts)[0];
            (new Normalizer(mode: 'aggressive'))->normalize($block);
            $block->id = sprintf('b%03d', $i);
            $block->structuralHash = 'h' . $i;
            $block->size = $i + 1;
            // A shared spine plus one unique gram per block: every pair
            // shares grams (candidate), misses the 0.99 bag gate, and
            // misses containment at 12/14 — the builder-sanity numbers
            // below pin exactly that lane.
            $block->ngramBag = ['spine_a' => 5, 'spine_b' => 4, 'spine_c' => 3, 's' . $i => 2];
            $blocks[] = $block;
        }

        $jaccard = new JaccardSimilarity();
        $this->assertLessThan(0.99, $jaccard->similarity($blocks[0]->ngramBag, $blocks[1]->ngramBag));
        $this->assertGreaterThan(0.0, $jaccard->similarity($blocks[0]->ngramBag, $blocks[1]->ngramBag));

        return $blocks;
    }

    /**
     * @param list<Block> $blocks
     */
    private function index(array $blocks): BlockIndex
    {
        $index = new BlockIndex();
        foreach ($blocks as $block) {
            $index->add($block);
        }

        return $index;
    }

    /**
     * The full unordered pair stream in the order the client keeps it,
     * with each pair's expected block_size_ratio (PairFeatures' own
     * min/max formula) replayed parent-side for the alignment belt.
     *
     * @param list<Block> $blocks
     * @return array{0: list<array{0: Block, 1: Block}>, 1: list<float>}
     */
    private function pairStream(array $blocks): array
    {
        $pairs = [];
        $ratios = [];
        $n = count($blocks);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $pairs[] = [$blocks[$i], $blocks[$j]];
                $min = min($blocks[$i]->size, $blocks[$j]->size);
                $max = max($blocks[$i]->size, $blocks[$j]->size);
                $ratios[] = $max > 0 ? $min / $max : 0.0;
            }
        }

        return [$pairs, $ratios];
    }

    // -----------------------------------------------------------------
    // sidecar harness (MlPairClientTest::forkHttpServer's discipline,
    // adapted to a MANY-connection transcript server)
    // -----------------------------------------------------------------

    private function skipWithoutFork(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('forked HTTP server reaper requires posix_kill');
        }
    }

    /**
     * @param callable(array{route:string, body:string}): array{status:int, body:string} $decide
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkMlSidecar(callable $decide, string $transcriptPath, int $maxRequests, int $ioTimeoutSec = 25): array
    {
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
            $log = @fopen($transcriptPath, 'a');
            $served = 0;
            for ($i = 0; $i < $maxRequests; $i++) {
                $conn = @stream_socket_accept($server, $ioTimeoutSec);
                if ($conn === false) {
                    break; // client finished early or the window expired: job done
                }
                stream_set_timeout($conn, $ioTimeoutSec);
                $head = '';
                $body = '';
                while (!str_contains($head, "\r\n\r\n")) {
                    $chunk = fread($conn, 8192);
                    if ($chunk === false || $chunk === '' || (stream_get_meta_data($conn)['timed_out'] ?? false)) {
                        break;
                    }
                    $head .= $chunk;
                }
                // A small request arrives whole: the header loop's last
                // fread already swallowed the body past \r\n\r\n. Cut it
                // back out BEFORE reading the socket for it — reading a
                // drained pipe for bytes already in hand is how a naive
                // loop records request=0 (MlPairClientTest's reference
                // never re-reads the body, so it never had to solve this).
                $split = strpos($head, "\r\n\r\n");
                if ($split !== false) {
                    $body = substr($head, $split + 4);
                    $head = substr($head, 0, $split + 4);
                }
                // The header lines end with CRLF, so an anchored
                // ^…$(/m) pattern can never match: PCRE's $ sits before
                // the \n and the trailing \r of the header line breaks
                // it. Un-anchored is the frame the curl leg actually
                // sends (Content-Length rides last, 1771\r\n).
                if (preg_match('/Content-Length:\s*(\d+)/i', $head, $m) === 1) {
                    $remaining = (int) $m[1] - strlen($body);
                    while ($remaining > 0) {
                        $chunk = fread($conn, min(65536, $remaining));
                        if ($chunk === false || $chunk === '') {
                            break; // dead or stalled peer: answer with what arrived
                        }
                        $body .= $chunk;
                        $remaining -= strlen($chunk);
                    }
                }
                $route = str_contains($head, ' /score-batch') ? 'batch' : 'pair';
                $verdict = $decide(['route' => $route, 'body' => $body]);
                $entries = $route === 'batch' ? $this->countPairs($body) : 1;
                if ($log !== false) {
                    fwrite($log, sprintf(
                        "route=%s entries=%d request=%d response=%d status=%d\n",
                        $route,
                        $entries,
                        strlen($body),
                        strlen($verdict['body']),
                        $verdict['status'],
                    ));
                    fflush($log);
                }
                $served++;
                @fwrite($conn, $this->frame($verdict['status'], $verdict['body']));
                fclose($conn);
            }
            if ($log !== false) {
                fclose($log);
            }
            fclose($server);
            exit($served > 0 ? 0 : 1);
        }

        return [$pid, $port, $server];
    }

    /**
     * Cheap transcript-side pair count: the body is exactly
     * {"pairs":[...]} with one object per entry, so counting the
     * feature_version keys names the entry count without decoding the
     * megabytes (the child runs this on every request).
     */
    private function countPairs(string $body): int
    {
        return substr_count($body, '"feature_version"');
    }

    /**
     * @return array{status:int, body:string}
     */
    private function frame(int $status, string $body): string
    {
        $line = $status === 200 ? 'HTTP/1.1 200 OK' : 'HTTP/1.1 ' . $status . ' Refused';

        return $line . "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body)
            . "\r\nConnection: close\r\n\r\n" . $body;
    }

    /**
     * @return callable(array{route:string, body:string}): array{status:int, body:string}
     */
    private function flatResponder(int $requestCap): callable
    {
        return static function (array $req) use ($requestCap): array {
            if ($req['route'] !== 'batch') {
                return ['status' => 200, 'body' => '{"similarity":0.5,"confidence":0.5}'];
            }
            if (strlen($req['body']) > $requestCap) {
                return ['status' => 413, 'body' => '{"error":"body bound"}'];
            }
            $n = substr_count($req['body'], '"feature_version"');

            return ['status' => 200, 'body' => '{"results":[' . implode(',', array_fill(0, $n, '{"similarity":0.91,"confidence":0.78}')) . ']}'];
        };
    }

    /**
     * Echoes each entry's own block_size_ratio as its similarity, so the
     * merged page list is content-verifiable pair by pair (alignment).
     *
     * @return callable(array{route:string, body:string}): array{status:int, body:string}
     */
    private function ratioResponder(int $requestCap): callable
    {
        return static function (array $req) use ($requestCap): array {
            if ($req['route'] !== 'batch') {
                return ['status' => 200, 'body' => '{"similarity":0.5,"confidence":0.5}'];
            }
            if (strlen($req['body']) > $requestCap) {
                return ['status' => 413, 'body' => '{"error":"body bound"}'];
            }
            $decoded = json_decode($req['body'], true);
            $results = [];
            foreach ($decoded['pairs'] ?? [] as $vector) {
                $results[] = ['similarity' => (float) ($vector['block_size_ratio'] ?? 0.0), 'confidence' => 0.7];
            }

            return ['status' => 200, 'body' => json_encode(['results' => $results])];
        };
    }

    /**
     * Flat verdicts carrying a `padBytes` fat note field: batches beyond
     * roughly cap/(36+pad) pairs mint an ANSWER over the transport's
     * response ceiling (refused mid-transfer, the 413 lane staying
     * unexercised because the REQUEST side is generous).
     *
     * @return callable(array{route:string, body:string}): array{status:int, body:string}
     */
    private function paddedFlatResponder(int $requestCap, int $padBytes): callable
    {
        return static function (array $req) use ($requestCap, $padBytes): array {
            if ($req['route'] !== 'batch') {
                return ['status' => 200, 'body' => '{"similarity":0.5,"confidence":0.5}'];
            }
            if (strlen($req['body']) > $requestCap) {
                return ['status' => 413, 'body' => '{"error":"body bound"}'];
            }
            $n = substr_count($req['body'], '"feature_version"');
            $entry = '{"similarity":0.91,"confidence":0.78,"note":"' . str_repeat('x', $padBytes) . '"}';

            return ['status' => 200, 'body' => '{"results":[' . implode(',', array_fill(0, $n, $entry)) . ']}'];
        };
    }

    /**
     * @return list<array{route:string, entries:int, requestBytes:int, responseBytes:int, status:int}>
     */
    private function readTranscript(string $path): array
    {
        $raw = (string) file_get_contents($path);
        if (getenv('E22_DUMP_TRANSCRIPT') !== false && $raw !== '') {
            fwrite(STDERR, "[E-22 transcript $path]\n" . $raw);
        }
        $events = [];
        foreach (explode("\n", $raw) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $fields = [];
            foreach (explode(' ', trim($line)) as $pair) {
                [$k, $v] = explode('=', $pair, 2);
                $fields[$k] = $v;
            }
            $events[] = [
                'route'         => (string) $fields['route'],
                'entries'       => (int) $fields['entries'],
                'requestBytes'  => (int) $fields['request'],
                'responseBytes' => (int) $fields['response'],
                'status'        => (int) $fields['status'],
            ];
        }

        return $events;
    }

    /**
     * Reap OUR forked sidecar (never any other pid): the child needs no
     * deadline-driven existence — the parent knows the client run is done,
     * so a polite SIGTERM ends its blocked accept at once (fast under any
     * load, and it can never pre-deadline the client the way a short child
     * accept window used to). The SIGKILL + bounded wait is the net, the
     * reference harness's 20 s shape with the roles reversed.
     */
    /**
     * Failure forensics: E22_DUMP_TRANSCRIPT=1 keeps the raw sidecar
     * transcript on the error stream when an assertion trips before
     * readTranscript ran (the file would otherwise be unlinked with the
     * evidence in finally).
     */
    private function dumpThenUnlink(string $path): void
    {
        if (getenv('E22_DUMP_TRANSCRIPT') !== false) {
            $raw = (string) file_get_contents($path);
            if ($raw !== '') {
                fwrite(STDERR, "[E-22 final transcript $path]\n" . $raw);
            }
        }
        @unlink($path);
    }

    private function reapForkedHttpServer(int $pid): void
    {
        $status   = 0;
        $deadline = microtime(true) + 10.0;
        posix_kill($pid, SIGTERM);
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
        $this->fail("forked HTTP server $pid never finished even on SIGKILL");
    }

    // -----------------------------------------------------------------
    // doubles
    // -----------------------------------------------------------------

    /**
     * Stands in for the finding's transport shape without a socket: a
     * scorer whose batch answer VOIDED (null) above the named-form
     * response ceiling — exactly what the 1 MiB transport abort did to
     * a count-sized chunk — counting every per-pair fallback dial the
     * degradation lane then pays.
     */
    private function stormDouble(int $maxAnswerableBatch): PairScorer & BatchPairScorer
    {
        return new class($maxAnswerableBatch) implements PairScorer, BatchPairScorer {
            /** @var list<int> */
            public array $batchSizes = [];

            public int $perPairCalls = 0;

            public function __construct(private int $maxAnswerableBatch)
            {
            }

            /**
             * @param list<array{0: Block, 1: Block}> $pairs
             */
            #[\Override]
            public function scoreBatch(array $pairs): ?array
            {
                $this->batchSizes[] = count($pairs);
                if (count($pairs) > $this->maxAnswerableBatch) {
                    return null; // the over-cap answer refused whole (once-061)
                }
                $out = [];
                foreach ($pairs as $__) {
                    $out[] = ['similarity' => 0.91, 'confidence' => 0.78];
                }

                return $out;
            }

            #[\Override]
            public function score(Block $a, Block $b): ?array
            {
                $this->perPairCalls++;

                return ['similarity' => 0.91, 'confidence' => 0.78];
            }
        };
    }
}
