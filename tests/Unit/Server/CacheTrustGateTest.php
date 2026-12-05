<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Cli\Command;
use Phpdup\Parsing\AstCache;
use Phpdup\Pipeline\CacheTrustGate;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application;

/**
 * shell-S47 (SEC-RT-05) — the shared engine-006 decision venue.
 *
 * Three legs: (1) the truth table of the folded call, asserted against
 * BOTH the returned decision and the process-wide AstCache flag (the
 * write is unconditional in both directions — no run's decision may
 * survive as ambient state for the next); (2) the moved geometry of
 * residesInScanRoot, pinned directly at the public venue now that every
 * serve dispatcher walks through it (the CLI reflection pin stays green
 * through the delegator in ConfigLoaderTest); (3) the fork-ordering
 * source pins: arming precedes every construction site from which a
 * pcntl_fork worker can be conceived, structurally, in each dispatcher's
 * own body.
 *
 * Venue note: the class under test lives in src/Pipeline/, but the
 * roster-locked sibling lane owns tests/Unit/Pipeline/ right now, so
 * this seat files its evidence beside the serve callers it pins.
 */
final class CacheTrustGateTest extends TestCase
{
    private string $scratch;

    protected function setUp(): void
    {
        $this->scratch = sys_get_temp_dir() . '/phpdup-s47-unit-' . getmypid() . '-' . spl_object_id($this);
        mkdir($this->scratch . '/root', 0o777, true);
        mkdir($this->scratch . '/outside', 0o777, true);
    }

    protected function tearDown(): void
    {
        // Never leak the process-wide arm into the next test.
        AstCache::refuseInRootCacheReads(false);
        self::deleteTree($this->scratch);
    }

    public function testDecisionTruthTableArmsAndClearsTheSharedFlag(): void
    {
        $cwd = getcwd();
        // Daemon-cwd semantics: the relative default cacheDir resolves
        // against the PROCESS cwd, exactly as serve's Config::defaults run does.
        chdir($this->scratch . '/root');
        try {
            $inRoot = Config::defaults([$this->scratch . '/root']);

            // Cache off: nothing to refuse — and the unconditional write
            // must CLEAR a stale ambient arm (the no-ambient law).
            AstCache::refuseInRootCacheReads(true);
            self::assertFalse(CacheTrustGate::refuseInRootCacheReads($inRoot, useCache: false, trusted: false));
            self::assertFalse(AstCache::refusesInRootCacheReads(), 'a cache-off run must never leave the gate armed');

            // Cache on, in-root, untrusted: THE refusal (what serve lacked).
            self::assertTrue(CacheTrustGate::refuseInRootCacheReads($inRoot, useCache: true, trusted: false));
            self::assertTrue(AstCache::refusesInRootCacheReads(), 'the decision must ride the shared flag');

            // Operator opt-in: same cache, same root — legacy reads allowed.
            self::assertFalse(CacheTrustGate::refuseInRootCacheReads($inRoot, useCache: true, trusted: true));
            self::assertFalse(AstCache::refusesInRootCacheReads(), 'trust clears the arm, not just the return value');

            // Cache outside every scan root: the operator's own store —
            // trusted by construction (re-arm first, then flip it back).
            self::assertTrue(CacheTrustGate::refuseInRootCacheReads($inRoot, useCache: true, trusted: false));
            $outside = $this->configWithCacheDir($this->scratch . '/outside/.phpdup-cache');
            self::assertFalse(CacheTrustGate::refuseInRootCacheReads($outside, useCache: true, trusted: false),
                'an out-of-root cache must not be refused (parity with the analyze door)');
            self::assertFalse(AstCache::refusesInRootCacheReads());

            // Empty cacheDir: the folded clause disarms — nothing reads disk.
            $noCache = $this->configWithCacheDir('');
            self::assertFalse(CacheTrustGate::refuseInRootCacheReads($noCache, useCache: true, trusted: false));
            self::assertFalse(AstCache::refusesInRootCacheReads());
        } finally {
            chdir((string)$cwd);
        }
    }

