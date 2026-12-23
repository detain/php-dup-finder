<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use Phpdup\Cli\SignalHandler;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Reporting\ReportWriteException;
use Phpdup\Reporting\Slug;
use Phpdup\Reporting\WritesReportFile;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\AtomicWriteResult;
use Phpdup\Util\ControlText;
use Phpdup\Util\PathCanonical;

/**
 * Extracts a refactored function from a cluster and rewrites member call sites.
 *
 * For each cluster:
 *   1. Builds the function body by replacing hole positions in the generalized
 *      AST with parameter variables.
 *   2. Writes the function to {$outDir}/Refactored/{clusterId}.php
 *   3. For each file holding members: one read, one parse, every member of
 *      that file located by node identity in the SAME tree, all replacements
 *      applied in one traversal, one prettyPrint, one write.
 *
 * output-004 (half A) law: the whole cluster is PLANNED (read, parsed,
 * located, rewritten in memory, count-verified) before a single byte is
 * written. A member that cannot be located — missing file, unreadable file,
 * unparseable file, stale span, two members on one node — refuses the
 * cluster loudly with zero files touched, mirroring the item 1.3
 * script-refusal posture. The old loop re-read and re-parsed each member's
 * file AFTER writing the previous member's rewrite, so every member past
 * the first in a shared file searched its original line spans in reshaped
 * text and silently applied to nothing — silent partial application, the
 * exact failure this restructure kills. IO failures are never swallowed:
 * every read/write carries a real diagnostic.
 *
 * output-004 (half B): the write window is a TRANSACTION. Every path it
 * can change — the function artifact and each member file — is
 * snapshotted BEFORE its first byte, every landing is read back and
 * byte-compared against the plan, and any window failure (refused write,
 * landing that does not match, un-readable landing) restores the
 * snapshots byte-for-byte, removes artifacts and directories the window
 * itself created, and only then lets the loud failure leave. A cluster
 * whose rewrite the extractor cannot vouch for never exists half on
 * disk, and the returned member-file list — the RefactorPatchReporter's
 * Applied tally — contains exactly the files verified on disk.
 *
 * output-005: the holes ride that plan HONESTLY now. setNodeAtPath()
 * places a terminal (property, index) pair ON the slot its path names
 * instead of descending one level into the statement being replaced; it
 * is property-aware (the old name-blind first-array-subnode walk could
 * not tell TryCatch's `stmts` from its `catches`, nor For's `init` from
 * its `cond`); and every miss class — unknown property, stale index,
 * bare-int key, descent through null — throws PlacementMiss instead of
 * returning silently, so an unreplaced hole can no longer vanish into a
 * written body. A bare expression landing in a statement slot is wrapped
 * into a full Stmt\Expression (the probe body `if ($s) { $knob }` has no
 * terminator and fails `php -l`). Body extraction failures refuse the
 * cluster rather than printing comment stubs into production files, and
 * no planned buffer reaches the write window until it has re-parsed.
 *
 * output-003: the redirect the member gets is FULLY QUALIFIED —
 * `\Refactored\{fn}()` — never the qualified-relative `Refactored\{fn}`
 * the old node emitted, which PHP resolved against the CALLING file's
 * namespace (a namespaced member fatalled on <MemberNs>\Refactored\fn,
 * and the emitted hint already said `\Refactored\`, so hint and applied
 * bytes disagreed). One static builder, qualifiedCallName(), is the
 * single source both hint and call node pass through. And an extracted
 * abstraction required by nobody is dead weight: the write window now
 * also lands a deterministic bootstrap stub (BOOTSTRAP_FILE beside the
 * artifacts) that requires every generated abstraction file, so the
 * tree has a documented load story the rewritten members actually
 * resolve through.
 *
 * output-002 (S46): the member rewrite now KEEPS the declaration and
 * replaces only its BODY. A Function_/ClassMethod member is cloned
 * (name, parameters, return type, visibility all ride through), and its
 * statement list becomes the single delegating call — `return
 * \Refactored\{fn}(...)` normally, a bare `Stmt\Expression` when the
 * member declares `: void` (a void contract may not return the
 * abstraction's value). The old shape returned a bare `Stmt\Return_` to
 * stand in for the WHOLE declaration node, so replaceNodesInStmts
 * deleted it: class bodies gained an illegal top-level `return` (php
 * -l: unexpected token "return"), and a file-scope function's
 * include-time top-level return erased the function external callers
 * still addressed plus every declaration behind it in the same file —
 * delete-and-orphan, not extract-and-redirect. The dry-run hint always
 * said "replace body with: return \Refactored\fn(...)" (the
 * RefactorPatchReporter memberHint); the applied bytes now honour it.
 * A Closure/arrow member has no declaration to keep — the only node-
 * local rewrite for it swaps the callable value for the result of an
 * immediate call at the definition site — so such clusters are refused
 * up front, in the same loud zero-write posture as the script
 * refusal; a method whose declaration carries no body at all
 * (abstract/interface) is refused at collection, before any member
 * replacement is built.
 *
 * output-001 (S45): the delegating call now passes each member's OWN
 * observed expressions, in the argument order the emitted signature
 * declares. The first life of buildCallReplacement passed the hole
 * PARAMETER NAMES as call-site arguments — Variable('$threshold') at a
 * position where the member scope never defines it, so every rewritten
 * call site was live undefined-variable code. It also walked the holes
 * in creation order while SignatureBuilder reorders the parameter list
 * (required holes in hole order, optional_block knobs appended last),
 * quietly binding value to wrong parameter whenever creation order
 * differed from declaration order — silent data corruption. Optional
 * knobs emitted a literal `0`, an argument not even the deprecated
 * php-parser v5 scalar class stands behind honestly, and every member
 * received identical arguments because no member index reached the
 * builder. The call is now built from the canonical parameter order:
 * for each required hole, the re-parsed observedValues[member] row
 * (a row that reads back as a constant fetch of anything other than
 * true/false/null REFUSES the cluster: such a name is either a defined
 * constant — whose VALUE a rewrite to its name string would silently
 * corrupt — or a class/registry name that fatals if fetched; neither
 * can be carried honestly); for each optional hole,
 * `true`/`false` keyed on whether this member actually carried the
 * segment (Hole::MISSING, the S27 canonical absence row). A required
 * hole whose row for THIS member is missing, does not re-parse to
 * one expression, or reads as an unresolvable constant fetch, refuses
 * the cluster in the loud zero-write taxonomy — an argument is never
 * invented and a defined constant is never passed as its own name.
 *
 * output-S01 (php-dup-finder-output-001, the body half — S45 fixed the
 * call-site half): the optional_block hole now GATES its segment instead
 * of deleting it. The substitution used to place a bare knob read wherever
 * the template carried the segment, so the artifact body held
 * `$includeFee;` — the increment statement was silently gone, and every
 * member, whichever way its true/false knob went, lost the behavior (the
 * seed even passed `true`). The substitution now hands the statement slot a
 * conditional STATEMENT carrying the original node: `if ($includeFee) {
 * $fee = $fee + 1; }` — {@see optionalGate()} builds it from the slot
 * content it is about to replace. An optional hole whose slot cannot carry
 * a gated statement (not a statement — an expression or an empty slot)
 * refuses the cluster loudly and zero-write through
 * {@see OptionalBlockApplyRefusal}, the named sibling of
 * ClassKindApplyRefusal; from the apply surface it rides the summary
 * `Skipped:` spine. The data was honest (S27 absence rows, S45 knob
 * arguments): only the rewrite was not, so holes are NOT "fixed" by
 * marking them degraded in AntiUnifier.
 *
 * output-S04 (php-dup-finder-output-004, -007 — the ruled arm): the
 * statement-region apply pipeline is the IMPLEMENTED posture, not a
 * refusal. The once-S02 seam in {@see buildCallReplacement()} hands a
 * statement-slot region its wrapped call statement (`Stmt\Expression`), so
 * php-parser's `Trying to replace statement` fault never arises on the
 * supported path — a clean `kinds=if,if` cluster lands a correct rewrite
 * and both trees answer identically (pinned end-to-end in
 * tests/Integration/ApplyExtractionTest.php). The refusal vocabulary stays
 * as the door's floor for the residue: {@see RegionKindApplyRefusal}
 * refuses at collection, zero-write, a region whose hoisted body returns
 * to the enclosing scope (the wrapped call statement would swallow the
 * value AND the early exit — the finding's `return $trace;` / "Applied: 1"
 * counterfactual) or binds a reference across the region edge (the by-ref
 * rebinds through the artifact parameter copy and the caller-visible write
 * dies). RefactorPatchReporter's UNSAFE gate refuses the same shapes at
 * the CLI surface (`return` joins the roster; the byref leg now covers
 * AssignRef and ArrayItem->$byRef — gaps live for the whole function/
 * method family since the AST gate shipped). Read the backing
 * narrowly: this floor protects a direct apply() caller against
 * exactly the two dishonest trees it names — a region whose hoisted
 * body returns to the enclosing scope, and a region binding a
 * reference across its edge — and only on the statement kinds the
 * door screens (REGION_STATEMENT_KINDS). It backs nothing wider: the
 * writeback and $this refusals ride their own door legs (O-03, O-05),
 * and the gate's remaining roster legs (class-bound, yield, static
 * locals, global, escape, and the byref face of whole declarations)
 * are refused at the CLI surface alone — widening this floor was
 * reviewed and rejected as O-01/O-05 scope, so a caller that bypasses
 * the gate bypasses those screens with it.
 *
 * output-S49b (php-dup-finder-output-006, joint landing with S49a): the
 * promoted shared formals reach the code. The planning walk became TWO
 * phases — read/parse/locate (and hydrate unloaded member ASTs from the
 * located declaration nodes, so promotion runs on loaded evidence at the
 * apply venue, never on null) across every member file first; then the
 * cluster-level promotion set, derived ONCE through the same
 * {@see SignatureBuilder::renderedHoleVars()} reserved set the signature
 * renderer used, so declared parameters and call-site arguments agree by
 * construction: artifact params = promoted + required holes + optional
 * knobs, call args = the member's own promoted locals (in scope — S46
 * keeps the declaration) + observed rows + knobs. Consequence disclosed:
 * cross-file refusal ORDER shifted — every locate-class diagnostic of
 * every file now precedes every replacement-build diagnostic (within one
 * file the old order is byte-identical).
 *
 * output-010 (S52) / output-S05: the WRITE side is confined at the entry
 * AND at every landing. The apply directory is absolutized before
 * anything derives from it — the finding's redirect hazard is exactly the
 * relative `refactored` resolved against a mutable CWD. The link refusal
 * is a PER-COMPONENT walk (output-S05): the planted leaf is the S52
 * shape, the planted DIRECTORY ancestor (project/sneaky/target.php —
 * leaf is_link false, realpath escaping) is the output-005 vector, and
 * the same walk re-runs immediately before each landing's atomic publish
 * so a swap between the plan and the write door is refused at the door
 * (the finding's TOCTOU leg). When the caller passes EXPLICITLY
 * CONFIGURED write roots (constructor — production threads the
 * absolutized apply directory plus the scan roots from the ReportStage
 * site, the leg Command.php's once-S29 comment named and never landed),
 * every confined path must also sit lexically inside at least one root;
 * a root that exists but is not a directory refuses construction
 * fail-closed, while a not-yet-created root admits the window's own
 * fresh tree. Roots-less library mode stays the S38-pinned
 * unconstrained-by-design posture for containment, but it still gets the
 * per-component link refusals: no mode writes through a link, leaf or
 * ancestor. The files this window GENERATES (artifact, bootstrap stub)
 * land chmod'ed to
 * GENERATED_FILE_MODE (0644, the cache-family measured mode). The once-S04
 * backups are NOT generated files: they carry the user's own bytes, so
 * each one inherits its source member's mode instead of the generated one
 * (once-S33 / php-dup-finder-once-057 — a 0600 source must not leave a
 * group-readable 0644 undo behind inside the 0775 target dir). Member
 * files keep the mode they arrived with: until once-S32 that meant a
 * literal in-place rewrite, and the atomic tmp+rename landing now
 * re-applies the arrived permission bits across the replace, so the
 * promise (and the S52 member-mode leg) survives the change of venue.
 * Defended at entry
 * only: a mid-window ancestor symlink swap is
 * not detectable through the portable write API — the byte-verify
 * proves content, not location — and the durable scan-side follow-up
 * lives at the scanner (see the S52 report's honest IS/IS-NOT matrix).
 *
 * once-S04 (php-dup-finder-once-004 safety closure): the armed window
 * now owns three more honest arms, all riding the existing spine.
 * BACKUP-BEFORE-WRITE — every member file's exact original bytes land
 * under {$outDir}/backup/ (BACKUP_SUBDIR, name BACKUP_SUFFIX) as the
 * window's FIRST writes, so a successful apply leaves a durable undo
 * the user can read back long after the transaction closed; an
 * existing backup target is refused, never overwritten (the earliest
 * original is the evidence), and a rolled-back window removes every
 * backup it created. once-S32 (php-dup-finder-once-056) made that
 * refusal speak its way out and made the window place every landing
 * atomically (the tmp+rename venue method, local paths): a SIGKILL at
 * any point leaves each member whole — old or new, never torn — and
 * the rerun resumes through the evidence: the backup is the SOLE
 * restore oracle (no separate completion marker exists), copy it back
 * over its member, remove it to re-baseline, apply again.
 * DIRTY PRE-WINDOW RE-CHECK — the snapshot leg
 * RE-READS each planned member file and demands it still match the
 * bytes the plan took: a file that changed or became unreadable
 * between planning and the window means the target tree is dirty
 * against the recorded plan, and the whole cluster is refused loudly
 * before the first byte (this narrows the scan→apply race to
 * plan→window). POST-WRITE `php -l` GATE — after the byte-verify and
 * still inside the window, every path the window generated or rewrote
 * (member files, artifact, stub — not the backups, which carry the
 * user's own original bytes) runs through a real `php -l` child
 * process; a refusal aborts the window from the inside, the rollback
 * restores the tree byte-for-byte, and the loud failure names the
 * buffer and the linter's own diagnostic. The re-parse guard is
 * php-parser-shaped; this gate is the interpreter-shaped belt the
 * finding's bare-return/stub class demanded (php-parser accepts some
 * text `php -l` refuses — the documented abstract-method divergence
 * S46 names at collection). The dormancy doctrine is unchanged: the
 * window still opens only for callers that pass dryRun:false through
 * the shell gate, and the CLI refuses armed runs on a git-dirty work
 * tree BEFORE any analysis (see Command's apply gate).
 */
final class ApplyExtractor
{
    use WritesReportFile;

    /**
     * The one home of the generated abstraction namespace. The artifact's
     * `namespace` line, the members' fully qualified call, the reporter's
     * hint, and the bootstrap stub's directory all derive from this.
     */
    public const ARTIFACT_NAMESPACE = 'Refactored';

    /**
     * Deterministic bootstrap stub the write window lands beside the
     * artifacts; requiring it loads every generated abstraction.
     */
    public const BOOTSTRAP_FILE = '_autoload.php';

    /**
     * output-010 (S52): the measured mode every file THIS window generates
     * lands on — the cache family's committed posture (the relocated
     * dir-trust trio asserts the 0700/0600 siblings through
     * substr(sprintf('%o', ...))). Public so the confinement pins can
     * assert against the same constant, not a re-spelled literal.
     */
    public const GENERATED_FILE_MODE = 0o644;

    /**
     * once-S04 (php-dup-finder-once-004): the directory under the apply
     * root where the window lands the durable pre-write originals of every
     * member file it rewrites. Deliberately a SIBLING of
     * {@see ARTIFACT_NAMESPACE}, never inside it: the bootstrap stub globs
     * `Refactored/*.php` and must never require the user's originals back
     * into the generated namespace.
     */
    public const BACKUP_SUBDIR = 'backup';

    /**
     * once-S04: backup files carry the ORIGINAL member bytes under a
     * suffix that keeps them out of every `*.php` glob (scanner, stub,
     * lint census) while staying human-readable next to their source name.
     */
    public const BACKUP_SUFFIX = '.orig';

    /** once-S04: wall deadline for one post-write `php -l` child (seconds). */
    private const LINT_TIMEOUT_S = 30.0;

    /**
     * The superglobals — ALL NINE names PHP binds in EVERY scope without a
     * `global` statement ($_GET $_POST $_SERVER $_COOKIE $_SESSION $_FILES
     * $_REQUEST $_ENV $GLOBALS), each admitted on the SAME one-line
     * adjudication: the engine binds them, so they are never free — a
     * hoisted body reading one reads the same thing it read in the member,
     * $GLOBALS included (the legitimate always-bound global-read posture)
     * and $_REQUEST unconditionally like its siblings (output-S03 fix1,
     * r1-m1). `$this` is likewise beside the roster, but it is NOT a
     * tolerated leg: wherever no enclosing frame binds an object, the walk
     * records it as the '$this' free token and
     * planRewrites answers that token with the named sibling
     * {@see ThisContextApplyRefusal} — the engine binds `$this` only to a
     * method call, while buildFunctionFile emits a plain namespace-level
     * function (O-05, closing the output-005 "context binding" fiction).
     */
    private const ARTIFACT_SUPER_GLOBALS = [
        '_GET', '_POST', '_SERVER', '_COOKIE', '_SESSION', '_FILES', '_REQUEST', '_ENV', 'GLOBALS',
    ];

    /**
     * once-S67 (php-dup-finder-once-137): write-window boundary rendezvous
     * seam for the signal-interrupt pins — invoked with the boundary label
     * at every check BEFORE the flag is read. Production never arms it
     * (null ⇒ zero effect); the forked repro test pauses the window at one
     * named boundary so the test parent can deliver its SIGINT presses
     * deterministically, with no sleep racing any deadline.
     */
    private static ?\Closure $windowBoundaryProbe = null;

    /** @internal once-S67 test rendezvous seam; null disarms. */
    public static function setWindowBoundaryProbe(?\Closure $probe): void
    {
        self::$windowBoundaryProbe = $probe;
    }

    private readonly Standard $printer;

    /**
     * once-S75 (php-dup-finder-once-148): reprint printers keyed by
     * newline class, built on demand. A member rewrite must not
     * LF-flatten a CRLF-authored source, and php-parser's printer takes
     * its structural newline as a construction option — one instance per
     * EOL class the run actually meets.
     *
     * @var array<string, Standard> "\n"/"\r\n" => reprint printer
     */
    private array $eolPrinters = [];

    /**
     * output-010 (S52) / output-S05: the configured confinement roots —
     * every directory a write of this run is admitted to land inside.
     * Each entry is absolutized and lexically normalized (the
     * once-044 separator fold, then `.`/`..` collapse) and stored with
     * exactly one trailing separator so prefix comparison is
     * boundary-safe, including the filesystem-root edge case
     * ('/' folds to '/' and the rtrim feeds the same '/'). The EMPTY
     * set is library mode (rooted-SourceTextStore doctrine: roots-less
     * mode proceeds without containment BY DESIGN — only roots make
     * containment decidable; the per-component link walk is not
     * decidable-from-roots and therefore runs in every mode,
     * output-S05).
     *
     * @var list<string>
     */
    private readonly array $confinementRoots;

