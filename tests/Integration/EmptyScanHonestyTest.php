<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\JsonSchemaSpec;

/**
 * E-12 (php-dup-finder-once-087 + once-183) — empty-scan honesty.
 *
 * Two contracts, both driven through the REAL `bin/phpdup` binary (the
 * same child-process surface CliSmokeTest pins, because sinks and exit
 * codes are exactly the process-level promise):
 *
 *  1. once-087: a demanded sink is a promise. ReportStage used to
 *     short-circuit whenever the scanner found zero files, so an
 *     excluded-everything or all-unreadable scan left --json/--html
 *     targets MISSING while CI was told to gate on them. Now every
 *     completed run writes the demanded sinks with a valid empty report
 *     (zero clusters, zero-int counters, the run's scan_notes) — the
 *     payload satisfies the unarmed JsonSchemaSpec 1.10 shape.
 *
 *  2. once-183: a scan that skipped EVERY file must not exit 0 like a
 *     clean scan. Zero files + at least one scan note refuses at exit 2
 *     with the named `phpdup: scan skipped every file` line on STDERR
 *     (the E-15 voice law: refusals never ride stdout), AFTER the sinks
 *     landed. The counter-case the plan wording adjudicates: zero files
 *     with an EMPTY note channel (an empty directory, or an
 *     exclude-everything posture) is the operator asking to scan nothing
 *     — that stays a clean exit 0 with the sinks written, because
 *     nothing was skipped.
 */
final class EmptyScanHonestyTest extends TestCase
{
    /** Wall-clock deadline per child process (CliSmokeTest law). */
    private const TIMEOUT_S = 120.0;

    /** The named all-skipped refusal line, minus its formatter tags. */
    private const REFUSAL = 'phpdup: scan skipped every file';

    private string $tmp;

    protected function setUp(): void
    {
        if (!is_file(self::repoRoot() . '/bin/phpdup')) {
            $this->markTestSkipped('harness cannot find bin/phpdup relative to tests/');
        }
        $this->tmp = sys_get_temp_dir() . '/phpdup_e12_' . uniqid('t', true);
        mkdir($this->tmp . '/cache', 0o775, true);
    }

    protected function tearDown(): void
    {
        // chmod-000 crafts must not outlive the test (nor block removal).
        foreach (glob($this->tmp . '/locked*') ?: [] as $dir) {
            @chmod($dir, 0o755);
        }
        $this->removeDir($this->tmp);
    }

    /**
     * once-087 acceptance (a): every file excluded + a demanded --json and
     * --html sink. The sinks EXIST, the JSON is the valid empty shape
     * (zero clusters, empty scan_notes — an exclusion is not a skip — and
     * exactly the 17 unconditional summary keys of the unarmed schema),
     * and the clean-exit adjudication holds: an exclude-everything scan
     * with no scan notes stays rc 0.
     */
    public function testExcludedEverythingStillWritesDemandedSinks(): void
    {
        $corpus = $this->makePhpTree('corpus', 2);
        $json   = $this->tmp . '/out.json';
        $html   = $this->tmp . '/out.html';

        $run = $this->cli(
            ['analyze', $corpus, '--json', $json, '--html', $html],
            ['exclude' => ['**']],
        );

        $this->assertSame(0, $run['exit'], "excluded-everything scan must stay clean:\n" . $run['combined']);
        $this->assertStringNotContainsString(self::REFUSAL, $run['combined']);
        $this->assertFileExists($json, 'a demanded --json sink must never be withheld on a zero-file scan');
        $this->assertDirectoryExists($html);
        $this->assertFileExists($html . '/index.html');

        $payload = json_decode((string) file_get_contents($json), true);
        $this->assertIsArray($payload);
        $this->assertSame(JsonSchemaSpec::SCHEMA_VERSION, $payload['schema_version']);
        $this->assertSame([], $payload['clusters'], 'the empty report carries zero clusters');
        $this->assertSame(array_keys(JsonSchemaSpec::summaryShape()), array_keys($payload['summary']),
            'the unarmed empty payload must carry exactly the schema-belt summary keys — no new key');
        $this->assertSame(0, $payload['summary']['files_scanned']);
        $this->assertSame(0, $payload['summary']['clusters']);
        $this->assertSame([], $payload['summary']['scan_notes'],
            'excluded files are not skipped files: no scan notes, no exit 2');
    }

    /**
     * once-183 acceptance (b): a tree whose every file is unreadable
     * (chmod-000). The scan note fires the exit-2 door: rc 2, the named
     * refusal on STDERR (never stdout — E-15 voice law), and the demanded
     * sink STILL lands first, carrying the note in summary.scan_notes.
     */
    public function testAllUnreadableTreeRefusesAtExit2AfterWritingSinks(): void
    {
        $locked = $this->makePhpTree('locked', 1);
        chmod($locked, 0o000);

        $json = $this->tmp . '/out-locked.json';
        $run  = $this->cli(['analyze', $locked, '--json', $json]);
        chmod($locked, 0o755);

        $this->assertSame(2, $run['exit'], "all-skipped scan must refuse at exit 2:\n" . $run['combined']);
        $this->assertStringContainsString(self::REFUSAL, $run['err'], 'the named refusal rides STDERR');
        $this->assertStringNotContainsString(self::REFUSAL, $run['out'], 'the refusal never rides stdout');
        $this->assertStringContainsString('phpdup: warning: skipped unreadable path', $run['err'],
            'the per-path detail names which path was skipped');
        $this->assertFileExists($json, 'exit 2 must not withhold the demanded sink — the empty report is the evidence');

        $payload = json_decode((string) file_get_contents($json), true);
        $this->assertIsArray($payload);
        $this->assertSame([], $payload['clusters']);
        $this->assertNotSame([], $payload['summary']['scan_notes'],
            'the refused scan still discloses its notes in the report (E-03 channel)');
        $this->assertSame(
            array_values(array_filter(
                $payload['summary']['scan_notes'],
                static fn(string $n): bool => str_contains($n, $locked),
            )),
            $payload['summary']['scan_notes'],
            'every note names the skipped path',
        );
    }

