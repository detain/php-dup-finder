<?php
declare(strict_types=1);

namespace Phpdup\Git;

use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Persistence\EnforcesPrivateCacheDir;
use Phpdup\Util\Json;

/**
 * Item 4.2 — on-disk sidecar cache for blame/log answers.
 *
 * The doc prescribes a cache keyed by repo@sha + file under cache_dir.
 * The original reading — "a blame answer for (HEAD sha, path) is
 * immutable history" — was FALSE (roster-005): a `git blame` with no rev
 * reads the WORKING TREE, so an edited-but-uncommitted file changes its
 * blame answer under a stable HEAD. roster-S35 keeps the (HEAD, path)
 * key as the bucket and binds each entry to the bytes that produced it:
 * the payload carries the sha1 of the file content at capture, and
 * {@see loadBlame()} verifies it against the caller's live hash the same
 * way it already verifies `head` and `rel` — a stale, legacy (no
 * `content` field) or content-drifted entry is an ordinary miss, never a
 * wrong answer. Entries still never expire on HEAD moves; they simply
 * stop verifying. Layout:
 *
 *   <cache_dir>/history/blame/<head8>-<sha256(abs path)>.json
 *   <cache_dir>/history/log/<head8>-<since day>.json
 *
 * Every failure mode (missing dir, unwritable tmp, truncated JSON, shape
 * drift) degrades to a cache miss: git re-answers in-process. The cache
 * is an optimisation, never a source of truth, and never an error.
 *
 * Mode posture (once-S35, php-dup-finder-once-059): the history tree is
 * minted 0700 (the cache-family private-dir posture — blame bytes name
 * files, authors and commit metadata), every entry is published at an
 * explicit 0600 via a pre-rename chmod (LlmPackCache::put()'s
 * discipline — a tmp left on the umask would land group-readable), and
 * the tmp is unlinked in a finally so a throw between write and rename
 * leaves no litter. The lockdown rides the family's shared venue
 * ({@see CacheBlob::lockMode()}, once-S89): a refused chmod cannot
 * silently leave a blame blob at 0644 — it joins the cache family's one
 * aggregate failure note. A killed run's residue (the death no finally
 * reaches) is cleared by the next publish of its key, and the load path
 * never opens a *.tmp name at all.
 *
 * roster-S37 (fixes roster-024) — the cache-trust discipline, adopted:
 *  - REPLAY POSTURE: the read doors consult the run's armed engine-006
 *    trust gate ({@see AstCache::refusesInRootCacheReads()}, the ONE
 *    process-wide posture seam Command arms when the cache resolves
 *    inside an untrusted scan root). The default cache dir `.phpdup-cache`
 *    is in-tree, so a cloned repo ships its own cache: with the posture
 *    armed, every blame/log replay here refuses BEFORE touching the blob
 *    — the same decoy gate family as AstCache, no second vocabulary.
 *    Writes stay ungated (the AstCache law: a cold run simply repopulates
 *    correct bytes) and disarming restores reads — never a cache kill.
 *  - DIR TRUST: the cache root rides the family guard verbatim
 *    ({@see EnforcesPrivateCacheDir}, hoisted once-S34) — symlink
 *    refusal, fresh dir absolute 0700, foreign-write strip or switch-off.
 *    Enforcement is DEFERRED to the first real disk touch instead of the
 *    constructor: the analyzer builds this cache from the relative
 *    default config even on runs that never write it, and a cacheless
 *    construction must not mint directories. The history subtree gets the
 *    same threat model per level with no chmod leg of its own (the
 *    once-198 structural ban): link refuse, mint-at-0700-and-verify,
 *    foreign-writable REFUSE-not-strip — and no read ever follows a
 *    symlinked level or replays from a stranger-writable level or a
 *    symlinked blob; a replay opens exact regular names in a private
 *    tree only.
 *  - REPLAY FENCE: `loadBlame`/`loadLog` assert the KEY against the
 *    grammar their OWN mint produces (blame `8hex-64hex` — the digest is
 *    hash('sha256') of the raw path, so it is 64-hex at every repo object
 *    width; log `8hex-<decimal since>`) and every sha FIELD to the
 *    roster-S31 hex law {40,64} plus the all-zero value refusal (git's
 *    null sha is what fabricates the phantom 'Not Committed Yet' commit —
 *    capture refuses it, so replay must not re-admit it). Out-of-domain
 *    entries are ordinary misses, never errors, and each refusal is
 *    NAMED in {@see self::replayNotes()} — ignored and witnessed.
 *    The fence COMPOSES with the roster-S35 store-and-verify leg (the
 *    content hash rides the payload, the key domain stays stable); it
 *    replaces nothing.
 */
