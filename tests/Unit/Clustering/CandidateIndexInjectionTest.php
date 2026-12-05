<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Index\NgramInvertedIndex;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * engine-S37 (PERF-out[third-index-build]): the inverted-index injection
 * seam on {@see Clusterer::generateCandidatePairs()}.
 *
 * The diff-cohort chain (shell-S27's single BlockIndex, then the engine's
 * own build inside generateCandidatePairs) lands the LAST leg: the caller
 * hands the engine a pre-built NgramInvertedIndex and the engine build
 * disappears (census 2→1 once the ClusterStage-side wire-up rides this
 * seam). These pins cover the ENGINE half of that contract, which is all
 * this step's locks can reach:
 *
 * - default null = self-build: every library caller is byte-unchanged
 *   (the seam counter moves exactly as before this step existed);
 * - injected = used VERBATIM: the seam counter does not move at all;
 * - same-state injection produces a byte-identical (ORDER-sensitive) pair
 *   stream on every test corpus — the equality harness;
 * - a STALE injection (built over a since-narrowed index) is NOT policed:
 *   the wide posting lists and the build-time df cap ride through. The
 *   leg demonstrates the contract lives with the caller (Parse-don't-
 *   validate posture: the engine trusts what it is handed);
 * - the §5a guard lane's own numbered-bag build is OUTSIDE the seam: an
 *   armed guard still pays its one build even when the base index is
 *   injected (scope discipline — the injection kills the BASE build only);
 * - debug grammar: 'building inverted index' on the self-build leg,
 *   'reusing injected inverted index' on the injected leg (the census
 *   note the wire-up run reads).
 *
 * Census instrument: NgramInvertedIndex::seamCounters()['builds'] — the
 * shell-S27 pure-observability seam. Clusterer needs no counter of its
 * own: build() is the single construction choke every leg shares.
 */
final class CandidateIndexInjectionTest extends TestCase
{
    /**
     * Synthetic block with a hand-crafted ngram bag (the
     * {@see ClustererGeneratorTest} idiom — the inverted index reads only
     * $b->ngramBag, never the AST, so no parser round-trip is needed).
     */
    private function makeBlock(string $id, string $uniqueHash, array $ngrams): Block
    {
        $node = new \PhpParser\Node\Stmt\Return_(
            new \PhpParser\Node\Scalar\String_($id)
        );
        $block = new Block(
            file: 'synthetic.php',
            range: new \Phpdup\Util\LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: null,
            ast: $node,
        );
        $block->id = $id;
        $block->structuralHash = $uniqueHash;
        $block->ngramBag = $ngrams;
        return $block;
    }

