<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use PhpParser\Node;
use PhpParser\NodeFinder;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Refactor\FunctionNameRegistry;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\HoleCoverage;
use Phpdup\Refactor\ScriptKindApplyRefusal;
use Phpdup\Util\ControlText;

/**
 * Emits one .patch file per cluster — a heuristic, **manual-review-required**
 * unified diff that:
 *
 *   1. Adds a new file `Refactored/<ClusterId>.php` containing the suggested
 *      abstraction signature plus a `// TODO: implement` body.
 *   2. Replaces each member's body with a comment pointing at the new
 *      abstraction (so the diff is reviewable, not blindly applicable).
 *
 * Bails to a "manual review" header when:
 *   - the cluster has no signature (anti-unification didn't yield one), or
 *   - any member is AST-verified unsafe — uses `$this`, `self::`/`static::`/
 *     `parent::`, `yield`, a nested closure/arrow fn, by-ref bindings,
 *     static locals, `global`, or a `break`/`continue` that outruns its
 *     enclosing construct (mechanical replacement is unsafe — the
 *     abstraction would lose context), or a statement region that
 *     reassigns a caller variable the hoist would strand (O-03), or
 *   - a member cannot be verified at all (unreadable, unparseable, or absent
 *     from its recorded span) — output-008: verification failure fails
 *     CLOSED with an explicit unverified reason, never silently safe.
 *
 * The reporter is intentionally conservative — its goal is to give
 * reviewers a starting point, not to ship working refactors.
 *
 * output-038/-043: member sources read through the shared per-run
 * {@see SourceTextStore} (single read path, symlink confinement), and the
 * unsafe verdict is memoized per cluster — the F1b branch used to run
 * detectUnsafe twice for every flagged cluster (once at the gate, once
 * again inside the fallback `buildPatch`), each run re-reading every
 * member's file uncached.
 *
 * output-022: the synthetic hunk header is COMPUTED from the emitted
 * added lines (the old literal `+1,12` lied for every shape — 13 real
 * lines for a single-line signature, more for multi-line ones — making
 * the whole diff malformed). The F1b human summary lands as its own
 * `apply-summary.md` artifact instead of masquerading under the dry
 * branch's `apply.diff` name, and every write goes through the
 * sanctioned WritesReportFile trait (mkdir + write in one place).
 *
 * output-004 (half B): the F1b tally is honest — a cluster counts
 * Applied only when {@see ApplyExtractor::apply()} returns a non-empty
 * list of member files it rewrote and verified byte-for-byte inside its
 * write-window transaction; zero-landed clusters ride Skipped, and the
 * summary's verified-member-file line reports the sum of that list.
 *
 * output-008 (S50): the unsafe gate is an AST analysis. Verdicts come from
 * the member's loaded AST when the extractor left one on the block, else
 * from a lazy re-parse of the confined {@see SourceTextStore} bytes located
 * by the same kind+span+name identity ApplyExtractor re-extracts with — the
 * gate rules on exactly the node the apply path would hoist. The old regex
 * checks missed bare `$this` uses (`Closure::bind($this, …)` passed the
 * gate and fatals at run time inside the hoisted function) and false-flagged
 * `$this->`/`self::` inside comments and strings. Text scanning survives
 * only demoted: it appends suspect names to an unverified fail-closed
 * reason and can never clear a member.
 *
 * output-020 (S51): the F1b branch also gates template EVIDENCE, not just
 * member safety. A cluster whose hole coverage exceeds the configured
 * {@see Config::$maxHoleCoverage} ceiling — the same threshold the JSON/CLI
 * reports mark `re_expressed` with — or whose holes carry degraded evidence
 * ({@see HoleCoverage::isDegraded()}, S26's apply-side surface) is refused
 * with a NAMED reason in the apply summary instead of being hoisted as if a
 * mostly-hole or gap-riddled generalized template were a sound refactor.
 * Default config (ceiling 1.0) keeps the coverage leg inert; the knob is
 * the operator's stance, shared with the report surfaces.
 *
 * output-S55 (php-dup-finder-output-023): scaffold convergence. The plain
 * .patch surface now writes exactly the pure multi-file seam
 * {@see build()} (filename => patch text, the sanctioned array-shape of
 * the reporting-pattern rule) through the fail-loud venue. The entrypoint
 * width is reduced to state-passed construction: apply/dryRun ride the
 * constructor (new RefactorPatchReporter($store, apply: true,
 * dryRun: false)), and writeTo()'s two flags become optional per-call
 * overrides resolving against that state. The override parameters exist
 * ONLY because out-of-lock callers — ReportStage's apply leg and the
 * committed RefactorPatchReporter/ScriptKind pins — pass them; the 2-arg
 * house call writeTo(Report, string) is now the full contract. The F1b
 * branch stays imperative by design: it is a write-window transaction
 * whose summary reports what the extractor VERIFIED on disk — bytes,
 * counters and refusal wording unchanged.
 *
 * once-074 (once-S65): directory hygiene on the plain .patch surface.
 * Patch files are keyed by content-derived cluster ids, so a re-run into a
 * reused dir whose cluster set shrank or churned left the previous
 * generation's orphan patches beside the new ones — removed proposals still
 * presented as current. The plain leg now creates the output dir loudly
 * FIRST (the empty report gets a real, cleared dir — same admission as the
 * F1a leg and the sibling dir writers) and sweeps the patch names IT CAN
 * MINT — <slug>.patch, exactly the image of {@see Slug::safe()} plus the
 * extension — before writing the current set. Pattern-scoped, one dir, no
 * recursion: other files survive; a planted symlink at an owned name is
 * removed as a link, never written through; refusal raises the venue's
 * ReportWriteException. The apply legs are deliberately NOT swept: F1a and
 * F1b each land one always-overwritten named artifact, and an F1b output dir
 * holds the extractor's rewritten project tree — wiping anything there is
 * outside what this reporter owns. build() remains pure: it lists nothing
 * and removes nothing.
 *
 * once-111 (step once-S88): atomicity on the apply artifacts. Both the F1a
 * apply.diff and the F1b apply-summary.md now land through
 * {@see writeFileAtomic()} (private sibling temp + rename), so a refused,
 * short, or interrupted write can never leave the one artifact a human
 * trusts without opening it in a half-old/half-new state; the atomic
 * replace is also what makes the dry posture's repeat-over-one-root safe,
 * beside the cross-run collision gate Command.php runs for the ARMED
 * posture before any analysis (probe:
 * {@see FunctionNameRegistry::applyRootOccupancy()}).
 *
 * output-013: the re-parse lane is per-FILE economics, not per-member. The
 * store serves a fresh lines array per generation and never mutates a served
 * array, so the {@see stmtsFor()} memo keys on array identity — a pointer
 * check that replaces the old implode-and-full-compare on every call — and
 * the one parse a file version pays also builds a span-bucketed candidate
 * index ({@see collectCandidates()}, walk order preserved) that every later
 * member of the file answers from, replacing k whole-tree NodeFinder walks
 * with one. Same verdicts by construction: the byte-fallback arm keeps the
 * pre-013 string-equality law, and the unchanged kind+span+name predicate
 * runs over the same same-span candidates in the same visit order. Pinned by
 * the {@see parseComputations()} counter: parses == content versions, never
 * member count.
 *
 * output-021 (O-19): the F1a dry leg disambiguates artifact slugs BEFORE
 * concatenating, the same law build() applies to its map. Slug::safe is
 * many-to-one — under the raw projection clusters `a_c` and `a.c` each minted
 * a "new file" hunk for `Refactored/a_c.php` inside one apply.diff, a
 * self-contradictory git-apply scaffold. With the shared
 * {@see disambiguateSlugs()} pass the collided follower moves to `-2` before
 * the stream extension, so one path per hunk holds on every patch-emitting
 * surface; a collision-free run passes through byte-identically.
 *
 * output-022 (O-20): the F1b error row sanitizes its Throwable message
 * through the shared {@see ControlText::substitute()} venue — the one piece
 * of lower-layer text riding the `#`-line summary. A refusal whose message
 * embeds a crafted path (the mkdir arm names the artifact directory verbatim)
 * could carry a newline, and the raw row forged extra summary lines in the
 * one artifact humans trust unread. The row now stays ONE `#` line with the
 * byte marked in place; a clean message passes byte-identical, so every
 * existing error-row pin holds unchanged.
 */
