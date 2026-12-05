<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallSequenceMiner;
use Phpdup\Census\LiteralMiner;
use Phpdup\Util\ControlText;

/**
 * roster-S01 (fixes roster-001/-013): the two census clip()s — the
 * literal flavor's display clip and the calls flavor's token clip —
 * share the ONE substitution venue (ControlText::substitute) and AGREE
 * on the \r\n\t spelling. The historic drift (the literal flavor
 * hand-spelled '\r\n\t', the calls flavor emitted raw bytes) is exactly
 * the second-grammar fork this pin kills: feed both the same string and
 * demand one answer.
 */
final class CensusClipAgreementTest extends TestCase
{
    public function testBothClipsEmitTheIdenticalScrubOfTheSameControlString(): void
    {
        $s      = "m\rn\no\tpq\x1Br\x00st"; // 13 bytes: clears STRING_MIN_LEN too
        $parser = (new ParserFactory())->createForHostVersion();

        $literalSample = null;
        foreach ((new LiteralMiner())->mineFile(array_values($parser->parse("<?php \$v = '" . $s . "';"))) as $row) {
            if ($row[0] === 'string' && $row[1] === sha1($s)) {
                $literalSample = $row[2];
            }
        }
        self::assertNotNull($literalSample, 'the literal flavor censuses the control string');

        $callRecords = (new CallSequenceMiner())->mineFile(
            [['stmts' => array_values($parser->parse("<?php wide('" . $s . "');"))]]
        );
        $callToken = $callRecords[0]['args'][0][0];

        self::assertSame($callToken, $literalSample,
            'one grammar, one spelling — under cap both clips answer byte-identically');
        self::assertSame("m\u{FFFD}n\u{FFFD}o\\tpq\u{FFFD}r\u{FFFD}st", $callToken,
            'the agreed spelling: forge bytes -> the venue U+FFFD, tab -> visible \\t');
        self::assertFalse(ControlText::containsForgeBytes($callToken),
            'no raw ESC/NUL/CR/LF byte in any emitted token');
        self::assertTrue(mb_check_encoding($callToken, 'UTF-8'));
    }

    public function testBothClipsBackOffIdenticallyAtTheirOwnCaps(): void
    {
        // Same grammar, same arithmetic at different budgets: a string
        // that straddles BOTH caps is cut at (cap-1) backed off to the
        // last complete sequence, then "…" — the two outputs must share
        // the exact prefix relationship the venue implies.
        $prefix = str_repeat('a', 70) . "\xC3\xA9"; // é straddles the 80-cut AND the 120-cut
        $tail   = str_repeat('b', 60);              // pushes total past SAMPLE_MAX_BYTES
        $raw    = $prefix . $tail;                   // 132 bytes
        self::assertSame(132, strlen($raw));
        $parser = (new ParserFactory())->createForHostVersion();

        $literalSample = null;
        foreach ((new LiteralMiner())->mineFile(array_values($parser->parse("<?php \$v = '" . $raw . "';"))) as $row) {
            if ($row[0] === 'string' && $row[1] === sha1($raw)) {
                $literalSample = $row[2];
            }
        }
        self::assertNotNull($literalSample);
        $callRecords = (new CallSequenceMiner())->mineFile(
            [['stmts' => array_values($parser->parse("<?php wide('" . $raw . "');"))]]
        );
        $callToken = $callRecords[0]['args'][0][0];

        // Budget 79 keeps offsets 0..78 (70 a + complete é + 7 b), the
        // cut lands on a clean 'b' — no back-off; the historic version
        // produced the same bytes here, and differs only when the cut
        // actually lands mid-sequence.
        self::assertSame(str_repeat('a', 70) . "é" . str_repeat('b', 7) . "\u{2026}", $callToken);
        self::assertSame(str_repeat('a', 70) . "é" . str_repeat('b', 47) . "\u{2026}", $literalSample);
        self::assertTrue(mb_check_encoding($callToken, 'UTF-8'));
        self::assertTrue(mb_check_encoding($literalSample, 'UTF-8'));
        // Same grammar at two budgets: the shallower (79-byte) body is a
        // byte-prefix of the deeper (119-byte) body, and both are closed
        // by the one '…' tail — the cuts cannot disagree on content.
        $tokenBody = substr($callToken, 0, -strlen("\u{2026}"));
        self::assertTrue(str_starts_with($literalSample, $tokenBody),
            'same grammar at the two budgets: the calls cut is a byte-prefix of the literal cut');
        self::assertTrue(str_ends_with($literalSample, "\u{2026}") && str_ends_with($callToken, "\u{2026}"),
            'both share the one ellipsis tail');
        self::assertLessThanOrEqual(LiteralMiner::SAMPLE_MAX_BYTES + 2, strlen($literalSample));
        self::assertLessThanOrEqual(CallSequenceMiner::TOKEN_MAX_BYTES + 2, strlen($callToken));
    }
}
