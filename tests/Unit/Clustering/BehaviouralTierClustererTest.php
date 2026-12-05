<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Clustering;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Clusterer;
use Phpdup\Clustering\MatchTier;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Index\BlockIndex;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Semantic\ControlFlowGraph;
use Phpdup\Similarity\BehaviouralSimilarity;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Similarity\TreeEditDistance;

/**
 * once-S162 — the serial engine's Tier-4 lane.
 *
 * The switch-vs-if-chain pair below is the honest type-4 witness:
 * structurally divergent (order-5 bag Jaccard 0.386 — far below the
 * 0.8 gate, so no structural lens can claim it, and the containment
 * lane is closed by optionalBlocksEnabled:false exactly like the IR
 * precedent tests) yet behaviourally identical (same var set, same
 * calls, same return shape, same side-effect flag, and a CFG shape
 * difference the 0.85 gate tolerates: measured armed score
 * 0.8928571428571429).
 *
 * The pair values were MEASURED through the shipped scoring classes
 * at this commit; builder sanity is re-pinned at the call site so a
 * normalizer drift that quietly moves the pair into (or out of) the
 * structural lane fails visibly instead of turning the acceptance
 * test vacuous.
 */
final class BehaviouralTierClustererTest extends TestCase
{
    private const CODE_IF = <<<'PHP'
        <?php
        function cluster_probe_if($items) {
            $total = 0;
            $count = 0;
            $label = 'probe';
            $ratio = $total / max($count, 1);
            $name = strtoupper($label);
            $items = [$total, $count, $ratio, $name];
            foreach ($items as $value) {
                if ($value > 0) { $good[] = $value; } else { $bad[] = $value; }
                if ($value > 10) { $hot[] = $value; }
                if ($value > 100) { $warm[] = $value; }
                if ($value > 1000) { $cool[] = $value; }
            }
            $total = array_sum($items);
            return [$good ?? [], $bad ?? [], $total];
        }
        PHP;

    private const CODE_TERN = <<<'PHP'
        <?php
        function cluster_probe_ternary($items) {
            $total = 0;
            $count = 0;
            $label = 'probe';
            $ratio = $total / max($count, 1);
            $name = strtoupper($label);
            $items = [$total, $count, $ratio, $name];
            $acc = [];
            foreach ($items as $k => $value) {
                $acc[] = $value > 0 ? $value : 0 - $value;
            }
            $total = array_sum($items);
            return [$acc, $total, 0];
        }
        PHP;

    /** @return array{0: Block, 1: Block} */
    private function probePair(): array
    {
        $blocks = [];
        foreach ([['P-IF', self::CODE_IF], ['P-TERN', self::CODE_TERN]] as [$id, $code]) {
            $stmts = (new AstParser())->parseCode($code);
            $this->assertNotNull($stmts, "probe {$id} must parse");
            $block = (new BlockExtractor(minSize: 1, maxSize: 100000))->extract("{$id}.php", $stmts)[0];
            (new Normalizer(mode: 'aggressive'))->normalize($block);
            $block->structuralHash = (new SubtreeHasher())->hash($block->canonical);
            $block->id             = $id;
            $block->ngramBag       = (new NgramFingerprint(5))->fingerprint($block->canonical);
            $blocks[]              = $block;
        }

        $jac = (new JaccardSimilarity())->similarity($blocks[0]->ngramBag, $blocks[1]->ngramBag);
        $this->assertNotSame($blocks[0]->structuralHash, $blocks[1]->structuralHash,
            'builder sanity: the pair must not be an exact clone');
        $this->assertLessThan(0.8, $jac,
            "builder sanity: the pair must reach the Tier-4 arm via structural rejection (measured 0.386, got {$jac})");
        return $blocks;
    }