final class RefactorPatchReporter
{
    use WritesReportFile;

    /** F1a dry-run artifact (php-dup-finder-output-022): a scaffold unified diff. */
    public const APPLY_DIFF_FILE = 'apply.diff';

    /** F1b apply artifact (php-dup-finder-output-022): a human summary, markdown. */
    public const APPLY_SUMMARY_FILE = 'apply-summary.md';

    /**
     * once-074: the patch names the PLAIN leg can mint, as a directory-entry
     * pattern — {@see writeTo()}'s stale-generation sweep is scoped to it
     * and nothing else in the output dir is ever its business. The shape is
     * the exact image of `Slug::safe($id) . '.patch'`: [a-zA-Z0-9_-] bytes
     * (Slug's whole safe alphabet) plus the extension. output-020 (S10):
     * collision-disambiguated names (the `-2` suffix rides the same
     * alphabet) are equally owned and equally swept. Anything else —
     * apply.diff, apply-summary.md, a user's own foo.patch with a dot or
     * space in the stem — is not an emittable name and is never swept.
     */
    private const OWNED_PATCHES_PATTERN = '/^[a-zA-Z0-9_-]+\.patch$/';

    /**
     * Hazards that refuse mechanical hoisting (php-dup-finder-output-008),
     * in report order — the FIRST one a member shows wins. The first four
     * strings are byte-identical to the pre-AST gate's verdicts so existing
     * patch text and pins keep their wording; the next four close the holes
     * the regexes missed (by-ref semantics, static/global re-scoping,
     * break/continue retargeting once the block leaves its loop). output-S04
     * appends the 'return' leg LAST (php-dup-finder-output-004: an early
     * return inside a hoisted statement region is swallowed by the wrapped
     * call — the applied tree keeps running while the summary counted it
     * applied) and extends the byref legs to AssignRef/ArrayItem, gaps the
     * once-008 roster left open for every family since. O-03
     * (php-dup-finder-output-003) appends the 'writeback' leg LAST with the
     * same reasoning: a statement region that first READS a slot and then
     * WRITES it (`$total = $total + 50` opening the region) re-binds a
     * value the surrounding scope holds, and the hoist strands that write
     * in the artifact's local copy — the caller-side variable never sees
     * the update. The probe is the extractor's own
     * {@see ApplyExtractor::regionColdRebindName()} venue: two floors, one
     * verdict; the door adds the precise scope-aware legs the reporter
     * cannot see, so the gate never skips a cluster the door would apply.
     */
    private const UNSAFE_REASONS = [
        'this' => 'member uses $this — needs context-aware extraction',
        'class' => 'member uses self::/static::/parent:: — class-bound',
        'yield' => 'member is a generator (yield)',
        'closure' => 'member declares a closure (capture analysis required)',
        'byref' => 'member uses by-ref binding (reference semantics are lost on hoist)',
        'static' => 'member declares static local state (hoisting forks the store)',
        'global' => 'member touches global state (hoisting re-scopes it)',
        'escape' => 'member jumps out of the hoisted block (break/continue retargets on extraction)',
        'return' => 'member hoists a return (the wrapped call cannot exit the enclosing scope)',
        'writeback' => 'member region reassigns a caller variable the hoist strands in its local copy',
    ];

    /** output-038 memo: one detectUnsafe verdict per Cluster object. */
    /** @var array<int,string|null> spl_object_id => verdict */
    private array $unsafeVerdicts = [];

    /** output-043 pin surface: verdicts actually computed (memo hits excluded). */
    private int $unsafeComputations = 0;

    /**
     * output-008: one lazy re-parse per confined file CONTENT VERSION for
     * members whose AST the extractor left unloaded. Source bytes come from
     * the store alone — the reporter never opens the file itself, so symlink
     * confinement keeps governing every read.
     *
     * output-013: the entry keys the store's own version token — the lines
     * array the store serves is a fresh mint per read and is never mutated
     * in place, so array identity IS a content fingerprint: the `===` on the
     * first slot is a pointer check, and a hit needs no re-implode and no
     * byte compare (the old full-source compare per member call is gone).
     * Only when the served array differs does the lane fall back to the
     * original byte-for-byte law (imploded string equality) before re-parse,
     * keeping every verdict identical to the pre-013 cache. The same parse
     * builds ONE candidate index ({@see $memberCandidateIndex}) so all
     * members of the file answer from one traversal instead of paying a
     * whole-tree NodeFinder re-walk each.
     *
     * @var array<string,array{0: list<string>, 1: ?list<Node\Stmt>}> file => [version lines, stmts|null]
     */
    private array $memberParseCache = [];

    /**
     * output-013: the candidate index behind the current
     * {@see $memberParseCache} entries — "start:end" span → the nodes the
     * kind table can match there, in NodeFinder visit (pre-)order, collected
     * by the ONE whole-tree walk each parse lane pays per file version. A
     * member lookup is an ordered scan of its span bucket under the same
     * {@see self::nodeIsMember()} predicate findFirst used to run per member,
     * so the first hit is the node findFirst would have returned.
     *
     * Replaced wholesale whenever a file version is (re)parsed; entries are
     * references into the cached stmt trees, never copies.
     *
     * @var array<string,array<string,list<Node>>> file => span => candidates
     */
    private array $memberCandidateIndex = [];

    /** output-013 pin surface: parses actually performed (cache hits excluded). */
    private int $parseComputations = 0;

