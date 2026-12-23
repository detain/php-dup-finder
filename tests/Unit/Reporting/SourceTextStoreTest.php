<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Reporting\DiffReporter;
use Phpdup\Reporting\HtmlReporter;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\RefactorPatchReporter;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Util\LineRange;

/**
 * output-038: the shared per-run source-text store — one read path, an
 * honest unavailable posture, and FileScanner-style root confinement on
 * the READ side (the durable fix behind the FOLLOW_SYMLINKS root-cause row
 * the shell group shares with output-010). output-009 extends the
 * confinement to literal (identity-realpath) out-of-root paths when roots
 * are configured — the cache-replay / hand-built-block threat class.
 * output-030 revalidation law: the mtime/size triple is memoized per file
 * per stamp generation (store lifetime, subdivided by beginSection()), so
 * a cache hit costs zero syscalls; the pins below ride the statCount()
 * seam the same way the read pins ride readCount().
 */
final class SourceTextStoreTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-store-' . uniqid('', true);
        mkdir($this->tmp . '/root', 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmp);
    }

    public function testRepeatedLookupsReadOnceAndAnswerTheSameLines(): void
    {
        $file = $this->tmp . '/root/a.php';
        file_put_contents($file, "<?php\nalpha\nbravo\n");
        $store = new SourceTextStore([$this->tmp . '/root']);

        $first  = $store->lines($file);
        $second = $store->lines($file);

        $this->assertSame(['<?php', 'alpha', 'bravo', ''], $first);
        $this->assertSame($first, $second);
        $this->assertSame(1, $store->readCount(), 'cache hit must not re-read the tree');
        $this->assertSame(1, $store->statCount(), 'output-030: the second hit rides the memo — one triple per file per generation');
        $this->assertNull($store->reason($file));
        $this->assertSame([], $store->skipNotes());
    }

    public function testModifiedFileIsRevalidatedBySizeThenByMtime(): void
    {
        $file  = $this->tmp . '/root/m.php';
        $store = new SourceTextStore([$this->tmp . '/root']);

        file_put_contents($file, "<?php\nfirst\n");
        $this->assertSame(['<?php', 'first', ''], $store->lines($file));

        // output-030 disclosed trade: an edit INSIDE the live generation is
        // not caught by the next hit — the memoized stamp keeps answering
        // the cached lines until the generation ends at beginSection()
        // (or at the store's lifetime boundary, the production seam).
        file_put_contents($file, "<?php\nsecond-longer\n");
        $this->assertSame(['<?php', 'first', ''], $store->lines($file),
            'same-generation memo answers from the cached stamp (documented posture, not a bug)');
        $this->assertSame(1, $store->readCount());

        // Generation ends → size moved → the re-cost stamp differs → re-read.
        $store->beginSection();
        $this->assertSame(['<?php', 'second-longer', ''], $store->lines($file));
        $this->assertSame(2, $store->readCount());

        // Same size ('second-XXXXXX' is as long as 'second-longer'),
        // different bytes: only the mtime arm can catch this one.
        file_put_contents($file, "<?php\nsecond-XXXXXX\n");
        touch($file, time() + 10);
        $store->beginSection();
        $this->assertSame(['<?php', 'second-XXXXXX', ''], $store->lines($file));
        $this->assertSame(3, $store->readCount(), 'equal-size edits must not be served stale across a generation');
    }

    /**
     * output-030 (O-26) stat-count pin: the report storm (one file served
     * to many clusters across many surfaces) paid a full revalidation
     * triple per cache hit; the per-generation memo drops that to exactly
     * one triple per file per generation. Crossing the seam re-costs one
     * triple per file — the line cache itself survives, so revalidation
     * stays a stat, never a read.
     */
    public function testStatRevalidationCostsOneTriplePerFilePerGeneration(): void
    {
        $root = $this->tmp . '/root';
        $a    = $root . '/s1.php';
        $b    = $root . '/s2.php';
        file_put_contents($a, "<?php\nalpha\n");
        file_put_contents($b, "<?php\nbravo\n");
        $store = new SourceTextStore([$root]);

        for ($i = 0; $i < 12; $i++) {
            $this->assertNotNull($store->lines($i % 2 === 0 ? $a : $b));
        }
        $this->assertSame(2, $store->readCount(), 'a hit must never re-read the tree');
        $this->assertSame(2, $store->statCount(), 'twelve hits over two files = two triples, not twelve');

        $store->beginSection();
        for ($i = 0; $i < 12; $i++) {
            $this->assertNotNull($store->lines($i % 2 === 0 ? $a : $b));
        }
        $this->assertSame(2, $store->readCount(), 'the line cache rides across the seam — unchanged files are re-stamped, not re-read');
        $this->assertSame(4, $store->statCount(), 'the fresh generation re-costs exactly one triple per file');
    }

    public function testMissingFileIsHonestAndNegativelyCached(): void
    {
        $file  = $this->tmp . '/root/gone.php';
        $store = new SourceTextStore([$this->tmp . '/root']);

        $this->assertNull($store->lines($file));
        $this->assertSame(SourceTextStore::REASON_MISSING, $store->reason($file));
        $this->assertNull($store->lines($file));
        $this->assertSame(0, $store->readCount(), 'a failed read is negative-cached, never retried per lookup');
        $this->assertSame(1, $store->statCount(), 'output-030: the null stamp memoizes too — the repeat hit pays no second triple');
        $this->assertSame([], $store->skipNotes(), 'plain absence is informative silence, not a skip note');

        // If the tree state changes underneath, the negative cache ages out
        // at the next generation boundary (output-030: within a live
        // generation the memoized null stamp honestly keeps answering null).
        file_put_contents($file, "<?php\nnow-here\n");
        $this->assertNull($store->lines($file), 'same-generation memo keeps the negative answer');
        $store->beginSection();
        $this->assertSame(['<?php', 'now-here', ''], $store->lines($file));
        $this->assertNull($store->reason($file));
    }

    public function testUnreadableFileEarnsTheSkipNote(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads anything; the unreadable posture is untestable here');
        }
        $file = $this->tmp . '/root/locked.php';
        file_put_contents($file, "<?php\nsecret\n");
        chmod($file, 0o000);
        $store = new SourceTextStore([$this->tmp . '/root'], warnOnSkip: false);
        try {
            $this->assertNull($store->lines($file));
            $this->assertSame(SourceTextStore::REASON_UNREADABLE, $store->reason($file));
            $this->assertSame(
                ["skipped unreadable path {$file} (unreadable)"],
                $store->skipNotes(),
                'FileScanner skipNotes() dialect, one note per tree state',
            );
            $this->assertNull($store->lines($file));
            $this->assertCount(1, $store->skipNotes(), 'negative cache must not re-note the same refusal');
        } finally {
            chmod($file, 0o644);
        }
    }

    public function testSymlinkDivergenceFromScanRootIsRefusedAndNoted(): void
    {
        $root   = $this->tmp . '/root';
        $secret = $this->tmp . '/outside/secret.php';
        mkdir(dirname($secret), 0o775, true);
        file_put_contents($secret, "<?php\nplanted-content\n");
        $link = $root . '/link.php';
        symlink($secret, $link);

        $store = new SourceTextStore([$root], warnOnSkip: false);
        $this->assertNull($store->lines($link));
        $this->assertSame(SourceTextStore::REASON_ESCAPE, $store->reason($link));
        $this->assertSame(
            ["skipped symlinked path {$link} (target escapes the scan root)"],
            $store->skipNotes(),
        );
        $this->assertNull($store->lines($link));
        $this->assertCount(1, $store->skipNotes(), 'the refusal is negative-cached like any other');
    }

    public function testLibraryModeWithoutRootsProceedsUnconfined(): void
    {
        $secret = $this->tmp . '/outside/secret2.php';
        mkdir(dirname($secret), 0o775, true);
        file_put_contents($secret, "<?php\nplain-content\n");
        $link = $this->tmp . '/root/link2.php';
        symlink($secret, $link);

        $store = new SourceTextStore([], warnOnSkip: false);
        $this->assertSame(['<?php', 'plain-content', ''], $store->lines($link), 'roots empty = confinement undecidable, reads proceed');
        $this->assertSame([], $store->skipNotes());
    }

    public function testCanonicalLiteralOutsideEveryRootIsRefusedAndNoted(): void
    {
        $root = $this->tmp . '/root';
        // The /etc/passwd shape under a temp-root fixture: an existing
        // absolute path already in canonical form (identity-realpath, no
        // link in its chain) sitting outside every configured root — the
        // class a cluster-cache replay or a hand-built library block
        // carries. output-009: divergence is no longer the trigger.
        $outside = $this->tmp . '/outside.php';
        file_put_contents($outside, "<?php\nprivate-content\n");
        $this->assertSame($outside, realpath($outside), 'fixture: path is identity-realpath');

        $store = new SourceTextStore([$root], warnOnSkip: false);
        $this->assertNull($store->lines($outside));
        $this->assertSame(SourceTextStore::REASON_ESCAPE, $store->reason($outside));
        $this->assertSame(0, $store->readCount(), 'the refusal lands before any read — no content is ever slurped');
        $this->assertSame(
            ["skipped out-of-root path {$outside} (target escapes the scan root)"],
            $store->skipNotes(),
            'the sink carries the refusal note and nothing else',
        );

        $this->assertNull($store->lines($outside));
        $this->assertCount(1, $store->skipNotes(), 'the refusal is negative-cached like any other');
    }

    public function testCanonicalLiteralInsideAnyConfiguredRootReadsNormally(): void
    {
        // Contrast case for output-009: the same canonical-literal shape
        // INSIDE a root is what the walk itself emits and must read
        // untouched; with several roots, containment in ANY root admits.
        $rootA = $this->tmp . '/root';
        $rootB = $this->tmp . '/other';
        mkdir($rootB, 0o775, true);
        $insideA = $rootA . '/a.php';
        $insideB = $rootB . '/b.php';
        file_put_contents($insideA, "<?php\nalpha\n");
        file_put_contents($insideB, "<?php\nbeta\n");

        $store = new SourceTextStore([$rootA, $rootB], warnOnSkip: false);
        $this->assertSame(['<?php', 'alpha', ''], $store->lines($insideA));
        $this->assertSame(['<?php', 'beta', ''], $store->lines($insideB));
        $this->assertSame([], $store->skipNotes());
        $this->assertSame(2, $store->readCount());
    }

    public function testDanglingSymlinkRefusesWithUnresolvedReason(): void
    {
        $root = $this->tmp . '/root';
        $link = $root . '/dangling.php';
        symlink($this->tmp . '/nowhere.php', $link);

        $store = new SourceTextStore([$root], warnOnSkip: false);
        $this->assertNull($store->lines($link));
        $this->assertSame(SourceTextStore::REASON_UNRESOLVED, $store->reason($link));
        $this->assertSame(["skipped symlinked path {$link} (target does not resolve)"], $store->skipNotes());
    }

    public function testLinkIntoRootItselfReentersAndIsRefused(): void
    {
        $root = $this->tmp . '/root';
        mkdir($root . '/sub', 0o775, true);
        $link = $root . '/sub/self.php';
        symlink($root, $link);

        $store = new SourceTextStore([$root], warnOnSkip: false);
        $this->assertNull($store->lines($link));
        $this->assertSame(SourceTextStore::REASON_REENTER, $store->reason($link));
    }

    public function testSymlinkToInRootTargetStillReads(): void
    {
        $root = $this->tmp . '/root';
        file_put_contents($root . '/real.php', "<?php\nfine\n");
        $link = $root . '/alias.php';
        symlink($root . '/real.php', $link);

        $store = new SourceTextStore([$root], warnOnSkip: false);
        // The link target resolves inside the same root → the read proceeds
        // (shell-006 equivalence: links to in-root targets keep working).
        $this->assertSame(['<?php', 'fine', ''], $store->lines($link));
        $this->assertSame([], $store->skipNotes());
    }

    public function testOneReadPerFileAcrossAllFourSurfacesOverThirtyClusters(): void
    {
        $root = $this->tmp . '/root';
        $paths = [];
        for ($i = 0; $i < 6; $i++) {
            $p = $root . "/f{$i}.php";
            file_put_contents($p, "<?php\nfunction dup() { return {$i}; }\n");
            $paths[] = $p;
        }

        // 30 clusters, each spanning all six files — the re-read storm
        // output-016 measured as "file in 30 clusters re-read 30x".
        $clusters = [];
        for ($c = 0; $c < 30; $c++) {
            $members = [];
            foreach ($paths as $i => $p) {
                $members[] = $this->block($p, 2, 2, "dup-{$i}");
            }
            $cluster     = new Cluster("C-{$c}", $members, 0.95, false);
            $cluster->signature = 'function dup(): int';
            $clusters[]  = $cluster;
        }
        $report = new Report(
            files: 6, blocks: 180, parseErrors: 0,
            clusters: $clusters, config: Config::defaults([$root]),
        );

        $store = new SourceTextStore([$root]);
        $out   = $this->tmp . '/out';
        (new DiffReporter($store))->writeDir($report, $out . '/diff');
        (new DiffReporter($store))->writePatch($report, $out . '/all.patch');
        (new RefactorPatchReporter($store))->writeTo($report, $out . '/patches');
        (new HtmlReporter($store))->writeTo($report, $out . '/html');
        (new JsonReporter($store))->writeTo($report, $out . '/report.json');

        $this->assertSame(6, $store->readCount(), 'six distinct files = six reads, not 180 member slots × surfaces');
        $this->assertSame(6, $store->statCount(),
            'output-030: 900+ member-slot lookups over six files = six stat triples in one generation');

        $json = json_decode((string)file_get_contents($out . '/report.json'), true);
        $this->assertIsArray($json);
        $this->assertCount(30, $json['clusters']);
        foreach ($json['clusters'] as $payload) {
            $this->assertStringNotContainsString('<source unavailable', (string)($payload['source']['text'] ?? ''));
        }
    }

    public function testPlaceholderDialectNeverReappearsInAnySurfaceOutput(): void
    {
        $root = $this->tmp . '/root';
        $good = $root . '/good.php';
        file_put_contents($good, "<?php\nfunction m() { return 1; }\n");
        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0,
            clusters: [new Cluster('PX', [$this->block($good, 2, 2), $this->block($root . '/absent.php', 2, 2)], 1.0, false)],
            config: Config::defaults([$root]),
        );

        $out   = $this->tmp . '/px';
        $store = new SourceTextStore([$root], warnOnSkip: false);
        (new DiffReporter($store))->writePatch($report, $out . '.patch');
        (new HtmlReporter($store))->writeTo($report, $out . '-html');

        $diff = (string)file_get_contents($out . '.patch');
        $html = implode('', array_map(
            static fn(string $f): string => (string)file_get_contents($f),
            glob($out . '-html/*.html') ?: [],
        ));

        foreach (['diff' => $diff, 'html' => $html] as $surface => $body) {
            $this->assertStringNotContainsString('<source unavailable', $body, "{$surface} carries no placeholder text");
            $this->assertStringNotContainsString('<unreadable', $body, "{$surface} carries no placeholder text");
        }
        $this->assertStringContainsString('#   source not read (file not present)', $diff);
        // E-36 (once-102): the HTML leg of the unfetched posture is now the
        // human-voice badge, not the bracketed internal token.
        $this->assertStringContainsString('<span class="badge unfetched">Source not read: file not present</span>', $html);
    }

    private function block(string $file, int $start, int $end, ?string $name = null): Block
    {
        $stmts = (new AstParser())->parseCode(is_file($file) ? (string)file_get_contents($file) : '<?php $x;');
        return new Block(
            file: $file,
            range: new LineRange($start, $end),
            kind: 'function',
            namespace: null, class: null,
            name: $name ?? 'm',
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
            is_link($p) ? @unlink($p) : (is_dir($p) ? $this->rrmdir($p) : @unlink($p));
        }
        @rmdir($dir);
    }
}
