<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Command;
use Phpdup\Git\GitCli;
use Phpdup\Scanning\FileScanner;
use PHPUnit\Framework\TestCase;

/**
 * shell-S01 (fixes shell-004/006/043) — the convergence deadline pins.
 *
 * The apply-path cleanliness gate (Command::runGit) and the --diff-base
 * cohort probe (FileScanner::resolveDiffCohort) now ride the ONE shared
 * transport, each with its own honest deadline: the gate keeps its
 * historical 20s wall (APPLY_GIT_TIMEOUT_S threaded as a per-call timeout
 * argument — never silently retimed), the cohort leg keeps the transport
 * default 15s. These pins prove, behaviourally:
 *
 * - a hung child is killed WITHIN its bound and maps to the gate's -1
 *   'undecidable' marker (the old bespoke pipe leg's truth-table shape);
 * - an absent git maps to the gate's null 'absent' marker;
 * - a real git failure code rides through as itself (positive);
 * - a runaway stream is refused (-1) instead of growing the parent —
 *   the cap the deleted pipe leg never had;
 * - the --diff-base failure text surfaces the timeout VALUE, and the
 *   CLI exits nonzero loudly (exit 2 through the admission door).
 *
 * Disclosed substitution: every scratch here lives under /dev/shm (the
 * lane's disk law), not /tmp.
 *
 * Mutation reading: dropping the timeout argument in Command::runGit
 * retimes the gate leg to the 15s default and reddens the 20s floor
 * below; dropping the deadline in the transport makes the hung children
 * outlive their windows (ceiling assertions go red / the run hangs its
 * own shard); deleting the GIT_* scrub or the shell-S01 hardening
 * injection reddens the argv/env census in GitCliEnvScrubTest.
 */
final class GitCliApplyGateDeadlineTest extends TestCase
{
    /** The transport default every consumer that passes no timeout rides. */
    private const COHORT_DEADLINE_S = GitCli::TIMEOUT_SECONDS;

    public function testHungChildIsKilledWithinTheBoundWithPartialStdoutCarriage(): void
    {
        $script = 'echo partial-stream-bytes; exec /usr/bin/sleep 30;';
        $start  = microtime(true);
        [$stdout, $stderr, $code] = $this->runFakeGitSh($script, 0.4);
        $elapsed = microtime(true) - $start;

        self::assertSame(GitCli::CODE_TIMEOUT, $code);
        self::assertGreaterThanOrEqual(0.35, $elapsed);
        self::assertLessThan(3.0, $elapsed,
            'the deadline killed the hung child, not its own 30 s sleep');
        self::assertSame('partial-stream-bytes', trim($stdout),
            'the roster-S26 carriage promise holds through the shell-S01 layer: '
            . 'bytes that arrived before the kill ride back inside the 124 answer');
        self::assertSame('git timed out after 0.4s', $stderr,
            'the deadline arm surfaces the timeout VALUE in its exact grammar');
    }

    /**
     * The gate's per-call 20s deadline, threaded through the shared
     * transport (keeps once-S04 semantics; the value here IS the binding
     * under test, so the window proves 'not silently retimed').
     */
    public function testApplyGateMapsHungChildToTheUndecidableMarkerAtItsOwn20sDeadline(): void
    {
        $start  = microtime(true);
        $answer = $this->invokeRunGit(
            ['git', '-C', $this->scratchDir('gate'), 'rev-parse', '--show-toplevel'],
            function (string $dir): string {
                $git = $dir . '/git';
                file_put_contents($git, "#!/bin/sh\nexec /usr/bin/sleep 30\n");
                chmod($git, 0755);
                return $git;
            },
        );
        $elapsed = microtime(true) - $start;

        self::assertIsArray($answer);
        self::assertSame(-1, $answer['exit'],
            'the old pipe leg marked a kill at the deadline with -1; the shared '
            . 'transport maps CODE_TIMEOUT onto the same marker');
        self::assertGreaterThanOrEqual(19.5, $elapsed,
            'the gate keeps its 20s window — a silent retime to the 15s default reddens this floor');
        self::assertLessThan(25.0, $elapsed,
            'the child is killed AT the deadline, never at its own 30 s sleep end');
    }

