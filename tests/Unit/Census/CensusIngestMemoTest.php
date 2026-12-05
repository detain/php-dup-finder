<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallSequenceCensus;
use Phpdup\Census\SubtreeCensus;

/**
 * roster-S14 (fixes roster-017): the ingest-version memo and the
 * suppression-before-construction law on SubtreeCensus and
 * CallSequenceCensus.
 *
 * Pins, per class:
 *  - memo-hit: re-calls of rows()/maximalRows() at one ingest version
 *    return the IDENTICAL list (assertSame — the row objects are the
 *    same instances; a silent rebuild would mint new ones), and the
 *    per-instance construction seam stays flat (N calls, one build);
 *  - stale-memo: any recordFile()/recordFileJson() after a read bumps
 *    the version so the next rows()/maximalRows() reflects the new
 *    ingest (removing the bump reddens these arms — proven by
 *    mutation in the step impl);
 *  - suppression-before-construction: a fresh-instance maximalRows()
 *    pass constructs EXACTLY count(keep) rows — dropped hashes/windows
 *    never allocate a row and (on the calls side) never pay
 *    sampleLocations()/argDiffFor();
 *  - per-instance: two instances hold independent memos and counters
 *    (a process-wide static would leak across them).
 */
final class CensusIngestMemoTest extends TestCase
{
    /** @param list<array{0:string,1:string,2:int,3:string,4:int,5:list<int>}> $sites */
    private static function idiomPayload(array $sites, array $edges = []): array
    {
        return ['sites' => $sites, 'edges' => $edges];
    }

    /** @param list<string> $names @param list<int> $lines @param list<list<string>> $args */
    private static function callRecordJson(array $names, array $lines, array $args): string
    {
        return json_encode([[
            'names'     => $names,
            'lines'     => $lines,
            'args'      => $args,
            'firstLine' => 1,
            'lastLine'  => 99,
        ]], JSON_THROW_ON_ERROR);
    }

    public function testIdiomRowsMemoHitBuildsOnce(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::idiomPayload([['k1', 'abs1', 10, 'Expr_x', 1, [40]]]));
        $census->recordFile('b.php', self::idiomPayload([
            ['k1', 'abs1', 10, 'Expr_x', 1, [7]],
            ['k2', 'abs2', 6, 'Stmt_y', 2, [3, 9]],
        ]));

        $rows = $census->rows();
        self::assertCount(2, $rows);
        self::assertSame(2, $census->rowsConstructed(), 'first build constructs each distinct hash once');

