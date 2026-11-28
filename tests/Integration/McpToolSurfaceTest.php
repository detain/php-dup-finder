<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use Phpdup\Server\ToolServer;
use PHPUnit\Framework\TestCase;

/**
 * Item 8.3 e2e: the opt-in `POST /mcp` agent tool surface driven through
 * the real in-process Application pipeline (no sockets). A served job is
 * analyzed with the shipped defaults, its projection is retained, and the
 * four recall tools answer from that retained data — the doc's
 * "complete recall instead of grep samples" loop, end to end. Unarmed,
 * `/mcp` is the ordinary 404 (the historic route table is byte-identical).
 */
final class McpToolSurfaceTest extends TestCase
{
    private string $tmp;
    private string $root;
    private string $cwdBefore;

    protected function setUp(): void
    {
        $this->tmp = (string) sys_get_temp_dir() . '/phpdup-mcp-e2e-' . uniqid('', true);
        $this->root = $this->tmp . '/corpus';
        mkdir($this->root . '/lib1', 0o775, true);
        mkdir($this->root . '/lib2', 0o775, true);

        // One helper re-implemented across twin directories, byte-identical
        // bodies sized to clear the serve-default impact floor (20).
        $pricing = "<?php\nnamespace App\\Cart;\n"
            . "function price_total( \$qty, \$unit, \$vatRate, \$coupon, \$tier ) {\n"
            . "  \$taxRate = 0.2;\n  \$subtotal = \$qty * \$unit;\n  \$discount = 0.0;\n"
            . "  \$lines = \$subtotal;\n  \$fee = \$qty + 1;\n  \$adj = \$unit - \$fee;\n"
            . "  if ( \$subtotal > 500 ) {\n    \$discount = \$subtotal * 0.05;\n  }\n"
            . "  \$net = \$subtotal - \$discount;\n  \$base = \$net * \$tier;\n"
            . "  \$extra = \$base + \$adj;\n"
            . "  if ( \$coupon > 0 ) {\n    \$extra = \$extra - \$coupon;\n  }\n"
            . "  \$tax = \$net * \$vatRate;\n  \$total = \$net + \$tax;\n"
            . "  \$credit = \$total * 0.01;\n"
            . "  if ( \$total > 1000 ) {\n    \$total = \$total * 0.97;\n  }\n"
            . "  \$rounded = round( \$total, 2 );\n  \$cents = \$rounded * 100;\n"
            . "  \$final = \$cents - \$credit;\n"
            . "  if ( \$final < 0 ) {\n    \$final = 0.0;\n  }\n"
            . "  return \$final;\n}\n";
        file_put_contents($this->root . '/lib1/pricing.php', $pricing);
        file_put_contents($this->root . '/lib2/pricing.php', $pricing);
        // A second twin family gives the directory query a partner pair.
        $shipping = "<?php\nnamespace App\\Cart;\n"
            . "function shipping_fee( \$weight, \$zone, \$fuel, \$fragile ) {\n"
            . "  \$base = 4.95;\n  \$perKg = \$weight * 0.65;\n"
            . "  \$zoneMult = \$zone > 2 ? 1.5 : 1.0;\n"
            . "  \$fee = ( \$base + \$perKg ) * \$zoneMult;\n"
            . "  \$surcharge = \$fuel * 0.02;\n"
            . "  if ( \$fragile > 0 ) {\n    \$surcharge = \$surcharge + 2.5;\n  }\n"
            . "  \$gross = \$fee + \$surcharge;\n  \$insured = \$gross * 1.1;\n"
            . "  \$taxed = \$insured * 1.2;\n  \$handling = \$taxed + 1.25;\n"
            . "  \$discounted = \$handling * 0.9;\n"
            . "  if ( \$discounted > 60 ) {\n    \$discounted = \$discounted - 5;\n  }\n"
            . "  if ( \$discounted > 40 ) {\n    \$discounted = 40.0;\n  }\n"
            . "  return round( \$discounted, 2 );\n}\n";
        file_put_contents($this->root . '/lib1/shipping.php', $shipping);
        file_put_contents($this->root . '/lib2/postage.php', $shipping);

        $this->cwdBefore = (string) getcwd();
        chdir($this->root);
    }

