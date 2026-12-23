<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S27 (fixes roster-023) — relOf() guards its prefix.
 *
 * The historic body sliced strlen($root) bytes off $abs blindly. When
 * $abs did not carry the root prefix — a Windows-dialect root meeting a
 * backslashed abs, a symlink-resolved escape, or a plain sibling-name
 * collision ('/repo' vs '/repository/x.php') — the answer was a
 * byte-artifact dressed as a path ('itory/x.php', '', '.php'). It rode
 * into `git blame`, failed there, and the failure branch accused the —
 * genuinely TRACKED — member of untracked_files; wherever the artifact
 * did hit a path, the collectAliases seed and buildRow members[].file
 * published slice garbage. The guard answers null and callers route the
 * member to the EXISTING honest cross_repository_cluster bucket — the
 * notes() grammar already carries it, no new label dialect.
 *
 * The private seam is driven through reflection on purpose — the same
 * idiom as ClusterHistoryAnnotateTest's seedFacts: widening relOf to
 * public for a test would grow the surface this class's S28..S46 chain
 * builds behind, for zero product need.
 */
final class ClusterHistoryRelOfTest extends TestCase
{
    private string $tmp = '';

    protected function tearDown(): void
    {
        if ($this->tmp !== '') {
            self::removeDir($this->tmp);
        }
    }

    // ------------------------------------------------------------------ the guard seam

    public function testMatchingPrefixAnswersTheHistoricCleanRel(): void
    {
        self::assertSame('a.php', $this->relOf('/srv/repo', '/srv/repo/a.php'));
        self::assertSame('sub/deep/x.php', $this->relOf('/srv/repo', '/srv/repo/sub/deep/x.php'));
        // Drive-letter root and abs in the SAME dialect: a truth the
        // guard must let through unchanged.
        self::assertSame('src/a.php', $this->relOf('C:/repo', 'C:/repo/src/a.php'));
    }

    public function testMismatchedPrefixAnswersNullNeverSliceGarbage(): void
    {
        $mismatches = [
            'windows-dialect-root-vs-backslash-abs' => ['C:/repo', 'C:\\repo\\src\\a.php'],
            'backslash-root-vs-forward-abs'         => ['C:\\repo', 'C:/repo/src/a.php'],
            'symlink-resolved-escape'               => ['/a/repo', '/tmp/outside/x.php'],
            // Pre-fix the blind slice READ THIS AS A PATH: 'sitory/x.php'.
            'sibling-prefix-collision'              => ['/repo', '/repository/x.php'],
            'abs-equals-root'                       => ['/srv/repo', '/srv/repo'],
            // Pre-fix this shape manufactured the empty-string seed that
            // corrupted $aliasByRel[''].
            'abs-shorter-than-root'                 => ['/very/long/root', '/x.php'],
        ];
        foreach ($mismatches as $label => [$root, $abs]) {
            self::assertNull(
                $this->relOf($root, $abs),
                $label . ': the guard must answer null, never a slice artifact',
            );
        }
    }

    public function testGuardedRelsRoundTripTheAbsWithNoSeparatorRemnant(): void
    {
        foreach ([['/srv/repo', '/srv/repo/a.php'], ['/srv/repo', '/srv/repo/d/e/f.php']] as [$root, $abs]) {
            $rel = $this->relOf($root, $abs);
            self::assertIsString($rel);
            self::assertMatchesRegularExpression('#^[^/]#', $rel, 'an emitted rel is rooted, never separator-led');
            self::assertSame($abs, $root . '/' . $rel, 'what passed the guard composes back exactly');
        }
    }

    public function testSlashDialectInputsKeepTheLeadingCollapseAndInteriorByteIdentity(): void
    {
        // roster-S46 battery, relOf's input leg (roster-023 family): the
        // guard's PASSING branch is ltrim(substr(...),'/') — a doubled
        // separator at the join collapses (git pathspecs reject a
        // separator-led rel), while interior doubles stay byte-identical
        // (git resolves them; inventing a normalisation here would move
        // bytes the historic clean-rel path never moved). And a
        // trailing-separator root is a dialect mismatch BY THE GUARD:
        // str_starts_with($abs, $root.'/') demands '/repo//' at the join
        // and answers null — never a rel with a leading hole.
        self::assertSame('a.php', $this->relOf('/srv/repo', '/srv/repo//a.php'), 'leading double separator collapses onto the rooted rel');
        self::assertSame('sub//deep/x.php', $this->relOf('/srv/repo', '/srv/repo/sub//deep/x.php'), 'interior doubles ride as data — byte-identity of the passing branch');
        self::assertNull($this->relOf('/srv/repo/', '/srv/repo/a.php'), 'a trailing-separator root meets the guard, not a slice artifact');
    }

    // ------------------------------------------------------------------ the cascade, dead

