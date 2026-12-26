<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\NullOutput;

/**
 * output-S05 (php-dup-finder-output-005) — the apply confinement, ARMED.
 *
 * The finding: the S52 confinement existed but was never wired (no
 * production caller passed a root — `writeRoot` lived only in the
 * constructor and its docblock), and the check that DID run in every
 * production run was leaf-only: `is_link('project/sneaky/target.php')`
 * is false while the realpath escapes, so a symlinked DIRECTORY
 * component routed writes anywhere the plant-er liked; the plan-time
 * entry gate also never re-ran at the write venue, leaving the TOCTOU
 * window (swap after plan, before the window reaches the path) open.
 *
 * What this suite pins, per the plan's acceptance:
 *  (a) the per-component ancestor refusal in rooted mode — the leaf is
 *      plain, the realpath escapes, the cluster refuses with the
 *      escaping ancestor AND its link target named, zero writes;
 *  (b) the TOCTOU leg — confinement valid at plan time, the parent
 *      swapped to a symlink before the write venue runs: the landing's
 *      write-time re-check refuses, the S44b rollback takes the window
 *      back, and the planted outside file is byte-for-byte what it was
 *      (zero apply bytes route through the swap);
 *  (c) the library-mode (roots-less) walk — the S38 "unconstrained by
 *      design" posture was about CONTAINMENT decidability, never about
 *      writing through links: the per-component refusal now runs in
 *      EVERY mode, pinned here with a plain synthetic cluster;
 *  plus the rooted happy path (in-root members still land under the
 *  threaded roots), the fail-closed construction refusal, and the
 *  RefactorPatchReporter parameter threading itself.
 *
 * In-root doctrine honored: nothing here re-shapes an existing apply
 * expectation — ApplyEndToEndTest and ApplyExtractionTest run
 * byte-identical against this constructor (they stay library-mode
 * callers, which is exactly the posture output-S05 keeps for them).
 */
final class ApplyConfinementTest extends TestCase
{
    /** @var list<string> scratch roots, removed in tearDown */
    private array $scratch = [];

    protected function tearDown(): void
    {
        ApplyExtractor::setWindowBoundaryProbe(null);
        foreach ($this->scratch as $dir) {
            self::rrmdir($dir);
        }
        $this->scratch = [];
    }

    // ============================================================ (a) escape

    public function testSymlinkedDirectoryComponentEscapeRefusesNamingAncestorAndTarget(): void
    {
        // The finding's vector, rooted mode: a scanned tree whose member
        // DIRECTORY is swapped for a symlink to an outside copy BEFORE
        // apply runs. The leaf files are plain (is_link false — the S52
        // probe saw nothing), their realpath escapes the scan root, and
        // the ONLY visible trace is the directory component. The walk
        // must refuse naming that component and its target, writing
        // nothing.
        $dir = $this->makeScratchDir();
        $tree = $this->materialize('namespaced_strict', $dir . '/tree');
        $fileHigh = $tree . '/src/NotifyHigh.php';

        $cluster = $this->findClusterWithMembers($this->runPipeline($tree), ['notify', 'notify']);
        $this->assertNotNull($cluster);

        $preHigh = (string) file_get_contents($fileHigh);
        // Move the real directory out, plant the symlink in its recorded
        // place: the recorded member path keeps its shape, its ancestry
        // now resolves through the link.
        $offside = $dir . '/offside';
        mkdir($offside, 0o775, true);
        $this->assertTrue(rename($tree . '/src', $offside . '/src'), 'fixture: directory moved out');
        $this->assertTrue(symlink($offside . '/src', $tree . '/src'), 'fixture: directory-component symlink planted');
        $this->assertFalse(is_link($fileHigh), 'the leaf is plain — the S52 probe is blind here');

        $extractor = new ApplyExtractor($dir . '/out', [$tree]);
        try {
            $extractor->apply($cluster, $dir . '/out');
            $this->fail('a member routing through a symlinked directory component must be refused');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('member file', $message,
                'the refusal is the PLAN-TIME walk (the landing re-check gets its own TOCTOU test): ' . $message);
            $this->assertStringContainsString('routes through the symbolic-link directory component', $message,
                'the refusal names the ESCAPING ANCESTOR, not a later symptom: ' . $message);
            $this->assertStringContainsString($tree . '/src', $message, 'and it names the component by its recorded path');
            $this->assertStringContainsString($offside . '/src', $message, 'and it carries the readlink target');
            $this->assertStringContainsString('no files were written', $message);
        }

        $this->assertSame($preHigh, (string) file_get_contents($offside . '/src/NotifyHigh.php'),
            'the escaping directory was never written through');
        $this->assertDirectoryDoesNotExist($dir . '/out', 'the entry gate precedes mkdir: no out tree at all');
    }

