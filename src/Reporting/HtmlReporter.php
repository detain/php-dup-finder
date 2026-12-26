<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Clustering\Cluster;
use Phpdup\Refactor\Hole;
use Phpdup\Util\ControlText;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\StrictUnifiedDiffOutputBuilder;

/**
 * Static-site HTML report. One index page listing clusters by impact;
 * one detail page per cluster with member source side-by-side, holes
 * highlighted, suggested signature, pattern tags, and a sebastian/diff
 * pairwise diff.
 *
 * Index is interactive — column-sort via data-* attributes + a search
 * filter + a copy-signature clipboard button — but the JS is all
 * inlined and there's no build step. Pure PHP templates.
 *
 * output-038: member source arrives through the shared per-run
 * {@see SourceTextStore} — one read per file per run, symlink-confinement
 * refusals included. A member whose source could not be read renders an
 * explicit "Source not read: reason" badge (once-102 restyled the bracketed
 * token into human voice), never an empty cell that reads like a real
 * (empty) source, and the pairwise diff section states the same posture
 * instead of diffing placeholder bytes.
 *
 * output-041: two throughput arms, rendering unchanged.
 * - Cluster pages are batched into name => html groups flushed together
 *   ({@see DEFAULT_WRITE_BATCH}); batch size 1 reproduces the old
 *   per-page streaming writer byte for byte.
 * - One {@see Differ} serves every diff section of a run instead of a
 *   fresh instance per cluster page ({@see differBuilds()} is the seam).
 *
 * output-053: the highlighter is lexer-driven — {@see highlightPhp()}
 * classifies raw-fragment tokens from PHP's own tokenizer (strings and
 * comments are atomic by the engine's definition, every comment style is
 * recognised, the CSS comment class .c is actually emitted) and keywords
 * come from one shared list, {@see KEYWORDS}. The index table's sort JS
 * reads the column cell by the header's absolute position, a contract the
 * markup carries and HtmlReporterTest pins (see the thead comment in
 * {@see renderIndex()}).
 *
 * once-069 (S60): every htmlspecialchars emission site on scanned or
 * store-derived text carries ENT_SUBSTITUTE — the lexer-per-token design
 * of output-053 made an invalid UTF-8 byte blank only its own token
 * instead of the whole block, but blanking silently destroyed primary
 * evidence (a Latin-1 member's string/comment tokens vanished from
 * `<pre class="src">` with no trace). Offending bytes now arrive as the
 * visible U+FFFD marker shared with the ControlText venue; valid-UTF-8
 * output, including the documented raw-control-byte posture, is
 * byte-identical to the S40 era.
 *
 * once-127 (S58): the promise above is now uniform at the emission level,
 * not just by the PHP >= 8.1 default — the last nine explicit-flag sites
 * (the baseline appendix's ENT_QUOTES-only family) route through one
 * private esc() venue carrying ENT_QUOTES | ENT_SUBSTITUTE. Invalid UTF-8
 * in scanned provenance renders as the visible U+FFFD with its
 * surrounding text intact; pre-fix a single offending byte blanked the
 * entire field silently, and evidence disappeared from the report.
 *
 * once-104 (S84): affordance truth on the shipped surface — every
 * visible instruction names a control that exists (the index hint
 * points at the ⎘ button; the holes help quotes the export button's
 * own label), every copy preview shows exactly the bytes its button
 * copies (output-058's single-line signatures made a first-line-only
 * preview a misrepresentation risk — the preview IS the payload now),
 * a zero-cluster index renders an honest empty-state row instead of a
 * silent empty tbody, and a null-signature row ships no dead copy
 * button — only an honest marker. Clipboard flashes are gated on the
 * awaited write outcome, including the legacy fallback's own verdict.
 *
 * output-S54 (once-040/output-024): the write leg is fail-loud — directory
 * creation and every page/asset write route through the WritesReportFile
 * venue, so a disk that refuses the bytes raises ReportWriteException
 * instead of printing a success line over an absent report.
 *
 * output-S55 (php-dup-finder-output-023): scaffold convergence. The site
 * gains the pure multi-file seam {@see build()} (path => rendered html, the
 * sanctioned array-shape of the reporting-pattern rule). writeTo() KEEPS
 * the batched streaming writer as its shipping strategy — output-041's
 * memory law forbids materializing the whole site in RAM — so this is the
 * one reporter where the seam and the write loop share the private
 * renderers rather than the writer draining the map. Same renderers, same
 * bytes, one documented divergence.
 *
 * once-074 (once-S65): directory hygiene on re-runs. Pages are POSITIONAL
 * (cluster-%03d.html), so a run into a reused dir whose cluster count
 * shrank used to leave the previous generation's orphan pages beside the
 * new ones — two reports' content posing as one site. writeTo() now sweeps
 * every page NAME IT CAN EMIT before writing, pattern-scoped and
 * non-recursive: anything the reporter cannot mint (notes.txt, a
 * two-digit cluster-10.html, a user directory wearing an owned name) is
 * never touched; a planted symlink at an owned page name is removed as a
 * link, never written through; and a removal or enumeration the disk
 * refuses raises ReportWriteException instead of silently shipping a
 * mixed-generation site. build() stays pure — it lists nothing and removes
 * nothing — and its kill pin (testBuildMapEqualsTheLandedSiteByteForByte,
 * the S55-r1 §7b route landed here) is what makes "same bytes" more than
 * a prose promise now that the writer also deletes.
 *
 * output-S16 (php-dup-finder-output-025): per-run render memoization.
 * The lexer and the differ are the two heavy legs of a cluster page, and
 * before this step they re-ran per page even when the input was identical —
 * twin/co-id clusters that share members paid {@see token_get_all()} and
 * {@see Differ::diff()} again for the same bytes. Now
 * {@see highlightPhp()} is memoized on its exact input slice and
 * {@see renderDiff()} on `crc32(a) . ':' . crc32(b)`, so each unique input
 * computes exactly once per run ({@see highlightComputes()} /
 * {@see diffComputes()} are the seams; the rendered bytes are unchanged,
 * pinned by HtmlReporterTest and by the golden HTML baseline). The keyword
 * scan is gated behind a word-token prefilter — the per-identifier
 * `preg_match`/`strtolower`/membership chain only runs for T_STRING-family
 * (identifier/keyword) tokens, never for whitespace, variables, operators or
 * punctuation — and list membership is an `isset()` on a once-built flip map
 * instead of a linear `in_array`. A Report is a terminal render artifact
 * (one pass over frozen inputs), so unbounded memo growth within a run is
 * the accepted cost by design; the memos are run-scoped and re-warmed at
 * each run boundary by {@see resetRunState()}, exactly like the output-041
 * Differ memo, so a reused instance never serves bytes from an older run.
 *
 * output-S15 (php-dup-finder-output-016): bounded index shape at scale.
 * Two index costs used to grow with the report: every row's data-search
 * embedded EVERY member's file/name/kind words, and the minimap drew one
 * DOM anchor per cluster — at 10k clusters a multi-megabyte single document
 * with 10k near-invisible bars. Above {@see SCALE_INDEX_THRESHOLD} clusters
 * the index switches to its bounded shape: data-search keeps the first
 * {@see SEARCH_MEMBER_CAP} members' words (the cluster pages still carry
 * EVERY member — only the live client-side filter vocabulary is bounded,
 * and it stays the full truth on every corpus at or below the threshold),
 * and the minimap count-buckets to at most {@see MINIMAP_MAX_BARS} bars,
 * each spanning a run of clusters: height is the run's maximum impact, the
 * title names the covered range, and the href jumps to the run's head page.
 * At or below the threshold both legs emit exactly the historic bytes; the
 * size expectation is documented in docs/CLI.md on --html. No sidecar is
 * shipped — full-member search never left the per-cluster pages.
 *
 * once-079 (E-36): the once-144 invisible-format screen finally reaches the
 * HTML tier. Cf characters (U+202E bidi overrides, zero-widths) in scanned
 * names passed htmlspecialchars untouched — the escape blunts markup, never
 * a visual-reordering override, so a browser painted the "Trojan Source"
 * row reversed while the byte hid. Every text emission in this file now
 * runs through the one private esc() door, which composes
 * ControlText::markInvisibleFormatting BEFORE the HTML escape (the marker's
 * own '<' must be escaped last, exactly the ordering law the terminal sink
 * documents): a Cf character arrives as the visible '&lt;U+202E&gt;' text
 * and the raw codepoint never lands in a page, attribute, or clipboard
 * payload. Clean text is byte-identical to the pre-screen posture, and the
 * documented control-byte policy (they ride inert verbatim here) is
 * unchanged — this is the Cf arm only, not the terminal displayable()
 * sweep, which would eat the newlines the <pre> surfaces are made of.
 *
 * once-102 (E-36): house-voice copy pass at the four cited sites — the
 * search placeholder is sentence-case like its hint, the baseline appendix
 * reads as prose instead of internal vocabulary, the pairwise-diff heading
 * names its subjects in words, and the unfetched posture renders as a
 * styled badge ("Source not read: …") instead of the bracketed internal
 * token [source not read: …].
 */
