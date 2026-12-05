<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PhpParser\Node\Stmt\InlineHTML;
use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\Block;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Text\LangProfile;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextBlockFactory;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRun;
use Phpdup\Text\TextToken;
use Phpdup\Text\TextTokenizer;
use Phpdup\Util\ControlText;

/**
 * roster-S59 (fixes roster-063): the blanked fold is control-free AND
 * valid UTF-8 AT MINT.
 *
 * The punctuation arm of the tokenizer is the sole raw-byte door into the
 * fold alphabet (TextBlockFactory space-joins the blanked stream), so
 * these pins are exhaustive by construction, never anecdotal:
 *
 *  - the 256-ord census partitions every byte into erase / pass-through /
 *    other-arm (the totality table — each byte answers exactly one row);
 *  - every 2-, 3- and 4-byte sequence shape rides whole at mint, and
 *    every interior truncation boundary (EOF tail and ASCII tail) lands
 *    as one marker per orphaned byte — a valid fold in every case;
 *  - twin folds over a high-byte corpus are hash-equal in both listing
 *    directions, and the old-behavior invalid case (split é, swapped
 *    controls) is now VALID — reverting the mint gate reddens these
 *    assertions (verified at exec: reviews/exec/roster-S59.impl.md);
 *  - the marker is the shared ControlText::SUBSTITUTE (U+FFFD) — no
 *    forked second sanitizer (once-144 doctrine);
 *  - composition with the roster-058 arms: control bytes and characters
 *    planted INSIDE regex literals, strings and comments can never emit
 *    raw control punct — those arms blank to 'S' or drop whole;
 *  - pure-ASCII streams ride byte-for-byte across every shipped profile
 *    (the default paths are untouched; Golden read-compares too).
 */
final class TextFoldMintTest extends TestCase
{
    /** The shared visible marker — deliberately the ControlText venue, not a fork. */
    private const M = ControlText::SUBSTITUTE;

    private static function profile(): LangProfile
    {
        $p = LangProfiles::profileFor('a.js');
        self::assertNotNull($p);
        return $p;
    }

    /** @return list<TextToken> */
    private static function lex(string $src, ?LangProfile $profile = null): array
    {
        return TextTokenizer::tokenize($src, $profile ?? self::profile());
    }

    /** @param list<TextToken> $tokens */
    private static function blanked(array $tokens): string
    {
        return implode(' ', array_map(static fn (TextToken $t): string => $t->blanked, $tokens));
    }

    private static function fold(string $src, ?LangProfile $profile = null): string
    {
        return self::blanked(self::lex($src, $profile));
    }

