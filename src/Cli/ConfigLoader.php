<?php
declare(strict_types=1);

namespace Phpdup\Cli;

final class ConfigLoader
{
    /**
     * shell-029 — hard ceiling for every config file read: the root
     * phpdup.json AND each auto-discovered per-directory .phpdup.json.
     * Config files are small declarative data; anything larger is an
     * accident or an attack (the FUZZ probe measured a 50 MB input at
     * 65.4 s / 438 MB RSS). Over-cap files are refused (root) or skipped
     * (discovery), and the READ is bounded, so oversized input never
     * enters memory whole.
     *
     * Public since shell-S06: the --validate-config door shares {@see
     * decodeConfigFile()} as its ONE decode venue, so the cap is stated
     * exactly once — and the bounded-probe pins read it from here rather
     * than mirroring the literal.
     */
    public const MAX_CONFIG_FILE_BYTES = 1_048_576;

    /**
     * sh-06 fix round 1 (M1): the ONE opt-out announcement, single-sourced.
     * ConfigLoader mints it verbatim when the CLI-only --no-per-dir-configs
     * disarms discovery on a live load, and the E-12 all-skipped door in
     * Command matches it by exact identity: the sentence IS the join key
     * between minter and door, so the two halves can never drift. The
     * opt-out says what the operator SWITCHED OFF; it never claims a path
     * was skipped, so a lone announcement must not read as skip-evidence —
     * the false exit-2 refusal on clean empty/excluded scans (flag + zero
     * layers + nothing skipped) this round cures.
     */
    public const PER_DIR_DISCOVERY_DISABLED_NOTE =
        'per-directory config discovery disabled by --no-per-dir-configs — '
        . 'any .phpdup.json layers in the scanned tree are inert this run';

    /** @var list<string> skip notes recorded during the most recent load() */
    private array $skipNotes = [];

    /** @var list<string> admission notes recorded during the most recent load() */
    private array $loadNotes = [];

    /**
     * sh-06 (php-dup-finder-shell-006): one note per per-directory config
     * layer the most recent discovery walk ACCEPTED (path + admitted keys),
     * in discovery order — plus the opt-out note when the CLI-only
     * `--no-per-dir-configs` flag disarmed discovery on a live load. Kept
     * separate from skipNotes() (skips) and loadNotes() (admission
     * diagnostics) so neither roster's "clean run records nothing" contract
     * moves; the analyze driver drains this channel into
     * {@see \Phpdup\Pipeline\PipelineState::$scanNotes} so the disclosures
     * ride the census line, the JSON summary and the demanded sinks.
     *
     * @var list<string>
     */
    private array $perDirConfigNotes = [];

    /**
     * @param bool $warnOnSkip  emit each recorded skip note as a
     *                          "phpdup: warning: ..." line on STDERR, the
     *                          same contract FileScanner keeps. Notes are
     *                          collected in skipNotes() regardless, so
     *                          tests can assert them without STDERR
     *                          capture.
     * @param (\Closure(): void)|null $ctorTrap  shell-S27 TEST SEAM only —
     *                          every production construction keeps the
     *                          null default. When a unit installs one,
     *                          load() invokes it at the
     *                          exact seat where `new Config(...)` is built,
     *                          so a DELIBERATE \TypeError fixture can walk
     *                          the Command admission door without reopening
     *                          a real shape hole — validate()'s apply leg
     *                          closed the last config-file path into a ctor
     *                          TypeError BY DESIGN, which is exactly why the
     *                          door's \TypeError arm needs its own seam.
     */
    public function __construct(
        private readonly bool $warnOnSkip = true,
        private readonly ?\Closure $ctorTrap = null,
    ) {
    }

    /**
     * Paths-and-reasons of per-directory configs the last load() discovery
     * walk had to skip, in discovery order (shell-010). Unusable discovered
     * configs no longer abort the run, so this is how callers SEE them.
     *
     * @return list<string>
     */
    public function skipNotes(): array
    {
        return $this->skipNotes;
    }

    /**
     * Admission notes recorded during the most recent load() that are NOT
     * discovery skips (shell-038: the workers-ceiling clamp note is the
     * first member). A large but valid `workers` value stays admitted — the
     * pool clamps it — and this is where the user learns the clamp fired.
     * Kept separate from skipNotes() so the "clean run records nothing"
     * discovery contract is untouched. Mirrors the skip-note echo: always
     * collected; warnOnSkip also writes it to STDERR.
     *
     * @return list<string>
     */
    public function loadNotes(): array
    {
        return $this->loadNotes;
    }

    /**
     * sh-06 (php-dup-finder-shell-006): the per-directory config disclosure
     * channel. One note per ACCEPTED `.phpdup.json` layer naming the file
     * and the keys it was admitted to steer, in discovery order; one opt-out
     * note when `--no-per-dir-configs` disarmed discovery on a live load.
     * Callers drain this into the run's scan-notes surface so a planted
     * layer can never decide "0 files" in silence (the finding's complaint).
     *
     * @return list<string>
     */
    public function perDirectoryConfigNotes(): array
    {
        return $this->perDirConfigNotes;
    }

    /**
     * Record one per-directory config disclosure. Mirrors
     * {@see self::addSkipNote()}'s contract: the note is always collected,
     * warnOnSkip also echoes it — the terminal sees the WHY line even when
     * the run's report carries the census.
     */
    private function addPerDirectoryConfigNote(string $note): void
    {
        $this->perDirConfigNotes[] = $note;
        if ($this->warnOnSkip) {
            fwrite(STDERR, "phpdup: warning: {$note}\n");
        }
    }

    private function addLoadNote(string $note): void
    {
        $this->loadNotes[] = $note;
        if ($this->warnOnSkip) {
            fwrite(STDERR, "phpdup: warning: {$note}\n");
        }
    }

    /**
     * Record one discovery skip; mirrors FileScanner::addSkipNote()'s
     * contract: the note is always collected, warnOnSkip also echoes it.
     */
    private function addSkipNote(string $note): void
    {
        $this->skipNotes[] = $note;
        if ($this->warnOnSkip) {
            fwrite(STDERR, "phpdup: warning: {$note}\n");
        }
    }

    /**
     * @param list<string> $paths
     * @param array<string,mixed> $overrides
     * @param list<string>|null $profileExclude  Profile-supplied exclude globs.
     *        Under the item-5.2 append semantics these ADD to the stock
     *        defaults (alongside any config-file / overrides excludes);
     *        only "exclude_reset": true discards the inherited lists.
     * @param array<string,mixed> $profileOverrides  once-S27 (php-dup-finder-once-031):
     *        the values carried by --profile, admitted as their OWN
     *        documented INTERMEDIATE tier — defaults < profile < config
     *        file < CLI flags. Before this step the CLI layer injected
     *        them into $overrides, so an explicit --config key silently
     *        lost to profile auto-injection. Keys are override-dict
     *        shaped (Command::admitProfileDocument()'s carry roster is the
     *        table of record; since once-S54 that door also ADMITS in the
     *        config grammar — a key outside the carry set refuses as a
     *        typo or warns as a legitimate extra, never drops in silence);
     *        'exclude' never appears here — it rides
     *        $profileExclude — and every key this param may carry has a
     *        consuming leg below (the once-S68 never-admitted-inert
     *        doctrine; ProfilePrecedenceTest's liveness census pins it).
     */
    public function load(
        array $paths,
        ?string $configFile,
        array $overrides = [],
        ?array $profileExclude = null,
        array $profileOverrides = [],
    ): Config
    {
        $data = [];

        if ($configFile !== null) {
            // once-S189 C1: a user-typed relative -c path is absolutized
            // against the real cwd for stat+open ONLY — under a phar the
            // wrapper's bare-relative stat can miss a file that is sitting
            // in the cwd. Refusals keep the RAW spelling (once-S09: the
            // sink prints what the user typed). Absolute values pass
            // through byte-identical via UserPath.
            $configReadPath = \Phpdup\Util\UserPath::toAbsolute($configFile);
            if (!is_file($configReadPath)) {
                throw new \RuntimeException("Config file not found: $configFile");
            }
            // shell-029: bounded size cap + JSON_THROW_ON_ERROR so an
            // oversized, malformed or over-nested root config fails with the
            // real reason (e.g. "Maximum stack depth exceeded") instead of a
            // full unbounded decode or a bare "not valid JSON". Root-config
            // problems are user errors: they stay fatal, and the CLI layer
            // maps the RuntimeException to the documented exit 2.
            $payload = self::decodeConfigFile($configReadPath);
            if (is_string($payload)) {
                throw new \RuntimeException("Config file {$payload}: $configFile");
            }
            $data = $payload;
        }

        // once-S53 (fixes once-122): the WHOLE admission — door table,
        // numeric coercion boundary and the Config construction invariants —
        // lives in ONE entry point, admit(). load() drives it for a real run;
        // the --validate-config probe drives the SAME method (with file-tree
        // discovery suppressed) so the validator and the live loader can never
        // answer differently for the same bytes. The old bare-decode leg ran
        // only validate() and stamped "config OK" on files whose cross-knob
        // Config invariants (helper_adoption/idiom_mining/call_sequence and the
        // numeric-domain backstops) the live load refuses with exit 2.
        return $this->admit($data, $overrides, $profileExclude, $profileOverrides, $paths, $configFile);
    }

