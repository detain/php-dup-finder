<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\GitCli;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S45 (fixes roster-030, owner ruling leg (a)) — the aggregate
 * per-root wall budget, the shared git_timeout latch (fed by BOTH the
 * first un-salvaged timeout AND budget exhaustion), the correlate()
 * pump seam, and the path-prefix repo cache.
 *
 * The posture the pins guard:
 *  - Budget exhaustion rides the EXISTING git_timeout latch verbatim —
 *    same bucket, same notes() census (the roster-S42 const-rendered
 *    "(15s)" grammar), same unmeasurable shape as a real 124. No second
 *    note path exists (assertCount 1 on the history notes), so the
 *    roster-S43 bucket family stays single-voiced.
 *  - Warm answers (in-process memo / disk cache) are never gated: a run
 *    that replays after a close still moves zero verdicts (test 4), and
 *    a default cold run keeps its deadline entry OPEN (test 2's fresh
 *    arm) — the differential parent/child hashes are the CLI-scale twin
 *    of that claim.
 *  - The clock is per-root and per-instance: closing one corpus's budget
 *    leaves the other's answering verdicts (test 3), and a fresh
 *    analyzer inherits no latch (test 2, the S44 no-static law).
 *  - Pump beats land on PUMP_EVERY boundaries in submit order (the
 *    monotone ordinal IS the call-order witness); the null default
 *    keeps today's rows byte-identical (test 5's strip-compare arm).
 *  - repoByDir's path-prefix cache collapses the dir-keyed spawn storm
 *    to ONE spawn for a four-directory corpus (test 7, exact witness
 *    ledger), while a nested repository still pays its own spawn and
 *    the honest cross_repository bucket (test 8) and a cached NULL
 *    answer stays transparent to descendants (test 9 — a repo may
 *    start below a repo-less dir, never above a proven root).
 *
 * The forced-timeout seam is the PATH-shim git of test 6 (the lane's
 * established deadline idiom: reflection seeds where facts are read,
 * the shim where the transport itself must answer 124); budgets close
 * through the budgetDeadlineByRoot reflection door (the
 * ClusterHistoryAnnotateTest seed precedent).
 */
