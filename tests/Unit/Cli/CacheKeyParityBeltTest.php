<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PhpParser\Node;
use Phpdup\Clustering\Clusterer;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Normalization\NormalizationPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * E-20 — the cache-key parity belt: Config::cacheFingerprint() is the
 * ONE venue both warm stores (IndexStore via PreprocessStage::
 * indexStoreConfigKey, ClusterCache via ClusterStage::cacheConfigKey)
 * key on. This belt keeps that promise by enumeration, not prose:
 *
 *  1. Inventory — every public Config property must be classified as
 *     extraction-segment, clustering-segment, or excluded-with-reason.
 *     A new knob nobody classified reddens this test (the exact drift
 *     class that left max_file_size, exclude and the token-tier
 *     max_document_frequency leg unbound until E-20).
 *  2. Movement matrix — flipping each bound knob through the real
 *     constructor must move exactly the keys its segment feeds;
 *     flipping each excluded knob must move NOTHING (the isolation
 *     law CacheKeyKnobReplayTest proves per-knob: report-side and
 *     workflow knobs must not force cold recomputation).
 *  3. Composition — the venue is deterministic, and the stage seams
 *     are pinned to delegate/nest it (a re-hand-rolled roster in a
 *     stage breaks the seam pins here).
 *  4. Warm replay — the designated defect replayed end-to-end on the
 *     real store: a maxFileSize change must refuse the warm .idx tree
 *     (miss, never stale serve), and a cluster-only flip must refuse
 *     the .cluster snapshot while the index stays warm.
 *
 * The rosters below MIRROR Config::cacheFingerprint*() payloads by
 * name; the mirror is honest because every row is behavioural (flip →
 * key move), not textual — a payload line someone deletes without
 * editing this file reddens the matrix for that knob, and a knob added
 * to a payload without classification here stays caught by the
 * inventory only via its property being listed under the WRONG segment
 * — which the movement matrix also catches (an extraction-listed knob
 * bound cluster-side only fails the idx=1 expectation).
 */
final class CacheKeyParityBeltTest extends TestCase
{
    /** Fields shaping what a cached per-file Block snapshot carries. */
    private const EXTRACTION = [
        'minBlockSize', 'maxBlockSize', 'normalizationMode', 'ngramSize',
        'dbAware', 'trinityCollapse', 'dbSymbolsMethods', 'dbSymbolsFunctions',
        'scorer', 'fingerprintIdMode', 'allowedKinds', 'windowOversized',
        'honorGitignore', 'idiomMining', 'callSequence', 'literalCensus',
        'lowMemory', 'normalizationPlugins', 'perDirectoryOverrides',
        'exclude', 'maxFileSize', 'maxDocumentFrequency',
    ];

    /** Fields shaping pair scoring and cluster-set minting. */
    private const CLUSTERING = [
        'similarityThreshold', 'treeThreshold', 'optionalBlocksEnabled',
        'optionalBlocksContainment', 'optionalBlocksMinOverlap',
        'optionalBlocksMaxPerCluster', 'optionalBlocksMinSegmentLength',
        'lazyAst', 'maxTedSize', 'tedWeights', 'irThreshold', 'mlPairUrl',
        'mlPairThreshold', 'symbolsForced', 'lshTier', 'mlPairAllowPrivate',
        'paths', 'candidateBudget',
    ];

