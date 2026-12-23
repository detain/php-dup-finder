<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use PHPUnit\Framework\TestCase;

/**
 * Item 4.2 — the porcelain parser for `git blame --porcelain`.
 *
 * Pins the grammar law of the whole history leg: line->(sha,time,msg)
 * binds committer-time as the landing time (author-time is a valid but
 * weaker answer when committer metadata is absent), uncommitted lines
 * map to null, `previous` headers accumulate rename aliases, and every
 * stream that is not porcelain — or not complete porcelain — parses to
 * null so the analyzer reports 'unmeasurable' instead of guessing.
 *
 * roster-S38 (fixes roster-029) adds the RUN law: the answer is stored as
 * maximal porcelain regions (start, count, sha), the declared fourth
 * header field is consumed for continuation handling, the headers are the
 * per-line truth a declaration can never widen (proven length, not
 * claimed), runs stream-order ascending and disjoint is the PIN that
 * replaced the retired ksort, and the expanded lineMap() answers exactly
 * what the historic per-line map answered.
 */
final class BlameIndexTest extends TestCase
{
    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const ZERO  = '0000000000000000000000000000000000000000';

    private function streamWithRename(): string
    {
        return implode("\n", [
            self::SHA_A . ' 1 1 4',
            'author Alice',
            'author-mail <alice@example.com>',
            'author-time 1700000000',
            'author-tz +0000',
            'committer Alice',
            'committer-mail <alice@example.com>',
            'committer-time 1700000100',
            'committer-tz +0000',
            'summary Initial import',
            'previous ' . self::SHA_B . ' lib/old-name.php',
            'boundary',
            "\t<?php",
            self::SHA_A . ' 2 2 4',
            "\t\$x = 1;",
            self::ZERO . ' 3 3 4',
            'author Not Committed Yet',
            'author-mail <uncommitted@example.com>',
            'author-time 1900000000',
            'committer-time 1900000000',
            'summary Not Committed Yet',
            "\t\$y = 2;",
            self::SHA_A . ' 4 4 4',
            "\t}",
            '',
        ]);
    }

    public function testParseRunsAndCommitMetadata(): void
    {
        $index = BlameIndex::parse($this->streamWithRename());
        self::assertNotNull($index);

        self::assertSame(
            [
                ['start' => 1, 'count' => 2, 'sha' => self::SHA_A],
                ['start' => 3, 'count' => 1, 'sha' => null],
                ['start' => 4, 'count' => 1, 'sha' => self::SHA_A],
            ],
            $index->runs,
            'committed stretches are one run each; the working-tree line is a null-sha run — this fixture re-declares a count per header, so every region is one proven line except the 1-2 stretch',
        );
        self::assertSame(
            [1 => self::SHA_A, 2 => self::SHA_A, 3 => null, 4 => self::SHA_A],
            $index->lineMap(),
            'the expansion is byte-identical to the historic per-line answer: committed lines map to their sha, the working-tree line to null',
        );
        $commit = $index->commit(self::SHA_A);
        self::assertIsArray($commit);
        self::assertSame('Alice', $commit['author']);
        self::assertSame(1700000100, $commit['time'], 'committer-time is the landing time and answers "last changed"');
        self::assertSame('Initial import', $commit['msg']);
        self::assertNull($index->commit(self::ZERO), 'the all-zero sha is not a commit');
        self::assertNull($index->commit(self::SHA_B), 'previous-only shas are not answerable commits');
        self::assertSame(['lib/old-name.php'], $index->previousPaths, 'rename aliases survive the parse');
    }

    public function testDeclaredRegionMergesContinuationHeadersIntoOneRun(): void
    {
        // Real git shape: the count rides the region's FIRST header, the
        // rest of the region are 3-field continuations. The declaration is
        // consumed — one run, not four.
        $stream = implode("\n", [
            self::SHA_A . ' 1 1 4',
            'author Alice',
            'author-time 1700000000',
            'committer-time 1700000100',
            'summary Initial import',
            "\tl1",
            self::SHA_A . ' 2 2',
            "\tl2",
            self::SHA_A . ' 3 3',
            "\tl3",
            self::SHA_A . ' 4 4',
            "\tl4",
            '',
        ]);
        $index = BlameIndex::parse($stream);
        self::assertNotNull($index);
        self::assertSame([['start' => 1, 'count' => 4, 'sha' => self::SHA_A]], $index->runs);
        self::assertCount(4, $index->lineMap(), 'the expansion still knows every line — compression is storage, not loss');
    }

