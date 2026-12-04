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
            $this->assertStringStartsWith('phpdup: TestSurface', $message);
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
}
