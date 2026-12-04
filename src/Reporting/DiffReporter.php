<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\HoleCoverage;
use Phpdup\Util\ControlText;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;

/**
 * Per-cluster unified diffs showing how members differ from the cluster's
 * canonical template ({@see HoleCoverage::canonicalTemplate()} — the medoid
 * when recorded, else member[0]).
 *
 * Helps reviewers see the duplication at a glance, then judge whether the
 * suggested abstraction (shown at the top of each diff as a comment header)
 * actually captures the variation.
 *
 * output-038: source bytes are read through the per-run
 * {@see SourceTextStore} (single read path, mtime/size revalidation,
 * symlink confinement), and an unfetchable member is stated as an
 * explicit "# source not read (reason)" metadata row — the old
 * `<source unavailable: …>` / `<unreadable: …>` strings are gone, they
 * used to ride INSIDE the diff payload as fabricated hunk bytes (and
 * leak into the JSON evidence surface that shares this reader).
 *
 * output-S54 (once-040/output-024): the write leg is fail-loud — directory
 * creation and every .diff/patch write route through WritesReportFile, so
 * a refused disk raises ReportWriteException before any success line.
 *
 * output-S55 (php-dup-finder-output-023): scaffold convergence. The class
 * now carries the house entrypoint writeTo(Report, string) and the pure
 * multi-file seam build(Report): array<string,string> (filename => content)
 * for its per-cluster .diff surface; writeDir() remains as the BC alias the
 * existing callers use, delegating to writeTo(). writePatch() keeps its own
 * single-file surface (a concatenation, not a directory of artifacts — its
 * per-cluster bytes come from the same private builder). Output bytes are
 * unchanged; the finding's defect was shape, not behavior.
 *
 * output-020 (S10): the build() map no longer drops collided keys. Two
 * distinct cluster ids can project onto ONE filename under Slug::safe
 * (`a_c` vs `a.c`), and the old last-write-wins key assignment silently
 * lost the earlier cluster's diff. {@see self::disambiguateSlugs()} now
 * gives every emitted cluster its own artifact — first of a collided
 * group keeps the plain name, later ones take deterministic `-2`/`-3`
 * suffixes — while uncollided runs (every golden, every real FindingId)
 * stay byte-identical.
 */
final class DiffReporter
{
    use WritesReportFile;

    public function __construct(private readonly ?SourceTextStore $sourceText = null) {}

    /**
     * House-rule entrypoint (output-S55): write the per-cluster .diff files
     * exactly as {@see build()} renders them, through the fail-loud venue.
     */
    public function writeTo(Report $report, string $dir): void
    {
        // output-011: a newline-bearing scanned path would forge standalone
        // `--- /dev/null` / `+++ b/…` / `@@ … @@` lines inside every .diff
        // written below. The whole surface refuses BEFORE anything is
        // created (ScriptKindApplyRefusal posture — a partial artifact set
        // masquerading as the complete one is the misfeed class).
        $this->requireStreamSafe($report);

        $this->ensureDirectory($dir);
        foreach ($this->build($report) as $name => $contents) {
            $this->writeFile($dir . DIRECTORY_SEPARATOR . $name, $contents);
        }
    }

    /**
     * Pure seam for the per-cluster file surface (output-S55, the sanctioned
     * multi-file shape of the reporting-pattern rule): the single-string
     * build() of the AGENTS.md exemplar generalizes to a map keyed by
     * artifact name; the writer composes it through the same venue.
     * Nothing is written here — cluster order is insertion order.
     *
     * @return array<string,string> '<safe cluster id>.diff' => unified diff text
     */
    public function build(Report $report): array
    {
        $store = $this->sourceText ?? new SourceTextStore($report->config->paths);
        $emitted = [];
        foreach ($report->clusters as $cluster) {
            if (count($cluster->members) < 2) {
                continue;
            }
            $emitted[] = $cluster;
        }
        // output-020 (S10): collision is adjudicated on the FINAL key
        // (slug + extension) among clusters that actually emit — the map
        // keys are pairwise distinct by construction, so a later cluster
        // can never silently overwrite an earlier one's entry.
        $slugs = self::disambiguateSlugs(
            array_map(static fn (Cluster $cluster): string => Slug::safe($cluster->id), $emitted),
            '.diff',
        );
        $files = [];
        foreach ($emitted as $i => $cluster) {
            $files[$slugs[$i] . '.diff'] = $this->buildClusterDiff($cluster, $store);
        }
        return $files;
    }

