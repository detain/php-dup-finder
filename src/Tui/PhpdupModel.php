<?php
declare(strict_types=1);

namespace Phpdup\Tui;

use Phpdup\Clustering\Cluster;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Tui\Msg\RestartPipelineMsg;
use Phpdup\Tui\Msg\StagePumpedMsg;
use Phpdup\Util\CountPhrase;
use SugarCraft\Forms\Spinner\Spinner;
use SugarCraft\Forms\Spinner\Style as SpinnerStyle;
use SugarCraft\Forms\Spinner\TickMsg as SpinnerTickMsg;
use SugarCraft\Charts\Sparkline\Sparkline;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Progress;
use SugarCraft\Core\ProgressBarState;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\View;
use SugarCraft\Cli\Theme;
use SugarCraft\Flexbox\Flex\FlexBox;
use SugarCraft\Flexbox\Flex\FlexItem;
use SugarCraft\Widgets\Paginator\Paginator;
use SugarCraft\Widgets\Paginator\Type as PagerType;

/**
 * SugarCraft TUI model for phpdup.
 *
 * Holds {@see PipelineState} (analysis data) + {@see ViewState} (focus, sort mode, toasts)
 * and renders a four-pane FlexBox dashboard. Phase 2 ships the shell with key handling and
 * theme support; Phase 3 wires live pipeline updates in via TickMsg / per-stage callbacks.
 */
final class PhpdupModel implements Model, ProgressListener
{
    private Spinner $spinner;

    /**
     * Stage durations pushed in order, plotted as a Sparkline — ONE bar per
     * stage the pipeline actually measured (once-S96: Scanning and Reporting
     * fire {@see self::onStageEnd()} like every stage but never write a
     * {@see PipelineState::$timings} key, so they contribute no bar instead
     * of the fake 0.0s the old unconditional push drew — php-dup-finder-once-120 U-10).
     *
     * @var list<float>
     */
    private array $stageDurations = [];

    private float $startedAt;

    /**
     * Elapsed seconds frozen at the instant the run ended, or null while it
     * is still pumping (once-S96, php-dup-finder-once-120 U-07): the old
     * sparkline recomputed `microtime(true) - startedAt` on EVERY paint, so
     * a finished dashboard kept counting up behind a static banner — a
     * clock that lies about a run that is not running. Completion (clean,
     * halted, or a born-complete Phase-2 boot) stamps the final figure; a
     * fresh run clears it and the ticker restarts honestly.
     */
    private ?float $finishedElapsed = null;

    /**
     * Cooperative pipeline iterator — null when the model isn't driving live (Phase 2 mode).
     */
    private ?\Generator $iterator = null;

    /**
     * shell-S40 (php-dup-finder-shell-051): minimum interval between RSS
     * samples, seconds. The progress callbacks fire per file / per pair —
     * thousands of times per stage on a hot corpus — while the dashboard's
     * memory gauge is only worth re-reading a few times a second; in
     * particular memory_get_peak_usage(true) reaches the allocator's real
     * figures, a syscall on the per-yield path. Inside the window the last
     * reading is kept as-is (a gauge, not an alarm: staleness costs a
     * repaint, not correctness).
     */
    private const RSS_SAMPLE_INTERVAL_SECONDS = 0.25;

    /**
     * shell-S14 (php-dup-finder-shell-013): frame-rate floor for repaints,
     * seconds. The pump chain used to re-arm with {@see Cmd::tick} at 0.0
     * after every single yield, so dispatch cadence was analysis-rate-
     * coupled: a hot corpus pumped yields — and with them repaint
     * requests, each dispatch raising sugar-core's dirty flag — faster
     * than any terminal can carry. One frame every 1/60 s sits inside the
     * finding's 16–33 ms band and matches the runtime's own 60 fps frame
     * tick: a request re-armed while a paint is still pending now schedules
     * Cmd::tick(remaining) instead of a near-immediate re-dispatch.
     */
    public const FRAME_FLOOR_SECONDS = 1.0 / 60.0;

    /**
     * shell-S14: yields a COALESCED pump dispatch may consume in one go
     * (catch-up budget). Deferring the repaint must not defer the
     * analysis — several pump steps land per frame so a floor-deferred
     * arrival still walks the pipeline forward by up to this many
     * checkpoints. Content invariance is pinned by FrameFloorTest: the
     * extra steps only skip INTERMEDIATE frames; the frame painted at any
     * given model position is byte-identical to the per-yield cadence's.
     */
    public const PUMPS_PER_FRAME = 16;

    /**
     * once-080 (E-38): rows the halt-panel budget reserves for the rest of
     * the frame. This number is the SAME irreducible-chrome count the clamp
     * cascade uses at its floor ("5 + err rows", see renderBody) — the panel
     * may occupy what the screen has left after those five, never more.
     */
    private const HALT_PANEL_CHROME_ROWS = 5;

    /**
     * once-080 (E-38): smallest panel budget that still tells the truth:
     * its leading blank row, the ✗-headline, and one content row (a remedy
     * or the "+N more" marker). Below this the terminal scrolls by physical
     * necessity on any screen, which the cascade already discloses.
     */
    private const HALT_PANEL_MIN_ROWS = 3;

    /**
     * Wall time stamped at the top of every {@see self::view()} — the
     * "previous paint" the frame floor measures its remaining time
     * against. Null only before the first frame ever; each
     * {@see self::beginRun()} clears it so a watch-mode restart starts its
     * chain fresh (and on a real terminal the runtime paints the initial
     * frame synchronously before the loop's first pump dispatch anyway).
     */
    private ?float $lastPaintAt = null;

    /**
     * Clock backing the RSS throttle ({@see self::$lastRssSampleAt}).
     * Injectable so unit tests pin the window without sleeping; the
     * default is wall-clock seconds like every other timer in this model.
     *
     * @var \Closure(): float
     */
    private readonly \Closure $nowSeconds;

    private ?float $lastRssSampleAt = null;

    /** True once the iterator has been rewound; tracks whether to call rewind() vs next() on the next pump. */
    private bool $iteratorStarted = false;

    /**
     * Factory used to (re)build a Pipeline iterator when the model wants to start fresh —
     * e.g. on init or after a {@see RestartPipelineMsg}. The factory should also return a
     * fresh PipelineState (which is then assigned to {@see $state}) so the dashboard zeroes
     * out properly.
     *
     * @var \Closure(): array{0: \Generator<int, Stage>, 1: PipelineState}|null
     */
    private $iteratorFactory;

    /**
     * once-S72 (php-dup-finder-once-087 A-21): a run the host already built.
     * {@see TuiRunner::buildLiveModel()} used to call the factory once to
     * seed the constructor state, DISCARDING that generator, after which
     * {@see init()} called it a second time for the live pump — two
     * constructions per boot, and any side effect the factory carries (fresh
     * PipelineState, stage objects with caches, a future non-idempotent
     * opener) paid double. A host that front-loads the pair gets EXACTLY ONE
     * factory call: the pair is adopted whole, the factory survives only for
     * watch-mode restarts.
     *
     * @var array{0: \Generator<int, Stage>, 1: PipelineState}|null
     */
    private ?array $initialRun;

    /** Reload counter shown in the dashboard when watch-mode triggers RestartPipelineMsg. */
    public int $reloadCount = 0;

    /**
     * once-S04 (php-dup-finder-once-010): posture of the detail pane. The
     * collapsed posture folds a long signature behind a "… +N rows · Enter
     * expand" row; the expanded posture pages the body through the upstream
     * {@see Paginator}'s slice arithmetic. Held on the model (this step's
     * lock is PhpdupModel.php) — the model is the live object across paints.
     */
    private bool $detailExpanded = false;

    /** Zero-based page cursor into the expanded detail body (geometry re-clamps it each paint). */
    private int $detailPage = 0;

    /**
     * [total signature body rows, rows per page] as painted on the last
     * frame — the geometry the key handler pages against; a resize
     * re-clamps the cursor through {@see Paginator::withPage()} on paint.
     *
     * @var array{0: int, 1: int}|null
     */
    private ?array $detailWindow = null;

