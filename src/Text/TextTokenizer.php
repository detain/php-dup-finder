<?php
declare(strict_types=1);

namespace Phpdup\Text;

use Phpdup\Util\ControlText;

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
 *
 * Fold doctrine (roster-063, the mint gate on the punctuation arm of
 * tokenize()): the blanked stream IS the fold alphabet — TextBlockFactory
 * joins it with single spaces into the InlineHTML canonical — so this door
 * owns the fold's two invariants: control-free and valid UTF-8. The
 * DECIDED branch, per byte class (the finding demands the decision, and
 * the two arms differ downstream — legal punctuation keeps the skeleton
 * token, blanking erases it):
 *
 *  - a well-formed multi-byte character is ONE legal-punctuation token
 *    carrying its real bytes (strict RFC 3629 Appendix A partition:
 *    overlongs, surrogates and past-U+10FFFF are malformed, not
 *    characters). Such a character is text data, not garbage: collapsing
 *    é and ï to one placeholder would fold DISTINCT words equal — a
 *    manufactured clone the 'I'/'N'/'S' alphabet never promises outside
 *    its declared classes — while keeping the sequence whole makes the
 *    split defect structurally impossible: a token has no interior
 *    boundary for a space-join to cut.
 *  - C0, DEL and C1 bytes, and every non-well-formed high byte (lone
 *    continuations, refused leads, truncated sequences), are erased AT
 *    MINT to one shared visible marker — ControlText::SUBSTITUTE (U+FFFD),
 *    the venue's own substitution character, not a forked second. Garbage
 *    has no byte identity worth keeping: the shared marker is exactly what
 *    makes two files differing only in control-byte VALUE or PLACEMENT
 *    fold equal — the twin equality this fix pins — where per-byte
 *    distinction (a hex stand-in, say) would keep folding them apart.
 *  - printable ASCII (0x21-0x7E) rides verbatim: every ASCII fold is
 *    byte-for-byte untouched by this gate.
 *
 * Totality: the gate is exhaustive ord arithmetic — the whitespace arm
 * ({@see isWhitespaceByte}, the scanner's own vocabulary) drops LF/CR/TAB/
 * VT/FF before the door, and the Appendix A rows partition the remaining
 * 256 ords into sequence / placeholder / printable, each byte answering
 * exactly one row. Two disclosed edges: a well-formed ENCODED C1 code
 * point (C2 80–C2 9F) is a UTF-8 character whose bytes complete a legal
 * sequence, so it rides as legal punctuation — the byte-class rule the
 * finding names is about raw bytes, and invisible-format policing is
 * ControlText's once-144 display arm, not the fold alphabet; and a genuine
 * U+FFFD in a file is fold-indistinguishable from an erased byte — both
 * read "here was garbling", exactly as every UTF-8 decoder resolves it.
 * The string/backtick/regex arms need no gate of their own: they blank the
 * whole literal to 'S' and comments drop whole, so no other arm can emit a
 * raw control punct token either — pinned, with controls and split chars
 * planted inside each literal family, in tests/Unit/Text/TextFoldMintTest.
 *
 * Constant doctrine (roster-067, landed as roster-S60): the scanner's
 * per-byte work is bounded by three guards, all provably semantics-free
 * — the comment probes run only when $c leads a declared sequence (the
 * per-profile first-character table), the identifier preg is entered
 * only on its own opener class [A-Za-z_$], and string bodies are cut by
 * strcspn straight to the next byte that can close, escape or break the
 * line. Lex meaning still belongs to the comment/regex/fold doctrines
 * above alone; every token stream they produce rides byte-for-byte,
 * pinned across the shipped profile families (plus an empty-profile
 * control) in tests/Unit/Text/TextTokenizerStreamsTest.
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

        // roster-S60 (fixes roster-067): the per-profile FIRST-CHARACTER
        // table — every byte that can lead a declared comment sequence.
        // A comment probe is an anchored substr at $i, so it cannot match
        // unless $src[$i] leads one of the sequences; for any other byte
        // BOTH probe loops are skipped outright. Semantics are identical
        // (the guard sits BEFORE the probes, not inside them — the
        // roster-057 '#' word-boundary rule, the unguarded '/'-family
        // match and the roster-058 arms all see exactly what they saw
        // before); what moves is the per-byte constant: punctuation-dense
        // input used to pay 2+ heap substr calls per byte even under an
        // empty profile (measured 39% tax).
        $commentOpeners = [];
        foreach ($profile->lineComments as $seq) {
            if ($seq !== '') {
                $commentOpeners[$seq[0]] = true;
            }
        }
        foreach ($profile->blockComments as $pair) {
            if ($pair[0] !== '') {
                $commentOpeners[$pair[0][0]] = true;
            }
        }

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
            // roster-S60 guard: byte cannot lead any declared sequence —
            // no probe can fire, skip both comment loops (see above).
            if (isset($commentOpeners[$c])) {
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
            }

            // identifier / keyword ----------------------------------------
            // roster-S60 first-byte pre-check: the anchored class opens
            // with EXACTLY [A-Za-z_$], so for any other byte the preg
            // cannot match at $i — skipping the call is provably
            // equivalent, and the per-byte preg entry on digit/punct-
            // dense streams (the finding's backtrack tax) is gone.
            if ((($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || $c === '$')
                && preg_match('/[A-Za-z_$][A-Za-z0-9_$]*/A', $src, $m, 0, $i) === 1
            ) {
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
                // roster-S60 (fixes roster-067): the body is cut with
                // strcspn — a run of bytes that can neither close the
                // literal, escape, nor break the line is consumed in one
                // C call (the finding's 49× class); the single offending
                // char it stops on is handled exactly as the old per-byte
                // loop handled it: an escape consumes its pair (bumping
                // the line on an escaped \n), the quote closes, and a bare
                // \n ends a ' or " at its line while a backtick carries on.
                // A lone trailing backslash consumes its byte and stays
                // unterminated, as before. No newline is ever inside a
                // skipped run — \n is itself a stop char, so the line
                // count cannot drift.
                $stops = $c . '\\' . "\n";
                while ($i < $len) {
                    $i += strcspn($src, $stops, $i);
                    if ($i >= $len) {
                        break;
                    }
                    if ($src[$i] === '\\') {
                        if ($i + 1 >= $len) {
                            $i++; // lone trailing backslash: consumed, unterminated
                            break;
                        }
                        if ($src[$i + 1] === "\n") {
                            $line++;
                        }
                        $i += 2;
                        continue;
                    }
                    if ($src[$i] === $c) {
                        $i++;
                        break;
                    }
                    // here: the \n stop — unterminated ' " ends at its
                    // line; the \n itself is the next scanner's
                    if ($c !== '`') {
                        break;
                    }
                    $line++;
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

            // punctuation / operators — the roster-063 MINT GATE (fold
            // doctrine, class docblock). The blanked stream IS the fold
            // alphabet, so nothing raw and unclassifiable leaves this
            // door: a well-formed UTF-8 character is ONE legal-punctuation
            // token (its bytes can no longer straddle a fold boundary);
            // printable ASCII rides verbatim, byte-for-byte as before; and
            // every other byte the whitespace arm has not already dropped
            // — C0 controls, DEL, C1, lone continuations, refused leads,
            // truncated sequences — is erased at mint to the shared
            // visible marker. The raw byte stays honest in ->text.
            $sequence = self::utf8SequenceLength($src, $i, $len);
            if ($sequence > 1) {
                $char     = substr($src, $i, $sequence);
                $tokens[] = new TextToken(TextToken::KIND_PUNCT, $char, $line, $i, $i + $sequence, $char);
                $i       += $sequence;
                continue;
            }
            if (ord($c) <= 0x1F || ord($c) === 0x7F || ord($c) >= 0x80) {
                $tokens[] = new TextToken(TextToken::KIND_PUNCT, $c, $line, $i, $i + 1, ControlText::SUBSTITUTE);
                $i++;
                continue;
            }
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
     * Length (2, 3 or 4) of the well-formed UTF-8 sequence opening at $i,
     * under the strict RFC 3629 Appendix A partition — E0's overlong cut,
     * ED's surrogate cut, F0's overlong cut and F4's past-U+10FFFF cut
     * included — or 0 when the byte at $i opens no such sequence: ASCII,
     * lone continuation, C1, the 0xC0/0xC1 and 0xF5-0xFF leads, and any
     * lead whose tail runs past EOF all answer 0. Totality is by
     * construction: the 13 Appendix A rows partition all 256 ords and
     * every ord answers exactly one row (the byte table in
     * tests/Unit/Text/TextFoldMintTest pins the whole census).
     */
    private static function utf8SequenceLength(string $src, int $i, int $len): int
    {
        $b = ord($src[$i]);

        if ($b >= 0xC2 && $b <= 0xDF) {
            return self::tailInRange($src, $i + 1, $len, 0x80, 0xBF) ? 2 : 0;
        }

        if ($b >= 0xE0 && $b <= 0xEF) {
            [$low, $high] = match ($b) {
                0xE0     => [0xA0, 0xBF], // overlongs are refused
                0xED     => [0x80, 0x9F], // surrogates are refused
                default  => [0x80, 0xBF],
            };
            return self::tailInRange($src, $i + 1, $len, $low, $high)
                && self::tailInRange($src, $i + 2, $len, 0x80, 0xBF) ? 3 : 0;
        }

        if ($b >= 0xF0 && $b <= 0xF4) {
            [$low, $high] = match ($b) {
                0xF0     => [0x90, 0xBF], // overlongs are refused
                0xF4     => [0x80, 0x8F], // past U+10FFFF is refused
                default  => [0x80, 0xBF],
            };
            return self::tailInRange($src, $i + 1, $len, $low, $high)
                && self::tailInRange($src, $i + 2, $len, 0x80, 0xBF)
                && self::tailInRange($src, $i + 3, $len, 0x80, 0xBF) ? 4 : 0;
        }

        return 0;
    }

    /** The byte at $offset exists and sits inside [ $low, $high ] — the range-shaped continuation test. */
    private static function tailInRange(string $src, int $offset, int $len, int $low, int $high): bool
    {
        if ($offset >= $len) {
            return false;
        }
        $b = ord($src[$offset]);
        return $b >= $low && $b <= $high;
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
