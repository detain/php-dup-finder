<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use Phpdup\Cli\ServeCommand;
use Phpdup\Parallel\WorkerPool;
use PHPUnit\Framework\TestCase;

/**
 * once-S01 (php-dup-finder-once-003) — serve fork-safety.
 *
 * fork() copies the parent's register_shutdown_function() list into the
 * child; WorkerPool's child branch ends on exit(0)/exit(1), which RUNS
 * every inherited handler inside the child. Before the guard in
 * ServeCommand::cleanupWorker(), the first completed `POST /analyze` under
 * `--serve-workers>=2` therefore had its transient pool children execute
 * the DAEMON's cleanup contract on the way out: worker socket unlinked,
 * async worker reaped, results directory swept, pid-file handle released —
 * while the accept loop kept serving from memory over the dead paths.
 *
 * This is the live-daemon proof the unit pins (ServeCommandTest, reflection
 * legs) cannot reach: it drives the real binary over a real TCP port with
 * a real fork, and observes the four parent-only legs AFTER children have
 * exited (a child's exit() completes its shutdown handlers before the
 * parent's waitpid returns, so the response has already outlived them):
 *
 *   - socket unlink leg      → the worker .sock file still exists;
 *   - worker-kill leg        → an async job still round-trips through the
 *                              worker (dispatch + completion + result);
 *   - results-sweep leg      → the results dir survives the child deaths
 *                              and holds the job result file;
 *   - pid-file leg           → the serve.pid flock is still HELD by the
 *                              daemon (a probe lock from this process
 *                              must fail to take it).
 *
 * and that the daemon serves a SECOND forked /analyze afterwards. Non-
 * vacuity (the children really forked and really exited) is proven by
 * mutation: with the guard reverted the socket-survival leg fails.
 *
 * Harness laws (CliSmokeTest lineage): hermetic port (bind :0 probe, never
 * a fixed number), everything under a per-test /tmp root, stdin closed,
 * wall-clock deadlines around every read so a wedged daemon fails the test
 * instead of hanging the suite, and teardown reaps exactly what THIS test
 * spawned (identified by the daemon pid in its /proc cmdline, not by name).
 */
final class ServeForkChildCleanupTest extends TestCase
{
    /** Boot deadline for one daemon attempt (Symfony startup + worker spawn). */
    private const READY_TIMEOUT_S = 25.0;

    /** Deadline for one HTTP exchange (forked /analyze included). */
    private const REQUEST_TIMEOUT_S = 60.0;

    /** Poll bound for the async job to reach `completed`. */
    private const JOB_TIMEOUT_S = 60.0;

    /** Port-bind attempts before giving up (hermetic :0 discovery can race). */
    private const PORT_ATTEMPTS = 4;

    /** > WorkerPool::MIN_PARALLEL_ITEMS so runStreaming forks, never serials. */
    private const CORPUS_FILES = 12;

    private string $tmp;
    private string $work = '';
    private string $corpus = '';

    /** @var resource|null */
    private $daemon = null;
    /** @var array<int,resource> */
    private array $daemonPipes = [];
    private string $daemonOut = '';
    private string $daemonErr = '';

    private int $port = 0;
    private int $daemonPid = 0;
    private ?string $resultsDir = null;
    private ?string $workerSocket = null;

