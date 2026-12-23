<?php
declare(strict_types=1);

namespace Phpdup\Cli;

/**
 * Resolved, validated runtime configuration.
 *
 * Constructed by ConfigLoader from a phpdup.json file plus CLI overrides.
 */
final class Config
{
    /**
     * Trust-posture decision row (shell-S39, php-dup-finder-shell-052(b)):
     * the DEFAULT stays the in-tree `.phpdup-cache`. Moving it (e.g. under
     * a per-user XDG dir) would silently orphan every existing warm cache
     * and change what `--no-cache`/cleanup scripts see — a breaking change
     * no low-severity finding funds, so the posture is instead: keep the
     * location, make the PRIVACY absolute. The dir is created 0700 with a
     * post-mkdir chmod that defeats the umask and a verify that switches
     * the store off rather than replay from a forgeable tree
     * ({@see \Phpdup\Persistence\IndexStore::enforcePrivateCacheDir()}),
     * and every cache blob is written 0600. On a host where in-tree means
     * group-writable, point `cache_dir` at a private path — the config key
     * exists precisely for that decision.
     *
     * once-S189 C1: the constructor MATERIALIZES the knob through
     * {@see \Phpdup\Util\UserPath::toAbsolute()} — a user-relative
     * `cache_dir` is joined to the real process cwd exactly once, so every
     * consumer (IndexStore/ClusterCache/AstCache/TokenCache, the
     * clusters.list write leg, the private-dir trust gate, the serve tier)
     * sees ONE absolute value no phar stat layer can reinterpret. The ''
     * disabled sentinel and absolute spellings pass through byte-identical.
     */
    public readonly string $cacheDir;

    /**
     * Accepted values of {@see self::$fingerprintIdMode} (item 1.1,
     * §5a). 'numbered' is the legacy default and must stay
     * byte-identical everywhere (bags, caches, goldens, CLI output);
     * 'un-numbered' is the drift-tolerant mode; 'realnames' is the
     * planned 1.1-follow-up third value (not accepted yet — adding it
     * without the Normalizer work behind it would silently alias to
     * 'un-numbered' semantics).
     */
    public const FINGERPRINT_ID_MODES = ['numbered', 'un-numbered'];

    public const FINGERPRINT_ID_NUMBERED = 'numbered';

    public const FINGERPRINT_ID_UNNUMBERED = 'un-numbered';

    /**
     * Accepted values of {@see self::$scoreMode} (item 5.1). 'global'
     * is the legacy default and must stay byte-identical everywhere
     * (goldens, stored baselines, gate history); 'per-repo' groups the
     * namespace-spread penalty by repo so cross-repo mirrors are
     * penalized at most once (the double-dip fix); 'typed' additionally
     * rewards cross-repo clusters (audit posture).
     */
    public const SCORE_MODES = ['global', 'per-repo', 'typed'];

    public const SCORE_MODE_GLOBAL = 'global';

    public const SCORE_MODE_PER_REPO = 'per-repo';

    public const SCORE_MODE_TYPED  = 'typed';

    /**
     * Shipping default of {@see self::$maxDocumentFrequency} (roster-S56:
     * the token-tier venue reads this sentinel so a DEFAULT-OFF run keeps
     * the tier's constant posture byte-exactly; an explicit setting of the
     * same number is indistinguishable from unset and binds the cap too —
     * AST-tier semantics, same as the tier that always read the knob).
     */
    public const DEFAULT_MAX_DF = 0.01;

