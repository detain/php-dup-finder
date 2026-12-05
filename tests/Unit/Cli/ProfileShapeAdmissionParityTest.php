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
 * once-S138 (fixes once-076 / DD-03) — profile documents speak the config
 * door, through the ONE validator.
 *
 * Every bundled profile ships a top-level `_description` key and
 * ProfileRegistry::load() has always unset()ed it before admission; the
 * shared ConfigLoader::admit() door did NOT, so feeding a profile file to
 * --validate-config refused "Unknown config key '_description'" while the
 * same bytes loaded fine via --profile — the strip asymmetry DD-03 named.
 * The strip now lives in admit() itself (once-S53's single entry point), so
 * the probe leg and the live load leg shed the metadata key identically:
 * zero-divergence by construction. KNOWN_KEYS is untouched — `_description`
 * is document metadata, never a setting, so the ConfigSchema/PayloadRoster
 * belts never learn its name. Per-directory .phpdup.json documents are
 * config documents, not profile documents: the strict screen in the
 * discovery leg still refuses the key there (pinned below).
 */
final class ProfileShapeAdmissionParityTest extends TestCase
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

    // ── the two gate-leg document shapes pass BOTH legs ──────────────────

    public function testFrameworkProfileShapePassesBothLegs(): void
    {
        // The add-language-profile skill's Step-2 shape, verbatim keys.
        $file = $this->write(json_encode([
            '_description' => 'CodeIgniter 4 — auto-applied when its marker files are detected.',
            'exclude' => ['vendor/**', 'system/**', 'node_modules/**', '**/.phpdup-cache/**'],
            'kinds' => ['method', 'function', 'closure', 'if', 'for', 'foreach', 'while', 'do', 'try', 'switch', 'match'],
            'min_block_size' => 6,
            'min_cluster_impact' => 18,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(0, $exit, 'the door must admit a profile document: ' . $output);
        self::assertStringContainsString('config OK: ' . $file, $output);
        self::assertStringNotContainsString("_description", $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertFalse($refused, 'live load must admit the same bytes: ' . $liveMessage);
    }

    public function testDbAwarePackShapePassesBothLegs(): void
    {
        // The add-db-symbol-pack skill's pack shape, verbatim keys.
        $file = $this->write(json_encode([
            '_description' => 'Spiral DBAL symbol pack.',
            'db_symbols' => [
                'methods' => ['fetchAll' => 'db.read', 'execute' => 'db.execute'],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(0, $exit, 'the door must admit a db-aware pack: ' . $output);
        self::assertStringContainsString('config OK: ' . $file, $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertFalse($refused, 'live load must admit the same bytes: ' . $liveMessage);
    }

    public function testEveryBundledProfilePassesTheConfigDoor(): void
    {
        // Corpus truth for DD-03: 35/35 shipped packs ride the config door
        // with zero refusals — the skills' printed check works on EVERY file
        // of the shape they teach.
        $profiles = glob(dirname(__DIR__, 3) . '/profiles/*.json') ?: [];
        self::assertNotEmpty($profiles, 'the belt needs the bundled corpus');
        foreach ($profiles as $profile) {
            [$exit, $output] = $this->runDoor((string) $profile);
            self::assertSame(
                0,
                $exit,
                'bundled profile ' . basename((string) $profile) . ' must pass --validate-config: ' . $output,
            );
        }
    }

    // ── non-vacuity: the screen stays STRICT around the strip ────────────

    public function testUnknownKeyStillRefusedAlongsideDescription(): void
    {
        $file = $this->write('{"_description":"metadata","not_a_setting":1}');

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit, 'a real unknown key must still refuse');
        self::assertStringContainsString("Unknown config key 'not_a_setting'", $output);
        self::assertStringNotContainsString('config OK', $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertTrue($refused, 'live load must refuse the same bytes');
        self::assertStringContainsString("Unknown config key 'not_a_setting'", (string) $liveMessage);
    }

    public function testBadDbSymbolOpRefusedIdenticallyByBothLegs(): void
    {
        // Special leg 7 (admitDbSymbols) is the add-db-symbol-pack skill's
        // five-ops law — pinned here on BOTH doors, shared substance.
        $bytes = json_encode([
            '_description' => 'mutation pack',
            'db_symbols' => ['methods' => ['frob' => 'db.frobnicate']],
        ], JSON_THROW_ON_ERROR);
        self::assertIsString($bytes);
        $file = $this->write($bytes);

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit, 'a bad op value must refuse the door');
        self::assertStringContainsString('db_symbols.methods.frob must be one of', $output);
        self::assertStringContainsString('db.read', $output);

        [$refused, $liveMessage] = $this->runLive($file);
        self::assertTrue($refused, 'live load must refuse the same op');
        self::assertStringContainsString('db_symbols.methods.frob must be one of', (string) $liveMessage);
    }

    public function testPerDirectoryDocumentsKeepTheStrictScreen(): void
    {
        // Disclosed scope: the strip follows the DOCUMENT TYPE (profile
        // documents), not the key name. A per-directory .phpdup.json is a
        // config document; its discovery-leg screen still refuses
        // _description, and never did otherwise.
        $root = $this->tmpDir() . '/proj';
        mkdir($root, 0o777, true);
        file_put_contents($root . '/.phpdup.json', '{"_description":"wrong document class"}');

        $loader = new ConfigLoader(warnOnSkip: false);
        $refused = false;
        $message = null;
        try {
            $loader->load([$root], null);
        } catch (\RuntimeException | \InvalidArgumentException | \TypeError $e) {
            $refused = true;
            $message = $e->getMessage();
        }
        @unlink($root . '/.phpdup.json');
        @rmdir($root);

        self::assertTrue($refused, 'the per-directory screen must still refuse _description');
        self::assertStringContainsString("Unknown config key '_description'", (string) $message);
    }

    // ── drivers (the shell-S06 family seam, mirrored from the S53 matrix) ─

    /**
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

    private function tmpDir(): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/phpdup-S138-' . getmypid() . '-' . bin2hex(random_bytes(4));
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
