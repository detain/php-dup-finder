<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use PHPUnit\Framework\TestCase;

/**
 * roster-S39 (fixes roster-052) — the cheap first-word dispatch must parse
 * EXACTLY what the historic up-to-12-regex cascade parsed. This is the
 * grammar-spine pin, not a smoke test:
 *
 *  - the REAL captured porcelain fixture (git blame --porcelain over a
 *    planted authoring-time repo; committed as captured bytes, no git
 *    execution in this test) parses to a frozen old-cascade answer
 *    asserted literally and again by xxh64 over the same var_export
 *    substrate the authoring-time pre/post diff ran on;
 *  - the adversarial keyword/trap corpus carries the old parser's digest
 *    per case (accepted shapes) or the outright null assertion (rejects),
 *    so 'authorX …', bare 'author', ' summary …' leading-space, uppercase,
 *    'author-time 12 ', hex39/hex65 previous, 'previous boundary' with no
 *    trailing space, empty-value filename/author and 'summary ' (empty
 *    value ACCEPTED — (.*) semantics) are pinned identically to the
 *    cascade;
 *  - CRLF posture is as-captured: the fixture is pure-LF real git output,
 *    and the $-before-final-newline PCRE nuance cannot bite because the
 *    parser splits on \n and each subject therefore carries none —
 *    embedded CR arms (author-cr accepted-with-scrub, summary-cr,
 *    author-time-cr rejected) pin the byte behavior the subjects do share.
 *
 * Expectations move ONLY by re-running the OLD parser (git blob of the
 * pre-S39 BlameIndex.php) — weakening any case here violates acceptance.
 */
final class BlameIndexParseEquivalenceTest extends TestCase
{
    /** Fixture drift guard: the captured bytes are the authority, not a rerollable snapshot. */
    private const FIXTURE_MD5 = '0d5573c2996c7d9e5d509df07eb7c0d6';

    /** xxh64 of the old cascade's var_export of the real-fixture parse. */
    private const REAL_FROZEN_DIGEST = '5c894ab73fcae3ec';

    public function testFixtureBytesAreTheCapturedOnes(): void
    {
        self::assertSame(
            self::FIXTURE_MD5,
            md5_file(self::fixturePath()),
            'the committed porcelain capture must be the exact authoring-time bytes'
        );
    }

    public function testRealCapturedPorcelainParsesToTheFrozenOldCascadeAnswer(): void
    {
        $index = BlameIndex::parse((string) file_get_contents(self::fixturePath()));
        self::assertNotNull($index, 'captured real git blame --porcelain must parse');

        $frozen = var_export([
            'runs' => $index->runs,
            'commits' => $index->commits,
            'previousPaths' => $index->previousPaths,
        ], true);
        self::assertSame(self::REAL_FROZEN_DIGEST, hash('xxh64', $frozen));

        // The same answer, human-readable: three committed regions from
        // one root commit split by the edit commits, one uncommitted run
        // (sha null) at the tail, committer-time binding as the answer to
        // time, and both rename aliases (a.php from previous+filename,
        // b.php from filename) in the sorted path list.
        $expected = array (
  'runs' => 
  array (
    0 => 
    array (
      'start' => 1,
      'count' => 8,
      'sha' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2',
    ),
    1 => 
    array (
      'start' => 9,
      'count' => 1,
      'sha' => 'cd275ef9608e4337cc06d408a5d97ca674ad8308',
    ),
    2 => 
    array (
      'start' => 10,
      'count' => 2,
      'sha' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2',
    ),
    3 => 
    array (
      'start' => 12,
      'count' => 2,
      'sha' => 'cd275ef9608e4337cc06d408a5d97ca674ad8308',
    ),
    4 => 
    array (
      'start' => 14,
      'count' => 1,
      'sha' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2',
    ),
    5 => 
    array (
      'start' => 15,
      'count' => 3,
      'sha' => '0bb485a6ed9101e35b9e2ee1f0cb2c6a7555280b',
    ),
    6 => 
    array (
      'start' => 18,
      'count' => 3,
      'sha' => NULL,
    ),
  ),
  'commits' => 
  array (
    'f2c3fff9166cb1026530494c6b05b2f583b7dfb2' => 
    array (
      'author' => 'Ada O Brien',
      'time' => 1673024400,
      'msg' => 'author fake summary filename previous x',
    ),
    'cd275ef9608e4337cc06d408a5d97ca674ad8308' => 
    array (
      'author' => 'Ben Two-Word',
      'time' => 1676158200,
      'msg' => 'change beta and add delta',
    ),
    '0bb485a6ed9101e35b9e2ee1f0cb2c6a7555280b' => 
    array (
      'author' => 'Cy Empty',
      'time' => 1709384400,
      'msg' => '(0bb485a6ed9101e35b9e2ee1f0cb2c6a7555280b)',
    ),
  ),
  'previousPaths' => 
  array (
    0 => 'a.php',
    1 => 'b.php',
  ),
);
        self::assertSame($expected, [
            'runs' => $index->runs,
            'commits' => $index->commits,
            'previousPaths' => $index->previousPaths,
        ]);
        self::assertSame($expected['commits']['f2c3fff9166cb1026530494c6b05b2f583b7dfb2']['time'], 1673024400, 'committer-time must answer, not author-time (1672930800)');
    }

