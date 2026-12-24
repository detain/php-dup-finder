<?php
declare(strict_types=1);

namespace Phpdup\Persistence;

use Phpdup\Extraction\Block;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\Framing;

/**
 * Disk-backed snapshot of the per-file block list, used for
 * incremental indexing: on a re-run we re-process only files whose
 * content hash has changed (added, modified, or removed).
 *
 * Layout (shell-S18: header-before-payload)
 * ------
 * One file under `<cacheDir>/<sha1(absolute_file_path)>.idx`:
 *
 *     PHPDUP-IDX1
 *     file_hash:<sha1(file_contents)>
 *     parser_version:<PARSER_VERSION>
 *     config_key:<sha1(serialize(relevant_config_fields))>
 *     source_path_b64:<base64(absolute source path)>   (once-S36)
 *     zero_blocks:1                                    (sh-02, empty snapshots only)
 *     <blank line>
 *     <byte-length>:<serialize(['blocks' => Block[]])>
 *
 * The plain-text meta prefix makes a MISS cheap: load() validates
 * parser_version, config_key and file_hash from a bounded header read
 * and returns before a single byte of the payload is read, so a stale
 * build, a config flip, or a changed file never pays the unserialize
 * cost of the block list it is about to discard. The trailing section
 * is length-framed with the shared {@see CacheBlob} codec, so a
 * truncated or appended-to file is a framing miss, not a corrupted
 * decode, and since shell-S44 the framing tail is admitted on its STAT
 * against {@see CacheBlob::MAX_BLOB_BYTES} before any of it is buffered
 * — the engine-S16 posture of the parse-tier readers, extended to the
 * index leg (a planted giant tail is a stat-and-miss, never an OOM).
 * Unknown header keys are skipped, letting later steps in the
 * chain add metadata without breaking this reader.
 *
 * Pre-S18 blobs — one raw serialize() of the whole meta+blocks array,
 * with no magic line — miss cleanly through the same header check:
 * existing `.phpdup-cache` trees self-invalidate once (no crash, no
 * stale serve) and the next save() rewrites them in the framed format.
 *
 * Snapshots are independent per source file, so adding one new file or
 * editing one existing file invalidates only that file's snapshot — the
 * rest replay verbatim.
 *
 * **Garbage collection (once-S36, php-dup-finder-once-060):** the first
 * load() of a store instance sweeps the directory once (shared venue
 * {@see CacheGc}, horizon + ordering contract there). An aged entry is
 * pruned only when it provably cannot serve another hit: a malformed or
 * pre-framing header, a parser_version/config_key this build would
 * discard anyway (the supersession arms — newer same-key saves win by
 * overwrite, superseded fingerprints by prune), or a claimed source
 * path that no longer exists. An entry whose fingerprint still matches
 * AND whose claimed source is alive is kept however old it is — the
 * conservative default — and the entry the triggering load is about to
 * read is exempt from its own sweep, so a hit can never be stolen by
 * the gc it invoked. Entries written before this step carry no
 * source_path_b64, and their liveness is undecidable at the header;
 * after a full horizon of dormancy they are swept once and re-saved on
 * the next visit WITH the claim (a one-time migration miss per dormant
 * slot, never a wrong result). A HIT refreshes the entry's mtime
 * (touch-on-use): the sweep only ever catches snapshots unused for the
 * whole horizon. The cluster store's single `clusters.idx` slot lives
 * in the same directory and is excluded by name — it has no
 * accumulation to reap (one file, last-writer-wins). Bounded steady
 * state: survivors are ≤ one per live source file plus the young
 * entries still in use, so growth cannot outrun the corpus.
 *
 * Cache-semantics & hook-contract epoch (once-S99, php-dup-finder-once-211):
 * the contract page for these semantics and for plugin authorship is
 * docs/PLUGINS.md. Its §5 states the persistence semantics-relocation
 * venue correctly: the note was minted by finding php-dup-finder-once-023
 * (BlockAstLoader::relocationDegrades() skip notes → scan_notes carrier,
 * exec-era step once-S07, seam reused by once-140/once-S69) — NOT by the
 * rerun's once-029, which is the SUPPLY-01 composer-lock finding. The
 * "php-dup-finder-once-029" cites inside src/Normalization/ spell that
 * finding's FIRST-RUN-era numbering (plugin-invocation relocation, commit
 * ee25b84); the erratum is disclosed in reviews/exec/once-S99.impl.md.
 *
 * Deserialization is restricted to the phpdup value-object classes
 * (Block / LineRange / Cluster / Hole) plus the PhpParser node
 * namespace via {@see SerializedClassAllowList::blockCacheClasses()}.
 * The poison screen is two-tier (shell-S12, php-dup-finder-shell-012,
 * riding shell-S11's wire envelope): a C-speed pass of
 * {@see SerializedClassAllowList::firstUnallowlistedClassHeader()}
 * over the raw payload bytes proves a cleared blob cannot spell an
 * incomplete class at all — the walk never runs for it. Anything the
 * gate cannot vouch for decodes normally and the shell-S19 shape
 * guard (finding shell-031) walks the graph recursively for the
 * verdict — every header gate has passed, so this build's writer
 * produced the file, and a smuggled class or a non-Block element is a
 * provable contract violation: the entry is REFUSED with a
 * `phpdup: refusing corrupt ...` runtime error (a clean exit 1 at the
 * CLI, never a downstream exit-255 TypeError). A flagged graph too
 * large to walk inside the bounded budget is the unprovable case:
 * ordinary miss semantics, nothing served unchecked. The one content-free shape —
 * a payload that is just `serialize([])` — lands there too (once-S64):
 * it carries no bytes that could poison, so missing it (recompute and
 * overwrite) is honest, while the defect it descends from — an empty
 * payload surviving as a permanent HIT that hid the file forever — is
 * exactly what a miss can never do.
 *
 * sh-02 (php-dup-finder-shell-002) makes the LEGITIMATE empty snapshot a
 * positive hit without weakening that posture: a file that parses clean
 * and extracts zero blocks is saved as `['blocks' => []]` under an
 * explicit `zero_blocks:1` header witness, and load() serves it only
 * when EVERY fingerprint gate passed AND the witness AND the named
 * section are present. The two DATA-005 shapes stay permanent misses:
 * the bare content-free payload (no section at all — the once-S64 arm
 * above is untouched and ignores the witness), and a sectioned empty
 * list WITHOUT the witness (an unfinished or forged entry recomputes
 * like before). No PARSER_VERSION bump: pre-sh-02 warm entries all
 * carry non-empty lists whose verdicts cannot change, so nothing busts.
 *
 * sh-27 (php-dup-finder-shell-029) moves the cold path to ONE FRAME PER
 * FILE: the worker's block rows arrive as a single scalar envelope —
 * {@see \Phpdup\Util\Framing::BLOCK_FILE_PREFIX} plus the serialization
 * of the file's `['blocks' => list<Block>]` — and the store persists
 * THOSE RECEIVED BYTES verbatim (disk payload = wire payload, wrapped
 * only in the blob framing and the header above). saveBlob() is the
 * accept-validate-persist leg: the shell-S12 byte gate runs on the
 * received bytes and any doubt walks the caller's decoded twin, so a
 * poison envelope is refused with the corrupt() grammar BEFORE a single
 * byte lands, and no serialize or unserialize of the block graph
 * happens anywhere on the store path. The envelope change is a format
 * epoch: PARSER_VERSION bumped to v7 means every pre-sh-27 snapshot
 * fails the version gate and misses cleanly — recomputed once, never
 * mis-read (the historic one-bust posture of every earlier epoch).
 *
 * **The directory itself is part of the trust surface (shell-S39,
 * php-dup-finder-shell-052(b)):** a group- or world-writable cache dir
 * lets any co-writer plant `.idx` files this store would otherwise
 * believe (the header gates prove format, not authorship). The
 * constructor therefore makes a FRESH dir absolute 0700 (mkdir's mode
 * is a umask-masked request; the chmod is not), and for a PRE-EXISTING
 * dir it strips foreign write (0775 → 0755 — exactly the mode this
 * ctor's pre-S18 ancestors created) or, when that is impossible,
 * switches the store off. A private dir is a condition of caching,
 * never of running: every disabled case degrades to plain cache misses.
 * The guard body itself is the shared {@see EnforcesPrivateCacheDir}
 * trait since once-S34 — the same doctrine AstCache, TokenCache and
 * ClusterCache answer with.
 */
