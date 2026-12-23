<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Ml\MlPairClient;
use Phpdup\Parallel\PairScoreWorker;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Similarity\EditCostModel;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S08 (php-dup-finder-once-024) — the ml_pair_allow_private opt-in
 * REACHES the client at both construction sites.
 *
 * The flag was admitted at the Config door (shape + policy validated
 * there) but neither MlPairClient construction site passed it, so an
 * operator who explicitly opted in to a loopback sidecar still got the
 * client's default false at the dial gate: score() null, scoreBatch()
 * null, connectionStatus 'idle', zero accepts — a silent no-op after a
 * fully validated config. Fixed: ClusterStage::buildClusterer() passes
 * allowPrivate to the master-side client and threads
 * $config->mlPairAllowPrivate into the PairScoreWorker twin (which grew
 * the matching promoted bool parameter, default false so every legacy
 * construction stays byte-identical).
 *
 * Pinned both directions, in the fork-zone and serial twins:
 *  (a) opt-in TRUE + loopback literal: the serial client's own
 *      allowPrivate property is true, scoring PROCEEDS against a live
 *      one-shot sidecar, the run-carried client reports 'reachable'
 *      (the summary.ml_status source), and the server proves it was
 *      dialled (child exit 0);
 *  (b) opt-in FALSE + Config-admitted name: the property is false,
 *      score() nulls, status stays 'idle' (fail-closed dial, no
 *      hardcoded-true shortcut in the wiring);
 *  (c) the loud-refusal leg of the same operator surface: a loopback
 *      literal WITHOUT the opt-in throws at the Config door naming the
 *      live key ml_pair_allow_private — the door's opt-in clause stays
 *      key-spelling-first (once-041 lineage; the flag's shell-S43
 *      registration is honoured at the CLI surface, where Command
 *      relabels refusals onto --ml-pair-url) —
 *      the refusal that tells you what to set, never a silent idle;
 *  (d) worker TRUE: PairScoreWorker->score() emits the TIER_ML edge
 *      through the batch endpoint against a live sidecar (server exit 0);
 *  (e) worker default: same pair yields NO ML edge and zero accepts —
 *      the omission of mlPairAllowPrivate defaults exactly to the old
 *      refusing posture;
 *  (f) Socketpair Law: the parameter is a plain bool (reflection pin,
 *      tedWeights precedent);
 *  (g) source belt: all three threading sites are textually present, so
 *      a future refactor that drops one fails before behaviour drift.
 */
final class MlPairConfigWiringTest extends TestCase
{
    // ------------------------------------------------------------------
    // (a) serial twin under the opt-in: dial proceeds, status reports it
    // ------------------------------------------------------------------

    public function testOptInFlowsToTheSerialClientAndScoringProceeds(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }

        [$pid, $port, $server] = $this->forkJsonServer('{"similarity":0.9,"confidence":0.7}');
        $status  = -1;
        $verdict = null;
        try {
            $config  = self::config(['mlPairUrl' => "http://127.0.0.1:$port", 'mlPairAllowPrivate' => true]);
            $stage   = new ClusterStage(exactOnly: false);
            new \ReflectionClass($stage); // existence guard for the property reads below
            // shell-S19 (php-dup-finder-shell-020): the run-status carrier
            // moved from the ClusterStage instance property
            // mlPairClientForRun onto the run's PipelineState
            // ($state->mlPairClient) — pass the state to buildClusterer.
            $state = new PipelineState($config);
            $clusterer = (new \ReflectionMethod(ClusterStage::class, 'buildClusterer'))->invoke($stage, $config, null, $state);

            $client = (new \ReflectionProperty(Clusterer::class, 'mlPairClient'))->getValue($clusterer);
            self::assertInstanceOf(MlPairClient::class, $client, 'buildClusterer must carry the master-side client');
            self::assertTrue(
                (new \ReflectionProperty(MlPairClient::class, 'allowPrivate'))->getValue($client),
                'ml_pair_allow_private:true must reach the serial client (once-024: it never did)',
            );

            // The run-status carrier (shell-S19: $state->mlPairClient feeds
            // summary.ml_status) must be the SAME instance the scorer uses.
            $carried = $state->mlPairClient;
            self::assertSame($client, $carried);

            $a = $this->makeBlock('<?php function f() { return 1; }', 'f');
            $b = $this->makeBlock('<?php function f() { return 1; }', 'f');
            $verdict = $client->score($a, $b);
            self::assertIsArray($verdict, 'opted-in loopback sidecar must be dialled, not refused');
            self::assertSame(0.9, $verdict['similarity']);
            self::assertSame('reachable', $client->connectionStatus(),
                'the ml_status source must read the success (pre-fix runs surfaced idle-and-silent)');
        } finally {
            pcntl_waitpid($pid, $status);
            fclose($server);
        }
        self::assertSame(0, pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1,
            'server must have served the opted-in connection');
    }

    // ------------------------------------------------------------------
    // (b) serial twin without the opt-in: the FALSE value flows too
    // ------------------------------------------------------------------

    public function testDefaultFlowsToTheSerialClientAsRefusal(): void
    {
        // A public-shaped unresolvable name: admitted at the Config door
        // with the opt-in off (admission is shape-only, once-076) and
        // fail-closed at the dial door with zero sockets — hermetic proof
        // that buildClusterer carries the DEFAULT refusal, not a
        // hardcoded true. The loopback refused-WITH-warning leg is (c);
        // the server-proves-zero-accepts leg under the default posture
        // is the worker arm (e) (raw URL, no Config door in between).
        $config = self::config(['mlPairUrl' => 'http://ml-pair-wiring-s08.invalid/score']);
        self::assertFalse($config->mlPairAllowPrivate, 'opt-in defaults off ([OWNER] ruling)');
        $clusterer = (new \ReflectionMethod(ClusterStage::class, 'buildClusterer'))
            ->invoke(new ClusterStage(exactOnly: false), $config);

        $client = (new \ReflectionProperty(Clusterer::class, 'mlPairClient'))->getValue($clusterer);
        self::assertInstanceOf(MlPairClient::class, $client);
        self::assertFalse(
            (new \ReflectionProperty(MlPairClient::class, 'allowPrivate'))->getValue($client),
            'default-off must reach the client too (the wiring carries BOTH values, not just true)',
        );

        $a = $this->makeBlock('<?php function f() { return 1; }', 'f');
        $b = $this->makeBlock('<?php function f() { return 1; }', 'f');
        self::assertNull($client->score($a, $b), 'unresolvable name must fail closed at the dial door');
        self::assertSame('idle', $client->connectionStatus(),
            'a policy refusal is not a liveness event — status stays idle (no false reachable)');
    }

    // ------------------------------------------------------------------
    // (c) loud refusal at the Config door — the warning, not a silent idle
    // ------------------------------------------------------------------

    public function testLoopbackLiteralWithoutOptInRefusesLoudlyAtTheConfigDoor(): void
    {
        try {
            self::config(['mlPairUrl' => 'http://127.0.0.1:8123']);
            self::fail('loopback literal without ml_pair_allow_private must be refused at the Config door');
        } catch (\InvalidArgumentException $e) {
            $message = $e->getMessage();
            self::assertStringContainsString('ml_pair_url', $message);
            self::assertStringContainsString('ml_pair_url (CLI: --ml-pair-url)', $message,
                'the URL lever is spelled both ways (once-104)');
            self::assertStringContainsString('ml_pair_allow_private', $message,
                'the refusal must name the key the operator needs to set');
            self::assertStringNotContainsString('--ml-pair-allow-private', $message,
                'once-041 lineage: this door states the opt-in in its key spelling '
                . '(the shell-S43 argv twin merges upstream and is named at the CLI surface)');
        }
    }

    // ------------------------------------------------------------------
    // (d) worker twin under the opt-in: TIER_ML edge from the live sidecar
    // ------------------------------------------------------------------

    public function testOptInFlowsToTheWorkerAndEmitsTheMlEdge(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }

        // Valid single-result batch body: the batch endpoint is the
        // production path (per-pair retry only on batch-miss), so one
        // request serves the whole run and the one-shot server suffices.
        [$pid, $port, $server] = $this->forkJsonServer('{"results":[{"similarity":0.9,"confidence":0.7}]}');
        $status = -1;
        try {
            [$index, $pairs] = $this->mlCandidatePair();
            $worker = new PairScoreWorker(
                index: $index,
                similarityThreshold: 0.8,
                treeThreshold: 0.85,
                mlPairUrl: "http://127.0.0.1:$port",
                mlPairTimeoutSec: 3,
                mlPairAllowPrivate: true,
            );
            $edges = $worker->score($pairs);

            $ml = array_values(array_filter($edges, static fn(array $e): bool => $e[3] === PairScoreWorker::TIER_ML));
            self::assertCount(1, $ml, 'opted-in worker must surface the ML verdict as an edge (once-024: it idled silent)');
            self::assertSame(0.9, $ml[0][2]);

            $client = (new \ReflectionProperty(PairScoreWorker::class, 'mlPairClient'))->getValue($worker);
            self::assertInstanceOf(MlPairClient::class, $client);
            self::assertTrue((new \ReflectionProperty(MlPairClient::class, 'allowPrivate'))->getValue($client),
                'the fork-zone client itself must carry the opt-in');
        } finally {
            pcntl_waitpid($pid, $status);
            fclose($server);
        }
        self::assertSame(0, pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1,
            'server must have served the opted-in worker dial');
    }

    // ------------------------------------------------------------------
    // (e) worker default: no edge, zero accepts
    // ------------------------------------------------------------------

    public function testWorkerDefaultPostureRefusesTheLoopbackSidecar(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }

        [$pid, $port, $server] = $this->forkJsonServer('{"results":[{"similarity":0.9,"confidence":0.7}]}');
        $status = -1;
        try {
            [$index, $pairs] = $this->mlCandidatePair();
            // mlPairAllowPrivate deliberately OMITTED: every legacy call
            // site (and the golden suite) relies on this being the old
            // refusing posture.
            $worker = new PairScoreWorker(
                index: $index,
                similarityThreshold: 0.8,
                treeThreshold: 0.85,
                mlPairUrl: "http://127.0.0.1:$port",
                mlPairTimeoutSec: 3,
            );
            $edges = $worker->score($pairs);
            self::assertSame([], array_values(array_filter($edges, static fn(array $e): bool => $e[3] === PairScoreWorker::TIER_ML)),
                'no opt-in means no ML edge — batch and retry both refuse at the dial door');
        } finally {
            pcntl_waitpid($pid, $status);
            fclose($server);
        }
        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(1, pcntl_wexitstatus($status), 'the unadmitted worker may not touch the listener');
    }

    // ------------------------------------------------------------------
    // (f) Socketpair Law: plain bool on the wire
    // ------------------------------------------------------------------

    public function testAllowPrivateParameterIsAScalarBoolForTheWire(): void
    {
        $param = null;
        foreach ((new \ReflectionMethod(PairScoreWorker::class, '__construct'))->getParameters() as $p) {
            if ($p->getName() === 'mlPairAllowPrivate') {
                $param = $p;
                break;
            }
        }
        self::assertNotNull($param, 'PairScoreWorker::__construct must expose the mlPairAllowPrivate parameter');
        self::assertSame('bool', (string) $param->getType());
        self::assertTrue($param->isDefaultValueAvailable());
        self::assertFalse($param->getDefaultValue(),
            'the default must keep every pre-existing call site byte-identical to the old refusing posture');
    }

    // ------------------------------------------------------------------
    // (g) source belt: all three threading sites stay textually present
    // ------------------------------------------------------------------

    public function testBothSitesThreadTheConfigValue(): void
    {
        $stage = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Pipeline/Stages/ClusterStage.php');
        self::assertNotFalse($stage);
        self::assertStringContainsString('allowPrivate: $config->mlPairAllowPrivate', $stage,
            'buildClusterer must thread the opt-in into the master-side client');
        self::assertStringContainsString('mlPairAllowPrivate: $config->mlPairAllowPrivate', $stage,
            'the PairScoreWorker twin must thread the same Config value (dual-engine parity)');

        $worker = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Parallel/PairScoreWorker.php');
        self::assertNotFalse($worker);
        self::assertStringContainsString('allowPrivate: $this->mlPairAllowPrivate', $worker,
            'the worker must pass its own parameter to the client it constructs');
    }

    // ==================================================================
    // helpers (self-contained; test files may not share fixture code)
    // ==================================================================

    /** @param array<string,mixed> $extra */
    private static function config(array $extra): Config
    {
        return new Config(...['paths' => ['src'], 'exclude' => []] + $extra);
    }

    private function makeBlock(string $code, string $name): Block
    {
        $stmts = (new \Phpdup\Parsing\AstParser())->parseCode($code);
        $block = new Block(
            file: 'test.php',
            range: new \Phpdup\Util\LineRange(1, 1),
            kind: 'function',
            namespace: null,
            class: null,
            name: $name,
            ast: $stmts[0],
        );
        (new \Phpdup\Normalization\Normalizer(mode: 'aggressive'))->normalize($block);
        return $block;
    }

    /**
     * Two structurally distinct functions through the real preprocess
     * path, so the pair falls past exact-hash/jaccard/containment/IR into
     * the ML candidate lane. Returns the index and the one pair.
     *
     * @return array{0: BlockIndex, 1: list<array{0: string, 1: string}>}
     */
    private function mlCandidatePair(): array
    {
        $corpus = sys_get_temp_dir() . '/phpdup-s08-wire-' . bin2hex(random_bytes(6));
        mkdir($corpus, 0o775, true);
        try {
            file_put_contents($corpus . '/alpha.php', "<?php\nfunction alpha_probe(\$x) { return \$x + 1; }\n");
            file_put_contents($corpus . '/beta.php', "<?php\nfunction beta_probe(\$y) {\n    \$r = [];\n    foreach ((array) \$y as \$k => \$v) {\n        \$r[\$k] = strtoupper((string) \$v);\n    }\n    return \$r;\n}\n");

            $config = new Config(
                paths: [$corpus],
                exclude: [],
                allowedKinds: ['function'],
                incremental: false,
            );
            $state = new PipelineState($config);
            (new ScanningStage())->run($state, new NullOutput());
            (new PreprocessStage(useCache: false))->run($state, new NullOutput());

            $blocks = array_values($state->blocks);
            self::assertCount(2, $blocks, 'corpus shape drift — both functions must extract');
            $index = new BlockIndex();
            foreach ($blocks as $b) {
                $index->add($b);
            }
            self::assertNotSame($blocks[0]->structuralHash, $blocks[1]->structuralHash,
                'exact-hash lane would short-circuit the ML candidate the pins need');
            self::assertLessThan(0.8, (new \Phpdup\Similarity\JaccardSimilarity())->similarity(
                $blocks[0]->ngramBag ?? [],
                $blocks[1]->ngramBag ?? [],
            ), 'jaccard lane would short-circuit the ML candidate the pins need');

            return [$index, [[$blocks[0]->id, $blocks[1]->id]]];
        } finally {
            foreach (glob($corpus . '/*.php') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($corpus);
        }
    }

    /**
     * One-shot loopback server answering a fixed JSON body (S54 idiom).
     * The child exits 0 after serving >=1 request, 1 after serving none
     * within the accept timeout — the parent reads that status as the
     * connection-proof, race-free.
     *
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkJsonServer(string $jsonBody, int $ioTimeoutSec = 5): array
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("loopback bind unavailable: $errstr");
        }
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(0, $port);

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($server);
            $this->markTestSkipped('pcntl_fork failed');
        }
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $conn = @stream_socket_accept($server, $ioTimeoutSec);
            if ($conn === false) {
                fclose($server);
                exit(1);
            }
            stream_set_timeout($conn, $ioTimeoutSec);
            $request = '';
            while (!str_contains($request, "\r\n\r\n")) {
                $chunk = fread($conn, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $request .= $chunk;
            }
            if (preg_match('/^Content-Length: (\d+)$/mi', $request, $m) === 1) {
                $remaining = (int) $m[1];
                while ($remaining > 0) {
                    $chunk = fread($conn, min(8192, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $remaining -= strlen($chunk);
                }
            }
            $response = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: "
                . strlen($jsonBody) . "\r\n\r\n" . $jsonBody;
            @fwrite($conn, $response);
            fclose($conn);
            fclose($server);
            exit(0);
        }
        return [$pid, $port, $server];
    }
}
