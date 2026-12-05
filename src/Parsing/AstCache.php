<?php
declare(strict_types=1);

namespace Phpdup\Parsing;

use Composer\InstalledVersions;
use PhpParser\Node;
use Phpdup\Persistence\CacheGc;
use Phpdup\Persistence\EnforcesPrivateCacheDir;
use Phpdup\Persistence\SerializedClassAllowList;

/**
 * Disk-backed AST cache keyed by file content hash + parser version.
 *
 * Uses serialize/unserialize on PhpParser nodes — they're plain PHP
 * objects with no closures so this round-trips fine.
 *
 * Every cache key binds the environment that produced the blob
 * (engine-016): the storage-format constant below, the installed
 * nikic/php-parser package version read from Composer\InstalledVersions,
 * the host PHP major (the parser is createForHostVersion()-built, so
 * trees parsed under two PHP majors are not interchangeable), and the
 * file's content hash. A parser or PHP bump therefore invalidates every
 * old key automatically — the docblock promise this class used to make
 * with a hand-bumped literal is now the actual mechanism. The key
 * derivation is duplicated in {@see TokenCache} by necessity (no shared
 * file inside engine-S24's locks); TokenCacheTest pins the two markers
 * byte-equal so they cannot drift silently.
 *
 * Blob storage and integrity live in {@see CacheBlob}, shared with
 * {@see TokenCache}: writes are length-framed so truncated or
 * appended-to files fail closed as a miss, and decodes are screened
 * recursively — any unexpected class, top-level or hidden in a nested
 * slot, yields a miss, never a poisoned AST and never a fatal.
 *
 * The write side refuses deeply nested user code (engine-004): past a
 * few thousand node levels `serialize()` can exhaust the engine stack
 * and abort the whole run, so oversized ASTs are simply not cached —
 * with a belt-and-braces catch in case serialization fails anyway.
 *
 * Fresh cache dirs are 0700 and blobs are 0600 (engine-020): cached
 * ASTs embed every string literal of the scanned sources, so a
 * group-readable cache leaks secrets and enables poisoning on shared
 * runners. Shared caches across trust boundaries are unsupported.
 * Since once-S34 (php-dup-finder-once-058) the whole dir-trust posture
 * is the shared {@see EnforcesPrivateCacheDir} trait — symlinked roots
 * and group-writable roots are refused exactly like the framed stores,
 * and a refused root means cache-off, never a failed run.
 *
 * Because the default `cache_dir` is the relative `.phpdup-cache`, the
 * blob store normally lands INSIDE the scanned tree — so cloning an
 * untrusted repository and running `analyze .` would otherwise serve a
 * planted decoy blob as real code (engine-006). {@see refuseInRootCacheReads()}
 * is the read-path trust gate Command arms for that case: when set, every
 * get() is a cold miss and the source is genuinely re-parsed, while
 * `--trust-in-root-cache` opts back in to the fast-but-trusting reads.
 *
 * **Garbage collection (once-S36, php-dup-finder-once-060):** the first
 * get() of a cache instance sweeps aged blobs once, behind BOTH trust
 * gates (isEnabled() dir-trust first, then the engine-006 in-root
 * refusal — pruning a tree this build refuses to READ would turn the
 * gc into a write side-channel on untrusted material). Blobs are
 * content-addressed, so no name can prove its content still lives in
 * some file: the liveness witness here is USE. A HIT touches the blob
 * (writes are born fresh), which is exactly what the shared
 * {@see CacheGc} horizon (90 days of dormancy) can decide; the entry
 * the triggering read is about to consume is protected from its own
 * sweep, so a scheduled hit is never stolen. Aged this-generation
 * names (`parser-vN_*`) all prune — the old content of an edited file
 * is the growth the finding counted, and it has been unused for a full
 * horizon; a false prune costs one re-parse and put() rewrites the
 * slot fresh, never a wrong result. Foreign-shaped names in the dir
 * are not this store's material and are never touched. The sweep is
 * this class's `*.cache` files one directory level deep only; steady
 * state is bounded: survivors are the blobs used or written inside the
 * horizon, so corpus churn can no longer pile up old-content orphans
 * forever (the finding's 11,043-entry accumulation on this repo is the
 * IndexStore share; these content-addressed blobs are the same growth
 * without a path to evict it).
 */
final class AstCache
{
    use EnforcesPrivateCacheDir;

    /**
     * Blob storage-format id (the length-framing + recursive-screening
     * generation), NOT a parser-version claim: since engine-S24 every
     * key embeds the live package version and PHP major, so parser
     * releases invalidate by themselves and this literal moves only
     * when the on-disk format changes — stale-format files can never
     * satisfy a new key, and fail closed even on a name collision.
     * Keep this one line trivially mergeable — engine-S25 reads the
     * final key derivation for its trust gate next.
     */
    private const VERSION = 'parser-v6';

    /** Composer package whose installed version keys cache invalidation. */
    private const PARSER_PACKAGE = 'nikic/php-parser';

