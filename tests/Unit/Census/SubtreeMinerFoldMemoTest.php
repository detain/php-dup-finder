<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PHPUnit\Framework\TestCase;
use Phpdup\Census\SubtreeFold;
use Phpdup\Census\SubtreeMiner;
use Phpdup\Util\AstSerializer;

/**
 * roster-S19 (fixes roster-046): the per-file fold memo, the walk-table
 * reuse and the sizes-column metric identity in SubtreeMiner.
 *
 * Gauge idiom copied from the roster-S13/S14 memos (CensusIngestMemoTest /
 * LiteralCensusFamiliesMemoTest): a per-instance construction seam
 * (foldHashCalls), no trait, no static.
 *
 * Pins:
 *  - memo-hit: N identical statements pay EXACTLY the fold count of one
 *    statement (per distinct raw-token shape, one real hashPair);
 *  - stale-arm: a changed literal or variable name inside ONE file is a
 *    NEW raw shape and re-folds (the memo never guesses across byte
 *    differences) — while shapes whose EXACT keys later merge (only the
 *    variable name differs) still keep their own fold calls AND the
 *    sites bucket merges them by key (the memo conflates byte-identical
 *    serials only);
 *  - cross-file NO-LEAK + per-instance honesty: the memo is created
 *    fresh per mineFile() call, so a second instance (or a second file
 *    on the same instance) repays its own folds and returns the
 *    identical payload — no process-wide static anywhere;
 *  - emission order: same input twice, with or without prior mining
 *    history, returns byte-identical JSON (rows sorted by the existing
 *    usort normalisation — the memo is order-independent because it is
 *    content-keyed);
 *  - nodes column == AstSerializer::nodeCount() on the planted nodes
 *    (metric identity between the reused sizes entry and the
 *    independent primitive, confirmed not assumed);
 *  - no-cheap-path: roster-S03/S05 postures survive replay — `X::class`
 *    keys ride the memo EXACTLY as hashPair answered them (abstract
 *    column equals SubtreeFold::hashAbstract), and repeated class-shape
 *    statements fold once per distinct shape like every other subtree.
 *
 * Sizes arithmetic used below (from the SubtreeMinerTest fixture shape
 * and parser behaviour): for `$v = 1 + (1 + (-1));` the candidates in
 * the 6..40 window are Expression(9 nodes), Assign(8), outer Plus(6) —
 * three distinct raw shapes. For `foo(Foo::class);` they are
 * Expression(7) and FuncCall(6); the ClassConstFetch subtree (3) sits
 * below the window floor.
 */
final class SubtreeMinerFoldMemoTest extends TestCase
{
    /** @return list<array{stmts: list<Node>}> */
    private static function parsed(string $code): array
    {
        $parser = (new \PhpParser\ParserFactory())->createForHostVersion();
        $ast    = $parser->parse("<?php\n" . $code);
        self::assertIsArray($ast);
        return [['stmts' => array_values($ast)]];
    }

    /** exact-key => [abstract, nodes, rootType, count] map of a payload. */
    private static function siteMap(array $payload): array
    {
        $map = [];
        foreach ($payload['sites'] as $row) {
            $map[$row[0]] = [$row[1], $row[2], $row[3], $row[4]];
        }
        return $map;
    }

    public function testIdenticalStatementsFoldEachDistinctShapeOnce(): void
    {
        $stmt    = '$o = 1 + (1 + (-1));';
        // Two identical statements (a single-statement list would trip
        // the whole-block rule and hide the statement shape).
        $single  = new SubtreeMiner();
        $single->mineFile(self::parsed(str_repeat($stmt . "\n", 2)));
        $shapes  = $single->foldHashCalls();
        self::assertSame(3, $shapes, 'pre-state: the statement has exactly the three window shapes (9/8/6)');

        $miner   = new SubtreeMiner();
        $payload = $miner->mineFile(self::parsed(str_repeat($stmt . "\n", 7)));
        self::assertSame(3, $miner->foldHashCalls(), 'seven identical statements still fold three distinct shapes');

        self::assertCount(3, $payload['sites']);
        foreach ($payload['sites'] as $row) {
            self::assertSame(7, $row[4], 'per-occurrence count legs ride on despite memo hits');
            self::assertCount(SubtreeMiner::DEFAULT_ROW_CAP, $row[5], 'the sealing cap is untouched by the memo');
        }
    }

