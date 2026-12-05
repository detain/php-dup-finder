<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

/**
 * shell-S48 (OUT[apply-replayed-ranges]) — the replayed-ranges door: a run
 * whose clusters came from a cluster-cache replay carries member line
 * ranges from the SAVING run's bytes, and any file edit between the two
 * runs moved the real declarations while the structural hashes stayed
 * identical (the exact shape RelocationWarmReplayTest's step-3 drift
 * mints). Rewriting a member at an anchor this run never derived would
 * land edits at the wrong lines of the current files — so the apply
 * posture refuses, loud and BEFORE any write leg.
 *
 * The defect this kills ({@see Command::REPLAY_PROVENANCE_LINE}'s own
 * words): the warning voice announced the stale ranges and then the run
 * CONTINUED into ReportStage's apply sink — RefactorPatchReporter either
 * preview-wrote an apply.diff whose hunk offsets were computed from the
 * saving run's line numbers, or (with --dry-run=false) entered
 * ApplyExtractor and rewrote members at anchors current bytes never
 * vouched for. Locate-time span checks only catch a dead span when the
 * recorded range no longer HOLDS the declaration; a shifted-but-still-
 * plausible anchor passes locate and lands wrong.
 *
 * This is a run-scope sibling of the {@see ApplyRefusal} family: like the
 * free-variable door (output-S03) it speaks doctrine prose as its voice,
 * but it names no cluster — replay provenance qualifies the WHOLE run, so
 * the mint is the shared '%s: refusing --apply — %s' grammar with the
 * family's closing zero-writes clause, composed BEFORE ApplyExtractor and
 * AtomicFileWriter are ever entered. It rides the same typed-halt surfaces
 * as its siblings (Command's catch union, WatchRunner::runGuarded(), the
 * TUI's Throwable toast): exit 1, the S12 loud-refusal voice, never a
 * boxed crash dump, never a laundered success.
 *
 * The cure it offers is the operator's own lever: --no-incremental rebuilds
 * the clusters and their ranges from the current bytes, after which the
 * apply posture is honest again. Report posture is deliberately NOT this
 * door's subject — the once-S37/once-S198 warning seams keep qualifying
 * read-only replays exactly as before.
 */
final class ReplayedRangesApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        'a run whose clusters were replayed from the cluster cache';

    /**
     * The run-scope door sentence: names the replay provenance (the
     * warning's own range clause verbatim, so the operator meets one
     * coordinated vocabulary), states the zero-writes guarantee, and ends
     * with the remedy.
     */
    public static function forReplay(): self
    {
        return new self(sprintf(
            '%s: refusing --apply — %s',
            self::CORE,
            'member line ranges are from the saving run, not re-derived from current bytes, '
            . 'so anchoring a member rewrite at them could land edits at the wrong lines of '
            . 'the current files. The tree is unchanged; no member files were rewritten and '
            . 'no apply artifact was written. Re-run with --no-incremental to rebuild the '
            . 'clusters and their ranges from the current bytes.',
        ));
    }
}
