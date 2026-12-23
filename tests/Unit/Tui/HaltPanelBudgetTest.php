<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\CandidateBudgetException;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\RawMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * once-080 + once-086 (E-38): the halt panel is BUDGETED and a resize
 * RE-HOMES.
 *
 * The finding's repro: a 25-remedy halt on a 24-row screen painted a
 * 125-row frame — the terminal's own scroll carried the ✗-headline off the
 * top, so the halt screen hid the one row that names WHAT halted, and the
 * clamp cascade could not save it (the panel is irreducible floor there).
 * These pins hold the collapsed panel inside (height - chrome) with a
 * "+N more (h to see)" marker that 'h' on a halted run must keep its
 * promise on, and they pin the resize leg's cursor-home + erase-screen
 * bytes (the seam contract sugar-core's vendor resize arm never emits —
 * a repo-side cure, unit-pinned without a PTY).
 */
final class HaltPanelBudgetTest extends TestCase
{
    /** Screen rows the whole paint occupies (same census the clamp uses). */
    private static function census(string $body): int
    {
        return $body === '' ? 0 : count(explode("\n", rtrim($body, "\n")));
    }

    /** @return list<string> */
    private static function lines(string $body): array
    {
        return explode("\n", rtrim($body, "\n"));
    }

    /** 0-based row of the ✗-headline, or -1 when it was never painted. */
    private static function headlineIndex(string $body): int
    {
        foreach (self::lines($body) as $i => $line) {
            if (str_contains($line, '✗ phpdup:')) {
                return $i;
            }
        }
        return -1;
    }

