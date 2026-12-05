<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Tui\Msg\StagePumpedMsg;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Style\Style;

/**
 * shell-S14 (php-dup-finder-shell-013): frame-rate floor for repaints +
 * memoized ViewState::trustedStyle().
 *
 * The invariant is CONTENT IDENTITY: coalescing changes WHEN a pump
 * dispatch fires and HOW MANY yields it carries, never WHAT a frame at a
 * given model position paints. These pins drive the model through an
 * injected clock (no sleeps, no wall time) and compare rendered frame
 * bodies byte-for-byte across the two repaint regimes.
 *
 * Regimes:
 *  - paint-per-yield (the pre-floor behaviour): pumps are fed one plain
 *    StagePumpedMsg at a time and every dispatch is followed by a view().
 *  - coalesced (the floor): a pump arriving inside the floor window
 *    re-arms through Cmd::tick(remaining) and its arrival may carry up to
 *    PhpdupModel::PUMPS_PER_FRAME yields.
 * Every coalesced-painted body must be a byte-identical member of the
 * paint-per-yield stream (dropped intermediates are allowed by the plan);
 * the FINAL frame must be exact.
 */
final class FrameFloorTest extends TestCase
{
    /** Mutable fake clock — the model's only time source in these tests. */
    private static function clockAt(float $t): \stdClass
    {
        $clock = new \stdClass();
        $clock->t = $t;
        return $clock;
    }

    /** Model over a generator, sized viewport (the live terminal shape). */
    private function hotModel(int $steps, float $startT = 1000.0): array
    {
        [$model, $clock, $consumed] = $this->bareModel($steps, $startT);
        $model->update(new WindowSizeMsg(92, 28)); // the boot geometry msg
        return [$model, $clock, $consumed];
    }

    /** Same, without the resize msg — headless viewports keep 0-delay pumps. */
    private function bareModel(int $steps, float $startT = 1000.0): array
    {
        $clock    = self::clockAt($startT);
        $consumed = new \stdClass();
        $consumed->n = 0;
        $state    = new PipelineState(Config::defaults([__DIR__]));
        $factory  = static function () use ($steps, $state, $consumed): array {
            $gen = (static function () use ($steps, $state, $consumed): \Generator {
                for ($i = 1; $i <= $steps; $i++) {
                    $state->processedFiles = $i;
                    $consumed->n           = $i;
                    yield Stage::Scanning;
                }
            })();
            return [$gen, $state];
        };
        $model = new PhpdupModel(
            $state,
            new ViewState(),
            TuiRunner::resolveTheme('plain'),
            $factory,
            static fn(): float => (float) $clock->t,
        );
        return [$model, $clock, $consumed];
    }

    /** Run a returned Cmd and return the Msg it schedules (TickRequest). */
    private function tickOf(\Closure $cmd): TickRequest
    {
        $msg = $cmd();
        $this->assertInstanceOf(TickRequest::class, $msg);
        return $msg;
    }

    // ── acceptance 1a: repaint requests landing on a pending paint defer ──

    public function testPumpLandingWithPaintBacklogDefersToTheFloorBoundary(): void
    {
        [$model, $clock] = $this->hotModel(40);
        $model->init();    // build the iterator (batch cmd unused — dispatch legs drive it)
        $model->view();   // the boot paint (runtime renders the first frame pre-loop)
        $clock->t += 0.002;

        // A pump arriving 2ms after that paint: the runtime still has the
        // dispatch it must render, so the NEXT repaint request must NOT
        // land immediately — it schedules the remaining floor time.
        $cmd = $this->tickOf($model->update(new StagePumpedMsg())[1]);
        $this->assertEqualsWithDelta(
            PhpdupModel::FRAME_FLOOR_SECONDS - 0.002,
            $cmd->seconds,
            1e-9,
            'a request on a pending paint schedules Cmd::tick(remaining), not a fresh repaint',
        );
        $this->assertGreaterThan(0.0, $cmd->seconds);

        // The deferred arrival is a COALESCED pump: it carries the catch-up
        // budget so analysis does not serialize on the paint floor —
        // several pump steps per frame (the plan's parenthetical).
        $this->assertTrue(($cmd->produce)()->coalesced);
    }

    public function testCoalescedArrivalAdvancesMultipleYieldsPerFrame(): void
    {
        [$model, $clock, $consumed] = $this->hotModel(60);
        $model->init();                    // build the iterator
        $model->view();                    // boot paint
        $clock->t += 0.001;
        $model->update(new StagePumpedMsg());           // one yield, backlog raised
        $cmd = $this->tickOf($model->update(new StagePumpedMsg())[1]);
        $this->assertGreaterThan(0.0, $cmd->seconds);   // deferred
        $coalescedMsg = ($cmd->produce)();
        $this->assertTrue($coalescedMsg->coalesced);

        $before = $consumed->n;
        $model->update($coalescedMsg);                  // catch-up dispatch
        $advanced = $consumed->n - $before;

        $this->assertGreaterThan(1, $advanced, 'a coalesced pump covers multiple yields in one dispatch');
        $this->assertLessThanOrEqual(PhpdupModel::PUMPS_PER_FRAME, $advanced);
    }

