<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\IndexStore;
use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Util\LineRange;

/**
 * shell-S12 (php-dup-finder-shell-012): the class-header byte gate on
 * the disk-cache load paths.
 *
 * shell-S11 shipped the gate on the WIRE (WorkerPool::decodeFrame): a
 * single C-speed preg pass over the frame's bytes names the first class
 * header the allow-list cannot vouch for, and a payload it clears
 * PROVABLY cannot decode a __PHP_Incomplete_Class — every incomplete
 * originates from exactly one O:/C:/E: header in the stream. The graph
 * walk it gates was measured at 2.13x the cost of the decode
 * (447 ms scan vs 210 ms decode, shell-011 evidence) — a full cost the
 * two framed stores still paid on EVERY warm load.
 *
 * These pins lock the store-side envelope:
 *  - clean payload  → gate fires, walk count ZERO, bytes still serve;
 *  - poisoned graph → gate fires, the WALK still owns the refusal
 *    (acceptance: "still refuses via the walk" — the gate never mints
 *    a refusal verdict by itself, any doubt routes to the graph);
 *  - lookalike bait → gate flags (the regex reads string bodies), the
 *    walk clears, the honest blob serves — refusal would void warm
 *    caches (the same parity arm shell-S11 pinned for frames);
 *  - scalar-shape refusals (repro A family) need no walk at all and
 *    keep their byte-for-byte grammar with the walk skipped.
 *
 * Counting seam: SerializedClassAllowList::seamCounters() (the
 * Ranker/output-S14 pure-observability idiom). The stores' single
 * graph-walk call site is the compat entry IndexStore::findIncomplete-
 * Class, which delegates to the counted home, so both stores census
 * through one counter. Reset-and-read around one operation gives the
 * exact per-load counts; no other suite runs concurrently in-process.
 */
final class CacheLoadGateTest extends TestCase
{
    /** Mirrors IndexStore's private const (per the IndexStoreTest pattern). */
    private const IDX_VERSION = 'parser-v7-per-file-frames-framing-nul';

    /** Mirrors ClusterCache's private const. */
    private const CC_VERSION = 'cluster-cache-v7-lean-rows-lineage-framing-nul';

    /** output-S08 mintable id shape (the ClusterCacheTest LIVE_ID form). */
    private const LIVE_ID = 'F0123456789abcdef';

    private string $cacheDir;
    private string $sourceFile;

    protected function setUp(): void
    {
        $this->cacheDir   = sys_get_temp_dir() . '/phpdup-s12-store-' . uniqid();
        $this->sourceFile = sys_get_temp_dir() . '/phpdup-s12-src-' . uniqid() . '.php';
        file_put_contents($this->sourceFile, '<?php class A { public function f($x) { if ($x > 10) { return "a"; } return "b"; } }');
        mkdir($this->cacheDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->sourceFile);
        $this->purgeDir($this->cacheDir);
    }

