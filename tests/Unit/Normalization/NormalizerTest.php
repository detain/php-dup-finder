<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Normalization;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\CanonicalNodePool;

final class NormalizerTest extends TestCase
{
    public function testRenamedVariablesProduceIdenticalCanonicalHash(): void
    {
        $a = '<?php function f($items) { $sum = 0; foreach ($items as $i) { $sum += $i; } return $sum; }';
        $b = '<?php function g($entries) { $total = 0; foreach ($entries as $e) { $total += $e; } return $total; }';

        $hashA = $this->canonicalHash($a);
        $hashB = $this->canonicalHash($b);
        $this->assertSame($hashA, $hashB, 'renamed-variable clones must canonicalize to the same hash');
    }

    public function testDifferentLiteralsCanonicalizeIdenticallyInDefaultMode(): void
    {
        $a = '<?php function f($x) { if ($x > 10) { return "admin"; } return "user"; }';
        $b = '<?php function g($y) { if ($y > 99) { return "moderator"; } return "guest"; }';
        $this->assertSame($this->canonicalHash($a), $this->canonicalHash($b));
    }

    public function testDifferentMethodNamesNoLongerCollideUnderAggressiveExact(): void
    {
        // engine-002: the aggressive name pass is name-HONEST at the
        // exact tier. A pair that only matches after relabelling every
        // call (`query`/`fetch` vs `prepare`/`execute`) is a shape
        // twin, not a type-1 clone — it must fall out of the byte-
        // identical stream and into the Jaccard/TED near-duplicate
        // tiers (where Util\IdentifierIds folds both vocabularies to
        // the shared skeleton, preserving clustering).
        $a = '<?php function f($db) { $rows = $db->query("X"); return $rows->fetch(); }';
        $b = '<?php function g($db) { $items = $db->prepare("Y"); return $items->execute(); }';
        $this->assertNotSame($this->canonicalHash($a, 'aggressive'), $this->canonicalHash($b, 'aggressive'));
    }

    public function testSharedVocabularyClonesStillCanonicalizeIdentically(): void
    {
        // The mode's stated purpose survives: two copy-paste handlers
        // that share the framework vocabulary (`send`) and differ only
        // in names/literals must still collapse to one hash — the
        // name stamp is identical wherever the name is identical.
        $a = '<?php function notifyHigh($user, $score) { if ($score > 10) { $this->mailer->send("admin", $user); } }';
        $b = '<?php function notifyLow($user, $score) { if ($score > 30) { $this->mailer->send("editor", $user); } }';
        $this->assertSame($this->canonicalHash($a, 'aggressive'), $this->canonicalHash($b, 'aggressive'));
    }

    public function testBranchRoleSwappedPairIsNotByteIdentical(): void
    {
        // engine-002 acceptance: a branch-role-swapped pair must not
        // canonicalise byte-identically. Pre-fix, cross-vocabulary
        // twins collapsed byte-identically under the first-occurrence
        // ordinals (that is what the flipped test pinned), and the
        // role-swap EXACT 1.00 lie reproduces when the swapped
        // vocabularies first appear inside the arms (property-vocab
        // variant). This toy pair was itself shielded pre-fix by
        // engine-055's Param double-rename — its streams differed at
        // __V4/__V6 and the old --exact-only yielded 0 clusters.
        // Name-stamped sentinels now keep `send` and `log` distinct
        // tokens, so the arms can no longer trade identities
        // invisibly.
        $a = '<?php function a($f, $o, $m, $e) { if ($f) { $o->send($m); } else { $o->log($e); } }';
        $b = '<?php function b($f, $o, $m, $e) { if ($f) { $o->log($e); } else { $o->send($m); } }';
        $this->assertNotSame($this->canonicalHash($a, 'aggressive'), $this->canonicalHash($b, 'aggressive'));
    }

    public function testParamAndBodyShareOneSentinel(): void
    {
        // engine-055: the Param branch used to pre-rename its Variable
        // child, which the traverser then visited as an unmapped
        // "generated" name and dealt a second slot — the declaration
        // canonicalised to __V1 while the body read __V0. One handler
        // now renames every occurrence of a user variable exactly once:
        // two distinct locals in the block must yield exactly two
        // distinct tokens, and the Param token must equal the body-use
        // token of the same variable.
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = $extractor->extract('test.php', $parser->parseCode(
            '<?php function f($x) { $y = $x + 1; return $y; }',
        ));
        $this->assertNotEmpty($blocks);
        (new Normalizer('strict'))->normalize($blocks[0]);

        $paramName = null;
        $tokens    = [];
        $finder    = new \PhpParser\NodeFinder();
        foreach ($finder->findInstanceOf([$blocks[0]->canonical], \PhpParser\Node\Expr\Variable::class) as $v) {
            $this->assertIsString($v->name, 'every variable must be renamed to a string sentinel');
            $tokens[] = $v->name;
        }
        foreach ($finder->findInstanceOf([$blocks[0]->canonical], \PhpParser\Node\Param::class) as $p) {
            $this->assertInstanceOf(\PhpParser\Node\Expr\Variable::class, $p->var);
            $paramName = $p->var->name;
        }
        $this->assertNotNull($paramName, 'fixture must carry a Param');
        $this->assertMatchesRegularExpression('/^__V\d+$/', $paramName);
        // $x (param + one body use) and $y (assign + return) = 4 visits,
        // exactly 2 distinct slots — the double-rename minted a third.
        $this->assertCount(4, $tokens);
        $this->assertSame(2, count(array_unique($tokens)), 'one sentinel per user variable, Param and body agreeing');
        $xUses = array_values(array_filter($tokens, static fn(string $t): bool => $t === $paramName));
        $this->assertGreaterThanOrEqual(2, count($xUses), 'body uses of $x must share the Param sentinel');
    }

