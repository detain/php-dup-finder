<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Extraction;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;

final class BlockExtractorTest extends TestCase
{
    public function testWithoutFilterAllKindsAreEmitted(): void
    {
        $blocks = $this->extract(<<<'PHP'
        <?php
        function alpha() { for ($i = 0; $i < 10; $i++) { echo $i; } }
        class Repo {
            public function find($id) { if ($id) { return $id; } else { return null; } }
        }
        PHP);

        $kinds = array_unique(array_map(fn($b) => $b->kind, $blocks));
        sort($kinds);
        $this->assertContains('function', $kinds);
        $this->assertContains('method', $kinds);
        $this->assertContains('if', $kinds);
        $this->assertContains('for', $kinds);
    }

    public function testFilterRetainsOnlySpecifiedKinds(): void
    {
        $blocks = $this->extract(<<<'PHP'
        <?php
        function alpha() { for ($i = 0; $i < 10; $i++) { echo $i; } }
        class Repo {
            public function find($id) { if ($id) { return $id; } else { return null; } }
        }
        PHP, allowedKinds: ['method', 'function']);

        $kinds = array_unique(array_map(fn($b) => $b->kind, $blocks));
        $this->assertEqualsCanonicalizing(['function', 'method'], $kinds);
    }

    public function testEmptyFilterListMeansAccept(): void
    {
        $blocks = $this->extract(<<<'PHP'
        <?php
        function f() { for ($i = 0; $i < 10; $i++) { echo $i; } }
        PHP, allowedKinds: []);

        $this->assertNotEmpty($blocks);
    }

    public function testAllKindsConstantCoversEveryClassifyKindOutputPlusScript(): void
    {
        // Item 1.3 changed the vocabulary's shape: ALL_KINDS is now the 12
        // traversable classifyKind() outputs PLUS 'script' — a kind that
        // classifyKind can never emit (it is produced only by
        // BlockExtractor::groupTopLevel() folds, and it is never part of
        // the implicit accept-all set; the opt-in posture is pinned in
        // ScriptKindTest). Item 2.1 adds 'fragment' to that same never-
        // implicit, never-classifyKind roster (minted only by the miner
        // leg; pinned in BlockExtractorFragmentTest). Item 2.3's 'class'
        // joins ALL_KINDS too, but as a MINTED species (classifyKind
        // returns it for named ClassLikes under an explicit roster —
        // never-implicitness lives at the mint, BlockExtractorClassTest);
        // the empty-roster visitor below is exactly why classifyKind
        // must still not leak it. Item 7.2b's 'html_script' is a THIRD
        // never-classifyKind fold species (minted only by extract()'s
        // window leg, like 'script' and 'fragment'). Item 7.1's 'text' is
        // a FOURTH never-classifyKind species with NO leg in this extractor
        // at all — its files are not PHP, so the demand-gated cross-file
        // harvester in PreprocessStage is its only mint. The equality below
        // is the drift guard: if a future traversable kind joins
        // classifyKind without ALL_KINDS, or any fold kind leaks into
        // classifyKind (the roster below is empty: a class leak would
        // break the last assert too), this fails.
        $traversable = [
            'function', 'method', 'closure', 'arrow',
            'if', 'for', 'foreach', 'while', 'do',
            'try', 'switch', 'match',
        ];
        $this->assertEqualsCanonicalizing(
            [...$traversable, 'script', 'fragment', 'class', 'html_script', 'text'],
            BlockExtractor::ALL_KINDS
        );

        $visitor = new \Phpdup\Extraction\BlockVisitor('virtual.php', 1, 100, [], static function (): void {});
        $classify = new \ReflectionMethod($visitor, 'classifyKind');
        $emitted = [];
        foreach ($this->specimenNodes() as $node) {
            $kind = $classify->invoke($visitor, $node);
            if ($kind !== null) {
                $emitted[$kind] = true;
            }
            $this->assertNotSame('script', $kind, 'classifyKind must never produce the fold kind');
            $this->assertNotSame('fragment', $kind, 'classifyKind must never produce the miner kind');
            $this->assertNotSame('text', $kind, 'classifyKind must never produce the token-tier kind');
        }
        $this->assertEqualsCanonicalizing($traversable, array_keys($emitted));
    }