    // ── acceptance 1b: no pending paint keeps the immediate chain ──────────

    public function testNoPaintBacklogKeepsTheHistoricImmediateChain(): void
    {
        // Headless (zero-sized viewport — no repaints worth flooring) AND
        // with the clock past the floor after a paint, dispatches re-arm at
        // 0.0 exactly as before shell-S14. This is the contract the live
        // TuiRunnerTest halts rely on ("0-delay pump ticks").
        [$model, $clock, $consumed] = $this->bareModel(40);
        $model->init();                    // build the iterator
        $model->view();                    // paints are free here — no backlog
        $clock->t += 0.050;                // (belt: also past any floor)
        $cmd = $this->tickOf($model->update(new StagePumpedMsg())[1]);
        $this->assertSame(0.0, $cmd->seconds, 'no pending paint means the chain is exactly the historic immediate one');
        $this->assertFalse(($cmd->produce)()->coalesced);

        // A plain (non-coalesced) dispatch still advances exactly one yield.
        $before = $consumed->n;
        $model->update(new StagePumpedMsg());
        $this->assertSame($before + 1, $consumed->n);
    }

    // ── acceptance 2: paint CONTENT unchanged — frame census ───────────────

    /**
     * Pull the pump TickRequest out of a returned Cmd — init() batches the
     * spinner chain with the pump, mid-run returns are bare TickRequests.
     */
    private function pumpTickOf(\Closure $cmd): TickRequest
    {
        $msg = $cmd();
        if ($msg instanceof BatchMsg) {
            foreach ($msg->cmds as $inner) {
                $req = $inner();
                if ($req instanceof TickRequest && ($req->produce)() instanceof StagePumpedMsg) {
                    return $req;
                }
            }
            $this->fail('batch carried no pump TickRequest');
        }
        $this->assertInstanceOf(TickRequest::class, $msg);
        return $msg;
    }

    /**
     * Regime B driver (the floor): the chain self-feeds through produce()
     * only — exactly how sugar-core arms TickRequests — honouring each
     * delay on the shared fake clock, painting after every dispatch.
     * Returns the painted bodies in order.
     *
     * @return array{0: list<string>, 1: \stdClass}
     */
    private function driveCoalesced(int $steps): array
    {
        [$model, $clock, $consumed] = $this->hotModel($steps);
        $next    = $model->init();
        $this->assertNotNull($next, 'init arms the pump chain');
        $stream  = [];
        $guard   = 0;
        while (true) {
            if (++$guard > 200) {
                $this->fail('coalesced chain did not terminate');
            }
            $tick = $this->pumpTickOf($next);
            $clock->t += $tick->seconds;
            [$ignored, $next] = $model->update(($tick->produce)());
            $stream[] = $model->view()->body;   // the frame tick sees this dispatch's state
            if ($next === null) {
                $this->assertTrue($model->viewState->analysisComplete, 'a null pump cmd means completion');
                return [$stream, $consumed];
            }
        }
    }

    /**
     * Blank the elapsed ticker ("elapsed %5.2fs") in a painted body. The
     * two repaint regimes take different wall time BY DEFINITION, so the
     * ticker is the one surface where coalescing may legitimately show
     * different digits; every other byte of the frame — pane layout,
     * counts, ordering, chrome — must be identical. (The out-of-process
     * PTY harness applies the same normalization for the same reason.)
     */
    private static function withoutTicker(string $body): string
    {
        return preg_replace('/elapsed\s+\d+\.\d+s/', 'elapsed T', $body);
    }

    /**
     * The census over the full stream: every coalesced-painted frame is a
     * byte-identical member of the paint-per-yield stream (dropped
     * intermediates are the point), and the chain terminates by completion
     * with every yield consumed.
     */
    public function testCoalescedFrameStreamIsByteIdenticalSubsequenceOfPerYieldStream(): void
    {
        $steps = 40;

        // Regime A: paint per yield — plus the one exhaustion dispatch that
        // flips completion (valid() only turns false on the step PAST the
        // last yield; the coalesced chain reaches it inside its drain).
        [$modelA, , $consumedA] = $this->hotModel($steps);
        $modelA->init();
        $streamA = [];
        for ($i = 0; $i <= $steps; $i++) {
            $modelA->update(new StagePumpedMsg());
            $streamA[] = self::withoutTicker($modelA->view()->body);
        }
        $this->assertCount($steps + 1, $streamA);
        $this->assertSame($steps, $consumedA->n);

        // Regime B: paint per (coalesced) dispatch.
        [$streamB, $consumedB] = $this->driveCoalesced($steps);
        $streamB = array_map([self::class, 'withoutTicker'], $streamB);
        $this->assertSame($steps, $consumedB->n, 'coalescing must not skip analysis work');
        $this->assertLessThan(count($streamA), count($streamB), 'fewer repaints than yields — that is the cure');
        foreach ($streamB as $frame) {
            $this->assertContains($frame, $streamA, 'a coalesced frame must be byte-identical to its paint-per-yield twin');
        }
    }

