<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * once-S147 (php-dup-finder-once-085): the README TOC promised keyboard
 * shortcuts for `--tui` while the keys lived only as bindings inside
 * PhpdupModel. docs/CLI.md#tui--watch now carries a keymap table mirroring
 * `PhpdupModel::handleKey()`, and this belt keeps the mirror true in BOTH
 * directions:
 *
 *  - every key the model binds has exactly one row in the table
 *    (no active shortcut may go undocumented), and
 *  - every key the table advertises is actually bound by the model
 *    (no dead shortcut may be documented).
 *
 * once-S197 (php-dup-finder-once-224, UXD-09) adds the THIRD surface: the
 * in-app `h` overlay (helpLine()) must be a SUPERSET of the binding set —
 * every bound key appears in the overlay listing, so a dropped overlay row
 * reddens the belt. The overlay keeps its own entry dialect (arrow glyphs
 * for the cursor keys, merged 'PgUp/PgDn'-style fields), and OVERLAY_ALIAS
 * is that dialect's mechanical translation back onto the bound tokens.
 *
 * The census is source-grep, not runtime introspection: the bindings live
 * in match arms and rune comparisons, so the stable roster is the text of
 * handleKey() itself — the same posture as DocFlagParityTest's argv-vs-doc
 * census. Each extraction lane is anchored (see testExtractionLanesStayLive)
 * so a renamed region or drifted pattern fails LOUD instead of silently
 * extracting an empty set and passing vacuously.
 */
final class TuiKeymapDocsBeltTest extends TestCase
{
    private const MODEL_FILE = __DIR__ . '/../../../src/Tui/PhpdupModel.php';
    private const DOCS_FILE  = __DIR__ . '/../../../docs/CLI.md';
    private const SECTION    = '#### Keyboard shortcuts';

    /** KeyType case name => documented token, where the two differ. */
    private const TOKEN_ALIAS = [
        'Escape'   => 'Esc',
        'PageUp'   => 'PgUp',
        'PageDown' => 'PgDn',
    ];

    /**
     * Overlay glyph => bound token: the helpLine() entry keeps the arrows
     * (its established dialect); the belt translates them back before the
     * superset compare (once-S197).
     */
    private const OVERLAY_ALIAS = [
        '↑' => 'Up',
        '↓' => 'Down',
        '←' => 'Left',
        '→' => 'Right',
    ];

    /**
     * One anchor per extraction lane (ctrl combo / shift rune / lowercase
     * rune arm / enum arm incl. every alias hop) — if any disappears the
     * extraction broke, not the app.
     */
    private const ANCHOR_KEYS = ['Ctrl+C', 'Ctrl+Z', 'T', 'q', 'Enter', 'Esc', 'PgUp', 'Home'];

    public function testEveryBoundKeyHasADocumentedRow(): void
    {
        $missing = array_values(array_diff(self::boundKeys(), self::documentedKeys()));
        sort($missing);

        self::assertSame(
            [],
            $missing,
            'Active TUI bindings missing from the docs/CLI.md keymap table: ' . implode(', ', $missing),
        );
    }

    public function testEveryDocumentedRowIsActuallyBound(): void
    {
        $dead = array_values(array_diff(self::documentedKeys(), self::boundKeys()));
        sort($dead);

        self::assertSame(
            [],
            $dead,
            'Keymap table advertises shortcuts that PhpdupModel::handleKey() never binds: ' . implode(', ', $dead),
        );
    }

    public function testTableCarriesExactlyOneRowPerKey(): void
    {
        $documented = self::documentedKeys();

        self::assertSame(count(array_unique($documented)), count($documented),
            'Duplicate key rows in the keymap table: ' . implode(', ', self::duplicatesOf($documented)));

        $bound = self::boundKeys();
        self::assertSame(count(array_unique($bound)), count($bound),
            'Duplicate extraction from handleKey() — the binding file itself is ambiguous: '
            . implode(', ', self::duplicatesOf($bound)));
    }

    public function testExtractionLanesStayLive(): void
    {
        $bound = self::boundKeys();

        foreach (self::ANCHOR_KEYS as $anchor) {
            self::assertContains(
                $anchor,
                $bound,
                "Extraction anchor '{$anchor}' vanished from the bound-key census — "
                . 'the handleKey() shape changed and this belt must be re-derived, not silently passed.',
            );
        }
    }