    public function testStaleArmRawDivergenceRefoldsWhileSitesMergeByKey(): void
    {
        // $a and $b differ ONLY in the variable name: raw tokens differ
        // (so both statements pay their own statement/assign folds) but
        // the exact keys merge (the fold renumbers both to __V0). $c
        // changes a literal: its whole spine is a new raw shape. $d is a
        // verbatim repeat of $c and rides the memo to zero extra folds.
        $miner = new SubtreeMiner();
        $miner->mineFile(self::parsed(
            "\$a = 1 + (1 + (-1));\n\$b = 1 + (1 + (-1));\n\$o = 1 + (1 + (-2));\n\$o = 1 + (1 + (-2));\n"
        ));

        self::assertSame(8, $miner->foldHashCalls(), <<<'TXT'
            a: 3 shapes; b: +2 (outer Plus(6) is raw-identical and hits the
            memo, statement/assign are not); c: +3 (literal change makes
            statement/assign/Plus all new raw shapes); d: +0 (verbatim).
            A blind key-collision memo would answer 6; per-shape folding
            without the memo would answer 12.
            TXT);

        $map = self::siteMap($miner->mineFile(self::parsed(
            "\$a = 1 + (1 + (-1));\n\$b = 1 + (1 + (-1));\n\$o = 1 + (1 + (-2));\n\$o = 1 + (1 + (-2));\n"
        )));
        self::assertCount(6, $map, 'statement+assign+Plus for each literal family');
        self::assertSame([2, 2, 2, 2, 2, 2], array_column(array_values($map), 3), 'every site counts its two occurrences');

        $keys = array_keys($map);
        self::assertContains(SubtreeFold::hashExact(self::oneStatement('$a = 1 + (1 + (-1));')), $keys, 'the __V0-renamed family is present');
        self::assertContains(SubtreeFold::hashExact(self::oneStatement('$o = 1 + (1 + (-2));')), $keys, 'the literal-shifted family is present');
        self::assertNotSame(
            SubtreeFold::hashExact(self::oneStatement('$a = 1 + (1 + (-1));')),
            SubtreeFold::hashExact(self::oneStatement('$o = 1 + (1 + (-2));')),
            'premise: the two families really do carry different exact keys'
        );
    }

    public function testCrossFileNoLeakAndPerInstanceHonesty(): void
    {
        $fileA = "\$p = 1 + (1 + (-1));\n\$p = 1 + (1 + (-1));\n\$q = 1 + (1 + (-2));\n";
        $fileB = "\$q = 1 + (1 + (-2));\n\$p = 1 + (1 + (-1));\n\$p = 1 + (1 + (-1));\n";

        $freshA = new SubtreeMiner();
        self::assertSame(0, $freshA->foldHashCalls(), 'per-instance gauge starts clean (no static across instances)');
        $payloadA = $freshA->mineFile(self::parsed($fileA));
        self::assertSame(6, $freshA->foldHashCalls(), 'file A pays p(3)+q(3) shapes');

        $freshB = new SubtreeMiner();
        $payloadB = $freshB->mineFile(self::parsed($fileB));
        self::assertSame(6, $freshB->foldHashCalls(), 'file B repays its own shapes — a process-wide memo would answer 0 here');

        // Same instance, B after A: still its own 6 folds (fresh map per
        // call), and B's payload is byte-identical to the fresh instance.
        $shared = new SubtreeMiner();
        $shared->mineFile(self::parsed($fileA));
        $after  = $shared->foldHashCalls();
        $again  = $shared->mineFile(self::parsed($fileB));
        self::assertSame(6, $shared->foldHashCalls() - $after, 'prior-file history never donates verdicts');
        self::assertSame(json_encode($payloadB, JSON_THROW_ON_ERROR), json_encode($again, JSON_THROW_ON_ERROR), 'no leak, byte-for-byte');

        // And a replay of A on the shared instance equals the fresh A run.
        self::assertSame(json_encode($payloadA, JSON_THROW_ON_ERROR), json_encode($shared->mineFile(self::parsed($fileA)), JSON_THROW_ON_ERROR));
    }

    public function testEmissionOrderAndIdempotenceUnderHistory(): void
    {
        $four = "\$a = 1 + (1 + (-1));\n\$b = 1 + (1 + (-1));\n\$o = 1 + (1 + (-2));\n\$o = 1 + (1 + (-2));\n";

        $first  = json_encode((new SubtreeMiner())->mineFile(self::parsed($four)), JSON_THROW_ON_ERROR);
        $second = json_encode((new SubtreeMiner())->mineFile(self::parsed($four)), JSON_THROW_ON_ERROR);
        self::assertSame($first, $second, 'replay is byte-identical');

        $withHistory = new SubtreeMiner();
        $withHistory->mineFile(self::parsed("\$q = 1 + (1 + (-2));\n\$p = 1 + (1 + (-1));\n")); // reverse-order prior file
        self::assertSame($first, json_encode($withHistory->mineFile(self::parsed($four)), JSON_THROW_ON_ERROR), 'prior mining history cannot perturb emission');

        // Reverse-input pair: reversing the statement order moves the
        // sample-line windows (pre-existing walk-order behaviour, pinned
        // row-by-row elsewhere), never the verdict columns: every
        // (exact => abstract/nodes/rootType/count) row survives intact.
        $lines      = array_map('strval', array_filter(explode("\n", $four), static fn(string $l): bool => $l !== ''));
        $forward    = self::siteMap((new SubtreeMiner())->mineFile(self::parsed($four)));
        $reversed   = self::siteMap((new SubtreeMiner())->mineFile(self::parsed(implode("\n", array_reverse($lines)) . "\n")));
        ksort($forward);
        ksort($reversed);
        self::assertSame($forward, $reversed, 'content-keyed memo: verdict columns are order-independent (pre-memo truth, kept so)');
    }

