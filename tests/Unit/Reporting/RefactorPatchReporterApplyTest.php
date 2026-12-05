<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Util\LineRange;

/**
 * output-S04 (php-dup-finder-output-004, -007) — the UNSAFE gate legs the
 * ruled arm added, and the memberHint honesty law.
 *
 * The gate seats: 'return' joins UNSAFE_REASONS but ONLY answers to a
 * statement-region root (a declaration's body returns through its own
 * signature and the S46 clone keeps that contract — the whole function/
 * method family must keep flowing through the gate exactly as before, and
 * the nested-declaration scoping proves it); the byref roster gains the
 * AssignRef and by-ref-array-item legs the once-008 AST scan left open for
 * EVERY family. The hint seats: each member now reads the rewrite apply
 * actually lands (region → call statement, match → in-place expression,
 * void declaration → body without its return), and a member apply refuses
 * (closure/arrow) is told so — the old posture printed
 * "replace body with: return ..." over all of them, the body-replacement
 * lie acceptance 3 names.
 *
 * Byte-pins here are operator-facing text (patch hints and the
 * apply-summary `Skipped:` spine): a moved expectation is a disclosed
 * re-pin, never a silent edit.
 */
final class RefactorPatchReporterApplyTest extends TestCase
{
    /** @var list<string> scratch dirs removed in tearDown */
    private array $scratch = [];

    protected function tearDown(): void
    {
        foreach ($this->scratch as $dir) {
            self::rrmdir($dir);
        }
        $this->scratch = [];
    }

    // ── acceptance 4: the 'return' leg, region-scoped ─────────────────────

    public function testARegionThatReturnsIsRefusedByTheReturnReason(): void
    {
        // The finding's shape: the hoisted `return` hands control and a
        // value to the enclosing scope; the wrapped call statement at the
        // member site swallows both, yet the pre-S04 gate waved it through
        // and the summary counted it Applied.
        $patch = $this->patchFor("<?php\nif (getenv('X')) {\n    return 1;\n}", 'if');
        $this->assertStringContainsString('*** MANUAL REVIEW REQUIRED ***', $patch);
        $this->assertStringContainsString(
            'member hoists a return (the wrapped call cannot exit the enclosing scope)',
            $patch,
        );
    }

