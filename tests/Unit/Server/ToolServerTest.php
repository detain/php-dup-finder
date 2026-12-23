<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use Phpdup\Server\ReportIndex;
use Phpdup\Server\ToolServer;
use PHPUnit\Framework\TestCase;

/**
 * JSON-RPC envelope, tool roster and tool behaviours of the 8.3 agent
 * surface (docs/adr/0004-agent-tool-surface.md). Protocol-level only:
 * the query helpers themselves are pinned in ReportIndexTest.
 */
final class ToolServerTest extends TestCase
{
    private const JOB = 'aabbccddeeff0011';

    private ReportIndex $index;
    private ToolServer $server;

    /** @var \Closure(string[], bool): array{status:int, body:string} */
    private \Closure $submit;

    /** @var \Closure(string): ?array<string, mixed> */
    private \Closure $status;

    protected function setUp(): void
    {
        $this->index = new ReportIndex(static fn(): int => 1_000_000);
        $this->submit = static fn(array $paths, bool $exactOnly): array => [
            'status' => 202,
            'body' => json_encode(['job_id' => self::JOB, 'paths' => $paths, 'exact_only' => $exactOnly], JSON_THROW_ON_ERROR),
        ];
        $this->status = static fn(string $jobId): ?array => $jobId === self::JOB
            ? ['id' => $jobId, 'status' => JobQueue::STATUS_COMPLETED, 'result' => ['files' => 1]]
            : null;
        $this->server = new ToolServer($this->index, $this->submit, $this->status);
    }