    /**
     * output-020 (S10): deterministic disambiguation of collided artifact
     * names. Slug::safe is many-to-one by construction — distinct ids
     * `a_c` and `a.c` project onto ONE filename — so two clusters can
     * claim the same key, and one name cannot serve two clusters.
     * ApplyExtractor's backupPlan refuses its write window on exactly
     * this collision class; the map surface disambiguates instead,
     * because dropping the whole diff set over one collided pair would
     * mirror the silent loss this fix exists to end.
     *
     * The first cluster of a collided group (report/insertion order)
     * keeps the plain name; each later one moves to `-2`, `-3`, …
     * inserted before the extension, skipping past every name another
     * cluster owns — the plain names of later collided groups included,
     * so a generated suffix can never steal a home. Runs without an
     * actual clash pass through byte-identically: the suffix is evidence
     * of a collision, never routine decoration.
     *
     * @param list<string> $slugs Slug::safe projections in cluster order
     * @param string $extension the exact artifact suffix ('.diff' here) —
     *                          clashes are adjudicated on the full key
     * @return list<string> final slugs, same order, pairwise distinct keys
     */
    private static function disambiguateSlugs(array $slugs, string $extension): array
    {
        $counts = array_count_values(array_map(
            static fn (string $slug): string => $slug . $extension,
            $slugs,
        ));
        // Every plain key belongs to the cluster that first minted it;
        // a generated suffix must never land on one.
        $claimed = array_fill_keys(array_keys($counts), true);
        $final = [];
        $next = [];
        foreach ($slugs as $slug) {
            $key = $slug . $extension;
            if ($counts[$key] === 1) {
                $final[] = $slug;
                continue;
            }
            if (!isset($next[$slug])) {
                $final[] = $slug;
                $next[$slug] = 2;
                continue;
            }
            $n = $next[$slug];
            $candidate = $slug . '-' . $n . $extension;
            while (isset($claimed[$candidate])) {
                $n++;
                $candidate = $slug . '-' . $n . $extension;
            }
            $claimed[$candidate] = true;
            $next[$slug] = $n + 1;
            $final[] = $slug . '-' . $n;
        }
        return $final;
    }

    /**
     * BC alias for the pre-convergence entrypoint name (ReportStage and the
     * committed DiffReporter pins still call it): identical surface, one
     * delegation to the house-rule {@see writeTo()} — refusal-first law and
     * per-file bytes unchanged.
     */
    public function writeDir(Report $report, string $dir): void
    {
        $this->writeTo($report, $dir);
    }

    public function writePatch(Report $report, string $file): void
    {
        // output-011: same boundary law as writeDir — refuse the whole
        // stream before the parent directory is even created.
        $this->requireStreamSafe($report);

        $this->ensureDirectory(dirname($file));
        $store = $this->sourceText ?? new SourceTextStore($report->config->paths);
        $parts = [];
        foreach ($report->clusters as $cluster) {
            if (count($cluster->members) < 2) {
                continue;
            }
            $parts[] = $this->buildClusterDiff($cluster, $store);
        }
        $this->writeFile($file, implode("\n", $parts));
    }

