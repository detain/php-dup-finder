<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Style;

use PHPUnit\Framework\TestCase;

/**
 * Brace-posture belt (RIDER-A sh-14/R-3).
 *
 * The repo convention is PSR-12 exception-less on control braces: every
 * if/elseif/else/for/foreach/while/do body is braced (sh-14 swept the
 * CLI/parallel/persistence hot files; RIDER-A swept the repo-wide
 * remainder). This belt token-walks src/ and bin/ the same way the sh-14
 * audit tool did — greps cannot see a wrapped braceless body, comments
 * never fool a token walk — and pins the result to zero.
 *
 * Exempt class: alternative syntax (`if (): ... endif;` template legs).
 * Converting those changes the rendered template lines, so they are an
 * owner-decision class carried separately — but they are COUNTED here:
 * the roster below is the whole exemption surface, and any new alt-syntax
 * leg (in any file) fails the second belt.
 *
 * Live pin: the README's self-scan row carries a brace-character figure
 * for this same src/+bin surface. The third belt measures that figure at
 * runtime (raw character count over every surface file — the same rule
 * the documented number is produced by) and compares it to the number the
 * README states, so the documented figure cannot rot silently.
 *
 * Anti-vacuity: the third belt additionally feeds the walker synthetic
 * sources — a braceless site MUST be reported (the belt can only go green
 * because the repo is clean, never because the detector died), name
 * look-alikes (`FindingId::for(...)`, `function for(...)`) must NOT be
 * reported, and alt-syntax must be classified as exempt, not braceless.
 */
final class StyleBracePostureBeltTest extends TestCase
{
    /**
     * Alternative-syntax exemption roster: relative path => shipped leg
     * count. HtmlReporter's `if():`/`foreach():` template legs are the only
     * exempt family (converted template lines would move report output;
     * owner decision, sh-14/R-3 note).
     *
     * @var array<string,int>
     */
    private const ALT_SYNTAX_EXEMPTIONS = [
        'src/Reporting/HtmlReporter.php' => 18,
    ];

    /** @var list<string> */
    private const KEYWORDS = [
        \T_IF, \T_ELSEIF, \T_ELSE, \T_FOR, \T_FOREACH, \T_WHILE, \T_DO,
    ];

    /** @var list<string> */
    private const NAME_POSITION_TOKENS = [
        \T_DOUBLE_COLON, \T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_FUNCTION, \T_CONST,
    ];

    public function testSrcAndBinShipZeroBracelessControlBodies(): void
    {
        $offenders = [];
        foreach ($this->surfaceFiles() as $relative) {
            $path = \dirname(__DIR__, 3) . '/' . $relative;
            $source = (string) file_get_contents($path);
            foreach ($this->walk($source) as $finding) {
                if ($finding['kind'] === 'alt-syntax') {
                    continue; // belt 2 owns that class
                }
                $offenders[] = sprintf('%s:%d [%s] %s', $relative, $finding['line'], $finding['kind'], $finding['text']);
            }
        }
        $this->assertSame(
            [],
            $offenders,
            "braceless control bodies reintroduced:\n    " . implode("\n    ", $offenders)
        );
    }

    public function testAlternativeSyntaxLegsAreExemptListedByCount(): void
    {
        $counts = [];
        foreach ($this->surfaceFiles() as $relative) {
            $path = \dirname(__DIR__, 3) . '/' . $relative;
            $source = (string) file_get_contents($path);
            foreach ($this->walk($source) as $finding) {
                if ($finding['kind'] === 'alt-syntax') {
                    $counts[$relative] = ($counts[$relative] ?? 0) + 1;
                }
            }
        }
        ksort($counts);
        $this->assertSame(
            self::ALT_SYNTAX_EXEMPTIONS,
            $counts,
            'alternative-syntax exemption surface moved: converting an `if():` leg to braces changes '
            . 'template output lines and needs its own owner decision; adding one needs it here'
        );
    }

