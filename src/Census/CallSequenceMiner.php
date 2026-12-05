<?php
declare(strict_types=1);

namespace Phpdup\Census;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use Phpdup\Semantic\CallGraph;
use Phpdup\Util\ControlText;
use Phpdup\Util\TextTruncator;

/**
 * Ordered callee-name capture for the call-sequence census (item 3.5
 * letter, part 1): "per function, record the ordered list of callee
 * names (CallGraph already collects the set)".
 *
 * ONE walker law (§5c): like {@see SubtreeMiner}, this class performs
 * no parsing and no file reads — it consumes the statement lists the
 * BlockExtractor's single traversal already collected (the same
 * $listEntry shape the 2.1 stmtseq leg and the 3.1 idiom leg mine in
 * PreprocessWorker), so enabling the 'calls' flavor never adds a
 * second pass over the corpus. The capture semantics are CallGraph's
 * own (its {@see CallGraph::nameOf()} is the public callee-name
 * contract: MethodCall receiver-blind, StaticCall `Class::method`,
 * FuncCall qualified name, dynamic shapes null = never guessed); what
 * the idiom of 3.5 adds is ORDER — the walk answers in AST child
 * order, which for statements and arguments is program order (the
 * one disclosed deviation: a chained `$a->b()->c()` visits the OUTER
 * call first, document order would visit `b` first — chains are
 * rare and the preorder listing is deterministic). roster-S04
 * (fixes roster-047) keeps that guarantee by construction: the
 * NodeFinder call became a counting collector on the SAME
 * NodeTraverser preorder, so the visited sequence is element-for-
 * element the FindingVisitor produced; only the pre-cap
 * materialisation is gone — the full match list used to be built
 * before the 64-cap was ever consulted, and the walk now halts on
 * nikic's own NodeVisitor::STOP_TRAVERSAL token the moment the cap
 * fills (order-sensitive prefix output is byte-identical, pinned).
 *
 * Constant-argument witnesses ride the same walk (the doc's "table of
 * constant arguments that differ"): per call, the scalar-ish argument
 * tokens — direct ConstFetch/Int_/String_/Float_ args, and array
 * literal items as `KEY=>value` pair tokens (the CURLOPT_SSL_VERIFYPEER
 * => false archetype; plain arrays of constants become their item
 * tokens). An empty-string argument spells as "''" (never an empty
 * token — the census wire law refuses those; see scalarToken).
 * Variables and dynamic expressions are holes: they carry no
 * token at that position (matching the "replace constant args with
 * name tokens" ruling — the sequence key never sees args, only the
 * per-slot table does).
 *
 * Per-file payload (scalar-only, SOCKETPAIR law; pre-aggregated so the
 * wire stays bounded):
 *   list of
 *   { names: list<string>,            // ordered callee names (cap below)
 *     lines: list<int>,               // call start lines, index-parallel
 *     args:  list<list<string>>,      // per-call constant-arg tokens
 *     firstLine: int, lastLine: int } // the list's span (context only)
 * Caps: MAX_CALLS_PER_LIST ordered calls, MAX_ARG_TOKENS_PER_CALL
 * tokens per call, TOKEN_MAX_BYTES per token (truncated at a UTF-8-
 * complete boundary and scrubbed control-free, roster-S01 — the wire is
 * JSON-safe by construction),
 * MAX_LISTS_PER_FILE lists per file (document order, tail dropped).
 */
final class CallSequenceMiner
{
    /** Ordered calls kept per statement list (truncation, disclosed). */
    public const MAX_CALLS_PER_LIST = 64;

    /** Constant-arg tokens kept per call (truncation, disclosed). */
    public const MAX_ARG_TOKENS_PER_CALL = 12;

    /** Byte cap of one argument token (truncation, disclosed). */
    public const TOKEN_MAX_BYTES = 80;

    /** Statement lists carried per file (document order; tail dropped). */
    public const MAX_LISTS_PER_FILE = 200;

