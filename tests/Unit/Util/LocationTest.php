<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\Location;

/**
 * output-023 venue promotion: the 'file:line' decode PlacementAdvisor
 * and EvidencePackBuilder each forked privately (strrpos + two subs+
 * (int) cast). Producers (SubtreeCensus/LiteralCensus/CallSequenceCensus)
 * mint only `$file . ':' . $line`, so every real location decodes
 * byte-identically to both forks; malformed shapes now REJECT instead of
 * pretending a coerced 0/4 was a line number.
 */
final class LocationTest extends TestCase
{
    /** @return array<string,array{string,string,int}> */
    public static function decodeProvider(): array
    {
        return [
            'plain census shape'   => ['src/A.php:12', 'src/A.php', 12],
            'line one'             => ['a.php:1', 'a.php', 1],
            'drive-letter path'    => ['C:\\proj\\src\\A.php:7', 'C:\proj\src\A.php', 7],
            'colon inside name'    => ['odd:name.php:3', 'odd:name.php', 3],
            'zero line decodes'    => ['a.php:0', 'a.php', 0],
            'empty file half'      => [':9', '', 9],
            'big line'             => ['a.php:987654', 'a.php', 987654],
        ];
    }

    /** @dataProvider decodeProvider */
    public function testDecodesWellFormedLocations(string $input, string $file, int $line): void
    {
        self::assertSame([$file, $line], Location::parse($input));
    }

    /** @return array<string,array{string}> */
    public static function malformedProvider(): array
    {
        return [
            'no separator'      => ['just-a-file.php'],
            'empty string'      => [''],
            'trailing separator' => ['a.php:'],
            'letters as line'   => ['a.php:abc'],
            'partial digits'    => ['a.php:4abc'],
            'negative line'     => ['a.php:-3'],
            'float line'        => ['a.php:3.5'],
            'whitespace line'   => ['a.php: 4'],
        ];
    }

    /** @dataProvider malformedProvider */
    public function testRejectsMalformedLocations(string $input): void
    {
        self::assertNull(Location::parse($input));
    }

    public function testSplitUsesTheRightmostColon(): void
    {
        // The last colon wins: everything before it is the path half, the
        // rightmost run is the line half (both forks used strrpos; a
        // strpos fork would mangle every Windows-drive location).
        self::assertSame(['a:b:c.php', 5], Location::parse('a:b:c.php:5'));
    }
}
