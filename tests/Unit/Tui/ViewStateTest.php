<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\CandidateBudgetException;
use Phpdup\Clustering\Cluster;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Tui\Msg\StagePumpedMsg;
use Phpdup\Tui\PhpdupModel;
use Phpdup\Tui\TuiRunner;
use Phpdup\Tui\ViewState;
use Phpdup\Util\ControlText;
use Phpdup\Util\CountPhrase;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Flexbox\Flex\FlexBox;
use SugarCraft\Flexbox\Flex\FlexItem;

final class ViewStateTest extends TestCase
{
    public function testFocusableStagesAreTheFourPipelineStages(): void
    {
        $this->assertSame(
            [Stage::Scanning, Stage::Preprocessing, Stage::Clustering, Stage::Refactoring],
            ViewState::focusablePanes(),
        );
    }

    public function testCyclePaneFocusForwardWraps(): void
    {
        $vs = new ViewState();
        for ($i = 0; $i < count(ViewState::focusablePanes()); $i++) {
            $vs->cyclePaneFocus(1);
        }
        $this->assertSame(0, $vs->focusedPaneIndex);
    }

    public function testCyclePaneFocusBackwardFromZero(): void
    {
        $vs = new ViewState();
        $vs->cyclePaneFocus(-1);
        $this->assertSame(count(ViewState::focusablePanes()) - 1, $vs->focusedPaneIndex);
        $this->assertSame(Stage::Refactoring, $vs->focusedStage());
    }

    public function testCycleSortModeWalksAllKeysAndReturnsToImpact(): void
    {
        $vs = new ViewState();
        $this->assertSame(ViewState::SORT_IMPACT, $vs->sortMode, 'starts at impact');

        $seen = [$vs->sortMode];
        for ($i = 0; $i < count(ViewState::SORT_CYCLE) - 1; $i++) {
            $vs->cycleSortMode();
            $seen[] = $vs->sortMode;
        }
        $this->assertSame(ViewState::SORT_CYCLE, $seen, 'cycles through every key in declared order');

        $vs->cycleSortMode();
        $this->assertSame(ViewState::SORT_IMPACT, $vs->sortMode, 'wraps back to first');
    }

    public function testCycleSortModeRecoversFromOffListValue(): void
    {
        $vs = new ViewState();
        $vs->sortMode = 'totally-not-a-real-key';
        $vs->cycleSortMode();
        $this->assertSame(ViewState::SORT_CYCLE[0], $vs->sortMode);
    }

    public function testToggleSortDirectionAlternatesAscDesc(): void
    {
        $vs = new ViewState();
        $this->assertSame('desc', $vs->sortDirection, 'defaults to desc');
        $vs->toggleSortDirection();
        $this->assertSame('asc', $vs->sortDirection);
        $vs->toggleSortDirection();
        $this->assertSame('desc', $vs->sortDirection);
    }

    public function testClusterSortReflectsCurrentModeAndDirection(): void
    {
        $vs = new ViewState();
        $vs->sortMode = ViewState::SORT_MEMBERS;
        $vs->toggleSortDirection(); // → asc

        $cs = $vs->clusterSort();
        $this->assertSame('members', $cs->key);
        $this->assertSame('asc', $cs->direction);
    }

    public function testFocusedStageReflectsIndex(): void
    {
        $vs = new ViewState();
        $vs->focusedPaneIndex = 2;
        $this->assertSame(Stage::Clustering, $vs->focusedStage());
    }

    // ---- php-dup-finder-once-024: TUI control-char display boundary ----

    public function testDisplaySafeLeavesCleanTextByteIdentical(): void
    {
        $this->assertSame(
            'app/Model/User.php',
            ViewState::displaySafe('app/Model/User.php'),
            'a label with no control bytes must pass through untouched',
        );
    }

    public function testTerminalOnlyControlBytesRenderAsCaretNotation(): void
    {
        // BEL (0x07) and TAB (0x09) are legal-ish report bytes ControlText
        // excuses but drive/tear a terminal cell — they must show as caret.
        $this->assertSame('a^Gb', ViewState::displaySafe("a\x07b"));
        $this->assertSame('a^Ib', ViewState::displaySafe("a\tb"));
        $this->assertSame('a^?b', ViewState::displaySafe("a\x7fb"));
        $this->assertStringNotContainsString("\x07", ViewState::displaySafe("a\x07b"));
    }

    public function testForgeBytesGoThroughTheSharedControlTextVenue(): void
    {
        // The four stream-forging bytes (ESC here) take ControlText's
        // substitute arm — identical rendering to the output-S19 CLI scrub,
        // NOT a second forked caret sanitizer.
        $this->assertSame(
            ControlText::SUBSTITUTE . '[41m',
            ViewState::displaySafe("\x1b[41m"),
        );
        $this->assertStringNotContainsString("\x1b", ViewState::displaySafe("\x1b[41m"));

        $this->assertSame(
            'a' . ControlText::SUBSTITUTE . 'b^Lc'
                . ControlText::SUBSTITUTE . 'd^Ge',
            ViewState::displaySafe("a\x00b\x0cc\x0dd\x07e"),
            'NUL/CR take the substitute arm (one visible replacement char each); FF and BEL stay caret notation',
        );
    }

    public function testClipToCellsRunsOnDisplayCellsOfSafeText(): void
    {
        $this->assertSame('', ViewState::clipToCells('abc', 0));
        $this->assertSame('…', ViewState::clipToCells('abc', 1));
        $this->assertSame('abcde', ViewState::clipToCells('abcde', 5));
        $this->assertSame('ab…', ViewState::clipToCells('abcde', 3));
        $this->assertSame(3, mb_strwidth(ViewState::clipToCells('abcde', 3), 'UTF-8'));
    }

