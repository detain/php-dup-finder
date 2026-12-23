<?php
/**
 * Detection-rate scoring for the synthetic-fuzz corpus.
 *
 * Reads `bench/corpora/synthetic-fuzz/.ground-truth.json` — one
 * ground-truth cluster per planted clone family — and the newest
 * provenanced run JSON under `bench/results/` (generation selected by
 * metadata, never mtime — once-S93), then computes per-tool precision /
 * recall / F1 and writes a markdown summary to
 * `bench/results/detection-rate.md`.
 *
 * Scoring is family-granular and containment-aware (see
 * {@see \Phpdup\Testing\BenchmarkScoreCalculator}): a reported cluster
 * is a true positive when OVERLAP_FLOOR of its members are explainable
 * by one family (matched/nested/covers under the advertised ±2-line
 * rule — nested genuine detections are not unconditional FPs), and a
 * family is detected when one cluster tolerance-matches OVERLAP_FLOOR
 * of its planted occurrences one-to-one. Competitor output arrives
 * pair-grained and is already closed into families by bench/run.php;
 * `negative_files` in the manifest are planted code with no true clone
 * class — clusters over them are unexplainable and pay the precision
 * price. All member paths are canonicalized to corpus-relative form
 * (ground truth is stored relative; tools emit absolute paths).
 *
 * Runs that bench/run.php poisoned (exit outside the tool's ok set or
 * a timeout) are excluded from scoring and disclosed with a `[skip]`
 * line — a crashed tool must not surface as a 0.00-score row (once-S11).
 *
 * Generation provenance (once-S93 / PD-BENCH-07): the no-argument
 * default used to pick a run by file mtime over ANY `*.json`, so a
 * stale untracked working artifact — or a comparative-shaped file,
 * which is not a run at all — could silently become the scored
 * generation (mtime lies after copies, restores and checkouts). The
 * selector is now metadata-driven: a candidate must parse as a run
 * JSON (`rows[]` + a parseable `generated_at`), generations rank by
 * that timestamp (ties break by name, never by mtime), every rejected
 * candidate is documented on stdout and in the detection-rate footer
 * instead of being quietly ignored, and any ACCEPTED candidate from a
 * foreign generation that lost the ranking is flagged with a
 * `[warn] once-S93` line — exactly one generation is ever scored. The
 * written `detection-rate.md` carries a full provenance footer: when it
 * was generated, the scoring tree's git sha, the exact raw file scored,
 * that run's `generated_at` / recorded sha / host / PHP, the
 * ground-truth state, and the skip ledger. An explicitly named file is
 * still scored whatever it is — its missing provenance fields are
 * disclosed, not disqualifying (labelled committed artifacts like
 * `once-S09.json` predate the timestamp law).
 *
 * Knobs provenance (once-069 / E-98): the footer also carries the
 * EFFECTIVE knobs set — every scored row's recorded argv rendered per
 * tool — so a reader of detection-rate.md sees at a glance that the
 * phpdup measurement ran under --min-impact 0 --max-df 0.5 rather
 * than the shipping defaults. Rows minted before bench/run.php
 * recorded argv are disclosed as "not recorded", never quietly
 * assumed default.
 *
 * Reader-side, `phpdup_sha` / `git_sha` / `sha` in run metadata are all
 * consumed when present. Both run-JSON producers now carry a provenance
 * shape the reader understands: bench/run.php stamps the
 * (`phpdup_sha`, `generated_at`) pair (once-S93), while bench/
 * comparative.php's artifacts deliberately carry `phpdup_sha` but NO
 * timestamp (bench/results/README law 2 — UTC-stable committed
 * evidence) and are therefore never default candidates; an explicitly
 * named file is still scored whatever it is. Pre-once-S93 run files
 * with no sha recorded show that gap honestly as "not recorded".
 *
 * Importing this file with `PHPDUP_BENCH_SCORE_LIB` defined binds the
 * helpers WITHOUT scoring anything — the seam equivalent of
 * PHPDUP_BENCH_RUN_LIB in bench/run.php, used by
 * tests/Unit/Testing/BenchRunSelectionTest.php (selector truth tables,
 * incl. the wrong-generation-mixing pin) and
 * tests/Integration/BenchScoreProvenanceTest.php (footer + end-to-end).
 *
 * Usage:
 *   php bench/score.php                           # newest provenanced run
 *   php bench/score.php bench/results/run-X.json  # specific run
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Phpdup\Testing\BenchmarkResultsRenderer;
use Phpdup\Testing\BenchmarkScoreCalculator;

// Library seam (see header): defined constant => driver below is skipped,
// helpers still bind (top-level functions are hoisted at compile time),
// so tests can exercise the provenance selector and renderer in-process.
if (defined('PHPDUP_BENCH_SCORE_LIB')) {
    return;
}

$root = dirname(__DIR__);
$resultsDir = $root . '/bench/results';
$gtFile = $root . '/bench/corpora/synthetic-fuzz/.ground-truth.json';
$treeSha = scoringTreeSha($root);

$gt = is_file($gtFile) ? json_decode((string)file_get_contents($gtFile), true) : null;
$groundTruth = [];
if (is_array($gt) && isset($gt['clusters']) && is_array($gt['clusters'])) {
    foreach ($gt['clusters'] as $family) {
        $groundTruth[] = normalizeGroup($family);
    }
}

$skipped = [];
$accepted = [];
$explicit = isset($argv[1]) ? (string)$argv[1] : null;
if ($explicit !== null) {
    $prov = is_file($explicit) ? provenanceOfOrErr($explicit) : null;
} else {
    $prov = pickLatestRun($resultsDir, $skipped, $accepted);
    // Stale untracked results artifacts are never silently ignored: each
    // rejected candidate gets its name on the record (stdout + md footer).
    foreach ($skipped as $s) {
        echo '[skip] not a scoring candidate: ' . $s['file'] . ' — ' . $s['reason'] . "\n";
    }
    // Mixed generations are never silently merged either: scoring takes
    // exactly one generation (the newest provenanced run), and every
    // foreign-generation candidate that LOST the ranking is flagged.
    $foreign = foreignGenerationNotice($prov, $accepted);
    if ($foreign !== null) {
        fwrite(STDERR, "[warn] once-S93: {$foreign}\n");
    }
}

$renderer = new BenchmarkResultsRenderer();
$mdFile = $resultsDir . '/detection-rate.md';

if ($prov === null) {
    fwrite(STDERR, $explicit !== null && !is_file($explicit)
        ? "[skip] run JSON not found: {$explicit}\n"
        : "[skip] no provenanced run JSON found under {$resultsDir} — regenerate with bench/run-all.sh\n");
    file_put_contents($mdFile, withProvenance(
        $renderer->renderDetectionRateMarkdown([]),
        buildProvenanceBlock(null, $skipped, $gtFile, $groundTruth !== [], count($groundTruth), $treeSha),
    ));
    exit(0);
}
echo "[info] scoring against {$prov['path']}\n";
echo '[info] run provenance: generated_at=' . provenanceText($prov['generated_at'])
    . ' (age ' . formatAge($prov['ts']) . ')'
    . ', phpdup_sha=' . ($prov['sha'] ?? 'not recorded')
    . ', host=' . ($prov['host'] ?? '—')
    . ', php=' . ($prov['php_version'] ?? '—') . "\n";

if ($groundTruth === []) {
    // once-S11 posture kept: a missing manifest yields an honest empty
    // table (now provenance-headed), never a scoring crash.
    fwrite(STDERR, "[skip] no ground-truth manifest at {$gtFile} — run bench/corpora.php first\n");
    file_put_contents($mdFile, withProvenance(
        $renderer->renderDetectionRateMarkdown([]),
        buildProvenanceBlock($prov, $skipped, $gtFile, false, 0, $treeSha),
    ));
    exit(0);
}

$runRaw = file_get_contents($prov['path']);
$run = $runRaw === false ? null : json_decode($runRaw, true);
if (!is_array($run) || !isset($run['rows']) || !is_array($run['rows'])) {
    fwrite(STDERR, "[err] run JSON shape unexpected\n");
    exit(2);
}

$calc = new BenchmarkScoreCalculator();
$scores = [];
foreach ($run['rows'] as $row) {
    if (($row['corpus'] ?? '') !== 'synthetic-fuzz') {
        continue;
    }
    // once-S11: a poisoned run (error set by bench/run.php) has no
    // members to score — its row was nulled at the source. Scoring an
    // empty member list would mint a fake 0.00 row for a tool that
    // merely crashed, so poisoned rows are excluded from the table.
    $error = $row['error'] ?? null;
    if (is_string($error) && $error !== '') {
        echo '[skip] ' . (string)($row['tool'] ?? '?')
            . " — poisoned run ({$error}) excluded from scoring\n";
        continue;
    }
    $reported = $row['extra']['members'] ?? [];
    if (!is_array($reported)) {
        $reported = [];
    }
    $reported = array_map(static fn($g): array => normalizeGroup($g), $reported);
    $score = $calc->score($reported, $groundTruth);
    $scores[] = [
        'tool'         => (string)$row['tool'],
        'precision'    => $score['precision'],
        'recall'       => $score['recall'],
        'f1'           => $score['f1'],
        'tp'           => $score['tp'],
        'fp'           => $score['fp'],
        'fn'           => $score['fn'],
        'reported'     => count($reported),
        'ground_truth' => count($groundTruth),
    ];
}

file_put_contents($mdFile, withProvenance(
    $renderer->renderDetectionRateMarkdown($scores),
    buildProvenanceBlock(
        $prov,
        $skipped,
        $gtFile,
        true,
        count($groundTruth),
        $treeSha,
        null,
        collectRunKnobs($run['rows'], 'synthetic-fuzz'),
    ),
));
echo "[ok] wrote {$mdFile}\n";

// ---------- helpers (library seam below) ----------

/** @return list<array{file:string, start:int, end:int}> */
function normalizeGroup($g): array
{
    if (!is_array($g)) {
        return [];
    }
    $out = [];
    foreach ($g as $m) {
        if (!is_array($m)) {
            continue;
        }
        $out[] = [
            'file'  => corpusRelative((string)($m['file'] ?? '')),
            'start' => (int)($m['start'] ?? 0),
            'end'   => (int)($m['end'] ?? 0),
        ];
    }
    return $out;
}

