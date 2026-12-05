<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;

/**
 * once-S77 (php-dup-finder-once-155, COPY-14): placeholder-policy drift lint.
 *
 * One placeholder vocabulary for the three COPY-family surfaces the finding
 * enumerated — src/Cli/Command.php, src/Cli/InitCommand.php and
 * src/Reporting/CliReporter.php:
 *
 *  - printf-style console interpolation (%s/%d into sprintf/writeln); the
 *    numbered template slots ({0} / [0]) NEVER appear in these files
 *    (pickaxe-proven: zero in git history) — the belt keeps them zero;
 *  - angle placeholders are one hyphenated word — `<repo-label>`, never
 *    `<repo label>` (the admission-error leg and docs/CLI.md already
 *    spelled it hyphenated; the help description was the outlier);
 *  - closed-set rosters join with UNSPACED pipes (`all|single|multi`,
 *    `global|per-repo|typed`, …) — `default | ir | behavioural` was the
 *    lone spaced outlier on a rendered surface, now aligned.
 *
 * Other files' vocabularies legitimately differ (TUI panels, reporters
 * outside the finding), so the scan is deliberately confined to the three
 * locked files. Only string literals and heredoc/interpolated chunks are
 * scanned (token-level), never PHP code or comments — the `$pipes[1]`
 * index family and `catch (A | B)` unions stay outside the policy.
 */
final class PlaceholderPolicyBeltTest extends TestCase
{
    /** Repository-relative paths the policy binds (the once-S77 lock set). */
    private const LOCKED_FILES = [
        'src/Cli/Command.php',
        'src/Cli/InitCommand.php',
        'src/Reporting/CliReporter.php',
    ];

    /**
     * @param list<string> $paths absolute file paths to scan
     * @return list<string> human-readable findings (empty = policy holds)
     */
    public static function lintFiles(array $paths): array
    {
        $findings = [];
        foreach ($paths as $path) {
            $contents = @file_get_contents($path);
            if (!is_string($contents)) {
                $findings[] = "$path: unreadable";
                continue;
            }
            foreach (self::literalChunks($contents) as [$line, $text]) {
                if (preg_match('/\{[0-9]+\}|(?<!\w)\[[0-9]+\]/', $text, $m) === 1) {
                    $findings[] = "$path:$line: numbered placeholder '{$m[0]}' — the policy is printf-style %s/%d console interpolation";
                }
                if (preg_match('/<[a-z]+ [^<>]*>/', $text, $m) === 1) {
                    $findings[] = "$path:$line: spaced angle placeholder '{$m[0]}' — spell angle placeholders as one hyphenated word (<repo-label>)";
                }
                if (preg_match('/[A-Za-z0-9_] \| [A-Za-z0-9_]/', $text, $m) === 1) {
                    $findings[] = "$path:$line: spaced-pipe closed set '{$m[0]}' — join roster values with unspaced pipes (a|b|c)";
                }
            }
        }
        return $findings;
    }

    /**
     * String-literal and heredoc/interpolation chunks with their start lines.
     *
     * @return list<array{int, string}>
     */
    private static function literalChunks(string $contents): array
    {
        $chunks = [];
        foreach (token_get_all($contents) as $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] !== T_CONSTANT_ENCAPSED_STRING && $token[0] !== T_ENCAPSED_AND_WHITESPACE) {
                continue;
            }
            $chunks[] = [$token[2], $token[1]];
        }
        return $chunks;
    }

    public function test_locked_files_hold_the_placeholder_policy(): void
    {
        $root = dirname(__DIR__, 3);
        $paths = array_map(
            static fn (string $rel): string => $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel),
            self::LOCKED_FILES
        );
        foreach ($paths as $path) {
            self::assertFileExists($path, 'the once-S77 lock set must stay present for the belt');
        }

        self::assertSame([], self::lintFiles($paths),
            'placeholder-policy outlier reappeared in the COPY-family files (one policy: %s/%d console '
            . 'interpolation, hyphenated <angle> placeholders, unspaced a|b|c rosters)');
    }

    public function test_seeded_outlier_copy_reddens_the_lint(): void
    {
        // Anti-vacuity: a /tmp copy of the REAL Command.php carrying one
        // violating literal per rule class must come back with exactly
        // those three findings — the belt scans, it does not merely exist.
        $root = dirname(__DIR__, 3);
        $real = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Cli' . DIRECTORY_SEPARATOR . 'Command.php';
        $bytes = @file_get_contents($real);
        self::assertIsString($bytes);

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpdup-s77-lint-' . bin2hex(random_bytes(4));
        self::assertNotFalse(@mkdir($dir, 0o700, true));
        $path = $dir . DIRECTORY_SEPARATOR . 'Command.php';
        try {
            $seeded = $bytes
                . "\n\$s77SeedNumbered = '{0} slot and [1] index forms';"
                . "\n\$s77SeedAngle = '<repo label> spelled with a space';"
                . "\n\$s77SeedPipes = 'default | ir | behavioural';\n";
            self::assertNotFalse(@file_put_contents($path, $seeded));

            $findings = self::lintFiles([$path]);
            self::assertCount(3, $findings, 'each seeded outlier class must be caught: ' . implode('; ', $findings));
            self::assertStringContainsString('numbered placeholder', $findings[0]);
            self::assertStringContainsString('spaced angle placeholder', $findings[1]);
            self::assertStringContainsString('spaced-pipe closed set', $findings[2]);

            // Control: the same unseeded bytes lint clean (the three
            // findings above are the seed, not pre-existing noise).
            $clean = $dir . DIRECTORY_SEPARATOR . 'Command-clean.php';
            self::assertNotFalse(@file_put_contents($clean, $bytes));
            self::assertSame([], self::lintFiles([$clean]), 'the control copy must lint clean');
        } finally {
            @unlink($path);
            @unlink($dir . DIRECTORY_SEPARATOR . 'Command-clean.php');
            @rmdir($dir);
        }
    }
}
