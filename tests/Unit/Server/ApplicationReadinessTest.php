<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;

/**
 * once-S91 (php-dup-finder-once-200, OBS-06): `GET /healthz` carries the
 * worker-liveness READINESS verdict instead of a fixed 200.
 *
 * The pre-cure shape: an async deployment whose spawned worker died (or
 * never bound) answered every `POST /jobs` dispatch into refusal while
 * `/healthz` stayed green — liveness and readiness conflated, so
 * monitoring never got a real signal. The cure mirrors, in one decision
 * order, what `enqueueJob()` would actually do with a job:
 *
 *  - async shape + dead/stale dispatch name: healthz flips green→red
 *    (503 + the path-free {@see Application::workerDownReason()});
 *  - async shape + live listener (idle OR busy, connections riding the
 *    kernel accept queue): green, byte-identical `ok` — the once-002
 *    buffered-admission contract promises a busy-but-live worker admits,
 *    so readiness must not false-red it;
 *  - worker-less loud-refusal deployment: healthz 503s with the VERBATIM
 *    {@see Application::asyncUnavailableError()} sentence — the same
 *    bytes `POST /jobs` carries, so the two routes can never disagree;
 *  - embedded inline-sync host: genuinely ready (it admits jobs itself),
 *    stays 200 `ok`;
 *  - the bearer door still precedes everything: an unauthenticated probe
 *    reads 401, never the readiness verdict.
 *
 * All legs drive the REAL probe path ({@see \Phpdup\Server\AnalysisWorker::socketHasLiveListener()}
 * zero-byte connect-and-close) against hermetic unix listeners owned by
 * the test — no seam is needed where a socketpair-grade fixture is honest,
 * mirroring ApplicationSlowWorkerAckTest's real unix-listener legs.
 */
final class ApplicationReadinessTest extends TestCase
{
    /** @var list<string> socket/result paths to sweep in tearDown. */
    private array $cleanupPaths = [];

