<?php
declare(strict_types=1);

namespace Phpdup\Pipeline;

use Phpdup\Cli\Config;
use Phpdup\Parsing\AstCache;
use Phpdup\Util\PathCanonical;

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
     *
     * sh-18 (shell-018): the in-root clause fails CLOSED when the process
     * cwd is undecidable — an unresolvable cwd is booked AS in-root rather
     * than guessed "external", so the refusal fires and the run stays cold
     * but honest. The opt-in folds AHEAD of the predicate, so the operator
     * recovery door (--trust-in-root-cache) is untouched by the cure. The
     * $cwdProvider seam exists for pins only (the E-34 $jobDeathProbe
     * discipline: it overrides the getcwd() READ, nothing else); every
     * production call site omits it and rides the live host.
     */
    public static function refuseInRootCacheReads(Config $config, bool $useCache, bool $trusted, ?callable $cwdProvider = null): bool
    {
        $refuse = $useCache
            && $config->cacheDir !== ''
            && !$trusted
            && self::residesInScanRoot($config->cacheDir, $config->paths, windowsSemantics: null, cwdProvider: $cwdProvider);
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
     * E-09 (once-023): the prefix test compares through a PLATFORM-GATED
     * key, not raw bytes. The old byte-compare was right on POSIX and
     * wrong on Windows, where one directory admits many spellings
     * (`C:\proj\.phpdup-cache` vs the scan-root's `c:\PROJ` prefix form):
     * spelling drift there flips the gate AWAY from its refusal — a cache
     * planted inside the scanned tree poses as external and its decoy
     * blobs are served. The cure is {@see \Phpdup\Util\PathCanonical::fold}
     * (separator + ASCII-case folding) on the Windows arm ONLY, because
     * on POSIX case and backslash are ordinary bytes: `/PROJ` and `/proj`
     * are two distinct directories, and folding there would refuse an
     * honest out-of-root cache over a spelling that means difference —
     * the other half of the drift bug, and barred by the once-S40
     * case-sensitivity matching law. Monotonicity note for reviewers:
     * every equality the old byte-compare struck still holds on the
     * folded arm (folding is a function applied to both sides), so the
     * fold NEVER admits a dir the old gate refused; on POSIX the arm is
     * not even applied — verdicts are byte-identical by construction.
     *
     * @param list<string> $paths
     * @param bool|null    $windowsSemantics E-09 platform seam: true folds
     *                    Windows spellings, false keeps POSIX bytes, null
     *                    (every production call) asks the running host.
     *                    Tests pin both arms on Linux without a Windows
     *                    box (Rule-5 caveat: string-level proof only).
     * @param (callable(): (string|false))|null $cwdProvider sh-18 test
     *                    seam (E-34 $jobDeathProbe discipline): overrides
     *                    the getcwd() READ ONLY, so pins can force the
     *                    undecidable-cwd posture on any host. Production
     *                    never installs it; geometry and the E-09 fold
     *                    legs stay unseamed.
     */
    public static function residesInScanRoot(string $cacheDir, array $paths, ?bool $windowsSemantics = null, ?callable $cwdProvider = null): bool
    {
        $cwd = $cwdProvider !== null ? $cwdProvider() : getcwd();
        if ($cwd === false) {
            // sh-18 (shell-018, closes the shell-PHP-011/SHELL-SEC-004
            // leg): the cwd is undecidable, so a relative cacheDir
            // resolves nowhere — and the OLD `return false` booked that
            // ignorance as "outside every scan root", letting a planted
            // in-root decoy cache ride the ambient no-refusal. The
            // contract now FAILS CLOSED: an undecidable decision is
            // treated as in-root, the gate refuses the cache reads, the
            // run re-parses real source (cold, correct), and the
            // recovery door stays exactly where the fold puts it —
            // --trust-in-root-cache admits without passing this gate.
            return true;
        }
        $windows = $windowsSemantics ?? self::hostHasWindowsSemantics();
        $cacheKey = self::comparisonKey(self::toAbsolutePath($cacheDir, $cwd, $windows), $windows);
        foreach ($paths as $root) {
            if ($root === '') {
                continue;
            }
            $rootKey = self::comparisonKey(self::toAbsolutePath($root, $cwd, $windows), $windows);
            $prefix = rtrim($rootKey, '/') . '/';
            if ($cacheKey === $rootKey || str_starts_with($cacheKey, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The running host's path-semantics truth (E-09 seam). Windows always
     * reports DIRECTORY_SEPARATOR '\\'; every other family keeps POSIX
     * bytes here — macOS case-insensitive volumes fall to the explicit
     * opt-in the step names, not to a silent fold that would rewrite
     * POSIX verdicts (the once-S40 law governs until a ruling widens it).
     */
    private static function hostHasWindowsSemantics(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    /**
     * Comparison key of the E-09 fold: Windows spellings reduce through
     * PathCanonical::fold (backslash→slash + ASCII case, the class-wide
     * once-044 boundary law); POSIX sides are compared as the bytes they
     * resolved to, so a literal backslash in a Linux filename stays one
     * segment and a case difference stays a different directory.
     */
    private static function comparisonKey(string $absolute, bool $windows): string
    {
        return $windows ? PathCanonical::fold($absolute) : $absolute;
    }

    /**
     * Resolve $path against $cwd to a trailing-slash-free absolute path,
     * preferring realpath (existing paths, symlinks collapsed) and falling
     * back to a pure lexical walk that only strips `.` / `..` / empty
     * segments — never touching the filesystem for a not-yet-created dir.
     *
     * @param bool|null $windowsSemantics E-09 seam, see lexicalJoin().
     */
    public static function toAbsolutePath(string $path, string $cwd, ?bool $windowsSemantics = null): string
    {
        $real = @realpath($path);
        if ($real !== false) {
            return $real;
        }
        return self::lexicalJoin($path, $cwd, $windowsSemantics);
    }

    /**
     * Lexical half of {@see self::toAbsolutePath()}: join $path on $cwd and
     * strip `.` / `..` / empty segments without touching the filesystem.
     *
     * E-09 (once-023, drive-letter leg): the old arm recognised only a
     * leading '/' as absolute, so a cold Windows root — `C:\proj\new` or
     * `\\server\share\cache` — was joined ONTO the cwd and could never
     * prefix-match its own root. The Windows arm now recognises volume and
     * UNC roots with the grammar of {@see \Phpdup\Util\UserPath}'s
     * recogniser (the eng-17-era isAbsolute scheme law): leading slash or
     * backslash, or the drive pattern copied byte-for-byte and pinned
     * against drift by CacheTrustGateTest. The scheme clause of that
     * grammar is deliberately NOT imported here — a wrapper URI is feed-I/O
     * territory (UserPath's own contract), and Command re-anchors phar
     * answers before this walk ever sees them. The POSIX arm keeps the
     * historical check untouched: a leading backslash is an ordinary byte
     * there, and the verdicts must stay byte-identical.
     *
     * Normalised output shape (Windows arm): drive roots return
     * `C:/body`, UNC roots keep their doubled authority prefix
     * `//server/share/body` so a relative `server/share/...` spelling
     * joined under the cwd can never collapse onto the UNC identity.
     */
    public static function lexicalJoin(string $path, string $cwd, ?bool $windowsSemantics = null): string
    {
        $windows = $windowsSemantics ?? self::hostHasWindowsSemantics();

        $absolute = $path !== '' && $path[0] === '/' ? $path : $cwd . '/' . $path;
        $drive = '';
        if ($windows) {
            $candidate = PathCanonical::separators($path);
            // UserPath::isAbsolute's drive clause — grammar stays in step
            // with the recogniser (the belt test greps both literals).
            $driveLed = preg_match('#^[A-Za-z]:[/\\\\]#', $candidate) === 1;
            $absolute = $candidate !== '' && ($candidate[0] === '/' || $driveLed)
                ? $candidate
                : PathCanonical::separators($cwd) . '/' . $candidate;
        }

        $unc = $windows && str_starts_with($absolute, '//');
        $rest = $absolute;
        if ($windows && preg_match('#^([A-Za-z]:)(.*)$#s', $absolute, $volume) === 1) {
            $drive = $volume[1];
            $rest = $volume[2];
        }

        $segments = [];
        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        if ($drive !== '') {
            return $drive . '/' . implode('/', $segments);
        }
        return $unc ? '//' . implode('/', $segments) : '/' . implode('/', $segments);
    }
}
