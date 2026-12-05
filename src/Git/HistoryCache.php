<?php
declare(strict_types=1);

namespace Phpdup\Git;

use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\Json;

/**
 * Item 4.2 — on-disk sidecar cache for blame/log answers.
 *
 * The doc prescribes a cache keyed by repo@sha + file under cache_dir.
 * The original reading — "a blame answer for (HEAD sha, path) is
 * immutable history" — was FALSE (roster-005): a `git blame` with no rev
 * reads the WORKING TREE, so an edited-but-uncommitted file changes its
 * blame answer under a stable HEAD. roster-S35 keeps the (HEAD, path)
 * key as the bucket and binds each entry to the bytes that produced it:
 * the payload carries the sha1 of the file content at capture, and
 * {@see loadBlame()} verifies it against the caller's live hash the same
 * way it already verifies `head` and `rel` — a stale, legacy (no
 * `content` field) or content-drifted entry is an ordinary miss, never a
 * wrong answer. Entries still never expire on HEAD moves; they simply
 * stop verifying. Layout:
 *
 *   <cache_dir>/history/blame/<head8>-<sha256(abs path)>.json
 *   <cache_dir>/history/log/<head8>-<since day>.json
 *
 * Every failure mode (missing dir, unwritable tmp, truncated JSON, shape
 * drift) degrades to a cache miss: git re-answers in-process. The cache
 * is an optimisation, never a source of truth, and never an error.
 *
 * Mode posture (once-S35, php-dup-finder-once-059): the history tree is
 * minted 0700 (the cache-family private-dir posture — blame bytes name
 * files, authors and commit metadata), every entry is published at an
 * explicit 0600 via a pre-rename chmod (LlmPackCache::put()'s
 * discipline — a tmp left on the umask would land group-readable), and
 * the tmp is unlinked in a finally so a throw between write and rename
 * leaves no litter. The lockdown rides the family's shared venue
 * ({@see CacheBlob::lockMode()}, once-S89): a refused chmod cannot
 * silently leave a blame blob at 0644 — it joins the cache family's one
 * aggregate failure note. A killed run's residue (the death no finally
 * reaches) is cleared by the next publish of its key, and the load path
 * never opens a *.tmp name at all.
 */
final class HistoryCache
{
    private const VERSION = 1;

    private readonly string $dir;

    /**
     * Test seam for the write→rename window (once-S35): a
     * `callable(string $tmpPath): void` run after the tmp is published
     * and chmod'd but before the rename, so the throw-residue arm of
     * the finally is drivable hermetically. Mirrors the
     * AnalysisWorker::$parentPidProbe pattern: production never
     * installs it (null = the leg is a no-op).
     *
     * @var (callable(string): void)|null
     */
    public $postWriteProbe = null;

    /** An empty cache dir means the run is cacheless; disabled() says so. */
    public function __construct(string $cacheDir)
    {
        $this->dir = $cacheDir === '' ? '' : rtrim($cacheDir, '/\\') . '/history';
    }

    public function disabled(): bool
    {
        return $this->dir === '';
    }

    public function blameKey(string $headSha, string $absPath): string
    {
        return substr($headSha, 0, 8) . '-' . hash('sha256', $absPath);
    }

    public function logKey(string $headSha, int $sinceDay): string
    {
        return substr($headSha, 0, 8) . '-' . $sinceDay;
    }

    /**
     * @param string $contentSha1 sha1 of the file's CURRENT working-tree
     *                            bytes — the roster-S35 verification leg:
     *                            blame reads the tree, so an entry only
     *                            answers for the content that was blamed.
     *                            Legacy pre-S35 entries carry no
     *                            `content` field and fail closed here:
     *                            a clean recompute, never a stale hit.
     *
     * @return BlameIndex|null a hit, or null on miss/corruption/content drift
     */
    public function loadBlame(string $key, string $headSha, string $relPath, string $contentSha1): ?BlameIndex
    {
        $decoded = $this->readJson($this->dir . '/blame/' . $key . '.json');
        if ($decoded === null) {
            return null;
        }
        if (
            ($decoded['v'] ?? null) !== self::VERSION
            || ($decoded['head'] ?? null) !== $headSha
            || ($decoded['rel'] ?? null) !== $relPath
            || ($decoded['content'] ?? null) !== $contentSha1
            || !isset($decoded['lines']) || !is_array($decoded['lines'])
            || !isset($decoded['commits']) || !is_array($decoded['commits'])
            || !isset($decoded['previous']) || !is_array($decoded['previous'])
        ) {
            return null;
        }
        /** @var array<int, string|null> $lineSha */
        $lineSha = [];
        foreach ($decoded['lines'] as $line => $sha) {
            if ($sha !== null && !is_string($sha)) {
                return null;
            }
            $lineSha[(int)$line] = $sha;
        }
        /** @var array<string, array{author: string, time: int, msg: string}> $commits */
        $commits = [];
        foreach ($decoded['commits'] as $sha => $meta) {
            if (
                !is_string($sha) || !is_array($meta)
                || !isset($meta['author'], $meta['time'], $meta['msg'])
                || !is_string($meta['author']) || !is_int($meta['time']) || !is_string($meta['msg'])
            ) {
                return null;
            }
            $commits[$sha] = ['author' => $meta['author'], 'time' => $meta['time'], 'msg' => $meta['msg']];
        }
        /** @var list<string> $previous */
        $previous = [];
        foreach ($decoded['previous'] as $path) {
            if (!is_string($path)) {
                return null;
            }
            $previous[] = $path;
        }
        return BlameIndex::fromParts($lineSha, $commits, $previous);
    }