    /**
     * @param SourceTextStore|null $sourceText shared per-run source store
     * @param bool $apply    output-S55 state-passed construction: the mode
     *                       a plain two-argument writeTo() runs in.
     * @param bool $dryRun   with apply state true: true writes the F1a
     *                       cumulative apply.diff, false performs the F1b
     *                       write-window extraction and its summary.
     * @param string|null $applyConfinementRoot output-S05 (php-dup-finder-
     *                       output-005): the absolutized apply directory
     *                       threaded to {@see ApplyExtractor}'s write-root
     *                       parameter at the F1b construction site — the
     *                       region its generated/backup trees must sit
     *                       inside. Null keeps the library posture (no
     *                       root containment; the per-component link walk
     *                       still runs in every mode).
     * @param list<string> $scanConfinementRoots output-S05: the scan roots
     *                       (Report config's declared paths, absolutized
     *                       and collapsed inside the extractor) — the
     *                       region the member rewrites must sit inside.
     *                       Production feeds them from the ReportStage
     *                       construction site; the plain parameter is the
     *                       leg Command.php's once-S29 comment names,
     *                       delivered without a Config key.
     */
    public function __construct(
        private readonly ?SourceTextStore $sourceText = null,
        private readonly bool $apply = false,
        private readonly bool $dryRun = true,
        private readonly ?string $applyConfinementRoot = null,
        private readonly array $scanConfinementRoots = [],
    ) {}

    /**
     * Write one `.patch` file per cluster under `$dir`.
     *
     * @param Report $report
     * @param string $dir Output directory
     * @param ?bool $apply Per-call override of the construction state (see
     *                     {@see self::__construct()}); null = use the state.
     *                     When true, write one cumulative artifact under $dir:
     *                     {@see self::APPLY_DIFF_FILE} in dry-run (F1a scaffold
     *                     patches) or {@see self::APPLY_SUMMARY_FILE} on real
     *                     apply (F1b human summary — distinct name AND content
     *                     kind per output-022).
     * @param ?bool $dryRun Per-call override of the state. When true with
     *                     apply=true: write apply.diff only (F1a behavior).
     *                     When false with apply=true: perform actual file
     *                     extraction (F1b).
     */
    public function writeTo(Report $report, string $dir, ?bool $apply = null, ?bool $dryRun = null): void
    {
        $apply  ??= $this->apply;
        $dryRun ??= $this->dryRun;

        // Item 1.3 law: refuse the whole report BEFORE writing anything if
        // any cluster carries a 'script' member. Applies to every surface —
        // plain .patch files, F1a dry-run, F1b real apply — because the
        // refusal is about AST-addressability, not one code path. Loud and
        // typed (exit 1 via the dispatch catch), never a silent per-cluster
        // skip: a partial patch set masquerading as the full one is the
        // misfeed class. (F1b's per-cluster catch(\Throwable)→skip-comment
        // would otherwise swallow the ApplyExtractor guard — this pre-scan
        // makes that moot by design.)
        foreach ($report->clusters as $cluster) {
            foreach ($cluster->members as $member) {
                // output-011 (SEC-03 shape): a newline in a member path lets
                // the "# member[i] @ file:range" hint (or a raw diff header)
                // forge `+++ b/evil` stream lines — the audit proof was
                // `patch -p1` CREATING attacker-named files from this exact
                // output. Refuse the whole surface, loudly, before any file
                // or directory is created.
                ControlText::reject($member->file, 'RefactorPatchReporter', 'member file path');
                if ($member->kind === 'script') {
                    throw ScriptKindApplyRefusal::forCluster($cluster, 'RefactorPatchReporter');
                }
                // Item 1.2: window clusters ride the same whole-surface
                // refusal (synthetic cut, not a contiguous extractable unit).
                if ($member->kind === \Phpdup\Extraction\BlockExtractor::WINDOW_KIND) {
                    throw \Phpdup\Refactor\WindowApplyRefusal::forCluster($cluster, 'RefactorPatchReporter');
                }
                // Item 2.1: fragment clusters likewise ride the whole-
                // surface refusal (mined statement run, not extractable v1).
                if ($member->kind === \Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND) {
                    throw \Phpdup\Refactor\FragmentApplyRefusal::forCluster($cluster, 'RefactorPatchReporter');
                }
                // Item 2.3: class-shape clusters likewise ride the whole-
                // surface refusal (hierarchy rewrite, not extraction v1).
                if ($member->kind === \Phpdup\Extraction\BlockExtractor::CLASS_KIND) {
                    throw \Phpdup\Refactor\ClassKindApplyRefusal::forCluster($cluster, 'RefactorPatchReporter');
                }
                // Item 7.2b: html_script window folds likewise ride the
                // whole-surface refusal (mixed-language sequence — a patch
                // has no honest PHP target for raw-markup members; v1 NO-GO).
                if ($member->kind === \Phpdup\Extraction\BlockExtractor::HTML_SCRIPT_KIND) {
                    throw \Phpdup\Refactor\HtmlFragmentApplyRefusal::forCluster($cluster, 'RefactorPatchReporter');
                }
                // Item 7.1: text token folds likewise ride the whole-surface
                // refusal — the member carries no PHP at all; a patch has no
                // honest target in a non-PHP file (v1 NO-GO).
                if ($member->kind === \Phpdup\Extraction\BlockExtractor::TEXT_KIND) {
                    throw \Phpdup\Refactor\TextKindApplyRefusal::forCluster($cluster, 'RefactorPatchReporter');
                }
            }
        }

        if ($apply) {
            // output-S55: the store resolves inside the apply branch — the
            // plain surface's reads belong to build() now.
            $store = $this->sourceText ?? new SourceTextStore($report->config->paths);
            if ($dryRun) {
                // F1a / preview mode: write apply.diff containing scaffold
                // patches. O-19 (php-dup-finder-output-021): the slug law
                // build() applies to its map governs this concatenation too —
                // Slug::safe is many-to-one, so the raw projection let two
                // clusters (`a_c`/`a.c`) each mint a "new file" hunk for
                // `Refactored/a_c.php` inside ONE apply.diff: a
                // self-contradictory git-apply scaffold. Collect the emitting
                // clusters first, adjudicate their slugs on the artifact path
                // each patch mints inside the stream ('.php'), then thread
                // each final slug into its patch — one path per hunk, the
                // follower of a collided group carries `-2` (…-3, …) exactly
                // as on the plain surface, insertion order kept.
                $emitted = [];
                foreach ($report->clusters as $cluster) {
                    if (count($cluster->members) < 2) {
                        continue;
                    }
                    $emitted[] = $cluster;
                }
                $slugs = self::disambiguateSlugs(
                    array_map(static fn (Cluster $cluster): string => Slug::safe($cluster->id), $emitted),
                    '.php',
                );
                $parts = [];
                foreach ($emitted as $i => $cluster) {
                    $parts[] = $this->buildPatch($cluster, $slugs[$i], $store);
                }
                $this->writeFileAtomic($dir . DIRECTORY_SEPARATOR . self::APPLY_DIFF_FILE, implode("\n", $parts));
            } else {
                // F1b / actual apply mode: extract and write real files.
                // output-S05: the confinement roots are threaded — the
                // GONE-invariant this step names: no production
                // construction of ApplyExtractor runs without the
                // declared write-root set (ReportStage feeds the
                // absolutized apply directory + scan roots; a null/empty
                // thread stays the library posture, never a production
                // one). The extractor's own construction still refuses
                // an existing-but-not-a-directory root fail-closed.
                $extractor = new ApplyExtractor(
                    $this->applyConfinementRoot,
                    $this->scanConfinementRoots,
                );
                $skipped = [];
                $applied = [];
                $verifiedMemberFiles = 0;
                foreach ($report->clusters as $cluster) {
                    if (count($cluster->members) < 2) {
                        continue;
                    }
                    $safeId = Slug::safe($cluster->id);
                    $unsafe = $this->detectUnsafe($cluster, $store);
                    if ($unsafe !== null) {
                        // Unsafe cluster: fall back to preview patch. The
                        // verdict is memoized, so buildPatch reuses this
                        // computation instead of re-reading every member
                        // (output-043).
                        $skipped[] = "# cluster " . CsvReporter::defuseFormula($cluster->id) . ": {$unsafe}";
                        $skipped[] = $this->buildPatch($cluster, $safeId, $store);
                        continue;
                    }
                    if ($cluster->generalizedAst === null || $cluster->signature === null) {
                        $skipped[] = "# cluster " . CsvReporter::defuseFormula($cluster->id) . ": no signature";
                        continue;
                    }
                    // output-020 (S51): evidence gate between "looks safe to
                    // hoist" and "hoist it". The member scan above rules on
                    // CONTEXT; this rules on the TEMPLATE — a mostly-hole or
                    // degraded-evidence generalization is not a sound
                    // refactor no matter how clean every member reads. The
                    // named reason rides the summary Skipped rows, so
                    // "why did a signature-bearing cluster skip apply?" has
                    // an answer on the artifact itself.
                    $refusal = $this->evidenceRefusal($cluster, $report->config);
                    if ($refusal !== null) {
                        $skipped[] = "# cluster " . CsvReporter::defuseFormula($cluster->id) . ": {$refusal}";
                        continue;
                    }
                    try {
                        $memberFiles = $extractor->apply($cluster, $dir);
                        if ($memberFiles === []) {
                            // output-004 (half B) honest tallies: apply()
                            // returns EXACTLY the member files it rewrote
                            // and read back byte-for-byte inside its
                            // write-window transaction. A cluster that
                            // landed nothing (a hole-less cluster returns
                            // before the window ever opens) must never be
                            // counted Applied — that row would claim a
                            // refactor the tree never received.
                            $skipped[] = "# cluster " . CsvReporter::defuseFormula($cluster->id)
                                . ": nothing applied (no verified member rewrite)";
                            continue;
                        }
                        $applied[] = CsvReporter::defuseFormula("{$safeId}.php");
                        $verifiedMemberFiles += count($memberFiles);
                    } catch (\Throwable $e) {
                        // output-022 (O-20): the Throwable message is lower-layer
                        // text — the only unsanitized value riding this summary.
                        // A newline in it (e.g. a refused write naming a crafted
                        // path) would forge extra `#` lines in the one artifact
                        // humans trust unread. Collapse the row to ONE sanitized
                        // line through the shared ControlText venue — the same
                        // doctrine defuseFormula serves for the id's formula
                        // lead; clean messages pass byte-identical.
                        $skipped[] = "# cluster " . CsvReporter::defuseFormula($cluster->id)
                            . ": error - " . ControlText::substitute($e->getMessage());
                    }
                }
                // Write the F1b human summary (output-022: distinct name
                // AND content kind — this is not a diff, so it no longer
                // lands under the dry branch's apply.diff name). The
                // member-file line (output-004 half B) states what the
                // extractor VERIFIED on disk, not what it attempted.
                $summary = "# phpdup apply summary\n"
                    . "# Applied: " . count($applied) . " clusters\n"
                    . "# Verified member rewrites: " . $verifiedMemberFiles
                    . " files (each read back byte-for-byte after the transaction)\n";
                if ($applied !== []) {
                    $summary .= "# Files: " . implode(', ', $applied) . "\n";
                    // output-003: applied members call \Refactored\fn()
                    // fully qualified — they RESOLVE only once the
                    // generated files are loaded. apply() lands a
                    // bootstrap stub beside the artifacts inside its
                    // write window; the summary names the exact path so
                    // the load story is told, not silently skipped.
                    $summary .= '# Bootstrap: ' . str_replace('\\', '/', ApplyExtractor::bootstrapStubPath($dir))
                        . " — require_once it (or the listed files) to load the generated abstractions\n";
                }
                if ($skipped !== []) {
                    $summary .= "# Skipped:\n" . implode("\n", $skipped) . "\n";
                }
                $this->writeFileAtomic($dir . DIRECTORY_SEPARATOR . self::APPLY_SUMMARY_FILE, $summary);
            }
            return;
        }

        // once-074: the plain surface owns a DIRECTORY of per-cluster
        // patches — create it loudly first (an empty report then lands a
        // real, current dir instead of a success line over nothing, the
        // same admission as the F1a leg and the sibling dir writers), and
        // drop the previous generation's patches before this run lays its
        // own (trait sweep scoped to OWNED_PATCHES_PATTERN).
        $this->ensureDirectory($dir);
        $this->sweepOwnedNames($dir, self::OWNED_PATCHES_PATTERN, 'refactor patch');

        // output-S55: the plain .patch surface writes exactly the pure
        // build() map through the fail-loud venue.
        foreach ($this->build($report) as $name => $contents) {
            $this->writeFile($dir . DIRECTORY_SEPARATOR . $name, $contents);
        }
    }

