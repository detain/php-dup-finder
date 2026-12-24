<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\ControlText;
use SugarCraft\Core\Util\Sanitize;

/**
 * output-011/047 boundary: reject/quote each control byte of the forging
 * class (\0, \n, \r, \x1b). Tabs and spaces are legal filename bytes and
 * must pass through both arms untouched.
 */
final class ControlTextTest extends TestCase
{
    /** @return array<string,array{string,int}> */
    public static function forgeByteProvider(): array
    {
        return [
            'NUL'        => ["dir\x00/file.php", 0x00],
            'newline'    => ["dir\n/file.php", 0x0A],
            'carriage'   => ["dir\r/file.php", 0x0D],
            'escape'     => ["dir\x1b[31m.php", 0x1B],
        ];
    }

    /** @dataProvider forgeByteProvider */
    public function testDetectsEachForgeByte(string $evil, int $ord): void
    {
        $this->assertTrue(ControlText::containsForgeBytes($evil));
        $this->assertSame($ord, ControlText::firstForgeByte($evil));
    }

    /** @dataProvider forgeByteProvider */
    public function testRejectThrowsNamedDiagnosticPerByte(string $evil, int $ord): void
    {
        try {
            ControlText::reject($evil, 'TestSurface', 'member file path');
            $this->fail('expected a named refusal for ' . dechex($ord));
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringStartsWith('TestSurface', $message);
            // E-52: library strings carry NO house prefix — each rendered
            // surface leads with exactly one (see the four crafts: audit
            // door, TUI toast seam, serve wire, CLI framework box).
            $this->assertStringNotContainsString('phpdup: ', $message, 'E-52: the refusal grammar must not bake the house prefix');
            $this->assertStringContainsString('member file path', $message);
            $this->assertStringContainsString(strtoupper(dechex($ord)), $message, 'names the offending byte');
            $this->assertStringContainsString(ControlText::forgeByteName($ord), $message);
            $this->assertStringNotContainsString("\n", $message, 'the diagnostic itself must not carry a raw forge byte');
        }
    }

    public function testCleanPathsPass(): void
    {
        foreach ([
            '',
            'ordinary/path.php',
            'with space/file name.php',
            "with\ttab/file.php",
            'ünïcode/файл.php',
        ] as $safe) {
            ControlText::reject($safe, 'TestSurface', 'member file path');
            $this->assertNull(ControlText::firstForgeByte($safe));
            $this->assertFalse(ControlText::containsForgeBytes($safe));
            $this->assertSame($safe, ControlText::substitute($safe), 'clean text is byte-identical through the scrub');
        }
    }

    /** @dataProvider forgeByteProvider */
    public function testSubstituteNeutralizesEveryForgeByte(string $evil, int $ord): void
    {
        $scrubbed = ControlText::substitute($evil);
        $this->assertFalse(ControlText::containsForgeBytes($scrubbed));
        $this->assertStringContainsString(ControlText::SUBSTITUTE, $scrubbed);
        $this->assertSame(
            strlen($evil) + 2,
            strlen($scrubbed),
            'one 3-byte marker replaces the single offender byte, nothing else moves',
        );
    }

    public function testFirstForgeByteReportsTheEarliestOffender(): void
    {
        $this->assertSame(0x0D, ControlText::firstForgeByte("a\rb\nc\x00"));
    }

    public function testVisibleRendersForgeBytesAsPrintableHex(): void
    {
        $this->assertSame('dir\x0Afile', ControlText::visible("dir\nfile"));
        $this->assertSame('keep space and	tab', ControlText::visible("keep space and\ttab"));
    }

    // ---- php-dup-finder-once-144: the Cf-class shared home ----

