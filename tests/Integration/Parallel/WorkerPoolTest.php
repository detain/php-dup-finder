<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application;
use Phpdup\Util\Framing;
use SugarCraft\Async\ForkChannel;

final class WorkerPoolTest extends TestCase
{
    public function testDetectsCpuCount(): void
    {
        $n = WorkerPool::detectCpuCount();
        $this->assertGreaterThanOrEqual(1, $n);
    }

    public function testDetectCpuCountMemoizes(): void
    {
        // Force a known env value to avoid static-cache pollution from previous tests.
        $original = getenv('PHPDUP_WORKERS');
        putenv('PHPDUP_WORKERS=7');

        try {
            $first  = WorkerPool::detectCpuCount();
            $second = WorkerPool::detectCpuCount();

            $this->assertSame($first, $second);
            $this->assertSame(7, $first);
        } finally {
            // Restore original env state so subsequent tests are unaffected.
            if ($original === false) {
                putenv('PHPDUP_WORKERS');
            } else {
                putenv("PHPDUP_WORKERS=$original");
            }
        }
    }

    public function testDetectCpuCountNeverCallsNprocWhenEnvSet(): void
    {
        // When PHPDUP_WORKERS is set to a value > 0, nproc must never be invoked.
        // Use a value (99) that cannot match any real machine CPU count.
        $original = getenv('PHPDUP_WORKERS');
        putenv('PHPDUP_WORKERS=99');

        try {
            $result = WorkerPool::detectCpuCount();

            // The result must be the env value (99), proving nproc was bypassed.
            // If nproc were called, the result would be the actual CPU count (≥1, most likely ≠99).
            $this->assertSame(99, $result);
        } finally {
            if ($original === false) {
                putenv('PHPDUP_WORKERS');
            } else {
                putenv("PHPDUP_WORKERS=$original");
            }
        }
    }

    public function testRunStreamingSerialFallbackForSmallInputs(): void
    {
        $pool = new WorkerPool(workers: 4);
        $gen = $pool->runStreaming([1, 2, 3], static fn(array $batch) => array_map(static fn($x) => $x * 2, $batch));
        $this->assertSame([2, 4, 6], iterator_to_array($gen, false));
    }

    public function testRunStreamingYieldsAcrossWorkers(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $pool = new WorkerPool(workers: 3);
        $gen = $pool->runStreaming(range(1, 30), static function (array $batch) {
            // Generator-returning task — streams each result as it's produced.
            foreach ($batch as $x) {
                yield $x * 10;
            }
        });
        $out = iterator_to_array($gen, false);
        sort($out);
        $expected = array_map(static fn($x) => $x * 10, range(1, 30));
        $this->assertSame($expected, $out);
    }

    public function testRunStreamingPropagatesChildException(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $pool = new WorkerPool(workers: 2);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Worker .* failed: boom/');
        $gen = $pool->runStreaming(range(1, 20), static function (array $batch) {
            throw new \RuntimeException('boom');
        });
        iterator_to_array($gen);
    }

    public function testRunStreamingHandlesArrayReturningTask(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $pool = new WorkerPool(workers: 2);
        // Array-returning task is also acceptable — runStreaming treats it as iterable.
        $gen = $pool->runStreaming(range(1, 16), static fn(array $batch) => array_map(static fn($x) => "item-$x", $batch));
        $out = iterator_to_array($gen, false);
        sort($out);
        $expected = array_map(static fn($x) => "item-$x", range(1, 16));
        sort($expected);
        $this->assertSame($expected, $out);
    }

    public function testRunStreamingWithEmptyInputCleansUpGracefully(): void
    {
        $pool = new WorkerPool(workers: 4);
        $taskCalled = false;
        $gen = $pool->runStreaming([], static function (array $batch) use (&$taskCalled) {
            $taskCalled = true;
            return $batch;
        });
        $result = iterator_to_array($gen, false);
        $this->assertFalse($taskCalled);
        $this->assertSame([], $result);
    }

    public function testRunStreamingWithSmallInputFallsBackToSerial(): void
    {
        $pool = new WorkerPool(workers: 4);
        $gen = $pool->runStreaming([1, 2, 3, 4, 5, 6, 7], static fn(array $batch) => array_map(static fn($x) => $x * 3, $batch));
        $out = iterator_to_array($gen, false);
        sort($out);
        $this->assertSame([3, 6, 9, 12, 15, 18, 21], $out);
    }

    // ── shell-S10: child lifecycle (shell-005, shell-028, shell-038) ─────
    //
    // Fork-zone pins below are hermetic: bounded child counts (the ceiling
    // test forces PHPDUP_WORKERS=2 so the fork set is 8 or fewer), no sleeps
    // and no timing races — every awaited event is a waitpid/EOF the pool
    // itself guarantees, so CI matrix runners cannot flake on scheduling.
    // Sole exceptions: the wedged-grace pin and the late-exit pin
    // (once-S12) deliberately wait out a scaled verification grace
    // (setVerifyGraceScale seam) — the first because a SIGSTOPped child
    // stays stopped, the second because its whole point is a child that
    // legitimately outlives the collect window. Both outcomes are
    // monotone; only their clocks are real.

    /** Restore PHPDUP_WORKERS exactly as it was (same idiom as the header tests). */
    private function withCpuEnv(string $value, callable $body): void
    {
        $original = getenv('PHPDUP_WORKERS');
        putenv("PHPDUP_WORKERS=$value");
        try {
            $body();
        } finally {
            if ($original === false) {
                putenv('PHPDUP_WORKERS');
            } else {
                putenv("PHPDUP_WORKERS=$original");
            }
        }
    }

    public function testWorkersCeilingAndClampFollowDetectedCpuCount(): void
    {
        $this->assertSame(4, WorkerPool::WORKERS_CEILING_MULTIPLIER);
        $this->withCpuEnv('2', function (): void {
            $this->assertSame(8, WorkerPool::workersCeiling());
            $this->assertSame(8, WorkerPool::clampWorkers(100000), 'oversized request clamps to the ceiling');
            $this->assertSame(5, WorkerPool::clampWorkers(5), 'a request at-or-below the ceiling passes through');
            $this->assertSame(8, WorkerPool::clampWorkers(8), 'the ceiling boundary itself passes through');
            $this->assertSame(1, WorkerPool::clampWorkers(0), 'auto never clamps below one');
            $this->assertSame(1, WorkerPool::clampWorkers(1), 'the serial posture is untouched by the clamp');
        });
    }

