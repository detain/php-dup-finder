<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * roster-S34 (fixes roster-009) — hermetic pins for the derived per-root
 * indexes: the two map laws (last-wins bySha, ascending raw-key byPath),
 * PARITY of every consumer answer between the historic stream form (the
 * seams' fallback derivation) and the shared-maps production form, the
 * memoization/per-run discipline of mapsFor, and the source-shape guards
 * that keep the per-member rebuild from silently returning.
 *
 * The end-to-end containment claim (verdicts + probe census byte-identical
 * over a full planted corpus) lives in tests/Integration/GitHistoryDerivedIndexE2ETest.php;
 * this file owns the shapes an E2E cannot: mixed postings with window
 * breaches, sha-miss legs (blame past the log's reach), alias-union
 * credits, member-less guards, and duplicate-sha last-wins.
 */
final class ClusterHistoryDerivedIndexTest extends TestCase
{
    private const SHA0 = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    private const SHA1 = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';
    private const SHA2 = 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3';
    private const SHA9 = 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4';

    private int $now;

    protected function setUp(): void
    {
        $this->now = \time();
    }

    // ------------------------------------------------------------------ the two map laws

    public function testDeriveMapsKeepsLastWinsAndAscendingRawKeys(): void
    {
        $log = [
            self::rec(self::SHA0, $this->now - 10, ['a.php', 'old.php']),
            self::rec(self::SHA1, $this->now - 5, ['b.php']),
            // a repeated sha (only reachable through a legacy cache
            // payload — the stream cannot do it): LAST wins, the exact
            // law the historic loneCommit loop applied.
            self::rec(self::SHA0, $this->now - 3, ['a.php', 'z.php']),
        ];
        $maps = self::deriveMaps($log);

        self::assertSame(2, $maps['bySha'][self::SHA0], 'duplicate sha keeps the LAST record (historic loop law)');
        self::assertSame(1, $maps['bySha'][self::SHA1]);
        self::assertSame([0, 2], $maps['byPath']['a.php'], 'postings ascend with the stream');
        self::assertSame([0], $maps['byPath']['old.php']);
        self::assertSame([2], $maps['byPath']['z.php']);
        self::assertArrayNotHasKey(self::SHA2, $maps['bySha']);

        // keys are VERBATIM spellings: C-quoted and raw non-ASCII coexist
        // as distinct keys, never decoded (roster-S29/S32 raw-key law of
        // the historic in_array preserved key-for-key).
        $quoted = self::deriveMaps([self::rec(self::SHA9, $this->now, ['"w\\303\\251.php"', 'über.php'])]);
        self::assertArrayHasKey('"w\\303\\251.php"', $quoted['byPath']);
        self::assertArrayHasKey('über.php', $quoted['byPath']);
        self::assertArrayNotHasKey('wé.php', $quoted['byPath'], 'the decoded spelling must NOT be a key');
    }

    // ------------------------------------------------------------------ loneCommit parity (fallback vs shared maps)

    /**
     * The fallback derivation (the seams' 4-arg shape) and the shared
     * production maps must answer IDENTICALLY on every arm: in-window
     * lone, window breach (time<cutoff), sha past the log's reach,
     * alias-union hit through an OLD path spelling, twin-touching
     * refusal, and the member-less guard.
     */
    public function testLoneCommitAnswersIdenticallyWithSharedMapsAndWithFallback(): void
    {
        $log = [
            self::rec(self::SHA0, $this->now - 10, ['a.php', 'old.php']),
            self::rec(self::SHA1, $this->now - 5, ['a.php', 'b.php']),
            self::rec(self::SHA2, $this->now - 400 * 86400, ['a.php']),
        ];
        $maps = self::deriveMaps($log);
        $aliasByRel = ['a.php' => ['a.php', 'old.php'], 'b.php' => ['b.php']];

        /** @var array<string, array<string,true>> $arms */
        $arms = [
            'lone-via-old-alias'  => [self::SHA0 => true],
            'not-lone-twin-touch' => [self::SHA1 => true],
            'window-breach-only'  => [self::SHA2 => true],
            'sha-miss-only'       => [self::SHA9 => true],
            'mixed-best'          => [self::SHA2 => true, self::SHA9 => true, self::SHA0 => true],
        ];
        foreach ($arms as $label => $blameShas) {
            $viaFallback = $this->loneCommit($log, 'a.php', $aliasByRel, $blameShas);
            $viaMaps     = $this->loneCommit($log, 'a.php', $aliasByRel, $blameShas, $maps);
            self::assertSame($viaFallback, $viaMaps, $label . ': production maps must equal the fallback answer');
        }

        // concrete expected answers (not just parity — the historic law):
        self::assertSame(self::SHA0, $this->loneCommit($log, 'a.php', $aliasByRel, [self::SHA0 => true], $maps)['sha'] ?? null,
            'alias-union: the record listing the OLD path is a hit for a.php');
        self::assertNull($this->loneCommit($log, 'a.php', $aliasByRel, [self::SHA1 => true], $maps),
            'twin-touching record must not crown a lone claim');
        self::assertNull($this->loneCommit($log, 'a.php', $aliasByRel, [self::SHA2 => true], $maps),
            'a commit before the cutoff is outside the window');
        self::assertNull($this->loneCommit($log, 'a.php', $aliasByRel, [self::SHA9 => true], $maps),
            'a sha past the log reach never lands in bySha');
        self::assertNull($this->loneCommit($log, 'a.php', $aliasByRel, [], $maps), 'member-less guard');
        self::assertNull($this->loneCommit(null, 'a.php', $aliasByRel, [self::SHA0 => true], $maps), 'log-null guard');
    }

    // ------------------------------------------------------------------ touches / logActivity

    public function testTouchesAndLogActivityMatchTheHistoricRelations(): void
    {
        $log = [
            self::rec(self::SHA0, $this->now - 10, ['a.php', 'old.php']),
            self::rec(self::SHA1, $this->now - 5, ['b.php']),
        ];
        $maps = self::deriveMaps($log);

        self::assertTrue($this->touches($maps['byPath'], ['a.php'], 0));
        self::assertTrue($this->touches($maps['byPath'], ['nope.php', 'old.php'], 0), 'alias-union hit through the second spelling');
        self::assertFalse($this->touches($maps['byPath'], ['a.php'], 1), 'index absent from the postings');
        self::assertFalse($this->touches($maps['byPath'], ['ghost.php'], 0), 'unknown alias key is an honest miss');

        self::assertTrue($this->logActivity($maps['byPath'], ['a.php' => ['a.php']]));
        self::assertTrue($this->logActivity($maps['byPath'], ['x.php' => ['old.php']]), 'activity via an alias spelling alone');
        self::assertFalse($this->logActivity($maps['byPath'], ['x.php' => ['gone.php']]), 'no postings = no activity');
        self::assertFalse($this->logActivity([], ['x.php' => ['a.php']]), 'empty window answers false');
    }

    // ------------------------------------------------------------------ coChange parity (fallback vs shared maps)

    public function testCoChangeAnswersIdenticallyWithSharedMapsAndWithFallback(): void
    {
        $log = [
            self::rec(self::SHA0, $this->now - 40, ['a.php', 'b.php']),
            self::rec(self::SHA1, $this->now - 30, ['b.php', 'c.php']),
            self::rec(self::SHA2, $this->now - 20, ['a.php', 'b.php', 'c.php']),
            self::rec(self::SHA9, $this->now - 10, ['a.php', 'b.php']),
        ];
        $maps        = self::deriveMaps($log);
        $aliasByRel  = [
            'a.php' => ['a.php'],
            'b.php' => ['b.php', 'bee.php'],   // second spelling participates in the postings
            'c.php' => ['c.php'],
        ];

        $viaFallback = $this->coChange($log, $aliasByRel);
        $viaMaps     = $this->coChange($log, $aliasByRel, $maps);
        self::assertSame($viaFallback, $viaMaps, 'maps form must equal the historic per-record walk');

        // concrete expectation under the historic law (verified by hand
        // against the stream): a-b share rec0/rec2/rec3 = 3, b-c share
        // rec1/rec2 = 2, a-c shares only rec2 = 1; the comparator is
        // times-desc then pair-asc.
        self::assertSame([
            ['a' => 'a.php', 'b' => 'b.php', 'times' => 3],
            ['a' => 'b.php', 'b' => 'c.php', 'times' => 2],
            ['a' => 'a.php', 'b' => 'c.php', 'times' => 1],
        ], $viaMaps);
    }

    public function testCoChangeAliasDoubleTouchCreditsOncePerRecord(): void
    {
        // one record lists BOTH spellings of the same member's alias set;
        // the historic walk could only ever answer true once per record
        // per rel (touches short-circuits) — the set-based touched-map must
        // NOT double-count it.
        $log = [
            self::rec(self::SHA0, $this->now - 10, ['a.php', 'a-old.php', 'b.php']),
        ];
        $aliasByRel = ['a.php' => ['a.php', 'a-old.php'], 'b.php' => ['b.php']];
        $rows = $this->coChange($log, $aliasByRel, self::deriveMaps($log));
        self::assertSame([['a' => 'a.php', 'b' => 'b.php', 'times' => 1]], $rows, 'one shared record = one credit, aliases collapsed');
    }

    public function testCoChangeEmptyWindowAndSingleRelAnswerEmpty(): void
    {
        $aliasByRel = ['a.php' => ['a.php']];
        self::assertSame([], $this->coChange([], $aliasByRel, self::deriveMaps([])));
        self::assertSame([], $this->coChange([self::rec(self::SHA0, $this->now, ['a.php'])], $aliasByRel));
    }

    // ------------------------------------------------------------------ mapsFor: memoized, per-root, instance-scoped

    public function testMapsForMemoizesPerRootAndIsInstanceScoped(): void
    {
        $logA = [self::rec(self::SHA0, $this->now - 10, ['a.php'])];
        $logB = [self::rec(self::SHA1, $this->now - 10, ['b.php'])];

        $analyzer = $this->analyzer();
        $this->seedLogMemo($analyzer, '/root-a', $logA);

        $first = $this->mapsFor($analyzer, '/root-a');
        self::assertNotNull($first);
        self::assertSame([0], $first['byPath']['a.php'] ?? [], 'maps derive from the memoized stream');

        // change the log memo under the SAME root: the maps memo must
        // keep answering the FIRST derivation (per-root per-run memo —
        // never re-derived, never a second probe).
        $this->seedLogMemo($analyzer, '/root-a', $logB);
        $second = $this->mapsFor($analyzer, '/root-a');
        self::assertSame($first, $second, 'mapsFor is memoized: the stream swap must not re-derive');

        // per-run scope: a fresh analyzer starts empty and derives from
        // ITS own log memo (no static survival across corpora).
        $fresh = $this->analyzer();
        $this->seedLogMemo($fresh, '/root-a', $logB);
        $freshMaps = $this->mapsFor($fresh, '/root-a');
        self::assertNotNull($freshMaps);
        self::assertNotSame($first['byPath'], $freshMaps['byPath'] ?? null, 'a new analyzer must not inherit the previous run’s maps');
        self::assertSame([0], $freshMaps['byPath']['b.php'] ?? [], 'the fresh analyzer derives from its own stream');

        $property = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'mapByRoot');
        self::assertFalse($property->isStatic(), 'the derived maps are instance state, never process-wide');
        self::assertSame([], $property->getValue($this->analyzer()), 'a fresh analyzer starts with no maps');

        // null memoizes exactly like logFor (leg-unavailable roots).
        $noRoot = $this->analyzer();
        $prop   = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'logByRepo');
        $prop->setValue($noRoot, ['/gone' => null]);
        self::assertNull($this->mapsFor($noRoot, '/gone'), 'a null leg memo answer maps to null maps');
        self::assertArrayHasKey('/gone', $prop->getValue($noRoot), 'sanity: null is a stored root');
    }

    // ------------------------------------------------------------------ source-shape guards

    public function testTheHistoricPerMemberRebuildIsGoneAndProductionPassesTheMaps(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Git/ClusterHistoryAnalyzer.php');

        self::assertFalse(
            str_contains($src, '$bySha[$record[\'sha\']] = $record;'),
            'the per-member record-valued rebuild must never return (roster-S34)',
        );
        self::assertTrue(
            str_contains($src, '$this->loneCommit($log, $rel, $aliasByRel, $shas, $maps)'),
            'analyzeCluster must hand the shared maps to every loneCommit',
        );
        self::assertTrue(
            str_contains($src, "'coChange' => \$log === null ? [] : \$this->coChange(\$log, \$aliasByRel, \$maps)"),
            'analyzeCluster must hand the shared maps to coChange',
        );
        self::assertTrue(
            str_contains($src, '$this->logActivity($maps[\'byPath\'], $aliasByRel)'),
            'logActivity must consume the postings map, not the record stream',
        );
        self::assertTrue(
            str_contains($src, '$this->mapsFor((string)$root)'),
            'analyzeCluster must derive the maps once per root beside logFor',
        );
        self::assertSame(
            4,
            substr_count($src, 'deriveMaps'),
            'exactly one definition + mapsFor + the two seam fallbacks — no hidden re-derivation sites',
        );
    }

    // ------------------------------------------------------------------ seams

    private function analyzer(): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(paths: ['/x'], exclude: [], history: true));
    }

    /** @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log */
    private function seedLogMemo(ClusterHistoryAnalyzer $analyzer, string $root, array $log): void
    {
        $property = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'logByRepo');
        $current  = $property->getValue($analyzer);
        $current[$root] = $log;
        $property->setValue($analyzer, $current);
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @param array<string, true> $blameShas
     * @param array{bySha: array<string, int>, byPath: array<string, list<int>>}|null $maps
     * @return array{sha: string, time: int, subject: string, fix: bool}|null
     */
    private function loneCommit(?array $log, string $rel, array $aliasByRel, array $blameShas, ?array $maps = null): ?array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'loneCommit');
        return $method->invoke($this->analyzer(), $log, $rel, $aliasByRel, $blameShas, $maps);
    }

    /**
     * @param array<string, list<int>>    $byPath
     * @param list<string>                $aliases
     */
    private function touches(array $byPath, array $aliases, int $index): bool
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'touches');
        return $method->invoke($this->analyzer(), $byPath, $aliases, $index);
    }

    /**
     * @param array<string, list<int>>    $byPath
     * @param array<string, list<string>> $aliasByRel
     */
    private function logActivity(array $byPath, array $aliasByRel): bool
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'logActivity');
        return $method->invoke($this->analyzer(), $byPath, $aliasByRel);
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @param array<string, list<string>> $aliasByRel
     * @param array{bySha: array<string, int>, byPath: array<string, list<int>>}|null $maps
     * @return list<array{a: string, b: string, times: int}>
     */
    private function coChange(array $log, array $aliasByRel, ?array $maps = null): array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'coChange');
        /** @var list<array{a: string, b: string, times: int}> $rows */
        $rows = $method->invoke($this->analyzer(), $log, $aliasByRel, $maps);
        return $rows;
    }

    /** @return array{bySha: array<string, int>, byPath: array<string, list<int>>}|null */
    private function mapsFor(ClusterHistoryAnalyzer $analyzer, string $root): ?array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'mapsFor');
        return $method->invoke($analyzer, $root);
    }

    /**
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @return array{bySha: array<string, int>, byPath: array<string, list<int>>}
     */
    private static function deriveMaps(array $log): array
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'deriveMaps');
        /** @var array{bySha: array<string, int>, byPath: array<string, list<int>>} $maps */
        $maps = $method->invoke(null, $log);
        return $maps;
    }

    /** @param list<string> $files @return array{sha: string, time: int, subject: string, files: list<string>} */
    private static function rec(string $sha, int $time, array $files): array
    {
        return ['sha' => $sha, 'time' => $time, 'subject' => 'S-' . substr($sha, 0, 4), 'files' => $files];
    }
}
