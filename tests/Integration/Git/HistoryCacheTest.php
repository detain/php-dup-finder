<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use PHPUnit\Framework\TestCase;
use Phpdup\Git\HistoryCache;
use Phpdup\Parsing\AstCache;

/**
 * E-19 (php-dup-finder-once-108) — the log dir's retirement seam.
 *
 * roster-S38 fenced the blame growth with a kept-heads gc; the log
 * sibling leaked on the exact same axis (storeLog mints one file per
 * (head8, since-day) pair — HEAD rotation fires on every commit, the
 * day roll mints a fresh cutoff — and NOTHING ever deleted them:
 * gcBlameSiblings was called only from the blame path and early-returned
 * on the log dir). The seam is now family-tabled: blame and log each
 * rank their own head8 buckets by newest-file mtime, keep their own cap,
 * and each sweep runs at most once per instance PER FAMILY.
 *
 * The posture these pins hold is the roster-S38 law carried verbatim to
 * the twin: measure before delete; never follow a link; never touch a
 * stranger-writable dir; never eat the just-published entry; never sweep
 * unattributable names — including *.tmp litter (clearTempLitter owns
 * same-key residue, the HistoryCacheGrowthTest pin generalises to both
 * families); and NEVER fail the run — the cache is an optimisation,
 * never an error.
 */
final class HistoryCacheTest extends TestCase
{
    /** Mirrors HistoryCache::LOG_HEADS_KEPT — the E-19 log cap. */
    private const LOG_HEADS_KEPT = 24;

    private string $dir;
    private string $cacheBase;
    private string $logDir;

