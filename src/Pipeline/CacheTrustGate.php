<?php
declare(strict_types=1);

namespace Phpdup\Pipeline;

use Phpdup\Cli\Config;
use Phpdup\Parsing\AstCache;

/**
 * engine-006 read-path trust gate — the ONE decision venue (shell-S47).
 *
 * The default cache_dir is the relative `.phpdup-cache`, so a normal run
 * stores blobs INSIDE the scanned tree. Cloning an untrusted repo and
 * pointing any dispatcher at it would then serve the repo author's
 * committed decoy blob as if it were freshly parsed code — a planted
 * cache can fabricate a duplicate that no real source contains. The
 * refusal itself lives in {@see AstCache::refuseInRootCacheReads()} (the
 * process-wide flag every disk-bound cache read consults); the DECISION
 * — does this run's cache dir reside inside one of its own scan roots? —
 * lived in Command::admitAnalysis() alone, which armed analyze/TUI/watch/
 * audit but left `serve` unarmed: an HTTP-driven scan of an untrusted
 * tree read poisoned blobs on the ambient false.
 *
 * shell-S47 (SEC-RT-05) moves the decision here so every dispatcher —
 * the CLI door, the sync `serve` leg, and the async worker's per-frame
 * leg — derives the same verdict from the same data. The helper writes
 * the flag UNCONDITIONALLY in both directions on every call: each run's
 * arm is DERIVED from its own Config, never inherited as ambient state
 * from whatever the previous request decided.
 *
 * Fork posture: every production call site arms BEFORE constructing the
 * pipeline, and the only pcntl_fork() sites in the tree live inside stage
 * iteration ({@see Pipeline::run()} pumps them), so a true-fork worker is
 * always conceived after the decision is written and inherits it free.
 *
 * once-061 single-venue law: the predicates below moved VERBATIM out of
 * Command.php (shell-S25/S28 era bodies); the CLI keeps thin delegators
 * for its reflection-pinned door, and nothing re-derives this logic a
 * second time anywhere in the tree.
 */
final class CacheTrustGate
{
    /**
     * Compute the engine-006 refusal for one run and ARM the process-wide
     * read gate with it — in both directions, so the returned decision is
     * always the flag's current state (no ambient carry-over).
     *
     * `$useCache` is the caller's "this run rides the disk cache" bit
     * (`--cache`/`--serve-cache` posture); the helper folds in the
     * cache-dir-configured clause, since a run with no cacheDir set reads
     * nothing to refuse. `$trusted` is the operator opt-in
     * (`--trust-in-root-cache`), which only the CLI channel can ever
     * carry — remote payloads have no trust door (per-directory admission
     * refuses both keys). The refusal fires only when all say so: a run
     * with the cache off needs no gate, a trusted run opts out, and a
     * cache OUTSIDE every scan root is the operator's own store — trusted
     * by construction, exactly as analyze has always treated it.
     */
    public static function refuseInRootCacheReads(Config $config, bool $useCache, bool $trusted): bool
    {
        $refuse = $useCache
            && $config->cacheDir !== ''
            && !$trusted
            && self::residesInScanRoot($config->cacheDir, $config->paths);
        AstCache::refuseInRootCacheReads($refuse);

        return $refuse;
    }

    /**
     * True when $cacheDir resolves to a location inside (or equal to) any of
     * the scan roots in $paths. Both sides are reduced to a lexical absolute
     * path — realpath() when the target exists so symlinks collapse, and a
     * segment walk when it does not (a cold cache dir is created later, by
     * the AstCache constructor inside the workers) — before the prefix test.
     *
     * @param list<string> $paths
     */
    public static function residesInScanRoot(string $cacheDir, array $paths): bool
    {
        $cwd = getcwd();
        if ($cwd === false) {
            return false; // cannot resolve the relative default; fail open (no refusal)
        }
        $cacheAbs = self::toAbsolutePath($cacheDir, $cwd);
        foreach ($paths as $root) {
            if ($root === '') {
                continue;
            }
            $rootAbs = self::toAbsolutePath($root, $cwd);
            $prefix = $rootAbs === '/' ? '/' : $rootAbs . '/';
            if ($cacheAbs === $rootAbs || str_starts_with($cacheAbs, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve $path against $cwd to a trailing-slash-free absolute path,
     * preferring realpath (existing paths, symlinks collapsed) and falling
     * back to a pure lexical walk that only strips `.` / `..` / empty
     * segments — never touching the filesystem for a not-yet-created dir.
     */
    public static function toAbsolutePath(string $path, string $cwd): string
    {
        $real = @realpath($path);
        if ($real !== false) {
            return $real;
        }
        return self::lexicalJoin($path, $cwd);
    }

    /**
     * Lexical half of {@see self::toAbsolutePath()}: join $path on $cwd and
     * strip `.` / `..` / empty segments without touching the filesystem.
     */
    public static function lexicalJoin(string $path, string $cwd): string
    {
        $absolute = $path !== '' && $path[0] === '/' ? $path : $cwd . '/' . $path;
        $segments = [];
        foreach (explode('/', $absolute) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        return '/' . implode('/', $segments);
    }
}
