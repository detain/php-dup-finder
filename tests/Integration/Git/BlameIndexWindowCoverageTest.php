<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\BlameIndex;
use PHPUnit\Framework\TestCase;

/**
 * roster-S41 (fixes roster-010) — coversWindows(), the timeout-salvage
 * proof gate. A 124 capture is only usable when the narrated stream
 * COMPLETELY answers the requested windows: every window line inside a
 * run, every intersecting run committed (or honestly null-sha).
 *
 * The runs here are built through fromParts() exactly as the load door
 * rebuilds them; the salvage stream itself gets its own pins in
 * ClusterHistoryScopedBlameTest against real git output.
 */
final class BlameIndexWindowCoverageTest extends TestCase
{
    /** @param list<array{start: int, count: int, sha: string|null}> $runs
     *  @param list<string> $commitShas
     *  @param list<array{start: int, end: int}> $windows
     */
    private function covers(array $runs, array $commitShas, array $windows): bool
    {
        $commits = [];
        foreach ($commitShas as $sha) {
            $commits[$sha] = ['author' => 'A', 'time' => 5, 'msg' => 'm'];
        }
        return BlameIndex::fromParts($runs, $commits, [])->coversWindows($windows);
    }

    private function sha(int $n): string
    {
        return str_pad(dechex($n), 40, '0', STR_PAD_LEFT);
    }

    public function testFullyNarratedWindowIsCovered(): void
    {
        $a = $this->sha(1);
        self::assertTrue(
            $this->covers([['start' => 5, 'count' => 4, 'sha' => $a]], [$a], [['start' => 5, 'end' => 8]]),
            'every line of the window sits in a committed run',
        );
    }

    public function testWholeFileRunsCoverAnyInnerWindow(): void
    {
        $a = $this->sha(2);
        self::assertTrue(
            $this->covers([['start' => 1, 'count' => 40, 'sha' => $a]], [$a], [['start' => 5, 'end' => 8]]),
            'a run extending past the window is still an answer for it',
        );
    }

    public function testGapAtTheWindowFrontRefuses(): void
    {
        $a = $this->sha(3);
        self::assertFalse(
            $this->covers([['start' => 6, 'count' => 3, 'sha' => $a]], [$a], [['start' => 5, 'end' => 8]]),
            'line 5 was never narrated — this is the truncated-slice shape',
        );
    }

    public function testGapInsideTheWindowRefuses(): void
    {
        $a = $this->sha(4);
        $b = $this->sha(5);
        self::assertFalse(
            $this->covers(
                [['start' => 5, 'count' => 2, 'sha' => $a], ['start' => 8, 'count' => 1, 'sha' => $b]],
                [$a, $b],
                [['start' => 5, 'end' => 8]],
            ),
            'line 7 is missing between two narrated runs',
        );
    }

    public function testTruncatedDeclaredRunRefuses(): void
    {
        // The proven-length seal turns a mid-run cut into a SHORTER narrated
        // run (stored count = headers-backed): salvage must see 5,6 covered
        // and 7,8 absent, never trust the declaration the stream lacked.
        $a = $this->sha(6);
        self::assertFalse(
            $this->covers([['start' => 5, 'count' => 2, 'sha' => $a]], [$a], [['start' => 5, 'end' => 8]]),
            'the cut capture answers only its narrated prefix',
        );
    }

    public function testDanglingRunShaInsideWindowRefuses(): void
    {
        $a = $this->sha(7);
        self::assertFalse(
            $this->covers([['start' => 5, 'count' => 4, 'sha' => $a]], [], [['start' => 5, 'end' => 8]]),
            'a run naming a commit the metadata map never carries cannot be a complete answer',
        );
    }

    public function testNullShaRunCountsAsCovered(): void
    {
        $a = $this->sha(8);
        self::assertTrue(
            $this->covers(
                [['start' => 5, 'count' => 3, 'sha' => $a], ['start' => 8, 'count' => 1, 'sha' => null]],
                [$a],
                [['start' => 5, 'end' => 8]],
            ),
            'an uncommitted line is a complete blame answer, not a gap',
        );
    }

    public function testInterArmGapIsNotAMissingAnswer(): void
    {
        $a = $this->sha(9);
        $b = $this->sha(10);
        self::assertTrue(
            $this->covers(
                [['start' => 2, 'count' => 2, 'sha' => $a], ['start' => 10, 'count' => 2, 'sha' => $b]],
                [$a, $b],
                [['start' => 2, 'end' => 3], ['start' => 10, 'end' => 11]],
            ),
            'lines 4..9 were never asked — the scoped capture never promised them',
        );
    }

    public function testSecondArmMissingRefuses(): void
    {
        $a = $this->sha(11);
        self::assertFalse(
            $this->covers(
                [['start' => 2, 'count' => 2, 'sha' => $a]],
                [$a],
                [['start' => 2, 'end' => 3], ['start' => 10, 'end' => 11]],
            ),
            'one answered arm of a multi-window ask is still a partial answer',
        );
    }

    public function testRunStraddlingTwoArmsCoversBoth(): void
    {
        $a = $this->sha(12);
        self::assertTrue(
            $this->covers(
                [['start' => 2, 'count' => 10, 'sha' => $a]],
                [$a],
                [['start' => 2, 'end' => 3], ['start' => 10, 'end' => 11]],
            ),
            'one maximal region legitimately spans both arms (absolute line numbers)',
        );
    }

    public function testEmptyWindowListRefuses(): void
    {
        $a = $this->sha(13);
        self::assertFalse(
            $this->covers([['start' => 1, 'count' => 5, 'sha' => $a]], [$a], []),
            'nothing asked is nothing answered',
        );
    }

    public function testMalformedWindowShapeRefuses(): void
    {
        $a = $this->sha(14);
        self::assertFalse(
            $this->covers([['start' => 1, 'count' => 20, 'sha' => $a]], [$a], [['start' => 8, 'end' => 5]]),
            'an inverted window proves nothing',
        );
        self::assertFalse(
            $this->covers([['start' => 1, 'count' => 20, 'sha' => $a]], [$a], [['start' => 0, 'end' => 5]]),
            'line numbers are 1-based in the git domain',
        );
    }

    public function testMalformedRunShapeRefuses(): void
    {
        $a = $this->sha(15);
        self::assertFalse(
            $this->covers([['start' => 5, 'count' => 'four', 'sha' => $a]], [$a], [['start' => 5, 'end' => 8]]),
            'a non-int count is planted material, not a capture',
        );
        self::assertFalse(
            $this->covers([['start' => 5, 'count' => 4]], [$a], [['start' => 5, 'end' => 8]]),
            'a run with no sha field proves nothing',
        );
    }

    public function testWindowsGivenOutOfOrderStillCover(): void
    {
        $a = $this->sha(16);
        $b = $this->sha(17);
        self::assertTrue(
            $this->covers(
                [['start' => 2, 'count' => 2, 'sha' => $a], ['start' => 10, 'count' => 2, 'sha' => $b]],
                [$a, $b],
                [['start' => 10, 'end' => 11], ['start' => 2, 'end' => 3]],
            ),
            'coverage is per-line arithmetic, not list order',
        );
    }
}
