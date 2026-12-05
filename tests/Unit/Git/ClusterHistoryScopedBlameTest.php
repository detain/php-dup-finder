<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Git;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\BlameIndex;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\GitCli;
use Phpdup\Git\HistoryCache;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S41 (fixes roster-010) — the blame capture rides `-L` windows:
 * the merged envelope of a file's member spans, keyed by its digest.
 *
 * Contract pins, each against a REAL planted git repo (hermetic, /dev/shm
 * scratch, day-portable: every stamp is now-relative or absent, never a
 * fixed 12-hex under a moving clock):
 *  - the stored run map covers the envelope and nothing else (the -L
 *    reached argv — an unscoped capture would blame the whole file);
 *  - a member-span change moves the envelope digest, so the stale slice
 *    misses cleanly and a fresh scoped blame answers the new window;
 *  - rename aliases survive scoping: porcelain prints a commit's metadata
 *    at its FIRST occurrence, and the consulted shas' first occurrences
 *    ride inside their windows (the header-riding law, proven here with a
 *    real `git mv`);
 *  - full-vs-scoped agreement: for windows both modes answer, lastTouch
 *    and commitsInRange are equal — scoping trades width, never truth;
 *  - the 124 salvage gate answers window-complete streams (roster-S26's
 *    value-returning leg) and refuses partial ones, storing nothing.
 *
 * The verdict canaries for the shipped scoping (in_sync under a rename,
 * recent_lone_fix, long_drifted, untracked) live in the integration
 * suite's GitHistoryCorrelationE2ETest, which this lane keeps green.
 */
