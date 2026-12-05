<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Normalization;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\DbOpRegistry;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\AstSerializer;

/**
 * Integration tests for option 4 of
 * docs/plans/orm-db-semantic-dedup.md: the user-extensible DB
 * symbol equivalence registry.
 *
 * The DbOpRegistry already accepts custom method/function maps.
 * These tests verify that the wiring from `phpdup.json -> db_symbols`
 * (and from a profile JSON) all the way down to the Normalizer's
 * canonicalised AST works end-to-end.
 */
final class CustomDbSymbolsTest extends TestCase
{
    public function testCustomMethodSymbolFoldsToSyntheticOp(): void
    {
        $registry = new DbOpRegistry(customMethodOps: ['frobnicate' => DbOpRegistry::OP_QUERY]);
        $tokens = $this->canonicalTokens(
            '<?php function f($x, $y) { return $x->frobnicate($y); }',
            $registry,
        );
        $this->assertContains('Name|n:__DB_QUERY__', $tokens,
            'a method named in the custom registry must fold to its op-class synthetic call');
    }

    public function testCustomFunctionSymbolFoldsToSyntheticOp(): void
    {
        $registry = new DbOpRegistry(customFunctionOps: ['custom_db_call' => DbOpRegistry::OP_READ]);
        $tokens = $this->canonicalTokens(
            '<?php function f($x) { return custom_db_call($x); }',
            $registry,
        );
        $this->assertContains('Name|n:__DB_READ__', $tokens);
    }

