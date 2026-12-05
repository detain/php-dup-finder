<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Text\LangProfile;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextBlockFactory;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRunHarvester;
use Phpdup\Text\TextTokenizer;
use Phpdup\Text\TextToken;

/**
 * roster-S60 (fixes roster-067): the constant-factor doors — per-profile
 * first-character comment guard, identifier opener pre-check, strcspn
 * string bodies, and the projection-at-door file stream — are LEX-NEUTRAL.
 *
 * Every expected stream was captured from the PRE-S60 tokenizer (the tip
 * with S57/S58/S59 landed), re-captured after the S60 edits and byte-
 * compared (diff: empty), then pasted here as the full six-field mint per
 * token (kind|bin2hex(text)|bin2hex(blanked)|line|start|end) across the
 * shipped profile families, an empty-profile control, and the roster-063
 * fold-mint edge bytes. One moved byte reddens a row — the guards, the
 * stops charlist and the projections are mutation-pinned through these
 * fixtures (probe census in reviews/exec/roster-S60.impl.md).
 */
final class TextTokenizerStreamsTest extends TestCase
{
    /** Render the full six-field mint of every token, one hex row each. */
    private static function render(LangProfile $profile, string $src): string
    {
        $rows = [];
        foreach (TextTokenizer::tokenize($src, $profile) as $t) {
            $rows[] = sprintf(
                '%s|%s|%s|%d|%d|%d',
                $t->kind,
                bin2hex($t->text),
                bin2hex($t->blanked),
                $t->line,
                $t->start,
                $t->end,
            );
        }
        return implode("\n", $rows);
    }

