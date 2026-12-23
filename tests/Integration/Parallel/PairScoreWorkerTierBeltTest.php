<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\MatchTier;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Index\BlockIndex;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Parallel\PairScoreWorker;
use Phpdup\Util\LineRange;

/**
 * shell-S46 (PERF-out[tier-ted-stranded]) — the fork-zone tier vocabulary
 * is now ONE vocabulary with \Phpdup\Clustering\MatchTier, enforced four
 * ways:
 *
 *   (1) REFLECTIVE SEAM: every TIER_* constant PairScoreWorker declares
 *       MUST round-trip MatchTier::from() with an identical value. A
 *       future constant added without an enum case (or with a drifting
 *       spelling) fails this arm — the same trap that let the old fork
 *       side keep a stranded twin after the enum case was deleted.
 *   (2) SET EQUALITY, both directions: the worker's TIER_* values are
 *       exactly the enum's case values. Catches a phantom re-add as well
 *       as an enum case the worker forgot to mirror.
 *   (3) STRANDED-GONE + SOURCE GREP: no TIER_ constant outside the
 *       vocabulary survives in the worker file, and the retired legacy
 *       spelling appears nowhere in it (neither as a constant nor as a
 *       quoted tier string) — the plan's acceptance grep, pinned.
 *   (4) LIVE EMISSIONS: each reachable non-network tier lane (exact-hash,
 *       jaccard, jaccard-unverified, containment, ir, behavioural) is
 *       driven through score() in-process and its edge tier is
 *       round-tripped through MatchTier::from(). The ml lane is
 *       network-bound (the client is constructed lazily inside the child,
 *       no in-process double), so it is covered by arms (1)/(2) plus the
 *       seam arms (5)/(6) below.
 *   (5) SEAM ACCEPTS: self::edge() is the ONLY emitter — every vocabulary
 *       member passes through it unchanged.
 *   (6) SEAM REFUSES LOUD: a tier outside the vocabulary raises ValueError
 *       AT THE EMIT SITE. In the fork child WorkerPool's exit-status
 *       contract turns that child death into a hard master-side error;
 *       in the in-process zone it propagates straight through score().
 *       Either way the bad tier can never reach the parent's edge map
 *       silently.
 */
final class PairScoreWorkerTierBeltTest extends TestCase
{
    // ------------------------------------------------------------------
    // Builders (fakeBlock mirrors TedSizeGateTest's synthetic shape:
    // canonical deliberately left UNINITIALIZED — the gated lanes below
    // must never reach TED, so any regression that does fails loudly.)
    // ------------------------------------------------------------------

    /** @param array<string,int> $bag */
    private function fakeBlock(string $id, int $size, array $bag): Block
    {
        $block = new Block(
            file: 'synthetic.php',
            range: new LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: null,
            ast: new Return_(new String_($id)),
        );
        $block->id             = $id;
        $block->structuralHash = 'hash_' . $id;
        $block->ngramBag       = $bag;
        $block->size           = $size;
        return $block;
    }

    /** @param list<Block> $blocks */
    private function indexOf(array $blocks): BlockIndex
    {
        $index = new BlockIndex();
        foreach ($blocks as $b) {
            $index->add($b);
        }
        return $index;
    }

    /** @param list<Block> $blocks */
    private function worker(
        array $blocks,
        bool $optionalBlocks = false,
        bool $irScoring = false,
        int $maxTedSize = 100000,
        bool $behaviouralScoring = false,
    ): PairScoreWorker {
        return new PairScoreWorker(
            index: $this->indexOf($blocks),
            similarityThreshold: 0.8,
            treeThreshold: 0.75,
            optionalBlocksEnabled: $optionalBlocks,
            containmentThreshold: 0.85,
            optionalBlocksMinOverlap: 0.6,
            irScoring: $irScoring,
            irThreshold: 0.85,
            maxTedSize: $maxTedSize,
            behaviouralScoring: $behaviouralScoring,
        );
    }

