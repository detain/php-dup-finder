<?php
declare(strict_types=1);

namespace Phpdup\Server;

use Phpdup\Util\Json;
use Phpdup\Util\Version;

/**
 * JSON-RPC 2.0 agent tool surface for `phpdup serve` (item 8.3,
 * docs/adr/0004-agent-tool-surface.md).
 *
 * A minimal MCP-shaped tool layer mounted on the existing HTTP server:
 * `POST /mcp` (opt-in via `--mcp`, unarmed by default). Four agent-facing
 * query tools read the retained report projection (ReportIndex), plus
 * `analyze` and `job_status` passthroughs so an agent can drive the full
 * recall loop without leaving the RPC surface:
 *
 *  - find_clones                   — clones of this function (file+line
 *                                    or qualified name)
 *  - twins_of_directory            — twins of this directory
 *  - census_idiom                  — census this idiom
 *  - reimplementations_of_helper   — re-implementations of this helper
 *
 * Transport decisions (all recorded in the ADR): stateless — no session
 * lifecycle; notifications are acknowledged with 202 and carry no state;
 * `initialized` is accepted as a no-op. Bearer/trust gating is inherited
 * from Application (the route sits behind both gates), and every tool
 * result is read-only report data — no mutation tools exist here (apply
 * stays a deliberate CLI act, ADR 0002).
 *
 * False-authority guard: every payload carries the source it answered
 * from (`rollups` producer vs cluster-co-occurrence fallback, `idiom_census`
 * producer vs pattern-tag fallback, `symbol_findings` vs name-cohort
 * fallback) and lists which producer blocks were absent in the run. An
 * agent can always tell a producer answer from a reconstruction.
 */
final class ToolServer
{
    /**
     * MCP protocol version advertised on initialize.
     */
    public const PROTOCOL_VERSION = '2025-06-18';

    /**
     * Default result page sizes; every listing tool accepts `limit`.
     */
    public const DEFAULT_LIMIT = 25;

    /**
     * Hard ceiling on requested page sizes.
     */
    public const MAX_LIMIT = 200;

    private const JOB_PATTERN = '/^[0-9a-f]{16}$/';

    // shell-S37 (php-dup-finder-shell-037) established the response encode
    // posture shared by every wire-bound reply here; shell-S50 (json-venue
    // consolidation) moved the flags themselves into the shared venue: the
    // three send() sites below route through Phpdup\Util\Json, which forces
    // exactly JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE on top of
    // the unescaped-slash formatting they still pass. The doctrine is
    // unchanged: invalid-UTF-8 bytes echoed back from request args
    // (find_clones' `query.file`, an unknown tool's name, the request id)
    // become U+FFFD replacements instead of a thrown JsonException; the
    // residual non-substitutable failure classes (INF/NaN, >512 nesting)
    // still surface — into a structured -32603 envelope, never a bare
    // transport 500 (ServeCommand crash-protection is the backstop that
    // must never be reached from this class).

    /**
     * @param \Closure(string[], bool): array{status: int, body: string} $submitJob
     *        Forwards to the existing enqueue path (Application::handleEnqueueJob)
     *        so payloads meet the identical token/trust/path gates.
     * @param \Closure(string): ?array<string, mixed> $statusJob
     *        Returns the reconciled queue row (Application pulls async
     *        results first so a just-completed job is queryable).
     * @param \Closure(string): ?array<string, mixed>|null $loadResult
     *        Reads + decodes the persisted result file for lazy
     *        retention on the miss path.
     */
    public function __construct(
        private readonly ReportIndex $index,
        private readonly \Closure $submitJob,
        private readonly \Closure $statusJob,
        private readonly ?\Closure $loadResult = null
    ) {
    }

