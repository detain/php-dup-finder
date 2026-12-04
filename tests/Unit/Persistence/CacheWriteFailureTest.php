<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PhpParser\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Parsing\TokenCache;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\LineRange;

/**
 * once-S52 (php-dup-finder-once-120): cache write failures are counted,
 * and the run's end answers with ONE aggregate scan-note — never one
 * per failed entry.
 *
 * Before this step the whole disk-cache family swallowed false-returning
 * writes: CacheBlob::write() (:85-90) returned false into callers that
 * ignore it, and IndexStore/ClusterCache had their own
 * `@file_put_contents(...) === false → return` arms. An unwritable cache
 * dir (or a full disk) was indistinguishable from a healthy cold cache
 * that happens to be empty — a permanent-cold end with no signal. The
 * fail-open posture itself is unchanged (a cache must never abort a
 * run); what changed is that every failure now lands in one
 * process-wide counter in {@see CacheBlob}, and
 * {@see CacheBlob::failureNote()} renders the single 'N cache
 * write(s) failed' warning the report drains.
 *
 * Legs:
 *  - read-only cache dir → real write failures for all four stores,
 *    each counted once per failed entry, no exception, store stays
 *    enabled (0555 is private — the S34 adoption arm);
 *  - CacheBlob::write() direct: false return is now a counted swallow,
 *    and the bool contract is untouched;
 *  - aggregation law: many failures produce ONE note whose count is
 *    the total, never one note per entry;
 *  - grammar law: a lone failure reads "1 cache write failed"
 *    (CountPhrase doctrine), two read "2 cache writes failed";
 *  - clean run: a writable dir costs zero count and a null note;
 *  - reset boundary: resetWriteFailures() clears the ledger.
 */
