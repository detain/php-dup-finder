<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\FunctionNameRegistry;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\SignatureBuilder;
use Phpdup\Util\LineRange;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\ParserFactory;

final class SignatureBuilderTest extends TestCase
{
    public function testEmptyClusterFallsBackToExtractedFunction(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertNotNull($cluster->signature);
        $this->assertStringContainsString('extractedFunction', (string)$cluster->signature);
    }

    public function testRequiredParamsRenderInOrder(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('literal', '$threshold', 'int'),
            $this->hole('literal', '$value', 'string'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: the builder renders the whole parameter list on
        // ONE line — from the old contains-pins 'int $threshold,' /
        // 'string $value,' (multi-line, trailing commas) to the exact
        // single-line truth.
        $this->assertSame('function extractedFunction(int $threshold, string $value): mixed', $sig);
        // required params must come before any defaulted ones
        $this->assertLessThan(strpos($sig, '$value'), strpos($sig, '$threshold'));
    }

    public function testOptionalBlockHolesRenderAsDefaultedBoolsAfterRequired(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('optional_block', '$includeFooBar', 'bool'),
            $this->hole('literal', '$value', 'string'),
            $this->hole('optional_block', '$includeBaz', 'bool'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;

        // output-S37 re-pin: from the old multi-line contains-pins
        // 'bool $includeFooBar = false,' / 'bool $includeBaz = false,' to the
        // exact single-line truth (defaults keep the ', ' join, no trailing
        // comma).
        $this->assertSame(
            'function extractedFunction(string $value, bool $includeFooBar = false, bool $includeBaz = false): mixed',
            $sig
        );

        // PHP requires defaulted params after required ones — verify by
        // string position.
        $valuePos     = strpos($sig, '$value');
        $fooBarPos    = strpos($sig, '$includeFooBar');
        $bazPos       = strpos($sig, '$includeBaz');
        $this->assertNotFalse($valuePos);
        $this->assertNotFalse($fooBarPos);
        $this->assertNotFalse($bazPos);
        $this->assertLessThan($fooBarPos, $valuePos, 'required must come before optional');
        $this->assertLessThan($bazPos,    $valuePos, 'required must come before optional');
    }

    public function testOptionalBlockOnlyClusterStillHasValidSignature(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('optional_block', '$includeA', 'bool'),
            $this->hole('optional_block', '$includeB', 'bool'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: multi-line contains-pins with trailing commas →
        // exact single-line truth (': mixed' is subsumed).
        $this->assertSame('function extractedFunction(bool $includeA = false, bool $includeB = false): mixed', $sig);
    }

    public function testClassStringTypeRendersAsString(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('name', '$model', 'class-string'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: 'string $model,' (multi-line contains) → exact
        // single-line truth.
        $this->assertSame('function extractedFunction(string $model): mixed', $sig);
        $this->assertStringNotContainsString('class-string', $sig);
    }

    public function testNullOnlyTypeRendersAsMixed(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('literal', '$value', 'null'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: 'mixed $value,' (multi-line contains) → exact single-line truth.
        $this->assertSame('function extractedFunction(mixed $value): mixed', $sig);
        $this->assertStringNotContainsString('null $value', $sig);
    }

    public function testNullableSingleTypeRendersAsNullableShorthand(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('literal', '$value', 'int|null'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: '?int $value,' (multi-line contains) → exact single-line truth.
        $this->assertSame('function extractedFunction(?int $value): mixed', $sig);
        $this->assertStringNotContainsString('|null', $sig);
    }

    public function testNullableClassStringRendersAsNullableString(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('name', '$model', 'class-string|null'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: '?string $model,' (multi-line contains) → exact single-line truth.
        $this->assertSame('function extractedFunction(?string $model): mixed', $sig);
        $this->assertStringNotContainsString('class-string', $sig);
    }

    public function testMultiTypeUnionWithNullRendersAsMixed(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('literal', '$value', 'int|string|null'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        // output-S37 re-pin: 'mixed $value,' (multi-line contains) → exact single-line truth.
        $this->assertSame('function extractedFunction(mixed $value): mixed', $sig);
        $this->assertStringNotContainsString('|null', $sig);
    }

    public function testSynthesizedSignaturePassesPhpLint(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = [
            $this->hole('name', '$model', 'class-string'),
            $this->hole('literal', '$value', 'null'),
            $this->hole('literal', '$threshold', 'int|null'),
            $this->hole('optional_block', '$includeFlag', 'bool'),
        ];

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        $php = "<?php\ndeclare(strict_types=1);\n\n" . $sig . "{}\n";

        $tmpFile = sys_get_temp_dir() . '/phpdup_sig_test_' . uniqid() . '.php';
        file_put_contents($tmpFile, $php);

        $output = shell_exec('php -l ' . escapeshellarg($tmpFile) . ' 2>&1');
        unlink($tmpFile);

        $this->assertStringContainsString('No syntax errors', $output, 'Synthesized signature must be valid PHP');
    }

    /**
     * output-S37 (php-dup-finder-output-058) contract: a rendered signature
     * is a SINGLE line — no embedded newlines, no indent, no trailing comma.
     * Multi-line "pretty" shapes belong to the display side (reporters wrap);
     * the stored value stays one field, one line.
     */
    public function testRenderedSignaturesAreSingleLine(): void
    {
        $shapes = [
            'multi-hole' => [
                $this->hole('literal', '$threshold', 'int'),
                $this->hole('literal', '$value', 'string'),
                $this->hole('optional_block', '$includeFlag', 'bool'),
            ],
            'promoted-free' => [
                $this->hole('literal', '$value', 'string'),
            ],
        ];

        foreach ($shapes as $label => $holes) {
            $cluster = new Cluster('TEST', [], 1.0, false);
            $cluster->holes = $holes;
            (new SignatureBuilder())->buildSignature($cluster);
            $sig = (string)$cluster->signature;

            $this->assertStringNotContainsString("\n", $sig, $label . ': signature must carry no line break');
            $this->assertStringNotContainsString('    ', $sig, $label . ': signature must carry no indent');
            $this->assertSame(
                0,
                preg_match('/,\s*\): mixed$/', $sig),
                $label . ': last parameter must not keep a trailing comma'
            );
            $this->assertMatchesRegularExpression('/^function [A-Za-z_][A-Za-z0-9_]*\(.*\): mixed$/', $sig);
        }
    }

    /**
     * output-S37 + output-S57 r1 doctrine: triviality survives the de-flatten.
     * A zero-hole cluster (and a CAP_SENTINEL-only cluster, whose sentinel is
     * skipped) renders the bare one-line signature — RefactorStage's
     * zero-hole routing depends on it staying exact.
     */
    public function testZeroHoleClusterRendersBareTrivialSignature(): void
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertSame('function extractedFunction(): mixed', $cluster->signature);
    }

    /**
     * output-S23 (php-dup-finder-output-021), provider arm: words that
     * are legal member labels but illegal function-declaration names —
     * including the full screen list plus `class`/`new`, which the
     * screen does NOT list (only the parser arm refuses them) and an
     * upper-case spelling (PHP reserves keywords case-insensitively).
     *
     * @return array<string, array{0: string}>
     */
    public static function reservedMemberNames(): array
    {
        return [
            'print'               => ['print'],
            'match'               => ['match'],
            'die'                 => ['die'],
            'array'               => ['array'],
            'echo'                => ['echo'],
            'list'                => ['list'],
            'eval'                => ['eval'],
            'exit'                => ['exit'],
            'include'             => ['include'],
            'require'             => ['require'],
            'unset'               => ['unset'],
            'isset'               => ['isset'],
            'empty'               => ['empty'],
            'function'            => ['function'],
            'fn'                  => ['fn'],
            'class (parser-only)' => ['class'],
            'new (parser-only)'   => ['new'],
            'PRINT (case-fold)'   => ['PRINT'],
        ];
    }

    /**
     * output-S23 (php-dup-finder-output-021): a member legally named
     * print/match/die/array must NEVER surface the bare reserved word —
     * the suggestion gains the deterministic `_dup` suffix (payload
     * readable, FunctionNameRegistry's suffix-not-poison voice) and
     * stays parseable by the registry's own name venue.
     *
     * @dataProvider reservedMemberNames
     */
    public function testReservedMemberNameIsNeverSuggestedBare(string $reserved): void
    {
        $cluster = new Cluster('TEST', [$this->memberNamed($reserved)], 1.0, false);

        (new SignatureBuilder())->buildSignature($cluster);

        $sig = (string)$cluster->signature;
        $this->assertSame('function ' . $reserved . '_dup(): mixed', $sig);
        $this->assertNotSame('function ' . $reserved . '(): mixed', $sig);
        $this->assertSame(
            $reserved . '_dup',
            FunctionNameRegistry::nameOf($sig),
            'a guarded suggestion must stay readable by the registry name venue'
        );
    }

    /**
     * output-S23: the mining path mints verbs from hole-free call graphs
     * and its regex happily passes `match` — the guard binds on this
     * exit too (name-less members, mined verb reserved).
     */
    public function testMinedReservedVerbIsGuardedToo(): void
    {
        $cluster = new Cluster('TEST', [$this->memberNamed(null)], 1.0, false);
        $cluster->generalizedAst = new Node\Stmt\Expression(
            new Node\Expr\MethodCall(new Node\Expr\Variable('m'), new Node\Identifier('match'))
        );

        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertSame('function match_dup(): mixed', $cluster->signature);
    }

    /**
     * output-S02 (php-dup-finder-output-002) division-of-labor pin: the
     * ballot exclusion lives at the single name-decision point
     * (FunctionNameRegistry::resolve), NOT in the propose-what-fits
     * synthesizer — the builder still mints a self-called mined verb, and
     * the registry pass below is what drops it. Both rows are the contract:
     * deleting either leg goes red.
     */
    public function testBuilderStillProposesASelfCalledMinedVerbAndTheRegistryDropsIt(): void
    {
        $cluster = new Cluster('TEST', [$this->memberNamed(null)], 1.0, false);
        $cluster->generalizedAst = new Node\Stmt\Expression(
            new Node\Expr\Assign(
                new Node\Expr\Variable('r'),
                new Node\Expr\FuncCall(new Node\Name('audit'), [new Node\Arg(new Node\Scalar\Int_(7))]),
            )
        );

        (new SignatureBuilder())->buildSignature($cluster);
        $this->assertSame('function audit(): mixed', $cluster->signature,
            'the builder proposes what the corpus evidence says; the exclusion is not its law');

        $this->assertSame(1, (new FunctionNameRegistry())->resolve([$cluster]));
        $this->assertSame('function extractedFunction(): mixed', $cluster->signature,
            'the registry ballot drops the self-called candidate');
    }

    /**
     * output-S23 byte-identity arm: nothing that was compilable changes.
     * A plain suggestion survives untouched, and a reserved BASE under
     * the By<Role> compound stays byte-identical too — `printByStrategy`
     * is not a keyword, the guard adds nothing where PHP is happy.
     */
    public function testNonReservedSuggestionsStayByteIdentical(): void
    {
        $plain = new Cluster('TEST', [$this->memberNamed('sendNotification')], 1.0, false);
        (new SignatureBuilder())->buildSignature($plain);
        $this->assertSame('function sendNotification(): mixed', $plain->signature);

        $compound = new Cluster('TEST', [$this->memberNamed('print')], 1.0, false);
        $compound->holes = [$this->hole('name', '$strategy', 'string')];
        (new SignatureBuilder())->buildSignature($compound);
        $this->assertSame('function printByStrategy(string $strategy): mixed', $compound->signature);
    }

    /**
     * output-S23 fail-closed floor: a candidate that is not an
     * identifier at all (stale cache / hand-built block; no AST name is
     * ever shaped like this) cannot be repaired by the suffix either and
     * lands on the same deterministic 'extractedFunction' floor the
     * nameless path uses — never a code-smuggling "suggestion".
     *
     * @return array<string, array{0: string}>
     */
    public static function unstructurableNames(): array
    {
        return [
            'embedded space' => ['foo bar'],
            'digit lead'     => ['9lives'],
            'code injection' => ['x(){echo 1;} function y'],
        ];
    }

    /** @dataProvider unstructurableNames */
    public function testBrokenCandidateFallsToTheDeterministicFloor(string $broken): void
    {
        $cluster = new Cluster('TEST', [$this->memberNamed($broken)], 1.0, false);

        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertSame('function extractedFunction(): mixed', $cluster->signature);
    }

    /**
     * output-S23 end-to-end truth (acceptance 3): every guarded
     * suggestion for every reserved provider name passes the REAL `php
     * -l` (rc=0) — one file each, because PHP function names are
     * case-insensitive and `print_dup` vs `PRINT_dup` would redeclare
     * (cross-cluster separation of such pairs stays the registry's
     * ballot). The negative controls prove the harness is live: the
     * bare forms the guard refuses are exactly what the interpreter
     * rejects.
     */
    public function testGuardedSignaturesPassPhpLint(): void
    {
        foreach (self::reservedMemberNames() as [$reserved]) {
            $cluster = new Cluster('TEST', [$this->memberNamed($reserved)], 1.0, false);
            (new SignatureBuilder())->buildSignature($cluster);

            $this->assertSame(
                0,
                $this->lint("<?php\n" . $cluster->signature . " {}\n"),
                "guarded signature for member {$reserved} must compile: {$cluster->signature}"
            );
        }

        // Negative controls: without the guard these would have been the
        // suggestions (print via the parser arm, die via the screen arm).
        $this->assertNotSame(0, $this->lint("<?php\nfunction print() {}\n"));
        $this->assertNotSame(0, $this->lint("<?php\nfunction die() {}\n"));
    }

    /**
     * Measured drift pin (output-S23): php-parser's grammar ACCEPTS
     * `die`/`exit` declarations that php -l refuses — the screen is
     * load-bearing for exactly this class — while it DOES refuse print/
     * match/array/class, so the two arms are complementary, not
     * duplicated. If a future php-parser tightens, this pin fails loud
     * and the screen list gets reconsidered, as designed.
     */
    public function testPhpParserAcceptsDieExitClassWhileScreenCarriesThem(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();

        $this->assertIsArray($parser->parse('<?php function die() {}'));
        $this->assertIsArray($parser->parse('<?php function exit() {}'));

        foreach (['print', 'match', 'array', 'class'] as $word) {
            try {
                $parser->parse("<?php function {$word}() {}");
                $this->fail("expected php-parser to refuse function {$word}()");
            } catch (Error $refused) {
                $this->assertInstanceOf(Error::class, $refused);
            }
        }
    }

    private function memberNamed(?string $name): Block
    {
        return new Block('m.php', new LineRange(1, 1), 'method', null, null, $name, new Node\Stmt\Nop());
    }

    private function lint(string $code): int
    {
        $file = sys_get_temp_dir() . '/phpdup_sig_lint_' . uniqid() . '.php';
        file_put_contents($file, $code);
        exec('php -l ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
        unlink($file);

        return $exitCode;
    }

    private function hole(string $kind, string $name, string $type): Hole
    {
        $h = new Hole('__P', $kind, ['x']);
        $h->suggestedName = $name;
        $h->inferredType  = $type;
        return $h;
    }
}