    public function testSurfaceBraceFigurePinnedInTheReadmeIsLiveMeasured(): void
    {
        // Measure the braced surface live: raw '{'/'}' character counts
        // over exactly the files this belt walks (the same rule the
        // documented figure is produced by — see the README self-scan
        // row). A figure nobody can re-measure is not pinned at all.
        $root = \dirname(__DIR__, 3);
        $live = 0;
        foreach ($this->surfaceFiles() as $relative) {
            $contents = (string) file_get_contents($root . '/' . $relative);
            $live += substr_count($contents, '{') + substr_count($contents, '}');
        }

        $readme = (string) file_get_contents($root . '/README.md');
        $matches = [];
        $this->assertSame(
            1,
            preg_match_all('/([0-9][0-9,]*) brace characters/', $readme, $matches),
            'README must state exactly one "N brace characters" figure for the belt to pin'
        );
        $pinned = (int) str_replace(',', '', $matches[1][0]);
        $this->assertSame(
            $live,
            $pinned,
            "README brace-character figure drifted: live surface measures {$live}, README pins {$pinned}"
        );

        // Synthetic walker guards (anti-vacuity for belts 1-2): reported
        // below — a braceless site MUST be reported, look-alikes MUST NOT
        // be, alt-syntax classifies as exempt, braced bodies pass silently.
        $braceless = $this->walk("<?php\nif (\$x) foo();\nforeach (\$a as \$b) bar();\n");
        $this->assertCount(2, $braceless, 'synthetic braceless sites must be reported');
        $this->assertSame(['braceless', 'braceless'], array_column($braceless, 'kind'));
        $this->assertSame([2, 3], array_column($braceless, 'line'));

        $lookAlikes = $this->walk("<?php\n\$id = FindingId::for(\$cluster, \$roots);\nfunction for(int \$i): string\n{\n    return '';\n}\n");
        $this->assertSame([], $lookAlikes, 'the ::for(...) method spelling is not a control body');

        $alt = $this->walk("<?php\nif (\$x): foo(); endif;\n");
        $this->assertCount(1, $alt);
        $this->assertSame('alt-syntax', $alt[0]['kind']);

        $braced = $this->walk("<?php\nif (\$x) { foo(); }\nwhile (\$y) { bar(); }\n");
        $this->assertSame([], $braced, 'braced bodies are the posture and must pass silently');

        $nested = $this->walk("<?php\nforeach (\$a as \$k) if (isset(\$b[\$k])) \$i++;\n");
        $this->assertNotEmpty($nested, 'a nested braceless chain (foreach->if) must never pass vacuously');
    }