    public function testWidthMathRunsAfterEscapingNotOnRawBytes(): void
    {
        $raw = 'user' . "\x07" . 'name';      // 9 raw bytes, 10 escaped cells
        $this->assertSame(
            'user^Gname',
            ViewState::displayLabel($raw, 10),
            'a label that fits AFTER escaping passes whole — no premature ellipsis',
        );

        $clipped = ViewState::displayLabel($raw, 9);
        $this->assertStringNotContainsString("\x07", $clipped, 'no raw control byte survives the boundary');
        $this->assertLessThanOrEqual(9, mb_strwidth($clipped, 'UTF-8'), 'column budget honored on escaped cells');
        $this->assertStringEndsWith('…', $clipped, 'clipping ran on the escaped (grown) width, not the raw bytes');

        // The bug class: measuring the raw 9 bytes against a 9-cell budget
        // would have emitted the raw BEL un-truncated. Escape-first does not.
        $this->assertSame('user^Gna…', $clipped);
    }

    public function testDisplayLabelPreservesColumnsForCleanLabels(): void
    {
        $this->assertSame(
            'app/Model/User.php',
            ViewState::displayLabel('app/Model/User.php', 80),
            'a clean in-budget label is byte-for-byte unchanged',
        );
    }

    // ---- php-dup-finder-once-144: Cf-class (bidi/zero-width) rejection ----

    /**
     * The acceptance fixture: a name carrying U+202E (RIGHT-TO-LEFT
     * OVERRIDE) paints the rest of the run backwards — the row lies about
     * what it says ("Trojan Source"). The boundary must render the
     * override as a visible marker, never let it move the terminal's
     * cursor model.
     */
    public function testBidiOverrideRendersAsVisibleMarker(): void
    {
        $this->assertSame(
            'pay<U+202E>pal.php',
            ViewState::displaySafe("pay\u{202E}pal.php"),
            'the override shows itself; the name text around it survives byte-for-byte',
        );
    }

    /**
     * Zero-width space and word joiner (always tier) make two different
     * names look identical — both must show.
     */
    public function testZeroWidthAlwaysTierRendersVisibly(): void
    {
        $this->assertSame('user<U+200B>name', ViewState::displaySafe("user\u{200B}name"));
        $this->assertSame('a<U+2060>b', ViewState::displaySafe("a\u{2060}b"));
        $this->assertSame('<U+FEFF>bom-head', ViewState::displaySafe("\u{FEFF}bom-head"),
            'a BOM mid-string is the invisible hitch, not a byte-order signal');
        $this->assertSame('<U+2066>iso<U+2069>', ViewState::displaySafe("\u{2066}iso\u{2069}"),
            'the isolates of UAX #9 take the same visible door');
    }

    /**
     * The oracle's two-tier posture (reference: sugar-core
     * Sanitize::markInvisibleFormatting): a joiner after ASCII is the
     * spoofing case — marked; a joiner inside an emoji sequence is
     * legitimate spelling — it survives. Both arms hold through the
     * display boundary; flat marking of every ZWJ would repaint every
     * family glyph with an 8-cell marker and is NOT the oracle's answer.
     */
    public function testConditionalJoinerTierMatchesOraclePosture(): void
    {
        $this->assertSame('pay<U+200D>pal', ViewState::displaySafe("pay\u{200D}pal"),
            'ZWJ after ASCII is the spoofing case — visibly rejected');

        $family = "\u{1F469}\u{200D}\u{1F4BB}.php";
        $this->assertSame($family, ViewState::displaySafe($family),
            'ZWJ inside a family emoji is spelling — byte-identical through');
    }

    /**
     * Clean text including legitimate multibyte passes byte-identical
     * through the extended gate (the gate never eats ordinary words).
     */
    public function testCfCleanMultibyteTextPassesByteIdentical(): void
    {
        foreach (['app/Model/日本語.php', 'ünïcode/файл.php', 'quote—dash…php'] as $clean) {
            $this->assertSame($clean, ViewState::displaySafe($clean));
        }
    }

    /**
     * Width math runs on the MARKED text, never the raw codepoints: the
     * raw override is a zero-width hitch, so a raw-then-clip boundary
     * would emit it whole inside a budget it never blew. Escape-first does
     * not — the 19-cell marked run clips at 12.
     */
    public function testDisplayLabelClipsAfterCfMarkerNotBefore(): void
    {
        $hostile = "pay\u{202E}pal.php";
        $this->assertSame(
            'pay<U+202E>…',
            ViewState::displayLabel($hostile, 12),
            'the marker counts its cells at the budget door — raw form would have fit un-clipped',
        );
        $this->assertStringNotContainsString("\u{202E}", ViewState::displayLabel($hostile, 30));
    }

    /**
     * Composition: control scrub first, invisible mark after (the oracle's
     * own order in untrustedForDisplay) — both legs in one hostile name.
     */
    public function testC0ScrubAndCfMarkComposeInOneRun(): void
    {
        $this->assertSame(
            '^Gadmin<U+202E>pon',
            ViewState::displaySafe("\x07admin\u{202E}pon"),
            'BEL caretizes, the override marks, neither arm disturbs the other',
        );
    }

    /**
     * Reference-oracle belt (the once-144 acceptance word 'oracle'):
     * enumerate sugar-core Sanitize's OWN category list — pulled through
     * reflection from the private map builder, so the pin tracks upstream
     * drift and fails loudly rather than silently forking — and prove
     * every listed codepoint renders visibly through the TUI door when
     * embedded in an ASCII name (the spoofing position).
     */
    public function testEveryOracleCategoryCodepointIsRejectedByTheBoundary(): void
    {
        $maps = new \ReflectionMethod(Sanitize::class, 'invisibleFormattingMaps');
        [$always, $joiners] = $maps->invoke(null);
        $this->assertNotEmpty($always + $joiners, 'the oracle must expose its tier lists');

        foreach ($always + $joiners as $utf8 => $marker) {
            $safe = ViewState::displaySafe('name' . $utf8 . 'x');
            $this->assertStringNotContainsString((string) $utf8, $safe,
                sprintf('codepoint %s survives the boundary raw', $marker));
            $this->assertStringContainsString((string) $marker, $safe,
                sprintf('codepoint %s does not render visibly', $marker));
        }
    }