/**
 * Canonicalize a member path against the (flat) synthetic corpus dir:
 * ground truth is stored corpus-relative, tools emit whatever they were
 * handed (absolute scan paths, cwd-relative paths, basenames). Stripping
 * up to the last `synthetic-fuzz/` segment collapses the absolute and
 * dir-relative forms; anything without the marker in a flat corpus is a
 * basename already.
 */
function corpusRelative(string $path): string
{
    $marker = 'synthetic-fuzz/';
    $pos = strrpos($path, $marker);
    if ($pos !== false) {
        return substr($path, $pos + strlen($marker));
    }
    return basename($path);
}

/**
 * Extract the generation-provenance fields of an already-decoded run.
 * `generated_at` may be absent/unparseable (explicit-file path admits
 * legacy labelled artifacts); then ts is null and the footer discloses
 * "not recorded" rather than fabricating a rank.
 *
 * @param array<string, mixed> $run
 * @return array{path:string, file:string, generated_at:?string, ts:?int, sha:?string, host:?string, php_version:?string}
 */
function provenanceOf(string $path, array $run): array
{
    $iso = isset($run['generated_at']) && is_string($run['generated_at']) && $run['generated_at'] !== ''
        ? $run['generated_at']
        : null;
    $ts = $iso !== null && strtotime($iso) !== false ? (int)strtotime($iso) : null;
    $sha = null;
    foreach (['phpdup_sha', 'git_sha', 'sha'] as $key) {
        if (isset($run[$key]) && is_string($run[$key]) && $run[$key] !== '') {
            $sha = $run[$key];
            break;
        }
    }
    return [
        'path'         => $path,
        'file'         => basename($path),
        'generated_at' => $iso,
        'ts'           => $ts,
        'sha'          => $sha,
        'host'         => isset($run['host']) && is_string($run['host']) ? $run['host'] : null,
        'php_version'  => isset($run['php_version']) && is_string($run['php_version']) ? $run['php_version'] : null,
    ];
}