    /**
     * Real near-identical pair through the production preprocessing chain
     * (same builder shape TedSizeGateTest measures): one inserted guard
     * keeps bag Jaccard above the 0.8 gate while the structural hashes
     * differ, so the pair lands the Jaccard+TED lane and TED actually
     * judges it — the honest way to emit a live 'jaccard' edge here.
     *
     * @return array{0: Block, 1: Block}
     */
    private function realPair(int $units = 12): array
    {
        $mk = static function (string $tag, bool $extra) use ($units): string {
            $code = "<?php\nfunction probe_{$tag}(\$p) {\n";
            for ($i = 0; $i < $units; $i++) {
                $code .= "    \$m{$tag}_{$i} = strlen(\$p) + {$i}; if (\$m{$tag}_{$i} > {$i}) { \$out[] = 'v{$tag}_{$i}'; }\n";
            }
            if ($extra) {
                $code .= "    if (\$p) { \$extraGuard = 1; }\n";
            }
            $code .= "    return \$out ?? [];\n}\n";
            return $code;
        };
        $parser      = new AstParser();
        $extractor   = new BlockExtractor(minSize: 1, maxSize: 100000);
        $normalizer  = new Normalizer('aggressive');
        $hasher      = new SubtreeHasher();
        $fingerprint = new NgramFingerprint(5);
        $blocks      = [];
        foreach (['A', 'B'] as $tag) {
            $stmts = $parser->parseCode($mk($tag, $tag === 'B'));
            $this->assertNotNull($stmts);
            $b = $extractor->extract("probe_{$tag}.php", $stmts)[0];
            $normalizer->normalize($b);
            $b->structuralHash = $hasher->hash($b->canonical);
            $b->id             = 'R-' . $tag;
            $b->ngramBag       = $fingerprint->fingerprint($b->canonical);
            $blocks[]          = $b;
        }
        $this->assertNotSame($blocks[0]->structuralHash, $blocks[1]->structuralHash,
            'probe builder sanity: the pair must NOT be an exact clone');
        return $blocks;
    }

    // ------------------------------------------------------------------
    // (1) Reflective seam: every declared worker tier round-trips the enum
    // ------------------------------------------------------------------

    public function testEveryWorkerTierConstantRoundTripsMatchTier(): void
    {
        $tierConstants = [];
        foreach ((new \ReflectionClass(PairScoreWorker::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'TIER_')) {
                $tierConstants[$name] = $value;
            }
        }
        $this->assertNotEmpty($tierConstants, 'belt sanity: the worker declares TIER_* constants');

        foreach ($tierConstants as $name => $value) {
            $this->assertIsString($value, "{$name} must carry a string tier value");
            $case = MatchTier::from($value);
            $this->assertSame($value, $case->value,
                "{$name} = '{$value}' resolves to a MatchTier case whose value differs — impossible for a "
                . 'backed enum unless the vocabularies drifted apart');
        }
    }

    // ------------------------------------------------------------------
    // (2) Set equality both directions: one vocabulary, no twins, no gaps
    // ------------------------------------------------------------------

    public function testWorkerTierValuesAreExactlyTheMatchTierCaseValues(): void
    {
        $workerValues = [];
        foreach ((new \ReflectionClass(PairScoreWorker::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'TIER_')) {
                $workerValues[] = $value;
            }
        }
        sort($workerValues);

        $enumValues = array_map(static fn(MatchTier $t): string => $t->value, MatchTier::cases());
        sort($enumValues);

        // Future enum cases that the fork zone has not mirrored land in
        // $enumValues-minus-$workerValues; phantom worker constants land
        // in the other diff. Either direction fails right here.
        $this->assertSame($enumValues, $workerValues,
            'PairScoreWorker::TIER_* and MatchTier must be the SAME vocabulary (shell-S46 single-source law)');
    }

    // ------------------------------------------------------------------
    // (3) Stranded twin gone + plan acceptance grep pinned
    // ------------------------------------------------------------------

    public function testStrandedForkSideTwinIsGoneAndSourceCarriesNoRetiredSpelling(): void
    {
        $this->assertFalse((new \ReflectionClass(PairScoreWorker::class))->hasConstant('TIER_TED'),
            'the stranded fork-side twin must stay deleted — the enum case it mirrored was removed by engine-S15');

        $workerSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Parallel/PairScoreWorker.php');
        $this->assertStringNotContainsString('TIER_TED', $workerSrc,
            'acceptance grep: the retired constant name must not reappear anywhere in the worker source');
        $this->assertStringNotContainsString("'ted'", $workerSrc,
            'acceptance grep: no quoted retired tier spelling in the worker source');
        $this->assertStringNotContainsString('"ted"', $workerSrc,
            'acceptance grep: no quoted retired tier spelling in the worker source (double-quote form)');
    }

