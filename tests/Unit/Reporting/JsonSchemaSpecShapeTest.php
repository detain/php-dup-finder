<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\JsonSchemaSpec;
use ReflectionMethod;

/**
 * E-43 (once-156): the shape-builder belt. Every *Shape() declaration of
 * the schema authority is pinned to its EXACT output array — keys, order
 * and every type-doc string, copied from the pre-refactor bytes. The
 * refactor unified the ten-plus hand-rolled builder skeletons behind one
 * private objectShape() venue; this file is the proof (permanent) that
 * the venue is identity: no emitted shape moved, and none may move
 * silently in the future — a drift here is the published-contract break
 * AGENTS.md's SCHEMA_VERSION law exists to catch.
 *
 * Conditional arms are pinned too: summaryShape()'s eight demand-armed
 * keys ride documented trailing positions; each single arm is asserted
 * as base + the one exact appended entry, and the fully-armed spelling is
 * pinned whole.
 */
final class JsonSchemaSpecShapeTest extends TestCase
{
    /** The fixed roster of public shape builders (reflection inventory). */
    private const BUILDER_ROSTER = [
        'topLevelShape', 'declaredTwinShape', 'summaryShape',
        'censusBlockShape', 'historyBlockShape', 'vendoredBlockShape',
        'callBlockShape', 'literalBlockShape', 'rollupBlockShape',
        'themeBlockShape', 'configShape', 'pairShape', 'clusterShape',
        'holeShape', 'placementShape',
    ];

    /**
     * The 17 unconditional summary keys in emission order — shared by the
     * single-arm proofs below.
     *
     * @return list<string>
     */
    private static function baseSummaryKeys(): array
    {
        return array_keys(JsonSchemaSpec::summaryShape());
    }

    public function testTopLevelShapeIsPinned(): void
    {
        $expected = array (
          'phpdup_version' => 'string',
          'schema_version' => 'string',
          'summary' => 'object',
          'config' => 'object',
          'clusters' => 'list<object>',
          'declared_twins' => 'list<object>  // item 4.3, trailing (1.3); see declaredTwinShape()',
        );
        $this->assertSame($expected, JsonSchemaSpec::topLevelShape());
    }

    public function testDeclaredTwinShapeIsPinned(): void
    {
        $expected = array (
          'file' => 'string',
          'keyword' => 'string',
          'reference' => 'string',
          'kind' => 'string',
          'line' => 'int',
          'comment' => 'string',
          'finding_id' => 'string|null',
          'target_file' => 'string|null',
          'target_blocks' => 'int',
          'similarity' => 'float|null',
          'cluster_id' => 'string|null',
          'verdict' => 'string',
        );
        $this->assertSame($expected, JsonSchemaSpec::declaredTwinShape());
    }

    public function testSummaryShapeUnarmedIsPinned(): void
    {
        $expected = array (
          'files' => 'int',
          'blocks' => 'int',
          'parse_errors' => 'int',
          'clusters' => 'int',
          'duplicated_lines' => 'int',
          'total_impact' => 'int',
          'files_scanned' => 'int',
          'files_reused' => 'int|null',
          'files_processed' => 'int|null',
          'files_without_blocks' => 'int|null',
          'blocks_oversized' => 'int|null  // item 0.6: blocks the size ceiling left fully invisible; fresh-extraction count, null = untracked producer',
          'scan_notes' => 'list<string>  // FileScanner skip notes (once-S37 carrier, emitted since 1.8); [] when the producer tracked none',
          'parse_failures' => 'list<object{file:string,message:string}>  // per-file parse errors (once-S37 carrier, emitted since 1.8)',
          'clusters_replayed' => 'bool|null  // cluster-cache replay happened (once-S37 carrier); null = untracked',
          'ml_status' => 'string|null  // master-side ML pair client: \'off\'|\'idle\'|\'reachable\'|\'unreachable\'; null = no client wired (fork-zone dials invisible — E2 disclose)',
          'type_1_pairs_minted' => 'int  // pair rows at matchTier exact-hash across all clusters (output-S30 mint)',
          'total_lines' => 'int|null  // scanned-LINES denominator over the admitted, deduped file set (E-25/once-058; density = duplicated_lines/total_lines client-side; null = producer never committed a denominator, 0 = measured empty)',
        );
        $this->assertSame($expected, JsonSchemaSpec::summaryShape());
    }

