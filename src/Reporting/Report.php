<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;

/**
 * In-memory analysis result. Reporters consume this; nothing else
 * should hold a reference to clusters past this point.
 *
 * The trailing file-accounting counters (0.6) are nullable on purpose:
 * producers that predate per-bucket tracking (library API, server
 * workers) pass nothing and report `null` = "not tracked", which is
 * distinct from a tracked zero. ReportStage threads the real numbers.
 */
final class Report
{
    /**
     * @param list<Cluster> $clusters
     * @param list<array<string, mixed>> $declaredTwins
     * @param list<array<string, mixed>> $baselineAppendix Item 4.4: accepted/unresolved/resurfaced rows (empty = no decisions).
     * @param list<string> $scanNotes
     * @param list<array{file:string,message:string}> $parseFailures
     * @param null|array<string, mixed> $vendoredDuplicates Item 5.2 (W2b): the demoted 'vendored duplicates' section (null = scope unarmed, key never opens).
     * @param null|array<string, mixed> $rollups
     * @param null|array<string, mixed> $themes Item 6.4 (THEME): demand-armed `summary.themes` payload (null = pass never ran).
     * @param null|array<string, int> $scopeCounts Item 5.1: armed scope_labels ladder census over the reported clusters (null = scope_labels unarmed, summary.scope_counts never opens).
     */
    public function __construct(
        public readonly int $files,
        public readonly int $blocks,
        public readonly int $parseErrors,
        public readonly array $clusters,
        public readonly Config $config,
        public readonly ?int $reusedFiles = null,
        public readonly ?int $processedFiles = null,
        public readonly ?int $skippedFiles = null,
        // Item 4.3: declared-twin claim-vs-reality rows
        // (DeclaredTwinAnalyzer::analyze()); trailing default = "feature
        // not run" for library/worker producers, so the §5f rule that
        // payload lists ride trailing params holds zero-cost.
        public readonly array $declaredTwins = [],
        // once-S59: wall-clock scan window from pipeline metadata
        // (PipelineState::$runStartedAt → report-build instant, stamped by
        // ReportStage). Null = "this producer never measured a run" (library
        // API, server workers, hand-built reports); timestamp-emitting
        // reporters then omit their fields honestly rather than fabricating
        // a build-time clock read. Not part of the JSON payload shape.
        public readonly ?ScanWindow $scanWindow = null,
        // once-S37 fix-1 (r1-granted carrier threading): the run's scan-signal
        // channels ride the Report as trailing params — §5f, payload lists
        // ride trailing params. Defaults keep every legacy producer honest
        // (library API, server workers at AnalysisWorker): empty lists mean
        // "this producer did not track them", clustersReplayed null means
        // "unknown", never a fabricated zero or false. ReportStage threads
        // the real PipelineState values. The JSON emit of
        // summary.scan_notes[] / summary.parse_failures[] /
        // summary.clusters_replayed (plan §37 acceptance) is a schema-1.8
        // event: it landed in the same commit that moved SCHEMA_VERSION
        // 1.7→1.8 (the E2 emit), and from that window on the carriers are
        // read by the reporter and the payload is 1.8. The skipNotes
        // channel contract is reused by once-S41/S66/S71.
        public readonly array $scanNotes = [],
        public readonly array $parseFailures = [],
        public readonly ?bool $clustersReplayed = null,
        // Item 0.6 (oversized leg): the mass the max_block_size ceiling
        // gave up on during this run's FRESH extractions — fully dropped
        // parents counted once, plus one per statement a salvaged parent's
        // window packing silently dropped (E2 r1 MINOR-1). null =
        // "this producer does not track the bucket" (legacy library/
        // worker/hand-built reports), a tracked zero is 0 — the same
        // honesty law as reusedFiles/skippedFiles above.
        public readonly ?int $oversizedBlocks = null,
        // once-S70 design, EMITTED at schema 1.8: the master-side ML pair
        // client's end-of-run connection status (see
        // PipelineState::$mlConnectionStatus for the four values and the
        // fork-zone semantics boundary). null = producer never wired one.
        public readonly ?string $mlStatus = null,
        // Item 4.4 APPLY half (§5f trailing-param law): the baseline
        // appendix — findings ACCEPTED as kept duplication, suppressed
        // from $clusters with acknowledgement. Each row is the
        // BaselineFilter shape (finding_id, status, source, resurfaced,
        // provenance). Empty list = no decisions touched this run; the
        // CLI trailer and HTML appendix render only when rows exist, so
        // the default report is byte-unchanged. The JSON emit never
        // consumed this property — JsonReporter carries no baseline rows;
        // the CLI trailer, HTML appendix and audit digest read it.
        public readonly array $baselineAppendix = [],
        // Item 3.1 ingestion (MINE-D): the run's idiom-subtree census —
        // the SubtreeCensus the armed PreprocessStage ingests through the
        // SequenceIndex attach point, handed over at the state→Report
        // seam like the once-S37/S70/E2 carriers before it (§5f trailing-
        // param law). Null = "no census was taken" (unarmed demand, or a
        // producer that never ran the armed stage — library API, server
        // workers, hand-built reports); JsonReporter emits the conditional
        // `summary.idiom_census` block ONLY when this is non-null, so the
        // default payload stays byte-identical and the goldens hold. The
        // census object is the substrate's own accumulator — the reporter
        // reads its deterministic views (rows()/maximalRows()/hashCount()/
        // sitesTotal()), never its internals.
        public readonly ?\Phpdup\Census\SubtreeCensus $idiomCensus = null,
        // Item 4.2 (git-history correlation): the per-cluster blame/log
        // sidecar ReportStage computes when `history` is armed — handed
        // over at the state→Report seam like the §5f carriers before it
        // (trailing-param law). Null = "no correlation was asked for"
        // (default posture, or any producer that never ran the armed leg);
        // JsonReporter emits the conditional `summary.cluster_history`
        // block ONLY when this is non-null, so the default payload stays
        // byte-identical and the goldens hold (§8.4: opt-in zero churn).
        public readonly ?\Phpdup\Git\ClusterHistory $clusterHistory = null,
        // Item 5.2 (W2b, vendored third-party awareness): the demoted
        // 'vendored duplicates' section ReportStage computes when the
        // scope filter is armed (see {@see VendoredSection::split()} for
        // the row shape and the doc law behind every field). Same
        // trailing-param law as the carriers above: null = the section
        // was never asked for (scope unarmed = every default run), a
        // zero-shaped array = armed over a vendored-free corpus.
        // JsonReporter emits the conditional `summary.vendored_duplicates`
        // block ONLY when non-null — no default payload moves, no
        // SCHEMA_VERSION event (demand-armed conditional key, MINE-D §4).
        public readonly ?array $vendoredDuplicates = null,
        // Item 3.5 (MINE-E): the CallSequenceCensus the armed
        // PreprocessStage ingests through the same SequenceIndex attach
        // point (§5f trailing-param law). Null = no 'calls' census was
        // taken; JsonReporter then omits summary.call_sequences and the
        // default payload stays byte-identical (goldens hold). Rows are
        // read through maximalRows()/windowCount()/sitesTotal() only.
        public readonly ?\Phpdup\Census\CallSequenceCensus $callSequences = null,
        // Item 3.3 (MINE-E): the LiteralCensus, same posture —
        // summary.literal_census is a conditional armed-only key riding
        // the current schema (MINE-D r1 §4 ruling: opt-in keys move no
        // SCHEMA_VERSION bit as long as the armed shape is declared in
        // JsonSchemaSpec and OFF bytes never change).
        public readonly ?\Phpdup\Census\LiteralCensus $literalCensus = null,
        // Item 2.2 (ROLLUP): the corpus-awareness rollups (see
        // {@see RollupAnalyzer::analyze()} for the shape and the f08
        // design law behind every field). EMITTED at schema 1.8 as the
        // demand-armed conditional key `summary.rollups` — JsonReporter
        // opens the block ONLY when this is non-null (armed shape
        // declared by summaryShape(rollups: true)/rollupBlockShape();
        // no SCHEMA_VERSION event, the MINE-D §4 carve-out), so unarmed
        // payloads stay byte-identical and the goldens hold. Recomputed
        // at report time — nothing here is persisted, so no cache key
        // moves and no Block field is added. null = the producer never
        // ran the pass (legacy library/server/hand-built reports),
        // distinct from an empty corpus that was measured — same
        // tracked-not-fabricated law as the counters above.
        public readonly ?array $rollups = null,
        // Item 6.4 (THEME): the finding-theme roll-up (see
        // {@see ThemeAnalyzer::analyze()} for the shape and the design
        // law). EMITTED at schema 1.8 as the demand-armed conditional
        // key `summary.themes` — JsonReporter opens the block ONLY when
        // this is non-null (armed shape declared by
        // summaryShape(themes: true)/themeBlockShape(); no
        // SCHEMA_VERSION event, the MINE-D §4 carve-out), so unarmed
        // payloads stay byte-identical and the goldens hold. Recomputed
        // at report time over the REPORTED findings plus the armed call
        // census — nothing persists, so no cache key moves and no Block
        // field is added. null = the producer never ran the pass
        // (legacy library/server/hand-built reports), distinct from a
        // findings-free run that was measured and returned zero-shaped
        // — same tracked-not-fabricated law as $rollups above.
        public readonly ?array $themes = null,
        // Item 5.1 (scope-counts leg): the ladder counts over the REPORTED
        // cluster set — {'intra-file'=>n, 'intra-package'=>n,
        // 'cross-package'=>n, 'cross-repo'=>n} in ladder order, computed by
        // ReportStage via ClusterScope::counts() ONLY when scope_labels is
        // armed (§5f trailing-param law). null = the producer never ran the
        // pass (every default run, legacy library/server/hand-built
        // reports), distinct from a measured all-zero census of an empty
        // reported set — same tracked-not-fabricated law as the carriers
        // above. JsonReporter emits the conditional `summary.scope_counts`
        // key ONLY when non-null: no default payload moves, no
        // SCHEMA_VERSION event (demand-armed conditional key, MINE-D §4,
        // the idiom_census/vendored_duplicates family).
        public readonly ?array $scopeCounts = null,
        // E-25 (once-058): the scanned-LINES denominator for the summary's
        // unconditional `total_lines` key — committed by ScanningStage over
        // its deduped survivors (see PipelineState::$scannedLines). null on
        // producers that never committed a completed scan — cancelled runs,
        // whose partial walk must not masquerade as a full denominator —
        // and on hand-built library/serve Reports (the Phpdup facade,
        // Application::buildServeReport, worker surfaces) that leave the
        // carrier UNTHREADED per the once-S37 staged-carrier family: the
        // state may hold a measured figure, the producer declines to vouch
        // for it at its own seam (wiring those venues is named follow-up,
        // not this key's silence — same posture as clusters_replayed/
        // parse_failures there). Pipeline report sites — ReportStage for
        // the CLI, the golden harness — thread the int; 0 is a measured
        // empty corpus. Unlike the conditional-key family, this carrier
        // crosses the seam on EVERY CLI/golden run — the key emits
        // unconditionally, so the ride is a SCHEMA_VERSION event (1.10),
        // the §5f trailing-param seam only keeping legacy hand-built
        // producers honestly untracked.
        public readonly ?int $scannedLines = null,
    ) {
    }

    public function totalDuplicatedLines(): int
    {
        $sum = 0;
        foreach ($this->clusters as $c) {
            $sum += $c->totalLines();
        }
        return $sum;
    }
}