    /** @return list<\PhpParser\Node> one node per traversable kind, incl a Stmt\Block. */
    public function testOverDeepStatementIsPrunedButSiblingsSurvive(): void
    {
        // engine-004: php-parser's NodeTraverser recurses one frame per AST
        // level, so an over-budget statement must be pruned BEFORE
        // traversal — pre-fix it segfaulted the worker and the whole run.
        // The 500-deep literal below yields a ~1005-node statement: under
        // this fixture's maxSize(2000) the size ceiling alone would happily
        // emit the block, which pins the CacheBlob depth budget itself as
        // the load-bearing guard. Sibling statements keep full semantics.
        $deep = str_repeat('[', 500) . '1' . str_repeat(']', 500);
        $code = "<?php\nfunction keep(): int {\n    \$t = 0;\n"
            . "    for (\$i = 0; \$i < 9; ++\$i) {\n        if (\$i > 3) { \$t += \$i * 2; } else { \$t -= 1; }\n    }\n"
            . "    return \$t;\n}\n"
            . "function runaway(): array {\n    \$d = {$deep};\n    return \$d;\n}\n";

        $blocks = $this->extract($code);

        $names = [];
        foreach ($blocks as $b) {
            $names[$b->name ?? $b->kind] = true;
        }
        $this->assertArrayHasKey('keep', $names);
        $this->assertArrayNotHasKey('runaway', $names);
    }

    public function testSmallArrowDeclarationSurvivesMinSizeFilter(): void
    {
        // engine-057: ALL_KINDS mints 'arrow' and the class docblock
        // promises declaration-shape kinds pass the minSize filter —
        // but 'arrow' was missing from the exemption, so a tiny `fn`
        // declaration was silently dropped while its closure twin
        // survived. The arrow below is a handful of nodes against a
        // minSize of 40; the fat closure is the always-passing control.
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(
            '<?php $cl = function () { return ' . str_repeat('1 + ', 60) . '1; };'
            . ' $ar = fn() => 1;'
        ) ?? [];
        $blocks = (new BlockExtractor(minSize: 40, maxSize: 2000))->extract('virtual.php', $ast);

        $kinds = array_map(static fn ($b): string => $b->kind, $blocks);
        $this->assertContains('closure', $kinds, 'control: the closure declaration passes minSize');
        $this->assertContains('arrow', $kinds, 'a small arrow declaration must pass minSize like other declarations');
    }

    public function testDeepChainFixtureIsSkippedAndCollectedInWitnessChannel(): void
    {
        // engine-016 (FUZZ-02 E2E): the 2000-deep if-chain below parses
        // cleanly (the parser is iterative) yet every node it could ever
        // mint nests past CacheBlob::MAX_DEPTH, so the engine-004 prune
        // drops the whole statement. Pre-fix that was the perfect crime:
        // zero parse errors, zero blocks, zero oversizedDrops — the file
        // only ever surfaced as "1 file produced no comparable blocks".
        // The size ceiling is deliberately raised far above the chain so
        // the depth budget is the ONLY load-bearing guard (same discipline
        // as testOverDeepStatementIsPrunedButSiblingsSurvive). The sha256
        // pins the fixture CONTENT, not a /tmp path: the generation
        // discipline must stay byte-stable or this test goes loud.
        $code = self::deepChainFixture();
        $this->assertSame(self::DEEP_CHAIN_FIXTURE_SHA256, hash('sha256', $code));

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        $extractor = new BlockExtractor(minSize: 1, maxSize: 200000);
        $blocks = $extractor->extract('deep-chain-2000.php', $ast);

        $this->assertSame([], $blocks, 'the over-deep chain contributes no blocks (correct degradation)');
        $this->assertSame(0, $extractor->oversizedDrops(), 'the depth prune is not a size drop — the old ledger stayed silent');
        $this->assertSame(
            [['file' => 'deep-chain-2000.php', 'position' => 0, 'line' => 2]],
            $extractor->prunedTooDeep(),
            'the coverage loss gets a file + statement-position witness'
        );
    }

    public function testDepthWitnessCarriesEveryPrunedStatementPosition(): void
    {
        // Mixed corpus honesty: siblings keep FULL extraction semantics
        // (the engine-004 promise) and the witness records ONLY the
        // pruned statement, at its position in the input list and its
        // start line.
        $code = "<?php\nfunction keep(): int { \$t = 0; for (\$i = 0; \$i < 9; ++\$i) { if (\$i > 3) { \$t += \$i; } } return \$t; }\n"
            . str_repeat('if($x){', 2000) . 'echo 1;' . str_repeat('}', 2000) . "\n"
            . "function also_keep(): int { return 1 + 2; }\n";

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        $extractor = new BlockExtractor(minSize: 1, maxSize: 200000);
        $blocks = $extractor->extract('mixed.php', $ast);

        $names = [];
        foreach ($blocks as $b) {
            $names[$b->name ?? $b->kind] = true;
        }
        $this->assertArrayHasKey('keep', $names);
        $this->assertArrayHasKey('also_keep', $names);
        $this->assertSame([['file' => 'mixed.php', 'position' => 1, 'line' => 3]], $extractor->prunedTooDeep());
    }

