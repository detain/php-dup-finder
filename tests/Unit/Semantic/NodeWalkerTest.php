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
}
