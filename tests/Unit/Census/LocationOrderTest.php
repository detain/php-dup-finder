<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallSequenceCensus;
use Phpdup\Census\LiteralCensus;
use Phpdup\Census\LocationOrder;
use Phpdup\Census\SubtreeCensus;

/**
 * roster-S15 (fixes roster-036/roster-039): the ONE canonical
 * LocationOrder comparator shared by all three location-sample censuses.
 *
 * The pins below reproduce the finding's symptom class and prove it
 * impossible: a capped sample list ordered by raw string compare keeps
 * the WRONG survivors once a list crosses a digit boundary
 * ('a.php:10' lexicographically precedes 'a.php:2'). The cross-leg arm
 * additionally proves all three census legs, fed the same file/line
 * witness, emit an identical first-4 sample set — run-over-run and
 * under seeded arrival permutation — because they now share the single
 * comparator, not three copies of it.
 */
final class LocationOrderTest extends TestCase
{
    /**
     * The shared eight-file witness: sixteen (file, line) samples,
     * engineered so the numeric first-4 minima are NOT the string-lex
     * first-4 minima (string order surfaces 'a.php:10'/'a.php:11' —
     * not present here — and would split the e-pair as :100 before
     * :99; any list that grew past a digit boundary changed survivors
     * under the old law).
     *
     * @var list<array{file: string, lines: list<int>}>
     */
    private const WITNESS = [
        ['file' => 'a.php', 'lines' => [1, 2]],
        ['file' => 'b.php', 'lines' => [1, 9]],
        ['file' => 'c.php', 'lines' => [10, 11]],
        ['file' => 'd.php', 'lines' => [12, 13]],
        ['file' => 'e.php', 'lines' => [99, 100]],
        ['file' => 'f.php', 'lines' => [101, 102]],
        ['file' => 'g.php', 'lines' => [20, 30]],
        ['file' => 'h.php', 'lines' => [3, 4]],
    ];

    /** @var list<string> */
    private const EXPECTED_FIRST4 = ['a.php:1', 'a.php:2', 'b.php:1', 'b.php:9'];

    /** @var list<string> */
    private const EXPECTED_ALL = [
        'a.php:1', 'a.php:2', 'b.php:1', 'b.php:9', 'c.php:10', 'c.php:11',
        'd.php:12', 'd.php:13', 'e.php:99', 'e.php:100', 'f.php:101', 'f.php:102',
        'g.php:20', 'g.php:30', 'h.php:3', 'h.php:4',
    ];

    public function testNumericOrderBeatsStringLexAtDigitBoundaries(): void
    {
        self::assertSame(1, LocationOrder::compareLocations('a.php:10', 'a.php:2'));
        self::assertSame(-1, LocationOrder::compareLocations('a.php:2', 'a.php:10'));
        self::assertSame(-1, LocationOrder::compareLocations('a.php:2', 'b.php:100'));
        self::assertSame(0, LocationOrder::compareLocations('a.php:2', 'a.php:2'));

        // The witness that the OLD law differed: plain string order
        // puts the ten BEFORE the two — the digit-boundary divergence
        // class the finding minted (roster-036/roster-039).
        self::assertLessThan(0, strcmp('a.php:10', 'a.php:2'));

        // The pair form is the same law on {file,line} arrays.
        self::assertSame(-1, LocationOrder::compare(['file' => 'a.php', 'line' => 2], ['file' => 'a.php', 'line' => 10]));
        self::assertSame(1, LocationOrder::compare(['file' => 'a.php', 'line' => 10], ['file' => 'a.php', 'line' => 2]));

        // Colon-safe files: the split rides the LAST colon.
        self::assertSame(-1, LocationOrder::compareLocations('we:ird.php:5', 'we:ird.php:60'));
        // A no-colon key degenerates to file-only ordering (line 0).
        self::assertSame(-1, LocationOrder::compareLocations('plain.php', 'plain.php:1'));
    }

    public function testEqualComparingLocationsAreTheSameString(): void
    {
        // TOTAL-ORDER TRUTH: lines arrive through the is_int() doors,
        // so every producer-minted string is the canonical spelling of
        // its number — among canonical spellings, equal comparison
        // means byte-identical strings, hence interchangeable.
        $distinct = ['a.php:1', 'a.php:10', 'a.php:2', 'b.php:1'];
        foreach ($distinct as $x) {
            foreach ($distinct as $y) {
                if (LocationOrder::compareLocations($x, $y) === 0) {
                    self::assertSame($x, $y);
                }
            }
        }

        // A hand-forged non-canonical spelling ('a.php:01') compares
        // equal to its canonical twin by design ((int) normalisation)
        // — unreachable through any ingest door, pinned here so the
        // equivalence class is explicit rather than implied.
        self::assertSame(0, LocationOrder::compareLocations('a.php:01', 'a.php:1'));

        // Duplicate sightings are kept as separate entries; their
        // mutual order cannot matter (same string), and their position
        // against the neighbours is decided by the comparator.
        $census = new SubtreeCensus(sampleCap: 4);
        $census->recordFile('a.php', ['sites' => [['k1', 'abs', 9, 'Expr_x', 1, [2]]], 'edges' => []]);
        $census->recordFile('a.php', ['sites' => [['k1', 'abs', 9, 'Expr_x', 1, [2, 1]]], 'edges' => []]);
        self::assertSame(['a.php:1', 'a.php:2', 'a.php:2'], $census->rows()[0]->locations);
    }

