<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\HistoryCache;
use Phpdup\Ml\LlmPackCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\LineRange;

/**
 * once-S89 (php-dup-finder-once-198): the family's suppressed @chmod
 * legs route into once-S52's (once-120) one aggregate counter.
 *
 * Every cache write in this family ends with a privacy leg — the entry
 * is locked to owner-only 0600 — and until this step a REFUSED chmod
 * was invisible: the blob could sit 0644 on a shared runner (exactly
 * the engine-020 leak the posture exists to close) with no signal,
 * because every site suppressed the result with @ and dropped it. The
 * legs now share one venue, {@see CacheBlob::lockMode()}: a refusal
 * increments the same process-wide counter {@see CacheBlob::failureNote()}
 * renders once per run, and a cache still never aborts a run.
 *
 * Legs:
 *  - the venue's SUCCESS legs prove the real chmod is wired, per store:
 *    under a permissive umask (HistoryCacheModeTest's technique) every
 *    family entry lands at exactly 0600 and the clean run costs zero
 *    count — a deleted leg lands 0666 and reddens here;
 *  - a real refusal (path search denied, DAC) returns false and counts
 *    once, no throw;
 *  - the seam leg drives "suppression routed to f120's counter" through
 *    EVERY family call site (CacheBlob::write + the four hand-rolled
 *    stores): write lands, lockMode fails, +1 per entry, no exception;
 *  - CacheBlob::write() keeps its bool contract on a mode refusal
 *    (bytes persisted) while the failure becomes visible;
 *  - both failure shapes (content + mode) aggregate into the ONE note;
 *  - grep-ban pinned as a test (the once-S37 house pattern): no
 *    suppressed chmod survives in the family's store files — the only
 *    real `@chmod` in the blob-write family is the one inside the
 *    venue itself.
 */
