#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Golden comparator for the CI artifact-smoke leg (once-S194).
 *
 * This is the compare script that used to live in a heredoc inside
 * .github/workflows/ci.yml. The heredoc is gone (php-dup-finder-once-219):
 * its path-normalization block was a second copy of GoldenTest's
 * normalize(), and the two had begun to drift. Normalization now has one
 * home — bin/golden-normalize.php — which this script requires and
 * tests/Golden/GoldenTest.php calls with the same function.
 *
 * Usage:
 *   php bin/golden-compare.php <run.json> <golden.json> <temp-corpus-base> <golden-path-prefix>
 *
 * argv (same four the heredoc took):
 *   run.json           JSON produced by `phpdup.phar analyze <temp copy>`
 *   golden.json        committed snapshot at tests/Golden/<name>.json
 *   temp-corpus-base   the /tmp corpus dir the artifact was pointed at
 *   golden-path-prefix repo-relative dir the snapshot records instead
 *
 * Exit codes: 0 = the artifact reproduced the golden byte-for-byte in the
 * normalised view (plus an ok line); 1 = drift (up to 20 changed paths
 * named); 2 = usage/unreadable input (fail fast, never compare silence).
 */

require_once __DIR__ . '/golden-normalize.php';

if ($argc !== 5) {
    fwrite(STDERR, "usage: golden-compare <run.json> <golden.json> <temp-corpus-base> <golden-path-prefix>\n");
    exit(2);
}

[$run, $gold, $base, $pre] = [$argv[1], $argv[2], $argv[3], $argv[4]];

foreach ([$run, $gold] as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, "artifact-smoke: input not found: $file\n");
        exit(2);
    }
}

$r = json_decode((string)file_get_contents($run), true);
$g = json_decode((string)file_get_contents($gold), true);
if (!is_array($r) || !is_array($g)) {
    fwrite(STDERR, "artifact-smoke: unparseable JSON ($run vs $gold)\n");
    exit(1);
}

$r = phpdup_golden_normalize($r, rtrim($base, '/') . '/', $pre);

$diffs = [];
$cmp = function ($a, $b, string $path) use (&$cmp, &$diffs): void {
    if (is_array($a) && is_array($b)) {
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $cmp($a[$k] ?? ['__missing__' => true], $b[$k] ?? ['__missing__' => true], $path . '.' . $k);
        }
        return;
    }
    if ($a !== $b) {
        $diffs[] = $path;
    }
};
$cmp($r, $g, '');

if ($diffs !== []) {
    fwrite(STDERR, 'artifact-smoke: ' . basename($gold) . ' drifted at ' . count($diffs) . " path(s):\n  " . implode("\n  ", array_slice($diffs, 0, 20)) . "\n");
    exit(1);
}

$s = $r['summary'];
echo 'artifact-smoke ok: ' . basename($gold) . " reproduced exactly ({$s['files_scanned']} files, {$s['clusters']} clusters, {$s['duplicated_lines']} dup lines)\n";