    /**
     * @param list<string> $paths
     * @param list<string> $exclude
     * @param list<string> $allowedKinds Empty list = accept all kinds.
     * @param list<string> $accepted Item 4.4: root-only phpdup.json accepted finding ids.
     * @param array{predicates?:list<string>,sanitizers?:list<string>,auth?:list<string>,options?:list<string>} $driftVocabulary Item 4.1 (r1 M-1): canonical drift_flags vocabulary; empty = DriftAnalyzer inert.
     */
    public function __construct(
        public readonly array $paths,
        public readonly array $exclude,
        public readonly int $minBlockSize = 8,
        public readonly int $maxBlockSize = 800,
        public readonly string $normalizationMode = 'aggressive',
        public readonly float $similarityThreshold = 0.80,
        public readonly float $treeThreshold = 0.85,
        public readonly int $minClusterImpact = 20,
        public readonly float $maxDocumentFrequency = self::DEFAULT_MAX_DF,
        public readonly int $ngramSize = 5,
        // Item 1.1 (§5a): identifier-numbering mode for the similarity
        // fingerprints. 'numbered' = legacy behaviour (the aggressive
        // Normalizer's `__V3`/`__CALL12` first-occurrence counters ride
        // into the n-gram bag and the TED labels). 'un-numbered' strips
        // the counters in lockstep from both (NgramFingerprint +
        // AptedDistance via Util\IdentifierIds), making the fingerprint
        // tolerant of guard insertions that renumber every later
        // identifier. Structural hashes, anti-unification and ML pair
        // features deliberately KEEP numbered input. Root config only —
        // a per-directory .phpdup.json carrying this key is refused:
        // mixed modes across dirs would poison the shared bag/tier
        // comparisons and warm caches. 'realnames' (1.1-follow-up) will
        // add a third value. Config-file key `fingerprint_id_mode`;
        // no CLI flag in v1.
        public readonly string $fingerprintIdMode = 'numbered',
        // Trust-posture doctrine lives at the {@see self::$cacheDir}
        // declaration; the constructor body materializes the knob onto it
        // (once-S189 C1 — one value, joined at one point).
        string $cacheDir = '.phpdup-cache',
        public readonly string $parallelism = 'auto',
        public readonly ?string $htmlReportDir = null,
        public readonly ?string $jsonReportFile = null,
        public readonly int $workers = 0,
        public readonly bool $incremental = true,
        public readonly bool $lazyAst = true,
        public readonly array $allowedKinds = [],
        // Type-3 / "optional segment" detection: cluster pairs where one block is a
        // near-subset of the other (extra statements not present in every member),
        // then synthesize a boolean parameter for each optional segment.
        public readonly bool $optionalBlocksEnabled = true,
        // Containment threshold: similarity ≥ this AND size_ratio ≥ minOverlap means
        // "near-subset" — a candidate pair Jaccard would have rejected.
        public readonly float $optionalBlocksContainment = 0.85,
        // Minimum size ratio (smaller / larger by n-gram mass) for a near-subset
        // pair to be kept. Prevents pairing a 1-line block with a 100-line block.
        public readonly float $optionalBlocksMinOverlap = 0.6,
        // Cap optional segments per cluster so over-flexible clusters don't bloat
        // the suggested signature. When the count would exceed, AntiUnifier falls
        // back to the legacy whole-array hole.
        public readonly int $optionalBlocksMaxPerCluster = 3,
        // DOCUMENTED INTENT: don't promote single-statement gaps below this
        // length (in raw stmts) to optional_block holes — too noisy on tiny
        // mismatches. CURRENT TRUTH (2026-11 doc wave): admitted, validated
        // (>= 1) and cache-key-bound, but NEVER READ — the AntiUnifier LCS
        // promotes unmatched template statements of any run length, so today
        // the knob changes nothing observable while still invalidating warm
        // caches. Inert until the Refactor-wave leg implements (or retires)
        // it (php-dup-finder-once-078 DA-06; sibling story of `parallelism`).
        public readonly int $optionalBlocksMinSegmentLength = 1,
        // Cluster sort spec (e.g. "impact:desc", "members:desc", "block-size:asc").
        // Format: KEY[:DIRECTION]. See \Phpdup\Reporting\ClusterSort::ALL_KEYS.
        // Default preserves the long-standing "biggest impact first" ordering.
        public readonly string $sort = 'impact:desc',
        // Tree-edit cost model: 'default' = unit costs (legacy), 'semantic'
        // weights method calls / control flow heavier than literals.
        public readonly string $tedWeights = 'default',
        /** @var list<string> Fully-qualified class names that implement
         *                    {@see \Phpdup\Normalization\NormalizationPlugin}.
         *                    Resolved at preprocess-stage time. */
        public readonly array $normalizationPlugins = [],
        // Per-directory overrides discovered by ConfigLoader from
        // `.phpdup.json` files placed inside the scanned tree. Keys are
        // **realpath()-resolved** absolute directory paths (no trailing
        // slash). Values are loose Config-shaped override dicts (the same
        // shape ConfigLoader::load accepts as $overrides).
        //
        // {@see effectiveFor()} merges all overrides whose directory key
        // is a prefix of the target path, deeper overrides winning over
        // shallower ones, so children inherit from their parents.
        /** @var array<string, array<string, mixed>> */
        public readonly array $perDirectoryOverrides = [],
        // ORM- / DB-aware semantic deduplication (option 1).
        // When true, the Normalizer runs DbOpCanonicalizer as a pre-pass
        // so recognised database calls across ORMs, query builders, and
        // raw SQL drivers fold to identical canonical tokens
        // (`__DB_FIND__`, `__DB_QUERY__`, `__DB_WRITE__`, …) and cluster
        // together. Off by default — enabling it is opt-in via
        // `--db-aware` or `db_aware: true` in phpdup.json.
        // See docs/ML.md (sidecar tiers) and docs/adr/0003-similarity-stack.md
        // (normalization beneath the stack) for the wired surface; the
        // original ORM/DB-semantic-dedup plan document was deleted
        // from the tree in fd74e30, 2026-05 — the option numbers in
        // the docblocks below refer to that retired plan's list.
        public readonly bool $dbAware = false,
        // Trinity-collapse (option 2): when true, the Normalizer runs
        // TrinityCollapser as a pre-pass, detecting the canonical
        // CRUD trinity (read → mutate → save) and rewriting the
        // three-statement sequence as a single `__DB_UPSERT__("entity")`
        // synthetic call so ORM upserts cluster with raw `UPDATE`
        // queries. Independent of `$dbAware` — the two flags compose;
        // typical usage enables both via `--db-aware --trinity-collapse`.
        public readonly bool $trinityCollapse = false,
        // User-extensible DB symbol equivalence registry (option 4).
        // Custom method-name → canonical-op map merged on top of the
        // stock {@see \Phpdup\Normalization\DbOpRegistry} entries.
        // Lower-cased keys, values are one of the `db.*` op constants
        // (`db.read`, `db.write`, `db.delete`, `db.execute`, `db.query`).
        // Loaded from `phpdup.json -> db_symbols.methods`, or from the
        // `--profile` tier's symbol packs when the file names no such
        // bucket (once-S27 intermediate-tier precedence).
        /** @var array<string,string> */
        public readonly array $dbSymbolsMethods = [],
        // User-extensible DB symbol equivalence registry — function
        // name variant. Lower-cased keys, values as above.
        /** @var array<string,string> */
        public readonly array $dbSymbolsFunctions = [],
        // Scorer mode (option 5 of the retired ORM-dedup plan — see the
        // dbAware docblock above for the plan's retirement note; clusterer
        // wiring). 'default' = stock AST-tier scoring;
        // 'ir' = IR-tier fallback enabled, lifting both blocks via
        // {@see \Phpdup\Ir\IrLifter} and producing a token-bag for
        // Jaccard scoring after the AST-level Jaccard has rejected.
        // 'behavioural' = Tier-4 opt-in (once-S162, owner ruling
        // 2026-12-03 arm b): after the structural lenses (and the IR
        // tier, when armed) reject a pair, {@see
        // \Phpdup\Similarity\BehaviouralSimilarity} scores the two
        // canonical ASTs behaviourally (dataflow + DB-op tags +
        // side-effects + CFG shape band); pairs at or above the tier's
        // internal threshold form edges weighted by that similarity.
        // Off by default; CLI: `--scorer=behavioural`.
        public readonly string $scorer = 'default',
        // IR-tier Jaccard threshold (option 5). Pairs whose IR token
        // multiset Jaccard meets-or-exceeds this score are emitted
        // as edges with the IR similarity as the edge weight, after
        // AST Jaccard + TED + containment have all rejected.
        public readonly float $irThreshold = 0.85,
        // Pair-similarity ML sidecar URL (option 6 of the retired plan
        // above — clusterer wiring per docs/algorithms/clustering.md).
        // Empty = disabled (the default). When set, the Clusterer
        // and PairScoreWorker fall through to MlPairClient::score()
        // as the *last* tier — after structural-hash, AST Jaccard +
        // TED, containment, and IR have all rejected. The client
        // returns null on transport failure so unavailability never
        // breaks the run; pairs at or above mlPairThreshold form
        // edges weighted by the model's similarity score. CLI:
        // --ml-pair-url.
        public readonly string $mlPairUrl = '',
        // Similarity threshold for the option-6 ML pair tier. Pairs
        // whose model-returned similarity meets-or-exceeds this
        // value emit edges weighted by that similarity. CLI:
        // --ml-pair-threshold.
        public readonly float $mlPairThreshold = 0.80,
        // Path to append debug (vvv) messages to. Null = disabled.
        public readonly ?string $debugLog = null,
        // Low-memory mode: CompactNgramBag + CanonicalNodePool
        // interning for lower RSS at the cost of some speed. When true, the
        // normalizer walks cloned canonical ASTs and interns leaf nodes so
        // identical subtrees are deduplicated across blocks, and the n-gram
        // fingerprinter switches from xxh64 (16-char hex strings) to a compact
        // int-keyed bag via CompactNgramBag::compact() — the key is a
        // masked-positive 63-bit int, (hi & 0x7FFFFFFF) << 32 | lo, over the
        // digest halves (engine-S18b era truth; the old "32-bit fingerprint"
        // wording here was wrong twice: width and construction).
        public readonly bool $lowMemory = false,
        // CI gate: exit code 3 when total cluster impact exceeds this value.
        // 0 = disabled. CLI: --fail-on-impact.
        public readonly int $failOnImpact = 0,
        // CI gate: exit code 3 when cluster count exceeds this value.
        // 0 = disabled. CLI: --max-clusters.
        public readonly int $maxClusters = 0,
        // Baseline file path for CI incremental gating (--baseline FILE).
        // If file exists: load baseline and exit 4 if new clusters found.
        // If file doesn't exist: behave like --baseline-out (write baseline, exit 0).
        public readonly ?string $baselineFile = null,
        // Baseline output path (--baseline-out FILE).
        // Write current clusters as a baseline snapshot to FILE.
        // Overwrites if FILE exists.
        public readonly ?string $baselineOutFile = null,
        // Git ref for diff-scoped analysis (--diff-base=REF). When set,
        // ScanningStage filters the scanned file set to only the changed
        // files from `git diff --name-only <ref>..HEAD`, and ClusterStage
        // expands this to the "clone cohort" — all files sharing n-gram
        // fingerprints with the changed files. Null = full corpus scan.
        public readonly ?string $diffBase = null,
        // When true, write a cumulative apply.diff to the refactored/ directory
        // containing all cluster refactor patches concatenated. The shipped
        // mode is F1b's: real rewrites of existing member call sites (each
        // rewritten to call the extracted abstraction, whose code also lands
        // under refactored/), inside a write-window transaction with read-back
        // verification — actual writes honour the dry-run gate (nothing
        // touches disk unless --dry-run=false; the preview apply.diff carries
        // the same text --patch emits).
        // shell-S27 (php-dup-finder-shell-015/053): the key is now fully
        // admitted end to end — ConfigLoader::validate() shape-checks it
        // (bool or the friendly exit 2), and the report door consumes it as
        // flag OR config: --apply sets overrides['apply']=true (a CLI
        // override, so it wins any disagreement), while "apply": true in the
        // root config file activates apply mode with no flag at all. Before
        // S27 a file value could raw-crash the ctor (no leg) and, when it
        // survived, nothing read it — the mode was flag-only.
        public readonly bool $apply = false,
        // once-S199 (php-dup-finder-once-227): where the apply-posture
        // artifacts land. Null keeps the historical './refactored' — the
        // ONLY way to move them is an operator naming --apply-dir (or
        // root "apply_dir"), so an unset run stays byte-identical
        // (opt-in-only law; the shell-S28/S25 shadowing pins freeze the
        // literal for every unnamed posture). The value is absolutized
        // against the launch working directory at the Command seam exactly
        // like the literal it replaces (the S52 redirect hazard is
        // unchanged: one decision, taken before the pipeline is built, and
        // the extractor re-absolutizes idempotently). Every confinement
        // door rides the NAMED root: the S52/S05 per-component link walk
        // and rooted lexical containment in ApplyExtractor, the S29 leaf-
        // symlink refusal and the S88 cross-run collision gate in Command —
        // the confinement becomes root-parameterized, never optional. A
        // blank or forging-byte-bearing path is refused HERE, at
        // construction (the S09/S10 boundary doctrine, b72e8c2/d08a52f:
        // crafted argv/file bytes never reach a path echo, an apply-summary
        // row or a refusal line). Root config only (refused per-directory:
        // where the artifacts land is a run posture, same family as 'apply'
        // itself); the serve wire refuses it like every other write-target
        // key (Application::REFUSED_PAYLOAD_KEYS, once-S99 totality law).
        public readonly ?string $applyDir = null,
        // Safety cap on candidate pairs emitted by Clusterer::generateCandidatePairs()
        // (--candidate-budget N). 0 = unlimited — the fail-fast generation guard is
        // opted out entirely. Default mirrors Clusterer::MAX_CANDIDATE_PAIRS
        // (60,000,000); a pinned unit test keeps the two values equal.
        public readonly int $candidateBudget = 60_000_000,
        // Item 0.5 (F3, improve_logic_info.md §3 "The 80 GB memory story"):
        // the Σmin multiset upper-bound pre-test inside candidate generation.
        // For ngram bags A,B the exact shared-mass sum Σ_v min(A(v),B(v))
        // upper-bounds the true multiset intersection, so a pair whose bound
        // (plus the df-cap skipped-mass slack) cannot reach the Jaccard or
        // containment threshold is skipped WITHOUT the intersection scoring
        // walk — measured 42-46x fewer pairs enumerated into the storm tier,
        // 0 of 640k true edges lost (§3's corpus census; losslessness re-
        // pinned in CandidateMassFilterTest against the storm fixture).
        // Default true; this config-only key is the escape hatch: an operator
        // sets "candidate_mass_filter": false to restore the pre-F3
        // enumeration byte-for-byte (max_ted_size precedent: deliberately NO
        // CLI flag — it is an engine-consistency stance, not a per-invocation
        // preference, and a per-directory file would vary it across one
        // shared candidate stream, so it is root-only, refused at discovery).
        public readonly bool $candidateMassFilter = true,
        // Item 5.1: reported-cluster scope filter — 'all' (default),
        // 'single' (one repo per cluster), 'multi' (cross-repo clusters),
        // or any exact repo label (basename of a scan root). Applied in
        // ReportStage between rank and report, so CI gates measure the
        // slice that is reported. Config-file key `scope`; CLI --scope.
        public readonly string $scope = 'all',
        // Item 5.1: scoring stance for cross-repo clones — see
        // {@see self::SCORE_MODES}. 'global' keeps every historical
        // score byte-identical; per-repo/typed only re-weight clusters
        // that carry ≥2 distinct member repo labels. Config-file key
        // `score_mode`; CLI --score-mode.
        public readonly string $scoreMode = self::SCORE_MODE_GLOBAL,
        // Item 1.2: node-count ceiling for APTED/TED judgment (config-file key
        // `max_ted_size`, JSON int; deliberately NO CLI flag). A candidate pair
        // whose LARGER member exceeds this cap skips the tree-edit pass in both
        // scoring engines and is accepted/rejected on jaccard/containment alone,
        // stamped tier `jaccard-unverified`. Default 800 equals the extraction
        // ceiling (max_block_size default) — no block can exceed it, so at the
        // default NOTHING new is compared and every historical score stays
        // byte-identical (inertness triangle pinned in TedSizeGateTest; the
        // engine-S10 cap-default review kept 800 and records why at
        // Clusterer::DEFAULT_MAX_TED_SIZE). Lowering it trades structural
        // certainty for wall time: the engine-010 family that motivated the
        // review (397 blocks near the cap, pairwise scoring > 400 s without
        // finishing) charges per verdict — the old full-grid DP cost measured
        // 161 s / 1.2 GB per pair pre-S09, ~2.3-6 s post-band+memo — and the
        // SUM over the family is now bounded aggregate-side by
        // Clusterer::DEFAULT_MAX_TED_COST on BOTH scoring engines: the serial
        // scorer since engine-S10, and the CLI's actual scorer — the
        // PairScoreWorker driving both the fork pool and the in-process
        // twin — since once-S39 (php-dup-finder-once-063: the cap used to
        // live only where the CLI never reaches). Internal knob, no config
        // key by the plan's [OWNER] direction.
        public readonly int $maxTedSize = 800,
        // Items 1.2 + 0.6: oversized-block posture (config-file key
        // `window_oversized`, JSON bool; deliberately NO CLI flag — same
        // stance family as max_ted_size, root phpdup.json only). True (the
        // default) cuts SCAN WINDOWS out of blocks above max_block_size —
        // contiguous statement runs re-wrapped under the cap, minted with
        // the synthetic 'window' kind that every AST-addressing surface
        // refuses (WindowApplyRefusal) — so a 1500-statement function is no
        // longer invisible: its fragments fingerprint, pair, and cluster
        // like anything else. The default-ON posture is an owner-ratified
        // behavior change (owner exec order 2026-11-28, "do all remaining
        // items"): it CHANGES reports on corpora containing any oversized
        // declaration (new window species means new clusters). It is not
        // prescribed by improve_logic_info.md §2-1.2 — its §8.4 "1.2/1.3:
        // default-off" re-run line predates the window mechanism (it
        // described the max_ted_size-only v1 cure of §5 ruling (g)), so it
        // does not govern this default. False restores the historic
        // drop-everything posture. Corpora with nothing oversized are
        // byte-identical under either setting — the window path only fires
        // on nodes the ceiling was about to reject. The bound is
        // unconditional on the extraction path: the three-key law
        // (the `$toolFor` key in `PreprocessWorker::processStream()` (src/Parallel/PreprocessWorker.php:233),
        // PreprocessStage::indexStoreConfigKey and ClusterStage::cacheConfigKey
        // — the latter two delegating to the single
        // Config::cacheFingerprint*() venue since E-20) invalidates warm
        // caches when the posture flips. What stays invisible feeds the 0.6 counter at the
        // honest granularity: fully-dropped parents (unwindowable kinds,
        // windowing off, or zero surviving windows) count ONCE, statements
        // a SALVAGED parent's window packing silently gave up on (invalid
        // line-geometry, sub-floor remainders) count individually; the
        // disclosed lone-giant residual stays invisible to v1 windowing:
        // summary.blocks_oversized.
        public readonly bool $windowOversized = true,
        // Item 5.2's .gitignore leg (W2a): respect .gitignore files — the
        // scan root's and every nested one the descent reaches — while
        // walking. Root config + CLI flag only (`honor_gitignore` /
        // --honor-gitignore; refused per-directory, a whole-run stance):
        // the exclude-list channel keeps priority and the two never
        // override each other. Default OFF — the historical walk is
        // byte-identical until the operator asks; the flag is what "auto-
        // excluding vendored cruft" means for a repo that ships its own
        // ignore rules.
        public readonly bool $honorGitignore = false,
        // Item 5.4: coverage ceiling above which a cluster's signature is
        // marked `re_expressed` and a hole-free `hole_fragment` is surfaced
        // (config-file key `max_hole_coverage`, CLI --max-hole-coverage,
        // root-only — a threshold is a stance about the ONE final report).
        // Default 1.0 = the rule never fires: today's effective behavior,
        // every report byte-identical until the operator asks for it. The
        // old plan draft said ">40% holes → drop the cluster"; dropping
        // evidence silently is the failure mode this whole item exists to
        // kill, so exceeding the threshold marks-and-annotates instead.
        public readonly float $maxHoleCoverage = 1.0,
        // once-S54 (php-dup-finder-once-084): opt-in admitting ml_pair_url
        // sidecars in the PRIVATE address families (loopback, RFC 1918,
        // CGNAT, link-local, ULA) — the documented local-sidecar
        // topology. Default false keeps the full refused-space posture
        // ([OWNER] ruling: opt-in only). Root-only config key
        // `ml_pair_allow_private` (a subtree .phpdup.json is refused),
        // mirrored by the argv flag --ml-pair-allow-private, registered
        // in the Command.php option roster at shell-S43 (VALUE_NONE —
        // an absent flag never lands the key); both spellings merge in
        // ConfigLoader::load into the one pair-admission door, matching
        // the schema description.
        // Reserved non-private spaces
        // (0.0.0.0/8, 192.0.0.0/24, 198.18.0.0/15, multicast) stay
        // refused either way; see MlPairClient::pairUrlAdmissionError().
        public readonly bool $mlPairAllowPrivate = false,
        // Item 8.2 (`phpdup audit` judgment layer) — a four-key root-only
        // config family consumed ONLY by the audit command; analyze never
        // reads them and the family stays config-file-only (CLI: none for
        // all four keys — no argv mirror is booked). llm_url is the
        // endpoint BASE ('/annotate' + '/themes' are appended at the
        // transport); the empty default keeps the whole LLM pass OFF and
        // hermetic. The bearer token rides ONLY the PHPDUP_LLM_TOKEN env
        // var — never a config key, because JsonReporter embeds the
        // config section into shipped reports (secrets-in-artifact law).
        public readonly string $llmUrl = '',
        // Model name echoed to the endpoint and folded into the
        // annotation cache key. '' = use the endpoint's default model.
        public readonly string $llmModel = '',
        // Cost cap: the top-N ranked evidence packs the audit command
        // asks the endpoint to judge; packs beyond it stay un-annotated
        // in the audit doc. Domain [1, 1000]; default matches the
        // EvidencePackBuilder::TOP_K ceiling the pack build already applies.
        public readonly int $llmMaxFindings = 100,
        // SSRF opt-in mirror of ml_pair_allow_private for llm_url: admits
        // the PRIVATE address families for the endpoint; the reserved
        // non-private spaces (0.0.0.0/8, 192.0.0.0/24, 198.18.0.0/15,
        // multicast) stay refused either way — same matrix, re-labelled.
        public readonly bool $llmAllowPrivate = false,
        // Item 3.1 ingestion (MINE-D): the idiom-census demand knob
        // (config-file key `idiom_mining`, JSON bool; deliberately NO CLI
        // flag — the Command.php option roster is another lane's live file,
        // and the key stays config-file-only at this tip). True:
        // PreprocessStage arms the census — the worker mines every parsed
        // file's statement lists through SubtreeMiner (riding the SAME
        // one-walker capture as the 2.1 fragment leg, no second traversal,
        // §5c), the 'idiom' mined-row flavor ingests into the run's
        // SequenceIndex (armIdioms + recordIdiomFile), and the JSON report
        // gains the trailing conditional `summary.idiom_census` block.
        // Precondition, enforced HERE as a construction invariant: the
        // kinds roster must explicitly admit 'fragment' — statement-list
        // capture is fragment-gated in the extractor (the substrate's
        // documented precondition), and the EMPTY roster means "all the
        // default kinds", which excludes fragment by the 2.1 opt-in
        // posture. Arming without it would mine nothing while reporting a
        // quiet empty census — the exact silent-misfeed this family
        // refuses. Root config only (refused per-directory: one census per
        // run, never one per subtree) and bound into the IndexStore config
        // key: flipping the demand invalidates warm caches once — an armed
        // run must cold-reprocess every file, because cache-reused files
        // emit NO mined rows (the warm asymmetry law) and a partial census
        // served as complete would lie.
        public readonly bool $idiomMining = false,
        // Item 3.4 (--symbols): the duplicate-symbol demand knob (config
        // file key `symbols_forced`, JSON bool; CLI flag --symbols flips it).
        // True: ClusterStage builds a SymbolIndex over the final BlockIndex
        // and injects its forced pairs ahead of the natural candidate stream
        // (same-name / same-class-twin / same-basename pairs bypass the
        // bag/df prefilters but ride normal scoring), and ReportStage mounts
        // the SymbolDuplicationAnalyzer on the existing architectural-findings
        // spine: each forced pair involving a cluster files a measured-evidence
        // finding (symbol-pair-merged note / symbol-pair-shadow row with the
        // measured Jaccard/containment/size ratio). The JSON payload gains no
        // key at all. Works on the default kinds
        // roster: symbol identity (name/class/file) is resident on every
        // named-declaration block, so — unlike idiom_mining — there is no
        // fragment precondition to enforce. Root config only (refused
        // per-directory: pairs span directories, one index per run — the
        // candidate_mass_filter/idiom_mining class) and bound into the
        // cluster cache key: flipping changes which clusters exist.
        public readonly bool $symbolsForced = false,
        // Item 3.2 adoption (MINE-D-2): the helper re-implementation
        // demand knob (config-file key `helper_adoption`, JSON bool;
        // deliberately NO CLI flag — same staging posture as
        // idiom_mining, the Command.php option roster is another lane's
        // live file). True: after blocks exist, PreprocessStage derives
        // the HelperAdoption summary over the SAME armed substrate 3.1
        // built (census rows + statement-list spans re-queried, no
        // second walker, no new worker wire flavor — §5c + SOCKETPAIR
        // honoured by construction). Precondition, enforced HERE: the
        // summary reads the idiom census, so `idiom_mining` must be on;
        // arming adoption alone would be the same quiet-zero misfeed the
        // idiom gate exists to prevent. Root config only (refused
        // per-directory: one adoption ledger per run). DELIBERATELY not
        // bound into the IndexStore config key — flipping this knob
        // changes no mined row, no cached payload, nothing persisted
        // (pure master-side derivation over blocks + census, pinned by
        // PreprocessStageHelperAdoptTest); an armed warm run re-mines
        // the identical census and the summary is rebuilt in-process
        // every run.
        public readonly bool $helperAdoption = false,
        // Item 3.5 call-sequence (MINE-E): the ordered-callee demand knob
        // (config-file key `call_sequence`, JSON bool; deliberately NO CLI
        // flag — same staging posture as idiom_mining/helper_adoption, the
        // Command.php option roster is another lane's live file). True:
        // PreprocessWorker's ONE mining loop additionally carries the
        // ordered callee-name lists of every captured statement list
        // (flavor 'calls', scalar payload — CallGraph's receiver-blind
        // nameOf semantics extended with program order and constant
        // argument tokens), the stage ingests them into the run's
        // SequenceIndex, and the JSON report gains the trailing
        // conditional `summary.call_sequences` block (shared ordered
        // subsequences with sites + the differing-constant-argument
        // table). Helper adoption (3.2) joins caller counts from the same
        // rows when both demands are armed. Precondition, enforced HERE:
        // `idiom_mining` must be on — the calls flavor rides the SAME
        // fragment-gated statement-list capture as the census (arming
        // alone would mine nothing while reporting a quiet zero ledger),
        // and an armed run never takes the extraction store (the warm
        // asymmetry law already covers it). Root config only (refused
        // per-directory: one sequence ledger per run) and bound into the
        // IndexStore config key as the prophylactic second belt — this
        // knob MINTS worker rows (unlike helper_adoption), so flipping it
        // must invalidate warm caches once.
        public readonly bool $callSequence = false,
        // Item 3.3 literal+constant census (MINE-E): the demand knob
        // (config-file key `literal_census`, JSON bool; deliberately NO
        // CLI flag — same staging posture as the census family). True:
        // PreprocessWorker walks the ALREADY-PARSED file tree once more
        // inside the same file loop (no second parse, no extractor pass
        // — the §5c walker still produces the block stream; the census
        // miner reads the raw AST the same way SubtreeMiner reads the
        // captured lists, and it must read RAW because canonicalisation
        // erases the literals this census counts) and carries per-file
        // scalar buckets (flavor 'literal'): repeated string literals over
        // the length threshold, ≥3-entry array literals hashed
        // order-insensitively, near-duplicate string families by edit
        // distance, interpolated-string SQL skeletons (AstSerializer
        // literal-parts + SqlTableExtractor grouping) and numeric
        // constants repeated in comparable positions, plus class-constant
        // / enum-case declarations and uses. Reported as the trailing
        // conditional `summary.literal_census` block. Unlike idiom_mining
        // there is NO fragment precondition — the census reads the whole
        // parsed tree, not the captured statement lists — but it MINTS
        // worker rows, so armed runs take NO extraction store at all (the
        // warm asymmetry law) and the key is bound into the IndexStore
        // config key prophylactically. Root config only (one census per
        // run).
        public readonly bool $literalCensus = false,
        // Item 4.4 APPLY half: root-only phpdup.json "accepted" list of
        // stable finding ids the team decided to keep. Suppressed from
        // the main report into the baseline appendix (BaselineFilter);
        // never honored from per-directory configs (attacker-controlled
        // suppression was the exact hazard of the per-dir gate keys).
        public readonly array $accepted = [],
        // Item 4.1 (r1 M-1): canonical drift_flags vocabulary — root-only
        // (phpdup.json key or the --profile tier; refused per-directory,
        // same suppression/stance hazard family as 'accepted'). Empty is
        // the inert default: DriftAnalyzer produces zero findings without
        // a non-empty 'predicates' list, so no-profile runs are unchanged.
        public readonly array $driftVocabulary = [],
        // Item 4.2 (git-history correlation): correlate clone clusters
        // against git blame/log — "one twin was fixed in March, the other
        // was last touched two years ago". Opt-in and default OFF: the
        // sidecar only ever exists when armed, so default runs stay
        // byte-identical (zero golden/cache churn, §8.4 bump-ride law).
        // Root config only (refused per-directory: history is a whole-
        // report question, not a subtree stance) — and there is no
        // per-path git state to consult anyway: the analyzer answers for
        // every member file of a cluster at once.
        public readonly bool $history = false,
        // The doc's "last N months" window for lone-change and activity
        // claims. Deliberately CLI-less (max_ted_size precedent: a numeric
        // report-tuning knob is a config-file key; --history arms the
        // feature, phpdup.json tunes it). Must be >= 1: a zero/negative
        // window would gate every history verdict to nothing.
        public readonly int $historyWindowMonths = 12,
        // Item 2.2 (ROLLUP): corpus-awareness demand knob (config-file key
        // `corpus_rollups`, JSON bool; deliberately NO CLI flag — the
        // Command.php option roster is another lane's live file, same
        // staging posture as idiom_mining). True:
        // ReportStage runs RollupAnalyzer over the FULL ranked cluster set
        // plus the retained blocks and scanned files, and the JSON report
        // gains the conditional trailing `summary.rollups` block (per-file
        // token tallies, both-direction twin file pairs, mirrored
        // directory groups — JsonSchemaSpec::rollupBlockShape()). False
        // (default): the analyzer never runs, the key is ABSENT, and every
        // payload stays byte-identical to the historical report (the
        // idiom_census/class_shape conditional-key carve-out: an opt-in
        // key rides the current schema with no version event). Unlike
        // idiom_mining this arms only a REPORT-STAGE recompute: nothing
        // persists, no cache key binds it, and warm cluster-cache reuse is
        // harmless — which is also why there is no armed construction
        // precondition here. Root config only (refused per-directory: one
        // rollup census per run, never one per subtree).
        public readonly bool $corpusRollups = false,
        // Item 6.4 (THEME): theming demand knob (config-file key
        // `themes`, JSON bool; deliberately NO CLI flag — the Command.php
        // option roster is another lane's live file, same staging posture
        // as corpus_rollups/idiom_mining). True: ReportStage runs
        // ThemeAnalyzer over the REPORTED findings plus the armed call
        // census, and the JSON report gains the conditional trailing
        // `summary.themes` block (callee-vocabulary and directory themes
        // with an honest themeless residual — JsonSchemaSpec::
        // themeBlockShape()). False (default): the analyzer never runs,
        // the key is ABSENT, and every payload stays byte-identical to
        // the historical report (the idiom_census/corpus_rollups
        // conditional-key carve-out: an opt-in key rides the current
        // schema with no version event). Report-stage recompute only:
        // nothing persists, no cache key binds it; the pass reads the
        // call_sequence census when armed and degrades honestly to
        // pattern-tags vocabulary when not (basis.call_census). Root
        // config only (refused per-directory: one theming pass per run).
        public readonly bool $themes = false,
        // Item 5.1 (scope-counts leg): repo/package ladder demand knob
        // (config-file key `scope_labels`, JSON bool, CLI
        // `--scope-labels`). True: ReportStage counts the item-5.1
        // ladder over the REPORTED clusters (ClusterScope::counts())
        // and the JSON report gains the conditional trailing
        // `summary.scope_counts` block, each cluster gains
        // `scope_ladder`, each member gains the composer-resolved
        // `package` label, and the CLI trailer gains a scope-labels
        // line (JsonSchemaSpec declares every armed shape; the member
        // `package` key degrades to the repo word exactly like
        // Block::$package does when a tree has no usable manifest).
        // False (default): nothing is computed for the ladder, no key
        // opens, and every payload stays byte-identical to the
        // historical report (the idiom_census/vendored_duplicates/
        // rollups conditional-key carve-out: an opt-in key rides the
        // current schema with no version event, MINE-D §4). Report-
        // stage recompute only: nothing persists, so no cache key
        // binds it — the labels themselves are run context
        // (RepoLabels restamp law), which is why the `$toolFor` key in `PreprocessWorker::processStream()` (src/Parallel/PreprocessWorker.php:233),
        // indexStoreConfigKey and cacheConfigKey rosters need no arm here. The
        // member.package emission reads Block::$package as stamped
        // THIS run, never a cached value. Root config only (refused
        // per-directory: one scope census per run, never one per
        // subtree — same stance as corpus_rollups).
        public readonly bool $scopeLabels = false,
        // once-S163 (owner ruling 2b, GAP-02): the held-back LSH candidate
        // tier (engine-S31a catalog rows 7/9 — {@see \Phpdup\Index\LshIndex}
        // + {@see \Phpdup\Index\BloomCandidateIndex}) is now WIRED as an
        // opt-in second door into candidate generation (config-file key
        // `lsh_tier`, JSON bool, CLI `--lsh-tier`). True: after the ngram
        // inverted index (and the §5a R-4 guard lane) is built, the stage
        // additionally builds the MinHash band index and the Bloom-filter
        // index over the same BlockIndex and merges their candidate lists
        // into each block's stream behind the base merge. Tier pairs bypass
        // the df/F3 doors (they enter through a different door — the guard-
        // injection precedent) but ride the fragment suppression, the
        // canonical (lo, hi) key, the shared $seen exactly-once map and the
        // $candidateBudget in the SAME loop, so the budget law holds by
        // placement and scoring stays pair-for-pair ordinary evidence.
        // False (default): neither index is constructed and the candidate
        // stream is byte-identical to today's (zero golden/cache churn).
        // Root config only (refused per-directory: candidate generation is a
        // global pair space, same class as symbols_forced — pairs span
        // directories, one tier decision per run). Bound into the cluster-
        // cache config key (it changes WHICH pairs enter scoring — the
        // symbolsForced precedent, prophylactic key-namespace binding, no
        // PARSER_VERSION bump). NOT bound into the pair-score batch key:
        // per-pair verdicts are tier-invariant (the scorer sees the same
        // live bags whichever door proposed the pair).
        public readonly bool $lshTier = false,
        // shell-S45 (FUZZ-out[scanner-admission]): the scan-admission size
        // ceiling in bytes. A file LARGER than this is skipped with a note
        // by FileScanner before any reader lexes it; a file of EXACTLY this
        // size is admitted (the ceiling is a maximum admissible size, the
        // CacheBlob `> cap` screen). The FUZZ row proved the parser layer
        // survives, but admission itself was uncapped — a planted 40 MB
        // file rode in-process all the way through token_get_all territory.
        // Deliberately NO CLI flag (the plan rules a run posture, not a
        // per-invocation preference; max_ted_size config-only precedent) and
        // ROOT phpdup.json only: the ceiling governs the very walk that
        // discovers per-directory files, so a subtree key could not govern
        // its own discovery (and a file at or above the planting directory
        // would escape the stance that named it) — refused at discovery,
        // same loud family as candidate_budget/window_oversized. The default
        // mirrors FileScanner::MAX_FILE_BYTES (2 MiB); a pin test keeps the
        // two equal (candidateBudget precedent). Must be >= 1: a 0/negative
        // ceiling would silently refuse every file — a misconfiguration,
        // never a posture.
        public readonly int $maxFileSize = 2_097_152,
    ) {
        if (!in_array($normalizationMode, ['strict', 'default', 'aggressive'], true)) {
            throw new \InvalidArgumentException("Invalid normalization mode: $normalizationMode");
        }
        // 2026-12-14 (CI-repair lane): the non-finite branches below print
        // through var_export, never the string cast — PHP 8.5 warns on
        // implicit NAN/INF coercion ('unexpected NAN value was coerced to
        // string') and failOnWarning turns that warning into the suite
        // verdict. Finite renderings are byte-identical either way, and
        // the two behavioural-gate sites (Clusterer/PairScoreWorker) set
        // this exact precedent long before this comment.
        if (!is_finite($similarityThreshold) || $similarityThreshold < 0 || $similarityThreshold > 1) {
            throw new \InvalidArgumentException("similarity_threshold out of range (must be a finite number in [0, 1], got " . var_export($similarityThreshold, true) . ')');
        }
        if (!is_finite($treeThreshold) || $treeThreshold < 0 || $treeThreshold > 1) {
            throw new \InvalidArgumentException("tree_threshold out of range (must be a finite number in [0, 1], got " . var_export($treeThreshold, true) . ')');
        }
        // sh-11 (shell-011): the eighth [0,1] float knob joins the guard
        // family — an unguarded NaN silently disabled the df prefilter
        // downstream, and a bare `< / >` pair cannot see NaN at all.
        if (!is_finite($maxDocumentFrequency) || $maxDocumentFrequency < 0 || $maxDocumentFrequency > 1) {
            throw new \InvalidArgumentException("max_df out of range (must be a finite number in [0, 1], got " . var_export($maxDocumentFrequency, true) . ')');
        }
        if (!is_finite($optionalBlocksContainment) || $optionalBlocksContainment < 0 || $optionalBlocksContainment > 1) {
            throw new \InvalidArgumentException("optional_blocks_containment out of range (must be a finite number in [0, 1], got " . var_export($optionalBlocksContainment, true) . ')');
        }
        if (!is_finite($optionalBlocksMinOverlap) || $optionalBlocksMinOverlap < 0 || $optionalBlocksMinOverlap > 1) {
            throw new \InvalidArgumentException("optional_blocks_min_overlap out of range (must be a finite number in [0, 1], got " . var_export($optionalBlocksMinOverlap, true) . ')');
        }
        if ($optionalBlocksMaxPerCluster < 0) {
            throw new \InvalidArgumentException("optional_blocks_max_per_cluster must be >= 0");
        }
        if ($optionalBlocksMinSegmentLength < 1) {
            throw new \InvalidArgumentException("optional_blocks_min_segment_length must be >= 1");
        }
        // E-27 (once-071 / once-171): the extraction-shape knobs join the
        // guard family. These four floors mirror the boundaries ConfigLoader
        // NUMERIC_KEYS already asserts on the CLI/config-file intake; a
        // hand-built or override-derived Config used to bypass them with no
        // door at all, and the failure shape was a silent corpus-wide zero
        // (a floor of 0 feeds every token run into the extractor; a ceiling
        // of 0 — or below the floor — admits no block at all; a 1-gram
        // fingerprint collapses to a bare token histogram; a negative
        // impact bound is a typo, never a posture: 0 already means
        // "no filter"). No clamping anywhere: refuse loud at construction.
        if ($minBlockSize < 1) {
            throw new \InvalidArgumentException("min_block_size must be >= 1 (0 or negative feeds every token run into the extractor — the floor is a filter, not a knob to disable)");
        }
        if ($maxBlockSize < 1) {
            throw new \InvalidArgumentException("max_block_size must be >= 1 (0 or negative admits no block at all — the ceiling would silently empty the corpus)");
        }
        if ($ngramSize < 2) {
            throw new \InvalidArgumentException("ngram_size must be >= 2 (1-grams carry no sequence information — fingerprints would collapse to token histograms)");
        }
        if ($minClusterImpact < 0) {
            throw new \InvalidArgumentException("min_cluster_impact must be >= 0 (0 already means 'report every cluster'; negative is a typo, never a posture)");
        }
        // E-27: the window pair is asserted on the ROOT scalars too, in the
        // same voice as the ConfigLoader same-file door ("min_block_size
        // must be <= max_block_size"). The loader door speaks before any
        // Config is minted on its route; this gate is the last line of
        // defense behind it — hand-built callers (Phpdup.php, tests, serve)
        // and every derived instance effectiveFor() materializes pass
        // through here, so an impossible window can never exist as a value
        // object regardless of which door composed it.
        if ($minBlockSize > $maxBlockSize) {
            throw new \InvalidArgumentException("min_block_size must be <= max_block_size (got $minBlockSize > $maxBlockSize — the window admits no block)");
        }
        // E-27 (once-171): the LAYERED window door. ConfigLoader pairs
        // min/max only within one file's data, so a root layer and a deeper
        // .phpdup.json can compose an impossible window every individual
        // layer survives (root min 50, subdir max 10). Left unchecked, the
        // dead pair materializes inside effectiveFor()'s per-file worker
        // leg, where a throw launders into a counted parse-failure row and
        // the subtree yields zero blocks in near-silence. So the census
        // runs HERE, on the root construction, in the master process: it
        // replays the exact chain fold effectiveFor performs (prefix
        // match, strlen-ascending, deeper wins — see that method; the
        // probe over every map key reproduces every group identity a real
        // file can see: a file's chain equals the chain of the deepest
        // override dir containing it, and files matching no layer ride the
        // root scalars, covered by the pair gate above) and refuses through
        // the same InvalidArgumentException family, so the misfeed rides
        // Command's exit-2 door ('phpdup: ' + message) BEFORE any worker
        // spawns. Derived instances never re-run it: withOverrides() hands
        // the derived config a TERMINAL (empty) map, which both ends the
        // bogus double-merge class (a derived base re-censused under a
        // sibling chain would flag windows no real file ever sees) and
        // makes effectiveFor on a derived config the correct empty-map
        // no-op.
        if ($perDirectoryOverrides !== []) {
            // Faithful to effectiveFor()'s match rule, which folds an
            // empty-string key into EVERY file's chain (guard `$dir === ''`
            // at the top of that match): a '' layer rides first (shortest
            // strlen, deepest layers win over it), so it narrows the base
            // every probe shares — and a ''-only impossibility survives the
            // root-scalar pair gate, thus gets its own check here.
            $baseMin = $minBlockSize;
            $baseMax = $maxBlockSize;
            if (array_key_exists('', $perDirectoryOverrides)) {
                $global = $perDirectoryOverrides[''];
                if (isset($global['min_block_size'])) {
                    $baseMin = (int) $global['min_block_size'];
                }
                if (isset($global['max_block_size'])) {
                    $baseMax = (int) $global['max_block_size'];
                }
                if ($baseMin > $baseMax) {
                    throw new \InvalidArgumentException("min_block_size must be <= max_block_size in the global '' override layer (composed $baseMin > $baseMax — the layered window admits no block)");
                }
            }
            foreach (array_keys($perDirectoryOverrides) as $probeDir) {
                if ($probeDir === '') {
                    continue; // its effect rides every chain via the base above
                }
                $chain = [];
                foreach ($perDirectoryOverrides as $layer => $layerData) {
                    if ($layer !== '' && ($probeDir === $layer || str_starts_with($probeDir, $layer . '/'))) {
                        $chain[$layer] = $layerData;
                    }
                }
                if ($chain === []) {
                    continue; // unmatched key: its own files ride the pair gate above (with the '' base folded)
                }
                uksort($chain, static fn(string $a, string $b) => strlen($a) <=> strlen($b));
                $chainMin = $baseMin;
                $chainMax = $baseMax;
                foreach ($chain as $layerData) {
                    if (isset($layerData['min_block_size'])) {
                        $chainMin = (int) $layerData['min_block_size'];
                    }
                    if (isset($layerData['max_block_size'])) {
                        $chainMax = (int) $layerData['max_block_size'];
                    }
                }
                if ($chainMin > $chainMax) {
                    throw new \InvalidArgumentException("min_block_size must be <= max_block_size in the override chain for $probeDir (composed $chainMin > $chainMax — the layered window admits no block)");
                }
            }
        }
        // Validate the sort spec eagerly so misconfigured CLI/config calls
        // fail at load time instead of inside the Ranker.
        \Phpdup\Reporting\ClusterSort::parse($sort);
        if (!in_array($tedWeights, \Phpdup\Similarity\EditCostModel::MODELS, true)) {
            throw new \InvalidArgumentException(
                "ted_weights must be one of " . implode('|', \Phpdup\Similarity\EditCostModel::MODELS)
            );
        }
        if (!in_array($scorer, ['default', 'ir', 'behavioural'], true)) {
            throw new \InvalidArgumentException("scorer must be one of default|ir|behavioural, got: $scorer");
        }
        if (!in_array($fingerprintIdMode, self::FINGERPRINT_ID_MODES, true)) {
            throw new \InvalidArgumentException(
                "fingerprint_id_mode must be one of " . implode('|', self::FINGERPRINT_ID_MODES)
                . ", got: $fingerprintIdMode"
            );
        }
        if (!is_finite($irThreshold) || $irThreshold < 0 || $irThreshold > 1) {
            throw new \InvalidArgumentException("ir_threshold out of range (must be a finite number in [0, 1], got " . var_export($irThreshold, true) . ')');
        }
        if (!is_finite($mlPairThreshold) || $mlPairThreshold < 0 || $mlPairThreshold > 1) {
            throw new \InvalidArgumentException("ml_pair_threshold out of range (must be a finite number in [0, 1], got " . var_export($mlPairThreshold, true) . ')');
        }
        if ($candidateBudget < 0) {
            throw new \InvalidArgumentException("candidate_budget must be >= 0 (0 = unlimited pair generation)");
        }
        if (!in_array($scoreMode, self::SCORE_MODES, true)) {
            throw new \InvalidArgumentException(
                "score_mode must be one of " . implode('|', self::SCORE_MODES) . ", got: $scoreMode"
            );
        }
        if ($scope === '') {
            throw new \InvalidArgumentException("scope must be a non-empty string (use 'all' to disable filtering)");
        }
        if ($maxTedSize < 1) {
            throw new \InvalidArgumentException("max_ted_size must be >= 1 (0 or negative would gate every pair)");
        }
        if (!is_finite($maxHoleCoverage) || $maxHoleCoverage < 0 || $maxHoleCoverage > 1) {
            throw new \InvalidArgumentException("max_hole_coverage must be a finite number within 0..1 (got " . var_export($maxHoleCoverage, true) . ')');
        }
        if ($mlPairUrl !== '') {
            // once-S54: shape-only admission, zero resolver calls — the
            // old shared-gate check turned construction (and every CLI
            // validation of an attacker-supplied URL) into a blocking
            // DNS lookup. Refusals name the refused space + the opt-in.
            $mlPairRefusal = \Phpdup\Ml\MlPairClient::pairUrlAdmissionError(
                rtrim($mlPairUrl, '/') . '/score-pair',
                $mlPairAllowPrivate,
            );
            if ($mlPairRefusal !== null) {
                throw new \InvalidArgumentException("$mlPairRefusal (url: $mlPairUrl)");
            }
        }
        if ($llmUrl !== '') {
            // Item 8.2: the same shape-only admission door as ml_pair_url
            // (zero resolver calls at config time), reached through
            // LlmClient::urlAdmissionError so every message speaks the
            // llm_* key names. Refusals name the space + the opt-in.
            $llmRefusal = \Phpdup\Ml\LlmClient::urlAdmissionError($llmUrl, $llmAllowPrivate);
            if ($llmRefusal !== null) {
                throw new \InvalidArgumentException("$llmRefusal (url: $llmUrl)");
            }
        }
        if ($llmMaxFindings < 1 || $llmMaxFindings > 1000) {
            throw new \InvalidArgumentException("llm_max_findings must be within 1..1000 (got $llmMaxFindings)");
        }
        if ($idiomMining && !\in_array(\Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND, $allowedKinds, true)) {
            // Item 3.1 substrate precondition, stated once HERE so every
            // route (CLI, config file, library, serve) fails the same way:
            // the miner enumerates the statement lists the extractor
            // captures, and that capture is gated on the explicit
            // 'fragment' kind (the empty all-default roster does not mine).
            // An armed census over a non-mining roster is a quiet zero,
            // and a quiet zero is exactly what the demand gate exists to
            // prevent.
            throw new \InvalidArgumentException(
                'idiom_mining requires "kinds" to explicitly include "fragment": the idiom miner rides the '
                . "fragment-gated statement-list capture, and the default (empty) kinds roster deliberately "
                . 'excludes fragment. Add "fragment" to kinds, or leave idiom_mining off.'
            );
        }
        if ($helperAdoption && !$idiomMining) {
            // Item 3.2 substrate precondition: the adoption summary is a
            // re-query of the 3.1 idiom census (one shared miner, §5c).
            // Without idiom_mining there is no census to look up, and a
            // silently empty adoption ledger is the quiet-zero misfeed
            // the demand gates exist to refuse.
            throw new \InvalidArgumentException(
                'helper_adoption requires idiom_mining: helper re-implementation lookup rides the '
                . 'mined idiom census (the §5c shared-substrate rule — no second miner is minted). '
                . 'Turn idiom_mining on, or leave helper_adoption off.'
            );
        }
        if ($callSequence && !$idiomMining) {
            // Item 3.5 substrate precondition, mirroring the 3.2 door:
            // the 'calls' flavor rides the SAME fragment-gated statement-
            // list capture the idiom census mines (the worker's one
            // mining loop; §5c forbids a second walker). Arming call
            // sequences without idiom_mining would emit rows for no
            // consumer to ingest through the armed store-bypass posture —
            // the same quiet-zero misfeed the census gates refuse.
            throw new \InvalidArgumentException(
                'call_sequence requires idiom_mining: ordered call-sequence mining rides the same '
                . 'fragment-gated statement-list capture and the same armed-run store posture as the '
                . 'idiom census (§5c one-walker law — no second miner is minted). '
                . 'Turn idiom_mining on, or leave call_sequence off.'
            );
        }
        if ($failOnImpact < 0) {
            throw new \InvalidArgumentException("fail_on_impact must be >= 0");
        }
        if ($maxClusters < 0) {
            throw new \InvalidArgumentException("max_clusters must be >= 0");
        }
        if ($historyWindowMonths < 1) {
            throw new \InvalidArgumentException("history_window_months must be >= 1 (a zero or negative window would gate every history verdict)");
        }
        if ($maxFileSize < 1) {
            // shell-S45: last-resort backstop behind ConfigLoader's
            // coercion door; a ceiling that admits nothing is a typo, not
            // an operator stance, and it must halt the run at load time.
            throw new \InvalidArgumentException("max_file_size must be >= 1 (0 or negative would refuse every scanned file)");
        }
        if ($applyDir !== null) {
            if (trim($applyDir) === '') {
                // once-S199: a blank/whitespace apply directory is a typo,
                // never a posture — the honest silence for the default is
                // an ABSENT key (null), not the empty string.
                throw new \InvalidArgumentException(
                    "apply_dir must not be blank (a whitespace-only apply directory is a typo, never a posture — omit the key to keep ./refactored)"
                );
            }
            // once-S199: the S09/S10 boundary doctrine — the same family
            // grammar ControlText::reject speaks at the audit-path and
            // member-file venues, carried by the parts so the Config lead
            // is NOT doubled (Command's exit-2 door prints 'phpdup: ' +
            // this message; reject's own 'phpdup: ' belongs to direct-echo
            // catchers like AuditCommand).
            $forgeByte = \Phpdup\Util\ControlText::firstForgeByte($applyDir);
            if ($forgeByte !== null) {
                throw new \InvalidArgumentException(sprintf(
                    'Config refused to embed the apply directory path containing a %s: %s — such a value forges stream lines in the generated artifact (apply summary row, refusal echo, patch header). Rename the directory or pass a clean path.',
                    \Phpdup\Util\ControlText::forgeByteName($forgeByte),
                    \Phpdup\Util\ControlText::visible($applyDir),
                ));
            }
        }

        // once-S189 C1 (phar stat asymmetry): join a user-relative cache_dir
        // onto the REAL process cwd at this ONE materialization point, after
        // every guard above has run against the user's raw spelling (433c2f1
        // refusal-venue law — nothing here forks or re-runs those screens).
        // Absolute values and the '' disabled sentinel pass through
        // byte-identical via UserPath, so non-phar semantics are preserved.
        $this->cacheDir = \Phpdup\Util\UserPath::toAbsolute($cacheDir);
    }