    /**
     * Pure seam for the plain .patch surface (output-S55, the sanctioned
     * multi-file shape of the reporting-pattern rule): filename => patch
     * text, nothing written, cluster order is insertion order. The apply
     * legs are not buildable surfaces — F1a is a single concatenation and
     * F1b an imperative write-window transaction whose summary reports
     * verified disk state, not pre-rendered content.
     *
     * output-020 (S10): names come from {@see self::disambiguateSlugs()} —
     * keys are pairwise distinct by construction, so every multi-member
     * cluster keeps its artifact and last-write-wins over one collided
     * name is structurally impossible.
     *
     * @return array<string,string> '<disambiguated slug>.patch' => patch
     *                              text, one entry per multi-member cluster
     */
    public function build(Report $report): array
    {
        $store = $this->sourceText ?? new SourceTextStore($report->config->paths);
        $emitted = [];
        foreach ($report->clusters as $cluster) {
            if (count($cluster->members) < 2) {
                continue;
            }
            $emitted[] = $cluster;
        }
        // Collision is adjudicated on the FINAL key (slug + extension),
        // never the raw id — and only clusters that actually emit take
        // part: a lone-member cluster sharing a slug with a patched one
        // mints no name and cannot force a suffix.
        $slugs = self::disambiguateSlugs(
            array_map(static fn (Cluster $cluster): string => Slug::safe($cluster->id), $emitted),
            '.patch',
        );
        $files = [];
        foreach ($emitted as $i => $cluster) {
            // The disambiguated slug rides INTO the patch body too: the
            // artifact declares `Refactored/{slug}.php`, so the map name
            // and the path the patch creates move together — two patches
            // can never both claim `Refactored/a_c.php`.
            $safeId = $slugs[$i];
            $files[$safeId . '.patch'] = $this->buildPatch($cluster, $safeId, $store);
        }
        return $files;
    }