final class HtmlReporter
{
    use WritesReportFile;

    /** Cluster pages rendered into one write batch before it is flushed. */
    public const DEFAULT_WRITE_BATCH = 128;

    /**
     * output-S15 (php-dup-finder-output-016): cluster count ABOVE which the
     * index ships its bounded shape — capped data-search vocabulary and the
     * bucketed minimap. At or below it every index byte is the shape this
     * reporter has always emitted (small corpora, including every golden
     * fixture, are unaffected by the scale trade).
     */
    private const SCALE_INDEX_THRESHOLD = 500;

    /**
     * output-S15: members whose file/name/kind words stay in a row's
     * data-search vocabulary once the index is in its bounded shape. The
     * cluster page keeps the complete member list; only the inline filter
     * blob is bounded, which is what makes per-row index bytes stop growing
     * with member count.
     */
    private const SEARCH_MEMBER_CAP = 10;

    /**
     * output-S15: maximum minimap bars in the bounded shape. Count-bucketing
     * chunks the (impact-ordered) cluster list so the bar count is
     * ceil(n / ceil(n / MAX)) — always ≤ MAX above the threshold, never one
     * DOM anchor per cluster.
     */
    private const MINIMAP_MAX_BARS = 500;

    /**
     * once-074: the page names THIS reporter can mint, as a directory-entry
     * pattern — {@see writeTo()}'s stale-generation sweep is scoped to it
     * and nothing else in the output dir is ever its business. The shape is
     * the exact image of `sprintf('cluster-%03d.html', $n)` for $n >= 1:
     * 'cluster-' + at least three digits + '.html' (0-padded until three,
     * longer past 999). Near-misses like 'cluster-10.html' or
     * 'cluster-abc.html' are NOT emittable names and stay untouched.
     */
    private const OWNED_PAGE_PATTERN = '/^cluster-\d{3,}\.html$/';

    /**
     * The single source of truth for highlighted keywords — lower-case
     * spellings, matched case-insensitively by {@see highlightPhp()}.
     * output-053: the old regex alternation carried the namespace/trait
     * import entry twice (main list and trailing arm); this list is
     * de-duplicated and its lack of repeats is pinned.
     *
     * @var list<string>
     */
    private const KEYWORDS = [
        'function', 'return', 'if', 'elseif', 'foreach', 'for', 'while', 'do',
        'switch', 'case', 'break', 'continue', 'new', 'class', 'interface',
        'trait', 'extends', 'implements', 'public', 'private', 'protected',
        'static', 'readonly', 'final', 'abstract', 'use', 'namespace', 'try',
        'catch', 'finally', 'throw', 'null', 'true', 'false', 'array', 'int',
        'string', 'float', 'bool', 'mixed', 'self', 'parent', 'void', 'never',
        'match', 'enum',
    ];

    private ?Differ $differ = null;

    private int $differBuilds = 0;

    private int $pageWriteFlushes = 0;

    /**
     * output-S16 (php-dup-finder-output-025): highlightPhp memo — exact
     * input slice => rendered html. The Report is terminal (one render pass
     * over frozen inputs), so the memo is unbounded within a run by design;
     * {@see resetRunState()} clears it at every run boundary, mirroring the
     * output-041 Differ memo, so a reused instance never serves bytes of an
     * older run and memory cannot grow across runs.
     *
     * @var array<string, string>
     */
    private array $highlightMemo = [];

    /**
     * output-S16: renderDiff memo — crc32(a) . ':' . crc32(b) => rendered
     * diff html. Same terminal-Report posture as {@see $highlightMemo}:
     * unbounded within the run it belongs to, cleared at each run boundary.
     *
     * @var array<string, string>
     */
    private array $diffMemo = [];

    private int $highlightComputes = 0;

    private int $diffComputes = 0;

    /**
     * Once-built flip map of {@see KEYWORDS} (output-S16): the per-token
     * membership test is an isset() instead of a linear in_array().
     *
     * @var array<string, true>|null
     */
    private static ?array $keywordFlip = null;

    /**
     * once-S195 (php-dup-finder-once-222): the CSP every report page ships
     * as a &lt;meta&gt;, emitted before any subresource so it governs the
     * whole document. The body left the directive shape open, so this is
     * the minimal policy that ENFORCES without breaking the report's own
     * surface: `default-src 'self'` confines script/style fetches to the
     * report directory (style.css + app.js — the only references a page
     * carries) and starves any injected remote load; `style-src 'self'
     * 'unsafe-inline'` additionally admits the minimap bars' inline
     * style="height:…px" attributes (renderMinimap), which the report
     * cannot drop without flattening the chart. Scripts need NO inline
     * exception: a page carries exactly one &lt;script&gt; tag and it is
     * the static app.js loader (frame-counted by the frame-danger test).
     */
    private static function cspMeta(): string
    {
        return '<meta http-equiv="Content-Security-Policy" content="default-src \'self\'; style-src \'self\' \'unsafe-inline\'">';
    }

    /**
     * @param int $writeBatchSize cluster pages held in the render batch
     *                            before a flush; 1 is the streaming writer
     *                            (each page written as it renders).
     */
    public function __construct(
        private readonly ?SourceTextStore $sourceText = null,
        private readonly int $writeBatchSize = self::DEFAULT_WRITE_BATCH,
    ) {
        if ($writeBatchSize < 1) {
            throw new \InvalidArgumentException("writeBatchSize must be >= 1, got {$writeBatchSize}");
        }
    }

    public function writeTo(Report $report, string $dir): void
    {
        $this->ensureDirectory($dir);
        // once-074: one generation per dir — drop the previous run's pages
        // before this run lays its own (trait sweep scoped to OWNED_PAGE_PATTERN).
        $this->sweepOwnedNames($dir, self::OWNED_PAGE_PATTERN, 'report page');

        $store = $this->sourceText ?? new SourceTextStore($report->config->paths);

        // output-041 / output-S16: the Differ instance and the render memos
        // are run-scoped — a fresh run builds its own Differ and re-warms
        // both caches (the construction/compute counters stay cumulative).
        $this->resetRunState();

        $this->writeFile($dir . '/style.css', $this->css());
        $this->writeFile($dir . '/app.js', $this->js());
        $this->writeFile($dir . '/index.html', $this->renderIndex($report));

        // output-041: batched page writes — pages render into the batch and
        // flush as a group, so a large report no longer interleaves one
        // write per render.
        $batch = [];
        foreach ($report->clusters as $i => $cluster) {
            $batch[sprintf('cluster-%03d.html', $i + 1)] = $this->renderCluster($i + 1, $cluster, $report, $store);
            if (count($batch) >= $this->writeBatchSize) {
                $this->flushPages($dir, $batch);
                $batch = [];
            }
        }
        $this->flushPages($dir, $batch);
    }

