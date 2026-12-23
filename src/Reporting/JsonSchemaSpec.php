<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

/**
 * Versioned schema descriptor for {@see JsonReporter}'s output.
 *
 * The phpdup CLI is the contract surface for editor / IDE integrations
 * (PhpStorm plugin, language server, third-party dashboards). When the
 * JSON shape changes the schema version bumps so consumers can reject
 * incompatible payloads loudly instead of silently mis-parsing.
 *
 * Backward-compatibility rules (semver-ish):
 *
 *   - Adding a new field at any nesting level → MINOR bump.
 *   - Removing or renaming a field, changing a field's type, or
 *     removing a value from an enum → MAJOR bump.
 *
 * Consumers should treat MAJOR mismatches as hard errors and MINOR
 * mismatches as warnings (existing fields still parse).
 *
 * NUMERIC RENDERING — the int-when-integral law (once-092, class-wide):
 *
 *   Every key this class declares `float` emits through
 *   {@see \Phpdup\Util\Num::json()}: rounded to the contract precision
 *   and COLLAPSED TO A JSON INTEGER when the rounded value is whole —
 *   a `similarity` of 1.0 ships as the bytes `1` (the goldens pin
 *   exactly this). The rule governs the WHOLE float class, not any one
 *   field: `clusters[].similarity`/`confidence`/`safety`/
 *   `hole_coverage`, `pairs[].matchScore`, the
 *   `declared_twins[].similarity` rows, the config thresholds
 *   `similarity_threshold` / `tree_threshold` /
 *   `max_hole_coverage`, and the rollup coverage fields. (An earlier
 *   note disclosed the behaviour for a single key; this paragraph is
 *   its class-wide replacement.)
 *
 *   Why: PHP's serializer renders whole-valued floats differently
 *   across minor versions (8.3 emits `1`, 8.4+ emits `1.0` for
 *   float(1)) and no ini knob unifies them — integer bytes are the one
 *   rendering every supported version agrees on, so the collapse is a
 *   deliberate version-invariance law, not a type change: no MAJOR is
 *   owed and none is implied. Consumers must parse a declared-float
 *   key as JSON NUMBER: a strict typed data class (Kotlin/TS `double`)
 *   has to accept int bytes for whole values; non-whole values keep
 *   their (version-identical) shortest-decimal float rendering. Under
 *   a `float` declaration a value is never anything but a JSON number
 *   — only the int/float type TAG of whole values moves.
 *
 *   - CONDITIONAL-KEY CARVE-OUT (codified 2026-11-29 on the merged
 *     class_shape @7ae44a8 + idiom_census @56638a8 precedent — since
 *     joined by cluster_history (item 4.2), vendored_duplicates (item
 *     5.2, W2b) and corpus_rollups (item 2.2, ROLLUP); MINE-D r1 m-1):
 *     a key that EMITS ONLY
 *     under an opt-in demand knob and stays ABSENT from every default
 *     payload is NOT a version event — the default bytes do not move, so
 *     no consumer's parse changes. The armed spelling rides the
 *     declaration methods (summaryShape()'s armed flags +
 *     censusBlockShape()/rollupBlockShape()). A bump is still owed for
 *     UNCONDITIONAL new keys or widened default emission (widening what
 *     is EMITTED for an existing key remains a version event — §4's rule
 *     unchanged).
 *
 * GOVERNANCE (once-S55):
 *
 *   (a) Byte-governance. The rules above govern the EMITTED PAYLOAD —
 *       the JSON bytes of {@see JsonReporter::build()} output — not the
 *       text of this class. Changing a declaration here to admit a
 *       value the emitter already produces (or can produce defensively
 *       without notice) is NOT a version event: the bytes are
 *       unchanged, so no consumer's parse changes. Adding, removing or
 *       retyping a KEY, or widening what is EMITTED for an existing
 *       key, IS a version event and takes the bump its rule names.
 *
 *   (b) 1.5 exception — retroactive note (once-061 / API-10). 1.5
 *       widened the element type of `holes[].observed` from string to
 *       string|null (a structural gap became JSON null instead of the
 *       '<missing>' impostor string). Under a strict reading of
 *       "changing a field's type" above that is a MAJOR, and 1.5
 *       shipped it under MINOR. The widening was the whole intent of
 *       the release and its justification: no 1.4 consumer could
 *       branch on the difference (the impostor was junk either way —
 *       see 1.5's own note below), so the rule's purpose — loud
 *       rejection of payloads that cannot parse — was never at risk.
 *       Shipped versions are not rewritten: 1.5 stands as emitted,
 *       and consumers take `observed: (string|null)*` as the law of
 *       >= 1.5 payloads. The rule above stays verbatim for FUTURE
 *       changes: any later element-type or key-type widening is a
 *       MAJOR. This note is the record that 1.5 was an exception, not
 *       a precedent.
 *
 *   (c) Sentinel admission — holes[].placeholder (once-S55,
 *       adjudicating output-S51/S57's '__cap' against this shape).
 *       The retired printable absent sentinel needs no admission:
 *       since 1.7 it is not a payload value at all (canonicalised to
 *       null by JsonReporter::isAbsenceRow, see holeShape()); the
 *       cache-residual '<missing>' is normalised there as well. The
 *       one printable sentinel that legitimately rides holes[] is
 *       AntiUnifier::CAP_SENTINEL '__cap': a routed oversized cluster
 *       whose evidence was never unified carries a single synthetic
 *       '__cap' row (all-absence, degraded:true) declaring exactly
 *       that. It is signature-inert (SignatureBuilder skips it) and
 *       config-relevant only through the cluster's re_expressed
 *       stance. Consumers must not treat an unknown placeholder as a
 *       malformed payload; an unfilled '__cap' row means degraded
 *       evidence, never a parse bug.
 */
