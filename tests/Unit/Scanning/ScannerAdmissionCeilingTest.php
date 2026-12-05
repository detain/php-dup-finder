<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Scanning;

use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Scanning\FileScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * shell-S45 (FUZZ-out[scanner-admission]): the scan-admission ceiling.
 *
 * A file LARGER than the ceiling is refused at the scanner's admission
 * point — on its filesize() stat, never on content — so no multi-megabyte
 * buffer ever enters token-lexing territory through the walk. The ceiling
 * is FileScanner::MAX_FILE_BYTES by default, tuned only by the root
 * `max_file_size` config key (deliberately no CLI flag; deliberately
 * refused per-directory — see the ConfigLoader roster arms). These pins
 * hold the whole contract: refusal + note text, admission under AND at
 * the boundary, note-channel precedence, the config plumbing, and the
 * proof that default runs admit every honest file in this repository.
 */
final class ScannerAdmissionCeilingTest extends TestCase
{
    /** @var list<string> */
    private array $tmps = [];

    // ── refusal posture ────────────────────────────────────────────────────

    public function testOversizedFileIsSkippedWithExactNoteAndNeverYielded(): void
    {
        $dir = $this->scratch();
        $big = $dir . '/giant.php';
        file_put_contents($big, str_repeat('a', 64));
        file_put_contents($dir . '/tiny.php', "<?php\n");

        $scanner = new FileScanner([], warnOnSkip: false, maxFileBytes: 32);
        $files = iterator_to_array($scanner->scan($dir), false);

        $this->assertSame([$dir . '/tiny.php'], $files, 'the giant is refused at admission; the small file still lands');
        $notes = $scanner->skipNotes();
        $this->assertCount(1, $notes, 'exactly one honest skip note — the giant, nothing else');
        $this->assertSame(
            'skipped oversized path ' . $big . ' (64 bytes exceeds the max_file_size ceiling of 32 bytes)',
            $notes[0],
            'note names the path, the measured size and the cap verbatim — an operator must be able to decide from the line alone',
        );
    }

    public function testDefaultCeilingRefusesFortyMegabytePlantWithoutReadingIt(): void
    {
        $dir = $this->scratch();
        // The FUZZ archetype: a 40 MB .php file planted inside a scan tree.
        $big = $dir . '/fuzz-giant.php';
        file_put_contents($big, str_repeat('x', 40_000_000));
        file_put_contents($dir . '/ok.php', "<?php\nfunction f() { return 1; }\n");

        $scanner = new FileScanner([], warnOnSkip: false); // class default, un-threaded
        $files = iterator_to_array($scanner->scan($dir), false);

        $this->assertSame([$dir . '/ok.php'], $files);
        $notes = $scanner->skipNotes();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('40000000 bytes', $notes[0], 'the note carries the measured size…');
        $this->assertStringContainsString('2097152 bytes', $notes[0], '…and the default cap, so the knob to raise is findable from the warning');
        $this->assertSame(FileScanner::MAX_FILE_BYTES, 2_097_152, 'the public face of the default is the named constant');
    }

    public function testOversizedNamedRootFileIsNotedAndNotYielded(): void
    {
        $dir = $this->scratch();
        $big = $dir . '/giant.php';
        file_put_contents($big, str_repeat('a', 64));

        // A scan root that IS the giant (argv spelling) meets the same door:
        // one stat, one note, zero lexing.
        $scanner = new FileScanner([], warnOnSkip: false, maxFileBytes: 32);
        $files = iterator_to_array($scanner->scan($big), false);

        $this->assertSame([], $files, 'the named-file root door is guarded too — spelling it on argv is not a ceiling bypass');
        $notes = $scanner->skipNotes();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('skipped oversized path ' . $big, $notes[0]);
    }

    public function testUnmeasurableSizeFailsClosedOnTheHonestChannel(): void
    {
        $dir = $this->scratch();
        $ghost = $dir . '/gone.php';

        // The vanishing-file arm cannot be raced through the walk
        // deterministically; drive the gate directly: a path the stat cannot
        // measure must produce a skip note, never a raw delivery (and never
        // a silent PHP warning — addSkipNote owns the channel).
        $scanner = new FileScanner([], warnOnSkip: false, maxFileBytes: 32);
        $gate = (new \ReflectionClass(FileScanner::class))->getMethod('refuseOversized');

        $this->assertTrue($gate->invoke($scanner, $ghost), 'unmeasurable fails CLOSED — the file is refused');
        $notes = $scanner->skipNotes();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('skipped unreadable path ' . $ghost, $notes[0], 'the note rides the unreadable family channel…');
        $this->assertStringContainsString('file size could not be measured', $notes[0], '…with the true reason');
    }

    // ── admission boundary ─────────────────────────────────────────────────

    public function testUndersizeIsAdmittedSilently(): void
    {
        $dir = $this->scratch();
        file_put_contents($dir . '/small.php', str_repeat('b', 31));

        $scanner = new FileScanner([], warnOnSkip: false, maxFileBytes: 32);
        $files = iterator_to_array($scanner->scan($dir), false);

        $this->assertSame([$dir . '/small.php'], $files);
        $this->assertSame([], $scanner->skipNotes(), 'an admitted run records nothing');
    }

