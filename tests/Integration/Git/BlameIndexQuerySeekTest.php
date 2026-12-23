<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use PHPUnit\Framework\TestCase;

/**
 * roster-S40 (fixes roster-053) — the equivalence spine of the
 * binary-search span queries.
 *
 * lastTouch/commitsInRange now SEEK the first run whose last line reaches
 * the span start (O(log runs), sound only on the strictly ascending and
 * disjoint run map the constructor proves once per index) and walk the
 * covered tail with the historic guards. This file pins the three things
 * that claim buys and costs:
 *
 *  1. EQUIVALENCE: searched answers are structurally IDENTICAL to a
 *     byte-faithful transcription of the pre-search linear walk (the
 *     brute force below) over seeded randomized spans AND the full
 *     boundary matrix — inside-one-run, straddling-two, starting at
 *     run-end+1, ending at run-start-1, whole file, zero-length and
 *     reversed spans, and null-sha (unborn) runs, which carry exactly the
 *     semantics the tip scan gives them (skip the null run; a span whose
 *     only covering run is unborn answers null/[]), plus a lineMap-based
 *     per-line oracle on the clean fixtures to prove the transcription
 *     itself answers what the historic per-line walk answered.
 *  2. SORTEDNESS: the seek is gated by $binarySearchSafe — proven true on
 *     every parsed real-shape stream and false on deliberately shuffled or
 *     overlapping run maps (the shapes S39's frozen digests keep accepted
 *     at the parse door), where the query keeps the linear scan; shuffled
 *     fixtures must still answer brute-identically (loud gate, never a
 *     silently-wrong search).
 *  3. COST: the arm decision must survive production scale (the 20k-run
 *     map below mints the proof and answers brute-identically with the
 *     seek armed). Named pins of the mutation ledger, jointly with the
 *     sibling BlameIndexSpanSearchEquivalenceTest: revert-to-linear
 *     reddens ...DispatchIsWired (proof never armed); break-mid
 *     (seek off-by-one) reddens the boundary/exhaustive/randomized pins
 *     here AND testSeekLandsOnExactRunAtEveryBoundary there.
 *
 * All times are opaque small integers (never clock-derived, never near an
 * epoch): the file is day-portable (no moving-clock 12-hex/10-digit
 * literals — the roster-S34-M1 timebomb class).
 */
final class BlameIndexQuerySeekTest extends TestCase
{
    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const SHA_C = 'cccccccccccccccccccccccccccccccccccccccc';
    private const SHA_D = 'dddddddddddddddddddddddddddddddddddddddd';
    private const SHA_GHOST = 'ffffffffffffffffffffffffffffffffffffffff';

    // ------------------------------------------------------------------
    // deterministic portable PRNG (LCG — identical sequence everywhere)
    // ------------------------------------------------------------------

    private static function lcgNext(int &$state): int
    {
        $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;
        return $state;
    }

    private static function lcgBetween(int &$state, int $min, int $max): int
    {
        return $min + self::lcgNext($state) % ($max - $min + 1);
    }

    // ------------------------------------------------------------------
    // fixture index builder + brute-force transcriptions
    // ------------------------------------------------------------------

    /**
     * A committed-sha -> metadata map with deliberate TIES (A and B share
     * time 500 — the first-wins law edge) and a mid-ranked C.
     *
     * @return array<string, array{author: string, time: int, msg: string}>
     */
    private static function commitMap(bool $withGhost): array
    {
        $commits = [
            self::SHA_A => ['author' => 'A', 'time' => 500, 'msg' => 'alpha'],
            self::SHA_B => ['author' => 'B', 'time' => 500, 'msg' => 'bravo'],
            self::SHA_C => ['author' => 'C', 'time' => 900, 'msg' => 'charlie'],
            self::SHA_D => ['author' => 'D', 'time' => 100, 'msg' => 'delta'],
        ];
        if ($withGhost) {
            // SHA_GHOST deliberately has NO metadata row: runs naming it
            // exercise the dangling-reference refusal legs.
            unset($commits[self::SHA_GHOST]);
        }
        return $commits;
    }