    /**
     * Mine one file from the already-collected statement lists.
     *
     * @param list<array{stmts: list<Node\Stmt>, namespace: string, class: string, ownerKind: string}> $lists
     * @return list<array{names: list<string>, lines: list<int>, args: list<list<string>>, firstLine: int, lastLine: int}>
     */
    public function mineFile(array $lists): array
    {
        $records = [];
        foreach ($lists as $entry) {
            if (count($records) >= self::MAX_LISTS_PER_FILE) {
                break; // document order, tail dropped (cap, disclosed)
            }
            $stmts = $entry['stmts'];
            if ($stmts === []) {
                continue; // the extractor never collects empty lists
            }
            $first = $stmts[0]->getStartLine();
            $last  = $stmts[count($stmts) - 1]->getEndLine();
            if ($first <= 0 || $last <= 0 || $last < $first) {
                continue; // same line-guard every mining flavor applies
            }
            $names = [];
            $lines = [];
            $args  = [];
            // roster-S04 (fixes roster-047): counting collector, halted
            // at the cap — the old NodeFinder->find() MATERIALIZED every
            // matching call of the statement into a list that the cap
            // then sliced to MAX_CALLS_PER_LIST, so a 5k-call statement
            // allocated a 5k-entry array to keep its first 64 (the
            // engine-S32 law on this class's own one-walker page: a list
            // a streaming consumer never revisits is pure heap). The
            // replacement rides the very same NodeTraverser preorder the
            // FindingVisitor used (vendor NodeFinder is exactly traverser
            // + enterNode appends), so visited order — the pinned
            // semantics, chains included — is element-for-element the
            // old one; only the post-cap waste disappears.
            //
            // Halt mechanism, ONE idiom, documented choice: nikic's
            // NodeVisitor::STOP_TRAVERSAL returned from enterNode. Grep
            // census: this repo minted no traversal-halt venue before
            // (ApplyExtractor/BlockAstLoader anon visitors collect or
            // rewrite; BlockAstLoader:150-158 explicitly REJECTS an
            // early stop because its one batched walk must run to
            // completion for later pool consumers — the disclosed
            // counter-example, not this stream, which never revisits).
            // STOP_TRAVERSAL is the upstream-native token: the traverser
            // sets its stop flag and unwinds every open frame without
            // visiting another node (vendor NodeTraverser enterNode arm,
            // stop-flag checks after each child walk) — no exception
            // control-flow in the per-file hot path, which a throw-and-
            // catch sentinel would impose (stack-trace minting per
            // capped list).
            //
            // Cap-slot arithmetic is unchanged: a candidate whose
            // CallGraph::nameOf() is null (dynamic callee) and a
            // `Foo::class` ClassConstFetch (never a call shape, roster-
            // S03's magic-const sibling — the fold-tier CONST_SENTINEL
            // stream is LiteralMiner/SubtreeFold, composed unchanged)
            // return false here and consume NO slot, exactly as the old
            // `continue` did; the halt fires only once the 64th MINED
            // name has landed, and the 64th node's own subtree is then
            // never visited — the old consuming loop had likewise
            // already broken past appending anything from it.
            $visit = static function (Node $node) use (&$names, &$lines, &$args): bool {
                if (!$node instanceof Node\Expr\MethodCall
                    && !$node instanceof Node\Expr\StaticCall
                    && !$node instanceof Node\Expr\FuncCall) {
                    return false; // not a callee shape — never a candidate, never counted
                }
                $name = CallGraph::nameOf($node);
                if ($name === null) {
                    return false; // dynamic callee — no name, never guessed, no slot consumed
                }
                $names[] = $name;
                $lines[] = max(1, $node->getStartLine());
                $args[]  = self::constantArgTokens($node->args);
                return count($names) >= self::MAX_CALLS_PER_LIST; // cap full — halt the walk
            };
            // Closure carrier, not a plain state-carrying anon visitor:
            // constantArgTokens/clip are PRIVATE statics of this class,
            // and a closure minted in this method body keeps this class
            // as its bound scope even when invoked from the visitor
            // (ApplyExtractor :2795/:3086 and BlockAstLoader :1441 pin
            // the anon-NodeVisitorAbstract precedent this mirrors; the
            // engine-S32 NodeWalker pins the \Closure-carrier shape).
            (new NodeTraverser(new class($visit) extends NodeVisitorAbstract {
                /** @param \Closure(Node): bool $visit */
                public function __construct(private readonly \Closure $visit)
                {
                }

                /**
                 * @return int|null
                 */
                #[\Override]
                public function enterNode(Node $node): int|null
                {
                    return ($this->visit)($node) ? NodeVisitor::STOP_TRAVERSAL : null;
                }
            }))->traverse($stmts);
            if ($names === []) {
                continue; // a list with no named calls carries no sequence
            }
            $records[] = [
                'names'     => $names,
                'lines'     => $lines,
                'args'      => $args,
                'firstLine' => $first,
                'lastLine'  => $last,
            ];
        }
        return $records;
    }