    public function testStreamArmsJs(): void
    {
        $profile = LangProfiles::profileFor('a.js');
        $this->assertNotNull($profile, 'the js profile ships');
        $src = "function \$x1(foo, _y) { return 42 + .5 + 1_8a + 'a\\'b' + \"c\\\\d\"; } /* drop */ // drop\n\$tail = `p\nq`; /re/.test(s); i++ / 2; z = /oops\nn = 1;\ntitle: it's fine\nEOFBACK = \"x\\";

        $this->assertSame(<<<'ROWS'
keyword|66756e6374696f6e|66756e6374696f6e|1|0|8
ident|247831|49|1|9|12
punct|28|28|1|12|13
ident|666f6f|49|1|13|16
punct|2c|2c|1|16|17
ident|5f79|49|1|18|20
punct|29|29|1|20|21
punct|7b|7b|1|22|23
keyword|72657475726e|72657475726e|1|24|30
number|3432|4e|1|31|33
punct|2b|2b|1|34|35
number|2e35|4e|1|36|38
punct|2b|2b|1|39|40
number|315f3861|4e|1|41|45
punct|2b|2b|1|46|47
string|27615c276227|53|1|48|54
punct|2b|2b|1|55|56
string|22635c5c6422|53|1|57|63
punct|3b|3b|1|63|64
punct|7d|7d|1|65|66
ident|247461696c|49|2|86|91
punct|3d|3d|2|92|93
string|60700a7160|53|2|94|99
punct|3b|3b|3|99|100
regex|2f72652f|53|3|101|105
punct|2e|2e|3|105|106
ident|74657374|49|3|106|110
punct|28|28|3|110|111
ident|73|49|3|111|112
punct|29|29|3|112|113
punct|3b|3b|3|113|114
ident|69|49|3|115|116
punct|2b|2b|3|116|117
punct|2b|2b|3|117|118
punct|2f|2f|3|119|120
number|32|4e|3|121|122
punct|3b|3b|3|122|123
ident|7a|49|3|124|125
punct|3d|3d|3|126|127
punct|2f|2f|3|128|129
ident|6f6f7073|49|3|129|133
ident|6e|49|4|134|135
punct|3d|3d|4|136|137
number|31|4e|4|138|139
punct|3b|3b|4|139|140
ident|7469746c65|49|5|141|146
punct|3a|3a|5|146|147
ident|6974|49|5|148|150
punct|27|27|5|150|151
ident|73|49|5|151|152
ident|66696e65|49|5|153|157
ident|454f464241434b|49|6|158|165
punct|3d|3d|6|166|167
string|22785c|53|6|168|171
ROWS
,            self::render($profile, $src),
            'arms-js: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamShellHash(): void
    {
        $profile = LangProfiles::profileFor('a.sh');
        $this->assertNotNull($profile, 'the sh profile ships');
        $src = "echo a#b\nf2 c # tail gone\necho \${x#pat} \$#";

        $this->assertSame(<<<'ROWS'
ident|6563686f|49|1|0|4
ident|61|49|1|5|6
punct|23|23|1|6|7
ident|62|49|1|7|8
ident|6632|49|2|9|11
ident|63|49|2|12|13
ident|6563686f|49|3|26|30
ident|24|49|3|31|32
punct|7b|7b|3|32|33
ident|78|49|3|33|34
punct|23|23|3|34|35
ident|706174|49|3|35|38
punct|7d|7d|3|38|39
ident|24|49|3|40|41
punct|23|23|3|41|42
ROWS
,            self::render($profile, $src),
            'shell-hash: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamCssDoor(): void
    {
        $profile = LangProfiles::profileFor('a.css');
        $this->assertNotNull($profile, 'the css profile ships');
        $src = ".a { color: #fff } // not-comment\n/* gone */ b { }";

        $this->assertSame(<<<'ROWS'
punct|2e|2e|1|0|1
ident|61|49|1|1|2
punct|7b|7b|1|3|4
ident|636f6c6f72|49|1|5|10
punct|3a|3a|1|10|11
punct|23|23|1|12|13
ident|666666|49|1|13|16
punct|7d|7d|1|17|18
punct|2f|2f|1|19|20
punct|2f|2f|1|20|21
ident|6e6f74|49|1|22|25
punct|2d|2d|1|25|26
ident|636f6d6d656e74|49|1|26|33
ident|62|49|2|45|46
punct|7b|7b|2|47|48
punct|7d|7d|2|49|50
ROWS
,            self::render($profile, $src),
            'css-door: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamYamlHash(): void
    {
        $profile = LangProfiles::profileFor('a.yaml');
        $this->assertNotNull($profile, 'the yaml profile ships');
        $src = "id: value#notcomment\n# line comment\nid: v # tail\nc: 'a\n b'";

        $this->assertSame(<<<'ROWS'
ident|6964|49|1|0|2
punct|3a|3a|1|2|3
ident|76616c7565|49|1|4|9
punct|23|23|1|9|10
ident|6e6f74636f6d6d656e74|49|1|10|20
ident|6964|49|3|36|38
punct|3a|3a|3|38|39
ident|76|49|3|40|41
ident|63|49|4|49|50
punct|3a|3a|4|50|51
string|2761|53|4|52|54
ident|62|49|5|56|57
string|27|53|5|57|58
ROWS
,            self::render($profile, $src),
            'yaml-hash: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamTwigPair(): void
    {
        $profile = LangProfiles::profileFor('a.twig');
        $this->assertNotNull($profile, 'the twig profile ships');
        $src = "{# gone #}id {{ x }} {% if a %}y{% endif %}";

        $this->assertSame(<<<'ROWS'
ident|6964|49|1|10|12
punct|7b|7b|1|13|14
punct|7b|7b|1|14|15
ident|78|49|1|16|17
punct|7d|7d|1|18|19
punct|7d|7d|1|19|20
punct|7b|7b|1|21|22
punct|25|25|1|22|23
keyword|6966|6966|1|24|26
ident|61|49|1|27|28
punct|25|25|1|29|30
punct|7d|7d|1|30|31
ident|79|49|1|31|32
punct|7b|7b|1|32|33
punct|25|25|1|33|34
keyword|656e646966|656e646966|1|35|40
punct|25|25|1|41|42
punct|7d|7d|1|42|43
ROWS
,            self::render($profile, $src),
            'twig-pair: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamHtmlPair(): void
    {
        $profile = LangProfiles::profileFor('a.html');
        $this->assertNotNull($profile, 'the html profile ships');
        $src = "<!-- gone --><a href='x'>t</a>";

        $this->assertSame(<<<'ROWS'
punct|3c|3c|1|13|14
ident|61|49|1|14|15
ident|68726566|49|1|16|20
punct|3d|3d|1|20|21
string|277827|53|1|21|24
punct|3e|3e|1|24|25
ident|74|49|1|25|26
punct|3c|3c|1|26|27
punct|2f|2f|1|27|28
ident|61|49|1|28|29
punct|3e|3e|1|29|30
ROWS
,            self::render($profile, $src),
            'html-pair: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamJsonDense(): void
    {
        $profile = LangProfiles::profileFor('a.json');
        $this->assertNotNull($profile, 'the json profile ships');
        $src = "{\"a\":1,\"b\":[2,3.5],\"c\":\"s\",\"d\":{\"e\":true}}";

        $this->assertSame(<<<'ROWS'
punct|7b|7b|1|0|1
string|226122|53|1|1|4
punct|3a|3a|1|4|5
number|31|4e|1|5|6
punct|2c|2c|1|6|7
string|226222|53|1|7|10
punct|3a|3a|1|10|11
punct|5b|5b|1|11|12
number|32|4e|1|12|13
punct|2c|2c|1|13|14
number|332e35|4e|1|14|17
punct|5d|5d|1|17|18
punct|2c|2c|1|18|19
string|226322|53|1|19|22
punct|3a|3a|1|22|23
string|227322|53|1|23|26
punct|2c|2c|1|26|27
string|226422|53|1|27|30
punct|3a|3a|1|30|31
punct|7b|7b|1|31|32
string|226522|53|1|32|35
punct|3a|3a|1|35|36
ident|74727565|49|1|36|40
punct|7d|7d|1|40|41
punct|7d|7d|1|41|42
ROWS
,            self::render($profile, $src),
            'json-dense: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamBareLeadchars(): void
    {
        $profile = new LangProfile('none');
        $src = "/ # < ; { /*x*/ //y <!--z--> {# #}";

        $this->assertSame(<<<'ROWS'
punct|2f|2f|1|0|1
punct|23|23|1|2|3
punct|3c|3c|1|4|5
punct|3b|3b|1|6|7
punct|7b|7b|1|8|9
punct|2f|2f|1|10|11
punct|2a|2a|1|11|12
ident|78|49|1|12|13
punct|2a|2a|1|13|14
punct|2f|2f|1|14|15
punct|2f|2f|1|16|17
punct|2f|2f|1|17|18
ident|79|49|1|18|19
punct|3c|3c|1|20|21
punct|21|21|1|21|22
punct|2d|2d|1|22|23
punct|2d|2d|1|23|24
ident|7a|49|1|24|25
punct|2d|2d|1|25|26
punct|2d|2d|1|26|27
punct|3e|3e|1|27|28
punct|7b|7b|1|29|30
punct|23|23|1|30|31
punct|23|23|1|32|33
punct|7d|7d|1|33|34
ROWS
,            self::render($profile, $src),
            'bare-leadchars: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamFoldMint(): void
    {
        $profile = LangProfiles::profileFor('a.js');
        $this->assertNotNull($profile, 'the js profile ships');
        $src = "x = \"caf\xc3\xa9\" + \x01 + \x7f + \xc3 + \xa9\x80 + \xc3\xa9 - \"\xc3(\";";

        $this->assertSame(<<<'ROWS'
ident|78|49|1|0|1
punct|3d|3d|1|2|3
string|22636166c3a922|53|1|4|11
punct|2b|2b|1|12|13
punct|01|efbfbd|1|14|15
punct|2b|2b|1|16|17
punct|7f|efbfbd|1|18|19
punct|2b|2b|1|20|21
punct|c3|efbfbd|1|22|23
punct|2b|2b|1|24|25
punct|a9|efbfbd|1|26|27
punct|80|efbfbd|1|27|28
punct|2b|2b|1|29|30
punct|c3a9|c3a9|1|31|33
punct|2d|2d|1|34|35
string|22c32822|53|1|36|40
punct|3b|3b|1|40|41
ROWS
,            self::render($profile, $src),
            'fold-mint: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamStringEdges(): void
    {
        $profile = LangProfiles::profileFor('a.js');
        $this->assertNotNull($profile, 'the js profile ships');
        $src = "a = 'abc'; b = 'oops\nn = 1;\nc = 'abc\\\"x'; d = `m\nl`; e = 'cont\\\nin'; f = \"\"; g = '';";

        $this->assertSame(<<<'ROWS'
ident|61|49|1|0|1
punct|3d|3d|1|2|3
string|2761626327|53|1|4|9
punct|3b|3b|1|9|10
ident|62|49|1|11|12
punct|3d|3d|1|13|14
string|276f6f7073|53|1|15|20
ident|6e|49|2|21|22
punct|3d|3d|2|23|24
number|31|4e|2|25|26
punct|3b|3b|2|26|27
ident|63|49|3|28|29
punct|3d|3d|3|30|31
string|276162635c227827|53|3|32|40
punct|3b|3b|3|40|41
ident|64|49|3|42|43
punct|3d|3d|3|44|45
string|606d0a6c60|53|3|46|51
punct|3b|3b|4|51|52
ident|65|49|4|53|54
punct|3d|3d|4|55|56
string|27636f6e745c0a696e27|53|4|57|67
punct|3b|3b|5|67|68
ident|66|49|5|69|70
punct|3d|3d|5|71|72
string|2222|53|5|73|75
punct|3b|3b|5|75|76
ident|67|49|5|77|78
punct|3d|3d|5|79|80
string|2727|53|5|81|83
punct|3b|3b|5|83|84
ROWS
,            self::render($profile, $src),
            'string-edges: the stream bytes hold across the S60 doors',
        );
    }

    public function testStreamEmptyWsOnly(): void
    {
        $profile = LangProfiles::profileFor('a.js');
        $this->assertNotNull($profile, 'the js profile ships');
        $src = " \x09\n\x0b\x0c\x0d";

        $this->assertSame('', self::render($profile, $src), 'empty-ws-only: whitespace-only input lexes to nothing');
    }


    /** Determinism (acceptance 3): the mint is a pure function of (src, profile). */
    public function testTokenStreamIsDeterministicAcrossRepeatedLexes(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);
        $src = "function f(a, b) { return a / b + 'x\\'y' + /re/gi; } // gone\n\$z = 42;";

        $first  = self::render($js, $src);
        $second = self::render($js, $src);
        $this->assertSame($first, $second, 'repeat lexes of one input mint identical streams');

        // A foreign lex interleaved between the runs cannot leak state:
        // the scanner is static and the guards are per-call locals.
        self::render(LangProfiles::profileFor('a.sh') ?? $js, "a#b # gone\n");
        $this->assertSame($first, self::render($js, $src), 'no cross-lex residue');
    }

    /**
     * The file-stream contract (roster-S60): the resident projections are
     * exactly the raw-walk values, entry for entry — and the stream
     * RETAINS NO TOKEN OBJECTS: the 6-field mint dies at the door, which
     * is where the finding's per-file ~200 B/token resident tax lived.
     */
    public function testFileTokensProjectAndRetainNoObjects(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);
        $src = '{"a":1,"b":[2,3.5],"c":"s","d":true} // tail'; // punct-majority minified shape

        $tokens = TextTokenizer::tokenize($src, $js);
        $ft     = new TextFileTokens('/tmp/s60-project.js', $js, $tokens);

        $this->assertSame(
            array_map(static fn (TextToken $t): string => $t->blanked, $tokens),
            $ft->blanked(),
            'the blanked projection equals the raw-walk map, entry for entry',
        );
        $this->assertSame(
            array_map(static fn (TextToken $t): int => $t->line, $tokens),
            $ft->lines(),
            'the line projection equals the raw-walk map, entry for entry',
        );
        $this->assertSame(count($tokens), count($ft->blanked()), 'the stream length is unchanged by the door (roster-S63: pin moved off the retired TextFileTokens::size())');

        $reflected = array_map(
            static fn (\ReflectionProperty $p): string => $p->getName(),
            (new \ReflectionClass($ft))->getProperties(),
        );
        $this->assertNotContains('tokens', $reflected, 'no per-byte 6-field objects are resident on the file stream (roster-S60)');
        $this->assertContains('blankedStream', $reflected, 'the projections are the resident shape');
    }

    /**
     * Pair-output containment at unit scale: every run the harvest
     * reports — ranges and fold — reads exactly the raw-walk slice, so
     * what the windows/harvester/block-factory consumers see before and
     * after the representation change is byte-identical by this equation.
     */
    public function testHarvestRangesAndFoldsEqualRawWalkSlices(): void
    {
        $js = LangProfiles::profileFor('a.js');
        $this->assertNotNull($js);

        $shared = implode("\n", [
            '// header',
            'function alpha(one) { return one + 1; }',
            'function beta(two) { return two + 2; }',
            'function gamma(three) { return three + 3; }',
            'export default alpha;',
        ]);
        $renamed = str_replace(
            ['alpha', 'beta', 'gamma', 'one', 'two', 'three'],
            ['delta', 'epsilon', 'zeta', 'x1', 'x2', 'x3'],
            $shared,
        );

        $ta      = TextTokenizer::tokenize($shared, $js);
        $tb      = TextTokenizer::tokenize($renamed, $js);
        $fa      = new TextFileTokens('/tmp/s60-a.js', $js, $ta);
        $fb      = new TextFileTokens('/tmp/s60-b.js', $js, $tb);
        $harvest = new TextRunHarvester();
        $runs    = $harvest->harvest([$fa, $fb]);

        $this->assertNotSame([], $runs, 'the renamed twin harvests at least one run');
        foreach ($runs as $run) {
            $raw = $run->source === $fa ? $ta : $tb;
            $this->assertSame(
                implode(' ', array_map(
                    static fn (TextToken $t): string => $t->blanked,
                    array_slice($raw, $run->start, $run->end - $run->start),
                )),
                implode(' ', $run->blankedTokens()),
                'run fold equals the raw-walk slice fold (pair output byte-identical)',
            );
            $this->assertSame($raw[$run->start]->line, $run->startLine, 'run start line rides the raw walk');
            $this->assertSame($raw[$run->end - 1]->line, $run->endLine, 'run end line rides the raw walk');
        }

        // The block factory consumes nothing but the projections: the
        // minted text Block carries the same canonical fold the raw walk
        // yields, kind included.
        $factory    = new TextBlockFactory(new NgramFingerprint(5), new SubtreeHasher());
        $block      = $factory->fromRun($runs[0]);
        $raw        = $runs[0]->source === $fa ? $ta : $tb;
        $this->assertSame(
            implode(' ', array_map(
                static fn (TextToken $t): string => $t->blanked,
                array_slice($raw, $runs[0]->start, $runs[0]->end - $runs[0]->start),
            )),
            $block->canonical->value ?? 'NO-CANONICAL',
            'the InlineHTML fold string is the raw-walk slice, byte for byte',
        );
        $this->assertSame(BlockExtractor::TEXT_KIND, $block->kind);
        $this->assertSame($runs[0]->end - $runs[0]->start, $block->size);
    }
}