    /** @param list<TextToken> $tokens */
    private static function assertFoldInvariants(array $tokens, string $case): void
    {
        $fold = self::blanked($tokens);
        self::assertTrue(
            mb_check_encoding($fold, 'UTF-8'),
            "fold must be valid UTF-8 at mint [$case]: " . bin2hex($fold),
        );
        self::assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F]/', $fold),
            "no raw control byte (C0 never raw, DEL) may survive into the fold [$case]: " . bin2hex($fold),
        );
    }

    private function blockOf(string $src, string $path): Block
    {
        $profile = self::profile();
        $ft      = new TextFileTokens($path, $profile, self::lex($src, $profile));
        $run     = new TextRun($ft, 0, count($ft->blanked()), 1, 1);
        return (new TextBlockFactory(new NgramFingerprint(), new SubtreeHasher()))->fromRun($run);
    }

    // --- the 256-ord totality census (every byte answers exactly one row) ---

    public function testOrdCensusPartitionsAll256Bytes(): void
    {
        $erase = [];
        for ($o = 0x00; $o <= 0x08; $o++) {
            $erase[$o] = true; // C0 controls the whitespace arm does not own
        }
        for ($o = 0x0E; $o <= 0x1F; $o++) {
            $erase[$o] = true; // 0x09/0x0A/0x0B/0x0C/0x0D/0x20 ride the whitespace arm
        }
        for ($o = 0x7F; $o <= 0xFF; $o++) {
            $erase[$o] = true; // DEL, C1, lone continuations, refused leads (0xC0/0xC1/0xF5-0xFF)
        }
        $pass = [];
        foreach ([0x21, 0x22, 0x23, 0x25, 0x26, 0x27, 0x28, 0x29, 0x2A, 0x2B, 0x2C, 0x2D, 0x2E, 0x2F, 0x3A, 0x3B, 0x3C, 0x3D, 0x3E, 0x3F, 0x40, 0x5B, 0x5C, 0x5D, 0x5E, 0x7B, 0x7C, 0x7D, 0x7E] as $o) {
            $pass[$o] = true; // printable ASCII punctuation, verbatim as before
        }
        $otherArms = [];
        foreach ([0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0x60] as $o) {
            $otherArms[$o] = true; // whitespace arm; backtick opens a string under js
        }
        for ($o = 0x30; $o <= 0x39; $o++) {
            $otherArms[$o] = true; // extend the preceding ident token
        }
        for ($o = 0x41; $o <= 0x5A; $o++) {
            $otherArms[$o] = true; // ident
        }
        $otherArms[0x5F] = true; // '_'
        for ($o = 0x61; $o <= 0x7A; $o++) {
            $otherArms[$o] = true; // ident
        }
        $otherArms[0x24] = true; // '$' opens an ident

        self::assertSame(
            256,
            count($erase) + count($pass) + count($otherArms),
            'the census families must partition all 256 ords',
        );
        $seen = [];
        foreach (['erase' => $erase, 'pass' => $pass, 'other' => $otherArms] as $family => $set) {
            foreach ($set as $o => $_) {
                self::assertArrayNotHasKey($o, $seen, sprintf('ord 0x%02X lands in two families (%s and %s)', $o, $family, $seen[$o] ?? '?'));
                $seen[$o] = $family;
            }
        }

        foreach (array_keys($erase) as $o) {
            $tokens = self::lex('v' . chr($o) . 'w');
            self::assertCount(3, $tokens, sprintf('byte 0x%02X must erase to exactly ONE marker token', $o));
            self::assertSame(TextToken::KIND_PUNCT, $tokens[1]->kind, sprintf('byte 0x%02X is punct-class at mint', $o));
            self::assertSame(self::M, $tokens[1]->blanked, sprintf('byte 0x%02X must ride the shared marker', $o));
            self::assertSame(chr($o), $tokens[1]->text, sprintf('byte 0x%02X keeps its verbatim text slice', $o));
            self::assertSame(1, $tokens[1]->start);
            self::assertSame(2, $tokens[1]->end);
            self::assertFoldInvariants($tokens, sprintf('erase byte 0x%02X', $o));
        }

        foreach (array_keys($pass) as $o) {
            $tokens = self::lex('v' . chr($o) . 'w');
            self::assertCount(3, $tokens, sprintf('byte 0x%02X stays one punct token', $o));
            self::assertSame(chr($o), $tokens[1]->blanked, sprintf('printable ASCII 0x%02X rides verbatim (byte-hold)', $o));
            self::assertFoldInvariants($tokens, sprintf('pass byte 0x%02X', $o));
        }
    }

    public function testWhitespaceArmStillDropsItsOwnControlBytes(): void
    {
        // LF/CR/TAB/VT/FF never reach the mint gate — the whitespace arm
        // (the scanner's own vocabulary) drops them, exactly as before.
        foreach (["\t", "\n", "\x0B", "\x0C", "\r", ' '] as $ws) {
            $tokens = self::lex('v' . $ws . 'w');
            self::assertCount(2, $tokens, 'whitespace byte 0x' . dechex(ord($ws)) . ' is consumed by the whitespace arm');
        }
    }

    // --- sequence totality: every shape whole, every boundary valid ---

    /** @return array<string, array{0: string, 1: int}> name => [bytes, width] */
    private static function sequenceTable(): array
    {
        return [
            '2-byte é'         => ["\xC3\xA9", 2],
            '2-byte upper edge' => ["\xDF\xBF", 2],
            'encoded C1 edge'   => ["\xC2\x80", 2], // U+0080 well-formed — the disclosed edge (rides as a character)
            '3-byte euro'       => ["\xE2\x82\xAC", 3],
            '3-byte E0 row'     => ["\xE0\xA0\x80", 3], // overlong cut admits A0-BF seconds
            '3-byte ED row'     => ["\xED\x9F\xBF", 3], // surrogate cut admits 80-9F seconds
            '3-byte EE row'     => ["\xEE\x80\x80", 3],
            '4-byte grin'       => ["\xF0\x9F\x98\x80", 4],
            '4-byte F0 row'     => ["\xF0\x90\x80\x80", 4], // overlong cut admits 90-BF seconds
            '4-byte F4 row'     => ["\xF4\x8F\xBF\xBF", 4], // range cut admits 80-8F seconds
        ];
    }

    /** @return array<string, string> name => rejected byte run */
    private static function malformedTable(): array
    {
        return [
            'overlong lead C0'    => "\xC0\x80",
            'overlong lead C1'    => "\xC1\xBF",
            'E0 below cut'        => "\xE0\x9F\xBF",
            'surrogate ED A0'     => "\xED\xA0\x80",
            'F0 below cut'        => "\xF0\x8F\xBF\xBF",
            'F4 past U+10FFFF'    => "\xF4\x90\x80\x80",
            'lead F5'             => "\xF5\x80\x80\x80",
            'lead FF alone'       => "\xFF",
            'lone continuation'   => "\x80",
            'lone continuation B' => "\xBF",
        ];
    }

    public function testEveryValidSequenceShapeRidesAsOneLegalPunctToken(): void
    {
        foreach (self::sequenceTable() as $name => [$bytes, $width]) {
            $contexts = [
                'ident-adjacent'  => 'v' . $bytes . 'w',
                'number-adjacent' => '5' . $bytes . '5',
                'punct-adjacent'  => '+' . $bytes . '+',
                'line-head'       => "\n" . $bytes . 'w',
                'line-end'        => 'v' . $bytes,
            ];
            foreach ($contexts as $ctx => $src) {
                $tokens = self::lex($src);
                $chars  = array_values(array_filter(
                    $tokens,
                    static fn (TextToken $t): bool => $t->kind === TextToken::KIND_PUNCT && strlen($t->blanked) > 1,
                ));
                self::assertCount(1, $chars, "$name must be exactly ONE multi-byte token in ctx $ctx");
                self::assertSame($bytes, $chars[0]->blanked, "$name rides its real bytes ($ctx) — legal punctuation, structure kept");
                self::assertSame($bytes, $chars[0]->text, "$name keeps the verbatim slice ($ctx)");
                self::assertSame($width, strlen($chars[0]->blanked));
                self::assertStringNotContainsString(' ', $chars[0]->blanked, "$name bytes are never space-split in the fold ($ctx)");
                self::assertFoldInvariants($tokens, "$name $ctx");
            }
        }
    }

    public function testEveryInteriorTruncationBoundaryFoldsValid(): void
    {
        // The exact old defect: a character cut at an interior boundary
        // lexed its halves as separate punct tokens and the space-join
        // minted invalid UTF-8. Every 2/3/4-byte shape, cut at EVERY
        // interior boundary, under BOTH tail modes — a table, not a story.
        foreach (self::sequenceTable() as $name => [$bytes, $width]) {
            for ($k = 1; $k < $width; $k++) {
                $prefix = substr($bytes, 0, $k);

                $eof = self::lex('v' . $prefix); // sequence truncated at EOF
                self::assertSame(
                    'I ' . implode(' ', array_fill(0, $k, self::M)),
                    self::blanked($eof),
                    "$name cut at interior boundary $k (EOF tail): one marker per orphaned byte",
                );
                self::assertFoldInvariants($eof, "$name EOF cut $k");

                $ascii = self::lex('v' . $prefix . 'w'); // real byte replaces the missing tail
                self::assertSame(
                    'I ' . implode(' ', array_fill(0, $k, self::M)) . ' I',
                    self::blanked($ascii),
                    "$name cut at interior boundary $k (ASCII tail)",
                );
                self::assertFoldInvariants($ascii, "$name ASCII cut $k");
            }
        }
    }

    public function testRejectedLeadsAndLoneContinuationsErasePerByte(): void
    {
        foreach (self::malformedTable() as $name => $bytes) {
            $tokens = self::lex('v' . $bytes . 'w');
            $expected = 'I ' . implode(' ', array_fill(0, strlen($bytes), self::M)) . ' I';
            self::assertSame($expected, self::blanked($tokens), "$name: every rejected byte erases, none rides raw");
            self::assertFoldInvariants($tokens, $name);
        }

        // A refused lead followed by real punctuation blanks only that byte.
        self::assertSame('I ' . self::M . ' ( I )', self::fold("v\xC3(w)"));
    }

    // --- twin folds: hash equality over a high-byte corpus, both directions ---

    public function testTwinFoldHashEqualityOverTheHighByteCorpus(): void
    {
        // Pair 1 — control bytes swapped in placement AND value: pre-fix the
        // raw bytes made two DISTINCT (and control-carrying) folds; at mint
        // both erase to the shared marker, so the folds — and hashes — fuse.
        $a = "alpha(\x01beta\x02gamma); delta(\x02echo\x01zulu);";
        $b = "alpha(\x02beta\x01gamma); delta(\x01echo\x02zulu);";
        $ba = $this->blockOf($a, '/tmp/twin_a.js');
        $bb = $this->blockOf($b, '/tmp/twin_b.js');
        $this->assertSame($ba->structuralHash, $bb->structuralHash, 'swapped control bytes fold equal (the shared marker)');
        $this->assertSame($ba->ngramBag, $bb->ngramBag, 'equal folds bag equal');
        $foldA = (string) $ba->canonical->value;
        $foldB = (string) $bb->canonical->value;
        $this->assertSame($foldA, $foldB);
        $this->assertTrue(mb_check_encoding($foldA, 'UTF-8'), 'the twin fold is valid UTF-8 (direction A)');
        $this->assertTrue(mb_check_encoding($foldB, 'UTF-8'), 'the twin fold is valid UTF-8 (direction B)');

        // Pair 2 — the same control bytes merely shifted across the
        // surrounding whitespace (layout-invisible by tier doctrine): equal.
        $c = "alpha\x00 = 1;\nbeta\x1b = 2;\ngamma\x7f = 3;\nzeta\x9f = 4;";
        $d = "alpha \x00= 1;\nbeta \x1b= 2;\ngamma \x7f= 3;\nzeta \x9f= 4;";
        $bc = $this->blockOf($c, '/tmp/twin_c.js');
        $bd = $this->blockOf($d, '/tmp/twin_d.js');
        $this->assertSame($bc->structuralHash, $bd->structuralHash, 'control placement inside whitespace is layout, not stream');
        $this->assertTrue(mb_check_encoding((string) $bc->canonical->value, 'UTF-8'));

        // Reverse direction — real characters and erased garbage must NOT
        // collapse into each other (the precision guard on the erase arm):
        // 'é' is a character, a lone C3 is one erased byte.
        $e = $this->blockOf("café(x);", '/tmp/twin_e.js');
        $f = $this->blockOf("caf\x00(x);", '/tmp/twin_f.js');
        $this->assertNotSame((string) $e->canonical->value, (string) $f->canonical->value, 'é rides é, erased garbage rides the marker — never folded into each other');
        $this->assertNotSame($e->structuralHash, $f->structuralHash);

        // The old-behavior case that WAS invalid, shown invalid by name:
        // pre-roster-063 'café' minted the split fold below (C3 ' ' A9) —
        // mb-invalid with raw halves. Reverting the mint gate makes the
        // assertions above live-fold-invalid and reddens this file.
        $legacyFold = 'I ' . "\xC3" . ' ' . "\xA9" . ' ( I ) ;';
        $this->assertFalse(mb_check_encoding($legacyFold, 'UTF-8'), 'the reconstruction documents what the fold used to be');
        $this->assertSame('I é ( I ) ;', self::fold('café(x);'), 'the minted fold is the character, not its halves');
    }

    // --- composition with the roster-058 arms (S58 interplay) ---

    public function testRegexStringAndCommentArmsNeverEmitControlPunct(): void
    {
        $cases = [
            'regex literal interior' => "x = /a\x00é/g;",          // blanked whole to S
            'failed regex attempt'   => "z = /\x00oops\nn = 1;",   // falls to punct — gate erases, tail survives
            'single-quoted string'   => "s = 'a\x00b'; t = 1;",
            'double-quoted string'   => 'u = "c\x1bd"; v = 2;',
            'backtick template'      => "w = `m\x03n`;",
            'line comment'           => "p = 1; // tail \x04 é junk\nq = 2;",
            'block comment'          => "r = 1; /* \x06 é \x07 */ s = 2;",
            'prose apostrophe'       => "t = it's \x01 here;",     // roster-058 prose gate — punct arm takes the apostrophe
        ];
        foreach ($cases as $name => $src) {
            $tokens = self::lex($src);
            self::assertFoldInvariants($tokens, $name);
            foreach ($tokens as $t) {
                self::assertSame(0, preg_match('/[\x00-\x1F\x7F]/', $t->blanked), "$name: no token blanked carries a raw control byte");
            }
        }

        // The shapes themselves — literal blanking and tail survival — are
        // pinned EXACT (the S58 laws ride untouched; a real NUL in the
        // regex interior rides invisibly, and the failed attempt keeps
        // every word of its line):
        self::assertSame('I = S ;', self::fold("x = /a\x00é/g;"), 'regex interior is invisible to the stream');
        self::assertSame('I = / ' . self::M . ' I I = N ;', self::fold("z = /\x00oops\nn = 1;"), 'failed attempt keeps the division shape and the tail (no erasure)');
        self::assertSame('I = S ; I = N ;', self::fold("s = 'a\x00b'; t = 1;"));
        self::assertSame("I = I ' I " . self::M . ' I ;', self::fold("t = it's \x01 here;"));

        // yaml carries the '#' arm with the S57 word-boundary law; control
        // bytes and é inside the dropped comment can never reach the fold.
        $yaml = LangProfiles::profileFor('a.yml');
        self::assertNotNull($yaml);
        self::assertSame('I : I', self::fold("# \x07é tail\nkey: v", $yaml));
    }

    // --- byte-hold of the default paths (ASCII / PHP-kind unchanged) ---

    public function testPureAsciiStreamsRideByteForByteEveryProfile(): void
    {
        $src = "alpha (beta, 12) { return 'x' + y; } /* done */\n";
        foreach (['a.js', 'a.ts', 'a.json', 'a.tpl', 'a.twig', 'a.yml', 'a.sh', 'a.css', 'a.html'] as $path) {
            $profile = LangProfiles::profileFor($path);
            self::assertNotNull($profile);
            $tokens = self::lex($src, $profile);
            foreach ($tokens as $t) {
                if ($t->kind === TextToken::KIND_PUNCT) {
                    self::assertSame($t->text, $t->blanked, "$path: ASCII punct token rides verbatim");
                    self::assertSame(1, strlen($t->blanked), "$path: ASCII punct stays one byte wide");
                }
            }
            self::assertFoldInvariants($tokens, "ascii corpus via $path");
        }
    }

    // --- the public surface (acceptance 2): canonical carries no arbitrary bytes ---

    public function testCanonicalFoldCarriesNoArbitraryBytesForFutureConsumers(): void
    {
        $block = $this->blockOf("café(\x00x\x1b); // é\n", '/tmp/canon.js');
        $canonical = $block->canonical;
        self::assertInstanceOf(InlineHTML::class, $canonical);
        $value = (string) $canonical->value;
        self::assertSame('I é ( ' . self::M . ' I ' . self::M . ' ) ;', $value, 'the fold is control-free, the character whole, the comments dropped');
        self::assertTrue(mb_check_encoding($value, 'UTF-8'));
        self::assertSame(0, preg_match('/[\x00-\x1F\x7F]/', $value));
    }

    public function testPlaceholderIsTheSharedVenueMarkerNotAForkedSecond(): void
    {
        // Single-source doctrine: the fold erases to ControlText's own
        // substitution character — the same marker the report surfaces use.
        self::assertSame("\u{FFFD}", self::M);
        $fold = self::fold("a\x00b");
        self::assertSame('I ' . ControlText::SUBSTITUTE . ' I', $fold);
    }
}
