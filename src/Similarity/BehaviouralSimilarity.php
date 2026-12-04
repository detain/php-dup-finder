<?php
declare(strict_types=1);

namespace Phpdup\Similarity;

use PhpParser\Node;
use Phpdup\Semantic\DataflowSummarizer;
use Phpdup\Semantic\DbOperationTagger;

/**
 * Type-4 (behavioural) similarity between two AST subtrees.
 *
 * Two blocks may be syntactically very different (e.g. switch vs
 * match, foreach vs array_reduce, recursion vs iteration) yet
 * compute the same observable I/O. BehaviouralSimilarity scores
 * them by overlap of their dataflow summaries:
 *
 *   - var-name intersection (weight 1)
 *   - call-name multiset Jaccard (weight 2 — strongest baseline signal)
 *   - return-shape Jaccard (weight 2)
 *   - matching side-effect flag (weight 1)
 *   - **DB op-tag multiset Jaccard (weight 2 — option 3 of
 *     the retired ORM/DB-semantic-dedup plan)**: when both blocks
 *     touch the database, the tag-shape (`db.read`, `db.write`,
 *     `db.delete`, `db.query`, `db.execute`) collapses across
 *     library/extension swaps so an Eloquent two-read/one-write
 *     function clusters with the equivalent PDO two-read/one-write
 *     function regardless of call-name overlap.
 *
 * The total is normalised to [0, 1] under a BAND-LOCAL EMPTY
 * CONVENTION (engine-015): a bag band whose two inputs are BOTH
 * empty carries no evidence either way and is SKIPPED — dropped
 * from the numerator and from the normalising weight alike. The
 * DB-op band is therefore not a no-op floor: it neither gifts
 * every non-DB pair a free 2/8 = 0.25 (the old both-empty-scores
 * 1.0 convention did) nor needs one; pairs are scored over the
 * bands that hold evidence. Written law: a pair whose EVERY bag
 * band is empty — two no-op blocks such as `function f(): void {}`
 * vs `function g(): void {}` — scores 0.0 "no evidence", never a
 * perfect 1.0 "identical behaviour". The side-effect flag band is
 * a boolean comparison, not a bag: once any bag carries evidence
 * it always contributes its weight.
 *
 * Status: NOT WIRED into the pipeline (engine-S31a catalog ledger,
 * row 3). The Clusterer's live tier-3 fallback is
 * {@see ContainmentSimilarity} only; there is no type-4 flag in
 * src/Cli, and the docs/adr/0003 tier routing that places this
 * scorer behind `--type4` describes a planned tier, not current
 * behaviour. False-positive risk is materially higher than for
 * type-1/2/3, so any future wiring must sit behind an explicit
 * opt-in flag (product call — see the S31a ledger + once-S79).
 */
final class BehaviouralSimilarity
{
    public function __construct(
        private readonly DataflowSummarizer $summarizer = new DataflowSummarizer(),
        private readonly DbOperationTagger $dbTagger = new DbOperationTagger(),
    ) {
    }

    public function similarity(Node $a, Node $b): float
    {
        $sa = $this->summarizer->summarize($a);
        $sb = $this->summarizer->summarize($b);

        $tagsA = $this->dbTagger->tag($a);
        $tagsB = $this->dbTagger->tag($b);

        // Band-local empty convention: both-empty bags are skipped
        // (no weight in either direction); one-sided evidence stays
        // live and scores zero on the band, penalising the pair.
        $evidence = 0.0;
        $weight = 0.0;

        if ($sa['vars'] !== [] || $sb['vars'] !== []) {
            $evidence += 1.0 * $this->jaccardSet($sa['vars'], $sb['vars']);
            $weight += 1.0;
        }
        if ($sa['calls'] !== [] || $sb['calls'] !== []) {
            $evidence += 2.0 * $this->jaccardMultiset($sa['calls'], $sb['calls']);
            $weight += 2.0;
        }
        if ($sa['returns'] !== [] || $sb['returns'] !== []) {
            $evidence += 2.0 * $this->jaccardReturns($sa['returns'], $sb['returns']);
            $weight += 2.0;
        }
        if ($tagsA !== [] || $tagsB !== []) {
            $evidence += 2.0 * $this->jaccardMultiset($tagsA, $tagsB);
            $weight += 2.0;
        }

        // Written law (engine-015): no evidence in any bag band is
        // no behavioural claim at all — 0.0, not the side-effect
        // flags' trivial agreement on two empty blocks.
        if ($weight === 0.0) {
            return 0.0;
        }

        // The side-effect flag band is a boolean comparison, not a
        // bag: it is always defined once the pair carries evidence.
        $evidence += $sa['sideEffects'] === $sb['sideEffects'] ? 1.0 : 0.0;
        $weight += 1.0;

        // Maximum live weight is 1 + 2 + 2 + 2 + 1 = 8; every band
        // skipped so far is simply absent from this normalisation.
        return $evidence / $weight;
    }

    /**
     * @param array<string,bool> $a
     * @param array<string,bool> $b
     */
    private function jaccardSet(array $a, array $b): float
    {
        if ($a === [] && $b === []) {
            throw new \LogicException(
                'Both-empty bag bands are skipped by the caller (band-local empty convention, engine-015); reaching this scoring path is a wiring bug.'
            );
        }
        $i = 0;
        foreach ($a as $k => $_) if (isset($b[$k])) $i++;
        $u = count($a) + count($b) - $i;
        return $u > 0 ? $i / $u : 0.0;
    }

    /**
     * @param array<string,int> $a
     * @param array<string,int> $b
     */
    private function jaccardMultiset(array $a, array $b): float
    {
        if ($a === [] && $b === []) {
            throw new \LogicException(
                'Both-empty bag bands are skipped by the caller (band-local empty convention, engine-015); reaching this scoring path is a wiring bug.'
            );
        }
        $i = 0;
        $u = 0;
        $keys = array_unique(array_merge(array_keys($a), array_keys($b)));
        foreach ($keys as $k) {
            $ca = $a[$k] ?? 0;
            $cb = $b[$k] ?? 0;
            $i += min($ca, $cb);
            $u += max($ca, $cb);
        }
        return $u > 0 ? $i / $u : 0.0;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function jaccardReturns(array $a, array $b): float
    {
        $sa = array_count_values($a);
        $sb = array_count_values($b);
        return $this->jaccardMultiset($sa, $sb);
    }
}