final class HistoryCache
{
    use EnforcesPrivateCacheDir;

    private const VERSION = 1;

    /**
     * The blame filename domain as blameKey() mints it: substr(head,0,8)
     * (git hex is lowercase at both object widths) + '-' + the 64-hex
     * sha256 path digest. Re-derived at tip, NOT the plan's stale
     * '{8}-{40,64}' cite: the digest leg is hash('sha256'), always 64.
     */
    private const BLAME_KEY_SHAPE = '/^[0-9a-f]{8}-[0-9a-f]{64}$/';

    /**
     * The log filename domain as logKey() mints it: substr(head,0,8) +
     * '-' + the decimal cutoff epoch second (resolveCutoffTime bounds it
     * to [1, now); {1,20} is the honest int64 ceiling — the digest is a
     * DAY NUMBER here, never hex).
     */
    private const LOG_KEY_SHAPE = '/^[0-9a-f]{8}-[0-9]{1,20}$/';

    /**
     * The commit-sha field law, roster-S31 form: one bounded {40,64}
     * range at every hex-sha site (sha1 and sha256 repos, fixed-width
     * porcelain, no intermediate width a real git can print; 65+ and
     * non-hex refuse on the anchors).
     */
    private const COMMIT_SHA_SHAPE = '/^[0-9a-f]{40,64}$/';

    /** Replay refusals are witnessed, never silent — the list is bounded. */
    private const MAX_REPLAY_NOTES = 16;

    private readonly string $dir;

    /** Whether the root trust guard has rendered its verdict this instance. */
    private bool $rootEnforced = false;

    /**
     * @var list<string> named-and-ignored replay refusals (test witness;
     *                   never wired into a reporter — no ReportStage edit)
     */
    private array $replayNotes = [];

    /**
     * Test seam for the write→rename window (once-S35): a
     * `callable(string $tmpPath): void` run after the tmp is published
     * and chmod'd but before the rename, so the throw-residue arm of
     * the finally is drivable hermetically. Mirrors the
     * AnalysisWorker::$parentPidProbe pattern: production never
     * installs it (null = the leg is a no-op).
     *
     * @var (callable(string): void)|null
     */
    public $postWriteProbe = null;

    /** An empty cache dir means the run is cacheless; disabled() says so. */
    public function __construct(private readonly string $cacheDir)
    {
        $this->dir = $cacheDir === '' ? '' : rtrim($cacheDir, '/\\') . '/history';
    }

    public function disabled(): bool
    {
        return $this->dir === '';
    }

    /**
     * The named-and-ignored witness of the replay fences: every refusal
     * this cache rendered (posture, key domain, field domain, symlink,
     * dir trust), as '<reason>: <name>'. Bounded by MAX_REPLAY_NOTES —
     * a poisoned tree can spam the miss path, never the memory.
     *
     * @return list<string>
     */
    public function replayNotes(): array
    {
        return $this->replayNotes;
    }

    private function note(string $reason, string $subject): void
    {
        if (count($this->replayNotes) < self::MAX_REPLAY_NOTES) {
            $this->replayNotes[] = $reason . ': ' . $subject;
        }
    }

    /**
     * Run the family root-trust guard at most once per instance (roster-
     * S37). The write door may mint the root (the trait's mkdir branch);
     * the read door never does — an absent tree is an ordinary miss until
     * a store has business there. `false` for `mayCreate` is the only
     * deviation from the four constructor-time stores, and it exists
     * because the analyzer constructs this cache from the relative
     * default config on runs that never write it.
     */
    private function enforceRoot(bool $mayCreate): void
    {
        if ($this->rootEnforced || $this->cacheDir === '') {
            return;
        }
        if (!$mayCreate && !is_link($this->cacheDir) && !is_dir($this->cacheDir)) {
            return; // absent: leave the verdict to the first door that creates
        }
        $this->rootEnforced = true;
        $this->enforcePrivateCacheDir();
    }

