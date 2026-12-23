<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Reporting\DiffReporter;
use Phpdup\Reporting\EvidencePackBuilder;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\Slug;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Util\PathCanonical;
use Phpdup\Util\TextTruncator;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;

/**
 * Item 8.1 e2e: the `--evidence-packs DIR` sink on a real pipeline run —
 * packs land ranked and decodable, the OFF posture is byte-silent, and the
 * surface never grows the report JSON (schema rides unchanged).
 *
 * php-dup-finder-output-031 legs (appended): the pack diff lane bounds the
 * Differ, not the output — cap-before-Differ windowing on maximal members
 * (always disclosed via `truncated: true` plus the window note, with the
 * differBuilds/diffWindowSlices/diffComputations/diffMaxInputLines counters
 * as the spy surface per the JsonReporter output-S41 precedent), and the
 * shared header-free Differ proven byte-identical to the old per-member
 * baked-header construction on every sub-window pack. Byte-preservation of
 * the untouched lane is carried by the pre-existing pins in
 * EvidencePackBuilderTest (small corpora never reach the window).
 */
final class EvidencePackSinkTest extends TestCase
{
    /** Mirror of EvidencePackBuilder::DIFF_WINDOW_LINES (private const). */
    private const WINDOW = 240;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string)sys_get_temp_dir() . '/phpdup-pack-e2e-' . uniqid('', true);
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse(glob($this->tmp . '/{,*/}*', GLOB_BRACE) ?: []) as $f) {
            if (is_dir($f)) {
                @rmdir($f);
            } else {
                @unlink($f);
            }
        }
        @rmdir($this->tmp);
    }

    public function testSinkLandsRankedDecodablePacks(): void
    {
        $repo = dirname(__DIR__, 2);
        $out  = $this->tmp . '/packs';
        mkdir($out, 0o775, true);
        // Reviewer 8.1.r1 M-1 (sink leg): a stale owned name from a prior
        // generation, and a foreign name the sweep must never touch.
        file_put_contents($out . '/999-F0000000000000000.pack.json', '{"stale":true}');
        file_put_contents($out . '/keep.txt', 'foreign');
        $cmd  = sprintf(
            '%s %s analyze %s --evidence-packs %s --min-impact 0 --workers 1 --no-cache 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($repo . '/bin/phpdup'),
            escapeshellarg($repo . '/tests/Fixtures/micro-fixture'),
            escapeshellarg($out),
        );
        exec($cmd, $lines, $rc);
        $this->assertSame(0, $rc, 'pack run failed:\n' . implode("\n", array_slice($lines, -8)));

        $stdout = implode("\n", $lines);
        $this->assertStringContainsString('evidence packs → ' . $out . '/', $stdout);

        $files = glob($out . '/*.pack.json') ?: [];
        $this->assertNotEmpty($files, 'micro-fixture must emit at least one pack (vacuity crux)');
        $this->assertFileDoesNotExist($out . '/999-F0000000000000000.pack.json', 'stale generation swept at the sink');
        $this->assertFileExists($out . '/keep.txt', 'the sweep is owned-names-only');

        exec($cmd, $lines2, $rc2); // second run into the same dir
        $this->assertSame(0, $rc2);
        $this->assertCount(count($files), glob($out . '/*.pack.json') ?: [], 'one generation per dir across runs');

        $rank0 = null;
        foreach ($files as $path) {
            $doc = json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('evidence_pack', $doc['schema']);
            $this->assertSame('1', $doc['pack_version']);
            $this->assertMatchesRegularExpression('/^\d{3}-F[0-9a-f]{16}\.pack\.json$/', basename($path));
            $this->assertGreaterThan(0, count($doc['members']));
            $this->assertSame((int)substr(basename($path), 0, 3), $doc['rank'], 'file rank prefix mirrors the document rank');
            $rank0 ??= (int)$doc['rank'];
        }
        $this->assertSame(1, $rank0, 'the best finding earns rank 1');

        // At least one pack carries the full generalized-template view —
        // the pipeline actually ran AntiUnifier end to end into this sink.
        $templateSeen = false;
        $diffSeen     = false;
        foreach ($files as $path) {
            $doc = json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (($doc['template']['available'] ?? false) === true) {
                $templateSeen = true;
                $this->assertIsString($doc['template']['text']);
                foreach ($doc['member_diffs'] as $d) {
                    if (is_string($d['diff'] ?? null)) {
                        $diffSeen = true;
                    }
                }
            }
        }
        $this->assertTrue($templateSeen, 'micro-fixture pairs unify into templates — a pack must show one');
        $this->assertTrue($diffSeen, 'at least one member must differ from its template text');
    }

    public function testOffPostureStaysSilentAndSchemaUnchanged(): void
    {
        $repo = dirname(__DIR__, 2);
        $cmd  = sprintf(
            '%s %s analyze %s --min-impact 0 --workers 1 --no-cache 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($repo . '/bin/phpdup'),
            escapeshellarg($repo . '/tests/Fixtures/micro-fixture'),
        );
        exec($cmd, $lines, $rc);
        $this->assertSame(0, $rc);
        $stdout = implode("\n", $lines);
        $this->assertStringNotContainsString('evidence packs', $stdout, 'the sink is opt-in — OFF is silent');

        // And the report JSON carries no new key: the pack surface is a
        // standalone file artifact (§84 "prefer file output over JSON growth").
        $json = $this->tmp . '/report.json';
        exec($cmd . ' --json ' . escapeshellarg($json) . ' > /dev/null 2>&1');
        $payload = json_decode((string)file_get_contents($json), true, flags: JSON_THROW_ON_ERROR);
        foreach ($payload['clusters'] as $cluster) {
            $this->assertArrayNotHasKey('evidence_pack', $cluster);
        }
    }

    // ── php-dup-finder-output-031: the bounded member-diff lane ─────────────

    public function testSubWindowPackDiffBytesAreIdenticalToTheBakedHeaderDiffer(): void
    {
        [$report, $cluster] = $this->pairFixture(
            $this->functionFile('legacy0.php', 40, changeAt: 10),
            $this->functionFile('legacy1.php', 40, changeAt: 10, marker: 'CHANGED'),
        );

        $builder = new EvidencePackBuilder($this->quietStore());
        $doc     = $this->firstDoc($builder, $report);

        $this->assertStringNotContainsString('pack diff window', (string)$doc['member_diffs'][0]['diff'], 'sub-window members never touch the window arm');
        $this->assertSame(0, $builder->diffWindowSlices());
        $this->assertSame(1, $builder->differBuilds());

        // The pre-change artifact recomputed at face value: a Differ with
        // the per-member header baked into its builder, capped through the
        // same venue. The shared header-free instance plus the manual
        // prepend must answer EXACTLY these bytes.
        $templateText = (string)$doc['template']['text'];
        $member       = $cluster->members[0];
        $source       = DiffReporter::sourceOf($member, $this->quietStore());
        $this->assertIsString($source, 'the fetchable side still rides its real bytes');
        $header   = '--- a/' . Slug::safe($cluster->id) . '.template' . "\n"
            . '+++ b/' . PathCanonical::diffOperand($member->file) . "\n";
        $legacy   = (new Differ(new UnifiedDiffOutputBuilder($header, false)))->diff($templateText, $source);
        [$expected, $truncated] = TextTruncator::capWithMarker($legacy, 120, 6000);
        if ($truncated) {
            $expected .= "\n";
        }
        $this->assertSame($expected, $doc['member_diffs'][0]['diff'], 'arm 1 is a pure construction move: byte-identical on every sub-window pack');
    }

    public function testMaximalMembersAreWindowedBeforeTheDifferAndDiscloseIt(): void
    {
        // 3000-line members with real divergence at body line ~100 — inside
        // the window, so the hunk still shows, but the Differ may only ever
        // see the first WINDOW lines of each side (the counter below is the
        // peak-boundedness proof: bounded input ⇒ bounded LCS matrix and a
        // bounded diff transient, exactly what the caps then trim from).
        [$report] = $this->pairFixture(
            $this->functionFile('big0.php', 3000, changeAt: 100),
            $this->functionFile('big1.php', 3000, changeAt: 100, marker: 'CHANGED'),
        );

        $builder = new EvidencePackBuilder($this->quietStore());
        $doc     = $this->firstDoc($builder, $report);

        $this->assertTrue($doc['template']['available'], 'the fixture must reach the diff lane');
        $this->assertCount(2, $doc['member_diffs']);
        foreach ($doc['member_diffs'] as $i => $d) {
            $this->assertSame(['member', 'diff', 'truncated'], array_keys($d), "diff row {$i} shape untouched — no new keys");
            $this->assertTrue($d['truncated'], 'a window slice always discloses itself, never a silently narrowed comparison');
            $this->assertStringStartsWith("--- a/PAIR.template\n+++ b", (string)$d['diff']);
            $this->assertStringContainsString('@@', (string)$d['diff'], 'the in-window hunk still shows');
            $this->assertStringContainsString('pack diff window', (string)$d['diff']);
            $this->assertStringContainsString('first ' . self::WINDOW . ' of ', (string)$d['diff']);
            $this->assertStringContainsString('were diffed.', (string)$d['diff']);
            $this->assertLessThanOrEqual(7200, strlen((string)$d['diff']), 'bounded blob: cap budget plus at most marker and note lines');
            $this->assertLessThanOrEqual(140, substr_count((string)$d['diff'], "\n"), 'line budget bounded by the cap, not by the member');
        }

        $this->assertSame(1, $builder->differBuilds(), 'two maximal members, exactly one Differ instance');
        $this->assertSame(2, $builder->diffWindowSlices(), 'both members straddle the window');
        $this->assertSame(2, $builder->diffComputations(), 'printer-normalized template vs raw source never answers window-equal');
        $this->assertLessThanOrEqual(self::WINDOW, $builder->diffMaxInputLines(), 'the Differ must never receive a full 3003-line member');
    }

    // ── output-031 fixtures (the JsonReporterWindowTest venue) ──────────────

    /**
     * @return array{0: Report, 1: Cluster}
     */
    private function pairFixture(string $file0, string $file1): array
    {
        $blocks = [];
        foreach ([$file0, $file1] as $i => $file) {
            $block     = $this->extract($file)[0];
            $block->id = "BLK{$i}";
            $blocks[]  = $block;
        }
        $cluster        = new Cluster('PAIR', $blocks, 0.9, false);
        $cluster->pairs = [[
            'blockA' => 'BLK0', 'blockB' => 'BLK1', 'matchTier' => 'jaccard', 'matchScore' => 0.9,
        ]];
        (new AntiUnifier())->unify($cluster);

        $config = new Config(paths: [$this->tmp], exclude: [], maxHoleCoverage: 1.0);
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: $config,
        );
        return [$report, $cluster];
    }

    /**
     * A real PHP function with exactly $lines body lines; every line is
     * unique per index so the LCS cannot alias rows. One body line flips to
     * $marker at $changeAt (JsonReporterWindowTest venue).
     */
    private function functionFile(string $name, int $lines, int $changeAt, string $marker = 'BASE'): string
    {
        $body  = "<?php\nfunction big(\$s) {\n";
        for ($i = 0; $i < $lines; $i++) {
            $tag   = $i === $changeAt ? $marker : 'BASE';
            $body .= "    if (\$s === {$i}) { act('{$tag}_{$i}'); }\n";
        }
        $body .= "}\n";
        $file = $this->tmp . '/' . $name;
        file_put_contents($file, $body);
        return $file;
    }

    /** @return list<Block> */
    private function extract(string $file): array
    {
        $stmts     = (new AstParser())->parseCode((string)file_get_contents($file));
        // Synthetic-corpus extraction: the production 800-node maxSize
        // would fold these multi-thousand-line functions away (their inner
        // single-line ifs are what [0] would return). The windowing legs
        // under test are extraction-budget-neutral.
        $extracted = (new BlockExtractor(minSize: 1, maxSize: 1000000))->extract($file, $stmts);
        $this->assertNotEmpty($extracted, "no block extracted from {$file}");
        $this->assertSame(
            \PhpParser\Node\Stmt\Function_::class,
            $extracted[0]->ast::class,
            'fixture must extract the WHOLE function as [0] or the window arms are vacuous',
        );
        return $extracted;
    }

    private function quietStore(): SourceTextStore
    {
        return new SourceTextStore([$this->tmp], warnOnSkip: false);
    }

    /** @return array<string,mixed> */
    private function firstDoc(EvidencePackBuilder $builder, Report $report): array
    {
        $files = $builder->build($report);
        $this->assertNotEmpty($files);
        $doc = json_decode((string)reset($files), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($doc);
        return $doc;
    }
}
