<?php
declare(strict_types=1);

namespace Phpdup\Ml;

use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Persistence\CacheGc;
use Phpdup\Util\Json;

/**
 * Item 8.2 — content-addressed cache for LLM verdicts, per the §8.2
 * ruling: "Cache by evidence-pack hash so reruns only pay for changed
 * findings." One file per verdict; the key folds host + model + prompt
 * version + the pack bytes, so a different endpoint, model or contract
 * never replays another's judgment.
 *
 * What is stored is judgment ONLY (title/proposal/risk/effort/intentional,
 * or the theme digest). Evidence-pack contents — and therefore any source
 * text — are NEVER written here (the ruling's "annotations ONLY, never
 * code" clause), which keeps this store safe next to the AST/cluster
 * caches it lives under. The store is an extension of the llm-* key
 * space, not the detection caches: nothing on the analyze path reads it,
 * and no detection cache key binds any llm_* knob (CacheKeyKnobReplay-
 * law: themes/corpus_rollups precedent).
 *
 * Write-mode posture (n-3, item 8.2 r1): tmp files are created at the
 * process umask and chmod'd 0600 BEFORE the rename, so the readable-
 * mode micro-window is bounded by a directory that is itself 0700 —
 * other users cannot traverse to the inode at all, and no entry ever
 * lands under its umask mode. The lockdown rides the family's shared
 * venue ({@see CacheBlob::lockMode()}, once-S89): a refused chmod is
 * counted into the cache family's one aggregate failure note instead
 * of silently leaving a verdict blob group-readable. The audit
 * DOCUMENT, by contrast, is an operator-named deliverable written at
 * default mode exactly like
 * --json/--html (intentional asymmetry: deliverables ride the operator
 * umask; internal judgment stores do not). Neither file ever carries a
 * credential — the bearer token lives only in the live request header.
 *
 * Read posture (engine-S09, engine-009): the bytes on this disk are
 * attacker-creatable wherever the cache dir sits inside a scanned tree
 * (the key is content-addressed over host/model/prompt-version/pack,
 * and every one of those inputs is guessable), so a hit is only ever a
 * candidate verdict, never a trusted one:
 *  - the engine-006 in-root trust gate ({@see AstCache::refusesInRootCacheReads()},
 *    armed by Command before dispatch) makes every get() a cold miss
 *    BEFORE a path is resolved or a byte touched — the same decoy story
 *    the AST/token stores tell;
 *  - a planted giant is refused on its stat (the family's shared
 *    {@see CacheBlob::MAX_BLOB_BYTES} admission, engine-S16 doctrine)
 *    before anything is buffered;
 *  - the decode runs through the SAME depth fence
 *    MlPairClient::parseVerdict() holds on wire responses
 *    (json_decode depth 8 + JSON_THROW_ON_ERROR): an over-deep entry is
 *    a miss, not a stack hazard inside the consumers;
 *  - every decoded key must sit inside the entry family's verdict
 *    whitelist (F- slots replay annotation rows, T- slots the theme
 *    block) — a smuggled key degrades to a miss, never to a replayed
 *    field a renderer would later trust. Value shapes stay the
 *    consumers' business (annotationRowValid / normalizeThemes), the
 *    symmetric m-1 discipline this class never duplicated.
 *
 * Growth seam (E-19, php-dup-finder-once-033): the key is content-
 * addressed over the pack bytes, so every content change or re-audit
 * mints a FRESH name and the old verdict never retired — unbounded
 * growth ACROSS PROJECTS in one shared cache dir, the exact class
 * once-S36/roster-S38 fixed in every sibling cache. The seam mirrors
 * the roster-S38 posture: rank own-named entries by mtime strictly
 * AFTER the trusted publish, keep the newest self::VERDICTS_KEPT,
 * retire the beyond-cap surplus (recency is the only honest axis — the
 * key hashes the pack irreversibly, so an entry cannot be mapped back
 * to a live finding), attribute and delete ONLY names inside this
 * store's mint grammar, never eat the entry just published, trust
 * first (a link or a stranger-writable verdict dir is hands-off — the
 * EnforcesPrivateCacheDir posture this dir is minted under, re-checked
 * here for deletes), reclaim this store's own crash-stranded publish
 * temps through the CacheGc arm, and swallow every failure: put()'s
 * total bool contract answers for the WRITE, never for the sweep — a
 * cache may sit over the cap on a hostile host exactly like a refused
 * write already degrades to a miss.
 */