    /**
     * Every tracked surface file: all of src/ (*.php) plus every file in bin/.
     *
     * @return list<string> paths relative to the repo root, sorted
     */
    private function surfaceFiles(): array
    {
        $root = \dirname(__DIR__, 3);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = 'src/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src'))), '/');
            }
        }
        foreach ((new \FilesystemIterator($root . '/bin')) as $file) {
            if ($file->isFile()) {
                $files[] = 'bin/' . $file->getFilename();
            }
        }
        sort($files);
        $this->assertNotEmpty($files, 'belt must actually see the src/+bin surface');
        return $files;
    }

    /**
     * Token census of one PHP source: braceless / alt-syntax control bodies
     * (mirror of the sh-14 audit definition, widened to the full keyword
     * roster). Returns one entry per finding:
     * {kind: braceless|alt-syntax, line: int, text: string}.
     *
     * @return list<array{kind:string,line:int,text:string}>
     */
    private function walk(string $source): array
    {
        $tokens = \token_get_all($source);
        $n = count($tokens);
        $findings = [];

        // Register the T_WHILE of every do-while: it carries no body.
        $doTerminators = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!\is_array($t) || $t[0] !== \T_DO || $this->inNamePosition($tokens, $i)) {
                continue;
            }
            $j = $this->nextSignificant($tokens, $i + 1, $n);
            if ($j >= $n) {
                continue;
            }
            if ($tokens[$j] === '{') {
                $k = $this->matchBrace($tokens, $j, $n);
            } else {
                $k = $this->topLevelSemicolon($tokens, $j, $n);
            }
            $after = $this->nextSignificant($tokens, $k + 1, $n);
            if ($after < $n && \is_array($tokens[$after]) && $tokens[$after][0] === \T_WHILE) {
                $doTerminators[$after] = true;
            }
        }

        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!\is_array($t) || !\in_array($t[0], self::KEYWORDS, true)) {
                continue;
            }
            if ($t[0] === \T_WHILE && isset($doTerminators[$i])) {
                continue;
            }
            if ($this->inNamePosition($tokens, $i)) {
                continue;
            }
            $line = $t[2];
            if ($t[0] === \T_IF || $t[0] === \T_ELSEIF || $t[0] === \T_WHILE
                || $t[0] === \T_FOR || $t[0] === \T_FOREACH) {
                $open = $this->nextSignificant($tokens, $i + 1, $n);
                if ($open >= $n || $tokens[$open] !== '(') {
                    continue;
                }
                $close = $this->matchParen($tokens, $open, $n);
                $body = $this->nextSignificant($tokens, $close + 1, $n);
            } elseif ($t[0] === \T_ELSE) {
                $body = $this->nextSignificant($tokens, $i + 1, $n);
                if ($body < $n && \is_array($tokens[$body]) && $tokens[$body][0] === \T_IF) {
                    continue; // 'else if' — the if leg is censused on its own
                }
            } else { // T_DO
                $body = $this->nextSignificant($tokens, $i + 1, $n);
            }
            if ($body >= $n) {
                continue;
            }
            if ($tokens[$body] === '{') {
                continue; // braced — the posture
            }
            if ($tokens[$body] === ':') {
                $findings[] = ['kind' => 'alt-syntax', 'line' => $line, 'text' => $t[1]];
                continue;
            }
            if ($tokens[$body] === ';') {
                $findings[] = ['kind' => 'braceless', 'line' => $line, 'text' => 'empty body'];
                continue;
            }
            $end = $this->topLevelSemicolon($tokens, $body, $n);
            $snippet = $this->preview($tokens, $body, $end);
            if ($end >= $n) {
                $findings[] = ['kind' => 'braceless', 'line' => $line, 'text' => $snippet];
                continue;
            }
            $endLine = $line;
            for ($x = $end; $x >= $body; $x--) {
                if (\is_array($tokens[$x])) {
                    $endLine = $tokens[$x][2];
                    break;
                }
            }
            if ($endLine !== $line) {
                $findings[] = ['kind' => 'braceless', 'line' => $line, 'text' => $snippet . ' (multiline body)'];
                continue;
            }
            $findings[] = ['kind' => 'braceless', 'line' => $line, 'text' => $snippet];
        }
        return $findings;
    }

    /** @param list<mixed> $tokens */
    private function inNamePosition(array $tokens, int $index): bool
    {
        $prev = $this->previousSignificant($tokens, $index - 1);
        return $prev >= 0 && \is_array($tokens[$prev])
            && \in_array($tokens[$prev][0], self::NAME_POSITION_TOKENS, true);
    }

    /** @param list<mixed> $tokens */
    private function nextSignificant(array $tokens, int $from, int $n): int
    {
        for ($j = $from; $j < $n; $j++) {
            if (\is_array($tokens[$j])
                && (\in_array($tokens[$j][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true))) {
                continue;
            }
            return $j;
        }
        return $n;
    }

    /** @param list<mixed> $tokens */
    private function previousSignificant(array $tokens, int $from): int
    {
        for ($j = max($from, 0); $j >= 0; $j--) {
            if (\is_array($tokens[$j])
                && (\in_array($tokens[$j][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true))) {
                continue;
            }
            return $j;
        }
        return -1;
    }

    /** @param list<mixed> $tokens */
    private function matchParen(array $tokens, int $open, int $n): int
    {
        $depth = 0;
        for ($k = $open; $k < $n; $k++) {
            if ($tokens[$k] === '(') {
                $depth++;
            } elseif ($tokens[$k] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }
        return $n - 1;
    }

    /** @param list<mixed> $tokens */
    private function matchBrace(array $tokens, int $open, int $n): int
    {
        $depth = 0;
        for ($k = $open; $k < $n; $k++) {
            if ($tokens[$k] === '{') {
                $depth++;
            } elseif ($tokens[$k] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }
        return $n - 1;
    }

    /** Index of the body's terminating ';' (n when there is none). @param list<mixed> $tokens */
    private function topLevelSemicolon(array $tokens, int $from, int $n): int
    {
        $depth = 0;
        for ($s = $from; $s < $n; $s++) {
            $st = $tokens[$s];
            if ($st === '(' || $st === '[') {
                $depth++;
            } elseif ($st === ')' || $st === ']') {
                $depth--;
            } elseif ($depth === 0 && $st === ';') {
                return $s;
            }
        }
        return $n;
    }

    /** @param list<mixed> $tokens */
    private function preview(array $tokens, int $from, int $to): string
    {
        $text = '';
        $stop = min($to >= $from ? $to + 1 : $from + 20, count($tokens), $from + 40);
        for ($x = $from; $x < $stop; $x++) {
            $t = $tokens[$x];
            $text .= \is_array($t) ? $t[1] : (string) $t;
        }
        $text = (string) preg_replace('/\s+/', ' ', $text);
        return \strlen($text) > 90 ? substr($text, 0, 90) . '...' : $text;
    }
}
