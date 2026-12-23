# phpdup — agent guide

AST-based PHP duplicate-logic detector. Parses PHP, normalizes ASTs, finds parameterizable clones, and proposes refactor signatures. Entry: `bin/phpdup` → `src/Cli/Command.php` (Symfony Console).

## Stack

- PHP 8.3 floor — no standalone `:null` return type.
- `nikic/php-parser` `^5.0`, `symfony/console` `^6.4||^7.0`, `sebastian/diff` `^5.1||^6.0`.
- SugarCraft TUI: `sugarcraft/candy-*` + `sugarcraft/sugar-*` (dev-master, vcs repos block in `composer.json`).
- QA: PHPUnit `^10.5` · Psalm `6.20.9` · PHPStan `^2.1`.
- `composer.lock` is **tracked** (since once-S127, owner ruling #7b) — regenerate it whenever `composer.json` changes (`composer update`); CI's `composer validate --check-lock` leg fails a stale lock.

## Commands

```bash
composer install --no-interaction
```

```bash
vendor/bin/phpunit                                # all suites
vendor/bin/phpunit --testsuite Unit               # tests/Unit
vendor/bin/phpunit --testsuite Integration        # tests/Integration
vendor/bin/phpunit --testsuite Golden             # tests/Golden
vendor/bin/phpunit --testsuite Fuzz               # tests/Fuzz
UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --testsuite Golden  # refresh tests/Golden/*.json
vendor/bin/phpstan analyse                        # phpstan.neon, level 6, src/ only
vendor/bin/psalm                                  # psalm.xml, errorLevel 6, src/ only
```

```bash
bin/phpdup analyze src --html report --json out.json
bin/phpdup analyze --config phpdup.json --validate-config   # exit 0=ok, 2=invalid
bin/phpdup completion bash > ~/.local/share/bash-completion/completions/phpdup
php -d phar.readonly=0 build-phar.php                       # build phpdup.phar (self-contained builder; box.json was dropped at f05426c)
```

## Architecture

5-stage cooperative pipeline (`src/Pipeline/Pipeline.php`). Stages yield `Stage` between pumps so `src/Tui/PhpdupModel.php` repaints live; `src/Cli/Command.php::execute()` drives them via `iter()`.

**Entry**: `bin/phpdup` → `src/Cli/Command.php` → `src/Cli/ConfigLoader.php` → `Pipeline::iter()` → stages. Sibling commands: `src/Cli/ServeCommand.php` (`phpdup serve`, see `docs/SERVER.md`), `src/Cli/InitCommand.php` (`phpdup init` — starter `phpdup.json` baked from the detected or `--profile`-selected profile; `--force` overwrites without prompting), `src/Cli/AuditCommand.php` (`phpdup audit --audit=FILE`, item 8.2 — runs the pipeline, batches evidence packs to an LLM and writes the `phpdup-audit` JSON document; `--dry-run-packs` inventories with zero LLM calls; registered in `bin/phpdup` AND the phar stub — once-S10), `src/Cli/CompletionCommand.php`, `src/Cli/UpdateCommand.php`. The verb-vs-path launch refusal is single-sourced as `Command::applyLaunchGuard()` (once-S10: launcher and phar stub share the one gate, so a verb registered in one cannot silently collide in the other).

**CLI plumbing** (`src/Cli/`): `Config.php` is the immutable value object (`Config::defaults()`, `mergeExclude()`, `withOverrides()`); `OverrideResolver.php` owns the one precedence rule overrides → data → base for flat scalar keys; `ProfileRegistry.php` loads bundled `profiles/*.json` (a custom `$rootDir` admits project-owned packs); `AutoTuner.php` probes corpus shape and answers with a `Suggestion.php` verdict (picked bucket + Config-shaped overrides — the `--auto-tune` brain); `Pager.php` wraps an `OutputInterface` and pipes the captured output through `$PAGER`; `SignalHandler.php` scopes the SIGINT (Ctrl+C) disposition contract for cooperative runs — `install()` arms a per-scope disposition and hands back a restorer.

**Stages** (`src/Pipeline/Stages/`): `ScanningStage.php` → `PreprocessStage.php` → `ClusterStage.php` → `RefactorStage.php` → `ReportStage.php`. All implement `src/Pipeline/StageInterface.php`; cooperative ones implement `src/Pipeline/CooperativeStageInterface.php`. Mutable state: `src/Pipeline/PipelineState.php`. Enum: `src/Pipeline/Stage.php`. Progress: `src/Pipeline/ProgressListener.php` + `NullProgressListener.php`. Debug sink: `src/Pipeline/DebugLogger.php` (wired via `PipelineState::setDebugLogger()`, gated by `--debug-log`).

**Scan**: `src/Scanning/FileScanner.php` honors `Config::$exclude` globs (segment-safe `FileScanner::globToRegex()`; unreadable trees are skipped and recorded in `FileScanner::skipNotes()`); deep `**/vendor/**`-style defaults in `Config::defaults()` (`src/Cli/Config.php`). Exclude lists append-merge across defaults → profile → config file → CLI dict → per-directory layers (`Config::mergeExclude()`); `"exclude_reset": true` is the opt-out. Per-directory `.phpdup.json` candidates pass the symlink-containment gate `FileScanner::symlinkEscapeReason` (shell-S31: any `is_link()` candidate — in-tree or escaping the scan root — is refused BEFORE decode; skips ride `skipNotes()`).

**Preprocess**: `src/Parsing/AstParser.php` + `src/Parsing/AstCache.php` + `src/Parsing/TokenCache.php` → `src/Extraction/BlockExtractor.php` (kinds in `BlockExtractor::ALL_KINDS`) → `src/Normalization/Normalizer.php` (modes: `strict`/`default`/`aggressive`) → `src/Fingerprint/SubtreeHasher.php` + `src/Fingerprint/NgramFingerprint.php`. ORM/DB pre-passes: `src/Normalization/DbOpCanonicalizer.php` + `src/Normalization/DbOpRegistry.php` (gated by `--db-aware`); `src/Normalization/TrinityCollapser.php` (gated by `--trinity-collapse`). Per-file results cached in `src/Persistence/IndexStore.php` keyed by `sha1_file()` + parser version + config-key. Plugin extensions: `src/Normalization/NormalizationPlugin.php` + `src/Normalization/PluginRegistry.php`.

**Token tier** (`src/Text/`, item 7.1): the native lexical tier for NON-PHP files — kind `text` is the fifth never-implicit entry of `BlockExtractor::ALL_KINDS` (joining `script`/`fragment`/`class`/`html_script`) and the only one that widens the SCANNER. `Config::tokenTierArmed()` is true exactly when the ROOT kind roster explicitly names `text` (`--kinds text` or root `phpdup.json` `"kinds"`); the empty roster means "all DEFAULT kinds" and deliberately does NOT arm the token tier — default runs, and every frozen golden, stay byte-identical to the pre-7.1 posture. When armed, `ScanningStage` opens `FileScanner`'s second admission gate with `LangProfiles::extensions()` (the shipped language table: js/mjs/cjs/jsx/ts/tsx/json/tpl/twig/yaml/yml/sh/bash/zsh/css/scss/html); unarmed it passes `[]` and the walk is the historical one, byte for byte. `PreprocessStage` then partitions the scan before the cache check and the workers (neither may ever see non-PHP bytes — a PHP parse of a `.js` would mint a bogus parse error), admits each text file under the stat-capped ceiling `PreprocessStage::MAX_TEXT_FILE_BYTES`, and harvests the kind-`text` blocks through the `TextRunHarvester` venue: shared k-token windows extended to maximal runs, each block carrying the blanked token fold as its raw-text evidence. The kind is minted by that harvester ONLY — neither `BlockExtractor::classifyKind()` nor `extract()` ever sees these files. The `--max-df` knob binds the tier's seeding screen through `TextRunHarvester::effectiveDfCap` (roster-S56; the shipped `0.01` is a sentinel keeping the `MAX_DF` 64-file ceiling byte-identically). The token tier is a ROOT-config decision: a per-directory `.phpdup.json` naming `kinds: text` is refused at load time by `ConfigLoader` (the scanner gate precedes every subtree, so no layer can arm — or poison — it). The full window/seeding/secret-disclosure law lives in `docs/CLI.md`'s `text` kind entry and README's "Text-kind disclosure posture" (roster-S64: disclosure, not redaction).

**Census idiom substrate** (`src/Census/`, Phase 3 items 3.1/3.2/3.3/3.5): three miner→census pairs plus one derived consumer (§5c/§5d cite the rulings of `docs/old/improve_logic_info.md`). The miners — `SubtreeMiner` (3.1 part 1, per-file idiom-subtree digests), `LiteralMiner` (3.3, five raw-literal buckets read off the RAW parsed tree — every other normalization leg deliberately erases literals, and repeated literals are precisely what those legs hide), `CallSequenceMiner` (3.5 part 1, per-function ordered callee-name lists with constant-argument witnesses) — obey the §5c ONE-walker law: no parsing, no file reads; they consume the statement lists the `BlockExtractor`'s single traversal already collected inside `PreprocessWorker` and ship one scalar-JSON `mined` row per file (flavor `idiom`/`calls`/`literal`) over the existing wire — enabling any flavor never adds a corpus pass and never changes the payload shape. The censuses — `SubtreeCensus`, `LiteralCensus`, `CallSequenceCensus` — are master-side singletons HOSTED BY the run's `SequenceIndex` (`armIdioms()`/`armCalls()`/`armLiterals()` before the first `record*()` row; a payload arriving while unarmed raises a `LogicException` — a wiring breach that stays loud), folded in by `PreprocessStage::ingestMinedRow()`, with corrupt rows contained by the roster-S23 malformed-mined-row arm (skip + counted scan-note; determinism breaches are never swallowed). All three share ONE memory law (the 80GB posture): support counters exist for every distinct key; location samples materialise only at a key's second site, capped, kept in the canonical ascending `LocationOrder` spelling (roster-S15: file, then the line NUMERICALLY) with the HIGHEST key evicted on overflow — survivors are invariant under ingest order, so permuted or forked ingest renders byte-identical tables. Two shared semantics classes single-source the substrate: `SubtreeFold` is the dedicated BOTTOM-UP FOLD of §5d — subtree-local `__V` renumbering (NOT the Normalizer's block-scoped state machine) minting the EXACT/ABSTRACT dual keys the idiom census ingests — and `NestedFamilySuppression` is THE §5c containment rule, implemented once and shared by items 3.1, 3.5, 6.3 and 7.2c: a key sitting (via observed embedding edges) under a listed parent of equal-or-greater support is dropped, and `maximalRows()` applies the rule so a genuine idiom reused inside larger noise still reports. On top, `HelperAdoption` (item 3.2) derives helper-vs-inline-copy adoption purely by RE-QUERYING the 3.1 census through `SequenceIndex` spans (zero new walkers, zero wire change), its caller leg riding the 3.5 census when — and only when — `call_sequence` is armed. The row value objects `IdiomRow`/`LiteralEntryRow`/`CallProtocolRow` carry each pair's answer shape, and `SequenceIndex` hard-depends on the census constants (the arm signatures default `sampleCap` to each census's `DEFAULT_SAMPLE_CAP`).