    /**
     * @param array<array-key, mixed> $rpc
     * @return array{status:int, body:string}
     */
    private function rpc(array $rpc): array
    {
        return $this->server->request($rpc);
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<int, mixed>
     */
    private function tool(string $name, array $params = []): array
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name] + $params]);
        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        if (isset($envelope['error'])) {
            return ['__rpc_error__' => $envelope['error']];
        }

        /** @var array<int, mixed> $decoded */
        $decoded = json_decode($envelope['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        return $decoded + ['__isError__' => $envelope['result']['isError']];
    }

    public function testInvalidEnvelopeRejected(): void
    {
        $bad = [
            [],
            ['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 1],
        ];
        foreach ($bad as $rpc) {
            $response = $this->rpc($rpc);
            $this->assertSame(400, $response['status']);
            $envelope = json_decode($response['body'], true);
            $this->assertSame(-32600, $envelope['error']['code']);
        }
    }

    public function testNonNotificationWithoutIdIsError(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping']);
        $this->assertSame(400, $response['status']);
    }

    public function testNotificationsAcceptedWithoutContent(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertSame(202, $response['status']);
        $this->assertNull($response['body']);
    }

    public function testUnknownMethodIsJsonRpcError(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 'x', 'method' => 'resources/list']);
        $this->assertSame(200, $response['status']);
        $envelope = json_decode($response['body'], true);
        $this->assertSame(-32601, $envelope['error']['code']);
        $this->assertSame('x', $envelope['id']);
    }

    public function testInitializeHandshake(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => ToolServer::PROTOCOL_VERSION, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '0']]]);
        $envelope = json_decode($response['body'], true);
        $this->assertSame(200, $response['status']);
        $this->assertSame(ToolServer::PROTOCOL_VERSION, $envelope['result']['protocolVersion']);
        $this->assertSame('phpdup-serve', $envelope['result']['serverInfo']['name']);
        $this->assertNotEmpty($envelope['result']['serverInfo']['version']);
        $this->assertFalse($envelope['result']['capabilities']['tools']['listChanged']);
        $this->assertStringContainsString('complete recall', $envelope['result']['instructions']);
    }

    public function testPingReturnsEmptyResult(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
        $envelope = json_decode($response['body'], true);
        $this->assertSame([], $envelope['result']);
    }

    public function testToolsListRosterAndSchemas(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
        $envelope = json_decode($response['body'], true);
        $names = array_column($envelope['result']['tools'], 'name');
        $this->assertSame(
            ['analyze', 'job_status', 'find_clones', 'twins_of_directory', 'census_idiom', 'reimplementations_of_helper'],
            $names
        );

        $byName = [];
        foreach ($envelope['result']['tools'] as $tool) {
            $byName[$tool['name']] = $tool;
            $this->assertSame('object', $tool['inputSchema']['type']);
            $this->assertNotEmpty($tool['description']);
        }

        $this->assertSame(['paths'], $byName['analyze']['inputSchema']['required']);
        $this->assertSame(['job_id', 'directory'], $byName['twins_of_directory']['inputSchema']['required']);
        $this->assertSame(['job_id', 'name'], $byName['reimplementations_of_helper']['inputSchema']['required']);
        $this->assertSame(['job_id'], $byName['census_idiom']['inputSchema']['required']);
        $this->assertArrayNotHasKey('required', $byName['find_clones']['inputSchema']);
    }

    public function testUnknownToolIsJsonRpcErrorNotCrash(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'apply_fix', 'arguments' => []]]);
        $envelope = json_decode($response['body'], true);
        $this->assertSame(-32602, $envelope['error']['code']);
        $this->assertStringContainsString('apply_fix', $envelope['error']['message']);
    }

    public function testToolCallWithoutName(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => []]);
        $envelope = json_decode($response['body'], true);
        $this->assertSame(-32602, $envelope['error']['code']);
    }

    public function testAnalyzeForwardsAndReportsNext(): void
    {
        $result = $this->tool('analyze', ['arguments' => ['paths' => ['src']]]);
        $this->assertFalse($result['__isError__']);
        $this->assertSame(202, $result['status']);
        $this->assertTrue($result['accepted']);
        $this->assertSame(self::JOB, $result['body']['job_id']);
        $this->assertStringContainsString('job_status', $result['next']);
    }

    public function testAnalyzeRefusesMissingPaths(): void
    {
        $result = $this->tool('analyze', ['arguments' => []]);
        $this->assertTrue($result['__isError__']);
        $this->assertStringContainsString('paths', $result['error']);
    }

    public function testAnalyzeSurfacesForwardedRefusal(): void
    {
        $this->server = new ToolServer(
            $this->index,
            static fn(array $paths, bool $exactOnly): array => ['status' => 400, 'body' => '{"error":"path escapes root"}'],
            $this->status
        );
        $result = $this->tool('analyze', ['arguments' => ['paths' => ['../outside']]]);
        $this->assertTrue($result['__isError__']);
        $this->assertFalse($result['accepted']);
        $this->assertSame('path escapes root', $result['body']['error']);
        $this->assertNull($result['next']);
    }

    public function testJobStatusHappyAndMissing(): void
    {
        $result = $this->tool('job_status', ['arguments' => ['job_id' => self::JOB]]);
        $this->assertFalse($result['__isError__']);
        $this->assertSame(JobQueue::STATUS_COMPLETED, $result['status']);
        $this->assertSame(['files' => 1], $result['summary']);

        $result = $this->tool('job_status', ['arguments' => ['job_id' => 'ffffffffffffffff']]);
        $this->assertTrue($result['__isError__']);
        $this->assertStringContainsString('no such job', $result['error']);
    }

    public function testJobStatusRejectsMalformedId(): void
    {
        $result = $this->tool('job_status', ['arguments' => ['job_id' => 'nope']]);
        $this->assertTrue($result['__isError__']);
        $this->assertStringContainsString('16-char', $result['error']);
    }

    public function testFindClonesRequiresTarget(): void
    {
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => []]);
        $result = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB]]);
        $this->assertTrue($result['__isError__']);
        $this->assertStringContainsString('qualified_name', $result['error']);
    }

    public function testFindClonesMissAsksReAnalyze(): void
    {
        $result = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'file' => 'src/a.php']]);
        $this->assertTrue($result['__isError__']);
        $this->assertSame(self::JOB, $result['job_id']);
        $this->assertStringContainsString('re-run analyze', $result['error']);
    }

    public function testFindClonesHitsWithSourceLabels(): void
    {
        $members = static fn(string $file, int $start): array => [
            'file' => $file, 'start' => $start, 'end' => $start + 5,
            'kind' => 'function', 'namespace' => 'App', 'class' => 'X', 'name' => 'helper',
        ];
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => [
            ['id' => 'c-1', 'kind' => 'function', 'exact' => true, 'similarity' => 1.0, 'impact' => 3.0, 'signature' => 's', 'pattern_tags' => [], 'members' => [$members('src/a.php', 10), $members('src/b.php', 20)], 'symbol_findings' => []],
            ['id' => 'c-2', 'kind' => 'function', 'exact' => false, 'similarity' => 0.8, 'impact' => 1.0, 'signature' => 's2', 'pattern_tags' => ['guard-clause'], 'members' => [$members('src/z.php', 1)], 'symbol_findings' => []],
        ]]);

        $result = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'file' => 'src/a.php', 'line' => 12]]);
        $this->assertFalse($result['__isError__']);
        $this->assertSame('report_index', $result['source']);
        $this->assertSame(1, $result['clusters_total']);
        $this->assertSame(['c-1'], array_column($result['clusters'], 'cluster_id'));
        $this->assertCount(2, $result['clusters'][0]['members']);
        $this->assertFalse($result['truncated']);

        // Qualified name leg adds nothing new for the same cluster.
        $byName = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'qualified_name' => 'App\\X::helper']]);
        $this->assertSame(['c-1', 'c-2'], array_column($byName['clusters'], 'cluster_id'));

        // anchor_only keeps just the matched member.
        $anchor = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'file' => 'src/a.php', 'line' => 12, 'anchor_only' => true]]);
        $this->assertCount(1, $anchor['clusters'][0]['members']);
    }

    /**
     * once-145 parity pin: /mcp boolArg mirrors the HTTP door's truthiness
     * grammar. One table drives both transports — every mistyped value is
     * refused identically (HTTP 400 / MCP tool refusal, same sentence),
     * every admitted value (real booleans, absent default) classifies the
     * same on both. Inputs of the same name can no longer disagree.
     */
    public function testBoolArgMirrorsHttpDoorTruthinessGrammar(): void
    {
        /** @var list<mixed> $mistyped */
        $mistyped = ['yes', '1', 'true', 'TRUE', 'false', 'FALSE', 'no', '0', 'on', 'off', '', 'garbage', 1, 0, -1, 1.5, null, [], ['x']];

        foreach ($mistyped as $value) {
            $label = is_scalar($value) ? var_export($value, true) : gettype($value);

            $door = Application::exactOnlyViolation(['exact_only' => $value]);
            $this->assertNotNull($door, 'the HTTP door must refuse ' . $label);

            $mcp = $this->tool('analyze', ['arguments' => ['paths' => ['src/a.php'], 'exact_only' => $value]]);
            $this->assertTrue($mcp['__isError__'], '/mcp must refuse exact_only ' . $label);
            $this->assertSame($door['error'], $mcp['error'], 'both transports speak the same sentence for ' . $label);
        }

        // The same grammar arms the other bool argument, and the shape gate
        // fires before any lazy-retention work (door's refuse-before-mint).
        foreach ($mistyped as $value) {
            $label = is_scalar($value) ? var_export($value, true) : gettype($value);
            $anchor = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'file' => 'src/a.php', 'line' => 12, 'anchor_only' => $value]]);
            $this->assertTrue($anchor['__isError__'], 'find_clones must refuse anchor_only ' . $label);
            $this->assertSame('anchor_only must be a boolean', $anchor['error']);
        }

        // Admitted truthiness: absent or a real boolean, identical verdicts.
        $this->assertNull(Application::exactOnlyViolation([]));
        $this->assertNull(Application::exactOnlyViolation(['exact_only' => true]));
        $this->assertNull(Application::exactOnlyViolation(['exact_only' => false]));

        $trueRun = $this->tool('analyze', ['arguments' => ['paths' => ['src/a.php'], 'exact_only' => true]]);
        $this->assertFalse($trueRun['__isError__']);
        $this->assertTrue($trueRun['body']['exact_only'], 'admitted true is forwarded untouched');

        $falseRun = $this->tool('analyze', ['arguments' => ['paths' => ['src/a.php'], 'exact_only' => false]]);
        $this->assertFalse($falseRun['__isError__']);
        $this->assertFalse($falseRun['body']['exact_only'], 'admitted false is forwarded untouched');

        $absentRun = $this->tool('analyze', ['arguments' => ['paths' => ['src/a.php']]]);
        $this->assertFalse($absentRun['__isError__']);
        $this->assertFalse($absentRun['body']['exact_only'], 'absent keeps the default full analysis');
    }

    public function testTwinsPrefersProducerRollups(): void
    {
        $this->index->retain(self::JOB, ['summary' => ['rollups' => [
            'twin_pairs' => [
                ['a_root' => '', 'a_path' => 'src/payment', 'b_root' => '', 'b_path' => 'tests/payment', 'a_to_b' => 0.9, 'b_to_a' => 0.7, 'seed_best' => null, 'coverage' => 0.8, 'linked_cluster_ids' => ['c-1'], 'seed_direct' => true],
                ['a_root' => '', 'a_path' => 'src/other', 'b_root' => '', 'b_path' => 'lib/other', 'a_to_b' => 0.5, 'b_to_a' => 0.5, 'seed_best' => null, 'coverage' => 0.5, 'linked_cluster_ids' => [], 'seed_direct' => false],
            ],
            'mirrored_directories' => [['dir_a' => 'src/payment', 'dir_b' => 'tests/payment', 'pairs' => 2, 'coverage' => 0.8]],
            'totals' => ['mirrored_directories' => 1],
            // The producer's SHIPPED row-cap key names (RollupAnalyzer) — a rename-vs-rename
            // drift (r1 M-1 read keys the producer never emits) went blind exactly here.
            'pairs_truncated' => 0,
            'dirs_truncated' => 0,
        ]], 'clusters' => []]);

        $result = $this->tool('twins_of_directory', ['arguments' => ['job_id' => self::JOB, 'directory' => 'src/payment']]);
        $this->assertFalse($result['__isError__']);
        $this->assertSame('corpus_rollups', $result['source']);
        $this->assertSame([], $result['missing_producers']);
        $this->assertCount(1, $result['pairs']);
        $this->assertSame('src/payment', $result['pairs'][0]['a_path']);
        $this->assertCount(1, $result['mirrored_directories']);
        $this->assertFalse($result['truncated']);

        $root = $this->tool('twins_of_directory', ['arguments' => ['job_id' => self::JOB, 'directory' => 'src/other']]);
        $this->assertCount(1, $root['pairs']);
    }

    public function testTwinsSurfacesProducerRowCapCounts(): void
    {
        // r1 M-1: when RollupAnalyzer trimmed rows at TOP_PAIRS/TOP_DIRS the authoritative
        // arm must report truncated:true and surface the counts — never a completeness lie.
        $this->index->retain(self::JOB, ['summary' => ['rollups' => [
            'twin_pairs' => [
                ['a_root' => '', 'a_path' => 'src/payment', 'b_root' => '', 'b_path' => 'tests/payment', 'a_to_b' => 0.9, 'b_to_a' => 0.7, 'seed_best' => null, 'coverage' => 0.8, 'linked_cluster_ids' => ['c-1'], 'seed_direct' => true],
            ],
            'pairs_truncated' => 40,
            'mirrored_directories' => [],
            'dirs_truncated' => 7,
        ]], 'clusters' => []]);

        $result = $this->tool('twins_of_directory', ['arguments' => ['job_id' => self::JOB, 'directory' => 'src/payment']]);
        $this->assertSame('corpus_rollups', $result['source']);
        $this->assertTrue($result['truncated']);
        $this->assertSame(40, $result['producer_pairs_truncated']);
        $this->assertSame(7, $result['producer_dirs_truncated']);
    }

    public function testRollupTruncationKeyPairingBelt(): void
    {
        // Static belt (8.2 fold-pin precedent): the consumer must read the producer's real
        // keys and must never resurrect the invented pair. rename-vs-rename drift fails red.
        $producer = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Reporting/RollupAnalyzer.php');
        $consumer = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Server/ToolServer.php');
        $this->assertStringContainsString("'pairs_truncated'", $producer);
        $this->assertStringContainsString("'dirs_truncated'", $producer);
        $this->assertStringNotContainsString("'twin_pairs_truncated'", $producer);
        $this->assertStringNotContainsString("'mirrored_directories_truncated'", $producer);
        $this->assertStringContainsString("\$rollups['pairs_truncated']", $consumer);
        $this->assertStringContainsString("\$rollups['dirs_truncated']", $consumer);
        $this->assertStringNotContainsString("\$rollups['twin_pairs_truncated']", $consumer);
        $this->assertStringNotContainsString("\$rollups['mirrored_directories_truncated']", $consumer);
    }

    public function testTwinsFallsBackWithHonestLabel(): void
    {
        $members = static fn(string $file): array => ['file' => $file, 'start' => 1, 'end' => 9, 'kind' => 'function', 'namespace' => '', 'class' => '', 'name' => 'h'];
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => [
            ['id' => 'c-1', 'kind' => 'function', 'exact' => false, 'similarity' => 0.7, 'impact' => 1.0, 'signature' => '', 'pattern_tags' => [], 'members' => [$members('src/p/a.php'), $members('src/q/b.php')]],
        ]]);

        $result = $this->tool('twins_of_directory', ['arguments' => ['job_id' => self::JOB, 'directory' => 'src/p']]);
        $this->assertFalse($result['__isError__']);
        $this->assertSame('cluster-cooccurrence-fallback', $result['source']);
        $this->assertSame(['rollups'], $result['missing_producers']);
        $this->assertStringContainsString('not the coverage-weighted', $result['note']);
        $this->assertCount(1, $result['pairs']);
        $this->assertSame('src/p/a.php', $result['pairs'][0]['dir_file']);
        $this->assertSame('src/q/b.php', $result['pairs'][0]['partner_file']);
    }

    public function testCensusPrefersProducerRows(): void
    {
        $this->index->retain(self::JOB, ['summary' => ['idiom_census' => [
            'hashes' => 7,
            'sites' => 15,
            'rows' => [
                ['hash' => 'h1', 'abstract' => 'if-chain', 'nodes' => 4, 'root' => 'Stmt_If', 'sites' => 9, 'files' => 3, 'locations' => ['src/a.php:4', 'src/b.php:8']],
                ['hash' => 'h2', 'abstract' => 'try-wrap', 'nodes' => 3, 'root' => 'Stmt_TryCatch', 'sites' => 6, 'files' => 2, 'locations' => ['src/c.php:2']],
            ],
        ]], 'clusters' => []]);

        $all = $this->tool('census_idiom', ['arguments' => ['job_id' => self::JOB]]);
        $this->assertSame('idiom_census', $all['source']);
        $this->assertSame(7, $all['hashes_total']);
        $this->assertCount(2, $all['rows']);

        $filtered = $this->tool('census_idiom', ['arguments' => ['job_id' => self::JOB, 'query' => 'TRY']]);
        $this->assertCount(1, $filtered['rows']);
        $this->assertSame('h2', $filtered['rows'][0]['hash']);
    }

    public function testCensusFallsBackToPatternTags(): void
    {
        $members = static fn(string $file): array => ['file' => $file, 'start' => 1, 'end' => 9, 'kind' => 'function', 'namespace' => '', 'class' => '', 'name' => 'h'];
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => [
            ['id' => 'c-1', 'kind' => 'function', 'exact' => false, 'similarity' => 0.7, 'impact' => 1.0, 'signature' => '', 'pattern_tags' => ['sql-builder'], 'members' => [$members('src/a.php'), $members('src/b.php')]],
        ]]);

        $result = $this->tool('census_idiom', ['arguments' => ['job_id' => self::JOB, 'query' => 'sql']]);
        $this->assertSame('pattern-tags-fallback', $result['source']);
        $this->assertSame(['idiom_census'], $result['missing_producers']);
        $this->assertStringContainsString('--idiom-census', $result['note']);
        $this->assertSame('sql-builder', $result['rows'][0]['tag']);
    }

    public function testReimplementationsCohortAndSymbolFindings(): void
    {
        $members = static fn(string $file, string $class): array => ['file' => $file, 'start' => 1, 'end' => 9, 'kind' => 'method', 'namespace' => 'App', 'class' => $class, 'name' => 'looksTheSame'];
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => [
            ['id' => 'c-1', 'kind' => 'method', 'exact' => false, 'similarity' => 0.7, 'impact' => 1.0, 'signature' => '', 'pattern_tags' => [], 'members' => [$members('src/a.php', 'A'), $members('src/b.php', 'B')],
                'architectural_findings' => [['analyzer' => 'SymbolDuplication', 'code' => 'symbol-pair-merged', 'severity' => 'medium', 'message' => 'App\\A::looksTheSame vs App\\B::looksTheSame', 'suggestion' => 'x']]],
        ]]);

        $result = $this->tool('reimplementations_of_helper', ['arguments' => ['job_id' => self::JOB, 'name' => 'looksTheSame']]);
        $this->assertFalse($result['__isError__']);
        $this->assertSame('symbol_findings+name-cohort', $result['source']);
        $this->assertSame([], $result['missing_producers']);
        $this->assertCount(1, $result['cohorts']);
        $this->assertCount(1, $result['symbol_findings']);

        // Without symbol findings the source says so honestly.
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => [
            ['id' => 'c-1', 'kind' => 'method', 'exact' => false, 'similarity' => 0.7, 'impact' => 1.0, 'signature' => '', 'pattern_tags' => [], 'members' => [$members('src/a.php', 'A'), $members('src/b.php', 'B')]],
        ]]);
        $fallback = $this->tool('reimplementations_of_helper', ['arguments' => ['job_id' => self::JOB, 'name' => 'looksTheSame']]);
        $this->assertSame('name-cohort-fallback', $fallback['source']);
        $this->assertNotEmpty($fallback['missing_producers']);
    }

    public function testLimitAndTruncation(): void
    {
        $members = static fn(string $file): array => ['file' => $file, 'start' => 1, 'end' => 9, 'kind' => 'function', 'namespace' => '', 'class' => '', 'name' => 'duped'];
        $clusters = [];
        for ($i = 0; $i < 40; $i++) {
            $clusters[] = ['id' => 'c-' . $i, 'kind' => 'function', 'exact' => false, 'similarity' => 0.7, 'impact' => 1.0, 'signature' => '', 'pattern_tags' => [], 'members' => [$members('src/a' . $i . '.php'), $members('src/b' . $i . '.php')]];
        }
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => $clusters]);

        $clamped = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'file' => 'src/a1.php', 'limit' => 5]]);
        $this->assertCount(1, $clamped['clusters']);
        $this->assertFalse($clamped['truncated']);

        $byName = $this->tool('find_clones', ['arguments' => ['job_id' => self::JOB, 'qualified_name' => 'duped', 'limit' => 5]]);
        $this->assertCount(5, $byName['clusters']);
        $this->assertTrue($byName['truncated'], '40 hits trimmed to the page size');
    }

    public function testLazyRetentionFromFileClosure(): void
    {
        $server = new ToolServer(
            $this->index,
            $this->submit,
            $this->status,
            function (string $jobId): ?array {
                if ($jobId !== self::JOB) {
                    return null;
                }
                return ['summary' => [], 'clusters' => [
                    ['id' => 'c-1', 'kind' => 'function', 'exact' => false, 'similarity' => 0.7, 'impact' => 1.0, 'signature' => 'sg', 'pattern_tags' => [], 'members' => [
                        ['file' => 'src/a.php', 'start' => 1, 'end' => 5, 'kind' => 'function', 'namespace' => 'App', 'class' => 'A', 'name' => 'duped'],
                        ['file' => 'src/b.php', 'start' => 1, 'end' => 5, 'kind' => 'function', 'namespace' => 'App', 'class' => 'B', 'name' => 'duped'],
                    ]],
                ]];
            }
        );

        $response = $server->request(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'find_clones', 'arguments' => ['job_id' => self::JOB, 'file' => 'src/a.php']]]);
        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $payload = json_decode($envelope['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($envelope['result']['isError']);
        $this->assertSame(1, $payload['clusters_total']);
        $this->assertTrue($this->index->has(self::JOB), 'lazy retainer rebuilt the projection');
    }

    public function testArrayShapeOfToolCallArgumentsNotRequired(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'job_status']]);
        $envelope = json_decode($response['body'], true);
        // arguments omitted entirely: the job_id guard rejects politely.
        $this->assertTrue($envelope['result']['isError']);
    }

    /**
     * shell-S37 (php-dup-finder-shell-037) pin: an RPC whose result echoes
     * an invalid-UTF-8 request string (find_clones' query.file) answers a
     * structured JSON-RPC envelope with U+FFFD substitutions — the response
     * encode never throws its way out to a bare transport 500.
     */
    public function testInvalidUtf8EchoedArgReturnsStructuredEnvelopeWithSubstitutedBytes(): void
    {
        $this->index->retain(self::JOB, ['summary' => [], 'clusters' => []]);

        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => ['name' => 'find_clones', 'arguments' => ['job_id' => self::JOB, 'file' => "src/\xff\xfe.php"]],
        ]);

        $this->assertSame(200, $response['status']);
        // The wire body itself must be valid JSON (json_decode with
        // JSON_THROW_ON_ERROR would fail on raw malformed bytes).
        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('result', $envelope);
        $this->assertSame(7, $envelope['id']);

        // Raw invalid bytes never reach the wire; json_encode escapes the
        // substituted U+FFFD as \ufffd (the encoder's own posture on this
        // build), so the body is pure ASCII-safe JSON for the echo.
        $this->assertStringNotContainsString("\xff\xfe", $response['body']);
        $this->assertStringContainsString('\\ufffd', $response['body']);

        $text = json_decode($envelope['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString("\xef\xbf\xbd", $text['query']['file'], 'the decoded echo carries real U+FFFD substituted bytes');
        $this->assertSame("src/\xef\xbf\xbd\xef\xbf\xbd.php", $text['query']['file']);
        $this->assertFalse($envelope['result']['isError']);
    }

    /**
     * shell-S37 pin: invalid bytes in an echoed refusal (unknown tool name)
     * substitute at the envelope encode, so the refusal keeps its own
     * -32602 code instead of laundering through an encode throw.
     */
    public function testInvalidUtf8ToolNameEchoKeepsRefusalCodeWithSubstitution(): void
    {
        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 8,
            'method' => 'tools/call',
            'params' => ['name' => "w\xfb\xff-tool", 'arguments' => []],
        ]);

        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32602, $envelope['error']['code']);
        $this->assertStringContainsString("w\xef\xbf\xbd\xef\xbf\xbd-tool", $envelope['error']['message']);
        $this->assertStringNotContainsString("\xfb\xff", $response['body']);
    }

    /**
     * shell-S37 pin MOVED by sh-32 (php-dup-finder-shell-034): an id no
     * encoder can emit (INF — json_decode maps 1e999 to float INF, so this
     * is door-reachable over HTTP with a fully valid JSON body) no longer
     * rides the encode-throw degrade to -32603 — the -32600 shape gate
     * refuses it with a null id first, so the refusal keeps its own
     * identity. The -32603 lane itself stays alive for result payloads
     * (see the residual-payload pin below).
     */
    public function testUnencodableIdRefusedByShapeGateWithNullId(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => INF, 'method' => 'ping']);

        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(400, $response['status']);
        $this->assertSame(-32600, $envelope['error']['code']);
        $this->assertSame('request id must be an integer or string', $envelope['error']['message']);
        $this->assertNull($envelope['id']);
    }

    /**
     * sh-32 acceptance: a JSON int that overflowed to float on decode
     * (99999999999999999999999 is 24 nines, so it lands on the nearest
     * double 1.0E+23) is an out-of-shape id — the refusal answers
     * `"id":null` with the same -32600 text instead of stringifying the
     * float onto the wire and breaking echo fidelity.
     */
    public function testOversizedJsonIdRefusedWithNullIdNotFloatEcho(): void
    {
        $rpc = json_decode('{"jsonrpc":"2.0","id":99999999999999999999999,"method":"ping"}', true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1.0e23, $rpc['id'], 'the decoded id is a float — the very class this gate refuses');

        $response = $this->rpc($rpc);
        $this->assertSame(400, $response['status']);
        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32600, $envelope['error']['code']);
        $this->assertSame('request id must be an integer or string', $envelope['error']['message']);
        $this->assertNull($envelope['id']);
        $this->assertStringContainsString('"id":null', $response['body']);
        foreach (['1.0e+22', '1.0E+22', '1.0e+23', '1.0E+23'] as $spelling) {
            $this->assertStringNotContainsString($spelling, $response['body']);
        }
    }

    /**
     * sh-32: every non-int/non-string id shape (float, bool, list, map)
     * answers the same null-id refusal — a raw out-of-shape value never
     * reaches the echo lane.
     */
    public function testEveryOutOfShapeIdEchoesNull(): void
    {
        foreach ([1.5, true, ['a'], (object) ['a' => 1]] as $shape) {
            $response = $this->rpc(['jsonrpc' => '2.0', 'id' => $shape, 'method' => 'ping']);
            $this->assertSame(400, $response['status']);
            $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(-32600, $envelope['error']['code']);
            $this->assertNull($envelope['id']);
        }
    }

    /**
     * sh-32 acceptance twin: in-shape ids still echo verbatim — ints at the
     * platform extremes on the ok lane, strings on the error lane.
     */
    public function testInShapeIdsStillEchoVerbatim(): void
    {
        foreach ([0, 7, -42, PHP_INT_MAX, PHP_INT_MIN] as $id) {
            $envelope = json_decode($this->rpc(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'ping'])['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($id, $envelope['id']);
        }

        foreach (['x', 'call-7', '99999999999999999999999'] as $id) {
            $envelope = json_decode($this->rpc(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'resources/list'])['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(-32601, $envelope['error']['code']);
            $this->assertSame($id, $envelope['id'], 'a numeric LOOKING string id is trustworthy echo territory');
        }
    }

    /**
     * shell-S37: the existing JsonException -> -32603 handling stays green
     * for the non-substitutable failure class (a tool payload carrying
     * INF, e.g. surfaced from a persisted 1e999 number) — the response
     * encode now sits inside that handling, so the wire still answers a
     * structured envelope.
     */
    public function testResidualUnencodablePayloadStillAnswersNegative32603(): void
    {
        $this->server = new ToolServer(
            $this->index,
            static fn(array $paths, bool $exactOnly): array => ['status' => 202, 'body' => '{"job_id":"' . self::JOB . '","files":1e999}'],
            $this->status
        );

        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'tools/call',
            'params' => ['name' => 'analyze', 'arguments' => ['paths' => ['src']]],
        ]);

        $envelope = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32603, $envelope['error']['code']);
        $this->assertSame(9, $envelope['id']);
        $this->assertStringStartsWith('internal error: ', $envelope['error']['message']);
    }
}