    /**
     * E-20 — THE single cache-key venue. Every setting that can change
     * analysis output is classified HERE, once: into the extraction
     * segment (fields that shape what a cached per-file Block snapshot
     * carries), the clustering segment (fields that shape which pairs
     * are scored and how cluster sets are minted), or the excluded
     * roster (report-side/posture/workflow knobs with a reason stated
     * on tests/Unit/Cli/CacheKeyParityBeltTest.php). Before E-20 the
     * two stores hand-rolled their own field lists inside the stages
     * and drifted: `max_file_size` (consumed by ScanningStage as the
     * FileScanner admission ceiling), `exclude` and
     * `max_document_frequency` (consumed on the armed token-tier harvest
     * leg via TextRunHarvester::effectiveDfCap) changed WHICH files and
     * blocks reach the IndexStore without moving its key — a config
     * change silently replayed stale cache. The parity belt enumerates
     * every public Config property against these rosters, flips each one
     * through the real constructors, and reddens on any new knob nobody
     * classified or binding any excluded knob.
     *
     * Key-namespace discipline (fingerprintIdMode precedent, held since
     * shell-S16/shell-027/once-026): binding a field here is a key-
     * namespace change only — no PARSER_VERSION bump; a flip invalidates
     * warm .idx trees and .cluster snapshots exactly once, the stores
     * miss cleanly at the header gate (shell-S18 posture) and recompute.
     * The three bindings E-20 adds (exclude, max_file_size,
     * max_document_frequency-extraction) deliberately bust every
     * existing warm cache once on upgrade — disclosed in the landing
     * commit body per D3.
     */
    public function cacheFingerprintExtraction(): string
    {
        return sha1(serialize([
            // Extraction shape: which blocks a file yields and what their
            // canonical/fingerprint forms carry (mirrors the roster
            // PreprocessStage::indexStoreConfigKey hand-rolled until E-20).
            $this->minBlockSize,
            $this->maxBlockSize,
            $this->normalizationMode,
            $this->ngramSize,
            // db_aware / trinity_collapse / the custom DB symbol maps
            // structurally rewrite the canonical AST before hashing.
            $this->dbAware,
            $this->trinityCollapse,
            $this->dbSymbolsMethods,
            $this->dbSymbolsFunctions,
            // Scorer mode decides whether IR token bags are pre-computed;
            // the id mode rewrites every stored bag key; the kind set
            // changes which blocks exist at all; the window posture
            // decides whether oversized bodies contribute 'window'
            // species; honor_gitignore decides which files reach the
            // store at all. Each bound per the item-1.x/5.2 law texts
            // this venue inherits from the stage method.
            $this->scorer,
            $this->fingerprintIdMode,
            $this->allowedKinds,
            $this->windowOversized,
            $this->honorGitignore,
            // Census flavors mint mined rows beside stored blocks; the
            // armed-run store-bypass is the correctness belt, these
            // bindings the prophylactic second one (MINE-D/E doctrine).
            $this->idiomMining,
            $this->callSequence,
            $this->literalCensus,
            // --low-memory rewrites the n-gram bag species (CompactNgramBag
            // vs 64-bit-hex) carried by every stored Block.
            $this->lowMemory,
            // The plugin list feeds every visit() before hashing; the
            // per-directory map rewrites what effectiveFor() derives for
            // whole subtrees — the exact misfeed file_hash cannot see
            // (once-026 / ENGINE-CONV-04).
            $this->normalizationPlugins,
            $this->perDirectoryOverrides,
            // E-20 (the named defect): the exclude list decides which
            // files the walk admits — membership, not content — so it
            // rides the honorGitignore doctrine prophylactically.
            $this->exclude,
            // E-20 (THE fix): max_file_size is consumed by ScanningStage
            // as the FileScanner admission ceiling. A ceiling change
            // adds or removes whole files from the store; unbound, a
            // raised ceiling replayed the OLD snapshot set (the shrunken
            // walk) with no error — the silence this venue exists to end.
            $this->maxFileSize,
            // E-20: max_document_frequency rewrites the token tier's
            // seeding screen (PreprocessStage roster-S56 ->
            // TextRunHarvester::effectiveDfCap), so an armed text-kind
            // run harvests different blocks per df cap. The pair-
            // generation leg already moved the cluster key through this
            // venue's nesting; the extraction leg was the open half.
            $this->maxDocumentFrequency,
        ]));
    }