/**
 * Decode an explicitly named run file and take its provenance; the
 * original hard-fail shape check stays: undecodable / rows-less JSON is
 * [err] exit 2 (the operator named it, silence is not an option).
 *
 * @return array<string, mixed>
 */
function provenanceOfOrErr(string $path): array
{
    $raw = @file_get_contents($path);
    $run = $raw === false ? null : json_decode($raw, true);
    if (!is_array($run) || !isset($run['rows']) || !is_array($run['rows'])) {
        fwrite(STDERR, "[err] run JSON shape unexpected ({$path})\n");
        exit(2);
    }
    return provenanceOf($path, $run);
}

/**
 * Classify one results-dir file as a scorable generation.
 *
 * A candidate must be a bench/run.php result JSON: decodable, `rows[]`
 * present, and carrying a PARSEABLE `generated_at`. Comparative-shaped
 * files (rows but no timestamp — they belong to bench/comparative.php's
 * schema) and unreadable/prose JSONs are rejected WITH a reason, so the
 * default path can never silently score a wrong- or unknown-generation
 * artifact, and never scores one whose era cannot be established.
 *
 * @return array{ok:bool, reason:string, prov:?array<string, mixed>}
 */
function classifyRunCandidate(string $path): array
{
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return ['ok' => false, 'reason' => 'unreadable', 'prov' => null];
    }
    $run = json_decode($raw, true);
    if (!is_array($run)) {
        return ['ok' => false, 'reason' => 'not valid JSON', 'prov' => null];
    }
    if (!isset($run['rows']) || !is_array($run['rows'])) {
        return ['ok' => false, 'reason' => 'no rows[] — not a bench/run.php result JSON', 'prov' => null];
    }
    $iso = $run['generated_at'] ?? null;
    if (!is_string($iso) || $iso === '') {
        return [
            'ok' => false,
            'reason' => 'no generated_at — provenance-less, cannot rank by generation (never scored by default; pass it explicitly to score it)',
            'prov' => null,
        ];
    }
    if (strtotime($iso) === false) {
        return ['ok' => false, 'reason' => "generated_at '{$iso}' is not a parseable timestamp — untrusted provenance", 'prov' => null];
    }
    return ['ok' => true, 'reason' => '', 'prov' => provenanceOf($path, $run)];
}

