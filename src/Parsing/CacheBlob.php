<?php
declare(strict_types=1);

namespace Phpdup\Parsing;

use PhpParser\Node;
use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\Framing;

/**
 * Storage format and decode screening for the disk caches.
 *
 * {@see AstCache} and {@see TokenCache} hand-rolled the same
 * serialize/unserialize + file dance, and the hardening drifted apart
 * (engine-017 vs engine-018). This class is the single home for the
 * three shared invariants:
 *
 *  - **Length framing.** Every blob is written as `"<byte-length>:<payload>"`.
 *    The header pins the exact payload size, so a truncated or
 *    appended-to file fails the framing check and degrades to a cache
 *    miss — `unserialize()` itself happily ignores trailing bytes
 *    (engine-017b), framing closes that hole.
 *  - **Recursive decode screening.** A tampered blob whose disallowed
 *    class sits in a NESTED slot either raises a (catchable) TypeError
 *    inside `unserialize()` — typed properties, the SEC `nested.txt`
 *    shape — or decodes a `__PHP_Incomplete_Class` into an untyped slot
 *    where it would silently poison downstream hashing. The flat
 *    top-level scan both caches had only caught the second shape one
 *    level deep; {@see self::decode()} catches both (engine-017a), and
 *    since engine-S23b it screens the token stream's plain value
 *    objects the same way, so {@see TokenCache} reaches full parity
 *    (engine-018). The AST walk itself is bounded (engine-S04,
 *    E-FUZZ-01): a cyclic or over-shared poison graph spends an
 *    identity revisit or the edge budget and comes back as a cold
 *    miss — never a hang, never a "clean" verdict it did not earn.
 *    And since engine-006 the walk is fronted by the wire's class-
 *    header byte gate (shell-S11's
 *    {@see SerializedClassAllowList::firstUnallowlistedClassHeader()},
 *    doubt routed through the shared graph walk), so slots the
 *    declared-shape walk never enters — a Node's DYNAMIC properties —
 *    cannot smuggle an incomplete class through either.
 *    And since eng-11 (engine-020) the same bounded-walk doctrine fronts
 *    the gate on the WRITE side: {@see self::exceedsDepth()} carries a
 *    path-ancestor back-edge set AND the pushed-entry budget, so a
 *    hand-glued cycle — closing through node slots, or dodging the
 *    identity bookkeeping through a reference-cycled array — is refused
 *    as depth-exceeded instead of spinning the gate that exists to stop
 *    hostile shapes, while the shared-sentinel splices of legitimate
 *    --low-memory pooling walk through untouched.
 *  - **Private file mode.** Fresh dirs are 0700 and blobs are written
 *    0600: a cached AST embeds every string literal of the scanned
 *    source, so on a shared runner group-readable cache files leak
 *    secrets and enable cross-user poisoning (engine-020). Since
 *    engine-S23 (engine-025) the lockdown lands on a pid-scoped temp
 *    that is published by rename, so a blob is never visible at its
 *    final name under the umask mode, and a rewrite is atomic — a
 *    concurrent reader sees the old entry or the new one, never a torn
 *    frame.
 *  - **Counted write failures** (once-S52, php-dup-finder-once-120).
 *    A failed {@see self::write()} still returns false and the stores
 *    still answer it silently — "a cache must never abort a run" — but
 *    the swallow is no longer invisible: every false-returning disk
 *    write in the cache family (this method, plus the once-S108
 *    seam-published arms in IndexStore/ClusterCache) increments one
 *    process-wide counter the run reports ONCE as an aggregate scan
 *    note ({@see self::failureNote()}), never one note per entry. A
 *    permanently-cold cache — unwritable dir, full disk — ends the run
 *    telling the user, instead of silently re-parsing everything
 *    forever.
 *  - **Counted mode failures** (once-S89, php-dup-finder-once-198).
 *    The blob-mode legs join that same counter through
 *    {@see self::lockMode()}: every cache-family write locks the entry
 *    to 0600, and a refused `@chmod` — the bytes landed but the
 *    privacy leg did not, so the blob can sit 0644 on a umask-zero
 *    fs — is no more silent than a refused write. One venue, one
 *    aggregate warning; the run still never aborts on a cache leg.
 *    Since once-S108 the publishes themselves ride
 *    {@see AtomicFileWriter::writeTempAtomic()} with THIS venue's
 *    {@see self::lockMode()} as the mode leg, so the chmod primitive
 *    and its counting seam stay one home for the whole family.
 *  - **Size admission before buffering** (engine-S16, engine-018).
 *    {@see self::read()} refuses a file whose `filesize()` exceeds the
 *    shared frame ceiling {@see self::MAX_BLOB_BYTES} before allocating
 *    a single byte of it — mirroring how `Framing` refuses an announced
 *    length before buffering a payload. A planted multi-gigabyte blob
 *    is a stat-and-refuse, never an OOM-abort of the screening path.
 */
