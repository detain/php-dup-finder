<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline;

use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockAstLoader;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parallel\RefactorWorker;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\NullOutput;

/**
 * sh-03 (php-dup-finder-shell-003): the refactor fork lane chunks clusters
 * by member-file locality BEFORE dispatch, so each file's AST load
 * partitions to (ideally) one child instead of every child re-loading the
 * whole corpus.
 *
 * The pins mirror the acceptance clause by clause:
 *  - locality pin: in the seam census (RefactorStage::localityBatches)
 *    every member file sits in ≤ 1 batch for disjoint corpora, bridged
 *    components stay whole, and batch → one child is the pool's own
 *    conservation law, pinned against the NEW batch item type here;
 *  - partition law: batches are exactly the input clusters — no loss, no
 *    duplication, input order inside a batch, deterministic across calls
 *    (the Golden zero-diff posture);
 *  - weight law: the batch cost rides the EXISTING WorkerPool weight
 *    channel and equals the file-span (distinct member-file bytes; the
 *    per-file floor mirrors the pool's honest-cost law); the channel
 *    admits only minted batches — the pre-step floors stand;
 *  - output identity: full-stage fork vs serial runs over a real /tmp
 *    corpus with UNLOADED ASTs are byte-identical per cluster, and the
 *    locality schedule vs the OLD equal-count (one floor-weight batch per
 *    cluster) schedule at the SAME fork depth produces byte-identical
 *    per-cluster payloads while the child file census collapses from ≥ 2
 *    children per shared file to ≤ 1 — the measured win, pinned in-band.
 */
