<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Symfony\Component\Console\Output\NullOutput;

/**
 * sh-02 (php-dup-finder-shell-002): the warm path stops rewriting what it
 * did not process, legitimately-empty files replay as positive hits, and
 * straggler sets never enter the worker pool.
 *
 * Pins, in the finding's own order:
 *
 *  1. WARM SAVE SCOPING — a second warm run rewrites ZERO unchanged .idx
 *     files: the census is per-entry inode + content digest (a re-save
 *     publishes a fresh inode through the tmp+rename venue; a hit's
 *     touch-on-use moves only the mtime, never the inode). Pre-fix the
 *     save pass rebuilt its map from the whole $blocks array — replayed
 *     entries included — so every entry was re-persisted on every run.
 *     The PARTIALLY-WARM leg (fix round 1, finding 1) is the mutation-
 *     sensitive pin: with one file mutated the save pass DOES run, and
 *     pre-fix its map carried the three replayed entries too — only the
 *     mutated snapshot may move there (gut the scoping filter at the save
 *     pass and that leg reddens while every fully-warm arm stays green,
 *     because a fully-warm run never reaches the save pass at all).
 *  2. ZERO-BLOCK POSITIVE HIT — a corpus file that parses clean but
 *     extracts nothing (a const-only class yields zero comparable
 *     blocks even at minBlockSize 1) is `no blocks` on the cold run and
 *     served from cache on the warm run: the extract-count census
 *     proves it stops re-extracting (pre-fix it sat in `no blocks`
 *     forever as a miss), and its snapshot carries the zero_blocks
 *     witness. U19 settles the warm BUCKET: the replay books the file
 *     into no-blocks (not reused) so the summary files_without_blocks
 *     stat is warm/cold faithful — cache serving and bucket accounting
 *     are separate contracts.
 *  3. STRAGGLER SERIAL — with the socketpair seam censusing every
 *     attempted fork-set start, a warm run over a 3-file cold straggler
 *     set opens ZERO pairs on a 4-worker host (the stage bypasses
 *     WorkerPool below the fork floor, and the seam refuses to lie:
 *     entering the pool anyway would both count and fail loudly), while
 *     the same corpus at 12 files through the classic lane opens them
 *     (>= floor) AND projects byte-identically to the serial arm — the
 *     fork==serial parity law re-pinned across the new lane split.
 */
final class PreprocessStageWarmSaveTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        WorkerPool::setSocketPairFactory(null);
        foreach ($this->tmpDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tmpDirs = [];
    }

    public function testWarmRunRewritesZeroUnchangedIdxEntries(): void
    {
        [$corpus, $cache] = $this->makeCorpus(4, withZeroBlockFile: true); // 4 mods + 1 iface

        $this->runPreprocess($corpus, $cache, workers: 1); // cold seed
        $afterSeed = $this->censusIdx($cache);
        $this->assertCount(5, $afterSeed, 'precondition: four block files + one zero-block snapshot are cached');

        $warm = $this->runPreprocess($corpus, $cache, workers: 1);
        $afterWarm = $this->censusIdx($cache);

        $this->assertSame(array_keys($afterSeed), array_keys($afterWarm), 'the warm run adds no entries');
        foreach ($afterSeed as $name => $witness) {
            $this->assertSame(
                $witness,
                $afterWarm[$name],
                "sh-02: the warm run must not rewrite the unchanged entry $name (inode + content frozen; only the hit touch may move)",
            );
        }
        $this->assertSame(4, $warm['reused'], 'precondition: the four block entries replayed — the pre-fix save pass had all four re-persisted from this state');
        $this->assertSame(0, $warm['processed']);
        $this->assertSame(1, $warm['skipped'], 'sh-02 + U19: the zero-block file is a positive hit (no re-extract) yet stays in the no-blocks bucket — warm files_without_blocks equals cold');
    }

    public function testForkedWarmRunAlsoRewritesNothing(): void
    {
        // The pooled probe/early-spawn lanes ride the same save pass — the
        // scoping must hold across arms (fork==serial parity at the disk
        // layer, not just in the projection).
        [$corpus, $cache] = $this->makeCorpus(10, withZeroBlockFile: true); // 11 files
        $this->runPreprocess($corpus, $cache, workers: 1);
        $seed = $this->censusIdx($cache);
        $this->assertCount(11, $seed);

        $warm = $this->runPreprocess($corpus, $cache, workers: 4);
        $this->assertSame(10, $warm['reused'], 'precondition: fully warm — the ten block replays (the zero-block replay books no-blocks, U19); the stat lane-picker keeps the historic walk');
        $afterWarm = $this->censusIdx($cache);
        foreach ($seed as $name => $witness) {
            $this->assertSame($witness, $afterWarm[$name], 'a forked fully-warm replay rewrites zero entries');
        }
    }

    public function testPartiallyWarmRunMovesOnlyTheMutatedEntry(): void
    {
        // sh-02 fix round 1 (finding 1): THE scoping regression pin. One
        // file goes stale by CONTENT, the other three stay replayed hits —
        // this is the shape where the save pass RUNS and where pre-fix its
        // map was rebuilt from ALL blocks (the three replayed entries
        // included), rewriting every .idx on every warm-collateral run.
        // Post-fix only the mutated snapshot may move; gutting the
        // scoping filter reddens exactly this test.
        [$corpus, $cache] = $this->makeCorpus(4, withZeroBlockFile: false);
        $this->runPreprocess($corpus, $cache, workers: 1); // cold seed
        $seed = $this->censusIdx($cache);
        $this->assertCount(4, $seed, 'precondition: four entries cached cold');

        $stale = $corpus . '/mod1.php';
        file_put_contents($stale, (string) file_get_contents($stale)
            . "\nfunction sh02_partial_" . substr(md5($stale), 0, 8) . "() { \$t = 1; if (\$t) { return 4; } return 5; }\n");

        $warm = $this->runPreprocess($corpus, $cache, workers: 1);
        $this->assertSame(1, $warm['processed'], 'precondition: exactly the mutated file recomputed');
        $this->assertSame(3, $warm['reused'], 'precondition: the other three replayed from cache');

        $after = $this->censusIdx($cache);
        $this->assertCount(4, $after, 'the partial run adds no entries');
        $moved = [];
        foreach ($seed as $name => $witness) {
            if ($witness !== $after[$name]) {
                $moved[] = $name;
            }
        }
        $this->assertSame([sha1($stale) . '.idx'], $moved,
            'sh-02 scoped save: the mutated entry moves (fresh inode + new content hash in its bytes); the three unchanged replays keep inode AND bytes — pre-fix all four moved');
        $this->assertNotSame($seed[$moved[0]][1], $after[$moved[0]][1],
            'non-vacuity: the moved entry really is the stale file, content included');
    }

    public function testZeroBlockFileReplaysAsAPositiveHitEndToEnd(): void
    {
        [$corpus, $cache] = $this->makeCorpus(2, withZeroBlockFile: true); // 3 files

        $cold = $this->runPreprocess($corpus, $cache, workers: 1);
        $this->assertSame(0, $cold['reused'], 'precondition: cold seed');
        $this->assertSame(2, $cold['processed']);
        $this->assertSame(1, $cold['skipped'], 'the const-only file yields zero blocks and joins the no-blocks bucket');

        // Its snapshot is the witnessed empty shape.
        $entryBytes = (string) file_get_contents($cache . '/' . sha1($corpus . '/iface.php') . '.idx');
        $this->assertMatchesRegularExpression('/^zero_blocks:1$/m', $entryBytes);

        $warm = $this->runPreprocess($corpus, $cache, workers: 1);
        $this->assertSame(2, $warm['reused'], 'extract-count census: the block files replay as reused hits; U19 moves the zero-block replay to the no-blocks bucket (the file still never re-extracts — the witnessed snapshot serves)');
        $this->assertSame(0, $warm['processed']);
        $this->assertSame(1, $warm['skipped'], 'U19: the positive-empty replay stays booked without-blocks, warm == cold on the summary stat');
        $this->assertSame($cold['projection'], $warm['projection'], 'empty replay contributes zero block rows either way');
    }

    public function testStragglerSetBypassesThePoolWhileAFullSetPools(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork transport unavailable on this host');
        }
        $this->assertFalse(WorkerPool::runsSerially(4, 12), 'precondition: this host pools at 12 items x 4 workers');

        // (a) 3-file warm straggler set on a pool-capable host: the
        //     socketpair seam counts ZERO attempts. The files went cold by
        //     CONTENT (hash mismatch), still only three stale sights —
        //     below MIN_PARALLEL_ITEMS the stat lane-picker never arms the
        //     probe pass, so the classic lane is the only pool candidate,
        //     and the stage must steer it into the serial bypass.
        [$corpus, $cache] = $this->makeCorpus(3, withZeroBlockFile: false);
        $this->runPreprocess($corpus, $cache, workers: 1); // fully warm
        $this->mutateCorpus($corpus);                      // all three go cold (hash mismatch)

        $attempts = 0;
        WorkerPool::setSocketPairFactory(static function () use (&$attempts) {
            $attempts++;
            return false; // loud failure arm: entering the pool is a defect, not a reroute
        });
        $serialArm = $this->runPreprocess($corpus, $cache, workers: 4);
        WorkerPool::setSocketPairFactory(null);

        $this->assertSame(0, $attempts, 'sh-02: a 3-file straggler set must not fork a pool worth forking');
        $this->assertSame(3, $serialArm['processed'], 'precondition: the stragglers all recomputed serially');
        $this->assertSame(0, $serialArm['reused']);

        // (b) non-vacuity + parity: the SAME 12-file cold corpus on the
        //     same host enters the pool through the classic lane (store
        //     off — no probe, no early spawn, only the runStreaming call
        //     site) and its block projection is byte-identical to the
        //     workers=1 serial arm — fork==serial across the floor split.
        [$bigCorpus, $bigCache] = $this->makeCorpus(12, withZeroBlockFile: false);

        $paired = 0;
        WorkerPool::setSocketPairFactory(static function () use (&$paired) {
            $paired++;
            return stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: false;
        });
        $pooled = $this->runPreprocessOnFiles($bigCorpus, $bigCache, workers: 4, useStore: false);
        WorkerPool::setSocketPairFactory(null);

        $this->assertGreaterThan(0, $paired, 'a run over 9+ files still pools');
        $this->assertSame(12, $pooled['processed'], 'the pooled arm does the work');

        [$base, $baseCache] = $this->makeCorpus(12, withZeroBlockFile: false);
        $serial = $this->runPreprocessOnFiles($base, $baseCache, workers: 1, useStore: false);
        $this->assertSame($serial['projection'], $pooled['projection'],
            'fork==serial parity across the new lane split: identical block projections (ids excluded — paths differ), rows order-free');
    }

    // ------------------------------------------------------------------
    // harness (PreprocessStageWarmForkTest idiom, inode-census extended)
    // ------------------------------------------------------------------

    /**
     * @return array{0:string,1:string} [corpusDir, cacheDir]
     */
    private function makeCorpus(int $count, bool $withZeroBlockFile): array
    {
        $base   = $this->makeTempDir('phpdup-sh02-');
        $corpus = $base . '/src';
        $cache  = $base . '/cache';
        mkdir($corpus, 0o700, true);
        for ($i = 1; $i <= $count; $i++) {
            file_put_contents($corpus . '/mod' . $i . '.php', <<<PHP
                <?php
                function alpha_{$i}(\$x) { \$y = \$x + {$i}; if (\$y > 2) { return 'a'; } return 'b'; }
                function beta_{$i}(\$x) { \$f = function (\$z) use (\$x) { return \$x * \$z + {$i}; }; return \$f(3); }
                PHP);
        }
        if ($withZeroBlockFile) {
            // A const-only class: at minBlockSize 1 the extractor still
            // mints zero comparable blocks (probed), which is the shape
            // finding shell-002 says re-extracted forever.
            file_put_contents($corpus . '/iface.php', "<?php final class Sh02Consts { const A = 1; const B = 2; }\n");
        }
        return [$corpus, $cache];
    }

    /** Edit every corpus file (content-keyed invalidation, no sleeps). */
    private function mutateCorpus(string $corpus): void
    {
        foreach (glob($corpus . '/*.php') ?: [] as $file) {
            file_put_contents($file, (string) file_get_contents($file)
                . "\nfunction sh02_mutate_" . substr(md5($file), 0, 8) . "() { \$q = 1; if (\$q) { return 2; } return 3; }\n");
        }
    }

    /**
     * @return array<string, array{0:int,1:string}> entry-name => [inode, md5]
     */
    private function censusIdx(string $cache): array
    {
        $census = [];
        foreach (glob($cache . '/*.idx') ?: [] as $path) {
            clearstatcache(true, $path);
            $census[basename($path)] = [(int) fileinode($path), (string) md5_file($path)];
        }
        return $census;
    }

    /**
     * @return array{projection:string, reused:int, processed:int, skipped:int, errors:int}
     */
    private function runPreprocess(string $corpus, string $cache, int $workers): array
    {
        return $this->runPreprocessOnFiles($corpus, $cache, $workers, useStore: true);
    }

    /**
     * @return array{projection:string, reused:int, processed:int, skipped:int, errors:int}
     */
    private function runPreprocessOnFiles(string $corpus, string $cache, int $workers, bool $useStore): array
    {
        $config = new Config(
            paths: [$corpus],
            exclude: [],
            minBlockSize: 1,
            incremental: true,
            cacheDir: $cache,
            workers: $workers,
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: $useStore))->run($state, new NullOutput());

        $rows = [];
        foreach ($state->blocks as $b) {
            $rows[] = (string) json_encode([
                basename($b->file), $b->range->start, $b->range->end, $b->kind,
                $b->namespace, $b->class, $b->name, $b->structuralHash,
            ]);
        }

        $this->assertSame(
            count($state->files),
            $state->reusedFiles + $state->processedFiles + $state->skippedFiles + $state->parseErrors,
            'scanned == reused + processed + skipped + errors (balance law survives the scoped save)',
        );

        return [
            'projection' => implode("\n", $rows),
            'reused'     => $state->reusedFiles,
            'processed'  => $state->processedFiles,
            'skipped'    => $state->skippedFiles,
            'errors'     => $state->parseErrors,
        ];
    }

    private function makeTempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($dir, 0o700, true);
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    private function removeDirectory(string $dir): void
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
