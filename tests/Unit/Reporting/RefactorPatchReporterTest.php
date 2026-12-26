<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpParser\Node;
use PhpParser\NodeFinder;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Refactor\Hole;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Reporting\RefactorTestReporter;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Reporting\WritesReportFile;
use Phpdup\Util\LineRange;

final class RefactorPatchReporterTest extends TestCase
{
    public function testPatchHeaderCarriesClusterMetadata(): void
    {
        $cluster = $this->cluster();
        $cluster->signature = "function f(int \$x): mixed";
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        $this->assertStringContainsString("cluster {$cluster->id}", $patch);
        $this->assertStringContainsString("members: 2", $patch);
    }

    public function testPatchEmitsAddedAbstractionFile(): void
    {
        $cluster = $this->cluster();
        $cluster->signature = "function f(int \$x): mixed";
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        $this->assertStringContainsString("Refactored/{$cluster->id}.php", $patch);
        $this->assertStringContainsString("new file mode 100644", $patch);
        $this->assertStringContainsString('TODO: implement', $patch);
    }

    public function testPatchSkipsWhenSignatureMissing(): void
    {
        $cluster = $this->cluster();
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        $this->assertStringContainsString('No signature synthesised', $patch);
    }

    // ── output-035 (S6): metadata rows defuse, patch bytes stay raw ───────────

    public function testMetadataRowsDefuseFormulaTriggersAndPatchBytesStayRaw(): void
    {
        $cluster = new Cluster("=cmd|'/C calc'", [$this->blk('=evil.php'), $this->blk('clean.php')], 1.0, false);
        $cluster->signature = 'function f(int $x): mixed';
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);

        // Guarded metadata: cluster name and the member-hint paths.
        $this->assertStringContainsString("# phpdup refactor patch — cluster '=cmd|'/C calc'", $patch);
        $this->assertStringContainsString("# member[0] @ '=evil.php:1-1", $patch);
        $this->assertStringContainsString('# member[1] @ clean.php:1-1', $patch);

