<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\BlameIndex;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S29 (fixes roster-021) — second belt: the log leg rides
 * `-c core.quotePath=false` against a REAL repository planted with one
 * non-ASCII twin, plus measured statements of the flag's boundary and of
 * the blame leg's lockstep.
 *
 * The fixture is the finding's fabrication shape: ONE commit touching
 * BOTH twins (ASCII name + umlaut name) under a fix-shaped subject —
 * the exact input that manufactures the false recent_lone_fix whenever
 * the two legs' spellings diverge. Measured on THIS host (git 2.43.0)
 * the pre-fix verdict still survived — blame's `filename`/`previous`
 * headers honour core.quotePath HERE and quoted the same bytes the log
 * quoted, so the quoted trailer became a compensating alias (mutation
 * reading: reverting the argv keeps this test GREEN — the cancellation
 * is real). That agreement is luck of the git build, not law: the raiser
 * verified unquoted blame headers on theirs (blame-quote independence =
 * the divergence the finding named: quoted record vs real-path seed
 * alias → touchedOther false → lone FABRICATED, co-change undercounted).
 * The flag ends the dependence: the record carries the disk-real bytes
 * that match the always-present seed alias on EVERY host. The
 * blame-lockstep test below pins the cancellation mechanism so a future
 * blame-leg sweep cannot silently re-couple the legs.
 *
 * The transport probe measures git's OWN quoting boundary so no pin
 * states a slogan: quotePath=false keeps non-ASCII paths as raw bytes
 * (the cured cohort — the only cohort once-021 raised), yet a TAB-named
 * path STILL prints quoted even under the flag. The control-byte family
 * is the NUL-frame roster's (roster-027) territory, not this cure's,
 * and parseLog carries no unquote leg — a "fixes all quoting" claim is
 * falsified by git semantics and stays falsified here.
 *
 * Blame's argv is deliberately NOT touched (the plan scopes the sweep to
 * the log leg; see impl report for the raiser-note disagreement).
 *
 * Harness laws inherited from GitHistoryCorrelationE2ETest: GIT_*_DATE
 * stamps in chronological order, -C-anchored git helper (cwd never
 * load-bearing), fresh throwaway cache dir, stdin discipline.
 */
final class GitHistoryQuotePathE2ETest extends TestCase
{
    private const REAL       = 'sümmary.php';          // raw UTF-8 bytes on disk
    private const QUOTED     = '"s\303\274mmary.php"'; // git's default quoting
    private const TAB_REAL   = "we\ttab.php";           // control byte: git still quotes
    private const TAB_QUOTED = '"we\ttab.php"';         // ... even under quotePath=false

    private string $tmp = '';
    private string $repo = '';
    private int $base = 0;
    private string $fixSha = '';

