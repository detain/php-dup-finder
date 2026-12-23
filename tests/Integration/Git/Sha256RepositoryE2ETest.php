<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\BlameIndex;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\GitCli;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S31 (fixes roster-022) — tier-2 gated E2E: the history leg
 * through REAL `git init --object-format=sha256` repositories.
 *
 * Feature-probe posture (the pcntl-gate idiom analog): every sha256 test
 * TRIES to create one throwaway repo; a host whose git lacks the knob
 * (pre-2.29, or a build without the experimental hash) earns a clear
 * SKIPPED, never a fake failure. Nothing here touches global git
 * config — identity rides repo-local `git config`, exactly like
 * GitCliEnvScrubTest::makeRepo. Host git version and probe outcome are
 * disclosed in the skip message / review-bank report.
 *
 * The finding's failure shape pinned IN REVERSE: pre-widen these tests
 * showed headSha null (no 64-hex match), the blame stream refused as
 * "not porcelain", and correlate bucketed both twins `no_repository`
 * while notes() printed 'outside any git repository' — a lie about a
 * repo the tool literally stands inside. Post-widen the members answer
 * real VERDICTS and the note is gone.
 *
 * The sha1 control test keeps the classic producer green through the
 * SAME code path (the {40,64} widening is a superset, never a swap).
 */
final class Sha256RepositoryE2ETest extends TestCase
{
    private string $tmp = '';

    private int $cacheSeq = 0;

