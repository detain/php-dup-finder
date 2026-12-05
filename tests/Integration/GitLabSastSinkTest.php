<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\Pipeline;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\StageInterface;
use Phpdup\Pipeline\Stages\ReportStage;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * output-S22 (php-dup-finder-output-018): the pipeline-running SAST sink leg
 * moved VERBATIM out of tests/Unit/Reporting/GitLabSastReporterTest.php —
 * the three written rules (.claude/rules/reporting-patterns.md:15, CLAUDE.md,
 * .claude/rules/testing-conventions.md) reserve tests/Unit/Reporting/ for
 * synthetic Reports, and this is the sanctioned venue: the run-stamps-window
 * coverage joins the AuditMdSinkTest / EvidencePackSinkTest precedent. The
 * payload leg (build() over a Report whose scanWindow is set directly) stayed
 * in the unit file on synthetic Reports — same behaviors, split by suite.
 */
final class GitLabSastSinkTest extends TestCase
{
    /** output-S04 shape, widened by once-S59 for the honest fractional tail. */
    private const RFC3339Z = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/';

    /**
     * once-S59: the production path carries the metadata. A Pipeline-driven
     * run stamps PipelineState::$runStartedAt, ReportStage turns it into a
     * real ScanWindow on the Report, and the written SAST file shows a
     * window whose end is strictly after its start (a real scan is never
     * presented as an instant).
     *
     * output-S56b: the sql-fixture scan legs are retired — Pipeline stamps
     * the start itself (Pipeline::iter, src/Pipeline/Pipeline.php:57) and
     * ReportStage carries it, so the state is hand-populated and a 5ms
     * pacing stage stands in for the multi-stage work that used to create
     * the measured duration. The pinned contract is unchanged: stamped
     * window, positive duration, RFC3339 pair with start != end in the
     * written artifact. What the report now carries is zero clusters (the
     * per-member payload is pinned by the synthetic-vector arm in
     * tests/Unit/Reporting/GitLabSastReporterTest.php).
     */
    public function testPipelineRunCarriesRealWindowIntoSastReport(): void
    {
        $out = sys_get_temp_dir() . '/phpdup-s59-sast-' . uniqid('', true) . '.json';
        try {
            $state = new PipelineState(Config::defaults([]));
            // ReportStage short-circuits on an empty scan (output-041 law),
            // so the state must carry files — the paths are count-only for
            // this arm; nothing reads them.
            $state->files = ['/phpdup-syn/a.php', '/phpdup-syn/b.php'];
            (new Pipeline([
                new class implements StageInterface {
                    public function name(): Stage
                    {
                        return Stage::Scanning;
                    }

                    public function run(PipelineState $state, OutputInterface $output): void
                    {
                        usleep(5000); // deterministic measured window, no fixture scan
                    }
                },
                new ReportStage(limit: 50, showStats: false, gitlabSastFile: $out),
            ]))->run($state, new NullOutput());

            $this->assertNotNull($state->report);
            $this->assertNotNull($state->report->scanWindow, 'a Pipeline-driven Report carries its measured window');
            $this->assertGreaterThan(0.0, $state->report->scanWindow->durationSeconds());

            /** @var array{scan: array<string, mixed>} $payload */
            $payload = json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
            $this->assertMatchesRegularExpression(self::RFC3339Z, (string) $payload['scan']['start_time']);
            $this->assertMatchesRegularExpression(self::RFC3339Z, (string) $payload['scan']['end_time']);
            $this->assertNotSame($payload['scan']['start_time'], $payload['scan']['end_time'],
                'a paced pipeline run is never a zero-duration scan');
        } finally {
            @unlink($out);
        }
    }
}
