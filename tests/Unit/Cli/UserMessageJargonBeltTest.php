<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;

/**
 * E-51 (once-031): the user-facing error/help voice carries no build jargon.
 *
 * Shape, not text, decides what counts as user-facing: a string literal is a
 * USER MESSAGE when it sits in the argument list of a print venue
 * (writeln/write/sprintf/printf), a console-structure venue
 * (addOption/addArgument/setDescription/setHelp), or a thrown exception's
 * constructor. Docblocks, comments and array payload values are exempt BY
 * SHAPE — internal vocabulary stays exact there.
 *
 * The covered family is the jargon roster of finding once-031: door,
 * "gate tripped", "gate passed", posture, armed, "leg for",
 * "headless judgment", "write window". "tier" is deliberately NOT covered
 * (documented option surface: --lsh-tier / --ir-threshold wording).
 *
 * Every surviving hit must be cleared by an ALLOW_LIST entry; every entry
 * must clear at least one LIVE hit (an uncleared hit reddens the walk, a
 * stale entry reddens the liveness arm — the belt cannot rot silently).
 *
 * RIDER-B (E-51 R-3 extension) widens the shape net threefold over every
 * file under src/: the writeErr wire writer and addLoadNote config-note
 * sinks join the venue roster, and literals inside the body of any
 * `*Notice()`-named method are collected — the serve/parallel notices
 * return their user text from exactly those legs, which the pure venue
 * walk never saw. The exemption law is unchanged: docblocks and comments
 * stay internal vocabulary by shape.
 */
final class UserMessageJargonBeltTest extends TestCase
{
    /** Venue names matched case-insensitively (method names arrive as T_STRING). */
    private const PRINT_VENUES = ['writeln', 'write', 'sprintf', 'printf', 'addoption', 'addargument', 'setdescription', 'sethelp', 'writeerr', 'addloadnote'];

    /**
     * Covered-family word id => regex. Public by rider J design: the
     * stderr-voice roster loop in CommandStderrVoiceTest screens the spoken
     * refusals with this exact word set — one authority, no forked copy.
     *
     * @var array<string,string>
     */
    public const COVERED = [
        'door' => '/\bdoor\b/i',
        'gate-tripped' => '/\bgate tripped\b/i',
        'gate-passed' => '/\bgate passed\b/i',
        'posture' => '/\bpostures?\b/i',
        'armed' => '/\barmed\b/i',
        'leg-for' => '/\bleg for\b/i',
        'headless-judgment' => '/headless judgment/i',
        'write-window' => '/write window/i',
    ];

