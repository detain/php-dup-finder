<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Normalization;

use PHPUnit\Framework\TestCase;
use PhpParser\Node;
use Phpdup\Normalization\DbOpCanonicalizer;
use Phpdup\Normalization\DbOpRegistry;
use Phpdup\Normalization\SqlTableExtractor;

/**
 * Engine-S31 (engine-033): the bounded SQL-string result memo on
 * {@see DbOpCanonicalizer::analyseSql()} — same literal, same answer,
 * once. These pins hold the cache to three contracts:
 *
 *   1. BYTE IDENTITY: every memo replay equals the direct (uncached)
 *      oracle — the raw {@see SqlTableExtractor::extract()} tuple and a
 *      reflection-invoked `extractColumnSet()` run on first sight —
 *      and the emitted synthetic's full scalar shape is stable across
 *      hits. The cache is a speed layer, never a second opinion.
 *   2. BOUNDED FOREVER: the `IdentifierIds` storm grammar (peak-sampled
 *      entry cap + byte budget + values surviving reset-on-overflow),
 *      filling past the cap so the reset provably fires and the cache
 *      provably cannot grow unbounded.
 *   3. MODE ISOLATION + CONTENT KEYING: two modes never share one
 *      entry (plan-level ruling), and one literal crossed three
 *      separate blocks/instances pays exactly one memo insertion.
 *
 * The 100-clone "ONE extraction" timing probe is disclosed in
 * reviews/exec/engine-S31.impl.md, not CI-asserted (sibling bench-leg
 * convention, cf. engine-S38's structural-ratchet note).
 */
final class DbOpCanonicalizerSqlMemoTest extends TestCase
{
    public function testColdPathEqualsDirectOracleAndReplayIsByteIdentical(): void
    {
        $sql = '/* engine-S31 identity */ SELECT id, name FROM users WHERE id = 1';
        $canonicalizer = new DbOpCanonicalizer();

        $first = self::rewrite($canonicalizer, $sql);
        $second = self::rewrite($canonicalizer, $sql);

        // Replay bytes equal first-sight bytes end-to-end (synthetic
        // name + name-shaped table/verb args + payload-signature
        // token — the args ride nested `__DB_T_*`/`__DB_V_*` calls
        // since engine-002, so the shape oracle spells them as
        // ['call', …] arms).
        self::assertSame(
            ['__DB_READ__', [['call', '__DB_T_users'], ['call', '__DB_V_SELECT'], ['call', '__DB_COLS_id_name']]],
            $first,
            'the first-sight synthetic must mint the documented name-shaped args',
        );
        $this->assertSame($first, $second, 'memo replay must be byte-identical to the cold path');

        // The stored entry equals the DIRECT oracles: extract() called
        // through its public static API (bypassing the memo) and
        // extractColumnSet() reflection-invoked fresh.
        $entry = self::memoEntry(DbOpCanonicalizer::MODE_DEFAULT . "\0" . $sql);
        $this->assertSame(SqlTableExtractor::extract($sql), $entry[0]);
        $method = new \ReflectionMethod(DbOpCanonicalizer::class, 'extractColumnSet');
        $this->assertSame($method->invoke($canonicalizer, $sql), $entry[1]);
    }

    public function testUnrecognisedStatementMemoisesTheNullTupleOnce(): void
    {
        // 'SET' is no recognised verb — the cold path stores [null,null]
        // and the promoted fallback (__DB_QUERY__(__DB_T_?)) must not
        // re-pay the extractor on the clone.
        $sql = 'SET NAMES utf8 /* engine-S31 null */';
        $canonicalizer = new DbOpCanonicalizer();

        $shape = self::rewrite($canonicalizer, $sql);
        $this->assertSame(['__DB_QUERY__', [['call', '__DB_T_?']]], $shape);
        $this->assertSame($shape, self::rewrite($canonicalizer, $sql), 'null answers replay identically too');

        $entry = self::memoEntry(DbOpCanonicalizer::MODE_DEFAULT . "\0" . $sql);
        $this->assertSame([null, null], $entry, 'unrecognisable SQL must be memoed, not re-failed per clone');
    }

