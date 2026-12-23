<?php
declare(strict_types=1);

namespace Phpdup\Tui;

use Phpdup\Pipeline\Stage;
use Phpdup\Reporting\ClusterSort;
use Phpdup\Util\ControlText;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * UI-only state for the phpdup TUI.
 *
 * Kept separate from {@see \Phpdup\Pipeline\PipelineState} so analysis state
 * is unaware of any rendering concerns and the renderer doesn't carry domain data.
 *
 * This class is also the single display-string boundary for the TUI: every
 * scanned-derived label, toast or excerpt entering a terminal cell passes
 * {@see self::displayLabel()}, which consumes the shared
 * {@see ControlText} venue (php-dup-finder-once-024, ViewState leg) — forge
 * and terminal-only control bytes AND the invisible-format Cf-class both
 * render visibly there (php-dup-finder-once-144). Theme
 * styling crossing the same boundary is governed by {@see self::trustedStyle()}
 * — the only style channel the layout engine's sanitizer leaves alive
 * (php-dup-finder-once-072).
 *
 * All cell math runs through sugar-core's {@see Width} util — the same
 * grapheme-cluster, East-Asian-wide, emoji-aware measure the rest of the
 * SugarCraft stack (and sugar-flexbox itself) lays out with — so the model's
 * budgets and the renderer's painting agree on what a "column" is
 * (php-dup-finder-once-070, ViewState leg).
 */
final class ViewState
{
    /**
     * Sort keys the user can cycle through with the `t` key. Aligned with
     * {@see ClusterSort::ALL_KEYS} so the TUI uses the same vocabulary as
     * the CLI `--sort` flag.
     */
    public const SORT_CYCLE = [
        ClusterSort::KEY_IMPACT,
        ClusterSort::KEY_MEMBERS,
        ClusterSort::KEY_BLOCK_SIZE,
        ClusterSort::KEY_LINES,
        ClusterSort::KEY_SIMILARITY,
        ClusterSort::KEY_CONFIDENCE,
        ClusterSort::KEY_NAME,
    ];

    // Backwards-compatible aliases — kept so existing tests / callers
    // referring to ViewState::SORT_IMPACT etc. keep working.
    public const SORT_IMPACT     = ClusterSort::KEY_IMPACT;
    public const SORT_SIMILARITY = ClusterSort::KEY_SIMILARITY;
    public const SORT_NAME       = ClusterSort::KEY_NAME;
    public const SORT_MEMBERS    = ClusterSort::KEY_MEMBERS;

    /** Index into the four pipeline stage panes (Scanning/Preprocessing/Clustering/Refactoring). */
    public int $focusedPaneIndex = 0;

    /** ID of cluster shown in expanded detail view, or null when closed. */
    public ?string $detailClusterId = null;

    public string $sortMode = ClusterSort::KEY_IMPACT;

    /** Direction toggled by `T` (shift-t). */
    public string $sortDirection = ClusterSort::DIRECTION_DESC;

    public bool $helpExpanded = false;

    /** Seconds a toast stays paintable after enqueue — the time-box of the render. */
    public const TOAST_TTL_SECONDS = 5.0;

    /** Hard count ceiling on the queue: sustained failure tops out here, never grows. */
    public const TOAST_QUEUE_CEILING = 5;

    /**
     * One-line toast queue, oldest first. Each entry is display-safe text
     * stamped with its enqueue time: {@see self::pushToast()} bounds the
     * count at {@see self::TOAST_QUEUE_CEILING} and the renderer drains the
     * aged rows through {@see self::drainToasts()} — the queue's write-only
     * era ended with php-dup-finder-once-132.
     *
     * @var list<array{text:string, at:float}>
     */
    public array $toastQueue = [];

    public int $cols = 80;
    public int $rows = 24;

    public bool $analysisComplete = false;

    /** @return list<Stage> The four stages users can focus, in display order. */
    public static function focusablePanes(): array
    {
        return [Stage::Scanning, Stage::Preprocessing, Stage::Clustering, Stage::Refactoring];
    }

    public function focusedStage(): Stage
    {
        $panes = self::focusablePanes();
        return $panes[$this->focusedPaneIndex % count($panes)];
    }

    public function cyclePaneFocus(int $delta): void
    {
        $count = count(self::focusablePanes());
        $this->focusedPaneIndex = (($this->focusedPaneIndex + $delta) % $count + $count) % $count;
    }

