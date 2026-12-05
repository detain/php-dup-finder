<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * Decoder for the canonical 'file:line' location strings the census
 * mints (php-dup-finder-output-023).
 *
 * SubtreeCensus, LiteralCensus and CallSequenceCensus build every
 * location as `$file . ':' . $line`, and PlacementAdvisor and
 * EvidencePackBuilder each carried a private fork decoding it — two
 * `strrpos(':')` + `substr` pairs worded differently but doing the same
 * join. This is the promotion venue for that decode.
 *
 * The LAST colon splits, so paths carrying colons (a Windows drive
 * prefix, an odd-but-legal name) still decode: the longest rightmost
 * '-line' suffix is the coordinates half, everything left of it the
 * path half. A location with no separator is rejected, and so is one
 * whose line half is not pure digits — the two forks silently coerced
 * such garbage via `(int)` (never a match for a real range, since
 * range starts are >= 1, but a 0 or 4 "line" that pretended to decode).
 * Rejecting is a strict superset of the old observable outcomes on
 * well-formed census input: producers only ever emit digits, so every
 * real location decodes byte-identically to both forks.
 */
final class Location
{
    /**
     * Split a canonical 'file:line' location into [file, line].
     *
     * @return array{0:string,1:int}|null null when the string is not a
     *         well-formed location (no ':' separator, or a non-numeric /
     *         empty line half)
     */
    public static function parse(string $location): ?array
    {
        $sep = strrpos($location, ':');
        if ($sep === false) {
            return null;
        }
        $line = substr($location, $sep + 1);
        if ($line === '' || ctype_digit($line) === false) {
            return null;
        }

        return [substr($location, 0, $sep), (int) $line];
    }
}
