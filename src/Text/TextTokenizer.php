<?php
declare(strict_types=1);

namespace Phpdup\Text;

/**
 * Item 7.1: the loose lexer of the native token tier.
 *
 * Deliberately NOT a parser — one flat scanner: line/block comments per
 * the profile are dropped (their content is never clone evidence in the
 * 7.1 contract), identifiers/numbers/strings are recognized for blanking,
 * and every other byte becomes a single-character punctuation token (the
 * structural skeleton). Nothing throws on malformed input; a truncated
 * string literal ends at its line, a truncated comment ends at EOF, and
 * an empty file simply lexes to nothing.
 *
 * The blanked stream this produces is the tier's comparison alphabet:
 * keywords keep their lower-cased spelling, identifiers collapse to 'I',
 * numbers to 'N', string bodies to 'S'. That is what makes
 * buy_license.js ≡ buy_license2.js: renamed declarations and re-valued
 * literals are invisible to the stream, while `function ( ) { return ; }`
 * shape is not.
 *
 * Comment doctrine (disclosed asymmetries, roster-057): a profile's line
 * comment runs to end-of-line and its bytes are never evidence — EXCEPT
 * that a '#' opener must sit at a word boundary: the byte before it, when
 * any, has to be whitespace, the same set the scanner consumes between
 * tokens. That is POSIX shell's own rule (a '#' comments only at a word
 * start, so `echo a#b`, `${x#pat}` and `$#` keep their line tails as code)
 * and it is YAML's spec rule too (a comment must be whitespace-separated
 * from other tokens), so real comments still drop while mid-word hashes
 * survive. The '/'-family openers keep their unguarded match; CSS is
 * unaffected because its comment door is a block pair whose sequence
 * starts with a slash — never a line '#' (hex colours like #fff sit in the
 * stream as data); twig's {# ... #} pair rides the block-comment arm.
 *
 * Regex doctrine (roster-058, profiles carrying regexLiteral — the JS
 * family): a '/' that lands where division CANNOT occur opens a regex
 * literal, lexed whole (escape-aware, `[...]` classes swallowing both
 * '/' and quotes) and blanked to 'S' like any other literal. The door is
 * the previous token: operators, openers, value-position keywords (return,
 * typeof, …) and start-of-input admit a regex; identifiers, numbers,
 * strings, regexes, closers and value-ending keywords admit only division
 * — and where a context could be read BOTH ways (`a / b`), DIVISION WINS:
 * the lexer never guesses regex against an operand-shaped predecessor.
 * The same previous-token law gates string ENTRY for ' and ": a quote that
 * sits after a completed value (`it's fine`) is prose, not an opener, so it
 * lexes as punctuation and the line tail survives instead of being erased
 * by an unterminated string. The string scan itself is untouched, and
 * every profile without the flag lexes byte-for-byte as before.
 */