    /**
     * The per-level twin of the root guard for the history subtree (the
     * trait is hard-wired to $this->cacheDir and may not be widened from
     * here — S38/S40 inline-twin precedent, re-home rider banked; the
     * parameterized form belongs in the trait home, report-rowed). Same
     * threat model, one deliberate difference: NO chmod leg lives here.
     * The once-198 structural pin keeps the family's only suppressed
     * chmod inside CacheBlob::lockMode(), and the root's healing chmod is
     * the trait's own verify-checked leg — so a PRE-EXISTING
     * foreign-writable subtree is refused, not re-moded: entries under it
     * could only be planted material, and cache-miss is the designed
     * degradation. Fresh levels are minted at mkdir's 0700 request, which
     * any umask can only narrow — never widen — and the verify belt below
     * proves no group/other bit snuck in through exotic fs semantics.
     */
    private function ensurePrivateDir(string $path): bool
    {
        if (is_link($path)) {
            $this->note('symlinked cache dir refused', basename($path));
            return false;
        }
        if (!is_dir($path)) {
            if (!@mkdir($path, 0o700) && !is_dir($path)) {
                return false;
            }
            clearstatcache(true, $path);
            $mode = @fileperms($path);
            if (!is_int($mode) || ($mode & 0o077) !== 0) {
                $this->note('fresh cache dir mode refused', basename($path));
                return false;
            }
            return true;
        }
        clearstatcache(true, $path);
        $mode = @fileperms($path);
        if (!is_int($mode) || ($mode & 0o022) === 0) {
            return true; // not forgeable by strangers (unobservable stats keep adopt semantics)
        }
        $this->note('foreign-writable cache dir refused', basename($path));
        return false;
    }

    public function blameKey(string $headSha, string $absPath): string
    {
        return substr($headSha, 0, 8) . '-' . hash('sha256', $absPath);
    }

    public function logKey(string $headSha, int $sinceDay): string
    {
        return substr($headSha, 0, 8) . '-' . $sinceDay;
    }

    /**
     * @param string $contentSha1 sha1 of the file's CURRENT working-tree
     *                            bytes — the roster-S35 verification leg:
     *                            blame reads the tree, so an entry only
     *                            answers for the content that was blamed.
     *                            Legacy pre-S35 entries carry no
     *                            `content` field and fail closed here:
     *                            a clean recompute, never a stale hit.
     *
     * @return BlameIndex|null a hit, or null on miss/corruption/content drift
     */
    public function loadBlame(string $key, string $headSha, string $relPath, string $contentSha1): ?BlameIndex
    {
        // roster-S37 fence 1: the filename must be inside the domain this
        // class's own mint can reach. A hand-planted name outside it (the
        // stale 40-hex digest leg, a traversal shape, any non-hex byte) is
        // an ordinary miss, named in the witness — never a path opened.
        if (preg_match(self::BLAME_KEY_SHAPE, $key) !== 1) {
            $this->note('blame key outside the mint domain', $key);
            return null;
        }
        $decoded = $this->readJson($this->dir . '/blame/' . $key . '.json');
        if ($decoded === null) {
            return null;
        }
        if (
            ($decoded['v'] ?? null) !== self::VERSION
            || ($decoded['head'] ?? null) !== $headSha
            || ($decoded['rel'] ?? null) !== $relPath
            || ($decoded['content'] ?? null) !== $contentSha1
            || !isset($decoded['lines']) || !is_array($decoded['lines'])
            || !isset($decoded['commits']) || !is_array($decoded['commits'])
            || !isset($decoded['previous']) || !is_array($decoded['previous'])
        ) {
            return null;
        }
        /** @var array<int, string|null> $lineSha */
        $lineSha = [];
        foreach ($decoded['lines'] as $line => $sha) {
            // roster-S37 fence 2: a line answer is null (the capture's
            // uncommitted marker) or a git commit sha — capture maps the
            // null sha to null and never stores it (BlameIndex::isNullSha,
            // roster-S31), so replay must not re-admit what capture
            // refuses: out-of-shape and all-zero values miss, named.
            if ($sha !== null && (!is_string($sha) || !self::commitShaIsMintable($sha))) {
                $this->note('blame line sha out of domain', is_string($sha) ? $sha : get_debug_type($sha));
                return null;
            }
            $lineSha[(int)$line] = $sha;
        }
        /** @var array<string, array{author: string, time: int, msg: string}> $commits */
        $commits = [];
        foreach ($decoded['commits'] as $sha => $meta) {
            if (
                !is_string($sha) || !self::commitShaIsMintable($sha) || !is_array($meta)
                || !isset($meta['author'], $meta['time'], $meta['msg'])
                || !is_string($meta['author']) || !is_int($meta['time']) || !is_string($meta['msg'])
            ) {
                $this->note('blame commit key out of domain', is_string($sha) ? $sha : get_debug_type($sha));
                return null;
            }
            $commits[$sha] = ['author' => $meta['author'], 'time' => $meta['time'], 'msg' => $meta['msg']];
        }
        /** @var list<string> $previous */
        $previous = [];
        foreach ($decoded['previous'] as $path) {
            if (!is_string($path)) {
                return null;
            }
            $previous[] = $path;
        }
        return BlameIndex::fromParts($lineSha, $commits, $previous);
    }