    /**
     * Differ instances built so far (cumulative across runs). A run with
     * several diff pages must build exactly one — output-041's seam, in the
     * spirit of RefactorPatchReporter's public counter.
     */
    public function differBuilds(): int
    {
        return $this->differBuilds;
    }

    /**
     * Non-empty page batches flushed so far (cumulative across runs) —
     * the observable shape of the batching mode: N pages at batch 1 flush
     * N times, at batch N flush once.
     */
    public function pageWriteFlushes(): int
    {
        return $this->pageWriteFlushes;
    }

    /**
     * token_get_all computations actually run (cumulative across runs) —
     * the output-S16 highlight seam: under memoization the count equals the
     * number of UNIQUE input slices a render touches, not the number of
     * highlight calls, because twin/co-id clusters repeat identical slices.
     */
    public function highlightComputes(): int
    {
        return $this->highlightComputes;
    }

    /**
     * Differ::diff computations actually run (cumulative across runs) —
     * the output-S16 diff seam: the count equals the number of UNIQUE
     * (member 1, member 2) source pairs a render touches. One Differ
     * instance per run may serve many pairs; this counts pair computations,
     * the memo's miss path.
     */
    public function diffComputes(): int
    {
        return $this->diffComputes;
    }

    /**
     * Run boundary (output-041, extended by output-S16): a fresh render pass
     * rebuilds its Differ lazily and starts with cold highlight/diff memos.
     * The memo maps are per-run (a Report is terminal: within one run the
     * unbounded growth is the accepted cost — every cached entry pays for
     * itself on the next page that repeats the input); the instance-level
     * counters keep accumulating across runs.
     */
    private function resetRunState(): void
    {
        $this->differ = null;
        $this->highlightMemo = [];
        $this->diffMemo = [];
    }

    /**
     * Pure seam for the whole site (output-S55, php-dup-finder-output-023):
     * path => rendered html for the three static assets plus one page per
     * cluster, nothing written. It is the declared surface of the site;
     * {@see writeTo()} produces byte-identical files through its batched
     * streaming strategy (output-041), so callers wanting the map get the
     * same bytes the writer lands. The Differ memo is render-run scoped here
     * exactly as in writeTo(): one Differ per pass, construction counted.
     * once-074 note: the writer additionally sweeps stale owned pages;
     * build() remains PURE — it lists nothing on disk and removes nothing.
     *
     * @return array<string,string> 'style.css' | 'app.js' | 'index.html' |
     *                              'cluster-%03d.html' => html
     */
    public function build(Report $report): array
    {
        $store = $this->sourceText ?? new SourceTextStore($report->config->paths);
        $this->resetRunState();

        $files = [
            'style.css'  => $this->css(),
            'app.js'     => $this->js(),
            'index.html' => $this->renderIndex($report),
        ];
        foreach ($report->clusters as $i => $cluster) {
            $files[sprintf('cluster-%03d.html', $i + 1)] = $this->renderCluster($i + 1, $cluster, $report, $store);
        }
        return $files;
    }

    /**
     * @param array<string, string> $pages file name => rendered html
     */
    private function flushPages(string $dir, array $pages): void
    {
        if ($pages === []) {
            return;
        }
        $this->pageWriteFlushes++;
        foreach ($pages as $name => $html) {
            $this->writeFile($dir . '/' . $name, $html);
        }
    }

    private function renderIndex(Report $report): string
    {
        // output-S15: the bounded shape engages above the scale threshold;
        // below it PHP_INT_MAX keeps every member's words — byte-identical
        // to the pre-S15 reporter on small corpora.
        $memberCap = count($report->clusters) > self::SCALE_INDEX_THRESHOLD
            ? self::SEARCH_MEMBER_CAP
            : \PHP_INT_MAX;
        $minimap = $this->renderMinimap($report);
        ob_start();
        ?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><?= self::cspMeta() ?><title>phpdup report</title>
<link rel="stylesheet" href="style.css">
</head><body>
<header><h1>phpdup duplicate-logic report</h1>
<dl class="summary">
  <dt>Files</dt><dd><?= $report->files ?></dd>
  <dt>Blocks</dt><dd><?= $report->blocks ?></dd>
  <dt>Parse errors</dt><dd><?= $report->parseErrors ?></dd>
  <dt>Clusters</dt><dd><?= count($report->clusters) ?></dd>
  <dt>Duplicated lines</dt><dd><?= $report->totalDuplicatedLines() ?></dd>
  <dt>Mode</dt><dd><?= self::esc($report->config->normalizationMode) ?></dd>
</dl>
</header>
<main>
<?= $minimap ?>
<div class="controls">
  <input type="search" id="search" placeholder="Filter clusters by signature, file, or kind…" autocomplete="off">
  <span class="hint">Click a column header to sort. Click the ⎘ button to copy a suggested signature.</span>
</div>
<table class="clusters" id="clusters">
<!-- Column-index contract (output-053): a header cell's absolute position
     among the thead cells is the body-row cell index app.js sorts by; keep
     header and body cells 1:1 (no colspans) and every data-key aligned with
     the column it names — HtmlReporterTest pins both sides of this. The one
     permitted exception is the zero-cluster .empty-state row (once-104):
     app.js keeps it out of both the sort pool and the filter pool via
     :not(.empty-state), so every row that is ever reordered or hidden still
     obeys the contract. -->
<thead><tr>
  <th data-sort="num"     data-key="num">#</th>
  <th data-sort="num"     data-key="size">Members</th>
  <th data-sort="num"     data-key="similarity">Similarity</th>
  <th data-sort="num"     data-key="impact" data-default-desc="1">Impact</th>
  <th data-sort="num"     data-key="confidence">Confidence</th>
  <th data-sort="text"    data-key="patterns">Patterns</th>
  <th>Signature</th>
</tr></thead><tbody>
<?php foreach ($report->clusters as $i => $c): ?>
<tr data-search="<?= self::esc($this->searchString($c, $memberCap)) ?>">
  <td data-num="<?= $i + 1 ?>"><a href="<?= sprintf('cluster-%03d.html', $i + 1) ?>">#<?= $i + 1 ?></a></td>
  <td class="num" data-num="<?= $c->size() ?>"><?= $c->size() ?></td>
  <td class="num" data-num="<?= $c->similarity ?>">
    <?= number_format($c->similarity, 2) ?><?= $c->exact ? ' <span class="exact">exact</span>' : '' ?>
  </td>
  <td class="num" data-num="<?= $c->impact ?>"><?= $c->impact ?></td>
  <td class="num" data-num="<?= $c->confidence ?>"><?= number_format($c->confidence, 2) ?></td>
  <td><?= self::esc(implode(', ', $c->patternTags)) ?></td>
  <td>
<?php if ($c->signature !== null && $c->signature !== ''): ?>
    <button class="copy" data-copy="<?= self::esc($c->signature) ?>" title="Copy suggested signature to clipboard">⎘</button>
    <code><?= self::esc($c->signature) ?></code>
<?php else: ?>
    <em class="no-signature">(no suggested signature)</em>
<?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
<?php if ($report->clusters === []): ?>
<tr class="empty-state"><td colspan="7">No clusters found — nothing to list.</td></tr>
<?php endif; ?>
</tbody></table>
<?= $this->renderBaselineSection($report) ?>
</main>
<script src="app.js"></script>
</body></html>
        <?php
        return (string)ob_get_clean();
    }

