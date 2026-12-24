<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * sh-16 (MM 45) — the --max-memory guards label the allocator, not the OS.
 *
 * Both stage guards compute their MB figure from
 * `memory_get_peak_usage(true)` — the peak of PHP's allocated-emalloc
 * arena — yet the emitted strings claimed "peak RSS". OS RSS is a
 * different metric (kernel-resident pages incl. interpreter text/libs);
 * the number was never read off it. The decision recorded in the plan is
 * honest WORDS, not a /proc VmRSS backer: a VmRSS reader would add a
 * platform seam (Linux-only) to guard a soft advisory the allocator
 * already answers in the currency `memory_limit` is enforced in.
 *
 * These pins carry three laws:
 *  1. the label says emalloc and never claims RSS (a relabel back to
 *     "RSS" moves a deliberately-written assertion — the CliStatsTest
 *     idiom for the debug gauge, extended to the ceiling guards);
 *  2. the guard fires on the SAME numeric value the formula has always
 *     produced — seeded through the `peakMemoryReader` constructor seam,
 *     so the pinned MB is floor(seed/1MiB), deterministic, NOT a live
 *     allocator read;
 *  3. the source/docs census itself: neither `peak RSS` nor `RSS MB` may
 *     exist in the guarded surfaces (the plan's acceptance grep, welded
 *     as a test).
 */
final class StageMemoryCeilingGuardTest extends TestCase
{
    /** floor(7 MiB + 777 B) → the guards must print exactly 7. */
    private const SEEDED_PEAK_BYTES = 7 * 1024 * 1024 + 777;
    private const SEEDED_PEAK_MB = 7;

    /** Files the honest-label census binds (plan acceptance, widened to the option row). */
    private const CENSUS_FILES = [
        'src/Pipeline/PipelineState.php',
        'src/Pipeline/Stages/PreprocessStage.php',
        'src/Pipeline/Stages/ClusterStage.php',
        'src/Cli/Command.php',
        'docs/CLI.md',
    ];

    public function testPreprocessGuardPrintsTheSeededEmallocPeakAndNeverClaimsRss(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);

        (new PreprocessStage(
            useCache: false,
            maxMemoryMb: 1,
            peakMemoryReader: self::seededReader(),
        ))->run($this->scannedState(), $output);

        $display = $output->fetch();
        self::assertStringContainsString(
            'phpdup: peak emalloc ' . self::SEEDED_PEAK_MB . ' MB exceeded --max-memory=1. '
                . 'Consider --exact-only or a larger --min-block-size.',
            $display,
            'the preprocess ceiling guard must name the emalloc arena and carry the seeded number',
        );
        self::assertStringNotContainsString('RSS', $display, 'no guard output may claim OS RSS');
    }

    public function testClusterGuardPrintsTheSeededEmallocPeakAndNeverClaimsRss(): void
    {
        $state = $this->scannedState();
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        (new ClusterStage(
            exactOnly: true,
            maxMemoryMb: 1,
            useClusterCache: false,
            peakMemoryReader: self::seededReader(),
        ))->run($state, $output);

        $display = $output->fetch();
        self::assertStringContainsString(
            'phpdup: peak emalloc ' . self::SEEDED_PEAK_MB . ' MB exceeded --max-memory=1 '
                . 'during clustering. Consider --exact-only.',
            $display,
            'the cluster ceiling guard must name the emalloc arena and carry the seeded number',
        );
        self::assertStringNotContainsString('RSS', $display, 'no guard output may claim OS RSS');
    }

    public function testGuardsStaySilentWhenTheSeededPeakIsUnderTheCeiling(): void
    {
        $state = $this->scannedState();

        $preprocessOutput = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        (new PreprocessStage(
            useCache: false,
            maxMemoryMb: 512,
            peakMemoryReader: static fn(): int => 2 * 1024 * 1024,
        ))->run($state, $preprocessOutput);
        self::assertStringNotContainsString('exceeded --max-memory', $preprocessOutput->fetch(),
            'a seeded peak below the cap must not warn');

        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        $clusterOutput = new BufferedOutput();
        (new ClusterStage(
            exactOnly: true,
            maxMemoryMb: 512,
            useClusterCache: false,
            peakMemoryReader: static fn(): int => 2 * 1024 * 1024,
        ))->run($state, $clusterOutput);
        self::assertStringNotContainsString('exceeded --max-memory', $clusterOutput->fetch(),
            'a seeded peak below the cap must not warn');
    }

    public function testCeilingOffKeepsBothGuardsInertEvenAgainstASeededGiant(): void
    {
        $state = $this->scannedState();

        $preprocessOutput = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        (new PreprocessStage(useCache: false, peakMemoryReader: self::seededReader()))
            ->run($state, $preprocessOutput);

        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        $clusterOutput = new BufferedOutput();
        (new ClusterStage(exactOnly: true, useClusterCache: false, peakMemoryReader: self::seededReader()))
            ->run($state, $clusterOutput);

        self::assertStringNotContainsString('exceeded --max-memory', $preprocessOutput->fetch());
        self::assertStringNotContainsString('exceeded --max-memory', $clusterOutput->fetch());
    }

    /**
     * The plan's acceptance grep welded as a belt: neither `peak RSS` nor
     * `RSS MB` survives in the guarded surfaces, and both guard literals
     * still read `peak emalloc` so the census can never pass vacuously on
     * a deleted message.
     */
    public function testSourceCensusCarriesNoRssClaimAndBothGuardsSpeakEmalloc(): void
    {
        $root = \dirname(__DIR__, 4);
        $haystacks = [];
        foreach (self::CENSUS_FILES as $relative) {
            $path = $root . '/' . $relative;
            self::assertFileExists($path, 'census file must exist: ' . $relative);
            $haystacks[$relative] = (string)file_get_contents($path);
        }

        foreach ($haystacks as $relative => $text) {
            self::assertSame(
                0,
                preg_match_all('/peak RSS|RSS MB/', $text),
                $relative . ' must not claim peak RSS / RSS MB (sh-16)',
            );
        }

        self::assertStringContainsString('peak emalloc %d MB exceeded', $haystacks['src/Pipeline/Stages/PreprocessStage.php']);
        self::assertStringContainsString('peak emalloc %d MB exceeded', $haystacks['src/Pipeline/Stages/ClusterStage.php']);
    }

    /** @return \Closure(): int */
    private static function seededReader(): \Closure
    {
        return static fn(): int => self::SEEDED_PEAK_BYTES;
    }

    /** A scanned (not yet preprocessed) state over the sql fixture corpus. */
    private function scannedState(): PipelineState
    {
        $state = new PipelineState(Config::defaults([\dirname(__DIR__, 3) . '/Fixtures/sql']));
        (new ScanningStage())->run($state, new NullOutput());

        self::assertNotEmpty($state->files, 'sql fixture must scan for the guard legs');

        return $state;
    }
}
