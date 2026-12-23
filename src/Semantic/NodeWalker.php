<?php
declare(strict_types=1);

namespace Phpdup\Semantic;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Preorder single-pass node walk for the Semantic producers.
 *
 * engine-S32 (fixes engine-034): the producers used to reach for
 * NodeFinder::find(), which walks the tree once to MATERIALIZE every
 * matching node into an array and only then lets the consuming foreach
 * run its accumulation as a second pass. Every Semantic consumer here
 * is streaming — each node folds into the summary at visit time and is
 * never revisited — so the intermediate list is pure heap. This walker
 * keeps the traversal itself identical (NodeTraverser preorder, root
 * node included) while visiting each node exactly once and allocating
 * nothing beyond the visit.
 *
 * Order guarantee: NodeFinder::find() is itself a NodeTraverser plus a
 * collecting enterNode visitor (vendor FindingVisitor), so the callback
 * sees the exact same node sequence the old foreach did. That matters
 * because order-sensitive outputs are pinned behavior: the calls/tags
 * multisets key-insert in first-appearance order (the suites assert on
 * that order) and the returns leg is an ordered list.
 */
final class NodeWalker extends NodeVisitorAbstract
{
    /** @param \Closure(Node): void $visit */
    private function __construct(private readonly \Closure $visit)
    {
    }

    /**
     * Walk $root (and all descendants, nested closures included) in
     * preorder, invoking $visit once per node — the root itself included.
     *
     * @param \Closure(Node): void $visit
     */
    public static function walk(Node $root, \Closure $visit): void
    {
        (new NodeTraverser(new self($visit)))->traverse([$root]);
    }

    /**
     * @return null
     */
    #[\Override]
    public function enterNode(Node $node)
    {
        ($this->visit)($node);
        return null;
    }

    /**
     * The single child-extraction venue (E-42, fixes once-155): the
     * direct children of $node in physical source order.
     *
     * Seven pure-extraction legs used to hand-roll this folklore —
     * Normalizer's effectful-Arg probe, TrinityCollapser's two stack
     * walkers, AptedDistance's orderedChildren, AstSerializer's
     * nodeCount, SubtreeMiner's childNodes and ObservationDescriptor's
     * descriptor walk — each iterating getSubNodeNames() with its own
     * local copy of the same rules. Writing it seven times made drift a
     * latent bug class (the finding's "drift seed"); E-42 (once-155)
     * collapsed all seven onto this statement. The one leg deliberately
     * NOT routed here is AstSerializer::collectSubNodes(): its node arm
     * is interleaved with the scalar-tag arm in engine-018's merged
     * single pass, and the E-42 differential harness pins that node arm
     * byte-identical to this venue, so the merge law holds and the
     * folklore still lives in exactly one place.
     *
     *  - order = the node class's getSubNodeNames() sequence (php-parser
     *    declares it in physical source order: a FunctionLike's body
     *    rides its `stmts` slot after params/returnType, an If_'s
     *    branches follow cond/stmts/elseifs/else — no leg re-sorts);
     *  - direct Node-valued slots are taken as-is;
     *  - array-valued slots are flattened, element order preserved,
     *    non-Node elements (null gaps included) skipped;
     *  - scalar slots (flags, int kinds) and nulls are skipped — they
     *    carry no child structure (AstSerializer's scalar arms append a
     *    type tag in the same pass, but the tag leg never touches the
     *    child list: a scalar is an object-free value, so the two arms
     *    are disjoint and the extraction is identical).
     *
     * The returned children are the SAME objects the slots hold (no
     * copies) — identity-preserving, so consolidating consumers through
     * this venue moves zero emitted bytes. The folklore is pinned per
     * node class in tests/Unit/Semantic/NodeWalkerTest.php; the
     * leg-by-leg equivalence against all seven legacy extractions is
     * the E-42 differential harness (witness table in
     * reviews/exec/E-42.impl.md: 2.4M node visits, 148 classes, zero
     * mismatches).
     *
     * @return list<Node>
     */
    public static function children(Node $node): array
    {
        $children = [];
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->$name;
            if ($value instanceof Node) {
                $children[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $child) {
                    if ($child instanceof Node) {
                        $children[] = $child;
                    }
                }
            }
        }
        return $children;
    }
}
