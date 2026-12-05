<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Phpdup\Census\CensusNames;
use Phpdup\Census\CallSequenceMiner;
use Phpdup\Census\LiteralMiner;

/**
 * roster-S02 (fixes roster-002) — the ONE name-shortening venue of the
 * census families. The historic per-file `substr($class, (int) strrpos
 * ($class, '\') + 1)` leg was off-by-one for unnamespaced spellings:
 * strrpos returns false, the cast made it 0, +1 cut the first
 * character — 'Foo::BAR' rendered 'oo::BAR', one-letter classes
 * collapsed to '' so 'A::X' and 'B::X' shared one census token. The
 * pins below lock the false-safe grammar, the byte-identity with the
 * legacy shape for namespaced spellings (the historic qualified path
 * must not drift), and the single-venue end state: no bespoke
 * `(int) strrpos` shortening lives in src/Census/ outside this class.
 */
final class CensusNamesTest extends TestCase
{
    public function testShortNameGrammar(): void
    {
        self::assertSame('Foo', CensusNames::shortName('Foo'), 'unnamespaced name stays whole — the off-by-one cure');
        self::assertSame('A', CensusNames::shortName('A'), 'one-letter class stays whole (legacy shape returned "")');
        self::assertSame('Util', CensusNames::shortName('App\Util'));
        self::assertSame('Util', CensusNames::shortName('\App\Util'), 'leading separator is not a segment');
        self::assertSame('C', CensusNames::shortName('A\B\C'), 'the LAST separator wins');
        self::assertSame('self', CensusNames::shortName('self'), 'keyword receivers stay whole (legacy rendered "elf")');
        self::assertSame('', CensusNames::shortName(''));
    }

    public function testLegacyShapeWasTheDefectAndNamespacedResultsByteHold(): void
    {
        // Contrast: the struck spelling, evaluated here only to document
        // the bug class (no shipped code produces it any more).
        $legacy = static fn (string $c): string => substr($c, (int) strrpos($c, '\\') + 1);
        self::assertSame('oo', $legacy('Foo'), 'the historic first-character truncation');
        self::assertSame('', $legacy('A'), 'the historic collapse of one-letter names');
        self::assertSame($legacy('A'), $legacy('B'), '…which collided A and B into one token');
        self::assertNotSame(CensusNames::shortName('A'), CensusNames::shortName('B'), 'the venue separates them');
        // The qualified path must not move (the refactor is a relocation):
        foreach (['App\Util', '\A\B\C', 'A\B'] as $name) {
            self::assertSame($legacy($name), CensusNames::shortName($name),
                "namespaced $name renders byte-identical");
        }
    }

    public function testSingleVenueEndStateInCensusSource(): void
    {
        // Acceptance end-state: grep of the `(int) strrpos` shortening
        // shape over src/Census/ returns zero live uses outside the one
        // venue class itself (roster-S02; belt per the census-agreement
        // family — the `::`-tail and 'file:line' readers are different
        // grammars and are NOT matched by this shape).
        $files = glob(__DIR__ . '/../../../src/Census/*.php');
        self::assertIsArray($files);
        self::assertGreaterThan(1, count($files), 'the census family source is present for the belt');
        foreach ($files as $file) {
            if (basename($file) === 'CensusNames.php') {
                continue; // the venue itself
            }
            $src = (string) file_get_contents($file);
            self::assertSame(
                0,
                preg_match_all('/\(int\)\s*strrpos\s*\(/', $src),
                basename($file) . ' must not carry a bespoke (int) strrpos shortening',
            );
        }
    }

    public function testBothMinersRenderTheClassSegmentThroughTheOneVenue(): void
    {
        // Agreement pin (the plan's cross-file claim): the call-sequence
        // token leg and the literal scalar-text leg render the same
        // class name byte-identically and whole.
        $php = <<<'PHP'
            <?php
            probe(Foo::BAR);
            $map = ['a' => 1, 'b' => 2, 'x' => Foo::BAR];
            PHP;
        $parser = (new ParserFactory())->createForHostVersion();
        $ast    = $parser->parse($php);
        self::assertIsArray($ast);

        $callRecords = (new CallSequenceMiner())->mineFile([['stmts' => array_values($ast)]]);
        self::assertSame([['Foo::BAR']], array_slice($callRecords[0]['args'], 0, 1),
            'the call-arg token states Foo::BAR whole (legacy rendered oo::BAR)');

        $rows = (new LiteralMiner())->mineFile(array_values($ast));
        $arrayRow = null;
        foreach ($rows as $row) {
            if ($row[0] === 'array') {
                $arrayRow = $row;
            }
        }
        self::assertNotNull($arrayRow);
        self::assertStringContainsString('"x"=>Foo::BAR', $arrayRow[2],
            'the array entry signature states Foo::BAR whole — both miners agree through the venue');
    }
}
