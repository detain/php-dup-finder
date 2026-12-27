<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;

/**
 * once-S67 (php-dup-finder-once-137) — the SIGINT write-window refusal,
 * the transactional sibling of {@see ScriptKindApplyRefusal},
 * {@see WindowApplyRefusal}, {@see FragmentApplyRefusal},
 * {@see ClassKindApplyRefusal}, {@see HtmlFragmentApplyRefusal},
 * {@see TextKindApplyRefusal} and {@see OptionalBlockApplyRefusal}.
 *
 * The signal posture the finding names: inside a run armed with the
 * apply-scope disposition ({@see \Phpdup\Cli\SignalHandler::install()}
 * with applyScope: true), a second SIGINT RECORDS a flag instead of
 * exiting from inside the handler. Every write-window boundary of
 * {@see ApplyExtractor::apply()} reads that flag and throws THIS refusal
 * there — the last landing's publish is already whole (once-S32/S108
 * tmp+rename), so the tree is still fully rollback-compossible at the
 * throw point and the existing window catch turns the refusal into the
 * once-S04/f56 rollback plus the composed loud failure. A handler-side
 * exit(130) mid-window was the stranding class: whole files on both
 * sides of the planned rewrite, no rollback, no summary truth.
 *
 * Two message shapes ride this one class, mirroring the window's own
 * geography:
 *
 *  - thrown BEFORE the window opened ({@see forWindowEntry()}) the
 *    refusal is a complete zero-write sentence — the loud
 *    no-files-written spine every pre-window refusal carries;
 *  - thrown INSIDE the window the message is the cause fragment the
 *    rollback composes into its loud failure ('refusing cluster %s —
 *    <cause>; the planned writes were rolled back...'), exactly like the
 *    ReportWriteException sentences the placement legs already ride.
 *
 * Like the optional-block precedent it surfaces on the apply-summary
 * '# Skipped:' spine through the reporter's per-cluster catch (reporter
 * needs ZERO edits) and on the console through the Command flagged arm,
 * which exits 130 — the canonical SIGINT code — from safe (outside the
 * handler) context. A signal-driven exit never launders into success.
 *
 * once-S47 (php-dup-finder-once-114): joined the {@see ApplyRefusal}
 * family root; the pre-window sentence rides the base's shared
 * refusingCluster() skeleton. Message bytes unchanged — including this
 * class's in-window forBoundary() cause fragment, which stays hand-minted
 * (it is a fragment the rollback composes, not a refusal sentence).
 */
final class InterruptedApplyRefusal extends ApplyRefusal
{
    /**
     * The pre-window door: the flag was already raised before apply()
     * would have opened its write window — zero-write posture, complete
     * spine sentence, the no-files-written clause the row must carry.
     */
    public static function forWindowEntry(Cluster $cluster): self
    {
        return new self(self::refusingCluster(
            'ApplyExtractor',
            $cluster->id,
            'interrupted by SIGINT before writing started; no files were written.',
        ));
    }

    /**
     * An in-window boundary: the cause fragment the rollback composes
     * into its loud failure (the ReportWriteException sentence shape).
     *
     * @param string $phase where the boundary stood, rendered for humans
     *                      ('before landing /path', 'before committing
     *                      the window')
     */
    public static function forBoundary(Cluster $cluster, string $phase): self
    {
        return new self(sprintf(
            'interrupted by SIGINT %s',
            $phase,
        ));
    }
}