    public function testApplyGateMapsAbsentGitToNull(): void
    {
        $answer = $this->invokeRunGit(
            ['git', '-C', '/nonexistent-probe-dir', 'rev-parse', '--show-toplevel'],
            static fn(string $dir): string => $dir, // empty PATH dir: no 'git' at all
        );

        self::assertNull($answer,
            'CODE_NO_LAUNCH must map to the gate\'s original null "git is absent" signal');
    }

    public function testApplyGateMapsRealGitFailureCodesToThemselves(): void
    {
        $answer = $this->invokeRunGit(
            ['git', '-C', '/ignored', 'status', '--porcelain'],
            static function (string $dir): string {
                $git = $dir . '/git';
                file_put_contents($git, "#!/bin/sh\necho row >&2\nexit 7\n");
                chmod($git, 0755);
                return $git;
            },
        );

        self::assertIsArray($answer);
        self::assertSame(7, $answer['exit'],
            'git\'s own positive codes ride through unchanged (old transport shape)');
        self::assertSame('row', trim($answer['out']),
            'stderr keeps its carriage into out (the old pump interleaved both pipes)');
    }

    public function testApplyGateRefusesRunawayStreamInsteadOfBufferingIt(): void
    {
        $answer = $this->invokeRunGit(
            ['git', '-C', '/ignored', 'status', '--porcelain'],
            static function (string $dir): string {
                $git = $dir . '/git';
                file_put_contents($git, "#!/bin/sh\nexec /usr/bin/yes\n");
                chmod($git, 0755);
                return $git;
            },
        );

        self::assertIsArray($answer);
        self::assertSame(-1, $answer['exit'],
            'CODE_OUTPUT_LIMIT joins the undecidable marker — the honest addition '
            . 'the deleted pipe leg lacked (it would have grown the parent forever)');
        self::assertStringContainsString('output exceeded', $answer['out'],
            'the refusal grammar is what the caller sees in out; the cut stream '
            . 'itself is never carried (cap posture, never a prefix)');
    }

    public function testDiffBaseProbeSurfacesTheDeadlineValueAndAbortsTheRunLoudly(): void
    {
        $dir = $this->scratchDir('cohort');
        $git = $dir . '/git';
        file_put_contents($git, "#!/bin/sh\nexec /usr/bin/sleep 30\n");
        chmod($git, 0755);

        $probed = $this->scratchDir('probed');
        $oldPath = getenv('PATH');
        putenv('PATH=' . $dir . PATH_SEPARATOR . $oldPath);
        try {
            $start   = microtime(true);
            $cohort  = FileScanner::resolveDiffCohort([$probed], 'HEAD~1');
            $elapsed = microtime(true) - $start;
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($git);
        }

        self::assertIsString($cohort['error'], 'a hung probe must produce a loud error, never a silent cohort');
        self::assertStringContainsString('--diff-base git diff failed in', $cohort['error']);
        self::assertStringContainsString(
            'git timed out after ' . self::COHORT_DEADLINE_S . 's',
            $cohort['error'],
            'the failure text surfaces the timeout VALUE (15s — the cohort leg keeps '
            . 'the transport default; a retime silently changes this grammar)',
        );
        self::assertGreaterThanOrEqual(14.5, $elapsed, 'the cohort leg runs on the transport default window');
        self::assertLessThan(18.0, $elapsed, 'bounded failure WITHIN the deadline, not at the child\'s sleep end');
    }

