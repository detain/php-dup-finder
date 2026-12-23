<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\LineRange;

/**
 * ClusterCache round-trip and gate semantics.
 *
 * shell-S18 (finding shell-009) moved the meta check ahead of the
 * payload: parser_version / config_key / corpus_hash are validated from
 * a bounded plain-text header read, and the framed cluster set is
 * opened only when every gate passes. The "miss without deserializing"
 * tests hide a large, VALID serialized cluster list behind a mismatched
 * header and prove the ordering deterministically: the poison decodes
 * to a non-null list, so any load that reached the payload would return
 * it, flipping the assertNull. The load-timing ratio round 1 paired
 * with that arm flaked under suite-wide GC pressure and carried no
 * coverage the assertNull lacks; the decode-cost story is pinned at the
 * bench/report layer instead (the plan's report-only perf-probe
 * bullet), per review r1 F-2.
 */
final class ClusterCacheTest extends TestCase
{
    /** Current on-wire parser_version stamp (mirrors ClusterCache's private const). */
    private const LIVE_VERSION = 'cluster-cache-v7-lean-rows-lineage-framing-nul';

    /**
     * output-S08: the load boundary now admits only ids a live writer can
     * mint (F + 16 lowercase hex, or the documented bare-16-hex digest), so
     * every fixture that expects a round-trip HIT carries the real shape.
     * Save-only fixtures may keep legacy literals where the test never
     * reaches load().
     */
    private const LIVE_ID = 'F0123456789abcdef';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-cluster-cache-' . uniqid();
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->purgeDir($this->tmp);
    }

    private function purgeDir(string $dir): void
    {
        // once-S64: is_dir() follows symlinks — purging "through" a
        // scratch link would recurse into its target and leave the
        // link itself behind (rmdir refuses links), leaking the tree.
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

    public function testRoundTripReturnsEquivalentClusters(): void
    {
        $blocks = [$this->mkblock('a', 'h1'), $this->mkblock('b', 'h2')];
        $clusters = [new Cluster(self::LIVE_ID, $blocks, 1.0, true)];

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, $clusters);

        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertCount(1, $loaded);
        $this->assertSame(self::LIVE_ID, $loaded[0]->id);
    }

    public function testCorpusChangeInvalidatesCache(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);

        // Change one block's structuralHash.
        $blocks[0]->structuralHash = 'h1-modified';
        $this->assertNull($cache->load($blocks));
    }

    public function testConfigKeyChangeInvalidatesCache(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        (new ClusterCache($this->tmp, 'cfg-A'))->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);
        $this->assertNull((new ClusterCache($this->tmp, 'cfg-B'))->load($blocks));
    }

    public function testGeneralizedAstStrippedFromSerializedPayload(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        // The raw Cluster has generalizedAst possibly set; the cache
        // should never round-trip a heavy AST through serialize().
        $cache = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, [$cluster]);
        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertNull($loaded[0]->generalizedAst);
    }

    public function testEmptyCacheDirReturnsNull(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $cache = new ClusterCache($this->tmp, 'cfg');
        $this->assertNull($cache->load($blocks));
    }

    // ------------------------------------------------------------------
    // shell-S18: header-before-payload (finding shell-009)
    // ------------------------------------------------------------------

    public function testStaleParserVersionMissesWithoutDeserializingPayload(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $this->assertHeaderOnlyMiss($blocks, [
            'parser_version' => 'cluster-cache-v0-ancient',
            'config_key'     => 'cfg-key-1',
            'corpus_hash'    => $this->corpusHash($blocks),
        ]);
    }

    public function testFlippedConfigKeyMissesWithoutDeserializingPayload(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $this->assertHeaderOnlyMiss($blocks, [
            'parser_version' => self::LIVE_VERSION,
            'config_key'     => 'cfg-key-OTHER',
            'corpus_hash'    => $this->corpusHash($blocks),
        ]);
    }

    public function testCorpusHashMismatchMissesWithoutDeserializingPayload(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $this->assertHeaderOnlyMiss($blocks, [
            'parser_version' => self::LIVE_VERSION,
            'config_key'     => 'cfg-key-1',
            'corpus_hash'    => 'c' . str_repeat('0', 39),
        ]);
    }

    public function testMalformedHeadersDegradeToMissNotError(): void
    {
        $blocks   = [$this->mkblock('a', 'h1')];
        $small    = serialize(['clusters' => []]);   // payload never reached on these paths — keep it tiny
        $framed   = strlen($small) . ':' . $small;
        $goodHdr  = "PHPDUP-CCACHE1\nparser_version:" . self::LIVE_VERSION
            . "\nconfig_key:cfg-key-1\ncorpus_hash:" . $this->corpusHash($blocks) . "\n\n";

        $cases = [
            'truncated magic line only'  => 'PHPDUP-CCACHE1',
            // Unterminated, but with EVERY gate key live and the framed
            // payload riding on its own line after the last header line:
            // the unterminated branch is the branch that fires, and a
            // mutation removing it drops the case through to the payload
            // read (review r1 F-3 — the deliberately-absent corpus_hash
            // used to catch it first, masking the branch under test).
            'no header terminator'       => "PHPDUP-CCACHE1\nparser_version:" . self::LIVE_VERSION . "\nconfig_key:cfg-key-1\ncorpus_hash:" . $this->corpusHash($blocks) . "\n$framed",
            // Live gate keys around the colonless line: a skip-instead-of-
            // reject mutation decodes the payload and surfaces here, not
            // under a second gate.
            'malformed line (no colon)'  => "PHPDUP-CCACHE1\nparser_version:" . self::LIVE_VERSION . "\nconfig_key:cfg-key-1\ncorpus_hash:" . $this->corpusHash($blocks) . "\nbroken line\n\n$framed",
            'missing required keys'      => "PHPDUP-CCACHE1\njunk_value\n\n$framed",
            'header ok, empty framing'   => $goodHdr,
            'header ok, foreign framing' => $goodHdr . '999:short',
            'appended bytes after frame' => $goodHdr . $framed . 'GARBAGE',
        ];

        foreach ($cases as $label => $bytes) {
            $dir = $this->tmp . '/malformed';
            if (!is_dir($dir)) {
                mkdir($dir, 0o700, true);
            }
            file_put_contents($dir . '/clusters.idx', $bytes);

            $cache = new ClusterCache($dir, 'cfg-key-1');
            $this->assertNull($cache->load($blocks), "malformed cache [$label] must miss, not error");

            @unlink($dir . '/clusters.idx');
        }
        @rmdir($this->tmp . '/malformed');
    }

    public function testOldRawSerializeBlobMissesCleanlyThenSelfHeals(): void
    {
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);

        // Exact pre-S18 writer bytes: one raw serialize() of meta+clusters,
        // every field up to date — under the old loader this was a HIT.
        $legacy = serialize([
            'parser_version' => self::LIVE_VERSION,
            'config_key'     => 'cfg-key-1',
            'corpus_hash'    => $this->corpusHash($blocks),
            'clusters'       => [$cluster],
        ]);
        $this->assertStringStartsWith('a:', $legacy, 'precondition: old format is raw serialize');
        file_put_contents($this->tmp . '/clusters.idx', $legacy);

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $this->assertNull($cache->load($blocks),
            'shell-S18 acceptance: old-format blobs land on a clean one-time miss');

        // save() rewrites in the framed format; the very next load hits.
        $cache->save($blocks, [$cluster]);
        $this->assertStringStartsWith("PHPDUP-CCACHE1\n", (string) file_get_contents($this->tmp . '/clusters.idx'),
            'fresh snapshots must carry the framed-header magic');

        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($loaded, 'cache must self-heal: one miss, then hits again');
        $this->assertSame(self::LIVE_ID, $loaded[0]->id);
    }

    public function testFreshCacheDirAndBlobsArePrivate(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $deep   = $this->tmp . '/nested/deeper';

        $cache = new ClusterCache($deep, 'cfg');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);

        $this->assertDirectoryExists($deep);
        $this->assertSame('0700', substr(sprintf('%o', (int) fileperms($deep)), -4),
            'S23a coverage-gap seat: the cache dir must not be group-writable');
        $this->assertSame('0600', substr(sprintf('%o', (int) fileperms($deep . '/clusters.idx')), -4),
            'cache blobs carry only replayable derived data — owner-only, like AstCache payloads');
    }

    public function testEmptyClusterSetStillHitsAsArray(): void
    {
        // FingerprintModeAcceptanceTest relies on this posture at the
        // payload level: a saved empty set is a HIT returning [], not a
        // miss — the once-S64 "empty blob" line concerns raw garbage
        // files (which the magic check already refuses), not this.
        $blocks = [$this->mkblock('a', 'h1')];
        $cache  = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, []);

        $loaded = $cache->load($blocks);
        $this->assertIsArray($loaded);
        $this->assertCount(0, $loaded);
    }

    // ------------------------------------------------------------------
    // shell-S18 fix r1: header skip contract + serialize fail-open (F-4, F-5)
    // ------------------------------------------------------------------

    public function testUnknownHeaderKeyIsSkippedAndColonlessLineStillMisses(): void
    {
        // The unknown-key SKIP is shell-S30's forward-compat promise
        // ("extra key bytes ride the S18 header without breaking
        // readers"); the colon rule is its boundary. Round 1 measured a
        // skip-to-reject mutation leaving the whole filter green (F-4) —
        // this pins both halves in both directions.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cache   = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        $file  = $this->tmp . '/clusters.idx';
        $bytes = (string) file_get_contents($file);
        $sep   = strpos($bytes, "\n\n");
        $this->assertIsInt($sep, 'precondition: the saved header carries its terminator');

        file_put_contents($file, substr($bytes, 0, $sep) . "\nfuture_key:whatever" . substr($bytes, $sep));
        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded, 'an unknown header key must be skipped, not rejected');
        $this->assertSame(self::LIVE_ID, $loaded[0]->id);

        file_put_contents($file, substr($bytes, 0, $sep) . "\nno colon here" . substr($bytes, $sep));
        $this->assertNull($cache->load($blocks),
            'a colonless header line must still miss (skipping unknown KEYS is not skipping malformed LINES)');
    }

    public function testUnserializablePayloadFailsOpenWithoutWritingACacheFile(): void
    {
        // save()'s try/catch around serialize() is a fail-open arm: an
        // unserializable shape must cache NOTHING, throw nothing, and
        // leave the next lookup on a plain miss so the run re-clusters
        // (review r1 F-5 — nothing manufactured it before). A real
        // Cluster carrying a Closure in its untyped $holes array is the
        // shape that reaches the arm: the clone/strip loop copies the
        // slot happily, serialize() is what refuses it.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->holes = [function (): int { return 1; }];

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        $this->assertFileDoesNotExist($this->tmp . '/clusters.idx',
            'a failed serialize() must not leave a cache file behind');
        $this->assertNull($cache->load($blocks),
            'nothing was cached, so the lookup must miss');
    }

    // ------------------------------------------------------------------
    // shell-S19: recursive payload shape guards + LOCK_EX (finding shell-031)
    // ------------------------------------------------------------------

    public function testTamperedNestedStdClassIsRefused(): void
    {
        // The finding's repro B, verbatim: every header gate passes and
        // the list holds a real Cluster — the stdClass poison hides one
        // level deeper, in the holes array. Pre-S19 the flat screen
        // (payload values + one array level) let it through and the
        // corrupt cluster was served; the pipeline later paid an
        // exit-255 TypeError. The recursive walk now names the smuggled
        // class at the load boundary.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->holes = [new \stdClass()];

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $served = $cache->load($blocks);
            $this->fail('nested smuggled class must refuse; got ' . ($served === null ? 'a miss' : 'a served cluster list'));
        } catch (\TypeError $e) {
            $this->fail('refusal must be the exit-1 exception class, never the exit-255 TypeError shape: ' . $e->getMessage());
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt cluster cache entry .*hides inside the decoded graph/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('stdClass', $e->getMessage(), 'the refusal names the smuggled class');
            $this->assertStringContainsString('delete the cache directory', $e->getMessage(), 'the refusal must name the remedy that works on this path');
        }
    }

    public function testForeignClusterElementIsRefused(): void
    {
        // List-level shape is checked too — mirror of the block-store
        // repro A: real header, foreign elements.
        $blocks = [$this->mkblock('a', 'h1')];
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => ['not-a-cluster', 42]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $cache->load($blocks);
            $this->fail('foreign element must refuse');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/cluster #0 is string, not a Cluster snapshot/', $e->getMessage());
        }
    }

    public function testMissingClustersSectionIsRefused(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['written-by-something-else' => true]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $cache->load($blocks);
            $this->fail('payload without its section must refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('carries no "clusters" section', $e->getMessage());
        }
    }

    public function testHonestClusterGraphWalksCleanAndStillHits(): void
    {
        // Non-vacuity: a real Cluster (with a real Block member + AST)
        // must walk null and keep serving warm hits — the guards refuse
        // provable violations, never legitimate snapshots. The empty set
        // stays a HIT too (FingerprintMode posture pinned above).
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $this->assertNull(IndexStore::findIncompleteClass(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);
        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded, 'honest snapshots keep hitting after the guards landed');
        $this->assertSame(self::LIVE_ID, $loaded[0]->id);
    }

    public function testConcurrentSavePublishesWholeDespiteAHeldTargetLock(): void
    {
        // once-S108 SUPERSEDES the shell-031 save() answer, and this
        // pin reads the mutation both ways. The old writer was a direct
        // file_put_contents(LOCK_EX) on clusters.idx: it serialized
        // writers behind an flock on the target inode — the assertion
        // below used to demand that a child save STALLED while this
        // process held the lock. Under the tmp+rename+chmod home the
        // bytes land on a private temp and the publish is a rename,
        // which an inode lock cannot stall: the child now COMPLETES
        // inside the hold window (restore the old direct LOCK_EX write
        // and SAVED never arrives -> this leg reddens). The property
        // shell-031 actually cared about — no torn observation between
        // truncate and last byte — is now enforced structurally: a
        // reader either sees the whole previous file or the whole new
        // one, pinned by AtomicPublishWindowTest (corrupt-tail refusal
        // + temp-before-final legs) and CacheBlobTest's forked-reader
        // leg, not by writer serialization any more.
        $dir    = $this->tmp . '/lock';
        mkdir($dir, 0o700, true);
        $target = $dir . '/clusters.idx';

        $handle = fopen($target, 'c');
        $this->assertIsResource($handle);
        $this->assertTrue(flock($handle, LOCK_EX), 'test precondition: the hold lock is ours');

        $driver = $this->tmp . '/lock-child.php';
        file_put_contents($driver, sprintf(
            "<?php\nrequire %s;\n%s\n",
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            self::lockChildBody(),
        ));

        $proc = proc_open(
            [PHP_BINARY, $driver, $dir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tmp,
        );
        $this->assertIsResource($proc, 'proc_open refused the lock-child driver');
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buf      = '';
        $deadline = microtime(true) + 15.0;   // cold php + autoload + corpus build
        while (!str_contains($buf, 'SAVED')) {
            if (microtime(true) > $deadline) {
                $this->fail('lock child never published past the held lock: ' . $buf . "\n" . (string) stream_get_contents($pipes[2]));
            }
            $buf .= $this->pump($pipes[1], 1.0);
        }

        // The child published WHILE the hold was ours — and the hold is
        // demonstrably still held at that moment (LOCK_NB on our own fd
        // re-affirms it: rename does not ask the old inode's permission).
        $this->assertTrue(
            flock($handle, LOCK_EX | LOCK_NB),
            'the target lock was held for the child\'s entire publish window',
        );

        flock($handle, LOCK_UN);
        fclose($handle);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), 'the lock child must exit cleanly');

        // The rename did not lose the write — it replaced the entry
        // whole: the exact corpus the child saved replays for a fresh
        // reader, and no half state was ever the observable.
        $loaded = (new ClusterCache($dir, 'cfg-key-1'))->load($this->lockChildCorpusBlocks());
        $this->assertNotNull($loaded, 'a published save must leave a readable snapshot');
        $this->assertSame(self::LIVE_ID, $loaded[0]->id);
        foreach (scandir($dir) ?: [] as $name) {
            $this->assertFalse(str_ends_with($name, '.tmp'), 'the publish consumed its temp: ' . $name);
        }
    }

    public function testPoisonedClusterCacheRefusesAtTheCliWithExitOne(): void
    {
        // The finding's end-to-end complaint: a tampered clusters.idx
        // used to be SERVED (exit 0, corrupt output) and the crash came
        // later as a 255 TypeError. Now: honest warm run, surgery puts a
        // stdClass into the first cluster's holes keeping the header
        // bytes, rerun → clean exit-1 refusal; --no-cache unaffected.
        $base   = sys_get_temp_dir() . '/phpdup-s19-cc-cli-' . uniqid();
        $corpus = $base . '/src';
        $cache  = $base . '/cache';
        mkdir($corpus, 0o700, true);
        foreach (['a', 'b', 'c'] as $letter) {
            file_put_contents(
                $corpus . '/' . $letter . '.php',
                "<?php function f_{$letter}(\$xs) { \$t = 0; foreach (\$xs as \$x) { \$t += \$x; } if (\$t > 10) { \$t = max(\$t, 1); } else { \$t = min(\$t, 0); } return \$t; }",
            );
        }
        $cfg = $base . '/cfg.json';
        file_put_contents($cfg, (string) json_encode(['cache_dir' => $cache]));

        try {
            $warm = $this->runCli($cfg, $corpus);
            $this->assertSame(0, $warm['exit'], 'precondition: the honest warm run succeeds: ' . $warm['combined']);

            $snapshot = $cache . '/clusters.idx';
            $this->assertFileExists($snapshot, 'precondition: the warm run wrote the cluster snapshot');

            $bytes = (string) file_get_contents($snapshot);
            $sep   = strpos($bytes, "\n\n");
            $this->assertIsInt($sep, 'precondition: framed snapshot carries its terminator');
            $header = substr($bytes, 0, $sep + 2);
            $framed = substr($bytes, $sep + 2);
            $colon  = strpos($framed, ':');
            $this->assertIsInt($colon, 'precondition: framed payload carries its length prefix');
            $payload = unserialize(substr($framed, $colon + 1, (int) substr($framed, 0, $colon)));
            $this->assertIsArray($payload);
            $this->assertNotEmpty($payload['clusters'] ?? [], 'precondition: the warm corpus produced clusters to poison');

            $payload['clusters'][0]->holes = [new \stdClass()];
            $poison = serialize($payload);
            file_put_contents($snapshot, $header . strlen($poison) . ':' . $poison);

            $rerun = $this->runCli($cfg, $corpus);
            $this->assertSame(1, $rerun['exit'], 'refusal must be exit 1, got ' . $rerun['exit'] . "\n" . $rerun['combined']);
            $this->assertMatchesRegularExpression('/phpdup: refusing corrupt cluster cache entry/', $rerun['err']);
            $this->assertStringNotContainsString('TypeError', $rerun['combined']);
            $this->assertStringNotContainsString('Fatal error', $rerun['combined']);

            // Characterization pins (disclosed by shell-S19): the cluster
            // snapshot does NOT honor --no-cache today — the flag's
            // useCache term never reaches ClusterStage's cache gate, a
            // pre-existing wiring gap outside this step's file locks
            // (ClusterStage.php). The refusal therefore still fires; the
            // remedy the message names (delete the cache directory) is
            // what restores service. Once --no-cache is wired through,
            // the first arm here flips to 0 and should be re-pinned.
            $flagStillRefuses = $this->runCli($cfg, $corpus, extra: ['--no-cache']);
            $this->assertSame(1, $flagStillRefuses['exit'], '--no-cache does not bypass the cluster snapshot (gap pinned above)');

            foreach (glob($cache . '/*') ?: [] as $f) {
                @unlink($f);
            }
            $rebuilt = $this->runCli($cfg, $corpus);
            $this->assertSame(0, $rebuilt['exit'], 'deleting the cache directory rebuilds cleanly: ' . $rebuilt['combined']);
        } finally {
            $this->purgeDir($base);
        }
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** @return array<string,string> gate-clearing meta for the given corpus */
    private function liveMeta(array $blocks): array
    {
        return [
            'parser_version' => self::LIVE_VERSION,
            'config_key'     => 'cfg-key-1',
            'corpus_hash'    => $this->corpusHash($blocks),
        ];
    }

    /** Write a framed clusters.idx keeping the given meta verbatim. */
    private function forgeClusterBlob(array $meta, string $payloadBytes): void
    {
        $lines = ['PHPDUP-CCACHE1'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        file_put_contents(
            $this->tmp . '/clusters.idx',
            implode("\n", $lines) . "\n\n" . strlen($payloadBytes) . ':' . $payloadBytes,
        );
    }

    /**
     * One pump slice: wait up to $slice seconds for readable bytes,
     * non-blocking read otherwise.
     * @param resource $stream
     */
    private function pump($stream, float $slice): string
    {
        $read = [$stream];
        $w = $e = null;
        $sec  = (int) $slice;
        $usec = (int) round(($slice - $sec) * 1_000_000);
        if (stream_select($read, $w, $e, $sec, $usec) < 1) return '';
        $chunk = fread($stream, 65536);
        return $chunk === false ? '' : $chunk;
    }

    /** Top-level driver code for the LOCK_EX contention child. */
    private static function lockChildBody(): string
    {
        return <<<'PHP'
$dir = $argv[1];
$stmts = (new Phpdup\Parsing\AstParser())->parseCode('<?php $x;');
$block = new Phpdup\Extraction\Block(
    file: 'x.php',
    range: new Phpdup\Util\LineRange(1, 1),
    kind: 'method',
    namespace: null, class: null, name: null,
    ast: $stmts[0],
);
$block->id = 'a';
$block->structuralHash = 'h1';
$blocks = [$block];
$clusters = [new Phpdup\Clustering\Cluster('F0123456789abcdef', $blocks, 1.0, true)];
echo "READY\n";
(new Phpdup\Persistence\ClusterCache($dir, 'cfg-key-1'))->save($blocks, $clusters);
echo "SAVED\n";
PHP;
    }

    /** The child's exact corpus, built identically here for the post-race load. */
    private function lockChildCorpusBlocks(): array
    {
        return [$this->mkblock('a', 'h1')];
    }

    /**
     * @param list<string> $extra
     * @return array{exit:int, out:string, err:string, combined:string}
     */
    private function runCli(string $cfgPath, string $corpus, array $extra = []): array
    {
        $cmd = array_merge(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/phpdup', 'analyze', $corpus, '--workers=1', '--min-impact', '0', '-c', $cfgPath],
            $extra,
        );
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($corpus));
        $this->assertIsResource($proc, 'proc_open refused ' . implode(' ', $cmd));

        fclose($pipes[0]);   // </dev/null law: no interactive prompt can block the child
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out      = '';
        $err      = '';
        $deadline = microtime(true) + 30.0;
        $outOpen  = true;
        $errOpen  = true;
        while ($outOpen || $errOpen) {
            $read = array_values(array_filter([$outOpen ? $pipes[1] : null, $errOpen ? $pipes[2] : null]));
            $w = $e = null;
            if ($read !== [] && stream_select($read, $w, $e, 1) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($stream === $pipes[1]) {
                        $out .= $chunk === false ? '' : $chunk;
                    } else {
                        $err .= $chunk === false ? '' : $chunk;
                    }
                }
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                $this->fail('phpdup child timed out: ' . implode(' ', $cmd));
            }
            if (@feof($pipes[1])) $outOpen = false;
            if (@feof($pipes[2])) $errOpen = false;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'out' => $out, 'err' => $err, 'combined' => $out . $err];
    }

    /**
     * Forge a framed cache file behind a mismatched header and prove the
     * payload is never read: the cluster-set poison decodes to a
     * non-null list, so any load that reached it would return it instead
     * of missing (shell-009: the pre-S18 loader unserialized the whole
     * cluster set before consulting any key). Deterministic arms only —
     * the timing ratio review r1 F-2 retired.
     *
     * @param list<Block> $blocks
     * @param array<string,string> $meta
     */
    private function assertHeaderOnlyMiss(array $blocks, array $meta): void
    {
        $poison = self::poisonPayload();

        // Non-vacuity precondition: the poison must be exactly what the
        // loader refuses to touch — a VALID serialized cluster list.
        $decoded = @unserialize($poison);
        $this->assertIsArray($decoded, 'poison payload must be a valid serialized cluster list');

        $lines = ['PHPDUP-CCACHE1'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        file_put_contents(
            $this->tmp . '/clusters.idx',
            implode("\n", $lines) . "\n\n" . strlen($poison) . ':' . $poison,
        );

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $this->assertNull($cache->load($blocks),
            'the poison payload decodes to a NON-null cluster list — a returned value proves the loader read the payload');
    }

    /** Mirror of ClusterCache::hashCorpus (v4 token recipe: file|structuralHash). */
    /** @param list<Block> $blocks */
    private function corpusHash(array $blocks): string
    {
        $tokens = [];
        foreach ($blocks as $b) {
            $tokens[] = $b->file . '|' . $b->structuralHash;
        }
        sort($tokens);
        return sha1(implode("\n", $tokens));
    }

    /** A large, VALID serialized ['clusters'=>...] list: ~400k string entries. */
    private static function poisonPayload(): string
    {
        static $poison = null;
        if ($poison === null) {
            $poison = serialize(['clusters' => array_fill(0, 400_000, 'phpdup-shell-S18-poison')]);
        }
        return $poison;
    }

    private function mkblock(string $id, string $hash): Block
    {
        $stmts = (new \Phpdup\Parsing\AstParser())->parseCode('<?php $x;');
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

    // ------------------------------------------------------------------
    // once-S64 (php-dup-finder-once-073): content-free envelope posture
    // + the cache-family dir-trust census. IndexStore twins live in this
    // file because the plan names ClusterCacheTest as the step's test
    // venue; IndexStoreTest is under a relocation-only rider.
    // ------------------------------------------------------------------

    public function testBareEmptyArrayEnvelopeMissesInBothStoresAndSelfHeals(): void
    {
        // The acceptance line, at the envelope level: a payload of
        // serialize([]) passing EVERY header gate must MISS — not
        // serve (DATA-005's permanent-hit that hid the file forever
        // is the defect this kills), and — the once-S64 refinement of
        // shell-S19's grammar — not hold the run hostage either:
        // zero bytes carry zero poison, so refusal would be as wrong
        // as a hit. The slot recomputes and self-heals on next save.
        // Discrimination arm: a payload that DOES carry bytes yet
        // breaks the envelope contract stays a loud refusal.
        $blocks = [$this->mkblock('a', 'h1')];

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize([]));
        $this->assertNull($cache->load($blocks),
            'a content-free empty envelope must be an ordinary miss, never a hit, never a refusal');

        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);
        $healed = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($healed, 'the miss must self-heal: save rewrites the slot and it hits again');
        $this->assertSame(self::LIVE_ID, $healed[0]->id);

        // Discrimination: foreign bytes still refuse (the S19 pin for
        // this shape is testMissingClustersSectionIsRefused; the twin
        // is spelled here for the pair, kept as refusal proof).
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['written-by-something-else' => true]));
        try {
            (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
            $this->fail('an envelope carrying foreign content must refuse, not miss');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('carries no "clusters" section', $e->getMessage());
        }

        // IndexStore twin: same grammar at the block store.
        $src = $this->tmp . '/s64-empty-src.php';
        file_put_contents($src, '<?php function s64_empty($x) { return $x; }');
        $idxDir = $this->tmp . '/s64-empty-idx';
        $store = new IndexStore($idxDir, 's64-cfg');
        // sh-27 re-pin: the forged header carries the CURRENT parser epoch
        // (v6 would be version-gated to a miss before the content arms,
        // turning the refusal pin into a tautology on stale bytes).
        $header = "PHPDUP-IDX1\nfile_hash:" . sha1_file($src)
            . "\nparser_version:parser-v7-per-file-frames-framing-nul\nconfig_key:s64-cfg\n\n";
        $empty = serialize([]);
        file_put_contents($idxDir . '/' . sha1($src) . '.idx', $header . strlen($empty) . ':' . $empty);
        $this->assertNull($store->load($src),
            'the block store must miss a content-free empty envelope too (DATA-005 family)');

        $store->save($src, $blocks);
        $served = $store->load($src);
        $this->assertNotNull($served, 'index-store slot self-heals as well');
        $this->assertCount(1, $served);

        $foreign = serialize(['written-by-something-else' => true]);
        file_put_contents($idxDir . '/' . sha1($src) . '.idx', $header . strlen($foreign) . ':' . $foreign);
        try {
            $store->load($src);
            $this->fail('index store: foreign content must refuse, not miss');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('carries no "blocks" section', $e->getMessage());
        }
    }

    public function testFreshClusterCacheDirIsAbsolutePrivateEvenUnderHostileUmask(): void
    {
        // once-S64 mirrors the shell-S39 IndexStore posture: mkdir's
        // mode argument is a request the umask masks; the ctor's
        // post-mkdir chmod makes 0700 absolute. Acceptance spelling:
        // stat %a == 700 for a dir created under a hostile 0777.
        $base = $this->tmp . '/s64-fresh-base';
        mkdir($base, 0o755);
        $dir = $base . '/fresh';

        $previous = umask(0o777); // would mask a 0700 mkdir() request down to 0000
        try {
            $cache = new ClusterCache($dir, 'cfg');
            clearstatcache(true, $dir);
            self::assertDirectoryExists($dir);
            self::assertSame('0700', substr(sprintf('%o', (int) fileperms($dir)), -4),
                'once-S64: the cluster cache dir mode is absolute, not umask-relative');
            self::assertTrue($cache->isEnabled());
        } finally {
            umask($previous);
        }
    }

    public function testAdoptedClusterCacheDirsLoseForeignWriteAndSymlinksAreRefused(): void
    {
        // The adoption arms, mirrored from shell-S39's IndexStore
        // pins: the finding's concrete harm is a FORGEABLE dir feeding
        // replayed clusters, so write is the bit that must die —
        // reads are posture the operator chose. Symlinks refuse
        // outright (no chmod, no cache through a link we did not
        // create).
        $base = $this->tmp . '/s64-adopt-base';
        mkdir($base, 0o755);

        // 0775 — precisely what the pre-S39 creation request produced:
        // adopted, but tightened.
        $legacy = $base . '/legacy-0775';
        self::s64MkdirMode($legacy, 0o775);
        $legacyCache = new ClusterCache($legacy, 'k');
        clearstatcache(true, $legacy);
        self::assertSame('0755', substr(sprintf('%o', (int) fileperms($legacy)), -4),
            'a group-writable cluster cache dir must come out of the trust path write-clean');
        self::assertTrue($legacyCache->isEnabled(), 'tightening is an upgrade, not a cache death');

        // 0755 — not forgeable: the operator's mode stays untouched.
        $readShared = $base . '/read-shared-0755';
        self::s64MkdirMode($readShared, 0o755);
        self::assertTrue((new ClusterCache($readShared, 'k'))->isEnabled());
        clearstatcache(true, $readShared);
        self::assertSame('0755', substr(sprintf('%o', (int) fileperms($readShared)), -4));

        // symlink — refuse; the target is never touched through the link.
        $target = $base . '/symlink-target';
        self::s64MkdirMode($target, 0o775);
        $link = $base . '/symlinked';
        self::assertTrue(symlink($target, $link));
        self::assertFalse((new ClusterCache($link, 'k'))->isEnabled(),
            'a symlinked cluster cache dir is not a trust anchor');
        clearstatcache(true, $target);
        self::assertSame('0775', substr(sprintf('%o', (int) fileperms($target)), -4),
            'the constructor must not chmod through a symlink');
    }

    public function testDisabledStoresNeverWriteThroughSymlinkedDirs(): void
    {
        // The shell-S39 certification spelled for the WRITE side — the
        // hole ClusterCache kept until once-S64: save()'s blind
        // is_dir-check follows symlinks, so a refused path used to
        // still receive bytes through the link. A disabled store now
        // writes nothing at all, in either framed class.
        $base = $this->tmp . '/s64-writethrough-base';
        mkdir($base, 0o755);
        $blocks = [$this->mkblock('a', 'h1')];

        // ClusterCache arm.
        $ccTarget = $base . '/cc-target';
        self::s64MkdirMode($ccTarget, 0o755);
        $ccLink = $base . '/cc-link';
        self::assertTrue(symlink($ccTarget, $ccLink));
        $cc = new ClusterCache($ccLink, 'k');
        self::assertFalse($cc->isEnabled(), 'precondition: cluster store on a symlink is off');
        $cc->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);
        self::assertNull($cc->load($blocks));
        self::assertSame([], array_values(array_filter(
            scandir($ccTarget) ?: [],
            static fn (string $entry): bool => $entry !== '.' && $entry !== '..'
        )), 'a disabled ClusterCache must leave zero bytes behind the refused path');

        // IndexStore arm.
        $idxTarget = $base . '/idx-target';
        self::s64MkdirMode($idxTarget, 0o755);
        $idxLink = $base . '/idx-link';
        self::assertTrue(symlink($idxTarget, $idxLink));
        $src = $base . '/writethrough-src.php';
        file_put_contents($src, '<?php function s64_wt($x) { return $x; }');
        $idx = new IndexStore($idxLink, 'k');
        self::assertFalse($idx->isEnabled(), 'precondition: index store on a symlink is off');
        $idx->save($src, $blocks);
        self::assertNull($idx->load($src));
        self::assertSame([], array_values(array_filter(
            scandir($idxTarget) ?: [],
            static fn (string $entry): bool => $entry !== '.' && $entry !== '..'
        )), 'a disabled IndexStore must leave zero bytes behind the refused path');
    }

    public function testCacheFamilySharesOnePrivateDirCensus(): void
    {
        // Acceptance line "cache dirs 0700 census", spelled at the
        // family surface this step owns: both framed stores pointed at
        // ONE fresh shared dir under a hostile umask — the default
        // `.phpdup-cache` shape of a real run. The shared dir lands on
        // exactly 0700 (absolute, not umask-relative) and every blob
        // on exactly 0600 (post-write chmod, not 0666&~umask).
        $base = $this->tmp . '/s64-census-base';
        mkdir($base, 0o755);
        $shared = $base . '/phpdup-cache';

        $src = $base . '/census-src.php';
        file_put_contents($src, '<?php function s64_census($x) { return $x + 1; }');
        $blocks = [$this->mkblock('a', 'h1')];

        $previous = umask(0o777);
        try {
            $clusterCache = new ClusterCache($shared, 'cfg-key-1');
            $indexStore   = new IndexStore($shared, 'cfg-key-1');
            $clusterCache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);
            $indexStore->save($src, $blocks);
        } finally {
            umask($previous);
        }

        self::assertTrue($clusterCache->isEnabled());
        self::assertTrue($indexStore->isEnabled());

        clearstatcache(true, $shared);
        self::assertSame('0700', substr(sprintf('%o', (int) fileperms($shared)), -4),
            'the shared cache-family dir is 0700 even born under a hostile 0777 umask');

        $blobs = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($shared, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $entry) {
            /** @var \SplFileInfo $entry */
            self::assertTrue($entry->isFile(), 'census: the shared tree holds only the two blobs');
            $blobs[] = $entry->getPathname();
        }
        self::assertCount(2, $blobs, 'census non-vacuity: both stores wrote their blob');
        // Deterministic regardless of the sha1 file name: the cluster
        // snapshot is identified by name, the other by elimination.
        $byKind = array_values(array_filter(
            $blobs,
            static fn (string $b): bool => str_ends_with($b, '/clusters.idx')
        ));
        self::assertCount(1, $byKind, 'census: the cluster snapshot sits beside the per-file one');
        foreach ($blobs as $blob) {
            clearstatcache(true, $blob);
            self::assertSame('0600', substr(sprintf('%o', (int) fileperms($blob)), -4),
                "cache family blob {$blob} is exactly 0600 under a hostile-umask birth");
        }
    }

    /** umask(0) create, so the requested mode is the created mode verbatim. */
    private static function s64MkdirMode(string $dir, int $mode): void
    {
        $previous = umask(0);
        try {
            self::assertTrue(@mkdir($dir, $mode, true), "scratch dir {$dir} must exist for the adoption arms");
        } finally {
            umask($previous);
        }
    }

    // ------------------------------------------------------------------
    // output-S08 (php-dup-finder-output-012 / once-128): load-side
    // id-shape and tag-string guards — the enabling condition that lets
    // PlantumlReporter refuse instead of launder. Both arms speak the
    // established refusal grammar (shell-S19/once-S64): proven shape
    // contradictions refuse loudly, name the boundary, name the remedy.
    // ------------------------------------------------------------------

    public function testBareLegacyHexIdIsAdmitted(): void
    {
        // The plan's parenthetical made the bare 16-hex digest shape part
        // of the admitted set (it is a real content-derived recipe even
        // though the live mint uses the F-prefixed one). A round-trip
        // through the actual writer proves admission end-to-end.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster('a1b2c3d4e5f60718', $blocks, 1.0, true);

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded, 'the documented bare-digest id must never be refused');
        $this->assertSame('a1b2c3d4e5f60718', $loaded[0]->id);
    }

    public function testForgedClusterIdShapeIsRefused(): void
    {
        // 'Cbeef123' is the hand-written fixture shape the guard kills:
        // decodable, header-perfect, and no mint path can ever produce
        // it — the cache would launder a foreign finding id into
        // renderers that trust the boundary.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster('Cbeef123', $blocks, 1.0, true);

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $served = $cache->load($blocks);
            $this->fail('non-mintable id must refuse; got ' . ($served === null ? 'a miss' : 'a served cluster list'));
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt cluster cache entry .*cluster #0 has an id "Cbeef123", which is not a content-derived finding id/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('delete the cache directory', $e->getMessage());
        }
    }

    public function testForgedClusterIdWithControlBytesRefusesWithVisibleHex(): void
    {
        // SEC-05-class payload smuggled through the cache: the id IS the
        // preprocessor-injection string from the sink acceptance, yet the
        // load guard is shape-first, so it refuses on the mintable-id
        // rule — and the refusal text renders the control bytes as
        // printable hex, never raw, so the refusal itself cannot forge a
        // log line.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster("x\"\n!include /etc/passwd\n\"", $blocks, 1.0, true);

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $cache->load($blocks);
            $this->fail('control-byte id must refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('\\x0A', $e->getMessage(),
                'the refusal must render the newline as a printable hex stand-in');
            $this->assertStringNotContainsString("\n", $e->getMessage(),
                'no raw newline may leak into the refusal text');
        }
    }

    public function testGhostClusterWithoutIdIsRefused(): void
    {
        // unserialize() can hand back a Cluster whose only typed,
        // defaultless field never arrived — an isset-less bare read would
        // be an exit-255 Error. The isset() arm turns that state into
        // the same exit-1 refusal grammar.
        $blocks = [$this->mkblock('a', 'h1')];
        $ghost  = unserialize(
            'O:' . strlen(Cluster::class) . ':"' . Cluster::class . '":0:{}',
            ['allowed_classes' => [Cluster::class]],
        );
        $this->assertInstanceOf(Cluster::class, $ghost, 'fixture must decode to a real Cluster shell');

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$ghost]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $cache->load($blocks);
            $this->fail('uninitialized id must refuse');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/cluster #0 has an id absent entirely, which is not a content-derived finding id/',
                $e->getMessage(),
            );
        }
    }

    public function testNonStringPatternTagIsRefused(): void
    {
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->patternTags = [42];

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $cache->load($blocks);
            $this->fail('non-string tag must refuse');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/cluster #0 pattern tag #0 is int, not a plain string/',
                $e->getMessage(),
            );
        }
    }

    public function testPatternTagWithControlBytesIsRefusedNamingByte(): void
    {
        // The sink's own injection vector replayed through a cache blob:
        // a tag carrying a newline forges a `!include` statement line at
        // render time. Reject posture (loud refusal), bytes rendered
        // visibly.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->patternTags = ["sql\n!include /etc/passwd"];

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $cache->load($blocks);
            $this->fail('control-byte tag must refuse');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/pattern tag contains a newline \(0x0A\): sql\\\\x0A!include/',
                $e->getMessage(),
            );
            $this->assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testHonestSlugTagsRoundTripUnharmed(): void
    {
        // Negative control (the acceptance's explicit requirement):
        // recognizer vocabulary is plain slugs and the live sink mints F
        // + 16 hex — that traffic must sail through the new guards
        // untouched, tags byte-identical on replay.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->patternTags = ['sql-builder', 'db-op', 'controller-action'];

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertSame(self::LIVE_ID, $loaded[0]->id);
        $this->assertSame(['sql-builder', 'db-op', 'controller-action'], $loaded[0]->patternTags);
    }

    // ------------------------------------------------------------------
    // sh-09 (finding shell-009): members persist as LEAN REFERENCE ROWS
    // (id, file, range, kind, structuralHash, size, plus the v7 nullable
    // fold/name riders) — never whole Block objects. Load rehydrates
    // each row against the run's blocks (id
    // lane, then the nearest unconsumed same file|structuralHash block);
    // a row no live block answers is served as a stripped Block built
    // from the row's own fields — a lane corpus_hash proves
    // unreachable for honest snapshots. The v7 epoch routes old fat
    // caches onto the version-gate miss before any payload read.
    // ------------------------------------------------------------------

    public function testPayloadCarriesNoBlockOrNodeClassHeaders(): void
    {
        // The size finding, stated at the byte level: what the v5 writer
        // embedded (the Block class + every PhpParser node it hung off)
        // is simply absent from a v7 snapshot, while the row grammar is
        // visible on the wire.
        $blocks  = [$this->mkblock('a', 'h1'), $this->mkblock('b', 'h2')];
        $block   = $blocks[0];
        $block->canonical = $block->ast;
        $block->ngramBag  = ['deadbeef' => 3];

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);

        $bytes = (string) file_get_contents($this->tmp . '/clusters.idx');
        $this->assertStringNotContainsString('Phpdup\\Extraction\\Block', $bytes,
            'sh-09: whole Block rows must never ride the cluster payload again');
        $this->assertStringNotContainsString('PhpParser\\Node', $bytes,
            'sh-09: the members\' canonical/AST trees are exactly the fat the cure removes');
        $this->assertStringContainsString('structuralHash', $bytes, 'the lean row grammar IS on the wire');
        $this->assertStringContainsString('cfg-key-1', $bytes);
    }

    public function testReplayMembersRideStoredRowsWithLiveEnrichment(): void
    {
        // Round-trip identity, the [C-1]-honest form: a warm replay hands
        // back SNAPSHOT Blocks built from the stored rows — never this
        // run's live object in the live slot (a pre-sh-09 fat replay also
        // shipped stale hints, as copies; the BlockAstLoader sweep owns
        // re-anchoring, and snapping live positions at load would steal
        // its escalation claim book: pinned end-to-end by
        // BlockAstLoaderTest::testWarmTranspositionAtCliLevelStaysOnTruth).
        // Every consumer-read field still answers: the row carries name/
        // namespace/class, the live twin lends bags/shapes, and the run
        // stamps are ReportStage restamp territory (asserted below as
        // honestly absent, so nobody mistakes cache bytes for labels).
        $blocks = [$this->mkblock('a', 'h1'), $this->mkblock('b', 'h2')];
        $blocks[0]->size        = 12;
        $blocks[0]->namespace   = 'App\\Svc';
        $blocks[0]->class       = 'Notifier';
        $blocks[0]->name        = 'send';
        $blocks[0]->ngramBag    = ['cafe0000' => 1];
        $blocks[0]->canonical   = $blocks[0]->ast;
        $blocks[0]->shapeMethods = ['send' => ['a', 'b']];
        $blocks[0]->repo        = 'app';
        $blocks[0]->scope       = 'single';
        $blocks[0]->vendored    = true;

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);

        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($loaded);
        $m0 = $loaded[0]->members[0];
        $this->assertNotSame($blocks[0], $m0, 'the replay slot carries a snapshot, never the live object');
        $this->assertSame('a', $m0->id, 'stored hint identity');
        $this->assertSame('x.php', $m0->file);
        $this->assertSame('1-1', (string) $m0->range, 'the hint stays as stored — the loader re-anchors');
        $this->assertSame('method', $m0->kind);
        $this->assertSame('h1', $m0->structuralHash);
        $this->assertSame(12, $m0->size);
        $this->assertSame('App\\Svc', $m0->namespace, 'name slots ride the row');
        $this->assertSame('App\\Svc\\Notifier::send', $m0->qualifiedName());
        $this->assertSame(['cafe0000' => 1], $m0->ngramBag, 'the live twin lends the bags');
        $this->assertSame(['send' => ['a', 'b']], $m0->shapeMethods, '...and the shape fingerprints');
        $this->assertFalse($m0->isAstUnloaded(), 'the twin holds its pair — the snapshot rides the same references (pre-v6 embed posture)');
        $this->assertSame($blocks[0]->ast, $m0->ast, 'pair lending is reference-cheap — zero tree bytes on the wire');
        $this->assertSame($blocks[0]->canonical, $m0->canonical);
        $this->assertSame('', $m0->repo, 'run stamps are ReportStage restamp territory, not cache bytes');
        $this->assertFalse($m0->vendored);
        $m1 = $loaded[0]->members[1];
        $this->assertSame('b', $m1->id);
        $this->assertTrue($m1->isAstUnloaded(), 'a twin that holds no complete pair ships the snapshot unloaded — BlockAstLoader reload lane');
        $this->assertFalse(isset($m1->canonical), 'pair-or-nothing: the two slots move together');
    }

    public function testRenumberedRunLendsEnrichmentThroughTheContentLane(): void
    {
        // The renumbering hazard-4 pinned at the KEY level now also has a
        // SNAPSHOT answer: ids re-mint differently, the corpus_hash still
        // binds, every row keeps its own stored hint, and the bags/shapes
        // are lent by the file|structuralHash content-lane twin.
        $blocks = [$this->mkblock('a', 'h1'), $this->mkblock('b', 'h2')];
        $cache  = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);

        $renumbered = [$this->mkblock('z9', 'h1'), $this->mkblock('z8', 'h2')];
        $renumbered[0]->ngramBag = ['fresh1' => 2];
        $loaded = $cache->load($renumbered);
        $this->assertNotNull($loaded, 'corpus key ignores scan-index ids (unchanged v4 promise)');
        $this->assertCount(2, $loaded[0]->members);
        $this->assertSame('a', $loaded[0]->members[0]->id, 'the row names the replay identity');
        $this->assertNotSame($renumbered[0], $loaded[0]->members[0]);
        $this->assertSame(['fresh1' => 2], $loaded[0]->members[0]->ngramBag,
            'content-lane twin: same file+hash lends this run\'s bags');
        $this->assertNull($loaded[0]->members[1]->ngramBag, 'the second member answers from its own twin (bag-less both sides)');
    }

    public function testUnresolvableRowStillLoadsWholeFromItsOwnFields(): void
    {
        // The in-step fallback honesty: a well-shaped row no live twin
        // answers (only a blob contradicting its own corpus_hash can do
        // this — here an over-count of the shared file|hash token) loads
        // whole from its own fields, and even the RESOLVABLE rows ship as
        // stored-hint snapshots (the name/namespace/class slots the
        // forger left out honestly degrade to null here — the writer
        // always fills them).
        $a = $this->mkblock('a', 'h1');
        $b = $this->mkblock('b', 'h1');
        $b->range = new LineRange(2, 3);
        $blocks   = [$a, $b];

        $over = new Cluster(self::LIVE_ID, [$a, $b], 1.0, true);
        $over->members = [];
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize([
            'clusters'    => [$over],
            'member_rows' => [[
                ['id' => 'a', 'file' => 'x.php', 'range' => [1, 1], 'kind' => 'method', 'structuralHash' => 'h1', 'size' => 7],
                ['id' => 'b', 'file' => 'x.php', 'range' => [2, 3], 'kind' => 'method', 'structuralHash' => 'h1', 'size' => 9],
                ['id' => 'ghost', 'file' => 'x.php', 'range' => [5, 6], 'kind' => 'method', 'structuralHash' => 'h1', 'size' => 11],
            ]],
        ]));

        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($loaded);
        [$m0, $m1, $m2] = $loaded[0]->members;
        $this->assertSame('a', $m0->id, 'resolvable rows land as stored-hint snapshots');
        $this->assertNotSame($a, $m0, 'never the live object in the live slot ([C-1] hint discipline)');
        $this->assertSame('1-1', (string) $m0->range);
        $this->assertSame(7, $m0->size, 'the row size beats the live block size — stored facts win');
        $this->assertSame('b', $m1->id);
        $this->assertNotSame($b, $m1);
        $this->assertInstanceOf(Block::class, $m2);
        $this->assertNotSame($a, $m2, 'the surplus row is its own snapshot, never a double-claim');
        $this->assertSame('ghost', $m2->id);
        $this->assertSame('x.php', $m2->file);
        $this->assertSame('5-6', (string) $m2->range);
        $this->assertSame('method', $m2->kind);
        $this->assertSame('h1', $m2->structuralHash);
        $this->assertSame(11, $m2->size);
        $this->assertTrue($m2->isAstUnloaded(), 'the AST lane self-heals through BlockAstLoader');
        $this->assertFalse(isset($m2->canonical), 'the row vouches for no tree — canonical stays absent, the serialized-graph posture');
        $this->assertNull($m2->namespace);
        $this->assertNull($m2->name);
        $this->assertSame('<method>', $m2->qualifiedName(), 'a row\'s honesty: the bare kind, never an invented name');
    }

    public function testSameEpochFatMemberIsRefusedNotHalfLoaded(): void
    {
        // A whole Block inside the live slot of a CURRENT-version blob
        // (only a forgery can be there — the version gate routes honest
        // pre-bump files to a plain miss): the live-slot screen proves
        // the contradiction and refuses in the established exit-1
        // grammar, before the sidecar is even consulted.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $served = $cache->load($blocks);
            $this->fail('fat member must refuse; got ' . ($served === null ? 'a miss' : 'a served cluster list'));
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/cluster #0 embeds 1 member object in the live slot — whole Block rows never ride the v7 payload/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('delete the cache directory', $e->getMessage());
        }
    }

    public function testStaleV5FatSnapshotIsAMissAtTheGateNotADecode(): void
    {
        // The bump's whole point on a warm upgrade: the real pre-bump
        // bytes (v5 stamp, fat members) land on the documented
        // stale-cache path — a clean header-only miss, the payload never
        // opened. assertHeaderOnlyMiss hides its poison behind the SAME
        // discriminator, so the belt proves the gate, not the walker.
        $blocks = [$this->mkblock('a', 'h1')];
        $this->assertHeaderOnlyMiss($blocks, [
            'parser_version' => 'cluster-cache-v5-framing-nul',
            'config_key'     => 'cfg-key-1',
            'corpus_hash'    => $this->corpusHash($blocks),
        ]);

        // ...and the slot self-heals: the next save speaks v7 and hits.
        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);
        $this->assertNotNull($cache->load($blocks), 'one-time invalidation, then hits again');
    }

    public function testMemberRowShapeBreachesRefuse(): void
    {
        // The admit-screen roster: wrong-typed fields, missing fields and
        // broken ranges contradict the writer, so they refuse loudly —
        // never a degraded rehydrate, never a TypeError walkabout.
        $blocks = [$this->mkblock('a', 'h1')];
        $good   = ['id' => 'a', 'file' => 'x.php', 'range' => [1, 1], 'kind' => 'method', 'structuralHash' => 'h1', 'size' => 2];

        $cases = [
            'id not a string'      => [['id' => 42] + $good, '/"id" field is int, not a string/'],
            'size missing'         => [(function () use ($good) { unset($good['size']); return $good; })(), '/"size" field is null, not an int/'],
            'range reversed'       => [['range' => [5, 3]] + $good, '/not a \[start, end\] pair of ints \(start <= end\)/'],
            'range over-long'      => [['range' => [1, 2, 3]] + $good, '/not a \[start, end\] pair of ints \(start <= end\)/'],
            'range string'         => [['range' => '1-1'] + $good, '/not a \[start, end\] pair of ints \(start <= end\)/'],
            'member a bare string' => ['nope', '/cluster #0 member #0 is string, not a lean member row/'],
        ];

        foreach ($cases as $label => [$row, $regex]) {
            $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
            $cluster->members = [];
            $this->forgeClusterBlob($this->liveMeta($blocks), serialize([
                'clusters'    => [$cluster],
                'member_rows' => [[$row]],
            ]));
            try {
                $served = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
                $this->fail("[$label] shape breach must refuse; got " . ($served === null ? 'a miss' : 'a served list'));
            } catch (\RuntimeException $e) {
                $this->assertMatchesRegularExpression($regex, $e->getMessage(), "[$label] refusal grammar");
                $this->assertStringContainsString('delete the cache directory', $e->getMessage());
            }
        }
    }

    public function testMembersSectionOfAlienKindRefuses(): void
    {
        // Cluster-shaped but no members list at all (uninitialized
        // typed): the isset arm turns what used to be a load-time
        // surface into the same exit-1 refusal grammar.
        $blocks = [$this->mkblock('a', 'h1')];
        $ghost  = unserialize(sprintf(
            'O:%d:"%s":1:{s:2:"id";s:%d:"%s";}',
            strlen(Cluster::class),
            Cluster::class,
            strlen(self::LIVE_ID),
            self::LIVE_ID,
        ), ['allowed_classes' => [Cluster::class]]);
        $this->assertInstanceOf(Cluster::class, $ghost, 'fixture: valid id, members never arrived');

        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$ghost]]));
        try {
            $served = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
            $this->fail('members-less cluster must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/cluster #0 carries its members as nothing at all — this build writes an empty live slot and lean rows beside it/',
                $e->getMessage(),
            );
        }
    }

    public function testMissingMemberRowsSectionIsRefused(): void
    {
        // An empty live slot is the v7 posture — but only WITH its sidecar.
        // A blob that strips the section cannot rehydrate anybody, so it
        // refuses in the same grammar instead of serving hollow clusters.
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->members = [];
        $this->forgeClusterBlob($this->liveMeta($blocks), serialize(['clusters' => [$cluster]]));

        try {
            $served = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
            $this->fail('section-less payload must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/the payload carries no "member_rows" section/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('delete the cache directory', $e->getMessage());
        }
    }

    public function testShortMemberRowsSectionIsRefused(): void
    {
        // Writer invariant: one row list per cluster, positionally. A
        // section that runs out mid-payload contradicts it — the second
        // cluster refuses with the short-section reason, never half-
        // hydrates into a memberless cluster.
        $a = $this->mkblock('a', 'h1');
        $b = $this->mkblock('b', 'h2');
        $one = new Cluster(self::LIVE_ID, [$a], 1.0, true);
        $two = new Cluster('Fdeadbeefcafe0012', [$b], 1.0, true);
        $one->members = [];
        $two->members = [];
        $this->forgeClusterBlob($this->liveMeta([$a, $b]), serialize([
            'clusters'    => [$one, $two],
            'member_rows' => [[
                ['id' => 'a', 'file' => 'x.php', 'range' => [1, 1], 'kind' => 'method', 'structuralHash' => 'h1', 'size' => 3],
            ]],
        ]));

        try {
            $served = (new ClusterCache($this->tmp, 'cfg-key-1'))->load([$a, $b]);
            $this->fail('short row section must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/cluster #1 has no lean member-row list beside it \(the section is shorter than the cluster list\)/',
                $e->getMessage(),
            );
        }
    }

    public function testSizeBudgetOfTheLeanPayloadAgainstTheFatEmbed(): void
    {
        // The finding's economy, pinned at fixture scale: members
        // carrying canonical trees and 300-entry n-gram bags — the exact
        // payload the v5 writer embedded — cost the v7 snapshot only
        // their rows. An order of magnitude is the contracted floor;
        // the same bytes shipped fat serialize past it by a wide margin.
        $blocks = [];
        for ($i = 0; $i < 8; $i++) {
            $block = $this->mkblock('m' . $i, 'hash-' . $i);
            $bag   = [];
            for ($g = 0; $g < 300; $g++) {
                $bag[sha1('gram-' . $i . '-' . $g)] = $g;
            }
            $block->ngramBag  = $bag;
            $block->canonical = $block->ast;
            $block->size      = 64;
            $blocks[]         = $block;
        }
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);

        $cache = new ClusterCache($this->tmp, 'cfg');
        $cache->save($blocks, [$cluster]);
        $lean = (int) filesize($this->tmp . '/clusters.idx');
        $fat  = strlen(serialize(['clusters' => [$cluster]]));   // what the v5 writer framed

        $this->assertGreaterThan(0, $lean, 'non-vacuity: the snapshot exists');
        $this->assertLessThan(intdiv($fat, 10), $lean,
            sprintf('lean snapshot %d B must be under 1/10 of the fat embed %d B', $lean, $fat));

        // And the lean snapshot still serves the full round-trip.
        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertCount(8, $loaded[0]->members);
        $this->assertEquals(
            array_map(
                static fn (Block $b): array => [$b->id, $b->file, (string) $b->range, $b->kind, $b->structuralHash, $b->size],
                $blocks,
            ),
            array_map(
                static fn (Block $m): array => [$m->id, $m->file, (string) $m->range, $m->kind, $m->structuralHash, $m->size],
                $loaded[0]->members,
            ),
            'the budget win never cost the fields the wire stores',
        );
        $this->assertSame($blocks[0]->ngramBag, $loaded[0]->members[0]->ngramBag, 'the bags ride the twin lane');
    }

    // ------------------------------------------------------------------
    // sh-09 fix round 1: C1 (reference-graph law) + C2 (lineage slot).
    // ------------------------------------------------------------------

    public function testLineageRidesTheRowAndBackThroughEveryLane(): void
    {
        // C2 belt: BlockAstLoader::deriveHtmlScript re-derives an unloaded
        // html_script fold by matching (position, fragmentLineage, ns/class)
        // against the CURRENT bytes — v5 carried the lineage inside the
        // embedded copy, so a lean row that drops it makes the loader refuse
        // (reviewer round 1, Critical 2). The row therefore owns the slot.
        $blocks = [$this->mkblock('a', 'h1'), $this->mkblock('b', 'h2')];
        $blocks[0]->kind            = 'html_script';
        $blocks[0]->fragmentLineage = ['slice', 'stmt', 'markup', 'stmt', 'slice'];

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [new Cluster(self::LIVE_ID, $blocks, 1.0, true)]);

        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertSame(['slice', 'stmt', 'markup', 'stmt', 'slice'], $loaded[0]->members[0]->fragmentLineage,
            'the fold witness round-trips through the lean row');
        $this->assertSame([], $loaded[0]->members[1]->fragmentLineage, 'a lineage-free member stays free');

        // The fallback lane carries it too: a row no twin answers must still
        // vouch for its fold (the ghost arm of the over-count forgery).
        $a = $this->mkblock('a', 'h1');
        $ghostHost = new Cluster(self::LIVE_ID, [$a], 1.0, true);
        $ghostHost->members = [];
        $this->forgeClusterBlob($this->liveMeta([$a]), serialize([
            'clusters'    => [$ghostHost],
            'member_rows' => [[
                ['id' => 'ghost', 'file' => 'x.php', 'range' => [5, 6], 'kind' => 'html_script',
                    'structuralHash' => 'h1', 'size' => 11, 'lineage' => ['slice', 'ghost']],
            ]],
        ]));
        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load([$a]);
        $this->assertNotNull($loaded);
        $this->assertSame(['slice', 'ghost'], $loaded[0]->members[0]->fragmentLineage,
            'even an unanchored row re-serves its lineage — the loader asks the ROW, not the corpus');
    }

    public function testLineageGrammarRefusalsAndOptionalSlot(): void
    {
        // The lineage slot is grammar-checked like every other: a non-list
        // or a non-string entry is a format contradiction that refuses in the
        // established exit-1 shape. ABSENCE is not — the slot is optional in
        // the screen (a forged pre-v7 row stays admissible bytes; only the
        // version gate is allowed to route the v6 epoch, which it does
        // header-side in ClusterCacheVersionTest).
        $a = $this->mkblock('a', 'h1');
        $row = static fn (mixed $lineage): array => [
            'id' => 'a', 'file' => 'x.php', 'range' => [1, 1], 'kind' => 'method',
            'structuralHash' => 'h1', 'size' => 7, 'lineage' => $lineage,
        ];

        $cases = [
            'string not a list'  => [$row('nope'), '/"lineage" field is string, not a list of strings/'],
            'assoc not a list'   => [$row(['k' => 'slice']), '/"lineage" field is .*, not a list of strings/'],
            'entry not a string' => [$row([42]), '/"lineage" entry #0 is int, not a string/'],
            'late entry poisoned' => [$row(['slice', 3.5]), '/"lineage" entry #1 is float, not a string/'],
        ];
        foreach ($cases as $label => [$forged, $pattern]) {
            $cluster = new Cluster(self::LIVE_ID, [$a], 1.0, true);
            $cluster->members = [];
            $this->forgeClusterBlob($this->liveMeta([$a]), serialize([
                'clusters'    => [$cluster],
                'member_rows' => [[$forged]],
            ]));
            try {
                $served = (new ClusterCache($this->tmp, 'cfg-key-1'))->load([$a]);
                $this->fail($label . ': must refuse; got ' . ($served === null ? 'a miss' : 'a served list'));
            } catch (\RuntimeException $e) {
                $this->assertMatchesRegularExpression($pattern, $e->getMessage(), $label);
            }
        }

        // Absent slot: admissible, degrades to [] (the v6-row posture at the
        // live stamp is a forgery case, not a writer case — pinned here so
        // the SCREEN's optionality never silently hardens or loosens).
        $cluster = new Cluster(self::LIVE_ID, [$a], 1.0, true);
        $cluster->members = [];
        $bare = $row([]);
        unset($bare['lineage']);
        $this->forgeClusterBlob($this->liveMeta([$a]), serialize([
            'clusters'    => [$cluster],
            'member_rows' => [[$bare]],
        ]));
        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load([$a]);
        $this->assertNotNull($loaded, 'the lineage slot is optional in the row screen');
        $this->assertSame([], $loaded[0]->members[0]->fragmentLineage);
    }

    public function testSharedMemberIdsServeOneReplaySnapshotAcrossClusters(): void
    {
        // C1 belt (the reference-graph law): the Clusterer shares members
        // across clusters — the phase-1 exact-bucket re-add and the medoid
        // ball split list the same block under two clusters. v5's serialize
        // stored that block ONCE and its replay served one shared object,
        // which is what BlockAstLoader's engine-040 $seenMember ledger
        // (spl_object_id dedupe) balances against: per-row DISTINCT
        // re-materialization double-counts the class, the sweep degrades
        // the surplus (relocated-degrade notes) and clusters starve below
        // the floor (reviewer round 1, Critical 1: two clusters lost, 27
        // notes on the Reporting-corpus craft). Rows are canonical-id
        // REFERENCES, so equal ids must resolve to equal objects — one
        // snapshot per id, memoized across the whole load.
        $blocks  = [$this->mkblock('a', 'h1'), $this->mkblock('b', 'h2')];
        $cluster = new Cluster(self::LIVE_ID, [$blocks[0], $blocks[1]], 1.0, true);
        $second  = new Cluster('Fabcd0123456789ef', [$blocks[0]], 0.80, false);

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster, $second]);

        $loaded = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($loaded);
        $this->assertCount(2, $loaded);
        $this->assertSame(2, count($loaded[0]->members) + 0);
        $this->assertCount(1, $loaded[1]->members);
        $sharedA = $loaded[0]->members[0];
        $sharedB = $loaded[1]->members[0];
        $this->assertSame('a', $sharedA->id);
        $this->assertSame('a', $sharedB->id);
        $this->assertSame($sharedA, $sharedB,
            'the same canonical id answers with the SAME object across clusters (v5 serialize identity)');
        $this->assertNotSame($blocks[0], $sharedA, 'the shared object is still a snapshot, never the live block');

        // The memo is load-scoped, not process-sticky: a second fresh load
        // re-serves its own pair with the same internal identity.
        $again = (new ClusterCache($this->tmp, 'cfg-key-1'))->load($blocks);
        $this->assertNotNull($again);
        $this->assertSame($again[0]->members[0], $again[1]->members[0], 'determinism across loads');
        $this->assertNotSame($sharedA, $again[0]->members[0], 'no cross-load object leak');
    }
}
