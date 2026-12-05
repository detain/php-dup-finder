<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Parsing\AstCache;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application as ServeApplication;
use Phpdup\Server\JobQueue;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * shell-S47 (SEC-RT-05) — serve/watch analyze-parity of the engine-006
 * in-root cache trust gate, driven against ONE planted fixture.
 *
 * The fixture is the shell-S25 poison PoC (same corpus shape and mint
 * idiom as ConfigLoaderTest's e2e): `real.php` carries a unique body; a
 * planted `$cache/.phpdup-cache` blob stores `twin.php`'s parsed tree
 * UNDER real.php's content key; `alpha/beta.php` are an honest exact
 * pair so "the report ran" and "only the real cluster is reported" are
 * both assertable. A SERVED blob fabricates a `decoy_fn` cluster member
 * located at real.php — the structural marker used throughout.
 *
 * Parity doctrine: the same fixture, the same cache posture, must answer
 * the same report from every dispatcher. The shared-oracle assertions
 * below compare the analyze and serve FINGERPRINTS directly — one
 * expectation, not two bespoke ones — and the out-of-root serve leg
 * proves the mint is live on the serve channel itself, so the
 * cold-equality cannot come from a dead fixture.
 */
final class InRootCacheVerbParityTest extends TestCase
{
    private string $scratch;
    private string $corpus;
    private string $savedCwd;

    protected function setUp(): void
    {
        $this->savedCwd = (string)getcwd();
        $this->scratch = sys_get_temp_dir() . '/phpdup-s47-e2e-' . getmypid() . '-' . spl_object_id($this);
        $this->corpus = $this->scratch . '/corpus';
        mkdir($this->corpus, 0o777, true);
        // Victim: unique tiny body — honestly it joins no cluster at all.
        file_put_contents($this->corpus . '/real.php', "<?php\nfunction real_helper(): int { return 4242; }\n");
        // Decoy source AND its honest (unclustered) twin file.
        file_put_contents($this->corpus . '/twin.php',
            "<?php\nfunction decoy_fn(int \$m): int {\n    \$acc = 0;\n    \$tmp = 0;\n    for (\$j = 0; \$j < \$m; \$j++) {\n        \$acc += \$j;\n        \$tmp = (\$acc + \$j) % 13;\n        \$acc -= \$tmp >> 1;\n    }\n    \$tail = \$acc + \$tmp;\n    if (\$tail < 0) {\n        \$tail = 0 - \$tail;\n    }\n    \$cut = \$tail % 991;\n    if (\$cut > 977) {\n        \$cut = \$cut - 977;\n    }\n    \$flip = \$cut * 3;\n    if (\$flip > 1949) {\n        \$flip = \$flip - 1949;\n    }\n    \$final = (\$flip + \$cut) % 983;\n    return \$final;\n}\n");
        // Ground truth: a genuine EXACT pair.
        foreach (['alpha', 'beta'] as $f) {
            file_put_contents($this->corpus . '/' . $f . '.php',
                "<?php\nfunction shared_util(int \$n): int {\n    \$total = 0;\n    \$carry = 0;\n    for (\$i = 0; \$i < \$n; \$i++) {\n        \$total += \$i;\n        \$carry += \$i % 3;\n        \$total -= \$carry >> 2;\n        \$total = \$total > 1000000 ? \$total - 1000000 : \$total;\n    }\n    \$guard = \$total + \$carry;\n    if (\$guard < 0) {\n        \$guard = 0 - \$guard;\n    }\n    \$rounded = \$guard % 1000;\n    if (\$rounded > 997) {\n        \$rounded = \$rounded - 997;\n    }\n    \$scaled = \$rounded * 2;\n    if (\$scaled > 1900) {\n        \$scaled = \$scaled - 1900;\n    }\n    \$mixed = (\$scaled + \$rounded) % 1000;\n    return \$mixed;\n}\n");
        }
    }

    protected function tearDown(): void
    {
        chdir($this->savedCwd);
        AstCache::refuseInRootCacheReads(false);
        self::deleteTree($this->scratch);
    }

    /**
     * THE parity leg: planted decoy INSIDE the scanned tree; the COLD
     * refusal answers the same report from both verbs — one shared oracle
     * across channels (serve must not drift from analyze by even one
     * member). Non-vacuity is proved ON THE SERVE CHANNEL via the
     * out-of-root posture: same mint, cache outside every scan root, the
     * gate legitimately disarms and the decoy_fn member surfaces — so the
     * cold equality above cannot come from a dead fixture.
     *
     * (The CLI `analyze --trust-in-root-cache` proof-of-life leg is NOT
     * taken here: it serves the decoy into the full 5-stage pipeline and
     * reaches a PRE-EXISTING ReportStage BlockAstLoader relocation red
     * (once-S21a/roster-S12 disclosed, not-chased). The serve channel
     * stops at 4 stages, so it exercises the same mint safely and the
     * out-of-root leg carries the non-vacuity burden instead.)
     */
    public function testServeAndAnalyzeRefuseTheSamePlantedBlobIdentically(): void
    {
        $cacheDir = $this->corpus . '/.phpdup-cache';

        // ── serve verb, daemon started INSIDE the scanned clone ──
        // cache_dir has no payload channel (buildAnalyzeConfig = Config::defaults),
        // so the relative default resolves against the daemon cwd: exactly the
        // in-root shape the gate exists for. Pre-S47 this leg was UNARMED.
        $this->mintDecoy($cacheDir);
        chdir($this->corpus);
        try {
            $serve = $this->serveAnalyze();
        } finally {
            chdir($this->savedCwd);
        }
        self::assertSame([], $this->fabricated($serve),
            'the planted blob must not surface on the serve channel — an arm moved after pipeline construction flips RED');

        // ── analyze verb, same mint, same in-root refusal ──
        // (re-mint: the cold serve pass repopulated the dir with honest blobs)
        $this->mintDecoy($cacheDir);
        $analyze = $this->analyzeViaCli();
        self::assertSame([], $this->fabricated($analyze));

        // ── SHARED ORACLE: same fixture, same refusal posture, same answer ──
        self::assertSame($this->fingerprint($analyze), $this->fingerprint($serve),
            'serve and analyze must not diverge by one member on the poisoned in-root run');
        self::assertStringContainsString('shared_util', $this->fingerprint($serve),
            'the honest pair is present — the cold refusal did not lobotomize the run');

        // ── SERVE-channel non-vacuity: the SAME mint, cache OUTSIDE every
        // scan root, disarms and the fabricated member surfaces ──
        $daemonDir = $this->scratch . '/daemon-out';
        mkdir($daemonDir . '/.phpdup-cache', 0o777, true);
        $this->mintDecoy($daemonDir . '/.phpdup-cache');
        chdir($daemonDir);
        try {
            $servedOut = $this->serveAnalyze();
        } finally {
            chdir($this->savedCwd);
        }
        self::assertNotEmpty($this->fabricated($servedOut),
            'the mint is real: an out-of-root (design-trusted) cache serves the forged tree through serve');
        self::assertNotSame($this->fingerprint($serve), $this->fingerprint($servedOut),
            'the fabricated member changes the report the armed in-root run refuses');
    }

    /**
     * Per-request derivation on the serve channel: one Application
     * instance, sequential handles, the daemon's cwd flipping the in-root
     * verdict — each request's arm must be DERIVED from its own config,
     * never ambient from the previous one. The out-of-root poison lands
     * in the OPERATOR's store (daemon cwd outside the scan root) — the
     * same design-trusted posture analyze has always had for such caches.
     */
    public function testSequentialServeRequestsDeriveTheirArmPerRequest(): void
    {
        $daemonDir = $this->scratch . '/daemon-cwd';
        mkdir($daemonDir . '/.phpdup-cache', 0o777, true);
        $app = new ServeApplication(queue: new JobQueue(), useCache: true);

        // (a) cache OUTSIDE the scan root: the gate legitimately disarms
        // and the operator-store decoy rides the report.
        $this->mintDecoy($daemonDir . '/.phpdup-cache');
        chdir($daemonDir);
        try {
            $served = $this->serveHandle($app);
            self::assertNotEmpty($this->fabricated($served),
                'out-of-root reads stay allowed (design parity with analyze) — and prove the serve lane really consults the flag');

            // (b) same instance, now run as if the daemon sat inside the
            // clone: the per-request derivation arms, cold honesty.
            chdir($this->corpus);
            $this->mintDecoy($this->corpus . '/.phpdup-cache');
            $refused = $this->serveHandle($app);
            self::assertSame([], $this->fabricated($refused), 'in-root request is refused');

            // (c) back out-of-root: the previous request armed the flag —
            // a stale ambient TRUE would cold-run HERE and mask the decoy.
            chdir($daemonDir);
            $again = $this->serveHandle($app);
            self::assertNotEmpty($this->fabricated($again),
                'disarm must rewrite the process-wide flag, not skip it (no-ambient law, both directions)');
        } finally {
            chdir($this->savedCwd);
        }
    }

    /**
     * Fork-inheritance: shell-S13's warm-fork probe pool and the pair
     * workers are conceived inside stage ITERATION, which only runs
     * after the dispatcher constructed the pipeline — and the arm is
     * written before construction (pinned in the unit source-order
     * legs). Drive the same poisoned in-root fixture with serveWorkers=2
     * over a corpus past WorkerPool's 8-item floor: if the children had
     * forked UNARMED, the poisoned blob would answer through them.
     */
    public function testForkedServeChildrenInheritTheArmedGate(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('the fork-inheritance leg needs a fork-capable host');
        }
        // Past the MIN_PARALLEL_ITEMS floor so the pool genuinely forks.
        for ($i = 0; $i < 6; $i++) {
            file_put_contents($this->corpus . '/filler' . $i . '.php',
                "<?php\nfunction filler_$i(int \$x): int {\n    \$y = \$x + $i;\n    \$y = \$y * 3 - 7;\n    if (\$y > 911) {\n        \$y -= 911;\n    }\n    return \$y % 997;\n}\n");
        }
        $this->mintDecoy($this->corpus . '/.phpdup-cache');
        chdir($this->corpus);
        try {
            $app = new ServeApplication(queue: new JobQueue(), useCache: true, serveWorkers: 2);
            $served = $this->serveHandle($app);
            self::assertSame([], $this->fabricated($served), 'forked reads honour the gate the parent armed pre-construction');
            self::assertStringContainsString('shared_util', $this->fingerprint($served));
        } finally {
            chdir($this->savedCwd);
        }
    }

    /**
     * The async worker leg: a RUN frame derives its arm per job. Force
     * a hostile ambient state (a previous frame left the gate armed),
     * then execute one frame directly: the contract posture is
     * cache-off ⇒ derived FALSE, and the process must exit the frame
     * UNARMED — the decision is replayed per frame, never inherited
     * ambient from wherever the last one stopped.
     */
    public function testWorkerFrameDerivesItsArmAndLeavesNoAmbient(): void
    {
        $this->mintDecoy($this->corpus . '/.phpdup-cache');
        AstCache::refuseInRootCacheReads(true); // hostile ambient
        $worker = new AnalysisWorker($this->scratch . '/worker.sock', $this->scratch);
        $executeJob = new \ReflectionMethod($worker, 'executeJob');
        $response = $executeJob->invoke($worker, ['paths' => [$this->corpus]]);

        self::assertSame(200, $response['status'], 'the frame ran: ' . ($response['error'] ?? ''));
        // JsonReporter::build answers with the DECODED payload shape —
        // Application::runAnalyze feeds the same array to $this->json().
        $report = $response['body'];
        self::assertIsArray($report);
        self::assertSame([], $this->fabricated($report), 'a worker with no disk-cache contract has no poisoned read to serve');
        self::assertFalse(AstCache::refusesInRootCacheReads(),
            'the per-frame derivation CLEARED the ambient arm — flag state is replayed every frame, both directions');
    }

    // ---- drivers ----

    /**
     * Mint the poison: wipe the cache dir so every run sees ONLY the
     * planted blob, then forge — twin.php's parsed stmts under real.php's
     * content key (the exact shell-S25 AstCache::put idiom).
     */
    private function mintDecoy(string $cacheDir): void
    {
        self::deleteTree($cacheDir);
        $parser = (new \PhpParser\ParserFactory())->createForHostVersion();
        $stmts = $parser->parse((string)file_get_contents($this->corpus . '/twin.php'));
        self::assertIsArray($stmts);
        (new AstCache($cacheDir))->put($this->corpus . '/real.php', $stmts);
    }

    /**
     * Run `analyze` through the real Command::execute() door, pointing
     * cache_dir at the in-root poison (root config file — the same
     * admission the shell-S25 e2e uses).
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function analyzeViaCli(array $extra = []): array
    {
        $configPath = $this->scratch . '/cfg-' . md5(json_encode($extra) ?: '') . '.json';
        file_put_contents($configPath, json_encode(['cache_dir' => $this->corpus . '/.phpdup-cache']) ?: '{}');
        $jsonPath = $this->scratch . '/out-' . md5(json_encode($extra) ?: '') . '.json';
        @unlink($jsonPath);

        $app = new SymfonyApplication('phpdup', '0.1.0');
        $app->add(new Command());
        $tester = new CommandTester($app->find('analyze'));
        $exit = $tester->execute(array_merge([
            'paths'    => [$this->corpus],
            '--config' => $configPath,
            '--json'   => $jsonPath,
        ], $extra));
        self::assertSame(0, $exit, 'a cold (or trusted) run exits 0 by doctrine: ' . $tester->getDisplay());

        $report = json_decode((string)@file_get_contents($jsonPath), true);
        self::assertIsArray($report, 'the --json output must be valid JSON');

        return $report;
    }

    /**
     * Drive the SYNC serve channel in-process — the same handle() the
     * daemon answers the wire with — over the same absolute payload.
     *
     * @return array<string, mixed>
     */
    private function serveAnalyze(): array
    {
        return $this->serveHandle(new ServeApplication(queue: new JobQueue(), useCache: true));
    }

    /**
     * @return array<string, mixed>
     */
    private function serveHandle(ServeApplication $app): array
    {
        $response = $app->handle(
            'POST',
            '/analyze',
            (string)json_encode(['paths' => [$this->corpus]]),
            ['content-type' => 'application/json'],
        );
        self::assertSame(200, $response['status'], 'the serve answer must be 200: ' . $response['body']);
        $report = json_decode($response['body'], true);
        self::assertIsArray($report, 'serve answers with a JSON report: ' . $response['body']);

        return $report;
    }

    /**
     * Structural fabrication marker (shell-S25 law): the blob stores
     * twin.php's tree under real.php's content key, so "served" ⇔ a
     * cluster member named decoy_fn reported AT real.php.
     *
     * @param array<string, mixed> $report
     * @return list<array<string, mixed>>
     */
    private function fabricated(array $report): array
    {
        $fabricated = [];
        foreach ($report['clusters'] ?? [] as $cluster) {
            foreach ($cluster['members'] ?? [] as $member) {
                if (($member['name'] ?? null) === 'decoy_fn'
                    && str_ends_with((string)($member['file'] ?? ''), '/real.php')) {
                    $fabricated[] = $member;
                    break 2;
                }
            }
        }

        return $fabricated;
    }

    /**
     * The shared oracle's normal form: every reported member as
     * name@basename#line, sorted — shape-comparable across the two
     * channels' payloads without inheriting their key-order differences.
     *
     * @param array<string, mixed> $report
     */
    private function fingerprint(array $report): string
    {
        $lines = [];
        foreach ($report['clusters'] ?? [] as $cluster) {
            foreach ($cluster['members'] ?? [] as $member) {
                $lines[] = ((string)($member['name'] ?? '?'))
                    . '@' . basename((string)($member['file'] ?? '?'))
                    . '#' . (string)($member['line'] ?? $member['startLine'] ?? '?');
            }
        }
        sort($lines);

        return implode("\n", $lines);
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
