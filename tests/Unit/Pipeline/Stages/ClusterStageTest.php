<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Index\BlockIndex;
use Phpdup\Index\NgramInvertedIndex;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

final class ClusterStageTest extends TestCase
{
    public function testEmptyBlocksIsNoOp(): void
    {
        $state = new PipelineState(Config::defaults([__DIR__]));

        (new ClusterStage(exactOnly: false))->run($state, new NullOutput());

        $this->assertSame([], $state->clusters);
        $this->assertNull($state->index);
    }

    public function testProducesClustersFromFixtureBlocks(): void
    {
        $state = new PipelineState(Config::defaults([__DIR__ . '/../../../Fixtures/sql']));
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        (new ClusterStage(exactOnly: true))->run($state, new NullOutput());

        $this->assertNotNull($state->index, 'BlockIndex should be populated');
        $this->assertNotEmpty(
            $state->clusters,
            'sql fixture has identical findById methods that should cluster',
        );
        $this->assertGreaterThanOrEqual(0.0, $state->timings['cluster']);
    }

    public function testReportsName(): void
    {
        $this->assertSame(
            Stage::Clustering,
            (new ClusterStage(exactOnly: false))->name(),
        );
    }

    /**
     * shell-S19 (php-dup-finder-shell-020): the master-side ML pair client
     * is PER-RUN state and rides the run's PipelineState
     * ($state->mlPairClient — carrier for summary.ml_status), never the
     * stage instance. One ClusterStage constructed once and run twice:
     * the run wiring ml_pair_url carries its (never-dialled, so 'idle')
     * client on ITS OWN state; the following run without the wiring sees
     * null on both fields, and the first run's state keeps its own
     * client untouched. The stage must hold no per-run property at all.
     *
     * exactOnly posture: buildClusterer()/formClusters() both run, pair
     * scoring never starts, so the .invalid-shaped URL is never dialled
     * (zero network; the URL passes the shape-only Config door with the
     * loopback opt-in off, once-076).
     */
    public function testMlPairClientRidesTheRunStateNotTheStageInstance(): void
    {
        $fixture = __DIR__ . '/../../../Fixtures/sql';
        $stage   = new ClusterStage(exactOnly: true, useClusterCache: false);

        $state1 = new PipelineState(
            Config::defaults([$fixture])
                ->withOverrides(['ml_pair_url' => 'http://shell-s19-pin.invalid/score']),
        );
        (new ScanningStage())->run($state1, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state1, new NullOutput());
        $stage->run($state1, new NullOutput());

        $this->assertInstanceOf(
            \Phpdup\Ml\MlPairClient::class,
            $state1->mlPairClient,
            'run 1: the wired client must ride its own PipelineState',
        );
        $this->assertSame(
            'idle',
            $state1->mlConnectionStatus,
            'run 1: ml_status derives from the run-carried client (built, never dialled)',
        );

        $state2 = new PipelineState(Config::defaults([$fixture]));
        (new ScanningStage())->run($state2, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state2, new NullOutput());
        $stage->run($state2, new NullOutput());

        $this->assertNull(
            $state2->mlPairClient,
            'run 2 (no ml_pair_url): the stage must not hand run 1\'s client to the new state',
        );
        $this->assertNull(
            $state2->mlConnectionStatus,
            'run 2: no client wired means ml_status stays null, not the previous run\'s verdict',
        );
        $this->assertInstanceOf(
            \Phpdup\Ml\MlPairClient::class,
            $state1->mlPairClient,
            'run 1\'s state keeps its own client (per-state carriage, no aliasing)',
        );

        $this->assertFalse(
            property_exists(ClusterStage::class, 'mlPairClientForRun'),
            'the per-run carrier must no longer exist as stage-instance state (shell-S19)',
        );
    }

