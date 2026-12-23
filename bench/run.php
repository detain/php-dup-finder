<?php
/**
 * Benchmark runner — runs every available duplicate-detection tool
 * against every corpus under `bench/corpora/` and writes a single
 * results JSON plus a markdown summary at `bench/results/latest.md`.
 *
 * Tools (auto-skipped when missing):
 *   - phpdup       — this repo's bin/phpdup (PHP structural tier)
 *   - phpdup-text  — bin/phpdup --kinds text; runs only on PHP-free text
 *                    corpora (bench/corpora/text-twins) where the token
 *                    tier is the native detector. Keyed-vs-jscpd
 *                    acceptance for that tier lives in
 *                    bench/text-tier-acceptance.php, not in this matrix.
 *   - phpcpd       — bench/tools/phpcpd.phar (auto-downloaded by run-all.sh)
 *                    or the system `phpcpd` binary
 *   - pmd-cpd      — system `pmd cpd` (rare on dev hosts)
 *   - jscpd        — bench/tools/node_modules/.bin/jscpd or system `jscpd`
 *   - simian       — system `simian` (commercial, almost never present)
 *
 * PHP-only detectors (phpdup's structural tier, phpcpd/pmd-cpd/jscpd/
 * simian) are skipped on corpora with zero .php files; phpdup-text is
 * skipped on every corpus that contains .php files — so existing
 * PHP-corpus rows are unchanged.
 *
 * Pair-grained competitors (phpcpd/pmd-cpd/jscpd emit one record per
 * clone PAIR) are normalized with
 * `BenchmarkScoreCalculator::closureFromPairs()` — the transitive
 * closure over shared members — so family-level scoring compares
 * like with like; the raw pair count is preserved as `extra.pairs`.
 * simian follows the same law from its `-formatter=xml` output
 * (once-S94 / PD-BENCH-11): each `<set>` is one duplicate record
 * (its raw count is preserved as `extra.sets`), sets are closed into
 * families for the Clusters column, and the parsed block geometry
 * carries a per-cluster impact total in duplicate LINES — the same
 * unit as phpdup's `summary.total_impact` (`extra.impact`). The old
 * count of "Found N duplicate lines" hits in the plain formatter's
 * stdout is gone: a regex over output text in a family-count column
 * was unit drift, and it paired with no members at all.
 *
 * A run is POISONED — recorded as an error row, never an OK row with
 * metrics — when the tool exits outside its per-tool ok set (once-S11,
 * mirroring comparative.php's M-1 table):
 *   - phpdup / phpdup-text accept ONLY rc 0. The CLI exits 0 even when
 *     it reports findings and 1 only on a runtime error (docs/CLI.md
 *     "Exit codes"), so rc 1 is a crash, not "duplicates found".
 *   - phpcpd / pmd-cpd / jscpd / simian also accept rc 1 — that is
 *     their "duplicates found" convention.
 *   - timeout(1)'s 124 (TERM) and 137 (KILL) are always poisoned.
 * Poisoned rows carry the error and NOTHING measurable: wall, peak and
 * clusters are nulled, the output parse is skipped, and bench/score.php
 * excludes them from detection scoring.
 *
 * VACUOUS-RUN REFUSAL (once-S110 / PD-BENCH-05): a sweep that silently
 * measures nothing is a false green, never a pass. run.php exits 2 with a
 * named [refuse] line when
 *   - --corpus=NAME matches no directory under bench/corpora (the old
 *     behavior fell back to tests/Fixtures and still exited 0 — a typo'd
 *     name never ran what you asked for);
 *   - a corpus holds zero analyzable files (0 PHP, 0 text — e.g. an
 *     empty or half-materialized directory): every skip_for would fire,
 *     no row would exist, and exit 0 would certify an unmeasured sweep;
 *   - an adapter would score zero input files (per-adapter files_for > 0
 *     belt before the row runs, guarding against skip_for/files_for drift).
 * Exit codes: 0 = run completed (rows may still carry per-tool error
 * cells); 2 = vacuous-run refusal (nothing was run, nothing was written).
 *
 * Usage:
 *   php bench/run.php                    # all corpora, all tools
 *   php bench/run.php --corpus=NAME      # single corpus
 *   php bench/run.php --label=initial    # tag the run filename
 *
 * Each tool gets a per-run wall-time cap so the harness can't be
 * deadlocked by a runaway invocation.
 *
 * Generation provenance (once-S93 / PD-BENCH-07): every run JSON
 * records the (phpdup_sha, generated_at) pair — the git sha of the
 * tree that produced the rows and the UTC mint time — so
 * bench/score.php ranks generations from metadata and never needs
 * file mtime (which lies after copies, restores and checkouts).
 * Every row additionally records its EFFECTIVE argv (once-069 /
 * E-98): the knobs a measurement was taken under are part of the
 * measurement's meaning, not a reproducible detail — the phpdup row
 * runs --min-impact 0 --max-df 0.5 rather than the shipping defaults,
 * and poisoned rows still carry the argv that was attempted (it is
 * provenance, not a measurement; the wall/peak/clusters nulling law
 * is untouched).
 *
 * Importing this file with `PHPDUP_BENCH_RUN_LIB` defined exposes the
 * helpers WITHOUT running the sweep — the seam equivalent of
 * bench/corpora.php's `PHPDUP_CORPORA_LIB`, used by
 * tests/Integration/BenchVacuousRefusalTest.php.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Phpdup\Testing\BenchmarkResultsRenderer;
use Phpdup\Testing\BenchmarkScoreCalculator;

// Library seam (see header): defined constant => driver below is skipped,
// helpers still bind, so tests can exercise discoverTools()/predicates.
if (defined('PHPDUP_BENCH_RUN_LIB')) {
    return;
}

$root        = dirname(__DIR__);
$corporaDir  = $root . '/bench/corpora';
$resultsDir  = $root . '/bench/results';
$toolsDir    = $root . '/bench/tools';
$nodeBin     = $toolsDir . '/node_modules/.bin';
@mkdir($resultsDir, 0o775, true);

$args  = parseArgs($argv);
$only  = $args['corpus'] ?? null;
$label = $args['label']  ?? 'run-' . date('Ymd-His');
$cap   = (int)($args['timeout'] ?? 180);

$corpora = listCorpora($corporaDir, $only);
if ($only !== null && $corpora === []) {
    refuse("--corpus={$only} matches no directory under {$corporaDir} — refusing to fall through to the default corpus (typo'd path, once-S110)");
}
if ($corpora === []) {
    if (!is_dir($corporaDir) || $corpora === []) {
        echo "[fallback] no bench/corpora/ entries — using tests/Fixtures as the sole corpus\n";
        $corpora = [['name' => 'tests-fixtures', 'path' => $root . '/tests/Fixtures']];
    }
}

$tools = discoverTools($root, $toolsDir, $nodeBin);
echo "[info] tools available: " . implode(', ', array_map(fn(array $t): string => $t['name'], $tools)) . "\n";
echo "[info] corpora: " . implode(', ', array_column($corpora, 'name')) . "\n";

$rows = [];
foreach ($corpora as $corpus) {
    $files     = countCorpusPhpFiles($corpus['path']);
    $textFiles = countTextFiles($corpus['path']);
    if (corpusIsVacuous($files, $textFiles)) {
        refuse(sprintf(
            "corpus '%s' (%s) has zero analyzable files (0 PHP, 0 text) — refusing a vacuous-green benchmark run (once-S110)",
            $corpus['name'],
            $corpus['path'],
        ));
    }
    foreach ($tools as $tool) {
        $skipFor = $tool['skip_for'] ?? null;
        if ($skipFor !== null && $skipFor($files, $textFiles)) {
            echo "[skip] {$tool['name']} on {$corpus['name']} (corpus shape: {$files} PHP, {$textFiles} text files)\n";
            continue;
        }
        if (adapterIsVacuous($tool, $files, $textFiles)) {
            refuse(sprintf(
                "adapter '%s' is starved on corpus '%s': files_for(%d PHP, %d text) <= 0 but skip_for passed — skip_for/files_for drift (once-S110)",
                $tool['name'],
                $corpus['name'],
                $files,
                $textFiles,
            ));
        }
        $shape = $textFiles > 0 ? "{$files} PHP + {$textFiles} text files" : "{$files} PHP files";
        echo "[run] {$tool['name']} on {$corpus['name']} ({$shape})\n";
        $row = runTool($tool, $corpus, $cap);
        $row['corpus'] = $corpus['name'];
        $row['files']  = $files;
        if ($textFiles > 0) {
            $row['text_files'] = $textFiles;
        }
        $rows[] = $row;
        echo sprintf(
            "      wall=%s  rss=%s  clusters=%s%s\n",
            $row['wall_s'] === null ? '—' : sprintf('%.2fs', $row['wall_s']),
            $row['peak_mb'] === null ? '—' : sprintf('%.1fMB', $row['peak_mb']),
            $row['clusters'] === null ? '—' : (string)$row['clusters'],
            $row['error'] === null ? '' : "  [{$row['error']}]",
        );
    }
}

$jsonOut = $resultsDir . '/' . $label . '.json';
// once-S93: mint the provenance pair score.php selects on. Fail-soft on
// a non-git tree (a tarball checkout still records WHAT it does not
// know), never silently omit the key.
$phpdupSha = trim((string) @shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null'));
file_put_contents($jsonOut, json_encode([
    'generated_at' => gmdate('c'),
    'phpdup_sha'   => $phpdupSha !== '' ? $phpdupSha : 'unknown (non-git runner tree)',
    // once-168: the host is recorded as a sha256[:8] token, never the raw
    // machine name — committed artifacts must not fingerprint their box.
    'host'         => substr(hash('sha256', php_uname('n')), 0, 8),
    'php_version'  => PHP_VERSION,
    'rows'         => $rows,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "[ok] wrote {$jsonOut}\n";

$renderer = new BenchmarkResultsRenderer();
$md = $renderer->renderRunMarkdown(array_map(static function (array $r): array {
    return [
        'corpus'   => $r['corpus'],
        'files'    => $r['files'] ?? null,
        'tool'     => $r['tool'],
        'wall_s'   => $r['wall_s'],
        'peak_mb'  => $r['peak_mb'],
        'clusters' => $r['clusters'],
        'extra'    => $r['extra'] ?? [],
        'error'    => $r['error'] ?? null,
    ];
}, $rows));
file_put_contents($resultsDir . '/latest.md', $md);
echo "[ok] wrote {$resultsDir}/latest.md\n";

// ---------- helpers ----------

/**
 * @param list<string> $argv
 * @return array<string, string>
 */
