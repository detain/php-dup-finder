<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Util\LineRange;
use Phpdup\Parsing\AstParser;
use Phpdup\Normalization\Normalizer;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Refactor\FreeVariableApplyRefusal;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\OptionalBlockApplyRefusal;
use Phpdup\Refactor\PlacementMiss;
use Phpdup\Refactor\SignatureBuilder;
use Phpdup\Refactor\ThisContextApplyRefusal;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Reporting\RefactorTestReporter;
use Phpdup\Reporting\WritesReportFile;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;

final class ApplyExtractorTest extends TestCase
{
    public function testApplyWithNullGeneralizedAstReturnsEarly(): void
    {
        $cluster = new Cluster('c1', [new Block('f.php', new LineRange(1, 1), 'function', null, null, 'fn', new Node\Stmt\Nop())], 1.0, false);
        $cluster->generalizedAst = null;
        $cluster->signature = 'function test(): mixed';

        $extractor = new ApplyExtractor();
        // once-S98 (QA-L3): was @mkdir + never cleaned; now tracked.
        $tmpDir = $this->makeScratchDir('phpdup_apply_test_');

        $extractor->apply($cluster, $tmpDir);

        $this->assertFileDoesNotExist($tmpDir . '/Refactored/c1.php');
    }

    public function testApplyWithSingleMemberReturnsEarly(): void
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode('<?php function test($x) { return $x; }');
        $extracted = (new BlockExtractor(minSize: 1))->extract('test.php', $stmts);

