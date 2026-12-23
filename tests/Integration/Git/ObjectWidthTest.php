<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\BlameIndex;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S31 (fixes roster-022) — the hex-width law for the Git family.
 *
 * The finding: every hex-sha regex in the history leg was written
 * `[0-9a-f]{40}` — sha1-era. A `git init --object-format=sha256`
 * repository answers rev-parse/blame/log with 64-hex shas, so HEAD read
 * null, blame streams died as "not porcelain", and the members landed in
 * the honest-looking-but-false `no_repository` bucket while the note
 * claimed the files sat "outside any git repository".
 *
 * The cure is the widening, one consistent form at every parse site:
 * `{40,64}`. The rationale for the bounded range over a strict
 * `({40}|{64})` alternation: object-format is a REPO-GLOBAL setting —
 * one repository's porcelain output is fixed-width (40 in a sha1 repo,
 * 64 in a sha256 repo), and git never emits an intermediate width.
 * The range therefore accepts exactly the two real producers plus a
 * hypothetical middle that no git version can print; no downstream arm
 * can be fooled by bytes git never writes. The same globality is why
 * there is deliberately NO mixed-width refusal pin below: a stream that
 * mixes 40- and 64-hex belongs to no repository, so a pin asserting the
 * parser rejects one would pin fictional grammar. Both shapes are pinned
 * independently instead — and each on BOTH parse legs.
 *
 * Tier-1 posture (this file): pure synthetic streams, no git binary.
 * The 64-hex fixtures are hand-constructed deterministically —
 * str_repeat('a', 64) as the 'a'-padded real-shaped record and the
 * well-known empty-input sha256 digest as the second — mirroring the
 * byte-exact fixtures of BlameIndexTest/ClusterHistoryNulFrameTest.
 * Real-repo proof rides Sha256RepositoryE2ETest (feature-probed).
 */
final class ObjectWidthTest extends TestCase
{
    /** A 40-hex commit sha (sha1 repo width) — the pre-existing producer. */
    private const SHA1_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SHA1_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** git's null sha at sha1 width — uncommitted working-tree lines. */
    private const SHA1_ZERO = '0000000000000000000000000000000000000000';

    /** A 64-hex commit sha (sha256 repo width) — the roster-022 producer. */
    private const SHA64_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** The real-world-shaped 64-hex digest: sha256 of the empty input. */
    private const SHA64_B = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** git's null sha at sha256 width — the BlameIndex arm beyond the regexes. */
    private const SHA64_ZERO = '0000000000000000000000000000000000000000000000000000000000000000';

    // ------------------------------------------------------------------ blame leg

    /**
     * Porcelain shape byte-mirroring BlameIndexTest::streamWithRename():
     * first occurrence carries the metadata block, repeats are 3-field,
     * the zero-sha block is the uncommitted line, `previous` names the
     * rename-boundary path.
     *
     * @param string $main   the blamed commit sha (either width)
     * @param string $prev   the boundary-parent sha (same width)
     * @param string $zero   the all-zero null sha (same width)
     */
    private function blameStream(string $main, string $prev, string $zero): string
    {
        return implode("\n", [
            $main . ' 1 1 4',
            'author Alice',
            'author-mail <alice@example.com>',
            'author-time 1700000000',
            'author-tz +0000',
            'committer Alice',
            'committer-mail <alice@example.com>',
            'committer-time 1700000100',
            'committer-tz +0000',
            'summary Initial import',
            'previous ' . $prev . ' lib/old-name.php',
            'boundary',
            "\t<?php",
            $main . ' 2 2 4',
            "\t\$x = 1;",
            $zero . ' 3 3 4',
            'author Not Committed Yet',
            'author-mail <uncommitted@example.com>',
            'author-time 1900000000',
            'committer-time 1900000000',
            'summary Not Committed Yet',
            "\t\$y = 2;",
            $main . ' 4 4 4',
            "\t}",
            '',
        ]);
    }

