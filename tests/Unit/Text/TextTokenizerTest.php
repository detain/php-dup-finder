<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PHPUnit\Framework\TestCase;
use Phpdup\Text\LangProfile;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextToken;

/**
 * Item 7.1: the loose lexer contract — one flat scanner, blanks the tier
 * alphabet (ident 'I', number 'N', string 'S'), keeps keywords and
 * punctuation, drops comments per profile, and never throws.
 */
final class TextTokenizerTest extends TestCase
{
    private static function kindsOf(LangProfile $p, string $src): string
    {
        $out = [];
        foreach (\Phpdup\Text\TextTokenizer::tokenize($src, $p) as $t) {
            $out[] = $t->kind === TextToken::KIND_PUNCT ? $t->text : substr($t->kind, 0, 2);
        }
        return implode(' ', $out);
    }

    public function testJsShapeSkeletonIsKeptAndNamesBlanked(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        $one = self::kindsOf($js, 'function buyLicense(item) { return item.cost; }');
        $two = self::kindsOf($js, 'function rentWidget(part) { return part.price; }');
        $this->assertSame($one, $two, 'renames are invisible to the stream (the doc\'s buy_license ≡ buy_license2 claim)');

        $tokens = \Phpdup\Text\TextTokenizer::tokenize('function add(a, b) { return a + b; }', $js);
        $blanked = array_map(static fn (TextToken $t): string => $t->blanked, $tokens);
        $this->assertSame('function', $blanked[0], 'keywords keep their spelling');
        $this->assertContains('I', $blanked);
        $this->assertContains('+', $blanked);
    }

    public function testNumbersAndStringsCollapse(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $tokens = \Phpdup\Text\TextTokenizer::tokenize("x = 42; y = 1.25; z = .5; s = 'hi'; q = \"yo\";", $js);
        $blanked = array_map(static fn (TextToken $t): string => $t->blanked, $tokens);

        $this->assertSame(3, substr_count(implode(' ', $blanked), 'N'), '42, 1.25 and .5 all blank to N');
        $this->assertSame(2, substr_count(implode(' ', $blanked), 'S'), 'both quote families blank to S');
    }

    public function testBacktickIsAStringForJsAndShellButNotPlainProfiles(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $tpl = LangProfiles::profileFor('a.tpl');
        $this->assertNotNull($js);
        $this->assertNotNull($tpl);

        $tokens = \Phpdup\Text\TextTokenizer::tokenize('t = `multi\nline ok`;', $js);
        $strings = array_values(array_filter($tokens, static fn (TextToken $t): bool => $t->kind === TextToken::KIND_STRING));
        $this->assertCount(1, $strings);
        $this->assertSame('S', $strings[0]->blanked);

        // .tpl profile has backtick: false — the char is punctuation there.
        $tplTokens = \Phpdup\Text\TextTokenizer::tokenize('`x`', $tpl);
        $this->assertNotContains(TextToken::KIND_STRING, array_map(static fn (TextToken $t): string => $t->kind, $tplTokens));
    }

    public function testCommentFamiliesPerProfile(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $yaml = LangProfiles::profileFor('a.yml');
        $css = LangProfiles::profileFor('a.css');
        $this->assertNotNull($js);
        $this->assertNotNull($yaml);
        $this->assertNotNull($css);

        $this->assertSame('id id', self::kindsOf($js, "// gone\nid id"), 'js line comment dropped');
        $this->assertSame('id id', self::kindsOf($js, '/* gone */ id id'), 'js block comment dropped');
        $this->assertSame('# id id', self::kindsOf($js, '# id id'), '# is NOT a comment in js');

        $this->assertSame('id id', self::kindsOf($yaml, "# gone\nid id"), 'yaml # comment dropped');
        $this->assertSame('/ / id id id', self::kindsOf($css, '// gone id id'), 'css has no // door — two punct tokens instead');
        $this->assertSame('id id', self::kindsOf($css, '/* gone */ id id'), 'css block comment dropped');
    }

    public function testUnterminatedStringEndsAtLineAndTruncatedCommentEndsAtEof(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $tokens = \Phpdup\Text\TextTokenizer::tokenize("s = 'oops\nn = 1;", $js);
        $kinds = array_map(static fn (TextToken $t): string => $t->kind, $tokens);
        $this->assertContains(TextToken::KIND_STRING, $kinds);
        $this->assertContains(TextToken::KIND_NUMBER, $kinds, 'the next line still lexes (line bumped correctly)');

        $truncated = \Phpdup\Text\TextTokenizer::tokenize('a /* never closes', $js);
        $this->assertSame(['I'], array_map(static fn (TextToken $t): string => $t->blanked, $truncated));
    }

