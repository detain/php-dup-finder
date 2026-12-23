<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\RefactorPatchReporter;

/**
 * shell-S48 (OUT[apply-replayed-ranges]) — the apply door: a run whose
 * clusters came from a cluster-cache replay refuses the apply posture
 * loud and with zero bytes, where the OLD posture printed the
 * `phpdup: clusters replayed from the cluster cache — member line ranges
 * are from the saving run…` warning and then WROTE (the PDR /tmp/repro4
 * story). The warning line itself stays exactly where once-S198 placed it
 * for report posture; only the armed posture flips to the typed refusal.
 *
 * Anatomy of each leg (the RelocationWarmReplayTest two-invocation idiom
 * over the REAL bin/phpdup as a child process): cold run arms `--apply`
 * (preview posture by default) and SEEDS the cluster cache — exit 0 and
 * an apply.diff witness prove the door is inert cold (non-vacuity); the
 * source then drifts COMMENT-ONLY, which moves every line number while
 * the structuralHashes survive — the replay serves the SAVING run's
 * ranges. The warm armed run must answer with the family refusal voice at
 * exit 1, with the 'reused … clusters' witness, without the warning line,
 * and with the corpus bytes and the apply directory byte-for-byte intact.
 *
 * Gates on the scratch root: /dev/shm only (the house /tmp-BAN for new
 * writes this era); the corpus is generated in-test (committed fixtures
 * are never touched) and every tree is removed in tearDown.
 */
final class ApplyReplayDoorTest extends TestCase
{
    /** /tmp is banned for new writes this era; TMPDIR points here. */
    private const TMP_ROOT = '/dev/shm';

    /** The refusal's message lead, verbatim — one voice with the belt pin. */
    private const REFUSAL_LEAD = 'a run whose clusters were replayed from the cluster cache: refusing --apply';

    /** The once-S198 warning line, verbatim lead (report posture legs). */
    private const WARNING_LEAD = 'phpdup: clusters replayed from the cluster cache — member line ranges';

    /** The replay witness (ClusterStage's own announce, non-vacuity). */
    // E-88 fold: the banner composes through CountPhrase, so a lone replayed
    // cluster announces "1 cluster". This is a replay OCCURRENCE witness, not
    // a grammar pin (the singular law lives in ClusterStageReuseBannerTest),
    // hence the count-agnostic noun.
    private const REPLAY_WITNESS = '/reused \d+ clusters? from cache/';

    private string $tmp;

    protected function setUp(): void
    {
        self::assertDirectoryIsWritable(self::TMP_ROOT, 'the /dev/shm gate root must be writable');
        $this->tmp = self::TMP_ROOT . '/phpdup-s48-' . uniqid('', true);
        mkdir($this->tmp . '/corpus', 0o775, true);
        foreach (self::corpusFiles() as $rel => $contents) {
            file_put_contents($this->tmp . '/corpus/' . $rel, $contents);
        }
    }

    protected function tearDown(): void
    {
        self::rrmdir($this->tmp);
    }

    public function testWarmReplayArmedPreviewRefusesLoudWhileTheColdRunApplies(): void
    {
        // 1. COLD + armed preview: the door is inert, the run seeds the
        //    cluster cache and writes its apply.diff — the witness that
        //    the refusal below is the replay state, not a broken harness.
        $cold = $this->analyze(['--apply', '--apply-dir', $this->tmp . '/out']);
        self::assertSame(0, $cold['rc'], 'cold armed preview must exit 0' . $this->tail($cold['out']));
        self::assertDoesNotMatchRegularExpression(self::REPLAY_WITNESS, $cold['out'],
            'the cold run must not replay (non-vacuous seed)');
        $diffPath = $this->tmp . '/out/' . RefactorPatchReporter::APPLY_DIFF_FILE;
        self::assertFileExists($diffPath, 'cold preview writes the apply.diff witness: ' . $this->tail($cold['out']));
        self::assertStringContainsString('\\Refactored\\', (string) file_get_contents($diffPath),
            'the preview patch carries the extraction scaffold');
        self::assertStringNotContainsString('refusing --apply', $cold['out'], 'the door must be silent on a cold run');

        // 2. COMMENT-ONLY drift: every line below the header shifts, the
        //    structuralHashes survive — the cluster cache still serves, so
        //    the replayed ranges no longer describe the current bytes.
        $this->driftCorpus();
        $corpusBefore = $this->corpusBytes();
        $outBefore    = $this->treeBytes($this->tmp . '/out');

        // 3. WARM + armed: LOUD refusal at exit 1, naming the replay
        //    provenance; the warning line never fires (the refusal IS the
        //    claim now); ZERO bytes — the corpus tree and the apply
        //    directory come back byte-for-byte identical.
        $warm = $this->analyze(['--apply', '--apply-dir', $this->tmp . '/out']);
        self::assertSame(1, $warm['rc'], 'warm replay with --apply must exit 1 (runtime halt)' . $this->tail($warm['out']));
        self::assertMatchesRegularExpression(self::REPLAY_WITNESS, $warm['out'], 'non-vacuity: this run really served the cluster cache');
        self::assertStringContainsString(self::REFUSAL_LEAD, $warm['out'], 'the door speaks the family sentence: ' . $this->tail($warm['out']));
        self::assertStringContainsString('--no-incremental', $warm['out'], 'the refusal names the operator cure');
        self::assertStringNotContainsString('phpdup: clusters replayed from', $warm['out'], 'the warning posture is REPLACED by the refusal, never printed beside it');
        self::assertStringNotContainsString('apply diff →', $warm['out'], 'the apply sink never announced: no write leg was entered');
        self::assertSame($corpusBefore, $this->corpusBytes(), 'not one corpus byte moved');
        self::assertSame($outBefore, $this->treeBytes($this->tmp . '/out'), 'the apply directory is byte-identical across the refusal');
    }

