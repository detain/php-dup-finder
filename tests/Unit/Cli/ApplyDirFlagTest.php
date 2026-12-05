<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Refactor\ApplyExtractor;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S199 (php-dup-finder-once-227): --apply-dir <path> — the apply
 * artifacts stop being CWD-fixed.
 *
 * Pins the whole contract surface:
 *  - honored END-TO-END (extraction lands under the named root, real apply,
 *    zero refactored/ beside the tree);
 *  - relative DIR absolutizes against the LAUNCH cwd, once (the --apply
 *    anchor law, now about the named root);
 *  - the overwrite-safety gate: an existing NON-EMPTY named root refuses a
 *    REAL apply before any analysis (exit 3, root + foreign entries named,
 *    nothing touched); an empty root is admitted; a cross-run phpdup root
 *    still answers with S88's more specific diagnosis; the PREVIEW posture
 *    is exempt on purpose;
 *  - the S29 symlink door rides the user-named root too;
 *  - blank / control-byte paths refuse at admission (exit 2, the S09/S10
 *    boundary doctrine — the forged byte is NAMED, the raw bytes never echo);
 *  - INERT without an apply posture (opt-in-only law);
 *  - default UNSET behaves byte-identically to today ('refactored' literal —
 *    the GONE invariant the CliDefaultShadowingTest pins also guard);
 *  - the root config file's "apply_dir" is honored, and the flag outranks
 *    the file.
 *
 * Fixture bytes are the output-S53 namespaced_strict pair (the known-
 * applicable notify() family the E2E apply suite drives) materialized into a
 * private /dev/shm scratch so the real pipeline runs hermetically (--plain
 * --no-cache, serial lanes, no CWD pollution).
 */