    public function testAReturnNestedInADeclarationInsideTheRegionIsNotTheRegionsReturn(): void
    {
        // Scoping control for the return leg: the `return 5` answers the
        // nested function declaration, not the region — hoisting leaves it
        // exactly where it was, so no refusal.
        $patch = $this->patchFor(
            "<?php\nif (getenv('X')) {\n    function inner_h() { return 5; }\n}",
            'if',
        );
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    public function testTheFunctionFamilyStillFlowsWithReturnsInsideItsBody(): void
    {
        // Non-revert pin (the whole function/method family): a declaration
        // member's body returns THROUGH its signature; the : mixed delegate
        // keeps that value. The 'return' leg must never fire here.
        $patch = $this->patchFor("<?php\nfunction keepA() { return 1; }", 'function');
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
        $this->assertStringNotContainsString('hoists a return', $patch);
    }

    public function testAVoidMethodWhoseDelegatesAreFineStaysClean(): void
    {
        $patch = $this->patchFor(
            "<?php\nclass K { public function run(): void { echo 'x'; } }",
            'method',
        );
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    // ── acceptance 4: the byref roster legs ───────────────────────────────

    public function testAnAssignRefInsideARegionIsRefusedAsByref(): void
    {
        $patch = $this->patchFor("<?php\nif (getenv('X')) {\n    \$a = &\$b;\n}", 'if');
        $this->assertStringContainsString('member uses by-ref binding', $patch);
    }

    public function testAByRefListItemIsRefusedAsByref(): void
    {
        $patch = $this->patchFor("<?php\nif (getenv('X')) {\n    [\$x, &\$y] = \$pair;\n}", 'if');
        $this->assertStringContainsString('member uses by-ref binding', $patch);
    }

    public function testAnAssignRefInADeclarationMemberIsRefusedAsByrefToday(): void
    {
        // The plan's consolidation note: the AssignRef gap was live for the
        // whole function/method family too — the reference write dies in
        // the hoist's parameter copy there exactly as in a region.
        $patch = $this->patchFor("<?php\nfunction refA() { \$m['k'] = &\$v; return 1; }", 'function');
        $this->assertStringContainsString('member uses by-ref binding', $patch);
    }

    public function testAPlainListDestructureIsNotAByrefRisk(): void
    {
        // Control for the ArrayItem leg: by-ref is per-item; an ordinary
        // list must keep flowing (an over-broad flag would poison the
        // gate with false refusals).
        $patch = $this->patchFor("<?php\nif (getenv('X')) {\n    [\$x, \$y] = \$pair;\n}", 'if');
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    public function testAByRefFunctionDeclarationInsideARegionIsRefusedAsByref(): void
    {
        // Pre-existing flat roster leg (Function_->byRef) surviving the
        // S04 walk — the &-returning helper declared in the region would
        // hand its reference through the hoist's copy too.
        $patch = $this->patchFor("<?php\nif (getenv('X')) {\n    function &give() { return \$v; }\n}", 'if');
        $this->assertStringContainsString('member uses by-ref binding', $patch);
    }

    // ── acceptance 1/3: the clean region clears the gate; hints speak reality ──

    public function testACleanStatementRegionPassesTheGate(): void
    {
        $patch = $this->patchFor("<?php\nif (getenv('X')) {\n    echo 'v';\n}", 'if');
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    public function testTheRegionHintSpeaksTheCallStatementNotABodyReturn(): void
    {
        $patch = $this->hintPatch(
            "<?php\nif (getenv('X')) {\n    echo 'v';\n}",
            'if',
            'function regionThing($v): mixed',
        );
        $this->assertStringContainsString(
            '#   replace the if region with the call statement: \Refactored\regionThing(...);',
            $patch,
        );
        $this->assertStringNotContainsString('replace body with', $patch, 'the body-replacement lie is gone for regions');
    }

    public function testTheMatchHintSpeaksTheInPlaceExpressionReplacement(): void
    {
        $patch = $this->hintPatch(
            "<?php\n\$x = match (true) {\n    default => 1,\n};",
            'match',
            'function armsThing($v): mixed',
        );
        $this->assertStringContainsString(
            '#   replace the match expression in place with: \Refactored\armsThing(...)',
            $patch,
        );
        $this->assertStringNotContainsString('replace body with', $patch);
    }

    public function testTheVoidDeclarationHintDropsThePhantomReturn(): void
    {
        $patch = $this->hintPatch(
            "<?php\nclass V { public function m(): void { echo 'x'; } }",
            'method',
            'function m(): void',
        );
        $this->assertStringContainsString('#   replace body with: \Refactored\m(...);', $patch);
        $this->assertStringNotContainsString('replace body with: return', $patch,
            'apply lands a bare call statement in a : void clone — the hint follows the same fact');
    }

    public function testTheNonVoidDeclarationHintKeepsTheM4Bytes(): void
    {
        // Non-revert pin: the function-family hint row is byte-identical
        // to the pre-S04 text (the guidanceNames family pins read it).
        $patch = $this->hintPatch(
            "<?php\nfunction plainFn() { return 1; }",
            'function',
            'function plainFn($v): mixed',
        );
        $this->assertStringContainsString('#   replace body with: return \Refactored\plainFn(...);', $patch);
    }

    public function testTheClosureMemberHintNamesTheRefusalInsteadOfARewrite(): void
    {
        $patch = $this->hintPatch(
            "<?php\n\$c = function () { echo 'x'; };",
            'closure',
            'function closureThing($v): mixed',
        );
        $this->assertStringContainsString(
            '#   apply refused: a closure member has no declaration to delegate through',
            $patch,
        );
        $this->assertStringNotContainsString('replace body with', $patch);
    }

    // ── acceptance 2: the gone-invariant on the summary emission path ──────

    public function testTheApplySummaryCarriesTheNamedVerdictNeverTheParserFault(): void
    {
        // The f56/S108 spine: a region apply that cannot land speaks a
        // named refusal row; the raw php-parser sentence must not stand
        // anywhere in the summary (the pre-wrapper era printed exactly
        // that sentence through the generic error catch).
        $cluster = $this->clusterFrom(
            "<?php\nif (getenv('X')) {\n    return 1;\n}",
            'if',
        );
        // F1b iterates only multi-member clusters — give it a real pair.
        $first = $cluster->members[0];
        $cluster->members[] = new Block(
            file: $first->file, range: $first->range, kind: $first->kind,
            namespace: null, class: null, name: null, ast: $first->ast,
        );
        $report = new Report(
            files: 1, blocks: 1, parseErrors: 0, clusters: [$cluster], config: Config::defaults([]),
        );
        $dir = $this->scratchDir();
        $out = $dir . '/apply';
        $r = new RefactorPatchReporter(new SourceTextStore([$dir]));
        $r->writeTo($report, $out, apply: true, dryRun: false);

        $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        $this->assertStringContainsString('# Applied: 0 clusters', $summary);
        $this->assertStringContainsString(
            ': member hoists a return (the wrapped call cannot exit the enclosing scope)',
            $summary,
        );
        $this->assertStringNotContainsString('Trying to replace', $summary,
            'the php-parser sentence never reaches an apply-summary line');
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** Patch for a one-member cluster whose AST the extractor left loaded. */
    private function patchFor(string $code, string $kind): string
    {
        $cluster = $this->clusterFrom($code, $kind);
        return (new RefactorPatchReporter())->buildPatch($cluster, null, new SourceTextStore([$this->dirOf($cluster)]));
    }

    /** Patch for a one-member cluster with a signature (hints render). */
    private function hintPatch(string $code, string $kind, string $signature): string
    {
        $cluster = $this->clusterFrom($code, $kind);
        $cluster->signature = $signature;
        return (new RefactorPatchReporter())->buildPatch($cluster, null, new SourceTextStore([$this->dirOf($cluster)]));
    }

    private function clusterFrom(string $code, string $kind): Cluster
    {
        [$dir, $file] = $this->write('s04-' . substr(md5($code . $kind), 0, 8) . '.php', $code);
        $node = (new NodeFinder())->findFirst(
            (new AstParser())->parseCode($code) ?? [],
            static fn (Node $n): bool => self::kindOf($n) === $kind,
        );
        $this->assertInstanceOf(Node::class, $node, "fixture: no {$kind} node in the code");
        $member = new Block(
            file: $file,
            range: new LineRange($node->getStartLine(), $node->getEndLine()),
            kind: $kind,
            namespace: null,
            class: null,
            name: null,
            ast: $node,
        );
        return new Cluster('S04', [$member], 1.0, false);
    }

    private static function kindOf(Node $n): ?string
    {
        return match (true) {
            $n instanceof Node\Stmt\Function_  => 'function',
            $n instanceof Node\Stmt\ClassMethod => 'method',
            $n instanceof Node\Expr\Closure     => 'closure',
            $n instanceof Node\Stmt\If_         => 'if',
            $n instanceof Node\Expr\Match_      => 'match',
            default                             => null,
        };
    }

    /** @return array{0:string,1:string} */
    private function write(string $name, string $code): array
    {
        $dir = $this->scratchDir();
        $file = $dir . '/' . $name;
        file_put_contents($file, $code);
        return [$dir, $file];
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s04-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $this->scratch[] = $dir;
        return $dir;
    }

    private function dirOf(Cluster $cluster): string
    {
        return dirname($cluster->members[0]->file);
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @chmod($path, 0o644);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
