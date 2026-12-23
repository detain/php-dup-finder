<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * once-S35 (php-dup-finder-once-059) — the mode & litter posture of the
 * blame/log sidecar. Three legs, pinned:
 *
 *  1. the history tree is minted 0700, never the old 0o777 request
 *     (the cache-family private-dir posture: blame bytes name files,
 *     authors and commit metadata; a group-writable home lets a
 *     co-writer plant entries the loader would believe);
 *  2. entries publish at an explicit 0600 via a pre-rename chmod —
 *     LlmPackCache::put()'s discipline; without it the tmp's
 *     0666&~umask rides straight onto the final name;
 *  3. the tmp never survives its own failure window: a throw between
 *     write and rename (the seam leg) and a refused rename both end
 *     with the finally unlinking, and the next publish of the key
 *     clears what a killed run littered — while the load path never
 *     opens a *.tmp name at all.
 */
final class HistoryCacheModeTest extends TestCase
{
    private string $dir;
    private string $cacheBase;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup_hcm_' . uniqid('t', true);
        $this->cacheBase = $this->dir . '/cache';
        mkdir($this->cacheBase, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($this->dir);
    }

    /**
     * Run the body with a permissive umask so a missing chmod or an
     * old 0o777 mkdir request cannot hide behind the process default.
     */
    private function withUmaskZero(callable $body): void
    {
        $saved = umask(0);
        try {
            $body();
        } finally {
            umask($saved);
        }
    }

    /**
     * sha1 of '' — the content hash these fixtures bind their blame
     * entries to (roster-S35 made it a required store/load leg).
     */
    private const BLAME_CONTENT = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

