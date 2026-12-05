<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Util\Json;
use Phpdup\Util\Version;

/**
 * GitLab SAST report (schema v15.x).
 *
 * Each duplicate block region becomes a `vulnerabilities[]` entry; cluster
 * impact maps onto the SAST severity buckets so high-impact duplicates are
 * surfaced at the top of GitLab's MR security widget.
 *
 * Schema: https://gitlab.com/gitlab-org/security-products/security-report-schemas
 */
final class GitLabSastReporter
{
    use WritesReportFile;

    public const SCHEMA_VERSION = '15.0.7';

    /**
     * gmdate() form of the 15.0.7 schema's `date_time` pattern
     * (`^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$`): naive UTC, seconds only —
     * no offset designator, no fraction (once-S02 / once-007).
     */
    private const DATE_TIME_FORMAT = 'Y-m-d\TH:i:s';

    public function writeTo(Report $report, string $file): void
    {
        $this->writeFile($file, Json::encode($this->build($report), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed> */
    public function build(Report $report): array
    {
        $scan = [
            'scanner' => [
                'id'      => 'phpdup',
                'name'    => 'phpdup',
                'version' => Version::STRING,
                'vendor'  => ['name' => 'php-dup-finder'],
                'url'     => 'https://github.com/detain/php-dup-finder',
            ],
            'analyzer' => [
                'id'      => 'phpdup',
                'name'    => 'phpdup',
                'version' => Version::STRING,
                'vendor'  => ['name' => 'php-dup-finder'],
            ],
            'type'      => 'sast',
            'status'    => 'success',
        ];

        // once-S02 (once-007 + once-008): the 15.0.7 schema marks
        // scan.start_time/end_time REQUIRED and its date_time pattern is
        // naive UTC at whole-second precision. The RFC3339 'Z' designator
        // and fractional tail once-S59 emitted made GitLab's validator drop
        // the whole report, and omitting the pair on a window-less Report
        // was a structural violation besides.
        //
        // With a measured window the pair is that window's endpoints, each
        // floor-ed to its own second (an instant never prints as a later
        // second than it is). Without one (library API, hand-built Report)
        // BOTH keys still emit, backed by ONE shared time() read: the
        // once-008 fallback convention — required keys present and
        // schema-shaped, with start == end instead of a fabricated span.
        $window = $report->scanWindow;
        if ($window === null) {
            $emitted = gmdate(self::DATE_TIME_FORMAT, time());
            $scan['start_time'] = $emitted;
            $scan['end_time']   = $emitted;
        } else {
            $scan['start_time'] = self::formatTimestamp($window->startedAt);
            $scan['end_time']   = self::formatTimestamp($window->endedAt);
        }

        return [
            'version'           => self::SCHEMA_VERSION,
            'scan'              => $scan,
            'vulnerabilities'   => $this->buildVulnerabilities($report),
        ];
    }

    /**
     * Epoch seconds (UTC, float) → the schema's `date_time` form: naive
     * UTC clock, whole seconds only. Sub-second detail is deliberately
     * lost — the 15.0.7 pattern admits neither a fraction nor an offset
     * designator (once-007), and the floor keeps every instant inside its
     * own second.
     */
    private static function formatTimestamp(float $epoch): string
    {
        return gmdate(self::DATE_TIME_FORMAT, (int) floor($epoch));
    }

    /** @return list<array<string, mixed>> */
    private function buildVulnerabilities(Report $report): array
    {
        $out = [];
        foreach ($report->clusters as $cluster) {
            foreach ($cluster->members as $member) {
                $out[] = $this->vulnFor($cluster, $member);
            }
        }
        return $out;
    }

    /**
     * One vulnerability entry per member.
     *
     * once-064 (S58) / once-S76 (once-149): the DISPLAY text legs route
     * through the shared CsvReporter::defuseFormula venue — GitLab renders
     * them in a widget and exports them to CSV, so message (cluster-id leg)
     * and description (signature leg) carry the same treatment
     * Diff/RefactorPatch metadata rows got in output-S22.
     *
     * The IDENTITY legs stay byte-faithful raw: `location.file` is the SAST
     * fingerprint arm (GitLab derives an issue's cross-run match key from
     * it), and the top-level `id` pair plus the identifiers[] values are its
     * dedup keys. Defusing a path that leads with `=`/`+`/`-`/`@` prepends a
     * `'`, which both re-keys the finding and points it at a file that does
     * not exist in the repo — silently breaking issue matching, a structural
     * corruption not a display one (the raw-hunk carve-out in the shared
     * defuser's own scope law). So location.file is emitted raw.
     *
     * @return array<string, mixed>
     */
    private function vulnFor(Cluster $cluster, Block $member): array
    {
        return [
            'id'       => sprintf('%s::%s', $cluster->id, $member->id),
            'category' => 'sast',
            'name'     => 'Duplicated logic',
            'message'  => sprintf(
                'Block is part of cluster %s (%d members, similarity %.2f).',
                CsvReporter::defuseFormula($cluster->id), count($cluster->members), $cluster->similarity,
            ),
            'description' => trim(sprintf(
                "phpdup found %d structurally-similar blocks. Consider extracting a shared abstraction:\n\n%s",
                count($cluster->members),
                CsvReporter::defuseFormula((string)$cluster->signature),
            )),
            'severity'   => Severity::forImpact($cluster->impact),
            'confidence' => $cluster->exact ? 'High' : Severity::forScore($cluster->confidence),
            'scanner' => [
                'id'   => 'phpdup',
                'name' => 'phpdup',
            ],
            'location' => [
                'file'       => $member->file,
                'start_line' => $member->range->start,
                'end_line'   => $member->range->end,
            ],
            'identifiers' => [
                [
                    'type'  => 'phpdup_cluster',
                    'name'  => 'phpdup cluster ' . $cluster->id,
                    'value' => $cluster->id,
                    'url'   => 'https://github.com/detain/php-dup-finder',
                ],
                [
                    'type'  => 'phpdup_structural_hash',
                    'name'  => 'phpdup structural hash',
                    'value' => $member->structuralHash,
                ],
            ],
        ];
    }

}
