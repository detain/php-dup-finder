<?php

declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The one boundary that turns a user-typed relative path into a
 * process-filesystem absolute one, taken at the moment the value is
 * MATERIALIZED (never scattered across stat call sites).
 *
 * Why this exists (once-S189 C1): a phar-executing process runs with the
 * REAL working directory, yet the wrapper's stat of a BARE relative name can
 * miss the existing cwd entry — observed on the shipped artifact:
 * `is_dir('.phpdup-cache')` false while the directory sits in the cwd,
 * `mkdir()` then EEXISTs (the creation itself lands in the cwd), and
 * `-c phpdup.json` reports "Config file not found" with the file present.
 * Absolutizing against {@see \getcwd()} — which IS the true cwd inside a
 * phar — gives every downstream consumer one value that no resolution layer
 * can reinterpret, in phar or plain-PHP context alike.
 *
 * Contract (deliberately small, one grammar for all sites):
 *  - the empty string passes through byte-identical — it is the DISABLED
 *    sentinel (cache off), not a relative path, and no join may revive it;
 *  - an already-absolute value (POSIX leading `/`, Windows drive or UNC, or
 *    a stream wrapper URI like `phar://`/`file://`) passes through
 *    byte-identical, so non-phar semantics are preserved exactly;
 *  - a relative value is joined to `getcwd()`; the raw spelling is what the
 *    CALLER keeps for refusal and echo surfaces (once-S09 rule: the sink
 *    prints what the user typed), so this helper only ever feeds stat/open;
 *  - if the cwd has been unlinked (`getcwd() === false`) the raw value is
 *    returned unchanged — the old behavior, since no absolutization is
 *    well-defined without a cwd.
 *
 * Domain separation: this is the FEED-I/O seam. Payload-facing path
 * identity (finding ids, baselines, goldens) is the OPPOSITE direction of
 * travel — machine bytes are STRIPPED there by
 * {@see \Phpdup\Util\PathCanonical}; nothing here may ever flow into that
 * canonicalization, and scan paths are deliberately not routed through
 * this helper (FileScanner binds roots empirically fine; scan output must
 * stay scan-relative).
 */
final class UserPath
{
    private function __construct()
    {
    }

    public static function toAbsolute(string $raw): string
    {
        if ($raw === '' || self::isAbsolute($raw)) {
            return $raw;
        }

        $cwd = \getcwd();
        if ($cwd === false) {
            return $raw;
        }

        return \rtrim($cwd, '/\\') . '/' . $raw;
    }

    private static function isAbsolute(string $raw): bool
    {
        if ($raw[0] === '/' || $raw[0] === '\\') {
            return true;
        }
        if (\preg_match('#^[A-Za-z]:[/\\\\]#', $raw) === 1) {
            return true;
        }

        return \str_contains($raw, '://');
    }
}