    /**
     * @param string $contentSha1 sha1 of the file's working-tree bytes at
     *                            capture (roster-S35) — the answer is only
     *                            ever valid for exactly those bytes.
     * @param array<int, string|null> $lineSha
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @param list<string> $previous
     */
    public function storeBlame(string $key, string $headSha, string $relPath, string $contentSha1, array $lineSha, array $commits, array $previous): void
    {
        $this->writeJson($this->dir . '/blame/' . $key . '.json', [
            'v'        => self::VERSION,
            'head'     => $headSha,
            'rel'      => $relPath,
            'content'  => $contentSha1,
            'lines'    => $lineSha,
            'commits'  => $commits,
            'previous' => $previous,
        ]);
    }

    /**
     * @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null
     */
    public function loadLog(string $key, string $headSha, int $sinceDay): ?array
    {
        // roster-S37 fence 1 (log leg): the decimal-cutoff domain of
        // logKey(). The plan's hex-digest cite was stale on this leg too
        // — a hex 'since' is a hand-planted name, not a minted one.
        if (preg_match(self::LOG_KEY_SHAPE, $key) !== 1) {
            $this->note('log key outside the mint domain', $key);
            return null;
        }
        $decoded = $this->readJson($this->dir . '/log/' . $key . '.json');
        if ($decoded === null) {
            return null;
        }
        if (
            ($decoded['v'] ?? null) !== self::VERSION
            || ($decoded['head'] ?? null) !== $headSha
            || ($decoded['since'] ?? null) !== $sinceDay
            || !isset($decoded['records']) || !is_array($decoded['records'])
        ) {
            return null;
        }
        $records = [];
        foreach ($decoded['records'] as $record) {
            if (
                !is_array($record) || count($record) !== 4
                || !isset($record[0], $record[1], $record[2], $record[3])
                || !is_string($record[0]) || !self::commitShaIsMintable($record[0])
                || !is_int($record[1]) || !is_string($record[2]) || !is_array($record[3])
            ) {
                // roster-S37 fence 2 (log leg): the record sha is git's
                // {40,64}-hex porcelain field — a subject shaped like a
                // verdict claim rides the record's TEXT fields (pinned
                // byte-exact by S30/S32/S36); the identity of every record
                // is a commit, and a non-commit 'sha' means the payload
                // was not written by git through parseLog.
                $this->note('log record sha out of domain', is_array($record) && isset($record[0]) && is_string($record[0]) ? $record[0] : 'non-string');
                return null;
            }
            $files = [];
            foreach ($record[3] as $file) {
                if (!is_string($file)) {
                    return null;
                }
                $files[] = $file;
            }
            $records[] = ['sha' => $record[0], 'time' => $record[1], 'subject' => $record[2], 'files' => $files];
        }
        return $records;
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $records
     */
    public function storeLog(string $key, string $headSha, int $sinceDay, array $records): void
    {
        $serialised = [];
        foreach ($records as $record) {
            $serialised[] = [$record['sha'], $record['time'], $record['subject'], $record['files']];
        }
        $this->writeJson($this->dir . '/log/' . $key . '.json', [
            'v'       => self::VERSION,
            'head'    => $headSha,
            'since'   => $sinceDay,
            'records' => $serialised,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        if (AstCache::refusesInRootCacheReads()) {
            // roster-S37 (engine-006 family): the run decided this cache
            // resolves inside an untrusted scan root and no opt-in was
            // given. Refuse the replay BEFORE opening anything — a cloned
            // repo that shipped its sidecar cannot answer for blame it
            // never earned. Writes are not gated; re-disarming restores.
            $this->note('replay refused by armed trust posture', basename($path));
            return null;
        }
        if ($this->disabled()) {
            return null;
        }
        $this->enforceRoot(false); // never mints: an absent tree is an ordinary miss
        if (!$this->isEnabled()) {
            return null; // root is a link / unfixable — the family switch-off
        }
        // No read follows a symlink at any level: the history root, this
        // payload's directory, or the blob itself. The keys are fenced
        // before the path is even assembled, so the only escape left is a
        // planted link where a real dir/file must be.
        foreach ([$this->dir, dirname($path), $path] as $level) {
            if (is_link($level)) {
                $this->note('symlink refused on replay read', basename($level));
                return null;
            }
        }
        // And no read replays from a stranger-writable level (the write
        // door refused to mint under those, so anything there is planted
        // material). Belt, not cost: two stat cache hits per replay.
        foreach ([$this->dir, dirname($path)] as $level) {
            if (is_dir($level)) {
                clearstatcache(true, $level);
                $mode = @fileperms($level);
                if (is_int($mode) && ($mode & 0o022) !== 0) {
                    $this->note('foreign-writable cache dir refused', basename($level));
                    return null;
                }
            }
        }
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The hex-sha field law, one home (roster-S31 form): {40,64} lowercase
     * hex AND not all-zero — git's null sha is a VALUE question (BlameIndex
     * maps it to the uncommitted marker at capture and never keys a commit
     * by it), so the replay door refuses what the capture door refuses.
     */
    private static function commitShaIsMintable(mixed $sha): bool
    {
        return is_string($sha)
            && preg_match(self::COMMIT_SHA_SHAPE, $sha) === 1
            && strspn($sha, '0') !== strlen($sha);
    }

    /** @param array<string, mixed> $payload */
    private function writeJson(string $path, array $payload): void
    {
        if ($this->disabled()) {
            return;
        }
        $this->enforceRoot(true); // the write door may mint the root at 0700
        if (!$this->isEnabled()) {
            $this->note('write refused by root trust guard', basename($this->cacheDir));
            return;
        }
        $dir = dirname($path);
        // roster-S37 (dir discipline): every level of the history subtree
        // is link-checked and mode-enforced BEFORE a byte is written — the
        // old blind recursive @mkdir walked through planted links and
        // inherited whatever mode the chain offered.
        if (!$this->ensurePrivateDir($this->dir) || !$this->ensurePrivateDir($dir)) {
            return;
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        // Never publish over, or stream through, a link someone else
        // placed at the entry's or the temp's name.
        if (is_link($path) || is_link($tmp)) {
            $this->note('symlink refused at publish name', basename($path));
            return;
        }
        // shell-S50 (json-venue consolidation): cache records ride the
        // venue's record voice. Git subjects and file names are raw repo
        // bytes (core.quotePath=false keeps them literal), and a latin-1
        // byte in one commit subject used to throw out of the encode and
        // lose the whole cache entry mid-analysis. Through the venue the
        // hostile byte lands as a substituted U+FFFD in its subject line
        // and the record survives — the BaselineStore posture (output-S19),
        // with the cache's clean payloads byte-identical to the old write.
        $json = Json::encode($payload, JSON_UNESCAPED_SLASHES);
        $this->clearTempLitter($path);
        try {
            if (@file_put_contents($tmp, $json) === false) {
                return;
            }
            // Publish at the deliberate mode BEFORE the rename, so the
            // entry never appears at its final name on the umask mode
            // (LlmPackCache::put()'s discipline; once-059). once-S89:
            // the leg rides the shared venue — a refused chmod is
            // counted into the family's aggregate warning.
            CacheBlob::lockMode($tmp);
            $probe = $this->postWriteProbe;
            if ($probe !== null) {
                $probe($tmp);
            }
            if (!@rename($tmp, $path)) {
                return; // the finally unlinks the tmp (pin: once-S35)
            }
        } finally {
            // The throw-between-write-and-rename residue window and the
            // refused rename share one cleanup home: if the tmp still
            // exists on any exit path the rename did not consume it, so
            // it is litter — unlink it. After a successful rename the
            // name is gone and this is a no-op.
            if (@is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Clear stale *.tmp litter for one target path (once-S35): the
     * residue a run leaves when it dies between write and rename —
     * the death no finally can reach. Temp names embed the owning pid
     * under the same '<target>.<pid>.tmp' shape this writer mints, so
     * the sweep is bounded to this key's directory entry and never
     * browses the cache tree. A concurrent run whose in-flight tmp is
     * swept loses only its rename (a cache miss — the designed
     * degradation), never its data: the real answer is git, not here.
     * The load path is the belt: {@see self::readJson()} opens exact
     * '<key>.json' names and a *.tmp can never be replayed as an entry.
     *
     * @param string $path the final cache file the litter shadows
     */
    private function clearTempLitter(string $path): void
    {
        $pattern = dirname($path) . '/' . basename($path) . '.*.tmp';
        $stale   = glob($pattern);
        if ($stale === false) {
            return;
        }
        foreach ($stale as $litter) {
            if (@is_file($litter)) {
                @unlink($litter);
            }
        }
    }
}