    public function testWarmReplayArmedRealApplyRefusesWithZeroWrites(): void
    {
        // Seed cold through the PREVIEW posture (members untouched), drift,
        // then arm the REAL apply — the posture that used to rewrite
        // sources on replayed anchors. The door must refuse before
        // ApplyExtractor, the backup tree, the Refactored tree and the
        // summary writer are even considered.
        $cold = $this->analyze(['--apply', '--apply-dir', $this->tmp . '/out']);
        self::assertSame(0, $cold['rc'], 'cold seed must exit 0' . $this->tail($cold['out']));

        $this->driftCorpus();
        $corpusBefore = $this->corpusBytes();

        // A FRESH empty apply root: the once-S199 cross-run collision gate
        // answers non-empty real-apply roots at ADMISSION (exit 3, before
        // the pipeline) — this leg must reach the replay door, so the root
        // it aims at is empty and the gate honestly passes.
        $warm = $this->analyze(['--apply', '--dry-run=false', '--apply-dir', $this->tmp . '/out-real']);
        self::assertSame(1, $warm['rc'], 'warm replay with REAL apply must exit 1' . $this->tail($warm['out']));
        self::assertMatchesRegularExpression(self::REPLAY_WITNESS, $warm['out'], 'non-vacuity: cluster-cache replay');
        self::assertStringContainsString(self::REFUSAL_LEAD, $warm['out'], $this->tail($warm['out']));
        self::assertSame($corpusBefore, $this->corpusBytes(), 'the real-apply refusal moved zero member bytes');
        self::assertDirectoryDoesNotExist($this->tmp . '/out-real',
            'the door precedes every apply root: not even the directory was created');
        self::assertFileDoesNotExist($this->tmp . '/out/' . RefactorPatchReporter::APPLY_SUMMARY_FILE,
            'the F1b summary never lands through the door');
        self::assertDirectoryDoesNotExist($this->tmp . '/out/Refactored', 'no artifact tree');
        self::assertDirectoryDoesNotExist($this->tmp . '/out/backup', 'no backup tree');
    }

    public function testWarmReplayWithoutApplyKeepsTheOnceS198WarningAndRenders(): void
    {
        // Report posture is explicitly NOT this door's subject: the same
        // warm replay WITHOUT --apply keeps printing the once-S198 claim
        // line and exits 0 with the rendered body.
        $cold = $this->analyze([]);
        self::assertSame(0, $cold['rc'], 'cold report run must exit 0' . $this->tail($cold['out']));

        $this->driftCorpus();
        $warm = $this->analyze([]);
        self::assertSame(0, $warm['rc'], 'warm report posture is untouched' . $this->tail($warm['out']));
        self::assertMatchesRegularExpression(self::REPLAY_WITNESS, $warm['out'], 'non-vacuity: cluster-cache replay');
        self::assertStringContainsString(self::WARNING_LEAD, $warm['out'], 'the claim line stays where once-S198 placed it');
        self::assertStringNotContainsString('refusing --apply', $warm['out'], 'un-armed runs must not meet the door');
    }

