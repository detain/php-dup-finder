<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PhpParser\Node;
use PhpParser\ParserFactory;
use PhpParser\Token;
use PHPUnit\Framework\TestCase;
use Phpdup\Parsing\AstCache;
use Phpdup\Persistence\CacheGc;
use Phpdup\Parsing\TokenCache;

/**
 * once-S36 (php-dup-finder-once-060): the parse tier's load-time gc.
 *
 * AstCache/TokenCache blobs are content-addressed, so no name proves
 * its content still lives in a file — the liveness witness is USE:
 * writes are born fresh and every hit touches, so an aged this-shape
 * blob has been dormant a full horizon and prunes; a false prune costs
 * one re-parse (put() rewrites the slot), never a wrong result. These
 * pins sit under tests/Unit/Persistence/ because the step's locks are
 * the two tiers' homes, not tests/Unit/Parsing/.
 */
final class ParseTierCacheGcTest extends TestCase
{
    private const DORMANT = CacheGc::HORIZON_DAYS * 86400 + 3600;

    private string $root;
    private string $cacheDir;
    private string $srcA;
    private string $srcB;

    protected function setUp(): void
    {
        $this->root     = sys_get_temp_dir() . '/phpdup-s36-tier-' . uniqid();
        $this->cacheDir = $this->root . '/cache';
        mkdir($this->cacheDir, 0o700, true);
        mkdir($this->root . '/src', 0o700);
        $this->srcA = $this->root . '/src/A.php';
        $this->srcB = $this->root . '/src/B.php';
        file_put_contents($this->srcA, '<?php class A { public function f($x) { if ($x > 10) { return "a"; } return "b"; } }');
        file_put_contents($this->srcB, '<?php class B { public function g($y) { if ($y > 20) { return "c"; } return "d"; } }');
        AstCache::refuseInRootCacheReads(false);
    }

    protected function tearDown(): void
    {
        AstCache::refuseInRootCacheReads(false);
        $this->purgeDir($this->root);
    }

    private function purgeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /** @return list<Node\Stmt> */
    private function parse(string $file): array
    {
        return (new ParserFactory())->createForHostVersion()->parse(file_get_contents($file)) ?? [];
    }

    /** @return list<Token> */
    private function tokens(string $file): array
    {
        return [new Token(\T_OPEN_TAG, '<?php ', 1, 0)];
    }

    private function onlyBlob(string $pattern): string
    {
        $found = glob($this->cacheDir . '/' . $pattern);
        $this->assertIsArray($found);
        $this->assertCount(1, $found, 'exactly one blob expected under ' . $pattern);
        return $found[0];
    }

    private function age(string $file): void
    {
        touch($file, time() - self::DORMANT);
        clearstatcache(true, $file);
    }

    // ---------------------------------------------------------------- AstCache

    public function testAgedDormantAstBlobIsPrunedByNextRead(): void
    {
        // The churn the finding counted: every edit of a file orphaned its
        // old-content blob forever. Now the next cold read reaps it.
        $ast = new AstCache($this->cacheDir);
        $ast->put($this->srcA, $this->parse($this->srcA));
        $blob = $this->onlyBlob('*.cache');
        $this->age($blob);

        (new AstCache($this->cacheDir))->get($this->srcB);   // cold read of a DIFFERENT file sweeps

        $this->assertFileDoesNotExist($blob, 'an aged own-shape blob is a full horizon unused — dormant weight, pruned');
    }

    public function testOwnAgedAstBlobIsProtectedAndRenewedOnHit(): void
    {
        $ast = new AstCache($this->cacheDir);
        $ast->put($this->srcA, $this->parse($this->srcA));
        $blob = $this->onlyBlob('*.cache');
        $this->age($blob);

        $this->assertNotNull((new AstCache($this->cacheDir))->get($this->srcA),
            'the blob the triggering read serves is protected from its own sweep');
        clearstatcache(true, $blob);
        $this->assertGreaterThanOrEqual(time() - 5, (int) filemtime($blob),
            'a hit touches the blob — the horizon is a dormancy gate, use renews the witness');
    }

