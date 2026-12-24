<?php
declare(strict_types=1);

namespace Phpdup\Cli;

use Phpdup\Clustering\CandidateBudgetException;
use Phpdup\Git\GitCli;
use Phpdup\Refactor\ClassKindApplyRefusal;
use Phpdup\Refactor\FragmentApplyRefusal;
use Phpdup\Refactor\FunctionNameRegistry;
use Phpdup\Refactor\HtmlFragmentApplyRefusal;
use Phpdup\Refactor\ReplayedRangesApplyRefusal;
use Phpdup\Refactor\ScriptKindApplyRefusal;
use Phpdup\Refactor\TextKindApplyRefusal;
use Phpdup\Refactor\WindowApplyRefusal;
use Phpdup\Pipeline\CacheTrustGate;
use Phpdup\Pipeline\DebugLogger;
use Phpdup\Pipeline\Pipeline;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Watch\FileWatcher;
use Phpdup\Watch\WatchRunner;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ReportStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Normalization\PluginRegistry;
use Phpdup\Reporting\BaselineDisposition;
use Phpdup\Reporting\BaselineFilter;
use Phpdup\Reporting\BaselineStaleDoorException;
use Phpdup\Reporting\BaselineStore;
use Phpdup\Reporting\ReportWriteException;
use Phpdup\Scanning\FileScanner;
use Phpdup\Util\ControlText;
use Phpdup\Util\CountPhrase;
use Phpdup\Util\Markup;
use Phpdup\Parallel\WorkerPool;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `phpdup analyze` entry-point.
 *
 * execute() delegates to six private methods that each own one logical phase.
 * Keeping them private enforces a strict call order and makes the flow
 * easier to follow than a long linear method:
 *
 *  1. parseCliOverrides()   — validate and collect every CLI flag into a
 *                             flat override dict; returns null on error (an
 *                             empty dict is a legal bare run, not a failure).
 *  2. resolveProfile()       — load a --profile preset into its OWN
 *                             intermediate tier ($profileOverrides:
 *                             defaults < profile < config file < CLI
 *                             flags, once-S27 / php-dup-finder-once-031
 *                             — the values no longer ride $overrides, so
 *                             they cannot beat an explicit --config key).
 *                             An unknown name or an unloadable profile
 *                             file throws — admission failure is fatal,
 *                             exit 2 (shell-S25; the returned null now
 *                             means "flag absent" only).
 *  3. resolveAutoTune()      — probe the corpus and append auto-suggested
 *                             overrides; also returns whether --exact-only
 *                             was forced by the tuner. The probe's exclude
 *                             list carries the resolved profile's AND the
 *                             root config file's excludes (exclude_reset
 *                             honored) so the band is computed on the tree
 *                             the run will actually scan (shell-S25, then
 *                             once-S26), and the merge never overwrites a
 *                             knob the user explicitly set on the CLI, via
 *                             --profile, or in the config file.
 *  4. ConfigLoader::load()   — applies the four-tier precedence chain
 *                             (CLI overrides → config file → profile →
 *                             defaults) and returns a frozen Config object.
 *  5. parseRuntimeOptions()  — extract options that control pipeline runtime
 *                             behaviour (cache, TUI, watch, output formats);
 *                             returns null on error (an invalid choice or a
 *                             non-numeric/out-of-domain runtime flag is a
 *                             usage rejection, exit 2, shell-S24).
 *  6. buildPipelineFactory() — build the Pipeline with resolved options.
 *  7. dispatch()             — run the pipeline directly, via TUI, or via
 *                             watch-mode, and return the process exit code.
 *
 * NOT final, deliberately: `phpdup audit`
 * (src/Cli/AuditCommand.php) inherits this command's two protected
 * seams — admitAnalysis() (every admission door) and runAnalysis() (the
 * default-arm pipeline driver) — so the audit drive IS analyze's drive,
 * not a re-implementation of it. The extraction that unlocked this is
 * byte-identical behavior; widening the seam beyond those two protected
 * methods stays out of scope.
 */
class Command extends SymfonyCommand
{
    /**
     * once-S26: bounded-read cap for the auto-tune probe's forgiving
     * pre-read of the root --config file — deliberately the same figure as
     * ConfigLoader::MAX_CONFIG_FILE_BYTES (kept as a local mirror so the
     * forgiving tuner leg stays decoupled from the loud loader seam even
     * though shell-S06 made that constant public).
     */
    private const TUNER_CONFIG_READ_CAP = 1_048_576;

    /**
     * Symfony's binding failure for "a value-taking option was named but no
     * value was read" — the one argv-tokenization error phpdup owns (see
     * {@see self::run()}). The wording is byte-stable across the supported
     * symfony/console range (^6.4||^7.0); the capture group is the flag as
     * the user typed it, long (`--limit`) or short (`-j`) form.
     */
    private const MISSING_VALUE_PATTERN = '/^The "(?<flag>-+[^"]+)" option requires a value\.$/';

    /**
     * once-S37 (php-dup-finder-once-081): the warm-replay honesty line, in
     * the established <comment> voice. once-S198 (php-dup-finder-once-225,
     * UXD-10) moved its EMISSION before the report body; the one byte
     * string is shared by both call sites (the full-run pump frame and the
     * --stage fallback arm) so the two venues can never drift. The text is
     * pinned verbatim by tests/Unit/Scanning/FileScannerTest.php and quoted
     * in docs/CLI.md.
     */
    private const REPLAY_PROVENANCE_LINE = '<comment>phpdup: clusters replayed from the cluster cache — member line ranges are from the saving run, not re-derived from current bytes</comment>';

    /**
     * sh-15 (php-dup-finder-shell-015): the ONE refusal text both watch
     * lanes (headless --watch and --watch --tui) print when no explicit
     * path was given and the process working directory cannot be read —
     * the named remedy ("pass an explicit path") replaces the old
     * `?? getcwd()` leg handing `false` into FileWatcher's string
     * $scanRoot (TypeError crash, no diagnosis). One const, two seats,
     * the two legs can never drift wording.
     */
    private const WATCH_ROOT_REFUSAL = '<error>phpdup: watch refused — cwd is unavailable — pass an explicit path to watch</error>';

    /**
     * E-49 (php-dup-finder-once-029): THE accepted truthy spelling roster
     * for every boolean-shaped CLI value (--optional-blocks, --dry-run).
     * Admission is membership of the merge of the two halves, the truth
     * value is membership of this half, and the refusal text prints the
     * same pair ({@see self::boolFlagRoster()}) — the printed grammar can
     * never drift from the parsed one. Both halves are lowercase: each
     * seat normalizes case (the --dry-run seat also trims) before the
     * membership test.
     */
    private const BOOL_FLAG_TRUE_SPELLINGS = ['true', '1', 'yes', 'on'];
    private const BOOL_FLAG_FALSE_SPELLINGS = ['false', '0', 'no', 'off'];

    /**
     * E-49 (php-dup-finder-once-029): the closed --scorer value set; the
     * admission test and the refusal roster are both read from here.
     */
    private const SCORERS = ['default', 'ir', 'behavioural'];

    /**
     * shell-S27 TEST SEAM (see {@see self::doorConfigLoader()}): installed
     * by the unit that must drive the admission door with a prepared
     * loader — the ctor-TypeError-as-usage-error pin. Production never
     * passes it; every real load stays a fresh stateless ConfigLoader.
     */
    public function __construct(
        private readonly ?ConfigLoader $doorLoaderForTests = null,
    ) {
        parent::__construct();
    }

    /**
     * The loader behind every read-admission door in execute() and
     * --validate-config (shell-S27). null seam ⇒ `new ConfigLoader()` per
     * load, identical to the pre-seam posture at all three call sites.
     */
    private function doorConfigLoader(): ConfigLoader
    {
        return $this->doorLoaderForTests ?? new ConfigLoader();
    }

