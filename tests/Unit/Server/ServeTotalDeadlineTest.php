<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Cli\ServeCommand;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;

/**
 * E-30 (php-dup-finder-once-065): the serve header/body read loops applied
 * PER-READ timeouts whose window restarts on every chunk — a
 * 1-byte-per-4s dribble keeps every read "fresh" and holds a serial worker
 * FOREVER. The fix arms a TOTAL per-request deadline anchored at accept
 * ({@see ServeCommand::CLIENT_REQUEST_DEADLINE_SECONDS}, seam
 * {@see ServeCommand::$requestDeadlineSeconds}): both raw-read loops
 * re-check the budget before every read through the single clock seam
 * {@see readBudgetMs()} (verified by the structural pin below), and each
 * armed window is clamped to the remaining budget, so no read can reach
 * past the deadline.
 *
 * Harness (mirrors the two serve idioms — ServeCommandTest socketpair +
 * AnalysisWorkerStallDeadlineTest forked child with self-kill belts):
 * every leg drives handleClient() inline over a unix socketpair — NEVER a
 * bound port, the fleet's serve suites own those. The dribble writer is a
 * forked child (alarm + bounded loop self-kill; the parent's close of the
 * daemon end releases it early) and every elapsed assertion sits at the
 * ~2x-seam budget so a broken deadline CANNOT hang the suite: it fails
 * late, it never hangs. Positive controls pin the other half of the law:
 * a slow-but-live client that finishes INSIDE the budget is still served
 * (the clamp arms windows, it does not pre-empt honest traffic).
 */
final class ServeTotalDeadlineTest extends TestCase
{
    /** Seamed total budget for the dribble legs (worst-case test cost ~2x). */
    private const DEADLINE_SEAM_SECONDS = 2;

    /** Dribble cadence: well inside the 500 ms grace and the 5 s window. */
    private const DRIBBLE_INTERVAL_US = 100_000;

    /** Body-dribble cadence: every window stays "fresh" pre-E-30 forever. */
    private const BODY_DRIBBLE_INTERVAL_US = 300_000;

    /** Cadence for the slow-but-live control: finishes inside the seam. */
    private const LIVE_DIBBLE_INTERVAL_US = 40_000;

    /** Endless-traffic belt: filler bytes the header dribble writes after the prefix. */
    private const FILLER_LIMIT = 40;

    /** Child self-kill alarm — the child can never outlive its test. */
    private const CHILD_ALARM_SECONDS = 6;

    private ?int $childPid = null;

    protected function tearDown(): void
    {
        if ($this->childPid !== null) {
            $this->reapChild($this->childPid);
            $this->childPid = null;
        }
    }

    // ------------------------------------------------------------------
    // Behavioural legs — the acceptance probe, hermetic over a socketpair
    // ------------------------------------------------------------------

    public function testDribblingHeadersHitTheTotalDeadlineAndAnswer408(): void
    {
        // THE finding: one byte every 100 ms (cadence far under every
        // window), request never completes. No single read ever times
        // out — the TOTAL budget is what releases the connection, with
        // the same 408 road as every other deadline. (Pre-E-30 this leg
        // ran until the child self-killed, then answered 400 — the
        // 408 prefix plus the ~2x-seam bound below kill that mutant.)
        $command = $this->seamedCommand();

        [$raw, $elapsed] = $this->driveDribble(
            $command,
            '',
            "GET /healthz HTTP/1.1\r\nHost: x\r\n",
            'X',
            self::DRIBBLE_INTERVAL_US
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'the budget must be SPENT, not skipped — an early release is a different bug');
        $this->assertLessThan(5.0, $elapsed, 'the dribble must be cut at the total deadline (~2x seam with scheduling slack), never at child-death');
    }