    private function makeClusterer(float $maxDocumentFrequency = 1.0, bool $guard = false): Clusterer
    {
        return new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.0,
            treeThreshold: 0.0,
            maxDocumentFrequency: $maxDocumentFrequency,
            unnumberedCandidateGuard: $guard,
        );
    }

    /**
     * Chain corpus: A-B share g_ab, B-C share g_bc, D shares a gram with
     * nobody, E carries an empty bag (indexBlock skips it, candidatesFor
     * answers []) — every odd shape the enumeration must treat alike on
     * both legs.
     *
     * @return array<string,Block>
     */
    private function chainBlocks(): array
    {
        return [
            'A' => $this->makeBlock('A', 'h_a', ['g_ab' => 1]),
            'B' => $this->makeBlock('B', 'h_b', ['g_ab' => 1, 'g_bc' => 1]),
            'C' => $this->makeBlock('C', 'h_c', ['g_bc' => 1]),
            'D' => $this->makeBlock('D', 'h_d', ['g_d' => 1]),
            'E' => $this->makeBlock('E', 'h_e', []),
        ];
    }

    /**
     * Cap-edge corpus: six blocks at maxDocumentFrequency 0.25 give
     * cap = max(2, ceil(6 × 0.25)) = 2. The two-gram postings sit EXACTLY
     * on the cap (they pass), while both three-gram families cross it and
     * must be pruned — the df door itself is under test, so the two legs
     * must agree on which grams opened.
     *
     * @return array<string,Block>
     */
    private function capEdgeBlocks(): array
    {
        return [
            'P' => $this->makeBlock('P', 'k_p', ['g_pq' => 2, 'g_shared' => 1, 'g_hot' => 1]),
            'Q' => $this->makeBlock('Q', 'k_q', ['g_pq' => 1, 'g_shared' => 1]),
            'R' => $this->makeBlock('R', 'k_r', ['g_rs' => 1, 'g_shared' => 1]),
            'S' => $this->makeBlock('S', 'k_s', ['g_rs' => 1]),
            'T' => $this->makeBlock('T', 'k_t', ['g_hot' => 1]),
            'U' => $this->makeBlock('U', 'k_u', ['g_hot' => 1, 'g_pq' => 1]),
        ];
    }

    /** @param array<string,Block> $blocks */
    private function indexFrom(array $blocks): BlockIndex
    {
        $index = new BlockIndex();
        foreach ($blocks as $b) {
            $index->add($b);
        }
        return $index;
    }

    /**
     * Build the way a caller must: ONE NgramInvertedIndex over the SAME
     * BlockIndex state the enumeration will walk.
     */
    private function buildInverted(BlockIndex $index): NgramInvertedIndex
    {
        $inverted = new NgramInvertedIndex();
        $inverted->build($index);
        return $inverted;
    }

    /** @return list<array{0:string,1:string}> */
    private function drain(\Generator $stream): array
    {
        return iterator_to_array($stream, false);
    }

    /** @return array<string,int> */
    private function builds(): array
    {
        return NgramInvertedIndex::seamCounters();
    }

    // ------------------------------------------------------------------
    // Seam counter census (the brief's required instrument pin)
    // ------------------------------------------------------------------

    /**
     * Default null = self-build: the seam counter moves exactly +1 per
     * call (two calls, two builds) — the pre-S37 contract every library
     * caller rides unchanged.
     */
    public function testDefaultNullSelfBuildsOneInvertedIndexPerCall(): void
    {
        $index = $this->indexFrom($this->chainBlocks());
        $clusterer = $this->makeClusterer();

        NgramInvertedIndex::resetSeamCounters();
        $this->drain($clusterer->generateCandidatePairs($index));
        $this->assertSame(1, $this->builds()['builds'],
            'engine-S37: the null leg keeps the pre-step shape — one build per call');

        $this->drain($clusterer->generateCandidatePairs($index));
        $this->assertSame(2, $this->builds()['builds'],
            'a second null call builds again (no accidental caching on the default leg)');
    }

    /**
     * Injected = zero builds: the counter must not move AT ALL across a
     * full enumeration on both test corpora. This is the census proof the
     * diff-cohort chain's 2→1 leg rests on.
     */
    public function testInjectedIndexAddsZeroBuilds(): void
    {
        foreach ([$this->chainBlocks(), $this->capEdgeBlocks()] as $corpus) {
            $index = $this->indexFrom($corpus);
            $inverted = $this->buildInverted($index);
            $clusterer = $this->makeClusterer();

            NgramInvertedIndex::resetSeamCounters();
            $pairs = $this->drain($clusterer->generateCandidatePairs($index, null, null, $inverted));
            $this->assertNotEmpty($pairs, 'fixture guard: the corpus must seed a non-empty stream');
            $this->assertSame(0, $this->builds()['builds'],
                'engine-S37: the injected leg builds no inverted index — the seam is total');
        }
    }

    // ------------------------------------------------------------------
    // Equality harness (byte-identical streams, order-sensitive)
    // ------------------------------------------------------------------

    /**
     * Same-state injection yields the IDENTICAL ordered pair-list the
     * self-build leg produces (assertSame on the drained lists: tuple
     * content, tuple order, and stream order are all pinned).
     */
    public function testInjectedStreamIsByteIdenticalToTheSelfBuiltStream(): void
    {
        foreach ([[$this->chainBlocks(), 1.0], [$this->capEdgeBlocks(), 0.25]] as [$corpus, $maxDf]) {
            $index = $this->indexFrom($corpus);

            $selfBuilt = $this->drain($this->makeClusterer($maxDf)->generateCandidatePairs($index));
            $inverted = $this->buildInverted($index);
            $injected = $this->drain($this->makeClusterer($maxDf)->generateCandidatePairs($index, null, null, $inverted));

            $this->assertNotEmpty($selfBuilt, 'fixture guard: both legs must have a stream to agree on');
            $this->assertSame($selfBuilt, $injected,
                'engine-S37 equality harness: injected and self-built legs must emit the same pairs in the same order');
        }
    }

    // ------------------------------------------------------------------
    // Stale-injection demonstration (the contract lives with the caller)
    // ------------------------------------------------------------------

    /**
     * The engine uses an injected index VERBATIM. A stale index (built
     * while X was a member, then the caller narrowed its own BlockIndex to
     * A alone) leaks the pair [A, X] that the same-state self-build never
     * proposes — no policing, no warning. This is the hazard the
     * generateCandidatePairs docblock contract names for the wire-up lane:
     * the cohort verdict index is built over the PRE-retain corpus, so a
     * follow-up ClusterStage leg must hand the engine an index matching the
     * narrowed membership, not the stale one.
     */
    public function testStaleInjectionIsUsedVerbatimAndWidensTheStream(): void
    {
        $fullBlocks = [
            'A' => $this->makeBlock('A', 'h_a', ['g_ax' => 1]),
            'X' => $this->makeBlock('X', 'h_x', ['g_ax' => 1]),
        ];
        $fullIndex = $this->indexFrom($fullBlocks);
        $staleInverted = $this->buildInverted($fullIndex);

        // The caller's narrowed view: A survives, X is gone from membership.
        $narrowIndex = new BlockIndex();
        $narrowIndex->add($fullBlocks['A']);

        $clusterer = $this->makeClusterer();

        $clean = $this->drain($clusterer->generateCandidatePairs($narrowIndex));
        $this->assertSame([], $clean, 'precondition: the narrowed corpus alone proposes no pair');

        NgramInvertedIndex::resetSeamCounters();
        $widened = $this->drain($clusterer->generateCandidatePairs($narrowIndex, null, null, $staleInverted));
        $this->assertSame([['A', 'X']], $widened,
            'engine-S37: a stale injection rides through unpoliced — postings never forget an id');
        $this->assertSame(0, $this->builds()['builds'],
            'even a stale injection pays no build (verbatim use is total)');
    }

    // ------------------------------------------------------------------
    // Scope discipline: the §5a guard lane is outside the seam
    // ------------------------------------------------------------------

    /**
     * An armed guard still pays its own numbered-bag build even when the
     * base index is injected: the seam kills the BASE build only. The
     * blocks carry no canonical tree, so the guard projection is empty and
     * the stream stays the base stream — the census reads exactly +1
     * (guard) and never the base build.
     */
    public function testInjectionDoesNotTouchTheGuardLaneBuild(): void
    {
        $index = $this->indexFrom($this->chainBlocks());
        $inverted = $this->buildInverted($index);
        $clusterer = $this->makeClusterer(guard: true);

        NgramInvertedIndex::resetSeamCounters();
        $pairs = $this->drain($clusterer->generateCandidatePairs($index, null, null, $inverted));
        $guardBuilds = $this->builds()['builds'];

        $baseline = $this->drain($this->makeClusterer(guard: true)->generateCandidatePairs($index));

        $this->assertSame(1, $guardBuilds,
            'engine-S37 scope: base injection removes the base build; the §5a guard lane keeps its own');
        $this->assertSame($baseline, $pairs,
            'the guard lane stays outcome-equal on an empty projection (stream unchanged)');
    }

    // ------------------------------------------------------------------
    // Debug grammar (the census note the wire-up run reads)
    // ------------------------------------------------------------------

    public function testDebugGrammarNamesTheLegTaken(): void
    {
        $index = $this->indexFrom($this->chainBlocks());
        $inverted = $this->buildInverted($index);
        $clusterer = $this->makeClusterer();

        $nullOut = new BufferedOutput();
        $nullOut->setVerbosity(OutputInterface::VERBOSITY_DEBUG);
        $this->drain($clusterer->generateCandidatePairs($index, $nullOut));
        $nullText = $nullOut->fetch();
        $this->assertStringContainsString('ngram-index: building inverted index', $nullText,
            'default leg keeps its pre-S37 debug line byte-for-byte');
        $this->assertStringNotContainsString('reusing injected', $nullText);

        $injOut = new BufferedOutput();
        $injOut->setVerbosity(OutputInterface::VERBOSITY_DEBUG);
        $this->drain($clusterer->generateCandidatePairs($index, $injOut, null, $inverted));
        $injText = $injOut->fetch();
        $this->assertStringContainsString('ngram-index: reusing injected inverted index', $injText,
            'engine-S37 census note: the debug line proves the build branch was skipped');
        $this->assertStringNotContainsString('ngram-index: building inverted index', $injText);
    }
}
