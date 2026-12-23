<?php
declare(strict_types=1);

namespace Phpdup\Ir;

use PhpParser\Node;
use Phpdup\Ir\Nodes\AssignIr;
use Phpdup\Ir\Nodes\BlockIr;
use Phpdup\Ir\Nodes\BranchIr;
use Phpdup\Ir\Nodes\CallIr;
use Phpdup\Ir\Nodes\DbDeleteIr;
use Phpdup\Ir\Nodes\DbExecuteIr;
use Phpdup\Ir\Nodes\DbQueryIr;
use Phpdup\Ir\Nodes\DbReadIr;
use Phpdup\Ir\Nodes\DbWriteIr;
use Phpdup\Ir\Nodes\LiteralIr;
use Phpdup\Ir\Nodes\LoopIr;
use Phpdup\Ir\Nodes\ReturnIr;
use Phpdup\Ir\Nodes\VarIr;
use Phpdup\Normalization\DbOpRegistry;
use Phpdup\Normalization\SqlTableExtractor;
use Phpdup\Parsing\CacheBlob;

/**
 * Lifts a PhpParser AST node into the phpdup IR.
 *
 * Recognises a small but useful subset of PHP semantics — DB
 * operations (via {@see DbOpRegistry}), simple assignments,
 * compound assignments (+=, -=, .=, ??=, etc.), pre/post inc/dec,
 * branches, loops, returns, and generic calls — and lifts the rest
 * into a coarse `CallIr` / `LiteralIr` / `VarIr` form.
 *
 * **Failure mode**
 *
 * The lifter is *partial* by design: when an input shape isn't
 * recognised (e.g. `eval`, `goto`, complex variable-variables) the
 * lifter returns `null` and the caller falls back to AST-level
 * scoring. Per the plan's risk-mitigation note: "fall back to AST
 * scoring on lift failure (Lifter returns null)".
 *
 * Only `\Error`-family failures are laundered into that `null`;
 * programmer bugs in any `\Exception` branch propagate loudly
 * instead of hiding as a silent fallback. Refused lifts are
 * observable via {@see liftRefusals()} / {@see lastLiftError()}.
 * Over-depth inputs are refused at the entry by the engine-S15
 * pre-flight (shared budget `CacheBlob::MAX_DEPTH`) through the
 * same observable seam — the `\Error` catch is not the depth gate.
 *
 * **Determinism**
 *
 * Two semantically equivalent ASTs lift to byte-identical IR (both
 * via `serialize()` and via {@see IrPrinter}). That is the whole
 * point — IR-to-IR similarity is then a near-trivial computation.
 * `switch` is desugared into the same nested-`BranchIr` if/elseif
 * chain a hand-written counterpart produces — including the
 * `equal` comparison symbol a genuine `$x == $v` lifts to — so a
 * switch and its if-chain form emit identical token streams.
 */
final class IrLifter
{
    /** @var int<0, max> Count of refused lifts (\Error-family or the engine-017 depth gate) since construction. */
    private int $refusalCount = 0;

    /** Message of the most recent refused lift, for observability. */
    private ?string $lastLiftError = null;

    public function __construct(
        private readonly DbOpRegistry $registry = new DbOpRegistry(),
    ) {
    }

    /** Top-level entry point: lift an AST node into IR. Returns null on failure. */
    public function lift(Node $node): ?IrNode
    {
        // engine-S15 (engine-017): depth pre-flight at the entry, ahead
        // of the liftNode recursion. The screening is iterative (via
        // CacheBlob::exceedsDepth against the one shared budget
        // CacheBlob::MAX_DEPTH), so a hostile chain is refused through
        // the same observable seam as every other lift refusal — the
        // \Error catch below is NO LONGER load-bearing for depth: it
        // could not catch a C-stack crash anyway, and past-budget
        // inputs now never reach the recursion at all.
        if (CacheBlob::exceedsDepth([$node])) {
            $this->refusalCount++;
            $this->lastLiftError = 'IrLifter::lift() refuses nodes nesting deeper than CacheBlob::MAX_DEPTH (engine-017 depth pre-flight)';
            return null;
        }
        try {
            return $this->liftNode($node);
        } catch (\Error $error) {
            // An unsupported input shape surfacing as an engine-level
            // error (\Error, \TypeError) is the documented graceful
            // fallback. Programmer bugs in any \Exception branch are
            // NOT swallowed here — laundering them hid lifter defects.
            $this->refusalCount++;
            $this->lastLiftError = $error->getMessage();
            return null;
        }
    }