    /**
     * Cycle to the next sort key in {@see SORT_CYCLE}. Direction is unchanged.
     * Defaults back to the first key when the current mode is somehow off-list.
     */
    public function cycleSortMode(): void
    {
        $idx = array_search($this->sortMode, self::SORT_CYCLE, true);
        if ($idx === false) {
            $this->sortMode = self::SORT_CYCLE[0];
            return;
        }
        $this->sortMode = self::SORT_CYCLE[($idx + 1) % count(self::SORT_CYCLE)];
    }

    /** Toggle between asc and desc — bound to `T` (shift-t) in PhpdupModel. */
    public function toggleSortDirection(): void
    {
        $this->sortDirection = $this->sortDirection === ClusterSort::DIRECTION_DESC
            ? ClusterSort::DIRECTION_ASC
            : ClusterSort::DIRECTION_DESC;
    }

    /**
     * The sort specification for the current view state — the single door
     * where TUI sort state meets cluster order. PhpdupModel's detail
     * navigation ({@see PhpdupModel::sortedClusters()}) is its production
     * consumer: the `t`/`T` keys re-shape the order Enter/←/→ walk, which
     * is what makes the advertised sort affordance real instead of dead
     * (php-dup-finder-once-071).
     */
    public function clusterSort(): ClusterSort
    {
        return new ClusterSort($this->sortMode, $this->sortDirection);
    }