    /**
     * once-S53: the single config-assembly implementation. Runs the admission
     * door table ({@see validate()}), the flat-key coercion boundary and the
     * {@see Config} construction invariants — the exact pipeline load() uses,
     * shared verbatim by the --validate-config probe so there is ONE validator.
     *
     * $discoverPerDirectory=false is the validation posture: a pure schema /
     * cross-knob check must not walk the file tree for per-directory override
     * candidates, yet every refusal the live load would raise (the Config ctor
     * invariants included) is raised identically. load() always passes true.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $overrides
     * @param list<string>|null   $profileExclude
     * @param array<string,mixed> $profileOverrides
     * @param list<string>        $paths
     */
    public function admit(
        array $data,
        array $overrides = [],
        ?array $profileExclude = null,
        array $profileOverrides = [],
        array $paths = [],
        ?string $source = null,
        bool $discoverPerDirectory = true,
    ): Config {
        $this->skipNotes = [];
        $this->loadNotes = [];
        $this->perDirConfigNotes = [];
        // sh-06 (php-dup-finder-shell-006): the CLI-only --no-per-dir-configs
        // opt-out (registered in Command::configure(), flipped into the
        // override dict by parseCliOverrides beside --honor-gitignore) rides
        // $overrides and materializes HERE, completely: discovery never
        // walks, the map Config receives is empty, and neither
        // ScanningStage's exclude overlay nor any per-file effectiveFor()
        // copy can see a planted layer. The flag deliberately mints no
        // Config field and no config-file key (the honest twin of
        // --trust-in-root-cache, engine-006 posture: an opt-out this broad
        // must be explicit per invocation, so it exists in neither
        // KNOWN_KEYS nor docs/config-schema.json — root or subtree files
        // naming it fail as the unknown key they are). The opt-out note
        // lands on the disclosure channel only on a LIVE load; the
        // --validate-config probe already passes $discoverPerDirectory=false
        // for its own reason (no walk under a schema probe) and must not
        // double-speak.
        $noPerDirConfigs = (bool)($overrides['no_per_dir_configs'] ?? false);
        if ($noPerDirConfigs && $discoverPerDirectory) {
            $this->addPerDirectoryConfigNote(self::PER_DIR_DISCOVERY_DISABLED_NOTE);
        }
        $discoverPerDirectory = $discoverPerDirectory && !$noPerDirConfigs;
        // once-S138 (fixes once-076 / DD-03): the `_description` metadata
        // strip — ONE law, ONE shared door. Every bundled profile ships a
        // top-level `_description` (35/35 files under profiles/) and
        // ProfileRegistry::load() has always unset()ed it before admission
        // ("Drop the human-readable description so it doesn't leak into the
        // validator"); the --validate-config probe and the live load() did
        // NOT, so feeding a profile document through the config admission
        // refused "Unknown config key '_description'" while the same bytes
        // loaded fine via --profile. The strip joins the single admit()
        // entry point once-S53 established, so BOTH legs shed the metadata
        // key identically — zero-divergence by construction, no parity
        // fork. KNOWN_KEYS is deliberately untouched: `_description` is
        // document metadata, never a setting, so it stays out of the
        // admitted set the ConfigSchema/PayloadRoster belts mirror. Scoped
        // to the root document tier: per-directory .phpdup.json files are
        // config documents, not profile documents, and the strict screen
        // in the discovery leg (its own validate() call) still refuses the
        // key there — by design.
        unset($data['_description']);
        $base = Config::defaults($paths);
        if ($source !== null) {
            $this->validate($data, $source);
        }

        $flatKeys = [
            'min_block_size', 'max_block_size', 'normalization_mode',
            'similarity_threshold', 'tree_threshold', 'min_cluster_impact',
            'max_df', 'candidate_budget', 'ngram_size', 'cache_dir', 'parallelism',
            'workers', 'incremental', 'lazy_ast',
            'sort', 'ted_weights', 'scorer',
            'fingerprint_id_mode',
            'scope', 'score_mode',
            'max_ted_size',
            'max_hole_coverage',
            'window_oversized',
            'honor_gitignore',
            'idiom_mining',
            'symbols_forced',
            // once-S163: the candidate pair space is global (pairs span
            // directories) — one tier decision per run, same class as
            // symbols_forced. Refused per-directory on discovery.
            'lsh_tier',
            'helper_adoption',
            'call_sequence',
            'literal_census',
            'corpus_rollups',
            'themes',
            'scope_labels',
            'ir_threshold', 'ml_pair_threshold', 'llm_max_findings', 'debug_log',
            'low_memory', 'fail_on_impact', 'max_clusters',
            'optional_blocks_containment',
            'baseline', 'baseline_out', 'diff_base', 'apply', 'apply_dir',
            'candidate_mass_filter',
            'history', 'history_window_months',
            // shell-S45: the scan-admission ceiling. Flat numeric like
            // max_ted_size/history_window_months (config-only, NO CLI flag
            // per the plan ruling). Root-only: refused per-directory (the
            // ceiling governs the walk that discovers subtree files).
            'max_file_size',
        ];
        $resolver = new OverrideResolver($flatKeys);
        // shell-S24 (php-dup-finder-shell-014): optional_blocks.containment
        // joins the coerced numeric family. The config-file layer spells it
        // nested, the CLI flag and per-dir shaping flatten it to the snake
        // key, and validate() has long pinned the nested file leg — but the
        // raw CLI string used to reach Config through a blind (float) cast,
        // so 'hot' silently became 0.0 and the run exited 0. Hoisting the
        // nested section and aliasing it into the data layer puts every
        // source through the ONE coercion boundary, precedence unchanged
        // (CLI override > config file > defaults).
        $optBlock = is_array($data['optional_blocks'] ?? null) ? $data['optional_blocks'] : [];
        $flatData = $data;
        if (array_key_exists('containment', $optBlock)) {
            $flatData['optional_blocks_containment'] = $optBlock['containment'];
        }
        // once-S27 (php-dup-finder-once-031): the profile is a documented
        // INTERMEDIATE tier — defaults < profile < config file < CLI
        // flags. The file's own keys are folded OVER the profile's to form
        // the data tier (array_merge: later wins on key collision), so an
        // explicit --config entry now outranks the same key carried by
        // --profile; CLI $overrides still outrank the whole merged tier,
        // and profile keys the file does not name keep flowing through
        // exactly as before. Keys here that are NOT in the $flatKeys
        // roster (allowed_kinds, the db_symbols_* packs) are inert to the
        // resolver by design — they are consumed by their dedicated legs
        // below, at the same tier position. The shadowed keys are surfaced
        // on the load-note channel right after resolution: never silently
        // replaced (the once-S67 paths-note doctrine, applied to the tier
        // transition this step moves).
        $dataTier = $profileOverrides === [] ? $flatData : array_merge($profileOverrides, $flatData);
        $flat = $this->coerceNumerics($resolver->resolve($overrides, $dataTier, [
            'min_block_size' => $base->minBlockSize,
            'max_block_size' => $base->maxBlockSize,
            'normalization_mode' => $base->normalizationMode,
            'similarity_threshold' => $base->similarityThreshold,
            'tree_threshold' => $base->treeThreshold,
            'min_cluster_impact' => $base->minClusterImpact,
            'max_df' => $base->maxDocumentFrequency,
            'candidate_budget' => $base->candidateBudget,
            'ngram_size' => $base->ngramSize,
            'cache_dir' => $base->cacheDir,
            'parallelism' => $base->parallelism,
            'workers' => $base->workers,
            'incremental' => $base->incremental,
            'lazy_ast' => $base->lazyAst,
            'sort' => $base->sort,
            'ted_weights' => $base->tedWeights,
            'scorer' => $base->scorer,
            'fingerprint_id_mode' => $base->fingerprintIdMode,
            'scope' => $base->scope,
            'score_mode' => $base->scoreMode,
            'max_ted_size' => $base->maxTedSize,
            'max_hole_coverage' => $base->maxHoleCoverage,
            'window_oversized' => $base->windowOversized,
            'honor_gitignore' => $base->honorGitignore,
            'idiom_mining' => $base->idiomMining,
            'symbols_forced' => $base->symbolsForced,
            'lsh_tier' => $base->lshTier,
            'helper_adoption' => $base->helperAdoption,
            'call_sequence' => $base->callSequence,
            'literal_census' => $base->literalCensus,
            'corpus_rollups' => $base->corpusRollups,
            'themes' => $base->themes,
            'scope_labels' => $base->scopeLabels,
            'ir_threshold' => $base->irThreshold,
            'ml_pair_threshold' => $base->mlPairThreshold,
            'llm_max_findings' => $base->llmMaxFindings,
            'debug_log' => $base->debugLog,
            'low_memory' => $base->lowMemory,
            'fail_on_impact' => $base->failOnImpact,
            'max_clusters' => $base->maxClusters,
            'optional_blocks_containment' => $base->optionalBlocksContainment,
            'baseline' => $base->baselineFile,
            'baseline_out' => $base->baselineOutFile,
            'diff_base' => $base->diffBase,
            'apply' => $base->apply,
            // once-S199: the apply-directory key rides the flat resolver
            // like its bool sibling (root-only, nes door below, Config ctor
            // owns the blank/control-byte screens shared with CLI overrides).
            'apply_dir' => $base->applyDir,
            'candidate_mass_filter' => $base->candidateMassFilter,
            'history' => $base->history,
            'history_window_months' => $base->historyWindowMonths,
            'max_file_size' => $base->maxFileSize,
        ]));

        $report = is_array($data['report'] ?? null) ? $data['report'] : [];
        $htmlOverride = $overrides['html'] ?? ($report['html'] ?? null);
        $jsonOverride = $overrides['json'] ?? ($report['json'] ?? null);

        // once-S27 (php-dup-finder-once-031): the profile -> config-file
        // tier transition must not be silent. Every key the profile tier
        // carried that the root config file also names (same-key on the
        // flat roster; 'kinds' beating the mapped 'allowed_kinds'; a
        // per-bucket db_symbols pack beating the profile's pack) is
        // reported once on the load-note channel — the same voice as the
        // once-S67 paths-replacement and shell-S10 workers-clamp notes.
        // Append-legs are absent by construction: the exclude lists STACK
        // (item 5.2), nothing shadows there, and 'exclude' never enters
        // $profileOverrides at all (it rides $profileExclude).
        if ($profileOverrides !== [] && $source !== null) {
            $shadowed = [];
            foreach (array_keys($profileOverrides) as $profileKey) {
                $key = (string)$profileKey;
                if ($key === 'allowed_kinds') {
                    if (array_key_exists('kinds', $data)) {
                        $shadowed[] = $key;
                    }
                    continue;
                }
                if ($key === 'db_symbols_methods' || $key === 'db_symbols_functions') {
                    $bucket = substr($key, strlen('db_symbols_'));
                    $section = $data['db_symbols'] ?? null;
                    if (is_array($section) && array_key_exists($bucket, $section)) {
                        $shadowed[] = $key;
                    }
                    continue;
                }
                if (array_key_exists($key, $flatData)) {
                    $shadowed[] = $key;
                }
            }
            if ($shadowed !== []) {
                sort($shadowed);
                $this->addLoadNote(sprintf(
                    'config file %s shadows profile value(s) %s — the profile is an intermediate tier below the config file',
                    $source,
                    implode(', ', $shadowed),
                ));
            }
        }

        // shell-038 / shell-S10 lane ruling (pinned in NumericFlagCoercionTest):
        // an above-ceiling `workers` value is NOT invalid input — it stays
        // admitted (exit 0 posture, ConfigLoaderTest's exit-2 pins cover only
        // genuinely invalid values). The enforcement is the pool's clamp
        // (WorkerPool::clampWorkers, min(requested, 4 × CPUs)), and the
        // user-visible counterpart of that silent clamp is this note:
        // collected in loadNotes() and echoed to STDERR under warnOnSkip,
        // exactly like the discovery skip notes.
        $workersRequested = (int)($flat['workers'] ?? 0);
        $workersCeiling   = \Phpdup\Parallel\WorkerPool::workersCeiling();
        if ($workersRequested > $workersCeiling) {
            $this->addLoadNote(sprintf(
                'workers=%d exceeds the parallel ceiling of %d (%d x %d detected CPUs); '
                . 'the worker pool clamps every run to %d concurrent children.',
                $workersRequested,
                $workersCeiling,
                \Phpdup\Parallel\WorkerPool::WORKERS_CEILING_MULTIPLIER,
                \Phpdup\Parallel\WorkerPool::detectCpuCount(),
                $workersCeiling,
            ));
        }

        $allowedKinds = $base->allowedKinds;
        if (array_key_exists('allowed_kinds', $overrides)) {
            $allowedKinds = $overrides['allowed_kinds'];
        } elseif (array_key_exists('kinds', $data)) {
            $allowedKinds = $data['kinds'];
        } elseif (array_key_exists('allowed_kinds', $profileOverrides)) {
            // once-S27: the profile kinds leg moved out of $overrides into
            // its own tier — below the config file, above the defaults.
            $allowedKinds = $profileOverrides['allowed_kinds'];
        }

        $resolvedPaths = !empty($data['paths']) ? $data['paths'] : $base->paths;
        // once-S67 (php-dup-finder-once-077): the replacement above is
        // legitimate precedence — a config file standing in for argv (the
        // no-arguments `phpdup analyze` posture) — but when BOTH name scan
        // roots it used to happen in total silence: operators watched phpdup
        // somewhere other than the directory they passed, and the CLI help
        // called the CLI paths authoritative. A present root paths key is
        // always a non-empty list (validate() refuses paths:[] and non-lists
        // before this line), so any difference means the file overrode the
        // caller: surface it on the load-note channel (the same voice as the
        // shell-S10 workers clamp and the scan-skip notes). No note when the
        // values agree, and no note when argv[1] was itself read from the
        // file (Config::defaults would then carry the file's own paths).
        if ($base->paths !== [] && $resolvedPaths !== $base->paths) {
            $this->addLoadNote(sprintf(
                'config file %s replaces the scan roots (%s) with its own paths (%s)',
                $source ?? 'phpdup.json',
                implode(', ', $base->paths),
                implode(', ', $resolvedPaths)
            ));
        }

        // Item 5.2 — exclude resolution is APPEND, never wipe: profile,
        // config-file and programmatic (CLI-dict) lists stack on top of the
        // stock defaults, in precedence order, deduped. `"exclude_reset":
        // true` in the config file (or the overrides dict) is the documented
        // opt-out: every INHERITED layer below the resetting one (defaults
        // AND profile) is dropped, only the config-file/dict lists survive.
        // An explicit exclude from ANY source now actually lands (the old
        // chain silently dropped $overrides['exclude'] entirely and let one
        // list replace the rest).
        $configLayer = is_array($data['exclude'] ?? null) ? $data['exclude'] : [];
        $dictLayer = isset($overrides['exclude']) && is_array($overrides['exclude']) ? $overrides['exclude'] : [];
        $excludeReset = (bool)($data['exclude_reset'] ?? false) || (bool)($overrides['exclude_reset'] ?? false);
        $resolvedExclude = array_values(array_unique($excludeReset
            ? array_merge($configLayer, $dictLayer)
            : array_merge($base->exclude, $profileExclude ?? [], $configLayer, $dictLayer)));

        // shell-S27: the trap, when installed, runs at the ctor seat — the
        // exact point a malformed value used to surface as a raw
        // `Uncaught TypeError` out of `new Config(...)` (shell-015). With
        // validate() now shape-checking every ctor key, no real input can
        // reach that crash; this seam keeps the door's \TypeError arm
        // pin-testable without reopening the hole the arm backs up.
        if ($this->ctorTrap !== null) {
            ($this->ctorTrap)();
        }

        return new Config(
            paths: $resolvedPaths,
            exclude: $resolvedExclude,
            minBlockSize:                   $flat['min_block_size'],
            maxBlockSize:                   $flat['max_block_size'],
            normalizationMode:              $flat['normalization_mode'],
            similarityThreshold:            $flat['similarity_threshold'],
            treeThreshold:                  $flat['tree_threshold'],
            minClusterImpact:               $flat['min_cluster_impact'],
            maxDocumentFrequency:           $flat['max_df'],
            ngramSize:                      $flat['ngram_size'],
            fingerprintIdMode:              $flat['fingerprint_id_mode'],
            cacheDir:                       $flat['cache_dir'],
            parallelism:                    $flat['parallelism'],
            htmlReportDir: $htmlOverride !== null ? (string)$htmlOverride : null,
            jsonReportFile: $jsonOverride !== null ? (string)$jsonOverride : null,
            workers:                        $flat['workers'],
            incremental:                    $flat['incremental'],
            lazyAst:                        $flat['lazy_ast'],
            allowedKinds: $allowedKinds,
            optionalBlocksEnabled:        (bool)($overrides['optional_blocks_enabled'] ?? $optBlock['enabled'] ?? $base->optionalBlocksEnabled),
            optionalBlocksContainment:    $flat['optional_blocks_containment'],
            // E-28 (php-dup-finder-once-172): the three sibling sub-knobs
            // used to blind-cast the dict — 'hot' laundered to 0.0 (in
            // range, silently disarming the overlap dimension) and 'x' to 0
            // — while containment had ridden the strict coercers since
            // shell-S24. They now pass through the exact private coercers
            // the NUMERIC_KEYS loop uses (same trim policy, same strict
            // numeric-string rule, same key-named InvalidArgumentException
            // the CLI renders as the conventional friendly exit 2), with
            // the domains validate()'s nested optional_blocks door already
            // pins: min_overlap [0,1], max_per_cluster >= 0,
            // min_segment_length >= 1. The precedence chain is untouched.
            // NUMERIC_KEYS alias rows are the finding's other suggestion,
            // but the belt equation (PerDirOverrideBeltTest) reads that
            // table as the ADMISSION_DOORS mirror and carves out the
            // containment alias BY NAME — extra rows would redden a belt
            // outside this step's locks; the cast-seat coercers deliver the
            // identical refusal grammar with both tables one equation.
            optionalBlocksMinOverlap:     self::coerceFloat('optional_blocks_min_overlap', $overrides['optional_blocks_min_overlap'] ?? $optBlock['min_overlap'] ?? $base->optionalBlocksMinOverlap, 0.0, 1.0),
            optionalBlocksMaxPerCluster:  self::coerceInt('optional_blocks_max_per_cluster', $overrides['optional_blocks_max_per_cluster'] ?? $optBlock['max_per_cluster'] ?? $base->optionalBlocksMaxPerCluster, 0, null),
            optionalBlocksMinSegmentLength: self::coerceInt('optional_blocks_min_segment_length', $overrides['optional_blocks_min_segment_length'] ?? $optBlock['min_segment_length'] ?? $base->optionalBlocksMinSegmentLength, 1, null),
            sort:                          $flat['sort'],
            tedWeights:                    $flat['ted_weights'],
            normalizationPlugins: $this->extractNormalizationPlugins($data),
            perDirectoryOverrides: $discoverPerDirectory
                ? $this->discoverPerDirectoryOverrides($resolvedPaths, $resolvedExclude)
                : [],
            dbAware: (bool)($overrides['db_aware'] ?? $data['db_aware'] ?? $base->dbAware),
            trinityCollapse: (bool)($overrides['trinity_collapse'] ?? $data['trinity_collapse'] ?? $base->trinityCollapse),
            dbSymbolsMethods: $this->extractDbSymbols($data, $overrides, $profileOverrides, 'methods'),
            dbSymbolsFunctions: $this->extractDbSymbols($data, $overrides, $profileOverrides, 'functions'),
            driftVocabulary: $this->extractDriftVocabulary($data, $overrides, $profileOverrides),
            scorer:                         $flat['scorer'],
            irThreshold:                    $flat['ir_threshold'],
            mlPairUrl: (string)($overrides['ml_pair_url'] ?? $data['ml_pair_url'] ?? $base->mlPairUrl),
            mlPairAllowPrivate: (bool)($overrides['ml_pair_allow_private'] ?? $data['ml_pair_allow_private'] ?? $base->mlPairAllowPrivate),
            mlPairThreshold:               $flat['ml_pair_threshold'],
            // Item 8.2: the audit judgment-layer family. url/model/allow_private
            // ride the ml_pair_url direct-leg shape (root-only keys, never
            // per-directory planted); llm_max_findings rides the flat numeric
            // coercion boundary like ml_pair_threshold (CLI-free, but the
            // config-file layer must coerce identically).
            llmUrl: (string)($overrides['llm_url'] ?? $data['llm_url'] ?? $base->llmUrl),
            llmModel: (string)($overrides['llm_model'] ?? $data['llm_model'] ?? $base->llmModel),
            llmMaxFindings:                $flat['llm_max_findings'],
            llmAllowPrivate: (bool)($overrides['llm_allow_private'] ?? $data['llm_allow_private'] ?? $base->llmAllowPrivate),
            debugLog:                      $flat['debug_log'],
            lowMemory:                     $flat['low_memory'],
            failOnImpact:                  $flat['fail_on_impact'],
            maxClusters:                   $flat['max_clusters'],
            baselineFile:                  $flat['baseline'],
            baselineOutFile:               $flat['baseline_out'],
            diffBase:                      $flat['diff_base'],
            apply:                         $flat['apply'],
            applyDir:                      $flat['apply_dir'],
            candidateBudget:               $flat['candidate_budget'],
            scope:                         $flat['scope'],
            scoreMode:                     $flat['score_mode'],
            maxTedSize:                    $flat['max_ted_size'],
            maxHoleCoverage:               $flat['max_hole_coverage'],
            // F3 escape hatch (item 0.5): bool validated by the door below;
            // root-only, refused at per-directory discovery.
            candidateMassFilter:           $flat['candidate_mass_filter'],
            // Items 1.2 + 0.6: window posture (bool validated by the door
            // below; root-only, refused at per-directory discovery like the
            // max_ted_size family it pairs with). The default-true posture
            // is owner-ratified (exec order 2026-11-28, "do all remaining
            // items"); improve_logic_info.md §8.4's default-off re-run line
            // predates the window mechanism — it priced the max_ted_size-
            // only v1 cure, not this knob — so it does not prescribe a
            // default here.
            windowOversized:               $flat['window_oversized'],
            // Item 5.2 .gitignore leg (W2a): bool riding the same flat
            // resolver route as window_oversized (root-only, refused at
            // per-directory discovery, default OFF until the operator
            // asks); validated by the door below.
            honorGitignore:                $flat['honor_gitignore'],
            // Item 3.1 ingestion (MINE-D): the idiom-census demand knob,
            // same flat-resolver route (root-only, refused per-directory,
            // default OFF). No argv leg at this tip: the Command.php option
            // roster is another lane's live file (ml_pair_allow_private
            // staging precedent) — the knob speaks through phpdup.json
            // today. The roster precondition ('fragment' explicitly in
            // kinds) is a Config CONSTRUCTION invariant, so an armed load
            // without it exits 2 with the Config message before any file
            // is parsed — the demand can never half-arm.
            idiomMining:                   $flat['idiom_mining'],
            // Item 3.4: forced-symbol demand. Boolean, no coercion entry —
            // rides the flat resolver like honor_gitignore/idiom_mining.
            // The argv leg exists here (Command::configure's --symbols),
            // unlike the config-only idiom precedent.
            symbolsForced:                 $flat['symbols_forced'],
            // once-S163: forced LSH candidate tier. Boolean, no coercion
            // entry — rides the flat resolver like symbols_forced. The argv
            // leg is Command::configure's --lsh-tier.
            lshTier:                       $flat['lsh_tier'],
            // shell-S45: scan-admission ceiling (bytes). Rides the flat
            // numeric door like max_ted_size — config file / profile /
            // override-dict only, no argv leg — and is consumed by
            // ScanningStage, which hands it to FileScanner. validate()
            // pins >= 1 for the friendly message; Config re-pins as the
            // construction backstop.
            maxFileSize:                   $flat['max_file_size'],
            // Item 3.2 adoption (MINE-D-2): root-only phpdup.json key,
            // no CLI leg (the census precondition chain — helper_adoption
            // requires idiom_mining — is a Config construction invariant,
            // so an armed load without it exits 2 before any file is
            // parsed; the demand can never half-arm either).
            helperAdoption:                $flat['helper_adoption'],
            // Item 4.2 (git-history correlation): same flat-resolver route
            // as honor_gitignore (root-only, refused per-directory, default
            // OFF; --history injects the true, phpdup.json tunes both). The
            // window months is deliberately flag-less (max_ted_size numeric
            // precedent) and its >= 1 domain is pinned by the door below
            // and mirrored in NUMERIC_KEYS coercion.
            history:                       (bool)$flat['history'],
            historyWindowMonths:           (int)$flat['history_window_months'],
            // Item 3.5 (MINE-E): root-only phpdup.json key, no CLI leg
            // (same staging posture). The precondition chain (call_sequence
            // requires idiom_mining) is a Config construction invariant, so
            // an armed load without it exits 2 before any file is parsed.
            callSequence:                  $flat['call_sequence'],
            // Item 3.3 (MINE-E): root-only phpdup.json key, no CLI leg.
            // No precondition door — the literal census reads the parsed
            // file tree, not the fragment-gated statement-list capture.
            literalCensus:                 $flat['literal_census'],
            // Item 2.2 (ROLLUP): the corpus-awareness demand knob, same
            // flat-resolver route (root-only, refused per-directory,
            // default OFF). No argv leg at this tip (Command.php option
            // roster staging precedent). Report-stage recompute only: no
            // cache-key binding, no armed construction precondition.
            corpusRollups:                 $flat['corpus_rollups'],
            // Item 6.4 (THEME): the theming demand knob, same flat-
            // resolver route (root-only, refused per-directory, default
            // OFF). No argv leg at this tip (Command.php option roster
            // staging precedent). Report-stage recompute only: no
            // cache-key binding, no armed construction precondition.
            themes:                        $flat['themes'],
            // Item 5.1 (scope-counts leg): the repo/package ladder demand
            // knob, same flat-resolver route (root-only, refused
            // per-directory, default OFF). --scope-labels is the CLI arm;
            // report-stage recompute only: no cache-key binding (restamp
            // law covers the labels), no armed construction precondition.
            scopeLabels:                   $flat['scope_labels'],
            // Item 4.4 APPLY half: root-only accepted-decision register.
            // No CLI override leg (deliberate: suppressions belong to the
            // committed config + baseline file, not ephemeral flags), so
            // it never joins $flatKeys and per-dir discovery refuses it.
            accepted:                      array_values(array_map(
                'strval',
                (array)($data['accepted'] ?? []),
            )),
        );
    }