    public function testEmptyAndWhitespaceInputLexToNothing(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertSame([], \Phpdup\Text\TextTokenizer::tokenize('', $js));
        $this->assertSame([], \Phpdup\Text\TextTokenizer::tokenize(" \t\n", $js));
    }

    public function testLineTrackingAcrossNewlines(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $tokens = \Phpdup\Text\TextTokenizer::tokenize("a\n\nb\n  c", $js);
        $this->assertSame([1, 3, 4], array_map(static fn (TextToken $t): int => $t->line, $tokens));
    }

    public function testKeywordCaseFoldingKeepsTwinCaseVariantsIdentical(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $a = array_map(static fn (TextToken $t): string => $t->blanked, \Phpdup\Text\TextTokenizer::tokenize('RETURN x;', $js));
        $b = array_map(static fn (TextToken $t): string => $t->blanked, \Phpdup\Text\TextTokenizer::tokenize('return x;', $js));
        $this->assertSame($a, $b);
    }

    public function testTwigKeywordsSurviveTemplateBlanking(): void
    {
        $tpl = LangProfiles::profileFor('a.tpl');
        $this->assertNotNull($tpl);
        $blanked = array_map(
            static fn (TextToken $t): string => $t->blanked,
            \Phpdup\Text\TextTokenizer::tokenize('{% if a.b == "x" %}{% endif %}', $tpl),
        );
        $this->assertContains('if', $blanked);
        $this->assertContains('endif', $blanked);
    }

    public function testShellHashNeedsAWordBoundary(): void
    {
        $sh = LangProfiles::profileFor('a.sh');
        $this->assertNotNull($sh);

        // roster-057 repro: a mid-word '#' is data, not a comment — 'b'
        // and the rest of the line survive (pre-fix the '#' opened a
        // comment and silently clipped 'b' off this line).
        $this->assertSame('id id # id id id', self::kindsOf($sh, "echo a#b\nf2 c"), '`echo a#b` keeps b and the line tail');

        // Bread-and-butter shell forms pinned BOTH ways (acceptance-1).
        // Spelled as double-quoted PHP with escaped dollars: real
        // interpolation sites — the lexer demonstrably receives the
        // literal '${...}'/'$#' bytes (an unescaped '${x#pat}' in a
        // double-quoted string is deprecated PHP interpolation, 8.2+).
        $this->assertSame('id id { id # id }', self::kindsOf($sh, "echo \${x#pat}"), '${x#pat} stays live code — the # is mid-word');
        $this->assertSame('id id #', self::kindsOf($sh, "echo \$#"), '$# survives — preceding byte is $, not whitespace');
        $this->assertSame('id id { id } id', self::kindsOf($sh, "echo \${var} ok"), 'plain ${var} survives intact');

        // Boundary comments still drop (the rule is boundary, not line-start):
        $this->assertSame('id id id', self::kindsOf($sh, "# gone\necho hi ok"), 'line-start # comment still drops');
        $this->assertSame('id id', self::kindsOf($sh, 'echo hi # tail gone'), 'whitespace-opened mid-line comment still drops');
    }

    public function testYamlHashKeepsSpecGrammar(): void
    {
        $yaml = LangProfiles::profileFor('a.yml');
        $this->assertNotNull($yaml);

        // YAML's spec rule IS the whitespace-separation rule, so the fix
        // keeps yaml behaviour honest both directions: mid-word '#' is
        // scalar data...
        $this->assertSame('id : id # id', self::kindsOf($yaml, 'id: value#notcomment'), 'mid-word # stays data (spec)');
        // ...and whitespace-separated comments still drop (line-start form
        // already pinned in testCommentFamiliesPerProfile).
        $this->assertSame('id : id', self::kindsOf($yaml, 'id: v # comment'), 'tail comment still drops');
    }