    /**
     * displaySafe is idempotent — a label scrubbed twice (enqueue-time
     * and paint-time) reads the same: markers are ASCII, no Cf byte is
     * left for a second pass to re-mark.
     */
    public function testCfScrubIsIdempotent(): void
    {
        $once = ViewState::displaySafe("admin\u{202E}root\u{200B}");
        $this->assertSame($once, ViewState::displaySafe($once));
    }

    // ---- php-dup-finder-once-019: C1 band (U+0080-U+009F) in both spellings ----

    /**
     * Exact-output C1 vectors, shaped after sugar-flexbox's
     * UntrustedSanitizerC1Test table: the C1 introducers ride raw bytes and
     * their canonical UTF-8 pairs (`c29b` = U+009B, the byte the finding
     * names). Unlike the upstream STRIP door, this display door keeps the
     * payload VISIBLE (the caret-notation adjudication) — so each pin is
     * the full sanitized output: introducer marked, payload intact, not one
     * live control byte. A dead sweep satisfies none of these.
     *
     * @return array<string, array{0:string,1:string}> case label => [input, exact-expected-output]
     */
    private static function c1Vectors(): array
    {
        return [
            '8-bit CSI cursor-move (raw)'   => ["A\x9bH\x9b2Jdone", 'A<U+009B>H<U+009B>2Jdone'],
            '8-bit CSI truecolor (raw)'     => ["\x9b38;2;255;0;0mRED", '<U+009B>38;2;255;0;0mRED'],
            '8-bit CSI truncated tail'      => ["A\x9b31", 'A<U+009B>31'],
            '8-bit OSC title-set + BEL'     => ["A\x9d0;pwn\x07B", 'A<U+009D>0;pwn^GB'],
            '8-bit DCS (tmux passthrough)'  => ["A\x90tmux;evil", 'A<U+0090>tmux;evil'],
            '8-bit APC (kitty sixel)'       => ["A\x9fGkitty;evil", 'A<U+009F>Gkitty;evil'],
            '8-bit SOS'                     => ["A\x98evilbody", 'A<U+0098>evilbody'],
            '8-bit ST'                      => ["A\x9cB", 'A<U+009C>B'],
            'band floor U+0080 (raw)'       => ["\x80", '<U+0080>'],
            '8-bit CSI cursor-move (pair)'  => ["A\xc2\x9bH\xc2\x9b2Jdone", 'A<U+009B>H<U+009B>2Jdone'],
            'finding byte c29b alone'       => ["\xc2\x9b", '<U+009B>'],
            'band floor U+0080 (pair)'      => ["\xc2\x80", '<U+0080>'],
            'band top U+009F (pair)'        => ["\xc2\x9f", '<U+009F>'],
        ];
    }

    /**
     * Every vector renders fully marked and leaks nothing executable:
     * vector bodies are printable-ASCII-only inputs, so the sanitized
     * output must be printable ASCII, end to end (the flexbox belt's
     * shape — no ESC, no C0, no DEL, no surviving 8-bit band byte).
     */
    public function testDisplaySafeMarksEveryC1Vector(): void
    {
        foreach (self::c1Vectors() as $case => [$input, $expected]) {
            $out = ViewState::displaySafe($input);
            $this->assertSame($expected, $out, "displaySafe $case");
            $this->assertMatchesRegularExpression(
                '/^[\x20-\x7e]*$/D',
                $out,
                "displaySafe $case leaked a non-printable byte: " . bin2hex($out),
            );
        }
    }

    /**
     * Whole-band census in both spellings: each byte 0x80-0x9F and each
     * canonical pair C2 80-C2 9F must converge on the one `<U+00XX>`
     * reading — the finding's "both spellings reach no stream raw" at the
     * band's every door-state, not just the CSI sample.
     */
    public function testEveryC1ByteBothSpellingsRendersAsVisibleMarker(): void
    {
        for ($byte = 0x80; $byte <= 0x9F; $byte++) {
            $marker = sprintf('<U+%04X>', $byte);
            $raw    = chr($byte);
            $pair   = "\xc2" . chr($byte);
            $this->assertSame($marker, ViewState::displaySafe($raw),
                sprintf('raw %02X does not mark', $byte));
            $this->assertSame($marker, ViewState::displaySafe($pair),
                sprintf('UTF-8 pair C2 %02X does not mark', $byte));
            $this->assertMatchesRegularExpression('/^[\x20-\x7e]*$/D',
                ViewState::displaySafe("name$raw.php"), "raw $byte survives inside a name");
            $this->assertMatchesRegularExpression('/^[\x20-\x7e]*$/D',
                ViewState::displaySafe("name$pair.php"), "pair C2 $byte survives inside a name");
        }
    }

    /**
     * Spelling-identity belt against the shared home (php-dup-finder-once-019
     * 'mirror eng-18 IDENTICAL substituted-mark spelling'): the eng-14 door
     * and this TUI door must answer every band byte, both spellings, with
     * the SAME visible text. Hand-copied arms drift; this pin is what keeps
     * the copy honest — it fails the moment either grammar moves.
     */
    public function testC1MarksAreSpellingIdenticalToTheSharedControlTextDoor(): void
    {
        for ($byte = 0x80; $byte <= 0x9F; $byte++) {
            foreach ([chr($byte), "\xc2" . chr($byte)] as $spelling) {
                $this->assertSame(
                    ControlText::displayable($spelling),
                    ViewState::displaySafe($spelling),
                    sprintf('the two doors diverge on byte %02X', $byte),
                );
            }
        }
        // And the CSI byte the finding names, embedded in a hostile name.
        $this->assertSame(
            ControlText::displayable("src/\x9bH.php"),
            ViewState::displaySafe("src/\x9bH.php"),
        );
        $this->assertSame(
            ControlText::displayable("src/\xc2\x9bH.php"),
            ViewState::displaySafe("src/\xc2\x9bH.php"),
        );
    }

