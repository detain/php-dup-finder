<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Text\TextRunHarvester;
use Phpdup\Tui\Msg\StagePumpedMsg;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use SugarCraft\Core\View;
use Symfony\Component\Console\Output\NullOutput;

/**
 * roster-S55 TUI INTEGRATION PIN: the harvest seam must ride the model's
 * existing pump contract (StagePumpedMsg advances the iterator exactly
 * one yield; shell-S14's frame floor decides paints) with ZERO edits to
 * src/Tui/. This is the consumer-side half of the repaint claim: the
 * FrameFloorTest idiom (bare model, static clock, plain pump dispatch),
 * but over the REAL PreprocessStage generator over a REAL spread-crowd
 * corpus, so the repaints the finding promised are measured through the
 * model, not beside it.
 *
 * Kept under tests/Unit/Pipeline (roster-S55 lock set); the Tui
 * namespace is deliberately not owned by this lane.
 */
final class PhpdupModelHarvestPumpTest extends TestCase
{
    private function dfSpreadNote(int $keys): string
    {
        return sprintf(
            'token tier: df spread cap %d applied to %d window key%s; their pairs formed from an evenly-spaced file subsample (a boilerplate family cannot monopolise the pair budget)',
            TextRunHarvester::MAX_SEED_FILES_PER_KEY,
            $keys,
            $keys === 1 ? '' : 's',
        );
    }

    public function testModelPaintsThroughTheHarvestSeamWithoutModelEdits(): void
    {
        $base = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $dir  = $base . '/phpdup-s55tui-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0777, true) || is_dir($dir));
        $files = [];
        try {
            for ($i = 0; $i < 41; $i++) {
                $name = sprintf('%s/s%02d.js', $dir, $i);
                file_put_contents($name, implode("\n", array_fill(0, 8, '!%()#')));
                $files[] = $name;
            }
            $config = new Config(
                paths: [$dir],
                exclude: [],
                minBlockSize: 1,
                allowedKinds: ['text'],
                workers: 1,
            );
            $state        = new PipelineState($config);
            $state->files = $files;

            // The FrameFloor idiom's factory shape: [generator, state] —
            // here over the real tier instead of an inline Stage::Scanning
            // stand-in, so every pump the model dispatches consumes one
            // of the seam's boundary/ramp ticks.
            $factory = static function () use ($state): array {
                return [(new PreprocessStage(useCache: false))->iter($state, new NullOutput()), $state];
            };
            $viewState = new ViewState();
            $model     = new PhpdupModel(
                $state,
                $viewState,
                TuiRunner::resolveTheme('plain'),
                $factory,
                static fn(): float => 1000.0,
            );

            $model->init();
            $boot = $model->view();
            $this->assertInstanceOf(View::class, $boot);
            $this->assertIsString($boot->body);

            $pumps       = 0;
            $noteAtPump  = null;
            $midRunViews = 0;
            while (!$viewState->analysisComplete && $pumps < 5000) {
                $model->update(new StagePumpedMsg()); // plain pump: advances ONE yield
                $pumps++;
                if ($noteAtPump === null && $state->scanNotes !== []) {
                    $noteAtPump = $pumps;
                }
                if (!$viewState->analysisComplete) {
                    $this->assertIsString($model->view()->body); // frame floor repaints stay render-safe
                    $midRunViews++;
                }
            }

            $this->assertTrue($viewState->analysisComplete, 'fixture premise: the run finished under pumps');
            $this->assertGreaterThanOrEqual(10, $pumps, 'the harvest seam pumps repaints through the model (pre-S55: ~2)');
            $this->assertGreaterThanOrEqual(8, $midRunViews, 'mid-run frames rendered between the first pump and completion');
            $this->assertNotNull($noteAtPump, 'the spread census reached scanNotes');
            $this->assertLessThan($pumps, $noteAtPump, 'the note surfaced while MORE seam ticks were pending (TUI-visible ordering)');
            $this->assertSame([$this->dfSpreadNote(5)], $state->scanNotes);
            $this->assertSame(41, $state->processedFiles + $state->skippedFiles, 'the model run keeps the full-harvest bucket law');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