    /**
     * UXD-09 (once-S197): overlay ⊇ binding set. The in-app `h` row is the
     * only shortcut list a live session ever sees, so a binding dropped
     * from helpLine() must redden this belt the same way a dropped docs row
     * reddens the table arms. Superset, not equality: the overlay may (and
     * does) speak its own entry dialect, translated by OVERLAY_ALIAS.
     */
    public function testOverlayListingsCoverEveryBinding(): void
    {
        $listed = array_values(array_unique(self::overlayKeys()));
        sort($listed);

        $missing = [];
        foreach (array_unique(self::boundKeys()) as $key) {
            if (!in_array($key, $listed, true)) {
                $missing[] = $key;
            }
        }
        sort($missing);

        self::assertSame(
            [],
            $missing,
            'Active TUI bindings missing from the helpLine() overlay listing: ' . implode(', ', $missing)
            . ' — the `h` overlay must cover the whole binding set (UXD-09).',
        );

        foreach (self::ANCHOR_KEYS as $anchor) {
            self::assertContains(
                $anchor,
                $listed,
                "Overlay anchor '{$anchor}' vanished from the parsed listing — helpLine()'s entry "
                . 'shape changed and this belt must be re-derived, not silently passed.',
            );
        }
    }

    /**
     * once-107 (E-39): the same binding answered to two names on screens a
     * user sees side by side — the `h` overlay legend said "Esc dismiss"
     * while the expanded detail footer said "Esc collapse", so muscle
     * memory learned neither and help-vs-reality doubt was the predictable
     * report. Both legends now speak one verb ("collapse", the step-down
     * reading the footer already used and the docs table's lead action);
     * this arm pins the parity MECHANICALLY: exactly one "Esc <verb>"
     * appears in each rendering region, and the two verbs must agree. A
     * lost legend reddens here too — extraction anchors, not vibes.
     */
    public function testEscCarriesOneVerbAcrossLegends(): void
    {
        $overlay = self::escVerbInRegion(
            '/private function helpLine\(int \$cols\): string\s*\{(.*?)\n    \}/s',
            'helpLine()',
        );
        $footer = self::escVerbInRegion(
            '/private function composeDetail\([^)]*\): string\s*\{(.*?)\n    \}/s',
            'composeDetail()',
        );

        $this->assertSame(
            $overlay,
            $footer,
            "the Esc affordance is labeled '{$overlay}' in the help overlay but '{$footer}' in the detail footer — "
            . 'one binding, one verb (once-107).',
        );
    }

    /** The single "Esc <verb>" legend token inside one rendering region. */
    private static function escVerbInRegion(string $regionPattern, string $name): string
    {
        $src = self::readFile(self::MODEL_FILE);
        if (preg_match($regionPattern, $src, $body) !== 1) {
            throw new RuntimeException(
                "{$name} body not found in src/Tui/PhpdupModel.php — the legend surface moved or renamed; "
                . 're-derive this belt against the new shape.',
            );
        }
        preg_match_all('/Esc (\w+)/', $body[1], $verbs);
        if (count($verbs[1]) !== 1) {
            throw new RuntimeException(sprintf(
                'Expected exactly one "Esc <verb>" legend in %s, found %d — the label either vanished '
                . 'or duplicated; this belt must be re-derived, not silently passed.',
                $name,
                count($verbs[1]),
            ));
        }
        return $verbs[1][0];
    }

    /** @return list<string> documented tokens, one per table row */
    private static function documentedKeys(): array
    {
        $md = self::readFile(self::DOCS_FILE);
        $start = strpos($md, self::SECTION);
        if ($start === false) {
            throw new RuntimeException(
                'Keymap section "' . self::SECTION . '" not found in docs/CLI.md — the table the README '
                . 'TOC promises must live there (once-S147).',
            );
        }

        $rest = substr($md, $start + strlen(self::SECTION));
        $endAt = preg_match('/^#{1,6} /m', $rest, $heading, PREG_OFFSET_CAPTURE);
        $section = $endAt === 1 ? substr($rest, 0, (int) $heading[0][1]) : $rest;

        if (preg_match_all('/^\|\s*`([^`]+)`\s*\|/m', $section, $rows) < 1) {
            throw new RuntimeException('No key rows parsed from the "' . self::SECTION . '" table in docs/CLI.md.');
        }

        /** @var list<string> */
        return $rows[1];
    }

