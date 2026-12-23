<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Pipeline\Pipeline;
use Phpdup\Pipeline\PipelineFactory;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use ReflectionMethod;
use ReflectionProperty;

/**
 * once-S84 (php-dup-finder-once-191): the shared serve pipeline driver.
 *
 * The finding was structural: Application::runAnalyze() and
 * AnalysisWorker::executeJob() each hand-rolled the same 4-stage chain,
 * so any future stage insertion had to be typed twice — and a half-typed
 * edit would silently break the once-065 contract (one payload answers as
 * one report over both transports). Both legs now build through
 * PipelineFactory::analysisPipeline(). These pins make the regression
 * impossible to REINTRODUCE, not just different:
 *
 *  - the sealed roster pin: the factory's stage list is frozen against an
 *    explicit snapshot, so editing the factory alone reddens the suite;
 *  - the knob-routing pin: the $useCache/$exactOnly bindings onto
 *    PreprocessStage/ClusterStage/RefactorStage are frozen per arm, so the
 *    historical per-lane cache asymmetry can neither erode nor be "fixed"
 *    by accident through this seam;
 *  - the consumer-binding pin: each serve leg's SOURCE is scanned — it must
 *    call the factory and must not construct any stage or Pipeline itself.
 *    This is what breaks the tautology a factory-only snapshot would have:
 *    a hand-edited divergent list back inside Application.php (or a bypass
 *    `new Pipeline([...])`) reddens this pin even though the factory still
 *    matches its own snapshot;
 *  - the live parity pin: the same fixture payload is driven through both
 *    real transports (HTTP handle + RUN frame) and the report bodies must
 *    be byte-identical — behavioural evidence that the two legs execute
 *    one effective roster, knobs included.
 */
final class PipelineDriverPinTest extends TestCase
{
    /** The sealed roster: analysis without the ReportStage emit. */
    private const CANONICAL_ROSTER = [
        ScanningStage::class,
        PreprocessStage::class,
        ClusterStage::class,
        RefactorStage::class,
    ];

    /** A mint-shaped job id (16 lowercase hex), per AnalysisWorker::JOB_ID_PATTERN. */
    private const HEX_ID = 'feedfacecafebeef';

    /** Socket path never bound — handleClient() takes the client stream directly. */
    private const UNUSED_SOCK = '/tmp/phpdup-once-s84-defence-unused.sock';

    /** @var list<resource> streams to close after each test */
    private array $streams = [];

    /** @var list<string> dirs to remove after each test */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->streams = [];
        foreach ($this->scratchDirs as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->scratchDirs = [];
        parent::tearDown();
    }

    public function testFactoryRosterMatchesSealedSnapshot(): void
    {
        $roster = self::rosterOf(PipelineFactory::analysisPipeline(useCache: false, exactOnly: false));

        self::assertSame(
            self::CANONICAL_ROSTER,
            $roster,
            'PipelineFactory::analysisPipeline() roster drifted. The two serve legs '
            . 'share this one list (once-S84): if a stage genuinely belongs in it, '
            . 'update this snapshot deliberately and re-run the sync/async parity pin '
            . 'in the same change.',
        );
    }

    public function testFactoryRoutesKnobsToTheirBoundStages(): void
    {
        // True arms: every cache knob the 4-stage roster carries is bound
        // together, and exactOnly lands on ClusterStage only.
        $trueStages = self::stagesOf(PipelineFactory::analysisPipeline(useCache: true, exactOnly: true));
        self::assertTrue(self::prop($trueStages, PreprocessStage::class, 'useCache'));
        self::assertTrue(self::prop($trueStages, ClusterStage::class, 'useClusterCache'));
        self::assertTrue(self::prop($trueStages, ClusterStage::class, 'exactOnly'));
        self::assertTrue(self::prop($trueStages, RefactorStage::class, 'useCache'));

        // False arms: the same bindings reverse (the sync lane reaches here
        // whenever --serve-cache is off; from sh-26 the worker lane runs
        // this bit only when its per-job serveCachePosture() read answers
        // false — an explicit serve_use_cache opt-out or a doubtful root
        // document, which runs cold).
        $falseStages = self::stagesOf(PipelineFactory::analysisPipeline(useCache: false, exactOnly: false));
        self::assertFalse(self::prop($falseStages, PreprocessStage::class, 'useCache'));
        self::assertFalse(self::prop($falseStages, ClusterStage::class, 'useClusterCache'));
        self::assertFalse(self::prop($falseStages, ClusterStage::class, 'exactOnly'));
        self::assertFalse(self::prop($falseStages, RefactorStage::class, 'useCache'));
    }