    public function testConfigLoaderRoundTripsDbSymbolsFromJson(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode([
            'db_aware'   => true,
            'db_symbols' => [
                'methods'   => ['myfind' => 'db.read'],
                'functions' => ['my_query' => 'db.query'],
            ],
        ]));
        try {
            $config = (new ConfigLoader())->load(paths: ['src'], configFile: $tmp);
            $this->assertSame(['myfind' => 'db.read'], $config->dbSymbolsMethods);
            $this->assertSame(['my_query' => 'db.query'], $config->dbSymbolsFunctions);
        } finally {
            @unlink($tmp);
        }
    }

    public function testGateFlipSteeringPayloadIsRefusedPerDirectory(): void
    {
        // once-S70 (php-dup-finder-once-141): the exact steering payload
        // this step exists to kill — a subtree pack re-classifying the
        // generic tier name 'get' as db.write, which would flip
        // DbOpRegistry::requiresReceiverEvidence() for that directory
        // only and silently steer the whole-run clustering pass. It must
        // be REFUSED at discovery, while the same payload as the ROOT
        // config stays fully live (root/profile/override-dict channels
        // are the legitimate routes — see testCustomEntryOverridesStock
        // and the profile round-trips above).
        $root = sys_get_temp_dir() . '/phpdup-s70-' . bin2hex(random_bytes(6));
        mkdir($root . '/sub', 0777, true);
        try {
            file_put_contents(
                $root . '/sub/.phpdup.json',
                (string) json_encode(['db_aware' => true, 'db_symbols' => ['methods' => ['get' => 'db.write']]]),
            );
            $loader = new ConfigLoader(warnOnSkip: false);
            try {
                $loader->load([$root], null);
                $this->fail('load() must refuse db_symbols in a per-directory .phpdup.json (once-S70)');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith(
                    'db_symbols is not a per-directory key (root phpdup.json only): ',
                    $e->getMessage(),
                    'refusal must keep the shared-roster message voice',
                );
                $this->assertStringContainsString($root . '/sub/.phpdup.json', $e->getMessage());
            }

            // Contrast leg: the identical payload as the ROOT phpdup.json
            // loads fine and populates the root map.
            $rootDir = sys_get_temp_dir() . '/phpdup-s70-root-' . bin2hex(random_bytes(6));
            mkdir($rootDir, 0777, true);
            try {
                file_put_contents(
                    $rootDir . '/phpdup.json',
                    (string) json_encode(['db_aware' => true, 'db_symbols' => ['methods' => ['get' => 'db.write']]]),
                );
                $config = (new ConfigLoader(warnOnSkip: false))->load([$rootDir], $rootDir . '/phpdup.json');
                $this->assertSame(['get' => 'db.write'], $config->dbSymbolsMethods,
                    'the root-file channel must stay live for the same pack');
            } finally {
                self::rmrf($rootDir);
            }
        } finally {
            self::rmrf($root);
        }
    }

    private static function rmrf(string $dir): void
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

    public function testConfigLoaderValidatesDbSymbolsShape(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown config key 'db_symbols.bogus'");
        (new ConfigLoader())->validate([
            'db_symbols' => ['bogus' => []],
        ]);
    }

    public function testConfigLoaderValidatesOpEnumeration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('db_symbols.methods.foo');
        (new ConfigLoader())->validate([
            'db_symbols' => ['methods' => ['foo' => 'db.unknown']],
        ]);
    }

    public function testCustomEntryOverridesStock(): void
    {
        // Prove that custom entries take precedence — flip the canonical
        // op of an existing stock entry to demonstrate.
        $registry = new DbOpRegistry(customMethodOps: ['find' => DbOpRegistry::OP_DELETE]);
        $tokens = $this->canonicalTokens(
            '<?php function f($id) { return User::find($id); }',
            $registry,
        );
        $this->assertContains('Name|n:__DB_DELETE__', $tokens,
            'custom override must replace the stock OP_READ classification');
    }

    public function testUserConfiguredGenericNameBypassesReceiverGate(): void
    {
        // engine-003 half A, F-1 cure: `get` sits in the generic name
        // tier and needs receiver evidence — unless the user's
        // mapping says something the stock table does NOT. An
        // informative re-classification (`get` folded as a WRITE) is
        // itself evidence, so `$x->get($k)` folds on a bare variable.
        $registry = new DbOpRegistry(customMethodOps: ['get' => DbOpRegistry::OP_WRITE]);
        $tokens = $this->canonicalTokens(
            '<?php function f($x, $k) { return $x->get($k); }',
            $registry,
        );
        $this->assertContains('Name|n:__DB_WRITE__', $tokens,
            'an informative user mapping must fold without receiver evidence');
        // A verbatim re-statement of the stock op adds nothing and
        // keeps the gate (this is the shape bundled profiles ship):
        $restated = new DbOpRegistry(customMethodOps: ['get' => DbOpRegistry::OP_READ]);
        $this->assertTrue($restated->requiresReceiverEvidence('get'));
        $this->assertNotContains('Name|n:__DB_READ__', $this->canonicalTokens(
            '<?php function f($x, $k) { return $x->get($k); }', $restated,
        ));
        // The stock default registry still gates it (the entry-flag
        // derivation itself is pinned in DbOpRegistryTest —
        // genericNameTier()/gate-agreement — since engine-S06b).
        $this->assertTrue(DbOpRegistry::default()->requiresReceiverEvidence('get'));
        $this->assertTrue(DbOpRegistry::default()->requiresReceiverEvidence('ALL'));
        $this->assertTrue(DbOpRegistry::default()->requiresReceiverEvidence('save'));
        $this->assertFalse(DbOpRegistry::default()->requiresReceiverEvidence('find'));
        $this->assertFalse(DbOpRegistry::default()->requiresReceiverEvidence('flush'));
        $this->assertFalse(DbOpRegistry::default()->requiresReceiverEvidence('frobnicate'));
        // save => db.write restates the stock op (gate survives);
        // save => db.read differs (informative, exempt).
        $this->assertTrue((new DbOpRegistry(customMethodOps: ['save' => DbOpRegistry::OP_WRITE]))
            ->requiresReceiverEvidence('save'));
        $this->assertFalse((new DbOpRegistry(customMethodOps: ['save' => DbOpRegistry::OP_READ]))
            ->requiresReceiverEvidence('save'));
    }

    public function testBundledPackRestatementDoesNotDisableReceiverGate(): void
    {
        // engine-003 F-1: 18 of the 29 bundled db-aware-* packs map
        // tier names verbatim onto their stock ops, and
        // ProjectProfileDetector
        // auto-applies them from nothing but a composer dependency —
        // machinery that is not user intent must not switch the gate
        // off. `db-aware-redis` maps `get => db.read` (stock); with
        // that pack's symbols the cache-flavoured repro this step
        // exists to kill must stay unfolded.
        $profile = \Phpdup\Cli\ProfileRegistry::bundled()->load('db-aware-redis');
        $methods = $profile['db_symbols']['methods'];
        $this->assertSame('db.read', $methods['get'] ?? null,
            'premise: the bundled redis pack re-states the stock get op');
        $registry = new DbOpRegistry(customMethodOps: $methods);
        $this->assertTrue($registry->requiresReceiverEvidence('get'),
            'a verbatim pack re-statement must not exempt the tier name');
        $tokens = $this->canonicalTokens(
            '<?php function f($k) { return $this->store->get($k); }',
            $registry,
        );
        $this->assertNotContains('Name|n:__DB_READ__', $tokens,
            'store->get() must not fold into a DB clone under an auto-applied pack');
    }

    public function testCamelCasePackKeysFoldDespiteLowerCasedStockConvention(): void
    {
        // Key-casing convention pin (engine-S06b, r1 N-1 disk-corrected;
        // posture updated by engine-S10, OWNER RULING 2026-12-03 option
        // (a)). The stock tables and the JSON round-trip use lower-cased
        // keys; the 177 camelCase keys that once spanned 18 of the 29
        // bundled packs were SWEPT to lower-case by engine-S10, so the
        // packs now obey the house rule (.claude/rules/db-aware-
        // profiles.md MUST) directly. The CUSTOM leg this pin exercises
        // is unaffected by a pack sweep: user-supplied `db_symbols` /
        // direct `customMethodOps` entries may still arrive camelCase
        // (the config door lower-cases at extractDbSymbols, the registry
        // constructor folds again at :465 — belt and braces). This pin
        // keeps that equivalence load-bearing rather than accidental:
        // a camelCase custom key folds the camelCase call, and the
        // lower-case spelling of the same name reaches the same entry.
        $registry = new DbOpRegistry(customMethodOps: ['findAll' => DbOpRegistry::OP_READ]);
        $this->assertContains('Name|n:__DB_READ__', $this->canonicalTokens(
            '<?php function f($repo) { return $repo->findAll(); }', $registry,
        ));
        $this->assertSame(DbOpRegistry::OP_READ, $registry->lookupMethod('findALL'));
        $this->assertSame(DbOpRegistry::OP_READ, $registry->lookupMethod('findall'));
    }

    public function testBundledLaravelDbSymbolsLoadCleanly(): void
    {
        // The bundled profiles/db-aware-laravel.json must round-trip
        // through ProfileRegistry without issues so users can reach
        // it via `--profile=db-aware-laravel`.
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-laravel', $registry->listAvailable());
        $loaded = $registry->load('db-aware-laravel');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $this->assertIsArray($loaded['db_symbols']['methods']);
    }

    public function testBundledDoctrineDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-doctrine', $registry->listAvailable());
        $loaded = $registry->load('db-aware-doctrine');
        $this->assertArrayHasKey('db_symbols', $loaded);
    }

    public function testBundledCakeDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-cake', $registry->listAvailable());
        $loaded = $registry->load('db-aware-cake');
        $this->assertArrayHasKey('db_symbols', $loaded);
    }

    public function testBundledThinkormDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-thinkorm', $registry->listAvailable());
        $loaded = $registry->load('db-aware-thinkorm');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        // Verify some key think-orm methods are mapped
        $this->assertSame('db.read', $methods['find'] ?? null);
        $this->assertSame('db.read', $methods['select'] ?? null);
        $this->assertSame('db.write', $methods['insert'] ?? null);
        $this->assertSame('db.delete', $methods['delete'] ?? null);
    }

    public function testBundledMedooDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-medoo', $registry->listAvailable());
        $loaded = $registry->load('db-aware-medoo');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        $this->assertSame('db.read', $methods['select'] ?? null);
        $this->assertSame('db.write', $methods['insert'] ?? null);
        $this->assertSame('db.query', $methods['query'] ?? null);
    }

    public function testBundledPropelDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-propel', $registry->listAvailable());
        $loaded = $registry->load('db-aware-propel');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        $this->assertSame('db.read', $methods['doselect'] ?? null);
        $this->assertSame('db.write', $methods['doinsert'] ?? null);
        $this->assertSame('db.delete', $methods['dodelete'] ?? null);
    }

    public function testBundledRedbeanDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-redbean', $registry->listAvailable());
        $loaded = $registry->load('db-aware-redbean');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        $this->assertSame('db.read', $methods['find'] ?? null);
        $this->assertSame('db.write', $methods['store'] ?? null);
        $this->assertSame('db.delete', $methods['trash'] ?? null);
    }

    public function testBundledCycleDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-cycle', $registry->listAvailable());
        $loaded = $registry->load('db-aware-cycle');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        $this->assertSame('db.read', $methods['find'] ?? null);
        $this->assertSame('db.write', $methods['persist'] ?? null);
    }

    public function testBundledPhpActiveRecordDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-phpactiverecord', $registry->listAvailable());
        $loaded = $registry->load('db-aware-phpactiverecord');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        $this->assertSame('db.read', $methods['find'] ?? null);
        $this->assertSame('db.read', $methods['first'] ?? null);
        $this->assertSame('db.write', $methods['create'] ?? null);
        $this->assertSame('db.delete', $methods['destroy'] ?? null);
    }

    public function testBundledMyadminDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-myadmin', $registry->listAvailable());
        $loaded = $registry->load('db-aware-myadmin');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        // Verify key MyAdmin db_abstraction methods
        $this->assertSame('db.read', $methods['next_record'] ?? null);
        $this->assertSame('db.read', $methods['qr'] ?? null);
        $this->assertSame('db.query', $methods['query'] ?? null);
        $this->assertSame('db.write', $methods['getlastinsertid'] ?? null); // swept lower-case (engine-S10)
        $this->assertSame('db.execute', $methods['prepare'] ?? null);
    }

    public function testBundledMyadminOrmDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-myadmin-orm', $registry->listAvailable());
        $loaded = $registry->load('db-aware-myadmin-orm');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        // Verify key MyAdmin ORM methods
        $this->assertSame('db.read', $methods['find'] ?? null);
        $this->assertSame('db.read', $methods['load'] ?? null);
        $this->assertSame('db.write', $methods['save'] ?? null);
        $this->assertSame('db.delete', $methods['delete'] ?? null);
    }

    public function testBundledCodeigniterDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-codeigniter', $registry->listAvailable());
        $loaded = $registry->load('db-aware-codeigniter');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        // Verify key CodeIgniter DB methods
        $this->assertSame('db.read', $methods['get'] ?? null);
        $this->assertSame('db.write', $methods['insert'] ?? null);
        $this->assertSame('db.write', $methods['update'] ?? null);
        $this->assertSame('db.delete', $methods['delete'] ?? null);
    }

    public function testBundledLaminasDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-laminas', $registry->listAvailable());
        $loaded = $registry->load('db-aware-laminas');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        // Verify key Laminas DB methods
        $this->assertSame('db.read', $methods['select'] ?? null);
        $this->assertSame('db.read', $methods['fetchall'] ?? null); // swept lower-case (engine-S10)
        $this->assertSame('db.read', $methods['fetchone'] ?? null); // swept lower-case (engine-S10)
        $this->assertSame('db.write', $methods['insert'] ?? null);
        $this->assertSame('db.read', $methods['query'] ?? null);
    }

    public function testBundledYiiDbSymbolsLoadCleanly(): void
    {
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        $this->assertContains('db-aware-yii', $registry->listAvailable());
        $loaded = $registry->load('db-aware-yii');
        $this->assertArrayHasKey('db_symbols', $loaded);
        $methods = $loaded['db_symbols']['methods'];
        // Verify key Yii ActiveRecord methods
        $this->assertSame('db.read', $methods['find'] ?? null);
        $this->assertSame('db.read', $methods['findone'] ?? null); // swept lower-case (engine-S10)
        $this->assertSame('db.read', $methods['findall'] ?? null); // swept lower-case (engine-S10)
        $this->assertSame('db.write', $methods['save'] ?? null);
        $this->assertSame('db.delete', $methods['delete'] ?? null);
    }

    public function testNewDbAwareProfilesCoverKeyCrudOperations(): void
    {
        // Verify all new profiles map the four basic CRUD operations
        $profiles = ['db-aware-codeigniter', 'db-aware-laminas', 'db-aware-yii',
                     'db-aware-thinkorm', 'db-aware-medoo', 'db-aware-propel',
                     'db-aware-redbean', 'db-aware-cycle', 'db-aware-phpactiverecord',
                     'db-aware-myadmin-orm'];
        $registry = \Phpdup\Cli\ProfileRegistry::bundled();
        foreach ($profiles as $name) {
            $loaded = $registry->load($name);
            $methods = $loaded['db_symbols']['methods'];
            $hasRead = in_array('db.read', $methods, true);
            $hasWrite = in_array('db.write', $methods, true);
            $hasDelete = in_array('db.delete', $methods, true);
            $this->assertTrue($hasRead && $hasWrite && $hasDelete,
                "Profile $name must cover db.read, db.write, and db.delete operations");
        }
    }

    public function testTrinityRefusesCustomWriteVerbAsMutatorAndTakesItAsTerminator(): void
    {
        // engine-S03 acceptance 3 seam: the mutate-side WRITE refusal in
        // TrinityCollapser::isMutateOf() reads the SAME registry the
        // user extended — a custom OP_WRITE mapping routes `updateAll`
        // out of the absorb and onto the save-terminator arm, exactly
        // like the stock `update`.
        $code = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
            $u->updateAll(["x" => 1]);
        }';
        $custom = $this->trinityTokens($code, new DbOpRegistry(
            customMethodOps: ['updateAll' => DbOpRegistry::OP_WRITE],
        ));
        $this->assertContains('Name|n:__DB_UPSERT__', $custom,
            'a user-declared WRITE verb must terminate the trinity, not feed the absorb');
        $stock = $this->trinityTokens($code, new DbOpRegistry());
        $this->assertNotContains('Name|n:__DB_UPSERT__', $stock,
            'without the WRITE mapping updateAll is a setter-shaped mutate and the save-less run must not fold');
        $this->assertContains('Identifier|id:__CALL_updateAll', $stock,
            'the unfolded statement must stay visible with the stock registry');
    }

    /** @return list<string> */
    private function trinityTokens(string $code, DbOpRegistry $registry): array
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $normalizer = new Normalizer(
            mode: 'aggressive',
            dbAware: false,
            dbOpRegistry: $registry,
            trinityCollapse: true,
        );
        $normalizer->normalize($blocks[0]);
        return AstSerializer::tokens($blocks[0]->canonical);
    }

    /** @return list<string> */
    private function canonicalTokens(string $code, DbOpRegistry $registry): array
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $normalizer = new Normalizer(
            mode: 'aggressive',
            dbAware: true,
            dbOpRegistry: $registry,
        );
        $normalizer->normalize($blocks[0]);
        return AstSerializer::tokens($blocks[0]->canonical);
    }
}
