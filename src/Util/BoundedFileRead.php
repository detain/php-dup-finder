<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The ONE bounded whole-file read shared by the repo-label manifest
 * doors (sh-07, php-dup-finder-shell-007).
 *
 * RepoLabels::manifestName (composer.json) and VendorMarker's
 * composer.lock leg each used to hand-roll an uncapped
 * `file_get_contents`: the finding measured a 4 GB plant absorbed
 * WHOLE (4.2 GB RSS) before either door learned the manifest carried
 * no usable label. The stat-cap before the read makes that posture
 * impossible: a manifest above {@see self::MAX_MANIFEST_BYTES} is
 * refused on its size alone — never opened, never slurped — and the
 * door rides its pre-existing honest-degrade arm with a
 * budget-naming note. One number, both doors: the helper exists so
 * the stat arm is not duplicated (a ConfigLoader::MAX_CONFIG_FILE_BYTES
 * analogue — internal ceiling, deliberately NOT CLI-exposed: a real
 * composer manifest sits far under 2 MiB, and these doors read
 * manifests for a label, not for truth).
 *
 * The refused legs stay distinguishable because the doors' note
 * grammar is per-cause: LEG_STAT and LEG_READ are the historical
 * "unreadable" outcome (a permission gate, or the race that loses the
 * file between the door's is_file() and the read — degrading exactly
 * as the pre-cap code degraded), while LEG_BUDGET is the honest
 * refusal of a file that is perfectly visible and far too large to
 * absorb. A file that grows between the stat and the stream is still
 * bounded: the read itself carries a MAX+1 ceiling probe (the
 * ConfigLoader bounded-read shape) and re-refuses as LEG_BUDGET.
 */
final class BoundedFileRead
{
    /**
     * Shared internal ceiling for the two manifest doors: 2 MiB, one
     * order above any composer manifest ever shipped, two orders
     * below anything worth absorbing. Both doors' notes name this
     * exact constant (pinned by RepoLabelsTest/VendorMarkerTest belts
     * plus BoundedFileReadTest's boundary arms).
     */
    public const MAX_MANIFEST_BYTES = 2 * 1024 * 1024;

    /**
     * Read one manifest whole, but only while its size fits the budget.
     *
     * Never throws and never aborts a run: the caller owns the
     * degradation grammar, this seam only decides what was learned
     * about the bytes (see {@see BoundedReadResult}).
     */
    public static function readManifest(string $path): BoundedReadResult
    {
        $size = @filesize($path);
        if ($size === false) {
            return new BoundedReadResult(BoundedReadResult::LEG_STAT);
        }
        if ($size > self::MAX_MANIFEST_BYTES) {
            return new BoundedReadResult(BoundedReadResult::LEG_BUDGET);
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return new BoundedReadResult(BoundedReadResult::LEG_READ);
        }
        // Belt after the gate: the stat admitted the file, the stream
        // still reads AT MOST cap+1 bytes, so even a plant that grows
        // between the two syscalls is refused whole — never absorbed.
        $raw = @stream_get_contents($handle, self::MAX_MANIFEST_BYTES + 1);
        fclose($handle);
        if ($raw === false) {
            return new BoundedReadResult(BoundedReadResult::LEG_READ);
        }
        if (strlen($raw) > self::MAX_MANIFEST_BYTES) {
            return new BoundedReadResult(BoundedReadResult::LEG_BUDGET);
        }
        return new BoundedReadResult('', $raw);
    }
}
