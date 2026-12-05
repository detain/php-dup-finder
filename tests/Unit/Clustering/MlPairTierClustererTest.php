<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Index\BlockIndex;
use Phpdup\Ml\BatchPairScorer;
use Phpdup\Ml\PairScorer;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;

/**
 * Verifies that the option-6 ML pair-tier fallback in
 * {@see Clusterer} produces edges when the model returns a high
 * enough similarity for a pair the AST + IR tiers reject, and
 * gracefully no-ops when the model is unavailable.
 *
 * The scorer is mocked via an anonymous subclass of {@see MlPairClient}
 * — we don't run a real HTTP server in unit tests; the integration
 * contract is exercised by {@see \Phpdup\Tests\Unit\Ml\MlPairClientTest}.
 */
final class MlPairTierClustererTest extends TestCase
{
    public function testMlTierProducesEdgeWhenAstAndIrTiersReject(): void
    {
        $a = $this->buildBlock('<?php function f($x) { return $x + 1; }');
        $b = $this->buildBlock('<?php function f($id) { User::destroy($id); }');

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $client = $this->fakeClient(returnSimilarity: 0.95);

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

        $clusters = $clusterer->cluster($index);
        $this->assertCount(1, $clusters,
            'a sufficiently high model-returned similarity must produce an edge');
        $this->assertCount(2, $clusters[0]->members);
    }

    public function testMlTierNoEdgeWhenModelScoresBelowThreshold(): void
    {
        $a = $this->buildBlock('<?php function f($x) { return $x + 1; }');
        $b = $this->buildBlock('<?php function f($id) { User::destroy($id); }');

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $client = $this->fakeClient(returnSimilarity: 0.50);

        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.99,
            treeThreshold: 0.99,
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            mlPairClient: $client,
            mlPairThreshold: 0.80,
        );