    public function testDribblingBodyHitsTheTotalDeadlineAndAnswer408(): void
    {
        // The loop the plan cites at :1049-1063: headers complete
        // instantly, then the ANNOUNCED body dribbles one byte every
        // 300 ms — under the 5 s per-read window forever. The body
        // loop's budget re-check owns this release (pre-E-30 the child
        // would either finish the lie at ~9 s and take an application
        // 400, or die on its alarm into the same 400 — both fail the
        // 408 prefix here).
        $command = $this->seamedCommand();

        [$raw, $elapsed] = $this->driveDribble(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nContent-Length: 30\r\n\r\n",
            '{"paths":[1',
            '2',
            self::BODY_DRIBBLE_INTERVAL_US
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertGreaterThanOrEqual(1.0, $elapsed);
        $this->assertLessThan(5.0, $elapsed, 'the body loop must honour the total budget, not restart its window on every dribble byte');
    }

    public function testLoopServesHealthzPromptlyAfterTheDribbler(): void
    {
        // "the loop serves /healthz again promptly" — the acceptance
        // half sh-29 will re-run as its own pin: the SAME command
        // instance that cut a dribble admits and answers a fresh,
        // complete client immediately. No wedged state survives the
        // total-deadline release.
        $command = $this->seamedCommand();

        [$stalled] = $this->driveDribble(
            $command,
            '',
            "GET /healthz HTTP/1.1\r\nHost: x\r\n",
            'X',
            self::DRIBBLE_INTERVAL_US
        );
        $this->assertStringStartsWith('HTTP/1.1 408', $stalled);

        [$next, $nextElapsed] = $this->driveComplete(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n"
        );
        $this->assertStringStartsWith('HTTP/1.1 200', $next);
        $this->assertStringEndsWith('ok', $next);
        $this->assertLessThan(0.5, $nextElapsed, 'the next client pays nothing for the dribble the deadline already cut');
    }

    public function testStalledMidReadWindowIsClampedToRemainingBudget(): void
    {
        // The clamp half of the law, pinned WITHOUT the fork harness:
        // the seam budget is 1 s but the per-read window is the shipped
        // 5 s default. A partial-header client writes once and goes
        // silent; the SECOND read's window must be clamped to the
        // remaining budget, so the release lands at ~1 s — the
        // unclamped pre-E-30 arm would wait the full 5 s and blow the
        // 3 s ceiling below.
        $command = new ServeCommand();
        $command->requestDeadlineSeconds = 1;

        [$raw, $elapsed] = $this->driveComplete(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertGreaterThanOrEqual(0.5, $elapsed, 'the clamped window really fired — not an immediate break');
        $this->assertLessThan(3.0, $elapsed, 'the read window must be clamped to the remaining total budget, never armed at the full 5 s default');
    }

    public function testSlowButLiveClientWithinBudgetIsNeverCutOff(): void
    {
        // The flip side the docs sentence promises: the clamp only arms
        // windows, it never pre-empts honest traffic. A client that
        // dribbles the COMPLETE request (every window fresh, every read
        // satisfied) at 40 ms per byte finishes at ~1.4 s — inside the
        // 2 s seam — and is served its 200.
        $command = $this->seamedCommand();

        [$raw, $elapsed] = $this->driveDribble(
            $command,
            '',
            "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n",
            '',
            self::LIVE_DIBBLE_INTERVAL_US
        );

        $this->assertStringStartsWith('HTTP/1.1 200', $raw);
        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'the leg really dribbled');
        $this->assertLessThan(2.0, $elapsed, 'a slow-but-live request that finishes inside the budget must be served, not 408-cut');
    }

    public function testExpiredBudgetRefusesBeforeTheFirstRead(): void
    {
        // Defensive arm belt: with a 0 s seam the budget is already gone
        // when handleClient anchors it — the connection is answered 408
        // WITHOUT ever arming a read (the pre-loop check the structural
        // pin below names), instantly and with no data in flight.
        $command = new ServeCommand();
        $command->requestDeadlineSeconds = 0;

        [$raw, $elapsed] = $this->driveComplete(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n"
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    // ------------------------------------------------------------------
    // Structural + default pins — the seam's shape is law for the chain
    // (E-30 heads the ServeCommand chain; dependents read this seam)
    // ------------------------------------------------------------------

    public function testTotalDeadlineDefaultIsTheDocumentedConstantAndSeamFallback(): void
    {
        // Same idiom as the shell-S09 read-window pin: the default is
        // unconditionally the class constant, the seam is the only
        // override, and docs/SERVER.md carries the number.
        $this->assertSame(15, ServeCommand::CLIENT_REQUEST_DEADLINE_SECONDS);

        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $this->assertStringContainsString(
            '$this->requestDeadlineSeconds ?? self::CLIENT_REQUEST_DEADLINE_SECONDS',
            $src,
            'handleClient must fall back to the documented constant'
        );

        $docs = (string)file_get_contents(dirname(__DIR__, 3) . '/docs/SERVER.md');
        $this->assertStringContainsString('CLIENT_REQUEST_DEADLINE_SECONDS', $docs);
        $this->assertStringContainsString('15 s', $docs, 'the knob table must carry the shipped default');
    }

    public function testDeadlineIsAnchoredOnceAndCheckedInBothRawReadLoops(): void
    {
        // Code-inspection pin for the acceptance wording (mirrors the
        // shell-S04 structural test its sibling ServeCommandTest owns):
        // the deadline is computed at the top of the service (anchored
        // at accept), the budget seam is consulted inside BOTH raw-read
        // loops — not just one — and no ambient clock read is scattered
        // through the legs (microtime appears for the deadline math
        // exactly where the seam and the anchor live).
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function handleClient($client, Application $app): void');
        $this->assertIsInt($start, 'handleClient must exist');
        $method = substr($src, $start, (int)strpos($src, "\n    }", $start) - $start);

        $anchor = strpos($method, '$deadline = microtime(true) + ($this->requestDeadlineSeconds ?? self::CLIENT_REQUEST_DEADLINE_SECONDS)');
        $headerLoop = strpos($method, 'while (!feof($client))');
        $bodyLoop = strpos($method, 'while (strlen($body) < $expected');
        $this->assertIsInt($anchor, 'the total deadline must be anchored in handleClient');
        $this->assertIsInt($headerLoop);
        $this->assertIsInt($bodyLoop);
        $this->assertLessThan($headerLoop, $anchor, 'the deadline must be anchored before the first read');

        $headerRegion = substr($method, $headerLoop, $bodyLoop - $headerLoop);
        $bodyRegion = substr($method, $bodyLoop);
        $this->assertStringContainsString('self::readBudgetMs($deadline, $windowMs)', $headerRegion);
        $this->assertStringContainsString('self::readBudgetMs($deadline, $readWindowMs)', $bodyRegion);
        $this->assertStringContainsString('stream_set_timeout($client,', $headerRegion, 'the header loop re-arms its clamped window per read');
        $this->assertStringContainsString('stream_set_timeout($client,', $bodyRegion, 'the body loop re-arms its clamped window per read');

        // One clock home: inside the seam helper the single remaining
        // readBudgetMs math reads microtime; handleClient itself reads it
        // exactly once (the anchor).
        $helper = substr(
            $src,
            (int)strpos($src, 'private static function readBudgetMs'),
            (int)strpos($src, "\n    }", (int)strpos($src, 'private static function readBudgetMs')) - (int)strpos($src, 'private static function readBudgetMs')
        );
        $this->assertSame(1, substr_count($helper, 'microtime(true)'));
        $this->assertSame(1, substr_count($method, 'microtime(true)'), 'no ambient clock reads scattered in the loops');
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    private function seamedCommand(): ServeCommand
    {
        $command = new ServeCommand();
        $command->requestDeadlineSeconds = self::DEADLINE_SEAM_SECONDS;
        return $command;
    }

    /**
     * Fork a byte-dribbling writer onto one end of a socketpair and drive
     * handleClient() on the other. The child writes $immediate in one go,
     * then $slow one byte per $intervalUs, then $filler one byte per
     * interval up to FILLER_LIMIT times; alarm + loop bound are its
     * self-kill belts, and closing the daemon end releases it early.
     *
     * @return array{0:string,1:float} raw response + handleClient wall-seconds
     */
    private function driveDribble(
        ServeCommand $command,
        string $immediate,
        string $slow,
        string $filler,
        int $intervalUs
    ): array {
        $this->requireForkHarness();
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'pcntl_fork failed');
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(self::CHILD_ALARM_SECONDS);
            fclose($peer);
            // One honest write check: a dead peer answers 0/false.
            $dead = static function (string $bytes) use ($client): bool {
                $written = @fwrite($client, $bytes);
                return $written === false || $written === 0;
            };
            if ($immediate !== '' && $dead($immediate)) {
                exit(0);
            }
            foreach (str_split($slow) as $byte) {
                usleep($intervalUs);
                if ($dead($byte)) {
                    exit(0);
                }
            }
            for ($i = 0; $i < self::FILLER_LIMIT && $filler !== ''; $i++) {
                usleep($intervalUs);
                if ($dead($filler)) {
                    exit(0);
                }
            }
            exit(0);
        }
        $this->childPid = $pid;

        $app = new Application(new JobQueue());
        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        // Release the writer (its next fwrite sees the closed end), reap
        // it — never a loose child — and collect what handleClient wrote.
        @fclose($peer);
        $this->reapChild($pid);
        $this->childPid = null;
        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        return [$raw, $elapsed];
    }

    /**
     * Drive one handleClient() over a socketpair, writing $request in a
     * single fwrite before the call (ServeCommandTest::driveClient idiom).
     * A partial frame that never completes spends (a clamped) window on
     * the silent read before the 408 leg answers.
     *
     * @return array{0:string,1:float} raw response + handleClient wall-seconds
     */
    private function driveComplete(ServeCommand $command, string $request): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $this->assertNotFalse(@fwrite($client, $request));

        $app = new Application(new JobQueue());
        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        @fclose($peer);
        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        return [$raw, $elapsed];
    }

    /**
     * Bounded reap: the child self-kills (alarm/writer-close); the
     * SIGKILL belt + 5 s ceiling guarantee a broken leg can never hang
     * the suite past its ~2x-seam budget.
     */
    private function reapChild(int $pid): void
    {
        $status = 0;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $collected = @pcntl_waitpid($pid, $status, WNOHANG);
            if ($collected === $pid || $collected === -1) {
                return;
            }
            usleep(10_000);
        }
        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGKILL);
        }
        @pcntl_waitpid($pid, $status, WNOHANG);
    }

    private function requireForkHarness(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_alarm') || !defined('SIGALRM') || !defined('SIG_DFL')) {
            $this->markTestSkipped('fork/alarm harness unavailable');
        }
    }
}
