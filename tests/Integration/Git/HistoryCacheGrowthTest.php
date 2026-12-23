<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\HistoryCache;
use Phpdup\Parsing\AstCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S38 growth seam — the sibling-prefix gc on blame writes.
 *
 * The finding (roster-029): every HEAD rewrite mints a fresh 8-hex bucket
 * under history/blame/ and the entries beneath the old buckets never
 * retired — unbounded per-(head,path) growth. The seam keeps the newest
 * 24 head8 buckets (ranked by newest-file mtime per bucket) and retires
 * the files under older ones, at most once per cache instance.
 *
 * The posture these pins hold: measure before delete; never follow a link;
 * never touch a stranger-writable dir; never eat the just-published entry;
 * never sweep unattributable names; and NEVER fail the run — the cache is
 * an optimisation, never an error.
 */
final class HistoryCacheGrowthTest extends TestCase
{
    private const HEADS_KEPT = 24;

    private string $dir;
    private string $cacheBase;
    private string $blameDir;

    protected function setUp(): void
    {
        AstCache::refuseInRootCacheReads(false);
        $this->dir       = sys_get_temp_dir() . '/phpdup_g_' . uniqid('t', true);
        $this->cacheBase = $this->dir . '/cache';
        $this->blameDir  = $this->cacheBase . '/history/blame';
        mkdir($this->blameDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        AstCache::refuseInRootCacheReads(false);
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isLink()) {
                @unlink($entry->getPathname());
            } elseif ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->dir);
    }

    /** @param list<array{0: string, 1: int}> $seed [head8, mtime] pairs */
    private function seedHeads(array $seed): void
    {
        foreach ($seed as [$head8, $mtime]) {
            $this->plant($head8 . '-' . hash('sha256', 'seed-' . $head8), $mtime);
        }
    }

    private function plant(string $key, int $mtime): string
    {
        $head = str_repeat('c3', 20);
        $payload = [
            'v'        => 2,
            'head'     => $head,
            'rel'      => 'src/Planted.php',
            'content'  => sha1('planted'),
            'runs'     => [['start' => 1, 'count' => 1, 'sha' => $head]],
            'commits'  => [$head => ['author' => 'S', 'time' => 1, 'msg' => 'seed']],
            'previous' => [],
        ];
        $file = $this->blameDir . '/' . $key . '.json';
        self::assertIsInt(file_put_contents($file, json_encode($payload, JSON_UNESCAPED_SLASHES) ?: ''));
        self::assertTrue(touch($file, $mtime));
        return $file;
    }

    /** @return list<string> blame-dir basenames present now */
    private function entries(): array
    {
        return array_values(array_filter(scandir($this->blameDir) ?: [], static fn (string $f): bool => $f !== '.' && $f !== '..'));
    }

    /** @return list<string> blame-dir basenames under one head8 bucket */
    private function entriesUnder(string $head8): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (string $f): bool => str_starts_with($f, $head8 . '-'),
        ));
    }

    public function testOverCapPublishRetiresOldestHeadBucketAndKeepsTheNewest(): void
    {
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT; $i++) {
            $seed[] = [sprintf('%08x', $i), 1_700_000_000 + $i * 60];
        }
        $this->seedHeads($seed);
        // one extra file inside the newest seeded bucket:
        $keptHead = sprintf('%08x', self::HEADS_KEPT - 1);
        $this->plant($keptHead . '-' . hash('sha256', 'extra'), 1_700_000_000 + 10 * 60);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('e7', 20);
        $key   = $cache->blameKey($head, '/proj/src/Fresh.php');
        $cache->storeBlame($key, $head, 'src/Fresh.php', sha1('fresh'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'F', 'time' => 9, 'msg' => 'f']], []);

        $entries = $this->entries();
        self::assertContains($key . '.json', $entries, 'the fresh publish always survives');
        self::assertSame([], $this->entriesUnder('00000000'), 'the oldest bucket retires entirely');
        $heads = [];
        foreach ($entries as $entry) {
            if (preg_match('/^([0-9a-f]{8})-/', $entry, $m) === 1) {
                $heads[$m[1]] = true;
            }
        }
        self::assertLessThanOrEqual(self::HEADS_KEPT, count($heads), 'the dir sits back inside the cap');
        self::assertCount(2, $this->entriesUnder($keptHead), 'every file under a kept bucket survives together (bucket-level, not file-level)');
        self::assertNotNull(
            $cache->loadBlame($key, $head, 'src/Fresh.php', sha1('fresh')),
            'the pruned dir still answers the fresh entry',
        );
    }

    public function testUnderCapNothingIsTouched(): void
    {
        // Generous by design: a normal working set (well under 24 head
        // buckets) is never a deletion target, no matter the age spread.
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT - 1; $i++) {
            $seed[] = [sprintf('%08x', 0x10 + $i), 1_500_000_000 + $i];
        }
        $this->seedHeads($seed);
        $before = $this->entries();
        sort($before);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('a5', 20);
        $key   = $cache->blameKey($head, '/p/X.php');
        $cache->storeBlame($key, $head, 'X.php', sha1('x'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);

        $after = $this->entries();
        sort($after);
        self::assertSame([...$before, $key . '.json'], $after, 'under the cap the seam is a pure no-op');
    }

    public function testUnattributableNamesAndTmpLitterSurviveTheSweep(): void
    {
        // The seam deletes ONLY names inside the mint grammar: planted
        // residue and publisher litter are not this seam's business (the
        // replay doors already refuse them; sweeping them would be
        // deletion by guess).
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x20 + $i), 1_600_000_000 + $i];
        }
        $this->seedHeads($seed);
        $stray  = $this->blameDir . '/not-minted.txt';
        $litter = $this->blameDir . '/00000021-' . str_repeat('0', 64) . '.json.4242.tmp';
        file_put_contents($stray, 'x');
        touch($stray, 1_000);
        file_put_contents($litter, 'x');
        touch($litter, 1_000);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('b6', 20);
        $cache->storeBlame($cache->blameKey($head, '/p/Y.php'), $head, 'Y.php', sha1('y'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);

        self::assertFileExists($stray, 'unattributable names are never deleted');
        self::assertFileExists($litter, 'tmp litter is not the seam\'s target (clearTempLitter owns it)');
    }

    public function testStrangerWritableBlameDirIsNeverTouched(): void
    {
        // Trust-first for DELETES, mirroring the write door: a blame level
        // this run does not own is hands-off material — what lives there
        // is planted and this run is not its shredder.
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x30 + $i), 1_650_000_000 + $i];
        }
        $this->seedHeads($seed);
        chmod($this->blameDir, 0o777); // stranger-writable level

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('d9', 20);
        $cache->storeBlame($cache->blameKey($head, '/p/Z.php'), $head, 'Z.php', sha1('z'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);
        // the write door itself refuses under a hostile level (S37) — the
        // seam must not have deleted anything either:
        self::assertCount(self::HEADS_KEPT + 1, $this->entries(), 'the gc never plays shredder in a stranger-writable dir');
    }

    public function testGcDeletesNoEntryThatIsALink(): void
    {
        // An entry-position symlink is the classic escape/decoy shape:
        // is_link() entries are skipped outright, so the file behind the
        // link must survive even when its bucket sits in the retirement
        // window.
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x40 + $i), 1_660_000_000 + $i];
        }
        $this->seedHeads($seed);
        $oldest    = $this->entriesUnder('00000040');
        self::assertCount(1, $oldest);
        $linkPath  = $this->blameDir . '/' . $oldest[0];
        $elsewhere = $this->dir . '/outside.json';
        file_put_contents($elsewhere, 'not-cache-data');
        self::assertTrue(unlink($linkPath));
        self::assertTrue(symlink($elsewhere, $linkPath));

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('f1', 20);
        $cache->storeBlame($cache->blameKey($head, '/p/W.php'), $head, 'W.php', sha1('w'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);

        self::assertFileExists($elsewhere, 'content behind an entry link is never unlinked');
    }

    public function testLinkedBlameDirIsNeverFollowed(): void
    {
        // The dir-level shape: blame/ itself is a link to a stranger tree
        // — the seam must not sweep THROUGH it. (The write door refuses
        // this layout anyway; the pin is that the delete leg independently
        // never plays along.)
        $elsewhere = $this->dir . '/elsewhere';
        mkdir($elsewhere . '/blame', 0o700, true);
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x50 + $i), 1_670_000_000 + $i];
        }
        // plant into the linked-to tree directly:
        $realBlame = $this->blameDir;
        $this->blameDir = $elsewhere . '/blame';
        $this->seedHeads($seed);
        $this->blameDir = $realBlame;

        self::assertTrue(rmdir($realBlame));
        self::assertTrue(symlink($elsewhere . '/blame', $realBlame));

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c4', 20);
        $cache->storeBlame($cache->blameKey($head, '/p/L.php'), $head, 'L.php', sha1('l'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);
        self::assertCount(self::HEADS_KEPT + 1, array_diff(scandir($elsewhere . '/blame') ?: [], ['.', '..']), 'no sweep through a linked blame dir');
    }

    public function testDeterministicRetirementOnEqualMtimes(): void
    {
        // The retirement window must cut a tied pair DETERMINISTICALLY:
        // 22 newer buckets + fresh + two heads sharing the oldest mtime
        // = 25 buckets, one over the cap. The DESC-name rank puts ff at
        // the kept side of the cut and af at the retired side — stable
        // regardless of scandir order.
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT - 2; $i++) {
            $seed[] = [sprintf('%08x', 0x60 + $i), 1_700_000_000 + $i];
        }
        $this->seedHeads($seed);
        $tied = 1_600_000_000; // both clearly older than every seeded head
        $this->plant('000000af-' . hash('sha256', 'tie-a'), $tied);
        $this->plant('000000ff-' . hash('sha256', 'tie-f'), $tied);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c8', 20);
        $key   = $cache->blameKey($head, '/p/T.php');
        $cache->storeBlame($key, $head, 'T.php', sha1('t'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);

        self::assertSame([], $this->entriesUnder('000000af'), 'the byte-smaller tied head sits below the cut (deterministic DESC-name rank)');
        self::assertCount(1, $this->entriesUnder('000000ff'), 'the tie winner is stable across runs, not scandir luck');
        unset($key);
    }

    public function testSeamRunsAtMostOncePerInstance(): void
    {
        // Cheapness contract: one prune per cache instance per run. After
        // the first store has executed (and finished) the seam, later
        // stores do NOT re-sweep: mid-run growth beyond the cap is left
        // for the NEXT run rather than becoming a repeated unlink storm.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('b2', 20);
        $cache->storeBlame($cache->blameKey($head, '/p/First.php'), $head, 'First.php', sha1('1'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);

        // Now overgrow the dir beyond the cap with OLD heads:
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT + 2; $i++) {
            $seed[] = [sprintf('%08x', 0x70 + $i), 1_550_000_000 + $i];
        }
        $this->seedHeads($seed);
        $afterGrowth = count($this->entries());

        $cache->storeBlame($cache->blameKey($head, '/p/Second.php'), $head, 'Second.php', sha1('2'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);
        self::assertSame($afterGrowth + 1, count($this->entries()), 'the instance already spent its one sweep');
    }

    public function testDisabledCacheRunsNoSweep(): void
    {
        // A disabled cache (the empty-cacheDir mint) must not even
        // attempt the seam.
        $cache = new HistoryCache('');
        self::assertTrue($cache->disabled());
        $head = str_repeat('a4', 20);
        $cache->storeBlame($cache->blameKey($head, '/p/D.php'), $head, 'D.php', sha1('d'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);
        $cache->storeLog($cache->logKey($head, 1_700_000_000), $head, 1_700_000_000, [['sha' => $head, 'time' => 1, 'subject' => 's', 'files' => ['D.php']]]);
        self::assertSame([], $this->entries(), 'disabled: no blame dir activity at all');
        self::assertFalse(is_dir($this->cacheBase . '/history/log'), 'disabled: the log door minted nothing either');
    }

    public function testLogDoorStoreNeverTriggersTheBlameSweep(): void
    {
        // The seam is blame-dir-scoped by construction: a log publish
        // under an over-cap blame dir leaves every blame file standing.
        $seed = [];
        for ($i = 0; $i < self::HEADS_KEPT + 3; $i++) {
            $seed[] = [sprintf('%08x', 0x80 + $i), 1_680_000_000 + $i];
        }
        $this->seedHeads($seed);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('d1', 20);
        $cache->storeLog($cache->logKey($head, 1_700_000_000), $head, 1_700_000_000, [['sha' => $head, 'time' => 1, 'subject' => 's', 'files' => ['Q.php']]]);

        self::assertCount(self::HEADS_KEPT + 3, $this->entries(), 'the log door has no business in the blame dir');
        $cache->storeBlame($cache->blameKey($head, '/p/Q.php'), $head, 'Q.php', sha1('q'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);
        self::assertLessThan(self::HEADS_KEPT + 4, count($this->entries()), 'but the blame publish trims the over-cap dir back inside it');
    }
}