    /** Number of lifts this instance has refused (\Error-family or the depth pre-flight). */
    public function liftRefusals(): int
    {
        return $this->refusalCount;
    }

    /** Message of the most recent refused lift, or null when none was refused. */
    public function lastLiftError(): ?string
    {
        return $this->lastLiftError;
    }

    private function liftNode(Node $node): IrNode
    {
        // Container statements with their own bodies.
        if ($node instanceof Node\Stmt\Function_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure
            || $node instanceof Node\Expr\ArrowFunction
        ) {
            $stmts = $node instanceof Node\Expr\ArrowFunction
                ? [new Node\Stmt\Return_($node->expr)]
                : ($node->stmts ?? []);
            return new BlockIr($this->liftStmtList($stmts));
        }

        if ($node instanceof Node\Stmt\Expression) {
            return $this->liftExpr($node->expr);
        }

        if ($node instanceof Node\Stmt\Return_) {
            return new ReturnIr($node->expr !== null ? $this->liftExpr($node->expr) : null);
        }

        if ($node instanceof Node\Stmt\If_) {
            $cond = $this->liftExpr($node->cond);
            $then = new BlockIr($this->liftStmtList($node->stmts));
            // An if may carry elseifs AND a final else; both must
            // survive as one nested chain (the else is the chain's
            // terminal), otherwise a three-arm if silently loses its
            // elseif bodies.
            $else = $this->liftElseIfChain($node->elseifs, $node->else);
            return new BranchIr($cond, $then, $else);
        }

        if ($node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\Do_
            || $node instanceof Node\Stmt\Foreach_
        ) {
            return new LoopIr(new BlockIr($this->liftStmtList($node->stmts)));
        }

        if ($node instanceof Node\Stmt\Switch_) {
            return $this->liftSwitch($node);
        }

        if ($node instanceof Node\Expr) {
            return $this->liftExpr($node);
        }

        // Fallback: serialise as a generic call against the node class
        // name so distinct unrecognised constructs are at least
        // distinguishable.
        return new CallIr(strtolower(self::shortClass($node)));
    }

    /**
     * Fold an elseif chain into nested BranchIr nodes whose terminal
     * `else` is the trailing else block (null when the chain simply
     * ends). Empty chain with no trailing else lifts to null.
     *
     * engine-015: the walk is iterative and tail-first — modelled on
     * {@see buildSwitchChain()}, the two chain builders now share one
     * shape. The old recursion spent one PHP frame per arm (and one
     * `array_shift` copy of the shrinking list), so a 50k-elseif if
     * exhausted the C stack. Wrapping from the terminal arm upwards
     * emits the identical nested BranchIr chain: the per-arm lift
     * passes are pure, so arm order of evaluation cannot move a byte.
     *
     * @param list<Node\Stmt\ElseIf_> $elseifs
     */
    private function liftElseIfChain(array $elseifs, ?Node\Stmt\Else_ $trailingElse): ?IrNode
    {
        $chain = $trailingElse === null
            ? null
            : new BlockIr($this->liftStmtList($trailingElse->stmts));
        for ($i = count($elseifs) - 1; $i >= 0; $i--) {
            $arm = $elseifs[$i];
            $chain = new BranchIr(
                $this->liftExpr($arm->cond),
                new BlockIr($this->liftStmtList($arm->stmts)),
                $chain,
            );
        }
        return $chain;
    }

