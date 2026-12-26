<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use Phpdup\Architecture\Finding;
use Phpdup\Census\CallSequenceCensus;
use Phpdup\Census\HelperCopy;
use Phpdup\Census\LiteralCensus;
use Phpdup\Census\SubtreeCensus;
use Phpdup\Clustering\Cluster;
use Phpdup\Cli\Config;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Git\ClusterHistory;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Reporting\AuditMdReporter;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Util\LineRange;
use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\TestCase;

/**
 * Item 6.1 unit pins for the markdown audit reporter. Synthetic Reports
 * only (AGENTS.md reporter recipe: never run the pipeline here): the doc
 * must carry the letter's nine sections, the §2.2 four-part entries, honest
 * Pending postures for every unarmed producer, and refuse to forge — a
 * control-byte path stops the sink before any byte lands.
 */
final class AuditMdReporterTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string) sys_get_temp_dir() . '/phpdup-auditmd-' . uniqid('', true);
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

    // ----------------------------------------------------------------
    // structure and doc-letter headings
    // ----------------------------------------------------------------

    public function testNineDocLetterHeadingsAlwaysPresent(): void
    {
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([]));
        foreach ([
            '## Scope and method',
            '## Summary',
            '## Top findings',
            '## Mirrored directories and files',
            '## Skeleton families',
            '## Fragments and idioms with adoption counts',
            '## Literal census',
            '## Divergence register',
            '## Accepted divergences',
        ] as $heading) {
            $this->assertStringContainsString($heading . "\n", $md, 'doc-letter section heading missing: ' . $heading);
        }
        $this->assertStringContainsString('doc-schema: phpdup-audit-md v1', $md);
        $this->assertStringContainsString('phpdup audit --audit', $md, 'the 8.2 cross-reference must be honest about where LLM verdicts live');
    }

    public function testUnarmedProducersRenderHonestPendingPostures(): void
    {
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$this->bareCluster('C1', 2)]));
        $this->assertStringContainsString('Pending — corpus rollups unarmed', $md);
        $this->assertStringContainsString('Pending — idiom mining unarmed', $md);
        $this->assertStringContainsString('Pending — literal census unarmed', $md);
        $this->assertStringContainsString('Pending — history sidecar unarmed', $md);
        $this->assertStringContainsString('Pending — call-sequence census unarmed', $md);
        $this->assertStringContainsString('Pending — scope labels unarmed', $md);
        $this->assertStringContainsString('_No declarations', $md);
        $this->assertStringContainsString('_None — no baseline acceptances', $md);
        $this->assertStringNotContainsString('adoption ledger: Pending for this document', $md,
            'the adoption ledger posture line belongs only next to an ARMED idiom census');
    }

    // ----------------------------------------------------------------
    // top-N table + four-part §2.2 entries
    // ----------------------------------------------------------------

    public function testTopNTableAndFourPartEntries(): void
    {
        $pair = $this->pairCluster();
        $pair->impact = 30;
        $pair->safety = 0.62;
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$pair]));

        $this->assertStringContainsString('| # | finding | kind | instances | lines | risk | proposed SSOT |', $md);
        $this->assertStringContainsString('| 1 | F', $md, 'ranked table row with the durable finding key');
        $this->assertStringContainsString('| 30 |', $md, 'impact IS the lines column (owner ruling)');
        $this->assertStringContainsString('Low · safety 0.62', $md, 'risk cell: Severity::forImpact(30) = Low band + safety');

        $this->assertStringContainsString('- **Locations**:', $md);
        $this->assertStringContainsString('- **Evidence**:', $md);
        $this->assertStringContainsString('- **Proposal**:', $md);
        $this->assertStringContainsString('- **Risk / divergence**:', $md);
        $this->assertStringContainsString('```php', $md, 'template/anchor excerpts fence as php');
        $this->assertStringContainsString('sites in 2 files', $md, 'pairCluster spans two planted files');
        $this->assertMatchesRegularExpression('/p1\.php: 2-\d+; .*p2\.php: 2-\d+/', $md,
            'Locations render real line RANGES, not bare starts (§2.2, r1 n-2)');
    }

    public function testEvidenceShowsVaryingHoles(): void
    {
        $pair = $this->pairCluster(); // AntiUnifier ran: real holes
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$pair]));
        $this->assertStringContainsString('generalized template', $md);
        $this->assertMatchesRegularExpression('/what varies|all single-valued/', $md,
            'the Evidence part must state what varies across members (improve_logic §2.2)');
    }

    public function testProposalPlacementWithoutProbe(): void
    {
        // Un-armed static adoption probe (unit context is always un-armed):
        // no canonical key, so the doc says HOST + anchor, never a fake SSOT.
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$this->pairCluster()]));
        $this->assertStringContainsString('host at', $md);
        $this->assertStringContainsString('is the starting point', $md);
        $this->assertStringNotContainsString('SSOT already exists outside', $md);
    }

    public function testRiskCellNamesDriftAndOutliers(): void
    {
        $cl = $this->bareCluster('C1', 3);
        $cl->impact = 120;
        $cl->outlierMemberIds = [2];
        $cl->architecturalFindings = [new Finding('DriftAnalyzer', 'drift-guard-shape', 'guard differs', 'warning')];
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$cl]));
        $this->assertStringContainsString('High risk', $md, 'Severity::forImpact(120) = High');
        $this->assertStringContainsString('drift: drift-guard-shape (warning)', $md);
        $this->assertStringContainsString('1 outlier member', $md, 'CountPhrase: singular exactly at one');
    }

    // ----------------------------------------------------------------
    // rollups (2.2)
    // ----------------------------------------------------------------

    public function testMirroredSectionTablesFromRollups(): void
    {
        $report = $this->report([], rollups: [
            'totals' => ['files' => 9, 'twin_file_pairs' => 2, 'mirrored_directories' => 1,
                'declarations' => 30, 'distinct_calls' => 7],
            'top_files' => [
                ['id' => 'a', 'root' => $this->tmp, 'path' => 'lib/Alpha.php', 'blocks' => 12,
                    'comparable_lines' => 300, 'file_lines' => 410, 'declarations' => [],
                    'distinct_declarations' => 4, 'expressions' => 55, 'call_sites' => 3,
                    'distinct_calls' => 2, 'sql_refs' => 0, 'distinct_sql_tables' => 0],
            ],
            'files_truncated' => 3,
            'twin_pairs' => [
                ['a_root' => $this->tmp, 'a_path' => 'lib1/A.php', 'b_root' => $this->tmp,
                    'b_path' => 'lib2/A.php', 'a_to_b' => 10, 'b_to_a' => 8, 'seed_best' => 10,
                    'coverage' => 0.9, 'linked_cluster_ids' => ['abc123def4567890aaaa'], 'seed_direct' => true],
            ],
            'pairs_truncated' => 1,
            'mirrored_directories' => [
                ['dir_a' => 'lib1', 'dir_b' => 'lib2', 'file_pairs' => 4, 'coverage' => 0.83],
            ],
            'dirs_truncated' => 0,
            'declared_only_pairs' => [
                ['a_root' => $this->tmp, 'a_path' => 'x/A.php', 'b_root' => $this->tmp,
                    'b_path' => 'y/A.php', 'shared' => 5],
            ],
            'declared_only_truncated' => 0,
        ]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);
        $this->assertStringContainsString('lib1 ↔ lib2', $md);
        $this->assertStringContainsString('| 4 | 83% |', $md, 'coverage float renders as percent');
        $this->assertStringContainsString('lib1/A.php ↔ lib2/A.php', $md);
        $this->assertStringContainsString('abc123def4567890', $md, 'linked cluster ids cross-ref');
    }

    public function testMirroredTruncationOnlyWhenPositive(): void
    {
        $report = $this->report([], rollups: [
            'totals' => [], 'top_files' => [], 'files_truncated' => 0, 'twin_pairs' => [],
            'pairs_truncated' => 0, 'mirrored_directories' => [
                ['dir_a' => 'd1', 'dir_b' => 'd2', 'file_pairs' => 2, 'coverage' => 0.5],
            ], 'dirs_truncated' => 2, 'declared_only_pairs' => [], 'declared_only_truncated' => 0,
        ]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);
        $this->assertStringContainsString('_Dirs truncated: 2 more mirrored pairs not shown._', $md);
        $this->assertStringNotContainsString('Twin rows truncated: 0', $md);
        $this->assertStringContainsString('No twin file pairs at the rollup bar.', $md);
    }

    // ----------------------------------------------------------------
    // themes + scope ladder in Summary
    // ----------------------------------------------------------------

    public function testSummaryScopeLadderAndThemes(): void
    {
        $report = $this->report([$this->bareCluster('C1', 2)],
            scopeCounts: ['intra-file' => 1, 'cross-package' => 4],
            themes: ['basis' => ['call_census' => true],
                'totals' => ['clusters' => 5, 'themed_clusters' => 3, 'themeless_clusters' => 2, 'themes' => 2],
                'themes' => [], 'themes_truncated' => 0]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);
        $this->assertStringContainsString('intra-file 1 · cross-package 4', $md);
        $this->assertStringContainsString('themes: 2 named, 3 of 5 clusters themed (2 themeless)', $md);
    }

    // ----------------------------------------------------------------
    // skeleton families (2.3)
    // ----------------------------------------------------------------

    public function testSkeletonFamiliesRenderFourPart(): void
    {
        $a = $this->bareBlock('A.php', 'class', 'Alpha');
        $a->structuralHash = 'sh1';
        $a->shapeMethods = ['go' => ['s' => 'm1', 'd' => 'm1']];
        $b = $this->bareBlock('B.php', 'class', 'Bravo');
        $b->structuralHash = 'sh1';
        $b->shapeMethods = ['go' => ['s' => 'm1', 'd' => 'm1']];
        $cl = new Cluster('CLS', [$a, $b], 1.0, true);
        $cl->impact = 40;
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$cl]));
        $this->assertStringContainsString('skeleton classes (identical structural shape)', $md);
        $this->assertStringContainsString('go [identical-in-all, 2 members]', $md);
        $this->assertStringContainsString('- **Proposal**: candidates: Alpha, Bravo', $md);
    }

    public function testNoSkeletonsHonestLine(): void
    {
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$this->bareCluster('C1', 2)]));
        $this->assertStringContainsString('_No cluster carries two or more class-kind members', $md);
    }

    public function testSkeletonFamilyAtTheDetailBoundaryIsDisclosedNotOrphaned(): void
    {
        // output-023: a family at exactly the TOP_DETAIL rank used to fire
        // the existence flag, break before rendering, and suppress the
        // "none" footer — leaving the heading alone. The boundary now rides
        // the truncation disclosure instead.
        $clusters = [];
        for ($i = 0; $i < 25; $i++) {
            $clusters[] = $this->bareCluster('P' . $i, 2);
        }
        $clusters[] = $this->classFamilyCluster('FAM');
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report($clusters));

        $this->assertStringContainsString(
            "## Skeleton families\n\n_Skeleton families truncated at cluster rank 25; 1 further family cluster exists",
            $md,
            'the boundary family must produce a disclosure row directly under the heading, never an orphaned heading'
        );
        $this->assertStringNotContainsString('skeleton classes', $md, 'the beyond-cap family contributes no detail row');
        $this->assertStringNotContainsString('_No cluster carries two or more class-kind members', $md,
            'the honest "none" footer would be a lie here — a family exists');
    }

    public function testSkeletonFamiliesStraddlingTheDetailCapDiscloseTheSkippedCount(): void
    {
        $clusters = [$this->classFamilyCluster('LOW')];
        for ($i = 0; $i < 24; $i++) {
            $clusters[] = $this->bareCluster('P' . $i, 2);
        }
        $clusters[] = $this->classFamilyCluster('HIGH1');
        $clusters[] = $this->classFamilyCluster('HIGH2');
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report($clusters));

        $this->assertSame(1, substr_count($md, 'skeleton classes'),
            'exactly the below-cap family renders its four-part block');
        $this->assertStringContainsString('truncated at cluster rank 25; 2 further family clusters exist', $md);
    }

    public function testUnparseableAcceptedAtIsLabelledNeverTheFabricatedEpoch(): void
    {
        // Adjacent fold (output-023): strtotime false used to collapse onto
        // gmdate(0) — a fabricated 1970-01-01. The broken value now reads
        // honestly as what it is.
        $report = $this->report([], baselineAppendix: [
            ['finding_id' => 'Fcccc', 'status' => 'accepted', 'source' => 'registry',
                'resurfaced' => false, 'accepted_at' => 'not-a-date'],
        ]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);

        $this->assertStringContainsString('| Fcccc | accepted | registry | unparseable accepted\\_at: not-a-date |', $md,
            'the broken stamp reads honestly — with the E-37 venue now escaping the underscore byte (renders identically)');
        $this->assertStringNotContainsString('1970-01-01', $md, 'the epoch must never stand in for a broken stamp');
    }

    // ----------------------------------------------------------------
    // idioms / adoption / calls
    // ----------------------------------------------------------------

    public function testIdiomAdoptionJoinAndCallProtocols(): void
    {
        $census = new SubtreeCensus();
        $h1 = hash('sha256', 'exact-a');
        $h2 = hash('sha256', 'abstract-a');
        $census->recordFile($this->tmp . '/p/A.php', ['sites' => [[$h1, $h2, 6, 'If_', 2, [10]]], 'edges' => []]);
        $census->recordFile($this->tmp . '/p/B.php', ['sites' => [[$h1, $h2, 6, 'If_', 1, [7]]], 'edges' => []]);

        $helper = new HelperCopy(
            helperLabel: 'Env::bool', defFile: $this->tmp . '/lib/Env.php', defStart: 12, defEnd: 20,
            helperKind: 'method', defStatements: 3, patternExact: $h1, patternAbstract: $h2,
            nodes: 6, rootType: 'If_', sitesTotal: 7, defSites: 1, inlineSites: 6,
            inlineFiles: [$this->tmp . '/p/A.php' => 4, $this->tmp . '/p/B.php' => 2],
            copyLocations: [], callers: 6
        );

        $calls = new CallSequenceCensus();
        $calls->recordFile($this->tmp . '/p/A.php', [[
            'names' => ['strlen', 'trim'], 'lines' => [3, 5], 'args' => [["'a'"], ['"$s"']],
        ]]);
        $calls->recordFile($this->tmp . '/p/B.php', [[
            'names' => ['strlen', 'trim'], 'lines' => [2, 4], 'args' => [["'b'"], ['"$s"']],
        ]]);

        $report = $this->report([], idiomCensus: $census, callSequences: $calls);
        $md = (new AuditMdReporter($this->quietStore(), [$helper]))->build($report);

        $this->assertStringContainsString(substr($h2, 0, 12), $md, 'idiom row keyed by abstract hash');
        $this->assertStringContainsString('Env::bool @ Env.php:12 — 6 inline copies remain', $md,
            'the adoption join lands in the adoption column');
        $this->assertStringContainsString('| idiom (abstract hash) | root | nodes | sites | files | adoption |', $md,
            'the join table header carries no plan citation');
        $this->assertStringNotContainsString('adoption (3.2)', $md);
        $this->assertStringContainsString('Call protocols: 1 shown of 2 window sites total.', $md,
            'the call row label and count noun render without citations, CountPhrase-agreed');
        $this->assertStringNotContainsString('1 window sites', $md);
        $this->assertStringContainsString('| Env::bool |', $md);
        $this->assertStringContainsString('strlen → trim', $md);
        $this->assertStringContainsString("↳ arg 1 of `strlen` diverges", $md, 'per-slot argDiff foot-note');
        $this->assertStringNotContainsString('Pending — idiom mining unarmed', $md);
    }

    public function testUnadoptedIdiomColumn(): void
    {
        $census = new SubtreeCensus();
        $h1 = hash('sha256', 'e1');
        $h2 = hash('sha256', 'a1');
        $census->recordFile($this->tmp . '/A.php', ['sites' => [[$h1, $h2, 3, 'For_', 1, [2]]], 'edges' => []]);
        $census->recordFile($this->tmp . '/B.php', ['sites' => [[$h1, $h2, 3, 'For_', 1, [9]]], 'edges' => []]);
        $report = $this->report([], idiomCensus: $census);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);
        $this->assertStringContainsString('not adopted', $md);
        $this->assertStringContainsString('Pending for this document', $md,
            'armless adoption ledger says so separately from the join');
    }

    // ----------------------------------------------------------------
    // literal census (3.3)
    // ----------------------------------------------------------------

    public function testLiteralCensusBucketsRowsFamilies(): void
    {
        $lit = new LiteralCensus();
        $lh = hash('sha256', "'pay'");
        $lit->recordFile($this->tmp . '/A.php', [['string', $lh, "'pay'", 'arg', 2, [4, 9], 5]]);
        $lit->recordFile($this->tmp . '/B.php', [['string', $lh, "'pay'", '', 1, [6], 5]]);
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([], literalCensus: $lit));
        $this->assertStringContainsString('| string | 1 | 3 |', $md, 'bucket totals: one entry, three sites');
        $this->assertStringContainsString("`'pay'`", $md, 'sample renders as inline code');
        $this->assertStringContainsString('non-const ×1, arg ×2', $md);
        $this->assertStringContainsString('verbatim', $md, 'the source-equivalent honesty line');
    }

    public function testLiteralSampleCannotForgeOutItsFence(): void
    {
        $lit = new LiteralCensus();
        $lh = hash('sha256', 'forging');
        $lit->recordFile($this->tmp . '/A.php', [['string', $lh, '``x``', 'arg', 2, [1], 5]]);
        $lit->recordFile($this->tmp . '/B.php', [['string', $lh, '``x``', 'arg', 1, [1], 5]]);
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([], literalCensus: $lit));
        $this->assertStringContainsString('``` ``x`` ```', $md, 'backtick run fences one longer');
    }

    // ----------------------------------------------------------------
    // divergence register (4.1-4.3) + accepted (4.4)
    // ----------------------------------------------------------------

    public function testDivergenceRegisterSections(): void
    {
        $cl = $this->bareCluster('C1', 2);
        $cl->impact = 25;
        $cl->architecturalFindings = [
            new Finding('DriftAnalyzer', 'drift-guard-shape', 'guard differs', 'warning', 'align or split'),
            new Finding('OtherAnalyzer', 'srp-smell', 'not drift, must not appear in 4.1 table', 'note'),
        ];
        $history = new ClusterHistory(
            rows: [[
                'cluster' => 'C1', 'verdict' => 'co-evolving', 'reason' => 'both files touched together',
                'members' => [['file' => 'A.php', 'last_sha' => 'dead', 'last_date' => '2026-03-01', 'lone' => null]],
                'co_change' => [],
            ]],
            windowMonths: 12, omitted: 3, notes: ['window skipped 2 files']
        );
        $report = $this->report([$cl], clusterHistory: $history, declaredTwins: [[
            'kind' => 'claim', 'keyword' => '@phpdup-twin', 'reference' => 'Foo::bar',
            'file' => $this->tmp . '/A.php', 'line' => 7, 'verdict' => 'unresolved',
        ]]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);

        $this->assertStringContainsString('### Clone drift', $md);
        $this->assertStringContainsString('guard differs — align or split', $md);
        $this->assertStringNotContainsString('srp-smell', $md, 'non-drift findings stay out of the register');
        $this->assertStringContainsString('co-evolving', $md);
        $this->assertStringContainsString('3 rows omitted beyond the sidecar cap', $md);
        $this->assertStringContainsString('- note: window skipped 2 files', $md);
        $this->assertStringContainsString('| claim | @phpdup-twin | `Foo::bar` |', $md);
    }

    public function testAcceptedDivergencesTable(): void
    {
        $report = $this->report([], baselineAppendix: [
            ['finding_id' => 'Faaaa', 'status' => 'accepted', 'source' => 'registry',
                'resurfaced' => false, 'git_sha' => str_repeat('a', 40), 'accepted_at' => '2026-01-02T03:04:05+00:00'],
            ['finding_id' => 'Fbbbb', 'status' => 'unresolved', 'source' => 'directive',
                'resurfaced' => true, 'note' => 'intentional fork'],
        ]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);
        $this->assertStringContainsString('| Faaaa | accepted | registry | accepted at aaaaaaaaaa; 2026-01-02 |', $md);
        $this->assertStringContainsString('intentional fork; RESURFACED', $md);
    }

    // ----------------------------------------------------------------
    // stream-safety, purity, sinks
    // ----------------------------------------------------------------

    public function testMemberControlBytePathRefusesBeforeAnythingLands(): void
    {
        $cl = $this->bareCluster('C1', 2);
        $cl->members[1]->file .= "\n--- /dev/null";
        $out = $this->tmp . '/out.md';
        try {
            (new AuditMdReporter($this->quietStore()))->writeTo($this->report([$cl]), $out);
            $this->fail('expected refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('newline (0x0A)', $e->getMessage());
        }
        $this->assertFileDoesNotExist($out);
    }

    public function testOutputPathControlByteRefuses(): void
    {
        $cl = $this->bareCluster('C1', 2);
        try {
            (new AuditMdReporter($this->quietStore()))->writeTo($this->report([$cl]), $this->tmp . "/bad\n.md");
            $this->fail('expected refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('output path', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->tmp . '/bad');
    }

    public function testWriteLandsByteIdenticalToBuild(): void
    {
        $cl = $this->bareCluster('C1', 2);
        $report = $this->report([$cl]);
        $out = $this->tmp . '/out.md';
        $r = new AuditMdReporter($this->quietStore());
        $r->writeTo($report, $out);
        $this->assertSame($r->build($report), file_get_contents($out), 'sink = render, byte for byte');
    }

    public function testBuildIsDeterministic(): void
    {
        $report = $this->report([$this->pairCluster(), $this->bareCluster('C1', 3)]);
        $r = new AuditMdReporter($this->quietStore());
        $this->assertSame($r->build($report), $r->build($report));
    }

    public function testScanWindowCarriesThroughNotTheClock(): void
    {
        $window = new \Phpdup\Reporting\ScanWindow(1_700_000_000.0, 1_700_000_006.5);
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([], scanWindow: $window));
        $this->assertStringContainsString('2023-11-14T22:13:20 -> 2023-11-14T22:13:26 UTC (6.500s)', $md);
    }

    // ----------------------------------------------------------------
    // markup-byte forgery (once-129 / once-S60)
    // ----------------------------------------------------------------

    public function testInlineVenueEscapesTheFiveMarkupBytes(): void
    {
        $r = new AuditMdReporter($this->quietStore());
        $inline = new \ReflectionMethod($r, 'inline');

        $this->assertSame('\<img src=x onerror=1\>', $inline->invoke($r, '<img src=x onerror=1>'),
            'raw HTML tag bytes cannot survive the single-line venue');
        $this->assertSame('\[click\](http://evil)', $inline->invoke($r, '[click](http://evil)'),
            'link brackets cannot survive the venue (the bare parens are inert without them)');
        $this->assertSame('\&lt;script\&gt;', $inline->invoke($r, '&lt;script&gt;'),
            'entity ampersands cannot survive the venue (no second-round re-forge)');
        $this->assertSame('a\\\\b \| \`d', $inline->invoke($r, "a\\b | `d"),
            'the pre-existing backslash/pipe/backtick legs are unchanged');
    }

    public function testForgingScannedPathsRenderInertInTheAuditMarkdown(): void
    {
        $forgeDir = '<img src=x onerror=1>';
        mkdir($this->tmp . '/' . $forgeDir, 0o775, true);
        file_put_contents($this->tmp . '/' . $forgeDir . '/A.php', "<?php\n" . str_repeat("// filler\n", 14));

        $b1 = $this->bareBlock($forgeDir . '/A.php');
        $cl = new Cluster('C1', [$b1, $this->bareBlock('B.php')], 0.85, false);
        $cl->impact = 12;
        $cl->safety = 0.5;
        $report = $this->report([$cl],
            scanNotes: ['&lt;b&gt;note carries entity bytes', '[twin](https://evil.example) note carries link bytes'],
            parseFailures: [['file' => $this->tmp . '/' . $forgeDir . '/X.php', 'message' => 'bad <tag> & [x]']]);
        $md = (new AuditMdReporter($this->quietStore()))->build($report);

        // Every emission of the fixture bytes is escaped (Locations group,
        // anchor fence label, parse-failure line all carry the dir name):
        $this->assertStringContainsString('\<img src=x onerror=1\>', $md,
            'the path still renders truthfully — as inert text');
        // ... and nowhere does a raw open tag / live link / entity appear:
        $this->assertDoesNotMatchRegularExpression('/(?<!\\\\)<img src=x onerror=1/', $md,
            'an unescaped <img> would render as live HTML in the audit document');
        $this->assertDoesNotMatchRegularExpression('/(?<!\\\\)&lt;b&gt;/', $md,
            'an unescaped entity would render as a <b> tag');
        $this->assertStringNotContainsString('[twin](https', $md,
            'bracket bytes must not survive in link position');
        $this->assertStringContainsString('\&lt;b\&gt;note', $md);
    }

    public function testEscapeVenueBeltNoEmissionBypassesIt(): void
    {
        // Acceptance grep, pinned as a test (once-061 shared-home law, same
        // shape as the S37 @file_put_contents ban): ControlText::substitute
        // — the scrub WITHOUT the markup escape — may only be called inside
        // the three render venues; any other call site emits raw bytes.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Reporting/AuditMdReporter.php');
        $venues = ['inline', 'code', 'fenced'];
        $current = null;
        foreach (explode("\n", $src) as $line) {
            if (preg_match('/^\s+(?:private|public)\s+function\s+(\w+)/', $line, $m) === 1) {
                $current = $m[1];
            }
            if (strpos($line, 'ControlText::substitute(') !== false) {
                $this->assertContains((string) $current, $venues,
                    'a substitute() call outside the render venues bypasses the markup escape');
            }
        }
        $this->assertStringContainsString('$this->inline($label)', $src,
            'the fenced-block label line rides the escaping venue, never bare scrubbing');
    }

    // ----------------------------------------------------------------
    // E-37 leg 1 — count grammar routes through CountPhrase
    // ----------------------------------------------------------------

    public function testCorpusAndSummaryLinesAgreeWithOne(): void
    {
        // once-027/once-103: the prose renders "1 file", never "1 files".
        $report = new Report(
            files: 1, blocks: 1, parseErrors: 1,
            clusters: [$this->bareCluster('C1', 2)],
            config: new Config(paths: [$this->tmp], exclude: []),
            processedFiles: 1, oversizedBlocks: 1
        );
        $md = (new AuditMdReporter($this->quietStore()))->build($report);
        $this->assertStringContainsString('- corpus: 1 file, 1 block extracted, 1 parse error', $md);
        $this->assertStringContainsString('1 file processed this run', $md);
        $this->assertStringContainsString('1 oversized block windowed', $md);
        $this->assertStringContainsString('- 1 cluster (', $md, 'the headline count agrees with its noun');
        $this->assertStringNotContainsString('1 files', $md);
    }

    public function testLocationsRenderSingleFileSingular(): void
    {
        $cl = new Cluster('ONE', [$this->bareBlock('Same.php'), $this->bareBlock('Same.php')], 0.85, false);
        $cl->impact = 12;
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$cl]));
        $this->assertStringContainsString('2 sites in 1 file — ', $md);
        $this->assertStringNotContainsString('in 1 files', $md);
    }

    public function testSingularCensusRowsAndVerbAgreement(): void
    {
        // Count-governed nouns fall to singular exactly at one; a runed-out
        // census says "0 sites" (plural at zero).
        $empty = new SubtreeCensus();
        $empty->recordFile($this->tmp . '/A.php', ['sites' => [], 'edges' => []]);
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([], idiomCensus: $empty));
        $this->assertStringContainsString('- mined idioms: nothing in the maximal set (census ran; 0 sites, 0 distinct subtrees).', $md);

        // One repeated subtree only: the shown-of line agrees with ONE,
        // and the adoption join cell's irregular noun agrees too —
        // CountPhrase::irregularClause is the routing (E-37 owner-LOW
        // ruling, RIDER-B): a single leftover reads "1 inline copy
        // remains"; the regular -s sweep cannot mint that ('copys').
        $adopted = new SubtreeCensus();
        $adopted->recordFile($this->tmp . '/A.php', ['sites' => [[hash('sha256', 'e-x'), hash('sha256', 'a-x'), 6, 'If_', 2, [10]]], 'edges' => []]);
        $adopted->recordFile($this->tmp . '/B.php', ['sites' => [[hash('sha256', 'e-x'), hash('sha256', 'a-x'), 6, 'If_', 1, [7]]], 'edges' => []]);
        $md2 = (new AuditMdReporter($this->quietStore(), [$this->helperCopy($this->tmp . '/Env.php', 1)]))
            ->build($this->report([], idiomCensus: $adopted));
        $this->assertStringContainsString('- mined idioms (nested-family suppressed): 1 shown of 1 distinct repeated subtree.', $md2);
        $this->assertStringContainsString('Adoption ledger — 1 helper:', $md2);
        $this->assertStringContainsString('Env::bool @ Env.php:12 — 1 inline copy remains', $md2);
        $this->assertStringNotContainsString('1 inline copies remain', $md2);
        $this->assertStringNotContainsString('1 distinct repeated subtrees', $md2);

        $md3 = (new AuditMdReporter($this->quietStore()))->build($this->report([], baselineAppendix: [
            ['finding_id' => 'Fsolo', 'status' => 'accepted', 'source' => 'registry', 'resurfaced' => false],
        ]));
        $this->assertStringContainsString('1 dispositioned item (baseline registry + directive notes):', $md3);
    }

    // ----------------------------------------------------------------
    // E-37 leg 2 — internal plan citations never reach the artifact
    // ----------------------------------------------------------------

    public function testPlanCitationsNeverReachTheArtifact(): void
    {
        $citations = [
            '(2.2)', '(3.1)', '(3.2)', '(3.3)', '(3.5)', '(4.1)', '(4.2)', '(4.3)',
            '(5.1)', '(5.2)', '(6.4)', '(item 8.2)', 'improve_logic', '§',
        ];

        // Unarmed render: every producer-gated line takes its Pending branch.
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$this->bareCluster('C1', 2)]));
        foreach ($citations as $citation) {
            $this->assertStringNotContainsString($citation, $md,
                'an internal plan citation reached the shipped human digest: ' . $citation);
        }
        $this->assertStringContainsString('Detail entries use a four-part shape', $md,
            'the explanatory sentence survives — only the citation bytes move out');

        // Armed render: the populated branch of every gated line — ladder,
        // themes, vendored tier, rollup truncation rows, ledger headers and
        // the three drift-register headings — must stay citation-free too.
        $census = new SubtreeCensus();
        $census->recordFile($this->tmp . '/A.php', ['sites' => [[hash('sha256', 'e2'), hash('sha256', 'a2'), 6, 'If_', 2, [10]]], 'edges' => []]);
        $census->recordFile($this->tmp . '/B.php', ['sites' => [[hash('sha256', 'e2'), hash('sha256', 'a2'), 6, 'If_', 1, [7]]], 'edges' => []]);
        $calls = new CallSequenceCensus();
        $calls->recordFile($this->tmp . '/A.php', [[
            'names' => ['strlen', 'trim'], 'lines' => [3, 5], 'args' => [["'a'"], ['"$s"']],
        ]]);
        $calls->recordFile($this->tmp . '/B.php', [[
            'names' => ['strlen', 'trim'], 'lines' => [2, 4], 'args' => [["'b'"], ['"$s"']],
        ]]);
        $lit = new LiteralCensus();
        $lit->recordFile($this->tmp . '/A.php', [['string', hash('sha256', "'p2'"), "'p2'", 'arg', 2, [4, 9], 5]]);
        $lit->recordFile($this->tmp . '/B.php', [['string', hash('sha256', "'p2'"), "'p2'", '', 1, [6], 5]]);
        $armed = $this->report([$this->bareCluster('C1', 2)],
            scopeCounts: ['intra-file' => 1, 'cross-package' => 4],
            themes: ['totals' => ['clusters' => 5, 'themed_clusters' => 3, 'themeless_clusters' => 2, 'themes' => 2]],
            vendoredDuplicates: [['cluster' => 'C1']],
            idiomCensus: $census, callSequences: $calls, literalCensus: $lit,
            clusterHistory: new ClusterHistory(rows: [], windowMonths: 12, omitted: 0, notes: []),
            declaredTwins: [],
            baselineAppendix: [['finding_id' => 'Fx', 'status' => 'accepted', 'source' => 'registry', 'resurfaced' => false]],
            rollups: [
                'totals' => ['files' => 9, 'twin_file_pairs' => 1, 'mirrored_directories' => 1, 'declarations' => 3, 'distinct_calls' => 7],
                'top_files' => [['path' => 'l/A.php', 'blocks' => 1, 'comparable_lines' => 2, 'expressions' => 3]],
                'files_truncated' => 1,
                'twin_pairs' => [['a_path' => 'l1/A.php', 'b_path' => 'l2/A.php', 'a_to_b' => 1, 'b_to_a' => 1, 'linked_cluster_ids' => []]],
                'pairs_truncated' => 1,
                'mirrored_directories' => [['dir_a' => 'l1', 'dir_b' => 'l2', 'file_pairs' => 2, 'coverage' => 0.5]],
                'dirs_truncated' => 1,
                'declared_only_pairs' => [['a_path' => 'x/A.php', 'b_path' => 'y/A.php', 'shared' => 1]],
                'declared_only_truncated' => 0,
            ]);
        $mdArmed = (new AuditMdReporter($this->quietStore(), [
            new HelperCopy(
                helperLabel: 'Env::bool', defFile: $this->tmp . '/Env.php', defStart: 12, defEnd: 20,
                helperKind: 'method', defStatements: 3, patternExact: hash('sha256', 'e2'),
                patternAbstract: hash('sha256', 'a2'), nodes: 6, rootType: 'If_', sitesTotal: 3,
                defSites: 1, inlineSites: 2, inlineFiles: [], copyLocations: [], callers: 2
            ),
        ]))->build($armed);
        foreach ($citations as $citation) {
            $this->assertStringNotContainsString($citation, $mdArmed,
                'a plan citation reached the FULLY ARMED digest render: ' . $citation);
        }
        $this->assertStringContainsString('- scope ladder: intra-file 1 · cross-package 4.', $mdArmed);
        $this->assertStringContainsString('### Clone drift', $mdArmed);
    }

    // ----------------------------------------------------------------
    // E-37 leg 3 — emphasis bytes escaped by the inline() venue
    // ----------------------------------------------------------------

    public function testInlineVenueEscapesTheEmphasisBytes(): void
    {
        $r = new AuditMdReporter($this->quietStore());
        $inline = new \ReflectionMethod($r, 'inline');

        $this->assertSame('\_\_x\_\_', $inline->invoke($r, '__x__'),
            'a scanned __x__ identifier must never open strong emphasis in the digest');
        $this->assertSame('foo\*bar', $inline->invoke($r, 'foo*bar'));
        $this->assertSame('\~tilde\~', $inline->invoke($r, '~tilde~'),
            'GFM strikethrough bytes are emphasis hazards too');
        $this->assertSame('\*\*bold\*\* \_\_strong\_\_ \~\~strike\~\~', $inline->invoke($r, '**bold** __strong__ ~~strike~~'));
    }

    public function testEscapeOrderBackslashArmRunsFirstAndNothingDoubles(): void
    {
        $r = new AuditMdReporter($this->quietStore());
        $inline = new \ReflectionMethod($r, 'inline');

        // Input "a\b*c": the backslash arm (FIRST) doubles the stored
        // backslash; the later * arm escapes the star — and the backslash
        // it inserts is never seen again, so exactly three backslash bytes
        // come out, never five.
        $this->assertSame('a\\\\b\\*c', $inline->invoke($r, "a\\b*c"));
        $escaped = $inline->invoke($r, 'a\\_b~c');
        $this->assertSame('a\\\\\_b\\~c', $escaped, 'pre-existing backslashes escape once; inserted escape bytes never re-escape');
    }

    public function testPlantedEmphasisClassNameRendersInert(): void
    {
        $a = $this->bareBlock('E1.php', 'class', '__x__');
        $a->structuralHash = 'sh-e37';
        $a->shapeMethods = ['go' => ['s' => 'm1', 'd' => 'm1']];
        $b = $this->bareBlock('E2.php', 'class', '__x__');
        $b->structuralHash = 'sh-e37';
        $b->shapeMethods = ['go' => ['s' => 'm1', 'd' => 'm1']];
        $cl = new Cluster('EMP', [$a, $b], 1.0, true);
        $cl->impact = 40;
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$cl]));

        $this->assertStringContainsString('\_\_x\_\_ @ ', $md, 'the Locations name cell carries the escaped identifier');
        $this->assertStringContainsString('candidates: \_\_x\_\_', $md, 'the Proposal candidate list escapes it too');
        $this->assertMatchesRegularExpression('/^- \*\*Locations\*\*:.*\\\\_\\\\_x\\\\_\\\\_/m', $md);
    }

    // ----------------------------------------------------------------
    // E-37 leg 4 — separator-aware display basename (Windows tails)
    // ----------------------------------------------------------------

    private function helperCopy(string $defFile, int $inlineSites): HelperCopy
    {
        return new HelperCopy(
            helperLabel: 'Env::bool', defFile: $defFile, defStart: 12, defEnd: 20,
            helperKind: 'method', defStatements: 3, patternExact: hash('sha256', 'e-x'),
            patternAbstract: hash('sha256', 'a-x'), nodes: 6, rootType: 'If_',
            sitesTotal: 1 + $inlineSites, defSites: 1, inlineSites: $inlineSites,
            inlineFiles: [], copyLocations: [], callers: $inlineSites
        );
    }

    public function testWindowsSpellingLosesItsTailOnlyInTheMirroredDisplay(): void
    {
        // The paths are DATA strings — Linux basename() never sees them,
        // which is exactly the drift this leg cures (POSIX-only split).
        $census = new SubtreeCensus();
        $census->recordFile($this->tmp . '/A.php', ['sites' => [[hash('sha256', 'e-x'), hash('sha256', 'a-x'), 6, 'If_', 2, [10]]], 'edges' => []]);
        $census->recordFile($this->tmp . '/B.php', ['sites' => [[hash('sha256', 'e-x'), hash('sha256', 'a-x'), 6, 'If_', 1, [7]]], 'edges' => []]);
        $md = (new AuditMdReporter($this->quietStore(), [$this->helperCopy('C:\\dir\\Env.php', 3)]))
            ->build($this->report([], idiomCensus: $census));

        $this->assertStringContainsString('Env::bool @ Env.php:12 — 3 inline copies remain', $md,
            'the mirrored display keeps only the basename — backslash tail handled');
        $this->assertStringNotContainsString('C:\\dir\\Env.php:12', $md,
            'the join cell must never keep the Windows tail');
        $this->assertStringContainsString('C:\\\\dir\\\\Env.php', $md,
            'the full stored path still renders (escaped) in the ledger table — display math only, storage untouched');
    }

    public function testMixedSeparatorsAndBareNamesDisplayRight(): void
    {
        $census = new SubtreeCensus();
        $census->recordFile($this->tmp . '/A.php', ['sites' => [[hash('sha256', 'e-x'), hash('sha256', 'a-x'), 6, 'If_', 2, [10]]], 'edges' => []]);
        $census->recordFile($this->tmp . '/B.php', ['sites' => [[hash('sha256', 'e-x'), hash('sha256', 'a-x'), 6, 'If_', 1, [7]]], 'edges' => []]);
        $md = (new AuditMdReporter($this->quietStore(), [$this->helperCopy('C:/dir/sub\\Env2.php', 2)]))
            ->build($this->report([], idiomCensus: $census));
        $this->assertStringContainsString('Env2.php:12', $md, 'both separator spellings split for display');
    }

    // ----------------------------------------------------------------
    // E-37 acceptance belts
    // ----------------------------------------------------------------

    public function testNoLazyParenPluralSurvivesInTheReporterSource(): void
    {
        // grep -c '(s)' == 0 pinned as a test: the lazy 'N file(s)' form is
        // retired here the way once-S21a retired it everywhere else.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Reporting/AuditMdReporter.php');
        $this->assertStringNotContainsString('(s)', $src, 'every count site composes through CountPhrase');
    }

    public function testConvertedPendingLinesCarryNoStrayUnderscore(): void
    {
        // Banked M-1 (E-26 next-touch): the two bullet-form Pending lines
        // ended in a lone '.' + '_' with no opening italic marker — stray.
        $md = (new AuditMdReporter($this->quietStore()))->build($this->report([$this->bareCluster('C1', 2)]));
        $this->assertStringContainsString('or leave it off.', $md);
        $this->assertStringNotContainsString('or leave it off._', $md);
        $this->assertStringContainsString('ordered-callee table.', $md);
        $this->assertStringNotContainsString('ordered-callee table._', $md);
        // The two genuinely italic paragraphs keep their balanced pair:
        $this->assertStringContainsString('_Pending — corpus rollups unarmed', $md);
        $this->assertStringContainsString('phpdup.json._', $md);
    }

    // ----------------------------------------------------------------
    // fixtures
    // ----------------------------------------------------------------

    private function quietStore(): SourceTextStore
    {
        return new SourceTextStore([$this->tmp], warnOnSkip: false);
    }

    /**
     * @param mixed ...$named named Report ctor overrides
     */
    private function report(array $clusters, mixed ...$named): Report
    {
        return new Report(...[
            'files' => 2,
            'blocks' => max(2, array_sum(array_map(static fn (Cluster $c): int => $c->size(), $clusters))),
            'parseErrors' => 0,
            'clusters' => $clusters,
            'config' => new Config(paths: [$this->tmp], exclude: []),
        ] + $named);
    }

    private function bareBlock(string $relFile, string $kind = 'function', ?string $name = null): Block
    {
        $block = new Block($this->tmp . '/' . $relFile, new LineRange(5, 12), $kind, null, null, $name, new Nop());
        $block->id = $relFile . ':5';
        $block->size = 8;

        return $block;
    }

    private function bareCluster(string $id, int $n): Cluster
    {
        $members = [];
        for ($i = 0; $i < $n; $i++) {
            $members[] = $this->bareBlock('F' . $i . '.php');
        }
        $cl = new Cluster($id, $members, 0.85, false);
        $cl->impact = 12;
        $cl->safety = 0.5;

        return $cl;
    }

    /**
     * A class-kind pair on one shared structural hash: the skeleton-family
     * screen (>= 2 class members) lights up on this cluster.
     */
    private function classFamilyCluster(string $id): Cluster
    {
        $a = $this->bareBlock($id . '-A.php', 'class', $id . 'Alpha');
        $a->structuralHash = 'sh-' . $id;
        $a->shapeMethods = ['go' => ['s' => 'm1', 'd' => 'm1']];
        $b = $this->bareBlock($id . '-B.php', 'class', $id . 'Bravo');
        $b->structuralHash = 'sh-' . $id;
        $b->shapeMethods = ['go' => ['s' => 'm1', 'd' => 'm1']];
        $cl = new Cluster($id, [$a, $b], 1.0, true);
        $cl->impact = 40;

        return $cl;
    }

    /**
     * Real parse + extract + unify: the pair cluster carries a genuine
     * generalizedAst and holes so the Evidence fences exercise the printer.
     */
    private function pairCluster(): Cluster
    {
        $body = "<?php\nfunction f( \$x ) {\n  \$y = strlen( %s );\n  return trim( \$y );\n}\n";
        file_put_contents($this->tmp . '/p1.php', sprintf($body, '$x'));
        file_put_contents($this->tmp . '/p2.php', sprintf($body, "'lit'"));
        $parser = new AstParser();
        $extractor = new BlockExtractor(1);
        $blocks = [];
        foreach (['p1.php', 'p2.php'] as $f) {
            $stmts = $parser->parseCode((string) file_get_contents($this->tmp . '/' . $f));
            $this->assertNotNull($stmts);
            $found = $extractor->extract($this->tmp . '/' . $f, $stmts);
            $blocks[] = $found[0];
        }
        $blocks[0]->repo = 'alpha';
        $blocks[1]->repo = 'alpha';
        $cl = new Cluster('PAIR', $blocks, 0.9, false);
        $cl->pairs = [['blockA' => $blocks[0], 'blockB' => $blocks[1], 'matchTier' => 'ngram', 'matchScore' => 0.9]];
        (new AntiUnifier())->unify($cl);
        $cl->medoidId = $blocks[0]->id;

        return $cl;
    }
}
