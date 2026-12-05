<?php
declare(strict_types=1);

namespace Phpdup\Server;

/**
 * Retention layer behind the opt-in agent tool surface (item 8.3,
 * docs/adr/0004-agent-tool-surface.md).
 *
 * The queue row deliberately stores only the reduced summary (ADR 0001
 * bounded-memory posture): once a job's bytes are acknowledged the full
 * report is discarded, so an agent-facing query layer has nothing to
 * recall. This index keeps a further-reduced *projection* of the decoded
 * report — cluster/member rows with identity + location fields, pattern
 * tags, symbol-pair findings, and the summary's optional `rollups` /
 * `idiom_census` blocks when the run produced them — under the same
 * 100-jobs / one-hour discipline as the queue itself (JobQueue shares
 * both constants; this index evicts on its own TTL clock).
 *
 * Projection rules:
 *  - member rows keep file/start/end/kind/namespace/class/name only;
 *  - cluster rows keep id/kind/exact/similarity/impact/pattern_tags/
 *    signature, plus symbol findings (code + message) limited to the
 *    symbol-pair-* family; pair/hole detail and report evidence keys
 *    are dropped (agent queries need recall over locations, not diffs);
 *  - a per-job cluster cap (MAX_CLUSTERS_PER_JOB) trims the lowest-impact
 *    tail and marks `truncated` visible in the projection meta;
 *  - rollups and idiom census pass through untouched when present, so a
 *    tool can answer from the producer's exact computation rather than
 *    an approximation.
 *
 * Memory stays bounded by construction: the projection is strictly
 * smaller than the report it was built from, and the whole entry is
 * dropped on queue eviction (Application::forgetAsyncJob), TTL expiry,
 * or capacity pressure (oldest evicted first).
 */
final class ReportIndex
{
    /**
     * Bound on simultaneously retained jobs — mirrors
     * JobQueue::MAX_JOBS so the index can never out-live the queue's
     * working set by more than its own discipline allows.
     */
    public const MAX_INDEXED_JOBS = 100;

    /**
     * Cluster rows retained per job. Beyond this the lowest-impact tail
     * is trimmed and the projection says so (`truncated: true`); the
     * count mirrors the serve result-file page cap so an over-cap job
     * costs bounded memory on both sides of the wire.
     */
    public const MAX_CLUSTERS_PER_JOB = 5000;

    /**
     * @var array<string, array{payload: array<string, mixed>, stored_at: int}>
     */
    private array $entries = [];
    private int $evictions = 0;

    /**
     * @param \Closure(): int|null $clock
     *        Injectable epoch clock (hermetic TTL tests); null uses
     *        `time()` exactly like JobQueue's discipline.
     */
    public function __construct(private readonly ?\Closure $clock = null)
    {
    }

    /**
     * Reap entries older than the queue's own TTL. The serve loop is a
     * serial event pump, so expiry happens lazily on each retention —
     * identical to JobQueue's before-mutation discipline.
     */
    public function purgeExpired(): void
    {
        $now = $this->now();
        foreach ($this->entries as $jobId => $entry) {
            if (($now - $entry['stored_at']) > JobQueue::JOB_TTL_SECONDS) {
                unset($this->entries[$jobId]);
            }
        }
    }

    /**
     * Retain a decoded report under the job id, replacing any prior
     * entry. Null/unstructured payloads are refused (a malformed result
     * must not shadow a possibly-good earlier retention).
     *
     * @param array<array-key,mixed>|null $decoded
     */
    public function retain(string $jobId, ?array $decoded): bool
    {
        if ($decoded === null) {
            return false;
        }

        $this->purgeExpired();
        if (!isset($this->entries[$jobId]) && count($this->entries) >= self::MAX_INDEXED_JOBS) {
            $this->evictOldest();
        }

        $this->entries[$jobId] = [
            'payload' => self::project($decoded),
            'stored_at' => $this->now(),
        ];
        return true;
    }

    /**
     * Drop a retained job (queue eviction / forget seam).
     */
    public function forget(string $jobId): void
    {
        unset($this->entries[$jobId]);
    }

