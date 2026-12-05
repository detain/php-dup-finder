<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\HoleCoverage;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

final class RefactorStageTest extends TestCase
{
    public function testEmptyClustersIsNoOp(): void
    {
        $state = new PipelineState(Config::defaults([__DIR__]));

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        $this->assertSame([], $state->clusters);
        $this->assertSame(0.0, $state->timings['refactor']);
    }

    public function testEnrichesClustersWithSignatureAndPatterns(): void
    {
        $config = new Config(
            paths: [__DIR__ . '/../../../Fixtures/sql'],
            exclude: Config::defaults([])->exclude,
            lazyAst: false,
        );
        $state = new PipelineState($config);

        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        (new ClusterStage(exactOnly: true))->run($state, new NullOutput());
        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        $this->assertNotEmpty($state->clusters);
        $this->assertGreaterThan(0.0, $state->timings['refactor']);

        $cluster = $state->clusters[0];
        $this->assertNotNull($cluster->signature, 'SignatureBuilder should populate signature');
    }

    public function testReportsName(): void
    {
        $this->assertSame(
            Stage::Refactoring,
            (new RefactorStage(useCache: false))->name(),
        );
    }

    // ── output-S57: member-cap narration — the counted tail is announced ──

    public function testCappedClusterNarratesRepresentativesAndTail(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(40, 'TEST')];
        $buffer = new BufferedOutput();

        (new RefactorStage(useCache: false))->run($state, $buffer);

