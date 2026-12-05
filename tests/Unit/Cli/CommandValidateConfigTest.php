<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\ConfigLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * shell-S06 (php-dup-finder-shell-007).
 *
 * The `--validate-config` door used to slurp the config file WHOLE
 * (file_get_contents with no cap — the FUZZ probe measured a 50 MB input
 * at 65.4 s) and ran an unbounded, depth-agnostic json_decode on it. Worse,
 * a failed read (chmod 000, a FIFO, a device node) returned false, which
 * the door laundered into "config file is not valid JSON" — pointing the
 * user at their syntax when the OS had refused the OPEN.
 *
 * The door now routes through ConfigLoader::decodeConfigFile() — THE one
 * bounded, loud seam (shell-029 lineage) — so the exit-2 refusal grammar
 * keeps its documented 0/2 contract while each failure names its true
 * shape. Pinned here end-to-end through the argv door (Application::run,
 * auto-exit off, KindsEmptyRosterAdmissionTest idiom):
 *  (a) a valid config admits with exit 0;
 *  (b) a schema-invalid config refuses exit 2 through validate() (grammar
 *      untouched by this step);
 *  (c) the THREE-WAY distinction: cannot-read (OS reason, or exists-but-
 *      not-regular for FIFO/directory — refused BEFORE any open, so the
 *      door never blocks on an empty FIFO) vs not-valid-JSON (real
 *      JsonException in parens) vs too-large (cap breach, bounded read);
 *  (d) the anti-laundering arms: malformed never says "could not be read",
 *      unreadable never says "not valid JSON", missing keeps "not found".
 */
final class CommandValidateConfigTest extends TestCase
{
    /** @var list<string> temp paths needing permission restore before unlink */
    private array $chmodBack = [];

    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        foreach ($this->chmodBack as $path) {
            @chmod($path, 0o644);
        }
        $this->chmodBack = [];
        if ($this->tmpDir !== null) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    // ── (a)/(b) admission + untouched schema grammar ─────────────────────

    public function testValidConfigAdmitsWithExitZero(): void
    {
        $file = $this->write('{"min_block_size": 10}');
        [$exit, $output] = $this->runDoor($file);
        self::assertSame(0, $exit, 'a valid config must exit 0');
        self::assertStringContainsString('config OK: ' . $file, $output);
    }

    public function testSchemaInvalidConfigRefusesWithExitTwoThroughValidate(): void
    {
        // Decodes fine — the refusal comes from validate(), whose message
        // grammar this step must not move.
        $file = $this->write('{"similarity_threshold": 1.5}');
        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringStartsWith('phpdup: ', trim($output));
        self::assertStringContainsString('similarity_threshold', $output);
        self::assertStringNotContainsString('config OK', $output);
    }

    // ── (c) the three-way distinction matrix ─────────────────────────────

    public function testMalformedJsonNamesTheRealFailureNotAStreamProblem(): void
    {
        $file = $this->write('{oops');
        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringContainsString('config file is not valid JSON (Syntax error): ' . $file, $output);
        self::assertStringNotContainsString('could not be read', $output,
            'a syntax breach must never wear the cannot-read grammar');
    }

    public function testOversizedConfigRefusedByTheBoundedCap(): void
    {
        // cap + 1 bytes, written HERMETIC to /tmp (str_repeat — the point
        // is that the door's READ is bounded too: the refusal arrives from
        // a capped probe, not a whole-file slurp).
        $file = $this->write(str_repeat(' ', ConfigLoader::MAX_CONFIG_FILE_BYTES + 1));
        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringContainsString(
            'config file exceeds the size cap of ' . ConfigLoader::MAX_CONFIG_FILE_BYTES . ' bytes: ' . $file,
            $output,
        );
        self::assertStringNotContainsString('not valid JSON', $output,
            'the cap breach must win BEFORE decode — the old door paid full JSON grammar for an oversize file');
    }

    public function testUnreadableFileCannotReadsTheOsReasonNotJson(): void
    {
        $file = $this->write('{"min_block_size": 10}');
        chmod($file, 0o000);
        $this->chmodBack[] = $file;
        if (is_readable($file)) {
            $this->markTestSkipped('cannot produce a real permission denial for this effective uid (root-like); refusing to fake it');
        }

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringContainsString('could not be read (Permission denied)', $output,
            'the shell-007 fix: the refusal carries the OS reason');
        self::assertStringNotContainsString('not valid JSON', $output,
            'a stream refusal must never launder into the old blanket JSON message');
    }

    public function testFifoRefusesAsCannotReadWithoutOpeningIt(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo unavailable; cannot create a real FIFO');
        }
        $fifo = $this->tmpDir() . '/pipe.json';
        self::assertTrue(posix_mkfifo($fifo, 0o644), 'FIFO creation in a fresh tmpdir must succeed');

        [$exit, $output] = $this->runDoor($fifo);
        // The run RETURNING at all is half the pin: the old door's
        // file_get_contents() would have BLOCKED on an empty FIFO.
        self::assertSame(2, $exit);
        self::assertStringContainsString('could not be read (not a regular file): ' . $fifo, $output);
        self::assertStringNotContainsString('not valid JSON', $output);
    }

    public function testDirectoryConfigRefusesAsCannotReadNotNotFound(): void
    {
        $dir = $this->tmpDir();
        [$exit, $output] = $this->runDoor($dir);
        self::assertSame(2, $exit);
        self::assertStringContainsString('could not be read (not a regular file): ' . $dir, $output);
        self::assertStringNotContainsString('not found', $output,
            'a present-but-unsuitable path is a cannot-read, not a phantom absence');
    }

    // ── (d) the pre-existing arms keep their exact grammar ───────────────

    public function testMissingConfigKeepsTheNotFoundArm(): void
    {
        $ghost = $this->tmpDir() . '/absent.json';
        [$exit, $output] = $this->runDoor($ghost);
        self::assertSame(2, $exit);
        self::assertStringContainsString('config file not found: ' . $ghost, $output);
        self::assertStringNotContainsString('could not be read', $output,
            'the exists-but-special arm must not swallow the missing-file refusal');
    }

    public function testValidateConfigWithoutConfigFileRefuses(): void
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());
        $output = new BufferedOutput();
        $exit = $app->run(new ArgvInput(['phpdup', 'analyze', '--validate-config']), $output);
        self::assertSame(2, $exit);
        self::assertStringContainsString('--validate-config requires --config=FILE', $output->fetch());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function tmpDir(): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/phpdup-S06-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($this->tmpDir, 0o777, true);
        }
        return $this->tmpDir;
    }

    private function write(string $bytes): string
    {
        $file = $this->tmpDir() . '/' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, $bytes);
        return $file;
    }

    /**
     * Drive the live argv door exactly as the CLI takes it: --validate-
     * config short-circuits admission before any path argument is needed.
     *
     * @return array{0: int, 1: string}
     */
    private function runDoor(string $configFile): array
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());
        $output = new BufferedOutput();
        $exit = $app->run(new ArgvInput([
            'phpdup', 'analyze', '--validate-config', '--config=' . $configFile,
        ]), $output);
        return [$exit, $output->fetch()];
    }
}
