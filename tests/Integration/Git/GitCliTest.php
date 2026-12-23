<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * E-89 (php-dup-finder-once-089) — the pacing inside GitCli's deadline
 * pump is a portable usleep(20_000), not a stream_select slice.
 *
 * The pre-fix wait was @stream_select($r, $w, $e, 0, 50_000): on hosts
 * whose stream_select cannot poll proc_open pipes (the documented
 * Windows no-op — immediate return or false, per the PHP manual), the
 * @-suppression let the loop re-enter fread/feof at full speed for the
 * whole deadline window, burning a core per git child across the
 * blame/diff/apply surface. ApplyExtractor::lintFile already rode the
 * correct in-repo posture (a 20 ms sleep inside its deadline loop);
 * this adopts it, so the pacing no longer depends on the platform's
 * pipe-select semantics at all.
 *
 * The pins drive the real public entry (GitCli::run) over fixture
 * children named exactly 'git' on a test-scoped PATH (the roster-S25
 * harness shape GitCliDeadlineTest established) — no real git needed,
 * so they hold on hosts where git is absent.
 *
 * Honest scope of the CPU smoke: it is a smoke with the generous
 * thresholds the plan's acceptance names, not a Windows repro. On Linux
 * the old select waited properly, so this pin cannot redden against the
 * pre-fix code HERE; what it does redden against is the regression
 * axis of this posture — a pacing-less quiet spin (select deleted
 * without the sleep, or a future wait that returns at once) — which on
 * the defect's own hosts measures ~wall-clock CPU versus the sleep
 * posture's single-digit milliseconds.
 */
final class GitCliTest extends TestCase
{
    /**
     * Deadline parity under the pacing sleep: a child that writes a
     * known prefix and then stays quiet past the bound must be KILLED
     * AT the deadline — the 20 ms polls may not smear the cut — and
     * the 124 answer must carry exactly the arrived bytes.
     *
     * Mutation reading: pacing that overshoots (a sleep competing with
     * the window, or a deadline check moved off the loop head) pushes
     * the kill outside the generous [1.45, 2.5] band around the 1.5 s
     * bound; a pump that completed on a quiet empty-read would answer
     * code 0 and redden the code and stdout pins instead.
     */
    public function testSlowChildIsKilledAtTheDeadlineAcrossThePacingSleeps(): void
    {
        $script = 'fwrite(STDOUT, "paced-prefix");'
            . ' usleep(8_000_000);';

        $start = microtime(true);
        [$stdout, $stderr, $code] = self::runFakeGit($script, 1.5);
        $elapsed = microtime(true) - $start;

        self::assertSame(GitCli::CODE_TIMEOUT, $code,
            'a quiet slow child is cut by the deadline, not waited out by the pacing');
        self::assertSame('paced-prefix', $stdout,
            'the kill keeps the deadline arm\'s carriage promise across the pacing polls');
        self::assertSame('git timed out after 1.5s', $stderr,
            'the canonical timeout grammar is unchanged by the pacing posture');
        self::assertGreaterThanOrEqual(1.45, $elapsed,
            'the kill may not precede the deadline itself');
        self::assertLessThan(2.5, $elapsed,
            'the kill lands at the 1.5 s deadline within the polling slack, '
            . 'not smeared by the child\'s own 8 s quiet');
    }

    /**
     * Parity control — the sleep may pace the WAIT, never the ANSWER.
     * A slow-but-alive child that trickles across several quiet polls
     * (5 x 8 KiB at 120 ms spacing, ~0.6 s total, well inside the 5 s
     * bound) must complete exactly: every chunk arrives through the
     * pacing sleeps, EOF is honoured, and the child's own exit code
     * passes through.
     *
     * Mutation reading: a pump that kills on the first quiet poll (the
     * sleep mistaken for the deadline) or drops bytes between polls
     * reddens the code or the 40 KiB census; fwrite(STDOUT, ...) is the
     * direct unbuffered fd write, so each chunk provably sits in the
     * pipe long before the deadline — there is no legitimate early cut.
     */
    public function testTrickleAcrossManyQuietPollsCompletesWithEveryByte(): void
    {
        $script = 'for ($i = 0; $i < 5; $i++) {'
            . ' fwrite(STDOUT, str_repeat("x", 8192));'
            . ' usleep(120_000);'
            . ' }';

        [$stdout, $stderr, $code] = self::runFakeGit($script, 5.0);

        self::assertSame(0, $code,
            'a child done in << the deadline keeps its own exit code across the pacing: ' . $stderr);
        self::assertSame(5 * 8192, strlen($stdout),
            'every trickle chunk survives the quiet polls — the pacing sleeps between them, it never eats them');
    }

    /**
     * Generous CPU-time-delta smoke (the plan's acceptance): a child
     * that emits nothing for ~0.7 s and then exits must NOT cost the
     * parent CPU proportional to that quiet window. The spin posture
     * (a wait that returns at once) measures roughly one core through
     * the window in RUSAGE_SELF; the sleep posture spends its polls in
     * single-digit milliseconds and sleeps the rest in the kernel.
     * RUSAGE_SELF is the parent-only ledger — the child's own boot CPU
     * rides RUSAGE_CHILDREN and never pollutes this delta.
     */
    public function testQuietWaitDoesNotBurnCpu(): void
    {
        if (!function_exists('getrusage')) {
            self::markTestSkipped('getrusage() is POSIX-only; the spin this smoke bounds is unmeasurable without it');
        }

        $script = 'usleep(700_000);';

        $before = getrusage();
        $start  = microtime(true);
        [, $stderr, $code] = self::runFakeGit($script, 5.0);
        $wall  = microtime(true) - $start;
        $after = getrusage();

        self::assertSame(0, $code, 'the quiet child completed normally; the wait was pure pacing: ' . $stderr);
        self::assertGreaterThanOrEqual(0.5, $wall,
            'the child really sat quiet — this is the window a spin would have burned');

        $cpu = self::cpuSeconds($after) - self::cpuSeconds($before);
        self::assertLessThan(0.35, $cpu,
            'the parent spent far less CPU than the quiet window (generous sleep-vs-spin '
            . 'discriminator: a busy-spin measures ~' . round($wall, 2) . 's here)');
    }

    /**
     * Combined user+system CPU seconds from a getrusage() row. The keys
     * are the flat dotted spellings PHP returns on POSIX hosts
     * (ru_utime.tv_sec/usec, ru_stime.tv_sec/usec).
     *
     * @param array<string,int> $usage
     */
    private static function cpuSeconds(array $usage): float
    {
        return ((float) $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000)
            + ((float) $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1_000_000);
    }

    /**
     * The roster-S25 harness shape (as established in GitCliDeadlineTest):
     * the transport is git-only, so fixture children ride a binary named
     * exactly 'git' (shebang + PHP_BINARY) through a test-scoped PATH
     * swap, driven end-to-end through the real public entry GitCli::run.
     *
     * @param string $body PHP source the fake git executes as its program
     * @return array{0: string, 1: string, 2: int}
     */
    private static function runFakeGit(string $body, float $timeoutSeconds): array
    {
        $dir = sys_get_temp_dir() . '/phpdup_e89_' . uniqid('gb', true);
        mkdir($dir, 0o777, true);
        $git = $dir . '/git';
        file_put_contents($git, '#!' . PHP_BINARY . "\n<?php\n" . $body . "\n");
        chmod($git, 0755);

        $oldPath = getenv('PATH');
        putenv('PATH=' . $dir);
        try {
            return GitCli::run(['git', '--e-89-fixture'], $timeoutSeconds);
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($git);
            @rmdir($dir);
        }
    }
}