final class TextTokenizer
{
    /**
     * @return list<TextToken> tokens in source order (never empty by accident —
     *                          empty input yields an empty list, honestly)
     */
    public static function tokenize(string $src, LangProfile $profile): array
    {
        $len = strlen($src);
        if ($len === 0) {
            return [];
        }

        $keywords = $profile->keywordSet();
        $tokens   = [];
        $i        = 0;
        $line     = 1;

        while ($i < $len) {
            $c = $src[$i];

            // whitespace -------------------------------------------------
            if ($c === "\n") {
                $line++;
                $i++;
                continue;
            }
            if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\x0B" || $c === "\x0C") {
                $i++;
                continue;
            }

            // comments ---------------------------------------------------
            $skipped = false;
            foreach ($profile->lineComments as $seq) {
                if (substr($src, $i, strlen($seq)) !== $seq) {
                    continue;
                }
                // roster-057: '#' openers fire at a word boundary only —
                // the preceding byte (when any) must be whitespace. This
                // is the guard on the '#' arm ONLY: '/'-family sequences
                // keep their unguarded match above (see the class
                // docblock's comment doctrine for shell/yaml/css/twig).
                if ($seq[0] === '#' && $i > 0 && !self::isWhitespaceByte($src[$i - 1])) {
                    continue;
                }
                $nl = strpos($src, "\n", $i);
                $i  = $nl === false ? $len : $nl; // the \n itself bumps the line next pass
                $skipped = true;
                break;
            }
            if ($skipped) {
                continue;
            }
            foreach ($profile->blockComments as [$open, $close]) {
                if (substr($src, $i, strlen($open)) === $open) {
                    $closePos = strpos($src, $close, $i + strlen($open));
                    $end      = $closePos === false ? $len : $closePos + strlen($close);
                    $line    += substr_count($src, "\n", $i, $end - $i);
                    $i        = $end;
                    $skipped  = true;
                    break;
                }
            }
            if ($skipped) {
                continue;
            }

            // identifier / keyword ----------------------------------------
            if (preg_match('/[A-Za-z_$][A-Za-z0-9_$]*/A', $src, $m, 0, $i) === 1) {
                $text  = $m[0];
                $start = $i;
                $i    += strlen($text);
                $lower = strtolower($text);
                $tokens[] = isset($keywords[$lower])
                    ? new TextToken(TextToken::KIND_KEYWORD, $text, $line, $start, $i, $lower)
                    : new TextToken(TextToken::KIND_IDENT, $text, $line, $start, $i, 'I');
                continue;
            }

            // number ------------------------------------------------------
            if (
                ($c >= '0' && $c <= '9' && preg_match('/[0-9][0-9a-zA-Z_.]*/A', $src, $m, 0, $i) === 1)
                || ($c === '.' && isset($src[$i + 1]) && $src[$i + 1] >= '0' && $src[$i + 1] <= '9'
                    && preg_match('/\.[0-9][0-9a-zA-Z_.]*/A', $src, $m, 0, $i) === 1)
            ) {
                $text  = $m[0];
                $start = $i;
                $i    += strlen($text);
                $tokens[] = new TextToken(TextToken::KIND_NUMBER, $text, $line, $start, $i, 'N');
                continue;
            }

            // string literal (quote-pair scan with backslash escapes) -----
            // roster-058: under a regexLiteral profile a ' or " that follows a
            // completed value cannot open a string (`it's fine` is prose), so
            // it falls through to punctuation and the line tail survives.
            // The scan body is untouched; backticks never gate (a tagged
            // template after an identifier is legitimate); and every profile
            // without the flag takes the door exactly as before.
            $opensString = match ($c) {
                "'", '"' => ! $profile->regexLiteral || self::atOperandStart($tokens),
                '`'      => $profile->backtick,
                default  => false,
            };
            if ($opensString) {
                $start     = $i;
                $startLine = $line;
                $i++;
                while ($i < $len) {
                    $d = $src[$i];
                    if ($d === '\\' && $i + 1 < $len) {
                        if ($src[$i + 1] === "\n") {
                            $line++;
                        }
                        $i += 2;
                        continue;
                    }
                    if ($d === $c) {
                        $i++;
                        break;
                    }
                    if ($d === "\n") {
                        if ($c !== '`') {
                            break; // unterminated ' " ends at its line; the \n is the next scanner's
                        }
                        $line++;
                        $i++;
                        continue;
                    }
                    $i++;
                }
                $tokens[] = new TextToken(TextToken::KIND_STRING, substr($src, $start, $i - $start), $startLine, $start, $i, 'S');
                continue;
            }

            // regex literal (roster-058, JS-family profiles only) ---------
            // '//' and '/*' were already consumed by the comment arms above,
            // so a '/' reaching here is a bare slash. It opens a literal only
            // where division cannot occur (previous-token law, see class
            // docblock); an attempt that never closes on its line is NOT a
            // regex — it stays punctuation, so no tail is ever erased.
            if ($c === '/' && $profile->regexLiteral && self::atRegexPosition($tokens)) {
                $regexEnd = self::scanRegexLiteral($src, $i, $len);
                if ($regexEnd !== null) {
                    $tokens[] = new TextToken(TextToken::KIND_REGEX, substr($src, $i, $regexEnd - $i), $line, $i, $regexEnd, 'S');
                    $i = $regexEnd;
                    continue;
                }
            }

            // punctuation / operators ---------------------------------------
            $tokens[] = new TextToken(TextToken::KIND_PUNCT, $c, $line, $i, $i + 1, $c);
            $i++;
        }

