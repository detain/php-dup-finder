<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Width;

/**
 * once-S04 (php-dup-finder-once-010): the TUI detail pane renders bounded.
 *
 * The finding's repro: an 8-parameter signature body = 33 rows at rows=24,
 * while the chrome clamp budgeted the whole detail region as one row — the
 * body grew unbounded and no terminal height survived; the chrome tore.
 * These pins hold the pane to the rows the screen actually has, in every
 * posture (fit, fold, page) and under live resize, and they hold the
 * program's never-silent-truncation law: hidden rows are always disclosed.
 */
final class DetailPaneBudgetTest extends TestCase
{
    /** Screen rows the whole paint may never exceed at this geometry. */
    private static function census(string $body): int
    {
        return $body === '' ? 0 : count(explode("\n", rtrim($body, "\n")));
    }

    /**
     * A canonical multi-line signature for N parameters: header, one line
     * per parameter, return close, body filler — the shape SignatureBuilder
     * output grows into. The finding's 33-row 8-param body is this fixture.
     *
     * @param list<string> $extra additional filler rows past the minimum
     * @return string
     */
    private static function signature(int $params, int $rowsTotal, string $tag = 'p'): string
    {
        $lines   = ['function maybe_extract_shared_logic('];
        $shown   = min($params, max(0, $rowsTotal - 3));
        for ($i = 0; $i < $shown; $i++) {
            $lines[] = '    $' . $tag . $i;
        }
        $lines[] = '    ): string';
        for ($i = count($lines); $i < $rowsTotal; $i++) {
            $lines[] = '    $' . $tag . 'fill' . $i . ' = ' . $i . ';';
        }
        return implode("\n", array_slice($lines, 0, $rowsTotal));
    }

