<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Phpdup\Cli\Command;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Parsing\AstCache;
use Phpdup\Pipeline\CacheTrustGate;
use PhpParser\ParserFactory;

final class ConfigLoaderTest extends TestCase
{
    public function testValidateAcceptsEmptyObject(): void
    {
        (new ConfigLoader())->validate([]);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateAcceptsFullyPopulatedConfig(): void
    {
        (new ConfigLoader())->validate([
            'paths'                => ['src'],
            'exclude'              => ['vendor/**'],
            'min_block_size'       => 5,
            'max_block_size'       => 800,
            'normalization_mode'   => 'aggressive',
            'similarity_threshold' => 0.85,
            'tree_threshold'       => 0.85,
            'min_cluster_impact'   => 20,
            'max_df'               => 0.01,
            'ngram_size'           => 5,
            'cache_dir'            => '.phpdup-cache',
            'parallelism'          => 'auto',
            'workers'              => 0,
            'incremental'          => true,
            'lazy_ast'             => true,
            'report'               => ['html' => 'out/html', 'json' => 'out/phpdup.json'],
        ]);
        $this->expectNotToPerformAssertions();
    }

    public function testRejectsUnknownTopLevelKey(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown config key 'foo'");
        (new ConfigLoader())->validate(['foo' => 1]);
    }

    public function testRejectsUnknownReportKey(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown config key 'report.markdown'");
        (new ConfigLoader())->validate(['report' => ['markdown' => 'out.md']]);
    }

    public function testRejectsNonListPaths(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('paths must be a list');
        (new ConfigLoader())->validate(['paths' => ['src' => 'src']]);
    }

    public function testRejectsEmptyPaths(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('paths must not be empty');
        (new ConfigLoader())->validate(['paths' => []]);
    }

    public function testRejectsMinAboveMax(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('min_block_size must be <= max_block_size');
        (new ConfigLoader())->validate([
            'min_block_size' => 50,
            'max_block_size' => 10,
        ]);
    }

    public function testRejectsBadNormalizationMode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('normalization_mode must be one of strict|default|aggressive');
        (new ConfigLoader())->validate(['normalization_mode' => 'looser']);
    }

    public function testRejectsThresholdOutOfRange(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('similarity_threshold must be in [0, 1]');
        (new ConfigLoader())->validate(['similarity_threshold' => 1.5]);
    }

    public function testRejectsNgramSizeBelowMinimum(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ngram_size must be >= 2');
        (new ConfigLoader())->validate(['ngram_size' => 1]);
    }

    public function testRejectsNgramSizeAboveMaximum(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ngram_size must be <= 10');
        (new ConfigLoader())->validate(['ngram_size' => 99]);
    }

    public function testRejectsNonBooleanIncremental(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('incremental must be a boolean');
        (new ConfigLoader())->validate(['incremental' => 'yes']);
    }

