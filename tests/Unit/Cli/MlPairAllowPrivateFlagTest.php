<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\ConfigLoader;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * shell-S43 (CONV-out[ml-pair-flag-roster]): the ml_pair_allow_private
 * admission used to speak one spelling (root config key) while the
 * six-edit-sites law and the docs implied a registered flag — the
 * documented asymmetry this lane closes. Every pin here proves ONE
 * door: argv, overrides dict and config file are three spellings of
 * the same admitted key, merged by ConfigLoader::load and adjudicated
 * by the single pair-admission grammar (MlPairClient::pairUrlAdmissionError
 * at the Config ctor; the file bytes additionally ride the bool door
 * in validate()). There is deliberately no second validation leg.
 */
final class MlPairAllowPrivateFlagTest extends TestCase
{
    /** Loopback: refused by default policy, admitted by the opt-in — the asymmetry's test point. */
    private const LOOPBACK = 'http://127.0.0.1:9';

    public function testFlagIsRegisteredAsValueNoneWithoutShortcut(): void
    {
        $definition = (new Command())->getDefinition();
        self::assertTrue(
            $definition->hasOption('ml-pair-allow-private'),
            'the argv spelling must be a registered analyze option (six-edit-sites, site 1)'
        );
        $option = $definition->getOption('ml-pair-allow-private');
        self::assertFalse($option->isValueRequired(), 'bool knob: VALUE_NONE, no argument');
        self::assertFalse($option->isValueOptional(), 'bool knob: VALUE_NONE, no argument');
        self::assertNull($option->getShortcut(), 'low-traffic knob: no shortcut (skill law)');
        self::assertStringContainsString('Off by default', $option->getDescription());
        self::assertStringContainsString('ml_pair_allow_private', $option->getDescription());
    }

    public function testGroupedHelpListsTheFlagBesideMlPairUrl(): void
    {
        $method = new ReflectionMethod(Command::class, 'buildGroupedHelp');
        $help = (string)$method->invoke(new Command());

        $line = null;
        foreach (explode("\n", $help) as $candidate) {
            if (str_contains($candidate, '--ml-pair-url')) {
                $line = $candidate;
                break;
            }
        }
        self::assertNotNull($line, 'grouped help must carry the --ml-pair-url row');
        self::assertStringContainsString(
            '--ml-pair-allow-private',
            $line,
            'grouped help lists the opt-in BESIDE --ml-pair-url (site 2)'
        );
    }

    public function testOverrideKeyLandsOnlyWhenTheFlagIsArmed(): void
    {
        $bare = $this->parseCliOverrides(['--ml-pair-url' => self::LOOPBACK]);
        self::assertIsArray($bare);
        self::assertArrayNotHasKey(
            'ml_pair_allow_private',
            $bare,
            'an absent VALUE_NONE flag must not land the key — the config file / defaults win untouched'
        );

        $armed = $this->parseCliOverrides([
            '--ml-pair-url' => self::LOOPBACK,
            '--ml-pair-allow-private' => true,
        ]);
        self::assertIsArray($armed, 'the CLI leg defers private families; it must not refuse an opted-in URL');
        // The dict entry is the byte-same key + value the root config file writes (site 3).
        self::assertSame(['ml_pair_url' => self::LOOPBACK, 'ml_pair_allow_private' => true], $armed);
    }

    public function testCliArmedAndFileArmedShareOneAdmission(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-s43-' . uniqid();
        mkdir($tmp);
        $configFile = $tmp . '/phpdup.json';
        file_put_contents($configFile, (string)json_encode([
            'ml_pair_url' => self::LOOPBACK,
            'ml_pair_allow_private' => true,
        ]));
        try {
            $fileArmed = (new ConfigLoader())->load(paths: [$tmp], configFile: $configFile);

            $cliDict = $this->parseCliOverrides([
                '--ml-pair-url' => self::LOOPBACK,
                '--ml-pair-allow-private' => true,
            ]);
            self::assertIsArray($cliDict);
            $cliArmed = (new ConfigLoader())->load(paths: [$tmp], configFile: null, overrides: $cliDict);

            self::assertTrue($fileArmed->mlPairAllowPrivate);
            self::assertTrue($cliArmed->mlPairAllowPrivate);
            self::assertSame($fileArmed->mlPairUrl, $cliArmed->mlPairUrl, 'both spellings merge into one Config value');
        } finally {
            @unlink($configFile);
            @rmdir($tmp);
        }
    }

    public function testDefaultOffRefusesBothSpellingsThroughTheSameGrammar(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-s43-off-' . uniqid();
        mkdir($tmp);
        $configFile = $tmp . '/phpdup.json';
        file_put_contents($configFile, (string)json_encode(['ml_pair_url' => self::LOOPBACK]));
        try {
            // File spelling: refused by the validate() URL door on the file bytes.
            $fileRefusal = null;
            try {
                (new ConfigLoader())->load(paths: [$tmp], configFile: $configFile);
            } catch (\RuntimeException $e) {
                $fileRefusal = $e->getMessage();
            }
            // Argv spelling: same URL, opt-in absent — refused at the Config
            // ctor door, which runs the ONE shared pair grammar.
            $cliRefusal = null;
            try {
                (new ConfigLoader())->load(paths: [$tmp], configFile: null, overrides: ['ml_pair_url' => self::LOOPBACK]);
            } catch (\InvalidArgumentException $e) {
                $cliRefusal = $e->getMessage();
            }

            self::assertNotNull($fileRefusal, 'loopback ml_pair_url without the opt-in must refuse (file spelling)');
            self::assertNotNull($cliRefusal, 'loopback ml_pair_url without the opt-in must refuse (argv spelling)');
            foreach (['loopback 127.0.0.0/8', 'set the root config key ml_pair_allow_private'] as $needle) {
                self::assertStringContainsString($needle, (string)$fileRefusal);
                self::assertStringContainsString($needle, (string)$cliRefusal);
            }
        } finally {
            @unlink($configFile);
            @rmdir($tmp);
        }
    }

    /** @param array<string,string|bool> $params */
    private function parseCliOverrides(array $params): ?array
    {
        $command = new Command();
        $input = new ArrayInput($params, $command->getDefinition());
        $output = new BufferedOutput();
        $method = new ReflectionMethod(Command::class, 'parseCliOverrides');

        /** @var array<string,mixed>|null $overrides */
        $overrides = $method->invoke($command, $input, $output);
        return $overrides;
    }
}