final class CacheBlob
{
    /**
     * Cache write-path failures in this process since the last reset.
     *
     * Covers BOTH legs of a cache write: the content leg (a false-
     * returning disk write, once-S52) and the privacy leg (a refused
     * mode lockdown on a blob that landed, once-S89). Process-wide by
     * design, like the engine-006 trust gate in
     * {@see AstCache}: the four stores are constructed at too many
     * seams (workers, stages, library callers) for a per-instance
     * tally to answer "did ANY write land this run". Under true-fork
     * workers each process counts its own failures; the aggregate
     * note is per process (cross-fork propagation is a named rider).
     */
    private static int $writeFailures = 0;
    /**
     * Node-nesting depth beyond which caching is refused.
     *
     * `serialize()` recurses over the object graph and PHP 8.3 raises a
     * stack-guard Error somewhere around a 3k-4k node chain (measured:
     * 2001 levels serialize fine, 4001 do not). Real-world parsed code
     * sits orders of magnitude below that (max observed over the whole
     * nikic/php-parser library: 23 levels), so 1000 keeps every honest
     * file cacheable while never entering the crash zone.
     */
    public const MAX_DEPTH = 1000;

    /**
     * Ceiling for one cache blob this class will buffer on read, in bytes.
     *
     * engine-S16 (engine-018): the number is deliberately NOT a local
     * invention — it names {@see Framing::MAX_FRAME_BYTES}, the same
     * ceiling the forked-wire drain enforces before buffering an
     * announced length (once-S166/UP-07's one-truth doctrine applied to
     * the disk side). The margin is real, not assumed: the largest
     * honest AST payload measured over this repo's src/ plus the whole
     * nikic/php-parser library is ~10.5 MiB (the Php8.php grammar table),
     * so no corpus file reaches the cap today. A hypothetical blob past
     * the cap degrades to a permanent cold miss — never a false hit,
     * never an OOM — and a write-side twin of this gate is the place to
     * make the posture symmetric if honest giants ever appear. The
     * alternative reading, accepting it, means allocating the file's
     * gigabytes just to let {@see self::unframe()} reject the shape.
     */
    public const MAX_BLOB_BYTES = Framing::MAX_FRAME_BYTES;

    /**
     * Edge budget for the {@see self::isCleanTree()} decode walk
     * (engine-S04, engine-003/E-FUZZ-01): the cycle guard's companion —
     * a poison graph that dodges the identity set by growing instead of
     * closing must still hit a bounded refusal, never an unbounded spin.
     *
     * Deliberately NOT a local invention: it names the one shape-scan
     * budget the framed stores already spend on their side of the same
     * allow-list ({@see SerializedClassAllowList::SHAPE_SCAN_EDGES},
     * canonically homed beside the walk it gates). The ceiling is
     * unreachable by construction on this venue: every admitted blob is
     * already size-screened at {@see self::MAX_BLOB_BYTES}, and each
     * walkable edge costs more serialized bytes than the budget times
     * the cap allows, so an honest payload under the cap cannot spend
     * five million edges. Budget-out is therefore always a pathological
     * or hostile graph — and the walk answers it FALSE (cold miss),
     * never "clean" (same doctrine as the stores' SCAN_UNRESOLVED arm:
     * an unchecked remainder is not a passed inspection).
     */
    private const CLEAN_TREE_EDGES = SerializedClassAllowList::SHAPE_SCAN_EDGES;

