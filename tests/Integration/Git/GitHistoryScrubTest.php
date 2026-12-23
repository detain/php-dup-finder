<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Architecture\Finding;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Git\BlameIndex;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Util\ControlText;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * roster-S32 (fixes roster-008) — git metadata scrubbed AT CAPTURE.
 *
 * The finding: porcelain blame and the %x00-framed log leg captured
 * author/summary/subject through byte-wise regexes (`.` is any-but-newline)
 * and the record chunk's `trim($chunk, "\n")` charlist can never strip a
 * CR — and real git transports ESC and CR through all three (host probe at
 * booking: an `author Esc\x1bape\rR` identity and a
 * `fix OSC-52 \x1b]52;c;...\x07` subject both rode init/commit/blame/log
 * byte-exactly). Raw ESC drives the terminal of any sink; a smuggled CR is
 * a fake line boundary for every CRLF-aware reader downstream — cursor
 * rewind, visual overwrite (the finding's "corrupts parse offsets (CR
 * truncation)" leg). HistoryCache replays those bytes on every later run:
 * its JSON venue escapes them in the file and faithfully RESTORES them on
 * decode, so the cache is an amplifier, not a sanitizer.
 *
 * The cure is parse-don't-validate at the capture boundary:
 * ControlText::substitute on BlameIndex's author and summary legs and on
 * parseLog's subject, so verdict strings (the sprintf WARNINGs), the
 * ownership sidecar, buildRow/JSON payloads and storeBlame/storeLog all
 * ride text whose forge bytes are already the one visible marker.
 * Non-forge control bytes (RS, US, SOH, VT, DEL, BEL) stay inert subject
 * DATA — the roster-S30 law is deliberately NOT narrowed for them
 * (substitute's arm is exactly \0 \n \r \x1b; pinned byte-exact below).
 * NUL cannot reach the subject capture at all (the %x00 framing consumes it
 * as separator and commit objects forbid it in messages).
 *
 * Paired load-path law pinned here: HistoryCache replay NEVER re-parses
 * porcelain — loadBlame rebuilds structurally through fromParts — so the
 * capture scrub is what keeps every cache row written from now on clean.
 * The honest boundary, stated not papered over: a legacy row written
 * BEFORE this step carries raw bytes and replays them raw through
 * fromParts (the falsifier below demonstrates it at that very door) until
 * its head-key moves on; adding a load-side scrub would be
 * validate-at-every-use against the step's doctrine, and the replay door
 * belongs to roster-S37's fences (the banked step roster-S30 cited for
 * exactly that door — cited, not built).
 *
 * Parser-level pins drive parseLog through reflection — the idiom
 * established by ClusterHistoryNulFrameTest/QuotePathTest — and the E2E
 * uses real git with the GitCliEnvScrubTest/Sha256RepositoryE2ETest
 * throwaway-repo conventions (repo-local identity only, try-and-skip gate).
 */
final class GitHistoryScrubTest extends TestCase
{
    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_E = 'e0e1e2e3e4e5e6e7e8e9f0f1f2f3f4f5f6f7f8f9';

    /** The visible marker one substituted forge byte leaves behind. */
    private const MARK = "\u{FFFD}";

    /** The OSC-52 payload byte that is NOT a forge byte: BEL survives. */
    private const BEL = "\x07";

    /** Commit-two subject, substituted form — expected in EVERY venue. */
    private const SCRUBBED_SUBJECT = 'fix OSC-52 ' . self::MARK . ']52;c;dGVzdA==' . self::BEL . ' smuggled ' . self::MARK . '[0m';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup_s32_' . uniqid('t', true);
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    // ------------------------------------------------------------------ BlameIndex: author + summary legs

