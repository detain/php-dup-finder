<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\CodeParam;
use Phpdup\Refactor\Hole;
use Phpdup\Reporting\RefactorTestReporter;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * The '$'-boundary and type-vocabulary projector (r2 N-1). These cases are
 * the exact shapes the real-corpus census produced: sigil-carrying names,
 * class-string types, $this, sanitizer collisions, array/generic spellings.
 */
final class CodeParamTest extends TestCase
{
    public function testSigilPassthroughIsIdentityForProductionNames(): void
    {
        $this->assertSame('$threshold', CodeParam::varName('$threshold', '__P0'));
        $this->assertSame('threshold', CodeParam::bareName('$threshold', '__P0'));
    }

    public function testMissingSigilIsAddedOnce(): void
    {
        $this->assertSame('$userId', CodeParam::varName('userId', '__P0'));
    }

    public function testEmptySuggestedFallsBackToPlaceholder(): void
    {
        $this->assertSame('$__P7', CodeParam::varName('', '__P7'));
    }

    public function testThisIsTheOnlyForbiddenBindingAndGoesToPlaceholder(): void
    {
        $this->assertSame('$__P9', CodeParam::varName('$this', '__P9'));
        // placeholder also 'this' → generic terminal, still legal:
        $this->assertSame('$param', CodeParam::varName('$this', 'this'));
    }

    public function testPlainClassVariableNameStaysUntouched(): void
    {
        // Measured truth: the corpus 'unexpected token class' deaths came
        // from the TYPE class-string, not from a variable named $class.
        $this->assertSame('$class', CodeParam::varName('$class', '__P0'));
    }

    public function testIllegalCharactersSanitizeAndLeadingDigitGetsPrefix(): void
    {
        $this->assertSame('$foo_bar', CodeParam::varName('$foo.bar', '__P0'));
        $this->assertSame('$_2nd', CodeParam::varName('$2nd', '__P0'));
    }

    public function testUniqueWithinListIsDeterministic(): void
    {
        $used = [];
        $this->assertSame('$x', CodeParam::uniqueWithin('$x', $used));
        $this->assertSame('$x_2', CodeParam::uniqueWithin('$x', $used));
        $this->assertSame('$x_3', CodeParam::uniqueWithin('$x', $used));
        $this->assertSame('$y', CodeParam::uniqueWithin('$y', $used));
    }

    public function testTypeTextMapsEveryVocabularyParameterSynthesizerEmits(): void
    {
        $this->assertSame('', CodeParam::typeText(''));
        $this->assertSame('string', CodeParam::typeText('class-string'));
        $this->assertSame('mixed', CodeParam::typeText('null'));
        $this->assertSame('?int', CodeParam::typeText('int|null'));
        $this->assertSame('?string', CodeParam::typeText('string|null'));
        $this->assertSame('mixed', CodeParam::typeText('string|int|null'));
        $this->assertSame('callable|string', CodeParam::typeText('callable|string'));
        $this->assertSame('int', CodeParam::typeText('int'));
        $this->assertSame('bool', CodeParam::typeText('bool'));
    }

    public function testTypeTextHardensShapesBeyondTheKnownVocabulary(): void
    {
        $this->assertSame('array', CodeParam::typeText('int[]'));
        $this->assertSame('array', CodeParam::typeText('array<int, string>'));
        $this->assertSame('array', CodeParam::typeText('non-empty-array'));
        $this->assertSame('string', CodeParam::typeText('numeric-string'));
        $this->assertSame('bool', CodeParam::typeText('true'));
        $this->assertSame('string', CodeParam::typeText('class-string|string'), 'dedupe: duplicate union members do not parse');
        $this->assertSame('mixed', CodeParam::typeText('void'));
        $this->assertSame('mixed', CodeParam::typeText('?!@#$'));
        $this->assertSame('Acme\\Thing', CodeParam::typeText('Acme\\Thing'));
    }