    /**
     * E-20 — the clustering segment of the single cache-key venue:
     * fields that shape which pairs enter scoring, which verdicts they
     * get, and how the set is split. Store-local additions (the
     * exact-only posture and the medoid-ball split constants) ride
     * ClusterStage::cacheConfigKey, which consumes cacheFingerprint().
     */
    public function cacheFingerprintClustering(): string
    {
        return sha1(serialize([
            $this->similarityThreshold,
            $this->treeThreshold,
            $this->optionalBlocksEnabled,
            $this->optionalBlocksContainment,
            $this->optionalBlocksMinOverlap,
            $this->optionalBlocksMaxPerCluster,
            $this->optionalBlocksMinSegmentLength,
            // lazy_ast decides whether Block::$ast is null when clusters
            // are cached (RefactorStage load/misfeed law).
            $this->lazyAst,
            // The TED cap gates which jaccard-passing pairs get a real
            // APTED verdict, and the cost model rescales every verdict;
            // the IR tier and ML-pair oracle swap the verdict engine
            // itself (item-1.2 / shell-004 / shell-019 law texts).
            $this->maxTedSize,
            $this->tedWeights,
            $this->irThreshold,
            $this->mlPairUrl,
            $this->mlPairThreshold,
            // --symbols and --lsh-tier change WHICH pairs enter scoring
            // (prophylactic key-namespace bindings, once-026/S163).
            $this->symbolsForced,
            $this->lshTier,
            // E-20 closes three one-sided bindings:
            // ml_pair_allow_private selects the oracle's reachable
            // address space — the endpoint that shaped every cached
            // edge verdict genuinely differs across it;
            // paths are baked into cached Cluster payloads through
            // FindingId::forMembers scan roots (the v4 PARSER_VERSION
            // lesson — ids embedded in a snapshot are root-relative);
            // candidate_budget is the operator's pair-generation guard:
            // replaying a snapshot computed across a different budget
            // hides the halt the operator asked for, so a budget change
            // re-computes (churn disclosed; the guard binds live work).
            $this->mlPairAllowPrivate,
            $this->paths,
            $this->candidateBudget,
        ]));
    }