    /**
     * Pushed-entry budget for the {@see self::exceedsDepth()} WRITE-side
     * gate (engine-020, eng-11): the exact companion the decode walk
     * above already spends — a poison graph that dodges the identity
     * set by growing instead of closing (a cycle that closes through a
     * REFERENCE-CYCLED ARRAY never revisits a node identity, and the
     * array branch never raises the level, so no depth cap can ever
     * catch it) must still hit a bounded refusal, never an unbounded
     * spin. Same one-truth doctrine as {@see self::CLEAN_TREE_EDGES}:
     * the number is the family shape-scan budget
     * ({@see SerializedClassAllowList::SHAPE_SCAN_EDGES}), and budget-
     * out here answers TRUE — the same fail-closed "depth exceeded"
     * every caller already speaks (at worst one cold miss / one loud
     * pre-flight refusal; an honest parsed tree is orders of magnitude
     * under five million edges).
     */
    private const DEPTH_GATE_EDGES = SerializedClassAllowList::SHAPE_SCAN_EDGES;

    private function __construct()
    {
    }

    public static function frame(string $payload): string
    {
        return strlen($payload) . ':' . $payload;
    }

    /**
     * Unwrap a framed payload.
     *
     * @return string|null the payload, or null when the file does not
     *                      match its own length header exactly
     */
    public static function unframe(string $blob): ?string
    {
        $colon = strpos($blob, ':');
        if ($colon === false) {
            return null;
        }
        $header = substr($blob, 0, $colon);
        if ($header === '' || !ctype_digit($header)) {
            return null;
        }
        $start = $colon + 1;
        if (strlen($blob) - $start !== (int)$header) {
            return null;
        }
        return substr($blob, $start);
    }

    /**
     * Write a framed payload atomically, published at owner-only mode.
     *
     * engine-S23 (engine-025): the bytes land on a pid-scoped temp name
     * beside the target, take their 0600 lockdown through
     * {@see self::lockMode()} while still invisible under the final
     * name, and are published by one rename. The previous shape created
     * the final file at the umask mode and tightened it after — a
     * create-then-tighten window in which a shared-runner peer could
     * read a blob that was meant to be private — and it rewrote an
     * existing entry in place, so a reader racing a refresh could open
     * the truncate-then-fill middle and unframe a torn blob to null.
     * tmp+chmod+rename closes both: a concurrent reader on the target
     * path resolves the old inode or the new one, never a half state,
     * and a second write replaces the entry without ever reopening it
     * (even over a destination mode that would refuse an in-place
     * write).
     *
     * once-S108 (php-dup-finder-once-230): the mechanism now rides the
     * family's one shared home, {@see AtomicFileWriter::writeTempAtomic()}
     * — the exclusive-claim/fsync-free publish of a framed payload with
     * the mode leg still executed by {@see self::lockMode()} (passed as
     * the leg callable), so the once-S89 counting, the test seam, and
     * "one chmod venue for the disk-cache family" all stay exactly
     * where the S89 pins read them. The tmp name gains a random suffix
     * (two publishers of one key can no longer even race on the temp);
     * the '.tmp' tail is unchanged for the once-S36 sweeps.
     *
     * The bool contract is unchanged: false = the entry did not land
     * (temp write or rename refused — both counted per once-S52); a
     * refused mode lockdown stays true (the bytes did land) and is
     * counted per once-S89. Every failure path unlinks its temp, so a
     * refused write leaves no `.<pid>.tmp` litter behind.
     */
    public static function write(string $file, string $payload): bool
    {
        $result = AtomicFileWriter::writeTempAtomic(
            $file,
            self::frame($payload),
            0o600,
            // once-S89: the mode leg rides the shared lockdown venue —
            // a refused chmod counted, never silent — and it runs on
            // the temp BEFORE publication, which is exactly the window
            // engine-025 closes. lockMode owns its own counting, so the
            // venue result below answers only the content question.
            static fn (string $temp): bool => self::lockMode($temp),
        );
        if (!$result->contentOk) {
            // once-S52: the false return stays the caller's business,
            // but the swallow is counted — see self::$writeFailures.
            self::noteWriteFailure();
            return false;
        }
        return true;
    }

    /**
     * @var (callable(string): bool)|null
     *
     * Test seam replacing the chmod syscall inside {@see self::lockMode()}
     * (the HistoryCache::$postWriteProbe pattern: production never
     * installs it, null = the leg runs the real chmod). A refused chmod
     * is otherwise unforceable without another uid or a hostile mount,
     * and the acceptance geometry — "the suppression routes to f120's
     * counter" — must be drivable through EVERY family call site.
     *
     * @internal
     */
    public static $chmodSeam = null;

