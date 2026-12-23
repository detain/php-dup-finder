<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * Item 4.2 r1-M1 — the GIT_* env-scrub contract.
 *
 * Every git subprocess GitCli spawns runs with an explicit env that has
 * the whole GIT_* namespace removed (PATH/HOME/locale stay). Without the
 * scrub, an inherited GIT_DIR / GIT_WORK_TREE / GIT_INDEX_FILE silently
 * retargets blame/log at ANOTHER repository — the answers would be
 * plausible but belong to no files under analysis, which is exactly the
 * posture the fail-open sidecar must never take.
 */
final class GitCliEnvScrubTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        if (!$this->gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }
        $this->tmp = sys_get_temp_dir() . '/phpdup_git_scrub_' . uniqid('t', true);
        mkdir($this->tmp, 0o777, true);
    }

    protected function tearDown(): void
    {
        putenv('GIT_DIR');
        putenv('GIT_WORK_TREE');
        putenv('GIT_CONFIG_NOSYSTEM');
        $this->removeDir($this->tmp);
    }

    public function testInheritedGitDirCannotRetargetRepositoryDiscovery(): void
    {
        $repo    = $this->makeRepo('repo');
        $decoy   = $this->makeRepo('decoy');
        $decoyGit = $decoy . '/.git';

        // Poison the parent env the way a hostile wrapper would.
        putenv('GIT_DIR=' . $decoyGit);
        putenv('GIT_WORK_TREE=' . $decoy);

        $root = GitCli::findRepositoryRoot($repo);
        self::assertNotNull($root, 'a poisoned env must not make the real repo undiscoverable');
        self::assertSame(realpath($repo), $root, 'discovery must answer the -C repo, never the inherited GIT_DIR');

        $sha = GitCli::headSha($repo);
        self::assertIsString($sha);
        self::assertSame(1, preg_match('/^[0-9a-f]{40}$/', $sha), 'the real repo HEAD answers');

        // The decoy is a DIFFERENT commit lineage: prove the two repos would
        // have disagreed (same file, different content → different HEAD).
        $decoySha = GitCli::headSha($decoy);
        self::assertIsString($decoySha);
        self::assertNotSame($sha, $decoySha, 'the fixture pair must actually be distinguishable or the pin proves nothing');
    }

    public function testScrubbedSpawnKeepsNonGitEnvAlive(): void
    {
        $repo = $this->makeRepo('repo2');
        putenv('GIT_DIR=' . $repo . '/nope-not-a-repo');

        [$out, , $code] = GitCli::run(['git', '-C', $repo, 'rev-parse', '--git-dir']);
        self::assertSame(0, $code, 'a poisoned GIT_DIR must not break the scrubbed spawn');
        self::assertStringContainsString('.git', trim($out), 'git answers the -C repo\'s own git dir');

        // Env enumeration works here, so the scrub path ran; prove PATH
        // survived by asking the child for its own shell-visible binary.
        [$out2, , $code2] = GitCli::run(['git', '--version']);
        self::assertSame(0, $code2, 'git resolves — non-GIT env (PATH) is not scrubbed');
        self::assertStringContainsString('git version', $out2);
    }

    /**
     * shell-S01 hardening census 1 — the exact global argv layer: every
     * child runs under --no-optional-locks + the fsmonitor/hooksPath/pager
     * neutralisers, inserted between 'git' and the caller's tokens, which
     * ride through byte-for-byte in order (core.quotePath and friends stay
     * CALLER-owned; the transport prepends, never rewrites).
     */
    public function testHardeningArgvRidesEveryChildAheadOfCallerTokens(): void
    {
        $out = $this->echoChild('echo "$*"');
        self::assertSame(
            '--no-optional-locks -c core.fsmonitor=false -c core.hooksPath=/dev/null '
            . '-c core.pager=cat -C /probe-dir status --porcelain',
            trim($out),
            'the shell-S01 layer is exactly this, on EVERY run, ahead of the caller argv',
        );
    }

    /**
     * shell-S01 hardening census 2 — the env admission: GIT_CONFIG_NOSYSTEM=1
     * is delivered to every child even through the GIT_* scrub, an inherited
     * (possibly poisoned) value is overruled by ours, and the scrub still
     * strips every other GIT_* the parent carries.
     */
    public function testNosystemAdmissionFollowsTheScrubAndOverrulesInheritance(): void
    {
        putenv('GIT_CONFIG_NOSYSTEM=absolutely-not');
        putenv('GIT_DIR=/poison/dir');

        $out = $this->echoChild(
            'echo "NOSYSTEM[$GIT_CONFIG_NOSYSTEM] GITDIR[${GIT_DIR-unset}] PAGERENV[${GIT_PAGER-unset}]"',
        );
        self::assertStringContainsString('NOSYSTEM[1]', $out,
            'the system-config refusal is admitted AFTER the scrub (never inherited)');
        self::assertStringContainsString('GITDIR[unset]', $out,
            'the GIT_* scrub still runs ahead of the admission — poison is gone');
        self::assertStringContainsString('PAGERENV[unset]', $out,
            'GIT_PAGER rides no part of the admission either');
    }

    /**
     * Run a /bin/sh fake git on a test-scoped PATH that prints the given
     * $ % -expansion and return its stdout (the transport's answer).
     */
    private function echoChild(string $expansion): string
    {
        $dir = '/dev/shm/phpdup_s01_scrub_' . uniqid('ec', true);
        mkdir($dir, 0o777, true);
        $git = $dir . '/git';
        file_put_contents($git, "#!/bin/sh\n" . $expansion . "\n");
        chmod($git, 0755);

        $oldPath = getenv('PATH');
        putenv('PATH=' . $dir);
        try {
            [$stdout, , $code] = GitCli::run(['git', '-C', '/probe-dir', 'status', '--porcelain']);
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($git);
            @rmdir($dir);
        }
        self::assertSame(0, $code, 'the echo child must answer cleanly through the hardened transport');

        return $stdout;
    }

    private function makeRepo(string $name): string
    {
        $dir = $this->tmp . '/' . $name;
        mkdir($dir, 0o777, true);
        [, , $code] = GitCli::run(['git', '-c', 'init.defaultBranch=main', '-C', $dir, 'init', '-q']);
        self::assertSame(0, $code);
        file_put_contents($dir . '/f.php', "<?php\n// " . $name . " content\n");
        // GitCli spawns scrub GIT_*, so commit identity rides repo-local config.
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.name', 'Scrub Test']);
        self::assertSame(0, $code);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.email', 'scrub@t']);
        self::assertSame(0, $code);
        foreach ([['add', 'f.php'], ['commit', '-m', 'seed ' . $name]] as $argv) {
            [, , $code] = GitCli::run(array_merge(['git', '-C', $dir], $argv));
            self::assertSame(0, $code, 'commit ' . implode(' ', $argv));
        }
        clearstatcache();
        return realpath($dir);
    }

    private function gitAvailable(): bool
    {
        $proc = proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($proc) === 0;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
