<?php
declare(strict_types=1);

namespace Phpdup\Similarity;

use PhpParser\Node;
use Phpdup\Semantic\ControlFlowGraph;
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
 *   - **CFG shape L1 closeness (weight 1 — only when a
 *     {@see ControlFlowGraph} is injected)**: compares the blocks'
 *     control-flow counter vectors (branches / loops / returns /
 *     throws / catches) as 1 − Σ|Δ| ÷ Σ(a+b), so a foreach-versus-
 *     while rewrite of the same shape scores 1.0 on the band while
 *     structurally dissimilar control intensity pulls the pair
 *     apart. Same band-local empty law as the bags: vectors with
 *     no control flow on BOTH sides carry no evidence and are
 *     skipped; one-sided structure scores zero on the band and
 *     penalises the pair.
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
 * Status: WIRED as the Tier-4 opt-in (once-S162, owner ruling
 * 2026-12-03 arm b). The pipeline only reaches this scorer when the
 * run is armed with `--scorer=behavioural`; the {@see ControlFlowGraph}
 * band rides that arming alone, so default runs never construct it
 * and the default tier stack stays exactly as docs/adr/0003 describes
 * it. The class itself stays dual-use: the S31a catalog tests pin
 * the unarmed four-band formula byte-identically.
 */
final class BehaviouralSimilarity
{
    public function __construct(
        private readonly DataflowSummarizer $summarizer = new DataflowSummarizer(),
        private readonly DbOperationTagger $dbTagger = new DbOperationTagger(),
        private readonly ?ControlFlowGraph $cfg = null,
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

        // CFG-shape band (once-S162): rides the injected graph alone.
        // Unarmed instances skip the band entirely, so every pinned
        // four-band value in the S31a catalog tests holds byte-for-
        // byte. Band-local empty law: control flow on neither side
        // is no evidence; one-sided structure scores 0.0 on the band.
        if ($this->cfg !== null) {
            $shapeA = $this->cfg->summarize($a);
            $shapeB = $this->cfg->summarize($b);
            $spread = array_sum($shapeA) + array_sum($shapeB);
            if ($spread > 0) {
                $delta = 0;
                foreach ($shapeA as $key => $count) {
                    $delta += abs($count - $shapeB[$key]);
                }
                $evidence += 1.0 - $delta / $spread;
                $weight += 1.0;
            }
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

        // Maximum live weight is 1 + 2 + 2 + 2 + 1 = 8, or 9 with the
        // CFG band armed; every band skipped so far is simply absent
        // from this normalisation.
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
        foreach ($a as $k => $_) {
            if (isset($b[$k])) {
                $i++;
            }
        }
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