    /**
     * Lock a freshly written cache blob down to owner-only 0600.
     *
     * The one spelling of the privacy leg for the whole disk-cache
     * family (once-S89): {@see self::write()} — since engine-S23 itself
     * a tmp-before-rename arm — the hand-rolled framed arms of
     * IndexStore/ClusterCache, and the tmp-before-rename arms of
     * LlmPackCache/HistoryCache all land their blobs through here.
     * A refused chmod does not abort anything — a cache must never
     * break a run, and the bytes did land — but it can leave the entry
     * group/world-readable, exactly the leak the 0600 posture exists
     * to close (engine-020). That failure is counted into the same
     * process-wide tally as a refused write (once-S52, once-120) and
     * surfaces in the run's one aggregate {@see self::failureNote()}:
     * a blob silently sitting 0644 on a shared runner was invisible.
     *
     * @return bool whether the mode landed (callers keep their own
     *              success verdict — the count is the signal here)
     */
    public static function lockMode(string $file): bool
    {
        $seam = self::$chmodSeam;
        $ok = $seam !== null ? $seam($file) : @chmod($file, 0o600);
        if (!$ok) {
            self::noteWriteFailure();
        }
        return $ok;
    }

    /**
     * Record one failed cache write (the shared counter venue).
     *
     * Called by {@see self::write()} and {@see self::lockMode()}, and —
     * since once-S108 homed the five store writers on
     * {@see AtomicFileWriter} — by the publish legs of IndexStore and
     * ClusterCache, which pass their mode leg through this class so the
     * one family counter keeps answering "did ANY write land".
     * Failures count; they never throw.
     */
    public static function noteWriteFailure(): void
    {
        self::$writeFailures++;
    }

    /** How many cache writes have failed in this process since the reset. */
    public static function writeFailures(): int
    {
        return self::$writeFailures;
    }

    /**
     * The run's aggregate warning, or null when every write landed.
     *
     * ONE note per drain regardless of how many entries failed — the
     * per-entry swallow must never resurface as per-entry noise. The
     * count-phrase honours the house grammar law (CountPhrase, the
     * once-120 U-11 doctrine): a lone offender reads "1 cache write
     * failed", never "1 cache writes failed". The clause names both
     * failure shapes the one counter mixes (once-S89): entries that
     * did not persist, and entries that persisted WITHOUT locking down
     * to owner-only mode. Since E-03 the promise is kept: ReportStage
     * drains this into the run's scan-note channel (one aggregate row
     * on summary.scan_notes + the console census line) at the report-
     * tail JOIN — immediately before the Report carrier is built, AFTER
     * the opt-in --history sidecar arm (whose HistoryCache publishes
     * count into this tally and must speak in the SAME cycle, E-03 r1).
     * Two lanes are named NON-drainers rather than silently claimed:
     * the serve tier's four-stage PipelineFactory::analysisPipeline has
     * no ReportStage at all, and `phpdup audit` mints counted
     * LlmPackCache failures through AuditCommand AFTER the pipeline
     * returned — each a named rider, never a false "already drained".
     * {@see self::resetWriteFailures()} draws the run
     * boundary in long-lived processes.
     */
    public static function failureNote(): ?string
    {
        if (self::$writeFailures === 0) {
            return null;
        }
        return sprintf(
            '%d cache %s failed — the disk cache is not persisting, or a blob landed without its owner-only 0600 lockdown (check cache dir writability, filesystem permission support and free disk space)',
            self::$writeFailures,
            self::$writeFailures === 1 ? 'write' : 'writes',
        );
    }

    /**
     * Draw the run boundary for the failure counter.
     *
     * @internal ReportStage's E-03 drain calls this right after the
     *           aggregate note lands on the channel, so a long-lived
     *           process that re-enters the report tail counts each
     *           cycle's failures once (never a stale aggregate re-spoken
     *           with a grown number). Tests isolate the process-wide
     *           static with it too. A one-shot CLI process never needs
     *           it beyond that drain — the counter dies with the
     *           process.
     */
    public static function resetWriteFailures(): void
    {
        self::$writeFailures = 0;
    }

