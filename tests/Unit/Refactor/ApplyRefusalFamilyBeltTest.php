<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PhpParser\Node;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Refactor\ApplyRefusal;
use Phpdup\Refactor\ClassKindApplyRefusal;
use Phpdup\Refactor\FreeVariableApplyRefusal;
use Phpdup\Refactor\FragmentApplyRefusal;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\HtmlFragmentApplyRefusal;
use Phpdup\Refactor\InterruptedApplyRefusal;
use Phpdup\Refactor\OptionalBlockApplyRefusal;
use Phpdup\Refactor\ReplayedRangesApplyRefusal;
use Phpdup\Refactor\ScriptKindApplyRefusal;
use Phpdup\Refactor\ThisContextApplyRefusal;
use Phpdup\Refactor\TextKindApplyRefusal;
use Phpdup\Refactor\TypedSlotApplyRefusal;
use Phpdup\Refactor\WindowApplyRefusal;
use Phpdup\Util\LineRange;

/**
 * once-S47 (php-dup-finder-once-114) — the family belt for the folded
 * apply-refusal base.
 *
 * The fold moved two sprintf templates, a member-count loop and a shared
 * sentence skeleton into {@see ApplyRefusal}; what may NOT move is the
 * OUTPUT. Every message the typed classes in the family mint — the six
 * kind doors plus the three transactional siblings (once-S47 counted
 * eight; output-S03's free-variable door makes nine; shell-S48's
 * replayed-ranges door makes ten; O-07's typed-slot door makes eleven;
 * O-05's this-context leg of the free-variable door makes twelve) — is
 * byte-pinned
 * here (prose included — these literals are the words the pre-fold files
 * carried, so an edit to any CORE/KIND/SUFFIX constant reddens this belt
 * instead of silently re-shaping an operator-facing refusal). The SCRIPT
 * binding carries the finding's drift law: {@see ApplyRefusal::SCRIPT_KIND}
 * must stay the literal BlockExtractor mints and must stay a member of
 * ALL_KINDS — a future rename of either side without the other is exactly
 * the drift class once-114 counted.
 */
final class ApplyRefusalFamilyBeltTest extends TestCase
{
    private const SURFACE = 'Belt';
    private const CLUSTER_ID = 'C-b1';

    /** Pre-fold doctrine prose, verbatim — the message leads. */
    private const CORES = [
        'script'      => "'script'-kind blocks are synthetic top-level folds (item 1.3): they have no parse-tree position a relocation pass could anchor to and no member call sites to rewrite, so AST-addressing operations on them are refused in v1",
        'class'       => "'class'-kind blocks are shape-fingerprinted declarations (item 2.3): their extraction is a structural hierarchy rewrite (pull-up / template-method), not the single-function extraction ApplyExtractor performs, so AST-addressing operations on class clusters are refused in v1",
        'window'      => "'window'-kind blocks are synthetic statement cuts from oversized bodies (item 1.2): they have no parse-tree position a relocation pass could anchor to and their boundaries are not extractable units, so AST-addressing operations on them are refused in v1",
        'fragment'    => "'fragment'-kind blocks are synthetic statement runs from the shared miner (item 2.1): they have no parse-tree position a relocation pass could anchor to and their boundaries are not extractable units, so AST-addressing operations on them are refused in v1",
        'html_script' => "'html_script'-kind blocks are mixed-language folds of template <script> windows (item 7.2b): raw-markup sentinel members and real PHP statements share one wrapper, so apply/patch — which must hand back extractable PHP — is refused in v1",
        'text'        => "'text'-kind blocks are lexical folds of non-PHP files (item 7.1): the token stream of a .js/.yaml/.tpl body is clone evidence, not PHP, so apply/patch — which must hand back extractable PHP — is refused in v1",
    ];

    /**
     * @return array<string, array{0: class-string<ApplyRefusal>, 1: string}>
     */
    public static function kindDoorProvider(): array
    {
        return [
            'script'      => [ScriptKindApplyRefusal::class, 'script'],
            'class'       => [ClassKindApplyRefusal::class, 'class'],
            'window'      => [WindowApplyRefusal::class, 'window'],
            'fragment'    => [FragmentApplyRefusal::class, 'fragment'],
            'html_script' => [HtmlFragmentApplyRefusal::class, 'html_script'],
            'text'        => [TextKindApplyRefusal::class, 'text'],
        ];
    }

