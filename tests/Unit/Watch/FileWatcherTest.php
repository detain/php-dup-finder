<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Phpdup\Watch\FileChangeType;
use Phpdup\Watch\FileWatcher;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use SplFileInfo;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @covers \Phpdup\Watch\FileWatcher
 */
final class FileWatcherTest extends TestCase
{
    private string $tmpDir;

    /** @var list<string> extra trees (symlink targets outside the watched root) */
    private array $extraDirs = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_watch_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        foreach ($this->extraDirs as $dir) {
            $this->removeDir($dir);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $path) {
            if ($path->isLink()) {
                // Check before isDir(): SplFileInfo::isDir() follows links,
                // so a directory symlink would otherwise reach rmdir().
                @unlink((string) $path);
            } elseif ($path->isDir()) {
                @rmdir((string) $path);
            } else {
                @unlink((string) $path);
            }
        }
        @rmdir($dir);
    }

    private function createFile(string $path, string $content = 'test'): void
    {
        file_put_contents($this->tmpDir . '/' . $path, $content);
    }

    /** @return SplFileInfo[] */
    private function splFilesFromPaths(array $paths): array
    {
        return array_map(fn(string $p) => new SplFileInfo($p), $paths);
    }

    public function testDetectNewFilesFindsNewlyAddedFiles(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        // Initial snapshot has files a.php and b.php
        $initialFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);
        $watcher->syncFromFileList($initialFiles);

        // Add a new file c.php
        $this->createFile('c.php');
        $currentFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
            $this->tmpDir . '/c.php',
        ]);

        $newFiles = $watcher->detectNewFiles($currentFiles);

        $this->assertCount(1, $newFiles);
        $this->assertStringEndsWith('c.php', $newFiles[0]->getPathname());
    }

    public function testDetectNewFilesReturnsEmptyWhenNoNewFiles(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $files = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);
        $watcher->syncFromFileList($files);

        // Same files, no new ones
        $newFiles = $watcher->detectNewFiles($files);

        $this->assertCount(0, $newFiles);
    }

    public function testDetectDeletedFilesFindsRemovedFiles(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');
        $this->createFile('c.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $allFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
            $this->tmpDir . '/c.php',
        ]);
        $watcher->syncFromFileList($allFiles);

        // Delete c.php
        unlink($this->tmpDir . '/c.php');
        $currentFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);

        $deleted = $watcher->detectDeletedFiles($currentFiles);

        $this->assertCount(1, $deleted);
        $this->assertStringEndsWith('c.php', $deleted[0]);
    }

    public function testDetectDeletedFilesReturnsEmptyWhenNoDeletions(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $files = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);
        $watcher->syncFromFileList($files);

        // Same files, no deletions
        $deleted = $watcher->detectDeletedFiles($files);

        $this->assertCount(0, $deleted);
    }

    public function testDetectModifiedFilesFindsChangedMtime(): void
    {
        $this->createFile('a.php', 'original content');
        clearstatcache(true, $this->tmpDir . '/a.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $filePath = $this->tmpDir . '/a.php';
        $files = $this->splFilesFromPaths([$filePath]);
        $watcher->syncFromFileList($files);

        // once-S93 (deterministic, no sleep): FileWatcher's modification key is the
        // 'mtime:size' composite (src/Watch/FileWatcher.php statKey()), so an
        // explicit future mtime with unchanged size isolates the mtime leg —
        // the old sleep(1) just waited out 1-second timestamp granularity.
        $sizeBefore = filesize($filePath);
        $this->assertIsInt($sizeBefore);
        touch($filePath, time() + 10);
        clearstatcache(true, $filePath);

        $modified = $watcher->detectModifiedFiles($files);

        $this->assertCount(1, $modified);
        $this->assertStringEndsWith('a.php', $modified[0]);
        $this->assertSame($sizeBefore, filesize($filePath),
            'the change must be mtime-only, so the size leg cannot be doing the work');
    }

    public function testDetectModifiedFilesReturnsEmptyWhenUnchanged(): void
    {
        $this->createFile('a.php', 'content');
        clearstatcache();

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $filePath = $this->tmpDir . '/a.php';
        $files = $this->splFilesFromPaths([$filePath]);

        // Read mtime before syncing
        $mtimeBefore = filemtime($filePath);
        $watcher->syncFromFileList($files);

        // Immediately check - mtime shouldn't have changed
        $modified = $watcher->detectModifiedFiles($files);

        $this->assertCount(0, $modified);
    }

    public function testSyncFromFileListUpdatesSnapshot(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');
        $this->createFile('c.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        // Initial sync with a.php and b.php
        $initialFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);
        $watcher->syncFromFileList($initialFiles);

        // New file list includes all three
        $newFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
            $this->tmpDir . '/c.php',
        ]);

        // Before re-sync, detectNewFiles finds c.php
        $new = $watcher->detectNewFiles($newFiles);
        $this->assertCount(1, $new);

        // After re-sync, snapshot is updated
        $watcher->syncFromFileList($newFiles);

        // Now detectNewFiles finds nothing
        $newAfterSync = $watcher->detectNewFiles($newFiles);
        $this->assertCount(0, $newAfterSync);
    }

    public function testStopSetsRunningToFalse(): void
    {
        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $this->assertFalse($watcher->isRunning());

        // Cannot directly start watch() in unit test without event loop
        // But we can call stop() which should be safe even when not running
        $watcher->stop();

        $this->assertFalse($watcher->isRunning());
    }

    public function testStopIsIdempotent(): void
    {
        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        // Calling stop() multiple times should not cause issues
        $watcher->stop();
        $watcher->stop(); // Should not throw
        $watcher->stop(); // Should not throw

        $this->assertFalse($watcher->isRunning());
    }

    public function testPendingChangesReturnsCurrentPendingChanges(): void
    {
        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        // Initially empty
        $this->assertSame([], $watcher->pendingChanges());

        // After sync, still empty (syncFromFileList clears pending changes)
        $files = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
        ]);
        $watcher->syncFromFileList($files);
        $this->assertSame([], $watcher->pendingChanges());
    }

    public function testClearPendingChangesEmptiesTheQueue(): void
    {
        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        $watcher->clearPendingChanges();
        $this->assertSame([], $watcher->pendingChanges());
    }

    public function testDetectNewFilesWithEmptySnapshotFindsAllCurrentFiles(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        // No snapshot yet
        $currentFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);

        $newFiles = $watcher->detectNewFiles($currentFiles);

        $this->assertCount(2, $newFiles);
    }

    public function testDetectDeletedFilesWithEmptyCurrentFilesFindsAllSnapshotFiles(): void
    {
        $this->createFile('a.php');
        $this->createFile('b.php');

        $logger = new NullLogger();
        $watcher = new FileWatcher($logger, $this->tmpDir, 1.0);

        // Snapshot has files but current list is empty
        $snapshotFiles = $this->splFilesFromPaths([
            $this->tmpDir . '/a.php',
            $this->tmpDir . '/b.php',
        ]);
        $watcher->syncFromFileList($snapshotFiles);

        $deleted = $watcher->detectDeletedFiles([]);

        $this->assertCount(2, $deleted);
    }

    // ─── shell-S33: debounce coalescing, PHP filtering, no symlink follow ─────

    /**
     * Build a poll-forced watcher on an injected deterministic loop; every
     * consumer dispatch is captured into $dispatches as
     * [representativePath, representativeType, batchMap].
     *
     * @param list<array{0:string,1:FileChangeType,2:array<string,FileChangeType>}> $dispatches
     * @param list<string> $excludeGlobs the watcher's exclude view (once-S47)
     * @return array{0:FileWatcher,1:WatchTestLoop}
     */
    private function pollWatcher(array &$dispatches, ?string $root = null, array $excludeGlobs = []): array
    {
        $loop = new WatchTestLoop();
        $watcher = new FileWatcher(
            new NullLogger(),
            $root ?? $this->tmpDir,
            1.0,
            $loop,
            FileWatcher::BACKEND_POLL,
            FileWatcher::DEBOUNCE_SECONDS,
            $excludeGlobs,
        );
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatches): void {
            $dispatches[] = [$path, $type, $batch];
        });
        return [$watcher, $loop];
    }

    /**
     * Acceptance (shell-024): touch of a .txt/.md file must NOT trigger a
     * re-analysis. The flush diff enumerates through FileScanner (its
     * looksLikePhp predicate — reused, not forked), so non-PHP bytes never
     * enter the snapshot and a non-PHP burst dispatches nothing at all.
     */
    public function testNonPhpTouchesDispatchNothing(): void
    {
        $dispatches = [];
        [$watcher, $loop] = $this->pollWatcher($dispatches);

        $this->createFile('notes.txt', 'hello');
        $this->createFile('readme.md', '# hi');

        $loop->firePeriodic(); // hint only
        $loop->fireTimers();   // debounced flush: PHP-empty diff -> silent

        $this->assertSame([], $dispatches, 'non-PHP touches must not re-analyze');
        $this->assertSame([], $watcher->pendingChanges());
    }

    /**
     * Acceptance (shell-024): 5 .php files created inside one debounce
     * window produce EXACTLY ONE dispatch carrying all five (the event-
     * coalescing proof, fake backend, zero wall-clock).
     */
    public function testPhpBurstInsideWindowCoalescesIntoOneDispatch(): void
    {
        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches);

        foreach (['a.php', 'b.php', 'c.php', 'd.php', 'e.php'] as $f) {
            $this->createFile($f, "<?php\nclass X { }\n");
        }

        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(1, $dispatches);
        [$repPath, $repType, $batch] = $dispatches[0];
        $this->assertCount(5, $batch);
        $this->assertSame(FileChangeType::Created, $repType);
        $this->assertArrayHasKey($repPath, $batch);

        $paths = array_keys($batch);
        sort($paths);
        $expected = [$this->tmpDir . '/a.php', $this->tmpDir . '/b.php', $this->tmpDir . '/c.php',
                     $this->tmpDir . '/d.php', $this->tmpDir . '/e.php'];
        $this->assertSame($expected, $paths);
    }

    /**
     * After a flush, the window re-arms on the next hint: a second burst
     * is its own single dispatch (no "watch once and go deaf").
     */
    public function testFlushReArmsAndNextBurstDispatchesAgain(): void
    {
        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches);

        $this->createFile('a.php');
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches);

        $this->createFile('f.php');
        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(2, $dispatches);
        $this->assertSame([$this->tmpDir . '/f.php'], array_keys($dispatches[1][2]));
    }

    /**
     * Modified and deleted files ride the same coalesced batch with their
     * own change types (mtime nudged explicitly — no sleep, CI-deterministic).
     */
    public function testModifyAndDeleteSurfaceInBatchWithTypes(): void
    {
        $this->createFile('a.php');
        $this->createFile('gone.php');

        $dispatches = [];
        [$watcher, $loop] = $this->pollWatcher($dispatches);

        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(2, $dispatches[0][2]); // initial Created batch

        touch($this->tmpDir . '/a.php', time() + 10);
        unlink($this->tmpDir . '/gone.php');

        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(2, $dispatches);
        $batch = $dispatches[1][2];
        $this->assertSame(FileChangeType::Modified, $batch[$this->tmpDir . '/a.php']);
        $this->assertSame(FileChangeType::Deleted, $batch[$this->tmpDir . '/gone.php']);
        $this->assertCount(2, $batch);

        // The ledger accumulates across flushes — only an external
        // sync/resync clears it (a.php's Created entry was overwritten by
        // its later Modified, which is exactly the last-known-state shape
        // the old per-event backend produced).
        $pending = $watcher->pendingChanges();
        $keys = array_keys($pending);
        sort($keys);
        $this->assertSame(
            [$this->tmpDir . '/a.php', $this->tmpDir . '/gone.php'],
            $keys,
        );
        $this->assertSame(FileChangeType::Modified, $pending[$this->tmpDir . '/a.php']);
        $this->assertSame(FileChangeType::Deleted, $pending[$this->tmpDir . '/gone.php']);
    }

    /**
     * Acceptance 2 (once-S29 / php-dup-finder-once-154): unbounded churn
     * while a consumer is paused is CAPPED. The deferred ledger never
     * exceeds the coalescing ceiling, eviction is newest-wins (the two
     * OLDEST of six touched paths are the ones dropped), and the drop is
     * OBSERVABLE — a cumulative counter plus exactly one warning per
     * overflow episode. Driven on the poll backend through the injected
     * small cap (8th ctor arg), one path per flush so enumeration order
     * cannot leak into the assertion.
     */
    public function testChurnBeyondTheCapIsCappedNewestWinsWithDropNote(): void
    {
        /** @var list<string> $paths */
        $paths = [];
        $fileInfos = [];
        for ($i = 1; $i <= 6; $i++) {
            $this->createFile("c{$i}.php", "<?php\nclass C{$i} {}\n");
            $abs = $this->tmpDir . "/c{$i}.php";
            $paths[] = $abs;
            $fileInfos[] = new SplFileInfo($abs);
        }

        $loop = new WatchTestLoop();
        $logger = new RecordingLogger();
        $watcher = new FileWatcher(
            $logger,
            $this->tmpDir,
            1.0,
            $loop,
            FileWatcher::BACKEND_POLL,
            FileWatcher::DEBOUNCE_SECONDS,
            [],
            4, // test seam: cap the ledger at four paths
        );
        // A recording consumer stands in for the live leg: the ledger is
        // the WATCHER's; what the pinned Command leg does with it is
        // CommandWatchReplayTest's contract, not this pin's.
        $dispatches = [];
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatches): void {
            $dispatches[] = [$path, $type, $batch];
        });
        $watcher->syncFromFileList($fileInfos); // baseline: all six known

        // One flush per touched path — each dispatch carries exactly this
        // path, so absorption order is creation order by construction.
        $tick = time() + 10;
        foreach ($paths as $abs) {
            touch($abs, ++$tick);
            $loop->firePeriodic(); // hint
            $loop->fireTimers();   // debounced flush -> Modified {this path}
        }

        // Capped: four of six survive, and they are the four NEWEST.
        $pending = $watcher->pendingChanges();
        $this->assertCount(4, $pending);
        $this->assertSame([$paths[2], $paths[3], $paths[4], $paths[5]], array_keys($pending));
        $this->assertSame(FileChangeType::Modified, $pending[$paths[5]]);

        // Observable: cumulative drop count, and ONE note for the episode.
        $this->assertSame(2, $watcher->droppedPendingPaths());
        $this->assertCount(1, $logger->warningsContaining('deferred-window cap of 4'));

        // A rebase closes the episode: churn to the cap and past it again
        // and the note fires a SECOND time (never one per flush, never
        // silent for a fresh overflow episode).
        $watcher->clearPendingChanges();
        $this->assertSame([], $watcher->pendingChanges());
        $fill = [$paths[0], $paths[1], $paths[2], $paths[3], $paths[4]];
        foreach ($fill as $abs) {
            touch($abs, ++$tick);
            $loop->firePeriodic();
            $loop->fireTimers();
        }
        $this->assertSame(3, $watcher->droppedPendingPaths()); // {c1..c5} -> c1 evicted
        $this->assertCount(2, $logger->warningsContaining('deferred-window cap'));

        // The cap binds the LEDGER only: every window still reached the
        // consumer while the leg deferred (6 churn + 5 refills, and the
        // episode proves itself in the notes above).
        $this->assertCount(11, $dispatches);
    }

    /**
     * A re-touched path is a fresh defer: newest-wins means its slot
     * moves to the TAIL, so it is the last candidate for eviction — the
     * stalest deferred entry pays for the overflow instead.
     */
    public function testRetouchedPathMovesToTheTailAgainstEviction(): void
    {
        /** @var list<string> $paths */
        $paths = [];
        $fileInfos = [];
        for ($i = 1; $i <= 4; $i++) {
            $this->createFile("d{$i}.php", "<?php\nclass D{$i} {}\n");
            $abs = $this->tmpDir . "/d{$i}.php";
            $paths[] = $abs;
            $fileInfos[] = new SplFileInfo($abs);
        }

        $loop = new WatchTestLoop();
        $watcher = new FileWatcher(
            new NullLogger(),
            $this->tmpDir,
            1.0,
            $loop,
            FileWatcher::BACKEND_POLL,
            FileWatcher::DEBOUNCE_SECONDS,
            [],
            3, // d1..d4 churn: one eviction per overflow flush past the cap
        );
        $dispatches = [];
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatches): void {
            $dispatches[] = [$path, $type, $batch];
        });
        $watcher->syncFromFileList($fileInfos);

        $tick = time() + 10;
        // Fill to the cap with d1..d3 (no eviction AT the cap — overflow is
        // count-cap, so evicting starts only once a fourth path joins).
        foreach ([$paths[0], $paths[1], $paths[2]] as $abs) {
            touch($abs, ++$tick);
            $loop->firePeriodic();
            $loop->fireTimers();
        }
        $this->assertSame([$paths[0], $paths[1], $paths[2]], array_keys($watcher->pendingChanges()));
        $this->assertSame(0, $watcher->droppedPendingPaths());

        // d4 overflows: the OLDEST (d1) is evicted -> {d2,d3,d4}.
        touch($paths[3], ++$tick);
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([$paths[1], $paths[2], $paths[3]], array_keys($watcher->pendingChanges()));
        $this->assertSame(1, $watcher->droppedPendingPaths());

        // Re-touch d2: it moves to the TAIL ({d3,d4,d2}); the next fresh
        // path evicts d3 (oldest), keeping the just-deferred d2.
        touch($paths[1], ++$tick);
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([$paths[2], $paths[3], $paths[1]], array_keys($watcher->pendingChanges()));
        $this->assertSame(1, $watcher->droppedPendingPaths());

        // Re-touch d1 (evicted): re-added at tail -> overflow -> evict d3.
        touch($paths[0], ++$tick);
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertSame([$paths[3], $paths[1], $paths[0]], array_keys($watcher->pendingChanges()));
        $this->assertSame(2, $watcher->droppedPendingPaths());
    }

    /**
     * Acceptance (shell-024): the poll backend must not follow out-root
     * symlinks. Enumeration runs through FileScanner::scan, inheriting the
     * S20 containment posture (out-of-root links pruned before descent,
     * root-re-entry pruned, in-root links allowed — no regression, no fork).
     */
    public function testPollBackendDoesNotFollowOutRootSymlinks(): void
    {
        if (!function_exists('symlink')) {
            $this->markTestSkipped('symlink() unavailable');
        }
        $outside = $this->tmpDir . '_outside';
        mkdir($outside, 0777, true);
        $this->extraDirs[] = $outside;
        file_put_contents($outside . '/victim.php', "<?php\n");

        $this->createFile('a.php');
        symlink($outside, $this->tmpDir . '/linkdir');

        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches);

        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(1, $dispatches);
        $paths = array_keys($dispatches[0][2]);
        $this->assertSame([$this->tmpDir . '/a.php'], $paths);

        // A real change under the linked tree must stay invisible: the
        // out-of-root link is pruned, so victim.php is never enumerated.
        touch($outside . '/victim.php', time() + 10);
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches);

        // In-root symlink to an in-root file still surfaces (S20 posture).
        symlink($this->tmpDir . '/a.php', $this->tmpDir . '/mirror.php');
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(2, $dispatches);
        $this->assertSame([$this->tmpDir . '/mirror.php'], array_keys($dispatches[1][2]));
    }

    /**
     * resync() rebases on the watcher's OWN enumeration, so a caller-side
     * list shaped differently (WatchRunner's excluded pipeline list) can
     * no longer poison the snapshot into re-firing phantom Created events.
     */
    public function testResyncUsesWatcherEnumeration(): void
    {
        $this->createFile('a.php');

        $dispatches = [];
        [$watcher, $loop] = $this->pollWatcher($dispatches);

        // Poison: a caller-shaped sync forgets a.php entirely…
        $watcher->syncFromFileList([]);

        // …but resync() re-adopts the watcher's own walk: a.php is known,
        // the next flush sees no change and stays silent.
        $watcher->resync();
        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertSame([], $dispatches);
    }

    /**
     * stop() cancels the armed debounce timer and neuters the consumer:
     * a hint in flight never dispatches into a torn-down watcher.
     */
    public function testStopCancelsArmedFlush(): void
    {
        $dispatches = [];
        [$watcher, $loop] = $this->pollWatcher($dispatches);

        $this->createFile('a.php');
        $loop->firePeriodic(); // arms the flush timer

        $watcher->stop();

        $loop->fireTimers(); // cancelled -> must not fire
        $this->assertSame([], $dispatches);
        $this->assertFalse($watcher->isRunning());
    }

    public function testUnknownBackendIsRefusedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FileWatcher(new NullLogger(), $this->tmpDir, 1.0, null, 'kitty');
    }

    public function testDebounceConstantLandsInTheSuggestedBand(): void
    {
        // shell-024 named 150–500 ms; the chosen tunable must stay inside.
        $this->assertGreaterThanOrEqual(0.15, FileWatcher::DEBOUNCE_SECONDS);
        $this->assertLessThanOrEqual(0.5, FileWatcher::DEBOUNCE_SECONDS);
    }

    // ─── shell-S33 fix r1: mask membership + arm-once window pins (L-1, N-1) ──

    /**
     * L-1: INOTIFY_MASK membership must be behaviorally pinned, not ride on
     * phpstan's orphaned-const lint (the 77cd9a2 regression — IN_DELETE
     * dropping out of the mask — measured GREEN in the review battery).
     * ext-inotify is not loadable in this environment, so the pin covers
     * the two environment-independent halves of the contract: (1) the
     * class-local wake bits hold their canonical Linux inotify values and
     * the mask admits every one of them (a missing bit means that event
     * class can never wake the debounce), with a live-extension
     * cross-check when one happens to be loaded; (2) the hint an
     * IN_DELETE wake would feed produces — through the same hint → flush →
     * diff chain the inotify backend runs — a Deleted classification.
     */
    public function testInotifyMaskWakesOnDeleteAndFlushClassifiesDeleted(): void
    {
        $ref = new \ReflectionClass(FileWatcher::class);
        $mask = $ref->getReflectionConstant('INOTIFY_MASK')->getValue();
        $this->assertIsInt($mask);

        $canonical = [
            'IN_MODIFY' => 2,
            // shell-S11: the MOVED pair is now labelled the way the kernel
            // and ext-inotify define them (previously each row carried the
            // other's value — inert while both bits only rode the union
            // mask, load-bearing the moment the adoption gate branches on
            // IN_MOVED_TO). The live-extension cross-check below is what
            // caught the drift wherever ext-inotify is loaded.
            'IN_MOVED_TO' => 128,
            'IN_MOVED_FROM' => 64,
            'IN_CREATE' => 256,
            'IN_DELETE' => 512,
            // once-S47 (php-dup-finder-once-094): the self-destroy pair —
            // without either bit in the mask the wd map could never drain.
            'IN_DELETE_SELF' => 1024,
            'IN_IGNORED' => 32768,
        ];
        foreach ($canonical as $name => $value) {
            $bit = $ref->getReflectionConstant($name)->getValue();
            $this->assertSame($value, $bit, "FileWatcher::{$name} must hold the canonical inotify bit");
            $this->assertNotSame(0, $mask & $bit, "INOTIFY_MASK must admit {$name} or that event class never wakes the watcher");
            if (defined($name)) {
                $this->assertSame(constant($name), $bit, "class-local {$name} drifted from the loaded inotify extension");
            }
        }

        // Behavioural half: an rm of a watched PHP file, hinted exactly as
        // an IN_DELETE wake would hint, classifies as Deleted at flush.
        $this->createFile('a.php');
        $this->createFile('gone.php');

        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches);
        $loop->firePeriodic();
        $loop->fireTimers(); // seed snapshot with both files

        unlink($this->tmpDir . '/gone.php');
        $loop->firePeriodic(); // the hint an IN_DELETE wake produces
        $loop->fireTimers();   // flush decides the truth

        $this->assertCount(2, $dispatches);
        $batch = $dispatches[1][2];
        $this->assertSame([$this->tmpDir . '/gone.php'], array_keys($batch));
        $this->assertSame(FileChangeType::Deleted, $batch[$this->tmpDir . '/gone.php']);
    }

    /**
     * N-1: the debounce window is ONE armed one-shot per burst. The
     * production cost guarantee ("thousands of events → one walk per
     * window, not one per event") rests on noteChangeHint()'s
     * flushTimer-exists short-circuit; before this pin, a dispatch-at-hint
     * mutation tripped only testStopCancelsArmedFlush incidentally. No test
     * fired 2+ hints before firing timers — now one does, and asserts the
     * pending-timer count directly.
     */
    public function testSecondHintInsideWindowDoesNotArmSecondTimer(): void
    {
        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches);

        $this->createFile('a.php');
        $loop->firePeriodic(); // arms the window
        $loop->firePeriodic(); // merges into the open window …
        $loop->firePeriodic(); // … however many hints arrive

        $this->assertSame(1, $loop->countPendingOneShots(), 'hints inside an open window must not stack timers');

        $loop->fireTimers();
        $this->assertCount(1, $dispatches, 'one window = one dispatch');
        $this->assertSame(0, $loop->countPendingOneShots());

        // After expiry the window is re-armable, still singly.
        $loop->firePeriodic();
        $this->assertSame(1, $loop->countPendingOneShots());
    }

    // ─── once-S47: size-aware poll key, exclude-honoring view, recursive setup ──

    /**
     * once-094 (A-06/XP-06): the poll key carries SIZE, not just mtime.
     * A rewrite that lands within the same second but moves bytes
     * (exFAT/FAT cards, editor fsync races — mtime re-pinned to the exact
     * original to force the resolution edge deterministically, zero
     * sleep) must classify as Modified. Mutation: drop the size term from
     * statKey() and this dispatch vanishes.
     */
    public function testSameSecondResizeCountsAsModified(): void
    {
        $this->createFile('a.php', 'short');
        $mtime = filemtime($this->tmpDir . '/a.php');

        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches);

        $loop->firePeriodic();
        $loop->fireTimers(); // seed snapshot at 'short' bytes
        $this->assertCount(1, $dispatches);

        $this->createFile('a.php', 'much longer content now');
        touch($this->tmpDir . '/a.php', (int)$mtime);
        clearstatcache();

        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(2, $dispatches);
        $batch = $dispatches[1][2];
        $this->assertSame([$this->tmpDir . '/a.php'], array_keys($batch));
        $this->assertSame(FileChangeType::Modified, $batch[$this->tmpDir . '/a.php']);
    }

    /**
     * once-086: the poll backend enumerates under Config::exclude. An
     * excluded tree enters neither the Created batch nor later diffs —
     * churn under vendor/ must never re-analyze.
     */
    public function testPollBackendHonorsExcludes(): void
    {
        mkdir($this->tmpDir . '/vendor/pkg', 0777, true);
        $this->createFile('a.php');
        file_put_contents($this->tmpDir . '/vendor/pkg/loaded.php', "<?php\n");

        $dispatches = [];
        [, $loop] = $this->pollWatcher($dispatches, null, ['**/vendor/**']);

        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(1, $dispatches);
        $this->assertSame([$this->tmpDir . '/a.php'], array_keys($dispatches[0][2]),
            'the excluded tree must not enter the Created batch');

        touch($this->tmpDir . '/vendor/pkg/loaded.php', time() + 10);
        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches, 'an edit under an excluded dir must not wake a dispatch');
    }

    /**
     * once-S47: a mid-life view swap (WatchRunner's per-dispatch
     * applyExcludes posture) rebases the snapshot on the NEW view, so the
     * next flush dispatches nothing — a stale vendor key left behind would
     * otherwise surface as a phantom Deleted batch.
     */
    public function testApplyExcludesRebasesWithoutPhantomDeletions(): void
    {
        mkdir($this->tmpDir . '/vendor', 0777, true);
        $this->createFile('a.php');
        file_put_contents($this->tmpDir . '/vendor/v.php', "<?php\n");

        $dispatches = [];
        [$watcher, $loop] = $this->pollWatcher($dispatches); // glob-free start

        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(2, $dispatches[0][2]); // both files known

        $watcher->applyExcludes(['**/vendor/**']);

        $loop->firePeriodic();
        $loop->fireTimers();
        $this->assertCount(1, $dispatches,
            'the excludes swap itself must fabricate no Deleted for the just-excluded file');
        // applyExcludes rebases through resync(): the tracked view AND the
        // accumulated ledger speak the new exclude view from that moment.
        $this->assertSame([], $watcher->pendingChanges());
    }

    /**
     * once-051: the inotify wake set is RECURSIVE. The setup walk returns
     * every existing watchable directory — including pre-existing empty
     * ones (an edit inside them never fires an event unless the directory
     * itself is watched: the finding's core asymmetry) — while honoring
     * the exclude view and never descending a symlink (shell-006 posture;
     * the ancestor-pointing link pair doubles as the once-094 symlink-loop
     * fixture: with link descent the walk would not terminate).
     */
    public function testCollectInotifySetupDirsIsRecursiveExcludeAwareAndLinkSafe(): void
    {
        mkdir($this->tmpDir . '/src/Deep/Deeper', 0777, true);
        mkdir($this->tmpDir . '/src/Empty');
        mkdir($this->tmpDir . '/vendor/pkg', 0777, true);
        $this->createFile('src/Deep/Deeper/leaf.php');
        file_put_contents($this->tmpDir . '/vendor/pkg/loaded.php', "<?php\n");

        $outside = $this->tmpDir . '_loopoutside';
        mkdir($outside . '/inner', 0777, true);
        $this->extraDirs[] = $outside;
        symlink($this->tmpDir, $outside . '/inner/back'); // ancestor-pointing
        symlink($outside, $this->tmpDir . '/looplink');   // link into the loop

        $watcher = new FileWatcher(
            new NullLogger(), $this->tmpDir, 1.0, null,
            FileWatcher::BACKEND_POLL, FileWatcher::DEBOUNCE_SECONDS, ['**/vendor/**'],
        );
        $collect = new \ReflectionMethod(FileWatcher::class, 'collectInotifySetupDirs');

        /** @var list<string> $dirs */
        $dirs = $collect->invoke($watcher);
        $rel = array_map(fn(string $d): string => substr($d, strlen($this->tmpDir) + 1), $dirs);
        sort($rel);

        $this->assertContains('src', $rel);
        $this->assertContains('src/Deep', $rel);
        $this->assertContains('src/Deep/Deeper', $rel, 'a nested directory holding a watched file must be watched (once-051)');
        $this->assertContains('src/Empty', $rel, 'a pre-existing EMPTY directory must be watched too — its first new file has no other wake source');
        $this->assertNotContains('vendor', $rel);
        $this->assertNotContains('vendor/pkg', $rel);
        $this->assertNotContains('looplink', $rel, 'never watch through a symlink');
        foreach ($rel as $r) {
            $this->assertStringNotContainsString('inner', $r, 'the symlink loop must never be descended');
        }
    }

    /**
     * once-094: the setup walk catches UnexpectedValueException PER
     * DIRECTORY (the scanner's fail-soft posture): a branch that cannot
     * be listed is not watchable and loses its own subtree, the walk
     * continues, nothing escapes. Mutation: delete the catch and this
     * test dies with the raw SPL throw.
     */
    public function testUnreadableBranchNeverKillsSetupWalk(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-000 directory stays readable');
        }
        mkdir($this->tmpDir . '/locked/hidden', 0777, true);
        mkdir($this->tmpDir . '/ok');
        $this->createFile('ok/fine.php');
        chmod($this->tmpDir . '/locked', 0000);

        $watcher = new FileWatcher(new NullLogger(), $this->tmpDir, 1.0);
        $collect = new \ReflectionMethod(FileWatcher::class, 'collectInotifySetupDirs');
        try {
            /** @var list<string> $dirs */
            $dirs = $collect->invoke($watcher); // must NOT throw
            $this->assertContains($this->tmpDir . '/ok', $dirs, 'the walk continues past the unreadable branch');
            $this->assertNotContains($this->tmpDir . '/locked', $dirs);
            $this->assertNotContains($this->tmpDir . '/locked/hidden', $dirs);
        } finally {
            chmod($this->tmpDir . '/locked', 0755);
        }
    }

    /**
     * once-094 (A-07): the wd bookkeeping DRAINS on the kernel's
     * self-destroy events instead of growing across rm -rf churn.
     * Extension-independent: the drain logic is driven through the
     * reflection seam with a synthetic batch (the plan's "assert count").
     */
    public function testWdMapDrainsOnSelfDestroyEvents(): void
    {
        $ref = new \ReflectionClass(FileWatcher::class);
        $deleteSelf = $ref->getReflectionConstant('IN_DELETE_SELF')->getValue();
        $ignored = $ref->getReflectionConstant('IN_IGNORED')->getValue();
        $modify = $ref->getReflectionConstant('IN_MODIFY')->getValue();

        $watcher = new FileWatcher(new NullLogger(), $this->tmpDir, 1.0, new WatchTestLoop(), FileWatcher::BACKEND_POLL);
        $map = $ref->getProperty('wdToPath');
        $map->setValue($watcher, [5 => $this->tmpDir, 7 => $this->tmpDir . '/gone', 9 => $this->tmpDir . '/src']);

        $process = new \ReflectionMethod(FileWatcher::class, 'processInotifyEvents');
        $process->invoke($watcher, [
            ['wd' => 5, 'mask' => $modify, 'name' => 'keep.php'],   // ordinary wake: untouched
            ['wd' => 7, 'mask' => $deleteSelf, 'name' => ''],        // rm -rf: dir self-destroyed
            ['wd' => 7, 'mask' => $ignored, 'name' => ''],           // kernel goodbye for that wd
        ]);

        $this->assertSame(
            [5 => $this->tmpDir, 9 => $this->tmpDir . '/src'],
            $map->getValue($watcher),
            'IN_DELETE_SELF/IN_IGNORED must retire the map entry the kernel retired',
        );

        // A repeated (already-drained) ignored event is clean, not fatal.
        $process->invoke($watcher, [['wd' => 7, 'mask' => $ignored, 'name' => '']]);
        $this->assertCount(2, $map->getValue($watcher));
    }

    /**
     * once-086: the new-directory watch decision honors BOTH the exclude
     * view and the no-symlink posture (the IN_CREATE arm of
     * processInotifyEvents funnels through this predicate).
     */
    public function testNewDirectoryWatchHonorsExcludesAndLinks(): void
    {
        mkdir($this->tmpDir . '/newok');
        mkdir($this->tmpDir . '/vendorX');
        $outside = $this->tmpDir . '_ext';
        mkdir($outside, 0777, true);
        $this->extraDirs[] = $outside;
        symlink($outside, $this->tmpDir . '/linked');

        $watcher = new FileWatcher(
            new NullLogger(), $this->tmpDir, 1.0, null,
            FileWatcher::BACKEND_POLL, FileWatcher::DEBOUNCE_SECONDS, ['**/vendor*/**'],
        );
        $child = new \ReflectionMethod(FileWatcher::class, 'inotifyWatchableChild');

        $this->assertTrue((bool)$child->invoke($watcher, $this->tmpDir, 'newok'));
        $this->assertFalse((bool)$child->invoke($watcher, $this->tmpDir, 'vendorX'),
            'a new dir under the exclude view must never earn a watch');
        $this->assertFalse((bool)$child->invoke($watcher, $this->tmpDir, 'linked'),
            'never watch through a symlink (shell-006 posture)');
        $this->assertFalse((bool)$child->invoke($watcher, $this->tmpDir, 'nosuch'));
        $this->assertFalse((bool)$child->invoke($watcher, $this->tmpDir, ''));
    }

    /**
     * Shared-resource fence from the plan ("fd-leak fence in test
     * teardown", once-086 A-05): twenty real inotify start/stop cycles
     * must leave the descriptor table exactly as they found it. Measured
     * only where the extension exists (the drain logic itself is pinned
     * extension-independently above).
     */
    public function testInotifyStartStopLeavesNoFileDescriptorBehind(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }
        mkdir($this->tmpDir . '/sub', 0777, true);
        $this->createFile('sub/a.php');

        $before = $this->countOpenFds();
        for ($i = 0; $i < 20; $i++) {
            $watcher = new FileWatcher(new NullLogger(), $this->tmpDir, 1.0, new WatchTestLoop(), FileWatcher::BACKEND_INOTIFY);
            $watcher->watch(static function (): void {});
            $watcher->stop();
        }

        $this->assertSame($before, $this->countOpenFds(),
            'every fd acquired by the inotify start path must be released by stop()');
    }

    private function countOpenFds(): int
    {
        $fds = glob('/proc/self/fd/*') ?: [];
        clearstatcache();
        return count($fds);
    }

    // ─── once-S31: loop survival — one throw cannot kill the watch loop ───────

    /**
     * once-055 acceptance: the debounced flush dispatches the consumer
     * from inside a loop-registered timer callback (FileWatcher.php
     * :439-442). A throwing consumer must degrade to ONE logged note, the
     * watcher must stay running, and the NEXT event must still dispatch —
     * React's Loop::run() (here: the fake's fire methods, which let a
     * throw escape exactly as the real loop does) survives.
     * Mutation: unwrap the flush-timer callback in noteChangeHint() and
     * the RuntimeException escapes fireTimers() before the survival
     * asserts can run.
     */
    public function testThrowingFlushConsumerDegradesToNoteAndNextEventStillDispatches(): void
    {
        $logger = new RecordingLogger();
        $loop = new WatchTestLoop();
        /** @var list<list<string>> $dispatchedBatches */
        $dispatchedBatches = [];

        $watcher = new FileWatcher(
            $logger, $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_POLL, FileWatcher::DEBOUNCE_SECONDS,
        );
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatchedBatches): void {
            $dispatchedBatches[] = array_keys($batch);
            if (count($dispatchedBatches) === 1) {
                throw new \RuntimeException('consumer exploded');
            }
        });

        $this->createFile('a.php');
        $loop->firePeriodic();
        $loop->fireTimers(); // pre-fix: RuntimeException escapes here — Loop::run dies

        $this->assertCount(1, $dispatchedBatches, 'the poisoned window still reached the consumer');
        $this->assertSame([$this->tmpDir . '/a.php'], $dispatchedBatches[0]);
        $this->assertTrue($watcher->isRunning(), 'a dead dispatch must not stop the watcher');

        $notes = $logger->warningsContaining('debounce flush');
        $this->assertCount(1, $notes, 'exactly one note per degraded window');
        $this->assertStringContainsString('RuntimeException', $notes[0]);
        $this->assertStringContainsString('consumer exploded', $notes[0]);

        // The proof: the loop is alive — a second change still dispatches.
        $this->createFile('b.php');
        $loop->firePeriodic();
        $loop->fireTimers();

        $this->assertCount(2, $dispatchedBatches);
        $this->assertSame([$this->tmpDir . '/b.php'], $dispatchedBatches[1]);
        $this->assertCount(1, $logger->warningsContaining('debounce flush'),
            'the survived second window dispatched, it did not note');
    }

    /**
     * once-055, poll-tick edge (FileWatcher.php :710-712): the periodic
     * callback is loop-registered user code like every other edge — any
     * throw escaping its body (here driven through the refused-arming
     * seam, standing in for whatever the tick body can hit) degrades to a
     * note, the tick stays registered, and the next hint arms the window
     * normally.
     * Mutation: unwrap the poll-tick callback in startPolling() and the
     * RuntimeException escapes firePeriodic().
     */
    public function testPollTickSurvivesInternalThrowAndNextHintStillArmsWindow(): void
    {
        $logger = new RecordingLogger();
        $loop = new WatchTestLoop();
        /** @var list<list<string>> $dispatchedBatches */
        $dispatchedBatches = [];

        $watcher = new FileWatcher(
            $logger, $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_POLL, FileWatcher::DEBOUNCE_SECONDS,
        );
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatchedBatches): void {
            $dispatchedBatches[] = array_keys($batch);
        });

        $loop->refuseTimerArming = true;
        $loop->firePeriodic(); // the tick's hint-arming throws — guard must swallow it
        $loop->refuseTimerArming = false;

        $this->assertTrue($watcher->isRunning(), 'a throwing tick must not stop the watcher');
        $notes = $logger->warningsContaining('poll tick');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('timer arming refused', $notes[0]);

        // A tick that died mid-arm leaves no phantom timer...
        $this->assertSame(0, $loop->countPendingOneShots());

        // ...and the next tick completes the full hint -> window -> dispatch cycle.
        $this->createFile('a.php');
        $loop->firePeriodic();
        $this->assertSame(1, $loop->countPendingOneShots());
        $loop->fireTimers();

        $this->assertCount(1, $dispatchedBatches);
        $this->assertSame([$this->tmpDir . '/a.php'], $dispatchedBatches[0]);
    }

    /**
     * once-055, inotify edge (FileWatcher.php :650-657): a throw INSIDE
     * the read listener degrades to a note and the stream stays armed;
     * the consumer throw that rides the window armed FROM that listener
     * degrades at the flush timer; a later wake still classifies and
     * dispatches. Whole chain runs on real kernel events through the fake
     * loop — zero wall-clock, same convention as the fd fence.
     * Mutation: unwrap the read callback in startInotify() and the
     * refused-arming RuntimeException escapes fireReadStream().
     */
    public function testInotifyReadChainSurvivesThrowsAndSecondWakeDispatches(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }

        $logger = new RecordingLogger();
        $loop = new WatchTestLoop();
        /** @var list<list<string>> $dispatchedBatches */
        $dispatchedBatches = [];

        $watcher = new FileWatcher(
            $logger, $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_INOTIFY, FileWatcher::DEBOUNCE_SECONDS,
        );
        $watcher->watch(function (string $path, FileChangeType $type, array $batch = []) use (&$dispatchedBatches): void {
            $dispatchedBatches[] = array_keys($batch);
            if (count($dispatchedBatches) === 1) {
                throw new \RuntimeException('consumer exploded mid-inotify');
            }
        });

        try {
            // (1) A throw inside the read-listener body: note, not death.
            $this->createFile('a.php');
            $loop->refuseTimerArming = true;
            $loop->fireReadStream(); // real IN_CREATE wake -> noteChangeHint -> throw
            $loop->refuseTimerArming = false;

            $this->assertTrue($watcher->isRunning(), 'a throwing wake leg must not stop the watcher');
            $notes = $logger->warningsContaining('inotify read');
            $this->assertCount(1, $notes);
            $this->assertStringContainsString('timer arming refused', $notes[0]);

            // (2) A later wake arms the window normally; the flush dispatch
            // explodes in the consumer and degrades at the flush guard.
            $this->createFile('x.php');
            $loop->fireReadStream();
            $loop->fireTimers(); // dispatch #1 (a.php + x.php Created) -> throw -> note

            $this->assertCount(1, $dispatchedBatches);
            $this->assertSame(
                [$this->tmpDir . '/a.php', $this->tmpDir . '/x.php'],
                $dispatchedBatches[0],
            );
            $this->assertCount(1, $logger->warningsContaining('debounce flush'),
                'the consumer throw noted once at the flush edge');

            // (3) The chain recovered: a third wake still classifies and dispatches.
            $this->createFile('b.php');
            $loop->fireReadStream();
            $loop->fireTimers();

            $this->assertCount(2, $dispatchedBatches);
            $this->assertSame([$this->tmpDir . '/b.php'], $dispatchedBatches[1],
                'the post-throw window diffs against the pre-dispatch rebase — only b.php is new');
        } finally {
            $watcher->stop();
        }
    }

    // ─── shell-S11: adoption of directories moved INTO the tree ───────────────

    /**
     * @return array<int,string> the live kernel watch set (wd => path)
     */
    private function wdMap(FileWatcher $watcher): array
    {
        $map = (new \ReflectionClass(FileWatcher::class))->getProperty('wdToPath');
        /** @var array<int,string> $value */
        $value = $map->getValue($watcher);
        return $value;
    }

    /**
     * shell-S11 acceptance 2 — the whole finding (php-dup-finder-shell-010):
     * a same-fs rename(2) lands a POPULATED directory inside the watched
     * root. The kernel reports the arrival exactly once (IN_MOVED_TO on the
     * destination parent), so before this step the moved-in subtree carried
     * no watch at all and every edit inside it stayed dark until a poll
     * tick's rescan. Posture: edits below a moved-in directory wake through
     * the adopted watches alone — zero rescan, bounded window.
     */
    public function testDirectoryMovedIntoTreeIsAdoptedWithoutRescan(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }

        $loop = new WatchTestLoop();
        /** @var list<array{0:string,1:FileChangeType,2:array<string,FileChangeType>}> $dispatches */
        $dispatches = [];
        $watcher = new FileWatcher(
            new NullLogger(), $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_INOTIFY, FileWatcher::DEBOUNCE_SECONDS,
        );
        $watcher->watch(static function (string $path, FileChangeType $type, array $batch = []) use (&$dispatches): void {
            $dispatches[] = [$path, $type, $batch];
        });

        try {
            $leaf = $this->tmpDir . '/incoming/inner/deep/leaf.php';

            // Stage a populated tree OUTSIDE the root, then move it in with
            // one same-fs rename (both trees live under sys_get_temp_dir()).
            $outside = $this->tmpDir . '_incoming';
            mkdir($outside . '/inner/deep', 0777, true);
            file_put_contents($outside . '/inner/deep/leaf.php', "<?php // staged\n");
            $this->extraDirs[] = $outside;
            rename($outside, $this->tmpDir . '/incoming');

            $loop->fireReadStream(); // drain the single IN_MOVED_TO wake
            $loop->fireTimers();     // window flush: the tree becomes known

            $this->assertCount(1, $dispatches);
            $this->assertSame([$leaf], array_keys($dispatches[0][2]));
            $this->assertSame(FileChangeType::Created, $dispatches[0][2][$leaf]);

            // Acceptance 1 by observation: the kernel named only the top
            // directory, so every watch below it came from the adoption walk.
            $watched = array_values($this->wdMap($watcher));
            $this->assertContains($this->tmpDir . '/incoming', $watched);
            $this->assertContains($this->tmpDir . '/incoming/inner', $watched,
                'a pre-existing nested directory inside the moved-in subtree must be watched at adoption time');
            $this->assertContains($this->tmpDir . '/incoming/inner/deep', $watched);

            // Acceptance 2: an edit inside the adopted subtree wakes — the
            // ONLY possible event source here is the kernel watch minted by
            // the walk (no firePeriodic, no rescan).
            file_put_contents($leaf, "<?php // edited after the move\n");

            $loop->fireReadStream(); // pre-fix: zero events, window never arms
            $loop->fireTimers();

            $this->assertCount(2, $dispatches,
                'the edit below the moved-in directory must reach the consumer within the bounded window');
            $this->assertSame([$leaf], array_keys($dispatches[1][2]));
            $this->assertSame(FileChangeType::Modified, $dispatches[1][2][$leaf],
                'a pre-existing file edited after the move is Modified, not Created');
        } finally {
            $watcher->stop();
        }
    }

    /**
     * shell-S11 acceptance 1 (the IN_CREATE leg of the same gate): a deep
     * branch created at once (mkdir -p) after startup produces ONE kernel
     * event for its top entry — adoption must walk the rest immediately,
     * consistent with the start-time collectInotifySetupDirs() set. The
     * end-to-end leg: a later file write at the deepest level wakes with
     * zero rescan.
     */
    public function testDirectoryCreatedAtDepthIsWalkedIntoWatchesAtAdoptionTime(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }

        $loop = new WatchTestLoop();
        /** @var list<array<string,FileChangeType>> $batches */
        $batches = [];
        $watcher = new FileWatcher(
            new NullLogger(), $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_INOTIFY, FileWatcher::DEBOUNCE_SECONDS,
        );
        $watcher->watch(static function (string $path, FileChangeType $type, array $batch = []) use (&$batches): void {
            $batches[] = $batch;
        });

        try {
            // Root watched at start; this branch appears while the loop idles.
            mkdir($this->tmpDir . '/incoming/inner/deep', 0777, true);

            $loop->fireReadStream(); // the single IN_CREATE|IN_ISDIR wake
            $loop->fireTimers();     // flush rebases the snapshot on the tree

            $watched = array_values($this->wdMap($watcher));
            $this->assertContains($this->tmpDir . '/incoming/inner', $watched,
                'grandchildren of an adopted directory cannot be reached later without a watch minted now');
            $this->assertContains($this->tmpDir . '/incoming/inner/deep', $watched);

            $fresh = $this->tmpDir . '/incoming/inner/deep/new.php';
            file_put_contents($fresh, "<?php\n");

            $loop->fireReadStream();
            $loop->fireTimers();

            $this->assertCount(1, $batches, 'the created tree itself dispatched nothing (no PHP inside yet)');
            $this->assertSame([$fresh], array_keys($batches[0]));
            $this->assertSame(FileChangeType::Created, $batches[0][$fresh]);
        } finally {
            $watcher->stop();
        }
    }

    /**
     * shell-S11 fd-hygiene half: adoption re-runs through the SAME watch
     * path as setup, so it must be idempotent — an already-watched inode
     * earns exactly one kernel watch (the same wd) no matter how many
     * events or overlapping walks name it, and the map never grows a
     * second entry for one directory.
     */
    public function testReAdoptionIsIdempotentAndNeverDuplicatesWatches(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }

        $loop = new WatchTestLoop();
        $watcher = new FileWatcher(
            new NullLogger(), $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_INOTIFY, FileWatcher::DEBOUNCE_SECONDS,
        );
        $watcher->watch(static function (): void {});

        try {
            mkdir($this->tmpDir . '/incoming/inner', 0777, true);
            $adopt = new \ReflectionMethod(FileWatcher::class, 'adoptInotifySubtree');

            $adopt->invoke($watcher, $this->tmpDir . '/incoming');
            $afterFirst = $this->wdMap($watcher);
            $adopt->invoke($watcher, $this->tmpDir . '/incoming'); // duplicate namesake walk
            $adopt->invoke($watcher, $this->tmpDir . '/incoming/inner'); // overlapping subtree
            $afterAll = $this->wdMap($watcher);

            $this->assertCount(count($afterFirst), $afterAll,
                'no re-adoption may grow the watch set');
            $paths = array_values($afterAll);
            $this->assertSame(count($paths), count(array_unique($paths)),
                'one directory must hold at most one map entry');

            // The top directory adopted twice onto an existing watch must
            // also self-heal its map path (same inode => same wd => fresh
            // path recorded), never a stale duplicate: exactly one entry
            // names 'incoming'.
            $topEntries = array_keys(array_filter(
                $afterAll,
                fn(string $p): bool => $p === $this->tmpDir . '/incoming',
            ));
            $this->assertCount(1, $topEntries);
        } finally {
            $watcher->stop();
        }
    }

    /**
     * shell-S11 leak fence (the adoption entries ride the same drain): a
     * churn cycle that adopts a fresh subtree EVERY round must leave the
     * descriptor table exactly where it found it — stop() retires adopted
     * watches with the same rm_watch sweep as setup watches.
     */
    public function testAdoptionChurnLeavesNoFileDescriptorBehind(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }

        mkdir($this->tmpDir . '/seed/branch', 0777, true);

        $before = $this->countOpenFds();
        for ($i = 0; $i < 20; $i++) {
            $loop = new WatchTestLoop();
            $watcher = new FileWatcher(
                new NullLogger(), $this->tmpDir, 1.0, $loop,
                FileWatcher::BACKEND_INOTIFY, FileWatcher::DEBOUNCE_SECONDS,
            );
            $watcher->watch(static function (): void {});

            // New subtree appears mid-life, then a real wake adopts it.
            mkdir($this->tmpDir . '/incoming' . $i . '/inner', 0777, true);
            $loop->fireReadStream();
            $loop->fireTimers();
            $watcher->stop();
        }

        $this->assertSame($before, $this->countOpenFds(),
            'watches minted by the adoption walk must be released by stop() like setup watches');
    }

    /**
     * shell-S11 posture preservation: the adoption gate reuses the SAME
     * watchability predicate as the start walk and the IN_CREATE leg, so a
     * moved-in directory under the exclude view stays unwatched and dark —
     * no wake, no map entry, no dispatch.
     */
    public function testMovedInExcludedDirectoryIsNeverAdopted(): void
    {
        if (!function_exists('inotify_init')) {
            $this->markTestSkipped('ext-inotify unavailable in this build');
        }

        $loop = new WatchTestLoop();
        /** @var list<array<string,FileChangeType>> $batches */
        $batches = [];
        $watcher = new FileWatcher(
            new NullLogger(), $this->tmpDir, 1.0, $loop,
            FileWatcher::BACKEND_INOTIFY, FileWatcher::DEBOUNCE_SECONDS, ['**/trash*/**'],
        );
        $watcher->watch(static function (string $path, FileChangeType $type, array $batch = []) use (&$batches): void {
            $batches[] = $batch;
        });

        try {
            $outside = $this->tmpDir . '_trashX';
            mkdir($outside . '/data', 0777, true);
            file_put_contents($outside . '/data/hidden.php', "<?php\n");
            $this->extraDirs[] = $outside;
            rename($outside, $this->tmpDir . '/trashX');

            $loop->fireReadStream(); // the move wake (gate sees the exclude verdict)
            $loop->fireTimers();     // flush: the excluded tree is not enumerable

            foreach (array_values($this->wdMap($watcher)) as $watchedPath) {
                $this->assertStringNotContainsString('trashX', $watchedPath,
                    'an excluded directory must never earn a kernel watch (once-086 posture)');
            }
            $this->assertSame([], $batches,
                'the excluded move-in fabricates no dispatch — the diff finds nothing to report');

            file_put_contents($this->tmpDir . '/trashX/data/hidden.php', "<?php // edit\n");
            $loop->fireReadStream(); // still dark: no watch under it
            $loop->fireTimers();
            $this->assertSame([], $batches);
        } finally {
            $watcher->stop();
        }
    }
}