    public function testYoungAstBlobsAreNobodySBusiness(): void
    {
        $ast = new AstCache($this->cacheDir);
        $ast->put($this->srcA, $this->parse($this->srcA));
        $blob = $this->onlyBlob('*.cache');

        (new AstCache($this->cacheDir))->get($this->srcB);

        $this->assertFileExists($blob, 'young entries are exempt regardless of what they are');
    }

    public function testForeignAndOtherTierNamesSurviveTheAstSweep(): void
    {
        $foreign  = $this->cacheDir . '/totally-foreign.cache';          // another tool's suffix claim
        $malformed = $this->cacheDir . '/parser-v6_junk.cache';          // our prefix, not our shape (no 40-hex segment)
        $sibling  = $this->cacheDir . '/sha1ofsomesource.idx';           // the INDEX tier's suffix, aged
        file_put_contents($foreign, 'not ours');
        file_put_contents($malformed, 'not ours');
        file_put_contents($sibling, 'not ours');
        foreach ([$foreign, $malformed, $sibling] as $file) {
            $this->age($file);
        }

        (new AstCache($this->cacheDir))->get($this->srcB);

        foreach ([$foreign, $malformed, $sibling] as $file) {
            $this->assertFileExists($file, basename($file) . ' is not this sweep\'s material');
        }
    }

    public function testRefusalGateRunsAheadOfTheAstPrune(): void
    {
        // MAJOR-class inversion refused: an in-root cache on an untrusted
        // tree is read-refused (engine-006) — pruning it anyway would make
        // the gc a DELETE side-channel into the very material the gate
        // refuses to touch. The gate strictly precedes the sweep.
        $ast = new AstCache($this->cacheDir);       // writes are never gated
        $ast->put($this->srcA, $this->parse($this->srcA));
        $blob = $this->onlyBlob('*.cache');
        $this->age($blob);

        AstCache::refuseInRootCacheReads(true);
        $this->assertNull((new AstCache($this->cacheDir))->get($this->srcA), 'refused: plain miss');
        $this->assertFileExists($blob, '…and the refused tree is never pruned');

        AstCache::refuseInRootCacheReads(false);    // --trust-in-root-cache posture
        $this->assertNotNull((new AstCache($this->cacheDir))->get($this->srcA),
            'once the gate clears, the blob replays (protect + touch as usual)');
        $this->assertFileExists($blob);
    }

    // --------------------------------------------------------------- TokenCache

    public function testAgedDormantTokBlobIsPrunedByNextRead(): void
    {
        $tok = new TokenCache($this->cacheDir);
        $tok->put($this->srcA, $this->tokens($this->srcA));
        $blob = $this->onlyBlob('*.tok');
        $this->age($blob);

        (new TokenCache($this->cacheDir))->get($this->srcB);

        $this->assertFileDoesNotExist($blob, 'mirror of the AST arm: aged tok-v own-shape blobs are dormant weight');
    }

    public function testOwnAgedTokBlobIsProtectedRenewedAndForeignSurvives(): void
    {
        $tok  = new TokenCache($this->cacheDir);
        $tok->put($this->srcA, $this->tokens($this->srcA));
        $blob = $this->onlyBlob('*.tok');
        $this->age($blob);
        $stray = $this->cacheDir . '/stray.cache';       // the AST tier's suffix, aged
        file_put_contents($stray, 'not ours');
        $this->age($stray);

        $this->assertNotNull((new TokenCache($this->cacheDir))->get($this->srcA));
        $this->assertFileExists($blob, 'protected from its own sweep and kept for this run');
        clearstatcache(true, $blob);
        $this->assertGreaterThanOrEqual(time() - 5, (int) filemtime($blob));
        $this->assertFileExists($stray, '*.tok scope never eats the sibling tier\'s suffix');
    }

    public function testRefusalGateRunsAheadOfTheTokPrune(): void
    {
        $tok = new TokenCache($this->cacheDir);
        $tok->put($this->srcA, $this->tokens($this->srcA));
        $blob = $this->onlyBlob('*.tok');
        $this->age($blob);

        AstCache::refuseInRootCacheReads(true);          // engine-019: ONE shared flag
        $this->assertNull((new TokenCache($this->cacheDir))->get($this->srcA), 'refused: plain miss');
        $this->assertFileExists($blob, '…and the tok sweep is gate-bound the same way');
    }
}