    public function testBothServeLegsConsumeTheOneDriverAndHandRollNothing(): void
    {
        // The anti-tautology clause: the snapshot above pins the factory to
        // itself; THIS pin binds the two consumers. Hand-editing either leg
        // back to a private stage list is the exact once-191 regression.
        foreach (
            [
                'Application'   => dirname(__DIR__, 3) . '/src/Server/Application.php',
                'AnalysisWorker' => dirname(__DIR__, 3) . '/src/Server/AnalysisWorker.php',
            ] as $label => $file
        ) {
            $src = (string) file_get_contents($file);

            self::assertStringContainsString(
                'PipelineFactory::analysisPipeline(',
                $src,
                $label . ' must build its pipeline through the shared driver.',
            );

            foreach (self::CANONICAL_ROSTER as $stageClass) {
                $shortName = substr($stageClass, (int) strrpos($stageClass, '\\') + 1);
                self::assertStringNotContainsString(
                    'new ' . $shortName . '(',
                    $src,
                    $label . ' hand-rolls a ' . $shortName . ' construction again — '
                    . 'that resurrects the diverged stage-list clone once-191 removed.',
                );
            }

            self::assertStringNotContainsString(
                'use Phpdup\\Pipeline\\Stages\\',
                $src,
                $label . ' imports stage classes directly; the driver seam owns those imports now.',
            );
            self::assertStringNotContainsString(
                'new Pipeline(',
                $src,
                $label . ' bypasses the factory with its own Pipeline assembly.',
            );
        }
    }

    public function testSamePayloadAnswersAsSameReportByteForByteOverBothTransports(): void
    {
        $corpus = (string) file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/notify/Notify.php');

        // Sync lane: full POST /analyze transport (serve root + relative
        // path, flag-driven default useCache=false). sh-26 note: the
        // worker lane is now warm-by-default (serve_use_cache), so this
        // pin doubles as the warm≡cold serve-parity proof — the posture
        // may never move a result byte (once-065's equality stands).
        $syncRoot = self::scratchRoot('sync');
        file_put_contents($syncRoot . '/dup.php', $corpus);
        $cwd = getcwd();
        chdir($syncRoot);
        try {
            $app = new Application(new JobQueue(), $syncRoot, null);
            $response = $app->handle('POST', '/analyze', (string) json_encode(['paths' => ['dup.php']]), []);
            self::assertSame(200, $response['status']);
            $syncBody = (string) $response['body'];
        } finally {
            chdir($cwd);
        }

        // Async lane: a real RUN frame over a socketpair into handleClient().
        $jobRoot = self::scratchRoot('job');
        file_put_contents($jobRoot . '/dup.php', $corpus);
        $resultDir = $jobRoot . '/results';
        mkdir($resultDir, 0700);
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$client, $controller] = $pair;
        $this->streams = [$client, $controller];
        chdir($jobRoot);
        try {
            $worker = new AnalysisWorker(self::UNUSED_SOCK, $resultDir, $jobRoot);
            $handleClient = new ReflectionMethod(AnalysisWorker::class, 'handleClient');
            fwrite($controller, 'RUN ' . self::HEX_ID . ' ' . (string) json_encode(['paths' => ['dup.php']]) . "\n");
            $handleClient->invoke($worker, $client);

            $accept = rtrim((string) fgets($controller), "\r\n");
            self::assertSame('OK ' . self::HEX_ID, $accept);

            $landed = $resultDir . '/' . self::HEX_ID . '.json';
            self::assertFileExists($landed);
            $workerBody = (string) file_get_contents($landed);
        } finally {
            chdir($cwd);
        }

        // One effective roster, one effective knob set, one answer.
        self::assertStringContainsString('"clusters":1', $syncBody, 'fixture premise: the corpus must produce exactly one cluster');
        self::assertSame(
            $syncBody,
            $workerBody,
            'sync and async answers to one payload diverged — the serve legs are '
            . 'supposed to execute the SAME driver (once-S84/once-065).',
        );
    }

    /** @return list<string> class names of the pipeline's stage list, in order */
    private static function rosterOf(Pipeline $pipeline): array
    {
        $names = [];
        foreach (self::stagesOf($pipeline) as $stage) {
            $names[] = $stage::class;
        }
        return $names;
    }

    /** @return list<object> the Pipeline's private stage list */
    private static function stagesOf(Pipeline $pipeline): array
    {
        /** @var list<object> $stages */
        $stages = (new ReflectionProperty(Pipeline::class, 'stages'))->getValue($pipeline);
        return $stages;
    }

    /** @param list<object> $stages */
    private static function prop(array $stages, string $stageClass, string $prop): mixed
    {
        foreach ($stages as $stage) {
            if ($stage instanceof $stageClass) {
                return (new ReflectionProperty($stageClass, $prop))->getValue($stage);
            }
        }
        self::fail("stage $stageClass missing from the factory roster");
    }

    private function scratchRoot(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-once-s84-' . $tag . '-' . uniqid();
        mkdir($dir, 0700);
        $this->scratchDirs[] = $dir;
        return $dir;
    }
}
