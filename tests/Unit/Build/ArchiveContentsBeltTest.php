<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;
use Phpdup\Git\GitCli;

/**
 * php-dup-finder-once-176 (E-79) — the export-ignore census made real.
 *
 * The .gitattributes header declares the runtime surface that MUST stay
 * in `git archive HEAD` (and composer's VCS dist). Before this belt the
 * declaration drifted from what actually shipped: the dev inventory
 * leaked through — .cspell.json and CONTRIBUTING.md were tracked at the
 * root with no export-ignore rule, and .gitattributes/composer.lock
 * followed the same "declared away, still shipped" pattern.
 *
 * The census runs a REAL archive round trip (write the tar in a /tmp
 * scratch, extract, list) and pins the archive's root entries to
 * EXACTLY the declared roster — so both failure directions are loud:
 * a new tracked root file without an export-ignore rule leaks into the
 * listing, and an over-eager rule strips the runtime surface. No phar
 * is ever built here (protection law): this is git metadata + tar
 * listings only.
 */
final class ArchiveContentsBeltTest extends TestCase
{
    /**
     * The shipped root entries — the roster the .gitattributes header
     * declares under "MUST stay in the export" (and nothing else).
     *
     * @var list<string>
     */
    private const SHIPPED_ROOT = [
        '.phpdup-cache-key.version',
        'LICENSE',
        'README.md',
        'bin',
        'build-phar.php',
        'composer.json',
        'profiles',
        'src',
    ];

    /**
     * The once-176 leakers, named for the regression message. Every one
     * is dev/release inventory: nothing under src/ or bin/ ever opens
     * them, and the export header does not claim them.
     *
     * @var list<string>
     */
    private const DEV_ONLY_ROOT = [
        '.cspell.json',
        'CONTRIBUTING.md',
        '.gitattributes',
        'composer.lock',
    ];

    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }
        $this->tmpDirs = [];
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-archive-belt-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    public function testArchiveRootIsExactlyTheDeclaredRuntimeSurface(): void
    {
        $root = $this->extractedArchiveRoot();

        $entries = array_values(array_diff(scandir($root), ['.', '..']));
        sort($entries);
        $declared = self::SHIPPED_ROOT;
        sort($declared);

        $this->assertSame(
            $declared,
            $entries,
            'the shipped archive root drifted from the .gitattributes roster — a tracked'
            . ' root entry is missing an export-ignore rule (downstream dists carry dev'
            . ' inventory) or an over-eager rule stripped runtime surface (both were the'
            . ' once-176 failure class); keep the header roster, this test roster, and'
            . ' the rules block in lockstep'
        );
    }

    public function testOnce176LeakersStayOutOfTheArchive(): void
    {
        $root = $this->extractedArchiveRoot();

        // Non-vacuity: the round trip genuinely ran and genuinely
        // carried the runtime surface — absence below measures something.
        $this->assertFileExists($root . '/src', 'sanity: the archive listing is empty-ish');

        foreach (self::DEV_ONLY_ROOT as $leaker) {
            $this->assertFileDoesNotExist(
                $root . '/' . $leaker,
                'php-dup-finder-once-176 regression: ' . $leaker
                . ' is dev inventory and must carry an export-ignore rule in .gitattributes'
            );
        }
    }

    /**
     * `git archive HEAD` into a /tmp scratch tar, extracted; returns the
     * extraction directory. Runs through GitCli so the shared hardening
     * posture (scrubbed env, deadline) applies to this child too.
     */
    private function extractedArchiveRoot(): string
    {
        $repo = dirname(__DIR__, 3);
        if (!file_exists($repo . '/.git')) {
            $this->markTestSkipped('archive census needs a git checkout or worktree');
        }
        [$unused, $gitErr, $gitCode] = GitCli::run(['git', '--version']);
        if ($gitCode !== 0) {
            $this->markTestSkipped('git binary unavailable: ' . $gitErr);
        }

        $dir  = $this->tmpDir();
        $tar  = $dir . '/export.tar';
        [$unused, $err, $code] = GitCli::run(['git', '-C', $repo, 'archive', '-o', $tar, 'HEAD']);
        if ($code !== 0) {
            $this->fail('git archive HEAD failed (' . $code . '): ' . $err);
        }

        $extract = $dir . '/export';
        mkdir($extract);
        (new \PharData($tar))->extractTo($extract, null, true);

        return $extract;
    }
}
