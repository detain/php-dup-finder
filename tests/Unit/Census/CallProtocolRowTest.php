<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallProtocolRow;
use Phpdup\Census\CallSequenceCensus;

/**
 * roster-S08 (fixes roster-042): the row-class construction door. `length`
 * is a derived redundancy beside `names` — this fence is the ONLY way to
 * enter it with the two disagreeing (the sole producer
 * CallSequenceCensus::rows() has always passed them equal, so the door is
 * a fence, not a bug fix). The census tests cover the producer side; no
 * row-test home existed here until now.
 */
final class CallProtocolRowTest extends TestCase
{
    /** @param list<string> $names @param list<string> $locations @param list<array{slot:int,call:string,values:list<array{token:string,sites:int}>,none:int}> $argDiff */
    private static function row(array $names, int $length, array $locations = [], array $argDiff = []): CallProtocolRow
    {
        return new CallProtocolRow(
            names:     $names,
            length:    $length,
            sites:     3,
            files:     2,
            locations: $locations,
            argDiff:   $argDiff,
        );
    }

    public function testRefusesLengthShorterThanNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid CallProtocolRow length (expected count of names)');
        self::row(['a', 'b', 'c'], 2);
    }

    public function testRefusesLengthLongerThanNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid CallProtocolRow length (expected count of names)');
        self::row(['a', 'b'], 3);
    }

    public function testRefusesWidthOnEmptyNames(): void
    {
        // Degenerate corruption both legs at once: a declared window with no
        // name column behind it (kills an `if ($names !== [] && …)` dodge).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid CallProtocolRow length (expected count of names)');
        self::row([], 1);
    }

    public function testExactLengthConstructsWithNonParallelArraysAtTheirOwnSizes(): void
    {
        // Positive control: equality is the WHOLE law. A short capped sample
        // (1 < 3) and a sparse slot-major table (1 row, slot 2) are normal
        // producer shapes — a fence that grew count guards here would refuse
        // the rows CallSequenceCensus mints today.
        $row = self::row(
            ['a', 'b', 'c'],
            3,
            ['x.php:7'],
            [['slot' => 2, 'call' => 'c', 'values' => [['token' => "'x'", 'sites' => 2], ['token' => "'y'", 'sites' => 1]], 'none' => 0]],
        );
        $this->assertSame(['a', 'b', 'c'], $row->names);
        $this->assertSame(3, $row->length);
        $this->assertCount(1, $row->locations, 'capped sample stays short');
        $this->assertCount(1, $row->argDiff, 'sparse table stays sparse');
    }

    public function testProducerMintedRowsAllPassTheFence(): void
    {
        // The door must never bind today's mints: one 24-call list enumerates
        // the a,b pairs into 12-site windows, so rows() carries 10-sample
        // location lists (cap) beside length-2 names — exactly the shape a
        // wrongly-aimed count guard would reject.
        $names = [];
        $lines = [];
        $args  = [];
        for ($i = 0; $i < 24; $i++) {
            $names[] = $i % 2 === 0 ? 'a' : 'b';
            $lines[] = $i + 1;
            $args[]  = [];
        }
        $census = new CallSequenceCensus();
        $census->recordFile('m.php', [[
            'names'     => $names,
            'lines'     => $lines,
            'args'      => $args,
            'firstLine' => 1,
            'lastLine'  => 24,
        ]]);
        $rows = $census->rows();
        $this->assertNotEmpty($rows);
        $overCap = 0;
        foreach ($rows as $row) {
            $this->assertCount($row->length, $row->names, 'minted rows satisfy the door unaided');
            if (count($row->locations) !== $row->length) {
                $overCap++;
            }
        }
        $this->assertGreaterThan(0, $overCap, 'a minted row outruns its name column — the fence is length↔names only');
    }
}
