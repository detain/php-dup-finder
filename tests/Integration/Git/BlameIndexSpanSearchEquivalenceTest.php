<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use PHPUnit\Framework\TestCase;

/**
 * roster-S40 (fixes roster-053) — the binary-seek span queries must answer
 * byte-identically to the retired brute-force run scans.
 *
 * The spine is DIFFERENTIAL, not smoke: the private brute-force references
 * below are the pre-S40 loop bodies copied verbatim from the tip blob, and
 * every fixture span — seeded boundary matrix, exhaustive sweep, seeded
 * fuzz, shuffled fallback index — compares the searched answer against the
 * brute answer with value identity (var_export substrates for lists).
 *
 * The sortedness law this test pins (contract 3): the binary seek is sound
 * only on strictly ascending, disjoint runs. That guarantee arrives from
 * two producers — real git blames final lines 1..N in order (parse), and
 * the HistoryCache::loadBlame replay fence refuses anything else (cache) —
 * but NEITHER construction door can enforce it inside the frozen S38/S39
 * accept-sets (the 'multi-run' corpus stream parses to overlapping starts
 * and stays green BY DEMAND of those pins). The shipped choice is therefore
 * DETECT-AND-DEGRADE: a lazily-minted one-time proof gates the seek, a
 * proven-ordered index searches, and a pathologically synthetic
 * out-of-order map keeps the historic linear scan — answers identical, no
 * silent re-sort laundering a hostile map past the replay fence.
 */
final class BlameIndexSpanSearchEquivalenceTest extends TestCase
{
    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const SHA_C = 'cccccccccccccccccccccccccccccccccccccccc';
    /** a sha referenced by a run but absent from the metadata map (dangling). */
    private const SHA_D = 'dddddddddddddddddddddddddddddddddddddddd';

    // ------------------------------------------------------------------
    // brute-force references — the pre-S40 loop bodies, verbatim from the
    // tip blob (git show HEAD:src/Git/BlameIndex.php, scans over $runs).
    // ------------------------------------------------------------------

    /**
     * @param list<array{start: int, count: int, sha: string|null}> $runs
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @return array{sha: string, time: int, msg: string}|null
     */
    private static function bruteLastTouch(array $runs, array $commits, int $start, int $end): ?array
    {
        $best = null;
        foreach ($runs as $run) {
            if ($run['start'] > $end) {
                break; // ascending starts: the span is behind us
            }
            if ($run['sha'] === null || $run['start'] + $run['count'] - 1 < $start) {
                continue;
            }
            $commit = $commits[$run['sha']] ?? null;
            if ($commit === null) {
                return null; // dangling reference: refuse to half-answer
            }
            if ($best === null || $commit['time'] > $best['time']) {
                $best = ['sha' => $run['sha'], 'time' => $commit['time'], 'msg' => $commit['msg']];
            }
        }
        return $best;
    }

    /**
     * @param list<array{start: int, count: int, sha: string|null}> $runs
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @return list<string>
     */
    private static function bruteCommitsInRange(array $runs, array $commits, int $start, int $end): array
    {
        $set = [];
        foreach ($runs as $run) {
            if ($run['start'] > $end) {
                break; // ascending starts: the span is behind us
            }
            if ($run['sha'] === null || $run['start'] + $run['count'] - 1 < $start) {
                continue;
            }
            if (!isset($commits[$run['sha']])) {
                return []; // corrupt — callers treat empty as no answer
            }
            $set[$run['sha']] = true;
        }
        $list = array_keys($set);
        sort($list);
        return array_map('strval', $list);
    }

    // ------------------------------------------------------------------
    // fixtures
    // ------------------------------------------------------------------

    /** @return array<string, array{author: string, time: int, msg: string}> */
    private static function commits(): array
    {
        return [
            self::SHA_A => ['author' => 'A', 'time' => 100, 'msg' => 'a'],
            self::SHA_B => ['author' => 'B', 'time' => 300, 'msg' => 'b'],
            self::SHA_C => ['author' => 'C', 'time' => 200, 'msg' => 'c'],
        ];
    }

