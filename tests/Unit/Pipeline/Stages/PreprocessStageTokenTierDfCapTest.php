<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Text\TextRunHarvester;
use Symfony\Component\Console\Output\NullOutput;

/**
 * roster-S56 (fixes roster-062, owner-ruled arm a): the max_df knob BINDS
 * the token tier's seeding screen — PreprocessStage maps the operator's
 * ratio onto the corpus denominator at the harvest venue:
 * n_eff = max(2, min(MAX_DF, ceil(ratio × corpusFiles))).
 *
 * The corpus is roster-S55's 41-identical-file spread crowd shape: every
 * shared window key sits at df 41 — inside the constant (≤ 64: seeds,
 * pairs, matches) but above a 0.5-bound cap (ceil(41 × 0.5) = 21: screened
 * at seeding, the family never forms). Pins, one per contract leg:
 *  1. shipped-default sentinel → null → the tier's constant posture: the
 *     family forms (40 members pair, one outside the S52 spread
 *     subsample), byte-identical to the pre-knob run — DEFAULT-OFF identity;
 *  2. knob-set 0.5 → the family is gone (zero text blocks, zero paired
 *     files): the DIFFERENT verdict set that proves the knob is no longer
 *     silently ignored at the stage door;
 *  3. sentinel disclosure, pinned both ways: explicit 0.01 (the shipping
 *     default number) short-circuits to the constant posture — the config
 *     layer cannot carry unset-vs-explicit provenance and DEFAULT-OFF
 *     identity wins; one step beyond (0.02) maps to cap 2 and screens the
 *     family — the observable band is every set value ≠ the sentinel;
 *  4. knob-set 1.0 → structural no-op (df ≤ corpusFiles always admits
 *     every key; past the ceiling the min() saturates onto MAX_DF): the
 *     verdict set is identical to the default posture.
 */
final class PreprocessStageTokenTierDfCapTest extends TestCase
{
    private function tempDir(): string
    {
        $base = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $dir  = $base . '/phpdup-s56-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0777, true) || is_dir($dir));
        return $dir;
    }