    /**
     * ui-grammar: the cohort headline totals via the shared phrase —
     * a single-file cohort reads "1 file total", a two-file cohort keeps
     * "2 files total". All legs run the real expandToCloneCohort path.
     *
     * Post engine-001 (df cap floors at 2) the DEFAULT max_df arms the
     * twin leg too: a gram shared by exactly two blocks is at the cap,
     * not above it, so the cohort no longer collapses at 0.01. The
     * singular leg therefore moves to a corpus that genuinely has no
     * clone twin — the only honest way to get "0 related".
     */
    public function testCohortHeadlineSingularizesAndStaysPlural(): void
    {
        $dir = $this->createTwinCloneFixture();
        $solo = $this->createSoleFileFixture();
        try {
            $armed = $this->cohortRender($dir, maxDocumentFrequency: 1.0);
            $this->assertStringContainsString(
                'clone cohort: 1 changed + 1 related = 2 files total',
                $armed,
            );

            // engine-001 fix pin: at the shipped default (0.01) the pair
            // posting (df = 2) sits exactly at the floored cap and seeds
            // the related file. Pre-fix the cap floored at 1 and this
            // headline read "1 changed + 0 related = 1 file total".
            $default = $this->cohortRender($dir, maxDocumentFrequency: 0.01);
            $this->assertStringContainsString(
                'clone cohort: 1 changed + 1 related = 2 files total',
                $default,
            );

            // Singular grammar: a changed file whose code exists nowhere
            // else shares no gram with any other block, so the cohort is
            // the lone changed file at any df.
            $singular = $this->cohortRender($solo, maxDocumentFrequency: 0.01);
            $this->assertStringContainsString(
                'clone cohort: 1 changed + 0 related = 1 file total',
                $singular,
            );
            $this->assertStringNotContainsString('1 files total', $singular);
        } finally {
            $this->removeDirectory($dir);
            $this->removeDirectory($solo);
        }
    }

    private function cohortRender(string $dir, float $maxDocumentFrequency): string
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            minBlockSize: 1,
            maxDocumentFrequency: $maxDocumentFrequency,
            cacheDir: $dir . '/cache',
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        $changed = null;
        foreach ($state->files as $f) {
            if (str_ends_with($f, '/a.php')) {
                $changed = $f;
            }
        }
        $this->assertNotNull($changed, 'fixture must scan a.php');
        $state->diffBaseFiles = [$changed];

        $output = new BufferedOutput();
        (new ClusterStage(exactOnly: false, useClusterCache: false))->run($state, $output);

