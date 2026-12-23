<?php
declare(strict_types=1);

namespace Phpdup\Util;

use SugarCraft\Core\Util\Sanitize;

/**
 * Shared control-byte boundary for every report surface that embeds
 * scanned name text into line-oriented or quoted output formats
 * (php-dup-finder-output-011 / -047 / -052).
 *
 * Paths arrive verbatim from the filesystem. A scanned name can carry the
 * four bytes that break every such format: NUL (system-call truncation),
 * LF and CR (they forge standalone stream lines — `--- /dev/null`, `+++ b/…`
 * and `@@ … @@` hunks inside a patch, arbitrary statements after a split
 * quoted label in DOT/PlantUML, broken line framing in Prometheus
 * exposition), and ESC (it drives the terminal of anyone who cats the
 * artifact). A crafted newline-in-dirname tree made `patch -p1` CREATE
 * attacker-named files from phpdup's own .patch output (SEC-03 proof).
 *
 * Two arms, one per format capability:
 *
 *  - reject() — surfaces where the byte would forge stream structure and no
 *    faithful in-band escape exists: unified-diff headers, patch member
 *    anchors, PlantUML labels (its grammar carries no quote escape). It
 *    fails loud at report-build time with a named diagnostic, and the
 *    whole surface refuses: the ScriptKindApplyRefusal posture — a partial
 *    artifact set masquerading as the complete one is the misfeed class.
 *  - substitute() — formats that carry label text (Graphviz quoted strings,
 *    Prometheus label values): the unescapable residue becomes one visible
 *    replacement character, never a silent whole-value drop.
 *
 * Doctrine alignment: this is the same byte-class discipline the
 * TimeseriesReporter git-ref guard family introduced (e00c85f7 — control
 * bytes rejected wholesale at the boundary, never laundered). This class is
 * the central venue; consumers (output-S19 terminal scrub, -S20 label
 * reuse, -S22 shared helper, -S35) build on it instead of forking a second
 * sanitizer.
 *
 * The forge-byte arms are exactly `\r \n \0 \x1b`: tabs and spaces are
 * legal filename bytes and stay untouched. The display arms are wider:
 * the visible-control arm ({@see self::visibleControlBytes()}) renders
 * the rest of C0+DEL in octal and marks the C1 band — the codepoints
 * U+0080–U+009F, carried either as raw stray bytes or as the well-formed
 * UTF-8 pair `\xc2\x80`–`\xc2\x9f` — as `<U+00XX>` markers
 * (php-dup-finder-engine-014: a raw 0x9B is CSI, ESC-and-`[` fused into
 * one byte, and it drives the display surface exactly as hard as the
 * ESC the forge arm substitutes). Alongside those sits the
 * invisible-format arm ({@see self::markInvisibleFormatting()}): the Cf
 * class is NOT a control byte, so the forge sweeps cannot see it, yet a
 * bidi override or zero-width character changes what a rendered name
 * SAYS while hiding itself (php-dup-finder-once-144). Its policy home is
 * the sugar-core Sanitize oracle — this venue delegates, never forks.
 */
final class ControlText
{
    /** The four stream-forging / terminal-driving bytes (one string char each). */
    public const FORGE_BYTES = "\0\n\r\x1b";

    /** Visible marker substituted for a byte a quoted format cannot faithfully carry. */
    public const SUBSTITUTE = "\u{FFFD}";

    /** @var array<int,string> ord => human byte name used in diagnostics */
    private const NAMES = [
        0x00 => 'NUL byte (0x00)',
        0x0A => 'newline (0x0A)',
        0x0D => 'carriage return (0x0D)',
        0x1B => 'escape byte (0x1B)',
    ];

    /** @var array<string,string> forge byte => printable hex stand-in for messages */
    private const HEX = [
        "\0"  => '\x00',
        "\n"  => '\x0A',
        "\r"  => '\x0D',
        "\x1b" => '\x1B',
    ];

    /**
     * Single-pass C1-band screen for {@see self::visibleControlBytes()}
     * (php-dup-finder-engine-014), in either spelling of the bytes:
     *
     *  - `\xc2([\x80-\x9f])` — U+0080–U+009F in canonical UTF-8. The
     *    0xC2 lead can never itself be a continuation byte (only
     *    0x80–0xBF continue), so the pair is unambiguous wherever it
     *    starts to match.
     *  - the three well-formed multibyte limbs — consumed and returned
     *    untouched. THIS is the wall that stops the raw arm shredding
     *    legitimate names: 0x80–0x9F are ordinary UTF-8 CONTINUATION
     *    bytes (`À` is C3 80, the euro sign is E2 82 AC, the whole
     *    Cyrillic range rides them).
     *  - `([\x80-\x9f])` — a C1 byte no valid lead claimed: stray
     *    control traffic (CSI 0x9B, the introducer the finding names).
     *
     * Deliberately NO `/u` modifier, in the fail-closed spirit of
     * {@see self::containsInvisibleFormatting()}: on malformed input the
     * sweep must still answer, and an unclaimable high byte becoming a
     * marker is the safe direction. The marker grammar is the Cf oracle's
     * own `<U+XXXX>` shape, so one visible vocabulary covers both bands.
     */
    private const C1_PATTERN =
        '/\xc2([\x80-\x9f])'
        . '|[\xc2-\xdf][\x80-\xbf]'
        . '|[\xe0-\xef][\x80-\xbf]{2}'
        . '|[\xf0-\xf4][\x80-\xbf]{3}'
        . '|([\x80-\x9f])/';