    private function liftSwitch(Node\Stmt\Switch_ $node): IrNode
    {
        // Unfold each case into a chain of BranchIr — each case becomes
        // an `if (subject == case_value) <body> else <next>`. The
        // comparison uses the exact symbol shortBinaryOp() gives a
        // genuine `$x == $v`, so a switch and its hand-written if-chain
        // counterpart lift to identical IR.
        $subject = $this->liftExpr($node->cond);
        $cases = $node->cases;

        $defaultIndex = null;
        foreach ($cases as $i => $case) {
            if ($case->cond === null) {
                $defaultIndex = $i;
                break; // first default is the else terminal; later ones fold into it
            }
        }

        // engine-S29 (engine-031): the folded tails live as spans over
        // ONE statement buffer instead of per-arm array_merge copies.
        $tails = $this->layoutCaseTails($cases);
        $else = $defaultIndex === null
            ? null
            : new BlockIr($this->liftStmtSpan(
                $tails['buf'],
                $tails['starts'][$defaultIndex],
                $tails['ends'][$defaultIndex],
            ));

        return $this->buildSwitchChain($subject, $cases, $else, $tails);
    }

    /**
     * Emit the chain arms: every non-default case keeps its test in
     * physical position order, each body is the folded fallthrough
     * body, and the deepest `else` is the default's folded body — or
     * null, exactly like an if/elseif chain that has no else (no
     * empty trailing BlockIr residue).
     *
     * @param list<Node\Stmt\Case_> $cases
     * @param array{buf: list<Node\Stmt>, starts: list<int>, ends: list<int>} $tails
     */
    private function buildSwitchChain(
        IrNode $subject,
        array $cases,
        ?IrNode $else,
        array $tails
    ): IrNode {
        $armIndexes = [];
        foreach ($cases as $i => $case) {
            if ($case->cond !== null) {
                $armIndexes[] = $i; // the default is the else terminal; duplicates fold into it
            }
        }
        $chain = $else;
        for ($k = count($armIndexes) - 1; $k >= 0; $k--) {
            $i = $armIndexes[$k];
            $chain = new BranchIr(
                new CallIr(self::compareSymbol(), [$subject, $this->liftExpr($cases[$i]->cond)]),
                new BlockIr($this->liftStmtSpan($tails['buf'], $tails['starts'][$i], $tails['ends'][$i])),
                $chain,
            );
        }
        return $chain ?? new BlockIr([]);
    }

    /**
     * Fold PHP's physical fallthrough into each case's effective
     * statement list — as spans over one shared buffer rather than
     * merged copies (engine-031). Each physical case appends its
     * statements to the buffer exactly once (a trailing bare break
     * never joins, see the elision policy below); the case's folded
     * body is then the span [starts[i], ends[i]) ending at the first
     * following terminator's truncated segment, or the buffer end.
     *
     * The old per-arm recursive `array_merge` fold re-materialised the
     * entire downstream tail for every arm — O(N^2) fold passes
     * (O(N^3) statement copies) on a fall-through-heavy switch. The
     * layout costs one append per statement plus one boundary pass,
     * and the arms lift in place from their spans.
     *
     * Elision policy (unchanged): only a trailing bare break is
     * recognised as a terminator, and only that one is stripped —
     * `break 2;` and breaks that are not the final statement keep
     * their `call:break_` token and leave the case folding onward.
     * Pinning this keeps the desugaring stable rather than clever.
     *
     * @param list<Node\Stmt\Case_> $cases
     * @return array{buf: list<Node\Stmt>, starts: list<int>, ends: list<int>}
     */
    private function layoutCaseTails(array $cases): array
    {
        $buf = [];
        $starts = [];
        $ends = [];
        $terminated = [];
        foreach ($cases as $i => $case) {
            $starts[$i] = count($buf);
            $stmts = $case->stmts;
            $last = $stmts === [] ? null : $stmts[count($stmts) - 1];
            if ($last instanceof Node\Stmt\Break_ && $last->num === null) {
                $stmts = array_slice($stmts, 0, count($stmts) - 1);
                $terminated[$i] = true; // the bare break ends here and is never folded
            } else {
                $terminated[$i] = false;
            }
            foreach ($stmts as $stmt) {
                $buf[] = $stmt;
            }
            $ends[$i] = count($buf);
        }

        // A non-terminated case falls through to the next case's span;
        // walking backwards, every tail runs on to the end of the
        // first following terminator's segment (or the buffer end).
        $bound = count($buf);
        for ($i = count($cases) - 1; $i >= 0; $i--) {
            if ($terminated[$i]) {
                $bound = $ends[$i];
            } else {
                $ends[$i] = $bound;
            }
        }

        return ['buf' => $buf, 'starts' => $starts, 'ends' => $ends];
    }