    /**
     * Constant-argument witness tokens of one call site (holes are
     * simply absent — sequence matching is arg-blind by design).
     *
     * @param array<int, Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args
     * @return list<string>
     */
    private static function constantArgTokens(array $args): array
    {
        $tokens = [];
        foreach ($args as $arg) {
            if (count($tokens) >= self::MAX_ARG_TOKENS_PER_CALL) {
                break;
            }
            if (!$arg instanceof Node\Arg) {
                continue;
            }
            $direct = self::scalarToken($arg->value);
            if ($direct !== null) {
                $tokens[] = $direct;
                continue;
            }
            if ($arg->value instanceof Node\Expr\Array_) {
                foreach ($arg->value->items as $item) {
                    if (count($tokens) >= self::MAX_ARG_TOKENS_PER_CALL) {
                        break;
                    }
                    if (!$item instanceof Node\ArrayItem) {
                        continue;
                    }
                    $key   = $item->key !== null ? self::scalarToken($item->key) : null;
                    $value = self::scalarToken($item->value);
                    if ($key !== null && $value !== null) {
                        $tokens[] = self::clip($key . '=>' . $value);
                    } elseif ($value !== null) {
                        $tokens[] = self::clip($value);
                    }
                }
            }
        }
        return $tokens;
    }

    /** Scalar-ish reading of one expression, or null (hole). */
    private static function scalarToken(Node $n): ?string
    {
        if ($n instanceof Node\Expr\ConstFetch) {
            return $n->name->toString();
        }
        if ($n instanceof Node\Scalar\String_) {
            $token = self::clip($n->value);
            // The empty-string argument is a REAL data point ('' glue,
            // '' regex replacement — the armed-run-aborting shape is plain
            // PHP, universal in real code), so it is spelled "''" —
            // its own source spelling — instead of minting a token the
            // census wire law rejects or dropping it to a hole and
            // losing the signal. A literal source "''" conflates with
            // the empty string here, the same value-class conflation
            // bareword names and strings already share (disclosed).
            return $token === '' ? "''" : $token;
        }
        if ($n instanceof Node\Scalar\Int_) {
            return (string) $n->value;
        }
        if ($n instanceof Node\Scalar\Float_) {
            return \var_export($n->value, true); // locale-independent '.' decimal
        }
        if ($n instanceof Node\Expr\ClassConstFetch && $n->name instanceof Node\Identifier) {
            $class = $n->class instanceof Node\Name
                ? CensusNames::shortName($n->class->toString())
                : '?';
            return $class . '::' . $n->name->name;
        }
        return null;
    }

    /**
     * Display clip (roster-S01, fixes roster-001/-013): the SAME shared
     * scrub grammar as LiteralMiner::clip — forge bytes through the ONE
     * venue {@see ControlText::substitute()}, tabs spelled '\t' exactly
     * as the literal flavor does (both clips agree), and a byte-budget
     * overflow backs off to the LAST COMPLETE UTF-8 sequence through
     * {@see TextTruncator::cap()} before appending "…". The historic raw
     * substr severed multi-byte arguments at the cap, and the dangling
     * lead byte threw at the worker's JSON_THROW_ON_ERROR payload
     * encode — the catch-all then discarded the whole file (silent
     * detection loss). Already-invalid input stays a raw byte-cut;
     * truncation never launders garbage. Cap arithmetic (budget
     * TOKEN_MAX_BYTES-1 plus the 3-byte ellipsis) unchanged.
     */
    private static function clip(string $v): string
    {
        $v = str_replace("\t", "\\t", ControlText::substitute($v));
        if (strlen($v) <= self::TOKEN_MAX_BYTES) {
            return $v;
        }
        // Line arm unbounded: after substitution no raw LF byte can
        // survive, so only the byte budget ever cuts.
        [$body] = TextTruncator::cap($v, PHP_INT_MAX, self::TOKEN_MAX_BYTES - 1);
        return $body . "\u{2026}";
    }
}
