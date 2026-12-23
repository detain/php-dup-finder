<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Refactor\FreeVariableApplyRefusal;
use Phpdup\Refactor\FunctionNameRegistry;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\RegionKindApplyRefusal;
use Phpdup\Refactor\SignatureBuilder;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Util\LineRange;
use PhpParser\Node;
use Symfony\Component\Console\Output\NullOutput;

/**
 * End-to-end apply over the REAL pipeline path (output-S46, covering
 * php-dup-finder-output-002): a fixture tree written into /tmp scratch
 * (tests/Fixtures/apply/ is output-S53's territory), scanned, extracted,
 * clustered and anti-unified by the production stages — then applied.
 *
 * The stages hand ApplyExtractor members with rooted file paths exactly
 * as the scanner recorded them (the output-S38 ROOTED-THREADING law —
 * apply consumes $member->file verbatim, and hole/holePaths ride the real
 * AntiUnifier contract, not a hand-built one). Every output — both
 * rewritten member files, the generated artifact and the bootstrap stub —
 * must pass `php -l`, and an EXTERNAL CALLER running in a child php
 * process must still find every declaration and reach the extracted
 * function THROUGH it: pre-S46 the rewritten file began with a top-level
 * `return \Refactored\…;` that deleted the delegation target and aborted
 * the include, so every caller after it was orphaned. S49a/S49b reuse
 * this external-caller smoke harness pattern.
 *
 * output-S02 (php-dup-finder-output-002) extends the RUNNING-trees harness
 * with the naming arc end to end: a self-called mined verb is balloted
 * away BEFORE apply, every hoisted unqualified call prints fully-qualified,
 * and both facts are proven by EXECUTING the applied tree and comparing
 * its returned value against the untouched original under a child-php
 * timeout — the defect classes (infinite self-recursion, generated
 * builtin shadowing) are runtime behaviors `php -l` cannot see.
 */