    /**
     * The IR symbol for a switch arm's comparison, derived (not
     * re-spelled) so it can never drift from what `==` lifts to.
     */
    private static function compareSymbol(): string
    {
        return self::shortBinaryOp(new Node\Expr\BinaryOp\Equal(
            new Node\Expr\ConstFetch(new Node\Name('null')),
            new Node\Expr\ConstFetch(new Node\Name('null')),
        ));
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @return list<IrNode>
     */
    private function liftStmtList(array $stmts): array
    {
        return $this->liftStmtSpan($stmts, 0, count($stmts));
    }

    /**
     * Lift the statements in [$from, $to) of a shared list — the span
     * form lets switch arms read their folded bodies straight out of
     * one buffer (engine-031) instead of merged per-arm copies.
     *
     * @param list<Node\Stmt> $stmts
     * @return list<IrNode>
     */
    private function liftStmtSpan(array $stmts, int $from, int $to): array
    {
        $out = [];
        for ($i = $from; $i < $to; $i++) {
            $out[] = $this->liftNode($stmts[$i]);
        }
        return $out;
    }

    private function liftExpr(Node\Expr $expr): IrNode
    {
        // Assignments — collapse the LHS shape.
        if ($expr instanceof Node\Expr\Assign) {
            $target = match (true) {
                $expr->var instanceof Node\Expr\Variable          => 'var',
                $expr->var instanceof Node\Expr\PropertyFetch     => 'prop',
                $expr->var instanceof Node\Expr\StaticPropertyFetch => 'static-prop',
                $expr->var instanceof Node\Expr\ArrayDimFetch     => 'index',
                default                                            => 'other',
            };
            return new AssignIr($target, $this->liftExpr($expr->expr));
        }

        // AssignOp: +=, -=, .=, ??=, etc.
        if ($expr instanceof Node\Expr\AssignOp) {
            $target = match (true) {
                $expr->var instanceof Node\Expr\Variable          => 'var',
                $expr->var instanceof Node\Expr\PropertyFetch     => 'prop',
                $expr->var instanceof Node\Expr\StaticPropertyFetch => 'static-prop',
                $expr->var instanceof Node\Expr\ArrayDimFetch     => 'index',
                default                                            => 'other',
            };
            // Concat needs to reconstruct the binary op so that `$x .= $y`
            // lifts to the same IR as `$x = $x . $y`.
            if ($expr instanceof Node\Expr\AssignOp\Concat) {
                $reconstructed = new Node\Expr\BinaryOp\Concat($expr->var, $expr->expr);
                return new AssignIr($target, $this->liftExpr($reconstructed));
            }
            // Other AssignOp (+=, -=, ??=, etc.) are treated as mutations.
            return new AssignIr($target, new LiteralIr('int'));
        }

        // Pre/Post Inc/Dec — treated as var assignments (+= 1 or -= 1).
        if ($expr instanceof Node\Expr\PreInc || $expr instanceof Node\Expr\PostInc
            || $expr instanceof Node\Expr\PreDec || $expr instanceof Node\Expr\PostDec) {
            return new AssignIr('var', new LiteralIr('int'));
        }

        // DB-recognised calls.
        $dbIr = $this->tryLiftDbCall($expr);
        if ($dbIr !== null) {
            return $dbIr;
        }

        // Generic calls.
        if ($expr instanceof Node\Expr\StaticCall) {
            $sym = ($expr->name instanceof Node\Identifier ? strtolower($expr->name->name) : 'unknown');
            return new CallIr($sym, $this->liftArgs($expr->args));
        }
        if ($expr instanceof Node\Expr\MethodCall || $expr instanceof Node\Expr\NullsafeMethodCall) {
            $sym = ($expr->name instanceof Node\Identifier ? strtolower($expr->name->name) : 'unknown');
            return new CallIr($sym, $this->liftArgs($expr->args));
        }
        if ($expr instanceof Node\Expr\FuncCall) {
            $sym = ($expr->name instanceof Node\Name ? strtolower($expr->name->toString()) : 'unknown');
            return new CallIr($sym, $this->liftArgs($expr->args));
        }

        // Variables and literals.
        if ($expr instanceof Node\Expr\Variable) {
            return new VarIr();
        }
        if ($expr instanceof Node\Scalar\String_) {
            return new LiteralIr('str');
        }
        if ($expr instanceof Node\Scalar\Int_) {
            return new LiteralIr('int');
        }
        if ($expr instanceof Node\Scalar\Float_) {
            return new LiteralIr('float');
        }
        if ($expr instanceof Node\Expr\ConstFetch) {
            $name = strtolower($expr->name->toString());
            if (in_array($name, ['true', 'false'], true)) {
                return new LiteralIr('bool');
            }
            if ($name === 'null') {
                return new LiteralIr('null');
            }
            return new CallIr('const:' . $name);
        }

        // Binary ops and ternary fall through to a generic CallIr.
        if ($expr instanceof Node\Expr\BinaryOp) {
            return new CallIr(
                self::shortBinaryOp($expr),
                [$this->liftExpr($expr->left), $this->liftExpr($expr->right)],
            );
        }
        if ($expr instanceof Node\Expr\Ternary) {
            return new BranchIr(
                $this->liftExpr($expr->cond),
                $expr->if !== null ? $this->liftExpr($expr->if) : new LiteralIr('null'),
                $this->liftExpr($expr->else),
            );
        }

        // Last resort: a CallIr labelled by node class so distinct
        // unrecognised constructs don't all collapse to the same shape.
        return new CallIr(strtolower(self::shortClass($expr)));
    }

    /**
     * php-parser 5.9 types CallLike `$args` as a key-unspecified array of
     * Arg|VariadicPlaceholder|ArgPlaceholder. Both placeholder kinds are
     * syntax holes with no value to lift (first-class callables and partial
     * application), so the Arg guard below skips them — as it already did.
     *
     * @param array<array-key,Node\Arg|Node\VariadicPlaceholder|Node\ArgPlaceholder> $args
     * @return list<IrNode>
     */
    private function liftArgs(array $args): array
    {
        $out = [];
        foreach ($args as $a) {
            if ($a instanceof Node\Arg) {
                $out[] = $this->liftExpr($a->value);
            }
        }
        return $out;
    }

    private function tryLiftDbCall(Node\Expr $expr): ?IrNode
    {
        // Static call.
        if ($expr instanceof Node\Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $op = $this->registry->lookupMethod($expr->name->name);
            if ($op === null) {
                return null;
            }
            $entity = $expr->class instanceof Node\Name ? self::lastSegment($expr->class->toString()) : '?';
            return self::buildDbIr($op, $entity, $expr);
        }
        // Method call.
        if (($expr instanceof Node\Expr\MethodCall || $expr instanceof Node\Expr\NullsafeMethodCall)
            && $expr->name instanceof Node\Identifier
        ) {
            $op = $this->registry->lookupMethod($expr->name->name);
            if ($op === null) {
                return null;
            }
            // Doctrine-style: first arg may be a class const; surface as entity.
            $entity = self::extractEntityFromFirstArg($expr->args) ?? '?';
            return self::buildDbIr($op, $entity, $expr);
        }
        // Function call.
        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name) {
            $name = $expr->name->toString();
            $op = $this->registry->lookupFunction($name);
            if ($op === null) {
                return null;
            }
            return self::buildDbIr($op, '?', $expr);
        }
        return null;
    }