    public function testFixtureExercisesEveryKeywordBranch(): void
    {
        $words = [];
        foreach (explode("\n", (string) file_get_contents(self::fixturePath())) as $line) {
            if ($line === '' || $line[0] === "\t") {
                continue;
            }
            $sep = strpos($line, ' ');
            $words[$sep === false ? $line : substr($line, 0, $sep)] = true;
        }
        foreach ([
            'author', 'author-mail', 'author-time', 'author-tz',
            'committer', 'committer-mail', 'committer-time', 'committer-tz',
            'summary', 'previous', 'filename', 'boundary',
        ] as $keyword) {
            self::assertArrayHasKey($keyword, $words, "fixture must keep covering the '{$keyword}' branch");
        }
    }

    /**
     * Every accepted corpus stream replays the OLD cascade's digest: the
     * var_export substrate runs over [runs, commits, previousPaths], so a
     * different captured value, a different run merge, or a silently
     * accepted trap all break the pin.
     */
    public function testCorpusAcceptedShapesReplayOldCascadeDigests(): void
    {
        $expected = [
            'author-value' => '04575c209aad73e5',
            'author-double-space' => 'b8d53bdcb37ae736',
            'author-tab-value' => '1c0211d75becf75f',
            'author-cr' => '340f9af1f54dff54',
            'author-time' => '719558614033301f',
            'committer-time-after-author-time' => '422b09602d8163cb',
            'summary-value' => '5a3294e5ec087d61',
            'summary-empty' => 'd4a50448d65ba6b8',
            'summary-inner-spaces' => 'fdaecc6327951be8',
            'summary-keyword-like' => '350e3133e3e0b7b5',
            'summary-cr' => 'b477f0165d31a9e3',
            'previous-hex-path' => '744e561d956824fb',
            'previous-hex45' => 'dfb74d482c31e0b1',
            'previous-hex64' => 'dfb74d482c31e0b1',
            'previous-boundary' => 'ae40b6a1f6b5d594',
            'previous-path-spaces' => '1fd58a27242788fa',
            'filename-path' => '284fbcbbb688dc5c',
            'filename-path-spaces' => '1fd58a27242788fa',
            'inert-committer' => 'ae40b6a1f6b5d594',
            'inert-committer-empty' => 'ae40b6a1f6b5d594',
            'inert-author-mail' => 'ae40b6a1f6b5d594',
            'inert-author-tz' => 'ae40b6a1f6b5d594',
            'inert-committer-mail' => 'ae40b6a1f6b5d594',
            'inert-committer-tz' => 'ae40b6a1f6b5d594',
            'boundary-exact' => 'ae40b6a1f6b5d594',
            'full-block' => '55b89da0c9a1965e',
            'multi-run' => '77e4f4ceb7924c7e',
        ];
        foreach (self::corpus() as $name => $stream) {
            if (!isset($expected[$name])) {
                continue;
            }
            $index = BlameIndex::parse($stream);
            self::assertNotNull($index, "corpus case '{$name}' must parse (old cascade accepted it)");
            $frozen = var_export([
                'runs' => $index->runs,
                'commits' => $index->commits,
                'previousPaths' => $index->previousPaths,
            ], true);
            self::assertSame($expected[$name], hash('xxh64', $frozen), "corpus case '{$name}' diverged from the old cascade answer");
        }
    }

