<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\ReportWriteException;
use Phpdup\Reporting\WritesReportFile;
use Phpdup\Testing\FuzzCorpusGenerator;

/**
 * Pins the output-S54 venue (php-dup-finder-once-040, output-024): every
 * sink in {@see WritesReportFile} either lands its bytes or raises the
 * named {@see ReportWriteException} — there is no path where a refused,
 * truncated, or uncreatable write returns quietly for a caller to print a
 * success line over. The historic class of defect: `@mkdir` + unchecked
 * `file_put_contents` claimed victory on a disk that took nothing. Since
 * output-S06 (php-dup-finder-output-008) the same named-venue doctrine
 * covers ADMISSION: a plain-leg target already planted as a symbolic link —
 * leaf or directory — refuses loudly, naming the link target, mirroring
 * the apply spine's voice. Since output-S31 (SHELL-CONV-12) the admission
 * also draws the native/wrapper line: a scheme-bearing target is addressed
 * entirely to its wrapper and mints no native parent directory anywhere.
 *
 * Hostile targets are crafted only in runtime scratch space (sys_get_temp_dir
 * under a per-test uniqid, chmod-restored in tearDown); the device-full case
 * rides /dev/full so it needs no root tricks. Where DAC is what makes a
 * target unwritable, the test skips for uid 0 (root bypasses permissions).
 * Since E-55 (php-dup-finder-once-182) the creation-failure refusals speak
 * actionable sentences — every errno-shaped 'mkdir(): ...' echo is mapped to
 * a plain-language cause and way forward, and the raw PHP error decoration
 * must never reach an operator's screen (asserted, never assumed).
 *
 * @see WritesReportFile
 */