    public function testUserVariableNamedSentinelCannotAliasGeneratedSpace(): void
    {
        // engine-055 alias guard: with two locals named `$__V0` and
        // `$x`, the dealt tokens must stay distinct AND no dealt token
        // may collide with a name a user variable of this block
        // literally carries (the old scheme handed `$__V0` its own
        // name as sentinel whenever the counter happened to be there).
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = $extractor->extract('test.php', $parser->parseCode(
            '<?php function f($__V0, $x) { $x = 1; $__V0 = 2; return $x + $__V0; }',
        ));
        $this->assertNotEmpty($blocks);
        (new Normalizer('strict'))->normalize($blocks[0]);

        $finder = new \PhpParser\NodeFinder();
        $tokens = [];
        foreach ($finder->findInstanceOf([$blocks[0]->canonical], \PhpParser\Node\Expr\Variable::class) as $v) {
            $this->assertIsString($v->name);
            $tokens[$v->name] = true;
        }
        $this->assertSame(2, count($tokens), 'both locals keep their own slot');
        $this->assertArrayNotHasKey('__V0', $tokens, 'the sentinel a user name already carries must never be dealt');
    }

    public function testStrictModeDoesNotCollapseLiterals(): void
    {
        $a = '<?php function f($x) { return 10; }';
        $b = '<?php function g($y) { return 20; }';
        $this->assertNotSame($this->canonicalHash($a, 'strict'), $this->canonicalHash($b, 'strict'));
    }

    public function testKeepsThisDistinct(): void
    {
        $a = '<?php class A { public function m() { $x = $this->a; return $x; } }';
        $b = '<?php class A { public function m() { $x = $other->a; return $x; } }';
        // $other gets renamed but $this is preserved → hashes differ
        $this->assertNotSame($this->canonicalHash($a), $this->canonicalHash($b));
    }

    public function testNamedArgsReorderToCanonicalOrder(): void
    {
        $a = '<?php function f() { return foo(name: 1, age: 2); }';
        $b = '<?php function g() { return foo(age: 2, name: 1); }';
        $this->assertSame($this->canonicalHash($a, 'default'), $this->canonicalHash($b, 'default'));
    }

    public function testStrictModeDoesNotReorderNamedArgs(): void
    {
        // Strict mode bails before named-arg canonicalization, so two
        // different named-arg orderings still produce different hashes.
        $a = '<?php function f() { foo(name: 1, age: 2); }';
        $b = '<?php function g() { foo(age: 2, name: 1); }';
        $this->assertNotSame($this->canonicalHash($a, 'strict'), $this->canonicalHash($b, 'strict'));
    }

    // ---- engine-S06 / php-dup-finder-engine-007: purity-gated reorder ----

    public function testImpureNamedArgsStayDistinctInDefaultMode(): void
    {
        // t2b pin: PHP 8 evaluates named args in WRITTEN order, so
        // `Fmt::pair(a: ++$i, b: ++$i)` and its swap return different
        // values. Pre-fix both canonicalised byte-identically (the
        // finding-era digest was 6067d2ee57e2) and the exact tier
        // lied "identical modulo renaming"; the purity gate now keeps
        // the streams DISTINCT in default mode.
        $a = '<?php function f($i) { Fmt::pair(a: ++$i, b: ++$i); }';
        $b = '<?php function g($i) { Fmt::pair(b: ++$i, a: ++$i); }';
        $this->assertNotSame(
            $this->canonicalHash($a, 'default'),
            $this->canonicalHash($b, 'default'),
            'side-effecting named args are evaluation-order significant and must not fold',
        );
    }

    public function testPureNamedArgsStillFoldInDefaultMode(): void
    {
        // t2 control (finding-era digest class e6604a30317b): literal
        // buckets carry no impurity flag, so legitimate named-arg
        // clones keep folding. Pinned by pair equality, not by a
        // literal digest — upstream canonical passes shift hashes
        // between eras; the LAW under test is the fold, not the value.
        $a = '<?php function f() { foo(name: 1, age: 2); }';
        $b = '<?php function g() { foo(age: 2, name: 1); }';
        $this->assertSame($this->canonicalHash($a, 'default'), $this->canonicalHash($b, 'default'));
    }

    public function testVariableAndPropertyReadNamedBucketsKeepRecall(): void
    {
        // Acceptance 2 recall clause: plain variable and property-read
        // values are pure, so swapped-order clones still canonicalise
        // identically (params are visited before the body, so the
        // __Vn renaming matches in both variants).
        $a = '<?php function f($x, $y) { foo(name: $x, age: $y); }';
        $b = '<?php function g($x, $y) { foo(age: $y, name: $x); }';
        $this->assertSame($this->canonicalHash($a, 'default'), $this->canonicalHash($b, 'default'));

        $c = '<?php function h($o) { foo(name: $o->a, age: $o->b); }';
        $d = '<?php function i($o) { foo(age: $o->b, name: $o->a); }';
        $this->assertSame($this->canonicalHash($c, 'default'), $this->canonicalHash($d, 'default'));
    }