    /** @return list<string> bound tokens as handleKey() installs them */
    private static function boundKeys(): array
    {
        $src = self::readFile(self::MODEL_FILE);
        if (preg_match('/private function handleKey\(KeyMsg \$msg\): array\s*\{(.*?)\n    \}/s', $src, $body) !== 1) {
            throw new RuntimeException(
                'handleKey() body not found in src/Tui/PhpdupModel.php — binding surface moved or renamed; '
                . 're-derive this belt against the new shape.',
            );
        }
        $code = $body[1];

        $keys = [];

        // Ctrl combos: guarded lines carrying $msg->ctrl.
        preg_match_all('/\$msg->ctrl.*?strtolower\(\$msg->rune\) === \'([a-z])\'/', $code, $ctrl);
        foreach ($ctrl[1] as $rune) {
            $keys[] = 'Ctrl+' . strtoupper($rune);
        }

        // Shifted bare rune (uppercase literal compared before lower-casing).
        preg_match_all('/\$msg->rune === \'([A-Z])\'/', $code, $shift);
        foreach ($shift[1] as $rune) {
            $keys[] = $rune;
        }

        // Lowercase rune dispatch arms of the strtolower() match.
        preg_match_all('/\'([a-z])\'\s*=>/', $code, $chars);
        foreach ($chars[1] as $rune) {
            $keys[] = $rune;
        }

        // KeyType enum match arms.
        preg_match_all('/KeyType::(\w+)\s*=>/', $code, $enums);
        foreach ($enums[1] as $case) {
            $keys[] = self::TOKEN_ALIAS[$case] ?? $case;
        }

        return $keys;
    }

    /**
     * @return list<string> key tokens the overlay lists, each entry's leading
     *                      slash-joined key field, arrow dialect aliased onto
     *                      the bound tokens
     */
    private static function overlayKeys(): array
    {
        $src = self::readFile(self::MODEL_FILE);
        if (preg_match('/private function helpLine\(int \$cols\): string\s*\{(.*?)\n    \}/s', $src, $body) !== 1) {
            throw new RuntimeException(
                'helpLine() body not found in src/Tui/PhpdupModel.php — the overlay moved or renamed; '
                . 're-derive this belt against the new shape.',
            );
        }
        $start = strpos($body[1], 'Keys:');
        if ($start === false) {
            throw new RuntimeException(
                'No "Keys:" overlay literal in helpLine() — the one-line roster this belt reads is gone.',
            );
        }

        // Entry shape (established dialect): one or more key tokens joined by
        // '/' (spaced variant tolerated), then the action prose. Tokens are
        // bare runes, Ctrl+<letter> combos, or the four arrow glyphs.
        $token = '(?:Ctrl\+[A-Z]|[A-Za-z]+|↑|↓|←|→)';
        $keys  = [];
        $head  = true;
        foreach (explode(' · ', substr($body[1], $start)) as $entry) {
            $entry = ltrim($head ? substr($entry, strlen('Keys:')) : $entry);
            $head  = false;
            if (preg_match('/^' . $token . '(?:\s*\/\s*' . $token . ')*(?=\s|$)/', $entry, $field) !== 1) {
                continue; // prose without a leading key field — not a listing row
            }
            foreach (preg_split('/\s*\/\s*/', $field[0]) as $raw) {
                $keys[] = self::OVERLAY_ALIAS[$raw] ?? $raw;
            }
        }

        if ($keys === []) {
            throw new RuntimeException(
                'Overlay listing parsed zero key entries — the " · "-separated entry shape broke.',
            );
        }

        return $keys;
    }

    private static function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        return $contents;
    }

    /** @param list<string> $tokens @return list<string> */
    private static function duplicatesOf(array $tokens): array
    {
        return array_keys(array_filter(
            array_count_values($tokens),
            static fn (int $count): bool => $count > 1,
        ));
    }
}