    /**
     * The pre-dispatch default-command guard, single-sourced for both
     * launch venues (bin/phpdup and the build-phar.php stub).
     *
     * once-S19 (php-dup-finder-once-022) established the guard in
     * bin/phpdup (literal setDefaultCommand(..., true) is unshippable —
     * Symfony singleCommand mode short-circuits every dispatch and drops
     * the `command` argument, making init/serve/self:update unreachable);
     * once-S31 (php-dup-finder-once-098) ported it token-for-token into
     * the phar stub; once-S10 (php-dup-finder-once-026 / once-226) moves
     * the whole block here so the two venues cannot drift again — the
     * split is exactly how `phpdup.phar audit src` ended up silently
     * running `analyze audit` (the stub had lost the AuditCommand
     * registration) and how `phpdup update` runs analyze on the word
     * "update" instead of meeting Symfony's did-you-mean refusal.
     *
     * Contract (mutates $_SERVER['argv'] in place, BEFORE $app->run()):
     *   * no arguments at all -> 'list' is appended, showing the command
     *     surface (never analyze's exit-2 path door);
     *   * first non-flag token IS a registered name/alias -> argv
     *     untouched, normal dispatch;
     *   * token is unregistered but the console resolver offers
     *     did-you-mean alternatives for it (a verb-collision typo like
     *     'update' vs self:update) -> the splice REFUSES: the message is
     *     returned, argv untouched, the launcher prints it to STDERR and
     *     exits 1. Laundering a verb-shaped token into a successful
     *     analyze run is the worst misroute class (once-026/226);
     *   * anything else (real paths, path-typo candidates, abbreviations
     *     that Symfony would resolve, flag-only runs) -> the documented
     *     path-as-positional form: $analyzeName is spliced in before the
     *     first token, exactly the shape Command::execute()'s missing-
     *     path hint teaches. A directory that collides with a known verb
     *     keeps its ./-prefixed escape (the ./init pin in
     *     CliDefaultShadowingTest); the refusal names it.
     *
     * @return ?string null to continue dispatch, or the refusal message
     */
    public static function applyLaunchGuard(Application $app, string $analyzeName): ?string
    {
        /** @var list<string> $argvTokens */
        $argvTokens = \array_slice($_SERVER['argv'] ?? [], 1);
        $firstToken = null;
        foreach ($argvTokens as $token) {
            if ('' === $token || '-' !== $token[0]) {
                $firstToken = $token;
                break;
            }
        }

        if (null === $firstToken) {
            if ([] === $argvTokens) {
                $_SERVER['argv'][] = 'list';
            }

            return null;
        }

        if ($app->has($firstToken)) {
            return null;
        }

        // once-S10 unknown-vs-known collision test: ask the console's own
        // resolver. A thrown CommandNotFoundException carrying alternatives
        // means the token reads as a mangled command verb — the class the
        // splice must never launder into a successful analyze run. A
        // silent resolve (abbreviation) or an alternatives-less miss
        // (a name no known verb resembles) keeps once-S19's
        // path-as-positional discipline. Token contains a path separator
        // ⇒ it ADDRESSES A PATH, structurally exempt from the refusal:
        // the resolver's fuzziness (levenshtein ./init~init) must never
        // collide with the documented ./ escape hatch the refusal names.
        if (!\preg_match('#[/\\\\]#', $firstToken)) {
            $alternatives = [];
            try {
                $app->find($firstToken);
            } catch (CommandNotFoundException $e) {
                $alternatives = $e->getAlternatives();
            }

            if ([] !== $alternatives) {
                $known = [];
                foreach ($app->all() as $name => $command) {
                    if (!$command->isHidden()) {
                        $known[] = $name;
                    }
                }
                \sort($known, \SORT_NATURAL | \SORT_FLAG_CASE);

                return \sprintf(
                    'phpdup: "%s" is not a command — did you mean: %s? (known commands: %s)'
                    . "\n" . 'phpdup: if "%s" is a path, address it explicitly: ./%s (or: %s ./<path>)',
                    $firstToken,
                    \implode(', ', $alternatives),
                    \implode(', ', $known),
                    $firstToken,
                    $firstToken,
                    $analyzeName
                );
            }
        }

        \array_splice($_SERVER['argv'], 1, 0, [$analyzeName]);

        return null;
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('analyze')
            ->setDescription('Recursively scan PHP source roots for duplicated logic.')
            ->setHelp($this->buildGroupedHelp())
            ->addArgument('paths', InputArgument::IS_ARRAY, 'One or more paths to scan', []);

        // ── Configuration ──────────────────────────────────────────────────
        $this
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Path to phpdup.json config file')
            ->addOption('validate-config', null, InputOption::VALUE_NONE, 'Validate the --config file against the documented schema and exit (no analysis is run)')
            ->addOption('no-per-dir-configs', null, InputOption::VALUE_NONE, 'Ignore every per-directory .phpdup.json layer in the scanned tree (root decision only); sh-06 opt-out for a planted silencer layer, CLI-only like --trust-in-root-cache');

        // ── Detection tuning ───────────────────────────────────────────────
        // once-S24 (php-dup-finder-once-047): first-order detection knobs
        // state their defaults in the help text, interpolated from the live
        // Config defaults (a pure value build — Config::defaults() touches no
        // I/O), so the copy can never drift from the code. The belt
        // ConfigDefaultHelpBeltTest asserts every advertised default
        // against the same source.
        $defaults = Config::defaults([]);
        $this
            ->addOption('min-block-size', null, InputOption::VALUE_REQUIRED, 'Minimum AST node count for a block (default: ' . $defaults->minBlockSize . ')')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Normalization mode: strict|default|aggressive (default: ' . $defaults->normalizationMode . ')')
            ->addOption('similarity', null, InputOption::VALUE_REQUIRED, 'Jaccard similarity threshold (0..1) (default: ' . number_format($defaults->similarityThreshold, 2) . ')')
            ->addOption('max-df', null, InputOption::VALUE_REQUIRED, 'Max document-frequency (0..1) for n-grams to be candidate-pair seeds (default: ' . number_format($defaults->maxDocumentFrequency, 2) . '). This default suits real codebases; bump to ~0.5 for small fixtures.')
            ->addOption('candidate-budget', null, InputOption::VALUE_REQUIRED, 'Safety cap on candidate pairs emitted during clustering. A pathological clone family
                halts loudly instead of exhausting memory. Default ' . number_format($defaults->candidateBudget) . '; 0 = unlimited (opts out of the guard). To pass a negative value use the attached form, e.g. --candidate-budget=-1: a bare space-then-dash value is never joined and is refused as a missing value at exit 2, while the attached negative is refused by the candidate_budget domain check at exit 2.')
            ->addOption('optional-blocks', null, InputOption::VALUE_REQUIRED, 'Type-3 / "optional segment" detection: on|off (default: ' . ($defaults->optionalBlocksEnabled ? 'on' : 'off') . '). When on, blocks whose statements differ in length but share a common skeleton cluster together, and the segments missing from some members become parameters of the extracted helper.')
            ->addOption('optional-blocks-containment', null, InputOption::VALUE_REQUIRED, 'Containment threshold (0..1) for the type-3 fallback path (default: ' . number_format($defaults->optionalBlocksContainment, 2) . ').')
            ->addOption('min-impact', null, InputOption::VALUE_REQUIRED, 'Minimum cluster impact to report (default: ' . $defaults->minClusterImpact . ')')
            ->addOption('exact-only', null, InputOption::VALUE_NONE, 'Skip near-duplicate detection (faster)')
            ->addOption('kinds', null, InputOption::VALUE_REQUIRED, 'Comma-separated block kinds to include (e.g. method,closure). Default: all of
                method|function|closure|arrow|if|for|foreach|while|do|try|switch|match. The fold kind script,
                the item-2.1 miner kind fragment (statement runs mined across declaration boundaries), the
                item-2.3 class-shape kind class (named class/interface/trait/enum declarations fingerprinted
                by their member skeleton), the item-7.2b template kind html_script (inline <script> window
                folds of .phtml templates) and the item-7.1 token-tier kind text (lexical maximal runs of
                non-PHP files: js/ts/json/yaml/sh/css/tpl/twig/html) are NOT in that default set — they must
                be named explicitly, and they currently cannot combine with --apply/--refactor-patch (script,
                fragment, class, html_script and text clusters are refused by the AST-addressing machinery,
                typed exit 1; class extraction is a hierarchy rewrite out of v1 scope — read its clusters
                through the JSON class_shape table; text clusters are report evidence only: read their
                folds through --json/--html; rendering via --patch/--diff stays allowed).')
            ->addOption('auto-tune', null, InputOption::VALUE_NONE, 'Probe the corpus before analysis and pick min-block-size / max-df / min-impact based on size; --exact-only is forced on for very large trees. The probe counts the tree the run will actually scan (profile and --config excludes applied, exclude_reset honored). Suggestions fill gaps only: a knob explicitly set on the command line, by --profile, or in the --config file is never overwritten, and the printed rationale claims only what was applied.')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Apply a project profile (' . implode('|', ProfileRegistry::bundled()->listAvailable()) . '|auto) to seed framework-aware excludes + tuning. db-aware-* profiles ship symbol-equivalence packs for various ORMs. "auto" sniffs the scan path for known markers. Explicit CLI flags + --config win over profile values.')
            ->addOption('min-safety', null, InputOption::VALUE_REQUIRED, 'Drop clusters whose refactor-safety score (0..1) is below this threshold. 0 = report all (default).')
            ->addOption('score-mode', null, InputOption::VALUE_REQUIRED, 'Scoring stance for cross-repo clones: global|per-repo|typed (default: ' . $defaults->scoreMode . ').
                global = legacy math, byte-identical to every stored baseline. per-repo = the >3-namespaces
                penalty in confidence/safety is evaluated on the namespace spread within the densest member
                repo, so a subsystem mirrored across packages is no longer double-penalized for its mirroring.
                typed = audit stance: cross-repo clusters skip that penalty and gain the inverse bonus (a
                cross-repo clone is the strongest dedup signal: one shared helper erases N repo-local copies).
                Only clusters with >=2 distinct member repo labels behave differently; everything else scores
                as before. Equivalently: config key score_mode.')
            ->addOption('max-hole-coverage', null, InputOption::VALUE_REQUIRED, 'Extraction-quality stance: fraction 0..1 (default: ' . number_format($defaults->maxHoleCoverage, 1) . ' = rule never fires,
                today\'s behavior byte-identical). When a cluster\'s generalized template is MORE than this
                fraction hole, the report marks it re_expressed and surfaces its longest hole-free statement
                run (hole_fragment) instead of dressing the wreck up as a clean function. Evidence is
                annotated, never dropped. Equivalently: config key max_hole_coverage (root-only).')
            ->addOption('ted-weights', null, InputOption::VALUE_REQUIRED, 'Tree-edit cost model: default|semantic (default: ' . $defaults->tedWeights . '). semantic weights method calls / control flow heavier than literals.')
            ->addOption('db-aware', null, InputOption::VALUE_NONE, 'ORM-/DB-aware semantic dedup: rewrite recognised database calls (Eloquent,
                Doctrine, PDO, mysqli, pg_*, raw SQL) to canonical __DB_<OP>__ tokens during
                normalization so equivalent ORM and raw-SQL variants cluster together. Off by
                default — opt-in for ORM-heavy codebases.')
            ->addOption('trinity-collapse', null, InputOption::VALUE_NONE, 'Detect the canonical CRUD trinity (read → mutate → save) and rewrite the
                three-statement sequence as a single __DB_UPSERT__("entity") synthetic call so ORM
                upserts cluster with raw UPDATE queries. Composes with --db-aware. Off by default.')
            ->addOption('honor-gitignore', null, InputOption::VALUE_NONE, 'Respect .gitignore files while scanning: the scan-root file plus every
                nested one the descent reaches (git precedence: deepest file wins, last matching line wins, !
                negation, dir-only trailing /, root-anchored leading /). Vendored/generated cruft hidden by
                repo ignore rules is auto-excluded; excluded paths are counted in the scan notes. Config
                exclude lists keep priority — nothing is revived — and the JSON summary shape is unchanged.
                Off by default.')
            ->addOption('symbols', null, InputOption::VALUE_NONE, 'Duplicate-symbol lane: compare same-name and same-file-basename
                declarations regardless of the similarity heuristics. Pairs sharing a (case-folded) function/method
                name across owners, twin short class names, and named blocks from files sharing a basename are fed
                to scoring even when the ngram bags never meet; every forced pair still rides the normal scoring
                pass, so a below-floor pair is reported as measured evidence, never merged into a cluster. Evidence
                rides the existing architectural-findings surface (SymbolDuplication merged/shadow rows with the
                measured similarities); the JSON summary shape is unchanged. Magic "__" names pair only
                through the twin-class route. Off by default — the default report is untouched.')
            ->addOption('lsh-tier', null, InputOption::VALUE_NONE, 'LSH candidate tier: after the n-gram inverted index (and the
                R-4 guard lane) also build the MinHash band index (LshIndex) and the Bloom-filter
                index (BloomCandidateIndex) over the same block set, and merge their candidate lists
                into the pair stream. Opens a second candidate path for pairs the df/F3 screens never admit —
                every tier pair still rides fragment suppression, the shared exactly-once map, the
                candidate budget, and the normal scoring pass at its real similarity (evidence,
                never a forced edge). Off by default: neither index is built and the candidate
                stream is byte-identical. Root-only knob (phpdup.json key lsh_tier).')
            ->addOption('idiom-mining', null, InputOption::VALUE_NONE, 'Idiom census: mine the frequent concrete subtrees (6-40 nodes) of every parsed
                file off the SAME statement-list walk the fragment engine uses (one traversal, never
                a second pass), ingest them per file into the census of the run, and add the conditional
                trailing summary.idiom_census block to the JSON report — corpus-wide site totals plus
                the top-50 maximal idiom rows (nested families suppressed, locations materialised
                only for subtrees seen at >=2 sites). PRECONDITION: --kinds must explicitly name
                "fragment" (the capture is fragment-gated and the implicit all-kinds roster excludes
                it), so a run that turns this on without it refuses at once instead of reporting a
                quiet zero census. An enabled run bypasses per-file index reuse and the knob binds
                into the extraction cache key (flipping invalidates warm stores once). Feeds NOTHING
                into clustering: cluster output for a given roster is identical with or without it.
                Equivalently: config key idiom_mining (root only — one census per run).
                Off by default: every stored payload stays byte-identical.')
            ->addOption('helper-adoption', null, InputOption::VALUE_NONE, 'Helper re-implementation ledger: once blocks exist, re-query the idiom census so
                every small named function or method (at most 5 top-level statements) contributes
                its in-body idiom patterns as wildcard lookups, and each other occurrence of the same
                pattern is accounted as an inline re-implementing copy with per-file counts and
                canonical file:line samples. PRECONDITION: --idiom-mining (the ledger reads the mined
                census; a run that turns this on without it refuses at once with exit 2). Crosses NO
                worker wire and persists NOTHING: mined rows and the extraction cache key are
                identical with or without it, the ledger is rebuilt in-process each run. Display:
                the conditional "placement" advice of each cluster gains its "canonical" target key,
                --evidence-packs gain
                adoption counts, and --audit-md renders the ledger rows. Equivalently: config key
                helper_adoption (root only — one adoption ledger per run). Off by default.')
            ->addOption('call-sequence', null, InputOption::VALUE_NONE, 'Call-sequence census: the SAME fragment-gated statement-list walk additionally
                captures each body ORDERED callee-name sequence and mines the sliding windows of
                length 2-4 shared by at least 2 sites, with differing constant arguments abstracted
                into per-slot value tables — the cURL-bootstrap archetype collapses to one protocol
                row whose argument-difference table carries the divergent literals. The JSON report
                grows the conditional trailing summary.call_sequences block. PRECONDITION:
                --idiom-mining (same capture, same store rules as the idiom census; a run that turns
                this on without it refuses at once with exit 2). Mints worker rows, so an enabled run bypasses index
                reuse and the knob binds into the extraction cache key. Feeds NOTHING into clustering
                or scoring; with --helper-adoption the ledger also gains caller counts. Equivalently:
                config key call_sequence (root only). Off by default: goldens frozen.')
            ->addOption('literal-census', null, InputOption::VALUE_NONE, 'Literal and constant census: read each file\'s RAW parsed tree inside the same walk
                (normalization erases literals downstream, so a census that counts them must read
                raw) and tally five buckets — repeated string literals, order-insensitive array
                literals, near-duplicate string families by edit distance, interpolated SQL skeletons
                grouped by verb plus table, and numeric constants plus class-constant and enum-case
                declarations with their uses. The JSON report grows the conditional trailing
                summary.literal_census block: per-bucket totals at every support level, top-50 rows
                needing at least 2 sites, and the family list. No precondition and no fragment roster
                required. Mints worker rows, so an enabled run bypasses index reuse and the knob
                binds into the extraction cache key. Feeds NOTHING into clustering — only the
                trailing block moves. Equivalently: config key literal_census (root only).
                Off by default.')
            ->addOption('corpus-rollups', null, InputOption::VALUE_NONE, 'Corpus rollups: the report stage runs the rollup census over the FULL ranked
                cluster set plus the retained blocks and scanned files, and the JSON report grows the
                conditional trailing summary.rollups block — per-file comparable-line, declaration,
                expression, call-site and SQL-table tallies, both-direction twin file pairs, mirrored
                directory groups and declared-only pairs, each with its sibling truncation counter.
                Report-stage recompute only: nothing persists, no cache key binds the knob, and
                clustering bytes never move. Equivalently: config key corpus_rollups (root only —
                one rollup census per run). Off by default: the key stays absent and every payload
                is byte-identical to the historical report.')
            ->addOption('themes', null, InputOption::VALUE_NONE, 'Finding themes: the report stage groups the REPORTED findings into themes from their
                shared callee vocabulary (read from the --call-sequence census when that knob is on,
                falling back to pattern tags — disclosed honestly in basis.call_census) plus their
                member directories. The JSON report grows the conditional trailing summary.themes
                block: the basis, corpus-complete totals including the honest themeless residual, and
                presentation-capped theme rows with content-derived ids. Pure report-side view:
                nothing persists, no cache key binds the knob, and clustering/scoring output is
                identical with or without it. Wording a theme as a phrase ("outbound HTTP retry")
                belongs to the separate `phpdup audit` judgment layer, not to this flag.
                Equivalently: config key themes (root only — themes group the whole summary, never
                one subtree). Off by default: the key stays absent, goldens frozen.')
            ->addOption('scorer', null, InputOption::VALUE_REQUIRED, 'Scoring tier set: default|ir|behavioural (default: ' . $defaults->scorer . '). "ir" enables the IR-tier fallback — when AST
                Jaccard / TED / containment all reject a pair, lift both blocks to the canonical IR
                (Phpdup\\Ir\\IrLifter) and Jaccard their token bags. Pairs at or above --ir-threshold
                form edges weighted by the IR similarity. "behavioural" enables the Tier-4 opt-in —
                after the structural lenses (and the IR tier, when enabled) reject a pair, score both
                canonical ASTs behaviorally (Phpdup\\Similarity\\BehaviouralSimilarity: dataflow
                variable/call/return overlap, DB-op tags, side-effect flag, CFG shape band). Pairs
                at or above the tier threshold form edges weighted by the behavioural similarity.
                When the flag is absent the config-file / built-in scorer applies.')
            ->addOption('ir-threshold', null, InputOption::VALUE_REQUIRED, 'IR-tier multiset-Jaccard threshold (0..1). Pairs at or above this score form edges (default: ' . number_format($defaults->irThreshold, 2) . ').')
            ->addOption('ml-pair-url', null, InputOption::VALUE_REQUIRED, 'External pair-similarity ML sidecar URL. Empty = disabled. When set, a final tier runs
                after the structural-hash, AST Jaccard + TED, containment, and IR tiers have
                all rejected a pair. Posts a PairFeatures vector to
                <URL>/score-pair and accepts pairs at or above --ml-pair-threshold. A transport
                failure yields no verdict, so an unavailable sidecar never breaks the run. http(s) only.')
            ->addOption('ml-pair-allow-private', null, InputOption::VALUE_NONE, 'Admit an --ml-pair-url sidecar living in the PRIVATE address families (loopback, RFC 1918, CGNAT 100.64.0.0/10, link-local, ULA and their IPv6/embedded, incl. NAT64, spellings) — the documented local-sidecar topology. Off by default; reserved non-private spaces (0.0.0.0/8, 192.0.0.0/24, 198.18.0.0/15, multicast) stay refused either way. Spelling mirror of the root config key ml_pair_allow_private (subtree .phpdup.json files are refused that key); both merge into the one pair-admission door.')
            ->addOption('ml-pair-threshold', null, InputOption::VALUE_REQUIRED, 'Similarity threshold (0..1) for the ML pair tier. Pairs whose model-returned
                similarity meets this value emit edges (default: ' . number_format($defaults->mlPairThreshold, 2) . ').')
            ->addOption('fail-on-impact', null, InputOption::VALUE_REQUIRED, 'Exit code 3 when any single cluster impact is >= N (canonical per-cluster maximum formula; the shipped GitHub action fail-on-impact input enforces the same rule). ' . $defaults->failOnImpact . ' = disabled.')
            ->addOption('max-clusters', null, InputOption::VALUE_REQUIRED, 'Exit code 3 when cluster count exceeds N. ' . $defaults->maxClusters . ' = disabled. CI gate for max cluster count.');

        // ── Output / reports ───────────────────────────────────────────────
        $this
            ->addOption('html', null, InputOption::VALUE_REQUIRED, 'Write HTML report to this directory')
            ->addOption('json', null, InputOption::VALUE_REQUIRED, 'Write JSON report to this file')
            ->addOption('sarif', null, InputOption::VALUE_REQUIRED, 'Write SARIF 2.1.0 report to FILE (for GitHub/GitLab PR annotations)')
            ->addOption('gitlab-sast', null, InputOption::VALUE_REQUIRED, 'Write GitLab SAST report (v15) to FILE')
            ->addOption('checkstyle', null, InputOption::VALUE_REQUIRED, 'Write Checkstyle XML report to FILE')
            ->addOption('csv', null, InputOption::VALUE_REQUIRED, 'Write flat CSV (one row per cluster member) to FILE')
            ->addOption('prometheus', null, InputOption::VALUE_REQUIRED, 'Write Prometheus text-format metrics to FILE (for pushgateway / CI dashboards)')
            ->addOption('timeseries', null, InputOption::VALUE_REQUIRED, 'Append a JSONL summary record (commit-tagged) to FILE for tracking duplicate debt over time')
            ->addOption('graphviz', null, InputOption::VALUE_REQUIRED, 'Write a Graphviz DOT graph (file→cluster bipartite) to FILE — render with `dot -Tpng FILE -o out.png`')
            ->addOption('plantuml', null, InputOption::VALUE_REQUIRED, 'Write a PlantUML class diagram to FILE — render with `plantuml FILE`')
            ->addOption('refactor-patch', null, InputOption::VALUE_REQUIRED, 'Emit one .patch file per cluster into DIR — heuristic, manual-review-required.')
            ->addOption('refactor-tests', null, InputOption::VALUE_REQUIRED, 'Emit a PHPUnit test skeleton per cluster into DIR (data-provider rows mirror hole observations).')
            ->addOption('evidence-packs', null, InputOption::VALUE_REQUIRED, 'Write a size-capped, ranked evidence-pack JSON document per finding into DIR (members + excerpts, generalized template, per-member diff, drift flags, history, adoption, scope).')
            ->addOption('audit-md', null, InputOption::VALUE_REQUIRED, 'Write a whole-analysis markdown audit report (scope/method, summary, top-N table with instances/lines/risk/proposed SSOT, mirrored dirs, skeleton families, idioms with adoption counts, literal census, divergence register, accepted divergences) to FILE; a file sink only — the JSON report is untouched.')
            ->addOption('diff', null, InputOption::VALUE_REQUIRED, 'Write per-cluster unified diffs into DIR')
            ->addOption('patch', null, InputOption::VALUE_REQUIRED, 'Write a single cumulative patch file containing every cluster diff')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write a cumulative apply.diff containing all cluster refactor patches')
            ->addOption('apply-dir', null, InputOption::VALUE_REQUIRED, 'With apply mode on (--apply or config "apply": true): write the apply artifacts under DIR instead of ./refactored (apply.diff in preview mode; Refactored/ + backup/ + _autoload.php + apply-summary.md under --dry-run=false). A relative DIR is absolutized against the directory the command is LAUNCHED from, once, before the pipeline is built; scan roots never re-anchor it. Every apply confinement check is anchored to the named root: an existing SYMBOLIC-LINK DIR refuses in both modes (exit 3), a REAL apply into an existing NON-EMPTY DIR refuses before any analysis runs (exit 3; a root already holding an earlier real apply refuses too, via the cross-run collision gate), the PREVIEW mode is exempt on purpose because its apply.diff is an always-overwritten named artifact written atomically. An absolute DIR outside the project is honored — the confinement is root-parameterized, never optional. Ignored without apply mode. Config-file equivalent: root "apply_dir": "DIR" (the flag outranks the file).')
            ->addOption('dry-run', null, InputOption::VALUE_OPTIONAL, 'With --apply: preview the refactor patch instead of rewriting member files. Bare --dry-run or the default (true) keeps the preview behavior (refactored/apply.diff, sources untouched); --dry-run=false runs the real apply path (member files rewritten, refactored/apply-summary.md lands instead). A value outside the boolean shapes true|false|1|0|yes|no|on|off is rejected with exit 2. Ignored without apply mode (--apply or config "apply": true).', true)
            ->addOption('baseline', null, InputOption::VALUE_REQUIRED, 'CI baseline file. If the file exists, phpdup compares this run against it and exits 4 when new clusters are found. If the file does not exist, phpdup writes the baseline and exits 0 (first-run auto-baseline).')
            ->addOption('baseline-out', null, InputOption::VALUE_REQUIRED, 'Write current clusters as a baseline snapshot to FILE (overwrites existing).')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Show at most N clusters in CLI output: 0 prints NO detail cards (unlike the --candidate-budget / --max-clusters family it is NOT the 0=unlimited sentinel — pass a large N to see every cluster), file sinks such as --json/--html always carry every cluster regardless of N, and a negative or non-numeric N is rejected with exit 2', 50)
            ->addOption('summary-only', null, InputOption::VALUE_NONE, 'Render only the top banner + final summary line (skip per-cluster details)')
            ->addOption('clusters', null, InputOption::VALUE_NONE, 'Render a one-line-per-cluster table instead of the full per-cluster breakdown')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'Report only clusters matching a repo scope: all|single|multi|intra-file|intra-package|cross-package|cross-repo|<repo-label>
                (default all). Members carry per-file repo labels (nearest in-root .git
                carrier, falling back to the scan root basename) and composer package
                labels (nearest in-root composer.json name). single = one repo per
                cluster, multi = members span >=2 distinct repos; the item-5.1 ladder
                words filter on the coarsest true rung (intra-file = every member in
                one file, intra-package = several files without a second package/repo
                label, cross-package = >=2 package labels within one repo, cross-repo
                = >=2 repo labels — cross-repo is the spelled form of multi). Ladder
                words are closed-set values checked BEFORE the label branch, so a scan
                root literally named cross-repo cannot shadow the word. Any other
                value = keep clusters with at least one member from that repo label.
                Applied after ranking, so --limit/--sort and the CI gates all measure
                the filtered slice. Equivalently: config key scope.')
            ->addOption('scope-labels', null, InputOption::VALUE_NONE, 'Arm the repo/package scope census. Adds summary.scope_counts
                (one int per ladder rung over the reported clusters), per-cluster
                scope_ladder, per-member package label, and a CLI trailer line.
                Report-stage recompute only; unarmed runs stay byte-identical.
                Equivalently: config key scope_labels (root only).')
            ->addOption('pager', null, InputOption::VALUE_REQUIRED, 'Page CLI report through $PAGER (falls back to `less -R` when $PAGER is unset). Modes: auto|never|always — the mode default `never` wins: CLI output is not paged unless asked. The `less -R` fallback is a pager-command default that applies ONLY once paging is enabled (--pager=auto or --pager=always); it never enables paging by itself. auto pages when stdout is a TTY and the rendered output is at least 60 lines.', 'never')
            // once-S23 (php-dup-finder-once-046): the key list is GENERATED
            // from ClusterSort::ALL_KEYS, never hand-typed — the old prose
            // silently dropped `score` and the +/- forms. Parity is pinned
            // by tests/Unit/Cli/SortHelpBeltTest.php.
            ->addOption('sort', null, InputOption::VALUE_REQUIRED, 'Cluster sort. Keys: ' . implode('|', \Phpdup\Reporting\ClusterSort::ALL_KEYS) . '. Direction: KEY:asc / KEY:desc, or a leading +KEY (asc) / -KEY (desc). Aliases: size→members, count→members. Default impact:desc.')
            ->addOption('stats', null, InputOption::VALUE_NONE, 'Show pipeline statistics')
            ->addOption('history', null, InputOption::VALUE_NONE, 'Git-history correlation: answers "one twin was fixed in March, the
                other was last touched two years ago" for every cross-file clone cluster. One
                `git blame --porcelain` per member file (cached under cache_dir/history/) plus ONE
                `git log -M --name-only --since` per repo give per-member last-changed dates, which
                members changed ALONE inside the window (config history_window_months, default 12),
                whether a lone commit message matches fix|security|bug, and same-commit co-change
                counts. A lone fix raises a WARNING finding (history-lone-fix; notes for plain
                divergence). Purely report-side: clustering bytes never move, and the JSON summary
                gains the conditional cluster_history key ONLY when the flag is on (schema 1.8, no bump).
                Fails open on everything: non-repo targets, untracked files, missing git, corrupt
                history, or a 15s command timeout all answer unmeasurable with a scan note — never a
                fatal, never an exit-code change. Off by default. Config: history.')
            ->addOption('debug-log', null, InputOption::VALUE_REQUIRED, 'Append all debug (vvv) messages to FILE');

        // ── Performance / runtime ──────────────────────────────────────────
        $this
            ->addOption('workers', 'j', InputOption::VALUE_REQUIRED, 'Worker count for parallel preprocess + pair scoring. 0 = auto-detect CPU count (portable probe chain, PHPDUP_WORKERS seeds it); 1 = serial. Above the pool ceiling (4 x detected CPUs) the run is admitted with a warning and the pool clamps.')
            ->addOption('no-cache', null, InputOption::VALUE_NONE, 'Disable the per-file disk caches for this run: the AST parser blob cache is neither read NOR written (fresh parse), and the per-file index (IndexStore) is not reused. The cluster cache (clusters.* under cache_dir) is governed by --no-incremental, not by this flag.')
            ->addOption('no-incremental', null, InputOption::VALUE_NONE, 'Disable per-file index reuse')
            ->addOption('no-lazy-ast', null, InputOption::VALUE_NONE, 'Keep all original ASTs in memory (higher RSS, faster anti-unification)')
            ->addOption('max-memory', null, InputOption::VALUE_REQUIRED, 'Soft memory ceiling in MB. The number compared is PHP peak allocated-emalloc (memory_get_peak_usage(true)), the allocator arena, not OS RSS. When it exceeds this mid-pipeline, phpdup logs a warning and suggests --exact-only.')
            ->addOption('low-memory', null, InputOption::VALUE_NONE, 'Reduce memory footprint: CompactNgramBag int-keyed n-gram fingerprints (the xxh64 digest held as a positive 63-bit key) and CanonicalNodePool interning, for lower RSS on large corpora at the cost of some speed. May reduce detection sensitivity: merged gram keys fake overlap between distinct digests and inflate document frequencies past the --max-df cutoff, so candidate pairs drop out (a disclosed corpus measurement showed 159 clusters with the flag off vs 92 on under the earlier 32-bit key fold; the current 63-bit keyspace narrows the merge class to digest pairs differing only in bit 63). The mode is bound into both on-disk cache keys, so low-memory and default runs never replay each other.')
            ->addOption('stage', null, InputOption::VALUE_REQUIRED, 'Run pipeline only up to STAGE (scanning|preprocessing|clustering|refactoring|reporting); useful for incremental debugging')
            ->addOption('diff-base', null, InputOption::VALUE_REQUIRED, 'Git ref for diff-scoped analysis. When set, phpdup scans only files changed in `git diff --name-only <ref>..HEAD` plus their clone cohort (files sharing n-gram fingerprints with the changed files).')
            ->addOption('trust-in-root-cache', null, InputOption::VALUE_NONE, 'Read the on-disk AST cache even when cache_dir resolves inside a scan root. Off by default: a committed cache inside a cloned tree can be a planted decoy, so an untrusted run refuses those reads (reports real code, one cold pass) and prints a notice. Opt in only for repositories you control.');

        // ── Interactive / UI ───────────────────────────────────────────────
        $this
            ->addOption('tui', null, InputOption::VALUE_NONE, 'Show interactive SugarCraft dashboard after analysis completes')
            ->addOption('plain', null, InputOption::VALUE_NONE, 'Force plain CLI output (no TUI, no ANSI colors)')
            ->addOption('theme', null, InputOption::VALUE_REQUIRED, 'TUI theme: ansi|plain|charm|dracula|nord|catppuccin', 'ansi')
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Stay running and re-analyze on file changes (Ctrl+C to exit)');
    }

    /**
     * Shared grouped-help indent (once-S27 / php-dup-finder-once-050):
     * category headers print at one indent unit and their option lines one
     * unit deeper.  Both values derive from the same base constant, so a
     * group can no longer drift a column out of alignment with the others
     * (Configuration and Interactive / UI used to sit one space left).
     */
    private const GROUPED_HELP_INDENT = '  ';
    private const GROUPED_HELP_ITEM_INDENT = self::GROUPED_HELP_INDENT . self::GROUPED_HELP_INDENT;

    /**
     * Categorized cheat-sheet shown under `Help:` when running --help.
     * Complements Symfony's auto-generated --help option list (which preserves
     * the addOption() order, so the groups also stay together there).  The
     * indents come from the shared constants above — never retype them as
     * literal spaces in this heredoc.
     */
    private function buildGroupedHelp(): string
    {
        $head = self::GROUPED_HELP_INDENT;
        $item = self::GROUPED_HELP_ITEM_INDENT;

        return <<<HELP
Options grouped by category:

{$head}<comment>Configuration</comment>
{$item}--config, --validate-config, --no-per-dir-configs

{$head}<comment>Detection tuning</comment>
{$item}--min-block-size, --mode, --similarity, --max-df, --candidate-budget,
{$item}--optional-blocks, --optional-blocks-containment,
{$item}--min-impact, --min-safety, --fail-on-impact, --max-clusters,
{$item}--score-mode, --max-hole-coverage,
{$item}--exact-only, --kinds, --auto-tune,
{$item}--ted-weights, --db-aware, --trinity-collapse, --honor-gitignore, --symbols, --lsh-tier,
{$item}--idiom-mining, --helper-adoption, --call-sequence, --literal-census,
{$item}--corpus-rollups, --themes,
{$item}--scorer, --ir-threshold,
{$item}--ml-pair-url, --ml-pair-allow-private, --ml-pair-threshold,
{$item}--profile

{$head}<comment>Output / reports</comment>
{$item}--html, --json, --sarif, --gitlab-sast, --checkstyle,
{$item}--csv, --prometheus, --timeseries,
{$item}--graphviz, --plantuml,
{$item}--refactor-patch, --refactor-tests,
{$item}--evidence-packs, --audit-md,
{$item}--diff, --patch, --apply, --apply-dir, --dry-run, --limit, --sort, --stats,
{$item}--summary-only, --clusters, --scope, --scope-labels, --pager, --debug-log, --history

{$head}<comment>CI / Baseline</comment>
{$item}--baseline, --baseline-out

{$head}<comment>Performance / runtime</comment>
{$item}--workers (-j), --no-cache, --no-incremental, --no-lazy-ast,
{$item}--max-memory, --low-memory, --stage, --diff-base,
{$item}--trust-in-root-cache

{$head}<comment>Interactive / UI</comment>
{$item}--tui, --plain, --theme, --watch

Run <info>phpdup --help</info> for full descriptions of each option.
HELP;
    }

    /**
     * THE error-voice venue (E-15, closing once-085): every refusal and halt
     * Command speaks rides here, never the stdout stream. A script piping
     * `phpdup` into a JSON consumer must never find `phpdup: ...` prose
     * mixed into the payload — stdout carries the report, stderr carries
     * the verdict that there is no report.
     *
     * One door, the E-04-agreed shape: a real console run hands the error
     * output back; a BufferedOutput host (unit pins, CommandTester) has no
     * second stream, so the voice stays in the buffer the test already
     * reads. Wording is byte-frozen by the roster tests — this venue moves
     * the STREAM only, never the `phpdup: ` text on either side of it.
     */
    private static function stderrVenue(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface
            ? $output->getErrorOutput()
            : $output;
    }

    /**
     * Bind argv BEFORE the parent's run(), so the one tokenizer error phpdup
     * owns becomes a phpdup-shaped admission refusal instead of a Symfony
     * usage dump.
     *
     * once-S20 (php-dup-finder-once-023, closing once-S49's banked follow-on):
     * the exit-code contract says a rejected option prints one clean
     * `phpdup:` line and exits 2 — the fence shell-S24 built lives in
     * execute(), which the tokenizer can beat. `--limit -1` never reaches
     * that fence: a token starting with "-" is read as the NEXT option, so
     * `--limit` looks value-less, binding throws inside Command::run(), and
     * the run dies in Symfony's boxed usage text at exit 1 — while the very
     * same request written `--limit=-1` passes through the boundary and gets
     * the friendly `limit must be >= 0` exit 2. One intent, two doors.
     *
     * This leg translates exactly the missing-value class and nothing else.
     * Unknown options (`--nope` → "does not exist") stay on Symfony's exit 1:
     * docs/CLI.md's exit-2 row deliberately does not cover them and
     * tests/Integration/CliSmokeTest pins that posture until the docs flip.
     * Re-raising every other binding error untouched keeps this door from
     * silently rerouting a class the contract does not promise at 2.
     *
     * The pre-bind is idempotent (Input::bind resets and re-parses from the
     * retained argv tokens), so parent::run() re-binds the same definition
     * and proceeds unchanged; analyze never sets ignoreValidationErrors(),
     * which would otherwise skip Symfony's own validation pass.
     */
    #[\Override]
    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->mergeApplicationDefinition();

        // shell-S28 (php-dup-finder-shell-039): --dry-run is VALUE_OPTIONAL so
        // both the bare flag and --dry-run=false reach execute(); a
        // VALUE_OPTIONAL token written bare would otherwise SWALLOW the next
        // argv token (ArgvInput probes it as the value whenever none was
        // attached), so `phpdup analyze --dry-run src` would lose src and die
        // at the path door. Attaching the value BEFORE the first bind turns
        // the bare token into its explicit form; '--dry-run=' (empty value,
        // same consumption hazard) lands in the same shape. Everything past
        // a '--' end-of-options marker is an argument token and stays typed.
        if ($input instanceof \Symfony\Component\Console\Input\ArgvInput) {
            $this->attachBareDryRunValue($input);
        }

        try {
            $input->bind($this->getDefinition());
        } catch (ConsoleRuntimeException $e) {
            $flag = $this->missingValueFlag($e->getMessage());
            if ($flag === null) {
                throw $e; // not the missing-value class — Symfony's door stands
            }

            self::stderrVenue($output)->writeln(sprintf(
                '<error>phpdup: The "%s" option requires a value. A value that begins with "-" is only admitted attached to the flag, e.g. %s=<value></error>',
                $flag,
                $flag,
            ));

            return 2;
        }

        return parent::run($input, $output);
    }

    /**
     * The flag behind a "requires a value" binding failure, or null when the
     * message is any other console error. Narrow on purpose — see run().
     */
    private function missingValueFlag(string $message): ?string
    {
        return preg_match(self::MISSING_VALUE_PATTERN, $message, $matches) === 1
            ? $matches['flag']
            : null;
    }

    /**
     * Rewrite bare `--dry-run` / empty-value `--dry-run=` argv tokens into
     * the explicit `--dry-run=true` form. See run() for the WHY: a
     * VALUE_OPTIONAL token without an attached value peeks at the next
     * token, which would turn `analyze --dry-run src/` into dry-run='src/'.
     * Tokens after the '--' end-of-options marker are argument values and
     * are left exactly as typed.
     */
    private function attachBareDryRunValue(\Symfony\Component\Console\Input\ArgvInput $input): void
    {
        $tokens = $input->getRawTokens();
        $changed = false;
        foreach ($tokens as $i => $token) {
            if ($token === '--') {
                break;
            }
            if ($token === '--dry-run' || $token === '--dry-run=') {
                $tokens[$i] = '--dry-run=true';
                $changed = true;
            }
        }
        if (!$changed) {
            return;
        }

        // setTokens() is protected in the vendored Symfony line; Input::bind()
        // re-runs parse() over the `tokens` property on EVERY bind, and this
        // command binds (run() pre-bind + parent rebind) strictly after this
        // point, so writing the property pre-bind is the whole contract. If a
        // future Symfony renames the property the write fails loudly instead
        // of silently skipping normalization — and the bare-flag subprocess
        // pin in CliDefaultShadowingTest turns red on any drift (an
        // attached-value-less --dry-run would eat the next token there).
        $property = new \ReflectionProperty($input, 'tokens');
        $property->setAccessible(true);
        $property->setValue($input, $tokens);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // once-S03 (php-dup-finder-once-009): `--plain` has promised "no ANSI
        // colours" in its help text since day one, but the flag only ever
        // gated the TUI leg (shouldRunTui); the CLI leg kept decorating, so
        // a PTY-backed run with --plain still got full ANSI. The promise is
        // now kept at the command level: --plain forces the Symfony stream
        // output non-decorated for the whole run, so the <info>/<comment>
        // tag renderers and every isDecorated()-gated arm (CliReporter's
        // Theme::plain() switch) render bare text, byte-identical to the
        // --no-ansi posture. The gate is deliberately decor-only — it does
        // not touch the input's --ansi/--no-ansi handling and it does not
        // alter TUI admission, so shouldRunTui() keeps its meaning. It sits
        // here because this runs strictly after Application::configureIO has
        // applied the flag-derived decor state: a later setDecorated(false)
        // cannot be undone by Symfony, which is what makes the help's
        // "Force plain" wording true for --plain --ansi as well.
        if ($input->getOption('plain')) {
            $output->setDecorated(false);
        }

        // once-S65 (php-dup-finder-once-134 + once-228): the width boot —
        // the one sugar-cli WidthProbe read for this process happens HERE,
        // at the command boundary, and CliReporter memoizes it for every
        // report this run renders. Before this step the reporter probed per
        // render: a `tput cols` shell_exec on each report (once-228), an
        // unportable leg on Windows (once-134), and a floor-20 rejection
        // that discarded truthful narrow terminals into a hard 100. The
        // boot is order-invariant (lazy render-side boot is identical in
        // value); it sits here so the read is visibly a process-boundary
        // event, matching the probe's env-only semantics.
        \Phpdup\Reporting\CliReporter::bootTerminalWidth();

        $admitted = $this->admitAnalysis($input, $output);
        if (isset($admitted['code'])) {
            return $admitted['code'];
        }

        return $this->dispatch($input, $output, $admitted['config'], $admitted['buildPipeline'], $admitted['runtimeOptions'], $admitted['diffCohort'], $admitted['perDirConfigNotes']);
    }

    /**
     * Audit-reuse extraction (behavior-preserving, 1:1 from the old execute()
     * head): every admission door — config parsing, profile/auto-tune,
     * missing roots, diff-base cohort, runtime options, plugin screening,
     * the apply safety gates and the cache-trust arming — decided BEFORE
     * the pipeline is built. `phpdup audit` rides the very same doors so
     * its analysis behaves exactly like analyze's.
     *
     * @return array<string, mixed> ['code' => int] when a door refused the
     *                              invocation (the door already emitted
     *                              its line), else the drive bundle
     *                              config/buildPipeline/runtimeOptions/diffCohort
     */
    protected function admitAnalysis(InputInterface $input, OutputInterface $output): array
    {
        if ($input->getOption('validate-config')) {
            return ['code' => $this->validateConfigOnly($input, $output)];
        }

        $paths = $input->getArgument('paths');
        if (!$paths) {
            self::stderrVenue($output)->writeln('<error>phpdup: at least one path is required.</error>');
            self::stderrVenue($output)->writeln('Run <info>phpdup --help</info> for usage and a grouped option reference.');
            self::stderrVenue($output)->writeln('Example: <info>phpdup src/ --html=build/dup-report</info>');
            return ['code' => 2];
        }

        // shell-S28 (once-S31-r1 F-2, routed through shell-S27-r1 §(b)):
        // absolutize the argv scan roots at this boundary — every consumer
        // below (profile auto-detect, auto-tune probe, Config load, diff-base
        // cohort, cache-trust gate, FileScanner walk) then walks the real
        // filesystem, and the shipped-artifact silent-zero dies at its root
        // instead of at each stat site. See the method for the phar story.
        $paths = $this->absoluteArgvScanRoots($paths);

        $overrides = $this->parseCliOverrides($input, $output);
        if ($overrides === null) {
            return ['code' => 2]; // parseCliOverrides emitted the specific error and rejected the input
        }

        // shell-S25 (php-dup-finder-shell-012): profile admission now shares
        // the parseCliOverrides failure door — a rejected --profile throws
        // out of resolveProfile and lands in the exit-2 catch below, never
        // degrading into a silent default-settings run with exit 0. The
        // auto-tune probe sits in the same door: its band must see the
        // profile's exclude list (php-dup-finder-shell-043), and every
        // admission failure short-circuits before the pipeline.
        $perDirConfigNotes = [];
        try {
            // once-S27 (php-dup-finder-once-031): resolveProfile now fills
            // its OWN $profileOverrides tier (it no longer gap-fills
            // $overrides), so --profile can no longer outrank an explicit
            // --config key. The tier flows into the probe (locked-knob
            // honesty) and the loader (documented intermediate precedence).
            $profileOverrides = [];
            $profileExclude = $this->resolveProfile($input, $output, $paths, $profileOverrides);

            $autoTuneExactOnly = $this->resolveAutoTune($input, $output, $paths, $overrides, $profileExclude, $profileOverrides);

            $loader = $this->doorConfigLoader();
            $config = $loader->load(
                paths: $paths,
                configFile: $input->getOption('config'),
                overrides: $overrides,
                profileExclude: $profileExclude,
                profileOverrides: $profileOverrides,
            );
            // sh-06 (php-dup-finder-shell-006): the loader recorded one
            // disclosure note per accepted per-directory layer (and the
            // opt-out note when --no-per-dir-configs disabled discovery).
            // Captured at the door because exactly one load per run rides
            // it (the retired-reload note below keeps this true); the pump
            // in runAnalysis() folds them into the scan-notes channel at
            // the first Preprocessing frame — after ScanningStage's path
            // census settled (so the 'N path(s) skipped' attribution
            // stays clean) and before ReportStage builds the payload.
            $perDirConfigNotes = $loader->perDirectoryConfigNotes();
        } catch (\RuntimeException | \InvalidArgumentException | \TypeError $e) {
            // Invalid config, un-coercible numeric flag values, and rejected
            // --profile values surface as the conventional friendly exit 2,
            // never as a raw stack trace.
            //
            // shell-S27 (php-dup-finder-shell-015) widens this arm to
            // \TypeError as a CLASS rule: any TypeError surfacing from the
            // Config construction behind this door is an admission-shape
            // failure — pre-leg, a root config carrying "apply": "yes"
            // reached `new Config(...)` unvalidated and died at exit 255
            // with the raw arg-#44 message. A tests/ census shows zero
            // legitimate runtime TypeErrors expected to crash raw here
            // (every "TypeError" hit in tests/ asserts its ABSENCE), so
            // translating the class loses no debuggability: the friendly
            // line still carries PHP's full ctor message verbatim.
            self::stderrVenue($output)->writeln('<error>phpdup: ' . Markup::escape($e->getMessage()) . '</error>');
            return ['code' => 2];
        }

        // once-S69 (php-dup-finder-once-079): admit an unwritable --debug-log
        // path here — before the pipeline constructs a DebugLogger and before
        // any analysis work starts. Old posture: the run continued, append()
        // retried fopen per debug message (warning spam), and shutdown could
        // still die. Now: one clear error line, usage exit 2, nothing opened.
        if ($config->debugLog !== null) {
            $debugLogError = DebugLogger::admissionProbe($config->debugLog);
            if ($debugLogError !== null) {
                // shell-S09: the path is argv bytes (escape at the sink); the
                // OS reason is admissionProbe's stripped fopen diagnostic —
                // bounded system vocabulary, kept raw so its (N) grammar stays
                // byte-identical (see impl table adjudication).
                self::stderrVenue($output)->writeln('<error>phpdup: --debug-log path is not writable: '
                    . Markup::escape($config->debugLog) . ' (' . $debugLogError . ')</error>');
                return ['code' => 2];
            }
        }

        // once-S37 (php-dup-finder-once-041, U-05/QA-M1): a nonexistent scan
        // path used to produce a CLEAN-LOOKING NOTHING — 'scanning 1 path(s)
        // → 0 files' and exit 0, the shape a CI leg trusts. Admission runs
        // before the pipeline, in the shell-S23/once-S69 door posture (one
        // error line, exit 2, no work started). The check mirrors
        // FileScanner's own door: a directory root or a real file root is
        // accepted; only a path that is neither is refused. A root that
        // exists but is unreadable is NOT refused here — that stays on the
        // skipNotes channel, because the run legitimately continues with
        // the paths that do work.
        $missingRoots = [];
        foreach ($config->paths as $root) {
            if (!is_dir($root) && !is_file($root)) {
                $missingRoots[] = $root;
            }
        }
        if ($missingRoots !== []) {
            self::stderrVenue($output)->writeln('<error>phpdup: path not found: ' . implode(', ', array_map(
                static fn (string $root): string => Markup::escape($root),
                $missingRoots,
            )) . '</error>');
            return ['code' => 2];
        }

        // once-S34 (php-dup-finder-once-038): resolve the --diff-base cohort
        // HERE, before the pipeline exists — named roots, repo-relative git,
        // unicode paths, honest empty-cohort refusal. Old posture: the
        // stage-level probe joined repo-relative git paths under the scan
        // root (only correct for toplevel roots), so a subdir/file root
        // silently collected nothing and ClusterStage's "no changes" rule
        // turned the gate premise into a FULL unscoped scan. Now:
        //  • FileScanner::resolveDiffCohort maps git output against the
        //    real toplevel (git -C … rev-parse --show-toplevel), filters to
        //    the named roots, and runs diff with -c core.quotePath=false so
        //    non-ASCII changed paths match disk (XP-03);
        //  • a git refusal exits 2 here, before any discovery (same shell-
        //    S23 early-abort posture, one probe earlier, message wording
        //    preserved);
        //  • an empty cohort — the misconfiguration case the finding was
        //    about — exits 2 with a message instead of the silent fallback;
        //  • a resolved cohort is threaded to dispatch and pre-set on every
        //    PipelineState, while the pipeline's OWN config is the loaded
        //    one with diff_base explicitly vacated (sh-05 named-copy venue):
        //    ScanningStage probes only when that
        //    key is set, so the legacy join never double-probes and never
        //    prints a count its broken mapping discarded. The single
        //    truthful count line below is emitted by this admission, in the
        //    shell-S23 message shape (same position in the output order).
        $diffCohort = null;
        $pipelineConfig = $config;
        if ($config->diffBase !== null) {
            $cohort = FileScanner::resolveDiffCohort($config->paths, $config->diffBase);
            if ($cohort['error'] !== null) {
                // shell-S34 (php-dup-finder-shell-025): the error string
                // embeds the probed directory name and git's raw stderr —
                // untrusted bytes, markup-escaped before they touch the
                // <error> line.
                // shell-S10 (php-dup-finder-shell-045): display sweep
                // (forge/control/Cf bytes -> visible text) rides INSIDE
                // the escape; composition order is adjudicated once on
                // ControlText::displayable(), at every diff-base/scanError
                // echo in this file.
                self::stderrVenue($output)->writeln('<error>' . Markup::escape(ControlText::displayable($cohort['error'])) . '</error>');
                return ['code' => 2];
            }
            if ($cohort['paths'] === []) {
                // once-S21a: the named-root count agrees with its noun and
                // the unmatched tail routes through the seam with the verb
                // ('is' at one path, 'are' above) — 'no changed files' is a
                // zero-quantity plural and stays fixed prose.
                $unmatched = count($cohort['unmatched']);
                self::stderrVenue($output)->writeln(sprintf(
                    '<error>phpdup: --diff-base %s: no changed files match the named scan %s; refusing the unscoped full scan%s</error>',
                    // shell-S34: the refusal echoes the raw argv ref.
                    // shell-S10: display sweep inside the escape (see the
                    // cohort-error arm for the composition ruling).
                    Markup::escape(ControlText::displayable($config->diffBase)),
                    CountPhrase::noun(count($config->paths), 'root'),
                    $cohort['unmatched'] === []
                        ? ''
                        : ' — ' . CountPhrase::phrase($unmatched, 'changed path')
                            . ' in range ' . ($unmatched === 1 ? 'is' : 'are') . ' not on disk under the roots',
                ));
                return ['code' => 2];
            }
            $diffCohort = $cohort['paths'];
            // shell-S34: the count echo carries the raw ref twice.
            // once-S21a: cohort is non-empty here, so '1 changed file' is
            // reachable and must agree with its noun.
            // shell-S10: both ref interpolations ride the display sweep
            // inside the escape (raw argv bytes, control class included).
            $output->writeln(sprintf(
                "<info>phpdup</info> diff-base %s: %s from git diff --name-only %s..HEAD",
                Markup::escape(ControlText::displayable($config->diffBase)),
                CountPhrase::phrase(count($diffCohort), 'changed file'),
                Markup::escape(ControlText::displayable($config->diffBase)),
            ));
            if ($cohort['unmatched'] !== []) {
                // XP-03's "report unmatched" leg: changed-but-gone paths
                // under a named root are disclosed, never silently dropped.
                // shell-S34: every disclosed path is a raw git output byte.
                // once-S21a: seam phrase + named-root noun + verb agreement.
                $gone = count($cohort['unmatched']);
                $output->writeln(sprintf(
                    '<comment>phpdup: --diff-base: %s under the named %s %s no longer on disk (deleted or renamed away); excluded from the cohort: %s</comment>',
                    CountPhrase::phrase($gone, 'changed path'),
                    CountPhrase::noun(count($config->paths), 'root'),
                    $gone === 1 ? 'is' : 'are',
                    // shell-S10: the disclosed paths are raw git output
                    // bytes (core.quotePath=false) — sweep inside escape.
                    implode(', ', array_map(static fn (string $p): string => Markup::escape(ControlText::displayable($p)), $cohort['unmatched'])),
                ));
            }
            // sh-05 (php-dup-finder-shell-005): derive the pipeline config
            // from the already-loaded Config through the named-copy venue —
            // NOT a second loader pass. The retired re-load re-ran the whole
            // per-directory discovery walk (config file, CLI overrides and
            // profile layers all re-resolved) purely to drop one key, and
            // every discovery skip note echoed on STDERR a second time.
            // Both sources of diff_base (CLI flag and config file) vacate
            // here exactly as the explicit-null override did: admission
            // already consumed the resolved value; the pipeline must not
            // re-derive the cohort through the legacy mapping.
            $pipelineConfig = $config->withoutDiffBase();
        }

        // shell-S27 (php-dup-finder-shell-053): the loaded Config already
        // folds flag OR file — parseCliOverrides writes overrides['apply']
        // only when --apply is present, and OverrideResolver precedence
        // makes an override beat the file. Passing the folded value keeps
        // the render door and the Config looking at one truth; the raw
        // flag alone used to leave a config-driven apply inert.
        $runtimeOptions = $this->parseRuntimeOptions(
            $input,
            $output,
            $autoTuneExactOnly,
            applyMode: $pipelineConfig->apply,
            // once-S199: same one-truth fold for the apply ROOT — the flag
            // and the root file key are already arbitrated inside the
            // Config by the time the reportArgs sink is parsed.
            configuredApplyDir: $pipelineConfig->applyDir,
        );
        if ($runtimeOptions === null) {
            // shell-S24 (php-dup-finder-shell-013/014): parseRuntimeOptions
            // emitted the specific error and rejected the input — the run
            // ends here, before the pipeline is ever built. The old posture
            // printed the error line and carried on to a FULL analysis with
            // exit 0, so option mistakes were un-runnable-to and un-CI-able.
            return ['code' => 2];
        }

        // buildPipelineFactory only needs a subset of runtimeOptions
        $pipelineOpts = [
            'useCache'   => $runtimeOptions['useCache'],
            'exactOnly'  => $runtimeOptions['exactOnly'],
            'showStats'  => $runtimeOptions['showStats'],
            'maxMemoryMb' => $runtimeOptions['maxMemoryMb'],
            'stopAfter'  => $runtimeOptions['stopAfter'],
            'reportArgs' => $runtimeOptions['reportArgs'],
        ];
        // once-S06 (php-dup-finder-once-006): a TUI run NEVER pages. The
        // pager branch in ReportStage proc_opens $PAGER with its stdout on
        // the PROCESS's own STDOUT — the very terminal sugar-core takes
        // over with the alt screen — so `--tui --pager=auto|always` used to
        // drop `less` inside the running dashboard (once-006's pager half,
        // raised with the report-body half by TUI-01/U-02). Admission still
        // validates the raw --pager value (shell-S24's refusal door and the
        // render-only pin in CliDefaultShadowingTest stay true to the
        // flag); the suppression lands here, on the factory's copy, so the
        // CLI/watch paths keep the user's mode. This Command seam is the
        // pager-suppression entry once-S76's Pager-side no-TTY posture
        // builds on.
        if ($runtimeOptions['tuiMode']) {
            $pipelineOpts['reportArgs']['pagerMode'] = Pager::MODE_NEVER;
        }

        // once-S66 (finding once-075): screen the configured plugin list ONCE
        // in this parent process. A throwing plugin ctor used to detonate
        // inside every worker (and the refactor-side BlockAstLoader reload)
        // as a raw RuntimeException — Symfony usage dump, rc 1, no report.
        // Failing entries are excluded instead: one warning line each here,
        // one scan_notes note each via the factory, and the whole pipeline —
        // preprocess AND refactor — runs degraded on surviving names only
        // (the $pipelineConfig copy below is what dispatch() builds
        // PipelineState from, so no consumer ever sees a dead name again).
        // Severity is never laundered: a degraded-but-produced run stays
        // honestly exit 0 with its notes — the 0/1/2/3 contract (docs/CLI.md)
        // reserves nonzero for refused runs, and the plan asks for a warning,
        // not a failure.
        $pluginFailures = [];
        try {
            $pluginFailures = PluginRegistry::screenClassNames($pipelineConfig->normalizationPlugins);
        } catch (\RuntimeException | \InvalidArgumentException | \TypeError $e) {
            // Malformed entries are admission-class (same door as the config
            // load above). ConfigLoader::assertListOfStrings already bounds
            // every supported path here; belt discipline keeps the arm.
            self::stderrVenue($output)->writeln('<error>phpdup: ' . Markup::escape($e->getMessage()) . '</error>');
            return ['code' => 2];
        }
        $pluginNotes = [];
        if ($pluginFailures !== []) {
            $survivingPlugins = [];
            foreach ($pipelineConfig->normalizationPlugins as $pluginName) {
                if (!isset($pluginFailures[$pluginName])) {
                    $survivingPlugins[] = $pluginName;
                    continue;
                }
                $note = sprintf(
                    "normalization plugin '%s' excluded (run degraded): %s",
                    $pluginName,
                    $pluginFailures[$pluginName],
                );
                $pluginNotes[] = $note;
                $output->writeln('<comment>phpdup: warning: ' . Markup::escape($note) . '</comment>');
            }
            $pipelineConfig = $pipelineConfig->withNormalizationPlugins($survivingPlugins);
        }
        $pipelineOpts['pluginExclusionNotes'] = $pluginNotes;

        // output-010 (S52 xg leg, 'shell src/Cli/Command.php ... explicitly
        // configured root, never CWD-default'): the apply directory reaches
        // every downstream artifact path and summary row, so it is
        // ABSOLUTIZED here — at the pipeline-venue boundary — instead of
        // being resolved against whatever CWD the process happens to hold
        // when RefactorPatchReporter opens it (the finding's redirect
        // hazard is exactly the relative `refactored` moved by a CWD
        // change). parseRuntimeOptions keeps emitting the literal
        // `refactored` (frozen by shell-S28's shadowing pins and shell-
        // S25's straddle/admission pins on the option surface); this is a
        // pure statement on the factory's copy, riding the once-S06
        // pagerMode seam and landing behind the once-S66 screen exactly —
        // no admission or flag-surface ordering moves. The link refusals
        // and realpath-under-root containment belong to
        // ApplyExtractor::confineWriteTargets() (it re-runs the same
        // absolutization so library callers that bypass the shell are
        // confined too); threading the root itself from Config is the
        // next holder's leg (Config/ConfigLoader ride once-S67 live —
        // report-row; ServeCommand's own venue likewise). A failed
        // getcwd() leaves the literal untouched — the window's loud IO
        // diagnostic still names it.
        $applyDir = $pipelineOpts['reportArgs']['applyDir'];
        if (is_string($applyDir) && $applyDir !== '' && preg_match('#^([A-Za-z]:[\\\\/]|/)#', $applyDir) !== 1) {
            $applyCwd = getcwd();
            if ($applyCwd !== false) {
                $pipelineOpts['reportArgs']['applyDir'] = $applyCwd . '/' . $applyDir;
            }
        }
        $applyRoot = $pipelineOpts['reportArgs']['applyDir'];

        // once-S29 (php-dup-finder-once-033): APPLY-DIR SYMLINK GATE. The
        // absolutized apply directory is the root every apply-posture write
        // must stay inside — but the posture's OWN artifacts (apply.diff in
        // preview, apply-summary.md under real apply) are written by
        // RefactorPatchReporter before ApplyExtractor::confineWriteTargets()
        // ever sees a path, so a planted `refactored` symlink (output-S52
        // review probe E2E-1: the artifact silently landed in the link's
        // target) escapes the requested root at the shell venue even though
        // every member rewrite is individually confined. Refuse it here,
        // up front, in BOTH postures: named path + named link target +
        // remedy, loud, exit `3` riding the once-S04 safety-gate family,
        // zero analysis run and zero bytes written.
        if (is_string($applyRoot) && $applyRoot !== '' && is_link($applyRoot)) {
            $linkTarget = readlink($applyRoot);
            self::stderrVenue($output)->writeln('<error>phpdup: apply refused — the apply directory '
                . Markup::escape($applyRoot) . ' is a symbolic link'
                . ($linkTarget === false ? '' : ' (target ' . Markup::escape($linkTarget) . ')')
                . '; an apply run would write through it outside the requested root</error>');
            self::stderrVenue($output)->writeln('<comment>phpdup: remove the link (or run from a tree where '
                . Markup::escape($applyRoot) . ' is a plain directory) and re-run. '
                . 'No analysis was run and no file was written.</comment>');
            return ['code' => 3];
        }

        // once-S88 (php-dup-finder-once-111): CROSS-RUN APPLY COLLISION
        // GATE — the armed root's second pre-flight. FunctionNameRegistry
        // deduplicates generated function names in memory, PER RUN: it is
        // constructed fresh for every report payload and never persisted
        // (its Lifecycle law), so a second real apply onto a root an
        // earlier apply already populated cannot see that generation's
        // names — and the artifacts it would collide with are never swept
        // by design (once-S65: an apply output dir holds the extractor's
        // rewritten project tree). The orphaned Refactored/ declarations
        // load beside the new ones, and re-applying after a backup restore
        // would flatten the durable .orig originals the first apply's undo
        // story depends on. Refuse it before analysis, loud: every marker
        // named, the registry provenance named, the remedy named — exit `3`
        // riding the once-S04 safety-gate family, zero analysis and zero
        // bytes. The PREVIEW posture is exempt ON PURPOSE: its apply.diff
        // is an always-overwritten named artifact, re-running a preview on
        // the same root is the documented work loop (the committed pins do
        // it), and the overwrite is atomic (tmp+rename —
        // RefactorPatchReporter::writeFileAtomic), so a fresh preview can
        // never read a torn or stale-merged diff.
        if (is_string($applyRoot) && $pipelineOpts['reportArgs']['applyDryRun'] === false) {
            $occupied = FunctionNameRegistry::applyRootOccupancy($applyRoot);
            if ($occupied !== []) {
                self::stderrVenue($output)->writeln('<error>phpdup: real apply refused — the apply directory '
                    . Markup::escape($applyRoot)
                    . ' already holds the output of an earlier real apply</error>');
                foreach ($occupied as $marker => $reason) {
                    self::stderrVenue($output)->writeln('  <error>' . Markup::escape($marker)
                        . ' — ' . Markup::escape($reason) . '</error>');
                }
                self::stderrVenue($output)->writeln('<comment>phpdup: generated function names are deduplicated in memory per run: '
                    . 'FunctionNameRegistry is constructed fresh for every report and never persisted, so this run '
                    . 'cannot see the names the earlier apply minted under '
                    . Markup::escape($applyRoot . '/Refactored') . '. Those orphans are never swept and load beside '
                    . 'this generation, reopening the redeclare class the registry exists to prevent.</comment>');
                self::stderrVenue($output)->writeln('<comment>phpdup: move the earlier generation aside — its backup/ holds the '
                    . 'originals it replaced — or re-run from a tree whose ./refactored is free. '
                    . 'No analysis was run and no file was written.</comment>');
                return ['code' => 3];
            }
        }

        // once-S199 (php-dup-finder-once-227): NAMED-ROOT OVERWRITE-SAFETY
        // GATE — the armed root's third pre-flight, and the ONLY one that
        // fires for a user-named directory. Until S199 every apply landed
        // in the CWD-fixed ./refactored, a window the operator created by
        // the posture itself; --apply-dir lets an operator point the real
        // apply at an EXISTING tree, and a tree that already holds foreign
        // bytes is not ours to merge into. The apply window lands
        // Refactored/ + backup/ + _autoload.php + apply-summary.md BESIDE
        // whatever is there, and the member rewrites back up their own
        // paths — an already-present generated artifact name would be
        // silently overwritten, and no notice-and-merge is honest when a
        // collision destroys bytes. So a REAL apply into an existing NON-
        // EMPTY named root refuses BEFORE any analysis or byte, exit `3`
        // riding the once-S04 safety-gate family (the S29 symlink gate and
        // the S88 cross-run gate stand ahead of it: an S88-marked phpdup
        // tree still answers with S88's more specific diagnosis; this gate
        // names what S88 cannot — foreign occupancy). A MISSING or EMPTY
        // named root is admitted (creating it is the documented first-
        // apply move). The gate fires ONLY for a user-NAMED root
        // ($pipelineConfig->applyDir !== null): an unnamed run keeps today
        // byte-for-byte, the S199 opt-in-only law, and the PREVIEW posture
        // stays exempt on purpose like under S88 (apply.diff is the always-
        // overwritten named artifact, written atomically). An existing
        // directory whose contents cannot be listed fails CLOSED — when
        // emptiness is undecidable the answer is refuse, the same posture
        // the S04 cleanliness law takes toward an undecided work tree.
        if ($pipelineConfig->applyDir !== null
            && is_string($applyRoot) && $applyRoot !== '' && is_dir($applyRoot)
            && $pipelineOpts['reportArgs']['applyDryRun'] === false) {
            $existing = @scandir($applyRoot);
            if ($existing === false) {
                self::stderrVenue($output)->writeln('<error>phpdup: real apply refused — the --apply-dir target '
                    . Markup::escape($applyRoot) . ' exists but its contents cannot be read</error>');
                self::stderrVenue($output)->writeln('<comment>phpdup: overwrite safety cannot decide whether the directory is '
                    . 'empty, and an undecided emptiness is a refusal, never a merge. No analysis was run '
                    . 'and no file was written.</comment>');
                return ['code' => 3];
            }
            $foreign = array_values(array_diff($existing, ['.', '..', '.']));
            if ($foreign !== []) {
                self::stderrVenue($output)->writeln('<error>phpdup: real apply refused — the --apply-dir target '
                    . Markup::escape($applyRoot) . ' already exists and is not empty</error>');
                foreach (array_slice($foreign, 0, 8) as $entry) {
                    // once-S10 doctrine inside the S199 gate: filesystem
                    // entry bytes go through the control-boundary screen
                    // BEFORE markup escaping, so a crafted name can neither
                    // forge lines nor slip ANSI through.
                    self::stderrVenue($output)->writeln('  <error>' . Markup::escape(ControlText::displayable($entry)) . '</error>');
                }
                if (count($foreign) > 8) {
                    self::stderrVenue($output)->writeln('  <error>… and ' . (count($foreign) - 8) . ' more</error>');
                }
                self::stderrVenue($output)->writeln('<comment>phpdup: the apply window writes Refactored/, backup/, '
                    . Markup::escape(\Phpdup\Refactor\ApplyExtractor::bootstrapStubPath($applyRoot))
                    . ' and apply-summary.md beside whatever is already there, and a generated artifact '
                    . 'whose name is already present would be silently overwritten. Point --apply-dir at a '
                    . 'new or empty directory, or clear this one first. No analysis was run and no file '
                    . 'was written.</comment>');
                return ['code' => 3];
            }
        }

        // once-S04 (php-dup-finder-once-004): ARMED-APPLY DIRTY GATE.
        // "Dormant stays dormant until gated": the armed posture is
        // --apply with --dry-run=false, and opening it must never land on
        // a tree the operator has uncommitted work in — the apply window
        // rewrites member files IN PLACE, so an interrupted or later-
        // regretted run needs the work tree itself to be the undo sheet.
        // When armed, every scan root is consulted with git: a root whose
        // work tree carries uncommitted TRACKED changes (untracked files
        // are deliberately not the apply path's business) refuses the run
        // BEFORE any analysis or byte — loud, exit 3 like the other
        // safety gates, remedy named. A root outside any git work tree,
        // or a machine without git, is honestly inapplicable (the window
        // belt below still refuses mid-run drift and post-write lint);
        // a work tree whose cleanliness cannot be decided fails CLOSED.
        // This sits after every admission door (exit-2 posture untouched,
        // parseRuntimeOptions order unmoved) and before the pipeline is
        // ever built.
        $applyArmed = is_string($pipelineOpts['reportArgs']['applyDir'])
            && $pipelineOpts['reportArgs']['applyDryRun'] === false;
        if ($applyArmed) {
            $dirtyTrees = self::dirtyGitWorkTrees($pipelineConfig->paths);
            if ($dirtyTrees !== []) {
                foreach ($dirtyTrees as $entry) {
                    self::stderrVenue($output)->writeln('<error>phpdup: real apply refused — '
                        . Markup::escape($entry['root'])
                        // once-S21a: rows >= 1 here; '1 uncommitted tracked
                        // change' must agree with its noun.
                        . ' is a git work tree with '
                        . CountPhrase::phrase(count($entry['rows']), 'uncommitted tracked change')
                        . '</error>');
                    foreach (array_slice($entry['rows'], 0, 8) as $row) {
                        self::stderrVenue($output)->writeln('  <error>' . Markup::escape($row) . '</error>');
                    }
                }
                self::stderrVenue($output)->writeln('<comment>phpdup: commit or restore the changes above, or '
                    . 'drop --dry-run=false to stay in preview mode. '
                    . 'No analysis was run and no file was written.</comment>');
                return ['code' => 3];
            }
            $output->writeln('<comment>phpdup: real apply armed (--dry-run=false) — '
                . 'member files will be rewritten; originals back up under '
                . Markup::escape((string) $pipelineOpts['reportArgs']['applyDir']) . '/backup</comment>');
        } elseif (is_string($applyRoot)) {
            // once-S29: honest PREVIEW posture announcement, mirroring the
            // armed line above — every apply run now states, before the
            // pipeline is built, exactly what will and will not touch disk
            // (finding once-033: the surface was inert-but-documented).
            $output->writeln('<comment>phpdup: dry-run apply posture (--dry-run default) — '
                . 'a preview patch lands under ' . Markup::escape($applyRoot)
                . '/apply.diff; no member file is rewritten. Re-run with --dry-run=false to apply.</comment>');
        }

        $buildPipeline = $this->buildPipelineFactory($pipelineOpts);

        // engine-006 read-path trust gate. The default cache_dir is the
        // relative `.phpdup-cache`, so a normal run stores blobs INSIDE the
        // scanned tree. Cloning an untrusted repo and running `analyze .`
        // would then serve the repo author's committed decoy blob as if it
        // were freshly parsed code. Unless the operator opts in with
        // --trust-in-root-cache, refuse every disk-cache read for such a
        // run: the analysis is simply cold (real source is re-parsed), and
        // a planted cache can no longer fabricate a duplicate. Armed BEFORE
        // dispatch so the pcntl_fork workers inherit the flag (true fork);
        // the serial fallback reads the same process-wide state. Writes stay
        // untouched — a cold read repopulates the correct blob for next time.
        // shell-S47 (SEC-RT-05): the decision itself is the shared venue
        // CacheTrustGate::refuseInRootCacheReads(), which serve's two
        // dispatchers arm identically — this door folds its own run's
        // cache posture and hands the rest over. The notice below stays
        // the CLI's own voice (the other channels speak through error_log,
        // not a console the remote caller can read).
        $refuseInRootCacheReads = CacheTrustGate::refuseInRootCacheReads(
            $pipelineConfig,
            useCache: $runtimeOptions['useCache'] && $pipelineConfig->cacheDir !== '',
            trusted: (bool)$input->getOption('trust-in-root-cache'),
        );
        if ($refuseInRootCacheReads) {
            $output->writeln(sprintf(
                '<comment>phpdup: ignoring the AST cache in %s because it lives inside the scanned tree (a committed cache there could be a planted decoy). This run is cold; pass --trust-in-root-cache only for repositories you trust.</comment>',
                $pipelineConfig->cacheDir,
            ));
        }

        // once-S51 (php-dup-finder-once-119): serial-fallback parity with
        // `serve`. On a pcntl-less host the pool quietly substitutes
        // in-process work for the requested forks; serve has been naming
        // that fact at startup since once-S97, but analyze was mute and the
        // one debug line that could tell you lied (printed worker counts
        // while serial). Speak the shared notice (WorkerPool is the string's
        // one home) once at admission, DEFAULT verbosity, before any mode
        // branches — CLI, TUI, watch and audit all ride this door. The
        // requested serial posture (workers == 1) is not a substitution and
        // never speaks, exactly like serve's gate.
        if ($pipelineConfig->workers !== 1 && !WorkerPool::isAvailable()) {
            $output->writeln('<comment>phpdup:</comment> ' . WorkerPool::serialFallbackNotice($pipelineConfig->workers, '--workers'));
        }

        return [
            'config'         => $pipelineConfig,
            'buildPipeline'  => $buildPipeline,
            'runtimeOptions' => $runtimeOptions,
            'diffCohort'     => $diffCohort,
            'perDirConfigNotes' => $perDirConfigNotes,
        ];
    }

    /**
     * shell-S47 (once-061 single-venue law): the in-root predicate that
     * used to live here moved VERBATIM to
     * {@see CacheTrustGate::residesInScanRoot()} — serve's dispatchers arm
     * through that venue too, so Command keeps no private copy. The
     * shell-S25 geometry pin rides the move (ConfigLoaderTest now admits
     * the venue directly — reflection on a delegator is dead weight).
     *
     * shell-S28 (once-S31-r1 F-2 / shell-S27-r1 §(b)): absolutize every argv
     * scan root at the Command boundary so a relative root resolves against
     * the invocation CWD — never the phar archive root. Inside an executed
     * phar, PHP's stream layer resolves RELATIVE file calls against the
     * archive regardless of Phar::interceptFileFuncs() (once-S31's micro-phar
     * evidence: is_dir('dup') false, is_dir('.') false, is_dir('/abs/dup')
     * true, getcwd() normal), so the README-documented shipped form
     * `phpdup analyze <rel>/` silently printed "1 path(s) → 0 files" at exit
     * 0 while the checkout analyzed the same pair. Anchoring the spellings
     * on getcwd() at admission fixes it at the root for EVERY consumer
     * (profile auto-detect, auto-tune probe, Config load, diff-base cohort,
     * cache-trust gate, FileScanner walk) without touching the walk itself:
     * once-S28's prune/re-root + skipNotes contract and once-S87's
     * disk-identity dedupe receive already-absolute paths and stay exactly
     * as written. Per-directory config discovery is unaffected by design —
     * its keys are realpath() answers (ConfigLoader) and Config::effectiveFor
     * realpath-matches — relative vs absolute argv cannot shift which
     * .phpdup.json wins (once-S27-r1 §(b) probe + this lane's pin).
     *
     * A phar:// answer from realpath() (if the wrapper ever resolves a
     * relative spelling INSIDE the archive) is re-anchored on the invocation
     * cwd by lexical join — an archive path is useless to FileScanner.
     * An empty-string element passes through untouched: it is falsy at the
     * admission door above only in list position, and every existing
     * consumer treats '' as a no-op root (CacheTrustGate::residesInScanRoot skips it).
     *
     * @param list<string> $paths argv path spellings as typed
     * @return list<string> absolute real-filesystem roots
     */
    private function absoluteArgvScanRoots(array $paths): array
    {
        $cwd = getcwd();
        if ($cwd === false) {
            return $paths; // cannot anchor — keep the typed spellings (same fail-open posture as the cache-trust gate)
        }

        $roots = [];
        foreach ($paths as $root) {
            if ($root === '') {
                $roots[] = $root;
                continue;
            }
            $abs = CacheTrustGate::toAbsolutePath($root, $cwd);
            if (str_starts_with($abs, 'phar://')) {
                $abs = CacheTrustGate::lexicalJoin($root, $cwd);
            }
            $roots[] = $abs;
        }
        return $roots;
    }

    /**
     * Wall deadline for one armed-apply cleanliness child (seconds).
     * once-S04 (php-dup-finder-once-004).
     */
    private const APPLY_GIT_TIMEOUT_S = 20.0;

    /**
     * once-S04 (php-dup-finder-once-004): the git work trees under the
     * scan paths that are DIRTY against their index — the armed-apply
     * gate's verdict input. Tracked changes only (--untracked-files=no):
     * the apply path rewrites tracked member files, and unrelated scratch
     * files in the tree are not its business. Each returned entry names
     * one toplevel plus its porcelain rows (or, when cleanliness could
     * not be DECIDED, the single fail-closed reason row). Truth table,
     * honestly disclosed: path not inside any git work tree, or git
     * cannot be spawned at all => inapplicable, no entry (the ApplyExtractor
     * window belts — pre-window re-read and post-write `php -l` — still
     * guard the run); a work tree whose rev-parse or status is killed on
     * deadline or fails after a good rev-parse => refused as undecidable;
     * tracked rows => refused as dirty; clean => no entry.
     *
     * @param list<string> $scanPaths absolutized scan roots/files
     * @return list<array{root: string, rows: list<string>}>
     */
    private static function dirtyGitWorkTrees(array $scanPaths): array
    {
        /** @var array<string, list<string>> $consulted toplevel => rows, insertion-ordered */
        $consulted = [];
        foreach ($scanPaths as $path) {
            $probe = is_dir($path) ? $path : dirname($path);
            $rev = self::runGit(['git', '-C', $probe, 'rev-parse', '--show-toplevel']);
            if ($rev === null || $rev['exit'] > 0) {
                // git itself absent, or this path sits outside every work
                // tree — the gate is inapplicable here (matrix row above).
                continue;
            }
            if ($rev['exit'] < 0) {
                $consulted[$probe] = ['git rev-parse was killed at the deadline — cleanliness undecidable'];
                continue;
            }
            $root = trim($rev['out']);
            if ($root === '' || isset($consulted[$root])) {
                continue; // already consulted by an earlier sibling path
            }
            $status = self::runGit(['git', '-C', $root, 'status', '--porcelain', '--untracked-files=no']);
            if ($status === null || $status['exit'] !== 0) {
                // rev-parse says this IS a work tree but status could not
                // answer cleanly — fail CLOSED: an armed apply onto a
                // tree we cannot prove clean is exactly the accident the
                // gate exists to refuse.
                $consulted[$root] = [sprintf(
                    'git status failed (exit %d) — cleanliness undecidable',
                    $status === null ? -1 : $status['exit'],
                )];
                continue;
            }
            $rows = [];
            foreach (explode("\n", $status['out']) as $line) {
                if ($line !== '') {
                    $rows[] = $line;
                }
            }
            // Clean trees are remembered as consulted too, so a sibling
            // path in the same tree is not re-spawned; they contribute no
            // refusal rows below.
            $consulted[$root] = $rows;
        }
        $dirty = [];
        foreach ($consulted as $root => $rows) {
            if ($rows !== []) {
                $dirty[] = ['root' => $root, 'rows' => $rows];
            }
        }
        return $dirty;
    }

    /**
     * Run one argv child (git) on the ONE shared transport (shell-S01):
     * GitCli::run with this gate's own APPLY_GIT_TIMEOUT_S deadline as a
     * per-call timeout argument — the 20s semantics of the old bespoke
     * pipe leg are kept, not retimed. Transport-code failure classes map
     * onto the gate's original truth-table markers: CODE_NO_LAUNCH =>
     * null (the caller's "git is simply absent" signal), CODE_TIMEOUT and
     * CODE_OUTPUT_LIMIT => exit -1 (the child was killed before answering
     * — undecidable either way; the cap is a new honest addition, a
     * runaway stream can no longer grow the parent without bound). Git's
     * own positive codes ride through unchanged. 'out' keeps the old
     * carriage order (stdout first, then the stderr text; the old pump
     * interleaved them, and only refusal grammar ever reads these bytes —
     * the porcelain rows are stdout-only). The spawn-time cwd the old leg
     * passed is dropped as redundant: every argv here carries an absolute
     * -C, so git resolves the repository identically.
     *
     * @param list<string> $args
     * @return array{exit: int, out: string}|null
     */
    private static function runGit(array $args): ?array
    {
        [$out, $err, $code] = GitCli::run($args, self::APPLY_GIT_TIMEOUT_S);
        if ($code === GitCli::CODE_NO_LAUNCH) {
            return null;
        }
        $exit = match ($code) {
            GitCli::CODE_TIMEOUT,
            GitCli::CODE_OUTPUT_LIMIT => -1,
            default => $code,
        };

        return ['exit' => $exit, 'out' => $out . $err];
    }

    /**
     * E-49 (php-dup-finder-once-029): the refusal-facing spelling roster —
     * truthy/falsy pairs in help order (true|false|1|0|yes|no|on|off),
     * zipped from the two parser-side constants so the message a rejected
     * user reads is always the exact set the parser admits.
     */
    private static function boolFlagRoster(): string
    {
        $roster = [];
        foreach (self::BOOL_FLAG_TRUE_SPELLINGS as $i => $truthy) {
            $roster[] = $truthy;
            $roster[] = self::BOOL_FLAG_FALSE_SPELLINGS[$i];
        }
        return implode('|', $roster);
    }

    /**
     * Parse all CLI flags into a flat override dict.
     * Returns null on error (after emitting diagnostics); a legitimately
     * bare invocation returns [] — empty NO LONGER means error (NN1 made
     * that possible by removing --scorer's shadowing Symfony default).
     *
     * @return array<string, mixed>|null
     */
    private function parseCliOverrides(InputInterface $input, OutputInterface $output): ?array
    {
        $overrides = array_filter([
            'min_block_size'              => $input->getOption('min-block-size'),
            'normalization_mode'          => $input->getOption('mode'),
            'similarity_threshold'        => $input->getOption('similarity'),
            'min_cluster_impact'          => $input->getOption('min-impact'),
            'fail_on_impact'              => $input->getOption('fail-on-impact'),
            'max_clusters'                => $input->getOption('max-clusters'),
            'html'                        => $input->getOption('html'),
            'json'                        => $input->getOption('json'),
            'workers'                     => $input->getOption('workers'),
            'max_df'                      => $input->getOption('max-df'),
            'candidate_budget'            => $input->getOption('candidate-budget'),
            'max_hole_coverage'           => $input->getOption('max-hole-coverage'),
            'optional_blocks_containment' => $input->getOption('optional-blocks-containment'),
            'sort'                        => $input->getOption('sort'),
            'ted_weights'                 => $input->getOption('ted-weights'),
            'debug_log'                   => $input->getOption('debug-log'),
            'baseline'                    => $input->getOption('baseline'),
            'baseline_out'                => $input->getOption('baseline-out'),
            'diff_base'                   => $input->getOption('diff-base'),
            // once-S199: the path sibling of the apply posture (VALUE_REQUIRED,
            // so null when absent joins the array_filter's exclusion; the
            // Config-side fold happens in withOverrides like every other key —
            // shell-S27 one-truth doctrine: by the time parseRuntimeOptions
            // reads the flag for the reportArgs sink, the file/flag order is
            // already resolved into $pipelineConfig->applyDir).
            'apply_dir'                   => $input->getOption('apply-dir'),
            'scope'                       => $input->getOption('scope'),
        ], fn($v) => $v !== null);

        if ($input->getOption('db-aware')) {
            $overrides['db_aware'] = true;
        }
        if ($input->getOption('trinity-collapse')) {
            $overrides['trinity_collapse'] = true;
        }
        if ($input->getOption('honor-gitignore')) {
            // Rides the flat resolver like window_oversized;
            // root-only key, so a per-dir .phpdup.json cannot carry it.
            $overrides['honor_gitignore'] = true;
        }
        if ($input->getOption('no-per-dir-configs')) {
            // sh-06: deliberately NOT a flat-resolver ride — the key has no
            // Config property (CLI-only, like --trust-in-root-cache). It
            // exists solely so ConfigLoader::admit() sees the opt-out at the
            // discovery door; an unknown-to-schema key reaching the resolver
            // would demand a KNOWN_KEYS row and break the schema parity belt.
            $overrides['no_per_dir_configs'] = true;
        }
        if ($input->getOption('symbols')) {
            // Rides the flat resolver like honor_gitignore;
            // root-only key, so a per-dir .phpdup.json cannot carry it.
            $overrides['symbols_forced'] = true;
        }
        if ($input->getOption('lsh-tier')) {
            // Rides the flat resolver like symbols_forced;
            // root-only key, so a per-dir .phpdup.json cannot carry it.
            $overrides['lsh_tier'] = true;
        }
        // E-26 (once-057): the six demand knobs of the census/rollup family
        // joined the argv surface. Each rides the flat resolver exactly like
        // --lsh-tier above (CLI flag > config file > default), and each key
        // STAYS root-only — a per-directory .phpdup.json carrying one is
        // still refused at discovery, because every one of them is a
        // whole-run census, never a per-subtree stance. The Config
        // construction invariants (the fragment/kinds precondition and the
        // census-chain dependencies) are untouched: an argv leg cannot
        // half-arm any of these features any better than the file could.
        if ($input->getOption('idiom-mining')) {
            $overrides['idiom_mining'] = true;
        }
        if ($input->getOption('helper-adoption')) {
            $overrides['helper_adoption'] = true;
        }
        if ($input->getOption('call-sequence')) {
            $overrides['call_sequence'] = true;
        }
        if ($input->getOption('literal-census')) {
            $overrides['literal_census'] = true;
        }
        if ($input->getOption('corpus-rollups')) {
            $overrides['corpus_rollups'] = true;
        }
        if ($input->getOption('themes')) {
            $overrides['themes'] = true;
        }
        if ($input->getOption('history')) {
            // Same posture (flat resolver, root-only key). The
            // window months is deliberately flag-less (max_ted_size numeric
            // precedent) — this flag only arms; phpdup.json tunes.
            $overrides['history'] = true;
        }
        if ($input->getOption('scope-labels')) {
            // Same posture (flat resolver, root-only key). The
            // flag only arms the ladder census + the conditional payload
            // keys; there is nothing to tune beyond on/off.
            $overrides['scope_labels'] = true;
        }
        if ($input->getOption('apply')) {
            $overrides['apply'] = true;
        }

        $scorerOpt = $input->getOption('scorer');
        if ($scorerOpt !== null) {
            $scorerOpt = strtolower((string)$scorerOpt);
            if (!in_array($scorerOpt, self::SCORERS, true)) {
                self::stderrVenue($output)->writeln('<error>phpdup: --scorer must be one of ' . implode('|', self::SCORERS) . '</error>');
                return null;
            }
            $overrides['scorer'] = $scorerOpt;
        }

        $scoreModeOpt = $input->getOption('score-mode');
        if ($scoreModeOpt !== null) {
            $scoreModeOpt = strtolower((string)$scoreModeOpt);
            if (!in_array($scoreModeOpt, \Phpdup\Cli\Config::SCORE_MODES, true)) {
                self::stderrVenue($output)->writeln(sprintf(
                    '<error>phpdup: --score-mode must be one of %s</error>',
                    implode('|', \Phpdup\Cli\Config::SCORE_MODES),
                ));
                return null;
            }
            $overrides['score_mode'] = $scoreModeOpt;
        }

        $scopeOpt = $input->getOption('scope');
        if ($scopeOpt !== null && trim((string)$scopeOpt) === '') {
            // Open-set value (all|single|multi|ladder word|<repo-label>) —
            // only the empty string is a shape error the CLI can see.
            self::stderrVenue($output)->writeln('<error>phpdup: --scope must be a non-empty value (all|single|multi|intra-file|intra-package|cross-package|cross-repo|&lt;repo-label&gt;)</error>');
            return null;
        }

        $irThresholdOpt = $input->getOption('ir-threshold');
        if ($irThresholdOpt !== null) {
            // Pass the raw CLI string through: ConfigLoader::coerceNumerics()
            // owns the cast AND the [0,1] domain for ir_threshold. A blind
            // (float) cast here would launder garbage ('hot') into 0.0 and
            // silently exit 0, bypassing the boundary entirely.
            $overrides['ir_threshold'] = $irThresholdOpt;
        }

        $mlPairUrlOpt = $input->getOption('ml-pair-url');
        if ($mlPairUrlOpt !== null) {
            $url = (string)$mlPairUrlOpt;
            if ($url !== '') {
                // once-S42 (php-dup-finder-once-108): the pair leg admits
                // through MlPairClient's OWN family-aware door, not
                // MlClient::isAllowedUrl()'s blocking resolver walk — the
                // CLI path performs ZERO resolver round-trips (the door is
                // shape + bit-matrix only; hostname resolution stays
                // deferred to the client's one memoized dial-time check,
                // {@see \Phpdup\Ml\MlPairClient::pairEndpointDecision()}).
                // allowPrivate=true here is a POLICY DEFERRAL, not an
                // opt-in: this leg parses before ConfigLoader::load() can
                // merge ml_pair_allow_private, so the CLI refuses only what
                // BOTH policies refuse (scheme/host grammar, bracket
                // mismatch, numeric shorthands, reserved non-routable
                // space); private families pass here and are adjudicated
                // against the MERGED policy at the Config door, which runs
                // the same static and surfaces refusals through execute()'s
                // friendly load-catch (exit 2). The opt-in now speaks BOTH
                // spellings — root config key ml_pair_allow_private and
                // --ml-pair-allow-private (shell-S43) — merged by
                // ConfigLoader::load into the one door, so the relabel
                // renames only the URL token and the config-key names in
                // the guidance sentences stay truthful either way.
                $refusal = \Phpdup\Ml\MlPairClient::pairUrlAdmissionError(
                    rtrim($url, '/') . '/score-pair',
                    true,
                );
                if ($refusal !== null) {
                    self::stderrVenue($output)->writeln(sprintf(
                        '<error>phpdup: %s</error>',
                        str_replace('ml_pair_url', '--ml-pair-url', $refusal),
                    ));
                    return null;
                }
            }
            $overrides['ml_pair_url'] = $url;
        }

        $mlPairThresholdOpt = $input->getOption('ml-pair-threshold');
        if ($mlPairThresholdOpt !== null) {
            // Same boundary rationale as ir_threshold: raw string to
            // coerceNumerics(), no silent (float) laundering.
            $overrides['ml_pair_threshold'] = $mlPairThresholdOpt;
        }

        if ($input->getOption('ml-pair-allow-private')) {
            // shell-S43 (CONV-out[ml-pair-flag-roster]): VALUE_NONE — an
            // absent flag never lands the key, so the root config file /
            // Config::defaults() keep winning untouched. When armed, the
            // dict entry is the byte-same key+value the config file
            // writes; ConfigLoader::load merges the spellings into ONE
            // bool and the Config ctor's pair door stays the single
            // admission grammar (no second validation leg here).
            $overrides['ml_pair_allow_private'] = true;
        }

        $obFlag = $input->getOption('optional-blocks');
        if ($obFlag !== null) {
            $obFlag = strtolower((string)$obFlag);
            if (!in_array($obFlag, [...self::BOOL_FLAG_TRUE_SPELLINGS, ...self::BOOL_FLAG_FALSE_SPELLINGS], true)) {
                self::stderrVenue($output)->writeln('<error>phpdup: --optional-blocks must be one of ' . self::boolFlagRoster() . '</error>');
                return null;
            }
            $overrides['optional_blocks_enabled'] = in_array($obFlag, self::BOOL_FLAG_TRUE_SPELLINGS, true);
        }

        if ($input->getOption('no-incremental')) {
            $overrides['incremental'] = false;
        }
        if ($input->getOption('no-lazy-ast')) {
            $overrides['lazy_ast']   = false;
        }
        if ($input->getOption('low-memory')) {
            $overrides['low_memory'] = true;
        }

        // Validate --sort eagerly so the user gets a friendly exit 2 instead
        // of an uncaught InvalidArgumentException out of Config::__construct.
        $sortOpt = $input->getOption('sort');
        if ($sortOpt !== null) {
            try {
                \Phpdup\Reporting\ClusterSort::parse((string)$sortOpt);
            } catch (\InvalidArgumentException $e) {
                // once-S23 (php-dup-finder-once-045): ClusterSort's message
                // is a clause that stops before the terminator — this wrap
                // is the sentence. The old template pasted a SECOND
                // "Valid keys: …" sentence behind the clause, minting the
                // '…id.. Valid keys: …' seam and listing the keys twice.
                self::stderrVenue($output)->writeln(sprintf(
                    '<error>phpdup: --sort %s.</error>',
                    Markup::escape($e->getMessage()),
                ));
                return null;
            }
        }

        $kindsOpt = $input->getOption('kinds');
        if ($kindsOpt !== null) {
            $kinds = array_values(array_filter(array_map('trim', explode(',', (string)$kindsOpt))));
            // shell-S07: `--kinds=` (and its comma-only twins `--kinds=,`,
            // whitespace arms) used to collapse to [] right here, sail past
            // the array_diff gate below — nothing in an empty roster is
            // invalid — and land on Config as allowedKinds=[], whose
            // construction rule empty-means-all silently WIDENED the run to
            // every kind. A flag that asked for no kinds must not be the
            // same command as no flag; refuse the empty roster at admission
            // instead. The construction rule itself stays (that is Config
            // doctrine, consumed by BlockExtractor), only admission tightens.
            if ($kinds === []) {
                self::stderrVenue($output)->writeln(sprintf(
                    '<error>phpdup: --kinds invalid: empty roster is not accepted. Valid: %s</error>',
                    implode(',', \Phpdup\Extraction\BlockExtractor::ALL_KINDS),
                ));
                return null;
            }
            $invalid = array_diff($kinds, \Phpdup\Extraction\BlockExtractor::ALL_KINDS);
            if ($invalid) {
                self::stderrVenue($output)->writeln(sprintf(
                    '<error>phpdup: --kinds invalid: %s. Valid: %s</error>',
                    implode(',', $invalid),
                    implode(',', \Phpdup\Extraction\BlockExtractor::ALL_KINDS),
                ));
                return null;
            }
            $overrides['allowed_kinds'] = $kinds;
        }

        return $overrides;
    }

    /**
     * Load a --profile preset into its own documented intermediate tier.
     *
     * Modifies $profileOverrides in place: every value the profile carries
     * is deposited AS IS (no CLI-dict gap-fill gate). ConfigLoader::load()
     * resolves the tier — defaults < profile < config file < CLI flags —
     * so higher sources simply outrank these keys now, and the file tier's
     * wins are reported on the load-note channel rather than taken
     * silently.
     *
     * once-S27 (php-dup-finder-once-031): before this step the method
     * filled unset keys of the CLI $overrides dict, which placed profile
     * values in the TOP tier — so `--profile` beat an explicit `--config`
     * key, the exact inversion the finding's PD-CFG-01 live proof caught
     * (config min_block_size=2 vs profile 8 → 8 won). The tier lives on
     * its own parameter now.
     *
     * shell-S25 (php-dup-finder-shell-012): failures are FATAL. The old
     * posture printed an error line and returned null — indistinguishable
     * from an absent flag — so `--profile=bogus` ran with default settings
     * and exited 0. An unknown name now throws with the same message the
     * old writeln emitted (byte-identical user-facing line via the caller's
     * `phpdup: ` prefix), and ProfileRegistry::load()'s RuntimeException
     * for a missing/unreadable/invalid profile file propagates untouched.
     * execute() maps both onto the conventional exit 2.
     *
     * @param list<string> $paths
     * @param array<string, mixed> $profileOverrides out: the profile tier
     *        (override-dict shaped — Command::admitProfileDocument()'s carry
     *        roster is the table of record; since once-S54 every key the
     *        door does NOT carry refuses or warns, never drops in silence)
     * @return list<string>|null $profileExclude null only when the flag is absent
     * @throws \RuntimeException when the profile name is unknown, its file
     *         cannot be loaded, or its document carries a typo'd key
     *         (once-S54 — the config refusal voice)
     */
    private function resolveProfile(InputInterface $input, OutputInterface $output, array $paths, array &$profileOverrides): ?array
    {
        $profileOpt = $input->getOption('profile');
        if ($profileOpt === null) {
            return null;
        }

        $registry = ProfileRegistry::bundled();
        $profileName = (string)$profileOpt;

        if ($profileName === 'auto') {
            $profileName = (new ProjectProfileDetector())->detect($paths);
            $output->writeln("<info>phpdup</info> profile auto-detect: " . Markup::escape($profileName));
        } elseif (!in_array($profileName, $registry->listAvailable(), true)) {
            throw new \RuntimeException(sprintf(
                '--profile must be one of %s|auto',
                implode('|', $registry->listAvailable()),
            ));
        }

        // Unknown / unreadable / invalid profile JSON throws RuntimeException
        // straight through — the exit-2 door in execute() renders it.
        $profileData = $registry->load($profileName);

        // Fill the intermediate tier directly with every profile value the
        // door carries, as is. once-S54 (fixes php-dup-finder-once-123 /
        // once-169): the raw document is admitted IN the config grammar
        // first. A typo'd key (neither profile-carried nor a KNOWN_KEYS
        // member) throws the loader's own "Unknown config key" refusal out
        // of this door — shell-S25 made profile admission fatal, so it
        // surfaces as the conventional exit 2. A legitimate config key with
        // no profile leg (the once-S41 inert-producer class) earns one
        // `phpdup: warning:` line per dropped key, naming key and profile
        // file on the existing render voice: loud, never silent.
        // No gate against the CLI dict either way: precedence (CLI > config
        // file > profile > defaults) is resolved once, centrally, in
        // ConfigLoader::load() — the old `if (!array_key_exists($k,
        // $overrides))` gap-fill that dumped these into the CLI tier is the
        // once-031 defect itself and is gone.
        $venue = sprintf("profile '%s' (%s)", $profileName, $registry->pathFor($profileName));
        [$profileOverrides, $dropWarnings] = self::admitProfileDocument($profileData, $venue);
        foreach ($dropWarnings as $warning) {
            $output->writeln('<comment>phpdup: warning: ' . Markup::escape($warning) . '</comment>');
        }

        // 'exclude' is handled separately (it goes through ConfigLoader's
        // profileExclude param and APPENDS to the stock defaults).
        // once-S54 fix1 (r1 M1): the silent array_filter(is_string) HERE IS
        // DELETED — the door above now screens 'exclude' through the file
        // door's own assertListOfStrings leg, so every element reaching this
        // line is a proven non-empty string and the filter had no live
        // input left (a double-guard that silently filters must not remain
        // next to a door that refuses). The is_array() that survives is a
        // static-analyser type-narrow on the decoded payload, never a
        // behaviour gate: the door has already refused every shape this
        // line could otherwise see.
        $profileExclude = isset($profileData['exclude']) && is_array($profileData['exclude'])
            ? array_values($profileData['exclude'])
            : null;

        return $profileExclude;
    }

    /**
     * Run auto-tune and merge suggestions into $overrides.
     *
     * shell-S25 (php-dup-finder-shell-043): the probe samples the tree the
     * run will actually scan. The old posture probed with stock defaults
     * only — on a laravel-shaped corpus the profile's vendor/storage/node_
     * modules trees counted into the band, a "medium" corpus read as
     * "large", and exact_only silently disabled tier scoring. Per-directory
     * overrides still merge later inside ConfigLoader; the profile is the
     * dominant pre-pipeline exclusion term and is now folded in.
     *
     * once-S26 (php-dup-finder-once-030): the same honesty extends to the
     * root --config file. The probe now mirrors ConfigLoader::load()'s path
     * and exclude resolution (config "paths"/"exclude" applied,
     * "exclude_reset" honored), and the tuner receives the merged EFFECTIVE
     * knob values plus the explicitly-set (locked) keys: tuned suggestions
     * only fill gaps — a knob set on the CLI, via --profile, or in the
     * config file is never overwritten (COPY-05: tuned values used to enter
     * the TOP override layer and outrank --config), and the printed
     * rationale claims only what the merge actually applies (PD-CFG-11's
     * blind census, PD-CFG-12's "8→8" no-op narration).
     *
     * The config file is re-read here under a bounded, FORGIVING pre-read:
     * any failure answers an empty payload, so admission behavior is
     * untouched — the authoritative ConfigLoader::load() below still
     * surfaces the real error through the exit-2 door with its own message.
     *
     * @param list<string> $paths
     * @param array<string, mixed> $overrides
     * @param list<string>|null $profileExclude excludes resolved from --profile (null = absent)
     * @param array<string, mixed> $profileOverrides once-S27 (php-dup-finder-once-031):
     *        the profile's own tier — a knob it names is the user's (the
     *        tuner may never move it), but its precedence position is the
     *        documented one: BELOW the root config file, above defaults.
     *        The 5-arg shape stays valid for the reflection-pinned legs.
     * @return bool $autoTuneExactOnly
     */
    private function resolveAutoTune(InputInterface $input, OutputInterface $output, array $paths, array &$overrides, ?array $profileExclude, array $profileOverrides = []): bool
    {
        if (!$input->getOption('auto-tune')) {
            return false;
        }

        $configData = $this->readConfigForTuner($input->getOption('config'));

        // Mirror of ConfigLoader::load()'s path resolution (keep in step
        // with that formula): a config "paths" key replaces the CLI
        // argument for the real scan, so the probe must count it too.
        $tunePaths = $paths;
        if (isset($configData['paths']) && is_array($configData['paths'])) {
            $fromConfig = array_values(array_filter(
                $configData['paths'],
                static fn($p): bool => is_string($p) && $p !== '',
            ));
            if ($fromConfig !== []) {
                $tunePaths = $fromConfig;
            }
        }

        // Mirror of ConfigLoader::load()'s exclude stack (item-5.2 append
        // semantics, exclude_reset opt-out): the scan will apply exactly
        // this list, so the band census must see the config's own excludes,
        // not just defaults + profile (once-S26; PD-CFG-11).
        $base = Config::defaults($tunePaths);
        $configLayer = isset($configData['exclude']) && is_array($configData['exclude'])
            ? array_values(array_filter($configData['exclude'], static fn($e): bool => is_string($e) && $e !== ''))
            : [];
        $dictLayer = isset($overrides['exclude']) && is_array($overrides['exclude'])
            ? array_values(array_filter($overrides['exclude'], static fn($e): bool => is_string($e) && $e !== ''))
            : [];
        $excludeReset = (bool)($configData['exclude_reset'] ?? false) || (bool)($overrides['exclude_reset'] ?? false);
        $probeExclude = array_values(array_unique($excludeReset
            ? array_merge($configLayer, $dictLayer)
            : array_merge($base->exclude, $profileExclude ?? [], $configLayer, $dictLayer)));

        // once-S26: a knob is the user's when ANY explicit source names it.
        // once-S27 (php-dup-finder-once-031) separates the tiers: the CLI
        // flag and the root config file still sit where they were, but the
        // profile is now its OWN array (it no longer rides $overrides), so
        // it must be consulted explicitly here. Precedence for the EFFECTIVE
        // value a locked knob reports is CLI > config file > profile — so a
        // knob named by both the profile and the config file is the config
        // file's, and the tuner says so truthfully. A knob no explicit
        // source names is the stock default and the tuner may move it (and
        // must say so only when it really moves something).
        $locked    = [];
        $effective = [];
        foreach (['min_block_size', 'min_cluster_impact', 'max_df'] as $key) {
            if (array_key_exists($key, $overrides)) {
                $locked[]        = $key;
                $effective[$key] = $overrides[$key];
            } elseif (array_key_exists($key, $configData)) {
                $locked[]        = $key;
                $effective[$key] = $configData[$key];
            } elseif (array_key_exists($key, $profileOverrides)) {
                $locked[]        = $key;
                $effective[$key] = $profileOverrides[$key];
            } else {
                $effective[$key] = match ($key) {
                    'min_block_size'     => $base->minBlockSize,
                    'min_cluster_impact' => $base->minClusterImpact,
                    default              => $base->maxDocumentFrequency,
                };
            }
        }

        $tuner = new AutoTuner();
        $suggestion = $tuner->tune($tunePaths, $probeExclude, $effective, $locked);
        $output->writeln(sprintf(
            '<info>phpdup</info> auto-tune: %s',
            $suggestion->rationale,
        ));

        $autoTuneExactOnly = false;
        foreach ($suggestion->overrides as $k => $v) {
            if ($k === 'exact_only') {
                // Disclosure stays "forced on for very large trees": --exact-only
                // is a VALUE_NONE stance, not an override-dict knob, so the OR in
                // parseRuntimeOptions can only make near-dup work stricter.
                $autoTuneExactOnly = (bool)$v;
                continue;
            }
            // Belt over braces: the tuner already filtered $locked out of
            // $suggestion; this keeps the never-overwrite contract true for
            // any caller that hands tune() no context. once-S27: a tuned
            // value enters $overrides — the CLI tier, which outranks the
            // config file AND the profile — so the guard must see all of
            // them, not just the CLI dict the profile used to hide inside.
            if (!array_key_exists($k, $overrides)
                && !array_key_exists($k, $configData)
                && !array_key_exists($k, $profileOverrides)
            ) {
                $overrides[$k] = $v;
            }
        }

        return $autoTuneExactOnly;
    }

    /**
     * Bounded, forgiving pre-read of the root --config payload for the
     * auto-tune probe (once-S26). Mirrors ConfigLoader::decodeConfigFile()'s
     * read discipline (size cap, decode depth) but answers [] on EVERY
     * failure mode — this observer must not change admission behavior: the
     * authoritative load() still reports the real reason with its own
     * message through the exit-2 door.
     *
     * @return array<array-key,mixed>
     */
    private function readConfigForTuner(mixed $configFile): array
    {
        if (!is_string($configFile) || $configFile === '') {
            return [];
        }
        // once-S189 C1: resolve the stat+open against the real cwd in
        // lockstep with ConfigLoader::load() (the mirror promise of this
        // venue); a bare-relative miss under phar must not read as "no
        // config file" to the tuner either.
        $configReadPath = \Phpdup\Util\UserPath::toAbsolute($configFile);
        if (!is_file($configReadPath)) {
            return [];
        }
        $handle = @fopen($configReadPath, 'rb');
        if ($handle === false) {
            return [];
        }
        $bytes = @stream_get_contents($handle, self::TUNER_CONFIG_READ_CAP + 1);
        fclose($handle);
        if ($bytes === false || strlen($bytes) > self::TUNER_CONFIG_READ_CAP) {
            return [];
        }
        try {
            $decoded = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param bool|null $applyMode  shell-S27 (php-dup-finder-shell-053): the
     *         effective apply mode folded by the loaded Config — flag OR
     *         root-config-file, the CLI flag winning the disagreement.
     *         execute() always passes it; the null default keeps the legacy
     *         pre-S27 reflection callers (CliDefaultShadowingTest's door
     *         pins) reading the raw flag alone. No production path sees it.
     * @param string|null $configuredApplyDir once-S199: the resolved apply
     *         root from the Config (flag-or-file, same one-truth doctrine as
     *         $applyMode — execute() always passes it; null from the legacy
     *         reflection pins makes the raw --apply-dir flag the only truth
     *         for those calls).
     * @return array{useCache: bool, exactOnly: bool, showStats: bool, limit: int, cliVerbosity: string, maxMemoryMb: int, stopAfter: Stage|null, watchMode: bool, tuiMode: bool, themeName: string, reportArgs: array<string, mixed>}|null
     *         null = invalid option value (the specific `phpdup:` error line
     *         has been emitted; the caller answers with exit 2, shell-S24)
     */
    private function parseRuntimeOptions(InputInterface $input, OutputInterface $output, bool $autoTuneExactOnly, ?bool $applyMode = null, ?string $configuredApplyDir = null): ?array
    {
        // --no-cache silences the per-file disk caches for this run, READS AND
        // WRITES alike: the per-file IndexStore is not built (PreprocessStage
        // skips reuse), the worker's on-disk AST parser cache is disabled
        // (engine-S26 / engine-019 — astDiskCache=false gives the worker an
        // empty cache dir, so no blobs are parsed from or written to disk),
        // and RefactorStage does not reload cached ASTs. The cluster cache
        // (clusters.* under cache_dir) is governed by --no-incremental, not
        // by this flag. See docs/CLI.md.
        $useCache  = !$input->getOption('no-cache');
        $exactOnly = (bool)$input->getOption('exact-only') || $autoTuneExactOnly;
        $showStats = (bool)$input->getOption('stats');
        $cliVerbosity = match (true) {
            (bool)$input->getOption('summary-only') => \Phpdup\Reporting\CliReporter::VERBOSITY_SUMMARY_ONLY,
            (bool)$input->getOption('clusters')     => \Phpdup\Reporting\CliReporter::VERBOSITY_CLUSTERS,
            default                                 => \Phpdup\Reporting\CliReporter::VERBOSITY_FULL,
        };

        // shell-S24 (php-dup-finder-shell-014): the three render-side numeric
        // flags used to be BLIND-CAST — (int)'abc' is 0 and (float)'hot' is
        // 0.0, so garbage silently became the sentinel value (limit 0, no
        // ceiling, min-safety off) and the run exited 0. Out-of-domain
        // --min-safety merely printed and kept going. All three now pass
        // through ConfigLoader's coercion boundary (the same trim policy,
        // int64-overflow guard and key-named rejection the NUMERIC_KEYS
        // family uses); the --limit default is a native int 50, while the
        // string shapes a CLI value arrives in stay accepted for robustness.
        try {
            $limit = ConfigLoader::coerceRuntimeInt('limit', $input->getOption('limit'), 0);
            $maxMemoryMb = $input->getOption('max-memory') !== null
                ? ConfigLoader::coerceRuntimeInt('max_memory', $input->getOption('max-memory'), 0)
                : 0;
            $minSafety = $input->getOption('min-safety') !== null
                ? ConfigLoader::coerceRuntimeFloat('min_safety', $input->getOption('min-safety'), 0.0, 1.0)
                : 0.0;
        } catch (\InvalidArgumentException $e) {
            self::stderrVenue($output)->writeln('<error>phpdup: ' . Markup::escape($e->getMessage()) . '</error>');
            return null;
        }

        $stopAfter = null;
        $stageOpt  = $input->getOption('stage');
        if ($stageOpt !== null) {
            $stopAfter = Stage::tryFrom(strtolower((string)$stageOpt));
            if ($stopAfter === null) {
                $allowed = implode('|', array_map(fn(Stage $s) => $s->value, Stage::ordered()));
                self::stderrVenue($output)->writeln("<error>phpdup: --stage must be one of {$allowed}</error>");
                // shell-S24: was print-and-run-the-world; the pipeline never
                // starts on a bad stage.
                return null;
            }
        }

        $watchMode = (bool)$input->getOption('watch');
        $tuiMode   = $this->shouldRunTui($input, $output);
        $themeName = (string)$input->getOption('theme');
        // shell-S24: theme admission is UNCONDITIONAL now — a typo'd theme
        // must exit 2 whether or not this invocation also passes --tui, so
        // the flag can never lie silently and only bite when --tui is added
        // later (once-S22 relies on this door closing before render).
        if (!in_array(strtolower($themeName), TuiRunner::knownThemes(), true)) {
            self::stderrVenue($output)->writeln(sprintf(
                '<error>phpdup: --theme must be one of %s</error>',
                implode('|', TuiRunner::knownThemes()),
            ));
            return null;
        }

        // once-S22 (php-dup-finder-once-025): --tui on a non-terminal output
        // is a usage refusal, not a silent fallback. sugar-core's Program
        // paints the alt screen, hides the cursor and takes raw mode on the
        // PROCESS streams (TuiRunner passes input/output nulls — STDIN/
        // STDOUT are its defaults), so `phpdup --tui src | cat` used to
        // inject escape garbage into the pipe and never exit (U-04 live).
        // docs/CLI.md has always promised "Requires a real TTY" — this door
        // makes the promise true. It rides the shell-S24 admission doctrine
        // exactly (emitted `phpdup:` line + null => exit 2, before the
        // pipeline is ever built), and it deliberately sits AFTER theme
        // admission so a config typo — the deterministic failure that does
        // not depend on where stdout points — is reported first. An invalid
        // --theme can therefore never reach render on any stream shape:
        // piped, the run dies on theme; on a PTY, it dies on theme before
        // dispatch; only an admitted theme may boot the Program.
        // `--plain --tui` keeps the pre-existing plain posture untouched:
        // shouldRunTui() answers false, so there is nothing to refuse.
        if ($tuiMode && !self::stdoutIsTerminal()) {
            self::stderrVenue($output)->writeln('<error>phpdup: --tui needs an interactive terminal; this output is not a TTY.</error>');
            self::stderrVenue($output)->writeln('<comment>phpdup: run without --tui for the default CLI report (or pass --plain to force it).</comment>');
            return null;
        }

        $pagerMode = (string)($input->getOption('pager') ?? Pager::MODE_NEVER);
        if (!in_array($pagerMode, Pager::MODES, true)) {
            self::stderrVenue($output)->writeln('<error>phpdup: --pager must be one of ' . implode('|', Pager::MODES) . '</error>');
            return null; // shell-S24: was print-and-continue
        }

        // shell-S28 (php-dup-finder-shell-039): --dry-run used to be registered,
        // documented in the grouped help, and NEVER READ — applyDryRun below
        // was hardcoded true (F1a's safe-direction stand-in for the F1b
        // feature). The apply plumbing one layer below always honored a
        // dryRun arg (RefactorPatchReporter::writeTo(apply: true, dryRun:
        // ...)); this leg wires the option to that arg. The value arrives
        // native bool from a bare flag or the Option default (true), or as
        // the literal string an explicit --dry-run=<value> attached. Only the
        // boolean shapes the flag's own help lists are admitted; a bogus
        // value is a usage refusal (null => exit 2), the shell-S24 door.
        $dryRunRaw = $input->getOption('dry-run');
        if ($dryRunRaw === null) {
            $dryRun = true; // option absent — F1a preview posture is the default
        } elseif ($dryRunRaw === true) {
            $dryRun = true; // bare --dry-run (VALUE_OPTIONAL with no attached value)
        } elseif (is_bool($dryRunRaw)) {
            $dryRun = $dryRunRaw;
        } elseif (is_string($dryRunRaw)) {
            $dryRunFlag = strtolower(trim($dryRunRaw));
            if (in_array($dryRunFlag, self::BOOL_FLAG_TRUE_SPELLINGS, true)) {
                $dryRun = true;
            } elseif (in_array($dryRunFlag, self::BOOL_FLAG_FALSE_SPELLINGS, true)) {
                $dryRun = false;
            } else {
                self::stderrVenue($output)->writeln('<error>phpdup: --dry-run must be one of ' . self::boolFlagRoster() . '</error>');
                return null; // shell-S24 posture: refuse the run at admission
            }
        } else {
            self::stderrVenue($output)->writeln('<error>phpdup: --dry-run must be one of ' . self::boolFlagRoster() . '</error>');
            return null;
        }

        // once-S199 (php-dup-finder-once-227): the apply root stops being
        // CWD-fixed. Resolution order mirrors the apply POSTURE exactly:
        // execute() passes the Config-folded value ($configuredApplyDir —
        // flag-or-file already arbitrated by withOverrides, shell-S27 one-
        // truth doctrine); the raw option is the pre-S199 reflection-
        // caller fallback. When NEITHER names a directory the historical
        // literal 'refactored' is emitted — byte-identically to every
        // frozen CliDefaultShadowingTest pin (opt-in-only: the GONE
        // invariant for unnamed runs is that this line's OUTPUT for no
        // --apply-dir is exactly what it was before the flag existed).
        // An empty-string option value falls through to the literal (a
        // crafted '' never reaches the absolutize seam as a root; the file
        // lane's '' refuses at the nes door, the CLI-dict lane's at Config).
        $applyDirNamed = $configuredApplyDir
            ?? (is_string($input->getOption('apply-dir')) && $input->getOption('apply-dir') !== ''
                ? $input->getOption('apply-dir')
                : null);
        $reportArgs = [
            'limit'          => $limit,
            'showStats'      => $showStats,
            'sarifFile'      => $input->getOption('sarif'),
            'gitlabSastFile' => $input->getOption('gitlab-sast'),
            'diffDir'        => $input->getOption('diff'),
            'evidencePacksDir' => $input->getOption('evidence-packs'),
            'auditMdFile' => $input->getOption('audit-md'),
            'patchFile'      => $input->getOption('patch'),
            // shell-S27 (php-dup-finder-shell-053): apply mode rides the
            // Config-folded flag OR file value (execute() always passes
            // $applyMode; the ?? keeps pre-S27 reflection callers honest).
            // once-S199: the ROOT beside the posture — $applyDirNamed when
            // an operator named one, else the frozen './refactored' literal.
            'applyDir'       => ($applyMode ?? (bool)$input->getOption('apply')) ? ($applyDirNamed ?? 'refactored') : null,
            // shell-S28 (php-dup-finder-shell-039): the F1a hardcode was the
            // defect — --dry-run was registered but never read. The value now
            // flows from the option through the boolean door above; the
            // default (bare/absent) stays the F1a preview posture, and
            // --dry-run=false opens the F1b real-apply branch that already
            // ships one layer below (RefactorPatchReporter::writeTo apply).
            'applyDryRun'    => $dryRun,
            'checkstyleFile' => $input->getOption('checkstyle'),
            'csvFile'        => $input->getOption('csv'),
            'prometheusFile' => $input->getOption('prometheus'),
            'timeseriesFile' => $input->getOption('timeseries'),
            'graphvizFile'   => $input->getOption('graphviz'),
            'plantumlFile'   => $input->getOption('plantuml'),
            'refactorPatchDir' => $input->getOption('refactor-patch'),
            'refactorTestsDir' => $input->getOption('refactor-tests'),
            'cliVerbosity'   => $cliVerbosity,
            'minSafety'      => $minSafety,
            'pagerMode'      => $pagerMode,
        ];

        return [
            'useCache' => $useCache,
            'exactOnly' => $exactOnly,
            'showStats' => $showStats,
            'limit' => $limit,
            'cliVerbosity' => $cliVerbosity,
            'maxMemoryMb' => $maxMemoryMb,
            'stopAfter' => $stopAfter,
            'watchMode' => $watchMode,
            'tuiMode' => $tuiMode,
            'themeName' => $themeName,
            'reportArgs' => $reportArgs,
        ];
    }

    /**
     * Build the pipeline factory closure.
     *
     * @param array{useCache: bool, exactOnly: bool, showStats: bool, maxMemoryMb: int, stopAfter: Stage|null, reportArgs: array<string, mixed>, pluginExclusionNotes: list<string>} $opts
     * @return \Closure(?ProgressListener): Pipeline
     */
    private function buildPipelineFactory(array $opts): \Closure
    {
        return static function (?ProgressListener $listener) use ($opts): Pipeline {
            return new Pipeline(
                stages: [
                    new ScanningStage($listener),
                    new PreprocessStage($opts['useCache'], $opts['showStats'], $listener, $opts['maxMemoryMb'], $opts['pluginExclusionNotes']),
                    new ClusterStage($opts['exactOnly'], $opts['maxMemoryMb'], $listener),
                    new RefactorStage($opts['useCache'], $listener),
                    new ReportStage(
                        limit:          $opts['reportArgs']['limit'],
                        showStats:      $opts['reportArgs']['showStats'],
                        sarifFile:      $opts['reportArgs']['sarifFile'],
                        gitlabSastFile: $opts['reportArgs']['gitlabSastFile'],
                        diffDir:        $opts['reportArgs']['diffDir'],
                        patchFile:      $opts['reportArgs']['patchFile'],
                        applyDir:       $opts['reportArgs']['applyDir'],
                        applyDryRun:    $opts['reportArgs']['applyDryRun'],
                        checkstyleFile: $opts['reportArgs']['checkstyleFile'],
                        csvFile:        $opts['reportArgs']['csvFile'],
                        prometheusFile: $opts['reportArgs']['prometheusFile'],
                        timeseriesFile: $opts['reportArgs']['timeseriesFile'],
                        cliVerbosity:   $opts['reportArgs']['cliVerbosity'],
                        minSafety:      $opts['reportArgs']['minSafety'],
                        graphvizFile:   $opts['reportArgs']['graphvizFile'],
                        plantumlFile:   $opts['reportArgs']['plantumlFile'],
                        pagerMode:      $opts['reportArgs']['pagerMode'],
                        refactorPatchDir: $opts['reportArgs']['refactorPatchDir'],
                        refactorTestsDir: $opts['reportArgs']['refactorTestsDir'],
                        evidencePacksDir: $opts['reportArgs']['evidencePacksDir'],
                        auditMdFile:      $opts['reportArgs']['auditMdFile'],
                        listener:         $listener,
                    ),
                ],
                stopAfter: $opts['stopAfter'],
                listener:  $listener,
            );
        };
    }

    /**
     * @param array{useCache: bool, exactOnly: bool, showStats: bool, limit: int, cliVerbosity: string, maxMemoryMb: int, stopAfter: Stage|null, watchMode: bool, tuiMode: bool, themeName: string, reportArgs: array<string, mixed>} $opts
     * @param list<string>|null $diffCohort once-S34: the authoritative --diff-base
     *                                      cohort resolved at admission (realpaths),
     *                                      pre-set on every PipelineState this
     *                                      driver creates; null without --diff-base
     * @param list<string>      $perDirConfigNotes sh-06: the loader's
     *                                      per-directory-layer disclosure
     *                                      notes, forwarded to the headless
     *                                      CLI arm's runAnalysis() seeding
     *                                      (tui/watch lanes stay stderr-only)
     */
    private function dispatch(
        InputInterface $input,
        OutputInterface $output,
        Config $config,
        \Closure $buildPipeline,
        array $opts,
        ?array $diffCohort = null,
        array $perDirConfigNotes = [],
    ): int {
        $tuiRunner = new TuiRunner();

        if ($opts['tuiMode']) {
            // once-S06 (php-dup-finder-once-006): the pipeline's console
            // sink must not be $output here. sugar-core enters the alt
            // screen and drives raw mode through THIS terminal, while the
            // stages write progress, --stats lines and the full CLI report
            // body straight into the OutputInterface handed to iter() —
            // those bytes used to land inside the running dashboard
            // (garbage printout + staircasing never repaired; TUI-01/U-02
            // reproduced live in an 80x24 tmux). The dashboard observes the
            // run through the ProgressListener/model state, never through
            // the console, so the stages get a discard sink; the file
            // reporters still write their artifacts (they never touch
            // $output) and the pager is pinned to MODE_NEVER for this mode
            // at the factory (see the once-S06 block in execute()).
            $modelRef = null;
            $pipelineOutput = new NullOutput();
            $iteratorFactory = static function () use (&$modelRef, $buildPipeline, $config, $pipelineOutput, $diffCohort): array {
                $state = new PipelineState($config);
                if ($diffCohort !== null) {
                    $state->diffBaseFiles = $diffCohort;
                }
                /** @var ProgressListener|null $listener */
                $listener = $modelRef;
                $gen = $buildPipeline($listener)->iter($state, $pipelineOutput);
                return [$gen, $state];
            };
            $modelRef = $tuiRunner->buildLiveModel($opts['themeName'], $iteratorFactory);

            if ($opts['watchMode']) {
                return $this->runWatchTui($modelRef, $tuiRunner, $config, $output);
            }
            return $tuiRunner->runWithModel($modelRef);
        }

        if ($opts['watchMode']) {
            // shell-S47 (SEC-RT-05): watch rides the SAME door as analyze —
            // admitAnalysis() armed CacheTrustGate::refuseInRootCacheReads()
            // before dispatch and nothing between here re-writes the flag
            // (watch never chdirs and reuses $config's cacheDir/paths), so
            // every rebuild tick of a long watch runs with the admission-time
            // arm. Pin: tests/Unit/Server/CacheTrustGateTest source-order leg.
            // sh-15 (php-dup-finder-shell-015): resolve the root BEFORE any
            // construction — an unavailable cwd (getcwd() false on a deleted
            // working directory) now refuses with the named fix and exits 2
            // (the usage-refusal family of this door), never as the old
            // `?? getcwd()` leg feeding false into a string parameter.
            $scanRoot = $this->watchScanRoot($config);
            if ($scanRoot === null) {
                self::stderrVenue($output)->writeln(self::WATCH_ROOT_REFUSAL);
                return 2;
            }
            $pipeline = $buildPipeline(null);
            $rebuild  = static function () use ($config, $diffCohort): PipelineState {
                $state = new PipelineState($config);
                if ($diffCohort !== null) {
                    $state->diffBaseFiles = $diffCohort;
                }
                return $state;
            };
            // E-04 (once-013): this lane's watcher notices (inotify
            // missing, poll fallback, backend census) used to ride a
            // NullLogger — a plain-CLI watch silently ran on the polling
            // backend forever. The ConsoleLogger now rides the agreed
            // stderr venue (the same ConsoleOutputInterface door the
            // ReportStage census line and the Pager degrade notes use),
            // so stdout keeps carrying only the analysis render. The map
            // pins INFO/NOTICE at VERBOSITY_NORMAL: FileWatcher's
            // fallback notices ARE info-level lines, and the default
            // ConsoleLogger map would hide them behind -vv — invisible
            // again, which is the exact defect this step removes. DEBUG
            // stays gated at -d.
            $stderr = self::stderrVenue($output);
            $logger = new ConsoleLogger($stderr, [
                \Psr\Log\LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
                \Psr\Log\LogLevel::INFO   => OutputInterface::VERBOSITY_NORMAL,
            ]);
            return (new WatchRunner($pipeline, $rebuild, $output, $logger, $scanRoot))->run();
        }

        // sh-06: only the headless CLI arm seeds the per-directory layer
        // notes into the scan channel. The TUI observes the run through its
        // model (renderScanNotes has no home on the dashboard), and watch
        // rebuilds create fresh states per tick; both still get the loader's
        // warnOnSkip `phpdup: warning:` echo on stderr at admission time,
        // which is the disclosure surface for those lanes.
        return $this->runAnalysis($config, $buildPipeline, $diffCohort, $output, $perDirConfigNotes)['exit'];
    }

    /**
     * Audit-reuse extraction (behavior-preserving, 1:1 from dispatch()'s
     * default arm): drive the cooperative pipeline headless to its
     * settled exit code and hand back the terminal PipelineState — the
     * shape `phpdup audit` needs to reach the report behind the same
     * 0/1/2/3/4/130 contract. dispatch() itself keeps only the tui/watch
     * branches plus this call.
     *
     * @param list<string>|null $diffCohort once-S34: the authoritative --diff-base
     *                                      cohort resolved at admission (realpaths),
     *                                      pre-set on every PipelineState this
     *                                      driver creates; null without --diff-base
     * @param list<string>      $perDirConfigNotes sh-06: the loader's
     *                                      per-directory-layer disclosure notes
     *                                      (accepted layers, or the
     *                                      --no-per-dir-configs opt-out line),
     *                                      seeded into the scan-notes channel at
     *                                      the first Preprocessing frame; empty
     *                                      for every legacy caller (audit lane
     *                                      keeps the stderr-only posture)
     *
     * @return array{exit: int, state: PipelineState}
     */
    protected function runAnalysis(Config $config, \Closure $buildPipeline, ?array $diffCohort, OutputInterface $output, array $perDirConfigNotes = []): array
    {
        $state    = new PipelineState($config);
        if ($diffCohort !== null) {
            // once-S34: the admission-resolved cohort rides the state from
            // the start; ScanningStage cannot overwrite it (the pipeline
            // config's diff_base was explicitly nulled at admission).
            $state->diffBaseFiles = $diffCohort;
        }
        // once-S75 (php-dup-finder-once-090): the scope hands back its own
        // restorer — disposition AND async mode return to as-found in the
        // finally below, and a second SIGINT now exits 130 immediately
        // (reaping children) instead of the old third-press dance.
        // once-S67 (php-dup-finder-once-137): an --apply run arms the
        // apply-scope posture instead — press 2 RECORDS the flag (the
        // window's boundary checks roll back), press 3+ keeps the hard
        // exit above. Non-apply runs pass false and are byte-unchanged.
        // E-17 (php-dup-finder-once-073): SIGTERM now rides the SAME
        // press-counting closure here as on the watch lanes (once-S13's
        // armTermination posture) — a kill -TERM mid-analyze unwinds
        // cooperatively (press 1 cancels, the polling stages stop, the
        // partial report renders) and reaps on press 2, instead of
        // raw-dying the parent behind live pool children. The press-1
        // cancel/press-2 reap machinery was already signal-agnostic;
        // this only widens which signal reaches it.
        $restoreSignals = SignalHandler::install($state, armTermination: true, applyScope: $config->apply);
        $pipeline = $buildPipeline(null);
        // shell-S23 (php-dup-finder-shell-040): drive the cooperative
        // generator here instead of Pipeline::run() so a ScanningStage that
        // fails its --diff-base probe aborts the run at the stage boundary
        // — downstream stages never start, so nothing is extracted before
        // the exit-2 render below (was: full run, then the message). The
        // DebugLogger wiring mirrors Pipeline::run() 1:1.
        $state->setDebugLogger(new DebugLogger($config->debugLog));
        $gen = $pipeline->iter($state, $output);
        // once-S198 (php-dup-finder-once-225, UXD-10): the replay
        // provenance must read BEFORE the results it qualifies — the
        // after-pump render (once-S37's shape) printed it under the
        // finished body, so the reader scanned replayed member line
        // ranges before learning they came from the saving run's bytes.
        // Pipeline yields the stage at every pause point, so Reporting's
        // PRE-stage frame is the exact seam: ClusterStage has already
        // settled $state->clustersReplayed, while ReportStage has not
        // written one byte of the body yet. The !isCancelled() guard
        // keeps once-S37's aborted-run clause (a cancelled run's partial
        // body never gets the claim); $replayClaimed suppresses the
        // duplicate the stage-finish frame would re-hand and lets the
        // after-pump arm below fire ONLY for --stage runs that stop
        // before Reporting (no body is rendered there, so the claim
        // still lands where once-S37 placed it).
        // shell-S48 (OUT[apply-replayed-ranges]): when the apply posture is
        // armed, the same provenance is no longer a warning — it is the
        // refusal ground. The replayed member line ranges are the SAVING
        // run's bytes; anchoring member rewrites at them could land edits at
        // the wrong lines of the current files (the warning-then-write story
        // the plan's PDR repro walked into). Refuse HERE, at the exact seam
        // once-S198 chose: ClusterStage has settled the provenance, the
        // Reporting stage — and with it every sink, the apply writer among
        // them — has not started. Zero bytes: the throw rides the typed-halt
        // arm below (the S12 loud `phpdup:` voice, exit 1), never the boxed
        // dump. Report posture is untouched: un-armed runs still claim with
        // the warning line and render.
        $replayClaimed = false;
        $perDirNotesSeeded = false;
        try {
            foreach ($gen as $yielded) {
                if (!$perDirNotesSeeded
                    && $perDirConfigNotes !== []
                    && $yielded === Stage::Preprocessing
                ) {
                    // sh-06 (php-dup-finder-shell-006): seed the loader's
                    // per-directory-layer disclosure notes onto the shared
                    // scan-notes channel. The FIRST Preprocessing frame is
                    // the seam: ScanningStage has already drained its own
                    // skip notes and computed the 'path(s) skipped' census
                    // (so the census never mis-attributes these config
                    // disclosures), while ReportStage has not yet built the
                    // summary payload — the notes ride summary.scan_notes[]
                    // and the E-12 all-skipped door sees them, which is
                    // precisely what turns the planted-silencer run from a
                    // naked '0 files / exit 0' into a named refusal.
                    // Dedupe per note (ReportStage's channel idiom) because
                    // an in-stage yield can hand the same frame again.
                    foreach ($perDirConfigNotes as $note) {
                        if (!in_array($note, $state->scanNotes, true)) {
                            $state->scanNotes[] = $note;
                        }
                    }
                    $perDirNotesSeeded = true;
                }
                if (!$replayClaimed
                    && $yielded === Stage::Reporting
                    && $state->clustersReplayed
                    && !$state->isCancelled()
                ) {
                    if ($config->apply) {
                        throw ReplayedRangesApplyRefusal::forReplay();
                    }
                    $output->writeln(self::REPLAY_PROVENANCE_LINE);
                    $replayClaimed = true;
                }
                if ($state->scanError !== null) {
                    // Abandon the pump: the suspended generator is dropped
                    // with the local, its stages-after-scanning never run.
                    break;
                }
            }
        } catch (CandidateBudgetException | ScriptKindApplyRefusal | WindowApplyRefusal | FragmentApplyRefusal | ClassKindApplyRefusal | HtmlFragmentApplyRefusal | TextKindApplyRefusal | ReplayedRangesApplyRefusal | ReportWriteException $e) {
            // ft-n2: the budget halt is a runtime stop, not an invalid
            // invocation — its message already names every remedy. Render
            // it as the clean `phpdup:` error line (the same posture the
            // config boundary uses at load time) instead of letting it
            // reach Symfony's throwable renderer with its usage-dump
            // footer. Exit 1 = runtime-halt per the docs contract
            // (0 = ok incl findings, 2 = invalid invocation, 3 = gate trip).
            // The script-kind apply refusal rides the SAME
            // posture — a typed runtime refusal, not a crash, not exit 2.
            // shell-S34: its forBlock message embeds the offending file's
            // raw path bytes — escape at the render.
            // once-S04 (output-S54 rider, adopted in this lock): the
            // fail-loud report-write family rides the SAME posture — a
            // ReportWriteException (including one raised by the apply
            // window's WritesReportFile spine) is a loud typed runtime
            // halt, never a Symfony throwable dump, and never a laundered
            // success: it reaches this render, exit 1, no summary claim.
            // shell-S48: the replayed-ranges apply door mints its refusal
            // as a family member precisely to ride this posture — the
            // message is run-scope doctrine prose with no path bytes, but
            // it passes the same escape as every sibling.
            self::stderrVenue($output)->writeln('<error>phpdup: ' . Markup::escape($e->getMessage()) . '</error>');
            return ['exit' => 1, 'state' => $state];
        } finally {
            $restoreSignals();
        }

        if ($state->scanError !== null) {
            // shell-S34 (php-dup-finder-shell-025 leg (b)): the scanError
            // string embeds the probed path and git's raw stderr — the
            // finding's exact Command sink (old :667-669). Escape at the
            // render; the composed string itself (and its substring pins)
            // stays untouched.
            // shell-S10 (php-dup-finder-shell-045): the embedded probed
            // path is raw filesystem bytes — display sweep inside the
            // escape, so an ESC ]0;…BEL-named directory renders as visible
            // text instead of hijacking the terminal title.
            self::stderrVenue($output)->writeln('<error>' . Markup::escape(ControlText::displayable($state->scanError)) . '</error>');
            return ['exit' => 2, 'state' => $state];
        }

        // once-S67 (php-dup-finder-once-137): the flagged apply arm — the
        // safe-context home of the exit 130 the apply posture moved OUT of
        // the handler. The flag is sticky across the whole report stage,
        // so by the time it reaches here every in-flight write window has
        // already unwound through the f56 rollback (per-cluster refusal
        // rows ride the apply-summary Skipped spine); a later-armed scope
        // can never launder this into a success exit. The render rides
        // the loud `phpdup:` error-line venue (the S12 refusal grammar:
        // stderr console text, never report payload — E-15 made the
        // stream literal: the refusal voice rides stderrVenue()).
        if ($config->apply && SignalHandler::consumeApplyInterrupt()) {
            self::stderrVenue($output)->writeln('<error>phpdup: interrupted by user (SIGINT) during apply — every in-flight write was rolled back; already-committed clusters keep their rewrites</error>');
            return ['exit' => 130, 'state' => $state]; // canonical SIGINT exit code, raised outside the handler
        }

        if ($state->isCancelled()) {
            self::stderrVenue($output)->writeln('<comment>phpdup: cancelled by user — partial report rendered</comment>');
            return ['exit' => 130, 'state' => $state]; // canonical SIGINT exit code
        }

        // E-12 (php-dup-finder-once-183): the all-skipped honesty door. A
        // walk that found ZERO files while leaving at least one honest
        // scan note behind — an unreadable or missing path, a symlink
        // containment refusal, an inert exclude pattern — never proved
        // anything about the corpus, and used to exit 0 exactly like a
        // clean scan. It refuses now. The refusal POSTCEDES the report:
        // once-087's half of this fix (ReportStage no longer
        // short-circuits on zero files) means every demanded sink has
        // already landed above carrying the valid empty report and the
        // scan notes — the refusal points the reader at that evidence
        // instead of withholding it. Per the E-15 voice law the named
        // refusal rides the stderr venue with the `phpdup: ` prefix; the
        // per-path detail already went out one `phpdup: warning:` line
        // each during the walk. Placed before the gates and the baseline
        // block deliberately: an empty cluster set can trip neither, and
        // a zero-file first-run --baseline write must not launder the
        // skipped-everything scan into a recorded clean state. The gate
        // stays narrow: zero files with an EMPTY note channel (an empty
        // directory, an exclude-everything posture) is the operator
        // asking to scan nothing — clean scan, exit 0 stands.
        // sh-06 fix round 1 (M1): the channel carries TWO kinds of note and
        // only one of them is skip-EVIDENCE. Scanner skips, inert-exclude
        // lines and accepted-layer announcements ('per-directory config
        // active: …' — the planted-silencer flip, disclosed doctrine) all
        // name something the walk actually declined or what a file inside
        // the tree actually decided. The --no-per-dir-configs opt-out line
        // is an OPERATOR ANNOUNCEMENT of what was switched off — it names
        // no skipped path, and it mints on EVERY flagged live load, zero
        // layers included. Admitting it as evidence turned the sanitizer
        // posture into a false refusal: `analyze <empty> --no-per-dir-configs`
        // exited 2 claiming 'the warnings above name each skipped path'
        // while the only warning was the opt-out itself — contradicting the
        // empty-channel clause above and CLI.md's root-vs-planted line.
        // The door therefore adjudicates on the channel MINUS that one
        // byte-identical announcement (ConfigLoader::PER_DIR_DISCOVERY_
        // DISABLED_NOTE is the sentence's single home, so minter and door
        // cannot drift): flag + zero files + zero skip-notes stays exit 0,
        // and the note still surfaces on the STDERR echo and in
        // summary.scan_notes[] exactly as shipped.
        $refusalEvidence = array_filter(
            $state->scanNotes,
            static fn(string $note): bool => $note !== ConfigLoader::PER_DIR_DISCOVERY_DISABLED_NOTE,
        );
        if ($state->files === [] && $refusalEvidence !== []) {
            self::stderrVenue($output)->writeln(
                '<error>phpdup: scan skipped every file — 0 files analyzed; '
                . 'the warnings above name each skipped path, and the '
                . 'demanded sinks carry the empty report</error>'
            );
            return ['exit' => 2, 'state' => $state];
        }

        // once-S37 (php-dup-finder-once-081): a run that replayed whole
        // clusters from the cluster cache says so — its member line ranges
        // come from the SAVING run's bytes (the PipelineState field
        // docblock's own staleness warning); the JSON summary field rides
        // the schema-1.8 carrier threading (see reviews/exec/once-S37.impl.md).
        // once-S198 (once-225, UXD-10): for a full run the line already
        // printed at the Reporting pre-stage pump frame ABOVE the report
        // body; this arm is the --stage fallback only ($replayClaimed false
        // ⇒ Reporting never started). Its placement keeps once-S37's
        // clauses for every path that reaches it: after the cancel render
        // (an aborted run returned above and never claims) and before the
        // gate blocks (a gate trip still explains its own provenance — and
        // a gate trip after a rendered body was already preceded by the
        // pre-body claim).
        // A THROW IS NOT AN OPTION HERE — this arm lives below the pump's
        // typed-halt catch; the render duplicates that venue's literal
        // posture so both arms speak one voice. Un-armed runs keep the
        // once-S37 claim line untouched.
        if (!$replayClaimed && $state->clustersReplayed) {
            if ($config->apply) {
                self::stderrVenue($output)->writeln('<error>phpdup: ' . Markup::escape(ReplayedRangesApplyRefusal::forReplay()->getMessage()) . '</error>');
                return ['exit' => 1, 'state' => $state];
            }
            $output->writeln(self::REPLAY_PROVENANCE_LINE);
        }

        // CI gate: exit code 3 when thresholds are exceeded.
        // once-S15 (php-dup-finder-once-018): ONE canonical --fail-on-impact
        // semantic — the per-cluster MAXIMUM impact compared with `>=`,
        // identical to the shipped GitHub action's fail-on-impact input and
        // to the formula documented in docs/CLI.md and docs/CI.md. (The CLI
        // used to sum TOTAL impact and compare `>`, so CI and local runs
        // disagreed on the same flag name.) The exit-code contract is
        // untouched: 3 = gate trip. A trip line names WHICH gate fired.
        if ($config->failOnImpact > 0) {
            $maxImpact = 0;
            foreach ($state->clusters as $cluster) {
                if ($cluster->impact > $maxImpact) {
                    $maxImpact = $cluster->impact;
                }
            }
            if ($maxImpact >= $config->failOnImpact) {
                self::stderrVenue($output)->writeln('<error>phpdup: --fail-on-impact gate tripped — max cluster impact ' . $maxImpact . ' >= ' . $config->failOnImpact . '.</error>');
                return ['exit' => 3, 'state' => $state];
            }
        }
        if ($config->maxClusters > 0 && count($state->clusters) > $config->maxClusters) {
            self::stderrVenue($output)->writeln('<error>phpdup: --max-clusters gate tripped — ' . count($state->clusters) . ' clusters > ' . $config->maxClusters . '.</error>');
            return ['exit' => 3, 'state' => $state];
        }

        // Baseline gating: --baseline-out (write) and --baseline (compare / first-run)
        if ($config->baselineOutFile !== null || $config->baselineFile !== null) {
            $baselineStore = new BaselineStore(scanRoots: $config->paths);

            // Build current entries in baseline format
            $currentEntries = [];
            foreach ($state->clusters as $cluster) {
                $memberHashes = [];
                foreach ($cluster->members as $block) {
                    $memberHashes[] = $baselineStore->computeBlockHash($block);
                }
                sort($memberHashes);
                $currentEntries[] = [
                    'id' => $cluster->id,
                    'impact' => $cluster->impact,
                    'member_hashes' => $memberHashes,
                ];
            }

            // The apply half: decisions ride the baseline. The
            // appendix the pipeline just built (ReportStage's
            // BaselineFilter split) supplies directive/config
            // acceptances; a pre-existing file's dispositions are
            // merged so the operator's durable record survives every
            // write. Persisting here — and only here — is the opt-in
            // leg: the FunctionNameRegistry posture, never auto-write.
            $appendixRows = $state->report !== null ? $state->report->baselineAppendix : [];
            $incomingDispositions = [];
            foreach (BaselineFilter::persistableRows($appendixRows) as $row) {
                $incomingDispositions[(string)$row['finding_id']] = BaselineDisposition::fromAppendixRow($row);
            }
            // The prior dispositions only ever feed a WRITE (the
            // --baseline-out refresh or the first-run write, whose file
            // by definition has no prior). A compare-only run therefore
            // never reads the prior here — its corrupt-file fate belongs
            // to the curated door below, preserving base's single loud
            // refusal at exit 2.
            $priorPath = $config->baselineOutFile;
            $priorDispositions = [];
            $priorRefused = false;
            if ($priorPath !== null) {
                try {
                    $priorDispositions = $baselineStore->readDispositions($priorPath);
                } catch (BaselineStaleDoorException $e) {
                    // M-1 (E4 r1): the write legs overwrite by contract, so
                    // a corrupt PRIOR file must not close its own escape
                    // hatch — warn loudly, carry this run's decisions, and
                    // heal the file. Record-level garbage (code 0) still
                    // refuses to be laundered by a blind overwrite. sh-19
                    // (php-dup-finder-shell-019): the door is now caught by
                    // TYPE — an unrelated code-2 RuntimeException passes
                    // straight through this arm and dies loudly instead of
                    // being mistaken for the door by getCode() === 2.
                    $output->writeln('<comment>phpdup: warning: ' . Markup::escape($e->getMessage())
                        . ' — writing a fresh baseline to ' . $priorPath . '</comment>');
                    $priorRefused = true;
                }
            }
            $mergedDispositions = BaselineStore::mergeDispositions(
                $priorDispositions,
                $incomingDispositions,
            );

            // --baseline-out wins: always write baseline (the documented
            // escape hatch — the write leg overwrites by contract, so even
            // a corrupt prior cannot close it). When the prior WAS corrupt
            // the run still refuses at exit 2 with the repair advice
            // rendered above: healing the file and reporting the corruption
            // are both true (mission contract rc2 + advice + file written).
            if ($config->baselineOutFile !== null) {
                $baselineStore->writeBaseline($state->clusters, $config->baselineOutFile, $mergedDispositions);
                $output->writeln("<info>phpdup</info> baseline written to " . Markup::escape($config->baselineOutFile));
                return ['exit' => $priorRefused ? 2 : 0, 'state' => $state];
            }

            // --baseline: compare mode
            if ($config->baselineFile !== null) {
                if (!is_file(\Phpdup\Util\UserPath::toAbsolute($config->baselineFile))) {
                    // First run: write baseline and exit 0
                    $baselineStore->writeBaseline($state->clusters, $config->baselineFile, $mergedDispositions);
                    $output->writeln("<info>phpdup</info> baseline created at " . Markup::escape($config->baselineFile));
                    return ['exit' => 0, 'state' => $state];
                }

                // Compare against existing baseline
                $baselineEntries = $baselineStore->readBaseline($config->baselineFile);
                $newClusters = $baselineStore->compareBaselines($currentEntries, $baselineEntries);

                // The team's accepted decisions never trip the
                // gate — an accepted finding excluded from the report is
                // excluded from the count. Resurfaced findings (drifted
                // content, new id) DO count: fail-open re-review until
                // the operator re-accepts or removes the entry.
                $acceptedCurrentIds = [];
                foreach ($appendixRows as $row) {
                    if (($row['status'] ?? null) === BaselineDisposition::STATUS_ACCEPTED
                        && ($row['resurfaced'] ?? false) !== true
                        && ($row['absent'] ?? false) !== true) {
                        $acceptedCurrentIds[(string)$row['finding_id']] = true;
                    }
                }
                $excludedAccepted = 0;
                if ($acceptedCurrentIds !== []) {
                    $before = count($newClusters);
                    $newClusters = array_values(array_filter(
                        $newClusters,
                        static fn(array $entry): bool => !isset($acceptedCurrentIds[$entry['id']]),
                    ));
                    $excludedAccepted = $before - count($newClusters);
                }

                if ($newClusters !== []) {
                    // once-S21a: both baseline-gate headlines route through
                    // the seam — the old lazy-plural spellings rendered a
                    // dangling '(s)' suffix at every n; nouns now agree with
                    // their counts, and the plural arms keep the pre-sweep
                    // bytes bar that suffix (deliberate, disclosed).
                    $phrase = CountPhrase::phrase(count($newClusters), 'new duplicate cluster');
                    $note = $excludedAccepted > 0
                        ? sprintf(' (%s not counted)', CountPhrase::phrase($excludedAccepted, 'accepted finding'))
                        : '';
                    self::stderrVenue($output)->writeln("<error>phpdup: {$phrase} found since baseline{$note} — exit 4</error>");
                    return ['exit' => 4, 'state' => $state];
                }
                if ($excludedAccepted > 0) {
                    $passed = CountPhrase::phrase($excludedAccepted, 'accepted finding');
                    $output->writeln("<info>phpdup</info> baseline gate passed — {$passed} excluded from the new-cluster count");
                }
            }
        }

        return ['exit' => 0, 'state' => $state];
    }

    /**
     * Run the live SugarCraft dashboard with a 1.5 s poll loop that
     * snapshots file mtimes after every completed analysis pass and
     * triggers a fresh run when any file changes.
     *
     * @see WatchRunner  Plain (non-TUI) watch-mode runner used when --tui
     *                  is absent but --watch is present.
     */
    private function runWatchTui(
        PhpdupModel $model,
        TuiRunner $tuiRunner,
        Config $config,
        OutputInterface $output,
    ): int {
        $loop    = \React\EventLoop\Loop::get();
        $program = $tuiRunner->makeProgram($model, useAltScreen: true, loop: $loop);

        // Build a FileWatcher for the scan root UNDER THE PIPELINE'S OWN
        // exclude view (once-S05 / php-dup-finder-once-021 — the cure and
        // its reasoning live in makeTuiFileWatcher() below). sh-15
        // (php-dup-finder-shell-015): a null watcher means the seam already
        // emitted the cwd refusal — exit with the usage-refusal code before
        // the program ever runs.
        $fileWatcher = $this->makeTuiFileWatcher($config, $output, $loop);
        if ($fileWatcher === null) {
            return 2;
        }

        // once-S29 (php-dup-finder-once-053): the consumer — live-dispatch
        // arm plus the deferred-window re-enqueue arm — lives in
        // wireTuiWatchConsumer() below. Its return value disarms a pending
        // replay, so the finally clause always runs it — even when the loop
        // ends through the SIGINT contract.
        $teardown = $this->wireTuiWatchConsumer($model, $program, $fileWatcher, $loop);

        // once-S75 (php-dup-finder-once-090): run under the scoped SIGINT
        // contract — first press cancels + stops the program cooperatively,
        // second press reaps children and exits 130 now; the signal
        // environment returns to as-found before this method returns.
        try {
            $status = $tuiRunner->runWatchProgram($program, $model, $loop);

            // once-S196 (php-dup-finder-once-223): a halt in the FINAL pass
            // no longer exits as success. The runner's graceful-stop status
            // stays authoritative when nonzero (today it is the historical
            // 0 — see TuiRunner::runWatchProgram), and the halt read rides
            // the ONE TUI exit authority, PhpdupModel::exitCode() — the same
            // once-S07 tail runWithModel() returns through. beginRun()
            // clears pipelineError on every restart, so this reads exactly
            // the final pass's code (halted 1, clean 0). Signal codes never
            // pass through this return: the second SIGINT press exits 130
            // inside SignalHandler itself (once-S75 contract), so no second
            // exit-code grammar is forked here (f137 coordination note).
            if ($status !== 0) {
                return $status;
            }

            return $model->exitCode();
        } finally {
            $teardown();
        }
    }

    /**
     * Poll period of the deferred-window completion watcher (once-S29). The
     * loop it rides is the program's own; at 50 ms the replay lands the
     * frame after analysisComplete flips, indistinguishable from an event
     * seam, yet cheap enough to run whenever a window is pending.
     */
    private const TUI_WATCH_REPLAY_SECONDS = 0.05;

    /**
     * once-S29: single-flight handle for the TUI watch leg's completion
     * watcher — null while disarmed. A typed property (the FileWatcher
     * poll-timer pattern, src/Watch/FileWatcher.php:209) rather than a
     * by-ref local: the arm/cancel closures genuinely run after the other
     * has written the handle, and static analysis of a by-ref capture
     * narrowed at its `= null` definition reads the guard as dead code.
     */
    private ?\React\EventLoop\TimerInterface $tuiWatchReplayTimer = null;

    /**
     * once-S29 (php-dup-finder-once-053 + php-dup-finder-once-154): wire the
     * TUI watch leg's consumer so a change window that lands mid-analysis is
     * RE-ENQUEUED on completion instead of silently dropped.
     *
     * The pre-step arm was a drop:
     *
     *     if (!$model->viewState->analysisComplete) { return; }
     *
     * FileWatcher's class docblock promises this leg "keeps up" with edits;
     * the promise held only while the pipeline happened to be idle. A path
     * edited while analysisComplete was false was dispatched to this
     * consumer and thrown away — and because flush() rebases the snapshot
     * BEFORE calling the consumer (FileWatcher.php, the rebaseSnapshot
     * ordering), the next diff never re-derives that path either. The edit
     * was lost until the file changed again.
     *
     * The cure rides the watcher's own deferred window (pendingChanges —
     * capped and coalesced per once-154): the defer arm notes a window has
     * arrived by arming the single-flight completion watcher, and that
     * watcher replays the restart exactly once when analysisComplete flips.
     * No busy double-dispatch, no lost window, no second in-flight run. The
     * live arm keeps the pre-step dispatch shape byte-for-byte; S05's
     * exclude-view law is untouched (construction stays in
     * makeTuiFileWatcher() — this method never builds anything).
     *
     * Returns the teardown: cancels a still-pending replay timer so a
     * SIGINT'd program never leaves a loop edge behind (the handle is null
     * when idle, so teardown on a clean exit is a no-op).
     */
    private function wireTuiWatchConsumer(
        PhpdupModel $model,
        \SugarCraft\Core\Program $program,
        FileWatcher $fileWatcher,
        \React\EventLoop\LoopInterface $loop,
    ): \Closure {
        $reload = 0;

        $dispatchRestart = function () use ($model, $program, &$reload, $fileWatcher): void {
            $reload++;
            $program->send(new \Phpdup\Tui\Msg\RestartPipelineMsg($reload));

            // Rebase the snapshot on the run this dispatch produced — the
            // pre-step ordering kept (send first, then seed), so deferred
            // paths fold in exactly once.
            $files = $model->state->files;
            $fileInfos = [];
            foreach ($files as $f) {
                $fileInfos[] = new \SplFileInfo($f);
            }
            $fileWatcher->syncFromFileList($fileInfos);
        };

        $cancelReplay = function () use ($loop): void {
            if ($this->tuiWatchReplayTimer !== null) {
                $loop->cancelTimer($this->tuiWatchReplayTimer);
                $this->tuiWatchReplayTimer = null;
            }
        };

        // The completion watcher: armed ONLY while a deferred window exists,
        // self-cancelling when the ledger drains or a replay fires — an idle
        // or normally-dispatching leg carries zero extra loop edges.
        $armReplay = function () use ($loop, $model, $fileWatcher, $dispatchRestart, $cancelReplay): void {
            if ($this->tuiWatchReplayTimer !== null) {
                return; // already armed — the single pending replay covers every deferred path
            }
            $this->tuiWatchReplayTimer = $loop->addPeriodicTimer(self::TUI_WATCH_REPLAY_SECONDS, function () use ($model, $fileWatcher, $dispatchRestart, $cancelReplay): void {
                if (!$model->viewState->analysisComplete) {
                    return;
                }
                if ($fileWatcher->pendingChanges() === []) {
                    // Drained without needing a replay (a later live
                    // dispatch already covered it) — go quietly.
                    $cancelReplay();
                    return;
                }
                $dispatchRestart();
                $cancelReplay();
            });
        };

        $fileWatcher->watch(function (string $path, \Phpdup\Watch\FileChangeType $type) use ($model, $armReplay, $dispatchRestart): void {
            if (!$model->viewState->analysisComplete) {
                // Deferred window: flush() has already recorded the change
                // in pendingChanges (cap + newest-wins coalescing,
                // once-154). The completion watcher will replay it.
                $armReplay();
                return;
            }
            $dispatchRestart();
        });

        // A window may already be pending at wire time — or one armed before
        // this leg was reached. The watcher is a no-op while idle and
        // self-cancels once the ledger drains, so arming here is free.
        $armReplay();

        return $cancelReplay;
    }

    /**
     * once-S05 (php-dup-finder-once-021): construction seam for the TUI
     * watch leg's FileWatcher — the watcher is born under the SAME exclude
     * view the pipeline scans with.
     *
     * Before this seam the leg built a glob-free watcher while its post-run
     * rebase seeds the pipeline's exclude-shaped file list
     * (syncFromFileList). Every excluded PHP file — the whole vendor/ tree
     * under the defaults — sat outside that seed, so the next poll tick
     * enumerated it as phantom "created" and dispatched a re-analysis; the
     * dispatch re-seeded, and the storm sustained itself every 1.5 s.
     * WatchRunner.cure reaches for applyExcludes() at each dispatch because
     * its watcher starts before the first state exists; this leg knows
     * $config before the watcher starts, so the view rides the 7th ctor
     * argument instead and the constructor-vs-seed views match from tick
     * one. FileWatcher's consistency docblocks (class header,
     * syncFromFileList) describe exactly this failure — they stay as the
     * law they enforce.
     *
     * $loop and $backend are pass-through test seams: production hands the
     * program's own loop (React's Loop::get() — the value FileWatcher
     * would default to anyway) and leaves the backend at AUTO, byte-for-
     * byte the pre-step construction; the once-S05 pins substitute a fire-
     * by-hand loop + BACKEND_POLL for deterministic flushes.
     *
     * sh-15 (php-dup-finder-shell-015): returns null — after emitting the
     * refusal line — when no explicit path exists and the cwd cannot be
     * read; the caller (runWatchTui) turns that into its exit code. The
     * watcher is never constructed on a `false` root.
     */
    private function makeTuiFileWatcher(
        Config $config,
        OutputInterface $output,
        ?\React\EventLoop\LoopInterface $loop = null,
        string $backend = FileWatcher::BACKEND_AUTO,
    ): ?FileWatcher {
        // We need only the first path for now (multi-root support would
        // need one watcher per path).
        $scanRoot = $this->watchScanRoot($config);
        if ($scanRoot === null) {
            self::stderrVenue($output)->writeln(self::WATCH_ROOT_REFUSAL);
            return null;
        }

        return new FileWatcher(
            new ConsoleLogger($output),
            $scanRoot,
            1.5,
            $loop,
            $backend,
            FileWatcher::DEBOUNCE_SECONDS,
            // 7th ctor argument: Config::exclude — the watcher's FileScanner
            // and the pipeline's scan share one view from the first flush.
            $config->exclude,
        );
    }

    /**
     * sh-15 (php-dup-finder-shell-015): the watch lanes' ONE getcwd() leg.
     * An explicit root always wins — including the historical empty-string
     * spelling (`paths[0] ?? getcwd()` never consulted cwd when a root was
     * passed, and that stays byte-true). The cwd fallback answers null when
     * getcwd() fails — on Linux a deleted working directory makes it return
     * false, and false straight into FileWatcher/WatchRunner's string
     * $scanRoot was the TypeError this step removes. The null arm follows
     * the established false-guard idiom of the other two getcwd seats
     * (the apply-dir leg, absoluteArgvScanRoots): callers refuse with the
     * named fix, never crash.
     */
    private function watchScanRoot(Config $config): ?string
    {
        if ($config->paths !== []) {
            return $config->paths[0];
        }

        $cwd = getcwd();

        return $cwd === false ? null : $cwd;
    }

    private function shouldRunTui(InputInterface $input, OutputInterface $_output): bool
    {
        if ($input->getOption('plain')) {
            return false;
        }
        // Phase 2: require --tui explicitly. Auto-enable on TTY is deferred until Phase 3
        // wires live progress; auto-launching today would surprise users running interactively.
        return (bool)$input->getOption('tui');
    }

    /**
     * once-S22 (php-dup-finder-once-025): honest "is this a terminal?" arbiter
     * for --tui admission. The process STDOUT is the stream sugar-core's
     * alt-screen bytes actually hit, so it — not Symfony's decoration flag,
     * which --ansi/--no-ansi can flip independently of the stream — is the
     * only stream whose tty-ness answers the question. Same detection policy
     * as Pager::stdoutIsTty() (kept as a mirror here because Pager.php is not
     * a seam this lane may touch); its fail-closed shape is deliberate: no
     * stream_isatty AND no posix_isatty means we cannot prove a terminal, so
     * we do not claim one.
     */
    private static function stdoutIsTerminal(): bool
    {
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDOUT);
        }
        return function_exists('posix_isatty') ? @posix_isatty(STDOUT) : false;
    }

    /**
     * The nine flat profile keys the tier deposits 1:1 into the
     * override-dict shape. once-S54: this roster + {@see
     * self::PROFILE_CARRIED_SPECIALS} is the COMPLETE profile carry set —
     * every other key a profile document may hold is answered by the
     * admission door below, never dropped in silence (fix1 r1 M1: the
     * answer now reaches the VALUES of the shape-filtered specials, not
     * only their key names).
     */
    private const PROFILE_FLAT_KEYS = [
        'min_block_size', 'max_block_size', 'normalization_mode',
        'similarity_threshold', 'tree_threshold', 'min_cluster_impact',
        'max_df', 'ngram_size', 'sort',
    ];

    /**
     * once-S54: the carried keys outside the flat 1:1 legs — each has its
     * own mapping lane in {@see self::admitProfileDocument()} (kinds
     * renames, db_symbols fans out, drift_flags deposits AS-IS, exclude
     * rides the profileExclude append lane in resolveProfile) — plus
     * `_description`, the profile-document metadata slot ProfileRegistry
     * has always shed before the tier sees the payload.
     */
    private const PROFILE_CARRIED_SPECIALS = [
        'kinds', 'db_symbols', 'drift_flags', 'exclude', '_description',
    ];

    /**
     * once-S54 fix1 (r1 M1): the carried specials whose tier legs FILTER on
     * shape — the is_array-gated mappings inside {@see self::admitProfileDocument()}
     * and resolveProfile()'s profileExclude lane. These are exactly the values
     * that could vanish one level DOWN while the key class stayed answered, so
     * they pass {@see ConfigLoader::validate()}'s EXISTING legs (the exclude
     * list-of-strings family, special leg 6 drift_flags, special leg 7
     * db_symbols) with only the venue swapped — no third grammar is forked.
     * `kinds` and the flat nine are NOT here: they deposit as-is and every
     * downstream door refuses malformed shapes loudly, so nothing there can
     * drop in silence.
     */
    private const PROFILE_VALUE_SCREENED = ['exclude', 'drift_flags', 'db_symbols'];

    /**
     * Map a profile JSON document onto the override-dict shape that
     * ConfigLoader::load() / Config::withOverrides() understand — and
     * since once-S54 (fixes php-dup-finder-once-123 / once-169), ADMIT it
     * first, in the config grammar.
     *
     * THE SILENT DROP, ENDED. The old whitelist foreach kept only the keys
     * it mapped and ate everything else without a word, so a mistyped key
     * in a custom/user profile (`min_blocksize`, `similarity_treshold`, a
     * planted nonsense term) silently ran the stock value — the exact
     * middle state the per-directory admission-totality doctrine
     * (once-S70 / REFUSED_PER_DIRECTORY, belt
     * tests/Unit/Cli/PerDirOverrideBeltTest.php) forbids for subtree
     * documents. Profiles are config FRAGMENT documents; they now speak
     * the config grammar's TWO existing rosters — no third grammar is
     * forked:
     *
     *  - REFUSED (typo class): a key that is neither profile-carried nor a
     *    member of ConfigLoader::KNOWN_KEYS throws with the folded
     *    loader's own unknown-key voice — the same sentence validate()
     *    speaks for a root config (Unknown config key, then the document
     *    venue), and shell-S25's exit-2 door (execute()'s profile admission arm)
     *    renders it. The --validate-config probe already refused these
     *    bytes for the same key class (once-S138): both doors now answer
     *    one typo identically.
     *  - WARNED (legitimate-extra class): a REAL config key the profile
     *    tier has no leg for (`candidate_budget`, `window_oversized`, the
     *    whole root-only family) earns one collected warning naming key
     *    and profile file — resolveProfile echoes each on the existing
     *    `phpdup: warning:` voice (the plugin-exclusion render) — and the
     *    run proceeds without the value. Same posture as the once-S41
     *    inert-producer-key warnings: admitted-but-inert-here is loud,
     *    never silent.
     *  - CARRIED: PROFILE_FLAT_KEYS + PROFILE_CARRIED_SPECIALS, mapped
     *    exactly as the old whitelist mapped them (byte-identical tier
     *    output, order included); each carried key has a consuming leg
     *    below the tier (the once-S68 never-admitted-inert law, liveness
     *    census in ProfilePrecedenceTest). Since fix1 (r1 M1) the three
     *    PROFILE_VALUE_SCREENED keys are additionally screened at the door
     *    THROUGH THE FILE DOOR'S OWN LEGS before anything maps: a scalar
     *    db_symbols, a numeric drift_flags, a non-list exclude (or a
     *    non-string element / typo'd bucket key inside one) refuses with
     *    the loader's existing sentence in the profile venue — the silent
     *    drop ends one level down too, and the mapping legs below are
     *    dead-safe for every payload that reaches them.
     *
     * `_description` is document metadata, never a setting: the registry
     * sheds it before this door (and admit() sheds it for the file leg,
     * once-S138); the door tolerating it keeps the law total for direct
     * payload callers. The asymmetry against per-directory documents
     * (which still REFUSE the key — config documents, not profile
     * documents) is documented in docs/CLI.md, profile-admission box.
     *
     * @param array<string,mixed> $data the profile payload (post metadata strip)
     * @param string $venue "profile 'name' (/path/to/name.json)" — key name
     *                      AND profile-file venue ride every message, both
     *                      directions loud.
     * @return array{0: array<string,mixed>, 1: list<string>} the
     *         override-dict-shaped profile tier, plus the finished warning
     *         texts — one per dropped legitimate extra, in document key
     *         order — for resolveProfile to echo on the shared voice
     * @throws \RuntimeException on the first typo'd key or malformed
     *         carried value (fix1 r1 M1 — config refusal voice, file-door
     *         legs, profile venue)
     */
    public static function admitProfileDocument(array $data, string $venue): array
    {
        // once-S54 fix1 (r1 M1): VALUE admission, BEFORE anything maps. The
        // three PROFILE_VALUE_SCREENED specials ride the file door's own
        // legs: ConfigLoader::validate() on the document intersected to
        // just those keys — all KNOWN_KEYS members, so its unknown-key
        // screen stays inert and every leg not named by the payload is
        // key-existence-gated off, answering with its own first-violation
        // order — and the tier's venue replaces the config path, swapping
        // NOTHING else. A custom profile whose "exclude" lost its brackets
        // now refuses on the `--profile` route with the exact sentence
        // `--config=<profile.json> --validate-config` already spoke for the
        // same bytes (live-proved divergence class: the file door refused
        // "exclude must be an array"/the db_symbols bucket roster/
        // assertListOfStrings while the tier mapped partially in silence).
        $values = array_intersect_key($data, array_flip(self::PROFILE_VALUE_SCREENED));
        if ($values !== []) {
            (new ConfigLoader())->validate($values, $venue);
        }

        $out = [];
        foreach (self::PROFILE_FLAT_KEYS as $k) {
            if (array_key_exists($k, $data)) {
                $out[$k] = $data[$k];
            }
        }
        if (array_key_exists('kinds', $data)) {
            $out['allowed_kinds'] = $data['kinds'];
        }
        // Option 4: profiles may ship a `db_symbols` symbol-equivalence
        // pack. Map the nested shape onto the flat
        // `db_symbols_methods` / `db_symbols_functions` overrides
        // that ConfigLoader::extractDbSymbols() consumes.
        if (isset($data['db_symbols']) && is_array($data['db_symbols'])) {
            if (isset($data['db_symbols']['methods']) && is_array($data['db_symbols']['methods'])) {
                $out['db_symbols_methods'] = $data['db_symbols']['methods'];
            }
            if (isset($data['db_symbols']['functions']) && is_array($data['db_symbols']['functions'])) {
                $out['db_symbols_functions'] = $data['db_symbols']['functions'];
            }
        }
        // Profiles may ship a `drift_flags` analysis
        // vocabulary arming the DriftAnalyzer predicates. Deposited AS-IS
        // (the documented profile-tier law); ConfigLoader::extractDrift-
        // Vocabulary() canonicalizes it and refuses malformed payloads,
        // and the analyzer itself is defensively inert on any shape it
        // does not recognize — a run without a drift_flags-carrying
        // profile keeps the empty (inert) vocabulary.
        if (isset($data['drift_flags']) && is_array($data['drift_flags'])) {
            $out['drift_flags'] = $data['drift_flags'];
        }

        // once-S54: admission totality over the keys the mapping left
        // untouched. Carried keys continued above; every remaining key is
        // a legitimate extra (KNOWN_KEYS member with no profile leg -> one
        // loud drop) or a typo (not in KNOWN_KEYS -> the config refusal).
        // A json-decoded document's keys are strings in document order; the
        // lookups below tolerate the int-key edge of a hand-built payload by
        // the same arithmetic (it names no known key — it refuses).
        $carried = array_flip([...self::PROFILE_FLAT_KEYS, ...self::PROFILE_CARRIED_SPECIALS]);
        $known = array_flip(ConfigLoader::KNOWN_KEYS);
        $dropWarnings = [];
        foreach (array_keys($data) as $k) {
            if (isset($carried[$k])) {
                continue;
            }
            if (!isset($known[$k])) {
                throw new \RuntimeException("Unknown config key '$k' in $venue");
            }
            $dropWarnings[] = sprintf(
                "%s carries '%s' — a config key that profiles do not support; the value is dropped "
                . '(set it in the root phpdup.json or the CLI override dict)',
                $venue,
                $k,
            );
        }
        return [$out, $dropWarnings];
    }

    private function validateConfigOnly(InputInterface $input, OutputInterface $output): int
    {
        $configFile = $input->getOption('config');
        if ($configFile === null) {
            self::stderrVenue($output)->writeln('<error>phpdup: --validate-config requires --config=FILE</error>');
            return 2;
        }
        // once-S189 C1: stat/open resolve against the real cwd (a bare
        // relative miss under phar looked like "not found"); every echo
        // below keeps the RAW argv spelling (shell-S09 sink rule).
        $configReadPath = \Phpdup\Util\UserPath::toAbsolute((string) $configFile);
        if (!is_file($configReadPath)) {
            if (file_exists($configReadPath)) {
                // Exists but is not a regular file (FIFO, directory,
                // device): shell-S06 keeps this out of the not-found arm so
                // the refusal says WHAT it is — and the door never opens a
                // FIFO, which would block on fopen().
                // shell-S09 (php-dup-finder-shell-038): every --config echo below carries
                // argv path bytes — escape at the sink, never upstream, so the
                // loader still reads the raw path.
                self::stderrVenue($output)->writeln("<error>phpdup: config file could not be read (not a regular file): " . Markup::escape($configFile) . "</error>");
                return 2;
            }
            self::stderrVenue($output)->writeln("<error>phpdup: config file not found: " . Markup::escape($configFile) . "</error>");
            return 2;
        }
        // shell-S06 (php-dup-finder-shell-007): the ONE bounded, loud decode
        // shared with ConfigLoader::load() — cap-sized bounded read,
        // depth-bounded JSON_THROW_ON_ERROR, and a stream failure that names
        // the OS reason instead of laundering into "not valid JSON". The old
        // ad-hoc file_get_contents + unbounded json_decode is gone; the
        // composed refusal is byte-identical in shape to load()'s own.
        $payload = ConfigLoader::decodeConfigFile($configReadPath);
        if (is_string($payload)) {
            self::stderrVenue($output)->writeln('<error>phpdup: config file ' . Markup::escape($payload) . ': ' . Markup::escape($configFile) . '</error>');
            return 2;
        }

        // once-S53 (fixes once-122): ONE validator. The probe runs the SAME
        // ConfigLoader::admit() pipeline the live load() drives — the S47
        // admission door table, the flat-key coercion boundary and the Config
        // construction cross-knob invariants — with the file-tree discovery leg
        // suppressed (a schema/knob check must not walk scan roots) and the
        // constructed Config discarded (nothing is executed). The bare-decode
        // leg it replaces called validate() only, so it stamped "config OK"
        // (exit 0) on files the live load refuses with exit 2 — e.g.
        // {"helper_adoption":true} without idiom_mining, which the Config ctor
        // rejects on every route (CLI, file, library, serve). The catch family
        // mirrors admitAnalysis()'s load door (RuntimeException |
        // InvalidArgumentException | TypeError) so a construction refusal
        // surfaces as the documented friendly exit 2, never a raw trace.
        try {
            $this->doorConfigLoader()->admit($payload, source: $configFile, discoverPerDirectory: false);
        } catch (\RuntimeException | \InvalidArgumentException | \TypeError $e) {
            self::stderrVenue($output)->writeln('<error>phpdup: ' . Markup::escape($e->getMessage()) . '</error>');
            return 2;
        }

        $output->writeln("<info>phpdup</info> config OK: " . Markup::escape($configFile));
        return 0;
    }
}