    private static function buildDbIr(string $op, string $entity, Node\Expr $expr): IrNode
    {
        // For Q/X ops, try to lift a SQL string from the first arg
        // and surface its verb + table as a richer IR node.
        $args = $expr instanceof Node\Expr\StaticCall ? $expr->args
              : ($expr instanceof Node\Expr\MethodCall ? $expr->args
              : ($expr instanceof Node\Expr\NullsafeMethodCall ? $expr->args
              : ($expr instanceof Node\Expr\FuncCall ? $expr->args
              : [])));
        if (in_array($op, [DbOpRegistry::OP_QUERY, DbOpRegistry::OP_EXECUTE], true)) {
            foreach ($args as $a) {
                if ($a instanceof Node\Arg && $a->value instanceof Node\Scalar\String_) {
                    $parsed = SqlTableExtractor::extract($a->value->value);
                    if ($parsed !== null) {
                        [$verb, $table] = $parsed;
                        return match ($verb) {
                            'SELECT'             => new DbReadIr($table ?? '?', 'sql'),
                            'INSERT', 'UPDATE',
                            'REPLACE'            => new DbWriteIr($table ?? '?', 'sql'),
                            'DELETE'             => new DbDeleteIr($table ?? '?', 'sql'),
                            default              => new DbQueryIr($verb, $table ?? '?'),
                        };
                    }
                }
            }
        }
        return match ($op) {
            DbOpRegistry::OP_READ    => new DbReadIr(strtolower($entity)),
            DbOpRegistry::OP_WRITE   => new DbWriteIr(strtolower($entity)),
            DbOpRegistry::OP_DELETE  => new DbDeleteIr(strtolower($entity)),
            DbOpRegistry::OP_EXECUTE => new DbExecuteIr(strtolower($entity)),
            default                  => new DbQueryIr('?', strtolower($entity)),
        };
    }

