<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Util\Json;
use Phpdup\Util\Version;

/**
 * Append-only JSONL: one summary row per analysis run.
 *
 * Designed to be fed into a time-series store (Elasticsearch, ClickHouse,
 * BigQuery, …) so a project can track its duplicate-debt curve over
 * commits / time. The file is append-only, so multiple CI runs can
 * write to the same path without trampling each other.
 *
 * Each row carries the run's identity (UTC ISO-8601 timestamp — never
 * the host's local offset, so rows join across machines — and the commit
 * sha from an explicit value, a CI env override, or HEAD resolution in
 * the *scanned* repository, packed refs included — the scanned-repo legs
 * shape-gated to git's hex grammar, output-019), the corpus shape
 * (files / blocks / parse errors), and the top-line cluster aggregates
 * (count, duplicated lines, total impact, per-tag counters).
 *
 * once-S101 (php-dup-finder-once-126): every row now LEADS with a
 * `schema_version` marker declaring this row contract ('2'; the v1 rows
 * are the identical key set without the marker). The version is spelled
 * by this class alone, never borrowed from JsonSchemaSpec: a JSONL row is
 * not the JSON report payload that class pins, and coupling them would
 * make a future report-schema bump silently mislabel the row contract.
 * A consumer that reads `schema_version` gets the guarantee; a pre-marker
 * reader is unaffected — the marker is additive on every key it knew.
 *
 * output-S54 (once-040/output-024): append stays append — FILE_APPEND |
 * LOCK_EX is the documented venue exception — but it is now a CHECKED
 * append: a row that does not land throws ReportWriteException naming the
 * file and the byte delta, instead of a missing ledger row under a green
 * exit.
 */
final class TimeseriesReporter
{
    use WritesReportFile;

    /**
     * CI environment keys whose value, when non-empty, stands in for the
     * commit sha. First hit wins, in this order.
     */
    private const ENV_SHA_KEYS = ['GIT_COMMIT', 'GITHUB_SHA', 'CI_COMMIT_SHA', 'BUILD_VCS_NUMBER'];

    /**
     * Row-shape marker (once-S101): '1' was the implicit pre-marker key
     * set (timestamp → pattern_tags); '2' adds this marker as every row's
     * first key and changes no other spelling. Deliberately NOT
     * JsonSchemaSpec::SCHEMA_VERSION — that pins the JSON report payload,
     * not this JSONL row contract (see class docblock).
     */
    public const ROW_SCHEMA_VERSION = '2';

    public function __construct(
        private readonly ?string $commitSha = null,
        private readonly ?int $timestamp = null,
        // output-S05: repository root for sha detection. When null the root is
        // derived from the report's first scan path — never from the process
        // cwd, which mislabeled rows when analyzing a repo elsewhere ("../other").
        private readonly ?string $repoRoot = null,
    ) {
    }

    public function writeTo(Report $report, string $file): void
    {
        // output-S54: the append venue — FILE_APPEND | LOCK_EX kept for the
        // growing ledger, but the line must land or the call throws.
        $this->appendFile($file, $this->buildLine($report) . "\n");
    }

    public function buildLine(Report $report): string
    {
        return Json::encode($this->buildRecord($report), JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> */
    public function buildRecord(Report $report): array
    {
        $totalImpact = 0;
        $tagCounts   = [];
        foreach ($report->clusters as $c) {
            $totalImpact += $c->impact;
            foreach ($c->patternTags as $tag) {
                $tagCounts[$tag] = ($tagCounts[$tag] ?? 0) + 1;
            }
        }
        ksort($tagCounts);

        return [
            'schema_version'   => self::ROW_SCHEMA_VERSION,
            'timestamp'        => self::formatUtc($this->timestamp ?? time()),
            'commit_sha'       => $this->commitSha ?? $this->detectCommitSha($report),
            'phpdup_version'   => Version::STRING,
            'files'            => $report->files,
            'blocks'           => $report->blocks,
            'parse_errors'     => $report->parseErrors,
            'clusters'         => count($report->clusters),
            'duplicated_lines' => $report->totalDuplicatedLines(),
            'total_impact'     => $totalImpact,
            'pattern_tags'     => $tagCounts,
        ];
    }

    /**
     * ISO-8601 UTC with the explicit 'Z' designator (output-S05). The old
     * date('c', …) emitted the HOST's timezone offset, so the same run
     * stamped different instants on different CI machines and series joins
     * lost cross-machine determinism.
     */
    private static function formatUtc(int $epoch): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $epoch);
    }

    /**
     * Resolve the run's commit sha without shelling out to git, so the
     * reporter stays usable inside sandboxed CI runners. Precedence:
     * CI env override → HEAD of the repository containing the scan root
     * (a detached HEAD carries the sha itself; a symbolic HEAD resolves
     * through the loose ref file, then packed-refs — the post-`git
     * pack-refs`/auto-GC case the pre-S05 reader answered with null).
     *
     * output-019 (O-17): every value taken from the SCANNED repository's
     * git files passes {@see parseSha()} before it can stamp a row —
     * HEAD/loose-ref/packed-ref text is attacker-owned, and the CI JSONL
     * `commit_sha` is a key consumers join on. The explicit constructor
     * value and the CI env overrides stay ungated: those are operator
     * truth, not scanned-repo bytes.
     */
    private function detectCommitSha(Report $report): ?string
    {
        foreach (self::ENV_SHA_KEYS as $key) {
            $env = getenv($key);
            if (is_string($env) && $env !== '') {
                return $env;
            }
        }

        $gitDir = $this->resolveGitDir($report);
        if ($gitDir === null) {
            return null;
        }

        $head = @file_get_contents($gitDir . '/HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        if ($head === '') {
            return null;
        }
        if (str_starts_with($head, 'ref: ')) {
            return $this->resolveRef($gitDir, trim(substr($head, 5)));
        }
        return self::parseSha($head);
    }