final class ClusterHistoryBudgetPumpTest extends TestCase
{
    /** @var list<string> */
    private array $cleanUp = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        if (!self::gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanUp as $dir) {
            $this->removeDir($dir);
        }
        $this->cleanUp = [];
    }

    // ------------------------------------------------------------------ structure

    public function testTheRuledShapeIsInTheClassItself(): void
    {
        // Leg (a) as ruled: an analyzer-owned const budget (no CLI knob
        // — the six-edit-sites surface stays unused) and a house-shape
        // pump seam. The values are pinned LOUD: any retune must pass
        // through this pin on purpose, and the "few minutes" floor/ceiling
        // keeps a retune from silently becoming a no-budget or a freeze.
        $class = new \ReflectionClass(ClusterHistoryAnalyzer::class);

        $budget = $class->getReflectionConstant('HISTORY_BUDGET_SECONDS');
        self::assertNotFalse($budget);
        self::assertTrue($budget->isPrivate(), 'analyzer-owned, per the ruling');
        self::assertSame(180.0, $budget->getValue());
        self::assertGreaterThanOrEqual(120.0, (float) $budget->getValue(), 'a few minutes floor');
        self::assertLessThanOrEqual(600.0, (float) $budget->getValue(), 'never long enough to re-freeze the UI');

        $pump = $class->getReflectionConstant('PUMP_EVERY');
        self::assertNotFalse($pump);
        self::assertTrue($pump->isPrivate());
        self::assertSame(4, $pump->getValue(), 'the RefactorStage per-cluster YIELD grain');

        $params = (new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'correlate'))->getParameters();
        self::assertCount(2, $params);
        self::assertSame('pump', $params[1]->getName());
        self::assertSame('?callable', (string) $params[1]->getType());
        self::assertTrue($params[1]->isOptional(), 'every existing caller keeps its one-argument shape');
        self::assertNull($params[1]->getDefaultValue());
    }

    // ------------------------------------------------------------------ budget latch

    public function testExhaustedRootBudgetLatchesTheSharedGitTimeoutBucket(): void {
        // Four dirs, two twin clusters, budget closed by reflection BEFORE
        // the run: every row gives up through the git_timeout bucket, the
        // leg never spawns a blame (the wall bound below would blow by
        // minutes otherwise), and the note rides the SHARED roster-S42
        // grammar — same text a real 124 mints, counted, not forked.
        $repo  = $this->repoWithPairs(2);
        $an    = $this->analyzer($repo, $this->cacheDir());
        $root  = GitCli::findRepositoryRoot($repo . '/d0');
        self::assertNotNull($root);
        $this->closeBudget($an, $root);

        $started = \hrtime(true);
        $history = $an->correlate($this->pairClusters($repo, 2));
        $elapsed = \hrtime(true) - $started;

        self::assertCount(2, $history->rows);
        foreach ($history->rows as $row) {
            self::assertSame('unmeasurable', $row['verdict']);
            self::assertSame('git_timeout', $row['reason'], 'budget exhaustion answers through the EXISTING bucket');
        }
        // A closed budget spawns ZERO blames; even with git unavailable-ish
        // hosts this test must finish in seconds. 30s is the generous-for-CI
        // ceiling (pre-S45 an unbounded serial pass had NO ceiling at all).
        self::assertLessThan(30.0, $elapsed / 1e9, 'the leg gives up fast');

        $joined = implode("\n", $history->notes);
        self::assertStringContainsString(
            sprintf('history: %d clusters hit a git deadline (%ss) — those clusters report unmeasurable', 2, number_format(GitCli::TIMEOUT_SECONDS)),
            $joined,
            'the roster-S42 const-rendered note is the budget exit too — one census, one grammar',
        );
        self::assertStringContainsString('(15s)', $joined);
        self::assertCount(1, $history->notes, 'no forked budget note — the shared path mints the one deadline line');

        // The per-instance law (S44/S14): a FRESH analyzer on the same
        // corpus keeps its own OPEN clock and its real verdicts — a
        // default run never hits the budget.
        $fresh   = $this->analyzer($repo, $this->cacheDir());
        $history = $fresh->correlate($this->pairClusters($repo, 2));
        foreach ($history->rows as $row) {
            self::assertNotSame('git_timeout', $row['reason'], 'no process-wide static may freeze a second analyzer');
        }
        self::assertSame([], $fresh->notes(), 'the healthy cold run mints no deadline note');
        $deadline = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))->getValue($fresh);
        self::assertIsArray($deadline);
        self::assertArrayHasKey($root, $deadline, 'the cold run started the root clock');
        self::assertGreaterThan(\hrtime(true) / 1e9, $deadline[$root], 'and it is still OPEN at run end — never the closed sentinel');
    }

    public function testBudgetIsPerRootNotPerRun(): void {
        // Two corpora, one closed budget: the ruled per-root posture —
        // the other root keeps its own budget and answers verdicts.
        $r1 = $this->repoWithPairs(1);
        $r2 = $this->repoWithPairs(1);
        $an = $this->analyzer($r1, $this->cacheDir());
        $this->closeBudget($an, (string) GitCli::findRepositoryRoot($r1 . '/d0'));

        $history = $an->correlate(array_merge(
            $this->pairClusters($r1, 1),
            $this->pairClusters($r2, 1, 'spare'),
        ));

        self::assertSame('git_timeout', $history->rows[0]['reason'], 'the closed root gives up');
        self::assertSame('unmeasurable', $history->rows[0]['verdict']);
        self::assertSame('in_sync', $history->rows[1]['verdict'], 'the other root keeps its own budget');
        $joined = implode("\n", $history->notes);
        self::assertStringContainsString(sprintf('history: %d clusters hit a git deadline (%ss)', 1, number_format(GitCli::TIMEOUT_SECONDS)), $joined);
    }

    public function testWarmAnswersSurviveAClosedBudget(): void {
        // The gate prices COLD spawns only: a run that already answered
        // (in-process memo + log memo) replays its rows byte-identically
        // after the budget closes — this is the contract clause "default
        // runs never hit the budget" seen from the other side.
        $repo = $this->repoWithPairs(2);
        $an   = $this->analyzer($repo, $this->cacheDir());
        $pair = $this->pairClusters($repo, 2);

        $first  = $an->correlate($pair);
        $root   = (string) GitCli::findRepositoryRoot($repo . '/d0');
        $this->closeBudget($an, $root);
        $second = $an->correlate($pair);

        self::assertSame($first->rows, $second->rows, 'warm replay is never re-priced by the budget');
        self::assertSame([], $second->notes);
    }

    public function testMintedDeadlineExpiresIntoTheSharedLatch(): void {
        // M1 (r1): the AGGREGATE-CLOCK close itself. Every other
        // exhaustion pin drives the CLOSED sentinel (arm 1) through the
        // reflection door; this one seeds a POSITIVE, already-PAST
        // deadline — the arm-3 mint shape — so the ONLY way the run can
        // answer is the wall-clock expiry branch (arm 2): hrtime is
        // already ≫ 0.000001s after any process start, no sleep needed,
        // deterministic. Two claims: the refusal rides the SHARED
        // git_timeout census (same bucket, same roster-S42 note grammar
        // as the sentinel feed — never a forked expiry note), AND the
        // map entry is REWRITTEN to 0.0 (latched once: a later ask takes
        // arm (1), not the clock arithmetic again). Deleting arm (2)
        // would make the seeded entry read "alive forever": the pinned
        // answer and the pinned rewrite are exactly what that mutation
        // cannot survive.
        $repo = $this->repoWithPairs(1);
        $root = (string) GitCli::findRepositoryRoot($repo . '/d0');
        $an   = $this->analyzer($repo, $this->cacheDir());
        (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))
            ->setValue($an, [$root => 0.000001]);

        $history = $an->correlate($this->pairClusters($repo, 1));

        self::assertCount(1, $history->rows);
        self::assertSame('unmeasurable', $history->rows[0]['verdict']);
        self::assertSame('git_timeout', $history->rows[0]['reason'], 'the expiry arm feeds the SAME shared latch — one bucket for sentinel and clock alike');
        $joined = implode("\n", $history->notes);
        self::assertStringContainsString(
            sprintf('history: %d clusters hit a git deadline (%ss) — those clusters report unmeasurable', 1, number_format(GitCli::TIMEOUT_SECONDS)),
            $joined,
            'expiry closes bill through the existing census, never a forked note',
        );
        self::assertCount(1, $history->notes, 'the one deadline line — no expiry-specific note exists');

        $deadline = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))->getValue($an);
        self::assertSame(0.0, $deadline[$root], 'arm (2) rewrote the minted deadline to the CLOSED sentinel — latched once');

        // Stability arm: a SECOND run over the same corpus reproduces
        // the answer byte-for-byte and the map entry is STILL the
        // sentinel — the flip never re-mints (the memo door answers
        // first on this leg; the re-read is what pins the stability).
        $again = $an->correlate($this->pairClusters($repo, 1));
        self::assertSame($history->rows, $again->rows, 'the expiry answer is reproducible — the latched close persists across runs');
        $deadline = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))->getValue($an);
        self::assertSame(0.0, $deadline[$root], 'and the entry stays 0.0 — never re-minted');
    }

    // ------------------------------------------------------------------ pump seam

    public function testPumpFiresEveryPumpEveryClustersWithMonotoneOrdinals(): void
    {
        // 16 synthetic cold files (each owns a cluster with the shared
        // base): the callback must land exactly on the PUMP_EVERY
        // boundaries [4, 8, 12, 16] — >= floor(N/K) fires, and the
        // monotone ordinals ARE the call-order pin (rows keep submit
        // order, so ordinal m proves the beat followed the m-th
        // analyzed cluster). A nullary closure (a repaint pump that
        // ignores the ordinal) must also work.
        $repo = $this->repoWithColdFiles(17);
        $an   = $this->analyzer($repo, $this->cacheDir());

        // One and the same Cluster list drives every arm below (the m1
        // strengthen): the identity claim is FULL-ROW — cluster ids and
        // all — because the ONLY legitimate difference between a pumped
        // and an unpumped run is the callback, never the rows.
        $clusters = $this->starClusters($repo, 16);

        $fired = [];
        $history = $an->correlate($clusters, static function (int $ordinal) use (&$fired): void {
            $fired[] = $ordinal;
        });

        self::assertCount(16, $history->rows);
        self::assertSame([4, 8, 12, 16], $fired, 'every K-th cluster, in order, floor(N/K) beats for N=16 candidates');
        self::assertGreaterThanOrEqual(intdiv(16, 4), count($fired));

        // Default-caller identity on the SAME list through a fresh
        // unpumped analyzer: byte-identical rows, no retag, no key-strip.
        $plain = $this->analyzer($repo, $this->cacheDir())->correlate($clusters);
        self::assertSame($history->rows, $plain->rows, 'the null default keeps every existing caller byte-identical — full-row, ids included');

        $nullary = 0;
        $this->analyzer($repo, $this->cacheDir())->correlate(
            $clusters,
            static function () use (&$nullary): void {
                ++$nullary;
            },
        );
        self::assertSame(4, $nullary, 'a stage-side nullary closure accepts the ordinal (PHP discards extra args to user callables)');
    }

    // ------------------------------------------------------------------ first-timeout feed

    public function testFirstUnsalvagedTimeoutClosesTheRootBudgetForRemainingWork(): void
    {
        // The PATH-shim deadline idiom: a git that answers EVERY blame
        // with the 124 grammar. Pre-S45 each cluster re-paid its own
        // timeout; now the FIRST un-salvaged death latches the root
        // closed (the same git_timeout bucket, shared census) and the
        // remaining clusters give up WITHOUT blame spawns — the shim log
        // pinning the spawn count at exactly one.
        $repo = $this->repoWithPairs(2);
        $an   = $this->analyzer($repo, $this->cacheDir());

        $realGit = trim((string) shell_exec('command -v git'));
        self::assertNotSame('', $realGit, 'the shim needs a real git to pass through to');

        $shimDir  = $this->scratch('shim');
        $shimLog  = $shimDir . '/calls.log';
        $origPath = (string) getenv('PATH');
        file_put_contents(
            $shimDir . '/git',
            "#!/bin/sh\nfor a in \"\$@\"; do if [ \"\$a\" = blame ]; then printf 'blame\\n' >> \"\$S45_SHIM_LOG\"; exit 124; fi; done\nexec \"$realGit\" \"\$@\"\n",
        );
        chmod($shimDir . '/git', 0o755);
        touch($shimLog);

        try {
            putenv('S45_SHIM_LOG=' . $shimLog);
            putenv('PATH=' . $shimDir . ':' . $origPath);

            $started = \hrtime(true);
            $history = $an->correlate($this->pairClusters($repo, 2));
            $elapsed = \hrtime(true) - $started;

            self::assertSame(1, substr_count((string) file_get_contents($shimLog), 'blame'),
                'the root died ONCE — every later cold ask short-circuited through the latch');
            foreach ($history->rows as $row) {
                self::assertSame('unmeasurable', $row['verdict']);
                self::assertSame('git_timeout', $row['reason'], 'both feeds mint the SAME bucket');
            }
            self::assertLessThan(30.0, $elapsed / 1e9, 'the leg gives up fast (bounded wall, generous for CI)');

            $deadline = (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))->getValue($an);
            self::assertSame(0.0, $deadline[(string) GitCli::findRepositoryRoot($repo . '/d0')] ?? null,
                'the timeout arm fed the CLOSED sentinel into the budget map');

            $joined = implode("\n", $history->notes);
            self::assertStringContainsString(
                sprintf('history: %d clusters hit a git deadline (%ss) — those clusters report unmeasurable', 2, number_format(GitCli::TIMEOUT_SECONDS)),
                $joined,
                'the roster-S42 census counts the timeout AND the latch-caused clusters with one grammar',
            );
            self::assertCount(1, $history->notes, 'no forked note for the second feed');
        } finally {
            putenv('PATH=' . $origPath);
            putenv('S45_SHIM_LOG');
        }
    }

    // ------------------------------------------------------------------ repoByDir prefix cache

    public function testPathPrefixCacheEndsTheDirSpawnStorm(): void
    {
        // Six members across FOUR directories of ONE repo: the pre-S45
        // dir-keyed law billed four rev-parse spawns; the path-prefix
        // cache pays ONE (d1) and answers d2/d3/d4 from the gap-proven
        // root seed. The ledger is pinned EXACT (the S44 witness law:
        // removing the prefix door moves spawn 1->4, laundering it into
        // the exact door moves the columns) — and the rows stay real
        // verdicts with ZERO notes: the coarsening trades spawns, never
        // truth.
        $repo = $this->repoWithSixAcrossFourDirs();
        $an   = $this->analyzer($repo, $this->cacheDir());

        $history = $an->correlate([
            new Cluster('c45-ab', [$this->member($repo . '/d1/x.php', 2, 4), $this->member($repo . '/d1/y.php', 2, 4)], 1.0, false),
            new Cluster('c45-pq', [$this->member($repo . '/d2/p.php', 2, 4), $this->member($repo . '/d3/q.php', 2, 4)], 1.0, false),
            new Cluster('c45-rs', [$this->member($repo . '/d4/r.php', 2, 4), $this->member($repo . '/d4/s.php', 2, 4)], 1.0, false),
        ]);

        self::assertSame(
            ['exact' => 14, 'prefix' => 3, 'spawn' => 1],
            $an->repoResolveStats(),
            'one spawn for the whole corpus; every other dir answered from the gap-proven prefix, repeats from the exact door',
        );
        self::assertCount(3, $history->rows);
        foreach ($history->rows as $row) {
            self::assertSame('in_sync', $row['verdict']);
        }
        self::assertSame([], $history->notes, 'the coarsening mints no note, no timeout, no drift');
    }

    public function testNestedRepositoryStillPaysItsOwnSpawnAndTheHonestBucket(): void
    {
        // The gap law: /repo/sub carries its OWN .git — a positive prefix
        // entry ABOVE it must never launder the nested root. The deepest
        // positive ancestor (the outer root) hits the boundary check, the
        // spawn is paid, git adjudicates, and the two-root cluster lands
        // in the pre-existing cross_repository_cluster bucket (the S27
        // dialect honesty preserved).
        $repo = $this->repoWithSixAcrossFourDirs();
        $sub  = $repo . '/sub';
        mkdir($sub . '/n1', 0o775, true);
        $this->gitIn($sub, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($sub);
        file_put_contents($sub . '/n1/z.php', "<?php\nfunction zz(int \$v): int\n{\n    return \$v + 9;\n}\n");
        $this->gitIn($sub, ['add', '-A']);
        self::assertSame(0, $this->gitIn($sub, ['commit', '-q', '-m', 'Nested seed']));

        $an = $this->analyzer($repo, $this->cacheDir());
        $history = $an->correlate([
            new Cluster('c45-nest', [$this->member($repo . '/d1/x.php', 2, 4), $this->member($sub . '/n1/z.php', 2, 4)], 1.0, false),
        ]);

        self::assertSame(
            ['exact' => 1, 'prefix' => 0, 'spawn' => 2],
            $an->repoResolveStats(),
            'the outer dir spawns once, the nested dir spawns AGAIN — the gap check refused the cached ancestor',
        );
        self::assertSame('cross_repository_cluster', $history->rows[0]['reason'] ?? null);
    }

    public function testNullRepoAnswerIsTransparentToThePrefixWalk(): void
    {
        // A repo-less dir's cached NULL never answers its descendants:
        // a repository CAN start below P (never above a proven root), so
        // P/sub must pay its own spawn. Laundering the null-cache
        // precedent into a prefix "hit" would collapse the second spawn
        // into the witness (spawn 2->1, prefix 0->1) and could silently
        // call a real repo no_repository one level down.
        $plain = $this->scratch('plain');
        mkdir($plain . '/P/sub', 0o775, true);
        file_put_contents($plain . '/P/x.php', "<?php\nfunction px(int \$v): int\n{\n    return \$v;\n}\n");
        file_put_contents($plain . '/P/y.php', "<?php\nfunction py(int \$v): int\n{\n    return \$v;\n}\n");
        file_put_contents($plain . '/P/sub/z.php', "<?php\nfunction pz(int \$v): int\n{\n    return \$v;\n}\n");
        file_put_contents($plain . '/P/sub/w.php', "<?php\nfunction pw(int \$v): int\n{\n    return \$v;\n}\n");

        $an = $this->analyzer($plain, $this->cacheDir());
        $history = $an->correlate([
            new Cluster('c45-null1', [$this->member($plain . '/P/x.php', 2, 4), $this->member($plain . '/P/y.php', 2, 4)], 1.0, false),
            new Cluster('c45-null2', [$this->member($plain . '/P/sub/z.php', 2, 4), $this->member($plain . '/P/sub/w.php', 2, 4)], 1.0, false),
        ]);

        self::assertSame(
            ['exact' => 0, 'prefix' => 0, 'spawn' => 2],
            $an->repoResolveStats(),
            'the null answer under P never answered P/sub — the second dir paid its own discovery',
        );
        foreach ($history->rows as $row) {
            self::assertSame('no_repository', $row['reason']);
        }
        $joined = implode("\n", $history->notes);
        self::assertStringContainsString('outside any git repository', $joined);
    }

    // ------------------------------------------------------------------ helpers

    private function closeBudget(ClusterHistoryAnalyzer $analyzer, string $root): void
    {
        (new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'budgetDeadlineByRoot'))
            ->setValue($analyzer, [$root => 0.0]);
    }

    /** @return list<Cluster> */
    private function pairClusters(string $repo, int $pairs, string $tag = 'p'): array
    {
        $clusters = [];
        for ($i = 0; $i < $pairs; $i++) {
            $clusters[] = new Cluster(
                $tag . "-c45-$i",
                [
                    $this->member(sprintf('%s/d%d/a.php', $repo, $i), 2, 13),
                    $this->member(sprintf('%s/d%d/b.php', $repo, $i), 2, 13),
                ],
                1.0,
                false,
            );
        }
        return $clusters;
    }

    /** Twin pairs in d0..d{pairs-1}, each pair committed ALONE in its own
     *  date-stamped commit (verdicts in_sync, no lone claims). */
    private function repoWithPairs(int $pairs): string
    {
        $repo = $this->scratch('pairs');
        $body = static function (string $name): string {
            $lines = ['<?php', 'function ' . $name . '(array $rows): float {', '    $sum = 0.0;', '    $n = 0;'];
            for ($i = 1; $i <= 8; $i++) {
                $lines[] = '    $sum += (float) $rows[' . $i . '] ?? 0;';
            }
            $lines[] = '    return $n > 0 ? $sum / max(1, count($rows)) : 0.0;';
            $lines[] = '}';
            return implode("\n", $lines) . "\n";
        };
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($repo);
        for ($i = 0; $i < $pairs; $i++) {
            mkdir($repo . '/d' . $i, 0o775, true);
            file_put_contents(sprintf('%s/d%d/a.php', $repo, $i), $body('twin_a_' . $i));
            file_put_contents(sprintf('%s/d%d/b.php', $repo, $i), $body('twin_a_' . $i));
            $this->gitIn($repo, ['add', '-A']);
            self::assertSame(0, $this->gitIn($repo, ['commit', '-q', '-m', 'Seed pair ' . $i]));
        }
        return $repo;
    }

    /** base.php + f1..f{n-1}: every fi is f0's twin, each file its own dir. */
    private function repoWithColdFiles(int $n): string
    {
        $repo = $this->scratch('star');
        $line = static fn (string $name): string => "<?php\nfunction {$name}(array \$r): float {\n    \$s = 0.0;\n    foreach (\$r as \$v) {\n        \$s += (float) \$v;\n    }\n    return \$s / max(1, count(\$r));\n}\n";
        file_put_contents($repo . '/base.php', $line('star_twin'));
        for ($i = 1; $i < $n; $i++) {
            mkdir($repo . '/s' . $i, 0o775, true);
            file_put_contents(sprintf('%s/s%d/f%d.php', $repo, $i, $i), $line('star_twin'));
        }
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($repo);
        $this->gitIn($repo, ['add', '-A']);
        self::assertSame(0, $this->gitIn($repo, ['commit', '-q', '-m', 'Seed star corpus']));
        return $repo;
    }

    /** Clusters (base, fi) for i in 1..count — count+1 files, count cold pairs. */
    private function starClusters(string $repo, int $count, string $tag = 'star'): array
    {
        $clusters = [];
        for ($i = 1; $i <= $count; $i++) {
            $clusters[] = new Cluster(
                $tag . "-c45-$i",
                [
                    $this->member($repo . '/base.php', 2, 9),
                    $this->member(sprintf('%s/s%d/f%d.php', $repo, $i, $i), 2, 9),
                ],
                1.0,
                false,
            );
        }
        return $clusters;
    }

    /** Six ANY-content files across d1..d4 of one committed repo. */
    private function repoWithSixAcrossFourDirs(): string
    {
        $repo = $this->scratch('sixdirs');
        foreach (['d1/x', 'd1/y', 'd2/p', 'd3/q', 'd4/r', 'd4/s'] as $f) {
            $dir = $repo . '/' . dirname($f);
            if (!is_dir($dir)) {
                mkdir($dir, 0o775, true);
            }
            $name = 'f_' . str_replace('/', '_', $f);
            file_put_contents($repo . '/' . $f . '.php', "<?php\nfunction {$name}(int \$v): int\n{\n    return \$v + 1;\n}\n");
        }
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($repo);
        $this->gitIn($repo, ['add', '-A']);
        self::assertSame(0, $this->gitIn($repo, ['commit', '-q', '-m', 'Six across four']));
        return $repo;
    }

    private function analyzer(string $repo, string $cacheDir): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:    [$repo],
            exclude:  [],
            cacheDir: $cacheDir,
            history:  true,
        ));
    }

    private function member(string $file, int $start, int $end): Block
    {
        $block = new Block(
            file: $file,
            range: new LineRange($start, $end),
            kind: 'function',
            namespace: null,
            class: null,
            name: 's45_member_' . (++$this->seq),
            ast: new \PhpParser\Node\Stmt\Nop(),
        );
        $block->id = 'b-s45-' . $this->seq;
        return $block;
    }

    private function configureIdentity(string $dir): void
    {
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.name', 'S45 Unit']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.email', 's45@t']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'commit.gpgsign', 'false']));
    }

    private function scratch(string $tag): string
    {
        $dir = '/dev/shm/phpdup_s45_' . $tag . '_' . uniqid('t', true);
        $this->cleanUp[] = $dir;
        mkdir($dir, 0o700, true);
        return $dir;
    }

    private function cacheDir(): string
    {
        $dir = $this->scratch('cache');
        return $dir;
    }

    /** @param list<string> $argv */
    private function gitIn(string $dir, array $argv): int
    {
        $proc = proc_open(
            array_merge(['git', '-C', $dir], $argv),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir,
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . ' in ' . $dir . ': ' . $out . $err);
        return $code;
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!\is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]); // drain BEFORE close: a full unread pipe SIGPIPEs git (exit 13)
        fclose($pipes[1]);
        return proc_close($proc) === 0;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }
}