final class ApplyDirFlagTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            self::removeTree($dir);
        }
        $this->scratchDirs = [];
        parent::tearDown();
    }

    public function testRealApplyLandsUnderNamedRoot(): void
    {
        $root = $this->makeTree();
        $out = $root . '/chosen/deep';

        [$exit, $text] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=' . $out,
        ]);

        self::assertSame(0, $exit, $text);
        self::assertFileExists($out . '/apply-summary.md');
        self::assertFileExists(ApplyExtractor::bootstrapStubPath($out));
        self::assertDirectoryExists($out . '/' . ApplyExtractor::ARTIFACT_NAMESPACE);
        self::assertDirectoryExists($out . '/backup');
        // Nothing landed in the historical CWD-fixed window beside the tree.
        self::assertDirectoryDoesNotExist($root . '/tree/refactored');
        // The members were rewritten to fully-qualified artifact delegation.
        $high = (string) file_get_contents($root . '/tree/src/NotifyHigh.php');
        self::assertStringContainsString('\\' . ApplyExtractor::ARTIFACT_NAMESPACE . '\\', $high);
        // The summary's bootstrap row names the user root, not ./refactored.
        self::assertStringContainsString(ApplyExtractor::bootstrapStubPath($out), (string) file_get_contents($out . '/apply-summary.md'));
        self::assertStringNotContainsString('refused', $text);
    }

    public function testRelativeDirAbsolutizesAgainstLaunchCwd(): void
    {
        $root = $this->makeTree();
        $cwd = getcwd();
        chdir($root);
        try {
            [$exit, $text] = $this->runAnalyze($root . '/tree', [
                '--apply', '--dry-run=false', '--apply-dir=rel/out',
            ]);
        } finally {
            chdir((string) $cwd);
        }

        self::assertSame(0, $exit, $text);
        self::assertFileExists($root . '/rel/out/apply-summary.md');
        self::assertDirectoryDoesNotExist($root . '/tree/refactored');
    }

    public function testDefaultUnchangedWithoutFlag(): void
    {
        // The GONE invariant: no flag, no file key — the historical
        // ./refactored lands byte-for-byte as before once-S199.
        $root = $this->makeTree();
        $cwd = getcwd();
        chdir($root);
        try {
            [$exit, $text] = $this->runAnalyze($root . '/tree', [
                '--apply', '--dry-run=false',
            ]);
        } finally {
            chdir((string) $cwd);
        }

        self::assertSame(0, $exit, $text);
        self::assertFileExists($root . '/refactored/apply-summary.md');
        self::assertFileExists(ApplyExtractor::bootstrapStubPath($root . '/refactored'));
    }

    public function testEmptyExistingDirIsAdmitted(): void
    {
        $root = $this->makeTree();
        $out = $root . '/empty-target';
        mkdir($out, 0o777, true);

        [$exit, $text] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=' . $out,
        ]);

        self::assertSame(0, $exit, $text);
        self::assertFileExists($out . '/apply-summary.md');
    }

    public function testNonEmptyExistingDirRefusesRealApply(): void
    {
        $root = $this->makeTree();
        $out = $root . '/someone-elses-tree';
        mkdir($out . '/notes', 0o777, true);
        file_put_contents($out . '/important.txt', 'do not touch');
        file_put_contents($out . '/notes/inner.txt', 'also mine');

        [$exit, $text] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=' . $out,
        ]);

        self::assertSame(3, $exit, $text);
        self::assertStringContainsString('--apply-dir target', $text);
        self::assertStringContainsString('already exists and is not empty', $text);
        self::assertStringContainsString('important.txt', $text);
        self::assertStringContainsString('notes', $text);
        self::assertStringContainsString('No analysis was run and no file was written.', $text);
        // Nothing of ours landed; the foreign bytes are untouched.
        self::assertDirectoryDoesNotExist($out . '/' . ApplyExtractor::ARTIFACT_NAMESPACE);
        self::assertFileDoesNotExist($out . '/apply-summary.md');
        self::assertSame('do not touch', file_get_contents($out . '/important.txt'));
        // And the historical window was not created as a fallback either.
        self::assertDirectoryDoesNotExist($root . '/refactored');
    }

    public function testPhpdupMarkedRootStillAnswersWithCrossRunGate(): void
    {
        // Ordering law: S88 (earlier phpdup generation) is MORE specific
        // than S199 (foreign occupancy) and must speak first — its remedy
        // names the backup/ originals the first apply depends on.
        $root = $this->makeTree();
        $out = $root . '/used-once';
        [$exit] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=' . $out,
        ]);
        self::assertSame(0, $exit);

        [$exit2, $text2] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=' . $out,
        ]);

        self::assertSame(3, $exit2, $text2);
        self::assertStringContainsString('earlier real apply', $text2);
    }

    public function testSymlinkNamedRootRefusesInBothPostures(): void
    {
        $root = $this->makeTree();
        mkdir($root . '/elsewhere', 0o777, true);
        $link = $root . '/link-target';
        self::assertTrue(symlink($root . '/elsewhere', $link));

        foreach ([[], ['--dry-run=false']] as $tail) {
            [$exit, $text] = $this->runAnalyze($root . '/tree', array_merge(
                ['--apply', '--apply-dir=' . $link],
                $tail,
            ));
            self::assertSame(3, $exit, $text);
            self::assertStringContainsString('is a symbolic link', $text);
            self::assertStringContainsString('elsewhere', $text);
        }
        self::assertDirectoryIsEmpty($root . '/elsewhere');
    }

    public function testPreviewPostureIntoExistingTreeIsExempt(): void
    {
        // apply.diff is an always-overwritten named artifact (written
        // atomically) — the S199/S88 preview exemption the docs state.
        $root = $this->makeTree();
        $out = $root . '/busy';
        mkdir($out, 0o777, true);
        file_put_contents($out . '/keep.txt', 'kept');

        [$exit, $text] = $this->runAnalyze($root . '/tree', ['--apply', '--apply-dir=' . $out]);

        self::assertSame(0, $exit, $text);
        self::assertFileExists($out . '/apply.diff');
        self::assertSame('kept', file_get_contents($out . '/keep.txt'));
        self::assertDirectoryDoesNotExist($root . '/tree/refactored');
    }

    public function testInertWithoutApplyPosture(): void
    {
        $root = $this->makeTree();
        $out = $root . '/never-created';

        [$exit, $text] = $this->runAnalyze($root . '/tree', ['--apply-dir=' . $out]);

        self::assertSame(0, $exit, $text);
        self::assertDirectoryDoesNotExist($out);
    }

    public function testControlBytePathRefusesAtAdmission(): void
    {
        $root = $this->makeTree();
        $poisoned = 'evil' . "\n" . 'Summary-forged';

        [$exit, $text] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=' . $poisoned,
        ]);

        self::assertSame(2, $exit, $text);
        self::assertStringContainsString('refused to embed the apply directory path', $text);
        self::assertStringContainsString('newline (0x0A)', $text);
        // The visible screen, not the raw bytes: no bare forged line break
        // echoes the payload back (S10 doctrine).
        self::assertStringNotContainsString("evil\nSummary-forged", $text);
    }

    public function testBlankPathRefusesAtAdmission(): void
    {
        $root = $this->makeTree();

        [$exit, $text] = $this->runAnalyze($root . '/tree', [
            '--apply', '--dry-run=false', '--apply-dir=   ',
        ]);

        self::assertSame(2, $exit, $text);
        self::assertStringContainsString('apply_dir must not be blank', $text);
    }

    public function testConfigFileValueIsHonoredAndFlagOutranksIt(): void
    {
        $root = $this->makeTree();
        file_put_contents($root . '/phpdup.json', json_encode([
            'apply' => true,
            'apply_dir' => $root . '/from-file',
        ]));

        [$exit, $text] = $this->runAnalyze($root . '/tree/src', [
            '--config=' . $root . '/phpdup.json', '--dry-run=false',
        ]);
        self::assertSame(0, $exit, $text);
        self::assertFileExists($root . '/from-file/apply-summary.md');

        // The flag outranks the file (same precedence law as 'apply').
        file_put_contents($root . '/phpdup.json', json_encode([
            'apply' => true,
            'apply_dir' => $root . '/loses-the-disagreement',
        ]));
        [$exit2, $text2] = $this->runAnalyze($root . '/tree/src', [
            '--config=' . $root . '/phpdup.json',
            '--dry-run=false', '--apply-dir=' . $root . '/flag-wins',
        ]);
        self::assertSame(0, $exit2, $text2);
        self::assertFileExists($root . '/flag-wins/apply-summary.md');
        self::assertDirectoryDoesNotExist($root . '/loses-the-disagreement');
    }

    public function testLoaderAdmissionDoors(): void
    {
        $loader = new ConfigLoader();
        $base = $loader->load(['/dev/null'], null, []);
        self::assertNull($base->applyDir, 'unset keeps the historical null (Command emits the literal)');

        $resolved = $loader->load(['/dev/null'], null, ['apply_dir' => '/tmp/s199-door']);
        self::assertSame('/tmp/s199-door', $resolved->applyDir);

        // Wrong shape refuses at the nes door, exit-2 family message.
        try {
            $loader->validate(['apply_dir' => 123], 'test');
            self::fail('non-string apply_dir must refuse');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('apply_dir must be a non-empty string', $e->getMessage());
        }
        try {
            $loader->validate(['apply_dir' => ''], 'test');
            self::fail('empty apply_dir must refuse at the file door');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('apply_dir must be a non-empty string', $e->getMessage());
        }

        // The CLI-dict lane skips validate() — the shared Config ctor owns
        // the deeper screens, and it speaks for BOTH lanes.
        try {
            $loader->load(['/dev/null'], null, ['apply_dir' => "\0sneak"]);
            self::fail('NUL-bearing apply_dir must refuse at construction');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('NUL byte (0x00)', $e->getMessage());
        }
        try {
            $loader->load(['/dev/null'], null, ['apply_dir' => '   ']);
            self::fail('whitespace-only apply_dir must refuse at construction');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('must not be blank', $e->getMessage());
        }
    }

    public function testConfigConstructionFreezesNullDefault(): void
    {
        // Opt-in-only at the value-object tier: defaults() never carries a
        // root, and withOverrides keeps an absent key inert.
        $config = (new ConfigLoader())->load(['/dev/null'], null, []);
        self::assertNull($config->applyDir);
        self::assertNull($config->withOverrides(['similarity_threshold' => 0.9])->applyDir);
    }

    // --------------------------------------------------------------- helpers

    /** @return array{0:int,1:string} */
    private function runAnalyze(string $scanPath, array $tail): array
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());

        $output = new BufferedOutput();
        $exit = $app->run(new ArgvInput(array_merge(
            ['phpdup', 'analyze', $scanPath, '--plain', '--no-cache'],
            // The ApplyEndToEndTest harness tail — the only knob set under
            // which the notify() pair clusters at fixture size (same
            // doctrine as the committed apply suite, line 384 et al.).
            ['--max-df=0.5', '--min-block-size=3', '--workers=1', '--min-impact=5'],
            $tail,
        )), $output);

        return [$exit, $output->fetch()];
    }

    /**
     * Materialize the output-S53 namespaced_strict pair (the known-
     * applicable notify() family) under <scratch>/tree/src and return the
     * scratch root. --no-cache + <8 items keep every run serial/hermetic.
     */
    private function makeTree(): string
    {
        $root = '/dev/shm/phpdup-s199-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($root . '/tree/src', 0o777, true));
        $this->scratchDirs[] = $root;

        $pair = [
            'NotifyHigh.php' => <<<'PHP'
                <?php
                declare(strict_types=1);

                namespace App\Ledger;

                final class NotifyHigh
                {
                    public function notify(string $user, int $score): string
                    {
                        $tag = strtoupper($user);
                        $line = render($tag, 'high');
                        return $line;
                    }

                    public function keepMe(): string
                    {
                        return 'HIGH-KEPT';
                    }
                }
                PHP,
            'NotifyLow.php' => <<<'PHP'
                <?php
                declare(strict_types=1);

                namespace App\Ledger;

                final class NotifyLow
                {
                    public function notify(string $user, int $score): string
                    {
                        $tag = strtoupper($user);
                        $line = render($tag, 'low');
                        return $line;
                    }

                    public function keepMe(): string
                    {
                        return 'LOW-KEPT';
                    }
                }
                PHP,
        ];
        foreach ($pair as $name => $body) {
            file_put_contents($root . '/tree/src/' . $name, $body . "\n");
        }

        return $root;
    }

    private static function assertDirectoryIsEmpty(string $dir): void
    {
        $entries = array_diff((array) scandir($dir), ['.', '..']);
        self::assertSame([], array_values($entries), "expected empty directory: {$dir}");
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                self::removeTree($path);
            } else {
                @chmod($path, 0o644);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