    /**
     * Knobs deliberately OUT of every segment, each with its reason.
     * A flip of any of these must leave both store keys byte-identical.
     *
     * @var array<string, string>
     */
    private const EXCLUDED = [
        'cacheDir'            => 'store LOCATION, not store content — pointing at another dir is another cache, not a different analysis',
        'incremental'         => 'on/off cache policy itself; the key must not depend on whether the cache is consulted',
        'parallelism'         => 'serial/fork parity is a correctness law, not a cache namespace (both legs mint identical snapshots)',
        'workers'             => 'pool size, parity law as parallelism',
        'minClusterImpact'    => 'Ranker/report-side screen over the finished cluster set',
        'sort'                => 'report ordering over the finished cluster set',
        'htmlReportDir'       => 'output target',
        'jsonReportFile'      => 'output target',
        'debugLog'            => 'diagnostic sink',
        'failOnImpact'        => 'CI gate over the finished report',
        'maxClusters'         => 'report truncation',
        'baselineFile'        => 'baseline workflow input; new-vs-known split recomputes over the same analysis',
        'baselineOutFile'     => 'baseline workflow output',
        'diffBase'            => 'report-side diff against the same analysis',
        'accepted'            => 'baseline disposition records, report-side',
        'driftVocabulary'     => 'DriftAnalyzer consumes it at ReportStage over the finished clusters',
        'apply'               => 'write mode; the refactor leg (AntiUnifier/holes) recomputes live in RefactorStage, nothing keyed caches it',
        'applyDir'            => 'output target of the apply mode',
        'maxHoleCoverage'     => 'CliReporter presentation posture',
        'scope'               => 'ReportStage filter over the finished cluster set',
        'scoreMode'           => 'Ranker scoring mode over the finished set',
        'scopeLabels'         => 'report-stage recompute only (RepoLabels restamp law, Config::$scopeLabels docblock)',
        'history'             => 'HistoryCache keys itself by repo@sha + window',
        'historyWindowMonths' => 'same HistoryCache own-key law',
        'helperAdoption'      => 'SequenceIndex-derived re-query each run (armed store-bypass already refuses warm asymmetry)',
        'llmUrl'              => 'LlmPackCache law: no detection cache key binds any llm_* knob (CacheKeyKnobReplay precedent)',
        'llmModel'            => 'same llm_* exclusion',
        'llmMaxFindings'      => 'same llm_* exclusion',
        'llmAllowPrivate'     => 'same llm_* exclusion',
        'candidateMassFilter' => 'counter-legend: CandidateMassFilterTest pins the cluster key invariant across it (byte-identity both sides)',
        'corpusRollups'       => 'ReportStage analyzer switch (RollupAnalyzer recomputes)',
        'themes'              => 'ReportStage analyzer switch (ThemeAnalyzer recomputes)',
    ];

    public function testEveryPublicConfigPropertyIsClassified(): void
    {
        $names = array_map(
            static fn (\ReflectionProperty $p): string => $p->getName(),
            (new \ReflectionClass(Config::class))->getProperties(\ReflectionProperty::IS_PUBLIC)
        );
        sort($names);
        $classified = array_merge(self::EXTRACTION, self::CLUSTERING, array_keys(self::EXCLUDED));
        sort($classified);
        $missing = array_diff($names, $classified);
        $ghosts    = array_diff($classified, $names);
        $this->assertSame([], $missing, sprintf(
            'New public Config knob(s) (%s) are unclassified for the cache-key venue. Classify each in '
            . 'Config::cacheFingerprintExtraction()/cacheFingerprintClustering() (if it can change analysis '
            . 'output) and mirror the roster here, or add it to EXCLUDED with a reason.',
            implode(', ', $missing)
        ));
        $this->assertSame([], $ghosts, 'the belt lists roster names that are no longer public Config properties — stale classification');
    }

    public function testSegmentRostersAreDisjoint(): void
    {
        $this->assertEmpty(array_intersect(self::EXTRACTION, self::CLUSTERING));
        $this->assertEmpty(array_intersect(self::EXTRACTION, array_keys(self::EXCLUDED)));
        $this->assertEmpty(array_intersect(self::CLUSTERING, array_keys(self::EXCLUDED)));
    }

    // ------------------------------------------------------------------
    // 2. Movement matrix
    // ------------------------------------------------------------------

