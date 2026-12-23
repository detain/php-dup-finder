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
 *
 * roster-S38 (fixes roster-029) — the blame payload carries the RUN MAP:
 *  - `lines` (one entry per blamed line) becomes `runs` — maximal
 *    porcelain regions (start, count, sha) as BlameIndex now stores them.
 *    The replay door polices the new shape with the SAME named-and-ignored
 *    posture: each run is a 3-field record, start/count are int32-domain
 *    line numbers (>= 1), the run's sha is a line answer so the roster-S37
 *    refusal keeps its exact grammar ('blame line sha out of domain'), and
 *    the list must be strictly ascending and disjoint — a re-ordered or
 *    overlapping map is planted material, never a git answer, and is
 *    refused rather than silently re-sorted (the ORDER PIN: the sort that
 *    used to launder it is retired).
 *  - CACHE-COMPAT stance: old v1 per-line entries are honestly REFUSED,
 *    not translated. The file's own versioning idiom is the single shared
 *    VERSION constant on the silent `v` gate, so the bump 1→2 lands every
 *    pre-run payload as an ordinary miss that self-heals on the next
 *    store — the exact lineage of roster-S35's legacy-content arm. A
 *    translate-on-read leg would double the replay fence surface (two sha
 *    domains policed forever), keep materializing the unbounded per-line
 *    shape roster-029 indicts, and buy nothing a miss does not: git
 *    re-answers. The bump is payload-wide by idiom: the log door pays one
 *    re-fetch per repo, which is a miss, never an error.
 *  - GROWTH SEAM: one sibling-prefix gc per family per instance, run
 *    strictly AFTER the trusted publish path (the S36/S37 gc-after-trust
 *    ordering): it keeps the newest kept-cap head8 buckets in the blame
 *    dir (roster-S38: self::BLAME_HEADS_KEPT) and — generalised by E-19
 *    (php-dup-finder-once-108) — in the log dir (self::LOG_HEADS_KEPT)
 *    too, retiring the files under older ones, ranked by max file mtime
 *    (roster-S35's downstream note: entries cannot be mapped back to live
 *    files — the blame key hashes the abs path irreversibly and a log
 *    since-day leg cannot be re-named by a live window — so retirement
 *    is recency-based). Measure before delete; it never follows a link,
 *    never touches a stranger-writable dir, never eats the entry it just
 *    published, and a throw anywhere in it is swallowed: the cache is an
 *    optimisation, never an error.
 *
 * roster-S41 (fixes roster-010) — the blame key gains its THIRD leg:
 *  - the analyzer now blames under `-L` windows (the merged envelope of a
 *    cluster's member spans), so a run map must answer only for the window
 *    it was captured under. The mint is head8 + path digest + optional
 *    '-' + sha256 of the window spelling — the three-key shape. A
 *    scopeless two-leg key stays byte-identical to the pre-S41 domain:
 *    every legacy caller, legacy name and legacy payload replays exactly
 *    as before (the scope leg compares '' to ''), so this widens the
 *    mint, it replaces nothing.
 *  - STORE-AND-VERIFY COMPOSES: the roster-S35 content binding keeps full
 *    force (worktree bytes at capture); the new scope leg adds a
 *    dimension, never subtracts from the defense-in-depth — an entry
 *    mislabelled, copied under a foreign envelope name, or replayed after
 *    the member spans moved is an ordinary silent miss, not a stale-slice
 *    answer. Both key shapes stay attributable to the growth seam.
 */
final class HistoryCache
{
    use EnforcesPrivateCacheDir;

    /**
     * Payload version — the file's ONE versioning idiom, shared by both
     * doors through the same silent `v` gate. v1 = per-line blame maps
     * (roster-S35 shape); v2 = roster-S38 run maps. Bumping here is the
     * chosen REFUSE for old per-line entries (see the class note's
     * CACHE-COMPAT stance); a v mismatch is an ordinary silent miss that
     * self-heals on the next store.
     */
    private const VERSION = 2;

    /**
     * Blame run fields live in git's line-number domain: porcelain prints
     * them as %d, so a value past int32 is not a mintable row (the same
     * value-question posture as the all-zero sha refusal — shape first,
     * domain second).
     */
    private const MAX_RUN_LINE = 2_147_483_647;

    /**
     * Growth seam: how many head8 buckets the blame dir keeps after a
     * write (roster-S38). Generous on purpose — one bucket per distinct
     * HEAD a machine has recently blamed under, every blamed FILE of a
     * run living inside the current one; 24 heads retire only the
     * per-(head,path) growth the finding indicted, never the working set.
     */
    private const BLAME_HEADS_KEPT = 24;

    /**
     * E-19 (php-dup-finder-once-108): the log dir's twin of the kept-cap.
     * storeLog mints one file per (head8, since-day) pair — HEAD rotation
     * (every commit!) and the day roll each mint new entries, and nothing
     * deleted them: gcBlameSiblings was called only from the blame path
     * and its own guard early-returned on the log dir. Same
     * recency-of-mtime law, same generous bucket count.
     */
    private const LOG_HEADS_KEPT = 24;

    /**
     * The blame filename domain as blameKey() mints it: substr(head,0,8)
     * (git hex is lowercase at both object widths) + '-' + the 64-hex
     * sha256 path digest, plus roster-S41's optional third '-<64-hex>'
     * scope leg (sha256 of the blame window spelling). Re-derived at tip,
     * NOT the plan's stale '{8}-{40,64}' cite: the digest legs are
     * hash('sha256'), always 64. A scopeless key stays in-domain — the
     * fence's job is the filename domain, and pre-S41 names live in it.
     */
    private const BLAME_KEY_SHAPE = '/^[0-9a-f]{8}-[0-9a-f]{64}(-[0-9a-f]{64})?$/';

    /**
     * The log filename domain as logKey() mints it: substr(head,0,8) +
     * '-' + the decimal cutoff epoch second (resolveCutoffTime bounds it
     * to [1, now); {1,20} is the honest int64 ceiling — the digest is a
     * DAY NUMBER here, never hex).
     */
    private const LOG_KEY_SHAPE = '/^[0-9a-f]{8}-[0-9]{1,20}$/';

    /**
     * E-19 (once-108): the growth seam's per-family table — the entry
     * attribution grammar (the filename domain of each family's OWN mint,
     * re-derived verbatim from the shapes the replay fences police) and
     * the kept-heads cap. Only names matching the family grammar are
     * attributed and counted; anything else is planted residue the seam
     * never names (the roster-S38 law, unchanged for both families).
     *
     * @var array<string, array{grammar: string, kept: int}>
     */
    private const FAMILY_SEAMS = [
        'blame' => [
            'grammar' => '/^([0-9a-f]{8})-[0-9a-f]{64}(?:-[0-9a-f]{64})?\.json$/',
            'kept'    => self::BLAME_HEADS_KEPT,
        ],
        'log' => [
            'grammar' => '/^([0-9a-f]{8})-[0-9]{1,20}\.json$/',
            'kept'    => self::LOG_HEADS_KEPT,
        ],
    ];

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
     * E-19 (once-108): which growth seams this instance has already run.
     * One slot per family — the blame sweep and the log sweep are
     * independent once-per-instance laws (roster-S38 posture preserved
     * exactly for blame; the log leg adopts its twin).
     *
     * @var array<string, bool>
     */
    private array $familyGcDone = [];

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
     *
     * Windows posture (E-09 note, no behavior change here): the root
     * guard this twin mirrors refuses everything mode-blind through the
     * trait's platform seam before any level is minted, so on a host
     * without POSIX bits this walk never runs past enforceRoot's switch-
     * off. Were it ever reached there, its fileperms witnesses would be
     * mirror fiction — and the belt's verdict is the same fail-closed
     * refusal, by the same law.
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

    /**
     * The blame filename mint: head8 + the sha256 path digest + roster-
     * S41's optional envelope-scope leg (three-key shape).
     *
     * @param string $scopeDigest roster-S41: sha256 of the blame-window
     *                            spelling ('start,end|start,end…') when the
     *                            capture is scoped, '' for a whole-file
     *                            capture. '' mints the exact pre-S41 name —
     *                            the two-argument key is byte-identical to
     *                            the legacy form (the roster-S41 downstream
     *                            pin in HistoryCacheContentBindingTest).
     *                            A non-empty digest must be 64-hex: the
     *                            mint fails fast on a malformed scope,
     *                            never laundered into a domain key.
     */
    public function blameKey(string $headSha, string $absPath, string $scopeDigest = ''): string
    {
        if ($scopeDigest !== '' && preg_match('/^[0-9a-f]{64}$/', $scopeDigest) !== 1) {
            throw new \InvalidArgumentException('blame scope digest outside the mint domain: ' . $scopeDigest);
        }
        $key = substr($headSha, 0, 8) . '-' . hash('sha256', $absPath);
        return $scopeDigest === '' ? $key : $key . '-' . $scopeDigest;
    }

    /**
     * The scope leg of a minted key, roster-S41: '' for a legacy (path-
     * only) key, the window digest otherwise. The domain is fence-checked
     * upstream, so this is a plain split, never a second validation.
     */
    private static function scopeFromKey(string $key): string
    {
        $parts = explode('-', $key);
        return $parts[2] ?? '';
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
            // roster-S41 scope leg: a run map answers only for the blame
            // window it was captured under — an entry minted at a whole-
            // file capture never replays under an envelope key, and a
            // scoped capture never replays whole-file (the forged- or
            // stale-slice lie). Pre-scope payloads carry '' and replay
            // under scopeless keys exactly as before; the roster-S35
            // content verification above stays fully intact — this leg
            // COMPOSES with it, it replaces nothing.
            || ($decoded['scope'] ?? '') !== self::scopeFromKey($key)
            || !isset($decoded['runs']) || !is_array($decoded['runs'])
            || !isset($decoded['commits']) || !is_array($decoded['commits'])
            || !isset($decoded['previous']) || !is_array($decoded['previous'])
        ) {
            return null;
        }
        // roster-S38: the run map replays under the same named-and-ignored
        // posture as the per-line map it replaces. A run's sha answers for
        // every line it spans, so the roster-S37 sha refusal keeps its
        // exact grammar; the NEW domains (line numbers, ordering, shape)
        // are policed as a planted material is policed: refuse, name, miss.
        /** @var list<array{start: int, count: int, sha: string|null}> $runs */
        $runs = [];
        $lastEnd = 0;
        $position = 0;
        foreach ($decoded['runs'] as $run) {
            $position++;
            if (
                !is_array($run) || count($run) !== 3
                || !isset($run['start'], $run['count'])
                || !array_key_exists('sha', $run)
            ) {
                $this->note('blame run shape out of domain', '#' . $position);
                return null;
            }
            $start = $run['start'];
            $count = $run['count'];
            if (
                !is_int($start) || $start < 1 || $start > self::MAX_RUN_LINE
                || !is_int($count) || $count < 1 || $count > self::MAX_RUN_LINE
            ) {
                $this->note('blame run shape out of domain', '#' . $position);
                return null;
            }
            $sha = $run['sha'];
            if ($sha !== null && (!is_string($sha) || !self::commitShaIsMintable($sha))) {
                $this->note('blame line sha out of domain', is_string($sha) ? $sha : get_debug_type($sha));
                return null;
            }
            if ($start <= $lastEnd) {
                $this->note('blame runs not ascending-disjoint', '#' . $position);
                return null;
            }
            $runs[] = ['start' => $start, 'count' => $count, 'sha' => $sha];
            $lastEnd = $start + $count - 1;
        }
        if ($runs === []) {
            // parse() refuses an empty stream, so the capture never mints
            // an empty run map: an empty map is not a git answer.
            $this->note('empty blame run map refused', $key);
            return null;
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
        return BlameIndex::fromParts($runs, $commits, $previous);
    }

    /**
     * @param string $contentSha1 sha1 of the file's working-tree bytes at
     *                            capture (roster-S35) — the answer is only
     *                            ever valid for exactly those bytes.
     * @param list<array{start: int, count: int, sha: string|null}> $runs the compact blame run map (roster-S38) — one entry per maximal porcelain region, ascending and disjoint in stream order
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @param list<string> $previous
     */
    public function storeBlame(string $key, string $headSha, string $relPath, string $contentSha1, array $runs, array $commits, array $previous): void
    {
        $path = $this->dir . '/blame/' . $key . '.json';
        $this->writeJson($path, [
            'v'        => self::VERSION,
            'head'     => $headSha,
            'rel'      => $relPath,
            'content'  => $contentSha1,
            // roster-S41: the window the capture actually covers, in key
            // form ('' = whole file). The load door re-checks it against
            // the requesting key so a scoped run map can never be read
            // back as a whole-file answer (or vice versa).
            'scope'    => self::scopeFromKey($key),
            'runs'     => $runs,
            'commits'  => $commits,
            'previous' => $previous,
        ]);
        // roster-S38 growth seam, STRICTLY after the trusted publish path
        // (the S36/S37 gc-after-trust ordering): every trust verdict the
        // write needed has already been rendered by writeJson's
        // enforceRoot/ensurePrivateDir legs, and the gc re-checks the
        // blame dir's own trust before touching a name.
        $this->gcFamilySiblings($path, 'blame');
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
        $path = $this->dir . '/log/' . $key . '.json';
        $this->writeJson($path, [
            'v'       => self::VERSION,
            'head'    => $headSha,
            'since'   => $sinceDay,
            'records' => $serialised,
        ]);
        // E-19 (once-108): the log dir's retirement seam — the same
        // gc-after-trust ordering the blame side has run since roster-S38,
        // now generalised over the family table.
        $this->gcFamilySiblings($path, 'log');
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

    /**
     * roster-S38 growth seam, E-19-generalised (once-108) — the cheap
     * sibling-prefix gc on write, run per family from the FAMILY_SEAMS
     * table (blame and log, each with its own attribution grammar and
     * kept-heads cap; the two sweeps are independent once-per-instance
     * events).
     *
     * The findings (roster-029 for blame, once-108 for log): every HEAD
     * rewrite mints a fresh 8-hex bucket and the entries under the old
     * ones never retired — per-(head,…) growth with no ceiling. The seam:
     * after a publish, rank the family dir's head8 buckets by their
     * newest file mtime and retire the files under everything older than
     * the newest kept count. Rationale for recency-of-mtime (not
     * content-compare): roster-S35's downstream note — the key hashes the
     * abs path irreversibly (blame) or carries a since-day no live window
     * can re-name (log), so an entry cannot be mapped back to a live
     * question; age is the only honest retirement axis from the cache
     * side.
     *
     * Posture — the cache is an optimisation, never an error:
     *  - runs AT MOST ONCE per instance PER FAMILY, strictly after the
     *    trusted write path (S36/S37 gc-after-trust ordering) — a whole
     *    analysis prunes once per family, not once per file;
     *  - measure before delete: the dir is only acted on once its minted
     *    entries have been tallied, and an unreadable tally means NO
     *    deletions;
     *  - trust first, always: no link is followed at the dir or entry
     *    level, a stranger-writable family dir is not touched at all
     *    (what lives there is planted material, and this run is not its
     *    shredder), and the entry just published is never eaten;
     *  - only names INSIDE the family's mint grammar are attributed and
     *    counted; anything else — including *.tmp publisher litter, which
     *    clearTempLitter owns per-key (the roster-S38 posture this seam
     *    keeps byte-identical, pinned by HistoryCacheGrowthTest; the
     *    never-repeating-key orphan arm lives in CacheGc and is banked
     *    as this family's follow-up) — is planted residue the replay
     *    doors already refuse, and sweeping unattributable names would
     *    be deletion by guess;
     *  - every failure mode — vanished file, exotic fs, a throw from any
     *    leg — is swallowed. On such a host the cache may sit over the
     *    cap; that is the same honest degradation a refused write already
     *    is. Nothing here is ever an error, a note, or a changed exit code.
     */
    private function gcFamilySiblings(string $publishedPath, string $family): void
    {
        try {
            $seam = self::FAMILY_SEAMS[$family] ?? null;
            if ($seam === null || isset($this->familyGcDone[$family]) || $this->disabled()) {
                return;
            }
            $dir = dirname($publishedPath);
            if (basename($dir) !== $family) {
                return;
            }
            $this->familyGcDone[$family] = true;
            if (is_link($dir)) {
                return;
            }
            clearstatcache(true, $dir);
            $mode = @fileperms($dir);
            if (!is_int($mode) || ($mode & 0o022) !== 0) {
                return; // stranger-writable: hands off (refused-to-write posture, mirrored for deletes)
            }
            $entries = @scandir($dir);
            if ($entries === false) {
                return; // measure-before-delete: unreadable dir, nothing is removed
            }
            /** @var array<string, int> $newest head8 -> newest mtime in its bucket */
            $newest = [];
            /** @var array<string, list<string>> $files head8 -> minted entry names */
            $files = [];
            foreach ($entries as $entry) {
                if (preg_match($seam['grammar'], $entry, $m) !== 1) {
                    continue; // litter, tmp, and unattributable names are not this seam's business
                }
                $full = $dir . '/' . $entry;
                if (is_link($full) || !is_file($full)) {
                    continue; // never delete through a link, never a non-entry
                }
                $mtime = @filemtime($full);
                if (!is_int($mtime)) {
                    continue; // unknown age is presumed live — measure-before-delete
                }
                $files[$m[1]][] = $entry;
                $newest[$m[1]]  = max($newest[$m[1]] ?? 0, $mtime);
            }
            if (count($newest) <= $seam['kept']) {
                return;
            }
            // Rank heads newest-first; an equal mtime resolves by head8
            // bytes so the retirement set is deterministic, not a race.
            $heads = array_keys($newest);
            usort($heads, static function (string $a, string $b) use ($newest): int {
                return $newest[$b] <=> $newest[$a] ?: strcmp($b, $a);
            });
            foreach (array_slice($heads, $seam['kept']) as $head8) {
                foreach ($files[$head8] as $entry) {
                    if ($dir . '/' . $entry === $publishedPath) {
                        continue; // belt: this write's own answer survives the sweep
                    }
                    @unlink($dir . '/' . $entry);
                }
            }
        } catch (\Throwable) {
            // Swallowed by law: see the posture docblock.
        }
    }
}