final class JsonSchemaSpec
{
    /**
     * 1.10 (minor, additive — E-25, once-058): `summary.total_lines`
     * joins as a TRAILING unconditional int|null — the scanned-LINES
     * denominator (FileScanner counts lines at admission; ScanningStage
     * commits the sum over its deduped survivor set, so the population is
     * exactly the files `summary.files` counts, measured in lines).
     * duplicate DENSITY becomes client-derivable:
     * `summary.duplicated_lines / summary.total_lines` — previously the
     * payload carried only the numerator, so no consumer could tell
     * whether 200 duplicated lines meant 2 % of a monorepo or 60 % of a
     * scaffold. int|null posture like the accounting buckets: null when
     * the producer never committed a denominator (library/server
     * hand-built Reports; a cancelled run — a partial walk is never
     * presented as a full denominator), 0 when an empty corpus was
     * measured. An ALWAYS-emitted key, so this is a version event (the
     * §22-36 conditional-key carve-out does not apply). No key removed,
     * retyped or moved: 1.10 consumers parse 1.9 payloads untouched,
     * 1.9 consumers ignore the extra trailing key per the standing
     * trailing-additive law.
     *
     * 1.9 (minor, additive — owner ruling 2026-12-03 row 4b, output-S30,
     * PDD-PD-DETECT-09): `summary.type_1_pairs_minted` joins as a TRAILING
     * unconditional int (count of pair rows across `clusters[]` carrying
     * matchTier 'exact-hash'). The exact tier no longer ships empty
     * pairs: every ExactHash/1.0 bucket mints its complete C(n,2)
     * adjacency ladder at score 1.0, block ids in strcmp order
     * (Clusterer::mintExactPairs()); no per-row key is added — matchTier
     * already discriminates the mint from the scored edges. The near-dup
     * emit is byte-identical: type-2/3 clusters keep exactly their scored
     * rows, so machine consumers can no longer under-count the highest-
     * confidence class. RollupAnalyzer::pairsOf() recomputes the same
     * C(n,2) law over its seed groups — the mint agrees with that shape.
     * No key removed, retyped or moved:
     * 1.9 consumers parse 1.8 payloads untouched.
     *
     * 1.8 (minor, additive — the owner-opened 1.7→1.8 emit window,
     * improve_logic items 0.6/1.2 + rulings row 3): five TRAILING keys
     * in `summary` and four in the `config` echo. Every 1.7 field keeps
     * its name, type and position, so 1.7 consumers parse 1.8 payloads
     * untouched.
     *
     *   summary: `blocks_oversized` (int|null — blocks the extraction
     *   size ceiling left FULLY invisible; item 0.6's honesty counter,
     *   null = producer does not track, mirroring the 1.2 accounting
     *   posture), `scan_notes` (list<string> — the FileScanner skip
     *   notes cross the Report carrier once signal-free producers keep
     *   emitting []), `parse_failures` (list<object{file:string,
     *   message:string}>), `clusters_replayed` (bool|null — whether the
     *   cluster cache answered this run) and `ml_status` (string|null —
     *   'off' | 'idle' | 'reachable' | 'unreachable' for the run's
     *   MASTER-SIDE pair-scoring client; null = no ML client wired.
     *   Fork-zone workers dial their own endpoints and those dials are
     *   invisible here — the field states the master's knowledge, never
     *   a fabrication).
     *   config: `max_hole_coverage`, `score_mode`, `scope` (the three
     *   knobs once-S55 parked for exactly this window — rulings row 3
     *   opens it) and `window_oversized` (bool — the item-1.2
     *   statement-window extraction posture this commit ships).
     *
     * The three scan-signal carriers (scan_notes/parse_failures/
     * clusters_replayed) were staged on Report by once-S37 with the
     * promise that their JSON emit lands together with this bump; the
     * promise is kept here, in this commit.
     *
     * 1.7 (minor, semantic correction inside existing keys): canonical
     * absence (php-dup-finder-output-019). A hole's `observed` list nulls
     * EVERY absence row: the canonical in-memory marker (Hole::MISSING)
     * now carries structural gaps, never-gathered rows and verified
     * optional-segment absences alike — the retired printable absent
     * sentinel is no longer a data value (stale payloads still normalize
     * to null here; pre-5.4 '<missing>' still lifts `degraded`, a
     * sentinel row never did). Consequence for optional holes: on
     * `degraded:false`, a null row states a VERIFIED absence — the member
     * provably lacks the segment; on `degraded:true`, null rows are
     * honestly ambiguous (some were never observed).
     * `present_in_members` is corrected to list members with a genuine
     * VALUE row: absence-marked members are not present, so the indices
     * are computed from per-member rows, never the deduped `observed`
     * set, and a gap row no longer counts as present (the pre-1.7 bug).
     * No key is added, removed or retyped — consumers parsing 1.6 parse
     * 1.7 untouched; the correction is in what null rows can now mean.
     *
     * 1.6 (minor, additive): item 5.3 placement advice. Every cluster gains
     * one TRAILING key `placement` — {shape, rationale, same_host,
     * lca_namespace, host_packages} classifying where the extraction should
     * live ('move' | 'expression_function' | 'data_table' |
     * 'defaulted_function' | 'parameterized_function'). host_packages is a
     * sorted package-name list only when members span >=2 scan roots with
     * parseable composer manifests; otherwise null with the reason folded
     * into `rationale` (conservative mode — no canonical-usage probe
     * exists, so placement answers host topology, never call dominance).
     * All 1.5 fields keep name, type and position.
     *
     * 1.5 (minor, additive): item 5.4 extraction-quality evidence. Every
     * cluster grows six TRAILING keys — `template` (canonical template
     * identity: the medoid when recorded, else members[0]), `source`
     * (capped template text + truncation flag), `evidence_diff` (capped
     * unified diff template↔median-scored peer, null when there is no
     * peer/difference), `hole_coverage` (0..1 fraction of the template
     * inside holes, null without an AST), `re_expressed` (bool: the
     * operator's `max_hole_coverage` stance is exceeded) and
     * `hole_fragment` (the longest hole-free statement run, set only when
     * re_expressed). Every hole object gains a trailing `degraded` bool,
     * and entries in `holes[].observed` may now be null — a structural gap
     * ("member had no node here") is JSON null, not the old `<missing>`
     * impostor string. All 1.4 fields keep name, type and position, so 1.4
     * consumers parse 1.5 payloads untouched; a consumer that stringified
     * `observed` unfiltered was already rendering junk.
     *
     * 1.4 (minor, additive): item 5.1 repo/scope surfacing — trailing
     * `scope` key on every cluster ('single' | 'multi', computed from
     * the members' repo labels) plus trailing `repo` and `scope` keys
     * on every cluster member (scan-root basename / 'single' or the
     * repo label; '' when the path matched no configured root). Every
     * 1.3 field keeps its name, type and position, so 1.3 consumers
     * parse 1.4 payloads untouched. The `--scope` filter and
     * `--score-mode` knob change WHICH clusters and WHICH scores are
     * emitted, never the shape; defaults reproduce 1.3 semantics
     * exactly (score-mode global is byte-identical math).
     *
     * 1.3 (minor, additive): trailing `declared_twins` top-level key —
     * the item 4.3 claim-vs-reality table (one entry per doc-comment
     * twin declaration, verdicts holds|drifted|unresolved|unmeasurable|
     * harvested). Every 1.2 field keeps its name and type — including
     * `clusters[].id`, whose VALUES moved to the canonical FindingId
     * stream (item 4.4), a value change, not a shape change. 1.2
     * consumers parse 1.3 payloads untouched; per the rules above a
     * MINOR bump is a warning, not an error.
     *
     * 1.2 (minor, additive): four trailing file-accounting keys in
     * `summary` (files_scanned, files_reused, files_processed,
     * files_without_blocks). Every 1.1 field keeps its name and type, so
     * 1.1 consumers parse 1.2 payloads untouched.
     */
    public const SCHEMA_VERSION = '1.10';