    /**
     * The oracle's category list, pulled from sugar-core's own private
     * map builder through reflection: the pin tracks upstream drift and
     * fails LOUDLY if the vendor list changes shape, instead of letting
     * this venue silently disagree with the policy it delegates to.
     *
     * @return array<string,string> UTF-8 codepoint => '<U+XXXX>' marker
     */
    private static function oracleCategories(): array
    {
        $maps = new \ReflectionMethod(Sanitize::class, 'invisibleFormattingMaps');
        [$always, $joiners] = $maps->invoke(null);
        return $always + $joiners;
    }

    public function testMarkIsADelegationNotAFork(): void
    {
        // Shared-home law (once-061): whatever the oracle decides on the
        // hostile AND the legitimate samples, this venue returns exactly
        // that — no second bidi regex is allowed to grow here.
        $samples = [
            "admin\u{202E}pon",
            "user\u{200B}name",
            "\u{2066}iso\u{2069}",
            "\u{FEFF}bom-head",
            "pay\u{200D}pal",
            "a\u{2060}b",
            "\u{061C}alm",
            "\u{1F469}\u{200D}\u{1F4BB}.php",
            "plain/path.php",
            "ünïcode/файл.php",
            '',
        ];
        foreach ($samples as $sample) {
            $this->assertSame(
                Sanitize::markInvisibleFormatting($sample),
                ControlText::markInvisibleFormatting($sample),
                'the venue must answer exactly as the oracle answers',
            );
        }
    }

    public function testGateAnswersYesForEveryOracleCodepoint(): void
    {
        // False-negative law: anything the oracle COULD mark must pass the
        // gate. Driven by the oracle's own list — re-derivable, not recalled.
        $categories = $this->oracleCategories();
        $this->assertNotEmpty($categories);
        foreach ($categories as $utf8 => $marker) {
            $this->assertTrue(
                ControlText::containsInvisibleFormatting('dir/' . $utf8 . '/file.php'),
                sprintf('gate missed %s', $marker),
            );
        }
    }

    /**
     * The encode-by-hand trap: the U+2060 block carries second byte 0x81,
     * not 0x80 — a gate that spells both tiers "E2 80 xx" silently waves
     * the word joiner and the isolates through the display fast path.
     * Neighbours on BOTH sides of each tier boundary must answer per the
     * oracle (not-listed => no, both for the gate and for mark).
     */
    public function testGateBoundariesAnswerPerTheOracle(): void
    {
        // In-class (gate YES): the tier edges themselves.
        foreach (["\u{200B}", "\u{200F}", "\u{202A}", "\u{202E}", "\u{2060}", "\u{2066}", "\u{2069}", "\u{FEFF}", "\u{061C}"] as $listed) {
            $this->assertTrue(ControlText::containsInvisibleFormatting($listed));
        }

        // Off-list (gate NO): immediate neighbours the oracle never marks.
        foreach (["\u{200A}", "\u{2014}", "\u{2026}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{2061}", "\u{2065}", "\u{FFFD}"] as $unlisted) {
            $this->assertFalse(
                ControlText::containsInvisibleFormatting($unlisted),
                sprintf('gate over-vigilance on %s must not be NEEDED: the oracle leaves it alone', $unlisted),
            );
            $this->assertSame($unlisted, ControlText::markInvisibleFormatting($unlisted));
        }
    }

    public function testScrubbedForgeOutputDoesNotTripTheGate(): void
    {
        // The U+FFFD the substitute arm mints is not an invisible format
        // char — the composed display pass must not treat it as one.
        $this->assertFalse(ControlText::containsInvisibleFormatting(ControlText::substitute("a\x00b")));
    }

    // ---- php-dup-finder-engine-014: the C1 band under the visible arm ----