    /**
     * E-20 — the composed cache fingerprint: extraction and clustering
     * segments in one opaque digest, the identity a warm analysis result
     * must match before any cached verdict replays. ClusterStage nests
     * this with its store-local posture; consumers that key on the whole
     * pipeline result use it directly.
     */
    public function cacheFingerprint(): string
    {
        return sha1(serialize([
            $this->cacheFingerprintExtraction(),
            $this->cacheFingerprintClustering(),
        ]));
    }

    /**
     * True when the similarity fingerprints (n-gram bag AND TED labels)
     * run un-numbered — the single conversion point from the string knob
     * to the boolean constructors of NgramFingerprint / TreeEditDistance.
     */
    public function fingerprintIdsUnnumbered(): bool
    {
        return $this->fingerprintIdMode === self::FINGERPRINT_ID_UNNUMBERED;
    }

    /**
     * Item 7.1: is the native token tier armed? True exactly when the kind
     * roster explicitly names 'text' (--kinds text or config "kinds":
     * ["text"]). The empty roster means "all DEFAULT kinds" and
     * deliberately does NOT arm the tier: 'text' joins script/fragment/
     * class/html_script as never-implicit-at-mint, so every default run —
     * and every golden — is byte-identical to the pre-7.1 posture.
     *
     * Arming widens the scanner gate (this predicate is read once in
     * ScanningStage to hand LangProfiles' extensions to FileScanner) and
     * runs the PreprocessStage harvest. It is a ROOT-config decision: the
     * scanner gate precedes every subtree, so per-directory overrides
     * naming 'text' are refused at load time (ConfigLoader), mirroring the
     * idiom_mining invariant style.
     */
    public function tokenTierArmed(): bool
    {
        return \in_array(\Phpdup\Extraction\BlockExtractor::TEXT_KIND, $this->allowedKinds, true);
    }

