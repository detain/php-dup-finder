<?php
declare(strict_types=1);

namespace Phpdup\Cli;

use Phpdup\Pipeline\PipelineState;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * Scoped SIGINT (Ctrl+C) contract for cooperative runs (once-S75,
 * php-dup-finder-once-090).
 *
 * install() arms a per-scope disposition and hands back a restorer that
 * closes EXACTLY what it opened: the SIGINT disposition and the
 * pcntl_async_signals mode return to their as-found values when the
 * caller's scope ends. Press counts are per-scope — a fresh install never
 * inherits a stale "one press already spent" from a previous run, and no
 * scope silently leaves async dispatch switched on for the suite.
 *
 * Inside a scope:
 *   - first SIGINT  → the sink fires: a PipelineState gets ->cancellation
 *     (a sugar-async CancellationSource) cancelled, a closure sink is
 *     invoked. Stages that poll the flag unwind and the caller renders
 *     whatever partial work survives.
 *   - second SIGINT → the process dies NOW: every direct child is
 *     SIGKILLed (no orphaned pool workers or watch children), then
 *     exit(130) — the canonical SIGINT code the CLI has carried since
 *     S24. A signal-driven exit never launders into success-exit-0.
 *
 * Where /proc is absent (portable hosts), the reaper cannot enumerate the
 * child table. once-179 (E-17): a caller that passed a childPids provider
 * now has its pool children SIGKILLed best-effort from that list BEFORE
 * the fallback dies, so the second press still reaps the children this
 * process is contractually responsible for. With no provider (or no
 * posix_kill at all) the old shape stands: restore SIG_DFL and re-raise,
 * so the death still reports 130 and the children are inherited by init —
 * a bounded, documented fallback.
 *
 * once-S13 (php-dup-finder-once-152): call sites that own a boot window
 * with forks before the event loop opens pass armTermination: true, and
 * SIGTERM is then armed with the SAME press-counting closure as SIGINT —
 * first press cooperative, second press reap-and-exit. A kill -TERM in
 * that window therefore unwinds and tears the pool down instead of
 * raw-dying the parent and orphaning the children behind it.
 *
 * once-S67 (php-dup-finder-once-137): a scope armed with applyScope: true
 * (the --apply run) changes ONLY the second-press grammar: the second
 * SIGINT RECORDS the apply-interrupt flag ({@see applyInterruptFlagged()})
 * and the process LIVES — exiting from inside the handler mid write-window
 * was the stranding class, because the f56 rollback never runs from a
 * handler-side exit(). The window's boundary checks consume the flag and
 * unwind through the rollback; the CLI then exits 130 from safe context
 * ({@see consumeApplyInterrupt()}). The THIRD press keeps the old hard
 * posture (reap-and-exit now) — the escape hatch for a wedged write stays
 * one press away, mirroring the grace→force two-bound ladder. Presses 1
 * and 3+ and every non-apply scope are byte-identical to the once-S75
 * contract above.
 */
final class SignalHandler
{
    /**
     * SIGINT/SIGTERM as raw POSIX numbers (ServeCommand's reaping
     * doctrine, php-dup-finder-once-152 carry-over): arming must not
     * depend on ext-pcntl constants being loaded.
     */
    private const SIGNAL_INT = 2;
    private const SIGNAL_TERM = 15;

    /** Bounded window for draining the second-press SIGKILL sweep into exit statuses. */
    private const ZOMBIE_DRAIN_SECONDS = 0.2;

    /**
     * once-S67: the apply-interrupt record. Written ONLY by a dispatch
     * running inside an applyScope: true scope (the second press), read at
     * every write-window boundary, consumed once by the CLI to render the
     * loud interrupt line and exit 130 from safe context. Cleared when an
     * apply scope opens — the same fresh-scope law the press counts carry.
     */
    private static bool $applyInterrupted = false;

    /**
     * E-17 (php-dup-finder-once-179) test seam: overrides the is_dir('/proc')
     * verdict inside the second-press reaper so the no-/proc fallback is
     * exercisable on Linux hosts (the census itself is unmockable). A
     * null probe — the shipped posture everywhere but this file's tests —
     * leaves the real /proc check in force.
     */
    private static ?\Closure $procCensusProbe = null;

    /**
     * Install (null clears) the no-/proc fallback seam probe. Suite-only:
     * every call site restores null in its own finally, obeying the S93
     * leave-it-as-found fence the signal tests already stand under.
     */
    public static function setProcCensusProbe(?\Closure $probe): void
    {
        self::$procCensusProbe = $probe;
    }