    /** Same census, final-frame leg: the LAST painted body is exact across regimes. */
    public function testCoalescedFinalFrameIsExact(): void
    {
        $steps = 40;

        [$modelA] = $this->hotModel($steps);
        $modelA->init();
        $lastA = '';
        for ($i = 0; $i <= $steps; $i++) {   // +1: exhaustion dispatch (see census above)
            $modelA->update(new StagePumpedMsg());
            $lastA = $modelA->view()->body;
        }

        [$streamB] = $this->driveCoalesced($steps);
        $lastB = $streamB[count($streamB) - 1];

        $this->assertNotSame('', $lastA);
        $this->assertSame(
            self::withoutTicker($lastA),
            self::withoutTicker($lastB),
            'final frame is byte-identical across repaint regimes (ticker digits excepted)',
        );
    }

    // ── acceptance 1c: trustedStyle memoization ───────────────────────────

    public function testTrustedStyleMemoizesPerStyleIdentity(): void
    {
        // Bold is an unconditional attribute — the derivation answer is
        // environment-independent, so the memo seam is visible everywhere.
        $style = Style::new()->bold();

        $before = ViewState::trustedStyleDerivations();
        $first  = ViewState::trustedStyle($style);
        $again  = ViewState::trustedStyle($style);
        $third  = ViewState::trustedStyle($style);
        $after  = ViewState::trustedStyleDerivations();

        $this->assertNotSame('', $first, 'a colourful style folds to parameters');
        $this->assertSame($first, $again);
        $this->assertSame($first, $third);
        $this->assertSame($before + 1, $after, 'repeats are served from the memo: exactly one probe-derivation per Style');
    }

    public function testTrustedStyleMemoKeysOnIdentityNotValue(): void
    {
        // Two DISTINCT objects with identical composition must NOT share the
        // memo slot (identity key — no value-collision class): each pays its
        // own derivation, and both derivations agree byte-for-byte.
        $a = Style::new()->bold()->italic();
        $b = Style::new()->bold()->italic();
        $this->assertNotSame($a, $b, 'builder chains mint distinct instances (the premise of this pin)');

        $before = ViewState::trustedStyleDerivations();
        $sa     = ViewState::trustedStyle($a);
        ViewState::trustedStyle($a);
        $sb     = ViewState::trustedStyle($b);
        $mid    = ViewState::trustedStyleDerivations();
        ViewState::trustedStyle($b);
        $after  = ViewState::trustedStyleDerivations();

        $this->assertSame($sa, $sb, 'value-identical styles derive value-identical parameters');
        $this->assertSame($before + 2, $mid, 'two identities, two derivations');
        $this->assertSame($mid, $after, 'repeats of either identity still memo-hit');
    }

    public function testUnstyledAndPlainThemeAnswersMemoizeToo(): void
    {
        // The honest no-op answers (probe renders nothing) are memo values
        // like any other — '' is a real cached result, not a cache miss
        // (offsetExists discipline).
        $before = ViewState::trustedStyleDerivations();
        $this->assertSame('', ViewState::trustedStyle(Style::new()));
        $this->assertSame('', ViewState::trustedStyle(Style::new()));
        $plainTheme = TuiRunner::resolveTheme('plain')->info;
        $this->assertSame('', ViewState::trustedStyle($plainTheme));
        $this->assertSame('', ViewState::trustedStyle($plainTheme));
        $this->assertSame($before + 3, ViewState::trustedStyleDerivations(), 'three identities, three derivations, all served on repeat');
    }

    // ── floor constant honesty ─────────────────────────────────────────────

    public function testFrameFloorLandsInsideTheFindingsBand(): void
    {
        $this->assertGreaterThanOrEqual(0.016, PhpdupModel::FRAME_FLOOR_SECONDS);
        $this->assertLessThanOrEqual(0.033, PhpdupModel::FRAME_FLOOR_SECONDS);
        $this->assertGreaterThan(1, PhpdupModel::PUMPS_PER_FRAME, 'the floor coalesces, it does not serialize');
    }
}