    /**
     * THE one object-shape skeleton (E-43, once-156). Every *Shape()
     * declaration below is a field map handed through this venue instead
     * of a hand-rolled literal return — the map IS the shape: keys in
     * emission order, each value the published type-doc string. The
     * venue returns it verbatim BY DESIGN: these arrays are the consumer
     * contract (AGENTS.md's SCHEMA_VERSION law), so unification must
     * never smuggle in a normalisation — a future skeleton behaviour (a
     * guard, a canonicalisation, a required-bookkeeping leg) lands here
     * once and every builder inherits it in the same commit. The belt
     * tests/Unit/Reporting/JsonSchemaSpecShapeTest.php pins every
     * builder's exact output array, which keeps this identity honest.
     *
     * @param array<string,string> $fields
     * @return array<string,string>
     */
    private static function objectShape(array $fields): array
    {
        return $fields;
    }

    /**
     * Top-level shape of {@see JsonReporter::build()} output. This is
     * a documentation-grade reference — not a JSON-Schema validator.
     *
     * @return array<string, string>
     */
    public static function topLevelShape(): array
    {
        return self::objectShape([
            'phpdup_version'  => 'string',
            'schema_version'  => 'string',  // mirrors SCHEMA_VERSION
            'summary'         => 'object',
            'config'          => 'object',  // echo of the run config; see configShape()
            'clusters'        => 'list<object>',
            'declared_twins'  => 'list<object>  // item 4.3, trailing (1.3); see declaredTwinShape()',
        ]);
    }

    /**
     * Shape of one `declared_twins` row (item 4.3). All values are
     * JSON scalars or null: `keyword` is the lowercased declaration
     * phrase; `reference` the path/symbol it names; `kind` is
     * 'claim' | 'directive' (@phpdup-ignore harvest); `similarity` is
     * the best measured Jaccard (null when unresolvable/unmeasurable);
     * `verdict` is 'holds' | 'drifted' | 'unresolved' | 'unmeasurable'
     * | 'harvested'; `cluster_id` links the claimant's cluster when it
     * is one (canonical FindingId, item 4.4); `finding_id` is set only
     * for directive rows.
     *
     * @return array<string, string>
     */
    public static function declaredTwinShape(): array
    {
        return self::objectShape([
            'file'          => 'string',
            'keyword'       => 'string',
            'reference'     => 'string',
            'kind'          => 'string',
            'line'          => 'int',
            'comment'       => 'string',
            'finding_id'    => 'string|null',
            'target_file'   => 'string|null',
            'target_blocks' => 'int',
            'similarity'    => 'float|null',
            'cluster_id'    => 'string|null',
            'verdict'       => 'string',
        ]);
    }