    /**
     * Files under the belt: every PHP file under src/ (RIDER-B widened the
     * net from the three E-51 locked user-voice surfaces to the whole
     * source tree — the print-venue shape test is cheap and the widened
     * net is what keeps new jargon out, not just new jargon in Command).
     *
     * @return list<string> repo-root-relative paths, sorted for determinism
     */
    private static function beltFiles(): array
    {
        $root = self::repoRoot() . '/src';
        $files = [];
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($walk as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = 'src/' . str_replace('\\', '/', ltrim(substr($entry->getPathname(), strlen($root)), '/'));
            }
        }
        sort($files);
        self::assertNotEmpty($files, 'the belt must see the src/ tree');
        return $files;
    }

    /**
     * Approved siblings — each carries one dated line of rationale and the
     * roster pointer; rewording them awaits an owner voice ruling. Public by
     * rider J design: CommandStderrVoiceTest clears spoken refusals against
     * these same needles (the --fail-on-impact/--max-clusters gate seats ride
     * the two gate-tripped entries).
     *
     * @var list<array{file:string, word:string, needle:string, why:string}>
     */
    public const ALLOW_LIST = [
        [
            'file' => 'src/Cli/Command.php',
            'word' => 'door',
            'needle' => 'pair-admission door',
            'why' => '--ml-pair-allow-private admission-lane wording predates the voice law [E-51/SIBLINGS roster 2026-12-24]',
        ],
        [
            'file' => 'src/Cli/Command.php',
            'word' => 'armed',
            'needle' => 'real apply armed (--dry-run=false)',
            'why' => 'apply announce line; owner deferred the two announce twins [E-51/SIBLINGS roster 2026-12-24]',
        ],
        [
            'file' => 'src/Cli/Command.php',
            'word' => 'posture',
            'needle' => 'dry-run apply posture (--dry-run default)',
            'why' => 'preview announce twin of the armed line above [E-51/SIBLINGS roster 2026-12-24]',
        ],
        [
            'file' => 'src/Cli/Command.php',
            'word' => 'gate-tripped',
            'needle' => '--fail-on-impact gate tripped',
            'why' => 'CI-gate refusal family named verbatim in docs/CI.md rulings [E-51/SIBLINGS roster 2026-12-24]',
        ],
        [
            'file' => 'src/Cli/Command.php',
            'word' => 'gate-tripped',
            'needle' => '--max-clusters gate tripped',
            'why' => 'twin of the fail-on-impact refusal above [E-51/SIBLINGS roster 2026-12-24]',
        ],
        [
            'file' => 'src/Cli/Command.php',
            'word' => 'gate-passed',
            'needle' => 'baseline gate passed',
            'why' => 'baseline acceptance notice; sh-19 voice family pins sit nearby and stay untouched [E-51/SIBLINGS roster 2026-12-24]',
        ],
        [
            'file' => 'src/Census/HelperAdoption.php',
            'word' => 'armed',
            'needle' => 'requires the armed idiom census',
            'why' => 'dev-facing wiring-bug guard naming the armIdioms()/armHelpers() API itself — never a printed user message [RIDER-B dev-surface 2026-12-26]',
        ],
    ];

    public function testPrintedUserMessagesCarryNoUnclearedJargon(): void
    {
        $offenders = [];
        foreach (self::collectPrintedHits() as $hit) {
            $cleared = false;
            foreach (self::ALLOW_LIST as $entry) {
                if ($entry['file'] === $hit['file']
                    && $entry['word'] === $hit['word']
                    && str_contains($hit['literal'], $entry['needle'])) {
                    $cleared = true;
                    break;
                }
            }
            if (!$cleared) {
                $offenders[] = sprintf('%s:%d [%s] %s', $hit['file'], $hit['line'], $hit['word'], $hit['literal']);
            }
        }
        self::assertSame([], $offenders, 'user-facing print/help strings must not carry build jargon (E-51; clear an intentional survivor via ALLOW_LIST with a dated rationale)');
    }

    public function testAllowListEntriesStayLive(): void
    {
        $hits = self::collectPrintedHits();
        foreach (self::ALLOW_LIST as $entry) {
            $live = 0;
            foreach ($hits as $hit) {
                if ($hit['file'] === $entry['file']
                    && $hit['word'] === $entry['word']
                    && str_contains($hit['literal'], $entry['needle'])) {
                    $live++;
                }
            }
            self::assertGreaterThanOrEqual(
                1,
                $live,
                'allow-list entry went stale — the jargon it cleared is gone, so drop the entry: ' . $entry['needle']
            );
        }
    }

    public function testDocblockVocabularyIsExemptByShape(): void
    {
        // The exemption must be EXERCISED, not vacuous: internal vocabulary
        // still lives in comments/docblocks of the same files (verified here
        // as raw occurrences of covered words), while the token walk — which
        // only ever sees string literals in venue argument lists — never
        // reports them.
        $hits = self::collectPrintedHits();
        $rawTotal = 0;
        foreach (self::beltFiles() as $file) {
            $source = file_get_contents(self::repoRoot() . '/' . $file);
            self::assertIsString($source, $file . ' must exist for the belt');
            foreach (self::COVERED as $rx) {
                $count = preg_match_all($rx, (string) $source);
                self::assertIsInt($count);
                $rawTotal += $count;
            }
        }
        self::assertGreaterThan(
            count($hits),
            $rawTotal,
            'docblock/comment occurrences of the covered family must still exist while the printed walk stays narrow (exemption exercised)'
        );

        // Concrete counter-example of the exemption: Command.php's internal
        // profile-key docblock still spells "no leg for"; the reworded print
        // string no longer does, and the walk reports no leg-for hit.
        $commandSource = (string) file_get_contents(self::repoRoot() . '/src/Cli/Command.php');
        self::assertMatchesRegularExpression('/no leg for/', $commandSource, 'the internal docblock phrase stays (exemption not deletion)');
        foreach ($hits as $hit) {
            self::assertNotSame('leg-for', $hit['word'], 'the printed surface must carry no leg-for survivor');
        }
    }

    /**
     * Every covered-family literal inside a venue argument range of the belt files.
     *
     * @return list<array{file:string, line:int, word:string, literal:string}>
     */
    private static function collectPrintedHits(): array
    {
        $hits = [];
        foreach (self::beltFiles() as $file) {
            $path = self::repoRoot() . '/' . $file;
            $source = file_get_contents($path);
            self::assertIsString($source, $path . ' must exist for the belt');
            $tokens = token_get_all((string) $source);
            $ranges = self::argumentRanges($tokens);
            foreach ($tokens as $idx => $t) {
                if (!is_array($t) || ($t[0] !== T_CONSTANT_ENCAPSED_STRING && $t[0] !== T_ENCAPSED_AND_WHITESPACE)) {
                    continue;
                }
                foreach ($ranges as [$open, $end]) {
                    if ($idx > $open && $idx < $end) {
                        foreach (self::COVERED as $word => $rx) {
                            if (preg_match($rx, $t[1]) === 1) {
                                $hits[] = ['file' => $file, 'line' => $t[2], 'word' => $word, 'literal' => $t[1]];
                            }
                        }
                        break;
                    }
                }
            }
        }
        return $hits;
    }

    /**
     * [openParenIdx, closeParenIdx) ranges for every venue call and every
     * `throw new X(...)` constructor argument list in the token stream.
     *
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     * @return list<array{0:int,1:int}>
     */
    private static function argumentRanges(array $tokens): array
    {
        $ranges = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                continue;
            }
            if ($t[0] === T_FUNCTION) {
                // RIDER-B (E-51 R-3): the body of any *Notice()-named method IS
                // a user-voice venue — the serve/parallel notices compose their
                // printed strings in return legs this argument walk never saw.
                $body = self::noticeBodyRange($tokens, $i, $n);
                if ($body !== null) {
                    $ranges[] = $body;
                }
                continue;
            }
            $isVenue = $t[0] === T_STRING && in_array(strtolower($t[1]), self::PRINT_VENUES, true);
            $isThrow = $t[0] === T_THROW;
            if (!$isVenue && !$isThrow) {
                continue;
            }
            $j = $i + 1;
            $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
            while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true)) {
                $j++;
            }
            if ($j >= $n) {
                continue;
            }
            if ($isThrow) {
                // throw new <Class> '(' ... ')' — walk past `new <Class parts>`
                if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_NEW) {
                    continue;
                }
                $j++;
                $nameish = [T_WHITESPACE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY];
                while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], $nameish, true)) {
                    $j++;
                }
            }
            if (!is_string($tokens[$j]) || $tokens[$j] !== '(') {
                continue;
            }
            $open = $j;
            $depth = 0;
            $end = $open;
            for ($k = $open; $k < $n; $k++) {
                if ($tokens[$k] === '(') {
                    $depth++;
                } elseif ($tokens[$k] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $k;
                        break;
                    }
                }
            }
            $ranges[] = [$open, $end];
        }
        return $ranges;
    }

    /**
     * [openBraceIdx, closeBraceIdx) for the body of a method whose name ends
     * in 'Notice' (declaration at $tokens[$i] === T_FUNCTION), or null when
     * this function is not such a declaration or carries no brace body
     * (interface stubs end at ';'). Anonymous closures are never claimed.
     *
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:int}|null
     */
    private static function noticeBodyRange(array $tokens, int $i, int $n): ?array
    {
        $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true)) {
            $j++;
        }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING
            || !str_ends_with(strtolower($tokens[$j][1]), 'notice')) {
            return null;
        }
        // Skip the parameter parenthesis group, then claim the brace body.
        $p = $j + 1;
        while ($p < $n && is_array($tokens[$p]) && in_array($tokens[$p][0], $skip, true)) {
            $p++;
        }
        if ($p >= $n || !is_string($tokens[$p]) || $tokens[$p] !== '(') {
            return null;
        }
        $depth = 0;
        $afterParams = $p;
        for ($k = $p; $k < $n; $k++) {
            if ($tokens[$k] === '(') {
                $depth++;
            } elseif ($tokens[$k] === ')') {
                $depth--;
                if ($depth === 0) {
                    $afterParams = $k + 1;
                    break;
                }
            }
        }
        $b = $afterParams;
        // Between the closed parameter list and the body brace sits the
        // return type (`: string`) or, for interface stubs, a `;` — walk
        // to the first real brace and claim it; a `;` means no body.
        while ($b < $n) {
            if (is_string($tokens[$b]) && $tokens[$b] === '{') {
                break;
            }
            if (is_string($tokens[$b]) && $tokens[$b] === ';') {
                return null;
            }
            $b++;
        }
        if ($b >= $n) {
            return null;
        }
        $depth = 0;
        for ($k = $b; $k < $n; $k++) {
            if ($tokens[$k] === '{') {
                $depth++;
            } elseif ($tokens[$k] === '}') {
                $depth--;
                if ($depth === 0) {
                    return [$b, $k];
                }
            }
        }
        return null;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