function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $a) {
        if (str_starts_with($a, '--') && str_contains($a, '=')) {
            [$k, $v] = explode('=', substr($a, 2), 2);
            $out[$k] = $v;
        }
    }
    return $out;
}

/** @return list<array{name:string,path:string}> */
function listCorpora(string $dir, ?string $only): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (!is_dir($path)) {
            continue;
        }
        if ($only !== null && $entry !== $only) {
            continue;
        }
        $out[] = ['name' => $entry, 'path' => $path];
    }
    return $out;
}

function countCorpusPhpFiles(string $dir): int
{
    $rc = 0;
    $out = [];
    @exec('find ' . escapeshellarg($dir) . ' -type f -name "*.php" 2>/dev/null | wc -l', $out, $rc);
    return (int)trim($out[0] ?? '0');
}

/**
 * Files the 7.1 text tier could read (LangProfiles extensions),
 * excluding the .ground-truth.json manifest itself.
 */
function countTextFiles(string $dir): int
{
    $exts = ['js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'json', 'tpl', 'twig',
             'yaml', 'yml', 'sh', 'bash', 'zsh', 'css', 'scss', 'html', 'htm'];
    $nameOr = "\\( " . implode(' -o ', array_map(
        static fn(string $e): string => "-name '*.{$e}'",
        $exts,
    )) . " \\)";
    $rc = 0;
    $out = [];
    @exec('find ' . escapeshellarg($dir) . " -type f -not -name '.ground-truth.json' {$nameOr} 2>/dev/null | wc -l", $out, $rc);
    return (int)trim($out[0] ?? '0');
}