    /**
     * Handle one parsed JSON-RPC request envelope.
     *
     * @param array<array-key, mixed> $rpc
     * @return array{status: int, body: ?string} body null = no content (notifications)
     */
    public function request(array $rpc): array
    {
        $jsonrpc = $rpc['jsonrpc'] ?? null;
        $method = $rpc['method'] ?? null;
        $id = $rpc['id'] ?? null;

        if ($jsonrpc !== '2.0' || !is_string($method) || $method === '') {
            return self::errorResponse(400, -32600, 'invalid JSON-RPC 2.0 envelope', null);
        }

        $isNotification = $id === null;
        if ($isNotification && !str_starts_with($method, 'notifications/')) {
            return self::errorResponse(400, -32600, 'a non-notification request requires an id', null);
        }

        if ($isNotification) {
            // accepted-and-dropped (stateless surface): initialize/
            // cancelled/call-on-cancelled notifications carry no response
            // body; the Streamable-HTTP binding mandates 202 Accepted
            // (r1 m-3 — earlier 204 corrected to spec).
            return ['status' => 202, 'body' => null];
        }

        $typedId = is_int($id) || is_string($id) ? $id : null;
        if ($typedId === null) {
            // shell-034 (sh-32): an out-of-shape id is NEVER echoed. A JSON
            // int that overflowed to float (e.g. 99999999999999999999999
            // decodes to 1.0E+22) would stringify through the encoder as
            // `1.0e+22` — a float-bearing "id" that violates JSON-RPC echo
            // fidelity — and an INF/NaN id (door-reachable via 1e999) would
            // push the encode itself into the -32603 degrade path. The
            // refusal keeps its own -32600 identity and answers id null.
            return self::errorResponse(400, -32600, 'request id must be an integer or string', null);
        }

        $params = $rpc['params'] ?? [];
        if (!is_array($params)) {
            $params = [];
        }

        try {
            switch ($method) {
                case 'initialize':
                    return self::okResponse($typedId, [
                        'protocolVersion' => self::PROTOCOL_VERSION,
                        'capabilities' => ['tools' => ['listChanged' => false]],
                        'serverInfo' => ['name' => 'phpdup-serve', 'version' => Version::STRING],
                        'instructions' => 'Query phpdup duplication reports over retained job data. '
                            . 'Run "analyze", poll "job_status" until completed, then use the four '
                            . 'recall tools: the agent starts from complete recall instead of grep '
                            . 'samples, and every result labels the source it was computed from.',
                    ]);

                case 'ping':
                    return self::okResponse($typedId, new \stdClass());

                case 'tools/list':
                    return self::okResponse($typedId, ['tools' => self::toolDefinitions()]);

                case 'tools/call':
                    return $this->handleToolCall($typedId, $params);

                default:
                    return self::errorResponse(200, -32601, 'unknown method: ' . $method, $typedId);
            }
        } catch (\JsonException $e) {
            return self::errorResponse(200, -32603, 'internal error: ' . $e->getMessage(), $typedId);
        }
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array{status: int, body: ?string}
     */
    private function handleToolCall(int|string $id, array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return self::errorResponse(200, -32602, 'tools/call requires a tool name', $id);
        }

        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            $args = [];
        }