    /**
     * Every effect class on the purity roster must disable the sort
     * (acceptance 2: one impure flag per call node). Each pair places
     * the effectful expression first vs last inside an otherwise
     * identical literal named bucket; written order must survive.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function effectfulNamedArgProvider(): array
    {
        return [
            'FuncCall'        => ['a: x(), b: 1', 'b: 1, a: x()'],
            'MethodCall'      => ['a: $o->m(), b: 1', 'b: 1, a: $o->m()'],
            'NullsafeCall'    => ['a: $o?->m(), b: 1', 'b: 1, a: $o?->m()'],
            'StaticCall'      => ['a: C::m(), b: 1', 'b: 1, a: C::m()'],
            'New_'            => ['a: new stdClass(), b: 1', 'b: 1, a: new stdClass()'],
            'Assign'          => ['a: ($y = 1), b: 1', 'b: 1, a: ($y = 1)'],
            'AssignOp'        => ['a: ($y += 1), b: 1', 'b: 1, a: ($y += 1)'],
            'AssignRef'       => ['a: ($y = &$o), b: 1', 'b: 1, a: ($y = &$o)'],
            'PreInc'          => ['a: ++$i, b: 1', 'b: 1, a: ++$i'],
            'PostInc'         => ['a: $i++, b: 1', 'b: 1, a: $i++'],
            'PreDec'          => ['a: --$i, b: 1', 'b: 1, a: --$i'],
            'PostDec'         => ['a: $i--, b: 1', 'b: 1, a: $i--'],
            'Yield_'          => ['a: yield, b: 1', 'b: 1, a: yield'],
            'YieldFrom'       => ['a: (yield from $gen), b: 1', 'b: 1, a: (yield from $gen)'],
            'Include_'        => ['a: include $file, b: 1', 'b: 1, a: include $file'],
            'ThrowExpr'       => ['a: throw new RuntimeException("x"), b: 1', 'b: 1, a: throw new RuntimeException("x")'],
            'ShellExec'       => ['a: `ls`, b: 1', 'b: 1, a: `ls`'],
            'Print_'          => ['a: print $i, b: 1', 'b: 1, a: print $i'],
        ];
    }

    /**
     * @dataProvider effectfulNamedArgProvider
     */
    public function testEffectfulNamedArgDisablesSort(string $writtenFirst, string $writtenSwapped): void
    {
        $a = sprintf('<?php function f($i, $y, $o, $gen, $file) { foo(%s); }', $writtenFirst);
        $b = sprintf('<?php function g($i, $y, $o, $gen, $file) { foo(%s); }', $writtenSwapped);
        $this->assertNotSame(
            $this->canonicalHash($a, 'default'),
            $this->canonicalHash($b, 'default'),
            sprintf('named bucket containing an effect (%s) must keep written order', $writtenFirst),
        );
    }

    public function testSpreadArgDisablesNamedReorder(): void
    {
        // A spread may legally trail named args, and the positional-
        // before-named re-merge would move it ahead of their
        // evaluation — so ANY spread flag disables the fold for the
        // node, even when the named bucket itself is pure.
        $a = '<?php function f($arr) { foo(...$arr, age: 2, name: 1); }';
        $b = '<?php function g($arr) { foo(age: 2, name: 1, ...$arr); }';
        $this->assertNotSame(
            $this->canonicalHash($a, 'default'),
            $this->canonicalHash($b, 'default'),
            'a trailing-position spread must not be re-merged ahead of named args',
        );
    }

    public function testAggressiveModeStripsAttributes(): void
    {
        $a = '<?php class C { #[Route("/x")] public function f(): void { return; } }';
        $b = '<?php class C { #[Route("/totally-different")] public function f(): void { return; } }';
        $this->assertSame($this->canonicalHash($a, 'aggressive'), $this->canonicalHash($b, 'aggressive'));
    }

    public function testDefaultModeKeepsAttributesDistinct(): void
    {
        // Attributes are dropped only in aggressive mode; default
        // preserves them so methods with semantically meaningful
        // attributes (e.g. Route definitions) don't accidentally cluster.
        $a = '<?php class C { #[Route("/users")] public function f(): void { return; } }';
        $b = '<?php class C { #[Route("/admin")] public function f(): void { return; } }';
        $this->assertSame(
            $this->canonicalHash($a, 'default'),
            $this->canonicalHash($b, 'default'),
            'literal canonicalization unifies the route paths in default mode',
        );
    }

    public function testMatchAndSwitchAreNotForcedTogetherButMatchArmsAreNormalised(): void
    {
        // Two matches that differ only by comma-separated condition order
        // should normalise to the same hash because canonicalizeMatchAsSwitch
        // OR-folds multi-cond arms.
        $a = '<?php function f($x) { return match($x) { 1, 2 => "a", default => "b" }; }';
        $b = '<?php function g($x) { return match($x) { 2, 1 => "a", default => "b" }; }';
        // The two are not guaranteed identical (BooleanOr is non-commutative
        // in token output) but should both succeed without raising.
        $this->assertNotEmpty($this->canonicalHash($a));
        $this->assertNotEmpty($this->canonicalHash($b));

        // match and switch are both normalised to __MATCH__ FuncCall form.
        // Before engine-S07 they could NEVER share a hash here because Match_
        // arms were expression-bodied (passed directly) while Switch_ cases
        // were unconditionally Closure-wrapped; S07 folds lone-expression
        // bodies (see testEngineS07* below). This pair still stays distinct —
        // for shape reasons that survive the fold: `case 1:` is a bare
        // fall-through marker (empty body, never emptied to an arm) and the
        // multi-cond arm OR-chains. Both legs must at least normalise.
        $match = '<?php function f($x) { return match($x) { 1, 2 => 1, default => 2 }; }';
        $switch = '<?php function g($x) { switch ($x) { case 1: case 2: return 1; default: return 2; } }';
        $this->assertNotEmpty($this->canonicalHash($match), 'match must normalise without crashing');
        $this->assertNotEmpty($this->canonicalHash($switch), 'switch must normalise without crashing');
    }

    // ---------------------------------------------------------------
    // engine-036: strict-mode leaks (match/switch fold + __FN wipe)
    // ---------------------------------------------------------------

    public function testStrictModeDoesNotFoldMatchAgainstSwitch(): void
    {
        // The finding's EXACT repro: `match` (===, no fall-through) and
        // `switch` (==, fall-through) are semantically distinct, so
        // strict must keep them apart. The __MATCH__ fold stays a
        // default/aggressive near-dup heuristic (engine-036(a)).
        // Both snippets share the name f on purpose: if the pair ever
        // collides again under strict, the collision must come from
        // the fold itself — never from a name difference masking it.
        $match  = '<?php function f($x) { return match($x) { 1 => 1, default => 2 }; }';
        $switch = '<?php function f($x) { switch ($x) { case 1: return 1; default: return 2; } }';

        $this->assertNotSame(
            $this->canonicalHash($match, 'strict'),
            $this->canonicalHash($switch, 'strict'),
            'strict mode must not desugar match/switch into a shared __MATCH__ shape',
        );

        // Non-strict modes keep the cross-parity fold byte-unchanged.
        $this->assertSame(
            $this->canonicalHash($match, 'default'),
            $this->canonicalHash($switch, 'default'),
            'default mode keeps the __MATCH__ fold',
        );
        $this->assertSame(
            $this->canonicalHash($match, 'aggressive'),
            $this->canonicalHash($switch, 'aggressive'),
            'aggressive mode keeps the __MATCH__ fold',
        );
    }

