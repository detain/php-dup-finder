<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * once-S21a (php-dup-finder-once-043, leg a): the Command count-phrase
 * family — diff-base cohort lines, the named-root refusal, the unmatched
 * disclosure — routes through the shared CountPhrase seam. Every venue
 * carries a singular arm (the grammar the lazy '%d changed file(s)' form
 * could never render) and a plural control pinning the post-sweep bytes;
 * the retired '(s)' literals are source-shape guards, and the shell-S34
 * Markup::escape census (37) is a program invariant this sweep preserves
 * 1:1.
 */
final class CommandCountGrammarTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            self::deleteTree($dir);
        }
    }

    private static function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    private function repo(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s21a-' . uniqid('', true) . '-' . getmypid();
        $this->dirs[] = $dir;
        self::assertNotFalse(mkdir($dir, 0777, true));
        $this->git($dir, ['init', '-q', '-b', 'main']);
        $this->git($dir, ['commit', '-q', '--allow-empty', '-m', 'init']);

        return $dir;
    }

    /** @param array<string,string|null> $changes */
    private function commit(string $dir, array $changes, string $msg = 'change'): void
    {
        foreach ($changes as $rel => $contents) {
            if ($contents === null) {
                $this->git($dir, ['rm', '-q', '--', $rel]);
                continue;
            }
            $abs = $dir . '/' . $rel;
            if (!is_dir(dirname($abs))) {
                self::assertNotFalse(mkdir(dirname($abs), 0777, true));
            }
            self::assertNotFalse(file_put_contents($abs, $contents));
            $this->git($dir, ['add', '--', $rel]);
        }
        $this->git($dir, ['commit', '-q', '-m', $msg]);
    }

    /** @param list<string> $args */
    private function git(string $dir, array $args): void
    {
        $argv = ['git', '-C', $dir,
            '-c', 'user.email=test@phpdup.invalid',
            '-c', 'user.name=phpdup-test',
            '-c', 'commit.gpgsign=false',
            '-c', 'core.hooksPath=/dev/null',
            ...$args,
        ];
        exec(implode(' ', array_map('escapeshellarg', $argv)) . ' > /dev/null 2>&1', $out, $code);
        $this->assertSame(0, $code, 'git ' . implode(' ', $args) . ' failed');
    }

    private function tester(): CommandTester
    {
        $app = new Application('phpdup');
        $app->add(new Command());
        $tester = new CommandTester($app->find('analyze'));

        return $tester;
    }

    // ── C3: the cohort admission line ──────────────────────────────────

    public function testSingleChangedFileSingularizesTheAdmissionLine(): void
    {
        $repo = $this->repo();
        $this->commit($repo, ['one.php' => "<?php\nfunction s21aOne() { return 1; }\n"]);

        $tester = $this->tester();
        $exit = $tester->execute(['paths' => [$repo], '--diff-base' => 'HEAD~1']);
        $this->assertSame(0, $exit, 'display: ' . $tester->getDisplay());
        // Pre-sweep bytes were '1 changed file(s) from'; the seam renders
        // the noun-agreed headline (deliberate change, both disclosed).
        $this->assertStringContainsString(
            'diff-base HEAD~1: 1 changed file from git diff --name-only HEAD~1..HEAD',
            $tester->getDisplay(),
        );
    }

    public function testPluralChangedFilesControl(): void
    {
        $repo = $this->repo();
        $clone = "<?php\nfunction s21aTwin() { \$a = 7; \$b = \$a + 40; return \$b; }\n";
        $this->commit($repo, [
            'one.php' => $clone,
            'two.php' => $clone,
        ]);

        $tester = $this->tester();
        $exit = $tester->execute(['paths' => [$repo], '--diff-base' => 'HEAD~1']);
        $this->assertSame(0, $exit, 'display: ' . $tester->getDisplay());
        // Pre-sweep bytes were '2 changed file(s) from'; post-sweep
        // '2 changed files from' — the '(s)' family changes at every n by
        // design (the acceptance grep retires the lazy-plural spelling).
        $this->assertStringContainsString(
            'diff-base HEAD~1: 2 changed files from git diff --name-only HEAD~1..HEAD',
            $tester->getDisplay(),
        );
    }

    // ── C1 + C2: the empty-cohort refusal and its unmatched tail ───────

    public function testRefusalRootNounAndSingularUnmatchedTail(): void
    {
        $repo = $this->repo();
        $this->commit($repo, ['gone.php' => "<?php\nfunction s21aGone() { return 3; }\n"]);
        $this->commit($repo, ['gone.php' => null], 'delete it');

        $tester = $this->tester();
        $exit = $tester->execute(
            ['paths' => [$repo], '--diff-base' => 'HEAD~1'],
            ['capture_stderr_separately' => true],
        );
        $combined = $tester->getErrorOutput() . $tester->getDisplay();
        $this->assertSame(2, $exit, 'combined: ' . $combined);
        // One named root -> bare 'root'; one changed path under it gone
        // from disk -> seam phrase + 'is' (D4-family tail at n=1).
        $this->assertStringContainsString('no changed files match the named scan root; refusing', $combined);
        $this->assertStringContainsString(' — 1 changed path in range is not on disk under the roots', $combined);
    }

    public function testRefusalPluralRootsAndUnmatchedControl(): void
    {
        $repo = $this->repo();
        $this->commit($repo, [
            'code/a1.php' => "<?php\nfunction s21aA1() { return 1; }\n",
            'side/keep.php' => "<?php\nfunction s21aKeep() { return 0; }\n",
            'side/sa.php' => "<?php\nfunction s21aSa() { return 7; }\n",
            'side/sb.php' => "<?php\nfunction s21aSb() { return 8; }\n",
        ]);
        // git rm prunes emptied dirs, and Command admits only roots that
        // exist on disk — the side/ survivor keeps the named root alive.
        $this->commit($repo, ['side/sa.php' => null, 'side/sb.php' => null], 'delete both side paths');

        $tester = $this->tester();
        $exit = $tester->execute(
            ['paths' => [$repo . '/code', $repo . '/side'], '--diff-base' => 'HEAD~1'],
            ['capture_stderr_separately' => true],
        );
        $combined = $tester->getErrorOutput() . $tester->getDisplay();
        $this->assertSame(2, $exit, 'combined: ' . $combined);
        // D4 pre-sweep bytes were 'named scan root(s)' and ' — 2 changed
        // path(s) in range are'; post-sweep both nouns agree, the verb
        // stays 'are' at n=2.
        $this->assertStringContainsString('no changed files match the named scan roots; refusing', $combined);
        $this->assertStringContainsString(' — 2 changed paths in range are not on disk under the roots', $combined);
    }

    // ── C4: the changed-but-gone disclosure under a live cohort ────────

    public function testGonePathDisclosureAgreesWithRootNounAndVerb(): void
    {
        $repo = $this->repo();
        $this->commit($repo, [
            'code/a1.php' => "<?php\nfunction s21aA1() { return 1; }\n",
            'side/keep.php' => "<?php\nfunction s21aKeep() { return 0; }\n",
        ]);
        $this->commit($repo, ['side/s1.php' => "<?php\nfunction s21aS1() { return 9; }\n"]);
        $this->commit($repo, [
            'code/a1.php' => "<?php\nfunction s21aA1() { return 97; }\n",
            'side/s1.php' => null,
        ], 'mixed mod + delete');

        $tester = $this->tester();
        $exit = $tester->execute(['paths' => [$repo . '/code', $repo . '/side'], '--diff-base' => 'HEAD~1']);
        $display = $tester->getDisplay();
        $this->assertSame(0, $exit, 'display: ' . $display);
        // D5 pre-sweep bytes were '1 changed file(s) from' and '1 changed
        // path(s) under the named root(s) are'; the seam renders one file,
        // one path, TWO named roots (the noun follows the named-root list,
        // not the gone-path count), and the verb agrees with its subject.
        $this->assertStringContainsString(
            'diff-base HEAD~1: 1 changed file from git diff --name-only HEAD~1..HEAD',
            $display,
        );
        $this->assertStringContainsString(
            '--diff-base: 1 changed path under the named roots is no longer on disk (deleted or renamed away); excluded from the cohort: side/s1.php',
            $display,
        );
    }

    // ── source-shape guards: retired literals gone, seam wired, wraps 1:1 ─

    public function testCommandSourceCarriesNoRetiredLazyPlurals(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/src/Cli/Command.php');
        foreach ([
            'changed file(s)',
            'changed path(s)',
            'named scan root(s)',
            'uncommitted tracked change(s)',
            'accepted finding(s)',
            'new duplicate cluster(s)',
        ] as $retired) {
            self::assertStringNotContainsString(
                $retired,
                $src,
                "once-S21a retired '{$retired}' from every live format string",
            );
        }
        self::assertSame(
            9,
            substr_count($src, 'CountPhrase::'),
            'the eight swept venues call the seam nine times (two sites carry a root noun too)',
        );
    }

    public function testShellS34MarkupEscapeCensusIsPreservedOneForOne(): void
    {
        // Program invariant (once-S62/S34 lineage): every raw echo at the
        // swept Command sinks rides exactly one Markup::escape wrap. The
        // once-S21a sweep must not drop or add any.
        // Re-pinned 37->42 (2026-12-14 guard-drift cure): once-S199 d612f93
        // added four wraps (two $applyRoot error sinks, the unreadable-entry
        // row through ControlText::displayable, the bootstrapStubPath echo)
        // and shell-S48 bf5034b added one (the replayed-ranges refusal
        // message). Every venue is a single wrap of an untrusted value —
        // no drop, no double-wrap — so the one-for-one law holds as-is.
        // Re-pinned 42->41 (sh-05, php-dup-finder-shell-005): the SECOND
        // diff_base config re-load retired with its friendly exit-2 echo of
        // the exception message (Markup::escape($e->getMessage())); the
        // pipeline config is now derived through Config::withoutDiffBase(),
        // a pure copy with no raw echo at that venue. No surviving wrap was
        // dropped or double-added — the one-for-one law holds unchanged.
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/src/Cli/Command.php');
        self::assertSame(41, substr_count($src, 'Markup::escape'));
    }
}