/**
 * Pick the newest provenanced generation under a results dir.
 *
 * Ranking is (generated_at desc, basename asc) — filemtime is never
 * consulted, so a restored or re-copied stale artifact (fresh mtime,
 * old generation) cannot beat a genuinely newer run, and equal
 * timestamps resolve deterministically by name. Label-named committed
 * artifacts (once-S09.json style) compete on provenance like any run,
 * not on the `run-*.json` filename convention.
 *
 * @param list<array{file:string, reason:string}> $skipped in-out: every rejected candidate, documented
 * @param list<array<string, mixed>> $accepted in-out: every accepted candidate's provenance, newest first (foreign-generation flag material)
 * @return array<string, mixed>|null winning provenance, or null when nothing carries provenance
 */
function pickLatestRun(string $dir, array &$skipped, array &$accepted = []): ?array
{
    if (!is_dir($dir)) {
        return null;
    }
    $files = glob($dir . '/run-*.json') ?: [];
    foreach (glob($dir . '/*.json') ?: [] as $extra) {
        $files[] = $extra;
    }
    $candidates = [];
    foreach (array_unique($files) as $path) {
        $classified = classifyRunCandidate((string)$path);
        if (is_array($classified['prov']) && $classified['ok']) {
            $candidates[] = $classified['prov'];
        } else {
            $skipped[] = ['file' => basename($path), 'reason' => (string)$classified['reason']];
        }
    }
    usort($candidates, static fn(array $a, array $b): int
        => ((int)$b['ts'] <=> (int)$a['ts']) ?: ((string)$a['file'] <=> (string)$b['file']));
    $accepted = $candidates;
    return $candidates[0] ?? null;
}

/**
 * Did the accepted candidate set span more than one generation?
 *
 * Identity is the recorded sha: two candidates sharing a sha are the
 * same generation and say nothing; a sha-vs-different-sha or
 * sha-vs-blank mismatch is a generation the winner cannot vouch for
 * (an unhashed run's era is not provable), so it flags. Pure-blank
 * sets (winner and losers all unrecorded) stay quiet — that was every
 * generation's writer posture before once-S93, nothing foreign is
 * being asserted. Returns null when nothing mismatches.
 *
 * @param array<string, mixed>|null $prov winning provenance
 * @param list<array<string, mixed>> $accepted all accepted candidates (newest first)
 */
function foreignGenerationNotice(?array $prov, array $accepted): ?string
{
    if ($prov === null) {
        return null;
    }
    $foreign = [];
    foreach ($accepted as $a) {
        if ($a['file'] === $prov['file']) {
            continue;
        }
        if (($a['sha'] ?? null) !== ($prov['sha'] ?? null)) {
            $foreign[] = $a['file'] . ' (sha ' . ($a['sha'] ?? 'not recorded') . ')';
        }
    }
    if ($foreign === []) {
        return null;
    }
    return 'scored only the newest generation ' . $prov['file']
        . ' (sha ' . ($prov['sha'] ?? 'not recorded') . ');'
        . ' foreign-generation candidates excluded from this table: '
        . implode(', ', $foreign);
}

/**
 * Per-row effective argv of the generation being scored (once-069 /
 * E-98), filtered to the rows this surface scores. A row written
 * before bench/run.php started recording argv yields a null entry —
 * the footer discloses it as such instead of implying defaults.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array{tool:string, argv:?list<string>}>
 */
