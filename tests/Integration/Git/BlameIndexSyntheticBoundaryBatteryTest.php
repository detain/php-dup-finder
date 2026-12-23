<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use PHPUnit\Framework\TestCase;

/**
 * roster-S46 — the synthetic-stdout battery for the blame parse leg: the
 * two shapes the git-leg unit tests hid before this family landed.
 *
 * Seals (per-pin, cross-referenced in reviews/exec/roster-S46.impl.md):
 *  - roster-022 × boundary arm (S31 0ea0751): the header grammar carries a
 *    documented `^\^?` caret arm for boundary commits. Until this file NO
 *    test in the repo fed a caret-prefixed header to BlameIndex::parse at
 *    ANY width — the caret/width cross product (caret×64-hex parses, and
 *    caret×65-hex still refuses, i.e. the `\^?` prefix does not shift the
 *    {40,64} boundary) was unpinned. ObjectWidthTest pins the bare
 *    headers at both widths; it never emits a caret.
 *  - roster-021 blame leg (S29 62e0f39): the quotePath knob rides the LOG
 *    leg's argv, and ClusterHistoryQuotePathTest pins the log parse leg.
 *    The BLAME leg has no knob: git either emits C-quoted ("caf\303\251")
 *    or raw-UTF-8 paths depending on repo config, and the parser must
 *    carry both spellings VERBATIM (no unquote, no reject) into the alias
 *    set that feeds co-change credit. Unpinned at BlameIndex level until
 *    now (the measured git-binary side rides Integration's
 *    GitHistoryQuotePathE2ETest; the synthetic unit side is this file).
 *
 * Tier-1 posture: byte-built streams, no git binary, no clock reads —
 * every timestamp is the fixed literal 1700000000 (S34-M1 law).
 */
final class BlameIndexSyntheticBoundaryBatteryTest extends TestCase
{
    private const SHA1_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SHA1_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const SHA64_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** The well-known sha256 of the empty input — real-shaped 64-hex. */
    private const SHA64_B = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /**
     * Metadata block git prints on a commit's first header — byte-exact
     * shape of ObjectWidthTest::blameStream(), reduced to the consumed
     * keys (author/author-time/committer-time/summary) plus the inert
     * family so the dispatch admits it exactly as real git emits.
     */
    private static function metaBlock(): array
    {
        return [
            'author Alice',
            'author-mail <alice@example.com>',
            'author-time 1700000000',
            'author-tz +0000',
            'committer Alice',
            'committer-mail <alice@example.com>',
            'committer-time 1700000000',
            'committer-tz +0000',
            'summary Boundary import',
        ];
    }

    /**
     * One boundary commit owning lines 1–2: caret-prefixed first header
     * (with its count declaration), full metadata, then the in-region
     * 3-field continuation header and both content lines.
     */
    private static function caretStream(string $sha): string
    {
        return implode("\n", array_merge(
            ['^' . $sha . ' 1 1 2'],
            self::metaBlock(),
            ['filename lib/boot.php', "\t<?php", $sha . ' 2 2', "\t\$x = 1;", ''],
        ));
    }

    public function testCaretBoundaryHeaderParsesAtFortyHexWithStrippedSha(): void
    {
        $index = BlameIndex::parse(self::caretStream(self::SHA1_A));

        self::assertNotNull($index, 'a caret-prefixed boundary header is documented porcelain — it must parse');
        self::assertSame(
            [1 => self::SHA1_A, 2 => self::SHA1_A],
            $index->lineMap(),
            'the caret is bookkeeping: the stored run sha is the BARE hex, so downstream commit lookups never carry it',
        );
        $commit = $index->commit(self::SHA1_A);
        self::assertIsArray($commit);
        self::assertSame('Boundary import', $commit['msg']);
        self::assertSame(['lib/boot.php'], $index->previousPaths, 'the caret is invisible to the alias grammar — the plain filename path rides byte-exact');
    }

    public function testCaretBoundaryHeaderParsesAtSixtyFourHex(): void
    {
        // roster-022 × caret: pre-S31 the header regex was {40}; a
        // sha256 repo's boundary commit hit BOTH unpinned arms at once.
        // A pre-series parser refuses this stream (the 64-hex fails the
        // {40} anchor, falls to the metadata dispatch as an unknown word
        // and returns null) — this pin fails there and passes at tip.
        $index = BlameIndex::parse(self::caretStream(self::SHA64_A));

        self::assertNotNull($index, 'the caret arm and the widened hex are independent grammar; both together is a real sha256 boundary commit');
        self::assertSame([1 => self::SHA64_A, 2 => self::SHA64_A], $index->lineMap());
    }

    public function testCaretDoesNotShiftTheHexWidthBoundary(): void
    {
        // 65 hex after the caret is not porcelain at any repo width. The
        // `\^?` prefix must not give the over-wide stream a second chance:
        // it dies in the metadata dispatch exactly like its caret-free
        // sibling (already pinned bare in ObjectWidthTest).
        self::assertNull(
            BlameIndex::parse(self::caretStream(self::SHA64_A . 'a')),
            'caret + 65-hex must refuse the whole stream — the width bound is checked after the caret, not instead of it',
        );
    }

    public function testCQuotedNonAsciiRenameAliasRidesTheBlameLegVerbatim(): void
    {
        // roster-021 blame leg: default repo config emits octal-escaped,
        // double-quoted paths for non-ASCII names. Both spellings below
        // are LITERAL BACKSLASH-SEQUENCE bytes (git never sends the raw
        // é in this dialect). The parser must neither unquote nor reject:
        // the quoted form is one opaque alias string, byte-identical,
        // exactly like the log leg's parseLog law.
        $stream = implode("\n", array_merge(
            [self::SHA1_A . ' 1 1 1'],
            self::metaBlock(),
            ['previous ' . self::SHA1_B . ' "caf\303\251.php"', 'filename "caf\303\251.php"', "\t\$x = 1;", ''],
        ));

        $index = BlameIndex::parse($stream);

        self::assertNotNull($index, 'a C-quoted alias must not poison the blame stream (log-leg law mirrored)');
        self::assertSame(
            ['"caf\303\251.php"'],
            $index->previousPaths,
            'quotes and backslash-octals ride as DATA — no fabricated decode, one alias (filename and previous name the same path)',
        );
        self::assertSame([1 => self::SHA1_A], $index->lineMap());
    }

    public function testRawUtf8AliasParsesAtSixtyFourHexVerbatim(): void
    {
        // S29 × S31 interaction: a sha256 repo with core.quotePath=false
        // (the log leg's own flag) emits RAW UTF-8 bytes. The blame parse
        // leg sees both dialects; here the rename alias crosses on a
        // 64-hex `previous` line and a raw filename — every byte survives
        // as the answer, and the raw two-composite-char é is not confused
        // with the C-quoted form above.
        $cafeRaw = "caf\xc3\xa9.php";
        $stream = implode("\n", array_merge(
            [self::SHA64_B . ' 1 1 1'],
            self::metaBlock(),
            ['previous ' . self::SHA64_A . ' ' . $cafeRaw, 'filename ' . $cafeRaw, "\t\$x = 1;", ''],
        ));

        $index = BlameIndex::parse($stream);

        self::assertNotNull($index);
        self::assertSame(
            [$cafeRaw],
            $index->previousPaths,
            'raw UTF-8 bytes ride byte-identical (a byte-mangled alias would silently starve co-change credit)',
        );
    }
}
