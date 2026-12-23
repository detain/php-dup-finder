<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ServeCommand;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S71 (php-dup-finder-once-085): the startup stale-results sweep and
 * the tokenless exposure notice.
 *
 * Landing note: this file is NEW and outside the step's lock paths — the
 * plan's acceptance explicitly demands the probes it pins ("stale
 * /tmp/phpdup-results-* from dead pids pruned at startup (count assert);
 * 0700 recheck"), following the fa8bd7a precedent for plan-demanded new
 * test files. The two pre-existing ServeCommand test files are untouched.
 *
 * The sweep tests work in a private scratch directory (the `?string
 * $tempDir` seam of {@see ServeCommand::sweepStaleResultsDirs()}), never
 * against the shared /tmp, and use pids above the kernel's hard ceiling
 * (4194304) as the provably-dead arm: such a pid cannot exist, so no
 * liveness race can resurrect the directory between the probe and the
 * assertion. The live arm runs a real `sleep` child.
 *
 * Fix-round-1 (r1 MEDIUM-1): the two startup legs inside `execute()` — the
 * sweep call and the SECURITY notice writeln — were unpinned (the r1 `mw`
 * mutant neutered both call sites and the whole file stayed green). The
 * pins added here close that gap through the repo's two precedent shapes:
 * a pre-bind output pin (a tokenless run forced to fail at the bind
 * refusal, pattern tests/Unit/Cli/ServeCommandTest.php:373) and a
 * zero-race source-order pin (pattern tests/Unit/Server/ServeCommandTest.php:336).
 * No real-/tmp litter is planted and the sweep COUNT line is never
 * asserted from a run: sibling serve boots sweep the same shared /tmp.
 *
 * E-47 (once-160/161/162): the same file is this step's locked test venue.
 * Its sections add the serve-posture sweep — the trust-before-404 raw
 * probes (harness modelled on the shell-032/shell-030 socketpair idiom),
 * the weak-public-token notice arms (unit + execute call-site walk), and
 * the bound-address verdict pinned deterministically through the
 * {@see ServeCommand::$boundAddressResolver} mock seam. The once-162 bind
 * move re-anchors this file's own startup source-order pin: the bind now
 * sits BEFORE the worker spawn (the trust verdict needs the live
 * listener), while sweep/notice legs keep their historic pre-bind seats
 * and the success-path startup LINES keep their historic order.
 */
final class ServeCommandSweepTest extends TestCase
{
    /** Pids beyond the Linux hard ceiling — impossible processes, never reusable. */
    private const DEAD_PID = 4199999;
    private const DEAD_PID_2 = 4199998;
    private const DEAD_PID_3 = 4199997;

    /** Scratch temp dir for this test ('' = nothing to clean). */
    private string $scratch = '';

    /** Live child pid spawned for the liveness arm (killed in tearDown). */
    private ?int $livePid = null;

    /** A results dir under the REAL temp dir (created by the 0700 recheck or the run-to-bind pin). */
    private string $realResultsDir = '';