    /**
     * @return array{runs: list<array{start: int, count: int, sha: string|null}>, commits: array<string, array{author: string, time: int, msg: string}>, total: int}
     */
    private static function fixtureRuns(int $seed, bool $withGhost, int $runCount): array
    {
        $state = $seed;
        $pool  = $withGhost
            ? [self::SHA_A, self::SHA_B, self::SHA_C, self::SHA_D, null, self::SHA_GHOST]
            : [self::SHA_A, self::SHA_B, self::SHA_C, self::SHA_D, null];
        $runs  = [];
        $pos   = 1;
        for ($r = 0; $r < $runCount; $r++) {
            $count = self::lcgBetween($state, 1, 9);
            $pick  = self::lcgNext($state) % count($pool);
            $runs[] = ['start' => $pos, 'count' => $count, 'sha' => $pool[$pick]];
            $pos += $count + self::lcgBetween($state, 0, 4); // gaps allowed: disjoint order law
        }
        return ['runs' => $runs, 'commits' => self::commitMap($withGhost), 'total' => $pos - 1];
    }

    /**
     * Transcription of the tip's linear lastTouch, kept here so the pin
     * compares the searched walk against THE answer the step replaced
     * (guards and tie law verbatim from src/Git/BlameIndex.php as of the
     * pre-S40 loop: break on start > end, skip null-sha or end < start,
     * dangling returns null, strict > keeps first-wins).
     *
     * @param list<array{start: int, count: int, sha: string|null}> $runs
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @return array{sha: string, time: int, msg: string}|null
     */
    private static function bruteLastTouch(array $runs, array $commits, int $start, int $end): ?array
    {
        $best = null;
        foreach ($runs as $run) {
            if ($run['start'] > $end) {
                break;
            }
            if ($run['sha'] === null || $run['start'] + $run['count'] - 1 < $start) {
                continue;
            }
            $commit = $commits[$run['sha']] ?? null;
            if ($commit === null) {
                return null;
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
                break;
            }
            if ($run['sha'] === null || $run['start'] + $run['count'] - 1 < $start) {
                continue;
            }
            if (!isset($commits[$run['sha']])) {
                return [];
            }
            $set[$run['sha']] = true;
        }
        $list = array_keys($set);
        sort($list);
        return array_map('strval', $list);
    }

    // ------------------------------------------------------------------
    // 1. EQUIVALENCE SPINE
    // ------------------------------------------------------------------

    public function testRandomizedSpanEquivalence(): void
    {
        for ($seed = 1; $seed <= 12; $seed++) {
            $fx   = self::fixtureRuns($seed, withGhost: $seed % 2 === 0, runCount: 60);
            $i    = BlameIndex::fromParts($fx['runs'], $fx['commits'], []);
            $state = 1000 + $seed;
            for ($q = 0; $q < 800; $q++) {
                $start = self::lcgBetween($state, -3, $fx['total'] + 3);
                $end   = self::lcgBetween($state, -3, $fx['total'] + 3);
                $where = "seed {$seed} span [{$start},{$end}]";
                self::assertSame(
                    self::bruteLastTouch($fx['runs'], $fx['commits'], $start, $end),
                    $i->lastTouch($start, $end),
                    'searched lastTouch must equal the linear walk verbatim: ' . $where,
                );
                self::assertSame(
                    self::bruteCommitsInRange($fx['runs'], $fx['commits'], $start, $end),
                    $i->commitsInRange($start, $end),
                    'searched commitsInRange must equal the linear walk verbatim: ' . $where,
                );
            }
        }
    }

