<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline;

use Phpdup\Reporting\ReportWriteException;
use Phpdup\Reporting\WritesReportFile;
use PHPUnit\Framework\TestCase;

/**
 * once-011 (E-10): the stdout sink addresses `-` and `/dev/stdout`.
 *
 * The historical posture planted a literal `./-` file (a RELATIVE name, so
 * it moved with the working directory) where the whole-file venue legs
 * should place bytes on the process stdout; `/dev/stdout` addressed the
 * same stream. The dispatch lives in WritesReportFile and is pinned here
 * three ways: child-process venue pins (stdout is a process-level stream —
 * an in-process capture could not honestly prove the fd it lands on), the
 * atomic leg's way-forward refusal (in-process, safe: the refusal throws
 * before any filesystem or stream touch), and the real end-to-end shape of
 * the finding's acceptance (`bin/phpdup analyze <fx> --json=-` from a
 * chdir'd /tmp fixture copy — never the checkout).
 */
final class StdoutSinkTest extends TestCase
{
    private const TIMEOUT_S = 120.0;

    /** Venue surface for the child scripts: expose the protected legs. */
    private const CHILD_PRELUCE = <<<'PHP'
        $writer = new class {
            use Phpdup\Reporting\WritesReportFile;
            public function put(string $path, string $content): void
            {
                $this->writeFile($path, $content);
            }
            public function putAppended(string $path, string $content): void
            {
                $this->appendFile($path, $content);
            }
        };
        PHP;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup_e10_' . uniqid('t', true);
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
    }

    // ------------------------------------------------------------------
    // venue legs, pinned through child processes (real fd 1)
    // ------------------------------------------------------------------

    public function testDashIsTheStdoutSinkAndPlantsNoFileEvenWhenChdirred(): void
    {
        $payload = "{\"schema_version\": \"pin\"}\n";
        $work    = $this->tmp . '/work';   // deep subdirectory: the former litter's home
        mkdir($work, 0o775, true);

        $script = $this->childScript('
            chdir(%1$s);
            $writer->put("-", %2$s);
        ', $work, $payload);

        $run = $this->spawn($script, $work);
        $this->assertSame(0, $run['exit'], $run['combined']);
        $this->assertSame($payload, $run['stdout'], 'the dash sink lands exactly the payload on stdout');
        $this->assertFileDoesNotExist($work . '/-', 'the literal ./- litter the address once planted must never return');
        $this->assertFileDoesNotExist($this->tmp . '/-', 'no litter one level up either');
    }

    public function testDevStdoutSpellingRidesTheSameSink(): void
    {
        $payload = "prometheus_metric 1\n";
        $work    = $this->tmp . '/work';
        mkdir($work, 0o775, true);

        $script = $this->childScript('
            chdir(%1$s);
            $writer->put("/dev/stdout", %2$s);
        ', $work, $payload);

        $run = $this->spawn($script, $work);
        $this->assertSame(0, $run['exit'], $run['combined']);
        $this->assertSame($payload, $run['stdout'], 'the spelled-out device address means the same stream');
        $this->assertFileDoesNotExist($work . '/-', 'the dispatch never plants the relative name');
    }

    public function testAppendLegSpeaksTheSinkOnceUnderTheSameAccounting(): void
    {
        $line    = "{\"record\": \"single-leg\"}\n";
        $work    = $this->tmp . '/work';
        mkdir($work, 0o775, true);

        $script = $this->childScript('
            chdir(%1$s);
            $writer->putAppended("-", %2$s);
        ', $work, $line);

        $run = $this->spawn($script, $work);
        $this->assertSame(0, $run['exit'], $run['combined']);
        $this->assertSame($line, $run['stdout'], 'a stream has no history to append around — the line lands exactly once');
        $this->assertFileDoesNotExist($work . '/-', 'the append leg never plants the relative name either');
    }

    public function testOrdinaryRelativeTargetsStillWriteFiles(): void
    {
        // The dispatch carves out exactly the two sink addresses: every other
        // name (including awkward relatives) keeps the file posture, so the
        // default sinks — every golden — stay byte-identical.
        $work   = $this->tmp . '/work';
        $target = $work . '/report.json';
        mkdir($work, 0o775, true);

        $script = $this->childScript('
            $writer->put(%2$s, %3$s);
        ', $work, $target, "{\"kept\": \"file posture\"}");

        $run = $this->spawn($script, $work);
        $this->assertSame(0, $run['exit'], $run['combined']);
        $this->assertSame('{"kept": "file posture"}', (string) @file_get_contents($target));
        $this->assertSame('', $run['stdout'], 'a named file never streams on stdout');
    }

    // ------------------------------------------------------------------
    // atomic leg: way-forward refusal (throws before any touch — in-process safe)
    // ------------------------------------------------------------------

    public function testAtomicLegRefusesTheStdoutAddressWithWayForwardText(): void
    {
        $venue = $this->inProcessVenue();

        foreach (['-', '/dev/stdout'] as $address) {
            try {
                $venue->putAtomic($address, 'x');
                $this->fail('the atomic leg must refuse the stdout address ' . $address);
            } catch (ReportWriteException $e) {
                $this->assertStringContainsString('stdout', $e->getMessage(), 'the refusal names the stream');
                $this->assertStringContainsString('real file path', $e->getMessage(), 'the refusal points the way forward');
                $this->assertStringContainsString('No bytes were written', $e->getMessage());
            }
        }
    }

    public function testAtomicLegKeepsItsRenamePostureForNamedTargets(): void
    {
        $venue  = $this->inProcessVenue();
        $target = $this->tmp . '/artifact.txt';
        file_put_contents($target, 'old bytes');
        $venue->putAtomic($target, 'new bytes');
        $this->assertSame('new bytes', (string) file_get_contents($target));
    }

    // ------------------------------------------------------------------
    // end-to-end: the finding's acceptance shape (law1-safe: /tmp corpus)
    // ------------------------------------------------------------------

    public function testBinJsonDashStreamsTheReportFromAChdirWorkDirectory(): void
    {
        $fx   = $this->tmp . '/fx';
        $work = $this->tmp . '/work';
        $this->plantCloneFamily($fx);
        mkdir($work, 0o775, true);

        // -q: the machine-parseable posture the docs promise — stdout
        // carries exactly the JSON dump, no report body, no announce.
        $run = $this->phpdup(['analyze', $fx, '--json=-', '-q', '-c', $this->cfg()], $work);
        $this->assertSame(0, $run['exit'], $run['combined']);
        $decoded = json_decode($run['stdout'], true);
        $this->assertIsArray($decoded, 'quiet-mode stdout is the JSON dump, byte-parseable: ' . substr($run['stdout'], 0, 200));
        $this->assertGreaterThanOrEqual(1, $decoded['summary']['clusters'], 'the planted family is reported');

        // The litter door: nothing named '-' anywhere in the tree the
        // command ran from, and no artifact file was written either.
        $this->assertFileDoesNotExist($work . '/-');
        $this->assertFileDoesNotExist($fx . '/-');
        $this->assertSame([], $this->dashNamed($this->tmp), 'no dash-named litter anywhere under the run root');

        // No -q: the report body and announce ride the same stream around
        // the payload (documented mixed posture) — still zero litter.
        $loud = $this->phpdup(['analyze', $fx, '--json=-', '-c', $this->cfg()], $work);
        $this->assertSame(0, $loud['exit'], $loud['combined']);
        $this->assertStringContainsString('"summary"', $loud['stdout'], 'the dump is on stdout, not in a planted file');
        $this->assertStringContainsString('json report → -', $loud['stdout'], 'the announce names the addressed sink');
        $this->assertSame([], $this->dashNamed($this->tmp), 'the loud leg plants nothing either');
    }

    public function testBinDevStdoutSpellingStreamsToo(): void
    {
        $fx   = $this->tmp . '/fx';
        $work = $this->tmp . '/work';
        $this->plantCloneFamily($fx);
        mkdir($work, 0o775, true);

        $run = $this->phpdup(['analyze', $fx, '--json=/dev/stdout', '-q', '-c', $this->cfg()], $work);
        $this->assertSame(0, $run['exit'], $run['combined']);
        $this->assertIsArray(json_decode($run['stdout'], true), 'the device spelling streams the same dump');
        $this->assertSame([], $this->dashNamed($this->tmp));
    }

    // ------------------------------------------------------------------
    // plumbing
    // ------------------------------------------------------------------

    /**
     * A tiny in-process view over the trait for the legs that never touch a
     * stream on the asserted path (refusals) or write named files.
     */
    private function inProcessVenue(): object
    {
        return new class {
            use WritesReportFile;
            public function putAtomic(string $path, string $content): void
            {
                $this->writeFileAtomic($path, $content);
            }
        };
    }

    /** Builds a child script that boots the autoloader, then runs $body. */
    private function childScript(string $body, string ...$sprintfArgs): string
    {
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $prelude  = self::CHILD_PRELUCE;
        $body     = trim($body);
        if ($sprintfArgs !== []) {
            $body = vsprintf($body, array_map(static fn(string $v): string => var_export($v, true), $sprintfArgs));
        }
        $path = $this->tmp . '/child-' . uniqid('c', true) . '.php';
        file_put_contents($path, "<?php\nrequire $autoload;\nuse Phpdup\\Reporting\\WritesReportFile;\n$prelude\n$body\n");
        return $path;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string, combined: string}
     */
    private function spawn(string $script, string $cwd): array
    {
        return $this->spawnProc([PHP_BINARY, $script], $cwd);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string, combined: string}
     */
    private function phpdup(array $args, string $cwd): array
    {
        return $this->spawnProc(array_merge([PHP_BINARY, dirname(__DIR__, 3) . '/bin/phpdup'], $args), $cwd);
    }

    /**
     * @param list<string> $cmd
     * @return array{exit: int, stdout: string, stderr: string, combined: string}
     */
    private function spawnProc(array $cmd, string $cwd): array
    {
        $proc = proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
        );
        $this->assertIsResource($proc, 'proc_open refused ' . implode(' ', $cmd));

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out      = '';
        $err      = '';
        $deadline = microtime(true) + self::TIMEOUT_S;
        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                $this->fail('child exceeded ' . self::TIMEOUT_S . 's: ' . implode(' ', $cmd));
            }
            usleep(50_000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'stdout' => $out, 'stderr' => $err, 'combined' => $out . $err];
    }

    /** Two sibling files with one obvious clone family the clusterer keeps. */
    private function plantCloneFamily(string $dir): void
    {
        mkdir($dir, 0o775, true);
        $tpl = <<<'PHP'
            <?php
            function NAME_one(int $n): int
            {
                $total = 0;
                for ($i = 0; $i < $n; $i++) { $total += $i; }
                for ($j = 0; $j < $n; $j++) { $total -= $j; }
                return max(0, $total);
            }
            PHP;
        file_put_contents($dir . '/s1.php', str_replace('NAME_one', 'sinkOne', $tpl));
        file_put_contents($dir . '/s2.php', str_replace('NAME_one', 'sinkTwo', $tpl));
    }

    /** Pin the sink behavior, not the tuning floor / cache location. */
    private function cfg(): string
    {
        $path = $this->tmp . '/cfg.json';
        file_put_contents($path, (string) json_encode([
            'cache_dir'          => $this->tmp . '/cache',
            'min_cluster_impact' => 0,
        ]));
        return $path;
    }

    /** Every dash-named entry under the run root (the litter census). */
    private function dashNamed(string $dir): array
    {
        $found = [];
        $it    = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $entry) {
            if ($entry->getFilename() === '-') {
                $found[] = $entry->getPathname();
            }
        }
        return $found;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
