<?php
declare(strict_types=1);

namespace Phpdup\Extraction;

use PhpParser\Node;

/**
 * THE kind→AST-node truth table (E-32, php-dup-finder-once-063).
 *
 * The predicate "which AST node types serve block kind X" was hand-forked
 * five times: BlockAstLoader::matchesKind() (the 13-arm canonical copy),
 * the ApplyExtractor collector's table and RefactorPatchReporter's
 * nodeMatchesKind() (both 12-arm copies that had ALREADY drifted — the
 * Item-2.3 'class' arm is absent on them), RefactorPatchReporter's
 * nodeIsCandidateKind() index screen (the same roster as a boolean
 * chain), and the BlockVisitor::classifyKind() mint. The fork is the
 * bug shape: a sixth kind addition would silently fork a sixth copy,
 * and the two drifted legs already answered a named-ClassLike node
 * differently from the loader. Today the divergence is behaviourally
 * guarded — ClassKindApplyRefusal binds before every apply/patch lookup
 * — but "guarded by an earlier door" is a convention, not a guarantee.
 *
 * The reconciled roster below is the loader's 13-arm spelling, which
 * the extract/classify pair confirms as TRUE: BlockExtractor mints
 * 'class' blocks for named ClassLikes (roster-gated at the mint), so a
 * 'class' block has a real parse-tree counterpart and MUST answer the
 * same way on every leg. The synthetic fold species stay default-false
 * by law — 'script' (ScriptKindTest:252), 'window'
 * (WindowClusteringTest:239), 'fragment', 'html_script'
 * (BlockAstLoaderHtmlScriptTest:156) and 'text' are positional
 * machinery's never-kinds: a positional "match" would be exactly the
 * silent-mis-anchor class their refusal families name.
 *
 * Every call path consults this venue:
 *  - BlockAstLoader::matchesKind() — the relocation candidate classifier;
 *  - BlockVisitor::classifyKind() — the block mint (its never-implicit
 *    'class' roster gate stays AT THE MINT — see the docblock there);
 *  - the ApplyExtractor member collector — locate for --apply rewrites;
 *  - RefactorPatchReporter::nodeIsMember()/nodeIsCandidateKind() — the
 *    verification gate and its one-traversal index screen.
 * The arm-union invariant is pinned by tests/Unit/Extraction/
 * KindMatchParityTest.php, which drives ALL of those venues over one
 * sample matrix (pre-fix legs reddened: the 12-arm copies answered
 * false to the named-class samples this table answers true to).
 */
final class KindMatch
{
    /**
     * The kinds this table can serve, in canonical order. The twelve
     * structural kinds first, then the Item-2.3 'class' kind — the
     * order BlockVisitor::classifyKind() has always probed in (the
     * arms are disjoint, so order is documentation, not behaviour).
     *
     * Deliberately NO 'script'/'window'/'fragment'/'html_script'/'text'
     * entry: those fold species are served by their own dedicated arms
     * (raw-text re-derivation or typed refusal), never positionally.
     *
     * @var list<string>
     */
    public const RELOCATABLE_KINDS = [
        'function', 'method', 'closure', 'arrow', 'if', 'for',
        'foreach', 'while', 'do', 'try', 'switch', 'match',
        // Item 2.3: 'class' RELOCATES — unlike the synthetic species it
        // is a real parse-tree declaration, so unloaded class blocks
        // come back through the standard (kind, scope, name) machinery.
        // NAMED ClassLikes only: an anonymous class has no declaration
        // identity to twin against (the extractor never mints one).
        'class',
    ];

    /**
     * Does $node serve block kind $kind? The one truth table; a kind
     * outside the roster (every synthetic fold species included) is
     * false, and so is an unclassified node shape.
     */
    public static function matches(Node $node, string $kind): bool
    {
        return match ($kind) {
            'function' => $node instanceof Node\Stmt\Function_,
            'method'   => $node instanceof Node\Stmt\ClassMethod,
            'closure'  => $node instanceof Node\Expr\Closure,
            'arrow'    => $node instanceof Node\Expr\ArrowFunction,
            'if'       => $node instanceof Node\Stmt\If_,
            'for'      => $node instanceof Node\Stmt\For_,
            'foreach'  => $node instanceof Node\Stmt\Foreach_,
            'while'    => $node instanceof Node\Stmt\While_,
            'do'       => $node instanceof Node\Stmt\Do_,
            'try'      => $node instanceof Node\Stmt\TryCatch,
            'switch'   => $node instanceof Node\Stmt\Switch_,
            'match'    => $node instanceof Node\Expr\Match_,
            'class'    => $node instanceof Node\Stmt\ClassLike && $node->name !== null,
            default    => false,
        };
    }

    /**
     * The single kind a node can serve — the table probed per kind (the
     * arms are disjoint, so at most one kind matches). This is the
     * inverse every leg needs: the mint classifies a node into its
     * kind, the index screens ask "could any kind match at all".
     */
    public static function kindOf(Node $node): ?string
    {
        foreach (self::RELOCATABLE_KINDS as $kind) {
            if (self::matches($node, $kind)) {
                return $kind;
            }
        }
        return null;
    }
}
