<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ConfigLoader;
use Phpdup\Scanning\FileScanner;
use PHPUnit\Framework\TestCase;

/**
 * sh-08 (php-dup-finder-shell-008): the `.phpdup.json` hunt folded into
 * FileScanner's admitted walk.
 *
 * Binding acceptance: the fused path must admit the BYTE-IDENTICAL override
 * set (maps, skip notes, disclosure notes) the old hand-rolled
 * RecursiveDirectoryIterator walker produced. The baselines below were
 * RECORDED by running the pre-fold ConfigLoader (fa883c99) against the same
 * planted scenario on this machine — the dump and the old source live in
 * /tmp/opencode/sh08-baseline/ — and pasted verbatim (paths re-based to the
 * runtime tree). If the fold changed any verdict, any wording, or any key,
 * these legs redden.
 */
final class PerDirectoryDiscoveryParityTest extends TestCase
{
    /** @var list<string> */
    private array $trees = [];

    protected function tearDown(): void
    {
        FileScanner::$countRootIteratorConstructions = false;
        FileScanner::$rootIteratorConstructions = 0;
        foreach ($this->trees as $tree) {
            self::rmTree($tree);
        }
        $this->trees = [];
    }

    public function testFoldedHuntAdmitsTheRecordedBaselineByteIdentically(): void
    {
        $tree = $this->plantScenarioTree();
        if (is_readable($tree . '/j/.phpdup.json')) {
            $this->markTestSkipped(
                'cannot produce a real permission denial for this effective uid (root-like); refusing to fake the j leg'
            );
        }

        $loader = new ConfigLoader(warnOnSkip: false);
        $cfg = $loader->load([$tree], null);

        // --- the override map (recorded from the OLD walker) --------------
        $map = [];
        foreach ($cfg->perDirectoryOverrides as $dir => $dict) {
            $map[$this->templatize($tree, (string) $dir)] = $dict;
        }
        ksort($map);
        $expectedMap = [
            '<T>/a' => ['min_block_size' => 30],
            '<T>/b' => ['exclude' => ['deepgen']],
            '<T>/b/c' => ['normalization_mode' => 'aggressive', 'allowed_kinds' => ['function', 'method']],
            '<T>/b/c/d' => ['max_block_size' => 900],
            '<T>/i' => ['min_block_size' => 42],
        ];
        self::assertSame(
            $expectedMap,
            $map,
            'the folded hunt admits the byte-identical override set the old walker produced (vendor tree unread, '
            . 'broken JSON degraded, directory-named candidate ignored, both symlink legs refused)'
        );

        // --- the skip-note channel (same old-run recording) ---------------
        $notes = $this->templatizeAll($tree, $loader->skipNotes());
        sort($notes);
        self::assertCount(4, $notes, 'f, j, broken/e and g degrade-with-note; nothing else speaks');
        $unreadablePrefix = 'skipped unusable per-directory config <T>/j/.phpdup.json (could not be read';
        self::assertStringStartsWith($unreadablePrefix, $notes[3]);
        self::assertSame([
            'skipped unusable per-directory config <T>/broken/e/.phpdup.json (is not valid JSON (Syntax error))',
            'skipped unusable per-directory config <T>/f/.phpdup.json (symlink: per-directory configs must be regular files)',
            'skipped unusable per-directory config <T>/g/.phpdup.json (symlink: target escapes the scan root)',
        ], [$notes[0], $notes[1], $notes[2]], 'note wording survives the fold byte-identical');

        // --- the disclosure channel (one note per ACCEPTED layer) ---------
        $disclosure = $this->templatizeAll($tree, $loader->perDirectoryConfigNotes());
        sort($disclosure);
        self::assertSame([
            'per-directory config active: <T>/a/.phpdup.json steers its subtree (admitted keys: min_block_size)',
            'per-directory config active: <T>/b/.phpdup.json steers its subtree (admitted keys: exclude)',
            'per-directory config active: <T>/b/c/.phpdup.json steers its subtree (admitted keys: normalization_mode, allowed_kinds)',
            'per-directory config active: <T>/b/c/d/.phpdup.json steers its subtree (admitted keys: max_block_size)',
            'per-directory config active: <T>/i/.phpdup.json steers its subtree (admitted keys: min_block_size)',
        ], $disclosure);
    }

    public function testDiscoveryConstructsExactlyOneRootIteratorPerRoot(): void
    {
        $roots = [$this->plantConfigRoot('p1'), $this->plantConfigRoot('p2'), $this->plantConfigRoot('p3')];
        FileScanner::$rootIteratorConstructions = 0;
        FileScanner::$countRootIteratorConstructions = true;

        (new ConfigLoader(warnOnSkip: false))->load($roots, null);

        self::assertSame(
            3,
            FileScanner::$rootIteratorConstructions,
            'the folded hunt constructs ONE RecursiveDirectoryIterator per root, through FileScanner\'s single venue'
        );
    }

    public function testConfigLoaderNoLongerConstructsAnyDirectoryIterator(): void
    {
        // The fold's structural pin: after sh-08 the per-root traversal
        // lives ONLY in FileScanner::createRootIterator(); ConfigLoader is a
        // pure candidate POLICY (decode, validate, refuse, note, shape).
        $loaderSource = (string) file_get_contents(__DIR__ . '/../../../src/Cli/ConfigLoader.php');
        self::assertStringNotContainsString(
            'new \RecursiveDirectoryIterator',
            $loaderSource,
            'the divergent second walker is gone: ConfigLoader constructs no directory iterator'
        );
        $scannerSource = (string) file_get_contents(__DIR__ . '/../../../src/Scanning/FileScanner.php');
        self::assertSame(
            1,
            substr_count($scannerSource, 'new \RecursiveDirectoryIterator'),
            'FileScanner keeps exactly ONE construction venue (createRootIterator) shared by scan and hunt'
        );
    }

