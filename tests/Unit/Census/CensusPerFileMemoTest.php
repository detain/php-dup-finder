<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\SubtreeCensus;

/**
 * roster-S17 (fixes roster-004): the belt memo on the two per-exact
 * item-3.2 doors — SubtreeCensus::sitesPerFile() (the re-ksort-per-read
 * leg the finding named) and linesPerFile() — behind the ONE roster-S14
 * ingest-version guard (the idiom from reviews/exec/roster-S14.impl.md
 * '## reuse', verbatim shape: bump first in the writer, lazy version
 * equality on read, per-instance seam gauge).
 *
 * Pins:
 *  - memo-hit: re-reads at one ingest version answer from the memo
 *    (gauge flat) and the handed-out array is a value copy — a caller
 *    denting its local never corrupts the next read;
 *  - delayed query: build -> record a new file -> the very next read
 *    shows the new state (the S14 stale-memo arm, on the file doors);
 *  - throw arm: a row that throws mid-payload already bumped the
 *    version (door law), so the memo reflects the partial ingest —
 *    stale on every path, thrown or not;
 *  - absent key: the honest empty answer is itself cached (one build
 *    per (exact, door) per epoch, nothing re-walked);
 *  - per-instance: two censuses hold independent memos and gauges.
 */
final class CensusPerFileMemoTest extends TestCase
{
    /** @param list<array{0:string,1:string,2:int,3:string,4:int,5:list<int>}> $sites */
    private static function payload(array $sites): array
    {
        return ['sites' => $sites, 'edges' => []];
    }

    public function testSitesPerFileMemoServesRepeatsFromOneBuild(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('b.php', self::payload([['K', 'A', 6, 'Expr_x', 2, [7, 9]]]));
        $census->recordFile('a.php', self::payload([['K', 'A', 6, 'Expr_x', 1, [4]]]));
        self::assertSame(0, $census->perFileMemoBuilt(), 'no door read, no build');

        $first = $census->sitesPerFile('K');
        self::assertSame(['a.php' => 1, 'b.php' => 2], $first);
        self::assertSame(1, $census->perFileMemoBuilt(), 'first read builds the sorted copy once');

        $second = $census->sitesPerFile('K');
        self::assertSame($first, $second, 'memo hit, same sorted answer');
        self::assertSame(1, $census->perFileMemoBuilt(), 're-reads never re-ksort');

        // Value-copy posture: a consumer merging the door into its own
        // table (HelperAdoption does) must not be able to dent the memo.
        unset($second['a.php']);
        $second['zz.injected'] = 999;
        self::assertSame($first, $census->sitesPerFile('K'), 'local writes never corrupt the memo');
        self::assertSame(1, $census->perFileMemoBuilt(), 'the dented local cost nothing');
    }

    public function testLinesPerFileDoorRidesTheSameGuard(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::payload([['K', 'A', 6, 'Expr_x', 5, [4, 9]]]));

        self::assertSame(['a.php' => [4, 9]], $census->linesPerFile('K'));
        self::assertSame(1, $census->perFileMemoBuilt(), 'lines door counts on the shared gauge');
        self::assertSame(['a.php' => [4, 9]], $census->linesPerFile('K'));
        self::assertSame(1, $census->perFileMemoBuilt(), 'memo hit on both doors');

        $census->sitesPerFile('K');
        self::assertSame(2, $census->perFileMemoBuilt(), 'the two doors fill separate slots of one epoch');
    }

    public function testAbsentKeyEmptyAnswerIsCached(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::payload([['K', 'A', 6, 'Expr_x', 1, [4]]]));

        self::assertSame([], $census->sitesPerFile('nope'));
        self::assertSame([], $census->linesPerFile('nope'));
        self::assertSame(2, $census->perFileMemoBuilt(), 'the honest empty answer is built once per door');
        self::assertSame([], $census->sitesPerFile('nope'));
        self::assertSame([], $census->linesPerFile('nope'));
        self::assertSame(2, $census->perFileMemoBuilt(), 'absent-key misses never re-walk');
    }

    public function testIngestBumpRebuildsForTheNextQuery(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::payload([['K', 'A', 6, 'Expr_x', 1, [4]]]));
        self::assertSame(['a.php' => 1], $census->sitesPerFile('K'));
        self::assertSame(1, $census->perFileMemoBuilt());

        // Delayed-query law: record AFTER a read, the very next read of
        // the SAME key must show the new state (a memo that outlived
        // the bump would serve ['a.php' => 1] forever).
        $census->recordFile('b.php', self::payload([['K', 'A', 6, 'Expr_x', 2, [7, 9]]]));
        self::assertSame(['a.php' => 1, 'b.php' => 2], $census->sitesPerFile('K'), 'stale sites memo impossible');
        self::assertSame(['a.php' => [4], 'b.php' => [7, 9]], $census->linesPerFile('K'), 'stale lines memo impossible');
        self::assertSame(3, $census->perFileMemoBuilt(), 'one rebuild per door, only the queried key');
    }

    public function testThrowingIngestStillInvalidates(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::payload([['K', 'A', 6, 'Expr_x', 1, [4]]]));
        self::assertSame(['a.php' => 1], $census->sitesPerFile('K'));

        // Second row is malformed (count < 1): the first row is already
        // applied (partial ingest), the bump ran FIRST (S14 door law),
        // so the next read must reflect b.php's applied occurrence.
        try {
            $census->recordFile('b.php', self::payload([
                ['K', 'A', 6, 'Expr_x', 1, [5]],
                ['J', 'B', 6, 'Expr_x', 0, []],
            ]));
            self::fail('malformed idiom site row must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('count>=1', $e->getMessage());
        }

        self::assertSame(['a.php' => 1, 'b.php' => 1], $census->sitesPerFile('K'), 'the throw path leaves no stale memo');
        self::assertGreaterThan(1, $census->perFileMemoBuilt());
    }

    public function testMemoIsPerInstance(): void
    {
        $payload = self::payload([['K', 'A', 6, 'Expr_x', 1, [4]]]);

        $one = new SubtreeCensus();
        $one->recordFile('a.php', $payload);
        $two = new SubtreeCensus();
        $two->recordFile('a.php', $payload);

        $one->sitesPerFile('K');
        self::assertSame(1, $one->perFileMemoBuilt());
        self::assertSame(0, $two->perFileMemoBuilt(), 'a process-wide static memo would leak this build');

        $two->linesPerFile('K');
        $one->sitesPerFile('K');
        self::assertSame(1, $one->perFileMemoBuilt(), 'independent epochs, independent hits');
        self::assertSame(1, $two->perFileMemoBuilt());
    }
}