/**
 * Refuse-and-exit (once-233 / PD-BENCH-05): a benchmark run that would score
 * nothing must exit 2 with a named cause on STDERR, never a vacuous-green 0.
 */
function refuse(string $msg): never
{
    fwrite(STDERR, "[refuse] {$msg}\n");
    exit(2);
}

function corpusIsVacuous(int $phpFiles, int $textFiles): bool
{
    return $phpFiles + $textFiles === 0;
}

/**
 * Adapter-level assertion (once-233): once skip_for has passed, the tool must
 * still have >0 files it can actually read. A missing/non-callable files_for,
 * or one that resolves to <=0, is skip_for/files_for drift — refuse (fail closed).
 *
 * @param array<string, mixed> $tool
 */
function adapterIsVacuous(array $tool, int $phpFiles, int $textFiles): bool
{
    $filesFor = $tool['files_for'] ?? null;
    if (!is_callable($filesFor)) {
        return true;
    }
    return $filesFor($phpFiles, $textFiles) <= 0;
}

/** @return list<array{name:string, present:bool, ok_rc:list<int>, skip_for:callable, files_for:callable, cmd_for:callable, parse:callable}> */
function discoverTools(string $root, string $toolsDir, string $nodeBin): array
{
    $tools = [];
    // phpdup — this repo's reference detector (PHP structural tier).
    $tools[] = [
        'name'     => 'phpdup',
        'present'  => true,
        'ok_rc'    => [0], // 0 = ok (findings included); 1 = runtime error, NOT "duplicates found" (docs/CLI.md Exit codes)
        'skip_for'  => static fn(int $phpFiles, int $textFiles): bool => $phpFiles === 0,
        'files_for' => static fn(int $phpFiles, int $textFiles): int => $phpFiles,
        'cmd_for'  => static function (string $corpus, string $tmp) use ($root): array {
            $jsonOut = $tmp . '/phpdup.json';
            return [
                'argv'     => ['php', $root . '/bin/phpdup', 'analyze', $corpus,
                               '--json', $jsonOut, '--plain', '--min-impact', '0',
                               '--max-df', '0.5', '--no-cache', '--no-incremental'],
                'json_out' => $jsonOut,
            ];
        },
        'parse'   => static function (string $stdout, ?string $jsonOut, array $extra): array {
            if ($jsonOut === null || !is_file($jsonOut)) {
                return ['clusters' => null, 'extra' => $extra];
            }
            $data = json_decode((string)file_get_contents($jsonOut), true);
            $clusters = is_array($data) ? ($data['summary']['clusters'] ?? null) : null;
            $impact   = is_array($data) ? ($data['summary']['total_impact'] ?? null) : null;
            $tags = [];
            if (is_array($data) && isset($data['clusters']) && is_array($data['clusters'])) {
                foreach ($data['clusters'] as $c) {
                    foreach ((array)($c['pattern_tags'] ?? []) as $t) {
                        $tags[$t] = ($tags[$t] ?? 0) + 1;
                    }
                }
            }
            arsort($tags);
            $extra['impact'] = $impact;
            if ($tags !== []) {
                $top = array_slice(array_keys($tags), 0, 3);
                $extra['top_tags'] = implode('/', $top);
            }
            $extra['members'] = is_array($data) ? extractPhpdupMembers($data) : null;
            return ['clusters' => is_int($clusters) ? $clusters : null, 'extra' => $extra];
        },
    ];

    // phpdup --kinds text: the 7.1 native token tier, as the reference
    // detector on PHP-free text corpora (bench/corpora/text-twins).
    $tools[] = [
        'name'     => 'phpdup-text',
        'present'  => true,
        'ok_rc'    => [0], // same CLI, same rule: 1 = runtime error (once-S11)
        'skip_for'  => static fn(int $phpFiles, int $textFiles): bool => $phpFiles > 0 || $textFiles === 0,
        'files_for' => static fn(int $phpFiles, int $textFiles): int => $textFiles,
        'cmd_for'  => static function (string $corpus, string $tmp) use ($root): array {
            $jsonOut = $tmp . '/phpdup-text.json';
            return [
                'argv'     => ['php', $root . '/bin/phpdup', 'analyze', $corpus,
                               '--kinds', 'text',
                               '--json', $jsonOut, '--plain', '--min-impact', '0',
                               '--max-df', '0.5', '--no-cache', '--no-incremental'],
                'json_out' => $jsonOut,
            ];
        },
        'parse'    => static function (string $stdout, ?string $jsonOut, array $extra): array {
            if ($jsonOut === null || !is_file($jsonOut)) {
                return ['clusters' => null, 'extra' => $extra];
            }
            $data = json_decode((string)file_get_contents($jsonOut), true);
            $clusters = is_array($data) ? ($data['summary']['clusters'] ?? null) : null;
            $extra['members'] = is_array($data) ? extractPhpdupMembers($data) : null;
            return ['clusters' => is_int($clusters) ? $clusters : null, 'extra' => $extra];
        },
    ];

    // phpcpd via phar in bench/tools or on PATH.
    $phpcpdPhar = $toolsDir . '/phpcpd.phar';
    $phpcpdBin  = commandPath('phpcpd');
    if (is_file($phpcpdPhar)) {
        $launch = ['php', $phpcpdPhar];
    } elseif ($phpcpdBin !== null) {
        $launch = [$phpcpdBin];
    } else {
        $launch = null;
    }
    if ($launch !== null) {
        $tools[] = [
            'name'     => 'phpcpd',
            'present'  => true,
            'ok_rc'    => [0, 1], // phpcpd convention retained: 1 = duplicates found
            'skip_for'  => static fn(int $phpFiles, int $textFiles): bool => $phpFiles === 0,
        'files_for' => static fn(int $phpFiles, int $textFiles): int => $phpFiles,
            'cmd_for'  => static function (string $corpus, string $tmp) use ($launch): array {
                $xml = $tmp . '/phpcpd.xml';
                return [
                    'argv'     => array_merge($launch, [
                        '--fuzzy',
                        '--min-lines', '5',
                        '--min-tokens', '50',
                        '--log-pmd', $xml,
                        $corpus,
                    ]),
                    'json_out' => $xml,
                ];
            },
            'parse'   => static function (string $stdout, ?string $xmlOut, array $extra): array {
                if ($xmlOut === null || !is_file($xmlOut)) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $xml = @simplexml_load_string((string)file_get_contents($xmlOut));
                if (!$xml instanceof SimpleXMLElement) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $members = [];
                foreach ($xml->duplication as $dup) {
                    $group = [];
                    $lines = (int)$dup['lines'];
                    foreach ($dup->file as $f) {
                        $start = (int)$f['line'];
                        $group[] = [
                            'file'  => (string)$f['path'],
                            'start' => $start,
                            'end'   => $start + max(0, $lines - 1),
                        ];
                    }
                    $members[] = $group;
                }
                // PMD XML lists fragment groups pairwise; close them into
                // families so cluster-level scoring is fair (see header).
                $extra['pairs'] = count($members);
                $members = BenchmarkScoreCalculator::closureFromPairs($members);
                $extra['members'] = $members;
                return ['clusters' => count($members), 'extra' => $extra];
            },
        ];
    }

    // pmd-cpd via system.
    $pmd = commandPath('pmd');
    if ($pmd !== null) {
        $tools[] = [
            'name'     => 'pmd-cpd',
            'present'  => true,
            'ok_rc'    => [0, 1], // pmd convention retained (run with --no-fail-on-violation; 1 kept benign for duplicates rows)
            'skip_for'  => static fn(int $phpFiles, int $textFiles): bool => $phpFiles === 0,
        'files_for' => static fn(int $phpFiles, int $textFiles): int => $phpFiles,
            'cmd_for'  => static function (string $corpus, string $tmp) use ($pmd): array {
                $xml = $tmp . '/pmd-cpd.xml';
                return [
                    'argv'     => [$pmd, 'cpd', '--language', 'php',
                                   '--minimum-tokens', '50',
                                   '--format', 'xml',
                                   '--dir', $corpus,
                                   '--no-fail-on-violation'],
                    'json_out' => $xml,
                    'capture_stdout_to' => $xml,
                ];
            },
            'parse'   => static function (string $stdout, ?string $xmlOut, array $extra): array {
                if ($xmlOut === null || !is_file($xmlOut)) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $xml = @simplexml_load_string((string)file_get_contents($xmlOut));
                if (!$xml instanceof SimpleXMLElement) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $members = [];
                foreach ($xml->duplication as $dup) {
                    $group = [];
                    $lines = (int)$dup['lines'];
                    foreach ($dup->file as $f) {
                        $start = (int)$f['line'];
                        $group[] = [
                            'file'  => (string)$f['path'],
                            'start' => $start,
                            'end'   => $start + max(0, $lines - 1),
                        ];
                    }
                    $members[] = $group;
                }
                // Same pairwise report shape as phpcpd — close to families.
                $extra['pairs'] = count($members);
                $members = BenchmarkScoreCalculator::closureFromPairs($members);
                $extra['members'] = $members;
                return ['clusters' => count($members), 'extra' => $extra];
            },
        ];
    }

    // jscpd via local node_modules or PATH.
    $jscpd = is_executable($nodeBin . '/jscpd') ? $nodeBin . '/jscpd' : commandPath('jscpd');
    if ($jscpd !== null) {
        $tools[] = [
            'name'     => 'jscpd',
            'present'  => true,
            'ok_rc'    => [0, 1], // jscpd convention retained: 1 = duplicates found (v4 exits 1 on detection by default)
            'skip_for'  => static fn(int $phpFiles, int $textFiles): bool => $phpFiles === 0,
        'files_for' => static fn(int $phpFiles, int $textFiles): int => $phpFiles,
            'cmd_for'  => static function (string $corpus, string $tmp) use ($jscpd): array {
                $jsonDir = $tmp . '/jscpd';
                @mkdir($jsonDir, 0o775, true);
                return [
                    'argv'     => [$jscpd,
                                   '--formats-exts', 'php:php',
                                   '--reporters', 'json',
                                   '--silent',
                                   '--output', $jsonDir,
                                   $corpus],
                    'json_out' => $jsonDir . '/jscpd-report.json',
                ];
            },
            'parse'   => static function (string $stdout, ?string $jsonOut, array $extra): array {
                if ($jsonOut === null || !is_file($jsonOut)) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $data = json_decode((string)file_get_contents($jsonOut), true);
                if (!is_array($data)) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $dups = $data['duplicates'] ?? [];
                $members = [];
                foreach ($dups as $d) {
                    $a = $d['firstFile'] ?? null;
                    $b = $d['secondFile'] ?? null;
                    if (!is_array($a) || !is_array($b)) {
                        continue;
                    }
                    $members[] = [
                        ['file' => (string)($a['name'] ?? ''), 'start' => (int)($a['start'] ?? 0), 'end' => (int)($a['end'] ?? 0)],
                        ['file' => (string)($b['name'] ?? ''), 'start' => (int)($b['start'] ?? 0), 'end' => (int)($b['end'] ?? 0)],
                    ];
                }
                // jscpd's report is flat pairwise duplicates. Scored raw,
                // a fully-correct 5-member family (10 pair rows) matches
                // no family ground truth above the floor — it is closed
                // into families first, and the raw pair count stays
                // visible as extra.pairs.
                $extra['pairs'] = count($members);
                $members = BenchmarkScoreCalculator::closureFromPairs($members);
                $extra['members'] = $members;
                return ['clusters' => count($members), 'extra' => $extra];
            },
        ];
    }

    // simian (commercial, rarely present).
    $simian = commandPath('simian');
    if ($simian !== null) {
        $tools[] = [
            'name'     => 'simian',
            'present'  => true,
            'ok_rc'    => [0, 1], // simian convention retained: 1 = duplicates found
            'skip_for'  => static fn(int $phpFiles, int $textFiles): bool => $phpFiles === 0,
        'files_for' => static fn(int $phpFiles, int $textFiles): int => $phpFiles,
            'cmd_for'  => static function (string $corpus, string $tmp) use ($simian): array {
                $xml = $tmp . '/simian.xml';
                return [
                    'argv'     => [$simian, '-language=php', '-includes=' . $corpus . '/**/*.php', '-formatter=xml'],
                    'json_out' => $xml,
                    'capture_stdout_to' => $xml,
                ];
            },
            // once-S94 (PD-BENCH-11): structured XML parse, never a
            // stdout-regex count. Each <set> element is one duplicate
            // record holding two or more <block> members; the sets are
            // closed with the same closureFromPairs law the
            // phpcpd/pmd-cpd/jscpd rows follow, so the Clusters column
            // counts closed families for every competitor. The block
            // line spans carry the per-cluster impact in duplicate
            // LINES (familyImpactLines(), Ranker semantics), which the
            // old formatter-text hit count could not express at all.
            // simian's summary statistics and plain-formatter text are
            // deliberately NOT consulted — the output-format coupling
            // to a human-facing string was the finding. Absent or
            // malformed XML is an honest null, never a zero.
            'parse'   => static function (string $stdout, ?string $logOut, array $extra): array {
                $xmlText = $logOut !== null && is_file($logOut)
                    ? (string) @file_get_contents($logOut)
                    : $stdout;
                $xml = $xmlText === '' ? false : @simplexml_load_string($xmlText);
                if (!$xml instanceof SimpleXMLElement) {
                    return ['clusters' => null, 'extra' => $extra];
                }
                $groups = [];
                foreach ($xml->set as $set) {
                    $group = [];
                    foreach ($set->block as $b) {
                        $start = (int) $b['startLineNumber'];
                        $end   = isset($b['endLineNumber'])
                            ? (int) $b['endLineNumber']
                            : $start + max(0, (int) $b['lengthInLines'] - 1);
                        $group[] = [
                            'file'  => (string) $b['sourcePath'],
                            'start' => $start,
                            'end'   => max($start, $end),
                        ];
                    }
                    if ($group !== []) {
                        $groups[] = $group;
                    }
                }
                // simian's native record is the duplicate SET (possibly
                // N-way), not a pair row — named honestly as `sets` so
                // the Notes column never implies the phpcpd pair unit.
                $extra['sets']    = count($groups);
                $members          = BenchmarkScoreCalculator::closureFromPairs($groups);
                $extra['members'] = $members;
                $impact           = 0;
                foreach ($members as $group) {
                    $impact += familyImpactLines($group);
                }
                $extra['impact'] = $impact;
                return ['clusters' => count($members), 'extra' => $extra];
            },
        ];
    }

    return $tools;
}