    /**
     * Read a file and unwrap its frame; null on any missing/unframable
     * blob.
     *
     * engine-S16 (engine-018): admission happens on the STAT, before
     * any allocation — a planted giant blob is refused by its
     * `filesize()`, never buffered. This mirrors the wire posture
     * (Framing refuses an announced length before buffering payload);
     * the residual path-API race (a swap between stat and read) can at
     * worst restore the pre-step behavior, and an unstatable file fails
     * closed to a miss like any other absent blob.
     */
    public static function read(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $size = filesize($file);
        if ($size === false || $size > self::MAX_BLOB_BYTES) {
            return null;
        }
        $blob = @file_get_contents($file);
        if ($blob === false) {
            return null;
        }
        return self::unframe($blob);
    }

    /**
     * Decode a payload into a list of $elementClass instances, refusing
     * anything that does not survive screening.
     *
     * Every rejection path degrades to null (a cache miss) rather than
     * an exception — a corrupted or forged cache must never abort a run.
     *
     * **Wire-parity byte gate** (engine-006, eng-10): every class header
     * the payload spells is named BEFORE the decode by
     * {@see SerializedClassAllowList::firstUnallowlistedClassHeader()}
     * (the shell-S11 gate the WIRE shipped and shell-S12 extended to
     * the two framed stores — this closes the family's last unscreened
     * unserialize). The element walks below follow the DECLARED shape:
     * {@see self::isCleanTree()} expands `getSubNodeNames()` and the
     * attributes accessor, so a disallowed class smuggled into a Node's
     * DYNAMIC property slot decoded into an `__PHP_Incomplete_Class`
     * and passed the whole walk blind. A gate-clean payload provably
     * contains no incomplete anywhere — every one originates from
     * exactly one `O:`/`C:`/`E:` header — and doubt (an off-list name,
     * a forged framing, lookalike bait inside string data, an
     * unresolvable-allowed class) routes through the shared graph walk
     * {@see SerializedClassAllowList::findIncompleteClass()}, which
     * expands EVERY public slot, dynamic included. The gate mints no
     * verdict of its own: the walk decides, bait still serves (a
     * refusal would void every honest cache whose AST carries
     * serialized-lookalike literals), and its budget-out sentinel is
     * "not provably clean" — either doubt outcome that fails the walk
     * degrades to a cold miss like every other refusal here.
     *
     * Element screening follows the element's nature: {@see Node}
     * elements get the full recursive tree walk; any other admitted
     * element (the token-stream caches' plain value objects) must prove
     * every restored property null-or-scalar, so a class smuggled into
     * a declared or dynamic slot fails closed the same way (engine-018).
     * The restored payload must additionally be a LIST — forged string
     * or sparse-integer keys are refused even when every element screens
     * clean, making the `list<T>` return an enforced fact rather than a
     * promise position-addressed consumers could be harmed by (engine-S23b r1 N-1).
     *
     * @template T of object
     * @param list<class-string> $allowedClasses
     * @param class-string<T> $elementClass
     * @return list<T>|null
     */
    public static function decode(string $payload, array $allowedClasses, string $elementClass): ?array
    {
        // engine-006: the C-speed header pass runs over the raw bytes
        // BEFORE the decode it gates — same envelope contract as
        // WorkerPool::decodeFrame() and the two framed stores, so
        // AstCache/TokenCache reach parity with the rest of the family.
        $suspect = SerializedClassAllowList::firstUnallowlistedClassHeader($payload, $allowedClasses);
        try {
            $data = @unserialize($payload, ['allowed_classes' => $allowedClasses]);
        } catch (\Throwable) {
            // Nested disallowed class in a typed slot: unserialize raises
            // "Cannot assign __PHP_Incomplete_Class to property ..." mid-decode.
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        // The list<T> return is enforced, not just promised: position-
        // addressed consumers must never receive a forged map whose
        // elements all screen clean (engine-S23b r1 N-1).
        if (!array_is_list($data)) {
            return null;
        }
        if ($suspect !== null
            && SerializedClassAllowList::findIncompleteClass($data) !== null
        ) {
            // Doubt routed, verdict rendered: the walk names the smuggle
            // (a poisoned slot — including the dynamic ones the element
            // walks never enter) or returns SCAN_UNRESOLVED (an
            // inspection that did not finish). Either way the entry is
            // not provably clean: cold miss, re-parse rebuilds it honest.
            return null;
        }
        foreach ($data as $element) {
            if (!$element instanceof $elementClass) {
                return null;
            }
            if ($element instanceof Node) {
                if (!self::isCleanTree($element)) {
                    return null;
                }
            } elseif (!self::isScalarOnlyLeaf($element)) {
                return null;
            }
        }
        return $data;
    }

    /**
     * True when every property of a plain value object is null-or-scalar.
     *
     * Shared leaf rule for the object shapes that ride the caches without
     * being Nodes: comment attributes on an AST, and every element of a
     * cached token stream. The cast exposes undeclared (dynamically
     * restored) properties too, which is exactly the slot a hostile blob
     * smuggles through when all declared properties are typed scalars.
     */
    public static function isScalarOnlyLeaf(object $value): bool
    {
        foreach ((array)$value as $leaf) {
            if ($leaf !== null && !is_scalar($leaf)) {
                return false;
            }
        }
        return true;
    }

    /**
     * True when every slot of a decoded AST holds null, a scalar, an
     * array of the same, another real Node, or a real PhpParser comment
     * carrying only null-or-scalar properties of its own.
     *
     * `__PHP_Incomplete_Class` — and any other object that is neither a
     * Node nor a Comment, sneaking through an untyped array or attribute
     * slot — fails the walk. Iterative on purpose: a hostile blob must
     * not be able to blow the stack of the checker that is supposed to
     * survive it.
     *
     * engine-S04 (engine-003, E-FUZZ-01): the walk is also CYCLE-SAFE.
     * Before this step a blob whose object graph closed on itself
     * (`serialize()` stores the back-edge as an `R:` reference, so a
     * poisoned cache entry can decode a self-cycle) spun the stack
     * forever — the cache DECODE path, which must be the most defensive
     * code in the pipeline, hung on hostile bytes it was about to
     * reject. Two bounded arms now decide every non-honest graph:
     *
     *  - an `spl_object_id` seen-set: an AST an honest writer produced
     *    is an object TREE (php-parser mints fresh nodes per slot, and
     *    {@see self::exceedsDepth()} refused deep chains on the write
     *    side), so any identity REVISIT — a closing cycle or a shared
     *    alias — is refused as a screening failure. The refusal
     *    direction is the safe one: the entry degrades to a cold miss
     *    and the re-parse rebuilds identical semantics, never poisoned
     *    data;
     *  - the {@see self::CLEAN_TREE_EDGES} pushed-edge budget, mirroring
     *    {@see SerializedClassAllowList::findIncompleteClass()} /
     *    `IndexStore::SHAPE_SCAN_EDGES`: a graph that somehow outruns
     *    the identity bookkeeping is stopped mid-walk, and budget-out
     *    returns FALSE — an incomplete inspection is never "clean".
     *
     * @param int $edgeBudget traversal cap; the public signature lets
     *                        the shape tests inject a small budget and
     *                        exercise the refusal arm in microseconds.
     *                        Production readers always use the default.
     */
    public static function isCleanTree(Node $root, int $edgeBudget = self::CLEAN_TREE_EDGES): bool
    {
        $stack = [$root];
        /** @var array<int,true> $seen walked object identities */
        $seen = [];
        $edges = 0;
        while ($stack !== []) {
            $value = array_pop($stack);
            if ($value === null || is_scalar($value)) {
                continue;
            }
            if ($value instanceof Node) {
                $id = spl_object_id($value);
                if (isset($seen[$id])) {
                    return false; // cycle/alias: cold miss, never hang
                }
                $seen[$id] = true;
                foreach ($value->getSubNodeNames() as $name) {
                    if (++$edges > $edgeBudget) {
                        return false; // budget-out is a screening failure
                    }
                    $stack[] = $value->$name;
                }
                // Attributes are not a sub-node list — a forged blob can
                // hide there, so the screen walks them too (engine-S23a r1 M-1).
                foreach ($value->getAttributes() as $attrValue) {
                    if (++$edges > $edgeBudget) {
                        return false;
                    }
                    $stack[] = $attrValue;
                }
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (++$edges > $edgeBudget) {
                        return false;
                    }
                    $stack[] = $item;
                }
                continue;
            }
            if ($value instanceof \PhpParser\Comment) {
                $id = spl_object_id($value);
                if (isset($seen[$id])) {
                    return false; // same identity law on the leaf objects
                }
                $seen[$id] = true;
                // Real comments ride the attributes as value objects —
                // accept the leaf only after its own properties prove
                // null-or-scalar, or a smuggled dynamic property passes
                // the screen (engine-S23a r3 LOW).
                if (!self::isScalarOnlyLeaf($value)) {
                    return false;
                }
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * True when the node graph nests deeper than $max.
     *
     * Used as the write-side gate so hostile depth never reaches
     * serialize(). Iterative with early exit; the walk costs one linear
     * pass over the AST, far below a cache miss's re-parse.
     *
     * engine-020 (eng-11): the gate is also CYCLE-SAFE — the write-side
     * companion to the bounded-walk doctrine {@see self::isCleanTree()}
     * established for the decode side (engine-S04). Two arms decide
     * every non-honest graph, both failing closed as depth-exceeded
     * (return true) — the refusal every caller already speaks (AstCache,
     * BlockExtractor, and the engine-017 pre-flights in Normalizer,
     * AstSerializer, IrLifter, AptedDistance):
     *
     *  - a PATH-ANCESTOR set: a stack entry whose Node id is already
     *    on the current root-to-here path is a BACK-EDGE — the closing
     *    of a real cycle — and is refused at the second descent, for
     *    every budget (the depth cap eventually caught plain node
     *    cycles only by walking ~$max laps; the back-edge rule owns
     *    the verdict instead). Scope matters: --low-memory pooling
     *    (engine-S04 rider, CanonicalNodePool) deliberately splices
     *    SHARED sentinel leaves through these very trees, so a
     *    revisit on a COMPLETED branch is honest production output,
     *    never a refusal — unlike the decode side, where an alias can
     *    only come from a forged blob and a false answer is merely a
     *    cold miss, a false refusal here throws out of four pre-
     *    flights. Leave bookkeeping rides the stack as [id, -, LEAVE]
     *    entries popped after a subtree's children are exhausted.
     *  - the {@see self::DEPTH_GATE_EDGES} pushed-entry budget: the
     *    cycle that closes through a REFERENCE-CYCLED ARRAY revisits
     *    no node identity at all (LIFO buries the node entries under
     *    same-level re-pushes; pre-step that shape ran to memory
     *    death — reproduced: 2 GiB exhausted) and no DAG blow-up
     *    either, so BOTH arms are needed: the budget catches every
     *    graph whose walk does not terminate within the family's
     *    shape-scan spend, including pathological diamond chains that
     *    make the path-scoped walk superlinear. It mirrors the
     *    isCleanTree/stores' edge-budget doctrine with the direction
     *    flipped to fail-closed for this gate's answer type. Same
     *    $edgeBudget convention: the parameter lets the shape tests
     *    exercise the arm in microseconds; callers take the default.
     *
     * @param array<mixed> $nodes
     */
    public static function exceedsDepth(
        array $nodes,
        int $max = self::MAX_DEPTH,
        int $edgeBudget = self::DEPTH_GATE_EDGES
    ): bool {
        $stack = [];
        foreach ($nodes as $node) {
            $stack[] = [$node, 0, false];
        }
        /** @var array<int,true> $onPath ids of Nodes on the current descent path */
        $onPath = [];
        $pushes = count($nodes);
        while ($stack !== []) {
            [$value, $level, $leave] = array_pop($stack);
            if ($leave === true) {
                unset($onPath[$value]); // subtree done: $value is an int object id
                continue;
            }
            if ($value === null || is_scalar($value)) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (++$pushes > $edgeBudget) {
                        return true; // budget-out: fail closed, never spin
                    }
                    $stack[] = [$item, $level, false];
                }
                continue;
            }
            if (!$value instanceof Node) {
                continue; // depth gate, not a validator — decode screens shapes
            }
            $id = spl_object_id($value);
            if (isset($onPath[$id])) {
                return true; // back-edge: real cycle, fail closed as depth-exceeded
            }
            $onPath[$id] = true;
            if (++$pushes > $edgeBudget) {
                return true;
            }
            $stack[] = [$id, 0, true]; // leave marker, pops after the subtree
            $depth = $level + 1;
            if ($depth > $max) {
                return true;
            }
            foreach ($value->getSubNodeNames() as $name) {
                if (++$pushes > $edgeBudget) {
                    return true;
                }
                $stack[] = [$value->$name, $depth, false];
            }
        }
        return false;
    }
}
