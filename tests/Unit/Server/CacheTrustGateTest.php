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
     * E-09 (once-023): the fold-compare pins for Windows spellings, both
     * arms injected — the Rule-5 caveat demands string-level proof on the
     * Linux runner, so `$windowsSemantics` is the platform seam the step
     * names. Windows arm: spelling drift may never ADMIT a planted cache
     * (every drift of one true location returns the same in-root verdict).
     * POSIX arm: case and backslash are ordinary bytes — two case-distinct
     * spellings are two distinct dirs and must NOT fuse (the once-S40
     * matching law; the fold never refuses an honest POSIX cache).
     */
    public function testWindowsSpellingsFoldOnlyUnderWindowsTruth(): void
    {
        $drift = [
            'C:\\proj\\.phpdup-cache',
            'c:\\PROJ\\.PHPDUP-CACHE',
            'C:\\PROJ\\.PhpDup-Cache',
        ];
        foreach ($drift as $spelling) {
            self::assertTrue(CacheTrustGate::residesInScanRoot($spelling, ['C:\\proj'], windowsSemantics: true),
                "{$spelling} is the same directory as C:\\proj under Windows semantics — refusal must fire");
        }
        self::assertTrue(
            CacheTrustGate::residesInScanRoot('C:\\proj\\.phpdup-cache', ['c:\PROJ'], windowsSemantics: true),
            'a root spelled in the other case folds to the same prefix too'
        );
        self::assertTrue(CacheTrustGate::residesInScanRoot('C:\\proj', ['C:\\PROJ'], windowsSemantics: true),
            'dir-equal geometry survives the fold');
        self::assertFalse(
            CacheTrustGate::residesInScanRoot('C:\\projx\\.phpdup-cache', ['C:\\proj'], windowsSemantics: true),
            'the sibling-prefix trap keeps its teeth under the fold'
        );
        self::assertFalse(
            CacheTrustGate::residesInScanRoot('D:\\proj\\.phpdup-cache', ['C:\\proj'], windowsSemantics: true),
            'a different volume never fuses across the fold'
        );

        // POSIX arm: the gate's verdicts stay byte-exact — the fold must
        // not refuse honest case-distinct caches, and Windows spellings
        // are ordinary relative filenames here.
        self::assertFalse(CacheTrustGate::residesInScanRoot('/PROJ/.phpdup-cache', ['/proj'], windowsSemantics: false));
        self::assertFalse(CacheTrustGate::residesInScanRoot('c:\\PROJ\\.PHPDUP-CACHE', ['C:\\proj'], windowsSemantics: false));
        // The seam's default is the running host's truth — host-agnostic
        // pin (a verdict-level pin here would flip on a Windows runner):
        $seam = new \ReflectionMethod(CacheTrustGate::class, 'hostHasWindowsSemantics');
        self::assertSame(DIRECTORY_SEPARATOR === '\\', $seam->invoke(null),
            'the omitted seam follows the platform, never ambient state');
    }

    /**
     * E-09 drive-letter/UNC leg: a COLD Windows root (nothing on the
     * runner's disk — realpath misses, the lexical walk owns the answer)
     * must resolve as absolute, not join onto the cwd, or the gate can
     * never prefix-match it. UNC keeps its doubled authority prefix so a
     * relative `srv/share/...` spelling cannot collapse onto the identity.
     */
    public function testLexicalJoinWindowsArm(): void
    {
        self::assertSame('C:/proj/new', CacheTrustGate::lexicalJoin('C:\\proj\\new', 'D:\\work', windowsSemantics: true),
            'a cold drive root is absolute — no cwd join');
        self::assertSame('D:/work/rel/cache', CacheTrustGate::lexicalJoin('rel\\cache', 'D:\\work', windowsSemantics: true),
            'a relative spelling still joins the (folded) cwd');
        self::assertSame('C:/proj/up', CacheTrustGate::lexicalJoin('C:\\proj\\x\\..\\up', 'C:\\', windowsSemantics: true),
            'segment walking rides the drive arm too');
        self::assertSame('C:/', CacheTrustGate::lexicalJoin('C:\\', 'D:\\work', windowsSemantics: true),
            'the volume root itself keeps a trailing-slash form that prefix-matches');
        self::assertSame('//srv/share/cache', CacheTrustGate::lexicalJoin('\\\\srv\\share\\cache', 'D:\\work', windowsSemantics: true),
            'UNC keeps its doubled authority prefix');
        self::assertTrue(CacheTrustGate::residesInScanRoot('\\\\srv\\share\\.phpdup-cache', ['\\\\srv\\share'], windowsSemantics: true));
        self::assertFalse(CacheTrustGate::residesInScanRoot('srv\\share\\.phpdup-cache', ['\\\\srv\\share'], windowsSemantics: true),
            'the relative srv/share join under D:\\ must not collapse onto the UNC identity');
        self::assertTrue(CacheTrustGate::residesInScanRoot('C:\\proj\\.phpdup-cache', ['C:\\'], windowsSemantics: true),
            'a cache anywhere under the volume root is in-root');

        // POSIX arm: the historical join — byte-for-byte.
        self::assertSame('/cwd/rel', CacheTrustGate::lexicalJoin('rel', '/cwd', windowsSemantics: false));
        self::assertSame('/abs/x', CacheTrustGate::lexicalJoin('/abs/x', '/cwd', windowsSemantics: false));
        self::assertSame('/C: \\weird name', CacheTrustGate::lexicalJoin('C: \\weird name', '/', windowsSemantics: false),
            'a Windows-looking spelling is one ordinary relative filename on POSIX');
    }

    /**
     * E-09 "via UserPath's recogniser" law: the drive clause the gate
     * admits is the SAME literal that lives in UserPath::isAbsolute (the
     * eng-17-era scheme law). UserPath is outside this step's lock and its
     * recogniser is private (and cwd-bound by contract), so the grammar
     * rides as a copied literal — pinned against drift here at the string
     * level, which is all Rule-5's no-Windows-host caveat can demand.
     */
    public function testDriveGrammarStaysInStepWithTheUserPathRecogniser(): void
    {
        $needle = <<<'PHP'
'#^[A-Za-z]:[/\\\\]#'
PHP;
        $gate = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Pipeline/CacheTrustGate.php');
        $recogniser = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Util/UserPath.php');
        self::assertStringContainsString($needle, $gate,
            'the trust gate must speak the recogniser grammar verbatim');
        self::assertStringContainsString($needle, $recogniser,
            'if UserPath changed the drive clause, this pin demands CacheTrustGate re-derive in step');
    }

    /**
     * sh-18 (shell-018, merged shell-PHP-011 + SHELL-SEC-004): an
     * undecidable getcwd() used to answer FALSE from residesInScanRoot —
     * "outside every root" as a GUESS — so the folded gate rode that
     * ignorance into the ambient no-refusal and a planted in-root decoy
     * served its blobs on a host whose cwd the kernel cannot name. The
     * predicate now fails CLOSED: undecidable is booked AS in-root.
     * Deterministic on every platform through the $cwdProvider seam (the
     * E-34 $jobDeathProbe discipline: the seam overrides the getcwd() READ
     * only; geometry and the E-09 fold legs stay unseamed, and production
     * omits the seam entirely).
     */
    public function testUndecidableCwdFailsClosedAtTheVenueAndTheFold(): void
    {
        $dead = static fn (): string|false => false;

        // The predicate leg: even an unmistakably EXTERNAL spelling answers
        // in-root while the cwd cannot be resolved — the D3 posture flip,
        // decided in-step as "return true" because the recovery door
        // (--trust-in-root-cache) already folds AHEAD of this predicate,
        // so booking the guess as in-root costs an operator one flag,
        // never a silent poisoning.
        self::assertTrue(CacheTrustGate::residesInScanRoot('/definitely/outside/cache', ['/root'], cwdProvider: $dead),
            'an undecidable cwd must never be read as "outside the scan root"');

        // Geometry otherwise untouched: the SAME external row with a live
        // cwd stays outside (no refusal) — the cure moves only the false leg.
        self::assertFalse(
            CacheTrustGate::residesInScanRoot($this->scratch . '/outside/.phpdup-cache', [$this->scratch . '/root']),
            'with a decidable cwd the honest out-of-root verdict is unchanged'
        );

        // Ordering with the E-09 arms: fail-closed PRECEDES the fold, so a
        // cross-drive external spelling refuses on the Windows arm too —
        // the getcwd-false shape is platform-independent; the arms compose,
        // they do not compete.
        self::assertTrue(
            CacheTrustGate::residesInScanRoot('D:\\proj\\.phpdup-cache', ['C:\\proj'], windowsSemantics: true, cwdProvider: $dead),
            'an undecidable cwd refuses before any fold leg is consulted'
        );

        // The fold venue: the refusal fires and rides the shared flag;
        // the trusted opt-in admits; the cache-off clause keeps its teeth.
        $outside = $this->configWithCacheDir($this->scratch . '/outside/.phpdup-cache');
        self::assertTrue(CacheTrustGate::refuseInRootCacheReads($outside, useCache: true, trusted: false, cwdProvider: $dead));
        self::assertTrue(AstCache::refusesInRootCacheReads(), 'the fail-closed decision must ride the shared flag');
        self::assertFalse(
            CacheTrustGate::refuseInRootCacheReads($outside, useCache: true, trusted: true, cwdProvider: $dead),
            '--trust-in-root-cache still admits under an undecidable cwd'
        );
        self::assertFalse(AstCache::refusesInRootCacheReads());
        self::assertFalse(
            CacheTrustGate::refuseInRootCacheReads($outside, useCache: false, trusted: false, cwdProvider: $dead),
            'a cache-off run has nothing to refuse, cwd or no cwd'
        );
        self::assertFalse(AstCache::refusesInRootCacheReads());
    }

    /**
     * sh-18 integration leg, no seam: the REAL broken-cwd flow — chdir
     * into a scratch directory and delete it from under the process (on
     * Linux rmdir may eat its own cwd), so PHP's getcwd() genuinely
     * returns false on the host, exactly how a daemon whose working
     * directory was reaped keeps running. On hosts that refuse the
     * deletion (Windows) the leg skips honestly; the seam pin above owns
     * the cross-platform proof either way.
     */
    public function testRealDeletedWorkingDirectoryFailsClosedThroughTheFold(): void
    {
        $prior = getcwd();
        self::assertIsString($prior, 'the suite must start from a resolvable cwd');

        $gone = $this->scratch . '/cwd-gone';
        mkdir($gone, 0o777, true);
        chdir($gone);
        if (!@rmdir($gone)) {
            chdir($prior);
            self::markTestSkipped('host refuses to delete its own working directory — no live broken-cwd shape here');
        }
        try {
            if (getcwd() !== false) {
                self::markTestSkipped('host keeps a resolvable cwd after deletion — nothing to pin at the live leg');
            }

            // The relative default on a host that cannot name its cwd:
            // the poisoning posture, resolved nowhere — refused, and the
            // flag rides (recoverable cold run, never a silent accept).
            $inRoot = Config::defaults([$this->scratch . '/root']);
            self::assertTrue(CacheTrustGate::refuseInRootCacheReads($inRoot, useCache: true, trusted: false));
            self::assertTrue(AstCache::refusesInRootCacheReads());

            // D3 posture flip, LIVE: the absolute out-of-root store that
            // previously read "external cache, proceed" now refuses too —
            // while the cwd is undecidable the gate cannot tell the two
            // apart, so it books the safe answer.
            $outside = $this->configWithCacheDir($this->scratch . '/outside/.phpdup-cache');
            self::assertTrue(
                CacheTrustGate::refuseInRootCacheReads($outside, useCache: true, trusted: false),
                'an external-spelled cache refuses while the cwd is undecidable'
            );

            // The recovery door, live: --trust-in-root-cache still admits
            // (pre-fix a broken-cwd run was ALREADY "not refusing", so
            // this arm alone would not catch a regression — the two rows
            // above carry the teeth).
            self::assertFalse(CacheTrustGate::refuseInRootCacheReads($outside, useCache: true, trusted: true));
            self::assertFalse(AstCache::refusesInRootCacheReads());
        } finally {
            chdir($prior);
        }
    }

    /**
     * sh-18 prose-retirement belt (the E-09 grep-pin idiom): the stale
     * comment licensed the fail-open reading itself — "cannot resolve the
     * relative default; fail open (no refusal)". The cure replaces that
     * line with the fail-closed contract; pin the old prose OUT so a
     * future re-format cannot quietly restore the leg it named.
     */
    public function testFailOpenProseIsRetiredFromTheGateSource(): void
    {
        $gate = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Pipeline/CacheTrustGate.php');
        self::assertStringNotContainsString('fail open', $gate,
            'sh-18: the undecidable-cwd leg carries the fail-CLOSED contract — the retired prose must not creep back');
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