    /**
     * Shape of the `summary` object (the four file-accounting keys are
     * trailing-additive since schema 1.2; the six original keys predate
     * versioning). The legacy `files` key means
     * "files scanned" and keeps its historical position; `files_scanned`
     * restates it. The three accounting buckets are `int|null`: null is
     * emitted by producers that predate per-bucket tracking (library API,
     * server workers) and means "not tracked", distinct from 0 = tracked
     * and empty. When non-null, scanned = reused + processed +
     * without_blocks + parse_errors (see JsonReporter). Since 1.8 five
     * further trailing keys ride here — blocks_oversized (the item-0.6
     * extraction-honesty counter, block-level: it is deliberately NOT
     * part of the file-balance identity above), the three once-S37
     * scan-signal carriers, and summary.ml_status (see the 1.8 changelog
     * on SCHEMA_VERSION).
     *
     * @param bool $armed true asks for the shape of an ARMED run
     *     (idiom_mining on): the unconditional keys above plus the
     *     conditional trailing `idiom_census` block. The default false
     *     states the key set of every ordinary payload — the belts
     *     (JsonReporterTest, CliSmokeTest) pin THAT set against real
     *     bytes, and the conditional key rides only the armed spelling
     *     so an unarmed payload carrying it stays the pin-failure it is
     *     (item 3.1 ingestion, MINE-D; the 2.3 class_shape precedent one
     *     level down).
     * @param bool $historyArmed true asks for the item-4.2 armed shape:
     *     the trailing conditional `cluster_history` block (after
     *     idiom_census when both arm), same demand-armed law — an unarmed
     *     payload carrying it stays a pin-failure (MINE-D §4 ruling:
     *     demand-armed keys ride the current schema with the armed shape
     *     spelled here; NO SCHEMA_VERSION change).
     * @param bool $vendoredArmed true asks for the item-5.2 armed shape:
     *     the trailing conditional `vendored_duplicates` block (after
     *     cluster_history when both arm), same demand-armed law — the
     *     arm is an armed --scope run (info-doc §5.2: "auto-demote
     *     vendored↔vendored under --scope"), and an unarmed payload
     *     carrying it stays a pin-failure (NO SCHEMA_VERSION change).
     * @param bool $callsArmed true asks for the item-3.5 armed shape
     *     (MINE-E): the trailing conditional `call_sequences` block
     *     (after vendored_duplicates when all arm), same demand-armed
     *     law; likewise $literalsArmed for the item-3.3
     *     `literal_census` block. Callers should pass named arguments —
     *     eight positional booleans is exactly the shape this family must
     *     not silently shuffle.
     * @param bool $rollups true asks for the shape of a corpus_rollups-
     *     ARMED run (item 2.2, ROLLUP): the base keys plus the
     *     conditional trailing `rollups` block (last when all arm). Same
     *     carve-out posture — an unarmed payload never grows the key, so
     *     no version event rides it.
     * @param bool $themes true asks for the shape of a themes-ARMED run
     *     (item 6.4, THEME): the conditional `themes` block after
     *     `rollups` when both arm. Same carve-out posture — demand-armed
     *     conditional key, declared armed shape, NO SCHEMA_VERSION event.
     * @param bool $scopeLabels true asks for the shape of a scope_labels-
     *     armed run (item 5.1, ladder leg): the base keys plus the
     *     conditional trailing `scope_counts` block (last when all arm),
     *     same carve-out posture — an unarmed payload never grows the
     *     key, no version event; the cluster-level companions (member
     *     `package`, `scope_ladder`) are declared in clusterShape().
     *
     * @return array<string, string>
     */
    public static function summaryShape(
        bool $armed = false,
        bool $historyArmed = false,
        bool $vendoredArmed = false,
        bool $callsArmed = false,
        bool $literalsArmed = false,
        bool $rollups = false,
        bool $themes = false,
        bool $scopeLabels = false,
    ): array {
        $shape = self::objectShape([
            'files'                => 'int',   // = files scanned (historical key)
            'blocks'               => 'int',
            'parse_errors'         => 'int',
            'clusters'             => 'int',
            'duplicated_lines'     => 'int',
            'total_impact'         => 'int',
            'files_scanned'        => 'int',
            'files_reused'         => 'int|null',
            'files_processed'      => 'int|null',
            'files_without_blocks' => 'int|null',
            // 1.8 trailing (items 0.6 / S37 carriers / S70 ml):
            'blocks_oversized'     => "int|null  // item 0.6: blocks the size ceiling left fully invisible; fresh-extraction count, null = untracked producer",
            'scan_notes'           => 'list<string>  // FileScanner skip notes (once-S37 carrier, emitted since 1.8); [] when the producer tracked none',
            'parse_failures'       => 'list<object{file:string,message:string}>  // per-file parse errors (once-S37 carrier, emitted since 1.8)',
            'clusters_replayed'    => 'bool|null  // cluster-cache replay happened (once-S37 carrier); null = untracked',
            'ml_status'            => "string|null  // master-side ML pair client: 'off'|'idle'|'reachable'|'unreachable'; null = no client wired (fork-zone dials invisible — E2 disclose)",
            // 1.9 trailing (output-S30, PDD-PD-DETECT-09): the mint counter
            // — type-1 pair rows the exact-hash bucket ladder contributed
            // to this payload. Unconditional: every run states the number
            // (0 when no exact bucket exists), so consumers never parse a
            // presence-dependent shape.
            'type_1_pairs_minted'  => 'int  // pair rows at matchTier exact-hash across all clusters (output-S30 mint)',
            'total_lines'          => 'int|null  // scanned-LINES denominator over the admitted, deduped file set (E-25/once-058; density = duplicated_lines/total_lines client-side; null = producer never committed a denominator, 0 = measured empty)',
        ]);
        if ($armed) {
            $shape['idiom_census'] = 'object  // item 3.1 ingestion: the census block (see censusBlockShape()); present ONLY on idiom_mining-armed runs — an unarmed payload never grows this key (frozen goldens, 2.3 class_shape posture)';
        }
        if ($historyArmed) {
            $shape['cluster_history'] = 'object  // item 4.2: the git-history correlation block (see historyBlockShape()); present ONLY on history-armed runs — an unarmed payload never grows this key (frozen goldens, same demand-armed posture as idiom_census)';
        }
        if ($vendoredArmed) {
            $shape['vendored_duplicates'] = 'object  // item 5.2 (W2b): the vendored-duplicates demotion section (see vendoredBlockShape()); present ONLY on --scope-armed runs (an unarmed or scope=all payload never grows this key — frozen goldens, same demand-armed posture as idiom_census/cluster_history)';
        }
        if ($callsArmed) {
            $shape['call_sequences'] = 'object  // item 3.5 (MINE-E): the call-protocol block (see callBlockShape()); present ONLY on call_sequence-armed runs';
        }
        if ($literalsArmed) {
            $shape['literal_census'] = 'object  // item 3.3 (MINE-E): the literal/constant census block (see literalBlockShape()); present ONLY on literal_census-armed runs';
        }
        if ($rollups) {
            $shape['rollups'] = 'object  // item 2.2 (ROLLUP): the corpus-awareness block (see rollupBlockShape()); present ONLY on corpus_rollups-armed runs — an unarmed payload never grows this key (frozen goldens, same idiom_census/class_shape posture; no version event)';
        }
        if ($themes) {
            $shape['themes'] = 'object  // item 6.4 (THEME): the finding-themes block (see themeBlockShape()); present ONLY on themes-armed runs — an unarmed payload never grows this key (frozen goldens, same demand-armed posture as rollups; no version event)';
        }
        if ($scopeLabels) {
            $shape['scope_counts'] = 'object  // item 5.1 (ladder leg): one int per ladder word {intra-file,intra-package,cross-package,cross-repo} over the REPORTED cluster set (sum == summary.clusters, structural — ClusterScope::counts() buckets every cluster into exactly one rung). Present ONLY on scope_labels-armed runs — an unarmed payload never grows this key (frozen goldens, same demand-armed posture as idiom_census/vendored_duplicates/rollups; no version event, MINE-D §4)';
        }
        return $shape;
    }