    public function testAuthorLegForgeBytesBecomeVisibleMarkers(): void
    {
        // The host-probed craft as one porcelain block: an author name
        // carrying ESC mid-word and a CR before the line end, and an
        // OSC-52 summary line.
        $index = BlameIndex::parse($this->blameStream(
            "Esc\x1bape\rR",
            "fix OSC-52 \x1b]52;c;dGVzdA==" . self::BEL . " done",
        ));
        self::assertNotNull($index);

        $commit = $index->commit(self::SHA_A);
        self::assertIsArray($commit);
        self::assertSame('Esc' . self::MARK . 'ape' . self::MARK . 'R', $commit['author']);
        self::assertSame(
            'fix OSC-52 ' . self::MARK . ']52;c;dGVzdA==' . self::BEL . ' done',
            $commit['msg'],
            'ESC becomes the marker; the BEL terminator is NOT a forge byte and rides through (ControlText::FORGE_BYTES is exactly \\0 \\n \\r \\x1b)',
        );
        self::assertNull(ControlText::firstForgeByte($commit['author']), 'no raw forge byte may leave the parse');
        self::assertNull(ControlText::firstForgeByte($commit['msg']), 'no raw forge byte may leave the parse');
    }

    public function testTrailingCarriageReturnScrubbedAtCapture(): void
    {
        // The "CR truncation" leg with teeth: a trailing CR is kept by
        // `(.+)$` (PCRE $ only yields to a final LF) and stripped by no
        // trim on this path — at any sink it rewinds the cursor and the
        // next output overwrites. Post-S32 it is one visible marker.
        $index = BlameIndex::parse($this->blameStream("Ali\r", 'plain subject'));
        self::assertNotNull($index);

        $commit = $index->commit(self::SHA_A);
        self::assertIsArray($commit);
        self::assertSame('Ali' . self::MARK, $commit['author']);
        self::assertSame('plain subject', $commit['msg'], 'a clean summary passes byte-identical');
    }

    public function testCleanMetadataPassesByteIdentical(): void
    {
        // Non-reversion: the ordinary stream is untouched by the scrub.
        $index = BlameIndex::parse($this->blameStream('Alice', 'Initial import'));
        self::assertNotNull($index);

        $commit = $index->commit(self::SHA_A);
        self::assertIsArray($commit);
        self::assertSame('Alice', $commit['author']);
        self::assertSame('Initial import', $commit['msg']);
    }

    // ------------------------------------------------------------------ parseLog: subject leg

    public function testSubjectCaptureForgeBytesBecomeVisibleMarkers(): void
    {
        $records = $this->parseLog(
            $this->nulFrame(self::SHA_E, time(), "wip \x1b]52;c;AAAA" . self::BEL . " tail\r", 'x.php'),
        );
        self::assertIsArray($records, 'a well-framed stream is never a refusal');
        self::assertCount(1, $records);
        self::assertSame(
            'wip ' . self::MARK . ']52;c;AAAA' . self::BEL . ' tail' . self::MARK,
            $records[0]['subject'],
        );
        self::assertNull(ControlText::firstForgeByte($records[0]['subject']));
    }

    public function testCrMidSubjectIsTheOffsetCorruptionCure(): void
    {
        // A CR mid-subject previously rode `(.*)$` raw; downstream it is a
        // fake line boundary for every CRLF-aware reader (rewind = text
        // overwrite/truncation). Substitution at capture makes the class
        // impossible before facts, rows and the verdict sprintf ever see it.
        $records = $this->parseLog($this->nulFrame(self::SHA_E, time(), "a\rb", 'x.php'));
        self::assertIsArray($records);
        self::assertSame('a' . self::MARK . 'b', $records[0]['subject']);
    }

    public function testNonForgeControlBytesStillRideByteExact(): void
    {
        // roster-S30 law NOT narrowed: delimiter-shaped, non-forge control
        // bytes are inert subject DATA and substitute() leaves them alone
        // (same craft as ClusterHistoryNulFrameTest's byte-exact pins).
        $subject = "merge \x1e \x1f \x01 \x0b done \x7f keep";
        $records = $this->parseLog($this->nulFrame(self::SHA_E, time(), $subject, 'x.php'));
        self::assertIsArray($records);
        self::assertSame($subject, $records[0]['subject'], 'the S30 inert-DATA adjudication survives the S32 scrub untouched');
    }

