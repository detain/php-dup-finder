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
 * roster-S46 — the OTHER SHOE of roster-S35's store-and-verify law,
 * end-to-end over the real git transport.
 *
 * HistoryCacheContentBindingTest (unit) pinned the defensive half: a
 * capture stored under content hash X is REFUSED when the bytes have
 * moved. What it could not show is the product consequence — that the
 * blame answer genuinely CHANGES when the worktree dirties under an
 * unchanged HEAD, and genuinely returns when the bytes return. Without
 * the binding, the warm replay would keep serving the clean verdict
 * forever: blame with no rev reads the WORKING TREE, so 'same HEAD' is
 * not 'same answer'.
 *
 * Legs (one test, ordered narrative — the story is the pin):
 *  1. plant a tracked twin pair, warm analyzer, disk capture lands,
 *     members answer the seed HEAD (in_sync, last_sha prefix == HEAD).
 *  2. dirty ONLY the working tree (shared region 5..8 of b.php; HEAD
 *     proven unchanged via rev-parse before the re-run) and run a FRESH
 *     analyzer against the SAME cache dir. The content-keyed door
 *     refuses b's stale capture, blame re-runs, the null-sha region
 *     surfaces, and the verdict flips to unmeasurable/uncommitted_member
 *     with b's last_sha null — while a's untouched capture REPLAYS from
 *     disk (its last_sha still answers the seed HEAD).
 *  3. restore the exact bytes, fresh analyzer again: the answer flips
 *     back and the rows are identical to leg 1 (byte-identity of the
 *     content key, not just its difference).
 *
 * The capture file census (one scoped entry per member, constant across
 * the three legs) pins that b's re-store OVERWRITES its key under the
 * same digest — the key is (head, file, scope); the content rides the
 * payload as the verifier, which is exactly what makes leg 2 refuse.
 *
 * In-process analyzer drive is the GitDirTransportTest/RootMismatchE2ETest
 * idiom; -C-anchored fixture calls (S16 law); everything under a uniqid
 * tmp, never a real user repository; no network.
 */
final class GitHistoryDirtyWorktreeE2ETest extends TestCase
{
    private const WINDOW_START = 5;
    private const WINDOW_END   = 8;

    private string $tmp = '';
    private string $repo = '';
    private string $cache = '';

    /** Clean bytes of the twin pair, captured at plant for exact restore. */
    private string $twinClean = '';