    /**
     * Item 4.4 APPLY half: baseline appendix section. Renders nothing
     * when no decisions were in play (so the default report is
     * byte-unchanged); otherwise names each suppressed finding, its
     * acceptance source, provenance and resurface state. The main
     * cluster table above NEVER carries these rows — they were accepted
     * as kept duplication, and this section is the acknowledgement
     * surface (improve_logic.md item 4.4: excluded but enumerated).
     */
    private function renderBaselineSection(Report $report): string
    {
        $rows = $report->baselineAppendix;
        if ($rows === []) {
            return '';
        }

        $html = "<section class=\"baseline-appendix\" id=\"baseline\">\n";
        $html .= "<h2>Baseline appendix</h2>\n";
        $html .= "<p class=\"muted\">Findings the team accepted as kept duplication are listed here rather than "
            . "in the report above. A resurfaced finding returns to the main report for re-review, "
            . "so nothing drops off the page without a trace.</p>\n";
        $html .= "<table class=\"baseline\"><thead><tr>"
            . "<th>Finding</th><th>Status</th><th>Source</th><th>Accepted</th><th>Members</th><th>Files</th><th>Note</th>"
            . "</tr></thead><tbody>\n";

        foreach ($rows as $row) {
            $id = self::esc((string)($row['finding_id'] ?? '?'));
            $status = self::esc((string)($row['status'] ?? 'accepted'));
            $source = self::esc((string)($row['source'] ?? 'registry'));
            $resurfaced = ($row['resurfaced'] ?? false) === true;
            $absent = ($row['absent'] ?? false) === true;

            $state = $status;
            if ($resurfaced) {
                $acceptedId = self::esc((string)($row['accepted_id'] ?? '?'));
                $state = '<strong class="resurfaced">resurfaced</strong>'
                    . " <span class=\"muted\">(accepted as <code>$acceptedId</code> — re-accept or remove)</span>";
            } elseif ($absent) {
                $state .= ' <span class="muted">(not found this run)</span>';
            }

            $when = isset($row['accepted_at']) && is_string($row['accepted_at'])
                ? self::esc($row['accepted_at'])
                : '—';
            $members = (int)($row['members'] ?? 0);

            $files = (array)($row['files'] ?? []);
            $fileHtml = [];
            foreach (array_slice($files, 0, 6) as $file) {
                $fileHtml[] = '<code>' . self::esc((string)$file) . '</code>';
            }
            if (count($files) > 6) {
                $fileHtml[] = '<span class="muted">+' . (count($files) - 6) . ' more</span>';
            }

            $note = isset($row['note']) && is_string($row['note'])
                ? self::esc($row['note'])
                : '';
            if ($source === 'directive' && isset($row['directive_file'])) {
                $note .= ' <span class="muted">@' . self::esc((string)$row['directive_file'])
                    . ':' . (int)($row['directive_line'] ?? 0) . '</span>';
            }
            $sha = isset($row['git_sha']) && is_string($row['git_sha'])
                ? ' <span class="muted">git ' . self::esc(substr($row['git_sha'], 0, 12)) . '</span>'
                : '';

            $html .= "<tr><td><code>$id</code></td><td>$state</td><td>$source</td>"
                . "<td>$when</td><td>$members</td><td>" . implode(' ', $fileHtml) . "</td>"
                . "<td>$note$sha</td></tr>\n";
        }

        $html .= "</tbody></table>\n</section>\n";
        return $html;
    }

    private function renderMinimap(Report $report): string
    {
        if ($report->clusters === []) {
            return '';
        }
        $clusters = $report->clusters;
        $maxImpact = 1;
        foreach ($clusters as $c) {
            if ($c->impact > $maxImpact) {
                $maxImpact = $c->impact;
            }
        }
        // output-S15 (php-dup-finder-output-016): one anchor per cluster is
        // the historic small-corpus shape; above the threshold the bars
        // count-bucket so the minimap never carries a per-cluster DOM cost.
        $bounded = count($clusters) > self::SCALE_INDEX_THRESHOLD;
        $bars = $bounded
            ? $this->bucketedBars($clusters, $maxImpact)
            : $this->perClusterBars($clusters, $maxImpact);
        $hint = $bounded
            ? 'Bar height = highest impact within each bucket of clusters. Green = exact, blue = near-duplicate. Click to jump to a bucket’s first cluster.'
            : 'Bar height = impact. Green = exact, blue = near-duplicate. Click to jump.';
        return '<section class="minimap"><h2>Cluster impact distribution</h2>' .
               '<div class="bars">' . $bars . '</div>' .
               '<p class="hint">' . $hint . '</p>' .
               '</section>';
    }

    /**
     * The historic minimap leg: one bar per cluster. Kept byte-for-byte for
     * corpora at or below {@see SCALE_INDEX_THRESHOLD} (output-S15).
     *
     * @param list<Cluster> $clusters
     */
    private function perClusterBars(array $clusters, int $maxImpact): string
    {
        $bars = '';
        foreach ($clusters as $i => $c) {
            $h = max(2, (int)round(($c->impact / $maxImpact) * 60));
            $cls = $c->exact ? 'exact' : 'near';
            $bars .= sprintf(
                '<a class="bar %s" style="height:%dpx" href="cluster-%03d.html" title="#%d · impact %d · members %d"></a>',
                $cls, $h, $i + 1, $i + 1, $c->impact, $c->size(),
            );
        }
        return $bars;
    }

    /**
     * output-S15 scale leg (php-dup-finder-output-016): count-bucketed bars.
     * The impact-ordered cluster list chunks into runs of
     * ceil(n / MINIMAP_MAX_BARS), so the bar count is always ≤ 500 — never
     * one DOM anchor per cluster. Each bar: height = the run's max impact,
     * class = the head's exactness, href = the head's page, title names the
     * covered range so a hover never misrepresents the bar as one cluster.
     *
     * @param list<Cluster> $clusters
     */
    private function bucketedBars(array $clusters, int $maxImpact): string
    {
        $count = count($clusters);
        $chunkSize = (int)ceil($count / self::MINIMAP_MAX_BARS);
        $bars = '';
        for ($start = 0; $start < $count; $start += $chunkSize) {
            $end = min($start + $chunkSize, $count);
            $bucketMax = 0;
            for ($i = $start; $i < $end; $i++) {
                if ($clusters[$i]->impact > $bucketMax) {
                    $bucketMax = $clusters[$i]->impact;
                }
            }
            $head = $clusters[$start];
            $h = max(2, (int)round(($bucketMax / $maxImpact) * 60));
            $cls = $head->exact ? 'exact' : 'near';
            $bars .= sprintf(
                '<a class="bar %s" style="height:%dpx" href="cluster-%03d.html" title="#%d–#%d · max impact %d · %d clusters"></a>',
                $cls, $h, $start + 1, $start + 1, $end, $bucketMax, $end - $start,
            );
        }
        return $bars;
    }