final class IndexStore
{
    use EnforcesPrivateCacheDir;

    /** First line of a framed-header cache file — the format-generation marker. */
    private const MAGIC = 'PHPDUP-IDX1';

    /**
     * Bound of the header read. A header this writer emits is ~110 bytes;
     * anything whose header does not terminate inside this window is
     * treated as malformed (miss) instead of being slurped whole.
     */
    private const HEADER_READ_BYTES = 4096;

    /**
     * Edge budget for the shell-S19 shape walk. Measured against this
     * repo's own warm caches the honest worst case sits two-to-three
     * orders of magnitude below it (the largest per-file snapshot here
     * is ~24k graph nodes ≈ 9 ms; the 8 MB whole-corpus cluster graph
     * ~127k nodes ≈ 65 ms), so legitimate blobs never brush the cap
     * while a reference-cycle poison is still caught in milliseconds.
     * (Value aliased to the canonical home since shell-S11 — the walk
     * moved to SerializedClassAllowList; the budget number is single.)
     */
    private const SHAPE_SCAN_EDGES = SerializedClassAllowList::SHAPE_SCAN_EDGES;

    /**
     * Returned by {@see self::findIncompleteClass()} when the walk ran
     * out of edge budget before it covered the graph — NOT a clean
     * verdict. Both stores translate it into an ordinary cache miss
     * (recompute, never serve unchecked data) instead of refusing a
     * blob that may be perfectly honest and merely enormous.
     *
     * shell-S11: the sentinel — and the walk producing it — are canonically
     * homed in {@see SerializedClassAllowList::SCAN_UNRESOLVED}; this public
     * alias keeps every shell-S19 comparison site and pin on the same
     * string value, spelled from one place.
     */
    public const SCAN_UNRESOLVED = SerializedClassAllowList::SCAN_UNRESOLVED;