        // Carve-out: the synthetic hunk payload stays byte-faithful — the
        // structural `+` lines must not pick up a defuse prefix.
        $this->assertMatchesRegularExpression('/^\+function f\(int \$x\): mixed$/m', $patch);
        $this->assertStringContainsString("+<?php\n+declare(strict_types=1);", $patch);
        $this->assertDoesNotMatchRegularExpression("/^'[-+@]/m", $patch, 'no defuse prefix may reach patch body line starts');
        $this->assertStringContainsString('+++ b/Refactored/', $patch);
    }

    public function testApplySummaryMetadataRowsAreDefused(): void
    {
        // F1b arm: the "# cluster {id}: ..." skip rows are metadata.
        // output-022: the summary lands as apply-summary.md — its own name,
        // never masquerading under the dry branch's apply.diff.
        $dir = sys_get_temp_dir() . '/phpdup-patch-apply-defuse-' . uniqid('', true);
        $cluster = new Cluster('=SUM(A1)', [$this->blk('=evil.php'), $this->blk('clean.php')], 1.0, false);
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: Config::defaults([]),
        );
        try {
            (new RefactorPatchReporter())->writeTo($report, $dir, apply: true, dryRun: false);
            $summaryPath = $dir . DIRECTORY_SEPARATOR . RefactorPatchReporter::APPLY_SUMMARY_FILE;
            $this->assertFileExists($summaryPath);
            $this->assertFileDoesNotExist(
                $dir . DIRECTORY_SEPARATOR . RefactorPatchReporter::APPLY_DIFF_FILE,
                'apply mode must not write anything under the diff name',
            );
            $summary = (string)file_get_contents($summaryPath);
            $this->assertStringStartsWith('# phpdup apply summary', $summary);
            $this->assertStringContainsString("# cluster '=SUM(A1): no signature", $summary);
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testTestSkeletonHasOneRowPerMember(): void
    {
        $cluster = $this->cluster();
        $cluster->holes = [new Hole('__P0', 'literal', ['1', '2'])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);
        $this->assertStringContainsString("class Cluster{$cluster->id}Test", $skeleton);
        $this->assertStringContainsString('casesProvider', $skeleton);
        // Two member rows in the provider.
        $this->assertSame(2, substr_count($skeleton, "'member_"));
    }

    public function testGuidanceNamesTheDeclaredFunctionNotAClusterGhost(): void
    {
        // M4: the shipped declaration is the (registry-resolved) signature
        // name; the member hints must point at exactly that name — a human
        // following the guidance verbatim must not call an undefined ghost.
        $a = $this->cluster();
        $a->signature = "function sharedThing(\$v): mixed";
        $b = $this->namedCluster('OTHER');
        $b->signature = "function sharedThing(\$v): mixed";
        (new \Phpdup\Refactor\FunctionNameRegistry())->resolve([$a, $b]);

        $patchA = (new RefactorPatchReporter())->buildPatch($a);
        $patchB = (new RefactorPatchReporter())->buildPatch($b);

        $this->assertSame('sharedThing', $this->declarationName($patchA));
        $this->assertSame('sharedThing_OTHER', $this->declarationName($patchB), 'loser carries its content-id suffix');
        $this->assertCountAtLeast2($this->guidanceNames($patchA));
        $this->assertSame(
            array_fill(0, count($this->guidanceNames($patchA)), $this->declarationName($patchA)),
            $this->guidanceNames($patchA),
        );
        $this->assertSame(
            array_fill(0, count($this->guidanceNames($patchB)), $this->declarationName($patchB)),
            $this->guidanceNames($patchB),
        );
        $this->assertStringNotContainsString('f_' . $b->id, $patchB, 'the f_{clusterId} ghost is gone');
    }

    /** @param list<string> $names */
    private function assertCountAtLeast2(array $names): void
    {
        $this->assertGreaterThanOrEqual(2, count($names), 'one hint per member');
    }

    private function declarationName(string $patch): ?string
    {
        return preg_match('/^\+function ([a-zA-Z_][a-zA-Z0-9_]*)\(/m', $patch, $m) === 1 ? $m[1] : null;
    }

    /** @return list<string> names the guidance tells the human to call */
    private function guidanceNames(string $patch): array
    {
        preg_match_all('/return \\\\Refactored\\\\([a-zA-Z_][a-zA-Z0-9_]*)\(/', $patch, $m);
        return $m[1];
    }

    // ── output-011 / SEC-03: forged stream lines are refused at build time ──

    public function testAdversarialNewlineMemberPathIsRefusedAtBuildTime(): void
    {
        // Tab (a legal filename byte) must NOT trip the guard; the newline
        // in the second member's path must — with a named diagnostic.
        $cluster = new Cluster(
            'EVIL',
            [$this->blk("x\ty.php"), $this->blk("evil\n--- /dev/null\n++ hacked.php")],
            1.0,
            false,
        );
        try {
            (new RefactorPatchReporter())->buildPatch($cluster);
            $this->fail('buildPatch must refuse a newline-bearing member path');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('RefactorPatchReporter', $e->getMessage());
            $this->assertStringContainsString('member file path', $e->getMessage());
            $this->assertStringContainsString('newline (0x0A)', $e->getMessage());
            $this->assertStringNotContainsString("\n", $e->getMessage(), 'the diagnostic renders the byte visibly');
        }
    }

    public function testPatchStreamCannotBeForgedIntoFileCreation(): void
    {
        // SEC-03 regression: the original proof made `patch -p1` CREATE an
        // attacker-named file from a newline-in-dirname member path. Under
        // the refusal arm the forged stream never exists, so the write
        // primitive is structurally impossible — and nothing is created
        // anywhere before the refusal.
        $attackerFile = 'attacker-created-' . uniqid('', true) . '.php';
        $evilPath     = sys_get_temp_dir() . "/phpdup-x\n" . $attackerFile;
        $report       = new Report(
            files: 2,
            blocks: 2,
            parseErrors: 0,
            clusters: [new Cluster('EVIL', [$this->blk($evilPath), $this->blk('other.php')], 1.0, false)],
            config: Config::defaults([]),
        );
        $outDir = sys_get_temp_dir() . '/phpdup-patch-refuse-' . uniqid('', true);

        try {
            (new RefactorPatchReporter())->writeTo($report, $outDir);
            $this->fail('writeTo must refuse the forged member path');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('RefactorPatchReporter', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($outDir, 'refusal happens before mkdir');
        $this->assertSame(
            [],
            glob(sys_get_temp_dir() . '/' . $attackerFile) ?: [],
            'the attacker-named file can exist neither in the tree nor on disk',
        );
    }

    // ── output-019: the cluster id rides the same boundary as the paths ──────

    /** @return array<string,array{0: string, 1: string}> forged id => [id, byte name] */
    public static function forgedClusterIdProvider(): array
    {
        return [
            'newline + planted +-column line' => ["EVIL\n+exported via attacker hunk", 'newline (0x0A)'],
            'carriage return'                 => ["EVIL\r+--- /dev/null", 'carriage return (0x0D)'],
            'NUL byte'                        => ["EVIL\0pwned", 'NUL byte (0x00)'],
            'escape byte'                     => ["EVIL\x1b[31mred", 'escape byte (0x1B)'],
        ];
    }

    #[DataProvider('forgedClusterIdProvider')]
    public function testAdversarialClusterIdIsRefusedAtBuildTime(string $forgedId, string $byteName): void
    {
        // Refuse is the pinned arm (consistent with the member-path
        // boundary guard in buildPatch): the three stream seats — the
        // "# … cluster" metadata row, the "+ * … cluster {id}" hunk line
        // and the "f_{id}" fallback name — never see a forging byte
        // because the id that carries one is refused before anything
        // renders. The signature is set so a missing-reject regression
        // cannot hide behind the "No signature" early return.
        $cluster = new Cluster($forgedId, [$this->blk('x.php'), $this->blk('y.php')], 1.0, false);
        $cluster->signature = 'function f(int $x): mixed';
        try {
            (new RefactorPatchReporter())->buildPatch($cluster);
            $this->fail('buildPatch must refuse a cluster id carrying ' . $byteName);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('RefactorPatchReporter', $e->getMessage());
            $this->assertStringContainsString('cluster id', $e->getMessage());
            $this->assertStringContainsString($byteName, $e->getMessage());
            $this->assertStringNotContainsString("\n", $e->getMessage(), 'the diagnostic renders the byte visibly');
            $this->assertStringNotContainsString("\r", $e->getMessage(), 'the diagnostic renders the byte visibly');
        }
    }

    public function testForgedIdRefusalIgnoresAHandedSafeFilename(): void
    {
        // Slug::safe protects the FILENAME position only — a caller that
        // pre-slugs the name must not smuggle a raw forged id into the
        // stream seats. The boundary is on $cluster->id itself.
        $cluster = new Cluster("bad\rid", [$this->blk('x.php'), $this->blk('y.php')], 1.0, false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cluster id');
        (new RefactorPatchReporter())->buildPatch($cluster, 'already-slugged');
    }

    public function testRealHexIdRendersEveryStreamSeatUntouched(): void
    {
        // No behavior change for real ids: a content-shaped hex id prints
        // byte-identical at every seat the guard protects (acceptance 2).
        // The unparseable signature selects the f_{id} fallback-name arm —
        // the third seat named by the finding.
        $id = '0123456789abcdef';
        $cluster = $this->namedCluster($id);
        $cluster->signature = 'function (): mixed';
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        $this->assertStringContainsString("# phpdup refactor patch — cluster {$id}", $patch);
        $this->assertStringContainsString("+ * Auto-generated abstraction for phpdup cluster {$id}.", $patch);
        $this->assertStringContainsString("return \\Refactored\\f_{$id}(", $patch);
        $this->assertStringContainsString("Refactored/{$id}.php", $patch);
    }

    // ── output-038 / -043: memoized verdict + confined .patch surface ────────

    public function testUnsafeVerdictIsComputedOncePerClusterOnTheApplySurface(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup-patch-memo-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/a.php';
        $b = $dir . '/b.php';
        file_put_contents($a, "<?php\nfunction m1(\$x) { return \$this->dep(\$x); }\n");
        file_put_contents($b, "<?php\nfunction m2(\$x) { return \$this->dep(\$x); }\n");
        $out = $dir . '/apply';
        try {
            $report = $this->reportWith([$this->realBlk($a), $this->realBlk($b)], 'MEMO');
            $r = new RefactorPatchReporter(new SourceTextStore([$dir]));
            $r->writeTo($report, $out, apply: true, dryRun: false);

            // output-043: the F1b gate computed the verdict; the unsafe
            // fallback's buildPatch reused it. Two calls, one computation.
            $this->assertSame(1, $r->detectUnsafeComputations());
            $summary = (string)file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $this->assertStringContainsString('member uses $this', $summary);
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testPlantedSymlinkEscapeEmbedsNoOutRootContentInPatches(): void
    {
        $dir     = sys_get_temp_dir() . '/phpdup-patch-escape-' . uniqid('', true);
        $outside = $dir . '-outside';
        mkdir($dir, 0o775, true);
        mkdir($outside, 0o775, true);
        $secret = $outside . '/secret.php';
        file_put_contents($secret, "<?php\nfunction m2() { return 'TOP-SECRET-OUT-OF-ROOT'; }\n");
        $a = $dir . '/a.php';
        file_put_contents($a, "<?php\nfunction m1() { return 1; }\n");
        $link = $dir . '/link.php';
        symlink($secret, $link);
        $out = $dir . '/patches';
        try {
            // output-008: the escape victim's verdict is forced through the
            // confined store (AST unloaded) — a refusal there must fail the
            // cluster CLOSED, not merely note a skip and pass the gate.
            $members = [$this->realBlk($a), $this->realBlk($link)];
            $members[1]->ast = null;
            $report = $this->reportWith($members, 'ESCP');
            $store  = new SourceTextStore([$dir], warnOnSkip: false);
            (new RefactorPatchReporter($store))->writeTo($report, $out);

            $bodies = implode('', array_map(
                static fn(string $f): string => (string)file_get_contents($f),
                glob($out . '/*.patch') ?: [],
            ));
            $this->assertNotSame('', $bodies, 'the cluster still gets its patch — minus the refused bytes');
            $this->assertStringNotContainsString('TOP-SECRET-OUT-OF-ROOT', $bodies);
            $this->assertSame(["skipped symlinked path {$link} (target escapes the scan root)"], $store->skipNotes());
        } finally {
            $this->rrmdir($dir);
            $this->rrmdir($outside);
        }
    }

    // ── output-022: computed hunk header, distinct summary artifact, trait writes ──

    public function testHunkHeaderCountMatchesEmittedPayloadSingleLineSignature(): void
    {
        $cluster = $this->cluster();
        $cluster->signature = 'function f(int $x): mixed';
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        // 13 was always the truth even for a single-liner (the old literal
        // said 12); multi-line signatures now grow the count too.
        $this->assertHunkCountMatchesPayload($patch, 13);
    }

    public function testHunkHeaderCountMatchesEmittedPayloadMultiLineSignature(): void
    {
        $cluster = $this->cluster();
        $cluster->signature = "function f(\n    int \$x,\n    string \$y\n): mixed";
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        $this->assertHunkCountMatchesPayload($patch, 16);
        // Byte-faithful: every signature line rides the hunk prefixed, in order.
        foreach (['+function f(', '+    int $x,', '+    string $y', '+): mixed'] as $line) {
            $this->assertStringContainsString($line . "\n", $patch, "hunk must carry '{$line}' verbatim");
        }
    }

    public function testPerClusterPatchFileIsAcceptedByGnuPatchDryRun(): void
    {
        $probe = [];
        $probeRc = 1;
        exec('command -v patch 2>/dev/null', $probe, $probeRc);
        if ($probeRc !== 0 || $probe === []) {
            $this->markTestSkipped('GNU patch unavailable on this box');
        }

        $cluster = $this->cluster();
        $cluster->signature = "function f(\n    int \$x\n): mixed";
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: Config::defaults([]),
        );
        $dir = sys_get_temp_dir() . '/phpdup-patch-accept-' . uniqid('', true);
        try {
            (new RefactorPatchReporter())->writeTo($report, $dir);
            $patches = glob($dir . '/*.patch') ?: [];
            $this->assertCount(1, $patches, 'single-cluster report yields a single-member patch');
            $out = [];
            $rc = 0;
            exec(
                'patch -p1 --dry-run -d ' . escapeshellarg($dir) . ' -i ' . escapeshellarg($patches[0]) . ' 2>&1 </dev/null',
                $out,
                $rc,
            );
            $this->assertSame(0, $rc, 'GNU patch must accept the emitted diff: ' . implode("\n", $out));
            $this->assertDirectoryDoesNotExist($dir . '/Refactored', '--dry-run writes nothing');
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testApplyDryRunSurfaceKeepsTheDiffNameAndWritesNoSummary(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup-patch-dryname-' . uniqid('', true);
        $cluster = $this->cluster();
        $cluster->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: Config::defaults([]),
        );
        try {
            (new RefactorPatchReporter())->writeTo($report, $dir, apply: true, dryRun: true);
            $this->assertFileExists($dir . '/' . RefactorPatchReporter::APPLY_DIFF_FILE);
            $this->assertStringContainsString(
                '@@ -0,0 +1,13 @@',
                (string) file_get_contents($dir . '/' . RefactorPatchReporter::APPLY_DIFF_FILE),
                'the dry-run artifact is the scaffold diff, hunk header computed',
            );
            $this->assertFileDoesNotExist($dir . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testWritesRouteThroughSharedTraitWithoutRawWritePrimitives(): void
    {
        // Acceptance grep pinned as a test: the class composes the
        // sanctioned WritesReportFile trait and contains neither raw
        // write primitive (mkdir nor file_put_contents) itself.
        $this->assertContains(WritesReportFile::class, class_uses(RefactorPatchReporter::class));
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Reporting/RefactorPatchReporter.php');
        $this->assertIsString($source);
        $this->assertStringNotContainsString('file_put_contents', $source);
        $this->assertStringNotContainsString('@mkdir', $source);
    }

    // ── output-020 (S10): Slug::safe key collisions never silently drop ──────

    public function testCollidingSlugsEmitBothPatchesWithDeterministicSuffix(): void
    {
        // `a_c` and `a.c` are distinct ids that Slug::safe projects onto
        // ONE filename — the old map key let the later cluster silently
        // overwrite the earlier one's entry (last-write-wins). Both
        // artifacts must now land, the follower carrying the `-2` suffix,
        // and the suffix must reach INSIDE the patch too: the abstraction
        // path the patch declares moves with the filename, so two patches
        // can never both claim `Refactored/a_c.php`.
        $first = $this->namedCluster('a_c');
        $first->signature = 'function f(int $x): mixed';
        $second = $this->namedCluster('a.c');
        $second->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 4, blocks: 4, parseErrors: 0, clusters: [$first, $second], config: Config::defaults([]),
        );

        $files = (new RefactorPatchReporter())->build($report);

        $this->assertSame(['a_c.patch', 'a_c-2.patch'], array_keys($files));
        $this->assertStringContainsString("+++ b/Refactored/a_c.php\n", $files['a_c.patch']);
        $this->assertStringContainsString("+++ b/Refactored/a_c-2.php\n", $files['a_c-2.patch']);
        $this->assertStringContainsString(
            '# phpdup refactor patch — cluster a.c',
            $files['a_c-2.patch'],
            'the disambiguated patch still names its own raw id',
        );
    }

    public function testWriteToPlainSurfaceLandsBothCollidedPatches(): void
    {
        // The disk consequence of the map fix: the output dir carries BOTH
        // patches, not just the last write.
        $first = $this->namedCluster('a_c');
        $first->signature = 'function f(int $x): mixed';
        $second = $this->namedCluster('a.c');
        $second->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 4, blocks: 4, parseErrors: 0, clusters: [$first, $second], config: Config::defaults([]),
        );
        $dir = sys_get_temp_dir() . '/phpdup-patch-clash-' . uniqid('', true);
        try {
            (new RefactorPatchReporter())->writeTo($report, $dir);
            $names = array_map('basename', glob($dir . '/*.patch') ?: []);
            sort($names);
            $this->assertSame(['a_c-2.patch', 'a_c.patch'], $names);
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testIdenticalSeededIdsStillEmitBothPatches(): void
    {
        // The hand-seeded twin of the SAME id (the integrity class
        // S08/S09 defend): raw ids are equal, so no id-derived split
        // exists — the insertion-order suffix still carries both artifacts
        // out of the map instead of the last write eating the first.
        $a = $this->namedCluster('DUP');
        $a->signature = 'function f(int $x): mixed';
        $b = $this->namedCluster('DUP');
        $b->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 4, blocks: 4, parseErrors: 0, clusters: [$a, $b], config: Config::defaults([]),
        );

        $this->assertSame(
            ['DUP.patch', 'DUP-2.patch'],
            array_keys((new RefactorPatchReporter())->build($report)),
        );
    }

    public function testSuffixSkipsPlainNamesOwnedByLaterGroups(): void
    {
        // Interleaved groups: `a_c`/`a.c` collide, and `a_c-2`/`a.c-2`
        // collide. The follower of the FIRST group must not grab the plain
        // `a_c-2` name the second group's leader owns — it moves to the
        // next free slot, and each group's own follower advances past
        // every claimed candidate. Deterministic in insertion order.
        $clusters = [];
        foreach (['a_c', 'a.c', 'a_c-2', 'a.c-2'] as $id) {
            $cluster = $this->namedCluster($id);
            $cluster->signature = 'function f(int $x): mixed';
            $clusters[] = $cluster;
        }
        $report = new Report(
            files: 8, blocks: 8, parseErrors: 0, clusters: $clusters, config: Config::defaults([]),
        );

        $this->assertSame(
            ['a_c.patch', 'a_c-3.patch', 'a_c-2.patch', 'a_c-2-2.patch'],
            array_keys((new RefactorPatchReporter())->build($report)),
        );
    }

    public function testNoCollisionRunKeepsPlainSlugKeysAndUntouchedBytes(): void
    {
        // Acceptance 2: the suffix appears ONLY on an actual clash.
        // Near-miss shapes that do NOT collide (`a-c` keeps its dash — a
        // safe byte) hold their plain keys, a lone-member cluster sharing
        // a slug with an emitted one mints no name and forces no suffix,
        // and each artifact's bytes equal the direct buildPatch render —
        // single-cluster goldens cannot move.
        $a = $this->namedCluster('a_c');
        $a->signature = 'function f(int $x): mixed';
        $b = $this->namedCluster('a-c');
        $b->signature = 'function f(int $x): mixed';
        $lone = $this->namedCluster('a.c');
        $lone->members = [$this->blk('t1.php')];
        $lone->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 5, blocks: 5, parseErrors: 0, clusters: [$a, $b, $lone], config: Config::defaults([]),
        );

        $files = (new RefactorPatchReporter())->build($report);

        $this->assertSame(['a_c.patch', 'a-c.patch'], array_keys($files));
        $this->assertSame((new RefactorPatchReporter())->buildPatch($a), $files['a_c.patch']);
    }

    // ── output-021 (O-19): the F1a dry leg disambiguates before concatenating ──

    public function testApplyDryRunCollidedSlugsMintOnePathPerHunk(): void
    {
        // The self-contradictory scaffold: `a_c` and `a.c` project onto ONE
        // slug, and the pre-O-19 dry leg fed both raw projections into one
        // apply.diff — two "new file" hunks declaring the SAME
        // `Refactored/a_c.php` path, which no git-apply could ever honor.
        // The plain surface already disambiguates in build(); the dry leg
        // must obey the same law before concatenating.
        $first = $this->namedCluster('a_c');
        $first->signature = 'function f(int $x): mixed';
        $second = $this->namedCluster('a.c');
        $second->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 4, blocks: 4, parseErrors: 0, clusters: [$first, $second], config: Config::defaults([]),
        );
        $dir = sys_get_temp_dir() . '/phpdup-patch-dyclash-' . uniqid('', true);
        try {
            (new RefactorPatchReporter())->writeTo($report, $dir, apply: true, dryRun: true);
            $diff = (string) file_get_contents($dir . '/' . RefactorPatchReporter::APPLY_DIFF_FILE);

            // One path per hunk: each Refactored name is claimed exactly
            // once, on both the git header and the +++ target line.
            $this->assertSame(1, substr_count($diff, '+++ b/Refactored/a_c.php'),
                'the leader keeps the plain abstraction path');
            $this->assertSame(1, substr_count($diff, '+++ b/Refactored/a_c-2.php'),
                'the collided follower moves to the suffixed path');
            $this->assertSame(1, substr_count($diff, 'diff --git a/Refactored/a_c.php b/Refactored/a_c.php'));
            $this->assertSame(1, substr_count($diff, 'diff --git a/Refactored/a_c-2.php b/Refactored/a_c-2.php'));
            $this->assertSame(2, substr_count($diff, 'new file mode 100644'),
                'both clusters still contribute their hunk — nothing is dropped');

            // Insertion order and identity honesty survive the suffix: the
            // leader's patch lands first and each still names its OWN raw id.
            $leaderAt = strpos($diff, '# phpdup refactor patch — cluster a_c');
            $followerAt = strpos($diff, '# phpdup refactor patch — cluster a.c');
            $this->assertIsInt($leaderAt);
            $this->assertIsInt($followerAt);
            $this->assertLessThan($followerAt, $leaderAt);
            $this->assertLessThan(
                strpos($diff, '+++ b/Refactored/a_c-2.php'),
                $followerAt,
                'the suffixed path belongs to the second cluster',
            );
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testApplyDryRunWithoutCollisionPassesSlugsThroughByteIdentically(): void
    {
        // The suffix is evidence of a collision, never routine decoration:
        // a clash-free dry run concatenates exactly the direct buildPatch
        // renders (null safeId => Slug::safe projection), byte-for-byte —
        // the posture every pre-O-19 pin (and the single-cluster diff name
        // test) keeps holding.
        $a = $this->namedCluster('a_c');
        $a->signature = 'function f(int $x): mixed';
        $b = $this->namedCluster('a-c');
        $b->signature = 'function f(int $x): mixed';
        $report = new Report(
            files: 4, blocks: 4, parseErrors: 0, clusters: [$a, $b], config: Config::defaults([]),
        );
        $dir = sys_get_temp_dir() . '/phpdup-patch-dynoclash-' . uniqid('', true);
        try {
            (new RefactorPatchReporter())->writeTo($report, $dir, apply: true, dryRun: true);
            $diff = (string) file_get_contents($dir . '/' . RefactorPatchReporter::APPLY_DIFF_FILE);
            $probe = new RefactorPatchReporter();
            $this->assertSame(
                implode("\n", [$probe->buildPatch($a), $probe->buildPatch($b)]),
                $diff,
                'no clash means no decoration — the dry bytes equal the direct renders',
            );
            $this->assertStringNotContainsString('a_c-2', $diff);
        } finally {
            $this->rrmdir($dir);
        }
    }

    /**
     * Parse the emitted `@@ -0,0 +1,N @@` header and count the actual
     * hunk `+` rows beneath it; the two must agree (output-022).
     */
    private function assertHunkCountMatchesPayload(string $patch, int $expected): void
    {
        $this->assertSame(1, preg_match('/^@@ -0,0 \+1,(\d+) @@$/m', $patch, $m));
        $claimed = (int) $m[1];
        $lines = explode("\n", $patch);
        $headerIdx = array_search($m[0], $lines, true);
        $this->assertIsInt($headerIdx, 'the matched header must be a real line');
        $actual = 0;
        for ($i = $headerIdx + 1; $i < count($lines) && str_starts_with($lines[$i], '+'); $i++) {
            $actual++;
        }
        $this->assertSame($expected, $claimed);
        $this->assertSame($claimed, $actual, 'header count must equal the emitted added lines');
    }

    /** @param list<Block> $members */
    private function reportWith(array $members, string $id): Report
    {
        $cluster = new Cluster($id, $members, 1.0, false);
        return new Report(
            files: 2, blocks: 2, parseErrors: 0,
            clusters: [$cluster], config: Config::defaults([dirname($members[0]->file)]),
        );
    }

    private function realBlk(string $file): Block
    {
        $stmts = (new AstParser())->parseCode((string)file_get_contents($file));
        return new Block(
            file: $file, range: new LineRange(2, 2), kind: 'function',
            namespace: null, class: null, name: null, ast: $stmts[0],
        );
    }

    private function namedCluster(string $id): Cluster
    {
        $blocks = [$this->blk('t1.php'), $this->blk('t2.php')];
        return new Cluster($id, $blocks, 1.0, false);
    }

    private function cluster(): Cluster
    {
        $blocks = [$this->blk('test1.php'), $this->blk('test2.php')];
        return new Cluster('TEST', $blocks, 1.0, false);
    }

    private function blk(string $file): Block
    {
        $stmts = (new \Phpdup\Parsing\AstParser())->parseCode('<?php $x;');
        return new Block(
            file: $file,
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: null,
            ast: $stmts[0],
        );
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            if (is_link($p)) {
                @unlink($p);
            } elseif (is_dir($p)) {
                $this->rrmdir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }

    // ── output-004 (half B): honest F1b tallies — counted == verified ───────

    /** Extract one named function block bound to a real file path. */
    private function s44bBlock(string $file, string $name): Block
    {
        $stmts = (new AstParser())->parseCode((string) file_get_contents($file));
        $this->assertNotNull($stmts);
        foreach ((new \Phpdup\Extraction\BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
            if ($block->kind === 'function' && $block->name === $name) {
                return $block;
            }
        }
        $this->fail("fixture: no function {$name} in {$file}");
    }

    /**
     * Cluster primed the way the apply chain primes its real ones:
     * generalizedAst, signature and non-empty hole paths (the extractor's
     * write window opens; hole-less variants blank the paths to take the
     * early-return arm).
     *
     * @param list<Block> $members
     */
    private function s44bCluster(string $id, array $members, bool $withHoles): Cluster
    {
        $cluster = new Cluster($id, $members, 1.0, false);
        $cluster->generalizedAst = $members[0]->ast;
        $cluster->signature = 'function tallyThing($u, $s): mixed';
        $cluster->holePaths = $withHoles ? ['__P0' => ['stmts', 0]] : [];
        return $cluster;
    }

    /** @param list<Cluster> $clusters */
    private function s44bReport(string $root, array $clusters): Report
    {
        return new Report(
            files: 4, blocks: 4, parseErrors: 0,
            clusters: $clusters, config: Config::defaults([$root]),
        );
    }

    public function testF1bSummaryTalliesOnlyVerifiedMemberRewrites(): void
    {
        // Happy path: apply() returned two member files it rewrote AND
        // read back byte-for-byte — the summary states both numbers.
        $dir = sys_get_temp_dir() . '/phpdup-patch-s44b-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/alpha.php';
        $b = $dir . '/beta.php';
        file_put_contents($a, "<?php\nfunction tallyAlpha(\$u, \$s) { return \$s + 1; }\n");
        file_put_contents($b, "<?php\nfunction tallyBeta(\$u, \$s) { return \$s + 2; }\n");
        $out = $dir . '/apply';
        try {
            $members = [$this->s44bBlock($a, 'tallyAlpha'), $this->s44bBlock($b, 'tallyBeta')];
            $report = $this->s44bReport($dir, [$this->s44bCluster('TALLY', $members, true)]);
            (new RefactorPatchReporter(new SourceTextStore([$dir])))->writeTo($report, $out, apply: true, dryRun: false);

            $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $this->assertStringContainsString("# Applied: 1 clusters\n", $summary);
            $this->assertStringContainsString(
                "# Verified member rewrites: 2 files (each read back byte-for-byte after the transaction)\n",
                $summary,
                'the member-file line rides apply()s verified list',
            );
            $this->assertStringContainsString('# Files: TALLY.php', $summary);
            $this->assertStringNotContainsString('Skipped:', $summary);
            $this->assertFileExists($out . '/Refactored/TALLY.php');
            $this->assertStringContainsString('Refactored\\tallyThing(', (string) file_get_contents($a));
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testClusterThatLandsNothingRidesSkippedNotApplied(): void
    {
        // The remaining tally dishonesty half B closes: a hole-less
        // cluster returns from apply() BEFORE the write window opens —
        // zero files change. Counting it Applied (the old behaviour)
        // claimed a refactor the tree never received.
        $dir = sys_get_temp_dir() . '/phpdup-patch-s44b-hole-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/alpha.php';
        $b = $dir . '/beta.php';
        file_put_contents($a, "<?php\nfunction tallyAlpha(\$u, \$s) { return \$s + 1; }\n");
        file_put_contents($b, "<?php\nfunction tallyBeta(\$u, \$s) { return \$s + 2; }\n");
        $srcA = (string) file_get_contents($a);
        $out = $dir . '/apply';
        try {
            $members = [$this->s44bBlock($a, 'tallyAlpha'), $this->s44bBlock($b, 'tallyBeta')];
            $report = $this->s44bReport($dir, [$this->s44bCluster('NOHOLE', $members, false)]);
            (new RefactorPatchReporter(new SourceTextStore([$dir])))->writeTo($report, $out, apply: true, dryRun: false);

            $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $this->assertStringContainsString("# Applied: 0 clusters\n", $summary);
            $this->assertStringContainsString("# Verified member rewrites: 0 files", $summary);
            $this->assertStringContainsString("# cluster NOHOLE: nothing applied (no verified member rewrite)", $summary);
            $this->assertStringNotContainsString('# Files:', $summary, 'no Files row for a cluster that landed nothing');
            $this->assertDirectoryDoesNotExist($out . '/Refactored', 'the write window never opened');
            $this->assertSame($srcA, (string) file_get_contents($a));
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testMidWindowRollbackKeepsTheTallyOnTheCleanClusterOnly(): void
    {
        // One clean cluster + one whose member write refuses mid-window
        // (rollback fires, artifacts vanish): the Applied tally grows
        // ONLY on the clean verified list, the rolled-back cluster rides
        // the error rows carrying its refusal + rollback outcome.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: a chmod-0444 file stays writable');
        }
        $dir = sys_get_temp_dir() . '/phpdup-patch-s44b-mix-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/alpha.php';
        $b = $dir . '/beta.php';
        $y = $dir . '/broken-ok.php';
        $x = $dir . '/broken-blocked.php';
        file_put_contents($a, "<?php\nfunction tallyAlpha(\$u, \$s) { return \$s + 1; }\n");
        file_put_contents($b, "<?php\nfunction tallyBeta(\$u, \$s) { return \$s + 2; }\n");
        file_put_contents($y, "<?php\nfunction tallyBrokenOk(\$u, \$s) { return \$s + 3; }\n");
        file_put_contents($x, "<?php\nfunction tallyBrokenBlocked(\$u, \$s) { return \$s + 4; }\n");
        $srcY = (string) file_get_contents($y);
        $srcX = (string) file_get_contents($x);

        $good = $this->s44bCluster('GOOD', [$this->s44bBlock($a, 'tallyAlpha'), $this->s44bBlock($b, 'tallyBeta')], true);
        // Member ORDER puts the writable file first in the window: its
        // rewrite really lands before the blocked second write refuses —
        // the torn state the rollback must erase.
        $broken = $this->s44bCluster('BROKEN', [$this->s44bBlock($y, 'tallyBrokenOk'), $this->s44bBlock($x, 'tallyBrokenBlocked')], true);
        chmod($x, 0o444);
        $out = $dir . '/apply';
        try {
            $report = $this->s44bReport($dir, [$good, $broken]);
            (new RefactorPatchReporter(new SourceTextStore([$dir])))->writeTo($report, $out, apply: true, dryRun: false);

            $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $this->assertStringContainsString("# Applied: 1 clusters\n", $summary);
            $this->assertStringContainsString('# Verified member rewrites: 2 files', $summary);
            $this->assertStringContainsString('# cluster BROKEN: error - ApplyExtractor: refusing cluster BROKEN', $summary);
            $this->assertStringContainsString('writing ' . $x . ' failed', $summary,
                'the refused write rides the error row');
            $this->assertStringContainsString('planned writes were rolled back', $summary,
                'and so does the rollback outcome');
            $this->assertStringNotContainsString('BROKEN.php', explode('# Skipped', $summary)[0],
                'the Files row lists only the clean cluster');
            $this->assertFileDoesNotExist($out . '/Refactored/BROKEN.php',
                'the broken window un-landed its artifact');
            $this->assertSame($srcY, (string) file_get_contents($y),
                'the member rewrite that HAD landed is restored byte-for-byte');
            $this->assertSame($srcX, (string) file_get_contents($x));
            $this->assertStringContainsString('Refactored\\tallyThing(', (string) file_get_contents($a),
                'the clean cluster keeps its verified rewrites');
        } finally {
            chmod($x, 0o644);
            $this->rrmdir($dir);
        }
    }

    public function testApplyErrorRowCollapsesForgedNewlineToOneSanitizedLine(): void
    {
        // output-022 (O-20): the mkdir refusal names the artifact directory
        // VERBATIM, so a crafted apply path embeds "\n# forged" in the
        // lower-layer message — the only unsanitized text riding the F1b
        // summary. The row must stay ONE `#` line with the byte marked by
        // the shared ControlText::substitute venue, never forge a second
        // summary line into the artifact humans trust unread. The newline
        // is a legal Linux name byte, so $out itself lands; the refusal
        // comes from the FILE planted at its Refactored seat.
        $dir = sys_get_temp_dir() . '/phpdup-patch-o20-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/alpha.php';
        $b = $dir . '/beta.php';
        file_put_contents($a, "<?php\nfunction tallyAlpha(\$u, \$s) { return \$s + 1; }\n");
        file_put_contents($b, "<?php\nfunction tallyBeta(\$u, \$s) { return \$s + 2; }\n");
        $out = $dir . "/apply\n# forged";
        mkdir($out, 0o775, true);
        file_put_contents($out . '/Refactored', 'planted file — not a directory');
        try {
            $members = [$this->s44bBlock($a, 'tallyAlpha'), $this->s44bBlock($b, 'tallyBeta')];
            $cluster = $this->s44bCluster('O20', $members, true);
            $report = $this->s44bReport($dir, [$cluster]);
            (new RefactorPatchReporter(new SourceTextStore([$dir])))->writeTo($report, $out, apply: true, dryRun: false);

            $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $lines = explode("\n", $summary);
            $this->assertSame([], array_values(array_filter(
                $lines, static fn (string $l): bool => str_starts_with($l, '# forged'),
            )), 'the crafted newline forges no summary line');
            $rows = array_values(array_filter(
                $lines, static fn (string $l): bool => str_starts_with($l, '# cluster O20: error - '),
            ));
            $this->assertCount(1, $rows, 'the refusal rides exactly one sanitized # line');
            $this->assertStringContainsString("\u{FFFD}# forged", $rows[0],
                'the substitution marks the byte in place inside the single row');
            $this->assertStringContainsString('no files were written', $rows[0],
                'the refusal verdict itself stays readable on the row');
        } finally {
            $this->rrmdir($dir);
        }
    }

    // ── output-008 (S50): AST-verified unsafe gate — fail CLOSED, never silently safe ──

    public function testBareThisUnderClosureBindIsRefusedWhereTheOldRegexPassed(): void
    {
        // PDREF repro: `bind($this, $x, 'p1')` contains no `$this->` byte,
        // so the old str_contains gate waved the member through; the hoisted
        // function then fatals "Using $this when not in object context".
        $patch = $this->s50PatchFor(
            "<?php\nclass L1 { public function leaky(\$x) { return \\Closure::bind(\$this, \$x, 'p1'); } }",
            ['method' => 2],
        );
        $this->assertStringContainsString('*** MANUAL REVIEW REQUIRED ***', $patch);
        $this->assertStringContainsString('member uses $this — needs context-aware extraction', $patch);
    }

    public function testThisArrowFunctionMemberIsRefused(): void
    {
        $patch = $this->s50PatchFor(
            "<?php\nclass A2 { public function ar(): \\Closure { return fn() => \$this->x; } }",
            ['method' => 2],
        );
        $this->assertStringContainsString('member uses $this', $patch);
    }

    public function testSelfStaticParentMemberIsRefusedAsClassBound(): void
    {
        // r1 MEDIUM-1 pin for the 'class' arm (S50 fix1): self::/static::/
        // parent:: re-binds to the class the hoisted function no longer
        // lives in. Without this fixture the whole 84-gate stays GREEN with
        // the arm's assignment commented out (r1 M-E mutation-proof).
        $patch = $this->s50PatchFor(
            "<?php\nclass R1c { public function own() { return self::make(); } }",
            ['method' => 2],
        );
        $this->assertStringContainsString('*** MANUAL REVIEW REQUIRED ***', $patch);
        $this->assertStringContainsString('member uses self::/static::/parent:: — class-bound', $patch);
    }

    public function testGeneratorMemberIsRefusedAsYield(): void
    {
        // r1 MEDIUM-1 pin for the 'yield' arm (S50 fix1): hoisting a
        // generator body silently turns the extracted function into a
        // generator — call semantics change at the first consumer.
        $patch = $this->s50PatchFor(
            "<?php\nfunction r1g() { yield 1; }",
            ['function' => 2],
        );
        $this->assertStringContainsString('*** MANUAL REVIEW REQUIRED ***', $patch);
        $this->assertStringContainsString('member is a generator (yield)', $patch);
    }

    public function testNestedArrowWithoutThisStillRefusedAsCaptureRisk(): void
    {
        // The finding's `fn() =>` hole independent of $this: a nested arrow
        // captures by value at definition — hoisting rewires what it sees.
        $patch = $this->s50PatchFor(
            "<?php\nfunction a3() { return fn() => 5; }",
            ['function' => 2],
        );
        $this->assertStringContainsString('member declares a closure (capture analysis required)', $patch);
    }

    public function testThisInsideACommentIsNotFlagged(): void
    {
        // The false-positive the regex could not express: `$this->` in a
        // comment is not a $this use.
        $patch = $this->s50PatchFor(
            "<?php\nclass A4 { public function doc(\$x) { /* was \$this->dep() */ return \$x + 1; } }",
            ['method' => 2],
        );
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    public function testHazardsMentionedInStringsAreNotFlagged(): void
    {
        // Every byte the retired text heuristics tripped on, riding inside
        // string literals and comments: `self::`, `function (`, `yield`.
        $patch = $this->s50PatchFor(
            "<?php\nfunction a5(\$k) {\$s = 'self::x and function () { and yield'; return \$s . \$k;}",
            ['function' => 2],
        );
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    public function testByRefBindingIsRefused(): void
    {
        // foreach value-by-ref mutates the iterated array in place — the
        // reference semantics die on hoist.
        $patch = $this->s50PatchFor(
            "<?php\nfunction b1(array \$xs) { foreach (\$xs as &\$v) { \$v = 1; } return \$xs; }",
            ['function' => 2],
        );
        $this->assertStringContainsString('member uses by-ref binding', $patch);
    }

    public function testStaticLocalStateIsRefused(): void
    {
        $patch = $this->s50PatchFor(
            "<?php\nfunction b2() { static \$cache = []; return count(\$cache); }",
            ['function' => 2],
        );
        $this->assertStringContainsString('member declares static local state', $patch);
    }

    public function testGlobalTouchIsRefused(): void
    {
        $patch = $this->s50PatchFor(
            "<?php\nfunction b3() { global \$g; return \$g; }",
            ['function' => 2],
        );
        $this->assertStringContainsString('member touches global state', $patch);
    }

    public function testByRefReturnIsRefused(): void
    {
        $patch = $this->s50PatchFor(
            "<?php\nfunction &b4(\$x) { return \$x; }",
            ['function' => 2],
        );
        $this->assertStringContainsString('member uses by-ref binding', $patch);
    }

    public function testBreakEscapingTheMemberIsRefused(): void
    {
        // An if-rooted member living inside a host loop: its bare `break`
        // targeted that host loop — extraction retargets or breaks compile.
        $patch = $this->s50PatchFor(
            "<?php\nif (\$c) { break; }",
            ['if' => 2],
        );
        $this->assertStringContainsString('member jumps out of the hoisted block', $patch);
    }

    public function testBreakContainedInsideMemberLoopIsNotFlagged(): void
    {
        // The control: a foreach-rooted member owning its break survives
        // hoisting untouched — the extraction is safe.
        $patch = $this->s50PatchFor(
            "<?php\nforeach (\$xs as \$v) { if (\$v) { break; } }",
            ['foreach' => 2],
        );
        $this->assertStringNotContainsString('MANUAL REVIEW', $patch);
    }

    public function testBreakLevelBeyondMemberLoopIsRefused(): void
    {
        $patch = $this->s50PatchFor(
            "<?php\nforeach (\$xs as \$v) { break 2; }",
            ['foreach' => 2],
        );
        $this->assertStringContainsString('member jumps out of the hoisted block', $patch);
    }

    public function testUnreadableMemberFailsClosedOnBothSurfaces(): void
    {
        // Plan acceptance: unreadable-member file ⇒ cluster UNSAFE + reason,
        // never silently safe. The old gate `continue`d past it.
        $missing = sys_get_temp_dir() . '/phpdup-s50-gone-' . uniqid('', true) . '/ghost.php';
        $cluster = new Cluster('GONE', [
            $this->s50Block($missing, 2, 2, 'function'),
            $this->blk('s50-present.php'),
        ], 1.0, false);
        $report = new Report(
            files: 1, blocks: 1, parseErrors: 0, clusters: [$cluster], config: Config::defaults([]),
        );
        $dir = sys_get_temp_dir() . '/phpdup-s50-gone-out-' . uniqid('', true);
        try {
            $patch = (new RefactorPatchReporter())->buildPatch($cluster, null, new SourceTextStore([dirname($missing)]));
            $this->assertStringContainsString('*** MANUAL REVIEW REQUIRED ***', $patch);
            $this->assertStringContainsString('member source unreadable — unverified, fail closed', $patch);

            $r = new RefactorPatchReporter(new SourceTextStore([dirname($missing)]));
            $r->writeTo($report, $dir, apply: true, dryRun: false);
            $summary = (string) file_get_contents($dir . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $this->assertStringContainsString('# cluster GONE: member source unreadable', $summary);
            $this->assertStringNotContainsString('# cluster GONE: error -', $summary,
                'fail-closed rides Skipped as a verdict, not as a swallowed exception');
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testStaleSpanFailsClosed(): void
    {
        // The recorded range matches no node: verification is impossible,
        // so the cluster is refused — the old gate just skipped it.
        [$dir, $file] = $this->s50Write('c1.php', "<?php\nfunction c1() { return 1; }");
        try {
            $patch = $this->s50PatchForFile($file, 9, 9, 'function', $dir);
            $this->assertStringContainsString('member not found at its recorded span — unverified, fail closed', $patch);
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testUnparseableSourceFailsClosedNamingTextSuspects(): void
    {
        // Bytes that do not parse can never clear the gate; the demoted
        // text heuristics survive ONLY as this suspect annotation.
        [$dir, $file] = $this->s50Write(
            'c2.php',
            "<?php\nfunction broken( { return \$this->x; }",
        );
        try {
            $patch = $this->s50PatchForFile($file, 2, 2, 'function', $dir);
            $this->assertStringContainsString('member source unparseable — unverified, fail closed', $patch);
            $this->assertStringContainsString('(text scan names $this-> — heuristic, unverified)', $patch);
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testStoreReParseVerdictsMatchTheLoadedAstOnRealBytes(): void
    {
        // Same member, two verification paths: loaded AST vs re-parsed
        // confined bytes must agree byte-for-byte (PDREF through both).
        [$dir, $file] = $this->s50Write(
            'd1.php',
            "<?php\nclass D1 { public function leaky(\$x) { return \\Closure::bind(\$this, \$x, 'p1'); } }",
        );
        try {
            $loaded = $this->s50PatchForFile($file, 2, 2, 'method', $dir, loadAst: true);
            $reParsed = $this->s50PatchForFile($file, 2, 2, 'method', $dir, loadAst: false);
            $this->assertStringContainsString('member uses $this', $loaded);
            $this->assertSame($loaded, $reParsed, 'both verification paths reach the same patch');
        } finally {
            $this->rrmdir($dir);
        }
    }

    // ── S47 owed pins (r1 LOW-1, reporter halves; apply halves owed onward) ──

    public function testApplySummaryCarriesBootstrapRowRightAfterFilesRow(): void
    {
        // S47 r1 P3.summary_bootstrap_row_exact + summary_row_after_files_line
        $dir = sys_get_temp_dir() . '/phpdup-patch-s50-boot-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/alpha.php';
        $b = $dir . '/beta.php';
        file_put_contents($a, "<?php\nfunction tallyAlpha(\$u, \$s) { return \$s + 1; }\n");
        file_put_contents($b, "<?php\nfunction tallyBeta(\$u, \$s) { return \$s + 2; }\n");
        $out = $dir . '/apply';
        try {
            $members = [$this->s44bBlock($a, 'tallyAlpha'), $this->s44bBlock($b, 'tallyBeta')];
            $report = $this->s44bReport($dir, [$this->s44bCluster('BOOT', $members, true)]);
            (new RefactorPatchReporter(new SourceTextStore([$dir])))->writeTo($report, $out, apply: true, dryRun: false);

            $lines = explode("\n", (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE));
            $filesIdx = array_search('# Files: BOOT.php', $lines, true);
            $this->assertIsInt($filesIdx, 'the Files row must exist');
            $this->assertSame(
                '# Bootstrap: ' . str_replace('\\', '/', ApplyExtractor::bootstrapStubPath($out))
                . " — require_once it (or the listed files) to load the generated abstractions",
                $lines[$filesIdx + 1] ?? '',
                'the Bootstrap row names the exact stub path and rides directly after Files',
            );
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testZeroAppliedSummaryCarriesNoBootstrapRow(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup-patch-s50-noboot-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $a = $dir . '/alpha.php';
        $b = $dir . '/beta.php';
        file_put_contents($a, "<?php\nfunction tallyAlpha(\$u, \$s) { return \$s + 1; }\n");
        file_put_contents($b, "<?php\nfunction tallyBeta(\$u, \$s) { return \$s + 2; }\n");
        $out = $dir . '/apply';
        try {
            $members = [$this->s44bBlock($a, 'tallyAlpha'), $this->s44bBlock($b, 'tallyBeta')];
            $report = $this->s44bReport($dir, [$this->s44bCluster('NOHOLE', $members, false)]);
            (new RefactorPatchReporter(new SourceTextStore([$dir])))->writeTo($report, $out, apply: true, dryRun: false);

            $summary = (string) file_get_contents($out . '/' . RefactorPatchReporter::APPLY_SUMMARY_FILE);
            $this->assertStringNotContainsString('# Bootstrap:', $summary,
                'nothing landed — no stub exists, so no stub row may be promised');
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testFallbackHintNamesTheSameGhostThePatchDeclares(): void
    {
        // S47 r1 P2.fallback pins, reporter half: an unparseable signature
        // falls back to `f_{clusterId}` — the hint and the declaration must
        // name the SAME identity (output-003's shared name builder), and
        // reverting the fallback to a flat name goes RED on this pin.
        $cluster = $this->namedCluster('FB');
        $cluster->signature = 'function (): mixed';
        $patch = (new RefactorPatchReporter())->buildPatch($cluster);
        $this->assertSame(
            ['f_' . $cluster->id, 'f_' . $cluster->id],
            $this->guidanceNames($patch),
        );
    }

    /**
     * One-member cluster over generated source, verdict reached through the
     * member's LOADED AST — the shape the extractor hands the apply chain.
     *
     * @param array<string,int> $kindAt kind => the line the member spans
     */
    private function s50PatchFor(string $code, array $kindAt): string
    {
        [$dir, $file] = $this->s50Write('s50-' . substr(md5($code), 0, 8) . '.php', $code);
        try {
            [$kind, $line] = [array_key_first($kindAt), reset($kindAt)];
            $ast = $this->s50NodeAt($code, $line, $kind);
            $cluster = new Cluster('S50', [new Block(
                file: $file, range: new LineRange($line, $line), kind: $kind,
                namespace: null, class: null, name: null, ast: $ast,
            )], 1.0, false);
            return (new RefactorPatchReporter())->buildPatch($cluster, null, new SourceTextStore([$dir]));
        } finally {
            $this->rrmdir($dir);
        }
    }

    /** @return array{0: string, 1: string} */
    private function s50Write(string $name, string $code): array
    {
        $dir = sys_get_temp_dir() . '/phpdup-s50-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $file = $dir . '/' . $name;
        file_put_contents($file, $code);
        return [$dir, $file];
    }

    /** Pull the AST node a fixture spans, by line + kind (mirrors the gate). */
    private function s50NodeAt(string $code, int $line, string $kind): Node
    {
        $node = (new NodeFinder())->findFirst(
            (new AstParser())->parseCode($code) ?? [],
            static fn (Node $n): bool => $n->getStartLine() === $line && $n->getEndLine() === $line
                && self::s50KindOf($n) === $kind,
        );
        $this->assertInstanceOf(Node::class, $node, "fixture: no {$kind} node on line {$line}");
        return $node;
    }

    private static function s50KindOf(Node $n): string
    {
        return match (true) {
            $n instanceof Node\Stmt\Function_ => 'function',
            $n instanceof Node\Stmt\ClassMethod => 'method',
            $n instanceof Node\Stmt\If_ => 'if',
            $n instanceof Node\Stmt\Foreach_ => 'foreach',
            default => '?',
        };
    }

    /**
     * Patch for a member bound to a REAL file; loadAst: false leaves the
     * AST unloaded, forcing verification through the confined store re-parse.
     */
    private function s50PatchForFile(string $file, int $start, int $end, string $kind, string $root, bool $loadAst = false): string
    {
        $block = new Block(
            file: $file, range: new LineRange($start, $end), kind: $kind,
            namespace: null, class: null, name: null, ast: $this->s50Dummy(),
        );
        if ($loadAst) {
            $block->ast = $this->s50NodeAt((string) file_get_contents($file), $start, $kind);
        } else {
            $block->ast = null;
        }
        $cluster = new Cluster('S50', [$block], 1.0, false);
        return (new RefactorPatchReporter())->buildPatch($cluster, null, new SourceTextStore([$root]));
    }

    private function s50Block(string $file, int $start, int $end, string $kind): Block
    {
        // The constructor takes a Node; the public-mutable property is then
        // nulled — the state BlockAstLoader leaves members in, forcing the
        // output-008 verification through the confined store.
        $block = new Block(
            file: $file, range: new LineRange($start, $end), kind: $kind,
            namespace: null, class: null, name: null, ast: $this->s50Dummy(),
        );
        $block->ast = null;
        return $block;
    }

    private function s50Dummy(): Node
    {
        $stmts = (new AstParser())->parseCode('<?php $x;');
        return $stmts[0];
    }

    // ── output-013: content-keyed stmts cache + one-traversal member verdicts ─

    public function testLocatedNodeLaneParsesOncePerFileVersionNotPerMember(): void
    {
        // k=3 members confined to ONE file, every AST unloaded (shell-S49's
        // production state) — the lane the finding named. The old posture
        // paid an implode+full-source byte compare per member plus a
        // whole-tree NodeFinder walk per member; the parse itself stays ONE
        // per content version, and the parseComputations() counter is the
        // pin that says so (acceptance: parses == fingerprint changes,
        // never member count).
        [$dir, $file] = $this->s50Write('o13-multi.php',
            "<?php\nfunction a1(\$x) { return \$x + 1; }\nfunction b2(\$y) { return \$y + 2; }\nfunction c3(\$z) { return \$z + 3; }\n");
        try {
            $members = [
                $this->s50Block($file, 2, 2, 'function'),
                $this->s50Block($file, 3, 3, 'function'),
                $this->s50Block($file, 4, 4, 'function'),
            ];
            $cluster = new Cluster('O13A', $members, 1.0, false);
            $store   = new SourceTextStore([$dir]);
            $r       = new RefactorPatchReporter();
            $patch   = $r->buildPatch($cluster, null, $store);

            $this->assertStringContainsString('# members: 3', $patch);
            $this->assertSame(1, $r->parseComputations());

            // A second cluster over the same generation rides the pointer
            // hit: still ONE parse for the file version.
            $second = new Cluster('O13B', [$this->s50Block($file, 2, 2, 'function')], 1.0, false);
            $r->buildPatch($second, null, $store);
            $this->assertSame(1, $r->parseComputations());
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testLocatedNodeLaneReparsesExactlyOnContentChangeAndKeepsByteIdenticalReServesCheap(): void
    {
        // Two generations of one path (invalidation: the verdict must reflect
        // the NEW bytes), then a same-bytes re-serve through a fresh store
        // (regression pin for a naive identity-only cache: re-read of
        // unchanged bytes must NOT re-parse — the byte-equality fallback arm
        // re-binds the version token instead).
        [$dir, $file] = $this->s50Write('o13-generations.php',
            "<?php\nfunction a1(\$x) { return \$x + 1; }\n");
        try {
            $r = new RefactorPatchReporter();

            $gen1 = new Cluster('O13G1', [$this->s50Block($file, 2, 2, 'function')], 1.0, false);
            $patch1 = $r->buildPatch($gen1, null, new SourceTextStore([$dir]));
            $this->assertStringNotContainsString('MANUAL REVIEW', $patch1);
            $this->assertSame(1, $r->parseComputations());

            file_put_contents($file,
                "<?php\nfunction a1(\$x) { return \$this->dep(\$x); }\n");
            $gen2 = new Cluster('O13G2', [$this->s50Block($file, 2, 2, 'function')], 1.0, false);
            $patch2 = $r->buildPatch($gen2, null, new SourceTextStore([$dir]));
            $this->assertStringContainsString('MANUAL REVIEW REQUIRED', $patch2);
            $this->assertStringContainsString('member uses $this', $patch2);
            $this->assertSame(2, $r->parseComputations(), 'changed bytes must pay exactly one re-parse');

            // Same bytes again through a fresh store (fresh mint, no stat
            // memo): the imploded-string fallback keeps the parsed tree —
            // the count stays at 2.
            $gen3 = new Cluster('O13G3', [$this->s50Block($file, 2, 2, 'function')], 1.0, false);
            $patch3 = $r->buildPatch($gen3, null, new SourceTextStore([$dir]));
            $this->assertStringContainsString('member uses $this', $patch3);
            $this->assertSame(2, $r->parseComputations(), 'unchanged bytes must never re-parse');
        } finally {
            $this->rrmdir($dir);
        }
    }

    public function testCandidateIndexAnswersSameSpanNodesInWalkOrder(): void
    {
        // The span bucket holds two kind-'if' nodes (outer statement and
        // nested inner) spanning the SAME lines; the old per-member findFirst
        // returned the OUTER node — the first match of the pre-order walk.
        // The index keeps NodeFinder visit order in the bucket, so the
        // located node is the outer if and its $this use refuses the cluster;
        // an order-losing index would locate the clean inner if and wave it
        // through.
        [$dir, $file] = $this->s50Write('o13-order.php',
            "<?php\nif (\$a) { \$t = \$this->m(); if (\$b) { echo 1; } }\n");
        try {
            $cluster = new Cluster('O13O', [$this->s50Block($file, 2, 2, 'if')], 1.0, false);
            $patch   = (new RefactorPatchReporter())->buildPatch($cluster, null, new SourceTextStore([$dir]));
            $this->assertStringContainsString('MANUAL REVIEW REQUIRED', $patch);
            $this->assertStringContainsString('member uses $this', $patch);
        } finally {
            $this->rrmdir($dir);
        }
    }
}