/**
 * Deterministic LoopInterface double: production code only schedules
 * one-shot timers, periodic timers and stream reads here, and the test
 * fires them by hand — watch mode stays CI-safe with zero wall-clock
 * dependence (plan: "CI-safe tests only via injected clocks").
 */
final class WatchTestTimer implements TimerInterface
{
    public bool $cancelled = false;

    /** @param callable $callback */
    public function __construct(
        private readonly float $interval,
        private $callback,
        private readonly bool $periodic,
    ) {}

    public function getInterval(): float
    {
        return $this->interval;
    }

    /** @return callable */
    public function getCallback()
    {
        return $this->callback;
    }

    public function isPeriodic(): bool
    {
        return $this->periodic;
    }
}

final class WatchTestLoop implements LoopInterface
{
    /** @var list<WatchTestTimer> */
    private array $oneShot = [];

    /** @var list<WatchTestTimer> */
    private array $periodic = [];

    /** @var list<array{0:mixed,1:callable}> stream/listener pairs captured by addReadStream */
    private array $readStreams = [];

    /**
     * once-S31 seam: when true, addTimer() throws instead of arming — the
     * only way to make a loop-callback body fail from the OUTSIDE without
     * reaching into private collaborators, standing in for whatever the
     * real loop's bookkeeping can hit mid-callback.
     */
    public bool $refuseTimerArming = false;