        $this->assertStringContainsString(
            '  refactor: cluster TEST: 40 members, 32 used as representatives (8 counted tail — unobserved members carry gap rows; evidence degraded, --apply refuses)',
            $buffer->fetch(),
            'the plan-mandated disclosure phrase must appear verbatim',
        );
    }

    public function testCapAggregateSurfacesRoutingCounts(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(40, 'TEST')];
        $buffer = new BufferedOutput();

        (new RefactorStage(useCache: false))->run($state, $buffer);

        $this->assertStringContainsString(
            '  refactor cap: 32 members/cluster — 1 cluster(s) routed through representatives (8 counted-tail members)',
            $buffer->fetch(),
        );
    }

    public function testUnroutedRunsEmitNoCapNarrationAtAll(): void
    {
        // Zero-move proof on the real corpus: every fixture cluster is far
        // below the cap, so the stage must print NOTHING — the golden
        // surfaces stay byte-identical by construction.
        $config = new Config(
            paths: [__DIR__ . '/../../../Fixtures/sql'],
            exclude: Config::defaults([])->exclude,
            lazyAst: false,
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        (new ClusterStage(exactOnly: true))->run($state, new NullOutput());

        $buffer = new BufferedOutput();
        (new RefactorStage(useCache: false))->run($state, $buffer);

        $this->assertSame('', $buffer->fetch(), 'a run where the cap never bites stays silent');
    }

    public function testCappedClusterSurvivesAllStagePasses(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(40, 'TEST')];

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        $cluster = $state->clusters[0];
        $this->assertNotNull($cluster->signature, 'routed clusters still get a signature');
        $this->assertNotEmpty($cluster->holes);
        foreach ($cluster->holes as $hole) {
            $this->assertCount(40, $hole->observedValues, 'one row per member survives the whole stage');
            $this->assertTrue($hole->isDegraded());
        }
        $this->assertTrue(
            HoleCoverage::isDegraded($cluster),
            'the --apply refusal chain sees routed evidence as degraded',
        );
    }

    public function testForkAndSerialNarrateCappedClustersIdentically(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork pool unavailable on this host');
        }

        $serial = $this->runTenCappedClusters(workers: 1);
        $forked = $this->runTenCappedClusters(workers: 2);

        $this->assertStringContainsString(
            '  refactor cap: 32 members/cluster — 10 cluster(s) routed through representatives (10 counted-tail members)',
            $forked,
        );
        $this->assertSame(10, substr_count($forked, 'members, 32 used as representatives'), 'one per-cluster note each');
        $this->assertSame($serial, $forked, 'fork output is byte-identical to serial narration');
    }

    private function runTenCappedClusters(int $workers): string
    {
        $state = new PipelineState($this->handConfig($workers));
        for ($c = 0; $c < 10; $c++) {
            $state->clusters[] = $this->clusterOf(33, sprintf('C%d', $c), $c);
        }
        $buffer = new BufferedOutput();
        (new RefactorStage(useCache: false))->run($state, $buffer);
        return $buffer->fetch();
    }

    private function handConfig(int $workers = 0): Config
    {
        return new Config(
            paths: [__DIR__],
            exclude: [],
            lazyAst: false,
            workers: $workers,
        );
    }

    /**
     * Hand-built cluster of $n equal-shape members whose int literals
     * differ, so anti-unification forms one hole and routing is visible in
     * the observed-value rows. $salt keeps clusters mutually distinct.
     */
    private function clusterOf(int $n, string $id, int $salt = 0): Cluster
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];
        for ($i = 0; $i < $n; $i++) {
            $code = sprintf(
                '<?php function g%d_%02d($x) { notify($x, %d); }',
                $salt,
                $i,
                $i,
            );
            $stmts = $parser->parseCode($code);
            $extracted = $extractor->extract(sprintf('g%d_%02d.php', $salt, $i), $stmts);
            $this->assertNotEmpty($extracted);
            $blocks[] = $extracted[0];
        }
        return new Cluster($id, $blocks, 1.0, false);
    }

    /**
     * N byte-IDENTICAL members — the exact-duplicate storm shape that
     * anti-unifies to zero real holes, so the only hole a routed run can
     * carry is the {@see AntiUnifier::CAP_SENTINEL} evidence marker.
     */
    private function identicalClusterOf(int $n, string $id): Cluster
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];
        for ($i = 0; $i < $n; $i++) {
            $stmts = $parser->parseCode('<?php function twin() { notify(1); }');
            $extracted = $extractor->extract(sprintf('t%02d.php', $i), $stmts);
            $this->assertNotEmpty($extracted);
            $blocks[] = $extracted[0];
        }
        return new Cluster($id, $blocks, 1.0, false);
    }

    // ── output-S57 fix-r1 (r1 F1): the cap sentinel must stay signature-inert ──

    public function testZeroHoleRoutedClusterKeepsTrivialSignature(): void
    {
        // A >cap cluster of byte-identical members has ZERO template gaps:
        // its truthful signature is the uncapped twin's `function twin(): mixed`
        // — no phantom $expr (pre-cure: suggestName's 'subtree'→'expr' rule),
        // no degraded $__cap param line either. The sentinel itself must
        // survive in holes so coverage/refusal keep telling the truth.
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->identicalClusterOf(33, 'TWINS')];

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        $cluster = $state->clusters[0];
        $this->assertSame(
            'function twin(): mixed',
            $cluster->signature,
            'a routed zero-hole cluster keeps the same signature as its uncapped identical twin',
        );
        $this->assertStringNotContainsString('$', (string) $cluster->signature, 'no parameter may surface');

        $this->assertCount(1, $cluster->holes, 'holes stay exactly the one degraded sentinel');
        $sentinel = $cluster->holes[0];
        $this->assertSame(AntiUnifier::CAP_SENTINEL, $sentinel->placeholder);
        $this->assertCount(33, $sentinel->observedValues, 'one MISSING row per member survives');
        $this->assertTrue($sentinel->isDegraded());
        $this->assertSame('', $sentinel->suggestedName, 'the sentinel is synthesizer-inert');

        $this->assertTrue(
            HoleCoverage::isDegraded($cluster),
            'the --apply refusal chain (RefactorPatchReporter) still sees routed evidence as degraded',
        );
    }

    // ── shell-S49 (PERF-OP-X02): the member-AST release seam ──────────────

    public function testReleaseSeamDetachesNonFinalMembersOnTheRealCorpus(): void
    {
        foreach ([false, true] as $lazy) {
            $config = new Config(
                paths: [__DIR__ . '/../../../Fixtures/sql'],
                exclude: Config::defaults([])->exclude,
                lazyAst: $lazy,
            );
            $state = new PipelineState($config);
            (new ScanningStage())->run($state, new NullOutput());
            (new PreprocessStage(useCache: false))->run($state, new NullOutput());
            (new ClusterStage(exactOnly: true))->run($state, new NullOutput());
            (new RefactorStage(useCache: false))->run($state, new NullOutput());

            $this->assertNotEmpty($state->clusters);
            $multi = false;
            $detached = 0;
            foreach ($state->clusters as $cluster) {
                $final = HoleCoverage::canonicalTemplate($cluster);
                $this->assertNotNull($final);
                $this->assertNotNull(
                    $final->ast,
                    sprintf('lazy=%d: the final (template) member keeps its AST', $lazy),
                );
                foreach ($cluster->members as $m) {
                    if ($m === $final) {
                        continue;
                    }
                    $multi = true;
                    $this->assertNull(
                        $m->ast,
                        sprintf('lazy=%d: a non-final clustered member carries no AST after refactor (release seam)', $lazy),
                    );
                    $detached++;
                }
            }
            $this->assertTrue($multi, 'the fixture corpus yields at least one multi-member cluster to release');
            $this->assertGreaterThan(
                0,
                count(RefactorStage::releaseLedger()),
                'the release window of this run records the detached members',
            );
            foreach (RefactorStage::releaseLedger() as $block) {
                $this->assertNull($block->ast, 'every ledger entry is a detached block');
            }
        }
    }

    public function testForkArmReleasesParentMembersAfterTheEnrichmentMerge(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork pool unavailable on this host');
        }

        $state = new PipelineState($this->handConfig(2));
        for ($c = 0; $c < 10; $c++) {
            $state->clusters[] = $this->clusterOf(5, sprintf('C%d', $c), $c);
        }
        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        $detached = 0;
        foreach ($state->clusters as $cluster) {
            $final = HoleCoverage::canonicalTemplate($cluster);
            foreach ($cluster->members as $m) {
                if ($m === $final) {
                    $this->assertNotNull($m->ast, 'the fork arm keeps the final member attached too');
                    continue;
                }
                $this->assertNull($m->ast, 'the fork parent releases non-final members after the merge');
                $detached++;
            }
        }
        $this->assertSame(40, $detached, '10 clusters x (5 members - 1 final)');
        $this->assertSame(40, count(RefactorStage::releaseLedger()));
    }

    public function testReleaseSeamNeverDetachesSyntheticFolds(): void
    {
        // The fold exemption is the loader's never-reloadable family
        // (script / window / fragment / text): releasing one would strand
        // it — the same law ClusterStage::unloadAsts upholds at unload time.
        $state = new PipelineState($this->handConfig());
        $cluster = $this->clusterOf(3, 'FOLD');
        $members = $cluster->members;
        $members[2]->kind = 'script'; // a fold carries its extracted tree as its ONLY copy
        $state->clusters = [$cluster];

        $reflector = new \ReflectionMethod(RefactorStage::class, 'releaseMemberAsts');
        $reflector->setAccessible(true);
        // fresh window: iter() opens it; invoke through a stage instance
        (new \ReflectionProperty(RefactorStage::class, 'releasedAsts'))
            ->setValue(null, []);
        $reflector->invoke(new RefactorStage(useCache: false), $cluster);

        $final = HoleCoverage::canonicalTemplate($cluster);
        $this->assertNotNull($members[0]->ast, 'the final member keeps its AST');
        $this->assertNull($members[1]->ast, 'the ordinary non-final member detaches');
        $this->assertNotNull($members[2]->ast, 'the synthetic fold member keeps its AST — never release what can never reload');
        $this->assertNotNull($final);
        $this->assertCount(1, RefactorStage::releaseLedger(), 'only the detachable non-final member is recorded');
    }
}
