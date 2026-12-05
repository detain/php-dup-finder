<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Text\TextRunHarvester;
use Symfony\Component\Console\Output\NullOutput;

/**
 * roster-S55 (fixes roster-068): the token-tier harvest runs behind the
 * segments() seam, so the stage pumps repaints through the tier's long
 * legs and the cap disclosures watermark into scanNotes WHILE the legs
 * they describe still run — never queued behind the stall.
 *
 * Pins, one per acceptance leg:
 *  1. pump-exists: a 41-file spread-crowd (df 41 > MAX_SEED_FILES_PER_KEY
 *     on five shared window keys) drives many more Preprocessing yields
 *     through the tier than the pre-S55 single-call shape (which yielded
 *     exactly the admit-loop's one); every yield is Stage::Preprocessing;
 *  2. note-before-leg, at the STAGE observable: the first yield whose
 *     scanNotes carry the df-spread row lands at the 'formed' boundary —
 *     strictly BEFORE the extending-leg yields follow it (the mid-run
 *     census is tick arithmetic, no wall-clock);
 *  3. cancel-during-pump = paint stop, not harvest truncation (the
 *     silent-drain contract): cancelling at the third yield freezes the
 *     yield count there, yet the drain completes — buckets keep the
 *     full-harvest law (processed+skipped == admitted) and the note
 *     still lands. roster-S54's yields===1 per-file poll pin and the
 *     pre-cancel admit-zero test in PreprocessStageTextAdmissionTest
 *     re-run green in this lane's gate as the regression control.
 *
 * The .js corpus is the dfCrowd unit shape moved through the real
 * tokenizer: an 8-line file cycling '!%()#' has a 40-token blanked
 * stream over exactly 5 distinct 5-gram keys — 41 identical files put
 * every key at df 41, tripping the spread cap at default constants.
 */
final class PreprocessStageHarvestPumpTest extends TestCase
{
    /** @return sprintf-shaped mirror of the class grammar (premise text) */
    private function dfSpreadNote(int $keys): string
    {
        return sprintf(
            'token tier: df spread cap %d applied to %d window key%s; their pairs formed from an evenly-spaced file subsample (a boilerplate family cannot monopolise the pair budget)',
            TextRunHarvester::MAX_SEED_FILES_PER_KEY,
            $keys,
            $keys === 1 ? '' : 's',
        );
    }

    private function tempDir(): string
    {
        $base = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $dir  = $base . '/phpdup-s55-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0777, true) || is_dir($dir));
        return $dir;
    }

    /** @param list<string> $files */
    private function stateFor(string $dir, array $files): PipelineState
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            minBlockSize: 1,
            allowedKinds: ['text'],
            workers: 1,
        );
        $state        = new PipelineState($config);
        $state->files = $files;
        return $state;
    }

    /**
     * 41 identical .js files: 5 window keys at df 41 (above the 40-file
     * spread cap, below the 64-file boilerplate screen), each surviving
     * key pairing from the evenly-spaced 40-file subsample.
     *
     * @return array{0:string, 1:list<string>}
     */
    private function spreadCrowd(): array
    {
        $dir   = $this->tempDir();
        $files = [];
        for ($i = 0; $i < 41; $i++) {
            $name = sprintf('%s/s%02d.js', $dir, $i);
            file_put_contents($name, implode("\n", array_fill(0, 8, '!%()#')));
            $files[] = $name;
        }
        return [$dir, $files];
    }

    /** @param list<string> $files @return list<array{yields:int, notes:list<string>}> */
    private function driveSnapshot(PipelineState $state, int $stopAfter = 0): array
    {
        $gen     = (new PreprocessStage(useCache: false))->iter($state, new NullOutput());
        $frames  = [];
        $yields  = 0;
        foreach ($gen as $yielded) {
            $this->assertSame(Stage::Preprocessing, $yielded, 'every pump is a Preprocessing yield');
            $yields++;
            $frames[] = ['yields' => $yields, 'notes' => $state->scanNotes];
            if ($stopAfter > 0 && $yields >= $stopAfter) {
                $state->cancellation->cancel(); // paint stop from the next boundary
            }
        }
        return $frames;
    }

    public function testHarvestPumpsRepaintsThroughTheTier(): void
    {
        // Acceptance-1 at the stage door. Pre-S55 this corpus yielded the
        // admit-loop's single pump and then froze for the entire harvest;
        // the seam must yield repeatedly through it (and every yield is
        // the token the frame system consumes — asserted inside the drive).
        [$dir, $files] = $this->spreadCrowd();
        try {
            $state  = $this->stateFor($dir, $files);
            $frames = $this->driveSnapshot($state);
            $this->assertGreaterThanOrEqual(10, count($frames), 'the harvest legs pump repaints, not one frozen call');
            // Full-harvest law holds on the un-cancelled run.
            $this->assertSame(
                41,
                $state->processedFiles + $state->skippedFiles,
                'counter law: every admitted file lands in exactly one bucket (40 paired, 1 outside the subsample)',
            );
            $this->assertSame([$this->dfSpreadNote(5)], $state->scanNotes, 'the spread census discloses once, default-cap corpus');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testSpreadNoteIsVisibleWhileExtensionStillRuns(): void
    {
        // Acceptance-2 observable: the frame where scanNotes first carries
        // the df-spread row must have MORE yields after it — the note is
        // riding mid-tier, ahead of the extension leg it predicts spend
        // into. Pre-S55 the note arrived only after the harvest call
        // returned, with zero further pumps in this section of the stage.
        [$dir, $files] = $this->spreadCrowd();
        try {
            $state  = $this->stateFor($dir, $files);
            $frames = $this->driveSnapshot($state);
            $first  = null;
            foreach ($frames as $index => $frame) {
                if ($frame['notes'] !== []) {
                    $first = $index;
                    break;
                }
            }
            $this->assertNotNull($first, 'fixture premise: the spread note lands');
            $this->assertLessThan(count($frames) - 1, $first, 'pumps remain AFTER the note surfaced — it rode mid-leg');
            $this->assertSame(
                [$this->dfSpreadNote(5)],
                $frames[$first]['notes'],
                'the note list at that boundary is exactly the formed-seam story',
            );
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testCancelDuringPumpStopsPaintsNotTheHarvest(): void
    {
        // Acceptance-3 / silent-drain contract: cancel raised at the third
        // yield (mid seeding leg) freezes the yield count there — no
        // further Preprocessing pumps — yet the generator completes with
        // the FULL harvest recorded: processed+skipped keeps the admitted
        // count (the 40-pair subsample buckets are the same a clean run
        // writes) and the spread note still reaches scanNotes.
        [$dir, $files] = $this->spreadCrowd();
        try {
            $state  = $this->stateFor($dir, $files);
            $frames = $this->driveSnapshot($state, stopAfter: 3);
            $this->assertCount(3, $frames, 'cancel is a paint stop: exactly three yields, then silence');
            $this->assertSame(
                41,
                $state->processedFiles + $state->skippedFiles,
                'the tier drained to completion behind the stop — buckets read as if uncancelled',
            );
            $this->assertSame([$this->dfSpreadNote(5)], $state->scanNotes, 'notes flushed at the drain tail');
            $this->assertGreaterThan(0, $state->processedFiles, 'runs were built after the cancel (atomic-unit posture)');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