    public function testResidesInScanRootGeometryAtTheSharedVenue(): void
    {
        $root = $this->scratch . '/root';
        self::assertTrue(CacheTrustGate::residesInScanRoot($root . '/.phpdup-cache', [$root]), 'nested below the root');
        self::assertTrue(CacheTrustGate::residesInScanRoot($root, [$root]), 'cache dir EQUAL to the root');
        self::assertFalse(CacheTrustGate::residesInScanRoot($root . 'x/.phpdup-cache', [$root]),
            'the sibling-prefix trap: /rootx must never prefix-match /root');
        self::assertFalse(CacheTrustGate::residesInScanRoot($root . '/.phpdup-cache', [$this->scratch . '/outside']),
            'nothing nested under a foreign root');
        self::assertTrue(CacheTrustGate::residesInScanRoot($root . '/.phpdup-cache', ['', $this->scratch . '/outside', $root]),
            "empty roots are skipped; a later root still matches");
        self::assertFalse(CacheTrustGate::residesInScanRoot($root . '/.phpdup-cache', []), 'no roots, no refusal');
    }

    /**
     * Fork-ordering proof, structural: the ONLY pcntl_fork sites in the
     * pipeline live inside stage ITERATION, so writing the flag before
     * the pipeline is CONSTRUCTED is before every possible fork. Pin it
     * per dispatcher body — a mutant that moves the arm after the roster
     * construction (or after the dispatch call on the CLI) flips RED.
     */
    public function testDispatchersArmBeforeEveryForkCapableConstruction(): void
    {
        $admit = self::methodSource(Command::class, 'admitAnalysis');
        self::assertGreaterThan(
            -1,
            strpos($admit, 'CacheTrustGate::refuseInRootCacheReads'),
            'the analyze door routes through the shared venue'
        );

        $execute = self::methodSource(Command::class, 'execute');
        self::assertLessThan(
            strpos($execute, '$this->dispatch('),
            strpos($execute, '$this->admitAnalysis('),
            'arming happens at admission, before dispatch builds and runs any pipeline'
        );

        $dispatch = self::methodSource(Command::class, 'dispatch');
        self::assertLessThan(
            strpos($dispatch, 'new WatchRunner('),
            strpos($dispatch, 'refuseInRootCacheReads'),
            'the watch branch speaks the door-side arm (its own text names it) before launching the loop'
        );

        $sync = self::methodSource(Application::class, 'runAnalyze');
        $syncArm = strpos($sync, 'CacheTrustGate::refuseInRootCacheReads');
        self::assertGreaterThan(-1, $syncArm, 'the sync serve leg arms');
        self::assertLessThan(strpos($sync, 'new PipelineState('), $syncArm,
            'before the state exists — hence before any stage, any pool, any fork');
        self::assertLessThan(strpos($sync, 'analysisPipeline('), $syncArm,
            'before the once-S84 shared driver is even built');

        $async = self::methodSource(AnalysisWorker::class, 'executeJob');
        $asyncArm = strpos($async, 'CacheTrustGate::refuseInRootCacheReads');
        self::assertGreaterThan(-1, $asyncArm, 'the worker leg derives per frame');
        self::assertLessThan(strpos($async, 'new PipelineState('), $asyncArm,
            'per-frame derivation precedes the frame pipeline (sync-fork children inherit it too)');
    }

    /** A Config whose cacheDir is exactly $dir, admitted through the root-config door. */
    private function configWithCacheDir(string $dir): Config
    {
        $cfg = $this->scratch . '/cfg-' . md5($dir) . '.json';
        file_put_contents($cfg, json_encode(['cache_dir' => $dir]) ?: '{}');

        return (new ConfigLoader())->load(paths: [$this->scratch . '/root'], configFile: $cfg);
    }

    // ---- helpers (mirroring the ConfigLoaderTest e2e idiom) ----

    /**
     * @param class-string $class
     */
    private static function methodSource(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $file = (string)$reflection->getFileName();
        $lines = file($file);
        self::assertIsArray($lines, 'source of ' . $file . ' must be readable for the ordering pin');

        return implode('', array_slice(
            $lines,
            (int)$reflection->getStartLine() - 1,
            (int)$reflection->getEndLine() - (int)$reflection->getStartLine() + 1
        ));
    }

    private static function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::deleteTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
