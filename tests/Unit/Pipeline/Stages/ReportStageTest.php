<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Cli\Pager;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ReportStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Refactor\HoleCoverage;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\ReportWriteException;
use Phpdup\Reporting\WritesReportFile;
use PhpParser\Node;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

final class ReportStageTest extends TestCase
{
    /**
     * E-12 (php-dup-finder-once-087): the old pin here asserted NULL —
     * ReportStage short-circuited on a zero-files state, so a report was
     * never built and demanded sinks went unwritten. That withheld-report
     * shape WAS the defect. A zero-files run now answers honestly with a
     * zero-shaped Report (empty clusters, zero counters) so the report
     * surface — CLI verdict, --json/--html sinks — always exists.
     */
    public function testEmptyStateProducesHonestEmptyReport(): void
    {
        $state = new PipelineState(Config::defaults([__DIR__]));

        (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

        $this->assertNotNull($state->report, 'a zero-file run must render the empty report, not withhold it');
        $this->assertCount(0, $state->report->clusters);
        $this->assertSame(0, $state->report->files);
        $this->assertSame(0, $state->report->blocks);
    }

    /**
     * Item 4.3 wiring: ReportStage runs the DeclaredTwinAnalyzer over
     * the block index, lands the claim-vs-reality table on the Report
     * (JSON top-level `declared_twins`), and stamps drifted claimant
     * clusters with the warning Finding.
     */
    public function testReportStageRunsDeclaredTwinPassAndReportsDrift(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-stage-twin-' . uniqid();
        mkdir($tmp . '/cache', 0o775, true);
        try {
            file_put_contents($tmp . '/a.php', "<?php\nfunction shared_a(): int\n{\n    \$x = 1;\n    \$y = 2;\n    \$z = 3;\n    return \$x + \$y + \$z;\n}\n");
            file_put_contents($tmp . '/b.php', "<?php\n/**\n * Mirror of a.php - keep in sync.\n */\nfunction drifted_b(): string\n{\n    \$a = 'completely';\n    \$b = 'different';\n    \$c = 'body';\n    return \$a . \$b . \$c . strrev('no-overlap');\n}\n");

            $config = new Config(
                paths: [$tmp],
                exclude: [],
                minBlockSize: 1,
                cacheDir: $tmp . '/cache',
            );
            $state = new PipelineState($config);
            $out   = new NullOutput();
            (new ScanningStage())->run($state, $out);
            (new PreprocessStage(useCache: false))->run($state, $out);
            (new ClusterStage(exactOnly: false, useClusterCache: false))->run($state, $out);
            $this->assertNotNull($state->index, 'ClusterStage leaves the index the twin pass measures');

            (new ReportStage(limit: 50, showStats: false))->run($state, $out);

            $this->assertNotNull($state->report);
            $rows = $state->report->declaredTwins;
            $this->assertNotEmpty($rows, 'the Mirror-of claim must reach the report through the stage');
            $verdicts = array_column($rows, 'verdict');
            $this->assertContains('drifted', $verdicts,
                "b.php's body no longer resembles a.php — the FALSE claim must be flagged");

            $decoded = (new JsonReporter())->build($state->report);
            $this->assertSame($rows, $decoded['declared_twins'],
                'the JSON top-level declared_twins key rides the stage-built report');
        } finally {
            @unlink($tmp . '/a.php');
            @unlink($tmp . '/b.php');
            foreach (glob($tmp . '/cache/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($tmp . '/cache');
            @rmdir($tmp);
        }
    }

    public function testFullPipelineProducesReportAndCliOutput(): void
    {
        $jsonFile = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        try {
            $config = new Config(
                paths: [__DIR__ . '/../../../Fixtures/sql'],
                exclude: Config::defaults([])->exclude,
                jsonReportFile: $jsonFile,
                lazyAst: false,
            );
            $state  = new PipelineState($config);
            $output = new BufferedOutput();

            (new ScanningStage())->run($state, $output);
            (new PreprocessStage(useCache: false))->run($state, $output);
            (new ClusterStage(exactOnly: true))->run($state, $output);
            (new RefactorStage(useCache: false))->run($state, $output);
            (new ReportStage(limit: 50, showStats: false))->run($state, $output);

            $this->assertNotNull($state->report, 'ReportStage should populate $state->report');
            $this->assertFileExists($jsonFile);
            $decoded = json_decode((string)file_get_contents($jsonFile), true);
            $this->assertIsArray($decoded);
            $this->assertArrayHasKey('clusters', $decoded);

            $rendered = $output->fetch();
            $this->assertStringContainsString('phpdup', $rendered);
        } finally {
            @unlink($jsonFile);
        }
    }

    public function testReportsName(): void
    {
        $this->assertSame(
            Stage::Reporting,
            (new ReportStage(limit: 50, showStats: false))->name(),
        );
    }

    /**
     * shell-S40 (php-dup-finder-shell-051): a zero-cluster run over a cache
     * dir that does not exist yet records nothing and is unchanged, so
     * writeClusterIdCache must neither create the dir nor write an empty
     * clusters.list. Hand-driven single-stage state (files, no blocks, no
     * clusters) isolates the report-stage leg: PreprocessStage mints
     * parser caches in the same dir regardless, which is outside this step.
     */
    public function testZeroClusterRunCreatesNoCacheDirAndNoClusterList(): void
    {
        $cacheDir = sys_get_temp_dir() . '/phpdup_s40_zero_' . uniqid() . '/cache';
        try {
            $state = $this->zeroClusterState($cacheDir);

            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            $this->assertNotNull($state->report, 'the zero-cluster run still builds a report');
            $this->assertSame([], $state->report->clusters);
            $this->assertDirectoryDoesNotExist($cacheDir, 'a zero-cluster run must not mint the cache dir');
            $this->assertFileDoesNotExist($cacheDir . '/clusters.list');
        } finally {
            foreach (glob($cacheDir . '/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($cacheDir);
            @rmdir(dirname($cacheDir));
        }
    }

    /**
     * shell-S40: "stale ids age out automatically" survives the content-skip —
     * a zero-cluster run over an existing NON-empty list is a content change
     * and must land as a truncate (not be silently skipped).
     */
    public function testZeroClusterRunAgesOutStaleClusterList(): void
    {
        $base     = sys_get_temp_dir() . '/phpdup_s40_stale_' . uniqid();
        $cacheDir = $base . '/cache';
        mkdir($cacheDir, 0o775, true);
        try {
            file_put_contents($cacheDir . '/clusters.list', "STALE-OLD-ID\n");
            $state = $this->zeroClusterState($cacheDir);

            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            $this->assertNotNull($state->report);
            $this->assertSame([], $state->report->clusters);
            $this->assertFileExists($cacheDir . '/clusters.list', 'the stale list is refreshed, not left dangling');
            $this->assertSame('', (string) file_get_contents($cacheDir . '/clusters.list'), 'aged out to empty');
        } finally {
            foreach (glob($cacheDir . '/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($cacheDir);
            @rmdir($base);
        }
    }

    /**
     * Files present, nothing comparable: the report path runs to the end
     * with zero clusters (the 0.6 "all skipped still reports" posture),
     * so the cluster-id cache leg is exercised without any earlier stage
     * touching the cache dir.
     */
    private function zeroClusterState(string $cacheDir): PipelineState
    {
        $config = new Config(
            paths:    [sys_get_temp_dir()],
            exclude:  [],
            cacheDir: $cacheDir,
        );
        $state = new PipelineState($config);
        $state->files = [sys_get_temp_dir() . '/phpdup-s40-noop.php'];
        return $state;
    }

    /**
     * shell-S40: an identical id list must not be rewritten. The list file
     * gets a future mtime after the first run; an unchanged second run that
     * still called file_put_contents would stamp mtime back to "now" — the
     * surviving future stamp is the content-skip proof.
     */
    public function testIdenticalClusterListIsContentSkipped(): void
    {
        $cacheDir = sys_get_temp_dir() . '/phpdup_s40_list_' . uniqid();
        mkdir($cacheDir, 0o775, true);
        try {
            $state = $this->runPipelineToReport(
                __DIR__ . '/../../../Fixtures/sql',
                $cacheDir,
                Config::defaults([])->exclude,
                exactOnly: true,
            );
            $this->assertNotCount(0, $state->report->clusters, 'sql fixture yields clusters to cache');

            $listPath = $cacheDir . '/clusters.list';
            $this->assertFileExists($listPath, 'a non-zero id list is recorded');
            $first = (string) file_get_contents($listPath);
            touch($listPath, time() + 30);

            // Same state, same ranked clusters → byte-identical payload.
            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            $this->assertSame($first, (string) file_get_contents($listPath), 'content unchanged');
            $this->assertGreaterThan(
                time() + 5,
                (int) filemtime($listPath),
                'identical payload must skip the rewrite (future stamp survives)',
            );
        } finally {
            foreach (glob($cacheDir . '/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($cacheDir);
        }
    }

    /**
     * once-S37 (php-dup-finder-once-061): the clusters.list refresh leg
     * rides the loud WritesReportFile venue. Uncreatable cache dir — its
     * name is held by a regular file, so mkdir can never succeed, for
     * root or anyone else — must surface as a named refusal instead of
     * a run that prints its verdict over a side-list that was never
     * written. The historic @-suppressed pair returned quietly here.
     */
    public function testClusterIdCacheUncreatableDirSurfacesInsteadOfFalseSuccess(): void
    {
        $base     = sys_get_temp_dir() . '/phpdup_s37_file_' . uniqid();
        $cacheDir = $base . '/cache';
        try {
            $state = $this->runPipelineToReport(
                __DIR__ . '/../../../Fixtures/sql',
                $cacheDir,
                Config::defaults([])->exclude,
                exactOnly: true,
            );
            $this->assertFileExists($cacheDir . '/clusters.list', 'precondition: ids are recorded');

            // Hostile disk shape: swap the cache dir for a plain file.
            @unlink($cacheDir . '/clusters.list');
            @rmdir($cacheDir);
            file_put_contents($cacheDir, 'a file wearing the cache dir name');

            try {
                (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());
                $this->fail('a refused cache dir must surface, not pass for a written list');
            } catch (ReportWriteException $failure) {
                $this->assertStringContainsString($cacheDir, $failure->getMessage());
                $this->assertStringContainsString('creating directory', $failure->getMessage());
            }
        } finally {
            // Clear either shape of the trap: dir-with-list (pre-swap) or plain file (post-swap).
            foreach (glob($cacheDir . '/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($cacheDir);
            @unlink($cacheDir);
            @rmdir($base);
        }
    }

    /**
     * once-S37, the DAC shape: an existing stale clusters.list that cannot
     * be opened for writing (0400 under a writable dir) must throw through
     * the venue's byte accounting — the "unwritable target surfaces the
     * failure instead of a false success" acceptance pin. Skipped for root
     * (root bypasses DAC), the posture WritesReportFileTest already keeps.
     */
    public function testClusterIdCacheUnwritableListFileSurfacesFailure(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-0400 list stays writable');
        }
        $base     = sys_get_temp_dir() . '/phpdup_s37_ro_' . uniqid();
        $cacheDir = $base . '/cache';
        $listPath = $cacheDir . '/clusters.list';
        try {
            $state = $this->runPipelineToReport(
                __DIR__ . '/../../../Fixtures/sql',
                $cacheDir,
                Config::defaults([])->exclude,
                exactOnly: true,
            );
            $this->assertFileExists($listPath, 'precondition: ids are recorded');

            // Stale the bytes (the rewrite must be attempted), then refuse it.
            file_put_contents($listPath, "STALE-OLD-ID\n");
            chmod($listPath, 0o400);

            try {
                (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());
                $this->fail('an unwritable clusters.list must surface, not pass for a written list');
            } catch (ReportWriteException $failure) {
                $this->assertStringContainsString($listPath, $failure->getMessage());
                $this->assertStringContainsString('Permission denied', $failure->getMessage());
            }
        } finally {
            @chmod($listPath, 0o600);
            foreach (glob($cacheDir . '/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($cacheDir);
            @rmdir($base);
        }
    }

    /**
     * once-S37 acceptance grep-ban pinned as a test: no @-suppressed
     * file write survives anywhere on the report surface (pipeline stages
     * + reporters), and ReportStage composes the one venue that replaces
     * them. Read probes stay outside the ban on purpose: the swallowed-
     * success class this step kills lives in the write leg.
     */
    public function testNoSuppressedFileWritesSurviveOnTheReportSurface(): void
    {
        $this->assertContains(WritesReportFile::class, class_uses(ReportStage::class));

        $root      = dirname(__DIR__, 4);
        $needle    = '@' . 'file_put_contents';
        $offenders = [];
        foreach ([$root . '/src/Pipeline/Stages', $root . '/src/Reporting'] as $dir) {
            $walker = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            );
            /** @var \SplFileInfo $file */
            foreach ($walker as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                $this->assertIsString($source);
                if (str_contains($source, $needle)) {
                    $offenders[] = $file->getPathname();
                }
            }
        }
        $this->assertSame(
            [],
            $offenders,
            'report-surface writes must route through the WritesReportFile venue (once-S37)',
        );
    }

    /**
     * Drives Scanning→Preprocess→Cluster→Report over $scanDir with an explicit
     * cache dir, mirroring how the real pipeline reaches the cluster-id cache.
     */
    private function runPipelineToReport(
        string $scanDir,
        string $cacheDir,
        ?array $exclude = [],
        bool $exactOnly = false,
    ): PipelineState {
        $config = new Config(
            paths: [$scanDir],
            exclude: $exclude ?? Config::defaults([])->exclude,
            minBlockSize: 1,
            minClusterImpact: 5, // E3 6.2 re-baseline: impact is removable LINES; the 20-line default would empty these small synthetic kits
            cacheDir: $cacheDir,
            lazyAst: false,
        );
        $state  = new PipelineState($config);
        $output = new NullOutput();

        (new ScanningStage())->run($state, $output);
        (new PreprocessStage(useCache: false))->run($state, $output);
        (new ClusterStage(exactOnly: $exactOnly, useClusterCache: false))->run($state, $output);
        (new RefactorStage(useCache: false))->run($state, $output);
        (new ReportStage(limit: 50, showStats: false))->run($state, $output);

        return $state;
    }

    /**
     * 0.6 masking kill: the old guard `if (!$state->blocks) return;` meant
     * an all-skipped corpus (files scanned, zero comparable blocks) never
     * constructed a Report, never rendered a verdict and never wrote the
     * --json file at all. Any scanned file must now reach the full
     * reporting surface, with the buckets labelled.
     */
    public function testAllSkippedCorpusStillProducesReportAndJson(): void
    {
        $jsonFile = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        $tmpDir   = sys_get_temp_dir() . '/phpdup_skips_' . uniqid();
        mkdir($tmpDir, 0o775, true);
        try {
            file_put_contents($tmpDir . '/x.php', "<?php\n// parses, extracts nothing\n");
            file_put_contents($tmpDir . '/y.php', "<?php\n\n");
            $config = new Config(
                paths: [$tmpDir],
                exclude: [],
                minBlockSize: 1,
                jsonReportFile: $jsonFile,
                lazyAst: false,
            );
            $state  = new PipelineState($config);
            $output = new BufferedOutput();

            (new ScanningStage())->run($state, $output);
            (new PreprocessStage(useCache: false))->run($state, $output);
            (new ClusterStage(exactOnly: true))->run($state, $output);
            (new RefactorStage(useCache: false))->run($state, $output);
            (new ReportStage(limit: 50, showStats: false))->run($state, $output);

            $this->assertNotNull($state->report, 'zero blocks must no longer short-circuit reporting');
            $this->assertSame(2, $state->report->skippedFiles);
            $this->assertSame(0, $state->report->processedFiles);
            $this->assertSame(2, $state->report->files);

            $this->assertFileExists($jsonFile, '--json must be written even when nothing is comparable');
            $decoded = json_decode((string) file_get_contents($jsonFile), true);
            $this->assertIsArray($decoded);
            $this->assertSame(2, $decoded['summary']['files_without_blocks']);
            $this->assertSame(0, $decoded['summary']['files_processed']);
            $this->assertSame(0, $decoded['summary']['clusters']);

            $rendered = $output->fetch();
            $this->assertStringContainsString(
                'nothing comparable',
                $rendered,
                'a bare "clean." verdict was a lie by omission when files never entered the comparison',
            );
            $this->assertStringContainsString('files  2 scanned · 0 reused · 0 processed · 2 no blocks', $rendered);
        } finally {
            @unlink($jsonFile);
            @unlink($tmpDir . '/x.php');
            @unlink($tmpDir . '/y.php');
            @rmdir($tmpDir);
        }
    }

    /**
     * shell-S18 (php-dup-finder-shell-019): the `?ProgressListener` seam is
     * the five-stage convention (.claude/rules/pipeline-stages.md:12) —
     * every stage accepts a nullable `listener` constructor parameter that
     * defaults to null and settles into a NullProgressListener. ReportStage
     * was the lone deviation; this pin holds the shape for ALL five stages
     * — signature, both fallback postures, and verbatim retention of a
     * passed listener — so any stage that drops or mis-types the seam fails
     * loudly here instead of drifting silently again.
     */
    public function testProgressListenerSeamIsUniformAcrossAllFiveStages(): void
    {
        // Construction-only recipes (nothing runs a pipeline); $extra rides
        // named args, string keys resolving to parameter names on PHP 8.1.
        $construct = [
            ScanningStage::class   => static fn (array $extra) => new ScanningStage(...$extra),
            PreprocessStage::class => static fn (array $extra) => new PreprocessStage(...($extra + ['useCache' => false])),
            ClusterStage::class    => static fn (array $extra) => new ClusterStage(...($extra + ['exactOnly' => false])),
            RefactorStage::class   => static fn (array $extra) => new RefactorStage(...($extra + ['useCache' => false])),
            ReportStage::class     => static fn (array $extra) => new ReportStage(...($extra + ['limit' => 50, 'showStats' => false])),
        ];

        foreach ($construct as $class => $make) {
            $listenerParam = null;
            foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $param) {
                if ($param->getName() === 'listener') {
                    $listenerParam = $param;
                }
            }

            $this->assertNotNull(
                $listenerParam,
                $class . ' must accept a ?ProgressListener $listener constructor seam (pipeline-stages rule:12)',
            );
            $type = $listenerParam->getType();
            $this->assertInstanceOf(\ReflectionNamedType::class, $type, $class . ': listener seam must be a named type');
            $this->assertTrue($type->allowsNull(), $class . ': the listener seam must be nullable');
            $this->assertSame(ProgressListener::class, $type->getName(), $class . ': the listener seam must be typed ProgressListener');
            $this->assertTrue(
                $listenerParam->isDefaultValueAvailable() && $listenerParam->getDefaultValue() === null,
                $class . ': listener must default to null',
            );

            // Fallback posture: implicit omission AND an explicit null must
            // both settle to NullProgressListener inside the instance.
            $property = new \ReflectionProperty($class, 'listener');
            foreach (['omitted' => $make([]), 'explicit null' => $make(['listener' => null])] as $label => $stage) {
                $this->assertInstanceOf(
                    NullProgressListener::class,
                    $property->getValue($stage),
                    $class . ": a {$label} listener must fall back to NullProgressListener",
                );
            }

            // A passed listener rides the seam verbatim — stored, not dropped.
            $spy = $this->createMock(ProgressListener::class);
            $this->assertSame(
                $spy,
                $property->getValue($make(['listener' => $spy])),
                $class . ': a passed listener must be retained on the instance',
            );
        }
    }

    // ── shell-S49 (PERF-OP-X02): controlled re-load for the analyzers ─────

    /**
     * The refactor seam detaches non-final members' ASTs; the architectural
     * analyzers (SolidAnalyzer reads $m->ast) must still see the attached
     * set — served by ReportStage's BlockAstLoader re-load leg — and the
     * release must be handed back afterwards.
     *
     * The corpus is shaped so the re-load leg is LOAD-BEARING (r1 M-1):
     *  - the carrier cluster is a NEAR-DUP pair under DEFAULT clustering
     *    (ClusterStage exactOnly:false): the retained template body is
     *    persistence-only ($db->insert, the SRP scan's PERSIST verb) while
     *    the released twin adds one side-effect call ($mailer->notify) —
     *    identical bodies would leave the attached template carrying the
     *    mixed-concerns evidence by itself, the exact vacuity M-1 named;
     *  - the medoid is pinned to the clean template BEFORE the report so
     *    the mixed body is provably the released (ledger, null pre-report)
     *    member — the sole evidence carrier;
     *  - five verb-free filler families size the release ledger to exactly
     *    8: the re-load loop pumps every 8 resolves, and the injectable
     *    pumpClock (the once-S72 seam) makes the pump after the 8th resolve
     *    fire deterministically — the mid-window attach census (every
     *    ledger member instanceof Node, analyzers not yet drained) rides
     *    that yield without touching any production seam.
     *  - the second run over the SAME corpus without RefactorStage pins
     *    that the re-load is a transparent re-serve, not a new evidence
     *    source (presence parity; the dip/tag evidence legitimately needs
     *    the refactor enrichment and is not comparable here).
     * Removing the resolve() leg reddens BOTH the presence assert (the
     * analyzers then never see the mixed body) and the mid-window census.
     */
    public function testAnalyzersSeeReleasedMembersReloadedThroughTheLoader(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-s49-' . uniqid();
        mkdir($tmp . '/cache', 0o775, true);
        try {
            $wrap = static fn(string $inner): string =>
                "<?php\nfunction process(\$x)\n{\n    \$total = 0;\n" . $inner . "    \$db->insert(\$x);\n    return \$total;\n}\n";
            $carrierStem = '';
            for ($i = 1; $i <= 10; $i++) {
                $carrierStem .= '    $col' . $i . ' = $db->fetchCol' . $i . '($x);' . "\n";
            }
            // The carrier pair: the ONLY mixed-concerns body in the corpus
            // is the twin (notify), and it is the member the seam releases.
            file_put_contents($tmp . '/aa_clean.php', $wrap($carrierStem));
            file_put_contents($tmp . '/ab_mixed.php', $wrap($carrierStem . '    $mailer->notify($x);' . "\n"));
            // Verb-free fillers, one structural shape per family so only
            // within-family grams stay rare (df 2-3) and the exact/near-dup
            // lanes mint exactly five more clusters; 1+2+2+1+1+1 = 8 released.
            $dimFetch = '    $z1 = $bag[1];' . "\n" . '    $z2 = $bag[2];' . "\n";
            $ternary  = '    $z1 = $x ? 1 : 2;' . "\n" . '    $z2 = $x ? 3 : 4;' . "\n";
            $coalesce = '    $flag1 ??= true;' . "\n" . '    $flag2 ??= false;' . "\n";
            $listAssign = '    [$p1, $q1] = $pair1;' . "\n" . '    [$p2, $q2] = $pair2;' . "\n";
            $unsetPair  = '    unset($gone1);' . "\n" . '    unset($gone2);' . "\n";
            foreach ([
                'ba' => $dimFetch, 'bb' => $dimFetch, 'bc' => $dimFetch,
                'ca' => $ternary,  'cb' => $ternary,  'cc' => $ternary,
                'da' => $coalesce, 'db' => $coalesce,
                'ea' => $listAssign, 'eb' => $listAssign,
                'fa' => $unsetPair,  'fb' => $unsetPair,
            ] as $name => $inner) {
                file_put_contents($tmp . '/' . $name . '.php', $wrap($inner));
            }

            $mkState = static fn(): PipelineState => new PipelineState(new Config(
                paths: [$tmp],
                exclude: [],
                minBlockSize: 1,
                minClusterImpact: 1,
                lazyAst: false,
                cacheDir: $tmp . '/cache',
            ));
            $out = new NullOutput();

            // Run 1: full chain through the release seam.
            $a = $mkState();
            (new ScanningStage())->run($a, $out);
            (new PreprocessStage(useCache: false))->run($a, $out);
            (new ClusterStage(exactOnly: false, useClusterCache: false))->run($a, $out);

            // Locate the carrier cluster: the near-dup pair the clean
            // template clustered into under DEFAULT thresholds.
            $carrierCluster = null;
            $template       = null;
            foreach ($a->clusters as $cluster) {
                foreach ($cluster->members as $member) {
                    if (basename($member->file) === 'aa_clean.php') {
                        $carrierCluster = $cluster;
                        $template       = $member;
                    }
                }
            }
            $this->assertNotNull($template, 'the persistence-only template must cluster near-dup with the mixed twin under default thresholds');
            $this->assertCount(2, $carrierCluster->members, 'the carrier cluster is the pair — no filler may bleed in');
            $carrier = null;
            foreach ($carrierCluster->members as $member) {
                if ($member !== $template) {
                    $carrier = $member;
                }
            }
            $this->assertSame('ab_mixed.php', basename((string) $carrier->file), 'the near-dup counterpart is the side-effect body');

            // Direction pin (r1 M-1b): BEFORE the report, the retained
            // template is the clean member, so the mixed body is released.
            $carrierCluster->medoidId = $template->id;
            $this->assertSame($template, HoleCoverage::canonicalTemplate($carrierCluster),
                'the medoid pin keeps the persistence-only template — the SRP carrier sits on the released side');

            (new RefactorStage(useCache: false))->run($a, $out);

            $released = RefactorStage::releaseLedger();
            $this->assertCount(8, $released, 'the corpus sizes the release ledger to the re-load pump (a yield every 8 resolves)');
            $this->assertContains($carrier, $released, 'the sole SRP evidence carrier is a released member');
            $this->assertNotContains($template, $released, 'the retained template never enters the ledger');
            foreach ($released as $block) {
                $this->assertNull($block->ast, 'released into the window before the report runs');
            }

            // Mid-window belt (r1 M-1e): drive the generator with the
            // once-S72 pump-clock seam so the re-load leg's every-8-resolves
            // pump fires; at that yield every ledger member must be an
            // attached Node while no cluster has drained findings yet — the
            // re-serve is observed strictly BEFORE the analyzers run.
            $clock = 0.0;
            $stage = new ReportStage(
                limit: 50,
                showStats: false,
                pumpClock: static function () use (&$clock): float { return $clock += 0.1; },
            );
            $servedBeforeDrain = false;
            foreach ($stage->iter($a, $out) as $_) {
                $allAttached = true;
                foreach ($released as $block) {
                    if (!$block->ast instanceof Node) {
                        $allAttached = false;
                        break;
                    }
                }
                $drained = false;
                foreach ($a->clusters as $cluster) {
                    if ($cluster->architecturalFindings !== []) {
                        $drained = true;
                        break;
                    }
                }
                $servedBeforeDrain = $servedBeforeDrain || ($allAttached && !$drained);
            }
            $this->assertSame(['srp-mixed-concerns'], $this->srpCodes($a),
                'SolidAnalyzer finds the mixed concerns ONLY through the re-served carrier: the released body is the sole side-effect member, the attached template is persistence-only — removing the resolve() leg reddens this');

            $this->assertTrue($servedBeforeDrain,
                'at a re-load-window pump every ledger member was re-attached and the analyzers had not drained yet');

            foreach ($released as $block) {
                $this->assertNull($block->ast, 'the release is handed back after the analyzers — the report tail runs detached');
            }
            foreach ($a->clusters as $cluster) {
                $final = HoleCoverage::canonicalTemplate($cluster);
                $this->assertNotNull($final);
                $this->assertNotNull($final->ast, 'the final member stays attached through the whole report');
            }

            // Run 2: the SAME corpus with no RefactorStage — members reach
            // the analyzers attached the classic way (the stale run-1 ledger
            // holds other objects, so the re-load leg has nothing to serve).
            $b = $mkState();
            (new ScanningStage())->run($b, $out);
            (new PreprocessStage(useCache: false))->run($b, $out);
            (new ClusterStage(exactOnly: false, useClusterCache: false))->run($b, $out);
            (new ReportStage(limit: 50, showStats: false))->run($b, $out);

            $this->assertSame($this->srpCodes($b), $this->srpCodes($a),
                'the re-load does not mint or drop any SRP finding versus the never-released posture');
        } finally {
            foreach (glob($tmp . '/*.php') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($tmp . '/cache/*') ?: [] as $c) {
                @unlink($c);
            }
            @rmdir($tmp . '/cache');
            @rmdir($tmp);
        }
    }

    /**
     * E-01 (php-dup-finder-once-018) — the console formatter runs on the
     * report body EXACTLY ONCE, at the emitter. The buffered paged payload
     * used to be re-written through the formatter a second time (both the
     * unpaged direct write and Pager::send's degradation legs), so planted
     * `<fg=red>` / `<href=` literals inside scanned identifiers were either
     * parsed as markup (SGR/OSC-8 bytes at the sink) or threw. This belt
     * drives a REAL render through every paged posture: the MODE_NEVER
     * inline render is the one-pass reference, and the reference must be
     * REPRODUCED byte-for-byte through the buffer + raw re-write legs (the
     * MODE_AUTO unpaged write and the MODE_ALWAYS Pager degradation),
     * while planted markup in a real scanned filename stays literal text.
     *
     * The fixture carries the markup in scanned member file names — the
     * exact finding's "planted `<fg=red>` payloads in scanned identifiers"
     * venue: those bytes reach the console only through the emitter's
     * scrub-then-format law, so a second pass is what makes them live.
     *
     * @dataProvider pagedPostureProvider
     */
    public function testFormatterRunsOnceOnPagedReportOutput(string $mode): void
    {
        $dir = $this->plantedCloneKit();
        // $PAGER is pinned to a command that records its stdin, so even a
        // 'always' run on a live terminal never touches an interactive
        // pager: the recording (or the no-TTY degradation) is the payload.
        $marker = $dir . '/pager-received.bin';
        $previousPager = getenv('PAGER');
        // The recorded code uses ONLY double quotes: Pager::parseCommand
        // treats `'\''`-style shell escapes as literal quote toggles, so a
        // single quote inside the -r payload would shred the argv token
        // (same discipline as PagerTest::pagerCmd).
        putenv('PAGER=' . PHP_BINARY . ' -r ' . escapeshellarg(
            'file_put_contents("' . $marker . '", stream_get_contents(STDIN));'
        ));

        try {
            $reference = $this->renderPlantedKit(Pager::MODE_NEVER, $dir);
            $this->assertStringContainsString(
                'planted<fg=red>clone.php',
                $reference,
                'premise: the scanned filename with planted markup is IN the rendered body',
            );
            $this->assertStringNotContainsString("\x1b", $reference, 'the one-pass render carries no escape bytes (plain-posture emitter)');

            $body = $this->renderPlantedKit($mode, $dir, $marker);

            if ($this->stdoutIsTty() && is_file($marker)) {
                // The live-terminal leg: Pager::send spawned the recording
                // pager, so the payload left the process through the child
                // — the file it received IS the delivered body.
                $body = (string) file_get_contents($marker);
            }

            $this->assertSame(
                $reference,
                $body,
                "the {$mode} report body must be byte-identical to the MODE_NEVER render — a second formatter pass would "
                . 'have eaten the planted <fg=red>/<href> literals as markup (throw or SGR/OSC-8 bytes)',
            );
            $this->assertStringContainsString('planted<href=shell-035-x>clone.php', $body, 'planted href markup survives as literal text');
            $this->assertStringNotContainsString("\x1b", $body, 'no SGR/OSC-8 bytes may ride the paged path');
        } finally {
            if ($previousPager === false) {
                putenv('PAGER');
            } else {
                putenv('PAGER=' . $previousPager);
            }
            $this->removeDir($dir);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function pagedPostureProvider(): array
    {
        return [
            'auto (buffered, unpaged write leg)'     => [Pager::MODE_AUTO],
            'always (Pager degradation / spawn leg)' => [Pager::MODE_ALWAYS],
        ];
    }

    /**
     * Renders the planted-markup clone kit through the whole pipeline with
     * the pager pinned to $mode. A ConsoleOutputInterface sink is required
     * for the paged branch (once-S06 seam); the paired error stream keeps
     * any degradation disclosures off the captured body.
     */
    private function renderPlantedKit(string $mode, string $dir, string $marker = ''): string
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            minBlockSize: 1,
            minClusterImpact: 1,
            cacheDir: $dir . '/cache',
            lazyAst: false,
        );
        $state = new PipelineState($config);

        $out = new class extends BufferedOutput implements \Symfony\Component\Console\Output\ConsoleOutputInterface {
            public ?\Symfony\Component\Console\Output\OutputInterface $errorSide = null;

            public function __construct()
            {
                $this->errorSide = new BufferedOutput();
                parent::__construct();
            }

            public function getErrorOutput(): \Symfony\Component\Console\Output\OutputInterface
            {
                return $this->errorSide ?? new BufferedOutput();
            }

            public function setErrorOutput(\Symfony\Component\Console\Output\OutputInterface $error): void
            {
                $this->errorSide = $error;
            }

            /** @return \Symfony\Component\Console\Output\ConsoleSectionOutput */
            public function section(): \Symfony\Component\Console\Output\ConsoleSectionOutput
            {
                throw new \LogicException('ReportStage never opens a section');
            }
        };

        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: false))->run($state, $out);
        (new ClusterStage(exactOnly: true, useClusterCache: false))->run($state, $out);
        (new RefactorStage(useCache: false))->run($state, $out);
        (new ReportStage(limit: 50, showStats: false, pagerMode: $mode))->run($state, $out);

        $this->assertNotNull($state->report);
        $this->assertNotCount(0, $state->report->clusters, 'premise: the planted kit must actually cluster');

        if ($mode === Pager::MODE_ALWAYS && !$this->stdoutIsTty()) {
            // The non-terminal leg is a DISCLOSED degradation — the
            // disclosure must stay on the error side, off the body.
            $disclosed = $out->errorSide->fetch();
            $this->assertStringContainsString('not a terminal', $disclosed);
            $this->assertStringNotContainsString("\x1b", $disclosed, 'the disclosure line itself carries no escape bytes');
            $this->assertFileDoesNotExist($marker, 'no pager child may spawn when stdout is not a terminal');
        }

        return $out->fetch();
    }

    /** @return string the scratch root holding the planted clone kit */
    private function plantedCloneKit(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-e01-' . uniqid();
        if (!mkdir($dir . '/cache', 0o775, true) && !is_dir($dir)) {
            $this->fail('cannot create scratch dir ' . $dir);
        }
        $clone = "<?php\nfunction a(): int\n{\n    \$x = 1;\n    \$y = 2;\n    \$z = 3;\n    return \$x + \$y + \$z;\n}\n";
        // Both member files carry planted console markup IN the scanned
        // filename (the same venue the finding names for signatures); the
        // bodies are identical so the cluster is guaranteed to form and
        // the render must print both paths.
        file_put_contents($dir . '/planted<fg=red>clone.php', $clone);
        file_put_contents($dir . '/planted<href=shell-035-x>clone.php', $clone);
        return $dir;
    }

    private function stdoutIsTty(): bool
    {
        return function_exists('stream_isatty') ? @stream_isatty(STDOUT) : false;
    }

    private function removeDir(string $dir): void
    {
        foreach ([$dir . '/cache', $dir] as $sub) {
            foreach ((array) glob($sub . '/*') as $file) {
                if (is_string($file)) {
                    if (is_dir($file)) {
                        $this->removeDir($file);
                    } else {
                        @unlink($file);
                    }
                }
            }
            @rmdir($sub);
        }
    }

    /**
     * @return list<string> the sorted architectural finding codes that
     *                      belong to SolidAnalyzer (the release-sensitive
     *                      analyzer), across every clustered report arm.
     */
    private function srpCodes(PipelineState $state): array
    {
        $codes = [];
        foreach ($state->clusters as $cluster) {
            foreach ($cluster->architecturalFindings as $f) {
                if ($f->analyzer === 'SolidAnalyzer') {
                    $codes[] = $f->code;
                }
            }
        }
        sort($codes);
        return $codes;
    }
}