function collectRunKnobs(array $rows, string $corpus): array
{
    $knobs = [];
    foreach ($rows as $row) {
        if (($row['corpus'] ?? '') !== $corpus) {
            continue;
        }
        $argv = $row['argv'] ?? null;
        $knobs[] = [
            'tool' => (string)($row['tool'] ?? '?'),
            'argv' => is_array($argv) ? array_values(array_map('strval', $argv)) : null,
        ];
    }
    return $knobs;
}

/**
 * Render the provenance footer for detection-rate.md — the md artifact
 * names itself, its raw source, both shas and both timestamps, the
 * full skip ledger, and the effective knobs set of every scored row
 * (once-069), so a reader can never confuse generations or postures.
 *
 * @param array<string, mixed>|null $prov
 * @param list<array{file:string, reason:string}> $skipped
 * @param list<array{tool:string, argv:?list<string>}> $knobs
 * @return list<string>
 */
function buildProvenanceBlock(
    ?array $prov,
    array $skipped,
    string $gtFile,
    bool $gtOk,
    int $gtClusters,
    string $treeSha,
    ?int $scoredAt = null,
    array $knobs = [],
): array {
    $scoredAt ??= time();
    $lines = [];
    $lines[] = '## Generation provenance';
    $lines[] = '';
    $lines[] = '_Selection is metadata-driven (generated_at), never file mtime — once-S93 / PD-BENCH-07._';
    $lines[] = '';
    $lines[] = '- Scored: ' . gmdate('c', $scoredAt) . ' (this table)';
    $lines[] = '- Score tree sha: ' . $treeSha;
    if ($prov === null) {
        $lines[] = '- Source run: none — no provenanced run JSON available to score';
    } else {
        $lines[] = '- Source run: `' . $prov['file'] . '` (exact raw file scored)';
        $lines[] = '- Run generated_at: ' . provenanceText($prov['generated_at'])
            . ' (age ' . formatAge($prov['ts']) . ')';
        $lines[] = '- Run sha: ' . ($prov['sha'] ?? 'not recorded by the writer (pre-once-S93 run artifact)');
        $lines[] = '- Run host: ' . ($prov['host'] ?? '—') . ' · Run PHP: ' . ($prov['php_version'] ?? '—');
        // once-069 / E-98: the knobs the measurement actually ran under —
        // never reconstructed from defaults, only echoed from the artifact.
        $lines[] = '- Run knobs (effective argv per scored row):';
        if ($knobs === []) {
            $lines[] = '  - none — this run generation recorded no per-row argv (pre-E-98 writer)';
        }
        foreach ($knobs as $k) {
            if ($k['argv'] === null) {
                $lines[] = '  - `' . $k['tool'] . "`: argv not recorded by the writer (pre-E-98 run artifact)";
            } else {
                $lines[] = '  - `' . $k['tool'] . '`: `' . implode(' ', array_map('escapeshellarg', $k['argv'])) . '`';
            }
        }
    }
    $lines[] = '- Ground truth: `' . $gtFile . '`'
        . ($gtOk ? " — {$gtClusters} planted clusters" : ' — MISSING (run bench/corpora.php first)');
    if ($skipped === []) {
        $lines[] = '- Skipped scoring candidates: none';
    } else {
        $lines[] = '- Skipped scoring candidates (documented, never silently scored):';
        foreach ($skipped as $s) {
            $lines[] = '  - `' . $s['file'] . '` — ' . $s['reason'];
        }
    }
    $lines[] = '';
    return $lines;
}

/** Append the provenance footer under the rendered table. */
function withProvenance(string $markdown, array $block): string
{
    return rtrim($markdown, "\n") . "\n\n" . implode("\n", $block) . "\n";
}

/** Human-readable generation age; null/absent/future timestamps say so honestly. */
function formatAge(?int $ts): string
{
    if ($ts === null) {
        return 'unknown';
    }
    $delta = time() - $ts;
    if ($delta < 0) {
        return 'future-dated (clock skew?)';
    }
    $days = intdiv($delta, 86400);
    return $days === 0 ? intdiv($delta, 3600) . 'h' : $days . 'd';
}

/** @return string */
function provenanceText(mixed $iso): string
{
    return is_string($iso) && $iso !== '' ? $iso : 'not recorded';
}

/** Short HEAD sha of the scoring tree; comparative.php's idiom, fail-soft. */
function scoringTreeSha(string $root): string
{
    $out = @shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null');
    $sha = is_string($out) ? trim($out) : '';
    return $sha !== '' ? $sha : 'unknown (non-git runner tree)';
}
