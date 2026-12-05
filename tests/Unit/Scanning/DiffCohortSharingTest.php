<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Scanning;

use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ScanningStage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S68 (php-dup-finder-once-139 + shell-005) — ScanningStage's
 * --diff-base probe SHARES FileScanner's one hardened implementation.
 *
 * The programmatic legs (serve/TUI drive the stage directly — the CLI
 * admission resolved its own cohort through the canonical venue since
 * once-S34) used to carry a bespoke second git leg: its own argv, no
 * `-c core.quotePath=false`, and a repo-relative path joined under the
 * SCAN ROOT instead of the repo TOPLEVEL. Two honest-drop families died
 * silently there (this file's non-vacuity arms — reverting the
 * delegation REDEDS every cohort pin below, reasoned per test):
 *  • a non-ASCII changed path came back octal-quoted ("caf\303\251.php"),
 *    matched nothing on disk, and vanished from the count — shell-005's
 *    under-counted "N changed file(s)" line;
 *  • any changed path under a subdir/file root joined to the wrong
 *    location (root + repo-relative) and vanished the same way — the
 *    rename arm carries this shape.
 *
 * Renames ride the destination path (git's default `--name-only` rename
 * view), which the shared toplevel mapping lands on disk; where a user's
 * git disables rename detection, the gone source path instead surfaces
 * in the unmatched census — a disclosure, never a silent drop. Every
 * assertion below holds under both settings.
 */
