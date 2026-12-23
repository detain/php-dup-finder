<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use PHPUnit\Framework\TestCase;
use Phpdup\Parallel\WorkerPool;

/**
 * shell-S28 (php-dup-finder-shell-029): WorkerPool preprocess chunking is
 * a cost-weighted LPT schedule over filesize(), not an array_chunk count
 * split — while the fixed-chunk wire protocol stays byte-for-byte the old
 * dialect (children receive item lists, no cost frames travel anywhere).
 *
 * Pins, one per acceptance clause:
 *  - determinism: same weights + worker count ⇒ identical assignment, and
 *    the assignment equals a HAND-WRITTEN partition of a fixture whose
 *    weight ties and load ties force a specific stable tie-break — flipping
 *    either tie-break (or sorting ascending) moves membership, so the pin
 *    reads its mutations;
 *  - improvement direction on a 100×-skewed synthetic set: LPT spread and
 *    makespan beat the even-count split's, asserted as inequalities (the
 *    plan's ask), with the exact partition left unpinned there;
 *  - the weight floor: missing / unreadable / zero-byte / non-path items
 *    weigh UNMEASURABLE_ITEM_WEIGHT, a readable path weighs its filesize;
 *  - the equal-weight lanes (integers, pair arrays, Cluster objects) keep
 *    the old equal-COUNT semantics — round-robin into equal bins;
 *  - protocol shape: on a live fork run the union of the children's item
 *    lists is the input multiset (same total) and the record payload bytes
 *    are identical to the serial run — only the distribution moved.
 *
 * Worker-count > file-count edge: the pre-step protocol never forked an
 * empty chunk (array_chunk cannot emit one) and this code keeps that
 * stance — empty LPT bins are dropped, so every child still receives a
 * non-empty fixed item list, one item each when $n outruns the items.
 */
