<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ServeCommand;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * sh-31 (php-dup-finder-shell-033): the worker's confinement root is a
 * REQUIRED spawn argument.
 *
 * The finding: bin/phpdup-worker mapped an absent/empty third argument to
 * null and its only root check ran behind a `!== null` screen — so losing
 * the root argument did not fail, it silently dropped the confinement
 * layer and the worker answered jobs with NO path re-validation. A
 * security default that degrades to the unsafe posture on a typo is not a
 * default; startup now refuses when the root is absent, empty, or not a
 * directory.
 *
 * The pins here are the entry-point contract (the refusal text, the exit
 * code, the absence of a bound socket) plus the spawn-shape half of the
 * same contract: ServeCommand hands the root as the third argv token, so
 * a daemon spawn in the shipped posture always satisfies it.
 */
final class WorkerSpawnContractTest extends TestCase
{
    /** Seconds a spawn may take before the test kills it (refusals exit instantly). */
    private const SPAWN_TIMEOUT_S = 10.0;

    private string $sandbox;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup-sh31-' . bin2hex(random_bytes(4));
        if (!is_dir($dir) && !mkdir($dir, 0o700, true)) {
            $this->markTestSkipped("cannot create the spawn sandbox {$dir}");
        }
        $this->sandbox = $dir;
    }

    protected function tearDown(): void
    {
        // The sandbox holds the results/ dir (and anything a regression that
        // did start listening could have written into it): clean it as a
        // tree, or every run littered a directory the @rmdir could never
        // remove while it was non-empty.
        $this->removeTree($this->sandbox);
    }

    private function removeTree(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                $this->removeTree($entry);
            } else {
                @unlink($entry);
            }
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------------
    // The refusal legs: no root, an empty root, or a root that is not a
    // directory must never become a listening worker.
    // ------------------------------------------------------------------

    public function testMissingServeRootRefusesStartupWithoutBinding(): void
    {
        $socket = $this->sandbox . '/worker.sock';
        $resultDir = $this->sandbox . '/results';
        $this->makeDir($resultDir);

        // The verbatim acceptance shape: socket + results, no third token.
        [$exit, $stdout, $stderr] = $this->runWorker([$socket, $resultDir]);

        $this->assertSame(1, $exit, 'a worker spawn without the root must exit non-zero');
        $this->assertStringContainsString('serve-root is required', $stderr);
        $this->assertStringContainsString('third argument', $stderr, 'the refusal names the missing argument');
        $this->assertSame('', $stdout, 'startup refusals speak on stderr, never stdout');
        $this->assertFileDoesNotExist($socket, 'a refused startup must never bind its socket');
    }

    public function testEmptyServeRootRefusesStartup(): void
    {
        $socket = $this->sandbox . '/worker.sock';
        $resultDir = $this->sandbox . '/results';
        $this->makeDir($resultDir);

        // The old code folded '' into null (skipping validation entirely);
        // the empty string is a lost root, not a confinement choice.
        [$exit, $stdout, $stderr] = $this->runWorker([$socket, $resultDir, '']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('serve-root is required', $stderr);
        $this->assertFileDoesNotExist($socket);
        $this->assertSame('', $stdout);
    }

    public function testNonDirectoryServeRootRefusesStartup(): void
    {
        $socket = $this->sandbox . '/worker.sock';
        $resultDir = $this->sandbox . '/results';
        $this->makeDir($resultDir);

        [$exit, $stdout, $stderr] = $this->runWorker([$socket, $resultDir, $this->sandbox . '/not-a-root']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('serve-root is not a directory', $stderr);
        $this->assertFileDoesNotExist($socket);
        $this->assertSame('', $stdout);
    }

    public function testMissingRootRefusalOutranksTheResultDirLeg(): void
    {
        $socket = $this->sandbox . '/worker.sock';

        // The spawn lost BOTH the root and a usable result dir. The security
        // refusal is the sentence the operator needs — the startup order
        // must not bury it behind the plumbing error.
        [$exit, $stdout, $stderr] = $this->runWorker([$socket, $this->sandbox . '/missing-results']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('serve-root is required', $stderr);
        $this->assertStringNotContainsString('result-dir', $stderr);
        $this->assertSame('', $stdout);
    }

    // ------------------------------------------------------------------
    // The usage posture: no arguments still prints the help, and the help
    // itself must speak the required form (brackets would re-advertise
    // the optional root this step removed).
    // ------------------------------------------------------------------

    public function testUsageLineAdvertisesTheRootAsRequired(): void
    {
        [$exit, $stdout] = $this->runWorker([]);

        $this->assertSame(0, $exit, 'bare invocation stays the documented usage path');
        $this->assertStringContainsString('<socket-path> <result-dir> <serve-root>', $stdout);
        $this->assertStringNotContainsString('[<serve-root>]', $stdout, 'the root is no longer bracketed as optional');
        $this->assertStringContainsString('Confinement root (required)', $stdout);
    }

    // ------------------------------------------------------------------
    // Spawn-shape pin: the daemon's argv always carries the root, so the
    // required-argument contract above can never strand a real serve run.
    // ------------------------------------------------------------------

    public function testServeCommandOptionDefaultsToANonEmptyRoot(): void
    {
        $command = new ServeCommand();
        $default = $command->getDefinition()->getOption('serve-root')->getDefault();

        $this->assertIsString($default);
        $this->assertNotSame('', $default, 'the shipped default resolves to a real root, never the empty string');
    }

    public function testWorkerSpawnArgvAlwaysCarriesTheRootToken(): void
    {
        $command = new ServeCommand();
        $root = (string) $command->getDefinition()->getOption('serve-root')->getDefault();
        $method = new ReflectionMethod(ServeCommand::class, 'workerCommand');

        $line = $method->invoke($command, '/worker bin/phpdup-worker', '/tmp/w.sock', '/tmp/results', $root);

        $this->assertSame(
            escapeshellarg('/worker bin/phpdup-worker') . ' '
            . escapeshellarg('/tmp/w.sock') . ' '
            . escapeshellarg('/tmp/results') . ' '
            . escapeshellarg($root),
            $line,
            'the spawn line is exactly bin + socket + results + root: the root token is never dropped'
        );
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * Run the real worker entry point with argv tokens, capturing both
     * streams and the exit code. A refusal exits on its own; the deadline
     * kill is the belt so a regression that starts listening can never
     * hang the suite (the socket lives in the sandbox and dies with it).
     *
     * @param list<string> $args
     * @return array{0:int,1:string,2:string}
     */
    private function runWorker(array $args): array
    {
        $cmd = array_merge([PHP_BINARY, dirname(__DIR__, 3) . '/bin/phpdup-worker'], $args);
        $proc = proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->sandbox,
        );
        $this->assertIsResource($proc, 'proc_open refused ' . implode(' ', $cmd));

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + self::SPAWN_TIMEOUT_S;
        while (microtime(true) < $deadline) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (!proc_get_status($proc)['running']) {
                break;
            }
            usleep(20_000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return [$exit, $stdout, $stderr];
    }

    private function makeDir(string $dir): void
    {
        $this->assertTrue(mkdir($dir, 0o700, true), "cannot create {$dir}");
    }
}
