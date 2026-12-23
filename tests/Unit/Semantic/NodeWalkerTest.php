<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Semantic;

use PhpParser\Node;
use PHPUnit\Framework\TestCase;
use Phpdup\Parsing\AstParser;
use Phpdup\Semantic\NodeWalker;

/**
 * Contract pins for the engine-S32 single-pass walker (fixes
 * engine-034). Every Semantic producer's key-insertion / list order is
 * pinned behavior (assertSame on ordered arrays in the sibling suites),
 * and that guarantee rests on NodeWalker visiting the SAME node
 * sequence the old NodeFinder::find() foreach consumed: preorder,
 * root-included, exactly once, nested closures included.
 */
final class NodeWalkerTest extends TestCase
{
    public function testVisitsRootFirstThenDescendantsInPreorder(): void
    {
        $stmts = (new AstParser())->parseCode(
            '<?php function f($x) { $y = $x->m(1); }'
        );
        $this->assertNotNull($stmts);
        $root = $stmts[0];

        $seen = [];
        NodeWalker::walk($root, static function (Node $n) use (&$seen): void {
            $seen[] = $n;
        });

        $this->assertSame($root, $seen[0], 'the root node is visited (find() included it)');
        $ids = array_map(static fn (Node $n): int => spl_object_id($n), $seen);
        $this->assertCount(count($ids), array_unique($ids), 'each node exactly once');

        // preorder: the MethodCall is seen BEFORE its own receiver and
        // before its literal argument — the same sequence the old
        // FindingVisitor's collected list fed the consuming foreach.
        // (the param $x is visited earlier by document position; identity
        // matching against the call's own children is the real pin)
        $callAt = $this->indexOf($seen, static fn (Node $n): bool => $n instanceof Node\Expr\MethodCall);
        $call = $seen[$callAt];
        $this->assertInstanceOf(Node\Expr\MethodCall::class, $call);
        $varAt = $this->indexOf($seen, static fn (Node $n): bool => spl_object_id($n) === spl_object_id($call->var));
        $litAt = $this->indexOf($seen, static fn (Node $n): bool => $n instanceof Node\Scalar\Int_);
        $this->assertLessThan($varAt, $callAt, 'preorder: a call precedes its own children');
        $this->assertLessThan($litAt, $callAt);
    }

    public function testNestedClosuresAreWalked(): void
    {
        $stmts = (new AstParser())->parseCode(
            '<?php function outer($a) { $c = function ($b) { return $b->deep(); }; return $c; }'
        );
        $this->assertNotNull($stmts);

        $sawDeep = false;
        NodeWalker::walk($stmts[0], static function (Node $n) use (&$sawDeep): void {
            if ($n instanceof Node\Expr\MethodCall && $n->name instanceof Node\Identifier && $n->name->name === 'deep') {
                $sawDeep = true;
            }
        });
        $this->assertTrue($sawDeep, 'descendants inside nested closures are visited, like the old find()');
    }

    public function testTrivialStatementStillWalksItsOwnNodes(): void
    {
        $stmts = (new AstParser())->parseCode('<?php $a = 1;');
        $this->assertNotNull($stmts);

        $count = 0;
        NodeWalker::walk($stmts[0], static function (Node $n) use (&$count): void {
            $count++;
        });
        $this->assertGreaterThan(1, $count, 'root plus its sub-nodes are all visited');
    }

    /** @param list<Node> $nodes */
    private function indexOf(array $nodes, \Closure $test): int
    {
        foreach ($nodes as $i => $n) {
            if ($test($n)) {
                return $i;
            }
        }
        $this->fail('no matching node was visited');
    }

    /**
     * E-42 (fixes once-155) — contract pins for the single
     * child-extraction venue. Seven legs (Normalizer's effectful-Arg
     * probe, TrinityCollapser's two stack walkers, AptedDistance's
     * orderedChildren, AstSerializer's nodeCount / collectSubNodes,
     * SubtreeMiner's childNodes, ObservationDescriptor's descriptor
     * walk) hand-rolled this extraction; the /tmp differential harness
     * behind reviews/exec/E-42.impl.md proved children() byte-for-byte
     * identical to all of them over 2.4M node visits / 148 node
     * classes. These tests pin the FOLKLORE itself, not the retired
     * legs, so future consolidation rides a stable contract.
     */

