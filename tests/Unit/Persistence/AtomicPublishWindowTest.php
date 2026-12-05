<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PhpParser\Token;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Parsing\TokenCache;
use Phpdup\Persistence\CacheGc;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\LineRange;

/**
 * once-S108 (php-dup-finder-once-230) ACCEPTANCE-2: the corrupt-tail
 * window CLOSES.
 *
 * The finding (php-dup-finder-once-230): IndexStore/ClusterCache wrote
 * their entry bytes DIRECTLY onto the trusted final name
 * (file_put_contents + LOCK_EX). A crash between the truncate and the
 * last byte parked torn bytes at the entry — every later load met them
 * as a permanent-looking poison candidate (refused by the framing
 * codec, but paid for), and the window only closed at RESTART because
 * the S36 sweeps eventually aged the entry out. With the family re-homed
 * on AtomicFileWriter's tmp+rename+chmod discipline the window cannot
 * exist: a publish either renames whole bytes in, or is not visible at
 * all.
 *
 * The pins below are two-sided:
 *  - REFUSAL GRAMMAR preserved at the old damage shape — a torn tail
 *    forged at the final path (exactly what the old crash left behind)
 *    still answers as a WARM MISS (null), never a service, never a
 *    throw, and the reader side costs no write-failure count (S12's
 *    byte-gate miss posture and the S30 epoch lanes are untouched;
 *    re-saving heals the entry whole);
 *  - the new write shape — the mode leg runs on the TEMP before
 *    publication (mutation-reading: the old lockMode ran on the FINAL
 *    name and would light these legs red), a refused publish strands
 *    nothing at the entry name, and the once-S36 sweeps still cannot
 *    see publish temps (the .tmp tail is outside every entry glob).
 */