    /**
     * Positive control + loud CLI exit at the real admission door: with
     * real git the --diff-base cohort resolves; with a hung git the same
     * Command exits nonzero and echoes the timeout value.
     */
    public function testWellBehavedGitPassesAndHungGitExitsNonzeroAtTheCli(): void
    {
        [$repo, $seedSha] = $this->makeRepo('positive');

        $cohort = FileScanner::resolveDiffCohort([$repo], $seedSha);
        self::assertNull($cohort['error'], 'the hardened transport must answer well-behaved git exactly as before');
        self::assertSame([$repo . '/f.php'], $cohort['paths'],
            'the second commit\'s changed file resolves through the shared leg');

        // Now swap in a git that never answers: the CLI admission renders
        // the error and exits 2 (loud, nonzero, value surfaced).
        $shim = $this->scratchDir('cli');
        $git  = $shim . '/git';
        file_put_contents($git, "#!/bin/sh\nexec /usr/bin/sleep 30\n");
        chmod($git, 0755);

        $app    = new \Symfony\Component\Console\Application('phpdup');
        $app->add(new Command());
        $tester = new \Symfony\Component\Console\Tester\CommandTester($app->find('analyze'));

        $oldPath = getenv('PATH');
        $start   = microtime(true);
        putenv('PATH=' . $shim . PATH_SEPARATOR . $oldPath);
        try {
            $exit = $tester->execute(['paths' => [$repo], '--diff-base' => 'HEAD~1']);
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($git);
        }
        $elapsed = microtime(true) - $start;

        self::assertSame(2, $exit, '--diff-base probe failure exits the run nonzero (no partial analysis)');
        self::assertStringContainsString('--diff-base git diff failed', $tester->getDisplay());
        self::assertStringContainsString('git timed out after ' . self::COHORT_DEADLINE_S . 's', $tester->getDisplay());
        self::assertLessThan(20.0, $elapsed, 'the CLI admission is bounded by the deadline too');
    }

    /**
     * Invoke the gate's converged transport seam with a PATH whose first
     * entry is prepared by $migrate (returns the shim path to clean up).
     *
     * @param callable(string): string $migrate
     * @return array{exit: int, out: string}|null
     */
    private function invokeRunGit(array $args, callable $migrate): ?array
    {
        $dir  = $this->scratchDir('run');
        $keep = getenv('PATH');
        $migrate($dir);
        putenv('PATH=' . $dir);
        $method = new \ReflectionMethod(Command::class, 'runGit');
        try {
            // The GitCliDeadlineTest runQuietly idiom: the absent-binary
            // arm raises proc_open's own E_WARNING, which the transport
            // already turns into the documented 127 refusal — swallowing
            // only that message keeps failOnWarning honest for real issues.
            set_error_handler(static function (int $severity, string $message): bool {
                return $severity === E_WARNING && str_contains($message, 'proc_open');
            });
            try {
                return $method->invoke(null, $args);
            } finally {
                restore_error_handler();
            }
        } finally {
            putenv('PATH=' . $keep);
        }
    }

    /**
     * Run a /bin/sh fake git under a test-scoped PATH (the runFakeGit
     * idiom from GitCliDeadlineTest, shell dialect + /dev/shm scratch).
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private function runFakeGitSh(string $script, float $timeoutSeconds): array
    {
        $dir = $this->scratchDir('fake');
        $git = $dir . '/git';
        file_put_contents($git, "#!/bin/sh\n" . $script . "\n");
        chmod($git, 0755);

        $oldPath = getenv('PATH');
        putenv('PATH=' . $dir);
        try {
            return GitCli::run(['git', '--shell-s01-fixture'], $timeoutSeconds);
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($git);
            @rmdir($dir);
        }
    }

    private function scratchDir(string $tag): string
    {
        $dir = '/dev/shm/phpdup_s01_' . $tag . '_' . uniqid('', true);
        mkdir($dir, 0o777, true);
        return $dir;
    }

    /** A real /dev/shm repo with two commits; returns [dir, seed sha]. */
    private function makeRepo(string $tag): array
    {
        $dir = $this->scratchDir($tag);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'init', '-q', '-b', 'main']);
        self::assertSame(0, $code);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.name', 'S01']);
        self::assertSame(0, $code);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.email', 's01@t']);
        self::assertSame(0, $code);
        file_put_contents($dir . '/f.php', "<?php\n// seed\n");
        foreach ([['add', 'f.php'], ['commit', '-m', 'seed']] as $argv) {
            [, , $code] = GitCli::run(array_merge(['git', '-C', $dir], $argv));
            self::assertSame(0, $code, 'git commit leg: ' . implode(' ', $argv));
        }
        $seed = GitCli::headSha(realpath($dir));
        self::assertIsString($seed);
        file_put_contents($dir . '/f.php', "<?php\n// changed for the cohort\n");
        foreach ([['add', 'f.php'], ['commit', '-m', 'touch']] as $argv) {
            [, , $code] = GitCli::run(array_merge(['git', '-C', $dir], $argv));
            self::assertSame(0, $code, 'git commit leg: ' . implode(' ', $argv));
        }
        return [realpath($dir), $seed];
    }
}
