<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\ClusterHistory;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\GitCli;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S27 (fixes roster-023) — the false-untracked_files cascade is
 * dead end-to-end over the REAL git transport.
 *
 * The pre-fix cascade: git answered a root that $abs does not sit under
 * (dialect spelling or a worktree indirection — the core.worktree swap
 * below reproduces the same shape Linux-natively), relOf() blind-sliced
 * a byte-artifact like 'ub/a.php' off it, that artifact rode into
 * `git -C <root> blame -- <artifact>`, the blame died non-zero, and the
 * failure branch accused the member of untracked_files — for members
 * that ARE tracked, provably, in their own repository. The false note
 * shipped.
 *
 * Post-fix the guard answers the honest cross_repository_cluster bucket
 * (the file's existing vocabulary) BEFORE blame ever runs. The control
 * leg pins the other half of the law: a matched prefix still emits the
 * historic byte-identical rel — members[].file and the collectAliases/
 * co_change legs ride true 'sub/a.php'-shaped rels, so the Golden
 * surfaces move zero bytes.
 *
 * In-process analyzer drive is the GitDirTransportTest idiom: what this
 * step pins is the analyzer + GitCli leg; the CLI plumbing over the
 * same analyzer is already covered by GitHistoryCorrelationE2ETest.
 * Fixture git calls are -C-anchored (the S16 law: cwd is never
 * load-bearing) and every repo here is planted under a uniqid tmp —
 * never a real user repository.
 */
final class GitHistoryRootMismatchE2ETest extends TestCase
{
    private const TWIN = "<?php\nfunction s27_twin(\$x) {\n    \$s = 0;\n    for (\$i = 0; \$i < \$x; \$i++) {\n        \$s = \$s + \$i;\n    }\n    return \$s;\n}\n";

    private string $tmp = '';
    private string $alien = '';
    private string $scan = '';

    protected function setUp(): void
    {
        [, , $code] = GitCli::run(['git', '--version']);
        if ($code !== 0) {
            self::markTestSkipped('git binary is required for the roster-023 cascade fixture');
        }
        $base = sys_get_temp_dir() . '/phpdup_s27e2e_' . uniqid('t', true);
        mkdir($base, 0o775, true);
        $this->tmp = (string) realpath($base);

        // The DECOY ROOT: a real repository with its own lineage — it
        // supplies a valid HEAD (so resolveRepo accepts it) and is the
        // path the swapped discovery answers.
        $this->alien = $this->makeRepo('alien', ['other.php']);
        // The REPO UNDER SCAN: twin members genuinely TRACKED here.
        $this->scan = $this->makeRepo('scan', ['sub/a.php', 'sub/b.php']);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
    }

    public function testWorktreeIndirectionRoutesToHonestBucketNotFalseUntracked(): void
    {
        $this->swapToAlienWorktree();

        // Non-vacuity of the mismatch: discovery genuinely answers a
        // root the members do not live under.
        $resolved = GitCli::findRepositoryRoot($this->scan . '/sub');
        self::assertSame($this->alien, $resolved, 'the fixture must reproduce the roster-023 root/abs divergence');
        self::assertStringStartsNotWith($resolved . '/', $this->scan . '/sub/a.php');

        // And the accusation the old cascade made was FALSE: both
        // members are tracked in their home repo (its git-dir plus a
        // --work-tree override of the swap).
        [$stdout, , $code] = GitCli::run([
            'git', '-C', $this->scan,
            '--git-dir', $this->scan . '/.git',
            '--work-tree', $this->scan,
            'ls-files',
        ]);
        self::assertSame(0, $code);
        $tracked = array_map('trim', array_filter(explode("\n", (string) $stdout), static fn($l) => trim($l) !== ''));
        sort($tracked);
        self::assertSame(['sub/a.php', 'sub/b.php'], $tracked, 'the blamed members are tracked — the historic untracked_files note accused tracked files');

        $history = $this->correlatePair($this->scan, 'mismatch');

        self::assertCount(1, $history->rows);
        $row = $history->rows[0];
        self::assertSame('unmeasurable', $row['verdict']);
        self::assertSame(
            'cross_repository_cluster',
            $row['reason'],
            'the honest bucket answers BEFORE blame — never the historic false untracked_files',
        );
        self::assertSame([], $row['members'], 'buildRow publishes no corrupted member paths for a bucketed cluster');
        self::assertSame([], $row['co_change']);

        self::assertCount(1, $history->notes);
        self::assertStringContainsString('mix members from different repositories', $history->notes[0]);
        foreach ($history->notes as $note) {
            self::assertStringNotContainsString('untracked', $note, 'the false accusation is dead, notes grammar included');
        }

        // The exact byte-artifact the blind slice manufactured for this
        // abs exists nowhere in what was emitted.
        $garbage = ltrim(substr($this->scan . '/sub/a.php', strlen($this->alien)), '/');
        self::assertNotSame($this->scan . '/sub/a.php', $garbage);
        self::assertStringNotContainsString(
            $garbage,
            (string) json_encode([$history->rows, $history->notes], JSON_THROW_ON_ERROR),
            'a slice artifact like \'ub/a.php\' may never surface as a path',
        );
    }

    public function testControlRepoEmitsHonestRelsByteIdentically(): void
    {
        // Same pair, NO worktree swap: discovery answers the members'
        // own root, the prefix holds, and every leg rides real blame
        // and log bytes.
        $clean = $this->makeRepo('clean', ['sub/a.php', 'sub/b.php']);
        self::assertSame($clean, GitCli::findRepositoryRoot($clean . '/sub'));

        $history = $this->correlatePair($clean, 'control');

        self::assertCount(1, $history->rows);
        $row = $history->rows[0];
        self::assertSame('in_sync', $row['verdict'], 'the twin pair committed together still answers honestly');
        $files = array_map(static fn(array $m): string => $m['file'], $row['members']);
        sort($files);
        self::assertSame(
            ['sub/a.php', 'sub/b.php'],
            $files,
            'matched-prefix emission is byte-identical to the historic ltrim/substr answer — zero golden drift',
        );
        self::assertNotSame([], $row['co_change'], 'collectAliases seeded true rels: the co-change leg still pairs the members');
        self::assertSame(['sub/a.php', 'sub/b.php'], [$row['co_change'][0]['a'], $row['co_change'][0]['b']]);
        self::assertSame(1, $row['co_change'][0]['times']);
        foreach ($row['members'] as $member) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (string) $member['last_sha']);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $member['last_date']);
        }

        self::assertSame([], $history->notes, 'a healthy repo grows no honesty notes — bucket or otherwise');
    }

    // ------------------------------------------------------------------ fixture

    /**
     * Point the scan repo's working tree at the alien root: every
     * `--show-toplevel` from inside $scan now answers $alien, which
     * real member paths can never prefix. The same divergence shape as
     * the Windows-dialect root, reproducible natively on Linux.
     */
    private function swapToAlienWorktree(): void
    {
        $this->gitIn($this->scan, ['config', 'core.worktree', $this->alien]);
    }

    /**
     * @param list<string> $relFiles files (relative) to plant and commit
     */
    private function makeRepo(string $name, array $relFiles): string
    {
        $dir = $this->tmp . '/' . $name;
        foreach ($relFiles as $rel) {
            $path = $dir . '/' . $rel;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o775, true);
            }
            file_put_contents($path, $rel === 'other.php' ? "<?php\n// decoy lineage\n" : self::TWIN);
        }
        $this->gitIn($dir, ['-c', 'init.defaultBranch=main', 'init', '-q', '.']);
        $this->gitIn($dir, ['config', 'user.name', 'S27']);
        $this->gitIn($dir, ['config', 'user.email', 's27@t']);
        $this->gitIn($dir, ['add', '-A']);
        $this->gitIn($dir, ['commit', '-q', '-m', 'roster-S27 fixture seed']);
        return (string) realpath($dir);
    }

    /**
     * Drive the analyzer over one two-member twin cluster, in-process.
     */
    private function correlatePair(string $repoRoot, string $cacheTag): ClusterHistory
    {
        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$repoRoot],
            exclude:  [],
            history:  true,
            cacheDir: $this->tmp . '/cache-' . $cacheTag,
        ));

        $block = static fn(string $file): Block => new Block(
            $file,
            new LineRange(1, 8),
            'function',
            null,
            null,
            's27_twin',
            new \PhpParser\Node\Stmt\Nop(),
        );
        $cluster = new Cluster(
            's27-e2e',
            [$block($repoRoot . '/sub/a.php'), $block($repoRoot . '/sub/b.php')],
            1.0,
            true,
        );

        return $analyzer->correlate([$cluster]);
    }

    /** @param list<string> $argv */
    private function gitIn(string $dir, array $argv): void
    {
        [$stdout, $stderr, $code] = GitCli::run(array_merge(['git', '-C', $dir], $argv));
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . " => $code: $stderr");
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