    /**
     * No collateral: 0x80-0x9F are ordinary UTF-8 CONTINUATION bytes, so
     * well-formed multibyte names must pass byte-identical (東京 rides 9D,
     * € rides 82, Cyrillic rides D0/D1 leads) — while a legitimate U+00A2
     * followed by a genuine stray keeps the ¢ and marks only the stray.
     */
    public function testWellFormedMultibyteIsNeverCollateralForTheC1Arm(): void
    {
        foreach (['app/Model/日本語.php', '€-prices.txt', 'файл.php', "a\xc2\xa0b"] as $clean) {
            $this->assertSame($clean, ViewState::displaySafe($clean),
                'legitimate multibyte must survive the sweep byte-identical');
        }
        $this->assertSame('¢<U+009B>', ViewState::displaySafe("\xc2\xa2\x9b"),
            'the guard limb consumes the C2 A2 pair; the orphaned 9B behind it marks');
    }

    /**
     * Composition: all three control-class arms and the Cf mark coexist in
     * one hostile name without disturbing each other — caret, substitute,
     * C1 marker, Cf marker in a single run.
     */
    public function testC1ArmComposesWithCaretSubstituteAndCfArms(): void
    {
        $this->assertSame('^G<U+009B>', ViewState::displaySafe("\x07\x9b"),
            'BEL caretizes, CSI marks');
        $this->assertSame(
            ControlText::SUBSTITUTE . '[41m<U+009B>H',
            ViewState::displaySafe("\x1b[41m\x9bH"),
            'ESC takes the forge substitute, the raw CSI takes the marker — one name, both arms',
        );
        $this->assertSame('<U+009B><U+202E>', ViewState::displaySafe("\x9b\u{202E}"),
            'C1 sweep runs before the Cf mark, both outputs visible, neither re-touches the other');
    }

    /**
     * Idempotent like every other arm at this door: the marked form is
     * pure ASCII, so a second paint-time pass reads identical.
     */
    public function testC1ScrubIsIdempotent(): void
    {
        foreach (["A\x9bB", "A\xc2\x9b\xc2\x9cB", "src/\x9bH.php"] as $hostile) {
            $once = ViewState::displaySafe($hostile);
            $this->assertSame($once, ViewState::displaySafe($once));
        }
    }

    public function testPlainBenignNamesStillRoundTrip(): void
    {
        // No over-sweeping: ordinary printable text is untouched.
        $this->assertSame('plain value 123', ViewState::displaySafe('plain value 123'));
    }

    public function testPushToastSanitizesAndClipsOnEnqueue(): void
    {
        $vs = new ViewState();
        $vs->cols = 20;
        $vs->pushToast('x' . str_repeat('y', 60) . "\x1b[200~done", 100.0);

        $this->assertCount(1, $vs->toastQueue);
        $entry = $vs->toastQueue[0];
        $this->assertSame(
            100.0,
            $entry['at'],
            'once-S63: entries are stamped on the caller-supplied clock — expiry needs a time to age from',
        );
        $this->assertStringNotContainsString("\x1b", $entry['text'], 'a toast can never carry a raw escape at paint time');
        $this->assertLessThanOrEqual(20, mb_strwidth($entry['text'], 'UTF-8'));
        $this->assertStringEndsWith('…', $entry['text']);
    }

    public function testPushToastRespectsZeroColsFloor(): void
    {
        $vs = new ViewState();
        $vs->cols = 0;
        $vs->pushToast('hello world', 100.0);
        $this->assertSame('…', $vs->toastQueue[0]['text'], 'a degenerate viewport still emits a safe single cell');
    }

    /**
     * once-S63 (php-dup-finder-once-132) acceptance, count-bound leg: under
     * sustained failures the queue REACHES the ceiling and stops there —
     * the oldest evict first, the newest win. Watch mode's growth vector
     * dies at this door.
     */
    public function testPushToastEvictsOldestAtTheCeiling(): void
    {
        $vs = new ViewState();
        $vs->cols = 40;
        $total = ViewState::TOAST_QUEUE_CEILING + 25;
        for ($i = 0; $i < $total; $i++) {
            $vs->pushToast('toast ' . $i, 100.0 + $i * 0.001); // all inside the TTL window
        }
        $this->assertCount(
            ViewState::TOAST_QUEUE_CEILING,
            $vs->toastQueue,
            'sustained failure tops out at the ceiling — the queue can never grow past it',
        );
        $this->assertSame('toast 25', $vs->toastQueue[0]['text'], 'the oldest are evicted first');
        $this->assertSame(
            'toast ' . ($total - 1),
            $vs->toastQueue[ViewState::TOAST_QUEUE_CEILING - 1]['text'],
            'the newest always survives',
        );
    }

    /**
     * once-S63, expiry leg: the paint-time drain EVICTS aged rows (memory
     * stops carrying what the screen may no longer show) and keeps
     * survivors queued — time-boxed render, not consume-once.
     */
    public function testDrainToastsEvictsExpiredAndReturnsSurvivors(): void
    {
        $vs = new ViewState();
        $vs->pushToast('aged', 10.0);
        $vs->pushToast('fresh', 10.0 + ViewState::TOAST_TTL_SECONDS - 0.01);

        $this->assertSame(
            ['fresh'],
            $vs->drainToasts(10.0 + ViewState::TOAST_TTL_SECONDS),
            'exactly-TTL is aged out; the survivor paints again next frame',
        );
        $this->assertCount(1, $vs->toastQueue, 'an expired toast leaves memory at the drain, not just the screen');

        $this->assertSame([], $vs->drainToasts(9999.0), 'the window closes on the survivor too');
        $this->assertSame([], $vs->toastQueue, 'the queue drains fully — nothing is held past its time-box');
        $this->assertSame([], $vs->drainToasts(10000.0), 'an already-empty drain is an honest early zero');
    }