    private function buildClusterDiff(Cluster $cluster, SourceTextStore $store): string
    {
        // Item 5.4: the anchor is the canonical template — the cluster's
        // medoid center when one was recorded, else members[0]. (The medoid
        // is the cluster's representative; AntiUnifier's own seed may differ
        // — seed identity is deliberately not persisted.) Diffing against
        // the representative is what makes the "suggested abstraction"
        // header honest.
        $base       = HoleCoverage::canonicalTemplate($cluster) ?? $cluster->members[0];
        $baseSource = self::sourceOf($base, $store);
        $differ     = new Differ(new UnifiedDiffOutputBuilder("--- a/{$base->file}\n+++ b/{$base->file}\n", false));

        // output-035 (S6): the comment-header rows below are metadata — they
        // carry cluster name, signature text and member paths. Those values
        // pass through CsvReporter::defuseFormula. The unified-diff payload
        // itself (`--- a/`/`+++ b/` pair fed to the Differ, and every hunk
        // byte it renders) is parser-consumed structure and stays raw —
        // defusing it would corrupt the diff.
        $header = "# phpdup cluster " . CsvReporter::defuseFormula($cluster->id) . "\n"
                . sprintf("#   members: %d, similarity: %.2f, impact: %d\n", count($cluster->members), $cluster->similarity, $cluster->impact)
                . "#\n# Suggested abstraction:\n"
                . $this->indent(CsvReporter::defuseFormula((string)$cluster->signature), '#   ')
                . "\n#\n# Anchor ("
                . ($cluster->medoidId !== null && $base->id === $cluster->medoidId ? 'medoid' : 'members[0] fallback')
                . "): " . CsvReporter::defuseFormula($base->file) . ":{$base->range->start}-{$base->range->end}\n";

        // output-038: an unfetchable anchor is now an explicit posture row
        // rather than fabricated hunk bytes — with the base unreadable there
        // is no "before" side, so every member diff is replaced by a
        // statement of what could not be read, and the stream stays parseable.
        if ($baseSource === null) {
            return $header . "#   " . SourceTextStore::UNFETCHED
                 . ' (' . $this->reasonOf($store, $base) . ")\n";
        }
        $header .= "\n";

        $diffs = [];
        foreach ($cluster->members as $i => $other) {
            if ($other === $base) {
                continue;
            }
            $otherSource = self::sourceOf($other, $store);
            if ($otherSource === null) {
                $diffs[] = sprintf(
                    "## member[%d]: %s:%d-%d\n#   %s (%s)\n",
                    $i,
                    CsvReporter::defuseFormula($other->file),
                    $other->range->start,
                    $other->range->end,
                    SourceTextStore::UNFETCHED,
                    $this->reasonOf($store, $other),
                );
                continue;
            }
            $diff    = $differ->diff($baseSource, $otherSource);
            $diffs[] = sprintf(
                "## member[%d]: %s:%d-%d\n%s",
                $i, CsvReporter::defuseFormula($other->file), $other->range->start, $other->range->end, $diff,
            );
        }

        return $header . implode("\n", $diffs);
    }

    /**
     * Read a block's source lines verbatim, or null when the store refused
     * the read (missing, unreadable, or out-of-root via a planted symlink).
     * The shared per-run store keeps one read path for every report surface
     * (output-038): the JSON reporter's evidence keys render the exact same
     * bytes this diff does — and the same honest "not read" posture.
     */
    public static function sourceOf(Block $block, ?SourceTextStore $store = null): ?string
    {
        $lines = ($store ?? new SourceTextStore())->lines($block->file);
        if ($lines === null) {
            return null;
        }
        $start = max(0, $block->range->start - 1);
        $end   = min(count($lines), $block->range->end);
        return implode("\n", array_slice($lines, $start, $end - $start)) . "\n";
    }

    private function reasonOf(SourceTextStore $store, Block $block): string
    {
        return $store->reason($block->file) ?? 'unavailable';
    }

    /**
     * Boundary guard (output-011): every member file path is about to be
     * embedded raw in a diff header (`--- a/{file}` / `+++ b/{file}`) and in
     * the `## member[i]: {file}:{range}` anchors. Control bytes there are not
     * cosmetic — they forge whole stream lines. Reject the report with a
     * named diagnostic instead of emitting a patch a maintainer cannot
     * distinguish from an attacker's.
     */
    private function requireStreamSafe(Report $report): void
    {
        foreach ($report->clusters as $cluster) {
            foreach ($cluster->members as $member) {
                ControlText::reject($member->file, 'DiffReporter', 'member file path');
            }
        }
    }

    private function indent(string $text, string $prefix): string
    {
        return implode("\n", array_map(static fn(string $l) => $prefix . $l, explode("\n", trim($text, "\n"))));
    }
}