    /**
     * Shape of the conditional `summary.idiom_census` block (item 3.1
     * ingestion, MINE-D). `hashes`/`sites` are the corpus-complete census
     * counters (two-pass memory policy lives inside the substrate);
     * `rows` is the top-ranked list of MAXIMAL idiom rows — §5c nested-
     * family suppression applied, order sites desc / files desc / hash
     * asc — capped at JsonReporter::CENSUS_TOP_ROWS (presentation bound,
     * never a counting bound). Row locations follow the substrate's
     * >=2-sites materialisation rule: a hash seen at one site carries an
     * empty list by design, and multi-site samples are capped per hash.
     *
     * @return array<string, string>
     */
    public static function censusBlockShape(): array
    {
        return self::objectShape([
            'hashes' => 'int  // distinct exact-key hashes counted across the corpus',
            'sites'  => 'int  // total occurrences counted (pre-suppression)',
            'rows'   => 'list<object{hash:string,abstract:string,nodes:int,root:string,sites:int,files:int,locations:list<string>}>',
        ]);
    }

    /**
     * Shape of the conditional `summary.cluster_history` block (item 4.2,
     * git-history correlation). `window_months` echoes the tuning bound;
     * `clusters` counts the rows presented (every cluster spanning >= 2
     * files); `omitted` is the MAX_ROWS presentation cap, never a
     * counting bound — and it is SUMMARY-ONLY: findings for clusters past
     * the cap still surface on their clusters (annotation runs over every
     * correlated fact), the cap trims only the printed rows. Each row answers the doc's four questions for one
     * cluster: per-member last committed touch (abbreviated sha +
     * UTC date; null = uncommitted member), the member's latest ALONE
     * commit inside the window with its fix|security|bug match, and the
     * same-commit co-change pair counts. Verdicts are the closed taxonomy
     * recent_lone_fix | recently_diverged | in_sync | long_drifted |
     * unmeasurable; `reason` is non-null only on unmeasurable rows (and
     * the dates-only degraded divergence), naming the fail-open cause:
     * no_repository, untracked_files, git_unavailable, git_timeout,
     * history_unparseable, uncommitted_member, cross_repository_cluster,
     * unresolvable_files, dates_only_divergence.
     *
     * @return array<string, string>
     */
    public static function historyBlockShape(): array
    {
        return self::objectShape([
            'window_months' => 'int  // the "last N months" bound (config history_window_months)',
            'clusters'      => 'int  // rows presented (>=2 distinct member files per cluster)',
            'omitted'       => 'int  // clusters beyond the MAX_ROWS presentation cap',
            'rows'          => 'list<' . self::historyRowTypeName() . '>',
        ]);
    }

    /** The row object type reused by historyBlockShape(). */
    public static function historyRowTypeName(): string
    {
        return 'object{cluster:string,'
            . 'verdict:string,'
            . 'reason:string|null,'
            . 'members:list<object{file:string,last_sha:string|null,last_date:string|null,'
            . 'lone:object{sha:string,date:string,subject:string,fix:bool}|null}>,'
            . 'co_change:list<object{a:string,b:string,times:int}>}';
    }

    /**
     * Shape of the conditional `summary.vendored_duplicates` block (item
     * 5.2, W2b). The scope-armed demotion section: `clusters` counts the
     * fully-vendored clusters pulled out of the reported slice (every
     * member file carrying a vendor signal), `lines` their total
     * distinct source lines (union span, item-6.2 counting law),
     * `omitted` is the VendoredSection::MAX_ROWS presentation cap on
     * `rows`, never a counting bound. Each row states one demoted
     * cluster's identity and evidence: `signals` are the distinct
     * vendor-marker labels that marked its files — 'vendor_dir',
     * 'composer_lock_path:<package>' (a directory spelled after a
     * package declared by a scan root's composer.lock), or
     * 'upstream_header:<family>' (a known upstream copyright header);
     * `locations` lists up to VendoredSection::MAX_LOCATIONS member
     * locations. Mixed (first-party + vendored) clusters are never
     * demoted — vendored↔vendored is the ruling's exact pair semantics.
     *
     * @return array<string, string>
     */
    public static function vendoredBlockShape(): array
    {
        return self::objectShape([
            'clusters' => 'int  // fully-vendored clusters demoted out of the scope slice',
            'lines'    => 'int  // their total distinct source lines (union spans)',
            'omitted'  => 'int  // demoted clusters beyond the MAX_ROWS presentation cap',
            'rows'     => 'list<object{id:string,kind:string,members:int,files:int,lines:int,signals:list<string>,locations:list<string>}>',
        ]);
    }