    /**
     * output-S24 (php-dup-finder-output-022): the generic-bracket arm projects
     * the BASE and never narrows a legal binding — iterable<T> drops its
     * template argument exactly like the array family does, but stays
     * iterable (a Traversable caller compiles against it; array would reject
     * it). The array/list/non-empty-array arms are unchanged.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function genericBracketArms(): array
    {
        return [
            'iterable-bare'      => ['iterable', 'iterable'],
            'iterable-generic'   => ['iterable<T>', 'iterable'],
            'iterable-kv'        => ['iterable<int, string>', 'iterable'],
            'array-generic'      => ['array<int, string>', 'array'],
            'list-generic'       => ['list<int>', 'array'],
            'non-empty-array'    => ['non-empty-array', 'array'],
            'non-empty-generic'  => ['non-empty-array<int, string>', 'array'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('genericBracketArms')]
    public function testGenericBracketArmsProjectTheirBaseCodeType(string $in, string $expected): void
    {
        $this->assertSame($expected, CodeParam::typeText($in));
    }

    public function testProjectedIterableFormalBindsATraversableAtRuntime(): void
    {
        $type = CodeParam::typeText('iterable<T>');
        $var = CodeParam::varName('$items', '__P0');
        $code = "<?php\nfunction output_s24_pin({$type} {$var}): int\n"
            . "{\n    return is_array({$var}) ? count({$var}) : iterator_count({$var});\n}\n"
            . "echo output_s24_pin(new ArrayIterator([1, 2, 3])), ',', output_s24_pin([4, 5]);\n";

        $tmp = sys_get_temp_dir() . '/phpdup-s24-' . uniqid('', true) . '.php';
        try {
            file_put_contents($tmp, $code);
            $lint = (string) shell_exec('php -l ' . escapeshellarg($tmp) . ' 2>&1');
            $this->assertStringContainsString('No syntax errors', $lint, 'the projected formal must compile');
            $ran = (string) shell_exec('php ' . escapeshellarg($tmp) . ' 2>&1');
            $this->assertStringStartsWith('3,2', $ran,
                'an iterable formal must accept a Traversable — the pre-fix `array` projection was fatal here');
        } finally {
            @unlink($tmp);
        }
    }

    public function testGeneratedSkeletonCarriesIterableFormalAndPassesLint(): void
    {
        $cluster = new Cluster('ITERABLE_FORMAL_TEST', [$this->blk('test1.php'), $this->blk('test2.php')], 0.85, false);
        $hole = new Hole('__P0', 'identifier', ['$items', '$items']);
        $hole->inferredType = 'iterable<int, string>';
        $hole->suggestedName = '$items';
        $cluster->holes = [$hole];

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);
        $this->assertStringContainsString('iterable $items', $skeleton, 'sink must render the projected iterable, not array');
        $this->assertStringNotContainsString('array $items', $skeleton);

        $tmp = sys_get_temp_dir() . '/phpdup-s24-skel-' . uniqid('', true) . '.php';
        try {
            file_put_contents($tmp, $skeleton);
            $lint = (string) shell_exec('php -l ' . escapeshellarg($tmp) . ' 2>&1');
            $this->assertStringContainsString('No syntax errors', $lint, 'generated skeleton must compile');
        } finally {
            @unlink($tmp);
        }
    }

    private function blk(string $file): Block
    {
        $stmts = (new AstParser())->parseCode('<?php $x;');
        return new Block(
            file: $file,
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: null,
            ast: $stmts[0],
        );
    }

    public function testEveryTypeTextOutputParsesInTheParameterPosition(): void
    {
        $inputs = ['class-string', 'null', 'int|null', 'string|int|null', 'callable|string',
                   'int[]', 'array<int, string>', 'non-empty-array', 'numeric-string', 'true',
                   'class-string|string', 'void', '?!@#$', 'Acme\\Thing', 'iterable<T>', '',
                   // O-11 (output-011): the class-context trio and its spellings
                   // ride the belt too — whatever the provider vocabulary.
                   'static', 'self', 'parent', '?self', 'self|null', 'static|int',
                   'Acme\\self', 'self[]', 'VOID', '?void'];
        $tmp = sys_get_temp_dir() . '/phpdup-cp-parse-' . uniqid() . '.php';
        $failures = [];
        try {
            foreach ($inputs as $in) {
                $type = CodeParam::typeText($in) ?: 'mixed';
                $code = "<?php\nfunction census_pin({$type} \$v) { return \$v; }\n";
                file_put_contents($tmp, $code);
                $out = shell_exec('php -l ' . escapeshellarg($tmp) . ' 2>&1');
                if (!str_contains((string)$out, 'No syntax errors')) {
                    $failures[] = "{$in} -> {$type}";
                }
            }
        } finally {
            @unlink($tmp);
        }
        $this->assertSame([], $failures, 'projected types must parse in code position');
    }

    // ── O-11 (output-011): class-context words must never reach a code formal ──

    public function testClassContextKeywordsWidenTheWholeTypeToMixed(): void
    {
        // Host truth (reproduced as a negative control below): php -l rejects
        // each of static/self/parent in a parameter position ("Cannot use the
        // static modifier on a parameter" / "Cannot use \"self\" when no class
        // scope is active"), both words are reserved class names in EVERY
        // namespace, and dropping one member from a union would render the
        // NARROWER rest — an unsound narrowing (self|int → int rejects a
        // caller that passes self today). So any type carrying one answers
        // `mixed` whole-union.
        $this->assertSame('mixed', CodeParam::typeText('static'));
        $this->assertSame('mixed', CodeParam::typeText('self'));
        $this->assertSame('mixed', CodeParam::typeText('parent'));
        $this->assertSame('mixed', CodeParam::typeText('?self'), 'the nullable marker does not launder the keyword');
        $this->assertSame('mixed', CodeParam::typeText('SELF'), 'keyword identity is case-insensitive like the parser');
        $this->assertSame('mixed', CodeParam::typeText('Static'));
        $this->assertSame('mixed', CodeParam::typeText('self|null'));
        $this->assertSame('mixed', CodeParam::typeText('static|int'));
        $this->assertSame('mixed', CodeParam::typeText('string|parent'));
        $this->assertSame('mixed', CodeParam::typeText('Acme\\self'), 'a reserved class-context tail is refused by its final segment');
        $this->assertSame('array', CodeParam::typeText('self[]'), 'the array-spelling leg keeps its sound base projection');
    }

    public function testWordsBearingAContextKeywordOnlyAsPrefixStayUntouched(): void
    {
        // The leaf match must be exact, not a substring screen: 'selfish' and
        // 'Acme\StaticFactory' are ordinary (non-reserved) class names and
        // must pass the projector untouched.
        $this->assertSame('selfish', CodeParam::typeText('selfish'));
        $this->assertSame('Acme\\StaticFactory', CodeParam::typeText('Acme\\StaticFactory'));
    }

    public function testRawClassContextKeywordsDoNotParseAsParameterTypes(): void
    {
        // The negative control for the refusal set: every spelling the O-11
        // gate refuses is a legal PROVIDER vocabulary term but a FATAL
        // parameter type on this host — exactly what typeText must never
        // emit (the pre-O-11 skeleton could and did).
        $tmp = sys_get_temp_dir() . '/phpdup-cp-refuse-' . uniqid('', true) . '.php';
        try {
            foreach (['static', 'self', 'parent', '?self', 'self|null', 'static|int'] as $word) {
                $code = "<?php\nfunction refuse_pin({$word} \$v) { return \$v; }\n";
                file_put_contents($tmp, $code);
                $out = (string) shell_exec('php -l ' . escapeshellarg($tmp) . ' 2>&1');
                $this->assertStringNotContainsString('No syntax errors', $out,
                    "`{$word}` must stay a rejected parameter type on this host");
            }
        } finally {
            @unlink($tmp);
        }
    }
}