    /**
     * First forging control byte in $text, or null when the text is safe to
     * embed in any line-oriented or quoted report stream.
     */
    public static function firstForgeByte(string $text): ?int
    {
        $index = strcspn($text, self::FORGE_BYTES);
        return $index < strlen($text) ? ord($text[$index]) : null;
    }

    public static function containsForgeBytes(string $text): bool
    {
        return self::firstForgeByte($text) !== null;
    }

    public static function forgeByteName(int $byte): string
    {
        return self::NAMES[$byte] ?? sprintf('control byte (0x%02X)', $byte);
    }

    /**
     * Reject arm: throw the named diagnostic when $text carries a forging
     * control byte. $surface names the emitting class, $what names the
     * embedded field (e.g. 'member file path'), so the message alone tells
     * an operator which value to fix.
     *
     * @throws \RuntimeException naming surface, field, byte and visible text
     */
    public static function reject(string $text, string $surface, string $what): void
    {
        $byte = self::firstForgeByte($text);
        if ($byte === null) {
            return;
        }
        throw new \RuntimeException(sprintf(
            'phpdup: %s refused to embed %s containing a %s: %s — such a value forges stream lines in the '
            . 'generated artifact (patch/diff header, label closure, exposition line). Rename the file or exclude the path.',
            $surface,
            $what,
            self::forgeByteName($byte),
            self::visible($text),
        ));
    }

    /**
     * Scrub arm: replace every forging byte with one visible replacement
     * character. For quoted-label formats that have no faithful escape for
     * the byte; the label stays on its line and the audit reading never
     * sees forged structure. Clean text passes through byte-identical.
     */
    public static function substitute(string $text): string
    {
        return strtr($text, array_fill_keys(str_split(self::FORGE_BYTES), self::SUBSTITUTE));
    }

    /** Render forging bytes as printable hex stand-ins for messages. */
    public static function visible(string $text): string
    {
        return strtr($text, self::HEX);
    }

    /**
     * Invisible-format arm (php-dup-finder-once-144): render the Cf-class
     * characters — bidi overrides/embeddings/isolates (U+202A–U+202E,
     * U+2066–U+2069), zero-width space/joiners, word joiner, BOM — as
     * visible `<U+XXXX>` markers.
     *
     * None of these is a control byte, so the forge sweeps above cannot
     * see them, yet each changes what a name SAYS without showing itself:
     * U+202E (RIGHT-TO-LEFT OVERRIDE) makes a terminal paint the rest of
     * the run reversed — the "Trojan Source" row that reads differently
     * from what it is — and a zero-width space makes two different names
     * look identical. A display surface must reject them visibly, exactly
     * as it renders a raw ESC as a marker instead of letting it drive.
     *
     * This is a delegation, not a second category list: the policy is
     * sugar-core's {@see Sanitize::markInvisibleFormatting()} — the
     * reference oracle — with its two tiers intact (the always-marked
     * overrides have no honest job in tool output; the conditional joiner
     * tier keeps a ZWJ inside a family emoji or Indic/Persian spelling
     * alive, and marks it in the spoofing position after ASCII). phpdup
     * consumers call THIS door — the shared home (once-061 law) — so the
     * bidi gate stays one auditable seam, never a re-forked regex.
     */
    public static function markInvisibleFormatting(string $text): string
    {
        return Sanitize::markInvisibleFormatting($text);
    }

    /**
     * Cheap byte-level gate for {@see self::markInvisibleFormatting()}:
     * could this text carry a codepoint the oracle would mark?
     *
     * Byte-oriented, no `/u`, for the same fail-closed reason the oracle
     * gives for its own PUA sweep: a malformed sequence must not turn the
     * check into a no-op. For well-formed input the class is the exact
     * union of the oracle's two tiers — U+061C (D8 9C), U+200B–U+200F
     * (E2 80 8B–8F), U+202A–U+202E (E2 80 AA–AE), U+2060 (E2 81 A0),
     * U+2066–U+2069 (E2 81 A6–A9), U+FEFF (EF BB BF) — noting the two
     * U+20xx blocks differ in the SECOND byte (0x80 below U+2040, 0x81
     * above), the encode-by-hand trap this pin exists to keep honest.
     * Only malformed input can over-answer YES (the mark pass then runs
     * over clean text and returns it unchanged — the safe direction);
     * a false negative for well-formed text is arithmetically excluded,
     * and tests/Unit/Util/ControlTextTest.php re-derives the whole set
     * from the oracle's own map to keep it that way.
     */
    public static function containsInvisibleFormatting(string $text): bool
    {
        return preg_match(
            '/\xE2\x80[\x8B-\x8F\xAA-\xAE]|\xE2\x81[\xA0\xA6-\xA9]|\xEF\xBB\xBF|\xD8\x9C/',
            $text,
        ) === 1;
    }