    /**
     * The entity is present only when the first arg is a real Arg; any
     * placeholder (VariadicPlaceholder / php-parser 5.9 ArgPlaceholder)
     * or a key-unspecified list with no 0 entry yields null — as before.
     *
     * @param array<array-key,Node\Arg|Node\VariadicPlaceholder|Node\ArgPlaceholder> $args
     */
    private static function extractEntityFromFirstArg(array $args): ?string
    {
        $first = $args[0] ?? null;
        if (!$first instanceof Node\Arg) {
            return null;
        }
        if ($first->value instanceof Node\Expr\ClassConstFetch
            && $first->value->class instanceof Node\Name
            && $first->value->name instanceof Node\Identifier
            && strtolower($first->value->name->name) === 'class'
        ) {
            return self::lastSegment($first->value->class->toString());
        }
        if ($first->value instanceof Node\Scalar\String_) {
            return $first->value->value;
        }
        return null;
    }

    private static function lastSegment(string $name): string
    {
        $parts = explode('\\', $name);
        return (string)end($parts);
    }

    private static function shortClass(Node $n): string
    {
        $cls = $n::class;
        $idx = strrpos($cls, '\\');
        return $idx === false ? $cls : substr($cls, $idx + 1);
    }

    private static function shortBinaryOp(Node\Expr\BinaryOp $b): string
    {
        return strtolower(str_replace('PhpParser\\Node\\Expr\\BinaryOp\\', '', $b::class));
    }
}
