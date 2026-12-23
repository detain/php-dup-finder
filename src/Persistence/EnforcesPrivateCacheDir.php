<?php
declare(strict_types=1);

namespace Phpdup\Persistence;

/**
 * The cache-dir trust guard, spelled once for ALL FOUR disk stores
 * (once-S34, php-dup-finder-once-058): IndexStore, ClusterCache,
 * AstCache, TokenCache.
 *
 * Same threat = same posture. A group- or world-writable cache root
 * lets any co-writer plant snapshot files the stores would otherwise
 * believe — forged blocks, forged clusters, forged AST and token
 * streams — because the header and key gates prove FORMAT, never
 * AUTHORSHIP; a poisoned replay then flows straight into scoring and
 * reporting. A symlinked root is worse still: the store would chmod
 * and write THROUGH a link it never created, silently touching
 * whatever target a stranger pointed it at.
 *
 * The guard was born in IndexStore (shell-S39), was mirrored verbatim
 * into ClusterCache (once-S64), and is hoisted here as AstCache and
 * TokenCache adopt it — one doctrine, one body, every persistence
 * surface:
 *
 *  - symlink         → refuse (never chmod or cache through a link we
 *                      did not create — ServeCommand's is_link
 *                      precedent);
 *  - missing         → mkdir(0700) + chmod(0700) so the mode is
 *                      absolute even under a hostile umask, then
 *                      verify the fresh dir really is 0700;
 *  - pre-existing    → adopt as-is when already private to us;
 *                      otherwise strip group/other WRITE (reads are
 *                      posture the operator chose — write is the
 *                      forgery vector), re-verify, and switch the
 *                      store off on any residual doubt.
 *
 * "Switch off" is never an error: a private dir is a condition of
 * caching, never of running. {@see self::isEnabled()} carries the
 * verdict into every load/save/get/put gate, so a poisoned-by-
 * construction tree is neither read from nor written to — the run
 * behaves exactly as it does with --no-cache, it simply never replays
 * (or places) bytes a stranger could have planted.
 *
 * Platform law (E-09, once-088): the mode half of this guard speaks
 * POSIX. On Windows there are no mode bits to enforce — fileperms()
 * mirrors the owner bits onto group/other and chmod() only flips the
 * read-only attribute yet reports success, so every witness below is a
 * fiction and no verification could tell. The honest posture is the
 * trait's own doctrine applied to the platform itself: doubt switches
 * the store OFF, so {@see self::modeBitsArePlatformTruth()} decides
 * before any filesystem touch — on a mode-blind platform the guard
 * mints nothing, chmods nothing, pretends nothing, and leaves
 * privateDirOk false. The symlink leg still runs first there: PHP
 * does observe link-ness on Windows, and refusing is never widening.
 *
 * Consumers declare their own `private readonly string $cacheDir`,
 * use this trait, and call {@see self::enforcePrivateCacheDir()} from
 * the constructor when the dir is non-empty. The posture is pinned
 * once, parameterized over all four stores, by tests/Unit/
 * Persistence/CacheDirTrustTest.php.
 */
trait EnforcesPrivateCacheDir
{
    /**
     * Verdict of the enforcement the constructor runs: false when the
     * cache dir exists (or was created) but cannot be made
     * non-forgeable — a symlinked path, an unfixable mode.
     */
    private bool $privateDirOk = true;

    public function isEnabled(): bool
    {
        return $this->cacheDir !== '' && is_dir($this->cacheDir) && $this->privateDirOk;
    }

    /**
     * The dir-trust enforcement, spelled once (ServeCommand's results-
     * dir doctrine at the persistence surface): symlink refuse, fresh
     * dir absolute 0700, pre-existing dir stripped of foreign write or
     * refused. See the trait header for the full posture; every branch
     * ends in a verdict {@see self::$privateDirOk} carries, never in
     * an exception — doubt degrades to cache misses, not to a failed
     * run.
     */
    private function enforcePrivateCacheDir(): void
    {
        $dir = $this->cacheDir;

        if (is_link($dir)) {
            $this->privateDirOk = false;
            return;
        }

        if (!self::modeBitsArePlatformTruth()) {
            // E-09 honest Windows posture (once-088): the platform does
            // not store POSIX bits, so nothing below could observe (or
            // establish) privacy here — and an @chmod that "succeeds"
            // while only touching the read-only attribute is exactly the
            // faked pass the law forbids. Fail closed WITHOUT touching
            // the tree: no mint, no mode play, cache off, run on.
            $this->privateDirOk = false;
            return;
        }

        if (!is_dir($dir)) {
            $created = @mkdir($dir, 0o700, true);
            if (!$created || !is_dir($dir)) {
                return; // no dir at all — isEnabled()'s is_dir() gate owns that miss
            }
            // mkdir's mode argument is a REQUEST the process umask
            // masks; chmod makes the 0700 intent absolute — then
            // verify, and treat any doubt as "not ours to trust".
            @chmod($dir, 0o700);
            clearstatcache(true, $dir);
            $mode = @fileperms($dir);
            $this->privateDirOk = is_int($mode) && ($mode & 0o777) === 0o700;
            return;
        }

        clearstatcache(true, $dir);
        $mode = @fileperms($dir);
        if (!is_int($mode) || ($mode & 0o022) === 0) {
            // Already not forgeable; unobservable stats keep the
            // pre-existing adopt semantics (isEnabled()'s is_dir gate
            // owns the vanished-path case).
            return;
        }
        @chmod($dir, $mode & ~0o022 & 0o7777);
        clearstatcache(true, $dir);
        $after = @fileperms($dir);
        $this->privateDirOk = is_int($after) && ($after & 0o022) === 0;
    }

    /**
     * E-09 platform seam: do POSIX mode bits exist as a forgeability
     * witness on the running host? PHP on Windows always reports
     * DIRECTORY_SEPARATOR '\\'; every other family keeps its bytes.
     * {@see tests/Unit/Persistence/CacheDirTrustTest.php} pins the
     * mode-blind arm through a trait-composed double that overrides
     * this method — the Windows verdict is provable on Linux without
     * faking chmod, and the production stores keep the host truth.
     */
    private static function modeBitsArePlatformTruth(): bool
    {
        return DIRECTORY_SEPARATOR === '/';
    }
}