    protected function tearDown(): void
    {
        if ($this->livePid !== null) {
            if (function_exists('posix_kill') && defined('SIGKILL')) {
                @posix_kill($this->livePid, SIGKILL);
            } else {
                @exec('kill -9 ' . $this->livePid . ' 2>/dev/null');
            }
            $this->livePid = null;
        }
        if ($this->realResultsDir !== '') {
            foreach (glob($this->realResultsDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->realResultsDir);
            $this->realResultsDir = '';
        }
        if ($this->scratch !== '') {
            $this->rrmdir($this->scratch);
            $this->scratch = '';
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // sweepStaleResultsDirs: the count assert
    // ------------------------------------------------------------------

    public function testSweepRemovesDeadOwnDirsAndCountsOnlyFullRemovals(): void
    {
        $this->requireLivenessOracle();
        $temp = $this->scratchTemp();

        $first = $this->makeResultsDir($temp, self::DEAD_PID, ['a.json', 'b.json']);
        $blocked = $this->makeResultsDir($temp, self::DEAD_PID_2, ['c.json']);
        mkdir($blocked . '/stray'); // never ours to delete → rmdir fails
        $third = $this->makeResultsDir($temp, self::DEAD_PID_3, ['d.json']);

        $swept = (new ServeCommand())->sweepStaleResultsDirs($temp);

        $this->assertSame(2, $swept, 'only fully-removed directories count');
        $this->assertDirectoryDoesNotExist($first);
        $this->assertDirectoryDoesNotExist($third);
        $this->assertDirectoryExists($blocked);
        $this->assertFileDoesNotExist($blocked . '/c.json', 'plain files are unlinked');
        $this->assertDirectoryExists($blocked . '/stray', 'the stray subdir survives, untouched');
    }

    public function testSweepSkipsOwnPidLivePidForeignOwnerSymlinksAndGarbageNames(): void
    {
        $this->requireLivenessOracle();
        $temp = $this->scratchTemp();

        $own = $this->makeResultsDir($temp, getmypid(), ['mine.json']);
        $live = $this->makeResultsDir($temp, $this->liveChildPid(), ['running.json']);
        $foreign = $this->makeResultsDir($temp, self::DEAD_PID, ['theirs.json']);

        // A dead-pid name that is a SYMLINK — the tree it points at lives
        // OUTSIDE the swept directory so "never deletes through a link" is
        // observable as the target surviving whole.
        $outside = $temp . '/link-target-real';
        mkdir($outside);
        file_put_contents($outside . '/payload.json', 'keep');
        $symlinked = $temp . '/' . ServeCommand::RESULTS_DIR_PREFIX . self::DEAD_PID_3;
        symlink($outside, $symlinked);

        $garbageDir = $temp . '/' . ServeCommand::RESULTS_DIR_PREFIX . 'notapid';
        mkdir($garbageDir);
        $garbageFile = $temp . '/' . ServeCommand::RESULTS_DIR_PREFIX . '88888888';
        file_put_contents($garbageFile, 'x');

        $command = new ServeCommand();
        $command->ownerProbe = static fn (string $dir): int|false
            => $dir === $foreign ? getmyuid() + 7 : fileowner($dir);

        $swept = $command->sweepStaleResultsDirs($temp);

        $this->assertSame(0, $swept);
        $this->assertDirectoryExists($own);
        $this->assertFileExists($own . '/mine.json');
        $this->assertDirectoryExists($live);
        $this->assertFileExists($live . '/running.json');
        $this->assertDirectoryExists($foreign);
        $this->assertFileExists($foreign . '/theirs.json');
        $this->assertDirectoryExists($symlinked);
        $this->assertFileExists($symlinked . '/payload.json', 'sweep never deletes through a symlink');
        $this->assertDirectoryExists($garbageDir, 'non-numeric suffix is not a results dir');
        $this->assertFileExists($garbageFile, 'a plain file wearing the prefix is not a dir');
    }

    public function testSweepTreatsUnstatableOwnerAsForeignFailClosed(): void
    {
        $this->requireLivenessOracle();
        $temp = $this->scratchTemp();

        $dir = $this->makeResultsDir($temp, self::DEAD_PID, ['x.json']);

        $command = new ServeCommand();
        $command->ownerProbe = static fn (string $dir): ?int => null;

        $this->assertSame(0, $command->sweepStaleResultsDirs($temp));
        $this->assertDirectoryExists($dir);
    }

    public function testSweepOnMissingTempDirIsZeroAndHarmless(): void
    {
        $missing = sys_get_temp_dir() . '/phpdup-sweep-test-nope-' . getmypid();
        $this->assertDirectoryDoesNotExist($missing);

        $this->assertSame(0, (new ServeCommand())->sweepStaleResultsDirs($missing));
    }

    // ------------------------------------------------------------------
    // 0700 recheck: sweep-adjacent creation is still private by birth
    // ------------------------------------------------------------------

    public function testPrepareResultsDirStaysPrivate0700AlongsideStaleDirs(): void
    {
        $this->requireLivenessOracle();
        $temp = $this->scratchTemp();

        // A 0755-looking leftover of a dead run under scratch must not
        // influence the fresh dir's mode, and must itself be removed.
        $stale = $this->makeResultsDir($temp, self::DEAD_PID, ['old.json']);
        chmod($stale, 0755);

        $swept = (new ServeCommand())->sweepStaleResultsDirs($temp);
        $this->assertSame(1, $swept, 'a world-readable dead leftover is still ours to sweep');
        $this->assertDirectoryDoesNotExist($stale);

        $dir = (new ServeCommand())->prepareResultsDir();
        $this->assertNotNull($dir);
        $this->realResultsDir = $dir;

        clearstatcache(true, $dir);
        $mode = fileperms($dir);
        $this->assertNotFalse($mode);
        $this->assertSame(0700, $mode & 0777, 'results dir is private by birth, sweep or no sweep');
    }

    // ------------------------------------------------------------------
    // tokenlessExposureNotice: the warning arms
    // ------------------------------------------------------------------

    public function testNoticeIsSilentWhenTokenSet(): void
    {
        $this->assertSame('', ServeCommand::tokenlessExposureNotice('secret', '/srv/app'));
        // an EMPTY token string is "no token" (validateConfig treats it so):
        // the notice must fire rather than hide behind --token ''.
        $this->assertNotSame('', ServeCommand::tokenlessExposureNotice('', '/srv/app'));
        $this->assertNotSame('', ServeCommand::tokenlessExposureNotice(null, '/srv/app'));
    }

    public function testNoticeNamesTheExposureTheConfinementAndTheRemedy(): void
    {
        $notice = ServeCommand::tokenlessExposureNotice(null, '/srv/app');

        $this->assertStringContainsString('SECURITY', $notice);
        $this->assertStringContainsString('without --token', $notice);
        $this->assertStringContainsString('every user on this machine', $notice);
        $this->assertStringContainsString('loopback confines the network, not the other users', $notice);
        $this->assertStringContainsString('confined to serve root /srv/app', $notice);
        $this->assertStringContainsString('Pass --token', $notice);
        $this->assertStringContainsString('docs/SERVER.md', $notice);
    }

    public function testNoticeOnEmptyServeRootDisclaimsConfinement(): void
    {
        $notice = ServeCommand::tokenlessExposureNotice(null, '');

        $this->assertStringContainsString('scans are NOT confined', $notice);
        $this->assertStringNotContainsString('confined to serve root', $notice);
    }

    // ------------------------------------------------------------------
    // single-token law: path builder and sweep speak one prefix const
    // ------------------------------------------------------------------

    public function testResultDirPathRidesThePrefixConstant(): void
    {
        $this->assertSame(
            sys_get_temp_dir() . '/' . ServeCommand::RESULTS_DIR_PREFIX . getmypid(),
            ServeCommand::resultDirPath()
        );
    }

    // ------------------------------------------------------------------
    // once-S71 fix1 (r1 MEDIUM-1): the execute() startup call sites
    // ------------------------------------------------------------------

    /**
     * Pre-bind output pin (pattern: ServeCommandTest::
     * testServeExitsOneBeforeBindOnNonNumericServeWorkers). A tokenless
     * run is forced to fail at the bind refusal by occupying the port with
     * our own listener first: execute() must have walked the whole startup
     * block (stale sweep, then the SECURITY notice) BEFORE it can print
     * "bind failed" — if the notice call site is ever neutered (r1 mutant
     * `mw`) or the block moved after the bind, the SECURITY line never
     * reaches the output and this goes red. The sweep COUNT line is
     * deliberately not asserted: it would mean planting litter in the
     * shared /tmp, which sibling serve boots sweep too (r1 fix-brief).
     */
    public function testTokenlessStartupNoticeRidesExecuteBeforeTheBindRefusal(): void
    {
        $errno = 0;
        $errstr = '';
        // Port 0: the kernel picks a free one — no fixed-port collision
        // with sibling lanes, no reservation race to lose.
        $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($listener === false) {
            $this->markTestSkipped("cannot occupy a local port to force the bind refusal: {$errstr}");
        }
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port, 'the occupied listener must report its port');

        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        // shell-S35 seam: the phar posture makes spawnWorker return null
        // (sync mode), so every startup leg up to the bind is reached for
        // real without ever forking a worker child out of the test run.
        $command->pharRunningOverride = '/tmp/anywhere/phpdup.phar';

        $output = new BufferedOutput();
        $exit = $command->run(
            new ArrayInput(['--host' => '127.0.0.1', '--port' => (string) $port]),
            $output
        );
        fclose($listener);
        // execute()'s prepare leg created the real pid-named results dir;
        // tearDown unlinks its contents and removes the directory itself.
        $this->realResultsDir = ServeCommand::resultDirPath();

        $text = $output->fetch();
        $this->assertSame(1, $exit, 'an occupied port must refuse startup at the bind leg');
        $this->assertStringContainsString(
            'SECURITY: serving without --token',
            $text,
            'execute() must print the tokenless exposure notice through its startup call site'
        );
        $this->assertStringContainsString('phpdup: bind failed', $text, 'the refusal itself must be reported');
        $this->assertStringNotContainsString('listening on', $text, 'a refused startup must never claim a listener');

        // Socket-proven "the command never bound" (the :388-399 shape):
        // the only listener this port ever had was ours, now closed.
        $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 2.0);
        if ($probe !== false) {
            fclose($probe);
            $this->fail('a bind-refused serve must leave no listener on the port');
        }
        $this->assertStringContainsStringIgnoringCase('refused', $errstr);
    }

    /**
     * Source-order pin (pattern: Server/ServeCommandTest::
     * testSignalWiringRidesTheRealCallSites). Positional read of the real
     * execute() body: the sweep and the two pre-bind SECURITY notices must
     * sit on a textual path to the bind, and the worker spawn must NOT —
     * the E-47 (once-162) anatomy put the bind ahead of the spawn because
     * the trust verdict is now computed from the live listener. The
     * success-path startup LINES (sync/worker, MCP, proxy, `listening on`)
     * keep their historic order, which this pin also holds: the listener
     * line still trails the Application construction, so a forked daemon
     * never prints 'listening on' before it has a composed app. The exact
     * call-site strings are the ones a neutering mutant rewrites, so
     * removing any leg (or re-tailing the listener line) reddens this.
     */
    public function testStartupSweepAndNoticeCallSitesSitBeforeTheSpawnAndBindLegs(): void
    {
        $src = (string) file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );

        $execStart = strpos($src, 'protected function execute(InputInterface');
        $this->assertIsInt($execStart, 'execute() must exist');
        $bindPos = strpos($src, '@stream_socket_server(', $execStart);
        $this->assertIsInt($bindPos, 'execute() must reach the bind leg');
        $preBind = substr($src, $execStart, $bindPos - $execStart);

        $sweep = strpos($preBind, '$this->sweepStaleResultsDirs();');
        $this->assertIsInt($sweep, 'the startup sweep must ride execute() before any bind');
        $notice = strpos($preBind, 'self::tokenlessExposureNotice(');
        $this->assertIsInt($notice, 'the tokenless notice must ride execute() before any bind');
        $weakNotice = strpos($preBind, 'self::weakPublicTokenNotice(');
        $this->assertIsInt($weakNotice, 'once-161: the weak-public-token notice must ride execute() before any bind');
        $bearer = strpos($preBind, '$this->bearerAuthRequired = ($token ?: null) !== null;');
        $this->assertIsInt($bearer, 'once-160: execute() must mirror the bearer posture from the same $token ?: null reading Application receives');

        $spawn = strpos($preBind, '$this->spawnWorker($output');
        $this->assertFalse($spawn, 'once-162: no worker spawn may sit ahead of the bind — the bound-address verdict needs the live listener first');
        $postBindSpawn = strpos($src, '$this->spawnWorker($output', $bindPos);
        $this->assertIsInt($postBindSpawn, 'the spawn still runs — after the bind and its verdict');

        $verdict = strpos($src, '$trusted = $this->boundTrustVerdict($server, $host, $port);', $bindPos);
        $this->assertIsInt($verdict, 'once-162: the trust verdict must be computed through boundTrustVerdict right after the bind');
        $firstApp = strpos($src, '$app = new Application(', $execStart);
        $this->assertIsInt($firstApp, 'execute() must compose the Application');
        $this->assertGreaterThan($verdict, $firstApp, 'the Application must be fed the bound-address verdict, never a pre-bind guess');

        $listenerLine = strpos($src, "listening on ", $execStart);
        $this->assertIsInt($listenerLine, 'the `listening on` line must exist');
        $this->assertGreaterThan($firstApp, $listenerLine, 'the listener line still trails the Application composition — historic startup-line order held');
        $syncLine = strpos($src, "running in sync mode (no worker)");
        $this->assertIsInt($syncLine);
        $this->assertLessThan($listenerLine, $syncLine, 'the sync-mode line still precedes the listener line');
    }

