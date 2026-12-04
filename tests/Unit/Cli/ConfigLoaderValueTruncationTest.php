<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * Regression net for php-dup-finder-shell-032.
 *
 * ConfigLoader::describeValue() echoed an offending config value into the
 * validation error after a byte-cut at 40, so a multi-byte character
 * straddling that offset was sliced in half and the error line itself
 * carried an invalid UTF-8 sequence. The cut now counts UTF-8 codepoints:
 * mbstring when present (composer-declared), a /u-regex mirror without
 * it, and the legacy byte-cut only as the never-fatal last resort for
 * malformed input.
 */
final class ConfigLoaderValueTruncationTest extends TestCase
{
    /** Budget baked into describeValue(); kept in sync with the class under test. */
    private const MAX_CHARS = 40;

    private const ELLIPSIS = '…';

    /**
     * A value whose 40th BYTE lands mid-`日`: the pre-fix substr() emitted
     * the first byte of a three-byte sequence — the error line failed
     * mb_check_encoding(). Post-fix the 40-CODEPOINT head keeps every
     * character whole.
     */
    public function testStraddlingMultibyteCharIsNeverSplit(): void
    {
        $value = str_repeat('a', 39) . '日本語' . 'x'; // 49 bytes, 43 codepoints
        $message = $this->describeRejection($value);

        self::assertTrue(
            mb_check_encoding($message, 'UTF-8'),
            'error line must contain no split multi-byte sequence'
        );
        self::assertStringContainsString(
            "'" . str_repeat('a', 39) . '日' . self::ELLIPSIS . "'",
            $message
        );
        // The split artefact of the byte-cut: a lone 0xE6 lead byte.
        self::assertStringNotContainsString("\xE6'", $message);
    }

    /**
     * The acceptance fixture: 60 bytes but only 20 codepoints — under the
     * char budget the value passes through whole, WITHOUT the ellipsis the
     * old byte-length test added.
     */
    public function testMultibyteValueNearByteOffset40TruncatesCleanly(): void
    {
        $value = '日本語テキストが四十文字付近にまたがる値';
        $message = $this->describeRejection($value);

        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
        self::assertStringContainsString("'$value'", $message);
        self::assertStringNotContainsString(self::ELLIPSIS, $message);
    }

    public function testLongMultibyteValueCutsAtCodepointBudget(): void
    {
        $value = str_repeat('語', 50); // 150 bytes, 50 codepoints
        $message = $this->describeRejection($value);

        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
        self::assertStringContainsString(
            "'" . str_repeat('語', self::MAX_CHARS) . self::ELLIPSIS . "'",
            $message
        );
    }

    /**
     * Malformed bytes must never crash the loader (acceptance item 2):
     * the "\xff" tail falls through mbstring and the /u regex to the
     * legacy byte-cut, which still delivers a validation error.
     */
    public function testMalformedTailBeyondBudgetPassesThroughWithoutCrash(): void
    {
        $value = str_repeat('a', 45) . "\xff";
        $message = $this->describeRejection($value);

        self::assertStringContainsString('min_block_size must be an integer', $message);
        self::assertStringContainsString(
            "'" . str_repeat('a', self::MAX_CHARS) . self::ELLIPSIS . "'",
            $message
        );
    }

    /** A malformed value inside the byte budget is echoed untouched. */
    public function testMalformedTailWithinBudgetIsNotCut(): void
    {
        $value = 'hot' . "\xff" . 'bytes';
        $message = $this->describeRejection($value);

        self::assertStringContainsString("'$value'", $message);
        self::assertStringNotContainsString(self::ELLIPSIS, $message);
    }

    public function testAsciiBehaviourIsPreserved(): void
    {
        // 41 bytes -> first 40 plus the ellipsis; 40 bytes -> untouched.
        $cut = $this->describeRejection(str_repeat('b', self::MAX_CHARS + 1));
        self::assertStringContainsString(
            "'" . str_repeat('b', self::MAX_CHARS) . self::ELLIPSIS . "'",
            $cut
        );

        $whole = $this->describeRejection(str_repeat('c', self::MAX_CHARS));
        self::assertStringContainsString("'" . str_repeat('c', self::MAX_CHARS) . "'", $whole);
        self::assertStringNotContainsString(self::ELLIPSIS, $whole);
    }

    /** The float rejection arm shares describeValue() — same guarantee there. */
    public function testFloatRejectionLineIsAlsoSplitFree(): void
    {
        $value = str_repeat('a', 39) . '日本語文字列です';
        $message = $this->describeRejection($value, 'similarity_threshold');

        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
        self::assertStringContainsString('similarity_threshold must be a number', $message);
        self::assertStringContainsString(
            "'" . str_repeat('a', 39) . '日' . self::ELLIPSIS . "'",
            $message
        );
    }

    /**
     * Mirror-pin for the no-mbstring fallback: the /u regex head must agree
     * with mb_substr for valid UTF-8, and a malformed subject must make it
     * return false WITHOUT a raised warning (PHP 8 behaviour the never-
     * fatal claim rests on). failOnWarning=true in phpunit.xml turns any
     * stray warning here into a build failure.
     */
    public function testRegexFallbackMirrorsMbstringAndRefusesMalformedQuietly(): void
    {
        $valid = str_repeat('a', 39) . '日本語' . 'x';
        self::assertSame(1, preg_match('/\A(.{40})(.)/us', $valid, $m));
        self::assertSame(mb_substr($valid, 0, self::MAX_CHARS, 'UTF-8'), $m[1]);

        $short = '日本語テキストが四十文字付近にまたがる値'; // 20 codepoints: no 41st char
        self::assertSame(0, preg_match('/\A(.{40})(.)/us', $short, $m));

        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;
            return true;
        });
        $result = preg_match('/\A(.{40})(.)/us', str_repeat('a', 45) . "\xff", $m);
        restore_error_handler();

        self::assertFalse($warned, 'malformed subject must not raise a warning');
        self::assertFalse($result);
        self::assertSame(PREG_BAD_UTF8_ERROR, preg_last_error());
    }

    /**
     * Drives the private describeValue() through its public producer: a
     * non-numeric override string rejected by coerceNumerics().
     */
    private function describeRejection(string $value, string $key = 'min_block_size'): string
    {
        try {
            (new ConfigLoader())->load([], null, [$key => $value]);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        $this->fail("expected InvalidArgumentException for '$key' override");
    }
}
