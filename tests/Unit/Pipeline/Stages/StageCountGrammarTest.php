<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S21b (php-dup-finder-once-043, leg b): the pipeline stages' headline
 * count phrases route through the CountPhrase seam. Mirror of the S21a
 * CliReporterCountGrammarTest anatomy — every swept venue carries the
 * singular arm the old inline grammar got wrong ('1 files', '1 blocks',
 * 'cluster(s)') plus a plural/zero control proving the render is the SAME
 * bytes the bespoke sites produced before the sweep; the source-shape
 * guards retire the inline formats for good, and the directory-wide
 * acceptance patterns (the plan's grep-zero) live here as a belt.
 */
final class StageCountGrammarTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    private int $dirSeq = 0;

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->tmpDirs = [];
    }

    // ── ScanningStage headline (:317 files-side) ────────────────────────

    public function testScanHeadlineSingularizesAtOne(): void
    {
        $dir = $this->scratchDir('head');
        file_put_contents($dir . '/a.php', "<?php\nfunction a1(\$x) { return 1; }\n");

        $display = $this->runScan([$dir]);
        self::assertStringContainsString('scanning 1 path(s) → 1 file', $display);
        self::assertStringNotContainsString('→ 1 files', $display, 'the bespoke plural at one is retired');
    }

    public function testScanHeadlinePluralControlIsByteIdentical(): void
    {
        $dir = $this->scratchDir('head2');
        file_put_contents($dir . '/a.php', "<?php\nfunction a1(\$x) { return 1; }\n");
        file_put_contents($dir . '/b.php', "<?php\nfunction b1(\$x) { return 2; }\n");

        // Pre-sweep capture: 'scanning 1 path(s) → 2 files' — unchanged bytes.
        self::assertStringContainsString('scanning 1 path(s) → 2 files', $this->runScan([$dir]));
    }

    public function testScanHeadlineZeroControlStaysPlural(): void
    {
        self::assertStringContainsString('→ 0 files', $this->runScan([$this->scratchDir('head0')]));
    }

    // ── ScanningStage diff-base note (:415 named root) ──────────────────

    public function testDroppedPathNoteAgreesWithNamedRootCount(): void
    {
        $repo = $this->makeRepo([['gone.php', "<?php\nfunction gone() { return 1; }\n"]]);
        unlink($repo . '/gone.php'); // changed in range, gone at HEAD

        $single = $this->diffBaseNotes($repo, [$repo]);
        self::assertCount(1, $single, 'the dropped path must surface as one cohort note');
        self::assertStringContainsString('under the named root (deleted', $single[0]);
        self::assertStringNotContainsString('root(s)', $single[0], 'the lazy (s) is retired at one root');

        $plural = $this->diffBaseNotes($repo, [$repo, $repo]);
        self::assertStringContainsString('under the named roots (deleted', $plural[0]);
    }

    // ── PreprocessStage summary line (:783 head + tail) ─────────────────

    public function testPreprocessSummarySingularizesBothEnds(): void
    {
        $dir = $this->scratchDir('pp1');
        file_put_contents($dir . '/a.php', "<?php\nfunction a1(\$x) { return 1; }\n");

        $display = $this->runPreprocess([$dir]);
        self::assertStringContainsString('phpdup 1 file (', $display);
        self::assertStringContainsString('→ 1 block', $display);
        self::assertStringNotContainsString('→ 1 blocks', $display, 'the pre-sweep violation family dies');
    }

    public function testPreprocessSummaryPluralControlIsByteIdentical(): void
    {
        $dir = $this->scratchDir('pp2');
        file_put_contents($dir . '/a.php', "<?php\nfunction a1(\$x) { return 1; }\n");
        file_put_contents($dir . '/b.php', "<?php\nfunction b1(\$x) { return 2; }\n");

        $display = $this->runPreprocess([$dir]);
        self::assertStringContainsString('phpdup 2 files (', $display);
        self::assertStringContainsString('→ 2 blocks', $display);
    }

    public function testPreprocessSummaryZeroBlocksControl(): void
    {
        $dir = $this->scratchDir('pp0');
        file_put_contents($dir . '/plain.php', "<?php\n\$x = 1;\n");

        // A parseable file with no extractable block: bucket census stays
        // byte-identical, and the tail renders the seam's plural zero.
        self::assertStringContainsString('→ 0 blocks', $this->runPreprocess([$dir]));
    }

    // ── RefactorStage closing task (:189/:276) ───────────────────────────

    public function testRefactorClosingTaskSingularizes(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(1, 'ONE')];

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        self::assertSame('Refactored 1 cluster', $state->currentTask);
    }

    public function testRefactorClosingTaskPluralControl(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(1, 'ONE'), $this->clusterOf(1, 'TWO', 1)];

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        self::assertSame('Refactored 2 clusters', $state->currentTask);
    }

    // ── RefactorStage member-cap narration (:471/:478) ──────────────────

    public function testCapNarrationPluralizesCountedTails(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(40, 'TEST')];
        $buffer = new BufferedOutput();

        (new RefactorStage(useCache: false))->run($state, $buffer);

        self::assertStringContainsString('40 members, 32 used as representatives (8 counted tails —', $buffer->fetch());
    }

    public function testCapNarrationSingularizesSingleTailAndSingleRoutedCluster(): void
    {
        $state = new PipelineState($this->handConfig());
        $state->clusters = [$this->clusterOf(33, 'EDGE')]; // reps 32, tail 1
        $buffer = new BufferedOutput();

        (new RefactorStage(useCache: false))->run($state, $buffer);

        $text = $buffer->fetch();
        self::assertStringContainsString('33 members, 32 used as representatives (1 counted tail —', $text);
        self::assertStringContainsString(
            'refactor cap: 32 members/cluster — 1 cluster routed through representatives (1 counted-tail member)',
            $text,
        );
    }

    // ── source-shape guards: retired formats gone, seam wired ───────────

    public function testScanningStageSourceCarriesNoRetiredInlineGrammars(): void
    {
        $src = $this->stageSource('ScanningStage');
        foreach ([
            'scanning: %d files scanned so far',
            "%d path(s) → %d files",
            'named root(s)',
        ] as $retired) {
            self::assertStringNotContainsString($retired, $src, "once-S21b retired '{$retired}'");
        }
        self::assertSame(3, substr_count($src, 'CountPhrase::'));
    }

    public function testPreprocessStageSourceCarriesNoRetiredInlineGrammars(): void
    {
        $src = $this->stageSource('PreprocessStage');
        foreach ([
            'for %d files',
            '%d/%d files',
            'processing %d files',
            'processed %d files, %d blocks',
            'saving %d files',
            'assigning IDs to %d blocks',
            '→ %d blocks',
            'more parse failure(s)',
            "\" . ' workers [fork]'",
        ] as $retired) {
            self::assertStringNotContainsString($retired, $src, "once-S21b retired '{$retired}'");
        }
        self::assertSame(14, substr_count($src, 'CountPhrase::'),
            'roster-S23: the malformed-ingest aggregate count line joins the seam legitimately '
            . '(count-grammar idiom, once-S21b posture) — 13 -> 14');
    }

    public function testReportStageSourceCarriesNoRetiredInlineGrammars(): void
    {
        $src = $this->stageSource('ReportStage');
        self::assertStringNotContainsString('cluster(s), %d lines', $src);
        self::assertSame(2, substr_count($src, 'CountPhrase::'));
    }

    public function testRefactorStageSourceCarriesNoRetiredInlineGrammars(): void
    {
        $src = $this->stageSource('RefactorStage');
        foreach ([
            'Anti-unifying %d clusters',
            'Refactored %d clusters',
            'across %d workers',
            '%d members,',
            '%d counted tail',
            'cluster(s) routed',
            'counted-tail members',
        ] as $retired) {
            self::assertStringNotContainsString($retired, $src, "once-S21b retired '{$retired}'");
        }
        self::assertSame(8, substr_count($src, 'CountPhrase::'));
    }

    public function testStagesDirHoldsThePlanAcceptanceGrep(): void
    {
        // The once-S21b grep-zero: no headline site in the stages directory
        // hand-rolls a count plural anymore.
        foreach (glob(dirname(__DIR__, 4) . '/src/Pipeline/Stages/*.php') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            foreach (['"Found 1 files"', '%d files', '(s)"'] as $pattern) {
                self::assertStringNotContainsString(
                    $pattern,
                    $src,
                    basename($file) . " still carries the acceptance pattern '{$pattern}'",
                );
            }
        }
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function runScan(array $paths): string
    {
        $state = new PipelineState(Config::defaults($paths));
        $buffer = new BufferedOutput();
        (new ScanningStage())->run($state, $buffer);
        return str_replace("\r", '', $buffer->fetch());
    }

    /** @return list<string> the cohort notes the dropped-path arm produced */
    private function diffBaseNotes(string $repo, array $paths): array
    {
        $config = Config::defaults($paths)->withOverrides(['diff_base' => 'HEAD~1']);
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        return array_values(array_filter(
            $state->scanNotes,
            static fn(string $note): bool => str_contains($note, 'no longer on disk'),
        ));
    }

    private function runPreprocess(array $paths): string
    {
        $config = new Config(
            paths: $paths,
            exclude: [],
            lazyAst: false,
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        $buffer = new BufferedOutput();
        (new PreprocessStage(useCache: false))->run($state, $buffer);
        return str_replace("\r", '', $buffer->fetch());
    }

    private function handConfig(): Config
    {
        return new Config(
            paths: [__DIR__],
            exclude: [],
            lazyAst: false,
            workers: 0,
        );
    }

    /**
     * Hand-built cluster of $n equal-shape members whose int literals
     * differ (RefactorStageTest lineage — $salt keeps clusters distinct).
     */
    private function clusterOf(int $n, string $id, int $salt = 0): Cluster
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];
        for ($i = 0; $i < $n; $i++) {
            $code = sprintf('<?php function g%d_%02d($x) { notify($x, %d); }', $salt, $i, $i);
            $stmts = $parser->parseCode($code);
            $extracted = $extractor->extract(sprintf('g%d_%02d.php', $salt, $i), $stmts);
            self::assertNotEmpty($extracted);
            $blocks[] = $extracted[0];
        }
        return new Cluster($id, $blocks, 1.0, false);
    }

    private function stageSource(string $class): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4) . '/src/Pipeline/Stages/' . $class . '.php');
    }

    /** @param list<array{0:string,1:string}> $secondCommitFiles */
    private function makeRepo(array $secondCommitFiles): string
    {
        $dir = $this->scratchDir('repo');
        $this->git($dir, ['init', '-q', '-b', 'main']);
        $this->git($dir, ['commit', '-q', '--allow-empty', '-m', 'init']);
        foreach ($secondCommitFiles as [$name, $contents]) {
            file_put_contents($dir . '/' . $name, $contents);
            $this->git($dir, ['add', '--', $name]);
        }
        $this->git($dir, ['commit', '-q', '-m', 'change']);
        return $dir;
    }

    /** @param list<string> $args */
    private function git(string $dir, array $args): void
    {
        $argv = ['git', '-C', $dir,
            '-c', 'user.email=test@phpdup.invalid',
            '-c', 'user.name=phpdup-test',
            '-c', 'commit.gpgsign=false',
            '-c', 'core.hooksPath=/dev/null',
            ...$args,
        ];
        $cmd = implode(' ', array_map('escapeshellarg', $argv));
        $out = [];
        $code = 0;
        exec($cmd . ' 2>&1', $out, $code);
        self::assertSame(0, $code, 'git ' . implode(' ', $args) . ' failed: ' . implode("\n", $out));
    }

    private function scratchDir(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s21b-' . $tag . '-' . (++$this->dirSeq) . '-' . getmypid() . '-' . spl_object_id($this);
        self::assertNotFalse(is_dir($dir) || mkdir($dir, 0777, true));
        $this->tmpDirs[] = $dir;
        return $dir;
    }
}