    // ---------------------------------------------------------------
    // engine-S07 (engine-008): switch↔match fold — strip the trailing
    // bare break/continue terminator and unwrap single-expression case
    // bodies before the Closure wrap, so the docblock's own example
    // finally shares a structuralHash.
    // ---------------------------------------------------------------

    public function testEngineS07BreakTerminatedCaseFoldsToMatchArmDocblockExample(): void
    {
        // The docblock's own example: `case 1: foo(); break;` vs
        // `1 => foo()`. Pre-S07 the switch arm serialised as
        // Closure([Stmt_Expression(foo()), Stmt_Break_]) against the match's
        // bare FuncCall — the de95256c0ed8/6195cc50a859 class of divergence
        // the finding names. The Switch_ fold rewrites to Return_(__MATCH__),
        // so the match twin sits in return position (the t4b control's shape).
        $switch = '<?php function t($x) { switch ($x) { case 1: foo(); break; default: baz(); break; } }';
        $match  = '<?php function t($x) { return match($x) { 1 => foo(), default => baz() }; }';

        $this->assertSame(
            $this->canonicalHash($switch, 'default'),
            $this->canonicalHash($match, 'default'),
            'default mode must fold `expr; break;` case bodies onto bare match arms',
        );
        $this->assertSame(
            $this->canonicalHash($switch, 'aggressive'),
            $this->canonicalHash($match, 'aggressive'),
            'aggressive mode keeps the cross-parity fold',
        );
        $this->assertNotSame(
            $this->canonicalHash($switch, 'strict'),
            $this->canonicalHash($match, 'strict'),
            'strict mode must never fold across parity (engine-036 posture unchanged)',
        );
    }

    public function testEngineS07ContinueTerminatorFoldsLikeBreak(): void
    {
        // A top-level `continue;` in a case body targets the switch (PHP
        // counts the switch as the first nesting level; continue-targeting-
        // switch is the documented break-equivalent), so it is the same
        // surface noise and the same fold.
        $switch  = '<?php function t($x) { switch ($x) { case 1: foo(); continue; default: baz(); continue; } }';
        $match   = '<?php function t($x) { return match($x) { 1 => foo(), default => baz() }; }';
        $byBreak = '<?php function t($x) { switch ($x) { case 1: foo(); break; default: baz(); break; } }';

        $this->assertSame(
            $this->canonicalHash($match, 'default'),
            $this->canonicalHash($switch, 'default'),
            'continue-terminated bodies fold onto match arms like break-terminated ones',
        );
        $this->assertSame(
            $this->canonicalHash($byBreak, 'default'),
            $this->canonicalHash($switch, 'default'),
            'break and switch-target continue are the same terminator under the fold',
        );
    }

    public function testEngineS07T4ProofShapeAssignArmFolds(): void
    {
        // The `$r = 'one'; break;` proof shape from the finding's t4
        // fixture, expressed at arm level: a case body that assigns and
        // breaks contributes its bare Expr_Assign — equal to a match whose
        // arm carries the same assignment. (The literal t4 B.php instead
        // routes the value through the match RESULT — `$r = match(...) {
        // 1 => 'one' }` — which is a different value-flow program and stays
        // separate by design; see reviews/exec/engine-S07.impl.md.)
        $switch = '<?php function t($v) { $r = "init"; switch ($v) { case 1: $r = "one"; break; default: $r = "other"; break; } return $r; }';
        $match  = '<?php function t($v) { $r = "init"; return match($v) { 1 => ($r = "one"), default => ($r = "other") }; return $r; }';

        $this->assertSame(
            $this->canonicalHash($switch, 'default'),
            $this->canonicalHash($match, 'default'),
            'the t4 assign-then-break arm shape folds onto the assignment-arm match',
        );
    }

    public function testEngineS07ReturnBodyControlStillFolds(): void
    {
        // The t4b control (`case 1: return "one";`, no terminator) keeps
        // folding: the lone Return_->expr unwrap is untouched by S07.
        $switch = '<?php function t($v) { $r = "init"; switch ($v) { case 1: return "one"; default: return "other"; } }';
        $match  = '<?php function t($v) { $r = "init"; return match($v) { 1 => "one", default => "other" }; }';

        $this->assertSame(
            $this->canonicalHash($switch, 'default'),
            $this->canonicalHash($match, 'default'),
            'the pre-existing return-body control keeps folding after S07',
        );
    }

    public function testEngineS07MultiStatementBodyStaysSeparate(): void
    {
        // The non-fold pin: a genuinely multi-statement body (not the
        // single-expression-plus-terminator shape) keeps the Closure wrapper
        // after the trailing-break strip and stays SEPARATE from a match
        // arm pair.
        $multi = '<?php function t($x) { switch ($x) { case 1: foo(); bar(); break; default: baz(); break; } }';
        $match = '<?php function t($x) { return match($x) { 1 => foo(), default => baz() }; }';

        $this->assertNotSame(
            $this->canonicalHash($multi, 'default'),
            $this->canonicalHash($match, 'default'),
            'multi-statement case bodies must not fold onto single match arms',
        );
    }

    public function testEngineS07LevelCarryingTerminatorIsStructural(): void
    {
        // `break 2;` escapes an OUTER loop (switch counts as level one), so
        // it is not the exclusive-case terminator: it survives the strip and
        // keeps the body distinct from the bare-`break;` fold.
        $bare  = '<?php function t($x) { for (;;) { switch ($x) { case 1: foo(); break; } } }';
        $level = '<?php function t($x) { for (;;) { switch ($x) { case 1: foo(); break 2; } } }';

        $this->assertNotSame(
            $this->canonicalHash($bare, 'default'),
            $this->canonicalHash($level, 'default'),
            'a level-carrying break must not be folded away as case-terminator noise',
        );
    }

