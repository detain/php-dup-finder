<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PhpParser\Node\Stmt\InlineHTML;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextBlockFactory;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRun;
use Phpdup\Text\TextTokenizer;
use Phpdup\Text\TextToken;
use Phpdup\Util\ControlText;

/**
 * roster-S61 (fixes php-dup-finder-roster-011): the FACTORY DOOR scrub.
 *
 * The tokenizer already erases forge bytes at its own mint (roster-063,
 * the fold doctrine); what this suite pins is the DOOR the Block is
 * published through: a DIRECTLY-INJECTED TextFileTokens stream (the
 * injector threat model — bypassed or regressed tokenizer) must still
 * never mint a Block whose fold representation carries NUL/LF/CR/ESC.
 * The scrub is exactly {@see ControlText::substitute()} — the venue's
 * FORGE_BYTES arm, no invented vocabulary. BEL and the invisible-format
 * Cf class (U+202E) are deliberately OUTSIDE this door (tokenizer
 * byte-class gate + once-144 display arm own them); the arms below pin
 * those pass-throughs honestly rather than pretending coverage.
 *
 * Mutation proof: deleting the array_map(substitute) call in
 * TextBlockFactory::fromRun reddens the forge-byte provider arms (raw
 * 0x00/0x0A/0x0D/0x1B ride the canonical value), the one-scrubbed-stream
 * arms and the twin-equality arm; the é/CJK, marker-idempotence,
 * Cf-pass-through and tokenizer-byte-hold arms are byte-hold controls
 * that stay green either way — they exist to prove the door erases ONLY
 * the venue's four bytes and no more.
 */
final class TextBlockFactoryMintScrubTest extends TestCase
{
    /** Marker the venue substitutes for every forge byte. */
    private const MARK = "\u{FFFD}";

    private function factory(): TextBlockFactory
    {
        return new TextBlockFactory(new NgramFingerprint(), new SubtreeHasher());
    }

    /**
     * Mint a run whose blanked stream is SUPPLIED VERBATIM (token objects
     * with text===blanked===the crafted string) — deliberately bypassing
     * TextTokenizer's gate so the pins exercise the factory door alone.
     *
     * @param list<string> $blanked
     */
    private function injectedRun(array $blanked, string $file = '/tmp/injected.js'): TextRun
    {
        $profile = LangProfiles::profileFor($file);
        $this->assertNotNull($profile);
        $tokens = [];
        foreach ($blanked as $i => $value) {
            $tokens[] = new TextToken(TextToken::KIND_PUNCT, $value, 1, $i, $i + 1, $value);
        }
        $source = new TextFileTokens($file, $profile, $tokens);
        return new TextRun($source, 0, count($blanked), 1, 1);
    }

    /** The canonical fold value of a minted block (the published payload). */
    private function foldOf(TextRun $run): string
    {
        $block = $this->factory()->fromRun($run);
        $fold  = ((array) $block->canonical)['value'] ?? null;
        $this->assertIsString($fold);
        return $fold;
    }

    /**
     * Each forge byte, solo and embedded, plus the ESC-ansi-sequence
     * shape the finding names.
     *
     * @return array<string, array{0: list<string>, 1: string}> injected stream => expected fold
     */
    public static function forgeStreamProvider(): array
    {
        return [
            'lone NUL'         => [["\x00"], self::MARK],
            'lone LF'          => [["\n"], self::MARK],
            'lone CR'          => [["\r"], self::MARK],
            'lone ESC'         => [["\x1b"], self::MARK],
            'ESC inside word'  => [['a', "\x1bb", 'c'], 'a ' . self::MARK . 'b c'],
            'CRLF forged line' => [["}\r\nfunction evil(){"], '}' . self::MARK . self::MARK . 'function evil(){'],
            'NUL splice'       => [['id', "\x00", 'extra'], 'id ' . self::MARK . ' extra'],
            'ESC OSC sequence' => [["\x1b]0;owned"], self::MARK . ']0;owned'],
        ];
    }

    #[DataProvider('forgeStreamProvider')]
    public function testForgeBytesNeverSurviveTheFactoryDoor(array $blanked, string $expectedFold): void
    {
        $fold = $this->foldOf($this->injectedRun($blanked));
        $this->assertSame($expectedFold, $fold);
        $this->assertStringNotContainsString("\x1b", $fold);
        $this->assertStringNotContainsString("\x00", $fold);
        $this->assertStringNotContainsString("\n", $fold);
        $this->assertStringNotContainsString("\r", $fold);
    }

