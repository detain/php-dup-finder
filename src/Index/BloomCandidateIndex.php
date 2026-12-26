<?php
declare(strict_types=1);

namespace Phpdup\Index;

use Phpdup\Extraction\Block;

/**
 * Bloom-filter-based candidate-pair index.
 *
 * NOT a general-purpose replacement for {@see NgramInvertedIndex}.
 *
 * Each block carries a fixed-width Bloom filter over its n-gram bag,
 * and candidate pairs are produced by exhaustive O(n²) filter-overlap
 * comparison (see {@see candidatesFor()}).  Memory is O(n × m) where
 * m is the filter width (default 2048 bits = 256 bytes per block).
 *
 * The quadratic pairwise scan makes this suitable only for small
 * corpora (n < ~1000 blocks).  For production use on large corpora
 * this would require LSH/banding to achieve sub-quadratic lookup.
 *
 * This class is wired as an opt-in second candidate door by the
 * --lsh-tier flag (once-S163 / owner ruling 2b; was **not wired** —
 * the engine-S31a ledger had dispositioned it KEEP as already honestly
 * documented, catalog row 9; engine-S31b verified the claims fresh).
 * When the flag is absent this class is never instantiated and the
 * candidate stream is byte-identical to the pre-wiring behaviour.
 *
 * BloomFilter contract compliance (folded from the engine-S30
 * one-truth note here at the caller, per its advisory NIT): filters
 * are write-then-read-only. Every add() happens inside build()
 * (filterFor() constructs and fills before storing), so by the time
 * candidatesFor() runs, all stored filters have passed their last
 * add() and are treated as immutable — read only through
 * {@see BloomFilter::overlap()}. No mutation after the scan starts,
 * and no filter reference escapes the class.
 *
 * The filter overlap threshold is calibrated to mirror the rare-gram
 * pre-filter: pairs with overlap below {@see MIN_OVERLAP} are unlikely
 * to share enough rare ngrams to score above the Jaccard threshold,
 * so they're rejected here without further work.
 */
final class BloomCandidateIndex
{
    /** Minimum bit-overlap to keep a candidate pair. */
    public const MIN_OVERLAP = 0.05;

    /** @var array<string, BloomFilter> block id → filter */
    private array $filters = [];

    public function __construct(
        private readonly int $bits   = 2048,
        private readonly int $hashes = 3,
    ) {
    }

    public function build(BlockIndex $index): void
    {
        $this->filters = [];
        foreach ($index->all() as $b) {
            $this->filters[$b->id] = $this->filterFor($b);
        }
    }

    private function filterFor(Block $b): BloomFilter
    {
        $f = new BloomFilter($this->bits, $this->hashes);
        if ($b->ngramBag !== null) {
            foreach (array_keys($b->ngramBag) as $gram) {
                $f->add((string)$gram);
            }
        }
        return $f;
    }

    /**
     * @return list<string> candidate block ids whose filter overlaps
     *                      with $block's filter above the threshold.
     */
    public function candidatesFor(Block $block): array
    {
        if (!isset($this->filters[$block->id])) {
            return [];
        }
        $own = $this->filters[$block->id];
        $out = [];
        foreach ($this->filters as $id => $other) {
            if ($id === $block->id) {
                continue;
            }
            if (BloomFilter::overlap($own, $other) >= self::MIN_OVERLAP) {
                $out[] = (string)$id;
            }
        }
        return $out;
    }
}