    public function testCleanSubjectPassesByteIdentical(): void
    {
        $records = $this->parseLog($this->nulFrame(self::SHA_E, time(), 'refactor extract helper', 'x.php'));
        self::assertIsArray($records);
        self::assertSame('refactor extract helper', $records[0]['subject']);
    }

    // ------------------------------------------------------------------ load-path pair pin + honest boundary

    public function testFromPartsIsStructuralRebuildNeverAPorcelainReparse(): void
    {
        // The paired claim: the cache-hit path never re-parses porcelain
        // (fromParts is ksort/sort/ctor — structural only; byte
        // preservation across the JSON venue is HistoryCacheRoundtripTest's
        // own law), so what CAPTURE wrote is all the load can ever replay:
        // clean writes (storeBlame is fed ONLY from parsed output — see
        // blameFor) mean clean reads, with no second scrub by design.
        // This pin simultaneously demonstrates the disclosed boundary at
        // its true door: a LEGACY pre-scrub row replays raw bytes here —
        // roster-S37's replay fences own that door (cited, not built).
        $rawAuthor = "Ali\x1be";
        $index     = BlameIndex::fromParts([1 => self::SHA_A], [self::SHA_A => [
            'author' => $rawAuthor,
            'time'   => 1700000000,
            'msg'    => "sm\x1buggled",
        ]], []);

        $commit = $index->commit(self::SHA_A);
        self::assertIsArray($commit);
        self::assertSame($rawAuthor, $commit['author'], 'load preserves payload bytes verbatim — it neither scrubs nor parses');
        self::assertSame('sm' . "\x1b" . 'uggled', $commit['msg'], 'the legacy-row boundary, shown at the replay door roster-S37 fences');
    }

    // ------------------------------------------------------------------ E2E: real git end to end