    /** @var list<resource> open listeners to close in tearDown. */
    private array $cleanupListeners = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanupListeners as $listener) {
            if (is_resource($listener)) {
                @fclose($listener);
            }
        }
        foreach ($this->cleanupPaths as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        $this->cleanupPaths = [];
        $this->cleanupListeners = [];
        parent::tearDown();
    }

    /** Bind a real unix listener at a fresh hermetic path. */
    private function bindListener(): string
    {
        $path = sys_get_temp_dir() . '/phpdup-s91-' . bin2hex(random_bytes(6)) . '.sock';
        $this->cleanupPaths[] = $path;
        $listener = @stream_socket_server('unix://' . $path, $errno, $errstr);
        $this->assertIsResource($listener, "listener bind failed ({$errno}): {$errstr}");
        $this->cleanupListeners[] = $listener;

        return $path;
    }

    /** A private results dir for the async shape (never written by probes). */
    private function makeResultDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s91-results-' . bin2hex(random_bytes(6));
        $this->assertNotFalse(@mkdir($dir, 0700));
        $this->cleanupPaths[] = $dir;

        return $dir;
    }

    /**
     * @param string|null $workerSocket
     * @param string|null $resultDir
     */
    private function asyncApp(?string $workerSocket, ?string $resultDir, bool $refuse = false): Application
    {
        return new Application(new JobQueue(), null, null, $workerSocket, $resultDir, false, 1, [], $refuse);
    }

    // ------------------------------------------------------------------
    // The headline acceptance leg: green → red on worker death.
    // ------------------------------------------------------------------

    public function testHealthzFlipsGreenToRedWhenTheAsyncWorkerDies(): void
    {
        $path = $this->bindListener();
        $app  = $this->asyncApp($path, $this->makeResultDir());

        // Live listener owns the name: the historic green, byte-identical.
        $green = $app->handle('GET', '/healthz', '', []);
        $this->assertSame(200, $green['status']);
        $this->assertSame('ok', $green['body']);
        $this->assertSame(
            ['Content-Type' => 'text/plain', 'X-Content-Type-Options' => 'nosniff'],
            $green['headers'],
            'once-S195: the plain leg carries the nosniff stamp alongside its content type'
        );

        // Kill the owner WITHOUT unlinking the name — exactly the crashed
        // worker's stale leftover, where every dispatch meets ECONNREFUSED.
        $listener = array_pop($this->cleanupListeners);
        /** @var resource $listener */
        fclose($listener);
        $this->assertFileExists($path, 'the stale leftover IS the scenario');

        $red = $app->handle('GET', '/healthz', '', []);
        $this->assertSame(503, $red['status'], 'healthz must flip red when no listener owns the dispatch name');
        $this->assertSame(Application::workerDownReason(), $red['body']);
        $this->assertStringNotContainsString($path, $red['body'], 'the socket path never rides the wire');
        $this->assertStringNotContainsString('unix://', $red['body']);
    }

    // ------------------------------------------------------------------
    // Busy-but-live worker stays green (no false-red on the backlog).
    // ------------------------------------------------------------------

    public function testBusyWorkerRidingTheAcceptQueueStaysGreen(): void
    {
        // A bound listener that never accepts: connections complete in the
        // kernel backlog — the mid-job worker's exact posture. The probe
        // must read it live (green): a busy-but-alive admission is a 202
        // per once-002, so a false-red here would lie the other way.
        $path = $this->bindListener(); // bound, never accepted
        $app  = $this->asyncApp($path, $this->makeResultDir());

        $health = $app->handle('GET', '/healthz', '', []);
        $this->assertSame(200, $health['status'], 'an un-accepted-but-listening worker is live, not dead');
        $this->assertSame('ok', $health['body']);
    }

    // ------------------------------------------------------------------
    // The refusal deployment: one sentence, two routes, no mint.
    // ------------------------------------------------------------------

    public function testWorkerlessRefusalDeploymentSpeaksOneVerdictOnBothRoutes(): void
    {
        $queue = new JobQueue();
        $app   = $this->asyncApp(null, null, refuse: true);

        $jobs = $app->handle('POST', '/jobs', '{"paths":["src"]}', []);
        $health = $app->handle('GET', '/healthz', '', []);

        $this->assertSame(503, $jobs['status']);
        $this->assertSame(503, $health['status'], 'a permanent-503 jobs door must not read ready');
        $this->assertSame(Application::asyncUnavailableError(), $health['body']);
        $this->assertSame(
            json_decode((string) $jobs['body'], true)['error'],
            $health['body'],
            'healthz and POST /jobs answer the VERBATIM same sentence'
        );
        $this->assertSame([], $queue->list(), 'the red verdict mints nothing');
    }

    // ------------------------------------------------------------------
    // The greens this step must NOT have moved.
    // ------------------------------------------------------------------

    public function testEmbeddedInlineSyncHostStaysGreen(): void
    {
        // Library contract (once-S73): this host admits jobs itself, so it
        // is genuinely ready — historic bytes, untouched.
        $app = new Application();

        $health = $app->handle('GET', '/healthz', '', []);
        $this->assertSame(200, $health['status']);
        $this->assertSame('ok', $health['body']);
        $this->assertSame(
            ['Content-Type' => 'text/plain', 'X-Content-Type-Options' => 'nosniff'],
            $health['headers'],
            'once-S195: the nosniff stamp is shape-independent — the inline host pays it too'
        );
    }

    public function testSocketNamedWithoutResultDirIsTheInlineShapeAndStaysGreen(): void
    {
        // enqueueJob only dispatches when socket AND result dir are both
        // configured; without a result dir the row would run inline, so a
        // readiness probe against (a dead, never-bound) name would be a
        // lie. Green matches the admission the route would really take.
        $app = $this->asyncApp('/tmp/phpdup-s91-never-bound-' . bin2hex(random_bytes(6)) . '.sock', null);

        $health = $app->handle('GET', '/healthz', '', []);
        $this->assertSame(200, $health['status']);
        $this->assertSame('ok', $health['body']);
    }

    // ------------------------------------------------------------------
    // Door order: authentication precedes the readiness verdict.
    // ------------------------------------------------------------------

    public function testBearerDoorPrecedesTheProbe(): void
    {
        // Async app, DEAD name, token armed: an unauthenticated probe
        // reads 401 (never the 503 verdict, which would hand a stranger
        // the worker's fate), and only the bearer-carrying probe learns
        // the readiness answer.
        $app = new Application(new JobQueue(), null, 'sekrit', '/tmp/phpdup-s91-closed-' . bin2hex(random_bytes(6)) . '.sock', $this->makeResultDir());

        $unauthenticated = $app->handle('GET', '/healthz', '', []);
        $this->assertSame(401, $unauthenticated['status']);

        $authenticated = $app->handle('GET', '/healthz', '', ['authorization' => 'Bearer sekrit']);
        $this->assertSame(503, $authenticated['status']);
        $this->assertSame(Application::workerDownReason(), $authenticated['body']);
    }

    // ------------------------------------------------------------------
    // Timing belt: the readiness path never parks the health loop.
    // ------------------------------------------------------------------

    public function testRedVerdictIsFastEvenWithTheProbeArmed(): void
    {
        // ENOENT/ECONNREFUSED answers instantly at the kernel; the probe's
        // 1 s connect budget only ever binds a wedged kernel socket. A
        // generous bound here (well under the documented ≤500 ms
        // slow-loris grace budget when load allows) proves no accidental
        // blocking leg (e.g. a probe that read instead of connected)
        // crept into the health path.
        $path = $this->bindListener();
        $app  = $this->asyncApp($path, $this->makeResultDir());
        $listener = array_pop($this->cleanupListeners);
        /** @var resource $listener */
        fclose($listener);

        $started = microtime(true);
        $health  = $app->handle('GET', '/healthz', '', []);
        $elapsed = microtime(true) - $started;

        $this->assertSame(503, $health['status']);
        $this->assertLessThan(1.0, $elapsed, 'the readiness probe is connect-only, never a park');
    }

    // ------------------------------------------------------------------
    // Structural belt: the fixed-200 conflation stays dead.
    // ------------------------------------------------------------------

    public function testHealthzRouteIsWiredThroughReadinessAndGreenBytesSurvive(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Server/Application.php');

        // The route answers via the verdict method, not a literal 200.
        $this->assertSame(1, preg_match("#'/healthz'\) \{\s*\n\s*//[^\n]*\n(?:\s*//[^\n]*\n)*\s*return \\\$this->readiness\\(\);#s", $source),
            'the /healthz branch must route through readiness() (a re-inlined fixed 200 resurrects OBS-06)');

        // Exactly one fixed green `plain(200, 'ok')` remains — readiness's
        // own final leg — and readiness answers both red sentences.
        $this->assertSame(1, substr_count($source, "plain(200, 'ok')"),
            'green bytes live in exactly one place: the readiness fall-through');
        $this->assertStringContainsString('plain(503, self::asyncUnavailableError())', $source);
        $this->assertStringContainsString('plain(503, self::workerDownReason())', $source);
        $this->assertStringContainsString('AnalysisWorker::socketHasLiveListener', $source,
            'readiness rides the ONE live-listener semantics the lifecycle legs already trust');
    }
}