    public function testBlameParsesSixtyFourHexPorcelain(): void
    {
        $index = BlameIndex::parse($this->blameStream(self::SHA64_A, self::SHA64_B, self::SHA64_ZERO));

        self::assertNotNull($index, 'a 64-hex blame stream is real porcelain — it must parse, not degrade to unmeasurable');
        self::assertSame(
            [1 => self::SHA64_A, 2 => self::SHA64_A, 3 => null, 4 => self::SHA64_A],
            $index->lineMap(),
            'the 64-hex line map binds byte-exact; the all-zero line maps to null like its 40-hex sibling',
        );
        self::assertSame(
            [['start' => 1, 'count' => 2, 'sha' => self::SHA64_A], ['start' => 3, 'count' => 1, 'sha' => null], ['start' => 4, 'count' => 1, 'sha' => self::SHA64_A]],
            $index->runs,
            'the run map is the stored shape at either width (roster-S38)',
        );
        $commit = $index->commit(self::SHA64_A);
        self::assertIsArray($commit);
        self::assertSame('Alice', $commit['author'], 'author/summary parsing is untouched by the wider hex (header regex only)');
        self::assertSame(1700000100, $commit['time'], 'committer-time still answers the landing time');
        self::assertSame('Initial import', $commit['msg']);
        self::assertSame(['lib/old-name.php'], $index->previousPaths, 'the `previous` header carries a 64-hex parent sha and still yields its path alias');
    }

    public function testBlameSixtyFourHexNullShaIsNoCommit(): void
    {
        // Beyond the three regex sites, BlameIndex compared the uncommitted
        // marker against a 40-char ZERO_SHA constant. A 64-zero sha that
        // survives the widened header would then read as a FIRST
        // occurrence of a real commit — git ships a full metadata block
        // for the pseudo-commit — so 'Not Committed Yet' would materialize
        // as a commit with a future-ish timestamp and pollute every date
        // verdict. The null sha is all-zero at the REPO'S width; the test
        // is value-identity, not a 40-char literal.
        $index = BlameIndex::parse($this->blameStream(self::SHA64_A, self::SHA64_B, self::SHA64_ZERO));

        self::assertNotNull($index);
        self::assertNull($index->commit(self::SHA64_ZERO), 'the 64-zero all-zero sha is NOT a commit');
        self::assertNull($index->lastTouch(3, 3), 'an all-uncommitted span has no committed answer at either width');
        $touch = $index->lastTouch(2, 3);
        self::assertIsArray($touch);
        self::assertSame(self::SHA64_A, $touch['sha'], 'a span straddling a 64-zero uncommitted line answers from its committed part — the phantom never surfaces');
    }

    public function testBlameStillParsesFortyHexPorcelain(): void
    {
        // Non-regression pinned at this site too (BlameIndexTest holds the
        // whole-family proof): the 40-hex producer keeps every binding.
        $index = BlameIndex::parse($this->blameStream(self::SHA1_A, self::SHA1_B, self::SHA1_ZERO));

        self::assertNotNull($index, 'the sha1-era stream must never regress');
        self::assertSame(
            [1 => self::SHA1_A, 2 => self::SHA1_A, 3 => null, 4 => self::SHA1_A],
            $index->lineMap(),
        );
        self::assertNull($index->commit(self::SHA1_ZERO));
        self::assertSame(['lib/old-name.php'], $index->previousPaths);
    }

    public function testBlameRefusesOverlongSixtyFiveHexHeaderToken(): void
    {
        // Widening must not blur the boundary: git prints fixed widths, so
        // a 65-hex token is garbage and stays garbage — the unknown-grammar
        // arm condemns the whole stream exactly as the roster law demands.
        $index = BlameIndex::parse($this->blameStream(str_repeat('a', 65), self::SHA64_B, self::SHA64_ZERO));

        self::assertNull($index, 'the {40,64} range refuses 65+ hex — fixed-width producers need no fuzzy tail');
    }

    // ------------------------------------------------------------------ log leg