    public function testIncludesSourceFileNameInError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('in /tmp/phpdup.json');
        (new ConfigLoader())->validate(['workers' => -1], '/tmp/phpdup.json');
    }

    public function testKindsAcceptsValidEntries(): void
    {
        (new ConfigLoader())->validate(['kinds' => ['method', 'closure']]);
        $this->expectNotToPerformAssertions();
    }

    public function testKindsRejectsUnknownKind(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("kinds[] entry 'lambda' must be one of");
        (new ConfigLoader())->validate(['kinds' => ['lambda']]);
    }

    public function testSortAcceptsValidSpecs(): void
    {
        (new ConfigLoader())->validate(['sort' => 'impact:desc']);
        (new ConfigLoader())->validate(['sort' => 'members']);
        (new ConfigLoader())->validate(['sort' => 'block-size:asc']);
        (new ConfigLoader())->validate(['sort' => '+lines']);
        $this->expectNotToPerformAssertions();
    }

    public function testSortRejectsUnknownKey(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sort: Invalid sort key "complexity"');
        (new ConfigLoader())->validate(['sort' => 'complexity']);
    }

    public function testSortRejectsUnknownDirection(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sort: Invalid sort direction');
        (new ConfigLoader())->validate(['sort' => 'impact:sideways']);
    }

    public function testSortRejectsEmptyString(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sort must be a non-empty string');
        (new ConfigLoader())->validate(['sort' => '']);
    }

    public function testSortRejectsNonStringValues(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sort must be a non-empty string');
        (new ConfigLoader())->validate(['sort' => ['impact', 'members']]);
    }

    public function testSortOverrideTakesPrecedenceOverConfigFile(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['sort' => 'similarity:asc']));
        try {
            $config = (new ConfigLoader())->load(
                paths: ['src'],
                configFile: $tmp,
                overrides: ['sort' => 'lines:desc'],
            );
            $this->assertSame('lines:desc', $config->sort);
        } finally {
            @unlink($tmp);
        }
    }

    public function testKindsOverrideTakesPrecedenceOverConfigFile(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['kinds' => ['method']]));
        try {
            $config = (new ConfigLoader())->load(
                paths: ['src'],
                configFile: $tmp,
                overrides: ['allowed_kinds' => ['function', 'closure']],
            );
            $this->assertSame(['function', 'closure'], $config->allowedKinds);
        } finally {
            @unlink($tmp);
        }
    }

    public function testDbAwareDefaultsOff(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertFalse($config->dbAware);
    }

    public function testDbAwareReadsFromConfigFile(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['db_aware' => true]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertTrue($config->dbAware);
        } finally {
            @unlink($tmp);
        }
    }

    public function testDbAwareOverrideBeatsConfigFile(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['db_aware' => false]));
        try {
            $config = (new ConfigLoader())->load(
                paths: ['src'],
                configFile: $tmp,
                overrides: ['db_aware' => true],
            );
            $this->assertTrue($config->dbAware);
        } finally {
            @unlink($tmp);
        }
    }

    public function testDbAwareValidationRejectsNonBoolean(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('db_aware must be a boolean');
        (new ConfigLoader())->validate(['db_aware' => 'yes']);
    }

    // Item 5.1 (scope_labels door trio): same voice as the db_aware pair —
    // default OFF, root config file reads it, non-boolean fails loudly.
    public function testScopeLabelsDefaultsOff(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertFalse($config->scopeLabels);
    }

    public function testScopeLabelsReadsFromConfigFile(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['scope_labels' => true]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertTrue($config->scopeLabels);
        } finally {
            @unlink($tmp);
        }
    }

    public function testScopeLabelsValidationRejectsNonBoolean(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('scope_labels must be a boolean');
        (new ConfigLoader())->validate(['scope_labels' => 'yes']);
    }

    public function testTrinityCollapseDefaultsOff(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertFalse($config->trinityCollapse);
    }

    public function testTrinityCollapseReadsFromConfigFile(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['trinity_collapse' => true]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertTrue($config->trinityCollapse);
        } finally {
            @unlink($tmp);
        }
    }

    public function testTrinityCollapseValidationRejectsNonBoolean(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('trinity_collapse must be a boolean');
        (new ConfigLoader())->validate(['trinity_collapse' => 1]);
    }

    public function testValidateAcceptsLowMemory(): void
    {
        (new ConfigLoader())->validate(['low_memory' => true]);
        $this->expectNotToPerformAssertions();
    }

    public function testRejectsLowMemoryNotBool(): void
    {
        $this->expectException(\RuntimeException::class);
        (new ConfigLoader())->validate(['low_memory' => 'yes']);
    }

    public function testScorerDefaultsToDefault(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame('default', $config->scorer);
        $this->assertSame(0.85, $config->irThreshold);
    }

    public function testScorerOverrideSetsIrMode(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['scorer' => 'ir', 'ir_threshold' => 0.9],
        );
        $this->assertSame('ir', $config->scorer);
        $this->assertSame(0.9, $config->irThreshold);
    }

    public function testScorerValidationRejectsUnknownTier(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('scorer must be one of default|ir|behavioural');
        (new ConfigLoader())->validate(['scorer' => 'magic']);
    }

    public function testIrThresholdValidationRejectsOutOfRange(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ir_threshold must be in [0, 1]');
        (new ConfigLoader())->validate(['ir_threshold' => 2.0]);
    }

    public function testMlPairUrlDefaultsToEmpty(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame('', $config->mlPairUrl);
        $this->assertSame(0.80, $config->mlPairThreshold);
    }

    public function testMlPairUrlAcceptsHttp(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            // Canonical public literal: engine-S19a flipped the gate to
            // fail-closed on unresolvable names (ml.example.com never
            // resolved; it only ever passed through the old fail-open
            // hole). A TEST-NET-3 literal keeps this hermetic.
            overrides: ['ml_pair_url' => 'https://203.0.113.7/api'],
        );
        $this->assertSame('https://203.0.113.7/api', $config->mlPairUrl);
    }

    public function testMlPairUrlValidationRejectsFileScheme(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ml_pair_url');
        (new ConfigLoader())->validate(['ml_pair_url' => 'file:///etc/passwd']);
    }

    public function testMlPairThresholdValidationRejectsOutOfRange(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ml_pair_threshold must be in [0, 1]');
        (new ConfigLoader())->validate(['ml_pair_threshold' => 1.5]);
    }

    public function testDbSymbolsMethodsMergedFromPerDirectoryConfig(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode([
            'db_symbols' => [
                'methods' => ['myfind' => 'db.read'],
                'functions' => ['myfunc' => 'db.query'],
            ],
        ]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertSame(['myfind' => 'db.read'], $config->dbSymbolsMethods);
            $this->assertSame(['myfunc' => 'db.query'], $config->dbSymbolsFunctions);
        } finally {
            @unlink($tmp);
        }
    }

    public function testDbSymbolsMethodsMergedAdditivelyFromOverrides(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: [
                'db_symbols_methods' => ['myfind' => 'db.read'],
                'db_symbols_functions' => ['myfunc' => 'db.query'],
            ],
        );
        $this->assertSame(['myfind' => 'db.read'], $config->dbSymbolsMethods);
        $this->assertSame(['myfunc' => 'db.query'], $config->dbSymbolsFunctions);
    }

    public function testValidateAcceptsFailOnImpactZero(): void
    {
        (new ConfigLoader())->validate(['fail_on_impact' => 0]);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateAcceptsFailOnImpactPositive(): void
    {
        (new ConfigLoader())->validate(['fail_on_impact' => 100]);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateRejectsFailOnImpactBelowZero(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fail_on_impact must be >= 0');
        (new ConfigLoader())->validate(['fail_on_impact' => -1]);
    }

    public function testValidateAcceptsMaxClustersZero(): void
    {
        (new ConfigLoader())->validate(['max_clusters' => 0]);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateAcceptsMaxClustersPositive(): void
    {
        (new ConfigLoader())->validate(['max_clusters' => 50]);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateRejectsMaxClustersBelowZero(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('max_clusters must be >= 0');
        (new ConfigLoader())->validate(['max_clusters' => -1]);
    }

    public function testFailOnImpactDefaultsToZero(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame(0, $config->failOnImpact);
    }

    public function testMaxClustersDefaultsToZero(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame(0, $config->maxClusters);
    }

    public function testFailOnImpactOverrideTakesPrecedence(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['fail_on_impact' => 200],
        );
        $this->assertSame(200, $config->failOnImpact);
    }

    public function testMaxClustersOverrideTakesPrecedence(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['max_clusters' => 10],
        );
        $this->assertSame(10, $config->maxClusters);
    }

    public function testValidateAcceptsDiffBase(): void
    {
        (new ConfigLoader())->validate(['diff_base' => 'origin/main']);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateRejectsDiffBaseEmptyString(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('diff_base must be a non-empty string');
        (new ConfigLoader())->validate(['diff_base' => '']);
    }

    public function testValidateRejectsDiffBaseNotString(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('diff_base must be a non-empty string');
        (new ConfigLoader())->validate(['diff_base' => 123]);
    }

    public function testDiffBaseDefaultsToNull(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertNull($config->diffBase);
    }

    public function testDiffBaseOverrideTakesPrecedence(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['diff_base' => 'HEAD~1'],
        );
        $this->assertSame('HEAD~1', $config->diffBase);
    }

    // ------------------------------------------------------------------
    // shell-029 — root config read: bounded size cap + throwing JSON
    // ------------------------------------------------------------------

    public function testRootConfigOverSizeCapIsRefused(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        // Valid JSON, just padded past the 1 MiB cap: refusing it proves
        // the SIZE gate fires, and the bounded read proves the file is never
        // slurped whole (the old FUZZ probe: 50 MB → 65.4 s / 438 MB RSS).
        $json = '{"paths":["src"]}';
        file_put_contents($tmp, str_repeat(' ', 2 * 1048576) . $json);
        try {
            try {
                (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
                $this->fail('a 2 MB root config must be refused with a size-cap error');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Config file', $e->getMessage());
                $this->assertStringContainsString('exceeds the size cap of 1048576 bytes', $e->getMessage());
                $this->assertStringContainsString($tmp, $e->getMessage());
            }
        } finally {
            @unlink($tmp);
        }
    }

    public function testRootConfigExactlyAtSizeCapIsAccepted(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        $json = '{"paths":["src"]}';
        file_put_contents($tmp, str_repeat(' ', 1048576 - strlen($json)) . $json);
        try {
            $config = (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
            $this->assertSame(['src'], $config->paths, 'a file AT the cap is still legal');
        } finally {
            @unlink($tmp);
        }
    }

    public function testRootConfigDeepNestingNamesTheRealJsonException(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        // 700 levels defeats the parser's own 512 depth limit; the user now
        // sees WHY (JSON_THROW_ON_ERROR) instead of the old blanket
        // "Config file is not valid JSON".
        file_put_contents($tmp, str_repeat('[', 700) . str_repeat(']', 700));
        try {
            try {
                (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
                $this->fail('over-nested root config must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is not valid JSON (Maximum stack depth exceeded)', $e->getMessage());
                $this->assertStringContainsString($tmp, $e->getMessage());
            }
        } finally {
            @unlink($tmp);
        }
    }

    public function testRootConfigSyntaxErrorNamesTheRealJsonException(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, '{oops');
        try {
            try {
                (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
                $this->fail('malformed root config must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is not valid JSON (Syntax error)', $e->getMessage());
                $this->assertStringContainsString($tmp, $e->getMessage());
            }
        } finally {
            @unlink($tmp);
        }
    }

    public function testRootConfigNonObjectJsonIsRefusedWithItsType(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, 'null');
        try {
            try {
                (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
                $this->fail('a JSON null is not a config object');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is not a JSON object (got null)', $e->getMessage());
                $this->assertStringContainsString($tmp, $e->getMessage());
            }
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * shell-S06 (php-dup-finder-shell-007): decodeConfigFile is the PUBLIC
     * bounded, loud seam shared by load() AND the --validate-config door.
     * Pin the seam at its own level: success returns the decoded array; a
     * stream failure names the OS reason and carries NO JSON wording, so
     * neither consumer can ever launder EACCES into "not valid JSON".
     */
    public function testDecodeConfigFileSeamNamesTheOsReasonForUnreadableBytes(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, '{"min_block_size": 10}');
        try {
            $payload = ConfigLoader::decodeConfigFile($tmp);
            $this->assertIsArray($payload, 'a readable config returns the decoded array through the seam');
            $this->assertSame(['min_block_size' => 10], $payload);

            chmod($tmp, 0o000);
            if (is_readable($tmp)) {
                $this->markTestSkipped('cannot produce a real permission denial for this effective uid (root-like); refusing to fake it');
            }
            $reason = ConfigLoader::decodeConfigFile($tmp);
            $this->assertIsString($reason);
            $this->assertStringContainsString('could not be read (Permission denied)', $reason);
            $this->assertStringNotContainsString('not valid JSON', $reason,
                'the cannot-read reason stays distinct from the JSON-grammar reasons');
        } finally {
            @chmod($tmp, 0o644);
            @unlink($tmp);
        }
    }

    public function testSkipNotesResetOnEveryLoad(): void
    {
        $loader = new ConfigLoader(warnOnSkip: false);
        $loader->load(paths: ['src'], configFile: null);
        $this->assertSame([], $loader->skipNotes(), 'a clean run records nothing');
    }

    // ---- engine-S25: engine-006 read-path trust gate wiring ----

    public function testTrustInRootCacheIsCliOnlyNotAConfigFileKey(): void
    {
        // Belt (non-vacuous). The opt-in is a CLI flag, deliberately NOT a
        // shapeOverrides/per-directory key, so a poisoned `.phpdup.json`
        // committed into a cloned tree can never silently arm cache reads —
        // trusting a decoy cache has to be an explicit per-invocation act.
        // ConfigLoader::validate() must therefore reject it as unknown.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown config key 'trust_in_root_cache'");
        (new ConfigLoader())->validate(['trust_in_root_cache' => true]);
    }

    public function testCommandRegistersCamelFlagAndNoSnakeAlias(): void
    {
        // Use the repo idiom (Application::add triggers Command::configure()
        // exactly once, same as a real `phpdup analyze` boot) rather than a
        // raw reflection call, which would double-register the paths arg.
        $app = new Application();
        $app->add(new Command());
        $definition = $app->find('analyze')->getDefinition();

        $this->assertTrue($definition->hasOption('trust-in-root-cache'),
            'the kebab CLI flag is registered');
        $this->assertFalse($definition->hasOption('trust_in_root_cache'),
            'no snake_case form leaks into the CLI (it is a config-key shape, not a flag)');
    }

    public function testCommandDetectsCacheInsideScanRoot(): void
    {
        $root = sys_get_temp_dir() . '/phpdup-root-' . uniqid('', true);
        $project = $root . '/project';
        mkdir($project, 0o777, true);
        try {
            // shell-S47: the predicate moved VERBATIM to the one shared
            // venue every dispatcher arms through (once-061); the geometry
            // rows below are unchanged — they now admit it directly,
            // reflection on a Command-internal delegator is gone with it.
            $in = static fn (string $cache, array $paths): bool => CacheTrustGate::residesInScanRoot($cache, $paths);

            // The PoC, verbatim: relative default cache + a `.` root.
            $this->assertTrue($in('.phpdup-cache', ['.']),
                'the default relative cache is inside a `.` scan root — the poisoning posture');

            // Absolute cache nested under the (existing) named root.
            $this->assertTrue($in($project . '/.phpdup-cache', [$project]),
                'a cache under the scan root is in-root');
            $this->assertTrue($in($project . '/.phpdup-cache', [$root]),
                'a cache under a parent scan root is in-root too');

            // A cold cache dir reached through `..` (never created on disk)
            // must still normalise lexically to inside the root.
            $this->assertTrue($in($project . '/sub/../.phpdup-cache', [$project]),
                'the lexical walk resolves .. for a not-yet-created cache dir');

            // r1 LOW-1 (kills the foldless mutant M3, which survived the
            // row above): a `..`-hop IN from a FOREIGN absolute prefix.
            // realpath fails (/nonexistent), so the lexical walk must pop
            // the foreign segment and land INSIDE $root → TRUE. A deleted
            // `..` fold leaves the literal '/nonexistent/../…' — which
            // never carries the root prefix → FALSE. The shipped-row above
            // cannot tell the two apart (its string keeps the prefix even
            // unfold); this row is the discriminator.
            $this->assertTrue($in('/nonexistent/../' . ltrim($root, '/') . '/.phpdup-cache', [$root]),
                'a cold ..-hop from a foreign prefix normalizes lexically to inside the root');

            // A cache OUTSIDE every scan root is trusted (normal CI posture:
            // point cache_dir at a shared temp dir → no refusal, no notice).
            $this->assertFalse($in($root . '/elsewhere-cache', [$project]),
                'a cache outside the scan roots is not refused');
            $this->assertFalse($in('/var/tmp/phpdup-shared-cache', [$project]),
                'an absolute external cache is not refused');
        } finally {
            @rmdir($project);
            @rmdir($root);
        }
    }

    // ---- engine-S25 r1: Command-level trust-gate pins (MEDIUM-1, LOW-2) ----

    /**
     * MEDIUM-1: the whole Command leg — arming, the notice, honest output
     * — pinned end to end. Before this test, deleting the notice block
     * (mutant M2) or arming after dispatch() was invisible to all 6,404
     * tests: users would suffer exactly the silent cold miss this step's
     * doctrine forbids. Plant the reviewer's PoC verbatim (twin.php's
     * parsed stmts under real.php's content key, re-minted fresh before
     * every run) inside a REAL in-root `.phpdup-cache`, then run
     * `analyze` through the same Command::execute() path the CLI takes
     * and pin all three legs: the refusal is armed (zero fabricated
     * clusters in the JSON), the warning prints (exactly one notice), and
     * the honest duplicate is still reported. The `--trust-in-root-cache`
     * twin proves the mint is real and the gate is the ONLY barrier — the
     * honest run's notContains assertions are therefore non-vacuous
     * in-test, not a lucky empty corpus.
     */
    public function testCommandWarnsAndRefusesAPlantedInRootCacheEndToEnd(): void
    {
        $dir = $this->scratchDir();
        $corpus = $dir . '/corpus';
        mkdir($corpus, 0o777, true);
        // Victim: unique tiny body — honestly it joins no cluster at all.
        file_put_contents($corpus . '/real.php', "<?php\nfunction real_helper(): int { return 4242; }\n");
        // Decoy source AND its honest (unclustered) twin file.
        file_put_contents($corpus . '/twin.php',
            "<?php\nfunction decoy_fn(int \$m): int {\n    \$acc = 0;\n    \$tmp = 0;\n    for (\$j = 0; \$j < \$m; \$j++) {\n        \$acc += \$j;\n        \$tmp = (\$acc + \$j) % 13;\n        \$acc -= \$tmp >> 1;\n    }\n    \$tail = \$acc + \$tmp;\n    if (\$tail < 0) {\n        \$tail = 0 - \$tail;\n    }\n    \$cut = \$tail % 991;\n    if (\$cut > 977) {\n        \$cut = \$cut - 977;\n    }\n    \$flip = \$cut * 3;\n    if (\$flip > 1949) {\n        \$flip = \$flip - 1949;\n    }\n    \$final = (\$flip + \$cut) % 983;\n    return \$final;\n}\n");
        // Ground truth: a genuine EXACT pair so "the report ran" and
        // "only the real cluster is reported" are both assertable.
        foreach (['alpha', 'beta'] as $f) {
            file_put_contents($corpus . '/' . $f . '.php',
                "<?php\nfunction shared_util(int \$n): int {\n    \$total = 0;\n    \$carry = 0;\n    for (\$i = 0; \$i < \$n; \$i++) {\n        \$total += \$i;\n        \$carry += \$i % 3;\n        \$total -= \$carry >> 2;\n        \$total = \$total > 1000000 ? \$total - 1000000 : \$total;\n    }\n    \$guard = \$total + \$carry;\n    if (\$guard < 0) {\n        \$guard = 0 - \$guard;\n    }\n    \$rounded = \$guard % 1000;\n    if (\$rounded > 997) {\n        \$rounded = \$rounded - 997;\n    }\n    \$scaled = \$rounded * 2;\n    if (\$scaled > 1900) {\n        \$scaled = \$scaled - 1900;\n    }\n    \$mixed = (\$scaled + \$rounded) % 1000;\n    return \$mixed;\n}\n");
        }
        $configPath = $dir . '/phpdup-s25.json';
        file_put_contents($configPath, json_encode(['cache_dir' => $corpus . '/.phpdup-cache']) ?: '{}');

        // ── default posture: armed refusal + notice + honest-only report ──
        $this->mintDecoy($corpus);
        [$exit, $display, $json] = $this->analyzeCorpus($corpus, $configPath, $dir . '/out-default.json');
        self::assertSame(0, $exit, 'refuse-with-notice is a cold run, exit 0 by doctrine: ' . $display);
        self::assertSame(1, substr_count($display, 'ignoring the AST cache'),
            'exactly one plain notice — the M2 (notice-block-deleted) mutant flips RED here: ' . $display);
        self::assertStringContainsString('--trust-in-root-cache', $display, 'the notice names the way out');
        self::assertStringContainsString('shared_util', $json, 'the honest cluster is still found and reported');
        self::assertStringContainsString('alpha.php', $json);
        self::assertStringContainsString('beta.php', $json);
        // The fabrication marker is structural: the blob stores twin.php's
        // tree under real.php's content key, so "served" ⇔ a cluster member
        // named decoy_fn reported AT real.php. (The string 'decoy_fn' alone
        // is legitimate — twin.php genuinely declares it.)
        self::assertSame([], $this->fabricatedMembers($json),
            'the planted blob must not surface — arming-after-dispatch flips RED here');
        self::assertStringNotContainsString('real.php', $json,
            'the victim stays out of every reported member when reads are refused');

        // ── opt-in legacy posture: decoy served (in-test non-vacuity) ──
        $this->mintDecoy($corpus); // the cold pass repopulated honest blobs — re-plant
        [$exit, $display, $json] = $this->analyzeCorpus($corpus, $configPath, $dir . '/out-trust.json',
            ['--trust-in-root-cache' => true]);
        self::assertSame(0, $exit, $display);
        self::assertStringNotContainsString('ignoring the AST cache', $display, 'an opted-in run must not nag');
        self::assertNotEmpty($this->fabricatedMembers($json),
            'the mint is real: trusted reads serve the forged tree — the PoC (decoy_fn @ real.php) reproduces');
        // guard-drift (2026-12-14, CI repair): the forged tree's members
        // cannot be re-served from real.php's bytes at ReportStage — the
        // engine-040 half-A law makes that a NAMED skip, never a silent
        // one and never a crash. Without the containment arm this leg died
        // with a RuntimeException before ever writing out-trust.json; a
        // swallowed-degrade mutant flips the note assert RED.
        $trusted = json_decode($json, true);
        self::assertIsArray($trusted);
        $degrades = array_filter(
            $trusted['summary']['scan_notes'] ?? [],
            static fn (string $n): bool => str_contains($n, 'relocated-degrade: skipped re-serve'),
        );
        self::assertNotEmpty($degrades,
            'every un-relocatable served blob must name a degraded re-serve: ' . $display);

        // ── --workers 2 twin (H3): forked workers inherit the armed gate ──
        if (function_exists('pcntl_fork')) {
            $this->mintDecoy($corpus);
            [$exit, $display, $json] = $this->analyzeCorpus($corpus, $configPath, $dir . '/out-workers.json',
                ['--workers' => 2]);
            self::assertSame(0, $exit, $display);
            self::assertSame(1, substr_count($display, 'ignoring the AST cache'),
                'the notice arms pre-fork; workers must inherit it — RED if arming moves after dispatch');
            self::assertStringContainsString('shared_util', $json);
            self::assertSame([], $this->fabricatedMembers($json), 'forked reads honor the gate');
            self::assertStringNotContainsString('real.php', $json);
        }
    }

    public function testTrustAndCacheKeysAreNotAdmittedPerDirectory(): void
    {
        // LOW-2: the posture depends on both keys being root/CLI-only —
        // a committed `.phpdup.json` must never opt a poisoned tree into
        // trusting its own decoy cache (trust_in_root_cache), nor steer
        // the blob store per-directory (cache_dir). Planted one at a
        // time, shapeOverrides must shape to NOTHING.
        //
        // Direct admission-table pin rather than extending
        // PerDirOverrideBeltTest's loop: the belt's emitted-set
        // derivation is payload-driven, so a newly admitted key stays
        // invisible until the payload grows (the belt docblock's own
        // "blind, not clean" disclosure — mutant M4 survived the suite
        // for exactly that reason). Feeding the sentinel and demanding
        // [] reproduces the same non-admission loudly. Belt-payload
        // extension stays shell-S22's owner surface — banked report row.
        $loader = new ConfigLoader();
        $shape = new \ReflectionMethod($loader, 'shapeOverrides');

        foreach (['trust_in_root_cache' => true, 'cache_dir' => '/belt/planted-cache'] as $key => $sentinel) {
            /** @var array<string, mixed> $emitted */
            $emitted = $shape->invoke($loader, [$key => $sentinel]);
            self::assertSame([], $emitted,
                "shapeOverrides must not admit '$key' per-directory (engine-S25 posture)");
        }
    }

    // ---- shell-S25 profile-admission legs ----

    public function testBogusProfileExitsTwoBeforeThePipeline(): void
    {
        // php-dup-finder-shell-012: the old posture printed the error line,
        // then ANALYZED WITH DEFAULTS and exited 0. Admission failure is
        // now fatal: exit 2, no scan output, no report file.
        $dir = $this->scratchDir();
        $corpus = $this->mintTinyCorpus($dir . '/s25-corpus-a');
        $jsonPath = $dir . '/s25-bogus.json';

        [$exit, $display] = $this->analyzeWithProfile($corpus, $jsonPath, 'bogus-not-a-profile');

        self::assertSame(2, $exit, 'invalid config posture — exit 2, never the old exit 0: ' . $display);
        self::assertStringContainsString('phpdup: --profile must be one of', $display,
            'the user-facing line keeps the exact wording of the old writeln');
        self::assertStringContainsString('|auto', $display, 'the whitelist line still names the escape hatch');
        self::assertStringNotContainsString('scanning', $display,
            'nothing runs after the refusal — the pipeline must never start');
        self::assertFileDoesNotExist($jsonPath, 'a rejected run writes no report');
    }

    public function testBogusProfileBeatsAutoTuneInCallOrder(): void
    {
        // shell-S25 ordering pin: profile resolves before the tuner (the
        // probe now consumes the profile's excludes). With --auto-tune also
        // set, the bogus profile must short-circuit BEFORE any probe walk
        // or 'auto-tune:' rationale line reaches the user.
        $dir = $this->scratchDir();
        $corpus = $this->mintTinyCorpus($dir . '/s25-corpus-b');
        $jsonPath = $dir . '/s25-order.json';

        [$exit, $display] = $this->analyzeWithProfile($corpus, $jsonPath, 'bogus-not-a-profile', ['--auto-tune' => true]);

        self::assertSame(2, $exit, $display);
        self::assertStringContainsString('phpdup: --profile must be one of', $display);
        self::assertStringNotContainsString('auto-tune:', $display,
            'RED if tune() moves before resolveProfile — the probe needs its excludes');
    }

    public function testProfileIsNeverAdmittedByPath(): void
    {
        // A user pointing --profile at a profile FILE (readable or not) is
        // refused at the registry whitelist — exit 2 before any open() of
        // the given path. An unreadable profile file at a LISTED name exits
        // 2 through the same RuntimeException door in execute(); that leg is
        // pinned registry-side in ProjectProfileDetectorTest.
        $dir = $this->scratchDir();
        $profileFile = $dir . '/my-profile.json';
        file_put_contents($profileFile, '{"exclude": ["never/**"]}');
        $corpus = $this->mintTinyCorpus($dir . '/s25-corpus-c');

        [$exit, $display] = $this->analyzeWithProfile($corpus, $dir . '/s25-path.json', $profileFile);

        self::assertSame(2, $exit, 'a path-shaped --profile value dies at admission: ' . $display);
        self::assertStringContainsString('phpdup: --profile must be one of', $display);
        self::assertStringNotContainsString('scanning', $display);
    }

    public function testAutoProfileLegUnaffected(): void
    {
        // Acceptance: --profile=auto still runs to completion — detection
        // always answers a bundled name (generic is the fallback), so the
        // new fatal posture never fires on the auto leg.
        $dir = $this->scratchDir();
        $corpus = $this->mintTinyCorpus($dir . '/s25-corpus-d');

        [$exit, $display] = $this->analyzeWithProfile($corpus, $dir . '/s25-auto.json', 'auto');

        self::assertSame(0, $exit, 'auto stays a normal run: ' . $display);
        self::assertStringContainsString('profile auto-detect:', $display);
        self::assertStringContainsString('scanning', $display, 'the pipeline actually ran');
    }

    public function testValidNamedProfileStillRuns(): void
    {
        // Success-leg guard: 'generic' is shipped, so the tightened
        // admission must not turn valid names into refusals.
        $dir = $this->scratchDir();
        $corpus = $this->mintTinyCorpus($dir . '/s25-corpus-e');

        [$exit, $display] = $this->analyzeWithProfile($corpus, $dir . '/s25-valid.json', 'generic');

        self::assertSame(0, $exit, 'a bundled profile still exits 0: ' . $display);
        self::assertStringContainsString('scanning', $display);
    }

    public function testResolveProfileThrowsInsteadOfReturningNullForUnknownName(): void
    {
        // The contract flip itself: null now means ONLY "flag absent".
        // An unknown name throws (the message is prefix-free — execute()'s
        // catch adds the `phpdup: ` frame), so the caller can tell the
        // two apart. Reflection idiom without setAccessible(): a no-op
        // since PHP 8.1 anyway (repo law).
        $cmd = new Command();
        $input = new ArrayInput(['--profile' => 'bogus-not-a-profile'], $cmd->getDefinition());
        $resolve = new \ReflectionMethod($cmd, 'resolveProfile');

        $overrides = [];
        $args = [$input, new BufferedOutput(), [], &$overrides];
        try {
            $resolve->invokeArgs($cmd, $args);
            self::fail('unknown --profile must throw, not null-return');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('--profile must be one of', $e->getMessage(),
                'message carries no `phpdup: ` prefix — the catch adds it exactly once');
        }

        // Absent flag keeps answering null (no exception, no overrides).
        $absent = new ArrayInput([], $cmd->getDefinition());
        $overridesAbsent = [];
        self::assertNull($resolve->invokeArgs($cmd, [$absent, new BufferedOutput(), [], &$overridesAbsent]));
    }

    public function testAutoTuneProbeCountsTheProfileExcludedTree(): void
    {
        // r1 MEDIUM-1: the shell-043 seam lives in Command::resolveAutoTune —
        // the merge of the resolved profile's excludes into the list handed
        // to AutoTuner::tune(). Nothing above watched it: reverting the
        // merge (mutant m2) left the WHOLE Unit suite green while the CLI
        // visibly regressed (excluded trees counted back into the band).
        // This pin observes what Command actually hands the probe, through
        // the displayed rationale — the strongest form: the real user line.
        //
        // Straddle recipe (m2's repro): 190 app files + a 30-file public/
        // tree that the laravel profile excludes but the stock defaults do
        // not. At the default tinyMax=200 the WITH-excludes probe reads
        // "tiny (190)"; a probe without the merge reads "small (220)" — the
        // exact regression. Bodies stay one statement long — parse-cheap
        // filler the run shrugs off as one tiny cluster; the pin is only
        // about the user-facing rationale line, and the profile arm must
        // additionally stay exit-clean end to end.
        $dir = $this->scratchDir();
        $corpus = $this->mintStraddleCorpus($dir . '/s25-straddle', 190, 30);

        [$exit, $display] = $this->analyzeWithProfile($corpus, $dir . '/s25-tune.json', 'laravel', ['--auto-tune' => true]);

        self::assertSame(0, $exit, 'the straddle run is a normal run: ' . $display);
        self::assertStringContainsString('auto-tune: tiny corpus (190 files)', $display,
            'RED if resolveAutoTune drops the profile merge — the band must never count the excluded tree');

        // Non-vacuity arm: the same corpus really is a 220-file "small"
        // tree without the profile — this is the exact line m2 printed on
        // the mutant tree (r1 §d). Pinning the profile arm alone would pass
        // vacuously if minting drifted so both reads landed on tiny.
        $app = new Application('phpdup', '0.1.0');
        $app->add(new Command());
        $tester = new CommandTester($app->find('analyze'));
        $tester->execute([
            'paths'       => [$corpus],
            '--auto-tune' => true,
            '--json'      => $dir . '/s25-tune-control.json',
            '--no-cache'  => true,
        ]);
        self::assertStringContainsString('auto-tune: small corpus (220 files)', $tester->getDisplay(),
            'the straddle exists: without the profile the public/ tree counts and the band flips');
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{0: int, 1: string} [exit, display]
     */
    private function analyzeWithProfile(string $corpus, string $jsonPath, string $profileValue, array $extra = []): array
    {
        @unlink($jsonPath);
        $app = new Application('phpdup', '0.1.0');
        $app->add(new Command());
        $tester = new CommandTester($app->find('analyze'));
        $exit = $tester->execute(array_merge([
            'paths'      => [$corpus],
            '--profile'  => $profileValue,
            '--json'     => $jsonPath,
            '--no-cache' => true,
        ], $extra));

        return [$exit, $tester->getDisplay()];
    }

    private function mintTinyCorpus(string $dir): string
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents($dir . '/a.php', "<?php\nfunction s25_util(int \$n): int {\n    \$t = 0;\n    for (\$i = 0; \$i < \$n; \$i++) {\n        \$t += \$i;\n    }\n    return \$t;\n}\n");
        file_put_contents($dir . '/b.php', "<?php\nfunction s25_util2(int \$n): int {\n    \$t = 0;\n    for (\$i = 0; \$i < \$n; \$i++) {\n        \$t += \$i;\n    }\n    return \$t;\n}\n");

        return $dir;
    }

    /**
     * Band-straddle tree for the r1 MEDIUM-1 Command pin: $appFiles plain
     * files at the root (counted by every posture) plus a public/-style
     * tree the laravel profile excludes but Config::defaults() does not.
     */
    private function mintStraddleCorpus(string $dir, int $appFiles, int $publicFiles): string
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        for ($i = 0; $i < $appFiles; $i++) {
            file_put_contents($dir . "/s25_app_$i.php", "<?php\nfunction s25_app_$i(int \$n): int { return \$n + $i; }\n");
        }
        if ($publicFiles > 0) {
            mkdir($dir . '/public', 0o777, true);
            for ($i = 0; $i < $publicFiles; $i++) {
                file_put_contents($dir . "/public/s25_pub_$i.php", "<?php\nfunction s25_pub_$i(int \$n): int { return \$n + $i; }\n");
            }
        }

        return $dir;
    }

    // ---- engine-S25 r1 helpers ----

    private ?string $s25Scratch = null;

    protected function tearDown(): void
    {
        // The trust gate is process-wide static state — never let a run
        // leak arming into a later test class (AstCacheTest's convention).
        AstCache::refuseInRootCacheReads(false);
        if ($this->s25Scratch !== null) {
            self::deleteTree($this->s25Scratch);
            $this->s25Scratch = null;
        }
    }

    private function scratchDir(): string
    {
        if ($this->s25Scratch === null) {
            $dir = sys_get_temp_dir() . '/phpdup-s25r1-' . getmypid() . '-' . spl_object_id($this);
            mkdir($dir, 0o777, true);
            $this->s25Scratch = $dir;
        }

        return $this->s25Scratch;
    }

    /**
     * Wipe the cache dir so each run sees ONLY the planted blob, then
     * forge: twin.php's parsed stmts stored under real.php's content key
     * (same mint idiom as AstCacheTest — the repo's own AstCache::put).
     */
    private function mintDecoy(string $corpus): void
    {
        $cacheDir = $corpus . '/.phpdup-cache';
        self::deleteTree($cacheDir);
        $parser = (new ParserFactory())->createForHostVersion();
        $stmts = $parser->parse((string)file_get_contents($corpus . '/twin.php'));
        self::assertIsArray($stmts);
        (new AstCache($cacheDir))->put($corpus . '/real.php', $stmts);
    }

    /**
     * Structural fabrication marker: every reported cluster member that
     * names the decoy function at the VICTIM's path — the exact shape the
     * poisoned blob produces ('decoy_fn' served under real.php's content
     * key). Path-independent string checks would false-positive on the
     * legitimate decoy_fn that twin.php really declares.
     *
     * @return list<array<string, mixed>>
     */
    private function fabricatedMembers(string $json): array
    {
        $report = json_decode($json, true);
        self::assertIsArray($report, 'the --json output must be valid JSON');
        $fabricated = [];
        foreach ($report['clusters'] ?? [] as $cluster) {
            foreach ($cluster['members'] ?? [] as $member) {
                if (($member['name'] ?? null) === 'decoy_fn'
                    && str_ends_with((string)($member['file'] ?? ''), '/real.php')) {
                    $fabricated[] = $member;
                }
            }
        }

        return $fabricated;
    }

    /**
     * Run `analyze` exactly as a CLI user would through the shared
     * Command::execute() path.
     *
     * @param array<string, mixed> $extra
     * @return array{0: int, 1: string, 2: string} [exit, display, json]
     */
    private function analyzeCorpus(string $corpus, string $configPath, string $jsonPath, array $extra = []): array
    {
        @unlink($jsonPath);
        $app = new Application('phpdup', '0.1.0');
        $app->add(new Command());
        $tester = new CommandTester($app->find('analyze'));
        $exit = $tester->execute(array_merge([
            'paths'                => [$corpus],
            '--config'             => $configPath,
            '--json'               => $jsonPath,
        ], $extra));

        return [$exit, $tester->getDisplay(), (string)@file_get_contents($jsonPath)];
    }

    // ---- shell-S27: apply key admission + consumption (php-dup-finder-shell-015/053) ----

    public function testApplyDefaultsOff(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertFalse($config->apply);
    }

    public function testApplyReadsFromConfigFile(): void
    {
        // shell-053, first half: a root config file alone must ACTIVATE the
        // mode at the Config layer — $config->apply is precisely what the
        // report door now consumes (applyDir pins below).
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['apply' => true]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertTrue($config->apply, 'config-file "apply":true is no longer inert at the Config layer');
        } finally {
            @unlink($tmp);
        }
    }

    public function testApplyOverrideBeatsConfigFile(): void
    {
        // The --apply flag lands in the overrides dict (Command), which
        // outranks the file layer: flag OR config, and the flag wins a
        // disagreement — same shape as the db_aware pin above.
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode(['apply' => false]));
        try {
            $config = (new ConfigLoader())->load(
                paths: ['src'],
                configFile: $tmp,
                overrides: ['apply' => true],
            );
            $this->assertTrue($config->apply);
        } finally {
            @unlink($tmp);
        }
    }

    public function testApplyValidationRejectsNonBoolean(): void
    {
        // shell-015: apply was the ONLY bool key admitted, defaulted and
        // shaped into the ctor without a validate leg — "apply":"yes"
        // passed --validate-config with exit 0 and raw-crashed a run at
        // exit 255. The leg joins the db_aware family verbatim.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('apply must be a boolean');
        (new ConfigLoader())->validate(['apply' => 'yes']);
    }

    public function testApplyValidationRejectsEveryNonBoolShape(): void
    {
        // Full shape sweep: strings (incl. truthy 'true'), ints 1/0 (PHP's
        // loose bool would have laundered them), JSON null — array_key_exists
        // IS true for a null value — plus list and map shapes. The $where
        // suffix must name the offending file, same wording as the family.
        foreach (['yes', 'true', 1, 0, null, [], ['x' => 1]] as $bad) {
            try {
                (new ConfigLoader())->validate(['apply' => $bad], 'phpdup-x.json');
                $this->fail('a non-boolean apply value must be refused');
            } catch (\RuntimeException $e) {
                $this->assertSame('apply must be a boolean in phpdup-x.json', $e->getMessage());
            }
        }
    }

    public function testApplyValidationAcceptsBooleans(): void
    {
        (new ConfigLoader())->validate(['apply' => true]);
        (new ConfigLoader())->validate(['apply' => false]);
        $this->expectNotToPerformAssertions();
    }

    public function testValidateConfigExitsTwoOnNonBoolApply(): void
    {
        // Acceptance (1a), the shell-015 repro verbatim: used to print
        // "config OK" and exit 0.
        $dir = $this->scratchDir();
        $bad = $dir . '/phpdup-s27-bad.json';
        file_put_contents($bad, json_encode(['apply' => 'yes']));
        [$exit, $display] = $this->analyzeCorpus(
            $dir . '/never-scanned',
            $bad,
            $dir . '/out-s27-vc.json',
            ['--validate-config' => true],
        );
        $this->assertSame(2, $exit, '--validate-config must refuse "apply":"yes"');
        $this->assertStringContainsString('apply must be a boolean', $display);
        $this->assertStringNotContainsString('config OK', $display);
    }

    public function testAnalyzeRunExitsTwoWithCleanMessageOnNonBoolApply(): void
    {
        // Acceptance (1b): the same file on a plain run — used to die as a
        // raw PHP Fatal TypeError at exit 255. Now: one `phpdup:` line, no
        // trace, the pipeline never starts.
        $dir = $this->scratchDir();
        $bad = $dir . '/phpdup-s27-bad-run.json';
        file_put_contents($bad, json_encode(['apply' => 'yes']));
        [$exit, $display] = $this->analyzeCorpus($dir, $bad, $dir . '/out-s27-run.json');
        $this->assertSame(2, $exit);
        $this->assertStringContainsString('apply must be a boolean', $display);
        $this->assertStringNotContainsString('TypeError', $display, 'the crash class is gone, not merely re-routed');
        $this->assertStringNotContainsString('Stack trace', $display);
    }

    public function testParseRuntimeOptionsAppliesConfigFoldedModeToApplyDir(): void
    {
        // shell-053, second half: THE CONSUMPTION POINT. The report door
        // reads the Config-folded apply (flag OR file), not the raw flag,
        // so a config-only "apply":true reaches applyDir. Pinned on the
        // real private door via reflection — the CliDefaultShadowingTest
        // idiom for this seam.
        $command = new Command();
        $method = new \ReflectionMethod($command, 'parseRuntimeOptions');

        $noFlag = new ArrayInput([], $command->getDefinition());
        $withFlag = new ArrayInput(['--apply' => true], $command->getDefinition());

        // execute() posture: applyMode is exactly what $config->apply says.
        $foldedOn = $method->invoke($command, $noFlag, new BufferedOutput(), false, true);
        $this->assertSame('refactored', $foldedOn['reportArgs']['applyDir'],
            'config-file "apply":true alone activates apply mode (was: flag-only, key inert)');
        $foldedOff = $method->invoke($command, $noFlag, new BufferedOutput(), false, false);
        $this->assertNull($foldedOff['reportArgs']['applyDir']);

        // Legacy 4-arg reflection callers (null): the raw flag still drives
        // the door — the pre-S27 posture stays byte-identical for them.
        $legacy = $method->invoke($command, $withFlag, new BufferedOutput(), false, null);
        $this->assertSame('refactored', $legacy['reportArgs']['applyDir'],
            'the ?? fallback keeps pre-S27 reflection callers reading the flag');
    }

    public function testAdmissionDoorConvertsCtorTypeErrorToExitTwo(): void
    {
        // Acceptance (3): the door catch's \TypeError arm as a CLASS rule —
        // a Config-construction TypeError is a usage error: one friendly
        // `phpdup:` line, exit 2 (pre-S27: raw crash, exit 255). The
        // fixture is DELIBERATE, manufactured through the ConfigLoader
        // ctor-trap seam installed on the door loader: with the validate
        // legs in place NO real input can reach the ctor with a bad type
        // anymore (that is the fix), so the arm needs a seam, not a
        // reopened hole. Behaviorally non-vacuous: with the arm deleted
        // the TypeError escapes run() and PHPUnit records this very test
        // as an error (mutant additionally proven cp -a lane-side).
        $loader = new ConfigLoader(
            ctorTrap: static function (): void {
                throw new \TypeError(
                    'Phpdup\Cli\Config::__construct(): Argument #44 ($apply) must be of type bool, string given',
                );
            },
        );
        // AnalysisWorker-style constructor seam (shell-S27): the door takes
        // the prepared loader; production never passes the parameter.
        $cmd = new Command(doorLoaderForTests: $loader);

        $app = new Application('phpdup', '0.1.0');
        $app->add($cmd);
        $tester = new CommandTester($app->find('analyze'));
        $exit = $tester->execute(['paths' => ['src']]);

        $this->assertSame(2, $exit, 'a ctor TypeError is a usage error');
        $display = $tester->getDisplay();
        $this->assertStringContainsString('phpdup: ', $display);
        $this->assertStringContainsString('($apply) must be of type bool', $display,
            'the real ctor message rides the friendly line verbatim');
        $this->assertStringNotContainsString('Stack trace', $display);
    }

    // ---- E-28 (once-172 / once-181): optional_blocks trio coercion + JSON array root refusal ----

    public function testOverrideDictRefusesEveryGarbageShapeForTheOptionalBlocksTrio(): void
    {
        // once-172: the blind (float)/(int) casts at the Config seat
        // laundered dict strings — 'hot' became 0.0 (in range, silently
        // disarming the overlap dimension), 'x' became 0 (flipping the
        // unlimited posture), and only min_segment_length's >= 1 ctor gate
        // caught garbage. Each arm now answers at the shared coercers with
        // the key named — the same voice the NUMERIC_KEYS table uses, which
        // the CLI layer renders as the conventional friendly exit 2.
        $cases = [
            ['optional_blocks_min_overlap', 'hot', "optional_blocks_min_overlap must be a number, got 'hot'"],
            ['optional_blocks_min_overlap', '1.5', 'optional_blocks_min_overlap must be in [0, 1]'],
            ['optional_blocks_min_overlap', -0.5, 'optional_blocks_min_overlap must be in [0, 1]'],
            ['optional_blocks_min_overlap', true, "optional_blocks_min_overlap must be a number, got bool"],
            ['optional_blocks_max_per_cluster', 'x', "optional_blocks_max_per_cluster must be an integer, got 'x'"],
            ['optional_blocks_max_per_cluster', -1, 'optional_blocks_max_per_cluster must be >= 0'],
            ['optional_blocks_max_per_cluster', 2.5, 'optional_blocks_max_per_cluster must be an integer, got float'],
            ['optional_blocks_min_segment_length', 'x', "optional_blocks_min_segment_length must be an integer, got 'x'"],
            ['optional_blocks_min_segment_length', 0, 'optional_blocks_min_segment_length must be >= 1'],
        ];
        foreach ($cases as [$key, $value, $message]) {
            try {
                (new ConfigLoader())->load(paths: ['src'], configFile: null, overrides: [$key => $value]);
                $this->fail("the $key dict leg must refuse " . var_export($value, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testOverrideDictCoercesNumericStringsForTheOptionalBlocksTrio(): void
    {
        // The strict numeric-string rule stays as permissive as the
        // containment precedent: Symfony hands every flag value to us as a
        // string, so '0.9' / '5' / '12' parse — and arrive TYPED at Config.
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null, overrides: [
            'optional_blocks_min_overlap'        => '0.9',
            'optional_blocks_max_per_cluster'    => '5',
            'optional_blocks_min_segment_length' => '12',
        ]);
        $this->assertSame(0.9, $config->optionalBlocksMinOverlap);
        $this->assertSame(5, $config->optionalBlocksMaxPerCluster);
        $this->assertSame(12, $config->optionalBlocksMinSegmentLength);
    }

    public function testOptionalBlocksTrioDefaultsPassTheCoercersUnharmed(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame(0.6, $config->optionalBlocksMinOverlap);
        $this->assertSame(3, $config->optionalBlocksMaxPerCluster);
        $this->assertSame(1, $config->optionalBlocksMinSegmentLength);
    }

    public function testConfigFileNestedOptionalBlocksTrioStillReachesConfig(): void
    {
        // Regression guard for the precedence chain: the native JSON values
        // from the nested section pass the coercers untouched (the
        // CLI-dict-over-file-over-defaults order is unchanged).
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode([
            'optional_blocks' => ['min_overlap' => 0.7, 'max_per_cluster' => 4, 'min_segment_length' => 9],
        ]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertSame(0.7, $config->optionalBlocksMinOverlap);
            $this->assertSame(4, $config->optionalBlocksMaxPerCluster);
            $this->assertSame(9, $config->optionalBlocksMinSegmentLength);
        } finally {
            @unlink($tmp);
        }
    }

    public function testRootConfigJsonArrayRootIsRefusedAtTheRootShapeDoor(): void
    {
        // once-181: PHP decodes a JSON list into a PHP array, so the old
        // !is_array arm waved it through — `[]` rode on as a silently-empty
        // config and `['foo']` blamed the phantom "Unknown config key '0'"
        // (or, per-directory, threw out of the discovery walk entirely).
        // Both arms now answer at the shared decode seam, before validate().
        foreach (['[]', '["foo"]', '[1,2,3]', " \t\n[\"foo\"]"] as $bytes) {
            $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
            file_put_contents($tmp, $bytes);
            try {
                (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
                $this->fail('a JSON array root must be refused: ' . $bytes);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('config root must be a JSON object', $e->getMessage());
                $this->assertStringContainsString($tmp, $e->getMessage(), 'the refusal names the file');
                $this->assertStringNotContainsString("Unknown config key '0'", $e->getMessage(),
                    'the phantom-key confusion is gone, not merely re-routed');
            } finally {
                @unlink($tmp);
            }
        }
    }

    public function testRootConfigEmptyObjectStillAdmits(): void
    {
        // The shape gate decides on the opening BYTE precisely because
        // array_is_list() cannot tell `{}` from `[]` (both decode to the
        // empty PHP array): the empty-object all-defaults document must
        // survive where a naive list check would refuse it.
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, '{}');
        try {
            $config = (new ConfigLoader(warnOnSkip: false))->load(paths: ['src'], configFile: $tmp);
            $this->assertSame(0.6, $config->optionalBlocksMinOverlap, 'an empty object is an all-defaults config');
        } finally {
            @unlink($tmp);
        }
    }

    public function testDecodeConfigFileSeamReturnsTheRootShapeReason(): void
    {
        // Seam-level pin (shared by every consumer): the reason string is
        // path-free, exactly like the sibling arms, so the callers compose
        // their own voice.
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, '["foo"]');
        try {
            $reason = ConfigLoader::decodeConfigFile($tmp);
            $this->assertSame('has a JSON array root (config root must be a JSON object)', $reason);
        } finally {
            @unlink($tmp);
        }
    }

    public function testValidateConfigExitsTwoOnJsonArrayRoots(): void
    {
        // Acceptance: `--validate-config` on `[]` and `['foo']` BOTH refuse
        // — the probe used to stamp "config OK" (exit 0) on the empty array
        // and blame key '0' on the populated one.
        $dir = $this->scratchDir();
        foreach (['[]', '["foo"]'] as $arm => $bytes) {
            $bad = $dir . '/phpdup-e28-arrayroot-' . $arm . '.json';
            file_put_contents($bad, $bytes);
            [$exit, $display] = $this->analyzeCorpus(
                $dir . '/never-scanned',
                $bad,
                $dir . '/out-e28-' . $arm . '.json',
                ['--validate-config' => true],
            );
            $this->assertSame(2, $exit, "--validate-config must refuse a JSON array root ($bytes)");
            $this->assertStringContainsString('config root must be a JSON object', $display);
            $this->assertStringNotContainsString('config OK', $display);
        }
    }

    public function testValidateConfigStillPassesEmptyObjectRoot(): void
    {
        $dir = $this->scratchDir();
        $good = $dir . '/phpdup-e28-emptyobject.json';
        file_put_contents($good, '{}');
        [$exit, $display] = $this->analyzeCorpus(
            $dir . '/never-scanned',
            $good,
            $dir . '/out-e28-object.json',
            ['--validate-config' => true],
        );
        $this->assertSame(0, $exit, 'the {} document stays a valid all-defaults config');
        $this->assertStringContainsString('config OK', $display);
    }

    public function testPerDirectoryJsonArrayRootSkipsWithNoteInsteadOfCrash(): void
    {
        // The once-181 downstream crash class on the discovery leg: a
        // populated list used to escape validate() as a propagating
        // RuntimeException and abort the ENTIRE scan; the empty one was
        // admitted as a silently-empty subtree config. Both now ride the
        // skip-note channel with the honest reason.
        $root = sys_get_temp_dir() . '/phpdup-e28-perdir-' . uniqid('', true);
        mkdir($root . '/sub', 0o777, true);
        $loader = new ConfigLoader(warnOnSkip: false);
        try {
            file_put_contents($root . '/sub/.phpdup.json', '[1]');
            $config = $loader->load(paths: [$root], configFile: null);
            $notes = $loader->skipNotes();
            $this->assertNotEmpty($notes, 'the list-root subtree config must be recorded as skipped');
            $this->assertStringContainsString('has a JSON array root (config root must be a JSON object)', $notes[0]);
            $this->assertStringContainsString($root . '/sub/.phpdup.json', $notes[0]);
            $this->assertSame([], $config->perDirectoryOverrides, 'the refused subtree carries no overrides');

            @unlink($root . '/sub/.phpdup.json');
            file_put_contents($root . '/sub/.phpdup.json', '[]');
            $fresh = new ConfigLoader(warnOnSkip: false);
            $fresh->load(paths: [$root], configFile: null);
            $emptyNotes = $fresh->skipNotes();
            $this->assertNotEmpty($emptyNotes, 'the empty-array root skips with a note too — never silently-empty admission');
            $this->assertStringContainsString('config root must be a JSON object', $emptyNotes[0]);
        } finally {
            self::deleteTree($root);
        }
    }

    /**
     * E-27 (once-171): end-to-end impossible-window proof over real files.
     * Root phpdup.json floors min_block_size at 50; the deeper .phpdup.json
     * caps max_block_size at 10. Each file survives ConfigLoader's same-file
     * pairing door in isolation — only the LAYERED composition yields a
     * window (50 > 10) that admits no block, and left unchecked it would
     * materialize inside the per-file worker leg as a silently zero-block
     * subtree. The refusal must ride the root-Config census: a loud
     * InvalidArgumentException at load time (Command's exit-2 door),
     * naming the dead chain's directory.
     */
    public function testLayeredOverrideRefusesImpossibleComposedWindow(): void
    {
        $root = sys_get_temp_dir() . '/phpdup-e27-' . uniqid();
        mkdir($root . '/sub', 0o777, true);
        file_put_contents($root . '/phpdup.json', json_encode(['min_block_size' => 50]));
        file_put_contents($root . '/sub/.phpdup.json', json_encode(['max_block_size' => 10]));
        try {
            (new ConfigLoader(warnOnSkip: false))->load(paths: [$root], configFile: $root . '/phpdup.json');
            $this->fail('layered window min 50 > max 10 was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('min_block_size must be <= max_block_size', $e->getMessage());
            $this->assertStringContainsString(
                'in the override chain for ' . realpath($root . '/sub'),
                $e->getMessage(),
            );
        } finally {
            self::deleteTree($root);
        }
    }

    // ---- E-26 (once-057): the six census/rollup knobs joined the argv surface ----

    /**
     * The E-26 roster: argv flag => the root config key it mirrors. The
     * house triad in one table — kebab-case on argv, snake_case in the
     * override dict, camelCase on the Config property.
     *
     * @var array<string, string>
     */
    private const E26_FLAGS = [
        'idiom-mining'    => 'idiom_mining',
        'helper-adoption' => 'helper_adoption',
        'call-sequence'   => 'call_sequence',
        'literal-census'  => 'literal_census',
        'corpus-rollups'  => 'corpus_rollups',
        'themes'          => 'themes',
    ];

    /**
     * Observable arm: the argv legs a run needs => the conditional trailing
     * summary keys that run must grow. `helper-adoption` is absent on
     * purpose: the adoption ledger answers placement-side, which its own
     * test pins below.
     *
     * @var array<string, array{0: list<string>, 1: list<string>}>
     */
    private const E26_SUMMARY_ARMS = [
        'idiom-mining'    => [['idiom-mining'], ['idiom_census']],
        'call-sequence'   => [['idiom-mining', 'call-sequence'], ['idiom_census', 'call_sequences']],
        'literal-census'  => [['literal-census'], ['literal_census']],
        'corpus-rollups'  => [['corpus-rollups'], ['rollups']],
        'themes'          => [['themes'], ['themes']],
    ];

    public function testE26SixFlagsAreRegisteredKebabCasedAsValueNone(): void
    {
        $app = new Application();
        $app->add(new Command());
        $definition = $app->find('analyze')->getDefinition();

        foreach (self::E26_FLAGS as $flag => $key) {
            self::assertTrue($definition->hasOption($flag), "--{$flag} is a registered analyze option");
            if (str_contains($flag, '-')) {
                self::assertFalse($definition->hasOption($key),
                    "no snake_case form of '{$key}' leaks into the CLI (config shape, not a flag)");
            }

            $option = $definition->getOption($flag);
            self::assertFalse($option->isValueRequired(), "bool knob: --{$flag} takes no argument");
            self::assertFalse($option->isValueOptional(), "bool knob: --{$flag} takes no argument");
            self::assertNull($option->getShortcut(), "low-traffic knob: --{$flag} claims no shortcut");
            self::assertStringContainsString($key, $option->getDescription(),
                "--{$flag} must name the config key it mirrors (one knob, two spellings)");
        }
    }

    public function testE26SixFlagsAreGroupedUnderDetectionTuning(): void
    {
        $method = new \ReflectionMethod(Command::class, 'buildGroupedHelp');
        $help = (string)$method->invoke(new Command());

        $from = strpos($help, 'Detection tuning');
        $to = strpos($help, 'Output / reports');
        self::assertIsInt($from);
        self::assertIsInt($to);
        self::assertLessThan($to, $from, 'the roster lives inside its own group heading');
        $group = substr($help, $from, $to - $from);

        foreach (array_keys(self::E26_FLAGS) as $flag) {
            self::assertStringContainsString("--{$flag}", $group,
                "--{$flag} belongs to the Detection tuning group, beside its --lsh-tier siblings");
        }
    }

    public function testE26EachFlagThreadsItsSnakeCaseOverrideKey(): void
    {
        $command = new Command();
        $method = new \ReflectionMethod(Command::class, 'parseCliOverrides');
        $parse = static function (array $params) use ($command, $method): array {
            /** @var array<string, mixed> $overrides */
            $overrides = $method->invoke($command, new ArrayInput($params, $command->getDefinition()), new BufferedOutput());
            return $overrides;
        };

        $baseline = $parse(['paths' => ['.']]);
        foreach (self::E26_FLAGS as $flag => $key) {
            self::assertArrayNotHasKey($key, $baseline,
                "an unarmed run must not thread '{$key}' at all (the default stays untouched)");

            $overrides = $parse(['paths' => ['.'], "--{$flag}" => true]);
            self::assertArrayHasKey($key, $overrides, "--{$flag} must thread the '{$key}' override key");
            self::assertTrue($overrides[$key], "--{$flag} is a presence flag: it threads true");
        }
    }

    public function testE26UnarmedRunGrowsNoneOfTheConditionalSummaryBlocks(): void
    {
        $payload = $this->analyzeE26([]);
        self::assertSame(0, $payload['exit']);
        $summary = (array)($payload['payload']['summary'] ?? []);

        foreach (self::E26_SUMMARY_ARMS as [, $keys]) {
            foreach ($keys as $key) {
                self::assertArrayNotHasKey($key, $summary,
                    "summary.{$key} must stay absent on a run no flag or key turned on (frozen goldens)");
            }
        }
        self::assertGreaterThan(0, count((array)($payload['payload']['clusters'] ?? [])),
            'the control run is not vacuously empty: it really clustered the corpus');
    }

    public function testE26EachFlagArmsItsConditionalSummaryBlock(): void
    {
        $control = $this->analyzeE26([]);
        $baselineIds = $this->clusterIds($control);

        foreach (self::E26_SUMMARY_ARMS as $flag => [$legs, $keys]) {
            $payload = $this->analyzeE26($legs);
            self::assertSame(0, $payload['exit'], "--{$flag} must run clean");
            $summary = (array)($payload['payload']['summary'] ?? []);
            foreach ($keys as $key) {
                self::assertArrayHasKey($key, $summary,
                    "--{$flag} must grow the conditional summary.{$key} block (the acceptance observable)");
            }
            self::assertSame($baselineIds, $this->clusterIds($payload),
                "--{$flag} is a census/view knob: it must not move a single cluster verdict");
        }
    }

    public function testE26HelperAdoptionFlagGainsThePlacementCanonicalTarget(): void
    {
        // The ledger's JSON face is placement-side: an unarmed run carries
        // no shared-host directory, and the micro-fixture's planted helper
        // (inline_0.php re-implements the preamble helpers) must surface as
        // a canonical target once the flag rides --idiom-mining.
        $without = $this->analyzeE26(['idiom-mining']);
        $with = $this->analyzeE26(['idiom-mining', 'helper-adoption']);

        self::assertSame(0, $without['exit']);
        self::assertSame(0, $with['exit']);
        self::assertSame(0, $this->placementKeyCount($without, 'canonical'));
        self::assertSame(0, $this->placementKeyCount($without, 'lca_directory'));
        self::assertGreaterThanOrEqual(1, $this->placementKeyCount($with, 'canonical'),
            '--helper-adoption must name a canonical target for the helper family it accounts');
        self::assertGreaterThan(0, $this->placementKeyCount($with, 'lca_directory'),
            '--helper-adoption must grow the shared-host placement advice');
        self::assertSame($this->clusterIds($without), $this->clusterIds($with),
            'the ledger is a display layer: cluster verdicts must not move');
    }

    public function testE26ChainFlagsRefuseTheirMissingPreconditionWithExitTwo(): void
    {
        foreach (['helper-adoption', 'call-sequence'] as $flag) {
            $payload = $this->analyzeE26([$flag]);
            self::assertSame(2, $payload['exit'], "--{$flag} alone must exit 2, not half-arm a census");
            self::assertStringContainsString('requires idiom_mining', $payload['display'],
                "--{$flag} must name the knob it depends on (same refusal grammar as the config file)");
        }
    }

    public function testE26IdiomMiningFlagRefusesWithoutFragmentKindsWithExitTwo(): void
    {
        // The capture is fragment-gated and the implicit all-kinds roster
        // excludes 'fragment' — the flag inherits the file route's refusal
        // verbatim rather than reporting a quiet zero census.
        $payload = $this->analyzeE26(['idiom-mining'], explicitKinds: false);
        self::assertSame(2, $payload['exit']);
        self::assertStringContainsString('idiom_mining requires', $payload['display']);
        self::assertStringContainsString('fragment', $payload['display']);
    }

    public function testE26FlagChannelAndConfigFileChannelRenderOnePayload(): void
    {
        // Same six knobs, two channels: the argv lane and the root
        // phpdup.json lane must not differ by one byte outside `meta`
        // (the run wall-clock window). Caches are off on BOTH sides and the
        // store lives in scratch, so nothing here can ride replay
        // provenance from an earlier run.
        $byFlags = $this->analyzeE26(array_keys(self::E26_FLAGS));
        $byFile = $this->analyzeE26([], array_fill_keys(array_values(self::E26_FLAGS), true));

        self::assertSame(0, $byFlags['exit']);
        self::assertSame(0, $byFile['exit']);
        $strip = static function (array $payload): string {
            unset($payload['payload']['meta']);
            return (string)json_encode($payload['payload']);
        };
        self::assertSame($strip($byFile), $strip($byFlags),
            'the two channels of one knob must render one payload (argv lane vs file lane)');
    }

    public function testE26SixKeysStayRootOnlyInShapeOverridesButValidateAtRoot(): void
    {
        // argv joined the surface; the root-only law did not move. Each key
        // is a whole-run census, so a committed subtree `.phpdup.json` must
        // never arm it — while the root file keeps admitting the bool.
        $loader = new ConfigLoader();
        $shape = new \ReflectionMethod($loader, 'shapeOverrides');

        foreach (self::E26_FLAGS as $flag => $key) {
            /** @var array<string, mixed> $emitted */
            $emitted = $shape->invoke($loader, [$key => true]);
            self::assertSame([], $emitted,
                "shapeOverrides must not admit '{$key}' per-directory (--{$flag} is root-only either way)");
        }

        // The root file keeps admitting all six together — and with them the
        // chain doors (the census family's own preconditions) stay satisfied.
        try {
            $loader->validate(array_merge(
                ['kinds' => ['function', 'method', 'fragment']],
                array_fill_keys(array_values(self::E26_FLAGS), true),
            ));
        } catch (\Throwable $e) {
            $this->fail('the root phpdup.json must keep admitting all six keys: ' . $e->getMessage());
        }
    }

    /**
     * Copy of the micro-fixture the E-26 probes run against (never scan the
     * checkout itself: the tree is other lanes' live surface).
     */
    private function e26Corpus(): string
    {
        $dir = $this->scratchDir() . '/e26-micro-fixture';
        if (!is_dir($dir)) {
            $src = realpath(__DIR__ . '/../../Fixtures/micro-fixture');
            self::assertIsString($src, 'the micro-fixture corpus must exist');
            self::copyTree($src, $dir);
        }

        return $dir;
    }

    /**
     * One `analyze` over the E-26 corpus through the real Command::execute()
     * path. Kinds are named explicitly by default because the fragment
     * capture is the precondition of the census family. Both disk caches are
     * off and the store points at scratch, so no lane can ride another
     * lane's replay provenance.
     *
     * @param list<string> $flags argv legs, each passed as '--flag' => true
     * @param array<string, bool> $configKeys keys to carry in the root config file
     * @return array{exit: int, display: string, payload: array<string, mixed>}
     */
    private function analyzeE26(array $flags, array $configKeys = [], bool $explicitKinds = true): array
    {
        $stamp = uniqid('', true);
        $jsonPath = $this->scratchDir() . '/e26-' . $stamp . '.json';
        $configPath = $this->scratchDir() . '/e26-cfg-' . $stamp . '.json';
        file_put_contents($configPath, json_encode(array_merge(
            ['cache_dir' => $this->scratchDir() . '/e26-cache'],
            $configKeys,
        )));

        $params = [
            'paths'            => [$this->e26Corpus()],
            '--config'         => $configPath,
            '--json'           => $jsonPath,
            '--no-cache'       => true,
            '--no-incremental' => true,
            '--plain'          => true,
            '--min-impact'     => 1,
        ];
        if ($explicitKinds) {
            $params['--kinds'] = 'function,method,fragment';
        }
        foreach ($flags as $flag) {
            $params['--' . $flag] = true;
        }

        try {
            $app = new Application('phpdup', '0.1.0');
            $app->add(new Command());
            $tester = new CommandTester($app->find('analyze'));
            $exit = $tester->execute($params);
            $raw = (string)@file_get_contents($jsonPath);
        } finally {
            @unlink($jsonPath);
            @unlink($configPath);
        }

        $decoded = json_decode($raw, true);

        return [
            'exit'    => $exit,
            'display' => $tester->getDisplay(),
            'payload' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * @param array{payload: array<string, mixed>} $payload
     * @return list<string>
     */
    private function clusterIds(array $payload): array
    {
        $ids = [];
        foreach ((array)($payload['payload']['clusters'] ?? []) as $cluster) {
            $ids[] = (string)($cluster['id'] ?? '');
        }

        return $ids;
    }

    /**
     * @param array{payload: array<string, mixed>} $payload
     */
    private function placementKeyCount(array $payload, string $key): int
    {
        $count = 0;
        foreach ((array)($payload['payload']['clusters'] ?? []) as $cluster) {
            $placement = (array)($cluster['placement'] ?? []);
            if (array_key_exists($key, $placement)) {
                $count++;
            }
        }

        return $count;
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0o777, true);
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            $target = $to . '/' . $items->getSubPathname();
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0o777, true);
                }
                continue;
            }
            copy($item->getPathname(), $target);
        }
    }

    private static function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