**Cluster**: `src/Clustering/Clusterer.php` runs phases via `src/Index/BlockIndex.php` + `src/Index/NgramInvertedIndex.php` — (1) hash buckets for exact, (2) Jaccard (`src/Similarity/JaccardSimilarity.php`) + APTED (`src/Similarity/AptedDistance.php`, facade in `src/Similarity/TreeEditDistance.php` with `src/Similarity/EditCostModel.php`) for near-dups, (3) Containment (`src/Similarity/ContainmentSimilarity.php`) for type-3, (4) IR-tier fallback when `--scorer=ir` (`src/Ir/IrLifter.php`, `src/Ir/IrPrinter.php`), (5) behavioural Tier-4 lens when `--scorer=behavioural` (`src/Similarity/BehaviouralSimilarity.php` — once-S162: a pair the structural lenses (and the IR tier, when armed) reject is scored over the canonical ASTs on dataflow variable/call/return overlap, DB-op tags, a side-effect flag and a CFG shape band; edges at or above the tier threshold carry the behavioural weight), (6) ML pair sidecar when `--ml-pair-url` set (`src/Ml/MlPairClient.php`, `src/Ml/PairFeatures.php`; the serial lane buffers fall-through candidates into chunk-sized `scoreBatch()` flushes via the `src/Ml/BatchPairScorer.php` capability interface — engine-S05; a scorer without the capability keeps per-pair `score()` as the first-class degradation lane). An optional LSH candidate door (`--lsh-tier`, off by default) builds the MinHash band index (`src/Index/LshIndex.php`) and the Bloom-filter index (`src/Index/BloomCandidateIndex.php`) after the n-gram inverted index (and the R-4 guard lane) and merges their candidate lists into the pair stream — a second door for pairs the df/F3 screens never admit; every merged pair still rides fragment suppression, the shared exactly-once map, the candidate budget and the normal scoring pass (evidence, never a forced edge; unarmed the candidate stream is byte-identical). Cluster cache: `src/Persistence/ClusterCache.php`. Candidate generation is capped by `--candidate-budget` (default `Clusterer::MAX_CANDIDATE_PAIRS`, `0` = unlimited); overflow throws `src/Clustering/CandidateBudgetException.php` (rendered by `Command::execute()` as a `phpdup:` error line, exit 1). APTED spend is aggregate-budgeted by `max_ted_cost` on BOTH legs (once-S39): `src/Parallel/PairScoreWorker.php` charges `size(a)×size(b)` per paid verdict before payment, and every breach halts through the shared `Clusterer::aggregateBudgetHalt()` text authority. Union-find → greedy medoid-ball split (`Clusterer::splitComponent()`, sets `Cluster::$medoidId`; ids are minted via `Reporting\FindingId::forMembers()` (`src/Reporting/FindingId.php`, scan roots from `Config::$paths`) — the single id authority since the item-4.4 unification) → `src/Clustering/Cluster.php`.

