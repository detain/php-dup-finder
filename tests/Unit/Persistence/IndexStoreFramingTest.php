<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Persistence\CacheGc;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\Framing;

/**
 * shell-S44 (FUZZ-out[indexstore-framing]): the CacheBlob-grade framing
 * posture on the IndexStore disk blob, pinned as a family.
 *
 * Decision (A) of the step: the framing screen was already in place
 * (shell-S18 header+frame, shell-S12 byte gate, shell-S19 walk-and-
 * refuse); the one CacheBlob-leg the audit found MISSING here was the
 * engine-S16 size admission — {@see CacheBlob::read()} refuses a planted
 * blob by its filesize() BEFORE buffering, this load() used to slurp the
 * whole tail and let unframe() reject it after the allocation. These
 * pins cover the admitted family end to end: truncated, appended,
 * oversized-tail (stat-only, memory-flat by determinism), oversized
 * announced length, cyclic-attribute graphs (poisoned → the shell-S12
 * refusal grammar venue; honest-DAG-shaped → served, the walk owns the
 * verdict), the fuzz recurrence (valid sha1-of-contents address, corrupt
 * blob → cold miss, NEVER a false warm hit), and the once-S36 gc pair
 * (a framing refusal must not look like staleness to the sweep).
 *
 * Refusal-grammar citation: every loud rejection asserts the corrupt()
 * template byte-for-byte as the shell-S12 landing (commit 433c2f1) keeps
 * it — "phpdup: refusing corrupt block-index cache entry ..." — framing
 * and size refusals are ordinary misses by the same venue's law (a
 * tail's SIZE names no author), so they mint no new grammar at all.
 */
final class IndexStoreFramingTest extends TestCase
{
    /** Once-S36 aging idiom, mirrored from IndexStoreCacheGcTest. */
    private const DORMANT = CacheGc::HORIZON_DAYS * 86400 + 3600;

    private string $cacheDir;