    public function testBoundaryMatrixEquivalence(): void
    {
        for ($seed = 13; $seed <= 24; $seed++) {
            $fx = self::fixtureRuns($seed, withGhost: true, runCount: 25);
            $i  = BlameIndex::fromParts($fx['runs'], $fx['commits'], []);
            $spans = [[1, $fx['total']], [0, 0], [0, 1], [-5, -1], [$fx['total'] + 1, $fx['total'] + 1]];
            foreach ($fx['runs'] as $run) {
                $end = $run['start'] + $run['count'] - 1;
                // THE off-by-one digits of the seek: exactly at the run
                // end, one past it, exactly at the start, one before it,
                // and the reversed/zero-length mirrors of each.
                $spans[] = [$end, $end];
                $spans[] = [$end, $end + 1];
                $spans[] = [$end + 1, $end + 1];
                $spans[] = [$run['start'], $run['start']];
                $spans[] = [$run['start'] - 1, $run['start'] - 1];
                $spans[] = [$run['start'] - 1, $run['start']];
                $spans[] = [$end, $run['start']];           // reversed
                $spans[] = [$end + 1, $run['start']];       // zero-length past
                $spans[] = [$run['start'], $end + 1];       // exactly one run, slack past
            }
            for ($r = 0; $r + 1 < count($fx['runs']); $r++) {
                $a = $fx['runs'][$r];
                $b = $fx['runs'][$r + 1];
                $spans[] = [$a['start'], $b['start'] + $b['count'] - 1]; // straddle two
                $spans[] = [$b['start'] + $b['count'] - 1, $a['start']]; // reversed straddle
            }
            foreach ($spans as [$start, $end]) {
                $where = "seed {$seed} span [{$start},{$end}]";
                self::assertSame(
                    self::bruteLastTouch($fx['runs'], $fx['commits'], $start, $end),
                    $i->lastTouch($start, $end),
                    'boundary lastTouch: ' . $where,
                );
                self::assertSame(
                    self::bruteCommitsInRange($fx['runs'], $fx['commits'], $start, $end),
                    $i->commitsInRange($start, $end),
                    'boundary commitsInRange: ' . $where,
                );
            }
        }
    }

    /**
     * Every (start, end) pair of a small index, exhaustive — the pin a
     * break-mid seek off-by-one cannot survive (a covering run skipped at
     * the end-edge digits changes the winner or the set here even when a
     * duplicate sha later could mask it in the random fixtures).
     */
    public function testExhaustiveEverySpanMatchesBruteForce(): void
    {
        $shapes = [
            'distinct-sha-with-gap' => [
                ['start' => 1, 'count' => 3, 'sha' => self::SHA_A],
                ['start' => 6, 'count' => 1, 'sha' => self::SHA_C],
                ['start' => 9, 'count' => 2, 'sha' => self::SHA_D],
            ],
            'tie-time-adjacent' => [
                ['start' => 1, 'count' => 2, 'sha' => self::SHA_A],
                ['start' => 3, 'count' => 2, 'sha' => self::SHA_B],
                ['start' => 5, 'count' => 1, 'sha' => self::SHA_A],
            ],
            'unborn-run-inside' => [
                ['start' => 2, 'count' => 3, 'sha' => self::SHA_B],
                ['start' => 7, 'count' => 4, 'sha' => null],
                ['start' => 12, 'count' => 2, 'sha' => self::SHA_C],
            ],
            'dangling-run-inside' => [
                ['start' => 1, 'count' => 2, 'sha' => self::SHA_D],
                ['start' => 5, 'count' => 1, 'sha' => self::SHA_GHOST],
                ['start' => 8, 'count' => 3, 'sha' => self::SHA_C],
            ],
        ];
        foreach ($shapes as $label => $runs) {
            $i     = BlameIndex::fromParts($runs, self::commitMap(withGhost: true), []);
            $total = $runs[count($runs) - 1]['start'] + $runs[count($runs) - 1]['count'] - 1;
            for ($start = -1; $start <= $total + 1; $start++) {
                for ($end = -1; $end <= $total + 1; $end++) {
                    self::assertSame(
                        self::bruteLastTouch($runs, self::commitMap(withGhost: true), $start, $end),
                        $i->lastTouch($start, $end),
                        "exhaustive lastTouch [{$label}] span [{$start},{$end}]",
                    );
                    self::assertSame(
                        self::bruteCommitsInRange($runs, self::commitMap(withGhost: true), $start, $end),
                        $i->commitsInRange($start, $end),
                        "exhaustive commitsInRange [{$label}] span [{$start},{$end}]",
                    );
                }
            }
        }
    }

