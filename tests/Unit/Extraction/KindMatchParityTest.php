<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Extraction;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockAstLoader;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Extraction\BlockVisitor;
use Phpdup\Extraction\KindMatch;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * E-32 (php-dup-finder-once-063): the kind→AST-node predicate was
 * hand-forked five times and the 'class' arm had ALREADY drifted out of
 * two copies (ApplyExtractor's collector table and RefactorPatch-
 * Reporter's gate + index screen answered a named ClassLike false
 * while BlockAstLoader answered it true — latent, door-guarded, but a
 * fork the next kind addition would silently widen). KindMatch is now
 * the single truth table; this belt drives EVERY consult path —
 * 1. KindMatch::matches()/kindOf() itself,
 * 2. BlockAstLoader::matchesKind() (relocation classifier, reflection),
 * 3. BlockVisitor::classifyKind() (the mint, reflection; the never-
 *    implicit 'class' roster gate stays a mint-side policy and is
 *    pinned separately),
 * 4. ApplyExtractor::findNodeInStmts() (member collector, reflection —
 *    the located node IS the leg's verdict),
 * 5. RefactorPatchReporter::nodeMatchesKind()/nodeIsMember()/
 *    nodeIsCandidateKind() (verification gate + one-traversal index
 *    screen, reflection)
 * — over one shared sample matrix and asserts they agree arm-for-arm.
 *
 * Fail-open record: run against the PRE-FIX leg shapes (old src/ + this
 * file + KindMatch) the class-kind rows reddened on legs 4 and 5 — the
 * drifted copies located nothing for the named ClassLike samples. The
 * scratch proof (git archive of the pre-fix tip + this belt) reported
 * exactly those failures; after the swap every leg reads the one table
 * and the belt is tautologically green while still guarding against a
 * future leg re-forking (add a table, and its row must disagree).
 *
 * The synthetic fold species keep their never-positional posture by
 * law, each pinned originally by ScriptKindTest, WindowClusteringTest,
 * BlockAstLoaderHtmlScriptTest and the fragment/text refusal families:
 * 'script', 'window', 'fragment', 'html_script' and 'text' must answer
 * false on EVERY leg for EVERY sample — including a crafted
 * html_script fold asked about as 'class'-shaped nodes and the real
 * folded-AST wrapper a minted html_script block carries.
 */
final class KindMatchParityTest extends TestCase
{
    /**
     * One construct per relocatable kind, each with a UNIQUE line span
     * (the class-like bodies open across several lines so their member
     * methods, interfaces' decls, etc. never share a span with their
     * enclosing declaration — findNodeInStmts/locateMember match on
     * exact ranges). Parse material only; never executed.
     */
    private const SAMPLE_SOURCE = <<<'PHP'
        <?php
        function e32_function(array $a): int
        {
            return count($a);
        }
        class e32_class
        {
            public function e32_method(): int
            {
                return 1;
            }
        }
        interface e32_interface
        {
            public function e32_decl();
        }
        trait e32_trait
        {
            public function e32_helper(): int
            {
                return 2;
            }
        }
        enum e32_enum: string
        {
            case A = 'a';
        }
        $e32_closure = function (): int
        {
            return 3;
        };
        $e32_arrow = fn (): int => 4;
        if ($e32_arrow) { $e32_sink = 1; }
        for ($e32_i = 0; $e32_i < 1; $e32_i++) { $e32_sink = 1; }
        foreach ($e32_arrow as $e32_v) { $e32_sink = 1; }
        while ($e32_sink) { $e32_sink = 1; }
        do { $e32_sink = 1; } while ($e32_sink);
        try { $e32_sink = 1; } catch (\Throwable $e32_e) { $e32_sink = 2; }
        switch ($e32_sink) { case 1: break; }
        $e32_matched = match ($e32_sink) { default => 0 };
        $e32_anon = new class { };
        PHP;

    /** kind => [node class, predicate: which instance to serve as the sample] */
    private const SAMPLE_KINDS = [
        'function' => Node\Stmt\Function_::class,
        'method' => Node\Stmt\ClassMethod::class,
        'closure' => Node\Expr\Closure::class,
        'arrow' => Node\Expr\ArrowFunction::class,
        'if' => Node\Stmt\If_::class,
        'for' => Node\Stmt\For_::class,
        'foreach' => Node\Stmt\Foreach_::class,
        'while' => Node\Stmt\While_::class,
        'do' => Node\Stmt\Do_::class,
        'try' => Node\Stmt\TryCatch::class,
        'switch' => Node\Stmt\Switch_::class,
        'match' => Node\Expr\Match_::class,
    ];

    /** Synthetic species that must never positionally match anything. */
    private const SYNTHETIC_KINDS = ['script', 'window', 'fragment', 'html_script', 'text'];

    /** @var list<Node\Stmt> */
    private array $stmts;

    private string $dir;

    protected function setUp(): void
    {
        $this->stmts = (new ParserFactory())
            ->createForNewestSupportedVersion()
            ->parse(self::SAMPLE_SOURCE) ?? [];
        self::assertNotSame([], $this->stmts, 'sample must parse');
        $this->dir = sys_get_temp_dir() . '/t-e32-parity-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    // ── roster parity (leg 1 vs leg 2's constant view) ─────────────────

    public function testLoaderRosterIsTheKindMatchRoster(): void
    {
        $candidates = (new \ReflectionClass(BlockAstLoader::class))->getConstant('CANDIDATE_KINDS');
        self::assertIsArray($candidates);
        self::assertSame(
            KindMatch::RELOCATABLE_KINDS,
            $candidates,
            'the loader roster is the table roster — one source (E-32)',
        );
    }

    // ── every relocatable kind answers on every leg ────────────────────

    public function testEveryRelocatableKindServesItsSampleOnEveryLeg(): void
    {
        // The 'class' arm with three named-ClassLike shapes: the loader/
        // mint legs carried it, the two apply/patch-copy legs had
        // drifted WITHOUT it — these rows are the fail-open proof.
        $samples = self::SAMPLE_KINDS + [
            'class' => Node\Stmt\Class_::class,
        ];
        foreach ($samples as $kind => $class) {
            $node = $this->sample($class);
            self::assertTrue(KindMatch::matches($node, $kind), "table: $kind");
            self::assertSame($kind, KindMatch::kindOf($node), "inverse: $kind");
            self::assertTrue($this->loaderLeg($node, $kind), "loader: $kind");
            self::assertTrue($this->reporterGateLeg($node, $kind), "reporter gate: $kind");
            self::assertTrue($this->applyLocateLeg($node, $kind) !== null, "apply locate: $kind");
            self::assertTrue($this->reporterMemberLeg($node, $kind), "reporter member: $kind");
            self::assertTrue($this->reporterScreenLeg($node), "reporter screen: $kind");
            self::assertSame($kind, $this->mintLeg($node, [BlockExtractor::CLASS_KIND]), "mint (class roster): $kind");
        }
    }

    public function testInterfaceAndTraitAndEnumServeTheClassArm(): void
    {
        // The 'class' arm is ClassLike-shaped, not Class_-shaped — every
        // named ClassLike serves it on every leg (the truth table says
        // ClassLike && name !== null; the drifted copies agreed by
        // absence ONLY for kind 'class' lookups, so pin the union here).
        foreach ([Node\Stmt\Interface_::class, Node\Stmt\Trait_::class, Node\Stmt\Enum_::class] as $class) {
            $node = $this->sample($class);
            self::assertTrue(KindMatch::matches($node, 'class'), $class);
            self::assertTrue($this->loaderLeg($node, 'class'), $class);
            self::assertTrue($this->reporterGateLeg($node, 'class'), $class);
            self::assertTrue($this->applyLocateLeg($node, 'class') !== null, $class);
            self::assertTrue($this->reporterMemberLeg($node, 'class'), $class);
            self::assertTrue($this->reporterScreenLeg($node), $class);
        }
    }

    // ── the mint's never-implicit gate stays at the mint ───────────────

    public function testClassArmIsMintedOnlyUnderAnExplicitRoster(): void
    {
        $named = $this->sample(Node\Stmt\Class_::class);
        // Empty roster = implicit defaults: class is never minted even
        // though the PREDICATE (and the other legs) say class/true.
        self::assertNull($this->mintLeg($named, []), 'the never-implicit gate is mint-side policy, not table semantics');
        self::assertTrue(KindMatch::matches($named, 'class'), 'the table itself says true');
        // The statement kinds are NOT roster-gated at the mint side.
        self::assertSame('if', $this->mintLeg($this->sample(Node\Stmt\If_::class), []));
    }

    public function testAnonymousClassServesNothingOnAnyLeg(): void
    {
        $finder = new NodeFinder();
        $anon = null;
        foreach ($finder->find($this->stmts, static fn (Node $n): bool => $n instanceof Node\Stmt\Class_ && $n->name === null) as $node) {
            $anon = $node;
        }
        self::assertNotNull($anon, 'sample must carry an anonymous class');
        foreach (KindMatch::RELOCATABLE_KINDS as $kind) {
            self::assertFalse(KindMatch::matches($anon, $kind), "table: anon x $kind");
            self::assertFalse($this->loaderLeg($anon, $kind), "loader: anon x $kind");
            self::assertFalse($this->reporterGateLeg($anon, $kind), "gate: anon x $kind");
            self::assertNull($this->applyLocateLeg($anon, $kind), "apply: anon x $kind");
            self::assertFalse($this->reporterMemberLeg($anon, $kind), "member: anon x $kind");
        }
        self::assertNull(KindMatch::kindOf($anon));
        self::assertFalse($this->reporterScreenLeg($anon), 'the index screen rides the inverse: anon never buckets');
        self::assertNull($this->mintLeg($anon, [BlockExtractor::CLASS_KIND]));
    }

    // ── arm disjointness ────────────────────────────────────────────────

    public function testArmsAreDisjointEveryOtherKindIsFalseOnEveryLeg(): void
    {
        $own = self::SAMPLE_KINDS + ['class' => Node\Stmt\Class_::class];
        foreach ($own as $mine => $class) {
            $node = $this->sample($class);
            foreach (KindMatch::RELOCATABLE_KINDS as $kind) {
                if ($kind === $mine) {
                    continue;
                }
                self::assertFalse(KindMatch::matches($node, $kind), "table: $mine x $kind");
                self::assertFalse($this->loaderLeg($node, $kind), "loader: $mine x $kind");
                self::assertFalse($this->reporterGateLeg($node, $kind), "gate: $mine x $kind");
                self::assertNull($this->applyLocateLeg($node, $kind), "apply: $mine x $kind");
                self::assertFalse($this->reporterMemberLeg($node, $kind), "member: $mine x $kind");
            }
        }
    }

    // ── synthetic species never match positionally, on any leg ─────────

    public function testSyntheticFoldSpeciesNeverMatchPositionallyOnAnyLeg(): void
    {
        $samples = [];
        foreach (self::SAMPLE_KINDS as $class) {
            $samples[] = $class;
        }
        $samples[] = Node\Stmt\Class_::class;
        $samples[] = Node\Stmt\Interface_::class;
        foreach ($samples as $class) {
            $node = $this->sample($class);
            foreach (self::SYNTHETIC_KINDS as $kind) {
                self::assertFalse(KindMatch::matches($node, $kind), "table: $kind x $class");
                self::assertFalse($this->loaderLeg($node, $kind), "loader: $kind x $class");
                self::assertFalse($this->reporterGateLeg($node, $kind), "gate: $kind x $class");
                self::assertNull($this->applyLocateLeg($node, $kind), "apply: $kind x $class");
                self::assertFalse($this->reporterMemberLeg($node, $kind), "member: $kind x $class");
            }
        }
    }

    public function testRealHtmlScriptFoldRidesItsOwnArmNotTheTable(): void
    {
        // A genuinely minted html_script block: its kind is synthetic,
        // its AST is a wrapper Stmt\Block — neither the table nor any
        // locator may claim it positionally (the dedicated re-derive
        // arm of BlockAstLoader is its ONLY serving surface, pinned by
        // BlockAstLoaderHtmlScriptTest).
        $path = $this->dir . '/e32-template.phtml';
        file_put_contents(
            $path,
            "<div id='shell'>\n<script>\nvar a = 1;\n"
            . "<?php \$mid = go(1, 2, 3); ?>\n"
            . "var b = 2;\n</script>\n</div>\n",
        );
        $stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse(file_get_contents($path));
        self::assertIsArray($stmts);
        $folds = array_values(array_filter(
            (new BlockExtractor(1, 100000, [BlockExtractor::HTML_SCRIPT_KIND]))->extract($path, $stmts),
            static fn (Block $b): bool => $b->kind === BlockExtractor::HTML_SCRIPT_KIND,
        ));
        self::assertNotSame([], $folds, 'fixture must mint an html_script fold');
        $fold = $folds[0];
        self::assertSame(BlockExtractor::HTML_SCRIPT_KIND, $fold->kind);
        $foldAst = $fold->ast;
        if (!$foldAst instanceof Node) {
            self::markTestSkipped('minted fold carries its AST by construction');
        }
        foreach (self::SYNTHETIC_KINDS as $kind) {
            self::assertFalse(KindMatch::matches($foldAst, $kind), 'fold wrapper matches no synthetic kind');
            self::assertFalse($this->loaderLeg($foldAst, $kind), "loader leg refuses the fold as $kind");
        }
        foreach (KindMatch::RELOCATABLE_KINDS as $kind) {
            self::assertFalse(KindMatch::matches($foldAst, $kind), 'fold wrapper matches no relocatable kind');
            self::assertFalse($this->loaderLeg($foldAst, $kind), "loader leg never positionally serves the fold as $kind");
            self::assertFalse($this->reporterGateLeg($foldAst, $kind), "gate never serves the fold as $kind");
        }
        // The fold's OWN kind through the apply/patch locator legs — the
        // drifted copies previously mis-handled every class-shaped
        // lookup, so pin both the fold and the class crossing here.
        self::assertNull($this->applyLocateLeg($foldAst, BlockExtractor::HTML_SCRIPT_KIND));
        self::assertFalse($this->reporterMemberLeg($foldAst, BlockExtractor::HTML_SCRIPT_KIND));
        self::assertFalse($this->reporterMemberLeg($foldAst, 'class'));
        self::assertFalse($this->reporterScreenLeg($foldAst), 'the fold never enters the candidate index');
    }

    public function testLoaderKindProbeMatchesItsTableForUnknownKindStrings(): void
    {
        // Any kind string outside the roster — future, typo, or the
        // synthetic names carried as literals — defaults false on every
        // leg (the posture every synthetic-species pin rests on).
        $node = $this->sample(Node\Stmt\If_::class);
        foreach (['', 'iffy', 'SCRIPT', BlockExtractor::WINDOW_KIND] as $kind) {
            self::assertFalse(KindMatch::matches($node, $kind), "table: $kind");
            self::assertFalse($this->loaderLeg($node, $kind), "loader: $kind");
            self::assertFalse($this->reporterGateLeg($node, $kind), "gate: $kind");
        }
    }

    // ── leg drivers (each reaches the production venue by reflection) ──

    /** @param class-string<Node> $class */
    private function sample(string $class): Node
    {
        $found = (new NodeFinder())->findFirst($this->stmts, static fn (Node $n): bool => $n instanceof $class);
        self::assertNotNull($found, "sample source must contain a $class");
        return $found;
    }

    private function memberFor(Node $node, string $kind): Block
    {
        // name=null keeps the belt on the PREDICATE (the apply/reporter
        // legs additionally compare declared names for function/method
        // shapes — that is the door-side twin of the mint's name leg,
        // not the kind table under test here).
        return new Block(
            'virtual.php',
            new LineRange($node->getStartLine(), $node->getEndLine()),
            $kind,
            null,
            null,
            null,
            $node,
        );
    }

    private function loaderLeg(Node $node, string $kind): bool
    {
        $leg = new ReflectionMethod(BlockAstLoader::class, 'matchesKind');
        self::assertTrue($leg->isStatic());
        return (bool) $leg->invoke(null, $node, $kind);
    }

    /** @param list<string> $allowedKinds */
    private function mintLeg(Node $node, array $allowedKinds): ?string
    {
        $visitor = new BlockVisitor('virtual.php', 1, 100000, $allowedKinds, static function (): void {});
        $leg = new ReflectionMethod($visitor, 'classifyKind');
        return $leg->invoke($visitor, $node);
    }

    private function applyLocateLeg(Node $node, string $kind): ?Node
    {
        $leg = new ReflectionMethod(ApplyExtractor::class, 'findNodeInStmts');
        return $leg->invoke(new ApplyExtractor(), $this->stmts, $this->memberFor($node, $kind));
    }

    private function reporterGateLeg(Node $node, string $kind): bool
    {
        $leg = new ReflectionMethod(RefactorPatchReporter::class, 'nodeMatchesKind');
        self::assertTrue($leg->isStatic());
        return (bool) $leg->invoke(null, $node, $kind);
    }

    private function reporterMemberLeg(Node $node, string $kind): bool
    {
        $leg = new ReflectionMethod(RefactorPatchReporter::class, 'nodeIsMember');
        return (bool) $leg->invoke(new RefactorPatchReporter(), $node, $this->memberFor($node, $kind));
    }

    private function reporterScreenLeg(Node $node): bool
    {
        $leg = new ReflectionMethod(RefactorPatchReporter::class, 'nodeIsCandidateKind');
        self::assertTrue($leg->isStatic());
        return (bool) $leg->invoke(null, $node);
    }
}
