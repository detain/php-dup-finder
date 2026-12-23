<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallSequenceCensus;
use Phpdup\Census\LiteralCensus;
use Phpdup\Census\SubtreeCensus;
use Phpdup\Cli\Config;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\Report;
use ReflectionClass;
use ReflectionMethod;

/**
 * E-44 (once-157): the censusSection() venue belt.
 *
 * The three census emitters (idiom 3.1, call-protocol 3.5, literal 3.3)
 * once hand-rolled the same bounded-row loop — cap check, break,
 * per-row key spelling — so the locations/sample shaping existed three
 * ways and was drift-prone. The refactor routed all three through one
 * private censusSection() venue; the /tmp pre/post payload diff at the
 * refactor commit proved byte identity (158,620 bytes over seven
 * armed/unarmed cases, diff empty). This file keeps that equality
 * permanent: each block's whole shape is pinned against literal expected
 * bytes, the CENSUS_TOP_ROWS cap is pinned to present exactly one code
 * reference (the venue — an emitter may never re-grow its own loop),
 * and the shared truncation posture is asserted across all three blocks
 * in a single build.
 */
final class JsonReporterCensusSectionTest extends TestCase
{
    /** @param array<string,list<array{names:list<string>,lines:list<int>}>> $perFile */
    private static function callsWith(array $perFile): CallSequenceCensus
    {
        $census = new CallSequenceCensus();
        foreach ($perFile as $file => $records) {
            $payload = array_map(static fn (array $r): array => [
                'names' => $r['names'], 'lines' => $r['lines'],
                'args'  => array_fill(0, count($r['names']), []),
                'firstLine' => min($r['lines']), 'lastLine' => max($r['lines']),
            ], $records);
            $census->recordFileJson($file, json_encode($payload));
        }
        return $census;
    }

    /** @param array<string,list<string>> $perFile values repeated once per file */
    private static function literalsWith(array $perFile): LiteralCensus
    {
        $census = new LiteralCensus();
        foreach ($perFile as $file => $values) {
            $payload = array_map(static fn (string $v): array => [
                'string', sha1('string' . "\1" . $v), $v, '', 1, [7], strlen($v),
            ], $values);
            $census->recordFileJson($file, json_encode($payload));
        }
        return $census;
    }

    /**
     * $count distinct two-site idioms, one site in /p/x.php and one in
     * /p/y.php; keys sort '%02d' so the hash-asc tie-break is predictable.
     */
    private static function idiom(int $count): SubtreeCensus
    {
        $census = new SubtreeCensus(SubtreeCensus::DEFAULT_SAMPLE_CAP);
        $x = [];
        $y = [];
        for ($i = 0; $i < $count; $i++) {
            $key = sprintf('%02d', $i) . str_repeat('a', 38);
            $x[] = [$key, $key, 6, 'Expression', 1, [3 + $i]];
            $y[] = [$key, $key, 6, 'Expression', 1, [103 + $i]];
        }
        $census->recordFile('/p/x.php', ['sites' => $x, 'edges' => []]);
        $census->recordFile('/p/y.php', ['sites' => $y, 'edges' => []]);
        return $census;
    }

    private static function report(
        ?SubtreeCensus $idiom = null,
        ?CallSequenceCensus $calls = null,
        ?LiteralCensus $literals = null,
    ): Report {
        return new Report(
            files: 2, blocks: 9, parseErrors: 0, clusters: [],
            config: Config::defaults(['/nowhere']),
            idiomCensus: $idiom,
            callSequences: $calls,
            literalCensus: $literals,
        );
    }

    public function testVenueIsTheSoleCodeHomeOfTheCensusRowCap(): void
    {
        $method = new ReflectionMethod(JsonReporter::class, 'censusSection');
        $this->assertTrue($method->isPrivate() && $method->isStatic(),
            'the venue is a private static helper of the reporter');

        $src = (new ReflectionClass(JsonReporter::class))->getFileName();
        $this->assertIsString($src);
        $code = file_get_contents($src);
        $this->assertIsString($code);
        // Exactly one code-level reference to the cap: the venue's own
        // guard. If an emitter ever re-grows a hand-rolled loop this
        // count moves — the drift the finding was about.
        $this->assertSame(1, substr_count($code, 'self::CENSUS_TOP_ROWS'),
            'CENSUS_TOP_ROWS is enforced once, inside censusSection()');
    }