**Caches & deserialization** (`src/Persistence/`): the disk stores are `IndexStore.php` (per-file preprocess results), `ClusterCache.php` (cluster verdicts), the parsing-tier `src/Parsing/AstCache.php`/`src/Parsing/TokenCache.php` and the git-tier `src/Git/HistoryCache.php`; those five stores plus the `CacheGc.php` sweeper make six `EnforcesPrivateCacheDir.php` guard consumers in all (once-S34). Every `unserialize()` of disk-cache or worker-wire bytes passes `SerializedClassAllowList.php` — explicit `allowed_classes` rosters plus the one shared blocked-class screen — with the shell-S12 class-header byte gate running AHEAD of the full-graph poison walk on both cache loads (the gate only flags; the walk keeps owning every verdict, refusal grammar byte-identical).

**Git history tier** (`src/Git/`, item 4.2): the opt-in `--history` correlate arm answers "one twin was fixed in March, the other was last touched two years ago" for every cross-file clone cluster. `ClusterHistoryAnalyzer` runs one `git blame --porcelain` per member file plus ONE `git log -M --name-only --since` per repo, classifies each member's last-change/co-change shape over the `history_window_months` window, and raises the `history-lone-fix` WARNING findings. `BlameIndex` parses the porcelain stream into compact RUNS (roster-S38: maximal stretch ranges, not per-line maps); `HistoryCache` is the on-disk blame/log sidecar with content-hash-bound entries (roster-S35: every failure mode degrades to a cache miss — an optimisation, never a source of truth); `GitCli` is THE single git-exec venue in the codebase (once-S16: argv goes straight to `proc_open` — no shell quoting layer — with a scrubbed env, a closed-pipe stdin and a deadline, `ScanningStage`, `FileScanner` and `BaselineStore` all route through it). The verdict ships as the pure `ClusterHistory` value object carried by the `Report`, so reporters never re-run git; purely report-side — clustering bytes never move and the conditional `summary.cluster_history` JSON key arms only on history runs (schema 1.8, no bump).

