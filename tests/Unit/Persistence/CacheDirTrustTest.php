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
use Phpdup\Parsing\TokenCache;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\EnforcesPrivateCacheDir;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\LineRange;

/**
 * once-S34 (php-dup-finder-once-058): the ONE pin of the shared cache-dir
 * trust guard, parameterized over the whole four-store disk family —
 * IndexStore, ClusterCache, AstCache, TokenCache.
 *
 * Acceptance doctrine: symlinked and group-writable cache roots are
 * refused by ALL FOUR stores. Same threat = same posture: forged cache
 * entries (blocks, clusters, ASTs, token streams) flow into scoring, and
 * the header/key gates prove format, never authorship — so the DIRECTORY
 * is the trust anchor. The guard body lives once in
 * {@see EnforcesPrivateCacheDir}; every leg below runs the identical
 * assertions against every consumer, so a store that drifts off the
 * posture fails this census rather than quietly reverting to its
 * pre-S34 shape.
 *
 * Legs (one per posture branch + one structural belt):
 *  - symlinked root          → store disabled; reads miss; writes plant
 *                             ZERO bytes behind the refused path; the
 *                             target's own mode is untouched (no chmod
 *                             through a link we did not create);
 *  - adopted 0775 / 0777 root→ foreign write stripped to 0755, store
 *                             stays ENABLED (tightening is an upgrade,
 *                             not a cache death) and really caches;
 *  - adopted 0755 root       → operator's read-shared posture untouched;
 *  - fresh root under a hostile umask → absolute 0700 (mkdir's mode is
 *                             a umask-masked request; the guard's chmod
 *                             is not), enabled, blob lands at 0600;
 *  - structural belt         → all four store classes use the trait.
 */