    /** Entries kept in the process-wide path→sha1 memo before a reset. */
    private const MEMO_CAP = 50_000;

    /**
     * Process-wide path→content-sha memo (engine-050): a cold get+put
     * reads each file once, not twice, and warm calls never re-read it.
     *
     * @var array<string, array{0:int, 1:int, 2:int, 3:string}> path => [mtime, size, inode, sha1]
     */
    private static array $shaMemo = [];

    /** Real sha1_file() passes made this process — the engine-050 memo witness. */
    private static int $hashCount = 0;

    /**
     * engine-006 read-path trust gate. When true, every AstCache::get()
     * returns null regardless of what is on disk — the decoy blob is never
     * read or served and the source tree is fully re-parsed. Command.php
     * arms this once before pipeline dispatch when the cache resolves
     * inside a scan root and `--trust-in-root-cache` was not passed;
     * because WorkerPool uses pcntl_fork (true-fork), children inherit
     * the armed value automatically. Default false: every existing call
     * path is byte-identical to before this gate existed.
     */
    private static bool $refuseInRootCacheReads = false;

    /**
     * once-S36: the load-time sweep runs at most once per cache
     * instance — in the fork pool that is once per worker process
     * (workers construct their own caches post-fork; the single stat
     * pass amortizes across the whole worker stream).
     */
    private bool $gcSwept = false;

    /**
     * @param string      $cacheDir               disk cache directory ('' disables the cache)
     * @param string|null $parserVersionOverride  pins the parser marker inside cache keys
     *                                            (the two-marker identity unit, engine-S24);
     *                                            production leaves it null and gets the
     *                                            InstalledVersions-derived marker
     */
    public function __construct(
        private readonly string $cacheDir,
        private readonly ?string $parserVersionOverride = null,
    ) {
        if ($this->cacheDir !== '') {
            $this->enforcePrivateCacheDir();
        }
    }

