<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S36 (fixes roster-007) — the VENUE leg of the invalid-UTF-8 story.
 *
 * shell-S50 (4a09cc7) routed HistoryCache::writeJson through Phpdup\Util\Json
 * (src/Git/HistoryCache.php:251 — `Json::encode($payload,
 * JSON_UNESCAPED_SLASHES)`; SAFETY_FLAGS at src/Util/Json.php:31 add
 * JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), so a latin-1 byte in
 * commit metadata can no longer throw out of the encode and lose the whole
 * cache entry mid-analysis. The route arrived pre-existing at this lane's
 * booking, so this file ships as the verify-and-close pin, not a src edit.
 *
 * This pairs belt-and-braces with roster-S32 (c40af74): that scrub substitutes
 * forge bytes at the PRODUCER (ControlText::substitute on the subject capture,
 * src/Git/ClusterHistoryAnalyzer.php:864-870). The pins below BYPASS the
 * producer entirely — raw forged bytes are fed DIRECTLY to the cache writers
 * — proving the writer venue itself never kills the run and never emits
 * invalid JSON, whatever reached it.
 *
 * Why "never a throw" is load-bearing here and not merely hygiene: the
 * correlate sidecar is called from ReportStage.php:666-679 inside an UNCAUGHT
 * block, so a JsonException escaping the cache write would abort the whole
 * analysis — flatly violating the sidecar's documented contract, "each
 * degrades to an honest 'unmeasurable' row plus one aggregated note, never a
 * fatal, never an exit-code change" (src/Git/ClusterHistoryAnalyzer.php:19).
 *
 * Every pin is non-vacuous by construction: each substituted world carries a
 * control arm showing the pre-S50 native encode (JSON_THROW_ON_ERROR without
 * JSON_INVALID_UTF8_SUBSTITUTE) reddens on the same bytes.
 */
final class HistoryCacheJsonVenueTest extends TestCase
{
    private const FORGE = "\xFF\xFE";

    /** UTF-8 bytes of U+FFFD.REPLACEMENT CHARACTER. */
    private const REPLACEMENT_BYTES = "\xEF\xBF\xBD";

    private string $dir;
    private string $cacheBase;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup_hcv_' . uniqid('t', true);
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
     * A latin-1 author and a forged-bytes msg survive store→load with the
     * hostile bytes substituted (never a miss, never a throw): the writer
     * degrades the record, the reader still answers.
     */
    public function testForgedBlameMetadataRoundTripsSubstituted(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('a1', 20);
        $sha   = str_repeat('be', 20);
        $key   = $cache->blameKey($head, '/proj/src/A.php');
        $content = sha1('<?php // A.php as blamed' . "\n");

        $cache->storeBlame(
            $key,
            $head,
            'src/A.php',
            $content,
            [['start' => 1, 'count' => 1, 'sha' => $sha]],
            [$sha => [
                'author' => 'Jos' . "\xE9" . ' ' . self::FORGE,
                'time'   => 5,
                'msg'    => 'fix ' . self::FORGE . ' login ' . self::FORGE,
            ]],
            ['src/Old.php'],
        );

        $hit = $cache->loadBlame($key, $head, 'src/A.php', $content);
        self::assertNotNull($hit, 'hostile metadata must not kill the cache entry');

        $expectedAuthor = 'Jos' . self::REPLACEMENT_BYTES . ' ' . self::REPLACEMENT_BYTES . self::REPLACEMENT_BYTES;
        $expectedMsg    = 'fix ' . self::REPLACEMENT_BYTES . self::REPLACEMENT_BYTES
            . ' login ' . self::REPLACEMENT_BYTES . self::REPLACEMENT_BYTES;

        $commit = $hit->commit($sha);
        self::assertNotNull($commit);
        self::assertSame($expectedAuthor, $commit['author'] ?? null, 'each invalid byte lands as one U+FFFD');
        self::assertSame($expectedMsg, $commit['msg'] ?? null);
        self::assertSame(5, $commit['time'] ?? null);

        $this->assertWrittenFileIsValidJson($this->cacheBase . '/history/blame/' . $key . '.json');
    }