    private function purgeDir(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------------
    // IndexStore
    // ------------------------------------------------------------------

    public function testIndexStoreCleanLoadSkipsGraphWalkAndStillHits(): void
    {
        $blocks = $this->extract($this->sourceFile);
        $this->assertNotEmpty($blocks);

        $store = new IndexStore($this->cacheDir, 'cfg-key-1');
        $store->save($this->sourceFile, $blocks);

        SerializedClassAllowList::resetSeamCounters();
        $loaded = $store->load($this->sourceFile);
        $counters = SerializedClassAllowList::seamCounters();

        $this->assertNotNull($loaded, 'the honest snapshot must keep hitting');
        $this->assertCount(count($blocks), $loaded);
        $this->assertSame($blocks[0]->structuralHash, $loaded[0]->structuralHash,
            'save/load round-trip unchanged for valid blobs');

        // The acceptance: exactly one gate pass over the raw bytes, and
        // ZERO invocations of the full-graph walk for a payload the gate
        // can prove clean.
        $this->assertSame(1, $counters['headerGate'],
            'the class-header gate must run once per cache-payload load');
        $this->assertSame(0, $counters['graphWalk'],
            'a gate-cleared payload must skip findIncompleteClass entirely');
    }

    public function testIndexStorePoisonedGraphStillRefusesViaTheWalk(): void
    {
        // The finding's shell-031 repro-B shape (mirrors the existing
        // IndexStoreTest pin): a valid header, real Blocks, one stdClass
        // smuggled into a public array field. The gate flags the spelled
        // header, the WALK renders the verdict — refusal grammar
        // byte-identical to the pre-S12 path.
        $blocks = $this->extract($this->sourceFile);
        $this->assertNotEmpty($blocks);
        $blocks[0]->ngramBag = ['deep' => [new \stdClass()]];

        $this->forgeIndexBlob($this->indexLiveMeta(), serialize(['blocks' => $blocks]));

        $store = new IndexStore($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $counters = [];
        try {
            $served = $store->load($this->sourceFile);
            $this->fail('nested smuggled class must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
        } catch (\RuntimeException $e) {
            $counters = SerializedClassAllowList::seamCounters();
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt block-index cache entry .*hides inside the decoded graph/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('stdClass', $e->getMessage());
        } finally {
            $this->assertNotEmpty($counters, 'the refusal must have passed both screens');
            $this->assertSame(1, $counters['headerGate'], 'the gate flags the spelled stdClass header');
            $this->assertSame(1, $counters['graphWalk'],
                'the walk — not the gate — owns the poison verdict (refusal still comes via the graph screen)');
        }
    }

    public function testIndexStoreScalarShapeRefusalNeedsNoWalk(): void
    {
        // Repro-A family: the payload spells zero class headers, so the
        // gate CLEARS it and the walk never runs — yet the element-shape
        // refusal must still fire with its exact grammar. This pins that
        // skipping the walk skips nothing but the walk: the section and
        // instanceof guards are unordered against it and stay live.
        $this->forgeIndexBlob($this->indexLiveMeta(), serialize(['blocks' => ['not-a-block', 42]]));

        $store = new IndexStore($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $counters = [];
        try {
            $store->load($this->sourceFile);
            $this->fail('proven contract violation must refuse');
        } catch (\RuntimeException $e) {
            $counters = SerializedClassAllowList::seamCounters();
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt block-index cache entry .*block #0 is string, not a Block snapshot/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('--no-cache', $e->getMessage(), 'the remedy grammar is untouched');
        } finally {
            $this->assertSame(1, $counters['headerGate'] ?? -1);
            $this->assertSame(0, $counters['graphWalk'] ?? -1,
                'the scalar poison spells no header — the refusal belongs to the element loop, walk stays skipped');
        }
    }

    public function testIndexStoreLookalikeBaitRoutesThroughWalkAndServes(): void
    {
        // shell-011 parity, store edition: 'O:8:"stdClass"' spelled as
        // TEXT inside a string field trips the header regex (the gate
        // reads raw bytes, it does not frame strings), the walk then
        // clears the graph, and the honest snapshot must still serve.
        // A gate-side refusal here would brick every cache whose AST
        // carries serialized-lookalike comment text.
        $blocks = $this->extract($this->sourceFile);
        $this->assertNotEmpty($blocks);
        $blocks[0]->ngramBag = ['note' => 'O:8:"stdClass":0:{} lives only as text here'];

        $this->forgeIndexBlob($this->indexLiveMeta(), serialize(['blocks' => $blocks]));

        $store = new IndexStore($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $loaded = $store->load($this->sourceFile);
        $counters = SerializedClassAllowList::seamCounters();

        $this->assertNotNull($loaded, 'bait must not void an honest cache entry');
        $this->assertCount(count($blocks), $loaded);
        $this->assertSame(1, $counters['headerGate']);
        $this->assertSame(1, $counters['graphWalk'], 'the doubt arm routes to the authoritative walk');
    }

    // ------------------------------------------------------------------
    // ClusterCache
    // ------------------------------------------------------------------

    public function testClusterCacheCleanLoadSkipsGraphWalkAndStillHits(): void
    {
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);

        $cache = new ClusterCache($this->cacheDir, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        SerializedClassAllowList::resetSeamCounters();
        $loaded = $cache->load($blocks);
        $counters = SerializedClassAllowList::seamCounters();

        $this->assertNotNull($loaded, 'the honest cluster snapshot must keep hitting');
        $this->assertCount(1, $loaded);
        $this->assertSame(self::LIVE_ID, $loaded[0]->id, 'round-trip unchanged for valid blobs');

        $this->assertSame(1, $counters['headerGate'],
            'the class-header gate must run once per cache-payload load');
        $this->assertSame(0, $counters['graphWalk'],
            'a gate-cleared payload must skip findIncompleteClass entirely');
    }

    public function testClusterCachePoisonedGraphStillRefusesViaTheWalk(): void
    {
        // shell-031 repro B, cluster edition (mirrors the existing
        // ClusterCacheTest pin): stdClass one level deep in holes.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->holes = [new \stdClass()];

        $this->forgeClusterBlob($this->clusterLiveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $counters = [];
        try {
            $served = $cache->load($blocks);
            $this->fail('nested smuggled class must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
        } catch (\RuntimeException $e) {
            $counters = SerializedClassAllowList::seamCounters();
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt cluster cache entry .*hides inside the decoded graph/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('stdClass', $e->getMessage());
            $this->assertStringContainsString('delete the cache directory', $e->getMessage());
        } finally {
            $this->assertNotEmpty($counters, 'the refusal must have passed both screens');
            $this->assertSame(1, $counters['headerGate']);
            $this->assertSame(1, $counters['graphWalk'],
                'the walk — not the gate — owns the poison verdict');
        }
    }

    public function testClusterCacheStaleIdRefusalSurvivesWalkSkip(): void
    {
        // Gate-ordering vs output-S08: an unforgeable-id snapshot spells
        // only allow-listed headers (real Cluster/Block objects), so the
        // gate CLEARS it and the walk is skipped — the ID_SHAPE refusal
        // must still fire byte-for-byte. The bbd6bb9 pins' which-shape-
        // refuses-what grammar is untouched by the S12 ordering.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster('legacy-literal-id', $blocks, 1.0, true);

        $this->forgeClusterBlob($this->clusterLiveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $counters = [];
        try {
            $served = $cache->load($blocks);
            $this->fail('stale-shape id must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
        } catch (\RuntimeException $e) {
            $counters = SerializedClassAllowList::seamCounters();
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt cluster cache entry .*cluster #0 has an id "legacy-literal-id", which is not a content-derived finding id/',
                $e->getMessage(),
            );
        } finally {
            $this->assertSame(1, $counters['headerGate'] ?? -1);
            $this->assertSame(0, $counters['graphWalk'] ?? -1,
                'the id screen runs on graph facts, not class facts — walk skip must not skip it');
        }
    }

    public function testClusterCacheLookalikeBaitRoutesThroughWalkAndServes(): void
    {
        // sh-09 moved the bait's carrier twice over: the lean member payload
        // no longer carries ngramBags, and the rows themselves ride the
        // sidecar section — but a serialized-lookalike spelled inside a
        // plain row field is exactly the byte-gate tripwire that must
        // still route to the authoritative walk and serve. The bait rides
        // the row's 'kind' slot; the row resolves through the id lane
        // anyway, so the bait touches the gate verdict only.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->members = [];

        $this->forgeClusterBlob($this->clusterLiveMeta($blocks), serialize([
            'clusters'    => [$cluster],
            'member_rows' => [[
                [
                    'id'             => 'a',
                    'file'           => 'x.php',
                    'range'          => [1, 1],
                    'kind'           => 'O:8:"stdClass":0:{} lives only as text here',
                    'structuralHash' => 'h1',
                    'size'           => 0,
                ],
            ]],
        ]));

        $cache = new ClusterCache($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $loaded = $cache->load($blocks);
        $counters = SerializedClassAllowList::seamCounters();

        $this->assertNotNull($loaded, 'bait must not void an honest cache entry');
        $this->assertCount(1, $loaded);
        $this->assertSame(1, $counters['headerGate']);
        $this->assertSame(1, $counters['graphWalk'], 'the doubt arm routes to the authoritative walk');
    }

    public function testHeaderMissesNeverReachTheGateOrTheWalk(): void
    {
        // The S12 gate must sit BEHIND every header/framing gate: a
        // stale-parser_version blob with a poisoned payload misses with
        // zero screens run (the shell-S18 bounded-header law output-S08
        // kept as its gate-ordering proof fixture family).
        $meta = $this->indexLiveMeta();
        $meta['parser_version'] = 'parser-v0-ancient';
        $this->forgeIndexBlob($meta, serialize(['blocks' => [new \stdClass()]]));

        $store = new IndexStore($this->cacheDir, 'cfg-key-1');
        SerializedClassAllowList::resetSeamCounters();
        $this->assertNull($store->load($this->sourceFile));
        $this->assertSame(
            ['headerGate' => 0, 'graphWalk' => 0],
            SerializedClassAllowList::seamCounters(),
            'a header miss never opens the payload, so neither screen runs',
        );
    }

    // ------------------------------------------------------------------
    // fixtures (mirrors of the two store test files' helper shapes)
    // ------------------------------------------------------------------

    /** @return array<string,string> */
    private function indexLiveMeta(): array
    {
        return [
            'file_hash'      => (string) sha1_file($this->sourceFile),
            'parser_version' => self::IDX_VERSION,
            'config_key'     => 'cfg-key-1',
        ];
    }

    /** @param array<string,string> $meta */
    private function forgeIndexBlob(array $meta, string $payloadBytes): void
    {
        $lines = ['PHPDUP-IDX1'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        $path = $this->cacheDir . '/' . sha1($this->sourceFile) . '.idx';
        file_put_contents($path, implode("\n", $lines) . "\n\n" . strlen($payloadBytes) . ':' . $payloadBytes);
    }

    /** @param list<Block> $blocks @return array<string,string> */
    private function clusterLiveMeta(array $blocks): array
    {
        $tokens = [];
        foreach ($blocks as $b) {
            $tokens[] = $b->file . '|' . $b->structuralHash;
        }
        sort($tokens);
        return [
            'parser_version' => self::CC_VERSION,
            'config_key'     => 'cfg-key-1',
            'corpus_hash'    => sha1(implode("\n", $tokens)),
        ];
    }

    /** @param array<string,string> $meta */
    private function forgeClusterBlob(array $meta, string $payloadBytes): void
    {
        $lines = ['PHPDUP-CCACHE1'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        file_put_contents(
            $this->cacheDir . '/clusters.idx',
            implode("\n", $lines) . "\n\n" . strlen($payloadBytes) . ':' . $payloadBytes,
        );
    }

    private function mkblock(string $id, string $hash): Block
    {
        $stmts = (new AstParser())->parseCode('<?php $x;');
        $block = new Block(
            file: 'x.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: null,
            ast: $stmts[0],
        );
        $block->id = $id;
        $block->structuralHash = $hash;
        return $block;
    }

    /** @return list<Block> */
    private function extract(string $file): array
    {
        $stmts     = (new AstParser())->parseFile($file);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = $extractor->extract($file, $stmts);
        $normalizer = new Normalizer('aggressive');
        foreach ($blocks as $b) {
            $normalizer->normalize($b);
            $b->structuralHash = sha1(spl_object_hash($b->canonical));
        }
        return $blocks;
    }
}