    /**
     * Arm the scoped SIGINT contract for one call site.
     *
     * @param PipelineState|\Closure(int):void $onCancel       first-press sink
     * @param bool                             $armTermination once-S13: arm SIGTERM
     *                                                         with the same closure
     *                                                         (boot windows that
     *                                                         fork before the loop)
     * @param bool                             $applyScope     once-S67: the second
     *                                                         press records the
     *                                                         apply-interrupt flag
     *                                                         instead of exiting
     *                                                         inside the handler
     *                                                         (the --apply run — the
     *                                                         press-3+ hard posture
     *                                                         is unchanged)
     * @param \Closure(): list<int>|null       $childPids      once-179 (E-17): a
     *                                                         provider of this
     *                                                         process's pool-child
     *                                                         pids, consulted ONLY
     *                                                         by the second press
     *                                                         when /proc cannot be
     *                                                         enumerated — the
     *                                                         portable-host fallback
     *                                                         SIGKILLs these before
     *                                                         re-raising
     *
     * @return \Closure idempotent restorer — closes the scope, returns
     *                  the signal environment to as-found
     */
    public static function install(
        PipelineState|\Closure $onCancel,
        bool $armTermination = false,
        bool $applyScope = false,
        ?\Closure $childPids = null,
    ): \Closure {
        if (!function_exists('pcntl_signal')) {
            return static function (): void {
            };
        }

        if ($applyScope) {
            // once-S67: a fresh apply scope never inherits a stale flag —
            // the per-scope law the press counts obey, applied to the record.
            self::$applyInterrupted = false;
        }

        $signals = $armTermination
            ? [self::SIGNAL_INT, self::SIGNAL_TERM]
            : [self::SIGNAL_INT];

        $prevHandlers = [];
        foreach ($signals as $signal) {
            $prevHandlers[$signal] = function_exists('pcntl_signal_get_handler')
                ? pcntl_signal_get_handler($signal)
                : SIG_DFL;
        }
        // pcntl_async_signals() with an argument returns the PREVIOUS mode
        // (measured on 8.3): this is the as-found capture, not a guess.
        $prevAsync = pcntl_async_signals(true);

        $presses  = 0;
        $dispatch = static function (int $signo) use (&$presses, $onCancel, $applyScope, $childPids): void {
            $presses++;
            if ($presses === 2 && $applyScope) {
                // once-S67 (once-137): the apply posture — RECORD, never
                // exit from in here. An exit() at this point mid write
                // window strands the f56-era landings with no rollback;
                // the window's boundary checks own the unwind from here.
                self::$applyInterrupted = true;
                return;
            }
            if ($presses >= 2) {
                self::reapDirectChildren($childPids);
                exit(130);
            }
            if ($onCancel instanceof PipelineState) {
                $onCancel->cancellation->cancel();
                return;
            }
            $onCancel($signo);
        };
        foreach ($signals as $signal) {
            pcntl_signal($signal, $dispatch);
        }

        $restored = false;
        return static function () use (&$restored, $prevHandlers, $prevAsync): void {
            if ($restored) {
                return;
            }
            $restored = true;
            foreach ($prevHandlers as $signal => $prevHandler) {
                pcntl_signal($signal, self::normalizeDisposition($prevHandler));
            }
            pcntl_async_signals($prevAsync);
        };
    }

    /**
     * once-S67: read the apply-interrupt record without consuming it —
     * every write-window boundary polls this, and the flag must STICK
     * across the whole unwind (later boundaries and later clusters keep
     * refusing with zero new writes) until the CLI owns it.
     */
    public static function applyInterruptFlagged(): bool
    {
        return self::$applyInterrupted;
    }

    /**
     * once-S67: read-and-clear. The single consumer is the CLI's flagged
     * arm, which renders the loud interrupt line and exits 130 from safe
     * context — after the window that saw the flag has rolled back.
     */
    public static function consumeApplyInterrupt(): bool
    {
        $flagged             = self::$applyInterrupted;
        self::$applyInterrupted = false;

        return $flagged;
    }

    /**
     * Snapshot the current SIGINT disposition + async mode and hand back
     * an idempotent restorer for that snapshot. Callers that stack a scope
     * over a THIRD-PARTY arm — the TUI's sugar-core Program installs its
     * own SIGINT handler inside run() — use this to guarantee the process
     * returns to its entry environment no matter how the layers unwind.
     */
    public static function captureEnvironment(): \Closure
    {
        if (!function_exists('pcntl_signal')) {
            return static function (): void {
            };
        }

        $handler = function_exists('pcntl_signal_get_handler')
            ? pcntl_signal_get_handler(SIGINT)
            : SIG_DFL;
        $async = pcntl_async_signals();

        $restored = false;
        return static function () use (&$restored, $handler, $async): void {
            if ($restored) {
                return;
            }
            $restored = true;
            pcntl_signal(SIGINT, self::normalizeDisposition($handler));
            pcntl_async_signals($async);
        };
    }