    /**
     * Each demand-armed key appends exactly one entry, at the documented
     * trailing position, with its exact type-doc — base keys untouched.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function armedSpellingProvider(): array
    {
        return [
            'armed' => ['armed', 'idiom_census', 'object  // item 3.1 ingestion: the census block (see censusBlockShape()); present ONLY on idiom_mining-armed runs — an unarmed payload never grows this key (frozen goldens, 2.3 class_shape posture)'],
            'historyArmed' => ['historyArmed', 'cluster_history', 'object  // item 4.2: the git-history correlation block (see historyBlockShape()); present ONLY on history-armed runs — an unarmed payload never grows this key (frozen goldens, same demand-armed posture as idiom_census)'],
            'vendoredArmed' => ['vendoredArmed', 'vendored_duplicates', 'object  // item 5.2 (W2b): the vendored-duplicates demotion section (see vendoredBlockShape()); present ONLY on --scope-armed runs (an unarmed or scope=all payload never grows this key — frozen goldens, same demand-armed posture as idiom_census/cluster_history)'],
            'callsArmed' => ['callsArmed', 'call_sequences', 'object  // item 3.5 (MINE-E): the call-protocol block (see callBlockShape()); present ONLY on call_sequence-armed runs'],
            'literalsArmed' => ['literalsArmed', 'literal_census', 'object  // item 3.3 (MINE-E): the literal/constant census block (see literalBlockShape()); present ONLY on literal_census-armed runs'],
            'rollups' => ['rollups', 'rollups', 'object  // item 2.2 (ROLLUP): the corpus-awareness block (see rollupBlockShape()); present ONLY on corpus_rollups-armed runs — an unarmed payload never grows this key (frozen goldens, same idiom_census/class_shape posture; no version event)'],
            'themes' => ['themes', 'themes', 'object  // item 6.4 (THEME): the finding-themes block (see themeBlockShape()); present ONLY on themes-armed runs — an unarmed payload never grows this key (frozen goldens, same demand-armed posture as rollups; no version event)'],
            'scopeLabels' => ['scopeLabels', 'scope_counts', 'object  // item 5.1 (ladder leg): one int per ladder word {intra-file,intra-package,cross-package,cross-repo} over the REPORTED cluster set (sum == summary.clusters, structural — ClusterScope::counts() buckets every cluster into exactly one rung). Present ONLY on scope_labels-armed runs — an unarmed payload never grows this key (frozen goldens, same demand-armed posture as idiom_census/vendored_duplicates/rollups; no version event, MINE-D §4)'],
        ];
    }

    /**
     * @dataProvider armedSpellingProvider
     */
    public function testSummaryShapeArmAppendsItsOneDocumentedEntry(string $arm, string $key, string $doc): void
    {
        $shape = JsonSchemaSpec::summaryShape(...[$arm => true]);
        $this->assertSame(
            array_merge(self::baseSummaryKeys(), [$key]),
            array_keys($shape),
            "summaryShape({$arm}) must keep the unarmed key order and append exactly one trailing key",
        );
        $this->assertSame($doc, $shape[$key]);
    }

    public function testSummaryShapeFullyArmedIsPinned(): void
    {
        $all = JsonSchemaSpec::summaryShape(
            armed: true, historyArmed: true, vendoredArmed: true, callsArmed: true,
            literalsArmed: true, rollups: true, themes: true, scopeLabels: true,
        );
        $expectedKeys = self::baseSummaryKeys();
        $expectedKeys[] = 'idiom_census';
        $expectedKeys[] = 'cluster_history';
        $expectedKeys[] = 'vendored_duplicates';
        $expectedKeys[] = 'call_sequences';
        $expectedKeys[] = 'literal_census';
        $expectedKeys[] = 'rollups';
        $expectedKeys[] = 'themes';
        $expectedKeys[] = 'scope_counts';
        $this->assertSame($expectedKeys, array_keys($all), 'arms append in the documented fixed order');
        $expected = JsonSchemaSpec::summaryShape();
        foreach (self::armedSpellingProvider() as [, $key, $doc]) {
            $expected[$key] = $doc;
        }
        $this->assertSame($expected, $all);
    }