    public function testStageFallbackArmRefusesWhenReportingNeverRuns(): void
    {
        // The --stage fallback seam (once-S37's other claim point): a
        // stage run that stops before Reporting never sees the pre-stage
        // pump frame, so the door's second arm must speak the same refusal
        // there — armed exit 1, un-armed keeps the warning exit 0.
        $cold = $this->analyze(['--apply', '--apply-dir', $this->tmp . '/out']);
        self::assertSame(0, $cold['rc'], 'cold seed must exit 0' . $this->tail($cold['out']));

        $this->driftCorpus();
        $corpusBefore = $this->corpusBytes();

        $armed = $this->analyze(['--stage', 'refactoring', '--apply', '--apply-dir', $this->tmp . '/out']);
        self::assertSame(1, $armed['rc'], 'the stage fallback must refuse an armed replay' . $this->tail($armed['out']));
        self::assertMatchesRegularExpression(self::REPLAY_WITNESS, $armed['out'], 'non-vacuity: cluster-cache replay');
        self::assertStringContainsString(self::REFUSAL_LEAD, $armed['out'], $this->tail($armed['out']));
        self::assertStringNotContainsString('phpdup: clusters replayed from', $armed['out'], 'the fallback also replaces, never warns-then-refuses');

        $report = $this->analyze(['--stage', 'refactoring']);
        self::assertSame(0, $report['rc'], 'un-armed stage replay keeps the claim line' . $this->tail($report['out']));
        self::assertStringContainsString(self::WARNING_LEAD, $report['out']);
        self::assertSame($corpusBefore, $this->corpusBytes(), 'the fallback legs wrote zero corpus bytes');
    }

    // ============================================== O-03 write-back refusals

    public function testTheWriteBackGateSkipsARegionThatRebindsItsEnclosingSlot(): void
    {
        // O-03 acceptance (php-dup-finder-output-003): the scenD class used
        // to LAND corrupted — `$total = $total + 50` inside the hoisted
        // region wrote the artifact's local copy while the caller-side
        // $total stayed 100 and the interpolated argument read a stale (or
        // undefined) slot. On the CLI surface the RefactorPatchReporter
        // gate now names it BEFORE ApplyExtractor ever runs: the summary's
        // Skipped section carries the new roster reason verbatim, and the
        // region stays intact in the tree.
        $this->writeTree('wb-cold', self::coldCorpus());
        $run = $this->analyze([
            '--kinds', 'if', '--min-impact', '1',
            '--apply', '--dry-run=false', '--apply-dir', $this->tmp . '/out-cold',
        ], 'wb-cold');
        self::assertSame(0, $run['rc'], 'a gated skip is a normal apply outcome' . $this->tail($run['out']));

        $summary = (string) file_get_contents($this->tmp . '/out-cold/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        self::assertStringContainsString(
            'member region reassigns a caller variable the hoist strands in its local copy',
            $summary,
            'the gate speaks the new named reason' . $this->tail($run['out']),
        );
        self::assertStringContainsString('$total = $total + 50;',
            (string) file_get_contents($this->tmp . '/wb-cold/a.php'),
            'the region kept its bytes: the cold re-bind never landed');
    }

    public function testTheWriteBackDoorRefusesTheOutsideStrandEndToEnd(): void
    {
        // The 'outside' face at the CLI: the region seeds $total itself,
        // so the gate (region-local probe) stays silent and the door
        // refuses — the reporter's catch spine prints the extractor's
        // inline voice under Skipped, zero writes, named variable.
        $this->writeTree('wb-out', self::outsideCorpus());
        $run = $this->analyze([
            '--kinds', 'if', '--min-impact', '1',
            '--apply', '--dry-run=false', '--apply-dir', $this->tmp . '/out-outside',
        ], 'wb-out');
        self::assertSame(0, $run['rc'], $this->tail($run['out']));

        $summary = (string) file_get_contents($this->tmp . '/out-outside/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        self::assertStringContainsString('re-binds $total, which the member scope touches outside the region',
            $summary, 'the door names the stranded caller slot' . $this->tail($run['out']));
        self::assertStringContainsString('the caller-side variable never sees the update', $summary);
        self::assertStringContainsString('$total = 100;',
            (string) file_get_contents($this->tmp . '/wb-out/a.php'),
            'the refused region stayed in the tree byte-intact');
    }