**Refactor** (`src/Refactor/`): `AntiUnifier.php` does LCS over per-stmt structural hashes → typed `Hole.php`s; `ParameterSynthesizer.php` infers types/names; `SignatureBuilder.php` emits `function name(...): mixed`; `PatternRecognizer.php` tags (`config-driven`, `sql-builder`, `crud-handler`, `validation-chain`, `strategy`, `state-machine`, `optional-segments`, `controller-action`, `migration`, …); `PlacementAdvisor.php` proposes WHERE the extraction lands (item 5.3 — placement from the members' shared namespace/class/directory shape); `ApplyExtractor.php` (F1b `--apply`) extracts the refactored function and rewrites member call sites via `Cluster::$holePaths` (populated by `AntiUnifier`), with the member reprint riding each file's own dominant EOL (`printerForEol`, once-S75 — only structural breaks move, heredoc/comment interiors re-emit their parsed bytes). Lazy AST reload via `src/Extraction/BlockAstLoader.php`.

**Report** (`src/Reporting/`): fifteen reporters, one per format — `CliReporter.php`, `JsonReporter.php` (+ `JsonSchemaSpec.php`), `HtmlReporter.php`, `SarifReporter.php`, `GitLabSastReporter.php`, `CheckstyleReporter.php`, `CsvReporter.php`, `PrometheusReporter.php`, `TimeseriesReporter.php`, `DiffReporter.php`, `GraphvizReporter.php`, `PlantumlReporter.php`, `RefactorPatchReporter.php`, `RefactorTestReporter.php`, and the markdown digest `AuditMdReporter.php` (`--audit-md`, item 6.1 — whole-analysis human/agent-readable report: scope, top-N table, mirrored dirs, skeleton families, fragments, drift, adoption, evidence). Shared venue plumbing: `WritesReportFile.php` is the fail-loud file-output venue every path-writing reporter uses (three `file_put_contents` sites, each guarded; leaf-symlink and realpath-divergence refusals) raising `ReportWriteException.php` — a refused/truncated write never rides on as silent success; `SourceTextStore.php` is the one per-run source reader behind the HTML/Diff/JSON-evidence surfaces (output-S11 store seam); `Slug.php` projects cluster ids to filename-safe artifact names (output-063 single definition); `Severity.php` is the single severity-label authority every reporter must route through; `ScanWindow.php` carries the scan's wall-clock window on the payload so timestamp-emitting reporters never read the clock at `build()`. Ordering: `Ranker.php` + `SafetyScorer.php` + `ClusterSort.php`. Payload type: `Report.php`. Post-analysis set (armed in the analyzers array in `ReportStage::run()`/`iter()`'s shared body): `CoherenceAnalyzer.php` (outlier members) + `src/Architecture/Analyzers/` — `SolidAnalyzer.php`, `DesignPatternAnalyzer.php`, `AntiPatternAnalyzer.php`, `DriftAnalyzer.php`, `SymbolDuplicationAnalyzer.php` — over `src/Architecture/Finding.php` — `DriftAnalyzer` consumes the config-carried `drift_flags` vocabulary and `SymbolDuplicationAnalyzer` mounts only when `--symbols` arms the run (inert-mount posture: an un-armed run arms nothing — the symbol analyzer is never constructed, the drift analyzer carries an empty vocabulary — goldens byte-hold); `DeclaredTwinAnalyzer.php` (item 4.3 — doc-comment twin claims vs. reality); `SubsumptionFolder.php` (item 6.3 — fold a cluster whose members all sit inside another's pairing; maximal clones reported); `ClusterScope.php` + `VendoredSection.php` (items 5.1/5.2 — repo-label scope arithmetic over `src/Scanning/RepoLabels` stamps, and the `--scope` vendored-duplicates demotion section); `RollupAnalyzer.php` (item 2.2 — corpus rollups: comparability, file mirrors, directory pairs); `ThemeAnalyzer.php` (item 6.4 — findings grouped into themes from shared callee vocabulary). Baseline workflow (F2 CI gate / item 4.4): `BaselineStore.php` records content-hash fingerprints for new-duplication comparison; `BaselineFilter.php` splits ranked clusters into MAIN vs the baseline APPENDIX; `BaselineDisposition.php` carries the per-finding-id disposition records (accepted / suppressed-with-ack) in the `--baseline` registry. Evidence packs (item 8.1): `EvidencePackBuilder.php` bundles per-finding review evidence (member excerpts, generalized template, per-member diff, drift flags, history, adoption counts, scope) — size-capped via `src/Util/TextTruncator.php` and location-decoded via `src/Util/Location.php` (the output-023 venue DRY: the reporters'/advisor's private byte-forks are grep-GONE); consumed by `--evidence-packs` and by `AuditCommand`.

**Shared text venues** (`src/Util/`): `TextTruncator.php` (`cap()` / `capWithMarker()` — UTF-8-complete line/byte capping for embedded source: the JsonReporter, EvidencePackBuilder and AuditMdReporter venues keep their suffix policies explicit at their own call sites) and `Location.php` (`parse()` — decodes the canonical `file:line` census locations; PlacementAdvisor + EvidencePackBuilder). Also single-sourced here: `CountPhrase.php` (headline count grammar — "1 file", never "1 files") and `ControlText.php` (the shared control-byte boundary for embedding scanned names into line/quoted output).

**Parallelism** (`src/Parallel/`): `WorkerPool.php` uses `pcntl_fork` + `stream_select`-multiplexed socketpairs; `runStreaming()` yields per-record; frame decode admits payloads through the same `SerializedClassAllowList` envelope gate as the disk caches (shell-S11/S12 posture). Workers: `PreprocessWorker.php`, `PairScoreWorker.php`, `RefactorWorker.php`. Falls back to serial when `pcntl_*` unavailable or items < `WorkerPool::MIN_PARALLEL_ITEMS` (8).

**TUI / Watch / Server** (`src/Tui/`, `src/Watch/`, `src/Server/`): `TuiRunner.php` wraps `SugarCraft\Core\Program`; `PhpdupModel.php` implements `Model` + `ProgressListener` and pumps the pipeline generator on `src/Tui/Msg/StagePumpedMsg.php`. View state: `src/Tui/ViewState.php`. `WatchRunner.php` drives re-analysis via `React\EventLoop` poll; `FileWatcher.php` (+ `FileChangeType.php`) is the change-reader — directories moved INTO the tree are adopted via the IN_MOVED_TO gate with a bounded subtree walk (shell-S11). `phpdup serve` is backed by `src/Server/Application.php` (the response choke point: route table + security headers on every shape) + `src/Server/JobQueue.php` + `src/Server/AnalysisWorker.php` (forked job leg; its RUN socket rides the serve tier's two-bound deadline posture, shell-S04) + `src/Server/ReportIndex.php` (report listings) + `src/Server/ToolServer.php` (the MCP tool surface).

**Validation / Testing aids**: `src/Validation/MutationTester.php` probes whether each cluster member looks behaviorally substitutable for the proposed abstraction (best-effort; consumed by `EvidencePackBuilder.php` and the `src/Semantic/DataflowSummarizer.php` leg). `src/Testing/`: `FuzzCorpusGenerator.php` mints synthetic corpora with planted clone families; `BenchmarkScoreCalculator.php` computes precision/recall against the family ground-truth manifest; `BenchmarkResultsRenderer.php` renders bench markdown (pure arrays — unit-testable without the bench pipeline). Consumers: `tests/Fuzz/DetectionRateTest.php`, `tests/Unit/Build/PharArtifactSmokeTest.php`, and the `bench/` harness (`run.php`, `score.php`, `comparative.php`, `text-tier-acceptance.php`).

## Conventions

- **PHP 8.3 floor** (`composer.json`: `"php": "^8.3"`) — the two concrete clauses still honored: no standalone `:null` return type, and untyped `enterNode`/`leaveNode` overrides (`src/Extraction/BlockExtractor.php`); `#[\Override]` is sanctioned for implementations of interface/parent methods (in use across `src/`).
- **PHP-Parser 5 quirks** — `Node\Stmt\Throw_` does NOT exist; use `Node\Stmt\Expression` with `->expr` as `Node\Expr\Throw_`. `Node\VarLikeIdentifier` extends `Node\Identifier` — check the subclass FIRST.
- **Strict types everywhere** — `declare(strict_types=1);` first line. Final classes by default.
- **Constructor promotion + readonly** — see `src/Cli/Config.php`, `src/Reporting/CliReporter.php`. Range-validate in the constructor body and throw `\InvalidArgumentException`.
- **Enums** — `src/Pipeline/Stage.php` is canonical: cases + `label()` + `index()` + `ordered()`.
- **Static analysis** — zero baseline — fix, don't suppress: no baseline file exists and neither config admits one; new errors must be **fixed**. Both tools scoped to `src/` only via `psalm.xml` / `phpstan.neon`; do NOT widen to `tests/Fixtures/` (intentionally malformed).
- **SugarCraft styling** — gate `Style::new()->foreground(...)` behind `$output->isDecorated()` (`Theme::plain()` doesn't neutralize raw `Style`; see `CliReporter::renderTags`).
- **Per-directory overrides** — `.phpdup.json` discovered via `ConfigLoader::discoverPerDirectoryOverrides()`; merged longest-prefix-wins, except `exclude`, which appends down the chain (`"exclude_reset": true` opts out). Keys admitted by `ConfigLoader::shapeOverrides()` must be consumed in `Config::withOverrides()` — enforced by `tests/Unit/Cli/PerDirOverrideBeltTest.php`.
- **PSR-4** — `Phpdup\` → `src/`, `Phpdup\Tests\` → `tests/` (`composer.json` `autoload` / `autoload-dev`).
- **Mutable Block fields** — `Block`'s full public-mutable surface (`src/Extraction/Block.php`): constructor-promoted `$file/$range/$kind/$namespace/$class/$name` plus declared publics `$id/$canonical/$structuralHash/$size/$ngramBag/$irBag/$ast/$repo/$scope/$package/$fragmentKey/$fragmentPrev/$fragmentNext/$fragmentPos/$fragmentSize/$fragmentWhole/$fragmentLineage/$shapeMembers/$shapeMethods/$vendored` — public-mutable by design (the pipeline enriches blocks in place; tests overwrite them post-construction); do NOT mark `readonly`.
- **Schema bumps** — any `JsonReporter::build()` cluster- or `summary`-shape change (`JsonSchemaSpec::summaryShape()`) requires bumping `JsonSchemaSpec::SCHEMA_VERSION` and regenerating Golden via `UPDATE_SNAPSHOTS=1`. Keys that EMIT ONLY under an opt-in demand knob and stay absent from every default payload are NOT version events — they ride the CONDITIONAL-KEY CARVE-OUT documented on the spec class itself (`src/Reporting/JsonSchemaSpec.php:22-36`; armed spellings live in the declaration methods; shipped lanes a5a54eb / ae2753f / 7e080fe). See `docs/JETBRAINS_PLUGIN.md` for consumer rules.

## Testing

- Mirror `src/` layout under `tests/Unit/<Subns>/<Class>Test.php`. Integration in `tests/Integration/`. Snapshots in `tests/Golden/{notify-exact,sql-exact,optional-near-dups}.json`. Real fixtures in `tests/Fixtures/{apply,bare-return,class-shape,drift,dto,exact,gitignore,html-script,micro-fixture,notify,optional,sql,token-tier,unique}/`.
- `tests/Golden/GoldenTest.php` runs the full pipeline. Refresh: `UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --testsuite Golden`.
- `phpunit.xml` sets bootstrap `vendor/autoload.php`, `failOnWarning="true"`, `failOnNotice="true"` AND `failOnDeprecation="true"` — any warning/notice/deprecation fails the build.
- Use `Symfony\Component\Console\Output\NullOutput` when invoking stages.
- Reporter tests: build a synthetic `Report` with `Cluster` + `Block` instances; do NOT run the pipeline.
- Fuzz suite under `tests/Fuzz/DetectionRateTest.php` is corpus-driven (`bench/corpora/synthetic-fuzz/`).

## CI / profiles

- `.github/workflows/ci.yml` + `.github/actions/phpdup/action.yml` (composite, see `docs/CI.md`).
- `.gitlab/phpdup-ci.yml` — GitLab SAST v15 → `gl-sast-report.json`.
- Framework profiles: `profiles/{generic,laravel,symfony,wordpress,drupal,myadmin}.json` — auto-applied by `src/Cli/ProjectProfileDetector.php`.
- DB-aware symbol packs: `profiles/db-aware-{laravel,doctrine,cake,thinkorm,medoo,propel,redbean,cycle,phpactiverecord,illuminate,aura,atlas,easydb,dibi,pixie,phalcon,idiorm,yii,laminas,codeigniter,myadmin,myadmin-orm,mongodb,redis,elasticsearch,neo4j,influxdb,couchdb,couchbase}.json` — composer-package detection in `ProjectProfileDetector::detectIn()`.
- The two roster lines above are the complete profile surface — their union equals `ProjectProfileDetector::KNOWN_PROFILES` (the one source, 35 names), pinned by `tests/Unit/Cli/ProfileRosterBeltTest.php`.

## Adding things

- **Reporter** — `final class` in `src/Reporting/` with `writeTo(Report, string): void` + pure `build(Report)`; wire into `src/Pipeline/Stages/ReportStage.php` ctor + `run()` and add `--<name>` flag in `src/Cli/Command.php`, threading `$reportArgs`.
- **Pipeline stage** — implement `StageInterface` (or `CooperativeStageInterface` with `YIELD_EVERY` const) in `src/Pipeline/Stages/`; append to the closure returned by `Command::buildPipelineFactory()` (which `execute()` calls) in canonical Scanning→Preprocess→Cluster→Refactor→Report order; update `src/Pipeline/Stage.php` enum if introducing a new phase.
- **Block kind** — extend `BlockExtractor::ALL_KINDS`, add `BlockVisitor::classifyKind()` case, add `BlockAstLoader::matchesKind()` case.
- **Pattern tag** — add a detector method in `src/Refactor/PatternRecognizer.php`; cover with `tests/Unit/Refactor/PatternRecognizerTest.php`.
- **CLI flag** — six edit sites: `Command::configure()`, grouped-help builder, `Command::execute()` overrides, `ConfigLoader::load()`, `ConfigLoader::validate()`, `Config` constructor. Plus `docs/config-schema.json` + `docs/CLI.md`; numeric flags also need a `ConfigLoader::NUMERIC_KEYS` row.
- **Profile / DB symbol pack** — add `profiles/<name>.json` or `profiles/db-aware-<name>.json` (allowed keys only — see `docs/config-schema.json`); register in `ProjectProfileDetector::KNOWN_PROFILES` + `detectIn()`; cover with `tests/Unit/Cli/ProjectProfileDetectorTest.php`.
- **Normalization plugin** — implement `Phpdup\Normalization\NormalizationPlugin::visit(Node, string)`; register via `Config::$normalizationPlugins`; thread the new class through the `$toolFor` key in `PreprocessWorker::processStream()` (src/Parallel/PreprocessWorker.php:233) and `PreprocessStage`'s IndexStore config-key hash.
- **Architectural analyzer** — implement `Phpdup\Architecture\ArchitecturalAnalyzer::analyze(Cluster)`; instantiate in `ReportStage::run()` analyzers array.

<!-- caliber:managed:pre-commit -->
## Before Committing

**IMPORTANT:** Before every git commit, you MUST ensure Caliber syncs agent configs with the latest code changes.

First, check if the pre-commit hook is already installed:
```bash
grep -q "caliber" .git/hooks/pre-commit 2>/dev/null && echo "hook-active" || echo "no-hook"
```

- If **hook-active**: the hook handles sync automatically — just commit normally. Tell the user: "Caliber will sync your agent configs automatically via the pre-commit hook."
- If **no-hook**: run Caliber manually before committing:
  1. Tell the user: "Caliber: Syncing agent configs with your latest changes..."
  2. Run: `caliber refresh && git add CALIBER_LEARNINGS.md CLAUDE.md AGENTS.md .claude/ .opencode/`
  3. After it completes, briefly tell the user what Caliber updated. Then proceed with the commit.

**Valid `caliber refresh` options:** `--quiet` (suppress output) and `--dry-run` (preview without writing). Do not pass any other flags — options like `--auto-approve`, `--debug`, or `--force` do not exist and will cause errors.

**`caliber config`** takes no flags — it runs an interactive provider setup. Do not pass `--provider`, `--api-key`, or `--endpoint`.

If `caliber` is not found, read `.claude/skills/setup-caliber/SKILL.md` and follow its instructions to install Caliber.
<!-- /caliber:managed:pre-commit -->

<!-- caliber:managed:learnings -->
## Session Learnings

Read `CALIBER_LEARNINGS.md` for patterns and anti-patterns learned from previous sessions.
These are auto-extracted from real tool usage — treat them as project-specific rules.
<!-- /caliber:managed:learnings -->

<!-- caliber:managed:model-config -->
## Model Configuration

Recommended default: `claude-sonnet-4-6` with high effort (stronger reasoning; higher cost and latency than smaller models).
Smaller/faster models trade quality for speed and cost — pick what fits the task.
Pin your choice (`/model` in Claude Code, or `CALIBER_MODEL` when using Caliber with an API provider) so upstream default changes do not silently change behavior.

<!-- /caliber:managed:model-config -->

<!-- caliber:managed:sync -->
## Context Sync

This project uses [Caliber](https://github.com/caliber-ai-org/ai-setup) to keep AI agent configs in sync across Claude Code, Cursor, Copilot, and Codex.
Configs update automatically before each commit via `caliber refresh`.
If the pre-commit hook is not set up, read `.claude/skills/setup-caliber/SKILL.md` and follow the setup instructions.
<!-- /caliber:managed:sync -->
