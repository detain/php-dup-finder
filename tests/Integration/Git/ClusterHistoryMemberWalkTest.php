<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S44 (fixes roster-054) — the per-member realpath walk is a
 * run-scoped memo keyed by the RAW path, and the candidate pass's span
 * map rides into analyzeCluster as a parameter instead of being re-walked.
 *
 * The spine of this file is the witness counter (the HistoryCache
 * replayNotes() precedent): every test asserts the EXACT walk/hit ledger
 * the run paid, so the two headline mutations cannot hide:
 *  - delete the memo lookup in realPathOf -> every member pays a walk
 *    again and the walks pins go red (the counter IS the pin's name);
 *  - reintroduce a re-walk (drop the threading) -> extra memo hits appear
 *    and the hits pins go red;
 *  - launder `false` out of the memo (positive-only caching) -> the
 *    unresolvable raw path re-walks and test 2 goes red.
 *
 * Verdicts are deliberately re-pinned here too (in_sync rows, the
 * unmeasurable dir-member row): the memo must trade syscalls, never
 * truth — the same law the S40/S41 equivalence suites pin, asserted at
 * the new seam.
 */
final class ClusterHistoryMemberWalkTest extends TestCase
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

    // ------------------------------------------------------------------ memo bound

    public function testSharedMemberAcrossClustersPaysOneWalkPerRawPath(): void
    {
        // The trio plant: a.php sits in BOTH clusters (5-8 with b, 22-25
        // with c). Pre-S44 a walked it twice per pass, across two passes —
        // four realpath bills for three raw paths. Now: three walks, one
        // hit, and analyzeCluster makes ZERO calls because it consumes the
        // threaded map (a re-walk would surface as hits === 3).
        $repo = $this->repoWithTrio();
        $an   = $this->analyzer($repo, $this->cacheDir());

        $history = $an->correlate([
            new Cluster('c44-ab', [$this->member($repo . '/a.php', 5, 8), $this->member($repo . '/b.php', 5, 8)], 1.0, false),
            new Cluster('c44-ac', [$this->member($repo . '/a.php', 22, 25), $this->member($repo . '/c.php', 22, 25)], 1.0, false),
        ]);

        self::assertSame(
            ['walks' => 3, 'hits' => 1],
            $an->realpathMemoStats(),
            'one walk per DISTINCT raw path, memo hit for the member shared across clusters — the C->1 bound',
        );
        self::assertCount(2, $history->rows);
        self::assertSame('in_sync', $history->rows[0]['verdict'], 'the memo never moves a verdict');
        self::assertSame('in_sync', $history->rows[1]['verdict']);
    }

    public function testUnresolvableRawPathIsNegativeCached(): void
    {
        // repoByDir's null-cache precedent at the raw-path door: a member
        // path that answers false has a VERDICT, not just an absence —
        // the repeat must not re-pay the walk. Positive-only caching
        // (storing only successes) would bill ghost.php twice: walks 5.
        $repo  = $this->repoWithTrio();
        $ghost = $repo . '/deleted-between-stages.php';
        $an    = $this->analyzer($repo, $this->cacheDir());

        $history = $an->correlate([
            new Cluster('c44-neg1', [$this->member($repo . '/a.php', 5, 8), $this->member($repo . '/b.php', 5, 8), $this->member($ghost, 1, 2)], 1.0, false),
            new Cluster('c44-neg2', [$this->member($repo . '/a.php', 22, 25), $this->member($repo . '/c.php', 22, 25), $this->member($ghost, 1, 2)], 1.0, false),
        ]);

        self::assertSame(
            ['walks' => 4, 'hits' => 2],
            $an->realpathMemoStats(),
            'a === false answer is memoed like any other — the ghost walks exactly once across two clusters',
        );
        self::assertCount(2, $history->rows, 'the unresolvable member never gates the cluster its twins resolve into');
        self::assertSame('in_sync', $history->rows[0]['verdict']);
        self::assertSame('in_sync', $history->rows[1]['verdict']);
    }

    public function testMemoOutlivesCorrelateButDiesWithTheInstance(): void
    {
        // The house law in both directions: instance-scoped (no
        // process-wide static may answer a second analyzer's walk) yet
        // run-long (a second correlate() on the SAME analyzer pays ZERO
        // new walks). Rows repeat byte-identically on the second call —
        // the memoed false/string answers feed the same span gates.
        $repo = $this->repoWithTrio();
        $an   = $this->analyzer($repo, $this->cacheDir());
        $pair = fn (): array => [
            new Cluster('c44-re' . (++$this->seq), [$this->member($repo . '/a.php', 5, 8), $this->member($repo . '/b.php', 5, 8)], 1.0, false),
            new Cluster('c44-re' . (++$this->seq), [$this->member($repo . '/a.php', 22, 25), $this->member($repo . '/c.php', 22, 25)], 1.0, false),
        ];

        $first  = $an->correlate($pair());
        $second = $an->correlate($pair());

        // Eight member calls across the two runs: four on the first
        // (3 walks + 1 hit), four fully memoed on the second (a, b, a, c
        // all answer from the table): walks stay at 3, hits climb to 5.
        self::assertSame(['walks' => 3, 'hits' => 5], $an->realpathMemoStats(), 'the memo is per-INSTANCE but run-long — cleared only with the instance');
        $strip = static fn (array $rows): array => array_map(
            static function (array $row): array { unset($row['cluster']); return $row; },
            $rows,
        );
        self::assertSame($strip($first->rows), $strip($second->rows), 'a memoed repeat answers row-for-row identical to the walked original (cluster ids aside — every call mints fresh Cluster objects)');

        $fresh = $this->analyzer($repo, $this->cacheDir());
        $fresh->correlate($pair());
        self::assertSame(['walks' => 3, 'hits' => 1], $fresh->realpathMemoStats(), 'NO process-wide static: a new analyzer re-pays its own walks');
    }

    // ------------------------------------------------------------------ threading shape

    public function testAnalyzeClusterConsumesTheThreadedMapByConstruction(): void
    {
        // The by-construction half of the reuse pin: analyzeCluster takes
        // the span map as a parameter (nothing hides on $this), and the
        // second walker is GONE — reintroducing a member re-walk there
        // needs one of these two shapes back.
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'analyzeCluster');
        $params = $method->getParameters();
        self::assertCount(2, $params, 'the threading is a parameter, not a transient property — decide LOUD, pin LOUDER');
        self::assertSame('spansByFile', $params[1]->getName());
        self::assertSame('array', (string) $params[1]->getType());
        self::assertFalse(
            method_exists(ClusterHistoryAnalyzer::class, 'distinctFiles'),
            'distinctFiles stayed retired — its walk was the bill this step pays only once',
        );
    }

    // ------------------------------------------------------------------ gate separation

    public function testDirectoryMemberCountsAsResolvedButNeverAsASpan(): void
    {
        // The two gates the old pair kept distinct, preserved verbatim:
        // candidacy counted DISTINCT RESOLVED paths (realpath only — a
        // directory passes), while analyzeCluster's map admitted only
        // is_file members. The {file, dir} cluster therefore still enters
        // as a candidate and still answers unmeasurable/unresolvable_files
        // — merging either gate would delete or relabel this row.
        $repo = $this->repoWithTrio();
        $an   = $this->analyzer($repo, $this->cacheDir());

        $history = $an->correlate([
            new Cluster('c44-dir', [$this->member($repo . '/a.php', 5, 8), $this->member($repo, 1, 2)], 1.0, false),
        ]);

        self::assertSame(['walks' => 2, 'hits' => 0], $an->realpathMemoStats(), 'the directory raw path rides the memo like any member');
        self::assertCount(1, $history->rows, 'the dir still gates candidacy: two DISTINCT resolved paths is the old law');
        self::assertSame('unmeasurable', $history->rows[0]['verdict']);
        self::assertSame('unresolvable_files', $history->rows[0]['reason'], 'one is_file member is not two — the span-map gate answers, unchanged');
    }

    // ------------------------------------------------------------------ fixture helpers (S41 anatomy)

    /** Three 40-line files: a==b inside 5-8, a==c inside 22-25, disjointly. */
    private function repoWithTrio(): string
    {
        $repo = $this->scratch();
        mkdir($repo, 0o700, true);
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($repo);
        $shared58  = ['$shared_ab = sqrt(5);', '$shared_ab = sqrt(6);', '$shared_ab = sqrt(7);', '$shared_ab = sqrt(8);'];
        $shared225 = ['$shared_ac = sqrt(22);', '$shared_ac = sqrt(23);', '$shared_ac = sqrt(24);', '$shared_ac = sqrt(25);'];
        $write = static function (string $name, array $overrides) use ($repo): void {
            $lines = ['<?php'];
            for ($i = 2; $i <= 40; $i++) {
                $lines[] = $overrides[$i] ?? ('$pad' . $i . ' = ' . $i . ';');
            }
            file_put_contents($repo . '/' . $name, implode("\n", $lines) . "\n");
        };
        $write('a.php', array_combine(range(5, 8), $shared58) + array_combine(range(22, 25), $shared225));
        $write('b.php', array_combine(range(5, 8), $shared58));
        $write('c.php', array_combine(range(22, 25), $shared225));
        $this->gitIn($repo, ['add', '-A']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'Seed trio']);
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
            name: 's44_member_' . (++$this->seq),
            ast: new \PhpParser\Node\Stmt\Nop(),
        );
        $block->id = 'b-s44-' . $this->seq;
        return $block;
    }

    private function configureIdentity(string $dir): void
    {
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.name', 'S44 E2E']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.email', 's44@t']));
    }

    private function scratch(): string
    {
        $dir = '/dev/shm/phpdup_s44_' . uniqid('t', true);
        $this->cleanUp[] = $dir;
        return $dir;
    }

    private function cacheDir(): string
    {
        $dir = '/dev/shm/phpdup_s44_cache_' . uniqid('c', true);
        $this->cleanUp[] = $dir;
        mkdir($dir, 0o775, true);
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
            getenv(),
        );
        self::assertIsResource($proc);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . ' in ' . $dir);
        return $code;
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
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