        $this->assertSame([], $clusterer->cluster($index));
    }

    public function testMlTierFailsGracefullyWhenClientReturnsNull(): void
    {
        $a = $this->buildBlock('<?php function f($x) { return $x + 1; }');
        $b = $this->buildBlock('<?php function f($id) { User::destroy($id); }');

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $client = $this->fakeClient(returnSimilarity: null);

        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.99,
            treeThreshold: 0.99,
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            mlPairClient: $client,
            mlPairThreshold: 0.80,
        );

        $this->assertSame([], $clusterer->cluster($index),
            'a null score (transport error) must leave the cluster set unchanged');
    }

    public function testNoMlClientLeavesPipelineUnchanged(): void
    {
        // Sanity check: without an MlPairClient, behaviour is the
        // baseline AST scoring tier (here both blocks share the same
        // canonical hash so they cluster trivially).
        $a = $this->buildBlock('<?php function f($x) { return $x + 1; }');
        $b = $this->buildBlock('<?php function g($y) { return $y + 1; }');

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
        );
        $this->assertCount(1, $clusterer->cluster($index));
    }

    /**
     * Build an in-memory PairScorer that returns a fixed
     * `{similarity, confidence}` payload (or null) without going
     * over the network.
     *
     * engine-S05: it deliberately implements ONLY {@see PairScorer} —
     * the capability-less shape — so every pre-existing arm below runs
     * the per-pair degradation lane; {@see self::$scoreCalls} makes
     * that lane countable.
     */
    private function fakeClient(?float $returnSimilarity): PairScorer
    {
        return new class($returnSimilarity) implements PairScorer {
            public int $scoreCalls = 0;
            public function __construct(private readonly ?float $sim) {}
            public function score(Block $a, Block $b): ?array
            {
                $this->scoreCalls++;
                if ($this->sim === null) {
                    return null;
                }
                return ['similarity' => $this->sim, 'confidence' => 1.0];
            }
        };
    }

    private function buildBlock(string $code): Block
    {
        $stmts = (new AstParser())->parseCode($code);
        $blocks = (new BlockExtractor(minSize: 1))->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $block = $blocks[0];
        (new Normalizer(mode: 'aggressive'))->normalize($block);
        $block->structuralHash = (new SubtreeHasher())->hash($block->canonical);
        $block->ngramBag = (new NgramFingerprint(3))->fingerprint($block->canonical);
        $block->id = $block->structuralHash . '_' . spl_object_id($block);
        return $block;
    }

    // -----------------------------------------------------------------
    // engine-S15 / php-dup-finder-engine-056 item 2 — the ML lens is a
    // rescue for pairs the TREE refuted, not only for pairs the bag
    // gate rejected: a Jaccard-pass + TED-fail pair used to die at the
    // `continue` before the model was ever consulted.
    // -----------------------------------------------------------------

    public function testMlArmRescuesATedRefutedPairPreviouslyDead(): void
    {
        [$a, $b] = $this->tedRefutedPair();

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.8,   // bag gate PASSES (forced-equal bags)
            treeThreshold: 0.85,        // APTED refutes — the TED-refuted lane
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            irScoring: false,
            mlPairClient: $this->fakeClient(returnSimilarity: 0.95),
            mlPairThreshold: 0.80,
        );

        $clusters = $clusterer->cluster($index);
        $this->assertCount(1, $clusters, 'the ML arm must evaluate a TED-refuted pair (engine-056 acceptance)');
        $this->assertSame('ml', $clusters[0]->pairs[0]['matchTier'],
            'first-wins: Jaccard never emitted the edge (TED refuted it), so the ML arm stamps its own tier');
    }

    public function testSameTedRefutedPairStaysDeadWithoutTheMlLens(): void
    {
        // Control: same pair, no model — nothing survives (containment
        // excluded by the scope ruling, IR off), as the old `continue`
        // produced.
        [$a, $b] = $this->tedRefutedPair();

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.8,
            treeThreshold: 0.85,
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            irScoring: false,
        );

        $this->assertSame([], $clusterer->cluster($index));
    }

    /**
     * Straight-line vs nested-control-flow pair with forced-equal n-gram
     * bags: Jaccard claims it at 1.0, real APTED refutes it. Builder
     * sanity pinned so normaliser drift cannot move the pair out of the
     * TED-refuted lane unnoticed.
     *
     * @return array{0: Block, 1: Block}
     */
    private function tedRefutedPair(): array
    {
        $codeA = '<?php function probe_A($p) { $a = strlen($p); $b = $a + 1; $c = $b + 2; $d = $c * 3; return [$a, $b, $c, $d]; }';
        $codeB = '<?php function probe_B($p) { if ($p) { $a = strlen($p); $b = $a + 1; } else { $a = 0; $b = 0; } '
            . 'for ($i = 0; $i < 2; $i++) { $c = $b + $i; } $d = $c * 3; return [$a, $b, $c, $d]; }';

        $blocks = [];
        foreach ([['ML-A', $codeA], ['ML-B', $codeB]] as [$id, $code]) {
            $stmts = (new AstParser())->parseCode($code);
            $this->assertNotNull($stmts);
            $block = (new BlockExtractor(minSize: 1, maxSize: 100000))->extract('test.php', $stmts)[0];
            (new Normalizer(mode: 'aggressive'))->normalize($block);
            $block->structuralHash = (new SubtreeHasher())->hash($block->canonical);
            $block->id       = $id;
            $block->ngramBag = ['g_strlen' => 2, 'g_add' => 3, 'g_mul' => 1, 'g_ret' => 2];
            $blocks[] = $block;
        }

        $jac    = (new JaccardSimilarity())->similarity($blocks[0]->ngramBag, $blocks[1]->ngramBag);
        $tedSim = (new TreeEditDistance())->similarity($blocks[0]->canonical, $blocks[1]->canonical, 0.85);
        $this->assertNotSame($blocks[0]->structuralHash, $blocks[1]->structuralHash,
            'builder sanity: divergent trees must not collapse to one structural hash');
        $this->assertGreaterThanOrEqual(0.8, $jac, 'builder sanity: pair reaches the Jaccard lane');
        $this->assertLessThan(0.85, $tedSim, 'builder sanity: APTED must refute the pair (TED-refuted lane)');

        return $blocks;
    }

    // =================================================================
    // engine-S05 / php-dup-finder-engine-004 — the serial engine batches
    // its ML fallthrough candidates instead of paying one synchronous
    // round-trip per pair. The batched lane is gated on the
    // BatchPairScorer capability; per-pair score() stays the degradation
    // lane, and both lanes must agree at cluster level for the same
    // scores (buffer-position moves are order-neutral downstream).
    // =================================================================

    public function testSerialEngineBatchesFallthroughPairsWhenScorerImplementsBatching(): void
    {
        [$a, $b, $c] = $this->fallthroughCorpus();

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);
        $index->add($c);

        $mock = $this->fakeBatchClient(['M1|M2' => 0.95, 'M1|M3' => 0.95, 'M2|M3' => 0.95]);
        $clusterer = $this->makeClusterer($mock);

        $clusters = $clusterer->cluster($index);

        // Three fallthrough pairs, ONE batch call (the default chunk
        // mirrors the fork window, so all three ride the final partial flush).
        $this->assertSame([3], $mock->batchSizes,
            'the serial path must ask the batched lane exactly once for three buffered pairs');
        $this->assertSame(0, $mock->perPairCalls,
            'a batching scorer must never see a per-pair score() call on the serial path');
        $this->assertCount(1, $clusters);
        $this->assertCount(3, $clusters[0]->members);
        $this->assertCount(3, $clusters[0]->pairs);
        foreach ($clusters[0]->pairs as $pair) {
            $this->assertSame('ml', $pair['matchTier']);
        }
    }

    public function testSerialChunkingMirrorsTheForkWindowWithAFinalPartialFlush(): void
    {
        [$a, $b, $c] = $this->fallthroughCorpus();

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);
        $index->add($c);

        $mock = $this->fakeBatchClient(['M1|M2' => 0.95, 'M1|M3' => 0.95, 'M2|M3' => 0.95]);
        // Chunk 2 over three buffered pairs: [2] at the boundary, [1] as
        // the final PARTIAL chunk flushed before scorePairsSerially returns.
        $clusterer = $this->makeClusterer($mock, mlBatchChunk: 2);

        $clusterer->cluster($index);

        $this->assertSame([2, 1], $mock->batchSizes,
            'chunking must flush a full chunk at the boundary and the final partial chunk at return');
        $this->assertSame(0, $mock->perPairCalls);
        // Buffer-flush pin (acceptance 2): every fallthrough pair reached a
        // verdict — none silently dropped in the buffer.
        $seen = array_map(static fn(array $p): string => $p[0] . '|' . $p[1], $mock->seenPairs);
        sort($seen);
        $this->assertSame(['M1|M2', 'M1|M3', 'M2|M3'], $seen);
    }

    public function testChunkBoundaryBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->makeClusterer($this->fakeBatchClient([]), mlBatchChunk: 0);
    }

    public function testNonBatchingScorerKeepsThePerPairDegradationLane(): void
    {
        [$a, $b, $c] = $this->fallthroughCorpus();

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);
        $index->add($c);

        $client = $this->fakeClient(returnSimilarity: 0.95);
        $this->assertNotInstanceOf(BatchPairScorer::class, $client,
            'the degradation double must stay capability-less by construction');
        $clusterer = $this->makeClusterer($client);

        $clusters = $clusterer->cluster($index);

        $this->assertSame(3, $client->scoreCalls,
            'without the batch capability every fallthrough pair rides the per-pair lane');
        $this->assertCount(1, $clusters);
        $this->assertCount(3, $clusters[0]->members);
    }

    public function testBatchRefusalWholeDegradesToPerPairScoring(): void
    {
        [$a, $b, $c] = $this->fallthroughCorpus();

        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);
        $index->add($c);

        $mock = $this->fakeBatchClient(['M1|M2' => 0.95, 'M1|M3' => 0.95, 'M2|M3' => 0.95]);
        $mock->refuseBatch = true; // transport-failure shape (null whole)
        $clusterer = $this->makeClusterer($mock);

        $clusters = $clusterer->cluster($index);

        $this->assertSame([3], $mock->batchSizes, 'the batch lane is attempted first');
        $this->assertSame(3, $mock->perPairCalls,
            'a whole-batch null falls back to per-pair scoring, mirroring PairScoreWorker');
        $this->assertCount(3, $clusters[0]->pairs, 'the degraded verdicts still mint the edges');
    }

    public function testBatchedAndDegradedLanesAgreeAtClusterLevel(): void
    {
        // Mixed verdicts including a below-threshold pair: the acceptance
        // law is that the SAME scores produce the SAME accepted edges on
        // either lane (buffer positions differ, edge content cannot).
        $table = ['M1|M2' => 0.95, 'M1|M3' => 0.40, 'M2|M3' => 0.85];

        [$a1, $b1, $c1] = $this->fallthroughCorpus();
        $index1 = new BlockIndex();
        $index1->add($a1);
        $index1->add($b1);
        $index1->add($c1);
        $batchClusters = $this->makeClusterer($this->fakeBatchClient($table), mlBatchChunk: 2)
            ->cluster($index1);

        [$a2, $b2, $c2] = $this->fallthroughCorpus();
        $index2 = new BlockIndex();
        $index2->add($a2);
        $index2->add($b2);
        $index2->add($c2);
        $perPairClusters = $this->makeClusterer($this->fakeTableClient($table))
            ->cluster($index2);

        $project = static fn(array $clusters): array => array_map(
            static fn($cl): array => [
                $cl->id,
                array_map(static fn(Block $b): string => $b->id, $cl->members),
                $cl->medoidId,
                $cl->similarity,
                $cl->pairs,
            ],
            $clusters,
        );
        $this->assertSame(
            $project($perPairClusters),
            $project($batchClusters),
            'accepted edges (ids, tiers, similarities) must be identical across the two lanes for the same scores',
        );
        $pairKeys = array_map(
            static fn(array $p): string => $p['blockA'] . '|' . $p['blockB'] . '|' . $p['matchTier'],
            $batchClusters[0]->pairs,
        );
        $this->assertCount(2, $pairKeys,
            'only the two above-threshold verdicts mint edges (the 0.40 pair is refused identically)');
        $this->assertContains('M1|M2|ml', $pairKeys);
        $this->assertContains('M2|M3|ml', $pairKeys);
        $this->assertNotContains('M1|M3|ml', $pairKeys,
            'a below-threshold verdict is rejected identically on both lanes');
    }

    public function testSerialBatchChunkDefaultMirrorsTheCandidateWindow(): void
    {
        $this->assertSame(
            ClusterStage::CANDIDATE_WINDOW,
            Clusterer::DEFAULT_ML_BATCH_CHUNK,
            'the serial ML chunk mirrors the fork window — one number, drift-pinned',
        );
    }

    /**
     * Batch-capable mock: counts how the Clusterer's serial lane shapes
     * its calls (batch chunk sizes, per-pair count) and answers verdicts
     * from a table keyed by canonical "idA|idB" pair strings.
     *
     * @param array<string, float> $table pair key => similarity
     */
    private function fakeBatchClient(array $table): object
    {
        return new class($table) implements BatchPairScorer {
            /** @var list<int> batch sizes in call order */
            public array $batchSizes = [];
            /** @var list<array{0:string,1:string}> pair ids as requested */
            public array $seenPairs = [];
            public int $perPairCalls = 0;
            public bool $refuseBatch = false;

            public function __construct(private readonly array $table) {}

            public function score(Block $a, Block $b): ?array
            {
                $this->perPairCalls++;
                return $this->verdict($a, $b);
            }

            public function scoreBatch(array $pairs): ?array
            {
                $this->batchSizes[] = count($pairs);
                foreach ($pairs as [$a, $b]) {
                    $this->seenPairs[] = [$a->id, $b->id];
                }
                if ($this->refuseBatch) {
                    return null;
                }
                $out = [];
                foreach ($pairs as [$a, $b]) {
                    $out[] = $this->verdict($a, $b);
                }
                return $out;
            }

            private function verdict(Block $a, Block $b): ?array
            {
                $sim = $this->table[$a->id . '|' . $b->id] ?? null;
                return $sim === null ? null : ['similarity' => $sim, 'confidence' => 1.0];
            }
        };
    }

    /**
     * Same table, but a bare PairScorer (no batch capability) — the
     * degradation-lane twin used by the cross-lane agreement pin.
     *
     * @param array<string, float> $table
     */
    private function fakeTableClient(array $table): PairScorer
    {
        return new class($table) implements PairScorer {
            public int $scoreCalls = 0;
            public function __construct(private readonly array $table) {}
            public function score(Block $a, Block $b): ?array
            {
                $this->scoreCalls++;
                $sim = $this->table[$a->id . '|' . $b->id] ?? null;
                return $sim === null ? null : ['similarity' => $sim, 'confidence' => 1.0];
            }
        };
    }

    /**
     * Shared Clusterer shape for the arms above: strict bag/tree gates so
     * no earlier tier can steal a pair, containment and IR off, ML
     * threshold 0.80. $mlBatchChunk is the engine-S05 test seam (the
     * production default mirrors the fork window).
     */
    private function makeClusterer(PairScorer $client, int $mlBatchChunk = Clusterer::DEFAULT_ML_BATCH_CHUNK): Clusterer
    {
        return new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.99,
            treeThreshold: 0.99,
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            irScoring: false,
            mlPairClient: $client,
            mlPairThreshold: 0.80,
            mlBatchChunk: $mlBatchChunk,
        );
    }

    /**
     * Three distinct-shape blocks sharing a common n-gram spine: every
     * pair is a candidate (shared grams), every pair misses the 0.99 bag
     * gate, and exact-hash collapse is impossible — so all three pairs
     * fall through to the ML arm. Builder sanity asserts the lane the
     * corpus is supposed to exercise.
     *
     * @return array{0: Block, 1: Block, 2: Block}
     */
    private function fallthroughCorpus(): array
    {
        $codes = [
            'M1' => '<?php function m1($p) { $q = trim($p); $x = strlen($q); return $x + 1; }',
            'M2' => '<?php function m2($p) { $q = trim($p); for ($i = 0; $i < 2; $i++) { $q .= $i; } return strlen($q); }',
            'M3' => '<?php function m3($p) { $q = trim($p); if ($q === "") { $q = "z"; } return strncmp($q, "a", 1); }',
        ];
        $blocks = [];
        foreach ($codes as $id => $code) {
            $stmts = (new AstParser())->parseCode($code);
            $this->assertNotNull($stmts);
            $block = (new BlockExtractor(minSize: 1, maxSize: 100000))->extract('test.php', $stmts)[0];
            (new Normalizer(mode: 'aggressive'))->normalize($block);
            $block->structuralHash = (new SubtreeHasher())->hash($block->canonical);
            $block->ngramBag = (new NgramFingerprint(3))->fingerprint($block->canonical);
            $block->id = $id;
            $blocks[] = $block;
        }
        $jaccard = new JaccardSimilarity();
        foreach ([[0, 1], [0, 2], [1, 2]] as [$i, $j]) {
            $this->assertNotSame($blocks[$i]->structuralHash, $blocks[$j]->structuralHash,
                "builder sanity: pair $i/$j must not collapse to one structural hash");
            $jac = $jaccard->similarity($blocks[$i]->ngramBag, $blocks[$j]->ngramBag);
            $this->assertGreaterThan(0.0, $jac,
                "builder sanity: pair $i/$j must share grams (candidate generation reaches the ML arm)");
            $this->assertLessThan(0.99, $jac,
                "builder sanity: pair $i/$j must miss the bag gate (no jaccard-tier edge)");
        }
        return [$blocks[0], $blocks[1], $blocks[2]];
    }
}
