<?php
declare(strict_types=1);

namespace Phpdup\Tests\Fuzz;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Reporting\Ranker;
use Phpdup\Reporting\Report;
use Phpdup\Testing\BenchmarkScoreCalculator;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Detection-rate floor over the canonical SYNTHETIC BENCH CORPUS
 * (php-dup-finder-once-108: the previous "detection rate" test measured
 * no rate — ≥1 cluster over three generated files, ground truth never
 * read, precision uncomputed).
 *
 * What "measures something" means here:
 *  - the corpus is the bench planter's own output (imported from
 *    bench/corpora.php under PHPDUP_CORPORA_LIB — the exact code the
 *    nightly bench ships, no second dialect of fixtures);
 *  - the ground-truth manifest is READ and validated (five planted
 *    clone families × 5 members + negative controls, corpus-relative
 *    paths only — the portability fence that stops absolute /home
 *    paths silently zero-scoring foreign checkouts);
 *  - the planter must reproduce the committed manifest byte-for-byte
 *    and the generated corpus must match its digests in
 *    bench/corpus-pins.txt (supply-chain fence for this file);
 *  - the FULL pipeline runs over the corpus and the report is scored
 *    with the same family-granular, containment-aware calculator the
 *    bench itself uses ({@see BenchmarkScoreCalculator}), so recall,
 *    precision and F1 are REAL computed rates with non-empty
 *    denominators on both sides.
 *
 * Floors below are measured on the live tree 2026-12-23 with the five
 * planted families (29 files / 79 blocks / 16 clusters at the full
 * posture — the census itself is asserted in
 * testDetectionRateMeetsRecallAndPrecisionFloors, once-169): recall
 * 1.00 (5/5 families), precision 1.00 (0 false positives — clusters
 * over the negative controls would pay here), F1 1.00. The floor
 * wording is honest about its real tolerance: RECALL_FLOOR 0.90 over
 * five families is a ZERO-TOLERANCE bar — a single missed family
 * scores 0.80 and reddens this test. The former "headroom" framing
 * was false (once-169). The floors are NOT vacuous either: breaking
 * the extractor (e.g. emptying BlockExtractor::ALL_KINDS in a scratch
 * copy) collapses recall to 0.00 and this test reddens —
 * mutation-proven, see reviews/exec/once-S86.impl.md.
 *
 * Per-tier honesty (once-068 / E-98): the fifth planted family
 * ("settle") is ordered so the exact hash tier CANNOT merge it — its
 * members each carry one adjacent statement swap at a distinct site,
 * so no two share a normalized structural hash — while the near tiers
 * recover it. {@see self::testNearTierCarriesTheReorderedFamily()}
 * pins both sides of that claim with tier-labelled rates, so the
 * aggregate figures can no longer read as whole-detector validation
 * while certifying only hash equality.
 *
 * Surface posture cross-label (once-170): this fuzz surface runs
 * minBlockSize 4 (see analyze()); the bench CLI surface — bench/run.php's
 * phpdup row, scored by bench/score.php — runs the production default
 * minBlockSize 8 with --min-impact 0 --max-df 0.5. The effective argv
 * of every bench row is recorded in the run JSON and echoed by the
 * detection-rate.md footer's knobs block (once-069); "detection rate"
 * figures from the two surfaces are NOT comparable across postures.
 *
 * @group fuzz
 */
final class DetectionRateTest extends TestCase
{
    /** Minimum share of ground-truth families a run must detect. */
    private const RECALL_FLOOR = 0.90;
    /** Maximum tolerance for clusters unexplainable by any family. */
    private const PRECISION_FLOOR = 0.85;
    /** Combined bar on the same score tuple. */
    private const F1_FLOOR = 0.85;
    /** Index of the near-tier (reordered) family inside the manifest. */
    private const NEAR_FAMILY_INDEX = 4;
    /** Corpus census asserted at the full posture (see class docblock). */
    private const CENSUS_FILES = 29;
    private const CENSUS_BLOCKS = 79;
    private const CENSUS_CLUSTERS = 16;

    public function testGroundTruthManifestIsRealAndPortable(): void
    {
        $gtFile = self::repoPath('bench/corpora/synthetic-fuzz/.ground-truth.json');
        self::assertFileExists($gtFile, 'committed ground truth must ship with the repo');
        $gt = json_decode((string)file_get_contents($gtFile), true);
        self::assertIsArray($gt);

        $clusters = $gt['clusters'] ?? null;
        self::assertIsArray($clusters, 'manifest must carry the ground-truth clusters');
        self::assertCount(5, $clusters, 'planter plants exactly five clone families');

        $seenFiles = [];
        foreach ($clusters as $i => $family) {
            self::assertIsArray($family);
            self::assertCount(5, $family, "family {$i} must plant five members");
            foreach ($family as $member) {
                $file = (string)($member['file'] ?? '');
                // Portability fence: corpus-relative plain filenames only.
                // An absolute or host-coupled path here would silently
                // zero-score every other checkout (once-108).
                self::assertNotSame('', $file);
                self::assertStringNotContainsString('/', $file, "GT path '{$file}' must be corpus-relative");
                self::assertStringNotContainsString('\\', $file);
                self::assertGreaterThan(0, (int)($member['start'] ?? 0));
                self::assertGreaterThanOrEqual((int)$member['start'], (int)$member['end']);
                $seenFiles[$file] = true;
            }
        }
        self::assertCount(25, $seenFiles, 'families must cover 25 distinct files');

        $negatives = $gt['negative_files'] ?? null;
        self::assertIsArray($negatives);
        self::assertNotEmpty($negatives, 'corpus needs negative controls for precision to have teeth');
        foreach ($negatives as $neg) {
            self::assertStringNotContainsString('/', (string)$neg);
            self::assertArrayNotHasKey((string)$neg, $seenFiles, 'negative controls carry no true clone class');
        }
    }