function commandPath(string $name): ?string
{
    $out = trim((string)@shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
    return $out === '' ? null : $out;
}

/**
 * @param array{name:string, cmd_for:callable, parse:callable, ok_rc?:list<int>} $tool
 * @param array{name:string, path:string} $corpus
 * @return array{tool:string, argv:list<string>, wall_s:?float, peak_mb:?float, clusters:?int, extra:array<string,mixed>, error:?string}
 */
function runTool(array $tool, array $corpus, int $timeoutSec): array
{
    $tmp = sys_get_temp_dir() . '/phpdup-bench-' . bin2hex(random_bytes(4));
    @mkdir($tmp, 0o775, true);

    /** @var array{argv:list<string>, json_out:?string, capture_stdout_to?:string} $cfg */
    $cfg = ($tool['cmd_for'])($corpus['path'], $tmp);
    $argv = $cfg['argv'];
    $jsonOut = $cfg['json_out'] ?? null;

    // Wrap command in `timeout` + `/usr/bin/time -v` so we can pull
    // peak RSS without a portable PHP-level alternative.
    $stderr = $tmp . '/stderr.log';
    $stdout = $cfg['capture_stdout_to'] ?? ($tmp . '/stdout.log');
    $cmd = sprintf(
        'timeout %d /usr/bin/time -v %s > %s 2> %s',
        $timeoutSec,
        implode(' ', array_map('escapeshellarg', $argv)),
        escapeshellarg($stdout),
        escapeshellarg($stderr),
    );
    $start = microtime(true);
    $rc = 0;
    @exec($cmd, $_, $rc);
    $wall = microtime(true) - $start;

    $stderrText = (string)@file_get_contents($stderr);
    $stdoutText = (string)@file_get_contents($stdout);

    $peakMb = null;
    if (preg_match('/Maximum resident set size \(kbytes\): (\d+)/', $stderrText, $m)) {
        $peakMb = round(((int)$m[1]) / 1024, 1);
    }

    $extra = [];
    $error = null;
    // once-S11 (PD-BENCH-01): per-tool ok-exit table ported from
    // comparative.php's M-1. "exit 1 = duplicates found" is the
    // phpcpd/pmd-cpd/jscpd/simian convention, NOT phpdup's — phpdup
    // exits 0 even with findings and 1 only on a runtime error
    // (docs/CLI.md "Exit codes"), so the old blanket rc<=1 tolerance
    // laundered a crashed phpdup run into an OK row full of garbage.
    /** @var list<int> $okRc */
    $okRc = $tool['ok_rc'] ?? [0]; // unknown tool: fail closed, rc 0 is the only safe answer
    if ($rc === 124 || $rc === 137) {
        // timeout(1) sends 124 on TERM, 137 on KILL — either way the
        // measurement does not exist: mark it, never sample it.
        $error = "timeout-{$timeoutSec}s";
    } elseif (!in_array($rc, $okRc, true)) {
        $error = "exit-{$rc}";
    }

    $wallNum = round($wall, 3);
    if ($error === null) {
        $parsed = ($tool['parse'])($stdoutText, $jsonOut, $extra);
    } else {
        // Nothing measurable may survive an error/timeout row (L-2):
        // a partial wall/peak of a killed run is not a measurement, and
        // the half-written report of a crashed tool is not data.
        $parsed  = ['clusters' => null, 'extra' => []];
        $wallNum = null;
        $peakMb  = null;
    }

    // Cleanup temp output files but keep the json_out's data already
    // parsed; the dir itself goes.
    @passthru('rm -rf ' . escapeshellarg($tmp));

    return [
        'tool'     => $tool['name'],
        // once-069 (E-98): the EFFECTIVE argv rides on every row, poisoned
        // rows included — a reader of the artifact must be able to see
        // which knobs produced the measurement (the phpdup row dials
        // --min-impact 0 --max-df 0.5, not the shipping defaults).
        'argv'     => $argv,
        'wall_s'   => $wallNum,
        'peak_mb'  => $peakMb,
        'clusters' => $parsed['clusters'],
        'extra'    => $parsed['extra'] ?? [],
        'error'    => $error,
    ];
}

/**
 * @param array<string, mixed> $report
 * @return list<list<array{file:string,start:int,end:int}>>
 */
function extractPhpdupMembers(array $report): array
{
    $clusters = $report['clusters'] ?? [];
    if (!is_array($clusters)) {
        return [];
    }
    $out = [];
    foreach ($clusters as $c) {
        $members = $c['members'] ?? [];
        if (!is_array($members)) {
            continue;
        }
        $group = [];
        foreach ($members as $m) {
            $group[] = [
                'file'  => (string)($m['file'] ?? ''),
                'start' => (int)($m['start_line'] ?? $m['start'] ?? 0),
                'end'   => (int)($m['end_line']   ?? $m['end']   ?? 0),
            ];
        }
        if ($group !== []) {
            $out[] = $group;
        }
    }
    return $out;
}

/**
 * Duplicate-line impact of one competitor family — the same unit as
 * phpdup's `summary.total_impact`: union line span x (members-1) /
 * members, members<2 -> 0 (Ranker::impactOf semantics, src/Reporting/
 * Ranker.php). Re-derived over the array member shape
 * ({file,start,end}) the XML adapters parse yield, because
 * Cluster::unionLineSpan consumes Block objects; the per-file interval
 * merge is the identical law (touching ranges merge at curEnd >=
 * start-1, spans counted once per file).
 *
 * @param list<array{file:string,start:int,end:int}> $group
 */
function familyImpactLines(array $group): int
{
    $members = count($group);
    if ($members < 2) {
        return 0;
    }
    $byFile = [];
    foreach ($group as $m) {
        $byFile[$m['file']][] = [$m['start'], $m['end']];
    }
    $span = 0;
    foreach ($byFile as $ranges) {
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $curStart = $ranges[0][0];
        $curEnd   = $ranges[0][1];
        $n = count($ranges);
        for ($i = 1; $i < $n; $i++) {
            [$start, $end] = $ranges[$i];
            if ($curEnd >= $start - 1) {
                $curEnd = max($curEnd, $end);
                continue;
            }
            $span += $curEnd - $curStart + 1;
            $curStart = $start;
            $curEnd   = $end;
        }
        $span += $curEnd - $curStart + 1;
    }
    return (int) round($span * ($members - 1) / $members);
}