    /**
     * output-020 (S10): deterministic disambiguation of collided artifact
     * names. Slug::safe is many-to-one by construction — distinct ids
     * `a_c` and `a.c` project onto ONE filename — so two clusters can
     * claim the same key, and one name cannot serve two clusters.
     * ApplyExtractor's backupPlan refuses its write window on exactly
     * this collision class; the map surface disambiguates instead,
     * because dropping the whole patch set over one collided pair would
     * mirror the silent loss this fix exists to end.
     *
     * The first cluster of a collided group (report/insertion order)
     * keeps the plain name; each later one moves to `-2`, `-3`, …
     * inserted before the extension, skipping past every name another
     * cluster owns — the plain names of later collided groups included,
     * so a generated suffix can never steal a home. Runs without an
     * actual clash pass through byte-identically: the suffix is evidence
     * of a collision, never routine decoration.
     *
     * @param list<string> $slugs Slug::safe projections in cluster order
     * @param string $extension the exact artifact suffix ('.patch' here) —
     *                          clashes are adjudicated on the full key
     * @return list<string> final slugs, same order, pairwise distinct keys
     */
    private static function disambiguateSlugs(array $slugs, string $extension): array
    {
        $counts = array_count_values(array_map(
            static fn (string $slug): string => $slug . $extension,
            $slugs,
        ));
        // Every plain key belongs to the cluster that first minted it;
        // a generated suffix must never land on one.
        $claimed = array_fill_keys(array_keys($counts), true);
        $final = [];
        $next = [];
        foreach ($slugs as $slug) {
            $key = $slug . $extension;
            if ($counts[$key] === 1) {
                $final[] = $slug;
                continue;
            }
            if (!isset($next[$slug])) {
                $final[] = $slug;
                $next[$slug] = 2;
                continue;
            }
            $n = $next[$slug];
            $candidate = $slug . '-' . $n . $extension;
            while (isset($claimed[$candidate])) {
                $n++;
                $candidate = $slug . '-' . $n . $extension;
            }
            $claimed[$candidate] = true;
            $next[$slug] = $n + 1;
            $final[] = $slug . '-' . $n;
        }
        return $final;
    }

    /**
     * Build the textual patch for one cluster.
     *
     * The patch is intentionally non-applicable: it adds an
     * abstraction skeleton plus per-member hint comments so a human
     * reviewer can wire up the call sites themselves.
     *
     * @param SourceTextStore|null $store shared per-run source store; a direct
     *                                    caller that omits it gets a transient
     *                                    one (no confinement roots, no reuse)
     */
    public function buildPatch(Cluster $cluster, ?string $safeId = null, ?SourceTextStore $store = null): string
    {
        // Boundary guard for direct callers (writeTo pre-scans the whole
        // report, but buildPatch is public and embeds every member path in
        // the "# member[i] @" hints): refuse an unsafe path here too.
        foreach ($cluster->members as $member) {
            ControlText::reject($member->file, 'RefactorPatchReporter', 'member file path');
        }
        // output-019: the id rides the same public seam into three
        // stream-shaped seats — the "# … cluster" metadata row (defuseFormula
        // only spreadsheets-defuses, it never rejects bytes), the
        // "+ * … cluster {$id}" `+`-hunk line, and the "f_{$id}" fallback
        // name the member hints print. Slug::safe guards the FILENAME
        // position only; a raw LF/CR/NUL/ESC here forges patch structure
        // exactly the SEC-03 proof did with member paths. Refuse is the
        // arm, same boundary, same voice as the path loop above — and it
        // is the id itself that is refused, so a caller handing in a
        // pre-slugged $safeId cannot smuggle a forged raw id past the guard.
        ControlText::reject($cluster->id, 'RefactorPatchReporter', 'cluster id');

        $safeId ??= Slug::safe($cluster->id);
        $store    ??= new SourceTextStore();
        $unsafe   = $this->detectUnsafe($cluster, $store);
        // output-035 (S6): the `#`-comment rows are metadata and their text
        // values go through CsvReporter::defuseFormula; the `+`/`-` hunk
        // payload below (including the prefixed signature lines) is raw
        // patch structure and stays byte-faithful by the carve-out law.
        $header = "# phpdup refactor patch — cluster " . CsvReporter::defuseFormula($cluster->id) . "\n"
                . "# members: " . count($cluster->members)
                . ", impact: {$cluster->impact}, confidence: " . sprintf('%.2f', $cluster->confidence) . "\n";
        if ($unsafe !== null) {
            return $header
                 . "# *** MANUAL REVIEW REQUIRED ***\n"
                 . "# Mechanical replacement is unsafe: {$unsafe}\n"
                 . "# Use the diff/HTML reports to inspect each member, then\n"
                 . "# craft the abstraction by hand.\n";
        }
        if ($cluster->signature === null) {
            return $header . "# No signature synthesised — skip.\n";
        }

        $abstractionFile = "Refactored/{$safeId}.php";
        // output-022: the hunk's added-line count is COMPUTED from the
        // emitted payload (header + prefixed signature lines + body), so
        // multi-line signatures can no longer desync the header from the
        // bytes below it. The `+` rows are raw patch structure (see the
        // output-035 carve-out above) and stay byte-faithful.
        $added = [
            '+<?php',
            '+declare(strict_types=1);',
            '+',
            '+namespace ' . ApplyExtractor::ARTIFACT_NAMESPACE . ';',
            '+',
            '+/**',
            // O-06 (php-dup-finder-once-078): this `+` line is the dry-run
            // PREVIEW of buildFunctionFile's docblock — apply() projects the
            // id through ApplyExtractor::commentSafeText(), so the preview
            // must project through the SAME venue or the patch would lie
            // about the bytes apply writes (and a raw `*/` here would seed
            // a comment-boundary escape into the proposed file).
            '+ * Auto-generated abstraction for phpdup cluster ' . ApplyExtractor::commentSafeText($cluster->id) . '.',
            '+ * Signature inferred via anti-unification — REVIEW BEFORE MERGE.',
            '+ */',
        ];
        foreach (explode("\n", $cluster->signature) as $sigLine) {
            $added[] = '+' . $sigLine;
        }
        $added[] = '+' . '{';
        $added[] = '+    // TODO: implement using the bodies of members listed above';
        $added[] = '+' . '}';
        $patch = $header
               . "diff --git a/{$abstractionFile} b/{$abstractionFile}\n"
               . "new file mode 100644\n"
               . "--- /dev/null\n"
               . "+++ b/{$abstractionFile}\n"
               . '@@ -0,0 +1,' . count($added) . " @@\n"
               . implode("\n", $added) . "\n";

        // Per-member edit hints — output-S04 made them honest per shape:
        // each hint now prints the rewrite apply ACTUALLY lands for that
        // member (declaration body delegating with/without its return,
        // statement region replaced by the wrapped call statement, match
        // expression replaced in place), or names the refusal where apply
        // refuses the member outright (closure/arrow). The old posture
        // always claimed "replace body with: return ..." — a lie over a
        // region member (there is no body to replace) and over a refused
        // one (nothing is rewritten at all).
        $declName = FunctionNameRegistry::nameOf((string) $cluster->signature) ?? ('f_' . $cluster->id);
        foreach ($cluster->members as $i => $member) {
            $patch .= $this->memberHint($member, $declName, $i);
        }
        return $patch;
    }