    public function testDeclaredCountBeyondTheStreamEndProvesTruncated(): void
    {
        // The declaration is advisory, the headers are truth: a region
        // claiming 99 lines whose stream only carries 3 headers stores 3.
        // (Real git never over-declares; this is the never-fabricate-lines
        // law for synthetic/truncated streams.)
        $stream = implode("\n", [
            self::SHA_A . ' 1 1 99',
            'author Alice',
            'author-time 1700000000',
            'committer-time 1700000100',
            'summary s',
            "\tl1",
            self::SHA_A . ' 2 2',
            "\tl2",
            self::SHA_A . ' 3 3',
            "\tl3",
            '',
        ]);
        $index = BlameIndex::parse($stream);
        self::assertNotNull($index);
        self::assertSame([['start' => 1, 'count' => 3, 'sha' => self::SHA_A]], $index->runs, 'a claimed length the stream never backs is stored at its proven length, never padded');
        self::assertSame([1 => self::SHA_A, 2 => self::SHA_A, 3 => self::SHA_A], $index->lineMap());
    }

    public function testAdjacentSameShaRegionsStaySeparateRuns(): void
    {
        // A region of A (1 line) immediately followed by a NEW region of A
        // (git re-declares a count for a new region even of a seen
        // commit): two runs, still ascending and disjoint — the shape
        // roster-S40's binary search consumes, and the expansion stays
        // the per-line answer regardless.
        $stream = implode("\n", [
            self::SHA_A . ' 5 1 1',
            'author Alice',
            'author-time 1700000000',
            'committer-time 1700000100',
            'summary s',
            "\tl1",
            self::SHA_A . ' 9 2 1',
            "\tl2",
            '',
        ]);
        $index = BlameIndex::parse($stream);
        self::assertNotNull($index);
        self::assertSame(
            [['start' => 1, 'count' => 1, 'sha' => self::SHA_A], ['start' => 2, 'count' => 1, 'sha' => self::SHA_A]],
            $index->runs,
        );
        self::assertSame([1 => self::SHA_A, 2 => self::SHA_A], $index->lineMap());
    }

    public function testUncommittedRegionMergesUnderTheSameLaw(): void
    {
        // git prints a FULL metadata block for the null pseudo-commit and
        // declares region counts for working-tree stretches too — the
        // null run merges exactly like a committed one (no per-zero-line
        // entries ride the map).
        $stream = implode("\n", [
            self::ZERO . ' 1 1 4',
            'author Not Committed Yet',
            'author-mail <uncommitted@example.com>',
            'author-time 1900000000',
            'committer-time 1900000000',
            'summary Not Committed Yet',
            "\tl1",
            self::ZERO . ' 2 2',
            "\tl2",
            self::ZERO . ' 3 3',
            "\tl3",
            self::ZERO . ' 4 4',
            "\tl4",
            '',
        ]);
        $index = BlameIndex::parse($stream);
        self::assertNotNull($index);
        self::assertSame([['start' => 1, 'count' => 4, 'sha' => null]], $index->runs);
        self::assertNull($index->commit(self::ZERO));
        self::assertNull($index->lastTouch(1, 4), 'an all-uncommitted file has no committed answer');
    }

    public function testOrderPinRunsAreStreamOrderedAndDeterministic(): void
    {
        // THE replacement for the retired ksort: parse mints ascending,
        // disjoint runs because git blames lines 1..N in order, and two
        // parses of one stream are byte-identical in run order — the
        // blame-list output identity the roster-S40 search depends on.
        $index1 = BlameIndex::parse($this->multiRunStream());
        $index2 = BlameIndex::parse($this->multiRunStream());
        self::assertNotNull($index1);
        self::assertNotNull($index2);
        self::assertSame($index1->runs, $index2->runs, 'run order is deterministic from parsing, never a hash order');
        self::assertSame(
            md5(serialize($index1->runs)),
            md5(serialize($index2->runs)),
            'byte-identity of the run list across parses',
        );
        $starts = array_column($index1->runs, 'start');
        $previousEnd = 0;
        foreach ($index1->runs as $run) {
            // Ascending AND disjoint: every start sits strictly after the
            // previous run's end — the binary-search precondition.
            self::assertGreaterThan($previousEnd, $run['start'], 'strictly ascending, disjoint starts');
            $previousEnd = $run['start'] + $run['count'] - 1;
        }
        self::assertSame([1, 4, 5], $starts, 'the run starts are the stream order: regions 1-3, line 4, region 5-6');
        self::assertSame(
            [1 => self::SHA_A, 2 => self::SHA_A, 3 => self::SHA_A, 4 => null, 5 => self::SHA_B, 6 => self::SHA_B],
            $index1->lineMap(),
            'the expanded multi-run blame list is byte-identical to the historic per-line answer',
        );
    }

    private function multiRunStream(): string
    {
        return implode("\n", [
            self::SHA_A . ' 1 1 3',
            'author Alice', 'author-time 100', 'committer-time 110', 'summary first',
            "\ta",
            self::SHA_A . ' 2 2',
            "\tb",
            self::SHA_A . ' 3 3',
            "\tc",
            self::ZERO . ' 4 4',
            'author Not Committed Yet', 'author-time 999', 'committer-time 999', 'summary Not Committed Yet',
            "\td",
            self::SHA_B . ' 1 5 2',
            'author Bob', 'author-time 200', 'committer-time 210', 'summary second',
            "\te",
            self::SHA_B . ' 2 6',
            "\tf",
            '',
        ]);
    }