    protected function setUp(): void
    {
        if (!self::gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }
        $this->tmp = sys_get_temp_dir() . '/phpdup_s31_e2e_' . uniqid('t', true);
        mkdir($this->tmp, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
    }

    // ------------------------------------------------------------------ tier 2: HEAD + blame + correlate over real sha256 git

    public function testSha256HeadShaReadsAsSixtyFourHex(): void
    {
        $repo = $this->sha256RepoOrNull('head');
        if ($repo === null) {
            $this->markTestSkipped($this->skipMessage());
        }

        $head = GitCli::headSha($repo);
        self::assertIsString($head, 'HEAD of a sha256 repo must READ — null here is the roster-022 lie-machine');
        self::assertSame(64, strlen($head), 'the real producer prints 64 hex');
        self::assertSame(1, preg_match('/^[0-9a-f]{40,64}$/', $head), 'the widened headSha gate accepts it byte-clean');
    }

    public function testSha256BlameStreamParsesIncludingTheSixtyFourZeroNullSha(): void
    {
        $repo = $this->sha256RepoOrNull('blame');
        if ($repo === null) {
            $this->markTestSkipped($this->skipMessage());
        }

        // The finding's hot path with teeth: the analyzed file carries an
        // UNCOMMITTED working-tree line, so real git prints its null sha at
        // 64 zeros — the exact byte the 40-char ZERO_SHA constant could not
        // see. Pre-S31 the widened header alone would promote that block to
        // a phantom commit; the width-aware null-sha arm maps it to null.
        file_put_contents($repo . '/t1.php', (string) file_get_contents($repo . '/t1.php') . "// working tree edit\n");

        [$stdout, , $code] = GitCli::run(['git', '-C', $repo, 'blame', '--porcelain', '--', 't1.php']);
        self::assertSame(0, $code);

        $index = BlameIndex::parse($stdout);
        self::assertNotNull($index, 'a real sha256 blame stream parses — the original refusal made every cluster unmeasurable');

        $zero64 = str_repeat('0', 64);
        $lineMap = $index->lineMap();
        self::assertArrayHasKey(6, $lineMap, 'the appended uncommitted line is blamed (fixture law: t1.php has 5 committed lines + 1 dirty)');
        self::assertNull($lineMap[6], 'real git prints its null sha at 64 zeros and the parser maps it to null, not to a phantom commit');
        self::assertNull($index->commit($zero64), "'Not Committed Yet' answers at either width: never a commit");
        foreach (array_keys($index->commits) as $sha) {
            self::assertSame(1, preg_match('/\A[0-9a-f]{40,64}\z/', $sha), 'every commit key is a fixed-width git sha — no zero-pseudo-commit rode in');
        }
    }

    public function testCorrelateAnswersRealVerdictsNotTheNoRepositoryLie(): void
    {
        $repo = $this->sha256RepoOrNull('correlate');
        if ($repo === null) {
            $this->markTestSkipped($this->skipMessage());
        }

        [$analyzer, $history] = $this->correlateTwins($repo);

        self::assertCount(1, $history->rows, 'the twin pair must reach a row at all');
        $row = $history->rows[0];
        self::assertSame('in_sync', $row['verdict'], 'members of a sha256 repo deliver the doc VERDICT, not the unmeasurable bucket');
        self::assertNull($row['reason'], 'no_repository was the lie — a clean sha256 repo answers with no reason at all');
        self::assertCount(2, $row['members']);
        foreach ($row['members'] as $member) {
            self::assertIsString($member['last_sha'], 'each member carries its real blamed last-touch (12-char abbrev of a 64-hex sha)');
            self::assertSame(12, strlen($member['last_sha']), 'the abbreviation law is width-independent: substr(head,0,12) of a 64-hex sha is still 12 hex');
            self::assertSame(1, preg_match('/\A[0-9a-f]{12}\z/', (string) $member['last_sha']), 'the verdict names its commit by hex derived from a 64-hex sha');
            self::assertIsString($member['last_date']);
        }

        foreach ($analyzer->notes() as $note) {
            self::assertStringNotContainsString('outside any git repository', (string) $note, 'the note stops lying about the repository the tool stands in');
        }
        self::assertSame([], $analyzer->notes(), 'a fully measurable run prints no history caveats at all');
    }

    public function testSha256HistoryCacheKeysRideTheHeadEightPrefix(): void
    {
        $repo = $this->sha256RepoOrNull('cache');
        if ($repo === null) {
            $this->markTestSkipped($this->skipMessage());
        }

        $head     = GitCli::headSha($repo);
        self::assertIsString($head);
        $cacheDir = $this->tmp . '/cache-' . (++$this->cacheSeq);

        [, $cold] = $this->correlateTwins($repo, $cacheDir);
        $coldRow  = $cold->rows[0];

        // The cache dir materializes blame+log blobs keyed by the first 8
        // hex of the (64-hex) head — no fixed-40 assumption in the store.
        $prefix = substr($head, 0, 8) . '-';
        $found  = [];
        foreach (['blame', 'log'] as $leg) {
            $dir     = $cacheDir . '/history/' . $leg;
            $blobs   = is_dir($dir) ? glob($dir . '/' . $prefix . '*.json') : [];
            $found[] = is_array($blobs) ? count($blobs) : 0;
        }
        self::assertGreaterThan(0, array_sum($found), 'a warm sha256 run stores history blobs under the head-8 key');

        [, $warm] = $this->correlateTwins($repo, $cacheDir);
        self::assertSame($coldRow, $warm->rows[0], 'cold vs warm answers are identical — the 64-hex head round-trips its cache honestly');
    }

    // ------------------------------------------------------------------ sha1 control (real producer, widened sites)

    public function testSha1ControlRepoStaysMeasurableThroughTheSamePath(): void
    {
        $dir = $this->tmp . '/sha1control';
        mkdir($dir, 0o777, true);
        self::assertSame(0, $this->gitIn($dir, ['-c', 'init.defaultBranch=main', 'init', '-q']));
        $this->seedTwins($dir);
        $repo = realpath($dir);
        self::assertIsString($repo);

        $head = GitCli::headSha($repo);
        self::assertIsString($head, 'the 40-hex producer keeps working — non-reversion on the real path');
        self::assertSame(40, strlen($head));

        [$analyzer, $history] = $this->correlateTwins($repo);
        self::assertSame('in_sync', $history->rows[0]['verdict']);
        self::assertSame([], $analyzer->notes(), 'width parity: sha1 runs answer with no caveats either');
    }

    // ------------------------------------------------------------------ fixture helpers

    /** @return array{0: ClusterHistoryAnalyzer, 1: \Phpdup\Git\ClusterHistory} */
    private function correlateTwins(string $repo, ?string $cacheDir = null): array
    {
        $cacheDir ??= $this->tmp . '/cache-' . (++$this->cacheSeq);
        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$repo],
            exclude:  [],
            cacheDir: $cacheDir,
            history:  true,
        ));
        $members = [];
        foreach (['t1.php', 't2.php'] as $i => $name) {
            $block  = new Block(
                file: $repo . '/' . $name,
                range: new LineRange(2, 4),
                kind: 'function',
                namespace: null,
                class: null,
                name: 's31_twin_' . $i,
                ast: new \PhpParser\Node\Stmt\Nop(),
            );
            $block->id = 'b-s31-' . $i;
            $members[] = $block;
        }
        $cluster = new Cluster('c-s31', $members, 1.0, false);
        $history = $analyzer->correlate([$cluster]);
        return [$analyzer, $history];
    }

    /**
     * Try-and-skip: init with --object-format=sha256; on hosts without the
     * knob git exits nonzero and the probe answers null (NEVER a config
     * change, NEVER a hard failure).
     */
    private function sha256RepoOrNull(string $name): ?string
    {
        $dir = $this->tmp . '/' . $name;
        mkdir($dir, 0o777, true);
        $code = $this->gitIn($dir, ['-c', 'init.defaultBranch=main', 'init', '-q', '--object-format=sha256']);
        if ($code !== 0) {
            return null;
        }
        $this->seedTwins($dir);
        $repo = realpath($dir);
        self::assertIsString($repo);
        return $repo;
    }

    /** Repo-local identity (never global config), 5-line twins, one commit. */
    private function seedTwins(string $dir): void
    {
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.name', 'S31 E2E']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.email', 's31@t']));
        $body = <<<'PHP'
            <?php
            function s31_twin($x) {
                $y = $x + 1;
                return $y * 2;
            }
            PHP . "\n";
        file_put_contents($dir . '/t1.php', $body);
        file_put_contents($dir . '/t2.php', $body);
        self::assertSame(0, $this->gitIn($dir, ['add', '-A']));
        self::assertSame(0, $this->gitIn($dir, ['commit', '-q', '-m', 'Seed sha256 twin pair']));
    }

    /** @param list<string> $argv */
    private function gitIn(string $dir, array $argv): int
    {
        $proc = proc_open(
            array_merge(['git', '-C', $dir], $argv),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tmp,
            getenv(),
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return $code;
    }

    private function skipMessage(): string
    {
        [$out] = GitCli::run(['git', '--version']);
        return sprintf(
            'host git (%s) cannot create --object-format=sha256 repositories — gated E2E SKIPPED, not failed',
            trim($out),
        );
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($proc) === 0;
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
