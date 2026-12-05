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
}
