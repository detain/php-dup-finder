<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Persistence\IndexStore;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Util\Framing;
use Symfony\Component\Console\Output\NullOutput;

/**
 * shell-S13 (php-dup-finder-shell-011, leg B): when the corpus shows even a
 * MIN_PARALLEL_ITEMS-sized stale signal (PreprocessStage::coldSignalPresent,
 * a pure stat scan), the warm-cache split of PreprocessStage phase 2a runs
 * FORKED on a pool-capable host - an IndexStore::probe() pass classifies the
 * corpus with scalar verdicts over the existing wire (nothing new on it:
 * cold/hit rows carry strings and ints only), the proven-cold files SPAWN
 * the phase-2b pool before the parent replays its hits, and the two legs
 * must be indistinguishable to the rest of the pipeline. A fully warm
 * repeat run shows no signal and keeps the historic serial walk verbatim -
 * measured probe overhead on that shape (0.86-0.96x) is exactly why the
 * lane-picker exists.
 *
 * The determinism belt: the replay walk hands assignCanonicalIds exactly
 * the arrival order the historic loop hands - hits first in scan order,
 * every cold block (early pool or the late-cold serial lane) after them,
 * and the pool's S28 chunk bins keep file order inside each bin.
 * Projection equality (ids included) is asserted where it is load-bearing:
 * serial vs probe-driven arms on the identical fixture, fully warm,
 * mostly warm with a cold burst above the fork floor (the early-spawn
 * interleaving itself), and across the anomaly table below.
 *
 * The security-CRITICAL belt: probe() answers 'cold' only on the paths
 * load() itself returns null BEFORE reading the payload (shared private
 * parseHeader/readSourceHash code, line-for-line prefix mirror), and every
 * hash-MATCHING file - the only files whose blob legs can throw the
 * shell-S12/S19 refusals - is answered 'hit' and replayed through the
 * parent's load(). A poisoned snapshot therefore detonates parent-side with
 * the BARE serial grammar (no worker prefix; byte-identical to the serial
 * refusal). A probe variant that answered hash-matching files 'cold' would
 * silently re-parse and re-save the poisoned entry, the run would complete,
 * and testPoisonedEntrySurfacesThroughProbedReplay would go red (the
 * CRITICAL laundering class named by the finding; the stale-mutation arms -
 * a content edit that ADDS a block - turn wrong bucket choices into
 * observable projection differences rather than silent ones).
 *
 * Serial, tiny and pcntl-less runs never take the probe arm at all
 * (runsSerially gate) and keep the pre-S13 loop verbatim - the last test
 * pins that shape.
 */
final class PreprocessStageWarmForkTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tmpDirs = [];
    }

    public function testShardedWarmReplayMatchesSerialWarmReplayByteForByte(): void
    {
        $this->requireForkingPool();

        [$corpus, $cache] = $this->makeCorpus(12);
        // Seed the cache with a plain serial cold run (workers=1 forces the
        // pre-S13 code path in both phases - the seed is the historical arm).
        $seed = $this->runPreprocess($corpus, $cache, workers: 1);
        $this->assertSame(0, $seed['reused'], 'precondition: the seed run is cold');
        $this->assertGreaterThan(0, $seed['processed'], 'precondition: the seed run parses fresh blocks');

        $serial  = $this->runPreprocess($corpus, $cache, workers: 1);
        $stable  = $this->runPreprocess($corpus, $cache, workers: 4);

        // Fully warm and stable, the stat lane-picker finds no cold signal,
        // so workers=4 keeps the historic serial walk - the measured probe
        // overhead (0.86-0.96x on a fully warm repeat) is the contract this
        // pins. The host could fork (gate sanity, same predicate the stage
        // uses): the serial lane here is the signal gate choosing it, not an
        // unavailable pool.
        $this->assertFalse(WorkerPool::runsSerially(4, 12), 'precondition: this pool forks at 12 items x 4 workers');

        $this->assertSame($serial['projection'], $stable['projection'],
            'the gated fully warm replay must hand assignCanonicalIds the identical arrival order the serial loop hands (ids byte-equal)');
        $this->assertSame(12, $serial['reused'], 'precondition: the serial arm replays every file');
        $this->assertSame($serial['reused'], $stable['reused'], 'reusedFiles must count per file, not per row');
        $this->assertSame(0, $stable['processed'], 'the fully warm stable run must send nothing cold');
    }

    public function testMixedWarmReplayKeepsSerialAndForkQueuesIdentical(): void
    {
        $this->requireForkingPool();

        $corpus = $this->makeTempDir('phpdup-s13-mixed-') . '/src';
        $cache  = dirname($corpus) . '/cache';

        // Each arm runs against an IDENTICAL half-warm cache: the fixture is
        // rebuilt (pristine files, cold seed, same two structural stales,
        // same eviction) before every arm, because a run re-caches what went
        // cold - an unrestored second arm would see the first arm's saves,
        // not the fixture the comparison is about.
        $this->seedHalfWarm($corpus, $cache);
        $serial = $this->runPreprocess($corpus, $cache, workers: 1);

        $this->seedHalfWarm($corpus, $cache);
        $sharded = $this->runPreprocess($corpus, $cache, workers: 4);

        $this->assertSame(3, $serial['reused'], 'precondition: two structural stales + seven evictions, three honest snapshots left');
        $this->assertSame(9, $serial['processed'], 'precondition: exactly the nine stale/evicted files go cold');
        $this->assertFalse(WorkerPool::runsSerially(4, 9), 'precondition: the cold list is above the fork floor (early spawn runs)');
        $this->assertSame($serial['projection'], $sharded['projection'],
            'mixed warm/cold replay must stay byte-identical across arms (bucket identity observable through the structural stale marker)');
        $this->assertSame($serial['reused'], $sharded['reused']);
        $this->assertSame($serial['processed'], $sharded['processed']);
    }

    public function testPoisonedEntrySurfacesThroughProbedReplay(): void
    {
        $this->requireForkingPool();

        [$corpus, $cache] = $this->makeCorpus(12);
        $this->runPreprocess($corpus, $cache, workers: 1);   // honest warm cache

        $files = glob($corpus . '/mod*.php') ?: [];
        $this->assertCount(12, $files);

        // Arm the lane-picker: eight evicted snapshots give the stat signal
        // its floor, so the probe pass actually runs. The poison lives on a
        // NOT evicted file whose header stays honest (and whose rewritten
        // snapshot is newer than its source): probe answers 'hit' - the only
        // verdict a hash match may earn - and the parent's load() in the
        // replay walk reads the forged payload and refuses.
        foreach (range(0, 7) as $i) {
            $this->removeCacheEntry($files[$i], $cache);
        }
        $poisoned = $this->forgePoisonedSnapshot($files[9], $cache);
        $this->assertNotNull($poisoned, 'precondition: the forged file carries a per-file snapshot');

        // The laundering paragraph: a probe variant that answered hash-
        // matching files 'cold' would send this file to the worker pool, the
        // run would complete, and the expectation below would go red (the
        // CRITICAL laundering class named by php-dup-finder-shell-011).
        $threw = null;
        try {
            $this->runPreprocess($corpus, $cache, workers: 4);
        } catch (\RuntimeException $e) {
            $threw = $e->getMessage();
        }
        $this->assertNotNull($threw, 'a poison behind a hash-matching header must never complete the run');
        $this->assertMatchesRegularExpression(
            '/phpdup: refusing corrupt block-index cache entry/s',
            $threw,
            'the S12/S19 refusal grammar must reach the caller byte-identical to the serial refusal (parent-side load, no worker prefix): ' . $threw,
        );

        // Fail-closed, not fail-open: the refused run died before any save,
        // so evicting the poisoned snapshot too leaves nine cold files and
        // three honest hits - the probe arm runs clean, and the fully warm
        // replay that follows matches the serial warm replay byte for byte.
        $this->removeCacheEntry($files[9], $cache);
        $afterEvict = $this->runPreprocess($corpus, $cache, workers: 4);
        $this->assertSame(3, $afterEvict['reused'], 'the probe arm runs clean once the poison is gone');
        $this->assertSame(9, $afterEvict['processed'], 'the evicted files parse fresh on the early-spawned pool');

        $serial  = $this->runPreprocess($corpus, $cache, workers: 1);
        $sharded = $this->runPreprocess($corpus, $cache, workers: 4);
        $this->assertSame(12, $serial['reused'], 'precondition: the cache is fully warm again');
        $this->assertSame($serial['projection'], $sharded['projection'],
            'post-incident warm replay equals the serial warm replay byte for byte - the refused run leaves no residue');
    }

    public function testSerialArmKeepsTheVerbatimPreS13Loop(): void
    {
        // The fallback the acceptance demands byte-identity for: workers=1
        // never takes the sharded arm (runsSerially true) and the warm serial
        // replay keeps the historical shape end to end.
        [$corpus, $cache] = $this->makeCorpus(9);
        $this->runPreprocess($corpus, $cache, workers: 1);

        $warm = $this->runPreprocess($corpus, $cache, workers: 1);
        $this->assertSame(9, $warm['reused'], 'every seeded file replays on the serial arm');
        $this->assertSame(0, $warm['processed']);
    }

    public function testEarlySpawnColdBurstMatchesSerialProjection(): void
    {
        $this->requireForkingPool();

        $corpus = $this->makeTempDir('phpdup-s13-burst-') . '/src';
        $cache  = dirname($corpus) . '/cache';

        // The leg-B shape this step exists for: the probe names ten cold
        // files (above the fork floor), so the phase-2b pool SPAWNS before
        // the parent replays its two warm hits and the children parse
        // while the walk runs. Both arms get an identical fixture: a run
        // re-caches whatever went cold, so the fixture is rebuilt between
        // arms (seedHalfWarm doctrine).
        $this->seedColdBurst($corpus, $cache);
        $serial = $this->runPreprocess($corpus, $cache, workers: 1);

        $this->seedColdBurst($corpus, $cache);
        $early = $this->runPreprocess($corpus, $cache, workers: 4);

        $this->assertSame(2, $serial['reused'], 'precondition: two files keep honest snapshots');
        $this->assertSame(10, $serial['processed'], 'precondition: ten cold files ride the pool');
        $this->assertFalse(WorkerPool::runsSerially(4, 10), 'precondition: the cold burst is above the fork floor');

        $this->assertSame($serial['projection'], $early['projection'],
            'early-spawned children + interleaved replay must still hand assignCanonicalIds hits-first-then-cold, exactly like the sequential run');
        $this->assertSame($serial['reused'], $early['reused']);
        $this->assertSame($serial['processed'], $early['processed']);
    }

    public function testProbeVerdictsMatchLoadVerdictsOnAnomalousSnapshots(): void
    {
        $this->requireForkingPool();

        [$corpus, $cache] = $this->makeCorpus(12);
        $this->runPreprocess($corpus, $cache, workers: 1);

        // One anomaly per gate the probe prefix mirrors (plus two extra
        // header shapes), each with its snapshot touched BACKWARDS so the
        // stat lane-picker arms and the probe pass really runs: version,
        // config key, real-but-different file_hash, malformed file_hash,
        // wrong magic, missing header terminator, all-zero file_hash,
        // empty config_key. load() misses every one of them
        // before the blob read and never throws; the probe must agree, or a
        // would-be refusal gets laundered (the probe treats what load throws
        // past as 'hit' BY CONSTRUCTION — this table pins the other
        // direction: every 'cold' the probe names is a path load() also
        // returns null on).
        $files = glob($corpus . '/mod*.php') ?: [];
        $this->assertCount(12, $files);
        $tamper = [
            0 => 'parser_version:parser-v9-not-real',
            1 => 'config_key:s13-not-the-key',
            2 => 'file_hash:' . sha1('not-the-source-bytes'),
            3 => 'file_hash:not-hex-at-all',
            4 => 'MAGIC',
            5 => 'TERMINATOR',
            6 => 'file_hash:' . str_repeat('0', 40),
            7 => 'config_key:',
        ];

        $this->applyTampers($files, $cache, $tamper);
        $serial = $this->runPreprocess($corpus, $cache, workers: 1);
        $this->assertGreaterThanOrEqual(4, $serial['reused'], 'precondition: the untouched snapshots replay');
        $this->assertLessThanOrEqual(8, $serial['processed'], 'precondition: the anomalies are load() misses');

        // The serial arm re-saves the anomalies clean - restore the exact
        // fixture (cold reseed + identical tampers) before the probe arm.
        $this->removeDirectory($cache);
        $this->runPreprocess($corpus, $cache, workers: 1);
        $this->applyTampers($files, $cache, $tamper);

        $probed = $this->runPreprocess($corpus, $cache, workers: 4);
        $this->assertSame($serial['projection'], $probed['projection'],
            'every snapshot the probe calls cold must be exactly a snapshot load() would miss - anomaly parity across the arms');
        $this->assertSame($serial['reused'], $probed['reused']);
        $this->assertSame($serial['processed'], $probed['processed']);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function requireForkingPool(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork transport unavailable on this host');
        }
    }

    /**
     * @return array{projection:string, reused:int, processed:int, skipped:int, errors:int}
     */
    private function runPreprocess(string $corpus, string $cache, int $workers): array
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
        (new PreprocessStage(useCache: true))->run($state, new NullOutput());

        $rows = [];
        foreach ($state->blocks as $b) {
            $rows[] = (string) json_encode([
                $b->id, basename($b->file), $b->range->start, $b->range->end, $b->kind,
                $b->namespace, $b->class, $b->name, $b->structuralHash,
            ]);
        }

        // Balance law (0.6) is asserted here so every test rides it: the
        // forked arm must conserve it exactly like the serial one.
        $this->assertSame(
            count($state->files),
            $state->reusedFiles + $state->processedFiles + $state->skippedFiles + $state->parseErrors,
            'scanned == reused + processed + skipped + errors',
        );

        return [
            'projection' => implode("\n", $rows),
            'reused'     => $state->reusedFiles,
            'processed'  => $state->processedFiles,
            'skipped'    => $state->skippedFiles,
            'errors'     => $state->parseErrors,
        ];
    }

    /**
     * @return array{0:string,1:string} [corpusDir, cacheDir]
     */
    private function makeCorpus(int $count): array
    {
        $base   = $this->makeTempDir('phpdup-s13-');
        $corpus = $base . '/src';
        $cache  = $base . '/cache';
        mkdir($corpus, 0o700, true);
        $this->writeCorpusFiles($corpus, $count);
        return [$corpus, $cache];
    }

    private function writeCorpusFiles(string $corpus, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            // Two functions + a nested closure per file: multi-block files
            // pin the per-file list ordering through the projection.
            file_put_contents($corpus . '/mod' . $i . '.php', <<<PHP
                <?php
                function alpha_{$i}(\$x) { \$y = \$x + {$i}; if (\$y > 2) { return 'a'; } return 'b'; }
                function beta_{$i}(\$x) { \$f = function (\$z) use (\$x) { return \$x * \$z + {$i}; }; return \$f(3); }
                PHP);
        }
    }

    /**
     * Rebuild the half-warm fixture from scratch: pristine files, an empty
     * cache, one serial cold seed, then the same deterministic mutations -
     * two structural stales and seven evictions. That stale SIGHT (nine) is
     * above MIN_PARALLEL_ITEMS, so the sharded arm's lane-picker engages and
     * its nine-file cold list spawns the pool before the three hits replay.
     * Every arm of a cross-arm comparison gets its own invocation, because a
     * run re-caches whatever it processed and the second arm must see the
     * fixture, not the first arm's leftovers.
     */
    private function seedHalfWarm(string $corpus, string $cache): void
    {
        if (!is_dir($corpus)) {
            mkdir($corpus, 0o700, true);
        }
        $this->writeCorpusFiles($corpus, 12);
        $this->removeDirectory($cache);
        $this->runPreprocess($corpus, $cache, workers: 1);   // cold seed: all 12 cached

        $files = glob($corpus . '/mod*.php') ?: [];
        $this->assertCount(12, $files);
        $this->staleStructurally($files[0]);
        $this->staleStructurally($files[1]);
        foreach (range(2, 8) as $i) {
            $this->removeCacheEntry($files[$i], $cache);
        }
    }

    /**
     * Half-warm's mostly-cold sibling: seed all twelve, then structurally
     * stale TEN of them - above MIN_PARALLEL_ITEMS, so the probe's cold
     * list spawns the pool before the parent replays the two hits.
     */
    private function seedColdBurst(string $corpus, string $cache): void
    {
        if (!is_dir($corpus)) {
            mkdir($corpus, 0o700, true);
        }
        $this->writeCorpusFiles($corpus, 12);
        $this->removeDirectory($cache);
        $this->runPreprocess($corpus, $cache, workers: 1);   // cold seed: all 12 cached

        $files = glob($corpus . '/mod*.php') ?: [];
        $this->assertCount(12, $files);
        foreach (range(0, 9) as $i) {
            $this->staleStructurally($files[$i]);
        }
    }

    /** @param array<int,string> $tamper file index => mutation token */
    private function applyTampers(array $files, string $cache, array $tamper): void
    {
        foreach ($tamper as $index => $mutation) {
            $this->tamperSnapshot($files[$index], $cache, $mutation);
        }
    }

    /**
     * Mutate ONE header line of a live snapshot, payload bytes untouched
     * (the length prefix keeps pointing at the same framed blob). Every
     * mutation below names a header-stage gate; load() answers each with a
     * null miss before the blob read, and IndexStore::probe() must answer
     * it the same way - which is what testProbeVerdictsMatchLoadVerdicts
     * checks across the table. Each write then touches the snapshot BACK
     * in time: the mtimeSuggestsStale lane-picker must SEE every tampered
     * file as a stale candidate, or a fully warm table would keep the run
     * on the serial arm and probe nothing.
     */
    private function tamperSnapshot(string $sourceFile, string $cacheDir, string $mutation): void
    {
        $idx = $cacheDir . '/' . sha1($sourceFile) . '.idx';
        $this->assertFileExists($idx, 'precondition: tamper targets a cached file');
        $bytes = (string) file_get_contents($idx);
        $sep   = strpos($bytes, "\n\n");
        $this->assertIsInt($sep, 'precondition: framed snapshot carries its terminator');
        $header = substr($bytes, 0, $sep);
        $rest   = substr($bytes, $sep);

        if ($mutation === 'MAGIC') {
            $tampered = preg_replace('/\APHPDUP-IDX1/', 'PHPDUP-IDX0', $header, 1, $count);
            $this->assertIsString($tampered);
            $this->assertSame(1, $count, 'precondition: magic names the header');
            $this->writeTamperedSnapshot($idx, (string) $tampered . $rest, $sourceFile);
            return;
        }
        if ($mutation === 'TERMINATOR') {
            // Drop the blank-line terminator; the header now runs straight
            // into the framed payload. parseHeader() sees either a
            // malformed line (null -> miss) or, if the blob bytes happen to
            // carry their own blank line, an extended meta block - and BOTH
            // readers share that one code path, so probe/load agreement is
            // what this arm asserts either way.
            $this->writeTamperedSnapshot($idx, $header . "\n" . ltrim($rest, "\n"), $sourceFile);
            return;
        }

        [$key, $value] = explode(':', $mutation, 2);
        $replaced = preg_replace('/^' . preg_quote($key, '/') . ':[^\n]*/m', $key . ':' . $value, $header, 1, $count);
        $this->assertIsString($replaced);
        $this->assertSame(1, $count, 'precondition: tamper key names one header line: ' . $key);
        $this->writeTamperedSnapshot($idx, $replaced . $rest, $sourceFile);
    }

    /** Write a tampered snapshot and set its mtime BELOW the source's. */
    private function writeTamperedSnapshot(string $idx, string $bytes, string $sourceFile): void
    {
        file_put_contents($idx, $bytes);
        $this->assertNotFalse(touch($idx, (int) filemtime($sourceFile) - 30), 'precondition: backwards touch lands');
    }

    /** A stale edit that ADDS a block: the cold replay cannot be confused
     *  with the cached snapshot at the projection level. */
    private function staleStructurally(string $file): void
    {
        $bytes = (string) file_get_contents($file);
        file_put_contents($file, $bytes . "\nfunction s13_extra_marker() { \$q = 1; if (\$q) { return 2; } return 3; }\n");
    }

    /** IndexStore's per-file snapshot path (sha1(sourcePath).idx). */
    private function removeCacheEntry(string $sourceFile, string $cacheDir): void
    {
        $idx = $cacheDir . '/' . sha1($sourceFile) . '.idx';
        if (is_file($idx)) {
            $this->assertTrue(@unlink($idx), 'evicting the snapshot must succeed');
        }
    }

    /**
     * Forge an S12-grammar poison INTO a live snapshot (shell-S19's
     * IndexStoreTest::surgeryBlocks shape): keep the honest header bytes,
     * replace the payload's blocks list with scalars the load leg refuses.
     * Returns the .idx path or null when the file never cached.
     */
    private function forgePoisonedSnapshot(string $sourceFile, string $cacheDir): ?string
    {
        $idx = $cacheDir . '/' . sha1($sourceFile) . '.idx';
        if (!is_file($idx)) {
            return null;
        }
        $bytes  = (string) file_get_contents($idx);
        $sep    = strpos($bytes, "\n\n");
        $this->assertIsInt($sep, 'precondition: framed snapshot carries its terminator');
        $header = substr($bytes, 0, $sep + 2);
        $framed = substr($bytes, $sep + 2);
        $colon  = strpos($framed, ':');
        $this->assertIsInt($colon, 'precondition: framed payload carries its length prefix');
        $blob    = substr($framed, $colon + 1, (int) substr($framed, 0, $colon));
        // sh-27: the warm body is the per-file envelope; open it for the
        // surgery (the bare re-plant under a live header keeps riding the
        // historic screen chain, so the refusal grammar is untouched).
        $inner   = Framing::unwrapBlockFilePayload($blob);
        $this->assertIsString($inner, 'precondition: sh-27 stores carry the envelope prefix');
        $payload = unserialize($inner);
        $this->assertIsArray($payload, 'precondition: the warm payload decodes');

        $payload['blocks'] = ['not-a-block', 42];
        $poison = serialize($payload);
        file_put_contents($idx, $header . strlen($poison) . ':' . $poison);
        return $idx;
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