    /**
     * SIGKILL every direct child, then briefly drain the zombies so a
     * process census taken at our exit sees an empty child table
     * (once-S74 no-orphan-children precedent).
     *
     * once-S166 (UP-05/UP-01 census leg, owner ruling b) → PARTIALLY
     * LANDED by once-S106 (owner ruling 5, tree-wide BoundedShutdown
     * adoption): the bounded drain below now rides the vendor venue's
     * shared poll (Util/Proc/BoundedShutdown::waitBounded — monotonic
     * clock, the family's one grace+deadline implementation, joining the
     * WorkerPool and ServeCommand ladders on the same venue). The /proc
     * SIGKILL census above STAYS in-tree: a killAllDirectChildren arm is
     * genuinely missing upstream (once-S166's recorded gap, ADR-0005
     * UP-05), so the re-fork is deliberately incomplete here — when that
     * arm lands in sugar-core, the census migrates on its own step
     * (ride-not-invent; see ADR-0005 and once-S106's row).
     *
     * @param \Closure(): list<int>|null $childPids once-179 (E-17): the
     *                                               install-site provider,
     *                                               consulted only on the
     *                                               no-/proc fallback leg
     */
    private static function reapDirectChildren(?\Closure $childPids = null): void
    {
        $self = function_exists('posix_getpid') ? posix_getpid() : getmypid();
        if ($self === false || $self <= 0) {
            return;
        }

        // E-17: the probe stands in for the is_dir('/proc') verdict so the
        // fallback leg is exercisable on Linux (suite-only; null = shipped).
        $censusAvailable = self::$procCensusProbe !== null
            ? (bool) (self::$procCensusProbe)()
            : is_dir('/proc');

        if (!$censusAvailable || !function_exists('posix_kill')) {
            // once-179 (E-17): we cannot enumerate the child table — but a
            // caller that knows its own pool children handed us the list,
            // so the portable-host second press still reaps what it owns:
            // best-effort SIGKILL over the provided pids (a failed kill
            // only means that child already died or was never ours; the
            // handler must not fault on a stale roster, and pids that are
            // not children — or are us — are skipped by contract).
            if ($childPids !== null && function_exists('posix_kill')) {
                foreach ($childPids() as $pid) {
                    if (!is_int($pid) || $pid <= 0 || $pid === $self) {
                        continue;
                    }
                    @posix_kill($pid, SIGKILL);
                }
            }
            // Cannot enumerate (or signal) the child table by census: die
            // by signal instead — the shell still reports 130 and init
            // adopts whatever survives. Bounded fallback, documented at
            // the class head.
            pcntl_signal(SIGINT, SIG_DFL);
            if (function_exists('posix_kill')) {
                posix_kill($self, SIGINT);
            }
            exit(130);
        }

        $dirs = glob('/proc/[0-9]*') ?: [];
        foreach ($dirs as $dir) {
            $stat = $dir . '/stat';
            $bytes = is_readable($stat) ? @file_get_contents($stat) : false;
            if (!is_string($bytes)) {
                continue; // vanished mid-scan — the race a reaper lives with
            }
            // stat(2): "pid (comm) STATE PPID …" — comm may hold spaces and
            // parens, so field 3 starts only after the LAST ')'.
            $close = strrpos($bytes, ')');
            if ($close === false) {
                continue;
            }
            $fields = explode(' ', ltrim(substr($bytes, $close + 1)));
            // trimmed tail: $fields[0] = state, $fields[1] = PPID.
            if (($fields[1] ?? '') !== (string) $self) {
                continue;
            }
            $child = (int) basename($dir);
            if ($child <= 0 || $child === $self) {
                continue;
            }
            @posix_kill($child, SIGKILL);
        }

        // Bounded wait so our exiting process leaves no zombies behind its
        // killed children even for a census taken one read() later.
        // once-S106 (owner ruling 5): the window rides the vendored
        // ladder's shared poll — waitpid(..., WNOHANG) answers 0 while a
        // child is still dying and -1 once the table is empty, and
        // waitBounded caps that question on the monotonic clock instead of
        // a hand-rolled deadline.
        if (function_exists('pcntl_waitpid')) {
            $status = 0;
            BoundedShutdown::waitBounded(
                static function () use (&$status): bool {
                    return pcntl_waitpid(-1, $status, WNOHANG) === -1;
                },
                self::ZOMBIE_DRAIN_SECONDS,
            );
        }
    }

    /**
     * Normalize whatever pcntl_signal_get_handler() reported (measured on
     * 8.3: int 0/1 for DFL/IGN, the callable itself — incl. React's
     * [object,'method'] array form — for userland arms) into an argument
     * pcntl_signal() accepts.
     *
     * @param mixed $disposition
     */
    private static function normalizeDisposition(mixed $disposition): int|callable
    {
        if (is_int($disposition)) {
            return $disposition;
        }
        if ($disposition === true) {
            return SIG_IGN; // legacy SIG_IGN shape (<= 8.0 stubs)
        }
        if (is_callable($disposition)) {
            return $disposition;
        }
        return SIG_DFL;
    }
}