    public function testNoPerDirConfigsHonoredInOnePlaceZeroesTheHuntAndKeepsTheAnnouncement(): void
    {
        // sh-06 sacred: the opt-out stays a single-site decision (admit()'s
        // doors line) and its note stays an ANNOUNCEMENT, not skip-evidence.
        // The fold proves the site is now ALSO the hunt's only arming point:
        // disarmed discovery constructs nothing and reads nothing.
        $tree = $this->plantScenarioTree();
        FileScanner::$rootIteratorConstructions = 0;
        FileScanner::$countRootIteratorConstructions = true;

        $loader = new ConfigLoader(warnOnSkip: false);
        $cfg = $loader->load([$tree], null, ['no_per_dir_configs' => true]);

        self::assertSame([], $cfg->perDirectoryOverrides, 'a planted layer cannot steer a disarmed run');
        self::assertSame(0, FileScanner::$rootIteratorConstructions, 'disarmed discovery never walks: zero constructions');
        self::assertSame([], $loader->skipNotes());
        self::assertSame(
            [ConfigLoader::PER_DIR_DISCOVERY_DISABLED_NOTE],
            $loader->perDirectoryConfigNotes(),
            'exactly one opt-out announcement, minted at the single honoring site'
        );
    }

    public function testValidationPostureNeverWalks(): void
    {
        // The --validate-config door must not grow a traversal from the fold
        // (sh-06's no-double-speak discipline on the announcement too).
        $tree = $this->plantConfigRoot('validate');
        FileScanner::$rootIteratorConstructions = 0;
        FileScanner::$countRootIteratorConstructions = true;

        $loader = new ConfigLoader(warnOnSkip: false);
        $cfg = $loader->admit([], [], null, [], [$tree], null, false);

        self::assertSame([], $cfg->perDirectoryOverrides);
        self::assertSame(0, FileScanner::$rootIteratorConstructions);
        self::assertSame([], $loader->perDirectoryConfigNotes());
    }

    // ------------------------------------------------------------------
    // planting helpers
    // ------------------------------------------------------------------

    /**
     * The baseline scenario, mirroring /tmp/opencode/sh08-baseline/tree:
     * depth, exclusion, degrade and refusal legs all exercised in one walk.
     */
    private function plantScenarioTree(): string
    {
        return $this->plant([
            'a/.phpdup.json' => '{"min_block_size":30}',
            'b/.phpdup.json' => '{"exclude":["deepgen"]}',
            'b/c/.phpdup.json' => '{"normalization_mode":"aggressive","kinds":["function","method"]}',
            'b/c/d/.phpdup.json' => '{"max_block_size":900}',
            'b/deepgen/keep.txt' => 'x',
            'broken/e/.phpdup.json' => 'not json{{',
            'target_inroot.json' => '{"ngram_size":4}',
            'i/.phpdup.json' => '{"min_block_size":42}',
            'j/.phpdup.json' => '{"ngram_size":3}',
            'vendor/x/.phpdup.json' => '{"min_block_size":17}',
            'h/.phpdup.json/inner.txt' => 'x',
        ]);
    }

    private function plantConfigRoot(string $tag): string
    {
        return $this->plant([$tag . '/.phpdup.json' => '{"min_block_size":25}', $tag . '/src.php' => "<?php\n"]);
    }

    /**
     * @param array<string, string> $relPaths relative path => contents
     */
    private function plant(array $relPaths): string
    {
        $root = sys_get_temp_dir() . '/phpdup-sh08-' . uniqid('', true);
        mkdir($root, 0777, true);
        $this->trees[] = $root;
        foreach ($relPaths as $rel => $contents) {
            $dir = $root . '/' . dirname($rel);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($root . '/' . $rel, $contents);
        }
        // f: in-root symlinked config (strict-rule refusal).
        if (isset($relPaths['target_inroot.json'])) {
            mkdir($root . '/f', 0777, true);
            symlink($root . '/target_inroot.json', $root . '/f/.phpdup.json');
            // g: escaping symlinked config (containment-worded refusal).
            $outside = sys_get_temp_dir() . '/phpdup-sh08-outside-' . uniqid('', true);
            mkdir($outside, 0777, true);
            $this->trees[] = $outside;
            file_put_contents($outside . '/out.json', '{"min_block_size":9}');
            mkdir($root . '/g', 0777, true);
            symlink($outside . '/out.json', $root . '/g/.phpdup.json');
            // j: unreadable regular config (decode-side real-reason note).
            chmod($root . '/j/.phpdup.json', 0000);
            clearstatcache(true, $root . '/j/.phpdup.json');
        }
        return $root;
    }

    private function templatize(string $tree, string $text): string
    {
        // ConfigLoader keys the map through realpath(); needle both so a
        // symlinked /tmp spelling cannot desync the template.
        $real = realpath($tree);
        return str_replace([$tree, $real === false ? $tree : $real], ['<T>', '<T>'], $text);
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function templatizeAll(string $tree, array $lines): array
    {
        return array_values(array_map(fn (string $line): string => $this->templatize($tree, $line), $lines));
    }

    private static function rmTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            @chmod($path, 0755);
            if (is_dir($path) && !is_link($path)) {
                self::rmTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
