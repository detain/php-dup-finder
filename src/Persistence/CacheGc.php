<?php
declare(strict_types=1);

namespace Phpdup\Persistence;

/**
 * Load-time garbage collection shared by the disk stores (once-S36,
 * php-dup-finder-once-060: nothing pruned anything, so entries grew
 * forever — 11,043 IndexStore snapshots on this repo alone at finding
 * time, orphans of renames and deletes the per-file stores could never
 * see again).
 *
 * The sweep is opportunistic, bounded, and strictly conservative:
 *
 *  - only entries whose mtime is older than {@see self::HORIZON_DAYS}
 *    are candidates. An entry's mtime doubles as its last-use stamp —
 *    save/put writes fresh bytes, and the parse-tier readers plus the
 *    IndexStore hit path touch on a HIT — so "aged" provably means
 *    "unused for a full horizon", never "in active replay";
 *  - age alone never deletes. The calling store's $prunable witness
 *    must prove the entry cannot serve another hit for THIS build:
 *    a superseded fingerprint, a source file that no longer exists,
 *    a header too broken to decode, or (for the content-addressed
 *    parse tier, whose liveness no name can decide) the dormancy
 *    itself, resolved LRU-style by the touch. Entries the current
 *    fingerprint still matches are kept, however old;
 *  - the entry the triggering read is about to consume is protected
 *    from the sweep running inside that same read — a hit can never
 *    be stolen by the gc that the hit invoked;
 *  - a refused unlink stays silent: a cache never aborts a run, the
 *    entry simply ages into a later sweep.
 *
 * Every sweep runs AFTER the directory-trust gate (isEnabled() from
 * {@see EnforcesPrivateCacheDir}) and, on the parse tier, AFTER the
 * engine-006 in-root read refusal is consulted: pruning is deletion,
 * and deletion on a directory this build refused to even READ would
 * invert the trust posture into a write side-channel on untrusted
 * trees. Ordering lives in the call sites (each store sweeps behind
 * its own gate checks); this venue only ever deletes files its
 * $prunable witness vouched dead, inside a directory the caller
 * already proved private.
 *
 * The horizon is a constant, NOT a config key this wave: phpdup.json
 * admission for a new numeric key routes through src/Cli (ConfigLoader's
 * unknown-key refusal, the NUMERIC_KEYS coercion roster, Config's typed
 * constructor) and the tests/Unit/Cli/ConfigSchemaParityTest belt pins
 * schema rows to admitted keys BOTH ways — documenting a row before the
 * door opens would fail the belt it mirrors. When src/Cli frees, the
 * key rides shell-S34's raw-into-ctor numeric door with a one-row
 * admission per leg (see reviews/exec/once-S36.impl.md; this replaces
 * the once-S64 "documented rm" disposition that pre-dated the step's
 * plan ruling — rm still works, gc just makes it rarely needed).
 */
final class CacheGc
{
    /**
     * Days an entry may sit unused before a load-time sweep may reap
     * it. Generous on purpose: weekly, daily and even monthly analysis
     * cadences keep every warm slot young via use, so the horizon only
     * ever catches entries whose corpus material went dormant for a
     * full quarter — exactly the accumulation the finding measured.
     */
    public const HORIZON_DAYS = 90;

    private function __construct()
    {
    }

    /**
     * Sweep ONE level of $dir for files matching $pattern, deleting
     * the aged ones the witness declares dead. Never recurses: the
     * sweep only ever touches files its own store's naming scheme
     * spells (subtrees like cache_dir/history/ belong to other
     * components' serials).
     *
     * @param string             $dir       cache directory, already trust-gated by the caller
     * @param string             $pattern   glob pattern, e.g. '*.idx' or '*.cache'
     * @param callable(string):bool $prunable witness: given the absolute path of an
     *                                      aged entry, return true ONLY when the
     *                                      entry can never serve another hit
     * @param string|null        $protect   absolute path the triggering read is
     *                                      about to consume — exempt from THIS sweep
     * @return int entries deleted (the bound-scenario witness counts it)
     */
    public static function sweep(string $dir, string $pattern, callable $prunable, ?string $protect = null): int
    {
        $files = glob($dir . '/' . $pattern);
        if ($files === false) {
            return 0;   // unreadable dir: nothing is provably ours, nothing is deleted
        }
        $deadline = time() - self::HORIZON_DAYS * 86400;
        $removed  = 0;
        foreach ($files as $file) {
            if ($protect !== null && $file === $protect) {
                continue;
            }
            clearstatcache(true, $file);
            if (!is_file($file)) {
                continue;   // vanished or never a file (directory shapes are not this sweep's material)
            }
            $mtime = @filemtime($file);
            if (!is_int($mtime) || $mtime > $deadline) {
                continue;   // young — nobody's business this sweep
            }
            if (!$prunable($file)) {
                continue;   // fingerprint-current: the conservative keep
            }
            if (@unlink($file) === true) {
                $removed++;
            }
        }
        return $removed;
    }
}