        $cluster = new Cluster('c1', [$extracted[0]], 1.0, false);
        $cluster->generalizedAst = $extracted[0]->ast;
        $cluster->signature = 'function test($x): mixed';
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'expr', 'name']];

        $extractor = new ApplyExtractor();
        // once-S98 (QA-L3): was @mkdir + never cleaned; now tracked.
        $tmpDir = $this->makeScratchDir('phpdup_apply_test_');

        $extractor->apply($cluster, $tmpDir);

        $this->assertFileDoesNotExist($tmpDir . '/Refactored/c1.php');
    }

    public function testApplyWithEmptyHolePathsReturnsEarly(): void
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode('<?php function test($x) { return $x; }');
        $extracted = (new BlockExtractor(minSize: 1))->extract('test.php', $stmts);

        $block1 = $extracted[0];
        $block2 = new Block('test2.php', new LineRange(1, 1), 'function', null, null, 'test', clone $block1->ast);

        $cluster = new Cluster('c1', [$block1, $block2], 0.9, false);
        $cluster->generalizedAst = $block1->ast;
        $cluster->signature = 'function test($x): mixed';
        $cluster->holePaths = [];

        $extractor = new ApplyExtractor();
        // once-S98 (QA-L3): was @mkdir + never cleaned; now tracked.
        $tmpDir = $this->makeScratchDir('phpdup_apply_test_');

        $extractor->apply($cluster, $tmpDir);

        $this->assertFileDoesNotExist($tmpDir . '/Refactored/c1.php');
    }

    public function testExtractFunctionNameFromSignature(): void
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];

        foreach (['function notifyHigh($u, $s) { }', 'function notifyMid($u, $s) { }'] as $i => $code) {
            $stmts = $parser->parseCode('<?php ' . $code);
            $extracted = $extractor->extract("test{$i}.php", $stmts);
            $blocks[] = $extracted[0];
        }

        $cluster = new Cluster('TEST', $blocks, 0.8, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->signature = "function notifyByThreshold(\n    mixed \$threshold,\n): mixed";
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'expr', 'name']];

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $ext = new ApplyExtractor();

        $refl = new \ReflectionMethod($ext, 'extractFunctionName');
        $name = $refl->invoke($ext, $cluster->signature);

        $this->assertSame('notifyByThreshold', $name);
    }

    public function testExtractParametersFromSignature(): void
    {
        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'extractParameters');

        $params = $refl->invoke($ext, "function notify(\n    int \$threshold,\n    string \$value,\n): mixed");
        $this->assertSame('int $threshold, string $value,', $params);

        $params2 = $refl->invoke($ext, "function simple(\$x): mixed");
        $this->assertSame('$x', $params2);
    }

    public function testBuildFunctionFileGeneratesValidPhp(): void
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];

        foreach (['function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }', 'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }'] as $i => $code) {
            $stmts = $parser->parseCode('<?php ' . $code);
            $extracted = $extractor->extract("test{$i}.php", $stmts);
            $blocks[] = $extracted[0];
        }

        $cluster = new Cluster('TEST', $blocks, 0.8, false);
        (new AntiUnifier())->unify($cluster);
        $cluster->signature = "function notifyByThreshold(\n    int \$threshold,\n): mixed";

        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'buildFunctionFile');

        $modifiedAst = $cluster->generalizedAst;
        $content = $refl->invoke($ext, 'notifyByThreshold', $modifiedAst, $cluster);

        $this->assertStringContainsString('<?php', $content);
        $this->assertStringContainsString('declare(strict_types=1);', $content);
        $this->assertStringContainsString('namespace Refactored;', $content);
        $this->assertStringContainsString('function notifyByThreshold(', $content);
        $this->assertStringContainsString('Auto-generated abstraction', $content);
        $this->assertStringContainsString('REVIEW BEFORE MERGE', $content);
        // output-001 (O-01): these members fall off their end (no return in
        // either body), so the artifact's contract is kept by the shipped
        // tail — the generated body provably ends in `return null;`.
        $this->assertMatchesRegularExpression('/\n    return null;\n\}\n$/', $content,
            'the `: mixed` artifact never falls off its own end');

        $tmpFile = sys_get_temp_dir() . '/phpdup_test_fn_' . uniqid() . '.php';
        file_put_contents($tmpFile, $content);
        $output = shell_exec("php -l " . escapeshellarg($tmpFile) . " 2>&1");
        $this->assertStringContainsString('No syntax errors', $output);
        unlink($tmpFile);
    }

    /**
     * Fixture for the O-06 belt: one cluster (two real member blocks + a
     * generalised AST + a holePaths shape) whose id and signature the
     * caller controls, built the way testBuildFunctionFileGeneratesValidPhp
     * builds it — everything the docblock sink interpolates.
     */
    private function docblockCluster(string $id, ?string $signature = null): Cluster
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];
        foreach (['function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }', 'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }'] as $i => $code) {
            $stmts = $parser->parseCode('<?php ' . $code);
            $extracted = $extractor->extract("test{$i}.php", $stmts);
            $blocks[] = $extracted[0];
        }

        $cluster = new Cluster($id, $blocks, 0.8, false);
        (new AntiUnifier())->unify($cluster);
        $cluster->signature = $signature ?? 'function notifyByThreshold(int $threshold): mixed';
        return $cluster;
    }

    /**
     * The O-06 acceptance shape: emitted content written to a /tmp file,
     * `php -l`-checked, and EXECUTED — a POPPED marker printed by the run
     * is the finding's own host-verified proof made permanent.
     *
     * @return string the executed artifact's stdout
     */
    private function lintAndRun(string $content): string
    {
        $tmpFile = sys_get_temp_dir() . '/phpdup_o06_' . uniqid('', true) . '.php';
        file_put_contents($tmpFile, $content);
        $lint = (string) shell_exec('php -l ' . escapeshellarg($tmpFile) . ' 2>&1');
        $this->assertStringContainsString('No syntax errors', $lint,
            'the emitted artifact must parse even with a hostile value interpolated');
        $run = (string) shell_exec('php ' . escapeshellarg($tmpFile) . ' 2>&1');
        unlink($tmpFile);
        return $run;
    }

    /**
     * O-06 (php-dup-finder-output-006 / -078): a `*\/`-bearing cluster id
     * interpolated into the emitted `/** … *\/` used to CLOSE the docblock
     * mid-line — `echo 'POPPED';` became top-level code and BOTH reparse
     * backstops stayed green (an escaped docblock still parses). The sink
     * now splits every comment-boundary pair with a space, so the artifact
     * carries exactly one docblock before its first `function` and the
     * run of the emitted file prints nothing.
     */
    public function testArtifactDocblockNeutralisesCommentBoundaryInjectionFromClusterId(): void
    {
        $cluster = $this->docblockCluster("*/ echo 'POPPED'; /*");

        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'buildFunctionFile');
        $content = $refl->invoke($ext, 'notifyByThreshold', $cluster->generalizedAst, $cluster);

        // The finding's proof: this string, raw-interpolated, escaped the
        // comment. It must not survive the sink.
        $this->assertStringNotContainsString("*/ echo 'POPPED'", $content);
        // Neutralised but VISIBLE: the operator can still read what rode in.
        $this->assertStringContainsString(" * Auto-generated abstraction for phpdup cluster * /  echo 'POPPED'; / * .", $content);

        // Exactly one docblock before the first `function`: one opener,
        // one closer. (The prettyPrinted member body carries no comments,
        // and a comment can never START one — see the belt below.)
        $head = substr($content, 0, (int) strpos($content, "\nfunction "));
        $this->assertSame(1, substr_count($head, '/*'), 'one comment opener before the first function');
        $this->assertSame(1, substr_count($head, '*/'), 'one comment closer before the first function');

        $this->assertSame('', $this->lintAndRun($content), 'no POPPED execution through the docblock sink');
    }

    /**
     * O-06: the signature arm is the SAME door — and the wider attack
     * surface the finding names: signature is public-mutable, enriched
     * over the worker wire (RefactorStage) and ClusterCache round-trips
     * it with no shape screen. A `*\/`-bearing signature must not escape
     * the docblock either; the clean declaration line below it is what
     * extractParameters legitimately projected (the hostile tail sits
     * AFTER the closing `):` so it never reaches the code position).
     */
    public function testArtifactDocblockNeutralisesCommentBoundaryInjectionFromSignature(): void
    {
        $hostile = "function notifyByThreshold(int \$threshold): mixed" . " */ echo 'POPPED2'; /*";
        $cluster = $this->docblockCluster('F0123456789abcde', $hostile);

        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'buildFunctionFile');
        $content = $refl->invoke($ext, 'notifyByThreshold', $cluster->generalizedAst, $cluster);

        $this->assertStringNotContainsString("*/ echo 'POPPED2'", $content);
        $this->assertStringContainsString(
            ' * Original signature: function notifyByThreshold(int $threshold): mixed * /  echo ' . "'POPPED2'; / * ",
            $content,
        );
        // The declaration kept its clean projection.
        $this->assertStringContainsString("function notifyByThreshold(int \$threshold): mixed\n{", $content);

        $head = substr($content, 0, (int) strpos($content, "\nfunction "));
        $this->assertSame(1, substr_count($head, '/*'));
        $this->assertSame(1, substr_count($head, '*/'));

        $this->assertSame('', $this->lintAndRun($content), 'no POPPED2 execution through the signature arm');
    }

    /**
     * O-06, clean posture: shipped ('F' + hex) ids and synthesised
     * signatures pass the sink BYTE-IDENTICAL — the projection is visible
     * to the operator only on hostile values. These are the exact
     * template lines the pre-fix file emitted; they must not move.
     */
    public function testArtifactDocblockKeepsCleanValuesByteIdentical(): void
    {
        $cluster = $this->docblockCluster('F0123456789abcde');

        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'buildFunctionFile');
        $content = $refl->invoke($ext, 'notifyByThreshold', $cluster->generalizedAst, $cluster);

        $this->assertStringContainsString(' * Auto-generated abstraction for phpdup cluster F0123456789abcde.', $content);
        $this->assertStringContainsString(' * Original signature: function notifyByThreshold(int $threshold): mixed', $content);
        $head = substr($content, 0, (int) strpos($content, "\nfunction "));
        $this->assertSame(1, substr_count($head, '/*'));
        $this->assertSame(1, substr_count($head, '*/'));
    }

    /**
     * O-06 rider leg (php-dup-finder-once-078): RefactorPatchReporter's
     * `+ * … cluster {$id}` preview line is the dry-run projection of the
     * apply artifact — defuseFormula never guards comment bytes, so the
     * same escape rode into the .patch scaffold's file body. The leg now
     * routes through the ONE venue; the reconstructed `+` payload must
     * parse, carry exactly one docblock, and run silent.
     */
    public function testPatchReporterPreviewLegIsCommentSafe(): void
    {
        $cluster = new Cluster("*/ echo 'POPPED'; /*", [], 1.0, false);
        $cluster->signature = 'function notifyByThreshold(int $threshold): mixed';

        $patch = (new RefactorPatchReporter())->buildPatch($cluster);

        $this->assertStringContainsString("+ * Auto-generated abstraction for phpdup cluster * /  echo 'POPPED'; / * .", $patch);

        // Reconstruct the proposed file from its `+` payload (skip the
        // hunk line; every payload row starts with `+`).
        $at = (int) strpos($patch, "\n@@");
        $this->assertGreaterThan(0, $at, 'the new-file hunk header is present');
        $after = substr($patch, $at + 1);
        $lines = explode("\n", substr($after, (int) strpos($after, "\n") + 1));
        $file = '';
        foreach ($lines as $line) {
            if (!str_starts_with($line, '+')) {
                break;
            }
            $file .= substr($line, 1) . "\n";
        }
        $head = substr($file, 0, (int) strpos($file, "\nfunction "));
        $this->assertSame(1, substr_count($head, '/*'));
        $this->assertSame(1, substr_count($head, '*/'));
        $this->assertSame('', $this->lintAndRun($file), 'the previewed file cannot run POPPED');
    }

    /**
     * O-06 rider leg (php-dup-finder-once-078): RefactorTestReporter's
     * class-docblock row interpolates the defused id — formula-defused,
     * comment-boundary-unsafe. Same venue, composed AFTER defuseFormula so
     * the quote posture is applied to the ORIGINAL first byte (a
     * substituted `\r`/tab lead would otherwise skip the guard and an
     * id's leading quote is the spreadsheet evidence).
     */
    public function testRefactorTestReporterDocblockLegIsCommentSafe(): void
    {
        $cluster = new Cluster("*/ echo 'POPPED'; /*", [], 1.0, false);
        $src = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringNotContainsString("cluster */ echo 'POPPED'", $src);
        $this->assertStringContainsString(' * Auto-generated by phpdup for cluster * /  echo ' . "'POPPED'; / * .", $src);

        $head = substr($src, 0, (int) strpos($src, 'final class '));
        $this->assertGreaterThan(0, strlen($head));
        $this->assertSame(1, substr_count($head, '/*'), 'the class docblock is the only comment before the class');
        $this->assertSame(1, substr_count($head, '*/'));

        // The generated test file is lint-only (its class body references
        // PHPUnit, absent in a bare `php -l` child, which parse-checks).
        $this->assertStringContainsString('No syntax errors', $this->lintFile($src));

        // Composition order pin: a formula lead on a boundary-bearing id
        // keeps its quote AND loses its escape — defuse adds the `'` on the
        // raw `=` lead, the sweep then splits BOTH trailing pairs.
        $hostile = (new RefactorTestReporter())->buildTest(new Cluster("=*/evil*/", [], 1.0, false));
        $this->assertStringContainsString("for cluster '=* / evil* / .", $hostile);
        $this->assertStringNotContainsString('=*/evil', $hostile);

        // The discriminating half: a \r lead is itself a formula lead —
        // defuse MUST see the original first byte (quote lands) even though
        // the sweep then renders the byte invisible.
        $crLead = (new RefactorTestReporter())->buildTest(new Cluster("\rfoo*/", [], 1.0, false));
        $this->assertStringContainsString("for cluster '" . "\u{FFFD}" . "foo* / .", $crLead);
    }

    /** Lint-only variant of lintAndRun for sources that need absent symbols. */
    private function lintFile(string $content): string
    {
        $tmpFile = sys_get_temp_dir() . '/phpdup_o06_lint_' . uniqid('', true) . '.php';
        file_put_contents($tmpFile, $content);
        $lint = (string) shell_exec('php -l ' . escapeshellarg($tmpFile) . ' 2>&1');
        unlink($tmpFile);
        return $lint;
    }

    /**
     * O-06 venue law, unit level: the sweep can never REFORM a token at a
     * substitution boundary — every boundary is space-padded on BOTH sides
     * of every emitted character pair. This corpus is the adversarial
     * boundary grammar (overlapping pairs, run-ends, run-starts); on every
     * input the output carries neither `*\/` nor `/*`, and a second pass is
     * the identity (idempotence = composing sinks cannot double-split).
     */
    public function testCommentSafeTextNeverReformsABoundaryToken(): void
    {
        $hostile = [
            '', '*', '/', '**', '//', '*/', '/*', '/*/', '/**', '**/', '*//',
            '*/*', '*//*/**', '/**/*/', '*/*/', '/*/*', 'a*/b/*c', '***//',
            "\r", "\n", "\0", "\x1b", "*/\r\n*/*", 'a' . "\x1b" . '/*b',
        ];
        foreach ($hostile as $text) {
            $safe = ApplyExtractor::commentSafeText($text);
            $this->assertStringNotContainsString('*/', $safe, 'reformation through: ' . json_encode($text));
            $this->assertStringNotContainsString('/*', $safe, 'reformation through: ' . json_encode($text));
            $this->assertStringNotContainsString("\r", $safe);
            $this->assertStringNotContainsString("\n", $safe);
            $this->assertStringNotContainsString("\0", $safe);
            $this->assertStringNotContainsString("\x1b", $safe);
            $this->assertSame($safe, ApplyExtractor::commentSafeText($safe), 'idempotent: ' . json_encode($text));
        }
    }

    /**
     * output-001 (O-01) structural law: EVERY statement-reading arm of
     * extractBodyLines ships its lines with the tail `return null;`, so a
     * generated `: mixed` artifact whose member body fell off implicitly no
     * longer fatals "none returned" at EXEC of every rewritten call site.
     * (The execution proofs ride the integration suite: the function arm
     * via ApplyExtractionTest's fall-off fixture, the method arm via its
     * `: void` delegation leg, and the whole chain under ApplyEndToEndTest.)
     */
    public function testExtractBodyLinesTailsEveryStatementArmWithReturnNull(): void
    {
        $parser = new AstParser();
        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'extractBodyLines');

        // Function_ arm, implicit fall-off body — the finding's shape.
        $stmts = $parser->parseCode('<?php function fallOff($x) { echo "R\\n"; }');
        $this->assertInstanceOf(Node\Stmt\Function_::class, $stmts[0]);
        $lines = $refl->invoke($ext, $stmts[0]);
        $this->assertSame('    return null;', end($lines),
            'the function arm lands the tail: the : mixed contract never falls off its end');

        // ClassMethod arm, implicit fall-off body — the same landmine half.
        $stmts = $parser->parseCode('<?php class K { public function m($x) { echo "R\\n"; } }');
        $this->assertInstanceOf(Node\Stmt\Class_::class, $stmts[0]);
        $method = $stmts[0]->getMethod('m');
        $this->assertInstanceOf(Node\Stmt\ClassMethod::class, $method);
        $lines = $refl->invoke($ext, $method);
        $this->assertSame('    return null;', end($lines),
            'the method arm lands the tail too');

        // Function_ arm whose body DOES return: the explicit return rides
        // the body verbatim and the tail follows it — unreachable, legal,
        // and it never duplicates or replaces the member's own exit.
        $stmts = $parser->parseCode('<?php function keeps($x) { return $x + 1; }');
        $lines = $refl->invoke($ext, $stmts[0]);
        $this->assertContains('return $x + 1;', $lines, 'the member return survives verbatim (prettyPrint column)');
        $this->assertSame('    return null;', end($lines), 'the tail rides after the real exits');

        // Empty function body: the legal `// (empty body)` print keeps its
        // tail (pre-O-01 this shape fell off too).
        $stmts = $parser->parseCode('<?php function voided() { }');
        $lines = $refl->invoke($ext, $stmts[0]);
        $this->assertSame(['    // (empty body)', '    return null;'], $lines);

        // Stmt-region arm: the output-S04/S46 cure is unchanged.
        $stmts = $parser->parseCode('<?php if ($x > 0) { echo 1; }');
        $lines = $refl->invoke($ext, $stmts[0]);
        $this->assertSame('if ($x > 0) {', $lines[0]);
        $this->assertSame('    return null;', end($lines),
            'the region arm keeps its only-exit tail');

        // Expr arm: it returns through the wrapped expression — exactly one
        // line, never a second tail after a value-returning print.
        $stmts = $parser->parseCode('<?php $x + 1;');
        $this->assertInstanceOf(Node\Stmt\Expression::class, $stmts[0]);
        $lines = $refl->invoke($ext, $stmts[0]->expr);
        $this->assertSame(['    return $x + 1;'], $lines,
            'the expression arm already lands a value — no doubled tail');
    }

    /**
     * E-33 (php-dup-finder-once-074) synthesis arm: the artifact is ALWAYS
     * declared `: mixed`, and PHP refuses a bare `return;` under any
     * declared return type at COMPILE time ("A function with return type
     * must return a value") — pre-fix the carried guard legs failed the
     * post-write `php -l` gate, rolled the whole window back, and left the
     * family permanently un-appliable at rc=0. extractBodyLines now
     * reconciles every artifact-scope bare return to `return null;` (the
     * value the engine's own message names) before the print.
     */
    public function testExtractBodyLinesReconcilesArtifactScopeBareReturns(): void
    {
        $parser = new AstParser();
        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'extractBodyLines');

        // The finding's shape: guard-leg bare return inside control flow
        // PLUS a trailing bare return — both sit at artifact scope.
        $stmts = $parser->parseCode(
            '<?php function guard($id) { ticket_log($id); if ($id < 0) { refund($id); return; } settle($id); return; }'
        );
        $this->assertInstanceOf(Node\Stmt\Function_::class, $stmts[0]);
        $lines = $refl->invoke($ext, $stmts[0]);

        foreach ($lines as $line) {
            $this->assertNotSame('return;', trim($line),
                'no bare return may ride into the `: mixed` artifact at any column: ' . implode(' | ', $lines));
        }
        $this->assertSame(3, count(array_filter($lines, static fn (string $l): bool => trim($l) === 'return null;')),
            'two reconciled guard exits + the O-01 tail — one venue, both arms');
        $this->assertSame('    return null;', end($lines),
            'the O-01 tail law is untouched by the sweep');
        $this->assertContains('settle($id);', $lines, 'value-free statements ride unchanged');

        // The ClassMethod arm shares the venue.
        $stmts = $parser->parseCode('<?php class K { public function m($x) { if ($x) { return; } work($x); } }');
        $lines = $refl->invoke($ext, $stmts[0]->getMethod('m'));
        foreach ($lines as $line) {
            $this->assertNotSame('return;', trim($line));
        }
        $this->assertSame('    return null;', end($lines));

        // A body whose returns all carry values is untouched by the sweep —
        // reconciliation fires on `expr === null` and nothing else.
        $stmts = $parser->parseCode('<?php function valued($x) { if ($x) { return 1; } return 0; }');
        $lines = $refl->invoke($ext, $stmts[0]);
        $this->assertStringContainsString('return 1;', implode("\n", $lines), 'value returns ride verbatim');
        $this->assertStringNotContainsString('return null;', implode("\n", array_slice($lines, 0, -1)),
            'the sweep mints nothing where no bare return stood (the final line is the O-01 tail)');
    }

    /**
     * E-33 scope law (mirrors regionHoistHazard's 'return' arm): crossing a
     * declaration boundary ends the artifact's reach. A bare return inside
     * a nested closure/function/method body answers THAT scope — legal
     * there whenever the original file compiled — and rides the hoist
     * byte-faithful. Rewriting it would edit code the cluster never
     * generalized.
     */
    public function testBareReturnReconcileNeverCrossesADeclarationBoundary(): void
    {
        $parser = new AstParser();
        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'extractBodyLines');

        $stmts = $parser->parseCode(
            '<?php function outer($x) {'
            . ' $f = function () { return; };'
            . ' $g = fn(): void => print("g");'
            . ' nested();'
            . ' if ($x) { return; }'
            . ' call_user_func($f);'
            . ' }'
        );
        $lines = $refl->invoke($ext, $stmts[0]);
        $body = implode("\n", $lines);

        $this->assertStringContainsString('return;', $body,
            'the nested closure keeps the author\'s own bare return verbatim');
        $this->assertSame(1, substr_count($body, 'return;'),
            'exactly the nested one — every artifact-scope exit was reconciled');
        $this->assertStringContainsString('    return null;', $body,
            'the artifact-scope guard exit rode the reconcile');
    }

    /**
     * E-33 decisive pin: the WHOLE artifact minted for a bare-return family
     * passes the real interpreter's lint. Pre-fix this exact php -l call
     * fataled "A function with return type must return a value" — the
     * compile-time class that made the family permanently un-appliable.
     */
    public function testBuildFunctionFileOfBareReturnFamilyLintsGreen(): void
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];
        foreach ([
            '<?php function guardAlpha($id) { ticket_log($id); if ($id < 0) { refund_order($id, "alpha"); return; } settle_order($id, "alpha"); return; }',
            '<?php function guardBeta($id) { ticket_log($id); if ($id < 0) { refund_order($id, "beta"); return; } settle_order($id, "beta"); return; }',
        ] as $i => $code) {
            $stmts = $parser->parseCode($code);
            $extracted = $extractor->extract("guard{$i}.php", $stmts);
            $this->assertNotEmpty($extracted, "guard{$i} must yield a block");
            $blocks[] = $extracted[0];
        }

        $cluster = new Cluster('E33', $blocks, 0.9, false);
        (new AntiUnifier())->unify($cluster);
        $this->assertNotNull($cluster->generalizedAst);

        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'buildFunctionFile');
        $content = $refl->invoke($ext, 'guard', Normalizer::deepClone($cluster->generalizedAst), $cluster);

        $this->assertStringNotContainsString('return;', $content,
            'the `: mixed` artifact carries no bare return at artifact scope');
        $this->assertStringContainsString('return null;', $content,
            'the reconciled exits and the O-01 tail all speak null explicitly');
        $this->assertMatchesRegularExpression('/\n    return null;\n\}\n$/', $content,
            'the shipped tail still terminates the body');

        $tmpFile = sys_get_temp_dir() . '/phpdup_e33_art_' . uniqid() . '.php';
        file_put_contents($tmpFile, $content);
        $lint = (string) shell_exec('php -l ' . escapeshellarg($tmpFile) . ' 2>&1');
        unlink($tmpFile);
        $this->assertStringContainsString('No syntax errors', $lint,
            'pre-fix this family fataled "A function with return type must return a value": ' . $lint);
    }

    public function testBodyVariableProjectionIsTheDeclaredParameterNotAVariableVariable(): void
    {
        // r2 N-1 family: suggestedName carries the display sigil
        // ('$threshold'). Fed raw into Variable() it printed `$$threshold`
        // — legal syntax that silently addressed a variable-variable instead
        // of the extracted function's own parameter.
        $parser = new AstParser();
        $stmts  = $parser->parseCode('<?php function test($threshold) { if ($threshold > 0) { return 1; } }');
        $func   = $stmts[0];
        $this->assertInstanceOf(Node\Stmt\Function_::class, $func);

        $hole = new \Phpdup\Refactor\Hole('__P0', 'identifier', ['$a', '$b']);
        $hole->suggestedName = '$threshold';

        $ext  = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'setNodeAtPath');
        $refl->invoke(
            $ext,
            $func,
            ['stmts', 0, 'cond', 'left'],
            new Variable(\Phpdup\Refactor\CodeParam::bareName($hole->suggestedName, $hole->placeholder))
        );

        $printer = new \PhpParser\PrettyPrinter\Standard();
        $code    = $printer->prettyPrint([$func]);
        $this->assertStringNotContainsString('$$', $code, 'no variable-variables in generated bodies');
        $this->assertStringContainsString('function test($threshold)', $code);
        $this->assertStringContainsString('$threshold > 0', $code, 'body addresses the declared parameter');
    }

    public function testSetNodeAtPathReplacesDeepNestedNode(): void
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode('<?php function test($x) { if ($x > 0) { return 1; } }');
        $func = $stmts[0];
        $this->assertInstanceOf(Node\Stmt\Function_::class, $func);

        $ext = new ApplyExtractor();
        $refl = new \ReflectionMethod($ext, 'setNodeAtPath');

        $replaceWith = new Variable('myParam');
        // Path: stmts[0]=If_, If_.cond=Greater, Greater.left=Variable($x)
        // setNodeAtPath navigates to parent of target so it can assign:
        // loop stops at parent (Greater), then sets Greater.left
        $path = ['stmts', 0, 'cond', 'left'];
        $refl->invoke($ext, $func, $path, $replaceWith);

        // Verify the Greater node's left operand was replaced
        $ifNode = $func->stmts[0];
        $this->assertInstanceOf(Node\Stmt\If_::class, $ifNode);
        $greater = $ifNode->cond;
        $this->assertInstanceOf(Node\Expr\BinaryOp\Greater::class, $greater);
        $this->assertInstanceOf(Node\Expr\Variable::class, $greater->left);
        $this->assertSame('myParam', $greater->left->name);

        // Also verify pretty-printed output
        $printer = new \PhpParser\PrettyPrinter\Standard();
        $code = $printer->prettyPrint([$func]);
        $this->assertStringContainsString('$myParam', $code);
    }

    // ---------------------------------------------------------------
    // output-S44a (php-dup-finder-output-004, half A): single-pass
    // per-file rewrite, fail-loud, no @-swallow, named diagnostics.
    // ---------------------------------------------------------------

    /** @var list<string> scratch dirs removed in tearDown */
    private array $s44aScratch = [];

    protected function tearDown(): void
    {
        foreach ($this->s44aScratch as $dir) {
            self::rrmdir($dir);
        }
        $this->s44aScratch = [];
    }

    /**
     * Tracked scratch dir. once-S98 (php-dup-finder-once-123, QA-L3): the
     * three legacy `phpdup_apply_test_*` arms used raw @mkdir and leaked
     * every run; they now come through here so tearDown's rrmdir sweep
     * prunes every dir the suite mints.
     */
    private function makeScratchDir(string $prefix = 'phpdup_s44a_'): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . uniqid();
        @mkdir($dir, 0o775, true);
        $this->s44aScratch[] = $dir;
        return $dir;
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

    /**
     * One file, two same-shape clone functions, extracted from the REAL
     * disk path so every Block carries the span the rewrite must locate.
     *
     * @return array{0: string, 1: list<Block>} [file path, blocks]
     */
    private function twoMemberFile(string $dir): array
    {
        $src = "<?php\n"
            . "function notifyA(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n"
            . "function notifyB(\$u, \$s) { if (\$s > 20) { send(\"moderator\", \$u); } }\n";
        $file = $dir . '/two.php';
        file_put_contents($file, $src);

        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $blocks = [];
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'function') {
                $blocks[] = $block;
            }
        }
        $this->assertCount(2, $blocks);
        return [$file, $blocks];
    }

    /**
     * Cluster primed to pass every apply() guard (generalizedAst, signature,
     * >=2 members, non-empty holePaths) so execution reaches the rewrite
     * phase — the hole PATHS are belt content; holes stay empty, which is a
     * legal shape (zero-arg call replacement).
     *
     * @param list<Block> $members
     */
    private function applyReadyCluster(string $id, array $members): Cluster
    {
        $cluster = new Cluster($id, $members, 0.9, false);
        $cluster->generalizedAst = $members[0]->ast;
        $cluster->signature = 'function notifyByThreshold($u, $s): mixed';
        $cluster->holePaths = ['__P0' => ['stmts', 0]];
        return $cluster;
    }

    public function testTwoMembersInOneFileAreBothRewrittenFromASingleParse(): void
    {
        // The finding scenario: two members share one file. The old loop
        // re-read + re-parsed the file for EACH member AFTER writing the
        // previous member's rewrite — the second member searched its
        // ORIGINAL spans inside reshaped text, missed, and returned
        // silently: half a cluster applied, no one the wiser. One parse +
        // node-identity collection now rewrites BOTH in a single pass.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $extractor = new ApplyExtractor();
        $extractor->apply($this->applyReadyCluster('S44A', $blocks), $dir);

        $rewritten = (string) file_get_contents($file);
        // S46-era update (output-002 fix): the two name assertions here
        // pinned the DEFECT — whole declarations deleted and replaced by
        // bare top-level returns. Declarations now stay; the single-pass
        // law this test exists for is carried by the body-gone and
        // call-count assertions, unchanged.
        $this->assertStringContainsString('function notifyA', $rewritten);
        $this->assertStringContainsString('function notifyB', $rewritten);
        $this->assertStringNotContainsString('send("admin"', $rewritten);
        $this->assertStringNotContainsString('send("moderator"', $rewritten,
            'the stale-range miss class: member 2 must not survive unrewritten');
        $this->assertSame(2, substr_count($rewritten, 'Refactored\\notifyByThreshold('),
            'both member bodies now delegate to the extracted function');

        $recheck = (new AstParser())->parseCode($rewritten);
        $this->assertNotNull($recheck, 'the rewritten file is still parseable PHP');

        $this->assertFileExists($dir . '/Refactored/S44A.php');
    }

    public function testMissingMemberFileRefusesTheClusterWithADiagnostic(): void
    {
        // Silent return, old :332-334 → named refusal, zero writes.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);
        $ghost = $dir . '/gone.php';

        $members = [
            $blocks[0],
            new Block($ghost, new LineRange(1, 1), 'function', null, null, 'notifyGone', clone $blocks[0]->ast),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44M', $members), $dir . '/out');
            $this->fail('expected a loud refusal for the missing member file');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44M', $e->getMessage());
            $this->assertStringContainsString('does not exist', $e->getMessage());
            $this->assertStringContainsString($ghost, $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file),
            'the surviving member file stays untouched');
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44M.php');
    }

    public function testUnreadableMemberFileRefusesTheClusterWithADiagnostic(): void
    {
        // Silent return, old :337-339 (@file_get_contents) → the suppressed
        // diagnostic rides the exception; the @-swallow is gone.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);
        chmod($file, 0o000);

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44R', $blocks), $dir . '/out');
            $this->fail('expected a loud refusal for the unreadable member file');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44R', $e->getMessage());
            $this->assertStringContainsString('could not be read', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
        } finally {
            chmod($file, 0o644);
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file));
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44R.php');
    }

    public function testUnparseableMemberFileRefusesTheClusterWithADiagnostic(): void
    {
        // Silent return, old :343-345 → the php-parser reason rides the
        // refusal instead of vanishing.
        $dir = $this->makeScratchDir();
        $file = $dir . '/broken.php';
        file_put_contents($file, "<?php function ( { ]\n");

        $members = [
            new Block($file, new LineRange(1, 1), 'function', null, null, 'g1', new Node\Stmt\Nop()),
            new Block($file, new LineRange(1, 1), 'function', null, null, 'g2', new Node\Stmt\Nop()),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44P', $members), $dir . '/out');
            $this->fail('expected a loud refusal for the unparseable member file');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44P', $e->getMessage());
            $this->assertStringContainsString('could not be parsed', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
            $this->assertStringContainsString('Syntax error', $e->getMessage(),
                'the php-parser diagnostic is carried through');
        }

        $this->assertStringContainsString('function (', (string) file_get_contents($file),
            'the unparseable file stays byte-identical');
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44P.php');
    }

    public function testStaleSpanMemberRefusesTheClusterWithADiagnostic(): void
    {
        // Silent return, old :349-351 (node not found) → named refusal
        // spelling out kind, span, file and member.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $members = [
            $blocks[0],
            new Block($file, new LineRange(40, 42), 'function', null, null, 'notifyMoved', clone $blocks[1]->ast),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44S', $members), $dir . '/out');
            $this->fail('expected a loud refusal for the stale-span member');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44S', $e->getMessage());
            $this->assertStringContainsString('no function node at lines 40-42', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
            $this->assertStringContainsString('notifyMoved', $e->getMessage());
            $this->assertStringContainsString('stale', $e->getMessage());
        }

        $this->assertStringContainsString('function notifyB', (string) file_get_contents($file),
            'the first member is NOT applied while a later one is missed');
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44S.php');
    }

    public function testTwoMembersOnTheSameNodeRefuseTheCluster(): void
    {
        // Count-verify law: one node cannot carry two members — refusing
        // beats double-claiming one replacement.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $first = $blocks[0];
        $twin = new Block($file, new LineRange($first->range->start, $first->range->end), 'function', null, null, 'notifyA', clone $first->ast);

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44T', [$first, $twin]), $dir . '/out');
            $this->fail('expected a loud refusal for the two-members-one-node collision');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44T', $e->getMessage());
            $this->assertStringContainsString('same node', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file));
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44T.php');
    }

    public function testWriteFailureThrowsInsteadOfBeingSwallowed(): void
    {
        // Old @file_put_contents on the member write — now loud. The plan
        // completes (read-only file is still readable and parseable), the
        // write refuses. Rollback of what landed before is half B territory
        // (output-S44b); this pin only proves the swallow is gone.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);
        chmod($file, 0o444);

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44W', $blocks), $dir . '/out');
            $this->fail('expected a loud failure when the member write is refused by the OS');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cluster S44W', $e->getMessage());
            $this->assertStringContainsString('writing ' . $file . ' failed', $e->getMessage());
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        } finally {
            chmod($file, 0o644);
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file),
            'the member file keeps its original bytes');
    }

    /**
     * One file, an outer function whose BODY DECLARES a second member
     * function — the overlap class the count-verify exists for. Both spans
     * are located in the single plan parse (distinct nodes, distinct
     * claimants), but the replacement pass never re-enters the outer
     * subtree it just replaced, so the inner target is unreachable: the
     * only honest outcome is a loud refusal.
     *
     * @return array{0: string, 1: list<Block>} [file path, blocks] outer-first
     */
    private function nestedMemberFile(string $dir): array
    {
        $src = "<?php\n"
            . "function outerFn(\$u, \$s) {\n"
            . "    if (\$s > 10) {\n"
            . "        send(\"admin\", \$u);\n"
            . "    }\n"
            . "    function innerFn(\$u, \$s) {\n"
            . "        return \$u;\n"
            . "    }\n"
            . "}\n";
        $file = $dir . '/nested.php';
        file_put_contents($file, $src);

        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $blocks = [];
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'function') {
                $blocks[] = $block;
            }
        }
        $this->assertCount(2, $blocks);
        [$outer, $inner] = $blocks;
        $this->assertLessThan($inner->range->start, $outer->range->start);
        $this->assertGreaterThan($inner->range->end, $outer->range->end);
        return [$file, [$outer, $inner]];
    }

    public function testNestedMemberUnderAnotherRefusesTheCluster(): void
    {
        // LOW-2 pin (r1): the count-verify nested arm. r1 proved by mutant
        // that without it the composed file ships with the inner clone
        // silently ERASED — the exact partial-application class half A
        // kills. The r1 manual probe now rides an automated pin.
        $dir = $this->makeScratchDir();
        [$file, $members] = $this->nestedMemberFile($dir);

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44N', $members), $dir . '/out');
            $this->fail('expected a loud refusal for the member nested under another member');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44N', $e->getMessage());
            $this->assertStringContainsString('only 1 of 2 collected member nodes', $e->getMessage());
            $this->assertStringContainsString('nested under another member', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString('function outerFn', $contents);
        $this->assertStringContainsString('function innerFn', $contents,
            'the inner clone survives intact — no silent erasure');
        $this->assertStringNotContainsString('Refactored\\notifyByThreshold(', $contents);
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44N.php');
    }

    public function testMkdirRefusalThrowsWithAFreshDiagnostic(): void
    {
        // LOW-2 pin (r1): the mkdir-refusal throw (the r1 audit's one
        // unpinned replacement arm). The plan itself succeeds — member
        // files are readable and parseable — but the output tree cannot be
        // created under a read-only parent, and the loud arm must carry a
        // FRESH diagnostic (LOW-1 clears the slot before the attempt).
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-0555 directory stays writable');
        }
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $locked = $this->makeScratchDir();
        chmod($locked, 0o555);
        $refactoredDir = $locked . '/out/Refactored';

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44D', $blocks), $locked . '/out');
            $this->fail('expected a loud failure when the Refactored dir cannot be created');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44D', $e->getMessage());
            $this->assertStringContainsString('could not create ' . $refactoredDir, $e->getMessage());
            $this->assertStringContainsString('Permission denied', $e->getMessage(),
                'the suppressed mkdir diagnostic rides the refusal, fresh');
            $this->assertStringContainsString('no files were written', $e->getMessage());
        } finally {
            chmod($locked, 0o775);
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file),
            'the member file keeps its original bytes');
        $this->assertDirectoryDoesNotExist($refactoredDir);
    }

    // ---------------------------------------------------------------
    // output-S44b (php-dup-finder-output-004, half B): the write window
    // is a transaction — every touched path is snapshotted before the
    // first byte, every landing is read back byte-for-byte, and any
    // window failure restores the snapshots before it lets the loud
    // refusal leave. The returned member list is the reporter's
    // verified Applied tally.
    // ---------------------------------------------------------------

    /**
     * Two files, one clone member each — the cross-file shape the write
     * window lands in plan order (function artifact, member 1's file,
     * member 2's file), so a failure on member 2 has already dirtied the
     * artifact and member 1's file: exactly the torn state a rollback
     * must erase.
     *
     * @return array{0: string, 1: string, 2: list<Block>, 3: string, 4: string}
     *         [fileA, fileB, members, srcA, srcB]
     */
    private function twoFileMembers(string $dir): array
    {
        $srcA = "<?php\n"
            . "function notifyAlpha(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n";
        $srcB = "<?php\n"
            . "function notifyBeta(\$u, \$s) { if (\$s > 20) { send(\"moderator\", \$u); } }\n";
        $fileA = $dir . '/alpha.php';
        $fileB = $dir . '/beta.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);
        return [
            $fileA,
            $fileB,
            [
                $this->cloneFunctionBlock($fileA, $srcA, 'notifyAlpha'),
                $this->cloneFunctionBlock($fileB, $srcB, 'notifyBeta'),
            ],
            $srcA,
            $srcB,
        ];
    }

    /** Extract one named function block from source bound to $file. */
    private function cloneFunctionBlock(string $file, string $src, string $name): Block
    {
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'function' && $block->name === $name) {
                return $block;
            }
        }
        $this->fail("fixture: no function {$name} extracted from {$file}");
    }

    public function testApplyReturnsTheVerifiedMemberFilesOnSuccess(): void
    {
        // The success contract the RefactorPatchReporter tally rides:
        // exactly the member files the window rewrote AND read back
        // byte-for-byte, in plan order — one entry per FILE even when a
        // file carries two members (the half-A grouping law).
        $dir = $this->makeScratchDir();
        [$fileA, $fileB, $members] = $this->twoFileMembers($dir);

        $returned = (new ApplyExtractor())->apply($this->applyReadyCluster('S44L', $members), $dir . '/out');

        $this->assertSame([$fileA, $fileB], $returned);
        $this->assertStringContainsString('Refactored\\notifyByThreshold(', (string) file_get_contents($fileA));
        $this->assertStringContainsString('Refactored\\notifyByThreshold(', (string) file_get_contents($fileB));
        $this->assertFileExists($dir . '/out/Refactored/S44L.php');

        $dir2 = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir2);
        $this->assertSame([$file], (new ApplyExtractor())->apply($this->applyReadyCluster('S44L2', $blocks), $dir2 . '/out'),
            'one file, two members: one verified path out');
    }

    public function testMidWindowWriteFailureRollsBackEveryEarlierLandingByteForByte(): void
    {
        // The torn-state class: the artifact and member 1's file landed,
        // member 2's write refuses (chmod-0444 DAC). Without the
        // transaction the tree stays half-rewritten; with it, member 1 is
        // restored to its EXACT pre-write bytes, the refused file is
        // untouched, the artifact is removed, and the directories the
        // window itself created vanish again.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-0444 file stays writable');
        }
        $dir = $this->makeScratchDir();
        [$fileA, $fileB, $members, $srcA, $srcB] = $this->twoFileMembers($dir);
        chmod($fileB, 0o444);

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44X', $members), $dir . '/out');
            $this->fail('expected the refused second write to abort the window loudly');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44X', $e->getMessage());
            $this->assertStringContainsString('writing ' . $fileB . ' failed', $e->getMessage());
            $this->assertStringContainsString('Permission denied', $e->getMessage());
            $this->assertStringContainsString('planned writes were rolled back', $e->getMessage());
        } finally {
            chmod($fileB, 0o644);
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA),
            'the member file that HAD landed is restored to its exact pre-write bytes');
        $this->assertSame($srcB, (string) file_get_contents($fileB),
            'the refused file was never changed');
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44X.php',
            'the function artifact the window wrote is removed');
        $this->assertDirectoryDoesNotExist($dir . '/out',
            'directories the window created are removed while empty');
    }

    public function testLandingThatDoesNotByteMatchThePlanRefusesAndRollsBack(): void
    {
        // The injected-failure half of the acceptance: a disk that accepts
        // the write but never serves the new bytes (S44bLyingDisk). The
        // read-back verify is what makes the Applied tally VERIFIED —
        // without it this silent-swallow hardware lie would ship a
        // half-rewritten tree counted as applied.
        if (!in_array('s44b-lying-disk', stream_get_wrappers(), true)) {
            $this->assertTrue(@stream_wrapper_register('s44b-lying-disk', S44bLyingDisk::class));
        }
        S44bLyingDisk::$served = [];
        S44bLyingDisk::$recorded = [];

        $dir = $this->makeScratchDir();
        $srcA = "<?php\n"
            . "function notifyAlpha(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n";
        $srcL = "<?php\n"
            . "function notifyBeta(\$u, \$s) { if (\$s > 20) { send(\"moderator\", \$u); } }\n";
        $fileA = $dir . '/alpha.php';
        file_put_contents($fileA, $srcA);
        $ghost = 's44b-lying-disk://beta.php';
        S44bLyingDisk::$served[$ghost] = $srcL;

        $members = [
            $this->cloneFunctionBlock($fileA, $srcA, 'notifyAlpha'),
            $this->cloneFunctionBlock($ghost, $srcL, 'notifyBeta'),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44V', $members), $dir . '/out');
            $this->fail('expected the byte-for-byte landing verify to refuse a disk that swallowed the rewrite');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44V', $e->getMessage());
            $this->assertStringContainsString($ghost, $e->getMessage());
            $this->assertStringContainsString('did not land byte-for-byte', $e->getMessage());
            $this->assertStringContainsString('planned writes were rolled back', $e->getMessage());
        }

        $this->assertStringContainsString('Refactored\\notifyByThreshold(', S44bLyingDisk::$recorded[$ghost] ?? '',
            'the window DID send the rewrite — the read-back verify is what caught the lie');
        $this->assertSame($srcA, (string) file_get_contents($fileA),
            'the landed sibling member is restored byte-for-byte');
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S44V.php');
        $this->assertDirectoryDoesNotExist($dir . '/out');

        // output-S31 (SHELL-CONV-12): the ghost is addressed to the
        // wrapper, so its scheme prefix must never be minted as a native
        // directory at the working root — dirname('s44b-lying-disk://x')
        // is the relative path 's44b-lying-disk:/', and pre-cure the
        // venue's parent admission made it (the second empty root litter
        // the repro caught; the lying disk itself stays policed by the
        // read-back verify above). Pre-cure this assertion FAILS.
        $this->assertDirectoryDoesNotExist(
            (string) getcwd() . '/s44b-lying-disk:',
            'a scheme-bearing member target must never mint its scheme prefix as a native directory'
        );

        S44bLyingDisk::$served = [];
        S44bLyingDisk::$recorded = [];
    }

    public function testExistingFunctionArtifactThatCannotBeReadRefusesBeforeAnyWrite(): void
    {
        // The snapshot read is IO too: a stale artifact the run cannot
        // read back into the snapshot refuses the cluster BEFORE the
        // window opens — never an un-restorable overwrite.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-000 file stays readable');
        }
        $dir = $this->makeScratchDir();
        [$fileA, $fileB, $members, $srcA, $srcB] = $this->twoFileMembers($dir);

        $artifactDir = $dir . '/out/Refactored';
        mkdir($artifactDir, 0o775, true);
        $artifact = $artifactDir . '/S44Q.php';
        file_put_contents($artifact, "<?php\n// previous run\n");
        chmod($artifact, 0o000);

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S44Q', $members), $dir . '/out');
            $this->fail('expected a loud refusal when the prior artifact cannot be snapshotted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S44Q', $e->getMessage());
            $this->assertStringContainsString('could not be read', $e->getMessage());
            $this->assertStringContainsString($artifact, $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        } finally {
            chmod($artifact, 0o644);
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA));
        $this->assertSame($srcB, (string) file_get_contents($fileB));
        $this->assertSame("<?php\n// previous run\n", (string) file_get_contents($artifact),
            'the prior artifact keeps its bytes — nothing overwrote it');
    }

    public function testFunctionArtifactPathCollisionRefusesTheCluster(): void
    {
        // Belt: the snapshot map keys one path once — a member file that
        // doubles as the artifact destination would silently overwrite
        // one snapshot with the other. Refused before the window, with a
        // named diagnostic.
        $dir = $this->makeScratchDir();
        mkdir($dir . '/Refactored', 0o775, true);
        $collide = $dir . '/Refactored/COLLIDE.php';
        $src = "<?php\n"
            . "function notifyA(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n"
            . "function notifyB(\$u, \$s) { if (\$s > 20) { send(\"moderator\", \$u); } }\n";
        file_put_contents($collide, $src);

        $members = [
            $this->cloneFunctionBlock($collide, $src, 'notifyA'),
            $this->cloneFunctionBlock($collide, $src, 'notifyB'),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('COLLIDE', $members), $dir);
            $this->fail('expected the artifact/member path collision to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster COLLIDE', $e->getMessage());
            $this->assertStringContainsString('also a member file path', $e->getMessage());
            $this->assertStringContainsString($collide, $e->getMessage());
        }

        $this->assertSame($src, (string) file_get_contents($collide),
            'the colliding file keeps its original bytes');
    }

    public function testRollbackReportsAnIncompleteRestoreHonestly(): void
    {
        // The belt inside the belt: when a RESTORE write itself fails
        // (disk holds bytes the snapshot says must go back, but the path
        // refuses writes), the refusal must say ROLLBACK INCOMPLETE and
        // name the path — never claim a clean tree it does not have.
        // Injected straight at rollbackWriteWindow (a real restore-write
        // failure cannot be staged without a production seam): the window
        // state is "this path diverged from its snapshot and will not
        // take the restore write back".
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-0444 file stays writable');
        }
        $dir = $this->makeScratchDir();
        $stuck = $dir . '/stuck.php';
        file_put_contents($stuck, "ORIGINAL-ON-DISK-BUT-NOT-IN-THE-SNAPSHOT\n");
        chmod($stuck, 0o444);

        $cluster = new Cluster('RB', $this->twoMemberFile($dir)[1], 1.0, false);
        $rollback = new \ReflectionMethod(ApplyExtractor::class, 'rollbackWriteWindow');

        /** @var \RuntimeException $exception */
        $exception = $rollback->invoke(
            new ApplyExtractor(),
            $cluster,
            [$stuck => 'WHAT-THE-SNAPSHOT-CLAIMS-WAS-THERE-BEFORE'],
            $dir . '/out',
            $dir . '/out/Refactored',
            false,
            false,
            'writing ' . $stuck . ' failed (simulated window failure)',
        );
        $message = $exception->getMessage();

        $this->assertStringContainsString('refusing cluster RB', $message);
        $this->assertStringContainsString('ROLLBACK INCOMPLETE', $message);
        $this->assertStringContainsString($stuck . ' could not be restored', $message);
        $this->assertStringContainsString('Permission denied', $message, 'the restore failure carries its diagnostic');
        $this->assertStringContainsString('PARTIALLY rewritten', $message);
        chmod($stuck, 0o644);
    }

    // ---------------------------------------------------------------
    // output-S48 (php-dup-finder-output-005): hole placement lands ON the
    // slot its path names (no greedy one-level-too-deep descent), every
    // miss class refuses the cluster loudly instead of returning silently,
    // body-extraction failures refuse instead of printing comment stubs
    // into production files, and no planned buffer reaches the write
    // window until php-parser itself accepts it.
    // ---------------------------------------------------------------

    /** Parse code, demand a single top-level Function_, return it. */
    private function s48Function(string $code): Node\Stmt\Function_
    {
        $stmts = (new AstParser())->parseCode($code);
        $this->assertNotNull($stmts);
        $this->assertInstanceOf(Node\Stmt\Function_::class, $stmts[0]);
        return $stmts[0];
    }

    public function testTerminalPairPlacementReplacesTheSlotNotTheStatementsInnards(): void
    {
        // The probe's headline bug: for the standard 2-segment hole path
        // ['stmts', 1] the old walker descended INTO statement 1 and wrote
        // the hole inside that statement (or nowhere — its name-blind
        // first-array-subnode pick had nothing to find in a bare call).
        // The observed artifact body was `if ($s > 10) { $includeExtra }`:
        // the hole had eaten the statement, and a bare Variable printed
        // into a statement list has no terminator, so the generated file
        // failed php -l. A terminal (property, index) pair now replaces
        // the SLOT itself, siblings intact, wrapped into a real statement.
        $func = $this->s48Function('<?php function test($x) { first(); $knob = 1; third(); }');

        $ext = new ApplyExtractor();
        (new \ReflectionMethod($ext, 'setNodeAtPath'))->invoke($ext, $func, ['stmts', 1], new Variable('includeExtra'));

        $this->assertCount(3, $func->stmts, 'the statement list keeps its shape — only the named slot changed');
        $slot = $func->stmts[1];
        $this->assertInstanceOf(
            Node\Stmt\Expression::class,
            $slot,
            'a bare expression landing in a statement slot becomes a full statement',
        );
        $this->assertInstanceOf(Variable::class, $slot->expr);
        $this->assertSame('includeExtra', $slot->expr->name);

        $code = (new \PhpParser\PrettyPrinter\Standard())->prettyPrint([$func]);
        $this->assertStringContainsString('first();', $code);
        $this->assertStringContainsString('third();', $code, 'the neighbouring statements survive the placement');
        $this->assertStringNotContainsString('$knob', $code, 'the holed-out statement is gone, not gutted');
        $this->assertNotNull(
            (new AstParser())->parseCode("<?php\n" . $code),
            'the placed body re-parses — the old placement printed bodies php -l refuses',
        );
    }

    public function testExprSlotPlacementIsNotWrapped(): void
    {
        // The mirror of the wrap rule: statement slots wrap, EXPRESSION
        // slots never do — the reflection pin family that has always
        // replaced `cond.left` in place must keep landing a bare Variable
        // (wrapping here would rewrite `$x > 0` into an expression of the
        // wrong class).
        $func = $this->s48Function('<?php function test($x) { if ($x > 0) { return 1; } }');

        $ext = new ApplyExtractor();
        (new \ReflectionMethod($ext, 'setNodeAtPath'))->invoke($ext, $func, ['stmts', 0, 'cond', 'left'], new Variable('threshold'));

        $if = $func->stmts[0];
        $this->assertInstanceOf(Node\Stmt\If_::class, $if);
        $greater = $if->cond;
        $this->assertInstanceOf(Node\Expr\BinaryOp\Greater::class, $greater);
        $this->assertInstanceOf(Variable::class, $greater->left);
        $this->assertNotInstanceOf(Node\Stmt\Expression::class, $greater->left);
        $this->assertSame('threshold', $greater->left->name);
    }

    public function testBareIndexHolePathRefusesPlacement(): void
    {
        // A path element must be a property NAME; a bare int addresses
        // nothing. The old getArrayChild walked subnodes blindly instead.
        $func = $this->s48Function('<?php function t($x) { one(); two(); }');

        $ext = new ApplyExtractor();
        $this->expectException(PlacementMiss::class);
        $this->expectExceptionMessage('position 0 is array index 1');
        (new \ReflectionMethod($ext, 'setNodeAtPath'))->invoke($ext, $func, [1], new Variable('v'));
    }

    public function testUnknownPropertyHolePathRefusesPlacement(): void
    {
        $func = $this->s48Function('<?php function t($x) { one(); two(); }');

        $ext = new ApplyExtractor();
        $this->expectException(PlacementMiss::class);
        $this->expectExceptionMessage('has no subnode "nope"');
        (new \ReflectionMethod($ext, 'setNodeAtPath'))->invoke($ext, $func, ['stmts', 0, 'nope'], new Variable('v'));
    }

    public function testWholeArrayTerminalRefusesPlacement(): void
    {
        // ['stmts'] with no index names the ARRAY, not a slot — assigning
        // through it would replace the whole statement list (and a
        // Variable into a typed array property throws a raw TypeError).
        $func = $this->s48Function('<?php function t($x) { one(); two(); }');

        $ext = new ApplyExtractor();
        $this->expectException(PlacementMiss::class);
        $this->expectExceptionMessage('addresses the whole array property');
        (new \ReflectionMethod($ext, 'setNodeAtPath'))->invoke($ext, $func, ['stmts'], new Variable('v'));
    }

    public function testDescentThroughNullRefusesPlacement(): void
    {
        // If_->else is null here; the old walker returned silently, so a
        // hole the template could not address simply vanished.
        $func = $this->s48Function('<?php function t($x) { if ($x) { one(); } }');

        $ext = new ApplyExtractor();
        $this->expectException(PlacementMiss::class);
        $this->expectExceptionMessage('cannot descend through Stmt_If_->else');
        (new \ReflectionMethod($ext, 'setNodeAtPath'))->invoke($ext, $func, ['stmts', 0, 'else', 'stmts'], new Variable('v'));
    }

    public function testStaleHoleIndexPathRefusesTheClusterWithZeroWrites(): void
    {
        // output-005 end to end: the generalized AST carries a hole whose
        // path points at body position 5, but the template has one
        // statement. The old walker returned silently and apply() wrote
        // every file anyway — the un-hole body shipped. Now the refusal
        // names the path and NO file exists anywhere: placement misses
        // land before the plan, so the out tree is never even created.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('S48STALE', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->signature = 'function notifyByThreshold($u, $s): mixed';
        $cluster->holes = [new Hole('__P0', 'identifier', ['send("admin", $u)', ''])];
        $cluster->holePaths = ['__P0' => ['stmts', 5]];

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected the stale hole path to refuse the cluster');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S48STALE', $e->getMessage());
            $this->assertStringContainsString('hole placement failed at stmts/5', $e->getMessage());
            $this->assertStringContainsString('has no index 5', $e->getMessage());
            $this->assertStringContainsString('disagree', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file),
            'the member file keeps its original bytes');
        $this->assertDirectoryDoesNotExist($dir . '/out',
            'the refusal fires before the plan, not inside the window');
    }

    public function testMemberRewriteThatDoesNotReParseRefusesBeforeTheWindowOpens(): void
    {
        // S46-era update (output-002 fix): this pin's ORIGINAL corruption
        // witness WAS the defect — a ClassMethod replaced by a bare
        // `return ...;` statement inside a class body (text php-parser
        // refuses). The declaration-keeping fix makes that composition
        // legal, so the witness retired by design. The guard arm and its
        // named diagnostic keep the pin name and get a direct reflection
        // injection of the same illegal text into the landing map — the
        // seam-injection precedent the S44b ROLLBACK-INCOMPLETE pin uses.
        // The end-to-end "refuses before the window opens" ORDER stays
        // pinned byte-untouched by S48G on the artifact side.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nclass A {\n    public function m(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n}\n";
        $fileA = $dir . '/a.php';
        file_put_contents($fileA, $srcA);

        $artifactPath = $dir . '/out/Refactored/S48M.php';
        $bootstrapPath = $dir . '/out/Refactored/_autoload.php';
        $landings = [
            // artifact and stub land FIRST in the window order — they
            // parse here, so any refusal can only be the member buffer;
            $artifactPath => "<?php\ndeclare(strict_types=1);\nnamespace Refactored;\nfunction ok(): mixed { return 1; }\n",
            $bootstrapPath => "<?php\ndeclare(strict_types=1);\n",
            // the exact byte shape the pre-S46 defect produced:
            $fileA => "<?php\nclass A {\n    return \\Refactored\\ok();\n}\n",
        ];

        $cluster = new Cluster('S48M', [$this->s48MethodBlock($fileA, $srcA)], 0.9, false);

        try {
            (new \ReflectionMethod(ApplyExtractor::class, 'assertBuffersReparse'))
                ->invoke(new ApplyExtractor(), $cluster, $landings, $bootstrapPath);
            $this->fail('expected the crafted un-re-parseable member buffer to be refused by the guard');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S48M', $e->getMessage());
            $this->assertStringContainsString('the rewrite of ' . $fileA . ' does not re-parse', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
            $this->assertStringContainsString('Syntax error', $e->getMessage(),
                'the php-parser reason rides the refusal (the witness text is the T_RETURN the grammar refuses)');
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA),
            'the member file keeps its original bytes');
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    /** Extract the (single) method block from source bound to $file. */
    private function s48MethodBlock(string $file, string $src): Block
    {
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'method') {
                return $block;
            }
        }
        $this->fail("fixture: no method block extracted from {$file}");
    }

    public function testGeneratedFunctionFileThatDoesNotReParseRefusesBeforeTheWindowOpens(): void
    {
        // The artifact side of the same belt: an illegal call name (two
        // bare words) injected into the generalized template prints
        // `bad name(...)` into the function file. The generator cannot
        // emit text php-parser refuses to read — refusal names the
        // artifact and the member files stay byte-identical.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $template = Normalizer::deepClone($blocks[0]->ast);
        $this->assertInstanceOf(Node\Stmt\Function_::class, $template);
        $if = $template->stmts[0];
        $this->assertInstanceOf(Node\Stmt\If_::class, $if);
        $call = $if->stmts[0];
        $this->assertInstanceOf(Node\Stmt\Expression::class, $call);
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $call->expr);
        $call->expr->name = new Node\Name('bad name');

        $cluster = new Cluster('S48G', $blocks, 0.9, false);
        $cluster->generalizedAst = $template;
        $cluster->signature = 'function notifyByThreshold($u, $s): mixed';
        $cluster->holePaths = ['__P0' => ['stmts', 0]];

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected the unparseable artifact buffer to be refused before the window');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S48G', $e->getMessage());
            $this->assertStringContainsString('the generated function file does not re-parse', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file),
            'member files keep their bytes — the refusal came before the window');
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testBodyExtractionFailureRefusesTheClusterInsteadOfWritingAStub(): void
    {
        // The old extractBodyLines() swallowed every Throwable into
        // `// (body extraction failed)` — a comment stub emitted AS THE
        // BODY of a production file claiming to be an abstraction, plus a
        // `// (unsupported node type ...)` stub for the same quiet-lie
        // treatment. A shape with no function-body reading now refuses the
        // cluster loudly, and neither stub string exists in the extractor
        // source any more — not just bypassed, deleted.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('S48B', $blocks, 0.9, false);
        $cluster->generalizedAst = new Node\Identifier('cleanup');
        $cluster->signature = 'function notifyByThreshold($u, $s): mixed';
        $cluster->holePaths = ['__P0' => ['stmts', 0]];

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected a loud refusal where body extraction cannot produce a body');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S48B', $e->getMessage());
            $this->assertStringContainsString('body extraction failed', $e->getMessage());
            $this->assertStringContainsString('unsupported node type', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertStringContainsString('function notifyA', (string) file_get_contents($file));
        $this->assertDirectoryDoesNotExist($dir . '/out');

        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Refactor/ApplyExtractor.php');
        $this->assertStringNotContainsString('(body extraction failed)', $source);
        $this->assertStringNotContainsString('(unsupported node type', $source);
    }

    public function testOptionalBlockHoleLandsAsAValidStatementAndTheArtifactReParses(): void
    {
        // The finding end to end, on the REAL generator chain: two files
        // carrying the same-named function whose bodies differ by one
        // trailing statement. AntiUnifier surfaces that difference as an
        // optional_block hole at exactly the 2-segment path ['stmts', i]
        // the greedy old descent broke (the probe's `if (...) { $knob }`
        // body failed php -l; the same statement-eaten shape appears here
        // as a bare un-terminated `$knob` printed into the function
        // body). SignatureBuilder names the parameters. The artifact keeps
        // `send($s);` intact and CARRIES the optional statement under the
        // knob gate — `if ($knob) { cleanup(); }` at the hole position
        // (output-S01: before the wrap the segment was silently deleted
        // here, leaving a bare knob read in its place) — and passes `php -l`.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nfunction logIt(\$s) { send(\$s); cleanup(); }\n";
        $srcB = "<?php\nfunction logIt(\$s) { send(\$s); }\n";
        $fileA = $dir . '/a.php';
        $fileB = $dir . '/b.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $blockA = $this->cloneFunctionBlock($fileA, $srcA, 'logIt');
        $blockB = $this->cloneFunctionBlock($fileB, $srcB, 'logIt');

        $cluster = new Cluster('S48O', [$blockA, $blockB], 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        $optionals = array_values(array_filter(
            $cluster->holes,
            static fn (Hole $hole): bool => $hole->kind === 'optional_block',
        ));
        $this->assertNotEmpty($optionals,
            'fixture: unify must surface the trailing-statement difference as an optional_block hole');

        $this->assertNotNull($cluster->signature);
        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertSame([$fileA, $fileB], $returned);

        $artifact = $dir . '/out/Refactored/S48O.php';
        $this->assertFileExists($artifact);
        $body = (string) file_get_contents($artifact);
        // output-S01 (disclosed era-flip — this expectation MOVED with the
        // cure, see the commit body): the segment is no longer 'holed out of
        // the body'. The optional statement rides the body INSIDE the knob
        // gate, at the hole position, and the carrier's behavior survives.
        // output-S02: the printed call is now fully-qualified (\cleanup()) —
        // hoisted bodies resolve every unqualified call against the global
        // namespace, never the Refactored\ one.
        $this->assertStringContainsString("if (\$__O0) {\n    \\cleanup();\n}", $body,
            'the optional segment is re-emitted gated by its knob, not deleted (this hand-built '
            . 'cluster carries no ParameterSynthesizer name, so the knob rides its placeholder — '
            . 'the real-pipeline leg in ApplyExtractionTest pins the human $includeFee spelling)');
        $this->assertMatchesRegularExpression('/send\(\$s\);/', $body, 'the aligned body survives');
        // The acceptance grep-gone invariant: a bare knob-read statement is
        // NEVER what a substituted hole prints. Pre-S01 this exact line
        // pinned its presence ('$__O0;') as the interim truth.
        $this->assertDoesNotMatchRegularExpression('/^\s*\$__O0\s*;\s*$/m', $body,
            'a hole never substitutes to a bare knob read again');
        $gateStmts = (new AstParser())->parseCode($body);
        $this->assertNotNull($gateStmts, 'fixture: the artifact parses');
        $artifactFn = null;
        $topLevel = [];
        foreach ($gateStmts as $stmt) {
            // The artifact carries `namespace Refactored;` — the function
            // lives one level below the file for a namespaced artifact.
            $topLevel = $stmt instanceof Node\Stmt\Namespace_ ? $stmt->stmts : [$stmt];
            foreach ($topLevel as $inner) {
                if ($inner instanceof Node\Stmt\Function_) {
                    $artifactFn = $inner;
                }
            }
        }
        $this->assertInstanceOf(Node\Stmt\Function_::class, $artifactFn);
        // output-001 (O-01, disclosed era-flip): the statement census moved
        // 2 -> 3. The third is the shipped tail `return null;` — the
        // unreachable floor that keeps the `: mixed` artifact from falling
        // off its end (the member body here ends without a return).
        $this->assertCount(3, $artifactFn->stmts, 'send + gated cleanup + the tail return — the body shape is the wrap');
        $gate = $artifactFn->stmts[1];
        $this->assertInstanceOf(Node\Stmt\If_::class, $gate, 'the hole position holds a conditional statement');
        $this->assertInstanceOf(Node\Expr\Variable::class, $gate->cond);
        $this->assertSame('__O0', $gate->cond->name, 'the cond is the knob parameter itself');
        $this->assertInstanceOf(Node\Stmt\Expression::class, $gate->stmts[0]);
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $gate->stmts[0]->expr,
            'the ORIGINAL segment rides inside the gate — mutation-reading the wrap-revert');
        $tail = $artifactFn->stmts[2];
        $this->assertInstanceOf(Node\Stmt\Return_::class, $tail, 'the body lands the tail return null;');
        $this->assertInstanceOf(Node\Expr\ConstFetch::class, $tail->expr);
        $this->assertSame('null', strtolower((string) $tail->expr->name), 'the tail value is null');

        $lint = shell_exec('php -l ' . escapeshellarg($artifact) . ' 2>&1');
        $this->assertStringContainsString('No syntax errors', (string) $lint,
            'the generated function file re-parses — the acceptance bar output-005 failed');

        // S45-era update (output-001 fix): the call-arg pin that lived here
        // asserted the OLD literal-0 argument ('the optional hole still
        // rides the literal arg', struck with S48's own note that 'S45 owns
        // argument work'). Arguments are now this member's own: the optional
        // knob passes true for the member that CARRIED the segment and false
        // for the one that did not — a literal 0 binding into a `bool`
        // parameter is a TypeError class under strict_types. The S46-era
        // half (declaration stays and delegates; body-gone pinned directly)
        // is kept exactly as struck-in-place then.
        // S49b-era update (output-006, disclosed era-flip #4): both logIt
        // members declare the same formal $s, so the promoted shared formal
        // now LEADS the delegating call — the signature's first parameter
        // line is $s (the artifact re-parse legs above vouch for it) and
        // the call passes the member's own local. The knob semantics are
        // byte-untouched: true for the carrier, false for the non-carrier.
        $knobbed = [$fileA => 'true', $fileB => 'false'];
        foreach ($knobbed as $memberFile => $expectedKnob) {
            $rewritten = (string) file_get_contents($memberFile);
            $this->assertStringContainsString('function logIt', $rewritten);
            $this->assertStringNotContainsString('send(', $rewritten,
                'the member body was replaced by the delegating call');
            $this->assertMatchesRegularExpression(
                '/Refactored\\\\[A-Za-z_][A-Za-z0-9_]*\(\$s, ' . $expectedKnob . '\);/',
                $rewritten,
                'the member rewrite passes the promoted local $s, then its own knob value (' . $expectedKnob . ')',
            );
            $this->assertNotNull((new AstParser())->parseCode($rewritten), 'the rewritten member still parses');
        }
    }

    public function testOptionalHoleAddressingANonStatementSlotRefusesLoudlyAndWritesNothing(): void
    {
        // output-S01 acceptance-2 door, honest shape: AntiUnifier mints
        // optional_block holes only at unmatched STATEMENT positions (the
        // LCS walks statement lists), so a hole addressing a bare-expression
        // slot cannot arise from the real generator — the test drives one
        // there deliberately by rewriting the located hole's path
        // (['stmts', 1] → ['stmts', 0, 'expr']: the slot now holds
        // `send($s)`, an expression, not a statement). The `if ($knob)`
        // gate cannot carry that without deleting the segment again, so the
        // cluster must refuse through the named taxonomy member, zero-write,
        // with the tree-unchanged clause in the verdict itself.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nfunction logIt(\$s) { send(\$s); cleanup(); }\n";
        $srcB = "<?php\nfunction logIt(\$s) { send(\$s); }\n";
        $fileA = $dir . '/a.php';
        $fileB = $dir . '/b.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);
        $preA = (string) file_get_contents($fileA);
        $preB = (string) file_get_contents($fileB);

        $blockA = $this->cloneFunctionBlock($fileA, $srcA, 'logIt');
        $blockB = $this->cloneFunctionBlock($fileB, $srcB, 'logIt');

        $cluster = new Cluster('S01R', [$blockA, $blockB], 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);
        $optional = array_values(array_filter(
            $cluster->holes,
            static fn (Hole $hole): bool => $hole->kind === 'optional_block',
        ));
        $this->assertCount(1, $optional, 'fixture: exactly the trailing cleanup() is the optional hole');
        $cluster->holePaths[$optional[0]->placeholder] = ['stmts', 0, 'expr'];

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('an optional hole at an expression slot must refuse, not silently drop the segment');
        } catch (OptionalBlockApplyRefusal $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('refusing cluster S01R', $message);
            $this->assertStringContainsString('optional hole ' . $optional[0]->placeholder, $message);
            $this->assertStringContainsString('(knob $__O0)', $message);
            $this->assertStringContainsString('addresses stmts/0/expr', $message);
            $this->assertStringContainsString('PhpParser\Node\Expr\FuncCall', $message,
                'the verdict names what the slot actually holds');
            $this->assertStringContainsString('not a statement', $message);
            $this->assertStringContainsString('The tree is unchanged; no files were written.', $message,
                'the loud zero-write clause rides the verdict itself');
        }

        // mutation-reading: any landing at all (window, backup dir, or even a
        // scratch out/ dir) reddens this leg — the refusal precedes every byte.
        $this->assertDirectoryDoesNotExist($dir . '/out');
        $this->assertSame($preA, (string) file_get_contents($fileA), 'the member files are byte-untouched');
        $this->assertSame($preB, (string) file_get_contents($fileB), 'the member files are byte-untouched');
    }

    // ---------------------------------------------------------------
    // output-S46 (php-dup-finder-output-002): the member rewrite KEEPS the
    // declaration and delegates from inside its body. Function_/ClassMethod
    // members get [Stmt\Return_(call)] as the new statement list, a `: void`
    // member a bare Stmt\Expression (a void contract may not return the
    // abstraction's value). A Closure/arrow member — which has no
    // declaration to keep — and a bodyless method (abstract/interface) are
    // refused loudly with zero files touched.
    // ---------------------------------------------------------------

    /** Extract the first block of $kind (optionally named $name) from $src. */
    private function s46Block(string $file, string $src, string $kind, ?string $name = null): Block
    {
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === $kind && ($name === null || $block->name === $name)) {
                return $block;
            }
        }
        $this->fail(sprintf(
            'fixture: no %s block%s extracted from %s',
            $kind,
            $name !== null ? " named {$name}" : '',
            $file,
        ));
    }

    /** Re-parse a rewritten file and return the named class's named method. */
    private function s46MethodOf(string $path, string $class, string $method): Node\Stmt\ClassMethod
    {
        $stmts = (new AstParser())->parseCode((string) file_get_contents($path));
        $this->assertNotNull($stmts, "fixture: {$path} re-parses");
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Class_ && $stmt->name?->toString() === $class) {
                $found = $stmt->getMethod($method);
                $this->assertNotNull($found, "fixture: class {$class} still declares {$method}()");
                return $found;
            }
        }
        $this->fail("fixture: no class {$class} in {$path}");
    }

    /** Assert `php -l` accepts a file (child process, same bar the finding names). */
    private function assertPhpLints(string $path): void
    {
        $lint = shell_exec('php -l ' . escapeshellarg($path) . ' 2>&1');
        $this->assertStringContainsString('No syntax errors', (string) $lint, "php -l on {$path}");
    }

    public function testClassMethodMemberKeepsItsDeclarationAndReturnsTheCall(): void
    {
        // The finding's headline shape: the acceptance said the old output
        // died with php's own `unexpected token "return"` — the class body
        // got a top-level return where the method used to be. Now the
        // method stays, signature intact, and delegates from INSIDE its
        // body (the shape the dry-run hint always promised).
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nclass LedgerA {\n    public function post(\$v, \$w) { logEntry(\$v); sealOne(\$w); }\n}\n";
        $srcB = "<?php\nclass LedgerB {\n    public function post(\$v, \$w) { logEntry(\$v); }\n}\n";
        $fileA = $dir . '/la.php';
        $fileB = $dir . '/lb.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $members = [
            $this->s46Block($fileA, $srcA, 'method', 'post'),
            $this->s46Block($fileB, $srcB, 'method', 'post'),
        ];
        $returned = (new ApplyExtractor())->apply($this->applyReadyCluster('S46RET', $members), $dir . '/out');

        $this->assertSame([$fileA, $fileB], $returned);
        $this->assertPhpLints($fileA);

        // AST check, acceptance's exact wording: no top-level Stmt\Return_
        // anywhere in the class body; the method is still a ClassMethod
        // with its name, both params, public visibility — and one
        // delegating statement.
        $stmts = (new AstParser())->parseCode((string) file_get_contents($fileA));
        $this->assertNotNull($stmts);
        $class = null;
        foreach ($stmts as $stmt) {
            $this->assertNotInstanceOf(
                Node\Stmt\Return_::class,
                $stmt,
                'a file-top-level Return_ is the deleted-declaration shape',
            );
            if ($stmt instanceof Node\Stmt\Class_) {
                $class = $stmt;
            }
        }
        $this->assertInstanceOf(Node\Stmt\Class_::class, $class);
        foreach ($class->stmts as $bodyStmt) {
            $this->assertNotInstanceOf(
                Node\Stmt\Return_::class,
                $bodyStmt,
                'no top-level Return_ in the class body (the output-002 corruption)',
            );
        }

        $post = $this->s46MethodOf($fileA, 'LedgerA', 'post');
        $this->assertCount(2, $post->params, 'the signature survives the rewrite');
        $this->assertTrue($post->isPublic());
        $this->assertCount(1, $post->stmts, 'the body is exactly the delegation');
        $this->assertInstanceOf(Node\Stmt\Return_::class, $post->stmts[0]);
        $call = $post->stmts[0]->expr;
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $call);
        $this->assertInstanceOf(Node\Name\FullyQualified::class, $call->name,
            'the delegation calls through the same fully qualified identity as the hint (S47 law)');
        $this->assertSame('Refactored\\notifyByThreshold', $call->name->toString());
        $this->assertStringNotContainsString('sealOne(', (string) file_get_contents($fileB),
            'member 2 rewrote too (the single-pass law, kept)');
        $this->assertPhpLints($fileB);
    }

    public function testVoidMethodMemberDelegatesWithoutReturning(): void
    {
        // A `: void` declaration may not return the abstraction's value —
        // the plan's "or Stmt\Expression for void" arm. php -l cannot tell
        // the difference (both parse), so the pin is the AST shape itself.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nclass SinkA {\n    public function flushAll(): void { logEntry(); sealOne(); }\n}\n";
        $srcB = "<?php\nclass SinkB {\n    public function flushAll(): void { logEntry(); }\n}\n";
        $fileA = $dir . '/sa.php';
        $fileB = $dir . '/sb.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $members = [
            $this->s46Block($fileA, $srcA, 'method', 'flushAll'),
            $this->s46Block($fileB, $srcB, 'method', 'flushAll'),
        ];
        (new ApplyExtractor())->apply($this->applyReadyCluster('S46VOID', $members), $dir . '/out');

        $flush = $this->s46MethodOf($fileA, 'SinkA', 'flushAll');
        $this->assertInstanceOf(Node\Identifier::class, $flush->returnType, 'the : void return type survives');
        $this->assertSame('void', (string) $flush->returnType->name);
        $this->assertCount(1, $flush->stmts);
        $this->assertInstanceOf(Node\Stmt\Expression::class, $flush->stmts[0],
            'a void member delegates through a bare statement — no Return_');
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $flush->stmts[0]->expr);
        $this->assertPhpLints($fileA);

        $other = $this->s46MethodOf($fileB, 'SinkB', 'flushAll');
        $this->assertInstanceOf(Node\Stmt\Expression::class, $other->stmts[0]);
    }

    public function testFileScopeFunctionMemberKeepsItsDeclarationAndDelegates(): void
    {
        // The function half of the defect: the old rewrite left the file
        // with a top-level `return \Refactored\…;` in place of the
        // function — the declaration vanished, and at include time the
        // return ran before every later statement. Structural proof here;
        // the executable external-caller smoke lives in the new
        // tests/Integration/ApplyExtractionTest.php harness.
        $dir = $this->makeScratchDir();
        $src = "<?php\n"
            . "function performAudit() { logEntry(); sealOne(); }\n"
            . "function laterOne() { echo 'L1'; }\n";
        $file = $dir . '/audit.php';
        $fileOther = $dir . '/other.php';
        file_put_contents($file, $src);
        file_put_contents($fileOther, $src);

        $auditA = $this->s46Block($file, $src, 'function', 'performAudit');
        $auditB = $this->s46Block($fileOther, $src, 'function', 'performAudit');

        (new ApplyExtractor())->apply($this->applyReadyCluster('S46FN', [$auditA, $auditB]), $dir . '/out');

        $this->assertPhpLints($file);
        $stmts = (new AstParser())->parseCode((string) file_get_contents($file));
        $this->assertNotNull($stmts);
        $names = [];
        foreach ($stmts as $stmt) {
            $this->assertNotInstanceOf(Node\Stmt\Return_::class, $stmt,
                'no include-time top-level return survives in the rewritten file');
            if ($stmt instanceof Node\Stmt\Function_) {
                $names[] = $stmt->name->toString();
                if ($stmt->name->toString() === 'performAudit') {
                    $this->assertCount(1, $stmt->stmts, 'the body is exactly the delegation');
                    $this->assertInstanceOf(Node\Stmt\Return_::class, $stmt->stmts[0]);
                    $this->assertInstanceOf(Node\Expr\FuncCall::class, $stmt->stmts[0]->expr);
                }
            }
        }
        $this->assertSame(['performAudit', 'laterOne'], $names,
            'the rewritten function AND the later declaration are both still in the file');
    }

    public function testClosureMemberRefusesTheClusterWithItsFilesUntouched(): void
    {
        // "Closure/arrow members: REFUSE (typed reason)": a closure has no
        // declaration to keep — the only node-local rewrite replaces the
        // callable VALUE with the result of an immediate call at the
        // definition site. The cluster is refused before anything else
        // happens (script posture); both files keep their bytes.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\n\$cbA = function () { logEntry(); sealOne(); };\n";
        $srcB = "<?php\n\$cbB = function () { logEntry(); };\n";
        $fileA = $dir . '/ca.php';
        $fileB = $dir . '/cb.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $members = [
            $this->s46Block($fileA, $srcA, 'closure'),
            $this->s46Block($fileB, $srcB, 'closure'),
        ];
        $this->assertSame('closure', $members[0]->kind, 'fixture: BlockExtractor really mints closure members');

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S46CLO', $members), $dir . '/out');
            $this->fail('expected the closure member to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S46CLO', $e->getMessage());
            $this->assertStringContainsString('closure member', $e->getMessage());
            $this->assertStringContainsString('has no declaration to delegate through', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA));
        $this->assertSame($srcB, (string) file_get_contents($fileB));
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testArrowMemberRefusesTheClusterToo(): void
    {
        // The 'arrow' twin of the refusal (ALL_KINDS mints it; engine-057
        // exempts it from minSize — the taxonomy must cover it by name,
        // not by accident of size).
        $dir = $this->makeScratchDir();
        $srcA = "<?php\n\$quickA = fn () => logEntry();\n";
        $srcB = "<?php\n\$quickB = fn () => sealOne();\n";
        $fileA = $dir . '/aa.php';
        $fileB = $dir . '/ab.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $members = [
            $this->s46Block($fileA, $srcA, 'arrow'),
            $this->s46Block($fileB, $srcB, 'arrow'),
        ];
        $this->assertSame('arrow', $members[0]->kind, 'fixture: BlockExtractor really mints arrow members');

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S46ARR', $members), $dir . '/out');
            $this->fail('expected the arrow member to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S46ARR', $e->getMessage());
            $this->assertStringContainsString('arrow member', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA));
        $this->assertSame($srcB, (string) file_get_contents($fileB));
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testAbstractMethodMemberRefusesTheCluster(): void
    {
        // Extending the refusal taxonomy to the bodyless ClassMethod:
        // there is no body to replace with a delegating one, and the
        // composition this would print (`abstract public function x() {
        // return ...; }`) is text php-parser ACCEPTS while php -l refuses
        // — the S48 re-parse guard is blind to it (verified on the vendor
        // grammar), so the only honest posture is a typed refusal at
        // collection, before any replacement is built.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nclass ReadyA {\n    public function warmUp() { logEntry(); }\n}\n";
        $srcB = "<?php\nclass ReadyB {\n    abstract public function drain();\n}\n";
        $fileA = $dir . '/ra.php';
        $fileB = $dir . '/rb.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $members = [
            $this->s46Block($fileA, $srcA, 'method', 'warmUp'),
            $this->s46Block($fileB, $srcB, 'method', 'drain'),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S46ABS', $members), $dir . '/out');
            $this->fail('expected the abstract member to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S46ABS', $e->getMessage());
            $this->assertStringContainsString('abstract or interface-typed', $e->getMessage());
            $this->assertStringContainsString('drain', $e->getMessage());
            $this->assertStringContainsString($fileB, $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA),
            'the concrete member the plan already handled is NOT applied while the abstract one is refused');
        $this->assertSame($srcB, (string) file_get_contents($fileB));
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testInterfaceMethodMemberRefusesTheCluster(): void
    {
        // The interface twin of the same arm (stmts === null is the
        // predicate; the entry point differs enough to name it).
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nclass ReadyA {\n    public function warmUp() { logEntry(); }\n}\n";
        $srcB = "<?php\ninterface DrainI {\n    public function drain();\n}\n";
        $fileA = $dir . '/ia.php';
        $fileB = $dir . '/ib.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $members = [
            $this->s46Block($fileA, $srcA, 'method', 'warmUp'),
            $this->s46Block($fileB, $srcB, 'method', 'drain'),
        ];

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S46IFACE', $members), $dir . '/out');
            $this->fail('expected the interface member to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S46IFACE', $e->getMessage());
            $this->assertStringContainsString('abstract or interface-typed', $e->getMessage());
            $this->assertStringContainsString($fileB, $e->getMessage());
        }

        $this->assertSame($srcA, (string) file_get_contents($fileA));
        $this->assertSame($srcB, (string) file_get_contents($fileB));
    }

    // ---------------------------------------------------------------
    // output-S45 (php-dup-finder-output-001): the delegating call carries
    // THIS member's own observed expressions, in the parameter order the
    // emitted signature declares — not hole-parameter names (undefined in
    // member scope), not hole-creation order (SignatureBuilder appends the
    // optional_block knobs last), not one identical argument list shared
    // by every member, and never an invented value for a row this member
    // does not have.
    // ---------------------------------------------------------------

    /** The delegating FuncCall inside the named rewritten function. */
    private function s45CallOf(string $path, string $fn): Node\Expr\FuncCall
    {
        $stmts = (new AstParser())->parseCode((string) file_get_contents($path));
        $this->assertNotNull($stmts, "fixture: {$path} re-parses");
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Function_ && $stmt->name->toString() === $fn) {
                $this->assertNotEmpty($stmt->stmts, "fixture: function {$fn} kept its body");
                $inner = $stmt->stmts[0];
                $this->assertTrue($inner instanceof Node\Stmt\Return_ || $inner instanceof Node\Stmt\Expression,
                    "fixture: {$fn}'s body starts with a return or expression statement");
                $expr = $inner->expr;
                $this->assertInstanceOf(Node\Expr\FuncCall::class, $expr,
                    "fixture: {$fn}'s body delegates through a call");
                return $expr;
            }
        }
        $this->fail("fixture: no function {$fn} in {$path}");
    }

    public function testMembersPassTheirOwnObservedLiteralsAtTheCallSites(): void
    {
        // The finding, end to end on the REAL generator chain: guardA/guardB
        // differ in ONE call argument; AntiUnifier holes the argument itself
        // (row = its printed literal). The first life of the builder passed
        // the hole PARAMETER name at every site — live undefined-variable
        // code — and its second passed one identical argument list to both.
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nfunction guardA(\$x) { audit('alpha', \$x); }\n";
        $srcB = "<?php\nfunction guardB(\$x) { audit('beta', \$x); }\n";
        $fileA = $dir . '/a.php';
        $fileB = $dir . '/b.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $cluster = new Cluster('S45LIT', [
            $this->cloneFunctionBlock($fileA, $srcA, 'guardA'),
            $this->cloneFunctionBlock($fileB, $srcB, 'guardB'),
        ], 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);
        $this->assertSame(
            [['stmts', 0, 'expr', 'args', 0, 'value']],
            array_values($cluster->holePaths),
            'fixture: the chain holes the differing argument itself, so the rows are expressions',
        );

        (new ApplyExtractor())->apply($cluster, $dir . '/out');

        // S49b-era update (output-006, disclosed era-flip #1): guardA/guardB
        // both declare the formal $x, so the promoted shared formal leads
        // the call and the observed literal follows — two arguments, arity
        // matching the two-line signature. The defect this test pins (the
        // hole PARAMETER name riding the call, and one shared argument list)
        // stays dead exactly as before.
        $expected = [$fileA => ['guardA', 'alpha'], $fileB => ['guardB', 'beta']];
        foreach ($expected as $file => [$fn, $value]) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertCount(2, $call->args, 'promoted shared formal + one hole, one argument each');
            $this->assertInstanceOf(Node\Expr\Variable::class, $call->args[0]->value,
                'the promoted position passes the member\'s own local $x');
            $this->assertSame('x', $call->args[0]->value->name);
            $this->assertInstanceOf(Node\Scalar\String_::class, $call->args[1]->value);
            $this->assertSame($value, $call->args[1]->value->value);
            $this->assertPhpLints($file);
        }
        $this->assertPhpLints($dir . '/out/Refactored/S45LIT.php');

        // The two defects that lived here are gone for good: the call no
        // longer passes the hole parameter name (undefined in the member),
        // and no literal-0 placeholder rides an argument slot.
        foreach ([$fileA, $fileB] as $file) {
            $rewritten = (string) file_get_contents($file);
            $this->assertStringNotContainsString('$__P0', $rewritten);
            $this->assertStringNotContainsString('(0)', $rewritten);
        }
    }

    public function testIntegerArgumentsAreCanonicalIntNodesAndTheWholeRewriteRuns(): void
    {
        // Three acceptance legs in one honest run: an int row lands as a
        // Node\Scalar\Int_ (the canonical v5 class — the old arm rode
        // Node\Scalar\LNumber, a deprecated alias the v5 parser never
        // mints), every rewritten buffer php -l's, and under
        // declare(strict_types=1) the generated+rewritten code EXECUTES
        // with no TypeError: wrapA delegates wrap(3), wrapB wrap(7).
        $dir = $this->makeScratchDir();
        $srcA = "<?php\ndeclare(strict_types=1);\nfunction wrapA(\$v) { \$s = 1; return mult(3); }\n";
        $srcB = "<?php\ndeclare(strict_types=1);\nfunction wrapB(\$v) { \$s = 1; return mult(7); }\n";
        $fileA = $dir . '/a.php';
        $fileB = $dir . '/b.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $cluster = new Cluster('S45RUN', [
            $this->cloneFunctionBlock($fileA, $srcA, 'wrapA'),
            $this->cloneFunctionBlock($fileB, $srcB, 'wrapB'),
        ], 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);
        $this->assertCount(1, $cluster->holes, 'fixture: the identical statements stay out of the holes');
        $this->assertSame('literal', $cluster->holes[0]->kind);
        $this->assertSame(['3', '7'], $cluster->holes[0]->observedValues,
            'fixture: number rows are printed literals, not quoted strings');

        (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertPhpLints($fileA);
        $this->assertPhpLints($fileB);
        $this->assertPhpLints($dir . '/out/Refactored/S45RUN.php');

        // S49b-era update (output-006, disclosed era-flip #2): wrapA/wrapB
        // both declare the formal $v, so the promoted local leads the call
        // and the canonical Int_ rides position 1. The three legs this test
        // owns — Int_ (never the deprecated LNumber alias), php -l, and the
        // executed strict_types smoke — all survive the promotion verbatim.
        $callA = $this->s45CallOf($fileA, 'wrapA');
        $callB = $this->s45CallOf($fileB, 'wrapB');
        $this->assertCount(2, $callA->args, 'promoted $v + the int hole');
        $this->assertInstanceOf(Node\Expr\Variable::class, $callA->args[0]->value);
        $this->assertSame('v', $callA->args[0]->value->name);
        $argA = $callA->args[1]->value;
        $argB = $callB->args[1]->value;
        $this->assertSame(Node\Scalar\Int_::class, get_class($argA),
            'the deprecated LNumber alias must never ride new output');
        $this->assertSame(3, $argA->value);
        $this->assertSame(7, $argB->value);

        // Runtime smoke: a real child process, exact stdout — any warning
        // or TypeError fails the match. mult() is global and unqualified,
        // so it resolves through the Refactored namespace fallback.
        $run = $dir . '/run.php';
        file_put_contents($run, "<?php\nfunction mult(int \$p): int { return \$p * 2; }\n"
            . 'require ' . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n"
            . 'require ' . var_export($fileA, true) . ";\n"
            . 'require ' . var_export($fileB, true) . ";\n"
            . "echo wrapA(0) . ',' . wrapB(0) . PHP_EOL;\n");
        $out = (string) shell_exec('php ' . escapeshellarg($run) . ' 2>&1');
        $this->assertSame("6,14\n", $out);
    }

    public function testBareConstantOrClassNameRowsRefuseTheClusterInsteadOfBindingAsTheirOwnName(): void
    {
        // O-02 (output-002, HH 120): the ConstFetch arm used to hand back
        // String_($name) for any non-tri-state name, so a `mark(SOME_CONST)`
        // member landed `helper('SOME_CONST')` — the constant's VALUE
        // silently replaced by its own NAME, lint-green. The arm now
        // refuses in the extractor's own voice, like the missing-row and
        // not-a-single-expression arms beside it; the plan's class-name
        // half (`Alpha\Thing`, a fetch that would fatal at the call site)
        // refuses on the same arm, each member's own row carrying its own
        // diagnostic.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('O02REF', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->holes = [
            new Hole('__P0', 'name', ['SOME_CONST', 'Alpha\Thing']),
        ];
        (new SignatureBuilder())->buildSignature($cluster);
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected a loud refusal for the defined-constant hole row');
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('refusing cluster O02REF', $msg);
            $this->assertStringContainsString('hole __P0', $msg);
            $this->assertStringContainsString('reads as the constant SOME_CONST', $msg,
                'the refusal names the offending constant the row reads as');
            $this->assertStringContainsString('never rewritten to its own name', $msg);
            $this->assertStringContainsString('no files were written', $msg);
        }

        $this->assertFileDoesNotExist($dir . '/out/Refactored/O02REF.php',
            'the refusal is zero-write: no artifact lands');
        $this->assertStringNotContainsString('Refactored\\', (string) file_get_contents($file),
            'the member file keeps its original bytes — no corrupted call landed');

        // The class-name half: with member A's row made honest (a quoted
        // literal — the plan's `mark('literal string')` contrast rides),
        // member B's bare `Alpha\Thing` row refuses on the same arm.
        $clusterB = new Cluster('O02CL', $blocks, 0.9, false);
        $clusterB->generalizedAst = $blocks[0]->ast;
        $clusterB->holes = [
            new Hole('__P0', 'name', ["'literal string'", 'Alpha\Thing']),
        ];
        (new SignatureBuilder())->buildSignature($clusterB);
        $clusterB->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];

        try {
            (new ApplyExtractor())->apply($clusterB, $dir . '/out2');
            $this->fail('expected a loud refusal for the class-name hole row');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster O02CL', $e->getMessage());
            $this->assertStringContainsString('reads as the constant Alpha\Thing', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir . '/out2/Refactored/O02CL.php');
    }

    public function testTriStateRowsStillRideTheApplyPathAsFetchedConstants(): void
    {
        // O-02 carved the refusal at the NON-tri-state branch only:
        // true/false/null ARE constants, and the honest argument is the
        // fetch itself. A bare `true` row must land as ConstFetch, never as
        // the string 'true' (the coercion this step removes) and never as a
        // refusal (the tri-state ride is untouched).
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('O02TRI', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->holes = [
            new Hole('__P0', 'name', ['true', 'false']),
        ];
        (new SignatureBuilder())->buildSignature($cluster);
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];

        (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertFileExists($dir . '/out/Refactored/O02TRI.php');

        foreach (['notifyA' => 'true', 'notifyB' => 'false'] as $fn => $const) {
            $fetches = array_values(array_filter(
                $this->s45CallOf($file, $fn)->args,
                static fn ($arg): bool => $arg->value instanceof Node\Expr\ConstFetch,
            ));
            $this->assertCount(1, $fetches, "{$fn}: the row rides as the fetch it parsed to");
            $this->assertSame($const, $fetches[0]->value->name->toLowerString());
        }
        $this->assertPhpLints($file);
    }

    public function testArgumentsFollowTheEmittedSignatureEvenWhenHolesWereCreatedOutOfOrder(): void
    {
        // SignatureBuilder declares required parameters first and appends
        // the optional_block knobs LAST. Building the call in hole-CREATION
        // order would bind each value to the wrong parameter whenever the
        // holes were not created required-first — the finding's silent data
        // corruption. This cluster is primed in exactly that worst order
        // (knob hole first). The required rows are quoted string literals;
        // a BARE name row would refuse the cluster outright as an
        // unresolvable constant fetch (O-02 — see
        // testBareNameRowsRefuseTheClusterInsteadOfBindingAsTheirOwnName).
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('S45ORD', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->holes = [
            new Hole('__O0', 'optional_block', ['send("admin", $u);', '']),
            new Hole('__P0', 'name', ["'Alpha\\Thing'", "'Beta\\Thing'"]),
        ];
        (new SignatureBuilder())->buildSignature($cluster);
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];

        (new ApplyExtractor())->apply($cluster, $dir . '/out');

        // S49b-era update (output-006, disclosed era-flip #3): the
        // twoMemberFile members both declare ($u, $s), so the promoted
        // shared formals lead both the signature and every call — arity is
        // 4 everywhere (2 promoted + required hole + appended knob). The
        // ordering defect this test owns stays pinned verbatim: the knob
        // hole was CREATED first but must ride LAST, after the required
        // hole that was created second.
        $perMember = [
            'notifyA' => ['Alpha\Thing', 'true'],
            'notifyB' => ['Beta\Thing', 'false'],
        ];
        foreach ($perMember as $fn => [$row, $knob]) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertCount(4, $call->args, '2 promoted + required hole + knob — arity matches the signature');
            $this->assertSame(['u', 's'], [$call->args[0]->value->name, $call->args[1]->value->name],
                'the promoted shared formals ride the member\'s own locals, in declaration order');
            $this->assertInstanceOf(Node\Scalar\String_::class, $call->args[2]->value,
                'a string-literal row lands as the literal, never as a constant fetch');
            $this->assertSame($row, $call->args[2]->value->value);
            $this->assertInstanceOf(Node\Expr\ConstFetch::class, $call->args[3]->value);
            $this->assertSame($knob, $call->args[3]->value->name->toLowerString(),
                'the knob is switched by THIS member (first row present, second missing)');
        }
        $this->assertPhpLints($file);

        // Structural equality with the emitted signature, read from the
        // artifact itself (nikic printer, not regex): required parameter
        // first, bool knob second with its false default. The artifact
        // declares inside namespace Refactored — descend into it.
        $stmts = (new AstParser())->parseCode((string) file_get_contents($dir . '/out/Refactored/S45ORD.php'));
        $this->assertNotNull($stmts);
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $stmts = $stmt->stmts;
                break;
            }
        }
        $function = null;
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Function_) {
                $function = $stmt;
            }
        }
        $this->assertInstanceOf(Node\Stmt\Function_::class, $function);
        $this->assertCount(4, $function->params, 'call arity == signature arity');
        $this->assertSame(['u', 's', '__P0', '__O0'], array_map(
            static fn (Node\Param $param): string => $param->var->name,
            $function->params,
        ), 'promoted shared formals lead, required hole next, knob last (S49b order law)');
        $this->assertInstanceOf(Node\Identifier::class, $function->params[3]->type);
        $this->assertSame('bool', $function->params[3]->type->name);
        $this->assertInstanceOf(Node\Expr\ConstFetch::class, $function->params[3]->default);
        $this->assertSame('false', $function->params[3]->default->name->toLowerString());
    }

    public function testRequiredHoleWithoutAnObservedRowForAMemberRefusesTheCluster(): void
    {
        // A MISSING row (canonical '', S27) for a REQUIRED hole means this
        // member had nothing at that position. The old builder passed the
        // parameter name regardless — an invented argument; the loud
        // zero-write taxonomy refuses instead.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('S45MIS', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->holes = [new Hole('__P0', 'literal', ["'admin'", ''])];
        (new SignatureBuilder())->buildSignature($cluster);
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];
        $untouched = (string) file_get_contents($file);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected a loud refusal for the member with no observed value');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S45MIS', $e->getMessage());
            $this->assertStringContainsString('__P0', $e->getMessage());
            $this->assertStringContainsString('notifyB', $e->getMessage());
            $this->assertStringContainsString('no observed value', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertSame($untouched, (string) file_get_contents($file),
            'the member file stays byte-identical through the refusal');
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S45MIS.php');
    }

    public function testRequiredHoleRowThatDoesNotReadAsOneExpressionRefusesTheCluster(): void
    {
        // The AntiUnifier repr fallback prints '<ShortType>' for nodes it
        // cannot render; if such a row (or any statement-shaped fragment)
        // reaches a REQUIRED hole slot, there is no honest argument to
        // pass. Refuse with the php-parser reason, touch nothing.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->twoMemberFile($dir);

        $cluster = new Cluster('S45JNK', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->holes = [new Hole('__P0', 'literal', ["'admin'", '<ShortType>'])];
        (new SignatureBuilder())->buildSignature($cluster);
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];
        $untouched = (string) file_get_contents($file);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected a loud refusal for the unparseable observed row');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing cluster S45JNK', $e->getMessage());
            $this->assertStringContainsString('__P0', $e->getMessage());
            $this->assertStringContainsString('does not read as a single expression', $e->getMessage());
            $this->assertStringContainsString('no files were written', $e->getMessage());
        }

        $this->assertSame($untouched, (string) file_get_contents($file));
        $this->assertFileDoesNotExist($dir . '/out/Refactored/S45JNK.php');
    }

    // ---------------------------------------------------------------
    // output-S49b (php-dup-finder-output-006, joint landing with S49a):
    // the promoted shared formals reach the CODE. The planning walk now
    // reads, parses, locates (and hydrates) every member before deriving
    // the promotion set ONCE — with the same reserved-name projection the
    // signature renderer used (SignatureBuilder::renderedHoleVars) — and
    // every delegating call prepends the member's own locals. Artifact
    // parameters (promoted + required holes + knobs) and call arguments
    // (promoted locals + observed rows + knobs) agree by construction;
    // these pins vouch for each arm of that equality, the apply door's
    // promotion semantics, the honest-evidence rule (unloaded ASTs are
    // hydrated from the located declaration, never guessed from null),
    // and the executed strict_types behaviour the finding demanded.
    // ---------------------------------------------------------------

    /**
     * The finding's own shape (PDREF S1 acceptance): two members sharing
     * their formals ($value, $user) and differing only in one call
     * argument, unified and signature-built through the REAL chain.
     *
     * @return array{0: Cluster, 1: string, 2: string} cluster, fileA, fileB
     */
    private function s49SharedFormalCluster(string $dir, string $id): array
    {
        $srcA = "<?php\ndeclare(strict_types=1);\nfunction mailHigh(\$value, \$user) { return dispatch(\$user, 'high', \$value); }\n";
        $srcB = "<?php\ndeclare(strict_types=1);\nfunction mailLow(\$value, \$user) { return dispatch(\$user, 'low', \$value); }\n";
        $fileA = $dir . '/a.php';
        $fileB = $dir . '/b.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $cluster = new Cluster($id, [
            $this->cloneFunctionBlock($fileA, $srcA, 'mailHigh'),
            $this->cloneFunctionBlock($fileB, $srcB, 'mailLow'),
        ], 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);
        return [$cluster, $fileA, $fileB];
    }

    /** The Function_ node inside a generated artifact (namespace descent). */
    private function s49ArtifactFunction(string $path): Node\Stmt\Function_
    {
        $stmts = (new AstParser())->parseCode((string) file_get_contents($path));
        $this->assertNotNull($stmts, "fixture: artifact {$path} re-parses");
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $stmts = $stmt->stmts;
                break;
            }
        }
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Function_) {
                return $stmt;
            }
        }
        $this->fail("fixture: no function in artifact {$path}");
    }

    /** Executed smoke over a shared-formal rewrite: exact child stdout. */
    private function s49RunSmoke(string $dir, string $bootstrapPath): string
    {
        $run = $dir . '/run.php';
        file_put_contents($run, "<?php\nfunction dispatch(\$u, \$k, \$v) { return \$u . ':' . \$k . ':' . \$v; }\n"
            . 'require ' . var_export($bootstrapPath, true) . ";\n"
            . 'require ' . var_export($dir . '/a.php', true) . ";\n"
            . 'require ' . var_export($dir . '/b.php', true) . ";\n"
            . "echo mailHigh('V', 'U') . ',' . mailLow('W', 'T') . PHP_EOL;\n");
        return (string) shell_exec('php ' . escapeshellarg($run) . ' 2>&1');
    }

    public function testPromotedFormalsLandInTheGeneratedSignatureAndAtEveryCallSite(): void
    {
        // The finding end to end (php-dup-finder-output-006 verbatim:
        // "generated function declares the intersected formals, each
        // rewritten call site passes the member's own locals"), executed
        // under strict_types — pre-S49a the abstraction read $value/$user
        // as FREE VARIABLES and every rewritten call was live broken code.
        $dir = $this->makeScratchDir();
        [$cluster, $fileA, $fileB] = $this->s49SharedFormalCluster($dir, 'S49PS1');
        // output-S37 re-pin: the builder renders signatures on one line, so
        // the leading promoted formals are pinned in the single-line shape.
        $this->assertMatchesRegularExpression('/\(\$value, \$user, /', (string) $cluster->signature,
            'fixture: the promoted shared formals lead the emitted signature');

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertSame([$fileA, $fileB], $returned);

        $function = $this->s49ArtifactFunction($dir . '/out/Refactored/S49PS1.php');
        $this->assertSame(['value', 'user'], [
            $function->params[0]->var->name,
            $function->params[1]->var->name,
        ], 'the abstraction declares the members\' shared formals as its first parameters');

        $per = [$fileA => ['mailHigh', 'high'], $fileB => ['mailLow', 'low']];
        foreach ($per as $file => [$fn, $row]) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertSame(['value', 'user'], [
                $call->args[0]->value->name,
                $call->args[1]->value->name,
            ], "the {$fn} call site passes the member's own promoted locals");
            $this->assertInstanceOf(Node\Scalar\String_::class, $call->args[2]->value,
                'the hole position still passes THIS member\'s observed row');
            $this->assertSame($row, $call->args[2]->value->value);
            $this->assertSame(count($function->params), count($call->args),
                "the {$fn} call binds every declared parameter");
            $this->assertPhpLints($file);
        }
        $this->assertPhpLints($dir . '/out/Refactored/S49PS1.php');

        $out = $this->s49RunSmoke($dir, $dir . '/out/Refactored/_autoload.php');
        $this->assertSame("U:high:V,T:low:W\n", $out,
            'the rewritten pair executes: promoted locals bind through the whole rewrite');
    }

    public function testDivergingFormalNamesPromoteNothingAtTheCallSites(): void
    {
        // The prefix law's negative arm seen through the apply door:
        // position 0 already disagrees by name ($first vs $other), so
        // NOTHING is promoted — the call keeps the pure hole-only family
        // and no argument can shift into a parameter the artifact never
        // declared. (The shared $rest at position 1 must NOT sneak in:
        // prefix, not subset.)
        //
        // output-S03 era-maintenance (disclosed): the bodies used to read
        // $first at call position 1 — a name the emitted signature never
        // binds (the divergence hole landed on the PARAMETER slot, not the
        // body reference), so the old landing silently evaluated an
        // undefined variable. That is the class the new free-variable door
        // refuses, and it was never executed by this pin; the corpus reads
        // no formal now, which changes nothing the law under test asserts
        // (holes, params, call rows and positions are identical).
        $dir = $this->makeScratchDir();
        $srcA = "<?php\nfunction checkA(\$first, \$rest) { return tally(5); }\n";
        $srcB = "<?php\nfunction checkB(\$other, \$rest) { return tally(9); }\n";
        $fileA = $dir . '/a.php';
        $fileB = $dir . '/b.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);

        $cluster = new Cluster('S49NEG', [
            $this->cloneFunctionBlock($fileA, $srcA, 'checkA'),
            $this->cloneFunctionBlock($fileB, $srcB, 'checkB'),
        ], 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);
        $this->assertStringNotContainsString("\$first,", (string) $cluster->signature,
            'fixture: no promoted line survives the position-0 divergence');

        (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $function = $this->s49ArtifactFunction($dir . '/out/Refactored/S49NEG.php');
        $paramNames = array_map(static fn (Node\Param $p): string => (string) $p->var->name, $function->params);
        $this->assertNotContains('first', $paramNames);
        $this->assertNotContains('other', $paramNames);
        $this->assertNotContains('rest', $paramNames,
            'position 1 ($rest) is name-equal but must NOT sneak in: prefix law, not subset');
        foreach ([$fileA => ['checkA', 5], $fileB => ['checkB', 9]] as $file => [$fn, $int]) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertCount(count($function->params), $call->args,
                "{$fn}: the two hole rows ride the two declared parameters, nothing promoted leads");
            $this->assertInstanceOf(Node\Scalar\Int_::class, $call->args[1]->value,
                'the literal divergence rides position 1 exactly as the signature declares');
            $this->assertSame($int, $call->args[1]->value->value);
        }
        $this->assertPhpLints($fileA);
        $this->assertPhpLints($fileB);
    }

    public function testEmittedSignatureDeclaresExactlyWhatEveryCallSitePasses(): void
    {
        // The handoff's arity-invariant law made executable over three
        // shapes: promoted+hole, promoted+hole+knob, and hole-only. For
        // every apply-eligible cluster the artifact's declared parameters
        // and each rewritten call's arguments agree 1:1 positionally —
        // the equality S49b derives by construction, pinned from the
        // outside rather than asserted internally.
        $dirA = $this->makeScratchDir();
        [$clusterA, $fileA1, $fileA2] = $this->s49SharedFormalCluster($dirA, 'S49AR1');
        (new ApplyExtractor())->apply($clusterA, $dirA . '/out');
        $paramsA = $this->s49ArtifactFunction($dirA . '/out/Refactored/S49AR1.php')->params;
        foreach ([$fileA1 => 'mailHigh', $fileA2 => 'mailLow'] as $file => $fn) {
            $this->assertSame(count($paramsA), count($this->s45CallOf($file, $fn)->args),
                "shape (a): {$fn} binds every declared parameter");
        }

        $dirB = $this->makeScratchDir();
        [$fileB, $blocksB] = $this->twoMemberFile($dirB);
        $clusterB = new Cluster('S49AR2', $blocksB, 0.9, false);
        $clusterB->generalizedAst = $blocksB[0]->ast;
        $clusterB->holes = [
            new Hole('__O0', 'optional_block', ['send("admin", $u);', '']),
            new Hole('__P0', 'name', ["'Alpha\\Thing'", "'Beta\\Thing'"]),
        ];
        (new SignatureBuilder())->buildSignature($clusterB);
        $clusterB->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];
        (new ApplyExtractor())->apply($clusterB, $dirB . '/out');
        $paramsB = $this->s49ArtifactFunction($dirB . '/out/Refactored/S49AR2.php')->params;
        foreach (['notifyA', 'notifyB'] as $fn) {
            $this->assertSame(count($paramsB), count($this->s45CallOf($fileB, $fn)->args),
                "shape (b): {$fn} — promoted + required + knob on both sides");
        }
        $this->assertCount(4, $paramsB);

        $dirC = $this->makeScratchDir();
        $srcC1 = "<?php\nfunction soloA(\$k) { return keep(1); }\n";
        $srcC2 = "<?php\nfunction soloB(\$k) { return keep(2); }\n";
        $fileC1 = $dirC . '/a.php';
        $fileC2 = $dirC . '/b.php';
        file_put_contents($fileC1, $srcC1);
        file_put_contents($fileC2, $srcC2);
        $clusterC = new Cluster('S49AR3', [
            $this->cloneFunctionBlock($fileC1, $srcC1, 'soloA'),
            $this->cloneFunctionBlock($fileC2, $srcC2, 'soloB'),
        ], 0.9, false);
        (new AntiUnifier())->unify($clusterC);
        (new SignatureBuilder())->buildSignature($clusterC);
        (new ApplyExtractor())->apply($clusterC, $dirC . '/out');
        $paramsC = $this->s49ArtifactFunction($dirC . '/out/Refactored/S49AR3.php')->params;
        $this->assertCount(2, $paramsC, 'shape (c): promoted $k + one hole');
        foreach ([$fileC1 => 'soloA', $fileC2 => 'soloB'] as $file => $fn) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertSame(count($paramsC), count($call->args));
            $this->assertSame('k', $call->args[0]->value->name);
        }
    }

    public function testUnloadedMemberAstsAreHydratedFromTheLocatedDeclarations(): void
    {
        // The lazyAst world: a cluster handed to the apply door may have
        // lost its member ASTs AFTER the signature was built (workers drop
        // them; rebaseClusters re-anchors only content-bound members up to
        // the fork boundary). Promoting from null would derive NOTHING and
        // desync the call against the signature's promoted lines — the
        // loud ArgumentCountError class. Phase one of the plan hydrates
        // each unloaded AST from the located declaration node in the fresh
        // tree of the very file about to be rewritten (Block::$ast is
        // public-mutable by design; this is the loader idiom, narrower
        // than a re-anchor). Acceptance, verbatim from the handoff: a
        // cluster whose members were unloaded-then-re-anchored still
        // passes the arity and RUNS.
        $dir = $this->makeScratchDir();
        [$cluster, $fileA, $fileB] = $this->s49SharedFormalCluster($dir, 'S49REA');
        // output-S37 re-pin: single-line render — promoted formals leading
        // the parameter list is the property this fixture pins.
        $this->assertMatchesRegularExpression('/\(\$value, \$user, /', (string) $cluster->signature,
            'fixture: the signature carries the promoted formals (built while ASTs were loaded)');

        foreach ($cluster->members as $member) {
            $member->ast = null;
        }

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertSame([$fileA, $fileB], $returned);

        $function = $this->s49ArtifactFunction($dir . '/out/Refactored/S49REA.php');
        foreach ([$fileA => 'mailHigh', $fileB => 'mailLow'] as $file => $fn) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertSame(['value', 'user'], [
                $call->args[0]->value->name,
                $call->args[1]->value->name,
            ], "promotion survived the AST drop at {$fn} (hydrated from the located declaration)");
            $this->assertSame(count($function->params), count($call->args),
                "the unloaded-then-hydrated cluster keeps arity at {$fn}");
        }

        $out = $this->s49RunSmoke($dir, $dir . '/out/Refactored/_autoload.php');
        $this->assertSame("U:high:V,T:low:W\n", $out,
            'and the hydrated rewrite RUNS — not just lints');
    }

    public function testAHoleRenderedNameStopsPromotionAtTheApplyDoorToo(): void
    {
        // S49a's collision law (a hole that RENDERS the name `$u` reserves
        // it; the prefix stops there) must hold at the apply door as well.
        // The door derives the promotion set through the same shared
        // projection SignatureBuilder used — re-deriving with an empty
        // reserved set would prepend the members' locals while the emitted
        // signature declares only the hole: extra arguments into a
        // one-parameter strict_types function, the silent shifted-argument
        // corruption class the S49a handoff named.
        //
        // output-S03 era-maintenance (disclosed): the fixture's condition
        // used to read $s (if ($s > 10)), while the emitted signature
        // declares ONLY $u — the landed artifact silently read a local that
        // exists in no scope it runs in. That is the exact class the new
        // free-variable door refuses, so the collision corpus moved its
        // condition read onto $u (bound through the hole projection). The
        // pins below are untouched: collision → prefix stop, $s
        // undeclared, one hole parameter, one-row call.
        $dir = $this->makeScratchDir();
        $src = "<?php\n"
            . "function notifyA(\$u, \$s) { if (\$u > 10) { send(\"admin\", \$u); } }\n"
            . "function notifyB(\$u, \$s) { if (\$u > 20) { send(\"moderator\", \$u); } }\n";
        $file = $dir . '/two.php';
        file_put_contents($file, $src);
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $blocks = [];
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'function') {
                $blocks[] = $block;
            }
        }
        $this->assertCount(2, $blocks);

        $cluster = new Cluster('S49COL', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $collision = new Hole('__P0', 'literal', ['"admin"', '"moderator"']);
        $collision->suggestedName = '$u';
        $cluster->holes = [$collision];
        (new SignatureBuilder())->buildSignature($cluster);
        $this->assertStringNotContainsString("\$s,", (string) $cluster->signature,
            'fixture: the position-0 collision stops the prefix, so $s is never declared either');
        $cluster->holePaths = ['__P0' => ['stmts', 0, 'stmts', 0, 'expr', 'args', 0, 'value']];

        (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $function = $this->s49ArtifactFunction($dir . '/out/Refactored/S49COL.php');
        $this->assertCount(1, $function->params, 'one hole parameter, nothing promoted (signature side)');
        $this->assertSame('u', $function->params[0]->var->name,
            'the hole keeps its rendered name; the promotion yielded it');
        foreach (['notifyA', 'notifyB'] as $fn) {
            $call = $this->s45CallOf($file, $fn);
            $this->assertCount(1, $call->args, 'the door passes the row only — no promoted locals the signature lacks');
            $this->assertInstanceOf(Node\Scalar\String_::class, $call->args[0]->value);
        }
        $this->assertPhpLints($file);
    }

    // ---------------------------------------------------------------
    // output-S03 (php-dup-finder-output-003): the free-variable door.
    // A hoisted artifact whose body READS a name the emitted signature
    // never binds — and that the hoist itself never declares — lands as
    // a silently wrong function (the repro answers 'cold' where the
    // member answered '1hot'). The door at the planRewrites seam
    // refuses with the named family voice and writes zero bytes; every
    // legitimately-bound read (promoted formals, hole projections,
    // signature-bound knob positions, in-region declarations,
    // superglobals) still lands. The old $this leg of that roster is
    // CLOSED (O-05 / php-dup-finder-output-005): a hoisted body reading
    // the member's object now answers through its own named sibling
    // {@see ThisContextApplyRefusal}, refused before any byte is written.
    // ---------------------------------------------------------------

    /**
     * Hand-primed door corpus: two same-shape members, template = the
     * first member, signature/holePaths set so apply() reaches the seam
     * (the applyReadyCluster shape — holes stay empty, a legal zero-row
     * call), only the BODY varies per arm.
     */
    private function s03DoorCluster(string $dir, string $body, string $signature): Cluster
    {
        $src = "<?php\nfunction s03A(\$u, \$s) { {$body} }\nfunction s03B(\$u, \$s) { {$body} }\n";
        $file = $dir . '/two.php';
        file_put_contents($file, $src);
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $blocks = [];
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'function') {
                $blocks[] = $block;
            }
        }
        $this->assertCount(2, $blocks, 'fixture: two same-shape members');

        $cluster = new Cluster('S03D', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->signature = $signature;
        $cluster->holePaths = ['__P0' => ['stmts', 0]];
        return $cluster;
    }

    public function testTheDoorRefusesAMemberLocalReadByItsFreeVariableVoice(): void
    {
        // The finding's own class, acceptance-1: the region reads $row,
        // which was ASSIGNED ABOVE it in each member — at landing time
        // no scope the artifact runs in declares it. The hoist is not
        // obliged to carry it (that is the promotion law's business);
        // the door is obliged to refuse when it does not.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dir, 'return $row[\'n\'];', 'function s03($u, $s): mixed');
        $pre = (string) file_get_contents($dir . '/two.php');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('a hoisted read of $row, bound by nothing the artifact emits, must refuse — not land a function that answers off an undefined variable');
        } catch (FreeVariableApplyRefusal $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('refusing cluster S03D', $message);
            $this->assertStringContainsString('free-variable: $row', $message,
                'the voice names the free read with its sigil — the finding example verbatim');
            $this->assertStringContainsString('The tree is unchanged; no files were written.', $message,
                'the loud zero-write clause rides the verdict itself');
        }

        $this->assertDirectoryDoesNotExist($dir . '/out', 'the refusal precedes every byte');
        $this->assertSame($pre, (string) file_get_contents($dir . '/two.php'), 'the member file is byte-untouched');
    }

    public function testTheDoorRefusesAForEachKeyThatLivesInTheMemberLoopNotTheHoist(): void
    {
        // Acceptance-1 provider arm: the $k of a loop ABOVE the extracted
        // region is a member local once the region lands — a read of it
        // in the hoisted body is the defect, not a binding.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dir, 'return $k + $s;', 'function s03($u, $s): mixed');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('the foreach key of the member loop must not survive into the hoist as a silent free read');
        } catch (FreeVariableApplyRefusal $e) {
            $this->assertMatchesRegularExpression('/free-variable: \$k —/', $e->getMessage(),
                'exactly the key is named — $s rides the signature and stays out of the verdict');
        }
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testTheDoorRefusesACompoundAssignedMemberLocal(): void
    {
        // Assignments MUTATE what they target: `$sum += 1` without an
        // in-region declaration of $sum reads a member local (the same
        // defect under a different grammar). A bare `$target = …` inside
        // the region instead CREATES the variable (next test).
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dir, '$sum += 1; return $sum . $u . $s;', 'function s03($u, $s): mixed');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('a compound assignment to an undeclared name is a free read — the hoist would start from nothing');
        } catch (FreeVariableApplyRefusal $e) {
            $this->assertStringContainsString('free-variable: $sum', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testTheDoorNamesEveryFreeReadOnceAndSorted(): void
    {
        // The verdict is the operator's whole diagnosis: every free read,
        // deduplicated, in one sorted list (source order of reads is
        // neither stable nor readable).
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            '$q = 1; return $zeta + $alpha + $q + $zeta;',
            'function s03($u, $s): mixed',
        );

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('two free reads must refuse');
        } catch (FreeVariableApplyRefusal $e) {
            $this->assertMatchesRegularExpression('/free-variable: \$alpha, \$zeta —/', $e->getMessage(),
                'sorted once, despite $zeta being read first and twice');
        }
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testTheDoorRefusesDynamicVariableNamesConservatively(): void
    {
        // A runtime-computed local's NAME cannot travel with the hoist,
        // and refusing on $$x costs nothing sound (the walk still sees
        // the inner expression: $name here is declared in-region and is
        // NOT what the verdict names).
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dir, '$name = \'x\'; return $$name;', 'function s03($u, $s): mixed');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            // NOTE: this fixture's member bodies legitimately land under
            // the door iff the dynamic read is refused — the sentence
            // below fails the test when the conservative arm ever leaks.
            $this->fail('a dynamic-variable read must refuse-conservatively');
        } catch (FreeVariableApplyRefusal $e) {
            $this->assertStringContainsString('free-variable: ${dynamic}', $e->getMessage());
            $this->assertStringNotContainsString('free-variable: $name', $e->getMessage(),
                'the in-region declaration is a declaration, not a free read');
        }
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testANonCapturingCatchNeitherBindsNorCrashesTheWalk(): void
    {
        // output-S03 fix1 (r1-M1): php-parser 5 types Catch_::$var as
        // ?Variable — a PHP 8.0+ legal `catch (\Exception)` without a
        // capture variable parses var === null. Unguarded, the walk
        // TypeError-crashed the door instead of speaking its named-
        // refusal surface. Mutation-reading: revert the keyVar-idiom
        // guard and THIS arm reddens with
        // 'TypeError: scanArtifactNode(): Argument #1 ($node) must be of
        // type PhpParser\Node, null given' — the guard is load-bearing.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            '$t = 1; try { f(); } catch (\Exception) { g(); } return $t;',
            'function s03($u, $s): mixed',
        );

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'the non-capturing catch binds nothing and reads nothing — a sound corpus lands');
        $this->assertPhpLints($dir . '/out/Refactored/S03D.php');
    }

    public function testSuperglobalsInRegionDeclarationsAndBoundFormalsPassTheDoor(): void
    {
        // The precision arms (the no-sledgehammer half of acceptance-2):
        // $_GET/$_SERVER/$_REQUEST are context (fix1, r1-m1: the roster
        // is ALL NINE engine-bound names — $_REQUEST was the missing
        // one; a sound hoist reading it must never be refused), $t is
        // created inside the region, $u/$s ride the signature — a corpus
        // of only bound reads lands.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            '$t = $_GET[\'x\'] ?? \'\'; $t .= $_SERVER[\'HTTP_HOST\']; $t .= $_REQUEST[\'q\'] ?? \'\'; return $t . $u . $s;',
            'function s03($u, $s): mixed',
        );

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'the door is a door, not a wall — bound corpora still hoist');
        $this->assertPhpLints($dir . '/out/Refactored/S03D.php');
        $this->assertPhpLints($dir . '/two.php');
    }

    public function testSignatureBoundKnobReadsPassTheDoor(): void
    {
        // Contract-5 interplay with output-S01: a knob is emitted INTO
        // the signature, so reading it is reading a declared parameter —
        // never a free variable. (The real If_-gate interplay rides the
        // OptionalBlocksTest charge pin in the gate.)
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            'if ($includeFee) { return $u; } return $s;',
            'function s03($u, $s, bool $includeFee = false): mixed',
        );

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'the knob position is signature-bound; the door must let it read');
        $this->assertStringContainsString('$includeFee', (string) file_get_contents($dir . '/out/Refactored/S03D.php'));
    }

    public function testTheDoorRefusesAHoistedThisReadByItsOwnNamedVoice(): void
    {
        // O-05 (php-dup-finder-output-005) FLIPS the old
        // testThisContextStaysToleratedThroughTheDoor pin — same fixture,
        // inverted verdict. That pin claimed the $this legs were "beside"
        // the door; the door itself promised $this rides the caller.
        // Nothing rides: buildFunctionFile emits a plain namespace-level
        // function and no call binds $this inside it, so the tolerated
        // posture was the silent-artifact defect the finding counted —
        // the same body now refuses, loudly, with zero bytes written.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dir, 'return strlen($u) + ($this->lim ?? 0);', 'function s03($u, $s): mixed');
        $pre = (string) file_get_contents($dir . '/two.php');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('a hoisted $this read lands an artifact whose object is nothing — the context door must refuse it');
        } catch (ThisContextApplyRefusal $e) {
            $this->assertStringContainsString('refusing cluster S03D', $e->getMessage());
            $this->assertStringContainsString('this-context: $this', $e->getMessage(),
                'the voice names the context leg beside its own prefix');
            $this->assertStringContainsString('The tree is unchanged; no files were written.', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($dir . '/out', 'the refusal precedes every byte');
        $this->assertSame($pre, (string) file_get_contents($dir . '/two.php'), 'the member file is byte-untouched');
    }

    /**
     * O-05 acceptance corpus: two CLASS-METHOD members of the same shape
     * in one file, hand-primed to the planRewrites seam exactly like
     * {@see s03DoorCluster()} — the body arm varies ($this-reading for
     * the refusal pin, $this-free for the N2 positive control).
     */
    private function o05MethodDoorCluster(string $dir, string $body = 'return $u . $s . $this->tag;'): Cluster
    {
        $src = "<?php\nclass O05GateA {\n    public function carry(\$u, \$s) { {$body} }\n}\n"
             . "class O05GateB {\n    public function carry(\$u, \$s) { {$body} }\n}\n";
        $file = $dir . '/gates.php';
        file_put_contents($file, $src);
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $blocks = [];
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'method') {
                $blocks[] = $block;
            }
        }
        $this->assertCount(2, $blocks, 'fixture: two same-shape methods');

        $cluster = new Cluster('O05M', $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->signature = 'function carry($u, $s): mixed';
        $cluster->holePaths = ['__P0' => ['stmts', 0]];
        return $cluster;
    }

    public function testTheDoorRefusesAClassMethodClusterWhoseHoistReadsThisProperty(): void
    {
        // The acceptance corpus proper: class-method members whose bodies
        // read $this->prop. The artifact beside that hoist is a namespace
        // function — the prop read dereferences nothing at landing time —
        // so the door refuses the cluster by its named voice and the tree
        // stays byte-untouched. (The /tmp CLI probe of this same corpus
        // answers through RefactorPatchReporter's gate leg beside it —
        // two floors, one verdict.)
        $dir = $this->makeScratchDir();
        $cluster = $this->o05MethodDoorCluster($dir);
        $pre = (string) file_get_contents($dir . '/gates.php');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('a hoisted $this->prop read must refuse — the emitted function receives no object');
        } catch (ThisContextApplyRefusal $e) {
            $this->assertStringContainsString('refusing cluster O05M', $e->getMessage());
            $this->assertStringContainsString('this-context: $this', $e->getMessage());
            $this->assertStringContainsString('out of scope for extraction in v1', $e->getMessage(),
                'the method/trait-context posture (refuse, do not fix) rides the verdict itself');
        }

        $this->assertDirectoryDoesNotExist($dir . '/out', 'the refusal precedes every byte');
        $this->assertSame($pre, (string) file_get_contents($dir . '/gates.php'), 'the member file is byte-untouched');
    }

    public function testAClassMethodClusterWithoutAnyThisReadStillHoistsClean(): void
    {
        // O-05 fix1 (N2, the positive control the brief demands): the door
        // is a door, not a wall — a method cluster whose hoisted bodies
        // read NO $this at all lands exactly as it did at base: artifact
        // emitted, lint-green, and both member methods rewritten to
        // delegate through the namespace-level function.
        $dir = $this->makeScratchDir();
        $cluster = $this->o05MethodDoorCluster($dir, 'return $u . $s . strtolower($u);');

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'a $this-free method cluster rides the base hoist path untouched');
        $this->assertPhpLints($dir . '/out/Refactored/O05M.php');
        $rewritten = (string) file_get_contents($dir . '/gates.php');
        $this->assertStringContainsString('Refactored', $rewritten,
            'the member bodies were rewritten to delegate — the real hoist, not a silent skip');
    }

    public function testThisContextLeadsTheFreeVariableVoiceWhenBothReadsRideTheBody(): void
    {
        // Deterministic precedence at the door: a body that carries the
        // context leg AND an ordinary free read refuses by the context
        // voice FIRST — the object the hoist can never receive dominates
        // locals a future promotion might. Without the split the roster
        // sentence would enumerate $this among bindable names, which is
        // exactly the fiction this step retired.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            '$q = 1; return $q + $zeta + $this->tag;',
            'function s03($u, $s): mixed',
        );

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('the context leg must refuse');
        } catch (ThisContextApplyRefusal $e) {
            $this->assertStringContainsString('this-context: $this', $e->getMessage());
            $this->assertStringNotContainsString('free-variable:', $e->getMessage(),
                '$zeta stays unspoken beside the dominating leg — one verdict per cluster');
        }
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testAThisReadNestedInAClosureRefusesLikeADirectOne(): void
    {
        // Scope faithfulness, refuse side: a closure declared STRAIGHT in
        // the hoist inherits frame zero's context — and frame zero is the
        // emitted namespace-level function, which no call ever hands an
        // object. The old tolerance docblock claimed closures were the
        // method artifact's context; the artifact is not a method, so the
        // read refuses like a direct one. (The lawful counterpart — a
        // closure nested inside a class scope that rides the hoist — is
        // pinned by the anon-class arms below.)
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            'return array_map(function ($x) { return $x . $this->tag; }, []);',
            'function s03($u, $s): mixed',
        );

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('a $this read nested in a hoisted closure must refuse like a direct one');
        } catch (ThisContextApplyRefusal $e) {
            $this->assertStringContainsString('this-context: $this', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    public function testTheDoorLetsAnAnonymousClassOwnThisRideTheHoist(): void
    {
        // O-05 fix1 (M1, the accept half of the class-scope ladder): the
        // finding's refusal targets the hoisted body reading the MEMBER'S
        // object — an anonymous class declared inside that body is an
        // expression that rides the hoist UNCHANGED, and its methods bind
        // their own $this at runtime. Reviewer ground truth: this exact
        // shape prints 7 under plain php (rc=0) — refusing it is the
        // over-refusal regression the r1 verdict caught, so the r1 shape
        // must HOIST with a lint-green artifact.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            'return (new class { public int $t = 7; public function run(): int { return $this->t; } })->run();',
            'function s03($u, $s): mixed',
        );

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'an anonymous class keeps its own object through the hoist — the door must not touch it');
        $this->assertPhpLints($dir . '/out/Refactored/S03D.php');
    }

    public function testTheDoorLetsAClosureInsideAnAnonClassMethodKeepItsObject(): void
    {
        // M1's second lawful shape: the closure-inheritance leg. A closure
        // declared INSIDE an anonymous class's method inherits that
        // method's scope — PHP hands $this down exactly that ladder — so
        // the read is bound and the hoist lands. Reviewer ground truth:
        // this shape also prints 7 under plain php (rc=0).
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            'return (new class { public int $t = 7; public function run(): int { $f = function () { return $this->t; }; return $f(); } })->run();',
            'function s03($u, $s): mixed',
        );

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'a closure inside a hoisted anon-class method inherits the object — lawful, must land');
        $this->assertPhpLints($dir . '/out/Refactored/S03D.php');
    }

    public function testABareThisAndAThisWriteRideTheSameContextVoice(): void
    {
        // The token is recorded before the bind/read dispatch: a bare
        // `return $this;` is a plain read of nothing the artifact binds,
        // and `$this = …` is already an engine-level fatal inside a
        // method — either way the hoist refuses it as the same context
        // leg, role independently (the token records ahead of the
        // bind/read dispatch) yet frame-dependently per the M1 ladder.
        $dirA = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dirA, 'return $this;', 'function s03($u, $s): mixed');
        try {
            (new ApplyExtractor())->apply($cluster, $dirA . '/out');
            $this->fail('a bare $this read must refuse');
        } catch (ThisContextApplyRefusal $e) {
            $this->assertStringContainsString('this-context: $this', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($dirA . '/out');

        $dirB = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster($dirB, '$this = $u; return $s;', 'function s03($u, $s): mixed');
        try {
            (new ApplyExtractor())->apply($cluster, $dirB . '/out');
            $this->fail('a $this write is not a binding the artifact carries — it must refuse');
        } catch (ThisContextApplyRefusal $e) {
            $this->assertStringContainsString('this-context: $this', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($dirB . '/out');
    }

    public function testGlobalFunctionNameLegsStillPassTheDoorUntouched(): void
    {
        // The non-revert census, held precise: this door refuses $this and
        // NOTHING widens with it. Global function names are plain
        // Node\Name shapes the walk never resolves — a hoisted
        // strtolower() call lands, runs, and lints clean. The
        // self::/static::/parent:: const-fetch legs stay compile-fatal
        // material for the file's post-write `php -l` backstop beside the
        // reporter's class-bound UNSAFE screen, NOT this walk's v1
        // business. Dated observation (O-05 development): an earlier arm
        // drafted here expected `self::FOO` to LAND and the interpreter
        // backstop refused it LOUDLY instead — window rolled back, zero
        // artifacts — so nothing emits silently either way; widening the
        // door to Name shapes stays the plan's deferred leg, booked in
        // reviews/exec/O-05.impl.md for closeout.
        $dir = $this->makeScratchDir();
        $cluster = $this->s03DoorCluster(
            $dir,
            'return strtolower($u) . $_GET[\'z\'];',
            'function s03($u, $s): mixed',
        );

        $files = (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertNotSame([], $files, 'the Name-shaped legs are not this walk to widen — bound corpora still hoist');
        $this->assertPhpLints($dir . '/out/Refactored/S03D.php');
    }

    // ---------------------------------------------------------------
    // once-S33 (php-dup-finder-once-057): backups inherit their source's
    // mode. The S52 chmod leg used to force every once-S04 backup onto
    // GENERATED_FILE_MODE (0644) — so a 0600 source left a group-readable
    // undo inside the group-readable 0775 target tree, widening the
    // privacy of exactly the bytes the backup exists to protect. Backups
    // now ride a fresh stat of their own member; the artifact and the
    // bootstrap stub keep the measured generated mode.
    // ---------------------------------------------------------------

    public function testBackupsInheritTheirSourceModeNotTheGeneratedMode(): void
    {
        $dir = $this->makeScratchDir();
        [$fileA, $fileB, $members] = $this->twoFileMembers($dir);
        chmod($fileA, 0o600);
        chmod($fileB, 0o640);

        (new ApplyExtractor())->apply($this->applyReadyCluster('S33MODE', $members), $dir . '/out');

        foreach ([[$fileA, '0600'], [$fileB, '0640']] as [$member, $expected]) {
            $backup = ApplyExtractor::backupPath($dir . '/out', $member);
            $this->assertFileExists($backup, 'the durable original for ' . basename($member) . ' lands');
            $this->assertSame($expected, substr(sprintf('%o', (int) fileperms($backup)), -4),
                "a {$expected} source's backup stays {$expected} — no downgrade to the generated mode");
        }

        // The companion laws the cure must not disturb: what this window
        // GENERATES still rides GENERATED_FILE_MODE, and a rewritten member
        // keeps the mode it arrived with.
        $this->assertSame('0644', substr(sprintf('%o', (int) fileperms($dir . '/out/Refactored/S33MODE.php')), -4),
            'the generated artifact keeps the measured mode');
        $stub = $dir . '/out/Refactored/' . ApplyExtractor::BOOTSTRAP_FILE;
        $this->assertSame('0644', substr(sprintf('%o', (int) fileperms($stub)), -4),
            'the generated bootstrap stub keeps the measured mode');
        $this->assertSame('0600', substr(sprintf('%o', (int) fileperms($fileA)), -4),
            'the 0600 member keeps the mode it arrived with');
        $this->assertSame('0640', substr(sprintf('%o', (int) fileperms($fileB)), -4),
            'the 0640 member keeps the mode it arrived with');
    }

    // ---------------------------------------------------------------
    // once-S32 (php-dup-finder-once-056): the write window places every
    // local landing through the tmp+rename venue method (no path ever
    // observable mid-write) and the backup-evidence refusal spells the
    // resume/rollback path. Three arms: the venue package pinned at the
    // source (the future-pin banked at once-S88-r1 — the apply legs were
    // named there to be asserted when wired; this is that assertion), the
    // rename signature pinned behaviourally (inode replaced, arrived mode
    // kept), and the interrupted-window rerun driven through the
    // documented evidence path to a clean landing. Backup-evidence
    // semantics are unchanged throughout: the refusal store is the SOLE
    // resume oracle and no completion marker exists.
    // ---------------------------------------------------------------

    public function testApplyWindowIsPinnedToTheAtomicTmpRenamePackage(): void
    {
        // The explicit tmp+rename package assertion: the class composes
        // the venue trait, the atomic method is called, both landing legs
        // (window loop and rollback restore) route through placeLanding,
        // and no truncating in-place write survives except the documented
        // scheme-path leg — core refuses a rename across wrapper shapes,
        // so a URL-style target keeps the direct venue method the
        // read-back byte-verify already polices.
        $this->assertContains(WritesReportFile::class, class_uses(ApplyExtractor::class));
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Refactor/ApplyExtractor.php');
        $this->assertIsString($source);
        $this->assertStringContainsString('AtomicFileWriter::writeTempAtomic(', $source,
            'the apply window publishes through the family\'s one tmp+rename+chmod home — once-S32\'s '
            . 'atomic landing law, re-homed on the shared seam by once-S108 (the venue stays tmp+rename)');
        $this->assertSame(2, substr_count($source, '$this->placeLanding('),
            'both landing legs — the window loop and the rollback restore — route through placeLanding');
        $this->assertSame(1, substr_count($source, '$this->writeFile($path'),
            'the ONE surviving direct-write call is the documented non-local scheme leg — every local '
            . 'landing of the window and the rollback restore goes through placeLanding instead');
        $this->assertStringNotContainsString('file_put_contents', $source,
            'single-venue law (the RefactorPatchReporter precedent): ApplyExtractor never touches the raw '
            . 'write primitive — the only write paths are the venue methods placeLanding selects');
    }

    public function testLocalLandingsArriveThroughRenameAndKeepTheirArrivedModes(): void
    {
        // The rename signature, behaviourally: a truncating in-place write
        // preserves a file's inode across the rewrite; tmp+rename replaces
        // the file, so the inode at the trusted name changes — the
        // observable proof the member was never opened-for-truncate
        // inside the window. The mode arm rides the same coin: the temp's
        // umask mode must not leak onto the replaced member (the S52
        // arrived-mode promise through the new venue). RED on the old
        // in-place write: the inode assertions cannot pass there.
        $dir = $this->makeScratchDir();
        [$fileA, $fileB, $members] = $this->twoFileMembers($dir);
        chmod($fileA, 0o600);
        clearstatcache(true, $fileA);
        clearstatcache(true, $fileB);
        $inoBefore = [(int) stat($fileA)['ino'], (int) stat($fileB)['ino']];
        $modeBefore = [(int) fileperms($fileA) & 0o777, (int) fileperms($fileB) & 0o777];

        (new ApplyExtractor())->apply($this->applyReadyCluster('S32ATOM', $members), $dir . '/out');

        clearstatcache();
        $this->assertNotSame($inoBefore[0], (int) stat($fileA)['ino'],
            'member A landed through rename — an in-place truncating write keeps the inode');
        $this->assertNotSame($inoBefore[1], (int) stat($fileB)['ino'],
            'member B landed through rename — same proof at the second trusted name');
        $this->assertSame($modeBefore[0], (int) fileperms($fileA) & 0o777,
            'the 0600 member does not arrive on the temp file umask mode — the placement restores it');
        $this->assertSame($modeBefore[1], (int) fileperms($fileB) & 0o777,
            'the second member keeps its arrived mode too');
        $this->assertStringContainsString('Refactored\\notifyByThreshold(', (string) file_get_contents($fileA),
            'the rewrite itself landed — this is the success path, not a refusal');
    }

    public function testInterruptedWindowRerunResumesThroughTheBackupEvidencePath(): void
    {
        // The once-056 dead-end, reproduced at a kill point an atomic
        // window honestly leaves: every backup landed (they are the
        // window's FIRST landings), no member rewrite reached — each
        // member whole on its old bytes. The rerun refuses at the
        // backup-evidence store, but the refusal now SPEAKS the way out,
        // and following it verbatim — copy the backup back over its
        // member, remove it to re-baseline, apply again — resumes to a
        // fully applied tree. No completion marker exists anywhere: the
        // standing backups ARE the evidence state (acceptance arm 3).
        $dir = $this->makeScratchDir();
        [$fileA, $fileB, $members, $srcA, $srcB] = $this->twoFileMembers($dir);
        $outDir = $dir . '/out';

        (new ApplyExtractor())->apply($this->applyReadyCluster('S32KILL', $members), $outDir);

        // Freeze the interrupted state: whole old members, the landings
        // that follow the backups removed (a kill before the rewrite legs
        // never placed them), the durable originals standing.
        $backupA = ApplyExtractor::backupPath($outDir, $fileA);
        $backupB = ApplyExtractor::backupPath($outDir, $fileB);
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);
        unlink($outDir . '/Refactored/S32KILL.php');
        unlink($outDir . '/Refactored/' . ApplyExtractor::BOOTSTRAP_FILE);
        $this->assertStringEqualsFile($backupA, $srcA,
            'the interrupted window left the whole original at its evidence name');

        try {
            (new ApplyExtractor())->apply($this->applyReadyCluster('S32KILL', $members), $outDir);
            $this->fail('the standing backup evidence must refuse the rerun before any byte');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('refusing cluster S32KILL', $message);
            $this->assertStringContainsString($backupA, $message, 'the refusal names the evidence path');
            $this->assertStringContainsString('already holds earlier bytes', $message);
            $this->assertStringContainsString('refusing to overwrite the original evidence', $message);
            $this->assertStringContainsString($fileA, $message, 'the refusal names the member it belongs to');
            $this->assertStringContainsString('RESUME PATH', $message,
                'the dead-end is closed: the refusal itself spells the resume/rollback route');
            $this->assertStringContainsString('restore oracle', $message);
            $this->assertStringContainsString('re-baseline', $message);
            $this->assertStringContainsString('apply again', $message);
            $this->assertStringContainsString('no files were written', $message);
        }

        // The refusal is zero-write: members and evidence unmoved.
        $this->assertSame($srcA, (string) file_get_contents($fileA));
        $this->assertSame($srcB, (string) file_get_contents($fileB));
        $this->assertStringEqualsFile($backupA, $srcA);
        $this->assertStringEqualsFile($backupB, $srcB);

        // Follow the documented path verbatim.
        copy($backupA, $fileA);
        copy($backupB, $fileB);
        unlink($backupA);
        unlink($backupB);

        $applied = (new ApplyExtractor())->apply($this->applyReadyCluster('S32KILL', $members), $outDir);

        $this->assertSame([$fileA, $fileB], $applied, 'the rerun completes through the documented path');
        $this->assertStringContainsString('Refactored\\notifyByThreshold(', (string) file_get_contents($fileA),
            'member A is rewritten — the tree is applied, not merely un-refused');
        $this->assertStringContainsString('Refactored\\notifyByThreshold(', (string) file_get_contents($fileB));
        $this->assertStringEqualsFile($backupA, $srcA, 'the resumed window minted its own durable originals');
        $this->assertStringEqualsFile($backupB, $srcB);

        // The oracle census: the evidence directory holds exactly the two
        // originals — a third, marker-shaped entry would mean the resume
        // state had quietly moved off the backups (acceptance arm 3).
        $entries = array_values(array_diff((array) scandir($outDir . '/' . ApplyExtractor::BACKUP_SUBDIR), ['.', '..']));
        sort($entries);
        $expected = [basename($backupA), basename($backupB)];
        sort($expected);
        $this->assertSame($expected, $entries,
            'the backup directory is the WHOLE evidence state — no completion marker file beside it');
    }

    public function testRealApplyKeepsEachMemberFilesDominantEol(): void
    {
        // once-148 as shipped (once-S75): a CRLF-authored member used to
        // come back from the real-apply window LF-flattened — whole-file
        // silent reformatting on the EOL axis. The reprint now rides the
        // member's dominant newline class, per member: a strict-CRLF file
        // reprints pure CRLF, an LF file keeps the historic LF reprint,
        // and a CRLF-dominant file carrying a few stray bare LFs lands
        // with the mix resolved to its dominant class (no mixed-EOL diff
        // survives the rewrite). Generated artifacts are new files and
        // stay LF — the posture disclosed in docs/CLI.md.
        $dir = $this->makeScratchDir();
        $outDir = $dir . '/out';

        $srcCrlf = str_replace("\n", "\r\n", "<?php\n"
            . "function notifyAlpha(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n");
        $srcLf = "<?php\n"
            . "function notifyBeta(\$u, \$s) { if (\$s > 20) { send(\"moderator\", \$u); } }\n";
        // CRLF-dominant with ONE stray bare-LF line: three CRLF events
        // against one bare LF carry the strict majority, so this file
        // lands pure CRLF with the stray resolved into the dominant class.
        // (A 2-vs-2 tie instead falls to the historic LF reprint — the
        // helper's documented, pinned rule.)
        $srcMixed = str_replace("\n", "\r\n", "<?php\ndeclare(strict_types=1);\n"
            . "function notifyGamma(\$u, \$s) { if (\$s > 30) { send(\"viewer\", \$u); } }\n")
            . "\$lateLoader = static fn () => true;\n";

        $fileCrlf = $dir . '/crlf.php';
        $fileLf = $dir . '/lf.php';
        $fileMixed = $dir . '/mixed.php';
        file_put_contents($fileCrlf, $srcCrlf);
        file_put_contents($fileLf, $srcLf);
        file_put_contents($fileMixed, $srcMixed);

        $members = [
            $this->cloneFunctionBlock($fileCrlf, $srcCrlf, 'notifyAlpha'),
            $this->cloneFunctionBlock($fileLf, $srcLf, 'notifyBeta'),
            $this->cloneFunctionBlock($fileMixed, $srcMixed, 'notifyGamma'),
        ];

        $applied = (new ApplyExtractor())->apply($this->applyReadyCluster('S75CRLF', $members), $outDir);

        $this->assertSame([$fileCrlf, $fileLf, $fileMixed], $applied);

        foreach ([$fileCrlf, $fileMixed] as $path) {
            $bytes = (string) file_get_contents($path);
            $this->assertStringContainsString('Refactored\\notifyByThreshold(', $bytes,
                "{$path} applied its rewrite");
            $this->assertSame(0, substr_count($bytes, "\n") - substr_count($bytes, "\r\n"),
                "{$path} is CRLF-dominant by input and lands with ZERO bare LFs — no mixed-EOL diff");
            $this->assertGreaterThan(0, substr_count($bytes, "\r\n"), "{$path} carries CRLF endings");
            $this->assertPhpLints($path);
        }

        $lfBytes = (string) file_get_contents($fileLf);
        $this->assertStringContainsString('Refactored\\notifyByThreshold(', $lfBytes);
        $this->assertSame(0, substr_count($lfBytes, "\r"),
            'the LF member keeps the historic LF reprint untouched');

        // The disclosed posture: generated artifacts are new files, born LF.
        $this->assertSame(0, substr_count((string) file_get_contents($outDir . '/Refactored/S75CRLF.php'), "\r"),
            'the function artifact ships LF (docs/CLI.md disclosure row)');
        $this->assertSame(0, substr_count((string) file_get_contents($outDir . '/Refactored/' . ApplyExtractor::BOOTSTRAP_FILE), "\r"),
            'the bootstrap stub ships LF too');

        // The evidence bytes are the originals as read: the once-S32
        // tmp+rename landing is binary-safe, CRLF included.
        $this->assertStringEqualsFile(ApplyExtractor::backupPath($outDir, $fileCrlf), $srcCrlf);
        $this->assertStringEqualsFile(ApplyExtractor::backupPath($outDir, $fileLf), $srcLf);
        $this->assertStringEqualsFile(ApplyExtractor::backupPath($outDir, $fileMixed), $srcMixed);
    }

    // =================================================================== O-03

    public function testTheRegionWriteFactsVenuesSeparateColdRebindsFromFreshWrites(): void
    {
        // O-03 (php-dup-finder-output-003): the single venue behind BOTH
        // floors of the write-back guard. A cold re-bind is a name whose
        // first contact inside the region is a READ and which the region
        // binds afterwards (`$total = $total + 50` opening the region: the
        // value arrives from the scope around the hoist, the write lands
        // in the artifact's local copy). A fresh local, a loop counter, a
        // foreach binding, a destructuring row and a pure read stay SILENT
        // — the precision this arm must earn, or every hoist dies with it.
        $cold = static fn (string $body): ?string
            => ApplyExtractor::regionColdRebindName(self::regionFixture($body));

        $this->assertSame('total', $cold('$total = $total + 50;'));
        $this->assertSame('x', $cold('$x += 1;'));
        $this->assertSame('i', $cold('$i++;'));
        $this->assertSame('s', $cold('$s .= "tail";'));
        $this->assertSame('cfg', $cold('$cfg = strtoupper($cfg);'));
        $this->assertSame('alpha', $cold('$zed = $zed + 1; $alpha = $alpha + 1;'),
            'the refused name is sorted-first: deterministic across member order and platform');

        $this->assertNull($cold('$total = 100; $total = $total + 50;'),
            'a region that seeds its own copy fresh does not re-bind an enclosing value');
        $this->assertNull($cold('echo $label;'), 'a pure read never re-binds');
        $this->assertNull($cold('for ($i = 0; $i < 9; $i++) { echo $i; }'),
            'a loop counter binds before its first read');
        $this->assertNull($cold('foreach ($rows as $row) { echo $row; }'),
            'foreach binds its value from the source, not from the enclosing slot');
        $this->assertNull($cold('[$a, $b] = [1, 2];'));
        $this->assertNull($cold('$t = $seed * 2; echo $t;'),
            'fresh local seeded from an outer read: $t binds first, $seed is never written');

        $this->assertSame(['t'], ApplyExtractor::regionBoundVariableNames(self::regionFixture('$t = 2; echo $t;')));
        $this->assertSame(['${dynamic}'], ApplyExtractor::regionBoundVariableNames(self::regionFixture('$$k = 5;')),
            'a slot written through a dynamic name rides the ${dynamic} marking');
    }

    public function testTheWriteBackDoorRefusesARegionRebindingItsEnclosingRead(): void
    {
        // The plan's scenD class: `$total = $total + 50;` OPENS the region,
        // so the value it re-binds arrives from the scope around the hoist
        // and the trailing `echo $total` can only ever read the caller slot
        // the moved write never reaches. The door catches the cold face at
        // collection — named, zero writes.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->regionPairFile($dir, '',
            '$total = $total + 50; $half = intdiv($total, 2); audit(@ROW@);',
            'echo $total;');
        $cluster = $this->regionCluster('O03COLD', $blocks, ['"A"', '"B"'],
            ['stmts', 2, 'expr', 'args', 0, 'value']);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected the write-back door to refuse the cold re-bind');
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('refusing cluster O03COLD', $msg);
            $this->assertStringContainsString('re-binds $total, whose value the region first reads', $msg,
                'the cold face names the region as the reader of the enclosing value');
            $this->assertStringContainsString('caller-side variable never sees the update', $msg);
            $this->assertStringContainsString('no files were written', $msg);
        }
        $this->assertFileDoesNotExist($dir . '/out/Refactored/O03COLD.php');
        $this->assertStringNotContainsString('\\Refactored\\', (string) file_get_contents($file),
            'the member file keeps its original bytes');
    }

    public function testTheWriteBackDoorRefusesARegionRebindingASlotTouchedOutsideIt(): void
    {
        // The 'outside' face: the region SEEDS $total itself (no cold read
        // — first contact is a bind), but the member scope reaches for it
        // beyond the region (`return $total` answers the caller copy while
        // the region's update evaporates artifact-local). $half binds and
        // reads only inside the region and must not be the named strand.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->regionPairFile($dir, '',
            '$total = 100; $total = $total + 50; $half = $total / 2; audit(@ROW@);',
            'return $total;');
        $cluster = $this->regionCluster('O03OUT', $blocks, ['"A"', '"B"'],
            ['stmts', 3, 'expr', 'args', 0, 'value']);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected the write-back door to refuse the outside strand');
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('refusing cluster O03OUT', $msg);
            $this->assertStringContainsString('re-binds $total, which the member scope touches outside the region', $msg);
            $this->assertStringNotContainsString('$half', $msg,
                'a name the region writes and never reads outside is NOT a strand');
            $this->assertStringContainsString('no files were written', $msg);
        }
        $this->assertFileDoesNotExist($dir . '/out/Refactored/O03OUT.php');
    }

    public function testTheHoleRowLegRefusesRowsNamingARegionRebind(): void
    {
        // The complementary leg: here $total is born INSIDE the region and
        // never touched outside it — leg A is honest and silent. But the
        // hole rows interpolate $total, and rows are re-evaluated at the
        // CALL SITE against the caller-side slot the moved write never
        // reaches. The row leg catches exactly the case the member leg
        // cannot see (and the member leg above catches the case a clean
        // row cannot — the two legs are complementary, not redundant).
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->regionPairFile($dir, '',
            '$total = 100; $total = $total + 50; echo @ROW@;',
            '');
        $cluster = $this->regionCluster('O03ROW', $blocks,
            ['"A:{$total}\n"', '"B:{$total}\n"'], ['stmts', 2, 'exprs', 0]);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('expected the hole-row leg to refuse the interpolated region rebind');
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('refusing cluster O03ROW', $msg);
            $this->assertStringContainsString('hole __P0', $msg);
            $this->assertStringContainsString('references $total, a name the hoisted region re-binds', $msg);
            $this->assertStringContainsString('no files were written', $msg);
        }
        $this->assertFileDoesNotExist($dir . '/out/Refactored/O03ROW.php');
        $this->assertStringNotContainsString('\\Refactored\\', (string) file_get_contents($file));
    }

    public function testAFreshLocalRegionStillAppliesThroughTheWriteBackLegs(): void
    {
        // False-refusal guard, value-carrying: $t is BORN inside the
        // region (first contact a bind, all later reads warm), no outside
        // scope names it, and the hole rows are pure literals. Nothing is
        // stranded — the hoist MUST land, and land honestly. The runtime
        // pin proves the fresh local keeps its value inside the artifact
        // and the caller never met an Undefined-variable warning.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->regionPairFile($dir, '',
            '$t = strlen("xyz") + 2; $t = $t + 1; audit(@ROW@, $t);',
            'return 0;');
        $cluster = $this->regionCluster('O03FRESH', $blocks, ['"A"', '"B"'],
            ['stmts', 2, 'expr', 'args', 0, 'value']);

        (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertFileExists($dir . '/out/Refactored/O03FRESH.php',
            'a region writing only its own fresh locals is not the write-back class');
        $bytes = (string) file_get_contents($file);
        $this->assertStringContainsString('\\Refactored\\', $bytes);
        // The call site passes only the row literal; $t is artifact-local.
        $this->assertPhpLints($file);

        $run = $dir . '/run.php';
        file_put_contents($run, "<?php\nfunction audit(string \$row, int \$t): void { echo \$row . ':' . \$t . PHP_EOL; }\n"
            . 'require ' . var_export($dir . '/out/Refactored/' . ApplyExtractor::BOOTSTRAP_FILE, true) . ";\n"
            . 'require ' . var_export($file, true) . ";\n"
            . "runAlpha(); runBeta();\n");
        $out = (string) shell_exec('php ' . escapeshellarg($run) . ' 2>&1');
        // strlen("xyz") = 3, +2 then +1: the fresh local computes the same
        // inside the artifact as it did at the member site.
        $this->assertSame("A:6\nB:6\n", $out,
            'exact stdout: the hoisted fresh local keeps its value, warnings included');
    }

    public function testAWriteNothingRegionStillAppliesThroughTheWriteBackLegs(): void
    {
        // Second guard face: a region that writes NOTHING (a pure call
        // through a pure function) is neither a cold re-bind nor an
        // outside strand — both legs are silent by definition and the
        // hoist lands. Reads of promoted formals applying unchanged is
        // already pinned green by the ApplyExtractionTest region legs,
        // which this arm must not touch.
        $dir = $this->makeScratchDir();
        [$file, $blocks] = $this->regionPairFile($dir, '',
            'audit(@ROW@, strtoupper("x"));',
            '');
        $cluster = $this->regionCluster('O03READ', $blocks, ['"A"', '"B"'],
            ['stmts', 0, 'expr', 'args', 0, 'value']);

        (new ApplyExtractor())->apply($cluster, $dir . '/out');

        $this->assertFileExists($dir . '/out/Refactored/O03READ.php');
        $this->assertStringContainsString('\\Refactored\\', (string) file_get_contents($file));
        $this->assertPhpLints($file);
    }

    /**
     * One file, two same-shape if-region members (the pair a real cluster
     * would carry: two Block rows addressed by span), bodies identical
     * except the @ROW@ marker. Extracted from the REAL disk path so each
     * Block carries the span the rewrite must locate — the twoMemberFile
     * idiom, statement-region edition. The pair-formals are identical, so
     * ParamIntersection promotes them at the door.
     *
     * @return array{0: string, 1: list<Block>}
     */
    private function regionPairFile(string $dir, string $formals, string $regionBody, string $postlude): array
    {
        $mk = static fn (string $name, string $row): string => sprintf(
            "function %s(%s): mixed {\n    if (1 > 0) { %s }\n    %s\n}\n",
            $name,
            $formals,
            str_replace('@ROW@', $row, $regionBody),
            $postlude,
        );
        $src = "<?php\n" . $mk('runAlpha', '"A"') . "\n" . $mk('runBeta', '"B"');
        $file = $dir . '/region.php';
        file_put_contents($file, $src);

        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $blocks = [];
        foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'if') {
                $blocks[] = $block;
            }
        }
        $this->assertCount(2, $blocks, 'the pair must expose two if-region members');
        return [$file, $blocks];
    }

    /**
     * Region-member cluster primed to reach the rewrite phase (the
     * applyReadyCluster posture, hole edition): signature set by hand,
     * rows as printed-code strings the observedArgument leg re-parses,
     * and the real hole PATH into member A's region body.
     *
     * @param list<Block> $blocks
     * @param list<string> $rows
     * @param list<int|string> $path
     */
    private function regionCluster(string $id, array $blocks, array $rows, array $path): Cluster
    {
        $cluster = new Cluster($id, $blocks, 0.9, false);
        $cluster->generalizedAst = $blocks[0]->ast;
        $cluster->signature = 'function extractedRegion($__P0): mixed';
        $cluster->holes = [new Hole('__P0', 'name', $rows)];
        $cluster->holePaths = ['__P0' => $path];
        return $cluster;
    }

    /** Parse one statement region wrapping the body snippet. */
    private static function regionFixture(string $body): Node
    {
        $stmts = (new AstParser())->parseCode("<?php\nif (1 > 0) {\n    {$body}\n}\n");
        self::assertNotNull($stmts);
        $root = $stmts[0] ?? null;
        self::assertInstanceOf(Node\Stmt\If_::class, $root);

        return $root;
    }

    // ---------------------------------------------------------------
    // O-15 (php-dup-finder-output-017): the post-write `php -l` gate
    // actually speaks to the FILE for dash-leading paths. The old child
    // form `php -l <path>` let the CLI getopt eat any path whose leading
    // run of characters is valid option letters — host-proven on PHP
    // 8.3.38: `-draft.php`, `-data.php`, `-db.php`, `-cache.php`,
    // `-case.php`, `-config.php` all fell through to STDIN mode and came
    // back exit 0 + "No syntax errors detected in Standard input code"
    // WITHOUT READING THE FILE (a broken file waved through a claimed-
    // fail-closed belt); `-file.php` is the path-confusion sibling: `f`
    // grabs the tail and lints a DIFFERENT path. The cure is the
    // documented `-f <file>` force flag (consumes the next argv as the
    // file unconditionally) plus a pass clause that only accepts the
    // success line naming OUR path. The conventional `--` separator is
    // NOT the cure — PHP's own usage puts `--` AFTER <file>, and
    // `php -l -- <path>` was host-proven to hit the same STDIN false-
    // success, widening the fail-open to every path.
    // ---------------------------------------------------------------

    /**
     * Drive the production gate's one-child runner directly (the brief's
     * reachable-venue leg): private static lintFile, reflection edition
     * (the file's own idiom for privates — rollbackWriteWindow,
     * assertBuffersReparse ride the same route).
     */
    private function lintVerdict(string $path): ?string
    {
        $refl = new \ReflectionMethod(ApplyExtractor::class, 'lintFile');

        return $refl->invoke(null, $path);
    }

    public function testADashLeadingBrokenPathIsActuallyLintedNotEatenAsOptions(): void
    {
        // The fail-open repro, made a pin: `-draft.php` is the finding's
        // dangerous class — `d` is php.ini's -D flag, the rest rides as
        // option payload, the bare form never reaches the file. Pre-fix
        // this call returned null (exit 0 + the STDIN-mode success
        // substring); post-fix the gate must carry the REAL parse error
        // naming the path we handed it.
        $dir = $this->makeScratchDir('phpdup_o15_');
        file_put_contents($dir . '/-draft.php', "<?php (\n");
        $entry = (string) getcwd();
        chdir($dir);
        try {
            $verdict = $this->lintVerdict('-draft.php');
            $this->assertNotNull($verdict,
                'a broken dash-leading file must not wave through the post-write gate (output-017 fail-open)');
            $this->assertStringContainsString('-draft.php', $verdict,
                'the refusal must name the file the interpreter actually read');
            $this->assertStringContainsString('parse error', strtolower($verdict),
                'the verdict carries the real parse error, not the usage spew of option munching');
        } finally {
            chdir($entry);
        }
        $this->assertSame($entry, (string) getcwd(), 'the chdir is restored (once-S93 posture)');
    }

    public function testADashLeadingCleanPathPassesByReallyBeingLinted(): void
    {
        // The honest-green leg of the same class: a well-formed dash-
        // leading file must PASS — by being linted, not by the STDIN
        // fiction. Same shape as the broken arm: verdict null under both
        // forms on this host, but the force flag is what makes that null
        // a statement about THE FILE (the pass clause below already
        // proves the fiction cannot satisfy it).
        $dir = $this->makeScratchDir('phpdup_o15_');
        file_put_contents($dir . '/-draft.php', "<?php echo 1;\n");
        $entry = (string) getcwd();
        chdir($dir);
        try {
            $this->assertNull($this->lintVerdict('-draft.php'),
                'a clean dash-leading file still passes — the cure must not mis-refuse valid members');
        } finally {
            chdir($entry);
        }
    }

    public function testAMissingDashLeadingPathRefusesFailClosed(): void
    {
        // Fail-closed by construction, dash edition: a name nobody
        // created cannot lint clean. Under the force flag the child
        // answers "Could not open input file: -draft.php" — a refusal,
        // never the empty-STDIN success the old form served for this
        // path shape.
        $dir = $this->makeScratchDir('phpdup_o15_');
        $entry = (string) getcwd();
        chdir($dir);
        try {
            $verdict = $this->lintVerdict('-draft-never-written.php');
            $this->assertNotNull($verdict, 'a nonexistent path must refuse, never pass');
            $this->assertStringNotContainsString('No syntax errors', (string) $verdict,
                'the refusal voice carries no success substring');
        } finally {
            chdir($entry);
        }
    }

    public function testTheMainlinePathPairStillSpeaksThroughThePassClause(): void
    {
        // Regression beside the cure: ordinary (non-dash) clean and
        // broken members ride the SAME pass clause that now demands the
        // path echo — clean nulls, broken refuses, byte-recognisably the
        // old verdicts for the old mainstream.
        $dir = $this->makeScratchDir('phpdup_o15_');
        file_put_contents($dir . '/clean.php', "<?php echo 1;\n");
        file_put_contents($dir . '/broken.php', "<?php (\n");

        $this->assertNull($this->lintVerdict($dir . '/clean.php'),
            'a clean absolute path still passes the widened clause');
        $verdict = $this->lintVerdict($dir . '/broken.php');
        $this->assertNotNull($verdict, 'a broken absolute path still refuses');
        $this->assertStringContainsString('broken.php', (string) $verdict);
    }
}