    public function testChildrenEmitPhysicalSourceOrderForControlFlow(): void
    {
        $stmts = (new AstParser())->parseCode(
            '<?php if ($c) { $a; } elseif ($d) { $b; } else { $e; }'
        );
        $this->assertNotNull($stmts);
        $if = $stmts[0];
        $this->assertInstanceOf(Node\Stmt\If_::class, $if);

        // getSubNodeNames is cond, stmts, elseifs, else — the venue
        // takes them in exactly that physical order: the condition,
        // then the then-branch statements, then each elseif node,
        // then the else node (their interiors are NOT flattened —
        // these are the DIRECT children only).
        $kids = NodeWalker::children($if);
        $this->assertSame($if->cond, $kids[0]);
        $this->assertSame($if->stmts[0], $kids[1]);
        $this->assertCount(1, $if->elseifs);
        $this->assertSame($if->elseifs[0], $kids[2]);
        $this->assertNotNull($if->else);
        $this->assertSame($if->else, $kids[3]);
        $this->assertCount(4, $kids);
    }

    public function testChildrenCarryFunctionLikeBodyAfterParams(): void
    {
        $stmts = (new AstParser())->parseCode(
            '<?php class B { #[X] public function m(int $i, string $s = "d"): void { go(); } }'
        );
        $this->assertNotNull($stmts);
        $method = $stmts[0]->stmts[0];
        $this->assertInstanceOf(Node\Stmt\ClassMethod::class, $method);

        // The FunctionLike body-handling note: stmts ride the slot
        // order — attrGroups, flags(scalar, skipped), byRef(scalar,
        // skipped), name, params, returnType, stmts. The body IS a
        // sub-node slot, so the generic walk already carried it; the
        // pin is that nothing re-sorts it.
        $kids = NodeWalker::children($method);
        $classes = array_map(static fn (Node $n): string => $n::class, $kids);
        $this->assertSame(Node\AttributeGroup::class, $classes[0], 'attrGroups first — declared slot order');
        $this->assertSame(Node\Identifier::class, $classes[1], 'then the method name');
        $this->assertSame([Node\Param::class, Node\Param::class], array_slice($classes, 2, 2), 'then params in order');
        $this->assertSame(Node\Identifier::class, $classes[4], 'then the return type');
        $this->assertSame(Node\Stmt\Expression::class, $classes[5], 'then body statements (expression statements ride Stmt\\Expression)');
        // identity: the very objects the slots hold, no copies
        $this->assertSame($method->params[0], $kids[2]);
        $this->assertSame($method->stmts[0], $kids[5]);
    }

    public function testChildrenPlaceCallNameBeforeArguments(): void
    {
        $stmts = (new AstParser())->parseCode(
            '<?php f(1, name: 2, ...$rest);'
        );
        $this->assertNotNull($stmts);
        $call = $stmts[0]->expr;
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $call);