    /** No case may float free: every corpus stream is pinned by digest or by null. */
    public function testEveryCorpusCaseIsPinned(): void
    {
        $accepted = array_keys([
            'author-value' => 1,
            'author-double-space' => 1,
            'author-tab-value' => 1,
            'author-cr' => 1,
            'author-time' => 1,
            'committer-time-after-author-time' => 1,
            'summary-value' => 1,
            'summary-empty' => 1,
            'summary-inner-spaces' => 1,
            'summary-keyword-like' => 1,
            'summary-cr' => 1,
            'previous-hex-path' => 1,
            'previous-hex45' => 1,
            'previous-hex64' => 1,
            'previous-boundary' => 1,
            'previous-path-spaces' => 1,
            'filename-path' => 1,
            'filename-path-spaces' => 1,
            'inert-committer' => 1,
            'inert-committer-empty' => 1,
            'inert-author-mail' => 1,
            'inert-author-tz' => 1,
            'inert-committer-mail' => 1,
            'inert-committer-tz' => 1,
            'boundary-exact' => 1,
            'full-block' => 1,
            'multi-run' => 1,
        ]);
        $rejected = [
            'author-empty',
            'author-bare',
            'author-prefix-trap',
            'author-uppercase',
            'author-leading-space',
            'author-tab-after-keyword',
            'author-time-negative',
            'author-time-trailing-space',
            'author-time-cr',
            'author-time-empty',
            'author-time-bare',
            'author-time-plus',
            'author-time-hexish',
            'timezone-not-tz',
            'timezone-keyword',
            'summary-bare',
            'previous-hex65',
            'previous-hex39',
            'previous-empty-path',
            'previous-no-path',
            'previous-nonhex',
            'previous-boundary-only',
            'filename-empty',
            'filename-bare',
            'filenameX',
            'inert-committer-bare',
            'inert-author-mail-prefix',
            'boundary-space',
            'boundaryX',
            'unknown-key',
            'unknown-lower',
        ];
        $names = array_merge($accepted, $rejected);
        sort($names);
        $corpus = array_keys(self::corpus());
        sort($corpus);
        self::assertSame($names, $corpus, 'the digest+null tables must cover the corpus exactly, no unpinned case');
        self::assertEquals([], array_intersect($accepted, $rejected), 'a case is never both accepted and rejected');
    }

    /**
     * The reject spine: lines the cascade refused (prefix traps, bare
     * keywords, empty required values, bad digit/hex shapes, unknown
     * grammar) must halt the WHOLE stream to null identically.
     */
    public function testCorpusTrapsStillRejectToNull(): void
    {
        $rejects = [
            'author-empty',
            'author-bare',
            'author-prefix-trap',
            'author-uppercase',
            'author-leading-space',
            'author-tab-after-keyword',
            'author-time-negative',
            'author-time-trailing-space',
            'author-time-cr',
            'author-time-empty',
            'author-time-bare',
            'author-time-plus',
            'author-time-hexish',
            'timezone-not-tz',
            'timezone-keyword',
            'summary-bare',
            'previous-hex65',
            'previous-hex39',
            'previous-empty-path',
            'previous-no-path',
            'previous-nonhex',
            'previous-boundary-only',
            'filename-empty',
            'filename-bare',
            'filenameX',
            'inert-committer-bare',
            'inert-author-mail-prefix',
            'boundary-space',
            'boundaryX',
            'unknown-key',
            'unknown-lower',
        ];
        $corpus = self::corpus();
        foreach ($rejects as $name) {
            self::assertArrayHasKey($name, $corpus);
            self::assertNull(BlameIndex::parse($corpus[$name]), "corpus case '{$name}' must stay rejected");
        }
    }

    public function testFullMetadataBlockAnswerIsFrozen(): void
    {
        $index = BlameIndex::parse(self::corpus()['full-block']);
        self::assertNotNull($index);
        $expected = array (
  'runs' => 
  array (
    0 => 
    array (
      'start' => 1,
      'count' => 2,
      'sha' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2',
    ),
  ),
  'commits' => 
  array (
    'f2c3fff9166cb1026530494c6b05b2f583b7dfb2' => 
    array (
      'author' => 'Ada O Brien',
      'time' => 1673024400,
      'msg' => 'author fake summary filename previous x',
    ),
  ),
  'previousPaths' => 
  array (
    0 => 'a.php',
  ),
);
        self::assertSame($expected, [
            'runs' => $index->runs,
            'commits' => $index->commits,
            'previousPaths' => $index->previousPaths,
        ]);
    }

    public function testMultiRunWithUncommittedTailIsFrozen(): void
    {
        $index = BlameIndex::parse(self::corpus()['multi-run']);
        self::assertNotNull($index);
        $expected = array (
  'runs' => 
  array (
    0 => 
    array (
      'start' => 2,
      'count' => 1,
      'sha' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2',
    ),
    1 => 
    array (
      'start' => 2,
      'count' => 1,
      'sha' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2',
    ),
    2 => 
    array (
      'start' => 3,
      'count' => 1,
      'sha' => NULL,
    ),
  ),
  'commits' => 
  array (
    'f2c3fff9166cb1026530494c6b05b2f583b7dfb2' => 
    array (
      'author' => 'A',
      'time' => 2,
      'msg' => 's1',
    ),
  ),
  'previousPaths' => 
  array (
    0 => 'old/x.php',
    1 => 'x.php',
  ),
);
        self::assertSame($expected, [
            'runs' => $index->runs,
            'commits' => $index->commits,
            'previousPaths' => $index->previousPaths,
        ]);
    }

    private static function fixturePath(): string
    {
        return __DIR__ . '/fixtures/blame-porcelain-real.txt';
    }