    /**
     * Octal-visible arm (shell-S10 / php-dup-finder-shell-045): the
     * FileScanner::scrubControl() semantics hoisted to this shared home —
     * every C0 control byte and DEL shown in addcslashes escaped form
     * (mnemonic `\a` for BEL, `\177` for DEL, octal `\001`-style for the
     * rest), every other byte passed through untouched (printable ASCII
     * and UTF-8 multibyte sequences alike).
     *
     * Since php-dup-finder-engine-014 the arm also sweeps the C1 band:
     * the raw bytes 0x80–0x9F and their UTF-8 spellings `\xc2\x80`–
     * `\xc2\x9f` (codepoints U+0080–U+009F) render as `<U+00XX>`
     * markers. A raw 0x9B is CSI — ESC and `[` fused into a single byte
     * — and before this sweep a crafted Latin-1 file name reached the
     * console carrying a live introducer the forge sweep (ESC only), the
     * addcslashes arm (C0+DEL only) and the Cf oracle (U+0080+ is not Cf)
     * each in turn waved through: the screen surface is C0 in 8-bit
     * clothing. Well-formed multibyte text is NEVER collateral here — the
     * 0x80–0x9F bytes inside 2/3/4-byte UTF-8 sequences (the euro sign,
     * every Cyrillic name) are continuation bytes, consumed intact by
     * the guard limbs of {@see self::C1_PATTERN} before the raw arm can
     * touch them.
     *
     * Deliberately WIDER than {@see self::FORGE_BYTES}: inside
     * {@see self::displayable()} the four forge bytes have already become
     * {@see self::SUBSTITUTE} by the time this arm runs; this arm exists
     * for the rest of the class. The BEL that closes an OSC title-hijack
     * survives a forge-only sweep — and a lone BEL still drives the
     * terminal — while TAB, which the note-channel seed also escapes,
     * keeps an echoed name from reflowing a status line.
     */
    public static function visibleControlBytes(string $text): string
    {
        $swept = preg_replace_callback(
            self::C1_PATTERN,
            static fn(array $m): string => match (true) {
                ($m[1] ?? '') !== '' => sprintf('<U+%04X>', ord($m[1])),
                ($m[2] ?? '') !== '' => sprintf('<U+%04X>', ord($m[2])),
                default => $m[0],
            },
            addcslashes($text, "\x00..\x1F\x7F"),
        );
        if ($swept === null) {
            // A sanitizer that answered with the UNSCRUBBED text on a PCRE
            // internal error would launder the finding back in; fail loud
            // like every other door in this class instead.
            throw new \RuntimeException('phpdup: ControlText C1 sweep failed: ' . preg_last_error_msg());
        }
        return $swept;
    }

    /**
     * The display sweep between raw bytes and a console sink (shell-S10 /
     * php-dup-finder-shell-045, widened by the engine-014 C1 arm):
     * substitute the forge bytes, show the rest of the C0+DEL class in
     * octal and mark the C1 band `<U+00XX>`, then mark the invisible-
     * format characters — every crafted byte of filesystem or argv text
     * arrives as VISIBLE text, never as a live terminal drive (the ESC
     * ]0;…BEL title-hijack, its raw-0x9B CSI twin, NUL, and U+202E the
     * finding names).
     *
     * The call-site contract is ONE composition:
     * `Markup::escape(ControlText::displayable($bytes))` — the display
     * arms inside, the formatter escape LAST at the sink. Composition
     * order, adjudicated (the reverse order fails twice over):
     *
     *  - markInvisibleFormatting emits `<U+XXXX>` markers, which contain
     *    the formatter's OWN significant character. Only an escape running
     *    after the sweep wraps that `<` into `\<`; escaping first and
     *    marking after would hand the formatter live markup minted BY the
     *    sanitizer — the scrubber itself becomes the injection.
     *  - OutputFormatter::escape's trailing-backslash limb deliberately
     *    emits raw NUL padding (the formatter restores it to `\` after
     *    tag parsing). Any substitute-class arm running AFTER escape would
     *    treat that contract-NUL as a forge byte and replace it, silently
     *    killing the round-trip guarantee the whole markup choke stands on.
     *  - It is also the order the program already ruled at its one
     *    both-arms venue: CliReporter::scrub() substitutes first and
     *    escapes last ("escaping LAST means the substitute output is never
     *    re-escaped"). displayable() is that venue's inner half, widened
     *    to the full control class and the Cf tier, so every future sink
     *    gets both arms from one door instead of re-deriving them.
     */
    public static function displayable(string $bytes): string
    {
        return self::markInvisibleFormatting(
            self::visibleControlBytes(self::substitute($bytes)),
        );
    }
}
