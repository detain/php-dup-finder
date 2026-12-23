<?php
declare(strict_types=1);

namespace Phpdup\Tests\Golden;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\Ranker;
use Phpdup\Reporting\Report;
use Symfony\Component\Console\Output\NullOutput;

require_once __DIR__ . '/../../bin/golden-normalize.php';

/**
 * Golden-file regression tests.
 *
 * Each entry under {@see fixtures()} runs the full Scanning →
 * Preprocess → Cluster → Refactor → JsonReporter pipeline against a
 * fixture corpus and compares the normalised JSON output to a known-
 * good snapshot at tests/Golden/<name>.json.
 *
 * Snapshot updates: set the env var `UPDATE_SNAPSHOTS=1` and rerun
 * the test. The snapshot file is rewritten in place; review the diff
 * before committing. Since once-S93 the regen leg is not silent: the
 * write is read back and asserted against the payload, a vacuous
 * empty rewrite is refused by the per-fixture cluster floor, and the
 * run still ends marked skipped — which the dedicated CI
 * `--fail-on-skipped` Golden leg turns into a hard red, so an
 * unreviewed regeneration can never merge as green.
 *
 * Path fields are normalised to repo-relative form so snapshots stay
 * portable across machines and CI runners (see {@see normalize()}).
 * There are no timing fields stripped here — the claim that there were
 * was the once-220 fiction: the payload carries no wall-clock (disk-
 * verified against the committed goldens), so if a timing field ever
 * rides it, it must enter the snapshots openly, not be hidden by the
 * normalizer.
 */
final class GoldenTest extends TestCase
{
    /**
     * Each row: [fixture dir, snapshot file, exactOnly, minClusters].
     * The minClusters floor (once-S93) is the structural guard that a
     * golden is REAL input: the file asserts detections happened, so an
     * empty-clusters manifest — by drift or by an UPDATE_SNAPSHOTS
     * rewrite over a regressed pipeline — fails loud instead of passing
     * vacuously. Floors sit at the committed-content cluster counts'
     * safe minimum of 1; the exact content is still pinned by the diff.
     *
     * @return array<string, array{0: string, 1: string, 2: bool, 3: int}>
     */
    public static function fixtures(): array
    {
        $base = __DIR__ . '/../Fixtures/';
        return [
            'notify-exact'         => ['notify',   'notify-exact.json',         true,  1],
            'sql-exact'            => ['sql',      'sql-exact.json',            true,  1],
            'optional-near-dups'   => ['optional', 'optional-near-dups.json',   false, 1],
        ];
    }