    protected function setUp(): void
    {
        AstCache::refuseInRootCacheReads(false);
        $this->dir       = sys_get_temp_dir() . '/phpdup_e19_' . uniqid('t', true);
        $this->cacheBase = $this->dir . '/cache';
        $this->logDir    = $this->cacheBase . '/history/log';
        mkdir($this->logDir, 0o700, true);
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
    private function seedLogHeads(array $seed): void
    {
        foreach ($seed as $row) {
            $this->plantLog($row[0] . '-' . (1_600_000_000 + hexdec($row[0])), $row[1]);
        }
    }

    private function plantLog(string $key, int $mtime): string
    {
        // Content is irrelevant to the seam (it reads NAME and MTIME only,
        // never decodes a payload), so the plant rides a minimal body.
        $file = $this->logDir . '/' . $key . '.json';
        self::assertIsInt(file_put_contents($file, '{"v":2,"head":"' . str_repeat('c3', 20) . '"}'));
        self::assertTrue(touch($file, $mtime));
        return $file;
    }

    /** @return list<string> log-dir basenames present now */
    private function entries(): array
    {
        return array_values(array_filter(scandir($this->logDir) ?: [], static fn (string $f): bool => $f !== '.' && $f !== '..'));
    }

    /** @return list<string> log-dir basenames under one head8 bucket */
    private function entriesUnder(string $head8): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (string $f): bool => str_starts_with($f, $head8 . '-'),
        ));
    }

    /** @param list<array{sha: string, time: int, subject: string, files: list<string>}> $records */
    private function publishLog(HistoryCache $cache, string $head, int $sinceDay, array $records): string
    {
        $key = $cache->logKey($head, $sinceDay);
        $cache->storeLog($key, $head, $sinceDay, $records);
        return $key;
    }

    public function testOverCapLogPublishRetiresOldestHeadBucketAndKeepsTheNewest(): void
    {
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT; $i++) {
            $seed[] = [sprintf('%08x', $i), 1_700_000_000 + $i * 60];
        }
        $this->seedLogHeads($seed);
        // one extra file inside the newest seeded bucket (bucket-level,
        // not file-level, retirement — the roster-S38 law):
        $keptHead = sprintf('%08x', self::LOG_HEADS_KEPT - 1);
        $this->plantLog($keptHead . '-1600000999', 1_700_000_000 + 10 * 60);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('e7', 20);
        $key   = $this->publishLog($cache, $head, 1_710_000_000, [['sha' => $head, 'time' => 9, 'subject' => 'fresh', 'files' => ['Fresh.php']]]);

        $entries = $this->entries();
        self::assertContains($key . '.json', $entries, 'the fresh publish always survives');
        self::assertSame([], $this->entriesUnder('00000000'), 'the oldest bucket retires entirely');
        $heads = [];
        foreach ($entries as $entry) {
            if (preg_match('/^([0-9a-f]{8})-/', $entry, $m) === 1) {
                $heads[$m[1]] = true;
            }
        }
        self::assertLessThanOrEqual(self::LOG_HEADS_KEPT, count($heads), 'the dir sits back inside the cap');
        self::assertCount(2, $this->entriesUnder($keptHead), 'every file under a kept bucket survives together');
        self::assertNotNull(
            $cache->loadLog($key, $head, 1_710_000_000),
            'the pruned dir still answers the fresh entry',
        );
    }

    public function testUnderCapLogPublishIsAPureNoop(): void
    {
        // Generous by design: a normal working set (well under the cap)
        // is never a deletion target, no matter the age spread.
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT - 1; $i++) {
            $seed[] = [sprintf('%08x', 0x10 + $i), 1_500_000_000 + $i];
        }
        $this->seedLogHeads($seed);
        $before = $this->entries();
        sort($before);

        $cache = new HistoryCache($this->cacheBase);
        $key   = $this->publishLog($cache, str_repeat('a5', 20), 1_710_000_000, [['sha' => str_repeat('a5', 20), 'time' => 1, 'subject' => 's', 'files' => ['X.php']]]);

        $after = $this->entries();
        sort($after);
        self::assertSame([...$before, $key . '.json'], $after, 'under the cap the seam is a pure no-op');
    }

    public function testLogSeamNeverEatsTheJustPublishedEntry(): void
    {
        // The belt arm: every seeded bucket is NEWER than this publish
        // (future mtimes), so the published entry alone sits in the
        // retirement window — and the seam still never deletes its own
        // write's answer.
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT; $i++) {
            $seed[] = [sprintf('%08x', 0x20 + $i), time() + 10_000 + $i];
        }
        $this->seedLogHeads($seed);

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('b6', 20);
        $key   = $this->publishLog($cache, $head, 1_710_000_000, [['sha' => $head, 'time' => 1, 'subject' => 'belt', 'files' => ['Y.php']]]);

        self::assertFileExists($this->logDir . '/' . $key . '.json', 'the belt: this write\'s own answer survives the sweep even when it is the oldest');
        self::assertNotNull($cache->loadLog($key, $head, 1_710_000_000), 'and it still replays');
    }

    public function testLogSeamLeavesUnattributableNamesAndTmpLitterStanding(): void
    {
        // The attribution law, twin side: only names inside the LOG mint
        // grammar are counted and deleted. Strangers (non-hex head, non-
        // decimal since leg) and publisher litter are not this seam's
        // business — clearTempLitter owns same-key residue (the blame-side
        // HistoryCacheGrowthTest pin generalised; the CacheGc orphan arm
        // for never-repeating keys is banked as this family's follow-up).
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x30 + $i), 1_600_000_000 + $i];
        }
        $this->seedLogHeads($seed);
        $stray     = $this->logDir . '/not-minted.txt';
        $badSince  = $this->logDir . '/000000ab-abcdef.json';
        $badWidth  = $this->logDir . '/000000ac-' . str_repeat('9', 21) . '.json';
        $litter    = $this->logDir . '/00000021-99.json.4242.tmp';
        foreach ([$stray, $badSince, $badWidth, $litter] as $file) {
            file_put_contents($file, 'x');
            touch($file, 1_000);
        }

        $cache = new HistoryCache($this->cacheBase);
        $this->publishLog($cache, str_repeat('d9', 20), 1_710_000_000, [['sha' => str_repeat('d9', 20), 'time' => 1, 'subject' => 's', 'files' => []]]);

        self::assertFileExists($stray, 'unattributable names are never deleted');
        self::assertFileExists($badSince, 'a non-decimal since leg is planted material, not a mint');
        self::assertFileExists($badWidth, 'a 21-digit since leg is out of the int64 honest ceiling');
        self::assertFileExists($litter, 'tmp litter is not the seam\'s target (clearTempLitter owns it)');
    }

    public function testStrangerWritableLogDirIsNeverTouched(): void
    {
        // Trust-first for deletes, mirroring the write door: a log level
        // this run does not own is hands-off material.
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x40 + $i), 1_650_000_000 + $i];
        }
        $this->seedLogHeads($seed);
        chmod($this->logDir, 0o777); // stranger-writable level

        $cache = new HistoryCache($this->cacheBase);
        $this->publishLog($cache, str_repeat('d1', 20), 1_710_000_000, [['sha' => str_repeat('d1', 20), 'time' => 1, 'subject' => 's', 'files' => []]]);
        // the write door itself refuses under a hostile level (S37) — the
        // seam must not have deleted anything either:
        self::assertCount(self::LOG_HEADS_KEPT + 1, $this->entries(), 'the gc never plays shredder in a stranger-writable dir');
    }

    public function testLinkedLogDirIsNeverFollowed(): void
    {
        // The dir-level shape: log/ itself is a link to a stranger tree —
        // the seam must not sweep THROUGH it.
        $elsewhere = $this->dir . '/elsewhere';
        mkdir($elsewhere . '/log', 0o700, true);
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x50 + $i), 1_670_000_000 + $i];
        }
        $realLog   = $this->logDir;
        $this->logDir = $elsewhere . '/log';
        $this->seedLogHeads($seed);
        $this->logDir = $realLog;

        self::assertTrue(rmdir($realLog));
        self::assertTrue(symlink($elsewhere . '/log', $realLog));

        $cache = new HistoryCache($this->cacheBase);
        $this->publishLog($cache, str_repeat('c4', 20), 1_710_000_000, [['sha' => str_repeat('c4', 20), 'time' => 1, 'subject' => 's', 'files' => []]]);
        self::assertCount(self::LOG_HEADS_KEPT + 1, array_diff(scandir($elsewhere . '/log') ?: [], ['.', '..']), 'no sweep through a linked log dir');
    }

    public function testLogSeamDeletesNoEntryThatIsALink(): void
    {
        // An entry-position symlink is the classic escape/decoy shape:
        // is_link() entries are skipped outright, so the file behind the
        // link must survive even when its bucket sits in the retirement
        // window.
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT + 1; $i++) {
            $seed[] = [sprintf('%08x', 0x60 + $i), 1_660_000_000 + $i];
        }
        $this->seedLogHeads($seed);
        $oldest   = $this->entriesUnder('00000060');
        self::assertCount(1, $oldest);
        $linkPath = $this->logDir . '/' . $oldest[0];
        $outside  = $this->dir . '/outside.json';
        file_put_contents($outside, 'not-cache-data');
        self::assertTrue(unlink($linkPath));
        self::assertTrue(symlink($outside, $linkPath));

        $cache = new HistoryCache($this->cacheBase);
        $this->publishLog($cache, str_repeat('f1', 20), 1_710_000_000, [['sha' => str_repeat('f1', 20), 'time' => 1, 'subject' => 's', 'files' => []]]);

        self::assertFileExists($outside, 'content behind an entry link is never unlinked');
    }

    public function testDeterministicLogRetirementOnEqualMtimes(): void
    {
        // 22 newer buckets + fresh + two heads sharing the oldest mtime
        // = 25, one over the cap. The DESC-name rank puts ff at the kept
        // side of the cut and af at the retired side — stable regardless
        // of scandir order (the roster-S38 tie-break law, twin side).
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT - 2; $i++) {
            $seed[] = [sprintf('%08x', 0x70 + $i), 1_700_000_000 + $i];
        }
        $this->seedLogHeads($seed);
        $tied = 1_600_000_000;
        $this->plantLog('000000af-' . (1_600_000_111), $tied);
        $this->plantLog('000000ff-' . (1_600_000_222), $tied);

        $cache = new HistoryCache($this->cacheBase);
        $this->publishLog($cache, str_repeat('c8', 20), 1_710_000_000, [['sha' => str_repeat('c8', 20), 'time' => 1, 'subject' => 's', 'files' => []]]);

        self::assertSame([], $this->entriesUnder('000000af'), 'the byte-smaller tied head sits below the cut (deterministic DESC-name rank)');
        self::assertCount(1, $this->entriesUnder('000000ff'), 'the tie winner is stable across runs, not scandir luck');
    }

    public function testLogSeamRunsAtMostOncePerInstance(): void
    {
        // Cheapness contract, twin side: one prune per family per instance.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('b2', 20);
        $this->publishLog($cache, $head, 1_710_000_000, [['sha' => $head, 'time' => 1, 'subject' => 's', 'files' => []]]);

        // Now overgrow the dir beyond the cap with OLD heads:
        $seed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT + 2; $i++) {
            $seed[] = [sprintf('%08x', 0x80 + $i), 1_550_000_000 + $i];
        }
        $this->seedLogHeads($seed);
        $afterGrowth = count($this->entries());

        $this->publishLog($cache, $head, 1_710_000_001, [['sha' => $head, 'time' => 1, 'subject' => 's', 'files' => []]]);
        self::assertSame($afterGrowth + 1, count($this->entries()), 'the instance already spent its one log sweep');
    }

    public function testFamiliesSweepIndependently(): void
    {
        // The once-per-instance flag is PER FAMILY: a log publish trims
        // only the log dir, and the SAME instance's later blame publish
        // still gets its own (unswept-yet) blame trim.
        $logSeed = [];
        $blameSeed = [];
        for ($i = 0; $i < self::LOG_HEADS_KEPT + 1; $i++) {
            $logSeed[]   = [sprintf('%08x', 0x90 + $i), 1_600_000_000 + $i];
            $blameSeed[] = [sprintf('%08x', 0x90 + $i), 1_600_000_000 + $i];
        }
        $this->seedLogHeads($logSeed);

        $blameDir = $this->cacheBase . '/history/blame';
        mkdir($blameDir, 0o700, true);
        foreach ($blameSeed as [$head8, $mtime]) {
            $file = $blameDir . '/' . $head8 . '-' . hash('sha256', 'seed-' . $head8) . '.json';
            file_put_contents($file, '{}');
            touch($file, $mtime);
        }

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('ab', 20);
        $this->publishLog($cache, $head, 1_710_000_000, [['sha' => $head, 'time' => 1, 'subject' => 's', 'files' => []]]);

        // blame untouched by the log sweep:
        self::assertCount(self::LOG_HEADS_KEPT + 1, array_diff(scandir($blameDir) ?: [], ['.', '..']), 'the log door has no business in the blame dir');
        // log trimmed:
        $logHeads = [];
        foreach ($this->entries() as $entry) {
            if (preg_match('/^([0-9a-f]{8})-/', $entry, $m) === 1) {
                $logHeads[$m[1]] = true;
            }
        }
        self::assertLessThanOrEqual(self::LOG_HEADS_KEPT, count($logHeads), 'the log sweep ran on its own dir');

        // and the blame flag is still unspent for THIS instance:
        $cache->storeBlame($cache->blameKey($head, '/p/Q.php'), $head, 'Q.php', sha1('q'), [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'A', 'time' => 1, 'msg' => 'm']], []);
        $blameHeads = [];
        foreach (array_diff(scandir($blameDir) ?: [], ['.', '..']) as $entry) {
            if (preg_match('/^([0-9a-f]{8})-/', (string) $entry, $m) === 1) {
                $blameHeads[$m[1]] = true;
            }
        }
        self::assertLessThanOrEqual(self::LOG_HEADS_KEPT, count($blameHeads), 'the blame sweep still fires its own family after the log one spent itself');
    }

    public function testSwallowedFailuresNeverSurfaceThroughStoreLog(): void
    {
        // The optimisation-never-an-error law on the NEW door: a dir
        // layout the seam cannot safely act on (log/ replaced by a
        // dangling link) must not throw out of storeLog, and must not
        // turn the publish into a visible failure.
        $realLog = $this->logDir;
        self::assertTrue(rmdir($realLog));
        self::assertTrue(symlink($this->dir . '/does-not-exist', $realLog));

        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('cd', 20);
        $key   = $cache->logKey($head, 1_710_000_000);
        $cache->storeLog($key, $head, 1_710_000_000, [['sha' => $head, 'time' => 1, 'subject' => 's', 'files' => []]]);

        self::assertNull($cache->loadLog($key, $head, 1_710_000_000), 'the refused replay is an ordinary miss');
        $seamNotes = array_values(array_filter(
            $cache->replayNotes(),
            static fn (string $n): bool => str_starts_with($n, 'log gc') || str_starts_with($n, 'log sweep') || str_starts_with($n, 'sibling gc'),
        ));
        self::assertSame([], $seamNotes, 'the seam reports nothing — swallowed failures never surface as notes');
    }
}
