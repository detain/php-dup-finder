<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S35 (fixes roster-005) — the content-binding door on blame
 * entries. `git blame` with no rev reads the WORKING TREE, so a blame
 * answer belongs to (HEAD, path, CONTENT); the (HEAD, path) key stays
 * the bucket and every entry carries the sha1 of the bytes it answers
 * for, verified by loadBlame exactly like the head/rel legs.
 *
 * The data-honesty law these pins hold: after the change an entry can
 * NEVER answer for content it was not blamed against — including the
 * legacy pre-S35 payloads (no `content` field), which fail CLOSED as an
 * ordinary miss and self-heal in place on the next store.
 */
final class HistoryCacheContentBindingTest extends TestCase
{
    private string $dir;
    private string $cacheBase;

    protected function setUp(): void
    {
        $this->dir       = sys_get_temp_dir() . '/phpdup_s35cb_' . uniqid('t', true);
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

    /** @return array{0: HistoryCache, 1: string, 2: string} */
    private function storeWith(string $content): array
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('a1', 20);
        $key   = $cache->blameKey($head, '/proj/src/A.php');
        $sha   = str_repeat('be', 20);
        $cache->storeBlame(
            $key,
            $head,
            'src/A.php',
            $content,
            [['start' => 1, 'count' => 1, 'sha' => $sha], ['start' => 2, 'count' => 1, 'sha' => null]],
            [$sha => ['author' => 'A', 'time' => 5, 'msg' => 'm']],
            ['src/Old.php'],
        );
        return [$cache, $head, $key];
    }

    public function testStoredEntryAnswersOnlyForTheContentItWasBoundTo(): void
    {
        $before = "<?php\nreturn 1;\n";
        [$cache, $head, $key] = $this->storeWith(sha1($before));

        self::assertNotNull(
            $cache->loadBlame($key, $head, 'src/A.php', sha1($before)),
            'the blamed bytes are the authority — a matching live hash hits',
        );

        // The exact roster-005 scenario: the tree moves under a stable
        // HEAD. Same key, same head, same rel — only the content hash
        // differs, and that alone must turn the stale entry into a miss.
        $edited = "<?php\nreturn 2;\n";
        self::assertNull(
            $cache->loadBlame($key, $head, 'src/A.php', sha1($edited)),
            'an edited working tree may never read the pre-edit blame',
        );
    }