    /**
     * Matrix fixture: committed stretch, one null run, a later stretch,
     * a second committed stretch — lines 1..10, runs 0..3.
     *
     * @return list<array{start: int, count: int, sha: string|null}>
     */
    private static function matrixRuns(): array
    {
        return [
            ['start' => 1, 'count' => 3, 'sha' => self::SHA_A],
            ['start' => 4, 'count' => 1, 'sha' => null],
            ['start' => 5, 'count' => 4, 'sha' => self::SHA_B],
            ['start' => 9, 'count' => 2, 'sha' => self::SHA_C],
        ];
    }

    private static function matrixIndex(): BlameIndex
    {
        return BlameIndex::fromParts(self::matrixRuns(), self::commits(), []);
    }

    // ------------------------------------------------------------------
    // reflection probes (whitebox: dispatch + seek arithmetic)
    // ------------------------------------------------------------------

    /** The lazily-minted proof: null before any span query, bool after. */
    private static function mintedProof(BlameIndex $index): ?bool
    {
        $prop = new \ReflectionProperty(BlameIndex::class, 'binarySearchSafe');
        return $prop->getValue($index);
    }

    private static function seekTo(BlameIndex $index, int $spanStart): int
    {
        $method = new \ReflectionMethod(BlameIndex::class, 'firstIntersectingRun');
        return $method->invoke($index, $spanStart);
    }

    // ------------------------------------------------------------------
    // 1. seeded boundary matrix — searched vs brute, and the exact
    //    today-semantics literals the contract demands
    // ------------------------------------------------------------------

    public function testSeededBoundaryMatrixMatchesBruteForce(): void
    {
        $index = self::matrixIndex();
        $runs  = $index->runs;
        $cases = [
            'span inside one run'          => [6, 7],
            'span straddling two runs'     => [3, 5],
            'starting at run-end+1'        => [9, 9],
            'ending at run-start-1'        => [2, 4],
            'whole file'                   => [1, 10],
            'zero-length inside a run'     => [6, 6],
            'zero-length at a run end'     => [8, 8],
            'zero-length inside null run'  => [4, 4],
            'span covering the null run'   => [3, 4],
            'span from null into commit'   => [4, 5],
            'span past the last line'      => [10, 20],
            'span outside the file'        => [11, 12],
            'inverted span covering a run' => [7, 2],
        ];
        foreach ($cases as $label => [$start, $end]) {
            self::assertSame(
                self::bruteLastTouch($runs, $index->commits, $start, $end),
                $index->lastTouch($start, $end),
                "lastTouch must equal brute force: {$label}",
            );
            self::assertSame(
                self::bruteCommitsInRange($runs, $index->commits, $start, $end),
                $index->commitsInRange($start, $end),
                "commitsInRange must equal brute force: {$label}",
            );
        }

        // Exact today-semantics (read from the pre-change code, preserved):
        // an all-uncommitted span answers null (no date) and [] (no shas);
        // a straddling span still answers from its committed part only.
        self::assertNull($index->lastTouch(4, 4), 'the null run contributes no date, exactly as the historic scan answered');
        self::assertSame([], $index->commitsInRange(4, 4), 'the null run contributes no sha, exactly as before');
        $touch = $index->lastTouch(3, 4);
        self::assertIsArray($touch);
        self::assertSame(self::SHA_A, $touch['sha'], 'a span ending on the null run still answers from its committed part');
        self::assertSame([self::SHA_A, self::SHA_B], $index->commitsInRange(3, 5));
        self::assertNull($index->lastTouch(11, 12), 'a span outside the file stays an honest null');
    }

    // ------------------------------------------------------------------
    // 2. exhaustive sweep — every start x end on a small line domain,
    //    on ordered AND dangling fixtures (crushes off-by-one slices)
    // ------------------------------------------------------------------