    /**
     * @return string|null A short reason why the cluster cannot be
     *         auto-patched, or null when mechanical replacement is OK.
     *
     * output-043: the verdict is memoized per cluster object, so the F1b
     * gate and the fallback buildPatch share one computation (and one set
     * of member reads) instead of paying twice per flagged cluster.
     *
     * output-008 (S50): every member must be VERIFIED safe. A member whose
     * AST cannot be resolved — file unreadable, unparseable, or absent from
     * its recorded kind+span — refuses the cluster with an explicit
     * unverified reason. The old gate fail-OPENED on IO: an unreadable
     * member was skipped and its cluster waved through, and its regexes
     * missed bare `$this` escapes the hoisted function fatals on.
     */
    private function detectUnsafe(Cluster $cluster, SourceTextStore $store): ?string
    {
        $key = spl_object_id($cluster);
        if (array_key_exists($key, $this->unsafeVerdicts)) {
            return $this->unsafeVerdicts[$key];
        }
        $this->unsafeComputations++;

        $verdict = null;
        foreach ($cluster->members as $m) {
            $reason = $this->memberVerdict($m, $store);
            if ($reason !== null) {
                $verdict = $reason;
                break;
            }
        }
        return $this->unsafeVerdicts[$key] = $verdict;
    }

    /**
     * Evidence gate for the F1b branch (php-dup-finder-output-020): a
     * cluster that survived the member scan can still rest on template
     * evidence phpdup itself does not trust.
     *
     *  - Hole-coverage floor: {@see HoleCoverage::coverageLazy()} measured above
     *    {@see Config::$maxHoleCoverage} — the SAME predicate the JSON and
     *    CLI reports use to mark a cluster `re_expressed` (threshold
     *    semantics consumed from the S26 era, not re-invented). A template
     *    that is mostly holes has little shared structure left to hoist;
     *    applying it would ship a parameter shell dressed as a refactor.
     *    Default ceiling 1.0 keeps this leg inert — the knob is the
     *    operator's stance and gates reports and apply identically.
     *  - Degraded holes: {@see HoleCoverage::isDegraded()} — S26's surface
     *    built for exactly this refusal chain. A degraded hole row is a
     *    structural gap or an unverified presence claim; the apply path
     *    would bake those gaps into every rewritten member.
     *
     * @return string|null the named refusal reason for the summary, or null
     *         when the cluster's template evidence is sound enough to apply
     */
    private function evidenceRefusal(Cluster $cluster, Config $config): ?string
    {
        // Beyond the "no signature" gate the template is guaranteed non-null,
        // so the lazy read cannot answer null here; the belt mirrors the
        // consumer precedent (CliReporter, JsonReporter) rather than
        // trusting it. output-S17: coverageLazy is the shared arm — same
        // measurement, provable-zero shortcut, at-most-one tally per run.
        $coverage = HoleCoverage::coverageLazy($cluster);
        if ($coverage !== null && $coverage > $config->maxHoleCoverage) {
            return 'hole coverage ' . sprintf('%.2f', $coverage)
                 . ' exceeds max_hole_coverage ' . sprintf('%.2f', $config->maxHoleCoverage)
                 . ' — generalized template is mostly holes; apply refused';
        }
        if (HoleCoverage::isDegraded($cluster)) {
            $names = array_map(
                static fn (Hole $hole): string => CsvReporter::defuseFormula($hole->placeholder),
                HoleCoverage::degradedHoles($cluster),
            );
            return count($names) . ' of ' . count($cluster->holes)
                 . ' holes carry degraded evidence (' . implode(', ', $names)
                 . ') — hole values are structural gaps or unverified claims; apply refused';
        }
        return null;
    }

    /**
     * Verdict for one member: the trusted AST the extractor left on the
     * block when there is one, else a re-parse of the confined store bytes
     * located by the member's recorded kind+span+name. A null return means
     * VERIFIED safe — unreachable without a resolvable AST.
     */
    private function memberVerdict(Block $member, SourceTextStore $store): ?string
    {
        if ($member->ast instanceof Node) {
            return $this->astVerdict($member->ast);
        }

        $file = $member->file;
        $lines = $store->lines($file);
        if ($lines === null) {
            return 'member source unreadable — unverified, fail closed ('
                 . ($store->reason($file) ?? 'unreadable') . ')';
        }

        $stmts = $this->stmtsFor($file, $lines);
        if ($stmts === null) {
            return 'member source unparseable — unverified, fail closed'
                 . $this->textRiskSuffix($member, $lines);
        }

        // output-013: located from the one-traversal candidate index the
        // parse lane built for this content version — the node findFirst
        // would have walked the whole tree to return, answered from its
        // span bucket in walk order.
        $node = $this->locateMember($file, $member);
        if (!$node instanceof Node) {
            return 'member not found at its recorded span — unverified, fail closed'
                 . $this->textRiskSuffix($member, $lines);
        }
        return $this->astVerdict($node);
    }

    /**
     * Locate a member node the way {@see ApplyExtractor} does for
     * extraction: exact start+end line, kind, and the declared name when
     * the block records one — the gate rules on exactly the node the apply
     * path would hoist. A 'script' block matches nothing (kind table
     * default-false); writeTo()'s pre-scan refuses those before any verdict.
     */
    private function nodeIsMember(Node $node, Block $member): bool
    {
        if ($node->getStartLine() !== $member->range->start
            || $node->getEndLine() !== $member->range->end
        ) {
            return false;
        }
        if (!self::nodeMatchesKind($node, $member->kind)) {
            return false;
        }
        if ($member->name === null) {
            return true;
        }
        $name = match (true) {
            $node instanceof Node\Stmt\Function_ => $node->name->toString(),
            $node instanceof Node\Stmt\ClassMethod => $node->name->toString(),
            default => null,
        };
        return $name === $member->name;
    }

    /** Mirror of the kind table ApplyExtractor::matchesKind() locates with. */
    private static function nodeMatchesKind(Node $node, string $kind): bool
    {
        return match ($kind) {
            'function' => $node instanceof Node\Stmt\Function_,
            'method' => $node instanceof Node\Stmt\ClassMethod,
            'closure' => $node instanceof Node\Expr\Closure,
            'arrow' => $node instanceof Node\Expr\ArrowFunction,
            'if' => $node instanceof Node\Stmt\If_,
            'for' => $node instanceof Node\Stmt\For_,
            'foreach' => $node instanceof Node\Stmt\Foreach_,
            'while' => $node instanceof Node\Stmt\While_,
            'do' => $node instanceof Node\Stmt\Do_,
            'try' => $node instanceof Node\Stmt\TryCatch,
            'switch' => $node instanceof Node\Stmt\Switch_,
            'match' => $node instanceof Node\Expr\Match_,
            default => false,
        };
    }

