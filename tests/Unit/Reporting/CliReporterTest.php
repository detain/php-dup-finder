<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;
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