    /**
     * [label, segment, baseArgs overlay, flipArgs]
     *
     * @return array<string, array{0:string, 1:string, 2:array<string,mixed>, 3:array<string,mixed>}>
     */
    public static function knobFlips(): array    {        $armedFragment = ['allowedKinds' => ['fragment']];
        $armedIdiom    = ['allowedKinds' => ['fragment'], 'idiomMining' => true];
        $rows = [
            // --- extraction segment: moves ALL keys (cluster nests the venue) ---
            'minBlockSize'           => ['E', [], ['minBlockSize' => 9]],
            'maxBlockSize'           => ['E', [], ['maxBlockSize' => 799]],
            'normalizationMode'      => ['E', [], ['normalizationMode' => 'strict']],
            'ngramSize'              => ['E', [], ['ngramSize' => 4]],
            'dbAware'                => ['E', [], ['dbAware' => true]],
            'trinityCollapse'        => ['E', [], ['trinityCollapse' => true]],
            'dbSymbolsMethods'       => ['E', [], ['dbSymbolsMethods' => ['get' => ['db.read']]]],
            'dbSymbolsFunctions'     => ['E', [], ['dbSymbolsFunctions' => ['some_fn' => ['db.write']]]],
            'scorer'                 => ['E', [], ['scorer' => 'ir']],
            'fingerprintIdMode'      => ['E', [], ['fingerprintIdMode' => 'un-numbered']],
            'allowedKinds'           => ['E', [], ['allowedKinds' => ['script']]],
            'windowOversized'        => ['E', [], ['windowOversized' => false]],
            'honorGitignore'         => ['E', [], ['honorGitignore' => true]],
            'idiomMining'            => ['E', $armedFragment, ['idiomMining' => true]],
            'callSequence'           => ['E', $armedIdiom, ['callSequence' => true]],
            'literalCensus'          => ['E', [], ['literalCensus' => true]],
            'lowMemory'              => ['E', [], ['lowMemory' => true]],
            'normalizationPlugins'   => ['E', [], ['normalizationPlugins' => [E20BeltProbePlugin::class]]],
            'perDirectoryOverrides'  => ['E', [], ['perDirectoryOverrides' => ['/x' => ['min_block_size' => 5]]]],
            'exclude'                => ['E', [], ['exclude' => ['**/vendor/**']]],
            'maxFileSize'            => ['E', [], ['maxFileSize' => 1024]],
            'maxDocumentFrequency'   => ['E', [], ['maxDocumentFrequency' => 0.5]],
            // --- clustering segment: moves full + cluster key, index stays put ---
            'similarityThreshold'         => ['C', [], ['similarityThreshold' => 0.75]],
            'treeThreshold'               => ['C', [], ['treeThreshold' => 0.9]],
            'optionalBlocksEnabled'       => ['C', [], ['optionalBlocksEnabled' => false]],
            'optionalBlocksContainment'   => ['C', [], ['optionalBlocksContainment' => 0.7]],
            'optionalBlocksMinOverlap'    => ['C', [], ['optionalBlocksMinOverlap' => 0.4]],
            'optionalBlocksMaxPerCluster' => ['C', [], ['optionalBlocksMaxPerCluster' => 2]],
            'optionalBlocksMinSegmentLength' => ['C', [], ['optionalBlocksMinSegmentLength' => 2]],
            'lazyAst'                     => ['C', [], ['lazyAst' => false]],
            'maxTedSize'                  => ['C', [], ['maxTedSize' => 100]],
            'tedWeights'                  => ['C', [], ['tedWeights' => 'semantic']],
            'irThreshold'                 => ['C', [], ['irThreshold' => 0.7]],
            'mlPairUrl'                   => ['C', [], ['mlPairUrl' => 'https://203.0.113.7/api']],
            'mlPairThreshold'             => ['C', [], ['mlPairThreshold' => 0.9]],
            'symbolsForced'               => ['C', [], ['symbolsForced' => true]],
            'lshTier'                     => ['C', [], ['lshTier' => true]],
            'mlPairAllowPrivate'          => ['C', [], ['mlPairAllowPrivate' => true]],
            'paths'                       => ['C', [], ['paths' => ['/y']]],
            'candidateBudget'             => ['C', [], ['candidateBudget' => 1000]],
            // --- excluded: nothing moves ---
            'cacheDir'            => ['X', [], ['cacheDir' => '/b-cache']],
            'incremental'         => ['X', [], ['incremental' => false]],
            'parallelism'         => ['X', [], ['parallelism' => 'serial']],
            'workers'             => ['X', [], ['workers' => 4]],
            'minClusterImpact'    => ['X', [], ['minClusterImpact' => 21]],
            'sort'                => ['X', [], ['sort' => 'size:desc']],
            'htmlReportDir'       => ['X', [], ['htmlReportDir' => '/tmp/e20-html']],
            'jsonReportFile'      => ['X', [], ['jsonReportFile' => '/tmp/e20.json']],
            'debugLog'            => ['X', [], ['debugLog' => '/tmp/e20.log']],
            'failOnImpact'        => ['X', [], ['failOnImpact' => 5]],
            'maxClusters'         => ['X', [], ['maxClusters' => 3]],
            'baselineFile'        => ['X', [], ['baselineFile' => '/tmp/e20-base.json']],
            'baselineOutFile'     => ['X', [], ['baselineOutFile' => '/tmp/e20-out.json']],
            'diffBase'            => ['X', [], ['diffBase' => 'HEAD~1']],
            'accepted'            => ['X', [], ['accepted' => ['F0123456789abcdef' => 'accepted']]],
            'driftVocabulary'     => ['X', [], ['driftVocabulary' => ['db.read']]],
            'apply'               => ['X', [], ['apply' => true]],
            'applyDir'            => ['X', [], ['applyDir' => '/tmp/e20-apply']],
            'maxHoleCoverage'     => ['X', [], ['maxHoleCoverage' => 0.5]],
            'scope'               => ['X', [], ['scope' => 'repos']],
            'scoreMode'           => ['X', [], ['scoreMode' => 'per-repo']],
            'scopeLabels'         => ['X', [], ['scopeLabels' => true]],
            'history'             => ['X', [], ['history' => true]],
            'historyWindowMonths' => ['X', [], ['historyWindowMonths' => 6]],
            'helperAdoption'      => ['X', $armedIdiom, ['helperAdoption' => true]],
            'llmUrl'              => ['X', [], ['llmUrl' => 'https://203.0.113.9/v1']],
            'llmModel'            => ['X', [], ['llmModel' => 'some-model']],
            'llmMaxFindings'      => ['X', [], ['llmMaxFindings' => 5]],
            'llmAllowPrivate'     => ['X', [], ['llmAllowPrivate' => true]],
            'candidateMassFilter' => ['X', [], ['candidateMassFilter' => false]],
            'corpusRollups'       => ['X', [], ['corpusRollups' => true]],
            'themes'              => ['X', [], ['themes' => true]],
        ];
        $out = [];
        foreach ($rows as $label => [$segment, $base, $flip]) {
            $out[$label] = [$label, $segment, $base, $flip];
        }
        return $out;
    }

