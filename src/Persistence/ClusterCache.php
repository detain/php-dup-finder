<?php
declare(strict_types=1);

namespace Phpdup\Persistence;

use PhpParser\Node;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\ControlText;
use Phpdup\Util\LineRange;

/**
 * On-disk cache of the final cluster set for a given corpus shape.
 *
 * Cache hit policy is intentionally conservative: a snapshot is reused
 * iff the **complete sorted set of member file paths + structural hashes**
 * is bit-identical to the previous run's. That covers the common
 * incremental case (re-running phpdup on an unchanged corpus) without
 * the bookkeeping cost of partial edge invalidation.
 *
 * When at least one block changed (added, removed, or its
 * structuralHash drifted), the cache is invalidated wholesale and the
 * Cluster + Refactor stages run normally.
 *
 * Layout (shell-S18: header-before-payload), `<cacheDir>/clusters.idx`:
 *
 *     PHPDUP-CCACHE1
 *     parser_version:<PARSER_VERSION>
 *     config_key:<sha1(serialize(relevant_fields))>
 *     corpus_hash:<sha1(sort(file . '|' . structuralHash))>
 *     <blank line>
 *     <byte-length>:<serialize(['clusters' => Cluster[], 'member_rows' => row lists])>
 *
 * Since sh-09 (finding shell-009, epochs v6/v7) each Cluster inside that
 * payload ships with an EMPTY live members slot; the member facts ride
 * the parallel "member_rows" section as LEAN REFERENCE ROWS —
 * `['id', 'file', 'range', 'kind', 'structuralHash', 'size']` plus the
 * v7 fold/name riders (fragmentLineage, name, namespace, class), one row
 * list per cluster — never whole Block objects; the load leg rehydrates
 * every row against this run's blocks (see the member-reference
 * contract below the layout).
 *
 * The plain-text meta prefix is validated from a bounded header read
 * before a single payload byte is opened, so a stale build, a config
 * flip, or a drifted corpus misses without ever unserializing the
 * cluster set it is about to discard. The payload is length-framed with
 * the shared {@see CacheBlob} codec — truncated or appended files are
 * framing misses, not corrupted decodes. Pre-S18 blobs (one raw
 * serialize() of the whole array) miss cleanly through the same header
 * check: existing caches self-invalidate once, never crash.
 *
 * Generated `Cluster` objects are slimmed before serialization:
 * `generalizedAst` is dropped (PhpParser nodes are large and not
 * strictly required for downstream reporting — RefactorStage rebuilds
 * it on-demand from the cached members + holes when needed), and since
 * sh-09 (shell-009) the `members` list persists as lean reference rows
 * beside the clusters instead of whole Block objects. Pre-v6 the
 * members embedded each block's ENTIRE payload — canonical tree, n-gram
 * bag, every attribute — so the snapshot was multiples of the data a
 * warm replay actually consumes, and the load leg inflated every member
 * back out of that dead copy. A v7 row carries the stored hint the pre-
 * v6 embed kept — the cold run's id ({@see
 * \Phpdup\Pipeline\Stages\PreprocessStage}'s mint is content-derived),
 * file, range, kind, structuralHash, size — plus the cheap scalar riders
 * the refactor/report lanes read off members: the three name slots (name,
 * namespace, class) and, since the r1 fix round, the fragmentLineage
 * fold witness (a list of strings) that is a window fold's ONLY
 * re-derivation key — {@see \Phpdup\Extraction\BlockAstLoader}::
 * deriveHtmlScript() compares each live window's class list against it,
 * so an html_script member without its lineage is unanchorable and the
 * loader refuses (v5 carried the lineage inside the embedded copy; omit
 * it and every warm --kinds html_script replay dies). The load rebuilds
 * each member as a fresh SNAPSHOT Block from the row — deliberately NOT
 * this run's live object in the live slot: a replayed member must carry
 * its stored hint so the
 * {@see \Phpdup\Extraction\BlockAstLoader} [C-1] sweep keeps owning
 * freshness proofs, escalation and the claim book (pre-sh-09 that is
 * exactly what the fat replay shipped: stale hints as copies). Rows
 * naming the SAME block id resolve to ONE shared snapshot object across
 * the whole payload — the serialization reference-graph law the pre-v6
 * embed got for free (PHP serialize stores a multiply-referenced object
 * once) and the assumption engine-040's per-object dedupe is written
 * against: medoid-ball splits legitimately hand one Block to several
 * clusters, and distinct per-row copies of the same block inflate the
 * stale-member multiset past its live twins, starving honest second
 * claimants and silently shrinking clusters below the report floor. The
 * live twin resolved for a row (id lane first, else the nearest
 * unconsumed block with the same file + structuralHash) lends its
 * content-derived enrichment — n-gram/IR bags and shape fingerprints —
 * which is byte-equal for the same class and rides the replay as
 * references, never as serialized fat; when the twin still holds its
 * parsed ast/canonical pair — the posture on the loader-less library
 * lanes and for the unload-exempt fold kinds (script/window/fragment/
 * text, which carry the synthetic trees that can never be reloaded) —
 * the snapshot rides those references too, the same in-memory shape the
 * pre-v6 embed handed every member; a twin that gave its AST up (the
 * default lazyAst CLI lane, where every non-exempt block is stripped
 * before clustering starts) ships the snapshot unloaded, where the
 * {@see \Phpdup\Extraction\BlockAstLoader} reload lane — and, for
 * html_script, the lineage-keyed window re-derivation — is legitimate.
 * repo/scope/package/vendored ride
 * ReportStage's run-context restamp, the identical law the pre-v6
 * replay already relied on. The token tier (item 7.1) never
 * reloads — a text fold has no PHP parse to re-derive — which the twin
 * pair lending covers by construction.
 * A row whose twin cannot resolve (only a
 * blob contradicting its own `corpus_hash` gate can reach there) still
 * loads whole from its own fields, the AST self-heals through the
 * loader, and the qualified name degrades to the bare kind rather than
 * inventing one — honest about what the row carries, never a half-load.
 *
 * The payload shape is guarded on read, two-tier (shell-S12,
 * php-dup-finder-shell-012): a C-speed class-header pass over the raw
 * payload bytes
 * ({@see SerializedClassAllowList::firstUnallowlistedClassHeader()})
 * proves a cleared blob cannot spell an incomplete class, so the
 * recursive graph screen runs only for flagged payloads. What that
 * screen then enforces is the shell-S19 contract (finding shell-031):
 * a disallowed class smuggled in at any depth, or a
 * non-Cluster element in a payload that passed every header gate, is a
 * provable contract violation and the entry is REFUSED with a
 * `phpdup: refusing corrupt ...` runtime error instead of being served
 * corrupt (pre-S19 the flat screen saw only payload values and one
 * array level; a stdClass hidden in a Cluster's `holes` rode straight
 * through to the pipeline). The bounded walk is the ONE implementation
 * shared with the block store — {@see IndexStore::findIncompleteClass()}
 * (hoisted to SerializedClassAllowList by shell-S11). The guards that
 * run after the walk then check the id/tag STRING shapes a live writer
 * can mint
 * (output-S08, the enabling condition the PlantUML/DOT sink guards
 * lean on): a cluster id must be the content-derived FindingId form
 * (`F` + 16 lowercase hex) or the finding's documented bare-16-hex
 * digest, and every pattern tag must be a plain string carrying none
 * of the forge bytes — a snapshot that passed the class screen yet
 * holds a forged directive in one of these fields would ride warm
 * into the quoted-label renderers and split a package label there
 * (SEC-05 class). Proven violations refuse loudly like every other
 * shape breach; the remedy stays the same (delete the cache dir, the
 * run rebuilds). Saves publish through the family's one
 * tmp+rename+chmod home (once-S108, php-dup-finder-once-230):
 * concurrent writers can never interleave a torn blob, and a reader
 * can never observe one mid-write.
 * The one content-free payload — a bare `serialize([])` — is not a
 * refusal but an ordinary miss (once-S64, php-dup-finder-once-073):
 * zero bytes can hide zero poison, the slot simply recomputes and
 * self-heals, and an empty set may never become the permanent HIT the
 * finding's DATA-005 era produced.
 *
 * **The directory itself is part of the trust surface (once-S64
 * normalizing this class onto the shell-S39 IndexStore posture):** a
 * group- or world-writable cache dir lets any co-writer plant
 * `clusters.idx` and the per-file `.idx` files these stores would
 * otherwise believe (the header gates prove format, not authorship).
 * The constructor makes a FRESH dir absolute 0700 (mkdir's mode is a
 * umask-masked request; the chmod is not), and for a PRE-EXISTING dir
 * it strips foreign write (0775 → 0755 — exactly the mode this ctor's
 * pre-S18 ancestors created) or, when that is impossible, switches the
 * store off. A private dir is a condition of caching, never of
 * running: every disabled case degrades to plain cache misses, and a
 * disabled store never writes through the path it refused. The guard
 * body is the shared {@see EnforcesPrivateCacheDir} trait since
 * once-S34 — hoisted out of the two framed classes' verbatim mirrors.
 *
 * **Garbage collection (once-S36, php-dup-finder-once-060): this store
 * is gc-exempt BY SHAPE, not by oversight.** The cluster cache is a
 * single fixed-name slot (`clusters.idx`): every save() overwrites the
 * one file, so supersession is complete by construction and the
 * accumulation the finding measured cannot exist here — a sweep would
 * have nothing to reap. The load-time sweeps (IndexStore's `*.idx`,
 * AstCache's `*.cache`, TokenCache's `*.tok`, shared venue
 * {@see \Phpdup\Persistence\CacheGc}) exclude this file name
 * explicitly, so the per-file store never reaps the cluster slot.
 */
