<?php
declare(strict_types=1);

namespace Phpdup\Semantic;

use PhpParser\Node;
use Phpdup\Extraction\Block;

/**
 * Lightweight per-block call signature.
 *
 * Walks each block once and collects the qualified names of every
 * MethodCall / StaticCall / FuncCall it contains, plus a frequency
 * count per name.
 *
 * Status: WIRED (item 3.5, MINE-E). {@see \Phpdup\Census\CallSequenceMiner}
 * reuses {@see self::nameOf()} verbatim as the callee-name semantics of
 * the ordered 'calls' flavor — the doc's "CallGraph already collects the
 * set" letter, with program ORDER added (the set half stays this class's
 * own per-block build()). Former history: the live pipeline had no
 * consumer (the documented `Similarity\CallGraphSimilarity` never existed,
 * and \Phpdup\Architecture\Analyzers\SolidAnalyzer does its own inline
 * call walk rather than consolidating on this class); do not re-add
 * scoring-tier consumer claims here — the 3.5 ledger is a census surface,
 * not a MatchTier.
 *
 * The graph (block-id → callee → count) is built in one pass over the
 * blocks a caller hands to {@see build()}; small heap footprint
 * because only names and counts are stored, not call sites.
 */
final class CallGraph
{
    /** @var array<string, array<string,int>> block id → callee name → count */
    private array $signatures = [];

    /**
     * @param iterable<Block> $blocks
     */
    public function build(iterable $blocks): void
    {
        foreach ($blocks as $b) {
            if ($b->ast === null) {
                continue;
            }
            $sig = [];
            // engine-S32: single streaming pass (no materialized node
            // list); the callee-name predicate is kept verbatim from the
            // old find() filter — NullsafeMethodCall is deliberately NOT
            // admitted here, the receiver-blind set semantics this class
            // shares with CallSequenceMiner predate the engine-022 fold
            // and stay exactly as wide as they were.
            NodeWalker::walk($b->ast, static function (Node $n) use (&$sig): void {
                if (!$n instanceof Node\Expr\MethodCall
                    && !$n instanceof Node\Expr\StaticCall
                    && !$n instanceof Node\Expr\FuncCall
                ) {
                    return;
                }
                $name = self::nameOf($n);
                if ($name === null) {
                    return;
                }
                $sig[$name] = ($sig[$name] ?? 0) + 1;
            });
            $this->signatures[$b->id] = $sig;
        }
    }

    /** @return array<string,int>|null */
    public function signatureFor(string $blockId): ?array
    {
        return $this->signatures[$blockId] ?? null;
    }

    /**
     * Callee-name semantics shared by this class's set capture and the
     * item-3.5 ordered miner: MethodCall → bare method name (receiver-
     * blind), StaticCall → `Class::method` ('?' when the class is not a
     * plain Name), FuncCall → qualified function name. Null for dynamic
     * shapes ($fn(), $o->$m(), first-class callables) — never guessed.
     */
    public static function nameOf(Node $call): ?string
    {
        if ($call instanceof Node\Expr\MethodCall && $call->name instanceof Node\Identifier) {
            return $call->name->name;
        }
        if ($call instanceof Node\Expr\StaticCall && $call->name instanceof Node\Identifier) {
            $cls = $call->class instanceof Node\Name ? $call->class->toString() : '?';
            return $cls . '::' . $call->name->name;
        }
        if ($call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name) {
            return $call->name->toString();
        }
        return null;
    }
}