    public function testRealGitEndToEndScrubVerdictSidecarRowAndCache(): void
    {
        if (!self::gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }

        $repo  = $this->seedForgeRepo();
        $cache = $this->dir . '/cache';

        $cluster    = $this->twinCluster($repo);
        $analyzer   = $this->analyzer($repo, $cache);
        $history    = $analyzer->correlate([$cluster]);
        $analyzer->annotateClusters([$cluster]);

        // -- the verdict leg ------------------------------------------------
        self::assertCount(1, $history->rows);
        $row = $history->rows[0];
        self::assertSame(
            ClusterHistoryAnalyzer::VERDICT_RECENT_LONE_FIX,
            $row['verdict'],
            'fixture law: t1 moved alone in a fix-shaped commit — the WARNING leg is the one that prints the subject',
        );

        // (a) Finding->message: the sprintf WARNING venue (roster-008's
        //     sink-facing half) carries the substituted subject, never ESC.
        $warning = null;
        foreach ($cluster->architecturalFindings as $finding) {
            if ($finding->code === 'history-lone-fix') {
                $warning = $finding;
            }
        }
        self::assertInstanceOf(Finding::class, $warning, 'the lone fix raised its WARNING');
        self::assertSame(Finding::SEVERITY_WARNING, $warning->severity);
        self::assertStringContainsString(self::SCRUBBED_SUBJECT, $warning->message, 'the substituted subject is verbatim in the verdict text');
        self::assertStringNotContainsString("\x1b", $warning->message, 'the verdict message carries NO raw ESC (roster-008 proof)');
        self::assertStringNotContainsString("\r", $warning->message);
        self::assertNull(ControlText::firstForgeByte($warning->message));

        // (b) buildRow / JSON-sidecar leg: the row member carries the same
        //     substituted subject string.
        $t1 = null;
        foreach ($row['members'] as $member) {
            if ($member['file'] === 't1.php') {
                $t1 = $member;
            }
        }
        self::assertIsArray($t1);
        self::assertIsArray($t1['lone']);
        self::assertSame(self::SCRUBBED_SUBJECT, $t1['lone']['subject'], 'the cluster_history payload leg rides the marker, not the ESC');

        // (c) ownership sidecar: the forge author reaches the human surface
        //     marker-visible (t1 entry; t2 keeps the clean seed author).
        $authorsByFile = [];
        foreach ($history->ownership['c-s32'] as $entry) {
            $authorsByFile[$entry['file']] = $entry['author'];
        }
        self::assertSame('Esc' . self::MARK . 'ape' . self::MARK . 'R', $authorsByFile['t1.php']);
        self::assertSame('Seed Bot', $authorsByFile['t2.php'], 'clean author byte-identical through the real path');

        // (d) HistoryCache payload: marker-visible once decoded, and the
        //     serialized file bytes carry no raw forge byte either (belt —
        //     the JSON venue would escape them anyway; the DECODED strings
        //     are the load the scrub protects).
        $blobs = array_merge(
            glob($cache . '/history/blame/*.json') ?: [],
            glob($cache . '/history/log/*.json') ?: [],
        );
        self::assertGreaterThan(0, count($blobs), 'the warm store ran through the scrubbed parse');
        $sawMarker = false;
        foreach ($blobs as $blob) {
            $bytes = (string) file_get_contents($blob);
            self::assertStringNotContainsString("\x1b", $bytes, 'no raw ESC byte in a cache file');
            self::assertStringNotContainsString("\r", $bytes, 'no raw CR byte in a cache file');
            self::assertStringNotContainsString("\0", $bytes);
            $decoded = json_decode($bytes, true);
            self::assertIsArray($decoded);
            foreach ($this->stringsOf($decoded) as $text) {
                self::assertNull(ControlText::firstForgeByte($text), 'every payload string is forge-free');
                if (str_contains($text, self::MARK)) {
                    $sawMarker = true;
                }
            }
        }
        self::assertTrue($sawMarker, 'at least one payload string carries the visible substitute marker (subject or author leg)');

        // (e) the paired warm-replay pin: the load path never re-parses
        //     porcelain, and replay is byte-identical to the cold answer —
        //     capture scrub is sufficient because capture is the only feed.
        $warmCluster = $this->twinCluster($repo);
        $warmHistory = $this->analyzer($repo, $cache)->correlate([$warmCluster]);
        self::assertSame($history->rows, $warmHistory->rows, 'cold vs warm identical through the scrubbed payloads');
        self::assertSame($history->ownership, $warmHistory->ownership, 'the author sidecar replays clean too');
    }

    // ------------------------------------------------------------------ fixture helpers