    public function testModesNeverShareOneEntry(): void
    {
        // Plan-level ruling: the cache key includes the Config
        // normalization mode. Values are mode-independent (pure text
        // function) — equality of the two entries' VALUES is the
        // belt; distinctness of their KEYS is the law.
        $sql = 'SELECT total FROM orders /* engine-S31 modes */';
        $strict = new DbOpCanonicalizer(new DbOpRegistry(), [], 'strict');
        $aggressive = new DbOpCanonicalizer(new DbOpRegistry(), [], 'aggressive');

        $this->assertSame(self::rewrite($strict, $sql), self::rewrite($aggressive, $sql));

        $memo = self::memo();
        $this->assertArrayHasKey('strict' . "\0" . $sql, $memo, 'strict mode must mint its own entry');
        $this->assertArrayHasKey('aggressive' . "\0" . $sql, $memo, 'aggressive mode must mint its own entry');
        $this->assertSame($memo['strict' . "\0" . $sql], $memo['aggressive' . "\0" . $sql]);

        $carriers = array_filter(
            array_keys($memo),
            static fn (string $key): bool => str_ends_with($key, "\0" . $sql),
        );
        $this->assertCount(2, $carriers, 'exactly one entry per mode — a mode-shared entry is the ruled-away shape');
    }

    public function testContentKeyedAcrossBlocksAndInstances(): void
    {
        // Normalizer builds a FRESH canonicalizer per block, so a
        // block-keyed or instance-keyed cache would mint three entries
        // here. Content keying + per-process static mint exactly one.
        $sql = 'SELECT email FROM subscribers /* engine-S31 cross-block */';
        $before = count(self::memo());

        $carriers = [];
        foreach (range(1, 3) as $i) {
            $instance = new DbOpCanonicalizer(new DbOpRegistry(), [], 'strict');
            $shape = self::rewrite($instance, $sql);
            $this->assertSame(
                ['__DB_READ__', [['call', '__DB_T_subscribers'], ['call', '__DB_V_SELECT'], ['call', '__DB_COLS_email']]],
                $shape,
                "block {$i}'s synthetic must equal the single extraction's answer",
            );
        }
        foreach (array_keys(self::memo()) as $key) {
            if (str_ends_with($key, "\0" . $sql)) {
                $carriers[] = $key;
            }
        }
        $this->assertCount(1, $carriers, 'three clones across three blocks pay ONE memo insertion');
        $this->assertCount($before + 1, self::memo(), 'and exactly one net entry was added');
    }

    public function testNonSqlRewritesLeaveTheMemoUntouched(): void
    {
        // Only SQL-promoted extraction (OP_QUERY/OP_EXECUTE) consults
        // the memo; a name-tier fold with no string arg must not mint
        // keys — the cache never becomes a general AST-result store.
        $before = count(self::memo());
        $canonicalizer = new DbOpCanonicalizer(new DbOpRegistry(), ['db']);

        $node = new Node\Expr\MethodCall(
            new Node\Expr\Variable('db'),
            new Node\Identifier('query'),
            [new Node\Arg(new Node\Expr\Variable('statement'))],
        );
        $rewritten = $canonicalizer->leaveNode($node);
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $rewritten);

