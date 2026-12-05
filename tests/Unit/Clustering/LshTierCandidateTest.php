<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PhpParser\Node;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\CandidateBudgetException;
use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;
use Phpdup\Util\LineRange;

/**
 * once-S163 (owner ruling 2b, GAP-02) — the opt-in LSH candidate tier.
 *
 * The corpus below is engineered so the n-gram df door is shut on every
 * pair that carries evidence: one shared gram 'G' appears in 7 of 8
 * blocks (df 7 > cap max(2, ceil(8*0.01)) = 2) and every other gram is
 * unique to its block (single-entry postings, no cross-candidates). The
 * base stream is therefore EMPTY while the tier doors are wide: the
 * Bloom overlap (popcount(a&b)/popcount(a|b), MIN_OVERLAP 0.05) admits
 * all C(7,2) = 21 pairs among the G-sharers with margin (0.333 worst
 * case, A|B), and equal-bag pairs collide in LSH bands too. The mass
 * bound is switched off for the harness so the base door is exactly the
 * df arithmetic above — the tier lane itself is independent of the
 * bound by design (pairs absent from the raw base list cannot be
 * bound-killed; the R-4 no-resurrection law is exercised on $guardDedup,
 * not on tier appends).
 *
 * Pins:
 *  (i)   flag OFF (default ctor AND explicit false) never constructs a
 *        tier index: the stream is the empty base stream — byte-equal
 *        posture, acceptance-1's "flag absent = byte-identical default"
 *        at the enumeration seam;
 *  (ii)  flag ON admits the df-blind pair class (blk-a|blk-b enters;
 *        disjoint-bag blk-z stays out — the tier is an overlap door, not
 *        a forced edge);
 *  (iii) the candidate budget counts tier pairs by placement: a trip at
 *        budget 20 throws the regular CandidateBudgetException::exceeded
 *        voice naming the budget, and budget 21 completes the 21-pair
 *        stream exactly (no tier-specific overflow arithmetic);
 *  (iv)  determinism: two fresh ON drives over one index are identical
 *        ordered pair lists (both tier indexes iterate in insertion
 *        order and return insertion-ordered lists).
 */
final class LshTierCandidateTest extends TestCase
{
    /** @var list<string> the 8 fixture block ids, in index order */
    private const IDS = ['blk-a', 'blk-b', 'blk-h1', 'blk-h2', 'blk-h3', 'blk-h4', 'blk-h5', 'blk-z'];

    private function makeBlock(string $id, array $ngramBag): Block
    {
        static $ast = null;
        $ast ??= new Node\Stmt\Return_(new Node\Scalar\String_('same'));

        $block = new Block(
            file: 'synthetic.php',
            range: new LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: null,
            ast: $ast,
        );
        $block->id             = $id;
        $block->structuralHash = 'sh-' . $id;
        $block->ngramBag       = $ngramBag;
        $block->canonical      = $ast;
        return $block;
    }

    /** @return array<string,array<string,int>> bag per fixture id */
    private function bags(): array
    {
        return [
            'blk-a'  => ['G' => 1, 'xa' => 1],
            'blk-b'  => ['G' => 1, 'xb' => 1],
            'blk-h1' => ['G' => 1],
            'blk-h2' => ['G' => 1],
            'blk-h3' => ['G' => 1],
            'blk-h4' => ['G' => 1],
            'blk-h5' => ['G' => 1],
            'blk-z'  => ['zz' => 1],
        ];
    }

    private function buildIndex(): BlockIndex
    {
        $index = new BlockIndex();
        foreach (self::IDS as $id) {
            $index->add($this->makeBlock($id, $this->bags()[$id]));
        }
        return $index;
    }