    // ------------------------------------------------------------------
    // (4) Live emissions: each reachable lane round-trips its tier
    // ------------------------------------------------------------------

    public function testExactHashLaneEmitsVocabularyTier(): void
    {
        $a = $this->fakeBlock('E-A', 5, ['g' => 1]);
        $b = $this->fakeBlock('E-B', 5, ['g' => 1]);
        $b->structuralHash = $a->structuralHash; // identical hash → trivial edge lane

        $edges = $this->worker([$a, $b])->score([['E-A', 'E-B']]);
        $this->assertCount(1, $edges);
        $this->assertSame(MatchTier::ExactHash->value, $edges[0][3]);
        $this->assertSame(1.0, $edges[0][2]);
    }

    public function testJaccardUnverifiedLaneEmitsVocabularyTier(): void
    {
        $bag = ['s' => 3, 't' => 2];
        $a = $this->fakeBlock('U-A', 200, $bag);
        $b = $this->fakeBlock('U-B', 240, $bag); // identical bags → jac 1.0; over-cap gate skips TED

        $edges = $this->worker([$a, $b], maxTedSize: 50)->score([['U-A', 'U-B']]);
        $this->assertCount(1, $edges);
        $this->assertSame(MatchTier::JaccardUnverified->value, $edges[0][3]);
    }

    public function testJaccardLaneEmitsVocabularyTier(): void
    {
        [$a, $b] = $this->realPair();

        $edges = $this->worker([$a, $b])->score([['R-A', 'R-B']]);
        $this->assertCount(1, $edges, 'the real probe pair must land the Jaccard+TED lane');
        $this->assertSame(MatchTier::Jaccard->value, $edges[0][3]);
        $this->assertGreaterThan(0.75, $edges[0][2]);
    }

    public function testContainmentLaneEmitsVocabularyTier(): void
    {
        $keys = [];
        for ($i = 0; $i < 10; $i++) {
            $keys["c{$i}"] = 1;
        }
        $bagA = $keys;                                    // sum 10
        $bagB = array_slice($keys, 0, 7, preserve_keys: true); // near-subset, sum 7: jac 0.7 < gate, cont 1.0, ratio 0.7

        $a = $this->fakeBlock('C-A', 40, $bagA);
        $b = $this->fakeBlock('C-B', 40, $bagB);

        $edges = $this->worker([$a, $b], optionalBlocks: true)->score([['C-A', 'C-B']]);
        $this->assertCount(1, $edges);
        $this->assertSame(MatchTier::Containment->value, $edges[0][3]);
        $this->assertSame(1.0, $edges[0][2]);
    }

    public function testIrLaneEmitsVocabularyTier(): void
    {
        $a = $this->fakeBlock('I-A', 30, ['x1' => 1, 'x2' => 1]);
        $b = $this->fakeBlock('I-B', 30, ['y1' => 1, 'y2' => 1]); // disjoint bags → jac 0
        $irBag = ['op:a' => 1, 'op:b' => 2];
        $a->irBag = $irBag;
        $b->irBag = $irBag; // identical IR lifts → irSim 1.0 above the 0.85 gate

        $edges = $this->worker([$a, $b], irScoring: true)->score([['I-A', 'I-B']]);
        $this->assertCount(1, $edges);
        $this->assertSame(MatchTier::Ir->value, $edges[0][3]);
    }