final class CacheWriteFailureTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-cachefail-' . uniqid();
        self::assertTrue(@mkdir($this->tmp, 0o755, true));
        CacheBlob::resetWriteFailures();
    }

    protected function tearDown(): void
    {
        CacheBlob::resetWriteFailures();
        $this->purge($this->tmp);
    }

    // ------------------------------------------------------------------
    // provider: the four-store family, once-S52 write arms
    // ------------------------------------------------------------------

    /**
     * One row per store: `construct` builds it on a given cache root,
     * `plant` performs one write attempt, `plants` the count of
     * separate failed write attempts the leg performs (ClusterCache::save
     * is one file; IndexStore/AstCache/TokenCache write per entry).
     *
     * @return \Generator<string, array{construct: \Closure(string): object, plant: \Closure(object, string): void, entries: int}>
     */
    public static function storeFamily(): \Generator
    {
        yield 'IndexStore' => [
            'construct' => static fn (string $dir): IndexStore => new IndexStore($dir, 'S52-cfg'),
            'plant'     => static function (IndexStore $store, string $src): void {
                self::secondSource($src);
                $store->save($src, self::fixtureBlocks());
                $store->save($src . '.more', self::fixtureBlocks());
            },
            'entries'   => 2,
        ];

        yield 'ClusterCache' => [
            'construct' => static fn (string $dir): ClusterCache => new ClusterCache($dir, 'S52-cfg'),
            'plant'     => static function (ClusterCache $store): void {
                $blocks = self::fixtureBlocks();
                $store->save($blocks, [new Cluster('C-S52', $blocks, 1.0, true)]);
            },
            'entries'   => 1,
        ];

        yield 'AstCache' => [
            'construct' => static fn (string $dir): AstCache => new AstCache($dir),
            'plant'     => static function (AstCache $store, string $src): void {
                self::secondSource($src);
                $store->put($src, self::fixtureStmts());
                $store->put($src . '.more', self::fixtureStmts());
            },
            'entries'   => 2,
        ];

        yield 'TokenCache' => [
            'construct' => static fn (string $dir): TokenCache => new TokenCache($dir),
            'plant'     => static function (TokenCache $store, string $src): void {
                self::secondSource($src);
                $tokens = [new Token(\T_OPEN_TAG, '<?php ', 1, 0)];
                $store->put($src, $tokens);
                $store->put($src . '.more', $tokens);
            },
            'entries'   => 2,
        ];
    }

    // ------------------------------------------------------------------
    // leg 1: a read-only cache dir counts every failed write
    // ------------------------------------------------------------------

    /**
     * The acceptance scenario. An adopted 0555 root passes the S34
     * trust posture (no foreign write bit) yet cannot receive a single
     * blob: every write fails at open. The run must neither abort nor
     * stay silent — each failed entry increments the family counter.
     */
    #[DataProvider('storeFamily')]
    public function testReadOnlyCacheDirFailuresAreCounted(\Closure $construct, \Closure $plant, int $entries): void
    {
        $dir = $this->sub('ro-cache', 0o555);
        $src = $this->sourceFile($this->tmp);

        $store = $construct($dir);
        self::assertTrue($store->isEnabled(), 'a read-only private dir is still a trust anchor (S34 adoption)');

        // Real witness that the scenario fails writes: a write into the
        // same dir directly must actually fail, else the leg is vacuous.
        self::assertFalse(
            @file_put_contents($dir . '/probe.blob', 'x'),
            'fixture: the read-only dir really refuses writes (run as non-root)'
        );

        $plant($store, $src);

        self::assertSame($entries, CacheBlob::writeFailures(),
            'every failed cache write increments the one family counter');
        $note = CacheBlob::failureNote();
        self::assertNotNull($note, 'a cold-by-force cache must not stay silent');
        self::assertStringStartsWith(sprintf('%d cache', $entries), $note);
    }

    // ------------------------------------------------------------------
    // leg 2: CacheBlob::write false-return is counted, bool kept
    // ------------------------------------------------------------------

    public function testCacheBlobWriteFailureCountsAndStillReturnsFalse(): void
    {
        $dir = $this->sub('ro-blob', 0o555);
        $file = $dir . '/blob.cache';

        self::assertFalse(CacheBlob::write($file, 'payload'), 'the bool contract is untouched');
        self::assertSame(1, CacheBlob::writeFailures(), 'the :85-90 swallow became counted');

        self::assertTrue(CacheBlob::write($this->tmp . '/ok.cache', 'payload'), 'writable target still succeeds');
        self::assertSame(1, CacheBlob::writeFailures(), 'a successful write costs nothing');
    }

    // ------------------------------------------------------------------
    // leg 3: one note per run, never per entry
    // ------------------------------------------------------------------

    public function testManyFailuresProduceOneAggregateNote(): void
    {
        $dir = $this->sub('ro-agg', 0o555);

        for ($i = 0; $i < 7; $i++) {
            self::assertFalse(CacheBlob::write($dir . '/blob-' . $i . '.cache', 'p'));
        }

        self::assertSame(7, CacheBlob::writeFailures());
        $note = CacheBlob::failureNote();
        self::assertIsString($note);
        self::assertStringStartsWith('7 cache writes failed', $note, 'the note aggregates the run\'s total');
        self::assertStringNotContainsString('blob-', $note, 'never per-entry: the note carries no entry identities');
        self::assertMatchesRegularExpression('/^\d+ cache writes failed/', $note);
    }

    // ------------------------------------------------------------------
    // leg 4: the count phrase honours the house grammar law
    // ------------------------------------------------------------------

    public function testLoneFailureReadsSingular(): void
    {
        CacheBlob::noteWriteFailure();
        $note = CacheBlob::failureNote();
        self::assertIsString($note);
        self::assertStringStartsWith('1 cache write failed', $note, 'a lone offender reads "1 cache write", never "1 cache writes"');
        self::assertStringNotContainsString('1 cache writes', $note);
    }

    // ------------------------------------------------------------------
    // leg 5: a healthy run is silent
    // ------------------------------------------------------------------

    public function testCleanRunHasNoCounterAndNoNote(): void
    {
        $dir = $this->sub('rw-cache');
        $src = $this->sourceFile($this->tmp);

        $store = new IndexStore($dir, 'S52-cfg');
        $store->save($src, self::fixtureBlocks());

        self::assertSame(0, CacheBlob::writeFailures());
        self::assertNull(CacheBlob::failureNote(), 'a run whose writes land gets no warning at all');
        self::assertIsArray($store->load($src), 'the healthy store still caches');
    }

    // ------------------------------------------------------------------
    // leg 6: reset draws the run boundary
    // ------------------------------------------------------------------

    public function testResetClearsTheLedger(): void
    {
        CacheBlob::noteWriteFailure();
        CacheBlob::noteWriteFailure();
        self::assertSame(2, CacheBlob::writeFailures());

        CacheBlob::resetWriteFailures();
        self::assertSame(0, CacheBlob::writeFailures());
        self::assertNull(CacheBlob::failureNote());
    }

    // ------------------------------------------------------------------
    // helpers (CacheDirTrustTest shape)
    // ------------------------------------------------------------------

    private static function fixtureBlocks(): array
    {
        $stmts = self::fixtureStmts();
        $block = new Block(
            file: 's52.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: 's52_probe',
            ast: $stmts[0],
        );
        $block->id = 's52-a';
        $block->structuralHash = 's52-h1';
        return [$block];
    }

    /** @return list<\PhpParser\Node\Stmt> */
    private static function fixtureStmts(): array
    {
        $stmts = (new AstParser())->parseCode('<?php function s52_probe($x) { return $x; }');
        self::assertIsArray($stmts, 'fixture: the probe source parses');
        return $stmts;
    }

    /**
     * A second REAL source file next to $src: IndexStore::save and the
     * Ast/Token caches all admission-gate on is_file, so a fictional
     * '$src.more' path would skip the write entirely and the per-entry
     * count below would be vacuous.
     */
    private static function secondSource(string $src): void
    {
        self::assertIsInt(file_put_contents($src . '.more', "<?php function s52_two(\$x) { return \$x; }\n"));
    }

    /** A real readable source file OUTSIDE any refused root (save/put admission gates). */
    private function sourceFile(string $dir): string
    {
        $src = $dir . '/s52-src.php';
        self::assertDirectoryExists($dir);
        file_put_contents($src, "<?php function s52_src(\$x) { return \$x + 1; }\n");
        return $src;
    }

    private function sub(string $name, int $mode = 0o755): string
    {
        $path = $this->tmp . '/' . $name;
        self::assertTrue(@mkdir($path, $mode, true));
        // mkdir masks the requested mode with the process umask; chmod
        // makes it absolute — the same doctrine EnforcesPrivateCacheDir
        // applies to fresh cache roots.
        self::assertTrue(@chmod($path, $mode));
        clearstatcache(true, $path);
        self::assertSame($mode, fileperms($path) & 0o777);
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
            if (is_dir($path)) {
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