    public function testOtherCommentDoorsUnmoved(): void
    {
        // The boundary guard rides the '#' arm ONLY — every other comment
        // door lexes exactly as before the fix.
        $css = LangProfiles::profileFor('a.css');
        $js  = LangProfiles::profileFor('a.js');
        $twig = LangProfiles::profileFor('a.twig');
        $this->assertNotNull($css);
        $this->assertNotNull($js);
        $this->assertNotNull($twig);

        // CSS carries no line door at all: hex colours sit in the stream.
        $this->assertSame('. id { id : # id }', self::kindsOf($css, '.a { color: #fff }'), 'css # is punctuation, no door to guard');
        $this->assertSame('id id', self::kindsOf($css, '/* gone */ id id'), 'css block /* pair unmoved');

        // '/'-family openers fire unguarded, even mid-line after code.
        $this->assertSame('id id', self::kindsOf($js, "x // gone\ny"), 'js mid-line // still drops its tail');

        // Twig's {# ... #} rides the block-comment arm untouched.
        $this->assertSame('id id', self::kindsOf($twig, '{# gone #}id id'), 'twig block pair unmoved');
    }

    public function testProfileTableCoversTheDocFamilies(): void
    {
        foreach (['x.js', 'x.mjs', 'x.jsx', 'x.ts', 'x.tpl', 'x.twig', 'x.yml', 'x.yaml', 'x.sh', 'x.css', 'x.html', 'x.json'] as $path) {
            $this->assertNotNull(LangProfiles::profileFor($path), $path . ' must have a profile');
        }
        $this->assertNull(LangProfiles::profileFor('x.php'));
        $this->assertNull(LangProfiles::profileFor('x.txt'));
        $this->assertNull(LangProfiles::profileFor('noext'));
        $this->assertContains('js', LangProfiles::extensions());
    }

    // roster-058: the JS-family regex lex + prose-apostrophe string gate ----

    public function testRegexOpensOnlyWhereDivisionCannot(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        // The admission contexts (previous-token table): BOL, after a
        // value-demanding keyword, after an operator/opener.
        $this->assertSame('re . id ( id )', self::kindsOf($js, '/re/.test(s)'), 'BOL admits a regex');
        $this->assertSame('ke re . id ( id )', self::kindsOf($js, 'return /re/.test(s)'), 'return admits a regex');
        $this->assertSame('id = re . id ( id )', self::kindsOf($js, 'x = /re/.test(s)'), 'assignment admits a regex');
        $this->assertSame('ke ( re . id ( id ) ) { }', self::kindsOf($js, 'if (/re/.test(s)) {}'), 'open paren admits a regex');
        $this->assertSame('id & & re | | re', self::kindsOf($js, 'a && /re/ || /re/'), 'logical operators admit a regex');
        $this->assertSame('{ re : nu }', self::kindsOf($js, '{ /a/: 1 }'), 'object-literal key position admits a regex');

        // ts carries the same law (flag rides every JS-family profile).
        $ts = LangProfiles::profileFor('a.ts');
        $this->assertNotNull($ts);
        $this->assertSame('ke re . id ( id )', self::kindsOf($ts, 'return /re/.test(s)'), 'ts admits regexes too');
    }

    public function testDivisionWinsEveryAmbiguousContext(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        // The ambiguity rule in its purest form: one side divides after a
        // value, the other opens after '=' — same file, different verdicts.
        $this->assertSame(
            'id = id / id ; id = re . id ( id )',
            self::kindsOf($js, 'x = a / b; y = /re/.test(z)'),
            'the division leg lexes as operator, the regex leg as literal',
        );

        // Negative cases: a '/' after a completed value NEVER opens a regex.
        $this->assertSame('id / id / id', self::kindsOf($js, 'a/b/c'), 'quotient chain stays division');
        $this->assertSame('nu / nu', self::kindsOf($js, '1/2'), 'number slash number is division');
        $this->assertSame('id . id ( id * nu ) / nu', self::kindsOf($js, 'Math.round(x * 10) / 10'), 'method-call/quotient chain never opens');
        $this->assertSame('id + + / nu', self::kindsOf($js, 'i++ / 2'), 'post-increment then divide, not a regex door');
        $this->assertSame('id . id / nu', self::kindsOf($js, 's.length / 2'), 'property value then divide');
        $this->assertSame('id = st / nu', self::kindsOf($js, 'x = "a" / 2'), 'a string is an operand too');
        $this->assertSame('id [ nu ] / nu', self::kindsOf($js, 'arr[0] / 2'), 'a closer is an operand end');
    }