    public function testBehaviouralLaneEmitsVocabularyTier(): void
    {
        // once-S162 arm (4) leg: the fork engine's Tier-4 lane mints the
        // enum-spelled tier. The pair is the full-chain type-4 witness
        // (shared spine, if/else vs ternary tail): bag Jaccard 0.641
        // rejects it on every structural lens (TED never runs below the
        // 0.8 gate; containment/IR unarmed) while the behavioural score
        // — measured through the shipped classes — lands at 0.952,
        // far above the internal 0.85 gate. Same pair the serial engine
        // test claims: identical score here is the serial↔fork parity pin.
        [$a, $b] = $this->behaviouralPair();

        $armed = $this->worker([$a, $b], behaviouralScoring: true)->score([['FB-A', 'FB-B']]);
        $this->assertCount(1, $armed, 'the armed fork arm must accept the behaviorally-equal pair');
        $this->assertSame(MatchTier::Behavioural->value, $armed[0][3]);
        $this->assertSame(PairScoreWorker::TIER_BEHAVIOURAL, $armed[0][3]);
        $this->assertEqualsWithDelta(0.9523809523809524, $armed[0][2], 1e-9,
            'engine parity: the fork lane must reproduce the serial score');

        // Arm-inertness: the SAME pair scores nothing without the knob —
        // default-path candidates never reach the Tier-4 scorer.
        [$c, $d] = $this->behaviouralPair();
        $this->assertCount(0, $this->worker([$c, $d])->score([['FB-A', 'FB-B']]),
            'unarmed fork runs must not mint behavioral edges');
    }

    /**
     * The type-4 witness through the production preprocessing chain:
     * parse → extract → aggressive-normalize (canonical initialized —
     * the Tier-4 arm consumes it exactly as the APTED lane consumes it).
     *
     * @return array{0: Block, 1: Block}
     */
    private function behaviouralPair(): array
    {
        $spine = "    \$x1 = \$a + 1;\n    \$x2 = \$b + 2;\n    \$x3 = \$x1 * \$x2;\n"
            . "    \$x4 = abs((int) \$x3);\n    \$x5 = \$x4 % 7;\n    \$x6 = \$x5 - 1;\n";
        $if = "<?php\nfunction maxif(\$a, \$b) {\n" . $spine
            . "    if (\$a > \$b) { \$m = \$x6 + \$a; } else { \$m = \$x6 + \$b; }\n    return \$m;\n}\n";
        $tern = "<?php\nfunction maxter(\$a, \$b) {\n" . $spine
            . "    \$m = \$x6 + (\$a < \$b ? \$b : \$a);\n    return \$m;\n}\n";

        $blocks = [];
        foreach ([['FB-A', $if], ['FB-B', $tern]] as [$id, $code]) {
            $stmts = (new AstParser())->parseCode($code);
            $this->assertNotNull($stmts);
            $block = (new BlockExtractor(minSize: 1, maxSize: 100000))->extract("{$id}.php", $stmts)[0];
            (new Normalizer('aggressive'))->normalize($block);
            $block->structuralHash = (new SubtreeHasher())->hash($block->canonical);
            $block->id             = $id;
            $block->ngramBag       = (new NgramFingerprint(5))->fingerprint($block->canonical);
            $blocks[]              = $block;
        }

        $jac = (new \Phpdup\Similarity\JaccardSimilarity())->similarity($blocks[0]->ngramBag, $blocks[1]->ngramBag);
        $this->assertNotSame($blocks[0]->structuralHash, $blocks[1]->structuralHash,
            'builder sanity: the pair must not be an exact clone');
        $this->assertLessThan(0.8, $jac,
            "builder sanity: the pair must reach the Tier-4 arm via structural rejection (measured 0.641, got {$jac})");
        return $blocks;
    }

    // ------------------------------------------------------------------
    // (5)+(6) The emit seam is the single choke point — accepts the
    // vocabulary, refuses everything outside it loudly
    // ------------------------------------------------------------------

    public function testEmitSeamAcceptsEveryVocabularyMember(): void
    {
        $seam = new \ReflectionMethod(PairScoreWorker::class, 'edge');
        foreach (MatchTier::cases() as $case) {
            $row = $seam->invoke(null, 'X', 'Y', 0.5, $case->value);
            $this->assertSame(['X', 'Y', 0.5, $case->value], $row,
                "seam must pass {$case->name} through byte-identical");
        }
    }

    public function testEmitSeamRefusesTierOutsideVocabularyLoudly(): void
    {
        // The reachable loud path: a minted-elsewhere tier (drifted
        // constant, future stage) raises ValueError at the seam itself.
        // Fork zone: WorkerPool turns the child's nonzero exit into a
        // hard master-side failure (never a silently dropped edge);
        // in-process zone: the exception propagates through score().
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('MatchTier');

        (new \ReflectionMethod(PairScoreWorker::class, 'edge'))
            ->invoke(null, 'X', 'Y', 0.5, 'bogus-tier');
    }
}