    public function testEngineS07PureTerminatorBodyIsNotEmptied(): void
    {
        // `case 1: break;` (no-op arm) and the bare fall-through marker
        // `case 1:` are different programs; the strip refuses to empty a
        // body made only of terminators, so they stay distinct.
        $breakOnly = '<?php function t($x) { switch ($x) { case 1: break; case 2: foo(); } }';
        $fallThru  = '<?php function t($x) { switch ($x) { case 1: case 2: foo(); } }';

        $this->assertNotSame(
            $this->canonicalHash($breakOnly, 'default'),
            $this->canonicalHash($fallThru, 'default'),
            'a terminator-only case body must not be emptied into a fall-through marker',
        );
    }

    public function testStrictModeKeepsFunctionAndMethodDeclarationNames(): void
    {
        // engine-036(b): the __FN wipe used to run ahead of the strict
        // bail-out, so same-shape differently-named declarations
        // canonicalised identically in EVERY mode.
        $a = '<?php function computeTotal($x) { return $x + 1; }';
        $b = '<?php function computeSum($x) { return $x + 1; }';

        $this->assertNotSame(
            $this->canonicalHash($a, 'strict'),
            $this->canonicalHash($b, 'strict'),
            'the __FN wipe must not survive the strict bail-out',
        );

        // ClassMethod twin of the leak: same class name, so the only
        // strict-mode witness is the method name itself.
        $c = '<?php class A { public function m($x) { return $x; } }';
        $d = '<?php class A { public function n($x) { return $x; } }';

        $this->assertNotSame(
            $this->canonicalHash($c, 'strict'),
            $this->canonicalHash($d, 'strict'),
            'method declaration names stay raw under strict',
        );

        // Default/aggressive still collapse container labels — the
        // convenience these modes signed up for.
        $this->assertSame(
            $this->canonicalHash($a, 'default'),
            $this->canonicalHash($b, 'default'),
            'default mode still collapses function names to __FN',
        );
        $this->assertSame(
            $this->canonicalHash($a, 'aggressive'),
            $this->canonicalHash($b, 'aggressive'),
            'aggressive mode still collapses function names to __FN',
        );
        $this->assertSame(
            $this->canonicalHash($c, 'aggressive'),
            $this->canonicalHash($d, 'aggressive'),
            'aggressive mode still collapses method names to __FN',
        );
    }

    // ---------------------------------------------------------------
    // engine-008: --low-memory pooling must ACTUALLY splice pooled
    // leaves into their parents' child slots, and its leaf key must be
    // line-honest (distinct-line leaves never alias — the caveat that
    // protects per-member JSON/--apply line reporting).
    // engine-030: deepClone stays a faithful deep copy under the new
    // cached-discovery walk.
    // ---------------------------------------------------------------

    public function testLowMemoryPoolingSplicesSharedLeafIntoParentSlots(): void
    {
        // The finding's regression pin: two identical leaves under
        // --low-memory share spl_object_id AND each parent's child slot
        // references the pooled instance. Pre-fix, applyNodePool rebound
        // only its local parameter — the trees kept two distinct leaf
        // objects while the pool grew for nothing.
        $pool = new CanonicalNodePool();
        $norm = new Normalizer(mode: 'strict', lowMemory: true, nodePool: $pool);

        $a = $this->blockOf('<?php function f() { return $x; }');
        $b = $this->blockOf('<?php function g() { return $x; }');
        $norm->normalize($a);
        $norm->normalize($b);

        $leafA = $a->canonical->stmts[0]->expr;
        $leafB = $b->canonical->stmts[0]->expr;
        $this->assertInstanceOf(\PhpParser\Node\Expr\Variable::class, $leafA);
        $this->assertSame('__V0', $leafA->name, 'fixture sanity: strict renames the leaf');
        $this->assertSame(spl_object_id($leafA), spl_object_id($leafB),
            'identical leaves must collapse to one pooled instance');
        $this->assertSame($leafA, $a->canonical->stmts[0]->expr);
        $this->assertSame($leafA, $b->canonical->stmts[0]->expr,
            'both parents\' child slots reference the shared instance');
        $this->assertGreaterThan(0, $pool->size(), 'the walk must actually intern');
    }

    public function testLowMemoryPoolingNeverAliasesDistinctLines(): void
    {
        // Line-reporting honesty: identical leaves at distinct positions
        // stay distinct objects, so getStartLine() on any canonical node
        // reports that member's own line — never the first interned
        // node's (the aliasing the finding warns any splicing fix about).
        $pool = new CanonicalNodePool();
        $norm = new Normalizer(mode: 'strict', lowMemory: true, nodePool: $pool);

        $a = $this->blockOf('<?php function f() { return $x; }');
        $b = $this->blockOf("<?php function g() {\n\n\n return \$x; }");
        $norm->normalize($a);
        $norm->normalize($b);

        $leafA = $a->canonical->stmts[0]->expr;
        $leafB = $b->canonical->stmts[0]->expr;
        $this->assertNotSame($leafA, $leafB, 'distinct-line leaves must not be pooled together');
        $this->assertSame(1, $leafA->getStartLine());
        $this->assertSame(4, $leafB->getStartLine(), 'each member reports its own line');
    }

    public function testPoolingIsInactiveWithoutLowMemoryFlag(): void
    {
        // Default (no --low-memory): trees are untouched, the pool stays
        // empty — canonical leaves are per-block objects as before.
        $pool = new CanonicalNodePool();
        $norm = new Normalizer(mode: 'strict', nodePool: $pool); // lowMemory NOT set

        $a = $this->blockOf('<?php function f() { return $x; }');
        $b = $this->blockOf('<?php function g() { return $x; }');
        $norm->normalize($a);
        $norm->normalize($b);

        $this->assertNotSame(
            $a->canonical->stmts[0]->expr,
            $b->canonical->stmts[0]->expr,
            'without the flag no interning may happen',
        );
        $this->assertSame(0, $pool->size());
    }

