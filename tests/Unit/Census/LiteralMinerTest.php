<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Phpdup\Census\LiteralMiner;

/**
 * Item 3.3 substrate (MINE-E): the whole-file literal census walk. The
 * miner reads the RAW parsed tree (normalization canonicalizes literals
 * away — the census must see the values), one stack-disciplined walk per
 * file, pre-aggregating rows [kind, hash, sample, role, count, lines,
 * rawLen] keyed kind\0hash\0role (key-ascending, cap
 * MAX_ROWS_PER_FILE). The raw length beside the clipped sample is the
 * roster-S12 wire growth (fixes roster-037): it rides as a per-key
 * constant because the group hash covers the full identity.
 */
final class LiteralMinerTest extends TestCase
{
    /** @return list<array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}> */
    private static function rowsOf(string $php): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast    = $parser->parse($php);
        self::assertIsArray($ast);
        return (new LiteralMiner())->mineFile(array_values($ast));
    }

    /** @return array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}|null */
    private static function find(array $rows, string $kind, string $sampleContains): ?array
    {
        foreach ($rows as $row) {
            if ($row[0] === $kind && str_contains($row[2], $sampleContains)) {
                return $row;
            }
        }
        return null;
    }

    public function testStringBucketLengthThreshold(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            $a = 'short one';
            $b = 'exactly_12chr!';
            $c = <<<'TXT'
            nowdoc_12chars!
            TXT;
            PHP);
        self::assertNull(self::find($rows, 'string', 'short one'), 'below the 12-byte door: not census material');
        $hit = self::find($rows, 'string', 'exactly_12chr!');
        self::assertNotNull($hit, 'the threshold is inclusive');
        self::assertSame(sha1('exactly_12chr!'), $hit[1]);
        self::assertSame('', $hit[3], 'plain strings carry no role');
        self::assertNotNull(self::find($rows, 'string', 'nowdoc_12chars!'), 'nowdoc rides the same bucket');
    }

    public function testStringRowsAggregateCountAndLineCap(): void
    {
        $php  = "<?php\n";
        $copy = "\$v = 'https://cdn.example.com/x.js';\n";
        $rows = self::rowsOf($php . str_repeat($copy, 5));
        $hit  = self::find($rows, 'string', 'cdn.example.com');
        self::assertNotNull($hit);
        self::assertSame(5, $hit[4], 'identical copies pre-aggregate per file');
        self::assertSame([2, 3, 4, 5], $hit[5], 'sample lines cap at ROW_CAP, first-seen order');
        self::assertSame(strlen('https://cdn.example.com/x.js'), $hit[6],
            'roster-S12: the raw length rides beside an un-clipped sample, equal to it');
    }

    public function testNumberBucketPositionalGrouping(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            sleep(86400);
            sleep(86400);
            $t = 86400;
            $i = 0;
            $j = 1;
            $k = -1;
            $arr = [86400, 86400, 86400];
            PHP);
        $call = self::find($rows, 'number', '86400 @Arg');
        self::assertNotNull($call);
        self::assertSame(2, $call[4], 'both direct call args group into one row');
        self::assertSame([2, 3], $call[5]);
        $assign = self::find($rows, 'number', '86400 @Assign');
        self::assertNotNull($assign, 'the same value in another position-kind is another row');
        self::assertSame(1, $assign[4]);
        foreach (['0', '1', '-1'] as $trivial) {
            foreach ($rows as $r) {
                if ($r[0] === 'number') {
                    self::assertMatchesRegularExpression(
                        '/^(?!' . preg_quote($trivial, '/') . '(@|$))/',
                        $r[2],
                        "trivial counter $trivial must never become a row",
                    );
                }
            }
        }
        self::assertNull(self::find($rows, 'number', '86400 @ArrayItem'),
            'array-item numbers belong to the array signature, not the number bucket');
    }

    public function testArrayBucketIsOrderInsensitive(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            $a = ['pending' => 0, 'paid' => 1, 'refunded' => 2];
            $b = ['refunded' => 2, 'pending' => 0, 'paid' => 1];
            PHP);
        $hits = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'array'));
        self::assertCount(1, $hits, 'the two spellings share one order-insensitive key');
        [$kind, $hash, $sample, $role, $count, $lines] = $hits[0];
        self::assertSame(2, $count);
        self::assertSame([2, 3], $lines);
        self::assertSame('"paid"=>1, "pending"=>0, "refunded"=>2', $sample,
            'entry signatures sort before hashing — sample shows the canonical order');
    }

    public function testArrayBucketsKeepDistinctClassConstNamesApart(): void
    {
        // roster-S02 grouping-level pin (not display-only): the entry
        // signatures feed the bucket sha1, so the legacy 'oo'-truncation
        // folded ['x'=>Foo::BAR,…] and ['x'=>Boo::BAR,…] into ONE census
        // row (both spelled '"x"=>oo::BAR') and missed an unrelated third
        // array too. Through the CensusNames venue the two families keep
        // two hashes, while a re-spelling of the SAME family still folds.
        $rows = self::rowsOf(<<<'PHP'
            <?php
            $one = ['x' => Foo::BAR, 'y' => 2, 'z' => 3];
            $other = ['x' => Boo::BAR, 'y' => 2, 'z' => 3];
            $repeat = ['z' => 3, 'y' => 2, 'x' => Foo::BAR];
            PHP);
        $hits = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'array'));
        self::assertCount(2, $hits, 'Foo::BAR and Boo::BAR fold to DIFFERENT array-bucket hashes');
        $byHash = [];
        foreach ($hits as $row) {
            $byHash[$row[1]] = $row;
        }
        self::assertCount(2, $byHash, 'two distinct group keys, not one shared bucket');
        $foo = null;
        $boo = null;
        foreach ($byHash as $row) {
            if (str_contains($row[2], 'Foo::BAR')) {
                $foo = $row;
            } elseif (str_contains($row[2], 'Boo::BAR')) {
                $boo = $row;
            }
        }
        self::assertNotNull($foo);
        self::assertNotNull($boo);
        self::assertSame(2, $foo[4], 'the order-permuted Foo re-spelling still folds into the Foo bucket');
        self::assertSame(1, $boo[4]);
        self::assertSame('"x"=>Foo::BAR, "y"=>2, "z"=>3', $foo[2], 'sample states the whole class name');
    }

    public function testArrayBelowDoorAndSpreadHoles(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            $two = ['a' => 1, 'b' => 2];
            $withSpread = ['a' => 1, 'b' => 2, 'c' => 3, ...$rest];
            PHP);
        $hits = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'array'));
        self::assertCount(1, $hits, 'two entries are below the door');
        self::assertStringContainsString('=>?', $hits[0][2],
            'the spread becomes a hole sig: contents not comparable, shape still censusable');
    }

    public function testNestedArrayBelongsToOuterSignature(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            $outer = ['a' => 1, 'b' => ['deep' => 'x', 'nest' => 'y'], 'c' => 3];
            PHP);
        $hits = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'array'));
        self::assertCount(1, $hits, 'the inner literal folds into the outer signature — one row');
    }

    public function testSkeletonBucketGroupsSqlByShapeAndPlainBySkeleton(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            $q1 = "select id from invoices where due < '$cutoff'";
            $q2 = "select sum(total) from invoices where overdue = $flag";
            $n1 = "user $name logged in at $hour today";
            $n2 = "user $sister logged in at $minute today";
            $n3 = "user $name logged out at $hour today";
            PHP);
        $sql = self::find($rows, 'skeleton', 'SELECT invoices');
        self::assertNotNull($sql);
        self::assertSame(2, $sql[4],
            'recognized SQL groups by (verb, table): the two statements touching invoices are one shape');
        $plain = self::find($rows, 'skeleton', 'user ? logged in at ? today');
        self::assertNotNull($plain, 'non-SQL interpolations group by literal skeleton');
        self::assertSame(2, $plain[4]);
        $different = self::find($rows, 'skeleton', 'logged out');
        self::assertNotNull($different, 'a different skeleton is a different row');
        self::assertSame(1, $different[4]);
    }

    public function testConstBucketDeclsAndUsesGroupByNameAcrossClasses(): void
    {
        $rows = self::rowsOf(<<<'PHP'
            <?php
            class A { const STATUS_MAP = ['x' => 1]; public function m(): int { return self::STATUS_MAP[0]; } }
            class B { const STATUS_MAP = ['x' => 1]; public function m(): int { return B::STATUS_MAP[0]; } }
            PHP);
        $hash  = sha1("NAME\1STATUS_MAP");
        $byRole = [];
        foreach ($rows as [$k, $h, $s, $r, $c, $l, $raw]) {
            if ($k === 'const' && $h === $hash) {
                $byRole[$r] = [$s, $c];
            }
        }
        self::assertSame(['STATUS_MAP', 2], $byRole['decl'] ?? null, 'two declarations, one NAME row, sample is the bare name');
        self::assertSame(['STATUS_MAP', 2], $byRole['use'] ?? null, 'self:: and B:: fetches share the NAME key (cross-class copies are the story)');
    }

    public function testEnumCasesRideTheConstBucket(): void
    {
        $rows  = self::rowsOf(<<<'PHP'
            <?php
            enum Status: string { case PENDING = 'p'; case PAID = 'q'; }
            $s = Status::PENDING;
            PHP);
        $hash  = sha1("NAME\1PENDING");
        $found = [];
        foreach ($rows as [$k, $h, $s, $r, $c, $l, $raw]) {
            if ($k === 'const' && $h === $hash) {
                $found[$r] = $c;
            }
        }
        self::assertSame(['enum_case' => 1, 'use' => 1], $found,
            'the declaration is enum_case, the fetch is use — same NAME key');
    }

    public function testRowsAreSortedAndDeterministic(): void
    {
        $php  = "<?php\n\$a = ['k1' => 1, 'k2' => 2, 'k3' => 3];\nsleep(86400);\n\$s = 'a_string_of_16_chars';\n";
        $rows = self::rowsOf($php);
        $keys = array_map(static fn(array $r): string => $r[0] . "\0" . $r[1] . "\0" . $r[3], $rows);
        $sorted = $keys;
        sort($sorted);
        self::assertSame($sorted, $keys, 'the wire is key-ascending');
        self::assertSame(json_encode(self::rowsOf($php)), json_encode($rows), 'run-to-run byte identity');
    }

    public function testPerFileRowCap(): void
    {
        $php = "<?php\n";
        for ($i = 0; $i < LiteralMiner::MAX_ROWS_PER_FILE + 5; $i++) {
            $php .= "\$v$i = 'unique_string_value_number_$i';\n";
        }
        self::assertCount(LiteralMiner::MAX_ROWS_PER_FILE, self::rowsOf($php),
            'per-file cap, head kept by key order (disclosed)');
    }

    // ---- roster-S01 (fixes roster-001/-013): clip boundary discipline ----

    public function testMultibyteStraddleBacksOffToLastCompleteSequence(): void
    {
        // 131 bytes: the cut budget SAMPLE_MAX_BYTES-1 = 119 lands on the
        // é's continuation byte. The historic raw substr left a dangling
        // lead byte there, so the worker's JSON_THROW_ON_ERROR payload
        // encode threw and the catch-all discarded the WHOLE file.
        $raw  = str_repeat('a', 118) . "\xC3\xA9" . str_repeat('x', 10);
        $rows = self::rowsOf("<?php \$v = '" . $raw . "';");
        $sample   = null;
        $wireLen  = null;
        foreach ($rows as $row) {
            if ($row[0] === 'string' && $row[1] === sha1($raw)) {
                $sample  = $row[2];
                $wireLen = $row[6];
            }
        }
        self::assertNotNull($sample, 'the straddling literal is still censused');
        self::assertSame(str_repeat('a', 118) . "\u{2026}", $sample,
            'valid-straddle backs off to the LAST COMPLETE UTF-8 sequence before appending "…"');
        self::assertTrue(mb_check_encoding($sample, 'UTF-8'), 'the sample is JSON-encodable');
        self::assertLessThanOrEqual(LiteralMiner::SAMPLE_MAX_BYTES + 2, strlen($sample),
            'cap arithmetic incl. the 3-byte ellipsis unchanged (budget was 119 + 3)');
        self::assertSame(strlen($raw), $wireLen,
            'roster-S12: the straddling literal rides the wire with its true raw length beside the clip');
        json_encode($rows, JSON_THROW_ON_ERROR); // the encode leg that used to throw
    }

    public function testAlreadyInvalidInputStaysByteCutNotFixed(): void
    {
        // The other direction (roster-001 law): truncation must NOT
        // launder garbage — an already-invalid input keeps the exact raw
        // byte-cut it always got (the census belt refuses such rows).
        $raw    = str_repeat("\xFF", 130);
        $rows   = self::rowsOf("<?php \$v = '" . $raw . "';");
        $sample = null;
        foreach ($rows as $row) {
            if ($row[0] === 'string' && $row[1] === sha1($raw)) {
                $sample = $row[2];
            }
        }
        self::assertNotNull($sample);
        self::assertSame(str_repeat("\xFF", 119) . "\u{2026}", $sample,
            'invalid-in stays byte-cut — identical to the historic clip');
        self::assertFalse(mb_check_encoding($sample, 'UTF-8'),
            'invalidity is never silently "fixed" by truncation');
    }

    public function testControlBytesScrubbedViaTheSharedVenue(): void
    {
        // ESC/NUL/CR/LF ride ControlText::substitute's ONE grammar
        // (U+FFFD each); the tab keeps the visible '\t' spelling both
        // census clips agree on. No raw forge byte survives a sample.
        $raw    = "m\rn\no\tpq\x1Br\x00st"; // 13 bytes: clears STRING_MIN_LEN
        $rows   = self::rowsOf("<?php \$v = '" . $raw . "';");
        $sample = null;
        foreach ($rows as $row) {
            if ($row[0] === 'string' && $row[1] === sha1($raw)) {
                $sample = $row[2];
            }
        }
        self::assertNotNull($sample);
        self::assertSame("m\u{FFFD}n\u{FFFD}o\\tpq\u{FFFD}r\u{FFFD}st", $sample,
            'forge bytes substituted by the venue, tab spelled \\t, nothing else moved');
        self::assertTrue(mb_check_encoding($sample, 'UTF-8'));
    }

    public function testScalarTextCap40LegBacksOffCleanly(): void
    {
        // The array bucket embeds per-entry scalarText() clips (cap 40):
        // a 41-byte value whose budget-39 cut lands mid-é must leave the
        // whole row sample UTF-8-clean.
        $value  = str_repeat('b', 38) . "\xC3\xA9" . 'c'; // 41 bytes
        $rows   = self::rowsOf("<?php \$m = ['alpha' => '" . $value . "', 'beta' => 'y', 'gamma' => 'z'];");
        $sample = null;
        foreach ($rows as $row) {
            if ($row[0] === 'array') {
                $sample = $row[2];
            }
        }
        self::assertNotNull($sample, 'the 3-entry array is censused');
        self::assertTrue(mb_check_encoding($sample, 'UTF-8'), 'the cap-40 leg yields an encodable sample');
        self::assertStringContainsString(str_repeat('b', 38) . "\u{2026}", $sample,
            'inner back-off: 38 b + ellipsis, no dangling lead byte');
        json_encode($rows, JSON_THROW_ON_ERROR);
    }

    // ---- roster-S03 (fixes roster-015): magic ::class is not a constant read ----

    public function testMagicClassFetchNeverJoinsConstBucket(): void
    {
        // The acceptance shape: Foo::class + Foo::BAR in one file yield
        // ONLY the BAR row. php-parser 5 hands Foo::class to the fetch
        // branch as a plain Identifier('class'), so without the name
        // screen it minted a ('const', sha1("NAME\1class"), 'use') row —
        // the bucket's dominant "magic value" was the magic word itself.
        $rows  = self::rowsOf(<<<'PHP'
            <?php
            $a = Foo::class;
            $b = Foo::BAR;
            PHP);
        $const = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'const'));
        $bar   = self::find($const, 'const', 'BAR');
        self::assertNotNull($bar, 'the real member is censused');
        self::assertSame(sha1("NAME\1BAR"), $bar[1], 'BAR rides the NAME-group key');
        self::assertSame('use', $bar[3]);
        self::assertSame(1, $bar[4]);
        self::assertCount(1, $const, 'BAR is the ONLY const row');
        foreach ($const as $row) {
            self::assertNotSame('class', strtolower($row[2]), 'the class row is ABSENT by name');
            self::assertNotSame(sha1("NAME\1class"), $row[1], '…and absent by group hash, not just out-numbered');
        }
    }

    public function testMagicClassFetchCasingAndReceiverArmsSkipped(): void
    {
        // Member reads are case-insensitive in PHP, so Foo::CLASS is the
        // same class-string literal — and self::/static:: receivers take
        // the identical Identifier('class') path. Real members beside
        // them still mint, so the skip screens the NAME, not the branch.
        $rows  = self::rowsOf(<<<'PHP'
            <?php
            class Holder { const BAR = 1; public function m(): string {
                $x = Foo::CLASS;
                $y = self::class;
                $z = static::class;
                return Holder::BAR;
            } }
            PHP);
        $const = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'const'));
        foreach ($const as $row) {
            self::assertNotSame('class', strtolower($row[2]), 'no casing or receiver of ::class joins');
            self::assertNotSame(sha1("NAME\1class"), $row[1]);
        }
        $barUse = null;
        foreach ($const as $row) {
            if ($row[3] === 'use' && strtolower($row[2]) === 'bar') {
                $barUse = $row;
            }
        }
        self::assertNotNull($barUse, 'a real member FETCH beside three magic arms still counts');
        self::assertSame(1, $barUse[4]);
    }
}
