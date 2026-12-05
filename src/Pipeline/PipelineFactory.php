<?php
declare(strict_types=1);

namespace Phpdup\Pipeline;

use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;

/**
 * The one stage list that several drivers share (once-S84 / php-dup-finder-once-191).
 *
 * Before this seam, the two serve legs each hand-rolled the same 4-stage
 * analysis chain inside their own classes: Application::runAnalyze() (the
 * synchronous POST /analyze lane) and AnalysisWorker::executeJob() (the
 * forked job lane) each carried a private `new ScanningStage() … ->run()`
 * sequence. The lists agreed on the day this step landed — but nothing
 * enforced it: any later stage insertion or knob re-tune had to be typed
 * twice, and forgetting one leg would have silently broken the once-065
 * promise that one payload answers as one report over both transports.
 * Both legs now construct through {@see self::analysisPipeline()} and a
 * divergence becomes an edit to one shared line, guarded by the pins in
 * tests/Unit/Server/PipelineDriverPinTest.php.
 *
 * Who does NOT ride this seam (deliberately, this step):
 *  - The library facade (src/Phpdup.php) still hand-rolls the same 4-stage
 *    list; its knobs map 1:1 onto these parameters, and its in-code note
 *    already advertises the convergence. Adoption is a one-line swap left
 *    to a follow-up lane (src/Phpdup.php is outside this step's locks).
 *  - The CLI (src/Cli/Command.php) rides a wider 5-stage list: it adds the
 *    ReportStage emit (with its own large knob fan-out), honours stopAfter
 *    (--stage), and threads a live progress listener for the TUI/pager.
 *    Forcing that shape behind this factory would be an invention beyond
 *    once-191's remit; it stays the CLI's own assembly point.
 *
 * Why routing through Pipeline::run() is byte-safe for these legs: all four
 * stages implement CooperativeStageInterface, whose run() is exactly a
 * synchronous drain of iter() — the same generator Pipeline pumps. The two
 * extras Pipeline adds are inert here: the once-S59 $state->runStartedAt
 * stamp is read only by ReportStage (absent from this roster; serve emits
 * via Application::buildServeReport instead), and Pipeline's DebugLogger
 * stays closed on these legs because serve configs carry no debug-log path
 * (DebugLogger::append() short-circuits on a null path).
 */
final class PipelineFactory
{
    /**
     * The canonical analysis roster: Scan → Preprocess → Cluster → Refactor.
     *
     * It deliberately stops BEFORE ReportStage — these legs emit nothing as
     * a stage: the driver hands the final state to Application::buildServeReport()
     * and the JSON body is the wire/result-file payload.
     *
     * The two knobs are lane policy and ride in from the caller:
     *  - $useCache binds the preprocess/refactor cache posture AND the
     *    cluster cache together (sync lane maps --serve-cache onto it per
     *    shell-032; the worker lane has no channel for that flag and its
     *    contract is false — that asymmetry is the historical per-lane
     *    wiring, preserved, not a divergence this step may "fix").
     *  - $exactOnly carries the frame's already-gated exact_only posture
     *    (Application::exactOnlyPosture), read identically by both legs so
     *    the same payload cannot split verdicts across transports (once-065).
     */
    public static function analysisPipeline(bool $useCache, bool $exactOnly): Pipeline
    {
        return new Pipeline(stages: [
            new ScanningStage(),
            new PreprocessStage(useCache: $useCache),
            new ClusterStage(exactOnly: $exactOnly, useClusterCache: $useCache),
            new RefactorStage(useCache: $useCache),
        ]);
    }
}