    public function firePeriodic(): void
    {
        foreach ($this->periodic as $timer) {
            if (!$timer->cancelled) {
                ($timer->getCallback())();
            }
        }
    }

    /** Fire all armed one-shot timers once (then forget them, like a real loop). */
    public function fireTimers(): void
    {
        $due = $this->oneShot;
        $this->oneShot = [];
        foreach ($due as $timer) {
            if (!$timer->cancelled) {
                ($timer->getCallback())();
            }
        }
    }

    /**
     * once-S31: fire the n-th captured read listener the way React does —
     * with the stream as its argument.
     */
    public function fireReadStream(int $index = 0): void
    {
        [$stream, $listener] = $this->readStreams[$index];
        ($listener)($stream);
    }

    /** One-shot timers currently armed (not yet fired, not cancelled). */
    public function countPendingOneShots(): int
    {
        return count($this->oneShot);
    }

    public function addTimer($interval, $callback): TimerInterface
    {
        if ($this->refuseTimerArming) {
            throw new \RuntimeException('WatchTestLoop: timer arming refused (once-S31 seam)');
        }
        $timer = new WatchTestTimer((float)$interval, $callback, false);
        $this->oneShot[] = $timer;
        return $timer;
    }

    public function addPeriodicTimer($interval, $callback): TimerInterface
    {
        $timer = new WatchTestTimer((float)$interval, $callback, true);
        $this->periodic[] = $timer;
        return $timer;
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        if ($timer instanceof WatchTestTimer) {
            $timer->cancelled = true;
        }
        $this->oneShot = array_values(array_filter(
            $this->oneShot,
            static fn(WatchTestTimer $t): bool => $t !== $timer,
        ));
        $this->periodic = array_values(array_filter(
            $this->periodic,
            static fn(WatchTestTimer $t): bool => $t !== $timer,
        ));
    }

