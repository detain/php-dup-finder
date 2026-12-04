<?php
declare(strict_types=1);

namespace Phpdup\Clustering;

/**
 * Thrown when {@see Clusterer::generateCandidatePairs()} is asked to emit
 * more candidate pairs than its safety budget allows.
 *
 * Rationale (improve_logic.md §3.6, item 0.5): candidate generation unions
 * the inverted-index postings of every rare n-gram of a block, so a single
 * shared rare gram makes a pair. Inside a huge clone family — thousands of
 * loosely chained near-clones, the "167-member return-400 chain" failure
 * texture of §3.5 — that union grows quadratically in the family size and
 * pair output exploded to ~2,400-3,400 pairs/block (≈320M pairs, 80 GB) on
 * the observed monorepo corpora before any scoring ran. The budget bounds
 * that output: enumeration stops loudly at the cap instead of OOM-ing,
 * and the message names the knobs that shrink the pair set.
 *
 * This is a fail-fast guard, not a filter: below the budget (i.e. on every
 * corpus the tool has ever completed) the generator's output is identical
 * to the unguarded code, pair for pair, in order.
 */
final class CandidateBudgetException extends \RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * Build the actionable halt for a budget breach.
     *
     * @param int $budget        pair count the generator was allowed to yield
     * @param int $blocksScanned blocks whose candidates were enumerated before the halt
     * @param int $totalBlocks   blocks in the index
     */
    public static function exceeded(int $budget, int $blocksScanned, int $totalBlocks): self
    {
        $scanPct = $totalBlocks > 0
            ? sprintf('%.1f%%', $blocksScanned / $totalBlocks * 100)
            : 'n/a';

        return new self(sprintf(
            'Candidate generation exceeded its safety budget of %s pairs (halted after %s of %s blocks, %s).'
            . " The corpus contains a clone family so large that rare n-gram postings flood candidate"
            . " generation (pair output grows quadratically within such a family).\n"
            . 'Ways forward: lower --max-df to prune common n-grams from seeding; scan a narrower path'
            . " (or exclude the family's directories via the config \"exclude\" list);"
            . ' raise --candidate-budget N for this run (0 = unlimited, opting out of the guard);'
            . ' or run on a larger box and raise Clusterer::MAX_CANDIDATE_PAIRS.',
            number_format($budget),
            number_format($blocksScanned),
            number_format($totalBlocks),
            $scanPct,
        ));
    }

    /**
     * Build the actionable halt for a breach caused by the --symbols forced
     * injection lane rather than by natural clone-family flooding.
     *
     * engine-024 honesty: the sweep template above speaks in a block census,
     * but the forced lane halts BEFORE the main sweep has enumerated a single
     * block — reusing that shape reported "halted after 0 of N blocks, 0.0%",
     * blaming a corpus flood that never ran. A forced-lane overflow is plain
     * symbol-list arithmetic, so this spelling counts forced pairs instead
     * and carries no block census at all.
     *
     * @param int $budget        pair count the generator was allowed to yield
     * @param int $forcedInjected forced pairs the lane yielded before the halt
     * @param int $forcedTotal   forced pairs carried by the symbol list
     */
    public static function exceededForced(int $budget, int $forcedInjected, int $forcedTotal): self
    {
        return new self(sprintf(
            'Candidate generation exceeded its safety budget of %s pairs on the --symbols forced lane'
            . ' (%s of %s forced pairs injected before the halt).'
            . " The overflow is symbol-list arithmetic, not a clone-family flood: forced pairs bypass"
            . " the n-gram prefilters and join the candidate stream directly, so the sweep's block"
            . " census would be vacuous here — the halt is list arithmetic, not corpus shape.\n"
            . 'Ways forward: shrink the --symbols list (keep only the symbols under investigation);'
            . ' raise --candidate-budget N for this run (0 = unlimited, opting out of the guard).',
            number_format($budget),
            number_format($forcedInjected),
            number_format($forcedTotal),
        ));
    }
}