    private function analyzer(string $repo, string $cacheDir): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:    [$repo],
            exclude:  [],
            cacheDir: $cacheDir,
            history:  true,
        ));
    }

    private function twinCluster(string $repo): Cluster
    {
        $members = [];
        foreach (['t1.php', 't2.php'] as $i => $name) {
            $block  = new Block(
                file: $repo . '/' . $name,
                range: new LineRange(2, 4),
                kind: 'function',
                namespace: null,
                class: null,
                name: 's32_twin_' . $i,
                ast: new \PhpParser\Node\Stmt\Nop(),
            );
            $block->id = 'b-s32-' . $i;
            $members[] = $block;
        }
        return new Cluster('c-s32', $members, 1.0, false);
    }

    /**
     * Repo-local identity only (never global config). Seed commit touches
     * BOTH twins with a CLEAN author+subject; the second commit touches
     * t1.php only, carries an OSC-52 ESC payload + BEL + trailing-ESC SGR
     * in its SUBJECT and ESC+CR in its AUTHOR (GIT_AUTHOR_NAME env: argv
     * and env transport any byte but NUL, and the commit-object law only
     * forbids NUL — both crafts were host-probed at booking and ride real
     * git verbatim).
     */
    private function seedForgeRepo(): string
    {
        $dir = $this->dir . '/repo';
        mkdir($dir, 0o777, true);
        self::assertSame(0, $this->gitIn($dir, ['-c', 'init.defaultBranch=main', 'init', '-q']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.name', 'Seed Bot']));
        self::assertSame(0, $this->gitIn($dir, ['config', 'user.email', 'seed@t']));

        $seed = "<?php\nfunction s32_twin(\$x) {\n    \$y = \$x + 1;\n    return \$y * 2;\n}\n";
        file_put_contents($dir . '/t1.php', $seed);
        file_put_contents($dir . '/t2.php', $seed);
        self::assertSame(0, $this->gitIn($dir, ['add', '-A']));
        self::assertSame(0, $this->gitIn($dir, ['commit', '-q', '-m', 'Seed twin pair']));

        file_put_contents($dir . '/t1.php', str_replace('$x + 1', '$x + 2', $seed));
        self::assertSame(0, $this->gitIn($dir, ['add', '-A']));
        // Explicit later dates (env, not clock): two commits inside ONE
        // second would let BlameIndex's strict `>` keep the seed commit as
        // t1's last touch, and the ownership leg would never see the forge
        // author. +2 min is still well inside the 12-month window.
        $later = '@' . (time() + 120) . ' +0000';
        self::assertSame(0, $this->gitIn(
            $dir,
            ['commit', '-q', '-m', 'fix OSC-52 ' . "\x1b" . ']52;c;dGVzdA==' . self::BEL . ' smuggled ' . "\x1b" . '[0m'],
            ['GIT_AUTHOR_NAME' => "Esc\x1bape\rR", 'GIT_AUTHOR_DATE' => $later, 'GIT_COMMITTER_DATE' => $later],
        ));

        $repo = realpath($dir);
        self::assertIsString($repo);
        return $repo;
    }

    /** @param list<string> $argv @param array<string,string> $extraEnv */
    private function gitIn(string $dir, array $argv, array $extraEnv = []): int
    {
        $proc = proc_open(
            array_merge(['git', '-C', $dir], $argv),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir,
            array_merge(getenv(), $extraEnv),
        );
        self::assertIsResource($proc);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($proc);
    }

    /** One blame stream: a committed block with the crafted metadata. */
    private function blameStream(string $author, string $summary): string
    {
        return implode("\n", [
            self::SHA_A . ' 1 1 1',
            'author ' . $author,
            'author-mail <a@t>',
            'author-time 1700000000',
            'author-tz +0000',
            'committer Alice',
            'committer-mail <a@t>',
            'committer-time 1700000100',
            'committer-tz +0000',
            'summary ' . $summary,
            "\t<?php",
            '',
        ]);
    }

    /** One record as the FIXED argv (`--format=%x00%H %ct %s`) emits it. */
    private function nulFrame(string $sha, int $time, string $subject, string ...$files): string
    {
        return "\0" . $sha . ' ' . $time . ' ' . $subject . "\n"
            . ($files === [] ? '' : implode("\n", $files) . "\n");
    }

    /** @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null */
    private function parseLog(string $stdout): ?array
    {
        $method  = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'parseLog');
        $records = $method->invoke($this->analyzer('/x', ''), $stdout);
        self::assertTrue($records === null || is_array($records), 'parseLog answers array or null — nothing else');
        /** @var list<array{sha: string, time: int, subject: string, files: list<string>}>|null $records */
        return $records;
    }

    /** @param array<mixed> $node @return list<string> */
    private function stringsOf(array $node): array
    {
        $out = [];
        array_walk_recursive($node, static function ($value) use (&$out): void {
            if (is_string($value)) {
                $out[] = $value;
            }
        });
        return $out;
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]);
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