final class CacheDirTrustTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-cachetrust-' . uniqid();
        self::assertTrue(@mkdir($this->tmp, 0o755, true));
    }

    protected function tearDown(): void
    {
        $this->purge($this->tmp);
    }

    // ------------------------------------------------------------------
    // provider
    // ------------------------------------------------------------------

    /**
     * One row per store: `construct` builds it on a given cache root,
     * `plant` performs its minimal REAL write (a genuine snapshot of
     * this build's own format — so a "refused store wrote nothing"
     * assertion is non-vacuous: given an enabled store the same plant
     * provably does land, as the adoption leg below demonstrates), and
     * `read` is the matching native read.
     *
     * @return \Generator<string, array{construct: \Closure(string): object, plant: \Closure(object, string): void, read: \Closure(object, string): mixed}>
     */
    public static function storeFamily(): \Generator
    {
        yield 'IndexStore' => [
            'construct' => static fn (string $dir): IndexStore => new IndexStore($dir, 'S34-cfg'),
            'plant'     => static function (IndexStore $store, string $src): void {
                $store->save($src, self::fixtureBlocks());
            },
            'read'      => static fn (IndexStore $store, string $src): ?array => $store->load($src),
        ];

        yield 'ClusterCache' => [
            'construct' => static fn (string $dir): ClusterCache => new ClusterCache($dir, 'S34-cfg'),
            'plant'     => static function (ClusterCache $store, string $src): void {
                $blocks = self::fixtureBlocks();
                // output-S08: the planted snapshot is replayed by the load leg, so
                // it must carry the mintable id shape the boundary now admits.
                $store->save($blocks, [new Cluster('F0123456789abcdef', $blocks, 1.0, true)]);
            },
            'read'      => static fn (ClusterCache $store, string $src): ?array => $store->load(self::fixtureBlocks()),
        ];

        yield 'AstCache' => [
            'construct' => static fn (string $dir): AstCache => new AstCache($dir),
            'plant'     => static function (AstCache $store, string $src): void {
                $store->put($src, self::fixtureStmts());
            },
            'read'      => static fn (AstCache $store, string $src): ?array => $store->get($src),
        ];

        yield 'TokenCache' => [
            'construct' => static fn (string $dir): TokenCache => new TokenCache($dir),
            'plant'     => static function (TokenCache $store, string $src): void {
                $store->put($src, [new Token(\T_OPEN_TAG, '<?php ', 1, 0)]);
            },
            'read'      => static fn (TokenCache $store, string $src): ?array => $store->get($src),
        ];
    }

    // ------------------------------------------------------------------
    // leg 1: symlinked roots refuse every store
    // ------------------------------------------------------------------

    /**
     * A symlinked cache root is not a trust anchor: the store switches
     * OFF, reads miss, and — the once-S64 write-side certification
     * spelled family-wide — nothing is planted THROUGH the link. The
     * target's 0775 also proves the constructor never chmods through a
     * path it did not create.
     */
    #[DataProvider('storeFamily')]
    public function testSymlinkedCacheRootIsRefusedByEveryStore(\Closure $construct, \Closure $plant, \Closure $read): void
    {
        $base   = $this->sub('link-base');
        $target = $base . '/target';
        self::mkdirMode($target, 0o775);
        $link = $base . '/link';
        self::assertTrue(@symlink($target, $link));
        $src = $this->sourceFile($base);

        $store = $construct($link);
        self::assertFalse($store->isEnabled(), 'a symlinked cache dir is not a trust anchor');
        self::assertNull($read($store, $src), 'a refused store must serve nothing');

        $plant($store, $src);
        self::assertSame([], $this->entries($target),
            'a refused store must leave zero bytes behind the refused path');
        clearstatcache(true, $target);
        self::assertSame('0775', substr(sprintf('%o', (int) fileperms($target)), -4),
            'the constructor must not chmod through a symlink');
    }

    // ------------------------------------------------------------------
    // leg 2: forgeable adopted roots are stripped and stay usable
    // ------------------------------------------------------------------

    /**
     * 0775 — precisely the mode the pre-S39 creation requests produced
     * — and 0777 both come out of adoption WRITE-clean: group/other
     * write stripped (reads are the operator's chosen posture, WRITE is
     * the forgery vector), store enabled, and the real write leg lands
     * — tightening must not silently kill the cache.
     */
    #[DataProvider('storeFamily')]
    public function testForgableAdoptedRootsAreStrippedAndStayUsable(\Closure $construct, \Closure $plant, \Closure $read): void
    {
        foreach ([0o775, 0o777] as $hostile) {
            $dir = $this->sub('adopt-' . decoct($hostile));
            self::mkdirMode($dir, $hostile);
            $src = $this->sourceFile($this->tmp);

            $store = $construct($dir);
            clearstatcache(true, $dir);
            self::assertTrue($store->isEnabled(), "tightening a 0" . decoct($hostile) . ' root is an upgrade, not a cache death');
            self::assertSame('0755', substr(sprintf('%o', (int) fileperms($dir)), -4),
                'a foreign-writable cache dir must come out of the trust path write-clean');

            $plant($store, $src);
            self::assertSame(1, count($this->entries($dir)), 'the adopted store really caches');
            self::assertNotNull($read($store, $src), 'the planted snapshot replays (cache-off would be drift, not safety)');
        }
    }

    // ------------------------------------------------------------------
    // leg 3: read-shared roots are adopted untouched
    // ------------------------------------------------------------------

    /**
     * 0755 is not forgeable — the operator's read-shared mode is left
     * verbatim, exactly as shell-S39 spelled for the framed stores.
     */
    #[DataProvider('storeFamily')]
    public function testReadSharedRootIsAdoptedUntouched(\Closure $construct, \Closure $plant, \Closure $read): void
    {
        $dir = $this->sub('read-shared');
        self::mkdirMode($dir, 0o755);

        $store = $construct($dir);
        self::assertTrue($store->isEnabled());
        clearstatcache(true, $dir);
        self::assertSame('0755', substr(sprintf('%o', (int) fileperms($dir)), -4));
    }

    // ------------------------------------------------------------------
    // leg 4: fresh roots are absolute-private under a hostile umask
    // ------------------------------------------------------------------

    /**
     * mkdir's mode argument is a REQUEST the umask masks; the guard's
     * post-mkdir chmod is not. Under a hostile 0777 the fresh root must
     * land on exactly 0700, the store must be enabled, and the first
     * real snapshot must land at the store's private blob mode (0600).
     */
    #[DataProvider('storeFamily')]
    public function testFreshRootIsAbsolutePrivateUnderHostileUmask(\Closure $construct, \Closure $plant, \Closure $read): void
    {
        $base = $this->sub('fresh');
        $dir  = $base . '/cache';
        $src  = $this->sourceFile($this->tmp);

        $previous = umask(0o777); // would mask a 0700 mkdir() request down to 0000
        try {
            $store = $construct($dir);
            clearstatcache(true, $dir);
            self::assertDirectoryExists($dir);
            self::assertSame('0700', substr(sprintf('%o', (int) fileperms($dir)), -4),
                'the fresh cache root mode is absolute, not umask-relative');
            self::assertTrue($store->isEnabled());

            $plant($store, $src);
        } finally {
            umask($previous);
        }

        $blobs = $this->entries($dir);
        self::assertSame(1, count($blobs), 'the enabled store really caches');
        clearstatcache(true, $dir . '/' . $blobs[0]);
        self::assertSame('0600', substr(sprintf('%o', (int) fileperms($dir . '/' . $blobs[0])), -4),
            'blobs are owner-only even born under a hostile 0777 umask');
    }

    // ------------------------------------------------------------------
    // leg 5: the structural belt — one guard, whole family
    // ------------------------------------------------------------------

    /**
     * The posture is uniform because it is SHARED: every disk store
     * answers forgeability through the one trait. A fifth store (or a
     * "cleanup" that drops a use statement) fails here before it can
     * quietly reintroduce the per-store divergence once-058 was born
     * from.
     */
    public function testTheWholeStoreFamilySharesTheOneGuard(): void
    {
        foreach ([IndexStore::class, ClusterCache::class, AstCache::class, TokenCache::class] as $store) {
            self::assertContains(
                EnforcesPrivateCacheDir::class,
                class_uses($store),
                "{$store} must enforce cache-dir trust through the shared guard, not a private copy",
            );
        }
    }

    /**
     * The AstCache/TokenCache adoption sites: they used to hand-roll a
     * umask-masked mkdir request in their constructors. The guard owns
     * dir creation now — the old blind `@mkdir` must not come back.
     */
    public function testParsedStoresDoNotHandRollTheirDirCreationAgain(): void
    {
        foreach ([AstCache::class, TokenCache::class] as $store) {
            $source = (string) file_get_contents(
                dirname(__DIR__, 3) . '/src/Parsing/' . (new \ReflectionClass($store))->getShortName() . '.php'
            );
            self::assertStringNotContainsString('@mkdir($this->cacheDir', $source,
                "{$store} must create its root only through the shared guard");
        }
    }

    // ------------------------------------------------------------------
    // leg 6: the E-09 Windows guard arm (once-088) — fail closed, fake nothing
    // ------------------------------------------------------------------

    /**
     * On Windows the mode law has no witnesses: fileperms mirrors owner
     * onto group/other and chmod only flips the read-only attribute yet
     * reports success. The honest posture is the trait's own doubt-rules-
     * cache-off doctrine applied to the platform: switch off BEFORE any
     * filesystem touch — no mint, no chmod theatre, no faked pass. The
     * arm is injected through {@see WindowsCacheDirDouble}, a trait-
     * composed class whose own method definition replaces the trait's
     * seam at composition time, so this is provable on a Linux runner
     * (Rule-5 caveat: string-level + double only, no Windows host).
     *
     * The pre-existing 0755 root is the load-bearing row: the POSIX legs
     * adopt that exact mode, so a store answering false here proves it
     * was the platform seam that refused, not a broken harness.
     */
    public function testWindowsGuardArmFailsClosedWithoutFakingChmodSuccess(): void
    {
        $adopted = $this->sub('windows-adopt');
        self::mkdirMode($adopted, 0o755);
        $double = new WindowsCacheDirDouble($adopted);
        self::assertFalse($double->isEnabled(),
            'a mode-blind platform cannot witness privacy — the mirror 0755 is not a trust anchor');
        clearstatcache(true, $adopted);
        self::assertSame('0755', substr(sprintf('%o', (int) fileperms($adopted)), -4),
            'the Windows arm never touches a mode it cannot verify');

        $control = new AstCache($adopted);
        self::assertTrue($control->isEnabled(),
            'control: the same witness on the host arm adopts — the switch-off above is the seam, not the double');

        $hostile = $this->sub('windows-hostile');
        self::mkdirMode($hostile, 0o777);
        self::assertFalse((new WindowsCacheDirDouble($hostile))->isEnabled());

        $cold = $this->tmp . '/windows-cold';
        self::assertFalse((new WindowsCacheDirDouble($cold))->isEnabled());
        self::assertDirectoryDoesNotExist($cold,
            'the Windows arm mints nothing it cannot protect');

        $seam = new \ReflectionMethod(AstCache::class, 'modeBitsArePlatformTruth');
        self::assertSame(DIRECTORY_SEPARATOR === '/', $seam->invoke(null),
            'the production stores answer the seam with the running host, never ambient state');
    }

    // ------------------------------------------------------------------
    // fixtures + scratch helpers
    // ------------------------------------------------------------------

    /** @return list<Block> one honest snapshot element (same grammar as ClusterCacheTest::mkblock) */
    private static function fixtureBlocks(): array
    {
        $stmts = self::fixtureStmts();
        $block = new Block(
            file: 's34.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: 's34_probe',
            ast: $stmts[0],
        );
        $block->id = 's34-a';
        $block->structuralHash = 's34-h1';
        return [$block];
    }

    /** @return list<\PhpParser\Node\Stmt> */
    private static function fixtureStmts(): array
    {
        $stmts = (new AstParser())->parseCode('<?php function s34_probe($x) { return $x; }');
        self::assertIsArray($stmts, 'fixture: the probe source parses');
        return $stmts;
    }

    /** A real readable source file OUTSIDE the cache root (save/put admission gates). */
    private function sourceFile(string $dir): string
    {
        $src = $dir . '/s34-src.php';
        self::assertDirectoryExists($dir);
        file_put_contents($src, "<?php function s34_src(\$x) { return \$x + 1; }\n");
        return $src;
    }

    private function sub(string $name): string
    {
        $path = $this->tmp . '/' . $name;
        self::assertTrue(@mkdir($path, 0o755, true));
        return $path;
    }

    /** Create-if-absent, then set the mode verbatim under umask(0). */
    private static function mkdirMode(string $dir, int $mode): void
    {
        clearstatcache(true, $dir);
        if (!is_dir($dir)) {
            self::assertTrue(@mkdir($dir, 0o777, true));
        }
        self::assertTrue(@chmod($dir, $mode));
        clearstatcache(true, $dir);
        self::assertSame(decoct($mode), substr(sprintf('%o', (int) fileperms($dir)), -3),
            'fixture: scratch root really carries the hostile mode');
    }

    /** @return list<string> bare entry names, dots excluded */
    private function entries(string $dir): array
    {
        clearstatcache(true, $dir);
        return array_values(array_filter(
            scandir($dir) ?: [],
            static fn (string $entry): bool => $entry !== '.' && $entry !== '..'
        ));
    }

    private function purge(string $dir): void
    {
        // links first (is_dir follows them — purging "through" a scratch
        // link would recurse into its target and leak the link itself).
        if (is_link($dir)) {
            @unlink($dir);
            return;
        }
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
                $this->purge($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

/**
 * E-09 Windows guard double: the same trait, the other platform seam.
 *
 * A using class's own method definition replaces the trait's at
 * composition time, so redeclaring the private static seam here (no
 * body change beyond the returned truth) lets this file prove the
 * mode-blind posture on a Linux runner. This is exactly the shape the
 * four production stores take — declare `cacheDir`, compose, enforce —
 * which doubles as a live belt that the trait's consumer contract holds.
 */
final class WindowsCacheDirDouble
{
    use EnforcesPrivateCacheDir;

    private readonly string $cacheDir;

    public function __construct(string $cacheDir)
    {
        $this->cacheDir = $cacheDir;
        $this->enforcePrivateCacheDir();
    }

    private static function modeBitsArePlatformTruth(): bool
    {
        return false; // the injected Windows truth
    }
}