    protected function setUp(): void
    {
        if (!self::gitAvailable()) {
            self::markTestSkipped('git binary is required for the roster-S29 e2e fixture');
        }
        $this->tmp  = (string) realpath(sys_get_temp_dir()) . '/phpdup_s29_' . uniqid('t', true);
        $this->repo = $this->tmp . '/repo';
        mkdir($this->repo, 0o775, true);
        $this->base = time();
        $this->buildFixture();
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '') {
            self::removeDir($this->tmp);
        }
    }

    // ------------------------------------------------------------------ the analyzer surface

    public function testSharedFixCommitMovesTheNonAsciiTwinNoLoneVerdict(): void
    {
        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:    [$this->repo],
            exclude:  [],
            history:  true,
            cacheDir: $this->tmp . '/cache',
        ));
        $cluster = $this->twinCluster($this->repo . '/a.php', $this->repo . '/' . self::REAL);

        $history = $analyzer->correlate([$cluster]);
        self::assertCount(1, $history->rows);
        $row = $history->rows[0];

        // The roster-021 input shape, post-cure: the shared commit
        // registers BOTH twins under the disk-real bytes that the seed
        // alias always carries, so no member may claim it LONE. On this
        // host the pre-cure verdict survived only through blame's quoted
        // trailer compensating alias (see class docblock — the argv
        // mutation measured GREEN here); on a blame-unquoted host the
        // pre-cure stream fabricates recent_lone_fix, and the unit seam
        // pins that polarity permanently on synthetic streams
        // (ClusterHistoryQuotePathTest).
        self::assertSame('in_sync', $row['verdict']);
        self::assertNull($row['reason']);

        $byFile = [];
        foreach ($row['members'] as $member) {
            $byFile[$member['file']] = $member;
        }
        self::assertSame(['a.php', self::REAL], array_keys($byFile));
        foreach ($byFile as $file => $member) {
            self::assertNull($member['lone'], $file . ': a commit that moved the twin may never be published as lone');
            self::assertSame(substr($this->fixSha, 0, 12), $member['last_sha'], 'both twins answer with the shared fix commit');
            self::assertSame(gmdate('Y-m-d', $this->base - 30 * 86400), $member['last_date']);
        }

        self::assertSame(
            [['a' => 'a.php', 'b' => self::REAL, 'times' => 2]],
            $row['co_change'],
            'both shared commits (seed -90d, fix -30d) now count for the pair — the undercount half of roster-021 is dead',
        );

        // The user-visible false claim is dead at the finding venue too.
        $analyzer->annotateClusters([$cluster]);
        $codes = array_column($cluster->architecturalFindings, 'code');
        self::assertNotContains('history-lone-fix', $codes, 'the "Port the lone fix" WARNING may never fire on a commit that moved both twins');
    }

    // ------------------------------------------------------------------ the transport, measured

    public function testFlagArgvEmitsRawUtf8AndStillQuotesControlBytes(): void
    {
        // Mirrors the analyzer's argv shape (minus %ct detail): the SAME
        // command the log leg runs, measured on this git binary.
        $with = self::proc([
            'git', '-C', $this->repo,
            '-c', 'core.quotePath=false',
            'log', '-M', '--name-only',
            '--since=@' . ($this->base - 400 * 86400),
            '--format=%x1e%H %ct %s',
            '--',
        ]);
        self::assertStringContainsString("\n" . self::REAL . "\n", $with, 'the cured emission: the non-ASCII path arrives as the raw bytes that exist on disk');
        self::assertStringNotContainsString(self::QUOTED, $with, 'the octal-quoted legacy spelling is gone from the flagged stream');
        self::assertStringContainsString("\n" . self::TAB_QUOTED . "\n", $with, 'the honest boundary: quotePath=false does NOT unquote control bytes — git still quotes the tab name');
        self::assertStringNotContainsString("\n" . self::TAB_REAL . "\n", $with, 'a claim that the flag fixes ALL quoting would need this line — git semantics falsify it, and this pin keeps the claim honest');

        // And the flag is load-bearing on this host: without it, the very
        // same repository prints the legacy quoted umlaut again.
        $without = self::proc([
            'git', '-C', $this->repo,
            'log', '-M', '--name-only',
            '--since=@' . ($this->base - 400 * 86400),
            '--format=%x1e%H %ct %s',
            '--',
        ]);
        self::assertStringContainsString("\n" . self::QUOTED . "\n", $without, 'pre-cure emission reproduced — the argv gained the flag for a reason (anti-vacuity)');
        self::assertStringNotContainsString("\n" . self::REAL . "\n", $without, 'without the flag the raw spelling never appears');
    }

    // ------------------------------------------------------------------ lockstep of the blame leg

    public function testBlameHeadersRideTheSameQuotePathKnobMeasured(): void
    {
        // WHY the argv mutation measured GREEN on this host: blame's
        // `filename` trailer obeys core.quotePath HERE, so pre-cure
        // collectAliases() carried ['sümmary.php', '"s\303\274mmary.php"'] —
        // the quoted trailer was the compensating alias matching the
        // quoted record byte for byte. That is luck of this git build's
        // consistent honoring; the raiser's build (blame unquoted) leaves
        // the alias as ['sümmary.php'] against a quoted record — the
        // divergence that fabricates the lone verdict, dead post-cure
        // because the raw record matches the always-present seed alias.
        // Pinned so a future blame-leg sweep is a deliberate both-legs
        // change, never an accident of one -c.
        $rawIndex = BlameIndex::parse(self::proc([
            'git', '-C', $this->repo, 'blame', '--porcelain', '--', self::REAL,
        ]));
        self::assertNotNull($rawIndex);
        self::assertSame([self::QUOTED], $rawIndex->previousPaths, 'this host quotes the blame trailer without the flag — the compensating alias made visible');

        $flaggedIndex = BlameIndex::parse(self::proc([
            'git', '-C', $this->repo, '-c', 'core.quotePath=false', 'blame', '--porcelain', '--', self::REAL,
        ]));
        self::assertNotNull($flaggedIndex);
        self::assertSame([self::REAL], $flaggedIndex->previousPaths, 'blame speaks raw under the flag — the legs move together on this git');

        // Line attribution is flag-invariant: the cure never disturbs the
        // blame leg it did not touch.
        self::assertSame($rawIndex->lineSha, $flaggedIndex->lineSha);
    }

    // ------------------------------------------------------------------ fixture

    private function buildFixture(): void
    {
        $this->git(['-c', 'init.defaultBranch=main', 'init', '-q', $this->repo]);
        $this->git(['config', 'user.name', 'H']);
        $this->git(['config', 'user.email', 'h@t']);
        $this->git(['config', 'commit.gpgsign', 'false']);

        // 1) seed (-90d): the ASCII twin and the umlaut twin together.
        $body = $this->twinBody(100);
        file_put_contents("{$this->repo}/a.php", $body);
        file_put_contents("{$this->repo}/" . self::REAL, $body);
        $this->git(['add', '-A'], daysAgo: 90);
        $this->git(['commit', '-q', '-m', 'Seed shared formatter'], daysAgo: 90);

        // 2) the roster-021 commit (-30d): SAME edit to BOTH twins under a
        //    fix-shaped subject — the shared commit the quoted stream hid.
        $drifted = $this->twinBody(150);
        file_put_contents("{$this->repo}/a.php", $drifted);
        file_put_contents("{$this->repo}/" . self::REAL, $drifted);
        $this->git(['add', '-A'], daysAgo: 30);
        $this->git(['commit', '-q', '-m', 'Fix threshold rounding'], daysAgo: 30);
        $this->fixSha = trim($this->git(['rev-parse', 'HEAD']));

        // 3) control-byte witness (-10d): unique body, never a cluster
        //    member — it exists so the transport probe can measure git's
        //    quoting boundary without disturbing the analyzer fixture.
        file_put_contents("{$this->repo}/" . self::TAB_REAL, "<?php\nfunction s29_witness_odd_name(\$x) {\n    return \$x + 7;\n}\n");
        $this->git(['add', '-A'], daysAgo: 10);
        $this->git(['commit', '-q', '-m', 'Widen test surface'], daysAgo: 10);
    }

    /** The 8-line twin body; the embedded default makes the -30d drift REAL text. */
    private function twinBody(int $threshold): string
    {
        return "<?php\nfunction s29_twin(\$items, \$threshold = {$threshold}) {\n    \$total = 0;\n    foreach (\$items as \$item) {\n        \$total = \$total + \$item;\n    }\n    return \$total > \$threshold ? 1 : 0;\n}\n";
    }

    private function twinCluster(string $aPath, string $bPath): Cluster
    {
        $block = static fn(string $file): Block => new Block(
            $file,
            new LineRange(1, 8),
            'function',
            null,
            null,
            's29_twin',
            new \PhpParser\Node\Stmt\Nop(),
        );
        return new Cluster('s29-c1', [$block($aPath), $block($bPath)], 1.0, true);
    }

    // ------------------------------------------------------------------ helpers

    /** @param list<string> $argv */
    private function git(array $argv, ?int $daysAgo = null): string
    {
        $env = getenv();
        if ($daysAgo !== null) {
            $stamp = '@' . ($this->base - $daysAgo * 86400);
            $env['GIT_AUTHOR_DATE']    = $stamp;
            $env['GIT_COMMITTER_DATE'] = $stamp;
        }
        return self::proc(array_merge(['git', '-C', $this->repo], $argv), $env);
    }

    /**
     * @param list<string>        $argv
     * @param array<string,string>|false $env
     */
    private static function proc(array $argv, array|false $env = false): string
    {
        $proc = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env === false ? null : $env);
        self::assertIsResource($proc, 'child refused: ' . implode(' ', $argv));
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, implode(' ', $argv) . " => $code: $err");
        return $out;
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
        if (!is_resource($proc)) {
            return false;
        }
        // Drain BEFORE close (sibling law): a pipe closed under a
        // still-writing child earns SIGPIPE and a misleading exit code.
        stream_get_contents($p[1]);
        stream_get_contents($p[2]);
        fclose($p[1]);
        fclose($p[2]);
        return proc_close($proc) === 0;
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