final class CacheModeFailureTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-cachemode-' . uniqid();
        self::assertTrue(@mkdir($this->tmp, 0o755, true));
        CacheBlob::resetWriteFailures();
        CacheBlob::$chmodSeam = null;
    }

    protected function tearDown(): void
    {
        CacheBlob::$chmodSeam = null;
        CacheBlob::resetWriteFailures();
        $this->purge($this->tmp);
    }

    // ------------------------------------------------------------------
    // provider: the five-family write sites (venue + four hand-rolled)
    // ------------------------------------------------------------------

    /**
     * One row per family write site: `construct` builds the store on a
     * given cache root, `plant` performs exactly one cache write.
     *
     * @return \Generator<string, array{construct: \Closure(string): object, plant: \Closure(object, string): void}>
     */
    public static function familySites(): \Generator
    {
        yield 'CacheBlob::write' => [
            'construct' => static fn (string $dir): string => $dir,
            'plant'     => static function (string $dir): void {
                self::assertTrue(CacheBlob::write($dir . '/blob.cache', 'payload'));
            },
        ];

        yield 'IndexStore::save' => [
            'construct' => static fn (string $dir): IndexStore => new IndexStore($dir, 'S89-cfg'),
            'plant'     => static function (IndexStore $store, string $dir): void {
                // SIBLING path on purpose: the source file lands at the
                // runner's default mode and must not sit inside the
                // cache root the mode walk scans.
                $src = $dir . '-src.php';
                self::assertIsInt(file_put_contents($src, "<?php function s89_src(\$x) { return \$x + 1; }\n"));
                $store->save($src, self::fixtureBlocks());
            },
        ];

        yield 'ClusterCache::save' => [
            'construct' => static fn (string $dir): ClusterCache => new ClusterCache($dir, 'S89-cfg'),
            'plant'     => static function (ClusterCache $store): void {
                $blocks = self::fixtureBlocks();
                $store->save($blocks, [new Cluster('C-S89', $blocks, 1.0, true)]);
            },
        ];

        yield 'LlmPackCache::put' => [
            'construct' => static fn (string $dir): LlmPackCache => new LlmPackCache($dir, 'example.test', 's89-model'),
            'plant'     => static function (LlmPackCache $store): void {
                self::assertTrue($store->put('verdict-k', ['v' => 1]), 'put() reports the content leg, not the mode leg');
            },
        ];

        yield 'HistoryCache::storeBlame' => [
            'construct' => static fn (string $dir): HistoryCache => new HistoryCache($dir),
            'plant'     => static function (HistoryCache $store, string $dir): void {
                $sha = str_repeat('7b', 20);
                $store->storeBlame(
                    $store->blameKey('s89headdeadbeef', $dir . '/src/M.php'),
                    's89headdeadbeef',
                    'src/M.php',
                    sha1(''),
                    [1 => $sha],
                    [$sha => ['author' => 'A', 'time' => 3, 'msg' => 'm']],
                    [],
                );
            },
        ];
    }

    // ------------------------------------------------------------------
    // leg 1: the venue's real chmod is live at every family site
    // ------------------------------------------------------------------

    /**
     * Under a permissive umask (HistoryCacheModeTest's
     * withUmaskZero technique) an entry that skips its lockdown lands
     * 0666 — so every blob at exactly 0600 proves the leg RAN, and a
     * clean run must cost zero count (a success never fakes a
     * failure). This is the non-vacuous positive for the whole family:
     * delete or neuter any site's lockdown and this leg reddens.
     */
    #[DataProvider('familySites')]
    public function testEveryFamilyBlobLandsOwnerOnlyUnderOpenUmask(\Closure $construct, \Closure $plant): void
    {
        $root = $this->sub('mode-ok-' . uniqid());
        $this->withUmaskZero(function () use ($construct, $plant, $root): void {
            // Control: a raw write under the open umask must NOT be 0600,
            // or the runner's geometry hid the test's premise.
            $control = $root . '/control.txt';
            self::assertIsInt(file_put_contents($control, 'x'));
            self::assertNotSame(0o600, fileperms($control) & 0o777,
                'fixture: under umask 0 a raw write lands group-readable — the pin below is not vacuous');
            @unlink($control);

            $store = $construct($root);
            $plant($store, $root);
        });

        self::assertSame(0, CacheBlob::writeFailures(),
            'a landed lockdown is not a failure — the success leg costs nothing');
        $seen = 0;
        foreach ($this->blobs($root) as $path) {
            $seen++;
            clearstatcache(true, $path);
            self::assertSame(0o600, fileperms($path) & 0o777,
                $path . ' must be locked owner-only through the shared venue (once-198)');
        }
        self::assertGreaterThan(0, $seen, 'the plant published at least one blob');
    }

    // ------------------------------------------------------------------
    // leg 2: a REAL refused chmod counts (no seam, DAC geometry)
    // ------------------------------------------------------------------

    /**
     * lockMode() runs the real chmod; prove the refusal path hermetically
     * without root by removing SEARCH on the parent — the syscall then
     * fails EACCES on path resolution even though the file is ours.
     * (Same reason IndexStoreTest skips this family of geometry under
     * uid 0: root bypasses DAC.)
     */
    public function testLockModeCountsARealRefusedChmod(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: the unsearchable-parent chmod still succeeds');
        }

        $dir  = $this->sub('mode-eacces', 0o700);
        $file = $dir . '/blob.cache';
        self::assertTrue(CacheBlob::write($file, 'p'), 'the content leg lands while the dir is searchable');
        self::assertSame(0, CacheBlob::writeFailures(), 'the clean write costs nothing');

        self::assertTrue(chmod($dir, 0o600));
        try {
            self::assertFalse(CacheBlob::lockMode($file),
                'the real chmod fails on the unsearchable parent (EACCES)');
            self::assertSame(1, CacheBlob::writeFailures(),
                'a suppressed refusal became a counted one — the finding\'s exact geometry');
        } finally {
            self::assertTrue(chmod($dir, 0o700));
        }
    }

    // ------------------------------------------------------------------
    // leg 3: every family suppression routes to f120's counter
    // ------------------------------------------------------------------

    /**
     * The acceptance statement, per site: the mode leg fails (seam
     * replaces the chmod with a refusal) → the write itself stays
     * successful and silent per-entry, but the family counter grows by
     * exactly one and the run's end can answer with the aggregate.
     * Mutating any call site back to a bare `@chmod(...);` reddens the
     * increment here AND the grep-ban leg.
     */
    #[DataProvider('familySites')]
    public function testRefusedModeLegIncrementsTheSharedCounter(\Closure $construct, \Closure $plant): void
    {
        $root = $this->sub('mode-fail-' . uniqid());

        $refusals = 0;
        CacheBlob::$chmodSeam = static function (string $file) use (&$refusals): bool {
            $refusals++;
            return false;
        };

        $store = $construct($root);
        $plant($store, $root);

        self::assertSame(1, $refusals, 'exactly one mode leg ran for this write');
        self::assertSame(1, CacheBlob::writeFailures(),
            'the refused lockdown joins once-S52\'s one counter, not a private tally');
        self::assertGreaterThan(0, count(iterator_to_array($this->blobs($root))),
            'the bytes still persisted — counting the refusal never aborted the write');
    }

    // ------------------------------------------------------------------
    // leg 4: write() keeps its bool contract on a mode refusal
    // ------------------------------------------------------------------

    public function testWriteStillReturnsTrueWhenOnlyTheModeLegFails(): void
    {
        CacheBlob::$chmodSeam = static fn (): bool => false;

        $file = $this->tmp . '/contract.cache';
        self::assertTrue(CacheBlob::write($file, 'payload'),
            'the bool answers "did the bytes land" — the refusal surfaces as count, not as false');
        self::assertSame('payload', CacheBlob::read($file), 'the entry is intact');
        self::assertSame(1, CacheBlob::writeFailures());
    }

    // ------------------------------------------------------------------
    // leg 5: both shapes aggregate into ONE note
    // ------------------------------------------------------------------

    public function testContentAndModeFailuresShareTheOneAggregateNote(): void
    {
        $ro = $this->sub('ro-mixed', 0o555);
        self::assertFalse(CacheBlob::write($ro . '/cold.cache', 'p'));   // content leg fails

        CacheBlob::$chmodSeam = static fn (): bool => false;
        self::assertTrue(CacheBlob::write($this->tmp . '/mode.cache', 'p')); // mode leg fails

        $note = CacheBlob::failureNote();
        self::assertIsString($note);
        self::assertStringStartsWith('2 cache writes failed', $note,
            'one counter, one note — the S52 grammar prefix is unchanged for mixed shapes');
        self::assertStringContainsString('not persisting', $note);
        self::assertStringContainsString('0600 lockdown', $note,
            'the note names the privacy-leg shape too — a 0644 blob must not stay silent');
    }

    // ------------------------------------------------------------------
    // leg 6: the grep-ban (acceptance), pinned as a test (once-S37 pattern)
    // ------------------------------------------------------------------

    /**
     * The family's blob-mode suppression may not come back: no store
     * file may call chmod itself (suppressed or not) — every privacy
     * leg rides CacheBlob::lockMode(), and the ONLY real `@chmod` in
     * the blob-write home is the venue's own syscall line. (The dir
     * posture in EnforcesPrivateCacheDir stays out of the ban: its
     * chmods are verify-checked legs whose failure lands in the
     * privateDirOk verdict, never in silence.)
     */
    public function testNoSuppressedBlobChmodSurvivesInTheCacheFamily(): void
    {
        $root   = dirname(__DIR__, 3);
        $needle = '@' . 'chmod(';

        $stores = [
            'src/Persistence/IndexStore.php',
            'src/Persistence/ClusterCache.php',
            'src/Ml/LlmPackCache.php',
            'src/Git/HistoryCache.php',
        ];
        foreach ($stores as $rel) {
            $source = file_get_contents($root . '/' . $rel);
            self::assertIsString($source);
            self::assertStringNotContainsString($needle, $source,
                $rel . ' must not suppress a raw chmod — the leg rides the venue (once-198)');
            self::assertStringContainsString('CacheBlob::lockMode(', $source,
                $rel . '\'s privacy leg must call the shared venue');
        }

        $venue = file_get_contents($root . '/src/Parsing/CacheBlob.php');
        self::assertIsString($venue);
        self::assertSame(1, substr_count($venue, $needle),
            'the one real suppressed chmod lives in lockMode() and nowhere else in the blob-write home');
        $from  = strpos($venue, 'public static function lockMode');
        $until = strpos($venue, 'public static function noteWriteFailure');
        self::assertIsInt($from);
        self::assertIsInt($until);
        self::assertStringContainsString($needle, substr($venue, $from, $until - $from),
            'the surviving chmod sits inside the lockMode() body');
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** @return list<string> every regular file under $root */
    private function blobs(string $root): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
        ) as $entry) {
            if (is_file($entry) && !is_link($entry)) {
                $out[] = (string) $entry;
            }
        }
        return $out;
    }

    /**
     * Run the body with a permissive umask so a missing chmod cannot
     * hide behind the process default (HistoryCacheModeTest's law).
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

    private static function fixtureBlocks(): array
    {
        $stmts = self::fixtureStmts();
        $block = new Block(
            file: 's89.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: 's89_probe',
            ast: $stmts[0],
        );
        $block->id = 's89-a';
        $block->structuralHash = 's89-h1';
        return [$block];
    }

    /** @return list<\PhpParser\Node\Stmt> */
    private static function fixtureStmts(): array
    {
        $stmts = (new AstParser())->parseCode('<?php function s89_probe($x) { return $x; }');
        self::assertIsArray($stmts, 'fixture: the probe source parses');
        return $stmts;
    }

    private function sub(string $name, int $mode = 0o755): string
    {
        $path = $this->tmp . '/' . $name;
        self::assertTrue(@mkdir($path, $mode, true));
        self::assertTrue(@chmod($path, $mode));
        clearstatcache(true, $path);
        return $path;
    }

    private function purge(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                @chmod($path, 0o755);
                $this->purge($path);
            } else {
                @unlink($path);
            }
        }
        @chmod($dir, 0o755);
        @rmdir($dir);
    }
}