    public function testExactlyAtCeilingIsAdmitted(): void
    {
        $dir = $this->scratch();
        file_put_contents($dir . '/edge.php', str_repeat('c', 32));

        $scanner = new FileScanner([], warnOnSkip: false, maxFileBytes: 32);
        $files = iterator_to_array($scanner->scan($dir), false);

        // Adjudicated boundary: the ceiling is a MAXIMUM ADMISSIBLE size, so
        // a file of exactly the cap passes and only STRICTLY larger files
        // are refused — the same '>' screen engine-S16's CacheBlob::read()
        // applies, keeping the codebase's two stat-gates in agreement.
        $this->assertSame([$dir . '/edge.php'], $files, '== cap admits (the ">" screen is the law, documented on MAX_FILE_BYTES and Config::$maxFileSize)');
        $this->assertSame([], $scanner->skipNotes());
    }

    // ── precedence: cheaper refusals speak first ──────────────────────────

    public function testUnreadableOversizedFileIsNotedByTheReadableGateAlone(): void
    {
        $dir = $this->scratch();
        $blocked = $dir . '/blocked.php';
        file_put_contents($blocked, str_repeat('d', 4096));
        chmod($blocked, 0000);
        clearstatcache(true, $blocked);
        if (is_readable($blocked)) {
            chmod($blocked, 0644);
            $this->markTestSkipped('cannot produce a real permission denial for this user (running as root?)');
        }

        // shell-S31/S45 ordering law in one pin: the walk's readability
        // verdict (the filter) runs BEFORE the size gate, so an unreadable
        // giant is recorded as unreadable — never as oversized — and my
        // gate contributes no second line.
        $scanner = new FileScanner([], warnOnSkip: false, maxFileBytes: 32);
        $files = iterator_to_array($scanner->scan($dir), false);

        $this->assertSame([], $files);
        $notes = $scanner->skipNotes();
        $this->assertCount(1, $notes, 'one note, from the cheaper gate');
        $this->assertStringContainsString('file is not readable', $notes[0]);
        $this->assertStringNotContainsString('oversized', $notes[0], 'the size gate never speaks for a file the walk never offered');
    }

    public function testExclusionBeatsCeilingSilently(): void
    {
        $dir = $this->scratch();
        file_put_contents($dir . '/giant.php', str_repeat('e', 64));

        // A path the walk never offers is not "oversized-skipped": the
        // exclude prunes first and produces no note at all (historical
        // exclude posture), so the ceiling's note channel keeps its signal
        // purely about size.
        $scanner = new FileScanner(['**/giant.php'], warnOnSkip: false, maxFileBytes: 32);
        $files = iterator_to_array($scanner->scan($dir), false);

        $this->assertSame([], $files);
        $this->assertSame([], $scanner->skipNotes());
    }

    // ── default admits the real repository (margin census) ────────────────

    public function testDefaultCeilingAdmitsEveryFileOfTheRealSourceTree(): void
    {
        $repo = \dirname(__DIR__, 3);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($repo . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        $max = 0;
        $largest = '';
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile()) {
                $size = (int) $file->getSize();
                if ($size > $max) {
                    $max = $size;
                    $largest = $file->getPathname();
                }
            }
        }