    /**
     * Every C0 control byte plus DEL — the byte class a terminal cell must
     * never carry raw (php-dup-finder-once-024). Superset of
     * {@see ControlText::FORGE_BYTES}: a device is driven by far more than
     * the four stream-forging bytes — BEL (0x07) rings the bell, any CSI
     * fragment relocates the cursor, and a raw TAB makes column math a lie.
     */
    private const C0_DEL_BYTES =
        "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F" .
        "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * Single-pass C1-band screen — the TUI mirror of the shared home's arm
     * (php-dup-finder-engine-014 / ControlText::C1_PATTERN, pinned to stay
     * spelling-identical by ViewStateTest's cross-door belt), widened onto
     * the terminal-cell door by php-dup-finder-once-019.
     *
     *  - `\xc2([\x80-\x9f])` — U+0080–U+009F in canonical UTF-8 (the
     *    `c29b` the finding names reaching renderBody + status legs).
     *  - the three well-formed multibyte limbs — consumed and returned
     *    untouched, so 0x80–0x9F continuation bytes inside legitimate
     *    names (CJK, Cyrillic, the euro sign) are never collateral.
     *  - `([\x80-\x9f])` — a stray C1 byte no valid lead claimed: raw CSI
     *    0x9B (ESC and `[` fused), OSC 0x9D, DCS 0x90, APC 0x9F.
     *
     * No `/u` modifier, fail-closed like both parent doors: malformed
     * residue becomes a visible marker, well-formed text cannot. The
     * marker grammar is the eng-18 arm's own — `sprintf('<U+%04X>')` —
     * so the same hostile byte reads identically on the report surface
     * and on screen.
     */
    private const C1_PATTERN =
        '/\xc2([\x80-\x9f])'
        . '|[\xc2-\xdf][\x80-\xbf]'
        . '|[\xe0-\xef][\x80-\xbf]{2}'
        . '|[\xf0-\xf4][\x80-\xbf]{3}'
        . '|([\x80-\x9f])/';

    /** Ellipsis closing a clipped display run (one cell under {@see Width}). */
    private const ELLIPSIS = '…';

    /** @var array<string,string>|null single control byte => caret notation, derived once from C0_DEL_BYTES */
    private static ?array $caretMap = null;

    /**
     * Display scrub for an untrusted string entering a terminal cell.
     *
     * Three byte-classes cross this door. The four stream-forging bytes go
     * through the central {@see ControlText} substitute arm — the same
     * rendering output-S19's CLI boundary chose, so the same hostile byte
     * looks identical in the report and on screen. The remaining C0/DEL
     * bytes are the terminal-only residue ControlText deliberately excuses
     * for line-oriented formats; they render as printable caret notation
     * (`^G` for BEL, `^I` for TAB) so an attack stays visible instead of
     * merely inert.
     *
     * The C1 band (U+0080–U+009F, in either byte-spelling — raw 0x9B or the
     * UTF-8 pair `\xc2\x9b`) is a control class the C0 sweep and the Cf
     * oracle both wave through, yet a raw 0x9B is CSI itself: a crafted
     * Latin-1 file name could relocate the cursor or clear the screen
     * without ever writing an ESC (php-dup-finder-once-019). It renders as
     * visible `<U+00XX>` markers through the eng-14 mirror arm above — the
     * substituted-mark spelling is byte-identical to the shared
     * {@see ControlText} door, pinned by the cross-belt in ViewStateTest.
     *
     * And the Cf-class — bidi overrides/embeddings/isolates, zero-width
     * space/joiners, word joiner, BOM — is NOT a control byte, so no sweep
     * above can see it, yet it rewrites what a name SAYS while hiding
     * itself: an RLO paints the rest of the run reversed (the "Trojan
     * Source" row), a ZWSP makes two different names look identical. They
     * render as visible `<U+XXXX>` markers through the shared
     * {@see ControlText} Cf arm (php-dup-finder-once-144) — sugar-core's
     * Sanitize oracle as the policy, two tiers intact: the always-marked
     * overrides, and the conditional joiners so a ZWJ inside a family
     * emoji stays alive while `pay\u{200D}pal` is caught. Clean text passes
     * through byte-identical; the composition order (control sweep first,
     * invisible mark after) is the oracle's own.
     */
    public static function displaySafe(string $text): string
    {
        $carriesC0 = strcspn($text, self::C0_DEL_BYTES) !== strlen($text);
        $carriesC1 = self::carriesC1Band($text);
        if (!$carriesC0 && !$carriesC1 && !ControlText::containsInvisibleFormatting($text)) {
            return $text;
        }
        $scrubbed = $carriesC0
            ? strtr(ControlText::substitute($text), self::caretMap())
            : $text;
        if ($carriesC1) {
            $scrubbed = self::sweepC1Band($scrubbed);
        }
        return ControlText::markInvisibleFormatting($scrubbed);
    }

    /**
     * Display-cell width of already-safe text — the canonical count.
     *
     * Delegates to sugar-core's {@see Width::string()}, the grapheme-cluster
     * measure the whole SugarCraft stack paints with: CJK 2 cells, combining
     * marks 0, emoji ZWJ sequences one cluster. `mb_strwidth` (per-codepoint)
     * and `mb_strlen` (codepoints) disagree with the terminal on all three and
     * are the desync this door closes (php-dup-finder-once-070).
     */
    public static function displayWidth(string $displayText): int
    {
        return Width::string($displayText);
    }

    /**
     * Cell budget for one region inside a viewport — a clamp that CLAMPS.
     *
     * The layout bug class this replaces (once-070): guards written as
     * `max(60, $cols)` inflate the layout past a small terminal — a floor
     * where a ceiling was meant, so 40-col screens got 60-col rows that the
     * terminal wrapped into border-tear. The honest shape is min(): never
     * more than the viewport minus the region's fixed overhead, never more
     * than the region's ideal, and never less than one cell (a 1-cell run
     * still renders a visible ellipsis instead of vanishing).
     */
    public static function regionBudget(int $viewportCells, int $overheadCells, int $idealCells): int
    {
        $usable = $viewportCells - $overheadCells;
        return max(1, min($usable, $idealCells));
    }

    /**
     * Clip an already display-safe string to a display-cell budget.
     *
     * The caller must pass text that went through {@see self::displaySafe()}
     * (caret notation is 2 cells long); this is what lets the renderer escape
     * first and then lay out, instead of slicing escape bytes mid-notation —
     * the compounding bug class the UPSTREAM scout flagged (UP-04). Result
     * occupies at most $maxCells columns; a clipped run ends in one ellipsis
     * cell. Cuts land on grapheme-cluster boundaries: a wide glyph is never
     * split and a combining mark never strands from its base
     * (php-dup-finder-once-070 — widths count in cells, not codepoints).
     */
    public static function clipToCells(string $displayText, int $maxCells): string
    {
        if ($maxCells <= 0) {
            return '';
        }
        if (Width::string($displayText) <= $maxCells) {
            return $displayText;
        }
        if ($maxCells === 1) {
            return self::ELLIPSIS;
        }

        $budget = $maxCells - Width::string(self::ELLIPSIS);
        $used   = 0;
        $out    = '';
        $length = strlen($displayText);
        for ($i = 0; $i < $length;) {
            $cluster = Width::nextCluster($displayText, $i);
            $cells   = Width::string($cluster);
            if ($used + $cells > $budget) {
                break;
            }
            $out  .= $cluster;
            $used += $cells;
            $i    += strlen($cluster);
        }
        return $out . self::ELLIPSIS;
    }

    /**
     * Full boundary for a scanned-derived label about to occupy a terminal
     * cell: escape first, then measure — width math always runs on
     * display-cells AFTER escaping (php-dup-finder-once-024 acceptance).
     */
    public static function displayLabel(string $text, int $maxCells): string
    {
        return self::clipToCells(self::displaySafe($text), $maxCells);
    }

    /**
     * The trusted-span seam between sugar Style composition and the FlexBox
     * layout border (php-dup-finder-once-072).
     *
     * `FlexBox` runs every item LINE through `Sanitize::untrusted` before
     * painting it, which strips any SGR embedded in the content — a theme
     * style rendered into the string arrives monochrome. The one channel
     * whose colour survives that border is `FlexItem::withStyle()`: its
     * parameters are applied AFTER the strip and admitted only as a bare
     * digits-and-semicolons string. So styling must be carried as data
     * through that door, never smuggled inline through the sanitized span.
     *
     * This is the derivation: probe the Style with an empty render (a sugar
     * Style composes exactly its opening SGR runs plus one reset for empty
     * content) and fold the runs into the single parameter string the
     * channel admits — `render('')` of the bold-blue style yields
     * `ESC[1m ESC[38;2;…m ESC[0m` and folds to `1;38;2;…`, byte-equivalent
     * in effect to the terminal. A plain (no-op) theme renders nothing and
     * yields `''` — the honest "no style" answer, so plain-mode pins stay
     * byte-identical. Any shape that cannot fold — a hyperlink OSC, a
     * sub-parameterised underline, a stray byte — fails SAFE to `''`:
     * monochrome paint beats a throw at repaint time (the once-075 lesson:
     * a failure inside rendering must never crash the run it decorates).
     *
     * shell-S14 (php-dup-finder-shell-013): the fold is memoized per STYLE
     * IDENTITY. Keying rationale: a sugar `Style` is a final, fully
     * readonly value object — `render('')` consults nothing but the
     * instance's own state, so for one object the derived parameter string
     * is invariant for its lifetime. Identity (the WeakMap slot) is the
     * sound key; value-keying would need a composition hash the class does
     * not publish, and two equal-composition objects deriving separate
     * entries costs nothing (each pays exactly one probe render, ever).
     * Invalidation law: there is NONE to have — entries can only go stale
     * if a Style could mutate after derivation, which readonly promotion
     * forbids; the WeakMap drops entries when the Style itself dies, and
     * every theme slot in {@see \Phpdup\Tui\TuiRunner::resolveTheme()} is
     * built once per boot and shared by all panes all run, so the live
     * working set is the (tiny) theme. The map is process-static because
     * the derivation it caches is a pure function of the key — the same
     * answer any ViewState instance would compute; nothing per-instance
     * leaks across the seam. {@see self::trustedStyleDerivations()} counts
     * MISS derivations only, giving tests (and the S14 benchmark) an
     * observable memo-hit seam.
     */
    public static function trustedStyle(Style $style): string
    {
        $memo = self::$trustedStyleMemo ??= new \WeakMap();
        if ($memo->offsetExists($style)) {
            return $memo[$style];
        }
        self::$trustedStyleDerivations++;
        return $memo[$style] = self::deriveTrustedStyle($style);
    }

    /** shell-S14: probe-derivations performed (cache MISSES only) — memo-hit seam. */
    public static function trustedStyleDerivations(): int
    {
        return self::$trustedStyleDerivations;
    }

    /** @var \WeakMap<Style, string>|null */
    private static ?\WeakMap $trustedStyleMemo = null;

    private static int $trustedStyleDerivations = 0;

    /** The one probe render + fold per Style identity (see trustedStyle). */
    private static function deriveTrustedStyle(Style $style): string
    {
        $probe = $style->render('');
        if ($probe === '') {
            return '';
        }
        // Expected shape: ( CSI <params> m )+ followed by exactly one reset.
        $reset = "\x1b[0m";
        if (strlen($probe) <= strlen($reset) || !str_ends_with($probe, $reset)) {
            return '';
        }
        $runs   = substr($probe, 0, strlen($probe) - strlen($reset));
        $params = [];
        while ($runs !== '') {
            if (preg_match('/\A\x1b\[([0-9;]*)m/', $runs, $m) !== 1) {
                return '';
            }
            if ($m[1] !== '') {
                $params[] = $m[1];
            }
            $runs = substr($runs, strlen($m[0]));
        }
        return implode(';', $params);
    }

    /**
     * Singular-at-one count phrase for a prose headline surface — the local
     * door for the once-120 U-11 grammar law (once-S96). {@see \Phpdup\Util\CountPhrase}
     * is the canonical home of this rule (3af5499), but it carries only
     * files(); the cluster/block nouns the finish state renders are outside
     * this step's locks, so the identical law is applied here rather than
     * silently violating it. Labelled columnar lines keep fixed header nouns
     * and stay plural — this serves the headline banner and verdict only.
     *
     * @param int    $count the number in front of the noun
     * @param string $noun  singular noun, e.g. 'cluster'
     */
    public static function countNoun(int $count, string $noun): string
    {
        return sprintf('%d %s', $count, $count === 1 ? $noun : $noun . 's');
    }

    /** "N cluster(s)" headline phrase, singular exactly at one (once-120 U-11). */
    public static function clusters(int $count): string
    {
        return self::countNoun($count, 'cluster');
    }

    /** "N block(s)" headline phrase, singular exactly at one (once-120 U-11). */
    public static function blocks(int $count): string
    {
        return self::countNoun($count, 'block');
    }

    /**
     * Guarded enqueue for the one-line toast queue: the message is
     * display-sanitized and clipped to the current viewport width on the way
     * in, so a scanned path or exception text can never drive the terminal
     * later, at paint time. The entry is stamped with the caller's $now —
     * the model's injected clock is the time source; ViewState never reads
     * one — and the queue is trimmed to {@see self::TOAST_QUEUE_CEILING}
     * with the newest winning, which is the count-bound that closes
     * watch-mode's unbounded growth (php-dup-finder-once-132). Direct writes
     * to {@see self::$toastQueue} bypass this door and are the residual the
     * PhpdupModel wiring closes.
     */
    public function pushToast(string $message, float $now): void
    {
        $this->toastQueue[] = [
            'text' => self::displayLabel($message, max(1, $this->cols)),
            'at'   => $now,
        ];
        $excess = count($this->toastQueue) - self::TOAST_QUEUE_CEILING;
        if ($excess <= 0) {
            return;
        }
        array_splice($this->toastQueue, 0, $excess);
    }

    /**
     * Paint-time drain (php-dup-finder-once-132): entries whose display
     * window has closed are EVICTED, not merely hidden, and the surviving
     * texts return oldest-first for the renderer. A survivor stays queued —
     * the toast is time-boxed, not consume-once — so repeated paints inside
     * the window show the same row, while memory stops being responsible
     * for anything already too old to see.
     *
     * @return list<string>
     */
    public function drainToasts(float $now): array
    {
        if ($this->toastQueue === []) {
            return [];
        }
        $survivors = [];
        $texts     = [];
        foreach ($this->toastQueue as $toast) {
            if ($now - $toast['at'] >= self::TOAST_TTL_SECONDS) {
                continue;
            }
            $survivors[] = $toast;
            $texts[]     = $toast['text'];
        }
        $this->toastQueue = $survivors;
        return $texts;
    }

    /**
     * The min-TTL redraw schedule (php-dup-finder-once-196): seconds until
     * the EARLIEST queued toast leaves its display window — the one paint
     * the queue still owes. {@see self::drainToasts()} evicts only inside a
     * paint, and once-S72 ended the repaint chain at completion/halt, so
     * the final breadcrumb (typically the halt toast itself) aged only in
     * memory while the screen kept it up as live state. A host that
     * schedules one repaint at this boundary makes the eviction visible;
     * already-aged entries clamp the answer to 0.0 (the repaint is owed
     * NOW). Null only while the queue is empty — nothing pending, nothing
     * scheduled. ViewState does the arithmetic; the caller owns the clock
     * and the Cmd channel, exactly the split {@see self::pushToast()} uses.
     */
    public function toastRedrawDelay(float $now): ?float
    {
        if ($this->toastQueue === []) {
            return null;
        }
        $soonest = PHP_FLOAT_MAX;
        foreach ($this->toastQueue as $toast) {
            $soonest = min($soonest, $toast['at'] + self::TOAST_TTL_SECONDS - $now);
        }
        return max(0.0, $soonest);
    }

    /**
     * Cell budget of each item in an all-ratio-1 flex row — the faithful
     * mirror of the {@see \SugarCraft\Flexbox\Flex\FlexBox} sum contract
     * (effective gap, floor share, leftover cells dealt one each to the
     * leading items) that the four-pane dashboard lays out with. The model
     * needs each pane's REAL allocation to clip its tab label at OUR door:
     * FlexBox's own overflow cut is an ellipsis-free hard truncate
     * (php-dup-finder-once-203). ViewStateTest pins this mirror against the
     * live vendor arithmetic, so vendor drift fails loud here rather than
     * silently mis-budgeting the clip.
     *
     * @return list<int> one width per item, left to right
     */
    public static function rowAllocations(int $totalWidth, int $count, int $gap): array
    {
        if ($count <= 0) {
            return [];
        }
        $effective = $count < 2
            ? 0
            : min($gap, max(0, intdiv($totalWidth - $count, $count - 1)));
        $usable = $totalWidth - $effective * ($count - 1);
        if ($usable <= 0) {
            // The pool cannot pay — the vendor keeps every flex item at one
            // cell and lets the renderer's final clamp contain the overflow.
            return array_fill(0, $count, 1);
        }
        $base     = intdiv($usable, $count);
        $leftover = $usable - $base * $count;
        $widths   = [];
        for ($i = 0; $i < $count; $i++) {
            $widths[] = $base + ($i < $leftover ? 1 : 0);
        }
        return $widths;
    }

    /**
     * Cheap byte-level gate for {@see self::sweepC1Band()}: could this text
     * carry a C1-band byte (either spelling — a stray 0x80–0x9F always
     * contains one)? Deliberately over-answers YES for well-formed
     * multibyte whose continuation bytes ride the band (東京 is E6 9D B1):
     * the sweep then runs over text its guard limbs return untouched, the
     * same safe direction the {@see ControlText} doors document. A false
     * negative for a real band byte is arithmetically excluded — both
     * marking limbs match only band bytes.
     */
    private static function carriesC1Band(string $text): bool
    {
        return preg_match('/[\x80-\x9f]/', $text) === 1;
    }

    /**
     * C1 sweep arm — the eng-14 {@see ControlText} mirror, mark grammar
     * `sprintf('<U+%04X>')` copied verbatim so both spellings of U+009B
     * converge on the one visible `<U+009B>` reading. The substitute and
     * caret arms ahead of it touch no 0x80–0x9F byte (forge bytes become
     * U+FFFD = EF BF BD, above the band; caret notation is pure ASCII),
     * so running the sweep last in the control stage is order-neutral.
     */
    private static function sweepC1Band(string $text): string
    {
        $swept = preg_replace_callback(
            self::C1_PATTERN,
            static fn(array $m): string => match (true) {
                ($m[1] ?? '') !== '' => sprintf('<U+%04X>', ord($m[1])),
                ($m[2] ?? '') !== '' => sprintf('<U+%04X>', ord($m[2])),
                default => $m[0],
            },
            $text,
        );
        if ($swept === null) {
            // A sanitizer that answered with the UNSCRUBBED text on a PCRE
            // internal error would launder the finding back in; fail loud
            // like the shared home's arm instead.
            throw new \RuntimeException('phpdup: ViewState C1 sweep failed: ' . preg_last_error_msg());
        }
        return $swept;
    }

    /**
     * @return array<string,string> single-byte key => '^X' caret notation
     *                              for every byte in C0_DEL_BYTES (string
     *                              keys: strtr casts int keys to decimal,
     *                              which would replace digits instead)
     */
    private static function caretMap(): array
    {
        if (self::$caretMap !== null) {
            return self::$caretMap;
        }
        $map = [];
        foreach (mb_str_split(self::C0_DEL_BYTES, 1, 'UTF-8') as $byte) {
            $ord = ord($byte);
            // PS/ISO 646 caret convention: control b (0x00-0x1F) shows as
            // '@'..'_' after '^'; DEL (0x7F) folds to '^?'.
            $map[$byte] = '^' . chr($ord === 0x7F ? 0x3F : $ord + 0x40);
        }
        return self::$caretMap = $map;
    }
}
