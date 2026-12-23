<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\BlameIndex;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * roster-S46 — the deadline taxonomy at the ANALYZER door, no git binary.
 *
 * The git chain produced five deadline shapes; ClusterHistoryScopedBlameTest
 * pins the isImmediateRejection DOOR (128-fatal vs the transport codes) and
 * ClusterHistoryBudgetPumpTest pins the S45 root-latch through correlate()
 * with a passthrough shim on a REAL planted repo (setUp skips without git).
 * What nobody pinned before this file is WHERE each blameFor fall-through
 * lands — the contract's "which bucket each shape lands in, no third
 * invention":
 *
 *   code 0 + parseable ......... index, memoed, disk stored  (other files)
 *   code 0 + unparseable ....... history_unparseable          (ScopedBlame)
 *   code 124 + windows complete  SALVAGED index, memoed, NEVER stored (new)
 *   code 124 + no answer ....... git_timeout + root budget CLOSED (new arm)
 *   code 141 (output cap) ...... untracked_files, budget STAYS OPEN (new)
 *   code 127 (no launch) ....... untracked_files, budget STAYS OPEN (new)
 *   budget closed beforehand ... git_timeout, ZERO spawns             (new)
 *
 * The 141/127 pair is the differential that matters: they share
 * untracked_files with the genuine immediate-rejection tail, and the ONLY
 * way to tell them apart from the deadline family from outside is that
 * they must NOT latch the root (a giant tracked file that blew the byte
 * cap must not price the whole repository out of history). LOUD report-row
 * in reviews/exec/roster-S46.impl.md: the shared bucket is a tip-recorded
 * design fall-through, src/Git/ is read-only for this lane.
 *
 * Method: PATH-shim git (ClusterHistoryBudgetPumpTest's idiom) answering
 * EVERY invocation with a canned stdout and exit code — the analyzer's
 * resolveRepo is seeded so blameFor is the only leg that spawns, making
 * the spawn census exact. No real git, no clock dependency: the budget
 * assertions compare the 0.0 sentinel vs a positive deadline, never wall
 * values (S34-M1 law).
 */
final class ClusterHistoryDeadlineTaxonomyTest extends TestCase
{
    private const HEAD = 'ffffffffffffffffffffffffffffffffffffffff';

    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ?string $base = null;

    protected function tearDown(): void
    {
        if ($this->base !== null && is_dir($this->base)) {
            $this->rrmdir($this->base);
        }
        $this->base = null;
    }

    private function scratch(string $name): string
    {
        $this->base ??= '/dev/shm/phpdup-s46-' . bin2hex(random_bytes(6));
        $dir = $this->base . '/' . $name;
        if (!is_dir($dir)) {
            mkdir($dir, 0o700, true);
        }
        return $dir;
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->rrmdir($path);
            } else {
                chmod($path, 0o600);
                unlink($path);
            }
        }
        rmdir($dir);
    }

    /**
     * Drive one blameFor leg through the shim; returns the post-call world.
     *
     * @return array{index: ?BlameIndex, bucket: ?string, memo: ?BlameIndex,
     *               budget: ?float, spawns: int, disk: int}
     */
    private function drive(int $exitCode, string $stdoutBytes, bool $budgetClosed = false): array
    {
        $repo  = $this->scratch('repo');
        $cache = $this->scratch('cache');
        $abs   = $repo . '/f.php';
        file_put_contents($abs, implode("\n", array_map(
            static fn (int $i): string => $i >= 5 && $i <= 8 ? '$shared = sqrt(' . $i . ');' : '$pad' . $i . ' = ' . $i . ';',
            range(1, 20),
        )));

        $shimDir = $this->scratch('shim');
        $shimLog = $shimDir . '/calls.log';
        $shimOut = $shimDir . '/stdout.bin';
        file_put_contents($shimOut, $stdoutBytes);
        touch($shimLog);
        file_put_contents($shimDir . '/git', "#!/bin/sh\nprintf 'call\\n' >> \"\$S46_SHIM_LOG\"\ncat \"\$S46_SHIM_OUT\"\nexit \"\$S46_SHIM_CODE\"\n");
        chmod($shimDir . '/git', 0o755);

        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$repo],
            exclude:  [],
            cacheDir: $cache,
            history:  true,
        ));
        (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'gitAvailable'))->setValue($analyzer, true);
        (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'gitVersionOut'))->setValue($analyzer, 'git version 2.43.0');
        (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'blameRangeSupported'))->setValue($analyzer, true);
        (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'repoByDir'))->setValue($analyzer, [
            $repo => ['root' => $repo, 'head' => self::HEAD],
        ]);
        if ($budgetClosed) {
            (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))->setValue($analyzer, [$repo => 0.0]);
        }

        $origPath = (string) getenv('PATH');
        putenv('S46_SHIM_LOG=' . $shimLog);
        putenv('S46_SHIM_OUT=' . $shimOut);
        putenv('S46_SHIM_CODE=' . $exitCode);
        putenv('PATH=' . $shimDir . ':' . $origPath);
        try {
            $index = (new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'blameFor'))
                ->invoke($analyzer, $abs, [['start' => 5, 'end' => 8]]);
        } finally {
            putenv('PATH=' . $origPath);
            putenv('S46_SHIM_LOG');
            putenv('S46_SHIM_OUT');
            putenv('S46_SHIM_CODE');
        }

        $digest  = hash('sha256', '5,8');
        $memo    = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'blameByFile'))->getValue($analyzer);
        $buckets = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'issueBuckets'))->getValue($analyzer);
        $budget  = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))->getValue($analyzer);
        // ?? would launder a legitimate null-memo into 'MISSING-KEY'; the
        // latch discipline IS the null memo under an existing key.
        $scopedMemo = array_key_exists($digest, $memo[$abs] ?? []) ? $memo[$abs][$digest] : 'MISSING-KEY';

        return [
            'index'   => $index,
            'bucket'  => $buckets[$abs] ?? null,
            'memo'    => $scopedMemo,
            'budget'  => $budget[$repo] ?? null,
            'spawns'  => substr_count((string) file_get_contents($shimLog), 'call'),
            'disk'    => count(glob($cache . '/history/blame/*.json') ?: []),
        ];
    }

    /**
     * A scoped blame stream that COMPLETELY answers window 5..8 (the
     * salvage input): first header declares the 4-line region, metadata
     * rides its first occurrence, continuations merge (roster-S38).
     */
    private static function completeScopedStream(): string
    {
        return implode("\n", [
            self::SHA . ' 5 5 4',
            'author Alice',
            'author-mail <alice@example.com>',
            'author-time 1700000000',
            'committer-time 1700000000',
            'summary Shared import',
            'filename f.php',
            "\t\$shared = sqrt(5);",
            self::SHA . ' 6 6',
            "\t\$shared = sqrt(6);",
            self::SHA . ' 7 7',
            "\t\$shared = sqrt(7);",
            self::SHA . ' 8 8',
            "\t\$shared = sqrt(8);",
            '',
        ]);
    }

    private static function sentinel(?string $bucket): string
    {
        return $bucket ?? 'NONE';
    }

    public function testOutputCapDeathAnswersUntrackedBucketAndLeavesBudgetOpen(): void
    {
        // GitCli's READ_OVER_CAP leg returns truncated bytes REFUSED as an
        // empty stdout with 141. blameFor must NOT treat it as a deadline:
        // the root budget stays open (only the 124 family latches).
        $world = $this->drive(GitCli::CODE_OUTPUT_LIMIT, '');

        self::assertNull($world['index']);
        self::assertSame('untracked_files', self::sentinel($world['bucket']), '141 rides the tip-recorded terminal fall-through bucket — report-row, not a third invention');
        self::assertNull($world['memo'], 'null memo under the scope digest — the refusal replays without re-spawning');
        self::assertIsFloat($world['budget']);
        self::assertGreaterThan(0.0, (float) $world['budget'], 'the byte-cap death must not exhaust the ROOT budget — S45 priced deadlines, not giant files');
        self::assertSame(1, $world['spawns']);
        self::assertSame(0, $world['disk'], 'a refused capture is never stored');
    }

    public function testNoLaunchDeathAnswersUntrackedBucketAndLeavesBudgetOpen(): void
    {
        $world = $this->drive(GitCli::CODE_NO_LAUNCH, '');

        self::assertNull($world['index']);
        self::assertSame('untracked_files', self::sentinel($world['bucket']));
        self::assertIsFloat($world['budget']);
        self::assertGreaterThan(0.0, (float) $world['budget'], '127 is a launch failure, not history spend — no latch');
        self::assertSame(1, $world['spawns']);
        self::assertSame(0, $world['disk']);
    }

    public function testDeadlineDeathWithoutAnswerClosesTheRootLatch(): void
    {
        // The blameFor leg of roster-S45's first-timeout feed, isolated
        // with no git binary: an un-salvageable 124 mints the EXISTING
        // git_timeout latch AND closes the root budget (0.0 sentinel) so
        // the next cold ask never re-pays the deadline.
        $world = $this->drive(GitCli::CODE_TIMEOUT, '');

        self::assertNull($world['index']);
        self::assertSame('git_timeout', self::sentinel($world['bucket']));
        self::assertSame(0.0, $world['budget'], 'the exhausted root is the 0.0 sentinel, not a wall deadline');
        self::assertSame(1, $world['spawns']);
        self::assertSame(0, $world['disk']);
    }

    public function testDeadlineDeathWithCompleteCaptureSalvagesThroughTheLadder(): void
    {
        // The salvage RETURN (124 + stdout that fully answers the scoped
        // windows): the door (salvageScopedBlame) is pinned statically by
        // ClusterHistorySalvageTest-style reflection; nobody pinned the
        // ladder handing back a REAL index, memoed under its digest, never
        // written to disk, and — critically — NOT latching the root.
        $world = $this->drive(GitCli::CODE_TIMEOUT, self::completeScopedStream());

        self::assertInstanceOf(BlameIndex::class, $world['index']);
        self::assertSame(
            [5 => self::SHA, 6 => self::SHA, 7 => self::SHA, 8 => self::SHA],
            $world['index']->lineMap(),
            'the salvaged slice answers exactly the asked window',
        );
        self::assertSame(null, $world['bucket'], 'a salvage is an answer — no issue bucket is minted');
        self::assertInstanceOf(BlameIndex::class, $world['memo'], 'memoed under the scope digest');
        self::assertIsFloat($world['budget']);
        self::assertGreaterThan(0.0, (float) $world['budget'], 'salvage is NOT a timeout close: the root stays spendable');
        self::assertSame(0, $world['disk'], 'roster-S41 LOUD law: a salvaged capture is NEVER stored');
    }

    public function testClosedBudgetAnswersTheDeadlineBucketWithoutAnySpawn(): void
    {
        // The blameFor budget gate itself (roster-S45): with the latch
        // already closed, the cold ask mints git_timeout BEFORE spawning —
        // the spawn census is the point (BudgetPump pinned this through
        // correlate's multi-dir storm; this is the per-file door).
        $world = $this->drive(GitCli::CODE_TIMEOUT, '', budgetClosed: true);

        self::assertNull($world['index']);
        self::assertSame('git_timeout', self::sentinel($world['bucket']));
        self::assertSame(0, $world['spawns'], 'an exhausted root never re-pays the 15s deadline');
        self::assertSame(0.0, $world['budget']);
    }
}