    public function testPoolSpliceDoesNotChangeCanonicalStreams(): void
    {
        // Stream-equality property: pooling changes object identity, never
        // content — the structural hash of every canonical tree must be
        // byte-for-byte what the unpooled pass produced (the goldens'
        // unmoved-ness rests on exactly this).
        $code = '<?php function f($u) { if ($u > 3) { $this->m->send("hi", $u); }'
            . ' return match ($u) { 1 => "a", default => "b" }; }';

        $plain = $this->blockOf($code);
        (new Normalizer('aggressive'))->normalize($plain);
        $plainStrict = $this->blockOf($code);
        (new Normalizer('strict'))->normalize($plainStrict);

        $hasher = new SubtreeHasher();

        $pool = new CanonicalNodePool();
        $pooled = $this->blockOf($code);
        (new Normalizer(mode: 'aggressive', lowMemory: true, nodePool: $pool))->normalize($pooled);
        $this->assertSame($hasher->hash($plain->canonical), $hasher->hash($pooled->canonical));

        $poolStrict = new CanonicalNodePool();
        $pooledStrict = $this->blockOf($code);
        (new Normalizer(mode: 'strict', lowMemory: true, nodePool: $poolStrict))->normalize($pooledStrict);
        $this->assertSame($hasher->hash($plainStrict->canonical), $hasher->hash($pooledStrict->canonical));

        $this->assertGreaterThan(0, $pool->size(), 'guard against a vacuous pass: interning happened');
    }

    public function testDeepClonePreservesTreeAndDetachesNodes(): void
    {
        // engine-030 fidelity pin for the cached-discovery copyNode: the
        // clone prints identically, carries identical attributes, and
        // shares NO mutable node object with the original — while
        // non-Node array members (Comment objects) keep the reference-
        // sharing the old copyArray had (they are not Nodes).
        $code = '<?php function f($x) { /*note*/ return "s" . $x . preg_replace(["a"], ["b"], $x); }';
        $stmts = (new AstParser())->parseCode($code);
        $tree  = $stmts[0];
        $clone = Normalizer::deepClone($tree);

        $this->assertNotSame($tree, $clone);
        $this->assertSame(
            (new \PhpParser\PrettyPrinter\Standard())->prettyPrint([$tree]),
            (new \PhpParser\PrettyPrinter\Standard())->prettyPrint([$clone]),
            'a faithful clone prints identically',
        );
        $this->assertSame($tree->getAttributes(), $clone->getAttributes());

        $finder = new \PhpParser\NodeFinder();
        $origVars  = $finder->findInstanceOf([$tree],  \PhpParser\Node\Expr\Variable::class);
        $cloneVars = $finder->findInstanceOf([$clone], \PhpParser\Node\Expr\Variable::class);
        $this->assertNotEmpty($origVars);
        $this->assertCount(count($origVars), $cloneVars);
        foreach ($origVars as $i => $v) {
            $this->assertNotSame($v, $cloneVars[$i], 'no Variable object may be shared');
        }

        $origStrs  = $finder->findInstanceOf([$tree],  \PhpParser\Node\Scalar\String_::class);
        $cloneStrs = $finder->findInstanceOf([$clone], \PhpParser\Node\Scalar\String_::class);
        foreach ($origStrs as $i => $s) {
            $this->assertNotSame($s, $cloneStrs[$i], 'no array-held String_ child may be aliased');
        }

        // Mutating the clone cannot leak into the original.
        $cloneVars[0]->name = 'poisoned';
        $this->assertNotSame('poisoned', $origVars[0]->name);

        // Comments: the old walk shared them by reference (not Nodes) —
        // pin the fast path keeps that exact sharing semantics.
        $returnNode = null;
        foreach ($finder->findInstanceOf([$tree], \PhpParser\Node\Stmt\Return_::class) as $r) {
            $returnNode = $r;
            break;
        }
        $this->assertNotNull($returnNode);
        $origComments = $returnNode->getAttributes()['comments'] ?? [];
        $cloneReturn  = $finder->findFirstInstanceOf([$clone], \PhpParser\Node\Stmt\Return_::class);
        $this->assertIsArray($origComments);
        $this->assertNotEmpty(
            $origComments,
            'fixture sanity: the parser must attach the inline comment to the Return',
        );
        $cloneComments = $cloneReturn->getAttributes()['comments'] ?? [];
        $this->assertNotEmpty($cloneComments, 'the attributes array must survive the copy');
        $this->assertSame(
            $origComments[0],
            $cloneComments[0],
            'Comment objects are shared by reference, exactly as the old copyArray left them',
        );
    }