    /**
     * Walk one member node for hazards; the verdict is the first risk in
     * UNSAFE_REASONS order. The member's own declaration is not a hazard:
     * a method IS the hoisted unit, so only NESTED closures/arrows and
     * jumps that outrun their enclosing construct are refused.
     */
    private function astVerdict(Node $root): ?string
    {
        /** @var array<string,true> $risks */
        $risks = [];
        // output-S04: only a STATEMENT-region root makes a hoisted `return`
        // a hazard — a declaration member's body returns THROUGH its own
        // signature and the delegating clone answers it honestly, and a
        // match is expression-addressed (its arms never hold a Return_).
        $returnCounts = $root instanceof Node\Stmt\If_ || $root instanceof Node\Stmt\For_
            || $root instanceof Node\Stmt\Foreach_ || $root instanceof Node\Stmt\While_
            || $root instanceof Node\Stmt\Do_ || $root instanceof Node\Stmt\TryCatch
            || $root instanceof Node\Stmt\Switch_;
        $this->scanMember($root, $risks, 0, 0, true, $returnCounts);
        // O-03 (php-dup-finder-output-003): the gate floor of the write-back
        // leg — the same venue the extractor's door calls (two floors, one
        // verdict). Region-local by necessity: the reporter verifies one
        // member node at a time and never walks the enclosing scope; the
        // outside-reference face is refused at the door instead.
        if ($returnCounts && ApplyExtractor::regionColdRebindName($root) !== null) {
            $risks['writeback'] = true;
        }
        foreach (self::UNSAFE_REASONS as $key => $reason) {
            if (isset($risks[$key])) {
                return $reason;
            }
        }
        return null;
    }

    /**
     * Single collecting walk (PatternRecognizer's getSubNodeNames() idiom —
     * pre-order, allocation-free).
     *
     * @param array<string,true> $risks
     */
    private function scanMember(?Node $node, array &$risks, int $breakDepth, int $continueDepth, bool $isRoot = false, bool $returnCounts = false): void
    {
        if ($node === null) {
            return;
        }

        if ($node instanceof Node\Expr\Variable && $node->name === 'this') {
            $risks['this'] = true;
        } elseif ($node instanceof Node\Name && $node->isSpecialClassName()) {
            $risks['class'] = true;
        } elseif ($node instanceof Node\Expr\Yield_ || $node instanceof Node\Expr\YieldFrom) {
            $risks['yield'] = true;
        } elseif (!$isRoot && ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction)) {
            $risks['closure'] = true;
        } elseif ($node instanceof Node\Stmt\Static_) {
            $risks['static'] = true;
        } elseif ($node instanceof Node\Stmt\Global_) {
            $risks['global'] = true;
        }

        // output-S04 (php-dup-finder-output-004): a `return` reached from a
        // statement-region root hands control and a value to the enclosing
        // function; the wrapped call statement at the member site swallows
        // both. Nested declarations scope it out below — their returns
        // answer their OWN scope and ride the hoist untouched.
        if ($returnCounts && $node instanceof Node\Stmt\Return_) {
            $risks['return'] = true;
        }

        if (($node instanceof Node\Arg || $node instanceof Node\Param
                || $node instanceof Node\ClosureUse || $node instanceof Node\Stmt\Foreach_
                || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
                || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction)
            && $node->byRef === true
        ) {
            $risks['byref'] = true;
        }

        // output-S04 byref legs, the roster's two holes: an `$a = &$b`
        // assignment (AssignRef IS a reference — php-parser v5 carries no
        // byRef flag on it) and a by-ref array/list item (`list($x, &$y)
        // = ...`). Both rebind through the hoist's parameter copy at
        // landing, so the caller-visible write dies silently. The gaps
        // were live for the whole function/method family since the AST
        // gate shipped — the plan's consolidation grep names them.
        if ($node instanceof Node\Expr\AssignRef
            || ($node instanceof Node\ArrayItem && $node->byRef === true)
        ) {
            $risks['byref'] = true;
        }

        if ($node instanceof Node\Stmt\Break_) {
            $level = $this->jumpLevel($node->num);
            if ($level === null || $level > $breakDepth) {
                $risks['escape'] = true;
            }
        } elseif ($node instanceof Node\Stmt\Continue_) {
            $level = $this->jumpLevel($node->num);
            if ($level === null || $level > $continueDepth) {
                $risks['escape'] = true;
            }
        }