final class LlmPackCache
{
    private const PREFIX = 'llm-audit';

    /**
     * Verdict whitelist for F- (pack) slots: exactly the keys the wire
     * normalizer emits (LlmClient::normalizeAnnotation's annotation row).
     * A decoded entry carrying any key outside this set is not a verdict
     * this store ever wrote — it is foreign or smuggled bytes, so the
     * read degrades to a cold miss and the endpoint is re-queried. The
     * family dispatch rides the key prefix pathFor() already enforces.
     *
     * @var list<string>
     */
    private const PACK_VERDICT_KEYS = ['finding_id', 'title', 'proposal', 'risk', 'effort', 'intentional'];

    /**
     * Verdict whitelist for T- (theme) slots: the theme block
     * AuditCommand's cache-write arm stores (themes/summary/landing_order
     * — the same trio LlmClient::normalizeThemes returns).
     *
     * @var list<string>
     */
    private const THEME_VERDICT_KEYS = ['themes', 'summary', 'landing_order'];

    /**
     * Growth seam (E-19, once-033): how many verdict files the dir keeps
     * after a publish. Generous on purpose — one file per distinct
     * (host, model, prompt-version, pack) verdict, an audit landing at
     * most dozens; 512 holds a deep multi-project/multi-audit rotation
     * and retirement catches only the stale beyond-cap surplus the
     * finding indicted, never a working set.
     */
    private const VERDICTS_KEPT = 512;

    /**
     * The entry filename domain as put() mints it: pathFor()'s key
     * grammar plus the '.json' tail. The seam attributes and counts ONLY
     * these names (the roster-S38 minted-names law); anything else in
     * the dir is foreign material this store never published.
     */
    private const ENTRY_SHAPE = '/^[FT]-[0-9a-f]{64}\.json$/';

    /** Whether this instance has already run the verdict growth seam (once is enough). */
    private bool $verdictsGcDone = false;

    /**
     * @param string $dir cache root for verdicts (created 0700 on first write)
     * @param string $host endpoint host — judgments are host-scoped on purpose
     */
    public function __construct(
        private readonly string $dir,
        private readonly string $host,
        private readonly string $model,
    ) {
    }

