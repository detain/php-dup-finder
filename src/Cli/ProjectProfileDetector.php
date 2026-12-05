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
        if ($this->any($root, ['artisan', 'app/Http/Kernel.php', 'config/app.php'])) {
            return 'laravel';
        }
        if ($this->any($root, ['bin/console', 'src/Kernel.php', 'config/services.yaml'])) {
            return 'symfony';
        }
        if ($this->any($root, ['core/lib/Drupal.php', 'web/core/lib/Drupal.php'])) {
            return 'drupal';
        }
        if ($this->any($root, ['wp-config.php', 'wp-config-sample.php', 'wp-includes/version.php'])) {
            return 'wordpress';
        }
        if ($this->dirExists($root, ['include/Orm', 'vendor/detain/db_abstraction'])) {
            return 'myadmin';
        }
        // shell-S41: read+decode the root's composer.json AT MOST ONCE per call;
        // every db-aware probe below is a flip-lookup into this prepared set.
        $composerKeys = self::requireKeys($this->composerReader->read($root));
        if (self::hasPackage($composerKeys, 'laravel/framework')) {
            return 'db-aware-laravel';
        }
        if (self::hasPackage($composerKeys, 'illuminate/database')) {
            return 'db-aware-illuminate';
        }
        if (self::hasPackage($composerKeys, 'aura/sql')) {
            return 'db-aware-aura';
        }
        if (self::hasPackage($composerKeys, 'atlasphp/atlas-pdo')) {
            return 'db-aware-atlas';
        }
        if (self::hasPackage($composerKeys, 'josh/aspantier-easy-db')) {
            return 'db-aware-easydb';
        }
        if (self::hasPackage($composerKeys, 'dibi/dibi')) {
            return 'db-aware-dibi';
        }
        if (self::hasPackage($composerKeys, 'usmanhalalit/pixie')) {
            return 'db-aware-pixie';
        }
        if (self::hasPackage($composerKeys, 'doctrine/orm') || self::hasPackage($composerKeys, 'doctrine/doctrine-bundle')) {
            return 'db-aware-doctrine';
        }
        if (self::hasPackage($composerKeys, 'cycle/orm')) {
            return 'db-aware-cycle';
        }
        if (self::hasPackage($composerKeys, 'propel/propel') || self::hasPackage($composerKeys, 'propelorm/propel')) {
            return 'db-aware-propel';
        }
        if (self::hasPackage($composerKeys, 'gabordemooij/redbean')) {
            return 'db-aware-redbean';
        }
        if (self::hasPackage($composerKeys, 'cakephp/orm')) {
            return 'db-aware-cake';
        }
        if (self::hasPackage($composerKeys, 'codeigniter4/framework')) {
            return 'db-aware-codeigniter';
        }
        if (self::hasPackage($composerKeys, 'laminas/laminas-db') || self::hasPackage($composerKeys, 'zendframework/zend-db')) {
            return 'db-aware-laminas';
        }
        if (self::hasPackage($composerKeys, 'yiisoft/yii2') || self::hasPackage($composerKeys, 'yiisoft/db')) {
            return 'db-aware-yii';
        }
        if (self::hasPackage($composerKeys, 'detain/myadmin')) {
            return 'db-aware-myadmin-orm';
        }
        if (self::hasPackage($composerKeys, 'detain/db_abstraction')) {
            return 'db-aware-myadmin';
        }
        if (self::hasPackage($composerKeys, 'catfan/medoo')) {
            return 'db-aware-medoo';
        }
        if (self::hasPackage($composerKeys, 'php-activerecord/php-activerecord')) {
            return 'db-aware-phpactiverecord';
        }
        if (self::hasPackage($composerKeys, 'topthink/think-orm')) {
            return 'db-aware-thinkorm';
        }
        if (self::hasPackage($composerKeys, 'predis/predis') || self::hasPackage($composerKeys, 'colinmollenhour/credis') || self::hasPackage($composerKeys, 'phpredis/phpredis')) {
            return 'db-aware-redis';
        }
        if (self::hasPackage($composerKeys, 'mongodb/mongodb')) {
            return 'db-aware-mongodb';
        }
        if (self::hasPackage($composerKeys, 'elasticsearch/elasticsearch')) {
            return 'db-aware-elasticsearch';
        }
        if (self::hasPackage($composerKeys, 'laudis/neo4j-php-client')) {
            return 'db-aware-neo4j';
        }
        if (self::hasPackage($composerKeys, 'influxdata/influxdb-client-php')) {
            return 'db-aware-influxdb';
        }
        if (self::hasPackage($composerKeys, 'doctrine/couchdb-odm')) {
            return 'db-aware-couchdb';
        }
        if (self::hasPackage($composerKeys, 'couchbase/couchbase')) {
            return 'db-aware-couchbase';
        }
        if (self::hasPackage($composerKeys, 'j4mie/idiorm') || self::hasPackage($composerKeys, 'paris/paris')) {
            return 'db-aware-idiorm';
        }
        if (self::hasPackage($composerKeys, 'phalcon/cphalcon')) {
            return 'db-aware-phalcon';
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