    public function testExhaustiveSpanSweepMatchesBruteForce(): void
    {
        $indexes = [];
        $indexes['matrix'] = self::matrixIndex();
        $indexes['dangling-tail'] = BlameIndex::fromParts(
            array_merge(self::matrixRuns(), [['start' => 11, 'count' => 2, 'sha' => self::SHA_D]]),
            self::commits(),
            [],
        );
        $indexes['dangling-first'] = BlameIndex::fromParts(
            array_merge([['start' => -2, 'count' => 3, 'sha' => self::SHA_D]], self::matrixRuns()),
            self::commits(),
            [],
        );
        $indexes['single-null'] = BlameIndex::fromParts(
            [['start' => 1, 'count' => 5, 'sha' => null]],
            self::commits(),
            [],
        );
        $indexes['empty'] = BlameIndex::fromParts([], self::commits(), []);

        foreach ($indexes as $label => $index) {
            $runs = $index->runs;
            for ($start = 0; $start <= 13; $start++) {
                for ($end = 0; $end <= 13; $end++) {
                    self::assertSame(
                        self::bruteLastTouch($runs, $index->commits, $start, $end),
                        $index->lastTouch($start, $end),
                        "{$label}: lastTouch({$start},{$end}) diverged from brute force",
                    );
                    self::assertSame(
                        self::bruteCommitsInRange($runs, $index->commits, $start, $end),
                        $index->commitsInRange($start, $end),
                        "{$label}: commitsInRange({$start},{$end}) diverged from brute force",
                    );
                }
            }
            self::assertTrue(self::mintedProof($index), "{$label}: sweep fixture is ordered — the proof must mint true (dispatch pin)");
        }
    }

    // ------------------------------------------------------------------
    // 3. seeded fuzz — random ordered maps vs brute, and the same maps
    //    shuffled through the linear fallback
    // ------------------------------------------------------------------

    public function testRandomizedFuzzMatchesBruteForceOrderedAndShuffled(): void
    {
        mt_srand(20261205);
        $pool = [self::SHA_A, self::SHA_B, self::SHA_C, self::SHA_D, null];
        for ($round = 0; $round < 150; $round++) {
            $runs  = [];
            $start = 1 + mt_rand(0, 2);
            $count = mt_rand(2, 8); // >= 2 so the shuffled twin is genuinely out of order
            for ($i = 0; $i < $count; $i++) {
                $runs[] = [
                    'start' => $start,
                    'count' => mt_rand(1, 5),
                    'sha'   => $pool[mt_rand(0, count($pool) - 1)],
                ];
                $start += $runs[$i]['count'] + mt_rand(0, 2);
            }
            $maxLine = $runs[$count - 1]['start'] + $runs[$count - 1]['count'] + 2;
            $index   = BlameIndex::fromParts($runs, self::commits(), []);

            // ordered: the binary path
            for ($q = 0; $q < 20; $q++) {
                $s = mt_rand(0, $maxLine);
                $e = mt_rand(0, $maxLine);
                self::assertSame(
                    self::bruteLastTouch($runs, $index->commits, $s, $e),
                    $index->lastTouch($s, $e),
                    "fuzz round {$round}: ordered lastTouch({$s},{$e}) diverged",
                );
                self::assertSame(
                    self::bruteCommitsInRange($runs, $index->commits, $s, $e),
                    $index->commitsInRange($s, $e),
                    "fuzz round {$round}: ordered commitsInRange({$s},{$e}) diverged",
                );
            }
            self::assertTrue(self::mintedProof($index), "fuzz round {$round}: ordered map must mint a true proof");

            // shuffled copy: the linear fallback must keep every answer
            $shuffled = $runs;
            do {
                shuffle($shuffled);
            } while ($shuffled === $runs && $count > 1);
            $shuffledIndex = BlameIndex::fromParts($shuffled, self::commits(), []);
            for ($q = 0; $q < 20; $q++) {
                $s = mt_rand(0, $maxLine);
                $e = mt_rand(0, $maxLine);
                self::assertSame(
                    self::bruteLastTouch($shuffled, $shuffledIndex->commits, $s, $e),
                    $shuffledIndex->lastTouch($s, $e),
                    "fuzz round {$round}: shuffled-map lastTouch({$s},{$e}) diverged",
                );
                self::assertSame(
                    self::bruteCommitsInRange($shuffled, $shuffledIndex->commits, $s, $e),
                    $shuffledIndex->commitsInRange($s, $e),
                    "fuzz round {$round}: shuffled-map commitsInRange({$s},{$e}) diverged",
                );
            }
            self::assertFalse(self::mintedProof($shuffledIndex), "fuzz round {$round}: out-of-order map must mint a false proof (detect-and-degrade)");
        }
    }

