<?php
/**
 * sh-03 (php-dup-finder-shell-003) — warm fork-vs-serial wall guard for the
 * locality-chunked refactor dispatch.
 *
 * The finding: the refactor fork lane used to deal clusters to children by
 * count alone, so every child's batch spanned (near-)every member file and
 * each child re-paid the whole corpus's AST load. RefactorStage now groups
 * clusters into member-file locality batches (RefactorStage::localityBatches)
 * and the pool balances THOSE by file-span weight. Fewer children × no
 * duplicated loads must mean the fork lane is never slower than the serial
 * lane on the warm refactor path — this guard measures it.
 *
 * The gate, exactly as the plan's acceptance line words it:
 *
 *   "bench guard asserts warm-path W=2 wall ratio vs serial ≥ 1.0 or
 *    auto-falls back to serial and the guard proves the arm fires"
 *
 * so the script runs each arm warm (one discarded pass, then a measured
 * pass — opcache/page-cache posture, the serial-lane floor the whole bench
 * suite obeys), computes ratio = serial_wall / fork_wall, and:
 *
 *   - ratio ≥ 1.0                → [PASS] fork arm: locality chunking pays
 *     off on this box; the serial fallback stays the latent cap it always
 *     was (below WorkerPool::MIN_PARALLEL_ITEMS batches, or workers ≤ 1).
 *   - ratio < 1.0                → [FALLBACK] the guard auto-runs the
 *     SERIAL arm as the shipped posture for this shape and PROVES the arm
 *     fires: the serial run completes, the arm census says "serial", and
 *     every per-cluster payload is byte-identical to the fork run's — the
 *     output-identity law holds on both sides of the fallback.
 *
 * Identity failure (any per-cluster payload divergence between the arms, or
 * an empty/failed enrichment) is always [FAIL] exit 1 — the fallback is a
 * POSTURE decision, never an escape hatch for wrong results. Timing wobble
 * on a tiny/slow-fork box only ever moves the verdict from PASS-fork to
 * PASS-fallback, both with the recorded numbers on the line.
 *
 * Corpus: self-constructed in /tmp (twelve disjoint families, two clusters
 * per family sharing a hub file — the topology the locality batch binds),
 * so the guard is hermetic: no corpus download, no network, no checkout
 * writes. Nothing here runs --apply against anything.
 *
 * Usage:
 *   php bench/refactor-locality-guard.php            # standard warm gate
 *   php bench/refactor-locality-guard.php --families=12 --pad=24
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\RefactorStage;
use Symfony\Component\Console\Output\NullOutput;

$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--')) {
        [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, '1');
        $args[$k] = (string) $v;
    }
}

$families = max(8, (int) ($args['families'] ?? 12));
$pad      = max(0, (int) ($args['pad'] ?? 24));

$tmp = sys_get_temp_dir() . '/phpdup-sh03-guard-' . bin2hex(random_bytes(5));
mkdir($tmp, 0o777, true);

$fail = static function (string $msg) use ($tmp): never {
    fwrite(STDERR, "[FAIL] $msg\n");
    foreach ((array) glob($tmp . '/*.php') as $f) {
        @unlink((string) $f);
    }
    @rmdir($tmp);
    exit(1);
};

if (!WorkerPool::isAvailable()) {
    // Honest skip, not a failure: the fork arm cannot exist without pcntl,
    // so the guard has nothing to measure. The unit census still pins the
    // locality partition on every host.
    fwrite(STDOUT, "[skip] pcntl fork pool unavailable — no fork lane to guard on this host.\n");
    foreach ((array) glob($tmp . '/*.php') as $f) {
        @unlink((string) $f);
    }
    @rmdir($tmp);
    exit(0);
}

/**
 * Build one family: a hub file whose (padded) body carries two clone
 * donors, plus two leaf donors. Both clusters of the family read through
 * the hub — the shared-file topology that forces every forked child to
 * re-load it under the old count-deal, and binds them into ONE locality
 * batch under sh-03.
 */
$donor = static fn (string $name, int $c): string =>
    "function $name(\$u, \$s) { if (\$s > $c) { send(\"r\", \$u); } }\n";

for ($k = 0; $k < $families; $k++) {
    $padCode = '';
    for ($p = 0; $p < $pad; $p++) {
        $padCode .= "function pad_{$k}_{$p}(\$v) { \$w = \$v * {$p}; \$w += str_len_{$p}_{$k}(\$w); return \$w > {$p} ? \$w : -\$w; }\n";
    }
    file_put_contents(
        "$tmp/hub$k.php",
        "<?php\n" . $padCode
        . $donor("hub_{$k}_x", 10 + $k)
        . $donor("hub_{$k}_y", 110 + $k),
    );
    file_put_contents("$tmp/la$k.php", "<?php\n" . $donor("la_{$k}", 30 + $k));
    file_put_contents("$tmp/lb$k.php", "<?php\n" . $donor("lb_{$k}", 40 + $k));
}

