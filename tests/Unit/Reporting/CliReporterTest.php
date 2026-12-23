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

    /**
     * E-03 (once-067): the scan-note census rides the trailer at normal
     * verbosity and is muted by --quiet exactly like every other report
     * line — the gate is the OutputInterface verbosity, not a CliReporter
     * mode, so the serve tier (four-stage, no ReportStage) never prints it
     * and the plain CLI run with notes prints ONE census line. This pins
     * the --quiet leg that the pager E-01 raw-write path shares (a quiet
     * BufferedOutput renders nothing, and ReportStage buffers at the
     * parent's verbosity, so --quiet suppresses the census on BOTH the
     * inline and paged legs).
     */
    public function testScanNoteCensusIsMutedUnderQuietVerbosity(): void
    {
        $cluster = new Cluster('PAIR', [
            new Block($this->tmp . '/A.php', new LineRange(1, 3), 'method', 'Acme', 'A', 'run', new Nop()),
            new Block($this->tmp . '/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
        ], 0.9, false);
        $cluster->impact = 2;
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster],
            config: new Config(paths: [$this->tmp], exclude: []),
            scanNotes: ['skipped unreadable path /x (permission denied)'],
        );

        $normal = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);
        (new CliReporter())->render($report, $normal);
        $this->assertStringContainsString(
            '1 scan note — pass --json to read them',
            $normal->fetch(),
            'default verbosity says the notes exist',
        );

        $quiet = new BufferedOutput(OutputInterface::VERBOSITY_QUIET, decorated: false);
        (new CliReporter())->render($report, $quiet);
        $this->assertStringNotContainsString(
            'scan note',
            $quiet->fetch(),
            '--quiet suppresses the census line (the once-067 acceptance leg)',
        );
    }

    /**
     * once-S62 (php-dup-finder-once-131): scrub() is now the TWO-LAYER
     * composition venue — control substitution first, markup escape last.
     * A member name forged with both an ESC byte and a formatter tag must
     * print: ESC as the one visible replacement char (once-S15 arm intact),
     * the tag bytes as LITERAL text (choke arm), in both postures.
     */
    public function testS62ScrubComposesSubstituteThenChokeOnForgedName(): void
    {
        foreach ([true, false] as $decorated) {
            $posture = $decorated ? 'decorated' : 'plain';
            $weird   = 'a<info>b</info>c.php';
            $cluster = new Cluster('PAIR', [
                new Block('/tmp/s62/' . $weird, new LineRange(1, 3), 'method', 'Acme', 'A', "m\x1b[31mz<fg=red>x", new Nop()),
                new Block('/tmp/s62/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
            ], 0.9, false);
            $cluster->impact = 2;

            $report = new Report(
                files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster],
                config: new Config(paths: ['/tmp/s62'], exclude: []),
            );
            $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
            (new CliReporter())->render($report, $out);

            $visible = (string) preg_replace('/\x1b\[[0-9;]*m/', '', str_replace("\r", '', $out->fetch()));
            $this->assertStringContainsString(
                $weird,
                $visible,
                "the bracketed file bytes must survive as literal text, not be consumed as markup ($posture)",
            );
            $this->assertStringContainsString(
                '[31mz<fg=red>x',
                $visible,
                "the substituted ESC arm and the escaped tag arm both stay visible ($posture)",
            );
            $this->assertStringNotContainsString('&lt;', $visible, "no entities residue class ($posture)");
        }
    }

    /**
     * once-S62: the architectural notes message/suggestion sinks were the
     * last raw interpolations in the reporter (the reject gate above them
     * is the once-S15 input sanitizer, a DISTINCT concern from markup
     * escaping at the sink). Markup-bearing prose must print literally.
     */
    public function testS62ArchNotesPrintBracketedMessageAndSuggestionOnce(): void
    {
        $findings = [new Finding(
            'SolidAnalyzer',
            'srp-mixed-concerns',
            'pair splits a<info>b</info>c across layers',
            Finding::SEVERITY_WARNING,
            'extract the repo<x>name access behind one door',
        )];

        foreach ([true, false] as $decorated) {
            $posture = $decorated ? 'decorated' : 'plain';
            $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
            $this->renderWithFindings($findings, $buffer);

            $visible = (string) preg_replace('/\x1b\[[0-9;]*m/', '', str_replace("\r", '', $buffer->fetch()));
            $this->assertStringContainsString(
                'pair splits a<info>b</info>c across layers',
                $visible,
                "message bytes round-trip the formatter ($posture)",
            );
            $this->assertStringContainsString(
                '↳ extract the repo<x>name access behind one door',
                $visible,
                "suggestion bytes round-trip the formatter ($posture)",
            );
            $this->assertStringNotContainsString('&lt;', $visible, "no entities residue ($posture)");
        }
    }
}
