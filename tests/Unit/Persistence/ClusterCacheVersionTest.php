<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Util\LineRange;

/**
 * Cache version-gate semantics.
 *
 * cluster-cache-v2 (item 1.4, ruling §5b): pre-split v1 blobs store
 * single-linkage cluster sets with md5(root) ids and must never be
 * served by a split-aware run. cluster-cache-v3 (item 4.4, hazard-4):
 * v2's corpus hash baked the scan-index block id into every token, so
 * the tokens are now file|structuralHash only — v2 blobs must likewise
 * never be served. cluster-cache-v4 (phpver-fix): finding ids moved to
 * scan-root-relative member paths, so v3 blobs holding absolute-path-era
 * ids must never be served. cluster-cache-v5-framing-nul (output-S30,
 * review r1 M1): the pair mint changed Cluster::$pairs payload semantics,
 * so pre-mint v4 blobs replaying empty pairs under a total-adjacency 1.9
 * report must never be served. cluster-cache-v6-lean-rows-framing-nul
 * (sh-09, finding shell-009): members no longer serialize as whole
 * Block rows — the writer persists lean reference rows and the load
 * rehydrates them against the run's blocks, so pre-v6 fat-member blobs
 * must never be half-served. cluster-cache-v7-lean-rows-lineage-framing-nul
 * (sh-09 fix round 1): the rows gained the fragmentLineage slot (the
 * html_script fold's re-derivation key — a v6 row cannot answer it, so
 * v6-lean blobs would half-serve the mixed-language lane), so the v6
 * epoch joins the routed history; the version gate sends it onto the
 * documented stale-cache path before any payload byte is unserialized.
 * These tests exercise the version GATE itself — a
 * stale payload that matches the current config key and corpus hash
 * byte-for-byte must still be refused, and the same payload stamped
 * with the live version must load. A version constant with no gate
 * would fail the first assertion.
 *
 * shell-S18 (header-before-payload): the gate now reads the live
 * version stamp from the framed header's parser_version line. The
 * forge helper below emits the post-S18 on-wire shape. The pre-S18
 * raw-serialize envelope cannot carry any stamp this loader trusts — a
 * blob in the legacy format misses wholesale (one-time self-healing
 * invalidation), which the last test pins separately.
 */
final class ClusterCacheVersionTest extends TestCase
{
    /** Current on-wire parser_version stamp (mirrors ClusterCache's private const). */
    private const LIVE_VERSION = 'cluster-cache-v7-lean-rows-lineage-framing-nul';

    /**
     * The stamp the pre-sh-09 writer shipped — the fat-member epoch the
     * v6 bump routed onto the stale-cache path.
     */
    private const PRE_BUMP_VERSION = 'cluster-cache-v5-framing-nul';

    /**
     * The stamp the sh-09 v6 writer shipped — the lineage-less lean-row
     * epoch the v7 bump routes onto the same stale path (a v6 row can
     * never answer the html_script fold's re-derivation question, so
     * half-serving it would rebuild clusters the cold run reports).
     */
    private const PRE_FIX_VERSION = 'cluster-cache-v6-lean-rows-framing-nul';

