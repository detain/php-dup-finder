<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Ml\MlPairClient;
use Phpdup\Tests\Unit\Cli\MlPairUrlValidationTest;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * once-S42 (php-dup-finder-once-108).
 *
 * The `--ml-pair-url` CLI leg admits through MlPairClient's OWN family-
 * aware door ({@see MlPairClient::pairUrlAdmissionError()}), not through
 * MlClient::isAllowedUrl()'s blocking resolver walk. Pinned here:
 *
 * (a) structural: parseCliOverrides()'s executable text names none of
 *     the resolver/gate calls and DOES wire the pair door (acceptance
 *     "no blocking DNS in the CLI path");
 * (b) the CLI leg refuses every BOTH-policy row (shape grammar,
 *     inet_aton shorthands, reserved non-routable space) reusing the
 *     refuse-matrix tables of once-S54's validation suite, with the
 *     honest relabel ml_pair_url -> --ml-pair-url and the dead
 *     "(and not 0.0.0.0)" catch-all kept out;
 * (c) private-family rows PASS the CLI leg (policy deferral — the leg
 *     parses before ConfigLoader::load() can merge ml_pair_allow_private)
 *     and are then refused by the Config door under default policy while
 *     the opt-in admits them: loopback + ml_pair_allow_private=true is
 *     admitted end-to-end (the finding's broken case);
 * (d) exit-2 end-to-end through the real command for a both-policy
 *     refusal.
 */
final class MlPairUrlCliAdmissionTest extends TestCase
{
    // -----------------------------------------------------------------
    // (a) structural: no blocking gate in the CLI path
    // -----------------------------------------------------------------

    public function testCliLegSourceCarriesNoBlockingGate(): void
    {
        $method = new \ReflectionMethod(Command::class, 'parseCliOverrides');
        $file = (string)file_get_contents((string)$method->getFileName());
        self::assertNotFalse($file);
        $lines = explode("\n", $file);
        $src = implode("\n", array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
        // Comment-blind pin: prose may NAME the forbidden calls (the
        // deferral comment does); the executable text must not contain
        // them. 'MlClient' cannot false-hit 'MlPairClient' — the pair
        // substring breaks it.
        $code = (string)preg_replace('#/\*.*?\*/#s', '', $src);
        $code = (string)preg_replace('#//[^\n]*#', '', $code);
        foreach (['dns_get_record', 'gethostbynamel', 'gateUrl', 'isAllowedUrl', 'MlClient'] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $code,
                "parseCliOverrides must never touch '$forbidden' — the CLI path resolves nothing (once-108)",
            );
        }
        self::assertStringContainsString(
            'MlPairClient::pairUrlAdmissionError',
            $code,
            'the pair leg must wire MlPairClient\'s own admission door (once-108)',
        );
    }

    // -----------------------------------------------------------------
    // (b) CLI leg refuses every BOTH-policy row, message relabelled
    // -----------------------------------------------------------------

    /**
     * Both-policy rows (refused under default policy AND under the
     * opt-in) reused from once-S54's two tables via fixed labels — a
     * drift of the source tables fails loudly (undefined-key warning
     * kills the run under failOnWarning).
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function bothPolicyRefusalProvider(): array
    {
        $default = MlPairUrlValidationTest::defaultPolicyRefusalProvider();
        $always = MlPairUrlValidationTest::alwaysRefusedProvider();
        $rows = [];
        foreach ([
            '0.0.0.0 unspecified', 'multicast v4', 'reserved 240', 'IETF 192.0.0/24',
            'benchmark 198.18/15', 'shorthand decimal', 'shorthand hex',
            'shorthand abbrev', 'shorthand octal', 'file scheme', 'gopher scheme',
            'no host', 'bracketed v4 mismatch',
        ] as $label) {
            $rows[$label] = $default[$label];
        }
        foreach (['240/4+ reserved', 'v6 multicast', 'NAT64 0/8 embed', 'mapped 0/8 embed'] as $label) {
            $rows['always: ' . $label] = $always[$label];
        }
        return $rows;
    }

    /**
     * @dataProvider bothPolicyRefusalProvider
     */
    public function testCliLegRefusesBothPolicySpace(string $url, string $needle): void
    {
        $output = new BufferedOutput();
        $overrides = $this->parseCliOverrides(['--ml-pair-url' => $url], $output);
        self::assertNull($overrides, "CLI leg must refuse: $url");
        $display = $output->fetch();
        $relabelled = str_replace('ml_pair_url', '--ml-pair-url', $needle);
        self::assertStringContainsString($relabelled, $display, "CLI message must name the refused space for: $url");
        self::assertStringContainsString('--ml-pair-url', $display, "CLI message must speak the operator's flag: $url");
        self::assertStringNotContainsString('ml_pair_url', $display, "CLI leg must relabel the config-key token: $url");
        self::assertStringNotContainsString('--ml-pair-allow-private', $display, 'reserved-space refusals must not advertise a lever that cannot admit them: ' . $url);
        // The once-084 dead-end catch-all must never come back on this leg.
        self::assertStringNotContainsString('(and not 0.0.0.0)', $display);
        if (!str_contains($needle, 'inet_aton') && !str_contains($needle, 'must be an http(s)')
            && !str_contains($needle, 'parseable') && !str_contains($needle, 'bracketed')
            && !str_contains($needle, 'non-empty host')) {
            // Policy refusals keep naming the real lever (root config key).
            self::assertStringContainsString('ml_pair_allow_private', $display, "policy refusal must name the opt-in key: $url");
        }
    }

    // -----------------------------------------------------------------
    // (c) private families: CLI deferral, Config door decides
    // -----------------------------------------------------------------

    /**
     * Default-policy refusals that the opt-in admits (private families
     * + localhost special-use names) — the rows the pre-fix CLI leg
     * wrongly refused with a resolver walk regardless of policy.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function configDoorReferralProvider(): array
    {
        $default = MlPairUrlValidationTest::defaultPolicyRefusalProvider();
        $rows = [];
        foreach ([
            'loopback 127.0.0.1', 'RFC1918 10.0.0.1', 'RFC1918 172.20.5.6', 'RFC1918 192.168.1.1',
            'CGNAT 100.64.0.1', 'CGNAT 100.100.7.7', 'link-local metadata', 'v6 loopback [::1]',
            'ULA [fd12:3456::1]', 'v6 link-local [fe80::1]', 'mapped loopback', 'mapped metadata',
            'NAT64 loopback', 'NAT64 RFC1918', 'compat loopback ::x', 'name localhost',
            'subdomain localhost', 'userinfo hides loopback',
        ] as $label) {
            $rows[$label] = $default[$label];
        }
        return $rows;
    }

    /**
     * @dataProvider configDoorReferralProvider
     */
    public function testCliLegDefersPrivateFamiliesToConfigDoor(string $url, string $needle): void
    {
        // The CLI leg (policy-blind, allowPrivate=true = deferral) admits...
        $output = new BufferedOutput();
        $overrides = $this->parseCliOverrides(['--ml-pair-url' => $url], $output);
        self::assertSame(['ml_pair_url' => $url], $overrides, "CLI leg must defer: $url");
        self::assertSame('', trim($output->fetch()));

        // ...the Config door refuses under the merged DEFAULT policy,
        // naming the refused space and the real opt-in lever, with the
        // URL lever spelled both ways (key + CLI flag, once-104)...
        try {
            self::makeConfig(['mlPairUrl' => $url]);
            self::fail("Config door must refuse under default policy: $url");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('ml_pair_url', $e->getMessage());
            self::assertStringContainsString($needle, $e->getMessage(), "Config refusal must name the space for: $url");
            self::assertStringContainsString('ml_pair_allow_private', $e->getMessage());
            self::assertStringContainsString('ml_pair_url (CLI: --ml-pair-url)', $e->getMessage(),
                'the guidance names the argv flag the operator can type (once-104): ' . $url);
            self::assertStringNotContainsString('--ml-pair-allow-private', $e->getMessage(),
                'the opt-in clause stays key-spelling-first at this door (once-041 lineage): ' . $url);
        }

        // ...and the opt-in admits it.
        $config = self::makeConfig(['mlPairUrl' => $url, 'mlPairAllowPrivate' => true]);
        self::assertSame($url, $config->mlPairUrl, "opt-in must admit: $url");
    }

    /** @return array<string,array{0:string}> */
    public static function optInAdmitsProvider(): array
    {
        return MlPairUrlValidationTest::optInAdmitsProvider();
    }

    /**
     * @dataProvider optInAdmitsProvider
     */
    public function testLoopbackWithOptInAdmittedEndToEnd(string $url): void
    {
        // The finding's broken geometry, across both real doors in the
        // order execute() runs them: CLI leg admits, merged opt-in
        // admits — no resolver round-trip, no phantom flag.
        $output = new BufferedOutput();
        $overrides = $this->parseCliOverrides(['--ml-pair-url' => $url], $output);
        self::assertSame(['ml_pair_url' => $url], $overrides);
        $config = self::makeConfig(['mlPairUrl' => (string)$overrides['ml_pair_url'], 'mlPairAllowPrivate' => true]);
        self::assertSame($url, $config->mlPairUrl);
    }

    public function testLoopbackWithOptInEndToEndPin(): void
    {
        // Named case straight from once-108: the documented local
        // sidecar must survive the whole CLI admission chain opted-in.
        $output = new BufferedOutput();
        $overrides = $this->parseCliOverrides(['--ml-pair-url' => 'http://127.0.0.1:8080'], $output);
        self::assertSame(['ml_pair_url' => 'http://127.0.0.1:8080'], $overrides);
        self::assertSame('', trim($output->fetch()));

        $config = self::makeConfig(['mlPairUrl' => 'http://127.0.0.1:8080', 'mlPairAllowPrivate' => true]);
        self::assertSame('http://127.0.0.1:8080', $config->mlPairUrl);

        // Flipped posture: refusal happens at the Config door and tells
        // the operator the honest lever (root config key for the
        // opt-in; the URL lever now also names its CLI flag, once-104).
        try {
            self::makeConfig(['mlPairUrl' => 'http://127.0.0.1:8080']);
            self::fail('loopback without opt-in must refuse at the Config door');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('set the root config key ml_pair_allow_private', $e->getMessage());
            self::assertStringContainsString('ml_pair_url (CLI: --ml-pair-url)', $e->getMessage());
            self::assertStringContainsString('loopback 127.0.0.0/8', $e->getMessage());
            self::assertStringNotContainsString('--ml-pair-allow-private', $e->getMessage());
        }
    }

    // -----------------------------------------------------------------
    // (d) exit-2 end-to-end through the real command
    // -----------------------------------------------------------------

    public function testAnalyzeExitsTwoOnBothPolicyUrlWithRelabelledMessage(): void
    {
        $app = new \Symfony\Component\Console\Application('phpdup', '0.1.0');
        $app->add(new Command());
        $tester = new CommandTester($app->find('analyze'));
        $code = $tester->execute([
            'paths' => ['tests/Fixtures/unique'],
            '--ml-pair-url' => 'http://0.0.0.0:8000',
        ]);
        self::assertSame(2, $code);
        $display = $tester->getDisplay();
        self::assertStringContainsString('--ml-pair-url targets 0.0.0.0/8', $display);
        self::assertStringContainsString('space, which ml_pair_allow_private does not admit', $display);
        self::assertStringNotContainsString('ml_pair_url', $display);
        self::assertStringNotContainsString('(and not 0.0.0.0)', $display);
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    /**
     * @param array<string,string> $params
     */
    private function parseCliOverrides(array $params, BufferedOutput $output): ?array
    {
        $command = new Command();
        $input = new ArrayInput($params, $command->getDefinition());
        $method = new \ReflectionMethod(Command::class, 'parseCliOverrides');

        /** @var array<string,mixed>|null $overrides */
        $overrides = $method->invoke($command, $input, $output);
        return $overrides;
    }

    /**
     * @param array<string,mixed> $extra
     */
    private static function makeConfig(array $extra): Config
    {
        return new Config(...['paths' => ['src'], 'exclude' => []] + $extra);
    }
}