    /**
     * Shape of the conditional `summary.call_sequences` block (item 3.5,
     * MINE-E). `windows`/`sites` are the census's corpus-complete
     * counters; `rows` is the top-ranked list of MAXIMAL call-protocol
     * windows (§5c nested-family suppression applied — same shared rule
     * as the idiom census; order sites desc / files desc / names asc),
     * capped at JsonReporter::CENSUS_TOP_ROWS (presentation bound only).
     * `arg_diff` tables the constant arguments that DIFFER per slot —
     * counts are corpus-complete (the 79-false/1-true story renders in
     * full), `none` counts hole occurrences, at most
     * CallProtocolRow::ARG_VALUES_PER_SLOT tokens listed per slot.
     *
     * @return array<string, string>
     */
    public static function callBlockShape(): array
    {
        return self::objectShape([
            'windows' => 'int  // distinct enumerated windows (length 2..4) counted across the corpus',
            'sites'   => 'int  // total window occurrences counted (pre-suppression)',
            'rows'    => 'list<object{names:list<string>,length:int,sites:int,files:int,locations:list<string>,arg_diff:list<object{slot:int,call:string,values:list<object{token:string,sites:int}>,none:int}>}>',
        ]);
    }

    /**
     * Shape of the conditional `summary.literal_census` block (item 3.3,
     * MINE-E). `kinds` gives per-bucket totals for every bucket of the
     * item letter (string/array/number/skeleton/const); `sites` is the
     * census-wide occurrence counter; `rows` lists entries whose support
     * passed the per-bucket report gate (number additionally requires two
     * files), ordered kind asc / sites desc / files desc / hash asc and
     * capped at JsonReporter::CENSUS_TOP_ROWS. `roles` is the 'const'
     * bucket's decl/enum_case/use tally (single "" key elsewhere).
     * `families` clusters near-duplicate string samples by a bounded
     * edit-distance pass; `families_computed` is false exactly when the
     * pass was skipped over its distinct-entry cap (honest empty).
     *
     * @return array<string, string>
     */
    public static function literalBlockShape(): array
    {
        return self::objectShape([
            'kinds'             => 'array<string,array{entries:int,sites:int}>  // per-bucket totals, always the five bucket keys',
            'sites'             => 'int  // total literal occurrences counted across all buckets',
            'rows'              => 'list<object{kind:string,hash:string,sample:string,roles:array<string,int>,sites:int,files:int,locations:list<string>}>',
            'families'          => 'list<object{members:list<string>,sites:int,files:int}>  // near-duplicate string families (drifted copies)',
            'families_computed' => 'bool  // false = family pass skipped by its cap (rows stay exact; families empty)',
        ]);
    }

    /**
     * Shape of the conditional `summary.rollups` block (item 2.2,
     * ROLLUP — corpus-awareness rollups, filing f08). Emitted ONLY on
     * corpus_rollups-armed runs (see summaryShape()'s $rollups flag);
     * every list is presentation-capped by RollupAnalyzer's TOP_*
     * budgets with a sibling *_truncated counter, so the block is
     * bounded while its totals stay corpus-complete. Ids are
     * content-derived (path + sorted structural hashes, scan-root
     * excluded) so line shifts and unrelated file additions do not
     * churn them.
     *
     * @return array<string, string>
     */
    public static function rollupBlockShape(): array
    {
        return self::objectShape([
            'totals'                 => 'array<string,int>  // functions/methods/classes/interfaces/traits/enums/expressions/call_sites/sql_refs/sql_tableless/file_lines/declarations/files/blocks/comparable_lines/distinct_calls/distinct_sql_tables/twin_file_pairs/mirrored_directories/declared_only_pairs/direct_comparisons/seed_candidates_dropped',
            'top_files'              => 'list<object{id:string,root:string,path:string,blocks:int,comparable_lines:int,file_lines:int,declarations:array<string,int>,distinct_declarations:int,expressions:int,call_sites:int,distinct_calls:int,sql_refs:int,distinct_sql_tables:int}>',
            'files_truncated'        => 'int  // files past the TOP_FILES row cap (totals still count them)',
            'twin_pairs'             => 'list<object{a_root:string,a_path:string,b_root:string,b_path:string,a_to_b:float,b_to_a:float,seed_best:float|null,coverage:float,linked_cluster_ids:list<string>,seed_direct:bool}>',
            'pairs_truncated'        => 'int  // pairs past the TOP_PAIRS row cap',
            'mirrored_directories'   => 'list<object{dir_a:string,dir_b:string,pairs:int,coverage:float}>',
            'dirs_truncated'         => 'int  // directory pairs past the TOP_DIRS row cap',
            'declared_only_pairs'    => 'list<object{a_root:string,a_path:string,b_root:string,b_path:string,shared:string}>',
            'declared_only_truncated'=> 'int  // declared-only rows past the TOP_DECLARED cap',
        ]);
    }

    /**
     * Shape of the conditional `summary.themes` block (item 6.4, THEME —
     * grouping the REPORTED findings by shared callee vocabulary and
     * directory). Emitted ONLY on themes-armed runs (see summaryShape()'s
     * $themes flag); the theme list and every per-theme sample are
     * presentation-capped by ThemeAnalyzer's TOP_* budgets with sibling
     * *_truncated counters, while totals and per-theme cluster counts
     * stay full. Semantic labels ("outbound HTTP" as a phrase) are item
     * 8.2's LLM layer; until then a label is the seed token plus its
     * dominant directory, joined heuristically and disclosed. Theme ids
     * are content-derived (kind + seed), never positional.
     *
     * @return array<string, string>
     */
    public static function themeBlockShape(): array
    {
        return self::objectShape([
            'basis'  => 'object{call_census:bool}  // false = the vocabulary degraded to pattern tags only (call_sequence unarmed for this run) — disclosed, never silent',
            'totals' => 'object{clusters:int,themed_clusters:int,themeless_clusters:int,themes:int}  // themeless_clusters is the honest residual: findings no theme claimed',
            'themes' => 'list<object{id:string,kind:string,seed:string,label:string,clusters:int,lines:int,dominant_dir:string,dirs:list<string>,dirs_truncated:int,vocabulary:list<string>,vocabulary_truncated:int,cluster_ids:list<string>,cluster_ids_truncated:int}>',
            'themes_truncated' => 'int  // themes past the TOP_THEMES row cap (totals still count them)',
        ]);
    }

