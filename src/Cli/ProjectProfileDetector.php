<?php
declare(strict_types=1);

namespace Phpdup\Cli;

/**
 * Sniffs a scan path for framework / CMS markers and picks a
 * matching profile name.
 *
 * Detection order favours specificity: framework-specific markers
 * (artisan, bin/console, web/core/lib/Drupal.php, wp-config.php)
 * win over a generic composer.json. The db-aware-* composer-package
 * markers sit between the two, and within that group the more
 * specific package wins (laravel/framework before
 * illuminate/database, detain/myadmin before detain/db_abstraction).
 * Returns 'generic' as the fallback so callers can always rely on a
 * non-null profile name.
 *
 * E-45 (once-158): that precedence is no longer if-ladder folklore — it IS
 * the order of the FILE_MARKERS and PACKAGE_MARKERS const tables (first
 * match wins, list order preserved verbatim from the historic ladder).
 * ProjectProfileDetectorTest pins both row orders, replays every
 * (composer marker -> profile) pair, and pins the order-sensitive
 * overlaps, so a silent reshuffle reddens the belt instead of the corpus.
 *
 * The root composer.json is read and decoded AT MOST ONCE per detectIn()
 * call (shell-S41): every db-aware probe is a flip-lookup into that
 * prepared require-key set, never a re-read of the file.
 */
final class ProjectProfileDetector
{
    /** @var list<string> */
    private const KNOWN_PROFILES = [
        'laravel',
        'symfony',
        'drupal',
        'wordpress',
        'myadmin',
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
        'generic',
    ];

    /**
     * Framework/CMS file markers checked BEFORE any composer.json read.
     * First-match precedence is the list order itself; rows probe `files`
     * with is_file() and `dirs` with is_dir(), an empty list never matching.
     *
     * @var list<array{profile: string, files: list<string>, dirs: list<string>}>
     */
    private const FILE_MARKERS = [
        ['profile' => 'laravel', 'files' => ['artisan', 'app/Http/Kernel.php', 'config/app.php'], 'dirs' => []],
        ['profile' => 'symfony', 'files' => ['bin/console', 'src/Kernel.php', 'config/services.yaml'], 'dirs' => []],
        ['profile' => 'drupal', 'files' => ['core/lib/Drupal.php', 'web/core/lib/Drupal.php'], 'dirs' => []],
        ['profile' => 'wordpress', 'files' => ['wp-config.php', 'wp-config-sample.php', 'wp-includes/version.php'], 'dirs' => []],
        ['profile' => 'myadmin', 'files' => [], 'dirs' => ['include/Orm', 'vendor/detain/db_abstraction']],
    ];

    /**
     * Composer-package markers — the db-aware roster. One row per profile;
     * a row matches when ANY of its `packages` is a require/require-dev key,
     * tested in listed order. First-match precedence is the table order,
     * preserved verbatim from the historic 29-arm if-ladder (laravel/framework
     * before illuminate/database, detain/myadmin before detain/db_abstraction,
     * doctrine/orm before doctrine/couchdb-odm). The row order is pinned by
     * ProjectProfileDetectorTest::testPackageMarkerPrecedenceOrderIsPinned.
     *
     * @var list<array{profile: string, packages: non-empty-list<string>}>
     */
    private const PACKAGE_MARKERS = [
        ['profile' => 'db-aware-laravel', 'packages' => ['laravel/framework']],
        ['profile' => 'db-aware-illuminate', 'packages' => ['illuminate/database']],
        ['profile' => 'db-aware-aura', 'packages' => ['aura/sql']],
        ['profile' => 'db-aware-atlas', 'packages' => ['atlasphp/atlas-pdo']],
        ['profile' => 'db-aware-easydb', 'packages' => ['josh/aspantier-easy-db']],
        ['profile' => 'db-aware-dibi', 'packages' => ['dibi/dibi']],
        ['profile' => 'db-aware-pixie', 'packages' => ['usmanhalalit/pixie']],
        ['profile' => 'db-aware-doctrine', 'packages' => ['doctrine/orm', 'doctrine/doctrine-bundle']],
        ['profile' => 'db-aware-cycle', 'packages' => ['cycle/orm']],
        ['profile' => 'db-aware-propel', 'packages' => ['propel/propel', 'propelorm/propel']],
        ['profile' => 'db-aware-redbean', 'packages' => ['gabordemooij/redbean']],
        ['profile' => 'db-aware-cake', 'packages' => ['cakephp/orm']],
        ['profile' => 'db-aware-codeigniter', 'packages' => ['codeigniter4/framework']],
        ['profile' => 'db-aware-laminas', 'packages' => ['laminas/laminas-db', 'zendframework/zend-db']],
        ['profile' => 'db-aware-yii', 'packages' => ['yiisoft/yii2', 'yiisoft/db']],
        ['profile' => 'db-aware-myadmin-orm', 'packages' => ['detain/myadmin']],
        ['profile' => 'db-aware-myadmin', 'packages' => ['detain/db_abstraction']],
        ['profile' => 'db-aware-medoo', 'packages' => ['catfan/medoo']],
        ['profile' => 'db-aware-phpactiverecord', 'packages' => ['php-activerecord/php-activerecord']],
        ['profile' => 'db-aware-thinkorm', 'packages' => ['topthink/think-orm']],
        ['profile' => 'db-aware-redis', 'packages' => ['predis/predis', 'colinmollenhour/credis', 'phpredis/phpredis']],
        ['profile' => 'db-aware-mongodb', 'packages' => ['mongodb/mongodb']],
        ['profile' => 'db-aware-elasticsearch', 'packages' => ['elasticsearch/elasticsearch']],
        ['profile' => 'db-aware-neo4j', 'packages' => ['laudis/neo4j-php-client']],
        ['profile' => 'db-aware-influxdb', 'packages' => ['influxdata/influxdb-client-php']],
        ['profile' => 'db-aware-couchdb', 'packages' => ['doctrine/couchdb-odm']],
        ['profile' => 'db-aware-couchbase', 'packages' => ['couchbase/couchbase']],
        ['profile' => 'db-aware-idiorm', 'packages' => ['j4mie/idiorm', 'paris/paris']],
        ['profile' => 'db-aware-phalcon', 'packages' => ['phalcon/cphalcon']],
    ];