    /**
     * @return list<Node\Stmt>|null
     */
    public function get(string $path): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }
        if (self::$refuseInRootCacheReads) {
            // engine-006 trust gate: the cache resolved inside an untrusted
            // scan root and no --trust-in-root-cache opt-in was given. Refuse
            // the read BEFORE hashing or touching the blob, so a committed
            // decoy can never surface — the caller re-parses real source.
            // once-S36: this gate also bounds the gc — an in-root cache on an
            // untrusted tree is never pruned, because deletion would be a
            // write side-channel into exactly the material the gate refuses.
            return null;
        }
        $key = $this->keyFor($path);
        if ($key === null) {
            return null;
        }
        $file = $this->cacheDir . '/' . $key . '.cache';

        // once-S36 (php-dup-finder-once-060): opportunistic sweep, once per
        // instance, behind both trust gates above; this read's own blob is
        // protected so the hit that triggered the gc can never be stolen.
        $this->sweepOnce($file);

        $payload = CacheBlob::read($file);
        if ($payload === null) {
            return null;
        }
        $decoded = CacheBlob::decode($payload, SerializedClassAllowList::parserClasses(), Node\Stmt::class);
        if ($decoded !== null) {
            // once-S36: touch-on-hit — the LRU witness the horizon reads.
            @touch($file);
        }
        return $decoded;
    }

    /**
     * @param list<Node\Stmt> $stmts
     */
    public function put(string $path, array $stmts): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $key = $this->keyFor($path);
        if ($key === null) {
            return;
        }
        if (CacheBlob::exceedsDepth($stmts)) {
            return; // hostile shape: leave it uncached, the pipeline survives without it
        }
        try {
            $payload = serialize($stmts);
        } catch (\Throwable) {
            return; // "not cached" is always a safe outcome
        }
        CacheBlob::write($this->cacheDir . '/' . $key . '.cache', $payload);
    }

    /** @internal test witness for the engine-050 memo: hash passes actually run */
    public static function hashCount(): int
    {
        return self::$hashCount;
    }

    /**
     * Arm or disarm the engine-006 read-path trust gate for the whole
     * process. Pass `true` to force every disk-cache read to miss (the
     * safe posture when the cache directory lives inside an untrusted
     * scan root); pass `false` to restore normal cache reads (the
     * `--trust-in-root-cache` opt-in, and the run-scoped default).
     *
     * The gate is deliberately coarse — it refuses ALL reads, not just
     * ones the caller can prove are inside the root — because the
     * in-root decision is made once, upstream, where the scan roots are
     * known (since shell-S47 that upstream is the shared
     * {@see \Phpdup\Pipeline\CacheTrustGate::refuseInRootCacheReads()}
     * venue, armed identically by analyze/TUI/watch/audit and both serve
     * legs). AstCache instances are constructed in three non-lockable
     * sites (PreprocessWorker, RefactorStage, DeclaredTwinAnalyzer), so a
     * process-wide flag set before dispatch is the only seam that reaches
     * them — and the true-fork worker pool inherits it for free. Writes
     * are never gated: a cold read simply repopulates the correct blob.
     */
    public static function refuseInRootCacheReads(bool $refuse): void
    {
        self::$refuseInRootCacheReads = $refuse;
    }

    /** Whether the engine-006 read gate is currently armed (test probe). */
    public static function refusesInRootCacheReads(): bool
    {
        return self::$refuseInRootCacheReads;
    }

    /**
     * once-S36 (php-dup-finder-once-060): the once-per-instance
     * load-time sweep, run by get() only behind both trust gates.
     */
    private function sweepOnce(?string $protect): void
    {
        if ($this->gcSwept) {
            return;
        }
        $this->gcSwept = true;
        CacheGc::sweep($this->cacheDir, '*.cache', self::agedBlobIsPrunable(...), $protect);
    }

    /**
     * The sweep's ownership + evictability witness for content-addressed
     * blobs. It runs ONLY on entries already past
     * {@see CacheGc::HORIZON_DAYS}, and the horizon mtime is a USE
     * witness here: put() writes fresh bytes and every get() hit touches
     * the blob, so an aged name has been unused for a full horizon —
     * dormant long enough that its content is no longer being asked for
     * by anything in the corpus (the finding's old-content edits, each
     * leaving an orphan the old posture kept forever).
     *
     * The name shape IS the identity: every generation of this store
     * spells `parser-v<digits>_<env marker>_<40 hex>.cache` (the marker
     * is filename-sanitized, so [A-Za-z0-9._-]); anything this class
     * cannot recognize as its own naming scheme is not this sweep's
     * material and survives untouched (a foreign file — another tool's
     * `.cache` — is never garbage for us). A recognized, aged name always
     * prunes: the conservative alternative (keep `parser-v6` blobs whose
     * content may still live somewhere) would keep 100% of the growth,
     * because "still matching a current fingerprint" is undecidable at a
     * content-addressed name without re-hashing the corpus — the touch
     * is precisely that witness, and a false prune costs one re-parse.
     */
    private static function agedBlobIsPrunable(string $file): bool
    {
        return preg_match('/\Aparser-v\d+_[A-Za-z0-9._-]+_[0-9a-f]{40}\.cache\z/', basename($file)) === 1;
    }

    /**
     * Cache key: `<format-id>_<parser-version+php-major marker>_<content sha1>`.
     * Null means "no cache for this path" — the file is missing or unreadable.
     */
    private function keyFor(string $path): ?string
    {
        $sha = $this->contentSha($path);
        if ($sha === null) {
            return null;
        }
        return self::VERSION . '_' . $this->envMarker() . '_' . $sha;
    }

    /**
     * Environment fingerprint every key binds (engine-016): the installed
     * php-parser pretty version and the host PHP major, filename-sanitized.
     */
    private function envMarker(): string
    {
        $parser = $this->parserVersionOverride ?? self::installedParserVersion();
        return 'pp' . self::sanitize($parser) . '_php' . intdiv(PHP_VERSION_ID, 10000);
    }

    /**
     * The composer-derived truth behind the marker. Fail-soft by the cache
     * family contract ("a cache must never abort a run"): an unresolvable
     * package degrades to a stable 'unknown' label, which is exactly the
     * hand-bumped posture the VERSION constant used to pretend was dynamic.
     */
    private static function installedParserVersion(): string
    {
        try {
            return InstalledVersions::getPrettyVersion(self::PARSER_PACKAGE) ?? 'unknown';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /** Reduce an arbitrary version label to filesystem-safe characters. */
    private static function sanitize(string $label): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '-', $label) ?? 'unknown';
    }

    /**
     * Memoized content hash of $path (engine-050).
     *
     * The memo trusts a fresh (mtime, size, inode) stat triple: whenever
     * the stat still matches what was hashed, the cached sha1 is returned
     * with no file read at all; any change re-runs sha1_file(), so the
     * content-addressed key keeps its meaning and edited files miss as
     * before. The residual same-second, same-size, same-inode rewrite is
     * the race every mtime-guarded build cache accepts — closing it would
     * mean re-hashing the corpus, the exact cost this memo kills.
     */
    private function contentSha(string $path): ?string
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $stat = stat($path);
        if ($stat === false) {
            return null; // raced away between the guard and the stat
        }
        $mtime = (int)($stat['mtime'] ?? 0);
        $size = (int)($stat['size'] ?? -1);
        $inode = (int)($stat['ino'] ?? -1);

        $memo = self::$shaMemo[$path] ?? null;
        if (
            $memo !== null
            && $memo[0] === $mtime
            && $memo[1] === $size
            && $memo[2] === $inode
        ) {
            return $memo[3];
        }

        self::$hashCount++;
        $sha = @sha1_file($path);
        if ($sha === false) {
            return null;
        }
        if (count(self::$shaMemo) >= self::MEMO_CAP) {
            self::$shaMemo = []; // bounded memory beats an unbounded memo
        }
        self::$shaMemo[$path] = [$mtime, $size, $inode, $sha];
        return $sha;
    }
}