    public function testDepthWitnessFollowsFreshExtractionSemantics(): void
    {
        // Same run-scope honesty as oversizedDrops(): the channel describes
        // the MOST RECENT extract() only — a clean re-run clears it, so a
        // consumer streaming rows per file never recounts history.
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $extractor = new BlockExtractor(minSize: 1, maxSize: 200000);

        $extractor->extract('deep.php', $parser->parse(self::deepChainFixture()) ?? []);
        $this->assertCount(1, $extractor->prunedTooDeep());

        $extractor->extract('clean.php', $parser->parse("<?php\nfunction z(): int { return 1; }\n") ?? []);
        $this->assertSame([], $extractor->prunedTooDeep(), 'a clean extraction resets the channel');
    }

    public function testNormalCorpusMintsNoDepthWitness(): void
    {
        // Acceptance: count-only disclosure — nothing is newly emitted for
        // ordinary files (Golden byte-identity is the corpus-side twin of
        // this pin).
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php
        function alpha() { for ($i = 0; $i < 10; $i++) { echo $i; } }
        class Repo { public function find($id) { if ($id) { return $id; } else { return null; } } }
        PHP) ?? [];
        $extractor = new BlockExtractor(minSize: 1, maxSize: 2000);
        $blocks = $extractor->extract('virtual.php', $ast);

        $this->assertNotEmpty($blocks);
        $this->assertSame([], $extractor->prunedTooDeep());
    }

    /**
     * The FUZZ-02 hostile-depth fixture: a 2000-deep if-chain on one line
     * (opens, body, closes) — legal PHP the (iterative) parser survives and
     * the recursive NodeTraverser must never meet. Generation discipline is
     * pinned by DEEP_CHAIN_FIXTURE_SHA256.
     */
    private static function deepChainFixture(): string
    {
        return "<?php\n" . str_repeat('if($x){', 2000) . 'echo 1;' . str_repeat('}', 2000) . "\n";
    }

    private const DEEP_CHAIN_FIXTURE_SHA256 = '7c7b77a1cc4c7f15cc64a79d5da66f3cf0a08e5c0c3c09efe7e6975193f1cc96';

    private function specimenNodes(): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php
        function f() { for ($i = 0; $i < 9; $i++) { echo $i; } }
        class C { public function m() { while (true) { if ($x) { break; } } } }
        $cl = function () { try { echo 1; } catch (E) { echo 2; } };
        $ar = fn() => match (1) { default => 2 };
        do { echo 1; } while (false);
        foreach ($xs as $x) { echo $x; }
        sw: switch ($s) { case 1: break 2; }
        PHP) ?? [];
        $nodes = [];
        $finder = new \PhpParser\NodeFinder();
        foreach ([
            Stmt\Function_::class, Stmt\ClassMethod::class, \PhpParser\Node\Expr\Closure::class, \PhpParser\Node\Expr\ArrowFunction::class,
            Stmt\If_::class, Stmt\For_::class, Stmt\Foreach_::class, Stmt\While_::class, Stmt\Do_::class,
            Stmt\TryCatch::class, Stmt\Switch_::class, \PhpParser\Node\Expr\Match_::class,
        ] as $class) {
            $found = $finder->find($ast, static fn (\PhpParser\Node $n): bool => $n instanceof $class);
            $this->assertNotEmpty($found, "specimen code must contain {$class}");
            $nodes[] = $found[0];
        }
        // A wrapped block (the script fold's shape) must classify to null.
        $nodes[] = new Stmt\Block([$ast[1]]);
        return $nodes;
    }

    /**
     * @param list<string> $allowedKinds
     * @return list<\Phpdup\Extraction\Block>
     */
    private function extract(string $code, array $allowedKinds = []): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        return (new BlockExtractor(minSize: 1, maxSize: 2000, allowedKinds: $allowedKinds))
            ->extract('virtual.php', $ast);
    }
}
