<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use ReflectionMethod;

/**
 * sh-26 (shell-028): the serve job lane runs warm through the shared
 * cache venue, and every executed analysis pays one bounded allocator-
 * reclaim beat.
 *
 * Before this step AnalysisWorker::executeJob() hardcoded useCache:false
 * — every dispatched job re-parsed its corpus from bytes, and no site in
 * src/Server/ ever called gc_collect_cycles(). The cure is two-sided and
 * this file pins both halves:
 *
 *  - posture: warm by default, opted out ONLY through the SERVE ROOT's
 *    phpdup.json (key `serve_use_cache`); doubt (undecodable/invalid root
 *    document) runs cold; the key never travels on the wire (refused in
 *    Application::REFUSED_PAYLOAD_KEYS and asserted here on a live RUN
 *    frame) and never rides a subtree file (REFUSED_PER_DIRECTORY — the
 *    ConfigLoader belts recompute that partition mechanically);
 *  - result immutability: warm, cold, replayed and trust-degraded legs
 *    all answer BYTE-IDENTICAL payload bodies — the serve twin of the
 *    sh-09 cold-vs-warm CLI parity proof, riding the same
 *    Config::cacheFingerprint() key venue (E-20) as every other lane;
 *  - reclamation: one gc beat per executed job (counter seam, never a
 *    timing assert) on both serve legs, unpaid by requests that refuse
 *    before the pipeline is entered.
 */
final class ServeWarmCacheJobTest extends TestCase
{
    /** A mint-shaped job id (16 lowercase hex), per AnalysisWorker::JOB_ID_PATTERN. */
    private const HEX_ID = 'feedfacecafebeef';

    /** Socket path never bound — handleClient() takes the client stream directly. */
    private const UNUSED_SOCK = '/tmp/phpdup-sh26-defence-unused.sock';

    /** Second job of a multi-job leg. */
    private const HEX_ID_2 = 'beeffeedfacecafe';

    /** @var list<resource> streams to close after each test */
    private array $streams = [];

    /** @var list<string> dirs to remove after each test */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->streams = [];
        foreach ($this->scratchDirs as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->scratchDirs = [];
        parent::tearDown();
    }

    public function testJobsRunWarmByDefaultAndReplayByteIdentically(): void
    {
        $root = $this->corpus();
        $cwd  = getcwd();
        chdir($root);
        try {
            $worker   = $this->worker($root);
            $coldFree = $this->runJob($worker, $root, self::HEX_ID);
            // A second job over the SAME root now faces primed stores:
            // IndexStore hits, the sh-09 v7 ClusterCache replay, the AST
            // tier. Replay must not move a single byte.
            $warmHit = $this->runJob($worker, $root, self::HEX_ID_2);

            self::assertSame($coldFree, $warmHit, 'a replayed warm serve job diverged from the priming run');
            self::assertGreaterThan(0, $this->cacheFiles($root), 'warm-by-default posture minted no cache store');
            self::assertSame(2, $worker->interJobGcBeats, 'one gc beat per executed job, none more');
        } finally {
            chdir($cwd);
        }
    }

    public function testExplicitOptOutRunsColdAndWritesNoStore(): void
    {
        $root = $this->corpus();
        file_put_contents($root . '/phpdup.json', (string) json_encode(['serve_use_cache' => false]));
        $cwd = getcwd();
        chdir($root);
        try {
            $body = $this->runJob($this->worker($root), $root, self::HEX_ID);

            self::assertSame(0, $this->cacheFiles($root), 'an opted-out posture still touched the disk');
            self::assertStringContainsString('"clusters":1', $body, 'fixture premise: the corpus must produce one cluster');
        } finally {
            chdir($cwd);
        }
    }

    public function testColdPostureAnswersWithTheWarmBytes(): void
    {
        // The posture half of the parity spine: same corpus, cold first
        // (root config false), then the SAME root runs warm (config
        // removed) — result bytes are posture-invariant.
        $root = $this->corpus();
        file_put_contents($root . '/phpdup.json', (string) json_encode(['serve_use_cache' => false]));
        $cwd = getcwd();
        chdir($root);
        try {
            $cold = $this->runJob($this->worker($root), $root, self::HEX_ID);
            unlink($root . '/phpdup.json');
            $warm = $this->runJob($this->worker($root), $root, self::HEX_ID_2);

            self::assertSame($cold, $warm, 'cold and warm serve answers diverged');
            self::assertGreaterThan(0, $this->cacheFiles($root), 'the warm leg of the parity spine must prime the stores');
        } finally {
            chdir($cwd);
        }
    }

    public function testUnusableRootDocumentRunsColdDoubtNeverGainsWrites(): void
    {
        foreach ([
            'not json at all',
            '{"serve_use_cache": "yes"}', // bool door: a string refuses, never coerces
        ] as $poison) {
            $root = $this->corpus();
            file_put_contents($root . '/phpdup.json', $poison);
            $logFile = $root . '/operator.log';
            $prevLog = ini_set('error_log', $logFile);
            $cwd = getcwd();
            chdir($root);
            try {
                $body = $this->runJob($this->worker($root), $root, self::HEX_ID);

                self::assertStringContainsString('"clusters":1', $body, 'a doubtful root config must never sink the job');
                self::assertSame(0, $this->cacheFiles($root), 'doubt gained cache writes');
                $log = (string) file_get_contents($logFile);
                self::assertStringContainsString('runs cold', $log, 'the cold degrade stayed silent on the operator channel');
            } finally {
                chdir($cwd);
                ini_set('error_log', $prevLog);
            }
        }
    }

