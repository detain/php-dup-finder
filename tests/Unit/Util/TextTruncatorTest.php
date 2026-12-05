<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\TextTruncator;

/**
 * output-023 venue promotion: the cap body JsonReporter,
 * EvidencePackBuilder and AuditMdReporter each forked privately.
 *
 * The fork suffix policies are INTENTIONAL and stay at the call sites
 * (marker sentence, trailing newline, or silence) — this venue owns only
 * the shared body: line budget, byte budget, and the UTF-8-complete cut
 * that the historic plain `substr` lacked.
 */
final class TextTruncatorTest extends TestCase
{
    /** Verbatim marker from the two JSON-evidence forks (U+2026 ellipses). */
    private const MARKER = '# … truncated: showing %d of %d lines, %d of %d bytes …';

    public function testWithinBothBudgetsReturnsInputVerbatim(): void
    {
        $text = "alpha\nbeta\ngamma\n";
        [$body, $truncated] = TextTruncator::cap($text, 3, strlen($text));

        self::assertSame($text, $body, 'trailing newlines are content — untouched when nothing is cut');
        self::assertFalse($truncated);
    }

    public function testExactlyAtBudgetsIsNotTruncated(): void
    {
        $text = "one\ntwo";
        [$body, $truncated] = TextTruncator::cap($text, 2, 7);

        self::assertSame($text, $body);
        self::assertFalse($truncated);
    }

    public function testLineBudgetDropsWholeLinesAndReportsCut(): void
    {
        $text = "a\nb\nc\nd\ne";
        [$body, $truncated] = TextTruncator::cap($text, 2, 10_000);

        self::assertSame("a\nb", $body, 'no marker, no trailing newline — suffix policy is the venue\'s');
        self::assertTrue($truncated);
    }

    public function testByteBudgetCutsAsciiByteIdenticallyToSubstr(): void
    {
        // Every golden fixture is ASCII: the promoted venue must be
        // byte-identical to the historic `substr` there (acceptance 3).
        $line = str_repeat('x', 40);
        [$body, $truncated] = TextTruncator::cap($line, 1, 10);

        self::assertSame(substr($line, 0, 10), $body);
        self::assertTrue($truncated);
    }

    /** @return array<string,array{string,int,int}> */
    public static function midCodepointProvider(): array
    {
        return [
            // 1-byte ASCII side, cut 1 byte into a 2-byte codepoint.
            'two-byte lead severed'   => ["aaaa\u{00E9}bbbbb", 5, 4],
            'two-byte trail severed'  => ["aaaa\u{00E9}bbbbb", 6, 6],
            // 3-byte euro (idx2..4): cut on either continuation byte
            // backs off PAST the whole codepoint, never into it.
            'euro at first trail'     => ["ab\u{20AC}cd", 3, 2],
            'euro at second trail'    => ["ab\u{20AC}cd", 4, 2],
            // 4-byte emoji (idx1..5): same law for all three trails.
            'emoji mid-flight'        => ["a\u{1F600}b", 2, 1],
            'emoji deeper'            => ["a\u{1F600}b", 3, 1],
            'emoji last trail'        => ["a\u{1F600}b", 4, 1],
        ];
    }

    /**
     * Acceptance 1: a byte cut landing inside a multi-byte codepoint
     * backs off to the last COMPLETE character — never a dangling lead
     * byte, for any codepoint width on either side of the cut.
     *
     * @dataProvider midCodepointProvider
     */
    public function testMidCodepointCutBacksOffToCompleteCharacter(string $text, int $maxBytes, int $expectedBytes): void
    {
        [$body, $truncated] = TextTruncator::cap($text, PHP_INT_MAX, $maxBytes);

        self::assertTrue($truncated);
        self::assertSame(substr($text, 0, $expectedBytes), $body);
        self::assertNotFalse(mb_check_encoding($body, 'UTF-8'), 'truncated body stays valid UTF-8');
    }

    public function testCompleteCodepointExactlyAtCeilingIsKept(): void
    {
        // Cut position sits on a lead byte, so the preceding codepoint is
        // complete and NOTHING backs off (no over-trimming).
        $text = "ab\u{00E9}cd"; // bytes: a b C3 A9 c d
        [$body, $truncated] = TextTruncator::cap($text, PHP_INT_MAX, 4);

        self::assertTrue($truncated);
        self::assertSame("ab\u{00E9}", $body);
    }

    public function testGarbageContinuationBytesBackOffToo(): void
    {
        // Lone continuation bytes (invalid UTF-8 input) are never kept
        // dangling across the cut either. The conservative rule cannot
        // tell an orphan trail from a real one without rescanning, so it
        // backs off the whole run: ASCII survives up to the last
        // unambiguous codepoint boundary.
        [$body, $truncated] = TextTruncator::cap("ab\xA9\xA9cd", PHP_INT_MAX, 3);

        self::assertTrue($truncated);
        self::assertSame('a', $body);
    }

    public function testCapWithMarkerSharesTheJsonEvidenceSentence(): void
    {
        $text = "line1\nline2\nline3\nline4";
        [$body, $truncated] = TextTruncator::capWithMarker($text, 2, 10_000);
        $shown = "line1\nline2";

        self::assertTrue($truncated);
        self::assertSame(
            $shown . "\n" . sprintf(self::MARKER, 2, 4, strlen($shown), strlen($text)),
            $body,
            'marker on its own line, no trailing newline (JsonReporter shape)',
        );
    }

    public function testCapWithMarkerCountsResidualLinesAfterByteCut(): void
    {
        // Historic fork math: shownLines is counted from the body AFTER
        // the byte trim (a byte-cut line without its \n still counts as a
        // shown line) — preserved verbatim.
        $text = "aaaaa\nbbbbb\nccccc";
        [$body, $truncated] = TextTruncator::capWithMarker($text, 2, 8);

        self::assertTrue($truncated);
        self::assertSame(
            "aaaaa\nbb" . "\n" . sprintf(self::MARKER, 2, 3, 8, strlen($text)),
            $body,
        );
    }

    public function testCapWithMarkerLeavesUntouchedTextAlone(): void
    {
        $text = "small\n";
        [$body, $truncated] = TextTruncator::capWithMarker($text, 5, 100);

        self::assertFalse($truncated);
        self::assertSame($text, $body, 'no marker, no newline — the false path returns the input itself');
    }

    public function testCallSiteSuffixPoliciesAreComposable(): void
    {
        // The three venues differ ONLY by composition, pin it so a future
        // edit cannot "homogenize" the intentional drift away:
        //  AuditMd shape      -> bare body + "\n"
        //  EvidencePack shape  -> marker body + "\n"
        //  JsonReporter shape  -> marker body, no newline
        $text = "a\nb\nc";

        [$bare, $trunc] = TextTruncator::cap($text, 2, 10_000);
        self::assertTrue($trunc);
        self::assertSame("a\nb\n", $bare . "\n");

        [$marked, $trunc2] = TextTruncator::capWithMarker($text, 2, 10_000);
        self::assertTrue($trunc2);
        self::assertStringEndsWith('bytes …', $marked, 'marker closes the body');
        self::assertStringEndsNotWith("\n", $marked, 'Json shape never ends with a newline — the evidence fork adds its own');
    }
}