    /** @param list<string> $paths */
    public static function defaults(array $paths): self
    {
        // 7.2(a): *.tpl.php is deliberately NOT excluded any more — PHP code
        // inside template-suffixed files is real duplicate surface and must
        // be scanned by default. Plain *.tpl and every other non-PHP
        // extension stays invisible to the DEFAULT walk: item 7.1 shipped
        // the answer as a demand-gated token tier — name 'text' in the kind
        // roster (--kinds text / config "kinds") to widen the scanner gate
        // to LangProfiles' languages and harvest lexical clone runs. The
        // old "owner-gated scanner widening" park (plan §6 #6) is lifted;
        // the tier is opt-in, so the default posture here is unchanged.
        //
        // 5.2: the generic build/vendor-style dirs are promoted to `**`/x/**
        // (any depth) now that FileScanner's glob compiler is segment-safe.
        // The old root-anchored `vendor/**` missed nested per-package vendor
        // trees entirely (phlix measured 57,120 vs 1,727 files); the old
        // `**` → `.*` compiler had made a deep pattern unusable because it
        // over-matched `myvendor/`. With both halves fixed, deep is strictly
        // more correct. `"exclude_reset": true` is the documented opt-out.
        return new self(
            paths: $paths,
            exclude: [
                '**/vendor/**', '**/node_modules/**', '**/logs/**', '**/cache/**',
                '**/storage/**', '**/build/**', '**/dist/**',
                '**/.phpdup-cache/**', '**/phpdup-report/**',
            ],
        );
    }

    /**
     * shell-035 memo: derived Configs keyed by MATCHED-GROUP IDENTITY —
     * the length-sorted list of override keys effectiveFor() matched for
     * a path. Every file whose chain resolves to the same group reuses
     * one derived instance, so the 60-field withOverrides() rebuild runs
     * once per distinct group per process instead of once per file
     * (measured ~2ms/file on the real repo before this memo existed).
     *
     * Keyed by the group itself, not by directory, so the match set stays
     * a per-path computation exactly as before: even a degenerate
     * file-shaped override key (impossible from discovery, only from a
     * hand-built Config) gets its own group and can never bleed into its
     * directory siblings. Group strings join keys with NUL, which cannot
     * appear in a path key, so no two groups can alias.
     *
     * @var array<string, self>
     */
    private array $effectiveMemo = [];

    /**
     * Build the effective Config for a given file path by overlaying any
     * per-directory `.phpdup.json` overrides whose directory is an
     * ancestor of $filePath. Deeper overrides win over shallower ones —
     * except the list-valued `exclude`, which APPENDS along the chain
     * (item 5.2; `"exclude_reset": true` is the documented opt-out).
     *
     * Falls back to $this when there are no per-directory overrides
     * (the common case), so callers can call this unconditionally and
     * pay no cost when the feature is unused.
     *
     * Memoized per matched group (shell-035): the hot callers (the
     * forked PreprocessWorker and BlockAstLoader::normalizerFor) ask per
     * file, and consecutive files overwhelmingly share one group — the
     * memo turns those repeats into an O(1) instance reuse with zero
     * behavior delta (derived Configs are pure functions of the group,
     * so a reused instance is value-identical to a rebuilt one).
     */
    public function effectiveFor(string $filePath): self
    {
        if ($this->perDirectoryOverrides === []) {
            return $this;
        }
        $real = realpath($filePath);
        $abs  = $real !== false ? $real : $filePath;

        // Pick all overrides whose key is a path prefix of $abs, then
        // merge them shortest-first so deeper keys overwrite shallower.
        $matches = [];
        foreach ($this->perDirectoryOverrides as $dir => $overrides) {
            if ($dir === '' || $abs === $dir || str_starts_with($abs, $dir . '/')) {
                $matches[$dir] = $overrides;
            }
        }
        if ($matches === []) {
            return $this;
        }
        uksort($matches, static fn(string $a, string $b) => strlen($a) <=> strlen($b));

        // shell-035: the sorted key list IS the group identity — PHP 8's
        // stable sort makes it deterministic per match set, so every file
        // in the group takes the identical cache slot.
        $groupKey = implode("\0", array_keys($matches));
        $memo = $this->effectiveMemo[$groupKey] ?? null;
        if ($memo !== null) {
            return $memo;
        }

        $merged = [];
        foreach ($matches as $overrides) {
            $resetHere = (bool)($overrides['exclude_reset'] ?? false);
            if ($resetHere) {
                // Item 5.2: a layer that resets discards BOTH the root list
                // (sticky flag, consumed by mergeExclude below) and anything
                // its ancestors accumulated so far. A later `false` cannot
                // un-reset — the opt-out is one-way per chain.
                if (isset($merged['exclude']) && is_array($merged['exclude'])) {
                    $merged['exclude'] = [];
                }
                $merged['exclude_reset'] = true;
            }
            foreach ($overrides as $k => $v) {
                if ($k === 'exclude_reset') {
                    continue; // handled layer-by-layer above
                }
                if ($k === 'exclude' && is_array($v) && is_array($merged['exclude'] ?? null)) {
                    // `exclude` is the one list-valued key that ACCUMULATES
                    // downward instead of per-key-overwriting: a deeper
                    // .phpdup.json APPENDS to its ancestors' excludes (same
                    // append posture as db_symbols_* in withOverrides()).
                    $merged['exclude'] = array_merge($merged['exclude'], $v);
                } else {
                    $merged[$k] = $v;
                }
            }
        }
        $derived = $this->withOverrides($merged);
        $this->effectiveMemo[$groupKey] = $derived;
        return $derived;
    }