    /**
     * Halted model: reason line + N one-row remedies ("r1".."rN"), each
     * short enough to stay a single display row at sane widths, so the
     * budget arithmetic below is exact rather than wrap-dependent.
     */
    private static function buildHaltModel(int $cols, int $rows, int $remedies): PhpdupModel
    {
        $state = new PipelineState(Config::defaults([__DIR__]));
        $view  = new ViewState();
        $view->cols             = $cols;
        $view->rows             = $rows;
        $view->analysisComplete = true;

        $model = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));
        // The head is deliberately short enough to stay ONE display row even
        // at cols=40 (wrap width ~20 there): the budget arithmetic pinned
        // below counts remedy rows, and a wrapping head would add a
        // continuation row without being one.
        $model->pipelineError = "budget exhausted\n"
            . implode("\n", array_map(
                static fn(int $i): string => 'r' . $i,
                range(1, $remedies),
            ));

        return $model;
    }

    // ── once-080: row budget within the frame height ──

    public function testHaltPanelIsBudgetedToTheFrameHeight(): void
    {
        $model = self::buildHaltModel(80, 24, 25);
        $body  = $model->view()->body;

        $this->assertLessThanOrEqual(
            24,
            self::census($body),
            'a 25-remedy halt at rows=24 must fit the screen — the PRE state painted 125 rows',
        );
    }

    public function testHeadlineSurvivesTheBudget(): void
    {
        $model = self::buildHaltModel(80, 24, 25);
        $body  = $model->view()->body;
        $index = self::headlineIndex($body);

        $this->assertGreaterThanOrEqual(0, $index, 'the ✗-headline row is painted');
        // A frame inside the height shows every row it carries; the headline
        // sits near the TOP (index 3), which is exactly where the un-budgeted
        // panel's scroll used to bury it.
        $this->assertLessThan(24, $index, 'the ✗-headline is on the visible screen');
    }

    public function testRemediesAreClippedWithAnHonestMarker(): void
    {
        $model = self::buildHaltModel(80, 24, 25);
        $lines = self::lines($model->view()->body);

        // rows=24: panel budget 24-5=19 rows = blank + headline + 17 content,
        // and the marker claims the last content slot — 16 remedies shown,
        // 25-16=9 disclosed as hidden.
        $this->assertContains('  r1', $lines, 'the first remedies survive inside the budget');
        $this->assertContains('  r16', $lines, 'remedies fill the budget up to the marker row');
        $this->assertNotContains('  r17', $lines, 'the overflow is not painted');
        $this->assertContains('  +9 more (h to see)', $lines, 'the overflow is DISCLOSED, not amputated silently');
    }

    public function testMarkerCountTracksTheRemedyLength(): void
    {
        $model = self::buildHaltModel(80, 24, 40);
        $lines = self::lines($model->view()->body);

        $this->assertContains('  +24 more (h to see)', $lines);
        $this->assertNotContains('  r17', $lines);
    }

    public function testShortHaltsNeedNoMarker(): void
    {
        $model = self::buildHaltModel(80, 24, 3);
        $body  = $model->view()->body;
        $lines = self::lines($body);

        $this->assertLessThanOrEqual(24, self::census($body));
        foreach (['  r1', '  r2', '  r3'] as $remedy) {
            $this->assertContains($remedy, $lines, 'fits-inside means ALL of it is inside');
        }
        $this->assertSame([], preg_grep('/more \\(h to see\\)/', $lines), 'no overflow, no marker');
    }

    public function testTinyTerminalKeepsTheHeadlineAndDisclosesTheRest(): void
    {
        $model  = self::buildHaltModel(40, 6, 25);
        $body   = $model->view()->body;
        $lines  = self::lines($body);
        $census = self::census($body);

        // rows=6 cannot host even the minimum honest frame (5 chrome + 3
        // panel rows) without scrolling — the cascade already discloses
        // that as physical necessity. The law these pins hold: the frame
        // never exceeds the FLOOR (5 + panel rows), and the ✗-headline sits
        // inside the bottom-anchored window the terminal actually shows.
        $this->assertLessThanOrEqual(8, $census, 'bounded by the disclosed floor 5 + 3 panel rows');
        $index = self::headlineIndex($body);
        $this->assertGreaterThanOrEqual(0, $index);
        $this->assertGreaterThanOrEqual(
            $census - 6,
            $index,
            'the headline survives inside the visible window even on a screen too small for the honest floor',
        );
        $this->assertContains('  +25 more (h to see)', $lines, 'no remedy fits, yet none is silently gone');
    }

    // ── once-080: 'h' on a halted run opens the full panel (the marker's promise) ──

    public function testHOnAHaltedRunTogglesTheFullRemedyList(): void
    {
        $model = self::buildHaltModel(80, 24, 25);

        $collapsed = self::lines($model->view()->body);
        $this->assertNotContains('  r25', $collapsed);

        [$next, $cmd] = $model->update(new KeyMsg(KeyType::Char, rune: 'h'));
        $this->assertNull($cmd, 'the halt-panel toggle is a pure state change');
        $this->assertSame($model, $next);
        $this->assertFalse($model->viewState->helpExpanded, "'h' on a halt opens the PANEL, not the keymap overlay");

        $expanded = self::lines($model->view()->body);
        foreach (['  r1', '  r17', '  r25'] as $remedy) {
            $this->assertContains($remedy, $expanded, 'the full list is back — the marker told the truth');
        }
        $this->assertSame([], preg_grep('/more \\(h to see\\)/', $expanded));

        $model->update(new KeyMsg(KeyType::Char, rune: 'h'));
        $recollapsed = self::lines($model->view()->body);
        $this->assertNotContains('  r25', $recollapsed, 'tapping again collapses back into the budget');
        $this->assertContains('  +9 more (h to see)', $recollapsed);
    }

    /**
     * The S07 wrap law (word-level: no remedy WORD is ever laundered into
     * invisibility) migrates from ViewStateTest's 60×12 viewport — where it
     * could only hold via the off-screen scroll once-080 cured — to here:
     * at the tight height the collapsed panel clips honestly, and the FULL
     * real CandidateBudgetException message survives behind 'h'.
     */
    public function testExpandedPanelRestoresTheWholeRealHaltMessageAtATightViewport(): void
    {
        $state = new PipelineState(Config::defaults([__DIR__]));
        $view  = new ViewState();
        $view->cols             = 60;
        $view->rows             = 12;
        $view->analysisComplete = true;
        $model                  = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));
        $model->pipelineError   = CandidateBudgetException::exceeded(1_000, 500, 10_000)->getMessage();

        $collapse = static fn(string $t): string => (string) preg_replace('/\s+/u', ' ', $t);

        $body = $model->view()->body;
        $this->assertMatchesRegularExpression('/more \\(h to see\\)/', $body, '12 rows cannot host the whole remedy tail');
        $this->assertStringNotContainsString('MAX_CANDIDATE_PAIRS', $body, 'the tail sits behind the marker at this height');
        $this->assertStringContainsString(
            $collapse('✗ phpdup: Candidate generation exceeded its safety budget'),
            $collapse($body),
            'the headline stays on screen while the tail waits behind the marker',
        );

        $model->update(new KeyMsg(KeyType::Char, rune: 'h'));
        $expanded = $model->view()->body;
        $this->assertStringContainsString(
            $collapse('Ways forward: lower --max-df'),
            $collapse($expanded),
            'the remedy opening survives wrapping intact once expanded',
        );
        foreach (['lower', '--max-df', 'raise', '--candidate-budget', 'MAX_CANDIDATE_PAIRS'] as $token) {
            $this->assertStringContainsString($token, $expanded, "remedy word {$token} visible once expanded");
        }
    }

    public function testHOnALiveRunStillTogglesTheHelpOverlay(): void
    {
        $state = new PipelineState(Config::defaults([__DIR__]));
        $view  = new ViewState();
        $model = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));

        $this->assertFalse($view->helpExpanded);
        $model->update(new KeyMsg(KeyType::Char, rune: 'h'));
        $this->assertTrue($view->helpExpanded, 'without a halt the keymap overlay keeps its historical binding');
    }

    // ── once-086: resize re-homes the cursor ──

    public function testBootSizingEmitsNoRehomeBytes(): void
    {
        $model = self::buildHaltModel(40, 10, 25);

        [$next, $cmd] = $model->update(new WindowSizeMsg(40, 10));
        $this->assertSame($model, $next);
        $this->assertNull($cmd, 'the boot sizing is not a resize — nothing is garbled yet, and harnesses must not see stray bytes');
    }

    public function testRepeatedIdenticalSizeEmitsNoRehomeBytes(): void
    {
        $model = self::buildHaltModel(40, 10, 25);
        $model->update(new WindowSizeMsg(40, 10));

        [$_, $cmd] = $model->update(new WindowSizeMsg(40, 10));
        $this->assertNull($cmd, 'a WINCH with unchanged geometry has nothing stale to erase');
    }

    public function testHeadlessZeroSizeNoticeEmitsNoRehomeBytes(): void
    {
        $model = self::buildHaltModel(40, 10, 25);
        $model->update(new WindowSizeMsg(40, 10));

        [$_, $cmd] = $model->update(new WindowSizeMsg(0, 0));
        $this->assertNull($cmd, 'a zero-size viewport is a headless paint — there is no screen to home');
    }

    public function testRealResizeEmitsCursorHomeAndClear(): void
    {
        $model = self::buildHaltModel(40, 10, 25);
        $model->update(new WindowSizeMsg(40, 10));

        [$_, $cmd] = $model->update(new WindowSizeMsg(120, 40));
        $this->assertInstanceOf(\Closure::class, $cmd, 'the resize path must carry the re-home');

        $msg = $cmd();
        $this->assertInstanceOf(RawMsg::class, $msg);
        $this->assertSame(
            Ansi::eraseScreen() . Ansi::cursorTo(1, 1),
            $msg->bytes,
            'erase-screen + cursor-home, the bytes the garbled-after-resize screen was missing',
        );
    }

    public function testResizeRepaintsTheFullFrameAtTheNewGeometry(): void
    {
        $model = self::buildHaltModel(40, 10, 25);
        $model->update(new WindowSizeMsg(40, 10));

        $small = self::lines($model->view()->body);
        // rows=10: panel budget 10-5=5 = blank + headline + 3 content
        // (2 remedies + marker); the screen still shows the whole frame.
        $this->assertContains('  +23 more (h to see)', $small);
        $this->assertNotContains('  r3', $small);
        $this->assertLessThanOrEqual(10, self::census(implode("\n", $small)));

        $model->update(new WindowSizeMsg(120, 40));
        $grown = self::lines($model->view()->body);
        foreach (['  r1', '  r25'] as $remedy) {
            $this->assertContains($remedy, $grown, 'the finding proved these exist at 120×40 — the repaint must show them');
        }
        $this->assertSame([], preg_grep('/more \\(h to see\\)/', $grown), 'nothing hidden means nothing marked');
        $this->assertLessThanOrEqual(40, self::census(implode("\n", $grown)));
        $this->assertGreaterThanOrEqual(0, self::headlineIndex(implode("\n", $grown)));
    }

    public function testNoHaltPaintsTheHistoricalFrameUnchanged(): void
    {
        // The pane reservation only shrinks when the panel claims rows; a
        // completed clean run must paint exactly the old geometry (the
        // zero-regression arm of the paneRows change).
        $state = new PipelineState(Config::defaults([__DIR__]));
        $view  = new ViewState();
        $view->cols             = 80;
        $view->rows             = 24;
        $view->analysisComplete = true;
        $model                  = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));

        $body = $model->view()->body;
        $this->assertLessThanOrEqual(24, self::census($body));
        $this->assertSame([], preg_grep('/more \\(h to see\\)/', self::lines($body)));
    }
}
