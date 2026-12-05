<?php
declare(strict_types=1);

namespace Phpdup\Census;

/**
 * The ONE canonical ordering of census sample locations (roster-S15,
 * fixes roster-036/roster-039): file asc under PHP's native string
 * order, then the line NUMERICALLY.
 *
 * A location is the wire's `file . ':' . int` spelling of one
 * occurrence. Comparing that string with plain string order is the
 * digit-boundary divergence the finding classes minted: 'f.php:10'
 * lexicographically precedes 'f.php:2', so a capped sample list —
 * ascending insert evicting the highest key — could keep {1,10,11,12}
 * where numeric order demands {1,2,3,9}, and the surviving first-N
 * set visibly changed as a file grew past a digit boundary.
 *
 * TOTAL-ORDER TRUTH, pinned by LocationOrderTest: the comparison is
 * total UP TO BYTE IDENTITY of the location string. Line values pass
 * the ingest doors' is_int() screens, so the serialised spelling is
 * the only spelling of a number (no leading zeros); therefore no two
 * DIFFERENT 'file:line' strings ever compare equal, and what does
 * compare equal — two members recorded at the same file and line — is
 * the same string and interchangeable by value: capped first-N sets
 * and eviction survivors cannot depend on arrival order. A third key
 * is therefore impossible to justify and deliberately absent.
 *
 * Single home per the §5c law: the three censuses that keep location
 * samples — SubtreeCensus, LiteralCensus (their 'file:line' string
 * lists) and CallSequenceCensus (occurrence arrays already shaped
 * {file,line}) — route every sample ordering through the pair
 * comparison below; no second copy of the law.
 */
final class LocationOrder
{
    /**
     * @param array{file: string, line: int} $a
     * @param array{file: string, line: int} $b
     */
    public static function compare(array $a, array $b): int
    {
        return [$a['file'], (int) $a['line']] <=> [$b['file'], (int) $b['line']];
    }

    /**
     * Compare two 'file:line' location strings numerically. The split
     * rides the LAST colon: file names may contain colons, a line
     * never does. A key without any colon degenerates to file-only
     * ordering (line 0), matching how such a key serialises.
     */
    public static function compareLocations(string $a, string $b): int
    {
        return self::compare(self::split($a), self::split($b));
    }

    /**
     * @return array{file: string, line: int}
     */
    private static function split(string $location): array
    {
        $sep = strrpos($location, ':');
        if ($sep === false) {
            return ['file' => $location, 'line' => 0];
        }
        return ['file' => substr($location, 0, $sep), 'line' => (int) substr($location, $sep + 1)];
    }
}
