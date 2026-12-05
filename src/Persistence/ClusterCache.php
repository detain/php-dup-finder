<?php
declare(strict_types=1);

namespace Phpdup\Persistence;

use Phpdup\Clustering\Cluster;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\ControlText;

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
 *     <byte-length>:<serialize(['clusters' => Cluster[]])>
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
 * Generated `Cluster` objects are stripped of their `generalizedAst`
 * before serialization (PhpParser nodes are large and not strictly
 * required for downstream reporting) — RefactorStage rebuilds them
 * on-demand from the cached members + holes when needed.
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
    private const PARSER_VERSION = 'cluster-cache-v5-framing-nul';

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

        if (($meta['parser_version'] ?? '') !== self::PARSER_VERSION) return null;
        if (($meta['config_key'] ?? '') !== $this->configKey) return null;
        if (($meta['corpus_hash'] ?? '') !== $this->hashCorpus($blocks)) return null;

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
        if (!$this->isEnabled()) return;
        // Strip the heavy AST nodes before serialization — they're
        // rebuilt on demand by RefactorStage when actually needed.
        $stripped = [];
        foreach ($clusters as $c) {
            $copy = clone $c;
            $copy->generalizedAst = null;
            $stripped[] = $copy;
        }
        try {
            $blob = serialize(['clusters' => $stripped]);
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
        if (!str_starts_with($prefix, self::MAGIC . "\n")) return null;
        $bodyStart = strlen(self::MAGIC) + 1;
        $end = strpos($prefix, "\n\n", $bodyStart);
        if ($end === false) return null;

        $meta = [];
        foreach (explode("\n", substr($prefix, $bodyStart, $end - $bodyStart)) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) return null;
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