    /**
     * Numeric flat keys and their valid domain, mirroring
     * {@see validate()} / docs/config-schema.json: key => [kind, min, max|null].
     *
     * Symfony Console hands every VALUE_REQUIRED option to us as a raw
     * string, while {@see Config} is strict-typed with int/float params;
     * without coercion `--min-block-size 10` dies with a TypeError. This
     * table is the single boundary that parses CLI override strings back
     * into their declared types before Config is constructed.
     */
    private const NUMERIC_KEYS = [
        'min_block_size'       => ['int',   1,    null],
        'max_block_size'       => ['int',   1,    null],
        'ngram_size'           => ['int',   2,    10],
        'min_cluster_impact'   => ['int',   0,    null],
        'workers'              => ['int',   0,    null],
        'fail_on_impact'       => ['int',   0,    null],
        'max_clusters'         => ['int',   0,    null],
        'candidate_budget'     => ['int',   0,    null],
        'max_ted_size'         => ['int',   1,    null],
        'max_hole_coverage'    => ['float', 0.0,  1.0],
        'similarity_threshold' => ['float', 0.0,  1.0],
        'tree_threshold'       => ['float', 0.0,  1.0],
        'max_df'               => ['float', 0.0,  1.0],
        'ir_threshold'         => ['float', 0.0,  1.0],
        'ml_pair_threshold'    => ['float', 0.0,  1.0],
        // Item 8.2: the audit cost cap rides the same coercion boundary
        // (config-file JSON ints arrive native; the table bounds the
        // domain at the shared door, validate() re-pins it for messages).
        'llm_max_findings'     => ['int',   1,    1000],
        // shell-S24 (shell-014): the type-3 containment knob rides the same
        // [0,1] domain validate() pins for optional_blocks.containment.
        'optional_blocks_containment' => ['float', 0.0, 1.0],
        // item 4.2: the history window bound — same >= 1 domain validate()
        // pins (a zero/negative window gates every verdict to nothing).
        'history_window_months' => ['int', 1, null],
        // shell-S45: the scan-admission ceiling — same >= 1 domain
        // validate() pins (a 0/negative ceiling refuses every file; the
        // ceiling has no unlimited sentinel — an uncapped admission is the
        // exact hazard this step closes, and the operator who wants a
        // bigger cap raises the number, not the absence of one).
        'max_file_size' => ['int', 1, null],
    ];

    /**
     * shell-S24 (php-dup-finder-shell-013/014): the coercion boundary for
     * numeric CLI flags that never enter Config — `--limit`, `--min-safety`
     * and `--max-memory` are render-only presentation settings (they stay
     * out of the override dict; see CliDefaultShadowingTest), so they never
     * travel through load()/OverrideResolver. Their raw Symfony strings
     * still must pass ONE parsing discipline, and that discipline lives
     * here: these helpers delegate to the exact private coercers the
     * NUMERIC_KEYS loop uses — same trim policy, same strict numeric-string
     * rule, same int64-overflow guard, same key-named
     * {@see \InvalidArgumentException}, which the CLI layer renders as the
     * conventional friendly exit 2.
     */
    public static function coerceRuntimeInt(string $key, mixed $value, int|float $min, int|float|null $max = null): int
    {
        return self::coerceInt($key, $value, $min, $max);
    }

    public static function coerceRuntimeFloat(string $key, mixed $value, int|float $min, int|float|null $max): float
    {
        return self::coerceFloat($key, $value, $min, $max);
    }

    /**
     * Parse the resolved numeric flat keys into real int/float values.
     *
     * Passes native int/float values through untouched (JSON configs and
     * profiles already decode to native types), casts strictly-typed
     * numeric strings, and rejects anything else with an
     * {@see \InvalidArgumentException} that the CLI layer turns into the
     * conventional friendly exit 2. Range validation in Config's
     * constructor remains the last-resort backstop.
     *
     * @param array<string,mixed> $flat
     * @return array<string,mixed>
     */
    private function coerceNumerics(array $flat): array
    {
        foreach (self::NUMERIC_KEYS as $key => $domain) {
            if (!array_key_exists($key, $flat)) {
                continue;
            }
            $value = $flat[$key];
            if ($value === null) {
                continue; // nullable handling stays with the Config defaults
            }
            [$kind, $min, $max] = $domain;
            $flat[$key] = $kind === 'int'
                ? self::coerceInt($key, $value, $min, $max)
                : self::coerceFloat($key, $value, $min, $max);
        }
        return $flat;
    }

    private static function coerceInt(string $key, mixed $value, int|float $min, int|float|null $max): int
    {
        if (is_int($value)) {
            $parsed = $value;
        } elseif (is_string($value) && preg_match('/^[+-]?\d+$/', trim($value)) === 1) {
            $text = trim($value);
            if (self::textBeyondInt64($text)) {
                // ft-n1: the regex proves shape, not magnitude. (int) on a
                // 20-nine string saturates silently to PHP_INT_MAX, which
                // guards like the candidate-budget read as "effectively
                // unlimited" — the knob disarms itself. Anything outside
                // the signed 64-bit range fails loud here instead, and the
                // CLI layer turns it into the conventional friendly exit 2.
                throw new \InvalidArgumentException(
                    sprintf('%s must fit a signed 64-bit integer, got %s', $key, self::describeValue($value))
                );
            }
            $parsed = (int)$text;
        } else {
            throw new \InvalidArgumentException(
                sprintf('%s must be an integer, got %s', $key, self::describeValue($value))
            );
        }
        self::assertDomain($key, $parsed, $min, $max);
        return $parsed;
    }

    /**
     * Whether a signed decimal string (regex shape already proven: optional
     * single sign, one or more digits) lies outside the (int) range. The
     * magnitude compare is string-vs-string because the number, if out of
     * range, no longer exists inside a PHP scalar. Exact boundaries stay
     * in range: PHP_INT_MAX, and the 9223372036854775808 that PHP_INT_MIN
     * owns.
     */
    private static function textBeyondInt64(string $text): bool
    {
        $negative = $text[0] === '-';
        $digits = $text[0] === '-' || $text[0] === '+' ? substr($text, 1) : $text;
        $digits = ltrim($digits, '0');
        $limit = $negative ? '9223372036854775808' : (string)PHP_INT_MAX;
        if (strlen($digits) !== strlen($limit)) {
            return strlen($digits) > strlen($limit);
        }
        return strcmp($digits, $limit) > 0;
    }

    private static function coerceFloat(string $key, mixed $value, int|float $min, int|float|null $max): float
    {
        if (is_int($value) || is_float($value)) {
            $parsed = (float)$value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $parsed = (float)trim($value);
        } else {
            throw new \InvalidArgumentException(
                sprintf('%s must be a number, got %s', $key, self::describeValue($value))
            );
        }
        self::assertDomain($key, $parsed, $min, $max);
        return $parsed;
    }

    /**
     * Every float key in NUMERIC_KEYS spans the unit interval, so its
     * violation message mirrors validate()'s "must be in [0, 1]" wording;
     * int keys report the single bound they broke.
     *
     * sh-11 (shell-011): NaN gets its own door BEFORE the comparisons —
     * a bare `< / >` shape cannot see it (every NaN comparison is false,
     * so both doors would say "in range" and silently arm the knob).
     * The string lane never reaches here ('NAN' fails is_numeric and
     * coerceFloat refuses it as "must be a number"); this door catches
     * the native float a programmatic caller hands the coercer. INF
     * deliberately keeps today's verdict: bounded doors already reject
     * it through the range arms, and a null-max door admits a native
     * INF exactly as before — widening that is a separate decision.
     */
    private static function assertDomain(string $key, int|float $value, int|float $min, int|float|null $max): void
    {
        if (is_nan($value)) {
            throw new \InvalidArgumentException(sprintf('%s must not be NaN', $key));
        }
        $violated = $value < $min || ($max !== null && $value > $max);
        if (!$violated) {
            return;
        }
        if ($max !== null && (is_float($min) || is_float($value))) {
            throw new \InvalidArgumentException(sprintf('%s must be in [%s, %s]', $key, $min, $max));
        }
        if ($value < $min) {
            throw new \InvalidArgumentException(sprintf('%s must be >= %d', $key, $min));
        }
        throw new \InvalidArgumentException(sprintf('%s must be <= %d', $key, $max));
    }

