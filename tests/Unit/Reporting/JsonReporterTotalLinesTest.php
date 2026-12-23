<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\JsonSchemaSpec;
use Phpdup\Reporting\Report;
use Symfony\Component\Console\Output\NullOutput;

/**
 * E-25 (once-058): the schema-1.10 `summary.total_lines` emit — the
 * scanned-LINES denominator, unconditional, trailing; null-vs-zero
 * honesty identical to the accounting buckets; duplicate density
 * (duplicated_lines / total_lines) derivable by any client from the
 * payload alone.
 */
final class JsonReporterTotalLinesTest extends TestCase
{
    public function testLegacyProducerStatesNullDenominatorNotAFabricatedZero(): void
    {
        // The hand-built library/server Report family (JsonReporterTest's
        // own fixtures, ToolServer workers): total_lines rides the
        // trailing default — present (unconditional key) but null.
        $payload = (new JsonReporter())->build(new Report(
            0, 0, 0, [], Config::defaults([]),
        ));
        $summary = $payload['summary'];
        $this->assertArrayHasKey('total_lines', $summary);
        $this->assertNull($summary['total_lines']);
    }

    public function testKeyIsTheUnconditionalTrailingEntryInSchemaOrder(): void
    {
        $payload = (new JsonReporter())->build(new Report(
            0, 0, 0, [], Config::defaults([]),
        ));
        $keys = array_keys($payload['summary']);
        $this->assertSame('total_lines', end($keys), 'trailing additive position (1.10)');
        $this->assertSame(array_keys(JsonSchemaSpec::summaryShape()), $keys, 'emitter and declared shape agree key-for-key');
    }

    public function testMeasuredDenominatorRidesThePayloadAndYieldsDensity(): void
    {
        // Real pipeline over a real corpus so numerator and denominator
        // are both measurements — the density a client computes must be
        // in [0,1] over the same payload, no server-side rounding to
        // argue with (the once-058 ask).
        $dir  = sys_get_temp_dir() . '/e25-density-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir);
        // two byte-identical method bodies inside two classes -> exact clone
        $body = <<<'PHP'
<?php
class Alpha {
    public function handle($a, $b) {
        $sum = $a + $b;
        $diff = $a - $b;
        $prod = $a * $b;
        $q = intdiv($a, max(1, $b));
        return [$sum, $diff, $prod, $q];
    }
}
PHP;
        file_put_contents("$dir/alpha.php", str_replace('Alpha', 'Alpha', $body) . "\n");
        file_put_contents("$dir/beta.php", str_replace('Alpha', 'Beta', $body) . "\n");

        try {
            $config = new Config(
                paths: [$dir],
                exclude: Config::defaults([])->exclude,
                lazyAst: false,
                minClusterImpact: 0,
            );
            $state = new PipelineState($config);
            (new ScanningStage())->run($state, new NullOutput());
            $this->assertNotNull($state->scannedLines, 'a completed scan commits the denominator');

            $report  = new Report(
                files: count($state->files),
                blocks: count($state->blocks),
                parseErrors: $state->parseErrors,
                clusters: $state->clusters,
                config: $config,
                scannedLines: $state->scannedLines,
            );
            $payload = (new JsonReporter())->build($report);

            $this->assertSame($state->scannedLines, $payload['summary']['total_lines']);
            $dup  = $payload['summary']['duplicated_lines'];
            $tot  = $payload['summary']['total_lines'];
            $this->assertIsInt($dup);
            $this->assertIsInt($tot);
            $this->assertGreaterThan(0, $tot, 'the corpus was admitted, so the denominator is real');
            $density = $dup / $tot;
            $this->assertGreaterThanOrEqual(0.0, $density);
            if ($dup > 0) {
                $this->assertLessThanOrEqual(1.0, $density, 'density is a fraction of the scanned body');
            }
        } finally {
            @unlink("$dir/alpha.php");
            @unlink("$dir/beta.php");
            @rmdir($dir);
        }
    }

    public function testZeroDenominatorIsATrackedEmptyCorpusNotNull(): void
    {
        // Hand-built Report standing in for "scan completed, nothing was
        // admitted": ScanningStage writes the int 0 (see
        // ScanningStageLinesTest), and the wire must show 0, not null.
        $payload = (new JsonReporter())->build(new Report(
            0, 0, 0, [], Config::defaults([]), scannedLines: 0,
        ));
        $this->assertSame(0, $payload['summary']['total_lines']);
    }

    public function testVersionBumpIsBookedAt110(): void
    {
        $this->assertSame('1.10', JsonSchemaSpec::SCHEMA_VERSION);
        $payload = (new JsonReporter())->build(new Report(
            0, 0, 0, [], Config::defaults([]),
        ));
        $this->assertSame('1.10', $payload['schema_version']);
    }
}