        return $tokens;
    }

    /** The scanner's whitespace vocabulary in byte form (the whitespace arm is the authority). */
    private static function isWhitespaceByte(string $byte): bool
    {
        return $byte === "\n" || $byte === ' ' || $byte === "\t"
            || $byte === "\r" || $byte === "\x0B" || $byte === "\x0C";
    }

    /**
     * Punctuations after which a '/' may open a regex (roster-058): the byte
     * is an operator or opener that cannot END an operand, so a following
     * '/' has nothing to divide. Everything absent here — ')' ']' '.', the
     * comma-less closers — defaults to division (the ambiguity rule).
     *
     * @var array<string, true>
     */
    private const REGEX_AFTER_PUNCT = [
        '(' => true, '[' => true, '{' => true, '}' => true, ',' => true, ':' => true,
        ';' => true, '=' => true, '!' => true, '?' => true, '&' => true, '|' => true,
        '^' => true, '~' => true, '+' => true, '-' => true, '*' => true, '%' => true,
        '<' => true, '>' => true,
    ];

    /**
     * Keywords after which a '/' may open a regex (roster-058): words that
     * demand an operand next. Value-ending keywords (this/true/…) are NOT
     * here — after them a '/' is division (or noise), never a literal.
     *
     * @var array<string, true>
     */
    private const REGEX_AFTER_KEYWORD = [
        'return' => true, 'typeof' => true, 'instanceof' => true, 'in' => true,
        'of' => true, 'new' => true, 'delete' => true, 'void' => true,
        'throw' => true, 'case' => true, 'do' => true, 'else' => true,
        'yield' => true, 'await' => true,
    ];

    /**
     * Keywords that ARE completed values (roster-058): after one of these a
     * ' or " is prose (an apostrophe in `it's`), never a string opener.
     *
     * @var array<string, true>
     */
    private const OPERAND_END_KEYWORD = [
        'this' => true, 'true' => true, 'false' => true, 'null' => true,
        'undefined' => true, 'super' => true,
    ];

    /**
     * Previous-token law for regex entry (roster-058): start of input, or an
     * operator/opener/value-demanding predecessor admits a literal; anything
     * operand-shaped before the slash is division. Ambiguous contexts
     * default to division — the lexer never guesses a regex against a value.
     *
     * @param list<TextToken> $tokens
     */
    private static function atRegexPosition(array $tokens): bool
    {
        $count = count($tokens);
        if ($count === 0) {
            return true;
        }
        $prev = $tokens[$count - 1];

        return match ($prev->kind) {
            TextToken::KIND_IDENT, TextToken::KIND_NUMBER, TextToken::KIND_STRING, TextToken::KIND_REGEX => false,
            TextToken::KIND_KEYWORD => isset(self::REGEX_AFTER_KEYWORD[$prev->blanked]),
            default => self::punctOpensRegex($prev, $count >= 2 ? $tokens[$count - 2] : null),
        };
    }

    /**
     * Punctuation leg of {@see atRegexPosition}, with the ++/-- carve-out:
     * `i++ / 2` divides an increment, it does not start a regex — a '+'/'-'
     * preceded by its own doubled self is a postfix op, not a plus door.
     */
    private static function punctOpensRegex(TextToken $last, ?TextToken $before): bool
    {
        if (($last->text === '+' || $last->text === '-')
            && $before !== null && $before->kind === TextToken::KIND_PUNCT && $before->text === $last->text
        ) {
            return false;
        }
        return isset(self::REGEX_AFTER_PUNCT[$last->text]);
    }

    /**
     * Previous-token law for string entry (roster-058): a quote opens a
     * string only at the start of an operand. Completed values — identifier,
     * number, string, regex, value-ending keyword — make the quote prose;
     * every punctuation position keeps the old door open (closers like ')'
     * can be followed by a legitimate indexed string `a[0]['k']`, and the
     * apostrophe-after-closer form those cases would cost is not real code).
     *
     * @param list<TextToken> $tokens
     */
    private static function atOperandStart(array $tokens): bool
    {
        if ($tokens === []) {
            return true;
        }
        $prev = $tokens[count($tokens) - 1];

        return match ($prev->kind) {
            TextToken::KIND_IDENT, TextToken::KIND_NUMBER, TextToken::KIND_STRING, TextToken::KIND_REGEX => false,
            TextToken::KIND_KEYWORD => ! isset(self::OPERAND_END_KEYWORD[$prev->blanked]),
            default => true,
        };
    }

    /**
     * Scan a regex literal starting at the '/' at $start (roster-058).
     * Escape-aware: a backslash swallows the next byte, so `/\/[/]` and the
     * class door `/[/]/` terminate exactly where ECMA says they must. Inside
     * `[...]` both '/' and quotes lose their power until the unescaped ']'
     * closes the class. The closing '/' takes its flag letters with it.
     * A literal that never closes — newline or EOF before the final '/' —
     * returns null so the caller keeps '/' as plain punctuation: this lexer
     * never erases a line tail for a failed guess.
     *
     * @return int|null byte offset one past the literal (flags consumed), or
     *                  null when the span is not a closed regex literal
     */
    private static function scanRegexLiteral(string $src, int $start, int $len): ?int
    {
        $i = $start + 1;
        while ($i < $len) {
            $c = $src[$i];
            if ($c === "\n") {
                return null;
            }
            if ($c === '\\') {
                if ($i + 1 >= $len || $src[$i + 1] === "\n") {
                    return null;
                }
                $i += 2;
                continue;
            }
            if ($c === '[') {
                $i++;
                if ($i < $len && $src[$i] === '^') {
                    $i++;
                }
                while ($i < $len) {
                    $d = $src[$i];
                    if ($d === "\n") {
                        return null;
                    }
                    if ($d === '\\') {
                        if ($i + 1 >= $len || $src[$i + 1] === "\n") {
                            return null;
                        }
                        $i += 2;
                        continue;
                    }
                    if ($d === ']') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                continue; // class closed (or ran to EOL/EOF — outer loop rejects)
            }
            if ($c === '/') {
                $i++;
                while ($i < $len && preg_match('/[A-Za-z]/A', $src, $m, 0, $i) === 1) {
                    $i++;
                }
                return $i;
            }
            $i++;
        }
        return null;
    }
}