    /**
     * Stable key for one pack verdict. The pack document is phpdup's own
     * deterministic serialization; canonical JSON of it is the content
     * hash the letter names.
     *
     * @param array<string, mixed> $pack
     */
    public function packKey(array $pack): string
    {
        try {
            // shell-S50 (json-venue consolidation): packKey is an IDENTITY
            // lane — the canonical bytes ARE the content hash, so it rides
            // the venue's wire voice (Json::encodeWire): no U+FFFD
            // substitution may fold two distinct packs onto one cache key
            // (a shared verdict for different evidence is the corruption
            // the strict encode exists to refuse). The belt itself keeps
            // its exact typed voice: the venue passes the native reason
            // through unwrapped, so the message reads byte-identically to
            // the retired json_last_error_msg() arm — loud, typed, and
            // catchable by AuditCommand's per-pack degrade arm (pinned
            // there by the source belt).
            $canonical = Json::encodeWire(
                $pack,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException('evidence pack is not JSON-encodable: ' . $e->getMessage());
        }

        return 'F-' . hash('sha256', self::PREFIX . '|' . LlmPrompts::PROMPT_VERSION . '|' . $this->host . '|' . $this->model . '|' . $canonical);
    }

    /**
     * Key for the theme-merge verdict, bound to the whole annotation set
     * so any changed finding invalidates the theme pass too.
     *
     * @param list<string> $packKeys
     */
    public function themesKey(array $packKeys): string
    {
        sort($packKeys);

        return 'T-' . hash('sha256', self::PREFIX . '|themes|' . LlmPrompts::PROMPT_VERSION . '|' . $this->host . '|' . $this->model . '|' . implode(',', $packKeys));
    }

    /**
     * @return array<string, mixed>|null null on miss, on an untrusted-in-root
     *                                    read (engine-006 gate), on over-size,
     *                                    unreadable, over-deep or key-whitelist-
     *                                    refusing bytes, or on anything that is
     *                                    not a JSON object
     */
    public function get(string $key): ?array
    {
        if (AstCache::refusesInRootCacheReads()) {
            // engine-006 trust gate, shared process-wide venue (engine-S09):
            // the store normally lives under cache_dir INSIDE the scanned
            // tree, so a cloned repository can commit a planted verdict at
            // an attacker-computable key. Refuse before resolving a path or
            // touching a byte — a cold miss re-queries the endpoint, which
            // is the honest cost of judging untrusted disk.
            return null;
        }
        $path = $this->pathFor($key);
        if ($path === null || !is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size === false || $size > CacheBlob::MAX_BLOB_BYTES) {
            // engine-S16 admission, family-wide: a planted giant is refused
            // on its stat, never buffered only to fail the decode.
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // malformed or over-deep bytes: the same depth fence
            // MlPairClient::parseVerdict() holds on wire responses
            // (engine-S09) — a miss, never a stack hazard downstream.
            return null;
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null; // corrupt or foreign-shaped entry: treated as a miss, re-queried
        }
        if (!$this->keysInsideVerdictWhitelist($key, $decoded)) {
            return null; // a smuggled key is a poisoning attempt, not a verdict
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $value
     */
    public function put(string $key, array $value): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return false;
        }
        try {
            // shell-S50: the stored verdict is a RECORD lane (the venue's
            // default voice): a hostile byte inside a verdict string lands
            // substituted in a still-valid blob instead of voiding the
            // write. The method's total bool contract is unmoved — what
            // substitution cannot save still answers `false`, the graceful
            // miss the callers already handle, never a throw.
            $encoded = Json::encode(
                $value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            );
        } catch (\JsonException) {
            return false;
        }
        $path = $this->dir . '/' . $key . '.json';
        $tmp  = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $encoded . "\n") === false) {
            @unlink($tmp);
            return false;
        }
        // once-S89: the tmp-before-rename lockdown rides the shared
        // venue — a refused chmod is counted, never silently skipped.
        CacheBlob::lockMode($tmp);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        // E-19 (once-033) growth seam, STRICTLY after the trusted publish
        // (the roster-S38 gc-after-trust ordering): the bool contract above
        // answered for the write; the sweep cannot change it.
        $this->gcVerdictSiblings($path);

