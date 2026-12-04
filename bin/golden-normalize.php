<?php
declare(strict_types=1);

/**
 * Golden path-normalization — the single home of this logic (once-S194).
 *
 * Before this file the same normalisation existed twice and was a known
 * drift pair (php-dup-finder-once-219): the private normalize() in
 * tests/Golden/GoldenTest.php and the compare heredoc in
 * .github/workflows/ci.yml. Both consumers now call this one function:
 *
 *   - tests/Golden/GoldenTest.php — normalises the freshly built payload
 *     before the diff against tests/Golden/<name>.json
 *     ($base = repo root with trailing slash, $prefix = '').
 *   - bin/golden-compare.php — normalises the built artifact's JSON run
 *     output before the diff against the same snapshots
 *     ($base = the /tmp corpus copy, $prefix = 'tests/Fixtures/<name>/');
 *     that is the CI artifact-smoke leg, so ci.yml carries no copy.
 *
 * The contract (verbatim from the two superseded implementations):
 *   - top-level config.paths is dropped — the snapshot filename already
 *     identifies the fixture, and the value is an absolute checkout path.
 *   - every path carrier that comes as an absolute under $base is
 *     rewritten to $prefix + the remainder: cluster member 'file', and
 *     the evidence tail 'template' / 'evidence_diff' — their 'file' and
 *     the absolute inside their 'diff' headers (--- / +++, item 5.4).
 *   - with an empty $base no path rewrite happens at all: a vacuous base
 *     would otherwise prefix every absolute path, so only the
 *     config.paths drop stands (the GoldenTest $base !== '' guard).
 *
 * There are no timing fields to strip: the JSON payload carries no
 * wall-clock (disk-verified against the committed goldens), which is the
 * once-220 correction to the GoldenTest class docblock — determinism is
 * a property of the payload, not something this function hides.
 *
 * @param array<string,mixed> $payload
 * @param string $base absolute prefix to strip ('' disables path rewrites)
 * @param string $prefix replacement the snapshot uses for the stripped part
 * @return array<string,mixed>
 */
function phpdup_golden_normalize(array $payload, string $base, string $prefix): array
{
    unset($payload['config']['paths']);

    if ($base === '') {
        return $payload;
    }
    if (!isset($payload['clusters']) || !is_array($payload['clusters'])) {
        return $payload;
    }

    // One carrier rule, applied to every node that holds a 'file'
    // (cluster members, then the item 5.4 evidence tail nodes).
    $rebaseFile = static function (array $node) use ($base, $prefix): array {
        if (isset($node['file']) && is_string($node['file']) && str_starts_with($node['file'], $base)) {
            $node['file'] = $prefix . substr($node['file'], strlen($base));
        }
        return $node;
    };

    foreach ($payload['clusters'] as &$cluster) {
        if (!is_array($cluster)) {
            continue;
        }
        if (isset($cluster['members']) && is_array($cluster['members'])) {
            foreach ($cluster['members'] as &$member) {
                if (is_array($member)) {
                    $member = $rebaseFile($member);
                }
            }
            unset($member);
        }
        foreach (['template', 'evidence_diff'] as $key) {
            if (!isset($cluster[$key]) || !is_array($cluster[$key])) {
                continue;
            }
            $tail = $rebaseFile($cluster[$key]);
            if (isset($tail['diff']) && is_string($tail['diff'])) {
                $tail['diff'] = str_replace($base, $prefix, $tail['diff']);
            }
            $cluster[$key] = $tail;
        }
    }
    unset($cluster);

    return $payload;
}