    private function analyzer(): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:   ['/x'],
            exclude: [],
            history: true,
        ));
    }

    /** The b70b08d (roster-S30) NUL framing — one record per separator. */
    private function nul(string $sha, int $time, string $subject, string ...$files): string
    {
        return "\0" . $sha . ' ' . $time . ' ' . $subject . "\n"
            . ($files === [] ? '' : implode("\n", $files) . "\n");
    }

    /**
     * @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null
     */
    private function parseLog(string $stdout): ?array
    {
        $method  = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'parseLog');
        $records = $method->invoke($this->analyzer(), $stdout);
        self::assertTrue($records === null || is_array($records), 'parseLog answers array or null — nothing else');
        /** @var list<array{sha: string, time: int, subject: string, files: list<string>}>|null $records */
        return $records;
    }

    public function testLogParsesSixtyFourHexHeadersWholeStream(): void
    {
        $stream = $this->nul(self::SHA64_B, 1700000300, 'Add shared formatter twins', 'c.php', 'd.php')
            . $this->nul(self::SHA64_A, 1700000100, 'Seed twin pair', 'a.php');
        $records = $this->parseLog($stream);

        self::assertIsArray($records, 'a 64-hex log stream is real git output — parseLog must not refuse it');
        self::assertCount(2, $records, 'the whole stream rides: selective loss stays the roster-027 failure mode this widens nothing about');
        self::assertSame(self::SHA64_B, $records[0]['sha'], 'the 64-hex sha survives byte-exact for bySha pairing and lone-commit arithmetic');
        self::assertSame(1700000300, $records[0]['time']);
        self::assertSame('Add shared formatter twins', $records[0]['subject']);
        self::assertSame(['c.php', 'd.php'], $records[0]['files']);
        self::assertSame(self::SHA64_A, $records[1]['sha']);
    }

    public function testLogStillParsesFortyHexHeaders(): void
    {
        // Non-regression at this site: the sha1-era stream parses exactly
        // as before (NulFrameTest holds the family-wide proof).
        $records = $this->parseLog($this->nul(self::SHA1_A, 1700000100, 'Seed twin pair', 'a.php'));

        self::assertIsArray($records);
        self::assertCount(1, $records);
        self::assertSame(self::SHA1_A, $records[0]['sha']);
    }

    public function testLogRefusesOverlongSixtyFiveHexRecord(): void
    {
        // The roster-S30 law is width-blind: one bad header condemns the
        // WHOLE stream, never the neighbours — a 65-hex header is a bad
        // header at the widened site exactly as it was at the old one.
        $stream = $this->nul(str_repeat('a', 65), 1700000100, 'phantom', 'a.php')
            . $this->nul(self::SHA64_A, 1700000200, 'real', 'b.php');

        self::assertNull($this->parseLog($stream), 'no partial parse: the 65-hex record condemns the stream, the good neighbour rides it as nothing');
    }

    // ------------------------------------------------------------------ cache leg

    public function testHistoryCacheKeysAndHeadEqualityHoldSixtyFourHex(): void
    {
        // No schema event: the cache stores the head sha as a plain JSON
        // string and keys on substr(head, 0, 8) — both width-agnostic.
        // This pin proves it on the real store instead of asserting the
        // reading, so a future fixed-40 assumption HERE reddens a test.
        $dir     = sys_get_temp_dir() . '/phpdup_s31_cache_' . uniqid('t', true);
        $cache   = new HistoryCache($dir);
        $relPath = 'a.php';
        $absPath = '/fixture/' . $relPath;

        $blameKey = $cache->blameKey(self::SHA64_A, $absPath);
        self::assertStringStartsWith('aaaaaaaa-', $blameKey, 'the 8-char head prefix is taken from the 64-hex head exactly as from a 40-hex one');
        $cache->storeBlame($blameKey, self::SHA64_A, $relPath, sha1(''), [['start' => 1, 'count' => 1, 'sha' => self::SHA64_A]], [self::SHA64_A => ['author' => 'Alice', 'time' => 1700000100, 'msg' => 'Seed']], []);
        $hit = $cache->loadBlame($blameKey, self::SHA64_A, $relPath, sha1(''));
        self::assertNotNull($hit, 'a 64-hex head round-trips through the blame cache');
        self::assertSame([1 => self::SHA64_A], $hit->lineMap());
        self::assertNull(
            $cache->loadBlame($blameKey, self::SHA1_A, $relPath, sha1('')),
            'head equality still refuses a cross-repo replay — the 64-hex head is not interchangeable with a 40-hex one',
        );

        $logKey = $cache->logKey(self::SHA64_A, 1700000000);
        self::assertSame('aaaaaaaa-1700000000', $logKey);
        $records = [['sha' => self::SHA64_A, 'time' => 1700000100, 'subject' => 'Seed', 'files' => ['a.php']]];
        $cache->storeLog($logKey, self::SHA64_A, 1700000000, $records);
        self::assertSame($records, $cache->loadLog($logKey, self::SHA64_A, 1700000000), 'the 64-hex sha rides the log cache byte-exact');

        $this->removeDir($dir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