    public function testPlanterReproducesTheCommittedCorpusAndPins(): void
    {
        self::corporaLib();
        $committedGt = (string)file_get_contents(self::repoPath('bench/corpora/synthetic-fuzz/.ground-truth.json'));
        $pins = readPins(self::repoPath('bench/corpus-pins.txt'));
        $pin = $pins['synthetic-fuzz'] ?? [];
        self::assertNotEmpty($pin, 'bench/corpus-pins.txt must pin the synthetic corpus');

        $dir = self::tempDir();
        try {
            self::plantSyntheticCorpus($dir);
            self::assertSame(
                $committedGt,
                (string)file_get_contents($dir . '/.ground-truth.json'),
                'planter drift: regenerated ground truth differs from the committed manifest '
                    . '(update bench/corpora/synthetic-fuzz/.ground-truth.json AND bench/corpus-pins.txt together, deliberately)'
            );
            self::assertSame($pin['ground-truth-sha256'], hash_file('sha256', $dir . '/.ground-truth.json'));
            self::assertSame($pin['php-filelist-sha256'], phpFileListDigest($dir));
            self::assertSame($pin['php-content-sha256'], phpContentDigest($dir));
            self::assertSame(29, count(collectPhpPaths($dir)));
        } finally {
            self::removeDir($dir);
        }
    }

    public function testDetectionRateMeetsRecallAndPrecisionFloors(): void
    {
        $dir = self::tempDir();
        try {
            self::plantSyntheticCorpus($dir);

            $manifest = json_decode((string)file_get_contents($dir . '/.ground-truth.json'), true);
            self::assertIsArray($manifest);
            $groundTruth = self::toGroundTruth($manifest['clusters']);

            $report = self::analyze($dir);
            self::assertSame(self::CENSUS_FILES, $report->files, 'corpus must be fully scanned');
            self::assertSame(
                self::CENSUS_BLOCKS,
                $report->blocks,
                'corpus census drift: the docblock and this pin assert the planted full-posture block count'
            );
            self::assertSame(
                self::CENSUS_CLUSTERS,
                count($report->clusters),
                'corpus census drift: the full-posture cluster count the rates are measured on has moved — '
                    . 're-measure deliberately and update the docblock with this pin'
            );
            self::assertSame(0, $report->parseErrors, 'corpus files must parse cleanly');

            $reported = self::toReported($report);
            $score    = (new BenchmarkScoreCalculator())->score($reported, $groundTruth);

            // Rates must be REAL: both denominators non-zero, every report
            // accounted for as TP or FP, every family as detected or missed.
            self::assertNotEmpty($reported, 'phpdup reported zero clusters on planted clone families');
            self::assertCount(5, $groundTruth);
            self::assertGreaterThanOrEqual(self::RECALL_FLOOR, $score['recall'], sprintf(
                'family recall %.2f (%d/%d detected, %d missed) below floor %.2f — detection regression; '
                    . 'over five families this floor is zero-tolerance (one miss scores 0.80)',
                $score['recall'],
                count($groundTruth) - $score['fn'],
                count($groundTruth),
                $score['fn'],
                self::RECALL_FLOOR
            ));
            self::assertGreaterThanOrEqual(self::PRECISION_FLOOR, $score['precision'], sprintf(
                'precision %.2f (%d/%d clusters explainable) below floor %.2f — false-positive regression',
                $score['precision'],
                $score['tp'],
                count($reported),
                self::PRECISION_FLOOR
            ));
            self::assertGreaterThanOrEqual(self::F1_FLOOR, $score['f1'], sprintf(
                'F1 %.2f below floor %.2f (P %.2f / R %.2f)',
                $score['f1'],
                self::F1_FLOOR,
                $score['precision'],
                $score['recall']
            ));
        } finally {
            self::removeDir($dir);
        }
    }