    /**
     * Raw halt fact of the live pipeline (once-S07): the message of the
     * throwable that killed a pump, null while no halt happened. Stored
     * undisplayed on purpose — the renderer scrubs it through
     * {@see ViewState::displaySafe()} at paint time, and {@see self::exitCode()}
     * turns it into the CLI's non-zero posture so a halt can never look
     * like a clean completion.
     */
    public ?string $pipelineError = null;

    /** Class of the throwable behind {@see self::$pipelineError} (diagnostics identity). */
    public ?string $pipelineErrorClass = null;

    /**
     * once-080 (E-38): expanded posture of the halt panel. Collapsed (the
     * default) renders the remedy list inside the panel's row budget and
     * discloses the overflow on a "+N more (h to see)" marker row; 'h' on a
     * halted run toggles this posture so the WHOLE list comes back — the
     * marker names a real affordance, not the help overlay (which 'h' still
     * toggles on live and completed runs, where there is no panel to open).
     */
    private bool $errorPanelExpanded = false;

    /**
     * Last window size {@see self::update()} saw; null until the boot sizing
     * arrives. A REAL resize (previous size known, both readings sized, and
     * the geometry actually changing) re-homes the cursor before the
     * repaint — once-086's cure. The boot dispatch and headless zero-size
     * notices are not resizes, so they never spray clear-bytes over a frame
     * that was never garbled.
     *
     * @var array{int, int}|null  [cols, rows] of the last seen window size
     */
    private ?array $lastWindowSize = null;

    /**
     * @param \Closure(): array{0: \Generator<int, Stage>, 1: PipelineState}|null $iteratorFactory
     * @param \Closure(): float|null                                              $nowSeconds
     * @param array{0: \Generator<int, Stage>, 1: PipelineState}|null            $initialRun
     */
    public function __construct(
        public PipelineState $state,
        public ViewState $viewState,
        private readonly Theme $theme,
        ?\Closure $iteratorFactory = null,
        ?\Closure $nowSeconds = null,
        ?array $initialRun = null,
    ) {
        $this->spinner         = Spinner::new(SpinnerStyle::miniDot());
        $this->iteratorFactory = $iteratorFactory;
        // The elapsed ticker runs off the same injectable clock as the RSS
        // throttle (once-S96): the default closure IS wall time, so every
        // non-injected model behaves exactly as the old raw-microtime code,
        // while a test-injected clock can pin the finish-freeze. Assignment
        // order is load-bearing: startedAt reads through $nowSeconds.
        $this->nowSeconds      = $nowSeconds ?? static fn(): float => microtime(true);
        $this->startedAt       = ($this->nowSeconds)();
        $this->initialRun      = $initialRun;
    }

    #[\Override]
    public function onStageStart(Stage $stage): void
    {
        $this->state->stage = $stage;
    }

    #[\Override]
    public function onStageEnd(Stage $stage): void
    {
        // once-S96 (php-dup-finder-once-120 U-10): bars for MEASURED stages
        // only. Scanning and Reporting fire this callback like every stage,
        // but no stage ever writes a timings key for them — pushing 0.0 for
        // those drew two permanent fake "instant" bars on every real run.
        // The null arm draws nothing; a measured 0.0 (e.g. ClusterStage's
        // cached short-circuit) is an honest real measurement and still
        // plots.
        $duration = match ($stage) {
            Stage::Preprocessing => $this->state->timings['preprocess'] ?? null,
            Stage::Clustering    => $this->state->timings['cluster']    ?? null,
            Stage::Refactoring   => $this->state->timings['refactor']   ?? null,
            default              => null,
        };
        if ($duration === null) {
            return;
        }
        $this->stageDurations[] = $duration;
    }

    /**
     * The elapsed figure the sparkline prints (once-S96, php-dup-finder-once-120
     * U-07): ticking wall-seconds while a run pumps, FROZEN from the instant
     * the run ended (clean completion, halt, or born-complete boot) until a
     * fresh run clears it. Clamped at zero so an injected clock that sits
     * before {@see self::$startedAt} can never render a negative timer.
     */
    public function elapsedSeconds(): float
    {
        if ($this->finishedElapsed !== null) {
            return $this->finishedElapsed;
        }
        return max(0.0, ($this->nowSeconds)() - $this->startedAt);
    }

    /**
     * Stamp the finish instant onto the elapsed clock. Called at EVERY site
     * that flips {@see ViewState::$analysisComplete} to true — the three
     * arms of "a run is over" (clean drain, halt, born-complete Phase-2
     * boot) all freeze the same way, so no terminal state leaves the ticker
     * running.
     */
    private function freezeElapsed(): void
    {
        $this->finishedElapsed = max(0.0, ($this->nowSeconds)() - $this->startedAt);
    }

    #[\Override]
    public function onFileScanned(int $scanned, int $total): void
    {
        // PipelineState already tracks this; surface to the dashboard via state.
        $this->state->scannedFiles = $scanned;
        $this->state->totalFiles   = $total;
        $this->sampleRss();
    }

    #[\Override]
    public function onFilePreprocessed(int $processed, int $reused, int $errors): void
    {
        $this->state->processedFiles = $processed;
        $this->state->reusedFiles    = $reused;
        $this->state->parseErrors    = $errors;
        $this->sampleRss();
    }

    #[\Override]
    public function onPairScored(int $scored, int $total): void
    {
        $this->state->scoredPairs    = $scored;
        $this->state->candidatePairs = $total;
        $this->sampleRss();
    }

    #[\Override]
    public function onClusterRefactored(int $refactored, int $total): void
    {
        $this->state->refactoredClusters = $refactored;
        $this->sampleRss();
    }

    /**
     * Read the memory gauges at most once per {@see self::RSS_SAMPLE_INTERVAL_SECONDS};
     * inside the window the previous reading survives untouched.
     */
    private function sampleRss(): void
    {
        $now = ($this->nowSeconds)();
        if ($this->lastRssSampleAt !== null && $now - $this->lastRssSampleAt < self::RSS_SAMPLE_INTERVAL_SECONDS) {
            return;
        }
        $this->lastRssSampleAt = $now;
        $this->state->rssBytes = memory_get_usage(false);
        $this->state->peakBytes = memory_get_peak_usage(true);
    }

    #[\Override]
    public function init(): \Closure
    {
        if ($this->initialRun !== null) {
            // once-S72 (php-dup-finder-once-087 A-21): the host front-loaded
            // the run — adopt it whole and spend ZERO factory calls on boot.
            [$gen, $state] = $this->initialRun;
            $this->beginRun($gen, $state);
            return Cmd::batch($this->spinner->tick(), $this->scheduleNextPump());
        }
        if ($this->iteratorFactory !== null) {
            // Live-drive mode: build a fresh iterator + state and start
            // pumping — exactly ONE factory call for this run (A-21).
            $this->buildIterator();
            return Cmd::batch($this->spinner->tick(), $this->scheduleNextPump());
        }
        // No factory means the pipeline ran before the TUI booted (Phase 2
        // mode). once-S72 (php-dup-finder-once-087 A-20): with nothing to
        // pump there is nothing to animate — the idle-burn spinner chain is
        // no longer armed for a completed run at all. once-S96 (once-120
        // U-07): a born-complete run is over BEFORE it painted, so its
        // clock is stamped frozen from the first frame.
        $this->viewState->analysisComplete = true;
        $this->freezeElapsed();
        return Cmd::batch();
    }