        $again  = $census->rows();
        $again2 = $census->rows();
        self::assertSame($rows, $again, 'memo hit returns the identical list (same row instances)');
        self::assertSame($rows, $again2);
        self::assertSame(2, $census->rowsConstructed(), 'N rows() calls at one version build once');
    }

    public function testIdiomLateRecordFileInvalidatesRowsMemo(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::idiomPayload([['k1', 'abs1', 10, 'Expr_x', 1, [40]]]));
        self::assertCount(1, $census->rows(), 'pre-state: only k1, no location pair yet');
        self::assertSame([], $census->rows()[0]->locations);

        $census->recordFile('b.php', self::idiomPayload([
            ['k1', 'abs1', 10, 'Expr_x', 1, [7]],
            ['k2', 'abs2', 6, 'Stmt_y', 2, [3, 9]],
        ]));

        $rows = $census->rows();
        self::assertCount(2, $rows, 'a late recordFile must not be hidden by the memo');
        self::assertSame(['a.php:40', 'b.php:7'], $rows[0]->locations, 'the re-read sees the paired sample');
        self::assertSame('k1', $rows[0]->exactHash);
        self::assertSame('k2', $rows[1]->exactHash);
        self::assertSame(['b.php:3', 'b.php:9'], $rows[1]->locations);
        self::assertSame(
            3,
            $census->rowsConstructed(),
            'rebuild after the bump constructs only the NEW version once (1 stale + 2 fresh)',
        );
    }

    public function testIdiomLateRecordFileInvalidatesMaximalMemo(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::idiomPayload([['k1', 'abs1', 10, 'Expr_x', 2, [40, 41]]]));
        $first = $census->maximalRows();
        self::assertCount(1, $first);
        self::assertSame($first, $census->maximalRows(), 'stable version: identical list');

        $census->recordFile('b.php', self::idiomPayload([['k7', 'abs7', 4, 'Expr_z', 2, [5, 6]]]));
        $after = $census->maximalRows();
        self::assertCount(2, $after, 'the maximal memo rides the same ingest bump');
        self::assertSame('k7', $after[1]->exactHash, 'new unsuppressed hash appears in the maximal ledger');
    }

    public function testIdiomMaximalRowsConstructsOnlyKeptKeys(): void
    {
        $census = new SubtreeCensus();
        // p and c both reach support 2; the observed parent p (equal
        // support) suppresses c under §5c — the kept ledger is {p}.
        $census->recordFile('a.php', self::idiomPayload(
            [
                ['p', 'ap', 20, 'Expr_y', 2, [1, 10]],
                ['c', 'ac', 10, 'Stmt_x', 2, [2, 11]],
            ],
            [['c', 'p', 2]],
        ));
        self::assertSame(2, $census->hashCount());
        self::assertSame(0, $census->rowsConstructed(), 'fresh instance has constructed nothing');

        $maximal = $census->maximalRows();
        self::assertCount(1, $maximal);
        self::assertSame('p', $maximal[0]->exactHash);
        self::assertSame(
            1,
            $census->rowsConstructed(),
            'suppression runs BEFORE construction — the dropped hash never allocates an IdiomRow',
        );
    }

    public function testIdiomFullRunCollapsesToSingleBuild(): void
    {
        // The full-run read shape: HelperAdoption + JsonReporter +
        // AuditMdReporter each call maximalRows() on the shared
        // instance — four reads, one construction set.
        $census = new SubtreeCensus();
        $census->recordFile('a.php', self::idiomPayload([['k1', 'abs1', 10, 'Expr_x', 2, [40, 41]]]));
        $census->recordFile('b.php', self::idiomPayload([['k1', 'abs1', 10, 'Expr_x', 2, [7, 8]]]));

        $first  = $census->maximalRows();
        $second = $census->maximalRows();
        $third  = $census->maximalRows();
        $fourth = $census->maximalRows();
        self::assertSame($first, $second);
        self::assertSame($first, $third);
        self::assertSame($first, $fourth);
        self::assertSame(1, $census->rowsConstructed(), 'three consumers, one build per census');
    }

    public function testCallsMaximalRowsDropsWindowsBeforeArgAndSampleLegs(): void
    {
        $census = new CallSequenceCensus();
        foreach (['f1.php', 'f2.php', 'f3.php'] as $f) {
            $census->recordFileJson($f, self::callRecordJson(['a', 'b', 'c'], [1, 2, 3], [[], [], []]));
        }
        // ab, bc and abc all sit at support 3; abc extends both smaller
        // windows, so the maximal ledger is the 3-chain alone.
        self::assertSame(3, $census->windowCount());
        self::assertSame(0, $census->rowsConstructed());

        $maximal = $census->maximalRows();
        self::assertCount(1, $maximal);
        self::assertSame(['a', 'b', 'c'], $maximal[0]->names);
        self::assertSame(
            1,
            $census->rowsConstructed(),
            'dropped windows never reach buildRow — no sampleLocations/argDiffFor spend on them',
        );

        self::assertSame($maximal, $census->maximalRows(), 'memo hit returns the identical list');
        self::assertSame($maximal, $census->maximalRows());
        self::assertSame(1, $census->rowsConstructed(), 're-calls at a stable version build nothing');
    }

    public function testCallsLateRecordFileInvalidatesMemo(): void
    {
        $census = new CallSequenceCensus();
        $census->recordFileJson('a.php', self::callRecordJson(['x', 'y'], [5, 6], [['q'], []]));
        self::assertSame([], $census->rows(), 'single-site windows are support-invisible');
        self::assertSame([], $census->maximalRows());

        $census->recordFileJson('b.php', self::callRecordJson(['x', 'y'], [2, 4], [['r'], []]));
        $rows = $census->rows();
        self::assertCount(1, $rows, 'the late second site must not be memo-hidden');
        self::assertSame(['x', 'y'], $rows[0]->names);
        self::assertSame(['a.php:5', 'b.php:2'], $rows[0]->locations);
        self::assertSame(
            ['slot' => 0, 'call' => 'x', 'values' => [['token' => 'q', 'sites' => 1], ['token' => 'r', 'sites' => 1]], 'none' => 0],
            $rows[0]->argDiff[0],
            'the arg table is rebuilt for the new version, not carried stale',
        );
        // Value equality (not identity) on purpose: with suppression-
        // before-construction the maximal view builds its own kept-only
        // rows instead of filtering the raw list, so the instances
        // legitimately differ while the rendered content is equal.
        self::assertEquals($rows, $census->maximalRows(), 'no extension edges: maximal view equals the raw ledger');
    }

    public function testMemoIsPerInstanceNotProcessWide(): void
    {
        $a = new SubtreeCensus();
        $b = new SubtreeCensus();
        $a->recordFile('only-a.php', self::idiomPayload([['k1', 'abs1', 10, 'Expr_x', 1, [40]]]));
        $b->recordFile('only-b.php', self::idiomPayload([
            ['k1', 'abs1', 10, 'Expr_x', 1, [40]],
            ['k2', 'abs2', 6, 'Stmt_y', 1, [3]],
        ]));

        self::assertCount(1, $a->rows(), 'instance A cannot see instance B ingest');
        self::assertCount(2, $b->rows());
        self::assertSame(1, $a->rowsConstructed(), 'construction seam is per instance, never a static');
        self::assertSame(2, $b->rowsConstructed());

        $callsA = new CallSequenceCensus();
        $callsB = new CallSequenceCensus();
        $callsA->recordFileJson('m.php', self::callRecordJson(['p', 'q'], [1, 2], [[], []]));
        self::assertSame([], $callsA->rows());
        self::assertSame(0, $callsA->rowsConstructed());
        self::assertSame([], $callsB->rows());
        self::assertSame(0, $callsB->rowsConstructed(), 'a sibling census cannot feed another memo');
    }
}
