<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;

/**
 * output-S04 (php-dup-finder-output-004, -007) — the statement-region door
 * floor: a region that cannot answer its enclosing scope THROUGH the wrapped
 * delegating call is refused, named and loud, before a single byte is written.
 *
 * The ruled arm (owner 2026-12-03) IMPLEMENTS statement-region apply: clean
 * if/for/foreach/while/do/try/switch regions hoist into the artifact and
 * rewire their site as a wrapped call statement ({@see
 * ApplyExtractor::buildCallReplacement()}, whose Stmt\Expression seam
 * once-S02 landed so php-parser's 'Trying to replace statement' fault can
 * never arise on the supported path). This class is the floor that stays
 * under that pipeline: a region whose hoisted body contains a `return` hands
 * control (and a value) to code the call statement never reaches — the
 * applied tree keeps running as if the early exit never happened, the exact
 * swallowed-`return $trace;` / 'Applied: 1' counterfactual the finding
 * counted. A region binding a reference (an `$a = &$b` assign-ref, a
 * `list(..., &$x)` item, a `f(&$x)` argument, a `foreach ($xs as &$v)`)
 * rebinds through the artifact's parameter copy — writes that reached caller
 * variables at the original site would die silently at landing.
 *
 * The voice is the family's: the doctrine-led CORE lead of
 * {@see ClassKindApplyRefusal} folded onto the '%s: refusing cluster %s'
 * skeleton the transactional siblings share (once-S47 base, the
 * {@see FreeVariableApplyRefusal} idiom), and every message closes with the
 * tree-unchanged / no-files-written clause, so the apply-summary `Skipped:`
 * spine (RefactorPatchReporter catches the family root) names the verdict
 * and the state of the tree in one line. The refusal-class-first posture
 * (this class as the PRIMARY region answer) was NOT the ruled arm — clean
 * regions apply; only the residue speaks here.
 *
 * Two floors, one verdict: RefactorPatchReporter's UNSAFE gate refuses the
 * same shapes at the CLI surface (the `return` reason and the extended
 * byref legs) BEFORE apply runs; this door backs the extractor itself, so a
 * programmatic ApplyExtractor::apply() caller cannot land a dishonest tree
 * the gate would have skipped. Both walks scope nested declarations: a
 * `return` inside a nested function/closure body returns from THAT scope and
 * rides the hoist unchanged.
 */
final class RegionKindApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        "statement-region members hoist through a wrapped delegating call, but a region whose body returns to the "
        . 'enclosing scope or binds a caller variable by reference cannot be answered through that call, so the '
        . 'affected region clusters are refused while clean regions apply';

    /**
     * The door-floor sentence for one member: names the cluster, the block,
     * its span and file, and the hazard shape that makes the hoist dishonest.
     *
     * @param string $hazard 'return' or 'byref' (the shapes the floor walks)
     */
    public static function forHazard(Cluster $cluster, Block $member, string $hazard): self
    {
        $detail = match ($hazard) {
            'return' => 'a `return` inside the region hands control and a value back to the enclosing function, '
                . 'and the call statement at its site would swallow both — the applied tree would keep running '
                . 'as if the early exit never happened',
            'byref'  => 'a by-ref binding inside the region would rebind through the artifact parameter copy, so '
                . 'reference writes that reached caller variables at the original site would die silently at '
                . 'landing',
            default  => throw new \InvalidArgumentException(sprintf(
                'RegionKindApplyRefusal: unknown region hazard %s',
                $hazard,
            )),
        };

        return new self(self::refusingCluster(
            self::CORE,
            $cluster->id,
            sprintf(
                'the %s block at lines %d-%d in %s (%s) cannot hoist: %s. '
                . 'The tree is unchanged; no files were written.',
                $member->kind,
                $member->range->start,
                $member->range->end,
                $member->file,
                $member->qualifiedName(),
                $detail,
            ),
        ));
    }
}