final class AtomicPublishWindowTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-publish-window-' . uniqid();
        self::assertTrue(mkdir($this->tmp, 0o700, true));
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
    // the old crash shape at the FINAL name: refusal, not service
    // ------------------------------------------------------------------

    public function testTornIndexEntryIsARefusalNotAServiceAndHealsOnResave(): void
    {
        $dir = $this->sub('index');
        $src = $this->sourceFile($this->tmp, 'win-a');
        $store = new IndexStore($dir, 'S108-cfg');

        $store->save($src, self::fixtureBlocks());
        $entry = $this->soleMatch($dir, '*.idx');
        self::assertIsArray($store->load($src), 'fixture: the healthy save serves');

        // The exact pre-fix crash residue: a partial write interrupted
        // 5 bytes short, parked at the trusted name.
        $this->tearTail($entry, 5);

        self::assertNull($store->load($src), 'torn framing answers the warm-miss grammar, never a service');
        self::assertSame(0, CacheBlob::writeFailures(), 'a reader-side refusal is not a write failure');

        $store->save($src, self::fixtureBlocks());
        self::assertIsArray($store->load($src), 'the re-save heals the entry whole');
        self::assertSame([], $this->tempResidue($dir), 'no publish temp survived anywhere in the store');
    }

    public function testTornClusterIndexIsARefusalNotAServiceAndHealsOnResave(): void
    {
        $dir = $this->sub('clusters');
        $blocks = self::fixtureBlocks();
        $store = new ClusterCache($dir, 'S108-cfg');

        $store->save($blocks, [new Cluster('F0123456789abcdef', $blocks, 1.0, true)]);
        $entry = $dir . '/clusters.idx';
        self::assertFileExists($entry);

        $this->tearTail($entry, 5);

        self::assertNull($store->load($blocks), 'shell-031 era or not, torn bytes must never be served');
        self::assertSame(0, CacheBlob::writeFailures());

        $store->save($blocks, [new Cluster('F0123456789abcdef', $blocks, 1.0, true)]);
        $loaded = $store->load($blocks);
        self::assertIsArray($loaded);
        self::assertSame('F0123456789abcdef', $loaded[0]->id);
        self::assertSame([], $this->tempResidue($dir));
    }

    public function testTornParseTierEntriesAreRefusalsNotServices(): void
    {
        $astDir = $this->sub('ast');
        $tokDir = $this->sub('tok');
        $src = $this->sourceFile($this->tmp, 'win-b');

        $ast = new AstCache($astDir);
        $ast->put($src, self::fixtureStmts());
        $this->tearTail($this->soleMatch($astDir, '*.cache'), 4);
        self::assertNull($ast->get($src), 'the parse tier answers torn bytes with a miss');
        $ast->put($src, self::fixtureStmts());
        self::assertNotNull($ast->get($src), 'and the re-put heals it');

        $tokens = new TokenCache($tokDir);
        $payload = [new Token(\T_OPEN_TAG, '<?php ', 1, 0)];
        $tokens->put($src, $payload);
        $this->tearTail($this->soleMatch($tokDir, '*.tok'), 4);
        self::assertNull($tokens->get($src));
        $tokens->put($src, $payload);
        self::assertIsArray($tokens->get($src));

        self::assertSame([], $this->tempResidue($astDir));
        self::assertSame([], $this->tempResidue($tokDir));
    }

    // ------------------------------------------------------------------
    // the new write shape: the mode leg never touches a published name
    // ------------------------------------------------------------------

    public function testStoreModeLegsRunOnTheTempNotTheFinalName(): void
    {
        // once-S89 kept its seam and its counting exactly where its pins
        // read them; once-S108 moved WHERE the leg fires: on the temp,
        // before publication. Mutation-reading: with the old
        // lockMode($final) call sites these assertions fail on every
        // row (the captured path would be the .idx itself, already
        // present).
        $seen = [];
        CacheBlob::$chmodSeam = static function (string $file) use (&$seen): bool {
            // Derive the reader-trusted final name from the temp shape
            // (target.PID.hex12.tmp, the venue's one naming scheme).
            $final = (string) preg_replace('/\.\d+\.[0-9a-f]{12}\.tmp$/', '', $file);
            $seen[] = [$file, $final !== $file && is_file($final)];
            return true;
        };

        $dir = $this->sub('seam');
        $src = $this->sourceFile($this->tmp, 'win-c');
        $blocks = self::fixtureBlocks();

        (new IndexStore($dir, 'S108-cfg'))->save($src, $blocks);
        $entry = $this->soleMatch($dir, '*.idx');
        (new ClusterCache($dir, 'S108-cfg'))->save($blocks, [new Cluster('C-validshape-11503', $blocks, 1.0, true)]);

        self::assertCount(2, $seen, 'one mode leg per store publish');
        foreach ($seen as [$path, $existsDuringLeg]) {
            self::assertStringEndsWith('.tmp', $path, 'the leg runs on the publish temp');
            self::assertFalse($existsDuringLeg, 'and BEFORE the name the readers trust exists');
        }
        self::assertSame(0, CacheBlob::writeFailures(), 'a passing leg costs nothing');
        self::assertSame([], $this->tempResidue($dir));
    }

    public function testRefusedPublishAtTheEntryNameCountsAndStrandsNothing(): void
    {
        // The store's own grammar stays: a cache write that cannot land
        // is counted once and answered as a cold miss later (never an
        // abort) — the seam changed HOW bytes arrive, not who owns the
        // swallow. A directory wearing the entry name makes the rename
        // impossible on any uid.
        $dir = $this->sub('refused');
        $src = $this->sourceFile($this->tmp, 'win-d');
        self::assertTrue(mkdir($dir . '/' . sha1($src) . '.idx'), 'fixture: the entry name is an unfakeable directory');

        $store = new IndexStore($dir, 'S108-cfg');
        $store->save($src, self::fixtureBlocks());

        self::assertSame(1, CacheBlob::writeFailures(), 'the refused publish is counted once');
        self::assertSame([], glob($dir . '/' . sha1($src) . '.idx' . '/*'), 'nothing half-landed behind the blocked name');
        self::assertNull($store->load($src));
        self::assertSame([], $this->tempResidue($dir), 'the venue cleaned its own temp');
    }

    // ------------------------------------------------------------------
    // S36 geometry: publish temps are invisible to the sweeps and loads
    // ------------------------------------------------------------------

    public function testOrphanedPublishTempSurvivesSweepsAndIsNeverServed(): void
    {
        // once-S36's CacheGc sweeps the ENTRY globs ('*.idx',
        // '*.cache', ...); the publish temp ends '.tmp', so the sweeps
        // can neither name it nor prune a store's fresh bytes through
        // it — and no load ever reads it. A crash that kills the writer
        // between claim and rename therefore strands only an inert
        // orphan: this leg pins that the seam did not resurrect (or
        // re-shape) any path family the S36 rulings fenced.
        $dir = $this->sub('orphan');
        $orphan = $dir . '/z.idx.1234.deadbeef.tmp';
        self::assertIsInt(file_put_contents($orphan, 'orphaned mid-publish'));
        self::assertTrue(@touch($orphan, time() - 400 * 86400));

        $removed = CacheGc::sweep($dir, '*.idx', static fn (string $file): bool => true);

        self::assertSame(0, $removed, 'the entry glob cannot name a .tmp tail');
        self::assertFileExists($orphan, 'the orphan is nobody\'s prune material through this door');

        $src = $this->sourceFile($this->tmp, 'win-e');
        $store = new IndexStore($dir, 'S108-cfg');
        self::assertNull($store->load($src), 'no reader is ever served from a publish temp');

        $store->save($src, self::fixtureBlocks());
        self::assertFileExists($orphan, 'healthy publishes leave the inert orphan exactly as found');
        self::assertIsArray($store->load($src));
        self::assertSame(0, CacheBlob::writeFailures());
    }

    // ------------------------------------------------------------------
    // helpers (CacheWriteFailureTest shapes, own fixtures)
    // ------------------------------------------------------------------

    /** @return list<\PhpParser\Node\Stmt> */
    private static function fixtureStmts(): array
    {
        $stmts = (new AstParser())->parseCode('<?php function s108_probe($x) { return $x; }');
        self::assertIsArray($stmts, 'fixture: the probe source parses');
        return $stmts;
    }

    private static function fixtureBlocks(): array
    {
        $stmts = self::fixtureStmts();
        $block = new Block(
            file: 's108.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: 's108_probe',
            ast: $stmts[0],
        );
        $block->id = 's108-a';
        $block->structuralHash = 's108-h1';
        return [$block];
    }

    /** A real readable source file OUTSIDE the cache dirs (save/put admission gates). */
    private function sourceFile(string $root, string $tag): string
    {
        $src = $root . '/' . $tag . '-src.php';
        self::assertIsInt(file_put_contents($src, "<?php function {$tag}_src(\$x) { return \$x + 1; }\n"));
        return $src;
    }

    private function sub(string $name): string
    {
        $path = $this->tmp . '/' . $name;
        self::assertTrue(@mkdir($path, 0o700, true));
        self::assertTrue(@chmod($path, 0o700), 'mkdir masks; make the mode absolute');
        return $path;
    }

    /** @return non-empty-string the single file in $dir matching $pattern */
    private function soleMatch(string $dir, string $pattern): string
    {
        $matches = glob($dir . '/' . $pattern) ?: [];
        self::assertCount(1, $matches, "fixture: exactly one {$pattern} entry in {$dir}");
        return $matches[0];
    }

    /**
     * Park the pre-fix crash residue: cut the last $bytes off a written
     * entry IN PLACE at the final name (the file_put_contents shape the
     * direct writer would have left after an interrupted fill).
     */
    private function tearTail(string $file, int $bytes): void
    {
        $handle = fopen($file, 'r+');
        self::assertIsResource($handle);
        $size = filesize($file);
        self::assertIsInt($size);
        self::assertGreaterThan($bytes, $size, 'fixture: the tear leaves a real head');
        self::assertTrue(ftruncate($handle, $size - $bytes));
        fclose($handle);
        clearstatcache(true, $file);
    }

    /** @return list<string> */
    private function tempResidue(string $dir): array
    {
        $found = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && str_ends_with($name, '.tmp')) {
                $found[] = $name;
            }
        }
        return $found;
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