        if ($node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_
        ) {
            $breakDepth++;
            $continueDepth++;
        } elseif ($node instanceof Node\Stmt\Switch_) {
            // Switch catches break but not continue.
            $breakDepth++;
        } elseif ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction
        ) {
            // A jump can never cross a function boundary.
            $breakDepth = 0;
            $continueDepth = 0;
        }

        // Crossing a declaration boundary ends a region return's reach: a
        // return inside a nested function/closure answers THAT scope.
        $childReturnCounts = $returnCounts
            && !($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
                || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction);

        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                $this->scanMember($sub, $risks, $breakDepth, $continueDepth, false, $childReturnCounts);
                continue;
            }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node) {
                        $this->scanMember($item, $risks, $breakDepth, $continueDepth, false, $childReturnCounts);
                    }
                }
            }
        }
    }

    /**
     * Level a break/continue targets: plain jump is level 1, a literal is
     * its own level, a dynamic `break($n)` is unresolvable (null) and fails
     * closed as an escape.
     */
    private function jumpLevel(?Node\Expr $num): ?int
    {
        if ($num === null) {
            return 1;
        }
        if ($num instanceof Node\Scalar\Int_) {
            return max(1, $num->value);
        }
        return null;
    }

    /**
     * Number of detectUnsafe verdicts actually computed (memo hits do not
     * count). Public as the pin surface for the output-043 counter test.
     */
    public function detectUnsafeComputations(): int
    {
        return $this->unsafeComputations;
    }

    /**
     * output-013 pin surface: number of whole-file re-parses the located-node
     * verdict lane actually performed (content-keyed cache hits excluded).
     * The per-file law this pins: parses == distinct content versions of the
     * files whose members ran the lane, never member count.
     */
    public function parseComputations(): int
    {
        return $this->parseComputations;
    }

    /**
     * Render the edit hint for one cluster member — the words the dry-run
     * patch gives the human for THIS member's shape.
     *
     * M4/003 name purity survives the honesty split: every call-shape hint
     * is emitted through {@see ApplyExtractor::qualifiedCallName()}, the
     * SAME name builder the applied call node is built from, so hint and
     * rewritten site are byte-identical by construction. output-S04 fixed
     * the SHAPE each hint describes: applied regions hint the wrapped call
     * statement (no "body", no phantom "return"), a `: void` declaration
     * hints the body without its return, and refused members (closure/
     * arrow — no declaration to delegate through) hint the refusal instead
     * of a body replacement that never lands.
     *
     * @param string $funcName the declared abstraction's name for THIS
     *                         cluster, resolved from the same signature
     *                         the patch body emits (M4 parity).
     */
    private function memberHint(Block $member, string $funcName, int $idx): string
    {
        // Metadata hint row (output-035): the member path is scanned text —
        // defused; the range digits are structural.
        $loc = CsvReporter::defuseFormula($member->file) . ":{$member->range->start}-{$member->range->end}";

        // The call exactly as ApplyExtractor lands it (qualified name + a
        // '(...)' stand-in argument list, the shape S03's pin kept).
        $call = ApplyExtractor::qualifiedCallName($funcName) . '(...)';

        $verb = match (true) {
            // Refused at the extractor door (output-002/S46): replacing a
            // callable DEFINITION with an immediate call would run the
            // abstraction where the callable stands and bind its result —
            // a silent semantic change, so apply refuses and the hint says
            // so instead of promising a rewrite (php-dup-finder-output-004
            // honesty law).
            $member->kind === 'closure', $member->kind === 'arrow' =>
                '#   apply refused: a ' . $member->kind . ' member has no declaration to delegate through — '
                . 'wrap a named abstraction and point the callable at it by hand',
            // Statement regions (the output-S04 implemented arm): apply
            // hands the slot the wrapped call STATEMENT — the region's
            // bytes vanish, the call's value is discarded.
            in_array($member->kind, ['if', 'for', 'foreach', 'while', 'do', 'try', 'switch'], true) =>
                '#   replace the ' . $member->kind . ' region with the call statement: ' . $call . ';',
            // match is expression-addressed: the call REPLACES the arms
            // value in place, so no statement-shape words belong here.
            $member->kind === 'match' =>
                '#   replace the match expression in place with: ' . $call,
            // Declarations keep the M4 body wording; a `: void` one
            // delegates WITHOUT a return (S46's clone branches on
            // returnsVoid, and the hint follows the same fact when the
            // member's AST is loaded).
            default => '#   replace body with: '
                . (self::memberDeclaresVoid($member) ? '' : 'return ') . $call . ';',
        };

        return "\n# member[{$idx}] @ {$loc}\n" . $verb . "\n";
    }

    /** S46's clone fact, read off the member when its AST is loaded. */
    private static function memberDeclaresVoid(Block $member): bool
    {
        $ast = $member->ast;
        if (!$ast instanceof Node\Stmt\Function_ && !$ast instanceof Node\Stmt\ClassMethod) {
            return false;
        }
        $type = $ast->returnType;
        return $type instanceof Node\Identifier && 0 === strcasecmp($type->name, 'void');
    }

    /**
     * Lazily parse a confined file's store bytes, memoized per reporter and
     * per file CONTENT VERSION (one parse per version even for multi-member
     * clusters). The bytes are always the store's — output-016's single-read
     * path keeps its promise: this class opens no file, so symlink
     * confinement governs every read.
     *
     * output-013: the cache entry holds the store's lines array itself as
     * the version token. The store mints a fresh array per read and never
     * mutates a served array in place, so the fast hit below is a pointer
     * check — within one generation every member of the file after the
     * first costs no implode, no byte compare, no walk. When the served
     * array differs the lane falls back to the ORIGINAL byte law (imploded
     * string equality) before re-parsing, so a same-path same-bytes re-read
     * stays a hit exactly as pre-013; only genuinely changed bytes pay a
     * parse. That parse also builds the file's one-traversal candidate
     * index ({@see self::collectCandidates()}) answering every later member
     * of the file without another whole-tree walk.
     *
     * @param list<string> $lines
     * @return ?list<Node\Stmt> null when the source does not parse
     */
    private function stmtsFor(string $file, array $lines): ?array
    {
        $cached = $this->memberParseCache[$file] ?? null;
        if ($cached !== null && $cached[0] === $lines) {
            return $cached[1];
        }
        if ($cached !== null && implode("\n", $cached[0]) === implode("\n", $lines)) {
            // Same bytes under a freshly minted array: re-bind the version
            // token to the current generation, keep the parsed tree and its
            // index — the pre-013 string hit, still without a re-parse.
            $this->memberParseCache[$file] = [$lines, $cached[1]];
            return $cached[1];
        }
        $stmts = (new AstParser())->parseCode(implode("\n", $lines));
        $this->parseComputations++;
        $this->memberParseCache[$file] = [$lines, $stmts];
        $this->memberCandidateIndex[$file] = $stmts === null ? [] : $this->collectCandidates($stmts);
        return $stmts;
    }

    /**
     * output-013: the ONE whole-tree walk each file version pays. Bucket
     * every node the kind table can match at all, keyed by its exact
     * start:end span, in NodeFinder visit (pre-)order — the same order the
     * per-member findFirst walks used to run. Member lookup then scans only
     * its own span's bucket, so k members of one file share one traversal
     * instead of k of them.
     *
     * @param list<Node\Stmt> $stmts
     * @return array<string,list<Node>> span "start:end" => candidates in walk order
     */
    private function collectCandidates(array $stmts): array
    {
        $nodes = (new NodeFinder())->find($stmts, static fn (Node $n): bool => self::nodeIsCandidateKind($n));
        $index = [];
        foreach ($nodes as $node) {
            $index[$node->getStartLine() . ':' . $node->getEndLine()][] = $node;
        }
        return $index;
    }

    /**
     * output-013: answer one member from the candidate index — the node the
     * old per-member findFirst returned. The bucket is scanned in walk order
     * under the UNCHANGED {@see self::nodeIsMember()} predicate, and nodes
     * outside the member's exact span are never touched, so the located
     * node (and every verdict derived from it) is byte-identical to the
     * whole-tree walk it replaces.
     */
    private function locateMember(string $file, Block $member): ?Node
    {
        $bucket = $this->memberCandidateIndex[$file][$member->range->start . ':' . $member->range->end] ?? [];
        foreach ($bucket as $node) {
            if ($this->nodeIsMember($node, $member)) {
                return $node;
            }
        }
        return null;
    }

    /**
     * Any node the {@see self::nodeMatchesKind()} table can match at all —
     * the candidate screen for the one-traversal index (output-013). The
     * class list mirrors that table exactly: a node class in neither list
     * answers no member and never enters a bucket.
     */
    private static function nodeIsCandidateKind(Node $node): bool
    {
        return $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure
            || $node instanceof Node\Expr\ArrowFunction
            || $node instanceof Node\Stmt\If_
            || $node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\Do_
            || $node instanceof Node\Stmt\TryCatch
            || $node instanceof Node\Stmt\Switch_
            || $node instanceof Node\Expr\Match_;
    }

    /**
     * Demoted text heuristics (output-008): they can no longer CLEAR a
     * member — every verdict that reaches them has already failed closed.
     * They survive only to name what the unresolvable bytes LOOK like they
     * contain, so a reviewer sees why the span smells hazardous. The range
     * slicing is the old memberSource() (output-016 provenance: this was
     * once a third uncached whole-file reader; it now rides store lines).
     *
     * @param list<string> $lines
     */
    private function textRiskSuffix(Block $member, array $lines): string
    {
        $start = max(0, $member->range->start - 1);
        $end   = min(count($lines), $member->range->end);
        $src = implode("\n", array_slice($lines, $start, $end - $start));

        $suspects = [];
        if (str_contains($src, '$this->')) {
            $suspects[] = '$this->';
        }
        if (preg_match('/\b(self|static|parent)::/', $src) === 1) {
            $suspects[] = 'self::/static::/parent::';
        }
        if (str_contains($src, 'yield')) {
            $suspects[] = 'yield';
        }
        if (preg_match('/\bfunction\s*\(/', $src) === 1) {
            $suspects[] = 'closure';
        }
        if ($suspects === []) {
            return '';
        }
        return ' (text scan names ' . implode(', ', $suspects)
             . ' — heuristic, unverified)';
    }
}