    public function testRootedMembershipRefusesPlainAdjacencyEscapeWithoutAnyLink(): void
    {
        // The rooted mode's other leg: no link anywhere — a member whose
        // recorded path simply sits outside every configured root (and
        // one whose `..` hops normalize outside). Containment is decided
        // lexically (the walk keeps the lexical and real forms agreeing);
        // both refuse with the escape wording.
        $dir = $this->makeScratchDir();
        $tree = $dir . '/tree';
        mkdir($tree, 0o775, true);
        $cluster = new Cluster('C-adj', [
            $this->blockAt($dir . '/evil/outside.php', 'm1'),
            $this->blockAt('x.php', 'm2'),
        ], 1.0, true);

        $extractor = new ApplyExtractor($dir . '/out', [$tree]);
        try {
            $extractor->apply($cluster, $dir . '/out');
            $this->fail('a member outside every configured write root must be refused');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('escapes every configured write root', $message, $message);
            $this->assertStringContainsString($dir . '/evil/outside.php', $message, 'the offending path is named');
            $this->assertStringContainsString('no files were written', $message);
        }

        // The `..`-hop form: normalizes to $dir/evil/inside.php — outside
        // both the apply root and the scan root — refused identically.
        $clusterHop = new Cluster('C-hop', [
            $this->blockAt($tree . '/../evil/inside.php', 'm1'),
            $this->blockAt('y.php', 'm2'),
        ], 1.0, true);
        try {
            $extractor->apply($clusterHop, $dir . '/out');
            $this->fail('a `..` hop out of the roots must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('escapes every configured write root', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir . '/evil/inside.php');
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    // ================================================= (c) library-mode walk

    public function testLibraryModeComponentWalkRefusesSymlinkedAncestorWithPlainLeaf(): void
    {
        // output-S05 acceptance 3: the `canonicalRoot === null`
        // early-return dead leg is GONE — the per-component is_link walk
        // runs in library mode too. Pre-fix, this exact shape (plain
        // leaf, symlinked ancestor) wrote THROUGH the link: no root made
        // containment "undecidable", and the leaf probe was blind. The
        // entry-observed prefix is now the reference, and any ancestor
        // resolving through a link leaves it — refused, zero bytes.
        $dir = $this->makeScratchDir();
        $outside = $dir . '/outside';
        mkdir($outside, 0o775, true);
        $victim = $outside . '/x.php';
        $original = "<?php\nfunction victim() { return 1; }\n";
        file_put_contents($victim, $original);

        $root = $dir . '/root';
        mkdir($root, 0o775, true);
        $this->assertTrue(symlink($outside, $root . '/ldir'), 'fixture: ancestor is the link, leaf stays plain');

        $cluster = new Cluster('C-lib', [
            $this->blockAt($root . '/ldir/x.php', 'm1'),
            $this->blockAt($root . '/ldir/x2.php', 'm2'),
        ], 0.9, false);

        try {
            (new ApplyExtractor())->apply($cluster, $dir . '/out');
            $this->fail('library mode must refuse a symlinked directory component');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('routes through the symbolic-link directory component', $message, $message);
            $this->assertStringContainsString($root . '/ldir', $message, 'the escaping ancestor is named');
            $this->assertStringContainsString($outside, $message, 'and the target');
            $this->assertStringContainsString('no files were written', $message);
        }

        $this->assertSame($original, (string) file_get_contents($victim),
            'the outside file was never written through the link');
        $this->assertDirectoryDoesNotExist($dir . '/out');
    }

    // ============================================================ (b) TOCTOU

    public function testToctouSwapAfterPlanRefusesAtTheWriteDoorWithZeroBytesOutsideRoot(): void
    {
        // The finding's TOCTOU window: every confinement leg passes at
        // plan time, then the parent directory is swapped to a symlink
        // BEFORE the window reaches the member landing. The S67 window-
        // boundary rendezvous seam is the deterministic stand-in for the
        // racing attacker; the swap fires at the entry boundary (the
        // last point after plan-time confinement and before any
        // landing). The write-time re-check must refuse at the door —
        // 'the landing ... routes through the symbolic-link directory
        // component' — the rollback must take the window back, and the
        // planted outside copy must not gain a single apply byte.
        $dir = $this->makeScratchDir();
        $tree = $this->materialize('namespaced_strict', $dir . '/tree');
        $fileHigh = $tree . '/src/NotifyHigh.php';
        $fileLow = $tree . '/src/NotifyLow.php';

        $cluster = $this->findClusterWithMembers($this->runPipeline($tree), ['notify', 'notify']);
        $this->assertNotNull($cluster);

        $preHigh = (string) file_get_contents($fileHigh);
        $preLow = (string) file_get_contents($fileLow);

        // The outside landing zone: a COPY of the tree's src, planted
        // under its ORIGINAL names — if the window wrote through a
        // swapped-in link, these files (not the tree) would carry the
        // rewritten bytes.
        $offside = $dir . '/offside';
        mkdir($offside, 0o775, true);
        self::rcopy($tree . '/src', $offside . '/src');

        $swapped = false;
        ApplyExtractor::setWindowBoundaryProbe(static function (string $phase) use (&$swapped, $tree, $offside): void {
            if ($swapped) {
                return;
            }
            if ($phase !== 'before the write window opened') {
                return; // plan-time confinement has run; the attacker
            }
            $swapped = true;             // strikes after that, before
            if (!rename($tree . '/src', $tree . '/src.quarantine')) {
                return;                  // the first member landing.
            }
            symlink($offside . '/src', $tree . '/src');
        });

        $extractor = new ApplyExtractor($dir . '/out', [$tree]);
        try {
            $extractor->apply($cluster, $dir . '/out');
            $this->fail('a parent swapped after the plan must be refused at the write door');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertTrue($swapped, 'the premise: the swap actually happened post-plan');
            $this->assertStringContainsString('the landing', $message,
                'the refusal is the WRITE door, not the entry gate: ' . $message);
            $this->assertStringContainsString('routes through the symbolic-link directory component', $message);
            $this->assertStringContainsString($tree . '/src', $message, 'naming the swapped component');
            $this->assertStringContainsString($offside . '/src', $message, 'and its target');
            $this->assertStringContainsString('planned writes were rolled back', $message,
                'the window unwinds through the S44b rollback: ' . $message);
        } finally {
            ApplyExtractor::setWindowBoundaryProbe(null);
        }

        // Zero apply-produced bytes outside the root: the planted copies
        // stand byte-for-byte as planted. (The originals are also safe —
        // they moved WITH the rename into the quarantine directory.)
        $this->assertSame($preHigh, (string) file_get_contents($offside . '/src/NotifyHigh.php'),
            'the escaped directory gained no rewritten bytes');
        $this->assertSame($preLow, (string) file_get_contents($offside . '/src/NotifyLow.php'),
            'neither member, in either landing order');
        $this->assertDirectoryDoesNotExist($dir . '/out',
            'the rollback took every inside-root landing back — no residue at all');
    }

    // ================================================= happy path, armed

    public function testInRootApplyUnderThreadedRootsLandsNormally(): void
    {
        // Production shape, honored: the apply directory does not exist
        // yet (the window creates it — a missing root is admitted, an
        // existing non-directory refuses construction, see below), the
        // members sit inside the threaded scan root, and the whole
        // transaction lands normally. This is the wiring's happy path
        // through the SAME root set production feeds from ReportStage.
        $dir = $this->makeScratchDir();
        $tree = $this->materialize('namespaced_strict', $dir . '/tree');

        $cluster = $this->findClusterWithMembers($this->runPipeline($tree), ['notify', 'notify']);
        $this->assertNotNull($cluster);

        $returned = (new ApplyExtractor($dir . '/out', [$tree]))->apply($cluster, $dir . '/out');
        $this->assertNotSame([], $returned, 'the armed roots must not refuse an honest in-root apply');

        $rewritten = (string) file_get_contents($tree . '/src/NotifyHigh.php');
        $this->assertStringContainsString('Refactored', $rewritten, 'the call sites moved as the apply suite knows them');
        $this->assertFileExists($dir . '/out/' . ApplyExtractor::ARTIFACT_NAMESPACE . '/' . ApplyExtractor::BOOTSTRAP_FILE);
    }

    public function testConstructionRefusesAnExistingRootThatIsNotADirectory(): void
    {
        // Fail-closed doctrine kept (S52): a root that EXISTS and is not
        // a directory cannot ever admit writes — construction refuses
        // loudly rather than silently refusing every write later. A root
        // that does not exist yet is the window's own fresh tree and is
        // admitted (the happy path above pins that leg).
        $dir = $this->makeScratchDir();
        $file = $dir . '/afile';
        file_put_contents($file, 'x');

        try {
            new ApplyExtractor($file);
            $this->fail('an existing non-directory write root must refuse construction');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not resolve to a directory', $e->getMessage());
            $this->assertStringContainsString('fail-closed', $e->getMessage());
        }

        $this->assertNotNull(new ApplyExtractor($dir . '/does-not-exist-yet'));
    }

    // ============================================================ threading

    public function testRefactorPatchReporterCarriesTheThreadedRoots(): void
    {
        // The plain-parameter route pinned at the reporter: the two
        // output-S05 constructor parameters exist, default to the
        // library posture (null / []), and carry named values into the
        // state the F1b branch feeds to ApplyExtractor (the sole
        // production construction site — GONE-invariant: no `new
        // ApplyExtractor()` without a root survives in src/, grep-
        // verified in the impl report; the ReportStage wiring line is
        // quoted there too).
        $dir = $this->makeScratchDir();
        $reporter = new RefactorPatchReporter(
            null,
            applyConfinementRoot: $dir . '/out',
            scanConfinementRoots: [$dir . '/tree'],
        );

        $root = (new \ReflectionProperty(RefactorPatchReporter::class, 'applyConfinementRoot'))->getValue($reporter);
        $scanRoots = (new \ReflectionProperty(RefactorPatchReporter::class, 'scanConfinementRoots'))->getValue($reporter);
        $this->assertSame($dir . '/out', $root);
        $this->assertSame([$dir . '/tree'], $scanRoots);

        $plain = new RefactorPatchReporter();
        $this->assertNull((new \ReflectionProperty(RefactorPatchReporter::class, 'applyConfinementRoot'))->getValue($plain));
        $this->assertSame([], (new \ReflectionProperty(RefactorPatchReporter::class, 'scanConfinementRoots'))->getValue($plain));
    }

    // =============================================================== helpers

    /** Synthetic member block at $file — confine refuses before anything reads it. */
    private function blockAt(string $file, string $name): Block
    {
        return new Block($file, new LineRange(3, 9), 'function', null, null, $name, new \PhpParser\Node\Stmt\Nop());
    }

    private function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_s05_' . uniqid('', true);
        @mkdir($dir, 0o775, true);
        $this->scratch[] = $dir;
        return $dir;
    }

    private function fixtureRoot(): string
    {
        return dirname(__DIR__) . '/Fixtures/apply';
    }

    private function materialize(string $unit, string $to, string $sub = ''): string
    {
        $from = $this->fixtureRoot() . '/' . $unit . ($sub !== '' ? '/' . $sub : '');
        $this->assertDirectoryExists($from, "fixture unit {$unit} must ship");
        self::rcopy($from, $to);
        return $to;
    }

    private static function rcopy(string $from, string $to): void
    {
        @mkdir($to, 0o775, true);
        foreach ((array) scandir($from) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($from . '/' . $entry)) {
                self::rcopy($from . '/' . $entry, $to . '/' . $entry);
            } else {
                $dest = $to . '/' . (str_ends_with($entry, '.php.dist')
                    ? substr($entry, 0, -strlen('.dist'))
                    : $entry);
                copy($from . '/' . $entry, $dest);
            }
        }
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @chmod($path, 0o644);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * The production pipeline, the S46 house driver (ApplyEndToEndTest
     * law: tiny scratch corpora need the shipped default relaxations —
     * the two-file max_df / min-block-size adjustments).
     *
     * @param array<string, mixed> $tweaks named Config overrides
     * @return list<Cluster>
     */
    private function runPipeline(string $tree, array $tweaks = []): array
    {
        $params = [
            'paths' => [$tree],
            'exclude' => Config::defaults([])->exclude,
            'minBlockSize' => 3,
            'maxDocumentFrequency' => 1.0,
            'minClusterImpact' => 1,
            'lazyAst' => false,
        ];
        $config = new Config(...array_merge($params, $tweaks));

        $state = new PipelineState($config);
        $out = new NullOutput();
        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: false))->run($state, $out);
        (new ClusterStage(exactOnly: false))->run($state, $out);
        (new RefactorStage(useCache: false))->run($state, $out);

        return $state->clusters;
    }

    /**
     * @param list<Cluster> $clusters
     * @param list<string>  $names
     */
    private function findClusterWithMembers(array $clusters, array $names): ?Cluster
    {
        $wanted = $names;
        sort($wanted);
        foreach ($clusters as $cluster) {
            $got = array_map(static fn (Block $m): string => (string) $m->name, $cluster->members);
            sort($got);
            if ($got === $wanted) {
                return $cluster;
            }
        }
        return null;
    }
}
