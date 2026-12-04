<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;
use Phpdup\Architecture\Finding;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-042 (once-S20): the banner interpolates the ACTIVE sort key
 * instead of hard-coding '(sorted by impact)'. Pins: the default
 * `impact:desc` run keeps its wording byte-identically, `--sort score`
 * reads '(sorted by score)', an ascending run states its direction, and
 * aliases print the canonical key. The shape guard asserts the literal
 * hard-code is gone from the class source.
 */
final class CliReporterTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string)sys_get_temp_dir() . '/phpdup-cli-sort-banner-' . uniqid('', true);
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }

    public function testDefaultSortKeepsTheLegacyImpactWording(): void
    {
        $rendered = $this->renderBanner(sortSpec: null);

        $this->assertStringContainsString('(sorted by impact)', $rendered);
    }

    public function testBannerInterpolatesActiveScoreSort(): void
    {
        $rendered = $this->renderBanner(sortSpec: 'score');

        $this->assertStringContainsString('(sorted by score)', $rendered, 'acceptance repro: --sort score banner');
        $this->assertStringNotContainsString('(sorted by impact)', $rendered, 'the old hard-coded claim is gone for non-default sorts');
    }

    public function testExplicitDescendingPrintsTheBareKey(): void
    {
        $rendered = $this->renderBanner(sortSpec: 'similarity:desc');

        $this->assertStringContainsString('(sorted by similarity)', $rendered);
    }

    public function testAscendingRunStatesItsDirection(): void
    {
        $rendered = $this->renderBanner(sortSpec: 'lines:asc');

        $this->assertStringContainsString('(sorted by lines:asc)', $rendered, 'direction rides the banner in the CLI\'s own vocabulary');
    }

    public function testAliasResolvesToCanonicalKey(): void
    {
        $rendered = $this->renderBanner(sortSpec: 'size');

        $this->assertStringContainsString('(sorted by members)', $rendered, 'banner speaks the canonical ClusterSort vocabulary');
    }

    public function testClustersModeBannerInterpolatesToo(): void
    {
        $rendered = $this->renderBanner(sortSpec: 'confidence:asc', verbosity: CliReporter::VERBOSITY_CLUSTERS);

        $this->assertStringContainsString('(sorted by confidence:asc)', $rendered);
    }

    /**
     * Shape guard: the wording is interpolated, never re-forked — the
     * literal '(sorted by impact)' must not exist anywhere in the class
     * source (the default case flows through the same interpolation).
     */
    public function testImpactWordingIsNotHardCodedInSource(): void
    {
        $src = (string)file_get_contents((new \ReflectionClass(CliReporter::class))->getFileName());

        $this->assertStringNotContainsString('(sorted by impact)', $src);
    }

    /**
     * once-034 (once-S15) Probe A: an OSC-52 clipboard payload built from a
     * crafted fixture name rides Finding->message into the architectural
     * notes block. The reject arm must refuse the run before writeln(), so
     * no ESC byte ever lands in the BufferedOutput — plain theme included
     * (Theme::plain() neutralizes this file's own Style, not an intruder).
     */
    public function testArchitecturalMessageWithForgeByteIsRefused(): void
    {
        $finding = new Finding(
            analyzer: 'SolidAnalyzer',
            code: 'srp-mixed-concerns',
            message: "cluster pairs persistence with side effects in 'OSC52\x1b]52;c;AABBCc=\x07.php'",
            severity: Finding::SEVERITY_WARNING,
        );
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);

        try {
            $this->renderWithFindings([$finding], $buffer);
            $this->fail('an ESC-bearing architectural message must be refused, not printed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('phpdup: CliReporter refused to embed architectural finding message', $e->getMessage());
            $this->assertStringContainsString('escape byte (0x1B)', $e->getMessage());
        }

        $this->assertStringNotContainsString("\x1b", $buffer->fetch(), 'no control byte may reach the sink before the refusal');
    }

    /**
     * once-034 (once-S15): the suggestion arm is the second gate — a clean
     * message must not smuggle a CR/ESC-bearing suggestion past the block.
     */
    public function testArchitecturalSuggestionWithForgeByteIsRefused(): void
    {
        $finding = new Finding(
            analyzer: 'ClusterHistoryAnalyzer',
            code: 'history-lone-fix',
            message: 'clean prose about the drift',
            severity: Finding::SEVERITY_WARNING,
            suggestion: "port the fix\x1b[31m — or exclude the path\r",
        );
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);

        try {
            $this->renderWithFindings([$finding], $buffer);
            $this->fail('an ESC-bearing architectural suggestion must be refused, not printed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refused to embed architectural finding suggestion', $e->getMessage());
        }

        $this->assertStringNotContainsString("\x1b", $buffer->fetch());
        $this->assertStringNotContainsString("\r", $buffer->fetch());
    }

    /**
     * Acceptance 2: plain-theme behavior is otherwise unchanged — clean
     * notes keep the exact pre-step framing (the gate never rewrites, only
     * refuses), so the pin diff shows only the scrub.
     */
    public function testCleanArchitecturalNotesPassThroughByteIdentical(): void
    {
        $findings = [
            new Finding('SolidAnalyzer', 'srp-mixed-concerns', 'pair A touches db and mail', Finding::SEVERITY_ERROR),
            new Finding(
                'ClusterHistoryAnalyzer', 'history-lone-fix',
                'A.php diverged recently', Finding::SEVERITY_WARNING,
                'Port the lone fix to the remaining clone members.',
            ),
        ];
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);
        $this->renderWithFindings($findings, $buffer);
        $rendered = $buffer->fetch();

        $this->assertStringContainsString('  [ERROR] srp-mixed-concerns — pair A touches db and mail', $rendered);
        $this->assertStringContainsString('  [WARNING] history-lone-fix — A.php diverged recently', $rendered);
        $this->assertStringContainsString('       ↳ Port the lone fix to the remaining clone members.', $rendered);
        $this->assertStringNotContainsString("\x1b", $rendered, 'plain theme stays ANSI-free');
    }

    /** @param list<Finding> $findings */
    private function renderWithFindings(array $findings, BufferedOutput $out): void
    {
        $config = new Config(paths: [$this->tmp], exclude: []);

        $cluster = new Cluster('PAIR', [
            new Block($this->tmp . '/A.php', new LineRange(1, 3), 'method', 'Acme', 'A', 'run', new Nop()),
            new Block($this->tmp . '/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
        ], 0.9, false);
        $cluster->impact = 2;
        $cluster->architecturalFindings = $findings;

        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: $config,
        );

        (new CliReporter())->render($report, $out);
    }

    private function renderBanner(?string $sortSpec, string $verbosity = CliReporter::VERBOSITY_FULL): string
    {
        $config = $sortSpec === null
            ? new Config(paths: [$this->tmp], exclude: [])
            : new Config(paths: [$this->tmp], exclude: [], sort: $sortSpec);

        $cluster = new Cluster('PAIR', [
            new Block($this->tmp . '/A.php', new LineRange(1, 3), 'method', 'Acme', 'A', 'run', new Nop()),
            new Block($this->tmp . '/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
        ], 0.9, false);
        $cluster->impact = 2;

        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: $config,
        );

        $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);
        (new CliReporter($verbosity))->render($report, $out);

        return $out->fetch();
    }
}