final class DiffCohortSharingTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    private int $dirSeq = 0;

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            $this->rrmdir($dir);
        }
        $this->tmpDirs = [];
    }

    // ── (a) renamed + non-ASCII fixtures stay in the cohort, programmatic leg ──

    public function testRenamedAndNonAsciiPathsStayInCohortEndToEnd(): void
    {
        $repo = $this->makeRepo();
        $this->git($repo, ['commit', '-q', '--allow-empty', '-m', 'base']);
        $this->write($repo, [
            'sub/old-name.php'    => "<?php\nfunction sharedBody(\$a, \$b) { return \$a + \$b; }\n",
            'sub/caf' . "\u{00E9}" . '.php' => "<?php\nfunction cafe(\$x) { return trim((string) \$x); }\n",
        ]);
        $this->git($repo, ['add', '--', 'sub']);
        $this->git($repo, ['commit', '-q', '-m', 'seed']);

        // RENAME (100% similarity: lands as the destination path under
        // git's default rename view) + a CHANGE to the non-ASCII path.
        $this->git($repo, ['mv', 'sub/old-name.php', 'sub/renamed.php']);
        $this->write($repo, [
            'sub/caf' . "\u{00E9}" . '.php' => "<?php\nfunction cafe(\$x) { return strtolower(trim((string) \$x)); }\n",
        ]);
        $this->git($repo, ['commit', '-q', '-am', 'rename+change']);

        // A SUBDIR root: the old bespoke join produced
        // $root . '/' . 'sub/…' — every path doubled its prefix and died
        // at file_exists. The old join also ran without quotePath, so the
        // caf-é line arrived octal-quoted and died for a second reason.
        $root   = $repo . '/sub';
        $config = Config::defaults([$root])->withOverrides(['diff_base' => 'HEAD~1']);
        $state  = new PipelineState($config);
        $buf    = new BufferedOutput();

        (new ScanningStage())->run($state, $buf);

        $this->assertNull($state->scanError, 'the shared probe must not fail on unicode/rename bytes');

        $expected = [
            realpath($root . '/renamed.php'),
            realpath($root . '/caf' . "\u{00E9}" . '.php'),
        ];
        sort($expected);
        $actual = $state->diffBaseFiles ?? [];
        sort($actual);
        $this->assertSame($expected, $actual,
            'renamed destination + non-ASCII changed path must BOTH land in the cohort');

        // shell-005 acceptance: the count line matches the real cohort.
        // Reverting the delegation reddens this on BOTH arms at once
        // (quoted é miss + doubled-prefix join miss → '0 changed file(s)').
        $display = str_replace("\r", '', $buf->fetch());
        $this->assertStringContainsString(
            'diff-base HEAD~1: 2 changed file(s) from git diff --name-only HEAD~1..HEAD',
            $display,
            'the echoed count must be the cohort count, never a silently shrunk one',
        );
    }

    // ── (b) honest drop-counting: a dropped line never silently shrinks the count ──

    public function testChangedButAbsentLinesRideTheSkipNoteChannel(): void
    {
        $repo = $this->makeRepo();
        $this->write($repo, [
            'gone.php' => "<?php\nfunction goneWay(\$a) { return array_map('trim', explode(',', \$a)); }\n",
            'kept.php' => "<?php\nfunction keptWay(\$b) { return array_values(array_filter(\$b)); }\n",
        ]);
        $this->git($repo, ['add', '--', 'gone.php', 'kept.php']);
        $this->git($repo, ['commit', '-q', '-m', 'seed']);
        // Pure delete + pure change (distinct bodies, kept.php present in
        // BOTH commits): rename detection cannot pair these under any
        // diff.renames setting, so the gone line is a guaranteed output
        // line that the cohort must answer for honestly.
        $this->write($repo, ['kept.php' => "<?php\nfunction keptWay(\$b) { return array_values(array_unique(array_filter(\$b))); }\n"]);
        $this->assertNotFalse(unlink($repo . '/gone.php'), 'fixture delete must precede the commit');
        $this->git($repo, ['commit', '-q', '-am', 'drop+change']);

        $config = Config::defaults([$repo])->withOverrides(['diff_base' => 'HEAD~1']);
        $state  = new PipelineState($config);
        $buf    = new BufferedOutput();

        (new ScanningStage())->run($state, $buf);

        $this->assertNull($state->scanError);
        $this->assertSame(
            [realpath($repo . '/kept.php')],
            $state->diffBaseFiles,
            'the on-disk changed file is the cohort — the deleted one cannot join it',
        );

        // shell-005's other half: the absent line is COUNTED, never
        // silently dropped. The old bespoke leg dropped it at
        // file_exists without minting a word — this assertion is the
        // reddening arm of a revert.
        $notes = $state->scanNotes;
        $dropNotes = array_values(array_filter(
            $notes,
            static fn (string $n): bool => str_contains($n, 'gone.php') && str_contains($n, 'no longer on disk'),
        ));
        $this->assertCount(1, $dropNotes, 'the dropped cohort line states itself once on the skip-note channel: ' . print_r($notes, true));

        $display = str_replace("\r", '', $buf->fetch());
        $this->assertStringContainsString('diff-base HEAD~1: 1 changed file(s)', $display,
            'the cohort count is the on-disk truth…');
        $this->assertStringContainsString('1 path(s) skipped (unreadable, missing, or symlink containment)', $display,
            '…and the drop census says so at DEFAULT verbosity (never silently shrinks the story)');
    }

    public function testMissingScanRootIsStatedOnceAcrossProbeAndWalk(): void
    {
        $repo = $this->makeRepo();
        $this->write($repo, ['a.php' => "<?php\nfunction a() { return 1; }\n"]);
        $this->git($repo, ['add', '--', 'a.php']);
        $this->git($repo, ['commit', '-q', '-m', 'seed']);
        $this->write($repo, ['a.php' => "<?php\nfunction a() { return 2; }\n"]);
        $this->git($repo, ['commit', '-q', '-am', 'change']);

        $absent = $repo . '/no-such-dir';
        $config = Config::defaults([$repo, $absent])->withOverrides(['diff_base' => 'HEAD~1']);
        $state  = new PipelineState($config);

        (new ScanningStage())->run($state, new BufferedOutput());

        $this->assertNull($state->scanError, 'a missing root is disclosed, not an abort (once-S37 posture)');
        $this->assertSame([realpath($repo . '/a.php')], $state->diffBaseFiles);

        // The probe (resolveDiffCohort unmatched) and the walk (scanner
        // skipNotes) state the same fact in the same dialect; the merge
        // dedupes it — one note, an honest census, no double count.
        $rootNotes = array_values(array_filter(
            $state->scanNotes,
            static fn (string $n): bool => str_contains($n, 'does not exist'),
        ));
        $this->assertCount(1, $rootNotes, 'the missing root is counted exactly once: ' . print_r($state->scanNotes, true));
        $this->assertSame('scan root ' . $absent . ' does not exist', $rootNotes[0]);
    }

    // ── helpers (ScanningStageTest idiom) ──────────────────────────────

    /** @param array<string, string> $files rel-path => contents */
    private function write(string $repo, array $files): void
    {
        foreach ($files as $rel => $contents) {
            $abs = $repo . '/' . $rel;
            $dir = dirname($abs);
            if (!is_dir($dir)) {
                $this->assertNotFalse(mkdir($dir, 0777, true));
            }
            $this->assertNotFalse(file_put_contents($abs, $contents));
        }
    }

    /** @param list<string> $args git subcommand argv (run inside $dir) */
    private function git(string $dir, array $args): void
    {
        $argv = ['git', '-C', $dir,
            '-c', 'user.email=test@phpdup.invalid',
            '-c', 'user.name=phpdup-test',
            '-c', 'commit.gpgsign=false',
            '-c', 'core.hooksPath=/dev/null',
            ...$args,
        ];
        $cmd  = implode(' ', array_map('escapeshellarg', $argv));
        $out  = [];
        $code = 0;
        exec($cmd . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, 'git ' . implode(' ', $args) . ' failed: ' . implode("\n", $out));
    }

    private function makeRepo(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s68-' . (++$this->dirSeq) . '-' . getmypid() . '-' . spl_object_id($this);
        $this->assertNotFalse(mkdir($dir, 0777, true));
        $this->tmpDirs[] = $dir;
        $this->git($dir, ['init', '-q', '-b', 'main']);

        return $dir;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($items as $item) {
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