    /** @return array{0: Model, 1: \Closure|null} */
    #[\Override]
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            $this->viewState->cols = $msg->cols;
            $this->viewState->rows = $msg->rows;
            // shell-S14 geometry gate: sugar-core's headless viewport (piped
            // IO — the live TuiRunnerTest harnesses) reports zero size, so
            // paints there are free and the pump chain keeps the historic
            // 0-delay shape; only a sized viewport proves real terminal
            // repaints are on the menu for the floor to govern.
            $this->paintsAreLive = $msg->cols > 0 && $msg->rows > 0;
            // once-086 (E-38): SIGWINCH re-home. A halt frame that overshot
            // the screen left the terminal physically scrolled; sugar-core's
            // resize arm resets the diff baseline and repaints — AT THE
            // SCROLLED ORIGIN — so the ✗-headline stays off the top and the
            // frame reads garbled until a fresh run. The repo-side cure rides
            // the Cmd channel: a real geometry change (boot sizing and
            // headless zero-size notices are NOT resizes — there is nothing
            // garbled yet, and the harnesses must keep seeing no stray bytes)
            // emits cursor-home + erase-screen ahead of the repaint, so the
            // re-rendered frame lands from row 1 on a clean screen.
            $previous = $this->lastWindowSize;
            $this->lastWindowSize = [$msg->cols, $msg->rows];
            if (
                $previous !== null
                && $previous !== [$msg->cols, $msg->rows]
                && $msg->cols > 0
                && $msg->rows > 0
            ) {
                return [$this, Cmd::raw(Ansi::eraseScreen() . Ansi::cursorTo(1, 1))];
            }
            return [$this, null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof SpinnerTickMsg && $msg->id === $this->spinner->id()) {
            if ($this->viewState->analysisComplete) {
                // once-S72 (php-dup-finder-once-087 A-20): completion — clean
                // or halted — KILLS the tick chain. The last already-scheduled
                // tick lands once and reschedules nothing, so a finished
                // dashboard stops burning ~12 wakeups/second behind the
                // banner that hides the glyph anyway. The chain re-arms only
                // with a fresh run (init/restart), under a fresh spinner id
                // that straggler ticks from the dead chain cannot match.
                return [$this, null];
            }
            [$nextSpinner, $cmd] = $this->spinner->update($msg);
            assert($nextSpinner instanceof Spinner);
            $this->spinner = $nextSpinner;
            return [$this, $cmd];
        }
        if ($msg instanceof StagePumpedMsg) {
            // shell-S14 mirror of the vendor's dispatch: every message the
            // runtime handles raises its dirty flag, so from here until the
            // next frame render (which calls {@see self::view()}, clearing
            // both) a repaint is PENDING. Re-arming while it is pending is
            // the storm the floor governs; on a headless viewport paints are
            // free and nothing is ever pending.
            $this->dirtyPending = $this->paintsAreLive;
            return $this->pumpPipeline($msg);
        }
        if ($msg instanceof RestartPipelineMsg) {
            return $this->restart($msg->reload);
        }
        return [$this, null];
    }

    /**
     * Pump the cooperative pipeline iterator. A plain arrival advances one
     * step (the historic cadence); a {@see StagePumpedMsg::$coalesced}
     * arrival — one the floor deferred while a repaint was pending — drains
     * up to {@see self::PUMPS_PER_FRAME} steps so the deferred repaint
     * never defers the analysis itself. Completion and halt end the chain
     * from any step exactly as the one-step form did; nothing between steps
     * is observable except through the next paint, and the paint at a given
     * model position is the same frame either regime would show.
     *
     * @return array{0: Model, 1: \Closure|null}
     */
    private function pumpPipeline(StagePumpedMsg $msg): array
    {
        if ($this->iterator === null) {
            return [$this, null];
        }

        $budget = $msg->coalesced ? self::PUMPS_PER_FRAME : 1;
        for ($step = 0; $step < $budget; $step++) {
            try {
                if (!$this->iteratorStarted) {
                    $this->iterator->rewind();
                    $this->iteratorStarted = true;
                } else {
                    $this->iterator->next();
                }
            } catch (\Throwable $e) {
                // once-S07 (php-dup-finder-once-007): a pump that dies is a FAILURE,
                // not a completion. Record the raw halt fact (panel + exit code read
                // it), and route the breadcrumb toast through ViewState's display
                // door so the text is sanitized-and-clipped on the way in — stamped
                // on the model's clock so the paint can expire it (once-S63).
                $this->pipelineError = $e->getMessage();
                $this->pipelineErrorClass = $e::class;
                // E-52: the toast is a rendered surface — it leads with the
                // one house prefix; the message itself stays bare.
                $this->viewState->pushToast('phpdup: Pipeline error: ' . $e->getMessage(), ($this->nowSeconds)());
                $this->iterator = null;
                $this->viewState->analysisComplete = true;
                $this->freezeElapsed(); // once-S96: a halt ends the run — the clock stops with it
                // once-196 (E-39): the halt also ends the repaint chain, and
                // toasts age only at paint time — the breadcrumb this arm
                // queues was a row no future frame would ever drain under a
                // static screen. Returning a bare null Cmd made the halt
                // toast immortal; instead the arm now hands back the ONE
                // redraw ViewState's min-TTL schedule promises. The chain
                // still ends: the wake rides the pump channel, finds a dead
                // iterator (a no-op), repaints once, and reschedules nothing.
                return [$this, $this->scheduleToastExpiryRepaint()];
            }

            if (!$this->iterator->valid()) {
                $this->iterator = null;
                $this->viewState->analysisComplete = true;
                $this->freezeElapsed(); // once-S96: completion freezes the elapsed ticker (once-120 U-07)
                // once-196 (E-39): the same repaint-owed duty as the halt
                // arm. A clean drain usually queues nothing and this returns
                // a null Cmd — byte-identical to the old arm; only a queue
                // that still holds live rows (watch-mode crumbs surviving
                // into a fast second run) earns the scheduled repaint.
                return [$this, $this->scheduleToastExpiryRepaint()];
            }
        }

        return [$this, $this->scheduleNextPump()];
    }

    /**
     * once-196 (E-39): the one repaint a toast queue still owes. The drain
     * runs only inside a paint and once-S72 ended the repaint chain at
     * completion/halt, so without this bound the final breadcrumb aged only
     * in memory while a static screen kept displaying it. The produced
     * {@see StagePumpedMsg} lands on a dead iterator — {@see self::pumpPipeline()}
     * early-exits — and the runtime's dispatch-repaint carries the eviction
     * visibly off the frame. One-shot by construction: this arm never
     * re-arms, so no second pump/spinner chain is born from an expiry wake.
     */
    private function scheduleToastExpiryRepaint(): ?\Closure
    {
        $delay = $this->viewState->toastRedrawDelay(($this->nowSeconds)());
        if ($delay === null) {
            return null;
        }
        return Cmd::tick($delay, static fn(): StagePumpedMsg => new StagePumpedMsg());
    }

    /**
     * Discard the current iterator/state and start a new analysis run. Called when
     * watch-mode detects a file change.
     *
     * @return array{0: Model, 1: \Closure|null}
     */
    private function restart(int $reload): array
    {
        if ($this->iteratorFactory === null) {
            return [$this, null];
        }
        $this->reloadCount = $reload;
        $this->viewState->analysisComplete = false;
        $this->buildIterator();
        // once-S72 (php-dup-finder-once-087 A-20): the completion guard had
        // killed the previous run's tick chain, so the restart re-arms one —
        // under the fresh spinner identity beginRun just minted, which turns
        // any straggler tick from the old chain into a dead message instead
        // of a second living chain.
        return [$this, Cmd::batch($this->spinner->tick(), $this->scheduleNextPump())];
    }

    private function buildIterator(): void
    {
        if ($this->iteratorFactory === null) {
            return;
        }
        [$gen, $state] = ($this->iteratorFactory)();
        $this->beginRun($gen, $state);
    }

    /**
     * Install a generator + state pair as the live run and zero every per-run
     * seam (halt facts, sparkline history, clock, RSS window). Shared by the
     * factory path and the once-S72 initialRun adoption (A-21) so a
     * front-loaded boot behaves EXACTLY like a built-at-init boot.
     *
     * @param \Generator<int, Stage> $gen
     */
    private function beginRun(\Generator $gen, PipelineState $state): void
    {
        // A fresh run must not inherit the previous run's halt — the error
        // panel and the exit-1 posture clear together (init + watch restart).
        $this->pipelineError      = null;
        $this->pipelineErrorClass = null;
        $this->errorPanelExpanded = false; // once-080: the halt posture dies with the halt
        // once-197 (E-39): the detail pane is run-scoped too. A fresh run
        // re-mints cluster ids, and every field of the old selection
        // survived the reset cascade — the pane then pointed at a dead id
        // and the fresh-run frame showed "(cluster not found)" until the
        // user Esc-walked away. Selection, fold posture, page cursor and
        // last-paint geometry all die with the run (their only other resets
        // lived in unrelated key handlers).
        $this->viewState->detailClusterId = null;
        $this->detailExpanded = false;
        $this->detailPage     = 0;
        $this->detailWindow   = null;
        $this->iterator        = $gen;
        $this->iteratorStarted = false;
        $this->state           = $state;
        $this->stageDurations  = [];
        $this->startedAt       = ($this->nowSeconds)();
        $this->finishedElapsed = null; // once-S96: a fresh run un-freezes the ticker
        // A fresh run must not inherit the previous run's throttle window —
        // the new dashboard's first progress callback samples immediately.
        $this->lastRssSampleAt = null;
        // shell-S14: same for the frame floor — a restart's first pump
        // dispatches immediately (no paint backlog), then floors normally.
        $this->lastPaintAt  = null;
        $this->dirtyPending = false;
        // Fresh run, fresh spinner identity (once-S72 A-20): straggler tick
        // messages from a dead chain can no longer pass the id guard.
        $this->spinner = Spinner::new(SpinnerStyle::miniDot());
    }

    /**
     * Arm the next pump. shell-S14 (php-dup-finder-shell-013): the finding
     * is pump cadence == paint cadence on a HOT pipeline — yields arriving
     * faster than the frame floor re-arm at 0.0 and each dispatch marks
     * the runtime dirty, so every yield paints. The floor therefore gates
     * on PAINT BACKLOG, not on raw time:
     *
     *  - Nothing pending display ({@see self::$dirtyPending} clear — the
     *    runtime painted the last dispatch, or a slow pipeline's inter-
     *    paint gap already exceeds the frame tick): re-arm at 0.0, exactly
     *    the historic immediate chain. A pipeline pumping slower than the
     *    floor never sees a coalesced message and never loses a beat.
     *  - Paint backlog (dispatches arriving inside the runtime's 1/60 s
     *    window): defer the request to the floor boundary with
     *    `Cmd::tick(remaining)` and mark the arrival coalesced — it drains
     *    up to {@see self::PUMPS_PER_FRAME} yields on arrival, so the
     *    repaint never defers the analysis.
     *
     * The floor sits inside the finding's 16–33 ms band and matches the
     * runtime's 60 Hz frame tick; a deferred arrival still repaints
     * downstream, so the final frame of any sequence is the frame the
     * per-yield cadence paints (byte-identical, pinned by FrameFloorTest).
     */
    private function scheduleNextPump(): \Closure
    {
        if ($this->dirtyPending) {
            $floor = self::FRAME_FLOOR_SECONDS;
            $elapsed = $this->lastPaintAt === null ? 0.0 : ($this->nowSeconds)() - $this->lastPaintAt;
            return Cmd::tick(
                max(0.0, $floor - $elapsed),
                static fn(): StagePumpedMsg => new StagePumpedMsg(coalesced: true),
            );
        }
        return Cmd::tick(0.0, static fn(): StagePumpedMsg => new StagePumpedMsg());
    }

    /**
     * shell-S14: dirty-backlog posture mirrored from the runtime. The
     * vendor sets a dirty flag at every dispatch and clears it at every
     * frame render (sugar-core Program::dispatch / renderFrame, 1/framerate
     * tick) — a pump re-armed while it is still set is a repaint request
     * landing BEFORE the previous paint has even happened, the exact hot-
     * pipeline storm this step floors. Observed at the model's own seams:
     * raised by a sized {@see WindowSizeMsg} (proof the runtime renders),
     * cleared by every {@see self::view()} (this frame is the pending
     * paint). Headless zero-sized viewports never raise it, so their pump
     * chain keeps the historic 0-delay shape.
     */
    private bool $dirtyPending = false;

    /**
     * shell-S14: a sized viewport has been reported at least once (the
     * runtime's boot WindowSizeMsg on a real terminal). Headless zero-size
     * viewports leave this false and keep the historic 0-delay chain.
     */
    private bool $paintsAreLive = false;

    #[\Override]
    public function view(): View
    {
        // Paint stamp for the frame floor (shell-S14): recorded at the top
        // so a frame that raises inside rendering still counts as painted —
        // the floor bounds repaint REQUESTS, it never gates content.
        $this->lastPaintAt  = ($this->nowSeconds)();
        $this->dirtyPending = false;
        return new View(
            body: $this->renderBody(),
            progressBar: $this->taskbarProgress(),
        );
    }

    /**
     * No subscriptions: the dashboard drives its pipeline via a self-rescheduling
     * {@see Cmd::tick} pump (see {@see scheduleNextPump()}), not the subscription
     * system, so the reconciler has nothing to manage here.
     */
    #[\Override]
    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * Process exit status the TUI must carry (once-S07). A halted pipeline
     * is the CLI's runtime-error class — exit 1 — not a silent success;
     * every other outcome (clean completion, user quit) stays 0.
     */
    public function exitCode(): int
    {
        return $this->pipelineError !== null ? 1 : 0;
    }

    private function taskbarProgress(): Progress
    {
        if ($this->pipelineError !== null) {
            return new Progress(ProgressBarState::Error, 100);
        }
        if ($this->viewState->analysisComplete) {
            return new Progress(ProgressBarState::Normal, 100);
        }
        $idx = $this->state->stage->index();
        $totalStages = count(Stage::ordered());
        $percent = (int)floor(($idx + $this->state->stageProgress) / $totalStages * 100);
        return new Progress(ProgressBarState::Normal, max(0, min(100, $percent)));
    }

    /** @return array{0: Model, 1: \Closure|null} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->ctrl && $msg->type === KeyType::Char && strtolower($msg->rune) === 'c') {
            return [$this, Cmd::quit()];
        }
        if ($msg->ctrl && $msg->type === KeyType::Char && strtolower($msg->rune) === 'z') {
            return [$this, Cmd::suspend()];
        }
        if ($msg->type === KeyType::Char) {
            // Handle shift-T (uppercase) for direction toggling before
            // lower-casing for the regular dispatch.
            if ($msg->rune === 'T') {
                return $this->mutate(fn() => $this->viewState->toggleSortDirection());
            }
            return match (strtolower($msg->rune)) {
                'q'     => [$this, Cmd::quit()],
                't'     => $this->mutate(fn() => $this->viewState->cycleSortMode()),
                // once-080 (E-38): on a halted run 'h' IS the panel marker's
                // named affordance — it expands the clipped remedy list (and
                // collapses it again). Live and completed runs keep the
                // keymap overlay toggle; there is no panel to open there.
                'h'     => $this->pipelineError !== null
                    ? $this->mutate(fn() => $this->errorPanelExpanded = !$this->errorPanelExpanded)
                    : $this->mutate(fn() => $this->viewState->helpExpanded = !$this->viewState->helpExpanded),
                default => [$this, null],
            };
        }
        return match ($msg->type) {
            KeyType::Up    => $this->mutate(fn() => $this->viewState->cyclePaneFocus(-1)),
            KeyType::Down  => $this->mutate(fn() => $this->viewState->cyclePaneFocus(1)),
            KeyType::Left  => $this->mutate(fn() => $this->cycleClusterDetail(-1)),
            KeyType::Right => $this->mutate(fn() => $this->cycleClusterDetail(1)),
            // once-S04 (php-dup-finder-once-010): Enter on an open detail
            // toggles the expand posture the help row always advertised;
            // Esc steps down from expanded before it dismisses; the page
            // keys walk a folded signature through the upstream Paginator.
            KeyType::Enter  => $this->mutate(fn() => $this->enterDetail()),
            KeyType::Escape => $this->mutate(fn() => $this->dismissDetail()),
            KeyType::PageUp   => $this->mutate(fn() => $this->stepDetailPage(-1)),
            KeyType::PageDown => $this->mutate(fn() => $this->stepDetailPage(1)),
            KeyType::Home     => $this->mutate(fn() => $this->jumpDetailPage(false)),
            KeyType::End      => $this->mutate(fn() => $this->jumpDetailPage(true)),
            default => [$this, null],
        };
    }

    private function cycleClusterDetail(int $delta): void
    {
        $clusters = $this->sortedClusters();
        if ($clusters === [] || $this->viewState->detailClusterId === null) {
            return;
        }
        $ids = array_map(fn(Cluster $c) => $c->id, $clusters);
        $idx = array_search($this->viewState->detailClusterId, $ids, true);
        if ($idx === false) {
            $this->viewState->detailClusterId = $ids[0];
            return;
        }
        $count = count($ids);
        $next  = (($idx + $delta) % $count + $count) % $count;
        $this->viewState->detailClusterId = $ids[$next];
        // once-S04: walking to another cluster starts that cluster's fold
        // at its first page — a stale cursor would hide the new head rows.
        $this->detailPage = 0;
    }

    private function openDetail(): void
    {
        $sorted = $this->sortedClusters();
        if ($sorted !== []) {
            $this->viewState->detailClusterId = $sorted[0]->id;
        }
    }

    /**
     * once-S04 (php-dup-finder-once-010): Enter opens the frontmost cluster
     * from no detail; on an already-open detail it toggles the expand
     * posture — the affordance the help row advertises as "Enter expand"
     * was dead until the pane grew a bounded fold to expand out of.
     */
    private function enterDetail(): void
    {
        $this->detailPage = 0;
        if ($this->viewState->detailClusterId === null) {
            $this->detailExpanded = false;
            $this->openDetail();
            return;
        }
        $this->detailExpanded = !$this->detailExpanded;
    }

    /**
     * once-S04: Esc steps down before it dismisses — from the expanded
     * posture it collapses the fold, from collapsed it closes the pane
     * (the pre-existing one-tap dismissal for the default posture).
     */
    private function dismissDetail(): void
    {
        if ($this->detailExpanded) {
            $this->detailExpanded = false;
            $this->detailPage     = 0;
            return;
        }
        $this->viewState->detailClusterId = null;
    }

    /**
     * once-S04: walk the folded signature body one page at a time. The
     * page-end arithmetic is the upstream {@see Paginator}'s (gate-11's
     * adoption arm, once-142's homesteading ruling) — the model only holds
     * the cursor; geometry lives in {@see self::$detailWindow} from paint.
     */
    private function stepDetailPage(int $delta): void
    {
        if (!$this->detailExpanded || $this->detailWindow === null) {
            return;
        }
        [$total, $perPage] = $this->detailWindow;
        $pager = Paginator::new()->withPerPage($perPage)->withTotalItems($total)->withPage($this->detailPage);
        $this->detailPage = ($delta > 0 ? $pager->nextPage() : $pager->prevPage())->page;
    }

    /** once-S04: Home/End jump to the first/last detail page (same upstream arithmetic). */
    private function jumpDetailPage(bool $last): void
    {
        if (!$this->detailExpanded || $this->detailWindow === null) {
            return;
        }
        [$total, $perPage] = $this->detailWindow;
        $pager = Paginator::new()->withPerPage($perPage)->withTotalItems($total)->withPage($this->detailPage);
        $this->detailPage = ($last ? $pager->lastPage() : $pager->firstPage())->page;
    }

    /**
     * The analysis clusters in the view's sort order — the display lens
     * that makes the advertised `t`/`T` keys real: Enter opens the
     * frontmost cluster and ←/→ walk the list in this order. Before this
     * wiring the sort state only ever moved the tip label while the
     * navigation stayed on raw pipeline order — the dead affordance
     * php-dup-finder-once-071 names. A pure read through ViewState's
     * sort door; the analysis state itself is never reordered.
     *
     * @return list<Cluster>
     */
    private function sortedClusters(): array
    {
        return $this->viewState->clusterSort()->apply($this->state->clusters);
    }

    /**
     * Apply a mutation to viewState then return self with no Cmd.
     *
     * @return array{0: Model, 1: \Closure|null}
     */
    private function mutate(\Closure $apply): array
    {
        $apply();
        return [$this, null];
    }

    private function renderBody(): string
    {
        // once-S61 (php-dup-finder-once-070): the viewport is a CEILING, not
        // a suggestion. The old `max(60, cols)` / `max(20, rows)` inflated
        // the layout past small terminals — rows wider than the screen are
        // wrapped by the terminal itself, tearing every border below. A
        // degenerate 0-clipped reading floors at 1 honest cell; it never
        // grows past what the terminal can show.
        $cols = max(1, $this->viewState->cols);
        $rows = max(1, $this->viewState->rows);

        // once-S96 (php-dup-finder-once-120 U-11): every headline count on
        // this line reads singular exactly at one — "1 file · 1 block ·
        // 1 cluster", never "1 files/blocks/clusters". files() was already
        // CountPhrase-routed by the ui-grammar pass; blocks/clusters join
        // the law here (ViewState door, the CountPhrase verbs are out of
        // this step's locks — see the report-row).
        $banner = $this->theme->accent->render(ViewState::clipToCells(sprintf(
            ' phpdup — %s · %s · %s%s',
            CountPhrase::files(count($this->state->files)),
            ViewState::blocks(count($this->state->blocks)),
            ViewState::clusters(count($this->state->clusters)),
            $this->viewState->analysisComplete ? '' : '   ' . $this->spinner->view(),
        ), $cols));

        // Trusted-span seam (php-dup-finder-once-072): pane content enters the
        // box PLAIN and each pane's theme colour rides FlexItem::withStyle(),
        // the one channel FlexBox paints AFTER its per-line
        // Sanitize::untrusted strip. Styling smuggled inline through the
        // content used to be erased by that very sanitizer — the finding's
        // "advertised theme not visible" on the whole pane block. Untrusted
        // data inside a pane is scrubbed at OUR display door (once-024)
        // before the box sees it, so the strip keeps guarding a string we
        // already vouch for; colours and control-scrub coexist by design.
        // once-203 (E-39): the pane TAB ROW is the frame's most visible
        // row, and it used to reach FlexBox wider than the pane's cell
        // budget — the box's own overflow cut is an ellipsis-free hard
        // truncate, so "Preprocessing" arrived as "Preprocessin" at 60
        // cols: the UI's own truncation law broken on its headline. Each
        // tab is clipped HERE, in cells, through the same clipToCells
        // door every other region obeys (so a squeezed label ends in '…').
        // The budgets mirror the vendor's ratio-1 sum contract; the row is
        // built with withGap(1), four items, so gap=1 count=4.
        [$tab0, $tab1, $tab2, $tab3] = ViewState::rowAllocations($cols, 4, 1);
        $panes = FlexBox::row(
            FlexItem::new($this->paneFor(Stage::Scanning, $tab0))->withRatio(1)->withStyle($this->paneStyleFor(Stage::Scanning)),
            FlexItem::new($this->paneFor(Stage::Preprocessing, $tab1))->withRatio(1)->withStyle($this->paneStyleFor(Stage::Preprocessing)),
            FlexItem::new($this->paneFor(Stage::Clustering, $tab2))->withRatio(1)->withStyle($this->paneStyleFor(Stage::Clustering)),
            FlexItem::new($this->paneFor(Stage::Refactoring, $tab3))->withRatio(1)->withStyle($this->paneStyleFor(Stage::Refactoring)),
        )->withGap(1);

        // Panes shrink instead of overflowing: 8 chrome rows (banner + blank
        // + status + sparkline + detail + blanks) reserved, never more rows
        // than the screen has, never fewer than one honest row. The halt
        // panel pays out of that reservation too (once-080, E-38): a
        // budgeted panel is worthless if the pane block still claims rows-8
        // beside it — on a halt the panes have stopped saying anything new,
        // so the panel rows come off the pane allowance first, down to one
        // honest row. With no halt the arithmetic is the historical one.
        $errPanel = $this->renderErrorPanel($cols, $rows);
        $paneRows = max(1, min($rows, $rows - 8 - $this->countRows($errPanel)));

        $statusLine = $this->viewState->analysisComplete ? '' : $this->renderStatusLine($cols);

        $help = $this->viewState->helpExpanded ? $this->helpLine($cols) : '';

        // once-S96 (php-dup-finder-once-120 U-08): a completed run must SAY
        // what it found. The old finish state showed live panes that simply
        // stopped — no verdict sentence, and a zero-cluster run looked
        // identical to a run that found dozens. The verdict is the banner's
        // honest completion twin: CountPhrase-clean, present for BOTH the
        // result ("N clusters found") and the empty ("no duplicates found")
        // outcomes. It is gated off on a halt, where the error panel above
        // already carries the terminal state — a "0 clusters found" verdict
        // under a crash panel would be the once-120 "looks clean while it
        // didn't" class this step exists to close.
        $verdict = ($this->viewState->analysisComplete && $this->pipelineError === null)
            ? $this->verdictLine($cols)
            : '';

        $paneBlock = $panes->render($cols, $paneRows);

        // once-S63 (php-dup-finder-once-132): toasts drain-and-paint on every
        // render — the aged rows leave memory here, the fresh ones arrive on
        // screen. Computing it BEFORE the clamp arms means the drain happens
        // even on frames where the rows are later dropped: eviction is a
        // queue duty, not a decoration.
        $toasts = $this->renderToasts($cols);

        $spark = $this->renderTimingsSparkline($cols);

        $compose = fn(string $detail, string $status, string $sparkRow, string $helpRow, string $toastRows): string =>
            $banner . "\n\n"
            . $errPanel
            . $paneBlock . "\n"
            . $verdict . $status . $sparkRow . $detail . $toastRows . $helpRow;

        // once-S04 (php-dup-finder-once-010): the detail region is BUDGETED
        // before it is rendered, never counted as one row while its body
        // emitted as many rows as the signature wanted (33-row 8-param repro
        // at rows=24 tore the chrome — the clamp below could not help, the
        // detail fragment is not droppable content). The frame census is the
        // exact line count of every other region as painted; what the screen
        // leaves, floored at one honest head row, is the detail budget, and
        // renderDetail fits inside it by fold or by page.
        $frame        = $compose('', $statusLine, $spark, $help, $toasts);
        $detailBudget = max(1, $rows - $this->countRows($frame));

        $detail = $this->viewState->detailClusterId !== null
            ? $this->renderDetail($cols, $detailBudget)
            : $this->tipLine($cols);

        $body = $compose($detail, $statusLine, $spark, $help, $toasts);

        // Vertical clamp that CLAMPS (once-070): too many rows scrolls the
        // terminal and tears the layout below just as badly as too-wide rows
        // wrap. Auxiliary rows drop in least-important order — help, then
        // toasts, then sparkline, then live status — until the paint fits
        // the screen.
        // The halt panel, banner, one pane row and the detail/tip row are
        // the irreducible honest frame (5 rows: banner + blank + pane +
        // detail head + continuation, plus one per error-panel row) and are
        // never dropped; below that floor the terminal scrolls by physical
        // necessity, disclosed in the census as max($rows, 5 + err rows).
        // The detail's share of the frame is now bounded at its own door
        // (once-S04 above), so the cascade can no longer be outrun by an
        // unbounded signature body growing past every arm it has.
        $errRows = $this->countRows($errPanel);
        $census  = static fn(string $b): int => $b === '' ? 0 : count(explode("\n", rtrim($b, "\n")));
        $floor   = 5 + $errRows + ($verdict !== '' ? 1 : 0); // verdict row is never droppable (once-S96)
        if ($census($body) > max($rows, $floor)) {
            $body = $compose($detail, $statusLine, $spark, '', $toasts);
        }
        if ($census($body) > max($rows, $floor)) {
            $body = $compose($detail, $statusLine, $spark, '', '');
        }
        if ($census($body) > max($rows, $floor)) {
            $body = $compose($detail, $statusLine, '', '', '');
        }
        if ($census($body) > max($rows, $floor)) {
            $body = $compose($detail, '', '', '', '');
        }
        return $body;
    }

    /** Screen rows a fragment occupies (trailing newline is a row terminator, not a row). */
    private function countRows(string $fragment): int
    {
        return $fragment === '' ? 0 : count(explode("\n", rtrim($fragment, "\n")));
    }

    /**
     * Toast rows for this paint (once-S63, php-dup-finder-once-132): drains
     * the expired entries out of ViewState and renders the survivors on the
     * theme's warn channel — the end of the queue's write-only mode, the
     * "users see none of it" leg of the finding. Entries were clipped at
     * enqueue time to the width that was live THEN; each row re-clips to the
     * CURRENT viewport so a resize mid-window cannot make a toast wider than
     * the screen (once-070's clamp discipline applies to late arrivals too).
     */
    private function renderToasts(int $cols): string
    {
        $out = '';
        foreach ($this->viewState->drainToasts(($this->nowSeconds)()) as $toast) {
            // Each row opens with its own newline: the detail/tip row above
            // carries no terminator (helpLine follows the same lead-with-\n
            // discipline), so a toast appended bare would ride into that
            // row and double its width. The indent rides INSIDE the clip
            // (the tipLine law): a pad that cannot fit is a wrap in disguise.
            $out .= "\n" . $this->theme->warn->render(ViewState::clipToCells('  ' . $toast, $cols));
        }
        return $out;
    }

    /**
     * Live-task status row: the fixed label segment keeps its cells, the
     * task text (stage-produced, and per the display-door doctrine treated
     * as untrusted content) gets whatever the viewport leaves, clipped in
     * cells so the row always occupies exactly one screen row.
     */
    private function renderStatusLine(int $cols): string
    {
        $label = '▸ ' . $this->state->stage->label();
        // 2 leading + label + 2 separator cells are fixed; the task owns the
        // rest. When the viewport cannot hold even the fixed part plus one
        // task cell, the honest layout drops the row — a row that cannot fit
        // is a guaranteed wrap (php-dup-finder-once-070).
        $fixed = 4 + ViewState::displayWidth($label);
        if ($cols < $fixed + 1) {
            return '';
        }
        $task = ViewState::displayLabel(
            $this->state->currentTask !== '' ? $this->state->currentTask : 'working...',
            ViewState::regionBudget($cols, $fixed, PHP_INT_MAX),
        );

        return "  " . $this->theme->info->render($label)
              . '  ' . $this->theme->muted->render($task) . "\n";
    }

    /**
     * The finish-state verdict row (once-S96, php-dup-finder-once-120 U-08):
     * the honest sentence a completed run ends on — singular-at-one grammar
     * ("1 cluster found"), the empty verdict spelled out ("no duplicates
     * found") — clipped to the viewport like every other row. The ✓ echo is
     * the counterpart the halt's ✗ panel already owns, so the two terminal
     * states read with the same voice (once-S07 exit-seam binding: the
     * screen and the exit code agree).
     */
    private function verdictLine(int $cols): string
    {
        $total   = count($this->state->clusters);
        $verdict = $total === 0
            ? '  ✓ no duplicates found'
            : '  ✓ ' . ViewState::clusters($total) . ' found';
        return $this->theme->info->render(ViewState::clipToCells($verdict, $cols)) . "\n";
    }

    /** Tip row, clipped to the viewport (once-070: the 84-col tip never was). */
    private function tipLine(int $cols): string
    {
        $tip = sprintf(
            '  Tip: ↑/↓ focus · Enter detail · t sort (%s) · T flip dir · h help · q quit',
            $this->viewState->sortMode . ':' . $this->viewState->sortDirection,
        );
        // The indent rides INSIDE the clip so even a 1-cell viewport gets a
        // 1-cell row — a pad that cannot fit is a line-break in disguise.
        return $this->theme->muted->render(ViewState::clipToCells($tip, $cols));
    }

    /** Key-help row, clipped to the viewport (once-070: the 190-col row never was). */
    private function helpLine(int $cols): string
    {
        return "\n" . $this->theme->muted->render(ViewState::clipToCells('  ' .
            'Keys: ↑/↓ cycle focused pane · ←/→ navigate detail · Enter expand · PgUp/PgDn page detail · Home/End first/last detail page · Esc collapse · t cycle sort (impact/members/block-size/lines/similarity/confidence/name) · T flip asc/desc · h toggle help · Ctrl+C / q quit · Ctrl+Z suspend the dashboard to the background (SIGTSTP semantics; the shell\'s fg resumes it)',
            $cols,
        ));
    }

    /**
     * Error panel (once-S07): the halted pipeline's reason rendered loudly
     * under the banner in the same "phpdup: " shape the CLI writes on
     * stderr. Each source line of the message is display-sanitized and
     * WORD-WRAPPED (not clipped) at the panel width, so multi-line remedies
     * — the CandidateBudgetException "Ways forward:" advice — stay readable
     * at 80 columns instead of losing their tail to a clip.
     *
     * Row budget (once-080, E-38): the whole list is no longer emitted
     * unconditionally. A 25-remedy halt used to paint a 125-row frame on a
     * 24-row screen — the terminal's own scroll pushed the ✗-headline (the
     * row that names WHAT halted) off the top, and the clamp cascade could
     * not save it: the cascade treats the panel as irreducible floor
     * ("5 + err rows"), so the budget belongs AT THE PANEL'S DOOR, not in
     * the arms that drop the droppable rows. Collapsed posture keeps the
     * headline plus (frame height - chrome - headline/blank) wrapped remedy
     * rows and replaces the overflow with one "+N more (h to see)" marker
     * row; 'h' on a halted run flips the expansion posture and every remedy
     * is painted again (the marker's promise, kept).
     */
    private function renderErrorPanel(int $cols, int $rows): string
    {
        if ($this->pipelineError === null) {
            return '';
        }
        // First line shares the row with the '✗ phpdup: ' head, so the wrap
        // budget is the viewport minus that head. The old `max(20, cols-24)`
        // alone could hand a narrow terminal a WIDER budget than the screen
        // minus its head (once-070) — min() now also caps at $cols - head,
        // while the generous 24-col inset survives as the comfort ceiling it
        // always wanted to be (php-dup-finder-once-070).
        $headPrefix = '✗ phpdup: ';
        $width = max(1, min(
            $cols - ViewState::displayWidth($headPrefix),
            max(20, $cols - 24),
        ));
        $displayLines = [];
        foreach (explode("\n", $this->pipelineError) as $sourceLine) {
            foreach (self::wrapToCells(ViewState::displaySafe($sourceLine), $width) as $wrapped) {
                $displayLines[] = $wrapped;
            }
        }
        $head = array_shift($displayLines) ?? '';
        // Budget the REMEDY rows: the panel's total census is its leading
        // blank + the ✗-headline + these, and it may never exceed the rows
        // the screen has left after the rest of the frame (the same chrome
        // count the cascade floor uses). The marker row claims one of the
        // budgeted slots — a budget spent entirely on content could not
        // confess that more content exists.
        if (!$this->errorPanelExpanded) {
            $capacity = max(self::HALT_PANEL_MIN_ROWS, $rows - self::HALT_PANEL_CHROME_ROWS) - 2;
            if (count($displayLines) > $capacity) {
                $shown  = max(0, $capacity - 1);
                $hidden = count($displayLines) - $shown;
                $displayLines   = array_slice($displayLines, 0, $shown);
                $displayLines[] = sprintf('+%d more (h to see)', $hidden);
            }
        }
        // Both rows ride a final viewport clip covering their prefixes, so
        // the panel can never emit an over-wide line even at degenerate
        // widths (the wrap budget already guarantees it for sane screens).
        $out = "\n" . $this->theme->error->render(
            ViewState::clipToCells($headPrefix . $head, $cols),
        ) . "\n";
        foreach ($displayLines as $line) {
            $out .= $this->theme->error->render(ViewState::clipToCells('  ' . $line, $cols)) . "\n";
        }
        return $out . "\n";
    }

    /**
     * Greedy word-wrap into display-cell-sized lines. Every word survives —
     * a word wider than the line is the only thing that gets clipped.
     *
     * @return list<string>
     */
    private static function wrapToCells(string $text, int $width): array
    {
        if ($text === '') {
            return [''];
        }
        $words = preg_split('/ +/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines   = [];
        $current = null;
        foreach ($words as $word) {
            $word = ViewState::clipToCells($word, $width);
            if ($current === null) {
                $current = $word;
                continue;
            }
            if (ViewState::displayWidth($current . ' ' . $word) <= $width) {
                $current .= ' ' . $word;
                continue;
            }
            $lines[]   = $current;
            $current   = $word;
        }
        $lines[] = $current ?? '';
        return $lines;
    }

    private function renderTimingsSparkline(int $cols): string
    {
        if ($this->stageDurations === []) {
            return '';
        }
        // The label owns its 15 cells first (2 leading + 'elapsed NNN.NNs '),
        // the plot takes what the viewport leaves up to its ideal 40 — a
        // clamp that clamps: at 40 cols the plot renders 25 cells, not the
        // old floor-inflated 10-on-a-20-col-screen row that never fit
        // anywhere (php-dup-finder-once-070).
        // once-S96 (php-dup-finder-once-120 U-07): the figure is the frozen-
        // aware elapsed ticker — live while pumping, stamped at completion —
        // not a raw clock read that kept counting up over a finished run.
        $elapsedLabel = sprintf('elapsed %5.2fs ', $this->elapsedSeconds());
        if ($cols < 2 + ViewState::displayWidth($elapsedLabel) + 1) {
            return ''; // label + one plot cell cannot coexist on this row
        }
        $labelClipped = ViewState::clipToCells($elapsedLabel, ViewState::regionBudget($cols, 2, PHP_INT_MAX));
        $plotWidth    = ViewState::regionBudget($cols, 2 + ViewState::displayWidth($labelClipped), 40);
        $sparkline    = Sparkline::new($this->stageDurations, $plotWidth);
        return '  ' . $this->theme->muted->render($labelClipped) . $sparkline->view() . "\n";
    }

    /**
     * Pane content crossing the FlexBox border as PLAIN text — every arm
     * built from display-safe data, no SGR embedded. The cell's theme colour
     * rides the trusted withStyle channel instead ({@see self::paneStyleFor()},
     * php-dup-finder-once-072): an inline `->render()` here used to be
     * stripped by the box's own sanitizer and arrive monochrome.
     *
     * once-203 (E-39): $tabCells is the pane's real cell budget in the
     * four-pane row ({@see ViewState::rowAllocations()} computes it). The
     * tab line — focus marker included, the pad-inside-clip law every
     * clipped row follows — goes through {@see ViewState::clipToCells()}
     * so a squeezed label ends in the frame's shared '…' instead of the
     * box's silent mid-word hard truncate.
     */
    private function paneFor(Stage $stage, int $tabCells): string
    {
        $focused = $this->viewState->focusedStage() === $stage;
        // The focus marker is a glyph, not a colour: the ▸/blank distinction
        // is what the pane actually showed even before the seam (the accent
        // SGR around it never survived the box strip).
        $marker  = $focused ? '▸ ' : '  ';
        $label   = ViewState::clipToCells($marker . $stage->label(), $tabCells);

        // allowedKinds are config-file strings — semi-untrusted data. The
        // box strip used to be their only scrub; they now cross our display
        // door first, so hostile bytes surface as caret notation like every
        // other region instead of vanishing silently.
        $kindFilter = $this->state->config->allowedKinds === []
            ? ''
            : "\nfiltering: " . implode(', ', array_map(
                static fn(string $kind): string => ViewState::displaySafe($kind),
                $this->state->config->allowedKinds,
            ));

        $body = match ($stage) {
            // once-002 (E-40): the pane count cells join the headline banner
            // under CountPhrase law — a one-path first frame reads '1 path',
            // never '1 paths'. cells: [1] paths, [2] blocks, [3] parse errors,
            // [4] clusters (+ the candidate-pairs denominator, same line).
            Stage::Scanning => sprintf(
                "%s\n%s%s",
                CountPhrase::files($this->state->totalFiles),
                CountPhrase::phrase(count($this->state->config->paths), 'path'),
                $kindFilter,
            ),
            Stage::Preprocessing => sprintf(
                "%s\n%d reused · %d processed\n%s",
                CountPhrase::phrase(count($this->state->blocks), 'block'),
                $this->state->reusedFiles,
                $this->state->processedFiles,
                CountPhrase::phrase($this->state->parseErrors, 'parse error'),
            ),
            Stage::Clustering => $this->state->candidatePairs > 0
                ? sprintf(
                    "%s\n%d / %d %s\n%.2fs",
                    CountPhrase::phrase(count($this->state->clusters), 'cluster'),
                    $this->state->scoredPairs,
                    $this->state->candidatePairs,
                    CountPhrase::noun($this->state->candidatePairs, 'pair'),
                    $this->state->timings['cluster'] ?? 0.0,
                )
                : sprintf(
                    "%s\n%.2fs",
                    CountPhrase::phrase(count($this->state->clusters), 'cluster'),
                    $this->state->timings['cluster'] ?? 0.0,
                ),
            Stage::Refactoring => $this->refactorPaneBody(),
            default => '',
        };

        $debugSection = '';
        if ($focused && $this->state->debugIndex > 0) {
            $debugLines = [];
            $count = min(5, $this->state->debugIndex);
            for ($i = 0; $i < $count; $i++) {
                $idx = ($this->state->debugIndex - 1 - $i + PipelineState::DEBUG_BUFFER_SIZE) % PipelineState::DEBUG_BUFFER_SIZE;
                if (isset($this->state->debugMessages[$idx])) {
                    $debugLines[] = $this->state->debugMessages[$idx];
                }
            }
            if ($debugLines !== []) {
                // Debug breadcrumbs embed scanned paths — the most
                // untrusted text in the pane. They cross ViewState's door
                // (escape-first, visible notation) before the box sees them
                // (php-dup-finder-once-024's boundary contract, once-072's
                // coexistence requirement: scrub at our door, colour on the
                // trusted channel — both properties hold at once).
                $debugSection = "\ndebug:\n" . implode("\n", array_map(
                    static fn(string $msg): string => '  ' . ViewState::displaySafe($msg),
                    $debugLines
                ));
            }
        }

        return $label . "\n" . $body . $debugSection;
    }

    /**
     * The pane's colour as bare SGR parameters — the trusted-span seam of
     * php-dup-finder-once-072. `FlexItem::withStyle()` is the one styling
     * channel FlexBox paints downstream of its per-line
     * `Sanitize::untrusted` strip (and admits only a digits-and-semicolons
     * parameter string, validated at the vendor setter), so the theme's
     * Style must arrive as DATA through that door rather than as inline
     * escapes inside the content. Focused pane = info (bright), unfocused =
     * muted (faint): the same visual hierarchy the head-line styling
     * advertised, now actually visible. A plain theme derives `''` — no
     * style, honest; an unfoldable shape fails safe to the same.
     */
    private function paneStyleFor(Stage $stage): string
    {
        return ViewState::trustedStyle(
            $this->viewState->focusedStage() === $stage
                ? $this->theme->info
                : $this->theme->muted
        );
    }

    /**
     * Refactor pane body — switches between live "X / Y refactored" while the
     * refactor stage is running and a static final count once we've moved on
     * (Ranker can filter clusters in ReportStage, so the live numerator can
     * exceed the post-report cluster count otherwise).
     */
    private function refactorPaneBody(): string
    {
        $refactored = $this->state->refactoredClusters;
        $duration   = $this->state->timings['refactor'] ?? 0.0;
        $stageIdx   = $this->state->stage->index();
        $refactorIdx = Stage::Refactoring->index();
        $isLiveOrEarlier = !$this->viewState->analysisComplete && $stageIdx <= $refactorIdx;
        if ($isLiveOrEarlier) {
            $total = count($this->state->clusters);
            return sprintf("%d / %d refactored\n%.2fs", $refactored, $total, $duration);
        }
        return sprintf("%d refactored\n%.2fs", $refactored, $duration);
    }

    /**
     * Detail region: the cluster head row plus the signature body, painted
     * inside the hard screen-row budget $maxRows handed down by
     * {@see self::renderBody()} (once-S04, php-dup-finder-once-010 — the pane
     * used to count as one frame row while an 8-parameter signature emitted
     * 33 and tore the chrome below it). Overflow is never silently
     * truncated: the collapsed posture shows the budget's head rows plus a
     * "… +N rows · Enter expand" fold row; the expanded posture pages the
     * body through the upstream {@see Paginator}'s slice arithmetic
     * (gate-11's adoption arm, once-142's homesteading ruling — src/Cli/Pager
     * is the $PAGER subprocess spawner and cannot window rows, so the pane
     * builds on the widgets Paginator; the once-S166 Pager-consolidation
     * dependency is noted in the impl report, not resolved here).
     */
    private function renderDetail(int $cols, int $maxRows): string
    {
        $id = $this->viewState->detailClusterId;
        foreach ($this->state->clusters as $c) {
            if ($c->id !== $id) {
                continue;
            }
            // The signature is composed from SCANNED source (member
            // names, parameter lists): it crosses the display door and
            // is clipped in cells like every other region — escape
            // first, then measure (php-dup-finder-once-070,
            // once-024's boundary contract).
            $sig  = $c->signature ?? '<no signature>';
            // once-002 (E-40): cell [5] members — the detail head singularizes
            // at one member like every other count on the face.
            $head = ViewState::displaySafe(sprintf(
                '  Cluster %s — %s, similarity %.2f, impact %d',
                $c->id,
                CountPhrase::phrase(count($c->members), 'member'),
                $c->similarity,
                $c->impact,
            ));
            $sigCells = max(1, $cols - 2);
            $sigLines = [];
            foreach (explode("\n", $sig) as $sigLine) {
                // Outer clip covers the indent at sub-3-col viewports,
                // where a fixed 2-space pad is itself an overflow row.
                $sigLines[] = ViewState::clipToCells(
                    "  " . ViewState::displayLabel($sigLine, $sigCells),
                    $cols,
                );
            }
            return $this->composeDetail($head, $sigLines, $cols, $maxRows);
        }
        $this->detailWindow = null;
        return ViewState::clipToCells('  (cluster not found)', $cols);
    }

    /**
     * Assemble the bounded detail region (once-S04): head, window, one
     * honest indicator row — never more than $maxRows screen rows in any
     * posture, at any viewport size. The indicator is dropped ONLY when the
     * full body already fits, so a hidden row is always disclosed.
     *
     * @param list<string> $sigLines body rows, already display-sanitized and cell-clipped
     */
    private function composeDetail(string $head, array $sigLines, int $cols, int $maxRows): string
    {
        $headClip = ViewState::clipToCells($head, $cols);
        $total    = count($sigLines);

        if ($total <= max(0, $maxRows - 1)) {
            // The whole body fits — no fold, no page, no cursor to carry.
            $this->detailWindow = null;
            $this->detailPage   = 0;
            return $total === 0 ? $headClip : $headClip . "\n" . implode("\n", $sigLines);
        }

        // Overflowing. Count of body rows this frame may show: the budget
        // minus the head, minus the indicator row the law requires.
        $bodyRows = $maxRows - 2;

        if ($maxRows <= 1) {
            // Only the head row fits: the disclosure rides inline on it —
            // one screen row, still never a silent truncation.
            $this->detailWindow = null;
            $this->detailPage   = 0;
            // once-002 (E-40): cell [6] hidden rows — the overflow fold
            // singularizes at one row like every other count on the face.
            return ViewState::clipToCells($head . ' · +' . $total . ' ' . CountPhrase::noun($total, 'row') . ' hidden', $cols);
        }

        if (!$this->detailExpanded || $bodyRows <= 0) {
            // Collapsed posture (and any geometry too short to page — the
            // cursor is not even consulted): first rows + a fold disclosure.
            $shown   = $bodyRows > 0 ? array_slice($sigLines, 0, $bodyRows) : [];
            $hidden  = $total - count($shown);
            // N1 (E-40 r1): the overflow gate above guarantees hidden >= 2 on
            // this leg, so the singular 'row' spelling is geometry-unreachable
            // today — CountPhrase keeps it (and is correct per-venue) for any
            // future geometry that could surface +1 here.
            $fold    = '  … +' . $hidden . ' ' . CountPhrase::noun($hidden, 'row') . ($bodyRows > 0 ? ' · Enter expand' : ' hidden');
            $this->detailWindow = null;
            $this->detailPage   = 0;
            $out = $headClip;
            if ($shown !== []) {
                $out .= "\n" . implode("\n", $shown);
            }
            return $out . "\n" . ViewState::clipToCells($fold, $cols);
        }

        // Expanded posture: a page of the body, windowed by the upstream
        // Paginator — slice bounds, page clamping and the "2/6" view are
        // all ITS arithmetic, not a re-implementation (once-142 adopt law).
        $pager = Paginator::new()
            ->withPerPage($bodyRows)
            ->withTotalItems($total)
            ->withPage($this->detailPage);
        $this->detailPage   = $pager->page;                 // clamp to live geometry
        $this->detailWindow = [$total, $bodyRows];          // arithmetic for the key handler
        [$start, $end]      = $pager->sliceBounds();
        $shown              = array_slice($sigLines, $start, $end - $start);
        $indicator          = sprintf(
            '  rows %d-%d of %d · page %s · PgUp/PgDn · Esc collapse',
            $start + 1,
            $end,
            $total,
            $pager->withType(PagerType::Arabic)->view(),
        );
        $out = $headClip;
        if ($shown !== []) {
            $out .= "\n" . implode("\n", $shown);
        }
        return $out . "\n" . ViewState::clipToCells($indicator, $cols);
    }
}