    public function addReadStream($stream, $listener): void
    {
        $this->readStreams[] = [$stream, $listener];
    }
    public function addWriteStream($stream, $listener): void {}
    public function removeReadStream($stream): void
    {
        // Drop the captured reference so the fd-leak fence sees exactly the
        // lifetime stop() promised (the array itself would keep it alive).
        $this->readStreams = array_values(array_filter(
            $this->readStreams,
            static fn(array $entry): bool => $entry[0] !== $stream,
        ));
    }
    public function removeWriteStream($stream): void {}
    public function futureTick($listener): void {}
    public function addSignal($signal, $listener): void {}
    public function removeSignal($signal, $listener): void {}
    public function run(): void {}
    public function stop(): void {}
}

/**
 * once-S31 helper: captures every log line so the loop-survival pins can
 * assert the failure became exactly one NOTE at the right surface (and
 * with the crash's class + message), instead of an escaped throw.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{0:string,1:string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message];
    }

    /**
     * Warning-level messages mentioning $needle.
     *
     * @return list<string>
     */
    public function warningsContaining(string $needle): array
    {
        $out = [];
        foreach ($this->records as [$level, $message]) {
            if ($level === 'warning' && str_contains($message, $needle)) {
                $out[] = $message;
            }
        }
        return $out;
    }
}
