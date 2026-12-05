<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use Phpdup\Cli\Config;
use Phpdup\Git\GitCli;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Reporting\BaselineStore;
use Phpdup\Scanning\FileScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S16 (php-dup-finder-once-037) — the GIT_DIR-planted end-to-end pin.
 *
 * A hostile (or merely careless) enclosing tool that EXPORTS GIT_DIR
 * poisons every git child that inherits the parent environment: the
 * `rev-parse`/`status` verdicts answer for the PLANTED repository, not
 * the one under analysis. That is exactly how the armed-apply clean-tree
 * gate can wave a real apply through a dirty tree — or refuse a clean
 * one with another repo's porcelain rows — while the operator's own
 * `git status` looks spotless.
 *
 * The fix is single-path transport: every git leg in scope (ScanningStage
 * --diff-base probe, FileScanner::resolveDiffCohort — the named-root
 * cohort authority the CLI admission at Command.php:815 consults — and
 * BaselineStore's accept-time provenance) now rides GitCli, whose spawn
 * scrubs the GIT_* namespace. These pins plant a decoy repository in the
 * process environment and demand that every verdict belongs to the RIGHT
 * repo; breaking the routing (restoring any bespoke unscrubbed leg)
 * reddens them.
 *
 * Disclosed scope (acceptance-1 wording): the apply gate's two child
 * calls still live in Command::dirtyGitWorkTrees (its own pipe-transport
 * leg, src/Cli/ — outside this step's locks; the four-site convergence
 * including Command.php is a separately serialized step). This file
 * therefore also pins the gate's VERDICT INPUTS — `rev-parse
 * --show-toplevel` and `status --porcelain --untracked-files=no` —
 * against the transport they will ride: scrubbed, deadline-bounded, and
 * answering for the repo named by `-C`, never the planted one.
 */
final class GitDirTransportTest extends TestCase
{
    private string $tmp = '';
    private string $repo = '';
    private string $decoy = '';
    private string $repoHead = '';
    private string $decoyHead = '';

    protected function setUp(): void
    {
        if (!$this->gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }
        $this->tmp = sys_get_temp_dir() . '/phpdup_gitdir_pin_' . uniqid('t', true);
        mkdir($this->tmp, 0o777, true);

        // The repo under analysis: clean tracked tree; HEAD~1..HEAD adds
        // code/c2.php + code/c3.php.
        $this->repo = $this->makeRepo('repo', [
            'seed' => [
                'code/c1.php' => "<?php\nfunction dup_a(\$x) { return \$x + 1; }\n",
            ],
            'grow' => [
                'code/c2.php' => "<?php\nfunction dup_b(\$x) { return \$x + 1; }\n",
                'code/c3.php' => "<?php\nfunction dup_c(\$x) { return \$x + 1; }\n",
            ],
        ]);

        // The decoy: a DIFFERENT lineage (proves the two repos would have
        // disagreed), a changed file in its HEAD~1..HEAD range, and an
        // uncommitted tracked change so a status probe under a poisoned
        // env answers with decoy porcelain rows.
        $this->decoy = $this->makeRepo('decoy', [
            'seed' => [
                'other.php' => "<?php\n// decoy seed\n",
            ],
            'grow' => [
                'other.php' => "<?php\n// decoy seed, grown\n",
            ],
        ]);
        file_put_contents($this->decoy . '/other.php', "<?php\n// decoy DIRTY\n");

        // Truth is captured BEFORE any poison and through clean values:
        // the pins must compare the poisoned run against a disk-known
        // ground, never against another live transport call — an
        // expected value computed through the same leg under test would
        // let a broken routing pass vacuously (both sides agreeing on
        // the decoy's answer). The fixture repos also pin the pair
        // genuinely disagree: identical shas would let a poisoned answer
        // masquerade as the right one.
        $this->repoHead  = (string) GitCli::headSha($this->repo);
        $this->decoyHead = (string) GitCli::headSha($this->decoy);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $this->repoHead);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $this->decoyHead);
        self::assertNotSame($this->repoHead, $this->decoyHead,
            'fixture repos must differ in lineage or every pin proves nothing');
    }

    protected function tearDown(): void
    {
        putenv('GIT_DIR');
        putenv('GIT_WORK_TREE');
        $this->removeDir($this->tmp);
    }

    /**
     * FileScanner::resolveDiffCohort — the --diff-base named-root cohort
     * the CLI admission consults before the pipeline is built. Under a
     * planted GIT_DIR it must STILL answer with the repo-under-test's
     * changed files; an unscrubbed leg would resolve the decoy toplevel
     * and return an empty (or decoy-named) cohort.
     */
    public function testDiffCohortAnswersUnderTestRepoNotThePlantedGitDir(): void
    {
        $this->poisonWithDecoy();

        $result = FileScanner::resolveDiffCohort([$this->repo . '/code'], 'HEAD~1');

        self::assertNull($result['error'], 'a poisoned env must not break the scrubbed cohort probe');
        self::assertSame(
            [realpath($this->repo . '/code/c2.php'), realpath($this->repo . '/code/c3.php')],
            $result['paths'],
            'the cohort is the repo-under-test\'s changed files — never the planted repo\'s'
        );
        self::assertSame([], $result['unmatched']);
    }

    /**
     * BaselineStore's accept-time provenance leg: with GIT_DIR planted,
     * the recorded git_sha must be the repo-under-test's HEAD — the
     * legacy shell-layer leg (command -v + inherited exec) would have
     * recorded the DECOY's sha into the baseline registry.
     */
    public function testBaselineStoreProvenanceAnswersUnderTestRepo(): void
    {
        $this->poisonWithDecoy();

        $recorded = (new BaselineStore([$this->repo]))->currentGitSha();

        self::assertSame($this->repoHead, $recorded,
            'accept-time provenance carries the repo-under-test\'s sha, never the planted decoy\'s');
        self::assertNotSame($this->decoyHead, $recorded,
            'a poisoned answer would name the decoy lineage');
    }

    /**
     * The ScanningStage --diff-base leg (programmatic driver: serve/TUI):
     * the resolved cohort on $state->diffBaseFiles must list the
     * repo-under-test's changed files under the named root even with the
     * decoy planted. An unscrubbed leg resolves the decoy's changed paths
     * against the root, finds none of them on disk, and the run proceeds
     * with a silently empty cohort.
     */
    public function testScanningStageDiffBaseLegAnswersUnderTestRepo(): void
    {
        $this->poisonWithDecoy();

        $config = new Config(paths: [$this->repo], exclude: [], diffBase: 'HEAD~1');
        $state  = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());

        self::assertNull($state->scanError, 'the scrubbed stage probe must not poison scanError');
        $cohort = $state->diffBaseFiles ?? [];
        self::assertContains(
            realpath($this->repo . '/code/c2.php'),
            $cohort,
            'the stage cohort names the repo-under-test\'s changed files'
        );
        self::assertContains(realpath($this->repo . '/code/c3.php'), $cohort);
        foreach ($cohort as $file) {
            self::assertStringStartsWith($this->repo . '/', $file,
                'no cohort path may name the planted decoy repository');
        }
    }

    /**
     * The armed-apply clean-tree gate's two verdict inputs — the exact
     * argv shapes Command::dirtyGitWorkTrees runs — pinned against the
     * single transport: with the DECOY dirty and planted in the env, the
     * repo-under-test still discovers as its own toplevel and its status
     * still answers clean. Once the (serialized) Command.php convergence
     * routes the gate's children through GitCli, this venue pin is what
     * makes "the gate answers for the right repo" a transport property,
     * not a wish.
     */
    public function testCleanTreeGateVerdictInputsAnswerUnderTestRepo(): void
    {
        $this->poisonWithDecoy();

        [$topOut, , $topCode] = GitCli::run([
            'git', '-C', $this->repo . '/code', 'rev-parse', '--show-toplevel',
        ]);
        self::assertSame(0, $topCode);
        self::assertSame($this->repo, realpath(trim($topOut)),
            'the gate\'s toplevel discovery answers the repo under -C, never the planted GIT_DIR');

        [$statusOut, , $statusCode] = GitCli::run([
            'git', '-C', $this->repo, 'status', '--porcelain', '--untracked-files=no',
        ]);
        self::assertSame(0, $statusCode);
        self::assertSame('', $statusOut,
            'the clean repo-under-test reads CLEAN even with a dirty decoy planted in the env — '
            . 'an inherited-env gate would read the decoy\'s porcelain rows here');

        // Prove the decoy really is dirty (the mutation witness: the same
        // status against the DECOY answers with rows, so the empty answer
        // above is repo-routing, not a blanket status outage).
        [$decoyStatus, , $decoyCode] = GitCli::run([
            'git', '-C', $this->decoy, 'status', '--porcelain', '--untracked-files=no',
        ]);
        self::assertSame(0, $decoyCode);
        self::assertStringContainsString('other.php', $decoyStatus,
            'the decoy must carry a real uncommitted row or this pin proves nothing');
    }

    // ── fixture helpers ──────────────────────────────────────────────────

    private function poisonWithDecoy(): void
    {
        putenv('GIT_DIR=' . $this->decoy . '/.git');
        putenv('GIT_WORK_TREE=' . $this->decoy);
    }

    /**
     * @param array<string, array<string, string>> $commits commit message => paths
     */
    private function makeRepo(string $name, array $commits): string
    {
        $dir = $this->tmp . '/' . $name;
        mkdir($dir, 0o777, true);
        [, , $code] = GitCli::run(['git', '-c', 'init.defaultBranch=main', '-C', $dir, 'init', '-q']);
        self::assertSame(0, $code);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.name', 'GitDir Pin']);
        self::assertSame(0, $code);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.email', 'pin@t']);
        self::assertSame(0, $code);
        foreach ($commits as $message => $files) {
            foreach ($files as $rel => $bytes) {
                $abs = $dir . '/' . $rel;
                if (!is_dir(dirname($abs))) {
                    mkdir(dirname($abs), 0o777, true);
                }
                file_put_contents($abs, $bytes);
            }
            [, , $code] = GitCli::run(array_merge(['git', '-C', $dir, 'add', '-A']));
            self::assertSame(0, $code);
            [, , $code] = GitCli::run(['git', '-C', $dir, 'commit', '-q', '-m', (string) $message]);
            self::assertSame(0, $code, 'commit ' . $message);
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