    /**
     * Build a new Config that copies $this but replaces only the keys
     * named in $overrides. Admission is not consumption: a key that
     * ConfigLoader::shapeOverrides() maps but this method does not
     * consume falls back to its root value. The emitted-vs-consumed delta
     * is pinned by tests/Unit/Cli/PerDirOverrideBeltTest.php; every
     * currently non-consumed emitted key sits in that test's BANKED
     * allowlist under owner-gate R8 (ft-r2 M-1). New admitted keys must be
     * consumed here or consciously banked there — never silently ignored.
     *
     * The converse direction is programmatic-only by design: shell-S22
     * (shell-026) dropped the path/ref-bearing family (baseline,
     * baseline_out, diff_base, debug_log) from the per-directory admit
     * list, so their isset() legs below can no longer be reached through
     * discovery — per-file derived configs never carry a subtree-chosen
     * write target. They survive for hand-built callers, joining the
     * consumed-but-not-admitted shape already occupied by db_aware,
     * scorer and apply.
     *
     * shell-S34 (php-dup-finder-shell-034): the numeric legs pass their
     * override values RAW — Config's typed constructor params plus the
     * range gates in the ctor body are the single refusal door, the
     * existing backstop the plan notes name as preferred. The old blind
     * `(int)`/`(float)` casts laundered loader-shaped strings: `'banana'`
     * silently became `0` (which for candidate_budget means UNLIMITED
     * pair generation), and a decimal truncated. Native int/float values
     * ride through exactly as before (an int into a float param still
     * widens); anything the declared type does not accept — numeric
     * strings included — now raises a loud TypeError at construction.
     * The CLI/config-file leg never reaches this door with raw strings:
     * the ConfigLoader NUMERIC_KEYS boundary parses argv values into
     * declared types upstream, and that tier is untouched.
     *
     * @param array<string, mixed> $overrides
     */
    public function withOverrides(array $overrides): self
    {
        return new self(
            paths:                          $this->paths,
            exclude:                        self::mergeExclude($this->exclude, $overrides),
            minBlockSize:                   isset($overrides['min_block_size'])      ? $overrides['min_block_size']           : $this->minBlockSize,
            maxBlockSize:                   isset($overrides['max_block_size'])      ? $overrides['max_block_size']           : $this->maxBlockSize,
            normalizationMode:              isset($overrides['normalization_mode'])  ? (string)$overrides['normalization_mode']: $this->normalizationMode,
            similarityThreshold:            isset($overrides['similarity_threshold'])? $overrides['similarity_threshold']       : $this->similarityThreshold,
            treeThreshold:                  isset($overrides['tree_threshold'])      ? $overrides['tree_threshold']          : $this->treeThreshold,
            minClusterImpact:               isset($overrides['min_cluster_impact'])  ? $overrides['min_cluster_impact']       : $this->minClusterImpact,
            maxDocumentFrequency:           isset($overrides['max_df'])              ? $overrides['max_df']                   : $this->maxDocumentFrequency,
            ngramSize:                      isset($overrides['ngram_size'])          ? $overrides['ngram_size']               : $this->ngramSize,
            // Root-only by design (item 1.1): per-directory files that
            // carry fingerprint_id_mode are refused at discovery time, so
            // this knob never arrives through $overrides — it is copied,
            // never replaced. Mixed modes across dirs would poison the
            // shared bag/TED tier comparisons and warm caches.
            fingerprintIdMode:              $this->fingerprintIdMode,
            cacheDir:                       $this->cacheDir,
            parallelism:                    $this->parallelism,
            htmlReportDir:                  $this->htmlReportDir,
            jsonReportFile:                 $this->jsonReportFile,
            workers:                        $this->workers,
            incremental:                    $this->incremental,
            lazyAst:                        $this->lazyAst,
            allowedKinds:                   array_key_exists('allowed_kinds', $overrides) ? $overrides['allowed_kinds'] : $this->allowedKinds,
            optionalBlocksEnabled:          $this->optionalBlocksEnabled,
            optionalBlocksContainment:      $this->optionalBlocksContainment,
            optionalBlocksMinOverlap:       $this->optionalBlocksMinOverlap,
            optionalBlocksMaxPerCluster:    $this->optionalBlocksMaxPerCluster,
            optionalBlocksMinSegmentLength: $this->optionalBlocksMinSegmentLength,
            sort:                           $this->sort,
            tedWeights:                     $this->tedWeights,
            normalizationPlugins:           $this->normalizationPlugins,
            // E-27: the derived instance is TERMINAL for the layered map.
            // effectiveFor() has already folded every matching chain into
            // $overrides, so re-threading the root map would let a second
            // derivation double-merge a sibling chain onto an already-
            // merged base — flagging (and, for append-keys, doubling)
            // windows no real file ever sees. The empty map also makes
            // effectiveFor() on a derived config the correct no-op (its
            // early return hands back the same instance), and it keeps the
            // root-only E-27 census from ever re-running on a moved base.
            // The root config keeps the full map (ConfigLoader threads it
            // through the constructor directly); ScanningStage/ConfigLoader
            // read only the root's copy, and the cache fingerprint hashes
            // the root's copy — zero key-namespace change.
            perDirectoryOverrides:          [],
            dbAware:                        isset($overrides['db_aware'])         ? (bool)$overrides['db_aware']         : $this->dbAware,
            trinityCollapse:                isset($overrides['trinity_collapse']) ? (bool)$overrides['trinity_collapse'] : $this->trinityCollapse,
            dbSymbolsMethods:               isset($overrides['db_symbols_methods'])
                ? array_merge($this->dbSymbolsMethods, $overrides['db_symbols_methods'])
                : $this->dbSymbolsMethods,
            dbSymbolsFunctions:             isset($overrides['db_symbols_functions'])
                ? array_merge($this->dbSymbolsFunctions, $overrides['db_symbols_functions'])
                : $this->dbSymbolsFunctions,
            scorer:                         isset($overrides['scorer']) ? (string)$overrides['scorer']     : $this->scorer,
            irThreshold:                    isset($overrides['ir_threshold']) ? $overrides['ir_threshold'] : $this->irThreshold,
            mlPairUrl:                      isset($overrides['ml_pair_url']) ? (string)$overrides['ml_pair_url']  : $this->mlPairUrl,
            mlPairThreshold:                isset($overrides['ml_pair_threshold']) ? $overrides['ml_pair_threshold'] : $this->mlPairThreshold,
            // once-S54: root-level opt-in; hand-built callers (pipeline /
            // serve) thread it here, per-directory routes never admit it.
            mlPairAllowPrivate:             isset($overrides['ml_pair_allow_private']) ? (bool)$overrides['ml_pair_allow_private'] : $this->mlPairAllowPrivate,
            // Item 8.2: the llm_* family rides the same root-level thread —
            // discovery refuses all four keys per-directory, so these legs
            // only ever move a ROOT posture across a programmatic fold.
            llmUrl:                         isset($overrides['llm_url']) ? (string)$overrides['llm_url'] : $this->llmUrl,
            llmModel:                       isset($overrides['llm_model']) ? (string)$overrides['llm_model'] : $this->llmModel,
            llmMaxFindings:                 isset($overrides['llm_max_findings']) ? $overrides['llm_max_findings'] : $this->llmMaxFindings,
            llmAllowPrivate:                isset($overrides['llm_allow_private']) ? (bool)$overrides['llm_allow_private'] : $this->llmAllowPrivate,
            // shell-S22 (shell-026): debug_log, baseline, baseline_out and
            // diff_base are ROOT-ONLY on the per-directory route — discovery
            // refuses them in any .phpdup.json and shapeOverrides() no longer
            // admits them, so a per-file derived Config can never receive a
            // subtree-chosen write target. The isset() legs below survive for
            // hand-built callers only (pipeline tests and the serve/watch
            // payload construct configs programmatically), the same
            // consumed-but-not-admitted shape as db_aware / scorer / apply.
            debugLog:                       isset($overrides['debug_log']) ? (string)$overrides['debug_log'] : $this->debugLog,
            lowMemory:                      isset($overrides['low_memory']) ? (bool)$overrides['low_memory'] : $this->lowMemory,
            failOnImpact:                   isset($overrides['fail_on_impact']) ? $overrides['fail_on_impact'] : $this->failOnImpact,
            maxClusters:                    isset($overrides['max_clusters']) ? $overrides['max_clusters'] : $this->maxClusters,
            baselineFile:                    isset($overrides['baseline']) ? (string)$overrides['baseline'] : $this->baselineFile,
            baselineOutFile:                 isset($overrides['baseline_out']) ? (string)$overrides['baseline_out'] : $this->baselineOutFile,
            diffBase:                        isset($overrides['diff_base']) ? (string)$overrides['diff_base'] : $this->diffBase,
            apply:                           isset($overrides['apply']) ? (bool)$overrides['apply'] : $this->apply,
            // once-S199: sibling of the apply leg above (root-only key, so
            // per-directory payloads never carry it; this arm keeps the
            // programmatic/CLI-dict shape identical to 'apply').
            applyDir:                        isset($overrides['apply_dir']) ? (string)$overrides['apply_dir'] : $this->applyDir,
            candidateBudget:                 isset($overrides['candidate_budget']) ? $overrides['candidate_budget'] : $this->candidateBudget,
            // Item 5.1: report-level knobs, copied — never replaced —
            // per-directory. A scope filter or score stance is a fact
            // about the ONE final report; letting per-dir files vary it
            // would make one run answer to many scopes. Not admitted by
            // shapeOverrides() at all (same posture as cache_dir /
            // parallelism / workers), so a per-directory file carrying
            // these keys drops them silently at the shape step.
            scope:                           $this->scope,
            scoreMode:                       $this->scoreMode,
            // Item 1.2: root-only by design — per-directory files carrying
            // max_ted_size are refused at discovery (a pair spans two dirs, so
            // a per-dir cap is ambiguous — same silent-misfeed class as
            // fingerprint_id_mode). Copied, never replaced.
            maxTedSize:                      $this->maxTedSize,
            // Items 1.2 + 0.6: root-only, copied — never replaced — per-
            // directory (a per-dir window posture would mint two block
            // species from one cluster pool — same silent-misfeed class as
            // max_ted_size; refused at discovery in
            // ConfigLoader::discoverPerDirectoryOverrides()).
            windowOversized:                 $this->windowOversized,
            honorGitignore:                  $this->honorGitignore,
            // Item 5.4: root-only, copied — never replaced — per-directory
            // (same silent-misfeed class as max_ted_size; refused at
            // discovery in ConfigLoader::discoverPerDirectoryOverrides()).
            maxHoleCoverage:                 $this->maxHoleCoverage,
            // Item 0.5 (F3): root-only, copied — a candidate pair spans two
            // directories, so a per-directory filter stance is ambiguous
            // (same class as max_ted_size / candidate_budget; refused at
            // discovery). The one enumeration stream must carry one stance.
            candidateMassFilter:             $this->candidateMassFilter,
            // Item 3.1 ingestion: root-only, copied — never replaced — per-
            // directory (one census per run: a subtree flip would mint rows
            // for some files and silently skip others; refused at discovery
            // in ConfigLoader::discoverPerDirectoryOverrides()).
            idiomMining:                     $this->idiomMining,
            // item 4.1: root-only vocabulary — copied, never replaced,
            // per-directory (refused at discovery; the report-level stance
            // family, same posture as scope/score_mode/accepted).
            driftVocabulary:                 $this->driftVocabulary,
            // Item 3.4: root-only, copied — pairs span directories, one
            // forced-symbol index per run (refused per-directory).
            symbolsForced:                   $this->symbolsForced,
            // Item 3.2 adoption: root-only, copied — never replaced —
            // per-directory (one adoption ledger per run; the knob is
            // refused at discovery in ConfigLoader::REFUSED_PER_DIRECTORY).
            helperAdoption:                  $this->helperAdoption,
            // item 4.2: root-only git correlation stance — copied, never
            // replaced, per-directory (history answers for a whole report;
            // refused at discovery, same posture as idiom_mining/scope).
            history:                         $this->history,
            historyWindowMonths:             $this->historyWindowMonths,
            // Item 3.5: root-only, copied — one call-sequence ledger per
            // run (refused at discovery in ConfigLoader::REFUSED_PER_DIRECTORY).
            callSequence:                    $this->callSequence,
            // Item 3.3: root-only, copied — one literal census per run
            // (refused at discovery, same refused family).
            literalCensus:                   $this->literalCensus,
            // Item 2.2: root-only, copied — never replaced — per-directory
            // (one rollup census per run; refused at discovery in
            // ConfigLoader::discoverPerDirectoryOverrides()).
            corpusRollups:                   $this->corpusRollups,
            // Item 6.4: root-only, copied — never replaced — per-directory
            // (one theming pass per run; refused at discovery in
            // ConfigLoader::discoverPerDirectoryOverrides()).
            themes:                          $this->themes,
            // Item 5.1: root-only, copied — never replaced — per-directory
            // (one scope census per run; refused at discovery in
            // ConfigLoader::discoverPerDirectoryOverrides()).
            scopeLabels:                     $this->scopeLabels,
            // once-S163: root-only, copied — never replaced — per-directory
            // (the candidate pair space is global; refused at discovery in
            // ConfigLoader::discoverPerDirectoryOverrides()).
            lshTier:                         $this->lshTier,
            // shell-S45: root-only, copied — never replaced — per-directory.
            // The ceiling governs the walk that discovers the subtree files,
            // so a per-directory value could not bind its own discovery;
            // refused at discovery like the candidate/report stance family.
            maxFileSize:                     $this->maxFileSize,
        );
    }