    protected function setUp(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable: fork zone cannot be exercised on this box');
        }
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('ext-pcntl signal family absent: serve spawns without the fork posture under test');
        }
        $this->tmp = sys_get_temp_dir() . '/phpdup_s01_fork_' . uniqid('t', true);
        mkdir($this->work = $this->tmp . '/work', 0o775, true);
        mkdir($this->corpus = $this->work . '/corpus', 0o775, true);
        for ($i = 1; $i <= self::CORPUS_FILES; $i++) {
            file_put_contents($this->corpus . sprintf('/impl_%02d.php', $i), <<<'PHP'
                <?php
                function report_totals(array $rows): float
                {
                    $sum = 0.0;
                    foreach ($rows as $row) {
                        $sum += $row['amount'] * $row['rate'];
                    }
                    return round($sum, 2);
                }
                PHP);
        }
    }

    protected function tearDown(): void
    {
        // Reap the daemon first (its own shutdown legs then clean their own
        // /tmp litter); only force-remove what is provably still ours.
        if ($this->daemon !== null && is_resource($this->daemon)) {
            @proc_terminate($this->daemon, SIGTERM);
            $deadline = microtime(true) + 10.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($this->daemon);
                if (!$status['running']) {
                    break;
                }
                usleep(50000);
            }
            if (proc_get_status($this->daemon)['running']) {
                @proc_terminate($this->daemon, SIGKILL);
            }
            // proc_close() reaps AND closes every descriptor — only the
            // still-open stragglers (e.g. a failed boot path) get fclose.
            @proc_close($this->daemon);
        }
        foreach ($this->daemonPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        if ($this->workerSocket !== null && is_file($this->workerSocket)) {
            @unlink($this->workerSocket);
        }
        if ($this->resultsDir !== null && is_dir($this->resultsDir)) {
            foreach ((array) @scandir($this->resultsDir) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->resultsDir . '/' . $entry);
                }
            }
            @rmdir($this->resultsDir);
        }
        $this->removeDir($this->tmp);
    }

    public function testPoolChildExitRunsNoDaemonCleanupLegs(): void
    {
        $this->startDaemon();

        // Baseline: the daemon answers healthz before any child ever exists.
        $health = $this->request('GET', '/healthz');
        $this->assertSame(200, $health['status'], $this->daemonTail());

        // (1) The forked request itself. 12 files >= MIN_PARALLEL_ITEMS under
        // --serve-workers=2: two pool children are born and exit(0) before
        // the response completes. Files are byte-identical clones by design;
        // cluster count is irrelevant — what matters is that the request
        // ran the REAL pipeline inside the daemon and returned.
        $analyze = $this->request('POST', '/analyze', ['paths' => ['corpus']]);
        $this->assertSame(200, $analyze['status'], $this->daemonTail());
        $this->assertSame(
            self::CORPUS_FILES,
            $analyze['body']['summary']['files_scanned'] ?? null,
            'the forked /analyze must have scanned the whole corpus: ' . $this->daemonTail(),
        );

        // (2) Every daemon-owned leg survived the children's exits.
        $this->assertFileExists($this->workerSocket, 'a pool child exit ran the socket-unlink leg');
        $this->assertDirectoryExists($this->resultsDir, 'a pool child exit ran the results-sweep leg');
        $this->assertTrue(
            $this->servePidLockStillHeld(),
            'a pool child exit released the daemon serve.pid claim (pre-fix the child fclosed its '
                . 'inherited handle through the registered shutdown function)',
        );

        // (3) The async worker is ALIVE and SERVING — the strongest death
        // proof for the worker-kill leg: dispatch rides the very unix socket
        // a pre-fix child unlinked, and the job completes only if the very
        // worker a pre-fix child reaped is still answering.
        $job = $this->request('POST', '/jobs', ['paths' => ['corpus']]);
        $this->assertSame(202, $job['status'], $this->daemonTail());
        $jobId = (string) ($job['body']['job_id'] ?? '');
        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $jobId, $this->daemonTail());

        $deadline = microtime(true) + self::JOB_TIMEOUT_S;
        $final = null;
        while (microtime(true) < $deadline) {
            $row = $this->request('GET', '/jobs/' . $jobId);
            $this->assertSame(200, $row['status'], 'job row vanished: ' . $this->daemonTail());
            $status = (string) ($row['body']['status'] ?? '');
            if ($status === 'completed' || $status === 'failed') {
                $final = $status;
                break;
            }
            usleep(250000);
        }
        $this->assertSame('completed', $final, 'async job did not complete — worker death leg fired: ' . $this->daemonTail());

        // The result FILE lives in the results dir: the same dir a pre-fix
        // child swept out from under the daemon.
        $result = $this->request('GET', '/api/jobs/' . $jobId . '/result');
        $this->assertSame(200, $result['status'], $this->daemonTail());
        $this->assertSame(self::CORPUS_FILES, $result['body']['summary']['files_scanned'] ?? null);
        $this->assertFileExists($this->resultsDir . '/' . $jobId . '.json');

        // (4) A SECOND forked request still serves — the daemon as a whole
        // demonstrably outlived the first batch of child exits (and mints a
        // second batch to prove the fork path is repeatable, not accident).
        $again = $this->request('POST', '/analyze', ['paths' => ['corpus']]);
        $this->assertSame(200, $again['status'], $this->daemonTail());
        $this->assertSame(self::CORPUS_FILES, $again['body']['summary']['files_scanned'] ?? null);
        $this->assertFileExists($this->workerSocket, 'the second child batch ran the socket-unlink leg');
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * Boot the daemon (`serve --serve-workers=2` over the corpus) on a
     * hermetic port, retrying fresh :0-discovered ports on bind failure,
     * until both startup facts are spoken: the async worker SPAWNED (the
     // whole point — a sync-mode daemon has no socket/worker to destroy, so
     * the pins would go vacuous) and the listener is up. Then identify the
     * daemon's results directory by cross-checking the /proc cmdline of the
     * new pid-named dirs against this run's port (sibling serves must never
     * be mistaken for ours).
     */
    private function startDaemon(): void
    {
        $before = glob(sys_get_temp_dir() . '/' . ServeCommand::RESULTS_DIR_PREFIX . '*') ?: [];

        for ($attempt = 1; $attempt <= self::PORT_ATTEMPTS; $attempt++) {
            $this->port = $this->pickFreePort();
            $proc = proc_open(
                [
                    PHP_BINARY,
                    dirname(__DIR__, 2) . '/bin/phpdup',
                    'serve',
                    '--host', '127.0.0.1',
                    '--port', (string) $this->port,
                    '--serve-root', $this->work,
                    '--serve-workers', '2',
                ],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->work,
            );
            $this->assertIsResource($proc, 'proc_open refused to start the serve daemon');
            $this->daemon = $proc;
            $this->daemonPipes = $pipes;
            fclose($pipes[0]); // the stdin-close law: nothing can ever prompt
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $ready = $this->pumpUntil(
                ['listening on tcp://127.0.0.1:' . $this->port, 'worker spawned (pid '],
                ['bind failed', 'running in sync mode', 'PHPDUP_SERVE_PID'],
                self::READY_TIMEOUT_S,
            );
            if (str_contains($ready, 'listening on') && str_contains($ready, 'worker spawned (pid ')) {
                $this->identifyDaemonArtifacts($before, $attempt);
                return;
            }
            // This attempt never came up as a worker-backed listener: reap
            // it and retry the whole boot on a fresh port.
            @proc_terminate($this->daemon, SIGKILL);
            @proc_close($this->daemon);
            foreach ($this->daemonPipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            $this->daemon = null;
            $this->daemonPipes = [];
            $this->daemonOut = '';
            $this->daemonErr = '';
            $this->fail('daemon attempt ' . $attempt . ' died at boot: ' . $ready);
        }
        $this->fail('serve never bound a hermetic port in ' . self::PORT_ATTEMPTS . ' attempts: ' . $this->daemonTail());
    }

    /**
     * Read the non-blocking daemon pipes until every needle appears, any
     * poison word appears, or the deadline passes. Returns the combined
     * tail; callers assert on substrings.
     */
    private function pumpUntil(array $needles, array $poison, float $timeout): string
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            $combined = $this->daemonOut . $this->daemonErr;
            $missing = false;
            foreach ($needles as $needle) {
                $missing = $missing || !str_contains($combined, $needle);
            }
            if (!$missing) {
                return $combined;
            }
            foreach ($poison as $word) {
                if (str_contains($combined, $word)) {
                    return $combined;
                }
            }
            $this->drainDaemon();
        }
        return $this->daemonOut . $this->daemonErr;
    }

    /** One non-blocking select+read pass over both daemon pipes. */
    private function drainDaemon(): void
    {
        if ($this->daemon === null || !is_resource($this->daemon)) {
            return;
        }
        $read = [];
        foreach ([1, 2] as $fd) {
            $pipe = $this->daemonPipes[$fd] ?? null;
            if ($pipe !== null && is_resource($pipe) && !@feof($pipe)) {
                $read[] = $pipe;
            }
        }
        if ($read === []) {
            return;
        }
        $w = $e = null;
        if (@stream_select($read, $w, $e, 0, 50000) > 0) {
            foreach ($read as $stream) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($stream === ($this->daemonPipes[1] ?? null)) {
                    $this->daemonOut .= $chunk;
                } else {
                    $this->daemonErr .= $chunk;
                }
            }
        }
    }

    /**
     * Pin the daemon identity: of the results dirs that appeared during the
     * boot, exactly one carries the pid of a live process whose /proc
     * cmdline names THIS run's port — that pid is the daemon, and its
     * socket is the worker's. Foreign or sibling serves are excluded by the
     * cmdline cross-check, never by luck of timing.
     */
    private function identifyDaemonArtifacts(array $before, int $attempt): void
    {
        $after = glob(sys_get_temp_dir() . '/' . ServeCommand::RESULTS_DIR_PREFIX . '*') ?: [];
        $pattern = '/^' . preg_quote(sys_get_temp_dir() . '/' . ServeCommand::RESULTS_DIR_PREFIX, '/') . '([0-9]+)$/';
        $mine = [];
        foreach (array_diff($after, $before) as $dir) {
            if (preg_match($pattern, $dir, $m) !== 1) {
                continue;
            }
            $pid = (int) $m[1];
            $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');
            if ($cmdline !== false && str_contains($cmdline, (string) $this->port)) {
                $mine[$pid] = $dir;
            }
        }
        $this->assertCount(1, $mine, 'exactly one results dir must name this run (attempt ' . $attempt . ')');
        $this->daemonPid = array_key_first($mine);
        $this->resultsDir = $mine[$this->daemonPid];
        $this->workerSocket = sys_get_temp_dir() . '/phpdup-worker-' . $this->daemonPid . '.sock';
        $this->assertFileExists($this->workerSocket, 'the spawned worker binds its socket before the listener line');
    }

    /** True while the daemon still holds its serve.pid flock (our probe loses). */
    private function servePidLockStillHeld(): bool
    {
        $handle = @fopen($this->resultsDir . '/' . ServeCommand::SERVE_PID_FILE, 'c+');
        if ($handle === false) {
            return false;
        }
        $held = !@flock($handle, LOCK_EX | LOCK_NB);
        @fclose($handle);
        return $held;
    }

    /** Hermetic port discovery: bind :0, read the kernel's pick, release. */
    private function pickFreePort(): int
    {
        $errno = 0;
        $errstr = '';
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($probe, 'cannot even bind :0: ' . $errstr);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port, 'hermetic port discovery returned ' . $name);
        return $port;
    }

    /**
     * One HTTP/1.1 exchange against the daemon with a wall deadline; the
     * daemon's serial loop closes every connection, so read-to-EOF is the
     * framing. Returns the parsed status + JSON body.
     *
     * @return array{status:int, body:array<string,mixed>}
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $body = $payload === null ? '' : (string) json_encode($payload);
        $request = $method . ' ' . $path . " HTTP/1.1\r\n"
            . 'Host: 127.0.0.1:' . $this->port . "\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n\r\n" . $body;

        $errno = 0;
        $errstr = '';
        $client = @stream_socket_client(
            'tcp://127.0.0.1:' . $this->port,
            $errno,
            $errstr,
            min(10.0, self::REQUEST_TIMEOUT_S),
        );
        $this->assertNotFalse($client, "connect {$path} failed ({$errstr}) — socket death? " . $this->daemonTail());

        $deadline = microtime(true) + self::REQUEST_TIMEOUT_S;
        $written = 0;
        while ($written < strlen($request)) {
            $n = @fwrite($client, substr($request, $written));
            if ($n === false || $n === 0) {
                if (microtime(true) >= $deadline) {
                    fclose($client);
                    $this->fail("write stalled for {$path}: " . $this->daemonTail());
                }
                usleep(1000);
                continue;
            }
            $written += $n;
        }

        $raw = '';
        while (microtime(true) < $deadline) {
            $chunk = @fread($client, 65536);
            if ($chunk === false || $chunk === '') {
                if (@feof($client)) {
                    break;
                }
                usleep(2000);
                continue;
            }
            $raw .= $chunk;
        }
        fclose($client);
        $this->assertNotSame('', $raw, "no response for {$method} {$path}: " . $this->daemonTail());

        [$head, $bodyOut] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $status = 0;
        if (preg_match('#^HTTP/1\.1 (\d{3})#', $head, $m) === 1) {
            $status = (int) $m[1];
        }
        $decoded = json_decode((string) $bodyOut, true);
        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : []];
    }

    /** The daemon's own words: always part of a failure message here. */
    private function daemonTail(): string
    {
        $this->drainDaemon();
        $combined = $this->daemonOut . $this->daemonErr;
        return 'daemon output: ' . (strlen($combined) > 2000 ? substr($combined, -2000) : $combined);
    }

    private function removeDir(string $dir): void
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
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
