# JetBrains plugin contract (PhpStorm / IntelliJ)

> Status: phpdup itself ships the **JSON contract** below. The IntelliJ
> plugin lives in a sister repo (e.g. `php-dup-finder-jetbrains`) and
> consumes phpdup's `--json` output. This document defines the
> stable interface between them.
>
> Regenerated from shipped truth (once-S39, 2026-11-23): the schema
> version, every field list, the example payloads and the exit-code
> guidance were diffed against `Phpdup\Reporting\JsonSchemaSpec`,
> `Phpdup\Reporting\JsonReporter` and live `bin/phpdup --json` probe
> runs on that date. Examples are actual tool bytes; the only edits are
> elisions inside long text values, each marked. (once-S95, 2026-11-27:
> the local exit-code table collapsed into a link-anchor of the single
> source-of-truth [docs/CLI.md § Exit codes](CLI.md#exit-codes); the
> plugin-relevant reading below was re-verified against shipped code at
> that tip.) (once-S119, 2026-12-04: Golden-fixtures blob ids
> re-anchored to `git ls-tree HEAD` after once-S55's payload re-bind
> moved the goldens; the goldens' schema label corrected 1.7→1.8, the
> probe-era 1.7 qualifiers marked historical, and a `golden-pin-parity`
> CI gate added binding the table to disk truth.) (once-S118, 2026-12-04:
> the summary/config/clusters key tables regenerated from disk — the
> 1.8 emit-window keys finally land in them (five summary, four config),
> the three conditional cluster keys (`class_shape`, `subsumes`,
> `scope_ladder`) and the eight demand-armed summary blocks are now
> declared with their arms marked, and the config echo table enumerates
> all ten keys against their `Config` ctor backing. Derivation was
> programmatic — reflection over `JsonSchemaSpec::summaryShape()` /
> `configShape()` / `clusterShape()` and the `Config` ctor of that day,
> re-verified against a live 1.8 probe's bytes; no remembered key lists.)
> (once-S168, 2026-12-04: the clusters[] table re-sorted to honor its own
> "in emission order" header — the CONDITIONAL `class_shape` and `subsumes`
> rows moved from their `JsonSchemaSpec` textual positions to their real
> trailing spots after `placement`, the order `JsonReporter::clusterPayload()`
> appends them in (verified live: `…hole_fragment, placement, class_shape`);
> `class_shape`'s arm restated to the emit guard's truth; the `kind` row's
> `string|null` re-verified against the emit path — null ⇔ the empty member
> list, the once-150 title's "placement-armed" parenthetical is not the
> condition; API-09/API-10.)
> (E-41, 2026-12-23: consumer version prose refreshed to shipped truth —
> `SCHEMA_VERSION` is `"1.10"` (1.9 and 1.10 each added one TRAILING
> summary key), the summary table gained `type_1_pairs_minted` and
> `total_lines` (15 → 17 unconditional keys), the int-when-integral
> numeric law is stated class-wide (mirroring the `JsonSchemaSpec`
> class-docblock paragraph, once-092), and the Golden-fixtures blob
> pins re-anchored to `git ls-tree HEAD tests/Golden/` — the E-25
> schema event regenerated the payloads and this table is what the
> golden-pin-parity CI gate diffs against.)

## How the plugin invokes phpdup

```bash
phpdup analyze <project-roots> \
    --json /tmp/phpdup.json \
    --plain
```

- The plugin shells out via IntelliJ's `GeneralCommandLine`. Don't
  tail stdout for findings — read the JSON file when the process
  exits `0`.
- `--plain` keeps `OutputInterface` non-decorated so the plugin's
  console window doesn't accumulate ANSI escapes.
- Exit codes: the full contract — every code, every class of failure —
  lives in the single source-of-truth table,
  [docs/CLI.md § Exit codes](CLI.md#exit-codes) (once-S95 unification;
  the rows were probe-verified and code-verified there). This document
  does not restate it. The plugin-relevant reading:
  - `0` is the only "analysis completed" trigger for the JSON read —
    and finding clusters is NOT an error: an empty `clusters` array is
    the clean signal.
  - Any non-zero, non-`130` exit means there is no usable payload to
    parse (the run was refused, halted, or gated before or at
    reporting).
  - `130` (SIGINT, first press) is the honest-partial case: the pump
    stops cooperatively but the reporting stage still runs, so the
    `--json` file IS written with a **partial** payload, and the CLI
    prints `phpdup: cancelled by user — partial report rendered`.
    Treat the result as incomplete evidence, never as a clean scan,
    and never as a crash.

## JSON shape (schema 1.10)

The phpdup JSON output carries a `schema_version` string
(`Phpdup\Reporting\JsonSchemaSpec::SCHEMA_VERSION`, currently `"1.10"`)
at the top level. The full per-version history lives in that class's
docblock; the bump rules are:

| Bump | Trigger (per `JsonSchemaSpec`) | Plugin MUST | Plugin SHOULD |
|------|--------------------------------|-------------|---------------|
| MAJOR (`1.x` → `2.x`) | a field removed or renamed, a field's type changed, or an enum value removed | refuse to load; tell user to update plugin | log a clear error |
| MINOR (`1.6` → `1.7`) | a field added at any nesting level (always in TRAILING position), or semantics corrected inside existing keys (1.7 was exactly this) | load anyway; ignore unknown keys | warn that some fields may be unfamiliar |

Because minor-bump fields are trailing, a consumer that parses `1.6`
parses `1.7` untouched, and a lenient parser reads any future minor
payload the same way. Never rely on key order (see *Stability
contract*).

**Numeric rendering (class-wide rule).** Every key this contract
declares `float` ships through `Phpdup\Util\Num::json`: rounded to the
contract precision and collapsed to a JSON INTEGER whenever the rounded
value is whole — `"similarity": 1` (never `1.0`) is real shipped bytes,
visible in the config echo and cluster examples below and pinned by
the goldens. The rule covers the whole float class — `clusters[].similarity`
/ `confidence` / `safety` / `hole_coverage`, `pairs[].matchScore`,
`declared_twins[].similarity`, the config thresholds
`similarity_threshold` / `tree_threshold` / `max_hole_coverage`, and
the rollup coverage fields — not any single key. It is deliberate
version-invariance (PHP 8.3 serializes whole floats as `1`, 8.4+ as
`1.0`; int bytes are what every supported version agrees on), not a
type change and not a MAJOR event. Parse declared-float keys as JSON
*number*: a strict typed data class (Kotlin/TS `double`) must accept
int bytes for whole values; non-whole values keep their shortest-
decimal float rendering. (Same law, same words, on the source side:
the `JsonSchemaSpec` class docblock.)

### Top-level keys

| Key | Type | Since |
|-----|------|-------|
| `phpdup_version` | string | baseline (pre-1.2) |
| `schema_version` | string | baseline (pre-1.2) |
| `summary` | object | baseline (pre-1.2) |
| `config` | object | baseline (pre-1.2) |
| `clusters` | list&lt;object&gt; | baseline (pre-1.2) |
| `declared_twins` | list&lt;object&gt; | 1.3 (trailing) |

### `summary` — 17 unconditional keys (`JsonSchemaSpec::summaryShape()`)

| Field | Type | Notes |
|-------|------|-------|
| `files` | int | Files scanned — historical key, keeps its position; restated as `files_scanned`. |
| `blocks` | int | Blocks extracted. |
| `parse_errors` | int | Files that failed to parse. |
| `clusters` | int | Clusters present in the payload (after filters). |
| `duplicated_lines` | int | Sum over clusters of their members' line spans. |
| `total_impact` | int | Sum of every cluster's `impact`. |
| `files_scanned` | int | Since 1.2: unambiguous restatement of `files`. |
| `files_reused` | int\|null | Since 1.2: block-bearing cache-warm files. `null` = this producer does not track the bucket. |
| `files_processed` | int\|null | Since 1.2: freshly parsed files. |
| `files_without_blocks` | int\|null | Since 1.2: readable files yielding no block. |
| `blocks_oversized` | int\|null | Since 1.8 (trailing, item 0.6): blocks the extraction size ceiling left FULLY invisible — a fresh-extraction count. `null` = untracked producer (same posture as the 1.2 buckets). Deliberately NOT part of the file-balance identity below. |
| `scan_notes` | list&lt;string&gt; | Since 1.8 (trailing): the FileScanner skip notes (once-S37 carrier). `[]` when the producer tracked none. |
| `parse_failures` | list&lt;object&gt; | Since 1.8 (trailing): per-file parse errors as `{file, message}` rows (once-S37 carrier). |
| `clusters_replayed` | bool\|null | Since 1.8 (trailing): whether the cluster cache answered this run (once-S37 carrier). `null` = untracked. |
| `ml_status` | string\|null | Since 1.8 (trailing): the run's MASTER-side pair-scoring client — `'off'` \| `'idle'` \| `'reachable'` \| `'unreachable'`; `null` = no ML client wired. Fork-zone workers dial their own endpoints and those dials are invisible here — the field states the master's knowledge, never a fabrication (E2 disclose). |
| `type_1_pairs_minted` | int | Since 1.9 (trailing): pair rows at matchTier `exact-hash` across all clusters (output-S30 mint counter). Unconditional — every run states the number (`0` when no exact bucket exists), so no consumer ever parses a presence-dependent shape. |
| `total_lines` | int\|null | Since 1.10 (trailing): the scanned-LINES denominator over exactly the file set `files_scanned` counts — duplicate DENSITY is client-derivable as `duplicated_lines / total_lines` (E-25/once-058; previously only the numerator shipped). `null` = the producer never committed a denominator (library/server hand-built Reports; a cancelled run — a partial walk is never presented as a full denominator); `0` = an empty corpus was measured. |

Accounting law while all buckets are tracked (non-null):
`files_scanned = files_reused + files_processed + files_without_blocks + parse_errors`.
`null` is distinct from `0` (untracked vs. tracked-and-zero);
producers predating per-bucket tracking (library API, server workers)
emit `null`.

**CONDITIONAL keys.** `summaryShape()` also takes eight demand-armed
flags; each armed run appends one conditional trailing block, an unarmed
payload never grows the key (the `JsonSchemaSpec` conditional-key
carve-out: an opt-in key is not a version event — the default bytes do
not move, so no consumer's parse changes; the armed spellings ride the
declaration). Demand knobs are `Config` ctor keys unless noted:

| Conditional key | Arm | Block (declaration method) |
|-----------------|-----|----------------------------|
| `idiom_census` | `idiom_mining` | `{hashes, sites, rows}` — `censusBlockShape()` |
| `cluster_history` | `history` | `{window_months, clusters, omitted, rows}` — `historyBlockShape()` |
| `vendored_duplicates` | an armed `--scope` run (item 5.2) | `{clusters, lines, omitted, rows}` — `vendoredBlockShape()` |
| `call_sequences` | `call_sequence` | `{windows, sites, rows}` — `callBlockShape()` |
| `literal_census` | `literal_census` | `{kinds, sites, rows, families, families_computed}` — `literalBlockShape()` |
| `rollups` | `corpus_rollups` | totals/top_files/twin_pairs/mirrored directories + `*_truncated` counters — `rollupBlockShape()` |
| `themes` | `themes` | `{basis, totals, themes, themes_truncated}` — `themeBlockShape()` |
| `scope_counts` | `scope_labels` | one int per ladder word `{intra-file, intra-package, cross-package, cross-repo}` over the REPORTED cluster set (sum == `summary.clusters`, structural — every cluster lands in exactly one rung) |

When several arms are on, the blocks append in that table order (the
`summaryShape()` parameter order) — but per the *Stability contract*,
never rely on key order at all.

### `config` — the run's effective tuning echo (10 keys)

`JsonSchemaSpec::configShape()` declares the key set and
`JsonReporter::build()` emits all ten unconditionally; every row is
backed by a promoted parameter of the `Phpdup\Cli\Config` constructor
(once-S118 derivation: enumerated from those files on disk at this
tip). The first six keys are the original echo, present since before
versioning; the last four arrived trailing with schema 1.8 — the three
operator knobs once-S55 parked for the owner's emit window, plus the
item-1.2 extraction posture.

| Key | Type | Config backing | Since | Notes |
|-----|------|----------------|-------|-------|
| `paths` | list&lt;string&gt; | `$paths` | original echo | The run's scan roots. The committed Goldens redact this key (absolute paths would bind the fixtures to a machine — `tests/Golden/GoldenTest.php`); the wire payload always carries it. |
| `min_block_size` | int | `$minBlockSize` | original echo | Extraction floor (default 8). |
| `normalization_mode` | string | `$normalizationMode` | original echo | `'strict'` \| `'default'` \| `'aggressive'`. |
| `similarity_threshold` | float | `$similarityThreshold` | original echo | `Num::json`-normalized (whole floats render as ints — the class-wide *Numeric rendering* rule above). |
| `tree_threshold` | float | `$treeThreshold` | original echo | `Num::json`-normalized (whole floats render as ints — class-wide rule). |
| `min_cluster_impact` | int | `$minClusterImpact` | original echo | Reporting impact floor. |
| `max_hole_coverage` | float | `$maxHoleCoverage` | 1.8 (trailing) | `re_expressed` stance; default `1.0` = the rule never fires — and on the wire a whole value rides as an int (this row once carried the lone carve-out note; the law is now stated class-wide above). |
| `score_mode` | string | `$scoreMode` | 1.8 (trailing) | `'global'` \| `'per-repo'` \| `'typed'` (item 5.1). |
| `scope` | string | `$scope` | 1.8 (trailing) | Reported-cluster scope filter: `'all'` (default), `'single'`, `'multi'`, or any exact repo label. |
| `window_oversized` | bool | `$windowOversized` | 1.8 (trailing) | Item-1.2 statement-window extraction posture (default `true`). |

Actual bytes from a once-S118 probe run (default knobs; captured under
schema 1.8 — historical bytes, still shape-current: the `config` echo
gained no key in 1.9 or 1.10; note `max_hole_coverage` rides as the int
`1` per the *Numeric rendering* rule):

```json
"config": {
    "paths": ["/tmp/s118corpus"],
    "min_block_size": 8,
    "normalization_mode": "aggressive",
    "similarity_threshold": 0.8,
    "tree_threshold": 0.85,
    "min_cluster_impact": 20,
    "max_hole_coverage": 1,
    "score_mode": "global",
    "scope": "all",
    "window_oversized": true
}
```

This block echoes the OUTPUT-side tuning of the run. The INPUT config
file surface (`phpdup.json` keys, types, validation) is documented in
`docs/config-schema.json` — a different artifact; do not parse one as
the other.

### `clusters[]` — every key, in emission order

The three CONDITIONAL keys (`class_shape`, `subsumes`, `scope_ladder`) ride
at the table's tail: `JsonReporter::clusterPayload()` appends them, in that
order, after `placement` (the `JsonSchemaSpec::clusterShape()` array prints
the first two mid-shape as a declaration-site reading position; its comments
disclaim any emit-order claim there — once-S168).

| Field | Type | Notes |
|-------|------|-------|
| `id` | string | Content-derived cluster id (canonical FindingId stream since 1.3); usable as a stable UI key. |
| `kind` | string\|null | The members' shared block kind (method/function/closure/foreach/if/…). Null only on a member-less cluster — defensive, never pipeline-emitted (governed nullable by once-S55). |
| `exact` | bool | True for type-1 (exact-canonical) clusters. |
| `similarity` | float | Min pairwise similarity (`0..1`). Whole values ride as JSON ints — *Numeric rendering*. |
| `confidence` | float | Anti-unification confidence (`0..1`). Whole values ride as JSON ints — *Numeric rendering*. |
| `safety` | float | Refactor-safety score (`0..1`). Whole values ride as JSON ints — *Numeric rendering*. |
| `impact` | int | Removable source LINES if the abstraction is applied: union-line coverage of the members (per-file interval dedupe — nested/overlapping members count shared lines once, never twice) × `(members − 1) / members`, rounded to whole lines — all but one copy can disappear, expressed as mean per-copy coverage so an over-split cluster cannot outscore an equal-size exact clone set. A line count, not a node count: the old node-scaled leg `(members − 1) × mean member AST-node size − per-hole parameterization penalty` is retired (it had no meaning on a lines quantity; discounting shaky generalisations rides on `confidence`). |
| `pattern_tags` | list&lt;string&gt; | e.g. `sql-builder`, `controller-action`, `loop-map`, `config-driven`. |
| `outlier_members` | list&lt;int&gt; | Indices of members flagged by coherence analysis. |
| `architectural_findings` | list&lt;object&gt; | `{analyzer, code, severity, message, suggestion}`. |
| `signature` | string\|null | Suggested abstraction signature — always ONE line (see below). |
| `members` | list&lt;object&gt; | `{file, start, end, kind, namespace, class, name, size, repo, scope}` — `start`/`end` are 1-based inclusive line numbers (`start` is a method's signature line); `name` is null for anonymous/inner blocks; `size` is the AST node count; `repo` (scan-root basename, `''` when no root matched) and `scope` are trailing additions since 1.4. A scope_labels-ARMED run adds a further trailing `package` key (composer name of the nearest in-root manifest, degrading to the repo label; `''` only without a root match) — CONDITIONAL: unarmed member rows never carry it. |
| `pairs` | list&lt;object&gt; | `{blockA, blockB, matchTier, matchScore}` — intra-cluster scored edges; `matchTier` names the tier that accepted the pair (a probe's exact pair was labelled `exact-hash`); clusters whose members were grouped without per-pair scoring carry `[]` (see the example). Since 1.9 every type-1 exact-hash bucket carries its COMPLETE C(n,2) adjacency ladder (rows `matchTier='exact-hash'`, `matchScore=1.0` riding as the int `1`, ids in strcmp order — the mint counter `summary.type_1_pairs_minted` states the same total pre-aggregated). |
| `holes` | list&lt;object&gt; | Anti-unification parameters — see below. |
| `scope` | string | `'single'` \| `'multi'` — trailing since 1.4 (`'multi'` when members span ≥2 distinct repos). |
| `template` | object\|null | `{id, file, start, end}` canonical template: the medoid when recorded, else members[0] — trailing since 1.5. |
| `source` | object | `{text: string\|null, truncated: bool}` capped template text (200 lines / 8 KiB). `text: null` is the "no source" value (unreadable/refused) — trailing since 1.5. |
| `evidence_diff` | object\|null | `{member, file, start, end, diff, truncated}` unified diff template↔median-scored peer (120 lines / 6 KiB); null when there is no peer, no pair evidence, or the texts are byte-identical — trailing since 1.5. |
| `hole_coverage` | float\|null | 0..1 fraction of the template inside hole subtrees; null without an AST — trailing since 1.5. Whole values ride as JSON ints — *Numeric rendering*. |
| `re_expressed` | bool | The operator's `max_hole_coverage` stance is exceeded (default `1.0`: never) — trailing since 1.5. |
| `hole_fragment` | object\|null | `{stmt_start, stmt_length, code, truncated}` longest hole-free statement run; non-null only when `re_expressed` — trailing since 1.5. |
| `placement` | object | `{shape, rationale, same_host, lca_namespace, host_packages}` extraction-site advice — trailing since 1.6 (`JsonSchemaSpec::placementShape()`). UNARMED runs keep exactly these five keys: `shape` is one of `'move'` \| `'expression_function'` \| `'data_table'` \| `'defaulted_function'` \| `'parameterized_function'`; `host_packages` is a sorted package list only when members span ≥2 scan roots with readable composer manifests, else null with the reason folded into `rationale` (conservative mode). An idiom-mining-ARMED run (ReportStage arms every run carrying helper-adoption census rows) grows two armed-only host forms — `'trait'` (same-host trait pull-up) and `'base_class'` (sibling same-named method pull-up) — and two CONDITIONAL keys: `canonical` (`{label, file, line, inline_copies, is_member}`, when the item-3.2 canonical-copy probe hits) and `lca_directory` (when armed and the ladder needs the LCA fallback). Unarmed payloads never carry any of them. |
| `class_shape` | object \| ABSENT | **CONDITIONAL** — emitted when the cluster's FIRST member is a class block (`JsonReporter::clusterPayload()`'s guard); `--kinds class` is the deliberate arm (item 2.3). EMITTED TRAILING, directly after `placement` (first of the three conditional keys — see the note above the table). No committed golden carries the key, so byte-frozen default payloads keep their historical key set (conditional-key carve-out — no version event). Value: `{shape_exact: bool, class_names: list<string>, shared_methods: map<method, {members_with_method: int, distinct_strict_hashes: int, distinct_fold_hashes: int, verdict: identical-in-all\|parameterizable\|divergent}>}`. |
| `subsumes` | list&lt;string&gt; \| ABSENT | **CONDITIONAL** — present ONLY on idiom-mining-armed runs whose subsumption fold attributed clone families to this maximal cluster (item 6.3, the "annotate, do not multiply" surface): ids of the folded families. Unarmed payloads never grow this key. EMITTED TRAILING, after `class_shape` (second of the three conditional keys). |
| `scope_ladder` | string \| ABSENT | **CONDITIONAL** — present ONLY on scope_labels-armed runs (item 5.1 ladder leg): `'intra-file'` \| `'intra-package'` \| `'cross-package'` \| `'cross-repo'`, the coarsest true rung from the members' file/package/repo labels. Unarmed payloads never grow this key (demand-armed posture — no version event). EMITTED LAST (after `placement` and after `class_shape`/`subsumes` when those arms are on too). |

### `signature` — one line, always

The signature is a SINGLE-line string: parameters join with `', '`,
there is no trailing comma, no indent and no embedded newline; a
zero-parameter cluster renders `function name(): mixed`. Reporters
wrap for display instead of re-fragmenting the stored value
(`php-dup-finder-output-058`; consumers must treat the field as one
line).

Parameter order is law: first the members' **promoted shared formal
parameters** (since the output-S49a/S49b era — the longest positional
prefix that every member declares identically: simple variable, same
name, type-equal up to normalization, no reference/variadic/default/
attributes; the generated abstraction receives them positionally),
then the required hole parameters, then optional-segment bools with
their `= false` defaults:

```
function settle(string $channel, int $threshold, string $value): mixed
```

— actual probe output, two `settle()` methods both declaring
`(string $channel, int $threshold)` and differing only in a string
literal. `$channel`/`$threshold` are promoted from the members' own
declarations and NEVER mint a `holes[]` entry (holes stay divergences);
`$value` is the synthesized hole parameter.

### `holes[]` — 8 keys (`JsonSchemaSpec::holeShape()`)

| Field | Type | Notes |
|-------|------|-------|
| `placeholder` | string | `__P<n>` value holes, `__O<n>` optional segments, `__cap` whole-template sentinel. |
| `kind` | string | e.g. `literal`, `name`, `subtree`, `optional_block`. |
| `inferred_type` | string | Synthesized parameter type (e.g. `"string"`; `"mixed"` when undecidable). |
| `suggested_name` | string | Display name, `$`-carrying (e.g. `"$value"`). |
| `observed` | list&lt;string\|null&gt; | Deduped value set; a null entry is an ABSENCE row (see semantics below). |
| `value_count` | int | Count of distinct observed values. |
| `degraded` | bool | Trailing since 1.5. |
| `present_in_members` | list&lt;int&gt; | `optional_block` holes only; member indices with a genuine VALUE row. |

Hole value semantics (settled by the schema 1.7 correction; 1.8 is an
additive bump and left them untouched): an `observed[]` entry is either a
raw source fragment or `null`. `null` means the member's row is an
ABSENCE — a structural gap, a never-gathered observation, or a
verified optional-segment absence (one canonical marker since 1.7; no
printable sentinel strings ever reach the wire). The hole's `degraded`
bool says how far to trust the value set; on an `optional_block` hole
it also disambiguates the nulls: `degraded:false` means every null row
is a VERIFIED absence — the member provably lacks the segment — while
`degraded:true` means some null rows were simply never observed.
`present_in_members` lists the indices of members with a genuine
VALUE row (cluster `members[]` order); absent-marked members,
whatever the kind of absence, never appear.

The `__cap` sentinel (output-S57): a routed cluster (more members than
the anti-unifier walks, 32) whose walk found zero divergences carries
one synthetic whole-template hole stating that the un-walked tail was
never observed. Real probe bytes (34 identical methods; captured under schema 1.7 —
hole rows carry identically into 1.8):

```json
{
    "placeholder": "__cap",
    "kind": "subtree",
    "inferred_type": "mixed",
    "suggested_name": "",
    "observed": [null],
    "value_count": 1,
    "degraded": true
}
```

It renders NO parameter in `signature` — the signature of that probe's
method cluster is `function audit(): mixed`. A plugin should treat a
`__cap` hole as "evidence degraded by routing": value columns are not
fully trustworthy and the apply-side refuses this cluster, so surface
it read-only.

A genuine `optional_block` hole, real bytes from the shipped Golden
fixture `tests/Golden/optional-near-dups.json`:

```json
{
    "placeholder": "__O0",
    "kind": "optional_block",
    "inferred_type": "bool",
    "suggested_name": "$includeSomeOtherLogic",
    "observed": ["some_other_logic($here);", null],
    "value_count": 2,
    "degraded": false,
    "present_in_members": [0]
}
```

`degraded:false` + the null row = the other member provably LACKS the
segment; `present_in_members:[0]` names the one member that has it —
and the paired signature default (`bool $includeSomeOtherLogic =
false`) sits at the end of the parameter list.

### `declared_twins` — trailing top-level key since 1.3

The item-4.3 claim-vs-reality table: one row per doc-comment twin
declaration, ALWAYS present (`[]` when nothing was declared). Row keys
(`JsonSchemaSpec::declaredTwinShape()`): `file`, `keyword`,
`reference`, `kind` (`'claim'` | `'directive'`), `line`, `comment`,
`finding_id` (string|null, directives only), `target_file`
(string|null), `target_blocks` (int), `similarity` (float|null; whole
values ride as JSON ints — *Numeric rendering*),
`cluster_id` (string|null — canonical FindingId of the claimant's
cluster when it has one), `verdict` (`'holds'` | `'drifted'` |
`'unresolved'` | `'unmeasurable'` | `'harvested'`).

### Full cluster example — real probe bytes

One `bin/phpdup --json` run over a scratch corpus (two `settle()`
methods sharing formal params, differing in one literal). Only the two
long text values marked `…` were elided; every byte shown is output
bytes, pretty-printed as the tool writes them. The `impact` value is
restated under the lines formula above — the members' shown ranges give
`(25 − 8 + 1) + (47 − 30 + 1) = 36` union lines × (2 − 1) / 2 = 18;
the node-era run wrote `96` here, the value the retired node-scaled leg
produced for two 96-node members.

```json
{
    "id": "F96363944049e207d",
    "kind": "method",
    "exact": true,
    "similarity": 1,
    "confidence": 1,
    "safety": 1,
    "impact": 18,
    "pattern_tags": ["config-driven", "loop-map", "loop-filter"],
    "outlier_members": [],
    "architectural_findings": [],
    "signature": "function settle(string $channel, int $threshold, string $value): mixed",
    "members": [
        {
            "file": "…/corpus/promoted/Gateways.php",
            "start": 8,
            "end": 25,
            "kind": "method",
            "namespace": "Scratch\\Promoted",
            "class": "PaymentGateway",
            "name": "settle",
            "size": 96,
            "repo": "promoted",
            "scope": "single"
        },
        {
            "file": "…/corpus/promoted/Gateways.php",
            "start": 30,
            "end": 47,
            "kind": "method",
            "namespace": "Scratch\\Promoted",
            "class": "ShippingGateway",
            "name": "settle",
            "size": 96,
            "repo": "promoted",
            "scope": "single"
        }
    ],
    "pairs": [],
    "holes": [
        {
            "placeholder": "__P0",
            "kind": "literal",
            "inferred_type": "string",
            "suggested_name": "$value",
            "observed": ["'usd'", "'eur'"],
            "value_count": 2,
            "degraded": false
        }
    ],
    "scope": "single",
    "template": {
        "id": "93151627_0",
        "file": "…/corpus/promoted/Gateways.php",
        "start": 8,
        "end": 25
    },
    "source": { "text": "…(template source text, capped at 200 lines / 8 KiB, flag marked by `truncated`)…", "truncated": false },
    "evidence_diff": { "member": "93151627_1", "file": "…/corpus/promoted/Gateways.php", "start": 30, "end": 47, "diff": "…(unified diff template↔peer, capped at 120 lines / 6 KiB)…", "truncated": false },
    "hole_coverage": 0.0118,
    "re_expressed": false,
    "hole_fragment": null,
    "placement": {
        "shape": "data_table",
        "rationale": "Every hole is a literal (2 distinct observed values) \u2014 the pair differs by data, not control flow; a lookup table plus one driver function replaces the cluster. Shared namespace root: Scratch\\Promoted.",
        "same_host": false,
        "lca_namespace": "Scratch\\Promoted",
        "host_packages": null
    }
}
```

(The `source.text` / `evidence_diff.diff` bodies and the absolute path
prefix are the marked elisions; every other byte is wire truth,
including the `\u2014` escape spelling — the encoder passes
`JSON_UNESCAPED_SLASHES` but not `JSON_UNESCAPED_UNICODE`, so
forward-slash paths render raw while non-ASCII text (em-dashes and
similar) arrives `\u`-escaped. Member-id prefixes (`93151627_…`) are
content-hash derived and shift between corpora.)

## Schema version events — 1.8 → 1.10 shipped

### 1.8 — the E2 emit window

The wire event the once-S37 lane proposed has landed: the E2 emit
(`JsonSchemaSpec::SCHEMA_VERSION` set to `"1.8"` for that event, carriers read unconditionally
in `JsonReporter::build()`) puts `summary.scan_notes`,
`summary.parse_failures` and `summary.clusters_replayed` — plus
`summary.blocks_oversized` and `summary.ml_status` — on every report body,
serve results included; and the same bump grew the `config` echo with
`max_hole_coverage`, `score_mode`, `scope` and `window_oversized` (the
three knobs once-S55 parked for the owner-opened window, plus the
item-1.2 extraction posture) — all nine keys are now tabled above, not
just narrated here. It followed the MINOR rules above: trailing keys in
the two blocks only, no existing cluster- or summary-shape field changed,
old consumers unharmed. Continue to ignore unknown trailing keys, always
— that posture is precisely what made the bump cheap. Separately from
these version events, the demand-armed CONDITIONAL blocks (armed-key tables
above) ride the current schema without a bump under the `JsonSchemaSpec`
carve-out: unarmed payloads never grow those keys, so no default byte
moves.

### 1.9 — the exact-tier mint (output-S30, owner ruling 2026-12-03 row 4b)

One TRAILING unconditional summary key: `type_1_pairs_minted` (int).
No per-row key moved — `matchTier` already discriminates — but exact
buckets changed what they CARRY: every type-1 ExactHash/1.0 cluster now
ships its complete C(n,2) adjacency ladder in `pairs[]` (rows at
`matchTier='exact-hash'`, `matchScore=1.0`, blockA/blockB in
strcmp-ascending id order). Near-dup tiers keep exactly their scored
edges, byte-identical to the 1.8 emit. Consumers counting clone
adjacency from the payload alone: exact-tier rows are TOTAL since 1.9.
`RollupAnalyzer::pairsOf()` recomputes the same C(n,2) law — the mint
agrees with that shape.

### 1.10 — the density denominator (E-25, once-058) — CURRENT

One TRAILING unconditional summary key: `total_lines` (int|null) — the
scanned-LINES denominator over exactly the file set `files_scanned`
counts. Duplicate DENSITY becomes client-derivable
(`duplicated_lines / total_lines`); before it, payloads carried only
the numerator. null ⇔ the producer never committed a denominator
(library/server hand-built Reports; cancelled runs) — a partial walk
is never presented as a full denominator; 0 ⇔ an empty corpus was
measured. An always-emitted key, hence the bump (the conditional-key
carve-out does not apply). Current shipped value:
`SCHEMA_VERSION = "1.10"`.

## Plugin features that map to fields

| Plugin feature | Reads |
|----------------|-------|
| Inspection: "duplicate cluster" highlight | `members[*].file`, `members[*].start`, `members[*].end` |
| Quickfix: "extract suggested abstraction" | `signature` (single line — wrap for display yourself), `holes[*].suggested_name`, `holes[*].inferred_type` |
| Tool window: cluster grouping | `pattern_tags`, `architectural_findings`, `scope`/`members[*].repo` for repo grouping |
| Severity in inspection panel | take MAX of `architectural_findings[*].severity` |
| "Where should the extraction live?" panel | `placement.shape` + `placement.rationale` |
| Evidence pane ("why is this a cluster?") | `template`, `source`, `evidence_diff`, `hole_coverage`; refuse or gray out the apply affordances when `holes[*].placeholder == "__cap"` or `degraded` |
| Baseline diff / gate UX | exit codes `3`/`4` in the single source-of-truth table ([docs/CLI.md § Exit codes](CLI.md#exit-codes)); the gate that tripped is named in stderr |

## Golden fixtures (digest reference)

The three committed end-to-end payloads under `tests/Golden/` are the
canonical machine-readable examples of a real schema-1.10 report —
regenerated only by the sanctioned golden-serial lanes. Their git blob
ids on current master (re-anchored by once-S119 against
`git ls-tree HEAD tests/Golden/`; once-S55's payload re-bind moved all
three blobs under the once-S95-era table; the E-25 schema event
regenerated them again — the `1.10` label and the trailing
`total_lines` key — and E-41 re-pinned this table to that disk truth;
the `golden-pin-parity` gate in `.github/workflows/ci.yml` now fails CI
whenever this table drifts from `git ls-tree` — the ids are a checked
contract, not a comment; the once-S39-era snapshot ids at `b1aa72c`
live on in git history):

| Fixture | Blob id |
|---------|---------|
| `notify-exact.json` | `a89b9bdec0bb140c234b30b10588abe883a3978b` |
| `optional-near-dups.json` | `b1fc99b4905c06709348877db4a4ff9920255755` |
| `sql-exact.json` | `aabb2013e89a6c5e429f2aabcffcb6ba9ee3664a` |

A plugin-side parser regression suite should pin against these bytes,
not against hand-typed examples.

## Stability contract

- Field order is unspecified — never rely on JSON key order.
- A declared `float` is a JSON NUMBER, never a double-tag request:
  whole values ship as int bytes (`similarity: 1`) under the
  class-wide *Numeric rendering* law (see the rule statement under
  *JSON shape* and the `JsonSchemaSpec` class docblock).
- New fields arrive only in MINOR bumps and always in TRAILING
  position at their nesting level; the plugin must use
  `getOrDefault`-style access and ignore unknown keys.
- Existing fields' types won't change without a MAJOR bump.
- Ids (`clusters[*].id`, member ids in `pairs`/`template`) are
  content-derived: stable for stable input, but treat them as opaque
  strings, not as addresses.

## Out of scope for this repo

- Bundling the IntelliJ plugin (separate `.jar` build).
- Running phpdup against in-flight unsaved buffers (PSI integration
  is plugin-side responsibility — write the buffer to a temp dir,
  invoke phpdup against it).
- Cross-version compatibility shims; consumers pin their phpdup
  range like any other library.