final class ClusterCache
{
    use EnforcesPrivateCacheDir;
    /** First line of a framed-header cache file — the format-generation marker. */
    private const MAGIC = 'PHPDUP-CCACHE1';

    /** Bound of the header read; this writer's header is ~130 bytes. */
    private const HEADER_READ_BYTES = 4096;

    /**
     * The cluster-id shapes a live writer can mint into a snapshot
     * (output-S08, php-dup-finder-output-012 once-128 leg): the canonical
     * {@see \Phpdup\Reporting\FindingId::forMembers()} recipe is `F` + the
     * first 16 hex digits of a sha256; the finding documents the bare
     * 16-hex content digest as the hand-built shape. Nothing else may come
     * back from a blob that passed every header gate — an id carrying a
     * quote or a newline is the SEC-05 sink-injection vector, refused at
     * the load boundary so no downstream renderer has to trust this field
     * blindly (the sink-side ControlText guards stay as the belt).
     */
    private const ID_SHAPE = '/^(?:F[0-9a-f]{16}|[0-9a-f]{16})$/';

    // cluster-cache-v3 (item 4.4, hazard-4): v2 corpus hashes baked the
    // scan-index block id into every token, so an unchanged corpus
    // re-scanned in a different order invalidated the cache for nothing.
    // Tokens are now file|structuralHash only — v2 blobs (and the older
    // pre-split v1 sets) must never be served by an id-agnostic run.
    // Wholesale invalidation; the config_key still binds the split knobs.
    // 'v4' (phpver-fix): finding ids are minted from scan-root-relative
    // paths, so cached clusters from v3-era runs carry ids the live
    // recipe would never produce. Stale ids must never be served.
    // shell-S18 deliberately does NOT re-bump this constant: the format
    // magic line already refuses every pre-S18 blob structurally, and a
    // second invalidation on top of the first is pure cache churn.
    // 'v5-framing-nul' (output-S30, 2026-12-04 — review r1 finding M1):
    // the pair mint changed the SEMANTICS of a serialized field.
    // Cluster::$pairs is a plain public array with no custom serialize
    // hook, so a v4 blob written by a pre-mint build replays exact
    // clusters carrying pairs = [] into a run whose schema-1.9 payload
    // declares exact-hash rows TOTAL adjacency — the warm upgrade path
    // (unchanged corpus, surviving cache dir) silently under-counted
    // the highest-confidence class. Stale pair-less snapshots must never
    // be served: wholesale self-invalidation once, exactly the v3/v4
    // precedent. The era word folds the FingerprintIdMode::CACHE_IDENTITY
    // roster per the α-law pinned by testStoreBumpsMustFoldTheRosterEra.
    // 'cluster-cache-v6-lean-rows-framing-nul' (sh-09, finding
    // shell-009): members no longer serialize as whole Block rows — the
    // pre-v6 payload embedded every member's canonical tree and n-gram
    // bag, multiples of the data a warm replay consumes. The v6 loader
    // neither writes nor trusts fat members (the load-side row screen
    // refuses them loudly), so the epoch bump is what routes an old fat
    // snapshot onto the documented stale-cache path: the parser_version
    // gate misses it from the bounded header read BEFORE a single
    // payload byte is unserialized — one-time wholesale self-invalidation,
    // the v3/v4/v5 precedent, never a half-load. The era word folds the
    // FingerprintIdMode::CACHE_IDENTITY roster exactly as v5 did.
    // 'cluster-cache-v7-lean-rows-lineage-framing-nul' (sh-09 fix round,
    // review r1 findings C1/C2): every lean member row now ALSO carries
    // the fragmentLineage fold witness — a pre-v7 row roster left
    // html_script members lineage-less, which made the loader's window
    // re-derivation throw on every warm replay of that opt-in kind. The
    // v6 epoch cannot serve the v7 contract (its writer never emitted
    // the slot), so the stamp moves once more: v6-era snapshots take the
    // documented stale-cache MISS, exactly as the fat v5 blobs did. The
    // load side additionally restores the serialization reference-graph
    // law the v6 rows silently broke — rows naming the SAME block id
    // resolve to ONE shared snapshot object across clusters, which is
    // what engine-040's per-object dedupe (and therefore faithful warm
    // replay on colliding corpora) was written against.
    private const PARSER_VERSION = 'cluster-cache-v7-lean-rows-lineage-framing-nul';

