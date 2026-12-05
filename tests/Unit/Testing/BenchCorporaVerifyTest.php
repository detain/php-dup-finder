<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;

/**
 * once-S165 / PD-BENCH-03 — belt for the two-stage corpora verify channel.
 *
 * The `--verify-only` leg (CI job `bench-corpora-verify`) must:
 *  (a) digest-check the COMMITTED `.ground-truth.json` manifests even
 *      when the planted tree is absent — the fresh-checkout state a CI
 *      runner sees — so a committed manifest drifting from its pin can
 *      never pass on a zero-check again; and
 *  (b) keep LIVE `[reports]` rows hard-failing on drift while the
 *      RETIRED moving-doc row (home-my-refactor) can no longer
 *      self-invalidate the loop. Owner ruling arm a: retire the
 *      figures, keep the channel loud for everything still pinned.
 *
 * In-process through the PHPDUP_CORPORA_LIB seam (DetectionRateTest's
 * pattern). Every fixture is temp-built; the real bench/corpora trees
 * and bench/corpus-pins.txt are only ever read, never written.
 */
final class BenchCorporaVerifyTest extends TestCase
{
    private string $root;

    /** @var list<string> temp files/dirs to delete */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        if (!defined('PHPDUP_CORPORA_LIB')) {
            define('PHPDUP_CORPORA_LIB', true);
        }
        require_once $this->root . '/bench/corpora.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        $this->tmp = [];
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/s165-unit-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($dir, 0o775, true));
        $this->tmp[] = $dir;
        return $dir;
    }

    /** @return array<string,array<string,string>> */
    private function pins(): array
    {
        return readPins($this->root . '/bench/corpus-pins.txt');
    }

    /**
     * HEAD-consistency (the exact assertion the CI leg makes on a clean
     * checkout): each committed manifest equals its pin.
     */
    public function testCommittedManifestsMatchTheirPinsAtHead(): void
    {
        $pins = $this->pins();
        foreach (['synthetic-fuzz', 'text-twins'] as $block) {
            $gt = $this->root . "/bench/corpora/{$block}/.ground-truth.json";
            self::assertFileExists($gt, "{$block}: committed manifest must ship in git");
            self::assertSame(
                $pins[$block]['ground-truth-sha256'],
                hash_file('sha256', $gt),
                "{$block}: committed .ground-truth.json drifted from its [{$block}] pin — re-derive the pin with the recipe in bench/corpus-pins.txt"
            );
        }
    }

    /**
     * Fresh-checkout state (manifest on disk, tree un-planted): a
     * matching manifest passes LOUDLY (named [ok] line), never the old
     * silent [absent] zero-check.
     */
    public function testAbsentTreeStillChecksCommittedManifest(): void
    {
        $gtBytes = json_encode(['clusters' => []], JSON_PRETTY_PRINT);

        $dir = $this->tmpDir() . '/synthetic-fuzz';
        mkdir($dir);
        $this->tmp[] = $dir;
        file_put_contents($dir . '/.ground-truth.json', $gtBytes);

        $pins     = ['synthetic-fuzz' => ['ground-truth-sha256' => hash('sha256', $gtBytes)]];
        $failures = [];
        ob_start();
        verifySynthetic($pins, $dir, $failures);
        $out = (string) ob_get_clean();

        self::assertSame([], $failures);
        self::assertStringContainsString('committed manifest matches', $out);
        self::assertStringNotContainsString('[fail]', $out);

        $dirT = $this->tmpDir() . '/text-twins';
        mkdir($dirT);
        $this->tmp[] = $dirT;
        file_put_contents($dirT . '/.ground-truth.json', $gtBytes);

        $pinsT    = ['text-twins' => ['ground-truth-sha256' => hash('sha256', $gtBytes)]];
        $failures = [];
        ob_start();
        verifyTextTwins($pinsT, $dirT, $failures);
        $outT = (string) ob_get_clean();

        self::assertSame([], $failures);
        self::assertStringContainsString('committed manifest matches', $outT);
    }

    /**
     * Mutation reading of the new rule: with the planted tree absent, a
     * manifest that drifts from its pin must fail LOUD (this is the
     * exact state a clean CI checkout presents).
     */
    public function testManifestDriftWithAbsentTreeFailsLoud(): void
    {
        $dir = $this->tmpDir() . '/synthetic-fuzz';
        mkdir($dir);
        $this->tmp[] = $dir;
        file_put_contents($dir . '/.ground-truth.json', '{"clusters":[]}');

        $pins     = ['synthetic-fuzz' => ['ground-truth-sha256' => str_repeat('f', 64)]];
        $failures = [];
        ob_start();
        verifySynthetic($pins, $dir, $failures);
        $out = (string) ob_get_clean();

        self::assertCount(1, $failures);
        self::assertStringContainsString('digest mismatch', $failures[0]);
        self::assertStringContainsString('[fail]', $out);

        $dirT = $this->tmpDir() . '/text-twins';
        mkdir($dirT);
        $this->tmp[] = $dirT;
        file_put_contents($dirT . '/.ground-truth.json', '{"families":[]}');

        $pinsT    = ['text-twins' => ['ground-truth-sha256' => str_repeat('e', 64)]];
        $failures = [];
        ob_start();
        verifyTextTwins($pinsT, $dirT, $failures);
        self::assertCount(1, $failures);
        ob_end_clean();
    }

    /** No manifest file at all stays the honest [absent] early return. */
    public function testMissingManifestStaysAbsentNotFailed(): void
    {
        $dir = $this->tmpDir() . '/synthetic-fuzz';
        mkdir($dir);
        $this->tmp[] = $dir;

        $pins     = ['synthetic-fuzz' => ['ground-truth-sha256' => str_repeat('a', 64)]];
        $failures = [];
        ob_start();
        verifySynthetic($pins, $dir, $failures);
        $out = (string) ob_get_clean();

        self::assertSame([], $failures);
        self::assertStringContainsString('[absent]', $out);
    }

    /**
     * Retirement shape: a [reports] block WITHOUT a moving-doc row
     * checks nothing for that doc — a host copy drifting no longer
     * self-invalidates the loop (the PD-BENCH-03 death of run-all.sh).
     */
    public function testRetiredMovingDocRowCannotInvalidateTheLoop(): void
    {
        $dir      = $this->tmpDir();
        $docPath  = $dir . '/refactor.md';
        $pinsPath = $dir . '/corpus-pins.txt';
        file_put_contents($docPath, "current bytes v2\n");
        file_put_contents(
            $pinsPath,
            "[reports]\n# home-my-refactor row retired (once-S165); nothing points at \$docPath\n"
        );

        $failures = [];
        ob_start();
        verifyReportDigests($pinsPath, $failures);
        $out = (string) ob_get_clean();

        self::assertSame([], $failures, 'a retired row must not fail — PD-BENCH-03 retirement arm');
        self::assertStringNotContainsString('[fail]', $out);
    }

    /**
     * Non-vacuity of the pair above: a LIVE row whose doc drifted still
     * hard-fails with the refresh wording — enforcement survives
     * retirement for everything still pinned ("a future pin drift fails
     * the leg loud").
     */
    public function testLiveReportsRowDriftStillHardFails(): void
    {
        $dir      = $this->tmpDir();
        $docPath  = $dir . '/refactor.md';
        $pinsPath = $dir . '/corpus-pins.txt';
        file_put_contents($docPath, "drifted bytes — not what was pinned\n");
        file_put_contents(
            $pinsPath,
            "[reports]\nmoving-doc-refactor = {$docPath} 3 B sha256:" . str_repeat('0', 64) . "\n"
        );

        $failures = [];
        ob_start();
        verifyReportDigests($pinsPath, $failures);
        $out = (string) ob_get_clean();

        self::assertCount(1, $failures);
        self::assertStringContainsString('moving-doc-refactor', $failures[0]);
        self::assertStringContainsString('is stale', $failures[0]);
        self::assertStringContainsString('refresh', $failures[0]);
        self::assertStringContainsString('[fail]', $out);
    }

    /**
     * Structural pin of the ruling: the retired row is gone, the live
     * row keeps its teeth. An owner byte-refresh re-adding a
     * home-my-refactor row must land together with restored point
     * figures and this belt's update — never silently.
     */
    public function testReportsRosterMatchesTheRuling(): void
    {
        $rows = parseReportPins($this->root . '/bench/corpus-pins.txt');

        self::assertArrayNotHasKey(
            'home-my-refactor',
            $rows,
            'home-my-refactor was retired by the once-S165 owner ruling; re-adding its byte pin without the figure refresh reopens the PD-BENCH-03 self-invalidation channel'
        );
        self::assertArrayHasKey('phlix-refactor', $rows);
    }
}