        return true;
    }

    /**
     * Directory actually used (0700, judgment bytes) — audit reports the
     * location so operators can clear or inspect it.
     */
    public function directory(): string
    {
        return $this->dir;
    }

    /**
     * E-19 (php-dup-finder-once-033) growth seam — the rank-after-publish
     * kept-cap, mirroring the roster-S38 posture HistoryCache blazed:
     * after a trusted publish, rank this store's OWN-NAMED verdict files
     * by mtime, keep the newest self::VERDICTS_KEPT, retire the surplus.
     * Recency is the only honest retirement axis here (the key hashes the
     * pack irreversibly — an entry cannot be mapped back to a live
     * finding), the exact rationale roster-S35/S38 recorded for the
     * sibling caches.
     *
     * Posture (identical law, identical swallow):
     *  - at most ONCE per instance, strictly after the trusted write;
     *  - measure before delete: an unreadable tally removes nothing;
     *  - trust first: no link is followed, a stranger-writable verdict
     *    dir is hands-off (the EnforcesPrivateCacheDir posture the dir is
     *    minted under, re-checked here because pruning is deletion);
     *  - only names inside the mint grammar are attributed and counted —
     *    foreign material in a shared dir is not this seam's business,
     *    and this write's own entry is never eaten (belt);
     *  - the store's crash-stranded publish temps (once-109 residue:
     *    '<entry>.<pid>.tmp' from a killed put()) are reclaimed through
     *    the CacheGc own-grammar arm — minted shapes only, aged past the
     *    30-day publish-window ceiling, a young in-flight tmp is nobody's
     *    business;
     *  - every failure mode is swallowed: put()'s total bool contract
     *    answers for the WRITE only — the sweep never surfaces as an
     *    error, a note, or a changed return value.
     */
    private function gcVerdictSiblings(string $publishedPath): void
    {
        try {
            if ($this->verdictsGcDone) {
                return;
            }
            $this->verdictsGcDone = true;
            $dir = dirname($publishedPath);
            if ($dir === '' || is_link($dir)) {
                return;
            }
            clearstatcache(true, $dir);
            $mode = @fileperms($dir);
            if (!is_int($mode) || ($mode & 0o022) !== 0) {
                return; // stranger-writable: hands off (refused-to-write posture, mirrored for deletes)
            }
            // once-109 reclamation leg: this dir's own-grammar tmp litter
            // ('F-….json.<pid>.tmp' / 'T-….json.<pid>.tmp' shapes aged past
            // the publish-window horizon). Fresh temps are spared by the
            // arm's age gate; foreign-named temps never match the pattern.
            CacheGc::sweepTempOrphans($dir, '[FT]-*.json');
            $entries = @scandir($dir);
            if ($entries === false) {
                return; // measure-before-delete: unreadable dir, nothing is removed
            }
            /** @var array<string, int> $ages verdict file name -> its mtime */
            $ages = [];
            foreach ($entries as $entry) {
                if (preg_match(self::ENTRY_SHAPE, $entry) !== 1) {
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
                $ages[$entry] = $mtime;
            }
            if (count($ages) <= self::VERDICTS_KEPT) {
                return;
            }
            // Rank newest-first; an equal mtime resolves by name bytes so
            // the retirement set is deterministic, not a race (the
            // roster-S38 tie-break law, verbatim).
            $names = array_keys($ages);
            usort($names, static function (string $a, string $b) use ($ages): int {
                return $ages[$b] <=> $ages[$a] ?: strcmp($b, $a);
            });
            foreach (array_slice($names, self::VERDICTS_KEPT) as $entry) {
                if ($dir . '/' . $entry === $publishedPath) {
                    continue; // belt: this write's own answer survives the sweep
                }
                @unlink($dir . '/' . $entry);
            }
        } catch (\Throwable) {
            // Swallowed by law: see the posture docblock — the cache is an
            // optimisation, never an error.
        }
    }

    /**
     * Family whitelist screen (engine-S09): F- slots replay annotation
     * rows, T- slots the theme block; a decoded entry carrying any key
     * outside its family's verdict set is never replayed into the audit
     * document. Value shapes stay the consumers' contract (m-1's
     * annotationRowValid / normalizeThemes re-validation) — this leg only
     * closes the KEY space, so a hand-written blob cannot introduce a
     * field no normalizer ever emits.
     *
     * @param array<array-key, mixed> $decoded
     */
    private function keysInsideVerdictWhitelist(string $key, array $decoded): bool
    {
        $whitelist = str_starts_with($key, 'T-') ? self::THEME_VERDICT_KEYS : self::PACK_VERDICT_KEYS;

        return array_diff_key($decoded, array_flip($whitelist)) === [];
    }

    private function pathFor(string $key): ?string
    {
        // Keys are hex digests by construction; anything else is a
        // programming error (or a hostile caller) and resolves to a miss.
        if (preg_match('/^[FT]-[0-9a-f]{64}$/', $key) !== 1) {
            return null;
        }

        return $this->dir . '/' . $key . '.json';
    }
}
