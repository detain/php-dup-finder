<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\ControlText;
use Phpdup\Util\Markup;

/**
 * shell-S10 (php-dup-finder-shell-045) — the util-level pin the plan's
 * acceptance-2 demands: the ControlText substitution arm COMPOSES with
 * OutputFormatter::escape into one sink-ready door, so every stage/cli
 * site that calls `Markup::escape(ControlText::displayable($x))` gets
 * both arms and future sinks inherit the pair.
 *
 * The composition-order adjudication (substitute/sweep/mark INSIDE,
 * escape LAST) is argued in full on ControlText::displayable(); this
 * file pins its observable consequences: no live terminal bytes ever
 * reach the capture, the crafted bytes stay visible, the arms are
 * idempotent under re-scrub, and clean names round-trip byte-identically
 * (the collateral belt for every pre-existing render pin).
 *
 * php-dup-finder-engine-014 widens the same census to the C1 band: raw
 * 0x80-0x9F bytes and their UTF-8 spellings mark instead of driving the
 * display — without collateral on legitimate multibyte names.
 */
final class ControlTextSinkCompositionTest extends TestCase
{
    /** Every byte the sweep must never leave raw in an output string. */
    private const RAW_UNSAFE = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * The finding's crafted name, verbatim in byte classes: the OSC
     * title-hijack ESC ]0;…BEL, a NUL, LF/CR, a lone BEL, DEL, the
     * U+202E bidi override (Trojan Source), and <info> markup bytes.
     */
    private static function crafted(): string
    {
        return "\x1b]0;pwned\x07a\x00b\x0ac\x0dd\x07\x7Fe\u{202E}fx<info>z.php";
    }

    /** The exact sink-arm composition the stage/CLI sites write. */
    private static function composed(string $bytes): string
    {
        return Markup::escape(ControlText::displayable($bytes));
    }

    public function testComposedFormCarriesNoLiveTerminalBytes(): void
    {
        $composed = self::composed(self::crafted());

        self::assertFalse(
            strpbrk($composed, self::RAW_UNSAFE) !== false,
            'no C0 control byte (ESC, BEL, NUL, LF, CR included) may survive the composition: ' . var_export($composed, true),
        );
        self::assertStringNotContainsString("\u{202E}", $composed, 'the raw bidi override must render as a marker');
    }

    public function testCraftedBytesStayVisibleInMarkerForm(): void
    {
        $composed = self::composed(self::crafted());

        // The four forge bytes ride the FROZEN substitute marker (acc-1
        // wording: through the EXISTING ControlText::substitute arm).
        self::assertStringContainsString("\u{FFFD}", $composed, 'ESC/NUL/LF/CR substitute to U+FFFD');
        // The rest of the class rides the hoisted FileScanner octal/mnemonic form.
        self::assertStringContainsString('\\a', $composed, 'BEL shows as the addcslashes mnemonic');
        self::assertStringContainsString('\\177', $composed, 'DEL shows in octal form');
        // Cf rides the delegated marker arm — and its own < > are escape-wrapped,
        // which is decisive proof of the substitute-then-escape ordering.
        self::assertStringContainsString('\\<U+202E\\>', $composed, 'the marker mints < > that escape wraps');
        // Markup bytes of the name itself keep the established round-trip form.
        self::assertStringContainsString('\\<info\\>', $composed);
        self::assertStringContainsString('z.php', $composed, 'the readable part of the name survives');
    }

    public function testDisplayableIsIdempotentUnderReApplication(): void
    {
        $once = ControlText::displayable(self::crafted());
        self::assertSame($once, ControlText::displayable($once), 'sweep output is sweep-fixed');
    }

    public function testOuterRescrubOfEscapedTextNeverLeaks(): void
    {
        // The plan's idempotence property, stated for the loose shape:
        // scrubbing an ALREADY-escaped scrubbed value again must not
        // re-introduce a live OSC/BEL/NUL/U+202E sequence. (The sink
        // CONTRACT stays escape-last — this pin only proves a stray
        // re-scrub is a non-leaking no-op on the safety axis.)
        $twice = ControlText::displayable(Markup::escape(ControlText::displayable(self::crafted())));

        self::assertFalse(
            strpbrk($twice, "\x00\x07\x1b\x7f") !== false,
            'ESC/BEL/NUL/DEL may never be raw in a re-scrubbed string',
        );
        self::assertStringNotContainsString("\u{202E}", $twice);
    }

    public function testEscapeLastIsLoadBearingForTrailingBackslashNames(): void
    {
        // WHY not escape-then-substitute, pinned concretely: Symfony's
        // escape() deliberately emits raw NUL padding for a trailing-run
        // of backslashes (the formatter restores it to '\' after tag
        // parsing). Running the substitute arm AFTER escape would eat
        // that contract-NUL; running it BEFORE (the shipped order) sees
        // only the user's real NUL and leaves the padding intact.
        $name = 'ends-in-backslash\\';
        $composed = self::composed($name);

        self::assertStringEndsWith("\x00", $composed, 'escape trailing-backslash padding must survive the composition');
        self::assertStringNotContainsString("\u{FFFD}", substr($composed, 0, -1), 'no substitute may fire on the padding');
    }

    public function testCleanNamesPassThroughByteIdenticalThroughBothArms(): void
    {
        foreach (['plain.php', 'src/Foo/bar_9.php', 'a b/c-d.php'] as $clean) {
            self::assertSame($clean, ControlText::displayable($clean));
            self::assertSame($clean, self::composed($clean), 'innocuous paths are untouched by both arms');
        }
    }

    public function testFullC0AndDelClassSweptIndividually(): void
    {
        for ($byte = 0x00; $byte <= 0x1F; $byte++) {
            $out = ControlText::displayable('a' . chr($byte) . 'b');
            self::assertFalse(
                strpbrk($out, self::RAW_UNSAFE) !== false,
                'byte 0x' . dechex($byte) . " survived the sweep: " . var_export($out, true),
            );
        }
        self::assertSame('a\\177b', ControlText::displayable("a\x7fb"));
        self::assertSame('a\\tb', ControlText::displayable("a\tb"), 'TAB follows the note-channel seed (octal-class sweep), wider than FORGE_BYTES');
    }

    public function testFrozenSubstituteArmSemanticsUnmoved(): void
    {
        // additive-only law: displayable() must not have bent substitute().
        self::assertSame(
            "\u{FFFD}\u{FFFD}\u{FFFD}\u{FFFD}",
            ControlText::substitute("\x00\x0a\x0d\x1b"),
            'the four forge bytes still map to exactly one U+FFFD each',
        );
        self::assertSame('untouched', ControlText::substitute('untouched'));
    }

    // ---- php-dup-finder-engine-014: the C1 band at the composed door ----

    /**
     * The finding's acceptance, verbatim at this door: both spellings of
     * the CSI introducer — raw 0x9B and its UTF-8 pair C2 9B — render
     * with NO raw introducer reaching the sink. The marker mints the
     * formatter's own `< >` characters and escape-last wraps them (the
     * same decisive ordering proof the U+202E pin gives for the Cf
     * tier); the OSC-closing BEL rides the octal/mnemonic arm it always
     * rode, and the two spellings collapse to ONE visible shape.
     */
    public function testCsiIntroducerNeverReachesTheComposedSinkRaw(): void
    {
        foreach (["\x9b]0;hijack\x07", "\xc2\x9b]0;hijack\x07"] as $crafted) {
            $composed = self::composed($crafted);

            self::assertStringNotContainsString(chr(0x9B), $composed, 'the raw CSI byte may never survive the composition');
            self::assertStringNotContainsString("\xc2", $composed, 'nor the claimed C1 lead byte of the UTF-8 spelling');
            self::assertStringContainsString('\\<U+009B\\>', $composed, 'the marker renders escaped, visible');
            self::assertStringContainsString('\\a', $composed, 'the closing BEL stays on the established mnemonic arm');
        }

        self::assertSame(
            ControlText::displayable("\x9b]0;hijack\x07"),
            ControlText::displayable("\xc2\x9b]0;hijack\x07"),
            'one codepoint, one visible shape, whichever spelling the filesystem chose',
        );
    }

    /**
     * No-multibyte-collateral census at this door: every band byte fed
     * raw AND as a UTF-8 pair, in a name that also carries the euro
     * sign — whose middle continuation byte 0x82 sits inside the swept
     * range — must mark the control while holding the glyph exact. The
     * exact-shape assertion (not just "byte absent") is what pins the
     * guard limbs: a blind sweep would have shredded the euro in every
     * one of these rows.
     */
    public function testC1BandSweptWithoutMultibyteCollateral(): void
    {
        for ($byte = 0x80; $byte <= 0x9F; $byte++) {
            $marker = sprintf('<U+%04X>', $byte);

            self::assertSame(
                '€' . $marker . 'x',
                ControlText::displayable('€' . chr($byte) . 'x'),
                'raw band byte 0x' . dechex($byte) . ' next to a band-byte-carrying glyph',
            );
            self::assertSame(
                '€' . $marker . 'x',
                ControlText::displayable('€' . "\xc2" . chr($byte) . 'x'),
                'UTF-8 band spelling next to a band-byte-carrying glyph',
            );
        }
    }

    /**
     * The idempotence property, restated for the new arm's output: the
     * `<U+00XX>` marker is pure ASCII, so re-scrubbing a scrubbed value
     * — the stray double-apply shape — is a strict no-op on it.
     */
    public function testC1MarkersAreSweepFixedUnderReApplication(): void
    {
        $once = ControlText::displayable("\x9b]0;hijack\x07");
        self::assertSame($once, ControlText::displayable($once));
        self::assertSame($once, ControlText::displayable(ControlText::displayable($once)));
    }
}