    // ------------------------------------------------------------------
    // 4. contract-3 pin: deliberately shuffled PARSED input — the
    //    query surface still answers correctly (via the proven fallback)
    // ------------------------------------------------------------------

    public function testShuffledParsedStreamStillAnswersCorrectlyThroughFallback(): void
    {
        // A synthetic porcelain stream whose regions arrive DESCENDING
        // (real git never prints this; the parse doors provably accept
        // such shapes — the frozen S39 corpus proves it at 'multi-run').
        $descending = implode("\n", [
            self::SHA_B . ' 9 5 2',
            'author B', 'author-time 300', 'committer-time 300', 'summary b',
            "\tl5",
            self::SHA_B . ' 10 6',
            "\tl6",
            self::SHA_A . ' 1 1 3',
            'author A', 'author-time 100', 'committer-time 100', 'summary a',
            "\tl1",
            self::SHA_A . ' 2 2',
            "\tl2",
            self::SHA_A . ' 3 3',
            "\tl3",
            '',
        ]);
        $index = BlameIndex::parse($descending);
        self::assertNotNull($index, 'the frozen accept-set keeps this stream parseable — the query surface must degrade, not crash or re-sort');
        $runs = $index->runs;
        foreach ([[1, 10], [5, 6], [1, 3], [6, 6], [0, 11]] as [$s, $e]) {
            self::assertSame(
                self::bruteLastTouch($runs, $index->commits, $s, $e),
                $index->lastTouch($s, $e),
                "descending-parsed lastTouch({$s},{$e}) must answer exactly what the historic scan answers",
            );
            self::assertSame(
                self::bruteCommitsInRange($runs, $index->commits, $s, $e),
                $index->commitsInRange($s, $e),
                "descending-parsed commitsInRange({$s},{$e}) must answer exactly what the historic scan answers",
            );
        }
        self::assertFalse(self::mintedProof($index), 'a descending parsed map must mint a false proof and walk linearly');

        // The overlapping-start shape the S39 corpus itself freezes:
        // headers (2, then 2 again) yield two runs starting at line 2.
        $overlapping = BlameIndex::fromParts(
            [
                ['start' => 2, 'count' => 1, 'sha' => self::SHA_A],
                ['start' => 2, 'count' => 1, 'sha' => self::SHA_A],
                ['start' => 3, 'count' => 1, 'sha' => null],
            ],
            self::commits(),
            [],
        );
        $runs = $overlapping->runs;
        self::assertSame(self::bruteLastTouch($runs, $overlapping->commits, 2, 3), $overlapping->lastTouch(2, 3));
        self::assertSame(self::bruteCommitsInRange($runs, $overlapping->commits, 2, 3), $overlapping->commitsInRange(2, 3));
        self::assertFalse(self::mintedProof($overlapping), 'duplicate starts are not disjoint — the proof must refuse the seek');
    }

    // ------------------------------------------------------------------
    // 5. dispatch pin: sortedness proof mints lazily, exactly once, true
    //    for a real-stream parse and for an ordered cache-shaped load
    // ------------------------------------------------------------------