    public function __construct(
        private readonly string $cacheDir,
        private readonly string $configKey,
    ) {
        if ($this->cacheDir !== '') {
            $this->enforcePrivateCacheDir();
        }
    }

    /**
     * @param list<\Phpdup\Extraction\Block> $blocks
     * @return list<Cluster>|null  null on cache miss
     */
    public function load(array $blocks): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $file = $this->cacheDir . '/clusters.idx';
        if (!is_file($file)) {
            return null;
        }

        // Bounded header read — the payload is only opened once every
        // metadata gate below has passed (shell-009: the pre-S18 loader
        // unserialized the whole cluster set before checking any key).
        $prefix = @file_get_contents($file, false, null, 0, self::HEADER_READ_BYTES);
        if (!is_string($prefix)) {
            return null;
        }
        $header = self::parseHeader($prefix);
        if ($header === null) {
            return null;   // pre-S18 raw blob, malformed, or foreign file
        }
        [$meta, $payloadStart] = $header;

        if (($meta['parser_version'] ?? '') !== self::PARSER_VERSION) {
            return null;
        }
        if (($meta['config_key'] ?? '') !== $this->configKey) {
            return null;
        }
        if (($meta['corpus_hash'] ?? '') !== $this->hashCorpus($blocks)) {
            return null;
        }

