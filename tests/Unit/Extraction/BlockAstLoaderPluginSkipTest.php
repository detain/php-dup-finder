<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Extraction;

use PhpParser\Node;
use PhpParser\NodeFinder;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockAstLoader;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\NormalizationPlugin;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ReportStage;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S69 acceptance pins (php-dup-finder-once-140): plugin
 * normalization on the lazy AST-reload path gets per-plugin
 * containment — the reload leg at BlockAstLoader candidateMatches used
 * to renormalise OUTSIDE any worker catch, so a throwing user plugin
 * propagated raw and rc-255'd the whole warm run (the once-S66 parent
 * screen only proves plugin CONSTRUCTION). Now: the run completes and
 * one skip-note per broken plugin rides the once-023 seam family —
 * loader notes → RefactorStage drain → $state->scanNotes (once-S37
 * carrier) → summary.scan_notes.
 *
 * The pinned geometry is the S07 warm-replay shape (comment drift above
 * two content-twin members, replayed cluster ⇒ armed content re-proof),
 * the world in which the reload leg actually runs.
 */
final class BlockAstLoaderPluginSkipTest extends TestCase
{
    private string $dir;

    private AstParser $parser;

    protected function setUp(): void
    {
        $this->dir    = sys_get_temp_dir() . '/bal-s69-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o775, true);
        $this->parser = new AstParser();
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->dir . '/' . $entry;
            is_dir($path) ? exec('rm -rf ' . escapeshellarg($path)) : unlink($path);
        }
        @rmdir($this->dir);
    }

    /**
     * The finding's leg, driven bare: resolve() on an unloaded,
     * content-bound member whose renormalisation hits the thrower.
     * Pre-fix this call died of the plugin's RuntimeException — now it
     * relocates the member truthfully and the loader names the skip.
     */
    public function testResolveSurvivesThrowingPluginAndLoaderRecordsTheSkip(): void
    {
        $file    = $this->write('s69-direct.php', self::geometry());
        $members = $this->twinMembers($file);
        $this->mintHashes($file, $members);
        $before = $members[0]->range->start;
        foreach ($members as $b) {
            $b->unloadAst();
        }
        $this->insertAfterOpen($file, 3); // hints now stale: re-proof must run

        $loader = new BlockAstLoader(
            new AstCache($this->dir . '/astcache'),
            $this->parser,
            $this->configWithThrower($file),
        );

        $node = $loader->resolve($members[0]); // pre-fix: raw throw escapes

        self::assertInstanceOf(Node::class, $node);
        self::assertSame($before + 3, $members[0]->range->start, 'the member re-anchored on its drifted live line');

        $notes = $loader->pluginSkipNotes();
        self::assertCount(1, $notes, 'one skip note for the one throwing plugin');
        self::assertStringContainsString(LoaderThrowingPlugin::class, $notes[0]);
        self::assertStringContainsString('refuses every node', $notes[0]);
    }

    /**
     * The acceptance's RUN shape: warm-replay geometry through the stage
     * layer — the run completes (pre-fix: exit 255) and the skip note
     * rides the scan-notes carrier into the report payload, exactly like
     * the relocated-degrade family once-S07 wired.
     */
    public function testWarmReplayRunCompletesAndSkipNoteRidesTheScanNotesCarrier(): void
    {
        $file    = $this->write('s69-stage.php', self::geometry());
        $members = $this->twinMembers($file);
        $this->mintHashes($file, $members);
        foreach ($members as $b) {
            $b->unloadAst();
        }
        $this->insertAfterOpen($file, 3);

        $cluster = new Cluster('Fs69seam0000001', $members, 1.0, true);

        $state = new PipelineState($this->configWithThrower($file));
        $state->files            = [$file];
        $state->clusters         = [$cluster];
        $state->clustersReplayed = true; // warm replay keeps the content re-proof armed

        (new RefactorStage(useCache: false))->run($state, new NullOutput()); // pre-fix: raw throw escapes

        self::assertCount(2, $cluster->members, 'the drifted pair re-anchored and survived the walk');
        $notes = array_values(array_filter(
            $state->scanNotes,
            static fn (string $n): bool => str_contains($n, 'normalization plugin'),
        ));
        self::assertCount(1, $notes, 'the skip note rides the run scan-notes carrier');
        self::assertStringContainsString(LoaderThrowingPlugin::class, $notes[0]);

        (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());
        self::assertNotNull($state->report);
        $payload = array_values(array_filter(
            $state->report->scanNotes,
            static fn (string $n): bool => str_contains($n, 'normalization plugin'),
        ));
        self::assertSame($notes, $payload, 'the skip note reaches the report on the same carrier');
    }

    // ------------------------------------------------------------------
    // helpers (same shapes BlockAstLoaderTest pins)
    // ------------------------------------------------------------------

    private function configWithThrower(string $file): Config
    {
        return new Config(
            paths: [$this->dir],
            exclude: [],
            minBlockSize: 1,
            cacheDir: $this->dir . '/cache',
            normalizationPlugins: [LoaderThrowingPlugin::class],
        );
    }

    /** The two `$x > 4` list-assign members, hints straight from live bytes. */
    private function twinMembers(string $file): array
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        $ns    = $stmts[0] instanceof Node\Stmt\Namespace_ ? $stmts[0]->name?->toString() : null;
        $ifs   = (new NodeFinder())->find(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\If_
                && $n->cond instanceof Node\Expr\BinaryOp\Greater
                && $n->cond->right instanceof Node\Scalar\LNumber
                && $n->cond->right->value === 4
        );
        self::assertCount(2, $ifs);
        $out = [];
        foreach ($ifs as $node) {
            $out[] = new Block(
                $file,
                new LineRange($node->getStartLine(), $node->getEndLine()),
                'if',
                $ns,
                null,
                null,
                $node,
            );
        }
        return $out;
    }

    /**
     * Real structuralHashes through the documented SSOT recipe
     * (PreprocessWorker.php:88-193) with NO plugins — legitimate because
     * the pinned thrower is inert (refuses before mutating): under the
     * once-S69 containment its normalized output is byte-identical to
     * the pluginless one, exactly what the loader's re-proof compares
     * against. The inert-thrower identity law is pinned in
     * NormalizerPluginThrowTest.
     */
    private function mintHashes(string $file, array $blocks): void
    {
        $cfg    = $this->configWithThrower($file)->effectiveFor($file);
        $norm   = new Normalizer(mode: $cfg->normalizationMode);
        $hasher = new SubtreeHasher();
        foreach ($blocks as $b) {
            $probe = new Block(
                $b->file, $b->range, $b->kind, $b->namespace, $b->class, $b->name,
                $b->ast ?? new Node\Stmt\Nop(),
            );
            $norm->normalize($probe);
            $b->structuralHash = $hasher->hash($probe->canonical);
        }
    }

    private function write(string $name, string $src): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $src);
        return $path;
    }

    private function insertAfterOpen(string $file, int $n): void
    {
        $lines = explode("\n", (string) file_get_contents($file));
        $pad   = [];
        for ($i = 0; $i < $n; $i++) {
            $pad[] = '// drift ' . $i;
        }
        array_splice($lines, 1, 0, $pad);
        file_put_contents($file, implode("\n", $lines));
    }

    /** Two content-twin `$x > 4` members split by decoy ifs (S07 geometry). */
    private static function geometry(): string
    {
        $fillers = '';
        for ($i = 1; $i <= 10; $i++) {
            $fillers .= sprintf("    // f%02d\n", $i);
        }
        $member = "    if (\$x > 4) {\n        \$a = \$x * 2;\n        \$b = [\$a, \$x + 1];\n    }\n";
        return "<?php\n\nnamespace F1Land;\n\nfunction twin_gate(int \$x): int {\n"
            . $fillers
            . $member
            . "    if (\$x > 5) {\n        echo 'd1';\n        \$junk = 1;\n    }\n"
            . $member
            . "    if (\$x > 6) {\n        echo 'd2';\n        \$junk = 2;\n    }\n"
            . "    return \$x;\n}\n";
    }
}

/**
 * @internal test fixture — the finding's failure class on the reload
 * leg: a registered plugin that refuses every node it is shown,
 * throwing before it can mutate (so the degraded run's canonical forms
 * stay byte-identical to a pluginless one and the re-proof binds).
 */
final class LoaderThrowingPlugin implements NormalizationPlugin
{
    public function visit(Node $node, string $mode): void
    {
        throw new \RuntimeException('loader poison: refuses every node');
    }
}