    public function testCensusBlockShapeIsPinned(): void
    {
        $expected = array (
          'hashes' => 'int  // distinct exact-key hashes counted across the corpus',
          'sites' => 'int  // total occurrences counted (pre-suppression)',
          'rows' => 'list<object{hash:string,abstract:string,nodes:int,root:string,sites:int,files:int,locations:list<string>}>',
        );
        $this->assertSame($expected, JsonSchemaSpec::censusBlockShape());
    }

    public function testHistoryBlockShapeIsPinned(): void
    {
        $expected = array (
          'window_months' => 'int  // the "last N months" bound (config history_window_months)',
          'clusters' => 'int  // rows presented (>=2 distinct member files per cluster)',
          'omitted' => 'int  // clusters beyond the MAX_ROWS presentation cap',
          'rows' => 'list<' . JsonSchemaSpec::historyRowTypeName() . '>',
        );
        $this->assertSame($expected, JsonSchemaSpec::historyBlockShape());
    }

    public function testHistoryRowTypeNameIsPinned(): void
    {
        $expected = 'object{cluster:string,verdict:string,reason:string|null,members:list<object{file:string,last_sha:string|null,last_date:string|null,lone:object{sha:string,date:string,subject:string,fix:bool}|null}>,co_change:list<object{a:string,b:string,times:int}>}';
        $this->assertSame($expected, JsonSchemaSpec::historyRowTypeName());
    }

    public function testVendoredBlockShapeIsPinned(): void
    {
        $expected = array (
          'clusters' => 'int  // fully-vendored clusters demoted out of the scope slice',
          'lines' => 'int  // their total distinct source lines (union spans)',
          'omitted' => 'int  // demoted clusters beyond the MAX_ROWS presentation cap',
          'rows' => 'list<object{id:string,kind:string,members:int,files:int,lines:int,signals:list<string>,locations:list<string>}>',
        );
        $this->assertSame($expected, JsonSchemaSpec::vendoredBlockShape());
    }

    public function testCallBlockShapeIsPinned(): void
    {
        $expected = array (
          'windows' => 'int  // distinct enumerated windows (length 2..4) counted across the corpus',
          'sites' => 'int  // total window occurrences counted (pre-suppression)',
          'rows' => 'list<object{names:list<string>,length:int,sites:int,files:int,locations:list<string>,arg_diff:list<object{slot:int,call:string,values:list<object{token:string,sites:int}>,none:int}>}>',
        );
        $this->assertSame($expected, JsonSchemaSpec::callBlockShape());
    }

    public function testLiteralBlockShapeIsPinned(): void
    {
        $expected = array (
          'kinds' => 'array<string,array{entries:int,sites:int}>  // per-bucket totals, always the five bucket keys',
          'sites' => 'int  // total literal occurrences counted across all buckets',
          'rows' => 'list<object{kind:string,hash:string,sample:string,roles:array<string,int>,sites:int,files:int,locations:list<string>}>',
          'families' => 'list<object{members:list<string>,sites:int,files:int}>  // near-duplicate string families (drifted copies)',
          'families_computed' => 'bool  // false = family pass skipped by its cap (rows stay exact; families empty)',
        );
        $this->assertSame($expected, JsonSchemaSpec::literalBlockShape());
    }

    public function testRollupBlockShapeIsPinned(): void
    {
        $expected = array (
          'totals' => 'array<string,int>  // functions/methods/classes/interfaces/traits/enums/expressions/call_sites/sql_refs/sql_tableless/file_lines/declarations/files/blocks/comparable_lines/distinct_calls/distinct_sql_tables/twin_file_pairs/mirrored_directories/declared_only_pairs/direct_comparisons/seed_candidates_dropped',
          'top_files' => 'list<object{id:string,root:string,path:string,blocks:int,comparable_lines:int,file_lines:int,declarations:array<string,int>,distinct_declarations:int,expressions:int,call_sites:int,distinct_calls:int,sql_refs:int,distinct_sql_tables:int}>',
          'files_truncated' => 'int  // files past the TOP_FILES row cap (totals still count them)',
          'twin_pairs' => 'list<object{a_root:string,a_path:string,b_root:string,b_path:string,a_to_b:float,b_to_a:float,seed_best:float|null,coverage:float,linked_cluster_ids:list<string>,seed_direct:bool}>',
          'pairs_truncated' => 'int  // pairs past the TOP_PAIRS row cap',
          'mirrored_directories' => 'list<object{dir_a:string,dir_b:string,pairs:int,coverage:float}>',
          'dirs_truncated' => 'int  // directory pairs past the TOP_DIRS row cap',
          'declared_only_pairs' => 'list<object{a_root:string,a_path:string,b_root:string,b_path:string,shared:string}>',
          'declared_only_truncated' => 'int  // declared-only rows past the TOP_DECLARED cap',
        );
        $this->assertSame($expected, JsonSchemaSpec::rollupBlockShape());
    }