        $framed = @file_get_contents($file, false, null, $payloadStart);
        if (!is_string($framed)) {
            return null;
        }
        $blob = CacheBlob::unframe($framed);
        if ($blob === null) {
            return null;   // truncated or appended write → miss
        }
        // shell-S12 (php-dup-finder-shell-012): the class-header byte
        // gate, same envelope as the block store and the wire (see
        // IndexStore::load() for the full rationale). A payload whose
        // every header is allow-listed and resolvable provably cannot
        // decode an __PHP_Incomplete_Class, so the graph walk below is
        // skipped for it; any doubt routes to the walk, which keeps
        // owning every verdict exactly as before S12 — the walk-first
        // ordering against the output-S08 id/tag screens is unchanged,
        // those shape guards run on decoded-graph facts either way.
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
        // once-S64 (php-dup-finder-once-073): bare serialize([]) —
        // content-free, same anti-DATA-005 grammar as the block
        // store's arm (see IndexStore::load() for the full rationale):
        // miss and self-heal, never a hit, and too little content to
        // justify a permanent refusal. A payload that carries bytes
        // yet breaks the envelope contract still refuses below.
        if ($payload === []) {
            return null;
        }
        // shell-S19 (finding shell-031): payload shape guards — the same
        // contract IndexStore::load() enforces (see the refusal rationale
        // there). The pre-S19 screen checked payload values and ONE array
        // level, so a poison nested inside a legal Cluster was still
        // served. Unprovable-by-budget graphs fall back to the plain
        // miss; proven violations refuse loudly.
        $clusters = $payload['clusters'] ?? null;
        if ($clusters === null) {
            throw self::corrupt('the payload carries no "clusters" section', $file);
        }
        if (!is_array($clusters)) {
            throw self::corrupt(sprintf('the "clusters" section is %s, not a list', get_debug_type($clusters)), $file);
        }

        // shell-S19's graph screen, reached only for payloads the S12
        // header gate could not clear (see the gate note above the
        // decode): the walk, not the gate, owns the verdict, exactly as
        // before S12.
        if ($suspect !== null) {
            $poison = IndexStore::findIncompleteClass($payload);
            if ($poison === IndexStore::SCAN_UNRESOLVED) {
                return null;   // not provable — miss, never serve unchecked
            }
            if ($poison !== null) {
                throw self::corrupt(
                    sprintf('a "%s" object hides inside the decoded graph — no writer of this format ever serializes it', $poison),
                    $file,
                );
            }
        }

        // sh-09 (shell-009): the ENRICHMENT pools for the lean member
        // rows — this run's own blocks, keyed by the content-derived id
        // mint and by the corpus token (file|structuralHash) the header
        // already proved equal. Ids are minted deterministically from
        // block content and file order (PreprocessStage), so the id
        // lane resolves every honest row's twin; the content lane is the
        // order-insurance belt (nearest unconsumed twin, positionally
        // stable under a plain re-run). A twin lends its bags/shapes to
        // the replay snapshot; it never becomes the member — the row is
        // the hint the [C-1] sweep polices, and the snapshot alone is
        // the fallback for a blob contradicting its own corpus_hash.
        $liveById    = [];
        $liveByKey   = [];
        foreach ($blocks as $b) {
            if ($b->id !== '') {
                $liveById[$b->id] = $b;
            }
            $liveByKey[$b->file . '|' . $b->structuralHash][] = $b;
        }

        // sh-09: the rows ride the "member_rows" section beside the
        // clusters; the live members slot stays empty on the wire (the
        // list<Block> type stays honest through serialization — the
        // screen below proves it cluster by cluster, so the SECTION's
        // own shape is refused only once the shell-S19/output-S08
        // screens for the clusters have spoken first: the forgeries
        // pinned there keep their exact refusal grammar).
        $memberRows = $payload['member_rows'] ?? null;

        // sh-09-r1 (C1): canonical-id reference table — one snapshot
        // object per distinct row id across the WHOLE payload (the memo
        // the pre-v6 serializer's reference graph handed for free).
        /** @var array<string, \Phpdup\Extraction\Block> $sharedById */
        $sharedById = [];