    protected function setUp(): void
    {
        [, , $code] = GitCli::run(['git', '--version']);
        if ($code !== 0) {
            self::markTestSkipped('git binary is required for the roster-005 store-and-verify shoe');
        }
        $base = sys_get_temp_dir() . '/phpdup_s46e2e_' . uniqid('t', true);
        mkdir($base, 0o775, true);
        $this->tmp   = (string) realpath($base);
        $this->repo  = $this->tmp . '/repo';
        $this->cache = $this->tmp . '/cache';
        mkdir($this->repo, 0o775, true);

        // 20-line twin pair; lines 5..8 byte-identical across both files
        // (the cluster's shared arms), the rest padding so the scoped
        // window is a real slice, not the whole file.
        $this->twinClean = $this->twinBody(0);
        file_put_contents($this->repo . '/a.php', $this->twinClean);
        file_put_contents($this->repo . '/b.php', $this->twinClean);

        $this->gitIn(['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->gitIn(['add', '-A']);
        $this->gitIn(['-c', 'user.name=S46 Bot', '-c', 'user.email=s46@example.invalid', 'commit', '-q', '-m', 'Seed twin pair']);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $this->removeDir($this->tmp);
        }
    }

    public function testDirtyWorktreeUnderUnchangedHeadFlipsTheContentKeyedAnswer(): void
    {
        $head = GitCli::headSha($this->repo);
        self::assertIsString($head);

        // ---- leg 1: warm the capture at a clean tree.
        $first = $this->correlate();
        self::assertCount(1, $first->rows);
        self::assertSame('in_sync', $first->rows[0]['verdict'], 'clean twin pair measures today');
        $byFile = $this->membersByFile($first->rows[0]);
        self::assertSame(substr($head, 0, 12), $byFile['a.php']['last_sha'], 'a blames the seed commit');
        self::assertSame(substr($head, 0, 12), $byFile['b.php']['last_sha'], 'b blames the seed commit');
        self::assertCount(2, $this->captures(), 'one scoped capture per member file');

        // ---- leg 2: dirty ONLY b's shared region in the WORKING TREE.
        $dirty = $this->twinBody(1);
        self::assertNotSame($this->twinClean, $dirty);
        file_put_contents($this->repo . '/b.php', $dirty);

        self::assertSame($head, GitCli::headSha($this->repo), 'the premise of the whole step: HEAD is UNCHANGED while the tree dirties');

        $second = $this->correlate();
        self::assertSame($head, GitCli::headSha($this->repo), 'the re-run itself must not move HEAD');
        $row2 = $second->rows[0];
        self::assertSame('unmeasurable', $row2['verdict'], 'the SAME cluster at the SAME head under dirtied bytes must NOT replay the clean verdict — without the roster-S35 content binding this is exactly where the stale capture would silently win');
        self::assertSame('uncommitted_member', $row2['reason'], 'the null-sha blame region surfaces as the existing honest reason');
        $byFile2 = $this->membersByFile($row2);
        self::assertNull($byFile2['b.php']['last_sha'], 'b is blamed to the working tree — uncommitted');
        self::assertSame(substr($head, 0, 12), $byFile2['a.php']['last_sha'], 'a is untouched: its capture replays and still answers the seed HEAD');
        self::assertSame(
            $byFile['a.php']['last_date'],
            $byFile2['a.php']['last_date'],
            'the replayed leg is byte-identical, not merely similar',
        );
        self::assertCount(2, $this->captures(), 'b re-stored OVER its own (head, file, digest) key — content rides the payload as verifier, never as key');

        // ---- leg 3: restore exact bytes; the answer flips back.
        file_put_contents($this->repo . '/b.php', $this->twinClean);
        $third = $this->correlate();
        self::assertSame($first->rows, $third->rows, 'content-keyed means CONTENT-keyed: original bytes, original answer, rows and all');
        self::assertSame($head, GitCli::headSha($this->repo));
        self::assertCount(2, $this->captures());
    }

    // ------------------------------------------------------------------ harness

    /** Twin body; $variant shifts the shared 5..8 region's bytes. */
    private function twinBody(int $variant): string
    {
        $body = "<?php\nfunction s46_twin(\$x) {\n    \$s = 0;\n    for (\$i = 0; \$i < \$x; \$i++) {\n";
        for ($i = 5; $i <= 8; $i++) {
            $body .= $variant === 0
                ? "        \$s = \$s + \$i;\n"
                : "        \$s = \$s * " . ($i + $variant) . ";\n";
        }
        $body .= "    }\n    return \$s;\n}\n";
        for ($i = 12; $i <= 20; $i++) {
            $body .= "\$pad{$i} = {$i};\n";
        }
        return $body;
    }

    private function correlate(): ClusterHistory
    {
        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$this->repo],
            exclude:  [],
            history:  true,
            cacheDir: $this->cache,
        ));
        $block = static fn (string $file): Block => new Block(
            $file,
            new LineRange(self::WINDOW_START, self::WINDOW_END),
            'function',
            null,
            null,
            's46_twin',
            new \PhpParser\Node\Stmt\Nop(),
        );
        return $analyzer->correlate([new Cluster(
            's46-e2e',
            [$block($this->repo . '/a.php'), $block($this->repo . '/b.php')],
            1.0,
            true,
        )]);
    }

    /** @param array<string, mixed> $row @return array<string, array<string, mixed>> */
    private function membersByFile(array $row): array
    {
        $out = [];
        foreach ($row['members'] as $m) {
            $out[basename((string) $m['file'])] = $m;
        }
        return $out;
    }

    /** @return list<string> */
    private function captures(): array
    {
        return glob($this->cache . '/history/blame/*.json') ?: [];
    }

    /** @param list<string> $argv */
    private function gitIn(array $argv): void
    {
        [, $stderr, $code] = GitCli::run(array_merge(['git', '-C', $this->repo], $argv));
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