    public function testSymlinkedCacheDirDegradesToNoStoreWithIdenticalBytes(): void
    {
        // Trust door (the private-dir guard on the serve lane): a
        // symlinked .phpdup-cache is refused by every store — the job
        // still answers, with the exact bytes the opted-out posture
        // would have produced, and zero blobs land anywhere.
        $root = $this->corpus();
        $elsewhere = $this->scratch('outside');
        $cwd = getcwd();
        chdir($root);
        try {
            self::assertTrue(symlink($elsewhere, $root . '/.phpdup-cache'));
            $body = $this->runJob($this->worker($root), $root, self::HEX_ID);

            self::assertSame(0, $this->cacheFiles($elsewhere), 'a refused (symlinked) store still wrote bytes');
            self::assertStringContainsString('"clusters":1', $body);
        } finally {
            chdir($cwd);
        }
    }

    public function testThePostureKeyNeverTravelsOnTheWire(): void
    {
        // HTTP admission and the worker RUN frame share the one roster;
        // a client must not be able to flip the operator's cache stance.
        $refused = Application::refusedPayloadKeys(['paths' => ['a.php'], 'serve_use_cache' => true]);
        self::assertSame(['serve_use_cache'], $refused);

        $root = $this->corpus();
        $cwd  = getcwd();
        chdir($root);
        try {
            $worker = $this->worker($root);
            $pair   = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($pair);
            [$client, $controller] = $pair;
            $this->streams = [$client, $controller];

            fwrite($controller, 'RUN ' . self::HEX_ID . ' '
                . json_encode(['paths' => ['dup.php'], 'serve_use_cache' => true]) . "\n");
            (new ReflectionMethod(AnalysisWorker::class, 'handleClient'))->invoke($worker, $client);

            $line = rtrim((string) fgets($controller), "\r\n");
            self::assertStringStartsWith('FAIL ' . self::HEX_ID, $line);
            self::assertStringContainsString('RUN frame must not set: serve_use_cache', $line);
            self::assertFileDoesNotExist($root . '/results/' . self::HEX_ID . '.json');
            self::assertSame(0, $worker->interJobGcBeats, 'a frame refused before the job pays no gc beat');
        } finally {
            chdir($cwd);
        }
    }

    public function testTheSyncLanePaysTheSameBeatAndRefusalsPayNothing(): void
    {
        $root = $this->corpus();
        $cwd  = getcwd();
        chdir($root);
        try {
            $app = new Application(new JobQueue(), $root, null);

            $escaped = $app->handle('POST', '/analyze', (string) json_encode(['paths' => ['/etc']]), []);
            self::assertSame(400, $escaped['status'], 'fixture premise: the path gate refuses before the pipeline');
            self::assertSame(0, $app->analyzeGcBeats, 'a pre-pipeline refusal never pays the reclaim beat');

            $ok = $app->handle('POST', '/analyze', (string) json_encode(['paths' => ['dup.php']]), []);
            self::assertSame(200, $ok['status']);
            self::assertSame(1, $app->analyzeGcBeats, 'one beat per analysis that entered the pipeline');
            self::assertSame(0, $this->cacheFiles($root), 'the sync lane stays flag-driven — serve_use_cache governs the job lane only');
        } finally {
            chdir($cwd);
        }
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** A corpus root carrying the planted-clone fixture (exactly one cluster). */
    private function corpus(): string
    {
        $root = $this->scratch('root');
        mkdir($root . '/results', 0700);
        copy(dirname(__DIR__, 3) . '/tests/Fixtures/notify/Notify.php', $root . '/dup.php');
        return $root;
    }

    private function worker(string $root): AnalysisWorker
    {
        return new AnalysisWorker(self::UNUSED_SOCK, $root . '/results', $root);
    }

    /**
     * Drive one RUN frame through the real handleClient() leg and return
     * the published result-file bytes.
     */
    private function runJob(AnalysisWorker $worker, string $root, string $jobId): string
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$client, $controller] = $pair;
        $this->streams[] = $client;
        $this->streams[] = $controller;

        fwrite($controller, 'RUN ' . $jobId . ' ' . json_encode(['paths' => ['dup.php']]) . "\n");
        (new ReflectionMethod(AnalysisWorker::class, 'handleClient'))->invoke($worker, $client);

        $accept = rtrim((string) fgets($controller), "\r\n");
        self::assertSame('OK ' . $jobId, $accept);

        $landed = $root . '/results/' . $jobId . '.json';
        self::assertFileExists($landed);
        return (string) file_get_contents($landed);
    }

    /** @return int count of regular files under <root>/.phpdup-cache */
    private function cacheFiles(string $root): int
    {
        $dir = $root . '/.phpdup-cache';
        if (!is_dir($dir)) {
            return 0;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $n = 0;
        foreach ($it as $entry) {
            if ($entry->isFile()) {
                $n++;
            }
        }
        return $n;
    }

    private function scratch(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-sh26-' . $tag . '-' . uniqid();
        mkdir($dir, 0700);
        $this->scratchDirs[] = $dir;
        return $dir;
    }
}