    /**
     * Tier-labelled rates (once-068 / E-98): the reordered `settle`
     * family is invisible to the exact hash tier and reachable only
     * once the near tiers are unmasked — the assertion pair below is
     * what stops the aggregate detection rate from silently certifying
     * hash equality alone.
     */
    public function testNearTierCarriesTheReorderedFamily(): void
    {
        $dir = self::tempDir();
        try {
            self::plantSyntheticCorpus($dir);
            $manifest = json_decode((string)file_get_contents($dir . '/.ground-truth.json'), true);
            self::assertIsArray($manifest);
            /** @var list<list<array{file:string,start:int,end:int}>> $clusters */
            $clusters = $manifest['clusters'];
            self::assertCount(self::NEAR_FAMILY_INDEX + 1, $clusters);

            // The near family is the one the planter appended, and it
            // is the settle family — pin the identity, not just the slot.
            foreach ($clusters[self::NEAR_FAMILY_INDEX] as $member) {
                self::assertStringStartsWith('settle_', basename((string)$member['file']));
            }
            $gtNearFamilies  = self::toGroundTruth([$clusters[self::NEAR_FAMILY_INDEX]]);
            $gtExactFamilies = self::toGroundTruth(array_slice($clusters, 0, self::NEAR_FAMILY_INDEX));
            $calc            = new BenchmarkScoreCalculator();

            // Exact tier (hash buckets only): the identifier-suffix
            // families are still recovered, the reordered one is not.
            $exactReport = self::analyze($dir, exactOnly: true);
            $exactRate   = $calc->score(self::toReported($exactReport), $gtNearFamilies);
            self::assertSame(
                0.0,
                $exactRate['recall'],
                'exact tier (ClusterStage exactOnly=true) must NOT detect the reordered family — members '
                    . 'differ in normalized structure by construction; a non-zero rate here means the exact '
                    . 'tier grew the near tier\'s teeth and the per-tier labels are stale'
            );
            $exactOnExact = $calc->score(self::toReported($exactReport), $gtExactFamilies);
            self::assertGreaterThanOrEqual(self::RECALL_FLOOR, $exactOnExact['recall'], sprintf(
                'exact tier rates (%.2f of the four identifier-suffix families) — tier label: exactOnly',
                $exactOnExact['recall']
            ));

            // Full posture (near tiers unmasked): the reordered family
            // must now be recovered.
            $fullReport = self::analyze($dir, exactOnly: false);
            $fullRate   = $calc->score(self::toReported($fullReport), $gtNearFamilies);
            self::assertSame(
                1.0,
                $fullRate['recall'],
                sprintf(
                    'near tier unmasked must detect the reordered family (got recall %.2f) — if the near '
                        . 'tiers stopped pairing it, the per-tier honesty pin (once-068) reddens by design',
                    $fullRate['recall']
                )
            );
        } finally {
            self::removeDir($dir);
        }
    }

    /**
     * @param list<list<array{file:string,start:int,end:int}>> $families
     * @return list<list<array{file:string,start:int,end:int}>>
     */
    private static function toGroundTruth(array $families): array
    {
        return array_map(
            static fn(array $family): array => array_map(
                static fn(array $m): array => [
                    'file'  => basename((string)$m['file']),
                    'start' => (int)$m['start'],
                    'end'   => (int)$m['end'],
                ],
                $family
            ),
            $families
        );
    }

    /** @return list<list<array{file:string,start:int,end:int}>> */
    private static function toReported(Report $report): array
    {
        return array_map(
            static fn($cluster): array => array_map(
                static fn($block): array => [
                    'file'  => basename($block->file),
                    'start' => $block->range->start,
                    'end'   => $block->range->end,
                ],
                $cluster->members
            ),
            $report->clusters
        );
    }

    /** Import the bench planter/pin helpers without running materialization. */
    private static function corporaLib(): void
    {
        if (!defined('PHPDUP_CORPORA_LIB')) {
            define('PHPDUP_CORPORA_LIB', true);
        }
        require_once self::repoPath('bench/corpora.php');
    }

    private static function plantSyntheticCorpus(string $dir): void
    {
        self::corporaLib();
        ob_start();
        try {
            generateSynthetic($dir);
        } finally {
            ob_end_clean();
        }
    }

    private static function repoPath(string $rel): string
    {
        return dirname(__DIR__, 2) . '/' . $rel;
    }

    private static function tempDir(): string
    {
        return sys_get_temp_dir() . '/phpdup-s86-fuzz-' . getmypid() . '-' . substr(hash('sha256', uniqid('', true)), 0, 10);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($dir . '/' . $entry);
        }
        @rmdir($dir);
    }

    private static function analyze(string $dir, bool $exactOnly = false): Report
    {
        $config = new Config(
            paths: [$dir],
            exclude: Config::defaults([])->exclude,
            minBlockSize: 4,
            minClusterImpact: 0,
            maxDocumentFrequency: 0.5,
            lazyAst: false,
        );
        $state = new PipelineState($config);
        $out   = new NullOutput();
        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: false))->run($state, $out);
        (new ClusterStage(exactOnly: $exactOnly, useClusterCache: false))->run($state, $out);
        (new RefactorStage(useCache: false))->run($state, $out);
        return new Report(
            files: count($state->files),
            blocks: count($state->blocks),
            parseErrors: $state->parseErrors,
            clusters: (new Ranker(0))->rank($state->clusters),
            config: $config,
        );
    }
}