    public function testMismatchedMemberRoutesToHonestBucketNotUntrackedCascade(): void
    {
        [$dir, $aPath, $bPath] = $this->twinPair();

        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$dir],
            exclude:  [],
            history:  true,
            cacheDir: $this->scratch('cache-mismatch'),
        ));

        // Seed the repo resolution with the bug's shape — a root the
        // members do NOT live under (Windows dialect, fixture-free and
        // deterministic). resolveRepo answers it verbatim (cache check
        // first), so blame never even runs.
        $seed = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'repoByDir');
        $seed->setValue($analyzer, [$dir => ['root' => 'C:/repo', 'head' => str_repeat('f', 40)]]);

        $history = $analyzer->correlate([$this->twinCluster($aPath, $bPath)]);

        self::assertCount(1, $history->rows);
        $row = $history->rows[0];
        self::assertSame('unmeasurable', $row['verdict']);
        self::assertSame(
            'cross_repository_cluster',
            $row['reason'],
            'the honest bucket answers — the historic false untracked_files cascade is dead',
        );
        self::assertSame([], $row['members'], 'buildRow corruption dead: no member path is published for a bucketed cluster');
        self::assertSame([], $row['co_change']);

        $joined = implode("\n", $history->notes);
        self::assertStringContainsString('mix members from different repositories', $joined, 'the existing notes() grammar carries the honest bucket');
        self::assertStringNotContainsString('untracked', $joined, 'tracked members must never be accused of being untracked');

        // The exact byte-artifact the blind slice would have manufactured
        // for this abs exists nowhere in what was emitted.
        $garbage = ltrim(substr($aPath, strlen('C:/repo')), '/');
        self::assertNotSame($aPath, $garbage, 'the computed artifact must genuinely differ or the pin is vacuous');
        self::assertStringNotContainsString(
            $garbage,
            (string) json_encode([$history->rows, $history->notes], JSON_THROW_ON_ERROR),
        );
    }

    public function testGenuineUntrackedMemberStillAnswersTheUntrackedBucket(): void
    {
        [$dir, $aPath, $bPath] = $this->twinPair();

        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$dir],
            exclude:  [],
            history:  true,
            cacheDir: $this->scratch('cache-untracked'),
        ));

        // Prefix HOLDS (root = the members' own directory), so the
        // guard passes an honest rel and blame really runs — against a
        // non-repository, which legitimately fails. The roster-023 cure
        // may not hijack this branch: the accusation here is TRUE.
        $seed = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'repoByDir');
        $seed->setValue($analyzer, [$dir => ['root' => $dir, 'head' => str_repeat('e', 40)]]);

        $history = $analyzer->correlate([$this->twinCluster($aPath, $bPath)]);

        self::assertSame('unmeasurable', $history->rows[0]['verdict']);
        self::assertSame('untracked_files', $history->rows[0]['reason'], 'the guard must not swallow genuine blame failures');
        $joined = implode("\n", $history->notes);
        self::assertStringContainsString('untracked members', $joined);
        self::assertStringNotContainsString('different repositories', $joined);
    }

    // ------------------------------------------------------------------ helpers

    private function relOf(string $root, string $abs): ?string
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'relOf');
        return $method->invoke(
            new ClusterHistoryAnalyzer(new Config(paths: ['/x'], exclude: [], history: true)),
            $root,
            $abs,
        );
    }

    /** @return array{0:string, 1:string, 2:string} [dir, aPath, bPath] */
    private function twinPair(): array
    {
        $dir = $this->scratch('members');
        $twin = "<?php\nfunction s27_twin(\$x) {\n    \$s = 0;\n    for (\$i = 0; \$i < \$x; \$i++) {\n        \$s = \$s + \$i;\n    }\n    return \$s;\n}\n";
        $a = $dir . '/a.php';
        $b = $dir . '/b.php';
        file_put_contents($a, $twin);
        file_put_contents($b, $twin);
        return [$dir, $a, $b];
    }

    private function twinCluster(string $aPath, string $bPath): Cluster
    {
        $block = static fn(string $file): Block => new Block(
            $file,
            new LineRange(1, 7),
            'function',
            null,
            null,
            's27_twin',
            new \PhpParser\Node\Stmt\Nop(),
        );
        return new Cluster('s27-c1', [$block($aPath), $block($bPath)], 1.0, true);
    }

    private function scratch(string $name): string
    {
        if ($this->tmp === '') {
            $base = sys_get_temp_dir() . '/phpdup_s27_' . uniqid('t', true);
            mkdir($base, 0o775, true);
            $this->tmp = (string) realpath($base);
        }
        $path = $this->tmp . '/' . $name;
        if (!is_dir($path)) {
            mkdir($path, 0o775, true);
        }
        return $path;
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