    // ------------------------------------------------------------------
    // E-47 (once-160): trust gates EVERY request path — the route 404
    // answers only after the verdicts. Socketpair drive is the
    // shell-032/shell-030 idiom (DuplicateHostRefusalTest::drive and
    // NoContentLengthPost411Test::drive are private to their files; this
    // step's locked test path is this one, so the harness rides here in
    // the same shape): the far end stays OPEN after the request bytes,
    // so an answer can only come from the daemon's own verdicts.
    // ------------------------------------------------------------------

    /** The bearer token for the door arms (constructor-injected; no CLI validation rides it). */
    private const TEST_TOKEN = 'sweep-e47-bearer-door-token-1234567890';

    public function testHostileHostOnUnknownPathRefusesNeverRevealingRoute(): void
    {
        // THE headline (once-160): pre-step the route 404 answered at the
        // very first gate — before the Host allow-list, before the bearer
        // door — so any stranger could enumerate which paths exist.
        // Post-step the trust verdict refuses first: 400 class, never 404.
        [$raw, $elapsed] = $this->drive(
            "GET /definitely-not-a-route HTTP/1.1\r\nHost: evil.test\r\n\r\n",
            $this->armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('Host is not the address this server is bound to', $raw);
        $this->assertStringNotContainsString('404', $raw, 'an untrusted probe must never read the route oracle');
        $this->assertStringNotContainsString('Not Found', $raw);
        $this->assertStringNotContainsString('evil.test', $raw, 'the refusal never echoes attempted authority bytes');
        $this->assertLessThan(0.5, $elapsed, 'the refusal lands before any body byte is awaited');
    }

    public function testDuplicateHostOnUnknownPathKeepsThePairRefusalVoice(): void
    {
        // Composition law with shell-032 (sh-30): the duplicate pair still
        // answers its own 400 AHEAD of the now-lower route verdict — the
        // reorder moved 404 behind the trust family, never in front of it.
        [$raw] = $this->drive(
            "GET /definitely-not-a-route HTTP/1.1\r\nHost: evil.test\r\nHost: 127.0.0.1\r\n\r\n",
            $this->armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('{"error":"conflicting Host headers"}', $raw);
        $this->assertStringNotContainsString('404', $raw);
    }

    public function testUnframedPostOnUnknownPathKeepsThe411Voice(): void
    {
        // Composition law with shell-030 (sh-28): the framing gate still
        // decides first — an unknown path grants no immunity from it, and
        // the answer names framing, never route existence.
        [$raw] = $this->drive(
            "POST /definitely-not-a-route HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n",
            $this->armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 411', $raw);
        $this->assertStringContainsString('{"error":"Content-Length is required"}', $raw);
        $this->assertStringNotContainsString('404', $raw);
    }

    public function testUnknownPathBehindBearerDoorReadsUnauthorizedNotRoute404(): void
    {
        // The bearer half of the once-160 trust story: a token daemon
        // routes the unknown path through the single 401 door inside
        // Application::handle() (header-only — the verdicts ahead of
        // dispatch never read a body), so an unauthenticated probe learns
        // authentication state, never route existence.
        $app = new Application(new JobQueue(), token: self::TEST_TOKEN, trustedAuthorities: ['127.0.0.1']);
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->bearerAuthRequired = true;

        [$raw, $elapsed] = $this->drive(
            "GET /definitely-not-a-route HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n",
            $app,
            $command
        );

        $this->assertStringStartsWith('HTTP/1.1 401 Unauthorized', $raw);
        $this->assertStringNotContainsString('404', $raw);
        $this->assertLessThan(0.5, $elapsed, 'the door answers from the header section alone');
    }

    public function testAuthenticatedUnknownPathReadsTheApplicationsRouteAnswer(): void
    {
        // The 404 survives — now only behind BOTH doors, and it speaks the
        // Application's single unknown-route sentence (the two-doors-one-
        // verdict law: what an authenticated caller reads at the HTTP layer
        // is what the authoritative door itself says).
        $app = new Application(new JobQueue(), token: self::TEST_TOKEN, trustedAuthorities: ['127.0.0.1']);
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $command->bearerAuthRequired = true;

        [$raw] = $this->drive(
            "GET /definitely-not-a-route HTTP/1.1\r\nHost: 127.0.0.1\r\nAuthorization: Bearer "
                . self::TEST_TOKEN . "\r\n\r\n",
            $app,
            $command
        );

        $this->assertStringStartsWith('HTTP/1.1 404 Not Found', $raw);
        $this->assertStringContainsString('{"error":"unknown route"}', $raw);
    }

    public function testTokenlessUnknownPathKeepsTheHistoricBareFour04(): void
    {
        // No-regression arm: a caller already presenting the bound Host on
        // a tokenless loopback daemon keeps the byte-for-byte historic 404
        // (bare status, empty body) — the reorder moved WHO answers first,
        // not what the passing caller reads.
        [$raw] = $this->drive(
            "GET /definitely-not-a-route HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n",
            $this->armedApp()
        );

        $this->assertStringStartsWith('HTTP/1.1 404 Not Found', $raw);
        $this->assertStringContainsString("Content-Length: 0\r\n", $raw);
        $this->assertStringNotContainsString('unknown route', $raw, 'the HTTP-layer answer keeps its historic voice on the tokenless road');
    }

    // ------------------------------------------------------------------
    // E-47 (once-161): --bind-public behind a short token shouts
    // ------------------------------------------------------------------

    public function testWeakPublicTokenNoticeKeysOnPublicBindAndLength(): void
    {
        $this->assertSame(16, ServeCommand::PUBLIC_TOKEN_MIN_LENGTH);
        // No public bind, no shout — the loopback default's story is the
        // tokenless notice's, not this one's.
        $this->assertSame('', ServeCommand::weakPublicTokenNotice('short', false));
        // Missing/empty tokens are validateConfig's startup REFUSAL, never
        // this notice's business (no double voice on one posture).
        $this->assertSame('', ServeCommand::weakPublicTokenNotice(null, true));
        $this->assertSame('', ServeCommand::weakPublicTokenNotice('', true));
        // At and above the threshold: silent.
        $this->assertSame('', ServeCommand::weakPublicTokenNotice(str_repeat('k', 16), true));
        $this->assertSame('', ServeCommand::weakPublicTokenNotice(str_repeat('k', 64), true));

        $notice = ServeCommand::weakPublicTokenNotice('hunter2', true);
        $this->assertStringStartsWith('SECURITY: --bind-public', $notice);
        $this->assertStringContainsString('7 characters', $notice, 'the notice names the length it counted');
        $this->assertStringContainsString('16', $notice, 'the threshold is spelled out');
        $this->assertStringContainsString('openssl rand -hex 32', $notice, 'the remedy ships with the complaint');
        $this->assertStringContainsString('docs/SERVER.md', $notice);
        $this->assertStringNotContainsString('hunter2', $notice, 'the notice names the LENGTH, never the token bytes');
    }

    public function testWeakPublicTokenNoticeRidesExecuteBeforeTheBindRefusal(): void
    {
        // Execute call-site pin (the r1 MEDIUM-1 lesson: a pure method
        // without its startup leg proven live is half a law). The run is
        // forced to fail at the bind by occupying the port with our own
        // listener — every startup leg up to the bind is walked for real.
        $errno = 0;
        $errstr = '';
        $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($listener === false) {
            $this->markTestSkipped("cannot occupy a local port to force the bind refusal: {$errstr}");
        }
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        $command->pharRunningOverride = '/tmp/anywhere/phpdup.phar';

        $output = new BufferedOutput();
        $exit = $command->run(
            new ArrayInput([
                '--bind-public' => true,
                '--host' => '127.0.0.1',
                '--port' => (string) $port,
                '--token' => 'ab12',
                '--serve-root' => '',
            ]),
            $output
        );
        fclose($listener);
        $this->realResultsDir = ServeCommand::resultDirPath();

        $text = $output->fetch();
        $this->assertSame(1, $exit, 'an occupied port must refuse startup at the bind leg');
        $this->assertStringContainsString(
            'SECURITY: --bind-public with a bearer token only 4 characters long',
            $text,
            'execute() must print the weak-token notice through its startup call site'
        );
        $this->assertStringContainsString('phpdup: bind failed', $text);
        $this->assertStringNotContainsString('listening on', $text, 'a refused startup must never claim a listener');
    }

    public function testStrongPublicTokenKeepsTheBindRefusalWalkQuietAboutLength(): void
    {
        // Counter-posture through the SAME walk: at the threshold there is
        // no shout (the confinement notice for --serve-root '' is a
        // different sentence and does not wear this prefix).
        $errno = 0;
        $errstr = '';
        $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($listener === false) {
            $this->markTestSkipped("cannot occupy a local port to force the bind refusal: {$errstr}");
        }
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        $command->pharRunningOverride = '/tmp/anywhere/phpdup.phar';

        $output = new BufferedOutput();
        $exit = $command->run(
            new ArrayInput([
                '--bind-public' => true,
                '--host' => '127.0.0.1',
                '--port' => (string) $port,
                '--token' => 'a-fully-long-enough-public-token-1234567890',
                '--serve-root' => '',
            ]),
            $output
        );
        fclose($listener);
        $this->realResultsDir = ServeCommand::resultDirPath();

        $text = $output->fetch();
        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('SECURITY: --bind-public', $text, 'a token at/over the threshold must not wear the shout');
        $this->assertStringContainsString('phpdup: bind failed', $text);
    }

    // ------------------------------------------------------------------
    // E-47 (once-162): the loopback/public verdict is read from the BOUND
    // socket, mock-deterministic through the $boundAddressResolver seam.
    // The $server leg rides a real socketpair resource (the mock ignores
    // it); zero bound ports, zero races — the sweep file's own law.
    // ------------------------------------------------------------------

    public function testBoundVerdictArmsTheGateWhenAPublicSpellingActuallyBoundLoopback(): void
    {
        // The tightening direction (the finding's core): configured public,
        // bound loopback — the verdict follows the SOCKET and arms the
        // once-046 gate instead of letting a public string waive it.
        [$probe, $peer] = $this->socketPair();
        try {
            $command = new ServeCommand();
            $command->boundAddressResolver = static fn ($server): string => '127.0.0.1:8080';

            $verdict = $command->boundTrustVerdict($probe, '0.0.0.0', 8080);
        } finally {
            fclose($probe);
            fclose($peer);
        }

        $this->assertSame(
            Application::loopbackAuthorities('127.0.0.1', 8080),
            $verdict,
            'a physically loopback socket answers only its bound authorities'
        );
        $this->assertContains('localhost:8080', $verdict);
    }

    public function testBoundVerdictArmsTheGateOnTheBracketedIpv6Spelling(): void
    {
        [$probe, $peer] = $this->socketPair();
        try {
            $command = new ServeCommand();
            $command->boundAddressResolver = static fn ($server): string => '[::1]:9090';

            $verdict = $command->boundTrustVerdict($probe, 'example.net', 9090);
        } finally {
            fclose($probe);
            fclose($peer);
        }

        $this->assertSame(Application::loopbackAuthorities('::1', 9090), $verdict);
    }

    public function testFailClosedCompositionKeepsTheGateWhenTheBoundNameEscapes(): void
    {
        // The never-a-silent-loosening arm: the operator typed a loopback
        // host and a resolution surprise bound a foreign address — the
        // gate STAYS enforced on the configured authorities (fail-closed).
        // Today's verdict; the bound name may arm the gate, never disarm
        // a configured-loopback intent.
        [$probe, $peer] = $this->socketPair();
        try {
            $command = new ServeCommand();
            $command->boundAddressResolver = static fn ($server): string => '203.0.113.7:8080';

            $verdict = $command->boundTrustVerdict($probe, '127.0.0.1', 8080);
        } finally {
            fclose($probe);
            fclose($peer);
        }

        $this->assertSame(Application::loopbackAuthorities('127.0.0.1', 8080), $verdict);
    }

    public function testTruePublicPairStaysUnenforcedAndUnreadableNameFallsBackToConfigured(): void
    {
        // Posture parity arms: public+public keeps today's unenforced gate
        // (the bearer token is the story there), and a socket that cannot
        // name itself falls back to the configured verdict — never a
        // widening from a failure to observe.
        [$probe, $peer] = $this->socketPair();
        try {
            $public = new ServeCommand();
            $public->boundAddressResolver = static fn ($server): string => '0.0.0.0:8080';
            $this->assertSame([], $public->boundTrustVerdict($probe, '0.0.0.0', 8080));

            $blindLoopback = new ServeCommand();
            $blindLoopback->boundAddressResolver = static fn ($server): false => false;
            $this->assertSame(
                Application::loopbackAuthorities('127.0.0.1', 8080),
                $blindLoopback->boundTrustVerdict($probe, '127.0.0.1', 8080)
            );

            $blindPublic = new ServeCommand();
            $blindPublic->boundAddressResolver = static fn ($server): false => false;
            $this->assertSame([], $blindPublic->boundTrustVerdict($probe, 'evil.example', 8080));
        } finally {
            fclose($probe);
            fclose($peer);
        }
    }

    public function testDefaultResolverLegReadsTheRealBoundSocketWithoutAMock(): void
    {
        // The seam's DEFAULT is the real stream_socket_get_name(): a live
        // loopback listener, no mock, must produce the enforced verdict
        // with the socket's own name — the path execute() walks.
        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("cannot open a local listener: {$errstr}");
        }
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        try {
            $command = new ServeCommand();
            $this->assertNull($command->boundAddressResolver, 'the seam defaults to null (real resolver)');
            $this->assertSame(
                Application::loopbackAuthorities('127.0.0.1', $port),
                $command->boundTrustVerdict($server, '127.0.0.1', $port)
            );
        } finally {
            fclose($server);
        }
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * The sweep's liveness gate needs posix_kill or /proc; where neither
     * exists the sweep is (by design) a total no-op and the dead-pid arms
     * are untestable — skip loudly rather than assert nothing. Also skips
     * on the absurd case of an impossible pid reported alive.
     */
    private function requireLivenessOracle(): void
    {
        if (!function_exists('posix_kill') && !is_dir('/proc')) {
            $this->markTestSkipped('no pid-liveness oracle available; sweep no-ops by design');
        }
        if (function_exists('posix_kill') && @posix_kill(self::DEAD_PID, 0) === true) {
            $this->markTestSkipped('an impossible pid reported alive; refusing a flaky sweep assertion');
        }
    }

    private function scratchTemp(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-sweep-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->assertNotFalse(mkdir($dir, 0700));
        $this->scratch = $dir;

        return $dir;
    }

    /** @param list<string> $files */
    private function makeResultsDir(string $temp, int $pid, array $files): string
    {
        $dir = $temp . '/' . ServeCommand::RESULTS_DIR_PREFIX . $pid;
        $this->assertNotFalse(mkdir($dir, 0700));
        foreach ($files as $file) {
            $this->assertNotFalse(file_put_contents($dir . '/' . $file, 'result'));
        }

        return $dir;
    }

    private function liveChildPid(): int
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('the live-child arm needs posix_kill');
        }
        $out = [];
        @exec('sleep 30 >/dev/null 2>&1 & echo $!', $out);
        $raw = trim((string) ($out[0] ?? ''));
        $pid = (int) $raw;
        if ($pid <= 0 || $raw !== (string) $pid || @posix_kill($pid, 0) !== true) {
            $this->markTestSkipped('cannot spawn a live child to pin the liveness arm');
        }
        $this->livePid = $pid;

        return $pid;
    }

    /**
     * The loopback `serve` posture once-S42 wires: the bound authority is
     * the allow-list (shape copied from DuplicateHostRefusalTest::armedApp).
     */
    private function armedApp(): Application
    {
        return new Application(new JobQueue(), trustedAuthorities: ['127.0.0.1']);
    }

    /** @return array{0:resource,1:resource} */
    private function socketPair(): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }

        return $pair;
    }

    /**
     * Drive one handleClient() call over a real socketpair whose far end
     * stays OPEN after the request was written — the response can only
     * come from the parser's own verdict, never from an EOF shortcut
     * (harness shape copied from DuplicateHostRefusalTest::drive; the
     * step's locked test file is this one, so the driver rides here).
     *
     * @return array{0:string,1:float}
     */
    private function drive(string $request, Application $app, ?ServeCommand $command = null): array
    {
        [$client, $peer] = $this->socketPair();

        if ($command === null) {
            $command = new ServeCommand();
            $command->readTimeoutSeconds = 1;
        }

        $this->assertNotFalse(@fwrite($client, $request));

        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        fclose($peer);
        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        return [$raw, $elapsed];
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
