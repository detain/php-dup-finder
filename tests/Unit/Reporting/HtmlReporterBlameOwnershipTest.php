<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\ClusterHistory;
use Phpdup\Reporting\HtmlReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;

/**
 * once-S190 — the HTML cluster card gains an Ownership section that is
 * armed ONLY by the --history sidecar. Pins: both authors of a
 * two-author sidecar render with their dates and the honesty caption,
 * git metadata is escaped through the file's own esc() venue (a crafted
 * author name cannot inject script — CSP era respected), an unarmed run
 * carries no ownership markup at all, and a sidecar keyed to another
 * cluster does not leak onto this card.
 */
final class HtmlReporterBlameOwnershipTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string)sys_get_temp_dir() . '/phpdup-html-s190-' . uniqid('', true);
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmp);
    }

    public function testArmedCardNamesBothAuthorsAndCarriesHonestCaption(): void
    {
        $page = $this->renderCard($this->history([
            'C-OWN' => [
                ['file' => 'a.php', 'author' => 'Ann <ann@example.com>', 'date' => '2026-01-02'],
                ['file' => 'b.php', 'author' => 'Bob', 'date' => null],
            ],
        ]));

        self::assertStringContainsString('<h2>Ownership</h2>', $page);
        self::assertStringContainsString('commit attribution, not provenance', $page);
        self::assertStringContainsString('Ann &lt;ann@example.com&gt;', $page);
        self::assertStringContainsString('<code>a.php</code>', $page);
        self::assertStringContainsString('(2026-01-02)', $page);
        self::assertStringContainsString('Bob', $page);
    }

    public function testCraftedAuthorBytesAreEscapedNotEchoed(): void
    {
        $page = $this->renderCard($this->history([
            'C-OWN' => [
                ['file' => '<b>x.php</b>', 'author' => '<script>alert(1)</script>', 'date' => null],
            ],
        ]));

        self::assertStringNotContainsString('<script>alert(1)</script>', $page);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
        self::assertStringNotContainsString('<code><b>', $page, 'file names ride the same esc() venue');
    }

    public function testUnarmedCardCarriesNoOwnershipMarkup(): void
    {
        $page = $this->renderCard(null);

        self::assertStringNotContainsString('Ownership', $page);
        self::assertStringNotContainsString('class="ownership"', $page);
    }

    public function testSidecarForAnotherClusterDoesNotLeak(): void
    {
        $page = $this->renderCard($this->history([
            'C-OTHER' => [
                ['file' => 'z.php', 'author' => 'Zoe', 'date' => '2026-02-01'],
            ],
        ]));

        self::assertStringNotContainsString('Ownership', $page);
        self::assertStringNotContainsString('Zoe', $page);
    }

    public function testNullAuthorHonestFallbackRenders(): void
    {
        $page = $this->renderCard($this->history([
            'C-OWN' => [
                ['file' => 'a.php', 'author' => null, 'date' => null],
            ],
        ]));

        self::assertStringContainsString('<em>no committed authorship yet</em>', $page);
    }

    /** @param array<string, list<array{file: string, author: string|null, date: string|null}>> $ownership */
    private function history(array $ownership): ClusterHistory
    {
        return new ClusterHistory(rows: [], windowMonths: 12, omitted: 0, notes: [], ownership: $ownership);
    }

    private function renderCard(?ClusterHistory $history): string
    {
        $cluster = new Cluster('C-OWN', [
            new Block($this->tmp . '/A.php', new LineRange(1, 3), 'method', 'Acme', 'A', 'run', new Nop()),
            new Block($this->tmp . '/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
        ], 0.9, false);
        $cluster->impact = 2;

        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster],
            config: new Config(paths: [$this->tmp], exclude: []),
            clusterHistory: $history,
        );

        $dir = $this->tmp . '/html-' . uniqid('', true);
        (new HtmlReporter())->writeTo($report, $dir);

        return (string)file_get_contents($dir . '/cluster-001.html');
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
