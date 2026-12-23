<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * E-88 (once-202): the reuse-cache banner obeys the CountPhrase singular
 * law. Pre-fix both replay lines hard-pluralised, so a lone replayed
 * cluster announced "Reused 1 clusters". The route to
 * CountPhrase::phrase(count($cached), 'cluster') keeps the 0/2/… arms
 * byte-identical to the old '%d clusters' spelling — only the singular
 * moves — and this belt pins all three shapes plus the cold-run silence.
 *
 * Seeding venue: a cold run mints the real snapshot, then the tests
 * overwrite it through ClusterCache::save() keyed by the stage's own
 * private cacheConfigKey() (reflection is the house venue — see
 * FingerprintModeAcceptanceTest), so each arm replays the exact cluster
 * count it asserts instead of hoping the fixture's natural shape agrees.
 */
final class ClusterStageReuseBannerTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup_e88_' . uniqid();
        @mkdir($this->dir . '/cache', 0o775, true);
        $body = '<?php
function handle($x)
{
    if ($x > 0) {
        return $x + 1;
    }
    if ($x < 0) {
        return $x - 1;
    }
    return $x;
}
';
        file_put_contents($this->dir . '/a.php', $body);
        file_put_contents($this->dir . '/b.php', $body);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->dir);
    }

    /**
     * The finding's headline defect: exactly one replayed cluster must read
     * "1 cluster", and the currentTask mirror must agree.
     */
    public function testSingleClusterReplayRendersTheSingular(): void
    {
        [$coldOut, $coldState] = $this->analyze();
        $this->assertStringNotContainsString('reused', $coldOut,
            'precondition: the cold run must be silent (zero-reuse posture kept)');
        $this->assertGreaterThanOrEqual(2, count($coldState->clusters),
            'non-vacuity: the fixture must mint enough clusters to slice the arms');

        $this->seedSnapshot($coldState, array_slice($coldState->clusters, 0, 1));
        [$warmOut, $warmState] = $this->analyze();

        $this->assertStringContainsString(
            'phpdup reused 1 cluster from cache (corpus unchanged since last run)',
            $warmOut,
        );
        $this->assertStringNotContainsString('1 clusters', $warmOut,
            'the hard-pluralised banner is the defect E-88 retires');
        $this->assertSame('Reused 1 cluster from cache (corpus unchanged)', $warmState->currentTask);
        $this->assertTrue($warmState->clustersReplayed,
            'precondition: the leg really took the replay door');
    }

    public function testPluralReplayKeepsTheTrailingS(): void
    {
        [, $coldState] = $this->analyze();
        $this->seedSnapshot($coldState, array_slice($coldState->clusters, 0, 2));
        [$warmOut, $warmState] = $this->analyze();

        $this->assertStringContainsString(
            'phpdup reused 2 clusters from cache (corpus unchanged since last run)',
            $warmOut,
        );
        $this->assertSame('Reused 2 clusters from cache (corpus unchanged)', $warmState->currentTask);
    }

    /**
     * Zero posture kept: a snapshot saved from a cluster-less run is still
     * a hit (only a content-free envelope misses), so the replay announces
     * "0 clusters" — the plural -s the pre-fix banner already rendered.
     */
    public function testEmptySnapshotReplayAnnouncesZeroClusters(): void
    {
        [, $coldState] = $this->analyze();
        $this->seedSnapshot($coldState, []);
        [$warmOut, $warmState] = $this->analyze();

        $this->assertStringContainsString(
            'phpdup reused 0 clusters from cache (corpus unchanged since last run)',
            $warmOut,
        );
        $this->assertSame('Reused 0 clusters from cache (corpus unchanged)', $warmState->currentTask);
        $this->assertTrue($warmState->clustersReplayed);
    }

    /**
     * @return array{0: string, 1: PipelineState} rendered output + terminal state
     */
    private function analyze(): array
    {
        $state = new PipelineState($this->config());
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        $output = new BufferedOutput();
        (new ClusterStage(exactOnly: false))->run($state, $output);
        return [$output->fetch(), $state];
    }

    /**
     * Overwrite the run's snapshot with an exact-count cluster list, keyed
     * through the stage's own cacheConfigKey() seam so the next analyze()
     * hits it with this corpus.
     *
     * @param list<Cluster> $clusters
     */
    private function seedSnapshot(PipelineState $state, array $clusters): void
    {
        $config = $this->config();
        $key = (new \ReflectionMethod(ClusterStage::class, 'cacheConfigKey'))
            ->invoke(new ClusterStage(exactOnly: false), $config);
        $cache = new ClusterCache($config->cacheDir, $key);
        /** @var list<Block> $blocks */
        $blocks = $state->blocks;
        $cache->save($blocks, $clusters);
    }

    private function config(): Config
    {
        return new Config(
            paths: [$this->dir],
            exclude: [],
            minBlockSize: 1,
            cacheDir: $this->dir . '/cache',
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
