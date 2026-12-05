<?php
declare(strict_types=1);

namespace Phpdup\Testing;

/**
 * Pure markdown renderer for benchmark results.
 *
 * Inputs are simple arrays so the renderer is unit-testable without
 * spinning up the full bench pipeline. The bench harness
 * (`bench/run.php`) hydrates these arrays from real tool runs; the
 * tests under `tests/Unit/Testing/` construct synthetic inputs.
 */
final class BenchmarkResultsRenderer
{
    /**
     * Render the per-corpus, per-tool comparison table.
     *
     * The `error` cell names the poison reason (`exit-N`, `timeout-Ns`)
     * for a failed run and `—` for an ok run. A poisoned row carries no
     * measurements — the harness nulls wall/peak/clusters and skips the
     * output parse, so a crashed run can never show up as an OK row with
     * (garbage) metrics (once-S11, mirroring comparative.php's status
     * column).
     *
     * @param list<array{
     *     corpus: string,
     *     files: int|null,
     *     tool: string,
     *     wall_s: float|null,
     *     peak_mb: float|null,
     *     clusters: int|null,
     *     extra: array<string, mixed>,
     *     error?: string|null
     * }> $rows
     */
    public function renderRunMarkdown(array $rows, string $title = 'Comparative benchmark'): string
    {
        $out  = "# {$title}\n\n";
        $out .= 'Generated: ' . gmdate('Y-m-d H:i:s') . " UTC\n\n";
        if ($rows === []) {
            return $out . "_(no results)_\n";
        }
        // Group by corpus.
        $byCorpus = [];
        foreach ($rows as $r) {
            $byCorpus[$r['corpus']][] = $r;
        }
        foreach ($byCorpus as $corpus => $group) {
            $files = $group[0]['files'] ?? null;
            $out .= "## Corpus: `{$corpus}`";
            if ($files !== null) {
                $out .= " (" . $files . " PHP files)";
            }
            $out .= "\n\n";
            $out .= "| Tool | Error | Wall (s) | Peak RSS (MB) | Clusters | Notes |\n";
            $out .= "|------|-------|---------:|--------------:|---------:|-------|\n";
            foreach ($group as $r) {
                $extra = [];
                foreach ($r['extra'] as $k => $v) {
                    if ($v === null || $v === '' || is_array($v) || is_object($v)) {
                        continue;
                    }
                    $extra[] = "{$k}={$v}";
                }
                $note  = $extra === [] ? '—' : implode(', ', $extra);
                $error = $r['error'] ?? null;
                $out .= sprintf(
                    "| %s | %s | %s | %s | %s | %s |\n",
                    $this->escapeCell($r['tool']),
                    $error === null ? '—' : $this->escapeCell($error),
                    $this->fmt($r['wall_s'], '%.2f'),
                    $this->fmt($r['peak_mb'], '%.1f'),
                    $r['clusters'] === null ? '—' : (string)$r['clusters'],
                    $this->escapeCell($note),
                );
            }
            $out .= "\n";
        }
        return $out;
    }

    /**
     * Render the precision/recall table for the synthetic-corpus
     * detection-rate scoring.
     *
     * @param list<array{
     *     tool: string,
     *     precision: float,
     *     recall: float,
     *     f1: float,
     *     tp: int,
     *     fp: int,
     *     fn: int,
     *     reported: int,
     *     ground_truth: int
     * }> $scores
     */
    public function renderDetectionRateMarkdown(array $scores): string
    {
        // once-S48 (php-dup-finder-once-115): provenance tells the truth.
        // The corpus is planted by the bench/corpora.php planter (it never
        // came from FuzzCorpusGenerator — that generator renders one fixed
        // method shape and was retired from corpus duty), and scoring is
        // the family-granular containment-aware rule of
        // BenchmarkScoreCalculator — NOT a member-set Jaccard ratio, which
        // score() does not consult (its own docblock keeps the helper as a
        // public utility "not by this ratio").
        $out  = "# Detection-rate scoring\n\n";
        $out .= "Synthetic corpus planted by the `bench/corpora.php` planter — one "
              . "ground-truth cluster per planted clone family.\n";
        $out .= "Scoring is family-granular and containment-aware: a reported cluster is a "
              . "true positive when ≥ " . BenchmarkScoreCalculator::OVERLAP_FLOOR
              . " of its members are explainable by one family, and a family is detected when "
              . "one reported cluster tolerance-matches ≥ " . BenchmarkScoreCalculator::OVERLAP_FLOOR
              . " of its planted occurrences, one-to-one within ±"
              . BenchmarkScoreCalculator::LINE_TOLERANCE . " lines.\n\n";
        if ($scores === []) {
            return $out . "_(no scores; tool runs unavailable)_\n";
        }
        $out .= "| Tool | Precision | Recall | F1 | TP | FP | FN | Reported | Ground truth |\n";
        $out .= "|------|----------:|-------:|---:|---:|---:|---:|---------:|-------------:|\n";
        foreach ($scores as $s) {
            $out .= sprintf(
                "| %s | %.2f | %.2f | %.2f | %d | %d | %d | %d | %d |\n",
                $this->escapeCell($s['tool']),
                $s['precision'],
                $s['recall'],
                $s['f1'],
                $s['tp'],
                $s['fp'],
                $s['fn'],
                $s['reported'],
                $s['ground_truth'],
            );
        }
        return $out;
    }

    /**
     * Escape a value for safe use in a markdown table cell: a bare '|'
     * would split the row into extra columns, so it is emitted as '\|'.
     */
    private function escapeCell(string $value): string
    {
        return str_replace('|', '\\|', $value);
    }

    private function fmt(?float $v, string $fmt): string
    {
        return $v === null ? '—' : sprintf($fmt, $v);
    }
}