    // 'floatbytes': AstSerializer renders float literals as IEEE-754
    // bytes instead of the ini-dependent decimal cast, moving every
    // structuralHash that covers a float literal. Snapshots written by
    // the previous serializer must not serve stale hashes.
    // 'namesentinel' (engine-S02a): Normalizer's aggressive name pass
    // moved from first-occurrence ordinals (__CALL0) to name stamps
    // (__CALL_send) and the Param double-rename re-dealt variable
    // slots — every canonical structuralHash shifts. Snapshots written
    // by the ordinal writer must not serve stale exact-bucket hashes
    // next to live ones.
    // shell-S18 deliberately does NOT re-bump this constant: the format
    // magic line already refuses every pre-S18 blob structurally, and a
    // second invalidation on top of the first is pure cache churn.
    // sh-27 DOES re-bump: the cold path moved to one frame per file and
    // the persisted payload is now the Framing::BLOCK_FILE_PREFIX
    // envelope — a pre-sh-27 snapshot carries the BARE body the v7
    // writer never emits, so it must fail the version gate and miss
    // (recompute once, never mis-read). The era-fold law of
    // FingerprintIdModeConfigTest rides this bump: the token folds the
    // roster era word (cachekey-v1-framing-nul), spelled
    // floatbytes → namesentinel → per-file-frames like its siblings.
    private const PARSER_VERSION = 'parser-v7-per-file-frames-framing-nul';

    /**
     * Source-hash memo: path => sha1 computed during this store's
     * lifetime. load() records the hash it compared; save() reuses it,
     * so a lookup-then-process-then-persist cycle hashes a source file
     * at most once (shell-009: save() used to sha1_file the source a
     * second time right after load() had done it). A stale memo entry
     * is harmless: the header it writes simply mismatches the next
     * run's fresh hash and misses.
     *
     * @var array<string,string>
     */
    private array $hashMemo = [];

    /**
     * once-S36: the load-time sweep runs at most once per store
     * instance (one directory pass per analysis run — PreprocessStage
     * holds exactly one of these).
     */
    private bool $gcSwept = false;

    public function __construct(
        private readonly string $cacheDir,
        private readonly string $configKey,
    ) {
        if ($this->cacheDir !== '') {
            $this->enforcePrivateCacheDir();
        }
    }

    /**
     * @param string|null $fileHash sha1 of the source's current contents
     *                              when the caller already holds one —
     *                              load() then skips its own sha1_file.
     * @return list<Block>|null  null on cache miss
     */
    public function load(string $filePath, ?string $fileHash = null): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $cacheFile = $this->cacheFor($filePath);

        // once-S36 (php-dup-finder-once-060): opportunistic prune, once
        // per store instance, running ONLY after the directory-trust
        // gate above has passed — pruning a directory the trust guard
        // refused would invert the posture into a write channel on
        // untrusted trees. The entry this read is about to consume is
        // protected, so a hit can never be stolen by its own sweep.
        $this->sweepOnce($cacheFile);

        if (!is_file($filePath)) {
            return null;
        }
        if (!is_file($cacheFile)) {
            return null;
        }

        // Bounded header read — the payload is only ever opened after
        // every gate below has passed.
        $prefix = @file_get_contents($cacheFile, false, null, 0, self::HEADER_READ_BYTES);
        if (!is_string($prefix)) {
            return null;
        }

        $header = self::parseHeader($prefix);
        if ($header === null) {
            return null;   // pre-S18 raw blob, malformed, or foreign file
        }
        [$meta, $payloadStart] = $header;

        // Whole-run staleness first: these two misses neither hash the
        // source nor touch the payload.
        if (($meta['parser_version'] ?? '') !== self::PARSER_VERSION) {
            return null;
        }
        if (($meta['config_key'] ?? '') !== $this->configKey) {
            return null;
        }

        $expected = $meta['file_hash'] ?? '';
        if (!self::isHex40($expected)) {
            return null;   // header cannot name a real snapshot
        }

        if ($fileHash !== null && self::isHex40($fileHash)) {
            $live = $fileHash;
        } else {
            $live = self::readSourceHash($filePath);
            if ($live === null) {
                return null;
            }
        }
        $this->hashMemo[$filePath] = $live;
        if ($live !== $expected) {
            return null;
        }

        // All metadata gates passed. shell-S44 (FUZZ-out[indexstore-framing]):
        // engine-S16 size admission on the payload leg, the same posture
        // CacheBlob::read() runs on the parse tier — refuse an oversized
        // tail by its STAT before allocating a single buffered byte. The
        // header window bounded the meta leg; nothing bounded the tail read,
        // so a short valid header followed by a multi-gigabyte payload was
        // slurped whole before unframe() rejected it. The ceiling is the
        // family's one truth (CacheBlob::MAX_BLOB_BYTES == the wire's
        // Framing::MAX_FRAME_BYTES, once-S166/UP-07), the refusal is an
        // ordinary miss (a tail's SIZE names no author — not a provable
        // forgery, so the shell-S12 refusal grammar is not reached), and an
        // honest snapshot past the cap degrades to a permanent cold miss —
        // never a false verdict — exactly the measurement-backed posture the
        // parse tier documented when it shipped. The stat/read race is the
        // blessed one: at worst it restores pre-step behavior, and
        // unframe() still owns every integrity verdict after buffering.
        // There is NO epoch event here: this step changes no byte the
        // writer emits, every existing snapshot replays identically, so
        // PARSER_VERSION stays 'parser-v6-namesentinel' under the very
        // no-re-bump rule shell-S18 recorded below — and the once-S64
        // roster-fold rider (FingerprintIdModeConfigTest inventory) is
        // provably untouched.
        $size = filesize($cacheFile);
        if ($size === false || $size - $payloadStart > CacheBlob::MAX_BLOB_BYTES) {
            return null;
        }