    /** @param list<string> $files */
    private function stateFor(string $dir, array $files, ?float $maxDf = null): PipelineState
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            minBlockSize: 1,
            allowedKinds: ['text'],
            workers: 1,
            maxDocumentFrequency: $maxDf ?? Config::DEFAULT_MAX_DF,
        );
        $state        = new PipelineState($config);
        $state->files = $files;
        return $state;
    }

    /**
     * 41 identical .js files: the shared 5-gram keys all sit at df 41
     * (roster-S55's crowd shape, own dir).
     *
     * @return array{0:string, 1:list<string>}
     */
    private function dfCrowd(): array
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

    /** @param list<string> $files */
    private function drive(string $dir, array $files, ?float $maxDf): PipelineState
    {
        $state = $this->stateFor($dir, $files, $maxDf);
        $gen   = (new PreprocessStage(useCache: false))->iter($state, new NullOutput());
        foreach ($gen as $_) {
            // pump to completion; yields are S55's contract, not this pin's
        }
        return $state;
    }

    private function textBlocks(PipelineState $state): int
    {
        $n = 0;
        foreach ($state->blocks as $b) {
            if ($b->kind === 'text') {
                $n++;
            }
        }
        return $n;
    }

    public function testDefaultSentinelKeepsTheConstantPostureByteExactly(): void
    {
        // Leg 1: unset knob (shipping default) → venue passes null → the
        // tier screens at MAX_DF as ever: the df-41 family forms, exactly
        // roster-S55's pinned shape (40 paired through the spread cap, the
        // 41st outside the subsample).
        [$dir, $files] = $this->dfCrowd();
        try {
            $state = $this->drive($dir, $files, null);
            $this->assertSame(40, $state->processedFiles, 'default posture: the family seeds (40 pair, one outside the subsample)');
            $this->assertGreaterThan(0, $this->textBlocks($state), 'runs land as text blocks on the DEFAULT run — the pre-knob verdict');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testBoundKnobScreensTheFamilyTheDefaultLetsThrough(): void
    {
        // Leg 2: the SAME corpus with max_df = 0.5 → cap = ceil(41 × 0.5)
        // = 21 < df 41 → every shared key dies at the seeding screen: zero
        // runs, every admitted file lands in the no-blocks bucket. The
        // old-vs-new verdict sets (40 paired vs 0), same binary, same
        // corpus — the knob binds.
        [$dir, $files] = $this->dfCrowd();
        try {
            $default = $this->drive($dir, $files, null);
            $bound   = $this->drive($dir, $files, 0.5);
            $this->assertGreaterThan(0, $this->textBlocks($default), 'premise: the default run matched the family');
            $this->assertSame(0, $this->textBlocks($bound), 'knob-bound run: the family is screened at seeding — nothing forms');
            $this->assertSame(0, $bound->processedFiles, 'no member paired — all admitted files ride the no-blocks bucket');
            $this->assertSame(41, $bound->processedFiles + $bound->skippedFiles, 'counter law holds on the bound run too (admission is not the screen)');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testSentinelValueIsUnsetIndistinguishableAndOneStepBeyondBinds(): void
    {
        // Leg 3: the sentinel disclosure made a pin — two directions.
        // Explicit 0.01 (the shipping default number) takes the sentinel
        // branch and is INDISTINGUISHABLE from unset: the config layer
        // cannot carry provenance, and keeping the DEFAULT-OFF byte-
        // identity contract whole outweighs binding the plain-default
        // value. But one step off the sentinel — 0.02 — maps for real:
        // ceil(41 × 0.02) = 1 floored to cap 2, and the df-41 family is
        // screened. The observable band is every set value ≠ 0.01, exactly
        // as ruled.
        [$dir, $files] = $this->dfCrowd();
        try {
            $unset   = $this->drive($dir, $files, null);
            $sentinel = $this->drive($dir, $files, Config::DEFAULT_MAX_DF);
            $beyond  = $this->drive($dir, $files, 0.02);
            $this->assertSame($this->textBlocks($unset), $this->textBlocks($sentinel), 'explicit 0.01 == unset (sentinel by design, disclosed — DEFAULT-OFF identity wins over provenance)');
            $this->assertGreaterThan(0, $this->textBlocks($sentinel), 'premise: the sentinel branch kept the constant posture');
            $this->assertSame(2, TextRunHarvester::effectiveDfCap(41, 0.02), 'ceil(0.82) = 1 floored to the screen floor 2');
            $this->assertSame(0, $beyond->processedFiles, '0.02 binds: cap 2 screens the df-41 family — the mapping bites one step off the sentinel');
            $this->assertSame(0, $this->textBlocks($beyond), 'no text blocks survive the bound screen');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testRatioOneNeverScreensAndEqualsTheDefaultVerdictSet(): void
    {
        // Leg 4: max_df = 1.0 is a STRUCTURAL no-op — no window key can
        // live in more files than the corpus holds (df ≤ corpusFiles), so
        // ceil(ratio × corpusFiles) = corpusFiles admits every key; on
        // corpora past the ceiling the min() saturates onto MAX_DF, the
        // constant verbatim (pair-budget guard roster-S52). Either way the
        // verdict set equals the default run.
        [$dir, $files] = $this->dfCrowd();
        try {
            $default = $this->drive($dir, $files, null);
            $saturated = $this->drive($dir, $files, 1.0);
            $this->assertSame($default->processedFiles, $saturated->processedFiles, 'ratio 1: same paired-file census');
            $this->assertSame($this->textBlocks($default), $this->textBlocks($saturated), 'ratio 1: same text-block verdict set');
            $this->assertGreaterThan(0, $this->textBlocks($default), 'premise: the family formed on both sides');
            $this->assertSame(41, TextRunHarvester::effectiveDfCap(41, 1.0), 'cap = corpus size on the small corpus — nothing can exceed it');
            $this->assertSame(TextRunHarvester::MAX_DF, TextRunHarvester::effectiveDfCap(100, 1.0), 'past the ceiling the min saturates onto the constant');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