    public function testTheHoleRowLegRefusesInterpolatedRegionRebindsEndToEnd(): void
    {
        // The complementary face: $total is born inside the region and no
        // outside scope names it, but the hole ROWS interpolate it — the
        // argument rides to the call site against a slot the moved write
        // never reaches. Only the row leg can see this, and its sentence
        // (the O-02 voice beside it) must surface through the catch spine.
        $this->writeTree('wb-row', self::rowCorpus());
        $run = $this->analyze([
            '--kinds', 'if', '--min-impact', '1',
            '--apply', '--dry-run=false', '--apply-dir', $this->tmp . '/out-row',
        ], 'wb-row');
        self::assertSame(0, $run['rc'], $this->tail($run['out']));

        $summary = (string) file_get_contents($this->tmp . '/out-row/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        self::assertStringContainsString('references $total, a name the hoisted region re-binds',
            $summary, 'the row leg names the interpolated variable' . $this->tail($run['out']));
        self::assertStringContainsString('echo "A:{$total}',
            (string) file_get_contents($this->tmp . '/wb-row/a.php'),
            'the region kept its bytes: the row refusal never landed');
    }

    public function testAFreshLocalRegionStillAppliesThroughTheFullCliStack(): void
    {
        // False-refusal guard at the widest surface: a region that owns
        // its local end-to-end ($t bound first, referenced only inside,
        // literal hole rows) sails through gate, door, both new legs and
        // the legacy free-variable door — the CLI applies it. A refusal
        // broad enough to catch THIS would be the regression the plan
        // forbids.
        $this->writeTree('wb-fresh', self::freshCorpus());
        $run = $this->analyze([
            '--kinds', 'if', '--min-impact', '1',
            '--apply', '--dry-run=false', '--apply-dir', $this->tmp . '/out-fresh',
        ], 'wb-fresh');
        self::assertSame(0, $run['rc'], $this->tail($run['out']));

        $summary = (string) file_get_contents($this->tmp . '/out-fresh/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        self::assertStringNotContainsString('writeback', $summary,
            'the fresh-local region meets no write-back verdict' . $this->tail($run['out']));
        self::assertStringNotContainsString('re-binds', $summary,
            'no door refusal speaks for this corpus' . $this->tail($run['out']));
        $aBytes = (string) file_get_contents($this->tmp . '/wb-fresh/a.php');
        self::assertStringContainsString('\\Refactored\\', $aBytes,
            'the hoist landed: the member file carries the delegating call' . $this->tail($run['out']));
        $artifacts = glob($this->tmp . '/out-fresh/Refactored/*.php') ?: [];
        self::assertNotEmpty($artifacts, 'the artifact tree landed');
    }

    /** @return array<string,string> the plan's scenD pair, cold-opening region */
    private static function coldCorpus(): array
    {
        $pair = static fn (string $name, string $row): string => <<<PHP
            <?php

            namespace O03\\Cold;

            function {$name}(): void
            {
                \$total = 100;
                if (1 > 0) {
                    \$total = \$total + 50;
                    \$half = intdiv(\$total, 2);
                    audit("{$row}:{\$total}\n", \$half);
                }
                echo \$total;
            }

            PHP;

        return [
            'a.php' => $pair('run_alpha', 'A'),
            'b.php' => $pair('run_beta', 'B'),
        ];
    }

    /** @return array<string,string> ScenG: region seeds $total, `return $total` outside */
    private static function outsideCorpus(): array
    {
        $pair = static fn (string $name, string $row): string => <<<PHP
            <?php

            namespace O03\\Out;

            function {$name}(): int
            {
                if (1 > 0) {
                    \$total = 100;
                    \$total = \$total + 50;
                    audit("{$row}");
                }
                return \$total;
            }

            PHP;

        return [
            'a.php' => $pair('runAlpha', 'A'),
            'b.php' => $pair('runBeta', 'B'),
        ];
    }

    /** @return array<string,string> ScenE: $total local to the region, rows interpolate it */
    private static function rowCorpus(): array
    {
        $pair = static fn (string $name, string $row): string => <<<PHP
            <?php

            namespace O03\\Row;

            function {$name}(): void
            {
                if (1 > 0) {
                    \$total = 100;
                    \$total = \$total + 50;
                    echo "{$row}:{\$total}\n";
                }
            }

            PHP;

        return [
            'a.php' => $pair('runAlpha', 'A'),
            'b.php' => $pair('runBeta', 'B'),
        ];
    }

    /** @return array<string,string> honest hoist: fresh local, literal rows */
    private static function freshCorpus(): array
    {
        $pair = static fn (string $name, string $row): string => <<<PHP
            <?php

            namespace O03\\Fresh;

            function {$name}(): void
            {
                if (1 > 0) {
                    \$t = strlen("xyz");
                    \$t = \$t + 2;
                    audit("{$row}", \$t);
                }
            }

            PHP;

        return [
            'a.php' => $pair('runAlpha', 'A'),
            'b.php' => $pair('runBeta', 'B'),
        ];
    }

