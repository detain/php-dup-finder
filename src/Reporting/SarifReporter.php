<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Util\Json;
use Phpdup\Util\Num;
use Phpdup\Util\Version;

/**
 * SARIF 2.1.0 output for GitHub / GitLab PR annotations.
 *
 * Each duplicate block in a cluster is emitted as a separate `result`
 * sharing a `partialFingerprints.clusterId`, so consumers can group them.
 * The cluster's suggested signature lives in `properties.suggestedSignature`.
 *
 * Schema: https://docs.oasis-open.org/sarif/sarif/v2.1.0/os/sarif-v2.1.0-os.html
 */
final class SarifReporter
{
    use WritesReportFile;

    /**
     * Canonical schema location: the versioned errata01 JSON Schema on the
     * OASIS publishing site — byte-identical to the `id` field the schema
     * document declares for itself. The historical raw.githubusercontent
     * oasis-tcs mirror 404s on both master and main branch shapes, breaking
     * consumers that resolve $schema (php-dup-finder-once-058).
     */
    public const SCHEMA  = 'https://docs.oasis-open.org/sarif/sarif/v2.1.0/errata01/os/schemas/sarif-schema-2.1.0.json';
    public const VERSION = '2.1.0';

    public function writeTo(Report $report, string $file): void
    {
        $this->writeFile($file, Json::encode($this->build($report), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed> */
    public function build(Report $report): array
    {
        return [
            '$schema' => self::SCHEMA,
            'version' => self::VERSION,
            'runs'    => [
                [
                    'tool' => [
                        'driver' => [
                            'name'           => 'phpdup',
                            'informationUri' => 'https://github.com/detain/php-dup-finder',
                            'version'        => Version::STRING,
                            'rules'          => [
                                [
                                    'id'   => 'phpdup/duplicate-logic',
                                    'name' => 'DuplicateLogic',
                                    'shortDescription' => [
                                        'text' => 'Block of code is structurally similar to one or more other blocks.',
                                    ],
                                    'fullDescription' => [
                                        'text' => 'phpdup detected near- or exact-duplicate logic. Consider extracting a shared abstraction.',
                                    ],
                                    'helpUri'              => 'https://github.com/detain/php-dup-finder',
                                    'defaultConfiguration' => ['level' => Severity::sarifRuleDefaultLevel()],
                                ],
                            ],
                        ],
                    ],
                    'results' => $this->buildResults($report),
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function buildResults(Report $report): array
    {
        $results = [];
        foreach ($report->clusters as $cluster) {
            foreach ($cluster->members as $member) {
                $results[] = $this->resultFor($cluster, $member);
            }
        }
        return $results;
    }

    private function countOptionalSegments(Cluster $cluster): int
    {
        $n = 0;
        foreach ($cluster->holes as $h) {
            if ($h->kind === 'optional_block') {
                $n++;
            }
        }
        return $n;
    }

    /** @return array<string, mixed> */
    private function resultFor(Cluster $cluster, Block $member): array
    {
        return [
            'ruleId'  => 'phpdup/duplicate-logic',
            'level'   => Severity::sarifLevel($cluster->exact),
            'message' => [
                'text' => sprintf(
                    'Cluster %s — %d members, similarity %.2f, impact %d. Suggested abstraction: %s',
                    $cluster->id,
                    count($cluster->members),
                    $cluster->similarity,
                    $cluster->impact,
                    str_replace("\n", ' ', (string)$cluster->signature),
                ),
            ],
            'locations' => [
                [
                    'physicalLocation' => [
                        'artifactLocation' => ['uri' => self::encodeUri($member->file)],
                        'region' => [
                            'startLine' => $member->range->start,
                            'endLine'   => $member->range->end,
                        ],
                    ],
                ],
            ],
            'partialFingerprints' => [
                'clusterId'      => $cluster->id,
                'structuralHash' => $member->structuralHash,
            ],
            'properties' => array_filter([
                'kind'               => $member->kind,
                'clusterKind'        => $cluster->members[0]->kind ?? null,
                'similarity'         => Num::json($cluster->similarity), // whole floats render int bytes (8.3/8.4/8.5-invariant)
                'exact'              => $cluster->exact,
                'impact'             => $cluster->impact,
                'memberCount'        => count($cluster->members),
                'patternTags'        => $cluster->patternTags,
                'suggestedSignature' => (string)$cluster->signature,
                // Type-3 / optional-segment metadata so PR-annotation tooling
                // can flag these clusters distinctly from "exact + variables".
                'optionalSegmentCount' => $this->countOptionalSegments($cluster),
                'hasOptionalSegments'  => in_array('optional-segments', $cluster->patternTags, true),
            ], static fn($v) => $v !== null),
        ];
    }

    /**
     * Render a filesystem path as a valid SARIF `artifactLocation.uri`
     * (php-dup-finder-output-024).
     *
     * SARIF 2.1.0 requires every uri to be a valid URI reference; a raw path
     * containing a space, '#' or '?' (fragment/query delimiters), a non-ASCII
     * segment, or a Windows backslash is not one, and strict consumers
     * mis-decode or drop the location. The path is split on runs of either
     * separator, each segment is percent-encoded in isolation (rawurlencode,
     * RFC 3986), and the parts rejoin on '/' — so separators normalize,
     * none survive raw, and reserved bytes inside a segment (including the
     * ':' of a Windows drive letter, which would otherwise false-split as a
     * scheme) encode to their percent form. Plain ASCII paths come out
     * byte-identical to the historical raw emit.
     *
     * DELIBERATELY UNTOUCHED: the relative-to-scan-root path form and the
     * `uriBaseId` / `originalUriBaseIds` convention. The finding defers that
     * standards question, so this sink only makes the existing path a valid
     * URI reference — a future reviewer must NOT "finish" the base-path
     * debate here; it needs its own ruling and step.
     */
    private static function encodeUri(string $path): string
    {
        $segments = preg_split('#[/\\\\]+#', $path) ?: [$path];

        return implode('/', array_map('rawurlencode', $segments));
    }
}