    private function storeBlameEntry(HistoryCache $cache, string $key, string $head, string $rel = 'src/M.php'): void
    {
        // roster-S38: run-map shape (one proven line per entry).
        $sha = str_repeat('7b', 20);
        $cache->storeBlame($key, $head, $rel, self::BLAME_CONTENT, [['start' => 1, 'count' => 1, 'sha' => $sha]], [$sha => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);
    }

    public function testFreshHistoryTreeIsMintedPrivate(): void
    {
        $this->withUmaskZero(function (): void {
            // 'deep' keeps the whole history tree fresh: every dir the
            // writer mints is this call's own creation, so no
            // pre-existing mode can mask what the mkdir request asked
            // for (the old 0o777 under umask 0 landed 0777).
            $cache = new HistoryCache($this->cacheBase . '/deep');
            $head  = str_repeat('a1', 20);
            $this->storeBlameEntry($cache, $cache->blameKey($head, '/p/M.php'), $head);
            $cache->storeLog($cache->logKey($head, 1_700_000_000), $head, 1_700_000_000, []);

            $root = $this->cacheBase . '/deep/history';
            self::assertDirectoryExists($root);
            self::assertDirectoryExists($root . '/blame');
            self::assertDirectoryExists($root . '/log');
            foreach ([$root, $root . '/blame', $root . '/log'] as $path) {
                clearstatcache(true, $path);
                $mode = @fileperms($path);
                self::assertIsInt($mode);
                self::assertSame(0o700, $mode & 0o777, $path . ' must be private to the owner (once-059)');
            }
        });
    }

    public function testEntriesPublishAtExplicitPrivateMode(): void
    {
        $this->withUmaskZero(function (): void {
            $cache = new HistoryCache($this->cacheBase);
            $head  = str_repeat('c3', 20);
            $bKey  = $cache->blameKey($head, '/p/M.php');
            $lKey  = $cache->logKey($head, 1_700_000_001);

            $this->storeBlameEntry($cache, $bKey, $head);
            $cache->storeLog($lKey, $head, 1_700_000_001, []);

            foreach (['history/blame/' . $bKey . '.json', 'history/log/' . $lKey . '.json'] as $rel) {
                $path = $this->cacheBase . '/' . $rel;
                self::assertFileExists($path);
                clearstatcache(true, $path);
                $mode = @fileperms($path);
                self::assertIsInt($mode);
                // Pre-fix the tmp's 0666&~0 rode the rename onto the
                // final name: world-readable blame under a zero umask.
                self::assertSame(0o600, $mode & 0o777, $rel . ' must publish at the deliberate 0600 (once-059)');
            }

            // The chmod is mode-only: the entry is still valid bytes.
            self::assertNotNull($cache->loadBlame($bKey, $head, 'src/M.php', self::BLAME_CONTENT));
        });
    }

    public function testRenameFailureUnlinksTheTemp(): void
    {
        // Pin of the EXISTING behavior (:198-200 era): a refused rename
        // must leave no tmp on disk. The target is squatted by a
        // directory, so rename(tmp, target) is refused (EISDIR) while
        // every leg before it succeeds.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('d4', 20);
        $key   = $cache->blameKey($head, '/p/D.php');
        $blame = $this->cacheBase . '/history/blame';
        mkdir($blame, 0o700, true);
        self::assertTrue(mkdir($blame . '/' . $key . '.json'));

        $this->storeBlameEntry($cache, $key, $head, 'src/D.php'); // degrades silently, as the class law says

        self::assertSame(
            [],
            glob($blame . '/*.tmp') ?: [],
            'a refused rename must leave no *.tmp litter (existing behavior, pinned)',
        );
        self::assertNull($cache->loadBlame($key, $head, 'src/D.php', self::BLAME_CONTENT), 'the squatted entry stays a miss');
    }

    public function testThrowBetweenWriteAndRenameLeavesNoLitter(): void
    {
        // The new leg: the window the old code never guarded. The seam
        // throws after the tmp exists at its final bytes, before the
        // rename; the finally must consume the residue and the
        // exception must propagate untouched.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('e5', 20);
        $key   = $cache->blameKey($head, '/p/E.php');

        $cache->postWriteProbe = static function (string $tmp): void {
            throw new \RuntimeException('seam: death in the window, tmp was ' . basename($tmp));
        };

        $blame = $this->cacheBase . '/history/blame';
        try {
            $this->storeBlameEntry($cache, $key, $head, 'src/E.php');
            self::fail('the seam throw must propagate through the finally');
        } catch (\RuntimeException $thrown) {
            self::assertStringStartsWith('seam: death in the window', $thrown->getMessage());
        }

        self::assertSame([], glob($blame . '/*.tmp') ?: [], 'a throw in the window must leave no *.tmp litter');
        self::assertFileDoesNotExist($blame . '/' . $key . '.json', 'the refused publish must not land');

        // The window never poisoned the directory: a seam-free publish
        // of the same key succeeds afterwards.
        $cache->postWriteProbe = null;
        $this->storeBlameEntry($cache, $key, $head, 'src/E.php');
        self::assertNotNull($cache->loadBlame($key, $head, 'src/E.php', self::BLAME_CONTENT));
    }

    public function testNextPublishClearsForeignTempLitter(): void
    {
        // The death no finally reaches: a run killed mid-write leaves
        // its tmp. The next publish of the key must clear it.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('f6', 20);
        $key   = $cache->blameKey($head, '/p/F.php');
        $blame = $this->cacheBase . '/history/blame';
        mkdir($blame, 0o700, true);
        // The exact '<target>.<pid>.tmp' shape writeJson mints, from a
        // run whose pid has since died.
        $litter = $blame . '/' . $key . '.json.999999.tmp';
        file_put_contents($litter, 'killed-run-residue');
        chmod($litter, 0o666);

        $this->storeBlameEntry($cache, $key, $head, 'src/F.php');

        self::assertFileDoesNotExist($litter, 'a later run must clear *.tmp litter for the key it republishes');
        self::assertSame([], glob($blame . '/*.tmp') ?: []);
        self::assertNotNull($cache->loadBlame($key, $head, 'src/F.php', self::BLAME_CONTENT));
    }

    public function testTempLitterIsNeverLoaded(): void
    {
        // The load-path belt: even a litter file that CARRIES a valid
        // payload shape must never be read back as an entry — reads
        // open exact '<key>.json' names only.
        $head  = str_repeat('0a', 20);
        $cache = new HistoryCache($this->cacheBase);
        $key   = $cache->blameKey($head, '/p/G.php');
        $blame = $this->cacheBase . '/history/blame';
        mkdir($blame, 0o700, true);

        $forgery = [
            'v' => 1, 'head' => $head, 'rel' => 'src/G.php', 'content' => self::BLAME_CONTENT,
            'lines' => [1 => $head], 'commits' => [$head => ['author' => 'x', 'time' => 1, 'msg' => 'y']],
            'previous' => [],
        ];
        file_put_contents(
            $blame . '/' . $key . '.json.888888.tmp',
            json_encode($forgery, JSON_UNESCAPED_SLASHES) ?: '',
        );

        self::assertNull($cache->loadBlame($key, $head, 'src/G.php', self::BLAME_CONTENT), 'a *.tmp is never a cache entry');
    }
}