    /**
     * Locate the git dir of the repository being analyzed: explicit
     * repoRoot → first scan path (a single-file root resolves through its
     * containing directory — file roots are legal scan inputs) → process
     * cwd as the last resort, then walk up to the filesystem root. A
     * `.git` FILE is a gitdir pointer (worktree/submodule layout) and is
     * followed to the directory it names.
     */
    private function resolveGitDir(Report $report): ?string
    {
        $base = $this->repoRoot ?? self::firstScanPath($report) ?? getcwd();
        if (!is_string($base) || $base === '') {
            return null;
        }
        $dir = realpath($base);
        if ($dir === false) {
            return null;
        }

        for (;;) {
            $git = $dir . '/.git';
            if (is_dir($git)) {
                return $git;
            }
            if (is_file($git)) {
                return self::readGitDirPointer($git, $dir);
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
    }

    /** First non-empty scan path, as a directory to start the repo walk from. */
    private static function firstScanPath(Report $report): ?string
    {
        foreach ($report->config->paths as $path) {
            if ($path === '') {
                continue;
            }
            return is_dir($path) ? $path : dirname($path);
        }
        return null;
    }

    /**
     * Follow a `.git` pointer file: `gitdir: <path>`, absolute or relative
     * to the directory that holds the pointer.
     */
    private static function readGitDirPointer(string $pointerFile, string $container): ?string
    {
        $contents = @file_get_contents($pointerFile);
        if ($contents === false) {
            return null;
        }
        $line = trim(strtok($contents, "\n") ?: '');
        if (!str_starts_with($line, 'gitdir: ')) {
            return null;
        }
        $target = trim(substr($line, strlen('gitdir: ')));
        if ($target === '') {
            return null;
        }
        // A crafted pointer may name a NUL-byte path: realpath() throws there
        // on PHP 8 where older PHP only returned false. Spaces stay legal —
        // gitdir targets are filesystem paths, not refs.
        $path = $target[0] === '/' ? $target : $container . '/' . $target;
        try {
            $resolved = realpath($path);
        } catch (\ValueError) {
            return null;
        }

        return $resolved !== false && is_dir($resolved) ? $resolved : null;
    }

    /**
     * Resolve a ref name to its sha: loose ref file first, then packed-refs.
     * Both the git dir and its `commondir` (worktree admin dirs keep HEAD
     * locally but share refs with the main repository) are consulted.
     * Ref contents are scanned-repo text, so both legs answer only through
     * {@see parseSha()} (output-019): a forged loose-ref stamp falls through
     * to the packed entry instead of riding into the row.
     */
    private function resolveRef(string $gitDir, string $ref): ?string
    {
        // A crafted HEAD file must not steer reads outside the git dir.
        // Control bytes and spaces are rejected wholesale: git's own
        // check-ref-format forbids them in ref names, and an embedded NUL
        // would make file_get_contents() throw an uncaught ValueError.
        if ($ref === '' || $ref[0] === '/' || str_contains($ref, '..')
            || preg_match('/[\x00-\x1f\x7f ]/', $ref) === 1) {
            return null;
        }

        foreach (self::refSearchDirs($gitDir) as $dir) {
            $loose = @file_get_contents($dir . '/' . $ref);
            if (is_string($loose)) {
                $sha = self::parseSha($loose);
                if ($sha !== null) {
                    return $sha;
                }
            }

            $packed = @file_get_contents($dir . '/packed-refs');
            if (!is_string($packed)) {
                continue;
            }
            foreach (explode("\n", $packed) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || $line[0] === '^') {
                    continue; // blank, header comment, or peeled-tag suffix
                }
                [$sha, $name] = array_pad(explode(' ', $line, 2), 2, '');
                if ($name === $ref) {
                    $candidate = self::parseSha($sha);
                    if ($candidate !== null) {
                        return $candidate;
                    }
                }
            }
        }
        return null;
    }

    /**
     * The one sha grammar (output-019): git object ids are 7-64 lowercase
     * hex — 40 for sha1, 64 for sha256, and as short as 7 for a legal
     * abbreviation — after trimming. Anything a crafted scanned repo stamps
     * into HEAD, a loose ref, or a packed-refs line is null, never a
     * free-form string in the join key of a CI row.
     */
    private static function parseSha(string $raw): ?string
    {
        $sha = trim($raw);
        return preg_match('/^[0-9a-f]{7,64}$/', $sha) === 1 ? $sha : null;
    }

    /** @return list<string> the git dir, plus its shared commondir when this is a worktree admin dir */
    private static function refSearchDirs(string $gitDir): array
    {
        $dirs   = [$gitDir];
        $common = @file_get_contents($gitDir . '/commondir');
        if (is_string($common)) {
            $target = trim($common);
            if ($target !== '') {
                try {
                    $resolved = realpath($gitDir . '/' . $target);
                } catch (\ValueError) {
                    $resolved = false; // crafted commondir: NUL byte in the path
                }
                if ($resolved !== false && is_dir($resolved)) {
                    $dirs[] = $resolved;
                }
            }
        }
        return $dirs;
    }
}