        try {
            $outcome = match ($name) {
                'analyze' => $this->toolAnalyze($args),
                'job_status' => $this->toolJobStatus($args),
                'find_clones' => $this->toolFindClones($args),
                'twins_of_directory' => $this->toolTwinsOfDirectory($args),
                'census_idiom' => $this->toolCensusIdiom($args),
                'reimplementations_of_helper' => $this->toolReimplementations($args),
                default => null,
            };

            if ($outcome === null) {
                return self::errorResponse(200, -32602, 'unknown tool: ' . $name, $id);
            }

            // shell-S37 (php-dup-finder-shell-037): the payload encode now
            // sits inside the same JsonException handling as the dispatch
            // above. shell-S50: the encode rides the shared venue, which
            // forces the same substitution posture (invalid-UTF-8 bytes
            // echoed from request args, e.g. find_clones' query.file, a tool
            // name) and the throwing posture; residual unencodable payload
            // classes (INF/NaN, depth) degrade
            // to a structured -32603 here, never to a transport failure.
            return self::okResponse($id, [
                'content' => [[
                    'type' => 'text',
                    'text' => Json::encode($outcome['payload'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                ]],
                'isError' => $outcome['isError'],
            ]);
        } catch (\JsonException $e) {
            return self::errorResponse(200, -32603, 'internal error: ' . $e->getMessage(), $id);
        }
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function toolAnalyze(array $args): array
    {
        $paths = $args['paths'] ?? null;
        if (!is_array($paths) || $paths === []) {
            return $this->refusal('analyze requires a non-empty "paths" array of root-relative directories');
        }

        $list = [];
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                return $this->refusal('every path must be a non-empty string');
            }

            $list[] = $path;
        }

        $exactOnly = self::boolArg($args, 'exact_only');
        if ($exactOnly === null) {
            return $this->refusal('exact_only must be a boolean');
        }

        $response = ($this->submitJob)($list, $exactOnly);
        $decoded = json_decode($response['body'], true);
        $body = is_array($decoded) ? $decoded : ['raw' => $response['body']];

        $forwarded = $response['status'] === 202;
        return [
            'payload' => [
                'status' => $response['status'],
                'accepted' => $forwarded,
                'body' => $body,
                'next' => $forwarded && isset($body['job_id']) && is_string($body['job_id'])
                    ? 'poll job_status with this job_id until completed, then query the recall tools'
                    : null,
            ],
            'isError' => !$forwarded,
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function toolJobStatus(array $args): array
    {
        $jobId = $args['job_id'] ?? null;
        if (!is_string($jobId) || preg_match(self::JOB_PATTERN, $jobId) !== 1) {
            return $this->refusal('job_status requires a "job_id" (16-char lowercase hex, as returned by analyze)');
        }

        $row = ($this->statusJob)($jobId);
        if ($row === null) {
            return $this->refusal('no such job: ' . $jobId . ' (evicted past TTL, or never queued on this server)', $jobId);
        }

        return [
            'payload' => [
                'job_id' => $jobId,
                'status' => (string)($row['status'] ?? 'unknown'),
                'summary' => $row['result'] ?? null,
            ],
            'isError' => false,
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function toolFindClones(array $args): array
    {
        $jobId = $args['job_id'] ?? null;
        if (!is_string($jobId) || preg_match(self::JOB_PATTERN, $jobId) !== 1) {
            return $this->refusal('find_clones requires a "job_id" (16-char lowercase hex, as returned by analyze)');
        }

        // once-145: shape-gate the optional bool before any lazy-retention
        // work, mirroring the HTTP door's refuse-before-mint posture.
        $anchorOnly = self::boolArg($args, 'anchor_only');
        if ($anchorOnly === null) {
            return $this->refusal('anchor_only must be a boolean');
        }

        $retained = $this->ensureRetained($jobId);
        if ($retained === 'gone') {
            return $this->refusal('job ' . $jobId . ' has no retained report (evicted or expired) — re-run analyze', $jobId);
        }

        if ($retained === 'malformed') {
            return $this->refusal('job ' . $jobId . ' completed with an unreadable report — nothing to recall', $jobId);
        }

        $file = $args['file'] ?? null;
        $line = $args['line'] ?? null;
        $qualified = $args['qualified_name'] ?? null;

        if ((!is_string($file) || $file === '') && (!is_string($qualified) || $qualified === '')) {
            return $this->refusal(
                'find_clones requires a "qualified_name", or a "file" (with an optional "line" inside the clone)',
                $jobId
            );
        }

        $limit = self::limitArg($args);

        $rawHits = [];
        $byName = [];
        if (is_string($qualified) && $qualified !== '') {
            $byName = $this->index->findClonesByName($jobId, $qualified);
            foreach ($byName as $hit) {
                $rawHits[] = $hit;
            }
        }

        $fileHits = [];
        if (is_string($file) && $file !== '') {
            $lineInt = is_int($line) && $line > 0 ? $line : null;
            $fileHits = $this->index->findClones($jobId, $file, $lineInt);
        }

        foreach ($fileHits as $hit) {
            $rawHits[] = $hit;
        }

        $seenClusterIds = [];
        $clusters = [];
        foreach ($rawHits as $hit) {
            $cluster = $hit['cluster'];
            $id = (string)($cluster['id'] ?? '');
            if (isset($seenClusterIds[$id])) {
                continue;
            }

            $seenClusterIds[$id] = true;
            $members = [];
            $anchor = $hit['anchor'] ?? null;
            foreach ($cluster['members'] ?? [] as $member) {
                if (!is_array($member)) {
                    continue;
                }

                if ($anchorOnly && $member !== $anchor) {
                    continue;
                }

                $members[] = $member;
            }

            $clusters[] = [
                'cluster_id' => $id,
                'kind' => $cluster['kind'] ?? null,
                'exact' => $cluster['exact'] ?? null,
                'similarity' => $cluster['similarity'] ?? null,
                'impact' => $cluster['impact'] ?? null,
                'signature' => $cluster['signature'] ?? null,
                'pattern_tags' => $cluster['pattern_tags'] ?? [],
                'members' => $members,
            ];
        }

        $total = count($clusters);
        return [
            'payload' => [
                'job_id' => $jobId,
                'source' => 'report_index',
                'query' => ['file' => is_string($file) ? $file : null, 'line' => is_int($line) ? $line : null, 'qualified_name' => is_string($qualified) ? $qualified : null],
                'clusters_total' => $total,
                'clusters' => array_slice($clusters, 0, $limit),
                'truncated' => $total > $limit || ($this->index->projection($jobId)['meta']['truncated'] ?? false),
                'missing_producers' => [],
            ],
            'isError' => false,
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function toolTwinsOfDirectory(array $args): array
    {
        $jobId = $args['job_id'] ?? null;
        if (!is_string($jobId) || preg_match(self::JOB_PATTERN, $jobId) !== 1) {
            return $this->refusal('twins_of_directory requires a "job_id" (16-char lowercase hex, as returned by analyze)');
        }

        $directory = $args['directory'] ?? null;
        if (!is_string($directory) || $directory === '') {
            return $this->refusal('twins_of_directory requires a "directory" (root-relative path as recorded in the report)', $jobId);
        }

        $retained = $this->ensureRetained($jobId);
        if ($retained === 'gone') {
            return $this->refusal('job ' . $jobId . ' has no retained report (evicted or expired) — re-run analyze', $jobId);
        }

        if ($retained === 'malformed') {
            return $this->refusal('job ' . $jobId . ' completed with an unreadable report — nothing to recall', $jobId);
        }

        $limit = self::limitArg($args);
        $dir = rtrim(str_replace('\\', '/', $directory), '/');
        $missing = [];

        $rollups = $this->index->rollups($jobId);
        if ($rollups !== null) {
            $pairs = [];
            foreach ($rollups['twin_pairs'] ?? [] as $pair) {
                if (!is_array($pair)) {
                    continue;
                }

                $a = (string)($pair['a_root'] ?? '') . '|' . (string)($pair['a_path'] ?? '');
                $b = (string)($pair['b_root'] ?? '') . '|' . (string)($pair['b_path'] ?? '');
                if (!self::pairTouches($a, $dir) && !self::pairTouches($b, $dir)) {
                    continue;
                }

                $pairs[] = $pair;
            }

            $mirrored = [];
            foreach ($rollups['mirrored_directories'] ?? [] as $mirror) {
                if (!is_array($mirror)) {
                    continue;
                }

                if (!self::pathTouches((string)($mirror['dir_a'] ?? ''), $dir) && !self::pathTouches((string)($mirror['dir_b'] ?? ''), $dir)) {
                    continue;
                }

                $mirrored[] = $mirror;
            }

            return [
                'payload' => [
                    'job_id' => $jobId,
                    'source' => 'corpus_rollups',
                    'directory' => $directory,
                    'pairs_total' => count($pairs),
                    'pairs' => array_slice($pairs, 0, $limit),
                    'mirrored_directories_total' => count($mirrored),
                    'mirrored_directories' => array_slice($mirrored, 0, $limit),
                    // Producer row caps (RollupAnalyzer TOP_PAIRS/TOP_DIRS) surface under the
                    // SHIPPED key names pairs_truncated/dirs_truncated — the count trimmed past
                    // the cap, visible so the tool never under-reports completeness (r1 M-1).
                    'producer_pairs_truncated' => (int) ($rollups['pairs_truncated'] ?? 0),
                    'producer_dirs_truncated' => (int) ($rollups['dirs_truncated'] ?? 0),
                    'truncated' => count($pairs) > $limit
                        || count($mirrored) > $limit
                        || (int) ($rollups['pairs_truncated'] ?? 0) > 0
                        || (int) ($rollups['dirs_truncated'] ?? 0) > 0,
                    'missing_producers' => [],
                ],
                'isError' => false,
            ];
        }

        $missing[] = 'rollups';
        $pairs = [];
        foreach ($this->index->directoryPairsFromClusters($jobId, $dir) as $pair) {
            $pairs[] = $pair;
        }

        return [
            'payload' => [
                'job_id' => $jobId,
                'source' => 'cluster-cooccurrence-fallback',
                'directory' => $directory,
                'pairs_total' => count($pairs),
                'pairs' => array_slice($pairs, 0, $limit),
                'truncated' => count($pairs) > $limit || ($this->index->projection($jobId)['meta']['truncated'] ?? false),
                'missing_producers' => $missing,
                'note' => 'rollup producers were not armed for this job (run with --rollups): file-pair co-membership reconstructed from cluster rows, not the coverage-weighted twin analysis',
            ],
            'isError' => false,
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function toolCensusIdiom(array $args): array
    {
        $jobId = $args['job_id'] ?? null;
        if (!is_string($jobId) || preg_match(self::JOB_PATTERN, $jobId) !== 1) {
            return $this->refusal('census_idiom requires a "job_id" (16-char lowercase hex, as returned by analyze)');
        }

        $retained = $this->ensureRetained($jobId);
        if ($retained === 'gone') {
            return $this->refusal('job ' . $jobId . ' has no retained report (evicted or expired) — re-run analyze', $jobId);
        }

        if ($retained === 'malformed') {
            return $this->refusal('job ' . $jobId . ' completed with an unreadable report — nothing to recall', $jobId);
        }

        $query = $args['query'] ?? null;
        $query = is_string($query) ? $query : null;
        $limit = self::limitArg($args);

        $census = $this->index->idiomCensus($jobId);
        if ($census !== null) {
            $rows = [];
            $needle = $query === null ? '' : strtolower($query);
            foreach ($census['rows'] ?? [] as $row) {
                if (!is_array($row)) {
                    continue;
                }

                if ($needle !== '') {
                    $haystacks = strtolower(
                        (string)($row['abstract'] ?? '') . "\0" .
                        (string)($row['root'] ?? '') . "\0" .
                        (string)($row['hash'] ?? '')
                    );
                    if (strpos($haystacks, $needle) === false) {
                        continue;
                    }
                }

                $rows[] = $row;
            }

            return [
                'payload' => [
                    'job_id' => $jobId,
                    'source' => 'idiom_census',
                    'query' => $query,
                    'hashes_total' => (int)($census['hashes'] ?? 0),
                    'sites_total' => (int)($census['sites'] ?? 0),
                    'rows_returned' => count($rows),
                    'rows' => array_slice($rows, 0, $limit),
                    'truncated' => count($rows) > $limit,
                    'missing_producers' => [],
                ],
                'isError' => false,
            ];
        }

        $tagRows = $this->index->tagCensus($jobId);
        $needle = $query === null ? '' : strtolower($query);
        $filtered = [];
        foreach ($tagRows as $row) {
            if ($needle !== '' && !str_contains(strtolower((string)$row['tag']), $needle)) {
                continue;
            }

            $filtered[] = $row;
        }

        return [
            'payload' => [
                'job_id' => $jobId,
                'source' => 'pattern-tags-fallback',
                'query' => $query,
                'rows_returned' => count($filtered),
                'rows' => array_slice($filtered, 0, $limit),
                'truncated' => count($filtered) > $limit || ($this->index->projection($jobId)['meta']['truncated'] ?? false),
                'missing_producers' => ['idiom_census'],
                'note' => 'census producer was not armed for this job (run with --idiom-census): rows reconstructed from cluster pattern tags, not hash-normalized idiom sites',
            ],
            'isError' => false,
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function toolReimplementations(array $args): array
    {
        $jobId = $args['job_id'] ?? null;
        if (!is_string($jobId) || preg_match(self::JOB_PATTERN, $jobId) !== 1) {
            return $this->refusal('reimplementations_of_helper requires a "job_id" (16-char lowercase hex, as returned by analyze)');
        }

        $name = $args['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return $this->refusal('reimplementations_of_helper requires a "name" (function/method name, optionally qualified)', $jobId);
        }

        $retained = $this->ensureRetained($jobId);
        if ($retained === 'gone') {
            return $this->refusal('job ' . $jobId . ' has no retained report (evicted or expired) — re-run analyze', $jobId);
        }

        if ($retained === 'malformed') {
            return $this->refusal('job ' . $jobId . ' completed with an unreadable report — nothing to recall', $jobId);
        }

        $limit = self::limitArg($args);
        $symbolFindings = [];
        $cohorts = $this->index->helperNameMatches($jobId, $name);
        foreach ($this->index->findClonesByName($jobId, $name) as $hit) {
            $cluster = $hit['cluster'];
            foreach ($cluster['symbol_findings'] ?? [] as $finding) {
                if (is_array($finding)) {
                    $symbolFindings[] = ['cluster_id' => (string)($cluster['id'] ?? ''), 'code' => (string)($finding['code'] ?? ''), 'message' => (string)($finding['message'] ?? '')];
                }
            }
        }

        $source = $symbolFindings !== [] ? 'symbol_findings+name-cohort' : 'name-cohort-fallback';
        $missing = $symbolFindings === [] ? ['symbol producers (run with --symbols)'] : [];

        return [
            'payload' => [
                'job_id' => $jobId,
                'source' => $source,
                'name' => $name,
                'cohorts_total' => count($cohorts),
                'cohorts' => array_slice($cohorts, 0, $limit),
                'symbol_findings' => $symbolFindings,
                'truncated' => count($cohorts) > $limit || ($this->index->projection($jobId)['meta']['truncated'] ?? false),
                'missing_producers' => $missing,
            ],
            'isError' => false,
        ];
    }

    /**
     * Ensure a retained projection exists for the job; lazily rebuilds
     * from the persisted result file when the projection was lost to an
     * index eviction while the queue row survived.
     *
     * @return 'retained'|'gone'|'malformed'
     */
    private function ensureRetained(string $jobId): string
    {
        if ($this->index->has($jobId)) {
            return 'retained';
        }

        if ($this->loadResult === null) {
            return 'gone';
        }

        $decoded = ($this->loadResult)($jobId);
        if ($decoded === null) {
            return 'gone';
        }

        return $this->index->retain($jobId, $decoded) ? 'retained' : 'malformed';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function toolDefinitions(): array
    {
        $jobIdProp = [
            'type' => 'string',
            'description' => 'Job id returned by analyze (16-char lowercase hex).',
            'pattern' => '^[0-9a-f]{16}$',
        ];
        $limitProp = [
            'type' => 'integer',
            'description' => 'Maximum rows returned (default ' . self::DEFAULT_LIMIT . ', ceiling ' . self::MAX_LIMIT . ').',
            'minimum' => 1,
            'maximum' => self::MAX_LIMIT,
        ];

        return [
            [
                'name' => 'analyze',
                'description' => 'Queue a duplicate-analysis job over root-relative paths and return its job_id. Same gates as POST /jobs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'paths' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Root-relative directories to analyze.'],
                        'exact_only' => ['type' => 'boolean', 'description' => 'Restrict to exact clones (default false).'],
                    ],
                    'required' => ['paths'],
                ],
            ],
            [
                'name' => 'job_status',
                'description' => 'Report one job row (id, status, summary). Poll until completed before querying the recall tools.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['job_id' => $jobIdProp],
                    'required' => ['job_id'],
                ],
            ],
            [
                'name' => 'find_clones',
                'description' => 'Find clones of this function: every cluster containing a member at (file+line) or matching a qualified name. The agent starts from complete recall instead of grep samples.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'job_id' => $jobIdProp,
                        'file' => ['type' => 'string', 'description' => 'Report-relative file path of the queried function.'],
                        'line' => ['type' => 'integer', 'description' => 'A line inside the queried block (omit to match any block in the file).'],
                        'qualified_name' => ['type' => 'string', 'description' => 'Namespace\\Class::method or bare member name. A fully-qualified needle matches exactly; only when no member carries the full name does the query broaden to the trailing segment (disclosed fallback).'],
                        'anchor_only' => ['type' => 'boolean', 'description' => 'Return only the anchor member rows (default false: full member cohort).'],
                        'limit' => $limitProp,
                    ],
                ],
            ],
            [
                'name' => 'twins_of_directory',
                'description' => 'List twins of this directory: coverage-weighted twin pairs and mirrored-directory rows from the rollup producer (or a file-pair reconstruction when the producer was not armed).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'job_id' => $jobIdProp,
                        'directory' => ['type' => 'string', 'description' => 'Root-relative directory as recorded in report paths.'],
                        'limit' => $limitProp,
                    ],
                    'required' => ['job_id', 'directory'],
                ],
            ],
            [
                'name' => 'census_idiom',
                'description' => 'Census this idiom: hash-normalized structural idiom rows (abstract, root, sites, files, locations) from the census producer, or a pattern-tag reconstruction when the producer was not armed. Optional query filters by substring of the abstract/root/hash.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'job_id' => $jobIdProp,
                        'query' => ['type' => 'string', 'description' => 'Optional substring filter over idiom rows.'],
                        'limit' => $limitProp,
                    ],
                    'required' => ['job_id'],
                ],
            ],
            [
                'name' => 'reimplementations_of_helper',
                'description' => 'List re-implementations of this helper: every cluster cohort whose members re-carry the helper name, plus symbol-pair findings when the symbol producers were armed.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'job_id' => $jobIdProp,
                        'name' => ['type' => 'string', 'description' => 'Function/method name (optionally qualified).'],
                        'limit' => $limitProp,
                    ],
                    'required' => ['job_id', 'name'],
                ],
            ],
        ];
    }

    private static function pathTouches(string $path, string $dir): bool
    {
        $p = rtrim(str_replace('\\', '/', $path), '/');
        if ($p === $dir || str_starts_with($p, $dir . '/') || str_starts_with($dir, $p . '/')) {
            return true;
        }

        // Segment tolerance: report/rollup paths may be stored absolute
        // while the query directory is relative (mirrors ReportIndex).
        return $dir !== '' && (str_contains($p, '/' . $dir . '/') || str_ends_with($p, '/' . $dir));
    }

    private static function pairTouches(string $joined, string $dir): bool
    {
        // joined = "a_root|a_path" form; root may be empty for single-root runs
        $pipe = strpos($joined, '|');
        $root = $pipe === false ? '' : substr($joined, 0, $pipe);
        $path = $pipe === false ? $joined : substr($joined, $pipe + 1);
        if ($root !== '') {
            $path = rtrim(str_replace('\\', '/', $root), '/') . '/' . ltrim($path, '/');
        }

        return self::pathTouches($path, $dir);
    }

    /**
     * @param array<array-key,mixed> $args
     */
    private static function limitArg(array $args): int
    {
        $limit = $args['limit'] ?? null;
        if (!is_int($limit) || $limit < 1) {
            return self::DEFAULT_LIMIT;
        }

        return min($limit, self::MAX_LIMIT);
    }

    /**
     * Read an optional boolean tool argument through the HTTP door's
     * truthiness grammar (once-145): the key is admitted only when absent
     * or holding a real boolean — 'yes', '1', 'true', 'TRUE', explicit
     * null and every other garbage are refused, never coerced — so a
     * same-named input can no longer classify differently on `/mcp` than
     * on `POST /analyze` / `POST /jobs`. The door's home of the rule is
     * {@see Application::exactOnlyViolation()}; the refusal sentence is
     * that helper's own, key-swapped, and the parity pin in
     * ToolServerTest drives one table through both transports.
     *
     * @param array<array-key,mixed> $args
     * @return bool|null Null signals a shape violation: the caller refuses.
     */
    private static function boolArg(array $args, string $key): ?bool
    {
        if (!array_key_exists($key, $args)) {
            return false;
        }

        $value = $args[$key];

        return is_bool($value) ? $value : null;
    }

    /**
     * @return array{payload: array<string, mixed>, isError: bool}
     */
    private function refusal(string $message, ?string $jobId = null): array
    {
        $payload = ['error' => $message];
        if ($jobId !== null) {
            $payload['job_id'] = $jobId;
        }

        return ['payload' => $payload, 'isError' => true];
    }

    /**
     * @param array<array-key, mixed>|object $result
     * @return array{status: int, body: string}
     */
    private static function okResponse(int|string $id, array|object $result): array
    {
        return self::send(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /**
     * Every caller passes an id already parsed by the shape gate above:
     * int|string echoes verbatim, null answers id-less. The old `mixed`
     * voice was what let the raw float id reach the wire (sh-32).
     *
     * @return array{status: int, body: string}
     */
    private static function errorResponse(int $status, int $code, string $message, int|string|null $id): array
    {
        return self::send($status, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]);
    }

    /**
     * @param array<string, mixed> $envelope
     * @return array{status: int, body: string}
     */
    private static function send(int $status, array $envelope): array
    {
        try {
            // shell-S37 (php-dup-finder-shell-037): the wire always answers
            // a JSON-RPC envelope. shell-S50 routes the encode through the
            // shared venue, which forces the very flags RESPONSE_FLAGS
            // carried (JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE on
            // top of JSON_UNESCAPED_SLASHES — clean envelopes stay
            // byte-identical). When the envelope itself cannot be
            // encoded for a non-substitutable reason (a result nested past
            // the depth cap, an INF/NaN value surfaced from a tool payload),
            // the offending value is dropped for null and the response
            // degrades to a flat, always-encodable -32603 — escaping this
            // method would reach ServeCommand's crash-protection as a bare
            // transport 500, breaking the documented contract. sh-32
            // removed the id from that failure class: the -32600 shape gate
            // now answers out-of-shape ids with null, never an echo.
            $body = Json::encode($envelope, JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            $body = Json::encode([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32603, 'message' => 'internal error: ' . $e->getMessage()],
            ], JSON_UNESCAPED_SLASHES);
        }

        return [
            'status' => $status,
            'body' => $body,
        ];
    }
}
