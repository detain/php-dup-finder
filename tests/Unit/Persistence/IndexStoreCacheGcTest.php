<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Persistence\CacheGc;
use Phpdup\Persistence\IndexStore;

/**
 * once-S36 (php-dup-finder-once-060): the per-file store's load-time
 * garbage collection. The finding's artifact was 11,043 `.idx`
 * snapshots and no eviction path at all — orphans of renames and
 * deletes the store would never look up again. These pins prove:
 *
 *  - the sweep prunes only provably-dead aged entries (orphan path,
 *    superseded fingerprint, corrupt header, claimless pre-S36 slot);
 *  - fingerprint-current entries with a live source survive however
 *    old they are — the conservative default;
 *  - the entry the triggering read is about to serve is exempt (a hit
 *    is never stolen by its own sweep);
 *  - a HIT renews the entry's mtime, so the horizon is a DORMANCY gate;
 *  - the sweep runs strictly after the directory-trust gate — a
 *    refused directory is never pruned;
 *  - growth stops being unbounded: repeated forge-and-load rounds keep
 *    the survivor set pinned to fresh ∩ current (the disable-prune
 *    mutation is red on this file by construction: it leaves the
 *    forged stale entries on disk).
 */
final class IndexStoreCacheGcTest extends TestCase
{
    /** Mirrors IndexStore's private const — the sweep's supersession arm depends on it. */
    private const LIVE_VERSION = 'parser-v7-per-file-frames-framing-nul';

    private const DORMANT = CacheGc::HORIZON_DAYS * 86400 + 3600;

    private string $cacheDir;

