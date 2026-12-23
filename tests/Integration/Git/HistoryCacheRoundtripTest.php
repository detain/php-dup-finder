<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * Item 4.2 — the sidecar cache law: a hit must round-trip the parsed
 * answer, and EVERY failure mode (missing file, foreign JSON, version
 * drift, head drift, unwritable root) must degrade to a silent miss.
 * The cache is an optimisation; git remains the only source of truth.
 */
final class HistoryCacheRoundtripTest extends TestCase
{
    private string $dir;
    private string $cacheBase;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup_hc_' . uniqid('t', true);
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

    public function testBlameRoundTrip(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('a1', 20);
        $sha   = str_repeat('be', 20);
        $key   = $cache->blameKey($head, '/proj/src/A.php');

        // roster-S35: the blame answer belongs to the blamed bytes — the
        // round trip carries the content hash through store and load.
        // roster-S38: the payload leg is the run map.
        $content = sha1('<?php // A.php as blamed' . "\n");
        $runs    = [
            ['start' => 1, 'count' => 1, 'sha' => $sha],
            ['start' => 2, 'count' => 1, 'sha' => null],
        ];

        $cache->storeBlame($key, $head, 'src/A.php', $content, $runs, [$sha => ['author' => 'A', 'time' => 5, 'msg' => 'm']], ['src/Old.php']);

        $hit = $cache->loadBlame($key, $head, 'src/A.php', $content);
        self::assertNotNull($hit);
        self::assertSame($runs, $hit->runs, 'the run map round-trips field-exact, sha null included');
        self::assertSame([1 => $sha, 2 => null], $hit->lineMap(), 'the expansion still answers the historic per-line question');
        self::assertSame(5, $hit->commit($sha)['time'] ?? null);
        self::assertSame(['src/Old.php'], $hit->previousPaths);
    }

    public function testHeadDriftFileDriftAndVersionRotAllMiss(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c3', 20);
        $key   = $cache->blameKey($head, '/p/B.php');
        // The drift arms stay single-cause: every load passes the same
        // content hash it stored with, so only head/rel/shape ever differ
        // (the content leg's own door is HistoryCacheContentBindingTest).
        $content = sha1('<?php // B.php as blamed' . "\n");
        $cache->storeBlame($key, $head, 'B.php', $content, [['start' => 1, 'count' => 1, 'sha' => $head]], [$head => ['author' => 'B', 'time' => 1, 'msg' => 'm']], []);

        self::assertNotNull($cache->loadBlame($key, $head, 'B.php', $content));
        self::assertNull($cache->loadBlame($key, str_repeat('d4', 20), 'B.php', $content), 'a moved HEAD invalidates the entry');
        self::assertNull($cache->loadBlame($key, $head, 'renamed/B.php', $content), 'a renamed path invalidates the entry');

        // Rot the stored shape: a foreign version must miss, not crash.
        // roster-S38 rode the payload to v2, so the rot arm now plants a
        // FAR future version — any value but the mint's own must miss.
        $path = $this->cacheBase . '/history/blame/' . $key . '.json';
        $raw  = (string) file_get_contents($path);
        file_put_contents($path, str_replace('"v":2', '"v":99', $raw));
        self::assertNull($cache->loadBlame($key, $head, 'B.php', $content), 'version rot degrades to a miss');

        file_put_contents($path, '{ not json');
        self::assertNull($cache->loadBlame($key, $head, 'B.php', $content), 'a corrupt file degrades to a miss');
    }

    public function testLogRoundTripAndMisses(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('e5', 20);
        $key   = $cache->logKey($head, 1_700_000_000);
        $records = [
            ['sha' => str_repeat('f6', 20), 'time' => 1_700_000_500, 'subject' => 'Fix x', 'files' => ['a.php', 'b.php']],
        ];
        $cache->storeLog($key, $head, 1_700_000_000, $records);

        self::assertSame($records, $cache->loadLog($key, $head, 1_700_000_000));
        self::assertNull($cache->loadLog($key, $head, 1_700_000_001), 'a different window day misses by design');
    }

    public function testEmptyCacheDirDisablesEverythingSilently(): void
    {
        $cache = new HistoryCache('');
        self::assertTrue($cache->disabled());
        $cache->storeBlame('k', str_repeat('0a', 20), 'x.php', sha1(''), [], [], []);
        self::assertNull($cache->loadBlame('k', str_repeat('0a', 20), 'x.php', sha1('')));
    }

    public function testBlameHitRebuildsUsableIndex(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('a1', 20);
        $sha   = str_repeat('9f', 20);
        $key   = $cache->blameKey($head, '/p/C.php');
        $cache->storeBlame($key, $head, 'C.php', sha1('<?php // C.php' . "\n"), [['start' => 3, 'count' => 1, 'sha' => $sha]], [$sha => ['author' => 'C', 'time' => 9, 'msg' => 'msg']], []);

        $hit = $cache->loadBlame($key, $head, 'C.php', sha1('<?php // C.php' . "\n"));
        self::assertInstanceOf(BlameIndex::class, $hit);
        self::assertSame(['sha' => $sha, 'time' => 9, 'msg' => 'msg'], $hit->lastTouch(1, 10));
    }

    public function testStoreLogSurvivesRawRepoBytesBySubstitutingThemInPlace(): void
    {
        // shell-S50: the cache write is a RECORD lane. Git subjects are raw
        // repository bytes (core.quotePath=false keeps names literal), and a
        // latin-1/invalid byte in ONE commit subject used to throw out of
        // the strict encode and lose the WHOLE log entry mid-analysis —
        // turning an optimisation into a recurring cache miss. Through the
        // venue the hostile byte lands as U+FFFD inside its subject line and
        // every record survives; clean subjects are byte-identical to the
        // old write (the venue only adds safety flags on top).
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('cd', 20);
        $key   = $cache->logKey($head, 100);

        $cache->storeLog($key, $head, 100, [
            ['sha' => str_repeat('be', 20), 'time' => 5, 'subject' => "caf\xE9 \xB1\x31 latin-1 drift", 'files' => ['src/A.php']],
            ['sha' => str_repeat('ad', 20), 'time' => 7, 'subject' => 'clean ascii subject', 'files' => ['src/B.php']],
        ]);

        $hit = $cache->loadLog($key, $head, 100);
        self::assertNotNull($hit, 'the whole cache entry survives one hostile byte');
        self::assertCount(2, $hit);
        self::assertStringContainsString("\u{FFFD}", $hit[0]['subject']);
        self::assertSame('clean ascii subject', $hit[1]['subject'], 'clean records ride untouched');
        self::assertSame(['src/A.php'], $hit[0]['files']);
    }
}
