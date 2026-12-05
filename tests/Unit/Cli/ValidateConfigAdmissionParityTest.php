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
 * once-S53 (php-dup-finder-once-122) — the zero-divergence matrix.
 *
 * The `--validate-config` door used to run ONLY the admission door table
 * (ConfigLoader::validate()) over its own decode. Everything the live
 * load() checks AFTER that point — the flat-key coercion boundary and,
 * above all, the {@see \Phpdup\Cli\Config} construction cross-knob
 * invariants (helper_adoption/idiom_mining/call_sequence and the
 * fragment-kinds precondition) — was invisible to the probe: it stamped
 * "config OK" (exit 0) on files the live analyze run refuses (exit 2).
 *
 * The door now drives the SAME {@see ConfigLoader::admit()} pipeline as
 * load() (file-tree discovery suppressed; the constructed Config is
 * discarded — the probe executes nothing). This matrix pins the identity
 * verdict-by-verdict: for the three finding-named shapes (over-cap fat,
 * over-depth nest, cross-knob invalid) BOTH doors must refuse, and for
 * the construction-invariant class the refusal LINE the door prints must
 * be byte-identical to the message the live load throws. The legacy
 * wording delta that remains is the pre-existing shell-S06 presentation
 * only: the door composes "phpdup: config file <reason>" where the live
 * door throws "Config file <reason>" (capital C) — asserted here as a
 * SHARED-SUBSTANCE equality so neither leg can silently re-diverge.
 */
final class ValidateConfigAdmissionParityTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    // ── the three finding-named shapes: verdict identity ─────────────────

    public function testFatConfigRefusedIdenticallyByBothDoors(): void
    {
        // 1.65 MB — over the 1 MB cap decodeConfigFile admits (once-122's
        // exact repro size; the pre-fix door slurped it whole, 188 MB RSS).
        $file = $this->write(str_repeat(' ', 1_650_000));

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit, '--validate-config must refuse the fat file');
        self::assertStringContainsString(
            'exceeds the size cap of ' . ConfigLoader::MAX_CONFIG_FILE_BYTES . ' bytes: ' . $file,
            $output,
        );
        self::assertStringNotContainsString('config OK', $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertTrue($refused, 'live load() must refuse the same bytes');
        // Shared substance (the door keeps its lowercase shell-S06 prefix —
        // wording delta stated in once-S53.impl.md).
        self::assertStringContainsString(
            'exceeds the size cap of ' . ConfigLoader::MAX_CONFIG_FILE_BYTES . ' bytes: ' . $file,
            (string)$liveMessage,
        );
    }

    public function testDeepNestRefusedIdenticallyByBothDoors(): void
    {
        // 600 open brackets: under the size cap, over the depth cap — the
        // refusal must speak the JsonException reason, not a bare syntax lie.
        $file = $this->write(str_repeat('[', 600) . str_repeat(']', 600));

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringContainsString('is not valid JSON (Maximum stack depth exceeded)', $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertTrue($refused);
        self::assertStringContainsString('is not valid JSON (Maximum stack depth exceeded)', (string)$liveMessage);
    }

    public function testCrossKnobInvariantRefusedIdenticallyByBothDoors(): void
    {
        // Pre-fix divergence, verbatim: this file stamped "config OK" under
        // --validate-config while the live load exited 2 on the Config ctor
        // invariant. Now the door answers the SAME refusal LINE.
        $file = $this->write('{"helper_adoption": true}');

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit, 'the probe must now refuse what the ctor refuses');
        self::assertStringNotContainsString('config OK', $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertTrue($refused);

        $doorLine = self::lastStdoutLine($output);
        self::assertStringStartsWith('phpdup: ', $doorLine);
        self::assertSame(
            substr($doorLine, strlen('phpdup: ')),
            $liveMessage,
            'the door and the live load must print the exact same refusal bytes',
        );
        self::assertStringContainsString('helper_adoption requires idiom_mining', $liveMessage);
    }

    /**
     * The other two named cross-knob invariants get the same identity —
     * byte-equal refusal lines, both doors.
     */
    public function testRemainingCrossKnobInvariantsRefuseByteIdentically(): void
    {
        $cases = [
            'call_sequence-without-idiom_mining' => '{"call_sequence": true}',
            'idiom_mining-without-fragment-kinds' => '{"idiom_mining": true, "kinds": ["function"]}',
        ];
        foreach ($cases as $label => $json) {
            $file = $this->write($json);

            [$exit, $output] = $this->runDoor($file);
            self::assertSame(2, $exit, $label . ': probe must refuse');

            [$refused, $liveMessage] = $this->runLive($file);
            self::assertTrue($refused, $label . ': live load must refuse');

            self::assertSame(
                substr(self::lastStdoutLine($output), strlen('phpdup: ')),
                $liveMessage,
                $label . ': refusal lines must be byte-identical',
            );
        }
    }

    public function testValidConfigStillAdmitsOnBothDoors(): void
    {
        // Anti-over-refusal: the empty-paths validation posture (no argv
        // roots, discovery suppressed) must never turn a schema-valid file
        // into a refusal.
        $file = $this->write('{"min_block_size": 10}');

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(0, $exit);
        self::assertStringContainsString('config OK: ' . $file, $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertFalse($refused, 'live load must keep admitting: ' . $liveMessage);
    }

    // ── boundedness: refuse with a capped window, never a slurp ──────────

    public function testFiftyMegabyteConfigReadIsBoundedAndRefusesWithoutDecoding(): void
    {
        // 50 MB written through a STREAM copy (the file never exists in
        // PHP memory), so the only growth this test can measure is what
        // decodeConfigFile itself allocates. The pre-fix door's whole-file
        // slurp class is what this bounds: a slurp would cost at least a
        // 50 MB string (then unbounded json_decode) — the cap window costs
        // ~1 MB. The 16 MB ceiling is a 3x structural margin, not a timing
        // or peak-RSS guess.
        $file = $this->tmpDir() . '/fifty.json';
        $src = fopen('/dev/zero', 'rb');
        self::assertNotFalse($src);
        $dst = fopen($file, 'wb');
        self::assertNotFalse($dst);
        self::assertNotFalse(stream_copy_to_stream($src, $dst, 50 * 1024 * 1024));
        fclose($src);
        fclose($dst);

        $before = memory_get_usage();
        gc_collect_cycles();
        $verdict = ConfigLoader::decodeConfigFile($file);
        $delta = memory_get_usage() - $before;
        gc_collect_cycles();

        self::assertIsString($verdict, 'the over-cap file must refuse with the cap string');
        self::assertStringContainsString('exceeds the size cap', $verdict);
        self::assertLessThan(
            16 * 1024 * 1024,
            $delta,
            'the bounded window may allocate at most ~1 MB; a whole-file slurp costs 50 MB+ (once-122)',
        );

        // End-to-end: the probe answers through the SAME shared door.
        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringContainsString(
            'exceeds the size cap of ' . ConfigLoader::MAX_CONFIG_FILE_BYTES . ' bytes: ' . $file,
            $output,
        );
    }

    // ── drivers ───────────────────────────────────────────────────────────

    /**
     * Drive the argv door exactly as the CLI takes it (the shell-S06
     * family's seam): --validate-config short-circuits admission before any
     * path argument is needed.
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

    /**
     * Drive the live admission seam the suite uses for the analyze path
     * (ConfigLoader::load() — the same entry Command's load door calls):
     * returns [refused?, message?]. A returned Config is an admission.
     *
     * @return array{0: bool, 1: ?string}
     */
    private function runLive(string $configFile): array
    {
        $loader = new ConfigLoader(warnOnSkip: false);
        try {
            $loader->load([$this->tmpDir()], $configFile);
            return [false, null];
        } catch (\RuntimeException | \InvalidArgumentException | \TypeError $e) {
            return [true, $e->getMessage()];
        }
    }

    private static function lastStdoutLine(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $l): bool => $l !== ''));
        self::assertNotEmpty($lines, 'the door must print its refusal line');
        return (string)end($lines);
    }

    private function tmpDir(): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/phpdup-S53-' . getmypid() . '-' . bin2hex(random_bytes(4));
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
}