    protected function tearDown(): void
    {
        chdir($this->cwdBefore);
        foreach (array_reverse(self::recursiveGlob($this->root)) as $entry) {
            @unlink($entry);
        }
        @rmdir($this->root . '/lib1');
        @rmdir($this->root . '/lib2');
        @rmdir($this->root);
        @rmdir($this->tmp);
    }

    /**
     * @return list<string> deepest-first
     */
    private static function recursiveGlob(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $out = array_merge($out, self::recursiveGlob($path), [$path]);
            } elseif (is_file($path)) {
                $out[] = $path;
            }
        }
        return $out;
    }

    /**
     * @param array<array-key, mixed> $rpc
     * @return array{status:int, body:string}
     */
    private function post(Application $app, array $rpc): array
    {
        return $app->handle('POST', '/mcp', json_encode($rpc, JSON_THROW_ON_ERROR), []);
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(Application $app, string $tool, array $arguments): array
    {
        $response = $this->post($app, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);
        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('result', $envelope, $tool . ' must answer with a result');

        /** @var array<string, mixed> $payload */
        $payload = json_decode($envelope['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        return $payload + ['__isError__' => $envelope['result']['isError']];
    }

    private function armedApplication(): Application
    {
        return new Application(
            new JobQueue(),
            $this->root,
            null,
            null,
            null,
            false,
            1,
            [],
            false,
            true
        );
    }

    public function testUnarmedSurfaceIsTheOrdinaryNotFound(): void
    {
        $app = new Application(new JobQueue(), $this->root);
        $response = $this->post($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
        $this->assertSame(404, $response['status']);
        $this->assertSame('{"error":"unknown route"}', $response['body']);

        // The historic routes answer exactly as before on the same app.
        $this->assertSame(200, $app->handle('GET', '/healthz', '', [])['status']);
    }

    public function testInitializeAndToolsListOverHttp(): void
    {
        $app = $this->armedApplication();

        $init = $this->post($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
        $this->assertSame(200, $init['status']);
        $this->assertSame('application/json', $init['headers']['Content-Type']);
        $envelope = json_decode($init['body'], true);
        $this->assertSame('phpdup-serve', $envelope['result']['serverInfo']['name']);

        $list = $this->post($app, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $envelope = json_decode($list['body'], true);
        $this->assertCount(6, $envelope['result']['tools']);

        $notification = $this->post($app, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertSame(202, $notification['status'], 'Streamable-HTTP binding: notifications answer 202 (r1 m-3)');
        $this->assertSame('', $notification['body']);
        $this->assertArrayNotHasKey('Content-Type', $notification['headers'], '202 carries no content-type claim');
    }

    public function testFullRecallLoopOverRealPipeline(): void
    {
        $app = $this->armedApplication();

        $analyzed = $this->call($app, 'analyze', ['paths' => ['lib1', 'lib2']]);
        $this->assertFalse($analyzed['__isError__']);
        $jobId = $analyzed['body']['job_id'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $jobId);

        $status = $this->call($app, 'job_status', ['job_id' => $jobId]);
        $this->assertFalse($status['__isError__']);
        $this->assertSame(JobQueue::STATUS_COMPLETED, $status['status']);

        // find_clones: the pricing helper, queried inside its line range.
        $clones = $this->call($app, 'find_clones', ['job_id' => $jobId, 'file' => 'lib1/pricing.php', 'line' => 6]);
        $this->assertFalse($clones['__isError__']);
        $this->assertSame('report_index', $clones['source']);
        $this->assertGreaterThanOrEqual(1, $clones['clusters_total']);
        $files = [];
        foreach ($clones['clusters'] as $cluster) {
            foreach ($cluster['members'] as $member) {
                $files[] = (string)$member['file'];
            }
        }
        $this->assertTrue(
            (bool)array_filter($files, static fn(string $f): bool => $f === 'lib2/pricing.php' || str_ends_with($f, '/lib2/pricing.php')),
            'complete recall sees the twin file'
        );

        // twins_of_directory: served runs use the honest reconstruction.
        $twins = $this->call($app, 'twins_of_directory', ['job_id' => $jobId, 'directory' => 'lib1']);
        $this->assertFalse($twins['__isError__']);
        $this->assertContains($twins['source'], ['corpus_rollups', 'cluster-cooccurrence-fallback']);
        $this->assertGreaterThanOrEqual(1, $twins['pairs_total']);

        // census_idiom: shape-stable either source; here the fallback.
        $census = $this->call($app, 'census_idiom', ['job_id' => $jobId]);
        $this->assertFalse($census['__isError__']);
        $this->assertContains($census['source'], ['idiom_census', 'pattern-tags-fallback']);

        // reimplementations_of_helper: the byte-identical price_total pair.
        $reimpl = $this->call($app, 'reimplementations_of_helper', ['job_id' => $jobId, 'name' => 'price_total']);
        $this->assertFalse($reimpl['__isError__']);
        $this->assertGreaterThanOrEqual(1, $reimpl['cohorts_total']);
        $cohortFiles = [];
        foreach ($reimpl['cohorts'] as $cohort) {
            foreach ($cohort['members'] as $member) {
                $cohortFiles[] = (string)$member['file'];
            }
        }
        $this->assertTrue(
            (bool)array_filter($cohortFiles, static fn(string $f): bool => $f === 'lib1/pricing.php' || str_ends_with($f, '/lib1/pricing.php')),
            'the helper cohort includes the queried directory side'
        );
        $this->assertTrue(
            (bool)array_filter($cohortFiles, static fn(string $f): bool => $f === 'lib2/pricing.php' || str_ends_with($f, '/lib2/pricing.php')),
            'the helper cohort includes the re-implementing partner'
        );

        // Evicted/unknown job is an honest agent-guiding refusal.
        $gone = $this->call($app, 'find_clones', ['job_id' => 'ffffffffffffffff', 'file' => 'lib1/pricing.php']);
        $this->assertTrue($gone['__isError__']);
        $this->assertStringContainsString('re-run analyze', $gone['error']);
    }

    public function testUnknownToolOverHttpIsRpcErrorNotCrash(): void
    {
        $app = $this->armedApplication();
        $response = $this->post($app, [
            'jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call',
            'params' => ['name' => 'write_patch', 'arguments' => []],
        ]);
        $this->assertSame(200, $response['status']);
        $envelope = json_decode($response['body'], true);
        $this->assertSame(-32602, $envelope['error']['code']);
    }

    public function testBearerGateAppliesToTheToolSurface(): void
    {
        $app = new Application(
            new JobQueue(),
            $this->root,
            'sekrit-token',
            null,
            null,
            false,
            1,
            [],
            false,
            true
        );

        $anonymous = $this->post($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        $this->assertSame(401, $anonymous['status']);

        $response = $app->handle(
            'POST',
            '/mcp',
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], JSON_THROW_ON_ERROR),
            ['authorization' => 'Bearer sekrit-token']
        );
        $this->assertSame(200, $response['status']);
        $envelope = json_decode($response['body'], true);
        $this->assertArrayHasKey('result', $envelope);
    }

    public function testProtocolConstantAdvertises(): void
    {
        $app = $this->armedApplication();
        $init = $this->post($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
        $envelope = json_decode($init['body'], true);
        $this->assertSame(ToolServer::PROTOCOL_VERSION, $envelope['result']['protocolVersion']);
    }
}