final class ApplyExtractionTest extends TestCase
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

    private function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_s46_e2e_' . uniqid();
        @mkdir($dir, 0o775, true);
        $this->scratch[] = $dir;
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

    public function testFileScopeFunctionMembersDelegateAndSurviveIncludeTime(): void
    {
        // The function half of output-002, end to end: two files each
        // declare performAudit() whose bodies differ by one trailing
        // statement (the real AntiUnifier surfaces that difference as an
        // optional_block hole — the ONE hole kind whose call argument is
        // a literal, so the rewritten member is executable with zero free
        // variables in scope: the smoke run is honest, not decorative).
        // Each file also declares a second function AFTER performAudit —
        // pre-S46 the include-time top-level return meant that later
        // declaration was never declared at all. Both bodies end with
        // `return 1` so the generated artifact (which declares `: mixed`
        // under its own strict_types) lands a value the explicit way. The
        // implicit-fall-off twin of that shape is NO LONGER a landmine:
        // output-001 (O-01) appended the unreachable tail `return null;`
        // to the function/method arms of the generator, and the EXEC proof
        // rides the asserting fixture below
        // (testImplicitFallOffFunctionMembersExecuteWithNoTypeError) —
        // pre-fix the same driver fatals "none returned" at the call.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/audit';
        mkdir($tree, 0o775, true);
        $fileA = $tree . '/auditA.php';
        $fileB = $tree . '/auditB.php';
        file_put_contents($fileA, "<?php\n"
            . "function performAudit() { logEntry(); stampRow(); sealOne(); return 1; }\n"
            . "function laterOne() { echo \"LATER-ONE\\n\"; }\n");
        file_put_contents($fileB, "<?php\n"
            . "function performAudit() { logEntry(); stampRow(); return 1; }\n"
            . "function laterTwo() { echo \"LATER-TWO\\n\"; }\n");

        $cluster = $this->findClusterNamed($this->runPipeline($tree), 'performAudit', 'function');
        $this->assertNotNull($cluster, 'the real pipeline must cluster the performAudit pair');
        $this->assertSame(2, $cluster->size());

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertEqualsCanonicalizing([$fileA, $fileB], $returned,
            'the S44L contract: exactly the member files, verified (plan order may differ across the real clusterer)');

        // php -l every output.
        foreach ([$fileA, $fileB] as $memberFile) {
            $this->assertPhpLints($memberFile);
        }
        $artifacts = glob($dir . '/out/Refactored/*.php');
        $this->assertIsArray($artifacts);
        $this->assertCount(2, $artifacts, 'fixture: artifact + bootstrap stub both landed');
        foreach ($artifacts as $artifact) {
            $this->assertPhpLints($artifact);
        }

        // Structural law on the rewritten member: performAudit is still a
        // top-level Function_ with its name, delegating from inside the
        // body — and laterOne still follows it.
        $stmts = (new AstParser())->parseCode((string) file_get_contents($fileA));
        $this->assertNotNull($stmts, 'the rewritten member re-parses');
        $decls = [];
        foreach ($stmts as $stmt) {
            $this->assertNotInstanceOf(Node\Stmt\Return_::class, $stmt,
                'no top-level return stands where the declaration used to');
            if ($stmt instanceof Node\Stmt\Function_) {
                $decls[] = $stmt->name->toString();
            }
        }
        $this->assertSame(['performAudit', 'laterOne'], $decls);

        // External-caller smoke (the harness S49a/S49b reuse): a CHILD php
        // process requires the bootstrap stub, then the rewritten member,
        // then calls the original function — delegation runs through the
        // artifact, and the later declaration is callable at all. Exact
        // stdout: any warning, fatal or redeclare noise fails the match.
        // output-S01 DISCLOSED MOVED EXPECTATION (see commit body): A's
        // optional segment `sealOne()` was previously DELETED from the
        // artifact body (the silent-drop defect php-dup-finder-output-001),
        // so the seed member's observable silently LOST the SEAL and this
        // row pinned "LOG\nSTAMP\nLATER-ONE\n". With the wrap the segment
        // rides `if ($knob) { sealOne(); }` at the hole position and the
        // seed (knob=true) reproduces its PRE-apply behavior exactly — SEAL
        // back — while the short member (knob=false) stays SEAL-free: the
        // differential between the two rows IS the gate working.
        $this->assertSame(
            "LOG\nSTAMP\nSEAL\nLATER-ONE\n",
            $this->runDriver($dir, $fileA, 'laterOne'),
            'external caller reaches the delegation AND the declaration after it; since S01 the seed call path also keeps its gated optional segment',
        );
        $this->assertSame(
            "LOG\nSTAMP\nLATER-TWO\n",
            $this->runDriver($dir, $fileB, 'laterTwo'),
            'the short member delegates identically (its false knob skips the gate)',
        );
    }

    public function testImplicitFallOffFunctionMembersExecuteWithNoTypeError(): void
    {
        // THE asserting pin for output-001 (O-01): the finding's headline
        // symptom was a generated `function f(): mixed` with NO return at
        // all — implicit fall-through under the artifact's own strict_types
        // fatals "none returned" at EXEC, poisoning every rewritten call
        // site. Two file-scope helpers without any return (the bodies the
        // old prose conceded as the landmine shape) go through the REAL
        // pipeline, apply, and EXEC: the artifact must land the tail
        // `return null;`, and each rewritten member — the seed (knob true,
        // gated sealOne) and the short one (knob false) — runs to the
        // declaration that follows it with zero fatal noise in the byte-
        // exact combined stdout.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/falloff';
        mkdir($tree, 0o775, true);
        $fileA = $tree . '/fallA.php';
        $fileB = $tree . '/fallB.php';
        file_put_contents($fileA, "<?php\n"
            . "function performAudit() { logEntry(); stampRow(); sealOne(); noteRow(); }\n"
            . "function laterOne() { echo \"LATER-ONE\\n\"; }\n");
        file_put_contents($fileB, "<?php\n"
            . "function performAudit() { logEntry(); stampRow(); noteRow(); }\n"
            . "function laterTwo() { echo \"LATER-TWO\\n\"; }\n");

        $cluster = $this->findClusterNamed($this->runPipeline($tree), 'performAudit', 'function');
        $this->assertNotNull($cluster, 'the real pipeline must cluster the no-return performAudit pair');
        $this->assertSame(2, $cluster->size());

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertEqualsCanonicalizing([$fileA, $fileB], $returned);

        foreach ([$fileA, $fileB] as $memberFile) {
            $this->assertPhpLints($memberFile);
        }
        $artifacts = array_values(array_filter((array) glob($dir . '/out/Refactored/*.php'),
            static fn (string $p): bool => basename($p) !== ApplyExtractor::BOOTSTRAP_FILE));
        $this->assertCount(1, $artifacts, 'fixture: exactly one abstraction artifact landed');
        $this->assertPhpLints($artifacts[0]);
        $this->assertMatchesRegularExpression('/\n    return null;\n\}\n$/',
            (string) file_get_contents($artifacts[0]),
            'the generated `: mixed` body ends with the tail return null; — it never falls off its end');

        // EXEC both rewritten members, each in its own child: any warning,
        // fatal or missing-declaration noise breaks the exact match.
        $legs = [
            $fileA => ['laterOne', "LOG\nSTAMP\nSEAL\nNOTE\nLATER-ONE\n"],
            $fileB => ['laterTwo', "LOG\nSTAMP\nNOTE\nLATER-TWO\n"],
        ];
        static $leg = 0;
        foreach ($legs as $memberFile => [$laterFn, $expected]) {
            $driver = $dir . '/drv_falloff_' . (++$leg) . '.php';
            file_put_contents($driver, "<?php\n"
                . "error_reporting(E_ALL);\n"
                . "require " . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n"
                . "require " . var_export($memberFile, true) . ";\n"
                . "function logEntry() { echo \"LOG\\n\"; }\n"
                . "function stampRow() { echo \"STAMP\\n\"; }\n"
                . "function sealOne() { echo \"SEAL\\n\"; }\n"
                . "function noteRow() { echo \"NOTE\\n\"; }\n"
                . "performAudit();\n"
                . "if (!function_exists('" . $laterFn . "')) { echo \"NO-LATER-DECL\\n\"; return; }\n"
                . $laterFn . "();\n");
            $output = shell_exec('timeout 30 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($driver) . ' 2>&1');
            $this->assertIsString($output, 'fixture: the timed child php run produced output');
            $this->assertSame($expected, $output,
                'the no-return member executes through the artifact with zero TypeError at EXEC');
        }
    }

    public function testApplyWrapsTheOptionalSegmentAndBothCallPathsReproducePreApplyBehavior(): void
    {
        // THE canonical php-dup-finder-output-001 repro, end to end on the
        // real pipeline: two `charge()` members whose bodies differ by one
        // optional increment statement. Pre-S01 the --apply artifact
        // SILENTLY DELETED `$fee = $fee + 1;` at the hole position (a bare
        // knob-read was the interim broken print); the seed member's call
        // path then billed without the increment — behavior silently
        // changed by the "refactor". Now the hole lands as a conditional
        // STATEMENT carrying the original assignment, and BOTH member call
        // paths reproduce their PRE-apply observable exactly (true keeps
        // the increment, false never had it), verified by child-php
        // drivers whose stdout is pinned byte-exact.
        $dir = $this->makeScratchDir();
        [$tree, $cluster] = $this->buildChargeCorpus($dir);
        $fileSeed = $tree . '/chargeSeed.php';
        $fileShort = $tree . '/chargeShort.php';

        $optionals = array_values(array_filter(
            $cluster->holes,
            static fn (Hole $hole): bool => $hole->kind === 'optional_block',
        ));
        $this->assertCount(1, $optionals, 'fixture: the increment is the one optional_block hole');
        $hole = $optionals[0];
        $this->assertFalse($hole->isDegraded(), 'fixture: honest optional evidence, not a degraded hole');
        $this->assertSame('$includeFee', $hole->suggestedName,
            'the synthesizer hands the knob its dollar-carrying name; CodeParam::bareName strips the sigil for the gate/param projection');
        $this->assertSame(['stmts', 1], $cluster->holePaths[$hole->placeholder]);

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertEqualsCanonicalizing([$fileSeed, $fileShort], $returned);

        $artifacts = array_values(array_filter(
            (array) glob($dir . '/out/Refactored/*.php'),
            static fn (string $f): bool => basename($f) !== '_autoload.php',
        ));
        $this->assertCount(1, $artifacts, 'fixture: one abstraction artifact');
        $artifact = (string) file_get_contents($artifacts[0]);
        $this->assertPhpLints($artifacts[0]);
        $this->assertPhpLints($fileSeed);
        $this->assertPhpLints($fileShort);

        // The wrap, byte-exact: the knob default in the signature and the
        // ORIGINAL statement carried inside the gate at the hole position.
        $this->assertStringContainsString('function charge(array $row, bool $includeFee = false): mixed', $artifact);
        $this->assertStringContainsString("if (\$includeFee) {\n    \$fee = \$fee + 1;\n}", $artifact,
            'the optional segment survives inside the knob gate — not deleted (the output-001 defect)');
        // The acceptance grep-gone invariant: nowhere in ANY generated or
        // rewritten file does a substituted hole print as a bare knob read.
        foreach ([$artifact, (string) file_get_contents($fileSeed), (string) file_get_contents($fileShort)] as $bytes) {
            $this->assertDoesNotMatchRegularExpression('/^\s*\$includeFee\s*;\s*$/m', $bytes,
                'a substituted hole is never a bare knob read');
        }

        // AST pin (mutation-reading the wrap-revert): the gate is an If_
        // whose cond is the knob Variable and whose single carried
        // statement is the ORIGINAL assignment.
        $stmts = (new AstParser())->parseCode($artifact);
        $this->assertNotNull($stmts);
        $fn = null;
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                foreach ($stmt->stmts as $inner) {
                    if ($inner instanceof Node\Stmt\Function_ && $inner->name->toString() === 'charge') {
                        $fn = $inner;
                    }
                }
            }
        }
        $this->assertInstanceOf(Node\Stmt\Function_::class, $fn);
        $this->assertCount(2, $fn->params);
        $this->assertSame('includeFee', (string) $fn->params[1]->var->name);
        $this->assertInstanceOf(Node\Expr\ConstFetch::class, $fn->params[1]->default);
        $this->assertSame('false', strtolower($fn->params[1]->default->name->toString()));
        $gates = array_values(array_filter($fn->stmts, static fn ($s): bool => $s instanceof Node\Stmt\If_));
        $this->assertCount(1, $gates, 'exactly the one gate stands where the segment used to vanish');
        $gate = $gates[0];
        $this->assertInstanceOf(Node\Expr\Variable::class, $gate->cond);
        $this->assertSame('includeFee', $gate->cond->name);
        $this->assertCount(1, $gate->stmts);
        $this->assertInstanceOf(Node\Stmt\Expression::class, $gate->stmts[0]);
        $this->assertInstanceOf(Node\Expr\Assign::class, $gate->stmts[0]->expr,
            'the gate carries the original $fee = $fee + 1 assignment');

        // Both call paths, observable == pre-apply, pinned byte-exact on
        // child-php drivers (seed knob=true keeps the increment; short
        // knob=false never had it; the direct arms prove the gate itself
        // admits/declines under the same knob).
        $this->assertSame(
            "BILL:11:A\nSTAMP:11\nmember:11\nBILL:11:A\nSTAMP:11\ndirect-true:11\nBILL:10:A\nSTAMP:10\ndirect-false:10\n",
            $this->runChargeDriver($dir, $fileSeed),
            'the seed member call path keeps the increment behavior exactly',
        );
        $this->assertSame(
            "BILL:10:A\nSTAMP:10\nmember:10\nBILL:11:A\nSTAMP:11\ndirect-true:11\nBILL:10:A\nSTAMP:10\ndirect-false:10\n",
            $this->runChargeDriver($dir, $fileShort),
            'the short member call path skips what it always skipped',
        );
    }

    public function testUnwrappableOptionalHoleRidesTheSkippedSpineAndWritesNothing(): void
    {
        // acceptance-2 through the REPORTER surface: the same charge corpus
        // with the located hole's path deliberately rewritten to an
        // expression slot (['stmts',1] statement → ['stmts',0,'expr'] the
        // `\$fee = \$row['fee']` assignment's inner expression). The gate
        // cannot carry that without deleting the segment again, so apply
        // must refuse loudly — the named verdict rides the '# Skipped:'
        // spine with its error - prefix and its tree-unchanged clause, and
        // the tree gains zero bytes (Applied: 0, no artifact directory).
        $dir = $this->makeScratchDir();
        [$tree, $cluster] = $this->buildChargeCorpus($dir);
        $fileSeed = $tree . '/chargeSeed.php';
        $fileShort = $tree . '/chargeShort.php';
        $preSeed = (string) file_get_contents($fileSeed);
        $preShort = (string) file_get_contents($fileShort);

        $optional = array_values(array_filter(
            $cluster->holes,
            static fn (Hole $hole): bool => $hole->kind === 'optional_block',
        ))[0];
        $cluster->holePaths[$optional->placeholder] = ['stmts', 0, 'expr'];

        $out = $dir . '/patch';
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: Config::defaults([$tree]),
        );
        (new RefactorPatchReporter(new SourceTextStore([$tree])))->writeTo($report, $out, apply: true, dryRun: false);

        $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        $this->assertStringContainsString("# Skipped:\n", $summary);
        $this->assertStringContainsString('error - ', $summary, 'the mid-apply refusal rides the error-prefixed spine row');
        $this->assertStringContainsString('refusing cluster', $summary);
        $this->assertStringContainsString('an optional_block hole whose template segment cannot be carried', $summary,
            'the named taxonomy verdict, not a generic crash line');
        $this->assertStringContainsString('The tree is unchanged; no files were written.', $summary,
            'the zero-write clause ships inside the refusal itself');
        $this->assertStringContainsString('# Applied: 0 clusters', $summary);

        // mutation-reading: any byte landing reddens these legs.
        $this->assertSame($preSeed, (string) file_get_contents($fileSeed));
        $this->assertSame($preShort, (string) file_get_contents($fileShort));
        $this->assertDirectoryDoesNotExist($dir . '/out/Refactored');
        $this->assertDirectoryDoesNotExist($out . '/Refactored');
    }

    public function testTheFreeVariableDoorRidesTheSkippedSpineWithZeroBytes(): void
    {
        // output-S03 acceptance-2 through the REPORTER surface, the
        // repro4 shape: the finding's OWN corpus (label_alpha/label_beta
        // sharing `array $row`, whose match regions — the hoists
        // BlockExtractor mints at lines 4-7 — read that enclosing $row,
        // which nothing in a region-level signature emits). Direct apply
        // throws the family type; the reporter rides the SAME verdict
        // onto the '# Skipped:' spine via its error - row — the spine
        // vocabulary stays the family's message, no forked format — and
        // the tree gains zero bytes.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/tree';
        mkdir($tree, 0o775, true);
        $srcA = "<?php\nfunction label_alpha(array \$row): string {\n    \$trace = [];\n    \$tag = match (true) {\n        \$row['n'] > 10 => error_log('gate') . 'hot',\n        default => 'cold',\n    };\n    \$trace[] = \$tag;\n    return \$tag;\n}\n";
        $srcB = "<?php\nfunction label_beta(array \$row, int \$offset): string {\n    \$buf = str_repeat('x', \$offset);\n    \$tag = match (true) {\n        \$row['n'] > 20 => error_log('gate') . 'hot',\n        default => 'cold',\n    };\n    return \$buf . \$tag;\n}\n";
        file_put_contents($tree . '/a.php', $srcA);
        file_put_contents($tree . '/b.php', $srcB);

        $blocks = [];
        foreach ([$tree . '/a.php', $tree . '/b.php'] as $file) {
            $stmts = (new AstParser())->parseCode((string) file_get_contents($file));
            $this->assertNotNull($stmts);
            foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
                if ($block->kind === 'match') {
                    $blocks[] = $block;
                }
            }
        }
        $this->assertCount(2, $blocks, 'fixture: the two match regions the finding reproved');

        $cluster = new Cluster('S03R', $blocks, 0.9, false);
        (new AntiUnifier())->unify($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('the region hoist reads the enclosing $row — the door must refuse, not land a cold-answering function');
        } catch (FreeVariableApplyRefusal $e) {
            $this->assertStringContainsString('free-variable: $row', $e->getMessage());
        }

        $out = $dir . '/patch';
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: Config::defaults([$tree]),
        );
        (new RefactorPatchReporter(new SourceTextStore([$tree])))->writeTo($report, $out, apply: true, dryRun: false);

        $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        $this->assertStringContainsString("# Skipped:\n", $summary);
        $this->assertStringContainsString('error - ', $summary, 'the named refusal rides the error-prefixed spine row');
        $this->assertStringContainsString('free-variable: $row', $summary,
            'the spine carries the voice through the family message itself — not a generic crash line');
        $this->assertStringContainsString('The tree is unchanged; no files were written.', $summary);
        $this->assertStringContainsString('# Applied: 0 clusters', $summary);

        // mutation-reading: any byte landing reddens these legs.
        $this->assertSame($srcA, (string) file_get_contents($tree . '/a.php'), 'the member files are byte-untouched');
        $this->assertSame($srcB, (string) file_get_contents($tree . '/b.php'));
        $this->assertDirectoryDoesNotExist($dir . '/out/Refactored');
        $this->assertDirectoryDoesNotExist($out . '/Refactored');
    }

    public function testTheSoundLabelPairLandsThroughTheDoorAndAnswersIdentically(): void
    {
        // The precision half of acceptance-2 (the no-sledgehammer arm,
        // sibling of the refuse test above): a label corpus WITHOUT the
        // defect — both members declare the SAME `array $row`, so the
        // hoist's only foreign-looking read is a promoted formal and the
        // divergent thresholds ride a hole the synthesizer names
        // $threshold. The REAL pipeline stages cluster it, the door lets
        // it through, and the applied tree answers byte-identically to
        // the pristine original under child-php drivers — the
        // label(['n'] => 50)-class behavior pins that the masked repro
        // never executed.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/tree';
        $orig = $dir . '/orig';
        mkdir($tree, 0o775, true);
        mkdir($orig, 0o775, true);
        $alpha = "<?php\n"
            . "echo 'a50:' . label_alpha(['n' => 50]) . \"\\n\";\n"
            . "echo 'a15:' . label_alpha(['n' => 15]) . \"\\n\";\n"
            . "function label_alpha(array \$row): string { \$label = \$row['n'] > 10 ? 'hot' : 'cold'; \$trace = [\$label]; return \$trace[0]; }\n";
        $beta = "<?php\n"
            . "echo 'b15:' . label_beta(['n' => 15]) . \"\\n\";\n"
            . "echo 'b50:' . label_beta(['n' => 50]) . \"\\n\";\n"
            . "function label_beta(array \$row): string { \$label = \$row['n'] > 20 ? 'hot' : 'cold'; \$trace = [\$label]; return \$trace[0]; }\n";
        foreach ([$tree, $orig] as $sub) {
            file_put_contents($sub . '/alpha.php', $alpha);
            file_put_contents($sub . '/beta.php', $beta);
        }

        $target = null;
        foreach ($this->runPipeline($tree, minBlockSize: 3) as $cluster) {
            $allFunctions = $cluster->size() >= 2;
            foreach ($cluster->members as $member) {
                if ($member->kind !== 'function') {
                    $allFunctions = false;
                    break;
                }
            }
            if ($allFunctions) {
                $target = $cluster;
            }
        }
        $this->assertNotNull($target, 'fixture: the real pipeline clusters the label pair');
        $this->assertStringContainsString('$row', (string) $target->signature,
            'the shared formal rides the emitted signature — the very set the door binds against');

        $returned = (new ApplyExtractor())->apply($target, $dir . '/out');
        $this->assertCount(2, $returned, 'the sound hoist lands — the door is a door, not a wall');
        $this->assertPhpLints($this->onlyArtifact($dir)['path']);

        $expected = "a50:hot\na15:hot\nb15:cold\nb50:hot\n";
        $this->assertSame(
            $expected,
            $this->runRequireDriver($dir, false, [$orig . '/alpha.php', $orig . '/beta.php']),
            'fixture: the pristine corpus answers as the label family promises',
        );
        $this->assertSame(
            $expected,
            $this->runRequireDriver($dir, true, [$tree . '/alpha.php', $tree . '/beta.php']),
            'the applied tree answers IDENTICALLY — promoted formals bind through the whole rewrite',
        );
    }

    /**
     * The php-dup-finder-output-001 repro corpus through the production
     * stages: seed `charge()` carries `$fee = $fee + 1;`, short member
     * lacks it; six/five statements keep the pair above the similarity
     * floor (a leaner shape forms NO cluster — pinned during S01).
     *
     * @return array{0: string, 1: Cluster} [treeDir, cluster]
     */
    private function buildChargeCorpus(string $dir): array
    {
        $tree = $dir . '/tree';
        mkdir($tree, 0o775, true);
        file_put_contents($tree . '/chargeSeed.php', "<?php\nfunction charge(array \$row) { \$fee = \$row['fee']; \$fee = \$fee + 1; \$label = bind_label(\$row['who']); bill_row(\$fee, \$label); audit_stamp(\$fee); return \$fee; }\n");
        file_put_contents($tree . '/chargeShort.php', "<?php\nfunction charge(array \$row) { \$fee = \$row['fee']; \$label = bind_label(\$row['who']); bill_row(\$fee, \$label); audit_stamp(\$fee); return \$fee; }\n");
        return [$tree, $this->findClusterNamed($this->runPipeline($tree), 'charge', 'function')
            ?? $this->fail('fixture: the real pipeline must cluster the charge pair')];
    }

    /**
     * Child-php driver for the charge corpus: stub, then the rewritten
     * member, then the member call and both DIRECT artifact arms — the
     * observable of every path pinned in one stdout.
     */
    private function runChargeDriver(string $dir, string $memberFile): string
    {
        $driver = $dir . '/driver_' . basename($memberFile, '.php') . '.php';
        file_put_contents($driver, "<?php\n"
            . "error_reporting(E_ALL);\n"
            . "require " . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n"
            . "require " . var_export($memberFile, true) . ";\n"
            . "function bind_label(\$who) { return strtoupper(\$who); }\n"
            . "function bill_row(\$fee, \$label) { echo \"BILL:{\$fee}:{\$label}\\n\"; }\n"
            . "function audit_stamp(\$fee) { echo \"STAMP:{\$fee}\\n\"; }\n"
            . "echo 'member:' . charge(['fee' => 10, 'who' => 'a']) . \"\\n\";\n"
            . "echo 'direct-true:' . \\Refactored\\charge(['fee' => 10, 'who' => 'a'], true) . \"\\n\";\n"
            . "echo 'direct-false:' . \\Refactored\\charge(['fee' => 10, 'who' => 'a'], false) . \"\\n\";");
        $output = shell_exec('php ' . escapeshellarg($driver) . ' 2>&1');
        $this->assertIsString($output, 'fixture: the child php run produced output');
        return $output;
    }

    public function testVoidClassMethodMembersDelegateInsideTheClassBody(): void
    {
        // The method-in-class half, through the real stages: the finding's
        // headline symptom was php's own `unexpected token "return"` —
        // pre-S46 the rewrite left `class LedgerA { return \Refactored\…;
        // }`, which php-parser refuses, so even the re-parse guard (S48)
        // refused the whole cluster. Now the method stays, keeps its
        // signature (param + : void ride through), delegates through a
        // bare statement (void may not return the abstraction's value),
        // and every sibling declaration in the class survives beside it.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/ledger';
        mkdir($tree, 0o775, true);
        $fileA = $tree . '/LedgerA.php';
        $fileB = $tree . '/LedgerB.php';
        file_put_contents($fileA, "<?php\n"
            . "class LedgerA {\n"
            . "    public function post(\$value): void { logEntry(); sealOne(); }\n"
            . "    public function helperA() { echo \"HA\\n\"; }\n"
            . "}\n");
        file_put_contents($fileB, "<?php\n"
            . "class LedgerB {\n"
            . "    public function post(\$value): void { logEntry(); }\n"
            . "    public function helperB() { echo \"HB\\n\"; }\n"
            . "}\n");

        $cluster = $this->findClusterNamed($this->runPipeline($tree), 'post', 'method');
        $this->assertNotNull($cluster, 'the real pipeline must cluster the post() pair');
        $this->assertSame(2, $cluster->size());

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertEqualsCanonicalizing([$fileA, $fileB], $returned);

        foreach ([$fileA, $fileB] as $memberFile) {
            $this->assertPhpLints($memberFile, 'a rewritten class body that php -l refuses is the output-002 shape');
        }
        foreach ((array) glob($dir . '/out/Refactored/*.php') as $artifact) {
            $this->assertPhpLints($artifact);
        }

        $stmtsA = (new AstParser())->parseCode((string) file_get_contents($fileA));
        $this->assertNotNull($stmtsA, 'the rewritten class file re-parses (the acceptance php-parser leg)');
        $classA = null;
        foreach ($stmtsA as $stmt) {
            if ($stmt instanceof Node\Stmt\Class_) {
                $classA = $stmt;
            }
        }
        $this->assertInstanceOf(Node\Stmt\Class_::class, $classA);
        foreach ($classA->stmts as $bodyStmt) {
            $this->assertNotInstanceOf(Node\Stmt\Return_::class, $bodyStmt,
                'acceptance: no top-level Return_ in the class body (AST check)');
        }

        $post = $classA->getMethod('post');
        $this->assertNotNull($post, 'the class still declares post()');
        $this->assertCount(1, $post->params, 'the signature survives the rewrite');
        $this->assertSame('value', (string) $post->params[0]->var->name);
        $this->assertInstanceOf(Node\Identifier::class, $post->returnType);
        $this->assertSame('void', (string) $post->returnType->name);
        $this->assertCount(1, $post->stmts);
        $this->assertInstanceOf(Node\Stmt\Expression::class, $post->stmts[0],
            'the : void member delegates without returning');
        $call = $post->stmts[0]->expr;
        $this->assertInstanceOf(Node\Expr\FuncCall::class, $call);
        $this->assertInstanceOf(Node\Name\FullyQualified::class, $call->name,
            'S47 law: the delegation is fully qualified');
        $this->assertStringStartsWith('Refactored\\', $call->name->toString());

        $this->assertNotNull($classA->getMethod('helperA'), 'the sibling declaration survives');
        $stmtsB = (new AstParser())->parseCode((string) file_get_contents($fileB));
        $this->assertNotNull($stmtsB);
        foreach ($stmtsB as $stmt) {
            if ($stmt instanceof Node\Stmt\Class_) {
                foreach ($stmt->stmts as $bodyStmt) {
                    $this->assertNotInstanceOf(Node\Stmt\Return_::class, $bodyStmt);
                }
                $this->assertNotNull($stmt->getMethod('post'));
                $this->assertNotNull($stmt->getMethod('helperB'));
            }
        }

        // EXEC leg (output-001 / O-01): the artifact's body comes from
        // these `: void` methods, whose member bodies carry no return at
        // all — pre-fix the `: mixed` artifact fell off its end and the
        // FIRST post() call fatals "none returned" at EXEC. With the
        // shipped tail `return null;` both delegations run — the seed's
        // knob keeps the gated sealOne(), the short row skips it — and the
        // child answers with a clean byte-exact bar: any fatal, warning or
        // unreachable-echo loss breaks the match.
        $driver = $dir . '/drv_void.php';
        file_put_contents($driver, "<?php\n"
            . "error_reporting(E_ALL);\n"
            . "require " . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n"
            . "require " . var_export($fileA, true) . ";\n"
            . "require " . var_export($fileB, true) . ";\n"
            . "function logEntry() { echo \"LOG\\n\"; }\n"
            . "function sealOne() { echo \"SEAL\\n\"; }\n"
            . "(new LedgerA())->post('x');\n"
            . "(new LedgerB())->post('y');\n"
            . "echo \"BOTH-RAN\\n\";\n");
        $output = shell_exec('timeout 30 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($driver) . ' 2>&1');
        $this->assertIsString($output, 'fixture: the timed child php run produced output');
        $this->assertSame("LOG\nSEAL\nLOG\nBOTH-RAN\n", $output,
            'both : void delegations execute through the tail-terminated artifact');
    }

    // ── output-S02: self-called mined names + fully-qualified printing, run e2e ──

    public function testSelfCalledMinedVerbBallotedEndToEndBothTreesReturnTheSameValue(): void
    {
        // Leg 3, recursion-crash arm (php-dup-finder-output-002 repro). Two
        // top-level if-regions (nameless members, so the ONLY name source is
        // the callee-mined verb) call hole-free audit(7) twice; the miner
        // names the abstraction 'audit' — the exact poison the finding
        // documents: hoisted as Refactored\audit, the body's audit(7) would
        // resolve back to itself and the applied tree stack-overflows at
        // EXEC (php -l can never see this). The registry ballot drops the
        // name BEFORE apply, and the applied tree must then RETURN exactly
        // what the untouched original tree returns — value equality pinned
        // through child-php drivers on both trees under a hard timeout.
        // (The tail `$z = 'A1'` carries the members' differing hole: a
        // region that hoists a `return` is refused by the output-S04 door,
        // and the require-value this line used to return was inert — the
        // driver echoes, it never prints require's return.)
        $dir = $this->makeScratchDir();
        $tree = $dir . '/pdr';
        $this->assertTrue(mkdir($tree, 0o775, true));
        $regionA = <<<'PHP'
            <?php
            if (true) {
                $r = audit(7);
                $q = audit(7);
                $s = strrev($q);
                echo $s;
                $z = 'A1';
            }
            PHP;
        file_put_contents($tree . '/alpha.php', $regionA . "\n");
        file_put_contents($tree . '/beta.php', str_replace('A1', 'B1', $regionA) . "\n");

        // Snapshot the ORIGINALS before any rewrite — the equality arm runs
        // against these exact bytes.
        $orig = $dir . '/orig';
        $this->assertTrue(mkdir($orig, 0o775, true));
        copy($tree . '/alpha.php', $orig . '/alpha.php');
        copy($tree . '/beta.php', $orig . '/beta.php');

        $clusters = $this->runPipeline($tree, minBlockSize: 3);
        $cluster = $this->findMinedCluster($clusters, 'audit');
        $this->assertNotNull($cluster,
            'fixture: the real miner must name this corpus after its own hole-free callee — the finding repro shape');

        // The exclusion pass (ReportStage runs this same call before every
        // sink) renames the poisoned proposal at the single decision point.
        $this->assertSame(1, (new FunctionNameRegistry())->resolve($clusters));
        $this->assertStringStartsWith('function extractedFunction(', (string) $cluster->signature);

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertCount(2, $returned);

        $artifact = $this->onlyArtifact($dir);
        $this->assertPhpLints($artifact['path'], 'the balloted artifact');
        foreach ($returned as $memberPath) {
            $this->assertPhpLints($memberPath, 'a rewritten member');
        }

        // Ballot AND print both visible in the emitted bytes: the name is
        // the neutral fallback and the callee keeps reaching its global.
        $this->assertStringContainsString('function extractedFunction(', $artifact['bytes']);
        $this->assertStringContainsString('\\audit(7)', $artifact['bytes']);
        $this->assertDoesNotMatchRegularExpression('/(?<!\\\\)\baudit\s*\(/', $artifact['bytes'],
            'no bare self-resolving audit() call survives into the namespaced body');

        $expected = '0707'; // strrev(audit(7)) = strrev('70') = '07' echoed once per file
        $originalOut = $this->runRequireDriver($dir, false, [$orig . '/alpha.php', $orig . '/beta.php']);
        $this->assertSame($expected, $originalOut, 'the untouched original tree returns its value');
        $appliedOut = $this->runRequireDriver($dir, true, [$tree . '/alpha.php', $tree . '/beta.php']);
        // (rewritten members ride $tree — apply() rewrote them in place)
        $this->assertSame($expected, $appliedOut,
            'the applied tree called through the rewritten members returns the SAME value within the timeout — no recursion crash');
        $this->assertSame($originalOut, $appliedOut);
    }

    public function testPrintLegQualifiesEveryBuiltinCallInAHoistedBodyEndToEnd(): void
    {
        // Leg 3, builtin-shadowing arm (the finding's paired repro): a
        // hoisted `error_log(...)` body sits under `namespace Refactored;`.
        // A tie in the verb tally means the ballot never even fires here
        // (the builder itself lands on extractedFunction) — what protects
        // the run is the GENERIC printing leg: every unqualified call in
        // the emitted function file ships fully-qualified, so no future
        // generated function can ever shadow a callee. The byte pin, the
        // AST pin and the value-equality driver each hold their own arm.
        // (Same tail re-cut as the ballot leg: the differing hole rides
        // `$z`, not a hoisted `return` — the output-S04 door refuses any
        // region that would hand control back through the wrapped call.)
        $dir = $this->makeScratchDir();
        $tree = $dir . '/pdrB';
        $this->assertTrue(mkdir($tree, 0o775, true));
        $regionA = <<<'PHP'
            <?php
            if (true) {
                error_log('seed', 3, '/dev/null');
                $s = strrev('70');
                $t = strtoupper($s);
                echo $t;
                $z = 'A1';
            }
            PHP;
        file_put_contents($tree . '/alpha.php', $regionA . "\n");
        file_put_contents($tree . '/beta.php', str_replace('A1', 'B1', $regionA) . "\n");

        $orig = $dir . '/orig';
        $this->assertTrue(mkdir($orig, 0o775, true));
        copy($tree . '/alpha.php', $orig . '/alpha.php');
        copy($tree . '/beta.php', $orig . '/beta.php');

        $clusters = $this->runPipeline($tree, minBlockSize: 3);
        $cluster = $this->findMinedCluster($clusters, 'extractedFunction');
        $this->assertNotNull($cluster, 'fixture: a tied verb tally lands on the neutral name (nothing to ballot — the print leg is the whole defense here)');
        $this->assertSame(0, (new FunctionNameRegistry())->resolve($clusters),
            'the neutral name is not called by the body, so the ballot abstains');

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertCount(2, $returned);

        $artifact = $this->onlyArtifact($dir);
        $this->assertPhpLints($artifact['path'], 'the printed artifact');
        foreach (['error_log', 'strrev', 'strtoupper'] as $callee) {
            $this->assertStringContainsString('\\' . $callee . '(', $artifact['bytes'],
                "the hoisted body prints {$callee} fully-qualified");
        }
        $this->assertDoesNotMatchRegularExpression(
            '/(?<!\\\\)\b(?:error_log|strrev|strtoupper)\s*\(/',
            $artifact['bytes'],
            'no unqualified spelling of any hoisted callee survives in the emitted bytes',
        );

        // AST arm (mutation-reading a comment-only "fix"): re-parse the
        // artifact and require EVERY FuncCall name node to be FullyQualified.
        $stmts = (new AstParser())->parseCode($artifact['bytes']);
        $this->assertNotNull($stmts, 'the artifact re-parses');
        $funcCalls = $this->collectFuncCallNames($stmts);
        $this->assertGreaterThanOrEqual(3, count($funcCalls), 'fixture: the body really hoisted the three callee rows');
        foreach ($funcCalls as $nameNode) {
            $this->assertInstanceOf(Node\Name\FullyQualified::class, $nameNode,
                'every emitted call is fully-qualified — bare: ' . $nameNode->toString());
        }

        $expected = '0707';
        $this->assertSame($expected, $this->runRequireDriver($dir, false, [$orig . '/alpha.php', $orig . '/beta.php']));
        $this->assertSame($expected, $this->runRequireDriver($dir, true, [$tree . '/alpha.php', $tree . '/beta.php']),
            'the applied tree returns the original value within the timeout — the qualified builtins resolve global at runtime');
    }

    public function testBuildFunctionFileQualifiesBareCallNamesOnly(): void
    {
        // The printing leg spelled out per name-class: only a bare `foo()`
        // gains the leading backslash. A Qualified (`Sub\helper()`) keeps
        // its historical relative spelling (disclosed drift, impl report —
        // guessing current-namespace prefixing would change resolution for
        // code that already parses), an already-FullyQualified call stays
        // byte-identical, `namespace\rel()` stays relative, and method
        // calls never qualify.
        $cluster = new Cluster(
            'FBUILDFILE0000000',
            [
                new Block('m1.php', new LineRange(1, 6), 'if', null, null, null, new Node\Stmt\Nop()),
                new Block('m2.php', new LineRange(1, 6), 'if', null, null, null, new Node\Stmt\Nop()),
            ],
            0.95,
            false,
        );
        $cluster->signature = 'function thing(mixed $v): mixed';

        $source = <<<'PHP'
            <?php
            if (true) {
                Sub\helper();
                \Glob\x();
                namespace\rel();
                $w->m();
                error_log('x');
            }
            PHP;
        $stmts = (new AstParser())->parseCode($source . "\n");
        $this->assertIsArray($stmts, 'fixture: the probe source parses');

        $extractor = new ApplyExtractor();
        $bytes = (new \ReflectionMethod($extractor, 'buildFunctionFile'))
            ->invoke($extractor, 'thing', $stmts[0], $cluster);

        $this->assertStringContainsString('function thing(', $bytes);
        $this->assertStringContainsString('\\error_log(', $bytes, 'the bare callee gains the leading backslash');
        $this->assertDoesNotMatchRegularExpression('/(?<!\\\\)\berror_log\s*\(/', $bytes);
        $this->assertStringContainsString('Sub\helper();', $bytes, 'a Qualified name is left alone');
        $this->assertStringNotContainsString('\\Sub\helper(', $bytes, 'and never gains the leading backslash');
        $this->assertStringContainsString('\Glob\x();', $bytes, 'an already-FullyQualified call stays byte-identical');
        $this->assertStringNotContainsString('\\\Glob', $bytes);
        $this->assertStringContainsString('namespace\rel();', $bytes, 'a Relative call stays relative');
        $this->assertStringContainsString('$w->m();', $bytes, 'method calls are not functions');
        $lintFile = tempnam(sys_get_temp_dir(), 's02c');
        $this->assertIsString($lintFile);
        file_put_contents($lintFile, $bytes);
        $lint = (string) shell_exec('php -l ' . escapeshellarg($lintFile) . ' 2>&1');
        @unlink($lintFile);
        $this->assertStringContainsString('No syntax errors', (string) $lint, 'the emitted file lints — ' . $lint);
    }

    // ── output-S04 (php-dup-finder-output-004, -007): the statement-region arm ──

    public function testStatementRegionMembersApplyThroughTheWrappedCallAndBothTreesAnswerIdentically(): void
    {
        // Acceptance 1, end to end: a kinds=if,if cluster's apply LANDS a
        // correct rewrite — the region's bytes are replaced by the wrapped
        // call STATEMENT (never php-parser's "Trying to replace statement"
        // fault), and an EXTERNAL run of the applied tree answers exactly
        // like the untouched original under both env postures. This is the
        // ruled arm of the plan: statement regions are IMPLEMENTED, not
        // refused. The artifact's `: mixed` contract is kept honest by the
        // explicit null tail (a strict_types fall-off is an EXEC TypeError
        // — the pre-S46 landmine the first behavior run of the region
        // path stepped on).
        $dir = $this->makeScratchDir();
        $tree = $dir . '/regions';
        mkdir($tree, 0o775, true);
        $codeA = "<?php\n"
            . "function gateRegionA(): string {\n"
            . "    if (getenv('A_SET')) {\n"
            . "        echo 'head-a';\n"
            . "        echo 'mid-a';\n"
            . "    }\n"
            . "    return 'rest-a';\n"
            . "}\n";
        $codeB = str_replace(
            ['gateRegionA', 'A_SET', 'head-a', 'mid-a', 'rest-a'],
            ['gateRegionB', 'B_SET', 'head-b', 'mid-b', 'rest-b'],
            $codeA,
        );
        $fileA = $tree . '/gateA.php';
        $fileB = $tree . '/gateB.php';
        file_put_contents($fileA, $codeA);
        file_put_contents($fileB, $codeB);
        $origA = $dir . '/origA.php';
        $origB = $dir . '/origB.php';
        file_put_contents($origA, $codeA);
        file_put_contents($origB, $codeB);

        $cluster = $this->findPureIfCluster($this->runPipeline($tree));
        $this->assertNotNull($cluster, 'the real pipeline must cluster the if,if region pair');
        $this->assertSame(2, $cluster->size());

        // Original tree, both postures, one row each (echoes ride before
        // the driver's echo of the returns — order is part of the pin).
        $onSet = $this->runRegionTree($dir, false, [$origA, $origB], "putenv('A_SET=1'); putenv('B_SET=1');");
        $this->assertSame("head-amid-arest-a|head-bmid-brest-b\n", $onSet, 'fixture: the ORIGINAL trees answer so');
        $offSet = $this->runRegionTree($dir, false, [$origA, $origB], '');
        $this->assertSame("rest-a|rest-b\n", $offSet, 'fixture: the ORIGINAL trees answer so with both gates off');

        $returned = (new ApplyExtractor())->apply($cluster, $dir . '/out');
        $this->assertEqualsCanonicalizing([$fileA, $fileB], $returned,
            'the S44L contract: exactly the member files, verified');

        foreach ([$fileA, $fileB] as $memberFile) {
            $this->assertPhpLints($memberFile);
        }
        foreach ((array) glob($dir . '/out/Refactored/*.php') as $artifact) {
            $this->assertPhpLints($artifact);
        }

        $appliedA = (string) file_get_contents($fileA);
        $this->assertMatchesRegularExpression(
            "/\\\\Refactored\\\\\w+\('A_SET', 'head-a', 'mid-a'\);/",
            $appliedA,
            'the region stands replaced by the wrapped call statement — its own observed rows, in signature order',
        );
        $this->assertStringNotContainsString(
            'return \Refactored\\',
            $appliedA,
            'a statement-region site delegates as a STATEMENT — the memberHint and the applied bytes agree (acceptance 3)',
        );
        $this->assertStringContainsString("return 'rest-a';", $appliedA, 'the code around the region rides untouched');
        $this->assertStringContainsString(
            '    return null;',
            $this->onlyArtifact($dir)['bytes'],
            'the region artifact satisfies its : mixed contract explicitly — no strict_types fall-off at EXEC',
        );

        // The behavior bar: the APPLIED tree answers IDENTICALLY in both
        // postures (and against the literal rows, so "equal" can never be
        // an equal-pair-of-empty-runs lie).
        $this->assertSame(
            $onSet,
            $this->runRegionTree($dir, true, [$fileA, $fileB], "putenv('A_SET=1'); putenv('B_SET=1');"),
            'applied tree == original tree with both gates on',
        );
        $this->assertSame(
            $offSet,
            $this->runRegionTree($dir, true, [$fileA, $fileB], ''),
            'applied tree == original tree with both gates off',
        );
    }

    public function testARegionThatReturnsIsRefusedByTheDoorWithZeroBytes(): void
    {
        // Acceptance 2's floor at the extractor door: the finding's shape
        // — a region hoisting an early `return` the wrapped call would
        // swallow — refuses NAMED, in the family voice with the
        // tree-unchanged clause, before a single byte exists. A direct
        // apply() caller cannot land the dishonest tree the CLI gate
        // already skipped.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/returns';
        mkdir($tree, 0o775, true);
        $codeA = "<?php\n"
            . "function runOne(): string {\n"
            . "    if (getenv('ONE_SET')) {\n"
            . "        error_log('alpha');\n"
            . "        return 'early-one';\n"
            . "    }\n"
            . "    return 'rest-one';\n"
            . "}\n";
        $codeB = str_replace(
            ['runOne', 'ONE_SET', 'alpha', 'early-one', 'rest-one'],
            ['runTwo', 'TWO_SET', 'beta', 'early-two', 'rest-two'],
            $codeA,
        );
        $fileA = $tree . '/r1.php';
        $fileB = $tree . '/r2.php';
        file_put_contents($fileA, $codeA);
        file_put_contents($fileB, $codeB);

        $cluster = $this->findPureIfCluster($this->runPipeline($tree));
        $this->assertNotNull($cluster, 'the real pipeline must cluster the returning if,if pair');

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('the door must refuse a region that hoists a return');
        } catch (RegionKindApplyRefusal $e) {
            $this->assertStringContainsString('cannot hoist: a `return`', $e->getMessage());
            $this->assertStringContainsString('The tree is unchanged; no files were written.', $e->getMessage());
            $this->assertStringNotContainsString(
                'Trying to replace',
                $e->getMessage(),
                'the named refusal replaces the raw php-parser fault as the operator-facing verdict',
            );
        }

        $this->assertFileDoesNotExist($dir . '/out', 'zero writes: the output root never opened');
        $this->assertSame($codeA, (string) file_get_contents($fileA), 'the member tree is byte-unchanged');
        $this->assertSame($codeB, (string) file_get_contents($fileB), 'and so is its twin');
    }

    public function testTheGateSkipsAReturnRegionOnBothSurfacesWithTheSameVerdict(): void
    {
        // Acceptance 2/3's CLI worlds, one fixture: the dry-run patch and
        // the F1b summary must AGREE (same verdict bytes), the summary must
        // count Applied: 0 (never the finding's 'Applied: 1' over a
        // swallowed return), and the raw php-parser sentence must be gone
        // from the emission path — a NAMED row, not a generic error.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/gate';
        mkdir($tree, 0o775, true);
        $codeA = "<?php\n"
            . "function runOne(): string {\n"
            . "    if (getenv('ONE_SET')) {\n"
            . "        error_log('alpha');\n"
            . "        return 'early-one';\n"
            . "    }\n"
            . "    return 'rest-one';\n"
            . "}\n";
        $codeB = str_replace(
            ['runOne', 'ONE_SET', 'alpha', 'early-one', 'rest-one'],
            ['runTwo', 'TWO_SET', 'beta', 'early-two', 'rest-two'],
            $codeA,
        );
        file_put_contents($tree . '/r1.php', $codeA);
        file_put_contents($tree . '/r2.php', $codeB);

        $cluster = $this->findPureIfCluster($this->runPipeline($tree));
        $this->assertNotNull($cluster, 'the real pipeline must cluster the returning if,if pair');

        $store = new SourceTextStore([$tree]);
        $patch = (new RefactorPatchReporter($store))->buildPatch($cluster, null, $store);
        $this->assertStringContainsString('*** MANUAL REVIEW REQUIRED ***', $patch);
        $this->assertStringContainsString(
            'member hoists a return (the wrapped call cannot exit the enclosing scope)',
            $patch,
            'the dry world names the hazard instead of hinting a rewrite that would lie',
        );

        $report = new Report(
            files: 2, blocks: 4, parseErrors: 0, clusters: [$cluster], config: Config::defaults([]),
        );
        (new RefactorPatchReporter($store))->writeTo($report, $dir . '/apply', apply: true, dryRun: false);
        $summary = (string) file_get_contents($dir . '/apply/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        $this->assertStringContainsString("# Applied: 0 clusters\n", $summary);
        $this->assertStringContainsString(
            '# cluster ' . $cluster->id . ': member hoists a return (the wrapped call cannot exit the enclosing scope)',
            $summary,
            'the real world speaks the SAME verdict bytes as the dry world (acceptance 3 agreement)',
        );
        $this->assertStringNotContainsString('# cluster ' . $cluster->id . ': error -', $summary,
            'a verdict rides Skipped as a verdict, not as a swallowed exception (S50 posture law)');
        $this->assertStringNotContainsString('Trying to replace', $summary,
            'the gone-invariant: the php-parser sentence never reaches an apply-summary line');
        $this->assertFileDoesNotExist($dir . '/apply/Refactored', 'the refused cluster opened no write window');
    }

    /** The cluster whose members are ALL 'if' blocks (size >= 2). */
    private function findPureIfCluster(array $clusters): ?Cluster
    {
        foreach ($clusters as $cluster) {
            if ($cluster->size() < 2) {
                continue;
            }
            $allIf = true;
            foreach ($cluster->members as $member) {
                if ($member->kind !== 'if') {
                    $allIf = false;
                    break;
                }
            }
            if ($allIf) {
                return $cluster;
            }
        }
        return null;
    }

    /**
     * Child-php driver for the region pair: (bootstrap stub when asked,)
     * require both member files, set the env posture, echo the two gates
     * joined by '|'. Combined stdout verbatim — warnings and fatals ride
     * it, so an exact-string bar is a hard one. timeout bounds the run.
     *
     * @param list<string> $requires
     */
    private function runRegionTree(string $dir, bool $autoload, array $requires, string $env): string
    {
        static $leg = 0;
        $driver = $dir . '/drv_s04_' . (++$leg) . '.php';
        $code = "<?php\nerror_reporting(E_ALL);\n";
        if ($autoload) {
            $code .= 'require ' . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n";
        }
        foreach ($requires as $file) {
            $this->assertFileExists($file, 'fixture: required file exists');
            $code .= 'require ' . var_export($file, true) . ";\n";
        }
        if ($env !== '') {
            $code .= $env . "\n";
        }
        $code .= "echo gateRegionA(), '|', gateRegionB(), \"\\n\";\n";
        file_put_contents($driver, $code);
        $output = shell_exec('timeout 30 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($driver) . ' 2>&1');
        $this->assertIsString($output, 'fixture: the timed child php run produced output');
        return $output;
    }

    // ── output-S02 fixtures ──────────────────────────────────────────────

    /**
     * The one non-bootstrap artifact the apply wrote, as path+bytes.
     *
     * @return array{path: string, bytes: string}
     */
    private function onlyArtifact(string $dir): array
    {
        $artifacts = array_values(array_filter(
            (array) glob($dir . '/out/Refactored/*.php'),
            static fn (string $f): bool => basename($f) !== '_autoload.php',
        ));
        $this->assertCount(1, $artifacts, 'fixture: exactly one abstraction artifact landed');
        $path = (string) $artifacts[0];
        return ['path' => $path, 'bytes' => (string) file_get_contents($path)];
    }

    /**
     * Child-php value driver: (bootstrap stub when asked,) then require
     * each file — the regions emit their observable at include time and
     * the echoes concatenate one stdout row. `timeout 30` bounds the whole
     * run: a pre-fix recursion either crashes fast (stack overflow) or
     * hangs into the timeout — either way it cannot return $expected.
     *
     * @param list<string> $requires files required in order
     */
    private function runRequireDriver(string $dir, bool $autoload, array $requires): string
    {
        static $leg = 0;
        $driver = $dir . '/drv_s02_' . (++$leg) . '.php';
        $code = "<?php\nerror_reporting(E_ALL);\n";
        if ($autoload) {
            $code .= 'require ' . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n";
        }
        $code .= "function audit(\$n) { return (string)(\$n * 10); }\n";
        foreach ($requires as $file) {
            $this->assertFileExists($file, 'driver fixture: required file exists');
            $code .= 'require ' . var_export($file, true) . ";\n";
        }
        file_put_contents($driver, $code);
        $output = shell_exec('timeout 30 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($driver) . ' 2>&1');
        $this->assertIsString($output, 'fixture: the timed child php run produced output');
        return $output;
    }

    /** The cluster whose signature declares $name with at least two members. */
    private function findMinedCluster(array $clusters, string $name): ?Cluster
    {
        foreach ($clusters as $cluster) {
            if ($cluster->size() >= 2 && FunctionNameRegistry::nameOf((string) $cluster->signature) === $name) {
                return $cluster;
            }
        }
        return null;
    }

    /**
     * Every FuncCall name node in the tree (the print leg's AST census).
     *
     * @param Node[]|Node $nodes
     * @return list<Node\Name>
     */
    private function collectFuncCallNames($nodes): array
    {
        $found = [];
        $walk = static function (Node $node) use (&$walk, &$found): void {
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                $found[] = $node->name;
            }
            foreach ($node->getSubNodeNames() as $sub) {
                $child = $node->{$sub};
                if ($child instanceof Node) {
                    $walk($child);
                } elseif (is_array($child)) {
                    foreach ($child as $item) {
                        if ($item instanceof Node) {
                            $walk($item);
                        }
                    }
                }
            }
        };
        foreach ((array) $nodes as $node) {
            if ($node instanceof Node) {
                $walk($node);
            }
        }
        return $found;
    }

    /**
     * @param list<Cluster> $clusters
     * @return Cluster|null the cluster whose members are ALL $kind blocks
     *                      named $name (the real clusterer may also form
     *                      unrelated ones on a small tree — never apply
     *                      to those)
     */
    private function findClusterNamed(array $clusters, string $name, string $kind): ?Cluster
    {
        foreach ($clusters as $cluster) {
            $match = $cluster->size() >= 2;
            foreach ($cluster->members as $member) {
                if ($member->kind !== $kind || $member->name !== $name) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                return $cluster;
            }
        }
        return null;
    }

    /**
     * The production pipeline, the OptionalBlocksTest driver — rooted scan
     * paths, real AntiUnifier hole/holePaths contract, S19 launcher
     * untouched. useCache/exactOnly false as every integration driver sets.
     *
     * @return list<Cluster>
     */
    private function runPipeline(string $tree, int $minBlockSize = 4): array
    {
        $config = new Config(
            paths: [$tree],
            exclude: Config::defaults([])->exclude,
            minBlockSize: $minBlockSize,
            // Tiny scratch corpus — the default max_df strips every n-gram.
            maxDocumentFrequency: 0.5,
            minClusterImpact: 1,
            lazyAst: false,
        );

        $state = new PipelineState($config);
        $out = new NullOutput();
        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: false))->run($state, $out);
        (new ClusterStage(exactOnly: false))->run($state, $out);
        (new RefactorStage(useCache: false))->run($state, $out);

        return $state->clusters;
    }

    /**
     * External-caller smoke harness (the pattern S49a/S49b reuse): child
     * php process, stub first so the abstraction is declared, then the
     * rewritten member, then call the original function and the function
     * declared after it. Combined output returned verbatim — exit noise,
     * warnings and fatals included, so an exact string match is a hard bar.
     */
    private function runDriver(string $dir, string $memberFile, string $laterFn): string
    {
        $driver = $dir . '/driver_' . $laterFn . '.php';
        file_put_contents($driver, "<?php\n"
            . "error_reporting(E_ALL);\n"
            . "require " . var_export($dir . '/out/Refactored/_autoload.php', true) . ";\n"
            . "require " . var_export($memberFile, true) . ";\n"
            . "function logEntry() { echo \"LOG\\n\"; }\n"
            . "function stampRow() { echo \"STAMP\\n\"; }\n"
            . "function sealOne() { echo \"SEAL\\n\"; }\n"
            . "if (!function_exists('performAudit')) { echo \"NO-AUDIT-DECL\\n\"; return; }\n"
            . "performAudit();\n"
            . "if (!function_exists('" . $laterFn . "')) { echo \"NO-LATER-DECL\\n\"; return; }\n"
            . $laterFn . "();\n");

        $output = shell_exec('php ' . escapeshellarg($driver) . ' 2>&1');
        $this->assertIsString($output, 'fixture: the child php run produced output');
        return $output;
    }

    private function assertPhpLints(string $path, string $message = ''): void
    {
        $lint = shell_exec('php -l ' . escapeshellarg($path) . ' 2>&1');
        $this->assertStringContainsString('No syntax errors', (string) $lint, ($message !== '' ? $message . ' — ' : '') . "php -l on {$path}");
    }
}