final class WorkerPoolChunkingTest extends TestCase
{
    /** @var list<string> directories to clear in tearDown */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach ((array) glob($dir . '/*') as $file) {
                @unlink((string) $file);
            }
            @rmdir($dir);
        }
        $this->dirs = [];
    }

    /**
     * @param list<T> $items
     * @param int $n
     * @return list<list<T>>
     *
     * @template T
     */
    private static function invokeChunkInto(array $items, int $n): array
    {
        $ref = new \ReflectionMethod(WorkerPool::class, 'chunkInto');
        /** @var list<list<T>> $chunks */
        $chunks = $ref->invokeArgs(null, [$items, $n]);
        return $chunks;
    }

    private static function invokeChunkWeight(mixed $item): int
    {
        $ref = new \ReflectionMethod(WorkerPool::class, 'chunkWeight');
        return $ref->invokeArgs(null, [$item]);
    }

    /** @param array<string,int> $nameSizes @return list<string> */
    private function makeTree(array $nameSizes): array
    {
        $dir = sys_get_temp_dir() . '/phpdup-s28-' . bin2hex(random_bytes(5));
        mkdir($dir, 0777, true);
        $this->dirs[] = $dir;
        $paths = [];
        foreach ($nameSizes as $name => $size) {
            $path      = $dir . '/' . $name;
            file_put_contents($path, $size > 0 ? str_repeat('x', $size) : '');
            $paths[]   = $path;
        }
        return $paths;
    }

    public function testHandWrittenLptPartitionAndDeterminism(): void
    {
        // Weights 100,100,64,64,10,10,5,3,1 over 3 bins. The descending
        // walk (ties keep input order) loads: a→b0, b→b1, c→b2, d→b2(64
        // lightest), e→b0, f→b1 (100-load tie → lowest index), g→b0,
        // h→b1 (110/110/128), i→b1 (115/110/128) — final loads 115,114,
        // 128. Each bin re-emits in input order. Flip the sort direction,
        // the input-order tie-break, or the lowest-index load tie-break
        // and some bin's membership moves; this pin reads all three.
        $paths = $this->makeTree([
            'a.php' => 100, 'b.php' => 100, 'c.php' => 64, 'd.php' => 64,
            'e.php' => 10,  'f.php' => 10,  'g.php' => 5,  'h.php' => 3,
            'i.php' => 1,
        ]);

        $expected = [
            [$paths[0], $paths[4], $paths[6]], // a, e, g
            [$paths[1], $paths[5], $paths[7], $paths[8]], // b, f, h, i
            [$paths[2], $paths[3]], // c, d
        ];

        $first  = self::invokeChunkInto($paths, 3);
        $second = self::invokeChunkInto($paths, 3);
        $this->assertSame($expected, $first, 'LPT assignment must equal the hand-derived schedule');
        $this->assertSame($first, $second, 'same weights + worker count ⇒ identical chunk membership');
    }

    public function testSkewedSetBeatsEvenCountSplitOnSpreadAndMakespan(): void
    {
        // The acceptance fixture: a 100×-skewed tree (three 100_000-byte
        // files sorting first, then six 1_000-byte files) across 3 workers.
        // The count split hands [H,H,H] to one child: makespan 300_000,
        // spread 297_000. LPT interlaces the lights under the heavies:
        // every bin lands on 102_000. Asserted as inequality + direction,
        // per the plan's ask — no absolute timing anywhere.
        $paths = $this->makeTree([
            'h1.php' => 100000, 'h2.php' => 100000, 'h3.php' => 100000,
            'l1.php' => 1000,   'l2.php' => 1000,   'l3.php' => 1000,
            'l4.php' => 1000,   'l5.php' => 1000,   'l6.php' => 1000,
        ]);

        /** @param list<list<string>> $chunks */
        $spreads = static function (array $chunks): array {
            $loads = array_map(
                static fn (array $chunk): int => array_sum(array_map('filesize', $chunk)),
                $chunks,
            );
            return [max($loads) - min($loads), max($loads)];
        };

        $size        = (int) max(1, ceil(count($paths) / 3)); // the pre-step formula
        $countChunks = array_chunk($paths, $size);

        [$countSpread, $countMakespan] = $spreads($countChunks);
        [$lptSpread, $lptMakespan]     = $spreads(self::invokeChunkInto($paths, 3));

        $this->assertSame(297000, $countSpread, 'baseline census of the even-count split');
        $this->assertLessThan($countSpread, $lptSpread, 'max chunk weight spread must shrink vs even-count split');
        $this->assertLessThanOrEqual($countMakespan, $lptMakespan, 'LPT makespan must not exceed the count split\'s');
        $this->assertSame(0, $lptSpread, 'this fixture fully balances under LPT (direction proof, membership unpinned above)');
    }

    public function testWeightFloorsUnmeasurableItemsToOneUnit(): void
    {
        $paths = $this->makeTree(['ok.php' => 42, 'empty.php' => 0]);

        $this->assertSame(42, self::invokeChunkWeight($paths[0]), 'a readable path weighs its filesize');
        $this->assertSame(
            WorkerPool::UNMEASURABLE_ITEM_WEIGHT,
            self::invokeChunkWeight($paths[1]),
            'zero-byte files floor to the honest one-unit cost',
        );
        $this->assertSame(
            WorkerPool::UNMEASURABLE_ITEM_WEIGHT,
            self::invokeChunkWeight($paths[0] . '.gone'),
            'a missing/unreadable path floors — filesize() says false, we say one unit',
        );
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, self::invokeChunkWeight(7), 'non-path items floor');
        $this->assertSame(WorkerPool::UNMEASURABLE_ITEM_WEIGHT, self::invokeChunkWeight(['a', 'b']), 'pair arrays floor');
    }

    public function testEqualWeightsKeepTheEqualCountProtocol(): void
    {
        // The integer/pair/Cluster lanes never have a filesize to read, so
        // every item weighs the floor and LPT degenerates to round-robin:
        // equal-COUNT bins, exactly the old semantics for those callers.
        // 24 items over 8 workers ⇒ 8 bins of 3, item i into bin i mod 8.
        $items  = range(1, 24);
        $chunks = self::invokeChunkInto($items, 8);

        $this->assertCount(8, $chunks);
        foreach ($chunks as $bin => $chunk) {
            $this->assertCount(3, $chunk, 'equal weights must keep uniform counts');
            $this->assertSame([$bin + 1, $bin + 9, $bin + 17], $chunk, 'round-robin membership in input order');
        }
        $flat = array_merge(...$chunks);
        sort($flat);
        $this->assertSame($items, $flat, 'union (with multiplicity) is the input');
    }

    public function testMoreWorkersThanItemsNeverForksAnEmptyChunk(): void
    {
        // The protocol's stance predates this step: array_chunk cannot
        // emit an empty list, so no child ever ran without items. LPT
        // keeps it: with $n > items every bin holds exactly one item and
        // the surplus bins are dropped, never forked.
        $paths = $this->makeTree([
            'big.php' => 900, 's1.php' => 10, 's2.php' => 5,
        ]);

        $chunks = self::invokeChunkInto($paths, 8);
        $this->assertCount(3, $chunks, 'one chunk per item — no empty children');
        foreach ($chunks as $chunk) {
            $this->assertNotEmpty($chunk);
            $this->assertCount(1, $chunk);
        }
        $this->assertSame([$paths[0], $paths[1], $paths[2]], array_map(static fn (array $c) => $c[0], $chunks));
    }

    public function testLiveForkKeepsTheTotalsAndOnlyMovesDistribution(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable');
        }

        // 9 real files (>= MIN_PARALLEL_ITEMS) with three heavies first,
        // 2 workers. LPT: H1→b0, H2→b1, H3→b0 (load tie), then all six
        // lights onto the now-lighter b1 — sizes 2/7 where the count split
        // made 5/4. Each child reports its batch as ONE row, so the row
        // multiset is a census of the schedule; wire dialect unchanged.
        $paths = $this->makeTree([
            'h1.php' => 40000, 'h2.php' => 40000, 'h3.php' => 40000,
            'l1.php' => 400,   'l2.php' => 400,   'l3.php' => 400,
            'l4.php' => 400,   'l5.php' => 400,   'l6.php' => 400,
        ]);

        $task = static fn (array $batch): array => [$batch];

        $pool = new WorkerPool(workers: 2);
        /** @var list<list<string>> $batches */
        $batches = iterator_to_array($pool->runStreaming($paths, $task), false);
        $this->assertCount(2, $batches, 'two children, each reporting its fixed item list');

        $flat = array_merge(...$batches);
        sort($flat);
        $sorted = $paths;
        sort($sorted);
        $this->assertSame($sorted, $flat, 'every item reaches exactly one child — the totals are conserved');

        $sizes = array_map('count', $batches);
        sort($sizes);
        $this->assertSame([2, 7], $sizes, 'the distribution moved off the count split\'s [4, 5] — nothing else did');

        // Same input through the serial leg: the record payload bytes must
        // census identically (only which socket carried them differs).
        $serial   = new WorkerPool(workers: 1);
        $sRows    = iterator_to_array($serial->runStreaming($paths, static fn (array $batch): array => array_map(
            static fn (string $p): array => [$p],
            $batch,
        )), false);
        $fRows    = iterator_to_array((new WorkerPool(workers: 2))->runStreaming(
            $paths,
            static function (array $batch): \Generator {
                foreach ($batch as $p) {
                    yield [$p];
                }
            },
        ), false);
        $census = static function (array $rows): int {
            $bytes = 0;
            foreach ($rows as $row) {
                $bytes += strlen(serialize($row));
            }
            return $bytes;
        };
        $this->assertSame($census($sRows), $census($fRows), 'framing payload census is schedule-invariant — same total, distribution moved');
    }
}