    public function has(string $jobId): bool
    {
        return isset($this->entries[$jobId]);
    }

    /**
     * Number of retained jobs (bounded observability for tests/health).
     */
    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * Jobs dropped to keep the index within MAX_INDEXED_JOBS.
     */
    public function evictions(): int
    {
        return $this->evictions;
    }

    /**
     * Reduced projection for queries; null when the job is not retained.
     *
     * @return array<string, mixed>|null
     */
    public function projection(string $jobId): ?array
    {
        $entry = $this->entries[$jobId] ?? null;
        return $entry === null ? null : $entry['payload'];
    }

    /**
     * Rollups block as produced by the run (twin_pairs /
     * mirrored_directories), null when absent or malformed.
     *
     * @return array<string, mixed>|null
     */
    public function rollups(string $jobId): ?array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return null;
        }

        $rollups = $projection['summary']['rollups'] ?? null;
        return is_array($rollups) ? $rollups : null;
    }

    /**
     * Idiom census as produced by the run, null when absent or malformed.
     *
     * @return array<string, mixed>|null
     */
    public function idiomCensus(string $jobId): ?array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return null;
        }

        $census = $projection['summary']['idiom_census'] ?? null;
        return is_array($census) ? $census : null;
    }

    /**
     * Clusters containing a member covering (or located in) `file`.
     * With `line` given, only clusters with a member whose start..end
     * range spans that line survive.
     *
     * @return list<array<string, mixed>>
     */
    public function findClones(string $jobId, string $file, ?int $line = null): array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return [];
        }

        $needle = self::normalizePath($file);
        $hits = [];
        foreach ($projection['clusters'] as $cluster) {
            if (!is_array($cluster)) {
                continue;
            }

            $matched = false;
            $anchor = null;
            foreach ($cluster['members'] ?? [] as $member) {
                if (!is_array($member) || !self::fileMatches(self::normalizePath((string)($member['file'] ?? '')), $needle)) {
                    continue;
                }

                if ($line === null) {
                    $matched = true;
                    $anchor = $anchor ?? $member;
                    continue;
                }

                $start = (int)($member['start'] ?? 0);
                $end = (int)($member['end'] ?? $start);
                if ($line >= $start && $line <= $end) {
                    $matched = true;
                    $anchor = $anchor ?? $member;
                }
            }

            if ($matched) {
                $hits[] = ['cluster' => $cluster, 'anchor' => $anchor];
            }
        }

        return $hits;
    }

    /**
     * Clusters containing a member whose qualified name matches
     * `name`. Matching is case-insensitive and PRECISE-FIRST: the full
     * qualified name (namespace + class + member name) is tried exactly
     * before anything broadens; only when no member carries the needle
     * verbatim does the search fall back to the trailing member segment
     * (so "getFoo" — or an unknown "App\\Whatever::getFoo" — finds
     * "App\\Bar::getFoo"). An exact-qualified query therefore never
     * over-recalls onto same-named members of other classes (r1 m-1).
     *
     * @return list<array<string, mixed>>
     */
    public function findClonesByName(string $jobId, string $name): array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return [];
        }

        $full = strtolower($name);
        $bare = strtolower((string)preg_replace('/^.*(::|\\\\)/', '', $name));
        if ($bare === '') {
            $bare = $full;
        }

        $passes = $full === $bare
            ? [[$full, false]]                    // bare query: trailing-segment match
            : [[$full, true], [$bare, false]];    // qualified: precise first, disclosed fallback
        foreach ($passes as [$needle, $precise]) {
            $hits = [];
            foreach ($projection['clusters'] as $cluster) {
                if (!is_array($cluster)) {
                    continue;
                }

                $anchor = null;
                foreach ($cluster['members'] ?? [] as $member) {
                    if (!is_array($member)) {
                        continue;
                    }

                    $qualified = strtolower(self::qualifiedName($member));
                    $memberName = strtolower((string)($member['name'] ?? ''));
                    $match = $precise
                        ? $qualified === $needle
                        : $qualified === $needle
                            || str_ends_with($qualified, '::' . $needle)
                            || $memberName === $needle;
                    if ($match) {
                        $anchor = $anchor ?? $member;
                    }
                }

                if ($anchor !== null) {
                    $hits[] = ['cluster' => $cluster, 'anchor' => $anchor];
                }
            }

            if ($hits !== []) {
                return $hits;
            }
        }

        return [];
    }

    /**
     * Fallback directory twins from cluster membership: files under
     * `directory` that share a cluster with a partner file outside it —
     * the "twins of this directory" question is about partners, not
     * intra-directory co-membership. Used only when the run did not arm
     * the rollup producers (their own twin_pairs is the preferred
     * source and this method is never consulted then).
     *
     * @return list<array<string, mixed>>
     */
    public function directoryPairsFromClusters(string $jobId, string $directory): array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return [];
        }

        $dir = rtrim(str_replace('\\', '/', $directory), '/');
        if ($dir === '') {
            return [];
        }

        $pairs = [];
        $seen = [];
        foreach ($projection['clusters'] as $cluster) {
            if (!is_array($cluster)) {
                continue;
            }

            $inside = [];
            $outside = [];
            foreach ($cluster['members'] ?? [] as $member) {
                if (!is_array($member)) {
                    continue;
                }

                $file = self::normalizePath((string)($member['file'] ?? ''));
                if (self::underDirectory($file, $dir)) {
                    $inside[$file] = true;
                } else {
                    $outside[$file] = true;
                }
            }

            foreach (array_keys($inside) as $a) {
                foreach (array_keys($outside) as $b) {
                    $key = $a . '|' . $b;
                    if (isset($seen[$key])) {
                        // r1 n-2: a pair spanning several clusters must
                        // list them all — the first cluster seen was
                        // previously recorded alone, under-reporting
                        // linkage.
                        $pairs[$seen[$key]]['shared_cluster_ids'][] = (string) ($cluster['id'] ?? '');
                        continue;
                    }

                    $seen[$key] = count($pairs);
                    $pairs[] = [
                        'dir_file' => $a,
                        'partner_file' => $b,
                        'shared_cluster_ids' => [(string)($cluster['id'] ?? '')],
                    ];
                }
            }
        }

        return $pairs;
    }

    /**
     * Fallback idiom census from cluster pattern tags: tag -> clusters
     * carrying it, with member-file aggregates. Used only when the run
     * did not arm the census producer.
     *
     * @return list<array<string, mixed>>
     */
    public function tagCensus(string $jobId): array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return [];
        }

        /** @var array<string, array{clusters: list<string>, files: array<string, int>}> $byTag */
        $byTag = [];
        foreach ($projection['clusters'] as $cluster) {
            if (!is_array($cluster)) {
                continue;
            }

            $tags = $cluster['pattern_tags'] ?? [];
            if (!is_array($tags)) {
                continue;
            }

            $id = (string)($cluster['id'] ?? '');
            foreach ($tags as $tag) {
                $tag = (string)$tag;
                if ($tag === '') {
                    continue;
                }

                $byTag[$tag]['clusters'][] = $id;
                foreach ($cluster['members'] ?? [] as $member) {
                    if (is_array($member)) {
                        $file = self::normalizePath((string)($member['file'] ?? ''));
                        $byTag[$tag]['files'][$file] = ($byTag[$tag]['files'][$file] ?? 0) + 1;
                    }
                }
            }
        }

        $rows = [];
        foreach ($byTag as $tag => $data) {
            $rows[] = [
                'tag' => $tag,
                'cluster_count' => count($data['clusters']),
                'cluster_ids' => $data['clusters'],
                'file_count' => count($data['files']),
                'sites' => array_sum($data['files']),
            ];
        }

        usort($rows, static fn(array $a, array $b): int => $b['cluster_count'] <=> $a['cluster_count']);
        return $rows;
    }

    /**
     * Fallback helper re-implementations: clusters where two+ members
     * carry the helper name (exact, case-insensitive member name, or a
     * trailing-segment match against a qualified name) AND those members
     * live in at least two DISTINCT FILES — item 3.2's letter counts an
     * inline copy "outside the helper" as the re-implementation, so two
     * same-file members are one implementation and its twin, not a
     * re-implementation. Used only when the run did not arm the symbol
     * producers.
     *
     * @return list<array<string, mixed>>
     */
    public function helperNameMatches(string $jobId, string $name): array
    {
        $projection = $this->projection($jobId);
        if ($projection === null) {
            return [];
        }

        $bare = strtolower((string)preg_replace('/^.*(::|\\\\)/', '', $name));
        $bare = $bare !== '' ? $bare : strtolower($name);
        if ($bare === '') {
            return [];
        }

        $rows = [];
        foreach ($projection['clusters'] as $cluster) {
            if (!is_array($cluster)) {
                continue;
            }

            $members = [];
            foreach ($cluster['members'] ?? [] as $member) {
                if (!is_array($member)) {
                    continue;
                }

                $memberName = strtolower((string)($member['name'] ?? ''));
                $qualifiedTail = strtolower((string)preg_replace('/^.*(::|\\\\)/', '', self::qualifiedName($member)));
                if ($memberName === $bare || ($qualifiedTail !== '' && $qualifiedTail === $bare)) {
                    $members[] = $member;
                }
            }

            $files = array_unique(array_map(
                static fn(array $m): string => (string)($m['file'] ?? ''),
                $members
            ));
            if (count($files) < 2) {
                continue;
            }

            $rows[] = ['cluster_id' => (string)($cluster['id'] ?? ''), 'members' => $members];
        }

        return $rows;
    }

    /**
     * Reduce a decoded JsonReporter payload to the queryable projection.
     *
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private static function project(array $decoded): array
    {
        $summary = $decoded['summary'] ?? null;
        $summary = is_array($summary) ? $summary : [];

        $clusters = $decoded['clusters'] ?? null;
        $clusters = is_array($clusters) ? $clusters : [];

        $projected = [];
        $total = 0;
        foreach ($clusters as $cluster) {
            if (!is_array($cluster)) {
                continue;
            }

            $total++;
            $row = [];
            foreach (['id', 'kind', 'exact', 'similarity', 'impact', 'signature'] as $key) {
                if (isset($cluster[$key]) && (is_string($cluster[$key]) || is_bool($cluster[$key]) || is_int($cluster[$key]) || is_float($cluster[$key]))) {
                    $row[$key] = is_string($cluster[$key]) || is_bool($cluster[$key])
                        ? $cluster[$key]
                        : (is_float($cluster[$key]) ? (float)$cluster[$key] : (int)$cluster[$key]);
                }
            }

            $tags = $cluster['pattern_tags'] ?? [];
            $row['pattern_tags'] = is_array($tags) ? array_values(array_map('strval', $tags)) : [];

            $memberRows = [];
            $membersRaw = $cluster['members'] ?? [];
            foreach (is_array($membersRaw) ? $membersRaw : [] as $member) {
                if (!is_array($member)) {
                    continue;
                }

                $file = (string)($member['file'] ?? '');
                if ($file === '') {
                    continue;
                }

                $memberRows[] = [
                    'file' => self::normalizePath($file),
                    'start' => (int)($member['start'] ?? 0),
                    'end' => (int)($member['end'] ?? 0),
                    'kind' => (string)($member['kind'] ?? ''),
                    'namespace' => (string)($member['namespace'] ?? ''),
                    'class' => (string)($member['class'] ?? ''),
                    'name' => (string)($member['name'] ?? ''),
                ];
            }

            $row['members'] = $memberRows;

            $findings = [];
            $findingsRaw = $cluster['architectural_findings'] ?? [];
            foreach (is_array($findingsRaw) ? $findingsRaw : [] as $finding) {
                if (!is_array($finding)) {
                    continue;
                }

                $code = (string)($finding['code'] ?? '');
                if ($code === '' || !str_starts_with($code, 'symbol-pair-')) {
                    continue;
                }

                $findings[] = [
                    'code' => $code,
                    'message' => (string)($finding['message'] ?? ''),
                ];
            }

            if ($findings !== []) {
                $row['symbol_findings'] = $findings;
            }

            $projected[] = $row;
        }

        $truncated = false;
        if (count($projected) > self::MAX_CLUSTERS_PER_JOB) {
            usort($projected, static fn(array $a, array $b): int => self::cmpFloat($a['impact'] ?? null, $b['impact'] ?? null));
            $projected = array_slice($projected, 0, self::MAX_CLUSTERS_PER_JOB);
            $truncated = true;
        }

        $kept = [];
        foreach (['rollups', 'idiom_census'] as $blockKey) {
            if (isset($summary[$blockKey]) && is_array($summary[$blockKey])) {
                $kept[$blockKey] = $summary[$blockKey];
            }
        }

        $files = isset($summary['files']) && is_int($summary['files']) ? $summary['files'] : null;
        $blocks = isset($summary['blocks']) && is_int($summary['blocks']) ? $summary['blocks'] : null;

        return [
            'meta' => [
                'clusters_total' => $total,
                'retained' => count($projected),
                'truncated' => $truncated,
                'files' => $files,
                'blocks' => $blocks,
            ],
            'summary' => $kept,
            'clusters' => $projected,
        ];
    }

    /**
     * Impact order for the cap trim (the head survives the slice, the
     * tail is trimmed): numeric impacts sort descending so the smallest
     * numbers sit nearest the cut, and nulls sort last (lowest) — a
     * cluster row missing impact is trimmed before any numeric-impact
     * row. Numbers and numeric strings compare as floats; non-numeric
     * values are equal for this purpose (order among them is stable via
     * usort's stable behaviour in PHP 8).
     */
    private static function cmpFloat(mixed $a, mixed $b): int
    {
        $fa = is_numeric($a) ? (float)$a : null;
        $fb = is_numeric($b) ? (float)$b : null;

        if ($fa === null && $fb === null) {
            return 0;
        }

        if ($fa === null) {
            return 1;
        }

        if ($fb === null) {
            return -1;
        }

        return $fb <=> $fa;
    }

    /**
     * @param array<string, mixed> $member
     */
    private static function qualifiedName(array $member): string
    {
        $namespace = (string)($member['namespace'] ?? '');
        $class = (string)($member['class'] ?? '');
        $name = (string)($member['name'] ?? '');

        $head = $class !== '' ? ($namespace !== '' ? $namespace . '\\' . $class : $class) : $namespace;
        if ($head === '') {
            return $name;
        }

        if ($name === '') {
            return $head;
        }

        return $head . '::' . $name;
    }

    private static function normalizePath(string $file): string
    {
        $path = str_replace('\\', '/', $file);
        if (strlen($path) >= 2 && $path[1] === ':') {
            $path = '/' . $path;
        }

        return preg_replace('#/+#', '/', $path) ?? $path;
    }

    /**
     * Report member files may be stored as absolute paths while agents
     * query them relative (the report is the source of truth either way):
     * an exact match or a whole-path-segment suffix match both hit.
     */
    private static function fileMatches(string $stored, string $query): bool
    {
        if ($stored === $query) {
            return true;
        }

        return $query !== '' && str_ends_with($stored, '/' . ltrim($query, '/'));
    }

    /**
     * Directory membership with the same suffix tolerance as
     * {@see self::fileMatches()}: a relative `dir` query finds files
     * stored under the absolute form of the same path tail.
     */
    private static function underDirectory(string $file, string $dir): bool
    {
        if ($dir === '') {
            return false;
        }

        if ($file === $dir || str_starts_with($file, $dir . '/')) {
            return true;
        }

        return str_contains($file, '/' . $dir . '/');
    }

    /**
     * Current epoch seconds from the injected clock (or `time()`).
     */
    private function now(): int
    {
        $clock = $this->clock;
        return $clock === null ? time() : $clock();
    }

    /**
     * Drop the oldest retained entry (insertion order).
     */
    private function evictOldest(): void
    {
        if ($this->entries === []) {
            return;
        }

        $first = array_key_first($this->entries);
        if ($first !== null) {
            unset($this->entries[$first]);
            $this->evictions++;
        }
    }
}
