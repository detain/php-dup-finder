<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S30 (fixes roster-027) — NUL record framing on the git-log leg.
 *
 * The finding: `--format=%x1e%H %ct %s` framed records with RS, a byte a
 * commit subject MAY legally carry (subjects hold any byte but newline).
 * A crafted `fix\x1e` subject forged a record boundary; worse, a carrier
 * commit could embed a whole fake header for a sha ALREADY PARSED
 * (log streams newest-first, bySha is last-wins, and an older carrier's
 * subject parses AFTER the victim's own record): the victim's real
 * both-twins file list was replaced by the carrier's one-file list,
 * touchedOther went blind, and the flagship recent_lone_fix verdict was
 * FABRICATED from subject bytes — plus the orphan chunk failed the
 * header regex and died silently: SELECTIVE record loss, the exact
 * failure mode a framing law must make impossible.
 *
 * The cure: frame records with NUL. A commit object cannot carry a NUL
 * byte (git's loose-object header terminates at NUL; `git commit -F -`
 * rejects NUL in messages; argv cannot even transport one), so the
 * delimiter is unforgable and RS/US-shaped bytes ride the header
 * regex's byte-wise `(.*)$` capture (no /u: `.` is any-but-newline) as
 * inert subject DATA.
 *
 * The belt: parseLog refuses a stream whose framing is inconsistent
 * (missing/garbage leading separator, an empty separator gap, a chunk
 * whose first line is not a header) by returning null for the WHOLE
 * stream — logFor then degrades the entire log leg to the dates-only
 * law, which ClassifyTest pins can never mint recent_lone_fix
 * (testDegradedModeNeverFabricatesLoneFix). Honest degradation of
 * everything, never silent loss of one.
 *
 * Pairs with roster-S37 (forged replay via cache): framing kills the
 * SOURCE, S37's fences kill the REPLAY — the cache round-trip pin below
 * proves this step leaves the payload shape byte-untouched (no schema
 * event), so S37's fences are the replay door's only new lock.
 *
 * Parser-level pins drive the private seams through reflection — the
 * idiom established by ClusterHistoryRelOfTest/CutoffTest/QuotePathTest.
 */
final class ClusterHistoryNulFrameTest extends TestCase
{
    /** The newest commit in the fixtures — it touches BOTH twins. */
    private const SHA_V = 'b0b1b2b3b4b5b6b7b8b9c0c1c2c3c4c5c6c7c8c9';

    /** An older carrier commit — it touches twin.php only. */
    private const SHA_E = 'e0e1e2e3e4e5e6e7e8e9f0f1f2f3f4f5f6f7f8f9';

    /** The victim's honest subject (no fix word — any 'fix' claim for V would be minted, not earned). */
    private const VICTIM_SUBJECT = 'refactor extract helper';

    private const TWIN_A = 'ascii.php';
    private const TWIN_B = 'twin.php';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup_s30_' . uniqid('t', true);
        mkdir($this->dir . '/cache', 0o775, true);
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

    // ------------------------------------------------------------------ the delimiter is unforgable

    public function testSubjectCarryingLegacyRsByteSurvivesWholeWithExactCount(): void
    {
        // The finding's literal craft: a subject `fix\x1e`. Under the OLD
        // argv this split the stream; under NUL framing RS is just data.
        $stream = $this->nul(self::SHA_E, $this->ago(31), "fix\x1e", 'a.php')
            . $this->nul(self::SHA_V, $this->ago(30), self::VICTIM_SUBJECT, 'b.php');
        $records = $this->parse($stream);

        self::assertIsArray($records, 'a well-framed stream is never a refusal');
        self::assertCount(2, $records, 'exact count: the embedded RS completed no boundary');
        self::assertSame(self::SHA_E, $records[0]['sha']);
        self::assertSame("fix\x1e", $records[0]['subject'], 'the legacy delimiter rides the record as data, byte-exact');
        self::assertSame(['a.php'], $records[0]['files'], 'no file list was severed');
        self::assertSame(self::SHA_V, $records[1]['sha']);
        self::assertSame(self::VICTIM_SUBJECT, $records[1]['subject'], 'the neighbour record survived the would-be split');
        self::assertSame(['b.php'], $records[1]['files']);
    }

    public function testFlagshipForgeCannotRewriteTheVictimRecord(): void
    {
        $timeV = $this->ago(30);
        $timeE = $this->ago(31);
        // The full-power forge from the finding's mechanism: carrier E's
        // subject embeds a COMPLETE fake header for the victim sha V
        // (fix-shaped, same timestamp so the window can't disprove it),
        // followed by E's real one-file list — pre-S30, the fake header
        // chunk parsed AFTER V's honest record and bySha[V] became
        // {subject: fix, files: [twin.php]}: ascii.php's twin contact
        // vanished and loneCommit(V) minted the flagship verdict.
        $forged = "wip \x1e" . self::SHA_V . ' ' . $timeV . ' fix';
        $stream = $this->nul(self::SHA_V, $timeV, self::VICTIM_SUBJECT, self::TWIN_A, self::TWIN_B)
            . $this->nul(self::SHA_E, $timeE, $forged, self::TWIN_B);
        $records = $this->parse($stream);

        self::assertIsArray($records);
        self::assertCount(2, $records, 'the fake header rode E\'s subject and completed nothing');
        $bySha = [];
        foreach ($records as $record) {
            $bySha[$record['sha']] = $record;
        }
        self::assertSame(self::VICTIM_SUBJECT, $bySha[self::SHA_V]['subject'], 'the victim record keeps its honest subject — no rewrite');
        self::assertSame([self::TWIN_A, self::TWIN_B], $bySha[self::SHA_V]['files'], 'the victim keeps its BOTH-twins file list — twin contact cannot be erased from subject bytes');
        self::assertSame($timeE, $bySha[self::SHA_E]['time'], 'the carrier rides as itself (time proves it is not the forged fragment)');
        self::assertSame($forged, $bySha[self::SHA_E]['subject'], 'the entire forged payload survives as the carrier\'s inert subject DATA');

        // The verdict law the finding flagged: sha V may never reappear
        // as a fix-shaped lone claim.
        self::assertNull(
            $this->loneCommit($records, self::TWIN_A, [self::SHA_V => true]),
            'ascii.php: V moved with its twin (real files intact) — no lone claim stands; the fabricated {fix,[twin.php]} V is dead',
        );
        $loneB = $this->loneCommit($records, self::TWIN_B, [self::SHA_V => true, self::SHA_E => true]);
        self::assertTrue(
            $loneB === null || $loneB['sha'] !== self::SHA_V,
            'twin.php: any lone claim must ride a REAL record, never the subject-forged rewrite of V — got ' . json_encode($loneB),
        );

        // Honest-by-law note (documented, not asserted as a verdict): E
        // genuinely touched only twin.php and E's own message bytes
        // genuinely spell 'fix', so loneCommit for twin.php MAY honestly
        // pick E — that is the classify rule working on truthful
        // evidence. What died is the WRONG-SHA / REWRITTEN-FILE-LIST
        // fabrication the finding named.
    }

    // ------------------------------------------------------------------ the belt: whole-stream refusal

    public function testLegacyRsFramedStreamDegradesTheWholeStreamNotOneRecord(): void
    {
        // Exactly the bytes the pre-S30 argv printed (RS framing, honest
        // subjects, real files): foreign framing is REFUSED as a whole —
        // never half-parsed into a plausible partial log.
        $legacy = $this->rs(self::SHA_V, $this->ago(30), self::VICTIM_SUBJECT, self::TWIN_A, self::TWIN_B)
            . $this->rs(self::SHA_E, $this->ago(31), 'docs bump', self::TWIN_B);
        self::assertNull($this->parse($legacy), 'a stream that does not start with the record separator is not trusted at all — the dates-only law, not a selective read');

        // The same refusal law on the FORGED legacy shape (the finding's
        // pre-fix stream verbatim): refusal, never the 3-chunk split with
        // the rewritten victim the old parser silently produced.
        $forgedLegacy = $this->rs(self::SHA_V, $this->ago(30), self::VICTIM_SUBJECT, self::TWIN_A, self::TWIN_B)
            . $this->rs(self::SHA_E, $this->ago(31), "wip \x1e" . self::SHA_V . ' ' . $this->ago(30) . ' fix', self::TWIN_B);
        self::assertNull($this->parse($forgedLegacy), 'subject bytes get no second life through the framing belt either');

        // The chain's tail is classify()'s degraded mode (logAvailable =
        // false): recent_lone_fix is UNREACHABLE without the log leg —
        // already pinned by ClusterHistoryClassifyTest's
        // testDegradedModeNeverFabricatesLoneFix. The link here is the
        // direct proof that this refusal feeds exactly that arm:
        $timeV = $this->ago(30);
        $got = ClusterHistoryAnalyzer::classify(
            ['members' => [
                ['file' => self::TWIN_A, 'last' => ['sha' => self::SHA_V, 'time' => $timeV, 'msg' => 'm'], 'lone' => null, 'author' => null],
                ['file' => self::TWIN_B, 'last' => ['sha' => self::SHA_V, 'time' => $timeV, 'msg' => 'm'], 'lone' => null, 'author' => null],
            ], 'activity' => true],
            false,
            [$timeV, $timeV],
            $timeV - 100,
        );
        self::assertNotSame(ClusterHistoryAnalyzer::VERDICT_RECENT_LONE_FIX, $got['verdict'], 'the whole-stream degradation lands the stream in the dates-only law — no lone claim is mintable there');
        self::assertSame('in_sync', $got['verdict'], 'absence of divergence evidence is reported as in_sync, never as a fabricated divergence');
    }

    public function testFramingAnomaliesRefuseTheWholeStream(): void
    {
        $good = $this->nul(self::SHA_V, $this->ago(30), 'refactor', self::TWIN_A);

        self::assertNull($this->parse(substr($good, 1)), 'leading separator missing (truncated head) — refuse');
        self::assertNull($this->parse('x' . $good), 'garbage before the first separator — refuse');
        self::assertNull($this->parse($good . "\0"), 'trailing separator with no record behind it — a gap git never emits — refuse');
        self::assertNull($this->parse("\0\0" . substr($good, 1)), 'two separators, no record between — refuse');
        self::assertNull(
            $this->parse($good . "\0" . 'not a header' . "\n" . self::TWIN_A . "\n"),
            'an orphan chunk that is not a header is the roster-027 selective-loss shape itself — the neighbour may NOT keep parsing',
        );
    }

    public function testEmptyStreamStaysARealZeroAnswerNotAFramingRefusal(): void
    {
        // The pre-existing honest zero (no commits in the window) must
        // survive the new strictness unchanged: [] is data, null is a
        // refusal, and the two answer different questions.
        $records = $this->parse('');
        self::assertIsArray($records);
        self::assertSame([], $records);
    }

    // ------------------------------------------------------------------ delimiter-shaped bytes are data

    public function testDelimiterShapedSubjectBytesRideTheHeaderCaptureAsData(): void
    {
        // Which guard sees them: the header regex /^([0-9a-f]{40}) (\d+) (.*)$/
        // with NO /u modifier — `.` matches every byte except \n and $
        // anchors the single subject line (%s cannot carry \n by git's
        // own definition; bodies are never emitted, the format has no %b).
        $subject = "merge \x1e \x1f \x01 \x0b done \x7f keep";
        $records = $this->parse($this->nul(self::SHA_V, $this->ago(30), $subject, self::TWIN_A));
        self::assertIsArray($records);
        self::assertCount(1, $records);
        self::assertSame($subject, $records[0]['subject'], 'every legacy-delimiter and control-shaped byte carries through byte-exact as inert subject data');
        self::assertSame([self::TWIN_A], $records[0]['files']);
    }

    // ------------------------------------------------------------------ cache law (S37 pairing)

    public function testCacheRoundTripCarriesTheForgedBytesWithPayloadShapeUnchanged(): void
    {
        $cache = new HistoryCache($this->dir . '/cache');
        $head  = str_repeat('5e', 20);
        $key   = $cache->logKey($head, 1_700_000_000);
        $records = [
            ['sha' => self::SHA_V, 'time' => 1_700_000_600, 'subject' => self::VICTIM_SUBJECT, 'files' => [self::TWIN_A, self::TWIN_B]],
            ['sha' => self::SHA_E, 'time' => 1_700_000_500, 'subject' => "wip \x1e" . self::SHA_V . ' 1700000600 fix', 'files' => [self::TWIN_B]],
        ];
        $cache->storeLog($key, $head, 1_700_000_000, $records);

        self::assertSame($records, $cache->loadLog($key, $head, 1_700_000_000), 'the store round-trips delimiter-shaped bytes byte-exact — framing is a GIT-BOUNDARY law; the cache contract (list of {sha,time,subject,files}) is payload shape, unchanged (no JsonSchemaSpec::SCHEMA_VERSION event)');

        $path    = $this->dir . '/cache/history/log/' . $key . '.json';
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);
        self::assertSame(['v', 'head', 'since', 'records'], array_keys($decoded), 'the four payload keys ride byte-untouched — roster-S37 (replay fences for a poisoned cache) is the FUTURE door this step only cites; framing kills the source, S37 fences the replay');
    }

    // ------------------------------------------------------------------ seam drivers

    private function analyzer(): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:   ['/x'],
            exclude: [],
            history: true,
        ));
    }

    /**
     * One record as the FIXED argv (`--format=%x00%H %ct %s --name-only`)
     * emits it: separator, header line, then the file lines.
     *
     * @param list<string> $files
     */
    private function nul(string $sha, int $time, string $subject, string ...$files): string
    {
        return "\0" . $sha . ' ' . $time . ' ' . $subject . "\n"
            . ($files === [] ? '' : implode("\n", $files) . "\n");
    }

    /** The PRE-S30 framing (%x1e separator) — the belt's hostile input. */
    private function rs(string $sha, int $time, string $subject, string ...$files): string
    {
        return "\x1e" . $sha . ' ' . $time . ' ' . $subject . "\n"
            . ($files === [] ? '' : implode("\n", $files) . "\n");
    }

    /** @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null */
    private function parse(string $stdout): ?array
    {
        $method  = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'parseLog');
        $records = $method->invoke($this->analyzer(), $stdout);
        self::assertTrue($records === null || is_array($records), 'parseLog answers array or null — nothing else');
        /** @var list<array{sha: string, time: int, subject: string, files: list<string>}>|null $records */
        return $records;
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @param array<string, true> $blameShas
     * @return array{sha: string, time: int, subject: string, fix: bool}|null
     */
    private function loneCommit(array $log, string $rel, array $blameShas): ?array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'loneCommit');
        $lone   = $method->invoke($this->analyzer(), $log, $rel, $this->aliasByRel(), $blameShas);
        self::assertTrue($lone === null || is_array($lone));
        /** @var array{sha: string, time: int, subject: string, fix: bool}|null $lone */
        return $lone;
    }

    /** @return array<string, list<string>> */
    private function aliasByRel(): array
    {
        return [
            self::TWIN_A => [self::TWIN_A],
            self::TWIN_B => [self::TWIN_B],
        ];
    }

    /** Inside the analyzer's default 12-month window (the cutoffTime loneCommit compares against). */
    private function ago(int $days): int
    {
        return time() - $days * 86400;
    }
}