    private function newClusterer(bool $lshTier): Clusterer
    {
        return new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            // The harness pin is the df door: with the bound off the base
            // lane is exactly the inverted-index enumeration (see class
            // docblock), so stream deltas isolate the tier.
            candidateMassFilter: false,
            lshTier: $lshTier,
        );
    }

    /** @return list<array{0:string,1:string}> */
    private function collect(Clusterer $clusterer, BlockIndex $index, ?int $budget = null): array
    {
        $pairs = [];
        foreach ($clusterer->generateCandidatePairs($index, null, $budget) as $pair) {
            $pairs[] = $pair;
        }
        return $pairs;
    }

    // (i) OFF posture -----------------------------------------------------

    public function testDefaultCtorStreamIsTheEmptyBaseStream(): void
    {
        // Byte-identical posture at the enumeration seam: neither tier
        // index is ever constructed with the knob absent.
        $off = $this->collect($this->newClusterer(false), $this->buildIndex());
        $this->assertSame([], $off, 'df-blind corpus must yield zero candidates while the tier is off');
    }

    public function testExplicitFalseIsByteEqualToDefaultConstruction(): void
    {
        $index = $this->buildIndex();
        $viaDefault = $this->collect(new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            candidateMassFilter: false,
        ), $index);
        $viaExplicit = $this->collect($this->newClusterer(false), $index);
        $this->assertSame($viaDefault, $viaExplicit);
    }

    // (ii) ON admits the df-blind pair class ------------------------------

    public function testArmedTierAdmitsTheDfBlindPairsExactly(): void
    {
        $on = $this->collect($this->newClusterer(true), $this->buildIndex());

        // Canonical (lo,hi) pairs over the seven G-sharers, insertion-
        // ordered: every unordered pair once, blk-z (disjoint bag) absent.
        $members = ['blk-a', 'blk-b', 'blk-h1', 'blk-h2', 'blk-h3', 'blk-h4', 'blk-h5'];
        $expected = [];
        foreach ($members as $lo) {
            foreach ($members as $hi) {
                if (strcmp($lo, $hi) < 0) {
                    $expected[] = [$lo, $hi];
                }
            }
        }

        $this->assertCount(21, $on, 'C(7,2) overlap pairs, each yielded once');
        $this->assertContains(['blk-a', 'blk-b'], $on, 'the A|B pair the df door rejects enters through the tier door');
        foreach ($on as $pair) {
            $this->assertNotContains('blk-z', $pair, 'the tier is an overlap door, not a forced edge');
        }

        // Stream superset law: the ON stream contains the whole OFF
        // stream (empty here by construction — the containment check is
        // what would fail if the tier ever displaced base candidates).
        $onKeys = array_map(static fn (array $p): string => $p[0] . '|' . $p[1], $on);
        $offKeys = array_map(static fn (array $p): string => $p[0] . '|' . $p[1], $this->collect($this->newClusterer(false), $this->buildIndex()));
        foreach ($offKeys as $key) {
            $this->assertContains($key, $onKeys);
        }
        $this->assertSame($onKeys, array_values(array_unique($onKeys)), 'global exactly-once: no pair key repeats');
    }

    // (iii) budget law by placement -----------------------------------------

    public function testBudgetTripsOnTierPairsWithTheRegularVoice(): void
    {
        $this->expectException(CandidateBudgetException::class);
        $this->expectExceptionMessage('20');
        // 21 tier pairs exist; the 21st crosses a 20-pair budget. No
        // exceededForced special case: tier pairs count like natural ones.
        iterator_to_array($this->newClusterer(true)->generateCandidatePairs($this->buildIndex(), null, 20));
    }

    public function testBudgetExactlyAtStreamLengthCompletes(): void
    {
        $on = $this->collect($this->newClusterer(true), $this->buildIndex(), 21);
        $this->assertCount(21, $on);
    }

    public function testUnarmedRunsNeverTripTheTierBudget(): void
    {
        // The same tiny budget over the OFF stream completes: the empty
        // base stream never reaches the count that arms the trip, proving
        // the tier — not the harness — supplies the overflow pairs.
        $off = $this->collect($this->newClusterer(false), $this->buildIndex(), 1);
        $this->assertSame([], $off);
    }

    // (iv) determinism ------------------------------------------------------

    public function testTwoFreshArmedDrivesYieldIdenticalStreams(): void
    {
        $a = $this->collect($this->newClusterer(true), $this->buildIndex());
        $b = $this->collect($this->newClusterer(true), $this->buildIndex());
        $this->assertSame($a, $b, 'both tier indexes iterate the block index in insertion order — re-drives match pair-for-pair');
    }
}