        // Read and decode the payload.
        $framed = @file_get_contents($cacheFile, false, null, $payloadStart);
        if (!is_string($framed)) {
            return null;
        }
        $blob = CacheBlob::unframe($framed);
        if ($blob === null) {
            return null;               // truncated or appended write → miss
        }

        // sh-27 (php-dup-finder-shell-029): this writer's payload is the
        // per-file block envelope the cold path framed — unwrap to the
        // serialized body and run the verbatim screen below. A payload
        // without the prefix under a live version line is the foreign
        // shape the shells forge for their pins; it stays on the exact
        // same chain (gate, decode, section guards, walk), so every
        // shell-S12/S19 refusal byte and the CacheLoadGate seam census
        // survive this epoch untouched — one added string step, zero
        // added gate calls.
        $inner = Framing::unwrapBlockFilePayload($blob);
        if ($inner !== null) {
            $blob = $inner;
        }

        // shell-S12 (php-dup-finder-shell-012): the class-header byte
        // gate — the same envelope WorkerPool::decodeFrame has run on
        // the wire since shell-S11. One C-speed pass over the raw
        // payload bytes names the first class header the allow-list
        // cannot vouch for; a payload it clears PROVABLY decodes with
        // no __PHP_Incomplete_Class anywhere (the serializer spells an
        // O:/C:/E: header for every instance it writes — every
        // incomplete originates from exactly one), so the shell-S19
        // graph walk below — measured at 2.13x the cost of the decode
        // it gates — runs only for flagged payloads. The gate mints no
        // verdict of its own: any doubt (an off-list name, a forged
        // framing, a SCAN_UNDECIDABLE sentinel) routes to the walk for
        // the baseline refusal, byte-identical to the pre-S12 path.
        // blockCacheClasses() returns one memoized list, so the gate's
        // flip-memo and the unserialize allow-list share array
        // identity on every load (the shell-034 build that made this
        // possible is why no local hoist is needed — and why the
        // SerializedClassAllowListTest lineage belt keeps its literal
        // `'allowed_classes' => SerializedClassAllowList::blockCacheClasses()`
        // spelling untouched).
        $suspect = SerializedClassAllowList::firstUnallowlistedClassHeader(
            $blob,
            SerializedClassAllowList::blockCacheClasses(),
        );

        $payload = @unserialize($blob, [
            'allowed_classes' => SerializedClassAllowList::blockCacheClasses(),
        ]);
        if (!is_array($payload)) {
            return null;
        }

        // once-S64 (php-dup-finder-once-073): a bare serialize([]) is
        // content-free — no poison can hide in zero bytes, and this
        // writer never emits the shape (save() always names its
        // section), so it is neither a serve candidate nor a proven
        // forgery. Ordinary miss: the run recomputes and the very next
        // save() overwrites the slot. This is the anti-DATA-005 arm —
        // an empty payload must never become a permanent HIT that
        // hides the file, and symmetrically a content-free slot is
        // too little to justify a permanent exit-1. A payload that
        // does carry bytes yet violates the envelope contract stays a
        // loud refusal below.
        if ($payload === []) {
            return null;
        }

        // shell-S19 (finding shell-031): payload shape guards. Every
        // header gate has passed, so a payload violating the writer's
        // contract here is provably not this build's output — either
        // tampered or the product of a broken build. Serving it
        // corrupts the run; silently missing it launders a planted
        // poison past the very check that should have caught it. The
        // honest answer is loud: a \RuntimeException whose message
        // starts with `phpdup:` reaches the CLI as an exit-1 refusal
        // (pre-S19 the flat screen let both repro shapes slip through
        // and the pipeline died mid-serve with an exit-255 TypeError).
        $blocks = $payload['blocks'] ?? null;
        if ($blocks === null) {
            throw self::corrupt('the payload carries no "blocks" section', $cacheFile);
        }
        if (!is_array($blocks)) {
            throw self::corrupt(sprintf('the "blocks" section is %s, not a list', get_debug_type($blocks)), $cacheFile);
        }

        // sh-02 (php-dup-finder-shell-002): the zero-block witness arm.
        // A legitimately-empty snapshot (a file that parsed clean and
        // extracted nothing) is a POSITIVE hit — save() stamped the
        // header witness below — and ends the forever-miss loop the
        // finding named. An empty list WITHOUT the witness is the
        // unfinished/forged shape and stays a miss (recompute, re-save,
        // self-heal); this is the arm's anti-DATA-005 half, the bare
        // content-free payload above being the other. Serving the hit
        // still ran every gate load() has always run: trust guard,
        // parser_version/config_key/file_hash fingerprints, framing,
        // size ceiling, allow-list decode and shape walk.
        if ($blocks === [] && ($meta['zero_blocks'] ?? '') !== '1') {
            return null;
        }

        // shell-S19's graph screen, now reached only for payloads the
        // S12 header gate could not clear (see the gate note above the
        // decode): every header it saw is allow-listed AND resolvable,
        // so the walk could only have found nothing. Flagged payloads
        // keep the baseline chain verbatim — the walk, not the gate,
        // owns the verdict.
        if ($suspect !== null) {
            $poison = self::findIncompleteClass($payload);
            if ($poison === self::SCAN_UNRESOLVED) {
                // Not provably poison — fall back to miss semantics. An
                // honest cache just pays a recompute; a poison of this
                // shape (over-budget graph) cannot be served either way.
                return null;
            }
            if ($poison !== null) {
                throw self::corrupt(
                    sprintf('a "%s" object hides inside the decoded graph — no writer of this format ever serializes it', $poison),
                    $cacheFile,
                );
            }
        }

