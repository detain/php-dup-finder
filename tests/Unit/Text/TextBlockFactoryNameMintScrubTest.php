<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Refactor\SignatureBuilder;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextBlockFactory;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRun;
use Phpdup\Text\TextToken;
use Phpdup\Util\ControlText;

/**
 * roster-S62 (fixes php-dup-finder-roster-064): the NAME-MINT door scrub.
 *
 * S61 pinned the fold door (the run stream feeding canonical/hash/bag);
 * this suite pins the OTHER publication leg of the same factory:
 * `name: basename($run->file())` must mint SCRUBBED — the basename
 * through {@see ControlText::substitute()} (the venue's FORGE_BYTES arm,
 * the chosen posture over a `text-run-N` placeholder, reasoned in the
 * class docblock). Filesystem-controlled bytes must not enter the tree's
 * public Block data at source; the consumer scrubs (ViewState's display
 * arm, CliReporter's label scrub) stay exactly where they are as SECOND
 * layers — defense in depth, not the cure.
 *
 * The fold stream of every run minted here is plain 'x y' — clean — so
 * these arms isolate the name leg from the S61 legs entirely.
 *
 * Mutation proof: deleting the substitute wrapper on the name-mint line
 * reddens EXACTLY 15 arms (measured): both provider methods over the six
 * forged basenames, the value-twin fusion arm, the signature-route
 * "prints substituted" arm (without the door the two raw members diverge
 * AT the forge byte — shared identity silently lost — and the published
 * names carry live escapes to every label consumer), and the name pin of
 * the `\x1b[3` control arm; its signature leg stays byte-identical
 * either way. The clean/é-CJK, marker-idempotence, BEL and file-stays-
 * raw arms are byte-hold controls that stay green under the mutation —
 * they exist to prove the door erases ONLY the venue's four bytes and
 * nothing more.
 */
final class TextBlockFactoryNameMintScrubTest extends TestCase
{
    /** Marker the venue substitutes for every forge byte. */
    private const MARK = "\u{FFFD}";

    private function factory(): TextBlockFactory
    {
        return new TextBlockFactory(new NgramFingerprint(), new SubtreeHasher());
    }

    /**
     * Mint a run AT A GIVEN PATH with a fixed clean two-token stream —
     * the name (the file's basename through the door) is the sole
     * variable of these pins.
     */
    private function runAt(string $file): TextRun
    {
        $profile = LangProfiles::profileFor($file);
        $this->assertNotNull($profile, 'probe paths keep a known extension');
        $tokens = [
            new TextToken(TextToken::KIND_PUNCT, 'x', 1, 0, 1, 'x'),
            new TextToken(TextToken::KIND_PUNCT, 'y', 1, 1, 2, 'y'),
        ];
        return new TextRun(new TextFileTokens($file, $profile, $tokens), 0, 2, 1, 1);
    }

    /**
     * Forged basenames, each riding a .js extension the profile door
     * admits, plus the finding's ESC family shape. Expected names are
     * re-derived as LITERALS here (not by calling substitute()) so the
     * provider itself is an independent witness of the posture.
     *
     * @return array<string, array{0: string, 1: string}> crafted path => expected minted name
     */
    public static function forgeNameProvider(): array
    {
        return [
            'ESC family the finding names'  => ["/tmp/\x1b[3.js", self::MARK . '[3.js'],
            'lone ESC before extension'     => ["/tmp/dir/\x1b.js", self::MARK . '.js'],
            'NUL splice inside basename'    => ["/tmp/p\x00q.js", 'p' . self::MARK . 'q.js'],
            'LF forged label'               => ["/tmp/a\nb.js", 'a' . self::MARK . 'b.js'],
            'CRLF forged pair'              => ["/tmp/x\r\ny.js", 'x' . self::MARK . self::MARK . 'y.js'],
            'ESC OSC hijack basename'       => ["/tmp/\x1b]0;owned.js", self::MARK . ']0;owned.js'],
            // The scrub covers the BASENAME only: a forged DIRECTORY leg
            // never leaks into the name, and a clean basename rides the
            // door byte-identical even when its path is hostile.
            'forged dir leg, clean basename' => ["/\x1b/evil/notify.js", 'notify.js'],
        ];
    }

    #[DataProvider('forgeNameProvider')]
    public function testForgeBytesNeverSurviveTheNameMint(string $file, string $expectedName): void
    {
        $name = $this->factory()->fromRun($this->runAt($file))->name;
        $this->assertSame($expectedName, $name);
        $this->assertStringNotContainsString("\x1b", $name);
        $this->assertStringNotContainsString("\x00", $name);
        $this->assertStringNotContainsString("\n", $name);
        $this->assertStringNotContainsString("\r", $name);
        $this->assertFalse(ControlText::containsForgeBytes($name));
    }

    #[DataProvider('forgeNameProvider')]
    public function testNameMintIsExactlySubstitutedBasename(string $file, string $expectedName): void
    {
        // The venue formula as the door's published contract: the name
        // equals substitute(basename(path)) for every shape — hostile or
        // not — so a future widening or narrowing of either arm fails.
        $name = $this->factory()->fromRun($this->runAt($file))->name;
        $this->assertSame(ControlText::substitute(basename($file)), $name);
        $this->assertSame($expectedName, $name);
    }

