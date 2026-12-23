<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Scanning;

use Phpdup\Scanning\FileScanner;
use PHPUnit\Framework\TestCase;

/**
 * sh-08 (php-dup-finder-shell-008): the folded per-directory config hunt.
 *
 * FileScanner::huntPerDirectoryConfigs() is the ONE admitted walk the
 * startup discovery rides — it replaced ConfigLoader's hand-mirrored
 * RecursiveDirectoryIterator loop. These pins hold the WALK-SIDE contract
 * the candidate policy in ConfigLoader now depends on: which entries the
 * hunt surfaces, which it prunes, and how silent each environmental prune
 * stays (every note belongs to the loader, byte-identically).
 */
final class FileScannerHuntTest extends TestCase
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

    public function testHuntEmitsBasenameCandidatesAcrossDepths(): void
    {
        $root = $this->plant([
            'a/.phpdup.json' => '{"min_block_size":30}',
            'b/c/d/.phpdup.json' => '{"max_block_size":900}',
            'b/c/.phpdup.json' => '{"ngram_size":3}',
            'b/c/decoy.json' => '{}',
            'b/readme.txt' => 'x',
            'top.php' => "<?php\n",
        ]);
        $expected = [$root . '/a/.phpdup.json', $root . '/b/c/.phpdup.json', $root . '/b/c/d/.phpdup.json'];
        sort($expected);

        $found = [];
        foreach ((new FileScanner([]))->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }
        sort($found);

        self::assertSame($expected, $found, 'the hunt surfaces exactly the .phpdup.json regular files, at every depth');
    }

    public function testHuntPrunesRootExcludedTreesSilently(): void
    {
        $root = $this->plant([
            'keep/.phpdup.json' => '{"min_block_size":30}',
            'vendor/x/.phpdup.json' => '{"min_block_size":17}',
            'node_modules/.phpdup.json' => '{"min_block_size":18}',
        ]);
        $scanner = new FileScanner(['**/vendor/**', '**/node_modules/**'], warnOnSkip: false);

        $found = [];
        foreach ($scanner->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }

        self::assertSame([$root . '/keep/.phpdup.json'], $found, 'an excluded tree never yields a candidate');
        self::assertSame([], $scanner->skipNotes(), 'the hunt mints NO walk-side notes: ConfigLoader owns the discovery note channel');
    }

    public function testHuntAnswersEmptyAndSilentForFileAndMissingRoots(): void
    {
        $root = $this->plant(['file.txt' => 'x']);
        $scanner = new FileScanner([], warnOnSkip: false);

        self::assertSame([], iterator_to_array($scanner->huntPerDirectoryConfigs($root . '/file.txt'), false));
        self::assertSame([], iterator_to_array($scanner->huntPerDirectoryConfigs($root . '/ghost'), false));
        self::assertSame([], $scanner->skipNotes());
    }

    public function testHuntAppliesNoSizeOrFileReadableGateToCandidates(): void
    {
        // Admission ceilings (shell-S45) and the once-080 unreadable-file gate
        // govern the FILE STREAM; a config candidate must REACH the loader so
        // decodeConfigFile() mints its real-reason skip note. The hunt never
        // swallows either leg into a silent walk prune.
        $root = $this->plant(['j/.phpdup.json' => '{"ngram_size":3}']);
        chmod($root . '/j/.phpdup.json', 0000);
        clearstatcache(true, $root . '/j/.phpdup.json');
        if (is_readable($root . '/j/.phpdup.json')) {
            self::markTestSkipped('cannot produce a real permission denial for this effective uid (root-like); refusing to fake it');
        }

        $found = [];
        foreach ((new FileScanner([], warnOnSkip: false))->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }
        self::assertSame([$root . '/j/.phpdup.json'], $found, 'an unreadable candidate is surfaced, not silently pruned');
    }

    public function testHuntSurfacesSymlinkedCandidateForTheLoaderRefusal(): void
    {
        // shell-S31 refusal-before-decode lives in ConfigLoader; the hunt
        // must feed it, not decide the verdict itself (the note wording —
        // 'symlink: per-directory configs must be regular files' vs the
        // containment reason — is the loader's).
        $root = $this->plant([
            'target_inroot.json' => '{"ngram_size":4}',
            'f/.phpdup.json' => '',
        ]);
        $link = $root . '/f/.phpdup.json';
        // overwrite the planted empty regular file with a symlink
        unlink($link);
        symlink($root . '/target_inroot.json', $link);

        $found = [];
        foreach ((new FileScanner([], warnOnSkip: false))->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }
        self::assertSame([$link], $found);
        self::assertTrue(is_link($link));
    }

    public function testHuntPrunesEscapingSymlinkedDirectoriesSilently(): void
    {
        $outside = $this->plant(['outside/hidden/.phpdup.json' => '{"min_block_size":13}']);
        $root = $this->plant(['in/.phpdup.json' => '{"min_block_size":30}']);
        symlink($outside . '/outside', $root . '/escape');

        $scanner = new FileScanner([], warnOnSkip: false);
        $found = [];
        foreach ($scanner->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }
        self::assertSame([$root . '/in/.phpdup.json'], $found, 'an escaping link directory is pruned before descent');
        self::assertSame([], $scanner->skipNotes(), 'containment prunes stay silent on the hunt channel');
    }

    public function testHuntDescendsInRootSymlinkedDirectories(): void
    {
        // Disclosed fold gain: the old no-FOLLOW_SYMLINKS hunt silently
        // missed configs inside an in-root symlinked directory the scan
        // itself walks. One oracle now — scan and hunt traverse what
        // containment admits.
        $root = $this->plant([
            'real/deep/.phpdup.json' => '{"min_block_size":31}',
            'keep/.phpdup.json' => '{"min_block_size":30}',
        ]);
        symlink($root . '/real', $root . '/alias');

        $found = [];
        foreach ((new FileScanner([], warnOnSkip: false))->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }
        sort($found);
        self::assertSame(
            [$root . '/alias/deep/.phpdup.json', $root . '/keep/.phpdup.json', $root . '/real/deep/.phpdup.json'],
            $found,
        );
    }

    public function testHuntNeverConsultsGitignore(): void
    {
        // once-S28's two-channels law, pinned on the folded walk: discovery
        // is governed by the ROOT exclude list only; a .gitignore can never
        // hide a steering config from discovery, even when the very same
        // scanner instance would honor that ignore on a file scan.
        $root = $this->plant([
            '.gitignore' => "ignored\n",
            'ignored/.phpdup.json' => '{"min_block_size":13}',
            'top.php' => "<?php\n",
        ]);
        $scanner = new FileScanner([], warnOnSkip: false, honorGitignore: true);

        $found = [];
        foreach ($scanner->huntPerDirectoryConfigs($root) as $candidate) {
            $found[] = $candidate->getPathname();
        }
        self::assertSame([$root . '/ignored/.phpdup.json'], $found, 'gitignore never prunes the hunt');

        // Contrast: the file walk on the SAME instance does honor it (the
        // config-carrying 'ignored' branch is pruned from the census while
        // the un-ignored top.php still scans).
        self::assertSame([$root . '/top.php'], iterator_to_array($scanner->scan($root), false));
    }

    public function testRootIteratorSeamCountsOneConstructionPerWalkFrame(): void
    {
        $root = $this->plant(['keep/.phpdup.json' => '{}', 'keep/top.php' => "<?php\n"]);
        FileScanner::$rootIteratorConstructions = 0;
        FileScanner::$countRootIteratorConstructions = true;
        try {
            $scanner = new FileScanner([]);
            foreach ($scanner->huntPerDirectoryConfigs($root) as $candidate) {
                // drain the generator so the walk (and its construction) runs
            }
            self::assertSame(1, FileScanner::$rootIteratorConstructions, 'one hunt = one construction');

            foreach ($scanner->scan($root) as $path) {
                // drain
            }
            self::assertSame(2, FileScanner::$rootIteratorConstructions, 'scan rides the same single venue: +1 construction');
        } finally {
            FileScanner::$countRootIteratorConstructions = false;
        }
        // Disarmed: the seam costs nothing and counts nothing.
        $scanner = new FileScanner([]);
        foreach ($scanner->huntPerDirectoryConfigs($root) as $candidate) {
            // drain
        }
        self::assertSame(2, FileScanner::$rootIteratorConstructions, 'the census is opt-in only');
    }

    public function testMissingAndFileRootsConstructNothing(): void
    {
        FileScanner::$rootIteratorConstructions = 0;
        FileScanner::$countRootIteratorConstructions = true;
        try {
            $root = $this->plant(['x.txt' => 'x']);
            foreach ((new FileScanner([]))->huntPerDirectoryConfigs($root . '/ghost') as $candidate) {
                // drain
            }
            foreach ((new FileScanner([]))->huntPerDirectoryConfigs($root . '/x.txt') as $candidate) {
                // drain
            }
            self::assertSame(0, FileScanner::$rootIteratorConstructions, 'the is_dir() door precedes the iterator');
        } finally {
            FileScanner::$countRootIteratorConstructions = false;
        }
    }

    /**
     * @param array<string, string> $relPaths relative path => contents
     */
    private function plant(array $relPaths): string
    {
        $root = sys_get_temp_dir() . '/phpdup-hunt-' . uniqid('', true);
        mkdir($root, 0777, true);
        $this->trees[] = $root;
        foreach ($relPaths as $rel => $contents) {
            $dir = $root . '/' . dirname($rel);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($root . '/' . $rel, $contents);
        }
        return $root;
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