final class WritesReportFileTest extends TestCase
{
    /** @var list<string> scratch directories to sweep in tearDown */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            $this->sweep($dir);
        }
        $this->tmpDirs = [];
    }

    private function sweep(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                @chmod($entry, 0o700);
                $this->sweep($entry);
            } else {
                @unlink($entry);
            }
        }
        @chmod($dir, 0o700);
        @rmdir($dir);
    }

    private function scratch(string $suffix = ''): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s54-' . getmypid() . '-' . uniqid('', true) . $suffix;
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    private function skipIfRoot(string $why): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: ' . $why);
        }
    }

    public function testWriteFileLandsEveryByteAndCreatesAbsentDirectories(): void
    {
        $sink  = new WritesReportFileSink();
        $deep  = $this->scratch('/a/b');
        $path  = $deep . '/report.json';

        $sink->store($path, '{"ok":true}');

        $this->assertFileExists($path);
        $this->assertSame('{"ok":true}', file_get_contents($path));

        // overwrite semantics: a second write replaces, never appends.
        $sink->store($path, '{"ok":false}');
        $this->assertSame('{"ok":false}', file_get_contents($path));
    }

    public function testRefusedWriteNamesTargetBytesAndDelta(): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('no /dev/full on this host');
        }
        error_clear_last();
        $sink = new WritesReportFileSink();

        try {
            $sink->store('/dev/full', 'abcde');
            $this->fail('a write to /dev/full must not return quietly');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('writing /dev/full failed', $message);
            $this->assertStringContainsString('landed 0 of 5 bytes', $message);
            $this->assertStringContainsString('delta 5', $message);
            $this->assertStringContainsString('No space left on device', $message);
        }

        // The scoped handler consumed the diagnostic: it must not be left
        // riding in global error state for some later arm to misattribute.
        $last = error_get_last();
        $this->assertNull($last, 'failed write leaked into error_get_last()');
    }

    public function testTruncatedStreamIsReportedNotClaimed(): void
    {
        if (!in_array('shortsink', stream_get_wrappers(), true)) {
            stream_wrapper_register('shortsink', ShortSink::class);
        }

        $sink = new WritesReportFileSink();
        try {
            $sink->store('shortsink://truncated', '0123456789');
            $this->fail('a short write must not return quietly');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('writing shortsink://truncated failed', $message);
            // PHP's file_put_contents reports partial completion as false —
            // the diagnostic clause carries the stream's own accounting.
            $this->assertStringContainsString('bytes written', $message);
            $this->assertStringContainsString('delta 10', $message);
        }
    }

    public function testSchemeBearingTargetsNeverMintNativeParentDirectories(): void
    {
        // output-S31 (SHELL-CONV-12): a wrapper-addressed target is
        // addressed ENTIRELY to the wrapper. dirname('shortsink://x') is
        // the native RELATIVE path 'shortsink:/', so the venue's parent
        // admission used to recursive-mkdir a literal 'shortsink:'
        // directory into the working root on every wrapper write — the
        // empty litter the shell review found at the repo root. Pre-cure,
        // both absence assertions below FAIL because the run itself
        // mints the directory. The failure arm stays untouched: skipping
        // parent creation must not spare a wrapper that truncates.
        if (!in_array('shortsink', stream_get_wrappers(), true)) {
            stream_wrapper_register('shortsink', ShortSink::class);
        }
        $junk = (string) getcwd() . '/shortsink:';
        $this->assertDirectoryDoesNotExist($junk, 'precondition: no stale scheme-prefix directory at the working root');

        $sink = new WritesReportFileSink();
        try {
            $sink->store('shortsink://truncated', '0123456789');
            $this->fail('a short write must not return quietly');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('writing shortsink://truncated failed', $failure->getMessage());
        }
        $this->assertDirectoryDoesNotExist(
            $junk,
            'a scheme-bearing write target must not mint its scheme prefix as a native directory'
        );

        try {
            $sink->addLine('shortsink://truncated', '0123456789');
            $this->fail('the append leg speaks with the same admission voice');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('appending shortsink://truncated', $failure->getMessage());
        }
        $this->assertDirectoryDoesNotExist(
            $junk,
            'the append leg never mints a native parent for a wrapper-addressed target either'
        );

        // The no-over-refusal arm of the chosen mechanism: the skip is
        // scoped to scheme-bearing targets — native paths still get their
        // absent trees created exactly as before.
        $deep = $this->scratch('/s31-native');
        $sink->store($deep . '/a/b/report.json', '{}');
        $this->assertFileExists($deep . '/a/b/report.json');
    }

    public function testUnwritableDirectoryFailsLoudInsteadOfSucceedingQuietly(): void
    {
        $this->skipIfRoot('a chmod-0500 directory stays writable for root');
        $dir = $this->scratch('/locked');
        mkdir($dir, 0o775, true);
        chmod($dir, 0o500);

        $sink = new WritesReportFileSink();
        try {
            $sink->store($dir . '/report.json', '{}');
            $this->fail('writing into an unwritable directory must throw');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('writing ' . $dir . '/report.json failed', $failure->getMessage());
            $this->assertStringContainsString('Permission denied', $failure->getMessage());
        } finally {
            chmod($dir, 0o700);
        }
    }

    public function testUncreatableDirectoryNamesTheDirectoryAndTheReason(): void
    {
        $this->skipIfRoot('a chmod-0500 parent still admits mkdir for root');
        $parent = $this->scratch('/ro-parent');
        mkdir($parent, 0o775, true);
        chmod($parent, 0o500);

        $sink = new WritesReportFileSink();
        $target = $parent . '/deeper';
        try {
            $sink->makeRoom($target);
            $this->fail('mkdir into an unwritable parent must throw');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('creating directory ' . $target . ' failed', $failure->getMessage());
            $this->assertStringContainsString('Permission denied', $failure->getMessage());
            // E-55: the errno evidence stays, the decoration goes — and the
            // sentence names what to do about it.
            $this->assertStringContainsString('denies write access', $failure->getMessage());
            $this->assertStringNotContainsString('mkdir():', $failure->getMessage());
        }

        try {
            // Through the write leg the same refusal carries the missing
            // directory's name — the write never proceeds to pretend
            // success over a tree that was never made.
            $sink->store($parent . '/nested/report.json', '{}');
            $this->fail('a write behind an uncreatable directory must throw');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString(
                'creating directory ' . $parent . '/nested failed',
                $failure->getMessage()
            );
        } finally {
            chmod($parent, 0o700);
        }
    }

    public function testExistingNotADirectoryTargetSpeaksAnActionableSentence(): void
    {
        // E-55 (php-dup-finder-once-182), crafted proof 1: a regular file
        // planted at the addressed directory name — the EEXIST shape. Pre-
        // cure the refusal interpolated the raw 'mkdir(): File exists';
        // now it names the shape and the way forward, and the blocking
        // file is still refused loudly, never written through or around.
        $sink = new WritesReportFileSink();
        $dir  = $this->scratch('/e55-exists');
        mkdir($dir, 0o775, true);
        file_put_contents($dir . '/report', 'a file wearing a directory name');

        try {
            $sink->makeRoom($dir . '/report');
            $this->fail('mkdir over an existing regular file must throw');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('creating directory ' . $dir . '/report failed', $message);
            $this->assertStringContainsString('the target exists and is not a directory', $message);
            $this->assertStringNotContainsString('mkdir():', $message, 'the raw PHP error decoration must never reach the operator');
        }

        $this->assertSame(
            'a file wearing a directory name',
            file_get_contents($dir . '/report'),
            'the loud refusal never touches the blocking file'
        );
    }

    public function testParentChainThroughAFileSpeaksAnActionableSentence(): void
    {
        // E-55 crafted proof 2: a missing parent under a file component —
        // the recursive-creation walk the venue actually runs, hitting the
        // ENOTDIR shape. The whole-chain-through-a-file name is what the
        // operator needs; 'mkdir(): No such file or directory' is not.
        $sink = new WritesReportFileSink();
        $dir  = $this->scratch('/e55-through');
        mkdir($dir, 0o775, true);
        file_put_contents($dir . '/blocker', 'not a directory');

        try {
            $sink->store($dir . '/blocker/deep/report.json', '{}');
            $this->fail('a write whose parent chain runs through a file must throw');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('creating directory ' . $dir . '/blocker/deep failed', $message);
            $this->assertStringContainsString('a parent of the path exists and is not a directory', $message);
            $this->assertStringNotContainsString('mkdir():', $message, 'the raw PHP error decoration must never reach the operator');
        }

        $this->assertDirectoryDoesNotExist($dir . '/blocker/deep', 'a refused creation never plants a partial tree');
    }

    public function testUnmappedMkdirShapesKeepTheReasonMinusItsDecoration(): void
    {
        // E-55 default arm: an errno outside the voice map (here the
        // ENAMETOOLONG name-length ceiling) still arrives as a sentence,
        // carrying the captured reason as evidence — minus the function
        // prefix. Suppression is never an option: the refusal still throws.
        $sink = new WritesReportFileSink();
        $dir  = $this->scratch('/e55-longname');
        mkdir($dir, 0o775, true);

        try {
            $sink->makeRoom($dir . '/' . str_repeat('x', 300));
            $this->fail('an uncreatable (ENAMETOOLONG) directory must throw');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('the filesystem refused the creation (File name too long)', $message);
            $this->assertStringNotContainsString('mkdir():', $message, 'even unmapped shapes speak as sentences, not raw PHP errors');
        }
    }

    public function testVanishedWorkingDirectorySpeaksTheENOENTSentence(): void
    {
        // E-55 fix round 1 (review r1 Minor 1): the ENOENT arm is the
        // finding's OWN namesake shape — once-182 quotes 'mkdir(): No such
        // file or directory' — and was the only mapped branch without an
        // in-repo pin. Deterministic craft: stand inside a scratch
        // directory, delete that directory from under the process, then
        // address a RELATIVE write. mkdir under an unlinked cwd answers
        // ENOENT — the portable way to make the filesystem speak the
        // quoted shape; the venue refuses loudly with the vanished-
        // component sentence and the raw decoration never surfaces.
        $sink       = new WritesReportFileSink();
        $original   = getcwd();
        $this->assertIsString($original, 'precondition: the suite runs from a resolvable directory');
        $vanishDir  = $this->scratch('/e55-gone-cwd');
        mkdir($vanishDir, 0o775, true);

        try {
            chdir($vanishDir);
            rmdir($vanishDir); // the floor goes out from under the cwd

            try {
                $sink->store('sub/report.json', '{}');
                $this->fail('a write under an unlinked working directory must throw');
            } catch (ReportWriteException $failure) {
                $message = $failure->getMessage();
                $this->assertStringContainsString('creating directory sub failed', $message);
                $this->assertStringContainsString(
                    'a component of the path vanished while it was being created, '
                    . 'or the working directory itself no longer exists',
                    $message
                );
                $this->assertStringNotContainsString('mkdir():', $message, 'the namesake raw shape must speak as a sentence');
            }
        } finally {
            chdir($original);
        }

        // Cwd-poisoning guard: a leaked unlinked cwd would break every
        // later relative-path consumer in the suite process.
        $this->assertSame($original, getcwd(), 'the craft restores the suite working directory');
        $this->assertDirectoryDoesNotExist($vanishDir, 'the vanished floor stayed vanished (craft precondition held)');
    }

    public function testEnsureDirectoryIsNoopForExistingPresentAndEmptyPaths(): void
    {
        $sink = new WritesReportFileSink();
        $dir  = $this->scratch('/exists');
        mkdir($dir, 0o775, true);

        $sink->makeRoom($dir);   // exists → untouched
        $sink->makeRoom('');     // dirname('file') === '' → no-op
        $this->assertDirectoryExists($dir);
    }

    public function testWriteFileRefusesLeafSymlinkAndSparesTheLinkTarget(): void
    {
        // output-S06 (php-dup-finder-output-008): a report addressed to a
        // name an attacker already planted as a link must refuse loudly,
        // naming the target — never land its bytes on whatever the link
        // points at. Pre-cure this test FAILS because the write sails
        // through the link and overwrites the secret.
        $sink   = new WritesReportFileSink();
        $dir    = $this->scratch('/leaf-link');
        mkdir($dir, 0o775, true);
        $secret = $dir . '/secret.txt';
        file_put_contents($secret, 'original');
        $link   = $dir . '/report.json';
        symlink($secret, $link);

        try {
            $sink->store($link, 'ATTACKED');
            $this->fail('a pre-existing leaf symlink must not be written through');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('writing ' . $link . ' refused', $message);
            $this->assertStringContainsString('symbolic link', $message);
            $this->assertStringContainsString('target ' . $secret, $message);
            $this->assertStringContainsString('No bytes were written', $message);
        }

        $this->assertSame('original', file_get_contents($secret), 'the refusal must not write through the link');
        $this->assertTrue(is_link($link), 'the link survives the refusal as a link');
    }

    public function testAppendFileRefusesLeafSymlinkWithItsOwnVoice(): void
    {
        $sink   = new WritesReportFileSink();
        $dir    = $this->scratch('/append-link');
        mkdir($dir, 0o775, true);
        $secret = $dir . '/ledger.jsonl';
        file_put_contents($secret, "first\n");
        $link   = $dir . '/follow.jsonl';
        symlink($secret, $link);

        try {
            $sink->addLine($link, "second\n");
            $this->fail('appending through a pre-existing leaf symlink must throw');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('appending ' . $link . ' refused', $message);
            $this->assertStringContainsString('symbolic link', $message);
            $this->assertStringContainsString('target ' . $secret, $message);
        }

        $this->assertSame("first\n", file_get_contents($secret), 'the append must not write through the link');
    }

    public function testEnsureDirectoryRefusesPlantedDirectorySymlinkOnRealpathDivergence(): void
    {
        $sink    = new WritesReportFileSink();
        $dir     = $this->scratch('/planted');
        mkdir($dir, 0o775, true);
        $outside = $dir . '/real-output';
        mkdir($outside, 0o775, true);
        $planted = $dir . '/report';
        symlink($outside, $planted);

        try {
            $sink->makeRoom($planted);
            $this->fail('a planted directory symlink must not be admitted as the output directory');
        } catch (ReportWriteException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('creating directory ' . $planted . ' failed', $message);
            $this->assertStringContainsString('symbolic link', $message);
            $this->assertStringContainsString('target ' . $outside, $message);
            $this->assertStringContainsString('diverges from the expected non-link path', $message);
        }

        try {
            // Through the write leg the same planted directory refuses
            // BEFORE any byte: the parent admission gates every writeFile.
            $sink->store($planted . '/page.html', '<html/>');
            $this->fail('a write whose addressed parent is a planted link must throw');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('creating directory ' . $planted . ' failed', $failure->getMessage());
        }
        $this->assertSame([], glob($outside . '/*') ?: [], 'nothing lands through the planted directory');

        // The no-over-refusal arm: genuine absent trees are still made.
        $sink->makeRoom($dir . '/fresh/deeper');
        $this->assertDirectoryExists($dir . '/fresh/deeper');

        unlink($planted); // the sweep in tearDown cannot rmdir through a link — remove it as one
    }

    public function testEveryPlainWriteLegPassesThroughTheLinkRefusal(): void
    {
        // Grep invariant of acceptance 2, pinned as code: no plain
        // file_put_contents leg in the venue is reachable without the
        // output-S06 admission check; only the atomic leg's fresh random
        // temp may write ungated (its rename swaps the link itself).
        $source = file_get_contents(__DIR__ . '/../../../src/Reporting/WritesReportFile.php');
        $this->assertIsString($source, 'the venue source must be readable for the admission invariant');

        $functionStart = -1;
        $guardSeen     = -1;
        $plainLegs     = 0;

        foreach (explode("\n", $source) as $index => $line) {
            if (preg_match('/function [a-zA-Z]+\(/', $line) === 1) {
                $functionStart = $index;
                $guardSeen     = -1;
            }
            if ($guardSeen === -1 && str_contains($line, '$this->refuseLinkRoutedTarget(')) {
                $guardSeen = $index;
            }
            if (!str_contains($line, 'file_put_contents(')) {
                continue;
            }
            $plainLegs++;
            if (str_contains($line, '$temp')) {
                continue; // atomic leg: temp+rename, reviewer-verified unchanged
            }
            $this->assertGreaterThan(
                $functionStart,
                $guardSeen,
                'plain file_put_contents on source line ' . ($index + 1) . ' is reachable without the link refusal'
            );
        }

        $this->assertSame(3, $plainLegs, 'the venue holds exactly three file_put_contents call sites: write, append, atomic temp');
    }

    public function testAppendFileAddsAndChecksEveryLine(): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('no /dev/full on this host');
        }
        $sink = new WritesReportFileSink();
        $file = $this->scratch('/ledger.jsonl');

        $sink->addLine($file, "first\n");
        $sink->addLine($file, "second\n");
        $this->assertSame("first\nsecond\n", file_get_contents($file));

        try {
            $sink->addLine('/dev/full', "third\n");
            $this->fail('appending to /dev/full must not return quietly');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('appending /dev/full failed', $failure->getMessage());
            $this->assertStringContainsString('landed 0 of 6 bytes', $failure->getMessage());
        }
    }

    public function testFuzzCorpusManifestIsNeverClaimedOverUnwrittenFiles(): void
    {
        $this->skipIfRoot('a chmod-0500 corpus directory stays writable for root');
        $dir = $this->scratch('/corpus');
        mkdir($dir, 0o775, true);
        chmod($dir, 0o500);

        $generator = new FuzzCorpusGenerator();
        $plan      = ['notify' => [['value' => '1'], ['value' => '2']]];

        try {
            $generator->generate($dir, $plan);
            $this->fail('a corpus whose files cannot land must never return a manifest');
        } catch (ReportWriteException $failure) {
            $this->assertStringContainsString('writing ' . $dir . '/notify_000.php failed', $failure->getMessage());
            chmod($dir, 0o700);
            // The manifest is a ground-truth claim: nothing may exist for it
            // to lie about.
            $this->assertSame([], glob($dir . '/*.php') ?: []);
        } finally {
            @chmod($dir, 0o700);
        }
    }

    public function testHappyPathFuzzCorpusStillLandsEveryClaimedFile(): void
    {
        $dir = $this->scratch('/corpus-ok');
        $generator = new FuzzCorpusGenerator();
        $plan      = ['notify' => [['value' => '1'], ['value' => '2']]];

        $manifest = $generator->generate($dir, $plan);

        $this->assertCount(2, $manifest);
        foreach ($manifest as $row) {
            $this->assertFileExists($row['file']);
        }
    }
}

/**
 * Minimal visible surface over the trait for pinning: public wrappers for
 * the three protected venue arms.
 */
final class WritesReportFileSink
{
    use WritesReportFile;

    public function store(string $path, string $content): void
    {
        $this->writeFile($path, $content);
    }

    public function addLine(string $path, string $content): void
    {
        $this->appendFile($path, $content);
    }

    public function makeRoom(string $dir): void
    {
        $this->ensureDirectory($dir);
    }
}

/**
 * A user-space stream that accepts half of every buffer — the lying,
 * truncating disk shape PHP's file layer surfaces as a short-write notice
 * and a false return from file_put_contents().
 */
final class ShortSink
{
    /** @var resource|null */
    public $context;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $n = intdiv(strlen($data), 2);
        $this->position += $n;
        return $n;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /**
     * @return bool
     */
    public function stream_seek(int $offset, int $whence)
    {
        $this->position = $offset;
        return true;
    }

    public function stream_close(): void
    {
    }
}
