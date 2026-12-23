<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\CandidateBudgetException;
use Phpdup\Clustering\Cluster;
use Phpdup\Clustering\Clusterer;
use Phpdup\Clustering\MatchTier;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\JsonSchemaSpec;
use Phpdup\Reporting\Report;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;
use Phpdup\Util\LineRange;

/**
 * output-S30 (PDD-PD-DETECT-09 CLOSED): the C(n,2) pairs ladder mint.
 *
 * Exact-hash buckets are no longer pair-less — the clusterer mints the
 * complete all-pairs adjacency for every ExactHash/1.0 cluster at tier
 * 'exact-hash', score 1.0, endpoints in canonical strcmp-ascending id
 * order. Near-dup tiers keep exactly their scored edges (no synthetic
 * rows, no new row keys), and the JSON summary states the same story
 * pre-aggregated as `type_1_pairs_minted`.
 */
final class ExactPairsMintTest extends TestCase
{
    /** @param list<Block> $blocks */
    private function clusterer(array $blocks, bool $exactOnly): Clusterer
    {
        return new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.0,
            treeThreshold: 0.0,
            maxDocumentFrequency: 1.0,
            exactOnly: $exactOnly,
            optionalBlocksEnabled: false,
        );
    }

    /** @param list<Block> $blocks */
    private function index(array $blocks): BlockIndex
    {
        $index = new BlockIndex();
        foreach ($blocks as $b) {
            $index->add($b);
        }
        return $index;
    }

    /** @return array{blockA:string,blockB:string,matchTier:string,matchScore:float} */
    private function row(string $a, string $b, string $tier = 'exact-hash', float $score = 1.0): array
    {
        return ['blockA' => $a, 'blockB' => $b, 'matchTier' => $tier, 'matchScore' => $score];
    }

    /**
     * Complete C(n,2) ladder for n ids, strcmp-ascending endpoints,
     * i<j in row-major order — the mint's canonical output.
     *
     * @param list<string> $ids unordered input ids
     * @return list<array{blockA:string,blockB:string,matchTier:string,matchScore:float}>
     */
    private function ladder(array $ids): array
    {
        sort($ids, SORT_STRING);
        $rows = [];
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $rows[] = $this->row($ids[$i], $ids[$j]);
            }
        }
        return $rows;
    }

    private function block(string $id, string $hash, array $ngrams, ?\PhpParser\Node $canonical = null): Block
    {
        $block = new Block(
            file: 'synthetic.php',
            range: new LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: null,
            ast: new \PhpParser\Node\Stmt\Return_(new \PhpParser\Node\Scalar\String_($id)),
        );
        $block->id             = $id;
        $block->structuralHash = $hash;
        $block->ngramBag       = $ngrams;
        if ($canonical !== null) {
            $block->canonical = $canonical;
        }
        return $block;
    }

    /** @return \PhpParser\Node\Stmt\Function_ */
    private function parseFunction(string $code): \PhpParser\Node\Stmt\Function_
    {
        return (new \Phpdup\Parsing\AstParser())->parseCode($code)[0];
    }

    /** @return list<Block> five members of ONE ExactHash bucket, unordered ids */
    private function exactBucket(): array
    {
        $grams = ['g1' => 1, 'g2' => 1];
        return [
            $this->block('E5', 'h1', $grams),
            $this->block('E2', 'h1', $grams),
            $this->block('E4', 'h1', $grams),
            $this->block('E1', 'h1', $grams),
            $this->block('E3', 'h1', $grams),
        ];
    }

    /**
     * ACCEPTANCE pin (mint completeness): a 5-member exact cluster emits
     * its full C(5,2) = 10 pair rows even on the --exact-only lane, where
     * no scoring pass ever runs.
     */
    public function testExactOnlyLaneMintsCompleteLadder(): void
    {
        $clusters = $this->clusterer($this->exactBucket(), exactOnly: true)->cluster($this->index($this->exactBucket()));

        $this->assertCount(1, $clusters);
        $this->assertTrue($clusters[0]->exact);
        $this->assertSame(
            $this->ladder(['E5', 'E2', 'E4', 'E1', 'E3']),
            $clusters[0]->pairs,
            'The mint is the complete canonical C(n,2) ladder: 10 rows, strcmp endpoints, no self-pairs'
        );
        foreach ($clusters[0]->pairs as $p) {
            $this->assertSame(MatchTier::ExactHash->value, $p['matchTier']);
            $this->assertSame(1.0, $p['matchScore']);
            $this->assertSame(['blockA', 'blockB', 'matchTier', 'matchScore'], array_keys($p),
                '1.9 added NO per-row key — matchTier already discriminates');
        }
    }

    /**
     * The full lane must carry the mint too — proven through the path the
     * scoring pass can NEVER reconstruct: with a document-frequency cap
     * that prunes the bucket's grams from candidate generation, the exact
     * bucket receives no scored edges and flows through the suppression
     * loop as an uncovered phase-1 cluster. Its three rows can only come
     * from the mint. (Without this leg the full-lane assertion would be
     * re-stated by the score lane's exact-hash stamps and go vacuous.)
     */
    public function testFullLaneCarriesMintThroughUncoveredBucket(): void
    {
        $grams = ['g1' => 1, 'g2' => 1];
        $blocks = [
            $this->block('E1', 'h1', $grams),
            $this->block('E2', 'h1', $grams),
            $this->block('E3', 'h1', $grams),
        ];
        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.0,
            treeThreshold: 0.0,
            maxDocumentFrequency: 0.1,
            exactOnly: false,
            optionalBlocksEnabled: false,
        );
        $clusters = $clusterer->cluster($this->index($blocks));

        $rows = [];
        foreach ($clusters as $c) {
            foreach ($c->pairs as $p) {
                $rows[] = $p;
            }
        }
        $this->assertSame(
            $this->ladder(['E1', 'E2', 'E3']),
            $rows,
            'The uncovered exact bucket emits its minted ladder — no scoring pass ran for it'
        );
    }

    /**
     * ACCEPTANCE pin (no-drift): a near-dup pair over DIFFERENT structural
     * hashes keeps exactly its scored edge — the mint must not inject
     * synthetic rows into the scored tiers.
     */
    public function testNearDupClusterKeepsExactlyItsScoredEdges(): void
    {
        $grams = ['g1' => 1, 'g2' => 1];
        $blocks = [
            $this->block('N1', 'hashA', $grams, $this->parseFunction('<?php function n1() { $x = 1; return $x; }')),
            $this->block('N2', 'hashB', $grams, $this->parseFunction('<?php function n2() { $x = 1; return $x; }')),
        ];

        $clusters = $this->clusterer($blocks, exactOnly: false)->cluster($this->index($blocks));

        $this->assertCount(1, $clusters);
        $this->assertFalse($clusters[0]->exact);
        $scored = $clusters[0]->pairs;
        $this->assertCount(1, $scored);
        $this->assertSame(['N1', 'N2'], [$scored[0]['blockA'], $scored[0]['blockB']]);
        $this->assertNotSame(MatchTier::ExactHash->value, $scored[0]['matchTier'],
            'No hash-bucket pair may be minted into a non-exact cluster');
        $this->assertSame(['blockA', 'blockB', 'matchTier', 'matchScore'], array_keys($scored[0]));
    }

    /**
     * The JSON summary carries the mint counter: exact-hash rows across
     * clusters (bucket ladder + score-lane exact stamps alike), present
     * unconditionally — 0 on a payload with no exact pairs.
     */
    public function testSummaryCarriesMintCounter(): void
    {
        $exact = new Cluster('FEXACT0000000001', [
            $this->block('E1', 'h1', ['g1' => 1]), $this->block('E2', 'h1', ['g1' => 1]),
            $this->block('E3', 'h1', ['g1' => 1]),
        ], 1.0, true);
        $exact->pairs = [
            $this->row('E1', 'E2'), $this->row('E1', 'E3'), $this->row('E2', 'E3'),
        ];
        $mixed = new Cluster('FMIXED0000000001', [
            $this->block('M1', 'h2', ['g1' => 1]), $this->block('M2', 'h2', ['g1' => 1]),
            $this->block('M3', 'h3', ['g1' => 1]),
        ], 0.9, false);
        $mixed->pairs = [
            // a score-lane intra-component exact stamp + one jaccard edge
            $this->row('M1', 'M2'),
            $this->row('M1', 'M3', MatchTier::Jaccard->value, 0.9),
        ];

        $payload = (new JsonReporter())->build(
            new Report(9, 6, 0, [$exact, $mixed], Config::defaults([])),
        );
        $this->assertSame(4, $payload['summary']['type_1_pairs_minted'],
            'Counter = every exact-hash row on the payload, minted or score-stamped alike');
        $this->assertSame('1.10', $payload['schema_version']);

        $empty = (new JsonReporter())->build(new Report(0, 0, 0, [], Config::defaults([])));
        $this->assertSame(0, $empty['summary']['type_1_pairs_minted']);
        $this->assertSame(array_keys(JsonSchemaSpec::summaryShape()), array_keys($empty['summary']),
            'the trailing unconditional key keeps spec and payload in lockstep');
    }

    /** The emitted pair rows serialize the four legacy keys only. */
    public function testPairRowsSerializeFourKeys(): void
    {
        $exact = new Cluster('FEXACT0000000002', [
            $this->block('P1', 'h1', ['g1' => 1]), $this->block('P2', 'h1', ['g1' => 1]),
        ], 1.0, true);
        $exact->pairs = [$this->row('P1', 'P2')];

        $payload = (new JsonReporter())->build(
            new Report(2, 2, 0, [$exact], Config::defaults([])),
        );
        $this->assertSame(
            [['blockA' => 'P1', 'blockB' => 'P2', 'matchTier' => 'exact-hash', 'matchScore' => 1]],
            $payload['clusters'][0]['pairs'],
            'Num::json renders the mint score 1.0 as int 1 — the shape pairShape() declares, no extra keys'
        );
    }

    // ------------------------------------------------------------------
    // eng-01 (engine-001, once-015): the ladder mint is charged to the
    // candidate budget. A same-hash mega-bucket used to materialize its
    // FULL C(n,2) list before any guard consulted it — the 16.5 GB
    // budget-rerun texture (a 5k-member bucket = 12,497,500 rows, ~10 GB
    // measured; the 20k-member file killed the run at rc=255, breaking
    // the documented exit-code contract). The fix is the near lane's law
    // moved to mint time: the bucket owning pair number budget+1 halts
    // with CandidateBudgetException BEFORE a single row of its ladder is
    // allocated; at or below the cap the mint is pair-for-pair identical.
    // ------------------------------------------------------------------

    /**
     * ACCEPTANCE pin (the headline arm): ~5k-member same-hash bucket,
     * budget 10,000 — halt must be loud AND cheap. The whole point is
     * that the throw happens WITHOUT materializing the ladder, so peak
     * allocation during the call must stay at fixture-plumbing scale,
     * not at the multi-GB of 12.5M rows. Revert the guard and this arm
     * dies at the assert (OOM fatal or full-ladder growth — the
     * step's mutation evidence).
     */
    public function testMegaBucketHaltsAtBudgetPlusOneWithoutMaterializingTheLadder(): void
    {
        $blocks = [];
        for ($i = 0; $i < 5000; $i++) {
            $blocks[] = $this->block(sprintf('M%04d', $i), 'h1', ['g1' => 1, 'g2' => 1]);
        }
        $index = $this->index($blocks);
        $clusterer = $this->clusterer($blocks, exactOnly: true);

        $baseline = memory_get_usage();
        memory_reset_peak_usage();
        $thrown = null;
        try {
            $clusterer->cluster($index, null, 10_000);
        } catch (CandidateBudgetException $e) {
            $thrown = $e;
        }
        $peakGrowth = memory_get_peak_usage() - $baseline;

        $this->assertNotNull($thrown,
            'the 5k-member mega-bucket must halt loudly, not mint C(5000,2)=12,497,500 rows');
        $this->assertStringContainsString('safety budget of 10,000 pairs', $thrown->getMessage(),
            'the halt names the exact budget, the same voice as the near lane');
        $this->assertMatchesRegularExpression(
            '/halted after 5,000 of 5,000 blocks, 100\.0%\)/',
            $thrown->getMessage(),
            'engine-024 honesty carried to the mint lane: the census counts members the '
            . 'phase-1 sweep considered (the halting bucket included) — never a vacuous 0');
        // The unguarded ladder is ~10 GB even by the once-015 measurement,
        // and at least ~1.25 GB at a generous 100 B/row. A pair-row that
        // was never minted allocates nothing: growth must stay inside a
        // fraction of a megabyte. The 64 MB ceiling is deliberately gross —
        // still six orders below the ladder the guard refuses to build.
        $this->assertLessThan(64 * 1024 * 1024, $peakGrowth,
            'the halt is pure arithmetic — no rows of the offending ladder may be allocated');
    }

    /**
     * Shape-preserving law: below the cap the armed mint IS the unguarded
     * mint — bucket for bucket, row for row — and a budget equal to the
     * corpus bill completes silently (the near lane's
     * testBudgetAtExactTotalCompletesOneShortHalts, exact-lane twin).
     */
    public function testMintBelowCapIsPairForPairIdenticalAcrossBudgets(): void
    {
        $blocks = array_merge(
            // bucket A: 4 members, C(4,2) = 6 rows
            array_map(
                fn (string $id) => $this->block($id, 'hA', ['g1' => 1]),
                ['B1', 'B2', 'B3', 'B4'],
            ),
            // bucket B: 3 members, C(3,2) = 3 rows — full bill 9
            array_map(
                fn (string $id) => $this->block($id, 'hB', ['g1' => 1]),
                ['C1', 'C2', 'C3'],
            ),
            // singleton — never a cluster, never billed
            [$this->block('S1', 'hC', ['g1' => 1])],
        );
        $index = $this->index($blocks);
        $clusterer = $this->clusterer($blocks, exactOnly: true);

        $project = static fn (array $cs): array => array_map(static fn ($c): array => $c->pairs, $cs);

        $off     = $clusterer->cluster($index, null, Clusterer::UNLIMITED_CANDIDATE_PAIRS);
        $exact   = $clusterer->cluster($index, null, 9);
        $default = $clusterer->cluster($index);

        $this->assertSame(
            [$this->ladder(['B4', 'B2', 'B1', 'B3']), $this->ladder(['C1', 'C2', 'C3'])],
            $project($exact),
            'the complete two-bucket ladders ride when the budget equals the bill (9)'
        );
        $this->assertSame($project($off), $project($exact),
            'guard-off and exact-armed are pair-for-pair identical — never reordered, truncated, or skipped');
        $this->assertSame($project($default), $project($exact),
            'the production default is a no-op on a corpus this small');

        // One short: bucket B owns pair 10 = budget+1, so the halt lands
        // at its boundary after bucket A sailed under the cap.
        $this->expectException(CandidateBudgetException::class);
        $this->expectExceptionMessage('safety budget of 8 pairs');
        $clusterer->cluster($index, null, 8);
    }

    /**
     * Cross-bucket accumulation: the running bill spans buckets — bucket
     * D fills budget 1 exactly (its pair 1 = the allowed last), bucket E's
     * first member pair is number 2 and the bucket halts. Same closure
     * arithmetic as the near lane's $yieldCount, minted at bucket scale.
     */
    public function testBillAccumulatesAcrossBucketsAndTheCensusNeverReadsZero(): void
    {
        $blocks = array_merge(
            array_map(
                fn (string $id) => $this->block($id, 'hD', ['g1' => 1]),
                ['D1', 'D2'], // C(2,2)? no: C(2,2) rows = 1
            ),
            array_map(
                fn (string $id) => $this->block($id, 'hE', ['g1' => 1]),
                ['E1', 'E2', 'E3', 'E4', 'E5'], // C(5,2) = 10 rows
            ),
        );
        $index = $this->index($blocks);
        $clusterer = $this->clusterer($blocks, exactOnly: true);

        $thrown = null;
        try {
            $clusterer->cluster($index, null, 1);
        } catch (CandidateBudgetException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, '1 allowed + 10 owned by bucket E must halt at pair 2');
        $this->assertStringContainsString('safety budget of 1 pairs', $thrown->getMessage());
        $this->assertStringContainsString('halted after 7 of 7 blocks, 100.0%', $thrown->getMessage(),
            'visited census: D(2) + E(5) members considered when the bill breached');
        $this->assertStringNotContainsString('halted after 0 of', $thrown->getMessage());
    }

    /**
     * once-015 verified the mint runs BEFORE the --exact-only return, so
     * the high-confidence lane could never dodge the allocation — and with
     * eng-01 it can never dodge the guard either. C(20,2)=190 rows: the
     * UNLIMITED sentinel completes it byte-identically (proving the
     * PHP_INT_MAX arithmetic never false-trips), one short of the bill
     * halts at pair 190.
     */
    public function testExactOnlyLaneIsGuardedAndUnlimitedNeverFalseTrips(): void
    {
        $blocks = [];
        for ($i = 0; $i < 20; $i++) {
            $blocks[] = $this->block(sprintf('U%02d', $i), 'h1', ['g1' => 1, 'g2' => 1]);
        }
        $index = $this->index($blocks);
        $clusterer = $this->clusterer($blocks, exactOnly: true);

        $unlimited = $clusterer->cluster($index, null, Clusterer::UNLIMITED_CANDIDATE_PAIRS);
        $this->assertCount(1, $unlimited);
        $this->assertCount(190, $unlimited[0]->pairs,
            'C(20,2)=190 under the sentinel — no false trip near the int boundary');

        $this->expectException(CandidateBudgetException::class);
        $this->expectExceptionMessage('safety budget of 189 pairs');
        $clusterer->cluster($index, null, 189);
    }

    /**
     * eng-01: both lanes now read the budget through ONE admission
     * (resolveCandidateBudget) — the refusal sentence is the same voice,
     * pinned cross-lane.
     */
    public function testNonPositiveBudgetSharesTheGeneratorRefusalVoice(): void
    {
        $index = $this->index([
            $this->block('R1', 'hR', ['g1' => 1]),
            $this->block('R2', 'hR', ['g1' => 1]),
        ]);
        $clusterer = $this->clusterer([], exactOnly: true);

        $mintRefusal = null;
        $genRefusal = null;
        try {
            $clusterer->cluster($index, null, 0);
        } catch (\InvalidArgumentException $e) {
            $mintRefusal = $e->getMessage();
        }
        try {
            iterator_to_array($clusterer->generateCandidatePairs($index, null, 0));
        } catch (\InvalidArgumentException $e) {
            $genRefusal = $e->getMessage();
        }

        $this->assertNotNull($mintRefusal, 'cluster() must refuse a 0 budget exactly like the generator');
        $this->assertNotNull($genRefusal, 'generator refusal must still speak');
        $this->assertSame($genRefusal, $mintRefusal, 'one admission, one sentence');
        $this->assertStringContainsString('Candidate budget must be >= 1; got 0.', $mintRefusal);
        $this->assertStringContainsString('Clusterer::UNLIMITED_CANDIDATE_PAIRS to disable', $mintRefusal);
    }
}