    private function clusterer(bool $behaviouralScoring): Clusterer
    {
        return new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.8,
            treeThreshold: 0.75,
            maxDocumentFrequency: 1.0,          // accept every n-gram as candidate seed (IR precedent)
            optionalBlocksEnabled: false,       // containment lane closed — same scope ruling as the IR tests
            behaviouralScoring: $behaviouralScoring,
        );
    }

    public function testBehaviouralArmMintsTheTierWhenStructuralLanesReject(): void
    {
        [$a, $b] = $this->probePair();
        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $clusters = $this->clusterer(true)->cluster($index);

        $this->assertCount(1, $clusters, 'the armed Tier-4 arm must accept the behaviourally-equal pair');
        $this->assertCount(2, $clusters[0]->members);
        $this->assertSame('behavioural', $clusters[0]->pairs[0]['matchTier'],
            'the emitted edge must carry the enum-spelled Tier-4 value');
        $this->assertSame(MatchTier::Behavioural->value, $clusters[0]->pairs[0]['matchTier']);
        $this->assertGreaterThanOrEqual(Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD, $clusters[0]->pairs[0]['matchScore']);
    }

    public function testSamePairStaysDeadWithoutTheKnob(): void
    {
        // The control that keeps the rescue honest: identical pair,
        // identical scope, arm off — no lens claims it and the run
        // reports nothing. This is the DEFAULT-PATH pin at engine
        // level: behaviour never changes for unarmed candidates.
        [$a, $b] = $this->probePair();
        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $this->assertSame([], $this->clusterer(false)->cluster($index));
    }

    public function testArmedThresholdValidatesLoudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('behaviouralThreshold must be a finite value in [0, 1]');

        new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            behaviouralScoring: true,
            behaviouralThreshold: 1.5,
        );
    }

    public function testThresholdIsUnconsultedWhenDisarmed(): void
    {
        // Arm-scoped validation law: the parameter is dead unless the
        // tier is armed, and legacy constructions must never see a new
        // failure mode. A nonsense threshold stays constructible while
        // disarmed — and (cross-check below) still mints nothing.
        $clusterer = new Clusterer(
            similarity: new JaccardSimilarity(),
            tree: new TreeEditDistance(),
            similarityThreshold: 0.8,
            treeThreshold: 0.75,
            maxDocumentFrequency: 1.0,
            optionalBlocksEnabled: false,
            behaviouralScoring: false,
            behaviouralThreshold: 1.5,
        );

        [$a, $b] = $this->probePair();
        $index = new BlockIndex();
        $index->add($a);
        $index->add($b);

        $this->assertSame([], $clusterer->cluster($index),
            'a disarmed nonsense threshold must be inert — the arm itself is the only consumer');
    }

    public function testDefaultThresholdConstantIsTheSingleAuthority(): void
    {
        $this->assertSame(0.85, Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD,
            'the gate mirrors the IR strict-opt-in 0.85 posture and is the one authority both engines default to');
        $ref = new \ReflectionClass(\Phpdup\Parallel\PairScoreWorker::class);
        $ctorParams = $ref->getConstructor()?->getParameters() ?? [];
        foreach ($ctorParams as $p) {
            if ($p->getName() === 'behaviouralThreshold') {
                $this->assertSame(Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD, $p->getDefaultValue(),
                    'the fork engine must default to the same constant — no second spelling of the gate');
            }
        }
    }

    /**
     * Inert-mount doctrine (once-S162 fix1). The reflection census reads
     * the ONE slot the serial scoring arm gates on: an unarmed Clusterer
     * leaves it null, so neither BehaviouralSimilarity, its injected
     * ControlFlowGraph, nor the promoted summarizer/tagger default-args
     * are ever constructed on a default run — ADR-0003's closing claim
     * ("Default runs never construct either class") holds by
     * construction. Restoring the eager construction reddens THIS arm.
     */
    public function testUnarmedClustererConstructsNoBehaviouralEngine(): void
    {
        $clusterer = $this->clusterer(false);

        $this->assertNull(
            (new \ReflectionProperty(Clusterer::class, 'behavioural'))->getValue($clusterer),
            'the default door shape must leave the Tier-4 slot empty — unarmed runs construct nothing'
        );
    }

    public function testArmedClustererConstructsTheEngineWithTheCfgBand(): void
    {
        $clusterer = $this->clusterer(true);

        $engine = (new \ReflectionProperty(Clusterer::class, 'behavioural'))->getValue($clusterer);
        $this->assertInstanceOf(BehaviouralSimilarity::class, $engine,
            'arming must mount the Tier-4 scorer in the slot the scoring arm reads');
        $this->assertInstanceOf(ControlFlowGraph::class,
            (new \ReflectionProperty(BehaviouralSimilarity::class, 'cfg'))->getValue($engine),
            'the armed ternary arms the full stack — CFG shape band and scorer in one decision');
    }
}