    /**
     * @param string|null $writeRoot output-010 (S52): an explicitly
     *                               configured directory every write must
     *                               land inside ('never CWD-default'). A
     *                               root that EXISTS but does not resolve
     *                               to a directory refuses construction —
     *                               fail-closed, the loud alternative is
     *                               silently refusing every write later.
     *                               A root that does not exist yet is
     *                               admitted: output-S05 armed the
     *                               parameter in production, where the
     *                               apply directory is typically created
     *                               BY the window itself, and the lexical
     *                               containment of a fresh tree under its
     *                               declared root is decidable without a
     *                               realpath (the per-component link walk
     *                               is what keeps the lexical and real
     *                               forms agreeing).
     * @param list<string> $additionalWriteRoots output-S05: the rest of
     *                               the declared region set — production
     *                               feeds the scan roots here, so member
     *                               rewrites land inside the scanned tree
     *                               while the generated/backup trees land
     *                               inside $writeRoot (a path is confined
     *                               if it sits lexically under ANY root;
     *                               no root is ever CWD-defaulted). Null
     *                               and empty keeps the committed library
     *                               posture: link refusals only, no root
     *                               containment (the wiring landed at the
     *                               RefactorPatchReporter site in
     *                               ReportStage — the leg the once-S29
     *                               comment in src/Cli/Command.php names
     *                               as 'threading the root itself from
     *                               Config', delivered as the plain
     *                               parameter instead).
     */
    public function __construct(?string $writeRoot = null, array $additionalWriteRoots = [])
    {
        $this->printer = new Standard();
        $roots = $writeRoot === null ? [] : [$writeRoot];
        foreach ($additionalWriteRoots as $root) {
            if (!is_string($root) || $root === '') {
                throw new \InvalidArgumentException(
                    'ApplyExtractor: refusing to operate — every additional write root must be a non-empty string (fail-closed).',
                );
            }
            $roots[] = $root;
        }
        $normalized = [];
        foreach ($roots as $root) {
            // exists-but-not-a-directory is the fail-closed shape; a
            // missing root is the window's own fresh tree (see ctor doc).
            if (file_exists($root) && !is_dir($root)) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing to operate — the configured write root %s does not resolve to a directory; every write would be refused (fail-closed).',
                    $root,
                ));
            }
            $normalized[] = self::normalizeConfinementRoot($root);
        }
        // A fold-duplicate ('/x' vs '/x/', '/x' vs '/x/') must not
        // double-list; unique keeps the refusal grammar terse.
        $this->confinementRoots = array_values(array_unique($normalized));
    }

    /**
     * Extract the refactored function and rewrite member call sites.
     *
     * Item 1.3 law: a cluster carrying any 'script' member is refused
     * BEFORE any file is written — a synthetic fold has no parse-tree
     * position to rewrite and no call sites to redirect; silent partial
     * application is the failure class this prevents.
     *
     * output-004 (half B): on success every returned path was rewritten
     * AND read back byte-for-byte inside the write-window transaction.
     *
     * @return list<string> member file paths rewritten and verified
     */
    public function apply(Cluster $cluster, string $outDir): array
    {
        // output-010 (S52): write-side confinement FIRST — the plan's
        // 'entry' word. Nothing is trusted to reach the window until the
        // apply directory is absolutized and both it and every member
        // target are proven plain (or absent) and, under a configured
        // root, proven inside it. Every refusal here is zero-write.
        $outDir = $this->confineWriteTargets($cluster, $outDir);

        foreach ($cluster->members as $member) {
            if ($member->kind === ApplyRefusal::SCRIPT_KIND) {
                throw ScriptKindApplyRefusal::forCluster($cluster, 'ApplyExtractor::apply()');
            }
            // Item 1.2 law (window twin of the script guard): a synthetic
            // statement cut is not an extractable unit either — refuse
            // BEFORE any file is written, zero partial application.
            if ($member->kind === \Phpdup\Extraction\BlockExtractor::WINDOW_KIND) {
                throw WindowApplyRefusal::forCluster($cluster, 'ApplyExtractor::apply()');
            }
            // Item 2.1 law (fragment twin): a mined statement run is a
            // detection device across declaration boundaries, not an
            // extractable unit in v1 — same zero-write pre-refusal.
            if ($member->kind === \Phpdup\Extraction\BlockExtractor::FRAGMENT_KIND) {
                throw FragmentApplyRefusal::forCluster($cluster, 'ApplyExtractor::apply()');
            }
            // Item 2.3 law (class-shape twin of the posture above): a
            // class cluster's honest refactor is a hierarchy rewrite
            // (pull-up / template-method), not single-function
            // extraction — same zero-write pre-refusal, signatures and
            // the class_shape table stay evidence.
            if ($member->kind === \Phpdup\Extraction\BlockExtractor::CLASS_KIND) {
                throw ClassKindApplyRefusal::forCluster($cluster, 'ApplyExtractor::apply()');
            }
            // Item 7.2b law (html-script twin of the posture above): a
            // template-window fold mixes raw markup with PHP statements —
            // there is no honest extraction target and no AST anchor in
            // HTML for the call-site rewrite. Zero-write pre-refusal;
            // detection, signatures and holes stay evidence, and unlike
            // the folds above the loader can even SERVE the fold
            // (positional re-derivation) — what is refused is the action.
            if ($member->kind === \Phpdup\Extraction\BlockExtractor::HTML_SCRIPT_KIND) {
                throw HtmlFragmentApplyRefusal::forCluster($cluster, 'ApplyExtractor::apply()');
            }
            // item 7.1: 'text' blocks are lexical folds of NON-PHP files —
            // there is no PHP in the member to extract and no call site in
            // a .js/.yaml to rewrite. Zero-write pre-refusal, same shape as
            // the rows above; the cluster is report evidence, read it.
            if ($member->kind === \Phpdup\Extraction\BlockExtractor::TEXT_KIND) {
                throw TextKindApplyRefusal::forCluster($cluster, 'ApplyExtractor::apply()');
            }
            // output-002 (S46): a Closure/arrow member has no declaration
            // to keep. The only node-local rewrite would replace the
            // callable ITSELF with an immediate call — running the
            // abstraction at definition time and binding its result where
            // a callable value lived (silent semantic change). Refused in
            // the same loud, zero-write posture as the script kind.
            if ($member->kind === 'closure' || $member->kind === 'arrow') {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — %s member %s has no declaration to delegate through; applying '
                    . 'would run the extracted function where the callable is defined and replace the callable with its '
                    . 'result. Wrap a named abstraction and point the callable at it by hand; no files were written.',
                    $cluster->id,
                    $member->kind,
                    self::describeMember($member),
                ));
            }
        }
        if ($cluster->generalizedAst === null || $cluster->signature === null) {
            return [];
        }
        if (count($cluster->members) < 2) {
            return [];
        }
        if ($cluster->holePaths === []) {
            return [];
        }

        // 1. Build modified AST with hole nodes replaced by Variable references.
        $modifiedAst = $this->replaceHolesWithParams($cluster);

        // 2. Extract function name from signature (output-003: the
        //    unparseable-signature fallback is now the cluster-scoped
        //    `f_{id}` the reporter's hint names too — one identity).
        $funcName = $this->extractFunctionName($cluster->signature, $cluster->id);

        // 3. output-004 (half A): plan every member rewrite — group members
        //    by file, one read + one parse per file, node-identity
        //    collection of ALL the file's members from that single tree,
        //    one replacement pass, count-verify, one prettyPrint — BEFORE
        //    any filesystem touch. Any miss throws here and the cluster is
        //    refused with zero files written.
        $planned = $this->planRewrites($cluster, $funcName, $modifiedAst);

        // 4. Build the function file and compose the window's full landing
        //    set (function artifact first, then the bootstrap stub, then
        //    each member file exactly once — every sibling member of a
        //    file landed inside the single prettyPrinted tree planned
        //    above). output-003: the stub is part of the window, so a
        //    failed apply rolls it back exactly like every other landing.
        $functionFile = $this->buildFunctionFile($funcName, $modifiedAst, $cluster);
        $refactoredDir = $outDir . '/' . self::ARTIFACT_NAMESPACE;
        $safeId = Slug::safe($cluster->id);
        $functionPath = $refactoredDir . "/{$safeId}.php";
        $bootstrapPath = $refactoredDir . '/' . self::BOOTSTRAP_FILE;
        if (array_key_exists($functionPath, $planned)) {
            // Snapshot/restore keys one path by one — a member file that
            // doubles as the artifact destination would silently overwrite
            // one snapshot with the other. Refuse before the window.
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — the function artifact path %s is also a member file path; no files were written.',
                $cluster->id,
                $functionPath,
            ));
        }
        if (array_key_exists($bootstrapPath, $planned)) {
            // Same one-path-one-snapshot law for the bootstrap stub.
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — the bootstrap stub path %s is also a member file path; no files were written.',
                $cluster->id,
                $bootstrapPath,
            ));
        }

        // once-S04 (php-dup-finder-once-004): the backup plan. One durable
        // copy of each member file's exact original bytes lands under
        // $outDir/backup/ BEFORE the first rewrite. Every refusal here —
        // projected-name collision, path identity with a landing, or a
        // backup target that already exists — is zero-write.
        $backups = $this->backupPlan($cluster, $planned, $outDir, $functionPath, $bootstrapPath);

        /** @var array<string, string> $landings path => planned bytes, window order */
        $landings = [
            $functionPath => $functionFile,
            $bootstrapPath => $this->buildBootstrapStub(),
        ];
        foreach ($planned as $file => $pair) {
            $landings[$file] = $pair['rewritten'];
        }

        // 4b. output-005: the plan is final — EVERY buffer the window would
        //     write must re-parse before the window may open. A generated
        //     file that php-parser itself refuses to read back is a broken
        //     abstraction, not a rewrite: refused HERE, before any
        //     snapshot, mkdir or first byte, so "no files were written"
        //     remains honest.
        $this->assertBuffersReparse($cluster, $landings, $bootstrapPath);

        // once-S67: the entry boundary. A flag already raised (e.g. a press
        // during the plan legs of THIS cluster, or every cluster after the
        // one that unwound) refuses here with the spine's zero-write voice
        // — the window never opens, so there is nothing to roll back.
        $this->windowBoundary($cluster, null);

        // 5. output-004 (half B): open the write window as a TRANSACTION.
        //    The snapshots are the bytes the plan read (member files carry
        //    them — no second read) and the function artifact's on-disk
        //    prior state (false = the path did not exist). Directory
        //    creation runs BEFORE any write: a refused mkdir still leaves
        //    "no files were written" true (half-A posture), and $outCreated
        //    / $dirCreated mark the trees the window itself added.
        $outPreExisted = is_dir($outDir);
        $backupDir = $outDir . '/' . self::BACKUP_SUBDIR;
        $snapshot = $this->captureSnapshots($cluster, $planned, $functionPath, $bootstrapPath, $backups);
        $dirCreated = false;
        if (!is_dir($refactoredDir)) {
            // Sibling arms run error_clear_last() immediately before their
            // @-guarded call so describeLastFailure reports THIS attempt —
            // never a stale diagnostic from an earlier arm (fix r1 LOW-1).
            error_clear_last();
            if (!@mkdir($refactoredDir, 0o775, true) && !is_dir($refactoredDir)) {
                // The @ keeps the raw warning off the user's stream; the throw
                // carries it, so the failure is reported, never swallowed.
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — could not create %s (%s); no files were written.',
                    $cluster->id,
                    $refactoredDir,
                    self::describeLastFailure($refactoredDir),
                ));
            }
            $dirCreated = true;
        }
        // once-S04: the backup tree is created under the same zero-write
        // posture as the artifact tree — a refused mkdir still leaves
        // "no files were written" true, and $backupCreated marks the tree
        // the window itself added so the rollback takes it back down.
        $backupCreated = false;
        if ($backups !== [] && !is_dir($backupDir)) {
            error_clear_last();
            if (!@mkdir($backupDir, 0o775, true) && !is_dir($backupDir)) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — could not create %s (%s); no files were written.',
                    $cluster->id,
                    $backupDir,
                    self::describeLastFailure($backupDir),
                ));
            }
            $backupCreated = true;
        }

        /** @var array<string, string> $backupLandings backup path => the member's ORIGINAL bytes, window-first */
        $backupLandings = [];
        foreach ($backups as $file => $backupPath) {
            $backupLandings[$backupPath] = $planned[$file]['original'];
        }
        // once-S04 "backs up before write": the durable originals are the
        // window's FIRST landings — every rewrite byte follows a landed,
        // verified copy of what it replaces.
        $writeOrder = $backupLandings + $landings;

        // 6. The window: place every landing once (once-S32: atomically,
        //    tmp+rename — see placeLanding, no path is ever observable
        //    mid-write), then read every landing back and byte-compare it
        //    against the plan. A refused write, a landing that did not
        //    match, or a landing that cannot be re-read aborts the WHOLE
        //    window — the snapshots go back first, byte-for-byte, then the
        //    loud failure leaves. The tree never exists in a half-rewritten
        //    state (php-dup-finder-output-004), and a SIGKILL now never
        //    leaves one in a half-CREATED byte state either: every path is
        //    whole old or whole new at every kill point
        //    (php-dup-finder-once-056).
        try {
            foreach ($writeOrder as $path => $bytes) {
                // once-S67: the member boundary. The previous landing's
                // publish is whole (once-S32/S108 tmp+rename) and every
                // later path still carries its snapshot, so partial state
                // here is rollback-compossible by construction — the exact
                // point the flag is allowed to fire.
                $this->windowBoundary($cluster, 'before landing ' . $path);
                // output-S05: the write-time door. The entry gate proved
                // this path plain AT PLAN TIME; a parent swapped to a
                // symlink since then is refused HERE, before the landing
                // publishes — zero apply bytes route through the swap.
                $this->confineLandingPath($cluster, $path);
                $this->placeLanding($path, $bytes);
            }
            $this->verifyLandings($writeOrder);
            // once-S04: the post-write `php -l` gate — interpreter-shaped,
            // belt-and-braces over the php-parser re-parse. Runs INSIDE
            // the window, after the byte-verify and before the mode leg:
            // a buffer the real interpreter refuses aborts the whole
            // window, so the rollback restores every prior byte and the
            // loud refusal names the buffer plus the linter's own
            // diagnostic. The backups are deliberately NOT linted — they
            // carry the user's original bytes; the gate vouches for what
            // THIS apply produced, and refusing a run over pre-existing
            // source the linter dislikes is not the apply path's remit.
            $this->lintAppliedFiles($cluster, $functionPath, $bootstrapPath, array_keys($planned));
            // output-010 (S52) chmod leg: inside the window, while a
            // refused chmod can still be rolled back — the files this
            // window GENERATES (artifact, stub) go to the measured mode
            // before the window commits. A pre-existing generated file
            // keeps its old bytes on rollback but a mode already raised to
            // 0644 is not part of the byte snapshot (disclosed in the S52
            // report). once-S04 backups ride their own leg below: they hold
            // the user's private bytes, not this window's generated ones.
            $this->chmodGenerated([$functionPath, $bootstrapPath]);
            // once-S33 (php-dup-finder-once-057) backup-mode leg: every
            // backup takes the mode of the member file it preserves, so a
            // 0600 source's undo stays 0600. Same inside-the-window
            // posture as the leg above — a refused chmod aborts here and
            // the rollback takes the tree back.
            $this->chmodBackups($backups);
            // once-S67: the commit boundary. A flag raised while the lint
            // child was still bounded-draining (or during the mode legs)
            // unwinds HERE — the window has not committed yet, so the
            // rollback below takes every byte back.
            $this->windowBoundary($cluster, 'before committing the window');
        } catch (\Throwable $failure) {
            throw $this->rollbackWriteWindow(
                $cluster,
                $snapshot,
                $outDir,
                $refactoredDir,
                !$outPreExisted,
                $dirCreated,
                $failure->getMessage(),
                $backupDir,
                $backupCreated,
            );
        }

        // 7. Every landing verified byte-for-byte: return exactly the
        //    member files the window rewrote — the RefactorPatchReporter's
        //    Applied tally rides this list, so counted == verified.
        return array_keys($planned);
    }

    /**
     * once-S67 (php-dup-finder-once-137): one write-window boundary. The
     * optional probe rendezvous runs first (test-only), then the
     * apply-interrupt record is read: a raised flag throws the family
     * refusal. Inside the window the window catch turns that throw into
     * the f56 rollback plus the composed loud failure; at the entry
     * (null phase) the refusal is the complete zero-write spine sentence
     * and no byte has moved. With no flag — production's every-run shape,
     * and the ONLY shape on pcntl-less hosts, where the handler never
     * arms and the record therefore never sets — the boundary is a null
     * probe check and a false read.
     */
    private function windowBoundary(Cluster $cluster, ?string $phase): void
    {
        $label = $phase ?? 'before the write window opened';
        $probe = self::$windowBoundaryProbe;
        if ($probe !== null) {
            $probe($label);
        }
        if (!SignalHandler::applyInterruptFlagged()) {
            return;
        }
        throw $phase === null
            ? InterruptedApplyRefusal::forWindowEntry($cluster)
            : InterruptedApplyRefusal::forBoundary($cluster, $phase);
    }

    /**
     * output-010 (S52) / output-S05: the entry confinement gate —
     * absolutize the apply directory, refuse to route ANY write through a
     * symbolic link at ANY component of its path, and (rooted mode only)
     * demand that every target sit lexically inside at least one of the
     * configured write roots.
     *
     * The link refusals are mode-independent and PER-COMPONENT (the
     * output-S05 hardening of the S52 leaf-only probe): an absent path is
     * not a link (is_link false, file_exists false) so a legitimate new
     * tree still lands, while a planted link — the finding's
     * link.php -> ../../outside/target.php leaf member AND the directory-
     * component form the output-005 finding names (`project/sneaky/
     * target.php`, leaf plain, realpath escaping) — refuses the cluster
     * in the S44a loud zero-write spine ('no files were written'). The
     * walk compares the ENTRY-OBSERVED path, so the only way a recorded
     * path can resolve away from that prefix is by traversing a link —
     * which is exactly what the refusal catches, in every mode. Rooted
     * mode additionally refuses anything landing outside every declared
     * root: escaping through the roots by plain-path adjacency (`..`
     * hops) is as unwelcome as escaping through a link. The same
     * no-link walk re-runs at every landing ({@see
     * confineLandingPath()}), which is what turns this door from a plan-
     * time promise into the TOCTOU defence the finding asked for.
     *
     * @return string the absolutized apply directory every later path derives from
     */
    private function confineWriteTargets(Cluster $cluster, string $outDir): string
    {
        $outDir = self::absolutizeApplyDir($outDir);

        $this->confinePath($cluster, 'the apply directory', $outDir);
        $this->confinePath($cluster, 'the generated-artifact directory', $outDir . '/' . self::ARTIFACT_NAMESPACE);
        // once-S04: the backup tree is a write target like every other —
        // a planted link there would route the originals outside.
        $this->confinePath($cluster, 'the backup directory', $outDir . '/' . self::BACKUP_SUBDIR);

        foreach ($cluster->members as $member) {
            $this->confinePath($cluster, 'member file', $member->file);
        }

        return $outDir;
    }

    /**
     * once-S04: the durable backup plan — one original-bytes copy per
     * planned member file, projected onto {$outDir}/backup/ via
     * {@see backupPath()}. Three refusal classes, all before any byte of
     * the window (the half-A posture): two distinct member files whose
     * paths project onto ONE backup name (the slug is many-to-one by
     * construction — `a_c.php` and `a.c.php` agree), a projected path
     * that IS one of the window's other landings (one path one
     * snapshot), and a backup target that already exists on disk — the
     * earliest original is the evidence, this window refuses to clobber
     * it and says so loudly instead of quietly trading the first undo
     * for the second.
     *
     * @param array<string, array{original: string, rewritten: string}> $planned
     * @return array<string, string> member file => backup path (plan order)
     */
    private function backupPlan(Cluster $cluster, array $planned, string $outDir, string $functionPath, string $bootstrapPath): array
    {
        $backups = [];
        /** @var array<string, string> $owner backup path => the member file that claimed it */
        $owner = [];
        foreach (array_keys($planned) as $file) {
            $backupPath = self::backupPath($outDir, $file);
            if (isset($owner[$backupPath])) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — member files %s and %s project onto the same backup path %s; '
                    . 'one snapshot cannot serve two sources; no files were written.',
                    $cluster->id,
                    $owner[$backupPath],
                    $file,
                    $backupPath,
                ));
            }
            if ($backupPath === $functionPath || $backupPath === $bootstrapPath || array_key_exists($backupPath, $planned)) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the backup path %s collides with another landing of this '
                    . 'window (one path one snapshot); no files were written.',
                    $cluster->id,
                    $backupPath,
                ));
            }
            if (is_file($backupPath)) {
                // once-S32 (php-dup-finder-once-056): this refusal is also
                // the resume oracle — the message must spell the way out,
                // so an interrupted window resumes through the evidence
                // instead of dead-ending on it. The semantics are
                // unchanged: the earliest original is kept, never
                // clobbered, and no separate completion marker exists —
                // the earlier original standing at the backup target IS
                // the evidence state.
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the backup target %s already holds earlier bytes: the '
                    . 'original of %s from a window that completed or was interrupted; refusing to overwrite the '
                    . 'original evidence. RESUME PATH: the backup is the restore oracle — copy its bytes back over '
                    . 'the member file to undo that window, remove the backup to re-baseline, and apply again; or '
                    . 'choose a fresh apply directory to start beside the evidence. no files were written.',
                    $cluster->id,
                    $backupPath,
                    $file,
                ));
            }
            $owner[$backupPath] = $file;
            $backups[$file] = $backupPath;
        }
        return $backups;
    }

    /**
     * Absolutize a relative apply directory against the process CWD, so
     * every derived write path, diagnostic and returned artifact names the
     * SAME location regardless of what the CWD becomes before the window
     * opens (the §52 'applyDir absolutization' leg). A failed getcwd()
     * leaves the literal — the window's loud IO diagnostic still names it.
     */
    private static function absolutizeApplyDir(string $outDir): string
    {
        // Unix root and Windows drive forms; anything else is relative.
        if (preg_match('#^([A-Za-z]:[\\\\/]|/)#', $outDir) === 1) {
            return $outDir;
        }
        $cwd = getcwd();

        return $cwd === false ? $outDir : $cwd . '/' . $outDir;
    }

    /**
     * Confinement of ONE write target: never routed through a symbolic
     * link (any mode, any depth); under configured write roots, must sit
     * lexically inside at least one of them (rooted mode). $role names
     * the component for the diagnostic ('member file', 'the apply
     * directory', ...). Refusals carry the spine voice and precede every
     * byte.
     */
    private function confinePath(Cluster $cluster, string $role, string $path): void
    {
        if ($path === '') {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — %s is an empty path; no files were written.',
                $cluster->id,
                $role,
            ));
        }

        $this->refuseLinkRoutedPath($cluster, $role, $path);

        if ($this->confinementRoots === []) {
            return; // library mode: containment undecidable (S38-pinned
            // doctrine), but the per-component link walk above — the
            // output-S05 hardening — has already refused every route that
            // leaves the entry-observed prefix through a link.
        }

        // Lexical containment replaces the S52-era realpath-deepest-
        // existing-ancestor walk: with the no-link walk standing, a
        // confined path has no link to resolve, so its realpath and its
        // normalized form agree for every component that EXISTS — and the
        // fresh tail (a not-yet-created tree under a declared root, the
        // production apply directory the window itself creates) decides
        // on the lexical form, which the old walk refused as outside the
        // root. Escaping a root by plain-path adjacency (`..` hops) is as
        // unwelcome as escaping through a link.
        $lexical = self::absolutizeLexical($path);
        foreach ($this->confinementRoots as $root) {
            if (self::lexicalUnderRoot($lexical, $root)) {
                return;
            }
        }
        throw new \RuntimeException(sprintf(
            'ApplyExtractor: refusing cluster %s — %s %s normalizes to %s, which escapes every configured write root (%s); '
                . 'no files were written.',
            $cluster->id,
            $role,
            $path,
            $lexical,
            implode(', ', $this->confinementRoots),
        ));
    }

    /**
     * output-S05: the per-component link refusal — the walk that replaces
     * the S52 leaf-only probe. The recorded (entry-observed) path is the
     * reference: if the path itself or any existing ancestor component of
     * it IS a symbolic link, the write would resolve away from that
     * prefix — through the link, to wherever it points — which is the
     * arbitrary-write vector in every mode, rooted or library. Absent
     * components are not links, so legitimate fresh trees still land.
     * The leaf keeps its exact S52 sentence (pinned verbatim by
     * ApplyEndToEndTest); an ancestor gets the same spine voice and names
     * BOTH the escaping ancestor and its target, which is what the
     * finding's refusal grammar demands.
     *
     * The walk stops at the lexical base ('.' — the CWD itself, never
     * component-checked, matching the S52 posture and every rooted
     * construction since) and at the filesystem root.
     */
    private function refuseLinkRoutedPath(Cluster $cluster, string $role, string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — %s %s is a symbolic link (target %s); writing through it would land '
                    . 'outside the path the scan recorded. The durable follow-up lives at the scan layer; no files were written.',
                $cluster->id,
                $role,
                $path,
                self::describeLinkTarget($path),
            ));
        }

        $ancestor = dirname($path);
        while ($ancestor !== '' && $ancestor !== '.') {
            if (is_link($ancestor)) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — %s %s routes through the symbolic-link directory component %s '
                        . '(target %s); writing through it would land outside the path the scan recorded. The durable '
                        . 'follow-up lives at the scan layer; no files were written.',
                    $cluster->id,
                    $role,
                    $path,
                    $ancestor,
                    self::describeLinkTarget($ancestor),
                ));
            }
            $parent = dirname($ancestor);
            if ($parent === $ancestor) {
                break; // filesystem root reached.
            }
            $ancestor = $parent;
        }
    }

    /**
     * output-S05: re-assert the no-link walk at the write venue, one step
     * before the landing's atomic publish ({@see placeLanding()} /
     * AtomicFileWriter tmp+rename). The entry gate confines the PLAN;
     * this door confines the WRITE, which is what closes the finding's
     * TOCTOU window (path valid at plan time, parent swapped to a symlink
     * before the window reaches it — long analyze runs on hostile or
     * shared trees, CI auto-apply). The refusal throws inside the window
     * try, so the S44b rollback takes back every earlier landing: the
     * swap never receives an apply-produced byte.
     *
     * Deliberately NOT applied to the rollback leg's restore writes: the
     * snapshot originals are the user's own bytes moving back toward
     * where the plan read them, and refusing a restore would strand the
     * window half-rewritten — the worse failure (disclosed in the
     * output-S05 impl report).
     */
    private function confineLandingPath(Cluster $cluster, string $path): void
    {
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $path) === 1) {
            return; // documented non-local stream-wrapper leg (placeLanding
            // routes it to writeFile): there is no local filesystem
            // ancestry here to walk, and no local root ever confined it.
        }
        $this->refuseLinkRoutedPath($cluster, 'the landing', $path);
    }

    /**
     * Absolutize (the same CWD rule {@see absolutizeApplyDir()} applies to
     * the apply directory) and lexically collapse a path for containment
     * comparison: separator-folded (the once-044 PathCanonical venue),
     * then `.` segments dropped and `..` segments resolved against the
     * remaining components. Absolute forms collapse at the root (an
     * over-shooting `..` at '/' stays at '/', the POSIX truth); a path
     * that cannot be absolutized (failed getcwd with a relative input)
     * keeps its leading `..` hops, which match no configured root and so
     * refuse fail-closed.
     */
    private static function absolutizeLexical(string $path): string
    {
        $abs = PathCanonical::separators(self::absolutizeApplyDir($path));
        $isAbsolute = str_starts_with($abs, '/');
        $components = [];
        foreach (explode('/', $abs) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($components !== [] && end($components) !== '..') {
                    array_pop($components);
                    continue;
                }
                if (!$isAbsolute) {
                    $components[] = '..';
                }
                continue; // absolute over-shoot: '/..' === '/' on POSIX.
            }
            $components[] = $part;
        }

        return ($isAbsolute ? '/' : '') . implode('/', $components);
    }

    /**
     * A confinement root in the stored form: absolutized, lexically
     * collapsed, exactly one trailing separator (boundary-safe prefix,
     * the same law the S52 canonicalRoot carried — and the same
     * filesystem-root edge case: '/' normalizes to '/' and the stored
     * form carries the lone separator).
     */
    private static function normalizeConfinementRoot(string $root): string
    {
        return self::absolutizeLexical($root) . '/';
    }

    /**
     * Boundary-safe containment: every stored root carries exactly one
     * trailing separator, so the comparison can never treat /root-evil as
     * inside /root. $lexicalPath is an {@see absolutizeLexical()} output
     * (no trailing separator except the filesystem root itself).
     */
    private static function lexicalUnderRoot(string $lexicalPath, string $root): bool
    {
        return $lexicalPath !== '' && str_starts_with($lexicalPath . '/', $root);
    }

    /**
     * Best-effort link target for the refusal diagnostic — readlink can
     * itself fail (racing unlink); the diagnostic never fabricates one.
     */
    private static function describeLinkTarget(string $path): string
    {
        $target = @readlink($path);

        return $target === false ? 'unreadable' : $target;
    }

    /**
     * The name of a generated abstraction INSIDE its artifact directory:
     * `Refactored\{fn}` — no leading backslash (the FullyQualified call
     * node and the printer add it back, byte-for-byte the hint's text).
     * output-003: the single builder both apply's call sites and the
     * reporter's member hints pass through.
     */
    public static function artifactName(string $funcName): string
    {
        return self::ARTIFACT_NAMESPACE . '\\' . $funcName;
    }

    /**
     * The resolved call text a rewritten member emits — `\Refactored\{fn}`
     * — identical to what the printer renders for the call node and to
     * the reporter's `replace body with:` hint.
     */
    public static function qualifiedCallName(string $funcName): string
    {
        return '\\' . self::artifactName($funcName);
    }

    /**
     * Path of the bootstrap stub a window opening on $outDir lands. Built
     * exactly like apply() builds it, so the reporter's summary names the
     * very file the transaction verified.
     */
    public static function bootstrapStubPath(string $outDir): string
    {
        return $outDir . '/' . self::ARTIFACT_NAMESPACE . '/' . self::BOOTSTRAP_FILE;
    }

    /**
     * once-S04: the backup path a window opening on $outDir lands for one
     * member file — the durable pre-write original. Built exactly the way
     * apply() builds it (same pure projection), so the refusal messages,
     * the window's write list and the pins in the e2e suite all name the
     * very path the transaction created. The projected name is the
     * member's absolute path through the {@see Slug::safe()} byte class
     * plus {@see BACKUP_SUFFIX}: reversible enough for a human to match
     * (the basename rides through), total enough to never produce a path
     * separator, and never `*.php`-shaped so nothing that globs PHP files
     * can pick it up.
     */
    public static function backupPath(string $outDir, string $memberFile): string
    {
        return $outDir . '/' . self::BACKUP_SUBDIR . '/' . Slug::safe($memberFile) . self::BACKUP_SUFFIX;
    }

    /**
     * The deterministic bootstrap stub (output-003). A generated
     * abstraction required by nothing is dead weight: PHP only resolves
     * the rewritten `\Refactored\fn()` calls once a file declaring them
     * is loaded. This stub requires every sibling abstraction file —
     * sorted glob, self-excluded, no side effects beyond the requires —
     * and carries NO path-dependent bytes, so re-applying the same
     * cluster lands the identical stub and the transaction stays
     * byte-stable across runs.
     */
    private function buildBootstrapStub(): string
    {
        $stub = self::BOOTSTRAP_FILE;
        $lines = [
            '<?php',
            'declare(strict_types=1);',
            '',
            '/**',
            ' * phpdup bootstrap stub for generated abstractions (output-003).',
            ' *',
            ' * Rewritten call sites invoke ' . self::qualifiedCallName('{fn}') . ' — fully',
            ' * qualified and namespace-independent — but those names resolve',
            ' * only once the files declaring them are LOADED. This stub',
            ' * requires every sibling abstraction file exactly once; load',
            " * individual files by hand instead if you prefer. Add",
            " *   require_once '<this directory>/" . $stub . "';",
            ' * to your entry point.',
            ' */',
            '',
            '$phpdupAbstractions = glob(__DIR__ . \'/*.php\');',
            'foreach ($phpdupAbstractions === false ? [] : $phpdupAbstractions as $phpdupFile) {',
            '    if ($phpdupFile === __FILE__ || !is_file($phpdupFile)) {',
            '        continue; // this stub, or a non-file glob match',
            '    }',
            '    require_once $phpdupFile;',
            '}',
            'unset($phpdupAbstractions, $phpdupFile);',
        ];

        return implode("\n", $lines) . "\n";
    }

    /**
     * Parse every planned buffer and demand that it reads back.
     *
     * output-005: the extractor's promise to a user is that --apply emits
     * CODE, not text that merely looks like code. Placement and body
     * extraction each carry their own refusal above; this is the belt for
     * the composition as a whole — no landing reaches the write window
     * unless php-parser accepts it. Runs after planning and before the
     * window opens, so the refusal keeps the half-A posture: zero bytes
     * touched. The first landing is the generated function artifact, the
     * second the generated bootstrap stub (output-003); the rest are
     * member rewrites, named by path.
     *
     * @param array<string, string> $landings path => planned bytes
     * @throws \RuntimeException naming the first buffer that does not re-parse
     */
    private function assertBuffersReparse(Cluster $cluster, array $landings, string $bootstrapPath): void
    {
        $artifactPath = array_key_first($landings);
        foreach ($landings as $path => $bytes) {
            $parser = new AstParser();
            if ($parser->parseCode($bytes) !== null) {
                continue;
            }
            $subject = match (true) {
                $path === $artifactPath => 'the generated function file',
                $path === $bootstrapPath => 'the generated bootstrap stub',
                default => 'the rewrite of ' . $path,
            };
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — %s does not re-parse after planning (%s); no files were written.',
                $cluster->id,
                $subject,
                $parser->lastError?->getMessage() ?? 'unknown parse error',
            ));
        }
    }

    /**
     * Snapshot every path the write window is about to touch, BEFORE its
     * first byte. Member files carry the exact bytes the plan read (one
     * read per file, half-A law preserved); the function artifact's and
     * the bootstrap stub's prior states are read here (output-003: the
     * stub is a window landing like any other), and an existing-but
     * unreadable generated file refuses the cluster while nothing has
     * been written yet. The artifact check runs first — its refusal
     * message is a pinned diagnostic.
     *
     * @param array<string, array{original: string, rewritten: string}> $planned
     * @param array<string, string> $backups member file => backup path
     * @return array<string, string|false> path => pre-write bytes, false = absent
     */
    private function captureSnapshots(Cluster $cluster, array $planned, string $functionPath, string $bootstrapPath, array $backups): array
    {
        $snapshot = [];
        if (is_file($functionPath)) {
            error_clear_last();
            $prior = @file_get_contents($functionPath);
            if ($prior === false) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the existing artifact %s could not be read (%s); no files were written.',
                    $cluster->id,
                    $functionPath,
                    self::describeLastFailure($functionPath),
                ));
            }
            $snapshot[$functionPath] = $prior;
        } else {
            $snapshot[$functionPath] = false;
        }
        if (is_file($bootstrapPath)) {
            error_clear_last();
            $prior = @file_get_contents($bootstrapPath);
            if ($prior === false) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the existing bootstrap stub %s could not be read (%s); no files were written.',
                    $cluster->id,
                    $bootstrapPath,
                    self::describeLastFailure($bootstrapPath),
                ));
            }
            $snapshot[$bootstrapPath] = $prior;
        } else {
            $snapshot[$bootstrapPath] = false;
        }
        // once-S04 backup race belt: backupPlan refused every existing
        // target; anything that appeared since is refused here too, while
        // nothing has been written yet. Every backup this window may land
        // is therefore snapshotted as absent — the rollback's unlink arm
        // owns its removal.
        foreach ($backups as $backupPath) {
            if (is_file($backupPath)) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the backup target %s appeared between planning and the write '
                    . 'window; refusing to overwrite the original evidence; no files were written.',
                    $cluster->id,
                    $backupPath,
                ));
            }
            $snapshot[$backupPath] = false;
        }
        // once-S04 (php-dup-finder-once-004) DIRTY PRE-WINDOW RE-CHECK:
        // the member files are RE-READ, not trusted. The plan read them
        // first; if anything rewrote, truncated, or deleted a member in
        // the meantime, the tree is dirty against the recorded plan and
        // applying the plan would overwrite changes the scan never saw.
        // Refusing here keeps the half-A posture honest — this leg still
        // precedes the mkdirs and the window's first byte. (The durable
        // CLI-level gate additionally refuses armed runs on a git-dirty
        // work tree; see Command's apply gate.)
        foreach ($planned as $file => $pair) {
            error_clear_last();
            $now = @file_get_contents($file);
            if ($now === false) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the target tree is dirty against the recorded plan: %s '
                    . 'became unreadable after the plan read it (%s); no files were written.',
                    $cluster->id,
                    $file,
                    self::describeLastFailure($file),
                ));
            }
            if ($now !== $pair['original']) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — the target tree is dirty against the recorded plan: %s '
                    . 'changed after the plan read it (%d bytes then, %d bytes now); no files were written.',
                    $cluster->id,
                    $file,
                    strlen($pair['original']),
                    strlen($now),
                ));
            }
            $snapshot[$file] = $pair['original'];
        }
        return $snapshot;
    }

    /**
     * once-S32 (php-dup-finder-once-056): the window's landing posture —
     * every local placement goes through the {@see writeTempLanding()}
     * tmp+rename venue method (homed on the shared
     * {@see \Phpdup\Util\AtomicFileWriter::writeTempAtomic()} since
     * once-S108) instead of a truncating in-place write.
     *
     * The finding's dead-end: the direct whole-file write opens with
     * truncation, so
     * a SIGKILL between the open and the last byte leaves a member torn —
     * half old, half new, unparseable. The rerun then meets the window's
     * own backup-evidence refusal standing on the one tree it can no
     * longer replan, and the user is stuck between two refusals. rename(2)
     * is atomic: at every kill point each path shows either its complete
     * previous bytes or its complete new bytes, never a mixture — the
     * rerun faces whole members and resumes through the documented backup
     * path ({@see backupPlan()}: the refusal names the restore oracle and
     * the way out). The backup stays the SOLE resume oracle — no separate
     * completion marker exists; the presence of an earlier original at a
     * backup target IS the evidence state.
     *
     * Two behaviours of the old truncating write are deliberately kept:
     *
     * - The DAC posture. A direct write of an existing unwritable member
     *   refused at open; rename would silently bypass that (rename(2)
     *   consults the DIRECTORY, never the target file's mode). The probe
     *   below therefore opens the existing local target read-write first
     *   — the same stream layer the old write passed through, producing
     *   the same refusal. Member files reached here were parsed by the
     *   scan, so read permission is already established: for them the
     *   r+ probe is exactly the old write-permission test.
     * - The S52 member mode. Rename would land the temp's umask mode and
     *   silently break the promise once-S33 re-voices: a rewritten member
     *   keeps the mode it arrived with. The arrived permission bits are
     *   captured before the placement and re-applied immediately after
     *   the rename; a mode that cannot be read or re-applied throws from
     *   inside the window, so the rollback covers it exactly like a
     *   refused byte.
     *
     * The scheme gate is not an opt-out of the finding: core refuses a
     * rename whose two sides do not resolve to one wrapper shape
     * ("Cannot rename a file across wrapper types"), so the temp sibling
     * of a URL-style target cannot be placed by rename at all — the
     * wrapper's own stream layer stays the only venue there (custom
     * wrappers report themselves local to stream_is_local(), so the
     * grammar of the path, not that call, is the honest test). Such a
     * disk is policed by the window's read-back byte-verify, which the
     * atomic leg never replaces, only precedes. Real members are plain
     * files.
     *
     * @throws ReportWriteException when the existing target refuses the
     *         write, the placement itself fails, or the arrived mode
     *         cannot be read or restored — in every case the trusted name
     *         keeps its previous bytes and the window rolls back.
     */
    private function placeLanding(string $path, string $bytes): void
    {
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $path) === 1) {
            $this->writeFile($path, $bytes); // documented non-local leg above
            return;
        }

        $preservedMode = null;
        if (!is_link($path) && is_file($path)) {
            [$handle, $diagnostic] = self::attempt(static fn () => fopen($path, 'r+b'));
            if ($handle === false) {
                throw ReportWriteException::writeFailed($path, $diagnostic, strlen($bytes), 0);
            }
            self::attempt(static function () use ($handle): bool {
                return fclose($handle);
            });

            error_clear_last();
            $perms = @fileperms($path);
            if ($perms === false) {
                throw new ReportWriteException(sprintf(
                    'the mode of the existing landing %s could not be read; refusing to replace it on the umask mode (%s)',
                    $path,
                    self::describeLastFailure($path),
                ));
            }
            $preservedMode = $perms & 0o777;
        }

        $this->writeTempLanding($path, $bytes);

        if ($preservedMode !== null) {
            error_clear_last();
            if (!@chmod($path, $preservedMode)) {
                throw new ReportWriteException(sprintf(
                    'the replaced landing %s could not be restored to mode %s (%s)',
                    $path,
                    substr(sprintf('%o', $preservedMode), -4),
                    self::describeLastFailure($path),
                ));
            }
        }
    }

    /**
     * once-S108 (php-dup-finder-once-230): the landing publish rides the
     * family's ONE shared tmp+rename+chmod home,
     * {@see AtomicFileWriter::writeTempAtomic()}, with the mode leg
     * deliberately OFF (mode null, no leg): a rewritten member keeps the
     * mode it arrived with — that promise (once-S33) is window logic,
     * re-applied by {@see placeLanding()} right after this call inside
     * the rollback arm, not publish logic. The exclusive-claim temp now
     * also makes the once-S32 probe belt-and-braces: an unwritable
     * member still refuses identically (the r+b probe stays the DAC
     * gate rename would bypass), and the success-path bytes are
     * byte-identical to the old {@see writeFileAtomic()} venue's —
     * temp beside the target, whole-file handover by rename, temp
     * removed on every failure, litter named in the raised exception
     * exactly as before. The failure sentences are the historical ones,
     * rendered leg-by-leg from the venue's result record.
     */
    private function writeTempLanding(string $path, string $bytes): void
    {
        $outcome = AtomicFileWriter::writeTempAtomic($path, $bytes, mode: null, chmodLeg: null, fsync: false);
        if ($outcome->contentOk) {
            return;
        }

        $failure = $outcome->failedLeg === AtomicWriteResult::LEG_PUBLISH
            ? new ReportWriteException(sprintf(
                'renaming %s over %s failed: %s — the target keeps its previous bytes',
                $outcome->temp,
                $path,
                $outcome->diagnostic !== '' ? $outcome->diagnostic : 'no diagnostic recorded',
            ))
            : ReportWriteException::writeFailed(
                $outcome->temp,
                $outcome->diagnostic,
                strlen($bytes),
                $outcome->written,
            );

        if ($outcome->tempLittered) {
            $failure = new ReportWriteException(
                $failure->getMessage()
                    . '; the temporary file ' . $outcome->temp . ' could not be removed either ('
                    . ($outcome->litterDiagnostic !== '' ? $outcome->litterDiagnostic : 'no diagnostic recorded') . ')',
                0,
                $failure,
            );
        }

        throw $failure;
    }

    /**
     * Read every written path back and demand byte equality with the plan.
     * This is what makes "Applied" a VERIFIED tally: a write the disk
     * swallowed, short-wrote, or raced against is caught here — inside the
     * window, while rollback can still undo it.
     *
     * @param array<string, string> $landings path => planned bytes
     */
    private function verifyLandings(array $landings): void
    {
        foreach ($landings as $path => $bytes) {
            error_clear_last();
            $onDisk = @file_get_contents($path);
            if ($onDisk === false) {
                throw new \RuntimeException(sprintf(
                    'the rewrite of %s could not be read back (%s)',
                    $path,
                    self::describeLastFailure($path),
                ));
            }
            if ($onDisk !== $bytes) {
                throw new \RuntimeException(sprintf(
                    'the rewrite of %s did not land byte-for-byte (%d bytes planned, %d on disk)',
                    $path,
                    strlen($bytes),
                    strlen($onDisk),
                ));
            }
        }
    }

    /**
     * once-S04 (php-dup-finder-once-004): the POST-WRITE `php -l` gate.
     * Every path the window generated or rewrote — the artifact, the
     * bootstrap stub, and each member file — must pass the REAL
     * interpreter's lint, inside the window, while a refusal still rolls
     * the whole thing back. The pre-write re-parse guard
     * ({@see assertBuffersReparse()}) speaks php-parser; this gate speaks
     * PHP itself, the belt for exactly the divergence class the finding
     * names (a body php-parser accepts that `php -l` refuses — the
     * abstract-method shape S46 names, injected bare returns, stub
     * tails). A failed lint throws the in-window cause clause; the
     * window catch turns it into the rollback and the composed loud
     * refusal, so "Applied" can never be printed over bytes the
     * interpreter itself rejects.
     *
     * @param list<string> $memberPaths the planned member files as landed
     * @throws \RuntimeException naming the first buffer the linter refuses
     */
    private function lintAppliedFiles(Cluster $cluster, string $functionPath, string $bootstrapPath, array $memberPaths): void
    {
        unset($cluster); // the composed refusal is built by the window catch; the clause voice stays path-first
        foreach ([$functionPath, $bootstrapPath, ...$memberPaths] as $path) {
            $verdict = self::lintFile($path);
            if ($verdict === null) {
                continue;
            }
            throw new \RuntimeException(sprintf(
                'the rewrite of %s failed the post-write `php -l` gate (%s)',
                $path,
                $verdict,
            ));
        }
    }

    /**
     * Run one `php -l` child over $path: closed stdin, non-blocking
     * drained pipes, wall deadline (the S53 child-harness doctrine rides
     * production here). Returns null on a clean pass — exit 0 AND the
     * linter's own success line NAMING $path — else the diagnostic text
     * the refusal carries. Fail-closed by construction: an unspawnable
     * child or an expired deadline is reported as a refusal, never waved
     * through.
     *
     * O-15 (php-dup-finder-output-017): the child speaks
     * `php -l -f <path>`, and the pass clause demands the linter echoed
     * THIS path. A dash-leading path passed bare (`-l <path>`) is eaten
     * as CLI options — `-draft.php`, `-data.php`, `-cache.php` and every
     * other name whose prefix is valid option letters fall through to
     * STDIN mode, where the closed pipe lints EMPTY code and answers
     * exit 0 + "No syntax errors detected in Standard input code" — the
     * success substring the old clause matched, without the file ever
     * being read (fail-open of the claimed-fail-closed gate,
     * host-proven on PHP 8.3.38; `-file.php` is worse yet: `f` grabs the
     * tail as a DIFFERENT file). The documented `-f <file>` force flag
     * consumes the next argv as the file unconditionally, so a dash-
     * leading name is really linted; the path-scoped pass clause is the
     * belt behind the belt — any future build (or option-munching shape)
     * that lands the child back in STDIN mode prints "in Standard input
     * code", never our path, so the fiction reads as a refusal. Note the
     * conventional `--` end-of-options separator is NOT this cure: PHP's
     * own grammar (`php [options] [-f] <file> [--] [args...]`) places it
     * AFTER the file, and `php -l -- <path>` was host-proven to fall to
     * the same STDIN false-success — it would have widened the fail-open
     * to every path instead of closing it.
     */
    private static function lintFile(string $path): ?string
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        error_clear_last();
        $proc = @proc_open([PHP_BINARY, '-l', '-f', $path], $descriptors, $pipes);
        if (!is_resource($proc)) {
            return sprintf('php -l could not be started: %s', self::describeLastFailure($path));
        }
        fclose($pipes[0]);
        foreach ([1, 2] as $fd) {
            stream_set_blocking($pipes[$fd], false);
        }

        $out = '';
        $err = '';
        $deadline = microtime(true) + self::LINT_TIMEOUT_S;
        $timedOut = false;
        while (true) {
            $out .= self::drainPipe($pipes[1]);
            $err .= self::drainPipe($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                $timedOut = true;
                break;
            }
            usleep(20_000);
        }
        $out .= self::drainPipe($pipes[1]);
        $err .= self::drainPipe($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        // proc_close is the authoritative reaper (S53 harness law): the
        // real exit code, never the -1 placeholder of a racy
        // proc_get_status.
        $exit = proc_close($proc);
        if ($timedOut) {
            return sprintf('the `php -l` child exceeded the %d s deadline and was killed', self::LINT_TIMEOUT_S);
        }
        if ($exit === 0 && str_contains($out, 'No syntax errors detected in ' . $path)) {
            return null;
        }
        $diagnostic = trim(str_replace("\n", ' ', $err !== '' ? $err : $out));

        return $diagnostic !== '' ? $diagnostic : sprintf('exit code %d', $exit);
    }

    /**
     * Read whatever a non-blocking pipe holds right now, up to
     * no-more-data; never waits (the deadline loop owns the waiting).
     *
     * @param resource $pipe
     */
    private static function drainPipe($pipe): string
    {
        $chunk = '';
        while (($data = fread($pipe, 8192)) !== false && $data !== '') {
            $chunk .= $data;
        }

        return $chunk;
    }

    /**
     * Restore every snapshotted path to its pre-first-write state and turn
     * the window failure into the final loud refusal.
     *
     * Per path: absent-before ⇒ removed if still there; present-before ⇒
     * re-written when the current bytes diverge, then re-read to prove the
     * restore landed. Directories the window itself created are removed
     * when empty. A restore that itself fails is reported honestly as
     * ROLLBACK INCOMPLETE — the exception never claims a clean tree it
     * does not have.
     *
     * @param array<string, string|false> $snapshot
     */
    private function rollbackWriteWindow(
        Cluster $cluster,
        array $snapshot,
        string $outDir,
        string $refactoredDir,
        bool $outCreated,
        bool $dirCreated,
        string $cause,
        string $backupDir = '',
        bool $backupCreated = false
    ): \RuntimeException {
        $restored = 0;
        /** @var list<string> $problems */
        $problems = [];

        foreach ($snapshot as $path => $original) {
            if ($original === false) {
                if (!is_file($path)) {
                    continue;
                }
                error_clear_last();
                if (@unlink($path)) {
                    ++$restored;
                    continue;
                }
                clearstatcache(true, $path);
                if (is_file($path)) {
                    $problems[] = sprintf('%s could not be removed (%s)', $path, self::describeLastFailure($path));
                }
                continue;
            }

            error_clear_last();
            $current = @file_get_contents($path);
            if ($current === $original) {
                continue; // the window never changed this path
            }
            try {
                // once-S32: the restore leg is a landing like every other —
                // atomic on local paths, so a kill DURING a rollback also
                // leaves each restored path whole (old bytes fully back or
                // fully not-yet-back), never torn.
                $this->placeLanding($path, $original);
            } catch (ReportWriteException $failure) {
                $problems[] = sprintf('%s could not be restored (%s)', $path, $failure->getMessage());
                continue;
            }
            error_clear_last();
            if (@file_get_contents($path) !== $original) {
                $problems[] = sprintf('restoring %s did not land byte-for-byte (%s)', $path, self::describeLastFailure($path));
                continue;
            }
            ++$restored;
        }

        // once-S04: a backup directory the window created is undone HERE,
        // before the artifact/outDir empty-dir removals — the backups'
        // files were already unlinked by the snapshot loop (they were
        // snapshotted as absent), and $outDir can only be reclaimed if
        // its backup child is gone first.
        if ($backupCreated) {
            $problem = $this->removeOwnEmptyDir($backupDir);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }
        if ($dirCreated) {
            $problem = $this->removeOwnEmptyDir($refactoredDir);
            if ($problem !== null) {
                $problems[] = $problem;
            }
            if ($outCreated) {
                $problem = $this->removeOwnEmptyDir($outDir);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }

        $outcome = $problems === []
            ? sprintf('write window rolled back, %d path(s) restored to their pre-write state.', $restored)
            : sprintf('ROLLBACK INCOMPLETE — %s; the tree may be PARTIALLY rewritten.', implode('; ', $problems));

        return new \RuntimeException(sprintf(
            'ApplyExtractor: refusing cluster %s — %s; %s',
            $cluster->id,
            $cause,
            $outcome,
        ));
    }

    /**
     * Remove a directory THIS window created, and only while it is empty —
     * a concurrent writer having filled it is a reason to keep it, not to
     * destroy foreign bytes. Returns null when there is nothing to report.
     */
    private function removeOwnEmptyDir(string $dir): ?string
    {
        if (!is_dir($dir)) {
            return null;
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return sprintf('could not inspect the created directory %s (%s)', $dir, self::describeLastFailure($dir));
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return null; // not ours to take — leave it, report nothing
            }
        }
        error_clear_last();
        if (@rmdir($dir)) {
            return null;
        }
        // clearstatcache before any post-mutation existence re-check:
        // PHP's stat cache is stale by design after unlink/rmdir, and an
        // un-cleared is_dir here could re-report a directory that a
        // concurrent actor already removed.
        clearstatcache(true, $dir);
        return is_dir($dir)
            ? sprintf('the created directory %s could not be removed (%s)', $dir, self::describeLastFailure($dir))
            : null;
    }

    /**
     * Group the cluster's members by file (first-appearance order) and plan
     * each file's full rewrite without touching the filesystem for writes.
     *
     * output-S49b: the walk is TWO phases. Phase one reads, parses and
     * locates EVERY member in every file — all locate-class refusals
     * (missing file, unreadable, unparseable, stale span, double claim,
     * abstract body) therefore precede all replacement-build refusals
     * (missing observed row, unparseable row, member attribution). Phase
     * two derives the cluster's promoted shared formals ONCE and builds
     * the rewrites. The promoted set is a cluster-level fact and must be
     * computed after every member's declaration evidence exists — the
     * phase split is what lets it.
     *
     * output-S03: the seam also owns the free-variable door. The
     * substitution-rooted artifact body (already hole-replaced, cloned,
     * pre-qualification) is walked after the promoted set exists, and any
     * read no artifact binding supplies refuses the cluster through
     * {@see FreeVariableApplyRefusal} — before phase two, so the refusal
     * lands while the write window is still closed.
     *
     * @param Node $artifactBody the hole-substituted generalized AST step 1
     *                           built — the very tree the artifact body is
     *                           lifted from
     *
     * @return array<string, array{original: string, rewritten: string}>
     *         file path => the bytes the plan read + the rewritten text
     */
    private function planRewrites(Cluster $cluster, string $funcName, Node $artifactBody): array
    {
        /** @var array<string, list<Block>> $byFile */
        $byFile = [];
        foreach ($cluster->members as $member) {
            $byFile[$member->file][] = $member;
        }

        /** @var array<string, array{original: string, stmts: list<Node\Stmt>, located: list<array{0: Block, 1: Node}>}> $contexts */
        $contexts = [];
        foreach ($byFile as $file => $members) {
            $contexts[$file] = $this->locateFileMembers($cluster, $file, $members);
        }

        // The promotion set the artifact's signature carries, derived with
        // the SAME reserved-name projection SignatureBuilder used — one
        // shared helper, so renderer and apply door cannot disagree on
        // which names the holes claim (the S49a handoff's silent
        // double-binding class). Member ASTs are current: phase one
        // hydrated every unloaded one from its located declaration node.
        //
        // Residual CLOSED (output-S03 / php-dup-finder-output-003): this
        // door used to bind promoted formals, holes and knobs and NOTHING
        // else. A shared formal the intersection law refuses (by-ref/
        // variadic/defaulted/attribute/flag/name-divergent) was still read
        // FREE by the template body whenever that body referenced it, and
        // the rewrite landed regardless — behavior-changing applied
        // artifact, the $row class the finding reproved (and which the old
        // negative pin testDivergingFormalNamesPromoteNothingAtTheCallSites
        // never executed). The full cure that rider banked for the next
        // door-owner lane is the scan below: every read of the hoisted
        // body that no promoted formal, hole projection, emitted-signature
        // parameter, in-region declaration or superglobal supplies now
        // throws the named {@see FreeVariableApplyRefusal} with zero files
        // written. The old "tolerated context binding" leg of that census
        // is CLOSED (O-05 / output-005): a hoisted body reading $this
        // throws its own named sibling {@see ThisContextApplyRefusal} —
        // the emitted artifact is a plain namespace-level function and
        // never receives the member's object.
        $promoted = ParamIntersection::promote(
            $cluster->members,
            SignatureBuilder::renderedHoleVars($cluster),
        );

        $freeVariables = $this->collectFreeVariableReads(
            $artifactBody,
            $this->boundArtifactNames($cluster, $promoted),
        );
        if (in_array('$this', $freeVariables, true)) {
            // O-05: the context leg speaks its own named voice, and it
            // LEADS — a body reading the object the hoist can never
            // receive is the dominant defect beside any ordinary free
            // reads it also carries (the precedence is pinned in the
            // door's belt arm).
            throw ThisContextApplyRefusal::forBody($cluster, $funcName);
        }
        if ($freeVariables !== []) {
            throw FreeVariableApplyRefusal::forNames($cluster, $funcName, $freeVariables);
        }

        $rewrites = [];
        foreach ($contexts as $file => $context) {
            $rewrites[$file] = $this->buildFileRewrite($cluster, $file, $context, $funcName, $promoted);
        }
        return $rewrites;
    }

    /**
     * The names the hoisted artifact runs bound (output-S03 door input).
     *
     * Three sources, unioned — each one the truth of a DIFFERENT layer, so
     * the door cannot be desynced by a renderer/projection disagreement in
     * any single one: the promoted shared formals (the set the call-site
     * rewrite passes), the hole-name projections (what
     * replaceHolesWithParams planted as Variables in the body), and the
     * EMITTED signature text (what buildFunctionFile's extractParameters
     * actually declares — the runtime binding truth, including knobs and
     * hand-built-cluster parameters the other two sets never saw).
     *
     * @param list<PromotedParam> $promoted
     * @return array<string, true> bare names, no sigil
     */
    private function boundArtifactNames(Cluster $cluster, array $promoted): array
    {
        $bound = [];
        foreach ($promoted as $param) {
            $bound[$param->name] = true;
        }
        foreach ($cluster->holes as $hole) {
            $bound[CodeParam::bareName($hole->suggestedName, $hole->placeholder)] = true;
        }

        $signatureParams = $this->extractParameters($cluster->signature);
        if ($signatureParams !== ''
            && preg_match_all('/\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/', $signatureParams, $matches) > 0
        ) {
            foreach ($matches[0] as $dollarName) {
                $bound[substr($dollarName, 1)] = true;
            }
        }

        return $bound;
    }

    /**
     * output-S03 — the free-variable scan over a planned artifact body.
     *
     * Walks the hole-substituted generalized AST with explicit SCOPE FRAMES
     * (one per function-like nesting level, the region itself frame zero):
     * a Variable occurrence is a READ unless the node context binds it
     * (plain assignment target, foreach key/value, catch, global/static,
     * parameter, closure `use`, destructuring bind), and a frame's leftover
     * reads — unbound by that frame's declarations — are free. The
     * bindings of an enclosing scope do NOT satisfy an inner frame: that
     * is exactly PHP's own rule, and the reason a member local read inside
     * a hoisted body (the repro's `$row`, assigned above the extracted
     * region, refused promotion, never declared inside it) is a bug the
     * artifact carries silently today.
     *
     * Frame kinds, mirroring PHP's real scoping: a closure gets its own
     * frame (only `use` imports cross it; the context leg rides the
     * class-scope ladder — a closure declared straight in the hoist has no
     * object to inherit and refuses, one declared inside a nested class's
     * method keeps that method's `$this` and stays lawful); an arrow
     * function's UNBOUND reads bubble to the parent frame
     * (arrow functions inherit the enclosing scope — fn($x) => $x + $y
     * resolves $y where the arrow stands, so the door must resolve it
     * against the region too); a nested Function_/ClassMethod frame stays
     * sealed (named functions and methods never see outer locals).
     *
     * Assignments bind, mutation reads: `$row['k'] = 1` READS $row (the
     * member's array it appends to), `$sum += 1` READS $sum, `$i++` READS
     * $i — a region that mutates a member local it never creates is the
     * exact defect class, and only `$target = …` with a bare Variable
     * target creates. Deconstructed targets (list/foreach-array patterns)
     * bind their leaves. Dynamic names ($$x) REFUSE conservatively — a
     * runtime-computed local's name cannot travel with the hoist — and the
     * inner expression is still walked, so a genuinely bound loop var
     * cannot launder a dynamic read.
     *
     * Static legs stay untouched by design (the non-revert census):
     * static-property fetches, class constants and global function names
     * are plain Name shapes this walk never resolves. `$this` is NOT a
     * tolerated leg (O-05), but it is not a sledgehammer either: the
     * token records only where NO enclosing frame binds an object. Frame
     * zero (the artifact context — a namespace-level function) is never
     * class-scoped, and the flag follows PHP's own ladder: nested class
     * methods bind their own `$this` (anonymous classes included — the
     * class expression rides the hoist and its methods execute
     * unchanged), closures/arrows inherit the frame they stand in, and a
     * named function clears the flag because no call ever hands it one.
     *
     * @param array<string, true> $boundNames the seed for the region frame
     * @return list<string> sorted, sigiled free-read tokens ('$row', '${dynamic}', '$this')
     */
    private function collectFreeVariableReads(Node $body, array $boundNames): array
    {
        /** @var list<ArtifactFrame> $frames */
        $frames = [new ArtifactFrame(binds: $boundNames)];
        /** @var array<string, true> $free */
        $free = [];

        $this->scanArtifactNode($body, 'root', $frames, $free);
        $this->popArtifactFrame($frames, $free);

        $names = array_keys($free);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * One node of the free-variable walk. $role tells the Variable branch
     * whether this occurrence binds or reads; 'root' marks the artifact's
     * own declaration — only its body lands (the template's parameters and
     * attributes are discarded at emit; the emitted signature was seeded
     * into frame zero instead); 'destructure' binds the
     * leaves of a list/array pattern.
     *
     * @param list<ArtifactFrame> $frames
     * @param array<string, true> $free
     */
    private function scanArtifactNode(Node $node, string $role, array &$frames, array &$free): void
    {
        if ($node instanceof Node\Expr\Variable) {
            $frame = $this->currentArtifactFrame($frames);
            if (!is_string($node->name)) {
                $free['${dynamic}'] = true;
                $this->scanArtifactNode($node->name, 'read', $frames, $free);

                return;
            }
            if ($node->name === 'this') {
                // O-05 (php-dup-finder-output-005): the context leg is no
                // longer tolerated WHERE THE ARTIFACT CANNOT CARRY IT. The
                // token records scope-faithfully: lawful only inside a
                // classScoped frame (a nested class's own method, or a
                // closure/arrow inheriting that scope — PHP hands `$this`
                // down exactly that ladder); every other frame, frame zero
                // included, is a read of an object the emitted
                // namespace-level function never receives, and
                // planRewrites answers the token with its own named door
                // ({@see ThisContextApplyRefusal}) ahead of the roster
                // voice. Assignment-role occurrences ($this = …) are
                // invalid PHP anyway; refusing them costs nothing sound.
                if (!$frame->classScoped) {
                    $free['$this'] = true;
                }

                return;
            }
            if (in_array($node->name, self::ARTIFACT_SUPER_GLOBALS, true)) {
                return;
            }
            if ($role === 'bind' || $role === 'destructure') {
                $frame->binds[$node->name] = true;
            } else {
                $frame->reads[$node->name] = true;
            }

            return;
        }

        if ($node instanceof Node\Param) {
            $this->scanArtifactNode($node->var, $role, $frames, $free);
            if ($node->default !== null) {
                $this->scanArtifactNode($node->default, 'read', $frames, $free);
            }

            return;
        }

        if ($node instanceof Node\FunctionLike) {
            if ($role === 'root') {
                // The template declaration contributes ONLY its body.
                // buildFunctionFile re-declares the artifact from the
                // emitted signature text, so the template's parameters,
                // defaults and attributes never land — the bound set seeded
                // into frame zero IS their replacement (output-S03). A read
                // of a divergent formal that survived hole substitution sits
                // in the stmts, where it is seen (and refused) as the free
                // member-local read it really is.
                $rootBody = $node instanceof Node\Expr\ArrowFunction
                    ? [$node->expr]
                    : ($node->getStmts() ?? []);
                foreach ($rootBody as $bodyNode) {
                    if ($bodyNode instanceof Node) {
                        $this->scanArtifactNode($bodyNode, 'read', $frames, $free);
                    } elseif (is_array($bodyNode)) {
                        foreach ($bodyNode as $inner) {
                            if ($inner instanceof Node) {
                                $this->scanArtifactNode($inner, 'read', $frames, $free);
                            }
                        }
                    }
                }

                return;
            }

            $enclosing = $this->currentArtifactFrame($frames);
            $frames[] = new ArtifactFrame(
                bubbles: $node instanceof Node\Expr\ArrowFunction,
                // O-05 class-scope ladder: a (possibly anonymous) class's
                // method binds its own object; closures and arrows inherit
                // the enclosing frame's flag exactly the way PHP hands
                // $this down; a named function never receives one.
                classScoped: match (true) {
                    $node instanceof Node\Stmt\ClassMethod => true,
                    $node instanceof Node\Expr\Closure,
                    $node instanceof Node\Expr\ArrowFunction => $enclosing->classScoped,
                    default => false,
                },
            );
            if ($node instanceof Node\Expr\Closure) {
                foreach ($node->uses as $use) {
                    $this->scanArtifactNode($use->var, 'bind', $frames, $free);
                    if ($use->var instanceof Node\Expr\Variable && is_string($use->var->name)) {
                        // the import is also a READ where the closure stands
                        $enclosing->reads[$use->var->name] = true;
                    }
                }
            }
            foreach ($node->getParams() as $param) {
                $this->scanArtifactNode($param, 'bind', $frames, $free);
            }

            $bodyNodes = [];
            if ($node instanceof Node\Expr\ArrowFunction) {
                $bodyNodes[] = $node->expr;
            } else {
                $bodyNodes = $node->getStmts() ?? [];
            }
            foreach ($bodyNodes as $bodyNode) {
                if ($bodyNode instanceof Node) {
                    $this->scanArtifactNode($bodyNode, 'read', $frames, $free);
                } elseif (is_array($bodyNode)) {
                    foreach ($bodyNode as $inner) {
                        if ($inner instanceof Node) {
                            $this->scanArtifactNode($inner, 'read', $frames, $free);
                        }
                    }
                }
            }

            foreach ($node->getSubNodeNames() as $name) {
                if (in_array($name, ['params', 'stmts', 'expr', 'body', 'uses', 'returnType', 'name'], true)) {
                    continue;
                }
                $this->scanArtifactChildren($node, $name, $frames, $free);
            }

            if ($role !== 'root') {
                $this->popArtifactFrame($frames, $free);
            }

            return;
        }

        if ($node instanceof Node\Stmt\Foreach_) {
            $this->scanArtifactNode($node->expr, 'read', $frames, $free);
            if ($node->keyVar !== null) {
                $this->scanArtifactNode($node->keyVar, 'destructure', $frames, $free);
            }
            $this->scanArtifactNode($node->valueVar, 'destructure', $frames, $free);
            $this->scanArtifactChildren($node, 'stmts', $frames, $free);

            return;
        }

        if ($node instanceof Node\Stmt\Catch_) {
            // php-parser 5: Catch_ carries a single capture target ($var —
            // Variable or List_/Array_ pattern), the multi-capture living
            // inside the pattern. PHP 8.0+ legal non-capturing typed catch
            // (`catch (\Exception)`) parses $var to NULL — nothing binds,
            // nothing reads, and the body leg walks on (the exact keyVar
            // guard idiom; output-S03 fix1, r1-M1).
            if ($node->var !== null) {
                $this->scanArtifactNode($node->var, 'destructure', $frames, $free);
            }
            $this->scanArtifactChildren($node, 'stmts', $frames, $free);

            return;
        }

        if ($node instanceof Node\Stmt\Global_) {
            $this->scanArtifactChildren($node, 'vars', $frames, $free, 'bind');

            return;
        }

        if ($node instanceof Node\Stmt\StaticVar) {
            $this->scanArtifactNode($node->var, 'bind', $frames, $free);
            if ($node->default !== null) {
                $this->scanArtifactNode($node->default, 'read', $frames, $free);
            }

            return;
        }

        if ($node instanceof Node\Expr\Assign) {
            $targetRole = match (true) {
                $node->var instanceof Node\Expr\Variable => 'bind',
                $node->var instanceof Node\Expr\Array_,
                $node->var instanceof Node\Expr\List_ => 'destructure',
                default => 'read',
            };
            $this->scanArtifactNode($node->var, $targetRole, $frames, $free);
            $this->scanArtifactNode($node->expr, 'read', $frames, $free);

            return;
        }

        if ($node instanceof Node\Expr\AssignRef) {
            $targetRole = match (true) {
                $node->var instanceof Node\Expr\Variable => 'bind',
                $node->var instanceof Node\Expr\Array_,
                $node->var instanceof Node\Expr\List_ => 'destructure',
                default => 'read',
            };
            $this->scanArtifactNode($node->var, $targetRole, $frames, $free);
            $this->scanArtifactNode($node->expr, 'read', $frames, $free);

            return;
        }

        if ($node instanceof Node\Expr\AssignOp
            || $node instanceof Node\Expr\PreInc
            || $node instanceof Node\Expr\PostInc
            || $node instanceof Node\Expr\PreDec
            || $node instanceof Node\Expr\PostDec
        ) {
            $this->scanArtifactNode($node->var, 'read', $frames, $free);
            if ($node instanceof Node\Expr\AssignOp) {
                $this->scanArtifactNode($node->expr, 'read', $frames, $free);
            }

            return;
        }

        if ($role === 'destructure'
            && ($node instanceof Node\Expr\Array_ || $node instanceof Node\Expr\List_)
        ) {
            foreach ($node->items as $item) {
                if ($item === null) {
                    continue;
                }
                if ($item->key !== null) {
                    $this->scanArtifactNode($item->key, 'read', $frames, $free);
                }
                $this->scanArtifactNode($item->value, 'destructure', $frames, $free);
            }

            return;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $this->scanArtifactChildren($node, $name, $frames, $free);
        }
    }

    /**
     * @param list<ArtifactFrame> $frames
     * @param array<string, true> $free
     */
    private function scanArtifactChildren(Node $node, string $slot, array &$frames, array &$free, string $role = 'read'): void
    {
        $child = $node->{$slot};
        if ($child instanceof Node) {
            $this->scanArtifactNode($child, $role, $frames, $free);

            return;
        }
        if (!is_array($child)) {
            return;
        }
        foreach ($child as $item) {
            if ($item instanceof Node) {
                $this->scanArtifactNode($item, $role, $frames, $free);
            }
        }
    }

    /**
     * The frame a write lands in — the stack top. The list is non-empty by
     * construction (collectFreeVariableReads seeds frame zero), and this
     * accessor says so in ONE typed place so every bind/read write keeps
     * the list<ArtifactFrame> shape for static analysis.
     *
     * @param list<ArtifactFrame> $frames
     */
    private function currentArtifactFrame(array $frames): ArtifactFrame
    {
        $frame = $frames === [] ? null : $frames[count($frames) - 1];
        if ($frame === null) {
            throw new \LogicException('the free-variable walk ran without a scope frame — the seed invariant broke');
        }

        return $frame;
    }

    /**
     * Close a scope frame: reads the frame's own declarations did not
     * satisfy are either freed (sealed frames) or bubbled to the enclosing
     * scope (arrow functions — PHP resolves them where the arrow stands).
     *
     * @param list<ArtifactFrame> $frames
     * @param array<string, true> $free
     */
    private function popArtifactFrame(array &$frames, array &$free): void
    {
        $frame = array_pop($frames);
        if ($frame === null) {
            return;
        }
        foreach (array_diff_key($frame->reads, $frame->binds) as $name => $_binding) {
            if ($frame->bubbles && $frames !== []) {
                $this->currentArtifactFrame($frames)->reads[$name] = true;

                continue;
            }
            $free['$' . $name] = true;
        }
    }

    /**
     * Phase one for one member file: the is_file/read/parse/locate leg of
     * the old planFileRewrite, verbatim diagnostics and all. Every member
     * of this file is located by node identity in this single parse; the
     * read bytes and the tree ride out with the context so phase two never
     * re-reads (the plan's one read serves both legs — output-004 half B).
     *
     * Hydration (output-S49b): when a member arrives with an unloaded AST —
     * the lazyAst/BlockAstLoader world, where RefactorStage::rebaseClusters
     * re-anchors content-bound members only up to the fork boundary — the
     * located node IS that member's declaration root in a fresh tree of the
     * very file about to be rewritten. Filling it (Block::$ast is
     * public-mutable by design, AGENTS.md) follows the loader idiom
     * narrower than a re-anchor: ParamIntersection then reads the same
     * parameters the written artifact will receive, instead of inventing
     * nothing from null and desyncing against a signature that promotes.
     *
     * @param list<Block> $members
     * @return array{original: string, stmts: list<Node\Stmt>, located: list<array{0: Block, 1: Node}>}
     */
    private function locateFileMembers(Cluster $cluster, string $file, array $members): array
    {
        // Silent return, old :332-334 — now a named refusal.
        if (!is_file($file)) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — member file %s does not exist (%s); no files were written.',
                $cluster->id,
                $file,
                self::describeMember($members[0]),
            ));
        }

        // Silent return, old :337-339 — now a named refusal with the
        // suppressed diagnostic (the @ keeps the warning off the user's
        // stream; it rides the exception message instead).
        error_clear_last();
        $code = @file_get_contents($file);
        if ($code === false) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — member file %s could not be read (%s); no files were written.',
                $cluster->id,
                $file,
                self::describeLastFailure($file),
            ));
        }

        // Silent return, old :343-345 — now a named refusal carrying the
        // php-parser reason.
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        if ($stmts === null) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — member file %s could not be parsed (%s); no files were written.',
                $cluster->id,
                $file,
                $parser->lastError?->getMessage() ?? 'unknown parse error',
            ));
        }

        // Node-identity collection (old :349-351 silent miss — now named):
        // every member of this file is located in THIS single parse, before
        // any rewrite reshapes the text.
        /** @var array<int, Block> $claimants spl_object_id(target) => first claimant */
        $claimants = [];
        /** @var list<array{0: Block, 1: Node}> $located */
        $located = [];
        foreach ($members as $member) {
            $targetNode = $this->findNodeInStmts($stmts, $member);
            if ($targetNode === null) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — no %s node at lines %d-%d in %s (member %s); '
                    . 'the extraction is stale against the file on disk. No files were written.',
                    $cluster->id,
                    $member->kind,
                    $member->range->start,
                    $member->range->end,
                    $file,
                    self::describeMember($member),
                ));
            }
            $targetId = spl_object_id($targetNode);
            if (isset($claimants[$targetId])) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — two members address the same node at lines %d-%d in %s (%s and %s); '
                    . 'no files were written.',
                    $cluster->id,
                    $member->range->start,
                    $member->range->end,
                    $file,
                    self::describeMember($claimants[$targetId]),
                    self::describeMember($member),
                ));
            }
            $claimants[$targetId] = $member;
            // output-002 (S46): a ClassMethod whose declaration carries no
            // body (abstract, or an interface member) cannot receive a
            // delegating one — printing `abstract public function x() {
            // return ...; }` is text php -l refuses while php-parser
            // accepts it, so the re-parse guard could not catch the lie.
            // Refused at collection, before any replacement is built.
            if ($targetNode instanceof Node\Stmt\ClassMethod && $targetNode->stmts === null) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — method member %s in %s is abstract or interface-typed; it has '
                    . 'no body to replace with a delegating one, so the cluster cannot be applied without breaking the '
                    . 'declaration; no files were written.',
                    $cluster->id,
                    self::describeMember($member),
                    $file,
                ));
            }
            if ($member->ast === null) {
                $member->ast = $targetNode;
            }
            // output-S04 door floor: clean statement regions hoist through
            // the wrapped call (buildCallReplacement), but a region whose
            // body RETURNS to the enclosing scope or binds a REFERENCE
            // across its edge would be rewritten into different behavior —
            // the call statement swallows the value and the early exit
            // alike, a by-ref rebinds through the artifact parameter copy.
            // Refused at collection, named, zero writes: this phase runs
            // long before the write window opens.
            $hazard = self::regionHoistHazard($member->kind, $targetNode);
            if ($hazard !== null) {
                throw RegionKindApplyRefusal::forHazard($cluster, $member, $hazard);
            }
            // O-03 (php-dup-finder-output-003): the write-back door leg,
            // composed BEHIND the return/by-ref hazards above (control-flow
            // and reference losses own those shapes first). A region that
            // re-binds a slot strands the write on hoist: the assignment
            // lands in the artifact-local copy and the caller-side variable
            // never sees the update. Two faces, one refusal — the member
            // scope touches the name outside the region, or the region's
            // first touch of it is a READ of the value the surrounding
            // scope holds (a read that survives as the artifact's own
            // never-seeded local). Refused at collection, named, zero
            // writes, the same voice as the constant-row leg below.
            if (in_array($member->kind, self::REGION_STATEMENT_KINDS, true)) {
                $strand = self::regionWriteBackStrand($stmts, $targetNode);
                if ($strand !== null) {
                    throw new \RuntimeException(sprintf(
                        'ApplyExtractor: refusing cluster %s — the %s region at lines %d-%d in %s re-binds %s, %s; '
                        . 'the hoist moves that write into the artifact-local copy and the caller-side variable '
                        . 'never sees the update; no files were written.',
                        $cluster->id,
                        $member->kind,
                        $member->range->start,
                        $member->range->end,
                        $file,
                        self::variableText($strand[0]),
                        'cold' === $strand[1]
                            ? 'whose value the region first reads from the scope around it'
                            : 'which the member scope touches outside the region',
                    ));
                }
            }
            $located[] = [$member, $targetNode];
        }

        return ['original' => $code, 'stmts' => $stmts, 'located' => $located];
    }

    /**
     * Phase two for one member file: build every member's replacement from
     * the located pairs, apply them by node identity in one traversal,
     * count-verify and prettyPrint once. The transactional posture is
     * unchanged from output-004 — a PlacementMiss or count mismatch still
     * refuses loudly with zero bytes written (the caller holds every file's
     * plan before its first landing).
     *
     * @param array{original: string, stmts: list<Node\Stmt>, located: list<array{0: Block, 1: Node}>} $context
     * @param list<PromotedParam> $promoted
     * @return array{original: string, rewritten: string}
     */
    private function buildFileRewrite(Cluster $cluster, string $file, array $context, string $funcName, array $promoted): array
    {
        /** @var array<int, Node> $replacements spl_object_id(target) => replacement */
        $replacements = [];
        foreach ($context['located'] as [$member, $targetNode]) {
            $replacements[spl_object_id($targetNode)] =
                $this->buildCallReplacement($funcName, $cluster, $member, $targetNode, $promoted);
        }

        $newStmts = $this->replaceNodesInStmts($context['stmts'], $replacements, $cluster, $file);
        // once-S75 (php-dup-finder-once-148): the reprint rides the MEMBER
        // file's own dominant EOL, not a flat "\n" join. The old shape was
        // whole-file silent reformatting on the EOL axis: a CRLF-authored
        // source came back from --apply LF-joined, and a file whose
        // heredoc interiors legitimately carried their raw CRLF bytes came
        // back mixed-EOL. The printer's native newline option moves only
        // structural breaks — comment and string interiors re-emit the
        // bytes the parse stored, so no post-hoc byte surgery is needed
        // (and heredoc contents are never corrupted). Dominance is decided
        // on the bytes the plan read; CRLF wins only on a strict majority,
        // so LF-authored and tie-flattened sources keep the historic
        // LF reprint byte-for-byte.
        $printer = $this->printerForEol(self::dominantEol($context['original']));
        return ['original' => $context['original'], 'rewritten' => $printer->prettyPrintFile($newStmts)];
    }

    /**
     * once-S75 (php-dup-finder-once-148): the newline class that dominates
     * a file's bytes. CRLF endings are counted as one event, so the LF
     * tally is the remainder; CRLF wins only on a STRICT majority — an
     * exact tie or any LF-dominant source returns "\n", which is the
     * historic reprint, unchanged.
     */
    private static function dominantEol(string $bytes): string
    {
        $crlf = substr_count($bytes, "\r\n");
        $bareLf = substr_count($bytes, "\n") - $crlf;

        return $crlf > $bareLf ? "\r\n" : "\n";
    }

    /**
     * once-S75 (php-dup-finder-once-148): the reprint printer for one
     * newline class. `newline` is php-parser's own option (it validates
     * the two admitted spellings and rejects anything else), and the LF
     * arm is exactly what the default construction yields — the cache
     * simply pays for each class once per window.
     */
    private function printerForEol(string $eol): Standard
    {
        return $this->eolPrinters[$eol] ??= new Standard(['newline' => $eol]);
    }

    /** Compact member label for diagnostics: kind, name (or class), span. */
    private static function describeMember(Block $member): string
    {
        return sprintf(
            '%s %s [%d-%d]',
            $member->kind,
            $member->name ?? $member->class ?? 'anonymous',
            $member->range->start,
            $member->range->end,
        );
    }

    /**
     * output-010 (S52): put every file this window GENERATES on
     * GENERATED_FILE_MODE. Members are untouched — rewritten in place,
     * they keep the mode the repository gave them (the finding names only
     * generated files). The once-S04 backups left this leg at once-S33:
     * they are the user's own bytes, so they inherit their source's mode
     * through {@see chmodBackups()} instead. A refused chmod aborts the
     * window from the inside: the throw rides the existing catch, the
     * snapshots go back, and the loud refusal names the mode that could
     * not be set — never a silent world-state downgrade of the tree.
     *
     * @param list<string> $generatedPaths
     */
    private function chmodGenerated(array $generatedPaths): void
    {
        foreach ($generatedPaths as $path) {
            error_clear_last();
            if (!@chmod($path, self::GENERATED_FILE_MODE)) {
                throw new \RuntimeException(sprintf(
                    'the generated file %s could not be set to mode %s (%s)',
                    $path,
                    substr(sprintf('%o', self::GENERATED_FILE_MODE), -4),
                    self::describeLastFailure($path),
                ));
            }
        }
    }

    /**
     * once-S33 (php-dup-finder-once-057): put every backup this window
     * lands on the mode of the member file it preserves. A backup is not a
     * generated file — it holds the user's own original bytes — so forcing
     * it to GENERATED_FILE_MODE quietly widened their privacy: a 0600
     * source left a group-readable 0644 undo inside the 0775 target tree.
     * The mode comes from a fresh stat of the source member; members land
     * with the mode they arrived with (in place before once-S32, re-applied
     * across the atomic replace since, and this leg runs after every
     * landing), and the S52 member-mode leg pins that they keep the mode
     * they arrived with, so that stat IS the source's mode. A
     * member with no readable mode refuses the window rather than leaving
     * the evidence on whatever the umask gave it, and a refused chmod
     * aborts from the inside exactly like {@see chmodGenerated()}: the
     * snapshots go back, the loud failure names the mode that was asked
     * for. Only the permission bits ride (0o777 mask) — no setuid/sticky
     * inheritance.
     *
     * @param array<string, string> $backups member file => backup path
     */
    private function chmodBackups(array $backups): void
    {
        foreach ($backups as $file => $backupPath) {
            clearstatcache(true, $file);
            error_clear_last();
            $sourceMode = @fileperms($file);
            if ($sourceMode === false) {
                throw new \RuntimeException(sprintf(
                    'no mode could be read from the member file %s (stat failed); refusing to leave its backup %s '
                    . 'on the umask mode (%s)',
                    $file,
                    $backupPath,
                    self::describeLastFailure($file),
                ));
            }
            $mode = $sourceMode & 0o777;
            error_clear_last();
            if (!@chmod($backupPath, $mode)) {
                throw new \RuntimeException(sprintf(
                    'the backup file %s could not be set to mode %s (%s)',
                    $backupPath,
                    substr(sprintf('%o', $mode), -4),
                    self::describeLastFailure($backupPath),
                ));
            }
        }
    }

    /**
     * Pull the diagnostic behind the most recent @-guarded call on $path.
     * error_clear_last() runs right before each guarded call, so
     * error_get_last() is fresh; the "<op>(<path>): " preamble PHP prepends
     * is trimmed because the surrounding message already names the path.
     */
    private static function describeLastFailure(string $path): string
    {
        $failure = error_get_last();
        $message = is_array($failure) ? $failure['message'] : '';
        foreach (['file_get_contents', 'mkdir', 'unlink', 'rmdir', 'scandir', 'chmod'] as $op) {
            $preamble = sprintf('%s(%s): ', $op, $path);
            if (str_starts_with($message, $preamble)) {
                $message = substr($message, strlen($preamble));
                break;
            }
        }
        return $message !== '' ? $message : 'no diagnostic recorded';
    }

    /**
     * Replace nodes at hole paths with the bindings the artifact body runs:
     * required holes receive a Variable naming their parameter, optional_block
     * holes receive a GATED STATEMENT — `if ($knob) { <the segment> }` built
     * at the terminal slot (output-S01; the bare knob read used to DELETE the
     * segment standing there).
     */
    private function replaceHolesWithParams(Cluster $cluster): Node
    {
        $root = Normalizer::deepClone($cluster->generalizedAst);

        if ($cluster->holePaths === [] || $cluster->holes === []) {
            return $root;
        }

        // Build pathKey => Hole map.
        /** @var array<string, Hole> $pathKeyToHole */
        $pathKeyToHole = [];
        foreach ($cluster->holes as $hole) {
            if (isset($cluster->holePaths[$hole->placeholder])) {
                $pathKey = $this->pathKey($cluster->holePaths[$hole->placeholder]);
                $pathKeyToHole[$pathKey] = $hole;
            }
        }

        // For each hole path, navigate to that position in the cloned AST and replace.
        foreach ($pathKeyToHole as $pathKey => $hole) {
            $path = $cluster->holePaths[$hole->placeholder];
            $knobName = CodeParam::bareName($hole->suggestedName, $hole->placeholder);
            $placement = 'optional_block' === $hole->kind
                ? $this->optionalGate($cluster, $hole, $pathKey, $knobName)
                : new Node\Expr\Variable($knobName);
            try {
                $this->setNodeAtPath($root, $path, $placement);
            } catch (PlacementMiss $miss) {
                // output-005: the old walker returned SILENTLY on every
                // miss class, so an unreplaced hole reached disk inside a
                // rewritten body — invisible partial application, the
                // exact family this kills. A hole path that does not
                // describe a slot is a contract violation between
                // AntiUnifier's walk and this template: refuse the cluster
                // loudly, before any file is even planned.
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — %s; the hole paths and the generalized AST of this cluster disagree; no files were written.',
                    $cluster->id,
                    $miss->getMessage(),
                ));
            } catch (\Throwable $failure) {
                if (!$failure instanceof \TypeError) {
                    throw $failure;
                }
                // O-07 (php-dup-finder-output-007): the slot EXISTS but is
                // a typed property the placeholder cannot legally occupy —
                // the legacy ConstFetch::$name path the AntiUnifier lift
                // now retires at the mint, and the sibling typed shapes it
                // deliberately keeps as refusals (ClassConstFetch::$name,
                // Param::$type, Arg::$name). PHP's typed-property
                // enforcement threw a raw TypeError here ('Cannot assign
                // Variable to property ...') and the apply summary carried
                // it unclassified beside the named doors; from now on the
                // eleventh family door speaks instead.
                throw TypedSlotApplyRefusal::forHole($cluster, $hole, $this->pathKey($path));
            }
        }

        return $root;
    }

    /**
     * The optional_block substitution (output-S01 / php-dup-finder-output-001).
     *
     * The knob parameter tells the artifact whether THIS call came from a
     * member that carried the segment (S45/S27: the delegating call passes
     * true, the short member passes false) — so the hole position must run
     * the template's own statement under the knob, not discard it. The
     * builder is applied at the terminal slot, where the content about to be
     * replaced is in hand: the statement rides into a new `Stmt\If_` guarded
     * by the knob Variable, and the printer round-trips it like any other
     * statement (member-file reprints keep their dominant-EOL leg, S75).
     *
     * A slot that does not hold a Node\Stmt cannot carry a gated statement —
     * the shape AntiUnifier never mints (LCS aligns statement lists and emits
     * one hole per unmatched POSITION), but a hand-built or future hole must
     * not resurrect the silent drop, so it refuses the cluster through
     * {@see OptionalBlockApplyRefusal} before anything is assigned.
     *
     * @param string $knobName the artifact parameter the gate reads (bare, no sigil —
     *                         the same projection the knob formal and the S45 call rows use)
     */
    private function optionalGate(Cluster $cluster, Hole $hole, string $pathKey, string $knobName): \Closure
    {
        return function (mixed $slot) use ($cluster, $hole, $pathKey, $knobName): Node {
            if (!$slot instanceof Node\Stmt) {
                throw OptionalBlockApplyRefusal::forHole($cluster, $hole, $pathKey, $knobName, get_debug_type($slot));
            }

            return new Node\Stmt\If_(new Node\Expr\Variable($knobName), ['stmts' => [$slot]]);
        };
    }

    /**
     * Set the node at $path to $replacement by traversing from $root.
     *
     * output-005 rewrite. The old walker consumed a (property, index) pair
     * greedily and then treated the element right after the pair as "parent
     * reached" — so the standard 2-segment hole path ['stmts', 0] descended
     * INTO the statement it was meant to replace and wrote the replacement
     * inside that statement's own first array subnode (or nowhere): one
     * level too deep, hole silently dropped. Every miss class — unknown
     * property, stale index, bare-int key, non-Node slot, descent through
     * null — simply RETURNED, so a body whose holes were never replaced
     * still reached disk.
     *
     * The contract, restated honestly (this IS the AntiUnifier contract —
     * semantics unchanged, now actually enforced): every segment is a
     * SUBNODE NAME of the node in hand, and an array property is followed
     * by its int index. Navigation stops at the node OWNING the terminal
     * slot: a terminal (property, index) pair assigns $owner->$prop[$index]
     * WITHOUT descending into the element being replaced. Any miss throws
     * PlacementMiss naming the path and the reason; no silent returns are
     * left in this method.
     *
     * Statement-slot honesty: when the slot holds a Node\Stmt and the
     * replacement is a bare Node\Expr, the replacement lands wrapped in
     * Node\Stmt\Expression — a bare expression printed into a statement list
     * has no terminator (the probe body `if ($s > 10) { $includeExtra }`
     * failed `php -l`), which the pre-write re-parse guard would otherwise
     * refuse the whole cluster for. That is simply how a statement slot must
     * be written. Since output-S01 the optional_block hole no longer arrives
     * as a bare knob Variable: it arrives as a builder (below) that reads the
     * statement it is about to replace and returns a gated `Stmt\If_`
     * carrying it, so the segment survives the substitution instead of being
     * deleted by it.
     *
     * @param Node $root the generalized AST clone the holes are placed into
     * @param list<int|string> $path hole path exactly as AntiUnifier produced it
     * @param Node|\Closure(mixed): Node $replacement the parameter Variable standing
     *                            in for a value hole, or the terminal-slot
     *                            builder for an optional_block hole
     * @throws PlacementMiss on every miss class
     */
    private function setNodeAtPath(Node $root, array $path, Node|\Closure $replacement): void
    {
        $count = count($path);
        if ($count === 0) {
            throw new PlacementMiss(sprintf(
                'hole placement failed at <empty path>: a hole path must address at least one slot on %s',
                AstSerializer::shortType($root),
            ));
        }

        $owner = $root;
        $i = 0;

        // Walk every step EXCEPT the terminal slot: a string followed by an
        // int consumes both (descend $prop[$index]) — unless the pair ENDS
        // the path, in which case the pair is the terminal slot itself and
        // $owner stays right here (the old greedy descent is the bug).
        while ($i < $count - 1) {
            $segment = $path[$i];
            $this->assertSubnode($owner, $segment, $i, $path);
            $value = $owner->$segment;

            if ($i + 1 < $count && is_int($path[$i + 1])) {
                $index = $path[$i + 1];
                if (!is_array($value)) {
                    throw new PlacementMiss(sprintf(
                        'hole placement failed at %s: %s->%s is %s, not an array to index',
                        $this->pathKey($path),
                        AstSerializer::shortType($owner),
                        (string) $segment,
                        get_debug_type($value),
                    ));
                }
                if (!array_key_exists($index, $value)) {
                    throw new PlacementMiss(sprintf(
                        'hole placement failed at %s: %s->%s has no index %d',
                        $this->pathKey($path),
                        AstSerializer::shortType($owner),
                        (string) $segment,
                        $index,
                    ));
                }
                if (!$value[$index] instanceof Node) {
                    throw new PlacementMiss(sprintf(
                        'hole placement failed at %s: %s->%s[%d] holds %s, not a node',
                        $this->pathKey($path),
                        AstSerializer::shortType($owner),
                        (string) $segment,
                        $index,
                        get_debug_type($value[$index]),
                    ));
                }
                if ($i + 2 === $count) {
                    // Terminal pair: replace the SLOT ($prop[$index]),
                    // not the element currently in it. A builder sees the
                    // element it is about to replace (output-S01 gate).
                    $this->placeIntoSlot($owner, (string) $segment, $index, $value[$index],
                        $this->materializeReplacement($replacement, $value[$index]), $path);
                    return;
                }
                $owner = $value[$index];
                $i += 2;
                continue;
            }

            if (!$value instanceof Node) {
                throw new PlacementMiss(sprintf(
                    'hole placement failed at %s: cannot descend through %s->%s (%s is not a node)',
                    $this->pathKey($path),
                    AstSerializer::shortType($owner),
                    (string) $segment,
                    get_debug_type($value),
                ));
            }
            $owner = $value;
            $i++;
        }

        // Terminal: $owner OWNS the slot named by the last element.
        $terminal = $path[$count - 1];
        $this->assertSubnode($owner, $terminal, $count - 1, $path);
        $slot = $owner->$terminal;

        if ($slot instanceof Node || $slot === null) {
            // A null slot is still a slot the path legitimately addresses.
            $this->placeIntoSlot($owner, (string) $terminal, null, $slot,
                $this->materializeReplacement($replacement, $slot), $path);
            return;
        }

        if (is_array($slot)) {
            throw new PlacementMiss(sprintf(
                'hole placement failed at %s: "%s" addresses the whole array property on %s, not one of its slots — a hole path carries its index',
                $this->pathKey($path),
                (string) $terminal,
                AstSerializer::shortType($owner),
            ));
        }

        throw new PlacementMiss(sprintf(
            'hole placement failed at %s: %s->%s holds %s — a hole slot must hold a node or null',
            $this->pathKey($path),
            AstSerializer::shortType($owner),
            (string) $terminal,
            get_debug_type($slot),
        ));
    }

    /**
     * Every hole-path segment must name a subnode of the node in hand — a
     * bare array index addresses nothing. (The deleted getArrayChild /
     * setArrayChild pair was the opposite: name-BLIND, it picked the node's
     * FIRST array-valued subnode, so TryCatch's `stmts` and `catches` — or
     * For's `init` and `cond` — were indistinguishable to it. Property
     * names do the talking now.)
     *
     * @param list<int|string> $path
     * @throws PlacementMiss
     */
    private function assertSubnode(Node $node, int|string $segment, int $position, array $path): void
    {
        if (is_string($segment) && in_array($segment, $node->getSubNodeNames(), true)) {
            return;
        }
        throw new PlacementMiss(is_string($segment)
            ? sprintf(
                'hole placement failed at %s: %s has no subnode "%s"',
                $this->pathKey($path),
                AstSerializer::shortType($node),
                $segment,
            )
            : sprintf(
                'hole placement failed at %s: position %d is array index %d with no property name before it — hole paths address subnode properties by name',
                $this->pathKey($path),
                $position,
                $segment,
            ));
    }

    /**
     * Resolve a replacement at its terminal slot: a Node is the placement as
     * built; a Closure builds it FROM the content the placement is about to
     * replace (the optional_block gate of output-S01 — refusal happens here,
     * before any assignment, so an uncarrable hole mutates nothing).
     *
     * @param Node|\Closure(mixed): Node $replacement
     */
    private function materializeReplacement(Node|\Closure $replacement, mixed $slot): Node
    {
        return $replacement instanceof \Closure ? $replacement($slot) : $replacement;
    }

    /**
     * Assign $replacement into $owner->$prop (one $index of an array
     * property when given) and READ THE SLOT BACK, demanding identity with
     * what was written — then the placement is a fact, not a hope. Typed
     * array properties (php-parser v5 If_::$stmts) reject wrong shapes
     * natively; every other surprise is caught here rather than reaching
     * the printer.
     *
     * @param list<int|string> $path
     * @throws PlacementMiss
     */
    private function placeIntoSlot(Node $owner, string $prop, ?int $index, mixed $slot, Node $replacement, array $path): void
    {
        $target = $replacement;
        if ($slot instanceof Node\Stmt && $replacement instanceof Node\Expr) {
            // Statement slot + bare expression: wrap or the printed body
            // lacks its terminator — see setNodeAtPath(). Since output-S01
            // the optional-block hole arrives pre-wrapped (a gated Stmt\If_);
            // this arm still carries every other bare-expression placement.
            $target = new Node\Stmt\Expression($replacement);
        }

        if ($index === null) {
            $owner->$prop = $target;
            $landed = $owner->$prop ?? null;
        } else {
            $owner->$prop[$index] = $target;
            $after = $owner->$prop ?? null;
            $landed = is_array($after) ? ($after[$index] ?? null) : null;
        }

        if (!$landed instanceof Node || $landed !== $target) {
            throw new PlacementMiss(sprintf(
                'hole placement failed at %s: assigning %s->%s%s did not land (the slot now holds %s)',
                $this->pathKey($path),
                AstSerializer::shortType($owner),
                $prop,
                $index === null ? '' : '[' . $index . ']',
                get_debug_type($landed),
            ));
        }
    }

    /** @param list<int|string> $path */
    private function pathKey(array $path): string
    {
        return implode('/', array_map('strval', $path));
    }

    /**
     * The name the extraction declares. output-003: one builder with the
     * reporter's hint — the name is FunctionNameRegistry::nameOf() when
     * the signature parses, and a CLUSTER-SCOPED fallback otherwise, so
     * an unparseable signature can never emit a call to a name that
     * silently collides across clusters (the old fixed
     * 'extractedFunction' was one such collision waiting to happen).
     */
    private function extractFunctionName(string $signature, string $clusterId = ''): string
    {
        // output-S37: signature is like "function notifyByThreshold(mixed $threshold): mixed"
        return FunctionNameRegistry::nameOf($signature) ?? 'f_' . $clusterId;
    }

    /**
     * Comment-safe projection of run-carried text into an emitted docblock
     * (php-dup-finder-output-006 / php-dup-finder-once-078, O-06).
     *
     * The cluster id and signature are free public fields: the worker wire
     * enriches signature after pairing and the ClusterCache round-trips
     * both with NO shape screen, so a `*\/`-bearing value reaches every
     * sink verbatim. Inside the emitted `/** … *\/` a raw `*\/` closes the
     * comment mid-line and the rest of the artifact turns into top-level
     * CODE — a host-verified `POPPED` execution. Both reparse backstops
     * stayed green on that shape because an escaped docblock still parses
     * (`echo` is a legal statement): syntactic validation cannot see a
     * comment-boundary escape, so the value must be comment-safe AT THE
     * SINK. This venue is the one projection all three docblock-bearing
     * emitters route through (here, RefactorPatchReporter's `+` preview
     * leg, RefactorTestReporter's class-docblock leg).
     *
     * Two arms, in this order:
     *
     *  - ControlText::substitute() — the four forge bytes (NUL/LF/CR/ESC)
     *    become U+FFFD, so a value can neither split the artifact line nor
     *    drive a terminal that cats it. Clean text is untouched, so every
     *    shipped ('F' + hex) id and every synthesised signature passes
     *    BYTE-IDENTICAL — the projection is visible to the operator only
     *    on hostile values.
     *  - one left-to-right, non-overlapping pass over `*\/` and `/*`
     *    (the scan is leftmost-first: an asterisk-slash-asterisk run
     *    consumes as `*\/` then a lone
     *    `/`), splitting each pair with a space and trailing one: `*\/`
     *    becomes asterisk-space-slash-space, `/*` becomes the same shape
     *    around its slash-star pair.
     *
     * No substitution boundary can re-form a token. Every `/` the output
     * carries is either region-padded (followed and preceded by a space
     * inside its pair) or a survivor original byte — and a survivor `/`
     * cannot sit right after a `*` (that pair matched first, leftmost),
     * cannot sit right after a region (every region ENDS in a space), and
     * cannot sit right before a region's leading `*` (`/` + `*` matched
     * as `/*` at the slash). Symmetrically no output `*` is ever directly
     * followed by `/`: survivors lose that pair to the match, region `*`
     * s are always space-padded, and a survivor `*` before a region can
     * only meet a region starting with `/` — impossible, since `*` + `/`
     * matched at the `*`. So the emitted file holds exactly ONE comment
     * opener and ONE closer around the interpolated field whatever the
     * value carries — the belt pins this arithmetic, plus `php -l`.
     *
     * Idempotent: the sweep over an already-safe value matches nothing,
     * so composing with itself (or with a caller's later pass over the
     * finished artifact) cannot double-split anything.
     */
    public static function commentSafeText(string $text): string
    {
        $split = preg_replace_callback(
            '~\*/|/\*~',
            /** @param array<int, string> $m */
            static fn (array $m): string => $m[0][0] . ' ' . $m[0][1] . ' ',
            ControlText::substitute($text),
        );
        if ($split === null) {
            // Same fail-loud law as ControlText::visibleControlBytes(): a
            // sanitizer that answered with the UNSCRUBBED text on a PCRE
            // internal error would launder the escape back in.
            throw new \RuntimeException('phpdup: comment-boundary sweep failed: ' . preg_last_error_msg());
        }
        return $split;
    }

    private function buildFunctionFile(string $funcName, Node $modifiedAst, Cluster $cluster): string
    {
        $params = $this->extractParameters($cluster->signature ?? '');
        $memberCount = count($cluster->members);

        // output-S02 (php-dup-finder-output-002), the printing belt: the
        // body lands inside `namespace Refactored;`, so EVERY unqualified
        // call left in it would resolve relatively first — a hoisted
        // `error_log(...)` would chase a generated \Refactored\error_log
        // that may or may not exist (and for the self-called name class,
        // resolve straight back into infinite recursion). Qualifying all
        // unqualified FuncCall names at emission is generic: it protects
        // any future name source and any function name, with no builtin
        // list to go stale. Names already qualified (relative or fully)
        // keep their spelling — this leg admits no scope-resolution guesses.
        $this->qualifyUnqualifiedCalls($modifiedAst);

        // Extract the statements from the modified AST to use as function
        // body. output-005: if extraction cannot produce a body, the
        // CLUSTER is refused before a byte of the plan exists. The old
        // behaviour was the loud kind of silence: catch everything, print
        // a body-extraction-failed comment stub AS THE BODY, and write a
        // production file claiming to be an abstraction it was not.
        try {
            $bodyLines = $this->extractBodyLines($modifiedAst);
        } catch (\Throwable $failure) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — body extraction failed (%s); no files were written.',
                $cluster->id,
                $failure->getMessage(),
            ));
        }

        $lines = [
            '<?php',
            'declare(strict_types=1);',
            '',
            'namespace ' . self::ARTIFACT_NAMESPACE . ';',
            '',
            '/**',
            ' * Auto-generated abstraction for phpdup cluster ' . self::commentSafeText($cluster->id) . '.',
            " * Extracted from {$memberCount} members via anti-unification — REVIEW BEFORE MERGE.",
            ' *',
            ' * Original signature: ' . self::commentSafeText((string) ($cluster->signature ?? '')),
            ' */',
            "function {$funcName}({$params}): mixed",
            '{',
            ...$bodyLines,
            '}',
        ];

        return implode("\n", $lines) . "\n";
    }

    /**
     * Rewrite every unqualified function-call name in the hoisted template
     * to its fully-qualified spelling (output-S02). The walker visits all
     * subnodes, array elements included (the mineTokens grammar); only bare
     * `foo` name nodes are touched — `Name::isUnqualified()` alone also
     * accepts single-segment FullyQualified (`\foo`) and Relative
     * (`namespace\foo`) spellings, which resolve differently already.
     * Mutates the node in place — callers hand in a private deep clone.
     */
    private function qualifyUnqualifiedCalls(Node $node): void
    {
        if (
            $node instanceof Node\Expr\FuncCall
            && $node->name instanceof Node\Name
            && !$node->name instanceof Node\Name\FullyQualified
            && !$node->name instanceof Node\Name\Relative
            && $node->name->isUnqualified()
        ) {
            $node->name = new Node\Name\FullyQualified($node->name->getParts(), $node->name->getAttributes());
        }
        foreach ($node->getSubNodeNames() as $sub) {
            $child = $node->{$sub};
            if ($child instanceof Node) {
                $this->qualifyUnqualifiedCalls($child);
                continue;
            }
            if (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->qualifyUnqualifiedCalls($item);
                    }
                }
            }
        }
    }

    /**
     * Extract body lines from a modified AST node (with holes replaced by variables).
     *
     * output-005 honesty: no try/catch, no comment stubs. A shape with no
     * function-body reading THROWS — buildFunctionFile turns that into the
     * loud cluster refusal. An empty body still prints `// (empty body)`:
     * that is legal output, not a failure class.
     *
     * output-001 (O-01) return-contract law: EVERY statement-reading arm
     * ships its lines with a tail `return null;`, so the generated
     * `: mixed` artifact never falls off its own end. Under the shipped
     * `declare(strict_types=1)` an implicit fall-through is a TypeError at
     * EXEC ("none returned") of every rewritten call site — the region arm
     * already carried the cure (output-S04/S46); the function/method arms
     * did not, and member bodies are free to end without a return. For a
     * body that returns on every path the tail is unreachable (legal, kept
     * by every backstop); for a body that falls off, it is the landing.
     *
     * E-33 (php-dup-finder-once-074) is the explicit twin of that implicit
     * fall-through and rides the SAME site, one step earlier: every bare
     * `return;` the carried body holds at artifact scope is reconciled to
     * `return null;` before the print, so the `: mixed` contract never
     * carries a statement the engine refuses to even COMPILE. The two
     * arms cannot drift because they are one venue: the sweep reconciles
     * the explicit exits, the tail reconciles the implicit one.
     *
     * @return list<string> indented PHP code lines
     * @throws \RuntimeException on a node shape that has no body reading
     */
    private function extractBodyLines(Node $node): array
    {
        // If it's a function or method, use its statements
        if ($node instanceof Node\Stmt\Function_) {
            $stmts = $node->stmts;
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            if ($node->stmts === null) {
                throw new \RuntimeException('ClassMethod has no body to extract (abstract or interface member)');
            }
            $stmts = $node->stmts;
        } elseif ($node instanceof Node\Stmt) {
            // It's a statement (if, for, foreach, while, do, try, switch, match, etc.)
            // Wrap it as the sole statement in the function body
            $stmts = [$node];
            // output-S04 (php-dup-finder-output-004): the region artifact's
            // body has no inherent terminal return. The floor refuses any
            // region carrying a hoisted `return`, so this body provably
            // never returns: the shared tail `return null;` below is the
            // only exit, the contract becomes honest, and the member-site
            // call statement (which discards the value) is unaffected.
        } elseif ($node instanceof Node\Expr) {
            // It's an expression - wrap in return statement
            $exprCode = trim($this->printer->prettyPrintExpr($node));
            return ['    return ' . $exprCode . ';'];
        } else {
            throw new \RuntimeException('unsupported node type: ' . AstSerializer::shortType($node));
        }

        if ($stmts === []) {
            $lines = ['    // (empty body)'];
        } else {
            // E-33 (php-dup-finder-once-074): reconcile the EXPLICIT bare
            // exits before the print — the O-01 tail below is this site's
            // other arm (the implicit one). Both land the artifact on the
            // value `: mixed` can carry; neither may cross a declaration
            // boundary into a nested scope's business.
            self::reconcileBareReturns($stmts);
            $body = trim($this->printer->prettyPrint($stmts));
            $lines = $body === '' ? ['    // (empty body)'] : explode("\n", $body);
        }

        return [...$lines, '    return null;'];
    }

    /**
     * E-33 (php-dup-finder-once-074) bare-return reconciliation — the
     * synthesis arm of the finding's two suggested legs.
     *
     * The generated artifact ALWAYS declares `: mixed` (buildFunctionFile
     * is the one signature mint), and PHP refuses a bare `return;` inside
     * any function with a declared return type at COMPILE time — "A
     * function with return type must return a value (did you mean
     * \"return null;\" instead of \"return;\")?" The carried consequence
     * was the finding's silent-skip: the post-write `php -l` gate refused
     * every cluster whose medoid body held a guard-leg `return;` (family
     * Fecf84f913deeb785: the drift e2e shapes), the whole transactional
     * window rolled back — containment excellent — and the run still
     * exited 0, leaving guard-return families PERMANENTLY un-appliable
     * with the story only in apply-summary.md.
     *
     * The reconcile is value-preserving by the engine's own arithmetic: a
     * bare return computes null, `: mixed` carries null, and the member
     * sites are untouched by this leg — a `: void` member keeps its
     * discarding delegation (output-002/S46), every other member returns
     * the artifact's value exactly as the original body did.
     *
     * Scope law (the same boundary {@see regionHoistHazard}'s 'return' arm
     * draws): crossing a declaration boundary ends the artifact's reach.
     * A bare return inside a nested function/method/closure/arrow body
     * answers THAT scope and rides the hoist untouched — it is the member
     * author's own spelling, legal there whenever the original file
     * compiled, and rewriting it would edit code this cluster never
     * generalized.
     *
     * The caller hands in statements of the PRIVATE deep clone from
     * {@see replaceHolesWithParams()} (same no-desync law as
     * qualifyUnqualifiedCalls), so in-place minting is safe by contract.
     *
     * @param array<array-key, Node> $stmts
     */
    private static function reconcileBareReturns(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node) {
                self::reconcileBareReturnNode($stmt, true);
            }
        }
    }

    private static function reconcileBareReturnNode(Node $node, bool $artifactScope): void
    {
        if ($artifactScope && $node instanceof Node\Stmt\Return_ && $node->expr === null) {
            $node->expr = new Node\Expr\ConstFetch(new Node\Name('null'));
        }
        $childScope = $artifactScope
            && !($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
                || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction);
        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                self::reconcileBareReturnNode($sub, $childScope);
                continue;
            }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node) {
                        self::reconcileBareReturnNode($item, $childScope);
                    }
                }
            }
        }
    }

    private function extractParameters(string $signature): string
    {
        // output-S37: builder signatures now render on ONE line, so the
        // happy path is a plain read. The /s + whitespace collapse stays as
        // the tolerant arm for hand-written multi-line signatures — legacy
        // shapes from before the de-flatten, pinned byte-exactly by
        // ApplyExtractorTest's reflection-driven extractParameters case.
        if (preg_match('/\((.*)\)\s*:/s', $signature, $m)) {
            return trim(preg_replace('/\s+/', ' ', $m[1]) ?? '');
        }

        return '';
    }

    /**
     * @param list<Node\Stmt> $stmts
     */
    private function findNodeInStmts(array $stmts, Block $member): ?Node
    {
        $found = null;
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class($member, $found) extends NodeVisitorAbstract {
            public function __construct(private readonly Block $block, private ?Node &$found)
            {
            }

            /**
             * Return type intentionally bare (once-036, untyped-override
             * convention per AGENTS.md): NodeVisitorAbstract::enterNode
             * declares no native type and a null return is php-parser's
             * "no replacement" signal. This visitor only records the
             * located node — it never rewrites — so @return names null
             * alone and the inherited contract union stops leaking into
             * analysis.
             *
             * @return null Always — collector visit, no replacement
             */
            #[\Override]
            public function enterNode(Node $node)
            {
                if ($this->found !== null) {
                    return null;
                }
                if ($node->getStartLine() !== $this->block->range->start) {
                    return null;
                }
                if ($node->getEndLine() !== $this->block->range->end) {
                    return null;
                }
                if (!self::matchesKind($node, $this->block->kind)) {
                    return null;
                }
                if ($this->block->name !== null) {
                    $name = match (true) {
                        $node instanceof Node\Stmt\Function_ => $node->name->toString(),
                        $node instanceof Node\Stmt\ClassMethod => $node->name->toString(),
                        default => null,
                    };
                    if ($name !== $this->block->name) {
                        return null;
                    }
                }
                $this->found = $node;
                return null;
            }

            private static function matchesKind(Node $node, string $kind): bool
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
        });
        $traverser->traverse($stmts);
        return $found;
    }

    /**
     * Build the node that takes a member's place: for Function_/ClassMethod
     * members a CLONE of the declaration whose body is the single delegating
     * call (output-002/S46), for statement-region members the call WRAPPED
     * as a statement (output-S04's implemented arm, riding the once-S02
     * seam), and for expression-addressed targets (match) the bare call
     * expression.
     *
     * output-001 (S45): the delegating call carries THIS member's own
     * observed expressions (buildCallArguments), in the order the emitted
     * signature declares its parameters — not hole-parameter names, not
     * hole-creation order, not one shared argument list for all members.
     *
     * @param list<PromotedParam> $promoted cluster-level shared formals
     *                                      (buildCallArguments prepends them)
     * @return Node
     */
    private function buildCallReplacement(string $funcName, Cluster $cluster, Block $member, Node $targetNode, array $promoted): Node
    {
        // Build the argument list for this member, in canonical order.
        $args = $this->buildCallArguments($cluster, $member, $promoted);

        $call = new Node\Expr\FuncCall(
            // output-003: FullyQualified, not the old qualified-relative
            // Name — a bare `Refactored\fn` written into a NAMESPACED
            // member resolved as <MemberNs>\Refactored\fn and fatalled at
            // runtime. The printer emits FullyQualified as
            // '\Refactored\fn', the exact text memberHint shows: hint and
            // applied call share one name builder (artifactName), so they
            // can no longer disagree.
            new Node\Name\FullyQualified(self::artifactName($funcName)),
            $args,
        );

        // output-002 (S46): declarations are KEPT, bodies delegate. The
        // old shape returned a bare Stmt\Return_ to replace the WHOLE
        // Function_/ClassMethod node — so a class body ended up with an
        // illegal top-level `return` (php -l: unexpected token "return")
        // and a file-scope function's include-time return erased the
        // declaration its external callers still addressed, plus every
        // declaration after it in the file. Cloning keeps name, params,
        // return type and visibility exactly as the member had them
        // (the dry-run hint's "replace body with: return \Refactored\
        // fn(...)" is now what actually lands); only the statement list
        // becomes the delegation. `: void` members get a bare
        // Stmt\Expression — returning the abstraction's value through a
        // void contract is a runtime TypeError class. S44a's atomicity
        // law survives — but not by deep-copying: php-parser v5 defines
        // no __clone, so `clone $targetNode` is PHP's shallow default
        // and the new node KEEPS SHARING its sub-objects (name, params,
        // return type, the original body's statements) with the live
        // tree. Independence is minted by the whole-stmts replacement
        // in the branch below: $delegating->stmts is reassigned to a
        // freshly built list wrapping a freshly built call node, so the
        // discarded original body never rides into the replacement, and
        // the still-shared signature nodes are safe precisely because
        // the apply path never mutates a member's name, params or
        // return type after the swap. Any target the pass cannot reach
        // is still caught by replaceNodesInStmts' count-verify (the
        // S44N nested class refuses exactly as before).
        if ($targetNode instanceof Node\Stmt\Function_ || $targetNode instanceof Node\Stmt\ClassMethod) {
            $delegating = clone $targetNode;
            $delegating->stmts = self::returnsVoid($targetNode->returnType)
                ? [new Node\Stmt\Expression($call)]
                : [new Node\Stmt\Return_($call)];
            return $delegating;
        }

        // Non-declaration members (if/for/… regions) carry no signature to
        // keep — the bare call is the whole rewrite for them. But a region
        // target STANDS IN A STATEMENT SLOT, and the traverser refuses to
        // replace a statement with an expression: the once-S02 integration
        // surfaced that the old bare-Expr return could never rewrite a
        // region at all (the LogicException aborted apply before any file
        // reached disk). An Expression statement carries the delegation for
        // every statement-position member; a genuinely expression-addressed
        // target keeps the bare call. Closure/arrow kinds never reach here:
        // apply() refuses them up front (S46).
        return $targetNode instanceof Node\Stmt
            ? new Node\Stmt\Expression($call)
            : $call;
    }

    /**
     * The delegating call's arguments for ONE member, in the order
     * SignatureBuilder declares the parameters: required holes in hole
     * order first, optional_block knobs appended last (output-001/S45 —
     * walking creation order as-is would bind values to wrong parameters
     * whenever a cluster's holes were not created required-first).
     *
     * Required holes pass the member's own observed expression, re-parsed
     * from its Hole::$observedValues row. Optional holes pass a `true`/
     * `false` constant keyed on whether THIS member actually carried the
     * segment — the row equal to Hole::MISSING (canonical absence, S27)
     * means "the member had nothing here", so the knob is switched off;
     * any real row means it did, so the knob is switched on. Since
     * output-S01 the value gates a wrapped statement in the artifact body
     * (`if ($knob) { <segment> }`), so carrier and non-carrier reproduce
     * their own pre-apply behavior; the call value was already honest
     * before the wrap existed, because a bool parameter accepting a
     * literal 0 under strict_types is a TypeError class, and the old
     * literal rode on Node\Scalar\LNumber — a deprecated v5 alias.
     *
     * output-S49b: the promoted shared formals lead the argument list —
     * the same set SignatureBuilder rendered into the signature's leading
     * parameter lines, derived once per cluster in planRewrites with the
     * identical reserved-name projection. Each is bound to THIS member's
     * own local of that name (S46 keeps the member's declaration, so its
     * parameters are in scope at the rewritten call site). Params =
     * promoted + required holes + knobs; args = the same three families in
     * the same order — arity agrees by construction.
     *
     * @param list<PromotedParam> $promoted
     * @return list<Node\Arg>
     */
    private function buildCallArguments(Cluster $cluster, Block $member, array $promoted): array
    {
        $memberIdx = array_search($member, $cluster->members, true);
        if (false === $memberIdx) {
            // Defensive: planRewrites groups $cluster->members itself, so
            // no apply() path can arrive with an alien member. Fail fast and
            // loudly rather than guess an index — a wrong index would
            // silently bind another member's values.
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — call-site member %s is not one of the cluster members; the argument list cannot be attributed; no files were written.',
                $cluster->id,
                self::describeMember($member),
            ));
        }

        $args = [];
        foreach ($promoted as $param) {
            $args[] = new Node\Arg(new Node\Expr\Variable($param->name));
        }
        foreach ($cluster->holes as $hole) {
            if ('optional_block' !== $hole->kind) {
                $args[] = new Node\Arg($this->observedArgument($cluster, $hole, $memberIdx));
            }
        }
        foreach ($cluster->holes as $hole) {
            if ('optional_block' === $hole->kind) {
                $present = ($hole->observedValues[$memberIdx] ?? Hole::MISSING) !== Hole::MISSING;
                $args[] = new Node\Arg(new Node\Expr\ConstFetch(new Node\Name($present ? 'true' : 'false')));
            }
        }

        return $args;
    }

    /**
     * Re-parse one member's observed row into the expression the call
     * passes for a required hole (output-001/S45). The row is what
     * AntiUnifier saw at THIS member's position — passing it (instead of
     * the hole parameter's name) is what makes every call site define the
     * values it actually held. A row that is missing for this member, or
     * that does not read back as exactly one expression, refuses the
     * cluster in the loud zero-write taxonomy: an argument is never
     * invented, and a half-read row must not ride into a rewritten file.
     */
    private function observedArgument(Cluster $cluster, Hole $hole, int $memberIdx): Node\Expr
    {
        $row = $hole->observedValues[$memberIdx] ?? Hole::MISSING;
        $member = $cluster->members[$memberIdx];
        if (Hole::MISSING === $row) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — required hole %s has no observed value for member %s; the argument cannot be invented; no files were written.',
                $cluster->id,
                $hole->placeholder,
                self::describeMember($member),
            ));
        }

        // A row is either one statement (`audit('alpha', $x);' — what a
        // whole-statement hole prints, AntiUnifier's LCS granularity is the
        // statement) or one expression (what a sub-node row prints).
        // Normalise to a single statement, parse it, and take the expression
        // out: `return cleanup();`, `echo`, an `if` or two statements in a
        // row are NOT arguments and refuse honestly rather than smuggle an
        // unprintable fragment into a rewritten file.
        $text = trim($row);
        if (!str_ends_with($text, ';')) {
            $text .= ';';
        }

        $parser = new AstParser();
        $stmts = $parser->parseCode('<?php ' . $text);
        $why = null === $stmts
            ? ($parser->lastError?->getMessage() ?? 'unknown parse error')
            : '';

        $expr = (is_array($stmts) && 1 === count($stmts)
            && $stmts[0] instanceof Node\Stmt\Expression)
            ? $stmts[0]->expr
            : null;
        if (null === $expr) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — hole %s observed value for member %s does not read as a single expression (%s); no files were written.',
                $cluster->id,
                $hole->placeholder,
                self::describeMember($member),
                '' !== $why ? $why : 'not a single expression',
            ));
        }

        if ($expr instanceof Node\Expr\ConstFetch) {
            // php-parser reads a bare `Alpha\Thing` row back as a constant
            // fetch. true/false/null ARE constants and ride as fetched.
            // Anything else REFUSES the cluster (O-02): the name is either
            // a DEFINED constant — where the old rewrite to the name string
            // silently swapped the constant's VALUE for its own text — or a
            // class/registry name that would fatal as a fetch at the call
            // site. Neither can be carried honestly as an argument, so the
            // row refuses in the same loud zero-write voice as the missing
            // row and the not-a-single-expression row above.
            $name = $expr->name->toString();
            if (!in_array(strtolower($name), ['true', 'false', 'null'], true)) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — hole %s observed value for member %s reads as the constant %s; a defined constant is never rewritten to its own name and an undefined one would fatal at the call site; no files were written.',
                    $cluster->id,
                    $hole->placeholder,
                    self::describeMember($member),
                    $name,
                ));
            }

            return $expr;
        }

        if ($member->ast instanceof Node && in_array($member->kind, self::REGION_STATEMENT_KINDS, true)) {
            // O-03 (php-dup-finder-output-003): the hole-row leg. Rows are
            // re-evaluated at the CALL SITE — the argument side of the
            // hoist — so a row naming a slot the region re-binds is a
            // double lie: the artifact reads its own local copy of $total
            // and the interpolated argument reads the caller-side slot the
            // moved write never reaches (`"A:{$total}\n"` for a region that
            // assigns $total is the plan's shape). A `$$k` row against a
            // region that writes through a dynamic slot refuses the same
            // way — the row's target is unresolvable, so honesty refuses.
            // Same loud zero-write voice as the constant fetch above.
            $rebound = self::regionBoundVariableNames($member->ast);
            $hits = array_intersect($rebound, array_keys(self::referencedVariableNames($expr)));
            sort($hits);
            if ($hits !== []) {
                throw new \RuntimeException(sprintf(
                    'ApplyExtractor: refusing cluster %s — hole %s observed value for member %s references %s, a name the hoisted region re-binds; the argument is evaluated at the call site against the caller-side slot the moved write never reaches; no files were written.',
                    $cluster->id,
                    $hole->placeholder,
                    self::describeMember($member),
                    self::variableText((string) $hits[0]),
                ));
            }
        }

        return $expr;
    }

    /** A `: void` declaration must delegate without returning a value. */
    private static function returnsVoid(?Node $returnType): bool
    {
        return $returnType instanceof Node\Identifier
            && 0 === strcasecmp($returnType->name, 'void');
    }

    /**
     * output-S04: the kinds whose members stand in a STATEMENT slot and
     * hoist through the wrapped call — buildCallReplacement hands each a
     * `Stmt\Expression`. 'match' is deliberately absent: it is addressed as
     * an expression node, and the call REPLACES the match value in place,
     * so a hoisted arms-body answers its site exactly as before.
     */
    private const REGION_STATEMENT_KINDS = ['if', 'for', 'foreach', 'while', 'do', 'try', 'switch'];

    /**
     * output-S04 door floor: name the hazard that makes one statement-
     * region member's wrapped-call rewrite dishonest ('return' / 'byref'),
     * or null when the region can hoist. The 'return' leg scopes nested
     * declarations — a return inside a nested function/method/closure/
     * arrow body answers THAT scope and rides the hoist untouched. The
     * by-ref legs mirror RefactorPatchReporter's flat family roster (the
     * gate that speaks first on the CLI surface, where it now also covers
     * the once-S04 AssignRef/ArrayItem pair — AssignRef IS a reference
     * assignment; php-parser v5 gives it no byRef property).
     */
    private static function regionHoistHazard(string $kind, Node $region): ?string
    {
        if (!in_array($kind, self::REGION_STATEMENT_KINDS, true)) {
            return null;
        }
        return self::scanRegionNode($region, true);
    }

    private static function scanRegionNode(Node $node, bool $returnCounts): ?string
    {
        if ($returnCounts && $node instanceof Node\Stmt\Return_) {
            return 'return';
        }
        if ($node instanceof Node\Expr\AssignRef
            || ($node instanceof Node\ArrayItem && $node->byRef === true)
            || (($node instanceof Node\Arg || $node instanceof Node\Param
                || $node instanceof Node\ClosureUse || $node instanceof Node\Stmt\Foreach_
                || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
                || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction)
                && $node->byRef === true)
        ) {
            return 'byref';
        }

        // Crossing a declaration boundary ends the return's reach; the
        // declaration node itself was admitted to the by-ref roster above
        // (a `function &helper()` in the region is the hoist's problem too).
        $childReturnCounts = $returnCounts
            && !($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
                || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction);

        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                $found = self::scanRegionNode($sub, $childReturnCounts);
                if ($found !== null) {
                    return $found;
                }
                continue;
            }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if (!$item instanceof Node) {
                        continue;
                    }
                    $found = self::scanRegionNode($item, $childReturnCounts);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }
        return null;
    }

    /**
     * O-03 (php-dup-finder-output-003): the write-back venues. Evaluation
     * positions the region walk distinguishes: a plain READ, a BIND into the
     * region's own local copy, and a TOUCH — the compound shapes (`+=`,
     * `++`, `{$a[0]}` list leaves written through a reference) that read and
     * write the same slot.
     */
    private const WREAD = 0;
    private const WBIND = 1;
    private const WTOUCH = 2;

    /**
     * The first (sorted) name one region re-binds from the scope around it,
     * or null. The gate-floor probe: the RefactorPatchReporter calls it on
     * a region member's root node and the write-back door calls it through
     * {@see regionWriteBackStrand()} — two floors, one venue, and the
     * refused name is deterministic across member order and platform.
     */
    public static function regionColdRebindName(Node $region): ?string
    {
        $cold = array_keys(self::regionWriteFacts($region)['cold']);
        sort($cold);

        return $cold === [] ? null : $cold[0];
    }

    /**
     * Every name (sorted) one region writes through — the slot roster the
     * write-back door and the hole-row leg ask about. A name reached only
     * through a dynamic `$$k` slot rides as the `${dynamic}` spelling
     * collectFreeVariableReads already speaks.
     *
     * @return list<string>
     */
    public static function regionBoundVariableNames(Node $region): array
    {
        $bound = array_keys(self::regionWriteFacts($region)['bound']);
        sort($bound);

        return $bound;
    }

    /**
     * Write facts for one region: the names it binds, and the subset that
     * re-binds an enclosing value — a name whose first contact inside the
     * region (in EVALUATION order) is a READ, and which the region binds
     * afterwards. `$total = $total + 50` opening the region is the plan's
     * shape: the read sees the artifact's never-seeded local copy and the
     * write evaporates there, while the value the region meant to update
     * lives in the scope the hoist never reaches. Region-local by design —
     * that is what lets the gate and the door share one verdict.
     *
     * @return array{bound: array<string,true>, cold: array<string,true>}
     */
    private static function regionWriteFacts(Node $region): array
    {
        $bound = [];
        $cold = [];
        $pending = [];
        self::scanRegionWrites($region, $bound, $cold, $pending, self::WREAD);

        return ['bound' => $bound, 'cold' => $cold];
    }

    /**
     * Evaluation-order walk for {@see regionWriteFacts()}: an assignment
     * evaluates its right side before storing, a compound assignment or an
     * increment reads and writes the same slot, `foreach` binds its key and
     * value after stepping the source, destructuring binds its leaves after
     * the source row, and `catch` binds its variable before its body runs.
     * Nested declarations seal their own scopes (their locals are not the
     * region's); a Closure's `use` imports read the enclosing value, and an
     * arrow-function capture is left to the pre-existing free-variable door
     * rather than guessed at here.
     *
     * @param array<string,true> $bound
     * @param array<string,true> $cold
     * @param array<string,true> $pending
     */
    private static function scanRegionWrites(Node $node, array &$bound, array &$cold, array &$pending, int $mode): void
    {
        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Interface_
            || $node instanceof Node\Stmt\Trait_ || $node instanceof Node\Stmt\Enum_
            || $node instanceof Node\Expr\ArrowFunction
        ) {
            return;
        }

        if ($node instanceof Node\Expr\Variable) {
            if (is_string($node->name)) {
                self::noteRegionSlot($node->name, $mode, $bound, $cold, $pending);
            } else {
                self::noteRegionSlot('${dynamic}', $mode, $bound, $cold, $pending);
                self::scanRegionWrites($node->name, $bound, $cold, $pending, self::WREAD);
            }

            return;
        }

        if ($node instanceof Node\Expr\Assign) {
            self::scanRegionWrites($node->expr, $bound, $cold, $pending, self::WREAD);
            self::scanRegionWrites($node->var, $bound, $cold, $pending, self::WBIND);

            return;
        }
        if ($node instanceof Node\Expr\AssignRef) {
            self::scanRegionWrites($node->expr, $bound, $cold, $pending, self::WTOUCH);
            self::scanRegionWrites($node->var, $bound, $cold, $pending, self::WBIND);

            return;
        }
        if ($node instanceof Node\Expr\AssignOp || $node instanceof Node\Expr\PreInc
            || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostInc
            || $node instanceof Node\Expr\PostDec
        ) {
            self::scanRegionWrites($node->var, $bound, $cold, $pending, self::WTOUCH);

            return;
        }
        if ($node instanceof Node\Stmt\Foreach_) {
            self::scanRegionWrites($node->expr, $bound, $cold, $pending, self::WREAD);
            if ($node->keyVar instanceof Node) {
                self::scanRegionWrites($node->keyVar, $bound, $cold, $pending, self::WBIND);
            }
            self::scanRegionWrites($node->valueVar, $bound, $cold, $pending,
                $node->byRef ? self::WTOUCH : self::WBIND);
            foreach ($node->stmts as $stmt) {
                self::scanRegionWrites($stmt, $bound, $cold, $pending, self::WREAD);
            }

            return;
        }
        if ($node instanceof Node\Expr\ArrayDimFetch && $mode !== self::WREAD) {
            if ($node->dim instanceof Node) {
                self::scanRegionWrites($node->dim, $bound, $cold, $pending, self::WREAD);
            }
            self::scanRegionWrites($node->var, $bound, $cold, $pending,
                $mode === self::WTOUCH ? self::WTOUCH : self::WBIND);

            return;
        }
        if (($node instanceof Node\Expr\Array_ || $node instanceof Node\Expr\List_) && $mode !== self::WREAD) {
            foreach ($node->items as $item) {
                if ($item instanceof Node\ArrayItem) {
                    self::scanRegionWrites($item, $bound, $cold, $pending, $mode);
                }
            }

            return;
        }
        if ($node instanceof Node\ArrayItem && $mode !== self::WREAD) {
            if ($node->key instanceof Node) {
                self::scanRegionWrites($node->key, $bound, $cold, $pending, self::WREAD);
            }
            self::scanRegionWrites($node->value, $bound, $cold, $pending, $mode);

            return;
        }
        if ($node instanceof Node\Expr\Closure) {
            foreach ($node->uses as $use) {
                self::scanRegionWrites($use->var, $bound, $cold, $pending, self::WREAD);
            }

            return;
        }
        if ($node instanceof Node\Stmt\Catch_) {
            self::scanRegionWrites($node->var, $bound, $cold, $pending, self::WBIND);
            foreach ($node->stmts as $stmt) {
                self::scanRegionWrites($stmt, $bound, $cold, $pending, self::WREAD);
            }

            return;
        }
        if ($node instanceof Node\Stmt\Global_) {
            foreach ($node->vars as $var) {
                self::scanRegionWrites($var, $bound, $cold, $pending, self::WBIND);
            }

            return;
        }
        if ($node instanceof Node\Stmt\Static_) {
            foreach ($node->vars as $staticVar) {
                if ($staticVar->default instanceof Node) {
                    self::scanRegionWrites($staticVar->default, $bound, $cold, $pending, self::WREAD);
                }
                self::scanRegionWrites($staticVar->var, $bound, $cold, $pending, self::WBIND);
            }

            return;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                self::scanRegionWrites($sub, $bound, $cold, $pending, self::WREAD);
                continue;
            }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node) {
                        self::scanRegionWrites($item, $bound, $cold, $pending, self::WREAD);
                    }
                }
            }
        }
    }

    /**
     * One slot's transition in evaluation order: a read while unbound marks
     * the name pending (cold — the value arrives from above); a bind settles
     * the pending mark into a cold re-bind or a clean fresh write.
     *
     * @param array<string,true> $bound
     * @param array<string,true> $cold
     * @param array<string,true> $pending
     */
    private static function noteRegionSlot(string $slot, int $mode, array &$bound, array &$cold, array &$pending): void
    {
        if ($mode !== self::WBIND && !isset($bound[$slot])) {
            $pending[$slot] = true;
        }
        if ($mode !== self::WREAD) {
            if (isset($pending[$slot]) && !isset($bound[$slot])) {
                $cold[$slot] = true;
            }
            unset($pending[$slot]);
            $bound[$slot] = true;
        }
    }

    /**
     * The first name one located region member strands, as [name, face]:
     * 'cold' when the region's first touch of the name is a read of the
     * value the scope above holds, 'outside' when the member's own scope
     * touches the name beyond the region. Null means the hoist is honest —
     * every write lands in a slot no one above the region reads. Cold is
     * weighed first: it corrupts even when nothing outside reads the name
     * (the region's opening read already changed meaning), and it is the
     * plan's own example.
     *
     * @param list<Node\Stmt> $fileStmts
     * @return array{0:string,1:string}|null
     */
    private static function regionWriteBackStrand(array $fileStmts, Node $region): ?array
    {
        $cold = self::regionColdRebindName($region);
        if ($cold !== null) {
            return [$cold, 'cold'];
        }
        $stranded = array_values(array_intersect(
            self::regionBoundVariableNames($region),
            array_keys(self::outsideRegionNames($fileStmts, $region)),
        ));
        sort($stranded);

        return $stranded === [] ? null : [$stranded[0], 'outside'];
    }

    /**
     * Names the scope AROUND one region touches: every variable slot in the
     * file's statements outside the region's own subtree, sealed at nested
     * declarations that do not house the region (another function's locals
     * are not the caller's slot), descended through the declaration that
     * does (its formals shadow: they are the enclosing names the region's
     * writes would strand). A Closure's `use` imports read the enclosing
     * value at every pass. A dynamic `$$k` reference is recorded under the
     * `${dynamic}` spelling.
     *
     * @param list<Node\Stmt> $fileStmts
     * @return array<string,true>
     */
    private static function outsideRegionNames(array $fileStmts, Node $region): array
    {
        $names = [];
        foreach ($fileStmts as $stmt) {
            self::collectOutsideScope($stmt, $region, $names, []);
        }

        return $names;
    }

    /**
     * Slot names an expression references at the enclosing level — the hole
     * row's $-vocabulary. The absent sentinel makes every declaration the
     * row mounts seal its body (a row cannot host a statement region),
     * exactly as the file-level walk treats scopes.
     *
     * @return array<string,true>
     */
    private static function referencedVariableNames(Node $expr): array
    {
        $names = [];
        self::collectOutsideScope($expr, new Node\Stmt\Nop(), $names, []);

        return $names;
    }

    /**
     * @param array<string,true> $names
     * @param array<string,true> $shadow
     */
    private static function collectOutsideScope(Node $node, Node $region, array &$names, array $shadow): void
    {
        if ($node === $region) {
            return;
        }
        if ($node instanceof Node\Expr\Variable) {
            if (is_string($node->name)) {
                if (!isset($shadow[$node->name])) {
                    $names[$node->name] = true;
                }
            } else {
                $names['${dynamic}'] = true;
                self::collectOutsideScope($node->name, $region, $names, $shadow);
            }

            return;
        }
        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction
        ) {
            if ($node instanceof Node\Expr\Closure) {
                foreach ($node->uses as $use) {
                    self::collectOutsideScope($use->var, $region, $names, $shadow);
                }
            }
            if (!$node instanceof Node\Expr\ArrowFunction
                && !self::nodeSubtreeContains($node, $region)
            ) {
                return;
            }
            $inner = $shadow;
            foreach ($node->getParams() as $param) {
                if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $inner[$param->var->name] = true;
                }
            }
            $body = $node instanceof Node\Expr\ArrowFunction
                ? [$node->expr]
                : ($node->stmts ?? []);
            foreach ($body as $child) {
                if ($child instanceof Node) {
                    self::collectOutsideScope($child, $region, $names, $inner);
                }
            }

            return;
        }
        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                self::collectOutsideScope($sub, $region, $names, $shadow);
                continue;
            }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node) {
                        self::collectOutsideScope($item, $region, $names, $shadow);
                    }
                }
            }
        }
    }

    /** Identity search: does this subtree house this exact node? */
    private static function nodeSubtreeContains(Node $node, Node $needle): bool
    {
        if ($node === $needle) {
            return true;
        }
        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node && self::nodeSubtreeContains($sub, $needle)) {
                return true;
            }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node && self::nodeSubtreeContains($item, $needle)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Owner-visible slot spelling: `$total` for a static name, the
     * `${dynamic}` marking — which carries its own sigil — for a slot the
     * region reaches through a variable name.
     */
    private static function variableText(string $name): string
    {
        return '${dynamic}' === $name ? $name : '$' . $name;
    }

    /**
     * Replace ALL collected targets in one traversal, then count-verify
     * that every one of them actually landed. A target the pass failed to
     * visit (realistically: one member nested inside another member's
     * replaced subtree, which the traverser never re-enters) is a member
     * miss, not a silent skip — the exception fires before the caller
     * writes this file, and the cluster is refused.
     *
     * @param list<Node\Stmt> $stmts
     * @param array<int, Node> $replacements spl_object_id(target) => replacement
     * @return list<Node\Stmt>
     */
    private function replaceNodesInStmts(array $stmts, array $replacements, Cluster $cluster, string $file): array
    {
        $traverser = new NodeTraverser();

        $visitor = new class($replacements) extends NodeVisitorAbstract {
            public int $replaced = 0;

            /** @param array<int, Node> $replacements */
            public function __construct(private readonly array $replacements)
            {
            }

            /**
             * Return type intentionally bare (once-036, untyped-override
             * convention per AGENTS.md): NodeVisitorAbstract::enterNode
             * declares no native type and a null return is php-parser's
             * "no replacement" signal. The explicit @return names only
             * the parts this visitor actually returns, so the inherited
             * contract union stops leaking into analysis.
             *
             * @return null|Node Replacement node, or null to leave it as-is
             */
            #[\Override]
            public function enterNode(Node $node)
            {
                $id = spl_object_id($node);
                if (isset($this->replacements[$id])) {
                    ++$this->replaced;
                    return $this->replacements[$id];
                }
                return null;
            }
        };
        $traverser->addVisitor($visitor);

        /** @var list<Node\Stmt> $result */
        $result = $traverser->traverse($stmts);

        $expected = count($replacements);
        if ($visitor->replaced !== $expected) {
            throw new \RuntimeException(sprintf(
                'ApplyExtractor: refusing cluster %s — only %d of %d collected member nodes in %s were rewritten '
                . '(a member nested under another member\'s replacement cannot be addressed); no files were written.',
                $cluster->id,
                $visitor->replaced,
                $expected,
                $file,
            ));
        }
        return $result;
    }
}

/**
 * A hole path that does not describe a slot of the generalized AST.
 *
 * output-005: the old setNodeAtPath() returned SILENTLY on every miss
 * class, so an unreplaced hole reached disk inside a rewritten body —
 * partial, invisible application, the exact failure family this kills.
 * PlacementMiss makes every miss loud at its source. It is produced only
 * inside ApplyExtractor::setNodeAtPath()/assertSubnode()/placeIntoSlot(),
 * where replaceHolesWithParams() turns it into the cluster refusal — so
 * it lives with its producer instead of claiming autoload surface it
 * never uses. Callers may catch \RuntimeException (which it extends) as
 * the apply-failure class it is.
 */
final class PlacementMiss extends \RuntimeException
{
}