    /**
     * The raw spelling: every byte of 0x80-0x9F is a C1 CONTROL (the
     * finding's named resident is CSI 0x9B — ESC and `[` fused into one
     * byte, the same terminal driver the forge arm substitutes when it
     * arrives as two bytes), and the visible arm renders each as the
     * Cf-oracle-shaped `<U+00XX>` marker instead of passing the live
     * control through to the display surface.
     */
    public function testRawC1BandMarksEveryByte(): void
    {
        for ($byte = 0x80; $byte <= 0x9F; $byte++) {
            $this->assertSame(
                'a' . sprintf('<U+%04X>', $byte) . 'b',
                ControlText::visibleControlBytes('a' . chr($byte) . 'b'),
                'raw C1 byte 0x' . dechex($byte) . ' passed the sweep live'
            );
        }
    }

    /**
     * The UTF-8 spelling of the same codepoints (U+0080-U+009F encode as
     * C2 80-C2 9F) marks IDENTICALLY — one codepoint never wears two
     * visible shapes on one surface.
     */
    public function testUtf8SpellingOfC1MarksIdentically(): void
    {
        for ($low = 0x80; $low <= 0x9F; $low++) {
            $this->assertSame(
                sprintf('<U+%04X>', $low),
                ControlText::visibleControlBytes("\xc2" . chr($low)),
                'UTF-8 C1 spelling U+00' . strtoupper(dechex($low))
            );
        }
    }

    /**
     * The regression wall of the raw arm: 0x80-0x9F are ordinary UTF-8
     * CONTINUATION bytes, and the tempting one-line "fix" — widening the
     * addcslashes charlist to "\x00..\x1F\x7F\x80..\x9F" — would shred
     * every name in this file's own Unicode sample (the euro sign rides
     * 0x82 mid-sequence; 'À' literally IS C3 80). The sweep may only
     * claim a high byte no valid lead owns.
     */
    public function testWellFormedMultibyteTextSurvivesTheC1Sweep(): void
    {
        foreach ([
            'ÀÂ',            // C3 80 / C3 82 — second bytes sit INSIDE the band
            'Ђђ',           // D0 82 / D1 91 — the whole Cyrillic supplement rides it
            '€',             // E2 82 AC — MIDDLE byte 0x82 rides it
            '⧟',             // E2 9F 9F — band bytes in the MIDDLE and LAST position
            '😀', // F0 9F 98 80 — three band bytes inside one sequence
            'ünïcode/файл.php',
        ] as $name) {
            $this->assertSame($name, ControlText::visibleControlBytes($name));
            $this->assertSame($name, ControlText::displayable($name), 'the composed door leaves clean Unicode byte-identical');
        }
    }

    /**
     * Band neighbours keep their established forms: DEL stays the
     * addcslashes mnemonic-octal it always was, the UTF-8 NBSP is
     * printable Latin-1 supplement (untouched), and a stray 0xA0 —
     * outside the C1 band, outside every control class — documents the
     * sweep's scope honesty: the finding's band, not a maximal-panic.
     */
    public function testBandNeighboursKeepTheirEstablishedForms(): void
    {
        $this->assertSame('a\\177b', ControlText::visibleControlBytes("a\x7fb"), 'DEL is addcslashes-owned, unmoved');
        $this->assertSame('a' . "\xc2\xa0" . 'b', ControlText::visibleControlBytes('a' . "\xc2\xa0" . 'b'), 'NBSP untouched');
        $this->assertSame('a' . "\xa0" . 'b', ControlText::visibleControlBytes('a' . "\xa0" . 'b'), 'stray 0xA0 is not C1: documented pass-through, same as before the sweep');
    }

    /**
     * The band joins the class's own vocabulary claim: the marker is the
     * Cf oracle's `<U+XXXX>` shape with the codepoint spelled four-hex
     * (U+009B => `<U+009B>`), so one visible grammar covers every
     * invisible hazard, and the marker mints pure ASCII — addcslashes
     * and the delegate never re-touch it.
     */
    public function testC1MarkersAreSweepFixedAscii(): void
    {
        $once = ControlText::displayable("\x9b]0;title\x07");
        $this->assertSame($once, ControlText::visibleControlBytes($once));
        $this->assertSame($once, ControlText::displayable($once), 'idempotence holds across the new arm');
    }
}
