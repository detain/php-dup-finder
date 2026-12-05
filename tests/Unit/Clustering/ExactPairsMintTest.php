<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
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
        $this->assertSame('1.9', $payload['schema_version']);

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
}