    /**
     * once-S63, flat-memory leg: 1000 failures with a paint between each —
     * the queue never exceeds the ceiling and no aged entry survives its
     * window. This is the churn shape the finding's watch mode produced.
     */
    public function testToastQueueStaysFlatUnderChurn(): void
    {
        $vs = new ViewState();
        $vs->cols = 60;
        $peak = 0;
        for ($i = 0; $i < 1000; $i++) {
            $vs->pushToast('watch-mode failure ' . $i, 100.0 + $i);
            $peak = max($peak, count($vs->toastQueue)); // pre-drain: push-side bound must hold on its own
            $peak = max($peak, count($vs->drainToasts(100.0 + $i + 0.5)));
        }
        $this->assertLessThanOrEqual(
            ViewState::TOAST_QUEUE_CEILING,
            $peak,
            'the queue never exceeds the ceiling, with or without a paint between failures — memory is flat by two independent doors',
        );
        $this->assertCount(
            ViewState::TOAST_QUEUE_CEILING,
            $vs->toastQueue,
            'only the still-inside-the-window freshest entries remain',
        );
    }

    // ---- php-dup-finder-once-070: clamps that clamp, cell-aware widths ----

    /**
     * The canonical-count contract: our displayWidth IS sugar-core's Width —
     * the grapheme-cell measure the terminal and sugar-flexbox paint with.
     * Rows are chosen where the retired per-codepoint math (mb_strwidth)
     * disagreed: combining marks, emoji presentation, ZWJ clusters,
     * regional-indicator pairs.
     *
     * @return array<string, array{string, int}>
     */
    public static function cellWidthMatrix(): array
    {
        return [
            'ascii'            => ['hello', 5],
            'cjk'              => ['日本語です', 10],
            'halfwidth-kana'   => ["\u{FF66}\u{FF67}\u{FF68}", 3], // halfwidth katakana: one cell each — only FULLWIDTH forms are 2
            'hangul'           => ['한글', 4],
            'accent-decomposed'=> ['a' . "\u{0301}" . 'b', 2], // combining mark rides 'a', 0 cells
            'check-emoji'      => ["\u{2705}ok", 4],           // Emoji_Presentation=Yes: 2 + 1 + 1
            'skin-tone'        => ["\u{1F44D}\u{1F3FD}", 2],   // one cluster, two cells — codepoint math said 4
            'zwj-family'       => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 2],
            'flag-pair'        => ["\u{1F1EF}\u{1F1F5}", 2],
            'ellipsis'         => ['…', 1],
            'arrows'           => ['↑/↓', 3],
        ];
    }

    /** @dataProvider cellWidthMatrix */
    public function testDisplayWidthAgreesWithCandyWidthUtil(string $text, int $cells): void
    {
        $this->assertSame($cells, ViewState::displayWidth($text), 'pinned cell count matches doctrine');
        $this->assertSame(
            Width::string($text),
            ViewState::displayWidth($text),
            'the door delegates to the stack-wide measure — no second fork',
        );
    }

    /**
     * Clipping cuts on grapheme-cluster boundaries in CELLS. The two
     * combining/ZWJ rows are exactly where the retired mb_strwidth
     * per-codepoint walk cut differently: it charged the accent 1 cell
     * (dropping the whole 'a-acute' cluster for lack of budget) and exploded
     * the family emoji into codepoints.
     *
     * @return array<string, array{string, int, string}>
     */
    public static function clipMatrix(): array
    {
        return [
            'fits exactly untouched'    => ['abcde', 5, 'abcde'],
            'ascii tail clipped'        => ['abcdefgh', 4, 'abc…'],
            'cjk budget 7'              => ['日本語です', 7, '日本語…'],  // 2+2+2+…(1) = 7 exactly — three whole glyphs fit the post-ellipsis budget
            'cjk odd budget'            => ['日本語です', 6, '日本…'],   // budget 5 fits only two glyphs — never a half cell…
            'zero budget'               => ['abc', 0, ''],
            'one budget is ellipsis'    => ['abcdefgh', 1, '…'],
            'combining cluster rides'   => ['a' . "\u{0301}" . 'bc', 2, 'a' . "\u{0301}" . '…'],
            'zwj cluster atomic'        => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}x", 3, "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}x"],
            'skin tone atomic'          => ["\u{1F44D}\u{1F3FD}+x", 3, "\u{1F44D}\u{1F3FD}…"],
        ];
    }

    /** @dataProvider clipMatrix */
    public function testClipToCellsCutsOnClusterBoundariesInCells(string $text, int $maxCells, string $expected): void
    {
        $clipped = ViewState::clipToCells($text, $maxCells);
        $this->assertSame($expected, $clipped);
        $this->assertLessThanOrEqual(
            $maxCells,
            Width::string($clipped),
            'the clipped run never exceeds its cell budget under the candy measure',
        );
    }

    public function testClipToCellsNeverSplitsAWideGlyphFromItsBudget(): void
    {
        // Budget 3 with 2-cell glyphs: two cells used, ellipsis would need a
        // 4th — the walk stops at whole clusters and the ellipsis closes.
        $out = ViewState::clipToCells('日本語です', 3);
        $this->assertSame('日…', $out);
        $this->assertSame(3, Width::string($out));
    }

    public static function regionBudgetMatrix(): array
    {
        return [
            // viewport, overhead, ideal, expected — the once-070 class row first:
            '40-col screen never inflates to 60' => [40, 0, 60, 40],
            '20-col screen never inflates to 80' => [20, 0, 80, 20],
            'ideal wins when smaller'            => [100, 0, 40, 40],
            'overhead subtracts'                 => [80, 24, PHP_INT_MAX, 56],
            'overhead swallows viewport'         => [10, 24, PHP_INT_MAX, 1],
            'degenerate zero viewport'           => [0, 0, 60, 1],
            'negative viewport floors at one'    => [-5, 10, 60, 1],
        ];
    }

    /** @dataProvider regionBudgetMatrix */
    public function testRegionBudgetIsACeilingNotAFloor(int $viewport, int $overhead, int $ideal, int $expected): void
    {
        $budget = ViewState::regionBudget($viewport, $overhead, $ideal);
        $this->assertSame($expected, $budget);
        $this->assertGreaterThanOrEqual(1, $budget, 'a region always keeps one honest cell');
        $this->assertLessThanOrEqual(
            max(1, $viewport - $overhead),
            $budget,
            'a budget never exceeds what the viewport minus overhead can show',
        );
    }

    // ---- model-level layout pins (venue: this file is the lock; the model
    //      just consumes the ViewState doors above) ----

    public static function viewportMatrix(): array
    {
        return [
            'degenerate 1x1'      => [1, 1],
            'postcard 4x3'        => [4, 3],
            'wristwatch 12x5'     => [12, 5],
            'pager 16x8'          => [16, 8],
            'once-070 40x10'      => [40, 10],
            'cramped 60x12'       => [60, 12],
            'standard 80x24'      => [80, 24],
            'wide 120x30'         => [120, 30],
            'huge 200x50'         => [200, 50],
            'short 80x6'          => [80, 6],
            'tall 20x40'          => [20, 40],
        ] + [];
    }

    /**
     * Width census across the whole size matrix (once-070 acceptance): every
     * painted line fits the viewport in CELLS, from 1x1 to 200x50, with the
     * full hostile fixture running (CJK task, 90-char tail, expanded help,
     * detail with escaped signature, sparkline).
     *
     * @dataProvider viewportMatrix
     */
    public function testEveryRenderedLineFitsViewportWidth(int $cols, int $rows): void
    {
        $model = $this->buildLayoutModel(cols: $cols, rows: $rows);
        $this->assertBodyLinesFit($model->view()->body, $cols);
    }

    /**
     * Row census (once-070, vertical twin): too many painted rows scrolls
     * the terminal — border-tear by another route. Auxiliary rows (help,
     * sparkline, status) must drop before the frame overruns the screen;
     * the irreducible honest frame is 4 rows, disclosed as the floor.
     *
     * @dataProvider viewportMatrix
     */
    public function testRenderedRowCountNeverExceedsViewportRows(int $cols, int $rows): void
    {
        $model = $this->buildLayoutModel(cols: $cols, rows: $rows);
        $body  = $model->view()->body;
        $count = $body === '' ? 0 : count(explode("\n", rtrim($body, "\n")));
        $this->assertLessThanOrEqual(
            max($rows, 5),
            $count,
            "a {$cols}x{$rows} viewport never paints more rows than it has (help/spark/status drop first)",
        );
    }

    /**
     * The halt case across the matrix: the panel keeps every word it can
     * show, is never dropped, and its rows still fit the viewport width.
     *
     * @dataProvider viewportMatrix
     */
    public function testHaltedRenderKeepsEveryLineWithinViewportWidth(int $cols, int $rows): void
    {
        $model = $this->buildThrowingModel(CandidateBudgetException::exceeded(1_000, 500, 10_000));
        $model->update(new WindowSizeMsg($cols, $rows));
        $model->init();
        $model->update(new StagePumpedMsg());
        $model->update(new StagePumpedMsg());
        $model->update(new StagePumpedMsg());

        $body = $model->view()->body;
        $this->assertBodyLinesFit($body, $cols);
        if ($cols >= 12) {
            // From 12 cells up the panel head is legibly present (S07 law:
            // a halt is never laundered into invisibility).
            $this->assertStringContainsString('phpdup:', $body);
        }
    }

    public function testDegenerateViewportDoesNotInflatePastOneCell(): void
    {
        $model = $this->buildLayoutModel(cols: 1, rows: 1);
        $body  = $model->view()->body;
        foreach (explode("\n", $body) as $line) {
            $this->assertLessThanOrEqual(1, Width::string($line), 'cols=1 must paint 1-cell rows, never the old 60-col floor');
        }
    }

    public function testWideBannerIsClippedInsteadOfOverrunningTheScreen(): void
    {
        $model = $this->buildLayoutModel(cols: 40, rows: 10);
        $first = explode("\n", $model->view()->body)[0];
        $this->assertStringStartsWith(' phpdup —', $first, 'banner keeps its head');
        $this->assertStringEndsWith('…', $first, 'and closes with an ellipsis instead of a wrap');
        $this->assertLessThanOrEqual(40, Width::string($first));
    }

    public function testCjkLabelStaysOnItsRowAtNarrowWidth(): void
    {
        $model = $this->buildLayoutModel(cols: 40, rows: 10);
        $lines = explode("\n", $model->view()->body);

        $withCjk = array_values(array_filter($lines, static fn(string $l): bool => str_contains($l, '解析')));
        $this->assertNotSame([], $withCjk, 'the CJK task label is on screen');
        foreach ($withCjk as $row) {
            $this->assertLessThanOrEqual(
                40,
                Width::string($row),
                'a CJK-bearing row measured in CELLS (not codepoints) fits the viewport — it can never wrap to a second screen row',
            );
        }
    }

    public function testHostileClusterSignatureIsSanitizedAndClippedInDetail(): void
    {
        $model = $this->buildLayoutModel(cols: 40, rows: 10);
        $body  = $model->view()->body;
        $this->assertStringNotContainsString("\x1b", $body, 'signature ESC bytes never reach the screen');
        $this->assertStringNotContainsString("\x07", $body, 'signature BEL bytes never reach the screen');
        $this->assertStringContainsString('^G', $body, 'and they surface as caret notation inside the clipped detail row');
    }

    public function testWindowResizeShrinksLayoutWithoutTheOldFloor(): void
    {
        $model = $this->buildLayoutModel(cols: 80, rows: 24);
        $model->update(new WindowSizeMsg(40, 10));
        $this->assertBodyLinesFit($model->view()->body, 40, 'a live shrink re-lays-out at the new ceiling');
    }

    /**
     * once-S10/S07 law, pinned for the layout step: word-wrap (never a clip)
     * keeps the halt message readable — here at 60 columns, where every word
     * of the real CandidateBudgetException remedy text is shorter than the
     * wrap line, so the FULL message must survive whitespace-normalised.
     * A truncation-to-invisibility of a halt is the failure class this pins.
     *
     * E-38 (once-080) rider: the viewport moved 12 → 24 rows. At 12 rows the
     * "full message visible" premise only held BECAUSE of the defect the
     * once-080 budget cured — an unbounded panel scrolling the ✗-headline
     * off-screen. The S07 wrap law is word-level (never launder a WORD into
     * invisibility) and still pins at a height the panel budget can honor;
     * the row-level clip/marker/expand law HaltPanelBudgetTest pins at both
     * heights, including the full real message surviving the 'h' expansion.
     */
    public function testHaltMessageSurvivesNarrowViewportAsVisibleWrappedText(): void
    {
        $model = $this->buildThrowingModel(CandidateBudgetException::exceeded(1_000, 500, 10_000));
        $model->update(new WindowSizeMsg(60, 24));
        $model->init();
        $model->update(new StagePumpedMsg());
        $model->update(new StagePumpedMsg());
        $model->update(new StagePumpedMsg());

        $body = $model->view()->body;
        $collapse = static fn(string $t): string => (string) preg_replace('/\s+/u', ' ', $t);
        $this->assertStringContainsString(
            $collapse('✗ phpdup: Candidate generation exceeded its safety budget'),
            $collapse($body),
            'the halt panel is present and loud at 60 cols',
        );
        $this->assertStringContainsString(
            $collapse('Ways forward: lower --max-df'),
            $collapse($body),
            'the remedy opening survives wrapping intact',
        );
        // Whole-word visibility (word > wrap-line is the ONLY clip case in
        // the S07 wrap contract): these fit 36-cell lines and must survive.
        foreach (['lower', '--max-df', 'raise', '--candidate-budget', 'MAX_CANDIDATE_PAIRS'] as $token) {
            $this->assertStringContainsString($token, $body, "remedy word {$token} visible at 60 cols");
        }
        $this->assertBodyLinesFit($body, 60);
    }

    /**
     * At a brutally narrow 20-column screen the panel keeps its head word and
     * stays inside the viewport — the halt never becomes invisible, and no
     * row overruns the screen. (Disclosed: a SINGLE word wider than the line
     * is the only thing clipped — the once-S07 wrap contract, verbatim.)
     */
    public function testHaltPanelAtDegenerateWidthStaysVisibleAndInside(): void
    {
        $model = $this->buildThrowingModel(new \RuntimeException('TED budget blown'));
        $model->update(new WindowSizeMsg(20, 10));
        $model->init();
        $model->update(new StagePumpedMsg());
        $model->update(new StagePumpedMsg());
        $model->update(new StagePumpedMsg());

        $body = $model->view()->body;
        $this->assertStringContainsString('✗ phpdup: TED', $body, 'head word visible at 20 cols');
        $this->assertBodyLinesFit($body, 20);
    }

    // ── E-39 (once-196 / once-203): toast redraw schedule + tab-clip budgets ─

    public function testToastRedrawDelayIsNullForAnEmptyQueue(): void
    {
        $vs = new ViewState();
        $this->assertNull(
            $vs->toastRedrawDelay(100.0),
            'once-196: nothing queued — no paint is owed, no timer should arm',
        );
    }

    public function testToastRedrawDelayIsTheFullWindowForAFreshEntry(): void
    {
        $vs = new ViewState();
        $vs->pushToast('Pipeline error: halted', 100.0);
        $this->assertSame(
            ViewState::TOAST_TTL_SECONDS,
            $vs->toastRedrawDelay(100.0),
            'a just-stamped entry owes exactly one paint at the TTL boundary',
        );
    }

    public function testToastRedrawDelayIsTheMinimumAcrossAgedEntries(): void
    {
        $vs = new ViewState();
        $vs->pushToast('older crumb', 100.0);
        $vs->pushToast('newer crumb', 102.0);
        $this->assertSame(
            2.0,
            $vs->toastRedrawDelay(103.0),
            'once-196: min-TTL — the earliest window closing sets the schedule, not the newest',
        );
    }

    public function testToastRedrawDelayFloorsAtZeroForAlreadyAgedEntries(): void
    {
        $vs = new ViewState();
        $vs->pushToast('aged crumb', 100.0);
        $this->assertSame(
            0.0,
            $vs->toastRedrawDelay(110.0),
            'the window already closed — the eviction paint is owed NOW, never on a negative timer',
        );
    }

    /**
     * once-203 (E-39): the tab clip must be budgeted at each pane's REAL
     * cell share, so the model mirrors the FlexBox sum contract (effective
     * gap, floor share, leftover dealt to the leading items). The 60-col
     * case is the one the finding names: usable 60-3=57 over four panes →
     * 15/14/14/14, which is why "Preprocessing" overflowed its 14 cells.
     */
    public function testRowAllocationsMirrorTheFlexSumContract(): void
    {
        $this->assertSame([15, 14, 14, 14], ViewState::rowAllocations(60, 4, 1));
        $this->assertSame([20, 19, 19, 19], ViewState::rowAllocations(80, 4, 1));
        $this->assertSame([30, 29, 29, 29], ViewState::rowAllocations(120, 4, 1));
        $this->assertSame([10, 10, 10, 10], ViewState::rowAllocations(43, 4, 1), 'usable 40 divides evenly');
        $this->assertSame(
            [1, 1, 1, 1],
            ViewState::rowAllocations(0, 4, 1),
            'a pool the container cannot pay keeps the vendor\'s one-cell-per-item fallback',
        );
        $this->assertSame([], ViewState::rowAllocations(80, 0, 1), 'zero items is an honest empty row');
    }

    /**
     * The mirror is vendor-grounded, not asserted: four 60-cell content
     * items (every share overflows → no pad, no justify slack) rendered
     * through the LIVE FlexBox at the dashboard's widths lay out in runs
     * exactly as long as rowAllocations promises. Vendor drift reddens
     * this belt before it silently mis-clips a tab.
     */
    public function testRowAllocationsMatchTheLiveFlexBoxArithmetic(): void
    {
        foreach ([60, 80, 100, 120] as $cols) {
            $body = FlexBox::row(
                FlexItem::new(str_repeat('A', 60))->withRatio(1),
                FlexItem::new(str_repeat('B', 60))->withRatio(1),
                FlexItem::new(str_repeat('C', 60))->withRatio(1),
                FlexItem::new(str_repeat('D', 60))->withRatio(1),
            )->withGap(1)->render($cols, 1);

            $lines = explode("\n", $body);
            $this->assertCount(1, $lines, "single unwrapped row at {$cols} cols");
            preg_match_all('/A+|B+|C+|D+/', $lines[0], $runs);
            $widths = array_map('strlen', $runs[0]);
            $this->assertSame(
                ViewState::rowAllocations($cols, 4, 1),
                $widths,
                "rowAllocations({$cols}) must equal the widths the live FlexBox actually paid",
            );
            $this->assertSame($cols, array_sum($widths) + 3, 'sum contract: allocations + gaps fill the viewport');
        }
    }

    /**
     * E-87 output-equality pin: the finish-state headline counts now compose
     * through the shared CountPhrase venue, byte-identical to the retired
     * local countNoun spelling `sprintf('%d %s', $c, $c === 1 ? $n : $n.'s')`
     * (once-120 U-11 grammar, pre-E-87 ViewState). The literals below are the
     * pre/post contract for the counts ViewState renders (block/cluster
     * rosters go 0..N through count()); the CountPhrase cross-arm pins the
     * routing; the structural arms fail loud if the local twin is ever
     * re-inlined beside the shared venue.
     */
    public function testHeadlineCountPhrasesRenderIdenticalStringsThroughCountPhrase(): void
    {
        // Pre/post literal equality — the exact strings the old local rendered.
        $this->assertSame('0 clusters', ViewState::clusters(0));
        $this->assertSame('1 cluster', ViewState::clusters(1));
        $this->assertSame('2 clusters', ViewState::clusters(2));
        $this->assertSame('17 clusters', ViewState::clusters(17));
        $this->assertSame('0 blocks', ViewState::blocks(0));
        $this->assertSame('1 block', ViewState::blocks(1));
        $this->assertSame('2 blocks', ViewState::blocks(2));
        $this->assertSame('17 blocks', ViewState::blocks(17));

        // Routing equality — every count renders what CountPhrase::phrase renders.
        foreach ([0, 1, 2, 3, 42, 1000] as $count) {
            $this->assertSame(CountPhrase::phrase($count, 'cluster'), ViewState::clusters($count));
            $this->assertSame(CountPhrase::phrase($count, 'block'), ViewState::blocks($count));
        }

        // Structural dedupe arms — the local twin is gone from the file and the API.
        $this->assertFalse(method_exists(ViewState::class, 'countNoun'));
        $this->assertStringNotContainsString(
            'countNoun',
            (string) file_get_contents(__DIR__ . '/../../../src/Tui/ViewState.php'),
            'E-87 retired the local countNoun; the shared CountPhrase venue owns the grammar',
        );
    }

    private function assertBodyLinesFit(string $body, int $cols, string $message = 'every rendered line fits the viewport'): void
    {
        foreach (explode("\n", $body) as $line) {
            $this->assertLessThanOrEqual($cols, Width::string($line), $message);
        }
    }

    /**
     * A model busy enough to paint every region at once: banner with counts,
     * four panes, live status line (long CJK task), sparkline, expanded
     * cluster detail with a hostile signature, and the full help row — the
     * old code rendered all of these unclipped.
     */
    private function buildLayoutModel(int $cols, int $rows): PhpdupModel
    {
        $state = new PipelineState(Config::defaults([__DIR__]));
        $state->files      = array_fill(0, 137, __DIR__ . '/fixture.php');
        $state->totalFiles = 137;
        $state->currentTask = '解析データファイル.php をクラスタリング中 ' . str_repeat('x', 90);
        $state->timings['preprocess'] = 1.25;
        $state->timings['cluster']    = 2.5;

        $cluster = new Cluster(id: 'C1', members: [], similarity: 0.99, exact: true);
        // Hostile bytes are placed where the 40-col clip still reaches them:
        // the ESC goes through ControlText's substitute arm, the BEL becomes
        // '^G' caret notation — both inside the clipped signature row.
        $cluster->signature = "function \x1b[31m\x07解析(const \$a): 混合 " . str_repeat('y', 200);
        $state->clusters = [$cluster];

        $view = new ViewState();
        $view->cols = $cols;
        $view->rows = $rows;
        $view->helpExpanded = true;
        $view->detailClusterId = 'C1';

        $model = new PhpdupModel($state, $view, TuiRunner::resolveTheme('plain'));
        $model->onStageEnd(Stage::Preprocessing); // one duration → sparkline paints
        return $model;
    }

    /** Model whose live pipeline yields once, then throws the given failure. */
    private function buildThrowingModel(\Throwable $failure): PhpdupModel
    {
        $factory = static function () use ($failure): array {
            $gen = (static function () use ($failure): \Generator {
                yield Stage::Scanning;
                throw $failure;
            })();
            return [$gen, new PipelineState(Config::defaults([__DIR__]))];
        };
        return new PhpdupModel(
            new PipelineState(Config::defaults([__DIR__])),
            new ViewState(),
            TuiRunner::resolveTheme('plain'),
            $factory,
        );
    }
}