    /** @var list<string> */
    private array $sources = [];

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phpdup-s36-store-' . uniqid();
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
        $file = sys_get_temp_dir() . '/phpdup-s36-src-' . uniqid() . '.php';
        file_put_contents($file, $body);
        $this->sources[] = $file;
        return $file;
    }

    /** @return list<\Phpdup\Extraction\Block> */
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

    /** Save a real snapshot (fresh), then optionally dormancy-age it. */
    private function saveEntry(IndexStore $store, string $sourceFile, bool $aged = false): string
    {
        $store->save($sourceFile, $this->extract($sourceFile));
        $entry = $this->entryPath($sourceFile);
        $this->assertFileExists($entry);
        if ($aged) {
            touch($entry, time() - self::DORMANT);
            clearstatcache(true, $entry);
        }
        return $entry;
    }

    /** Save then delete the source: a rename/delete orphan — the 11,043 class. */
    private function forgeOrphan(IndexStore $store, bool $aged = true): string
    {
        $src   = $this->makeSource();
        $entry = $this->saveEntry($store, $src, aged: $aged);
        unlink($src);
        $this->sources = array_values(array_filter(
            $this->sources,
            static fn (string $s): bool => $s !== $src,
        ));
        return $entry;
    }

    /**
     * Hand-forge a framed `.idx` file (the shape save() emits) with
     * caller-controlled header lines — the pre-S36 claimless entry,
     * superserved-version and lying-claim fixtures all ride this.
     *
     * @param array<string,string> $header ordered header fields (no magic line)
     */
    private function forgeEntry(string $name, array $header, string $payloadBlob = 'PHPDUP'): string
    {
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0o700);
        }
        $lines = ['PHPDUP-IDX1'];
        foreach ($header as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        $file = $this->cacheDir . '/' . $name;
        file_put_contents($file, implode("\n", $lines) . "\n\n" . CacheBlob::frame($payloadBlob));
        touch($file, time() - self::DORMANT);
        clearstatcache(true, $file);
        return $file;
    }

    private function survivors(): string
    {
        $names = array_values(array_diff(scandir($this->cacheDir) ?: [], ['.', '..']));
        sort($names);
        return implode("\n", $names);
    }

    public function testSaveCarriesTheSourcePathClaim(): void
    {
        $src   = $this->makeSource();
        $store = new IndexStore($this->cacheDir, 'cfg-1');
        $entry = $this->saveEntry($store, $src);
        $prefix = (string) file_get_contents($entry, false, null, 0, 4096);
        $this->assertStringContainsString('source_path_b64:' . base64_encode($src) . "\n", $prefix,
            'the liveness claim rides the header, base64 so no path byte can break the parse');
        $this->assertNotNull($store->load($src), 'the new key must not disturb the reader (load still hits)');
    }

    public function testDormantOrphanIsPrunedAndEveryLiveArmSurvives(): void
    {
        $store1 = new IndexStore($this->cacheDir, 'cfg-1');

        $live      = $this->makeSource();
        $liveEntry = $this->saveEntry($store1, $live, aged: true);   // fingerprint-current + source alive

        $orphan = $this->forgeOrphan($store1);                       // dormant source-gone — the 11,043 class

        $youngSrc = $this->makeSource();
        $young    = $this->saveEntry($store1, $youngSrc);
        unlink($youngSrc);                                           // young: nobody's business this sweep
        $this->sources = array_values(array_filter(
            $this->sources,
            static fn (string $s): bool => $s !== $youngSrc,
        ));

        $dormantClaimless = $this->forgeEntry(sha1($this->makeSource()) . '.idx', [
            'file_hash'      => str_repeat('a', 40),
            'parser_version' => self::LIVE_VERSION,
            'config_key'     => 'cfg-1',
        ]);                                                          // pre-S36 entry, dormant: liveness unprovable

        $superseded = $this->forgeEntry(sha1($this->makeSource()) . '.idx', [
            'file_hash'      => str_repeat('b', 40),
            'parser_version' => 'parser-v0-ancient',
            'config_key'     => 'cfg-1',
        ]);

        $liarSource = $this->makeSource();
        $lyingClaim = $this->forgeEntry(sha1($liarSource) . '.idx', [
            'file_hash'       => str_repeat('c', 40),
            'parser_version'  => self::LIVE_VERSION,
            'config_key'      => 'cfg-1',
            'source_path_b64' => base64_encode($live),  // claims a DIFFERENT file than its key
        ]);

        $clusters = $this->forgeEntry('clusters.idx', ['parser_version' => 'whatever']);  // never this sweep's material
        $foreign  = $this->forgeEntry('notmine.cache', []);                                // the parse tier's suffix

        $store2 = new IndexStore($this->cacheDir, 'cfg-1');
        $loaded = $store2->load($live);

        $this->assertNotNull($loaded, 'a fingerprint-current entry still replays normally');
        $this->assertFileDoesNotExist($orphan, 'dormant + source-gone can never serve a hit — pruned');
        $this->assertFileDoesNotExist($dormantClaimless, 'dormant pre-S36 entry migrates (next visit re-saves WITH the claim)');
        $this->assertFileDoesNotExist($superseded, 'a parser_version this build discards is superseded weight');
        $this->assertFileDoesNotExist($lyingClaim, 'a claim that does not hash to its own key is untrustworthy');
        $this->assertFileExists($liveEntry, 'fingerprint-current + live source is the conservative KEEP, however old');
        $this->assertFileExists($young, 'young entries are exempt regardless of what they are');
        $this->assertFileExists($clusters, 'the cluster store\'s slot lives in this dir and is excluded by name');
        $this->assertFileExists($foreign, 'another store\'s suffix is never this sweep\'s material');

        @unlink($clusters);
        @unlink($foreign);
    }

    public function testBoundedGrowthSurvivorsAreExactlyFreshIntersectionCurrent(): void
    {
        // The acceptance scenario: forge N stale + M fresh, assert the
        // post-load survivor set == fresh ∩ current — repeatedly, so
        // growth STOPPINGS is what the pin proves, not one tidy pass.
        $keeper = $this->makeSource();
        $liveSrc = $this->makeSource();

        $store = new IndexStore($this->cacheDir, 'cfg-1');
        $keeperEntry = $this->saveEntry($store, $keeper);   // aged-but-current (made dormant below)
        touch($keeperEntry, time() - self::DORMANT);
        $liveEntry = $this->saveEntry($store, $liveSrc);    // the load target, fresh

        $expected = [basename($keeperEntry), basename($liveEntry)];
        sort($expected);
        $expected = implode("\n", $expected);

        $rounds = 3;
        $N = 12;
        for ($round = 1; $round <= $rounds; $round++) {
            for ($i = 0; $i < $N; $i++) {
                $this->forgeOrphan(new IndexStore($this->cacheDir, 'cfg-1'));
            }
            $this->assertSame($N + 2, count(explode("\n", $this->survivors())),
                "round $round: the forgeries are on disk BEFORE the load (the pin is not vacuous)");

            (new IndexStore($this->cacheDir, 'cfg-1'))->load($liveSrc);   // the load that sweeps

            $this->assertSame($expected, $this->survivors(),
                "round $round: survivors == fresh ∩ current — stale forges never accumulate");
        }
    }

    public function testHitRenewsTheUseWitness(): void
    {
        $src   = $this->makeSource();
        $store = new IndexStore($this->cacheDir, 'cfg-1');
        $entry = $this->saveEntry($store, $src, aged: true);

        $this->assertNotNull($store->load($src));
        clearstatcache(true, $entry);
        $this->assertGreaterThanOrEqual(time() - 5, (int) filemtime($entry),
            'a replayed hit refreshes its mtime — the horizon only ever catches genuinely dormant slots');
    }

    public function testClaimlessSlotBeingReadRightNowIsNeverStolen(): void
    {
        $src = $this->makeSource();
        $store = new IndexStore($this->cacheDir, 'cfg-1');
        $store->save($src, $this->extract($src));

        // Rewrite the fresh entry as the pre-S36 shape: correct current
        // header WITHOUT the path claim, and dormancy-age it.
        $entry = $this->entryPath($src);
        $bytes = (string) file_get_contents($entry);
        $sep   = strpos($bytes, "\n\n");
        $framed = substr($bytes, $sep + 2);
        file_put_contents($entry, "PHPDUP-IDX1\n"
            . 'file_hash:' . sha1_file($src) . "\n"
            . 'parser_version:' . self::LIVE_VERSION . "\n"
            . "config_key:cfg-1\n\n" . $framed);
        touch($entry, time() - self::DORMANT);
        clearstatcache(true, $entry);

        $loaded = (new IndexStore($this->cacheDir, 'cfg-1'))->load($src);
        $this->assertNotNull($loaded, 'the entry the triggering read serves is protected from its own sweep');
        $this->assertFileExists($entry, '…and stays on disk for this run; it migrates only once dormant AND unread');
    }

    public function testSweepRunsOncePerStoreInstance(): void
    {
        $live = $this->makeSource();
        $store = new IndexStore($this->cacheDir, 'cfg-1');
        $store->save($live, $this->extract($live));

        $orphan1Src = $this->makeSource();
        $orphan1 = $this->saveEntry($store, $orphan1Src, aged: true);
        unlink($orphan1Src);

        $store->load($live);
        $this->assertFileDoesNotExist($orphan1, 'the first load swept');

        $orphan2Src = $this->makeSource();
        $orphan2 = $this->saveEntry(new IndexStore($this->cacheDir, 'cfg-1'), $orphan2Src, aged: true);
        unlink($orphan2Src);

        $store->load($live);
        $this->assertFileExists($orphan2, '…and only the first — one directory pass per analysis run');

        (new IndexStore($this->cacheDir, 'cfg-1'))->load($live);
        $this->assertFileDoesNotExist($orphan2, 'a fresh store (next run) reaps it');
    }

    public function testTrustGateRunsAheadOfPruning(): void
    {
        // A symlinked cache root is REFUSED by the directory-trust gate
        // (isEnabled() false). The MAJOR-class inversion this pins: a gc
        // that pruned before the gate would be a DELETE side-channel
        // into a directory this build refuses to even read.
        $target = sys_get_temp_dir() . '/phpdup-s36-target-' . uniqid();
        mkdir($target, 0o700);
        $agedOrphan = $target . '/' . sha1('/voluntarily/unreadable/source.php') . '.idx';
        file_put_contents($agedOrphan, 'PHPDUP-IDX1\nfile_hash:' . str_repeat('d', 40)
            . "\nparser_version:" . self::LIVE_VERSION . "\nconfig_key:cfg-1\n\n" . CacheBlob::frame('junk'));
        touch($agedOrphan, time() - self::DORMANT);

        $link = $this->cacheDir;   // the store's cacheDir is the symlink itself
        $this->assertTrue(symlink($target, $link));

        $store = new IndexStore($link, 'cfg-1');
        $this->assertNull($store->load($this->makeSource()), 'refused root: reads are plain misses');
        $this->assertFileExists($agedOrphan, '…and the refused tree is NEVER pruned — gc runs after the trust gate, never before');

        @unlink($link);          // drop the symlink before tearDown's dir purge walks it
        @unlink($agedOrphan);
        @rmdir($target);
    }

    public function testDisabledStoreIsGcQuiet(): void
    {
        // cacheDir '' disables the store; the sweep must never even glob
        // (the gate precedes it), and load keeps its miss posture.
        $store = new IndexStore('', 'cfg-1');
        $this->assertNull($store->load($this->makeSource()));
        $this->assertTrue(true);
    }
}
