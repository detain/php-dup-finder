<?php
declare(strict_types=1);

namespace Phpdup\Semantic;

use PhpParser\Node;

/**
 * Coarse control-flow descriptor for a block.
 *
 * Counts node types that materially shape control flow — branches,
 * loops, returns, exception edges. Two blocks with similar CFG
 * shape vectors are likely behaviourally similar even if their
 * AST shape differs (e.g. switch vs match, recursion vs iteration).
 *
 * Uses {@see NodeWalker} to traverse all descendant nodes in one
 * streaming pass including nested closures, so nested functions
 * contribute their control-flow constructs to the parent block's
 * summary.
 *
 * Status: WIRED as the Tier-4 shape band (once-S162, owner ruling
 * 2026-12-03 arm b). {@see \Phpdup\Similarity\BehaviouralSimilarity}
 * consumes this counter vector ONLY when a graph is injected — which
 * happens exclusively on `--scorer=behavioural` runs — so unarmed
 * scorer values, the S31a catalog tests and every default pipeline
 * path never construct or consult it. The full CFG-edit computation
 * remains research-grade and out of scope; this stays the cheap
 * shape primitive.
 */
final class ControlFlowGraph
{
    /**
     * @return array{
     *   branches: int,
     *   loops: int,
     *   returns: int,
     *   throws: int,
     *   catches: int,
     * }
     */
    public function summarize(Node $block): array
    {
        $branches = 0;
        $loops    = 0;
        $returns  = 0;
        $throws   = 0;
        $catches  = 0;
        // engine-S32: the old find() filter matched EVERY node, so the
        // materialized list was the whole subtree — pure heap for five
        // counters. One streaming pass tallies the same disjoint type
        // classes in the same preorder walk.
        NodeWalker::walk($block, static function (Node $n) use (&$branches, &$loops, &$returns, &$throws, &$catches): void {
            if ($n instanceof Node\Stmt\If_ || $n instanceof Node\Stmt\ElseIf_) {
                $branches++;
            }
            elseif ($n instanceof Node\Stmt\Switch_) {
                $branches++;
            }
            elseif ($n instanceof Node\Expr\Match_) {
                $branches++;
            }
            elseif ($n instanceof Node\Stmt\For_
                || $n instanceof Node\Stmt\Foreach_
                || $n instanceof Node\Stmt\While_
                || $n instanceof Node\Stmt\Do_
            ) {
                $loops++;
            }
            elseif ($n instanceof Node\Stmt\Return_) {
                $returns++;
            }
            elseif ($n instanceof Node\Expr\Throw_) {
                $throws++;
            }
            elseif ($n instanceof Node\Stmt\Catch_) {
                $catches++;
            }
        });
        return compact('branches', 'loops', 'returns', 'throws', 'catches');
    }
}
