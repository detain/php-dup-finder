<?php
declare(strict_types=1);

namespace Phpdup\Census;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\Delimiters;

/**
 * Subtree enumeration for the idiom census (item 3.1 letter, part 1):
 * "bottom-up enumerate every expression/statement subtree with 6-40
 * nodes inside each mined statement list".
 *
 * ONE walker law (§5c): this class performs no parsing and no file
 * reads — it consumes the statement lists the BlockExtractor's single
 * traversal already collected (the same $listEntry shape the 2.1
 * stmtseq leg mines in PreprocessWorker), so enabling the idiom flavor
 * never adds a second pass over the corpus.
 *
 * Enumeration rules, faithful to the letter:
 *  - Candidate = an Expr or Stmt node whose SUBTREE SIZE (node count —
 *    the same counting primitive the extractor's size ceilings use,
 *    AstSerializer::nodeCount) lies within [minNodes, maxNodes].
 *  - Sizes accumulate bottom-up in one iterative post-order pass per
 *    top-level statement (no recursion — a 10k-node array literal is
 *    legal PHP and the engine-004 lesson applies to every walker).
 *    A second top-down pass carries each candidate's nearest
 *    ENUMERATED ancestor: labels flow downward while sizes flow
 *    upward, so the walk is deliberately two-phase.
 *  - Nesting: the parent link feeds the census-side §5c
 *    nested-family suppression. A candidate inside a >maxNodes
 *    envelope with no in-window ancestor is a root (empty parent).
 *  - Whole-block rule: when a mined list holds exactly ONE top-level
 *    statement, that statement IS the whole block — it contributes its
 *    nested subtrees but never itself as a candidate ("skip subtrees
 *    that are exactly the whole block"). With several top-level
 *    statements each one is an ordinary candidate.
 *
 * Output is pre-aggregated PER FILE to keep the mined row's scalar
 * payload bounded (SOCKETPAIR law: the row carries strings and
 * numbers, never Node objects):
 *
 *   {
 *     sites: [ [exact, abstract, nodes, rootType, count, [lines…≤rowCap]], … ],
 *     edges: [ [childExact, parentExact, count], … ]
 *   }
 *
 * `count` folds repeated identical subtrees within the file; `lines`
 * keeps the first `rowCap` sample start-lines in deterministic walk
 * order. The doc's two-pass memory policy is enforced on the far side,
 * in {@see SubtreeCensus}, where the >=2-sites gate decides whether any
 * locations are stored at all.
 *
 * roster-S19 (fixes roster-046) — per-file fold memo + walk-table
 * reuse. Identical statements are the census's bread and butter, and
 * before this step every occurrence paid a full {@see SubtreeFold::hashPair}
 * (two clone+fold+serialise passes). Now `candidates()` consults a
 * per-`mineFile()` memo keyed by sha1 of the subtree's RAW token stream
 * before paying any fold; `sizesBottomUp()` stashes the per-node child
 * lists it already materialised so the top-down walk never re-derives
 * them; and the row's `nodes` column rides the size table instead of a
 * second per-candidate AstSerializer::nodeCount walk (metric identity
 * argued at candidates()). The memo stores fold OUTPUTS, never shapes:
 * whatever SubtreeFold answers today (roster-S05's verbatim `X::class`
 * leg included), the memo replays exactly that — no candidate gate
 * moves, no skipped shape returns, no re-folded one drifts.
 */
final class SubtreeMiner
{
    /** Node-count window floor from the 3.1 letter ("6-40 nodes"). */
    public const DEFAULT_MIN_NODES = 6;

    /** Node-count window ceiling from the 3.1 letter. */
    public const DEFAULT_MAX_NODES = 40;

    /** Sample lines carried per (file, hash) before the row is sealed. */
    public const DEFAULT_ROW_CAP = 4;

    /** Seam gauge for the roster-S19 pins — see foldHashCalls() (S13/S14 idiom: per-instance, no static). */
    private int $foldHashCalls = 0;

    public function __construct(
        public readonly int $minNodes = self::DEFAULT_MIN_NODES,
        public readonly int $maxNodes = self::DEFAULT_MAX_NODES,
        public readonly int $rowCap = self::DEFAULT_ROW_CAP,
    ) {
        if ($minNodes < 1 || $maxNodes < $minNodes || $rowCap < 1) {
            throw new \InvalidArgumentException(sprintf(
                'subtree window needs 1 <= min <= max and rowCap >= 1, got min=%d max=%d cap=%d',
                $minNodes,
                $maxNodes,
                $rowCap,
            ));
        }
    }