    public function testThemeBlockShapeIsPinned(): void
    {
        $expected = array (
          'basis' => 'object{call_census:bool}  // false = the vocabulary degraded to pattern tags only (call_sequence unarmed for this run) — disclosed, never silent',
          'totals' => 'object{clusters:int,themed_clusters:int,themeless_clusters:int,themes:int}  // themeless_clusters is the honest residual: findings no theme claimed',
          'themes' => 'list<object{id:string,kind:string,seed:string,label:string,clusters:int,lines:int,dominant_dir:string,dirs:list<string>,dirs_truncated:int,vocabulary:list<string>,vocabulary_truncated:int,cluster_ids:list<string>,cluster_ids_truncated:int}>',
          'themes_truncated' => 'int  // themes past the TOP_THEMES row cap (totals still count them)',
        );
        $this->assertSame($expected, JsonSchemaSpec::themeBlockShape());
    }

    public function testConfigShapeIsPinned(): void
    {
        $expected = array (
          'paths' => 'list<string>',
          'min_block_size' => 'int',
          'normalization_mode' => 'string  // \'strict\' | \'default\' | \'aggressive\'',
          'similarity_threshold' => 'float  // Num::json-normalized',
          'tree_threshold' => 'float  // Num::json-normalized',
          'min_cluster_impact' => 'int',
          'max_hole_coverage' => 'float  // Num::json-normalized',
          'score_mode' => 'string  // \'global\' | \'per-repo\' | \'typed\'',
          'scope' => 'string',
          'window_oversized' => 'bool  // item 1.2 extraction posture',
        );
        $this->assertSame($expected, JsonSchemaSpec::configShape());
    }

    public function testPairShapeIsPinned(): void
    {
        $expected = array (
          'blockA' => 'string',
          'blockB' => 'string',
          'matchTier' => 'string',
          'matchScore' => 'float',
        );
        $this->assertSame($expected, JsonSchemaSpec::pairShape());
    }

    public function testClusterShapeIsPinned(): void
    {
        $expected = array (
          'id' => 'string',
          'kind' => 'string|null  // the members\' shared block kind (method/function/...); null only when the cluster carries no members (defensive — never pipeline-emitted). Governed nullable by once-S55 to match JsonReporter::clusterPayload()\'s emission; populating a member-less cluster is a producer bug, not a consumer branch',
          'exact' => 'bool',
          'similarity' => 'float',
          'confidence' => 'float',
          'safety' => 'float',
          'impact' => 'int',
          'pattern_tags' => 'list<string>',
          'class_shape' => '?object  // present ONLY on opt-in class-kind clusters (item 2.3)',
          'subsumes' => '?list<string>  // ids of clone families folded under this maximal cluster (item 6.3, conditional)',
          'outlier_members' => 'list<int>',
          'architectural_findings' => 'list<object>',
          'signature' => 'string|null',
          'members' => 'list<object>  // trailing repo/scope keys since 1.4 (item 5.1); an armed scope_labels run adds a further trailing package key (composer name of the nearest in-root manifest, degrading to the repo label, \'\' only without a root match) — conditional, unarmed member rows never carry it',
          'pairs' => 'list<object>',
          'holes' => 'list<object>  // trailing `degraded` bool since 1.5; `observed` entries may be null — any absence row, since 1.7 see holeShape()',
          'scope' => 'string  // \'single\' | \'multi\' — item 5.1, trailing (1.4)',
          'template' => '?object  // {id,file,start,end} canonical template — item 5.4, trailing (1.5)',
          'source' => 'object  // {text:string|null,truncated:bool} capped template source (200 lines / 8 KiB) — trailing (1.5)',
          'evidence_diff' => '?object  // {member,file,start,end,diff,truncated} capped (120 lines / 6 KiB) diff vs median peer; null = no peer, no pair evidence, or identical text — trailing (1.5)',
          'hole_coverage' => 'float|null  // 0..1 fraction of template AST inside hole subtrees — trailing (1.5)',
          're_expressed' => 'bool  // hole_coverage > config max_hole_coverage (default 1.0: never) — trailing (1.5)',
          'hole_fragment' => '?object  // {stmt_start,stmt_length,code,truncated} longest hole-free stmt run, set only when re_expressed — trailing (1.5)',
          'placement' => 'object  // {shape,rationale,same_host,lca_namespace,host_packages} — item 5.3, trailing (1.6); see placementShape()',
          'scope_ladder' => '?string  // CONDITIONAL (scope_labels-armed runs only): \'intra-file\'|\'intra-package\'|\'cross-package\'|\'cross-repo\' — the coarsest true rung from the members\' file/package/repo labels (item 5.1 ladder leg; demand-armed posture, no version event, MINE-D §4)',
        );
        $this->assertSame($expected, JsonSchemaSpec::clusterShape());
    }