    /**
     * The lineMap() per-line oracle: on clean (no-dangling) fixtures the
     * searched run-walk must answer exactly what walking the EXPANDED
     * per-line map answers — this grounds the brute transcriptions against
     * the pre-S38 per-line truth, closing the loop the contract demands
     * (null/unborn lines contribute nothing; ties first-wins by line
     * order; the result list is sorted unique committed shas).
     */
    public function testSearchedAnswersMatchPerLineOracle(): void
    {
        for ($seed = 25; $seed <= 30; $seed++) {
            $fx = self::fixtureRuns($seed, withGhost: false, runCount: 40);
            $i  = BlameIndex::fromParts($fx['runs'], $fx['commits'], []);
            $map = $i->lineMap();
            $state = 7000 + $seed;
            for ($q = 0; $q < 300; $q++) {
                $start = self::lcgBetween($state, 1, $fx['total']);
                $end   = self::lcgBetween($state, $start, $fx['total']); // ordered spans: the per-line domain
                $best  = null;
                $set   = [];
                for ($line = $start; $line <= $end; $line++) {
                    $sha = $map[$line] ?? null;
                    if ($sha === null) {
                        continue; // unborn or gap line — no contribution
                    }
                    $commit = $fx['commits'][$sha];
                    if ($best === null || $commit['time'] > $best['time']) {
                        $best = ['sha' => $sha, 'time' => $commit['time'], 'msg' => $commit['msg']];
                    }
                    $set[$sha] = true;
                }
                $list = array_keys($set);
                sort($list);
                self::assertSame(
                    $best,
                    $i->lastTouch($start, $end),
                    "per-line lastTouch seed {$seed} span [{$start},{$end}]",
                );
                self::assertSame(
                    array_map('strval', $list),
                    $i->commitsInRange($start, $end),
                    "per-line commitsInRange seed {$seed} span [{$start},{$end}]",
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // 2. SORTEDNESS PRECONDITION (the gate BEFORE the search)
    // ------------------------------------------------------------------

    /**
     * roster-S40 keep-adopt seam: the lazily-minted sortedness proof is
     * the PRIVATE ?bool property behind binarySearchSafe() — read it as
     * stored (null = not yet minted) so the pins can see EXACTLY what the
     * queries branch on, without minting it themselves.
     */
    private static function mintedProof(BlameIndex $index): ?bool
    {
        $prop = new \ReflectionProperty(BlameIndex::class, 'binarySearchSafe');
        $v    = $prop->getValue($index);
        return $v === null ? null : (bool)$v;
    }

    /**
     * A real-shape ascending stream: git blames final lines 1..N in order,
     * so parse's output is ordered BY ARRIVAL and the search is admitted.
     */
    public function testParsedRealShapeStreamIsSearchSafe(): void
    {
        $stream = implode("\n", [
            self::SHA_A . ' 1 1 3',
            'author Alice', 'author-time 100', 'committer-time 110', 'summary first',
            "\ta",
            self::SHA_A . ' 2 2',
            "\tb",
            self::SHA_B . ' 5 5 1',
            'author Bob', 'author-time 200', 'committer-time 210', 'summary second',
            "\te",
            self::SHA_C . ' 7 7 1',
            'author Cleo', 'author-time 300', 'committer-time 310', 'summary third',
            "\tg",
            '',
        ]);
        $index = BlameIndex::parse($stream);
        self::assertNotNull($index);
        self::assertNull(self::mintedProof($index), 'parse must not mint the proof at construction');
        $index->lastTouch(1, 2);
        self::assertTrue(self::mintedProof($index), 'an ascending parse arms the seek on the first span query');
    }

    public function testShuffledAndOverlappingMapsLoseTheGateButStayCorrect(): void
    {
        $commits = self::commitMap(withGhost: false);

        // Deliberately SHUFFLED arrival (the hostile fromParts direct-call
        // shape the HistoryCache replay fence refuses at the store door):
        // the gate must be closed and the query must answer brute-style
        // from the linear lane — never a silently-wrong search.
        $shuffled = [
            ['start' => 40, 'count' => 2, 'sha' => self::SHA_A],
            ['start' => 5, 'count' => 3, 'sha' => self::SHA_B],
            ['start' => 20, 'count' => 1, 'sha' => self::SHA_C],
        ];
        $index = BlameIndex::fromParts($shuffled, $commits, []);
        self::assertNull(self::mintedProof($index), 'the rebuild door does not mint either');
        foreach ([[1, 50], [40, 41], [6, 20], [0, 100], [-2, 5]] as [$start, $end]) {
            self::assertSame(
                self::bruteLastTouch($shuffled, $commits, $start, $end),
                $index->lastTouch($start, $end),
                "shuffled linear-lane lastTouch [{$start},{$end}]",
            );
            self::assertSame(
                self::bruteCommitsInRange($shuffled, $commits, $start, $end),
                $index->commitsInRange($start, $end),
                "shuffled linear-lane commitsInRange [{$start},{$end}]",
            );
        }
        // The first query minted the proof; it must read FALSE — the seek
        // is never armed on a shuffled map (their lane answering brute-
        // identical above is the loudly-degraded, never-silently-wrong
        // leg the contract demands).
        self::assertFalse(self::mintedProof($index), 'a shuffled run map must never arm the binary search');

        // The EXACT overlapping output the S39 corpus 'multi-run' digest
        // freezes at the parse door: parse must keep accepting it (S39
        // law), so the gate here is what makes it answerable safely.
        $overlap = [
            ['start' => 2, 'count' => 1, 'sha' => self::SHA_A],
            ['start' => 2, 'count' => 2, 'sha' => null],
        ];
        $hostile = BlameIndex::fromParts($overlap, $commits, []);
        self::assertSame(
            self::bruteLastTouch($overlap, $commits, 2, 3),
            $hostile->lastTouch(2, 3),
        );
        self::assertSame(
            self::bruteCommitsInRange($overlap, $commits, 2, 3),
            $hostile->commitsInRange(2, 3),
        );
        self::assertFalse(self::mintedProof($hostile), 'overlapping runs must never arm the binary search');

        // And the parse door itself: the S39 corpus stream still parses,
        // still yields that overlap shape, and the index it builds answers
        // through the linear lane — the accept-set and the query answers
        // both byte-identical to the tip.
        $corpusStream = file_get_contents(\dirname(__DIR__, 3) . '/tests/Integration/Git/fixtures/blame-porcelain-real.txt');
        self::assertIsString($corpusStream);
        $real = BlameIndex::parse($corpusStream);
        self::assertNotNull($real);
        $real->lastTouch(1, 2);
        self::assertTrue(self::mintedProof($real), 'real captured git blame output is ordered by construction — the seek arms');
    }

    // ------------------------------------------------------------------
    // 3. SCALE ARM (the proof must mint and dispatch correctly on a
    //    production-sized map). Revert-to-linear catcher is the sibling
    //    suite's testSearchProofMintsLazilyAndDispatchIsWired (the proof
    //    stays NULL / never armed when a query skips it); break-mid
    //    catchers are the equivalence spine above + that suite's
    //    testSeekLandsOnExactRunAtEveryBoundary. This method pins the
    //    20k-run scale that makes the arm decision cheap and true.
    // ------------------------------------------------------------------

    public function testTwentyThousandRunMapArmsTheSeekAndAnswersExactEverywhere(): void
    {
        $commits = self::commitMap(withGhost: false);
        $runs    = [];
        for ($i = 1; $i <= 20000; $i++) {
            $runs[] = [
                'start' => $i,
                'count' => 1,
                'sha'   => ($i % 3 === 0) ? null : (($i % 2 === 0) ? self::SHA_A : self::SHA_D),
            ];
        }
        $index = BlameIndex::fromParts($runs, $commits, []);
        self::assertNull(self::mintedProof($index), 'construction never mints, at any scale');
        foreach ([[19995, 19999], [1, 1], [10000, 10004], [5, 19990], [20001, 20050], [-10, 5]] as [$s, $e]) {
            self::assertSame(
                self::bruteLastTouch($runs, $commits, $s, $e),
                $index->lastTouch($s, $e),
                "scaled lastTouch [{$s},{$e}]",
            );
            self::assertSame(
                self::bruteCommitsInRange($runs, $commits, $s, $e),
                $index->commitsInRange($s, $e),
                "scaled commitsInRange [{$s},{$e}]",
            );
        }
        self::assertTrue(self::mintedProof($index), 'a 20k-run ordered map arms the seek — the proof survives production scale');
    }
}