    public function testForgedStreamStaysScrubbedAcrossEveryBlockField(): void
    {
        // The door scrubs ONE stream that fold, hash and bag all derive
        // from — scrubbing only the joined fold would desync the bag.
        $run   = $this->injectedRun(['guard', "x\x1by", 'end']);
        $block = $this->factory()->fromRun($run);
        $clean = ['guard', 'x' . self::MARK . 'y', 'end'];

        $this->assertSame(implode(' ', $clean), ((array) $block->canonical)['value']);
        $this->assertSame(
            (new SubtreeHasher())->hash(new InlineHTML(implode(' ', $clean))),
            $block->structuralHash,
            'the hash reads the scrubbed stream',
        );
        $this->assertSame(
            (new NgramFingerprint())->fingerprintTokens($clean),
            $block->ngramBag,
            'the bag reads the scrubbed stream',
        );
        $this->assertFalse(ControlText::containsForgeBytes(((array) $block->canonical)['value']));
    }

    public function testControlByteValueTwinsFoldEqualAndPlacementStaysDistinct(): void
    {
        // The door erases byte CLASSES, never structure: two injected
        // streams differing only in the forge-byte VALUE fuse at the door
        // (all mark to one venue marker — the roster-063 twin stance),
        // while moving the byte INSIDE the token text changes the stream
        // shape and must NOT fuse (the scrub never over-collapses).
        $a = $this->factory()->fromRun($this->injectedRun(['p', "q\x1br", 's']));
        $b = $this->factory()->fromRun($this->injectedRun(['p', "q\x00r", 's']));
        $c = $this->factory()->fromRun($this->injectedRun(['p', "qr\x00", 's']));

        $this->assertSame(((array) $a->canonical)['value'], ((array) $b->canonical)['value']);
        $this->assertSame($a->structuralHash, $b->structuralHash);
        $this->assertSame($a->ngramBag, $b->ngramBag);
        $this->assertNotSame($a->structuralHash, $c->structuralHash, 'placement is structure — never erased');
        $this->assertSame("p q\u{FFFD}r s", ((array) $a->canonical)['value']);
    }

    public function testWellFormedUtf8RidesByteIdentical(): void
    {
        // The falsification arm the finding demands: é/CJK are TEXT DATA,
        // not forge bytes — they must cross the door untouched.
        $fold = $this->foldOf($this->injectedRun(['café', '检查数据', 'Ω-δ']));
        $this->assertSame("café 检查数据 Ω-δ", $fold);
        $this->assertStringNotContainsString(self::MARK, $fold);
    }

    public function testInvisibleFormatCfRidesPerDocumentedBoundary(): void
    {
        // U+202E (Cf) is a well-formed character: the fold doctrine keeps
        // it, the display arm (ControlText::markInvisibleFormatting /
        // once-144) is the policing venue. Pinned as PASS-THROUGH so the
        // door's honest scope can never silently widen.
        $fold = $this->foldOf($this->injectedRun(["pre\u{202E}post"]));
        $this->assertSame("pre\u{202E}post", $fold);
    }

    public function testBelRidesPerDocumentedBoundary(): void
    {
        // BEL (0x07) is not a forge byte: the tokenizer's byte-class gate
        // erases it upstream; the venue arm used here never invents a
        // second roster. Pinned as PASS-THROUGH (the door's vocabulary is
        // FORGE_BYTES exactly).
        $fold = $this->foldOf($this->injectedRun(["\x1b]0;owned\x07"]));
        $this->assertSame(self::MARK . ']0;owned' . "\x07", $fold);
    }

    public function testAlreadyMarkerFormIsIdempotent(): void
    {
        $fold = $this->foldOf($this->injectedRun(['a' . self::MARK . 'b', self::MARK]));
        $this->assertSame('a' . self::MARK . 'b ' . self::MARK, $fold);
    }

    public function testTokenizerMintedStreamsAreByteHeldThroughTheDoor(): void
    {
        // Zero-drift guard for every real pipeline run: whatever the
        // tokenizer mints is already forge-free, so the door is the
        // identity — the fold equals the plain space-join of the stream
        // (the golden corpora ride this arm byte-for-byte).
        $profile = LangProfiles::profileFor('twin.js');
        $this->assertNotNull($profile);
        $tokens = TextTokenizer::tokenize(
            "checkout run( item1, \"sku-1\x1b\x00\u{202E}\" );\nsummary post( item2, 'sku-2' );\n"
            . "invoice clear( item3 );\nledger check( item4 );\n",
            $profile,
        );
        $source = new TextFileTokens('/tmp/twin.js', $profile, $tokens);
        $run    = new TextRun($source, 0, count($source->blanked()), 1, 4);

        $fold   = $this->foldOf($run);
        $direct = implode(' ', $run->blankedTokens());
        $this->assertSame($direct, $fold, 'substitute is identity on gated streams');
        $this->assertFalse(ControlText::containsForgeBytes($direct));
    }
}