    /**
     * @param string $contentSha1 sha1 of the file's working-tree bytes at
     *                            capture (roster-S35) — the answer is only
     *                            ever valid for exactly those bytes.
     * @param array<int, string|null> $lineSha
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @param list<string> $previous
     */
    public function storeBlame(string $key, string $headSha, string $relPath, string $contentSha1, array $lineSha, array $commits, array $previous): void
    {
        $this->writeJson($this->dir . '/blame/' . $key . '.json', [
            'v'        => self::VERSION,
            'head'     => $headSha,
            'rel'      => $relPath,
            'content'  => $contentSha1,
            'lines'    => $lineSha,
            'commits'  => $commits,
            'previous' => $previous,
        ]);
    }

    /**
     * @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null
     */
    public function loadLog(string $key, string $headSha, int $sinceDay): ?array
    {
        $decoded = $this->readJson($this->dir . '/log/' . $key . '.json');
        if ($decoded === null) {
            return null;
        }
        if (
            ($decoded['v'] ?? null) !== self::VERSION
            || ($decoded['head'] ?? null) !== $headSha
            || ($decoded['since'] ?? null) !== $sinceDay
            || !isset($decoded['records']) || !is_array($decoded['records'])
        ) {
            return null;
        }
        $records = [];
        foreach ($decoded['records'] as $record) {
            if (
                !is_array($record) || count($record) !== 4
                || !isset($record[0], $record[1], $record[2], $record[3])
                || !is_string($record[0]) || !is_int($record[1]) || !is_string($record[2]) || !is_array($record[3])
            ) {
                return null;
            }
            $files = [];
            foreach ($record[3] as $file) {
                if (!is_string($file)) {
                    return null;
                }
                $files[] = $file;
            }
            $records[] = ['sha' => $record[0], 'time' => $record[1], 'subject' => $record[2], 'files' => $files];
        }
        return $records;
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $records
     */
    public function storeLog(string $key, string $headSha, int $sinceDay, array $records): void
    {
        $serialised = [];
        foreach ($records as $record) {
            $serialised[] = [$record['sha'], $record['time'], $record['subject'], $record['files']];
        }
        $this->writeJson($this->dir . '/log/' . $key . '.json', [
            'v'       => self::VERSION,
            'head'    => $headSha,
            'since'   => $sinceDay,
            'records' => $serialised,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        if ($this->disabled() || !is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $payload */
    private function writeJson(string $path, array $payload): void
    {
        if ($this->disabled()) {
            return;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            return;
        }
        // shell-S50 (json-venue consolidation): cache records ride the
        // venue's record voice. Git subjects and file names are raw repo
        // bytes (core.quotePath=false keeps them literal), and a latin-1
        // byte in one commit subject used to throw out of the encode and
        // lose the whole cache entry mid-analysis. Through the venue the
        // hostile byte lands as a substituted U+FFFD in its subject line
        // and the record survives — the BaselineStore posture (output-S19),
        // with the cache's clean payloads byte-identical to the old write.
        $json = Json::encode($payload, JSON_UNESCAPED_SLASHES);
        $tmp  = $path . '.' . getmypid() . '.tmp';
        $this->clearTempLitter($path);
        try {
            if (@file_put_contents($tmp, $json) === false) {
                return;
            }
            // Publish at the deliberate mode BEFORE the rename, so the
            // entry never appears at its final name on the umask mode
            // (LlmPackCache::put()'s discipline; once-059). once-S89:
            // the leg rides the shared venue — a refused chmod is
            // counted into the family's aggregate warning.
            CacheBlob::lockMode($tmp);
            $probe = $this->postWriteProbe;
            if ($probe !== null) {
                $probe($tmp);
            }
            if (!@rename($tmp, $path)) {
                return; // the finally unlinks the tmp (pin: once-S35)
            }
        } finally {
            // The throw-between-write-and-rename residue window and the
            // refused rename share one cleanup home: if the tmp still
            // exists on any exit path the rename did not consume it, so
            // it is litter — unlink it. After a successful rename the
            // name is gone and this is a no-op.
            if (@is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Clear stale *.tmp litter for one target path (once-S35): the
     * residue a run leaves when it dies between write and rename —
     * the death no finally can reach. Temp names embed the owning pid
     * under the same '<target>.<pid>.tmp' shape this writer mints, so
     * the sweep is bounded to this key's directory entry and never
     * browses the cache tree. A concurrent run whose in-flight tmp is
     * swept loses only its rename (a cache miss — the designed
     * degradation), never its data: the real answer is git, not here.
     * The load path is the belt: {@see self::readJson()} opens exact
     * '<key>.json' names and a *.tmp can never be replayed as an entry.
     *
     * @param string $path the final cache file the litter shadows
     */
    private function clearTempLitter(string $path): void
    {
        $pattern = dirname($path) . '/' . basename($path) . '.*.tmp';
        $stale   = glob($pattern);
        if ($stale === false) {
            return;
        }
        foreach ($stale as $litter) {
            if (@is_file($litter)) {
                @unlink($litter);
            }
        }
    }
}