    /**
     * A row's client-side filter vocabulary: id, signature, pattern tags and
     * the member words. output-S15 bounds the member contribution through
     * $memberCap in the index's scale shape (first {@see SEARCH_MEMBER_CAP}
     * members — the cluster page keeps the rest of the vocabulary visible);
     * below the threshold renderIndex passes PHP_INT_MAX and every member's
     * words ride on, byte-identical to the pre-S15 reporter.
     */
    private function searchString(Cluster $c, int $memberCap): string
    {
        $bits = [$c->id, (string)$c->signature, implode(' ', $c->patternTags)];
        foreach (array_slice($c->members, 0, $memberCap) as $m) {
            $bits[] = $m->file;
            $bits[] = $m->qualifiedName();
            $bits[] = $m->kind;
        }
        return strtolower(implode(' ', $bits));
    }

    private function renderCluster(int $num, Cluster $c, Report $report, SourceTextStore $store): string
    {
        $sources = $this->loadSources($c, $store);
        ob_start();
        ?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><?= self::cspMeta() ?><title>phpdup cluster #<?= $num ?></title>
<link rel="stylesheet" href="style.css">
</head><body>
<header>
  <h1>Cluster #<?= $num ?></h1>
  <p><a href="index.html">&larr; back to index</a></p>
  <dl class="summary">
    <dt>Members</dt><dd><?= $c->size() ?></dd>
    <dt>Similarity</dt><dd><?= number_format($c->similarity, 2) ?><?= $c->exact ? ' (exact)' : '' ?></dd>
    <dt>Impact</dt><dd><?= $c->impact ?></dd>
    <dt>Confidence</dt><dd><?= number_format($c->confidence, 2) ?></dd>
    <?php if ($c->patternTags): ?>
    <dt>Patterns</dt><dd><?= self::esc(implode(', ', $c->patternTags)) ?></dd>
    <?php endif; ?>
  </dl>
</header>
<main>

<?php if ($c->signature): ?>
<section><h2>Suggested abstraction
  <button class="copy" data-copy="<?= self::esc($c->signature) ?>" title="Copy to clipboard">⎘ copy</button>
</h2>
<pre class="signature"><?= $this->highlightPhp($c->signature) ?></pre>
</section>
<?php endif; ?>

<?php if ($c->holes): ?>
<section><h2>Holes</h2>
<p class="hole-help">
  Edit <em>Suggested</em> / <em>Type</em> below to tweak the abstraction.
  Changes persist in <code>localStorage</code> and don't affect the
  source file. Click <em>Copy tweaks as JSON</em> to export.
</p>
<table class="holes" data-cluster-id="<?= self::esc($c->id) ?>"><thead><tr>
  <th>Placeholder</th><th>Suggested</th><th>Type</th><th>Kind</th><th>Observed</th>
</tr></thead><tbody>
<?php foreach ($c->holes as $h): ?>
<tr class="hole-<?= self::esc($h->kind) ?>" data-hole="<?= self::esc($h->placeholder) ?>">
  <td><code><?= self::esc($h->placeholder) ?></code></td>
  <td><input class="hole-name"
             data-default="<?= self::esc($h->suggestedName) ?>"
             value="<?= self::esc($h->suggestedName) ?>"></td>
  <td><input class="hole-type"
             data-default="<?= self::esc($h->inferredType) ?>"
             value="<?= self::esc($h->inferredType) ?>"></td>
  <td><?= self::esc($h->kind) ?>
      <?php if ($h->kind === 'optional_block'): ?>
        <span class="badge optional">type-3</span>
      <?php endif; ?>
  </td>
  <td><?php
      $vals = array_unique($h->observedValues);
      // output-S27 render projection: one canonical absence row in the
      // data; the honest label is chosen here. Optional hole with
      // complete evidence → its MISSING rows are verified absences
      // (.absent); anywhere else a MISSING row is an unevidenced gap
      // (.gap). The two printable forms below are display-only.
      $verified = $h->kind === 'optional_block' && !$h->degraded;
      $first = true;
      foreach ($vals as $v) {
          if (!$first) {
              echo ', ';
          }
          $first = false;
          if ($v === '<absent>' || ($v === Hole::MISSING && $verified)) {
              echo '<span class="absent">&lt;absent&gt;</span>';
          } elseif ($v === Hole::MISSING || $v === '<missing>') {
              // M1 parity: a degraded hole carries '' in memory — render the
              // same honest marker JSON (null+degraded) and CLI ((gap)) show,
              // never an empty cell that reads like a real empty value.
              echo '<span class="gap">(gap)</span>';
          } else {
              echo self::esc($v);
          }
      }
  ?></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<p class="hole-actions">
  <button class="copy-tweaks" type="button">Copy tweaks as JSON</button>
  <button class="reset-tweaks" type="button">Reset to defaults</button>
  <span class="copy-status" hidden>copied!</span>
</p>
</section>
<?php endif; ?>

<section><h2>Members</h2>
<div class="members">
<?php foreach ($c->members as $idx => $m): $src = $sources[$idx] ?? null; ?>
<div class="member">
  <h3><?= self::esc($m->location()) ?></h3>
  <p class="meta"><?= self::esc($m->qualifiedName()) ?> · <?= self::esc($m->kind) ?> · <?= $m->size ?> nodes</p>
  <pre class="src"><?= $src === null ? $this->unfetched($store, $m->file) : $this->highlightPhp($src) ?></pre>
</div>
<?php endforeach; ?>
</div>
</section>

<?php if ($report->clusterHistory !== null && ($report->clusterHistory->ownership[$c->id] ?? []) !== []): ?>
<section><h2>Ownership</h2>
<p class="meta">Last committed author per member file, as recorded by the containing repository (git blame) — commit attribution, not provenance.</p>
<ul class="ownership">
<?php foreach ($report->clusterHistory->ownership[$c->id] as $own): ?>
  <li><code><?= self::esc($own['file']) ?></code> — <?php if ($own['author'] === null): ?><em>no committed authorship yet</em><?php else: ?><?= self::esc($own['author']) ?><?php if ($own['date'] !== null): ?> <span class="meta">(<?= self::esc($own['date']) ?>)</span><?php endif; ?><?php endif; ?></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>

<?php if (count($c->members) >= 2): ?>
<?php $d0 = $sources[0] ?? null; $d1 = $sources[1] ?? null; ?>
<section><h2>Diff of the first two members</h2>
<?php if ($d0 !== null && $d1 !== null): ?>
<pre class="diff"><?= $this->renderDiff($d0, $d1) ?></pre>
<?php else: ?>
<pre class="diff"><?= $this->diffSkipped($store, $c, $d0, $d1) ?></pre>
<?php endif; ?>
</section>
<?php endif; ?>

</main>
<script src="app.js"></script>
</body></html>
        <?php
        return (string)ob_get_clean();
    }

    /**
     * @return list<string|null> one entry per member; null = the store
     *                           refused the read (explicit unfetched posture,
     *                           never an empty string masquerading as source)
     */
    private function loadSources(Cluster $c, SourceTextStore $store): array
    {
        $out = [];
        foreach ($c->members as $m) {
            $lines = $store->lines($m->file);
            if ($lines === null) {
                $out[] = null;
                continue;
            }
            $slice = array_slice($lines, $m->range->start - 1, $m->range->lines());
            $out[] = implode("\n", $slice);
        }
        return $out;
    }

    /**
     * The explicit unfetched marker for one member whose source the store
     * refused, as a styled badge in human voice (once-102): the bracketed
     * internal token `[source not read: …]` was tool vocabulary pasted into
     * a people page. The reason string is store-controlled vocabulary; the
     * path itself is already rendered by the member header above, so no
     * scanned text rides this line outside the one esc() door (Cf screen +
     * escape, like every other bit of text in the page).
     */
    private function unfetched(SourceTextStore $store, string $file): string
    {
        return '<span class="badge unfetched">Source not read: '
             . self::esc($store->reason($file) ?? 'unavailable')
             . '</span>';
    }

