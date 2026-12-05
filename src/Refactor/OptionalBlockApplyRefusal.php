<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;

/**
 * output-S01 — the optional_block substitution refusal (typed, loud, never
 * silent), the substitution-floor sibling of {@see ClassKindApplyRefusal},
 * {@see ScriptKindApplyRefusal}, {@see WindowApplyRefusal},
 * {@see FragmentApplyRefusal}, {@see HtmlFragmentApplyRefusal} and
 * {@see TextKindApplyRefusal}.
 *
 * The PRIMARY cure for the optional-block arc is the WRAP: an optional_block
 * hole re-emits its slot as `if ($knob) { <the template's own segment> }`
 * (ApplyExtractor::optionalGate()). This door is the honest fallback for the
 * shapes the wrap cannot carry: a hole whose terminal slot is not a
 * statement — a single-property slot holding a bare expression, or a null
 * slot with nothing to carry. Wrapping those would either delete the segment
 * again (the exact output-001 defect) or print an If_ where PHP has no
 * statement list, so the cluster is refused with zero writes instead.
 *
 * The refusal rides the apply-summary `Skipped:` spine: RefactorPatchReporter
 * catches every per-cluster throw and records the verdict, and the message
 * itself carries the tree-unchanged / no-files-written clause so the spine
 * row speaks it. A direct library caller gets the typed throw — it extends
 * \RuntimeException like every other mid-window refusal, so the existing
 * \RuntimeException catch posture of the loud zero-write family is unchanged.
 *
 * once-S47 (php-dup-finder-once-114): joined the {@see ApplyRefusal} family
 * root; the pre-window sentence rides that base's shared refusingCluster()
 * skeleton (the shape this door and InterruptedApplyRefusal already spoke
 * in common). Message bytes unchanged.
 */
final class OptionalBlockApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        'an optional_block hole whose template segment cannot be carried into the artifact as a gated statement';

    /**
     * @param string $pathKey    the hole path, rendered for humans ('stmts/0/expr')
     * @param string $knobName   the artifact parameter the gate would read (bare, no sigil)
     * @param string $slotType   what the slot actually holds (get_debug_type of the pre-replacement node)
     */
    public static function forHole(Cluster $cluster, Hole $hole, string $pathKey, string $knobName, string $slotType): self
    {
        return new self(self::refusingCluster(
            self::CORE,
            $cluster->id,
            sprintf(
                'optional hole %s (knob $%s) addresses %s, which holds %s, not a statement '
                . 'the `if ($%s)` gate could carry; wrapping would delete the segment, and a silently dropped optional '
                . 'segment is the exact defect this refusal exists to stop. The tree is unchanged; no files were written.',
                $hole->placeholder,
                $knobName,
                $pathKey,
                $slotType,
                $knobName,
            ),
        ));
    }
}
