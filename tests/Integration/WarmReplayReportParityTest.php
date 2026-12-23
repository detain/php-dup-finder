<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * once-S06 (php-dup-finder-once-022) — the warm cluster-cache replay must
 * rebuild the block index, so `declared_twins` and `architectural_findings`
 * match a cold run of the same bytes.
 *
 * The defect: ClusterStage's replay branch returned after serving clusters
 * from the snapshot but BEFORE buildIndex() — and BOTH report-time twin
 * consumers (ReportStage's DeclaredTwinAnalyzer, and the --symbols mount of
 * SymbolDuplicationAnalyzer) are guarded on `$state->index !== null`. A warm
 * re-run therefore emitted an EMPTY declared_twins table and zero symbol
 * findings where the cold run emitted both: a silent provenance loss,
 * discovered as a 237-file empirical cold-vs-warm pair.
 *
 * The empirical pair is this test: a generated 237-file corpus carrying
 *   - a near-clone family lattice (clusters on both legs),
 *   - a HOLDING doc-comment twin claim ("Mirrors TlsClientB.php") and a
 *     DRIFTED one ("Kept in sync with TlsClientB.php" on a structurally
 *     distant claimant — which additionally attaches the declared-twin-drift
 *     warning onto the claimant's architectural_findings),
 *   - a TLS option-divergence pair under an armed drift_flags vocabulary —
 *     the generalizedAst witness: ClusterCache::save() strips that AST, and
 *     the DriftAnalyzer option arm reads it. The law that keeps warm honest
 *     is that RefactorStage re-anti-unifies EVERY cluster (serial unify()
 *     or the fork merge) BEFORE ReportStage mounts the analyzers, so the
 *     replayed AST-null is rebuilt on both legs and the option finding is
 *     never silently cold-only. This test pins that rebuild law; if anyone
 *     ever routes reports around the refactor stage, this pair goes red
 *     instead of the report silently diverging (acceptance 2 — no skip-note
 *     is emitted because the pipeline never skips: a note would LIE).
 *
 * The acceptance pair: cold report vs warm report of the same bytes must be
 * equal on declared_twins and architectural_findings verbatim, and the whole
 * payload byte-for-byte except the three known RUN-STATE lines
 * (summary.clusters_replayed, summary.files_reused, summary.files_processed
 * — the IndexStore/cluster-cache counters that exist precisely to differ
 * between a cold and a warm run; the sibling RelocationWarmReplayTest pins
 * the same law on the member-anchoring surface).
 *
 * Goldens are unaffected BY DESIGN: they run cold (fresh cache dirs), which
 * is exactly why this pair had to be an Integration empirical, not a golden.
 */
final class WarmReplayReportParityTest extends TestCase
{
    private const CORPUS_FILE_COUNT = 237;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string) sys_get_temp_dir() . '/phpdup-s06-parity-' . uniqid('', true);
        mkdir($this->tmp . '/corpus', 0o775, true);
        mkdir($this->tmp . '/reports', 0o775, true);
        $this->writeCorpus();
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmp);
    }

    public function testColdAndWarmReportsMatchOnTwinAndFindingSurfaces(): void
    {
        $cache = $this->tmp . '/cache';
        mkdir($cache, 0o775, true);

        // ————— COLD: fresh cache, full pipeline.
        $cold = $this->analyze($cache, $this->tmp . '/reports/cold.json', 'cold');
        self::assertSame(0, $cold['rc'], 'cold run must exit 0' . $this->tailOf($cold['out']));
        $coldReport = $this->report($this->tmp . '/reports/cold.json');

        // Non-vacuity of the corpus itself: clusters exist and the scan
        // really saw all 237 files (once-022's empirical pair scale).
        self::assertGreaterThanOrEqual(
            1,
            (int) $coldReport['summary']['clusters'],
            'the corpus must produce clusters or the whole pair is vacuous',
        );
        self::assertSame(
            self::CORPUS_FILE_COUNT,
            (int) $coldReport['summary']['files_scanned'],
            'the probe corpus must be exactly the 237-file empirical scale',
        );

        // Non-vacuity of the twin surface: one HOLDING claim and one DRIFTED
        // claim are harvested on the cold leg (pre-fix, the warm leg below
        // loses BOTH rows — this is the line the fix earns).
        $coldTwins = $coldReport['declared_twins'] ?? [];
        $coldVerdicts = array_map(static fn (array $r): string => (string) $r['verdict'], $coldTwins);
        self::assertContains('holds', $coldVerdicts, 'the holding claim must be harvested cold');
        self::assertContains('drifted', $coldVerdicts, 'the drifted claim must be harvested cold');

        // Non-vacuity of the analyzers: the drift-option arm (AST-backed),
        // the twin-drift annotation (index-backed) and the symbol mount
        // (index-backed) all fire on the cold leg.
        $coldCodes = $this->findingCodes($coldReport);
        self::assertContains('drift-option-divergence', $coldCodes,
            'the armed drift_flags vocabulary must produce the option-divergence note cold');
        self::assertContains('declared-twin-drift', $coldCodes,
            'the drifted claimant cluster must carry the twin-drift warning cold');
        self::assertNotEmpty(array_intersect(['symbol-pair-merged', 'symbol-pair-shadow'], $coldCodes),
            'the --symbols lane must mount and file at least one pair cold');

        // ————— WARM: same bytes, same cache → cluster-cache replay.
        $warm = $this->analyze($cache, $this->tmp . '/reports/warm.json', 'warm');
        self::assertSame(0, $warm['rc'], 'warm replay must exit 0' . $this->tailOf($warm['out']));
        self::assertMatchesRegularExpression('/reused \d+ clusters from cache/', $warm['out'],
            'the replay witness: the cluster cache must actually serve this run');

        // Acceptance 1, verbatim: declared_twins equal, cold vs warm.
        $warmReport = $this->report($this->tmp . '/reports/warm.json');
        self::assertSame(
            $coldReport['declared_twins'],
            $warmReport['declared_twins'] ?? null,
            'a warm replay must emit the SAME declared_twins table as the cold run '
            . '(the once-022 defect: replay returned before buildIndex, so the '
            . 'index-guarded twin pass emitted nothing)',
        );

        // Acceptance 1, second half: architectural_findings multiset equal.
        self::assertSame(
            $coldCodes,
            $this->findingCodes($warmReport),
            'architectural_findings must be multiset-equal cold vs warm '
            . '(symbol mount and twin-drift annotation are both index-guarded)',
        );

        // Acceptance 2 pinned as a law: the option-divergence note rides the
        // generalizedAst that ClusterCache::save() strips — the warm leg must
        // still carry it, which holds exactly while RefactorStage re-unifies
        // replayed clusters before ReportStage mounts analyzers.
        self::assertContains('drift-option-divergence', $this->findingCodes($warmReport),
            'the cache-stripped generalizedAst must be rebuilt before drift analysis — '
            . 'a warm run may never silently drop the option-divergence note its cold twin emits');

        // Full-payload fence: byte-identical except the three run-state
        // counter lines (each stripped from BOTH payloads exactly once — the
        // preg_match counts are the non-vacuity witnesses).
        $cBytes = (string) file_get_contents($this->tmp . '/reports/cold.json');
        $wBytes = (string) file_get_contents($this->tmp . '/reports/warm.json');
        self::assertMatchesRegularExpression('/"clusters_replayed": false,/', $cBytes);
        self::assertMatchesRegularExpression('/"clusters_replayed": true,/', $wBytes);
        $strip = static function (string $json): string {
            foreach (['clusters_replayed', 'files_reused', 'files_processed'] as $field) {
                $pattern = $field === 'clusters_replayed'
                    ? '/\n\s*"clusters_replayed": (?:true|false),/'
                    : '/\n\s*"' . $field . '": \d+,/';
                self::assertSame(1, preg_match($pattern, $json), "run-state key {$field} present exactly once");
                $json = (string) preg_replace($pattern, '', $json, 1);
            }
            return $json;
        };
        self::assertSame($strip($cBytes), $strip($wBytes),
            'the warm replay payload must equal the cold scan byte-for-byte, '
            . 'bar the summary.clusters_replayed/files_reused/files_processed run-state lines');
    }

    // ------------------------------------------------------------------ corpus

    /**
     * 237 files: the TlsClientA/B option-drift pair (2) + 235 gate family
     * members spread over 20 structurally distinct families. Family bodies
     * differ by planted constants so clusters stay family-pure and
     * deterministic; members differ by name only.
     */
    private function writeCorpus(): void
    {
        // Claimant A: the holding twin (near-identical to B, claims it).
        file_put_contents($this->tmp . '/corpus/TlsClientA.php', <<<'PHP'
            <?php
            namespace Parity\Endpoint;

            class TlsClientA
            {
                /**
                 * Mirrors TlsClientB.php
                 */
                public function connect(string $host, int $port)
                {
                    $ctx = stream_socket_client($host . ':' . $port, $errno, $errstr, 5.0);
                    if ($ctx === false) {
                        throw new \RuntimeException('connect failed: ' . $errstr);
                    }
                    stream_set_option($ctx, 6, STREAM_CRYPTO_METHOD_TLS_CLIENT, 1);
                    return $ctx;
                }
            }
            PHP);

        // Target B: same shape, divergent TLS option argument (the 1-vs-0
        // arm DriftAnalyzer's option predicate reports).
        file_put_contents($this->tmp . '/corpus/TlsClientB.php', <<<'PHP'
            <?php
            namespace Parity\Endpoint;

            class TlsClientB
            {
                public function connect(string $host, int $port)
                {
                    $ctx = stream_socket_client($host . ':' . $port, $errno, $errstr, 5.0);
                    if ($ctx === false) {
                        throw new \RuntimeException('connect failed: ' . $errstr);
                    }
                    stream_set_option($ctx, 6, STREAM_CRYPTO_METHOD_TLS_CLIENT, 0);
                    return $ctx;
                }
            }
            PHP);

        for ($i = 1; $i <= self::CORPUS_FILE_COUNT - 2; $i++) {
            $family = intdiv($i - 1, 12); // 20 families, last one short
            $body = self::gateMethod($i, $family);
            $claim = $i === 1 ? "\n    /**\n     * Keeps in sync with TlsClientB.php\n     */" : '';
            file_put_contents(
                $this->tmp . sprintf('/corpus/Gate%03d.php', $i),
                "<?php\n\nnamespace Parity\\Gate;\n\nclass Gate{$i}\n{\n    public function go(int \$v): int\n    {{$claim}\n{$body}\n    }\n}\n",
            );
        }
    }

    /** One gate body; $family constants make families structurally distinct. */
    private static function gateMethod(int $i, int $family): string
    {
        $mul = 2 + $family;
        $off = 7 + $family;
        $cap = 3 + $family;

        return "        \$a = \$v * {$mul};\n"
            . "        \$b = abs(\$a - {$off});\n"
            . "        if (\$b > {$cap}) {\n"
            . "            \$b = \$b + \$a;\n"
            . "        } else {\n"
            . "            \$b = min(\$b, \$a);\n"
            . "        }\n"
            . "        if (\$b === {$i}) {\n"
            . "            throw new \\RuntimeException('gate ' . {$i});\n"
            . "        }\n"
            . "        return \$b;";
    }

    // -------------------------------------------------------------------- CLI

    /**
     * Run the real CLI over the corpus. --workers 1 pins the serial path so
     * both legs share one deterministic assignment law; --max-df 1.0 opens
     * the candidate-generation gate for the small families (same posture as
     * CliDriftVocabularyTest); --symbols arms the index-guarded mount whose
     * replay behaviour is half of this finding; drift_flags arms the
     * AST-backed option predicate. Same cfg on both legs (the config key
     * binds the cache — identical knobs, identical key, guaranteed hit).
     *
     * @return array{rc:int,out:string}
     */
    private function analyze(string $cacheDir, string $jsonPath, string $label): array
    {
        $config = $this->tmp . '/cfg.json';
        if (!is_file($config)) {
            file_put_contents($config, (string) json_encode([
                'cache_dir' => $cacheDir,
                'drift_flags' => [
                    'predicates' => ['sanitizer-divergence', 'guard-drift', 'odd-one-out', 'copy-paste-literal'],
                    'sanitizers' => [],
                    'auth' => [],
                    'options' => ['STREAM_CRYPTO_METHOD_TLS_CLIENT'],
                ],
            ]));
        }
        $cmd = sprintf(
            '%s %s analyze %s --json %s --workers 1 --min-impact 0 --max-df 1.0 --symbols --config %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 2) . '/bin/phpdup'),
            escapeshellarg($this->tmp . '/corpus'),
            escapeshellarg($jsonPath),
            escapeshellarg($config),
        );
        $lines = [];
        exec($cmd, $lines, $rc);
        return ['rc' => $rc, 'out' => implode("\n", $lines)];
    }

    // ---------------------------------------------------------------- report

    /** @return array<string,mixed> */
    private function report(string $path): array
    {
        self::assertFileExists($path, 'the --json sink must carry a complete report');
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded, 'the JSON report must parse');
        return $decoded;
    }

    /**
     * Sorted multiset of architectural finding codes across all clusters.
     *
     * @param array<string,mixed> $report
     * @return list<string>
     */
    private function findingCodes(array $report): array
    {
        $codes = [];
        foreach ($report['clusters'] as $cluster) {
            foreach ($cluster['architectural_findings'] ?? [] as $finding) {
                $codes[] = (string) ($finding['code'] ?? '');
            }
        }
        sort($codes);
        return $codes;
    }

    private function tailOf(string $out): string
    {
        return $out === '' ? '' : "\n--- last lines ---\n" . implode("\n", array_slice(explode("\n", $out), -8));
    }

    // ------------------------------------------------------------------
    // sh-09 fix round 1 (C1): cross-cluster SHARED members.
    // ------------------------------------------------------------------

    /**
     * The once-022 pair above never lists one block under two clusters, so
     * it cannot see the reference-graph breach the lean rows introduced:
     * the Clusterer re-adds phase-1 exact buckets into similarity clusters
     * (medoid ball splits too), and BlockAstLoader's engine-040 sweep
     * dedupes replayed members by spl_object_id — a loader that mints one
     * DISTINCT snapshot per row double-counts the class, the surplus
     * degrades (relocated-degrade notes) and whole clusters starve below
     * the floor (review round 1 Critical 1: 14→12, 27 notes, on exactly
     * this corpus shape). This pair pins the other axis: warm replay of a
     * corpus that DOES share members stays byte-identical to cold.
     *
     * The corpus is the repo's own src/Reporting subtree — the shape the
     * reviewer's craft starves on the reference-minting build (an if/
     * foreach family repeated inside one file plus near variants across
     * files) — topped up with a planted byte-identical twin pair in one
     * file so the same-file repeat leg cannot drift away with the sources.
     * Non-vacuity is read off the cache bytes themselves: at least one
     * member id must occur in two clusters' row lists, or the pair below
     * proves nothing and this belt re-pins red with a pointer.
     */
    public function testWarmReplayOfCrossClusterSharedMembersStaysByteParity(): void
    {
        $corp  = $this->tmp . '/collcorp';
        $cache = $this->tmp . '/collcache';
        mkdir($corp, 0o775, true);
        mkdir($cache, 0o775, true);

        $copied = 0;
        foreach (glob(dirname(__DIR__, 2) . '/src/Reporting/*.php') ?: [] as $file) {
            copy($file, $corp . '/' . basename($file));
            $copied++;
        }
        self::assertGreaterThanOrEqual(
            20,
            $copied,
            'the src/Reporting subtree is the C1 corpus substrate; it moved — re-pin this belt',
        );
        file_put_contents($corp . '/IntraTwin.php', <<<'PHP'
            <?php

            namespace Parity\Twin;

            class IntraTwin
            {
                public function guardOne(string $path): bool
                {
                    if (!is_dir($path)) {
                        return false;
                    }
                    clearstatcache(true, $path);
                    return is_readable($path);
                }

                public function guardTwo(string $path): bool
                {
                    if (!is_dir($path)) {
                        return false;
                    }
                    clearstatcache(true, $path);
                    return is_readable($path);
                }
            }
            PHP);

        // ————— COLD on the collision corpus.
        $cold = $this->analyzeCollision($cache, $this->tmp . '/coldcoll.json');
        self::assertSame(0, $cold['rc'], 'cold collision run must exit 0' . $this->tailOf($cold['out']));
        $coldReport = $this->report($this->tmp . '/coldcoll.json');
        self::assertGreaterThanOrEqual(1, (int) $coldReport['summary']['clusters'],
            'the collision corpus must produce clusters or the pair is vacuous');

        // Teeth witness, straight off the wire: some member id must ride
        // TWO clusters' lean row lists (the v5 embed shared one object
        // across exactly these rows).
        $idx  = (string) file_get_contents($cache . '/clusters.idx');
        $rows = substr($idx, (int) strpos($idx, 'member_rows'));
        preg_match_all('/s:2:"id";s:10:"([0-9a-f]{8}_\d+)";/', $rows, $found);
        $counts = array_count_values($found[1]);
        $shared = array_filter($counts, static fn (int $n): bool => $n > 1);
        self::assertNotEmpty($shared,
            'the corpus no longer shares a stored member across clusters — this belt went vacuous;'
            . ' re-pin the collision substrate (sh-09 fix round 1, C1)');

        // ————— WARM: same bytes, same cache.
        $warm = $this->analyzeCollision($cache, $this->tmp . '/warmcoll.json');
        self::assertSame(0, $warm['rc'], 'warm replay must exit 0' . $this->tailOf($warm['out']));
        self::assertMatchesRegularExpression('/reused \d+ clusters from cache/', $warm['out'],
            'the replay witness: the cluster cache must actually serve this run');
        self::assertStringNotContainsString('relocated-degrade', $warm['out'],
            'the sweep must degrade NOTHING on a shared-member replay (the C1 breach signature)');
        $warmBytes = (string) file_get_contents($this->tmp . '/warmcoll.json');
        self::assertStringNotContainsString('relocated-degrade', $warmBytes,
            '...and no relocation note may reach the report either');

        self::assertSame(
            $this->stripRunState((string) file_get_contents($this->tmp . '/coldcoll.json')),
            $this->stripRunState($warmBytes),
            'a shared-member warm replay must equal the cold scan byte-for-byte, bar the run-state lines',
        );
    }

    /**
     * The C1 pair runs the DEFAULT knobs (min-impact 10) — the reviewer's
     * exact posture — with only cache_dir and --workers 1 pinned.
     *
     * @return array{rc:int,out:string}
     */
    private function analyzeCollision(string $cacheDir, string $jsonPath): array
    {
        $config = $this->tmp . '/collcfg.json';
        if (!is_file($config)) {
            file_put_contents($config, (string) json_encode(['cache_dir' => $cacheDir]));
        }
        $cmd = sprintf(
            '%s %s analyze %s --json %s --workers 1 --config %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 2) . '/bin/phpdup'),
            escapeshellarg($this->tmp . '/collcorp'),
            escapeshellarg($jsonPath),
            escapeshellarg($config),
        );
        $lines = [];
        exec($cmd, $lines, $rc);
        return ['rc' => $rc, 'out' => implode("\n", $lines)];
    }

    /** Drop exactly the three run-state summary lines, witnessed present. */
    private function stripRunState(string $json): string
    {
        foreach (['clusters_replayed', 'files_reused', 'files_processed'] as $field) {
            $pattern = $field === 'clusters_replayed'
                ? '/\n\s*"clusters_replayed": (?:true|false),/'
                : '/\n\s*"' . $field . '": \d+,/';
            self::assertSame(1, preg_match($pattern, $json), "run-state key {$field} present exactly once");
            $json = (string) preg_replace($pattern, '', $json, 1);
        }
        return $json;
    }

    private function rrmdir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
