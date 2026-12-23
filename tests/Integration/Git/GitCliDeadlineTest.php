<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * once-S66 (php-dup-finder-once-136) — the deadline is checked PER READ
 * ITERATION and streaming output is capped at MAX_OUTPUT_BYTES total.
 *
 * The pre-fix pump looked at the clock only when a read came back empty,
 * so a child that streamed without pausing was never cut at the deadline:
 * it outran the clock and its bytes accumulated unbounded against the
 * class's own contract ('every invocation runs against a wall-clock
 * DEADLINE … must degrade to the honest unmeasurable posture, never
 * hang', class docblock — re-derived on current numbering at the
 * 'On top of that transport' paragraph). These pins run through the
 * real venue (GitCli::run's public entry end-to-end) over fixture
 * children — no real-git dependency, so they hold on hosts where git
 * is absent. roster-S25 (roster-048) made the transport git-only, so
 * the stall/stream children are now fixtures named exactly 'git' on a
 * test-scoped PATH (see runFakeGit) instead of `php -r` argv: same
 * public-entry coverage, guard-compliant argv. They prove BOTH
 * watchdog arms fire mid-stream, plus the three-way error taxonomy
 * stays honest: 127 = could not launch, 124 = ran too long,
 * 141 = talked too much.
 */
final class GitCliDeadlineTest extends TestCase
{
    /** Bytes per iteration for the steady trickle child (4 KiB). */
    private const STEADY_CHUNK = 4096;

    /** Iterations for the steady trickle child: >= 3.2 s of live stream. */
    private const STEADY_ITERATIONS = 800;

    /** Total bytes the steady child will produce if never cut (3.125 MiB). */
    private const STEADY_TOTAL_BYTES = self::STEADY_CHUNK * self::STEADY_ITERATIONS;

    /** Exact byte total the saturating child emits: 2x MAX_OUTPUT_BYTES. */
    private const RUNAWAY_TOTAL_BYTES = 2 * GitCli::MAX_OUTPUT_BYTES;

    /**
     * Acceptance 1 — a child emitting steadily under a 0.5 s deadline is
     * killed AT the deadline, not on stream end. The trickler stays far
     * under the byte cap (3.125 MiB vs 64 MiB) so only the clock can cut
     * it, and its own stream ends no earlier than ~3.2 s after launch,
     * so a [0.45, 1.5] s kill window + a code-124 answer + a consumed
     * census under the child's full output jointly prove 'cut mid-stream,
     * at the deadline'.
     *
     * Mutation reading: reverting the deadline to a post-stream check
     * (the once-136 shape) makes this child run to completion — code 0,
     * >= 3.2 s elapsed, the full 3.2 MiB consumed — and reddens the
     * code, the wall-clock ceiling and the bytes census. The per-byte
     * overhead claim is honest by shape: one clock read per iteration
     * (per up-to-64 KiB chunk), never per byte.
     */
    public function testSteadyStreamerIsCutAtTheDeadlineNotAtStreamEnd(): void
    {
        $script = 'for ($i = 0; $i < ' . self::STEADY_ITERATIONS . '; $i++) {'
            . ' echo str_repeat("x", ' . self::STEADY_CHUNK . ');'
            . ' usleep(4000);'
            . ' }';

        $start = microtime(true);
        [$stdout, $stderr, $code] = self::runFakeGit($script, 0.5);
        $elapsed = microtime(true) - $start;

        self::assertSame(GitCli::CODE_TIMEOUT, $code,
            'a streaming child must be cut by the deadline, not read to stream end');
        self::assertSame('git timed out after 0.5s', $stderr,
            'the deadline arm keeps its exact error grammar (consumers route on it)');
        self::assertGreaterThanOrEqual(0.45, $elapsed,
            'the kill may not precede the deadline itself');
        self::assertLessThan(1.5, $elapsed,
            'the kill lands at the 0.5 s deadline, not at the child\'s >= 3.2 s stream end');
        self::assertLessThan(self::STEADY_TOTAL_BYTES, strlen($stdout),
            'bytes consumed at the cut are a strict prefix — killed before stream end '
            . '(0 is admissible only on a pathologically slow boot; never the full stream)');
        self::assertLessThanOrEqual(1_500_000, strlen($stdout),
            'the deadline arm returns what arrived inside the window (~500 KB at 0.5 s)');
    }

    /**
     * Cap arm — a saturating child whose total output exceeds
     * MAX_OUTPUT_BYTES is killed AT THE CAP while the deadline is still
     * far away (10 s), and the truncated stream is REFUSED ('' stdout):
     * past the cap the answer is neither trustworthy nor a sane memory
     * spend, so the honest posture is a loud distinct failure, not a
     * possibly-complete-looking prefix.
     *
     * Mutation reading: deleting the in-loop cap (or checking it only
     * after stream end) leaves this child completing at code 0 with the
     * full 128 MiB consumed — reddening code, stdout, stderr-text.
     */
    public function testSaturatingChildIsKilledAtTheByteCapWithTheDeadlineStillFarAway(): void
    {
        $script = 'for ($i = 0; $i < 2048; $i++) { echo str_repeat("x", 65536); }';

        $start = microtime(true);
        [$stdout, $stderr, $code] = self::runFakeGit($script, 10.0);
        $elapsed = microtime(true) - $start;

        self::assertSame(GitCli::CODE_OUTPUT_LIMIT, $code,
            'a child streaming past the cap is killed on the cap, its own error class');
        self::assertSame('', $stdout,
            'the cap arm refuses the truncated answer — no bytes handed back');
        self::assertStringContainsString((string) GitCli::MAX_OUTPUT_BYTES, $stderr,
            'the refusal names the cap number it enforced');
        self::assertStringContainsString('cap', $stderr);
        self::assertLessThan(8.0, $elapsed,
            'the cap cut the child well before the 10 s deadline could (124 vs 141 arbiter)');
    }

    /**
     * Acceptance 2 — the three failure classes stay DISTINGUISHABLE and
     * no code is collapsed: 127 is spawn failure, 124 is deadline kill,
     * 141 is cap kill; their stderr grammars are pairwise distinct.
     * The 127 arm is exercised behaviourally (a binary that cannot
     * launch); 124 and 141 grammars are asserted from their arms'
     * message shape so the taxonomy holds against text-matching
     * consumers, not just constant values.
     */
    public function testTheThreeFailureClassesStayDistinguishable(): void
    {
        self::assertSame(124, GitCli::CODE_TIMEOUT);
        self::assertSame(127, GitCli::CODE_NO_LAUNCH);
        self::assertSame(141, GitCli::CODE_OUTPUT_LIMIT,
            'the cap arm carries its own number (the SIGPIPE idiom: 128+13, '
            . 'a child writing into a pipe its reader closed)');

        [, $spawnStderr, $spawnCode] = self::runWithoutGitOnPath();
        self::assertSame(GitCli::CODE_NO_LAUNCH, $spawnCode,
            'a child that cannot launch stays 127 — not folded into either kill arm');
        self::assertStringContainsString('could not launch', $spawnStderr);

        $deadlineText = 'git timed out after 0.5s';
        $capText      = 'git output exceeded the ' . GitCli::MAX_OUTPUT_BYTES . ' byte cap; '
            . 'the child was killed mid-stream';
        self::assertNotSame($deadlineText, $capText);
        foreach ([$deadlineText, $capText] as $killText) {
            self::assertStringNotContainsString('could not launch', $killText,
                'kill grammars must not launder the spawn-failure class');
        }
        self::assertStringNotContainsString('cap', $deadlineText);
        self::assertStringNotContainsString('timed out', $capText);
    }

    /**
     * Control — a fast, well-behaved child that finishes inside both
     * bounds still completes exactly: the new per-iteration checks may
     * not over-kill (this is the sibling of the transport test's
     * closed-pipe-EOF completion pin).
     */
    public function testWellBehavedStreamCompletesUntouchedUnderBothWatchdogs(): void
    {
        $script = 'echo str_repeat("x", ' . self::STEADY_TOTAL_BYTES . ');';

        [$stdout, $stderr, $code] = self::runFakeGit($script, 5.0);

        self::assertSame(0, $code, 'a child done in << deadline returns its own exit code: ' . $stderr);
        self::assertSame(self::STEADY_TOTAL_BYTES, strlen($stdout),
            'the full stream is handed back untouched');
    }

    /**
     * roster-S26 (fixes roster-050) — the 124 arm CARRIES the partial
     * stdout, deterministically. A child writes a known stdout prefix and
     * a known stderr payload, then hangs quietly past the deadline: slot 0
     * must hold EXACTLY the arrived stdout bytes (the class docblock's
     * 'with whatever stdout arrived before the deadline' promise — the
     * value leg once-S66's [outcome, buffer] pump restored over the
     * pre-S66 null-discarding arm), and slot 1 must hold the canonical
     * timeout grammar: the scratch read-and-drop reads the stderr file,
     * discards its bytes and replaces them with the message (consumers
     * route on that text; the child's stderr is refused by design). The
     * code stays 124 — timed-out-with-partial never reclassifies.
     *
     * Why this pin exists next to the trickler's census: the steady-
     * streamer test deliberately admits a zero-byte answer on a
     * pathologically slow boot ('0 is admissible'), so reverting the
     * deadline arm to discard the buffer would leave it GREEN. Strict
     * byte equality here is what makes carriage load-bearing: mutation
     * M1 (deadline arm returns '' — the roster-050 shape) reddens ONLY
     * this pin, proving the hole this step plugs.
     */
    public function testTimedOutChildCarriesArrivedStdoutAndDropsScratchStderr(): void
    {
        $script = 'echo "partial-prefix-A";'
            . ' fwrite(STDERR, "scratch-payload-B");'
            . ' sleep(10);';

        [$stdout, $stderr, $code] = self::runFakeGit($script, 1.5);

        self::assertSame(GitCli::CODE_TIMEOUT, $code,
            'a child that writes then hangs stays in the 124 class — carriage never reclassifies the timeout');
        self::assertSame('partial-prefix-A', $stdout,
            'the 124 arm carries exactly the stdout bytes that arrived before the kill (docblock contract, roster-050)');
        self::assertSame('git timed out after 1.5s', $stderr,
            'the timeout arm reads the stderr scratch and DROPS it: the canonical grammar is the answer, not the child payload');
        self::assertStringNotContainsString('scratch-payload-B', $stderr,
            'the dropped scratch payload must not leak through the timeout grammar');
    }

    /**
     * roster-S25 (roster-048) harness shape: the transport is git-only now,
     * so the stall/stream children ride a fixture binary named exactly
     * 'git' (shebang + PHP_BINARY) through a test-scoped PATH swap, driven
     * end-to-end through the real public entry GitCli::run — the pins keep
     * their git-free host promise (a real git is never invoked here).
     *
     * @param string $body PHP source the fake git executes as its program
     * @return array{0: string, 1: string, 2: int}
     */
    private static function runFakeGit(string $body, float $timeoutSeconds): array
    {
        $dir = sys_get_temp_dir() . '/phpdup_s25d_' . uniqid('gb', true);
        mkdir($dir, 0o777, true);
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

    /**
     * The 127 spawn-failure arm under the guard: argv stays git-first (the
     * guard passes) but NO launchable 'git' binary exists on a test-scoped
     * PATH, so the execvp/posix_spawn leg still answers the documented
     * launch-failure shape behaviourally.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private static function runWithoutGitOnPath(): array
    {
        $dir = sys_get_temp_dir() . '/phpdup_s25d_' . uniqid('empty', true);
        mkdir($dir, 0o777, true);

        $oldPath = getenv('PATH');
        putenv('PATH=' . $dir);
        try {
            return self::runQuietly(['git', '--version']);
        } finally {
            putenv('PATH=' . $oldPath);
            @rmdir($dir);
        }
    }

    /**
     * GitCli::run across the spawn-failure arm without the E_WARNING that
     * proc_open() raises for a missing binary tripping the repo's
     * failOnWarning posture: the transport handles the documented 127
     * refusal, so only its own spawn warning is swallowed; every other
     * error falls through to PHPUnit unchanged.
     *
     * @param list<string> $argv
     * @return array{0: string, 1: string, 2: int}
     */
    private static function runQuietly(array $argv): array
    {
        set_error_handler(static function (int $severity, string $message): bool {
            return $severity === E_WARNING && str_contains($message, 'proc_open');
        });
        try {
            return GitCli::run($argv);
        } finally {
            restore_error_handler();
        }
    }
}