        foreach ($clusters as $position => $cluster) {
            if (!$cluster instanceof Cluster) {
                throw self::corrupt(
                    sprintf('cluster #%d is %s, not a Cluster snapshot', $position, get_debug_type($cluster)),
                    $file,
                );
            }
            // output-S08 (enabling condition for the sink guards): the
            // instanceof screen proves the CLASS; these arms prove the
            // string shapes that class's fields can carry in a snapshot
            // this build wrote. Both are decodable-data truths an
            // attacker-supplied blob can violate while every header gate
            // still passes, so they belong to the refusal grammar, not to
            // a silent miss (once-S64 drew that line: content-free
            // envelopes miss, proven contradictions refuse).
            // isset() rather than a bare read: unserialize() can hand back
            // an instance whose ONLY declared-defaultless property ($id,
            // and $members which this screen does not touch) is absent
            // from the blob — that state is "uninitialized typed", and a
            // read would be an exit-255 Error. A snapshot that cannot
            // even name its id contradicts the writer just as loudly.
            if (!isset($cluster->id) || preg_match(self::ID_SHAPE, $cluster->id) !== 1) {
                throw self::corrupt(
                    sprintf(
                        'cluster #%d has an id %s, which is not a content-derived finding id this build can mint '
                        . '(the recipes are F + 16 lowercase hex, or the bare 16-hex digest)',
                        $position,
                        isset($cluster->id) ? '"' . ControlText::visible($cluster->id) . '"' : 'absent entirely',
                    ),
                    $file,
                );
            }
            foreach ($cluster->patternTags as $tagPosition => $tag) {
                if (!is_string($tag)) {
                    throw self::corrupt(
                        sprintf('cluster #%d pattern tag #%d is %s, not a plain string', $position, $tagPosition, get_debug_type($tag)),
                        $file,
                    );
                }
                $byte = ControlText::firstForgeByte($tag);
                if ($byte !== null) {
                    throw self::corrupt(
                        sprintf(
                            'cluster #%d pattern tag contains a %s: %s — recognizer vocabulary is plain slugs, '
                            . 'and these bytes forge quoted-label lines in the graph renderers',
                            $position,
                            ControlText::forgeByteName($byte),
                            ControlText::visible($tag),
                        ),
                        $file,
                    );
                }
            }
            // sh-09 (shell-009): the v7 wire grammar ships every
            // cluster with an EMPTY live members slot and its member
            // facts as lean reference rows in the sidecar section —
            // a slot that carries entries (an old fat snapshot caught
            // inside its own epoch by a forged header) or a sidecar
            // without this cluster's row list dies here, in the
            // established exit-1 refusal grammar, instead of half-
            // loading. The rows then rebuild replay snapshots against
            // the pools above, so the Cluster handed downstream carries
            // Blocks that field-for-field answer every consumer the
            // pre-v6 fat replay fed — the [C-1] hints stay stored so
            // BlockAstLoader keeps owning freshness, exactly as before.
            if (!isset($cluster->members) || !is_array($cluster->members)) {
                throw self::corrupt(
                    sprintf(
                        'cluster #%d carries its members as %s — this build writes an empty live slot and lean rows beside it',
                        $position,
                        isset($cluster->members) ? get_debug_type($cluster->members) : 'nothing at all',
                    ),
                    $file,
                );
            }
            if ($cluster->members !== []) {
                throw self::corrupt(
                    sprintf(
                        'cluster #%d embeds %d member %s in the live slot — whole Block rows never ride the v7 payload',
                        $position,
                        count($cluster->members),
                        count($cluster->members) === 1 ? 'object' : 'objects',
                    ),
                    $file,
                );
            }
            if (!is_array($memberRows)) {
                throw self::corrupt(
                    $memberRows === null
                        ? 'the payload carries no "member_rows" section — this build always writes one'
                        : sprintf('the "member_rows" section is %s, not a list', get_debug_type($memberRows)),
                    $file,
                );
            }
            $rowsForCluster = $memberRows[$position] ?? null;
            if (!is_array($rowsForCluster)) {
                throw self::corrupt(
                    sprintf(
                        'cluster #%d has no lean member-row list beside it (%s) — this build writes one row list per cluster',
                        $position,
                        $rowsForCluster === null ? 'the section is shorter than the cluster list' : 'it is ' . get_debug_type($rowsForCluster),
                    ),
                    $file,
                );
            }
            $claimed = [];
            $members = [];
            foreach ($rowsForCluster as $memberPosition => $row) {
                $lean = self::admitMemberRow($row, $position, $memberPosition, $file);
                // sh-09-r1 (review r1 finding C1): the reference-graph
                // law. Rows are canonical-id references, so two rows
                // naming the same id denote the SAME block — the
                // medoid-ball split and the exact-bucket re-add hand one
                // Block to several clusters, and pre-v6 the serializer
                // stored such an object ONCE (PHP's native reference
                // table), so the replay shared one instance exactly like
                // the cold run. Distinct per-row copies would double the
                // stale-member multiset past the block's single live
                // twin, engine-040's per-object dedupe would not collapse
                // them, and the claim book would starve (and drop) an
                // honest member. One shared snapshot per id, first
                // occurrence's twin resolution serves all of them;
                // members sharing the snapshot within one cluster (only
                // a forgery can phrase that) share too — v5's
                // r:-reference payloads behaved identically.
                if ($lean['id'] !== '' && isset($sharedById[$lean['id']])) {
                    $members[] = $sharedById[$lean['id']];
                    continue;
                }
                $twin  = $lean['id'] !== '' && isset($liveById[$lean['id']]) ? $liveById[$lean['id']] : null;
                if ($twin !== null
                    && ($twin->file !== $lean['file'] || $twin->structuralHash !== $lean['structuralHash'])) {
                    $twin = null;   // the id names DIFFERENT content — not this row's twin
                }
                if ($twin !== null && isset($claimed[spl_object_id($twin)])) {
                    $twin = null;   // within one cluster members are distinct — never a double-claim
                }
                if ($twin === null) {
                    // Content lane: the nearest UNCONSUMED live block with the
                    // same file + structuralHash. This lane resolves the
                    // ENRICHMENT twin only (bags, shapes) — never the
                    // member's identity: the row itself is the replay
                    // snapshot, exactly the Block the pre-v6 writer embedded
                    // (minus the fat the consumers re-derive from the live
                    // corpus anyway). The BlockAstLoader [C-1] sweep owns
                    // re-anchoring: a replayed member MUST carry its stored
                    // hint so the class-scoped freshness proof and the
                    // escalation claim book see what the cold run saw
                    // (pinned end-to-end by BlockAstLoaderTest's warm-
                    // transposition belt).
                    $best     = null;
                    $bestRank = null;
                    foreach ($liveByKey[$lean['file'] . '|' . $lean['structuralHash']] ?? [] as $candidate) {
                        if (isset($claimed[spl_object_id($candidate)])) {
                            continue;
                        }
                        $rank = [
                            abs($candidate->range->start - $lean['range'][0]),
                            abs($candidate->range->end - $lean['range'][1]),
                            $candidate->id,
                        ];
                        if ($bestRank === null || $rank < $bestRank) {
                            $bestRank = $rank;
                            $best     = $candidate;
                        }
                    }
                    $twin = $best;
                }
                if ($twin !== null) {
                    $claimed[spl_object_id($twin)] = true;
                }
                $snapshot = self::snapshotBlock($lean, $twin);
                if ($lean['id'] !== '') {
                    $sharedById[$lean['id']] = $snapshot;
                }
                $members[] = $snapshot;
            }
            $cluster->members = $members;
        }