    /**
     * Same venue, log sidecar: a forged subject (and a latin-1 file name)
     * round-trip substituted, and the plan's JSON_UNESCAPED_SLASHES flag is
     * honoured in the written bytes — paths ride as "src/A.php", never
     * "src\/A.php".
     */
    public function testForgedLogSubjectRoundTripsSubstitutedAndSlashesStayUnescaped(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c3', 20);
        $key   = $cache->logKey($head, 1700000000);

        $cache->storeLog($key, $head, 1700000000, [[
            'sha'      => str_repeat('de', 20),
            'time'     => 1,
            'subject'  => 'merge ' . self::FORGE . ' branch',
            'files'    => ['src/A.php', 'src/Jos' . "\xE9" . '.php'],
        ]]);

        $records = $cache->loadLog($key, $head, 1700000000);
        self::assertNotNull($records, 'hostile subject must not kill the cache entry');
        self::assertCount(1, $records);

        $expectedSubject = 'merge ' . self::REPLACEMENT_BYTES . self::REPLACEMENT_BYTES . ' branch';
        self::assertSame($expectedSubject, $records[0]['subject']);
        self::assertSame(
            ['src/A.php', 'src/Jos' . self::REPLACEMENT_BYTES . '.php'],
            $records[0]['files'],
        );

        $path = $this->cacheBase . '/history/log/' . $key . '.json';
        $this->assertWrittenFileIsValidJson($path);
        $raw = (string) file_get_contents($path);
        self::assertStringContainsString('src/A.php', $raw, 'JSON_UNESCAPED_SLASHES rides the venue call');
        self::assertStringNotContainsString('\\/', $raw, 'no slash escapes survive in the record voice');
    }

    /**
     * The sidecar contract leg: driving forged bytes through BOTH public
     * writers and their readers throws nothing at all — no JsonException, no
     * TypeError, no notice. A throwable escaping here would abort the whole
     * history run from ReportStage.php:666-679's uncaught block.
     */
    public function testForgedWritesNeverThrowFromTheVenue(): void
    {
        try {
            $cache = new HistoryCache($this->cacheBase);
            $head  = str_repeat('f0', 20);
            $sha   = str_repeat('0d', 20);

            $blameKey = $cache->blameKey($head, '/p/C.php');
            $content  = sha1('<?php // C' . "\n");
            $cache->storeBlame($blameKey, $head, 'C.php', $content, [['start' => 1, 'count' => 1, 'sha' => $sha]],
                [$sha => ['author' => self::FORGE, 'time' => 1, 'msg' => self::FORGE]], []);
            self::assertNotNull($cache->loadBlame($blameKey, $head, 'C.php', $content));

            $logKey = $cache->logKey($head, 1);
            $cache->storeLog($logKey, $head, 1,
                [['sha' => $sha, 'time' => 1, 'subject' => self::FORGE, 'files' => [self::FORGE]]]);
            self::assertNotNull($cache->loadLog($logKey, $head, 1));
        } catch (\Throwable $e) {
            self::fail('cache venue must degrade, never throw: ' . $e::class . ' — ' . $e->getMessage());
        }
    }

    /**
     * Non-vacuity control: the PRE-S50 native spelling (JSON_THROW_ON_ERROR
     * alone) reddens on the very same forged payload this venue absorbs — so
     * pins 1-3 would go red if the route were ever regressed to the raw call.
     */
    public function testNativeEncodeWithoutSubstituteThrowsOnTheSameBytes(): void
    {
        $payload = ['subject' => 'merge ' . self::FORGE . ' branch'];

        $threw = false;
        try {
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $threw = true;
        }
        self::assertTrue($threw, 'control: the old raw venue must still reject these bytes');

        // And the routed venue's own voice on the same payload saves them.
        $saved = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        self::assertIsString($saved);
    }

    private function assertWrittenFileIsValidJson(string $path): void
    {
        self::assertFileExists($path);
        $raw = (string) file_get_contents($path);
        self::assertTrue(mb_check_encoding($raw, 'UTF-8'), 'written JSON must be valid UTF-8');
        self::assertIsArray(json_decode($raw, true), 'written JSON must decode');
    }
}