    /**
     * The adjudicated middle case (plan wording: exit 2 conditions on
     * skipNotes non-empty): an EMPTY directory yields files==0 with an
     * empty note channel — nothing was skipped, so the run is a clean
     * scan. rc 0, sinks written, no refusal.
     */
    public function testEmptyDirectoryIsCleanNotRefused(): void
    {
        $empty = $this->tmp . '/emptydir';
        mkdir($empty, 0o775, true);

        $json = $this->tmp . '/out-empty.json';
        $run  = $this->cli(['analyze', $empty, '--json', $json]);

        $this->assertSame(0, $run['exit'], "zero files with zero notes stays clean:\n" . $run['combined']);
        $this->assertStringNotContainsString(self::REFUSAL, $run['combined']);
        $this->assertFileExists($json);
        $payload = json_decode((string) file_get_contents($json), true);
        $this->assertIsArray($payload);
        $this->assertSame([], $payload['summary']['scan_notes']);
        $this->assertSame([], $payload['clusters']);
    }

    /**
     * The sink promise is posture-independent: with no demanded sink at
     * all a zero-file run still exits 0 on an exclude-everything scan and
     * writes nothing anywhere — the fix writes demanded sinks, it does not
     * invent undemanded ones.
     */
    public function testNoSinkDemandedWritesNothingButStaysClean(): void
    {
        $corpus = $this->makePhpTree('nosink', 1);
        $run    = $this->cli(['analyze', $corpus], ['exclude' => ['**']]);

        $this->assertSame(0, $run['exit'], $run['combined']);
        $this->assertStringNotContainsString('json report', $run['out'],
            'no demanded sink means no sink announcement');
    }

    // ------------------------------------------------------------- harness

    /**
     * Drive the real binary as a child process: stdin closed immediately,
     * stdout/stderr collected under a wall deadline, an absolute throwaway
     * cache_dir carried in the config file (CliSmokeTest harness laws).
     *
     * @param list<string>     $args
     * @param array<string,mixed> $cfgExtra extra root-config keys
     *
     * @return array{exit:int,out:string,err:string,combined:string}
     */
    private function cli(array $args, array $cfgExtra = [], float $timeout = self::TIMEOUT_S): array
    {
        $cfgPath = $this->tmp . '/cfg.json';
        $this->assertNotFalse(file_put_contents($cfgPath, (string) json_encode(
            ['cache_dir' => $this->tmp . '/cache'] + $cfgExtra,
        )));

        $cmd = array_merge([PHP_BINARY, self::repoRoot() . '/bin/phpdup'], $args, ['-c', $cfgPath]);
        $proc = proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tmp,
        );
        $this->assertIsResource($proc, 'proc_open refused ' . implode(' ', $cmd));

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out      = '';
        $err      = '';
        $deadline = microtime(true) + $timeout;
        $outOpen  = true;
        $errOpen  = true;
        while ($outOpen || $errOpen) {
            $read = array_filter([$outOpen ? $pipes[1] : null, $errOpen ? $pipes[2] : null]);
            $w = $e = null;
            if ($read !== [] && stream_select($read, $w, $e, 1) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($stream === $pipes[1]) {
                        $out .= $chunk === false ? '' : $chunk;
                    } else {
                        $err .= $chunk === false ? '' : $chunk;
                    }
                }
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                $this->fail(sprintf('phpdup child timed out after %.0fs: %s', $timeout, implode(' ', $args)));
            }
            if (@feof($pipes[1])) {
                $outOpen = false;
            }
            if (@feof($pipes[2])) {
                $errOpen = false;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($proc), 'out' => $out, 'err' => $err, 'combined' => $out . $err];
    }

    /** Create $this->tmp/$name with $n tiny PHP files; return its path. */
    private function makePhpTree(string $name, int $n): string
    {
        $dir = $this->tmp . '/' . $name;
        mkdir($dir, 0o775, true);
        for ($i = 1; $i <= $n; $i++) {
            file_put_contents(
                $dir . '/a' . $i . '.php',
                "<?php\nclass E12{$name}{$i} {\n    public function f(): int\n    {\n        \$x = {$i};\n        return \$x + 1;\n    }\n}\n",
            );
        }
        return $dir;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isDir()) {
                @chmod($entry->getPathname(), 0o755);
                @rmdir($entry->getPathname());
            } else {
                @chmod($entry->getPathname(), 0o644);
                @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
    }
}