        // The arguments-vs-subnodes ordering note: name, args — the
        // callee precedes its arguments, and the three Arg forms
        // (positional, named, spread) keep their physical order.
        $kids = NodeWalker::children($call);
        $this->assertSame($call->name, $kids[0]);
        $this->assertCount(4, $kids, 'name + three Args');
        $this->assertSame($call->getArgs()[0], $kids[1]);
        $this->assertSame($call->getArgs()[2], $kids[3]);
        $named = $call->getArgs()[1];
        $this->assertNotNull($named->name, 'the named-arg form is just an Arg with a name slot');
    }

    public function testChildrenSkipScalarsNullsAndNonNodeArrayEntries(): void
    {
        $synthetic = new class extends Node\Stmt {
            public mixed $scalar = null;
            public mixed $nothing = null;
            public mixed $holey = null;
            public mixed $kid = null;

            public function getType(): string
            {
                return 'AnonTestStmt';
            }

            /** @return array<int, string> */
            public function getSubNodeNames(): array
            {
                return ['scalar', 'nothing', 'holey', 'kid'];
            }
        };
        $v1 = new Node\Expr\Variable('a');
        $v2 = new Node\Expr\Variable('b');
        $v3 = new Node\Expr\Variable('c');
        $synthetic->scalar = 7;      // a scalar slot (like Param::$byRef)
        $synthetic->nothing = null;   // an empty direct slot (like Arg::$name)
        $synthetic->holey  = [null, $v1, 'x', $v2]; // array with non-Node entries
        $synthetic->kid    = $v3;     // a direct Node slot

        $kids = NodeWalker::children($synthetic);
        $this->assertSame([$v1, $v2, $v3], $kids, 'slot order, array flattened, non-Nodes skipped');
        $this->assertSame(
            array_map('spl_object_id', [$v1, $v2, $v3]),
            array_map('spl_object_id', $kids),
            'identity preserved — the venue returns the very objects the slots hold'
        );
    }

    public function testChildrenExtractsVarLikeIdentifierAndThrowArms(): void
    {
        // PHP-Parser 5 quirk law, extraction lens: a property item's
        // name is a VarLikeIdentifier (a subclass of Identifier — the
        // instanceof-Node arm catches it, nothing class-specific may
        // be special-cased), and v5 has NO Stmt\Throw_ — `throw` in
        // expression position is Node\Expr\Throw_, one child, its
        // expression. Both kinds must ride the generic walk unharmed.
        $stmts = (new AstParser())->parseCode(
            '<?php class A { public int $x = 5; function m(){ $f = fn() => throw new E; } }'
        );
        $this->assertNotNull($stmts);

        $property = $stmts[0]->stmts[0];
        $this->assertInstanceOf(Node\Stmt\Property::class, $property);
        $item = $property->props[0];
        $itemKids = NodeWalker::children($item);
        $this->assertContainsOnlyInstancesOf(Node::class, $itemKids);
        $this->assertSame($item->name, $itemKids[0]);
        $this->assertInstanceOf(Node\VarLikeIdentifier::class, $itemKids[0]);

        $assign = $stmts[0]->stmts[1]->stmts[0]->expr;
        $this->assertInstanceOf(Node\Expr\Assign::class, $assign);
        $arrow = $assign->expr;
        $this->assertInstanceOf(Node\Expr\ArrowFunction::class, $arrow);
        $this->assertInstanceOf(Node\Expr\Throw_::class, $arrow->expr);
        $this->assertSame([$arrow->expr->expr], NodeWalker::children($arrow->expr), 'Throw_ carries exactly its expression (the New_ node)');
    }

    public function testChildrenDfsMatchesWalkPreorderAcrossDiverseStatements(): void
    {
        // The venue must compose into the SAME preorder the visitor
        // already guarantees — root, then each child's full subtree in
        // slot order — or consolidating consumers through it would
        // move emitted sequences. This is the in-suite mirror of the
        // /tmp differential harness.
        $stmts = (new AstParser())->parseCode(
            '<?php class K { use T1; const C = 1;
                public int $p = 2;
                #[A] public function m(int &$r = 0, mixed ...$x): ?string {
                    $a = [1 => 2, 3];
                    $s = "i$d" . <<<EOT
                    here $d
                    EOT;
                    try { goto end; loop: ; yield from g(); }
                    catch (E1 | E2 $e) { exit; } finally { die(); }
                    end: return match(true) { $r < 0 => -1, default => $a ?? $x };
                } }
            enum Suit: string { case Hearts = "H"; }
            $h = new class(1) implements I { public function i(): void {} };
            $n = $o?->x?->y[1];
            if ($c): elseif ($d): else: endif;'
        );
        $this->assertNotNull($stmts);

        foreach ($stmts as $top) {
            $viaWalk = [];
            NodeWalker::walk($top, static function (Node $n) use (&$viaWalk): void {
                $viaWalk[] = spl_object_id($n);
            });

            $viaChildren = [];
            $queue = [$top];
            while ($queue !== []) {
                $n = array_shift($queue);
                $viaChildren[] = spl_object_id($n);
                array_unshift($queue, ...NodeWalker::children($n));
            }

            $this->assertSame(
                $viaWalk,
                $viaChildren,
                'children()-DFS visits exactly the walk() preorder for ' . $top::class
            );
        }
    }
}