    /** Model with one cluster whose signature has $sigRows body rows. */
    private static function buildDetailModel(int $cols, int $rows, int $sigRows, string $tag = 'p'): PhpdupModel
    {
        $state   = new PipelineState(Config::defaults([__DIR__]));
        $cluster = new Cluster(id: 'C1', members: [], similarity: 0.99, exact: true);
        $cluster->impact    = 12;
        $cluster->signature = self::signature(params: 8, rowsTotal: $sigRows, tag: $tag);
        $state->clusters    = [$cluster];

        $view = new ViewState();
        $view->cols             = $cols;
        $view->rows             = $rows;
        $view->detailClusterId  = 'C1';

        return new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));
    }

    private static function sigLinesInBody(string $body): array
    {
        return array_values(array_filter(
            explode("\n", $body),
            static fn(string $l): bool => preg_match('/maybe_extract|: string|\$p/', ltrim($l)) === 1,
        ));
    }

    // ── acceptance 1: 8-param signature at rows=24 inside the pane budget ──

    public function testEightParamSignatureAtRows24RendersInsideThePaneBudget(): void
    {
        // 8 params formatted one-per-line: header + params + return + filler.
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 10);
        $body  = $model->view()->body;

        $this->assertLessThanOrEqual(
            24,
            self::census($body),
            'the whole paint respects rows=24 — chrome intact (paneRows + every region)',
        );
        $this->assertStringContainsString('Cluster C1', $body, 'the detail head is present');
        $this->assertStringContainsString(
            'Enter expand',
            $body,
            'the hidden rows carry the fold disclosure (never silently truncated)',
        );

        $shown = self::sigLinesInBody($body);
        $this->assertGreaterThan(0, count($shown), 'the fold shows the rows the budget leaves');
        $this->assertLessThan(10, count($shown), 'a 10-row body may not all paint at this budget');
        $this->assertMatchesRegularExpression(
            '/\+' . (10 - count($shown)) . ' rows · Enter expand/',
            $body,
            'the indicator counts exactly the hidden rows',
        );
    }

    public function testEveryDetailRowStaysWithinTheViewportWidth(): void
    {
        $model = self::buildDetailModel(cols: 40, rows: 24, sigRows: 33);
        foreach (explode("\n", $model->view()->body) as $line) {
            $this->assertLessThanOrEqual(40, Width::string($line), 'no detail row wraps past the screen');
        }
    }

    // ── acceptance 2: the 33-row repro renders ≤ available, clamp no longer outrun ──

    public function testThirtyThreeRowReproFixtureFitsTheAvailableRows(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 33);
        $body  = $model->view()->body;

        $shown  = self::sigLinesInBody($body);
        $hidden = 33 - count($shown);
        $this->assertMatchesRegularExpression(
            '/\+' . $hidden . ' rows · Enter expand/',
            $body,
            'the fold discloses exactly the rows the budget could not hold',
        );
        $this->assertLessThanOrEqual(
            24,
            self::census($body),
            'the finding\'s repro (33 rows at rows=24) now paints inside the terminal',
        );
        $this->assertStringNotContainsString('$pfill32', $body, 'collapsed posture hides the body tail');
    }

    public function testBudgetMatchesEmittedLineCountAtSeveralHeights(): void
    {
        foreach ([24, 16, 12, 9] as $rows) {
            $model = self::buildDetailModel(cols: 80, rows: $rows, sigRows: 33);
            $body  = $model->view()->body;
            $this->assertLessThanOrEqual(
                max($rows, 5),
                self::census($body),
                "rows={$rows}: the 33-row body renders ≤ available (chrome census)",
            );
        }
    }

    public function testDegenerateHeightsStillDiscloseHiddenRows(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 6, sigRows: 33);
        $body  = $model->view()->body;
        $this->assertMatchesRegularExpression(
            '/rows( · Enter expand| hidden)/',
            $body,
            'at a one-or-two-row budget the disclosure still lands — silent truncation is impossible',
        );
        $this->assertStringContainsString('Cluster C1', $body, 'the head survives every geometry');

        $tiny = self::buildDetailModel(cols: 80, rows: 1, sigRows: 33);
        $this->assertStringContainsString('rows hidden', $tiny->view()->body, 'rows=1 inline fold note');
    }

    // ── pagination posture (upstream Paginator arithmetic) ──

    public function testExpandPagesTheBodyAndEveryPageFitsTheBudget(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 33);

        $model->update(new KeyMsg(KeyType::Enter)); // already open → expand
        $body  = $model->view()->body;
        $this->assertMatchesRegularExpression('/page 1\/\d+ · PgUp\/PgDn · Esc collapse/', $body);
        $this->assertLessThanOrEqual(24, self::census($body), 'page one fits the screen');

        $seen = [];
        foreach (self::sigLinesInBody($body) as $l) {
            $seen[trim($l)] = true;
        }
        for ($i = 0; $i < 12; $i++) {
            $model->update(new KeyMsg(KeyType::PageDown));
            $body = $model->view()->body;
            foreach (self::sigLinesInBody($body) as $l) {
                $seen[trim($l)] = true;
            }
            $this->assertLessThanOrEqual(24, self::census($body), 'no page may exceed rows=24');
            $this->assertStringContainsString('of 33', $body, 'the indicator keeps the true total');
        }

        $this->assertCount(33, $seen, 'paging to the end reaches every body row — the fold hides, never discards');
    }

    public function testHomeAndEndJumpThePageCursor(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 33);
        $model->update(new KeyMsg(KeyType::Enter));
        $model->view(); // paint arms the page window (the program paints between events)
        $model->update(new KeyMsg(KeyType::End));
        $this->assertStringContainsString('$pfill32', $model->view()->body, 'End lands on the last page');
        $this->assertMatchesRegularExpression('/rows 31-33 of 33/', $model->view()->body);
        $model->update(new KeyMsg(KeyType::Home));
        $body = $model->view()->body;
        $this->assertMatchesRegularExpression('/page 1\//', $body, 'Home returns to page one');
        $this->assertStringNotContainsString('$pfill32', $body);
    }

    public function testPageKeysAreNoOpsWhileCollapsed(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 33);
        $before = $model->view()->body;
        $model->update(new KeyMsg(KeyType::PageDown));
        $model->update(new KeyMsg(KeyType::PageUp));
        $this->assertSame($before, $model->view()->body, 'the cursor only moves in the expanded posture');
    }

    // ── resize invariance ──

    public function testResizeInvariantFoldAndExpandedBothBounded(): void
    {
        $model = self::buildDetailModel(cols: 120, rows: 24, sigRows: 33);
        $this->assertLessThanOrEqual(24, self::census($model->view()->body));

        $model->update(new KeyMsg(KeyType::Enter)); // expand
        $model->view(); // arm the page window before paging
        $model->update(new KeyMsg(KeyType::PageDown));
        $model->view();
        $model->update(new KeyMsg(KeyType::PageDown));
        $model->view();

        foreach ([['cols' => 60, 'rows' => 10], ['cols' => 100, 'rows' => 40], ['cols' => 40, 'rows' => 8]] as $geo) {
            $model->update(new WindowSizeMsg($geo['cols'], $geo['rows']));
            $body = $model->view()->body;
            $this->assertLessThanOrEqual(
                max($geo['rows'], 5),
                self::census($body),
                "resize to {$geo['cols']}x{$geo['rows']}: paint stays inside the screen",
            );
            foreach (explode("\n", $body) as $line) {
                $this->assertLessThanOrEqual($geo['cols'], Width::string($line), 'no row wraps on resize');
            }
            $this->assertMatchesRegularExpression(
                '/rows \d+-\d+ of 33|rows( · Enter expand| hidden)/',
                $body,
                'the disclosure survives every resize',
            );
        }
    }

    // ── posture transitions (key law) ──

    public function testEscapeCollapsesTheExpandedPostureBeforeDismissing(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 33);
        $model->update(new KeyMsg(KeyType::Enter)); // expand
        $model->update(new KeyMsg(KeyType::Escape));
        $this->assertNotNull($model->viewState->detailClusterId, 'first Esc collapses, pane stays open');
        $this->assertMatchesRegularExpression('/\+\d+ rows · Enter expand/', $model->view()->body);
        $model->update(new KeyMsg(KeyType::Escape));
        $this->assertNull($model->viewState->detailClusterId, 'second Esc dismisses (old law intact)');
    }

    public function testEnterFromClosedStillOpensTheFrontmostCluster(): void
    {
        $state   = new PipelineState(Config::defaults([__DIR__]));
        $cluster = new Cluster(id: 'C1', members: [], similarity: 0.99, exact: true);
        $cluster->signature = self::signature(params: 8, rowsTotal: 33, tag: 'p');
        $state->clusters = [$cluster];
        $view = new ViewState();
        $view->cols = 80;
        $view->rows = 24;
        $model = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));

        $model->update(new KeyMsg(KeyType::Enter));
        $this->assertSame('C1', $model->viewState->detailClusterId, 'fresh-open behavior is unchanged');
        $model->update(new KeyMsg(KeyType::Enter)); // open already → expand
        $this->assertMatchesRegularExpression('/page 1\//', $model->view()->body, 'toggle posture reached');
    }

    public function testClusterSwitchResetsThePageCursor(): void
    {
        $state  = new PipelineState(Config::defaults([__DIR__]));
        $first  = new Cluster(id: 'C1', members: [], similarity: 0.99, exact: true);
        $first->impact    = 20;
        $first->signature = self::signature(params: 8, rowsTotal: 33, tag: 'p');
        $second           = new Cluster(id: 'C2', members: [], similarity: 0.98, exact: false);
        $second->impact   = 10;
        $second->signature = "function other_thing(\n    \$q0, \$q1\n): int";
        $state->clusters = [$first, $second];

        $view = new ViewState();
        $view->cols            = 80;
        $view->rows            = 24;
        $view->detailClusterId = 'C1';
        $model = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));

        $model->update(new KeyMsg(KeyType::Enter));     // expand
        $model->view(); // arm the window, then page — the program paints between events
        $model->update(new KeyMsg(KeyType::PageDown)); // C1 page 2
        $this->assertMatchesRegularExpression('/page 2\//', $model->view()->body, 'sanity: the cursor really moved on C1');
        $model->update(new KeyMsg(KeyType::Right));    // → C2 (its short sig fits)
        $body = $model->view()->body;
        $this->assertStringContainsString('Cluster C2', $body);
        $this->assertStringContainsString('$q0', $body);
        $this->assertStringNotContainsString('PgUp/PgDn', $body, 'a body that fits needs no page posture');

        $model->update(new KeyMsg(KeyType::Left));     // back to C1
        $body = $model->view()->body;
        $this->assertMatchesRegularExpression('/page 1\//', $body, 'the stale page-2 cursor must not hide C1\'s head rows');
        $this->assertMatchesRegularExpression('/rows 1-\d+ of 33/', $body);
    }

    // ── backward compatibility: the fitting case never grew an indicator ──

    public function testSignatureThatFitsPaintsInFullWithoutAnyIndicator(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 4);
        $body  = $model->view()->body;
        $this->assertCount(4, self::sigLinesInBody($body), 'every row paints when it fits');
        $this->assertStringNotContainsString('Enter expand', $body, 'no fold note when nothing is hidden');
        $this->assertStringNotContainsString(' of ', $body, 'no page indicator either');
        $this->assertStringContainsString('$pfill3', $body, 'the LAST body row is on screen');
    }

    public function testMissingClusterNoteIsUnchanged(): void
    {
        $model = self::buildDetailModel(cols: 80, rows: 24, sigRows: 33);
        $model->viewState->detailClusterId = 'NOPE';
        $this->assertStringContainsString('(cluster not found)', $model->view()->body);
    }
}
