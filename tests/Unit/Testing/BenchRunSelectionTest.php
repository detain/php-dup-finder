<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;

/**
 * once-S93 / PD-BENCH-07 — the wrong-generation-mixing pin for
 * bench/score.php's run selector (plan acceptance item 1's test leg).
 *
 * The default `php bench/score.php` used to rank `bench/results/*.json`
 * by file mtime, so a restored or re-copied stale artifact (fresh mtime,
 * old generation) — or a comparative-shaped file that is not a run at
 * all — could silently become the scored generation. Selection is now
 * provenance-driven (`generated_at` desc, name asc on ties, mtime never
 * consulted, foreign generations flagged). End-to-end footer/subprocess
 * contract lives in tests/Integration/BenchScoreProvenanceTest.php; this
 * belt pins the selector truth tables in-process through the
 * PHPDUP_BENCH_SCORE_LIB seam.
 *
 * Every case is run against a scratch directory of hand-minted run
 * JSONs with scrambled modification times: if any assertion here ever
 * passes only because of mtime, the mutation of pickLatestRun back to
 * `usort(filemtime ...)` turns it red — the selection law is what is
 * under test, never the filesystem's notion of "latest".
 */
final class BenchRunSelectionTest extends TestCase
{
    private string $root;

    /** @var list<string> temp files/dirs to delete */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        if (!defined('PHPDUP_BENCH_SCORE_LIB')) {
            define('PHPDUP_BENCH_SCORE_LIB', true);
        }
        require_once $this->root . '/bench/score.php';
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tmp) as $p) {
            if (is_dir($p)) {
                @rmdir($p);
            } else {
                @unlink($p);
            }
        }
        $this->tmp = [];
    }

    /**
     * The acceptance-named mixing scenario: a set whose shas and
     * timestamps disagree about which generation is newest. Selection
     * must take exactly one generation — the one with the newest
     * provenance — accept the rest into the ranking (flag material),
     * and never seat a foreign generation.
     */
    public function testMixedShaTimestampSetScoresOnlyNewestProvenance(): void
    {
        $dir = $this->scratchDir();
        $this->writeRun($dir, 'run-gen-a.json', '2026-12-01T00:00:00+00:00', 'sha-aaaa');
        $this->writeRun($dir, 'run-gen-b.json', '2026-12-03T00:00:00+00:00', 'sha-bbbb');
        $this->writeRun($dir, 'run-gen-c.json', '2026-12-02T00:00:00+00:00', 'sha-cccc');
        // Scramble mtimes so mtime-ranking would pick a different file
        // than provenance-ranking does (the old bug, made observable).
        touch($dir . '/run-gen-a.json', time() + 3600);
        touch($dir . '/run-gen-b.json', time() - 7200);
        touch($dir . '/run-gen-c.json', time() + 1800);

        $skipped = [];
        $accepted = [];
        $chosen = \pickLatestRun($dir, $skipped, $accepted);

        self::assertIsArray($chosen, 'a provenanced dir must select');
        self::assertSame('run-gen-b.json', $chosen['file'], 'newest generated_at wins');
        self::assertSame('sha-bbbb', $chosen['sha'], 'the winner must be the newest generation, not a mix');
        self::assertSame([], $skipped, 'all three are scorable generations; ranking is not rejecting');
        self::assertSame(
            ['run-gen-b.json', 'run-gen-c.json', 'run-gen-a.json'],
            array_column($accepted, 'file'),
            'accepted census is newest-first (foreign-generation flag material)',
        );

        // The flag: every accepted candidate whose recorded sha differs
        // from the winner's is named as foreign — never silently merged.
        $notice = \foreignGenerationNotice($chosen, $accepted);
        self::assertIsString($notice);
        self::assertStringContainsString('scored only the newest generation run-gen-b.json', $notice);
        self::assertStringContainsString('run-gen-c.json (sha sha-cccc)', $notice);
        self::assertStringContainsString('run-gen-a.json (sha sha-aaaa)', $notice);
    }

    /**
     * A stale generation copied in "just now" (future mtime, ancient
     * provenance) must never beat the genuine newest run — the exact
     * class of artifact mtime-guessing used to score.
     */
    public function testStaleCopyWithLyingMtimeNeverSeatsTheScoringGeneration(): void
    {
        $dir = $this->scratchDir();
        $stale = $this->writeRun($dir, 'run-stale-restore.json', '2020-01-01T00:00:00+00:00', 'sha-old');
        touch($stale, time() + 7200);
        $current = $this->writeRun($dir, 'run-current.json', '2026-12-04T00:00:00+00:00', 'sha-new');
        touch($current, 1_000_000);

        $skipped = [];
        $accepted = [];
        $chosen = \pickLatestRun($dir, $skipped, $accepted);

        self::assertIsArray($chosen);
        self::assertSame('run-current.json', $chosen['file'], 'provenance must win over mtime');
        self::assertSame($current, $chosen['path']);
        self::assertSame([], $skipped);
    }

    /**
     * Comparative-shaped artifacts (rows[] + phpdup_sha, NO generated_at —
     * UTC-stable per bench/results/README law 2) are refused as default
     * candidates WITH a reason, even when their mtime is the freshest in
     * the directory.
     */
    public function testComparativeShapedForeignArtifactIsRefusedNotSilentlyMixed(): void
    {
        $dir = $this->scratchDir();
        $comparative = $dir . '/s85-comparative-tests-fixtures.json';
        file_put_contents($comparative, json_encode([
            'corpus' => 'tests/Fixtures', 'phpdup_sha' => '6ac5809c',
            'rows' => [['tool' => 'phpcpd', 'count' => 3]],
        ]));
        touch($comparative, time() + 9999);
        $this->writeRun($dir, 'run-provenanced.json', '2026-12-01T00:00:00+00:00', 'sha-real');

        $skipped = [];
        $chosen = \pickLatestRun($dir, $skipped);

        self::assertIsArray($chosen);
        self::assertSame('run-provenanced.json', $chosen['file']);
        self::assertCount(1, $skipped);
        self::assertSame('s85-comparative-tests-fixtures.json', $skipped[0]['file']);
        self::assertStringContainsString('no generated_at', $skipped[0]['reason']);
    }

    /**
     * Fail-loud posture: when NOTHING carries trustworthy provenance the
     * selector returns null (the driver then prints [skip] and writes a
     * provenance-headed empty table) — there is no silent mtime fallback
     * to a wrong/unknown generation, ever.
     */
    public function testProvenancelessDirSelectsNothingNoSilentFallback(): void
    {
        $dir = $this->scratchDir();
        file_put_contents($dir . '/run-bogus-ts.json', json_encode([
            'generated_at' => 'definitely-not-a-date', 'rows' => [],
        ]));
        file_put_contents($dir . '/run-no-rows.json', json_encode([
            'generated_at' => '2026-12-01T00:00:00+00:00',
        ]));
        file_put_contents($dir . '/notes.json', '{ not json');

        $skipped = [];
        self::assertNull(
            \pickLatestRun($dir, $skipped),
            'a dir of unprovenanced JSONs must select nothing — never fall back to mtime',
        );
        self::assertCount(3, $skipped, 'every rejected candidate is named with a reason');
        $reasons = implode("\n", array_map(static fn(array $s): string => $s['file'] . ': ' . $s['reason'], $skipped));
        self::assertStringContainsString('untrusted provenance', $reasons);
        self::assertStringContainsString('no rows[]', $reasons);
        self::assertStringContainsString('not valid JSON', $reasons);
    }

    /**
     * Equal provenance timestamps resolve deterministically by name —
     * never by mtime, never by glob order.
     */
    public function testEqualProvenanceTiesBreakByName(): void
    {
        $dir = $this->scratchDir();
        $later = $this->writeRun($dir, 'run-z-tie.json', '2026-12-01T00:00:00+00:00', 'sha-same');
        $earlier = $this->writeRun($dir, 'run-a-tie.json', '2026-12-01T00:00:00+00:00', 'sha-same');
        touch($later, time() + 3600);
        touch($earlier, time() - 3600);

        $skipped = [];
        $chosen = \pickLatestRun($dir, $skipped);

        self::assertIsArray($chosen);
        self::assertSame('run-a-tie.json', $chosen['file']);
        self::assertSame($earlier, $chosen['path']);
        // Same sha on both: no foreign generation exists to flag.
        self::assertNull(\foreignGenerationNotice($chosen, [['file' => 'run-a-tie.json', 'sha' => 'sha-same'], ['file' => 'run-z-tie.json', 'sha' => 'sha-same']]));
    }

    /**
     * Pre-once-S93 files (generated_at, no sha) still rank honestly by
     * timestamp, expose sha=null instead of an invented value, and count
     * as foreign to a stamped winner — disclosed, never silently trusted.
     */
    public function testUnrecordedShaRanksDisclosedAndFlagsForeign(): void
    {
        $dir = $this->scratchDir();
        $this->writeRun($dir, 'run-legacy-nosha.json', '2026-11-21T22:34:28+00:00', null);
        $this->writeRun($dir, 'run-stamped.json', '2026-12-04T00:00:00+00:00', 'sha-stamped');

        $skipped = [];
        $accepted = [];
        $chosen = \pickLatestRun($dir, $skipped, $accepted);

        self::assertIsArray($chosen);
        self::assertSame('run-stamped.json', $chosen['file']);
        self::assertSame('sha-stamped', $chosen['sha']);
        self::assertSame([], $skipped, 'a legacy file is a legitimate older generation, not junk');
        self::assertCount(2, $accepted);
        self::assertNull($accepted[1]['sha'], 'absent sha is disclosed as null, never invented');

        $notice = \foreignGenerationNotice($chosen, $accepted);
        self::assertIsString($notice);
        self::assertStringContainsString('run-legacy-nosha.json (sha not recorded)', $notice);
    }

    // ---------- helpers ----------

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s93-sel-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o777, true);
        $this->tmp[] = $dir;
        return $dir;
    }

    /** @return string the file path */
    private function writeRun(string $dir, string $name, string $generatedAt, ?string $sha): string
    {
        $path = $dir . '/' . $name;
        $meta = [
            'generated_at' => $generatedAt,
            'host' => 'probe-host',
            'php_version' => '8.3.0',
            'rows' => [[
                'corpus' => 'synthetic-fuzz',
                'tool' => 'probe-tool',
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
}