    public function testQuoteInsideRegexDoesNotFlipStringMode(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        $tokens = \Phpdup\Text\TextTokenizer::tokenize('if (/"a"/.test(s)) {}', $js);
        $kinds = array_map(static fn (TextToken $t): string => $t->kind, $tokens);
        $this->assertNotContains(TextToken::KIND_STRING, $kinds, 'the quote inside the literal is regex data, not a string opener');
        $this->assertContains(TextToken::KIND_REGEX, $kinds);

        $regex = array_values(array_filter($tokens, static fn (TextToken $t): bool => $t->kind === TextToken::KIND_REGEX));
        $this->assertCount(1, $regex);
        $this->assertSame('/"a"/', $regex[0]->text, 'flags attach to the literal');
        $this->assertSame('S', $regex[0]->blanked, 'a regex is a literal — it rides S');

        // A class holding both quote families (the validation-bundle shape)
        // lexes as ONE token with no string flip.
        $both = \Phpdup\Text\TextTokenizer::tokenize("v = /^[a-z]+(['\"][^'\"]*['\"])?$/.test(s)", $js);
        $this->assertNotContains(TextToken::KIND_STRING, array_map(static fn (TextToken $t): string => $t->kind, $both), 'quotes inside [...] are class members');
    }

    public function testCharacterClassTerminatesExactly(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        $tokens = \Phpdup\Text\TextTokenizer::tokenize('x = /[/]/.test(s)', $js);
        $regex = array_values(array_filter($tokens, static fn (TextToken $t): bool => $t->kind === TextToken::KIND_REGEX));
        $this->assertCount(1, $regex, 'the slash inside [ ] does not close the literal');
        $this->assertSame('/[/]/', $regex[0]->text, 'class-aware termination is exact');

        // An escaped slash inside the body must NOT close it either.
        $escaped = \Phpdup\Text\TextTokenizer::tokenize('x = /a\\/b/.test(s)', $js);
        $escapedRegex = array_values(array_filter($escaped, static fn (TextToken $t): bool => $t->kind === TextToken::KIND_REGEX));
        $this->assertCount(1, $escapedRegex);
        $this->assertSame('/a\\/b/', $escapedRegex[0]->text);
    }

    public function testProseApostropheKeepsTheLineTail(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        // The finding's repro: ' used to open an unterminated string that
        // erased the rest of the line. Post-fix the apostrophe is data and
        // every word survives in the stream.
        $this->assertSame("id : id ' id id", self::kindsOf($js, "title: it's fine"), 'the tail is not erased');
        // Idents blank to 'I' — tail survival is observed as token COUNT:
        // pre-fix this whole line was one string token (or a handful of
        // erased ones), post-fix every word still lexes, and the next line
        // is untouched.
        $this->assertCount(6, \Phpdup\Text\TextTokenizer::tokenize("title: it's fine", $js), 'every word survives the apostrophe (pre-fix: 4 tokens, the tail erased)');
        $tail = \Phpdup\Text\TextTokenizer::tokenize("title: it's fine\nsecond = 1;", $js);
        $this->assertContains('=', array_map(static fn (TextToken $t): string => $t->blanked, $tail));
        $this->assertContains('N', array_map(static fn (TextToken $t): string => $t->blanked, $tail), 'the next line lexes as normal');

        // The gate is position, not the character: a real string at an
        // operand start still opens (the quote-pair scan is untouched).
        $this->assertContains('st', explode(' ', self::kindsOf($js, "s = 'hi';")), 'value position still opens a string');
        $this->assertContains('st', explode(' ', self::kindsOf($js, "case 'x': break;")), 'case leg still opens a string');
        $this->assertContains('st', explode(' ', self::kindsOf($js, "arr[0]['key']")), 'indexed key still opens a string');
        $this->assertSame('ke ke \' id', self::kindsOf($js, "return this's"), 'after a value keyword the quote is prose');
    }

    public function testUnterminatedRegexAttemptStaysPunctuation(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        // A slash admitted by the table that never closes is NOT a regex:
        // it lexes as division-shaped punctuation and the tail survives —
        // the lexer never erases a line for a failed guess.
        $this->assertSame(
            'id = / id id = nu ;',
            self::kindsOf($js, "z = /oops\nn = 1;"),
            'no closer, no literal, no erasure',
        );
    }

    public function testRegexLiteralsBlankAsReValuedLiterals(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        // The tier doctrine applied to regexes: two twins whose literals
        // differ in body and flags still match, because the whole literal
        // is one S — and the surrounding skeleton is what survives.
        $this->assertSame(
            self::kindsOf($js, 's = /^[a-z]+$/.test(x)'),
            self::kindsOf($js, 's = /^[A-Z0-9 \\\\._-]{2,10}$/gi.test(y)'),
            'regex bodies are invisible to the stream',
        );
    }
}