    public function testBcWindowReadsLineShaAsTheExpansion(): void
    {
        // The documented retirement candidate: the pre-run property reads
        // as lineMap() through the __get window (the quotePath pin in
        // tests/Integration is its only remaining consumer).
        $index = BlameIndex::parse($this->streamWithRename());
        self::assertNotNull($index);
        self::assertSame($index->lineMap(), $index->lineSha, 'the BC window expands, it never stores a second map');
        self::assertTrue(isset($index->lineSha));
        $unknown = null;
        try {
            $unknown = $index->nope;
        } catch (\Error) {
        }
        self::assertNull($unknown, 'unknown property reads still refuse loudly');
    }

    public function testLastTouchIgnoresUncommittedLines(): void
    {
        $index = BlameIndex::parse($this->streamWithRename());
        self::assertNotNull($index);

        $touch = $index->lastTouch(2, 3);
        self::assertIsArray($touch);
        self::assertSame(self::SHA_A, $touch['sha'], 'a span straddling uncommitted lines still answers from its committed part');
        self::assertSame(1700000100, $touch['time']);

        self::assertNull($index->lastTouch(3, 3), 'an all-uncommitted span has no committed answer');
        self::assertNull($index->lastTouch(9, 9), 'a span outside the file answers honestly with null');
    }

    public function testLastTouchKeepsFirstWinsTieLawAcrossRuns(): void
    {
        // Two runs, EQUAL committer times: the historic per-line walk kept
        // the LOWEST line's commit (strict >). Runs preserve line order,
        // so the same winner answers — the byte-identity of verdicts at
        // the tie edge.
        $stream = implode("\n", [
            self::SHA_A . ' 1 1 1',
            'author A', 'author-time 500', 'committer-time 500', 'summary a',
            "\tx",
            self::SHA_B . ' 1 2 1',
            'author B', 'author-time 500', 'committer-time 500', 'summary b',
            "\ty",
            '',
        ]);
        $index = BlameIndex::parse($stream);
        self::assertNotNull($index);
        $touch = $index->lastTouch(1, 2);
        self::assertIsArray($touch);
        self::assertSame(self::SHA_A, $touch['sha'], 'an equal-time tie answers with the earlier line, exactly as the per-line walk did');
    }

    public function testCommitsInRangeDedupesAndSorts(): void
    {
        $index = BlameIndex::parse($this->streamWithRename());
        self::assertNotNull($index);

        self::assertSame([self::SHA_A], $index->commitsInRange(1, 4));
        self::assertSame([], $index->commitsInRange(3, 3));
        self::assertSame([], $index->commitsInRange(5, 6));
    }

    public function testCorruptStreamsParseToNull(): void
    {
        $corrupt = [
            'not blame output at all' => "hello\nworld\n",
            'content without header'  => "\tstray\n",
            'missing metadata'        => self::SHA_A . " 1 1 1\n\tcode\n",
            'metadata before header'  => "author Ghost\n" . self::SHA_A . " 1 1 1\n\tcode\n",
            'bad header shape'        => 'zzzz 1 1 1' . "\n" . "\tcode\n",
            'unknown grammar line'    => self::SHA_A . " 1 1 1\nauthor Alice\nsummary s\nmystery-key value\n\tcode\n",
            'empty output'            => '',
        ];
        foreach ($corrupt as $label => $stream) {
            self::assertNull(BlameIndex::parse($stream), $label . ' must parse to null, never a half-trust index');
        }
    }

    public function testFromPartsPreservesStreamOrder(): void
    {
        // The order pin has two sides: the replay door refuses a hostile
        // run order (HistoryCacheReplayFenceTest), and fromParts never
        // re-sorts — silently laundering an out-of-order map past the
        // fence would defeat it.
        $index = BlameIndex::fromParts(
            [
                ['start' => 1, 'count' => 2, 'sha' => self::SHA_A],
                ['start' => 3, 'count' => 1, 'sha' => null],
            ],
            [self::SHA_A => ['author' => 'A', 'time' => 1, 'msg' => 'm']],
            ['z.php', 'a.php'],
        );
        self::assertSame(
            [
                ['start' => 1, 'count' => 2, 'sha' => self::SHA_A],
                ['start' => 3, 'count' => 1, 'sha' => null],
            ],
            $index->runs,
            'fromParts takes the validated run map as given',
        );
        self::assertSame([1 => self::SHA_A, 2 => self::SHA_A, 3 => null], $index->lineMap());
        self::assertSame(['a.php', 'z.php'], $index->previousPaths, 'aliases keep their sort (they are a set, not a stream order)');
        self::assertNull($index->lastTouch(3, 3));
    }

    public function testDanglingCommitReferenceRefusesToHalfAnswer(): void
    {
        $index = BlameIndex::fromParts(
            [['start' => 1, 'count' => 1, 'sha' => self::SHA_A]],
            [],
            [],
        );
        self::assertNull($index->lastTouch(1, 1), 'a line whose sha has no metadata block must not fake a date');
        self::assertSame([], $index->commitsInRange(1, 1));
    }
}