final class ClusterHistoryScopedBlameTest extends TestCase
{
    /** @var list<string> */
    private array $cleanUp = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        if (!self::gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanUp as $dir) {
            $this->removeDir($dir);
        }
        $this->cleanUp = [];
    }

    // ------------------------------------------------------------------ window proof

    public function testStoredRunMapCoversExactlyTheMemberEnvelope(): void
    {
        $repo  = $this->repoWithPair(40);
        $cache = $this->cacheDir();

        [, $history] = $this->correlatePair($repo, $cache, 5, 8);
        self::assertSame('in_sync', $history->rows[0]['verdict'], 'the scoped run answers the same verdict the whole-file run did');

        $blobs = glob($cache . '/history/blame/*.json') ?: [];
        self::assertCount(2, $blobs, 'one scoped entry per member file');
        $head = GitCli::headSha($repo);
        self::assertIsString($head);
        $reader = new HistoryCache($cache);
        foreach (['a.php', 'b.php'] as $rel) {
            $key = $reader->blameKey($head, $repo . '/' . $rel, hash('sha256', '5,8'));
            $idx = $reader->loadBlame($key, $head, $rel, (string) sha1_file($repo . '/' . $rel));
            self::assertNotNull($idx, 'the envelope digest is the key\'s third leg — the scoped entry replays');
            $lines = array_keys($idx->lineMap());
            sort($lines);
            self::assertSame(range(5, 8), $lines, 'runs answer exactly the envelope — the -L reached argv (unscoped would blame all 40 lines)');
        }
        foreach ($blobs as $blob) {
            self::assertSame(1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{64}-[0-9a-f]{64}\.json$/', basename($blob)), 'three-leg names on disk');
        }
    }

    // ------------------------------------------------------------------ invalidation

    public function testEnvelopeChangeMissesStaleScopeAndReanswersFresh(): void
    {
        $repo  = $this->repoWithPair(40);
        $cache = $this->cacheDir();

        $this->correlatePair($repo, $cache, 5, 8);
        $head   = GitCli::headSha($repo);
        self::assertIsString($head);
        $reader = new HistoryCache($cache);

        // Door leg, before any re-run: the wider envelope has NO entry —
        // the 5-8 capture may not answer the 5-20 question (miss cleanly,
        // never hand back a stale slice).
        $wider = fn (HistoryCache $r): ?BlameIndex => $r->loadBlame(
            $r->blameKey($head, $repo . '/a.php', hash('sha256', '5,20')),
            $head,
            'a.php',
            (string) sha1_file($repo . '/a.php'),
        );
        self::assertNull($wider($reader), 'no entry exists for an envelope that was never captured');

        // The member spans move: the analyzer re-pays a FRESH scoped blame
        // under the new digest; both envelopes now coexist, each honest.
        [, $history] = $this->correlatePair($repo, $cache, 5, 20);
        self::assertSame('in_sync', $history->rows[0]['verdict']);
        self::assertCount(4, glob($cache . '/history/blame/*.json') ?: [], 'both envelopes coexist under their own digests');

        $fresh = $wider(new HistoryCache($cache));
        self::assertNotNull($fresh, 'the fresh scoped capture answers the widened envelope');
        self::assertNotNull($fresh->lastTouch(9, 20), 'lines beyond the old envelope are answered — no truncated slice, no whole-file over-pay');
        $old = (new HistoryCache($cache))->loadBlame(
            (new HistoryCache($cache))->blameKey($head, $repo . '/a.php', hash('sha256', '5,8')),
            $head,
            'a.php',
            (string) sha1_file($repo . '/a.php'),
        );
        self::assertNotNull($old, 'the narrow entry survives under its own key (append-only domain)');
        $narrow = array_keys($old->lineMap());
        self::assertTrue(array_reduce($narrow, static fn (bool $c, int $l): bool => $c && $l >= 5 && $l <= 8, true), 'and it never grew beyond the envelope it was asked for');
    }

    // ------------------------------------------------------------------ rename

    public function testRenameAliasRidesTheWindowedHeaders(): void
    {
        $repo = $this->scratch();
        mkdir($repo, 0o700, true);
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($repo);
        $twin = "<?php\n\$x = 1;\n\$v = 3;\n\$y = 4;\nreturn \$v;\n";
        file_put_contents($repo . '/a.php', $twin);
        file_put_contents($repo . '/c.php', $twin);
        $this->gitIn($repo, ['add', '-A']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'Seed twin pair']);
        // Tweak BOTH twins' line 3 in one commit, BEFORE the rename.
        file_put_contents($repo . '/a.php', str_replace('$v = 3;', '$v = 30;', $twin));
        file_put_contents($repo . '/c.php', str_replace('$v = 3;', '$v = 30;', $twin));
        $this->gitIn($repo, ['add', '-A']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'Tweak line three']);
        // A pure rename commit: owns no lines, but moves the path.
        $this->gitIn($repo, ['mv', 'a.php', 'b.php']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'Rename a to b']);

        // Index-level pin: the scoped window-line capture still carries the
        // OLD path through the tweak commit's first-occurrence header.
        [$scopedOut, , $scopedCode] = GitCli::run(['git', '-C', $repo, 'blame', '--porcelain', '-L', '3,3', '--', 'b.php']);
        self::assertSame(0, $scopedCode);
        $scoped = BlameIndex::parse($scopedOut);
        self::assertNotNull($scoped);
        [$fullOut, , $fullCode] = GitCli::run(['git', '-C', $repo, 'blame', '--porcelain', '--', 'b.php']);
        self::assertSame(0, $fullCode);
        $full = BlameIndex::parse($fullOut);
        self::assertNotNull($full);

        self::assertContains('a.php', $scoped->previousPaths, 'the renamed path answers inside the window — header-riding law');
        foreach ($scoped->previousPaths as $alias) {
            self::assertContains($alias, $full->previousPaths, 'scoping never invents an alias');
        }
        self::assertSame($full->lastTouch(3, 3), $scoped->lastTouch(3, 3), 'the window-line answer is the file-wide answer');
        self::assertSame($full->commitsInRange(3, 3), $scoped->commitsInRange(3, 3));

        // Analyzer-level canary mirroring the integration mv fixture: the
        // cluster spans [3,3] on b.php and c.php; the lone 'Tweak' commit
        // touched the OLD path for b — the alias must keep it paired, so
        // neither member reads as a one-sided fix.
        $cache    = $this->cacheDir();
        $analyzer = $this->analyzer($repo, $cache);
        $cluster  = new Cluster('c-s41-mv', [
            $this->member($repo . '/b.php', 3, 3),
            $this->member($repo . '/c.php', 3, 3),
        ], 1.0, false);
        $history  = $analyzer->correlate([$cluster]);
        self::assertSame('in_sync', $history->rows[0]['verdict'], 'the scoped blame keeps the rename twin in_sync — no false recent_lone_fix off a lost alias');
        self::assertNull($history->rows[0]['members'][0]['lone'] ?? null, 'the pre-rename tweak stays paired through the a.php alias');
    }

    // ------------------------------------------------------------------ agreement

    public function testFullAndScopedAnswersAgreeOnEveryQueriedWindow(): void
    {
        $repo = $this->repoWithPair(40);
        // Drift OUTSIDE the member envelope: full blame sees it, and the
        // envelope covers it anyway — agreement must hold line-for-line.
        $body = (string) file_get_contents($repo . '/a.php');
        file_put_contents($repo . '/a.php', str_replace('$pad22 = 22;', '$pad22 = 222;', $body));
        $this->gitIn($repo, ['add', '-A']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'Adjust line twenty-two']);

        [$fullOut, , $fullCode] = GitCli::run(['git', '-C', $repo, 'blame', '--porcelain', '--', 'a.php']);
        self::assertSame(0, $fullCode);
        $full = BlameIndex::parse($fullOut);
        self::assertNotNull($full);

        foreach ([['start' => 5, 'end' => 8], ['start' => 20, 'end' => 25], ['start' => 1, 'end' => 40], ['start' => 9, 'end' => 19], ['start' => 22, 'end' => 22]] as $window) {
            [$scopedOut, , $scopedCode] = GitCli::run([
                'git', '-C', $repo, 'blame', '--porcelain',
                '-L', $window['start'] . ',' . $window['end'], '--', 'a.php',
            ]);
            self::assertSame(0, $scopedCode);
            $scoped = BlameIndex::parse($scopedOut);
            self::assertNotNull($scoped, 'real git answers the window as porcelain');
            self::assertTrue($scoped->coversWindows([$window]), 'the complete scoped capture proves its own coverage');
            self::assertSame(
                $full->lastTouch($window['start'], $window['end']),
                $scoped->lastTouch($window['start'], $window['end']),
                'same answer both modes where both run — ' . json_encode($window),
            );
            self::assertSame(
                $full->commitsInRange($window['start'], $window['end']),
                $scoped->commitsInRange($window['start'], $window['end']),
                'window shas agree — ' . json_encode($window),
            );
        }
    }

    public function testTwoArmsOnOneFileAnswerBothWindowsInOneCapture(): void
    {
        $repo  = $this->repoWithPair(40);
        $cache = $this->cacheDir();
        // Two members of the SAME file, disjoint spans 5-8 and 22-25: the
        // capture is two arms (or the envelope on one-window gits) and the
        // blob's answers must reach both arms.
        $analyzer = $this->analyzer($repo, $cache);
        $cluster  = new Cluster('c-s41-arms', [
            $this->member($repo . '/a.php', 5, 8),
            $this->member($repo . '/a.php', 22, 25),
            $this->member($repo . '/b.php', 5, 25),
        ], 1.0, false);
        $history = $analyzer->correlate([$cluster]);
        self::assertNotSame('unmeasurable', $history->rows[0]['verdict']);

        $head   = GitCli::headSha($repo);
        self::assertIsString($head);
        $reader = new HistoryCache($cache);
        $idx    = $reader->loadBlame(
            $reader->blameKey($head, $repo . '/a.php', hash('sha256', '5,8|22,25')),
            $head,
            'a.php',
            (string) sha1_file($repo . '/a.php'),
        );
        $envelope = $idx ?? $reader->loadBlame(
            $reader->blameKey($head, $repo . '/a.php', hash('sha256', '5,25')),
            $head,
            'a.php',
            (string) sha1_file($repo . '/a.php'),
        );
        self::assertNotNull($envelope, 'either the multi-arm key or the envelope key answers (host git capability decides which)');
        self::assertNotNull($envelope->lastTouch(6, 7));
        self::assertNotNull($envelope->lastTouch(23, 24));
        $lines = array_keys($envelope->lineMap());
        sort($lines);
        self::assertGreaterThanOrEqual(2, count(array_filter(
            $lines,
            static fn (int $l): bool => $l >= 22 && $l <= 25,
        )), 'the second arm is narrated, not merely spanned by an envelope claim');
    }

    // ------------------------------------------------------------------ salvage seam

    public function testSalvageAcceptsAWindowCompleteCutStream(): void
    {
        $sha  = str_pad(dechex(7), 40, '0', STR_PAD_LEFT);
        $meta = implode("\n", [
            'author S', 'author-mail <s@s>', 'author-time 1700000000', 'author-tz +0000',
            'committer S', 'committer-mail <s@s>', 'committer-time 1700000000', 'committer-tz +0000',
            'summary cut run', 'filename f.php',
        ]);
        $complete = $sha . " 5 5 2\n" . $meta . "\n\tline five\n" . $sha . " 6 6\n\tline six\n";

        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'salvageScopedBlame');
        $answer = $method->invoke(null, $complete, [['start' => 5, 'end' => 6]]);
        self::assertInstanceOf(BlameIndex::class, $answer, 'roster-S26 hands back the partial stdout; a stream that narrated every window line IS the whole scoped answer');
        self::assertNotNull($answer->lastTouch(5, 6));
    }

    public function testSalvageRefusesStreamsThatMissWindowLines(): void
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'salvageScopedBlame');
        $sha    = str_pad(dechex(8), 40, '0', STR_PAD_LEFT);
        $meta   = implode("\n", [
            'author S', 'author-mail <s@s>', 'author-time 1700000000', 'author-tz +0000',
            'committer S', 'committer-mail <s@s>', 'committer-time 1700000000', 'committer-tz +0000',
            'summary cut run', 'filename f.php',
        ]);
        $windows = [['start' => 5, 'end' => 6]];
        // Cut after line five: the declaration said two, only one rode in.
        $truncated = $sha . " 5 5 2\n" . $meta . "\n\tline five\n";
        self::assertNull($method->invoke(null, $truncated, $windows), 'the proven-length seal makes the gap decidable — refuse, never launder a slice');
        self::assertNull($method->invoke(null, '', $windows), 'zero bytes salvaged is zero answer');
        self::assertNull($method->invoke(null, "total garbage\n", $windows), 'unparseable stays unparseable under salvage');
        // Metadata-less dangling run: a sha no block ever declared.
        $dangling = $sha . " 5 5 2\n\tline five\n" . $sha . " 6 6\n\tline six\n";
        self::assertNull($method->invoke(null, $dangling, $windows), 'a run whose commit metadata never arrived is a partial answer too');
    }

    public function testSalvagedIndexIsNeverStoredToDisk(): void
    {
        // LOUD decision pin: a salvage result rides the in-process memo
        // only. Rebuilding the store path from a salvaged capture would
        // assert a whole-capture lineage the timeout stream does not have.
        $complete = $this->handStream(str_pad(dechex(9), 40, '0', STR_PAD_LEFT));
        $cache    = $this->cacheDir();
        self::assertSame([], glob($cache . '/history/blame/*.json') ?: []);
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'salvageScopedBlame');
        self::assertInstanceOf(BlameIndex::class, $method->invoke(null, $complete, [['start' => 5, 'end' => 6]]));
        self::assertSame([], glob($cache . '/history/blame/*.json') ?: [], 'salvage is a reader, never a writer');
    }

    private function handStream(string $sha): string
    {
        $meta = implode("\n", [
            'author S', 'author-mail <s@s>', 'author-time 1700000000', 'author-tz +0000',
            'committer S', 'committer-mail <s@s>', 'committer-time 1700000000', 'committer-tz +0000',
            'summary hand run', 'filename f.php',
        ]);
        return $sha . " 5 5 2\n" . $meta . "\n\tline five\n" . $sha . " 6 6\n\tline six\n";
    }

    // ------------------------------------------------------------------ fixture helpers

    /** A 40-line twin pair whose lines 5-8 are identical: 'function body' shape. */
    private function repoWithPair(int $lines): string
    {
        $repo = $this->scratch();
        mkdir($repo, 0o700, true);
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->configureIdentity($repo);
        foreach (['a.php', 'b.php'] as $name) {
            $body  = "<?php\n";
            for ($i = 2; $i <= $lines; $i++) {
                $body .= $i >= 5 && $i <= 8
                    ? '$shared = sqrt(' . $i . ');' . "\n"
                    : '$pad' . $i . ' = ' . $i . ';' . "\n";
            }
            file_put_contents($repo . '/' . $name, $body);
        }
        $this->gitIn($repo, ['add', '-A']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'Seed pair']);
        return $repo;
    }

    /** @return array{0: ClusterHistoryAnalyzer, 1: \Phpdup\Git\ClusterHistory} */
    private function correlatePair(string $repo, string $cacheDir, int $start, int $end): array
    {
        $analyzer = $this->analyzer($repo, $cacheDir);
        $cluster  = new Cluster('c-s41-' . (++$this->seq), [
            $this->member($repo . '/a.php', $start, $end),
            $this->member($repo . '/b.php', $start, $end),
        ], 1.0, false);
        return [$analyzer, $analyzer->correlate([$cluster])];
    }

    private function analyzer(string $repo, string $cacheDir): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:    [$repo],
            exclude:  [],
            cacheDir: $cacheDir,
            history:  true,
        ));
    }

    private function member(string $file, int $start, int $end): Block
    {
        $block = new Block(
            file: $file,
            range: new LineRange($start, $end),
            kind: 'function',
            namespace: null,
            class: null,
            name: 's41_member_' . (++$this->seq),
            ast: new \PhpParser\Node\Stmt\Nop(),
        );
        $block->id = 'b-s41-' . $this->seq;
        return $block;
    }

    private function configureIdentity(string $dir): void
    {
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.name', 'S41 E2E']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.email', 's41@t']));
    }

    private function scratch(): string
    {
        $dir = '/dev/shm/phpdup_s41_' . uniqid('t', true);
        $this->cleanUp[] = $dir;
        return $dir;
    }

    private function cacheDir(): string
    {
        $dir = '/dev/shm/phpdup_s41_cache_' . uniqid('c', true);
        $this->cleanUp[] = $dir;
        mkdir($dir, 0o775, true);
        return $dir;
    }

    /** @param list<string> $argv */
    private function gitIn(string $dir, array $argv): int
    {
        $proc = proc_open(
            array_merge(['git', '-C', $dir], $argv),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir,
            getenv(),
        );
        self::assertIsResource($proc);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . ' in ' . $dir);
        return $code;
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]); // drain BEFORE close: a full unread pipe SIGPIPEs git (exit 13)
        fclose($pipes[1]);
        return proc_close($proc) === 0;
    }

    private function removeDir(string $dir): void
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