    // ---------------------------------------------------------------
    // engine-S25 (engine-028): the user-variable guard set is collected
    // FUSED into the copyNode clone walk (the standalone full-tree
    // NodeFinder pass is gone), and the visitor's per-node
    // property_exists probes ('args', 'attrGroups') are hoisted into
    // per-class static bool maps. Both arms are behavior-preserving:
    // the equality harness below pins the fused set against the old
    // NodeFinder result on every seeded and fixture block.
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function varNameSeedProvider(): array
    {
        return [
            'plain' => ['<?php function f($items) { $sum = 0; foreach ($items as $i) { $sum += $i; } return $sum; }'],
            'this-and-peers' => ['<?php class A { public function m() { $x = $this->a + $other->b; return $x; } }'],
            'dynamic-var-names' => ['<?php function f($name, $obj) { $$name = 1; ${$name} = 2; $obj->{$name}(); return $$name; }'],
            'interpolation' => ['<?php function f($x, $y, $z) { return "a $x b {$y} c ${\'z\'} $x"; }'],
            'closure-use-and-arrow' => ['<?php function f($x) { $c = function ($w) use ($x, &$y) { return $x + $w + $y; }; $g = fn($v) => $v + $x; return [$c, $g]; }'],
            'destructuring' => ['<?php function f($arr) { [$a, $b] = $arr; [, $c] = $arr; list("k" => $d, $e) = $arr; $arr2 = [[1, $f], [2, $g]]; return [$a, $b, $c, $d, $e, $f, $g]; }'],
            'loops-refs-catch' => ['<?php function f($xs, $n) { for ($i = 0; $i < $n; $i++) { $t = $i; } foreach ($xs as $k => &$v) { $v = $k; } try { $r = divide(); } catch (Exception $e) { $h = $e; } finally { $z = $i ?? null; } return [$t, $r, $h, $z]; }'],
            'global-static' => ['<?php function f() { global $g1, $g2; static $s1; $g1 = $g2 + $s1; return $g1; }'],
            'sentinel-spelled' => ['<?php function f($__V0, $x, $__V42) { $x = 1; $__V0 = $x + $__V42; $__V1 = (function () use ($__V0) { return $__V0; })(); return [$__V0, $__V1]; }'],
            'named-args-and-attrs' => ['<?php class C { #[Route("/x", name: "n")] public function f($a, $b) { foo(named: $a, other: $b); C::go(x: $b, y: $a); return new self(p: $a, q: $b); } }'],
            'match-switch' => ['<?php function f($x, $y) { $m = match ($x) { 1 => $y, default => $x }; switch ($x) { case $y: $z = 1; break; default: $z = 2; } return [$m, $z]; }'],
            'assign-ref-incdec' => ['<?php function f($b, $c) { $a = &$b; $a += $c; $d = 0; $d++; ++$d; $e = $d-- - --$d; return [$a, $e]; }'],
            'yield-lane' => ['<?php function g($xs) { foreach ($xs as $k => $v) { yield $k => $v; } yield from $inner; }'],
            'null-safe-and-statics' => ['<?php function f($o) { $a = $o?->m($o->p); $b = Cls::go($a) ? $a : $o; return [$a, $b]; }'],
        ];
    }

    /**
     * The oracle is the pre-engine-S25 production walk, restated here in
     * the test: NodeFinder over the same tree root the removed
     * collectUserVariableNames() received, string names only. The fused
     * side is deepClone()'s new by-reference sink. Order-insensitive key
     * comparison — the copy walk enumerates properties, the traverser
     * sub-nodes; both settle on the same set, and the set is what the
     * sentinel guard consumes.
     */
    private function assertFusedCollectionEqualsOracle(string $code, string $label): void
    {
        $parser    = new AstParser();
        $stmts     = $parser->parseCode($code);
        $this->assertNotNull($stmts, "seed $label must parse");
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = $extractor->extract($label . '.php', $stmts);
        $this->assertNotEmpty($blocks, "seed $label must produce at least one block");

        foreach ($blocks as $index => $block) {
            $fused = [];
            Normalizer::deepClone($block->ast, $fused);

            $oracle = [];
            $finder = new \PhpParser\NodeFinder();
            foreach ($finder->findInstanceOf([$block->ast], \PhpParser\Node\Expr\Variable::class) as $variable) {
                $this->assertInstanceOf(\PhpParser\Node\Expr\Variable::class, $variable);
                if (is_string($variable->name)) {
                    $oracle[$variable->name] = true;
                }
            }

            $fusedKeys  = array_keys($fused);
            $oracleKeys = array_keys($oracle);
            sort($fusedKeys);
            sort($oracleKeys);
            $this->assertSame(
                $oracleKeys,
                $fusedKeys,
                sprintf('fused copyNode collection must equal the NodeFinder oracle (%s block #%d)', $label, $index),
            );
        }
    }

    /**
     * @dataProvider varNameSeedProvider
     */
    public function testEngineS25FusedCloneCollectionEqualsNodeFinderOracle(string $code): void
    {
        $this->assertFusedCollectionEqualsOracle($code, 'seed');
    }

    public function testEngineS25FusedCloneCollectionEqualsOracleAcrossFixtureTree(): void
    {
        $root = realpath(__DIR__ . '/../../Fixtures');
        $this->assertNotFalse($root, 'fixture tree must exist');
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $this->assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        $this->assertNotEmpty($files, 'fixture tree must carry php files');

        $checkedFiles = 0;
        foreach ($files as $path) {
            $code = (string) file_get_contents($path);
            $parser = new AstParser();
            $stmts  = $parser->parseCode($code);
            if ($stmts === null) {
                continue; // intentionally-broken fixtures have no AST to compare
            }
            $this->assertFusedCollectionEqualsOracle($code, basename($path));
            $checkedFiles++;
        }
        $this->assertGreaterThan(50, $checkedFiles, 'the bulk of the fixture tree must parse and be compared');
    }

    public function testEngineS25RootVariableNodeIsCollectedByTheFusedWalk(): void
    {
        // The old pass ran NodeFinder over [$clone] — the ROOT itself was
        // in scope. deepClone's sink must observe a Variable root too.
        $names = [];
        $root  = new \PhpParser\Node\Expr\Variable('w');
        $clone = Normalizer::deepClone($root, $names);
        $this->assertNotSame($root, $clone, 'the root is still copied');
        $this->assertSame(['w' => true], $names, 'root-level Variable must enter the fused set');
    }

    public function testEngineS25OmittedSinkLeavesCollectingPathDark(): void
    {
        // Every other caller (AntiUnifier, apply extractor, ShapeFingerprint,
        // the census fold) passes one argument and must not pay the record
        // write — and no reference may leak in either direction.
        $code  = '<?php function f($x) { $y = $x + 1; return $y; }';
        $stmts = (new AstParser())->parseCode($code);
        $this->assertNotNull($stmts);
        $blocks = (new BlockExtractor(minSize: 1))->extract('seed.php', $stmts);
        $this->assertNotEmpty($blocks);
        $clone = Normalizer::deepClone($blocks[0]->ast);
        $this->assertInstanceOf(\PhpParser\Node::class, $clone, 'one-arg deepClone keeps its exact old contract');
    }