    /**
     * Copy of $this with `normalizationPlugins` replaced by
     * $normalizationPlugins — every other field carried verbatim.
     *
     * shell-S33 (php-dup-finder-shell-033): the once-S66 degraded-run seam
     * lived in Command as a constructor-reflection walk that read
     * `$config->{$name}` for every param and splatted `new Config(...$args)`.
     * That trusted the whole constructor surface to be public promoted
     * properties — assumed, never asserted — stayed invisible to
     * phpstan/psalm, and could raw
     * TypeError outside the screened arms. This is the explicit named-copy
     * contract instead: every ctor param is written out by name, so the
     * rebuild rides exactly the door the constructor validates.
     *
     * {@see self::withOverrides()} cannot do this job — it only ever threads
     * override-dict keys and copies normalizationPlugins unchanged (a
     * degraded run must REPLACE the roster with the surviving names, e.g.
     * what PluginRegistry::screenClassNames() leaves standing), which is why
     * this single-field replacement door exists beside it.
     *
     * The full-list posture is mechanically bound from both sides by
     * tests/Unit/Cli/ConfigTest.php: the promotion pin (every ctor param is
     * a public property — asserted, never assumed, the invariant the old
     * reflection seam leaned on) and the sentinel field-completeness belt
     * (a new ctor param missing from the copy list below resets to its
     * default in the degraded run's config and fails the belt).
     *
     * @param list<string> $normalizationPlugins
     */
    public function withNormalizationPlugins(array $normalizationPlugins): self
    {
        return new self(
            paths:                          $this->paths,
            exclude:                        $this->exclude,
            minBlockSize:                   $this->minBlockSize,
            maxBlockSize:                   $this->maxBlockSize,
            normalizationMode:              $this->normalizationMode,
            similarityThreshold:            $this->similarityThreshold,
            treeThreshold:                  $this->treeThreshold,
            minClusterImpact:               $this->minClusterImpact,
            maxDocumentFrequency:           $this->maxDocumentFrequency,
            ngramSize:                      $this->ngramSize,
            fingerprintIdMode:              $this->fingerprintIdMode,
            cacheDir:                       $this->cacheDir,
            parallelism:                    $this->parallelism,
            htmlReportDir:                  $this->htmlReportDir,
            jsonReportFile:                 $this->jsonReportFile,
            workers:                        $this->workers,
            incremental:                    $this->incremental,
            lazyAst:                        $this->lazyAst,
            allowedKinds:                   $this->allowedKinds,
            optionalBlocksEnabled:          $this->optionalBlocksEnabled,
            optionalBlocksContainment:      $this->optionalBlocksContainment,
            optionalBlocksMinOverlap:       $this->optionalBlocksMinOverlap,
            optionalBlocksMaxPerCluster:    $this->optionalBlocksMaxPerCluster,
            optionalBlocksMinSegmentLength: $this->optionalBlocksMinSegmentLength,
            sort:                           $this->sort,
            tedWeights:                     $this->tedWeights,
            normalizationPlugins:           $normalizationPlugins,
            perDirectoryOverrides:          $this->perDirectoryOverrides,
            dbAware:                        $this->dbAware,
            trinityCollapse:                $this->trinityCollapse,
            dbSymbolsMethods:               $this->dbSymbolsMethods,
            dbSymbolsFunctions:             $this->dbSymbolsFunctions,
            scorer:                         $this->scorer,
            irThreshold:                    $this->irThreshold,
            mlPairUrl:                      $this->mlPairUrl,
            mlPairThreshold:                $this->mlPairThreshold,
            debugLog:                       $this->debugLog,
            lowMemory:                      $this->lowMemory,
            failOnImpact:                   $this->failOnImpact,
            maxClusters:                    $this->maxClusters,
            baselineFile:                   $this->baselineFile,
            baselineOutFile:                $this->baselineOutFile,
            diffBase:                       $this->diffBase,
            apply:                          $this->apply,
            applyDir:                       $this->applyDir,
            candidateBudget:                $this->candidateBudget,
            candidateMassFilter:            $this->candidateMassFilter,
            scope:                          $this->scope,
            scoreMode:                      $this->scoreMode,
            maxTedSize:                     $this->maxTedSize,
            windowOversized:                $this->windowOversized,
            honorGitignore:                 $this->honorGitignore,
            maxHoleCoverage:                $this->maxHoleCoverage,
            mlPairAllowPrivate:             $this->mlPairAllowPrivate,
            llmUrl:                         $this->llmUrl,
            llmModel:                       $this->llmModel,
            llmMaxFindings:                 $this->llmMaxFindings,
            llmAllowPrivate:                $this->llmAllowPrivate,
            idiomMining:                    $this->idiomMining,
            symbolsForced:                  $this->symbolsForced,
            helperAdoption:                 $this->helperAdoption,
            callSequence:                   $this->callSequence,
            literalCensus:                  $this->literalCensus,
            accepted:                       $this->accepted,
            driftVocabulary:                $this->driftVocabulary,
            history:                        $this->history,
            historyWindowMonths:            $this->historyWindowMonths,
            corpusRollups:                  $this->corpusRollups,
            themes:                         $this->themes,
            scopeLabels:                    $this->scopeLabels,
            lshTier:                        $this->lshTier,
            maxFileSize:                    $this->maxFileSize,
        );
    }

    /**
     * sh-05 (php-dup-finder-shell-005): the same explicit named-copy
     * contract as {@see self::withNormalizationPlugins()}, replacing
     * `diffBase` instead of the plugin roster — admission uses this to
     * derive its pipeline config from the ALREADY-LOADED Config instead of
     * re-running the loader (a second full discovery walk purely to drop
     * one key, which echoed every per-directory skip note twice on
     * STDERR). The loaded value already resolved every source (CLI flag
     * and config file alike), so vacating it on the copy is exactly what
     * the re-load with a null override produced — minus the walk.
     *
     * Field completeness is bound by tests/Unit/Cli/
     * AdmissionDiffBaseDerivationTest.php (sentinel roster + replace-only
     * belt), mirroring the ConfigTest pair that guards the sibling venue:
     * a ctor param forgotten from the copy list below resets to its
     * default here and fails the belt.
     */
    public function withoutDiffBase(): self
    {
        return new self(
            paths:                          $this->paths,
            exclude:                        $this->exclude,
            minBlockSize:                   $this->minBlockSize,
            maxBlockSize:                   $this->maxBlockSize,
            normalizationMode:              $this->normalizationMode,
            similarityThreshold:            $this->similarityThreshold,
            treeThreshold:                  $this->treeThreshold,
            minClusterImpact:               $this->minClusterImpact,
            maxDocumentFrequency:           $this->maxDocumentFrequency,
            ngramSize:                      $this->ngramSize,
            fingerprintIdMode:              $this->fingerprintIdMode,
            cacheDir:                       $this->cacheDir,
            parallelism:                    $this->parallelism,
            htmlReportDir:                  $this->htmlReportDir,
            jsonReportFile:                 $this->jsonReportFile,
            workers:                        $this->workers,
            incremental:                    $this->incremental,
            lazyAst:                        $this->lazyAst,
            allowedKinds:                   $this->allowedKinds,
            optionalBlocksEnabled:          $this->optionalBlocksEnabled,
            optionalBlocksContainment:      $this->optionalBlocksContainment,
            optionalBlocksMinOverlap:       $this->optionalBlocksMinOverlap,
            optionalBlocksMaxPerCluster:    $this->optionalBlocksMaxPerCluster,
            optionalBlocksMinSegmentLength: $this->optionalBlocksMinSegmentLength,
            sort:                           $this->sort,
            tedWeights:                     $this->tedWeights,
            normalizationPlugins:           $this->normalizationPlugins,
            perDirectoryOverrides:          $this->perDirectoryOverrides,
            dbAware:                        $this->dbAware,
            trinityCollapse:                $this->trinityCollapse,
            dbSymbolsMethods:               $this->dbSymbolsMethods,
            dbSymbolsFunctions:             $this->dbSymbolsFunctions,
            scorer:                         $this->scorer,
            irThreshold:                    $this->irThreshold,
            mlPairUrl:                      $this->mlPairUrl,
            mlPairThreshold:                $this->mlPairThreshold,
            debugLog:                       $this->debugLog,
            lowMemory:                      $this->lowMemory,
            failOnImpact:                   $this->failOnImpact,
            maxClusters:                    $this->maxClusters,
            baselineFile:                   $this->baselineFile,
            baselineOutFile:                $this->baselineOutFile,
            diffBase:                       null,
            apply:                          $this->apply,
            applyDir:                       $this->applyDir,
            candidateBudget:                $this->candidateBudget,
            candidateMassFilter:            $this->candidateMassFilter,
            scope:                          $this->scope,
            scoreMode:                      $this->scoreMode,
            maxTedSize:                     $this->maxTedSize,
            windowOversized:                $this->windowOversized,
            honorGitignore:                 $this->honorGitignore,
            maxHoleCoverage:                $this->maxHoleCoverage,
            mlPairAllowPrivate:             $this->mlPairAllowPrivate,
            llmUrl:                         $this->llmUrl,
            llmModel:                       $this->llmModel,
            llmMaxFindings:                 $this->llmMaxFindings,
            llmAllowPrivate:                $this->llmAllowPrivate,
            idiomMining:                    $this->idiomMining,
            symbolsForced:                  $this->symbolsForced,
            helperAdoption:                 $this->helperAdoption,
            callSequence:                   $this->callSequence,
            literalCensus:                  $this->literalCensus,
            accepted:                       $this->accepted,
            driftVocabulary:                $this->driftVocabulary,
            history:                        $this->history,
            historyWindowMonths:            $this->historyWindowMonths,
            corpusRollups:                  $this->corpusRollups,
            themes:                         $this->themes,
            scopeLabels:                    $this->scopeLabels,
            lshTier:                        $this->lshTier,
            maxFileSize:                    $this->maxFileSize,
        );
    }

    /**
     * Resolve the `exclude` value of an override dict against an inherited
     * exclude list (item 5.2 — append-merge, never an accidental wipe).
     *
     * By default an explicit `exclude` list APPENDS to $inherited (deduped,
     * inherited order first) at every layer: root config file, CLI dict and
     * per-directory files alike. `"exclude_reset": true` is the documented
     * opt-out: the inherited list is discarded and only the explicit list
     * from this dict survives (empty explicit list ⇒ scan everything).
     *
     * Nothing vanishes in silence (shell-013: the old
     * `array_filter($overrides['exclude'], 'is_string')` swallowed int/
     * null/bool/array/object entries without a trace — a caller feeding
     * `['exclude' => ['vendor', 42]]` watched `42` evaporate while the
     * config-FILE door refused the same bytes loudly). The refusal
     * re-speaks that door's sentence (ConfigLoader::assertListOfStrings:
     * "exclude must contain non-empty strings in <path>") minus the
     * emptiness leg — this door checks STRINGNESS only, and an admitted
     * empty string is unchanged behavior here, not an omission; the
     * provenance tail rides the dialect sh-12's extractDbSymbols()
     * established for the programmatic tiers (' (from overrides)'), and
     * the offending entry is named through the var_export venue the ctor
     * range gates already use (never the string cast — PHP 8.5 warns on
     * implicit coercion; arrays and objects answer their structural
     * names). InvalidArgumentException is the fail-fast idiom for
     * programmatic callers; the CLI's shared catch arms render it as the
     * conventional friendly exit 2. File-discovered lists never reach
     * this door unvalidated: discovery runs validate() BEFORE
     * shapeOverrides() admits the key, so the file lane's refusal
     * grammar is untouched (shell-013: "unpinned-changed").
     *
     * @param list<string>                    $inherited
     * @param array<string, mixed>            $overrides
     * @return list<string>
     */
    private static function mergeExclude(array $inherited, array $overrides): array
    {
        $explicit = [];
        if (isset($overrides['exclude']) && is_array($overrides['exclude'])) {
            foreach ($overrides['exclude'] as $entry) {
                if (is_string($entry)) {
                    $explicit[] = $entry;
                    continue;
                }
                $got = match (true) {
                    is_array($entry)  => 'array',
                    is_object($entry) => get_class($entry),
                    default           => var_export($entry, true),
                };
                throw new \InvalidArgumentException(
                    "exclude must contain strings (got $got) (from overrides)",
                );
            }
        }
        if ((bool)($overrides['exclude_reset'] ?? false)) {
            return $explicit;
        }
        return array_values(array_unique(array_merge($inherited, $explicit)));
    }
}
