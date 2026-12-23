<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\ComposerJsonReader;
use Phpdup\Cli\ProfileRegistry;
use Phpdup\Cli\ProjectProfileDetector;

final class ProjectProfileDetectorTest extends TestCase
{
    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            $this->rrmdir($dir);
        }
        $this->cleanup = [];
    }

    public function testLaravelMarkerDetectsLaravel(): void
    {
        $root = $this->mkproject(['artisan' => '#!/usr/bin/env php']);
        $this->assertSame('laravel', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testSymfonyMarkerDetectsSymfony(): void
    {
        $root = $this->mkproject(['bin/console' => '#!/usr/bin/env php']);
        $this->assertSame('symfony', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testDrupalMarkerDetectsDrupal(): void
    {
        $root = $this->mkproject(['core/lib/Drupal.php' => '<?php class Drupal {}']);
        $this->assertSame('drupal', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testWordPressMarkerDetectsWordPress(): void
    {
        $root = $this->mkproject(['wp-config.php' => '<?php // wp']);
        $this->assertSame('wordpress', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testComposerJsonAloneIsGeneric(): void
    {
        $root = $this->mkproject(['composer.json' => '{}']);
        $this->assertSame('generic', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testEmptyDirIsGeneric(): void
    {
        $root = $this->mkproject([]);
        $this->assertSame('generic', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testRegistryLoadsBundledProfiles(): void
    {
        $registry = ProfileRegistry::bundled();
        $available = $registry->listAvailable();
        $this->assertContains('laravel', $available);
        $this->assertContains('symfony', $available);
        $this->assertContains('drupal', $available);
        $this->assertContains('wordpress', $available);
        $this->assertContains('generic', $available);

        $laravel = $registry->load('laravel');
        $this->assertArrayHasKey('exclude', $laravel);
        $this->assertContains('vendor/**', $laravel['exclude']);
        $this->assertArrayNotHasKey('_description', $laravel, 'profile loader strips the human description');
    }

    public function testRegistryRejectsUnknownProfile(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Unknown profile/');
        ProfileRegistry::bundled()->load('does-not-exist');
    }

    public function testDoctrinePackageDetectsDbAwareDoctrine(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['doctrine/orm' => '^2.0']])]);
        $this->assertSame('db-aware-doctrine', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testDoctrineBundlePackageDetectsDbAwareDoctrine(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['doctrine/doctrine-bundle' => '^2.0']])]);
        $this->assertSame('db-aware-doctrine', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testCycleOrmPackageDetectsDbAwareCycle(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['cycle/orm' => '^3.0']])]);
        $this->assertSame('db-aware-cycle', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testPropelPackageDetectsDbAwarePropel(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['propel/propel' => '^2.0']])]);
        $this->assertSame('db-aware-propel', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testPropelOrmPackageDetectsDbAwarePropel(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['propelorm/propel' => '^2.0']])]);
        $this->assertSame('db-aware-propel', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testRedbeanPackageDetectsDbAwareRedbean(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['gabordemooij/redbean' => '^5.0']])]);
        $this->assertSame('db-aware-redbean', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testCakeOrmPackageDetectsDbAwareCake(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['cakephp/orm' => '^4.0']])]);
        $this->assertSame('db-aware-cake', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testMedooPackageDetectsDbAwareMedoo(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['catfan/medoo' => '^2.0']])]);
        $this->assertSame('db-aware-medoo', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testPhpActiverecordPackageDetectsDbAwarePhpactiverecord(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['php-activerecord/php-activerecord' => '^1.0']])]);
        $this->assertSame('db-aware-phpactiverecord', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testThinkormPackageDetectsDbAwareThinkorm(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['topthink/think-orm' => '^2.0']])]);
        $this->assertSame('db-aware-thinkorm', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testPredisPackageDetectsDbAwareRedis(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['predis/predis' => '^2.0']])]);
        $this->assertSame('db-aware-redis', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testCredisPackageDetectsDbAwareRedis(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['colinmollenhour/credis' => '^1.0']])]);
        $this->assertSame('db-aware-redis', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testPhpredisPackageDetectsDbAwareRedis(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['phpredis/phpredis' => '^5.0']])]);
        $this->assertSame('db-aware-redis', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testMongoDBPackageDetectsDbAwareMongodb(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['mongodb/mongodb' => '^1.0']])]);
        $this->assertSame('db-aware-mongodb', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testElasticsearchPackageDetectsDbAwareElasticsearch(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['elasticsearch/elasticsearch' => '^8.0']])]);
        $this->assertSame('db-aware-elasticsearch', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testNeo4jPhpClientPackageDetectsDbAwareNeo4j(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['laudis/neo4j-php-client' => '^2.0']])]);
        $this->assertSame('db-aware-neo4j', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testInfluxdbClientPackageDetectsDbAwareInfluxdb(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['influxdata/influxdb-client-php' => '^2.0']])]);
        $this->assertSame('db-aware-influxdb', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testCouchdbOdmPackageDetectsDbAwareCouchdb(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['doctrine/couchdb-odm' => '^1.0']])]);
        $this->assertSame('db-aware-couchdb', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testCouchbasePackageDetectsDbAwareCouchbase(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['couchbase/couchbase' => '^4.0']])]);
        $this->assertSame('db-aware-couchbase', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testIdiormPackageDetectsDbAwareIdiorm(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['j4mie/idiorm' => '^1.0']])]);
        $this->assertSame('db-aware-idiorm', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testParisPackageDetectsDbAwareIdiorm(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['paris/paris' => '^1.0']])]);
        $this->assertSame('db-aware-idiorm', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testPhalconPackageDetectsDbAwarePhalcon(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['phalcon/cphalcon' => '^5.0']])]);
        $this->assertSame('db-aware-phalcon', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testLaravelFrameworkPackageDetectsDbAwareLaravel(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['laravel/framework' => '^11.0']])]);
        $this->assertSame('db-aware-laravel', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testLaravelFrameworkBeatsIlluminateDatabase(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode([
            'require' => ['laravel/framework' => '^11.0', 'illuminate/database' => '^11.0'],
        ])]);
        $this->assertSame('db-aware-laravel', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testCodeigniterPackageDetectsDbAwareCodeigniter(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['codeigniter4/framework' => '^4.5']])]);
        $this->assertSame('db-aware-codeigniter', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testLaminasDbPackageDetectsDbAwareLaminas(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['laminas/laminas-db' => '^2.0']])]);
        $this->assertSame('db-aware-laminas', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testZendDbPackageDetectsDbAwareLaminas(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['zendframework/zend-db' => '^2.0']])]);
        $this->assertSame('db-aware-laminas', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testYiiPackageDetectsDbAwareYii(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['yiisoft/yii2' => '^2.0']])]);
        $this->assertSame('db-aware-yii', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testYiiDbPackageDetectsDbAwareYii(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['yiisoft/db' => '^1.0']])]);
        $this->assertSame('db-aware-yii', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testMyadminCorePackageDetectsDbAwareMyadminOrm(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['detain/myadmin' => 'dev-master']])]);
        $this->assertSame('db-aware-myadmin-orm', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testDbAbstractionPackageDetectsDbAwareMyadmin(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode(['require' => ['detain/db_abstraction' => 'dev-master']])]);
        $this->assertSame('db-aware-myadmin', (new ProjectProfileDetector())->detect([$root]));
    }

    public function testMyadminCoreBeatsDbAbstraction(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode([
            'require' => ['detain/myadmin' => 'dev-master', 'detain/db_abstraction' => 'dev-master'],
        ])]);
        $this->assertSame('db-aware-myadmin-orm', (new ProjectProfileDetector())->detect([$root]));
    }

    /**
     * shell-S41 (php-dup-finder-shell-042): the root composer.json is read and
     * decoded AT MOST ONCE per detectIn() call; all 29 db-aware probes are
     * flip-lookups into the prepared key set. The injected ComposerJsonReader
     * counts real file_get_contents calls, pinning the CALL-scope discipline
     * structurally: an instance-wide or static memo would collapse the
     * two-root case to one read and redden the second assertion.
     */
    public function testComposerRootDecodedOncePerDetectCall(): void
    {
        $reader = new ComposerJsonReader();
        $detector = new ProjectProfileDetector($reader);

        $require = [];
        foreach (range(1, 60) as $i) {
            $require["acme{$i}/pkg{$i}"] = '^1.0';
        }
        $rootA = $this->mkproject(['composer.json' => json_encode([
            'require' => $require,
            'require-dev' => ['dev/fake' => '^1.0'],
        ])]);
        $this->assertSame('generic', $detector->detectIn($rootA), 'a 60-candidate full-roster walk still answers generic');
        $this->assertSame(1, $reader->readCount(), 'the full 29-probe roster is one read, not 36 candidate probes');

        $rootB = $this->mkproject(['composer.json' => json_encode(['require-dev' => ['cycle/orm' => '^3.0']])]);
        $this->assertSame('db-aware-cycle', $detector->detectIn($rootB), 'require-dev keys ride the same prepared set');
        $this->assertSame(2, $reader->readCount(), 'a second root re-reads: per-call cache, never instance/static memo');

        $shortReader = new ComposerJsonReader();
        $rootC = $this->mkproject([
            'artisan' => '#!/usr/bin/env php',
            'composer.json' => json_encode(['require' => ['laravel/framework' => '^11.0']]),
        ]);
        $this->assertSame('laravel', (new ProjectProfileDetector($shortReader))->detectIn($rootC));
        $this->assertSame(0, $shortReader->readCount(), 'a marker hit short-circuits before any composer read');

        $absentReader = new ComposerJsonReader();
        $rootD = $this->mkproject([]);
        $this->assertNull((new ProjectProfileDetector($absentReader))->detectIn($rootD));
        $this->assertSame(0, $absentReader->readCount(), 'an absent composer.json is never read');

        $badReader = new ComposerJsonReader();
        $rootE = $this->mkproject(['composer.json' => '{"require": [oops']);
        $this->assertSame('generic', (new ProjectProfileDetector($badReader))->detectIn($rootE), 'malformed body keeps the no-match -> generic answer');
        $this->assertSame(1, $badReader->readCount(), 'a malformed body rides the same single read');

        $scalarReader = new ComposerJsonReader();
        $rootF = $this->mkproject(['composer.json' => json_encode(['require' => 'not-an-array'])]);
        $this->assertSame('generic', (new ProjectProfileDetector($scalarReader))->detectIn($rootF), 'a scalar require section matches nothing, exactly as today\'s isset-on-string arm did');
        $this->assertSame(1, $scalarReader->readCount());
    }

    /**
     * shell-S32 class-killer: every db-aware symbol pack shipped in profiles/
     * must be registered in KNOWN_PROFILES, and every db-aware entry in
     * KNOWN_PROFILES must ship a file. Set-equality against the live
     * ProfileRegistry scan means an unregistered (unreachable) pack — the
     * six orphans this step fixed — can never happen silently again.
     */
    public function testKnownProfilesRegisterEveryBundledDbAwarePack(): void
    {
        $known = array_values(array_filter(
            ProjectProfileDetector::knownProfiles(),
            static fn (string $name): bool => str_starts_with($name, 'db-aware-'),
        ));
        $available = array_values(array_filter(
            ProfileRegistry::bundled()->listAvailable(),
            static fn (string $name): bool => str_starts_with($name, 'db-aware-'),
        ));
        sort($known);
        sort($available);

        // Registration census moved 23 -> 29 in shell-S32 (php-dup-finder-shell-037):
        // intentionally a ratchet — adding a 30th pack must bump this number
        // alongside the set-equality below, forcing the roster to stay honest.
        $this->assertCount(29, $known, 'db-aware-* entries in KNOWN_PROFILES');

        $this->assertSame(
            $available,
            $known,
            'db-aware packs shipped in profiles/ and registered in KNOWN_PROFILES must be the same set',
        );

        foreach (
            [
                'db-aware-laravel',
                'db-aware-codeigniter',
                'db-aware-laminas',
                'db-aware-yii',
                'db-aware-myadmin',
                'db-aware-myadmin-orm',
            ] as $orphan
        ) {
            $this->assertContains($orphan, $known, "the $orphan pack must be registered");
        }
    }

    /**
     * once-S16 (php-dup-finder-once-019): every static surface that names the
     * profile roster — profiles/*.json on disk, KNOWN_PROFILES, the --profile
     * option description printed in help, and the docs/CLI.md table row —
     * must be the same set. The disk list is re-derived here with its own
     * glob (never via ProfileRegistry) so the registry cannot vouch for
     * itself: a pack shipped but unregistered, or a name in docs/help with no
     * file behind it, fails loudly instead of becoming an exit-2 ghost.
     */
    public function testProfileSurfacesAgreeWithDisk(): void
    {
        $disk = [];
        foreach (glob(dirname(__DIR__, 3) . '/profiles/*.json') ?: [] as $file) {
            $disk[] = basename($file, '.json');
        }
        sort($disk);

        // Ghost-pack ratchet: the myadmin marker is detector-resolvable AND
        // ships a pack (the php-dup-finder-once-019 adjudication — add the
        // pack, do not drop the entry). Adding or removing a profile must
        // bump this count on purpose, alongside the set-equalities below.
        $this->assertCount(35, $disk, 'profiles/*.json files on disk');

        $known = ProjectProfileDetector::knownProfiles();
        sort($known);
        $this->assertSame($disk, $known, 'KNOWN_PROFILES must equal the disk roster exactly');

        $expected = $disk;
        $expected[] = 'auto';
        sort($expected);

        $description = (new Command())->getDefinition()->getOption('profile')->getDescription();
        if (preg_match('/^Apply a project profile \(([^)]*)\)/', $description, $hm) !== 1) {
            $this->fail('the --profile help text no longer carries the roster parenthetical: ' . $description);
        }
        $helpNames = explode('|', $hm[1]);
        sort($helpNames);
        $this->assertSame($expected, $helpNames, 'the --profile help roster must equal disk plus auto');

        $docs = file_get_contents(dirname(__DIR__, 3) . '/docs/CLI.md');
        $this->assertIsString($docs);
        if (preg_match('/\| `--profile NAME`.*?Apply a project profile \(([^)]*)\)/s', $docs, $dm) !== 1) {
            $this->fail('docs/CLI.md no longer carries the --profile NAME roster row');
        }
        preg_match_all('/`([^`]+)`/', $dm[1], $tokens);
        $docsNames = $tokens[1];
        sort($docsNames);
        $this->assertSame($expected, $docsNames, 'the docs/CLI.md --profile roster must equal disk plus auto');
    }

    /**
     * once-S16 (php-dup-finder-once-019): 'myadmin' was detector-resolvable
     * (the include/Orm / vendor/detain/db_abstraction markers) while shipping
     * no profiles/myadmin.json — a ghost the fatal shell-S25 load turned into
     * an exit-2 dead end on exactly the marker projects the detector answers
     * for. The pack exists now; this pins marker -> answer -> loadable.
     */
    public function testMyadminMarkerDetectsProfileAndPackLoads(): void
    {
        $root = $this->mkproject(['include/Orm/.keep' => '', 'vendor/detain/db_abstraction/.keep' => '']);
        $this->assertSame('myadmin', (new ProjectProfileDetector())->detect([$root]));
        $this->assertContains('myadmin', ProjectProfileDetector::knownProfiles());

        $profile = ProfileRegistry::bundled()->load('myadmin');
        $this->assertIsArray($profile);
        $this->assertArrayHasKey('exclude', $profile);
        $this->assertArrayHasKey('min_block_size', $profile);
        $this->assertArrayNotHasKey('_description', $profile, 'profile loader strips the human description');
    }

    /**
     * E-45 (once-158): the composer-package precedence that used to live in a
     * 29-arm if-ladder is now the PACKAGE_MARKERS table order — and this belt
     * pins that order verbatim. A reshuffle reddens here instead of silently
     * changing which db-aware profile a mixed-require corpus resolves to.
     */
    public function testPackageMarkerPrecedenceOrderIsPinned(): void
    {
        $markers = $this->packageMarkers();
        $this->assertCount(29, $markers, 'PACKAGE_MARKERS carries one row per db-aware profile');

        // Historic ladder order, preserved verbatim by E-45.
        $expectedOrder = [
            'db-aware-laravel',
            'db-aware-illuminate',
            'db-aware-aura',
            'db-aware-atlas',
            'db-aware-easydb',
            'db-aware-dibi',
            'db-aware-pixie',
            'db-aware-doctrine',
            'db-aware-cycle',
            'db-aware-propel',
            'db-aware-redbean',
            'db-aware-cake',
            'db-aware-codeigniter',
            'db-aware-laminas',
            'db-aware-yii',
            'db-aware-myadmin-orm',
            'db-aware-myadmin',
            'db-aware-medoo',
            'db-aware-phpactiverecord',
            'db-aware-thinkorm',
            'db-aware-redis',
            'db-aware-mongodb',
            'db-aware-elasticsearch',
            'db-aware-neo4j',
            'db-aware-influxdb',
            'db-aware-couchdb',
            'db-aware-couchbase',
            'db-aware-idiorm',
            'db-aware-phalcon',
        ];
        $this->assertSame(
            $expectedOrder,
            array_column($markers, 'profile'),
            'PACKAGE_MARKERS row order is the detection precedence — change it only on purpose',
        );

        // The table roster must be exactly the db-aware half of KNOWN_PROFILES.
        $knownDb = array_values(array_filter(
            ProjectProfileDetector::knownProfiles(),
            static fn (string $name): bool => str_starts_with($name, 'db-aware-'),
        ));
        $tableDb = $expectedOrder;
        sort($tableDb);
        sort($knownDb);
        $this->assertSame(
            $knownDb,
            $tableDb,
            'every db-aware profile in KNOWN_PROFILES must have a PACKAGE_MARKERS row (and no row may name a ghost)',
        );

        // 36 distinct package markers across the 29 rows.
        $packages = [];
        foreach ($markers as $marker) {
            foreach ($marker['packages'] as $package) {
                $this->assertArrayNotHasKey($package, $packages, "package {$package} may only be claimed by one row");
                $packages[$package] = true;
            }
        }
        $this->assertCount(36, $packages, 'composer-marker census');
    }

    /**
     * E-45 acceptance: every (composer marker -> profile) pair resolves
     * identically to the historic ladder — replayed through detectIn().
     */
    public function testEveryPackageMarkerResolvesToItsProfile(): void
    {
        foreach ($this->packageMarkers() as $marker) {
            foreach ($marker['packages'] as $package) {
                $root = $this->mkproject(['composer.json' => json_encode(['require' => [$package => '^1.0']])]);
                $this->assertSame(
                    $marker['profile'],
                    (new ProjectProfileDetector())->detectIn($root),
                    "marker {$package} resolves to {$marker['profile']}",
                );
            }
        }
    }

    /**
     * E-45: order-sensitive overlap pin for the same-vendor pair the old
     * ladder decided by folklore — doctrine/orm (row 8) must beat
     * doctrine/couchdb-odm (row 26) regardless of require-map order.
     */
    public function testDoctrineOrmBeatsCouchdbOdm(): void
    {
        $root = $this->mkproject(['composer.json' => json_encode([
            'require' => ['doctrine/couchdb-odm' => '^1.0', 'doctrine/orm' => '^2.0'],
        ])]);
        $this->assertSame('db-aware-doctrine', (new ProjectProfileDetector())->detectIn($root));
    }

    /**
     * E-45: the framework FILE_MARKERS table carries the same first-match
     * discipline; artisan (row 1) beats bin/console (row 2), and a marker
     * row still short-circuits every probe below it.
     */
    public function testFileMarkerPrecedenceOrderIsPinned(): void
    {
        $markers = (new \ReflectionClass(ProjectProfileDetector::class))->getConstant('FILE_MARKERS');
        if (!is_array($markers)) {
            $this->fail('FILE_MARKERS must be an array constant');
        }
        $this->assertSame(
            ['laravel', 'symfony', 'drupal', 'wordpress', 'myadmin'],
            array_column($markers, 'profile'),
            'FILE_MARKERS row order is the detection precedence — change it only on purpose',
        );

        $root = $this->mkproject([
            'artisan' => '#!/usr/bin/env php',
            'bin/console' => '#!/usr/bin/env php',
        ]);
        $this->assertSame('laravel', (new ProjectProfileDetector())->detectIn($root));
    }

    /**
     * @return list<array{profile: string, packages: list<string>}>
     */
    private function packageMarkers(): array
    {
        $markers = (new \ReflectionClass(ProjectProfileDetector::class))->getConstant('PACKAGE_MARKERS');
        if (!is_array($markers)) {
            $this->fail('PACKAGE_MARKERS must be an array constant');
        }
        return $markers;
    }

    /** @param array<string,string> $files */
    private function mkproject(array $files): string
    {
        $root = sys_get_temp_dir() . '/phpdup-profile-' . uniqid();
        mkdir($root, 0o775, true);
        foreach ($files as $rel => $contents) {
            $abs = $root . '/' . $rel;
            $dir = dirname($abs);
            if (!is_dir($dir)) {
                mkdir($dir, 0o775, true);
            }
            file_put_contents($abs, $contents);
        }
        $this->cleanup[] = $root;
        return $root;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