    /**
     * The keyword/trap corpus. Each wrapped case rides a COMPLETE base
     * metadata block (author/author-time/summary) so a rejection can only
     * come from the case line's own grammar, never from the
     * missing-metadata gate; an accepted case's value is visible in the
     * frozen digest (override order author-time then committer-time is the
     * same last-write law the cascade had).
     *
     * @return array<string, string>
     */
    private static function corpus(): array
    {
        // The bodies are the byte-exact streams the authoring-time OLD
        // cascade answered on (var_export of the same inputs the pre/post
        // diff ran), so no re-wrapping can drift from the digests above.
        return [
            'author-value' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author Ada O Brien
	code

',
            'author-double-space' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author  Jane
	code

',
            'author-tab-value' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author 	X
	code

',
            'author-cr' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author X
	code

',
            'author-empty' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author 
	code

',
            'author-bare' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author
	code

',
            'author-prefix-trap' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
authorX foo
	code

',
            'author-uppercase' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
Author foo
	code

',
            'author-leading-space' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
 author foo
	code

',
            'author-tab-after-keyword' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author	X
	code

',
            'author-time' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time 123
	code

',
            'committer-time-after-author-time' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time 123
committer-time 456
	code

',
            'author-time-negative' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time -5
	code

',
            'author-time-trailing-space' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time 12 
	code

',
            'author-time-cr' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time 123
	code

',
            'author-time-empty' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time 
	code

',
            'author-time-bare' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time
	code

',
            'author-time-plus' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time +5
	code

',
            'author-time-hexish' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-time 1e3
	code

',
            'timezone-not-tz' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-timezone 5
	code

',
            'timezone-keyword' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
timezone 5
	code

',
            'summary-value' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
summary hello world
	code

',
            'summary-empty' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
summary 
	code

',
            'summary-bare' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
summary
	code

',
            'summary-inner-spaces' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
summary   a b 
	code

',
            'summary-keyword-like' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
summary author fake summary filename previous x
	code

',
            'summary-cr' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
summary tail
	code

',
            'previous-hex-path' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa old/path.php
	code

',
            'previous-hex45' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb p
	code

',
            'previous-hex64' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc p
	code

',
            'previous-hex65' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous ddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd p
	code

',
            'previous-hex39' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa p
	code

',
            'previous-empty-path' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa 
	code

',
            'previous-no-path' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
	code

',
            'previous-nonhex' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous zzz p
	code

',
            'previous-boundary' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous boundary abc
	code

',
            'previous-boundary-only' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous boundary
	code

',
            'previous-path-spaces' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
previous aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa a b/c d.php
	code

',
            'filename-path' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
filename src/Foo.php
	code

',
            'filename-path-spaces' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
filename a b/c d.php
	code

',
            'filename-empty' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
filename 
	code

',
            'filename-bare' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
filename
	code

',
            'filenameX' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
filenameX y
	code

',
            'inert-committer' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
committer Ben Two-Word
	code

',
            'inert-committer-empty' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
committer 
	code

',
            'inert-committer-bare' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
committer
	code

',
            'inert-author-mail' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-mail <ada@example.com>
	code

',
            'inert-author-tz' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-tz -0500
	code

',
            'inert-committer-mail' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
committer-mail <ben@example.org>
	code

',
            'inert-committer-tz' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
committer-tz +0100
	code

',
            'inert-author-mail-prefix' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
author-mailX y
	code

',
            'boundary-exact' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
boundary
	code

',
            'boundary-space' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
boundary 
	code

',
            'boundaryX' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
boundaryX
	code

',
            'unknown-key' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
mystery-key value
	code

',
            'unknown-lower' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 1
author Base
author-time 7
summary base
zzz
	code

',
            'full-block' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 1 8
author Ada O Brien
author-mail <ada@example.com>
author-time 1672930800
author-tz -0500
committer Ada O Brien
committer-mail <ada@example.com>
committer-time 1673024400
committer-tz -0500
summary author fake summary filename previous x
boundary
filename a.php
	<?php
f2c3fff9166cb1026530494c6b05b2f583b7dfb2 2 2
	code
',
            'multi-run' => 'f2c3fff9166cb1026530494c6b05b2f583b7dfb2 1 2 2
author A
author-time 1
committer-time 2
summary s1
filename x.php
	one
f2c3fff9166cb1026530494c6b05b2f583b7dfb2 2 2
	two
0000000000000000000000000000000000000000 3 3 1
author Not Committed Yet
author-mail <not.committed.yet>
author-time 99
author-tz -0000
committer Not Committed Yet
committer-mail <not.committed.yet>
committer-time 99
committer-tz -0000
summary Version of x.php from x.php
previous f2c3fff9166cb1026530494c6b05b2f583b7dfb2 old/x.php
filename x.php
	three
',
        ];
    }
}
