<?php
declare(strict_types=1);

namespace Phpdup\Census;

/**
 * The ONE name-shortening venue of the census families (roster-S02,
 * fixes roster-002): as-written class names feed census keys, samples
 * and helper joins, and the historic per-file `substr($class, (int)
 * strrpos($class, '\') + 1)` leg was off-by-one for an UNNAMESPACED
 * class — `strrpos` returns false, the cast made it 0, `+ 1` cut the
 * FIRST character: 'Foo::BAR' rendered 'oo::BAR', and one-letter
 * classes collapsed entirely ('A::X' and 'B::X' both became '::X',
 * folding distinct constants into one census bucket).
 *
 * The false-safe `=== false ? full : substr(+1)` idiom already lived in
 * CallSequenceCensus and HelperAdoption; this helper is that grammar,
 * single-sourced. Every census site that shortens a qualified NAME at
 * a backslash calls here — a third bespoke spelling is the drift this
 * venue exists to prevent (the two `::`-tail readers and the
 * 'file:line' colon readers of sitesForMethod/HelperAdoption are
 * different grammars with their own false-safety and stay in place).
 */
final class CensusNames
{
    /**
     * The segment after the LAST backslash, or the full string when the
     * name carries no namespace separator at all ('Foo' → 'Foo',
     * 'App\Util' → 'Util', '\App\Util' → 'Util').
     */
    public static function shortName(string $class): string
    {
        $pos = strrpos($class, '\\');
        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