    public function testIdiomBlockRowsAreVenueProjectedToPinnedBytes(): void
    {
        $block = (new JsonReporter())->build(self::report(idiom: self::idiom(2)))['summary']['idiom_census'];
        $this->assertSame(['hashes', 'sites', 'rows'], array_keys($block));
        $this->assertSame(2, $block['hashes']);
        $this->assertSame(4, $block['sites'], 'counters stay corpus-complete above the capped rows');
        $this->assertSame([
            [
                'hash'      => '00' . str_repeat('a', 38),
                'abstract'  => '00' . str_repeat('a', 38),
                'nodes'     => 6,
                'root'      => 'Expression',
                'sites'     => 2,
                'files'     => 2,
                'locations' => ['/p/x.php:3', '/p/y.php:103'],
            ],
            [
                'hash'      => '01' . str_repeat('a', 38),
                'abstract'  => '01' . str_repeat('a', 38),
                'nodes'     => 6,
                'root'      => 'Expression',
                'sites'     => 2,
                'files'     => 2,
                'locations' => ['/p/x.php:4', '/p/y.php:104'],
            ],
        ], $block['rows'], 'row key order is the projection contract, unchanged by the venue');
    }

    public function testCallBlockRowsAreVenueProjectedToPinnedBytes(): void
    {
        $calls = self::callsWith([
            '/p/a.php' => [['names' => ['do_thing', 'log_thing'], 'lines' => [5, 6]]],
            '/p/b.php' => [['names' => ['do_thing', 'log_thing'], 'lines' => [7, 8]]],
        ]);
        $block = (new JsonReporter())->build(self::report(calls: $calls))['summary']['call_sequences'];
        $this->assertSame(['windows', 'sites', 'rows'], array_keys($block));
        $this->assertSame(1, $block['windows'], 'windows counts distinct protocol keys, not occurrences');
        $this->assertSame(2, $block['sites']);
        $this->assertSame([[
            'names'     => ['do_thing', 'log_thing'],
            'length'    => 2,
            'sites'     => 2,
            'files'     => 2,
            'locations' => ['/p/a.php:5', '/p/b.php:7'],
            'arg_diff'  => [],
        ]], $block['rows']);
    }

    public function testLiteralBlockRowsAreVenueProjectedToPinnedBytes(): void
    {
        $literals = self::literalsWith([
            '/p/a.php' => ['shared_literal_value'],
            '/p/b.php' => ['shared_literal_value'],
        ]);
        $block = (new JsonReporter())->build(self::report(literals: $literals))['summary']['literal_census'];
        $this->assertSame(['kinds', 'sites', 'rows', 'families', 'families_computed'], array_keys($block));
        $this->assertSame(['string', 'array', 'number', 'skeleton', 'const'], array_keys($block['kinds']));
        $this->assertSame(2, $block['sites']);
        $this->assertSame([[
            'kind'      => 'string',
            'hash'      => sha1('string' . "\1" . 'shared_literal_value'),
            'sample'    => 'shared_literal_value',
            'roles'     => ['' => 2],
            'sites'     => 2,
            'files'     => 2,
            'locations' => ['/p/a.php:7', '/p/b.php:7'],
        ]], $block['rows']);
        $this->assertSame([], $block['families'], 'one distinct entry forms no near-duplicate family');
        $this->assertTrue($block['families_computed']);
    }

    public function testAllThreeBlocksTruncateAtTheSharedCapInOneBuild(): void
    {
        $pairs = [];
        for ($i = 0; $i < 62; $i++) {
            $pairs[] = ['names' => ['w' . $i, 'x' . $i], 'lines' => [1, 2]];
        }
        $calls = self::callsWith(['/p/a.php' => $pairs, '/p/b.php' => $pairs]);
        $values = [];
        for ($i = 0; $i < 62; $i++) {
            $values[] = sprintf('cap_probe_literal_%03d', $i);
        }
        $literals = self::literalsWith(['/p/a.php' => $values, '/p/b.php' => $values]);

        $summary = (new JsonReporter())->build(
            self::report(idiom: self::idiom(62), calls: $calls, literals: $literals),
        )['summary'];

        $this->assertCount(50, $summary['idiom_census']['rows']);
        $this->assertSame(62, $summary['idiom_census']['hashes'], 'presentation caps, counting does not');
        $this->assertSame(124, $summary['idiom_census']['sites']);

        $this->assertCount(50, $summary['call_sequences']['rows']);
        $this->assertSame(62, $summary['call_sequences']['windows'], 'distinct protocol keys stay corpus-complete');
        $this->assertSame(124, $summary['call_sequences']['sites']);

        $this->assertCount(50, $summary['literal_census']['rows']);
        $this->assertSame(124, $summary['literal_census']['sites']);
    }

    public function testUnarmedBuildGrowsNoCensusKeys(): void
    {
        $summary = (new JsonReporter())->build(self::report())['summary'];
        $this->assertArrayNotHasKey('idiom_census', $summary);
        $this->assertArrayNotHasKey('call_sequences', $summary);
        $this->assertArrayNotHasKey('literal_census', $summary);
    }
}