    public function testSearchProofMintsLazilyAndDispatchIsWired(): void
    {
        $index = self::matrixIndex();
        self::assertNull(self::mintedProof($index), 'construction must not mint the proof (a rebuild door never parses or queries)');
        $index->lastTouch(6, 7);
        self::assertTrue(self::mintedProof($index), 'the first span query on an ordered map must route through the seek (revert-to-linear reddens here)');

        $index2 = self::matrixIndex();
        $index2->commitsInRange(1, 10);
        self::assertTrue(self::mintedProof($index2), 'commitsInRange must dispatch on the proof too');

        // A REAL-ORDERED parse (git stream shape) takes the seek: this is
        // every production index — real blame output and cache replays.
        $stream = implode("\n", [
            self::SHA_A . ' 1 1 3',
            'author A', 'author-time 100', 'committer-time 100', 'summary a',
            "\tl1",
            self::SHA_A . ' 2 2',
            "\tl2",
            self::SHA_A . ' 3 3',
            "\tl3",
            '',
        ]);
        $parsed = BlameIndex::parse($stream);
        self::assertNotNull($parsed);
        self::assertNull(self::mintedProof($parsed), 'parse must not mint either');
        $parsed->lastTouch(2, 3);
        self::assertTrue(self::mintedProof($parsed), 'a real-ordered parse is binary-safe');
    }

    // ------------------------------------------------------------------
    // 6. seek arithmetic pinned at every boundary (break-the-mid catcher)
    // ------------------------------------------------------------------

    public function testSeekLandsOnExactRunAtEveryBoundary(): void
    {
        $index = self::matrixIndex();
        $expect = [
            0  => 0,  // before the first run: walk starts at 0
            1  => 0,
            2  => 0,
            3  => 0,  // last line of run 0
            4  => 1,  // the null run itself
            5  => 2,
            6  => 2,
            7  => 2,
            8  => 2,  // last line of run 2 (coverage test must use >=)
            9  => 3,
            10 => 3,
            11 => 4,  // past the last end: empty walk (count)
            12 => 4,
        ];
        foreach ($expect as $spanStart => $want) {
            self::assertSame($want, self::seekTo($index, $spanStart), "firstIntersectingRun({$spanStart}) landed wrong");
        }
    }

    // ------------------------------------------------------------------
    // 7. tie law and sortedness of the answer list survive the seek
    // ------------------------------------------------------------------

    public function testFirstWinsTieLawAndSortedListShapeAcrossSeek(): void
    {
        // equal times, later run covers the span start: the historic scan
        // kept the LOWEST line's commit (strict >) — the seek must too.
        $index = BlameIndex::fromParts(
            [
                ['start' => 1, 'count' => 4, 'sha' => self::SHA_A],
                ['start' => 5, 'count' => 4, 'sha' => self::SHA_C],
                ['start' => 9, 'count' => 4, 'sha' => self::SHA_B],
            ],
            [
                self::SHA_A => ['author' => 'A', 'time' => 500, 'msg' => 'a'],
                self::SHA_C => ['author' => 'C', 'time' => 500, 'msg' => 'c'],
                self::SHA_B => ['author' => 'B', 'time' => 500, 'msg' => 'b'],
            ],
            [],
        );
        $touch = $index->lastTouch(1, 12);
        self::assertIsArray($touch);
        self::assertSame(self::SHA_A, $touch['sha'], 'an equal-time tie answers with the earliest line, exactly as the historic scan did');
        $touch = $index->lastTouch(6, 12);
        self::assertIsArray($touch);
        self::assertSame(self::SHA_C, $touch['sha'], 'a seeked tie answers with the earliest line inside the window');
        // answer LISTS stay sorted (set + sort arithmetic untouched)
        self::assertSame([self::SHA_B, self::SHA_C], $index->commitsInRange(6, 12));
    }
}