    public function testHoleShapeIsPinned(): void
    {
        $expected = array (
          'placeholder' => 'string  // unifier placeholder name, or the sanctioned \'__cap\' degraded-evidence marker (governance (c))',
          'kind' => 'string',
          'inferred_type' => 'string',
          'suggested_name' => 'string',
          'observed' => 'list<string|null>  // null = absence row (gap, never-gathered, or verified optional absence) — canonical since 1.7',
          'value_count' => 'int',
          'degraded' => 'bool  // trailing (1.5)',
          'present_in_members' => 'list<int>  // optional_block only; value-row indices (1.7)',
        );
        $this->assertSame($expected, JsonSchemaSpec::holeShape());
    }

    public function testPlacementShapeIsPinned(): void
    {
        $expected = array (
          'shape' => 'string  // \'move\'|\'expression_function\'|\'data_table\'|\'defaulted_function\'|\'parameterized_function\'',
          'rationale' => 'string  // sentences; folds in any host-package degradation reason',
          'same_host' => 'bool  // all members share one namespaced class',
          'lca_namespace' => 'string  // longest common namespace prefix, \'\' when none',
          'host_packages' => 'list<string>|null  // sorted require∪require-dev intersection across >=2 roots; null = conservative mode',
        );
        $this->assertSame($expected, JsonSchemaSpec::placementShape());
    }

    /**
     * The drift class the finding names is an EDIT SITE appearing without
     * a pin: any new public array-returning shape builder must join this
     * roster (and gain its pin above) or this belt fails loud.
     */
    public function testBuilderRosterIsThePinnedFifteen(): void
    {
        $found = [];
        foreach ((new ReflectionMethod(JsonSchemaSpec::class, 'topLevelShape'))->getDeclaringClass()->getMethods(ReflectionMethod::IS_STATIC) as $method) {
            if ($method->isPublic() && (string) $method->getReturnType() === 'array') {
                $found[] = $method->getName();
            }
        }
        sort($found);
        $roster = self::BUILDER_ROSTER;
        sort($roster);
        $this->assertSame($roster, $found);
    }

    /**
     * The venue law: objectShape() is private (no new public API), and
     * every builder's pinned map is exactly what its field literal says —
     * structural sanity of the one skeleton (string keys, string values).
     */
    public function testVenueIsPrivateAndBuildersEmitStringMaps(): void
    {
        $venue = new ReflectionMethod(JsonSchemaSpec::class, 'objectShape');
        $this->assertTrue($venue->isPrivate(), 'objectShape() is the private skeleton venue (E-43)');
        foreach (self::BUILDER_ROSTER as $builder) {
            $shape = JsonSchemaSpec::$builder();
            foreach ($shape as $key => $doc) {
                $this->assertIsString($key);
                $this->assertIsString($doc);
            }
        }
    }
}