    /**
     * @param ComposerJsonReader $composerReader filesystem seam (shell-S41): injected in tests to
     *                                            count real composer.json reads; the default
     *                                            performs plain filesystem reads (zero behaviour change).
     */
    public function __construct(
        private readonly ComposerJsonReader $composerReader = new ComposerJsonReader(),
    ) {
    }

    /**
     * @param list<string> $paths
     */
    public function detect(array $paths): string
    {
        foreach ($paths as $root) {
            $real = realpath($root);
            if ($real === false || !is_dir($real)) {
                continue;
            }
            $hit = $this->detectIn($real);
            if ($hit !== null) {
                return $hit;
            }
        }
        return 'generic';
    }

    public function detectIn(string $root): ?string
    {
        foreach (self::FILE_MARKERS as $marker) {
            if ($this->any($root, $marker['files']) || $this->dirExists($root, $marker['dirs'])) {
                return $marker['profile'];
            }
        }
        // shell-S41: read+decode the root's composer.json AT MOST ONCE per call;
        // every db-aware probe below is a flip-lookup into this prepared set.
        $composerKeys = self::requireKeys($this->composerReader->read($root));
        foreach (self::PACKAGE_MARKERS as $marker) {
            foreach ($marker['packages'] as $package) {
                if (self::hasPackage($composerKeys, $package)) {
                    return $marker['profile'];
                }
            }
        }
        if ($this->any($root, ['composer.json'])) {
            return 'generic';
        }
        return null;
    }

    /** @param list<string> $relPaths */
    private function any(string $root, array $relPaths): bool
    {
        foreach ($relPaths as $rel) {
            if (is_file($root . DIRECTORY_SEPARATOR . $rel)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $relPaths */
    private function dirExists(string $root, array $relPaths): bool
    {
        foreach ($relPaths as $rel) {
            if (is_dir($root . DIRECTORY_SEPARATOR . $rel)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Flip-lookup probe against the per-call prepared require-key set.
     *
     * @param array<string, true> $composerKeys
     */
    private static function hasPackage(array $composerKeys, string $package): bool
    {
        return isset($composerKeys[$package]);
    }

    /**
     * Decode composer.json bytes into the union of the require and
     * require-dev package keys. An absent/unreadable file, an undecodable
     * body, and a non-array require section all answer with keys that match
     * nothing — the exact per-candidate "no match" semantics the pre-shell-S41
     * hasComposerPackage() showed on every one of its 36 call sites.
     *
     * @return array<string, true>
     */
    private static function requireKeys(?string $content): array
    {
        if ($content === null) {
            return [];
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return [];
        }
        $keys = [];
        foreach (['require', 'require-dev'] as $section) {
            $declared = $data[$section] ?? [];
            if (!is_array($declared)) {
                continue;
            }
            foreach (array_keys($declared) as $name) {
                if (is_string($name)) {
                    $keys[$name] = true;
                }
            }
        }
        return $keys;
    }

    /** @return list<string> */
    public static function knownProfiles(): array
    {
        return self::KNOWN_PROFILES;
    }
}