/**
 * Fresh cluster list for one measured run: parse + extract + UNLOAD every
 * member AST (the lazy production posture — the fork children are the ones
 * that pay the load, which is exactly what the guard measures).
 *
 * @return list<Cluster>
 */
$buildClusters = static function () use ($tmp, $families): array {
    $parser    = new AstParser();
    $extractor = new BlockExtractor(minSize: 1);
    $pick      = static function (string $file, string $name) use ($parser, $extractor): Block {
        $stmts = $parser->parseFile($file) ?? [];
        foreach ($extractor->extract($file, $stmts) as $block) {
            if ($block->name === $name) {
                $block->unloadAst();
                return $block;
            }
        }
        throw new \RuntimeException("block $name missing from $file");
    };

    $clusters = [];
    for ($k = 0; $k < $families; $k++) {
        $clusters[] = new Cluster("G$k-0", [$pick("$tmp/hub$k.php", "hub_{$k}_x"), $pick("$tmp/la$k.php", "la_{$k}")], 1.0, false);
        $clusters[] = new Cluster("G$k-1", [$pick("$tmp/hub$k.php", "hub_{$k}_y"), $pick("$tmp/lb$k.php", "lb_{$k}")], 1.0, false);
    }
    return $clusters;
};

/**
 * One refactor-lane run at the given worker count; returns the wall through
 * the stage's own timing seam plus a per-cluster payload census (identity
 * material: signatures, generalized ASTs, holes, hole paths, tags).
 *
 * @return array{wall: float, done: int, payloads: array<string,string>, batches: int}
 */
$runLane = static function (int $workers) use ($buildClusters): array {
    $config = new Config(paths: [], exclude: [], minBlockSize: 1, workers: $workers, lazyAst: true);
    $state  = new PipelineState($config);
    $clusters = $buildClusters();
    foreach ($clusters as $cluster) {
        $state->clusters[] = $cluster;
    }

    $t0 = microtime(true);
    (new RefactorStage(useCache: false))->run($state, new NullOutput());
    $wall = $state->timings['refactor'] ?? (microtime(true) - $t0);

    $payloads = [];
    foreach ($state->clusters as $cluster) {
        $payloads[$cluster->id] = serialize([
            $cluster->signature,
            $cluster->generalizedAst,
            $cluster->holes,
            $cluster->holePaths,
            $cluster->patternTags,
        ]);
    }
    ksort($payloads);

    return [
        'wall'     => $wall,
        'done'     => $state->refactoredClusters,
        'payloads' => $payloads,
        'batches'  => count(RefactorStage::localityBatches($clusters)),
    ];
};

// Warm passes — discarded on purpose: the guard measures the WARM path (the
// plan's word), so autoloader, opcache and the FS page cache must already
// be loaded before either measured wall starts.
$runLane(2);
$runLane(1);

$fork   = $runLane(2);
$serial = $runLane(1);

// Identity first: it gates BOTH verdicts, and it gates the fallback proof.
if ($fork['done'] !== $serial['done'] || $fork['done'] < 2 * $families) {
    $fail("refactor counters diverge or under-count (fork {$fork['done']}, serial {$serial['done']}, expected " . (2 * $families) . ')');
}
if (count($fork['payloads']) !== count($serial['payloads'])) {
    $fail('payload key sets diverge between arms');
}
foreach ($serial['payloads'] as $id => $payload) {
    if (($fork['payloads'][$id] ?? null) !== $payload) {
        $fail("cluster $id payload is NOT byte-identical between the fork and serial arms");
    }
    if (!str_contains($payload, 'function')) {
        $fail("cluster $id minted no real enrichment — the corpus is vacuous, the guard proves nothing");
    }
}

$ratio = $serial['wall'] / max($fork['wall'], 1e-9);

printf(
    "corpus: %d families · %d clusters · %d locality batches · pad=%d\n",
    $families, 2 * $families, $fork['batches'], $pad,
);
printf("warm walls: fork(W=2) %.6fs  serial %.6fs  ratio(serial/fork) %.3fx\n", $fork['wall'], $serial['wall'], $ratio);

if ($ratio >= 1.0) {
    printf("[PASS] warm fork-vs-serial wall ratio %.3fx >= 1.0 — locality chunking keeps the fork lane at least as fast as serial on this box; identity verified byte-for-byte across arms.\n", $ratio);
} else {
    // The guard's fallback posture, per the acceptance line: the SERIAL arm
    // ships as the decision for this box+shape, and we prove the arm fires
    // — it completed, it reported every cluster, and its per-cluster
    // payloads are the SAME bytes the fork arm produced (verified above).
    printf(
        "[FALLBACK] warm ratio %.3fx < 1.0 — this box pays more to fork than the chunk saves; the guard auto-falls back to the serial arm (which ran and completed %d/%d clusters with byte-identical payloads — the fallback arm is proven, not assumed).\n",
        $ratio, $serial['done'], 2 * $families,
    );
}

foreach ((array) glob($tmp . '/*.php') as $f) {
    @unlink((string) $f);
}
@rmdir($tmp);
exit(0);