    /** Every roster-listed knob has a movement row; catches roster edits without a matrix row. */
    public function testMovementMatrixCoversEveryClassifiedKnob(): void
    {
        $labels = array_keys(self::knobFlips());
        sort($labels);
        $classified = array_merge(self::EXTRACTION, self::CLUSTERING, array_keys(self::EXCLUDED));
        sort($classified);
        $this->assertSame($classified, $labels);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $flip
     */
    #[DataProvider('knobFlips')]
    public function testKnobMovementMatrix(string $label, string $segment, array $base, array $flip): void
    {
        $bArgs = array_merge(['paths' => ['/x'], 'exclude' => []], $base);
        $before = self::keys(new Config(...$bArgs));
        $after  = self::keys(new Config(...array_merge($bArgs, $flip)));
        $expected = match ($segment) {
            // Extraction moves its own segment, the composed fingerprint, and
            // the cluster key (which nests the venue); the segment it moved
            // must be the EXTRACTION one.
            'E' => [true, true, true],
            // Clustering moves the composed fingerprint and the cluster key,
            // never the index key (CacheKeyKnobReplayTest isolation law).
            'C' => [false, true, true],
            'X' => [false, false, false],
        };
        $actual = [
            $before[0] !== $after[0],
            $before[1] !== $after[1],
            $before[2] !== $after[2],
        ];
        $this->assertSame($expected, $actual, sprintf(
            'knob %s moved keys [index,cluster,full]=%s, expected %s',
            $label,
            json_encode($actual),
            json_encode($expected)
        ));
    }

    // ------------------------------------------------------------------
    // 3. Composition / seam pins
    // ------------------------------------------------------------------

    public function testFingerprintIsDeterministicComposition(): void
    {
        $a = new Config(paths: ['/x'], exclude: []);
        $b = new Config(paths: ['/x'], exclude: []);
        $this->assertSame($a->cacheFingerprintExtraction(), $b->cacheFingerprintExtraction());
        $this->assertSame($a->cacheFingerprintClustering(), $b->cacheFingerprintClustering());
        $this->assertSame($a->cacheFingerprint(), $b->cacheFingerprint());
        $this->assertSame(
            sha1(serialize([$a->cacheFingerprintExtraction(), $a->cacheFingerprintClustering()])),
            $a->cacheFingerprint(),
            'the composed fingerprint must be exactly the two segments — no hidden third input'
        );
    }

    public function testIndexStoreSeamDelegatesToTheExtractionSegment(): void
    {
        $stage = new PreprocessStage(useCache: false);
        $keyOf = new \ReflectionMethod(PreprocessStage::class, 'indexStoreConfigKey');
        $config = new Config(paths: ['/x'], exclude: []);
        $this->assertSame($config->cacheFingerprintExtraction(), $keyOf->invoke($stage, $config));
    }

    public function testClusterSeamNestsTheFullFingerprint(): void
    {
        $stage = new ClusterStage(exactOnly: false);
        $keyOf = new \ReflectionMethod(ClusterStage::class, 'cacheConfigKey');
        $config = new Config(paths: ['/x'], exclude: []);
        $this->assertSame(
            sha1(serialize([
                $config->cacheFingerprint(),
                false,
                Clusterer::DEFAULT_SPLIT_CLUSTERS,
                Clusterer::DEFAULT_MIN_SPLIT_SIZE,
            ])),
            $keyOf->invoke($stage, $config),
            'the cluster key must nest the venue plus its store-local posture only — a re-hand-rolled roster regresses E-20'
        );
    }

    // ------------------------------------------------------------------
    // 4. Warm replay over the real stores (acceptance: miss, never stale)
    // ------------------------------------------------------------------

    public function testWarmIndexReplayRefusesMaxFileSizeFlipAndNeverPoisons(): void
    {
        $dir = realpath(__DIR__ . '/../../Fixtures/micro-fixture');
        $this->assertNotFalse($dir, 'fixture corpus missing');

        $shared = $this->tmpDir();
        $cold   = $this->tmpDir();
        // THE E-20 defect: pre-venue, this maxFileSize change (1 MiB, the
        // block set byte-identical either side) left the index key untouched
        // and silently replayed the old snapshot set. Post-E-20 the flipped
        // run must MISS cleanly and equal the virgin run.
        $p1 = $this->drive($dir, cacheDir: $shared);
        $this->assertSame(0, $p1->reusedFiles, 'first run into a virgin cacheDir must be cold');
        $this->assertGreaterThan(0, count($p1->blocks), 'fixture must mint blocks or the fence is vacuous');
        $p2 = $this->drive($dir, cacheDir: $shared);
        $this->assertGreaterThan(0, $p2->reusedFiles, 'same-config warm control must reuse the snapshot cache');

        $flipped = $this->drive($dir, extra: ['maxFileSize' => 1_048_576], cacheDir: $shared);
        $this->assertSame(0, $flipped->reusedFiles,
            'a max_file_size change must refuse the warm IndexStore — the once-064/173 stale-cache defect');
        $virgin = $this->drive($dir, extra: ['maxFileSize' => 1_048_576], cacheDir: $cold);
        $this->assertSame(self::blockFingerprint($virgin), self::blockFingerprint($flipped),
            'cache-refused run must equal the virgin-cache run (no poisoning residue)');
        $this->assertSame(self::blockFingerprint($p2), self::blockFingerprint($flipped),
            'both ceilings admit every fixture file — the block SET is equal across the flip; only the key moved');
    }

    public function testWarmClusterReplayRefusesCandidateBudgetFlipWhileBlocksStayWarm(): void
    {
        $dir = realpath(__DIR__ . '/../../Fixtures/micro-fixture');
        $this->assertNotFalse($dir, 'fixture corpus missing');

        $shared = $this->tmpDir();
        $p1 = $this->driveCluster($dir, cacheDir: $shared);
        $this->assertFalse($p1->clustersReplayed, 'first run into a virgin cacheDir must compute');
        $this->assertGreaterThan(0, count($p1->clusters), 'fixture must form clusters or the fence is vacuous');
        $p2 = $this->driveCluster($dir, cacheDir: $shared);
        $this->assertTrue($p2->clustersReplayed, 'same-config warm run must replay the cluster snapshot');

        $flipped = $this->driveCluster($dir, extra: ['candidateBudget' => 1000], cacheDir: $shared);
        $this->assertGreaterThan(0, $flipped->reusedFiles,
            'candidate_budget is cluster-only — the index key must NOT fork across it');
        $this->assertFalse($flipped->clustersReplayed,
            'a snapshot computed across a different operator budget must not hide the guard');

        $again = $this->driveCluster($dir, extra: ['candidateBudget' => 1000], cacheDir: $shared);
        $this->assertTrue($again->clustersReplayed,
            'the flipped key must warm-replay its own snapshot (non-vacuity)');
    }

    // ------------------------------------------------------------------
    // harness
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $extra */
    private function drive(string $dir, array $extra = [], ?string $cacheDir = null): PipelineState
    {
        return $this->driveStages($dir, $extra, $cacheDir, clusterCache: false);
    }

    /** @param array<string, mixed> $extra */
    private function driveCluster(string $dir, array $extra = [], ?string $cacheDir = null): PipelineState
    {
        return $this->driveStages($dir, $extra, $cacheDir, clusterCache: true);
    }

    /** @param array<string, mixed> $extra */
    private function driveStages(string $dir, array $extra, ?string $cacheDir, bool $clusterCache): PipelineState
    {
        $args = array_merge([
            'paths'                => [$dir],
            'exclude'              => [],
            'similarityThreshold'  => 0.80,
            'treeThreshold'        => 0.85,
            'maxDocumentFrequency' => 0.9,
            'minClusterImpact'     => 1,
            'lazyAst'              => false,
            'workers'              => 1,
            'incremental'          => $cacheDir !== null,
            'cacheDir'             => $cacheDir ?? $this->tmpDir(),
        ], $extra);
        $config = new Config(...$args);

        $state = new PipelineState($config);
        $out = new NullOutput();
        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: $cacheDir !== null))->run($state, $out);
        (new ClusterStage(exactOnly: false, useClusterCache: $clusterCache && $cacheDir !== null))->run($state, $out);
        $this->tmpDirs[] = $config->cacheDir;
        return $state;
    }

    /**
     * @return array{0:string, 1:string, 2:string} [index key, cluster key, full fingerprint]
     */
    private static function keys(Config $config): array
    {
        $idx = new \ReflectionMethod(PreprocessStage::class, 'indexStoreConfigKey');
        $stage = $idx->getDeclaringClass()->newInstanceWithoutConstructor();
        $clu = new \ReflectionMethod(ClusterStage::class, 'cacheConfigKey');
        return [
            $idx->invoke($stage, $config),
            $clu->invoke(new ClusterStage(exactOnly: false), $config),
            $config->cacheFingerprint(),
        ];
    }

    /** Content identity of the stage-2 product: block ids + structural hashes, sorted. */
    private static function blockFingerprint(PipelineState $s): string
    {
        $rows = [];
        foreach ($s->blocks as $b) {
            $rows[] = $b->id . '#' . $b->structuralHash . '@' . $b->name;
        }
        sort($rows);
        return implode("\n", $rows);
    }

    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            $this->purgeDir($dir);
        }
        $this->tmpDirs = [];
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-e20-' . bin2hex(random_bytes(6));
        $this->assertNotFalse(mkdir($dir, 0o777, true));
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    private function purgeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

/**
 * Test-local plugin so the normalizationPlugins flip carries a real class
 * name through the constructor (CacheKeyProbePlugin precedent); the belt
 * only needs the key to move, so the rewrite itself is inert.
 */
final class E20BeltProbePlugin implements NormalizationPlugin
{
    #[\Override]
    public function visit(Node $node, string $mode): void
    {
    }
}