        return $output->fetch();
    }

    /** Two files holding one identical clone-sized function each. */
    private function createTwinCloneFixture(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_cohort_' . uniqid();
        @mkdir($dir . '/cache', 0o775, true);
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
        file_put_contents($dir . '/a.php', $body);
        file_put_contents($dir . '/b.php', $body);
        return $dir;
    }

    /** One file holding the clone-sized function; no twin anywhere in the corpus. */
    private function createSoleFileFixture(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_cohort_solo_' . uniqid();
        @mkdir($dir . '/cache', 0o775, true);
        file_put_contents($dir . '/a.php', '<?php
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
');
        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    // ------------------------------------------------------------------
    // shell-S30 (findings shell-018 / shell-019): cluster-cache scope law
    // ------------------------------------------------------------------

    /**
     * shell-018: the cluster cache is a FULL-corpus snapshot keyed on the
     * pre-expansion block set, so a --diff-base run used to (a) HIT the
     * warm full snapshot and replay clusters from files outside the
     * changed cohort, and (b) on a miss, SAVE its post-expansion tokens
     * into the shared snapshot — poisoning a key no full run reproduces.
     * Pinned posture: under --diff-base the cluster cache is not
     * consulted at all — not for load, not for save.
     */
    public function testDiffBaseRunNeitherServedNorPoisonsTheClusterCache(): void
    {
        $dir = $this->createCohortProbeFixture();
        $cache = $dir . '/warm';
        @mkdir($cache, 0o775, true);
        try {
            $changed = $this->fixtureFile($dir, 'a.php');

            // Leg 1 — warm a full-corpus snapshot (no --diff-base).
            [$cold, ] = $this->clusterRun($dir, $cache, diffBaseFiles: null);
            $this->assertStringNotContainsString('reused', $cold, 'first full run must be cold');
            $file = $cache . '/clusters.idx';
            $this->assertFileExists($file, 'precondition: the full run saves its snapshot');
            $snapshot = (string) file_get_contents($file);

            // Leg 2 — the served face. Pre-fix the load at iter()'s top ran
            // on the FULL scanned set (--diff-base truncates nothing before
            // this stage), matched the leg-1 snapshot, and returned
            // out-of-scope clusters. Post-fix: plain recompute inside the
            // cohort, no replay, snapshot bytes untouched.
            [$diff, $diffState] = $this->clusterRun($dir, $cache, diffBaseFiles: [$changed]);
            $this->assertStringNotContainsString(
                'reused', $diff,
                '--diff-base must never be served the full-corpus cluster cache',
            );
            $this->assertFalse(
                $diffState->clustersReplayed,
                'the replayed-positions flag must stay unset under --diff-base',
            );
            $this->assertStringContainsString('clone cohort:', $diff,
                'precondition: the leg really ran the diff-base cohort path');
            $this->assertSame($snapshot, (string) file_get_contents($file),
                '--diff-base must leave the full-run snapshot byte-intact');

            // Leg 3 — the poison face, cold: a --diff-base run with nothing
            // cached must write NOTHING, so post-expansion keys can never
            // enter the shared snapshot at all.
            $cold2 = $dir . '/cold';
            @mkdir($cold2, 0o775, true);
            $this->clusterRun($dir, $cold2, diffBaseFiles: [$changed]);
            $this->assertFileDoesNotExist($cold2 . '/clusters.idx',
                'a --diff-base miss must not save into the cluster cache');

            // Leg 4 — consequence: the full-run key survived the whole
            // --diff-base detour and still replays.
            [$warm, ] = $this->clusterRun($dir, $cache, diffBaseFiles: null);
            $this->assertStringContainsString('reused', $warm,
                'the full-corpus snapshot must survive --diff-base runs untouched');
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * shell-019 end-to-end: --scorer=ir swaps the pair-verdict engine
     * (buildClusterer/PairScoreWorker consume it), so a snapshot warmed
     * under the IR tier must replay as a MISS into a default-tier run —
     * the exact misfeed the finding named. Key-level binding is pinned in
     * ClusterCacheVersionTest; this pins the live serve path.
     */
    public function testScorerTierFlipReplaysTheClusterCacheAsMiss(): void
    {
        $dir = $this->createCohortProbeFixture();
        $cache = $dir . '/tier';
        @mkdir($cache, 0o775, true);
        try {
            [$warm, ] = $this->clusterRun($dir, $cache, diffBaseFiles: null, scorer: 'ir');
            $this->assertStringNotContainsString('reused', $warm, 'IR-tier warm-up must be cold');

            [$same, ] = $this->clusterRun($dir, $cache, diffBaseFiles: null, scorer: 'ir');
            $this->assertStringContainsString('reused', $same,
                'non-vacuity: the same tier must replay from cache');

            [$cross, ] = $this->clusterRun($dir, $cache, diffBaseFiles: null, scorer: 'default');
            $this->assertStringNotContainsString('reused', $cross,
                'an IR-tier snapshot must never serve a default-tier run');
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * @return array{0: string, 1: PipelineState} run output + terminal state
     */
    private function clusterRun(string $dir, string $cacheDir, ?array $diffBaseFiles, string $scorer = 'default'): array
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            minBlockSize: 1,
            cacheDir: $cacheDir,
            scorer: $scorer,
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        $state->diffBaseFiles = $diffBaseFiles;

        $output = new BufferedOutput();
        (new ClusterStage(exactOnly: false))->run($state, $output);
        return [$output->fetch(), $state];
    }

    /** Resolve a fixture file the way ScanningStage records it, for diffBaseFiles. */
    private function fixtureFile(string $dir, string $name): string
    {
        foreach ((array) glob($dir . '/' . $name) as $f) {
            return (string) $f;
        }
        $this->fail("fixture is missing {$name}");
    }

    /** a.php/b.php hold one identical clone; c.php shares no gram with them. */
    private function createCohortProbeFixture(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_ccohort_' . uniqid();
        @mkdir($dir, 0o775, true);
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
        file_put_contents($dir . '/a.php', $body);
        file_put_contents($dir . '/b.php', $body);
        file_put_contents($dir . '/c.php', '<?php
function describe($items)
{
    $out = [];
    foreach ($items as $k => $v) {
        $out[] = $k . \'=\' . $v;
    }
    return join(\',\', $out);
}
');
        return $dir;
    }

    // ------------------------------------------------------------------
    // shell-S27 (finding shell-028): the cohort path builds ONE index
    // ------------------------------------------------------------------

    /**
     * Construction census: the diff-base cohort path builds the run's ONE
     * BlockIndex over the pre-filter corpus, derives every verdict against
     * it, and trims it in place (BlockIndex::retain) — instead of the old
     * throwaway full-corpus tmpIndex + a second fresh build over the
     * filtered set. Seam counters (shell-S12's pure-observability idiom):
     * a cohort run constructs exactly ONE BlockIndex (was two) and the
     * stage-side inverted build is one; the process total of 2 inverted
     * builds is the stage cohort build + the engine's own inside
     * Clusterer::generateCandidatePairs — that 2→1 leg is engine-S37's
     * injection contract, outside this step's locks. Non-vacuity: the
     * headline proves the expansion leg really ran, and the same fixture
     * without --diff-base pins the plain path is unchanged (1 + 1).
     */
    public function testCohortPathBuildsTheBlockIndexOnce(): void
    {
        $dir = $this->createCohortTrimFixture();
        try {
            $changed = $this->fixtureFile($dir, 'a.php');

            BlockIndex::resetSeamCounters();
            NgramInvertedIndex::resetSeamCounters();
            [$out, ] = $this->cohortTrimRun($dir, [$changed]);
            $this->assertStringContainsString(
                'clone cohort: 1 changed + 1 related = 2 files total',
                $out,
                'precondition: the diff-base leg really ran the expansion',
            );
            $this->assertSame(1, BlockIndex::seamCounters()['constructed'],
                'shell-S27: a diff-base run constructs exactly ONE BlockIndex '
                . '(old shape: tmpIndex + fresh build = 2; the trim is in place)');
            $this->assertSame(2, NgramInvertedIndex::seamCounters()['builds'],
                'shell-S27 census: stage-side cohort build (1) + the engine build inside '
                . 'generateCandidatePairs (1); the 2→1 leg belongs to engine-S37');

            BlockIndex::resetSeamCounters();
            NgramInvertedIndex::resetSeamCounters();
            [$plain, ] = $this->cohortTrimRun($dir, null);
            $this->assertStringNotContainsString('clone cohort:', $plain,
                'precondition: no --diff-base means no expansion leg');
            $this->assertSame(1, BlockIndex::seamCounters()['constructed'],
                'the plain path is unchanged: one construction');
            $this->assertSame(1, NgramInvertedIndex::seamCounters()['builds'],
                'the plain path is unchanged: the engine build only');
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * Mutation-behaviour leg: an index that skipped the in-place trim (or
     * trimmed only one view) would let the out-of-cohort clone pair
     * x.php/y.php enter the candidate stream, the hash-bucket exact path,
     * and every by-id lookup. Pinned closed: verdicts still derive from the
     * FULL corpus (the +1 related headline), while everything downstream —
     * published index (all three views), $state->blocks, $state->files,
     * edges, clusters — sees only the cohort. The id-capture legs also
     * non-vacuity-guard the fixture (the outside block must really exist
     * before the run and really be gone after it).
     */
    public function testCohortRunTrimsTheSharedIndexToTheCohort(): void
    {
        $dir = $this->createCohortTrimFixture();
        try {
            $changed = $this->fixtureFile($dir, 'a.php');

            [$out, $state, $outsideIds] = $this->cohortTrimRun($dir, [$changed]);

            $this->assertStringContainsString('clone cohort: 1 changed + 1 related', $out,
                'the cohort verdicts still see the full corpus (b.php earns its seat through it)');
            $this->assertNotEmpty($outsideIds,
                'fixture guard: x.php/y.php blocks exist in the scanned corpus');

            $this->assertNotNull($state->index, 'precondition: the run publishes its index');
            foreach ($outsideIds as $id) {
                $this->assertNull($state->index->get($id),
                    "byId view must not keep out-of-cohort block $id (retain skipped this view)");
            }
            $flatIds = array_map(static fn (\Phpdup\Extraction\Block $b): string => $b->id, $state->index->all());
            $this->assertSame([], array_intersect($flatIds, $outsideIds),
                'flat view must not keep out-of-cohort blocks (retain skipped this view)');
            $bucketIds = [];
            foreach ($state->index->hashBuckets() as $list) {
                foreach ($list as $b) {
                    $bucketIds[] = $b->id;
                }
            }
            $this->assertSame([], array_intersect($bucketIds, $outsideIds),
                'hash-bucket view (the exact-clone path) must not keep out-of-cohort blocks');
            $this->assertSame($flatIds, array_map(static fn (\Phpdup\Extraction\Block $b): string => $b->id, $state->blocks),
                'the published index and the block list narrowed together, same order '
                . '(the retain survivor list IS the fresh-build shape)');

            foreach ($state->files as $f) {
                $this->assertMatchesRegularExpression('/[\/\\\\][ab]\.php$/', $f,
                    '--diff-base must leave only cohort files on the state');
            }

            $this->assertSame([], array_values(array_filter(
                $state->edges,
                static fn (array $e): bool => in_array($e[0], $outsideIds, true) || in_array($e[1], $outsideIds, true),
            )), 'no scored edge may touch an out-of-cohort block');
            $memberFiles = [];
            $memberCount = 0;
            foreach ($state->clusters as $c) {
                foreach ($c->members as $m) {
                    $memberFiles[] = $m->file;
                    $memberCount++;
                }
            }
            foreach (array_unique($memberFiles) as $f) {
                $this->assertMatchesRegularExpression('/[\/\\\\][ab]\.php$/', $f,
                    'no cluster member may come from an out-of-cohort file (untrimmed index)');
            }
            $this->assertSame(count($state->blocks), $memberCount,
                'non-vacuity: every cohort block is accounted for by the clustering');
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * Absence belt (shell-S04 idiom): the old shape's second construction
     * site must stay gone — ClusterStage.php owns exactly one BlockIndex
     * construction expression and no tmpIndex variable ever returns. The
     * docblock prose avoids the literal construction text on purpose so
     * the substr_count census is a construction count, not a comment count.
     */
    public function testStageConstructsBlockIndexAtASingleSite(): void
    {
        $src = (string) file_get_contents(
            (new \ReflectionClass(ClusterStage::class))->getFileName(),
        );
        $this->assertSame(1, substr_count($src, 'new BlockIndex'),
            'shell-S27: exactly one BlockIndex construction site in ClusterStage.php');
        $this->assertSame(0, substr_count($src, 'new \Phpdup\Index\BlockIndex'),
            'no fully-qualified construction site may hide beside the venue');
        $this->assertSame(0, preg_match('/\$tmpIndex\b/', $src),
            'the throwaway tmpIndex shape must not return (shell-028)');
    }

    /**
     * a.php/b.php are the changed twin pair (the cohort); x.php/y.php are
     * an unrelated clone pair — with identical bodies in both pairs, every
     * gram that could bridge {a,b} to {x,y} lives in all four files, so its
     * posting (df 4) is above the floored cap (2) and no bridge gram can
     * pull the outside pair into the cohort.
     *
     * @return array{0: string, 1: PipelineState, 2: list<string>} output,
     *         terminal state, and the pre-run ids of the x/y blocks
     */
    private function cohortTrimRun(string $dir, ?array $diffBaseFiles): array
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            minBlockSize: 1,
            cacheDir: $dir . '/cache',
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        $outsideIds = [];
        foreach ($state->blocks as $b) {
            if (str_ends_with($b->file, '/x.php') || str_ends_with($b->file, '/y.php')) {
                $outsideIds[] = $b->id;
            }
        }

        $state->diffBaseFiles = $diffBaseFiles;
        $output = new BufferedOutput();
        (new ClusterStage(exactOnly: false, useClusterCache: false))->run($state, $output);

        return [$output->fetch(), $state, $outsideIds];
    }

    /** twin clone pair a/b plus an unrelated twin pair x/y. */
    private function createCohortTrimFixture(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_ctrim_' . uniqid();
        @mkdir($dir . '/cache', 0o775, true);
        $twin = '<?php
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
        $other = '<?php
function describe($items)
{
    $out = [];
    foreach ($items as $k => $v) {
        $out[] = $k . \'=\' . $v;
    }
    return join(\',\', $out);
}
';
        file_put_contents($dir . '/a.php', $twin);
        file_put_contents($dir . '/b.php', $twin);
        file_put_contents($dir . '/x.php', $other);
        file_put_contents($dir . '/y.php', $other);
        return $dir;
    }
}