    public function testIdiomLegFirst4StableAcrossRunsAndPermutations(): void
    {
        $first = null;
        foreach (self::orders() as $order) {
            $census = new SubtreeCensus(sampleCap: 4);
            foreach ($order as $i) {
                $w = self::WITNESS[$i];
                $census->recordFile($w['file'], [
                    'sites' => [['k1', 'abs', 9, 'Expr_x', 2, $w['lines']]],
                    'edges' => [],
                ]);
            }
            $locations = $census->rows()[0]->locations;
            $first   ??= $locations;
            self::assertSame($first, $locations, 'sample set depends on arrival order');
            self::assertSame(self::EXPECTED_FIRST4, $locations);
        }
    }

    public function testLiteralLegFirst4StableAcrossRunsAndPermutations(): void
    {
        $first = null;
        foreach (self::orders() as $order) {
            $census = new LiteralCensus(sampleCap: 4);
            foreach ($order as $i) {
                $w    = self::WITNESS[$i];
                $hash = sha1("string\1SAMPLE");
                $census->recordFile($w['file'], [['string', $hash, 'SAMPLE', 'arg', 2, $w['lines'], 6]]);
            }
            $locations = $census->rows()[0]->locations;
            $first   ??= $locations;
            self::assertSame($first, $locations, 'sample set depends on arrival order');
            self::assertSame(self::EXPECTED_FIRST4, $locations);
        }
    }

    public function testCallSequenceLegFirst4StableAcrossRunsAndPermutations(): void
    {
        $first = null;
        foreach (self::orders() as $order) {
            $census = new CallSequenceCensus(sampleCap: 4);
            foreach ($order as $i) {
                $w = self::WITNESS[$i];
                $census->recordFile($w['file'], $this->windowRecords($w));
            }
            $row = $census->rows()[0];
            self::assertSame(['m0', 'm1'], $row->names);
            $locations = $row->locations;
            $first   ??= $locations;
            self::assertSame($first, $locations, 'sample set depends on arrival order');
            self::assertSame(self::EXPECTED_FIRST4, $locations);
        }
    }

    public function testAllThreeLegsEmitTheIdenticalSampleSetCappedAndWide(): void
    {
        $idiom   = $this->idiomLocations(4);
        $literal = $this->literalLocations(4);
        $calls   = $this->callLocations(4);
        self::assertSame(self::EXPECTED_FIRST4, $idiom);
        self::assertSame($idiom, $literal, 'LiteralCensus diverged from SubtreeCensus');
        self::assertSame($idiom, $calls, 'CallSequenceCensus diverged from SubtreeCensus');

        // Uncapped (cap = the full 16 witnesses), all three render the
        // complete numeric order. The e-pair proves the string-lex
        // class: string order interleaves 'e.php:100' before
        // 'e.php:99', the comparator never does.
        $idiomWide   = $this->idiomLocations(16);
        $literalWide = $this->literalLocations(16);
        $callsWide   = $this->callLocations(16);
        self::assertSame(self::EXPECTED_ALL, $idiomWide);
        self::assertSame(self::EXPECTED_ALL, $literalWide);
        self::assertSame(self::EXPECTED_ALL, $callsWide);
        self::assertContains('e.php:99', $idiomWide);
        self::assertLessThan(
            array_search('e.php:100', $idiomWide, true),
            array_search('e.php:99', $idiomWide, true),
            'numeric-line order must keep :99 below :100',
        );
    }

    /**
     * One wire record per witness line: a window's occurrence samples
     * its START line, so two records mint the file's two sample lines.
     *
     * @param array{file: string, lines: list<int>} $w
     *
     * @return list<array{names: list<string>, lines: list<int>, args: list<list<string>>, firstLine: int, lastLine: int}>
     */
    private function windowRecords(array $w): array
    {
        $records = [];
        foreach ($w['lines'] as $line) {
            $records[] = [
                'names'     => ['m0', 'm1'],
                'lines'     => [$line, $line],
                'args'      => [[], []],
                'firstLine' => $line,
                'lastLine'  => $line,
            ];
        }
        return $records;
    }

    /** @return list<string> */
    private function idiomLocations(int $cap): array
    {
        $census = new SubtreeCensus(sampleCap: $cap);
        foreach (self::WITNESS as $w) {
            $census->recordFile($w['file'], [
                'sites' => [['k1', 'abs', 9, 'Expr_x', 2, $w['lines']]],
                'edges' => [],
            ]);
        }
        return $census->rows()[0]->locations;
    }

    /** @return list<string> */
    private function literalLocations(int $cap): array
    {
        $census  = new LiteralCensus(sampleCap: $cap);
        $hashKey = sha1("string\1SAMPLE");
        foreach (self::WITNESS as $w) {
            $census->recordFile($w['file'], [['string', $hashKey, 'SAMPLE', 'arg', 2, $w['lines'], 6]]);
        }
        return $census->rows()[0]->locations;
    }

    /** @return list<string> */
    private function callLocations(int $cap): array
    {
        $census = new CallSequenceCensus(sampleCap: $cap);
        foreach (self::WITNESS as $w) {
            $census->recordFile($w['file'], $this->windowRecords($w));
        }
        return $census->rows()[0]->locations;
    }

    /**
     * Deterministic arrival orders: natural twice (run-over-run
     * stability of the build itself), exact reverse, and seeded
     * shuffles (arrival permutation).
     *
     * @return list<list<int>>
     */
    private static function orders(): array
    {
        $natural = range(0, count(self::WITNESS) - 1);
        $orders  = [$natural, $natural, array_reverse($natural)];
        foreach ([1, 2, 3] as $seed) {
            $shuffled = $natural;
            mt_srand(20261205 + $seed);
            shuffle($shuffled);
            $orders[] = $shuffled;
        }
        return $orders;
    }
}