final class RefactorStageLocalityTest extends TestCase
{
    /** @var list<string> scratch dirs swept in tearDown */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            self::removeTree($dir);
        }
        $this->dirs = [];
    }

    // ----------------------------------------------------------------- seam

    public function testDisjointCorporaKeepEveryMemberFileInOneBatch(): void
    {
        // Four disjoint families; the family's two clusters share its hub
        // file. Acceptance pin: no member file's load-set crosses a batch.
        $clusters = [];
        for ($k = 0; $k < 4; $k++) {
            $clusters[] = $this->synthCluster("F$k-a", ["hub$k.php", "leaf$k.php"]);
            $clusters[] = $this->synthCluster("F$k-b", ["hub$k.php", "tail$k.php"]);
        }

        $batches = RefactorStage::localityBatches($clusters);

        $this->assertCount(4, $batches, 'one batch per connected file family');

        $seenFile = [];
        foreach ($batches as $bi => $batch) {
            foreach ($batch['items'] as $cluster) {
                foreach ($cluster->members as $member) {
                    if (isset($seenFile[$member->file])) {
                        $this->assertSame(
                            $bi,
                            $seenFile[$member->file],
                            'member file ' . $member->file . ' loads in batch ' . $seenFile[$member->file] . ' AND batch ' . $bi,
                        );
                        continue;
                    }
                    $seenFile[$member->file] = $bi;
                }
            }
        }
        $this->assertCount(12, $seenFile, 'three distinct files per family, all registered once');
    }

    public function testBridgingClusterMergesComponentsAndPreservesInputOrder(): void
    {
        // C0{fA} and C1{fB,fC} start as strangers; C2{fA,fB} bridges them
        // into ONE component. A later stranger must not be absorbed, and
        // every batch keeps its clusters in original list order.
        $a = $this->synthCluster('C0', ['fA.php']);
        $b = $this->synthCluster('C1', ['fB.php', 'fC.php']);
        $c = $this->synthCluster('C2', ['fA.php', 'fB.php']);
        $d = $this->synthCluster('C3', ['fD.php']);

        $batches = RefactorStage::localityBatches([$a, $b, $c, $d]);

        $this->assertCount(2, $batches);
        $this->assertSame([$a, $b, $c], $batches[0]['items'], 'bridged component = one batch, input order');
        $this->assertSame([$d], $batches[1]['items'], 'a stranger stays in its own batch');
    }

    public function testBatchesPartitionTheInputDeterministically(): void
    {
        $clusters = [];
        for ($k = 0; $k < 6; $k++) {
            $clusters[] = $this->synthCluster("P$k", ['pa.php', 'pb.php']);
            $clusters[] = $this->synthCluster("Q$k", ['qc.php']);
        }

        $first  = RefactorStage::localityBatches($clusters);
        $second = RefactorStage::localityBatches($clusters);

        $ids = static fn (array $batches): array => array_map(
            static fn (array $b): array => array_map(static fn (Cluster $c): string => $c->id, $b['items']),
            $batches,
        );

        $this->assertSame($ids($first), $ids($second), 'same cluster list ⇒ byte-identical batch plan');
        $flat = array_merge(...$ids($first));
        sort($flat);
        $expect = array_map(static fn (Cluster $c): string => $c->id, $clusters);
        sort($expect);
        $this->assertSame($expect, $flat, 'batches are exactly the input — no loss, no duplication');
    }

    public function testWeightIsTheFileSpanWithThePerFileFloor(): void
    {
        $dir   = $this->scratchDir();
        $big   = $this->makeFile($dir . '/big.php', 100);
        $small = $this->makeFile($dir . '/small.php', 50);
        $zero  = $this->makeFile($dir . '/zero.php', 0);
        $gone  = $dir . '/gone.php'; // never written — the floor path

        $span = RefactorStage::localityBatches([$this->synthCluster('S', [$big, $small, $gone])]);
        $lone = RefactorStage::localityBatches([$this->synthCluster('Z', [$zero])]);

        // 100 + 50 + 1: the vanished file floors to one unit — the pool's
        // honest-cost law carried per file (sh-03), never batch-wide.
        $this->assertSame(151, $span[0]['weight']);
        $this->assertSame(1, $lone[0]['weight'], 'a zero-byte file states its honest cost: one unit');
    }

    // -------------------------------------------------------- weight channel

    public function testWeightChannelAdmitsMintedBatchesAndKeepsEveryOldFloor(): void
    {
        $chunkWeight = new \ReflectionMethod(WorkerPool::class, 'chunkWeight');

        $this->assertSame(7, $chunkWeight->invokeArgs(null, [WorkerPool::weightedBatch(7, ['x'])]),
            'a declared batch cost rides the existing LPT weight channel');
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, $chunkWeight->invokeArgs(null, [WorkerPool::weightedBatch(0, [])]),
            'a zero declared cost still floors to one unit');

        // The pre-step floors stand untouched (WorkerPoolChunkingTest pins
        // these shapes for the OTHER lanes — sh-03 must not have moved them).
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, $chunkWeight->invokeArgs(null, [['a', 'b']]),
            'pair arrays (list-shaped foreign items) still floor');
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, $chunkWeight->invokeArgs(null, [7]),
            'integers still floor');
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, $chunkWeight->invokeArgs(null, [['items' => [], 'weight' => 9]]),
            'a lookalike with the wrong key order is not a batch — floor');
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, $chunkWeight->invokeArgs(null, [['weight' => '9', 'items' => []]]),
            'a lookalike with a non-int cost is not a batch — floor');

        $this->expectException(\InvalidArgumentException::class);
        WorkerPool::weightedBatch(-1, []);
    }

    public function testLiveForkDealsEveryBatchToExactlyOneChild(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork pool unavailable on this host');
        }

        // 8 families ⇒ 8 batches — the pool's MIN_PARALLEL_ITEMS floor
        // clears and children really fork. Each child reports its fixed item
        // list as ONE row, so the rows are a census of the schedule.
        $clusters = [];
        for ($k = 0; $k < 8; $k++) {
            $clusters[] = $this->synthCluster("L$k-0", ["hub$k.php", "la$k.php"]);
            $clusters[] = $this->synthCluster("L$k-1", ["hub$k.php", "lb$k.php"]);
        }
        $batches = RefactorStage::localityBatches($clusters);
        $this->assertCount(8, $batches);

        $task = static fn (array $chunk): array => [$chunk];
        $rows = iterator_to_array((new WorkerPool(workers: 2))->runStreaming($batches, $task), false);
        $this->assertCount(2, $rows, 'two children, each reporting its batch list once');

        $byId = [];
        foreach ($rows as $chunk) {
            $this->assertNotEmpty($chunk, 'the pool never forks an empty batch list');
            foreach ($chunk as $batch) {
                foreach ($batch['items'] as $cluster) {
                    $this->assertArrayNotHasKey($cluster->id, $byId, 'cluster ' . $cluster->id . ' reached two children');
                    $byId[$cluster->id] = true;
                }
            }
        }
        $this->assertCount(16, $byId, 'the union of all child batches is the input — every cluster, exactly once');
    }

    // -------------------------------------------------------- output identity

    /**
     * sh-03 fix round 1 (review r1 finding 1): the in-parent drain arm must
     * carry the same runStreaming ENTRY postures the fork arm gets — the
     * shell-S12 pre-armed-cancel silent abort (zero rows, zero task runs, so
     * $state->refactoredClusters cannot move) and the once-180 hygiene reap
     * tick (the lane enters runStreaming itself; WorkerPool.php:716 runs
     * before the :718 empty return). Pinned as an arm-parity: identical
     * collapsed schedule, identical input, identical posture both sides of
     * the cancel, both sides of its release. The craft never needs pcntl —
     * a sub-floor schedule takes the in-parent leg on every host.
     */
    public function testDrainLaneMatchesTheForkArmEntryPostureUnderPreArmedCancel(): void
    {
        $pool = new WorkerPool(workers: 2);

        $taskRuns = 0;
        $task     = function (array $items) use (&$taskRuns): \Generator {
            $taskRuns++;
            foreach ($items as $batch) {
                foreach ($batch['items'] as $cluster) {
                    yield ['id' => $cluster->id, 'signature' => 'fn'];
                }
            }
        };

        $armed  = true;
        $cancel = static function () use (&$armed): bool {
            return $armed;
        };

        // One file-connected component = 1 batch: below the pool's
        // MIN_PARALLEL_ITEMS fork floor, this craft can ONLY reach the drain
        // arm — the acceptance's "collapsed-schedule craft".
        $batches = RefactorStage::localityBatches([
            $this->synthCluster('A', ['fa.php', 'fb.php']),
            $this->synthCluster('B', ['fa.php', 'fc.php']),
        ]);
        $this->assertCount(1, $batches);

        $lane = new \ReflectionMethod(RefactorStage::class, 'serialDrainLane');

        // (a) pre-armed cancel: BOTH arms are silent, byte-equal, and the
        // task never runs — the counter posture the merge loop would drive
        // ($state->refactoredClusters++ per row) is pinned at zero rows.
        $drainRows = $lane->invokeArgs(null, [$pool, $task, $batches, $cancel]);
        $forkRows  = iterator_to_array($pool->runStreaming($batches, $task, $cancel), false);

        $this->assertSame([], $forkRows, 'pre-armed cancel: the fork arm starts nothing at all (pool :722)');
        $this->assertSame([], $drainRows, 'pre-armed cancel: the drain arm yields zero rows — same posture');
        $this->assertSame($forkRows, $drainRows, 'the arms agree byte-for-byte on the cancelled entry');
        $this->assertSame(0, $taskRuns, 'neither arm ran its task — refactoredClusters cannot move');

        // (b) cancel not armed: the drain delivers the FULL schedule before
        // any merge (the sh-03 safety law), exactly the rows the pooled leg
        // produces on the same input.
        $armed = false;
        $drainRows = $lane->invokeArgs(null, [$pool, $task, $batches, $cancel]);
        $forkRows  = iterator_to_array($pool->runStreaming($batches, $task, $cancel), false);

        $this->assertSame([['id' => 'A', 'signature' => 'fn'], ['id' => 'B', 'signature' => 'fn']], $drainRows,
            'the un-cancelled drain is complete and in schedule order');
        $this->assertSame($forkRows, $drainRows, 'both arms deliver the identical schedule when not cancelled');
        $this->assertSame(2, $taskRuns, 'one task run per arm — the noop entry leg never calls it');
    }

    /**
     * sh-03 fix round 2 (review r2 finding): the CANCEL half of the drain
     * arm's entry leg is pinned by the posture test above; this leg pins the
     * REAP half — the once-180 hygiene tick the lane earns from the pool's
     * empty-entry pull. Observed exactly the way WorkerPoolTest's abandoned-
     * ledger family observes it (ReflectionProperty on $abandonedPids, the
     * entry-sweep retirement): seed a pid that can NEVER exist on this
     * kernel (far above the 2^22 pid_max ceiling — the ESRCH arm of
     * BoundedShutdown::pidExited retires it the moment any sweep runs),
     * invoke the lane un-cancelled, and require the ledger drained. Delete
     * the lane's empty-entry leg and the vanished pid outlives every row of
     * the drain — this test goes red while the whole battery stays green
     * without it, which is precisely the mutation r2 proved.
     */
    public function testDrainLaneEntryLegTicksTheOnceReapOfTheAbandonedLedger(): void
    {
        if (!WorkerPool::isAvailable() || !function_exists('pcntl_waitpid') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix unavailable — no abandoned ledger to sweep on this host');
        }

        $ledger   = new \ReflectionProperty(WorkerPool::class, 'abandonedPids');
        $original = $ledger->getValue(null);
        $vanished = 99999999; // > 2^22 pid_max ceiling: never a real process, only the sweep can retire it

        $task = static function (array $items): \Generator {
            foreach ($items as $batch) {
                foreach ($batch['items'] as $cluster) {
                    yield ['id' => $cluster->id, 'signature' => 'fn'];
                }
            }
        };
        // One component, cancel NEVER armed: the drain must travel its full
        // entry leg (tick) and then its schedule.
        $batches = RefactorStage::localityBatches([$this->synthCluster('R', ['ra.php', 'rb.php'])]);
        $this->assertCount(1, $batches);

        $pool = new WorkerPool(workers: 2);
        $lane = new \ReflectionMethod(RefactorStage::class, 'serialDrainLane');

        $ledger->setValue(null, array_merge($original, [$vanished]));
        try {
            $rows = $lane->invokeArgs(null, [$pool, $task, $batches, null]);

            $this->assertCount(1, $rows, 'the un-cancelled drain still delivers its full schedule');
            $this->assertNotContains(
                $vanished,
                $ledger->getValue(null),
                'the drain arm entered the pool, so the once-180 reap tick retired the vanished pid — a drain lane that skips the empty-entry leg leaves it on the ledger forever',
            );
        } finally {
            $ledger->setValue(null, $original);
        }
    }

    public function testStageForkVersusSerialIsByteIdenticalOnRealLazyLoads(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork pool unavailable on this host');
        }

        $dir = $this->corpusDir();

        $serial = $this->runStagePayloads($dir, 1);
        $forked = $this->runStagePayloads($dir, 2);

        $this->assertNotNull($serial['sigs'][0], 'fixture must mint real signatures');
        $this->assertNotSame('N;', $forked['asts'][0], 'fixture must mint a generalized AST');
        $this->assertSame($serial['ids'], $forked['ids'], 'cluster order is merge-invariant');
        $this->assertSame($serial['sigs'], $forked['sigs'], 'signatures byte-identical across arms');
        $this->assertSame($serial['asts'], $forked['asts'], 'generalized ASTs byte-identical across arms');
        $this->assertSame($serial['holes'], $forked['holes'], 'holes byte-identical across arms');
        $this->assertSame($serial['paths'], $forked['paths'], 'hole paths byte-identical across arms');
        $this->assertSame($serial['tags'], $forked['tags'], 'pattern tags identical across arms');
        $this->assertSame($serial['done'], $forked['done'], 'the refactored counter cannot diverge between arms');
        $this->assertSame(16, $forked['done'], 'every cluster is counted exactly once under the batch lane');
    }

    public function testLocalityScheduleVersusOldCountScheduleSamePayloadsFewerChildLoads(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork pool unavailable on this host');
        }

        $dir      = $this->corpusDir();
        $locality = RefactorStage::localityBatches($this->corpusClusters($dir));
        $this->assertCount(8, $locality, 'the corpus families must stay eight components');

        // The OLD dispatch shape: every cluster its own item at the floor
        // weight — exactly the equal-count round-robin sh-03 replaces, at
        // the SAME fork depth (workers: 2).
        $old = [];
        foreach ($locality as $batch) {
            foreach ($batch['items'] as $cluster) {
                $old[] = WorkerPool::weightedBatch(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, [$cluster]);
            }
        }
        $this->assertCount(16, $old, 'old shape: sixteen floor-weight items');

        // Fresh extraction per schedule so no object graph carries attachment
        // state across runs; ids are stable (same bytes) so payload equality
        // is compared by id.
        $localPayloads = $this->runSchedule($dir, RefactorStage::localityBatches($this->corpusClusters($dir)));
        $oldPayloads   = $this->runSchedule($dir, $this->oldShape($dir));
        ksort($localPayloads);
        ksort($oldPayloads);
        $this->assertNotEmpty($localPayloads);
        $this->assertSame(array_keys($oldPayloads), array_keys($localPayloads), 'every cluster computed under both schedules');
        foreach ($oldPayloads as $id => $payload) {
            $this->assertSame($payload, $localPayloads[$id], "per-cluster payload must not move when the schedule moves — id $id");
        }

        [$localLoads, $localMax] = $this->childFileCensus($locality);
        [$oldLoads, $oldMax]     = $this->childFileCensus($old);

        $this->assertSame($oldLoads, $localLoads, 'both schedules cover the same file set — the work moved, the totals did not');
        $this->assertLessThanOrEqual(1, $localMax, 'locality census: every member file loads in ≤ 1 child');
        $this->assertGreaterThanOrEqual(2, $oldMax, 'non-vacuity: shared files really did load in ≥ 2 children under the old schedule');
        $this->assertGreaterThan($localMax, $oldMax, 'the old count schedule loaded shared files in more children than locality — the finding, pinned');
    }

    /**
     * @param list<array{weight:int, items:list<Cluster>}> $batches
     * @return array{loads: array<string,true>, maxChildrenPerFile: int}
     */
    private function childFileCensus(array $batches): array
    {
        $task = static fn (array $chunk): array => [array_map(
            static function (array $batch): array {
                $files = [];
                foreach ($batch['items'] as $cluster) {
                    foreach ($cluster->members as $member) {
                        $files[$member->file] = true;
                    }
                }
                return array_keys($files);
            },
            $chunk,
        )];

        $rows = iterator_to_array((new WorkerPool(workers: 2))->runStreaming($batches, $task), false);

        $childSets = [];
        foreach ($rows as $batchFiles) {
            $set = [];
            foreach ($batchFiles as $files) {
                foreach ($files as $file) {
                    $set[$file] = true;
                }
            }
            $childSets[] = $set;
        }

        $loads = [];
        $max   = 0;
        foreach ($childSets as $set) {
            foreach (array_keys($set) as $file) {
                $loads[$file] = true;
                $children     = 0;
                foreach ($childSets as $other) {
                    if (isset($other[$file])) {
                        $children++;
                    }
                }
                $max = max($max, $children);
            }
        }
        ksort($loads); // schedule-independent order for the cross-schedule compare
        return [$loads, $max];
    }

    /**
     * The same schedule shape rebuilt over freshly extracted objects.
     *
     * @return list<array{weight:int, items:list<Cluster>}>
     */
    private function oldShape(string $dir): array
    {
        $old = [];
        foreach ($this->corpusClusters($dir) as $cluster) {
            $old[] = WorkerPool::weightedBatch(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, [$cluster]);
        }
        return $old;
    }

    /**
     * Full-stage merge run with fresh extraction + real unloaded ASTs per
     * call (the RefactorWorkerTest parity posture on the lazy leg sh-03
     * moves), so the two arms never share a mutated object graph.
     *
     * @return array{ids: list<string>, sigs: list<?string>, asts: list<string>,
     *               holes: list<string>, paths: list<string>,
     *               tags: list<list<string>>, done: int}
     */
    private function runStagePayloads(string $dir, int $workers): array
    {
        $config = new Config(
            paths: [],
            exclude: [],
            minBlockSize: 1,
            workers: $workers,
            lazyAst: true,
        );
        $state = new PipelineState($config);
        foreach ($this->corpusClusters($dir) as $cluster) {
            $state->clusters[] = $cluster;
        }

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        $out = ['ids' => [], 'sigs' => [], 'asts' => [], 'holes' => [], 'paths' => [], 'tags' => [], 'done' => $state->refactoredClusters];
        foreach ($state->clusters as $cluster) {
            $out['ids'][]   = $cluster->id;
            $out['sigs'][]  = $cluster->signature;
            $out['asts'][]  = serialize($cluster->generalizedAst);
            $out['holes'][] = serialize($cluster->holes);
            $out['paths'][] = serialize($cluster->holePaths);
            $out['tags'][]  = $cluster->patternTags;
        }
        return $out;
    }

    /**
     * One forked schedule through the real RefactorWorker.
     *
     * @param list<array{weight:int, items:list<Cluster>}> $batches
     * @return array<string, string> cluster id → enrichment payload bytes
     */
    private function runSchedule(string $dir, array $batches): array
    {
        $config = new Config(paths: [], exclude: [], minBlockSize: 1, workers: 2, lazyAst: true);
        $loader = new BlockAstLoader(new AstCache(''), new AstParser(), $config);
        $worker = new RefactorWorker($loader, true, 3, 1);
        $task   = static function (array $chunk) use ($worker): \Generator {
            foreach ($chunk as $batch) {
                foreach (array_chunk($batch['items'], 4) as $leg) {
                    foreach ($worker->process($leg) as $enrichment) {
                        yield $enrichment;
                    }
                }
            }
        };

        $out = [];
        foreach ((new WorkerPool(workers: 2))->runStreaming($batches, $task) as $enrichment) {
            $out[$enrichment['id']] = serialize([
                $enrichment['generalizedAst'],
                $enrichment['holes'],
                $enrichment['holePaths'],
                $enrichment['signature'],
                $enrichment['patternTags'],
            ]);
        }
        return $out;
    }

    /**
     * Eight disjoint families of two clusters each: the family's hub file
     * carries both clone donors, each leaf file one. 16 clusters, sharing
     * files only inside the family — so locality must bind each pair.
     *
     * @return list<Cluster>
     */
    private function corpusClusters(string $dir): array
    {
        $clusters = [];
        for ($k = 0; $k < 8; $k++) {
            $hub = $this->extractNamed($dir . "/hub$k.php", "hub_{$k}_x", "hub_{$k}_y");
            $la  = $this->extractNamed($dir . "/la$k.php", "la_{$k}");
            $lb  = $this->extractNamed($dir . "/lb$k.php", "lb_{$k}");
            $clusters[] = new Cluster("ID$k-0", [$hub[0], $la[0]], 1.0, false);
            $clusters[] = new Cluster("ID$k-1", [$hub[1], $lb[0]], 1.0, false);
        }
        return $clusters;
    }

    /**
     * Extract the named function blocks from a real file with their ASTs
     * UNLOADED — the lazy production posture the fork lane pays for.
     *
     * @param list<string> $names
     * @return list<Block>
     */
    private function extractNamed(string $path, string ...$names): array
    {
        $stmts = (new AstParser())->parseFile($path) ?? self::fail("no statements for $path");
        $extracted = (new BlockExtractor(minSize: 1))->extract($path, $stmts);

        $out = [];
        foreach ($names as $name) {
            $found = false;
            foreach ($extracted as $block) {
                if ($block->name === $name) {
                    $block->unloadAst();
                    $out[] = $block;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $this->fail("block $name not found in $path");
            }
        }
        return $out;
    }

    /** @param list<string> $files */
    private function synthCluster(string $id, array $files): Cluster
    {
        $members = [];
        foreach ($files as $i => $file) {
            $members[] = new Block($file, new LineRange(1, 5), 'function', null, null, $id . "_m$i", new Nop());
        }
        return new Cluster($id, $members, 1.0, false);
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-sh03-' . bin2hex(random_bytes(5));
        mkdir($dir, 0o777, true);
        $this->dirs[] = $dir;
        return $dir;
    }

    private function makeFile(string $path, int $size): string
    {
        file_put_contents($path, $size > 0 ? str_repeat('x', $size) : '');
        return $path;
    }

    /**
     * A real PHP corpus on /tmp: eight families, three files each.
     */
    private function corpusDir(): string
    {
        $dir = $this->scratchDir();
        for ($k = 0; $k < 8; $k++) {
            file_put_contents("$dir/hub$k.php", "<?php\n"
                . "function hub_{$k}_x(\$u, \$s) { if (\$s > " . (10 + $k) . ") { send(\"r\", \$u); } }\n"
                . "function hub_{$k}_y(\$u, \$s) { if (\$s > " . (110 + $k) . ") { send(\"r\", \$u); } }\n");
            file_put_contents("$dir/la$k.php", "<?php\n"
                . "function la_{$k}(\$u, \$s) { if (\$s > " . (30 + $k) . ") { send(\"r\", \$u); } }\n");
            file_put_contents("$dir/lb$k.php", "<?php\n"
                . "function lb_{$k}(\$u, \$s) { if (\$s > " . (40 + $k) . ") { send(\"r\", \$u); } }\n");
        }
        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) glob($dir . '/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($dir);
    }
}