    /**
     * Shape of the `config` echo block. The block states the
     * configuration the report was produced under, so a consumer can
     * reproduce the payload from the same inputs. Its key set is
     * exactly what JsonReporter::build() emits — governed here for the
     * first time by once-S55; declaring it changes no bytes.
     *
     * Three operator knobs — max_hole_coverage, score_mode and scope —
     * were parked here un-echoed by once-S55: the config block is a
     * key-set contract, not a full dump, and adding emitted keys is a
     * MINOR version event requiring the owner's 1.7→1.8 emit window
     * (plan "Shared resources"; the omission was DISCLOSED, never
     * silently dropped — once-S55 STOP row, reviews/exec/once-S55.impl.md).
     * The window opened (rulings row 3: three config-echo knobs +
     * ml_status + scan-signal keys), and this commit ships the bump: all
     * three now echo, together with `window_oversized` — the item-1.2
     * extraction posture added in the same release, bound into the
     * cache keys so the echo states what the run actually did.
     *
     * @return array<string, string>
     */
    public static function configShape(): array
    {
        return self::objectShape([
            'paths'                => 'list<string>',
            'min_block_size'       => 'int',
            'normalization_mode'   => "string  // 'strict' | 'default' | 'aggressive'",
            'similarity_threshold' => 'float  // Num::json-normalized',
            'tree_threshold'       => 'float  // Num::json-normalized',
            'min_cluster_impact'   => 'int',
            // 1.8 trailing (the window once-S55 parked for):
            'max_hole_coverage'    => 'float  // Num::json-normalized',
            'score_mode'           => "string  // 'global' | 'per-repo' | 'typed'",
            'scope'                => 'string',
            'window_oversized'     => 'bool  // item 1.2 extraction posture',
        ]);
    }

    /**
     * Shape of one `clusters[].pairs` row: the four originals
     * (blockA/blockB/matchTier/matchScore) predate versioning and 1.9
     * adds NO per-row key — matchTier already discriminates, and a
     * uniform declaration would have moved every type-2/3 golden row.
     *
     * WHAT THE ROWS HOLD (since 1.9, output-S30, PDD-PD-DETECT-09):
     * every type-1 ExactHash/1.0 cluster (structural-hash buckets)
     * carries its COMPLETE C(n,2) all-pairs ladder — minted by
     * Clusterer::mintExactPairs(), each row matchTier='exact-hash',
     * matchScore=1.0, blockA/blockB in strcmp-ascending id order.
     * Near-dup tiers keep exactly their scored edges: matchTier = the
     * accepting tier (jaccard | jaccard-unverified | containment | ir |
     * ml). Clusters grouped without per-pair scoring and without an
     * exact hash bucket carry [] (single-member defensive clusters,
     * legacy empty payloads). Machine consumers can therefore count
     * clone adjacency for the highest-confidence class from the payload
     * alone — rows at matchTier 'exact-hash' are total, and the summary
     * counter type_1_pairs_minted states the same number pre-aggregated.
     *
     * @return array<string, string>
     */
    public static function pairShape(): array
    {
        return self::objectShape([
            'blockA'     => 'string',
            'blockB'     => 'string',
            'matchTier'  => 'string',
            'matchScore' => 'float',
        ]);
    }