        foreach ($blocks as $position => $block) {
            if (!$block instanceof Block) {
                throw self::corrupt(
                    sprintf('block #%d is %s, not a Block snapshot', $position, get_debug_type($block)),
                    $cacheFile,
                );
            }
        }

        // once-S36: touch-on-hit. The sweep keys dormancy off mtime, so
        // every replayed entry renews its use witness and stays out of
        // reach for another full horizon; a refused touch is silent
        // like every other cache leg.
        @touch($cacheFile);

        return array_values($blocks);
    }

    /**
     * shell-S13 (leg B, php-dup-finder-shell-011): the blob-free prefix
     * of {@see load()} as a scalar verdict, so the warm-replay split can
     * run forked while the parent keeps the decode legs to itself.
     *
     * The gate order is load()'s own, line for line, through the hash
     * compare, and EVERY arm below returns the miss load() itself returns
     * before it would read the payload: no throw site lives in this
     * prefix — the corrupt()/gate/walk refusals are all reachable only
     * AFTER file_hash matches, and a matching file is answered 'hit' with
     * a seed, never 'cold'. A 'cold' verdict therefore can never launder
     * a refusal: the caller that skips load() on 'cold' skips a provably
     * miss-only path (finding shell-011's CRITICAL class is closed by
     * construction, not by a surface test).
     *
     * This is a MIRROR of load()'s prefix, not a splice: load() is the
     * refusal grammar's most-pinned method and the parallel win does not
     * justify cutting through its legs. Drift is fail-cold by
     * construction — the PARSER_VERSION pin means a future format change
     * turns every unknown header into a definitive miss, and the probe
     * vs load parity is pinned arm-to-arm by
     * tests/Unit/Pipeline/Stages/PreprocessStageWarmForkTest.php.
     *
     * @return array{v:'cold'}|array{v:'hit',hash:string,size:int,mtime:int}
     */
    public function probe(string $filePath): array
    {
        if (!$this->isEnabled()) {
            return ['v' => 'cold'];
        }

        $cacheFile = $this->cacheFor($filePath);

        // once-S36's hook stays alive for probe-only runs: the sweep is
        // per store instance, so a forked child that only ever probes
        // still performs the horizon prune exactly as load() would
        // (prunable-only, @-guarded, idempotent across children).
        $this->sweepOnce($cacheFile);

        if (!is_file($filePath)) {
            return ['v' => 'cold'];
        }
        if (!is_file($cacheFile)) {
            return ['v' => 'cold'];
        }

        $prefix = @file_get_contents($cacheFile, false, null, 0, self::HEADER_READ_BYTES);
        if (!is_string($prefix)) {
            return ['v' => 'cold'];
        }

        $header = self::parseHeader($prefix);
        if ($header === null) {
            return ['v' => 'cold'];   // malformed header is a miss, never an error
        }
        [$meta] = $header;

        if (($meta['parser_version'] ?? '') !== self::PARSER_VERSION) {
            return ['v' => 'cold'];
        }
        if (($meta['config_key'] ?? '') !== $this->configKey) {
            return ['v' => 'cold'];
        }

        $expected = $meta['file_hash'] ?? '';
        if (!self::isHex40($expected)) {
            return ['v' => 'cold'];
        }

        $live = self::readSourceHash($filePath);
        if ($live === null) {
            return ['v' => 'cold'];
        }
        if ($live !== $expected) {
            return ['v' => 'cold'];
        }

        // Hash matched — this is load()'s serve candidate. The stat
        // snapshot lets the parent replay load() with the probe's fresh
        // hash ONLY while size+mtime are untouched (the seed must not
        // outlive a source edit beyond stat granularity).
        $stat = @stat($filePath);
        if ($stat === false) {
            return ['v' => 'cold'];
        }

        return ['v' => 'hit', 'hash' => $live, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
    }

    /**
     * shell-S13 (leg B) cheap cold signal: could load() MISS because the
     * source was edited after this snapshot was written or hit-touched?
     * True when the snapshot is absent, unreadable, or older than the
     * source's mtime. Pure stat()s - no hashing, no payload read.
     *
     * This is a lane-picker, never a verdict: mtime equality (same-second
     * writes) and content-equal re-touches both report fresh/false here and
     * the caller just takes the historic serial walk, whose load() remains
     * the only authority. A false can cost a re-walked prefix; it can never
     * cost correctness.
     */
    public function mtimeSuggestsStale(string $filePath): bool
    {
        $sourceMtime = @filemtime($filePath);
        if ($sourceMtime === false) {
            return true;          // vanished: load() will miss
        }

        $snapshotMtime = @filemtime($this->cacheFor($filePath));
        if ($snapshotMtime === false) {
            return true;        // no snapshot to serve
        }

        return $sourceMtime > $snapshotMtime;
    }

    /**
     * Persist a snapshot.
     *
     * @param list<Block> $blocks
     * @param string|null $fileHash sha1 of the source's current contents
     *                              when the caller already holds one (a
     *                              load() on this same store instance also
     *                              memoizes its hash for reuse here). Only
     *                              a save() with neither a caller hash nor
     *                              a memo hash performs a sha1_file — one
     *                              hash per file per run at the latest
     *                              (shell-009).
     */
    public function save(string $filePath, array $blocks, ?string $fileHash = null): void
    {
        try {
            $blob = Framing::encodeBlockFilePayload($blocks);
        } catch (\Throwable) {
            return;   // unserializable shape → cache nothing, re-process next run
        }
        $this->saveBlob($filePath, $blob, $blocks, $fileHash);
    }

    /**
     * sh-27 (php-dup-finder-shell-029): accept-validate-persist. The
     * cold path's received bytes ARE the payload — the store screens
     * them instead of re-serializing what it already holds, so the
     * block graph is serialized exactly once per file (in the worker,
     * or once in save()'s mint leg for legacy callers) and neither
     * serialized nor unserialized again on the store path.
     *
     * The accept screen runs the shell-S12 byte gate on the RECEIVED
     * bytes; any doubt walks the caller's decoded twin with the
     * shell-S19 walk, and every refusal speaks the corrupt() grammar
     * verbatim. A live-graph twin (a legacy save() caller) cannot hold
     * incomplete markers — the load() re-screen stays the security
     * boundary for that shape, belt-and-suspenders with byte-identical
     * text. Envelope bytes the accept screen refuses never reach disk.
     *
     * @param list<Block> $blocks  the decoded twin of $blob — same file,
     *                             same order; only its walk is consulted
     * @param string|null $fileHash sha1 the caller already holds (same
     *                              memo posture as save(), shell-009)
     */
    public function saveBlob(string $filePath, string $blob, array $blocks, ?string $fileHash = null): void
    {
        if (!$this->isEnabled() || !is_file($filePath)) {
            return;
        }

        if ($fileHash !== null && self::isHex40($fileHash)) {
            $sha = $fileHash;
        } else {
            $sha = $this->hashMemo[$filePath] ?? self::readSourceHash($filePath);
            if ($sha === null) {
                return;
            }
        }
        $this->hashMemo[$filePath] = $sha;

        $cacheFile = $this->cacheFor($filePath);

        if (!Framing::isBlockFilePayload($blob)) {
            throw self::corrupt(
                'a per-file block envelope is the only shape this writer persists — the received bytes carry no prefix',
                $cacheFile,
            );
        }
        $suspect = SerializedClassAllowList::firstUnallowlistedClassHeader(
            $blob,
            SerializedClassAllowList::blockCacheClasses(),
        );
        if ($suspect !== null) {
            $poison = self::findIncompleteClass($blocks);
            if ($poison === self::SCAN_UNRESOLVED) {
                // A twin the walk cannot render a verdict on (a cycle
                // outspending the edge budget). The historic writer
                // persisted unchecked bytes and the LOAD arm owned the
                // verdict — that posture is kept: a live twin without
                // decoded __PHP_Incomplete_Class nodes cannot name a
                // poison the envelope bytes do not actually carry (the
                // cyclic-framing pin proves it), and the load-side
                // gate+walk re-screens these exact bytes on every read.
                // Only a NAMED poison is refused at the door.
                $poison = null;
            }
            if ($poison !== null) {
                throw self::corrupt(
                    sprintf('a "%s" object hides inside the decoded graph — no writer of this format ever serializes it', $poison),
                    $cacheFile,
                );
            }
        }

        $header = [
            'file_hash'       => $sha,
            'parser_version'  => self::PARSER_VERSION,
            'config_key'      => $this->configKey,
            // once-S36 (php-dup-finder-once-060): the source-path claim
            // that lets the load-time sweep decide an aged entry's
            // liveness. base64 because a raw path may carry the colon
            // the header splits on — or worse, a newline that would
            // break the bounded header parse itself — and the strict
            // base64 alphabet is header-safe by construction. Pre-S36
            // readers skip the unknown key exactly as the format note
            // promises, so no PARSER_VERSION bump: this is metadata,
            // not a semantics change (entries it cannot name still
            // miss-and-resave into the claim, once).
            'source_path_b64' => base64_encode($filePath),
        ];
        if ($blocks === []) {
            // sh-02 (php-dup-finder-shell-002): the witness stamp for a
            // positive zero-block snapshot. load() serves the empty
            // section ONLY behind this line, so the flag is what tells a
            // file that legitimately has no blocks apart from an
            // unfinished or forged empty entry (which stays a miss).
            // Additive key: pre-sh-02 readers skip it as unknown, and
            // they never met an empty list from this writer — no epoch
            // bust (the shell-S18 no-re-bump rule again).
            $header['zero_blocks'] = '1';
        }
        $bytes = self::buildHeader($header) . CacheBlob::frame($blob);

        // once-S108 (php-dup-finder-once-230): the publish leg rides
        // the family's one tmp+rename+chmod home. The old direct
        // file_put_contents($cacheFile, ..., LOCK_EX) left the corrupt-
        // tail window OPEN: a crash between the truncate and the last
        // byte parked torn bytes at the trusted name, where the next
        // load met them as a permanent-looking poison candidate (the
        // header gate + framing refuse them, but every reader pays the
        // walk until a re-save heals it). tmp+rename closes the window
        // by construction: readers observe either the whole previous
        // snapshot or the whole new one; a refused publish strands only
        // a .tmp no sweep and no reader mistakes for an entry. The
        // shell-S19 LOCK_EX law (concurrent writers must never
        // interleave) is SUPERSEDED, not dropped: interleave is now
        // impossible at the inode level — two racing saves settle
        // last-rename-wins, each side a whole file. The mode leg stays
        // CacheBlob::lockMode (once-S89: the family's one counting
        // chmod venue, seam and aggregate warning included), now run on
        // the temp BEFORE publication — the entry never stands at its
        // final name under the umask mode (engine-025 geometry, which
        // the direct write could not offer).
        $outcome = AtomicFileWriter::writeTempAtomic(
            $cacheFile,
            $bytes,
            0o600,
            static fn (string $temp): bool => CacheBlob::lockMode($temp),
        );
        if (!$outcome->contentOk) {
            // once-S52: silent as before (a cache never aborts a run),
            // but counted into the family's one aggregate warning.
            CacheBlob::noteWriteFailure();
            return;
        }
    }

    /**
     * sh-27: the ONE screen for a per-file block envelope arriving on
     * the fork wire (and for any caller that holds received bytes and
     * needs the trusted block list). The pool's decodeFrame already
     * admitted the SCALAR row that carries this payload; the envelope
     * inside it — Block objects, which never rode the outer frame in
     * the old per-block regime — is screened HERE with the same chain
     * the load path runs: byte gate, allow-listed decode, section
     * guards, shell-S19 walk for any doubt the gate cannot clear.
     * Every refusal speaks the corrupt() grammar; the wire subject is
     * named by the source file the row belongs to.
     *
     * @return list<Block>
     */
    public static function decodeBlockFileBlob(mixed $bytes, string $context): array
    {
        $body = is_string($bytes) ? Framing::unwrapBlockFilePayload($bytes) : null;
        if ($body === null) {
            throw self::corrupt(
                'a per-file block envelope is the only shape this row type carries — the received bytes carry no prefix',
                $context,
            );
        }

        $suspect = SerializedClassAllowList::firstUnallowlistedClassHeader(
            $body,
            SerializedClassAllowList::blockCacheClasses(),
        );

        $payload = @unserialize($body, [
            'allowed_classes' => SerializedClassAllowList::blockCacheClasses(),
        ]);
        if (!is_array($payload)) {
            throw self::corrupt('the per-file block envelope failed to decode', $context);
        }

        $blocks = $payload['blocks'] ?? null;
        if ($blocks === null) {
            throw self::corrupt('the payload carries no "blocks" section', $context);
        }
        if (!is_array($blocks)) {
            throw self::corrupt(sprintf('the "blocks" section is %s, not a list', get_debug_type($blocks)), $context);
        }

        if ($suspect !== null) {
            $poison = self::findIncompleteClass($payload);
            if ($poison === self::SCAN_UNRESOLVED) {
                throw self::corrupt(
                    'the class-header byte gate could not clear this envelope AND the decoded graph exceeded the blocked-class scan budget — refusing to yield unchecked data',
                    $context,
                );
            }
            if ($poison !== null) {
                throw self::corrupt(
                    sprintf('a "%s" object hides inside the decoded graph — no writer of this format ever serializes it', $poison),
                    $context,
                );
            }
        }

        foreach ($blocks as $position => $block) {
            if (!$block instanceof Block) {
                throw self::corrupt(
                    sprintf('block #%d is %s, not a Block snapshot', $position, get_debug_type($block)),
                    $context,
                );
            }
        }

        return array_values($blocks);
    }

    /**
     * once-S92 (php-dup-finder-once-201): sha1 of the source's current
     * contents with the failure diagnostic CONTAINED.
     *
     * A bare sha1_file() emits a raw E_WARNING when the read fails — the
     * dirty-worktree case where an admitted file loses readability (or
     * falls off a broken mount) between the is_file() admission above
     * and this hash: stat succeeds on the directory's traverse bit alone,
     * the open does not. Under a displaying SAPI that warning text lands
     * on stdout, and the streams this tool emits (JSON, Prometheus,
     * checkstyle, SARIF) are machine-parsed — one warning line there is a
     * corrupt document, not a note.
     *
     * The scoped handler consumes the diagnostic itself (return true =
     * handled), the same posture the @-guarded fs calls in this class
     * take toward their own failures, but independent of error_reporting,
     * @-suppression nuance, or whichever handler the host process — or a
     * test framework — happens to have installed. A failed hash stays
     * exactly what it was: an ordinary miss in load(), an unwritten
     * snapshot in save().
     *
     * @return string|null the hash, or null when the file could not be read
     */
    private static function readSourceHash(string $path): ?string
    {
        set_error_handler(static fn (): bool => true);
        try {
            $hash = sha1_file($path);
        } finally {
            restore_error_handler();
        }

        return is_string($hash) ? $hash : null;
    }

    private function cacheFor(string $filePath): string
    {
        return $this->cacheDir . '/' . sha1($filePath) . '.idx';
    }

    /**
     * once-S36 (php-dup-finder-once-060): the once-per-instance
     * load-time sweep. Callers run behind the isEnabled() trust gate;
     * $protect names the entry the triggering read is about to consume.
     */
    private function sweepOnce(?string $protect): void
    {
        if ($this->gcSwept) {
            return;
        }
        $this->gcSwept = true;
        CacheGc::sweep($this->cacheDir, '*.idx', $this->agedEntryIsPrunable(...), $protect);
    }

    /**
     * The sweep's liveness witness, called only on entries already
     * past {@see CacheGc::HORIZON_DAYS} (mtime = last save or last
     * HIT touch, so aged means a full horizon of dormancy): true when
     * the entry can never serve another hit for this build.
     *
     * Arms, in the order a load() would have met them —
     *  - `clusters.idx` is the cluster store's slot, never this sweep's
     *    material (excluded by name, header untouched);
     *  - unreadable or unparseable header (pre-S18 raw blobs, torn
     *    bytes): load() misses on these forever — dead weight;
     *  - parser_version / config_key mismatch: the same two gates
     *    load() consults before anything else; failing them is a
     *    permanent miss, the definition of superseded;
     *  - a valid source_path_b64 whose sha1 reproduces this file's own
     *    name claims liveness honestly iff the source still exists —
     *    fingerprint-current AND path-live is the conservative KEEP
     *    (however old); path gone means the lookup key can never be
     *    requested again — the rename/delete orphan class the finding
     *    counted at 11,043;
     *  - no (or undecodable, or key-lying) path claim: a pre-S36 entry
     *    whose liveness the header cannot prove. Dormant for the whole
     *    horizon and unprovable, it sweeps once and the next visit
     *    re-saves it WITH the claim — a bounded one-time migration
     *    miss, never a wrong result.
     */
    private function agedEntryIsPrunable(string $cacheFile): bool
    {
        if (basename($cacheFile) === 'clusters.idx') {
            return false;
        }
        $prefix = @file_get_contents($cacheFile, false, null, 0, self::HEADER_READ_BYTES);
        if (!is_string($prefix)) {
            return true;
        }
        $header = self::parseHeader($prefix);
        if ($header === null) {
            return true;
        }
        [$meta] = $header;
        if (($meta['parser_version'] ?? '') !== self::PARSER_VERSION) {
            return true;
        }
        if (($meta['config_key'] ?? '') !== $this->configKey) {
            return true;
        }
        $encoded = $meta['source_path_b64'] ?? '';
        $claimed = $encoded !== '' ? base64_decode($encoded, true) : false;
        if (!is_string($claimed) || $claimed === '') {
            return true;
        }
        if (sha1($claimed) . '.idx' !== basename($cacheFile)) {
            return true;   // the claim does not belong to this key — untrustworthy, sweep
        }
        return !is_file($claimed);
    }

    /**
     * Parse the plain-text meta prefix of a framed cache file.
     *
     * @return array{0: array<string,string>, 1: int}|null  [meta, payload
     *         start offset], or null whenever the file is not a readable
     *         framed blob of this generation — wrong/absent magic (every
     *         pre-S18 raw-serialize blob lands here), a header that does
     *         not terminate, or a malformed line. A bad cache file is a
     *         miss, never an error.
     */
    private static function parseHeader(string $prefix): ?array
    {
        if (!str_starts_with($prefix, self::MAGIC . "\n")) {
            return null;
        }
        $bodyStart = strlen(self::MAGIC) + 1;
        $end = strpos($prefix, "\n\n", $bodyStart);
        if ($end === false) {
            return null;
        }

        $meta = [];
        foreach (explode("\n", substr($prefix, $bodyStart, $end - $bodyStart)) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                return null;
            }
            // Unknown keys are skipped so chain steps (shell-S30) can add
            // metadata without breaking this reader; duplicate keys: last wins.
            $meta[substr($line, 0, $colon)] = substr($line, $colon + 1);
        }
        return [$meta, $end + 2];
    }

    /** @param array<string,string> $fields */
    private static function buildHeader(array $fields): string
    {
        $lines = [self::MAGIC];
        foreach ($fields as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        return implode("\n", $lines) . "\n\n";
    }

    private static function isHex40(string $candidate): bool
    {
        return preg_match('/\A[0-9a-f]{40}\z/', $candidate) === 1;
    }

    /**
     * Bounded, cycle-safe walk of a decoded cache graph looking for the
     * one shape an honest payload cannot contain: a
     * `__PHP_Incomplete_Class` smuggled in at ANY depth by a class
     * outside the allow-list (finding shell-031 repro B hid a stdClass
     * inside a Cluster's `holes` slot — deeper than the flat pre-S19
     * screens could see).
     *
     * The walk itself is homed in {@see
     * SerializedClassAllowList::findIncompleteClass()} since shell-S11
     * (the plan names the allow-list class as the single shared
     * blocked-class screen; shell-S19 grew it here first, and S11's
     * hoist moved the body). This entry is kept so both framed
     * persistence classes — ClusterCache included — and every shell-S19
     * pin call the ONE implementation through one stable name with one
     * stable budget default.
     *
     * @param int $edgeBudget traversal cap; the public signature lets
     *                        the shape tests inject a small budget and
     *                        exercise the unresolved arm in
     *                        milliseconds. Production readers always
     *                        use the default.
     * @return null|string  null when the whole graph walked clean; the
     *                      smuggled class name on the first poison hit;
     *                      the SCAN_UNRESOLVED sentinel on budget-out.
     */
    public static function findIncompleteClass(mixed $root, int $edgeBudget = self::SHAPE_SCAN_EDGES): ?string
    {
        return SerializedClassAllowList::findIncompleteClass($root, $edgeBudget);
    }

    /**
     * The refusal template: name what is wrong, name the file, offer
     * the remedy. A \RuntimeException (code 0) so the CLI surfaces it
     * as a runtime error with exit 1 — the finding's whole complaint
     * was the opaque exit-255 TypeError this replaces.
     */
    private static function corrupt(string $detail, string $file): \RuntimeException
    {
        return new \RuntimeException(sprintf(
            "phpdup: refusing corrupt block-index cache entry \"%s\": %s. "
            . "The snapshot contradicts what this build's cache writer produces — "
            . 'delete the cache directory or rerun with --no-cache to rebuild it.',
            $file,
            $detail,
        ));
    }
}