/**
 * S44b harness: a stream wrapper that serves reads from {@see
 * self::$served} but records writes into {@see self::$recorded} where
 * reads NEVER look — the lying-disk shape the read-back verify exists
 * for. Same in-file harness style as the S36 wrappers in
 * UpdateCommandTest.
 */
class S44bLyingDisk
{
    /** @var array<string, string> bytes the fake disk serves on read */
    public static array $served = [];

    /** @var array<string, string> bytes the fake disk recorded on write */
    public static array $recorded = [];

    /** @var resource */
    public $context;

    private string $readBuffer = '';
    private int $position = 0;
    private ?string $writePath = null;

    /** @return array<string,int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        if (!array_key_exists($path, self::$served)) {
            return false;
        }
        $now = time();
        return [
            'dev' => 0, 'ino' => 0, 'mode' => 0100644, 'nlink' => 1,
            'uid' => 0, 'gid' => 0, 'rdev' => 0, 'size' => strlen(self::$served[$path]),
            'atime' => $now, 'mtime' => $now, 'ctime' => $now, 'blksize' => -1, 'blocks' => -1,
        ];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $mode = str_replace(['b', 't'], '', $mode);
        if ($mode === 'w' || $mode === 'x' || $mode === 'c') {
            if ($mode === 'x' && array_key_exists($path, self::$served)) {
                return false;
            }
            if ($mode !== 'c') {
                self::$recorded[$path] = '';
            }
            $this->writePath = $path;
            $this->readBuffer = '';
            $this->position = 0;
            return true;
        }
        if ($mode === 'r' || $mode === 'r+' || $mode === 'a' || $mode === 'a+') {
            if (!array_key_exists($path, self::$served)) {
                return false;
            }
            $this->readBuffer = self::$served[$path];
            $this->position = 0;
            return true;
        }
        return false;
    }

    public function stream_write(string $data): int
    {
        if ($this->writePath === null) {
            return 0;
        }
        self::$recorded[$this->writePath] = (self::$recorded[$this->writePath] ?? '') . $data;
        return strlen($data);
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->readBuffer, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->readBuffer);
    }

    /** @return array<string,int> */
    public function stream_stat(): array
    {
        return ['mode' => 0100644, 'size' => strlen($this->readBuffer)];
    }

    public function stream_close(): void
    {
        $this->writePath = null;
    }

    public function unlink(string $path): bool
    {
        unset(self::$served[$path], self::$recorded[$path]);
        return true;
    }
}