    /**
     * @dataProvider fixtures
     */
    public function testFixtureMatchesGoldenSnapshot(string $fixtureName, string $snapshot, bool $exactOnly, int $minClusters): void
    {
        $fixtureDir = realpath(__DIR__ . '/../Fixtures/' . $fixtureName);
        $this->assertNotFalse($fixtureDir, "fixture not found: $fixtureName");

        $payload = $this->normalize($this->buildPayload($fixtureDir, $exactOnly));
        $snapshotFile = __DIR__ . '/' . $snapshot;

        if (getenv('UPDATE_SNAPSHOTS') === '1') {
            // once-S93 / once-116: a regen is a WRITE that has to prove it
            // landed, and an empty write is never a pass. Every arm below
            // fails the test loudly; only a fully verified rewrite is
            // allowed to reach the (now genuinely loud) skip marker.
            $written = file_put_contents(
                $snapshotFile,
                (string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            );
            $this->assertNotFalse(
                $written,
                "UPDATE_SNAPSHOTS: the write to $snapshotFile failed — no snapshot was updated."
            );
            $roundTrip = json_decode((string) file_get_contents($snapshotFile), true);
            $this->assertIsArray(
                $roundTrip,
                "UPDATE_SNAPSHOTS: $snapshotFile did not read back as a JSON object."
            );
            $this->assertEquals(
                $payload,
                $roundTrip,
                "UPDATE_SNAPSHOTS: $snapshotFile does not round-trip the payload it claimed to write."
            );
            $this->assertGreaterThanOrEqual(
                $minClusters,
                count($roundTrip['clusters'] ?? []),
                "UPDATE_SNAPSHOTS: refusing a vacuous regen of $snapshot to fewer than $minClusters cluster(s) — the golden must carry real detections (once-116)."
            );
            $this->markTestSkipped(
                "snapshot REGENERATED at $snapshotFile — a WRITE, not a PASS: review the git diff, "
                . "then rerun without UPDATE_SNAPSHOTS=1. The CI Golden --fail-on-skipped leg keeps "
                . "this skip from merging silently."
            );
        }

        $this->assertFileExists($snapshotFile, "missing snapshot $snapshotFile — generate with UPDATE_SNAPSHOTS=1");
        $expected = json_decode((string)file_get_contents($snapshotFile), true);
        $this->assertIsArray($expected);

        // Structural floor on both sides of the diff (once-S93): the
        // committed manifest is real input, and the freshly built payload
        // really detects — so the equality below can never be an
        // empty-equals-empty ceremony.
        $this->assertGreaterThanOrEqual(
            $minClusters,
            count($expected['clusters'] ?? []),
            "golden manifest $snapshot is vacuous: fewer than $minClusters cluster(s) — regenerate from real input, never from a regressed pipeline (once-116)."
        );
        $this->assertGreaterThanOrEqual(
            $minClusters,
            count($payload['clusters'] ?? []),
            "fixture $fixtureName currently yields fewer than $minClusters cluster(s) while $snapshot claims detections — the pipeline lost what the golden pins."
        );

        $this->assertEquals($expected, $payload, "Fixture $fixtureName drifted from $snapshot");
    }

    /** @return array<string,mixed> */
    private function buildPayload(string $fixtureDir, bool $exactOnly): array
    {
        $config = new Config(
            paths: [$fixtureDir],
            exclude: Config::defaults([])->exclude,
            lazyAst: false,
            // E3 / item 6.2 re-baseline: impact is now REMOVABLE DUPLICATED
            // LINES (interval-union x (m-1)/m), so the shipped default
            // floor of 20 lines is far stricter than the old 20-node one
            // and would empty every manifest (measured: notify 12/6, sql
            // 14, optional 8 removable). The goldens pin DETECTION
            // contracts on small synthetic clones, so they run an explicit
            // floor of 5 — the same value the ci.yml smoke leg uses
            // (--min-impact 5) — keeping membership stable across the
            // flip; only impact values move.
            minClusterImpact: 5,
        );
        $state = new PipelineState($config);
        $out   = new NullOutput();
        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: false))->run($state, $out);
        // E2 hermeticity fix: the goldens pin computation, not replay.
        // With the 1.8 emit the live clustersReplayed counter rides the
        // payload — an unwired cluster cache made the snapshot
        // cold-run/warm-run dependent (regenerated false, replayed
        // true). useCache:false on every caching stage, like the
        // RefactorStage leg already did.
        (new ClusterStage(exactOnly: $exactOnly, useClusterCache: false))->run($state, $out);
        (new RefactorStage(useCache: false))->run($state, $out);

        $report = new Report(
            files: count($state->files),
            blocks: count($state->blocks),
            parseErrors: $state->parseErrors,
            clusters: (new Ranker($config->minClusterImpact))->rank($state->clusters),
            config: $config,
            // 0.6 accounting flows into the snapshots too (useCache:false
            // → reused is a tracked 0, never null): the goldens pin the
            // balance law per fixture corpus.
            reusedFiles: $state->reusedFiles,
            processedFiles: $state->processedFiles,
            skippedFiles: $state->skippedFiles,
            // E2 / schema 1.8: the same tracked-not-null posture for the
            // trailing carriers — blocks_oversized (the fixtures hold no
            // oversized declarations, so this pins a tracked ZERO; a
            // future fixture that plants one moves the golden LOUD),
            // the once-S37 scan-signal trio (empty/false for these
            // cache-less drives) and ml_status (null: no ML url wired,
            // no client constructed — the honest absence).
            oversizedBlocks: $state->oversizedBlocks,
            scanNotes: $state->scanNotes,
            parseFailures: $state->parseFailures,
            clustersReplayed: $state->clustersReplayed,
            mlStatus: $state->mlConnectionStatus,
            // E-25 (once-058): the goldens drive a completed ScanningStage,
            // so the scanned-lines denominator is a measured int — the
            // snapshots pin the fixture corpora's true line census next
            // to the duplicated_lines numerator (density, client-side).
            scannedLines: $state->scannedLines,
        );
        return (new JsonReporter())->build($report);
    }

    /**
     * Normalise the freshly built payload to the snapshots' portable
     * form: top-level config.paths (absolute) is dropped — the fixture
     * name in the snapshot filename is enough to identify it — and
     * absolute paths (cluster members, item 5.4 evidence tail) are made
     * repo-relative.
     *
     * The logic lives in exactly one home — phpdup_golden_normalize() in
     * bin/golden-normalize.php — shared with the CI artifact-smoke
     * comparator bin/golden-compare.php (php-dup-finder-once-219: these
     * used to be two copies that drifted).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function normalize(array $payload): array
    {
        $repoRoot = realpath(__DIR__ . '/../..');
        $base = $repoRoot !== false ? $repoRoot . '/' : '';

        return phpdup_golden_normalize($payload, $base, '');
    }
}