    /**
     * The per-cluster sentence: exactly the pre-fold bytes — CORE prose,
     * surface, cluster id, the species count, the kind word.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('kindDoorProvider')]
    public function testForClusterMessageIsBytePinned(string $door, string $kind): void
    {
        $cluster = new Cluster(self::CLUSTER_ID, [
            $this->block($kind, 'm1'),
            $this->block($kind, 'm2'),
            $this->block('function', 'helper'),
        ], 1.0, false);

        $message = $door::forCluster($cluster, self::SURFACE)->getMessage();

        $this->assertSame(
            self::CORES[$kind] . ': Belt refused cluster C-b1, which carries 2 ' . $kind . '-kind member(s).',
            $message,
        );
    }

    /**
     * The per-block sentence: exactly the pre-fold bytes — verb variance
     * ('operate on' only on the class door), the one html_script suffix
     * that reads on without the '. ' separator, and each advice sentence.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('kindDoorProvider')]
    public function testForBlockMessageIsBytePinned(string $door, string $kind): void
    {
        $message = $door::forBlock($this->block($kind, 'target'), self::SURFACE)->getMessage();

        $this->assertSame(
            self::CORES[$kind] . ': Belt was asked to ' . $this->verb($kind) . ' the ' . $kind
            . ' block target in x.php (3-9)' . $this->suffix($kind),
            $message,
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kindDoorProvider')]
    public function testFamilyTypesSurviveTheFold(string $door, string $kind): void
    {
        $refusal = $door::forBlock($this->block($kind, 'target'), self::SURFACE);

        $this->assertInstanceOf($door, $refusal, 'callers still receive their named type');
        $this->assertInstanceOf(ApplyRefusal::class, $refusal, 'the family is catchable as one root');
        $this->assertInstanceOf(\RuntimeException::class, $refusal, 'every pre-fold catch surface stays valid');
    }

    public function testScriptKindBindingIsTheDriftLaw(): void
    {
        $this->assertSame('script', ApplyRefusal::SCRIPT_KIND, 'the species name is this literal');
        $this->assertContains(
            ApplyRefusal::SCRIPT_KIND,
            BlockExtractor::ALL_KINDS,
            'and it is a kind BlockExtractor actually mints',
        );
    }

    public function testTransactionalDoorsMintTheirSentencesByteIdentically(): void
    {
        $cluster = new Cluster(self::CLUSTER_ID, [$this->block('function', 'm1')], 1.0, false);
        $hole    = new Hole('$__P0', 'optional_block');

        $optional = OptionalBlockApplyRefusal::forHole($cluster, $hole, 'stmts/0/expr', 'flag', 'int');
        $this->assertInstanceOf(ApplyRefusal::class, $optional);
        $this->assertSame(
            'an optional_block hole whose template segment cannot be carried into the artifact as a gated '
            . 'statement: refusing cluster C-b1 — optional hole $__P0 (knob $flag) addresses stmts/0/expr, '
            . 'which holds int, not a statement the `if ($flag)` gate could carry; wrapping would delete the '
            . 'segment, and a silently dropped optional segment is the exact defect this refusal exists to '
            . 'stop. The tree is unchanged; no files were written.',
            $optional->getMessage(),
        );

        $preWindow = InterruptedApplyRefusal::forWindowEntry($cluster);
        $this->assertInstanceOf(ApplyRefusal::class, $preWindow);
        $this->assertSame(
            'ApplyExtractor: refusing cluster C-b1 — interrupted by SIGINT before the write window opened; no files were written.',
            $preWindow->getMessage(),
        );

        $boundary = InterruptedApplyRefusal::forBoundary($cluster, 'before committing the window');
        $this->assertSame(
            'interrupted by SIGINT before committing the window',
            $boundary->getMessage(),
            'the rollback-composed fragment is NOT a refusal sentence — it keeps its bare shape',
        );

        // output-S03 joins the transactional pair as the third door: same
        // skeleton, same closing clause, its own voice prefix listing the
        // free reads. Byte-pinned once per shape (single name, multi-name
        // order-preserving) so an edit to the CORE or the voice redds the
        // belt instead of re-shaping an operator-facing refusal.
        $one = FreeVariableApplyRefusal::forNames($cluster, 'label', ['$row']);
        $this->assertInstanceOf(ApplyRefusal::class, $one);
        $this->assertSame(
            'a hoisted artifact body that reads a variable the emitted signature never binds: refusing cluster C-b1 — '
            . 'free-variable: $row — the generated function label() reads these names, but neither the emitted '
            . 'signature nor any declaration inside the hoisted region binds them; at landing time they would read '
            . 'locals that live only in the member function body, so the applied tree would answer differently '
            . 'without any error. The tree is unchanged; no files were written.',
            $one->getMessage(),
        );

        $many = FreeVariableApplyRefusal::forNames($cluster, 'check', ['$alpha', '$zeta', '${dynamic}']);
        $this->assertSame(
            'a hoisted artifact body that reads a variable the emitted signature never binds: refusing cluster C-b1 — '
            . 'free-variable: $alpha, $zeta, ${dynamic} — the generated function check() reads these names, but '
            . 'neither the emitted signature nor any declaration inside the hoisted region binds them; at landing '
            . 'time they would read locals that live only in the member function body, so the applied tree would '
            . 'answer differently without any error. The tree is unchanged; no files were written.',
            $many->getMessage(),
        );

        // shell-S48 joins the transactional run-scope door as the tenth
        // family member: replay provenance qualifies the WHOLE run (no
        // cluster id to name), so it speaks '%s: refusing --apply — %s'
        // with the family's zero-writes closing clause and the operator's
        // --no-incremental cure. Byte-pinned here so an edit to the CORE or
        // the cause redds the belt instead of re-shaping an
        // operator-facing refusal.
        $replay = ReplayedRangesApplyRefusal::forReplay();
        $this->assertInstanceOf(ApplyRefusal::class, $replay);
        $this->assertInstanceOf(\RuntimeException::class, $replay);
        $this->assertSame(
            'a run whose clusters were replayed from the cluster cache: refusing --apply — '
            . 'member line ranges are from the saving run, not re-derived from current bytes, so anchoring a '
            . 'member rewrite at them could land edits at the wrong lines of the current files. The tree is '
            . 'unchanged; no member files were rewritten and no apply artifact was written. Re-run with '
            . '--no-incremental to rebuild the clusters and their ranges from the current bytes.',
            $replay->getMessage(),
        );

        // O-07 (php-dup-finder-output-007) joins the transactional run as
        // the eleventh door: the typed-slot placement the placeholder
        // Variable can never legally occupy (legacy ConstFetch::$name paths
        // the AntiUnifier lift retires at the mint; ClassConstFetch::$name,
        // Param::$type, Arg::$name stay this door's callers). Byte-pinned
        // so an edit redds the belt instead of re-shaping the Skipped row
        // operators read when a cached cluster meets the lift.
        $typed = TypedSlotApplyRefusal::forHole($cluster, new Hole('__P0', 'subtree'), 'stmts/0/expr/args/0/value/name');
        $this->assertInstanceOf(ApplyRefusal::class, $typed);
        $this->assertInstanceOf(\RuntimeException::class, $typed);
        $this->assertSame(
            'ApplyExtractor: refusing cluster C-b1 — hole __P0 addresses stmts/0/expr/args/0/value/name, a typed '
            . 'property of the generalized AST that cannot host the placeholder Variable; the path is a pre-lift '
            . 'or hand-built hole — re-scan with --no-incremental to rebuild the cluster with whole-node holes; '
            . 'no files were written.',
            $typed->getMessage(),
        );
    }

    public function testTheTypedSlotDoorSpeaksThroughTheRealPlacementLane(): void
    {
        // O-07 fix-r1 (review Issue 1): the mint pin above proves the
        // sentence; THIS leg proves the WIRING — the extractor's real
        // placement lane (replaceHolesWithParams, the very lane apply()
        // runs) converts a legacy hole path ending inside the typed
        // ConstFetch::$name slot into the eleventh door. Deleting the
        // catch arm reddens this leg with the raw 'Cannot assign Variable
        // to property ConstFetch::$name' leak the finding was born from
        // — the reviewer's MUT-2b witness counterfactual, made permanent.
        // Reflection onto the private lane follows the family precedent
        // the r1 verdict cites (the FreeVariable/OptionalBlock legs run
        // the extractor; this door's lane is the placement itself).
        $stmts = (new AstParser())->parseCode("<?php\nfunction o07_b(\$x) { mark(SOME); }\n");
        $this->assertNotNull($stmts);
        $function = $stmts[0];
        $this->assertInstanceOf(Node\Stmt\Function_::class, $function);

        $cluster = new Cluster(self::CLUSTER_ID, [$this->block('function', 'o07_b')], 0.9, false);
        $cluster->generalizedAst = $function;
        $cluster->holes          = [new Hole('__P0', 'name')];
        $cluster->holePaths      = ['__P0' => ['stmts', 0, 'expr', 'args', 0, 'value', 'name']];

        $extractor = new ApplyExtractor();
        $lane      = new \ReflectionMethod($extractor, 'replaceHolesWithParams');

        try {
            $lane->invoke($extractor, $cluster);
            $this->fail('a hole path ending inside the typed ConstFetch::$name slot must refuse through the door, never place');
        } catch (TypedSlotApplyRefusal $refusal) {
            $this->assertInstanceOf(ApplyRefusal::class, $refusal, 'the placement lane speaks the family root');
            $this->assertInstanceOf(\RuntimeException::class, $refusal, 'the generic catch surface stays valid');
            $this->assertStringStartsWith(
                'ApplyExtractor: refusing cluster C-b1 — hole __P0 addresses stmts/0/expr/args/0/value/name, a typed '
                . 'property of the generalized AST',
                $refusal->getMessage(),
                'the prefix rides the byte-pinned door grammar above',
            );
            $this->assertStringContainsString('no files were written.', $refusal->getMessage());
        }
    }

    public function testThisContextDoorMintsItsSentenceByteIdentically(): void
    {
        // O-05 (php-dup-finder-output-005) joins the transactional run as
        // the twelfth family member: the context leg of the free-variable
        // door. The door speaks the same skeleton, the same closing clause
        // and its own `this-context: $this` voice; the message is
        // byte-pinned here — prose included — so an edit to the CORE or
        // the sentence redds the belt instead of silently re-shaping an
        // operator-facing refusal. The wiring this sentence rides (the
        // walk records '$this' wherever no frame class-scopes it (the M1
        // ladder) and planRewrites leads the roster voice with it) is
        // pinned in ApplyExtractorTest's
        // context-door arms; the precedence law (context first, roster
        // never enumerates $this) is pinned there too.
        $cluster = new Cluster(self::CLUSTER_ID, [$this->block('function', 'm1')], 1.0, false);
        $refusal = ThisContextApplyRefusal::forBody($cluster, 'carry');
        $this->assertInstanceOf(ApplyRefusal::class, $refusal);
        $this->assertInstanceOf(\RuntimeException::class, $refusal, 'the family\'s catch surface stays valid');
        $this->assertSame(
            'a hoisted artifact body that reads $this, which the emitted namespace-level function can never bind: '
            . 'refusing cluster C-b1 — this-context: $this — the generated function carry() is emitted as a plain '
            . 'namespace-level function, and PHP binds $this only in a method-call context; the hoisted body reads '
            . 'the object its members were invoked on, so the applied artifact would dereference nothing at '
            . 'runtime. Emitting the artifact in method or trait context is out of scope for extraction in v1 — '
            . 'the shared code stays in the class. The tree is unchanged; no files were written.',
            $refusal->getMessage(),
        );
    }

    public function testSharedSkeletonIsTheTransactionalShape(): void
    {
        // The transactional doors speak '%s: refusing cluster %s — %s';
        // pinning the shape once guards the helper against re-forking.
        $probe = new class () extends ApplyRefusal {
            public static function mint(string $door, string $id, string $cause): string
            {
                return self::refusingCluster($door, $id, $cause);
            }
        };

        $this->assertSame(
            'Door: refusing cluster C-x — because reasons.',
            $probe::mint('Door', 'C-x', 'because reasons.'),
        );
    }

    private function verb(string $kind): string
    {
        return $kind === 'class' ? 'operate on' : 'load';
    }

    private function suffix(string $kind): string
    {
        return match ($kind) {
            'script' => '. Run with lazy_ast=false (or --no-lazy-ast) so script blocks keep their extracted AST instead of being relocated.',
            'class' => '. Class clusters are read as evidence — the class_shape table names the shared members and their verdicts; extraction is refused in v1.',
            'window' => '. Windows keep their extracted AST instead of being relocated; lower max_block_size (or raise it toward the cost ceiling you accept) to make the parent body itself comparable.',
            'fragment' => '. Fragments keep their extracted AST instead of being relocated; name --kinds fragment to mint them, and read their clusters as evidence — extraction is refused in v1.',
            'html_script' => ' and the window scanner could not re-derive that (position, lineage) fold from the CURRENT file bytes — the template changed under a warm cache. Folds are re-derived from raw text, never guessed; re-scan the file to refresh. Name --kinds html_script to mint them, and read their clusters as evidence.',
            'text' => '. Text folds are minted complete by the token tier harvest and have no PHP parse to re-derive from; their ast/canonical pair is never legitimately unloaded. Name --kinds text to mint them, and read their clusters as evidence.',
            default => $this->fail('unknown species ' . $kind),
        };
    }

    private function block(string $kind, string $name): Block
    {
        return new Block('x.php', new LineRange(3, 9), $kind, null, null, $name, new Node\Stmt\Nop());
    }
}