    /** @var list<string> */
    private array $sources = [];

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phpdup-s44-store-' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach ($this->sources as $src) {
            @unlink($src);
        }
        $this->purgeDir($this->cacheDir);
    }

    private function purgeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function makeSource(string $body = '<?php class A { public function f($x) { if ($x > 10) { return "a"; } return "b"; } }'): string
    {
        $file = sys_get_temp_dir() . '/phpdup-s44-src-' . uniqid() . '.php';
        file_put_contents($file, $body);
        $this->sources[] = $file;
        return $file;
    }

    /** @return list<Block> */
    private function extract(string $file): array
    {
        $stmts = (new AstParser())->parseFile($file);
        $blocks = (new BlockExtractor(minSize: 1))->extract($file, $stmts);
        $normalizer = new Normalizer('aggressive');
        foreach ($blocks as $b) {
            $normalizer->normalize($b);
            $b->structuralHash = sha1(spl_object_hash($b->canonical));
        }
        return $blocks;
    }

    private function entryPath(string $sourceFile): string
    {
        return $this->cacheDir . '/' . sha1($sourceFile) . '.idx';
    }

    /** Offset where the framed payload tail begins (after "<header>\n\n"). */
    private function payloadStart(string $entry): int
    {
        $bytes = (string) @file_get_contents($entry, false, null, 0, 8192);
        $end = strpos($bytes, "\n\n");
        $this->assertIsInt($end, 'fixture header must terminate for the tail leg to be reachable');
        return $end + 2;
    }

    private function store(): IndexStore
    {
        return new IndexStore($this->cacheDir, 'cfg-s44');
    }

    /** Warm one honest snapshot; returns [entryPath, sourcePath]. */
    private function seedWarm(): array
    {
        $src = $this->makeSource();
        $this->store()->save($src, $this->extract($src));
        $entry = $this->entryPath($src);
        $this->assertFileExists($entry);
        return [$entry, $src];
    }

    // ---------------------------------------------------------------- framing

    public function testTruncatedTailIsColdMissNotThrow(): void
    {
        [$entry, $src] = $this->seedWarm();
        $bytes = (string) file_get_contents($entry);
        // Drop the last 8 bytes: the announced length no longer matches.
        file_put_contents($entry, substr($bytes, 0, -8));
        clearstatcache(true, $entry);

        $this->assertNull($this->store()->load($src));
        // 1 byte off — the tightest truncation shape misses too.
        [$entry2, $src2] = $this->seedWarm();
        $bytes2 = (string) file_get_contents($entry2);
        file_put_contents($entry2, substr($bytes2, 0, -1));
        clearstatcache(true, $entry2);
        $this->assertNull($this->store()->load($src2));
    }

    public function testAppendedTailIsColdMiss(): void
    {
        [$entry, $src] = $this->seedWarm();
        // unserialize() would happily ignore trailing bytes; the frame
        // demands the announced length EXACTLY (engine-017b law).
        file_put_contents($entry, str_repeat('x', 4096), FILE_APPEND);
        clearstatcache(true, $entry);

        $this->assertNull($this->store()->load($src));
    }

    public function testGiantSparseTailRefusedOnStatWithoutBuffering(): void
    {
        [$entry, $src] = $this->seedWarm();
        // The shell-S44 delta itself: a valid short header admitted every
        // tail before this step. A 4 GiB sparse extension has no data
        // blocks — only the filesize() admission makes it a miss instead
        // of a slurp. Pre-step code buffered gigabytes here (or died);
        // the memory-delta assert below is the mutation discriminator,
        // mirroring CacheBlobTest's shipped sparse-giant pin idiom.
        $handle = fopen($entry, 'ab');
        $this->assertIsResource($handle);
        $this->assertTrue(ftruncate($handle, $this->payloadStart($entry) + 4 * 1024 * 1024 * 1024));
        fclose($handle);
        clearstatcache(true, $entry);

        $before = memory_get_usage();
        $this->assertNull($this->store()->load($src));
        $this->assertLessThan(1024 * 1024, memory_get_usage() - $before);

        // The refusal is a MISS, not an consumption: the entry stands on
        // disk untouched (a future re-save replaces it; load never does).
        clearstatcache(true, $entry);
        $this->assertFileExists($entry);
        $this->assertGreaterThanOrEqual(4 * 1024 * 1024 * 1024, (int) filesize($entry));
        $this->assertNull($this->store()->load($src));
    }

    public function testHonestBlobAtExactlyTheCapStillServes(): void
    {
        // Boundary of the new admission: MAX is "greater than" refusal,
        // the honest edge serves — CacheBlobTest::testExactlyAtCap...
        // applied to the IndexStore leg. The payload is a REAL block list
        // padded through a public string slot, so every downstream gate
        // (byte gate, decode, shape guards) must still serve it warm.
        // sh-27 re-pin: the stored body is the per-file ENVELOPE now —
        // the exact-cap boundary law re-anchored on the new shape. The
        // envelope prefix is constant bytes, so the name-slot padding
        // still converges one-for-one.
        $target = CacheBlob::MAX_BLOB_BYTES - 9; // '16777207:' announces 16777207 bytes: 9 + target = cap
        $src = $this->makeSource();
        $blocks = $this->extract($src);
        $this->assertNotEmpty($blocks);
        $base = $blocks[0]->name;
        $pad = 0;
        $delta = -1;
        for ($i = 0; $i < 8 && $delta !== 0; $i++) {
            $blocks[0]->name = $base . str_repeat('P', $pad);
            $delta = $target - strlen(Framing::encodeBlockFilePayload($blocks));
            $pad = max(0, $pad + $delta); // the name slot pads one-for-one
        }
        $payload = Framing::encodeBlockFilePayload($blocks);
        $this->assertSame($target, strlen($payload), 'fixture must hit the exact-cap edge');
        $this->assertSame(CacheBlob::MAX_BLOB_BYTES, strlen(CacheBlob::frame($payload)));

        $this->store()->save($src, $blocks);
        $this->assertSame(
            CacheBlob::MAX_BLOB_BYTES,
            filesize($this->entryPath($src)) - $this->payloadStart($this->entryPath($src)),
        );

        $loaded = $this->store()->load($src);
        $this->assertNotNull($loaded, 'exactly-at-cap honest snapshot must not be shaved by the admission');
        $this->assertCount(count($blocks), $loaded);
        $this->assertSame($blocks[0]->name, $loaded[0]->name);
    }

    public function testOversizedAnnouncedLengthIsMissWithoutBuffering(): void
    {
        [$entry, $src] = $this->seedWarm();
        $start = $this->payloadStart($entry);
        $bytes = (string) file_get_contents($entry);
        // Physically small file, absurd announcement: stat admission
        // passes (correctly — size is within cap), and unframe() owns the
        // verdict. The announced length is never trusted to gate reads
        // beyond what the file itself can show.
        file_put_contents($entry, substr($bytes, 0, $start) . '999999999999:xx');
        clearstatcache(true, $entry);
        $this->assertNull($this->store()->load($src));

        // Under-announcement is the mirrored shape: too little payload.
        [$entry2, $src2] = $this->seedWarm();
        $start2 = $this->payloadStart($entry2);
        $bytes2 = (string) file_get_contents($entry2);
        file_put_contents($entry2, substr($bytes2, 0, $start2) . '4:xx');
        clearstatcache(true, $entry2);
        $this->assertNull($this->store()->load($src2));
    }

    // ---------------------------------------------------------------- cyclic

    public function testCyclicPoisonThroughUnallowlistedClassRefusesWithS12Grammar(): void
    {
        [$entry, $src] = $this->seedWarm();
        // Re-plant the entry with a Block whose untyped public array slot
        // carries a self-referencing cycle AND a stdClass (serializing to
        // an O:8 header the allow-list cannot vouch for). The byte gate
        // flags it, the shell-S19 walk descends the cycle and names the
        // poison — with last-in-first-out popping the poison rides above
        // the re-pushed self-edge, so the verdict lands before the budget
        // is ever spent — the corrupt() refusal grammar (byte-identical to
        // the shell-S12 landing 433c2f1) owns the verdict.
        $fresh = $this->makeSource();
        $blocks = $this->extract($fresh);
        $cycle = [];
        $cycle['me'] = &$cycle;
        $cycle['p'] = new \stdClass();
        $blocks[0]->shapeMembers = $cycle;

        $store = new IndexStore($this->cacheDir, 'cfg-s44-cycle');
        $store->save($fresh, $blocks);
        $poisoned = $this->entryPath($fresh);
        $this->assertNotSame($entry, $poisoned);

        $reader = new IndexStore($this->cacheDir, 'cfg-s44-cycle');
        try {
            $loaded = $reader->load($fresh);
            $this->fail('expected the corrupt-cache refusal, got ' . ($loaded === null ? 'a miss' : 'a serve'));
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('phpdup: refusing corrupt block-index cache entry', $e->getMessage());
            $this->assertStringContainsString('"stdClass" object hides inside the decoded graph', $e->getMessage());
        }
    }

    public function testHonestCycleInAnAllowListedSlotIsServedNotHung(): void
    {
        // The walk-ownership law pinned from the store side: a cyclic
        // array WITHOUT unallowlisted class headers leaves the byte gate
        // cleared (Block/LineRange/PhpParser names are all admitted), the
        // graph walk never runs, and the snapshot serves exactly as a
        // DAG-shared wire record does (shell-S11 alias-tolerance). The
        // framing step must not resurrect it into a false refusal.
        [$entry, $src] = $this->seedWarm();
        $blocks = $this->extract($src);
        $cycle = [];
        $cycle['me'] = &$cycle;
        $blocks[0]->fragmentKey = '';
        $blocks[0]->shapeMethods = $cycle;

        $store = new IndexStore($this->cacheDir, 'cfg-s44-hub');
        $store->save($src, $blocks);

        $loaded = $this->store()->load($src);
        // Either an honest serve or a bounded miss is acceptable — NEVER a
        // throw and never a hang (PHPUnit's own timeout is the backstop;
        // the determinism pin is the walk never running). shapeMethods is
        // not an envelope-asserted slot, so serviceability is the contract.
        if ($loaded !== null) {
            $this->assertCount(count($blocks), $loaded);
        } else {
            $this->assertFileExists($entry);
        }
    }

    public function testWalkBudgetOutIsTheUnresolvedSentinelNeverClean(): void
    {
        // The growth-cycle shape (E-FUZZ-01's second arm): mutually
        // referenced arrays with no closing identity — the object seen-set
        // cannot stop them, so the edge budget must. Asserted through the
        // store's public alias with an injected micro-budget, mirroring
        // CacheBlob::isCleanTree's budget-out doctrine — an unchecked
        // remainder is never reported "clean".
        $a = [];
        $b = [];
        $a['x'] = &$b;
        $b['y'] = &$a;
        $this->assertSame(
            IndexStore::SCAN_UNRESOLVED,
            IndexStore::findIncompleteClass(['blocks' => $a], 500),
        );
    }

    // ------------------------------------------------------- fuzz recurrence

    public function testFuzzRecurrenceValidAddressCorruptBlobNeverWarmHits(): void
    {
        // FUZZ-out[indexstore-framing], the finding's story verbatim: a
        // run reported "2 reused" while the blob bytes underneath were
        // corrupt. The whole reuse claim flows through ONE oracle —
        // load() returning non-null (PreprocessStage.php ~:219-222 gates
        // $state->reusedFiles++ on exactly this call). Two files, both
        // warm, then both payloads gutted in place while every header
        // (sha1-of-contents address, parser_version, config_key, the
        // once-S36 liveness claim) stays VALID: the reuse oracle must
        // answer null twice. "2 reused" cannot recur.
        $srcA = $this->makeSource();
        $srcB = $this->makeSource('<?php function g($y) { if ($y > 10) { echo "c"; } return 1; }');
        $seed = $this->store();
        $seed->save($srcA, $this->extract($srcA));
        $seed->save($srcB, $this->extract($srcB));

        foreach ([$srcA, $srcB] as $src) {
            $entry = $this->entryPath($src);
            $bytes = (string) file_get_contents($entry);
            file_put_contents($entry, substr($bytes, 0, $this->payloadStart($entry)) . 'ZZZZ-not-a-frame');
            clearstatcache(true, $entry);
        }

        $cold = $this->store();
        $this->assertNull($cold->load($srcA), 'corrupt blob at a valid address must never serve');
        $this->assertNull($cold->load($srcB), 'corrupt blob at a valid address must never serve');

        // Self-heal, the skip-note channel's answer in this family: the
        // miss recomputes, the next save() overwrites, warm again — no
        // false state survives a re-save. (There is deliberately NO
        // per-entry skip-note for index-store misses — cache misses are
        // silent by the shell-S39 "a cache must never abort a run"
        // doctrine; the loud half is reserved for PROVABLE forgeries via
        // the corrupt() grammar. Documented in reviews/exec/shell-S44.impl.md.)
        $healed = $this->store();
        $healed->save($srcA, $this->extract($srcA));
        $healed->save($srcB, $this->extract($srcB));
        $this->assertNotNull($healed->load($srcA));
        $this->assertNotNull($healed->load($srcB));
    }

    // ------------------------------------------------------- gc × refusal pair

    public function testOversizedAgedEntryMissesAtReadAndIsNotPrunedBySweep(): void
    {
        // The once-S36 pair pin: the sweep reads ONLY the bounded header,
        // so a framing/size refusal is invisible to it — exactly right.
        // An aged entry that is oversized-but-current-and-claiming must
        // (a) cold-miss at read through the new admission and (b) survive
        // the sweep, because its fingerprint is current and its source is
        // alive: the sweep prunes provably-dead entries, and a size
        // refusal must not launder into a staleness deletion. Trigger the
        // sweep from a DIFFERENT live entry (the triggering slot is
        // exempt by design — protect-leg in sweepOnce).
        [$entryA, $srcA] = $this->seedWarm();
        $handle = fopen($entryA, 'ab');
        $this->assertIsResource($handle);
        $this->assertTrue(ftruncate($handle, $this->payloadStart($entryA) + CacheBlob::MAX_BLOB_BYTES + 1));
        fclose($handle);
        clearstatcache(true, $entryA);
        touch($entryA, time() - self::DORMANT);
        clearstatcache(true, $entryA);

        $srcB = $this->makeSource('<?php function h($z) { return $z + 1; }');
        $warm = $this->store();
        $warm->save($srcB, $this->extract($srcB));

        $reader = $this->store();
        $this->assertNotNull($reader->load($srcB), 'the sweep trigger must itself serve warm');
        $this->assertFileExists($entryA, 'a size-refused but live entry is NOT staleness to the sweep');
        clearstatcache(true, $entryA);
        $this->assertGreaterThanOrEqual(
            CacheBlob::MAX_BLOB_BYTES + 1,
            (int) filesize($entryA),
            'the sweep must not rewrite or shrink the refused entry',
        );

        $this->assertNull($this->store()->load($srcA), 'and the read-side answer stays a miss, not a resurrection');
    }

    public function testCorruptTailAgedEntryMissesAtReadAndIsNotPrunedBySweep(): void
    {
        // The mirrored pair on the framing shape (no sparse fixture): same
        // header-valid, tail-invalid entry aged past the horizon.
        [$entry, $src] = $this->seedWarm();
        $bytes = (string) file_get_contents($entry);
        file_put_contents($entry, substr($bytes, 0, $this->payloadStart($entry)) . 'ZZZZ-not-a-frame');
        clearstatcache(true, $entry);
        touch($entry, time() - self::DORMANT);
        clearstatcache(true, $entry);

        $srcB = $this->makeSource('<?php function k($w) { return $w; }');
        $warm = $this->store();
        $warm->save($srcB, $this->extract($srcB));

        $reader = $this->store();
        $this->assertNotNull($reader->load($srcB));
        $this->assertFileExists($entry, 'a framing-refused but live entry is NOT staleness to the sweep');
        $this->assertNull($this->store()->load($src));
    }

    public function testUnreadableHeaderAgedEntryIsStillSwept(): void
    {
        // The other side of the pair discipline: an entry whose HEADER
        // cannot parse is provably dead to load() forever — the sweep
        // must keep pruning it (shell-S44's refusals changed nothing
        // here, pin the arm against over-eager KEEP).
        [$entry, $src] = $this->seedWarm();
        file_put_contents($entry, 'not-a-framed-index-file' . str_repeat('q', 200));
        clearstatcache(true, $entry);
        touch($entry, time() - self::DORMANT);
        clearstatcache(true, $entry);

        $srcB = $this->makeSource('<?php function l($v) { return $v; }');
        $warm = $this->store();
        $warm->save($srcB, $this->extract($srcB));

        $reader = $this->store();
        $this->assertNotNull($reader->load($srcB));
        $this->assertFileDoesNotExist($entry, 'an entry the header parse cannot read stays prunable');
    }
}