        $this->assertGreaterThan(0, $max);
        $this->assertLessThan(
            FileScanner::MAX_FILE_BYTES,
            $max,
            'the largest first-party file (' . basename((string) $largest) . ", {$max}B) must stay far under the default ceiling — the pin that keeps the default honest for every real run",
        );
    }

    // ── the config chain: parse-don't-validate ────────────────────────────

    public function testDefaultsMirrorTheNamedConstant(): void
    {
        // Cross-class equality pin, CandidateBudgetFlagTest's precedent:
        // Config's documented default IS FileScanner's ceiling.
        $this->assertSame(FileScanner::MAX_FILE_BYTES, Config::defaults([])->maxFileSize);
    }

    public function testConfigConstructionRejectsZeroAndNegativeCeilings(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_file_size must be >= 1');
        new Config(paths: [__DIR__], exclude: [], maxFileSize: 0);
    }

    public function testLoaderRejectsZeroBelowTheFloor(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('max_file_size must be >= 1');
        (new ConfigLoader(warnOnSkip: false))->validate(['max_file_size' => 0]);
    }

    public function testLoaderRejectsNonNumericCeilingAtTheCoercionDoor(): void
    {
        // validate() arm: a string here is a typo, and the friendly message
        // must come from the numeric door, never a downstream TypeError.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('max_file_size must be an integer');
        (new ConfigLoader(warnOnSkip: false))->validate(['max_file_size' => 'hot']);
    }

    public function testOverrideDictCarriesTheCeilingIntoConfig(): void
    {
        // Highest door (CLI overrides dict — Command feeds it from config
        // plumbing only; no argv leg exists for this key).
        $cfg = (new ConfigLoader(warnOnSkip: false))->load([__DIR__], null, ['max_file_size' => 10]);
        $this->assertSame(10, $cfg->maxFileSize);
    }

    public function testRootConfigFileCarriesTheCeiling(): void
    {
        $dir = $this->scratch();
        $file = $dir . '/phpdup.json';
        file_put_contents($file, json_encode(['max_file_size' => 4096]));
        $cfg = (new ConfigLoader(warnOnSkip: false))->load([$dir], $file);
        $this->assertSame(4096, $cfg->maxFileSize);
    }

    public function testOverrideDictNonNumericIsRefusedNotCoercedBlind(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_file_size');
        (new ConfigLoader(warnOnSkip: false))->load([__DIR__], null, ['max_file_size' => 'hot']);
    }

    public function testPerDirectoryCeilingIsRefusedLoudly(): void
    {
        [$root, $sub] = $this->makeTree();
        // The ceiling governs the walk that discovers this very file —
        // per-directory admission would bind nothing (or worse, silently
        // widen the gate over its own subtree). Refused, per the roster.
        file_put_contents($sub . '/.phpdup.json', json_encode(['max_file_size' => 1]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('max_file_size is not a per-directory key');
        (new ConfigLoader(warnOnSkip: false))->load([$root], null);
    }

    public function testKeyIsRootOnlyKnownAndRefusedInBothRosters(): void
    {
        // Roster-shape pin: in KNOWN_KEYS (admitted at root) AND in
        // REFUSED_PER_DIRECTORY (the admitted-but-dead family), the two
        // facts that make the posture mechanically true.
        $r = new \ReflectionClass(ConfigLoader::class);
        $this->assertContains('max_file_size', $r->getConstant('KNOWN_KEYS'));
        $this->assertContains('max_file_size', $r->getConstant('REFUSED_PER_DIRECTORY'));
    }

    // ── end-to-end: the stage threads the ceiling through admission ───────

    public function testScanningStageThreadsConfigCeilingIntoTheWalk(): void
    {
        $dir = $this->scratch();
        file_put_contents($dir . '/giant.php', str_repeat('f', 4096));
        file_put_contents($dir . '/ok.php', "<?php\nfunction f() { return 1; }\n");

        // A Config-shaped run (NOT the raw scanner) must refuse the giant —
        // proof the ScanningStage named-arg is live, i.e. the key is
        // consumed, never admitted-but-dead. The stage's warnOnSkip=true
        // additionally prints the same note as a 'phpdup: warning:' line on
        // raw stderr (shipped CLI posture for every skip family); the pins
        // below read the recorded channel, so that stderr line appearing in
        // test output is the honest production voice, not a leak.
        $config = new Config(paths: [$dir], exclude: [], maxFileSize: 64);
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());

        $this->assertSame([$dir . '/ok.php'], $state->files, 'the stage admits the small file and refuses the giant via the config value');
        $this->assertCount(1, $state->scanNotes);
        $this->assertStringContainsString('4096 bytes exceeds the max_file_size ceiling of 64 bytes', $state->scanNotes[0]);
    }

    public function testDefaultConfigCeilingIsLiveAtTheStageToo(): void
    {
        $dir = $this->scratch();
        file_put_contents($dir . '/giant.php', str_repeat('g', 3_000_000)); // > 2 MiB default

        $state = new PipelineState(Config::defaults([$dir]));
        (new ScanningStage())->run($state, new NullOutput());

        $this->assertSame([], $state->files, 'an un-tuned run (every command today) already pays the ceiling');
        $this->assertCount(1, $state->scanNotes);
        $this->assertStringContainsString('exceeds the max_file_size ceiling of 2097152 bytes', $state->scanNotes[0]);
    }

    // ── fixtures stay admitted (acceptance 3) ─────────────────────────────

    public function testNoFixtureOrGoldenFileCrossesTheCeiling(): void
    {
        // The goldens are byte-frozen: if any fixture crossed the default
        // ceiling this step would silently change scan output — this pin
        // proves the admission change is invisible to every existing corpus.
        $repo = \dirname(__DIR__, 3);
        foreach ([$repo . '/tests/Fixtures', $repo . '/tests/Golden'] as $tree) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile()) {
                    $this->assertLessThan(
                        FileScanner::MAX_FILE_BYTES,
                        (int) $file->getSize(),
                        $file->getPathname() . ' must stay under the admission ceiling or goldens move',
                    );
                }
            }
        }
    }

    // ── scratch plumbing (tearDown-purged, never leaked) ──────────────────

    /**
     * @return array{0:string,1:string} [root, sub]
     */
    private function makeTree(): array
    {
        $root = $this->scratch();
        mkdir($root . '/sub', 0777, true);
        return [$root, $root . '/sub'];
    }

    private function scratch(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s45-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $this->tmps[] = $dir;
        return $dir;
    }

    protected function tearDown(): void
    {
        foreach ($this->tmps as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            @chmod($dir . '/blocked.php', 0644); // release any locked file first
            self::purge($dir);
        }
        $this->tmps = [];
    }

    private static function purge(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
