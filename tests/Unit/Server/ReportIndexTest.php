<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\JobQueue;
use Phpdup\Server\ReportIndex;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Projection, retention bounds and query helpers of the 8.3 index
 * (docs/adr/0004-agent-tool-surface.md).
 */
final class ReportIndexTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function cluster(string $id, array $members, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id,
            'kind' => 'function',
            'exact' => false,
            'similarity' => 0.9,
            'confidence' => 0.8,
            'safety' => 0.7,
            'impact' => 12.5,
            'pattern_tags' => ['guard-clause'],
            'outlier_members' => [],
            'architectural_findings' => [],
            'signature' => 'function helper($x): mixed',
            'members' => $members,
            'pairs' => [['blockA' => 'a', 'blockB' => 'b', 'matchTier' => 'jaccard', 'matchScore' => 0.9]],
            'holes' => [['index' => 0, 'kind' => 'literal', 'values' => [1, 2]]],
            'template' => 'helper(□)',
            'source' => 'php',
            'evidence_diff' => '--- a\n+++ b',
        ];
    }

    /**
     * @param array<string, mixed> $member
     */
    private static function member(string $file, int $start, int $end, string $name = 'helper', array $extra = []): array
    {
        return [
            'file' => $file,
            'start' => $start,
            'end' => $end,
            'kind' => 'function',
            'namespace' => 'App',
            'class' => 'Widget',
            'name' => $name,
            'size' => $end - $start,
            'repo' => 'php-dup-finder',
            'scope' => 'repo:php-dup-finder',
        ] + $extra;
    }

    /**
     * @param array<string, mixed> $summaryExtras
     * @param list<array<string, mixed>> $clusters
     * @return array<string, mixed>
     */
    private static function report(array $clusters, array $summaryExtras = []): array
    {
        return [
            'schema_version' => '1.7',
            'summary' => [
                'files' => 4,
                'blocks' => 9,
                'clusters' => count($clusters),
                'tool' => ['name' => 'phpdup', 'version' => 'dev-test'],
            ] + $summaryExtras,
            'clusters' => $clusters,
        ];
    }

    private function indexed(?int &$now = null): ReportIndex
    {
        $now = time();
        return new ReportIndex(static function () use (&$now): int {
            return $now;
        });
    }

    public function testRetainRefusesNullPayload(): void
    {
        $index = $this->indexed();
        $this->assertFalse($index->retain('0123456789abcdef', null));
        $this->assertFalse($index->has('0123456789abcdef'));
        $this->assertNull($index->projection('0123456789abcdef'));
    }

    public function testProjectionReducesAndKeepsQueryFields(): void
    {
        $index = $this->indexed();
        $report = self::report([
            self::cluster('c-1', [
                self::member('src/a.php', 10, 20),
                self::member('src/deep/b.php', 100, 120),
            ], ['architectural_findings' => [
                ['analyzer' => 'SymbolDuplication', 'code' => 'symbol-pair-merged', 'severity' => 'medium', 'message' => 'merged pair', 'suggestion' => 'x'],
                ['analyzer' => 'SolidAnalyzer', 'code' => 'SRP', 'severity' => 'high', 'message' => 'unrelated finding', 'suggestion' => 'y'],
            ]]),
        ]);

        $this->assertTrue($index->retain('aabbccddeeff0011', $report));
        $projection = $index->projection('aabbccddeeff0011');
        $this->assertNotNull($projection);

        $this->assertSame(1, $projection['meta']['clusters_total']);
        $this->assertSame(1, $projection['meta']['retained']);
        $this->assertFalse($projection['meta']['truncated']);
        $this->assertSame(4, $projection['meta']['files']);
        $this->assertSame(9, $projection['meta']['blocks']);

        $cluster = $projection['clusters'][0];
        $this->assertSame('c-1', $cluster['id']);
        $this->assertSame('function', $cluster['kind']);
        $this->assertFalse($cluster['exact']);
        $this->assertSame(0.9, $cluster['similarity']);
        $this->assertSame(12.5, $cluster['impact']);
        $this->assertSame('function helper($x): mixed', $cluster['signature']);
        $this->assertSame(['guard-clause'], $cluster['pattern_tags']);

        // Dropped evidence keys stay dropped.
        $this->assertArrayNotHasKey('pairs', $cluster);
        $this->assertArrayNotHasKey('holes', $cluster);
        $this->assertArrayNotHasKey('template', $cluster);
        $this->assertArrayNotHasKey('evidence_diff', $cluster);
        $this->assertArrayNotHasKey('confidence', $cluster);
        $this->assertArrayNotHasKey('safety', $cluster);

        // Members: location identity only — size/repo/scope dropped.
        $member = $cluster['members'][0];
        $this->assertSame(['file', 'start', 'end', 'kind', 'namespace', 'class', 'name'], array_keys($member));
        $this->assertSame('src/a.php', $member['file']);

        // Only the symbol-pair finding family survives.
        $this->assertSame([['code' => 'symbol-pair-merged', 'message' => 'merged pair']], $cluster['symbol_findings']);

        // Un-armed optional blocks are simply absent.
        $this->assertSame([], $projection['summary']);
        $this->assertNull($index->rollups('aabbccddeeff0011'));
        $this->assertNull($index->idiomCensus('aabbccddeeff0011'));
    }

    public function testOptionalSummaryBlocksPassThrough(): void
    {
        $index = $this->indexed();
        $rollups = ['totals' => ['mirrored_directories' => 1], 'twin_pairs' => [], 'mirrored_directories' => [['dir_a' => 'src/a', 'dir_b' => 'tests/a', 'pairs' => 3, 'coverage' => 0.5]]];
        $census = ['hashes' => 2, 'sites' => 5, 'rows' => []];
        $index->retain('id-1', self::report([], ['rollups' => $rollups, 'idiom_census' => $census]));

        $this->assertSame($rollups, $index->rollups('id-1'));
        $this->assertSame($census, $index->idiomCensus('id-1'));
    }

    public function testFindClonesByFileAndLine(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-1', [self::member('src/One.php', 10, 20), self::member('src\\Two.php', 5, 9)]),
            self::cluster('c-2', [self::member('src/One.php', 40, 44), self::member('src/Other.php', 1, 30)]),
        ]));

        $lineHits = $index->findClones('j1', 'src/One.php', 15);
        $this->assertCount(1, $lineHits);
        $this->assertSame('c-1', $lineHits[0]['cluster']['id']);

        // Backslash / doubled separators normalize to the same file key.
        $alt = $index->findClones('j1', 'src//One.php', 41);
        $this->assertCount(1, $alt);
        $this->assertSame('c-2', $alt[0]['cluster']['id']);

        $win = $index->findClones('j1', 'src/Two.php', 6);
        $this->assertCount(1, $win, 'the stored backslash path must match a forward-slash query');

        // File-only widens to every cluster containing the file.
        $this->assertCount(2, $index->findClones('j1', 'src/One.php'));

        // A line outside every member range finds nothing.
        $this->assertCount(0, $index->findClones('j1', 'src/One.php', 999));
    }

    public function testFindClonesByNameQualification(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-1', [
                self::member('src/a.php', 1, 9, 'getFoo'),
                self::member('src/b.php', 1, 9, 'getFoo'),
            ]),
            self::cluster('c-2', [self::member('src/c.php', 1, 2, 'totallyDifferent')]),
        ]));

        $this->assertCount(1, $index->findClonesByName('j1', 'App\\Widget::getFoo'));
        $this->assertCount(1, $index->findClonesByName('j1', 'getFoo'), 'bare name matches the trailing segment');
        $this->assertCount(1, $index->findClonesByName('j1', 'GETFOO'), 'case-insensitive');
        $this->assertCount(0, $index->findClonesByName('j1', 'nope'));
    }

    public function testQualifiedNameIsPreciseFirstWithDisclosedFallback(): void
    {
        // r1 m-1: a fully-qualified query must NOT fold onto same-named
        // members of other classes; only an exact miss broadens to the
        // trailing segment (disclosed in the docblock).
        $index = $this->indexed();
        $run = static fn(string $class, string $file): array => [
            'file' => $file, 'start' => 1, 'end' => 9, 'kind' => 'function',
            'namespace' => 'App', 'class' => $class, 'name' => 'run', 'size' => 8,
        ];
        $index->retain('j1', self::report([
            self::cluster('cAlpha', [$run('Alpha', 'src/alpha.php'), $run('Alpha', 'src/alpha2.php')]),
            self::cluster('cBeta', [$run('Beta', 'src/beta.php'), $run('Beta', 'src/beta2.php')]),
        ]));

        $exact = $index->findClonesByName('j1', 'App\\Alpha::run');
        $this->assertSame(['cAlpha'], array_column(array_column($exact, 'cluster'), 'id'), 'qualified needle stays precise');

        $bare = $index->findClonesByName('j1', 'run');
        $this->assertCount(2, $bare, 'bare needle finds every trailing-segment match');

        $miss = $index->findClonesByName('j1', 'App\\Gamma::run');
        $this->assertCount(2, $miss, 'an unknown-qualified needle falls back to the trailing segment');
    }

    public function testHelperCohortRequiresDistinctFiles(): void
    {
        // r1 m-2: item 3.2 counts copies OUTSIDE the helper, so two
        // same-file members are one implementation and its twin.
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-samefile', [
                self::member('src/Repo.php', 1, 9, 'save'),
                self::member('src/Repo.php', 20, 30, 'save'),
            ]),
            self::cluster('c-crossfile', [
                self::member('src/A.php', 1, 9, 'save'),
                self::member('src/B.php', 1, 9, 'save'),
            ]),
        ]));

        $cohorts = $index->helperNameMatches('j1', 'save');
        $this->assertSame(['c-crossfile'], array_column($cohorts, 'cluster_id'));
    }

    public function testDirectoryPairsRecordEverySharedCluster(): void
    {
        // r1 n-2: a pair spanning multiple clusters lists them all.
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-1', [self::member('src/p/a.php', 1, 9), self::member('src/q/b.php', 1, 9)]),
            self::cluster('c-2', [self::member('src/p/a.php', 20, 29), self::member('src/q/b.php', 20, 29)]),
        ]));

        $pairs = $index->directoryPairsFromClusters('j1', 'src/p');
        $this->assertCount(1, $pairs, 'deduplicated pair key');
        $this->assertSame(['c-1', 'c-2'], $pairs[0]['shared_cluster_ids']);
    }

    public function testSuffixMatchingForAbsoluteStoredPaths(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-1', [
                self::member('/srv/app/lib1/pricing.php', 3, 30),
                self::member('/srv/app/lib2/pricing.php', 3, 30),
            ]),
        ]));

        $hits = $index->findClones('j1', 'lib1/pricing.php', 10);
        $this->assertCount(1, $hits, 'a relative query finds the absolutely-stored member');

        $pairs = $index->directoryPairsFromClusters('j1', 'lib1');
        $this->assertCount(1, $pairs, 'segment-tolerant directory match');
        $this->assertStringEndsWith('/lib1/pricing.php', $pairs[0]['dir_file']);
        $this->assertStringEndsWith('/lib2/pricing.php', $pairs[0]['partner_file']);
    }

    public function testDirectoryPairsFromClusters(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-1', [
                self::member('src/payment/a.php', 1, 9, 'm1'),
                self::member('src/payment/b.php', 1, 9, 'm2'),
                self::member('src/other/c.php', 1, 9, 'm3'),
            ]),
        ]));

        $pairs = $index->directoryPairsFromClusters('j1', 'src/payment');
        $this->assertCount(2, $pairs, 'each in-dir file pairs with the outside partner');
        $this->assertSame('src/payment/a.php', $pairs[0]['dir_file']);
        $this->assertSame('src/other/c.php', $pairs[0]['partner_file']);
        $this->assertSame('src/payment/b.php', $pairs[1]['dir_file']);
        $this->assertSame(['c-1'], $pairs[0]['shared_cluster_ids']);

        $this->assertSame([], $index->directoryPairsFromClusters('j1', 'src/nothere'));
    }

    public function testTagCensusAndHelperCohorts(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([
            self::cluster('c-1', [self::member('src/a.php', 1, 9, 'helper'), self::member('src/b.php', 1, 9, 'helper')], ['pattern_tags' => ['guard-clause', 'sql-builder']]),
            self::cluster('c-2', [self::member('src/a.php', 20, 25, 'helper'), self::member('src/c.php', 1, 4, 'other')], ['pattern_tags' => ['guard-clause']]),
        ]));

        $census = $index->tagCensus('j1');
        $this->assertSame('guard-clause', $census[0]['tag'], 'sorted by cluster count');
        $this->assertSame(2, $census[0]['cluster_count']);
        $this->assertSame(4, $census[0]['sites']);
        $this->assertSame(3, $census[0]['file_count']);
        $this->assertSame('sql-builder', $census[1]['tag']);

        $cohorts = $index->helperNameMatches('j1', 'helper');
        // c-1: two members named helper → cohort. c-2: one 'helper' member → below pair floor.
        $this->assertCount(1, $cohorts);
        $this->assertSame('c-1', $cohorts[0]['cluster_id']);
        $this->assertCount(2, $cohorts[0]['members']);

        // Qualified input still matches the bare member name.
        $this->assertCount(1, $index->helperNameMatches('j1', 'App\\Widget::helper'));
    }

    public function testForgetDropsEntry(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([]));
        $this->assertTrue($index->has('j1'));
        $index->forget('j1');
        $this->assertFalse($index->has('j1'));
        $this->assertSame(0, $index->count());
    }

    public function testTtlPurgeOnNextRetain(): void
    {
        $now = null;
        $index = new ReportIndex(static function () use (&$now): int {
            return $now;
        });
        $now = 1_000_000;
        $index->retain('old-job', self::report([]));
        $this->assertTrue($index->has('old-job'));

        $now += JobQueue::JOB_TTL_SECONDS + 1;
        $index->retain('new-job', self::report([]));

        $this->assertFalse($index->has('old-job'), 'TTL-expired entry purged on next retention');
        $this->assertTrue($index->has('new-job'));
    }

    public function testCapacityEvictsOldestFirst(): void
    {
        $index = $this->indexed();
        $ids = [];
        for ($i = 0; $i <= ReportIndex::MAX_INDEXED_JOBS; $i++) {
            $id = sprintf('job-%04d', $i);
            $ids[] = $id;
            $index->retain($id, self::report([]));
        }

        $this->assertSame(ReportIndex::MAX_INDEXED_JOBS, $index->count());
        $this->assertSame(1, $index->evictions());
        $this->assertFalse($index->has($ids[0]), 'oldest job displaced');
        $this->assertTrue($index->has($ids[count($ids) - 1]), 'newest survives');
    }

    public function testReRetainReplacesWithoutExtraEviction(): void
    {
        $index = $this->indexed();
        $index->retain('j1', self::report([self::cluster('c-1', [self::member('src/a.php', 1, 2)])]));
        $index->retain('j1', self::report([
            self::cluster('c-1', [self::member('src/a.php', 1, 2)]),
            self::cluster('c-2', [self::member('src/b.php', 1, 2)]),
        ]));

        $this->assertSame(1, $index->count());
        $this->assertSame(0, $index->evictions());
        $this->assertSame(2, $index->projection('j1')['meta']['retained']);
    }

    public function testClusterCapTrimsLowestImpactTail(): void
    {
        $index = $this->indexed();
        $clusters = [];
        for ($i = 0; $i < ReportIndex::MAX_CLUSTERS_PER_JOB + 5; $i++) {
            $clusters[] = self::cluster(
                'c-' . $i,
                [self::member('src/f' . $i . '.php', 1, 2, 'h')],
                ['impact' => $i * 1.0]
            );
        }
        $index->retain('big', self::report($clusters));

        $projection = $index->projection('big');
        $this->assertSame(ReportIndex::MAX_CLUSTERS_PER_JOB + 5, $projection['meta']['clusters_total']);
        $this->assertSame(ReportIndex::MAX_CLUSTERS_PER_JOB, $projection['meta']['retained']);
        $this->assertTrue($projection['meta']['truncated']);

        $keptIds = array_column($projection['clusters'], 'id');
        $this->assertNotContains('c-0', $keptIds, 'lowest-impact cluster trimmed');
        $this->assertContains('c-' . (ReportIndex::MAX_CLUSTERS_PER_JOB + 4), $keptIds, 'highest-impact cluster kept');
    }

    /**
     * shell-036 pin: the cap trim's stated contract is "nulls sort last
     * (lowest)" — a cluster row missing impact is trimmed BEFORE any
     * numeric-impact row. Four null-impact clusters ride among 5003
     * numeric ones (impacts 1.0 .. 5003.0); with the cap at 5000 the
     * seven trimmed rows must be exactly {the four nulls, c-1..c-3},
     * and survivors must be numeric-first in descending impact order.
     * The comparator's arg-order bug (cmpFloat called reversed but
     * internally ascending-null-last, landing nulls at the kept head)
     * is what this fixture holds shut.
     */
    public function testClusterCapTrimEvictsNullImpactBeforeNumericTail(): void
    {
        $index = $this->indexed();
        $clusters = [];
        for ($i = 1; $i <= ReportIndex::MAX_CLUSTERS_PER_JOB + 3; $i++) {
            $clusters[] = self::cluster(
                'c-' . $i,
                [self::member('src/f' . $i . '.php', 1, 2, 'h')],
                ['impact' => $i * 1.0]
            );
        }

        // Splice the null-impact rows through the input order so the
        // assertion cannot pass by accident of fixture position; usort
        // replaces order entirely, but mixing the input keeps the
        // fixture honest about what it pins.
        $nullClusters = [];
        foreach ([1, 2, 3, 4] as $n) {
            $nullClusters[] = self::cluster(
                'n-' . $n,
                [self::member('src/null' . $n . '.php', 1, 2, 'h')],
                ['impact' => null]
            );
        }
        foreach ([3, 1500, 3000, count($clusters) - 1] as $slot => $position) {
            array_splice($clusters, $position, 0, [$nullClusters[$slot]]);
        }

        $index->retain('mix', self::report($clusters));

        $projection = $index->projection('mix');
        $this->assertSame(ReportIndex::MAX_CLUSTERS_PER_JOB + 7, $projection['meta']['clusters_total']);
        $this->assertSame(ReportIndex::MAX_CLUSTERS_PER_JOB, $projection['meta']['retained']);
        $this->assertTrue($projection['meta']['truncated']);

        $keptIds = array_column($projection['clusters'], 'id');

        // Every null-impact row is in the trim tail — none survives.
        foreach (['n-1', 'n-2', 'n-3', 'n-4'] as $nullId) {
            $this->assertNotContains($nullId, $keptIds, 'null-impact row trimmed before any numeric row');
        }

        // The seven evictions are exactly the four nulls plus the three
        // lowest numerics; impact-4.0 is the floor of the survivors.
        $this->assertNotContains('c-1', $keptIds);
        $this->assertNotContains('c-2', $keptIds);
        $this->assertNotContains('c-3', $keptIds);
        $this->assertContains('c-4', $keptIds, 'lowest surviving impact is numeric (4.0)');
        $this->assertContains('c-' . (ReportIndex::MAX_CLUSTERS_PER_JOB + 3), $keptIds, 'highest-impact cluster kept');

        // Survivors are numeric-first in full descending impact order.
        $expected = [];
        for ($i = ReportIndex::MAX_CLUSTERS_PER_JOB + 3; $i >= 4; $i--) {
            $expected[] = 'c-' . $i;
        }
        $this->assertSame($expected, $keptIds, 'survivor order is numeric rows, descending impact');
    }

    /**
     * Direct cmpFloat unit coverage of the null ordering the docblock
     * contract promises (private static; reached via reflection per the
     * family's existing no-seam posture).
     */
    public function testCmpFloatOrdersNullsLastDescendingNumericsFirst(): void
    {
        $cmp = new ReflectionMethod(ReportIndex::class, 'cmpFloat');

        // Null vs numeric: null sorts last (lowest) in the trim order.
        $this->assertSame(-1, $cmp->invoke(null, 5.0, null), 'numeric precedes null');
        $this->assertSame(1, $cmp->invoke(null, null, 5.0), 'null follows numeric');
        $this->assertSame(0, $cmp->invoke(null, null, null), 'nulls compare equal');

        // Numeric vs numeric: descending — higher impact sorts first.
        $this->assertSame(-1, $cmp->invoke(null, 7.0, 2.0));
        $this->assertSame(1, $cmp->invoke(null, 2.0, 7.0));
        $this->assertSame(0, $cmp->invoke(null, 4.0, 4.0));

        // Numeric strings compare as floats.
        $this->assertSame(-1, $cmp->invoke(null, '10.5', '9'));
        $this->assertSame(1, $cmp->invoke(null, 9, '10.5'));

        // Non-numeric values are equal for this purpose.
        $this->assertSame(0, $cmp->invoke(null, 'abc', 'def'));
        $this->assertSame(0, $cmp->invoke(null, null, 'abc'));
    }

    public function testGarbagePayloadShapesDegradeToEmptyProjection(): void
    {
        $index = $this->indexed();
        $this->assertTrue($index->retain('weird', ['summary' => 'not-an-array', 'clusters' => ['nope', ['members' => 'also-nope']]]));
        $projection = $index->projection('weird');
        $this->assertSame([], $projection['summary']);
        $this->assertSame(1, $projection['meta']['clusters_total']);
        $this->assertSame(1, $projection['meta']['retained']);
        $this->assertSame([], $projection['clusters'][0]['members']);
        $this->assertNull($projection['meta']['files']);
        $this->assertSame([], $index->findClones('weird', 'src/a.php'));
    }
}
