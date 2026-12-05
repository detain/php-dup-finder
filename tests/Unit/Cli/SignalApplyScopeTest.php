<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\SignalHandler;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * once-S67 (php-dup-finder-once-137) — the apply-scope press grammar of
 * SignalHandler, tested at the disposition venue itself.
 *
 * The install() contract splits:
 *   - applyScope: false (the once-S75 default, what the watch/TUI/boot
 *     scopes keep): byte-identical old grammar — press 2 exits 130 from
 *     inside the handler. That OPPOSITE arm stays pinned where it has
 *     always lived: SignalHandlerTest::testSecondPressExits130Immediately
 *     NotAfterAThird and its reap/no-launder siblings (never duplicated
 *     here, never touched by this step).
 *   - applyScope: true (the --apply posture): press 1 keeps the
 *     cooperative sink; press 2 RECORDS the apply-interrupt flag and the
 *     process LIVES (the stranding class is the handler-side exit —
 *     removed for this scope only); press 3 keeps the hard
 *     reap-and-exit-now escape hatch, so a wedged write is still one
 *     press away from death (the grace→force ladder, shell-S04 posture
 *     vocabulary — no new timer system, the same bounded drain venue).
 *
 * Every wait here is bounded (BoundedShutdown::waitBounded WNOHANG poll
 * + escalation SIGKILL + loud fail) and every press lands through the
 * two-kill-deliver-two-dispatch-points idiom the once-S75 harness
 * established. pcntl/posix + Linux gating mirrors
 * tests/Unit/Cli/SignalHandlerTest::requireSignals — portability
 * statements, never evasions.
 */
final class SignalApplyScopeTest extends TestCase
{
    private const REAP_BUDGET_S = 20.0;

    private function requireSignals(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_async_signals')
            || !function_exists('pcntl_fork')
            || !function_exists('pcntl_waitpid')
            || !function_exists('posix_kill')
            || !function_exists('posix_getpid')
            || PHP_OS_FAMILY !== 'Linux'
        ) {
            $this->markTestSkipped('pcntl/posix unavailable — the apply-scope signal contract cannot be exercised here');
        }
    }

    public function testSecondPressInApplyScopeRecordsTheFlagAndTheProcessLives(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(static function (): void {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            $restore = SignalHandler::install(static function (): void {
            }, applyScope: true);
            posix_kill(posix_getpid(), SIGINT); // press 1 — cooperative sink
            posix_kill(posix_getpid(), SIGINT); // press 2 — must FLAG, never exit in here
            $flagged = SignalHandler::applyInterruptFlagged();
            $restore();
            exit($flagged ? 0 : 91); // 91 = the second press never recorded the flag
        });

        $this->assertSame(
            0,
            $outcome['code'],
            'in an apply scope the second SIGINT records the apply-interrupt flag and control returns to the loop '
            . '(130 here = the press-2 arm regressed to the stranding in-handler exit, 91 = no record, 99 = fell through)'
        );
        $this->assertNull($outcome['signal'], 'the process was not signal-killed either — the flag is the whole story');
    }

    public function testThirdPressKeepsTheHardEscapeHatch(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(static function (): void {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            SignalHandler::install(static function (): void {
            }, applyScope: true);
            posix_kill(posix_getpid(), SIGINT);
            posix_kill(posix_getpid(), SIGINT);
            posix_kill(posix_getpid(), SIGINT); // press 3 — the wedged-window hatch stays one press away
            exit(94); // unreachable if the third press owns the hard posture
        });

        $this->assertSame(130, $outcome['code'], 'press 3 in an apply scope still exits 130 NOW, honestly and reaped');
        $this->assertNull($outcome['signal'], 'exit 130 is OUR honest code, not an uncaught signal death');
        $this->assertLessThan(2.0, $outcome['elapsed'], 'the escape hatch lands immediately — no wait loop was added');
    }

    public function testFreshApplyScopeDropsAStaleFlag(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(static function (): void {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            $first = SignalHandler::install(static function (): void {
            }, applyScope: true);
            posix_kill(posix_getpid(), SIGINT);
            posix_kill(posix_getpid(), SIGINT);
            $raised = SignalHandler::applyInterruptFlagged();
            $first();
            if (!$raised) {
                exit(91);
            }
            // A scope that never consumes (aborted lane, re-run) must not
            // hand its spent flag to the next arm — the per-scope press
            // law, extended to the record.
            $second = SignalHandler::install(static function (): void {
            }, applyScope: true);
            $stale  = SignalHandler::applyInterruptFlagged();
            $second();
            exit($stale ? 92 : 0); // 92 = stale flag inherited
        });

        $this->assertSame(0, $outcome['code'], 'a fresh install(applyScope: true) starts its own flag record');
    }

    public function testConsumeApplyInterruptReadsOnceAndClears(): void
    {
        $this->requireSignals();

        $outcome = $this->forkChild(static function (): void {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            $restore = SignalHandler::install(static function (): void {
            }, applyScope: true);
            posix_kill(posix_getpid(), SIGINT);
            posix_kill(posix_getpid(), SIGINT);
            $seen     = SignalHandler::applyInterruptFlagged();
            $consumed = SignalHandler::consumeApplyInterrupt();
            $after    = SignalHandler::applyInterruptFlagged();
            $second   = SignalHandler::consumeApplyInterrupt();
            $restore();
            exit($seen && $consumed && !$after && !$second ? 0 : 93); // 93 = wrong read/consume shape
        });

        $this->assertSame(0, $outcome['code'], 'boundaries read without consuming; the CLI consume is the single read-and-clear');
    }

    /**
     * Fork + BOUNDED reap (mirrors the ApplySignalInterruptTest sibling —
     * leg-3 posture inside the harness itself): WNOHANG poll on the
     * family's one deadline venue, escalation SIGKILL past the budget,
     * never an unbounded waitpid.
     *
     * @return array{code:?int, signal:?int, elapsed:float}
     */
    private function forkChild(\Closure $child): array
    {
        $before = microtime(true);
        $pid    = pcntl_fork();
        if ($pid === -1) {
            $this->fail('pcntl_fork failed — the contract cannot be observed');
        }
        if ($pid === 0) {
            $child();
            exit(99); // sentinel: the child fell through the contract
        }

        $status = -1;
        $gone   = BoundedShutdown::waitBounded(
            static function () use ($pid, &$status): bool {
                $seen = pcntl_waitpid($pid, $status, WNOHANG);
                return $seen === $pid || $seen === -1;
            },
            self::REAP_BUDGET_S,
        );
        if (!$gone) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            $this->fail('apply-scope signal child exceeded the reap budget — killed, the contract is violated loudly');
        }

        return [
            'code'    => pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null,
            'signal'  => pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null,
            'elapsed' => microtime(true) - $before,
        ];
    }
}