    public function testPayloadCarriesTheContentLegAndTheRunMapAtTheCurrentVersion(): void
    {
        $content = sha1('<?php // A.php' . "\n");
        [$cache, $head, $key] = $this->storeWith($content);

        $path = $this->cacheBase . '/history/blame/' . $key . '.json';
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);
        self::assertSame(2, $decoded['v'], 'roster-S38 IS the version event (run maps); the content leg itself rode v1 unchanged');
        self::assertSame($content, $decoded['content'], 'the answer records the bytes it was blamed against');
        self::assertSame($head, $decoded['head']);
        self::assertSame('src/A.php', $decoded['rel']);
        self::assertArrayHasKey('runs', $decoded, 'the compact run map is the payload shape');
        self::assertArrayNotHasKey('lines', $decoded, 'the per-line shape is gone from new writes');
    }

    public function testV1PerLinePayloadIsHonestlyRefusedAndSelfHeals(): void
    {
        // roster-S38 CACHE-COMPAT stance: old per-line entries are REFUSED
        // via the version gate, not translated. This is the cross-poison
        // spine (r26 class): a payload written by the OLD writer must land
        // as an ordinary SILENT miss under the new reader — never a
        // misparse, never an error — and self-heal on the next store.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c3', 20);
        $key   = $cache->blameKey($head, '/p/V1.php');

        $v1 = [
            'v'        => 1,
            'head'     => $head,
            'rel'      => 'V1.php',
            'content'  => sha1('bound bytes'),
            'lines'    => [1 => str_repeat('0d', 20), 2 => null],
            'commits'  => [str_repeat('0d', 20) => ['author' => 'L', 'time' => 4, 'msg' => 'legacy']],
            'previous' => [],
        ];
        $blameDir = $this->cacheBase . '/history/blame';
        mkdir($blameDir, 0o700, true);
        file_put_contents($blameDir . '/' . $key . '.json', json_encode($v1, JSON_UNESCAPED_SLASHES) ?: '');

        self::assertNull(
            $cache->loadBlame($key, $head, 'V1.php', sha1('bound bytes')),
            'the version gate misses a v1 payload even when every other leg matches — no per-line map is ever misread as a run map',
        );
        self::assertSame([], $cache->replayNotes(), 'the v-gate miss is the file\'s silent posture (shape drift is an ordinary miss, not a poisoning accusation)');

        $healed = str_repeat('0e', 20);
        $cache->storeBlame($key, $head, 'V1.php', sha1('bound bytes'), [['start' => 1, 'count' => 1, 'sha' => $healed]], [$healed => ['author' => 'H', 'time' => 6, 'msg' => 'healed']], []);
        $hit = $cache->loadBlame($key, $head, 'V1.php', sha1('bound bytes'));
        self::assertNotNull($hit, 'self-heal in place under the same key');
        self::assertSame([['start' => 1, 'count' => 1, 'sha' => $healed]], $hit->runs);
    }

    public function testV2PayloadWithALinesKeyIsRefusedNotHalfRead(): void
    {
        // Right version, wrong shape (a mis-tagged writer, a hand-plant):
        // the shape leg refuses on the absent `runs` key before any other
        // leg is consulted — no compatibility shim reads `lines` at v2.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c3', 20);
        $key   = $cache->blameKey($head, '/p/MIX.php');
        $mix   = [
            'v'        => 2,
            'head'     => $head,
            'rel'      => 'MIX.php',
            'content'  => sha1('bound bytes'),
            'lines'    => [1 => str_repeat('0d', 20)],
            'commits'  => [str_repeat('0d', 20) => ['author' => 'L', 'time' => 4, 'msg' => 'm']],
            'previous' => [],
        ];
        $blameDir = $this->cacheBase . '/history/blame';
        mkdir($blameDir, 0o700, true);
        file_put_contents($blameDir . '/' . $key . '.json', json_encode($mix, JSON_UNESCAPED_SLASHES) ?: '');

        self::assertNull($cache->loadBlame($key, $head, 'MIX.php', sha1('bound bytes')), 'lines at v2 is not a run map — refuse, never translate');
    }

    public function testLegacyPayloadWithoutContentFieldFailsClosed(): void
    {
        // The CACHE-COMPAT proof the contract demands: an entry written
        // by the pre-S35 store (exact v1 shape, no `content` key) must
        // NEVER be read back as a blame answer. roster-S38 keeps the
        // outcome and moves the door forward — it fails the version gate
        // ahead of the content verifier now — degrading to the same
        // ordinary miss, then self-healing in place when the analyzer
        // re-stores under the unchanged key.
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('c3', 20);
        $key   = $cache->blameKey($head, '/p/B.php');

        $legacy = [
            'v'        => 1,
            'head'     => $head,
            'rel'      => 'B.php',
            'lines'    => [1 => str_repeat('0d', 20)],
            'commits'  => [str_repeat('0d', 20) => ['author' => 'L', 'time' => 4, 'msg' => 'legacy']],
            'previous' => [],
        ];
        $blameDir = $this->cacheBase . '/history/blame';
        mkdir($blameDir, 0o700, true);
        file_put_contents($blameDir . '/' . $key . '.json', json_encode($legacy, JSON_UNESCAPED_SLASHES) ?: '');

        self::assertNull(
            $cache->loadBlame($key, $head, 'B.php', sha1('anything live')),
            'a legacy entry can only ever miss — stale-hit reading wrong blame is impossible',
        );

        // Self-heal in place: the next store under the SAME key carries
        // the content leg and the run map, and the entry answers again.
        $live = sha1('<?php // B.php live' . "\n");
        $cache->storeBlame($key, $head, 'B.php', $live, [['start' => 1, 'count' => 1, 'sha' => str_repeat('0e', 20)]], [str_repeat('0e', 20) => ['author' => 'H', 'time' => 6, 'msg' => 'healed']], []);
        self::assertNotNull($cache->loadBlame($key, $head, 'B.php', $live), 'the healed entry binds to live content');
    }

    public function testBlameKeyDomainIsUnchangedByTheContentBinding(): void
    {
        // roster-S38 (gc) and roster-S41 (envelope keys) downstream pin:
        // the filename domain is untouched — bucket naming stays
        // substr(head,0,8) + '-' + sha256(abs path) of the RAW path
        // bytes, matching every neighbour layer (S32 capture-side scrub
        // and S34 derived indexes both key paths raw, never scrubbed).
        $cache = new HistoryCache($this->cacheBase);
        $head  = str_repeat('ab', 20);
        $abs   = '/proj/süme/Мы file.php';
        self::assertSame(
            substr($head, 0, 8) . '-' . hash('sha256', $abs),
            $cache->blameKey($head, $abs),
        );
    }
}
