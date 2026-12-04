<?php

declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * once-S93 / PD-BENCH-07 — belt for bench/score.php's generation provenance.
 *
 * The no-argument default used to rank `bench/results/*.json` by file
 * mtime, so a restored or re-copied stale artifact (fresh mtime, old
 * generation) — or a comparative-shaped file, which is not a run at all
 * — could silently become the scored generation. Selection is now
 * metadata-driven (generated_at desc, name asc, mtime never consulted),
 * rejected candidates are documented instead of ignored, and the written
 * detection-rate.md carries the exact raw file, both shas and both
 * timestamps it was built from.
 *
 *  1. selection ranks by provenance not mtime (wrong-generation-mixing
 *     pinned: future mtime / past generation never wins);
 *  2. comparative-shaped, non-JSON, rows-less and unparseable-timestamp
 *     candidates are skipped WITH documented reasons — and an all-rejected
 *     dir yields no silent mtime fallback;
 *  3. equal timestamps resolve deterministically by name;
 *  4. the provenance footer names the raw file, tree sha, run sha (or the
 *     honest "not recorded"), ground-truth state and the skip ledger;
 *  5. end-to-end via subprocess: the default scan scores the newest
 *     generation's rows only, the [skip] ledger prints, and the md on
 *     disk carries the footer; explicit-file paths keep their contract
 *     (legacy labelled artifact scored with disclosed provenance; bogus
 *     shape exits 2; missing file exits 0 with the empty headed table).
 *
 * Helpers are exercised in-process through the PHPDUP_BENCH_SCORE_LIB
 * seam (run.php's PHPDUP_BENCH_RUN_LIB pattern); refuse/exit paths run
 * as subprocesses. End-to-end probes live under bench/results/ with
 * unique labels and every pre-existing detection-rate.md byte is
 * restored in tearDown (the file is .gitignored working output).
 */
final class BenchScoreProvenanceTest extends TestCase
{
    private string $root;

    /** @var list<string> temp files/dirs to delete */
    private array $tmp = [];

    /** @var list<string> probe files created under bench/results */
    private array $probes = [];

    /** prior detection-rate.md state (path => [bytes|null]) captured once per test */
    private ?string $mdBackup = null; // raw bytes; null = file did not exist
    private bool $mdCaptured = false;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->probes as $p) {
            @unlink($p);
        }
        $this->probes = [];
        if ($this->mdCaptured) {
            $md = $this->resultsDir() . '/detection-rate.md';
            if ($this->mdBackup === null) {
                @unlink($md);
            } else {
                file_put_contents($md, $this->mdBackup);
            }
            $this->mdCaptured = false;
            $this->mdBackup = null;
        }
        foreach (array_reverse($this->tmp) as $p) {
            if (is_dir($p)) {
                @rmdir($p);
            } else {
                @unlink($p);
            }
        }
        $this->tmp = [];
    }

    // ---------- in-process: selector truth tables (lib seam) ----------

    public function testSelectionRanksByProvenanceNotMtime(): void
    {
        $this->loadScoreLib();
        $dir = $this->scratchDir();

        // Stale generation restored/copied just now: newest mtime, oldest
        // generated_at. This is exactly the artifact the old selector picked.
        $stale = $this->writeRun($dir, 'run-mtime-stale.json', '2020-01-01T00:00:00+00:00', 'aaa');
        touch($stale, time() + 7200);
        // Genuine current generation: ancient mtime, newest generated_at.
        $fresh = $this->writeRun($dir, 'run-mtime-fresh.json', '2024-06-01T00:00:00+00:00', 'bbb');
        touch($fresh, 1_000_000);

        $skipped = [];
        $chosen = \pickLatestRun($dir, $skipped);

        self::assertIsArray($chosen, 'a provenanced dir must select');
        self::assertSame('run-mtime-fresh.json', $chosen['file'], 'provenance must win over mtime');
        self::assertSame($fresh, $chosen['path']);
        self::assertSame([], $skipped, 'both generations are scorable candidates; ranking is not skipping');
    }

    public function testNonRunShapesAreSkippedAndDocumented(): void
    {
        $this->loadScoreLib();
        $dir = $this->scratchDir();

        // comparative.php-shaped artifact: rows[] present but NO generated_at
        // (this is what the old *.json-mtime fallback could score as a "run").
        $comparative = $dir . '/s85-comparative-tests-fixtures.json';
        file_put_contents($comparative, json_encode([
            'corpus' => 'tests/Fixtures', 'phpdup_sha' => '6ac5809c',
            'rows' => [['tool' => 'phpcpd', 'clusters' => 3]],
        ]));
        touch($comparative, time() + 7200); // freshest mtime in the dir — must still lose entirely
        $prose = $dir . '/notes.json';
        file_put_contents($prose, '{ not json');
        $good = $this->writeRun($dir, 'run-provenanced.json', '2024-01-01T00:00:00+00:00', 'good', sha: 'deadbeefcafe');

        $skipped = [];
        $chosen = \pickLatestRun($dir, $skipped);

        self::assertIsArray($chosen);
        self::assertSame('run-provenanced.json', $chosen['file']);
        self::assertSame('deadbeefcafe', $chosen['sha'], 'phpdup_sha in run metadata is consumed');

        $byName = [];
        foreach ($skipped as $s) {
            $byName[$s['file']] = $s['reason'];
        }
        self::assertArrayHasKey('s85-comparative-tests-fixtures.json', $byName);
        self::assertStringContainsString('no generated_at', $byName['s85-comparative-tests-fixtures.json']);
        self::assertArrayHasKey('notes.json', $byName);
        self::assertStringContainsString('not valid JSON', $byName['notes.json']);
    }

    public function testUntrustedTimestampAndRowslessNeverFallBackToMtime(): void
    {
        $this->loadScoreLib();
        $dir = $this->scratchDir();

        // Every file has a fresh mtime; none carries trustworthy provenance.
        $bogus = $dir . '/run-bogus-ts.json';
        file_put_contents($bogus, json_encode([
            'generated_at' => 'definitely-not-a-date', 'rows' => [],
        ]));
        $noRows = $dir . '/run-no-rows.json';
        file_put_contents($noRows, json_encode(['generated_at' => '2024-01-01T00:00:00+00:00']));

        $skipped = [];
        self::assertNull(
            \pickLatestRun($dir, $skipped),
            'no mtime fallback: a dir of unprovenanced JSONs selects nothing',
        );
        self::assertCount(2, $skipped);
        $reasons = implode("\n", array_column($skipped, 'reason'));
        self::assertStringContainsString('untrusted provenance', $reasons);
        self::assertStringContainsString('no rows[]', $reasons);
    }

    public function testEqualTimestampsResolveByNameNotMtime(): void
    {
        $this->loadScoreLib();
        $dir = $this->scratchDir();

        $later = $this->writeRun($dir, 'run-z-tie.json', '2024-05-05T00:00:00+00:00', 'z');
        $earlier = $this->writeRun($dir, 'run-a-tie.json', '2024-05-05T00:00:00+00:00', 'a');
        touch($later, time() + 3600);   // mtime would flip the winner; name order must not

        $skipped = [];
        $chosen = \pickLatestRun($dir, $skipped);
        self::assertIsArray($chosen);
        self::assertSame('run-a-tie.json', $chosen['file'], 'ties break deterministically by name');
        self::assertSame($earlier, $chosen['path']);
    }

    public function testProvenanceFooterCarriesBothShasTimestampsAndLedger(): void
    {
        $this->loadScoreLib();

        $prov = [
            'path' => '/tmp/run-x.json', 'file' => 'run-x.json',
            'generated_at' => '2024-06-01T00:00:00+00:00', 'ts' => 1_717_200_000,
            'sha' => 'abc123def456', 'host' => 'box', 'php_version' => '8.3.0',
        ];
        $block = \buildProvenanceBlock(
            $prov,
            [['file' => 'junk.json', 'reason' => 'not valid JSON']],
            '/repo/.ground-truth.json',
            true,
            10,
            'feed' . 'cafe',
            1_717_300_000,
        );
        $text = implode("\n", $block);
        self::assertStringContainsString('- Scored: ', $text);
        self::assertStringContainsString('- Source run: `run-x.json`', $text);
        self::assertStringContainsString('- Run generated_at: 2024-06-01T00:00:00+00:00 (age ', $text);
        self::assertStringContainsString('- Run sha: abc123def456', $text);
        self::assertStringContainsString('- Skipped scoring candidates', $text);
        self::assertStringContainsString('`junk.json` — not valid JSON', $text);
        self::assertStringContainsString('10 planted clusters', $text);

        // Legacy labelled artifact: no sha recorded => disclosed, never invented.
        $legacy = \buildProvenanceBlock(
            ['path' => '/tmp/once-S09.json', 'file' => 'once-S09.json',
                'generated_at' => '2026-11-21T22:34:28+00:00', 'ts' => 1_763_000_000,
                'sha' => null, 'host' => null, 'php_version' => null],
            [], '/repo/.ground-truth.json', true, 10, 'shasha', 1_763_100_000,
        );
        $legacyText = implode("\n", $legacy);
        self::assertStringContainsString('- Run sha: not recorded', $legacyText);
        self::assertStringContainsString('Skipped scoring candidates: none', $legacyText);

        // Missing ground truth is named in the footer, not silently blanked.
        $noGt = \buildProvenanceBlock(null, [], '/repo/.ground-truth.json', false, 0, 'shasha', time());
        self::assertStringContainsString('MISSING', implode("\n", $noGt));
        self::assertStringContainsString('Source run: none', implode("\n", $noGt));

        // Future-dated runs say so instead of claiming negative age.
        self::assertStringContainsString('future-dated', \formatAge(time() + 86400));
        self::assertStringContainsString('unknown', \formatAge(null));
    }

    // ---------- subprocess: end-to-end contracts ----------

    public function testEndToEndDefaultScanScoresTheRightGenerationOnly(): void
    {
        $label = 's93genprobe' . bin2hex(random_bytes(3));
        $this->captureMd();

        // Chosen: newest generated_at, deliberately ANCIENT mtime, sha recorded.
        $chosenPath = $this->stageRunResult("run-{$label}-chosen.json", '2999-01-01T00:00:00+00:00', 'genprobe-chosen-tool', sha: 'e1e1e1e1');
        touch($chosenPath, 1_000_000);
        // Decoy: ancient generated_at, future mtime — the class of artifact
        // mtime-guessing used to score. Must never reach the table.
        $decoyPath = $this->stageRunResult("run-{$label}-decoy.json", '2000-01-01T00:00:00+00:00', 'genprobe-decoy-tool');
        touch($decoyPath, time() + 7200);
        // Comparative-shape file with the freshest mtime: skip-ledger material.
        $compPath = $this->resultsDir() . "/run-{$label}-comparative.json";
        file_put_contents($compPath, json_encode([
            'corpus' => 'tests/Fixtures', 'phpdup_sha' => 'abc', 'rows' => [['tool' => 'phpcpd']],
        ]));
        touch($compPath, time() + 9999);

        [$rc, $out] = $this->runScore();
        self::assertSame(0, $rc, "score.php must exit 0, got rc={$rc}\nout:\n{$out}");
        self::assertStringContainsString("[info] scoring against {$chosenPath}", $out);
        self::assertStringContainsString('generated_at=2999-01-01T00:00:00+00:00', $out);
        self::assertStringContainsString('phpdup_sha=e1e1e1e1', $out);
        self::assertStringContainsString(
            "[skip] not a scoring candidate: run-{$label}-comparative.json",
            $out,
            'rejected candidates are named, not ignored',
        );
        // The decoy shares the winner's fate as a ranked candidate but not
        // its generation: it LOSES the ranking (old generation) AND trips
        // the foreign-generation flag — the wrong-generation-mixing
        // guarantee is the [warn] line plus its absence from the table.
        self::assertStringContainsString('[warn] once-S93: scored only the newest generation', $out);
        self::assertStringContainsString("run-{$label}-decoy.json (sha not recorded)", $out);

        $md = (string)file_get_contents($this->resultsDir() . '/detection-rate.md');
        self::assertStringContainsString('genprobe-chosen-tool', $md, 'the newest generation is the scored one');
        self::assertStringNotContainsString('genprobe-decoy-tool', $md, 'wrong-generation mixing is pinned out');
        self::assertStringContainsString("- Source run: `run-{$label}-chosen.json`", $md);
        self::assertStringContainsString('- Run generated_at: 2999-01-01T00:00:00+00:00', $md);
        self::assertStringContainsString('- Run sha: e1e1e1e1', $md);
        self::assertMatchesRegularExpression('/- Score tree sha: [0-9a-f]{40}/', $md);
        self::assertStringContainsString("- `run-{$label}-comparative.json` — no generated_at", $md);
    }

    public function testExplicitLegacyLabelledArtifactIsScoredWithDisclosedProvenance(): void
    {
        // A labelled pre-once-S93 artifact (generated_at but no sha — the
        // writer-side gap the host-local Nov-21 once-S09.json has) passed
        // explicitly must be scored with an honest "not recorded", never
        // refused and never given an invented sha. Staged under a unique
        // label: the gitignored host file cannot be a test dependency.
        $this->captureMd();
        $this->stageRunResult('s93-legacy-label.json', '2026-11-21T22:34:28+00:00', 'legacy-probe-tool');
        [$rc, $out] = $this->runScore(['bench/results/s93-legacy-label.json']);
        self::assertSame(0, $rc, "out:\n{$out}");
        self::assertStringContainsString('scoring against', $out);
        self::assertStringContainsString('phpdup_sha=not recorded', $out);

        $md = (string)file_get_contents($this->resultsDir() . '/detection-rate.md');
        self::assertStringContainsString('- Source run: `s93-legacy-label.json`', $md);
        self::assertStringContainsString('- Run sha: not recorded', $md);
    }

    public function testExplicitMissingAndBogusPathsStayHonest(): void
    {
        $this->captureMd();

        // Missing explicit file: [skip] naming it, exit 0, provenance-headed empty table.
        [$rc, $out] = $this->runScore(['bench/results/definitely-not-a-run.json']);
        self::assertSame(0, $rc, "out:\n{$out}");
        self::assertStringContainsString('run JSON not found', $out);
        $md = (string)file_get_contents($this->resultsDir() . '/detection-rate.md');
        self::assertStringContainsString('- Source run: none', $md);

        // Existing but unparseable: the operator named it — hard-fail exit 2.
        $bogus = $this->stageFile('run-s93-bogus.json', '{ definitively not json');
        [$rc, $out] = $this->runScore(['bench/results/run-s93-bogus.json']);
        self::assertSame(2, $rc, "out:\n{$out}");
        self::assertStringContainsString('[err] run JSON shape unexpected', $out);
        self::assertStringContainsString('run-s93-bogus.json', $out);
    }

    // ---------- helpers ----------

    private function loadScoreLib(): void
    {
        if (!defined('PHPDUP_BENCH_SCORE_LIB')) {
            define('PHPDUP_BENCH_SCORE_LIB', true);
        }
        require_once $this->root . '/bench/score.php';
    }

    private function resultsDir(): string
    {
        return $this->root . '/bench/results';
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s93-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o777, true);
        $this->tmp[] = $dir;
        return $dir;
    }

    /** @return string the file path */
    private function writeRun(string $dir, string $name, string $generatedAt, string $tool, ?string $sha = null): string
    {
        $path = $dir . '/' . $name;
        $meta = [
            'generated_at' => $generatedAt,
            'host' => 'probe-host',
            'php_version' => '8.3.0',
            'rows' => [[
                'corpus' => 'synthetic-fuzz',
                'tool' => $tool,
                'error' => null,
                'extra' => ['members' => []],
            ]],
        ];
        if ($sha !== null) {
            $meta['phpdup_sha'] = $sha;
        }
        file_put_contents($path, json_encode($meta));
        $this->tmp[] = $path;
        return $path;
    }

    /** Stage a probe run JSON under the real bench/results dir (auto-removed). */
    private function stageRunResult(string $name, string $generatedAt, string $tool, ?string $sha = null): string
    {
        $path = $this->resultsDir() . '/' . $name;
        $meta = [
            'generated_at' => $generatedAt,
            'host' => 'probe-host',
            'php_version' => '8.3.0',
            'rows' => [[
                'corpus' => 'synthetic-fuzz',
                'tool' => $tool,
                'error' => null,
                'extra' => ['members' => []],
            ]],
        ];
        if ($sha !== null) {
            $meta['phpdup_sha'] = $sha;
        }
        file_put_contents($path, json_encode($meta));
        $this->probes[] = $path;
        return $path;
    }

    private function stageFile(string $name, string $contents): string
    {
        $path = $this->resultsDir() . '/' . $name;
        file_put_contents($path, $contents);
        $this->probes[] = $path;
        return $path;
    }

    private function captureMd(): void
    {
        if ($this->mdCaptured) {
            return;
        }
        $md = $this->resultsDir() . '/detection-rate.md';
        $this->mdBackup = is_file($md) ? (string)file_get_contents($md) : null;
        $this->mdCaptured = true;
    }

    /**
     * @param list<string> $args
     * @return array{0:int, 1:string}
     */
    private function runScore(array $args = []): array
    {
        $cmd = sprintf(
            '%s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->root . '/bench/score.php'),
            implode(' ', array_map('escapeshellarg', $args)),
        );
        $out = [];
        $rc = 0;
        // Pin the subprocess cwd to the repo root: explicit-path arguments
        // are repo-relative (run-all.sh contract) and must resolve the same
        // no matter where phpunit was launched. (A shell cd, not exec()'s
        // 4th argument — the initial-working-directory parameter predates
        // this runtime's support level and must not be assumed.)
        exec('cd ' . escapeshellarg($this->root) . ' && ' . $cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    }
}