    /**
     * The diff section's honest statement when either side was never
     * fetched: name which member(s) could not be read and why, as the same
     * human-voice badge, instead of rendering a diff of placeholder bytes
     * that would read as real data (once-102 retired the bracket token).
     */
    private function diffSkipped(SourceTextStore $store, Cluster $c, ?string $d0, ?string $d1): string
    {
        $sides = [];
        if ($d0 === null) {
            $sides[] = 'member 1: ' . ($store->reason($c->members[0]->file) ?? 'unavailable');
        }
        if ($d1 === null) {
            $sides[] = 'member 2: ' . ($store->reason($c->members[1]->file) ?? 'unavailable');
        }
        return '<span class="badge unfetched">Diff skipped: source not read ('
             . self::esc(implode('; ', $sides))
             . ')</span>';
    }

    /**
     * The pairwise diff section, memoized (output-S16,
     * php-dup-finder-output-025): key `crc32(a) . ':' . crc32(b)`, so twin/
     * co-id clusters repeating the same (member 1, member 2) pair render
     * from one Differ::diff computation. This method is the memo wrapper —
     * the ONLY raw differ invocation in the file lives on the miss path
     * below, pinned by HtmlReporterTest's grep-gone invariant. A Report is
     * terminal (one render pass over frozen inputs), so unbounded memo
     * growth within a run is the accepted cost; resetRunState() re-warms
     * the cache at each run boundary, like the output-041 Differ memo.
     */
    private function renderDiff(string $a, string $b): string
    {
        $key = crc32($a) . ':' . crc32($b);
        if (isset($this->diffMemo[$key])) {
            return $this->diffMemo[$key];
        }

        // output-041: one Differ per run (built lazily on the first computed
        // diff page); construction was per cluster page before. Differ::diff
        // is stateless, so the memoized instance renders identically.
        if ($this->differ === null) {
            $this->differ = new Differ(new StrictUnifiedDiffOutputBuilder([
                'fromFile' => 'member 1', 'toFile' => 'member 2',
            ]));
            $this->differBuilds++;
        }
        $this->diffComputes++;
        $diff = $this->differ->diff($a, $b);
        $out = '';
        foreach (preg_split("/\r?\n/", $diff) ?: [] as $line) {
            $cls = '';
            if (str_starts_with($line, '+')) {
                $cls = 'add';
            }
            elseif (str_starts_with($line, '-')) {
                $cls = 'del';
            }
            elseif (str_starts_with($line, '@@')) {
                $cls = 'hunk';
            }
            $out .= '<span class="' . $cls . '">' . self::esc($line) . "</span>\n";
        }
        $this->diffMemo[$key] = $out;
        return $out;
    }

    /**
     * PHP syntax highlighter driven by the engine's own lexer: the raw
     * fragment goes through {@see token_get_all()} and every token is
     * escaped (ENT_QUOTES, UTF-8) and wrapped as one unit. Strings,
     * comments (all styles: `//`, `#`, `/* *\/`, docblocks) and numbers are
     * atomic by PHP's definition of them — output-053's core defect was the
     * old escape-then-regex design, whose single-quote arm could not span a
     * newline (legal inside a PHP single-quoted string) or an `&`, leaking
     * the string's words into the keyword/number arms.
     *
     * Classes emitted: .s string (literal or heredoc segment), .c comment,
     * .n number (ints, floats, hex, `1_000` separators), .k keyword — a
     * bare word in {@see KEYWORDS}, compared case-insensitively like PHP
     * itself matches keywords. A keyword directly followed by `=` is left
     * plain: HTML-ish fragments such as class="c" can reach the highlighter
     * as scanned text, and wrapping the word mid-attribute corrupts the
     * rendered markup (the legacy guard, kept as {@see followedByAssign()};
     * real `=>` lexes as T_DOUBLE_ARROW and is unaffected). Everything else
     * — whitespace, variables, punctuation, inline HTML between `?>` and
     * `<?php` — is escaped plain.
     *
     * The fragment is lexed behind a synthetic open tag (dropped before
     * rendering) because member-source slices and signature lines are PHP
     * *bodies*; the lexer only enters code mode at an open tag. Escape
     * posture follows the pre-lexer design — htmlspecialchars per unit with
     * ENT_QUOTES, so a hostile token still cannot open or close markup —
     * upgraded by once-S60 with ENT_SUBSTITUTE: an invalid UTF-8 byte
     * (legacy Latin-1 source, TPL-04) now renders as one visible U+FFFD
     * instead of blanking its whole token, so the primary evidence never
     * disappears from the page (php-dup-finder-once-069). Control bytes
     * keep riding inert verbatim per the documented HTML-surface posture
     * (they are valid UTF-8; substitution does not touch them).
     */
    private function highlightPhp(string $code): string
    {
        // output-S16 (php-dup-finder-output-025): memoized on the exact
        // input slice. Member sources recur verbatim across twin/co-id
        // clusters and the signature repeats across pages whenever the
        // clusters share it; token_get_all is the heavy leg, so it runs
        // once per unique input per run (seam: highlightComputes()). The
        // Report is terminal, so unbounded memo growth within a run is the
        // accepted cost; resetRunState() clears the map at run boundaries.
        if (isset($this->highlightMemo[$code])) {
            return $this->highlightMemo[$code];
        }
        return $this->highlightMemo[$code] = $this->computeHighlight($code);
    }