    private static function describeValue(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . self::truncateForDisplay($value, 40) . "'";
        }
        return get_debug_type($value);
    }

    /**
     * Cut a value to $maxChars display characters, appending an ellipsis
     * only when something was dropped. The legacy byte-cut measured in
     * bytes and could split a multi-byte character straddling the cut
     * offset, putting an invalid UTF-8 sequence into the error line
     * (shell-032). Length is now counted in UTF-8 codepoints.
     *
     * mbstring is the composer-declared primary; the /u-regex fallback
     * keeps the cut correct on hosts built without it (upstream history
     * in AGENTS.md), and the byte-cut survives as the last resort for
     * malformed input: a "\xff" tail may orphan bytes at the cut but the
     * helper never fatals, so the validation error itself stays
     * deliverable.
     */
    private static function truncateForDisplay(string $value, int $maxChars): string
    {
        if (strlen($value) <= $maxChars) {
            return $value; // cannot exceed the char budget in any encoding
        }

        if (function_exists('mb_substr') && mb_check_encoding($value, 'UTF-8')) {
            if (mb_strlen($value, 'UTF-8') <= $maxChars) {
                return $value; // multi-byte but short: the whole value fits
            }
            return mb_substr($value, 0, $maxChars, 'UTF-8') . '…';
        }

        // No usable mbstring path. A malformed subject makes preg_match()
        // return false without a warning on PHP 8 (PREG_BAD_UTF8_ERROR);
        // 0 means fewer than $maxChars + 1 codepoints exist; 1 means the
        // captured head is a clean $maxChars-codepoint cut.
        $matched = preg_match('/\A(.{' . $maxChars . '})(.)/us', $value, $m);
        if ($matched === 1) {
            return $m[1] . '…';
        }
        if ($matched === 0) {
            return $value;
        }

        return substr($value, 0, $maxChars) . '…';
    }

    /**
     * Extract a DB-symbol equivalence map (option 4 of the retired
     * ORM/DB-semantic-dedup plan — retirement note in
     * {@see Config::$dbAware}) from a parsed config and
     * the override dict, lower-casing keys. Entries outside the
     * admitted shape REFUSE naming the offender — the SAME sentence
     * {@see self::admitDbSymbols()} speaks for the config-file lane,
     * re-voiced through the provenance dialect extractDriftVocabulary()
     * established for this method's three tiers (' (from overrides)',
     * ' (from config file)', ' (from profile)'). Nothing vanishes in
     * silence (shell-012: the two bare `continue`s used to swallow a
     * typo'd op like 'delet' while the file lane refused loudly); the
     * programmatic lanes raise InvalidArgumentException, the fail-fast
     * idiom, which the CLI's shared catch arms still render as the
     * conventional friendly exit 2.
     *
     * The override path accepts a single composite key
     * (`db_symbols_methods` / `db_symbols_functions`) so callers
     * built from CLI flags or programmatic config can flatten the
     * nested shape.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $overrides
     * @param array<string,mixed> $profileOverrides
     * @return array<string,string>
     */
    private function extractDbSymbols(array $data, array $overrides, array $profileOverrides, string $bucket): array
    {
        // once-S27 tier order for the packs: CLI dict -> config file ->
        // profile -> nothing. A file that names THIS bucket replaces the
        // profile's pack wholesale (the shadow note covers it); a file
        // that names only the other bucket leaves this one's profile pack
        // live.
        $direct = $overrides['db_symbols_' . $bucket] ?? null;
        $where  = ' (from overrides)';
        if (!is_array($direct)) {
            $section  = $data['db_symbols'] ?? null;
            $fromFile = is_array($section) && is_array($section[$bucket] ?? null) ? $section[$bucket] : null;
            if ($fromFile !== null) {
                $direct = $fromFile;
                $where  = ' (from config file)';
            } elseif (is_array($profileOverrides['db_symbols_' . $bucket] ?? null)) {
                $direct = $profileOverrides['db_symbols_' . $bucket];
                $where  = ' (from profile)';
            } else {
                $direct = [];
                $where  = '';
            }
        }
        $allowed = [
            \Phpdup\Normalization\DbOpRegistry::OP_READ,
            \Phpdup\Normalization\DbOpRegistry::OP_WRITE,
            \Phpdup\Normalization\DbOpRegistry::OP_DELETE,
            \Phpdup\Normalization\DbOpRegistry::OP_EXECUTE,
            \Phpdup\Normalization\DbOpRegistry::OP_QUERY,
        ];
        $out = [];
        foreach ($direct as $name => $op) {
            if (!is_string($name) || $name === '') {
                throw new \InvalidArgumentException("db_symbols.$bucket keys must be non-empty strings$where");
            }
            if (!is_string($op) || !in_array($op, $allowed, true)) {
                throw new \InvalidArgumentException(
                    "db_symbols.$bucket.$name must be one of " . implode('|', $allowed) . "$where",
                );
            }
            $out[strtolower($name)] = $op;
        }
        return $out;
    }

    /**
     * Item 4.1 (r1 M-1): the drift_flags analysis vocabulary. Tier order
     * mirrors the db-symbol packs: CLI dict -> config file -> profile ->
     * inert default. A layer that names the block REPLACES it wholesale
     * (the block is one analysis stance, not a per-key blend). Canonical
     * shape: four list<string> keys; the profiles' nested `_description`
     * annotation is accepted and stripped here. Malformed payloads refuse
     * loudly — the analyzer is only ever fed a validated vocabulary.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $overrides
     * @param array<string,mixed> $profileOverrides
     * @return array{predicates:list<string>,sanitizers:list<string>,auth:list<string>,options:list<string>}
     */
    private function extractDriftVocabulary(array $data, array $overrides, array $profileOverrides): array
    {
        $block  = $overrides['drift_flags'] ?? $data['drift_flags'] ?? $profileOverrides['drift_flags'] ?? null;
        $source = array_key_exists('drift_flags', $overrides) ? ' (from overrides)'
            : (array_key_exists('drift_flags', $data) ? ' (from config file)'
                : (array_key_exists('drift_flags', $profileOverrides) ? ' (from profile)' : ''));
        if ($block === null) {
            return self::canonicalizeDriftVocabulary([], '');
        }
        return self::canonicalizeDriftVocabulary($block, $source);
    }

    /**
     * Validate + canonicalize one drift_flags block. Public-facing errors
     * carry the layer provenance in $where (same voice as validate()).
     *
     * @return array{predicates:list<string>,sanitizers:list<string>,auth:list<string>,options:list<string>}
     */
    private static function canonicalizeDriftVocabulary(mixed $block, string $where): array
    {
        if (!is_array($block)) {
            throw new \RuntimeException("drift_flags must be an object{$where}");
        }
        $assertList = static function (mixed $v, string $path) use ($where): void {
            if (!is_array($v)) {
                throw new \RuntimeException("$path must be an array{$where}");
            }
            $i = 0;
            foreach ($v as $key => $item) {
                if ($key !== $i++) {
                    throw new \RuntimeException("$path must be a list (no string keys){$where}");
                }
                if (!is_string($item) || $item === '') {
                    throw new \RuntimeException("$path must contain non-empty strings{$where}");
                }
            }
        };

        $allowedKeys = ['predicates', 'sanitizers', 'auth', 'options', '_description'];
        foreach (array_keys($block) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new \RuntimeException(
                    "Unknown config key 'drift_flags.{$key}' (allowed: " . implode('|', $allowedKeys) . "){$where}",
                );
            }
        }
        // The profiles' nested note is admitted and stripped — but it is
        // still a STRING door (the schema-parity belt probes validate with
        // off-kind values for every documented sub-property, so the loader
        // must refuse a non-string _description, never silently ignore it).
        if (array_key_exists('_description', $block)) {
            if (!is_string($block['_description']) || trim($block['_description']) === '') {
                throw new \RuntimeException("drift_flags._description must be a non-empty string{$where}");
            }
        }

        $out = ['predicates' => [], 'sanitizers' => [], 'auth' => [], 'options' => []];
        foreach ($out as $key => $_) {
            $value = $block[$key] ?? [];
            $assertList($value, "drift_flags.{$key}");
            /** @var list<string> $value */
            $out[$key] = $value;
        }

        $allowedPredicates = [
            \Phpdup\Architecture\Analyzers\DriftAnalyzer::PREDICATE_GUARD,
            \Phpdup\Architecture\Analyzers\DriftAnalyzer::PREDICATE_SANITIZER,
            \Phpdup\Architecture\Analyzers\DriftAnalyzer::PREDICATE_LITERAL,
            \Phpdup\Architecture\Analyzers\DriftAnalyzer::PREDICATE_ODD_ONE_OUT,
        ];
        foreach ($out['predicates'] as $predicate) {
            if (!in_array($predicate, $allowedPredicates, true)) {
                throw new \RuntimeException(
                    'drift_flags.predicates entry ' . "'$predicate' must be one of "
                    . implode('|', $allowedPredicates) . $where,
                );
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $data
     * @return list<string>
     */
    private function extractNormalizationPlugins(array $data): array
    {
        $norm = $data['normalization'] ?? null;
        if (!is_array($norm)) return [];
        $list = $norm['plugins'] ?? null;
        if (!is_array($list)) return [];
        $out = [];
        foreach ($list as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * Walk each scan path looking for `.phpdup.json` files and return a map
     * of {realpath(dir) → override-dict}. The dicts are validated via
     * {@see validate()} so misconfigured per-directory files fail loudly
     * at load time rather than mid-pipeline.
     *
     * shell-010 — two walk fixes:
     *  - EXCLUDES ARE HONOURED. Every entry is tested against the SAME
     *    resolved exclude list (hence the same segment-safe glob dialect:
     *    the decision goes through FileScanner::isExcluded(), not a second
     *    compiler) that the scanner will later apply, so ConfigLoader never
     *    reads files or directories the scan will refuse. Excluded trees are
     *    pruned BEFORE descent: a stock run no longer costs 5.8× a whole
     *    FileScanner pass just to discover (452.7 ms vs 77.5 ms on a
     *    25.5k-entry tree), and a third-party package that ships its own
     *    stale or broken `.phpdup.json` inside vendor/ can no longer poison
     *    the user's run.
     *  - UNUSABLE FILES DEGRADE, THEY DO NOT ABORT. A discovered config that
     *    cannot be consumed (oversized, unreadable, broken JSON, not a JSON
     *    object) is skipped with a note (skipNotes() + STDERR) and the run
     *    continues — the same environment-skip policy the walk already
     *    keeps for unreadable directories. This is a deliberate, disclosed
     *    user-visible change: such a file inside an INCLUDED directory used
     *    to throw and exit 2. Valid-but-misconfigured files (unknown keys,
     *    out-of-range values, the root-only stance-key refusals below) keep
     *    throwing: once excluded trees are never read, failing loudly on a
     *    subtree the user DID ask to scan carries no false-positive risk,
     *    and shell-S22's root-only posture pins the throw. Root-only now
     *    covers two families: report-level stance keys (refused above) and
     *    the path/ref-bearing write-target keys baseline/baseline_out/
     *    diff_base/debug_log (shell-026), likewise refused here and absent
     *    from the per-dir admit list in shapeOverrides().
     *
     * shell-S31 (php-dup-finder-shell-044) extends the degrade-not-abort
     * family with the containment model the scan walk has kept since
     * shell-006: a discovered `.phpdup.json` that is itself a symlink is
     * REFUSED before decodeConfigFile reads it — any link candidate skips
     * with a note (the shared FileScanner::symlinkEscapeReason predicate
     * words the escaping/dangling cases; an in-tree link is refused by the
     * strict rule that configs must be regular files). Without the gate a
     * planted link either admitted a foreign payload under the inner
     * directory's key, or — a valid-but-refused object — threw out of the
     * inner try (which only catches UnexpectedValueException) and aborted
     * the whole scan with exit 2.
     *
     * Found files override only the subtree rooted at their directory;
     * the actual layered merge happens in {@see Config::effectiveFor()}.
     * once-S28 (php-dup-finder-once-032): a found file's `exclude` and
     * `exclude_reset` are now ALSO applied at scan time — ScanningStage
     * feeds the map to {@see \Phpdup\Scanning\FileScanner} as a
     * subtree-scoped overlay, so an excluded nested subtree never enters
     * the scan census and a resetting subtree re-roots. Discovery itself
     * stays governed by the resolved ROOT exclude list only: a config
     * inside a root-excluded tree is never read, noted, or able to
     * resurrect the pruned tree from within it.
     *
     * @param list<string> $paths
     * @param list<string> $excludeGlobs  the exact resolved list Config hands
     *        to FileScanner (append-merge semantics already applied), so the
     *        two walks prune identically
     * @return array<string, array<string, mixed>>
     */
    private function discoverPerDirectoryOverrides(array $paths, array $excludeGlobs): array
    {
        $out = [];
        // One shared compiled exclude gate for every root. warnOnSkip: false —
        // this instance only answers isExcluded(); every note below comes from
        // ConfigLoader's own recorder.
        $gate = new \Phpdup\Scanning\FileScanner($excludeGlobs, warnOnSkip: false);
        foreach ($paths as $root) {
            // Same yardstick as FileScanner::scan(): ONE shared
            // FileScanner::normalizeRoot() strips a trailing '/' and keeps a
            // lone "/" root whole — this line used to hand-roll the guard
            // while citing a rule FileScanner did not itself follow
            // (shell-S30 / php-dup-finder-shell-031; the comment now names
            // the call that makes it true of both sides).
            $root = \Phpdup\Scanning\FileScanner::normalizeRoot($root);
            if (!is_dir($root)) {
                continue;
            }
            // shell-S31 (php-dup-finder-shell-044): canonical yard-stick for
            // the link-containment gate below, bound per root exactly as
            // FileScanner::scan() binds it (shell-006 posture): is_dir()
            // above proved the path resolves, so realpath() only fails on
            // exotic races — the literal root is then the best available
            // yard-stick, same fallback the scan walk takes.
            $rootReal = realpath($root);
            if ($rootReal === false) {
                $rootReal = $root;
            }
            try {
                $dirIt = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
            } catch (\UnexpectedValueException $e) {
                // Root exists but cannot be opened (permissions, mid-walk race):
                // skip this path. An escaping SPL UnexpectedValueException (a
                // RuntimeException) would otherwise be misclassified by the CLI
                // layer as invalid config and re-badged as exit 2.
                continue;
            }
            // Env robustness: real-world scan trees legitimately contain
            // subtrees this user cannot read (other users' dirs, chmod-000
            // seats). Descent is limited to readable directories so an
            // unreadable branch is SKIPPED, never fatal.
            $filter = new \RecursiveCallbackFilterIterator(
                $dirIt,
                static function (\RecursiveDirectoryIterator|\SplFileInfo|string $current) use ($gate, $root): bool {
                    // Psalm models every value the inner iterator may hand a
                    // RecursiveCallbackFilterIterator callback (entry, child
                    // iterator, string key); only SplFileInfo carries
                    // permissions, everything else passes through untouched.
                    if (!$current instanceof \SplFileInfo) {
                        return true;
                    }
                    // shell-010: prune anything the scanner would exclude.
                    // A pruned directory is never descended, so configs
                    // inside it are never read, never validated, never noted.
                    if (self::isExcludedUnder($gate, $root, $current)) {
                        return false;
                    }
                    return $current->isDir() ? $current->isReadable() : true;
                }
            );
            $iter = new \RecursiveIteratorIterator($filter);
            try {
                foreach ($iter as $file) {
                    if (!$file instanceof \SplFileInfo) continue;
                    if ($file->getBasename() !== '.phpdup.json') continue;
                    if (!$file->isFile()) continue;

                    // shell-S31 (php-dup-finder-shell-044): symlink refusal,
                    // BEFORE decodeConfigFile opens anything. The plan-body
                    // stance is the strict union of the finding's two arms:
                    // any is_link() candidate is refused, and FileScanner's
                    // shared containment predicate (the same walk that let
                    // the scan itself name a planted link's escape) decides
                    // what the note says about it — no re-implemented realpath
                    // walk. A link resolving INSIDE the tree is refused too:
                    // unlike scanned PHP, a config STEERS the run, and the
                    // tree the user pointed at — not a link's target — owns
                    // what its directories say. Skipping here (not throwing)
                    // is the whole point: the link's payload used to reach
                    // validate() un-gated, so one planted symlink to a valid-
                    // but-refused object escaped the inner try (which catches
                    // only UnexpectedValueException) as a propagating
                    // RuntimeException and aborted the ENTIRE scan with
                    // exit 2 — or worse, a well-formed foreign payload was
                    // ADMITTED under the inner directory's key.
                    if ($file->isLink()) {
                        $containment = \Phpdup\Scanning\FileScanner::symlinkEscapeReason($file, $rootReal);
                        $this->addSkipNote(
                            'skipped unusable per-directory config ' . $file->getPathname() . ' ('
                            . ($containment !== null
                                ? 'symlink: ' . $containment
                                : 'symlink: per-directory configs must be regular files')
                            . ')'
                        );
                        continue;
                    }

                    // shell-010 + shell-029: an unusable discovered config —
                    // oversized, unreadable (the n-R2-2 race case; the reason
                    // is now stated instead of swallowed), broken JSON, or a
                    // non-object — skips with a note and the run continues.
                    $payload = self::decodeConfigFile($file->getPathname());
                    if (is_string($payload)) {
                        $this->addSkipNote(
                            'skipped unusable per-directory config ' . $file->getPathname() . " ($payload)"
                        );
                        continue;
                    }
                    // Re-use the same validator so per-directory files can't
                    // smuggle in misspelled keys or out-of-range values.
                    $this->validate($payload, $file->getPathname());

                    // Item 1.1 (§5a): fingerprint_id_mode is ROOT-ONLY, and
                    // the key is deliberately absent from shapeOverrides().
                    // Refused here (not silently dropped) because per-dir
                    // mode mixing would mint two incompatible bag species
                    // for one shared candidate index / TED gate comparison
                    // and one warm cache — the exact silent-misfeed class
                    // this knob's cache-key packet exists to prevent.
                    if (array_key_exists('fingerprint_id_mode', $payload)) {
                        throw new \RuntimeException(
                            "fingerprint_id_mode is not a per-directory key (root phpdup.json only): "
                            . $file->getPathname()
                        );
                    }

                    // Item 5.1 (review m-1): scope and score_mode are
                    // report-level stances chosen once per run — like
                    // fingerprint_id_mode, they are deliberately absent from
                    // shapeOverrides() and refused here instead of silently
                    // dropped. A misplaced per-directory "scope" would
                    // otherwise pass validate(), evaporate at shaping, and
                    // leave the user believing the subtree was scoped or
                    // re-scored when it never was.
                    foreach (['scope', 'score_mode'] as $stanceKey) {
                        if (array_key_exists($stanceKey, $payload)) {
                            throw new \RuntimeException(
                                $stanceKey . ' is not a per-directory key (root phpdup.json only): '
                                . $file->getPathname()
                            );
                        }
                    }

                    // Item 1.2: max_ted_size joins the root-only stance family
                    // (same posture as fingerprint_id_mode — absent from
                    // shapeOverrides(), refused loudly here rather than
                    // silently dropped at the shape step). A candidate pair
                    // spans TWO blocks that may live in different directories,
                    // so a per-directory TED cap is ambiguous by construction:
                    // whichever dir's value won, the other dir's blocks would
                    // be judged under a cap its author never chose — the exact
                    // silent-misfeed class these refusals exist to prevent.
                    if (array_key_exists('max_ted_size', $payload)) {
                        throw new \RuntimeException(
                            'max_ted_size is not a per-directory key (root phpdup.json only): '
                            . $file->getPathname()
                        );
                    }

                    // Item 5.4: max_hole_coverage rides the same root-only
                    // posture — a cluster spans members from many dirs, and
                    // the re-expression threshold is a stance about the ONE
                    // final report, not about a subtree.
                    if (array_key_exists('max_hole_coverage', $payload)) {
                        throw new \RuntimeException(
                            'max_hole_coverage is not a per-directory key (root phpdup.json only): '
                            . $file->getPathname()
                        );
                    }

                    // once-S54: the private-range SSRF opt-in is ROOT-
                    // ONLY. Discovery lets any directory plant a file,
                    // so a subtree flip of ml_pair_allow_private would
                    // silently relax the posture of a URL the operator
                    // (or the root config) chose. Refused loudly, same
                    // stance family as the knobs above; absent from
                    // shapeOverrides().
                    if (array_key_exists('ml_pair_allow_private', $payload)) {
                        throw new \RuntimeException(
                            'ml_pair_allow_private is not a per-directory key (root phpdup.json only): '
                            . $file->getPathname()
                        );
                    }

                    // shell-S22 (shell-026, ENGINE-SEC out-of-group 2): the
                    // PATH/REF-BEARING family is root-only. These four keys
                    // steer WRITES and EXTERNAL references — debug_log names
                    // the file the run logs into, baseline/baseline_out name
                    // files read and overwritten, diff_base becomes argv of a
                    // git call. No subtree config may choose them: the
                    // discovery walk lets any directory plant such a file, so
                    // a future per-dir-aware consumer would inherit
                    // attacker-chosen file targets. Refused loudly (same
                    // posture as the stance family above), and the keys are
                    // absent from shapeOverrides() — the derived per-file
                    // Config copy can no longer receive them at all.
                    foreach (['baseline', 'baseline_out', 'diff_base', 'debug_log'] as $pathKey) {
                        if (array_key_exists($pathKey, $payload)) {
                            throw new \RuntimeException(
                                $pathKey . ' is not a per-directory key (root phpdup.json only): '
                                . $file->getPathname()
                            );
                        }
                    }

                    // once-S67 (php-dup-finder-once-077): the ADMISSION
                    // TOTALITY roster. A subtree config may only carry keys
                    // the per-file Config copy truly honors — the middle
                    // state this item closes was keys admitted by the old
                    // shapeOverrides() loop, counted as "consumed" by the
                    // belt's property-move proxy, and then never observed by
                    // any per-file reader (the root-only readers receive the
                    // ROOT config). REFUSED_PER_DIRECTORY is every remaining
                    // KNOWN_KEYS member: neither admitted by shapeOverrides()
                    // nor refused by the dedicated era arms above (the
                    // fingerprint_id_mode / scope / score_mode root-only
                    // stances, the max_ted_size and
                    // max_hole_coverage caps, the ml_pair_allow_private
                    // SSRF door, and the baseline / baseline_out / diff_base
                    // / debug_log write-and-external-reference family). The
                    // keys gathered into the roster over its life ride one
                    // shared law — a subtree value that no per-file reader
                    // observes must not be allowed to pretend to work; it is
                    // refused loudly instead (root-Config-only readers,
                    // whole-run stances inert per-subtree because clusters,
                    // reports and gates span the entire run, run-wide census
                    // knobs, and the suppression registers). lazy_ast
                    // specifically: RefactorStage mints the AST loader from
                    // the ROOT flag alone, so a per-directory true would
                    // unload ASTs the run then could never reload. The full
                    // census — the counts, the admitted/refused/era-arms
                    // partition, and the KNOWN_KEYS = admitted ∪ refused ∪
                    // era-arms equation — lives on the constant's docblock,
                    // pinned doc-vs-code in both directions by
                    // tests/Unit/Cli/AdmissionTotalityDocblockBeltTest.php.
                    // Same loud posture, same message voice as the stance
                    // and path/ref families above.
                    foreach (self::REFUSED_PER_DIRECTORY as $refuseKey) {
                        if (array_key_exists($refuseKey, $payload)) {
                            throw new \RuntimeException(
                                $refuseKey . ' is not a per-directory key (root phpdup.json only): '
                                . $file->getPathname()
                            );
                        }
                    }

                    // Item 7.1: a per-directory 'kinds' roster may name PHP
                    // extraction kinds (the worker honors it per subtree), but
                    // it cannot arm the token tier: the scanner's second gate
                    // and the harvest read the ROOT config once — 'text' in a
                    // nested file would silently do nothing. Refuse it loud in
                    // the same voice as the families above; arm the tier in the
                    // root phpdup.json (or with --kinds).
                    $kindNames = $payload['kinds'] ?? $payload['allowed_kinds'] ?? [];
                    if (is_array($kindNames)) {
                        foreach ($kindNames as $kindName) {
                            if ($kindName === \Phpdup\Extraction\BlockExtractor::TEXT_KIND) {
                                throw new \RuntimeException(
                                    "kinds:'text' is not a per-directory key (the token tier arms the scan and the harvest run-wide; root phpdup.json or --kinds only): "
                                    . $file->getPathname()
                                );
                            }
                        }
                    }

                    $dir = realpath($file->getPath());
                    if ($dir === false) {
                        continue;
                    }
                    $dict = $this->shapeOverrides($payload);
                    $out[$dir] = $dict;
                    // sh-06 (php-dup-finder-shell-006): every ACCEPTED layer
                    // announces itself — the file that steers a subtree is
                    // exactly who the "0 files" census needs to name. One
                    // note per accepted layer (path + the admitted key list,
                    // never a per-key spam line), minted on the disclosure
                    // channel: STDERR under warnOnSkip so the default run
                    // sees the why, drained by Command into the run's
                    // scan-notes surface so the census, the JSON summary
                    // and the demanded sinks carry it too. The key list is
                    // the ADMISSION answer (shapeOverrides' emitted keys,
                    // which is what the per-file copy actually carries —
                    // 'kinds' surfaces as its emitted 'allowed_kinds'
                    // spelling, honest to the dict the subtree actually
                    // steers with).
                    $this->addPerDirectoryConfigNote(
                        'per-directory config active: ' . $file->getPathname()
                        . ' steers its subtree (admitted keys: '
                        . ($dict === [] ? 'none' : implode(', ', array_keys($dict)))
                        . ')'
                    );
                }
            } catch (\UnexpectedValueException $e) {
                // A directory went unreadable/vanished between list and descend
                // (race): keep whatever this root yielded so far and move on.
                // Misconfigured per-directory configs still throw
                // RuntimeException above (config errors stay exit 2); directory
                // environment errors stay silent, unusable CONFIG FILE errors
                // are noted (shell-010).
                continue;
            }
        }
        return $out;
    }

    /**
     * Read and JSON-decode a config file under the size cap (shell-029).
     * Shared by both consumers: the root leg of {@see load()} turns a
     * failure into a RuntimeException (invalid config → documented exit 2),
     * discovery degrades it to a skip note (shell-010).
     *
     * The cap is enforced by BOUNDED READ — an oversized file is detected
     * without ever being slurped whole. JSON_THROW_ON_ERROR makes the real
     * failure (e.g. "Maximum stack depth exceeded", "Syntax error") part of
     * the reason instead of the old blanket "not valid JSON", and the
     * depth limit keeps a pathological nesting from recursing into the
     * parser's own stack exhaustion.
     *
     * Public since shell-S06 (php-dup-finder-shell-007): this is THE one
     * bounded, loud config-file decode. The `--validate-config` door routes
     * through it instead of keeping an ad-hoc file_get_contents +
     * unbounded json_decode, so cap, depth bound, and the cannot-read /
     * not-valid-JSON distinction (a stream failure now names the OS reason
     * rather than laundering into "not valid JSON") are shared by every
     * config-file consumer. E-28 (once-181) adds the ROOT-SHAPE arm to the
     * same seam: a JSON array root is refused here, so the root config, the
     * validate probe, per-directory discovery and the profile packs all
     * answer 'config root must be a JSON object' instead of admitting `[]`
     * silently or blaming a phantom key '0'. The seam never opens a
     * non-regular file —
     * callers gate with is_file() first, and a FIFO open would block.
     *
     * @return array<array-key,mixed>|string the decoded payload on success,
     *         or a human-readable reason WITHOUT the path on failure (the
     *         callers compose it; per-directory notes name the file once)
     */
    public static function decodeConfigFile(string $path): array|string
    {
        error_clear_last();
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 'could not be read' . self::lastStreamReason();
        }
        $bytes = @stream_get_contents($handle, self::MAX_CONFIG_FILE_BYTES + 1);
        fclose($handle);
        if ($bytes === false) {
            return 'could not be read' . self::lastStreamReason();
        }
        if (strlen($bytes) > self::MAX_CONFIG_FILE_BYTES) {
            return sprintf('exceeds the size cap of %d bytes', self::MAX_CONFIG_FILE_BYTES);
        }
        try {
            $decoded = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return sprintf('is not valid JSON (%s)', $e->getMessage());
        }
        if (!is_array($decoded)) {
            return sprintf('is not a JSON object (got %s)', get_debug_type($decoded));
        }
        // E-28 (php-dup-finder-once-181): a JSON ARRAY root survives the arm
        // above — PHP decodes a list into a PHP array too, so `[]` used to
        // ride on as a silently-empty config and `['foo']` crashed
        // downstream: the root leg blamed the phantom "Unknown config key
        // '0'", and a per-directory list threw out of the discovery walk
        // (whose inner try catches only UnexpectedValueException) and
        // aborted the whole scan. The root shape is decided by its OPENING
        // BYTE, not by the decoded value — array_is_list() cannot tell `{}`
        // from `[]` (both decode to the empty array) and would refuse the
        // legitimate all-defaults `{}` document. A schema-valid root can
        // only be `{...}` (object) or `[...]` (list), and a scalar root
        // never reaches here (the arm above owns it), so the sniff is the
        // complete gate. Whitespace-legal by JSON's own leading-ws rule.
        if (str_starts_with(ltrim($bytes, " \t\n\r"), '[')) {
            return 'has a JSON array root (config root must be a JSON object)';
        }
        return $decoded;
    }

    /**
     * The OS reason carried by the stream warning a suppressed read call
     * just recorded ('fopen(/p): Failed to open stream: Permission denied'
     * → ' (Permission denied)'), so a cannot-read refusal names what the
     * kernel actually answered (shell-S06). Falls back to the bare phrase
     * when no warning was recorded — the refusal never DEPENDS on warning
     * text, only decorates with it.
     */
    private static function lastStreamReason(): string
    {
        $error = error_get_last();
        $message = $error === null ? '' : $error['message'];
        if ($message === '') {
            return '';
        }
        $needle = 'Failed to open stream: ';
        $at = strpos($message, $needle);
        return $at === false
            ? ' (' . $message . ')'
            : ' (' . substr($message, $at + strlen($needle)) . ')';
    }

    /**
     * Whether a walked entry matches the exclude list the scanner will
     * apply (shell-010). The match string is built exactly like
     * FileScanner's own filter callback does it — root-relative, a
     * trailing '/' on directories — and the decision goes through
     * FileScanner::isExcluded(), so the two walks cannot drift apart:
     * what the scan will not read, discovery will not read either.
     */
    private static function isExcludedUnder(
        \Phpdup\Scanning\FileScanner $gate,
        string $root,
        \SplFileInfo $entry
    ): bool {
        $rel = self::relpathUnder($entry->getPathname(), $root);
        if ($rel === '') {
            return false;
        }
        return $entry->isDir() ? $gate->isExcluded($rel . '/') : $gate->isExcluded($rel);
    }

    /**
     * Path of a walked entry relative to its scan root — mirrors the
     * private FileScanner::relpath() by construction (both walks must
     * measure "relative" the same way or excludes drift).
     */
    private static function relpathUnder(string $abs, string $root): string
    {
        if (str_starts_with($abs, $root . '/')) {
            return substr($abs, strlen($root) + 1);
        }
        if ($abs === $root) {
            return '';
        }
        return $abs;
    }

    /**
     * Map the on-disk JSON shape (e.g. `optional_blocks: { containment: 0.9 }`)
     * to the flat override-dict shape that {@see Config::withOverrides()} accepts
     * (e.g. `optional_blocks_containment => 0.9`).
     *
     * The loop below IS the per-directory admit list — and after once-S67
     * (php-dup-finder-once-077) it is an HONEST one: every key it emits is a
     * key Config::effectiveFor() truly applies per subtree, because each one
     * reaches a reader that consumes the per-file copy (PreprocessWorker's
     * tooling, BlockAstLoader, or FileScanner's exclude overlay). The emit
     * set used to carry thirteen further keys — the cluster stances (
     * similarity_threshold, tree_threshold, min_cluster_impact, max_df,
     * candidate_budget), the report/gate stances (sort, fail_on_impact,
     * max_clusters) and all five optional_blocks_* sub-keys — whose ONLY
     * readers receive the ROOT config, so a subtree value was moved into the
     * map, counted as "consumed" by the belt's property-move proxy, and then
     * vanished. Those keys are refused in discovery now, alongside the keys
     * that steer writes or external references (baseline, baseline_out,
     * diff_base, debug_log — removed by shell-S22, shell-026) and the stance
     * family. The belt guard (tests/Unit/Cli/PerDirOverrideBeltTest.php)
     * pins the emitted set here AND the admission totality: every KNOWN_KEYS
     * member is either emitted-and-live or refused, never silently dropped.
     *
     * once-S70 (php-dup-finder-once-141) shrank the admit list by one more:
     * db_symbols WAS emitted-and-live (its per-subtree pack reached the
     * worker's DbOpCanonicalizer through the per-file copy) — but being live
     * was never the whole test, being SCAN-LOCAL is. A subtree pack re-
     * classifies tier names for DbOpRegistry::requiresReceiverEvidence(),
     * steering the one whole-run clustering pass by directory, so it joins
     * the refused stance family in REFUSED_PER_DIRECTORY rather than hiding
     * in an honest-looking admit list.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function shapeOverrides(array $data): array
    {
        $out = [];
        foreach (['min_block_size', 'max_block_size', 'normalization_mode',
                  'ngram_size', 'exclude', 'exclude_reset'] as $k) {
            if (array_key_exists($k, $data)) {
                $out[$k] = $data[$k];
            }
        }
        if (array_key_exists('kinds', $data)) {
            $out['allowed_kinds'] = $data['kinds'];
        }
        // once-S67: db_aware and trinity_collapse were already admitted in
        // substance — Config::withOverrides() has honored isset legs for
        // them since the gate-era wiring — but the per-dir loop never named
        // them, so subtree files could not carry them. They fold into the
        // worker tooling key — the `$toolFor` key in `PreprocessWorker::processStream()` (src/Parallel/PreprocessWorker.php:233) — and
        // the per-file IndexStore cache key, so per-subtree values are
        // cache-safe by the same construction as normalization_mode.
        if (isset($data['db_aware']) && is_bool($data['db_aware'])) {
            $out['db_aware'] = $data['db_aware'];
        }
        if (isset($data['trinity_collapse']) && is_bool($data['trinity_collapse'])) {
            $out['trinity_collapse'] = $data['trinity_collapse'];
        }
        // once-S70 (php-dup-finder-once-141): db_symbols is NOT admitted.
        // It used to fold into db_symbols_methods/functions and merge ON TOP
        // of the root map per subtree — admitted-and-LIVE, which IS the
        // crime here: a subtree pack re-classifying a generic tier name with
        // an informative op flips DbOpRegistry::requiresReceiverEvidence()
        // for that directory only, so two identical blocks canonicalize
        // differently by location and the one whole-run clustering pass is
        // steered invisibly. Same member-dependent analysis-stance family as
        // accepted/drift_flags in REFUSED_PER_DIRECTORY; discovery refuses
        // the key before this method ever sees such a payload. The root
        // phpdup.json, the profile packs and the CLI/programmatic override
        // dict (extractDbSymbols()'s three tiers) remain the live channels.
        // shell-S22: debug_log is NOT admitted (path/ref-bearing root-only
        // family, shell-026) — discovery refuses it before this method ever
        // sees such a payload, and the key stays out of the emit list so the
        // per-file derived Config never copies it.
        if (array_key_exists('low_memory', $data)) {
            $out['low_memory'] = $data['low_memory'];
        }
        return $out;
    }

    /**
     * Every root-config key the loader admits — the `$known` set validate()
     * enforces and the complete property set docs/config-schema.json must
     * document. shell-S31 (php-dup-finder-shell-036): this used to be a
     * private local list "kept in sync by hand" with the schema and it
     * silently diverged (43 admitted keys vs 38 documented properties).
     * It is now PUBLIC so tests/Unit/Cli/ConfigSchemaParityTest.php pins the
     * two sets mechanically — any drift on either side fails the suite
     * instead of lying to schema consumers/IDEs.
     *
     * @var list<string>
     */
    public const KNOWN_KEYS = [
        'paths', 'exclude', 'exclude_reset',
        'min_block_size', 'max_block_size',
        'normalization_mode',
        'similarity_threshold', 'tree_threshold',
        'min_cluster_impact', 'max_df', 'ngram_size',
        'cache_dir', 'parallelism', 'workers',
        'incremental', 'lazy_ast',
        'kinds',
        'optional_blocks',
        'sort',
        'ted_weights',
        'report',
        'normalization',
        'db_aware',
        'trinity_collapse',
        'db_symbols',
        'scorer',
        'fingerprint_id_mode',
        'scope',
        'score_mode',
        'ir_threshold',
        'ml_pair_url',
        'ml_pair_threshold',
        'ml_pair_allow_private',
        // Item 8.2 (`phpdup audit`): the judgment-layer endpoint family.
        // Consumed ONLY by the audit command (analyze never reads them);
        // the token is env-only (PHPDUP_LLM_TOKEN) and deliberately not a
        // key — reports embed the config section.
        'llm_url',
        'llm_model',
        'llm_max_findings',
        'llm_allow_private',
        'debug_log',
        'low_memory',
        'fail_on_impact',
        'max_clusters',
        'candidate_budget',
        'candidate_mass_filter',
        'max_ted_size',
        'max_hole_coverage',
        'window_oversized',
        'honor_gitignore',
        'idiom_mining',
        'symbols_forced',
        'lsh_tier',
        'helper_adoption',
        // Item 3.5/3.3 (MINE-E): census-class demand knobs.
        'call_sequence',
        'literal_census',
        'baseline',
        'baseline_out',
        'diff_base', 'apply',
        // once-S199 (php-dup-finder-once-227): apply-artifact root — the
        // path sibling of 'apply' (nes door below; blank/control-byte
        // screens ride the shared Config ctor).
        'apply_dir',
        'accepted',
        'drift_flags',
        'history',
        'history_window_months',
        // shell-S45 (FUZZ-out[scanner-admission]): scan-admission ceiling —
        // root phpdup.json key, deliberately NO CLI flag (the plan rules a
        // run posture, not a per-invocation preference), consumed by
        // ScanningStage -> FileScanner, whose MAX_FILE_BYTES constant is the
        // default this key tunes.
        'max_file_size',
        'corpus_rollups',
        // Item 6.4 (THEME): theming demand knob.
        'themes',
        'scope_labels',
        // sh-26 (shell-028): serve-job cache posture. Read by the async
        // worker lane directly from the SERVE ROOT's phpdup.json — analyze's
        // load() never maps it into Config (llm_* precedent: read by its
        // lane only), so it rides no Config property and no cache-key
        // roster. A serve-lane posture, never a per-invocation or per-
        // subtree preference.
        'serve_use_cache',
    ];

    /**
     * once-S67 (php-dup-finder-once-077): the admission-totality roster —
     * CENSUS: 47 of the 67 KNOWN_KEYS members may NOT be carried by per-
     * directory `.phpdup.json` files; discovery refuses them loudly
     * ({@see discoverPerDirectoryOverrides()}). The equation, pinned doc-
     * vs-code in both directions by
     * tests/Unit/Cli/AdmissionTotalityDocblockBeltTest.php:
     * KNOWN_KEYS (67) = the 10 parents shapeOverrides() admits [exclude,
     * exclude_reset, min_block_size, max_block_size, normalization_mode,
     * ngram_size, kinds, db_aware, trinity_collapse, low_memory] + these
     * 47 + the 10 with dedicated era arms above the roster check
     * [fingerprint_id_mode, scope, score_mode, max_ted_size,
     * max_hole_coverage, ml_pair_allow_private, baseline, baseline_out,
     * diff_base, debug_log]. A new KNOWN_KEYS member that is neither
     * admitted nor refused fails the belt in BOTH directions — and so does
     * any edit that moves a roster without moving this census (the drift
     * once-118 caught: the shipped arithmetic read 65 = 10 + 45 + 10 after
     * the rosters had grown to 66 = 10 + 46 + 10). The admitted list is
     * verified against shapeOverrides() BEHAVIOR and the era-arms list
     * against the partition residual, so neither name list can rot into a
     * polite fiction either.
     *
     * Item 4.1 (r1 M-1) adds 'drift_flags' to the refused set: it is the
     * root-only analysis vocabulary arming the DriftAnalyzer predicates —
     * a per-directory subtree choosing which drift findings exist would
     * make the same report carry member-dependent analysis stances (the
     * same suppression-hazard family as 'accepted' below).
     *
     * Item 4.4 adds 'accepted' to the refused set: the suppression list is
     * a decision register, and per-directory discovery walks the scanned
     * tree — a subtree config choosing which findings vanish from the
     * report is exactly the attacker-controlled-suppression hazard the
     * path/ref family above was carved for. Root phpdup.json only.
     *
     * Item 4.2 adds 'history' + 'history_window_months' to the refused
     * set: the git correlation arms a whole-report sidecar (one blame/log
     * census per run over every cluster member); a per-directory flip
     * would mint a half-armed census — some members answerable, others
     * silently not — the same quiet-misfeed family as idiom_mining. Root
     * phpdup.json only (--history is the CLI arm, never a subtree stance).
     *
     * Item 5.1 adds 'scope_labels' to the refused set: the ladder counts
     * ONE scope census over the reported cluster set of the whole run
     * (and the member 'package' emission reads labels resolved against
     * the run's roots); a per-directory flip would mint a half-armed
     * census — scope_counts for some subtrees, silence for others — the
     * same quiet-misfeed family as corpus_rollups/history. Root
     * phpdup.json only (--scope-labels is the CLI arm, never a subtree
     * stance).
     */
    private const REFUSED_PER_DIRECTORY = [
        'paths', 'similarity_threshold', 'tree_threshold', 'min_cluster_impact',
        'max_df', 'cache_dir', 'parallelism', 'workers', 'incremental',
        'lazy_ast', 'sort', 'ted_weights', 'optional_blocks', 'report',
        'normalization', 'scorer', 'ir_threshold', 'ml_pair_url',
        // once-S199: 'apply_dir' joins the 'apply' family here — where the
        // artifacts land is a RUN posture, not a directory-local tuning; a
        // per-directory file naming an apply root would silently relocate
        // the whole run's write target through discovery.
        'ml_pair_threshold', 'apply', 'apply_dir', 'fail_on_impact', 'max_clusters',
        'candidate_budget', 'candidate_mass_filter', 'window_oversized',
        'honor_gitignore',
        'idiom_mining',
        // Item 3.4 (S4): one forced-symbol index per run — pairs span
        // directories, so a per-directory flip would arm the injection for
        // some subtrees only. Same refused family as idiom_mining.
        'symbols_forced',
        // once-S163 (ruling 2b): one LSH tier decision per run — the
        // candidate pair space is global, so a per-directory flip would arm
        // the tier for some subtrees only. Same refused family as
        // symbols_forced.
        'lsh_tier',
        'helper_adoption',
        // Item 3.5 (MINE-E): one call-sequence ledger per run — sequences
        // span directories, so a per-directory flip would mint rows for
        // some subtrees only. Same refused family as idiom_mining.
        'call_sequence',
        // Item 3.3 (MINE-E): one literal census per run — same class; the
        // census is corpus-wide counting, never a per-subtree stance.
        'literal_census',
        'accepted',
        'drift_flags',
        'history',
        'history_window_months',
        // shell-S45 (FUZZ-out[scanner-admission]): root-only scan posture.
        // The ceiling governs the very walk that DISCOVERS per-directory
        // config files, so a subtree value could never bind its own
        // discovery; a root-admitted file at or above the planting
        // directory would also escape the stance that named it. Admitted-
        // but-inert is the crime the whole refused roster exists to
        // prevent — refuse loud (candidate_budget/window_oversized family).
        'max_file_size',
        'corpus_rollups',
        // Item 6.4 (THEME): one theming pass over the reported findings
        // per run — themes group the whole summary, so a per-directory
        // flip would theme some findings only. Same refused family.
        'themes',
        // Item 5.1: one scope census per run — the ladder words, the
        // summary.scope_counts census and the member package labels are
        // run-wide, so a per-directory flip would count some clusters
        // only. Same refused family as corpus_rollups/themes.
        'scope_labels',
        // Item 8.2: the audit endpoint family is a run posture, not a
        // subtree stance — a per-directory flip would arm (or disarm) the
        // transport for some subtrees only, the same quiet-misfeed family
        // as ml_pair_*; all four keys are refused in subtree configs.
        'llm_url', 'llm_model', 'llm_max_findings', 'llm_allow_private',
        // once-S70 (php-dup-finder-once-141): db_symbols is a member-
        // dependent analysis-stance key like accepted/drift_flags, not a
        // scan-local knob. A subtree pack re-classifying a generic tier name
        // with an informative op flips DbOpRegistry::requiresReceiverEvidence
        // () for that directory only, so two identical blocks canonicalize
        // differently by location and the ONE whole-run clustering pass is
        // steered invisibly — the exact hazard the f97 asymmetry left open
        // when its siblings were refused. The roster mechanism is complete
        // here; root phpdup.json, profile packs and the override dict stay
        // the live channels (extractDbSymbols()'s three tiers).
        'db_symbols',
        // sh-26 (shell-028): the serve cache posture is a DAEMON-wide run
        // stance — the worker reads it once from the root document per job.
        // A subtree file could not arm it for its own directory (the lane
        // decision precedes every scan), so admitted-but-inert is the same
        // crime the whole refused roster exists to prevent. Root
        // phpdup.json only; never on the wire (Application::
        // REFUSED_PAYLOAD_KEYS keeps a client from flipping it remotely).
        'serve_use_cache',
    ];

    /**
     * once-S47 (php-dup-finder-once-114, leg 3) — the uniform admission
     * doors as ONE ordered table: the ~forty hand-copied
     * `if (array_key_exists(...)) { assert }` blocks that validate()
     * repeated key-after-key collapse into the rows below plus the loop
     * in {@see self::admitDoors()}.
     *
     * Row shape (uniform three slots, so every reader sees one shape):
     *   [0] door kind: 'int' | 'f01' | 'bool' | 'enum' | 'string' | 'nes'
     *   [1] int → floor (int); enum → admitted list; otherwise null
     *   [2] int → ceiling (?int, null = unbounded); otherwise null
     *
     * ORDER LAW: the row sequence is exactly the block sequence validate()
     * spoke before the fold — and validate() interleaves its special legs
     * (the min/max cross, optional_blocks, sort, the ml_pair/llm URL
     * doors, accepted, drift_flags, db_symbols, normalization, report) at
     * their original positions, so the GLOBAL evaluation order — the
     * first-violation answer a multi-violation payload gets — is
     * unchanged byte-for-byte, message-for-message.
     *
     * TOTALITY LAW (pinned by
     * tests/Unit/Cli/PerDirOverrideBeltTest.php): every key admitted by
     * validate() is either a row of this table or one of the enumerated
     * specials; the union equals self::KNOWN_KEYS, and this table carries
     * no key KNOWN_KEYS lacks. The numeric rows' domains equal the flat
     * NUMERIC_KEYS coercion table (minus the nested-only
     * optional_blocks_containment alias) — a bound that moved in one and
     * not the other is exactly the drift class this equation stops.
     */
    private const ADMISSION_DOORS = [
        'min_block_size'           => ['int', 1, null],
        'max_block_size'           => ['int', 1, null],
        'normalization_mode'       => ['enum', ['strict', 'default', 'aggressive'], null],
        'similarity_threshold'     => ['f01', null, null],
        'tree_threshold'           => ['f01', null, null],
        'min_cluster_impact'       => ['int', 0, null],
        'max_df'                   => ['f01', null, null],
        'ngram_size'               => ['int', 2, 10],
        'cache_dir'                => ['string', null, null],
        'parallelism'              => ['enum', ['auto', 'off', 'manual'], null],
        'workers'                  => ['int', 0, null],
        'candidate_budget'         => ['int', 0, null],
        'max_ted_size'             => ['int', 1, null],
        'max_hole_coverage'        => ['f01', null, null],
        'incremental'              => ['bool', null, null],
        'lazy_ast'                 => ['bool', null, null],
        'ted_weights'              => ['enum', \Phpdup\Similarity\EditCostModel::MODELS, null],
        'db_aware'                 => ['bool', null, null],
        'trinity_collapse'         => ['bool', null, null],
        'exclude_reset'            => ['bool', null, null],
        'low_memory'               => ['bool', null, null],
        // shell-S27 (php-dup-finder-shell-015): apply was admitted as a
        // $known key, defaulted, and shaped into the Config ctor — but
        // it had no door here, the only bool without one. A root config
        // carrying "apply": "yes" passed --validate-config with exit 0
        // and then died mid-run as a raw `Uncaught TypeError ...
        // ($apply)` at exit 255. This door makes both doors the friendly
        // exit 2; Command's load door additionally catches \TypeError as
        // a class (shell-S27).
        'apply'                    => ['bool', null, null],
        // F3 (item 0.5): same voice as the bool family — a non-boolean
        // here is a typo, and a typo must not silently flip the
        // mass-bound filter on or off.
        'candidate_mass_filter'    => ['bool', null, null],
        // Items 1.2 + 0.6: same voice — a non-boolean must not silently
        // flip the oversized-block posture (windows vs counted drops are
        // different block species, not a shade of the same one).
        'window_oversized'         => ['bool', null, null],
        // Item 5.2 .gitignore leg (W2a): same voice — 'true-ish' strings
        // must not silently flip which files the analyzer is allowed to
        // see at all.
        'honor_gitignore'          => ['bool', null, null],
        // Item 3.1 ingestion (MINE-D): same voice — a non-boolean must
        // not silently flip whether the run mines and ingests the idiom
        // census (an armed run reprocesses every file; flipping by
        // typo would trade a full census for a warm-replay zero).
        'idiom_mining'             => ['bool', null, null],
        // Item 3.4 (S4): same voice — a non-boolean must not silently
        // flip whether the run injects forced-symbol pairs into
        // candidate generation (an armed run changes which clusters
        // exist; flipping by typo trades a deterministic corpus for a
        // different one).
        'symbols_forced'           => ['bool', null, null],
        // once-S163 (ruling 2b): same voice — a non-boolean must not
        // silently flip whether the LSH/Bloom candidate tier opens the
        // second pair door (an armed run changes which candidates enter
        // scoring; flipping by typo trades a deterministic corpus for a
        // different one).
        'lsh_tier'                 => ['bool', null, null],
        // Item 3.2 adoption (MINE-D-2): same voice — a non-boolean must
        // not silently flip whether the run re-queries the census for
        // helper re-implementations (a typo trading a full adoption
        // ledger for a quiet none is the misfeed this family refuses).
        'helper_adoption'          => ['bool', null, null],
        // Item 4.2 (git-history correlation): same voice as the bool
        // family — a 'true'-ish typo must not silently arm git
        // subprocesses and a conditional summary key.
        'history'                  => ['bool', null, null],
        // The 'last N months' bound; >= 1 because a zero/negative
        // window would gate every history verdict to nothing.
        'history_window_months'    => ['int', 1, null],
        // shell-S45: the scan-admission ceiling in bytes; >= 1 because
        // a zero/negative ceiling would refuse every file — a typo,
        // never a posture (same shape as the max_ted_size bound).
        'max_file_size'            => ['int', 1, null],
        // Item 3.5 (MINE-E): same voice — a non-boolean must not
        // silently flip whether ordered callee sequences are mined
        // and reported (the census-family typo class).
        'call_sequence'            => ['bool', null, null],
        // Item 3.3 (MINE-E): same voice — a non-boolean must not
        // silently flip whether the literal/constant census is minted
        // and reported (the census-family typo class).
        'literal_census'           => ['bool', null, null],
        // Item 2.2 (ROLLUP): same voice — a non-boolean must not
        // silently flip whether the run pays the report-stage rollup
        // pass and grows the summary.rollups block.
        'corpus_rollups'           => ['bool', null, null],
        // Item 6.4 (THEME): same voice — a non-boolean must not
        // silently flip whether the run themes its reported findings
        // and grows the summary.themes block.
        'themes'                   => ['bool', null, null],
        // Item 5.1: same voice — a non-boolean must not silently flip
        // whether the run pays the ladder census and grows
        // summary.scope_counts / scope_ladder / member package keys.
        'scope_labels'             => ['bool', null, null],
        // sh-26 (shell-028): same bool voice as corpus_rollups/themes/
        // scope_labels — a non-boolean must not silently decide whether
        // the serve worker lane warms its caches or runs cold.
        'serve_use_cache'          => ['bool', null, null],
        'scorer'                   => ['enum', ['default', 'ir', 'behavioural'], null],
        // 'numbered' keeps every legacy byte stable; 'un-numbered' is
        // the item 1.1 (§5a) drift-tolerant mode. The third planned
        // value 'realnames' is NOT admitted until 1.1-follow-up ships
        // the normalization work behind it.
        'fingerprint_id_mode'      => ['enum', \Phpdup\Cli\Config::FINGERPRINT_ID_MODES, null],
        // Item 5.1: 'global' is the byte-identical legacy stance;
        // per-repo groups the ns double-dip by repo; typed rewards
        // cross-repo clones (audit posture).
        'score_mode'               => ['enum', \Phpdup\Cli\Config::SCORE_MODES, null],
        // Item 5.1: open-set value (any non-empty string): 'all',
        // 'single', 'multi', an item-5.1 ladder word
        // (intra-file|intra-package|cross-package|cross-repo), or an
        // exact repo label. Empty is the only shape error the loader
        // can see here; the ladder words ride ClusterScope::filter()
        // (closed-set, checked before the label branch).
        'scope'                    => ['nes', null, null],
        'ir_threshold'             => ['f01', null, null],
        // once-S54: shape-asserted BEFORE the URL leg in validate() so
        // the key consulted for policy is already known boolean.
        'ml_pair_allow_private'    => ['bool', null, null],
        'ml_pair_threshold'        => ['f01', null, null],
        // Item 8.2: the audit endpoint family — allow_private is
        // asserted BEFORE the URL leg (same once-S54 door order: the
        // key consulted for the address policy must already be known
        // boolean), and the URL admission is shape-only with zero
        // resolver calls — every message already speaks the llm_*
        // names via LlmClient's relabel.
        'llm_allow_private'        => ['bool', null, null],
        'llm_model'                => ['string', null, null],
        // The cost cap must be a real bound: 0 would silently ship a
        // whole audit with zero verdicts (the quiet-inert family),
        // so the domain starts at 1, capped at 1000 per the schema.
        'llm_max_findings'         => ['int', 1, 1000],
        'fail_on_impact'           => ['int', 0, null],
        'max_clusters'             => ['int', 0, null],
        'baseline'                 => ['nes', null, null],
        'baseline_out'             => ['nes', null, null],
        'debug_log'                => ['nes', null, null],
        'diff_base'                => ['nes', null, null],
        // once-S199 (php-dup-finder-once-227): the apply-root is a path
        // key, so it rides the same nes door as the baseline/debug paths
        // (int/bool/array/nul shapes refuse exit-2 at the file door). The
        // deeper screens — blank-inside and forging bytes — live in the
        // shared Config ctor, because the CLI-override lane reaches
        // withOverrides() WITHOUT validate(); the file door and the
        // programmatic door therefore refuse the identical payloads.
        'apply_dir'                => ['nes', null, null],
    ];

    /**
     * Validate a parsed config payload against the documented schema.
     *
     * Mirrors docs/config-schema.json — the mirror is PINNED, not by hand:
     * {@see \Phpdup\Tests\Unit\Cli\ConfigSchemaParityTest} asserts
     * self::KNOWN_KEYS equals the schema's property set (both directions),
     * so the two can no longer drift silently. The mirror is still the
     * shape we hand-check here — we don't want a JSON-Schema validator
     * dependency just for config loading.
     *
     * once-S47 (php-dup-finder-once-114, leg 3): the uniform doors now
     * speak from the self::ADMISSION_DOORS table above (the per-bool
     * doctrine prose rides the named rows); only the door-free families —
     * the unknown-key screen, the paths/exclude/kinds list family, and
     * the nine special legs interleaved at their exact historical
     * positions — keep hand-written shape below. The
     * {@see self::admitDoors()} loop, the special admit* methods and the
     * once-S41 warn matrix preserve the pre-fold first-violation order
     * verbatim.
     *
     * @param array<string,mixed> $data
     * @throws \RuntimeException with a field-path on the first violation found.
     */
    public function validate(array $data, ?string $source = null): void
    {
        $where = $source !== null ? " in $source" : '';

        $known = self::KNOWN_KEYS;
        foreach (array_keys($data) as $k) {
            if (!in_array($k, $known, true)) {
                throw new \RuntimeException("Unknown config key '$k'$where");
            }
        }

        if (array_key_exists('paths', $data)) {
            $this->assertListOfStrings($data['paths'], 'paths', $where);
            if ($data['paths'] === []) {
                throw new \RuntimeException("paths must not be empty$where");
            }
        }
        if (array_key_exists('exclude', $data)) {
            $this->assertListOfStrings($data['exclude'], 'exclude', $where);
        }
        if (array_key_exists('kinds', $data)) {
            $this->assertListOfStrings($data['kinds'], 'kinds', $where);
            foreach ($data['kinds'] as $k) {
                if (!in_array($k, \Phpdup\Extraction\BlockExtractor::ALL_KINDS, true)) {
                    throw new \RuntimeException(
                        "kinds[] entry '$k' must be one of "
                        . implode('|', \Phpdup\Extraction\BlockExtractor::ALL_KINDS)
                        . $where
                    );
                }
            }
        }

        // once-S47 (php-dup-finder-once-114): the uniform doors speak from
        // the ADMISSION_DOORS table; the special legs below interleave at
        // exactly the positions their hand-written blocks held. The global
        // evaluation ORDER — which message a multi-violation payload
        // answers with — is the pre-fold sequence verbatim.

        $this->admitDoors($data, $where, 'min_block_size', 'max_block_size');
        if (array_key_exists('min_block_size', $data) && array_key_exists('max_block_size', $data)
            && (int)$data['min_block_size'] > (int)$data['max_block_size']) {
            throw new \RuntimeException("min_block_size must be <= max_block_size$where");
        }
        $this->admitDoors($data, $where, 'normalization_mode', 'lazy_ast');
        $this->admitOptionalBlocks($data, $where);
        $this->admitSort($data, $where);
        $this->admitDoors($data, $where, 'ted_weights', 'serve_use_cache');
        // Item 8.2: the audit endpoint family. allow_private is asserted
        // BEFORE the URL leg (same once-S54 door order: the key consulted
        // for the address policy must already be known boolean), and the
        // URL admission is shape-only with zero resolver calls — every
        // message already speaks the llm_* names via LlmClient's relabel.
        $this->admitDoors($data, $where, 'scorer', 'ml_pair_allow_private');
        $this->admitMlPairUrl($data, $where);
        $this->admitDoors($data, $where, 'ml_pair_threshold', 'llm_allow_private');
        $this->admitLlmUrl($data, $where);
        $this->admitDoors($data, $where, 'llm_model', 'baseline_out');
        $this->admitAccepted($data, $where);
        $this->admitDriftFlags($data, $where);
        $this->admitDbSymbols($data, $where);
        $this->admitNormalization($data, $where);
        $this->admitReport($data, $where);
        $this->admitDoors($data, $where, 'debug_log', 'apply_dir');

        // once-S41 (fixes once-107): NO SILENT NO-OPS on the config-only
        // producer legs. Every arming route that builds a Config is loud
        // by construction — the Config ctor invariants refuse an armed-
        // without-precondition census-chain combination with a named
        // reason (exit 2), the per-directory discovery walk refuses the
        // whole family ("not a per-directory key"), and the serve wire
        // refuses it through REFUSED_PAYLOAD_KEYS (once-S99 totality
        // belt). The one door that never reaches construction is the
        // --validate-config probe, which stamped "config OK" on files
        // whose armed knobs could never run. The matrix below closes
        // that gap: derived from the REAL mount conditions at this tip —
        // PreprocessStage's idiomDemand/helperDemand/callDemand legs
        // behind the Config invariants, the windowing gate inside
        // BlockExtractor, ReportStage's unconditional corpus_rollups/
        // themes mounts (themes degrades honestly without call_sequence,
        // disclosed in basis.call_census), and the fragment-precondition-
        // free literal_census arm — the census-chain keys warn; the four
        // knobs with NO knob-level precondition are effective whenever
        // armed and therefore never earn a note (plan-erratum: the
        // rollup/themes/census family answers to no second key at this
        // tip). Warnings ride the shared addLoadNote venue (the shell-
        // S27 shadow / workers-ceiling grammar: one "phpdup: warning:"
        // line per key per payload on STDERR, collected in loadNotes()
        // regardless), never a second message shape. This is warn-only:
        // the keys stay admitted (roster equality — Config::withOverrides
        // posture, the per-directory refusal roster and the payload
        // roster are untouched), the Config ctor keeps owning the hard
        // door byte-unchanged, and only combinations the FILE ITSELF
        // proves are flagged (a root idiom_mining arm with no kinds key
        // may be rescued by --kinds, so absence warns nothing).
        if (($data['helper_adoption'] ?? null) === true
            && ($data['idiom_mining'] ?? null) !== true) {
            $this->addLoadNote(
                'helper_adoption is armed without idiom_mining: the adoption ledger re-queries '
                . 'the mined idiom census (§5c one-miner law) — the load refuses this '
                . 'combination (exit 2). Set "idiom_mining": true as well, or leave '
                . 'helper_adoption off.'
            );
        }
        if (($data['call_sequence'] ?? null) === true
            && ($data['idiom_mining'] ?? null) !== true) {
            $this->addLoadNote(
                'call_sequence is armed without idiom_mining: the ordered-callee flavor rides '
                . 'the same fragment-gated capture and armed-run store posture as the idiom '
                . 'census (§5c one-walker law) — the load refuses this combination (exit 2). '
                . 'Set "idiom_mining": true as well, or leave call_sequence off.'
            );
        }
        if (self::armsIdomWithoutFragment($data)) {
            $this->addLoadNote(
                'idiom_mining is armed but this file\'s "kinds" roster excludes "fragment": '
                . 'the miner enumerates the fragment-gated statement-list capture, so the '
                . 'census would be a quiet zero — the load refuses this combination (exit 2). '
                . 'Add "fragment" to kinds (a --kinds roster overriding the file rescues '
                . 'it), or leave idiom_mining off.'
            );
        }
    }

    /**
     * once-S41 warn-matrix row 3, isolated for clarity: true exactly when
     * the payload itself proves the idom fragment precondition is dead —
     * `idiom_mining` armed AND a `kinds` roster present that excludes
     * `fragment`. Absent `kinds` answers false on purpose: the rescue may
     * arrive from `--kinds` above the file, and the matrix only ever
     * states what the validated payload certifies (same evidence bar as
     * the helper/call rows, which read their whole precondition from one
     * file).
     *
     * @param array<array-key,mixed> $data
     */
    private static function armsIdomWithoutFragment(array $data): bool
    {
        if (($data['idiom_mining'] ?? null) !== true) {
            return false;
        }
        $kinds = $data['kinds'] ?? null;
        return is_array($kinds)
            && !\in_array(\Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND, $kinds, true);
    }

    /**
     * once-S47: run the uniform doors of the ADMISSION_DOORS table for the
     * inclusive key range [$fromKey..$toKey], in table order. The range is
     * resolved against the table itself and refuses (LogicException, never
     * a silent skip) if either endpoint is missing or inverted — a stale
     * call site must break loudly in the first test that touches it.
     *
     * @param array<string,mixed> $data
     */
    private function admitDoors(array $data, string $where, string $fromKey, string $toKey): void
    {
        $doors = self::ADMISSION_DOORS;
        $keys  = array_keys($doors);
        $start = array_search($fromKey, $keys, true);
        $end   = array_search($toKey, $keys, true);
        if ($start === false || $end === false || $start > $end) {
            throw new \LogicException("admission door range $fromKey..$toKey is not a forward slice of ADMISSION_DOORS");
        }
        foreach (array_slice($doors, $start, $end - $start + 1, true) as $key => $door) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            switch ($door[0]) {
                case 'int':
                    $this->assertInt($value, $key, $door[1], $door[2], $where);
                    break;
                case 'f01':
                    $this->assertFloat01($value, $key, $where);
                    break;
                case 'bool':
                    if (!is_bool($value)) {
                        throw new \RuntimeException("$key must be a boolean$where");
                    }
                    break;
                case 'enum':
                    $this->assertEnum($value, $key, $door[1], $where);
                    break;
                case 'string':
                    if (!is_string($value)) {
                        throw new \RuntimeException("$key must be a string$where");
                    }
                    break;
                case 'nes':
                    if (!is_string($value) || $value === '') {
                        throw new \RuntimeException("$key must be a non-empty string$where");
                    }
                    break;
                default:
                    // Fail fast: a row that speaks no known door kind is a
                    // typo in the table itself, and a typo must never
                    // silently ADMIT the key it stands on.
                    throw new \LogicException('unhandled admission door kind ' . $door[0] . " for key '$key'");
            }
        }
    }

    /**
     * once-S47: the door asserters. Bodies and message grammar are the
     * validate() closures' own words, lifted verbatim — $where arrives as
     * a parameter now that the methods are shared between the door loop
     * and the special legs.
     */
    private function assertInt(mixed $v, string $path, int $min, ?int $max, string $where): void
    {
        if (!is_int($v)) {
            throw new \RuntimeException("$path must be an integer$where");
        }
        if ($v < $min) {
            throw new \RuntimeException("$path must be >= $min$where");
        }
        if ($max !== null && $v > $max) {
            throw new \RuntimeException("$path must be <= $max$where");
        }
    }

    private function assertFloat01(mixed $v, string $path, string $where): void
    {
        if (!is_int($v) && !is_float($v)) {
            throw new \RuntimeException("$path must be a number$where");
        }
        $f = (float)$v;
        // sh-11 (shell-011): a native NaN rode the < / > pair untouched
        // (every NaN comparison is false). INF keeps its old verdict:
        // both range arms already catch it (INF > 1.0, -INF < 0.0).
        if (is_nan($f)) {
            throw new \RuntimeException("$path must not be NaN$where");
        }
        if ($f < 0.0 || $f > 1.0) {
            throw new \RuntimeException("$path must be in [0, 1]$where");
        }
    }

    /**
     * @param list<string> $allowed
     */
    private function assertEnum(mixed $v, string $path, array $allowed, string $where): void
    {
        if (!in_array($v, $allowed, true)) {
            throw new \RuntimeException(
                "$path must be one of " . implode('|', $allowed) . "$where"
            );
        }
    }

    private function assertListOfStrings(mixed $v, string $path, string $where): void
    {
        if (!is_array($v)) {
            throw new \RuntimeException("$path must be an array$where");
        }
        $i = 0;
        foreach ($v as $key => $item) {
            if ($key !== $i++) {
                throw new \RuntimeException("$path must be a list (no string keys)$where");
            }
            if (!is_string($item) || $item === '') {
                throw new \RuntimeException("$path must contain non-empty strings$where");
            }
        }
    }

    /**
     * Special leg 1 of once-S47's ordered interleave (positions and bodies
     * are the pre-fold blocks verbatim). Nested optional-object door.
     *
     * @param array<string,mixed> $data
     */
    private function admitOptionalBlocks(array $data, string $where): void
    {
        if (!array_key_exists('optional_blocks', $data)) {
            return;
        }
        if (!is_array($data['optional_blocks'])) {
            throw new \RuntimeException("optional_blocks must be an object$where");
        }
        $allowed = ['enabled', 'containment', 'min_overlap', 'max_per_cluster', 'min_segment_length'];
        foreach ($data['optional_blocks'] as $k => $v) {
            if (!in_array($k, $allowed, true)) {
                throw new \RuntimeException("Unknown config key 'optional_blocks.$k'$where");
            }
        }
        if (array_key_exists('enabled', $data['optional_blocks']) && !is_bool($data['optional_blocks']['enabled'])) {
            throw new \RuntimeException("optional_blocks.enabled must be a boolean$where");
        }
        foreach (['containment', 'min_overlap'] as $k) {
            if (array_key_exists($k, $data['optional_blocks'])) {
                $this->assertFloat01($data['optional_blocks'][$k], "optional_blocks.$k", $where);
            }
        }
        if (array_key_exists('max_per_cluster', $data['optional_blocks'])) {
            $this->assertInt($data['optional_blocks']['max_per_cluster'], 'optional_blocks.max_per_cluster', 0, null, $where);
        }
        if (array_key_exists('min_segment_length', $data['optional_blocks'])) {
            $this->assertInt($data['optional_blocks']['min_segment_length'], 'optional_blocks.min_segment_length', 1, null, $where);
        }
    }

    /**
     * Special leg 2: the sort grammar is ClusterSort's own; the loader only
     * shapes the string and relays the parse refusal.
     *
     * @param array<string,mixed> $data
     */
    private function admitSort(array $data, string $where): void
    {
        if (!array_key_exists('sort', $data)) {
            return;
        }
        if (!is_string($data['sort']) || $data['sort'] === '') {
            throw new \RuntimeException("sort must be a non-empty string$where");
        }
        try {
            \Phpdup\Reporting\ClusterSort::parse($data['sort']);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException("sort: {$e->getMessage()}$where");
        }
    }

    /**
     * Special leg 3 — once-S54 (php-dup-finder-once-076/083/084):
     * shape-only admission, zero resolver calls, so validating an
     * attacker-supplied URL can never stall or exfil over DNS. Names are
     * decided by the dial, fail-closed there. Refusals name the space and
     * the opt-in.
     *
     * @param array<string,mixed> $data
     */
    private function admitMlPairUrl(array $data, string $where): void
    {
        if (!array_key_exists('ml_pair_url', $data)) {
            return;
        }
        if (!is_string($data['ml_pair_url'])) {
            throw new \RuntimeException("ml_pair_url must be a string$where");
        }
        if ($data['ml_pair_url'] !== '') {
            $mlPairRefusal = \Phpdup\Ml\MlPairClient::pairUrlAdmissionError(
                rtrim($data['ml_pair_url'], '/') . '/score-pair',
                (bool)($data['ml_pair_allow_private'] ?? false),
            );
            if ($mlPairRefusal !== null) {
                throw new \RuntimeException("$mlPairRefusal$where");
            }
        }
    }

    /**
     * Special leg 4: the audit-endpoint URL door (Item 8.2), same shape-
     * only posture as the pair door; messages ride LlmClient's relabel.
     *
     * @param array<string,mixed> $data
     */
    private function admitLlmUrl(array $data, string $where): void
    {
        if (!array_key_exists('llm_url', $data)) {
            return;
        }
        if (!is_string($data['llm_url'])) {
            throw new \RuntimeException("llm_url must be a string$where");
        }
        if ($data['llm_url'] !== '') {
            $llmRefusal = \Phpdup\Ml\LlmClient::urlAdmissionError(
                $data['llm_url'],
                (bool)($data['llm_allow_private'] ?? false),
            );
            if ($llmRefusal !== null) {
                throw new \RuntimeException("$llmRefusal$where");
            }
        }
    }

    /**
     * Special leg 5 — Item 4.4 APPLY half: stable finding ids only; the
     * shape gate mirrors the list-of-strings family, content matching is
     * exact id equality in BaselineFilter, never patterned.
     *
     * @param array<string,mixed> $data
     */
    private function admitAccepted(array $data, string $where): void
    {
        if (!array_key_exists('accepted', $data)) {
            return;
        }
        $this->assertListOfStrings($data['accepted'], 'accepted', $where);
    }

    /**
     * Special leg 6 — Item 4.1 (r1 M-1): the DriftAnalyzer vocabulary.
     * Full block shape + predicate-roster membership validated through the
     * same canonicalizer the load path uses, so --validate-config and a
     * live load refuse identically.
     *
     * @param array<string,mixed> $data
     */
    private function admitDriftFlags(array $data, string $where): void
    {
        if (!array_key_exists('drift_flags', $data)) {
            return;
        }
        self::canonicalizeDriftVocabulary($data['drift_flags'], $where);
    }

    /**
     * Special leg 7: the db_symbols bucket object (methods|functions) of
     * registry-shaped op names.
     *
     * @param array<string,mixed> $data
     */
    private function admitDbSymbols(array $data, string $where): void
    {
        if (!array_key_exists('db_symbols', $data)) {
            return;
        }
        if (!is_array($data['db_symbols'])) {
            throw new \RuntimeException("db_symbols must be an object$where");
        }
        $allowedBuckets = ['methods', 'functions'];
        foreach (array_keys($data['db_symbols']) as $bucket) {
            if (!in_array($bucket, $allowedBuckets, true)) {
                throw new \RuntimeException(
                    "Unknown config key 'db_symbols.$bucket' (allowed: methods|functions)$where",
                );
            }
            if (!is_array($data['db_symbols'][$bucket])) {
                throw new \RuntimeException("db_symbols.$bucket must be an object$where");
            }
            $allowedOps = [
                \Phpdup\Normalization\DbOpRegistry::OP_READ,
                \Phpdup\Normalization\DbOpRegistry::OP_WRITE,
                \Phpdup\Normalization\DbOpRegistry::OP_DELETE,
                \Phpdup\Normalization\DbOpRegistry::OP_EXECUTE,
                \Phpdup\Normalization\DbOpRegistry::OP_QUERY,
            ];
            foreach ($data['db_symbols'][$bucket] as $name => $op) {
                if (!is_string($name) || $name === '') {
                    throw new \RuntimeException("db_symbols.$bucket keys must be non-empty strings$where");
                }
                if (!is_string($op) || !in_array($op, $allowedOps, true)) {
                    throw new \RuntimeException(
                        "db_symbols.$bucket.$name must be one of " . implode('|', $allowedOps) . "$where",
                    );
                }
            }
        }
    }

    /**
     * Special leg 8: the normalization plugin roster.
     *
     * @param array<string,mixed> $data
     */
    private function admitNormalization(array $data, string $where): void
    {
        if (!array_key_exists('normalization', $data)) {
            return;
        }
        if (!is_array($data['normalization'])) {
            throw new \RuntimeException("normalization must be an object$where");
        }
        foreach ($data['normalization'] as $k => $v) {
            if ($k !== 'plugins') {
                throw new \RuntimeException("Unknown config key 'normalization.$k'$where");
            }
        }
        if (isset($data['normalization']['plugins'])) {
            $this->assertListOfStrings($data['normalization']['plugins'], 'normalization.plugins', $where);
        }
    }

    /**
     * Special leg 9: the report section (html|json string sinks).
     *
     * @param array<string,mixed> $data
     */
    private function admitReport(array $data, string $where): void
    {
        if (!array_key_exists('report', $data)) {
            return;
        }
        if (!is_array($data['report'])) {
            throw new \RuntimeException("report must be an object$where");
        }
        foreach ($data['report'] as $k => $v) {
            if (!in_array($k, ['html', 'json'], true)) {
                throw new \RuntimeException("Unknown config key 'report.$k'$where");
            }
            if (!is_string($v)) {
                throw new \RuntimeException("report.$k must be a string$where");
            }
        }
    }
}