    public function testNodesColumnRidesSizesMetricIdentity(): void
    {
        $code  = "\$a = 1 + (1 + (-1));\n\$o = 1 + (1 + (-2));\nfoo(Foo::class);\n";
        $lists = self::parsed($code);
        $miner = new SubtreeMiner();
        $payload = $miner->mineFile($lists);

        // Independent oracle: the SAME primitive the pre-S19 row used.
        $expected = [];
        foreach ($lists[0]['stmts'] as $stmt) {
            $expected[SubtreeFold::hashExact($stmt)] = AstSerializer::nodeCount($stmt);
        }

        $seen = 0;
        foreach ($payload['sites'] as $row) {
            if (isset($expected[$row[0]])) {
                $seen++;
                self::assertSame($expected[$row[0]], $row[2], 'nodes column equals the independent nodeCount for this statement');
            }
        }
        self::assertSame(3, $seen, 'all three planted statement shapes appear as sites with matching sizes');

        // Synthetic spine belt (SubtreeMinerTest tree arithmetic): the
        // 41-node statement is the whole block (skipped); the enumerated
        // spine sizes are 40, 38, …, 6 — every reused sizes entry must
        // equal the independent nodeCount for that node.
        $spine = (new SubtreeMiner())
            ->mineFile([['stmts' => [new Stmt\Expression(self::tree(40))]]]);
        $sizes = array_column($spine['sites'], 2);
        rsort($sizes);
        self::assertSame(range(40, 6, -2), $sizes, 'nodes column matches the spine budget exactly');
    }

    public function testClassConstShapesFoldNotShortCircuitedByTheMemo(): void
    {
        $code = "foo(Foo::class);\nfoo(Foo::class);\nfoo(Foo::BAR);\nfoo(Foo::BAR);\n";
        $miner = new SubtreeMiner();
        $payload = $miner->mineFile(self::parsed($code));

        self::assertSame(4, $miner->foldHashCalls(), 'class/bare each fold statement+call once; the memo replays, never invents');

        $map  = self::siteMap($payload);
        $cls  = self::oneStatement('foo(Foo::class);');
        $bar  = self::oneStatement('foo(Foo::BAR);');
        $kCls = SubtreeFold::hashExact($cls);
        $kBar = SubtreeFold::hashExact($bar);
        self::assertArrayHasKey($kCls, $map, 'the roster-S05 verbatim ::class key is a live site');
        self::assertArrayHasKey($kBar, $map, 'the real-member key is a separate live site');
        self::assertSame(2, $map[$kCls][3]);
        self::assertSame(2, $map[$kBar][3]);

        // Replay fidelity: what the memo served is EXACTLY what hashPair
        // answers for every distinct shape in this file — the store
        // cannot resurrect a pre-S05 blanking, because it stores outputs.
        $oracle = [];
        foreach ([$cls, $bar] as $stmt) {
            $pair = SubtreeFold::hashPair($stmt);
            $oracle[$pair['exact']] = [$pair['abstract'], AstSerializer::nodeCount($stmt), AstSerializer::shortType($stmt), 2];
        }
        foreach ($oracle as $exact => $row) {
            self::assertSame($row, $map[$exact], 'abstract/nodes/rootType/count replay the independent fold byte-for-byte');
        }
    }

    /** @return Stmt */
    private static function oneStatement(string $code): Stmt
    {
        $parser = (new \PhpParser\ParserFactory())->createForHostVersion();
        $ast    = $parser->parse("<?php\n" . $code);
        self::assertIsArray($ast);
        self::assertCount(1, $ast);
        return $ast[0];
    }

    /** @return Expr&Node the SubtreeMinerTest spine builder. */
    private static function tree(int $target): Expr
    {
        self::assertGreaterThanOrEqual(1, $target);
        if ($target === 1) {
            return new Scalar\Int_(1);
        }
        if ($target === 2) {
            return new Expr\UnaryMinus(new Scalar\Int_(1));
        }
        return new Expr\BinaryOp\Plus(new Scalar\Int_(1), self::tree($target - 2));
    }
}