    public function testSigkilledChildMidChunkThrowsInsteadOfSilentDrop(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $seen = [];
            $caught = null;
            try {
                foreach ($pool->runStreaming(range(1, 16), static function (array $batch): \Generator {
                    if (in_array(1, $batch, true)) {
                        // The killer child: deliver two COMPLETE frames, then
                        // die like an OOM-killer would — no sentinel, no catch.
                        yield 'pre-kill-1';
                        yield 'pre-kill-2';
                        posix_kill(getmypid(), SIGKILL);
                        yield 'never-reached';
                    }
                    foreach ($batch as $x) {
                        yield 'ok-' . $x;
                    }
                }) as $record) {
                    $seen[] = $record;
                }
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, 'a SIGKILLed child must fail loud, not drop its chunk silently');
            $this->assertMatchesRegularExpression('/Worker \d+ was killed by signal 9 \(SIGKILL\) mid-chunk/', $caught->getMessage());
            // Complete frames written before the death still arrive — the fix
            // fails loud WITHOUT dropping streamed data (the old code path
            // discarded the whole partial buffer).
            $this->assertContains('pre-kill-1', $seen);
            $this->assertContains('pre-kill-2', $seen);
            $this->assertNotContains('never-reached', $seen);
        });
    }

    public function testCleanChildExitWithoutSentinelThrows(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $caught = null;
            try {
                iterator_to_array($pool->runStreaming(range(1, 16), static function (array $batch) {
                    if (in_array(1, $batch, true)) {
                        // exit(0) short-circuits the sentinel write: status
                        // clean, contract violated — exactly the old silent
                        // drop the sentinel check retires.
                        exit(0);
                    }
                    return $batch;
                }), false);
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, 'a sentinel-less exit(0) must throw');
            $this->assertMatchesRegularExpression('/Worker \d+ exited cleanly without its __done sentinel/', $caught->getMessage());
        });
    }

    public function testNonzeroChildExitWithoutFrameThrows(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $caught = null;
            try {
                iterator_to_array($pool->runStreaming(range(1, 16), static function (array $batch) {
                    if (in_array(1, $batch, true)) {
                        exit(3); // dies nonzero with no __error frame
                    }
                    return $batch;
                }), false);
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, 'a nonzero exit with no __error frame must throw');
            $this->assertMatchesRegularExpression('/Worker \d+ exited with status 3 mid-chunk/', $caught->getMessage());
        });
    }

    /**
     * once-S12 (php-dup-finder-once-031): the reclassification pin. A child
     * finishes its contract — every record PLUS the __done sentinel through
     * the wire, socket closed — then takes longer than the collect grace to
     * exit (destructor, flush, shutdown handlers; pinned here as a sleep
     * inside the shutdown sequence). The verification pass re-classifies by
     * sentinel presence BEFORE escalating: the bounded ladder still runs
     * (the grace windows are never widened) and its SIGTERM lands on the
     * slow exit — and the reaped signal death reads as SUCCESS. The pre-fix
     * shape was the vendor-corpus false alarm: `bin/phpdup analyze vendor`
     * streamed every result, then died exit 1 on "killed by signal 15
     * (SIGTERM) after its __done sentinel". The sleep (1.2 s) outlives the
     * scaled collect grace (0.5 s) but dies at the SIGTERM leg, so the reaped
     * status is GUARANTEED to be the signal-after-sentinel shape the old
     * verdict refused — this pin goes red the moment the refusal returns.
     */
    public function testLateExitAfterSentinelKilledByGraceSigtermIsNotAFailure(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool   = new WorkerPool(workers: 2);
            $caught = null;
            $seen   = [];
            // Scale the production graces (5/2/2 s) down to 0.5/0.2/0.2 s;
            // the slow child sleeps 1.2 s inside shutdown, so it cannot
            // reach a clean exit before the collect grace expires.
            WorkerPool::setVerifyGraceScale(0.1);
            try {
                foreach ($pool->runStreaming(range(1, 16), static function (array $batch): array {
                    if (in_array(1, $batch, true)) {
                        // exit(0) runs shutdown functions AFTER the pool
                        // wrote __done and closed the child socket: the
                        // parent drains this stream through the sentinel,
                        // so the sleeper is met only in the verification
                        // pass — the exact once-031 surface.
                        register_shutdown_function(static function (): void {
                            usleep(1_200_000);
                        });
                    }
                    return $batch;
                }) as $record) {
                    $seen[] = $record;
                }
            } catch (\RuntimeException $e) {
                $caught = $e;
            } finally {
                WorkerPool::setVerifyGraceScale(null);
            }
            $this->assertNull($caught, 'a slow exit after the sentinel must not fail a completed stream (once-031)');
            $this->assertCount(16, $seen, 'the whole stream is delivered despite the late exit');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    /**
     * shell-S10 fix (review L-2) + once-S12 (php-dup-finder-once-031): a
     * child that stops on the way out — AFTER its __done sentinel, so the
     * drain loop ends cleanly and the exit-status verification pass is what
     * meets it — is still cleared inside the bounded collect escalation,
     * never as an infinite blocking wait (a SIGSTOPped child cannot
     * acknowledge SIGTERM; only the SIGKILL leg, which the kernel delivers
     * through the stop, clears it). What the reclassification changed is
     * the MEANING of that outcome: the chunk was fully delivered, so the
     * wedge is process-table hygiene and the run SUCCEEDS — the pre-fix
     * shape refused it with "killed … after its __done sentinel", the
     * sibling of the vendor false alarm pinned above.
     */
    public function testWedgedChildAfterSentinelIsClearedWithinBoundedGraceWithoutFailingRun(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool   = new WorkerPool(workers: 2);
            $start  = microtime(true);
            $caught = null;
            $seen   = [];
            // Scale the production graces (5/2/2 s) down to 0.5/0.2/0.2 s.
            WorkerPool::setVerifyGraceScale(0.1);
            try {
                foreach ($pool->runStreaming(range(1, 16), static function (array $batch): array {
                    if (in_array(1, $batch, true)) {
                        // exit(0) runs shutdown functions AFTER the harness
                        // wrote __done and closed the child socket: the
                        // parent drains this stream through the sentinel, so
                        // the stopped child is met only in the verification
                        // pass — the exact L-2 surface.
                        register_shutdown_function(static function (): void {
                            posix_kill(getmypid(), SIGSTOP);
                        });
                    }
                    return $batch;
                }) as $record) {
                    $seen[] = $record;
                }
            } catch (\RuntimeException $e) {
                $caught = $e;
            } finally {
                WorkerPool::setVerifyGraceScale(null);
            }
            $elapsed = microtime(true) - $start;
            $this->assertNull($caught, 'a wedged POST-SENTINEL child must not refuse a completed run (once-031)');
            $this->assertCount(16, $seen, 'the whole stream is delivered despite the wedge');
            // The escalated windows still bound the wait (total 0.9 s); a
            // regression to the unbounded blocking wait cannot fail THIS
            // assertion — it hangs the test and turns red via the runner's
            // outer timeout instead; the 15 s ceiling only absorbs slow-CI
            // scheduling jitter on the live path.
            $this->assertLessThan(15.0, $elapsed, 'bounded escalation must land far inside an infinite hang');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testSocketPairFailureAfterPartialSpawnReapsChildrenAndLeaksNoFds(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        if (!is_dir('/proc/self/fd')) {
            $this->markTestSkipped('needs /proc/self/fd for the fd-litter census');
        }
        $this->withCpuEnv('2', function (): void {
            $fdsBefore = count(scandir('/proc/self/fd'));
            $calls = 0;
            // Real pairs for the first two workers, then a forced failure at
            // worker 3 of 4 — shell-028's exact "mid-loop throw with a partial
            // live set" shape, driven through the seam.
            WorkerPool::setSocketPairFactory(static function () use (&$calls) {
                $calls++;
                if ($calls > 2) {
                    return false;
                }
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                return $pair === false ? false : [$pair[0], $pair[1]];
            });
            $caught = null;
            try {
                $pool = new WorkerPool(workers: 4);
                try {
                    iterator_to_array($pool->runStreaming(range(1, 32), static fn(array $batch): array => $batch), false);
                } catch (\RuntimeException $e) {
                    $caught = $e;
                }
            } finally {
                WorkerPool::setSocketPairFactory(null);
            }
            $this->assertSame(3, $calls, 'the fork loop must have reached worker 3 before failing');
            $this->assertNotNull($caught, 'a forced socketpair failure must surface to the consumer');
            $this->assertMatchesRegularExpression(
                '/stream_socket_pair failed before worker 3 of 4 could start \(2 already spawned\)/',
                $caught->getMessage(),
            );
            // Parent side: both registered fds closed by the finally; the
            // failed iteration opened none; the fork-failure branch closes
            // its own pair. The count must be back at baseline.
            $this->assertSame($fdsBefore, count(scandir('/proc/self/fd')), 'no parent fd leaked by the partial fork');
            // Child side: nothing waitable survives — the finally SIGTERMed
            // and blocking-reaped the two spawned children (no zombies, no
            // orphans). Same drain-and-fail contract WireTest pins for the
            // mid-stream throw path.
            $lateReaped = [];
            for ($i = 0; $i < 64; $i++) {
                $status = 0;
                $pid    = pcntl_waitpid(-1, $status, WNOHANG);
                if ($pid === -1) {
                    break; // ECHILD: the pool reaped everything it spawned
                }
                if ($pid === 0) {
                    usleep(5000);
                    continue;
                }
                $lateReaped[] = $pid;
            }
            $this->assertSame([], $lateReaped, 'partial fork set must be fully reaped before the throw surfaces');
        });
    }

    public function testOversizedWorkersRequestIsClampedAtThePool(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            // PHPDUP_WORKERS=2 ⇒ ceiling 8. 24 items with a 100000 request:
            // unclamped that is 24 size-1 children ALL AT ONCE (shell-038);
            // clamped: exactly 8 children. Int items weigh the shell-S28
            // floor, so LPT degenerates to equal counts: 24/8 = 3 each.
            $pool = new WorkerPool(workers: 100000);
            $rows = iterator_to_array(
                $pool->runStreaming(range(1, 24), static fn(array $batch): array => [getmypid() . ':' . count($batch)]),
                false,
            );
            $this->assertCount(8, $rows, 'effective child count must equal the clamped ceiling');
            $pids = [];
            foreach ($rows as $row) {
                [$pid, $size] = explode(':', $row);
                $pids[(int)$pid] = true;
                $this->assertSame(3, (int)$size, 'fewer, bigger chunks — not one child per item');
            }
            $this->assertCount(8, $pids, 'each chunk ran in its own process');
        });
    }

    public function testWorkersRequestBelowCeilingIsNeverClamped(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            // Same shape as the clamp test with workers=3 (< ceiling 8):
            // the clamp must be inert for sane requests.
            $pool = new WorkerPool(workers: 3);
            $rows = iterator_to_array(
                $pool->runStreaming(range(1, 24), static fn(array $batch): array => [getmypid() . ':' . count($batch)]),
                false,
            );
            $this->assertCount(3, $rows);
            $pids = [];
            foreach ($rows as $row) {
                [$pid, $size] = explode(':', $row);
                $pids[(int)$pid] = true;
                $this->assertSame(8, (int)$size);
            }
            $this->assertCount(3, $pids);
        });
    }

    // ── once-S77 (once-093 / once-110): portable CPU detection ────────────
    //
    // The probe chain must never shell out (the retired shape was
    // shell_exec('nproc 2>/dev/null'): Linux-only advice, host topology in
    // quota'd containers, and a redirect cmd doesn't honor on Windows).
    // "Container with a cpu.max limit → detected == quota" is pinned here
    // through fixture /sys + /proc strings installed via the probe seam;
    // PHPDUP_WORKERS semantics are pinned as SEED-NOT-OVERRIDE — the truth
    // of `$this->workers > 0 ? $this->workers : detectCpuCount()`.

    /**
     * Run a detection scenario against fixture /sys + /proc strings.
     * PHPDUP_WORKERS is cleared so the env seed cannot short-circuit the
     * probe chain; the seam and the environment are restored in finally.
     *
     * @param array<string, string> $files path → fixture contents (anything
     *                                     not listed reads as null/absent)
     */
    private function withProbeFixtures(array $files, callable $scenario): void
    {
        $original = getenv('PHPDUP_WORKERS');
        putenv('PHPDUP_WORKERS');
        WorkerPool::setSysFileReader(static fn(string $path): ?string => $files[$path] ?? null);
        try {
            $scenario();
        } finally {
            WorkerPool::setSysFileReader(null);
            if ($original === false) {
                putenv('PHPDUP_WORKERS');
            } else {
                putenv("PHPDUP_WORKERS=$original");
            }
        }
    }

    /** @return string a /proc/cpuinfo body with $n "processor\t:" entries */
    private static function cpuinfoFixture(int $n): string
    {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= "processor\t: $i\nvendor_id\t: FakeCPU\nmodel name\t: fixture\n\n";
        }
        return $out;
    }

    public function testCpuDetectionNeverShellsOut(): void
    {
        // Static-source census (once-093): the detection path in
        // WorkerPool.php may not invoke a shell — prose mentions inside
        // comments do not count, code lines do.
        $lines  = file(__DIR__ . '/../../../src/Parallel/WorkerPool.php');
        $this->assertNotFalse($lines, 'WorkerPool source must be readable for the census');
        foreach ($lines as $no => $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//')
                || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '/*')) {
                continue; // comment lines carry the retired-shape prose
            }
            $this->assertSame(
                0,
                preg_match('/\b(shell_exec|proc_open|popen|passthru|system|exec)\s*\(/', $line),
                'line ' . ($no + 1) . ' invokes a shell execution function: ' . trim($line)
            );
        }
    }

    public function testCgroupV2QuotaBeatsHostTopology(): void
    {
        // Acceptance scenario: container with cpu.max = 2 CPUs on a
        // 64-processor host → detected == the QUOTA, not the host.
        $this->withProbeFixtures([
            '/sys/fs/cgroup/cpu.max' => "200000 100000\n",
            '/proc/cpuinfo'          => self::cpuinfoFixture(64),
        ], function (): void {
            $this->assertSame(2, WorkerPool::detectCpuCount());
            $this->assertSame(8, WorkerPool::workersCeiling(), 'the ceiling rides the quota-detected count');
        });
    }

    public function testCgroupV2PartialQuotaRoundsUp(): void
    {
        $this->withProbeFixtures([
            '/sys/fs/cgroup/cpu.max' => "180000 100000\n", // 1.8 CPUs
            '/proc/cpuinfo'          => self::cpuinfoFixture(64),
        ], function (): void {
            $this->assertSame(2, WorkerPool::detectCpuCount(), '1.8 quota CPUs become 2, not 1');
        });
    }

    public function testCgroupV2UnlimitedFallsThroughToCpuinfo(): void
    {
        $this->withProbeFixtures([
            '/sys/fs/cgroup/cpu.max' => "max 100000\n", // unlimited
            '/proc/cpuinfo'          => self::cpuinfoFixture(3),
        ], function (): void {
            $this->assertSame(3, WorkerPool::detectCpuCount());
        });
    }

    public function testCgroupV1QuotaAppliesWhenV2Absent(): void
    {
        $this->withProbeFixtures([
            '/sys/fs/cgroup/cpu/cpu.cfs_quota_us'  => "150000\n",
            '/sys/fs/cgroup/cpu/cpu.cfs_period_us' => "100000\n",
            '/proc/cpuinfo'                        => self::cpuinfoFixture(96),
        ], function (): void {
            $this->assertSame(2, WorkerPool::detectCpuCount(), 'v1 pair 1.5 CPUs rounds up to 2');
        });
    }

    public function testCgroupV1UnlimitedQuotaFallsThrough(): void
    {
        $this->withProbeFixtures([
            '/sys/fs/cgroup/cpu/cpu.cfs_quota_us'  => "-1\n", // unlimited
            '/sys/fs/cgroup/cpu/cpu.cfs_period_us' => "100000\n",
            '/proc/cpuinfo'                        => self::cpuinfoFixture(8),
        ], function (): void {
            $this->assertSame(8, WorkerPool::detectCpuCount());
        });
    }

    public function testWindowsProbeIsPortableApiNoShell(): void
    {
        // Windows path: no /proc, no /sys — NUMBER_OF_PROCESSORS answers
        // through plain getenv(), never a `nproc 2>/dev/null` cmd call.
        $original = getenv('NUMBER_OF_PROCESSORS');
        putenv('NUMBER_OF_PROCESSORS=12');
        try {
            $this->withProbeFixtures([], function (): void {
                $this->assertSame(12, WorkerPool::detectCpuCount());
            });
        } finally {
            if ($original === false) {
                putenv('NUMBER_OF_PROCESSORS');
            } else {
                putenv("NUMBER_OF_PROCESSORS=$original");
            }
        }
    }

    public function testDeclaredFallbackWhenNothingVisible(): void
    {
        // macOS/FreeBSD host with no quota: the OLD code silently answered 4
        // after a pointless shell_exec; the new chain answers the DECLARED
        // CPU_FALLBACK_COUNT after every portable probe came up empty.
        $original = getenv('NUMBER_OF_PROCESSORS');
        putenv('NUMBER_OF_PROCESSORS');
        try {
            $this->withProbeFixtures([], function (): void {
                // once-S77 r1 LOW-1: pin the VALUE as well as the chain answer —
                // the constant-relative assert below is tautological on its own,
                // so without this line flipping the constant keeps the suite
                // green while docs/CLI.md "Fallback `4`" silently drifts.
                $this->assertSame(4, WorkerPool::CPU_FALLBACK_COUNT);
                $this->assertSame(WorkerPool::CPU_FALLBACK_COUNT, WorkerPool::detectCpuCount());
            });
        } finally {
            if ($original === false) {
                putenv('NUMBER_OF_PROCESSORS');
            } else {
                putenv("NUMBER_OF_PROCESSORS=$original");
            }
        }
    }

    public function testSeamDetectionIsNeverMemoized(): void
    {
        // Fixture runs must not poison the production static cache: the
        // value must follow the seam contents, not the first answer.
        $this->withProbeFixtures(
            ['/sys/fs/cgroup/cpu.max' => "200000 100000\n"],
            function (): void {
                $this->assertSame(2, WorkerPool::detectCpuCount());
                WorkerPool::setSysFileReader(
                    static fn(string $path): ?string => $path === '/sys/fs/cgroup/cpu.max' ? "1000000 100000\n" : null
                );
                $this->assertSame(10, WorkerPool::detectCpuCount(), 'a re-installed seam must re-probe, not replay');
            }
        );
    }

    public function testCgroupV2MaxParserCases(): void
    {
        $this->assertSame(0, WorkerPool::parseCgroupV2Max(null), 'unreadable file reads as no-quota');
        $this->assertSame(0, WorkerPool::parseCgroupV2Max(''), 'empty body is malformed, not zero CPUs');
        $this->assertSame(0, WorkerPool::parseCgroupV2Max("max 100000\n"), 'unlimited');
        $this->assertSame(0, WorkerPool::parseCgroupV2Max("0 100000\n"), 'non-positive quota is no quota');
        $this->assertSame(0, WorkerPool::parseCgroupV2Max("200000 0\n"), 'zero period is garbage');
        $this->assertSame(0, WorkerPool::parseCgroupV2Max("nonsense\n"), 'malformed bodies keep probing');
        $this->assertSame(1, WorkerPool::parseCgroupV2Max("100000 100000\n"), 'whole CPU');
        $this->assertSame(1, WorkerPool::parseCgroupV2Max("25000 100000\n"), 'quarter CPU rounds up to 1');
        $this->assertSame(3, WorkerPool::parseCgroupV2Max("250000 100000\n"), '2.5 rounds up to 3');
    }

    public function testCgroupV1QuotaParserCases(): void
    {
        $this->assertSame(0, WorkerPool::parseCgroupV1Quota(null, '100000'), 'missing quota file');
        $this->assertSame(0, WorkerPool::parseCgroupV1Quota('-1', null), 'missing period file');
        $this->assertSame(0, WorkerPool::parseCgroupV1Quota('-1', '100000'), 'unlimited v1 quota');
        $this->assertSame(0, WorkerPool::parseCgroupV1Quota('150000', '0'), 'zero period is garbage');
        $this->assertSame(0, WorkerPool::parseCgroupV1Quota('nonsense', '100000'), 'non-numeric is no quota');
        $this->assertSame(2, WorkerPool::parseCgroupV1Quota("150000\n", "100000\n"), '1.5 rounds up');
        $this->assertSame(4, WorkerPool::parseCgroupV1Quota("400000", "100000"), 'whole multiple stays whole');
    }

    public function testParseCpuinfoCases(): void
    {
        $this->assertSame(0, WorkerPool::parseCpuinfo(null), 'unreadable /proc/cpuinfo');
        $this->assertSame(0, WorkerPool::parseCpuinfo('vendor_id : no processors here'), 'no entries');
        $this->assertSame(3, WorkerPool::parseCpuinfo(self::cpuinfoFixture(3)));
    }

    public function testEnvSeedNeverOverridesExplicitWorkers(): void
    {
        // once-110 seed-not-override: PHPDUP_WORKERS seeds the AUTO count
        // (and the ceiling), but an explicit request always wins over it.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            // Seed says 2; the explicit request says 5 (≤ ceiling 8). If
            // the seed OVERRODE, we would fork 2 children of 8; truth: 5
            // children of 3 over 15 items.
            $pool = new WorkerPool(workers: 5);
            $rows = iterator_to_array(
                $pool->runStreaming(range(1, 15), static fn(array $batch): array => [getmypid() . ':' . count($batch)]),
                false,
            );
            $this->assertCount(5, $rows, 'the explicit workers=5 must beat the PHPDUP_WORKERS=2 seed');
            $pids = [];
            foreach ($rows as $row) {
                [$pid, $size] = explode(':', $row);
                $pids[(int)$pid] = true;
                $this->assertSame(3, (int)$size);
            }
            $this->assertCount(5, $pids, 'five real children — proof the request was honored');
        });
    }

    // ── shell-S11 (php-dup-finder-shell-011): the reworked decode guard ───
    //
    // decodeFrame is private static; the reflection seam is the pattern
    // WorkerPoolWireTest already uses for the corrupt-frame path. These
    // pins exercise the GUARD CHAIN (class-header gate → unserialize →
    // graph walk on suspect frames) without forking — the end-to-end
    // fork regressions for the same verdicts live in WorkerPoolWireTest
    // (top-level and nested-in-Block poison), and they must stay green:
    // the message still carries 'allow-list' and the offending class
    // name.

    /** @param list<class-string> $allowList */
    private function invokeDecodeFrame(int $idx, string $payload, array $allowList): mixed
    {
        $ref = new \ReflectionMethod(WorkerPool::class, 'decodeFrame');
        // No setAccessible(): it has been a no-op since PHP 8.1 and is
        // deprecated since 8.5 (CI-85 leg tests/Integration/Parallel/WorkerPoolTest.php:691).
        return $ref->invoke(null, $idx, $payload, $allowList);
    }

    public function testDecodeFrameAdmitsRealGraphWireRecord(): void
    {
        // The hot path acceptance (shell-011): a genuine Block+AST
        // frame has every header on the resolvable allow-list, so the
        // gate clears it and the graph walk is skipped entirely — the
        // record must still restore byte-faithfully, DAG sharing
        // included (the R: refs point back at headers the gate saw).
        $parser = new \PhpParser\ParserFactory();
        $ast    = $parser->createForNewestSupportedVersion()
            ->parse("<?php\n// c\nfunction greet(\$n) { /* inline */ echo \$n; }\n") ?: [];
        $blocks = (new \Phpdup\Extraction\BlockExtractor(minSize: 1))->extract('s11-probe.php', $ast);
        $this->assertNotEmpty($blocks);
        $blocks[0]->canonical = $ast[0];
        // DAG-shaped frame: the same block twice → R: reference markers.
        $payload = serialize(['type' => 'pair', 'a' => $blocks[0], 'b' => $blocks[0]]);

        $record = $this->invokeDecodeFrame(0, $payload, SerializedClassAllowList::blockCacheClasses());
        $this->assertIsArray($record);
        $this->assertInstanceOf(\Phpdup\Extraction\Block::class, $record['a']);
        $this->assertSame($record['a'], $record['b'], 'the shared DAG node must restore shared');
    }

    public function testDecodeFrameRefusesPoisonNestedThreeDeepByName(): void
    {
        $payload = serialize(['rows' => ['block' => ['x' => ['y' => ['z' => (object) ['evil' => new \ArrayObject()]]]]]]);
        try {
            $this->invokeDecodeFrame(3, $payload, SerializedClassAllowList::blockCacheClasses());
            $this->fail('nested blocked class must throw');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/allow-list/', $e->getMessage());
            $this->assertStringContainsString('stdClass', $e->getMessage(), 'the first blocked class the walk meets is named');
            $this->assertStringContainsString('Worker 3', $e->getMessage());
        }
    }

    public function testDecodeFrameRefusesTypedSlotPoisonDescriptivelyNotAsRawTypeError(): void
    {
        // Pre-S11, a foreign object dressed as Block::$range (typed
        // LineRange) escaped @unserialize as a raw "Cannot assign
        // __PHP_Incomplete_Class to property" TypeError from mid-decode.
        // The stdClass header is spelled literally in the bytes, so the
        // gate flags the frame BEFORE the walk and the refusal names it
        // descriptively — same fail-loud posture, no type-system leak.
        $block = new \Phpdup\Extraction\Block(
            file: 'x.php',
            range: new \Phpdup\Util\LineRange(1, 2),
            kind: 'function',
            namespace: null,
            class: null,
            name: 'f',
            ast: new \PhpParser\Node\Stmt\Nop(),
        );
        $block->canonical = new \PhpParser\Node\Stmt\Nop();
        $real = serialize([$block]);
        $evil = serialize(new \stdClass());
        $needle = 'O:21:"Phpdup\Util\LineRange":2:{s:5:"start";i:1;s:3:"end";i:2;}';
        $this->assertStringContainsString($needle, $real, 'fixture: the typed slot must serialize in the expected form');
        $forged = str_replace($needle, $evil, $real);

        try {
            $this->invokeDecodeFrame(1, $forged, SerializedClassAllowList::blockCacheClasses());
            $this->fail('typed-slot poison must throw');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/allow-list/', $e->getMessage());
            $this->assertStringContainsString('stdClass', $e->getMessage());
        } catch (\TypeError $e) {
            $this->fail('raw TypeError escaped the guard — the suspect path must name the frame descriptively: ' . $e->getMessage());
        }
    }

    public function testDecodeFrameStillRefusesCorruptFramesAndPassesSentinels(): void
    {
        // S10 early-out interaction (shell-011 acceptance note): the
        // reworked guard must not swallow the corrupt-frame path, and
        // the __done/__error sentinel shapes are plain scalar arrays —
        // zero class headers, so the gate clears them and the drain
        // loop's control-frame inspection still happens first.
        try {
            $this->invokeDecodeFrame(2, "\xff\xfe not serialized", SerializedClassAllowList::blockCacheClasses());
            $this->fail('corrupt frame must throw');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/failed to decode/', $e->getMessage());
        }
        foreach ([['__done' => true], ['__error' => 'boom']] as $sentinel) {
            $record = $this->invokeDecodeFrame(0, serialize($sentinel), SerializedClassAllowList::blockCacheClasses());
            $this->assertSame($sentinel, $record, 'control frames sail through both screens');
        }
    }

    public function testDecodeFrameExoticStringTagsKeepBaselineVerdicts(): void
    {
        // Exotic S: tag payloads (PHP's decoder accepts them) reach the
        // BASELINE verdicts through the new chain: a clean one spells no
        // class header at all, so the gate clears it straight to the
        // decode; one carrying a blocked object still spells the O:
        // header literally — the gate flags it and the authoritative
        // graph walk owns the refusal.
        $allow = SerializedClassAllowList::blockCacheClasses();
        $count = 0;
        $exotic = str_replace('s:', 'S:', serialize(['t' => 'pair', 'msg' => 'hello']), $count);
        $this->assertGreaterThan(0, $count);
        $record = $this->invokeDecodeFrame(0, $exotic, $allow);
        $this->assertSame(['t' => 'pair', 'msg' => 'hello'], $record, 'gate must admit the honest exotic form');

        // Same exotic framing, but the payload carries a blocked object:
        // the graph walk (not the gate's say-so) owns the refusal.
        $evilCount = 0;
        $evilExotic = str_replace('s:', 'S:', serialize(['obj' => new \stdClass()]), $evilCount);
        $this->assertGreaterThan(0, $evilCount);
        try {
            $this->invokeDecodeFrame(4, $evilExotic, $allow);
            $this->fail('gate-flagged poison must still be refused');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/allow-list/', $e->getMessage());
            $this->assertStringContainsString('stdClass', $e->getMessage());
        }
    }

    public function testDecodeFrameAcceptsSerializedLookalikeBaitInStrings(): void
    {
        // shell-011 parity arm: a frame whose only 'O:8:"stdClass"' is
        // TEXT inside a string field (exactly what a comment token in a
        // real AST can carry) trips the header regex, gets flagged by
        // the gate, and the walk then clears it — the baseline chain
        // walked the same graph and yielded. A refusal here would void
        // honest frames (and the corpus proof is the Golden suite).
        $allow = SerializedClassAllowList::blockCacheClasses();
        $frame = ['type' => 'pair', 'note' => 'O:8:"stdClass":0:{} lives only as text here'];
        $record = $this->invokeDecodeFrame(0, serialize($frame), $allow);
        $this->assertSame($frame, $record);
    }

    // ── shell-S12 (php-dup-finder-shell-041): cooperative mid-stream cancel ──
    //
    // Before shell-S12 the select loop was cancellation-unaware: a stalled
    // child left the pool spinning 1-second stream_select timeouts forever,
    // because the consumer's state->isCancelled() poll lives at a yield
    // boundary that a stall never reaches. The optional $cancel probe is
    // now checked at the entry (start NOTHING) and at every select pulse
    // (end QUIETLY: verification pass skipped, children SIGTERMed + reaped
    // by the finally). A null or never-armed probe keeps the historic
    // behaviour byte-for-byte — the whole pre-existing section above is
    // that half of the pin.

    /**
     * Census pattern reused from the shell-S10 partial-spawn pin: after a
     * cancelled run nothing waitable may survive — the finally TERMed and
     * blocking-reaped every child it forked.
     */
    private function assertPoolLeftNoStrayChildren(): void
    {
        $lateReaped = [];
        for ($i = 0; $i < 64; $i++) {
            $status = 0;
            $pid    = pcntl_waitpid(-1, $status, WNOHANG);
            if ($pid === -1) {
                break; // ECHILD: the pool reaped everything it spawned
            }
            if ($pid === 0) {
                usleep(5000);
                continue;
            }
            $lateReaped[] = $pid;
        }
        $this->assertSame([], $lateReaped, 'cancelled children must be SIGTERMed and reaped before the return surfaces');
    }

    /**
     * Existence census for ONE hostile child of the bounded finally (once-S106).
     *
     * The reap census above cannot see a child that never died: a stopped or
     * TERM-swallowing straggler answers waitpid with 0 forever, so "no reapable
     * corpse remains" passes even when the ladder abandoned the child alive.
     * This census closes exactly that escape — signal 0 must NOT be answered —
     * and is the discriminating arm under the KILL-escalation mutation: a
     * ladder that stops at TERM leaves the hostile alive here and reddens
     * this line (mutation-proven in the lane report).
     */
    private function assertHostilePidGone(int $pid, string $label): void
    {
        $this->assertGreaterThan(0, $pid, $label . ' must have reported its pid before parking');
        $this->assertFalse(
            @posix_kill($pid, 0),
            $label . ' must be dead-and-reaped after the bounded finally; answering signal 0 means the ladder never escalated to KILL',
        );
    }

    public function testPreArmedCancelStartsNothingAtAll(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $marker = sys_get_temp_dir() . '/shell-s12-prearm-' . bin2hex(random_bytes(6));
            $pool   = new WorkerPool(workers: 2);
            $seen   = iterator_to_array($pool->runStreaming(
                range(1, 16),
                static function (array $batch) use ($marker): \Generator {
                    // Child-side proof of life: ANY fork that runs this task
                    // — the serial fallback or a stalled child — touches it.
                    touch($marker);
                    yield 'should-never-stream';
                },
                static fn(): bool => true,
            ), false);
            $this->assertSame([], $seen, 'a pre-armed cancel must end the stream with zero records');
            $this->assertFileDoesNotExist($marker, 'not even one child (nor the serial fallback) may start');
            $this->assertPoolLeftNoStrayChildren();
            @unlink($marker);
        });
    }

    public function testStalledChildCancelledMidStreamEndsQuietlyAndReaps(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $state = new PipelineState(Config::defaults([sys_get_temp_dir()]));
            $pool  = new WorkerPool(workers: 2);
            $start = microtime(true);
            $seen  = [];
            try {
                foreach ($pool->runStreaming(
                    range(1, 16),
                    static function (array $batch): \Generator {
                        if (in_array(1, $batch, true)) {
                            // The one record that proves streaming was live.
                            yield 'pre-stall';
                        }
                        // Both children park here forever: no EOF, no
                        // sentinel, no further frames — the shell-041 stall.
                        while (true) {
                            usleep(10000);
                        }
                    },
                    static function () use ($state): bool {
                        return $state->isCancelled();
                    },
                ) as $record) {
                    $seen[] = $record;
                    // The exact CLI/TUI shape: SignalHandler's first Ctrl-C
                    // cancels state->cancellation; the pool owns noticing it
                    // while the children are wedged.
                    $state->cancellation->cancel();
                }
            } catch (\Throwable $e) {
                $this->fail('a deliberate cancel must end the generator without error, got ' . $e::class . ': ' . $e->getMessage());
            }
            $elapsed = microtime(true) - $start;
            $this->assertSame(['pre-stall'], $seen, 'streaming halts at the cancel, records before it survive');
            $this->assertLessThan(15.0, $elapsed, 'the pool returns promptly instead of waiting on the wedged children');
            $this->assertTrue($state->isCancelled(), 'the exercise went through the real state->isCancelled() field');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    /**
     * once-S106 (php-dup-finder-once-038): the finally leg of a cancelled
     * run against a child that CANNOT acknowledge TERM. The pre-fix shape
     * — WNOHANG probe, SIGTERM, then a bare BLOCKING pcntl_waitpid — hands
     * the generator's cleanup to a stopped process forever: a self-
     * SIGSTOPped child sits in the finally with the TERM merely pending,
     * and the blocking wait will never be answered. The vendored
     * BoundedShutdown ladder bounds the TERM rung, drives the KILL rung
     * through the stop (9 is never blocked by T-state), and reaps the
     * corpse on the poll's own WNOHANG step: bounded return, zero strays.
     * The sibling batch stays a plain stall, proving the first rung still
     * clears cooperative children. Grace scale 0.1 keeps the whole
     * exercise inside the file's hermetic-window note. The stopped child
     * reports its pid on disk BEFORE its one record, so the census can
     * name the corpse-kicker: the reap census alone cannot see a child
     * that stayed alive-stopped — the existence assert below is the arm
     * that reddens when the KILL escalation is removed (once-S106 rider).
     */
    public function testCancelledRunWithStoppedChildIsReapedByBoundedFinally(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pidFile = sys_get_temp_dir() . '/once-s106-stopper-' . bin2hex(random_bytes(6));
            $state = new PipelineState(Config::defaults([sys_get_temp_dir()]));
            $pool  = new WorkerPool(workers: 2);
            $start = microtime(true);
            $seen  = [];
            WorkerPool::setVerifyGraceScale(0.1);
            try {
                foreach ($pool->runStreaming(
                    range(1, 16),
                    static function (array $batch) use ($pidFile): \Generator {
                        if (in_array(1, $batch, true)) {
                            // Pid on disk BEFORE the record: the parent
                            // cannot have seen 'pre-stall' without the
                            // marker being complete.
                            file_put_contents($pidFile, (string) getmypid());
                            // The one record that proves streaming was
                            // live — the frame is on the wire BEFORE the
                            // generator suspends, so the parent is
                            // guaranteed to see it and cancel.
                            yield 'pre-stall';
                            posix_kill(getmypid(), SIGSTOP);
                        }
                        // Both children park here forever: no EOF, no
                        // sentinel, no further frames — one of them
                        // stopped, the other TERM-cooperative.
                        while (true) {
                            usleep(10000);
                        }
                    },
                    static function () use ($state): bool {
                        return $state->isCancelled();
                    },
                ) as $record) {
                    $seen[] = $record;
                    $state->cancellation->cancel();
                }
            } catch (\Throwable $e) {
                $this->fail('a deliberate cancel must end the generator without error, got ' . $e::class . ': ' . $e->getMessage());
            } finally {
                WorkerPool::setVerifyGraceScale(null);
            }
            $elapsed = microtime(true) - $start;
            $this->assertSame(['pre-stall'], $seen, 'streaming halts at the cancel, the record before it survives');
            $this->assertLessThan(15.0, $elapsed, 'the bounded finally returns instead of blocking forever on the stopped child');
            $this->assertTrue($state->isCancelled(), 'the exercise went through the real state->isCancelled() field');
            // Discriminating assert: an escalation that SIGNALS the stopped
            // child but abandons it without the WNOHANG reap would leave a
            // reappable corpse here — the ladder reaps as it polls.
            $this->assertPoolLeftNoStrayChildren();
            // Second discriminating assert: an escalation that drops the
            // KILL rung leaves the stopped child ALIVE (TERM only pends in
            // T-state), invisible to the reap census above — the existence
            // probe reddens exactly there (mutation-proven in the report).
            $this->assertHostilePidGone((int) @file_get_contents($pidFile), 'the self-SIGSTOPped straggler');
            @unlink($pidFile);
        });
    }

    /**
     * once-S106 rider (php-dup-finder-once-038): the finally leg against a
     * child that is TERM-IMMUNE rather than stopped — it installs a no-op
     * SIGTERM handler (the shape the vendor class doc-block measured: the
     * pair returns only after the child's whole remaining lifetime) and
     * then parks. The first rung is spent on a swallow, the literal 9 is
     * what clears this child; without the KILL escalation the pool's
     * finally abandons a live worker and the existence census reddens.
     * Cooperative-sibling clearance on this same path is already pinned
     * by testStalledChildCancelledMidStreamEndsQuietlyAndReaps.
     */
    public function testCancelledRunWithTermIgnoringChildIsKilledAndReapedByBoundedFinally(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('posix/pcntl needed to swallow TERM and census the tree');
        }
        $this->withCpuEnv('2', function (): void {
            $pidFile = sys_get_temp_dir() . '/once-s106-ignorer-' . bin2hex(random_bytes(6));
            $state   = new PipelineState(Config::defaults([sys_get_temp_dir()]));
            $pool    = new WorkerPool(workers: 2);
            $start   = microtime(true);
            $seen    = [];
            WorkerPool::setVerifyGraceScale(0.1);
            try {
                foreach ($pool->runStreaming(
                    range(1, 16),
                    static function (array $batch) use ($pidFile): \Generator {
                        if (in_array(1, $batch, true)) {
                            // Swallow TERM exactly like the vendor's
                            // measured hostile child: handler installed,
                            // disposition survives the frame loop.
                            pcntl_signal(SIGTERM, static function (): void {
                            });
                            file_put_contents($pidFile, (string) getmypid());
                            yield 'pre-stall';
                        }
                        // Both children park: the TERM-immune one ignores
                        // rung 1; the sibling is the cooperative control.
                        while (true) {
                            usleep(10000);
                        }
                    },
                    static function () use ($state): bool {
                        return $state->isCancelled();
                    },
                ) as $record) {
                    $seen[] = $record;
                    $state->cancellation->cancel();
                }
            } catch (\Throwable $e) {
                $this->fail('a deliberate cancel must end the generator without error, got ' . $e::class . ': ' . $e->getMessage());
            } finally {
                WorkerPool::setVerifyGraceScale(null);
            }
            $elapsed = microtime(true) - $start;
            $this->assertSame(['pre-stall'], $seen, 'streaming halts at the cancel, the record before it survives');
            $this->assertLessThan(15.0, $elapsed, 'the bounded finally returns inside the scaled TERM+KILL windows');
            $this->assertTrue($state->isCancelled(), 'the exercise went through the real state->isCancelled() field');
            $this->assertPoolLeftNoStrayChildren();
            $this->assertHostilePidGone((int) @file_get_contents($pidFile), 'the TERM-swallowing straggler');
            @unlink($pidFile);
        });
    }

    public function testSelectTimeoutPulseCarriesTheCancelWithZeroRecords(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool     = new WorkerPool(workers: 2);
            $deadline = microtime(true) + 0.1; // already past at the first 1 s pulse
            $start    = microtime(true);
            $seen     = iterator_to_array($pool->runStreaming(
                range(1, 16),
                static function (array $batch): \Generator {
                    while (true) {
                        // Never a byte on the wire — the pure stall case.
                        usleep(10000);
                        yield from [];
                    }
                },
                static function () use ($deadline): bool {
                    return microtime(true) >= $deadline;
                },
            ), false);
            $elapsed = microtime(true) - $start;
            $this->assertSame([], $seen, 'a stream cancelled from a stall yields nothing');
            $this->assertLessThan(15.0, $elapsed, 'the 1 s timeout arm must carry the cancel pulse');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testNeverFiringCancelProbeKeepsTheHistoricHappyPath(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $rows = iterator_to_array($pool->runStreaming(
                range(1, 16),
                static function (array $batch): array {
                    $out = [];
                    foreach ($batch as $x) {
                        $out[] = 'ok-' . $x;
                    }
                    return $out;
                },
                static fn(): bool => false,
            ), false);
            sort($rows);
            $expect = array_map(static fn(int $x): string => 'ok-' . $x, range(1, 16));
            sort($expect);
            $this->assertSame($expect, $rows, 'a wired-but-never-armed probe changes nothing: all records stream, verification keeps its historic quiet success');
        });
    }

    public function testEveryStageHandsThePoolAStateCancelledProbe(): void
    {
        // shell-S12 r1 (LOW-1): code-inspection pin for the stage-side leg.
        // The behavioural tests above prove the POOL reacts to a probe; they
        // are blind to whether the stages still hand it one — reverting any
        // stage call site to the historic 2-arg foreach kept the whole Unit
        // suite green (reviewer mutant M2). Same doctrine as the shell-S03
        // n-3 positional pin that closed a probe-only wiring: assert the
        // CALL SHAPE over the source — three arguments, the third bound to
        // a closure reading the real state->isCancelled() call — never line
        // numbers, so shell-S37's re-indent pass over these regions passes
        // untouched while any silent probe drop goes red here.
        // shell-S13 (leg B): PreprocessStage now holds THREE pool call sites -
        // the warm-replay probe pass in phase 2a, the early-spawned cold lane,
        // and the classic phase-2b drain - all riding the same contract, so
        // the deliberate update is to audit every site instead of pinning the
        // site-count to one. Each runStreaming call must keep its 3-arg shape
        // and its real state->isCancelled() probe (S12 r1 M2 doctrine,
        // unchanged).
        foreach ([ClusterStage::class, PreprocessStage::class, RefactorStage::class] as $stageClass) {
            $short = substr($stageClass, (int)strrpos($stageClass, '\\') + 1);
            $src   = (string)file_get_contents((string)(new \ReflectionClass($stageClass))->getFileName());

            $sites = [];
            for ($at = strpos($src, '->runStreaming('); $at !== false; $at = strpos($src, '->runStreaming(', $at + 1)) {
                $sites[] = $at;
            }
            $this->assertNotEmpty($sites, $short . ': expected a WorkerPool::runStreaming call site');
            foreach ($sites as $open) {
                $open += strlen('->runStreaming(');

                [$close, $args] = $this->runStreamingCallArguments($src, $open);
                $this->assertCount(3, $args, $short . ': the runStreaming call must pass a cancellation probe as its third argument — a 2-arg call silently restores the shell-041 stall-spin (S12 r1 mutant M2)');

                $probe = trim($args[2]);
                $this->assertNotSame('', $probe, $short . ': third argument may not be empty');
                $this->assertNotSame('null', strtolower($probe), $short . ': a literal null probe is the stall-spin behind 3-arg clothing');

                if (preg_match('/\A\$[a-zA-Z_]\w*\z/', $probe, $m) === 1) {
                    // Named probe: the variable must be bound — before the
                    // call — to a closure over the state this stage pumps.
                    $assign = strpos($src, $m[0] . ' =');
                    if ($assign === false) {
                        $assign = strpos($src, $m[0] . '=');
                    }
                    $this->assertIsInt($assign, $short . ': probe ' . $m[0] . ' is never assigned at its call site');
                    $this->assertLessThan($open, $assign, $short . ': probe ' . $m[0] . ' must be assigned before the call');
                    $binding = substr($src, $assign, $close - $assign);
                } else {
                    $binding = $probe;
                }
                $this->assertMatchesRegularExpression('/\bfunction\b|\bfn\b/', $binding, $short . ': the probe must be a closure');
                $this->assertStringContainsString('$state->isCancelled()', $binding,
                    $short . ': the probe must read the real state->isCancelled() call — the SignalHandler/TUI contract the pool is meant to see');
            }
        }
    }

    /**
     * Walk the argument list of a call whose opening paren ends at $open,
     * tracking bracket depth (string literals skipped whole) and cutting
     * the raw texts at depth-1 commas. Call-shape framing on purpose:
     * newlines, re-indents and nested calls cannot confuse it.
     *
     * @return array{0:int,1:string[]} closing paren offset, argument texts
     */
    private function runStreamingCallArguments(string $src, int $open): array
    {
        $args    = [];
        $current = '';
        $depth   = 1;
        $len     = strlen($src);
        for ($i = $open; $i < $len; $i++) {
            $c = $src[$i];
            if ($c === "'" || $c === '"') {
                $current .= $c;
                for ($i++; $i < $len; $i++) {
                    $current .= $src[$i];
                    if ($src[$i] === '\\' && $i + 1 < $len) {
                        $current .= $src[++$i];
                    } elseif ($src[$i] === $c) {
                        break;
                    }
                }
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($c === ',' && $depth === 1) {
                $args[]    = $current;
                $current   = '';
                continue;
            }
            $current .= $c;
        }
        if ($args !== [] || trim($current) !== '') {
            $args[] = $current;
        }

        return [$i, $args];
    }

    // ── shell-S13 (php-dup-finder-shell-050): linear partial-write handling ──
    //
    // writeRecord owns the encoder side of the framed worker stream (the
    // decodeFrame docblock names it). Pre-S13 it re-sliced the whole
    // shrinking remainder into every fwrite (`substr($framed, $written)`)
    // and treated any short OR zero return as fatal — under a slowly
    // draining parent that was quadratic byte churn plus, on a non-blocking
    // stream, a silent frame truncation. The pins below walk each arm the
    // rewrite added: the fixed-window cursor's byte-honest delivery and the
    // blocking-mode refusal posture (a userland sink: deterministic, no
    // kernel internals), the dead-peer stop (error taxonomy deliberately
    // UNCHANGED — the pool's EOF/sentinel lifecycle still surfaces it), the
    // mode gate of the new wait, and the acceptance case itself: one frame
    // larger than two pipe buffers to a slow reader, end to end through a
    // real forked writer so the would-block wait and the partial resumption
    // are traversed for real. Forked pins follow the house discipline used
    // across this suite (see the forked-HTTP harnesses in HttpTest):
    // bounded child, event-driven stream_select waits, bounded reap,
    // pcntl-guarded skip. The window SHAPE itself is the plan's code-review
    // item — PHP core re-chunks every userland fwrite internally (8 KiB
    // calls on a sink), so no in-process census can observe the caller's
    // slice size; the report carries a measured old-vs-new backpressure
    // bench instead of a fake-precision assertion.

    /** writeRecord is private static; reflection seam per the decodeFrame pattern. */
    private function invokeWriteRecord($stream, mixed $record): void
    {
        $ref = new \ReflectionMethod(WorkerPool::class, 'writeRecord');
        $ref->invoke(null, $stream, $record);
    }

    /** awaitWritable is private static; same seam, for the mode-gate pins. */
    private function invokeAwaitWritable($stream): bool
    {
        $ref = new \ReflectionMethod(WorkerPool::class, 'awaitWritable');
        return (bool) $ref->invoke(null, $stream);
    }

    /** @return resource a fresh full-accept sink (statics reset) */
    private function openWindowSink()
    {
        if (!in_array('s13-window-sink', stream_get_wrappers(), true)) {
            stream_wrapper_register('s13-window-sink', S13WindowSink::class);
        }
        S13WindowSink::reset();
        $handle = fopen('s13-window-sink://sink', 'wb');
        $this->assertIsResource($handle);
        return $handle;
    }

    /** A byte pattern where every 1 KiB block differs: any cursor slip shows. */
    private function buildTaggedBlob(int $bytes): string
    {
        $out = '';
        $tag = 0;
        while (strlen($out) < $bytes) {
            $out .= pack('N', $tag) . str_repeat(chr(0x41 + ($tag % 26)), 1020);
            $tag++;
        }
        return $out;
    }

    public function testWriteRecordResumesTheCursorAfterARefusalAndDeliversTheWholeFrame(): void
    {
        // The deterministic in-process cursor pin. The sink refuses exactly
        // one numbered device call (a would-block inside the first fwrite):
        // fwrite #1 comes back SHORT, and the rewrite must resume at the
        // accepted offset and finish the frame. Mutants this lands red:
        //   - cursor advanced by the requested window (bytes 24K..64K are
        //     skipped → the delivered stream is the prefix plus a tail from
        //     64K, never the frame);
        //   - cursor not advanced (the header re-arrives mid-frame);
        //   - the pre-S13 posture of quitting on the zero return (delivery
        //     stops at the refusal).
        // The window SHAPE (fixed slice, never the shrinking remainder) is
        // the plan's code-review item: core re-chunks every userland fwrite
        // internally, so no sink-side census can observe the caller's slice
        // size — the lane report carries a measured backpressure bench.
        $sink = $this->openWindowSink();
        S13WindowSink::$refuseCall = 4;

        $record = ['kind' => 's13-window', 'blob' => $this->buildTaggedBlob(200000)];
        $start  = microtime(true);
        $this->invokeWriteRecord($sink, $record);

        $payload = serialize($record);
        $framed  = pack('N', strlen($payload)) . $payload;

        $this->assertSame($framed, S13WindowSink::$delivered, 'one refused device call must cost nothing: the frame lands whole, in order, un-duplicated');
        $this->assertGreaterThanOrEqual(4, count(S13WindowSink::$requests), 'the refusal was actually met');
        $this->assertLessThan(1.0, microtime(true) - $start, 'the resume must be immediate on an accepting sink');
    }

    public function testWriteRecordStopsPromptlyOnAStreamThatTakesNothing(): void
    {
        // Blocking-mode zero posture (production's shape): the child end is
        // a BLOCKING socketpair stream, so a zero return is already the
        // kernel's final word — the write ends there without spinning. The
        // pool's EOF-without-sentinel lifecycle is what surfaces the loss;
        // a wait-loop or a throw here would change that taxonomy.
        $sink = $this->openWindowSink();
        S13WindowSink::$refuseAll = true;

        $start = microtime(true);
        $this->invokeWriteRecord($sink, ['__done' => true]);

        $this->assertSame('', S13WindowSink::$delivered, 'nothing may land on a stream that takes nothing');
        $this->assertLessThanOrEqual(2, count(S13WindowSink::$requests), 'the blocking-mode refusal must end the write after at most the first attempt — no retry loop, no stall-belt churn');
        $this->assertLessThan(1.0, microtime(true) - $start, 'a blocking-mode zero return must end the write, not spin on it');
    }

    public function testWriteRecordEndsTheWriteOnADeafPeerWithoutThrowing(): void
    {
        // Dead-peer posture (broken pipe) is unchanged by S13 — and must
        // stay unchanged: an aborted stream is surfaced by the drain loop's
        // EOF path plus S10's exit-status refusal. A rewrite that threw (or
        // waited) here would turn a cancelled/dead-child run into a
        // different error shape.
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$childEnd, $parentEnd] = $pair;
        fclose($parentEnd); // the reader is gone before the first byte

        $start = microtime(true);
        $this->invokeWriteRecord($childEnd, ['__done' => true]);
        $this->assertLessThan(1.0, microtime(true) - $start, 'the dead-peer stop must be immediate, never a wait');
        $this->assertTrue(@feof($childEnd), 'the EPIPE condition must leave the stream flagged for the surrounding lifecycle to meet');
        fclose($childEnd);
    }

    public function testAwaitWritableHonoursTheStreamsDeclaredMode(): void
    {
        // Mode gate of the new wait: only a stream that can NAME its
        // non-blocking mode is ever parked on. A blocking stream's zero
        // return is already the kernel's final word; a stream type that
        // never reports the flag (php://temp carries no 'blocked' key at
        // all) cannot be waited on honestly and must not enter a loop.
        $temp = fopen('php://temp', 'w+b');
        $this->assertIsResource($temp);
        $this->assertFalse($this->invokeAwaitWritable($temp), 'a stream with no declared mode must not enter a wait loop');
        fclose($temp);

        $sink = $this->openWindowSink();
        $this->assertFalse($this->invokeAwaitWritable($sink), 'a blocking-mode stream must not enter a wait loop');
        fclose($sink);

        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$a, $b] = $pair;
        $this->assertTrue(stream_set_blocking($b, false));
        $this->assertTrue($this->invokeAwaitWritable($b), 'an empty non-blocking socket is writable — the wait answers immediately');
        fclose($a);
        fclose($b);
    }

    public function testWriteRecordDeliversAFrameLargerThanTwoPipeBuffersToASlowReader(): void
    {
        // The acceptance case verbatim: a record that cannot fit the kernel
        // queue twice over, streamed to a reader that deliberately lags one
        // small chunk per event. The writer must meet would-block (fwrite 0)
        // and partial acceptances (fwrite short) again and again — an empty
        // queue filled by 64 KiB windows outruns any 16 KiB-per-pulse
        // reader, so both arms are traversed by necessity, not by luck —
        // and the delivered stream must be the exact frame.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }

        $pinning = function_exists('socket_import_stream');
        $capacity = $this->measureSocketPairCapacity($pinning);
        if ($capacity >= self::PIPE_PROBE_CEILING_BYTES) {
            $this->markTestSkipped('measured socketpair capacity hit the probe ceiling — fixture would dominate memory');
        }
        $size    = $capacity * 2 + (4 << 20);
        // once-S166 (UP-07): the pool's wire ceiling is now the shared
        // ForkChannel constant (16 MiB), so on an auto-tuned host whose
        // queue alone exceeds that, the old twice-the-queue fixture would
        // become an ILLEGAL frame — encode refuses it by design now. Where
        // ext-sockets allows, the probe (and the test pair) pin both queues
        // small: the would-block/partial-write traversal is unchanged (the
        // frame still exceeds twice the live queue), it is deterministic
        // across kernels, and it fits under the cap everywhere. Where
        // pinning is impossible and the host queue is huge, the honest arm
        // is a stated skip — never a local widening of the adopted cap.
        if ($size >= Framing::MAX_FRAME_BYTES) {
            $this->markTestSkipped(
                'socketpair queue (' . $capacity . ' B) cannot be shrunk below half the adopted '
                    . Framing::MAX_FRAME_BYTES . '-byte wire cap on this host — a frame twice the '
                    . 'queue would exceed lawful framing; backpressure is unpinnable without ext-sockets'
            );
        }
        $record  = ['kind' => 's13-slow-reader', 'blob' => $this->buildTaggedBlob($size)];
        $payload = serialize($record);

        $ctx = hash_init('sha256');
        hash_update($ctx, pack('N', strlen($payload)));
        hash_update($ctx, $payload);
        $expectedHash  = hash_final($ctx);
        $expectedBytes = 4 + strlen($payload);

        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$childEnd, $parentEnd] = $pair;
        if ($pinning) {
            // Same small-queue posture the capacity probe measured under.
            $this->pinSmallQueues($childEnd);
            $this->pinSmallQueues($parentEnd);
        }
        $this->assertTrue(
            stream_set_blocking($childEnd, false),
            'the writer end must be non-blocking: the would-block/wait arm is what this pin drives'
        );

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($childEnd);
            fclose($parentEnd);
            $this->markTestSkipped('pcntl_fork failed');
        }
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            fclose($parentEnd);
            $this->invokeWriteRecord($childEnd, $record);
            fclose($childEnd);
            exit(0);
        }

        // Parent: the slow reader — one bounded chunk per select pulse
        // (the pool's own drain granularity), and nothing faster.
        fclose($childEnd);
        unset($record, $payload); // the fixture is on the wire; the parent only verifies it
        $this->assertTrue(stream_set_blocking($parentEnd, false));
        $seenBytes = 0;
        $head      = '';
        $running   = hash_init('sha256');
        $deadline  = microtime(true) + 120.0;
        while (true) {
            if (microtime(true) >= $deadline) {
                posix_kill($pid, SIGKILL);
                $this->fail('the writer never finished behind its own backpressure — the slow reader saw a stalled stream');
            }
            $readSet = [$parentEnd];
            $write   = null;
            $except  = null;
            $ready   = @stream_select($readSet, $write, $except, 1, 0);
            if ($ready === false) {
                if (function_exists('pcntl_signal_dispatch')) {
                    pcntl_signal_dispatch();
                }
                continue; // EINTR posture, same as the pool's own drain loop
            }
            if ($ready === 0) {
                if (@feof($parentEnd)) {
                    break; // the writer closed its end; nothing more will arrive
                }
                continue;  // data may still be coming — the child is alive and writing
            }
            $chunk = fread($parentEnd, 16384);
            if ($chunk === false || $chunk === '') {
                if (@feof($parentEnd)) {
                    break;
                }
                continue;
            }
            if ($head === '') {
                $head = substr($chunk, 0, 4);
            }
            $seenBytes += strlen($chunk);
            hash_update($running, $chunk);
        }

        $status = 0;
        pcntl_waitpid($pid, $status);
        fclose($parentEnd);

        $this->assertTrue(pcntl_wifexited($status), 'the writer must exit cleanly, not die on a signal');
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame($expectedBytes, $seenBytes, 'the frame must arrive whole — every would-block resumed instead of truncating');
        $this->assertSame($expectedHash, hash_final($running), 'the frame must arrive byte-exact in order under backpressure');
        $this->assertSame(4, strlen($head), 'the length header must be the first thing on the wire');
        $this->assertSame($expectedBytes - 4, unpack('N', $head)[1], 'the header must declare exactly the payload that followed it');
    }

    /** Ceiling for the socketpair capacity probe (also the fixture guard). */
    private const PIPE_PROBE_CEILING_BYTES = 64 << 20;

    /** How many bytes an unread socketpair absorbs before fwrite would-blocks. */
    private function measureSocketPairCapacity(bool $pinSmall = false): int
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$a, $b] = $pair;
        if ($pinSmall) {
            // once-S166: the slow-reader fixture measures the queue it will
            // actually face — pin both ends first where ext-sockets allows,
            // so the probe answers the deterministic small-queue posture
            // instead of the kernel's auto-tuned ceiling.
            $this->pinSmallQueues($a);
            $this->pinSmallQueues($b);
        }
        $this->assertTrue(stream_set_blocking($b, false));
        $fill  = str_repeat('p', 262144);
        $bytes = 0;
        while ($bytes < self::PIPE_PROBE_CEILING_BYTES) {
            $n = @fwrite($b, $fill);
            if ($n === false || $n === 0) {
                break;
            }
            $bytes += $n;
        }
        fclose($a);
        fclose($b);
        return $bytes;
    }

    /**
     * Best-effort SO_SNDBUF/SO_RCVBUF pin (64 KiB each; Linux doubles the
     * request). No-ops quietly when ext-sockets is absent or the kernel
     * refuses — the caller's skip arm covers the unpinnable case.
     *
     * @param resource $stream
     */
    private function pinSmallQueues($stream): void
    {
        if (!function_exists('socket_import_stream')) {
            return;
        }
        $socket = @socket_import_stream($stream);
        if ($socket === false) {
            return;
        }
        @socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 65536);
        @socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 65536);
    }

    // ── once-S45 (php-dup-finder-once-049): child signal disarm — kill-switch real ──
    //
    // fork() copies the parent's signal disposition wholesale. Under the
    // TUI (Program::catchInterrupts), the CLI SignalHandler, `serve`, or the
    // watch loop, the parent runs with pcntl_async_signals(true) plus
    // userland handlers for SIGTERM/SIGINT/SIGHUP whose cooperative contract
    // is "stop the PARENT's loop" — in a forked worker they run and RETURN,
    // so the pool's teardown `kill -TERM <worker-pid>` does nothing and the
    // finally waits out the whole chunk beside a child that believes it is
    // being asked politely (the finding measured 2.84 s abandon vs 0.21 s).
    // The pins arm exactly that immortal posture in the test parent and
    // require: the child branch reports the shed posture through the wire
    // itself (async OFF, SIGTERM back to SIG_DFL, an inherited SIG_IGN back
    // to SIG_DFL); a real SIGTERM on a worker pid still kills it AND the
    // pool marks the death; and the same at raw-process level, where the
    // waitpid status must be the signal death a shell renders as 143.
    // Every pin restores the parent process's own posture in a finally —
    // the disarm runs in children only; the serial fallback must never
    // touch the process that armed the handlers.

    /** Fork plus the async/get-handler probes need all of it: honest skip. */
    private function requireSignalDisarmHarness(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal_get_handler')) {
            $this->markTestSkipped('pcntl_async_signals/pcntl_signal_get_handler unavailable');
        }
    }

    /**
     * Arm the immortal posture from the finding: async delivery ON, a no-op
     * SIGTERM handler (the catchInterrupts/serve shape), and SIGHUP ignored
     * (the inherited-SIG_IGN shape the reset must also shed). Returns the
     * restore closure the caller MUST run in a finally.
     *
     * @return \Closure(): void
     */
    private function armImmortalParentPosture(): \Closure
    {
        $prevAsync = pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function (): void {
            // deliberate no-op: catches the kill and returns — the exact
            // handler contract that made inherited workers immortal
        });
        pcntl_signal(SIGHUP, SIG_IGN);

        return static function () use ($prevAsync): void {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGHUP, SIG_DFL);
            pcntl_async_signals($prevAsync);
        };
    }

    /** disarmInheritedSignals is private static; reflection seam per the S13 pattern. */
    private function invokeDisarmInheritedSignals(): void
    {
        $ref = new \ReflectionMethod(WorkerPool::class, 'disarmInheritedSignals');
        $ref->invoke(null);
    }

    public function testForkedChildReportsDisarmedAsyncModeAndDefaultHandlers(): void
    {
        // Acceptance leg "pcntl_async_signals off in the child branch
        // asserted via child probe output" — through the real pool wire.
        // Each child serializes its OWN posture as a scalar record: an
        // un-disarmed child reports async=true and handler/ignore
        // dispositions, failing every assertion below.
        $this->requireSignalDisarmHarness();
        $restore = $this->armImmortalParentPosture();
        try {
            $this->withCpuEnv('2', function (): void {
                $pool = new WorkerPool(workers: 2);
                $probes = iterator_to_array($pool->runStreaming(
                    range(1, 16),
                    static fn(array $batch): array => [[
                        'pid'         => getmypid(),
                        'async'       => pcntl_async_signals(),
                        // Kernel-default reading, both spellings: PHP
                        // reports an explicit SIG_DFL restore as int(0)
                        // (measured on this box) and a never-owned signal
                        // as false. The immortal shapes this step cures —
                        // a Closure (the parent's userland handler) or
                        // true (an inherited SIG_IGN) — are neither.
                        // Distilled to a plain bool: the wire stays
                        // scalar-only (socketpair law).
                        'termDefault' => in_array(pcntl_signal_get_handler(SIGTERM), [false, SIG_DFL], true),
                        'hupDefault'  => in_array(pcntl_signal_get_handler(SIGHUP), [false, SIG_DFL], true),
                    ]],
                ), false);
                $this->assertCount(2, $probes, 'both forked children probe their own posture');
                foreach ($probes as $probe) {
                    $this->assertNotSame(getmypid(), $probe['pid'], 'the probe ran in a forked child, not the serial fallback');
                    $this->assertFalse($probe['async'], 'async signal dispatch must be OFF in the child branch');
                    $this->assertTrue($probe['termDefault'], 'an inherited SIGTERM handler must be back to SIG_DFL in the child');
                    $this->assertTrue($probe['hupDefault'], 'an inherited SIGHUP SIG_IGN must be back to SIG_DFL in the child');
                }
            });
        } finally {
            $restore();
        }
    }

    public function testKillTermOnAWorkerDiesAndIsMarkedDespiteImmortalPosture(): void
    {
        // Acceptance leg "parent kill -TERM <worker-pid> → pool marks the
        // death": the target child reports its pid, then idles two seconds
        // before its survivor record could ever appear. Fixed shape: the
        // kill lands default-style within the idle, the stream ends
        // WITHOUT its sentinel, and the exit-status contract throws naming
        // the signal. Pre-S45 shape: the child caught its own SIGTERM,
        // returned, streamed 'late', and the run completed clean.
        $this->requireSignalDisarmHarness();
        $restore = $this->armImmortalParentPosture();
        try {
            $this->withCpuEnv('2', function (): void {
                $pool   = new WorkerPool(workers: 2);
                $start  = microtime(true);
                $seen   = [];
                $caught = null;
                try {
                    foreach ($pool->runStreaming(
                        range(1, 16),
                        static function (array $batch): \Generator {
                            if (in_array(1, $batch, true)) {
                                yield ['kind' => 'target', 'pid' => getmypid()];
                                $deadline = microtime(true) + 2.0;
                                while (microtime(true) < $deadline) {
                                    usleep(20000);
                                }
                                yield ['kind' => 'late'];
                                return;
                            }
                            foreach ($batch as $x) {
                                yield ['kind' => 'ok', 'x' => $x];
                            }
                        },
                    ) as $record) {
                        $seen[] = $record;
                        if ($record['kind'] === 'target') {
                            posix_kill($record['pid'], SIGTERM);
                        }
                    }
                } catch (\RuntimeException $e) {
                    $caught = $e;
                }
                $this->assertNotNull(
                    $caught,
                    'a SIGTERM-struck worker must surface as a marked death, not a survivor stream'
                );
                $this->assertMatchesRegularExpression(
                    '/Worker \d+ was killed by signal 15 \(SIGTERM\)/',
                    $caught->getMessage(),
                    'the pool names the kill it delivered — the kill switch is real under inherited handlers'
                );
                $this->assertNotContains(['kind' => 'late'], $seen, 'the killed worker never reached its survivor record');
                $this->assertLessThan(10.0, microtime(true) - $start, 'the kill is honored promptly — no wait-out-the-chunk hang');
                $this->assertPoolLeftNoStrayChildren();
            });
        } finally {
            $restore();
        }
    }

    public function testDisarmedChildDiesByRawSigtermUnderImmortalParent(): void
    {
        // Acceptance leg "child dies 143" at the process layer: a direct
        // fork under the armed immortal posture, the child's first act
        // being the very call the pool's child branch makes (reflection
        // seam), and the raw waitpid status must read as a signal death by
        // SIGTERM — 128 + 15 = 143, the code a shell reports — never as a
        // survived exit.
        $this->requireSignalDisarmHarness();
        $restore = $this->armImmortalParentPosture();
        try {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->markTestSkipped('pcntl_fork failed');
            }
            if ($pid === 0) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                $this->invokeDisarmInheritedSignals();
                // Reach the deadline only if the disarm failed: an
                // immortal posture swallows the kill and walks out exit(7).
                $deadline = microtime(true) + 2.0;
                while (microtime(true) < $deadline) {
                    usleep(20000);
                }
                exit(7);
            }
            usleep(150000); // let the child arm its own default dispositions
            posix_kill($pid, SIGTERM);
            $status    = 0;
            $collected = 0;
            $deadline  = microtime(true) + 6.0;
            while ($collected !== $pid) {
                if (microtime(true) >= $deadline) {
                    $this->fail("worker pid $pid never became collectable after SIGTERM");
                }
                $collected = pcntl_waitpid($pid, $status, WNOHANG);
                if ($collected === -1) {
                    $this->fail("waitpid for pid $pid failed before the child was reaped");
                }
                if ($collected === 0) {
                    usleep(20000);
                }
            }
            $outcome = pcntl_wifexited($status)
                ? 'survived the kill and exited ' . pcntl_wexitstatus($status)
                : 'terminated by signal ' . pcntl_wtermsig($status);
            $this->assertTrue(pcntl_wifsignaled($status), "the disarmed child must die of SIGTERM (143-shape), got: $outcome");
            $this->assertSame(SIGTERM, pcntl_wtermsig($status), 'raw terminate signal is SIGTERM — 128 + 15 is the 143 a shell reports');
        } finally {
            $restore();
        }
    }

    // ── once-S74 (php-dup-finder-once-089): shared framing-codec caps ──
    //
    // Before this era the ceilings were per-channel facts: the pool drain
    // accepted any announced length up to the uint32 range of the prefix
    // (and idled forever buffering toward it), and the newline channel's
    // bound was a derivation private to AnalysisWorker. Framing is now the
    // single ledger — encode / checkPayloadLength / readLineBounded and the
    // two caps — and the pins below walk every new arm discriminatorily:
    // an oversized announcement is refused at HEADER time with a bounded
    // buffer (and its refusal message is distinctly not the no-sentinel
    // death a capless parent reads instead), the encoded bytes stay the
    // historic shape verbatim (every S13/WireTest byte pin replays
    // unedited), the boundary is pinned from both sides without paying for
    // a cap-sized allocation, and the shared reader terminates AT the cap
    // while refusing PAST it with never more than cap + 1 bytes of slack.
    // Routing itself is censused structurally (S92 precedent): the one
    // production encode call must pass no ceiling argument, and neither
    // transport may re-fork a private number.

    public function testAnnouncedFrameAboveTheWireCapIsRefusedAtHeaderTime(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            /** @var array<int, array{0: resource, 1: resource}> stash of live pairs, in spawn order */
            $pairs = [];
            WorkerPool::setSocketPairFactory(static function () use (&$pairs) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    return false;
                }
                $pairs[] = [$pair[0], $pair[1]];
                return [$pair[0], $pair[1]];
            });
            $caught = null;
            $start  = microtime(true);
            try {
                $pool = new WorkerPool(workers: 2);
                try {
                    iterator_to_array($pool->runStreaming(range(1, 32), static function (array $batch) use (&$pairs): array {
                        if ($batch[0] === 1 && isset($pairs[0])) {
                            // Worker 0 speaks the framing dialect honestly
                            // in shape and dishonestly in size: it announces
                            // a payload seven bytes above the cap, dribbles
                            // eight bytes toward it, then exits.
                            @fwrite($pairs[0][0], pack('N', Framing::MAX_FRAME_BYTES + 7));
                            @fwrite($pairs[0][0], str_repeat('A', 8));
                        }
                        return [];
                    }), false);
                } catch (\RuntimeException $e) {
                    $caught = $e;
                }
            } finally {
                WorkerPool::setSocketPairFactory(null);
            }
            $elapsed = microtime(true) - $start;
            $this->assertNotNull($caught, 'an oversized announcement must surface to the consumer, not hang or resolve as a worker death');
            $this->assertMatchesRegularExpression(
                '/announced a frame of \d+ bytes, above the \d+ byte wire cap/',
                $caught->getMessage(),
                'the refusal must name the announcement and the shared cap — NOT the EOF/no-sentinel taxonomy a capless parent reads for the same stream (that message is the RED-before-green shape of this pin)'
            );
            $this->assertStringNotContainsString('__done', $caught->getMessage(),
                'header-time refusal must not degrade into the sentinel-death report');
            $this->assertLessThan(5.0, $elapsed, 'the header is the whole commitment — the verdict lands without waiting for a payload');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testProductionWireRoutesThroughTheSharedLedgerNotAForkedNumber(): void
    {
        $poolSrc = (string) file_get_contents((string) (new \ReflectionClass(WorkerPool::class))->getFileName());
        $this->assertSame(1, substr_count($poolSrc, 'Framing::encode('),
            'writeRecord must route the single production encode through the shared codec');
        [$close, $args] = $this->runStreamingCallArguments($poolSrc, strpos($poolSrc, 'Framing::encode(') + strlen('Framing::encode('));
        $this->assertIsInt($close);
        $this->assertCount(1, $args,
            'the production call may not pass its own ceiling — Framing::MAX_FRAME_BYTES is the wire policy');
        $this->assertSame('$record', trim($args[0]), 'the production encode call must frame the record untouched');
        $this->assertStringContainsString('$len > Framing::MAX_FRAME_BYTES', $poolSrc,
            'the drain must enforce the shared cap on announcements, not a re-forked number');
        $this->assertStringNotContainsString('self::FRAME_HEADER', $poolSrc,
            'the pool must hold no private header-size constant now that Framing owns the shape');

        $workerSrc = (string) file_get_contents((string) (new \ReflectionClass(AnalysisWorker::class))->getFileName());
        $this->assertStringContainsString('public const MAX_REQUEST_BYTES = Framing::MAX_LINE_BYTES;', $workerSrc,
            'the worker bound must NAME the shared ledger, not re-derive it from a sibling class');
        $this->assertStringNotContainsString('Application::MAX_BODY_BYTES + 1024', $workerSrc,
            'no private mirror of the line-cap derivation may survive in the worker');
    }

    public function testPoolFrameCeilingIsTheSugarAsyncForkChannelCeiling(): void
    {
        // once-S166 (UP-07, owner ruling b — adopt existing upstream
        // equivalents): the 256 MiB vs 16 MiB split is resolved IN CODE.
        // One dialect, one cap, one home — the pool's ceiling IS the
        // family forked-channel codec's constant, sourced structurally so
        // neither side can re-fork a private number unnoticed.
        $this->assertSame(ForkChannel::MAX_FRAME_BYTES, Framing::MAX_FRAME_BYTES,
            'the pool frame ceiling must be sugar-async ForkChannel\'s number (single truth)');

        $framingSrc = (string) file_get_contents((string) (new \ReflectionClass(Framing::class))->getFileName());
        $this->assertStringContainsString('public const MAX_FRAME_BYTES = ForkChannel::MAX_FRAME_BYTES;', $framingSrc,
            'Framing must source the ceiling from ForkChannel, never carry a local literal');
        $this->assertStringNotContainsString('256 * 1024', $framingSrc,
            'the retired 256 MiB local ceiling may not reappear anywhere in the ledger');

        // The serve-layer body admission already carried the same 16 MiB
        // number — both phpdup wire ceilings and the family codec agree.
        $this->assertSame(Application::MAX_BODY_BYTES, ForkChannel::MAX_FRAME_BYTES,
            'the HTTP admission ceiling and the pool frame ceiling must hold the same adopted number');
    }

    public function testSharedLineCapStaysByteIdenticalAcrossLedgerWorkerAndHttpAdmission(): void
    {
        // The HTTP admission cap stays the definition side (Application
        // is this era's hands-off file); the ledger and the worker read
        // the SAME number. ApplicationTest:1248 pins the worker side from
        // the other direction — this is the third leg, so no pair of the
        // three may drift without a named red.
        $this->assertSame(Application::MAX_BODY_BYTES + 1024, Framing::MAX_LINE_BYTES);
        $this->assertSame(Framing::MAX_LINE_BYTES, AnalysisWorker::MAX_REQUEST_BYTES);
    }

    public function testEncodeEmitsTheHistoricFramedBytesVerbatim(): void
    {
        foreach ([['type' => 'block', 'file' => 'x.php', 'n' => 7], ['__done' => true], ['__error' => 'boom']] as $record) {
            $payload = serialize($record);
            $this->assertSame(
                pack('N', strlen($payload)) . $payload,
                Framing::encode($record),
                'the shared codec must produce exactly the pre-S74 wire shape (the S13-era and WireTest byte pins replay unchanged)'
            );
        }
    }

    public function testPayloadCapBoundaryIsHonestOnBothSidesWithoutAllocating(): void
    {
        // The integer gate behind encode — pinned at the exact edge so
        // the real-cap behaviour is proven without a cap-sized string
        // (same disclosure shape as S92's un-exercised transport leg).
        Framing::checkPayloadLength(Framing::MAX_FRAME_BYTES); // no throw at the cap
        $caught = null;
        try {
            Framing::checkPayloadLength(Framing::MAX_FRAME_BYTES + 1);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'one byte above the cap must be a loud protocol error, never an oversized frame');
        $this->assertStringContainsString((string) (Framing::MAX_FRAME_BYTES + 1), $caught->getMessage(),
            'the refusal names the announced size');
        $this->assertStringContainsString((string) Framing::MAX_FRAME_BYTES, $caught->getMessage(),
            'the refusal names the shared cap');
    }

    public function testEncodeRefusesOverCapAtTheParameterisedBoundary(): void
    {
        $record = ['payload' => str_repeat('x', 64)];
        $caught = null;
        try {
            Framing::encode($record, 16); // serialize($record) is far past 16 bytes
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'encode must refuse a payload above its ceiling — an oversized record is an explicit protocol error at emit time');
        $this->assertStringContainsString('above the 16-byte wire cap', $caught->getMessage());
        $this->assertSame(
            pack('N', strlen(serialize($record))) . serialize($record),
            Framing::encode($record, strlen(serialize($record))),
            'at the boundary the payload still frames exactly (the gate is >, not >=)'
        );
    }

    public function testReadLineBoundedTerminatesAtTheSentinelIncludingTheExactCapBoundary(): void
    {
        $cap = 8;
        $frame = Framing::readLineBounded($this->memoryStream("abc\n"), $cap);
        $this->assertSame(['bytes' => 'abc', 'terminated' => true, 'pastCap' => false], $frame);

        // A line whose content is exactly cap bytes still completes —
        // the delimiter lands on the slack byte, which the historic loop
        // read before checking (this pair is what the pre-extraction S46
        // comment means by "one byte of slack").
        $frame = Framing::readLineBounded($this->memoryStream("ABCDEFGH\n"), $cap);
        $this->assertSame(['bytes' => 'ABCDEFGH', 'terminated' => true, 'pastCap' => false], $frame,
            'content of exactly cap bytes + the newline must terminate');

        // Empty / closed stream: the deliberate silent-probe arm — no
        // bytes, no verdict, no cap complaint.
        $frame = Framing::readLineBounded($this->memoryStream(''), $cap);
        $this->assertSame(['bytes' => '', 'terminated' => false, 'pastCap' => false], $frame);
    }

    public function testReadLineBoundedRefusesPastCapWithNeverMoreThanCapPlusOneByteOfBuffer(): void
    {
        $cap = 8;
        // A peer dribbling an endless line: refusal by cap, and the
        // buffer itself stayed bounded — the acceptance's "no unbounded
        // memory" arm in miniature, mutation-provable against a neutered
        // read-size or loop-condition cap (either lets the full 20 bytes in).
        $frame = Framing::readLineBounded($this->memoryStream(str_repeat('9', 20)), $cap);
        $this->assertFalse($frame['terminated']);
        $this->assertTrue($frame['pastCap'], 'endless past-cap content must read as pastCap, not as a short line');
        $this->assertLessThanOrEqual($cap + 1, strlen($frame['bytes']),
            'the bounded reader never keeps more than cap + 1 slack bytes');

        // One byte past cap, delimiter arrives right after — still
        // refused: past the cap there is no honest completion.
        $frame = Framing::readLineBounded($this->memoryStream("123456789\n"), $cap);
        $this->assertFalse($frame['terminated'], 'content past the cap is refused even when the newline follows immediately');
        $this->assertTrue($frame['pastCap']);
        $this->assertSame('123456789', $frame['bytes']);
    }

    /** @return resource rewind-to-start memory stream carrying $bytes */
    private function memoryStream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        $this->assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);
        return $stream;
    }

    // ── once-S100 (php-dup-finder-once-212, PROC-09): child socketpair fd hygiene ──
    //
    // fork() copies the parent's whole fd table, and the fork loop registers
    // each pair's parentEnd BEFORE forking the next worker, so pre-fix every
    // later child woke holding readable duplicates of all its earlier
    // siblings' parent ends — one worker could fread the records the parent
    // waits for on a sibling's stream, and the stale read ends delayed the
    // orphan EPIPE self-heal to reverse-fork order. The pins walk
    // /proc/self/fd INSIDE real pool children (the task runs after the
    // child-neutralisation legs once-S45 and once-S01 established — the
    // isChild family's seat at the same fork boundary) and diff each child's
    // socket census against the parent's pre-fork baseline: what survives the
    // subtraction is exactly what this fork boundary handed the child, and
    // the sweep must leave ONE readable socket — the child's own task end —
    // in every worker, the workers' sets pairwise disjoint. Pre-fix shape:
    // child k reads as k+1 sockets sharing inodes with every earlier
    // sibling, failing both arms (non-vacuity mutation-proven).

    /**
     * Socket inode numbers visible in the calling process's fd table — the
     * /proc/self/fd links shaped 'socket:[N]'. Called in the parent BEFORE
     * the pool forks (the pre snapshot) and in each task closure inside a
     * child AFTER the fork (the post snapshot); subtracting the pre set
     * isolates the sockets the fork boundary itself duplicated, so external
     * sockets held by the test runner never enter the census.
     *
     * @return list<int>
     */
    private static function socketInodes(): array
    {
        $inodes = [];
        foreach ((array) @scandir('/proc/self/fd') as $entry) {
            if (!is_numeric($entry)) {
                continue; // '.', '..', or an unreadable fd dir
            }
            $target = @readlink('/proc/self/fd/' . $entry);
            if (is_string($target) && preg_match('/^socket:\[(\d+)\]$/', $target, $m) === 1) {
                $inodes[] = (int)$m[1];
            }
        }
        return $inodes;
    }

    /** Real children plus the fd census: honest skip otherwise (S45 posture). */
    private function requireFdSnapshotHarness(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        if (!is_dir('/proc/self/fd')) {
            $this->markTestSkipped('needs /proc/self/fd for the child fd snapshot');
        }
    }

    public function testChildFdSnapshotReportsSiblingParentEndsGone(): void
    {
        // Acceptance leg 1 (PROC-09): iterate /proc/self/fd pre/post fork.
        // Each child's filtered socket census is a SINGLETON — its own task
        // end — and the two children share no inode. Pre-fix, the second
        // child reported {sibling parentEnd socket, own socket}: the
        // singleton arm names the sibling parentEnd gone, the disjointness
        // arm proves it by socket identity, not by count alone.
        $this->requireFdSnapshotHarness();
        $this->withCpuEnv('2', function (): void {
            $parentSockets = self::socketInodes();
            $pool          = new WorkerPool(workers: 2);
            $probes = iterator_to_array($pool->runStreaming(
                range(1, 16),
                static function (array $batch) use ($parentSockets): array {
                    return [[
                        'pid'     => getmypid(),
                        'sockets' => array_values(array_diff(self::socketInodes(), $parentSockets)),
                    ]];
                },
            ), false);
            $this->assertCount(2, $probes, 'both workers must probe their own fd table');
            $taskSockets = [];
            foreach ($probes as $probe) {
                $this->assertNotSame(getmypid(), $probe['pid'], 'the probe ran in a forked child, not the serial fallback');
                $this->assertCount(
                    1,
                    $probe['sockets'],
                    'after the sweep a child reads exactly its own task socket — sibling parentEnd fds are gone (PROC-09)'
                );
                $taskSockets[] = $probe['sockets'][0];
            }
            $this->assertCount(2, array_unique($taskSockets), 'two workers must not be reading the same socket');
        });
    }

    public function testSiblingWorkersHoldDisjointReadableSocketSets(): void
    {
        // Acceptance leg 2: the multi-worker disjointness pin. Three real
        // children (16 int items — the shell-S28 floor weighs them equal,
        // so LPT hands out 6/5/5) present pairwise DISJOINT
        // filtered readable sets — pre-fix, the third child carried copies
        // of both earlier parent ends and its set intersected every other
        // child's, so both the singleton and the unique-union arms bite.
        $this->requireFdSnapshotHarness();
        $this->withCpuEnv('3', function (): void {
            $parentSockets = self::socketInodes();
            $pool          = new WorkerPool(workers: 3);
            $probes = iterator_to_array($pool->runStreaming(
                range(1, 16),
                static function (array $batch) use ($parentSockets): array {
                    return [[
                        'pid'     => getmypid(),
                        'sockets' => array_values(array_diff(self::socketInodes(), $parentSockets)),
                    ]];
                },
            ), false);
            $this->assertCount(3, $probes, 'three chunks must land in three children');
            $pids        = [];
            $taskSockets = [];
            foreach ($probes as $probe) {
                $this->assertNotSame(getmypid(), $probe['pid'], 'every probe ran in a forked child');
                $pids[$probe['pid']]   = true;
                $this->assertCount(1, $probe['sockets'], 'each worker sees only its own task socket after the sweep');
                $taskSockets[] = $probe['sockets'][0];
            }
            $this->assertCount(3, $pids, 'each chunk ran in its own process');
            $this->assertCount(3, array_unique($taskSockets), 'readable sets are disjoint: no socket is visible to two workers');
        });
    }

    public function testCloseInheritedParentEndsClosesTheRegistryAndNothingElse(): void
    {
        // Direct harness through the reflection seam (the S13/S45 precedent
        // for private child-leg helpers): EVERY registered parent end
        // crosses to 'Unknown' while task ends — which never enter the
        // registry by construction — stay live. A sweep that skipped an
        // entry, stopped at the first, or grabbed the child's own face fails
        // here without paying for a fork.
        $first  = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $second = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($first);
        $this->assertIsArray($second);
        [$ownEnd, $firstRegistered]   = $first;
        [$otherOwnEnd, $secondRegistered] = $second;
        try {
            $sweep = new \ReflectionMethod(WorkerPool::class, 'closeInheritedParentEnds');
            $sweep->invoke(null, [0 => $firstRegistered, 1 => $secondRegistered]);
            $this->assertSame('Unknown', get_resource_type($firstRegistered), 'a registered parent end must be closed by the sweep');
            $this->assertSame('Unknown', get_resource_type($secondRegistered), 'every registry entry is swept, not just the first');
            $this->assertSame('stream', get_resource_type($ownEnd), 'the task end never enters the registry and must survive the sweep');
            $this->assertSame('stream', get_resource_type($otherOwnEnd), 'the sweep has no business touching any task end');
        } finally {
            @fclose($ownEnd);
            @fclose($otherOwnEnd);
        }
    }

    public function testChildBranchSweepsTheRegistryBetweenOwnCloseAndTheTask(): void
    {
        // Shape pin (repo idiom, per the S12/S51 gate belts): the sweep sits
        // ON THE CHILD ARM — right after this iteration's own parentEnd
        // sheds, before the task consumes the wire — and the parent's
        // registration stays AFTER the child arm, so the registry a child
        // sweeps can never contain its own current parentEnd twice, and no
        // parent path closes a live read end through this helper.
        $src    = (string) file_get_contents((string) (new \ReflectionClass(WorkerPool::class))->getFileName());
        $disarm = strpos($src, 'self::disarmInheritedSignals();');
        $this->assertIsInt($disarm, 'the child branch keeps its signal-disarm leg');
        $taskPos = strpos($src, 'foreach ($task($chunk)', $disarm);
        $this->assertIsInt($taskPos, 'the child arm must reach its task loop after the hygiene legs');
        $childArm = substr($src, $disarm, $taskPos - $disarm);
        $this->assertMatchesRegularExpression(
            '/@fclose\(\$parentEnd\);\s*self::closeInheritedParentEnds\(\$pipes\);/',
            $childArm,
            'own-end close and the registry sweep stay adjacent child-first acts, before any task byte is written'
        );
        $this->assertMatchesRegularExpression(
            '/self::closeInheritedParentEnds\(\$pipes\);[\s\S]*?\$pipes\[\$idx\]/',
            $src,
            'the sweep reads the registry as of BEFORE the parent registers this pair — the child never sweeps its own live task pair twice'
        );
        $this->assertSame(1, substr_count($src, 'private static function closeInheritedParentEnds'),
            'one sweep home — no forked duplicate of the hygiene leg');
    }

    // ── once-S98 (php-dup-finder-once-123, TEST-015): serial gate trio ──────
    //
    // E-16 ERRATUM: these methods were born AFTER the closing brace of
    // WorkerPoolTest — inside the file-tail S13WindowSink harness class
    // (a non-TestCase), where PHPUnit never collected them. Discovered
    // while landing the E-16 legs in the same file; the block was moved
    // into the real class and its two shape pins updated to the CURRENT
    // source truth (`< self::MIN_PARALLEL_ITEMS` — the literal `8` was
    // retired by a later refactor while the dead test kept asserting it).
    // The canary method below now finally IS the loud host-check it was
    // written to be.

    public function testIsAvailableTruthfullyReportsThisHostsForkPrimitives(): void
    {
        // The CI fleet is Linux with pcntl+posix compiled; if this ever
        // reads false, EVERY "pool" test below silently degrades into
        // the serial path while still being named green. This pin is
        // the canary that would surface that drift loudly.
        $this->assertTrue(WorkerPool::isAvailable(), 'pcntl_fork/pcntl_waitpid/posix_kill must exist on this host for the pool paths to be real');
    }

    public function testSerialFallbackGateIsTheAdvertisedThreeWayDisjunction(): void
    {
        // Shape pin (repo idiom): the documented serial contract is
        // workers=1, no-fork-primitives, OR too-few-items-to-beat-the-
        // spawn-cost. Only the first and third arms can execute on the
        // Linux fleet (the second needs a pcntl-less build), so a silent
        // narrowing of this line would drop the no-pcntl fallback with
        // zero red tests. Pin the trio AND its immediate serial body.
        $src = (string)file_get_contents(
            (new \ReflectionClass(WorkerPool::class))->getFileName()
        );
        $gate = $src;
        $pos = strpos($src, "
    public function runStreaming");
        if ($pos !== false) {
            $end = strpos($src, "
    }", $pos);
            $this->assertIsInt($end);
            $gate = substr($src, $pos, $end - $pos);
        }

        $this->assertMatchesRegularExpression(
            '/\$workers === 1 .*!self::isAvailable\(\).*count\(\$items\) < self::MIN_PARALLEL_ITEMS/',
            $gate,
            'the serial gate must keep all three arms: workers=1, !isAvailable(), <MIN_PARALLEL_ITEMS items'
        );

        $gatePos = strpos($gate, '$workers === 1');
        $this->assertIsInt($gatePos);
        $this->assertMatchesRegularExpression(
            '/\$workers === 1 \|\| !self::isAvailable\(\) \|\| count\(\$items\) < self::MIN_PARALLEL_ITEMS\) \{\s*yield from \$task\(\$items\);/',
            $gate,
            'the gate body must remain the direct serial yield — no fork bookkeeping past it'
        );
    }


    // ── E-16 (php-dup-finder-once-072 / once-094 / once-101 / once-180) ───
    //
    // Timing-bearing legs below follow the header doctrine's named
    // exceptions: the heartbeat arms literally await the kernel's 1-second
    // select parking, and the cancel-race legs ride an event ORDER the
    // fork choreography guarantees (silent sleeper, immediate killer).
    // Windows are generous (E-89 law) and every outcome is monotone.

    /**
     * Chunk choreography shared by the once-072 trio: bin0 (holds 1) is a
     * silent sleeper that would only ever speak 4 seconds later; bin1
     * (holds 2) dies or errors within microseconds of the fork. LPT over
     * equal weights is deterministic, so which socket firsts the select
     * batch is a FACT, not a race.
     *
     * @param  'kill'|'boom'  $bin1How
     */
    private static function e16RaceTask(string $bin1How): \Closure
    {
        return static function (array $batch) use ($bin1How): \Generator {
            if (in_array(1, $batch, true)) {
                usleep(4_000_000);
                yield 'post-broadcast';

                return;
            }
            if (in_array(2, $batch, true)) {
                if ($bin1How === 'boom') {
                    throw new \RuntimeException('cancel-race-boom');
                }
                posix_kill(getmypid(), SIGKILL);
                yield 'never-reached';

                return;
            }
            foreach ($batch as $x) {
                yield 'ok-' . $x;
            }
        };
    }

    /**
     * The exact poll count the drain loop burns before a verdict arm on
     * the FIRST select event: entry probe (1) + drain head check (2). The
     * race tests therefore arm on call THREE — inside the verdict arm —
     * which the pre-fix loop never reaches because it throws first.
     */
    private static function e16ThirdCallCancels(): \Closure
    {
        $calls = 0;

        return static function () use (&$calls): bool {
            $calls++;

            return $calls >= 3;
        };
    }

    public function testCancelThatRacesKilledChildsEofEndsQuietInsteadOfThrowing(): void
    {
        // once-072: a Ctrl+C whose SIGTERM'd child's EOF lands in the SAME
        // select batch used to lose the race to the EOF arm's
        // collect-and-verdict: "Worker N was killed by signal 9 (SIGKILL)
        // mid-chunk" escaped the parent before the next head poll, turning
        // the consumer's exit-130 partial-report path into an uncaught
        // trace. The arm now consults the cancel first — quiet abort,
        // straggler finally owns the reap.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $seen = [];
            foreach ($pool->runStreaming(
                range(1, 16),
                self::e16RaceTask('kill'),
                self::e16ThirdCallCancels(),
            ) as $record) {
                $seen[] = $record;
            }
            $this->assertSame([], $seen, 'the killed child was never scheduled to deliver records before its death');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testCancelThatRacesErrorFrameEndsQuietInsteadOfThrowing(): void
    {
        // once-072, __error arm: a worker-failure frame that arrives in
        // the same batch as the cancel must not throw over the quiet
        // abort path either — same contract, different arm.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $seen = [];
            foreach ($pool->runStreaming(
                range(1, 16),
                self::e16RaceTask('boom'),
                self::e16ThirdCallCancels(),
            ) as $record) {
                $seen[] = $record;
            }
            $this->assertSame([], $seen);
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testVerdictArmsStayLiveWhenNoCancelEverArms(): void
    {
        // Counter-belt for both E-16 arms: a run nobody cancels must STILL
        // fail loud on signal death and on __error frames — the
        // consult-cancel prelude may quiet real aborts, never accidents.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            foreach (['kill' => '/killed by signal 9 \(SIGKILL\) mid-chunk/', 'boom' => '/Worker \d+ failed: cancel-race-boom/'] as $how => $pattern) {
                $pool   = new WorkerPool(workers: 2);
                $caught = null;
                try {
                    foreach ($pool->runStreaming(
                        range(1, 16),
                        self::e16RaceTask($how),
                        static fn(): bool => false,
                    ) as $ignored) {
                    }
                } catch (\RuntimeException $e) {
                    $caught = $e;
                }
                $this->assertNotNull($caught, "an un-cancelled '$how' child must still throw");
                $this->assertMatchesRegularExpression($pattern, $caught->getMessage());
                $this->assertPoolLeftNoStrayChildren();
            }
        });
    }

    public function testHeartbeatSuspendsStreamOnQuietTimeoutWithinOnePulse(): void
    {
        // once-094: with every child silent the timeout arm used to spin
        // WITHOUT suspending the generator — a TUI pump painting on
        // records saw zero ticks. The installed heartbeat converts each
        // full-quiet second into one suspension carrying its marker; the
        // consumer breaks on it, so the first pulse is a direct measure of
        // the arm's bound (~1s kernel park; 3.5s is slack for loaded CI).
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool = new WorkerPool(workers: 2);
            $beats = 0;
            $heartbeat = static function () use (&$beats) {
                $beats++;

                return 'idle-pulse';
            };
            $seen    = [];
            $start   = microtime(true);
            $gen     = $pool->runStreaming(
                range(1, 16),
                static function (array $batch): \Generator {
                    usleep(4_000_000);
                    yield 'late-' . $batch[0];
                },
                null,
                $heartbeat,
            );
            foreach ($gen as $record) {
                $seen[] = $record;
                if ($record === 'idle-pulse') {
                    break;
                }
            }
            $elapsed = microtime(true) - $start;
            unset($gen);
            gc_collect_cycles();
            $this->assertSame(['idle-pulse'], $seen, 'the first quiet pulse must reach the consumer as-is');
            $this->assertGreaterThanOrEqual(1, $beats);
            $this->assertLessThanOrEqual(3.5, $elapsed, 'a full-quiet second must suspend the generator on the timeout arm, not spin past it');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testSilentHeartbeatPulseInjectsNothingAndLeavesCancelLive(): void
    {
        // once-094, null-return arm: a heartbeat that answers with null
        // takes the suspension WITHOUT joining the stream — records stay
        // pure — and the head cancel poll keeps running between pulses,
        // so the cooperative abort still lands within one pulse of the
        // flag flipping.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $pool  = new WorkerPool(workers: 2);
            $ticks = 0;
            $heartbeat = static function () use (&$ticks) {
                $ticks++;

                return null;
            };
            $cancel = static function () use (&$ticks): bool {
                return $ticks >= 2;
            };
            $seen = [];
            foreach ($pool->runStreaming(
                range(1, 16),
                static function (array $batch): \Generator {
                    usleep(4_000_000);
                    yield 'late-' . $batch[0];
                },
                $cancel,
                $heartbeat,
            ) as $record) {
                $seen[] = $record;
            }
            $this->assertSame([], $seen, 'a null pulse never appears on the record stream');
            $this->assertGreaterThanOrEqual(2, $ticks, 'the timeout arm kept beating while the children stayed silent');
            $this->assertPoolLeftNoStrayChildren();
        });
    }

    public function testHeartbeatIsAnOptionalTrailingParameterKeepingLegacyCallsByteIdentical(): void
    {
        // once-094 seam shape: every historical consumer calls with three
        // arguments and the pool's own stage-site pin (state-cancelled-
        // probe test) asserts exactly three args at call sites — the
        // heartbeat must live at position 4, nullable, default null.
        $params = (new \ReflectionMethod(WorkerPool::class, 'runStreaming'))->getParameters();
        $this->assertCount(4, $params);
        $this->assertSame('heartbeat', $params[3]->getName());
        $this->assertTrue($params[3]->isOptional());
        $this->assertNull($params[3]->getDefaultValue());
        $this->assertSame('?Closure', (string) $params[3]->getType());
    }

    public function testAbandonedChildIsReapedByTheLedgerSweepAtNextPoolEntry(): void
    {
        // once-180, the core zombie probe: a child that outlived every
        // reap window sits on the ledger as a corpse answering signal 0.
        // The next pool entry revisits it WNOHANG-style and RETIRES it —
        // pid fully gone, list drained. Pre-fix the abandon arm was the
        // forgetting: the zombie stood until host teardown.
        if (!WorkerPool::isAvailable() || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $ledger = new \ReflectionProperty(WorkerPool::class, 'abandonedPids');
        $original = $ledger->getValue(null);
        $pid = pcntl_fork();
        if ($pid === 0) {
            posix_kill(getmypid(), SIGKILL);
            exit(129);
        }
        try {
            usleep(60_000); // schedule the death; the corpse stays unreaped
            // A zombie ANSWERS signal 0 and is still collectable — NO
            // waitpid probe here: WNOHANG waitpid on our own zombie REAPS
            // it (returns the pid), which would retire the corpse outside
            // the ledger and destroy what the sweep is supposed to own.
            $this->assertTrue(@posix_kill($pid, 0), 'the corpse must still answer before the sweep');
            $ledger->setValue(null, array_merge($original, [$pid]));
            foreach ((new WorkerPool(workers: 1))->runStreaming([], static fn(array $b): array => $b) as $ignored) {
            }
            $this->assertNotContains($pid, $ledger->getValue(null), 'the entry sweep retired it off the ledger');
            $this->assertHostilePidGone($pid, 'the once-180 abandoned corpse');
        } finally {
            $ledger->setValue(null, $original);
            @pcntl_waitpid($pid, $st, WNOHANG);
        }
    }

    public function testVanishedForeignPidDropsOffTheAbandonedLedger(): void
    {
        // once-180, ECHILD arm: a pid that is no longer our child and no
        // longer exists (reaped clean, number not yet reused) is dropped
        // by the same sweep without any block or error.
        if (!WorkerPool::isAvailable() || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $ledger = new \ReflectionProperty(WorkerPool::class, 'abandonedPids');
        $original = $ledger->getValue(null);
        $pid = pcntl_fork();
        if ($pid === 0) {
            exit(0);
        }
        $status = 0;
        pcntl_waitpid($pid, $status); // this test is the reaper: now it is merely GONE
        try {
            $ledger->setValue(null, array_merge($original, [$pid]));
            foreach ((new WorkerPool(workers: 1))->runStreaming([], static fn(array $b): array => $b) as $ignored) {
            }
            $this->assertNotContains($pid, $ledger->getValue(null), 'a vanished pid must not linger on the ledger');
        } finally {
            $ledger->setValue(null, $original);
        }
    }

    public function testAbandonmentAndPulseWiringArePinnedInTheSourceShape(): void
    {
        // Static shape pins (house doctrine — the serial-gate census above
        // is the precedent): the E-16 arms are control-flow contracts a
        // future refactor can silently delete while every behavioural
        // test still passes on a lucky schedule.
        $src = (string) file_get_contents((new \ReflectionClass(WorkerPool::class))->getFileName());

        $rsPos = strpos($src, "
    public function runStreaming");
        $this->assertIsInt($rsPos, 'runStreaming must exist');
        $rsEnd = strpos($src, "
    }", $rsPos);
        $this->assertIsInt($rsEnd);
        $rs = substr($src, $rsPos, $rsEnd - $rsPos);

        // (a) the entry sweep precedes the empty-items return: even a
        //     no-work call is a hygiene tick on a long-lived host.
        $entry = strpos($rs, 'self::reapAbandonedChildren();');
        $empty = strpos($rs, 'if (!$items) return;');
        $this->assertIsInt($entry);
        $this->assertIsInt($empty);
        $this->assertLessThan($empty, $entry, 'the abandoned sweep must run BEFORE the empty-items gate');

        // (b) the straggler finally takes the same sweep last.
        $this->assertSame(2, substr_count($rs, 'self::reapAbandonedChildren();'),
            'runStreaming owns exactly two sweep seats: entry and finally');
        $straggler = strpos($rs, 'self::terminateStraggler($pid);');
        $last      = strrpos($rs, 'self::reapAbandonedChildren();');
        $this->assertIsInt($straggler);
        $this->assertGreaterThan($straggler, $last, 'the finally sweep must trail the straggler ladder');

        // (c) the cancel is consulted at all three polling seats: the
        //     drain head check (shell-S12) plus the two E-16 verdict
        //     arms — each carries the identical consult-before-quiet
        //     prelude (EOF and __error must diagnose only after
        //     asking whether this run was cancelled).
        $this->assertSame(3, preg_match_all('/if \(\$cancel !== null && \$cancel\(\)\) \{\s*\$cancelledRun = true;\s*break;\s*\}/', $rs),
            'head check + EOF arm + __error arm must each carry the consult prelude (S12 head may never be deleted with the arms)');

        // (d) the quiet timeout arm suspends on a non-null pulse.
        $this->assertSame(1, preg_match('/if \(\$heartbeat !== null\) \{\s*\$pulse = \$heartbeat\(\);\s*if \(\$pulse !== null\) \{\s*yield \$pulse;/s', $rs),
            'the heartbeat seam must yield only NON-null pulses and stay inert when uninstalled');

        // (e) the hygiene abandon enrols; the straggler re-probe enrols.
        $cvPos = strpos($src, "
    private static function collectVerificationChild");
        $this->assertIsInt($cvPos);
        $cv = substr($src, $cvPos, strpos($src, "
    }", $cvPos) - $cvPos);
        $this->assertSame(1, preg_match('/self::abandonChild\(\$childPid\);\s*return 0;/', $cv),
            'the spent-hygiene-budget arm must enrol before returning');
        $tsPos = strpos($src, "
    private static function terminateStraggler");
        $this->assertIsInt($tsPos);
        $ts = substr($src, $tsPos, strpos($src, "
    }", $tsPos) - $tsPos);
        $this->assertSame(1, substr_count($ts, 'BoundedShutdown::pidExited'),
            'one probe identity for the whole ladder (a per-seat re-spelling would invite pure-call caching of a TIME-MUTATING answer)');
        $this->assertSame(1, preg_match('/if \(BoundedShutdown::escalate\(.*?return;.*?self::abandonChild\(\$pid\);/s', $ts),
            'the straggler ladder must enrol exactly on escalate\'s honest not-gone verdict');
    }

    public function testSerialFallbackNoticeNamesTheRealFlagAndNeverAnInventedOne(): void
    {
        // once-101 belt (in-lock half): the notice's requested-count arm
        // echoes the transport's ACTUAL flag — the review-era '--pool-size'
        // fiction (retired by once-S51) must never resurface, and the auto
        // arm keeps its wording. The docs-pointer tail is pinned in lock
        // step by the E-82 parity test and intentionally NOT re-pinned
        // here — see the lane report for the routing erratum this leaves.
        $notice = WorkerPool::serialFallbackNotice(5, '--workers');
        $this->assertStringContainsString('--workers 5', $notice);
        $this->assertStringNotContainsString('--pool-size', $notice);
        $this->assertStringNotContainsString('--serve-workers', $notice);
        $auto = WorkerPool::serialFallbackNotice(0, '--workers');
        $this->assertStringContainsString('auto (CPU-count) worker selection', $auto);
        $this->assertStringNotContainsString('--pool-size', $auto);
    }

    // ── sh-25 (php-dup-finder-shell-027): the parent drain collects on a
    //    monotonic-TIME cadence, not a select-iteration count ─────────────

    /**
     * Choreography shared by both cadence pins: two workers, 32 items per
     * chunk, and the task DRIPS one record per 2 ms — the parent wakes per
     * arrival burst and re-reads the (seamed) clock at the drain head
     * dozens of times per run, while the fake clock keeps every lap a
     * fraction of a millisecond apart. Timing legs follow the E-89 law
     * (generous windows, monotone outcomes, double-run).
     *
     * @return \Closure(array): \Generator
     */
    private static function sh25DripTask(): \Closure
    {
        return static function (array $batch): \Generator {
            foreach ($batch as $x) {
                usleep(2_000);
                yield 'drip-' . $x;
            }
        };
    }

    public function testGcCadenceCollectsNothingAcrossSubMillisecondDrainLaps(): void
    {
        // shell-027, first half: the pre-fix gate fired gc_collect_cycles()
        // every 10th select iteration — milliseconds apart under load, the
        // thrash the finding names. With the seamed clock answering every
        // lap only 0.1 ms apart, a full drip run (dozens of laps, far more
        // than ten) must collect ZERO times.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $reads    = 0;
            $collects = 0;
            WorkerPool::setGcClock(static function () use (&$reads): float {
                $reads++;

                return $reads * 0.0001;
            });
            WorkerPool::setGcCycleCollector(static function () use (&$collects): void {
                $collects++;
            });
            try {
                $pool = new WorkerPool(workers: 2);
                $seen = [];
                foreach ($pool->runStreaming(range(1, 64), self::sh25DripTask()) as $record) {
                    $seen[] = $record;
                }
                $expected = array_map(static fn (int $x): string => 'drip-' . $x, range(1, 64));
                sort($seen);
                sort($expected);
                $this->assertSame($expected, $seen, 'the drip run must stream every record intact');
            } finally {
                WorkerPool::setGcClock(null);
                WorkerPool::setGcCycleCollector(null);
            }
            // Non-vacuity: the drain really sat through more laps than the
            // old gate's ten — every while-lap reads the clock at the head.
            $this->assertGreaterThanOrEqual(12, $reads);
            $this->assertSame(0, $collects, 'ten-plus sub-millisecond laps must feed no collect');
        });
        $this->assertPoolLeftNoStrayChildren();
    }

    public function testGcCadenceCollectsExactlyOnceWhenTheIntervalElapses(): void
    {
        // shell-027, second half: crossing the 0.5 s mark fires EXACTLY one
        // collect. The clock then freezes just past the boundary, so every
        // remaining lap sits 0 s from the post-collect anchor — the beat
        // stays silent for the rest of the run. The iteration-count shape
        // would collect again on the next tenth lap; an "every loop" shape
        // collects on every lap; both die on these pins.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }
        $this->withCpuEnv('2', function (): void {
            $reads    = 0;
            $collects = 0;
            WorkerPool::setGcClock(static function () use (&$reads): float {
                $reads++;

                // laps 1..11 stay sub-millisecond apart; from lap 12 the
                // clock has advanced past the 0.5 s interval and stops.
                return $reads >= 12 ? 0.6 : $reads * 0.0001;
            });
            WorkerPool::setGcCycleCollector(static function () use (&$collects): void {
                $collects++;
            });
            try {
                $pool = new WorkerPool(workers: 2);
                $seen = [];
                foreach ($pool->runStreaming(range(1, 64), self::sh25DripTask()) as $record) {
                    $seen[] = $record;
                }
                $this->assertCount(64, $seen);
            } finally {
                WorkerPool::setGcClock(null);
                WorkerPool::setGcCycleCollector(null);
            }
            // Premise: the run outlived the crossing (read 12) by at least
            // one more lap — so "exactly once" measures the anchored tail,
            // not an early finish.
            $this->assertGreaterThanOrEqual(13, $reads);
            $this->assertSame(1, $collects, 'the interval crossing must feed exactly one collect');
        });
        $this->assertPoolLeftNoStrayChildren();
    }
}

/**
 * shell-S13 harness: a userland write sink that can simulate a transient
 * would-block (return 0 on one numbered stream_write call) or a hard
 * refusal (every call), accepting everything else in full. PHP core
 * re-chunks each fwrite into its own device calls (8 KiB), so a call-index
 * refusal drives the exact sequence writeRecord must survive: a SHORT
 * acceptance (>0 — the cursor must advance by what the device took)
 * followed by a zero return on a stream in BLOCKING mode (an error
 * posture). Wrappers cannot be armed non-blocking (stream_set_blocking has
 * no effect), which keeps the blocking arms landing on awaitWritable()'s
 * mode gate instead of its wait loop.
 */
class S13WindowSink
{
    /** @var mixed */
    public $context;

    /** @var list<int> length of every stream_write call, in order */
    public static array $requests = [];

    /** @var string everything the sink accepted, concatenated (the wire) */
    public static string $delivered = '';

    /** 1-based call index that must answer 0 once (a would-block); 0 disables */
    public static int $refuseCall = 0;

    /** when true every call answers 0 (a stream that will not take data at all) */
    public static bool $refuseAll = false;

    public static function reset(): void
    {
        self::$requests    = [];
        self::$delivered   = '';
        self::$refuseCall  = 0;
        self::$refuseAll   = false;
    }

    public function stream_open($path, $mode, $options, &$opened_path)
    {
        return true;
    }

    public function stream_write($data)
    {
        self::$requests[] = strlen($data);
        if (self::$refuseAll) {
            return 0;
        }
        if (self::$refuseCall !== 0 && count(self::$requests) === self::$refuseCall) {
            return 0;
        }
        self::$delivered .= $data;
        return strlen($data);
    }

    public function stream_eof()
    {
        return false;
    }

    public function stream_close()
    {
    }
}