    /**
     * Real SubtreeFold::hashPair() executions on this instance so far
     * (roster-S19 test seam — the CensusIngestMemoTest gauge idiom;
     * per-instance like LiteralCensus's familiesConstructed, no static,
     * production code never reads it).
     */
    public function foldHashCalls(): int
    {
        return $this->foldHashCalls;
    }

    /**
     * Mine one file's statement lists (the 2.1 §5c entry shape: keys
     * stmts/namespace/class/ownerKind/fragments — only 'stmts' is read).
     *
     * @param list<array{stmts: list<Node>, ...}> $lists
     * @return array{sites: list<array{0:string,1:string,2:int,3:string,4:int,5:list<int>}>, edges: list<array{0:string,1:string,2:int}>}
     */
    public function mineFile(array $lists): array
    {
        /** @var array<string, array{abstract:string, nodes:int, rootType:string, count:int, lines:list<int>}> $sites */
        $sites = [];
        /** @var array<string, array<string, int>> $edges childExact => parentExact => count */
        $edges = [];
        // roster-S19 fold memo: one fresh map per mineFile() call — the
        // per-FILE scope. Content-keyed (raw token stream), so hits never
        // depend on visit order, and the fresh-per-call lifetime means a
        // verdict can never cross a file boundary. mineFile() stays pure
        // over its input lists (the PreprocessWorker reuse comment's law).
        /** @var array<string, array{exact:string, abstract:string}> $foldMemo */
        $foldMemo = [];

        foreach ($lists as $listEntry) {
            $stmts = $listEntry['stmts'];
            if ($stmts === []) {
                continue; // the extractor never emits empty lists; belt for the foreach below
            }
            $wholeBlock = count($stmts) === 1;
            foreach ($stmts as $top) {
                foreach ($this->candidates($top, $wholeBlock, $foldMemo) as [$node, $keys, $parentExact, $nodes]) {
                    $exact  = $keys['exact'];
                    $bucket = &$sites[$exact];
                    if (!isset($bucket)) {
                        $bucket = [
                            'abstract' => $keys['abstract'],
                            // roster-S19: nodes column rides the sizes table
                            // (metric identity with AstSerializer::nodeCount
                            // argued at candidates()); no re-walk per site.
                            'nodes'    => $nodes,
                            'rootType' => AstSerializer::shortType($node),
                            'count'    => 0,
                            'lines'    => [],
                        ];
                    }
                    $bucket['count']++;
                    if (count($bucket['lines']) < $this->rowCap) {
                        $line = $node->getStartLine();
                        if ($line > 0) {
                            $bucket['lines'][] = $line;
                        }
                    }
                    if ($parentExact !== '') {
                        $edges[$parentExact][$exact] = ($edges[$parentExact][$exact] ?? 0) + 1;
                    }
                }
            }
        }

        $siteRows = [];
        foreach ($sites as $exact => $b) {
            $siteRows[] = [$exact, $b['abstract'], $b['nodes'], $b['rootType'], $b['count'], $b['lines']];
        }
        // Deterministic row order regardless of hash-map insertion churn:
        // the wire payload is content, and content includes its order.
        usort($siteRows, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $edgeRows = [];
        foreach ($edges as $parentExact => $children) {
            foreach ($children as $childExact => $count) {
                $edgeRows[] = [$childExact, $parentExact, $count];
            }
        }
        usort($edgeRows, static fn(array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        return ['sites' => $siteRows, 'edges' => $edgeRows];
    }

    /**
     * Yield every enumerated subtree of one top-level statement as
     * [node, array{exact,abstract}, nearest-enumerated-ancestor-exact,
     * subtree node count].
     *
     * Two roster-S19 fast paths, both output-invisible:
     *  - fold memo: the (exact, abstract) pair is cached in the per-file
     *    $foldMemo under sha1 of the subtree's RAW token stream — the
     *    same AstSerializer::tokens()/Delimiters::HASH_JOIN serial the
     *    fold hashes on its far side. Soundness: SubtreeFold::hashPair
     *    is a pure function of that serial (its walk visits children in
     *    exactly the order walk() serialises them — the SubtreeFold
     *    docblock's own "slot order and token order can never disagree"
     *    law — so identical raw streams force identical folds), and it
     *    is never bypassed for a NEW shape: every gate above still runs,
     *    so roster-S03/S05 postures (the verbatim `X::class` leg) ride
     *    whatever hashPair answers today. Distinct raw shapes always pay
     *    their own fold, even when their exact keys later merge in the
     *    sites bucket — the memo conflates byte-identical serials only.
     *  - walk tables: sizesBottomUp() stashed every child list, so this
     *    pass never re-derives childNodes(), and the emitted node count
     *    is the sizes entry. Metric identity CONFIRMED, not assumed:
     *    AstSerializer::nodeCount() and sizesBottomUp() traverse the
     *    same graph under the same rule (every Node reachable through
     *    getSubNodeNames, direct slots and array elements alike), so
     *    the two totals agree on every node by construction — pinned
     *    against the independent primitive in SubtreeMinerFoldMemoTest.
     *
     * @param array<string, array{exact:string, abstract:string}> $foldMemo per-file memo, threaded by mineFile()
     * @return list<array{0: Node, 1: array{exact:string,abstract:string}, 2: string, 3: int}>
     */
    private function candidates(Node $top, bool $wholeBlock, array &$foldMemo): array
    {
        [$sizes, $children] = $this->sizesBottomUp($top);

        $out  = [];
        $walk = [[$top, '']]; // [node, nearest-enumerated-ancestor exact]
        while ($walk !== []) {
            [$node, $ancestor] = array_pop($walk);
            $id     = spl_object_id($node);
            $label  = $ancestor;
            $isCand = $this->isCandidateType($node)
                && !($wholeBlock && $node === $top)
                && $sizes[$id] >= $this->minNodes
                && $sizes[$id] <= $this->maxNodes;
            if ($isCand) {
                // Consult the memo BEFORE paying the fold (roster-046).
                $shape = sha1(implode(Delimiters::HASH_JOIN, AstSerializer::tokens($node)));
                if (isset($foldMemo[$shape])) {
                    $keys = $foldMemo[$shape];
                } else {
                    $keys = SubtreeFold::hashPair($node);
                    $foldMemo[$shape] = $keys;
                    $this->foldHashCalls++;
                }
                $out[] = [$node, $keys, $label, $sizes[$id]];
                $label = $keys['exact'];
            }
            // Reverse-push so the pop order visits children left-first:
            // sample-line caps and emission order stay deterministic.
            foreach (array_reverse($children[$id]) as $kid) {
                $walk[] = [$kid, $label];
            }
        }
        return $out;
    }

    /**
     * Iterative post-order pass producing two tables keyed by
     * spl_object_id: [0] the node count of that node's subtree, and
     * [1] the child list already materialised on the way down (the
     * roster-S19 stash the top-down walk rides). Safe on ids: the tree
     * stays strongly held for the whole walk, so no id is recycled
     * beneath us.
     *
     * @return array{0: array<int, int>, 1: array<int, list<Node>>}
     */
    private function sizesBottomUp(Node $top): array
    {
        $sizes    = [];
        $children = [];
        // Frame: [node, nextChildIdx]; children cached per frame.
        $stack    = [[$top, 0]];
        /** @var list<list<Node>> $childSets */
        $childSets = [$this->childNodes($top)];
        while ($stack !== []) {
            $i    = count($stack) - 1;
            $kids = $childSets[$i];
            if ($stack[$i][1] < count($kids)) {
                $child = $kids[$stack[$i][1]];
                $stack[$i][1]++;
                $stack[]     = [$child, 0];
                $childSets[] = $this->childNodes($child);
                continue;
            }
            $total = 1;
            foreach ($kids as $kid) {
                $total += $sizes[spl_object_id($kid)];
            }
            $node                                = $stack[$i][0];
            $children[spl_object_id($node)]      = $kids;
            $sizes[spl_object_id($node)]         = $total;
            array_pop($stack);
            array_pop($childSets);
        }
        return [$sizes, $children];
    }

    /** @return list<Node> */
    private function childNodes(Node $node): array
    {
        $kids = [];
        foreach ($node->getSubNodeNames() as $sub) {
            $value = $node->$sub;
            if ($value instanceof Node) {
                $kids[] = $value;
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $child) {
                    if ($child instanceof Node) {
                        $kids[] = $child;
                    }
                }
            }
        }
        return $kids;
    }

    /** Whether this node type is enumerated at all (Expr or Stmt). */
    private function isCandidateType(Node $node): bool
    {
        return $node instanceof Expr || $node instanceof Stmt;
    }
}