        return array_values($clusters);
    }

    /**
     * @param list<\Phpdup\Extraction\Block> $blocks
     * @param list<Cluster> $clusters
     */
    public function save(array $blocks, array $clusters): void
    {
        // once-S64: the gate is isEnabled() — the former blind
        // `!is_dir → mkdir` arm here was the write-through hole a
        // symlinked cacheDir hides behind (is_dir() follows links),
        // and dir creation now belongs to the constructor's
        // enforcement exactly as in IndexStore.
        if (!$this->isEnabled()) {
            return;
        }
        // Strip the heavy AST nodes before serialization — they're
        // rebuilt on demand by RefactorStage when actually needed —
        // and (sh-09, shell-009) move every member out of the live
        // Block slot onto a lean reference row in the parallel
        // "member_rows" section: the pre-v6 writer embedded whole Block
        // objects (canonical tree + n-gram bag + every attribute) per
        // member, multiples of the data a replay consumes. The clone
        // keeps the caller's clusters untouched, exactly as the old
        // strip did.
        $stripped   = [];
        $memberRows = [];
        foreach ($clusters as $c) {
            $copy = clone $c;
            $copy->generalizedAst = null;
            $rows = [];
            foreach ($c->members as $member) {
                $rows[] = self::memberRow($member);
            }
            $copy->members = [];
            $stripped[]   = $copy;
            $memberRows[] = $rows;
        }
        try {
            $blob = serialize(['clusters' => $stripped, 'member_rows' => $memberRows]);
        } catch (\Throwable) {
            return;   // unserializable shape → cache nothing, re-cluster next run
        }

        $bytes = self::buildHeader([
            'parser_version' => self::PARSER_VERSION,
            'config_key'     => $this->configKey,
            'corpus_hash'    => $this->hashCorpus($blocks),
        ]) . CacheBlob::frame($blob);

        // once-S108 (php-dup-finder-once-230): the publish leg rides
        // the family's one tmp+rename+chmod home, exactly as in
        // IndexStore::save. The old direct write left the corrupt-tail
        // window open at 'clusters.idx' — the shell-S19 answer (hold
        // LOCK_EX on the target) serialized WRITERS but a reader racing
        // the still-open final name saw the truncate-then-fill middle;
        // tmp+rename closes BOTH shapes: interleave is impossible at
        // the inode level (racing saves settle last-rename-wins, each
        // side whole) and readers never observe a torn blob. The mode
        // leg stays CacheBlob::lockMode (once-S89 counting), now on the
        // temp before publication. This file's name is gc-exempt by
        // shape (see the class posture); the publish temp carries a
        // .tmp tail no sweep pattern can name.
        $target  = $this->cacheDir . '/clusters.idx';
        $outcome = AtomicFileWriter::writeTempAtomic(
            $target,
            $bytes,
            0o600,
            static fn (string $temp): bool => CacheBlob::lockMode($temp),
        );
        if (!$outcome->contentOk) {
            // once-S52: counted into the family's one aggregate
            // warning; the run stays silent per-entry by design.
            CacheBlob::noteWriteFailure();
            return;
        }
    }

    /**
     * The sh-09 (shell-009) lean member row: the stored hint (the cold
     * run's id, file, range, kind, hash, size) plus the cheap scalar
     * riders the refactor/report lanes read off members — the three name
     * slots (name/namespace/class — ApplyExtractor's findNodeInStmts
     * pairs by kind+range+NAME, and qualifiedName() feeds the pattern
     * tags) and, since the r1 fix round, the fragmentLineage fold
     * witness ({@see \Phpdup\Extraction\Block::$fragmentLineage}, a list
     * of strings; the ONLY re-derivation key BlockAstLoader::
     * deriveHtmlScript has for a warm html_script replay, so it is a
     * correctness slot, not enrichment fat — v5 carried it inside every
     * embedded copy). The heavy fat (n-gram bags,
     * canonical trees, run stamps) is deliberately absent: the bags and
     * shapes are re-attached from this run's live twin at load, the trees
     * reload through the BlockAstLoader lane, and RepoLabels/VendorMarker
     * restamp the scope labels in ReportStage — the identical field
     * surfaces, rebuilt where they are honestly cheapest.
     *
     * @return array{id:string,file:string,range:array{int,int},kind:string,structuralHash:string,size:int,name:?string,namespace:?string,class:?string,lineage:list<string>}
     */
    private static function memberRow(Block $member): array
    {
        return [
            'id'             => $member->id,
            'file'           => $member->file,
            'range'          => [$member->range->start, $member->range->end],
            'kind'           => $member->kind,
            'structuralHash' => $member->structuralHash,
            'size'           => $member->size,
            'name'           => $member->name,
            'namespace'      => $member->namespace,
            'class'          => $member->class,
            'lineage'        => $member->fragmentLineage,
        ];
    }

    /**
     * Validate one decoded member entry against the row contract the v7
     * writer mints, returning the row with its keys narrowed to the
     * shaped array (unknown extra keys are dropped, mirroring the
     * header's unknown-key skip). Anything else — a whole Block from a
     * forged same-epoch fat blob, a scalar, a row with a required field
     * missing or wrong-typed — is a provable contradiction of this
     * build's writer and refuses in the shell-S19/once-S64 grammar.
     * The three name slots are NULLABLE and optional: absent or null
     * degrades the snapshot's qualifiedName() to the honest bare kind,
     * which is the serialized-graph posture the pre-v6 loaders already
     * served for AST-less members. The lineage slot is an OPTIONAL list
     * of strings (absent = the plain [] a non-fold member carries; the
     * optionality is the same grammar class as the nullable name riders
     * — the v7 writer always emits it, a forged row may leave it out
     * exactly as it may leave a name out).
     *
     * @return array{id:string,file:string,range:array{int,int},kind:string,structuralHash:string,size:int,name:?string,namespace:?string,class:?string,lineage:list<string>}
     */
    private static function admitMemberRow(mixed $row, int $clusterPosition, int $memberPosition, string $file): array
    {
        $where = sprintf('cluster #%d member #%d', $clusterPosition, $memberPosition);
        if (!is_array($row)) {
            throw self::corrupt(
                sprintf(
                    '%s is %s, not a lean member row this build writes (id, file, range, kind, '
                    . 'structuralHash, size, plus nullable name, namespace, class and a list lineage) '
                    . '— whole Block objects never ride the v7 payload',
                    $where,
                    get_debug_type($row),
                ),
                $file,
            );
        }
        foreach (['id' => 'string', 'file' => 'string', 'kind' => 'string', 'structuralHash' => 'string', 'size' => 'int'] as $key => $want) {
            $have = $row[$key] ?? null;
            $ok   = $want === 'int' ? is_int($have) : is_string($have);
            if (!$ok) {
                throw self::corrupt(
                    sprintf(
                        '%s has a member row whose "%s" field is %s, not %s',
                        $where,
                        $key,
                        get_debug_type($have),
                        $want === 'int' ? 'an int' : 'a string',
                    ),
                    $file,
                );
            }
        }
        $range = $row['range'] ?? null;
        if (!is_array($range) || array_keys($range) !== [0, 1] || !is_int($range[0]) || !is_int($range[1]) || $range[1] < $range[0]) {
            throw self::corrupt(
                sprintf('%s has a member row whose "range" field is not a [start, end] pair of ints (start <= end)', $where),
                $file,
            );
        }
        $name = [];
        foreach (['name', 'namespace', 'class'] as $key) {
            $have = $row[$key] ?? null;
            if ($have !== null && !is_string($have)) {
                throw self::corrupt(
                    sprintf('%s has a member row whose "%s" field is %s, not a nullable string', $where, $key, get_debug_type($have)),
                    $file,
                );
            }
            $name[$key] = $have;
        }
        // sh-09-r1 (C2): the fold witness rides the row. A window fold's
        // class list is plain strings — grammar-validate it like every
        // other slot, refuse anything the writer cannot have minted.
        $lineage = $row['lineage'] ?? [];
        if (!is_array($lineage) || !array_is_list($lineage)) {
            throw self::corrupt(
                sprintf('%s has a member row whose "lineage" field is %s, not a list of strings', $where, get_debug_type($lineage)),
                $file,
            );
        }
        foreach ($lineage as $lineagePosition => $cls) {
            if (!is_string($cls)) {
                throw self::corrupt(
                    sprintf('%s has a member row whose "lineage" entry #%d is %s, not a string', $where, $lineagePosition, get_debug_type($cls)),
                    $file,
                );
            }
        }
        /** @var array{id:string,file:string,range:array{int,int},kind:string,structuralHash:string,size:int,name:?string,namespace:?string,class:?string,lineage:list<string>} $lean */
        $lean = [
            'id'             => $row['id'],
            'file'           => $row['file'],
            'range'          => [$range[0], $range[1]],
            'kind'           => $row['kind'],
            'structuralHash' => $row['structuralHash'],
            'size'           => $row['size'],
            'name'           => $name['name'],
            'namespace'      => $name['namespace'],
            'class'          => $name['class'],
            'lineage'        => $lineage,
        ];
        return $lean;
    }

    /**
     * The replay snapshot: a fresh Block carrying EXACTLY what the row
     * vouches for — the cold run's stored hint (id, file, range, kind,
     * hash, size) and name slots — never this run's live object in the
     * live slot. That is the [C-1] contract: the BlockAstLoader sweep
     * proves freshness and escalates per HASH CLASS from the stored
     * hints (pre-sh-09 the fat replay shipped the same stale hints as
     * embedded copies; snapping the member to the live position at load
     * would silently pre-empt the escalation and its claim book, which
     * BlockAstLoaderTest's warm-transposition belt pins). Rows naming
     * one id arrive as ONE shared snapshot object (the load caller's
     * reference memo) — the v5 serialization graph's law, which the
     * sweep's per-object engine-040 dedupe is written against. The live
     * twin, when one resolves (id lane, else nearest-unconsumed content
     * lane), lends its content-derived enrichment — n-gram/IR bags and
     * the shape fingerprints, reference-cheap and byte-equal for the
     * same class. Whenever the twin still holds its parsed ast/canonical
     * pair at this point in the run — the posture on the loader-less
     * library lanes (which default to lazyAst=false) and for the
     * unload-exempt fold kinds script/window/fragment/text, whose
     * synthetic trees can never be re-derived — the pair rides too, BY
     * REFERENCE, mirroring the deserialized copy pre-v6 every replayed
     * member arrived with (v5's save rode AFTER ClusterStage::unloadAsts
     * stripped ast but not canonical); the token tier (item 7.1 — no PHP
     * parse to reload) stays on that posture by construction. A twin
     * that gave its AST up — the ordinary default lazyAst CLI lane,
     * where every non-exempt block is stripped BEFORE clustering, and
     * the html_script class, which no unload exempts — ships the
     * snapshot unloaded, where the BlockAstLoader reload lane (and, for
     * html_script, the lineage-keyed window re-derivation the v7 row
     * now carries) is legitimate.
     * repo/scope/package/vendored stay
     * ReportStage's restamp to serve, exactly as for a pre-v6 replay.
     * The wire never carries a single tree byte either way.
     *
     * @param array{id:string,file:string,range:array{int,int},kind:string,structuralHash:string,size:int,name:?string,namespace:?string,class:?string,lineage:list<string>} $row
     */
    private static function snapshotBlock(array $row, ?Block $twin): Block
    {
        $block = new Block(
            file: $row['file'],
            range: new LineRange($row['range'][0], $row['range'][1]),
            kind: $row['kind'],
            namespace: $row['namespace'],
            class: $row['class'],
            name: $row['name'],
            ast: new Node\Stmt\Nop(),
        );
        $block->id             = $row['id'];
        $block->structuralHash = $row['structuralHash'];
        $block->size           = $row['size'];
        // C2 (item 7.2b): the fold's (position, lineage) re-derivation
        // key rides the row — v5 carried it inside the embedded copy.
        $block->fragmentLineage = $row['lineage'];
        $attached = false;
        if ($twin !== null) {
            $block->ngramBag     = $twin->ngramBag;
            $block->irBag        = $twin->irBag;
            $block->shapeMembers = $twin->shapeMembers;
            $block->shapeMethods = $twin->shapeMethods;
            // RefactorStage law: clusters are formed and the cache loaded
            // while this run's live blocks still hold their parsed pairs
            // (the post-formation eviction in ClusterStage exempts
            // script/window/fragment/text exactly because "RefactorStage
            // needs their ASTs for holes"), and pre-v6 the fat replay
            // handed every member its own deserialized copy of that pair.
            // So the snapshot rides the twin's pair BY REFERENCE whenever
            // the twin holds one — loader-less library lanes and all
            // kinds stay on the documented posture, and the wire still
            // carries zero tree bytes. A twin that already gave its AST
            // up (or no twin at all) ships the snapshot unloaded, where
            // the BlockAstLoader reload lane is legitimate.
            if ($twin->ast !== null && isset($twin->canonical)) {
                $block->ast       = $twin->ast;
                $block->canonical = $twin->canonical;
                $attached         = true;
            }
        }
        if (!$attached) {
            $block->unloadAst();
        }
        return $block;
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

    /**
     * Corpus fingerprint over the structural member set alone
     * (item 4.4 / hazard-4): no scan-index block id and nothing
     * positional participates, so an unchanged corpus re-scanned in any
     * order replays the same hash.
     *
     * Known residual: the tokens embed raw, cwd-dependent file paths, so
     * the cache is path-bound — analyzing the same tree through a
     * different root (symlinked parent, run from a sibling directory)
     * rewrites every token and lands on a honest cache MISS that
     * recomputes everything; it can never produce a stale HIT. Going
     * root-independent would mean scan-root-relative member tokens — a
     * further-epoch (v6+) invalidation deliberately left unimplemented
     * (see HANDOFF); the v5 slot itself rode out on the output-S30
     * pairs-semantics fold documented on PARSER_VERSION.
     *
     * @param list<\Phpdup\Extraction\Block> $blocks
     */
    private function hashCorpus(array $blocks): string
    {
        $tokens = [];
        foreach ($blocks as $b) {
            // Structural member set only (item 4.4 / hazard-4): the block
            // id embeds the scan index, so baking it into the corpus hash
            // made cache hits arrival-order dependent. File path still
            // keys renames/moves; structuralHash keys content.
            $tokens[] = $b->file . '|' . $b->structuralHash;
        }
        sort($tokens);
        return sha1(implode("\n", $tokens));
    }

    /**
     * The refusal template — same posture as the block store's: name
     * what is wrong, name the file, offer the remedy. A
     * \RuntimeException (code 0) so the CLI surfaces the refusal as a
     * runtime error with exit 1, not an exit-255 TypeError from deep
     * inside whichever consumer touched the corrupt slot first.
     */
    private static function corrupt(string $detail, string $file): \RuntimeException
    {
        return new \RuntimeException(sprintf(
            "phpdup: refusing corrupt cluster cache entry \"%s\": %s. "
            . "The snapshot contradicts what this build's cache writer produces — "
            . 'delete the cache directory to rebuild it.',
            $file,
            $detail,
        ));
    }
}
