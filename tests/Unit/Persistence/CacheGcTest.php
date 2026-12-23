<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Persistence\CacheGc;

/**
 * once-S36 (php-dup-finder-once-060): the shared sweep venue. Every
 * store-side pin lives with its store; this file pins the venue's own
 * contract — age-gate-first, witness-second, protect-exempt, silent on
 * everything the directory cannot answer.
 *
 * E-19 (php-dup-finder-once-109) adds the tmp-orphan arm — a SEPARATE
 * door beside the entry sweep: minted publish temps aged past the
 * publish-window horizon are provably abandoned (no load path ever
 * opens a *.tmp name), while every foreign shape and every young
 * in-flight temp is spared. The entry sweep keeps its once-S36 posture
 * byte-identical (testEntrySweepStillIgnoresTmpTails below); the arm is
 * reachable only through its own door.
 */
final class CacheGcTest extends TestCase
{
    private string $dir;

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup-gc-' . uniqid();
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function forge(string $name, int $ageSeconds): string
    {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, 'x');
        $this->created[] = $file;
        touch($file, time() - $ageSeconds);
        clearstatcache(true, $file);
        return $file;
    }

    public function testOnlyAgedEntriesAreEvenConsidered(): void
    {
        $aged   = $this->forge('a.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $young  = $this->forge('b.idx', 60);
        $picked = [];
        $count  = CacheGc::sweep($this->dir, '*.idx', function (string $f) use (&$picked): bool {
            $picked[] = basename($f);
            return true;
        });
        $this->assertSame(1, $count, 'a young entry is nobody\'s business, however dead its witness calls it');
        $this->assertSame(['a.idx'], $picked, 'the witness runs only on aged entries');
        $this->assertFileDoesNotExist($aged);
        $this->assertFileExists($young);
    }

    public function testWitnessDecidesTheAged(): void
    {
        $kept   = $this->forge('keep.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $pruned = $this->forge('prune.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $count  = CacheGc::sweep($this->dir, '*.idx', fn (string $f): bool => $f === $pruned);
        $this->assertSame(1, $count);
        $this->assertFileExists($kept, 'age alone never deletes — the conservative keep');
        $this->assertFileDoesNotExist($pruned);
    }

    public function testProtectedEntryIsExemptFromItsOwnSweep(): void
    {
        $protect = $this->forge('mine.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $other   = $this->forge('theirs.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $count   = CacheGc::sweep($this->dir, '*.idx', fn (): bool => true, $protect);
        $this->assertSame(1, $count, 'the hit that triggers the gc can never be stolen by it');
        $this->assertFileExists($protect);
        $this->assertFileDoesNotExist($other);
    }

    public function testPatternScopeNeverReachesOtherStoresMaterial(): void
    {
        $idx   = $this->forge('aged.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $cache = $this->forge('aged.cache', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $tok   = $this->forge('aged.tok', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $count = CacheGc::sweep($this->dir, '*.cache', fn (): bool => true);
        $this->assertSame(1, $count);
        $this->assertFileExists($idx);
        $this->assertFileDoesNotExist($cache, '*.cache is this sweep\'s material only');
        $this->assertFileExists($tok);
        $this->created = [$idx, $tok];
        @unlink($cache);
    }

    public function testVanishedCandidateIsSkippedSilently(): void
    {
        $gone = $this->dir . '/ghost.idx';
        $count = CacheGc::sweep($this->dir, '*.idx', fn (): bool => true);
        $this->assertSame(0, $count, 'nothing readable, nothing deleted, nothing thrown');
        clearstatcache(true, $gone);
        $this->assertFileDoesNotExist($gone);
    }

    public function testUnreadableDirAnswersZero(): void
    {
        $count = CacheGc::sweep($this->dir . '/nope', '*.idx', fn (): bool => true);
        $this->assertSame(0, $count);
    }

    public function testHorizonBoundaryIsStable(): void
    {
        $edge  = $this->forge('edge-old.idx', CacheGc::HORIZON_DAYS * 86400 + 120);
        $safe  = $this->forge('edge-new.idx', CacheGc::HORIZON_DAYS * 86400 - 120);
        $count = CacheGc::sweep($this->dir, '*.idx', fn (): bool => true);
        $this->assertSame(1, $count);
        $this->assertFileDoesNotExist($edge);
        $this->assertFileExists($safe);
    }

    // ------------------------------------------------------------------
    // E-19 (once-109): the tmp-orphan arm. A publish temp stranded by a
    // killed writer can never serve a hit (no load path opens *.tmp), so
    // age ALONE is the honest deletion proof — but only for temps whose
    // name is inside the TWO MINTED SHAPES shadowing THIS store's entry
    // grammar. Everything else is foreign litter, deletion by guess.
    // ------------------------------------------------------------------

    public function testEntrySweepStillIgnoresTmpTails(): void
    {
        // The once-S36 posture is a FENCE, not an accident: the arm is a
        // separate door, and sweep() must keep its exact entry-only
        // contract even with aged temps lying around (the
        // AtomicPublishWindowTest geometry, pinned at the venue too).
        $stale  = $this->forge('a.idx.1234.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $entry  = $this->forge('a.idx', CacheGc::HORIZON_DAYS * 86400 + 3600);
        $count  = CacheGc::sweep($this->dir, '*.idx', fn (): bool => true);
        $this->assertSame(1, $count, 'the entry sweep counts entries only');
        $this->assertFileDoesNotExist($entry);
        $this->assertFileExists($stale, 'the entry sweep never names a .tmp tail — that is the arm\'s door');
        $this->created = [$entry];
        @unlink($stale);
    }

    public function testStaleMintedTempIsReapedAndFreshOneIsSpared(): void
    {
        // The acceptance pair: planted stale *.tmp removed / fresh spared.
        // Both shapes the family mints (pid-only at HistoryCache/LlmPackCache,
        // pid.hex12 at AtomicFileWriter) are reaped on age; the young
        // ones are in-flight-publish geometry and nobody's business.
        $stalePid      = $this->forge('a.idx.4242.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $stalePidHex   = $this->forge('b.idx.4242.deadbeefcafe.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $freshPid      = $this->forge('c.idx.4242.tmp', 60);
        $freshPidHex   = $this->forge('d.idx.4242.deadbeefcafe.tmp', 60);
        $count         = CacheGc::sweepTempOrphans($this->dir, '*.idx');
        $this->assertSame(2, $count, 'age alone proves the MINTED shapes abandoned — both of them, and only them');
        $this->assertFileDoesNotExist($stalePid);
        $this->assertFileDoesNotExist($stalePidHex);
        $this->assertFileExists($freshPid, 'a young temp may be a live publish — the horizon spares it');
        $this->assertFileExists($freshPidHex);
        $this->created = [$stalePid, $stalePidHex];
        @unlink($freshPid);
        @unlink($freshPidHex);
    }

    public function testHorizonBoundaryIsStableForTheTmpArm(): void
    {
        $edge  = $this->forge('edge-old.idx.7.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 120);
        $safe  = $this->forge('edge-new.idx.7.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 - 120);
        $count = CacheGc::sweepTempOrphans($this->dir, '*.idx');
        $this->assertSame(1, $count);
        $this->assertFileDoesNotExist($edge);
        $this->assertFileExists($safe);
        $this->created = [$edge];
        @unlink($safe);
    }

    public function testForeignTmpShapesAreNeverNamed(): void
    {
        // Every one of these wears a .tmp tail the arm must refuse:
        //  - stray.tmp: no entry shadow, no pid leg;
        //  - z.idx.1234.deadbeef.tmp: an 8-hex tail — NOT the venue's
        //    random_bytes(6) 12-hex spelling (the AtomicPublishWindowTest
        //    decoy, kept foreign by the grammar);
        //  - a.idx.bak.1234.tmp: the shadow part is `a.idx.bak`, outside
        //    the store's entry pattern — deletion by guess;
        //  - notes.txt.1234.tmp: the shadowed entry belongs to another
        //    store entirely (the *.idx glob never names it).
        $stray   = $this->forge('stray.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $decoy   = $this->forge('z.idx.1234.deadbeef.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $mislead = $this->forge('a.idx.bak.1234.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $foreign = $this->forge('notes.txt.1234.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $count   = CacheGc::sweepTempOrphans($this->dir, '*.idx');
        $this->assertSame(0, $count, 'minted-names only: an unattributable tail is foreign litter');
        $this->assertFileExists($stray);
        $this->assertFileExists($decoy);
        $this->assertFileExists($mislead);
        $this->assertFileExists($foreign);
    }

    public function testPatternScopeKeepsOtherStoresTempsUntouched(): void
    {
        // The arm is per-store: sweeping '*.idx' temps never reaches a
        // '*.cache' store's residue in the same shared dir.
        $ours   = $this->forge('a.idx.9.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $theirs = $this->forge('b.cache.9.tmp', CacheGc::TMP_HORIZON_DAYS * 86400 + 3600);
        $count  = CacheGc::sweepTempOrphans($this->dir, '*.idx');
        $this->assertSame(1, $count);
        $this->assertFileDoesNotExist($ours);
        $this->assertFileExists($theirs, '*.cache litter is that store\'s door, not this one\'s');
        $this->created = [$theirs];
        @unlink($ours);
    }

    public function testLinkAtAMintedTempNameIsRefusedNotFollowed(): void
    {
        // Trust first for deletes, entry-level: a planted LINK wearing a
        // minted name is not a stranded publish — unlinking it would be
        // deleting through a link, so the arm hands off.
        $target = $this->dir . '/innocent-target';
        file_put_contents($target, 'do not delete me');
        // Aged past the arm's horizon: the ONLY thing standing between a
        // stranger-writable world and this link's deletion is the is_link
        // guard itself — with the guard mutated away, the arm walks
        // straight through to unlink() and this pin reddens.
        $aged = time() - CacheGc::TMP_HORIZON_DAYS * 86400 - 3600;
        touch($target, $aged);
        $this->created[] = $target;
        $link = $this->dir . '/a.idx.5150.tmp';
        self::assertTrue(@symlink($target, $link), 'symlink unsupported on this host: arm-skipping');
        $count = CacheGc::sweepTempOrphans($this->dir, '*.idx');
        $this->assertSame(0, $count, 'a link at a temp name is planted material, never a stranded publish');
        $this->assertFileExists($target);
        $this->assertFileExists($link);
        @unlink($link);
    }

    public function testArmOnAnUnreadableDirAnswersZero(): void
    {
        $this->assertSame(0, CacheGc::sweepTempOrphans($this->dir . '/nope', '*.idx'));
    }
}
