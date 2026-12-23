<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * roster-S29 (fixes roster-021) — parser-level pins for the quotePath
 * family on the log leg, no git binary needed (the finding's own prescription).
 *
 * The LONE-VERDICT mechanism in this analyzer's vocabulary: a member is
 * "lone" when its latest in-window blame commit touched NO other cluster
 * file (rename-aliased). loneCommit() reads that off the log records'
 * file lists via touches() — an `in_array` of the EMITTED path bytes
 * against the real-path alias lists. When git octal-quotes a non-ASCII
 * twin (`"s\303\274mmary.php"`), the literal can never match the real
 * name, the twin disappears from the record, touchedOther stays false,
 * and the verdict is not merely missed but FABRICATED: the ASCII twin is
 * declared changed alone when the commit in fact moved both, and a
 * fix-shaped subject escalates it to recent_lone_fix — the "Port the
 * lone fix" WARNING asserting the twin never received the fix it shared.
 * coChange() undercounts the same way (the pair never shares a hit).
 *
 * The cure is emission-side (argv gains `-c core.quotePath=false`, the
 * FileScanner::resolveDiffCohort / ScanningStage idiom this third site
 * mirrors); parseLog has NO unquote leg and never will — these pins
 * feed synthetic streams in BOTH spellings so the fabricated-vs-honest
 * contrast is permanently non-vacuous.
 *
 * The honest boundary, pinned too: quotePath=false exempts non-ASCII
 * bytes only. Git STILL quotes control bytes (tab, `"`, `\`) under the
 * flag — measured on this host — so a tab-named twin stays unmatched and
 * its lone-fabrication class is NOT cured here (that family belongs to
 * the NUL-delimited frame, roster-027's territory — since landed by
 * roster-S30). The finding raised the non-ASCII cohort; the fix is
 * scoped to it, stated as such.
 *
 * roster-S30 re-framed the stream helper below from %x1e to the %x00
 * record byte (git's new argv) — these pins are S29's non-revert proof
 * on the new framing: every expectation below is UNCHANGED.
 *
 * The private seam is driven through reflection — the same idiom as
 * ClusterHistoryRelOfTest/ClusterHistoryCutoffTest: widening loneCommit
 * and coChange to public for a test would grow the surface the S28..S46
 * chain builds behind, for zero product need.
 */
final class ClusterHistoryQuotePathTest extends TestCase
{
    /** 40-hex stand-in for a blame sha (the {40} header grammar, roster-022 untouched). */
    private const SHA = 'a0a1a2a3a4a5a6a7a8a9b0b1b2b3b4b5b6b7b8b9';

    private const SUBJECT = 'Fix threshold rounding';

    /** The real UTF-8 name on disk (raw bytes, as git must emit it under the flag). */
    private const REAL = 'sümmary.php';

    /** The legacy git-default spelling: quoted with octal-escaped UTF-8 bytes. */
    private const QUOTED = '"s\303\274mmary.php"';

    /** A name git still quotes even under quotePath=false (control byte: TAB). */
    private const TAB_REAL = "we\ttab.php";

    /** Its still-emitted quoted spelling under the flag. */
    private const TAB_QUOTED = '"we\ttab.php"';

    // ------------------------------------------------------------------ parser law

    public function testParseLogCarriesEveryEmittedPathVerbatim(): void
    {
        // No decoding, no re-spelling: the parser stores what git emitted.
        // This is why the cure must ride the argv (emission side).
        $quoted = $this->parse($this->stream(self::QUOTED));
        self::assertSame(['ascii.php', self::QUOTED], $quoted[0]['files']);
        $raw = $this->parse($this->stream(self::REAL));
        self::assertSame(['ascii.php', self::REAL], $raw[0]['files']);
        // Anti-vacuity: the two spellings are genuinely different bytes —
        // if they were equal, every "registers" pin below would be vacuous.
        self::assertNotSame(self::REAL, self::QUOTED);
        self::assertNotSame(self::TAB_REAL, self::TAB_QUOTED);
    }

    // ------------------------------------------------------------------ the fabricated verdict (legacy spelling)

    public function testLegacyQuotedStreamFabricatesTheLoneVerdict(): void
    {
        // Exactly what git 2.x printed WITHOUT the flag for a commit that
        // touched BOTH twins: the umlaut path octal-quoted.
        $records = $this->parse($this->stream(self::QUOTED));

        $lone = $this->loneCommit($records, 'ascii.php');
        self::assertIsArray($lone, 'the documented roster-021 fabrication: the quoted twin is invisible, so the shared commit reads as a LONE change of the ASCII member');
        self::assertSame(self::SHA, $lone['sha']);
        self::assertSame(self::SUBJECT, $lone['subject']);
        self::assertTrue($lone['fix'], 'a fix-shaped subject escalates the false lone to recent_lone_fix — the false CLAIM (not just a miss) the finding named');

        // The other side: the twin never appears under its real name either.
        self::assertNull($this->loneCommit($records, self::REAL));

        // coChange undercounts to zero: the pair never shares a hit.
        self::assertSame([], $this->coChange($records), 'the co-change leg loses the shared commit — undercount half of the same bug');
    }

    // ------------------------------------------------------------------ the cured verdict (flagged emission)

    public function testFlaggedRawStreamRegistersTheTwinNoLone(): void
    {
        // What the SAME commit prints under `-c core.quotePath=false`.
        $records = $this->parse($this->stream(self::REAL));

        // touchedOther is now TRUE for both sides — no lone verdict stands.
        self::assertNull($this->loneCommit($records, 'ascii.php'), 'the twin registered: the commit moved with its clone, so the lone claim is dead');
        self::assertNull($this->loneCommit($records, self::REAL));

        $co = $this->coChange($records);
        self::assertCount(1, $co, 'the shared commit now counts once for the pair');
        self::assertSame(['a' => 'ascii.php', 'b' => self::REAL, 'times' => 1], $co[0]);
    }

    // ------------------------------------------------------------------ the honest boundary

    public function testQuotePathBoundaryControlBytesRemainQuotedEvenUnderTheFlag(): void
    {
        // One record touching all three: the non-ASCII twin is cured, the
        // tab-named twin is NOT (git still quotes control bytes under
        // quotePath=false — measured on this host, see the E2E probe).
        $records = $this->parse($this->stream(self::REAL, self::TAB_QUOTED));

        self::assertNull(
            $this->loneCommit($records, 'ascii.php'),
            'the umlaut twin alone already kills the lone fabrication — the cured cohort works',
        );
        self::assertNull(
            $this->loneCommit($records, self::TAB_REAL),
            'the tab member matches nothing (its record carries the quoted literal) — no lone CLAIM for it either way at THIS seam',
        );

        $co = $this->coChange($records);
        self::assertCount(1, $co, 'only the cured pair counts; the control-byte family stays unmatched — the flag fixes the non-ASCII cohort, not all quoting');
        self::assertSame(self::REAL, $co[0]['b']);
        self::assertNotContains(self::TAB_REAL, array_column($co, 'b'), 'a claim that quotePath=false fixes ALL quoting is falsified by git semantics and by this pin');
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
     * Build the ONE-record stream the log leg would print: header line,
     * then the emitted path spellings, framed by the %x00 record byte
     * (roster-S30 switched the argv delimiter; the parse expectations
     * this helper feeds are unchanged).
     * The record always lists 'ascii.php' first — it is the member whose
     * lone verdict is at stake; the arguments are how git spells the
     * non-ASCII twin (legacy-quoted, raw under the flag, or both plus a
     * still-quoted control-byte name).
     *
     * @param list<string> $emittedPaths
     */
    private function stream(string ...$emittedPaths): string
    {
        $time = (string) (time() - 30 * 86400); // inside every sane window
        $body = self::SHA . ' ' . $time . ' ' . self::SUBJECT . "\n";
        $body .= "ascii.php\n";
        foreach ($emittedPaths as $path) {
            $body .= $path . "\n";
        }
        return "\0" . $body;
    }

    /**
     * @return list<array{sha: string, time: int, subject: string, files: list<string>}>
     */
    private function parse(string $stdout): array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'parseLog');
        /** @var list<array{sha: string, time: int, subject: string, files: list<string>}>|null $records */
        $records = $method->invoke($this->analyzer(), $stdout);
        // roster-S30: parseLog may now REFUSE (null) — these streams are
        // well-framed, so a refusal here would be the framing law
        // regressing, not an honest degrade.
        self::assertIsArray($records, 'a NUL-framed stream must never degrade — parseLog refused the very bytes the S29 pins feed it');
        return $records;
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @return array{sha: string, time: int, subject: string, fix: bool}|null
     */
    private function loneCommit(array $log, string $rel): ?array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'loneCommit');
        /** @var array{sha: string, time: int, subject: string, fix: bool}|null $lone */
        $lone = $method->invoke($this->analyzer(), $log, $rel, $this->aliasByRel(), [self::SHA => true]);
        return $lone;
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @return list<array{a: string, b: string, times: int}>
     */
    private function coChange(array $log): array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'coChange');
        /** @var list<array{a: string, b: string, times: int}> $rows */
        $rows = $method->invoke($this->analyzer(), $log, $this->aliasByRel());
        return $rows;
    }

    /** @return array<string, list<string>> */
    private function aliasByRel(): array
    {
        return [
            'ascii.php'   => ['ascii.php'],
            self::REAL    => [self::REAL],
            self::TAB_REAL => [self::TAB_REAL],
        ];
    }
}