    // =================================================================== harness

    /**
     * Run the real CLI over the corpus (RelocationWarmReplayTest harness):
     * one shared cache_dir per invocation set so the seed/replay pair
     * speaks to the same cluster cache. The clustering relaxations are the
     * documented tiny-corpus set (--max-df 1.0 keeps the shared n-grams of
     * a two-file tree; the shipped default strips them all).
     *
     * @param list<string> $extra
     * @param string $tree corpus subtree to scan (O-03 legs keep their own)
     * @return array{rc:int,out:string}
     */
    private function analyze(array $extra, string $tree = 'corpus'): array
    {
        $config = $this->tmp . '/cfg-' . $tree . '.json';
        if (!is_file($config)) {
            file_put_contents($config, (string) json_encode(['cache_dir' => $this->tmp . '/cache-' . $tree]));
            mkdir($this->tmp . '/cache-' . $tree, 0o775, true);
        }
        $cmd = sprintf(
            '%s %s analyze %s --workers 1 --min-impact 5 --min-block-size 3 --max-df 1.0 --config %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 2) . '/bin/phpdup'),
            escapeshellarg($this->tmp . '/' . $tree),
            escapeshellarg($config),
            implode(' ', array_map('escapeshellarg', $extra)),
        );
        $lines = [];
        exec($cmd, $lines, $rc);
        return ['rc' => $rc, 'out' => implode("\n", $lines)];
    }

    /** @param array<string,string> $files rel => contents under the given subtree */
    private function writeTree(string $tree, array $files): void
    {
        foreach ($files as $rel => $bytes) {
            $path = $this->tmp . '/' . $tree . '/' . $rel;
            @mkdir(dirname($path), 0o775, true);
            file_put_contents($path, $bytes);
        }
    }

    /** @return array<string,string> corpus-relative path => contents */
    private static function corpusFiles(): array
    {
        // The namespaced_strict notify-pair shape: two functions sharing
        // every statement except the literal rows — one clean hole pair,
        // promoted shared formals, no $this, no free variables. This is
        // apply-machinery bait: the cold preview MUST propose a patch.
        $pair = static fn (string $name, string $channel): string => <<<PHP
            <?php

            namespace S48\\Notify;

            function {$name}(string \$user, int \$score): string {
                \$clean = trim(\$user);
                \$bonus = \$score * 2;
                \$message = '{$channel}:' . \$clean . ':' . \$bonus;
                renderRow(\$message, '{$channel}');
                return strtoupper(\$message);
            }

            PHP;

        return [
            'send.php' => $pair('sendNotify', 'MAIL'),
            'post.php' => $pair('postNotify', 'POST'),
        ];
    }

    /** Shift every line below the header by 3 with comment-only drift. */
    private function driftCorpus(): void
    {
        foreach (self::corpusFiles() as $rel => $_) {
            $path = $this->tmp . '/corpus/' . $rel;
            $lines = explode("\n", (string) file_get_contents($path));
            array_splice($lines, 1, 0, ['// s48-drift-a', '// s48-drift-b', '// s48-drift-c']);
            file_put_contents($path, implode("\n", $lines));
        }
    }

    /** @return array<string,string> corpus-relative path => bytes */
    private function corpusBytes(): array
    {
        $got = [];
        foreach (array_keys(self::corpusFiles()) as $rel) {
            $got[$rel] = (string) file_get_contents($this->tmp . '/corpus/' . $rel);
        }
        return $got;
    }

    /** @return array<string,string> file path relative to $root => bytes */
    private function treeBytes(string $root): array
    {
        $got = [];
        if (!is_dir($root)) {
            return $got;
        }
        $walk = static function (string $dir) use (&$walk): array {
            $files = [];
            foreach ((array) scandir($dir) as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_dir($path)) {
                    foreach ($walk($path) as $rel => $bytes) {
                        $files[$entry . '/' . $rel] = $bytes;
                    }
                } else {
                    $files[$entry] = (string) file_get_contents($path);
                }
            }
            return $files;
        };
        foreach ($walk($root) as $rel => $bytes) {
            $got[$rel] = $bytes;
        }
        return $got;
    }

    private function tail(string $out): string
    {
        return $out === '' ? '' : "\n--- last lines ---\n" . implode("\n", array_slice(explode("\n", $out), -10));
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? self::rrmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
