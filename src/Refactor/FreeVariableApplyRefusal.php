<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;

/**
 * output-S03 (php-dup-finder-output-003) — the free-variable door: a hoisted
 * artifact body that reads a variable the emitted signature never binds is
 * refused, named and loud, before a single byte is written.
 *
 * The defect this kills: {@see ApplyExtractor::planRewrites()} builds the
 * artifact's parameter list from the promoted shared formals, the hole
 * projections and the knobs — and the finding counted that a member local
 * still READ by the hoisted body (the repro's `$row`: assigned above the
 * extracted region, refused promotion by the intersection law, never
 * declared inside the region) travelled into the generated function as a
 * read of nothing. `php -l` passes, the call sites rewire cleanly, and the
 * applied tree answers differently than the original — silently, because a
 * missing variable in PHP is a warning-shaped lie, not an error.
 *
 * This is the transactional sibling of {@see OptionalBlockApplyRefusal} and
 * {@see InterruptedApplyRefusal}: it speaks the shared
 * '%s: refusing cluster %s — %s' skeleton from the once-S47
 * {@see ApplyRefusal} family root and closes every refusal with the
 * tree-unchanged / no-files-written clause, so the apply-summary `Skipped:`
 * spine (RefactorPatchReporter catches it by the family's RuntimeException
 * root) names the verdict to operators. The voice is
 * `free-variable: $row` — the unbound reads, sigiled, sorted, deduplicated.
 *
 * What stays OUTSIDE this door (the non-revert census, per the plan):
 * `$this` is tolerated anywhere in the hoisted body (the context leg — a
 * method artifact's `$this` rides the caller today and keeps riding it);
 * static members, class constants and global function names are plain
 * `Node\Name` shapes the walk never resolves; the unsafe `$this`/static
 * legs of RefactorPatchReporter's UNSAFE_REASONS screen are untouched
 * siblings, not this door's subject. Dynamic-name reads (`$$x`) refuse
 * conservatively: the hoisted body cannot re-derive a runtime-computed
 * local's name, so the token `${dynamic}` appears in the voice next to any
 * `$x`-class name the inner expression itself leaves unbound.
 */
final class FreeVariableApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        "a hoisted artifact body that reads a variable the emitted signature never binds";

    /**
     * @param list<string> $freeNames the unbound read tokens, sigiled and
     *                                sorted ('$row', '${dynamic}', …)
     */
    public static function forNames(Cluster $cluster, string $funcName, array $freeNames): self
    {
        return new self(self::refusingCluster(
            self::CORE,
            $cluster->id,
            sprintf(
                'free-variable: %s — the generated function %s() reads these names, but neither the emitted '
                . 'signature nor any declaration inside the hoisted region binds them; at landing time they '
                . 'would read locals that live only in the member function body, so the applied tree would '
                . 'answer differently without any error. The tree is unchanged; no files were written.',
                implode(', ', $freeNames),
                $funcName,
            ),
        ));
    }
}
