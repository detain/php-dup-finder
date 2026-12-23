<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * roster-S25 (php-dup-finder-roster-048) — the invariant GitCli's docblock
 * always claimed ("argv[0] must be 'git'") is now ENFORCED: run() fails
 * closed on any other argv[0] with the CODE_NO_LAUNCH taxonomy, BEFORE a
 * scratch file, an environment scrub or a child process is touched.
 *
 * The raiser shape (a general-purpose argv reaching the single git-exec
 * venue) is refused side-effect-free — pinned by the absence of the very
 * marker file the refused command would have created, not just by the
 * returned triple. The guard is a prepend: the git-first positive control
 * rides the untouched transport (a fixture binary named exactly 'git' on
 * a test-scoped PATH — no real git dependency, per the DeadlineTest
 * git-free host law).
 *
 * Mutation reading: deleting the guard lets `sh -c` / `php -r` execute —
 * the marker appears and the refusal grammar drifts, reddening legs 1-2;
 * the empty-argv leg reddens on a `?? ''` removal.
 */
final class GitCliLaunchGuardTest extends TestCase
{
    /** The exact refusal triple the entry guard returns at tip. */
    private const REFUSAL = ['', 'GitCli only runs git', GitCli::CODE_NO_LAUNCH];

    /**
     * The roster-048 raiser shape: `sh -c` would create the marker file if
     * ANY part of the transport ran. Refusal means the triple is the
     * documented one AND the marker is absent — nothing executed, nothing
     * was even prepared to execute.
     */
    public function testShellShapeArgvIsRefusedAndNeverExecutes(): void
    {
        $dir    = self::scratchDir();
        $marker = $dir . '/never-must-exist';

        [$stdout, $stderr, $code] = GitCli::run(['sh', '-c', 'touch ' . $marker], 5.0);

        self::assertSame('', $stdout);
        self::assertSame('GitCli only runs git', $stderr,
            'the refusal grammar is exact (consumers may route on it)');
        self::assertSame(GitCli::CODE_NO_LAUNCH, $code,
            'the refusal rides the launch taxonomy: the code says no child ever started');
        self::assertFileDoesNotExist($marker,
            'a refused argv must be side-effect-free — the shell never ran');

        self::cleanupDir($dir);
    }

    /**
     * The harness idiom the pre-guard deadline pins used (`php -r`): also
     * refused, also inert — the guard does not special-case interpreters.
     */
    public function testPhpChildShapeIsRefusedInertlyToo(): void
    {
        $dir    = self::scratchDir();
        $marker = $dir . '/never-must-exist';

        [$stdout, $stderr, $code] = GitCli::run(
            ['php', '-r', 'file_put_contents(' . var_export($marker, true) . ', "x");'],
            5.0
        );

        self::assertSame(self::REFUSAL, [$stdout, $stderr, $code]);
        self::assertFileDoesNotExist($marker,
            'the refused php child never ran — no marker bytes on disk');

        self::cleanupDir($dir);
    }

    /** The `($argv[0] ?? '')` shape: empty argv is refused, never fatalled. */
    public function testEmptyArgvIsRefusedWithoutATouchOnIndexZero(): void
    {
        self::assertSame(self::REFUSAL, GitCli::run([], 5.0));
    }

    /**
     * Positive control — argv[0] === 'git' sails through the guard into the
     * UNCHANGED transport: the fixture binary answers stdout '', stderr '',
     * exit code 0 exactly as a pre-guard `php -r` child did (the guard is
     * a prepend, git-first behaviour is byte-identical). Hermetic: the
     * 'git' here is a test fixture, never a real git.
     */
    public function testGitFirstArgvPassesThroughTheGuardIntoTheTransport(): void
    {
        [$stdout, $stderr, $code] = self::runFakeGit("echo 'PASSED_THE_GUARD';", 8.0);

        self::assertSame('PASSED_THE_GUARD', $stdout,
            'a git-first argv reaches the real read pump and gets the child answer: ' . $stderr);
        self::assertSame('', $stderr);
        self::assertSame(0, $code);
    }

    /**
     * Run GitCli::run with a fixture binary named exactly 'git' (shebang +
     * PHP_BINARY) reachable through a test-scoped PATH swap. The public
     * entry is used end-to-end; only the binary BEHIND the name differs,
     * which keeps these pins holding on hosts where git is absent.
     *
     * @param string $body PHP source the fake git executes as its program
     * @return array{0: string, 1: string, 2: int}
     */
    private static function runFakeGit(string $body, float $timeoutSeconds): array
    {
        $dir = self::scratchDir();
        $git = $dir . '/git';
        file_put_contents($git, '#!' . PHP_BINARY . "\n<?php\n" . $body . "\n");
        chmod($git, 0755);

        $oldPath = getenv('PATH');
        putenv('PATH=' . $dir);
        try {
            return GitCli::run(['git', '--roster-s25-fixture'], $timeoutSeconds);
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($git);
            @rmdir($dir);
        }
    }

    private static function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_s25g_' . uniqid('', true);
        mkdir($dir, 0o777, true);
        return $dir;
    }

    private static function cleanupDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
