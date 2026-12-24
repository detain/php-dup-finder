# CLI reference

Standalone reference for every flag and sub-command in `bin/phpdup`.
The high-level walkthroughs live in the project [README](../README.md);
this file is the look-up table.

The flag rows in this file are kept in mechanical parity with the live argv roster by `tests/Unit/Cli/DocFlagParityTest.php`: a registered flag with no row here, or a token here that never registers, fails the test. What the second rule tolerates is stated rather than hidden: the argv-deferral list `DocFlagParityTest::DEFERRED_ARGV_ROWS` — documented tokens whose `Command.php` registration has not landed yet — is currently empty (`--ml-pair-allow-private` completed its registration leg at shell-S43), and each entry is decay-pinned: the belt fails if a deferred token registers but stays on the list, or if a still-deferred token loses its row.

```
Usage:
  phpdup analyze <paths...> [options]
  phpdup <paths...> [options]
  phpdup audit <paths...> --audit=FILE [options]
  phpdup init
  phpdup serve [--host H] [--port P]
  phpdup self:update | upgrade | self-update
  phpdup completion [<shell>]
  phpdup list
  phpdup help [<command>]
```

## Sub-commands

| Command       | Description                                                                  |
|---------------|------------------------------------------------------------------------------|
| `analyze`     | Scan paths for duplicate logic. The default command — `bin/phpdup src` runs it. A first non-flag token that is not a registered sub-command name or alias is routed to `analyze`, so `phpdup src/` and `phpdup analyze src/` are the same invocation (this is also the form the exit-2 missing-path hint teaches). A directory literally named like a sub-command is addressed with path separation: `./init`, `init/`. |
| `audit`       | Run the pipeline, then have a configured LLM annotate the evidence packs (title / proposal / risk / effort / "intentional?") and merge findings into themes with a summary and landing order. Headless: `--tui`, `--watch` and `--apply` are refused. |
| `completion`  | Dump a bash / fish / zsh completion script with commented-out install instructions inline. |
| `help`        | Symfony Console's built-in help. `bin/phpdup help analyze` lists every flag. |
| `init`        | Scaffold a `phpdup.json` in the current directory. |
| `list`        | List every registered command. Also what a bare `phpdup` (no arguments) runs — it prints this listing and exits `0` instead of tripping analyze's missing-path door. |
| `self:update` | Replace this phpdup phar with the latest release from GitHub. Aliases: `upgrade`, `self-update`. |
| `serve`       | Run phpdup as a minimal HTTP analysis server. Binds `127.0.0.1:8080` by default (`--host`, `--port`). |

## `analyze` — arguments

| Argument | Description                                                                |
|----------|----------------------------------------------------------------------------|
| `paths`  | One or more directories (or files) to scan. Required unless `--validate-config` is set. Accepts repeats: `bin/phpdup analyze src lib`. Spellings — relative, `./x/`, `..`, `.`, absolute — are anchored on the invocation CWD and absolutized at admission, so a relative root resolves against where you run phpdup, never against the phar archive inside a shipped `.phar`. Per-directory `.phpdup.json` discovery matches realpath keys, so the chosen spelling cannot shift which override wins. |

## `analyze` — options

