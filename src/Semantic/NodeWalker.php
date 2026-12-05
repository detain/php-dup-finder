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
}
