<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * roster-S27 (fixes roster-023) — the root dialect is normalised ONCE,
 * at the single root-resolution source (GitCli::findRepositoryRoot).
 *
 * The blind rel slice in ClusterHistoryAnalyzer::relOf() only became
 * decidable because every root now arrives in forward-slash spelling:
 * a Windows-dialect `C:\repo` answer converted at the source cannot
 * silently re-diverge per consumer. On Linux the str_replace is
 * byte-neutral for every real path — the control pin below holds that
 * (every normal toplevel round-trips unchanged, so no existing
 * consumer sees a single different byte).
 *
 * The ONE behavior that does change is loud by design: a Linux root
 * whose NAME literally contains a backslash now fails is_dir() AFTER
 * normalisation and answers null — the honest no_repository shape. The
 * pre-fix bytes WERE the garbage generator: that root flowed into the
 * blind slice and came out as a dialect-mismatched artifact. The
 * backslash pin asserts both halves — git genuinely answers the raw
 * dialect (non-vacuity) and findRepositoryRoot refuses the normalised
 * non-path. Reverting either leg reddens it.
 */
final class GitCliRepositoryRootTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        if (!$this->gitAvailable()) {
            self::markTestSkipped('git binary is required for the repository-root pins');
        }
        $base = sys_get_temp_dir() . '/phpdup_s27root_' . uniqid('t', true);
        mkdir($base, 0o775, true);
        $this->tmp = (string) realpath($base);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
    }

    public function testLinuxToplevelRoundTripsByteIdenticallyThroughTheNormalisation(): void
    {
        $repo = $this->makeRepo('plain');

        self::assertSame(
            $repo,
            GitCli::findRepositoryRoot($repo),
            'forward-slash answers are byte-identical through str_replace — no consumer drifts on normal paths',
        );
        self::assertSame(
            $repo,
            GitCli::findRepositoryRoot($repo . '/sub'),
            'subdir discovery answers the same normalized root',
        );
    }

    public function testBackslashNamedRootIsRefusedHonestlyAfterNormalisation(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('a literal backslash inside a directory name is not creatable on Windows');
        }
        $repo = $this->makeRepo('ws27\\repo');

        // Non-vacuity first: git really does answer the raw dialect
        // here — the toplevel itself carries a literal backslash byte.
        [$stdout, , $code] = GitCli::run(['git', '-C', $repo, 'rev-parse', '--show-toplevel']);
        self::assertSame(0, $code, 'the fixture repo must exist for git');
        $raw = trim((string) $stdout);
        self::assertStringContainsString('\\', $raw, "git must genuinely speak the backslash dialect or the pin proves nothing, got: {$raw}");

        // The one-source normalisation converts the answer, the
        // converted path no longer exists, and the method honestly
        // refuses it (pre-fix: the backslash bytes were returned and
        // relOf()'s blind slice manufactured garbage from them).
        self::assertNull(GitCli::findRepositoryRoot($repo));
        self::assertNull(GitCli::findRepositoryRoot($repo . '/sub'));
    }

    // ------------------------------------------------------------------ helpers

    /** @param string $name directory name (may literally contain a backslash on Linux) */
    private function makeRepo(string $name): string
    {
        $dir = $this->tmp . '/' . $name;
        self::assertNotFalse(mkdir($dir . '/sub', 0o775, true));
        $this->gitIn($dir, ['-c', 'init.defaultBranch=main', 'init', '-q', '.']);
        $this->gitIn($dir, ['config', 'user.name', 'S27']);
        $this->gitIn($dir, ['config', 'user.email', 's27@t']);
        file_put_contents($dir . '/sub/x.php', "<?php\nfunction s27_root_seed(\$x) { return \$x + 1; }\n");
        $this->gitIn($dir, ['add', '-A']);
        $this->gitIn($dir, ['commit', '-q', '-m', 'seed']);
        return (string) realpath($dir);
    }

    /**
     * -C-anchored like the S16/S190 harness laws: the process cwd is
     * NEVER load-bearing for a fixture git call.
     *
     * @param list<string> $argv
     */
    private function gitIn(string $dir, array $argv): void
    {
        [$stdout, $stderr, $code] = GitCli::run(array_merge(['git', '-C', $dir], $argv));
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . " => $code: $stderr");
    }

    private function gitAvailable(): bool
    {
        [, , $code] = GitCli::run(['git', '--version']);
        return $code === 0;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