        $this->assertCount($before, self::memo(), 'no SQL literal, no memo entry');
    }

    public function testMemoStaysBoundedUnderStormAndKeepsValues(): void
    {
        // The IdentifierIds storm grammar verbatim in shape: peak-
        // sampled entry count DURING the fill (catches a >= → >
        // off-by-one that transiently stores cap+1), byte budget bound
        // after it, and values proven correct through the resets —
        // fill past the cap, correct values after.
        $class = new \ReflectionClass(DbOpCanonicalizer::class);
        $entryCap = (int) $class->getConstant('MEMO_MAX_ENTRIES');
        $byteCap = (int) $class->getConstant('MEMO_MAX_BYTES');
        $this->assertIsInt($entryCap);
        $this->assertIsInt($byteCap);

        $canonicalizer = new DbOpCanonicalizer();
        $memoProperty = $class->getProperty('sqlMemo');
        $bytesProperty = $class->getProperty('sqlMemoBytes');

        $storm = 3 * $entryCap;
        $peakEntries = 0;
        $longestKey = 0;
        for ($i = 0; $i < $storm; $i++) {
            $sql = "SELECT a FROM t{$i}_s31storm";
            $longestKey = max($longestKey, strlen(DbOpCanonicalizer::MODE_DEFAULT . "\0" . $sql));
            $this->assertSame(
                ['__DB_READ__', [['call', "__DB_T_t{$i}_s31storm"], ['call', '__DB_V_SELECT'], ['call', '__DB_COLS_a']]],
                self::rewrite($canonicalizer, $sql),
                "storm literal {$i} must extract correctly on first sight",
            );
            $peakEntries = max($peakEntries, count($memoProperty->getValue()));
        }

        $this->assertLessThanOrEqual($entryCap, $peakEntries, 'peak during the storm must respect the entry cap, never transiently exceed it');
        $this->assertLessThan($storm, count($memoProperty->getValue()), 'reset-on-overflow must have fired across a storm wider than the cap');
        $this->assertLessThanOrEqual($byteCap + $longestKey, $bytesProperty->getValue(), 'the byte budget must bound storage after the last store');

        // Survivors of the reset cycles re-extract correctly, cached or not.
        foreach ([0, intdiv($storm, 2), $storm - 1] as $i) {
            $sql = "SELECT a FROM t{$i}_s31storm";
            $this->assertSame(
                ['__DB_READ__', [['call', "__DB_T_t{$i}_s31storm"], ['call', '__DB_V_SELECT'], ['call', '__DB_COLS_a']]],
                self::rewrite($canonicalizer, $sql),
                "post-storm replay of literal {$i} must still be correct",
            );
        }
    }

    // ---- helpers --------------------------------------------------------

    /**
     * Push one `mysqli_query("<sql>")` FuncCall through the visitor's
     * public leaveNode contract and flatten the rewritten synthetic
     * into comparable scalars (name + each arg's literal or nested
     * call name).
     *
     * @return array{0:string,1:list<array{0:string,1:string|null}>}
     */
    private static function rewrite(DbOpCanonicalizer $canonicalizer, string $sql): array
    {
        $call = new Node\Expr\FuncCall(
            new Node\Name('mysqli_query'),
            [new Node\Arg(new Node\Scalar\String_($sql))],
        );
        $node = $canonicalizer->leaveNode($call);
        if (!$node instanceof Node\Expr\FuncCall) {
            throw new \RuntimeException('mysqli_query("<recognised SQL>") must rewrite to a synthetic FuncCall');
        }

        $args = [];
        foreach ($node->args as $arg) {
            $value = $arg->value;
            $args[] = match (true) {
                $value instanceof Node\Scalar\String_ => ['str', $value->value],
                $value instanceof Node\Expr\FuncCall => ['call', $value->name->toString()],
                default => ['other', null],
            };
        }
        return [$node->name->toString(), $args];
    }

    /** @return array<string,array{0:array{0:string,1:string|null}|null,1:string|null}> */
    private static function memo(): array
    {
        /** @var array<string,array{0:array{0:string,1:string|null}|null,1:string|null}> $value */
        $value = (new \ReflectionClass(DbOpCanonicalizer::class))->getProperty('sqlMemo')->getValue();
        return $value;
    }

    /** @return array{0:array{0:string,1:string|null}|null,1:string|null} */
    private static function memoEntry(string $key): array
    {
        $memo = self::memo();
        if (!isset($memo[$key])) {
            throw new \RuntimeException('expected memo entry missing: ' . addcslashes($key, "\0..\37"));
        }
        return $memo[$key];
    }
}
