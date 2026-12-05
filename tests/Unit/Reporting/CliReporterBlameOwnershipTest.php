<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\ClusterHistory;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-S190 — the CLI detail block shows per-member git-blame ownership
 * when (and ONLY when) the report carries the --history sidecar. Pins:
 * both authors of a two-author sidecar are named with their dates, an
 * unarmed run carries zero ownership bytes, a sidecar keyed to another
 * cluster does not leak, the null author answers with the honest
 * "no committed authorship yet" fallback, and forged control bytes in
 * git metadata never reach the terminal raw (same scrub family as the
 * member table).
 */
final class CliReporterBlameOwnershipTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string)sys_get_temp_dir() . '/phpdup-cli-s190-' . uniqid('', true);
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }

    public function testOwnershipBlockNamesBothAuthorsWithDates(): void
    {
        $rendered = $this->render($this->pairReport($this->history([
            'C-OWN' => [
                ['file' => 'a.php', 'author' => 'Ann', 'date' => '2026-01-02'],
                ['file' => 'b.php', 'author' => 'Bob', 'date' => '2026-01-03'],
            ],
        ])));

        self::assertStringContainsString('ownership — last committed author per member (git blame)', $rendered);
        self::assertStringContainsString('a.php  Ann — 2026-01-02', $rendered);
        self::assertStringContainsString('b.php  Bob — 2026-01-03', $rendered);
    }

    public function testUnarmedRunCarriesZeroOwnershipBytes(): void
    {
        $rendered = $this->render($this->pairReport(null));

        self::assertStringNotContainsString('ownership', $rendered);
        self::assertStringNotContainsString('git blame', $rendered);
    }

    public function testSidecarForAnotherClusterDoesNotLeak(): void
    {
        $rendered = $this->render($this->pairReport($this->history([
            'C-OTHER' => [
                ['file' => 'z.php', 'author' => 'Zoe', 'date' => '2026-02-01'],
            ],
        ])));

        self::assertStringNotContainsString('ownership', $rendered);
        self::assertStringNotContainsString('Zoe', $rendered);
    }

    public function testNullAuthorAnswersHonestFallback(): void
    {
        $rendered = $this->render($this->pairReport($this->history([
            'C-OWN' => [
                ['file' => 'a.php', 'author' => null, 'date' => null],
                ['file' => 'b.php', 'author' => 'Bob', 'date' => '2026-01-03'],
            ],
        ])));

        self::assertStringContainsString('a.php  no committed authorship yet', $rendered);
        self::assertStringContainsString('b.php  Bob — 2026-01-03', $rendered);
    }

    public function testForgedControlBytesInAuthorNeverReachTerminalRaw(): void
    {
        $rendered = $this->render($this->pairReport($this->history([
            'C-OWN' => [
                ['file' => "a\x1b[31m.php", 'author' => "\x1b]0;evilAnn\nBob", 'date' => '2026-01-02'],
                ['file' => 'b.php', 'author' => "Cr\rRat", 'date' => null],
            ],
        ])));

        self::assertStringNotContainsString("\x1b", $rendered, 'no raw ESC survives the ownership block (plain theme stays ANSI-free)');
        self::assertStringNotContainsString("\0", $rendered, 'no NUL forgery survives');
        self::assertStringNotContainsString("\r", $rendered, 'no CR forgery survives');
        self::assertStringNotContainsString("evilAnn\nBob", $rendered, 'a newline forgery cannot split the ownership line');
        self::assertStringContainsString('Ann', $rendered, 'the real name bytes still show — the scrub removes forgers, not data');
        self::assertStringContainsString("\u{FFFD}", $rendered, 'the visible substitute marker is what lands in the forger place');
    }

    /** @param array<string, list<array{file: string, author: string|null, date: string|null}>> $ownership */
    private function history(array $ownership): ClusterHistory
    {
        return new ClusterHistory(rows: [], windowMonths: 12, omitted: 0, notes: [], ownership: $ownership);
    }

    private function pairReport(?ClusterHistory $history): Report
    {
        $cluster = new Cluster('C-OWN', [
            new Block($this->tmp . '/A.php', new LineRange(1, 3), 'method', 'Acme', 'A', 'run', new Nop()),
            new Block($this->tmp . '/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
        ], 0.9, false);
        $cluster->impact = 2;

        return new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster],
            config: new Config(paths: [$this->tmp], exclude: []),
            clusterHistory: $history,
        );
    }

    private function render(Report $report): string
    {
        $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);
        (new CliReporter())->render($report, $out);

        return $out->fetch();
    }
}