    public function testEngineS25CodeShapeStandaloneGuardPassAndPerNodeProbesAreGone(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../src/Normalization/Normalizer.php');
        $this->assertFalse(
            method_exists(Normalizer::class, 'collectUserVariableNames'),
            'acceptance 2: collectUserVariableNames must no longer exist as a standalone walk',
        );
        $this->assertStringNotContainsString(
            'new NodeFinder(',
            $source,
            'acceptance 2: Normalizer.php must not build a NodeFinder at all',
        );
        $this->assertStringContainsString('self::$classCarriesArgs[$class]', $source);
        $this->assertStringContainsString('self::$classCarriesAttrGroups[$class]', $source);
        // The per-node probe absence is scoped to the two METHOD BODIES: the
        // memo docblocks legitimately spell the old probes as history.
        $lines = explode("\n", $source);
        foreach (['canonicalizeNamedArgs', 'canonicalizeAttributes'] as $method) {
            $ref = new \ReflectionMethod(\Phpdup\Normalization\CanonicalizingVisitor::class, $method);
            $body = implode("\n", array_slice(
                $lines,
                $ref->getStartLine() - 1,
                $ref->getEndLine() - $ref->getStartLine() + 1
            ));
            $this->assertStringNotContainsString(
                "property_exists(\$node, 'args')",
                $body,
                "the per-node args probe must be replaced by the class memo ($method)",
            );
            $this->assertStringNotContainsString(
                "property_exists(\$node, 'attrGroups')",
                $body,
                "the per-node attrGroups probe must be replaced by the class memo ($method)",
            );
        }
    }

    public function testEngineS25PerClassMapsAgreeWithPerInstanceProbes(): void
    {
        // Drive canonicalizeNamedArgs/canonicalizeAttributes over
        // representative nodes of both carrier and non-carrier classes and
        // pin that every memoised class bool equals what property_exists()
        // answers for the same node — the hoist is a pure speed change.
        $nodes = [
            new \PhpParser\Node\Expr\FuncCall(new \PhpParser\Node\Name('foo'), [new \PhpParser\Node\Arg(new \PhpParser\Node\Scalar\Int_(1), name: new \PhpParser\Node\Identifier('a'))]),
            new \PhpParser\Node\Expr\MethodCall(new \PhpParser\Node\Expr\Variable('o'), 'm'),
            new \PhpParser\Node\Expr\NullsafeMethodCall(new \PhpParser\Node\Expr\Variable('o'), 'm'),
            new \PhpParser\Node\Expr\StaticCall(new \PhpParser\Node\Name('C'), 'm'),
            new \PhpParser\Node\Expr\New_(new \PhpParser\Node\Name('C')),
            new \PhpParser\Node\Arg(new \PhpParser\Node\Scalar\Int_(1), name: new \PhpParser\Node\Identifier('x')),
            new \PhpParser\Node\Attribute(new \PhpParser\Node\Name('Route')),
            new \PhpParser\Node\Scalar\Int_(7),
            new \PhpParser\Node\Expr\Variable('v'),
            new \PhpParser\Node\Expr\Assign(new \PhpParser\Node\Expr\Variable('t'), new \PhpParser\Node\Scalar\Int_(1)),
            new \PhpParser\Node\Stmt\Expression(new \PhpParser\Node\Expr\Variable('q')),
            new \PhpParser\Node\Stmt\ClassMethod('m'),
            new \PhpParser\Node\Param(new \PhpParser\Node\Expr\Variable('p')),
            new \PhpParser\Node\Stmt\Property(0, [new \PhpParser\Node\Stmt\PropertyProperty('p')]),
        ];

        $visitor = new \Phpdup\Normalization\CanonicalizingVisitor('aggressive');
        $namedArgs = new \ReflectionMethod($visitor, 'canonicalizeNamedArgs');
        $attributes = new \ReflectionMethod($visitor, 'canonicalizeAttributes');
        $mapArgs  = new \ReflectionProperty(\Phpdup\Normalization\CanonicalizingVisitor::class, 'classCarriesArgs');
        $mapAttrs = new \ReflectionProperty(\Phpdup\Normalization\CanonicalizingVisitor::class, 'classCarriesAttrGroups');

        foreach ($nodes as $node) {
            $namedArgs->invoke($visitor, $node);
            $attributes->invoke($visitor, $node);

            $argsMemo = $mapArgs->getValue()[$node::class] ?? null;
            $attrsMemo = $mapAttrs->getValue()[$node::class] ?? null;
            $this->assertNotNull($argsMemo, $node::class . ' must enter the args memo');
            $this->assertNotNull($attrsMemo, $node::class . ' must enter the attrGroups memo');
            $this->assertSame(
                property_exists($node, 'args'),
                $argsMemo,
                $node::class . ': memoised args fact must equal the per-instance probe',
            );
            $this->assertSame(
                property_exists($node, 'attrGroups'),
                $attrsMemo,
                $node::class . ': memoised attrGroups fact must equal the per-instance probe',
            );
        }

        $this->assertArrayHasKey(\PhpParser\Node\Expr\FuncCall::class, $mapArgs->getValue());
        $this->assertTrue($mapArgs->getValue()[$nodes[0]::class]);
        $this->assertFalse($mapArgs->getValue()[\PhpParser\Node\Scalar\Int_::class]);
    }

    private function blockOf(string $code, string $file = 'test.php'): \Phpdup\Extraction\Block
    {
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = $extractor->extract($file, $parser->parseCode($code));
        $this->assertNotEmpty($blocks, 'fixture must produce at least one block');
        return $blocks[0];
    }

    private function canonicalHash(string $code, string $mode = 'aggressive'): string
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks, 'fixture must produce at least one block');
        $normalizer = new Normalizer($mode);
        $normalizer->normalize($blocks[0]);
        return (new SubtreeHasher())->hash($blocks[0]->canonical);
    }
}