    /**
     * @return array<string, string>
     */
    public static function clusterShape(): array
    {
        return self::objectShape([
            'id'                     => 'string',
            'kind'                   => "string|null  // the members' shared block kind (method/function/...); null only when the cluster carries no members (defensive — never pipeline-emitted). Governed nullable by once-S55 to match JsonReporter::clusterPayload()'s emission; populating a member-less cluster is a producer bug, not a consumer branch",
            'exact'                  => 'bool',
            'similarity'             => 'float',
            'confidence'             => 'float',
            'safety'                 => 'float',
            'impact'                 => 'int',
            'pattern_tags'           => 'list<string>',
            // Item 2.3: FIRST of the three CONDITIONAL keys in this
            // shape — class_shape / subsumes / scope_ladder (the members
            // row's armed 'package' and placement's armed 'canonical'/
            // 'lca_directory' are conditional keys of their SUB-object
            // shapes, declared there). EMISSION ORDER: JsonReporter::
            // clusterPayload() appends all three TRAILING, after
            // 'placement' — this entry's textual spot (between
            // pattern_tags and outlier_members) is a declaration-site
            // reading position, not an emit claim (once-S168). The guard
            // is structural: emitted when the cluster's FIRST member is
            // a class block — '--kinds class' is the deliberate arm —
            // and no byte-frozen golden carries the key, so every
            // default-run payload measured today keeps its historical
            // key set. Value:
            // {shape_exact: bool, class_names: list<string>,
            //  shared_methods: map<method, {members_with_method: int,
            //  distinct_strict_hashes: int, distinct_fold_hashes: int,
            //  verdict: identical-in-all|parameterizable|divergent}>}
            'class_shape'            => '?object  // present ONLY on opt-in class-kind clusters (item 2.3)',
            // Item 6.3: SECOND CONDITIONAL cluster key (the class_shape
            // comment states the real set and the trailing emission
            // order) — present ONLY on idiom_mining-armed runs whose
            // subsumption fold attributed families to this maximal
            // cluster (the "annotate, do not multiply" surface of the
            // fold; unarmed payloads never grow this key, frozen goldens
            // unchanged). Emits TRAILING, after 'placement', between
            // class_shape and scope_ladder.
            'subsumes'               => '?list<string>  // ids of clone families folded under this maximal cluster (item 6.3, conditional)',
            'outlier_members'        => 'list<int>',
            'architectural_findings' => 'list<object>',
            'signature'              => 'string|null',
            'members'                => "list<object>  // trailing repo/scope keys since 1.4 (item 5.1); an armed scope_labels run adds a further trailing package key (composer name of the nearest in-root manifest, degrading to the repo label, '' only without a root match) — conditional, unarmed member rows never carry it",
            'pairs'                  => 'list<object>',
            'holes'                  => 'list<object>  // trailing `degraded` bool since 1.5; `observed` entries may be null — any absence row, since 1.7 see holeShape()',
            'scope'                  => "string  // 'single' | 'multi' — item 5.1, trailing (1.4)",
            'template'               => "?object  // {id,file,start,end} canonical template — item 5.4, trailing (1.5)",
            'source'                 => "object  // {text:string|null,truncated:bool} capped template source (200 lines / 8 KiB) — trailing (1.5)",
            'evidence_diff'          => "?object  // {member,file,start,end,diff,truncated} capped (120 lines / 6 KiB) diff vs median peer; null = no peer, no pair evidence, or identical text — trailing (1.5)",
            'hole_coverage'          => 'float|null  // 0..1 fraction of template AST inside hole subtrees — trailing (1.5)',
            're_expressed'           => 'bool  // hole_coverage > config max_hole_coverage (default 1.0: never) — trailing (1.5)',
            'hole_fragment'          => "?object  // {stmt_start,stmt_length,code,truncated} longest hole-free stmt run, set only when re_expressed — trailing (1.5)",
            'placement'              => 'object  // {shape,rationale,same_host,lca_namespace,host_packages} — item 5.3, trailing (1.6); see placementShape()',
            // Item 5.1 (ladder leg): THIRD CONDITIONAL cluster key — and
            // the one entry already printed in its true emission spot:
            // clusterPayload() appends it LAST, after 'placement' (and
            // after class_shape/subsumes when those arms are on too).
            // Once-S168: this array's text keeps class_shape/subsumes at
            // their historical reading positions; the comments above are
            // the emission-order authority, matching clusterPayload().
            'scope_ladder'           => "?string  // CONDITIONAL (scope_labels-armed runs only): 'intra-file'|'intra-package'|'cross-package'|'cross-repo' — the coarsest true rung from the members' file/package/repo labels (item 5.1 ladder leg; demand-armed posture, no version event, MINE-D §4)",
        ]);
    }

    /**
     * Shape of one `holes[]` entry (item 5.4, canonicalized by output-S27).
     * `observed` is the deduped value set; a null entry means the member's
     * row was an ABSENCE of some kind — a structural gap, a never-gathered
     * row, or a verified optional-segment absence (since 1.7 all three are
     * the one canonical in-memory marker). On optional holes the
     * `degraded` flag states which reading applies: false means every
     * null row is VERIFIED absence (the member provably lacks the
     * segment); true means incomplete evidence, and the printable
     * pre-1.7 sentinel plus pre-1.5 cache-resident `<missing>` are
     * normalized to null on emission (only the latter lifts `degraded`,
     * exactly as before 1.7). `present_in_members` lists the members
     * with a genuine value row — absence-marked indices never appear,
     * so it is computed positionally from the per-member rows.
     *
     * One placeholder VALUE is sanctioned beyond the unifier's own
     * names: '__cap' (AntiUnifier::CAP_SENTINEL) — the synthetic
     * all-absence, degraded:true row a routed oversized cluster carries
     * in place of un-unified evidence. It is signature-inert and never
     * a parse bug; see the governance note (c) on this class (once-S55).
     *
     * @return array<string, string>
     */
    public static function holeShape(): array
    {
        return self::objectShape([
            'placeholder'        => "string  // unifier placeholder name, or the sanctioned '__cap' degraded-evidence marker (governance (c))",
            'kind'               => 'string',
            'inferred_type'      => 'string',
            'suggested_name'     => 'string',
            'observed'           => 'list<string|null>  // null = absence row (gap, never-gathered, or verified optional absence) — canonical since 1.7',
            'value_count'        => 'int',
            'degraded'           => 'bool  // trailing (1.5)',
            'present_in_members' => 'list<int>  // optional_block only; value-row indices (1.7)',
        ]);
    }

    /**
     * Item 5.3 — the placement sub-object every cluster carries since 1.6.
     * Unarmed runs keep the byte-frozen core: shape is one of 'move' |
     * 'expression_function' | 'data_table' | 'defaulted_function' |
     * 'parameterized_function', five keys total. An idiom-mining-ARMED run
     * (helper-adoption census rows present — ReportStage arms every such
     * run) grows two armed-only host forms, 'trait' (same-host trait
     * pull-up) and 'base_class' (sibling same-named method pull-up), and
     * two conditional keys: 'canonical' ({label,file,line,inline_copies,
     * is_member}, when the 3.2 canonical-copy probe hits) and
     * 'lca_directory' (when armed and the ladder needs the LCA fallback).
     * Unarmed payloads never carry any of them. host_packages is a
     * sorted list only when members span >=2 scan roots with readable
     * composer manifests; null means conservative mode (reason folded
     * into rationale).
     *
     * @return array<string,string> field-name = doc
     */
    public static function placementShape(): array
    {
        return self::objectShape([
            'shape'         => "string  // 'move'|'expression_function'|'data_table'|'defaulted_function'|'parameterized_function'",
            'rationale'     => 'string  // sentences; folds in any host-package degradation reason',
            'same_host'     => 'bool  // all members share one namespaced class',
            'lca_namespace' => "string  // longest common namespace prefix, '' when none",
            'host_packages' => 'list<string>|null  // sorted require∪require-dev intersection across >=2 roots; null = conservative mode',
        ]);
    }
}