    /**
     * The uncached lexer path behind {@see highlightPhp()} (output-S16).
     * The keyword arm is prefiltered: the `preg_match` / `strtolower` /
     * membership chain runs only when the token is an array token carrying
     * word text — every dedicated keyword ID (T_FUNCTION, T_IF, T_CLASS,
     * T_ARRAY, T_MATCH, …) and T_STRING land behind the word-start guard,
     * while whitespace, variables, operators and scalar punctuation skip
     * the regex entirely. The guard (first byte in [A-Za-z_]) is a
     * NECESSARY condition of the previous chain's regex, so the wrapped
     * token set is unchanged and the bytes are byte-identical; keyword
     * membership consults the once-built flip map instead of scanning the
     * list with in_array().
     */
    private function computeHighlight(string $code): string
    {
        $this->highlightComputes++;
        $tokens = token_get_all("<?php\n" . $code);
        // Drop the synthetic opener (its text is not part of $code).
        array_shift($tokens);

        $keywords = self::keywordFlip();
        $out = '';
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            $id = is_array($token) ? $token[0] : null;

            if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                $out .= self::htmlSpan('c', $text);
                continue;
            }
            if (
                $id === T_CONSTANT_ENCAPSED_STRING
                || $id === T_ENCAPSED_AND_WHITESPACE
                || $id === T_START_HEREDOC
                || $id === T_END_HEREDOC
            ) {
                $out .= self::htmlSpan('s', $text);
                continue;
            }
            if ($id === T_LNUMBER || $id === T_DNUMBER) {
                $out .= self::htmlSpan('n', $text);
                continue;
            }
            if (
                $id !== null
                && $text !== ''
                && self::isWordStart($text[0])
                && preg_match('/^[A-Za-z_]+$/', $text) === 1
                && isset($keywords[strtolower($text)])
                && !$this->followedByAssign($tokens, $i)
            ) {
                $out .= self::htmlSpan('k', $text);
                continue;
            }
            $out .= self::esc($text);
        }
        return $out;
    }

    /**
     * The KEYWORDS list as a flip map, built exactly once per process
     * (output-S16): turns the per-token linear in_array() into an O(1)
     * isset(). Membership is identical for every input.
     *
     * @return array<string, true>
     */
    private static function keywordFlip(): array
    {
        return self::$keywordFlip ??= array_fill_keys(self::KEYWORDS, true);
    }

    /**
     * True for bytes that can START word text: [A-Za-z_]. The first
     * necessary condition of the keyword arm's `^[A-Za-z_]+$` shape, used
     * as the cheap prefilter so non-word tokens never pay for the regex
     * (output-S16).
     */
    private static function isWordStart(string $byte): bool
    {
        $o = ord($byte);
        return ($o >= 0x41 && $o <= 0x5A)    // A-Z
            || ($o >= 0x61 && $o <= 0x7A)    // a-z
            || $o === 0x5F;                  // _
    }

    /**
     * True when the next non-whitespace token is a plain `=` — the
     * HTML-attribute guard described in {@see highlightPhp()}.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private function followedByAssign(array $tokens, int $index): bool
    {
        for ($j = $index + 1, $n = count($tokens); $j < $n; $j++) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                continue;
            }
            return is_string($tokens[$j]) && $tokens[$j] === '=';
        }
        return false;
    }

    /**
     * The one escape venue for EVERY text emission on this surface
     * (once-127 consolidated the flags; once-079 consolidated the Cf
     * screen into the same door): ControlText::markInvisibleFormatting
     * renders bidi overrides and zero-widths as the visible `<U+XXXX>`
     * marker BEFORE escaping, so the marker's own '<' becomes inert text
     * (`&lt;U+202E&gt;`) instead of live markup — the escape-last ordering
     * law the terminal sink documents, applied to the browser. A scanned
     * name can now no more reverse a rendered line than it can open a tag.
     * ENT_QUOTES keeps hostile bytes from opening or closing markup and
     * ENT_SUBSTITUTE makes invalid UTF-8 (legacy Latin-1 provenance,
     * TPL-04) arrive as the visible U+FFFD marker instead of blanking the
     * whole string — pre-8.1-style ENT_QUOTES-only calls silently dropped
     * an ENTIRE field on one offending byte, so evidence vanished from
     * the baseline appendix. Clean text passes through byte-identical to
     * the PHP >= 8.1 htmlspecialchars default the rest of the file used to
     * carry (which includes ENT_SUBSTITUTE), which is what keeps every
     * golden and every existing page pin unmoved.
     */
    private static function esc(string $text): string
    {
        return htmlspecialchars(
            ControlText::markInvisibleFormatting($text),
            ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8',
        );
    }

    private static function htmlSpan(string $class, string $text): string
    {
        return '<span class="' . $class . '">' . self::esc($text) . '</span>';
    }

    private function js(): string
    {
        return <<<'JS'
(() => {
  // Sort table by clicking <th data-sort="num|text" data-key="…">.
  //
  // Column-index contract (output-053): the cell a sort reads is the
  // clicked header's ABSOLUTE position among its header row's children —
  // NOT its rank among sortable headers (that was correct only while every
  // non-sortable column stayed last). The position must equal the index of
  // the same column's <td> in every body row: header and body cells stay
  // 1:1 (no colspans) and each data-key keeps the column it names. The
  // generated markup and this derivation are pinned by HtmlReporterTest's
  // column-contract tests — move or insert a column and they fail first.
  const table = document.getElementById('clusters');
  if (table) {
    let lastKey = null, asc = true;
    table.querySelectorAll('th[data-sort]').forEach((th) => {
      th.style.cursor = 'pointer';
      th.addEventListener('click', () => {
        const sort = th.dataset.sort;
        const key  = th.dataset.key;
        const cellIdx = Array.prototype.indexOf.call(th.parentNode.children, th);
        const tbody = table.tBodies[0];
        // The zero-cluster .empty-state row (once-104) is not data: it stays
        // out of the sort pool so the 1:1 cell contract can never be applied
        // to its single colspan cell.
        const rows = Array.from(tbody.querySelectorAll('tr:not(.empty-state)'));
        const defaultDesc = th.dataset.defaultDesc === '1';
        if (lastKey === key) {
          asc = !asc;
        } else {
          asc = !defaultDesc;
        }
        lastKey = key;
        const cellValue = (row) => {
          const cell = row.cells[cellIdx];
          if (sort === 'num') return parseFloat(cell.dataset.num ?? cell.textContent);
          return cell.textContent.trim().toLowerCase();
        };
        rows.sort((a, b) => {
          const av = cellValue(a), bv = cellValue(b);
          if (av < bv) return asc ? -1 : 1;
          if (av > bv) return asc ? 1 : -1;
          return 0;
        });
        rows.forEach(r => tbody.appendChild(r));
        table.querySelectorAll('th[data-sort]').forEach(o => o.classList.remove('sorted-asc', 'sorted-desc'));
        th.classList.add(asc ? 'sorted-asc' : 'sorted-desc');
      });
    });
  }

  // Live filter rows by signature/file/kind via [data-search].
  const search = document.getElementById('search');
  if (search) {
    search.addEventListener('input', () => {
      const q = search.value.toLowerCase().trim();
      // The .empty-state row (once-104) carries no data-search: keep it out
      // of the filter pool so a search can neither crash on it nor hide the
      // only honest sentence on a zero-cluster page.
      document.querySelectorAll('#clusters tbody tr:not(.empty-state)').forEach(tr => {
        tr.style.display = !q || tr.dataset.search.includes(q) ? '' : 'none';
      });
    });
  }

  // Clipboard write with an HONEST outcome (once-104): the async API is
  // awaited, the legacy fallback's own return value decides, and false
  // means the bytes provably never reached a clipboard. Every visible
  // flash downstream is gated on that verdict — a success mark after a
  // rejected write was the original lie.
  const writeClipboard = async (text) => {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      try {
        // Best-effort fallback for non-secure contexts: execCommand's
        // boolean is the verdict, not its mere survival.
        const ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        const legacy = document.execCommand('copy');
        ta.remove();
        return legacy === true;
      } catch {
        return false;
      }
    }
  };

  // Copy-to-clipboard buttons (the ⎘ control the index hint names).
  document.querySelectorAll('button.copy').forEach(btn => {
    btn.addEventListener('click', async (e) => {
      e.preventDefault();
      const ok = await writeClipboard(btn.dataset.copy || '');
      const orig = btn.textContent;
      btn.textContent = ok ? '✓' : '✗ copy failed';
      setTimeout(() => { btn.textContent = orig; }, 1200);
    });
  });

  // Hole-tweaker UI. Per-cluster: persist edits to localStorage,
  // apply on load, expose copy-as-JSON and reset buttons.
  document.querySelectorAll('table.holes[data-cluster-id]').forEach(table => {
    const clusterId = table.dataset.clusterId;
    const storeKey = 'phpdup-tweaks-' + clusterId;
    const restore = () => {
      try {
        const raw = localStorage.getItem(storeKey);
        if (!raw) return;
        const data = JSON.parse(raw);
        Object.entries(data).forEach(([placeholder, fields]) => {
          // once-S195 (php-dup-finder-once-221, TPL-04): the key is parsed
          // from stored bytes — it NEVER rides a selector string, where a
          // crafted double-quote would escape the [data-hole="…"] attribute
          // match and hand the attacker the selector grammar. Identity is
          // settled by dataset equality against the very rows persist()
          // wrote, so the comparison is byte-exact and injection-free.
          let row = null;
          table.querySelectorAll('tbody tr[data-hole]').forEach(candidate => {
            if (candidate.dataset.hole === placeholder) {
              row = candidate;
            }
          });
          if (!row) return;
          if (fields.suggestedName !== undefined) {
            row.querySelector('input.hole-name').value = fields.suggestedName;
          }
          if (fields.inferredType !== undefined) {
            row.querySelector('input.hole-type').value = fields.inferredType;
          }
        });
      } catch (e) { /* ignore corrupt cache */ }
    };
    const persist = () => {
      const data = {};
      table.querySelectorAll('tbody tr[data-hole]').forEach(row => {
        const placeholder = row.dataset.hole;
        const nameInput = row.querySelector('input.hole-name');
        const typeInput = row.querySelector('input.hole-type');
        const fields = {};
        if (nameInput.value !== nameInput.dataset.default) fields.suggestedName = nameInput.value;
        if (typeInput.value !== typeInput.dataset.default) fields.inferredType  = typeInput.value;
        if (Object.keys(fields).length) data[placeholder] = fields;
      });
      try { localStorage.setItem(storeKey, JSON.stringify(data)); } catch (e) { /* quota */ }
    };

    restore();
    table.querySelectorAll('input').forEach(i => i.addEventListener('input', persist));

    const section = table.parentElement;
    const copyBtn  = section.querySelector('.copy-tweaks');
    const resetBtn = section.querySelector('.reset-tweaks');
    const status   = section.querySelector('.copy-status');
    if (copyBtn) copyBtn.addEventListener('click', async () => {
      const data = {};
      table.querySelectorAll('tbody tr[data-hole]').forEach(row => {
        const placeholder = row.dataset.hole;
        data[placeholder] = {
          suggestedName: row.querySelector('input.hole-name').value,
          inferredType:  row.querySelector('input.hole-type').value,
        };
      });
      const json = JSON.stringify({ cluster_id: clusterId, holes: data }, null, 2);
      // once-104: the flash used to claim 'copied!' even when the write was
      // rejected — now it states the outcome the clipboard actually gave.
      const ok = await writeClipboard(json);
      if (status) {
        status.textContent = ok ? 'copied!' : 'copy failed';
        status.classList.toggle('failed', !ok);
        status.hidden = false;
        setTimeout(() => { status.hidden = true; }, 1200);
      }
    });
    if (resetBtn) resetBtn.addEventListener('click', () => {
      table.querySelectorAll('input').forEach(i => { i.value = i.dataset.default; });
      try { localStorage.removeItem(storeKey); } catch (e) { /* ignore */ }
    });
  });
})();
JS;
    }

    private function css(): string
    {
        return <<<CSS
:root {
  --fg: #1f2933; --bg: #fafbfc; --muted: #65737e; --accent: #0366d6;
  --border: #e1e4e8; --add: #e6ffed; --del: #ffeef0; --hunk: #f1f8ff;
  --kw: #d73a49; --str: #032f62; --comment: #6a737d; --num: #005cc5;
  --bar-exact: #2ea44f; --bar-near: #0366d6;
}
* { box-sizing: border-box; }
body { font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
       color: var(--fg); background: var(--bg); margin: 0; padding: 0; }
header { padding: 24px 32px; border-bottom: 1px solid var(--border); background: white; }
header h1 { margin: 0 0 12px; font-size: 22px; }
main { max-width: 1280px; margin: 0 auto; padding: 24px 32px; }
section { margin-bottom: 32px; }
h2 { font-size: 18px; margin: 0 0 12px; padding-bottom: 6px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; }
h3 { font-size: 14px; margin: 12px 0 4px; color: var(--accent); font-family: ui-monospace, monospace; }
.summary { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 8px; margin: 0; }
.summary dt { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: var(--muted); }
.summary dd { margin: 0 0 8px; font-weight: 600; }
table { width: 100%; border-collapse: collapse; font-size: 13px; }
th, td { padding: 6px 10px; text-align: left; border-bottom: 1px solid var(--border); }
th { background: white; font-weight: 600; color: var(--muted); user-select: none; }
th[data-sort]:hover { color: var(--accent); }
th.sorted-asc::after  { content: ' ▲'; font-size: 10px; }
th.sorted-desc::after { content: ' ▼'; font-size: 10px; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.exact { background: #d4edda; color: #155724; padding: 1px 6px; border-radius: 3px; font-size: 11px; }
.signature, .src, .diff { background: white; border: 1px solid var(--border); border-radius: 6px;
                          padding: 12px; overflow: auto; font: 12px/1.5 ui-monospace, monospace; }
.members { display: grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap: 16px; }
.member .meta { color: var(--muted); font-size: 12px; margin: 0 0 6px; }
.diff .add { background: var(--add); display: block; }
.diff .del { background: var(--del); display: block; }
.diff .hunk { background: var(--hunk); color: var(--muted); display: block; }
.holes code { background: white; border: 1px solid var(--border); padding: 1px 4px; border-radius: 3px; }
.holes input { font-family: monospace; padding: 2px 6px; border: 1px solid var(--border); border-radius: 4px; min-width: 8rem; }
.hole-help { color: var(--muted); font-size: 0.92em; margin-top: 0.5rem; }
.hole-actions { margin-top: 0.6rem; }
.hole-actions button { padding: 4px 10px; border: 1px solid var(--border); border-radius: 4px; background: white; cursor: pointer; }
.hole-actions button:hover { background: var(--bg); }
.copy-status { color: var(--accent); margin-left: 0.6rem; font-size: 0.9em; }
/* once-104: a rejected clipboard write must read as a failure, not as an
   unstyled word — the .failed class rides the honest verdict from app.js. */
.copy-status.failed { color: #d73a49; font-weight: 600; }
.hole-optional_block { background: #fffbeb; }
.hole-optional_block td { border-bottom-color: #fde68a; }
.absent { color: #d97706; font-style: italic; }
.unfetched { color: var(--muted); font-style: italic; }
.gap { color: #9ca3af; font-style: italic; }
.badge { display: inline-block; padding: 1px 6px; border-radius: 3px; font-size: 11px; margin-left: 6px; }
.badge.optional { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
.badge.unfetched { margin-left: 0; font-style: normal; background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }

/* Controls bar */
.controls { display: flex; gap: 16px; align-items: center; margin: 12px 0; }
.controls input[type=search] {
  padding: 6px 10px; font-size: 13px; border: 1px solid var(--border);
  border-radius: 4px; flex: 0 0 360px; background: white;
}
.controls .hint { color: var(--muted); font-size: 12px; }

/* Minimap (cluster impact distribution) */
.minimap .bars { display: flex; align-items: flex-end; gap: 2px; height: 64px;
                 padding: 8px; background: white; border: 1px solid var(--border); border-radius: 6px; }
.minimap .bar { flex: 1; min-width: 4px; background: var(--bar-near); border-radius: 2px 2px 0 0;
                transition: filter 0.15s; }
.minimap .bar:hover { filter: brightness(1.2); outline: 1px solid var(--accent); }
.minimap .bar.exact { background: var(--bar-exact); }
.minimap .hint { color: var(--muted); font-size: 12px; margin: 6px 0 0; }

/* Copy buttons */
button.copy {
  border: 1px solid var(--border); background: white; color: var(--muted);
  font: inherit; cursor: pointer; padding: 2px 8px; border-radius: 4px;
}
button.copy:hover { color: var(--accent); border-color: var(--accent); }

/* once-104: honest absence affordances — the empty-state sentence and the
   null-signature marker are styled to read as states, not as missing UI. */
.empty-state td { text-align: center; color: var(--muted); font-style: italic; padding: 16px 10px; }
.no-signature { color: var(--muted); font-style: italic; }

/* Inline syntax highlighting */
.signature .k, .src .k { color: var(--kw); font-weight: 600; }
.signature .s, .src .s { color: var(--str); }
.signature .c, .src .c { color: var(--comment); font-style: italic; }
.signature .n, .src .n { color: var(--num); }
CSS;
    }
}