    /**
     * output-S08: fixtures whose load() leg expects a HIT carry the mintable
     * F + 16-hex id shape (the boundary now refuses non-mintable ids).
     * Header-gate-miss fixtures keep legacy literals on purpose — their
     * payloads are never opened, so they also prove the gate ordering.
     */
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-cluster-cache-v-' . uniqid();
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->tmp) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($this->tmp . '/' . $entry);
        }
        @rmdir($this->tmp);
    }

    private function block(string $id, string $hash): Block
    {
        $b = new Block(
            file: 'cached.php',
            range: new LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: null,
            ast: new \PhpParser\Node\Stmt\Return_(new \PhpParser\Node\Scalar\String_($id)),
        );
        $b->id = $id;
        $b->structuralHash = $hash;
        return $b;
    }

    /**
     * Mirror of ClusterCache::hashCorpus (v3: structural member set, no
     * block ids) — the gate must be proven while corpus_hash and
     * config_key MATCH, isolating parser_version as the only discriminator.
     *
     * @param list<Block> $blocks
     */
    private function corpusHash(array $blocks): string
    {
        $tokens = [];
        foreach ($blocks as $b) {
            $tokens[] = $b->file . '|' . $b->structuralHash;
        }
        sort($tokens);
        return sha1(implode("\n", $tokens));
    }

    /**
     * Write the post-S18 on-wire shape: plain-text meta header lines,
     * blank-line terminator, then the length-framed cluster payload
     * (the same framing CacheBlob/AstCache use).
     *
     * @param list<Block>  $blocks
     * @param list<Cluster> $clusters
     * @param list<list<array<string,mixed>>>|null $memberRows  sidecar rows for a
     *        v6-shaped forge; null writes the bare pre-v6 envelope
     */
    private function forgePayload(string $parserVersion, string $configKey, array $blocks, array $clusters, ?array $memberRows = null): void
    {
        $envelope = ['clusters' => $clusters];
        if ($memberRows !== null) {
            $envelope['member_rows'] = $memberRows;
        }
        $payload = serialize($envelope);
        file_put_contents(
            $this->tmp . '/clusters.idx',
            "PHPDUP-CCACHE1\n"
            . 'parser_version:' . $parserVersion . "\n"
            . 'config_key:'     . $configKey      . "\n"
            . 'corpus_hash:'    . $this->corpusHash($blocks) . "\n"
            . "\n"
            . strlen($payload) . ':' . $payload,
        );
    }

    /**
     * Mirror of the writer's projection (ClusterCache::memberRow,
     * sh-09/sh-09-r1): every cluster ships an EMPTY live members slot
     * and its member facts as lean reference rows — including the v7
     * lineage slot — in the parallel "member_rows" section, so a
     * HIT-expecting forge speaks the current on-wire grammar. A fat
     * forge at the live stamp is a format contradiction — refused at
     * the live-slot screen, never served (pinned in ClusterCacheTest).
     *
     * @param list<Cluster> $clusters
     * @return array{0: list<Cluster>, 1: list<list<array<string,mixed>>>}
     */
    private function projectLean(array $clusters): array
    {
        $copies = [];
        $rows   = [];
        foreach ($clusters as $cluster) {
            $copy = clone $cluster;
            $list = [];
            foreach ($cluster->members as $m) {
                $list[] = [
                    'id'             => $m->id,
                    'file'           => $m->file,
                    'range'          => [$m->range->start, $m->range->end],
                    'kind'           => $m->kind,
                    'structuralHash' => $m->structuralHash,
                    'size'           => $m->size,
                    'name'           => $m->name,
                    'namespace'      => $m->namespace,
                    'class'          => $m->class,
                    'lineage'        => $m->fragmentLineage,
                ];
            }
            $copy->members = [];
            $copies[]      = $copy;
            $rows[]        = $list;
        }
        return [$copies, $rows];
    }

    public function testStaleV1PayloadIsRefusedByTheVersionGateAlone(): void
    {
        $blocks = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        $cluster = new Cluster('Cdeadbeef', $blocks, 0.80, false);

        // config_key + corpus_hash are byte-identical to what the live
        // cache will ask for; ONLY parser_version is pre-split v1.
        $this->forgePayload('cluster-cache-v1', 'cfg-current', $blocks, [$cluster]);

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $this->assertNull($cache->load($blocks),
            'a v1 (pre-split, md5-root-id) snapshot must never be served, even with matching keys');
    }

    public function testStaleV2PayloadIsRefusedByTheVersionGateAlone(): void
    {
        $blocks = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        $cluster = new Cluster('F0123456789abcdef', $blocks, 0.80, false);

        // Corpus hash computed with the LIVE v3 mirror; ONLY the version
        // stamp is stale. v2 tokens carried block ids — a v2-era writer and
        // a v3-era writer disagree on corpus_hash for any renumbered scan,
        // so v2 blobs are refused wholesale, not renegotiated.
        $this->forgePayload('cluster-cache-v2', 'cfg-current', $blocks, [$cluster]);

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $this->assertNull($cache->load($blocks),
            'a v2 (id-baked corpus hash) snapshot must never be served, even with matching keys');
    }

    public function testStaleV4PayloadIsRefusedByTheVersionGateAlone(): void
    {
        // output-S30 review r1 M1, pinned at the gate: an honest pre-mint
        // writer's snapshot (its exact cluster carries pairs = [], the
        // header otherwise byte-identical to what the live cache asks
        // for) must MISS wholesale after the v5 fold — replaying it would
        // serve pair-less clusters under a schema-1.9 report that
        // declares exact-hash rows TOTAL adjacency. This is the
        // self-invalidation the epoch bump buys; it is also what the
        // blob looks like immediately before the bump (non-vacuity: this
        // very forge loaded green while v4 was the live contract).
        $blocks = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        $cluster = new Cluster('F0123456789abcdef', $blocks, 1.0, true);

        $this->forgePayload('cluster-cache-v4', 'cfg-current', $blocks, [$cluster]);

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $this->assertNull($cache->load($blocks),
            'a v4 (pre-mint, empty-pairs) snapshot must never be served, even with matching keys');
    }

    public function testStaleV5FatMemberPayloadIsRefusedByTheVersionGateAlone(): void
    {
        // sh-09 epoch gate, pinned at the honest pre-bump bytes: a real
        // v5 snapshot (whole Block members, every other key live) must
        // MISS wholesale — parser_version is compared from the bounded
        // header read, so the fat payload the lean loader could not serve
        // is never unserialized at all. Non-vacuity: this exact shape
        // loaded green while v5 was the live contract; the same rows
        // projected lean load under the live stamp (next test).
        $blocks  = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        $cluster = new Cluster('F0123456789abcdef', $blocks, 1.0, true);

        $this->forgePayload(self::PRE_BUMP_VERSION, 'cfg-current', $blocks, [$cluster]);

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $this->assertNull($cache->load($blocks),
            'a v5 (fat whole-Block members) snapshot must never be served, even with matching keys');
    }

    public function testStaleV6LineageLessPayloadIsRefusedByTheVersionGateAlone(): void
    {
        // sh-09 fix round 1 epoch gate, pinned at the honest pre-fix
        // bytes: a real v6 snapshot (lean rows WITHOUT the lineage slot,
        // every other key live) must MISS wholesale. The v6 grammar is
        // otherwise still admittable — the lineage key is optional in
        // the row screen — so only the version stamp can route it, and
        // it must do so from the bounded header read, before any
        // payload byte is unserialized. Half-serving v6 would rebuild
        // html_script clusters the cold run reports (the fold's
        // (position, lineage) re-derivation can't answer from a
        // lineage-less row). Non-vacuity: this exact payload loaded
        // green while v6 was the live contract.
        $blocks               = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        [$copies, $rowLists] = $this->projectLean([new Cluster('F0123456789abcdef', $blocks, 0.90, false)]);
        foreach ($rowLists as $position => $list) {
            foreach ($list as $rowIndex => $row) {
                unset($row['lineage']); // the v6 writer never emitted the slot
                $rowLists[$position][$rowIndex] = $row;
            }
        }

        $this->forgePayload(self::PRE_FIX_VERSION, 'cfg-current', $blocks, $copies, $rowLists);

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $this->assertNull($cache->load($blocks),
            'a v6 (lineage-less lean rows) snapshot must never be served, even with matching keys');

        // ...and the slot self-heals: the next save speaks v7 and hits.
        $cache->save($blocks, [new Cluster('F0123456789abcdef', $blocks, 0.90, false)]);
        $this->assertNotNull($cache->load($blocks), 'one-time invalidation, then hits again');
    }

    public function testSamePayloadLoadsUnderCurrentVersion(): void
    {
        $blocks               = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        [$copies, $rowLists] = $this->projectLean([new Cluster('F0123456789abcdef', $blocks, 0.90, false)]);

        $this->forgePayload(self::LIVE_VERSION, 'cfg-current', $blocks, $copies, $rowLists);

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded, 'the only difference is the version stamp — v7-lean-rows-lineage-framing-nul is the live contract');
        $this->assertCount(1, $loaded);
        $this->assertSame('F0123456789abcdef', $loaded[0]->id);
    }

    /**
     * Hazard-4 at the cache boundary: the corpus key is the structural
     * member set. Renumbering block ids (a re-scan that finds files in a
     * different order) must NOT invalidate a v4 snapshot.
     */
    public function testBlockIdRenumberingDoesNotInvalidateCache(): void
    {
        $blocks = [$this->block('b001', 'h1'), $this->block('b002', 'h2')];
        $cache = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, [new Cluster('F0123456789abcdef', $blocks, 1.0, true)]);

        $renumbered = [$this->block('b900', 'h1'), $this->block('b901', 'h2')];
        $loaded = $cache->load($renumbered);

        $this->assertNotNull($loaded, 'corpus key must ignore scan-index block ids');
        $this->assertSame('F0123456789abcdef', $loaded[0]->id);
    }

    public function testSaveWritesTheBumpedVersionMarker(): void
    {
        $blocks = [$this->block('a', 'h1')];
        $cache = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, [new Cluster('C1', $blocks, 1.0, true)]);

        // shell-S18: the live version stamp rides the plain-text header,
        // readable without touching the framed payload at all.
        $prefix = (string) file_get_contents($this->tmp . '/clusters.idx', false, null, 0, 4096);
        $this->assertStringStartsWith("PHPDUP-CCACHE1\n", $prefix);
        $this->assertStringContainsString("parser_version:cluster-cache-v7-lean-rows-lineage-framing-nul\n", $prefix,
            'sh-09-r1 re-pin: fresh snapshots must carry the v7-lean-rows-lineage-framing-nul (reference-row members + lineage) marker');
    }

    public function testPreS18RawFormatBlobMissesWholesale(): void
    {
        $blocks = [$this->block('a', 'h1')];
        $cluster = new Cluster('F0123456789abcdef', $blocks, 1.0, true);

        // The exact pre-S18 envelope: raw serialize() of meta+clusters,
        // stamped with the LIVE version, keys matching. The format magic
        // refuses it before any of that is consulted — one-time
        // invalidation, then heal.
        file_put_contents(
            $this->tmp . '/clusters.idx',
            serialize([
                'parser_version' => self::LIVE_VERSION,
                'config_key'     => 'cfg-current',
                'corpus_hash'    => $this->corpusHash($blocks),
                'clusters'       => [$cluster],
            ]),
        );

        $cache = new ClusterCache($this->tmp, 'cfg-current');
        $this->assertNull($cache->load($blocks),
            'legacy raw-serialize blobs must clean-miss even when every field matches (no trusted meta to read)');

        $cache->save($blocks, [$cluster]);
        $loaded = (new ClusterCache($this->tmp, 'cfg-current'))->load($blocks);
        $this->assertNotNull($loaded, 'legacy miss must be one-time: the rewrite heals the snapshot');
        $this->assertSame('F0123456789abcdef', $loaded[0]->id);
    }

    public function testRoundTripPreservesMedoidIdAcrossTheCacheBoundary(): void
    {
        $blocks = [$this->block('a', 'h1'), $this->block('b', 'h2')];
        $cluster = new Cluster('F0123456789abcdef', $blocks, 0.93, false);
        $cluster->medoidId = 'a';

        $cache = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, [$cluster]);

        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertSame('a', $loaded[0]->medoidId,
            'the §5b medoid hub survives serialize()/unserialize() for downstream tightness consumers');
    }

    // ------------------------------------------------------------------
    // shell-S30 (finding shell-019): the five scoring-knob flips each
    // re-shape edge scores (buildClusterer + PairScoreWorker consume all
    // of them), so cacheConfigKey must bind them and the payload must
    // refuse across the flip — the fingerprintIdMode gate pattern, one
    // knob at a time.
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: \Phpdup\Cli\Config, 1: \Phpdup\Cli\Config}>
     */
    public static function scoringKnobFlipCases(): array
    {
        $base = new \Phpdup\Cli\Config(paths: ['/x'], exclude: []);
        return [
            'ted_weights' => [$base, new \Phpdup\Cli\Config(paths: ['/x'], exclude: [], tedWeights: 'semantic')],
            'scorer' => [$base, new \Phpdup\Cli\Config(paths: ['/x'], exclude: [], scorer: 'ir')],
            'ir_threshold' => [$base, new \Phpdup\Cli\Config(paths: ['/x'], exclude: [], irThreshold: 0.70)],
            // Canonical public literal (TEST-NET-3): the gate is
            // fail-closed on unresolvable names since engine-S19a, and
            // a literal keeps this provider hermetic (no DNS).
            'ml_pair_url' => [$base, new \Phpdup\Cli\Config(paths: ['/x'], exclude: [], mlPairUrl: 'https://203.0.113.7/api')],
            'ml_pair_threshold' => [$base, new \Phpdup\Cli\Config(paths: ['/x'], exclude: [], mlPairThreshold: 0.90)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scoringKnobFlipCases')]
    public function testScoringKnobFlipSeparatesConfigKeysAndRefusesCrossServe(
        \Phpdup\Cli\Config $default,
        \Phpdup\Cli\Config $flipped,
    ): void {
        $stage = new \Phpdup\Pipeline\Stages\ClusterStage(exactOnly: false);
        $keyOf = new \ReflectionMethod(\Phpdup\Pipeline\Stages\ClusterStage::class, 'cacheConfigKey');

        $keyDefault = $keyOf->invoke($stage, $default);
        $keyFlipped = $keyOf->invoke($stage, $flipped);

        $this->assertNotSame($keyDefault, $keyFlipped,
            'this knob moves edge scores — the cluster-cache key must bind it');
        $this->assertSame($keyDefault, $keyOf->invoke($stage, $default),
            'non-vacuity: the key must be a pure function of the config');

        // Payload level: a snapshot saved under the default key with a
        // matching corpus must MISS under the flipped key — and still hit
        // under its own key (so the refusal is about the knob alone).
        $blocks = [$this->block('a', 'h1')];
        $cluster = new Cluster('F0123456789abcdef', $blocks, 1.0, true);
        (new ClusterCache($this->tmp, $keyDefault))->save($blocks, [$cluster]);

        $this->assertNull((new ClusterCache($this->tmp, $keyFlipped))->load($blocks),
            'a snapshot from the other side of the knob flip must never be served');
        $served = (new ClusterCache($this->tmp, $keyDefault))->load($blocks);
        $this->assertNotNull($served, 'same-knob serve still works (non-vacuity)');
        $this->assertSame('F0123456789abcdef', $served[0]->id);
    }
}
