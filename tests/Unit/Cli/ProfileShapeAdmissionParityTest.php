<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Cli\ProfileRegistry;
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
 *
 * once-S54 (fixes php-dup-finder-once-123 / once-169) extends this file by
 * design: the TIER door — Command::admitProfileDocument() — is the same
 * admission grammar's other half. The profile payload that sails through
 * the old whitelist foreach now answers per key class: typo refuses (the
 * loader's own "Unknown config key" voice, key + profile-file venue),
 * a legitimate config key with no profile leg warns once per dropped key
 * (the once-S41 inert-producer posture), carried legs map byte-identically,
 * `_description` stays silent metadata, and the whole 35-file bundled
 * corpus answers with zero refusals and zero warnings. Venue disclosure:
 * these arms live HERE, not in PerDirOverrideBeltTest, because the S138
 * file is the profile-admission belt — the per-directory belt keeps owning
 * its own subtree equation, untouched.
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

    // ── once-S54: the TIER door — Command::admitProfileDocument() ────────

    /**
     * The complete carry roster — the nine flat 1:1 legs plus the specials
     * (kinds renames, db_symbols fans out, drift_flags deposits AS-IS,
     * exclude rides the profileExclude leg, _description is shed metadata).
     * Hand-maintained by contract (the belt mirrors the source constant
     * the way the S158 table mirrors the doors): an assertion below proves
     * every name here is a real KNOWN_KEYS member (or the disclosed
     * metadata slot), so a carried ghost fails the suite.
     */
    private const CARRY_ROSTER = [
        'min_block_size', 'max_block_size', 'normalization_mode',
        'similarity_threshold', 'tree_threshold', 'min_cluster_impact',
        'max_df', 'ngram_size', 'sort',
        'kinds', 'db_symbols', 'drift_flags', 'exclude', '_description',
    ];

    public function testCarryRosterSpeaksOnlyRealConfigKeysPlusTheMetadataSlot(): void
    {
        $known = array_flip(ConfigLoader::KNOWN_KEYS);
        foreach (self::CARRY_ROSTER as $key) {
            if ($key === '_description') {
                // The documented metadata asymmetry: profile (and root)
                // documents may carry it and shed it silently; per-directory
                // documents refuse it (pinned by the arm above). It must
                // never join KNOWN_KEYS — it is never a setting.
                self::assertArrayNotHasKey($key, $known, '_description is metadata, not a setting');
                continue;
            }
            self::assertArrayHasKey($key, $known, "the profile carry roster speaks '$key', which the config grammar does not know");
        }
    }

    public function testTypoInProfileDocumentRefusesAtTheTierDoor(): void
    {
        try {
            Command::admitProfileDocument(
                ['min_block_size' => 8, 'min_blocksize' => 6],
                $this->venue('mycorp'),
            );
            self::fail('a typo\'d profile key must refuse, not drop in silence');
        } catch (\RuntimeException $e) {
            // The loader's own refusal voice, verbatim, with key name AND
            // profile-file venue — the same sentence --validate-config
            // speaks for the same key class (once-S138 parity above).
            self::assertSame(
                "Unknown config key 'min_blocksize' in profile 'mycorp' (/x/profiles/mycorp.json)",
                $e->getMessage(),
            );
        }
    }

    public function testLegitimateExtraWarnsPerDroppedKeyAndContinues(): void
    {
        // Known config keys with NO profile leg — the once-S41 inert-
        // producer class, placed in the WARN roster, not a third grammar.
        [$tier, $warnings] = Command::admitProfileDocument(
            ['_description' => 'meta', 'min_block_size' => 8, 'candidate_budget' => 100, 'window_oversized' => true],
            $this->venue('mycorp'),
        );
        self::assertSame(['min_block_size' => 8], $tier, 'the value must be dropped — the warning replaces its old silent vanishing');
        self::assertCount(2, $warnings, 'one loud note per dropped key');
        self::assertStringContainsString("profile 'mycorp' (/x/profiles/mycorp.json) carries 'candidate_budget'", $warnings[0]);
        self::assertStringContainsString("profile 'mycorp' (/x/profiles/mycorp.json) carries 'window_oversized'", $warnings[1]);
        foreach ($warnings as $note) {
            self::assertStringContainsString('is dropped', $note);
        }
    }

    public function testDescriptionIsSilentMetadataAtTheTierDoor(): void
    {
        // The chosen posture for the metadata slot (docs/CLI.md, profile
        // admission box): 35/35 bundled profiles carry `_description`; a
        // warn per load would be noise and break the bundled zero-warn
        // census below — so it is SILENT-but-DOCUMENTED, while a typo of
        // the same document class refuses. The asymmetry is deliberate.
        [$tier, $warnings] = Command::admitProfileDocument(['_description' => 'hello'], $this->venue('mycorp'));
        self::assertSame([], $tier);
        self::assertSame([], $warnings, '_description must never earn a drop warning');
    }

    public function testCarriedLegsMapExactlyAsTheWhitelistMappedThem(): void
    {
        // Byte-identity for every carried class the old foreach mapped —
        // rename leg, fan-out legs, AS-IS deposit — and exclude stays OUT
        // of the tier (it rides profileExclude).
        [$tier, $warnings] = Command::admitProfileDocument([
            '_description' => 'meta',
            'exclude' => ['vendor/**'],
            'kinds' => ['method', 'function'],
            'min_block_size' => 6,
            'max_block_size' => 40,
            'normalization_mode' => 'aggressive',
            'similarity_threshold' => 0.7,
            'tree_threshold' => 0.6,
            'min_cluster_impact' => 18,
            'max_df' => 0.05,
            'ngram_size' => 4,
            'sort' => 'impact',
            'db_symbols' => ['methods' => ['save' => 'db.write'], 'functions' => ['q' => 'db.read']],
            'drift_flags' => ['predicates' => ['guard-drift']],
        ], $this->venue('laravel'));

        self::assertSame([], $warnings);
        self::assertSame([
            'min_block_size' => 6,
            'max_block_size' => 40,
            'normalization_mode' => 'aggressive',
            'similarity_threshold' => 0.7,
            'tree_threshold' => 0.6,
            'min_cluster_impact' => 18,
            'max_df' => 0.05,
            'ngram_size' => 4,
            'sort' => 'impact',
            'allowed_kinds' => ['method', 'function'],
            'db_symbols_methods' => ['save' => 'db.write'],
            'db_symbols_functions' => ['q' => 'db.read'],
            'drift_flags' => ['predicates' => ['guard-drift']],
        ], $tier);
    }

    public function testEveryBundledProfilePassesTheTierDoorSilently(): void
    {
        // The plan's census law: the latent silent-drop bug only ever bit
        // custom/user profiles — the shipped corpus must answer with ZERO
        // refusals and ZERO warnings through the new door. A bundled key
        // that trips the door is either a wrong door or a real latent typo;
        // either way the suite says it LOUD.
        $registry = ProfileRegistry::bundled();
        $names = $registry->listAvailable();
        self::assertCount(35, $names, 'the bundled corpus is 6 framework profiles + 29 db-aware packs');
        foreach ($names as $name) {
            [$tier, $warnings] = Command::admitProfileDocument(
                $registry->load($name),
                "profile '$name' (" . $registry->pathFor($name) . ')',
            );
            self::assertSame([], $warnings, "bundled profile $name must not trip the drop-warning door");
            self::assertIsArray($tier);
        }
    }

    public function testProfileTypoRefusesIdenticallyOnBothDoors(): void
    {
        // One key class, one answer, both doors: the same typo'd bytes
        // refuse via --validate-config (the file leg, once-S138's shared
        // admit()) and via the tier door (once-S54) with the SAME sentence.
        $bytes = json_encode(['min_blocksize' => 6], JSON_THROW_ON_ERROR);
        self::assertIsString($bytes);
        $file = $this->write($bytes);

        [$exit, $output] = $this->runDoor($file);
        self::assertSame(2, $exit);
        self::assertStringContainsString("Unknown config key 'min_blocksize'", $output);

        $refused = null;
        try {
            Command::admitProfileDocument(['min_blocksize' => 6], $this->venue('mycorp'));
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }
        self::assertNotNull($refused, 'the tier door must refuse what the file door refuses');
        self::assertStringContainsString("Unknown config key 'min_blocksize'", $refused);
    }

    public function testLegitimateExtraPassesTheFileDoorAndWarnsAtTheTierDoor(): void
    {
        // The OTHER half of the placement, pinned as behavior: a real
        // config key is legal in a root config (file door: exit 0) and
        // merely inert for the profile tier (tier door: warn, keep going).
        // The tiers differ by CARRY, never by silence.
        $bytes = json_encode(['_description' => 'meta', 'candidate_budget' => 100], JSON_THROW_ON_ERROR);
        self::assertIsString($bytes);
        $file = $this->write($bytes);
        [$exit, $output] = $this->runDoor($file);
        self::assertSame(0, $exit, 'candidate_budget is a real config key: ' . $output);

        [$tier, $warnings] = Command::admitProfileDocument(['candidate_budget' => 100], $this->venue('mycorp'));
        self::assertSame([], $tier);
        self::assertCount(1, $warnings);
    }

    // ── once-S54 fix1 (r1 M1): carried-special VALUES ride the file
    //    door's own screens at the tier door ─────────────────────────────

    /**
     * The r1 M1 census, one row per live-proved divergence: shapes the
     * carry loop used to eat in silence (is_array-gated mapping legs, the
     * deleted array_filter, the nested bucket-key level). Each row carries
     * the file door's EXISTING sentence re-spoken in the profile venue —
     * no third grammar, only the venue string swapped.
     */
    private const MALFORMED_CARRIED_SPECIALS = [
        [
            // Nested typo'd KEY one level inside db_symbols (admitDbSymbols's
            // bucket roster — the allow-list echo is part of the pin).
            'payload' => ['db_symbols' => ['methodz' => ['frob' => 'db.read']]],
            'message' => "Unknown config key 'db_symbols.methodz' (allowed: methods|functions)"
                . " in profile 'mycorp' (/x/profiles/mycorp.json)",
        ],
        [
            'payload' => ['db_symbols' => 'oops'],
            'message' => 'db_symbols must be an object'
                . " in profile 'mycorp' (/x/profiles/mycorp.json)",
        ],
        [
            'payload' => ['drift_flags' => 5],
            'message' => 'drift_flags must be an object'
                . " in profile 'mycorp' (/x/profiles/mycorp.json)",
        ],
        [
            'payload' => ['exclude' => 'vendor/**'],
            'message' => 'exclude must be an array'
                . " in profile 'mycorp' (/x/profiles/mycorp.json)",
        ],
        [
            // The exact bytes the DELETED array_filter(is_string) used to
            // eat: the door refuses them like the file door always did.
            'payload' => ['exclude' => [true, 'vendor/**']],
            'message' => 'exclude must contain non-empty strings'
                . " in profile 'mycorp' (/x/profiles/mycorp.json)",
        ],
    ];

    public function testMalformedCarriedSpecialValuesRefuseAtTheTierDoor(): void
    {
        foreach (self::MALFORMED_CARRIED_SPECIALS as $case) {
            try {
                Command::admitProfileDocument($case['payload'], $this->venue('mycorp'));
                self::fail('a malformed carried value must refuse at the door, not map partially: '
                    . json_encode($case['payload']));
            } catch (\RuntimeException $e) {
                self::assertSame($case['message'], $e->getMessage());
            }
        }
    }

    public function testMalformedCarriedSpecialRefusesIdenticallyOnBothDoorsModuloVenue(): void
    {
        // One sentence, two doors: the same bytes refuse via
        // --config=<profile.json> --validate-config (the file leg) and via
        // the tier door with ONLY the venue tail swapped — the once-S138
        // both-doors parity extended from the key class down to the values.
        foreach (self::MALFORMED_CARRIED_SPECIALS as $case) {
            $bytes = json_encode($case['payload'], JSON_THROW_ON_ERROR);
            self::assertIsString($bytes);
            $file = $this->write($bytes);

            [$exit, $output] = $this->runDoor($file);
            self::assertSame(2, $exit, 'the file door must refuse the same bytes: ' . $bytes);
            self::assertStringStartsWith('phpdup: ', $output);
            // validateConfigOnly renders the refusal as its ONE error line.
            $fileMessage = substr(explode("\n", $output)[0], strlen('phpdup: '));

            $tierMessage = null;
            try {
                Command::admitProfileDocument($case['payload'], $this->venue('mycorp'));
            } catch (\RuntimeException $e) {
                $tierMessage = $e->getMessage();
            }
            self::assertNotNull($tierMessage, 'the tier door must refuse what the file door refuses');
            self::assertSame(
                str_replace(' in ' . $file, ' in ' . $this->venue('mycorp'), $fileMessage),
                $tierMessage,
            );
        }
    }

    public function testValueScreenAddsNoRefusalTheFileDoorDidNotAlreadySpeak(): void
    {
        // No-over-refusal at the value boundary: shapes BOTH doors accept
        // (empty bucket object, empty vocabulary object, empty exclude
        // list) still map byte-identically through the tier — the screen
        // closes the silent drop without opening an over-refusal, and the
        // file door stamps the same bytes "config OK" (exit 0).
        $payload = [
            'db_symbols' => ['methods' => [], 'functions' => []],
            'drift_flags' => [],
            'exclude' => [],
        ];
        [$tier, $warnings] = Command::admitProfileDocument($payload, $this->venue('mycorp'));
        self::assertSame([], $warnings);
        self::assertSame([
            'db_symbols_methods' => [],
            'db_symbols_functions' => [],
            'drift_flags' => [],
        ], $tier, 'the whitelist-era mapping of well-shaped specials must not move');

        $bytes = json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertIsString($bytes);
        [$exit, $output] = $this->runDoor($this->write($bytes));
        self::assertSame(0, $exit, 'boundary shapes stay admissible on the file leg: ' . $output);
    }

    private function venue(string $name): string
    {
        return sprintf("profile '%s' (/x/profiles/%s.json)", $name, $name);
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