Defaults shown below come from `Phpdup\Cli\Config`. Every layer above
them — and the single exception at the scan roots — is stated once in
[Configuration precedence](#configuration-precedence). See [Configuration file](#configuration-file)
below for the file format and [`docs/config-schema.json`](config-schema.json)
for the full JSON-Schema-compatible spec.

### Tuning

| Option                                     | Default        | Description                                                                                       |
|--------------------------------------------|----------------|---------------------------------------------------------------------------------------------------|
| `--min-block-size N`                       | `8`            | Minimum AST node count for a block to be considered. Lower = noisy; higher = quieter.             |
| `--mode MODE`                              | `aggressive`   | Normalization mode: `strict` \| `default` \| `aggressive`.                                        |
| `--similarity N`                           | `0.80`         | Jaccard similarity threshold for near-duplicate pairs (`0..1`).                                   |
| `--max-df N`                               | `0.01`         | Maximum document-frequency for n-grams to be candidate-pair seeds (`0..1`). Bump to ~0.5 for tiny corpora; lower for very large codebases. Live on both tiers: the AST tier maps it per its `NgramInvertedIndex::maxDfFor` rule, and since roster-S56 the token tier binds it onto its seeding screen too — `TextRunHarvester::effectiveDfCap` (formula in the `text` kind entry below), whose shipped `0.01` is a sentinel that keeps the tier's 64-file ceiling byte-identically. |
| `--candidate-budget N`                     | `60000000`     | Safety cap on candidate pairs emitted during clustering. A pathological clone family halts loudly instead of exhausting memory. `0` = unlimited (opts out of the guard). The guard can only fire where candidate pairs are actually seeded: on a tiny all-identical corpus the default `--max-df 0.01` rejects the shared n-gram postings as too common, so nothing is seeded and the halt never arms — raise `--max-df` (e.g. `--max-df 1.0`) to exercise it. |
| `--min-impact N`                           | `20`           | Minimum cluster impact to include in output. Impact is the *removable duplicated lines* quantity (item 6.2): per-file interval-union coverage of the members × (members−1)/members — the line count a refactor could delete, not an AST-node count. The default `20` measures 20 removable lines. Quiets reports without changing clustering. Visibility note for small fixture corpora (fuzz/bench trees whose genuine clone pairs are short): an entire clone family can sit under the removable-line floor and never reach the payload — the `--scorer` row's behavioural visibility note is the same family — lower `--min-impact` when scanning corpora of small pairs. |
| `--min-safety N`                           | `0` (off)      | Drop clusters whose refactor-safety score (`0..1`) is below N. `0` reports all. A non-numeric or out-of-domain value (e.g. `2.0`, which would silently drop every cluster) is fatal: exit 2 before the pipeline runs. |
| `--fail-on-impact N`                       | `0` (off)      | CI gate: exit code 3 when any single cluster's impact (removable duplicated lines, item 6.2) is ≥ N — the per-cluster maximum, compared `>=` (canonical formula: the shipped GitHub action's `fail-on-impact` input enforces the identical rule on the same JSON report). 0 = disabled. |
| `--max-clusters N`                         | `0` (off)      | CI gate: exit code 3 when cluster count exceeds N. 0 = disabled. |
| `--exact-only`                             | off            | Skip the near-duplicate phase. Emits only canonical-hash-equal clusters (~6× faster on large corpora). |
| `--kinds K1,K2,...`                        | all            | Comma-separated block kinds to extract. The implicit "all" is the twelve traversable kinds (`function`, `method`, `closure`, `arrow`, `if`, `for`, `foreach`, `while`, `do`, `try`, `switch`, `match`). Five further kinds — `script`, `fragment`, `class`, `html_script`, `text` — are OPT-IN ONLY, never implicit, detection-only in v1 under typed apply/patch refusals; `window` is never selectable. Full per-kind semantics, opt-in laws and refusal postures: see [Block kinds](#block-kinds). |
| `--auto-tune`                            | off            | Probe the corpus before analysis and pick `min-block-size`/`max-df`/`min-impact` based on its size; `--exact-only` is forced on for very large trees. The probe counts the tree the run will actually scan (profile and `--config` excludes applied, `exclude_reset` honored). Suggestions fill gaps only: a knob explicitly set on the command line, by `--profile`, or in the `--config` file is never overwritten, and the printed rationale claims only what was applied. |
| `--max-memory MB`                          | `0` (off)      | Soft memory ceiling, measured in PHP peak allocated-emalloc (`memory_get_peak_usage(true)` — the allocator arena, NOT OS RSS). When that peak exceeds the ceiling mid-pipeline, phpdup logs a warning and suggests `--exact-only`. Non-integer values are fatal (exit 2) — garbage no longer silences the ceiling. |
| `--optional-blocks on\|off`                | `on`           | Type-3 / "optional segment" detection master switch. See [Optional-segment LCS](tutorials/anti-unification-deep-dive.md#3-optional-segment-lcs) in the deep-dive. |
| `--optional-blocks-containment N`          | `0.85`         | Containment-fallback threshold for the type-3 path (`0..1`). A non-numeric or out-of-domain value is fatal (exit 2) — the old blind cast turned `hot` into a silent `0.0`. |
| `--db-aware`                               | off            | ORM-/DB-aware semantic deduplication: rewrite recognised database calls (Eloquent, Doctrine, query builders, PDO, mysqli, pg_*, raw SQL strings) to canonical `__DB_<OP>__("table")` tokens during normalization so equivalent ORM/raw-SQL variants of the same operation cluster together. Off by default — opt-in for ORM-heavy codebases. |
| `--trinity-collapse`                       | off            | Detect the canonical CRUD trinity (read → mutate → save) and rewrite the three-statement sequence as a single `__DB_UPSERT__("entity")` synthetic call so ORM upserts cluster with raw `UPDATE` queries. Composes with `--db-aware`. Off by default. |
| `--honor-gitignore`                        | off            | Respect `.gitignore` files while scanning: the scan-root file plus every nested one the descent reaches, in git's own dialect (deepest file wins; last matching line inside it wins, `!` negation included; trailing `/` directory-only; leading `/` — or any interior slash — anchors to the ignore file's directory; slash-free patterns match the last path segment at any depth). Character classes and backslash escapes ride the same bounded glob engine as the exclude lists; hostile ignore files fail CLOSED (a lone `*` replaces the whole over-budget file, visibly). The config channel keeps priority: an exclude-list pruned entry is never revived by a `!`, and no ignore file below a pruned directory is ever read. Excluded paths are counted honestly — one aggregate `gitignore: N paths excluded...` line per scan root in the scan-notes channel (the same channel as unreadable-path notes), zero per-path noise. ROOT CONFIG ONLY: a per-directory `.phpdup.json` carrying `honor_gitignore` fails the load — file membership is a whole-run stance, and cache keys bind it. Off by default: the historical walk is byte-identical, goldens and caches untouched until you ask. |
| `--symbols`                                | off            | Item 3.4 duplicate-symbol lane: compare same-name and same-file-basename declarations regardless of the similarity heuristics. Blocks are keyed by symbol identity — same case-folded function/method name across owners, twin class SHORT names (different qualified class, same method — the one route magic `__*` names may use), same file basename across paths — and every resulting pair is fed into candidate generation AHEAD of the natural stream, bypassing the bag/df prefilters (inverted index, `max_df`, the F3 mass bound) but NOT the scoring: each pair is judged by the regular scoring lanes at its real similarity, so a below-floor pair never merges and instead surfaces as an architectural finding (`symbol-pair-shadow`, warning for same-symbol partners, note for same-basename files) naming the measured Jaccard/containment/size ratio; merged feeders gain a `symbol-pair-merged` note. Groups over the site/block ceilings (a 55-copy `toArray` family) are dropped whole, deterministically. Findings ride the existing `architectural_findings` surface — the default JSON payload gains no key at all. ROOT CONFIG ONLY (`symbols_forced`): pairs span directories, and a per-directory flip would arm the lane for some subtrees only. The knob is bound into the cluster cache key. Off by default: every non-armed run never builds the index and reports byte-identically. |
| `--lsh-tier`                               | off            | LSH candidate tier: when armed, cluster generation additionally builds the MinHash band index (`LshIndex`) and the Bloom-filter candidate index (`BloomCandidateIndex`) over the same block set and merges their candidate lists into each block's stream behind the n-gram/df base lane and the guard-injection lane. Tier pairs bypass the df/F3 doors — a different door, the guard-injection precedent — but ride the SAME fragment suppression, shared exactly-once pair map, candidate budget, and the regular scoring lanes at their real similarity: evidence, never a forced edge. Deterministic by insertion order. `ExternalSort` stays unwired: this ruling covers the candidate tier only. ROOT CONFIG ONLY (`lsh_tier`): the pair space is global, pairs span directories (`symbols_forced` class). Bound into the cluster cache key (flipping invalidates warm `.cluster` stores once); not bound into the pair-score batch key — per-pair verdicts are tier-invariant. Off by default: neither index is constructed and the candidate stream is byte-identical. |
| `--idiom-mining`                       | off            | Item 3.1 idiom census: mine the frequent concrete subtrees (6–40 nodes) of every parsed file off the SAME statement-list walker the fragment engine uses (one traversal, §5c — never a second pass), ingest them per file into the run's `SequenceIndex`, and grow the conditional trailing `summary.idiom_census` block: corpus hash/site totals plus the top-50 maximal idiom rows (nested families suppressed; locations materialised only for hashes seen at ≥2 sites). PRECONDITION: `--kinds` must explicitly name `fragment` (the capture is fragment-gated and the implicit all-kinds roster deliberately excludes it), so a run that turns the knob on without it refuses at load (exit 2) instead of reporting a quiet zero census. The census feeds NOTHING into clustering: cluster output for a given roster is identical with or without it. An enabled run disables extraction-cache reuse (warm files emit no mined rows, and a partial census served as complete would lie) and the key binds into the `IndexStore` config key (flipping invalidates warm stores once; no `PARSER_VERSION` bump). ROOT CONFIG ONLY (`idiom_mining`): a per-directory `.phpdup.json` carrying the key fails the load — one census per run, never one per subtree. Off by default: every stored payload is byte-identical. |
| `--helper-adoption`                    | off            | Item 3.2 helper re-implementation ledger: once blocks exist, re-query the armed 3.1 census so every small named function or method (at most 5 top-level statements) contributes its in-body maximal idiom patterns as wildcard lookups (the fold abstracts literals and renumbers parameter slots), and each other occurrence of the same pattern is accounted as an inline re-implementing copy with per-file counts and canonical `file:line` samples (micro-fixture acceptance: `MicroFixtureEnv::isDev`/`baseUrl` ↔ the five `inline_*.php` copies, 5 each). PRECONDITION: `--idiom-mining` (adoption rides the mined census — §5c one-miner law, no second walker, no second lookup index); a run that turns it on alone fails the Config invariant at once (exit 2). The knob crosses NO worker wire and persists NOTHING: mined rows and the `IndexStore` config key are byte-identical with or without it (the deliberate departure from the idiom cache-binding), and the ledger is rebuilt in-process every run. Display: `clusters[].placement` gains its conditional `canonical` target key, `--evidence-packs` gain adoption counts, and `--audit-md` renders the ledger rows. ROOT CONFIG ONLY (`helper_adoption`) — one adoption ledger per run. Off by default: every historical run is byte-identical. |
| `--call-sequence`                      | off            | Item 3.5 call-sequence census: the SAME fragment-gated statement-list walker §5c licenses additionally captures each body's ORDERED callee-name sequence (receiver-blind method names, `Class::method` statics, dynamic names dropped) and mines the sliding windows of length 2–4 shared by ≥2 sites, with differing literals/constant arguments abstracted into per-slot value tables — the cURL-bootstrap archetype collapses to one protocol row whose argument-difference table carries `CURLOPT_SSL_VERIFYPEER => false ×2 / true ×1`. The summary grows the conditional trailing `summary.call_sequences` block ONLY while on (window/site counters plus the top-50 maximal rows, canonical samples, per-slot constant tables; nested windows suppressed). PRECONDITION: `--idiom-mining` (same capture, same store rules; exit 2 otherwise). Mints worker rows, so an enabled run bypasses cache reuse AND the key binds into the extraction cache key. Feeds NOTHING into clustering or scoring; with `--helper-adoption` the adoption rows gain `callers` counts through a receiver-blind name join over this census. ROOT CONFIG ONLY (`call_sequence`) — one call census per run. Off by default: goldens frozen. |
| `--literal-census`                     | off            | Item 3.3 repeated-literal census: read each file's RAW parsed tree inside the same walk (normalization erases literals downstream, and repeated literals are exactly what those legs hide, so the census must read raw) and count five buckets — `string` literals ≥12 bytes (URLs, SQL, messages; heredoc/nowdoc included), `array` literals of ≥3 entries hashed ORDER-INSENSITIVELY, `number` constants grouped by value and syntactic position, interpolated SQL `skeleton`s folded to verb + table, and `const` declarations, enum cases and every const FETCH grouped by name; near-duplicate strings union into edit-distance families within length bands. The summary grows the conditional trailing `summary.literal_census` block: per-bucket totals at every support level, top-50 rows needing ≥2 sites, roles, canonical samples and the family list. No precondition and no fragment roster required; it mints worker rows, so an enabled run bypasses the `IndexStore` and the key binds into the extraction cache key. Feeds NOTHING into clustering — only the trailing block moves. ROOT CONFIG ONLY (`literal_census`) — one literal census per run. Off by default: goldens frozen. |
| `--corpus-rollups`                     | off            | Item 2.2 corpus rollups: the report stage runs `RollupAnalyzer` over the FULL ranked cluster set plus the retained blocks and scanned files, and the summary grows the conditional trailing `summary.rollups` block — per-file comparable-line/declaration/expression/call-site/SQL-table tallies, both-direction twin file pairs, mirrored directory groups and declared-only pairs, each row family with its sibling `*_truncated` counter (counters corpus-complete, presentation capped). Report-stage recompute only: nothing persists and NO cache key binds the knob, so warm cluster-cache reuse is harmless, and clustering bytes never move. Unlike the rollups-adjacent `--scope-labels`, the CLI gains no trailer line — the block is JSON-surface only. ROOT CONFIG ONLY (`corpus_rollups`) — one rollup census per run. Off by default: the key is ABSENT and every payload is byte-identical to the frozen goldens (the conditional-key carve-out: an opt-in key rides the current schema with no version event). |
| `--themes`                             | off            | Item 6.4 finding themes: the report stage groups the REPORTED findings into themes from each cluster's shared callee vocabulary (a span-scoped read of the `--call-sequence` census name index when that knob is on, degrading honestly to pattern tags alone otherwise — disclosed in `basis.call_census`) plus member directories; vocabulary seeds claim findings before directory seeds, and each finding joins at most one theme. The summary grows the conditional trailing `summary.themes` block: the basis, corpus-complete totals including the honest `themeless_clusters` residual, and presentation-capped theme rows with content-derived ids. Pure report-side view: §5c one-walker law honored (no second mining pass), nothing persists, no cache key binds the knob, clustering/scoring output identical with or without it. Wording a theme as a phrase ("outbound HTTP retry") belongs to the `phpdup audit` judgment layer, not to this flag. ROOT CONFIG ONLY (`themes`) — themes group the whole summary, never one subtree. Off by default: the key is ABSENT, goldens frozen. |
| `--history`                                | off            | Item 4.2 git-history correlation: answer the "one twin was fixed in March, the other was last touched two years ago" question for every cross-file clone cluster. One `git blame --porcelain` per member file (cached under `cache_dir/history/` keyed by repo@HEAD+file) plus ONE `git log -M --name-only --since` per repo give per-member last-changed dates, members that changed ALONE inside the window (config `history_window_months`, default 12 — deliberately flag-less, the `max_ted_size` numeric precedent), whether a lone commit subject matches `fix|security|bug`, and same-commit co-change counts; rename-aware on both legs. A lone fix raises a WARNING finding (`history-lone-fix`), plain divergence a note, corroborating item 4.1 drift findings where both fire. The summary prints at most 100 rows (`omitted` counts the rest) — a presentation cap only, findings for capped-out clusters still surface. Purely report-side: cluster bytes never move, and the JSON summary grows the conditional `summary.cluster_history` key ONLY while armed (demand-armed key, no `SCHEMA_VERSION` event — frozen goldens hold). Fails open on everything: no git binary, non-repo targets, untracked files, corrupt history, 15s timeouts → honest `unmeasurable` rows plus aggregate scan notes, never a fatal, never an exit-code change. ROOT CONFIG ONLY: a per-directory `.phpdup.json` carrying `history` fails the load — history answers a whole report. Off by default. |
| `--scorer MODE`                            | —              | Scoring tier set: `default` (stock AST tiers), `ir` (IR-tier fallback), or `behavioural` (Tier-4 opt-in, once-S162). When the flag is absent the config-file `scorer` (or the built-in `default`) applies. When `ir`, after AST Jaccard / TED / containment all reject a pair, both blocks are lifted to canonical IR (`Phpdup\Ir\IrLifter`) and their token bags scored by multiset Jaccard; pairs at or above `--ir-threshold` form edges weighted by the IR similarity. Lift failure on either side silently skips the IR tier for that pair. When `behavioural`, after the structural lenses (and the IR tier, when armed) reject a pair, `BehaviouralSimilarity` scores the two canonical ASTs on weighted evidence bands — dataflow variable-name overlap, call-name and return-shape multiset Jaccard, DB-op tag Jaccard, the side-effect flag, and a CFG counter-shape band (`ControlFlowGraph::summarize`: branches/loops/returns/throws/catches, L1-normalized, empty-law skipped) — normalized to `0..1`; pairs at or above the tier threshold form edges weighted by the behavioural similarity. The threshold is an internal constant (`Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD` = 0.85, one authority for both engines) — deliberately NOT a config key and NOT a CLI flag, the engine-S10 internal-constant precedent. The tier judges the SAME budget-counted candidate stream (`--candidate-budget` counts pairs at yield, strictly upstream of every scoring arm), so it mints no pairs the budget would have to cover; wired on BOTH engines — serial lane and forked `PairScoreWorker` — with the fork's documented twin-gap inherited (pairs refuted by the TED budget skip every downstream arm there, IR included). Visibility note (measured at 41ff15d, the 2026-12-14 CI-green master): a type-4 clone shares few textual lines, so its cluster can land under the default `--min-impact 20` report gate and never reach a payload even when the edge was minted — lower `--min-impact` when hunting behaviourals. Off by default: unarmed runs never construct the scorer or the CFG and score byte-identically. |
| `--ir-threshold N`                         | `0.85`         | Multiset-Jaccard threshold for the IR tier (`0..1`). Only consulted when `--scorer=ir`. |
| `--ted-weights MODE`                     | `default`      | Tree-edit-distance cost model for the APTED tier: `default` \| `semantic`. `semantic` weights method calls and control flow heavier than literals. Root config key `ted_weights`. |
| `--ml-pair-url URL`                        | —              | External pair-similarity ML sidecar URL. Empty (the default) disables the tier. When set, a final tier runs after the structural-hash, AST Jaccard + TED, containment, and IR tiers have all rejected a pair. POSTs a `PairFeatures` vector to `<URL>/score-pair`; pairs at or above `--ml-pair-threshold` form edges. http(s) only; SSRF-hardened **at admission by shape, never by DNS**: no resolver call while validating config — names are resolved once, fail-closed, at dial time. Canonical IP literals are bit-checked against the refused space (0.0.0.0/8, loopback, RFC 1918, CGNAT, link-local, 192.0.0.0/24, 198.18.0.0/15, multicast/reserved, IPv6 `::1`/ULA/fe80::/10/ff00::/8 and the IPv4 embedded in `::ffff:0:0/96`, `::/96` and NAT64 `64:ff9b::/96`), numeric shorthands (`2130706433`, `0x7f000001`, `127.1`) and `file://`/`gopher://` refuse, `localhost` refuses by name. A transport failure yields no verdict, so an unavailable sidecar never breaks the run. |
| `--ml-pair-allow-private`                  | off            | Admit a `--ml-pair-url` sidecar living in the **private** address families — loopback, RFC 1918, CGNAT 100.64.0.0/10, link-local, ULA, and their IPv6/embedded (incl. NAT64) spellings — the documented local-sidecar topology. Off by default. Spelling mirror of the root config key `ml_pair_allow_private` (subtree `.phpdup.json` files are refused this key): the argv leg registered at shell-S43, the root config key took effect earlier, and both merge in `ConfigLoader::load` into ONE pair-admission door — there is no second validation grammar for the flag. Reserved non-private spaces (0.0.0.0/8, 192.0.0.0/24, 198.18.0.0/15, multicast) stay refused even with this on. |
| `--ml-pair-threshold N`                    | `0.80`         | Similarity threshold (`0..1`) for the ML pair tier. |
| `--score-mode MODE`                        | `global`       | Scoring stance for cross-repo clones: `global` \| `per-repo` \| `typed`. `global` runs the legacy confidence/safety math byte-identically (every golden, baseline and gate history is stable under it). `per-repo` evaluates the ">3 namespaces" penalty on the namespace spread within the densest member repo, so a subsystem mirrored across packages is no longer double-penalised for its mirroring. `typed` (audit posture) replaces that penalty for cross-repo clusters with an inverse bonus (+0.05 confidence / +0.10 safety): one shared helper erases N repo-local copies. Single-repo clusters score identically under every mode. Repo labels come from the scan roots — analyze multiple repositories by passing one path per repo. Root config only — per-directory `.phpdup.json` files carrying this key fail the load. |
| `--max-hole-coverage N`                    | `1.0`          | Extraction-quality stance: when a cluster's generalized template is MORE than this fraction (`0..1`) hole, the report marks it `re_expressed` and surfaces its longest hole-free statement run (`hole_fragment`) instead of letting a hole-riddled signature pass as a clean abstraction. Default `1.0` disables the rule — coverage can never exceed it, so every historical report is byte-identical. Evidence is annotated, never dropped. Root config only, like `max_ted_size`. |
| `--profile NAME`                           | —              | Apply a project profile (`laravel`, `symfony`, `drupal`, `wordpress`, `myadmin`, `generic`, `db-aware-aura`, `db-aware-atlas`, `db-aware-cake`, `db-aware-codeigniter`, `db-aware-couchbase`, `db-aware-couchdb`, `db-aware-cycle`, `db-aware-dibi`, `db-aware-doctrine`, `db-aware-easydb`, `db-aware-elasticsearch`, `db-aware-idiorm`, `db-aware-influxdb`, `db-aware-illuminate`, `db-aware-laminas`, `db-aware-laravel`, `db-aware-medoo`, `db-aware-mongodb`, `db-aware-myadmin`, `db-aware-myadmin-orm`, `db-aware-neo4j`, `db-aware-phalcon`, `db-aware-phpactiverecord`, `db-aware-pixie`, `db-aware-propel`, `db-aware-redis`, `db-aware-redbean`, `db-aware-thinkorm`, `db-aware-yii`, or `auto`). Project profiles seed framework-aware excludes + tuning; `db-aware-*` profiles ship symbol-equivalence packs that extend the stock DB registry with framework-specific call shapes. Explicit CLI flags and the root config file are the tiers above the profile ([Configuration precedence](#configuration-precedence)); a key shadowed by a higher layer is announced by a load note. |

#### From cpd: lines vs. AST nodes (tuning `--min-block-size`)

cpd-family detectors speak in lines (`--min-lines`) or tokens; phpdup's
`--min-block-size` counts **AST nodes** — the block root plus every
descendant parser `Node` (`AstSerializer::nodeCount`; it is the same figure
the JSON report prints per member as `size`, beside that member's `start` /
`end` line span). There is no constant conversion: blank lines, comments and
string interiors contribute zero nodes while every nested expression
contributes one, so a short dense call chain can out-count a longer plain
sequence. Two rules shape the mapping further. Declaration shapes
(`function`, `method`, `closure`, `arrow`, `class`) are min-EXEMPT at
extraction (engine-057 in `BlockExtractor`), so the knob only ever gates
statement-kind blocks — the `if`/`for`/`try` shapes copy-paste reports are
mostly made of. And the node floor is an EXTRACTION gate, not the report
gate: what reaches the report is additionally screened by `--min-impact`
(removable lines) — the line-shaped half of the pair.

Worked bridge instead of a guessed multiplier: take a clone family cpd
already reports at your threshold, run
`bin/phpdup analyze <path> --min-block-size 1 --json bridge.json` (the
domain floor — `min_block_size` admits any integer ≥ 1), open
`bridge.json` and read that family's member rows: each carries `size`
(nodes) and `start` / `end` (lines) for the very spans cpd named. Your cpd
threshold maps to the `size` values of the clones you actually want
surfaced — set `--min-block-size` there.

### Block kinds

Detail for `--kinds` (the options table carries only the summary). The implicit
`all` selects the twelve traversable kinds: `function`, `method`, `closure`,
`arrow`, `if`, `for`, `foreach`, `while`, `do`, `try`, `switch`, `match` —
everything in `Phpdup\Extraction\BlockExtractor::ALL_KINDS` except the five
kinds below. Each of those five is OPT-IN ONLY — never part of the implicit
`all`, because each changes what clustering sees — and each is detection-only
in v1, refused with a typed error by the AST-addressing apply surfaces
(`--apply` and `--refactor-patch`; the individual clauses state the exact
shape).

- `script` (item 1.3) — top-level statement folds. Script clusters cannot be
  `--apply`-ed yet.
- `fragment` (item 2.1) — contiguous 3..40-statement runs mined from every
  executable statement list — function bodies, loop and branch bodies, and
  the script buckets — the cross-declaration "these statements repeat"
  finding; also OPT-IN ONLY, also detection-only in v1 under the same typed
  refusal.
- `class` (item 2.3) — named class/interface/trait/enum declarations
  fingerprinted by their member skeleton — name-blanked, literals folded —
  so same-shape-different-name pairs cluster as declaration twins and
  shared-shape families. JSON class clusters carry a conditional
  `class_shape` verdict table: per shared method the distinct strict/fold
  hash counts decide identical-in-all vs parameterizable vs divergent, the
  base-class proposal. Third never-implicit kind, detection-only in v1 under
  the same typed refusal.
- `html_script` (item 7.2b) — inline `<script>` content windows of
  templates, scanned on the raw-text surface. The fold carries the full
  mixed sequence: raw-HTML runs as position-marked sentinel members and
  real PHP statements between `?>`/`<?php` escapes ride as real Nodes, so
  identical JS clusters across different HTML chrome (the item's point).
  `language='text/babel'` variants are ordinary windows; external `src=`
  scripts mint no window, unclosed windows are discarded (v1 law). The
  fourth never-implicit kind, detection-only in v1 under the same typed
  refusal — the loader re-derives folds positionally.
- `text` (item 7.1) — the native token tier. Non-PHP files the profile
  roster speaks (.js/.mjs/.cjs/.jsx/.ts/.tsx/.json/.tpl/.twig/.yaml/.yml/
  .sh/.bash/.zsh/.css/.scss/.html) are lexed loosely, identifiers/numbers/
  strings blanked, and k-token windows shared across files are extended to
  maximal runs; each run becomes a `text` block carrying the blanked token
  fold as its raw-text evidence. Shared windows pass the seeding screen
  `n_eff = max(2, min(MAX_DF, ceil(ratio × corpusFiles)))` first (roster-S56,
  fixes roster-062 — the `--max-df` knob now binds here too; `TextRunHarvester::effectiveDfCap`
  is the code, this is the prose): `ceil` rounds the file-share UP for parity
  with the AST tier's `NgramInvertedIndex::maxDfFor`, the `min` saturates at
  the `MAX_DF` = 64-file ceiling so a huge corpus never lifts it (a window key
  living in more files than the effective cap is boilerplate and seeds
  nothing), and the `max(2, …)` floor collapses `ratio → 0` onto the screen's
  own ≥ 2 leg. The shipped default `0.01` is a sentinel: at it the tier keeps
  the ceiling byte-identically (an explicit `0.01` is indistinguishable from
  unset), so the mapping is observable for every other set value; `ratio = 1`
  is a structural no-op (no key can out-live the corpus that holds it). The
  fifth never-implicit kind, and the
  only one that widens the SCANNER: the second admission gate opens only
  when a ROOT roster names `text` (`--kinds` or root config; a
  per-directory `.phpdup.json` naming it is refused loudly because the tier
  arms run-wide), so default runs stay byte-identical and still never see a
  `.js` file. Detection covers type-1/type-2 only: renamed JS twins,
  template twins and copied workflow YAML fuse in the exact-hash tier
  (identical blanked runs share one structuralHash) and near-runs ride the
  shared-bag jaccard tier. `text` clusters are report evidence only — no
  PHP exists inside a fold, so `--apply` and `--refactor-patch` refuse them
  (typed exit 1), while text rendering (`--patch`/`--diff`) stays allowed.

  Disclosure posture (roster-S64, fixes roster-033; OWNER ruling
  2026-12-03, arm (a)): the tier ships raw-but-disclosed, never redacted.
  admit-roster: js mjs cjs jsx ts tsx json tpl twig yaml yml sh bash zsh css scss html

  These classes are secret-dense by nature (deploy YAML, shell scripts,
  configs), and blanking governs MATCHING only: every surface that embeds
  member source text — the HTML source panes, the JSON source/evidence
  payloads, `--patch`/`--diff`, evidence packs, audit markdown — re-reads
  the file and publishes its ORIGINAL bytes, so a password in a scanned
  `.yaml` appears verbatim in the artifact. SARIF and GitLab SAST embed no
  source text and carry the raw file identity (path; SARIF as its
  percent-encoded URI) plus line coordinates. The mint doors (fold
  stream, names, AuditMd's inline/code venues) substitute the
  stream-forging control class only — the FORGE_BYTES roster
  (NUL/LF/CR/ESC) — never secrets: other control bytes in a minted name
  ride raw, and the fold stream is control-free via the tokenizer gate,
  not the mint substitute. No redaction knob exists because redaction
  was not the ruling. A report
  written over a secret-dense tree contains those secrets — ship and
  store it like the sources it quotes; the class docblock in
  `src/Text/TextBlockFactory.php` is the
  authority and the README carries the same posture for readers.

Not selectable: `window` — the synthetic marker item 1.2's extraction puts on
statement windows cut from oversized bodies; AST-addressing surfaces
(`--apply`, refactor patches, loader relocation) refuse those clusters with a
typed error.

For the config-side channels of the same roster see the `allowed_kinds`
precedence-chain row under [Configuration precedence](#configuration-precedence)
and the `kinds` field row under [Field reference](#field-reference).

### Output

| Option                                     | Default | Description                                                                            |
|--------------------------------------------|---------|----------------------------------------------------------------------------------------|
| `--html DIR`                               | —       | Write the interactive HTML report into DIR. At scale the index ships a bounded shape: above 500 clusters each row's client-side filter vocabulary carries the first 10 members' paths/names/kinds (every member still appears on the cluster's own page) and the impact minimap count-buckets to at most 500 bars, so expect index bytes to grow with row count, not with members per row; reports at or below 500 clusters keep the full per-row vocabulary byte-for-byte. |
| `--json FILE`                              | —       | Write the structured JSON dump to FILE. FILE may be `-` (or `/dev/stdout`) to stream the dump on the process stdout — see the stdout-sink note below the table. |
| `--sarif FILE`                             | —       | Write a SARIF 2.1.0 report to FILE (GitHub Code Scanning, GitLab Code Quality).        |
| `--gitlab-sast FILE`                       | —       | Write a GitLab SAST v15.x report to FILE.                                              |
| `--diff DIR`                               | —       | Write one `.diff` per cluster (pairwise from member[0]) into DIR.                      |
| `--patch FILE`                             | —       | Write a single cumulative patch file containing every cluster diff.                    |
| `--evidence-packs DIR`                     | —       | Write one evidence-pack JSON document per finding into DIR (item 8.1): members with capped source excerpts, the generalized template (printer-normalized AST text plus its hole roster), a per-member unified diff against that template, drift flags (4.1), the git-history verdict (4.2), helper-adoption counts (3.2) and repo scope (5.1). Ranked and size-capped: the top `100` findings each get a pack (files `<rank>-<finding_id>.pack.json`, the durable 4.4 finding key — cluster ids are run-scoped cross-refs only), excerpts/templates/diffs carry honest truncation markers (adoption lists cap at 50 helpers, flagged), a re-run into the same DIR replaces the previous generation's packs (foreign names survive the sweep), and the report JSON itself does not grow (schema untouched). |
| `--audit-md FILE`                          | —       | Write one whole-analysis **markdown** audit report to FILE (item 6.1), mirroring the agent reports of `docs/old/improve_logic.md` §2.2: scope and method; summary; a top-N table (instances, lines, risk, proposed SSOT); mirrored directories and files (2.2); skeleton families (2.3); fragments and idioms with adoption counts (2.1, 3.1, 3.2, 3.5); literal census (3.3); divergence register (4.1–4.3); accepted divergences (4.4). Finding entries carry the doc's four-part shape — Locations / Evidence / Proposal / Risk-divergence. Producer-gated sections render honest `Pending` postures when their pass was unarmed (the document improves monotonically as knobs arm); rows are size-capped with truncation notes. A pure file sink: the JSON report, the schema and every default output stay byte-identical, and NO LLM is involved — the `llm_*` consent boundary and the data-egress prose in the audit-command note govern only the separate `phpdup audit --audit` document (8.2). Like `--evidence-packs`, the file embeds capped source excerpts and verbatim literal samples: store it with source-level confidentiality. |
| `--apply`                                  | off     | Apply posture: extract each cluster's generalized function and rewrite member call sites — generated names follow the naming posture below. Posture only; what lands on disk is decided by `--dry-run` (below): by default a preview `refactored/apply.diff` is written and member files stay untouched; `--dry-run=false` rewrites the sources in place and lands `refactored/apply-summary.md` instead. A real apply that lands nothing is not a no-op run: the summary still lands — reporting `# Applied: 0 clusters` with a `Skipped:` row per refused cluster — while no `Refactored/` tree, no `backup/` and no member file is written. And the NEXT run reads that summary: the cross-run collision gate (once-S88, sibling of the shell-S48 replay refusal below) treats a left-behind `apply-summary.md` as an earlier real apply's output, so a retry real apply onto the same directory refuses ahead of the pipeline (exit `3`, no analysis was run and no file was written) even though the first run applied nothing — move or delete the summary (or point `--apply-dir` at a free directory) before retrying. Config-file equivalent: root `"apply": true`. Clusters containing `script`, `fragment`, `class`, `html_script` or `text` blocks cannot be applied (see `--kinds`) — refused with a typed error. A run that replays whole clusters from the cluster cache refuses the apply posture too (shell-S48): its member line ranges are from the SAVING run, not re-derived from the current bytes, so a member rewrite anchored at them could land at the wrong lines of the current files — instead of printing the replay warning and writing anyway, the armed run halts before the pipeline's write stage with a typed `phpdup:` refusal naming the replay provenance (exit `1`, zero bytes written, no apply artifact created); report posture is unchanged and still carries the warning. Re-run with `--no-incremental` to rebuild the clusters and their ranges from the current bytes. Statement-region members (`if`, `for`, `foreach`, `while`, `do`, `try`, `switch`, `match`) CAN be applied (php-dup-finder-output-004): a clean region hoists into the artifact and its site is rewritten as the wrapped call statement (the region artifact carries an explicit `return null;` so the emitted `: mixed` contract is honest under strict_types); a member whose hoisted region returns to the enclosing scope or binds a reference (`=&` assignment, by-ref list item, by-ref argument, by-ref foreach value, by-ref nested declaration) is refused by the named UNSAFE gate with a `Skipped:` row and zero writes, leaving the rest of the report applicable. The apply directory anchors to the directory the command is LAUNCHED from: a relative `refactored` is absolutized against the launch working directory before the pipeline is built; scan roots never re-anchor it. An apply directory that already exists as a SYMBOLIC LINK is refused before any work — in both postures, exit `3`, the refusal names the link and its target. Real apply PRESERVES each member file's dominant newline class: a CRLF-authored source comes back CRLF (strict-CRLF majority; ties and LF-dominant sources keep the historic LF reprint), with heredoc and comment interiors emitted exactly as parsed — the reprint rides php-parser's own newline option, so no bytes inside strings are rewritten. Generated files are new artifacts and always ship LF (the extracted function files under `refactored/Refactored/` and the bootstrap stub). The directory itself is a choice — `--apply-dir` (root `"apply_dir"`) relocates the apply tree; its row below states the overwrite-safety postures. |
| `--apply-dir DIR`                          | `./refactored` | With an apply posture (`--apply` or config `"apply": true`): write the apply artifacts under DIR instead of the CWD-fixed `./refactored` — `apply.diff` in the preview posture, `Refactored/` + `backup/` + `_autoload.php` + `apply-summary.md` under `--dry-run=false`. A relative DIR is absolutized against the launch working directory once, before the pipeline is built; scan roots never re-anchor it (the `--apply` row's anchor law verbatim, now about the named root). An absolute DIR outside the project is honored: every confinement door rides the named root — the per-component symlink walk and rooted lexical containment in the extractor, the leaf-symlink refusal (exit `3`, both postures), the cross-run collision gate against an earlier phpdup generation, and once-S199's overwrite-safety gate: a REAL apply whose named DIR already exists and is NOT empty refuses before any analysis with zero files written (exit `3`, the refusal names the root and up to 8 foreign entries; a DIR that cannot even be listed fails closed). An absent or empty DIR is admitted; the preview posture stays exempt on purpose (its `apply.diff` is an always-overwritten named artifact, written atomically). Blank and control-byte-bearing DIR values refuse at admission (exit `2`; the S09/S10 boundary doctrine — a crafted path never reaches a refusal echo or summary row). Inert without an apply posture — nothing is created. Config-file equivalent: root `"apply_dir": "DIR"`; the flag outranks the file. ROOT CONFIG ONLY per-directory, refused on the `serve` wire (sibling of `apply`). |
| `--checkstyle FILE`                        | —       | Write Checkstyle XML to FILE (Jenkins / Sonar / Bitbucket consumers).                  |
| `--csv FILE`                               | —       | Write flat CSV (one row per cluster member) to FILE.                                   |
| `--prometheus FILE`                        | —       | Write Prometheus text-format metrics to FILE (for pushgateway / CI dashboards).       |
| `--timeseries FILE`                        | —       | Append a JSONL summary record (commit-tagged) to FILE for tracking duplicate debt over time. |
| `--graphviz FILE`                          | —       | Write a Graphviz DOT graph (file→cluster bipartite) to FILE — render with `dot -Tpng FILE -o out.png`. |
| `--plantuml FILE`                          | —       | Write a PlantUML class diagram to FILE — render with `plantuml FILE`.                  |
| `--refactor-patch DIR`                     | —       | Emit one `.patch` file per cluster into DIR — heuristic, manual-review-required; generated names follow the naming posture below. |
| `--refactor-tests DIR`                     | —       | Emit a PHPUnit test skeleton per cluster into DIR (data-provider rows mirror the hole observations). |
| `--baseline FILE`                          | —       | CI baseline file. If the file exists, phpdup compares this run against it and exits 4 when new clusters are found. If the file does not exist, phpdup writes the baseline and exits 0 (first-run auto-baseline). A v4 baseline may also carry a `dispositions` register of accepted findings: an accepted finding currently present drops out of the main report into the baseline appendix, is excluded from the exit-4 new-cluster count, and an acceptance whose code drifted (live id no longer matches) RESURFACES fail-open — the replacement cluster stays in the main report, still gates, and the appendix names the superseded id. |
| `--baseline-out FILE`                      | —       | Write current clusters as a baseline snapshot to FILE (overwrites existing). Live acceptances harvested this run — `@phpdup-ignore` directives and the root `accepted` config list — are persisted into the snapshot as v4 dispositions, merged over (incoming wins on) any dispositions the prior FILE already carried. |
| `--limit N`                                | `50`    | Maximum number of cluster detail cards printed to the terminal. `N` is an integer ≥ 0; a negative or non-numeric value is fatal (exit 2). Doesn't affect file outputs — `--json`/`--html`/etc. always carry every cluster. `0` prints NO detail cards: unlike the `--candidate-budget` / `--max-clusters` family (where `0` = unlimited), `--limit 0` is not a show-all sentinel — the totals banner and summary line still describe the full set while the card list stays empty. To see every cluster, pass a large `N`. |
| `--summary-only`                           | off     | Render only the top banner and the final summary line — the per-cluster detail cards are skipped (banner totals still describe the full set). |
| `--clusters`                               | off     | Render a one-line-per-cluster table instead of the full per-cluster breakdown.         |
| `--scope VALUE`                            | `all`   | Repo scope filter: `all` \| `single` \| `multi` \| `intra-file` \| `intra-package` \| `cross-package` \| `cross-repo` \| `<repo-label>`. Every cluster member carries a `repo` label — the basename of the nearest directory at or above the file, walking up to and including the longest-matching scan root, that holds a `.git` (directory form or the submodule/linked-worktree file form), falling back to that root's basename when no `.git` sits inside the boundary (markers ABOVE a root are operator machine layout, never project shape) — and a composer `package` label resolved the same bounded way from the nearest `composer.json` name. `single` keeps clusters whose members share one repo, `multi` those spanning ≥2 distinct non-empty repo labels; the item-5.1 ladder words filter on the coarsest true rung (`intra-file` = every member in one file, `intra-package` = several files with no second package/repo label, `cross-package` = ≥2 package labels inside one repo, `cross-repo` = the spelled form of `multi`). Ladder words are closed-set values checked BEFORE the label branch, so a scan root literally named `cross-repo` cannot shadow the word; like `single`/`multi` they match zero legitimately and never earn the typo hint. Any other value is treated as an exact repo label and keeps clusters with at least one member from that repo. Applied after ranking, so `--limit`, `--sort` and the CI gates all measure the filtered slice. A typo'd label matches nothing: the run still exits 0 but prints one stderr hint listing the repo labels present. Armed scope also auto-demotes vendored duplicates (item 5.2): clusters whose EVERY member file is a third-party copy — a nested `vendor/` dir, a package-named dir declared by a scan root's `composer.lock`, or a known upstream header (nusoap/workerman/phpmailer/tcpdf) — leave the reported slice (and with it `--fail-on-impact`/`--max-clusters`, which measure exactly what is reported) into the report's own `summary.vendored_duplicates` section, with one stderr line naming the demotion; mixed first-party/vendored clusters are not vendored↔vendored and stay. Detection is always-on but inert to default output; the section key opens only on scope-armed runs (conditional-key posture: rides the current schema, no `SCHEMA_VERSION` event). Cross-repo analysis means one scan path per repository. Root config only — per-directory `.phpdup.json` files carrying this key fail the load. |
| `--scope-labels`                           | off     | Item 5.1: arm the repo/package scope census. The run adds `summary.scope_counts` to the JSON payload — one int per ladder word (`intra-file`/`intra-package`/`cross-package`/`cross-repo`) over the REPORTED cluster set, sum equal to `summary.clusters` — a per-cluster `scope_ladder` word, a per-member `package` label (composer name of the nearest in-root manifest, degrading to the repo label), and one compact `scope-labels …` trailer line. Purely report-side: cluster detection is identical armed or unarmed, nothing persists and no cache key binds the knob; the conditional keys ride the current schema with NO `SCHEMA_VERSION` change (demand-armed carve-out — the unarmed payload is byte-identical, goldens frozen). Unlabeled members join no second bucket: a fully-unlabeled multi-file cluster reads `intra-package`, never a speculative cross-*. Equivalently: config key `scope_labels` (root config only — one scope census per run, never one per subtree). |
| `--sort KEY[:asc\|desc]`                   | `impact:desc` | Cluster sort. Keys: `impact` (removable duplicated lines, item 6.2), `score` (composite: impact × spread × divergence × confidence × declarative-shape demotion), `members`, `block-size`, `lines`, `similarity`, `confidence`, `name`, `file`, `id`. Aliases: `size`/`count` → `members`. Direction may also be given as a leading `-` (desc) or `+` (asc), e.g. `-members`, `+lines`. |
| `--pager MODE`                             | `never`   | Page the CLI report through `$PAGER` (default `less -R`). Modes: `auto` \| `never` \| `always`. `auto` pages when stdout is a TTY and the rendered output exceeds ~60 lines. An unknown mode is fatal (exit 2). |
| `--dry-run [=BOOL]`                        | `true`    | With an apply posture (`--apply` or config `"apply": true`): `true` (bare flag or default) previews — the refactor patch lands as `refactored/apply.diff` and member files are untouched; `--dry-run=false` runs the real apply — member files are rewritten in place and `refactored/apply-summary.md` lands instead of `apply.diff`. Accepted boolean spellings: `true`/`false`/`1`/`0`/`yes`/`no`/`on`/`off`; any other value is fatal (exit 2) at admission. Inert without an apply posture. The exit code of the run is unchanged by either posture. The posture is announced before the pipeline runs: a preview prints `phpdup: dry-run apply posture … no member file is rewritten`, real apply prints `phpdup: real apply armed …` instead. |
| `--stats`                                  | off     | Print pipeline stage timings, block-kind histogram, and worker info after the report.  |

Stdout sink (once-011): every single-file output flag above — `--json`, `--sarif`,
`--gitlab-sast`, `--checkstyle`, `--csv`, `--prometheus`, `--timeseries`, `--graphviz`,
`--plantuml`, `--patch`, `--audit-md` — admits `-` (also spelled `/dev/stdout`) as its
FILE value: the bytes are written to the process stdout, not to a file named `-`, and no
litter is planted in the working directory (the historical behavior of `--json=-` was a
relative `./-` file that moved with the CWD). The write shares the fail-loud byte-for-byte
contract of the file legs. Combine with `-q` for a machine-parseable stream: the human
report body and the `→ -` announce lines drop out and stdout carries exactly the payload.
Directory-shaped sinks (`--html`, `--diff`, `--refactor-patch`, `--refactor-tests`,
`--evidence-packs`, `--apply-dir`) have no single stream to place and keep treating `-`
as an ordinary directory name. The atomic apply artifacts refuse the address loudly with
the same guidance rather than writing torn or missing bytes.

Naming posture for the generated-code surfaces (`--apply`, `--refactor-patch`, `--refactor-tests`): the first cluster to claim a function name keeps it verbatim — including ungainly-but-legal names such as `__construct` — and later collisions gain a suffix derived from their content cluster id.

### What the file counters mean

`analyze` buckets **every scanned file into exactly one** category. The
preprocess summary line, the CLI `files …` accounting line and the JSON
`summary` object (schema 1.10; `JsonSchemaSpec::summaryShape()`) all label
these buckets identically:

| Bucket    | Summary / accounting label | JSON key                          | Meaning                                                                                   |
|-----------|----------------------------|-----------------------------------|-------------------------------------------------------------------------------------------|
| scanned   | `N files` / `N scanned`    | `summary.files` / `files_scanned` | Every file the scanner handed to preprocessing.                                            |
| reused    | `N reused`                 | `summary.files_reused`            | Blocks came from the per-file index cache; the file was not re-parsed.                     |
| processed | `N processed`              | `summary.files_processed`         | Freshly parsed and produced at least one comparable block.                                 |
| no blocks | `N no blocks`              | `summary.files_without_blocks`    | Parsed cleanly but contained no extractable blocks (enums, interfaces, methods-less classes, config arrays). Counted freshly-extracted **and** cache-served alike: a replayed positive-empty cache snapshot books here, like its cold twin, keeping the buckets disjoint (U19). |
| errors    | `N parse errors`           | `summary.parse_errors`            | The file could not be parsed or failed mid-preprocessing.                                  |

**Balance law:** `scanned = reused + processed + no blocks + parse errors`.
The historical `summary.files` key keeps its meaning (scanned); `null` in
the three new counter keys means the producer does not track the bucket
(built-in library path) — distinct from a tracked `0`.

**Block-level honesty (item 0.6, trailing since the schema 1.8 emit):** one counter beside the
buckets is block-level and deliberately NOT part of the file balance law:
`summary.blocks_oversized` — what the size ceiling left invisible, at the
granularity that escaped: with `window_oversized` on, oversized bodies
from which no statement window survived count ONCE, and statements a
salvaged body's window packing silently gave up on (invalid line-geometry,
sub-floor remainders) count individually; with it off, every oversized
drop counts (the historical posture). The default-ON window posture itself
is an owner-ratified behavior change (exec order 2026-11-28): corpora that
contain oversized declarations report differently than before item 1.2.
When it is nonzero the warn note
`N blocks/statements exceeded the max block size and were dropped` rides the final
accounting line; a tracked `0` prints nothing, and `null` again means the
producer never ran extraction accounting. Fresh-extraction semantics: a
cache-reused file was never re-extracted in this run, so warm runs count
only what they actually processed.

When files skipped extraction or failed to parse, the final verdict is no
longer a bare `clean.`: it reads
`no clusters above threshold — but N of M files produced nothing
comparable.` so a corpus that never entered the comparison cannot report
silent success.

#### Scan signals: skips, exclude typos, parse failures

The verdict line above refuses to launder a degraded *corpus*;
the scan stage now refuses to launder degraded *inputs*:

- **Skipped paths.** Every path the scanner could not use — an unreadable
  file or directory, a symlink whose target escapes the tree — earns one
  `phpdup: warning:` line on STDERR and lands on the scan-notes channel
  (`PipelineState::$scanNotes`, the shared channel for report consumers).
  After the walk, one census line at DEFAULT verbosity
  names the totals — `phpdup N path(s) skipped (unreadable, missing, or
  symlink containment)` — so a partial scan is visible without `--verbose`.
  A clean run emits neither the notes nor the census line.
- **Per-directory config layers announce themselves.** Every `.phpdup.json`
  layer the discovery walk ACCEPTS earns one scan note —
  `per-directory config active: <file> steers its subtree (admitted keys:
  …)` — on the same `phpdup: warning:` / scan-notes channel as skipped paths
  (sh-06, php-dup-finder-shell-006). A planted deep-tree layer that resets
  and excludes everything used to zero the scan in total silence: the census
  named no WHO. Now the file that decided it is named, its admitted keys ride
  `summary.scan_notes[]`, and — because a note is left on the channel — the
  all-skipped door below escalates the zero-file result to the exit-`2`
  refusal instead of an exit-`0` blank report. A root config carrying the
  same exclude-everything posture stays exit `0`: the operator chose it and
  no file inside the tree did. `--no-per-dir-configs` makes every subtree
  layer inert up front and leaves exactly one opt-out note in their place.
  That opt-out line is an ANNOUNCEMENT, never skip-evidence: an empty scan
  under the flag stays an honest exit `0` (the note still rides the channel
  so the decision is on the record) — only notes naming a real decline
  (a skipped path, an accepted silencer layer) arm that refusal.
- **Nonexistent paths are refused up front.** A scan path that is neither a
  directory nor a file exits `2` before the pipeline starts with one
  `phpdup: path not found:` line (see *Exit codes*); the silent-zero shape
  is gone. A path that exists but cannot be read stays a *noted skip* — the
  run legitimately continues with the paths that do work.
- **A scan that skipped every file refuses at exit `2`.** When the walk
  yields zero files AND leaves at least one scan note on the channel, every
  candidate was skipped and the corpus was never actually examined — the
  run answers with the named `phpdup: scan skipped every file …` refusal on
  STDERR at exit `2` (E-12, php-dup-finder-once-183). Unlike the pre-pipeline
  doors this refusal POSTCEDES the report: the demanded sinks (`--json`,
  `--html`, every artifact) land first, carrying the valid empty report and
  the scan notes — the evidence the refusal points at. Zero files with NO
  notes — an empty directory, or an exclude posture that removes every
  candidate — is the operator asking to scan nothing: honest clean scan,
  exit `0`, sinks still written.
- **Exclude typos.** Every exclude glob the user owns — config-file,
  framework-profile and CLI-override-dict globs, not the built-in defaults,
  which most trees legitimately never match — is watched across the walk: a
  pattern that matched no path anywhere in the scan is reported once,
  `exclude pattern X matched no path in this scan (typo?)`, and counted in
  the census line. Per-directory `.phpdup.json` exclude lists keep their own
  ownership story and are not typo-censused here.
- **Parse failures.** The summary counts them (`N parse errors`); under
  `--verbose` the run additionally lists each failing file with the parser's
  real message — up to 50 lines, then one `… and N more parse failure(s).`
  fold — instead of discarding the *why* at the worker boundary.

The JSON summary fields for these channels
(`summary.scan_notes[]`, `summary.parse_failures[]`,
`summary.clusters_replayed`) shipped into the payload with the 1.8 bump
(the emit the carrier threading promised); the CLI surface above
is unchanged. A warm run that
replayed whole clusters from the cluster cache now says so at default
verbosity (`phpdup: clusters replayed from the cluster cache — …`), because
such a report's member line ranges came from the saving run's bytes.

#### Corpus-awareness rollups (item 2.2)

`summary.rollups` is a report-stage, read-only census over the run's
clusters, blocks and scanned files, emitted ONLY on `corpus_rollups`-armed
runs (root `phpdup.json` boolean, or the `--corpus-rollups`
flag). Unarmed — the default — the key is
ABSENT and every payload stays byte-identical to the frozen goldens: a
conditional key rides the current schema with no version event (the
`idiom_census`/class_shape carve-out). It never mutates clusters and
changes no detection — cluster lists are identical armed or unarmed, and
it answers "how much of this corpus is even comparable, and where does it
mirror?" independently of what clustered.

- `totals` — corpus-wide counts: declaration species (`functions`,
  `methods`, `classes`, `interfaces`, `traits`, `enums`), `expressions`,
  `call_sites` (the `CallGraph` set: function/method/static calls;
  property fetches, `new` and nullsafe chains are deliberately not call
  sites), distinct call labels, SQL references / distinct tables via the
  same `SqlTableExtractor` the pattern recognisers use, plus `files`,
  `blocks`, `comparable_lines` (interval union of block ranges — a nesting
  never double-counts), `file_lines`, `twin_file_pairs`,
  `mirrored_directories`, `declared_only_pairs`, `direct_comparisons` and
  `seed_candidates_dropped`.
- `top_files` — the `TOP_FILES` files by comparable lines, each with its
  declaration/expression/call/SQL tallies, distinct counts and a
  content-derived `id` (rel path + sorted structural hashes — line-shifts
  and unrelated files elsewhere do not churn it). `files_truncated` says
  how many fell off the cap.
- `twin_pairs` / `mirrored_directories` — file pairs where coverage runs
  both ways past the twin threshold: linked (cluster members carry the
  overlap) or seed-direct (same relative path or basename seeding, then a
  retained-ngram Jaccard/containment compare). Clusters the declarative
  demotion (item 6.2) hard-flags are exempt from twin numerators, so a
  mega-cluster of `toArray` clones cannot fake-inflate coverage.
  `pairs_truncated` / `dirs_truncated` bound the row lists.
- `declared_only_pairs` — same-path/same-name seeds with nothing
  comparable on one side: declaration-only mirror candidates, reported
  (not silently dropped), with `declared_only_truncated`.

The CLI prints one compact `rollups …` line (files, comparable lines,
declarations, call sites, twin pairs, mirrored dirs) in the trailer of an
ARMED run, clean zero-cluster runs included; unarmed runs and legacy
emitters carry no key and print no line. Rollups derive at report time
from bytes the run already holds plus one throwaway parse pass per file —
nothing is persisted and no cache key takes them, so warm and cold armed
runs always show the same census.

#### Finding themes (item 6.4)

`summary.themes` is a report-stage, read-only view over the run's REPORTED
findings, emitted ONLY on `themes`-armed runs (root `phpdup.json` boolean, or
the `--themes` flag). Unarmed — the default — the key is ABSENT and every payload
stays byte-identical to the frozen goldens: a conditional key rides the
current schema with no version event (the `idiom_census`/corpus_rollups
carve-out). It groups findings by shared callee vocabulary and directory —
the doc's "outbound HTTP", "IP math", "error envelopes" archetype — and
feeds NOTHING into clustering or into any other finding: the same findings
are simply presented under themes. The roll-up is JSON-summary-only: unlike
the `corpus_rollups` precedent above there is NO CliReporter trailer line,
and the TUI and server surfaces gain nothing from the arm.

- `basis.call_census` — whether the vocabulary could read the item-3.5
  call-sequence census. `false` means `call_sequence` was unarmed for this
  run and the vocabulary degraded to the refiner's pattern tags alone —
  disclosed, never silent. No second mining pass is ever minted (§5c
  one-walker law): the pass is a pure read of state the run already
  carries, so no cache key binds this knob.
- `totals` — `clusters` (reported findings measured), `themed_clusters`,
  the honest `themeless_clusters` residual (findings no theme claimed —
  counted, never dropped), and `themes`.
- `themes` — at most `TOP_THEMES` rows, ordered coverage desc / kind /
  seed asc. Each row: content-derived `id` (kind + seed, positional
  churn-proof), `kind` (`vocabulary` or `directory`), the winning `seed`,
  a heuristic `label` (the seed plus its dominant directory — semantic
  naming is item 8.2's LLM layer), the FULL `clusters` count and `lines`
  sum, `dominant_dir` (member-weighted, tie-break label asc), and
  bounded `dirs` / `vocabulary` / `cluster_ids` samples, each with its
  own `*_truncated` counter.

Claim law: seeds are tokens or directories shared by at least two
clusters; vocabulary seeds claim before directory seeds; a finding joins at most one theme, the highest-ranked seed
that still finds >= 2 uncovered members for it. The ordering is a total
order over content, so arrival order cannot change the payload.

#### Repo and package labels (item 5.1)

Every scanned block carries a `repo` label and a composer `package` label,
resolved per file by walking UP from the file to — and including — its
longest-matching scan root (never above it: markers in a parent of the roots
are the operator's checkout layout, not a project fact; the same boundary
law the vendored lock-leg follows):

- `repo`: the basename of the nearest directory in that walk holding a
  `.git` — directory form or the submodule/linked-worktree *file* form.
  With no `.git` inside the boundary the word falls back to the root's
  basename, the identical label every pre-5.1 report printed.
- `package`: the `name` of the nearest `composer.json` in the same bounded
  walk, admitted only over composer's own name charset (anything hostile is
  dropped as unnameable — the output-046 posture). A manifest without a
  usable name degrades to the repo label; an unreadable or corrupt one
  prints one skip-with-note per directory on the scan-notes channel and
  degrades the same way, never failing the run.
- `text`-tier folds (kind `text`, item 7.1) are labeled by the same bounded
  file walk — a token-tier body still lives in a directory, so `repo` and
  `package` degrade exactly as above, real labels from the containing tree,
  never a second dialect; the scope ladder over them reads the same
  member facts and stays sensible.

Labels are run context: every member of every cluster is re-stamped from
THIS run's roots on both consumption funnels (preprocess and the report
restamp that also repairs cluster-cache replay), so nothing label-shaped
persists and no cache key binds any of it.

Clusters gain a `scope` of `single`/`multi` (the frozen key) and, on
`--scope-labels`-armed runs only, the item's four-rung ladder —
`intra-file` → `intra-package` → `cross-package` → `cross-repo` — computed
over the same member facts. `--scope` accepts the ladder words as closed-set
filter values (`cross-repo` being the spelled form of `multi`), and armed
runs grow the conditional `summary.scope_counts` census (sum identity with
`summary.clusters`), per-cluster `scope_ladder`, per-member `package`, and
one CLI trailer line. The audit-side leg of the item — reversing the
cross-namespace penalty for cross-repo clones — is `--score-mode typed`
(see the `--score-mode` row in [Tuning](#tuning)): cross-repo clusters
skip the >3-namespace penalty and gain
`+0.05` confidence / `+0.10` safety instead, since one shared helper erases
N repo-local copies. Every conditional key rides the current schema with no
version event: unarmed payloads stay byte-identical and the goldens stay frozen.

### Runtime

| Option                                     | Default     | Description                                                                                            |
|--------------------------------------------|-------------|--------------------------------------------------------------------------------------------------------|
| `-c, --config FILE`                        | —           | Load settings from a `phpdup.json` config file. Which layer wins what is the one box: [Configuration precedence](#configuration-precedence) (for flat scalars a CLI flag that names the key beats the file; the root file's `paths` is that box's stated exception — it replaces the CLI scan roots). |
| `-j, --workers N`                          | `0` (auto)  | Worker count for parallel preprocess + pair scoring. `0` = auto-detect the CPU count (see *Worker auto-detection* below; `PHPDUP_WORKERS` seeds it). `1` = serial. A value above the pool ceiling (`4 × detected CPUs`) is admitted with a `phpdup: warning:` note on STDERR — the pool clamps every run to the ceiling instead of failing admission. |
| `--no-cache`                               | off         | Silence the per-file disk caches for this run, **reads and writes alike**: the AST parser blob cache under `cache_dir` is neither read nor written (every file parses fresh in the workers), and the per-file incremental index (`IndexStore`) is not reused, so the refactor stage has no cached ASTs to reload. **Not** governed by this flag: the cluster cache (`clusters.list` / `clusters.idx` under `cache_dir`) is still written — that is controlled by `--no-incremental` / the `incremental` key, not by `--no-cache`. |
| `--no-incremental`                         | off         | Disable per-file index-snapshot reuse. Forces re-fingerprinting every file.                            |
| `--no-lazy-ast`                            | off         | Keep all original ASTs in memory throughout the run. Higher RSS, slightly faster anti-unification.     |
| `--low-memory`                             | off         | Use CompactNgramBag (int-keyed n-gram fingerprints — the xxh64 digest held as a positive 63-bit key) + CanonicalNodePool interning for lower RSS on large corpora, at the cost of some speed. **May reduce detection sensitivity**: gram-key merging fakes overlap between distinct digests and inflates document frequencies past the `--max-df` cutoff, so candidate pairs drop out. Disclosed measurement (php-dup-finder-once-027): a 169-file corpus reported 159 clusters with the flag off vs 92 with it on under the earlier 32-bit `hi ^ lo` fold scheme; the current 63-bit masked key narrows the merge class to digests differing only in bit 63 — birthday-wise negligible for real corpora, but the mode still changes the comparison input and is not a pure speed switch. The node-pool interning leg is output-invisible. The mode rides both on-disk cache keys, so a warmed low-memory cache never replays into a default run and vice versa (`tests/Unit/Cli/CacheKeyKnobReplayTest.php` is the fence). |
| `--stage STAGE`                            | —           | Halt the pipeline after STAGE: `scanning` \| `preprocessing` \| `clustering` \| `refactoring` \| `reporting`. An unknown name is fatal: the run is refused with exit 2 before the pipeline starts. |
| `--debug-log FILE`                        | —           | Append every `-vvv`-level debug pipeline message to FILE. Messages are also emitted to stderr when `-vvv` is set; this flag ensures they are preserved to disk for post-run inspection. Every appended line is prefixed with a UTC ISO-8601 stamp (`2026-12-23T12:00:00Z <message>`) and every fresh open writes a `── run @ <iso> pid=<pid> ──` banner, so a file that accumulates repeated runs (nightly daemons, the serve job pool) stays attributable. The sink meters the file against an 8 MiB ceiling: the append that finds the meter at or over it writes a final `── size ceiling (8388608 bytes) reached; later entries dropped ──` marker, surfaces exactly one `phpdup: warning:` on stderr, and stays silent for the rest of the run (stop-and-warn-once — nothing already on disk is truncated). The ceiling guards growth, it is not an exact quota: each fresh open is admitted with its banner even at a full file, so concurrent appenders may overshoot together by a banner plus marker each. |
| `--diff-base REF`                          | —           | Git ref for diff-scoped analysis. When set, scans only files changed in `git diff --name-only <REF>..HEAD` plus their "clone cohort" — all files sharing n-gram fingerprints with the changed files. Useful for per-PR analysis in CI to limit scope to only affected files and their clones. A ref git cannot resolve, or a cohort that matches none of the named scan roots, refuses the run at the exit-`2` door (the unscoped full scan is never silently substituted — see *Exit codes*). |
| `--trust-in-root-cache`                    | off         | Read the on-disk AST cache even when `cache_dir` resolves **inside** a scan root. Because the default `cache_dir` is the relative `.phpdup-cache`, a normal run stores blobs inside the tree it scans — so cloning an untrusted repository and running `phpdup analyze .` would otherwise serve the repo author's committed cache entries as freshly parsed code (a cache-poisoning / fabricated-duplicate vector, engine-006). Off by default: an untrusted run **refuses those reads**, reports real code (one cold parse pass) and prints a notice. Pass this flag only for trees you control and whose cache you deliberately committed for reuse. CLI-only (no config-file key); cache writes are unaffected, and the gate holds on the `--workers` fork path too. The default cache posture is otherwise unchanged — `cache_dir` still defaults to `.phpdup-cache`. |
| `--no-per-dir-configs`                     | off         | Treat every per-directory `.phpdup.json` layer in the scanned tree as **inert** for this run: discovery never walks, so no subtree file can steer excludes, block kinds, normalization depth or any other honored key (sh-06). CLI-only (no config-file key, like `--trust-in-root-cache`): a root or subtree file naming `no_per_dir_configs` fails the load as the unknown key it is. The opt-out is per-invocation by design — a tree that may contain planted layers should not be able to switch its own disclosure off through a file inside it. Every accepted layer already announces itself on the scan-notes channel (see *Scan signals*); this flag replaces those announcements with one opt-out note — and that note is an announcement, never skip-evidence: a zero-file scan under the flag stays an honest exit `0`. |

#### Cache retention and pruning

phpdup ships no prune subcommand and no retention CLI flag — deliberately,
and since the load sweep (php-dup-finder-once-060) it needs neither: every disk
store sweeps its own dead weight ON LOAD. The first read of a run prunes
entries dormant past a 90-day mtime horizon (a constant,
`CacheGc::HORIZON_DAYS` — config-key disposition documented on the
`cache_dir` row; no flag by plan), and pruning is strictly conservative:
only entries that provably cannot serve another hit are reaped — a
superseded parser stamp or config key, a source file that no longer
exists, a corrupt header, or a name this store never wrote — while an
entry whose fingerprint still matches a live source is kept however old
it is, and a cache HIT renews its entry's use witness. Stale entries
therefore self-evict instead of accumulating forever (the finding's
artifact: 11,043 orphan snapshots on one repo with no eviction path at
all). Before that sweep the disposition was **documented rm** (owner
ruling: documented removal over an implemented flag); rm still
works and is still the right answer for clearing SUSPECT state — the
retention sweep is about unbounded growth, while trust belongs to the
directory gates, which run before any pruning. Every entry stays
content- and fingerprint-verified: a stale or pruned entry is a
correctness non-event — it can only waste disk, never serve wrong
results — and a prune that catches a still-valid dormant slot costs
exactly one recompute. The stores self-heal around a removed or poisoned tree — a vanished dir
is recreated private (0700, blobs 0600) by the next construction, a
group-writable dir is write-tightened on adoption, a symlinked one is
refused outright with the store degraded to plain misses — and
`--no-cache` silences the per-file stores' reads and writes for a single run
(the cluster cache is governed by `--no-incremental`, see its option row) —
without deleting anything.

### TUI / watch

| Option                                     | Default | Description                                                                                          |
|--------------------------------------------|---------|------------------------------------------------------------------------------------------------------|
| `--tui`                                    | off     | Show the live SugarCraft dashboard while analysis runs. Requires a real TTY.                         |
| `--theme NAME`                             | `ansi`  | TUI theme: `ansi` \| `plain` \| `charm` \| `dracula` \| `nord` \| `catppuccin`. An invalid name is fatal (exit 2) even without `--tui`. |
| `--plain`                                  | off     | Force plain CLI output (no TUI, no ANSI colors). Useful when CI shells report `isatty()=true`.      |
| `--watch`                                  | off     | Stay running and re-analyze on file changes. Backend tiering: `auto` picks the native inotify tier when the PHP inotify extension is present and falls back to a `React\EventLoop` poll timer otherwise (the 1.5 s tick is the POLL-fallback figure, not an inotify latency); the chosen tier and any fallback notice print on stderr at startup. Events are hints, not dispatches: each backend hint arms one debounce window (`FileWatcher::DEBOUNCE_SECONDS`, deliberately not a CLI flag), and the window's expiry re-enumerates the watchable set and dispatches exactly one pass for the whole coalesced burst. Combines with `--tui`. |

#### Keyboard shortcuts

The `--tui` dashboard binds exactly the keys below, read live from
`PhpdupModel::handleKey()`. The table and the binding surface are kept in
mechanical parity both ways by `tests/Unit/Tui/TuiKeymapDocsBeltTest.php`:
an active binding with no row here, or a row here the model never binds,
fails the test. (The one-line `h` overlay in the dashboard shows the same
roster while it is open.)

| Key        | Action                                                                                                  |
|------------|---------------------------------------------------------------------------------------------------------|
| `Up`       | Cycle focus to the previous stage pane (Scanning · Preprocessing · Clustering · Refactoring, wrapping)  |
| `Down`     | Cycle focus to the next stage pane (wrapping)                                                           |
| `Left`     | Detail pane: show the previous cluster (wrapping)                                                       |
| `Right`    | Detail pane: show the next cluster (wrapping)                                                           |
| `Enter`    | Open the cluster detail; on an open detail, toggle the expanded posture (always restarts at the first page) |
| `Esc`      | Fold an expanded detail (back to its first page); on a folded detail, close it                          |
| `PgUp`     | Expanded detail: step to the previous page                                                              |
| `PgDn`     | Expanded detail: step to the next page                                                                  |
| `Home`     | Expanded detail: jump to the first page                                                                 |
| `End`      | Expanded detail: jump to the last page                                                                  |
| `t`        | Cycle the cluster-list sort key (impact → members → block-size → lines → similarity → confidence → name; direction unchanged) |
| `T`        | Flip the sort direction (ascending / descending)                                                        |
| `h`        | Toggle the in-app help overlay                                                                          |
| `q`        | Quit the dashboard                                                                                      |
| `Ctrl+C`   | Quit the dashboard (same disposition as `q`)                                                            |
| `Ctrl+Z`   | Suspend the dashboard to the background (SIGTSTP semantics; the shell's `fg` resumes it)                |

The page keys (`PgUp`, `PgDn`, `Home`, `End`) act on an **expanded** detail
only — while the detail is folded they are no-ops, as are the detail
walking keys when no cluster is open.

### CI / Baseline

The `--baseline` and `--baseline-out` flags implement an incremental CI gate
workflow: accept the current state of duplication as a baseline, then fail the
CI build only when **new** duplicate clusters appear in subsequent runs.

**How it works:**

- `member_hashes` are the primary identity key. A block's identity is
  `sha256(underRoots(file) . '|' . structuralHash)` — the block's file
  path reduced to its root-relative, separator-folded form, `|`, and
  the block's normalized structural hash. Line numbers are NOT in the
  recipe (v1's `sha256(file + start_line + end_line)` churned every
  entry whenever an unrelated edit shifted lines above a block), and
  neither are cluster IDs, which may change as clustering algorithms
  evolve. Each entry carries one hash per member block, duplicates
  included, sorted; the subset check below counts those raw members —
  a current cluster is covered only when its whole member multiset fits
  inside the list of ONE baseline cluster.
- A cluster is considered **new** if its member hashes are not a subset of
  any baseline cluster's member hashes. This means a baseline cluster may
  grow (new members added) without triggering a new-duplicate gate.

**Workflow:**

1. **First run — create baseline:**
   ```bash
   bin/phpdup analyze src --baseline baseline.json
   # If baseline.json does not exist: writes baseline, exits 0
   ```

2. **Subsequent runs — detect regressions:**
   ```bash
   bin/phpdup analyze src --baseline baseline.json
   # Exit 0 if no new clusters
   # Exit 4 if new clusters found (CI gate failed)
   ```

3. **Explicit baseline update:**
   ```bash
   bin/phpdup analyze src --baseline-out baseline.json
   # Replaces baseline.json atomically (temp + fsync + rename under
   # LOCK_EX: readers never see a half-written file), exits 0
   ```

**Accepted findings and the appendix (v4).** A baseline is not only a hash
snapshot: a team decision to KEEP a duplication (suppressed with
acknowledgement) rides the same file as a `dispositions` map,
`{finding_id: {status, note?, accepted_at?, provenance}}`, where status is
`accepted` or `unresolved` and provenance records the member files, their
mtimes, the member hashes and the git SHA (when one is available) of the
run that took the decision. Acceptances come from three sources, in
precedence order: the registry (dispositions inside the `--baseline`
file), in-code directives (`// @phpdup-ignore <finding-id>` or
`// @phpdup-ignore *`, optionally followed by a free-text reason, inside
one of the finding's member files — a directive can only accept findings
that touch its own file), and the root `accepted` list in `phpdup.json`.
A directive whose token matches no finding id (and is not `*`) is inert —
a bare reason text is never an acceptance.
Persisting is NEVER the default (FunctionNameRegistry posture): decisions
reach a file only through the explicit `--baseline-out` / first-run-write
legs above. An accepted current finding leaves the main report — CLI,
HTML and the cluster counts — and is enumerated in the baseline appendix
instead; `unresolved` entries never suppress anything; and an acceptance
whose provenance files now carry a DIFFERENT finding id RESURFACES: the
live cluster stays in the main report and still trips the exit-4 gate
(fail-open re-review), while the appendix names both the live id and the
superseded one. Nothing renders when no decision exists — a run without
baseline dispositions, directives or an `accepted` list reports exactly
as before this feature.

**Exit codes:** every `--baseline` / `--baseline-out` outcome — first-run
write, `--baseline-out` refresh, clean compare, an empty or corrupt gate
input, and a compare that found new clusters — is classified in the single
[Exit codes](#exit-codes) table of this document; the corrupt-input door
(warn + report + late exit-2 refusal, repair named twice) is stated once,
in the `2` row. No local table restates them here (the exit-code
unification). One composite to name: a `--baseline-out` refresh aimed AT a
corrupt file heals it — the write leg is precisely the documented escape
hatch, so the file always lands — and the run still refuses at exit 2 with
the repair advice: healing and reporting are both true.

**Example CI pipeline:**

```bash
# In CI: fail if new duplication introduced since main branch baseline
git fetch origin main
# Stage main's baseline in a scratch file. Never `cp` onto or over the
# tracked baseline.json: a copy interrupted mid-write hands the next job
# a truncated gate input (empty/corrupt baselines are refused at the exit-2
# door — see the Exit codes section at the end of this document), and a
# careless restore overwrites the accepted state with scratch bytes.
git show origin/main:baseline.json > .phpdup-baseline-ci.json 2>/dev/null \
    || rm -f .phpdup-baseline-ci.json

bin/phpdup analyze src --baseline .phpdup-baseline-ci.json
STATUS=$?
rm -f .phpdup-baseline-ci.json

exit $STATUS
```

If `main` carries no baseline yet, the scratch file is removed and
`--baseline` sees a missing file: first-run auto-baseline, exit 0 — the
gate starts once main has an accepted baseline. To re-accept the current
state deliberately, refresh the tracked file with
`bin/phpdup analyze src --baseline-out baseline.json` (atomic replace)
in a normal commit — never with `cp`.

### Validation

| Option                                     | Default | Description                                                                              |
|--------------------------------------------|---------|------------------------------------------------------------------------------------------|
| `--validate-config`                        | off     | Validate the `--config` file against the documented schema and exit without running analysis. |

### Symfony built-ins

| Option                | Description                                                                       |
|-----------------------|-----------------------------------------------------------------------------------|
| `-h, --help`          | Show help for the current command. `bin/phpdup help analyze` works too.           |
| `-V, --version`       | Display application version.                                                      |
| `-q, --quiet`         | Suppress all output except errors.                                                |
| `--silent`            | Do not output any message (stricter than `--quiet`: even error output is suppressed here — what survives is only the exit code).          |
| `-v` / `-vv` / `-vvv` | Increase verbosity.                                                               |
| `-n, --no-interaction`| Don't prompt for input.                                                           |
| `--ansi` / `--no-ansi`| Force or disable ANSI output.                                                     |

## `audit` — options

`phpdup audit` IS `analyze` for the drive (same admission doors, same
pipeline, same report body on stdout, same exit-code contract) plus a
judgment layer: it builds the item-8.1 evidence packs in memory, sends
them to a configured LLM in batches to fill in **title, proposal, risk,
effort and "intentional?"** per finding, then runs one theme-merge pass
that groups findings into themes — with **semantic labels** (an English
phrase such as "outbound HTTP retry"), the layer the `themes` docs
deferred to item 8.2 — and writes the summary and a landing order. The
deliverable is a standalone `phpdup-audit` JSON document (schema
`phpdup-audit`): the analyze report shapes never grow a field, so every
existing consumer and the Golden snapshots are untouched by this
command's existence. DATA EGRESS, stated plainly: the evidence packs
embed source excerpts of the scanned code, so setting `llm_url` is the
operator's consent for those excerpts — alongside the finding metadata —
to leave the machine toward that endpoint; a private-range endpoint
additionally requires the explicit `llm_allow_private` opt-in (SSRF
admission), and the bearer token never rides any artifact, only the live
request header.

| Option              | Default | Description                                                            |
|---------------------|---------|------------------------------------------------------------------------|
| `--audit FILE`      | —       | **Required.** Write the `phpdup-audit` document to FILE. Written atomically (tmp+rename); a missing parent directory or an unwritable target is a loud error and exit `1`. Paths carrying control bytes are refused at admission (exit `2`). |
| `--dry-run-packs`   | off     | Inventory the evidence packs on stdout (rank, finding id, pack bytes, batch plan) and write the document with every annotation pending — ZERO transport calls even when `llm_url` is armed. The cost gate before the first real run. |

The endpoint is configured exclusively through the root config file
(there are deliberately **no `--llm-*` flags** — analyze never consumes
these keys, and a per-run argv arm would fork the endpoint mid-cohort):
`llm_url` (base URL; the paths `/annotate` and `/themes` are appended),
`llm_model`, `llm_max_findings` (annotation scope, default 100) and
`llm_allow_private` (SSRF opt-in for a private-range sidecar; public
https needs nothing). The bearer rides `PHPDUP_LLM_TOKEN` (env-only, see
[Environment variables](#environment-variables)). Verdicts are cached by
evidence-pack content hash under `<cache_dir>/llm-annotations/` (keys
bind host + model + prompt version), so **reruns pay only for changed
findings**; cached judgments are re-validated through the same shape
guards as fresh ones, and a corrupt entry degrades to a miss. Failure
anywhere in the judgment layer (no token, transport down, refused
shapes) ships the un-annotated document with honest `notes[]` and leaves
the **drive exit code unchanged** — `audit` never launders or invents
exit codes; a tripped CI gate still exits `3` with its document written.
`--apply`, `--tui` and `--watch` are refused at the door (exit `2`): the
audit posture is read-only. All other `analyze` flags — including
`--diff-base`, `--history` and `--scope-labels` — pass through and behave
exactly as documented above — including `--themes`, whose argv leg E-26
registered together with `--idiom-mining`, `--helper-adoption`,
`--call-sequence`, `--literal-census` and `--corpus-rollups`. The root
`phpdup.json` key stays the second admission for all six, so an audit run can
theme from either channel.

## `serve` — options

The endpoint map, security model and operation notes live in
[docs/SERVER.md](SERVER.md).

| Option                | Default       | Description                                                                                     |
|-----------------------|---------------|-------------------------------------------------------------------------------------------------|
| `--host HOST`         | `127.0.0.1`   | Host to bind. Loopback by default; a non-loopback host is refused without `--bind-public`.      |
| `--port PORT`         | `8080`        | TCP port to bind.                                                                               |
| `--bind-public`       | off           | Allow binding to a non-loopback address. Refused unless `--token` is set too — both opt-ins are required to expose the server. |
| `--serve-root DIR`    | CWD           | Root directory to which scanning is confined (realpath-canonicalized). An empty value disables confinement entirely — any path this uid can read becomes scannable; see the SECURITY note in docs/SERVER.md. |
| `--token TOKEN`       | —             | Bearer token required for all requests. Mandatory with `--bind-public`; without it, no authentication is enforced. |
| `--serve-cache`       | off           | Let the synchronous `/analyze` pipeline reuse the AST/cluster caches. Off by default: the historic serve posture re-parses fresh on every request. |
| `--serve-workers N`   | `1`           | Worker count for the synchronous `/analyze` pipeline. Default `1` (serial) prevents a per-request fork storm on many-core boxes; raise to opt into parallel analysis (still capped by the WorkerPool ceiling). `0` restores automatic CPU-count workers. Must be a non-negative integer — anything else refuses the bind during configuration validation, before the socket opens. |
| `--mcp`               | off           | Arm the item 8.3 agent tool surface: a `POST /mcp` JSON-RPC 2.0 route speaking minimal MCP (`initialize`, `ping`, `tools/list`, `tools/call`; notifications answered `202` empty) with read-only query tools `find_clones`, `twins_of_directory`, `census_idiom`, `reimplementations_of_helper` plus `analyze`/`job_status` passthroughs. Completed jobs retain a bounded reduced projection (100 jobs × 5 000 clusters, 1 h TTL, disk-result lazy re-retain) in a `ReportIndex`; the raw report bytes are still never held by the queue. Off by default — an unarmed server answers `POST /mcp` with the same 404 any unknown route gets. Bearer/trust gates apply unchanged; no mutation tool is ever exposed (see docs/adr/0004-agent-tool-surface.md). |
| `--trusted-proxy LIST` | —             | Comma-separated IP addresses of a fronting reverse proxy. A request whose TCP peer matches one of them may present `X-Forwarded-Host`: the rightmost token of the header — the one the named proxy itself wrote, client-injected left-hand entries stay trivia — joins the `Host` allow-list, and for that attested request the `Origin` check also admits `https` (TLS lives at the proxy while the daemon's own wire stays plaintext; `X-Forwarded-Proto` is never read). The default is the empty list, and the empty list IS the off posture: forwarded headers are never read and the `Host`/`Origin` refusals stand byte-for-byte; on a public bind the request-trust gate is unenforced, so the flag is inert there and the startup line says so out loud. Parsed at the door: any malformed element refuses the whole list at startup (exit `1`, the raw value echoed) — the same posture as `--serve-workers`. Entries are address-normalized: an `ip:port` spelling loses its port (`10.0.0.5:8080` is admitted as `10.0.0.5`) and bracketed `[ipv6]` forms keep their inside. See docs/SERVER.md, "Request trust". |

## `init` — options

| Option                | Default | Description                                                            |
|-----------------------|---------|------------------------------------------------------------------------|
| `-p, --profile NAME`  | —       | Manually specify a profile (laravel\|symfony\|drupal\|wordpress\|myadmin\|db-aware-laravel\|db-aware-illuminate\|db-aware-aura\|db-aware-atlas\|db-aware-easydb\|db-aware-dibi\|db-aware-pixie\|db-aware-doctrine\|db-aware-cycle\|db-aware-propel\|db-aware-redbean\|db-aware-cake\|db-aware-codeigniter\|db-aware-laminas\|db-aware-yii\|db-aware-myadmin-orm\|db-aware-myadmin\|db-aware-medoo\|db-aware-phpactiverecord\|db-aware-thinkorm\|db-aware-redis\|db-aware-mongodb\|db-aware-elasticsearch\|db-aware-neo4j\|db-aware-influxdb\|db-aware-couchdb\|db-aware-couchbase\|db-aware-idiorm\|db-aware-phalcon\|generic) instead of detecting one. |
| `-f, --force`         | off     | Overwrite `phpdup.json` if it already exists (no interactive prompt).   |

## `self:update` — options

| Option                     | Default | Description                                                              |
|----------------------------|---------|--------------------------------------------------------------------------|
| `--dry-run`                | off     | Fetch release info and print what would be downloaded, but do not replace anything. |
| `-o, --output FILE`        | —       | Write the downloaded phar to FILE instead of replacing the running one.   |
| `--dev-allow-unsigned`     | off     | DEV ONLY — install without integrity verification (loud stderr banner; never for production). It does not bypass the https-only asset gates (see docs/RELEASE.md). |
| `--verify-artifact FILE`   | —       | Offline verify: path to the artifact (phar) to check.                     |
| `--verify-manifest FILE`   | —       | Offline verify: path to the release manifest JSON.                        |
| `--verify-signature FILE`  | —       | Offline verify: path to the manifest signature file.                      |

The three `--verify-*` options combine into one offline audit invocation: given
all three paths, the manifest signature and the artifact hash are checked
locally, exiting `0`/`1` with no network access and without running as a phar —
the user-facing audit tools of [docs/RELEASE.md](RELEASE.md).

Artifact boot is a build-time pairing: the kernel stub of a shipped phar
resolves the in-archive bootstrap `phpdup-stub.php`, which requires the
archive-root `vendor/autoload.php`, so a bare `php -r` entry-copy repack
regenerates the launcher, drops that pairing, and the clone dies before
dispatch (`_autoload.php` is a different file — the `--apply` bootstrap
landed under `Refactored/`, never loaded by the phar; rebuild artifacts
with `build-phar.php` instead of repacking them).

## `completion` — arguments

| Argument | Description                                                              |
|----------|--------------------------------------------------------------------------|
| `shell`  | One of `bash`, `fish`, `zsh`. When omitted, `$SHELL` is consulted.        |

The output is the standard Symfony Console completion script for the
chosen shell, **prepended with commented-out installation
instructions**. Pipe to a file or eval inline:

```bash
# bash — per-user, XDG-compliant
mkdir -p ~/.local/share/bash-completion/completions
phpdup completion bash > ~/.local/share/bash-completion/completions/phpdup

# fish — auto-loaded on next shell start
mkdir -p ~/.config/fish/completions
phpdup completion fish > ~/.config/fish/completions/phpdup.fish

# zsh — pick a directory on $fpath BEFORE compinit
mkdir -p ~/.zsh/completions
phpdup completion zsh > ~/.zsh/completions/_phpdup
# then in ~/.zshrc, before 'compinit':  fpath=(~/.zsh/completions $fpath)
```

Alternatively, `eval "$(phpdup completion bash)"` (or `fish` / `zsh`)
right inside your shell rc loads it for the current session. The
`#compdef phpdup` directive that zsh autoload requires stays the very
first line of the zsh dump.

## Exit codes

**This is the single source of truth for phpdup exit codes.** Every other
page — README, [docs/CI.md](CI.md), [docs/SERVER.md](SERVER.md),
[docs/JETBRAINS_PLUGIN.md](JETBRAINS_PLUGIN.md) — link-anchors this table
instead of restating it. Codes are the shipped set: `0`, `1`, `2`, `3`,
`4`, `130` (the exit-code unification, php-dup-finder-once-119; the `130`
convention per the signal-safe apply work, the eager `2` door per the
launch-guard work, the safety gates per the fail-loud safety work, the signal contract re-anchored against
`Command::execute()`, `ServeCommand` and `SignalHandler`).

| Code | Meaning                                                                            |
|------|------------------------------------------------------------------------------------|
| `0`  | Successful run. **Note:** `analyze` does NOT exit non-zero when clusters are found (unless CI-gate thresholds are set). Gate CI on the JSON report — an empty `clusters` array means clean. Since E-12 (php-dup-finder-once-087) that contract is consumable: a demanded sink is a promise, so `--json`/`--html` and the other artifact flags ALWAYS land on a completed analyze run — including a zero-file one (all files excluded, empty directory): the file carries the valid empty report (zero clusters, zero-int counters, the run's `scan_notes`), never a missing file an unwary CI would have to special-case. A zero-file scan with no scan notes is `0` for this row's full meaning; one WITH notes is the all-skipped refusal — see the `2` row. The same `0` also carries a baseline write (first-run auto-baseline, `--baseline-out` replace, or a compare that found nothing new), `phpdup init` writing its config or honestly skipping an existing one (nothing to do is NOT a failure), a `completion` script dump, and a `self:update` that completed or had nothing newer to install. |
| `1`  | Two families share this code, listed in one row since the re-table (php-dup-finder-once-089): one code, one meaning column. **Typed runtime halt** — the run stopped on a named runtime condition, each rendering one `phpdup:` error line that names its remedy, never a crash and never a usage dump: a candidate-generation budget halt (`--candidate-budget` overflow); a `script`- or `window`-kind apply refusal; and a failed report write (the fail-loud report-write spine). **Invocation or internal fault** — everything the console layer, not the pipeline, dies on: an **unknown option** (`--nope` → "does not exist" stays at Symfony's `1`; the eager `2` door below deliberately does not cover it); binding faults that are *not* the missing-value class (only that one class is translated below — anything else re-raises into Symfony's boxed usage text at `1`); an uncaught internal error (throwable rendering: reporter or stage crashes); `serve` startup refusals (an invalid `--serve-workers` value, a malformed `--trusted-proxy` list, a foreign-owned results directory, a failed socket bind — runtime posture, never a `2`); `init` with an unknown profile or an unwritable target; and `self:update` download/verification failures. |
| `2`  | Invalid input: one of the doors itemized directly below this table refused the invocation — each answers one `phpdup:` error line at exit `2`, and a refused invocation never writes a report file. The pre-pipeline doors (every item below except the two named next) refuse BEFORE the pipeline runs. The two deliberate exceptions are post-pipeline and DO write their evidence: the corrupt-`--baseline` door lands AFTER the full report renders (see its item), and the all-skipped scan door (E-12, php-dup-finder-once-183) lands after every demanded sink has carried the valid empty report and its scan notes (see its item). |
| `3`  | CI gate triggered: `--fail-on-impact N` tripped (maximum single-cluster impact ≥ N — same canonical formula as the GitHub action's `fail-on-impact` input) or `--max-clusters N` tripped (cluster count > N). The tripped gate is named in the output. Pre-pipeline SAFETY gates ride this code too: real apply (`--dry-run=false`) against a git work tree with uncommitted tracked changes, and an apply directory that already exists as a symbolic link — both refuse before any analysis with zero files written. Since once-S199 the family also carries a third member: a real apply whose `--apply-dir` names an existing NON-EMPTY directory (foreign occupancy; an earlier phpdup generation is answered by the more specific cross-run collision gate ahead of it) refuses the same way, and an unreadable named root fails closed. |
| `4`  | CI gate triggered: `--baseline FILE` was provided, FILE exists, and new duplicate clusters were found that were not present in the baseline. |
| `130` | Cancelled by user (the canonical SIGINT code). A first SIGINT in `analyze` stops the pump cooperatively and still renders the partial report (`phpdup: cancelled by user — partial report rendered`) — a `130` run produced evidence, so treat it as incomplete output, never as a clean scan and never as a crash. A second SIGINT exits `130` immediately after reaping children. `serve` exits `130` from its SIGINT **and** SIGTERM handlers, after unlinking job-result files and reaping workers. |

**The `2` door, door by door** — every refusal that answers `2`:

- A missing required argument.
- An unknown shell for `completion`.
- A schema-validation failure for `--validate-config`.
- A non-numeric or out-of-domain value for a numeric option (e.g. `--min-block-size abc`, `--similarity 1.5`, `--limit abc`, `--min-safety 2.0`, `--max-memory banana`, `--optional-blocks-containment hot`).
- An option written with no value at all (`--limit -1` and a trailing `--limit` — a value beginning with `-` is only admitted attached, as `--limit=<value>`; the missing-value door answers one `phpdup: The "--limit" option requires a value…` line, never the boxed usage dump).
- An invalid choice for `--stage`, `--pager` or `--theme`.
- A non-boolean value for `--dry-run`.
- A scan path that does not exist (`phpdup analyze /nope` is refused with one `phpdup: path not found:` line BEFORE the pipeline — never the old clean-looking exit 0 over `0 files`).
- An empty/whitespace/corrupt `--baseline` gate input (zero bytes, invalid or truncated JSON, or a bare `[]`/`{}` — this door is NOT a pre-pipeline refusal: the scan runs to completion and the FULL report renders first — the late arrival is the boxed refusal, never the report — corruption never launders into the missing-file arm's silent first-run write. Live slot order: one `phpdup: warning:` line names the repair and defers the registry ("registry dispositions not applied this run") BEFORE the frame, the report then renders in full, and at the end the gate re-states the same repair at exit 2 through the console's boxed refusal surface (the message plus the analyze option dump). The repair is named per arm: the empty/whitespace/`[]` messages say delete it to take a first-run baseline; the corrupt/truncated message says restore it from version control — both end with re-accept with `--baseline-out`, and that write leg aimed AT a corrupt file is the escape hatch: the healed snapshot always lands and the run still exits 2, warning only, no boxed dump).
- A `--diff-base` run the tool cannot honor (a ref git cannot resolve, or a cohort that matches none of the named scan roots — refusing the unscoped full scan instead of silently widening it).
- A scan that skipped every file (E-12, php-dup-finder-once-183) — zero files discovered AND at least one scan note on the channel (unreadable or missing paths, symlink containment refusals, inert exclude patterns). This door is NOT a pre-pipeline refusal: the report tail runs in full, the demanded sinks land carrying the empty report and its `scan_notes`, and only then does one `phpdup: scan skipped every file …` line refuse on STDERR at exit `2` — the old clean-looking exit 0 over a never-examined corpus is gone. A zero-file scan with an EMPTY note channel (an empty directory, an exclude-everything posture) does NOT ride this door: nothing was skipped, the scan is honestly empty, exit `0` stands.

A bare `phpdup` with no arguments is the one no-path form that exits `0`:
it prints the command listing (identical to `phpdup list`). Every other
path-less `analyze` form — a flags-only run such as `phpdup --exact-only`
— still hits the `2` door above, whose printed example
(`phpdup src/ --html=build/dup-report`) shows the path-as-positional
shape that runs analyze directly.

Numeric option values are trimmed before coercion: surrounding whitespace
is accepted (`--workers ' 4 '` is the same as `--workers 4`). A value that
is still non-numeric — or outside the option's domain — after trimming
exits `2` as above.

Option admission is EAGER and uniform: a rejected value — non-numeric,
out-of-domain, or an unknown choice for the enum options `--stage`,
`--pager` and `--theme` — prints one `phpdup:` error line and exits `2`
BEFORE the pipeline runs. An option error is always the run's last word;
it never scrolls past under a full report, and a rejected invocation never
writes a report file.

## Worker auto-detection

When `--workers` is `0` (auto), the CPU count is probed portably — no shell
is ever invoked. The first positive answer wins:

1. **cgroup CPU quota** — v2 `cpu.max`, then the v1 cpu-controller
   `cfs_quota_us`/`cfs_period_us` pair. A quota-limited container counts its
   own share (rounding up: 1.8 CPUs → 2), never the host topology.
2. **`/proc/cpuinfo`** — one entry per logical CPU (Linux hosts).
3. **`NUMBER_OF_PROCESSORS`** — the environment variable Windows exports to
   every process (the portable Windows equivalent of `nproc`).
4. **Fallback `4`** — a declared default for platforms nothing above can
   see (e.g. a macOS or FreeBSD host outside a quota).

The detected count also sets the pool ceiling: concurrent children never
exceed `4 × detected CPUs`, whatever was requested (see `--workers` above).

## Environment variables

| Variable          | Effect                                                                                  |
|-------------------|-----------------------------------------------------------------------------------------|
| `PHPDUP_WORKERS`  | **Seed, not override** (lower precedence than `-j` / `--workers`). Seeds the CPU auto-detection used when the worker count is automatic, and therefore moves the pool ceiling too; an explicit `--workers N` (N ≥ 1) always wins. Non-numeric or ≤ 0 values are ignored. |
| `PHPDUP_LLM_TOKEN` | Bearer credential for `phpdup audit`'s endpoint (config key `llm_url`). ENV-ONLY by design: reports embed the resolved config section, so a token in any config surface would ship in every artifact — the audit document records only the boolean `token_present`. Never required (an endpoint without a credential ships the un-annotated document with a loud note), never logged, never written to disk except as the live request header. |
| `COLUMNS`         | Override terminal-width detection for the CLI report.                                   |
| `SHELL`           | Consulted by `phpdup completion` when no `shell` argument is supplied.                  |

## Examples

Default analysis of one directory:

```bash
bin/phpdup analyze src
```

Multiple directories with both human-readable reports:

```bash
bin/phpdup analyze src lib --html report --json report.json
```

Loose threshold to surface more candidates:

```bash
bin/phpdup analyze src --similarity 0.7 --min-impact 10
```

CI-style fast pass for exact clones only:

```bash
bin/phpdup analyze src --exact-only --min-impact 30 --json clones.json
test "$(jq '.clusters | length' clones.json)" -eq 0
```

Every CI-relevant format in one shot:

```bash
bin/phpdup analyze src \
    --sarif       phpdup.sarif \
    --gitlab-sast phpdup.gitlab.json \
    --diff        ./phpdup-diffs \
    --checkstyle  phpdup.xml \
    --json        dupes.json \
    --html        phpdup-report
```

Filter to one block kind and gate on impact:

```bash
bin/phpdup analyze src --kinds=method --min-impact=50 --exact-only
```

Live-reload while you refactor (combines with `--tui` for the live dashboard):

```bash
bin/phpdup analyze src --watch
bin/phpdup analyze src --watch --tui --theme=dracula
```

Type-3 / optional-segment detection (the default) on a small fixture:

```bash
bin/phpdup analyze tests/Fixtures/optional --max-df=0.5 --min-block-size=4
```

Disable type-3 detection for a strict run:

```bash
bin/phpdup analyze src --optional-blocks=off
```

Sort by something other than impact:

```bash
bin/phpdup analyze src --sort=members:desc          # most-duplicated first
bin/phpdup analyze src --sort=block-size:desc       # largest blocks first
bin/phpdup analyze src --sort=lines                 # most duplicated lines (desc default)
bin/phpdup analyze src --sort=similarity:asc        # weakest matches first (review marginal ones)
bin/phpdup analyze src --sort=confidence:desc       # safest refactors first
bin/phpdup analyze src --sort=score:desc            # composite ranking (lines × spread × divergence × confidence, minus declarative-shape demotion)
bin/phpdup analyze src --sort=name:asc              # alphabetical by qualified member name
bin/phpdup analyze src --sort=file:asc              # alphabetical by source file
bin/phpdup analyze src --sort=-impact               # leading - = desc shortcut
bin/phpdup analyze src --sort=+lines                # leading + = asc shortcut
```

Performance diagnostic with stage timings:

```bash
bin/phpdup analyze src --stats --no-cache
```

Halt mid-pipeline for debugging:

```bash
bin/phpdup analyze src --stage=preprocessing --stats
```

Validate the config and exit (no analysis):

```bash
bin/phpdup analyze --config phpdup.json --validate-config && echo OK
```

Install bash completion right now:

```bash
mkdir -p ~/.local/share/bash-completion/completions
bin/phpdup completion bash > ~/.local/share/bash-completion/completions/phpdup
exec bash    # or open a new shell
```

## Configuration precedence

The highest tier that **names** a flat scalar key wins. This is the one
authoritative statement of the whole chain
(php-dup-finder-once-099); every other precedence passage in this file
points here and restates nothing:

```
ROOT LADDER (flat scalars — the rightmost layer that NAMES the key wins):

    CLI flag  (highest)
        ↓
    config file (--config FILE / phpdup.json)
        ↓
    --profile tier (preset or --profile=auto detection)
        ↓
    Config::defaults()  (lowest)

EXCEPTIONS AND EXTRA LAYERS (the complete list — no others):

    paths (root):   a root config file's `paths` REPLACES the CLI scan
                    roots — config-file-over-argv, not flag-over-file.
                    The swap is loud: a run whose file disagrees with
                    the caller's roots prints a `phpdup: warning:` load
                    note naming both sides. No profile carries `paths`;
                    a per-directory `.phpdup.json` may not either; an
                    `analyze` invoked with NO CLI roots is refused at
                    the door (exit 2) before the config file is read —
                    a file's `paths` REPLACES the roots you pass, it
                    cannot stand in for roots you omit (only
                    `--validate-config` is excepted).

    exclude:        never a replacement. Every layer APPENDS: the live
                    list is stock defaults + profile globs + config-file
                    list + programmatic CLI-dict list, deduped in that
                    order. `"exclude_reset": true` drops the inherited
                    layers (defaults + profile) one-way; a `"exclude":
                    []` in any layer is a pure no-op. Frame and glob
                    dialect: the "exclude stacks" subsection below.

    per-directory   each `.phpdup.json` overlays only the files under
    `.phpdup.json`  its own directory, ON TOP of the root-resolved view:
    (subtree        the deepest (longest-prefix) naming file wins for
    overlay)        flat keys — except `exclude`, which APPENDS down the
                    chain. A subtree file's patterns anchor relative to
                    that file's own directory. Discovery of these files
                    is governed by the root-resolved exclude list (a
                    root-excluded tree is never read), and a symlinked
                    candidate is refused before decode, with a skip
                    note. The profile tier lives strictly in the root
                    view and never reaches a subtree file.
```

The per-directory admission roster itself — which keys a subtree file may
carry and which fail the load — is the truth table below the Field
reference; this box states only how the surviving layers combine.

`--profile` seeds framework-aware tuning at its own tier in the box above
(`--profile=auto` sniffs the scan paths to pick it). Before the profile-tier fix the
profile values were merged into the CLI override dict and rode the TOP
tier — `--profile` beat `--config` for every key the profile carried, the
exact defect php-dup-finder-once-031 names. The tier carries exactly the
keys `Command::admitProfileDocument()` maps — `min_block_size`,
`max_block_size`, `normalization_mode`, `similarity_threshold`,
`tree_threshold`, `min_cluster_impact`, `max_df`, `ngram_size`, `sort`,
plus `kinds` (the `allowed_kinds` leg), `db_symbols` (the symbol-pack
legs) and `drift_flags` (the item 4.1 vocabulary leg, deposited AS-IS) —
and every one of them is consumed at that tier (never admitted-inert).
Since once-S54 the tier no longer eats what it cannot map: a profile
document speaks the config grammar through that door's TWO existing
rosters, forking no third one. A key that is neither profile-carried nor
a real config key (a typo like `min_blocksize`) REFUSES the load with the
same `Unknown config key` sentence the root `phpdup.json` refusal speaks —
same message, same exit-2 door, identically on `--profile` runs and the
`--config=<profile.json> --validate-config` probe (the once-S138 both-doors
parity; `--validate-config` itself validates the `--config` file and opens
no `--profile` leg of its own — pointing `--config` at the profile document
is the probe). A
legitimate config key that the profile tier simply has no leg for
(`candidate_budget`, `window_oversized`, the root-only families) earns one
`phpdup: warning:` line naming the key and the profile file before the run
proceeds without the value — the once-S41 inert-producer-key posture:
admitted-but-dropped here is loud, never silent. When a root config file
shadows one or more profile-carried keys, the run prints a single
`phpdup: warning:` load note naming each shadowed key — the demotion is
loud, never a silent drop.

Two profiles (`generic`, `db-aware-myadmin`) additionally ship a
`drift_flags` block — the guard/sanitizer/auth/options vocabulary for the
item 4.1 `DriftAnalyzer`. It is a real admitted stance, end to end:
`admitProfileDocument` deposits the block AS-IS on the tier above, the root
`phpdup.json` may carry the same key, and
`ConfigLoader::extractDriftVocabulary()` validates and canonicalizes
whichever layer speaks (CLI
dict > config file > profile — the db-symbol-pack precedence shape; a
layer that names the block REPLACES it wholesale, never a per-key blend;
malformed payloads and unknown sub-keys fail the load loudly). The
canonical four-list vocabulary rides `Config::$driftVocabulary` into
`ReportStage`, which constructs the mounted `DriftAnalyzer` with it — so
`--profile generic` (or `auto`, or the root key) arms the four predicates
through the real CLI. Empty/absent vocabulary keeps the analyzer inert: a
no-profile run reports zero drift findings with byte-unchanged output (the
Golden and CI legs never arm it). Root config only — per-directory
`.phpdup.json` files carrying this key fail the load; no CLI flag
(`accepted` sibling posture — a subtree choosing which drift findings
exist is the same suppression-hazard family, item 4.4).

The profile tier reaches the resolver inside the data
tier, with config-file keys folded over profile values before it runs; the
table of record is the `$flatKeys` list in `src/Cli/ConfigLoader::load()`
plus `ConfigLoader::NUMERIC_KEYS` — never hard-count it here, the list
grows with each flag. `src/Cli/OverrideResolver` applies the overrides →
data → base rule for the numeric/flat keys that share the same precedence:
`min_block_size`, `max_block_size`,
`normalization_mode`, `similarity_threshold`, `tree_threshold`,
`min_cluster_impact`, `max_df`, `candidate_budget`, `ngram_size`, `cache_dir`, `parallelism`,
`workers`, `incremental`, `lazy_ast`, `sort`, `ted_weights`, `scorer`,
`fingerprint_id_mode`, `scope`, `score_mode`, `scope_labels`,
`ir_threshold`, `ml_pair_threshold`, `debug_log`, and `low_memory`.
`max_ted_size` joins this list but has no CLI flag (config
file only — it sits alongside `fingerprint_id_mode` as a root-only key).
`window_oversized` joins it the same way: a config-file-only boolean root
stance with no CLI flag (item 1.2; see the config-keys table).
`idiom_mining` (item 3.1 ingestion; flag `--idiom-mining`, which E-26
registered on top of the file route this key always had) joins this
flat-resolver family: arming the idiom census is a whole-run
stance — the miner rides the one statement-list walk over the whole tree,
and a per-subtree split would forge two identities for one census, so
per-directory files carrying the key fail the load. An armed run also
disables extraction-cache reuse (warm files emit no mined rows), and it
requires the explicit `'fragment'` kind in `kinds` — see the config-keys
table.
`helper_adoption` joins the same family (item 3.2 adoption; flag
`--helper-adoption`, E-26): the
helper re-implementation ledger is a whole-run derivation over the one armed
idiom census, so per-directory files carrying the key fail the load. It
requires `idiom_mining: true` (Config invariant, exit 2 otherwise) and unlike
idiom_mining touches neither mined rows nor the cache keys — the summary is
rebuilt in-process from the census and the block list, armed or replayed
alike.

`honor_gitignore` joins this list with a CLI flag (`--honor-gitignore`) and
the same root-only posture as `max_hole_coverage`: which files exist for the
run is decided once for the whole tree — a per-subtree split would forge two
identities for one cache key (item 5.2's .gitignore leg).
`history` / `history_window_months` (item 4.2 git-history correlation) join
with the same root-only posture as `idiom_mining`: the correlation answers one
whole-report question (one blame/log census per run over every cluster
member), so a subtree flip would mint a half-armed census — some members
answerable, others silently not. `--history` arms; the window months is
deliberately flag-less (numeric report-tuning knob, `max_ted_size` precedent).
`call_sequence` / `literal_census` (items 3.5 and 3.3, MINE-E) join the same
family as `idiom_mining` / `helper_adoption`, each with its flag —
`--call-sequence` / `--literal-census` (both E-26; the keys stay root-only, so
the file speaks exactly as loudly as argv does). Both MINT
worker rows, so both take the idiom cache-binding that `helper_adoption`
deliberately skips: armed runs bypass extraction-cache reuse and the keys bind
into the `IndexStore` config key (flip invalidates warm caches once; no
`PARSER_VERSION` bump — warm-reused files emit no census rows, and a census
missing them would present a partial truth as complete). `call_sequence`
requires `idiom_mining: true` (Config invariant, exit 2 — it rides the
fragment-gated statement-list capture inside the ONE §5c licensed walker, no
second traversal); `literal_census` takes no precondition — it walks the raw
whole-file tree, where normalization's literal erasure cannot reach it. Each
grows a conditional trailing summary key (`summary.call_sequences`,
`summary.literal_census`) per the demand-armed-key precedent (armed shape
spelled in `JsonSchemaSpec`, rides the current schema, no `SCHEMA_VERSION`
change — unarmed payloads byte-identical, goldens frozen), and neither feeds clustering or
scoring: the brief's ledger posture was taken, so no `MatchTier` was minted
and the dual-vocabulary law never armed. Root config only for both — a
per-directory file carrying either key fails the load: one census per run.
`max_hole_coverage` joins this list with a CLI flag
(`--max-hole-coverage`) and the same root-only posture: a cluster spans
members from many directories, so its re-expression threshold is a stance
about the one final report, never a per-subtree tuning knob.

Each key below rides only the layers that can actually speak it; the
chains name those layers and stay consistent with the box above. A key
not listed here follows the plain ladder.

| Key | Precedence chain |
|-----|-----------------|
| `allowed_kinds` | CLI `--kinds` → config `kinds` → profile `kinds` → the twelve traversable kinds (everything in `BlockExtractor::ALL_KINDS` except `script`, `fragment`, `class`, `html_script` and `text` — those fold/miner/shape/template-window/lexical-tier kinds are opt-in only and never implicit) |
| `optional_blocks.*` | CLI → config `optional_blocks` → `Config` defaults |
| `db_aware`, `trinity_collapse` | CLI → config → `Config` defaults |
| `honor_gitignore` | CLI `--honor-gitignore` → config `honor_gitignore` → `Config` default `false` (root-only key; a `.gitignore` inside a directory the walk never reaches never speaks) |
| `history`, `history_window_months` | CLI `--history` → config `history`/`history_window_months` → `Config` defaults `false`/`12` (root-only keys, item 4.2; the window months has no CLI flag by design — `max_ted_size` numeric precedent: `--history` arms, phpdup.json tunes) |
| `db_symbols` packs | config bucket → profile bucket (per-bucket: a root file naming the `methods` bucket replaces that bucket's profile pack; a bucket the file omits keeps the profile pack live). No CLI flag carries packs; a per-directory `.phpdup.json` may not carry `db_symbols` at all — it fails the subtree load (php-dup-finder-once-141) — so the live channels are the root file, the profile packs and the override dict. |
| `exclude` | The box's APPEND exception: every layer contributes, nothing replaces (defaults + profile + file + CLI-dict, deduped; `"exclude_reset": true` drops the inherited layers). Frame, reset nuance and the glob dialect are the "exclude stacks" subsection below. |
| `paths` | The box's ROOT EXCEPTION — a root config file's `paths` replaces the CLI scan roots (loud load note); no profile or per-directory leg; see the box above. |

### `exclude` stacks — the glob dialect

Explicit exclude lists APPEND to the stock defaults; a single list no
longer wipes them. The one documented escape hatch is `"exclude_reset":
true` (root config file or any per-directory file): everything inherited
below that layer (defaults, profile, ancestors) is discarded and only the
layer's own list survives.

**Per-directory `.phpdup.json` lists are applied at scan time
(php-dup-finder-once-032).** The keys were admitted to the config surface early but had
no scan-side consumer: a nested file's `exclude`/`exclude_reset` changed
the per-file knob view (`Config::effectiveFor()`) while the walk itself
only ever honored the root-resolved list. The walk now honors them too.
Each discovered file contributes one layer governing exactly its own
subtree:

- Its patterns are matched against paths relative to **that file's
  directory** — a `.phpdup.json` in `legacy/` excluding `gen/**` prunes
  `legacy/gen/` and everything under it, and says nothing about a
  `gen/` directory elsewhere in the tree (the root-frame reading in the
  table above applies to root-list layers; a per-directory layer carries
  the same dialect in its own frame).
- Layers chain shallow→deep over the root-resolved list: every list on
  the chain from the scan root down to the entry's directory stays
  active, and each layer APPENDS to the accumulated one — the same
  merge the per-file knob view computes.
- A layer carrying `"exclude_reset": true` re-roots its subtree: the
  accumulated chain below it (stock defaults, profile, root file, CLI
  dict, every ancestor directory) is discarded and only its own list
  survives. The discard is one-way; deeper layers then append again.
- Exclusion prunes at the **directory** level, so a whole excluded
  subtree is never enumerated and its files never enter the scan
  census — the pruning is silent, exactly as for root-list excludes
  (`skipped …` notes stay reserved for environment problems). The one
  exception to the prune is honest re-rooting: when a resetting layer
  sits inside an excluded directory's subtree, the walk descends so the
  re-rooted files can reappear (and everything still unmatched by the
  surviving chain stays skipped).
- Config **discovery** is governed by the root-resolved exclude list
  only. A `.phpdup.json` inside a root-excluded tree (a stock
  `vendor/`, say) is never read — so a vendored package can neither
  poison the run nor write its own escape hatch out of a tree the user
  excluded. A file under a subtree excluded by an ANCESTOR per-directory
  list is still read (and still fails loudly when misconfigured) — it
  just has no effect unless its own list resets, which re-roots its
  subtree as promised above.
- The root config file and the programmatic CLI-dict layer keep their
  root-relative frame. Only per-directory files introduce a nested anchor.

Patterns are matched against paths relative to the scan root and are
**segment-safe** — no star form crosses `/` by accident:

| Pattern            | Meaning                                                             |
|--------------------|---------------------------------------------------------------------|
| `**/vendor/**`     | any `vendor/` directory at any depth — and never `myvendor/`         |
| `vendor/**`        | the root-level `vendor/` only (deep form needs the leading `**/`)    |
| `vendor` / `/vendor` | prunes NO directory: the pattern compiles to a whole-path match (`/vendor` is `/`-trimmed first) while directory probes carry a trailing `/`, so a bare name can only ever hit a FILE named `vendor` — pruning a directory needs `name/**` at root or `**/name/**` at any depth |
| `**` (trailing)    | everything below the preceding directory                             |
| `*`                | within one path segment (never crosses `/`)                          |
| `?`                | exactly one character in a segment                                   |
| `**` mid-segment   | degenerates to `*` (globstar convention) — `**.php` is one segment; write `**/*.php` for any depth |

**Defaults erratum.** The exclude-compiler rewrite promised the nine stock
default excludes behave "exactly as before" the compiler rewrite. The
measured truth is eight of nine: the `**/` prefix form gained segment
anchoring, so lookalike-suffix directories (`myvendor/`,
`my.phpdup-cache/`) stop matching where the old `**` → `.*` expansion
let them through. The one stock default whose real-world result set
changes is `**/.phpdup-cache/**` — it intentionally no longer swallows a
sibling `my.phpdup-cache/` directory. The narrowing is a deliberate
false-positive sweep, not drift.

Unreadable directories are skipped with a `phpdup: warning: skipped
unreadable path … (…)` line on stderr (and recorded on the scanner's
skip-notes) instead of aborting the run.

## Configuration file

`phpdup.json` accepts the same settings as the CLI flags. Some keys have
no flag spelling at all (notably `exclude` / `exclude_reset`); `paths` is
the positional-argument-shaped key, and at the root tier the file's
`paths` OUTRANKS the CLI scan roots — the loud exception stated once in
[Configuration precedence](#configuration-precedence). The Field
reference below only names the layers a key consults; it never re-sorts
them.

```json
{
  "paths":   ["src", "app", "lib"],
  "exclude": ["**/vendor/**", "**/node_modules/**", "**/*.tpl.php", "**/tests/**"],
  "min_block_size":       8,
  "max_block_size":       800,
  "normalization_mode":   "aggressive",
  "similarity_threshold": 0.80,
  "tree_threshold":       0.85,
  "min_cluster_impact":   20,
  "max_df":               0.01,
  "candidate_budget":     60000000,
  "ngram_size":           5,
  "fingerprint_id_mode":  "numbered",
  "scope":                "all",
  "scope_labels":         false,
  "score_mode":           "global",
  "cache_dir":            ".phpdup-cache",
  "parallelism":          "auto",
  "workers":              0,
  "incremental":          true,
  "lazy_ast":             true,
  "kinds":                ["method", "closure"],
  "sort":                 "impact:desc",
  "optional_blocks": {
    "enabled":             true,
    "containment":         0.85,
    "min_overlap":         0.6,
    "max_per_cluster":     3,
    "min_segment_length":  1
  },
  "report": {
    "html": "phpdup-report",
    "json": "dupes.json"
  }
}
```

The report paths deliberately differ from the config file's own name: a
report overwrites whatever its sink names, and `phpdup.json` is the file
`phpdup init` owns — aim a dump at it and the run silently destroys the
config (the README states the same rule; a CI grep enforces it).

The full machine-readable spec is at
[`docs/config-schema.json`](config-schema.json) — drop-in for any
JSON-Schema 2020-12 validator. `bin/phpdup analyze --config phpdup.json
--validate-config` runs an equivalent validator at load time; on the first
violation it prints the offending field path and exits 2.

The producer-leg knobs `idiom_mining`, `helper_adoption`, `call_sequence`,
`literal_census`, `corpus_rollups` and `themes` arm from EITHER channel: the
root `phpdup.json` key or its flag (`--idiom-mining`, `--helper-adoption`,
`--call-sequence`, `--literal-census`, `--corpus-rollups`, `--themes` —
registered at E-26, which retired their config-only posture). Every one of them
stays ROOT-ONLY (a subtree file fails the load), and both channels merge in the
one flat resolver, so the ladder is flag > file > default.
`window_oversized` remains config-only (item 1.2). An
armed knob that lacks its precondition is never a silent no-op: the census
chain (`idiom_mining` without `fragment` in `kinds`, `helper_adoption` or
`call_sequence` without `idiom_mining`) is refused at load (exit 2), and
`--validate-config` pre-announces every such combination the file itself
proves with one `phpdup: warning:` line per key on STDERR (the verdict stays
`config OK` — warn, never refuse). The other four knobs carry no knob-level
precondition and are effective whenever armed.

### Field reference

The **Disposition** column qualifies a row's runtime posture: `documented-inert at root` marks a key the root layer admits and validates but no runtime decision ever reads — the doctrine's home is the root-layer note in "What a per-directory `.phpdup.json` may carry" below, which these cells point to, not restate. `—` means no special disposition: the value is read by the consumers its row names.

| Field                                  | Type             | Default          | Constraints                                                              | Disposition |
|----------------------------------------|------------------|------------------|--------------------------------------------------------------------------|----------------------------------------|
| `paths`                                | list of strings  | (CLI args)       | Non-empty when present; each entry non-empty.                            | — |
| `exclude`                              | list of strings  | sensible default | Segment-safe glob patterns appended to the defaults; `**`/ anchors on whole path segments (see "exclude stacks" above); `"exclude_reset": true` opts out. | — |
| `min_block_size`                       | integer          | `8`              | `>= 1` and `<= max_block_size`.                                          | — |
| `max_block_size`                       | integer          | `800`            | `>= 1` and `>= min_block_size`. Quadratic honesty (engine-007): raising it is not free — every admitted block re-enters pairing, where APTED costs quadratic time AND memory per judged pair (lane-box measured: 52 s / 302 MB peak emalloc — `memory_get_peak_usage(true)` — on a 3338-node near-identical pair, 144 s / 842 MB at 5048 nodes); it widens verdicts only in lockstep with `max_ted_size`, and pairs above `AptedDistance::MAX_NODES` (3200) are refused by the decoder's self-defence ceiling regardless of any knob. | — |
| `normalization_mode`                   | string           | `"aggressive"`   | One of `strict`, `default`, `aggressive`.                                | — |
| `similarity_threshold`                 | number           | `0.80`           | `0.0 ≤ x ≤ 1.0`.                                                         | — |
| `tree_threshold`                       | number           | `0.85`           | `0.0 ≤ x ≤ 1.0`.                                                         | — |
| `min_cluster_impact`                   | integer          | `20`             | `>= 0`.                                                                  | — |
| `max_df`                               | number           | `0.01`           | `0.0 ≤ x ≤ 1.0`. Live on the AST tier's candidate seeds; since roster-S56 also bound on the token tier's seeding screen (`TextRunHarvester::effectiveDfCap`, formula in the `text` kind entry above) — the shipped `0.01` sentinel keeps the tier's 64-file ceiling byte-identically, every other set value binds. | — |
| `candidate_budget`                     | integer          | `60000000`       | `>= 0`; `0` = unlimited pair generation (guard opted out).               | — |
| `candidate_mass_filter`                | boolean          | `true`           | Item 0.5 F3: multiset upper-bound pre-test inside candidate generation — `Sum_v min(A(v),B(v))` bounds the bag intersection, so provably-dead pairs are skipped WITHOUT the intersection scoring walk (42–46x fewer pairs on storm corpora, zero true-edge loss). Root config only — per-directory `.phpdup.json` files carrying this key fail the load; no CLI flag in v1 (`max_ted_size` precedent). | — |
| `ngram_size`                           | integer          | `5`              | `2 ≤ n ≤ 10`.                                                            | — |
| `fingerprint_id_mode`                  | string           | `"numbered"`     | One of `numbered`, `un-numbered`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load; no CLI flag in v1. `un-numbered` strips the `__V`/`__CALL`/`__PROP`/`__CLASS` occurrence counters from the n-gram bag AND the tree-edit labels together; Jaccard/containment/TED are monotone under the coarsening (no today-accepted edge is lost). | — |
| `max_ted_size`                         | integer          | `800`            | `>= 1`. Node-count cap for APTED judgment: a pair whose LARGER member exceeds it skips the TED call — accepted on Jaccard alone with edge tier `jaccard-unverified` (weight = Jaccard score), else falls through to containment/IR/ML unchanged. Default equals the `max_block_size` extraction ceiling, so the gate is inert out of the box and every golden stays byte-identical. Root config only — per-directory `.phpdup.json` files carrying this key fail the load (a pair spans two directories); no CLI flag in v1. Why the ceiling exists: a pair judged at the cap pays full-tree APTED on its complete canonical payload — the historic full-grid DP cost measured ~161 s / ~1.2 GB per pair, now ~2.3–6 s per verdict with the band + lazily-allocated memo grid (~0.55M entries at 800-node size); the 800 default keeps that worst-case per-pair cost bounded, and the FAMILY sum (many just-under-cap near-identical pairs whose APTED charges together outrun any single gate) is bounded AGGREGATE-side by the internal `max_ted_cost` safety budget — charged identically in BOTH scoring engines (the serial `Clusterer` and the parallel `PairScoreWorker` the CLI actually drives), so the cap is no longer a serial-only guarantee the fork lane slipped past; like `max_ted_size` it is an internal constant (`Clusterer::DEFAULT_MAX_TED_COST`, `>= 1`, one source of truth for both engines), currently not a config key and no CLI flag in v1. Below budget, every corpus that completes today scores pair-for-pair identically in both legs (fail-fast guard, not a filter — zero golden churn). Judging a NULL canonical instead of skipping remains DEFERRED (owner row). QUADRATIC HONESTY (engine-007): the knob is config, so raising it does NOT unlock arbitrarily large verdicts — APTED pays quadratic time and memory per pair (the treedist grid materialises a whole-width row per substituted node), and the decoder independently refuses any pair with a member above `AptedDistance::MAX_NODES` = 3200 nodes (four times this default) with a counted pre-DP gate refusal BEFORE any DP allocation: `similarity()` returns 0.0, the same REFUSE grammar the engines already treat as a tree-lens refutation (no `jaccard` edge; containment/IR/ML fall-through unchanged). Bypassing the ceiling measured 52 s / 302 MB for a 3338/3344-node near-identical pair and 144 s / 842 MB at 5048/5054 nodes on the lane box — the finding's >120 s / fatal-memory shape. Up to 3200 you pay for exact verification; above it the shapes are structurally refused by design, never silently slowed. | — |
| `window_oversized`                     | boolean          | `true`           | Item 1.2 extraction posture. `true`: an oversized body (over `max_block_size` nodes) is never silently invisible — the extractor cuts maximal contiguous statement windows (each capped at `max_block_size`) that fingerprint and cluster like any block; the synthetic `window` kind is refused by AST-addressing surfaces (`--apply`, refactor patches), and what still stays invisible is counted in `summary.blocks_oversized` (a zero-window parent counts once; statements a salvaged body's packing silently gave up on count individually). This default-ON posture is an owner-ratified behavior change (exec order 2026-11-28), NOT a doc-prescribed default: corpora containing oversized declarations report differently than before item 1.2 (new window species mean new clusters); the info-doc's §8.4 default-off re-run rule predates the window mechanism (it priced the max_ted_size-only v1 cure). `false` = the historical posture: oversized blocks are dropped, only the counter prints. Corpora without oversized blocks report byte-identically either way; flipping the posture invalidates existing caches once (bound into the extraction and cluster cache keys). Root config only — per-directory `.phpdup.json` files carrying this key fail the load; no CLI flag (config-file-only stance, `max_ted_size` precedent). | — |
| `honor_gitignore`                    | boolean          | `false`          | Item 5.2 `.gitignore` leg. `true`: the scanner additionally honors `.gitignore` files (root + nested, git precedence: deepest file wins, last matching line wins, `!` negation, dir-only trailing `/`, anchored leading `/`; slash-free patterns match the basename at any depth). Exclude lists keep priority; no revival across channels. Verdicts count once per root in the scan-notes channel; the JSON summary shape is unchanged (no new key). Over-budget ignore files fail CLOSED for that file (single `*` exclusion + note); cache bounds fail OPEN once (+ note). The flag is bound into the extraction and cluster cache keys: flipping it invalidates existing stores once (clean misses, never stale serves). Root config only — per-directory `.phpdup.json` files carrying this key fail the load. CLI: `--honor-gitignore`. | — |
| `idiom_mining`                       | boolean          | `false`          | Item 3.1 idiom-census demand. `true`: preprocessing mines frequent concrete subtrees (6–40 nodes) off the SAME statement-list walker the fragment engine uses (one traversal, §5c), ingests them per file into the run's `SequenceIndex`, and the JSON report gains a conditional trailing `summary.idiom_census` block — corpus hash/site totals plus the top-50 maximal idiom rows (nested families suppressed; locations materialised only for hashes seen at ≥2 sites). PRECONDITION: `kinds` must explicitly include `fragment` (the capture is fragment-gated; the empty all-default roster excludes it) — an armed load without it fails at once, never a quiet zero census. The census feeds NOTHING into clustering: cluster output for a given roster is identical armed or unarmed, so frozen payloads are untouched. Armed runs disable extraction-cache reuse (warm files emit no mined rows; a partial census would lie) and the key is bound into the cache keys prophylactically (flipping invalidates warm stores once, no `PARSER_VERSION` bump). CLI: `--idiom-mining`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: one census per run, never one per subtree. | — |
| `symbols_forced`                       | boolean          | `false`          | Item 3.4 duplicate-symbol demand. `true`: the cluster stage builds a `SymbolIndex` over the final block index (master-side; no worker-wire change) and injects its forced pairs — same case-folded name across owners, twin class short names (the only route magic names take), same file basename across paths — ahead of the natural candidate stream. Forced pairs bypass the bag/df PREFILTERS but ride normal SCORING: an above-floor pair merges like any other (and gains a `symbol-pair-merged` note on its cluster); a below-floor pair never merges and reports as a `symbol-pair-shadow` finding with its measured similarities — the "same filename, different logic" (S1-46) / shadowed-canonical-helper (S1-58) / `RateLimitException` (B-12) families the payload-first pipeline structurally cannot see. Group site/block ceilings (12 sites / 32 blocks) drop over-cap groups whole (deterministic; the `toArray`×55 flood never forms). Evidence rides the existing `architectural_findings` cluster surface — zero new payload keys. Bound into the cluster cache key: flipping invalidates warm cluster stores once. Root config only (pairs span directories — `candidate_mass_filter`/`idiom_mining` class). CLI: `--symbols`. | — |
| `lsh_tier`                             | boolean          | `false`          | LSH candidate tier. `true`: after the n-gram inverted index (and the guard-injection lane), candidate generation additionally builds the MinHash band index (`LshIndex`) and the Bloom-filter candidate index (`BloomCandidateIndex`) over the same block set and merges their candidates into each block's stream behind the base merge. Tier pairs bypass the df/F3 doors (guard-injection precedent) but ride the same fragment suppression, canonical (lo,hi) key, shared exactly-once pair map and candidate budget in the same loop, and are judged by the regular scoring at their real similarity — evidence, never a forced edge. Deterministic by insertion order. `ExternalSort` stays unwired: the ruling covers the candidate tier only. Off (default): neither index is constructed, stream byte-identical. Bound into the cluster cache key: flipping invalidates warm cluster stores once (no PARSER_VERSION bump); NOT bound into the pair-score batch key — per-pair verdicts are tier-invariant. Root config only (the pair space is global — `symbols_forced` class). CLI: `--lsh-tier`. | — |
| `helper_adoption`                    | boolean          | `false`          | Item 3.2 helper re-implementation demand. `true`: after blocks exist, preprocessing re-queries the armed 3.1 census into a HelperAdoption ledger — every small named function/method (≤ 5 top-level statements) contributes its in-body maximal idiom patterns as wildcard lookups (fold keys abstract literals, renumber parameter slots), and each other occurrence of the same pattern is accounted as an inline re-implementing copy with per-file counts and canonical `file:line` samples (micro-fixture acceptance: `MicroFixtureEnv::isDev`/`baseUrl` ↔ the five `inline_*.php` copies, 5 each). PRECONDITION: `idiom_mining` must be `true` (adoption rides the mined census — §5c one-miner law, no second walker, no second lookup index); an armed load without it fails the Config invariant at once (exit 2). The knob crosses NO worker wire and persists NOTHING: mined rows and the `IndexStore` config key are byte-identical armed or not (deliberate departure from the idiom cache-binding; a proof test pins the invariance) — the ledger is rebuilt in-process each run. Display: reached today through the pipeline API (`SequenceIndex::helperAdoption()`); the JSON `summary` surface follows in a later reporting round (conditional-key precedent, no schema bump). Default-off keeps every historical run byte-identical. CLI: `--helper-adoption`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: one adoption ledger per run. | — |
| `history`                            | boolean          | `false`          | Item 4.2 git-history correlation. `true`: after clustering, every cross-file cluster is correlated against git — one `git blame --porcelain` per member file (one parse into line→(sha,time,msg), cached under `cache_dir/history/` keyed by repo@HEAD+file) plus ONE `git log -M --name-only --since` per repo give per-member last-changed dates, alone-in-window membership, `fix\|security\|bug` lone-commit matching, and same-commit co-change counts (rename-aware: `log -M` lists rename commits under the new path, blame `previous` headers supply the old names). A lone fix raises a WARNING finding (`history-lone-fix`), plain divergence a note; 4.1 drift findings get an explicit corroboration mention when both fire. The JSON summary grows the conditional trailing `summary.cluster_history` block ONLY while armed (demand-armed keys ride the current schema, no `SCHEMA_VERSION` change; the unarmed payload is byte-identical, goldens frozen). Correlation feeds NOTHING into clustering. Fails open on everything — no git binary, non-repo target, untracked files, corrupt history, 15s command timeout all answer `unmeasurable` with aggregate scan notes; never a fatal, never an exit-code change. CLI: `--history`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: history answers a whole report, never one per subtree. | — |
| `history_window_months`              | integer          | `12`             | Item 4.2: the "last N months" window for lone-change and activity claims (snapped to a UTC day boundary so the `git --since` argument and the `cache_dir/history/log` key are stable for the calendar day). Must be ≥ 1. Only consulted when `history: true`. Deliberately NO CLI flag — numeric report-tuning knob, `max_ted_size` precedent: `--history` arms, phpdup.json tunes. Root config only (same posture as `history`). | — |
| `call_sequence`                      | boolean          | `false`          | Item 3.5 call-sequence idioms. `true`: the SAME fragment-gated statement-list walker §5c licenses (§5c one-traversal law — no second pass) captures each body's ORDERED callee-name sequence (receiver-blind method names, `Class::method` statics, dynamic names dropped) and mines sliding windows of length 2–4 shared by ≥2 sites with differing literals/constant args abstracted into per-slot value tables — the doc's cURL-bootstrap archetype collapses to one protocol row whose arg-diff table carries `CURLOPT_SSL_VERIFYPEER => false ×2 / true ×1`. PRECONDITION: `idiom_mining` must be `true` (Config invariant, exit 2 — the miner rides the fragment-gated capture and the armed-census door, mirroring `helper_adoption` exactly). Mints worker rows, so (like `idiom_mining`, unlike `helper_adoption`) an armed run bypasses cache reuse AND the key binds into the extraction cache key (flip invalidates warm caches once; no `PARSER_VERSION` bump). The JSON summary grows the conditional trailing `summary.call_sequences` block ONLY while armed (demand-armed keys ride the current schema, no `SCHEMA_VERSION` change; unarmed payload byte-identical, goldens frozen): window/site counters + top-50 maximal rows (nested windows suppressed), canonical `file:line` samples, corpus-complete per-slot constant tables (≤8 values/slot). Feeds NOTHING into clustering or scoring — no `MatchTier` minted, sequence evidence stays a census ledger like idioms. With `helper_adoption` armed, adoption rows gain `callers` counts via a receiver-blind name join over this census (own-definition-span occurrences excluded; name-location overflow counted — honest worst direction). CLI: `--call-sequence`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: one call census per run. | — |
| `literal_census`                     | boolean          | `false`          | Item 3.3 repeated-literal census. `true`: preprocessing reads each file's RAW parsed tree (normalization erases literals downstream — the census reads raw, in-worker, same single walk) and counts five buckets: `string` ≥12 bytes (URLs, SQL, messages; heredoc/nowdoc included), `array` literals ≥3 entries hashed ORDER-INSENSITIVELY (status maps/allow-lists match across shuffles; spread items become value holes), `number` constants grouped by value + syntactic position (trivial 0/1/-1 and array-entry values skipped — the doc's "86400 on 112 lines" archetype surfaces at its call sites), `skeleton` interpolated strings grouped by literal skeleton with recognised SQL folded to verb+table (`SqlTableExtractor`; concat-built SQL NOT captured — disclosed follow-on), `const` class-constant declarations, enum cases and every const FETCH grouped by NAME alone (five `STATUS_MAP`s across five classes = one row with decl/enum_case/use role counters). Near-duplicate strings union into edit-distance families within length bands (drifting allow-lists read as one family); >400 distinct strings skips families honestly (`families_computed: false`). No precondition, no fragment roster — but it mints worker rows, so armed runs bypass the `IndexStore` and the key binds into the extraction cache key (flip invalidates once; no `PARSER_VERSION` bump). The JSON summary grows the conditional trailing `summary.literal_census` block ONLY while armed (demand-armed key, no `SCHEMA_VERSION` event; unarmed byte-identical, goldens frozen): per-bucket totals at every support level, top-50 rows needing ≥2 sites (numbers ≥2 files), roles and canonical samples, plus the family list. Feeds NOTHING into clustering — literals stay invisible to cluster membership; only the trailing block moves. CLI: `--literal-census`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: one literal census per run. | — |
| `corpus_rollups`                     | boolean          | `false`          | Item 2.2 corpus-awareness demand. `true`: the report stage runs `RollupAnalyzer` over the FULL ranked cluster set plus the retained blocks and scanned files and the JSON summary grows the conditional trailing `summary.rollups` block (`JsonSchemaSpec::rollupBlockShape()`: per-file comparable-line/declaration/expression/call-site/SQL-table tallies, both-direction twin file pairs, mirrored directory groups, declared-only pairs, each family with its `*_truncated` sibling counter). Report-stage recompute only: nothing persists, NO cache key binds the knob, warm cluster-cache reuse is harmless, and there is no armed construction precondition. False (default): the analyzer never runs, the key is ABSENT, and every payload stays byte-identical to the historical report (the `idiom_census` conditional-key carve-out: an opt-in key rides the current schema with no version event). CLI: `--corpus-rollups`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: one rollup census per run, never one per subtree. | — |
| `themes`                             | boolean          | `false`          | Item 6.4 finding themes. `true`: the report stage runs `ThemeAnalyzer` over the REPORTED findings — per-cluster signature = shared callee vocabulary (a span-scoped read of the `call_sequence` census name index when armed; degrades honestly to pattern tags alone otherwise, disclosed in `basis.call_census`) plus member directories — and seeds shared by ≥2 clusters greedily claim findings into themes (vocabulary seeds before directory seeds, coverage desc / seed asc with the FindingId tie-break, one theme per finding). The JSON summary grows the conditional trailing `summary.themes` block ONLY while armed (demand-armed key rides the current schema, no `SCHEMA_VERSION` event; unarmed payload byte-identical, goldens frozen): basis + corpus-complete totals (including the honest `themeless_clusters` residual) + presentation-capped theme rows with content-derived ids and truncation counters. Pure report-stage view: §5c one-walker law honored (no second mining pass — it reads the census the run already carries), nothing persists, NO cache key binds the knob, and clustering/scoring output is identical armed or unarmed. Semantic labels ("outbound HTTP" as a phrase) are item 8.2's LLM layer; until then a label is the seed plus its dominant directory. CLI: `--themes`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load: themes group the whole summary, never one subtree. | — |
| `max_hole_coverage`                    | number           | `1.0`            | `0..1`. Hole-coverage ceiling for extraction honesty: a cluster whose generalized template is MORE than this fraction hole is marked `re_expressed` in reports and gets its longest hole-free statement run surfaced as `hole_fragment`. Default `1.0` = rule never fires (byte-identical reports). CLI `--max-hole-coverage`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load (a cluster spans directories). | — |
| `cache_dir`                            | string           | `".phpdup-cache"`| Any path; created on first use.                                          | — |
| `parallelism`                          | string           | `"auto"`         | One of `auto`, `off`, `manual`.                                          | **documented-inert at root** — enum-validated and stored on `Config`, never read by any runtime decision: `workers` + pcntl availability own the pool and the serial fallback. See the root-layer note below. |
| `workers`                              | integer          | `0` (auto)       | `>= 0`.                                                                  | — |
| `incremental`                          | boolean          | `true`           | Per-file index-snapshot reuse.                                           | — |
| `lazy_ast`                             | boolean          | `true`           | Drop original ASTs after fingerprinting; reload via `BlockAstLoader`.    | — |
| `kinds`                                | list of strings  | all              | Each entry one of `function`, `method`, `closure`, `arrow`, `if`, `for`, `foreach`, `while`, `do`, `try`, `switch`, `match`, `script`, `fragment`, `class`, `html_script`, `text`. `script` (top-level folds), `fragment` (mined statement runs, item 2.1), `class` (member-skeleton declarations, item 2.3), `html_script` (inline `<script>` content windows of templates, item 7.2b — detection-only in v1, folds re-derived positionally by the loader) and `text` (non-PHP token-tier folds, item 7.1 — the fifth never-implicit kind; naming it also arms the scanner's second admission gate run-wide, so it must come from the ROOT config or `--kinds`, and a per-directory `.phpdup.json` that names it is refused) must be named explicitly — the implicit "all" is the twelve traversable kinds without them. | — |
| `sort`                                 | string           | `"impact:desc"`  | `KEY[:asc\|desc]`. Keys: `impact`, `score`, `members`, `block-size`, `lines`, `similarity`, `confidence`, `name`, `file`, `id`. Aliases: `size`/`count` → `members`. | — |
| `optional_blocks.enabled`              | boolean          | `true`           | Master switch for type-3 detection.                                      | — |
| `optional_blocks.containment`          | number           | `0.85`           | `0.0 ≤ x ≤ 1.0`. Containment-fallback threshold.                         | — |
| `optional_blocks.min_overlap`          | number           | `0.6`            | `0.0 ≤ x ≤ 1.0`. Size-ratio guard against trivially-small overlaps.      | — |
| `optional_blocks.max_per_cluster`      | integer          | `3`              | `>= 0`. Cap on optional segments before falling back to a whole-array hole. | — |
| `optional_blocks.min_segment_length`   | integer          | `1`              | `>= 1`. Minimum stmt-array gap length to promote.                        | **documented-inert at root** — validated (`>= 1`) and threaded through `Config` → the cluster-cache key → stage → worker → `AntiUnifier`, and never read there; flipping it only churns warm caches (identical verdicts). See the root-layer note below and ADR-0002. |
| `report.html`                          | string           | —                | Equivalent to `--html DIR`.                                              | — |
| `report.json`                          | string           | —                | Equivalent to `--json FILE`. The stdout-sink spelling (`"-"` or `"/dev/stdout"`, once-011) rides this key too. Never point it at the config file's own name (the one `phpdup init` writes): the report overwrites it silently. | — |
| `accepted`                               | list of strings  | `[]`             | Baseline decisions held in config: finding ids the team has accepted. Suppressed from the main report into the baseline appendix with source `config`, excluded from the `--baseline` gate's new-cluster count, and fail-open resurfaced when the finding's code drifts (see "Accepted findings and the appendix" under CI / Baseline). Precedence: registry > directive > this list. Root config only — per-directory `.phpdup.json` files carrying this key fail the load; no CLI flag (`baseline` sibling posture). | — |
| `drift_flags`                            | object           | —                | Item 4.1 `DriftAnalyzer` vocabulary: `predicates` (entries one of `guard-drift`, `sanitizer-divergence`, `copy-paste-literal`, `odd-one-out`) plus `sanitizers` and `auth` (lower-cased call names the arms classify) and `options` (security-relevant option CONSTANTS, verbatim spelling — the option-divergence arm claims only enumerated names); an optional `_description` note is admitted and stripped. A layer that names the block replaces it wholesale (CLI dict > config file > profile tier). Absent/empty = inert analyzer, byte-unchanged reports — arm via this key or `--profile generic\|auto`. Root config only — per-directory `.phpdup.json` files carrying this key fail the load; no CLI flag (`accepted` sibling posture — same suppression-hazard family). | — |

Unknown top-level keys and unknown nested keys under `optional_blocks`,
`report` or `drift_flags` are rejected with a clear error.

### What a per-directory `.phpdup.json` may carry — the admission truth table

Discovery walks every scan root (pruned by the exclude layers above) and
reads each `.phpdup.json` it meets. Admission is **total**
(php-dup-finder-once-077; counts re-derived when `db_symbols` moved
across): the loader admits 63 top-level keys in all and
**10 are honored per subtree while the other 53 are refused at load** —
there is no third
state of "admitted but inert". The third state used to be the file's own
lie: the eight clustering/gate stances (`similarity_threshold`,
`tree_threshold`, `min_cluster_impact`, `max_df`, `candidate_budget`,
`sort`, `fail_on_impact`, `max_clusters`) and the five
`optional_blocks.*` sub-knobs were read from subtree files, stored onto
the derived per-file config, and never consulted — their readers
(ClusterStage, ReportStage, the CI gates, AntiUnifier) receive the ROOT
config, so the subtree tuning was decoration. The root-only plumbing and
output keys vanished from subtree files in total silence. Both halves now
have loud, honest names.

**Honored per subtree** (the overlay's wins/append/reset mechanics are
stated once in the box above; every value rides the per-file worker
tooling key and the subtree's `IndexStore` cache key, so editing a
subtree file invalidates exactly that subtree's warm cache):

| Key                                    | Effect inside the subtree's files                                                                                                          |
|----------------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------|
| `exclude`, `exclude_reset`             | Scan-time pruning; patterns anchored **relative to the file's own directory**.                                                   |
| `min_block_size`, `max_block_size`     | Extraction size gates. Top-level `function`/`method`/`closure`/`arrow` blocks are min-exempt (engine-057), so the observable gate is on statement-kind blocks (`if`, `for`, `try`, …). |
| `normalization_mode`                   | `strict` / `default` / `aggressive` fold depth for that subtree's ASTs.                                                                     |
| `ngram_size`                           | Fingerprint bag width (2–10).                                                                                                               |
| `kinds`                                | Which block kinds are extracted.                                                                                                            |
| `db_aware`                             | Run the `DbOpCanonicalizer` semantic pre-pass for that subtree.                                                                              |
| `trinity_collapse`                     | Fold canonical CRUD trinity sequences into `__DB_UPSERT__` synthetics for that subtree.                                                      |
| `low_memory`                           | Compact int-keyed bags + node-pool interning for that subtree.                                                                               |

**Every accepted layer speaks.** Discovery is not silent: each layer that
passes this door records one `per-directory config active: <file> steers its
subtree (admitted keys: …)` scan note naming the file and the keys it was
admitted to steer (sh-06 — see *Scan signals* above for the channel and the
all-skipped escalation). The whole class is opted out of by the CLI-only
`--no-per-dir-configs` flag: discovery never walks, the notes collapse to one
opt-out line, and no subtree file can steer anything. That lone line is an
announcement, not skip-evidence — a zero-file scan under the flag keeps the
clean exit `0` posture, while an ACCEPTED layer's note remains evidence that
arms the all-skipped refusal (sh-06 fix round 1, M1). The flag has no
config-file key by design — a root or subtree `phpdup.json` naming
`no_per_dir_configs` fails the load as an unknown key.

**Refused at load** — a subtree file carrying any of these fails the run
with `"<key> is not a per-directory key (root phpdup.json only): <file>"`
(exit 2, naming key and file). Refusal has two code-side sources: the
explicit `ConfigLoader::REFUSED_PER_DIRECTORY` roster (`db_symbols` joined
the array at the admission unification), and the keys with dedicated
era-arm refusals that fire above the roster check — `fingerprint_id_mode`,
`scope`, `score_mode`, `max_ted_size`, `max_hole_coverage`,
`ml_pair_allow_private`, `baseline`, `baseline_out`, `diff_base`,
`debug_log`. Both sources are legitimate ROOT keys — what refuses them is
exactly this per-directory position, never the root layer. The four
families below enumerate the whole roster:

| Family | Keys | Why root-only |
|--------|------|---------------|
| Fingerprint / pair / report stance | `fingerprint_id_mode`, `scope`, `score_mode`, `max_ted_size`, `window_oversized`, `honor_gitignore`, `idiom_mining`, `symbols_forced`, `lsh_tier`, `db_symbols`, `helper_adoption`, `history`, `history_window_months`, `call_sequence`, `literal_census`, `scope_labels`, `max_hole_coverage`, `ted_weights`, `scorer`, `ir_threshold`, `candidate_mass_filter`, `corpus_rollups`, `drift_flags`, `themes` | Pairs and clusters span directories; the stance is chosen once per run (a per-directory value would be ambiguous even if it were read). `db_symbols` joined at the same unification (php-dup-finder-once-141): a subtree pack re-classifies a generic op name and flips `DbOpRegistry::requiresReceiverEvidence()` for that directory only, so identical blocks canonicalize by location and the ONE whole-run clustering pass is steered invisibly. |
| Write / ref / code / sidecar | `report`, `apply`, `apply_dir`, `normalization`, `baseline`, `baseline_out`, `accepted`, `diff_base`, `debug_log`, `ml_pair_allow_private`, `ml_pair_url`, `ml_pair_threshold`, `llm_url`, `llm_model`, `llm_max_findings`, `llm_allow_private` | They name files the run reads or WRITES, argv for git, plugin class loaders, or a network sidecar — the inert-key family posture: no scanned subtree may choose them (a planted `ml_pair_url` must fail loudly; the old silent inertness was the once-076 exploit's vehicle). The same lesson now speaks on the `serve` wire: `POST /jobs` and the worker RUN frame refuse the whole inert-key family — every `KNOWN_KEYS` member except `paths` (`Application::REFUSED_PAYLOAD_KEYS`; roster contract and the disclosed `POST /analyze` deferral in `docs/PLUGINS.md`). |
| Run plumbing | `paths`, `cache_dir`, `parallelism`, `workers`, `incremental`, `lazy_ast` | One cache root and one worker pool per run; `paths` is fixed before discovery walks the trees; `lazy_ast` mints the reload machinery from the ROOT flag only, so a subtree `true` would unload ASTs the run could never reload. |
| Whole-run clustering / gate stances (shed with the total-admission fix) | `similarity_threshold`, `tree_threshold`, `min_cluster_impact`, `max_df`, `candidate_budget`, `sort`, `fail_on_impact`, `max_clusters`, `optional_blocks` | Every reader receives the root config — admission without observability was the dishonesty; refusal replaces it. |

Two related truths ride the root layer only. The first is the box's own
rule, not restated here: the root tier's `paths`-outrank (with its loud
load note) lives exclusively in [Configuration precedence](#configuration-precedence).
And `parallelism` / `optional_blocks.min_segment_length`
remain documented-inert at the ROOT layer (once-078 wire-or-retire
families) — inert-at-root is a wiring question for the owner ruling;
inert-BUT-ADMITTED per-directory is the lie this table forbids. The **Disposition** column of the Field reference above renders the same posture per row; this paragraph stays that doctrine's single home.

**What a profile document may carry** (once-S54): a profile JSON (bundled
or user-supplied under `profiles/`) is a config FRAGMENT document, and the
door admits it with the two classes above already at home in the config
grammar — carried, or known-but-droppable, or refused. Carried means the
roster quoted in [Configuration precedence](#configuration-precedence)
above: the nine flat tuning keys plus `kinds`, `db_symbols`, `drift_flags`,
`exclude` (the append-only profileExclude lane) and the silently shed
metadata slot `_description`. Known-but-droppable means a real
`ConfigLoader::KNOWN_KEYS`
member with no profile-tier leg; it warns once per key (naming the key and
the profile file) and the run continues. Refused means everything else —
every typo'd or invented key — and the refusal names the offending key and
the exact profile file, on both doors, at exit 2. The bundled corpus
(35/35 profiles) passes the door with zero refusals and zero warnings: the
strictness only ever bites custom and user profiles, which is where the
silent drop used to hide settings nobody ran. One deliberate asymmetry:
`_description` is document METADATA, not a setting — profile and root
config documents shed it silently (every bundled profile carries it, and
its load already notes what the document tunes), while per-directory
documents REFUSE it (they admit `ConfigLoader::KNOWN_KEYS` and the reset
flag only — a subtree doc is not the place for human prose). The silence
is pinned, not implied, by `tests/Unit/Cli/ProfileShapeAdmissionParityTest.php`.


### Placement advice (`clusters[].placement`)

Every cluster carries a `placement` object answering WHERE an extraction
belongs. The DEFAULT (conservative) mode emits exactly `{shape,
rationale, same_host, lca_namespace, host_packages}` — shapes `move`
(zero holes, verbatim relocation), `data_table` (all-literal holes: "the
pair differs by data, not control flow"), `expression_function` (any
subtree hole), `defaulted_function` (any optional_block),
`parameterized_function` (identifier/name slots). `host_packages` is a
sorted require ∪ require-dev intersection computed only when members
span ≥2 scan roots with readable composer manifests; null means the
topology could not be answered (the reason is folded into `rationale`).

Full 5.3 depth arms itself from the item 3.2 adoption ledger — the two
root-only knobs (`"idiom_mining": true, "helper_adoption":
true` in the file, or `--idiom-mining --helper-adoption`; `helper_adoption`
still requires `idiom_mining`, and the arm adds NO new payload key).
When the ledger is armed, `placement` also:

- names an existing canonical target when the ledger accounts for every
  member (each member carries a recorded inline copy of one helper's
  mined pattern, or IS that helper): the conditional `canonical` key
  `{label, file, line, inline_copies, is_member}` — call the named
  helper instead of extracting a new one; `is_member: true` means the
  cluster already contains the canonical implementation ("keep it,
  replace the clones with calls to it").
- lifts the shape vocabulary to the doc's first-class member forms:
  `trait` when all members share one namespaced class (the lift keeps
  every call site), `base_class` when sibling classes repeat one
  same-named method under a shared namespace root (pull-up). `move` and
  `data_table` keep precedence — all-literal holes stay table-driven.
- falls back honestly: the conditional `lca_directory` key gives the
  lowest common directory of the member files when the namespaces share
  no root, and a cross-package cluster whose host-package intersection
  computes EMPTY gets the 'create a shared package' guidance in
  `rationale` (the empty list itself already said so).

The conditional keys ride the current schema without a version event
(armed-surface-only emit, per the program's conditional-key posture);
unarmed payloads keep their byte-frozen five-key placement shape.