    public function testCleanAndMultibyteBasenamesRideByteIdentical(): void
    {
        // Positive controls the finding demands: the door touches FORGE
        // BYTES ONLY. A clean name, an accented name and a CJK name are
        // text data and cross untouched — é is not U+FFFD.
        foreach (['/tmp/plain.js', '/tmp/café.js', '/tmp/检查数据.js', '/tmp/Ω-delta.js'] as $file) {
            $name = $this->factory()->fromRun($this->runAt($file))->name;
            $this->assertSame(basename($file), $name);
            $this->assertStringNotContainsString(self::MARK, $name);
        }
    }

    public function testBelRidesPerDocumentedBoundary(): void
    {
        // BEL (0x07) is not one of the venue's four bytes: the tokenizer
        // byte-class gate and the display arms own it upstream/downstream
        // — this door invents no second roster (the S61 vocabulary pin,
        // re-voiced for the name leg so the scope cannot silently widen).
        $name = $this->factory()->fromRun($this->runAt("/tmp/\x07ring.js"))->name;
        $this->assertSame("\x07ring.js", $name);
    }

    public function testAlreadyMarkerFormIsIdempotent(): void
    {
        $name = $this->factory()->fromRun($this->runAt('/tmp/a' . self::MARK . 'b.js'))->name;
        $this->assertSame('a' . self::MARK . 'b.js', $name);
    }

    public function testFileFieldStaysRawByDesign(): void
    {
        // The other half of the posture: $block->file is NOT scrubbed —
        // the disk re-readers (HtmlReporter::loadSources → SourceTextStore)
        // key on the real path. Pinned so a future "just scrub it all"
        // regression is visible.
        $file  = "/\x1b/evil/notify.js";
        $block = $this->factory()->fromRun($this->runAt($file));
        $this->assertSame($file, $block->file);
        $this->assertSame('notify.js', $block->name);
    }

    public function testControlByteValueTwinsFuseAndPlacementStaysDistinct(): void
    {
        // The door erases byte CLASSES, never structure: two hostile
        // names differing only in WHICH forge byte sits at one position
        // mint the same scrubbed name (the venue's all-mark-to-one
        // stance), while different placements inside the basename must
        // not collapse.
        $a = $this->factory()->fromRun($this->runAt('/x/p' . "\x1b" . 'q.js'))->name;
        $b = $this->factory()->fromRun($this->runAt('/y/p' . "\x00" . 'q.js'))->name;
        $c = $this->factory()->fromRun($this->runAt('/z/pq' . "\x00" . '.js'))->name;
        $this->assertSame($a, $b, 'value twins fuse at the name door');
        $this->assertSame('p' . self::MARK . 'q.js', $a);
        $this->assertNotSame($a, $c, 'placement is structure — never erased');
    }

    public function testSignatureRoutePrintsTheSubstitutedName(): void
    {
        // The acceptance probe, SignatureBuilder route. Pre-fix the two
        // raw member names diverge AT their forge bytes (ESC vs NUL), so
        // the shared hostile position is lost from the suggestion
        // ('function notify(): mixed') while the published names still
        // carried live escapes to every label consumer. Post-fix the
        // door mints both as `notify<U+FFFD>…`, the prefix fuses on the
        // marker — U+FFFD is a legal PHP label byte, so the suggestion
        // survives the output-S23 guard VISIBLE: substituted, never a
        // live escape, never silent identity loss.
        $members = [
            $this->factory()->fromRun($this->runAt('/tmp/notify' . "\x1b" . 'x.js')),
            $this->factory()->fromRun($this->runAt('/tmp/notify' . "\x00" . 'y.js')),
        ];
        $cluster = new Cluster('roster-s62', $members, 0.9, false);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertSame('function notify' . self::MARK . '(): mixed', $cluster->signature);
        $this->assertStringNotContainsString("\x1b", $cluster->signature);
        $this->assertStringNotContainsString("\x00", $cluster->signature);
    }

    public function testTheEscFindingsShapeStillNeverEmitsALiveEscape(): void
    {
        // Byte-hold control for the finding's literal probe family: the
        // `\x1b[3` basename mints `[`-broken after substitution, which
        // the compilability guard honestly refuses to a fallback — the
        // guard's jurisdiction stands; what this door cures is that the
        // NAME itself (and every label consumer reading it) is already
        // forge-free. Identical signature pre- and post-fix on purpose.
        $members = [$this->factory()->fromRun($this->runAt('/tmp/' . "\x1b" . '[3.js'))];
        $cluster = new Cluster('roster-s62-control', $members, 0.9, false);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertSame('function extractedFunction(): mixed', $cluster->signature);
        $this->assertStringNotContainsString("\x1b", $cluster->signature);
        $this->assertSame(self::MARK . '[3.js', $members[0]->name);
    }
}
