<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;

/**
 * O-07 (php-dup-finder-output-007) — the typed-slot placement refusal, the
 * eleventh door of the {@see ApplyRefusal} family (once-S47 counted eight;
 * output-S03's free-variable door made nine, shell-S48's replayed-ranges
 * door ten, this step's placement gate makes eleven).
 *
 * The finding: a hole path that ENDS inside a typed property of the
 * generalized AST — the legacy `ConstFetch::$name` shape this step's
 * AntiUnifier lift retires at the mint, and the sibling shapes the lift
 * deliberately does not move (`ClassConstFetch::$name`, `Param::$type`,
 * `Arg::$name`) — names a slot that can never host the placeholder
 * Variable: the assignment itself threw a raw PHP TypeError and the apply
 * summary dumped it unclassified beside the named refusals. This door
 * speaks instead, BEFORE any file is planned: the extractor's voice, the
 * cluster and hole named, the offending path shown, the cure stated
 * (--no-incremental rebuilds the cluster from current bytes — fresh mints
 * carry whole-node holes from the lift onward), the zero-writes clause.
 *
 * Surface unchanged by design: like every transactional door this rides
 * the reporter's per-cluster `Skipped:` spine through its existing
 * catch(Throwable) — the reporter needs ZERO edits — and stays catchable
 * as \RuntimeException and as the family root.
 */
final class TypedSlotApplyRefusal extends ApplyRefusal
{
    /**
     * The placement door: the placeholder Variable for THIS hole cannot be
     * assigned at the path's terminal typed property. Thrown from
     * {@see ApplyExtractor::replaceHolesWithParams()} when PHP's own typed
     * property enforcement rejects the write.
     *
     * @param string $pathKey the hole path rendered as `prop/idx/...`
     */
    public static function forHole(Cluster $cluster, Hole $hole, string $pathKey): self
    {
        return new self(self::refusingCluster(
            'ApplyExtractor',
            $cluster->id,
            sprintf(
                'hole %s addresses %s, a typed property of the generalized AST that cannot host the placeholder '
                . 'Variable; the path is a pre-lift or hand-built hole — re-scan with --no-incremental to rebuild '
                . 'the cluster with whole-node holes; no files were written.',
                $hole->placeholder,
                $pathKey,
            ),
        ));
    }
}
