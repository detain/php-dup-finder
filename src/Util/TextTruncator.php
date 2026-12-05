<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * Line/byte capping of embedded source text for report venues
 * (php-dup-finder-output-023).
 *
 * Three reporters (JsonReporter, EvidencePackBuilder, AuditMdReporter)
 * carried byte-for-byte private forks of one cap loop. The forks had
 * already drifted in their suffix policy (honest marker or silence,
 * trailing newline or not) — a drift class in its own right — but the
 * shared body carried a real bug: the byte ceiling was applied with a
 * plain `substr`, which can sever a multi-byte UTF-8 codepoint and emit
 * a dangling lead byte into JSON/markdown evidence text.
 *
 * This is the promotion venue. The body of the cap is single-sourced
 * here with UTF-8-complete trimming; each venue keeps its own suffix
 * policy at its own call site, because those differences are INTENTIONAL:
 *
 *  - JsonReporter / EvidencePackBuilder: marker sentence (verbatim the
 *    idiom they already shared), appended without a trailing newline /
 *    with one respectively;
 *  - AuditMdReporter: no marker at all — the fenced markdown lead line
 *    already carries the ", truncated" note (its own visible venue), so
 *    a second in-body banner would double-flag; it appends its newline.
 *
 * {@see self::capWithMarker()} exists so the two venues that DO share the
 * marker sentence share its exact bytes; {@see self::cap()} is the bare
 * body the no-marker venue composes from.
 *
 * UTF-8 completeness law: when the byte ceiling lands mid-codepoint the
 * cut backs off to the last COMPLETE character, never a severed one. The
 * back-off only ever removes bytes, so on pure-ASCII input (every golden
 * fixture) the trim is byte-identical to the historic `substr` — the fix
 * is invisible until the input is genuinely multi-byte.
 */
final class TextTruncator
{
    /**
     * Cap text to $maxLines lines AND $maxBytes bytes. Returns the capped
     * body with NO suffix policy applied — no marker, no trailing newline
     * addition — and whether anything was cut. When nothing is cut the
     * input is returned verbatim (trailing newlines and all).
     *
     * The line budget trims whole lines; the byte budget then trims the
     * joined remainder at a UTF-8-complete boundary (see class docblock).
     *
     * @return array{0:string,1:bool}
     */
    public static function cap(string $text, int $maxLines, int $maxBytes): array
    {
        $lines = explode("\n", rtrim($text, "\n"));
        if (count($lines) <= $maxLines && strlen($text) <= $maxBytes) {
            return [$text, false];
        }
        $joined = implode("\n", array_slice($lines, 0, $maxLines));

        return [self::trimToBytes($joined, $maxBytes), true];
    }

    /**
     * cap() plus the honest marker sentence (leading "\n…") when anything
     * was cut — the JSON-evidence venue idiom, single-sourced so the two
     * reporters that share it emit it from one voice. No trailing newline
     * is added; call sites that need one append it themselves.
     *
     * @return array{0:string,1:bool}
     */
    public static function capWithMarker(string $text, int $maxLines, int $maxBytes): array
    {
        [$body, $truncated] = self::cap($text, $maxLines, $maxBytes);
        if ($truncated) {
            $body .= "\n" . self::honestMarker($body, $text);
        }

        return [$body, $truncated];
    }

    /**
     * The honest-marker sentence: counts the shown body against the
     * original text, exactly as the JsonReporter/EvidencePackBuilder
     * forks worded it (the ellipsis characters are U+2026, not "...").
     */
    private static function honestMarker(string $shownBody, string $original): string
    {
        $totalLines = substr_count(rtrim($original, "\n"), "\n") + 1;
        $shownLines = substr_count($shownBody, "\n") + 1;

        return sprintf(
            '# … truncated: showing %d of %d lines, %d of %d bytes …',
            $shownLines,
            $totalLines,
            strlen($shownBody),
            strlen($original),
        );
    }

    /**
     * Byte ceiling cut at the last UTF-8-complete boundary: a plain
     * substr would sever a multi-byte character whenever the offset
     * lands on one of its continuation bytes (0x80..0xBF), leaking a
     * dangling lead byte into the report. Backing off while the byte at
     * the cut is a continuation byte restores the boundary; on ASCII the
     * loop never moves and the result equals substr byte-for-byte.
     */
    private static function trimToBytes(string $text, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        while ($maxBytes > 0 && (ord($text[$maxBytes]) & 0xC0) === 0x80) {
            $maxBytes--;
        }

        return substr($text, 0, $maxBytes);
    }
}
