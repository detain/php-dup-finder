<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Fingerprint\FingerprintIdMode;
use Phpdup\Git\GitCli;
use Phpdup\Parsing\AstCache;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Persistence\IndexStore;

/**
 * Item 1.1 (§5a) — the fingerprint_id_mode knob contract:
 * enumerated values, root-only admission, legacy default, and the
 * per-directory refusal that keeps bag species from mixing inside one
 * candidate index / warm cache. No CLI flag in v1.
 */
final class FingerprintIdModeConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }
        $this->tmpDirs = [];
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-fpm-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    public function testDefaultIsNumbered(): void
    {
        $config = (new ConfigLoader())->load([$this->tmpDir()], null);
        $this->assertSame('numbered', $config->fingerprintIdMode);
        $this->assertFalse($config->fingerprintIdsUnnumbered());
    }

    public function testConfigFileCarriesUnnumbered(): void
    {
        $dir = $this->tmpDir();
        $file = $dir . '/phpdup.json';
        file_put_contents($file, json_encode(['fingerprint_id_mode' => 'un-numbered']));
        $config = (new ConfigLoader())->load([$dir], $file);
        $this->assertSame('un-numbered', $config->fingerprintIdMode);
        $this->assertTrue($config->fingerprintIdsUnnumbered());
    }

    public function testProgrammaticOverridesCarryMode(): void
    {
        $config = (new ConfigLoader())->load([$this->tmpDir()], null, ['fingerprint_id_mode' => 'un-numbered']);
        $this->assertSame('un-numbered', $config->fingerprintIdMode);
    }

    public function testBogusModeRefusedAtValidation(): void
    {
        $dir = $this->tmpDir();
        $file = $dir . '/phpdup.json';
        file_put_contents($file, json_encode(['fingerprint_id_mode' => 'off']));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fingerprint_id_mode');
        (new ConfigLoader())->load([$dir], $file);
    }

    public function testRealnamesNotAdmittedYet(): void
    {
        // 1.1-follow-up mode: admitting 'realnames' before the
        // Normalizer-side work would alias it to un-numbered semantics.
        $this->expectException(\RuntimeException::class);
        (new ConfigLoader())->validate(['fingerprint_id_mode' => 'realnames']);
    }

    public function testConfigConstructorFailFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(paths: ['/x'], exclude: [], fingerprintIdMode: 'Numbered');
    }

    public function testPerDirectoryKeyRefusedLoudly(): void
    {
        $root = $this->tmpDir();
        $sub = $root . '/pkg';
        mkdir($sub);
        file_put_contents($root . '/root.php', "<?php function rootfn(\$a) { \$a->go(); }\n");
        // Valid per schema (same validator) but NOT a per-directory key —
        // discovery must refuse, never silently drop.
        file_put_contents($sub . '/.phpdup.json', json_encode(['fingerprint_id_mode' => 'un-numbered']));

        try {
            (new ConfigLoader())->load([$root], null);
            $this->fail('per-directory fingerprint_id_mode must throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('root', $e->getMessage());
            $this->assertStringContainsString('.phpdup.json', $e->getMessage());
        }
    }

    public function testWithOverridesPreservesRootMode(): void
    {
        // A per-dir payload WITHOUT the key must not wipe the root mode
        // (Config::withOverrides copies it — the silent-reset trap).
        $root = new Config(paths: ['/x'], exclude: [], fingerprintIdMode: 'un-numbered');
        $effective = $root->withOverrides(['min_block_size' => 12]);
        $this->assertSame('un-numbered', $effective->fingerprintIdMode);
    }

    public function testBeltExcludesTheKey(): void
    {
        // shapeOverrides() must never admit fingerprint_id_mode — the
        // refusal above is the enforcement; belt set stays unchanged.
        $loader = new ConfigLoader();
        $ref = new \ReflectionMethod(ConfigLoader::class, 'shapeOverrides');
        $out = $ref->invoke($loader, ['fingerprint_id_mode' => 'un-numbered', 'min_block_size' => 9]);
        $this->assertArrayNotHasKey('fingerprint_id_mode', $out);
        $this->assertArrayHasKey('min_block_size', $out);
    }

    // ------------------------------------------------------------------
    // engine-S34b — the cache-identity roster (half B). Distinct axis
    // from the knob above: `fingerprint_id_mode` selects how stamps are
    // spelled WITHIN a fingerprint; FingerprintIdMode::CACHE_IDENTITY
    // names WHICH fingerprint generation persisted caches belong to.
    // ------------------------------------------------------------------

    public function testCacheIdentityTokenIsRostered(): void
    {
        // The literal is the roster: a regeneration of this assertion's
        // expected value IS the cache-invalidation event and must arrive
        // with a golden-disclosure + store-bump trail, never quietly.
        $this->assertSame('cachekey-v1-framing-nul', FingerprintIdMode::CACHE_IDENTITY);
        // Grammar of the token: roster-<gen>-<era words>, so future
        // bumps stay greppable and era-nameable the floatbytes /
        // namesentinel way.
        $this->assertMatchesRegularExpression(
            '/^cachekey-v\d+-[a-z0-9-]+$/',
            FingerprintIdMode::CACHE_IDENTITY
        );
    }

    public function testRootTokenFileMirrorsTheConstantByteExactly(): void
    {
        $file = dirname(__DIR__, 3) . '/' . FingerprintIdMode::ROOT_TOKEN_FILE;
        $this->assertFileExists($file, 'the root roster file is part of the cache-identity contract');
        $this->assertSame(
            FingerprintIdMode::rootTokenBytes(),
            (string) file_get_contents($file),
            'root token file must be the identity + one LF — no CRLF drift, no comment lines'
        );
    }

    public function testRosterDocblockCarriesTheNulFramingEraLineage(): void
    {
        // Rider (4) of the S34a fix round, kept as a test: the era
        // comment names the \x00 widening on the same line-of-succession
        // style as the store comments (floatbytes → namesentinel →
        // framing → framing-nul), because a blob written before fix1
        // serves stale structural hashes for every control-byte
        // literal and NO golden diff will ever reveal it.
        $doc = (string) (new \ReflectionClass(FingerprintIdMode::class))->getDocComment();
        foreach (['floatbytes', 'namesentinel', 'framing-nul', 'NUL', 'a674d90', 'e18d52e', '0/71'] as $needle) {
            $this->assertStringContainsString(
                $needle,
                $doc,
                "roster era lineage lost its '$needle' word"
            );
        }
    }

    public function testRosterTokenIsDistinctFromEveryPreFramingStoreToken(): void
    {
        // Collision belt: the roster must never accidentally equal a
        // store's own (possibly already-stale) version literal — stores
        // fold the roster INTO their prefix, they do not become it.
        $stores = [
            'IndexStore'  => (new \ReflectionClassConstant(IndexStore::class, 'PARSER_VERSION'))->getValue(),
            'ClusterCache' => (new \ReflectionClassConstant(ClusterCache::class, 'PARSER_VERSION'))->getValue(),
            'AstCache'    => (new \ReflectionClassConstant(AstCache::class, 'VERSION'))->getValue(),
        ];
        foreach ($stores as $name => $token) {
            $this->assertIsString($token);
            $this->assertNotSame(
                FingerprintIdMode::CACHE_IDENTITY,
                $token,
                "$name token collided with the roster — the bump is not wired by aliasing"
            );
        }
        // And the knob axis stays separable from the roster axis:
        $this->assertNotContains(FingerprintIdMode::CACHE_IDENTITY, Config::FINGERPRINT_ID_MODES);
    }

    // ------------------------------------------------------------------
    // engine-S34b fix-round-1 (r1 F-1) — the era-fold tripwire. The
    // α-law promises every future bump of a fingerprint-era store's
    // version constant folds in the roster era word (once-S64 /
    // shell-S39 riders: 'parser-v7-framing-nul' /
    // 'cluster-cache-v5-framing-nul'). While CACHE_IDENTITY has zero
    // read-side consumption in src/ and the collision belt above is
    // inequality-only, that promise was prose-only; these pins make a
    // forgotten fold RED. Store files are NOT this lane's locks — the
    // live constants are read through reflection, never edited.
    // ------------------------------------------------------------------

    /**
     * Historical pre-fold anchor: the stamps the two fingerprint-era
     * stores carry while the riders are pending. This is the
     * antecedent of the fold law below and stays frozen even after a
     * rider lands — which is exactly what keeps the law live past the
     * landing (the inventory test is the part that re-pins).
     *
     * @var array<string, string>
     */
    private const PRE_FOLD_STORE_TOKENS = [
        'IndexStore'   => 'parser-v6-namesentinel',
        'ClusterCache' => 'cluster-cache-v4',
    ];

    private function storeToken(string $class, string $const): string
    {
        $value = (new \ReflectionClassConstant($class, $const))->getValue();
        if (!is_string($value)) {
            $this->fail($class . '::$' . $const . ' must be a string version stamp');
        }
        return $value;
    }

    /** Era words of the current roster token: cachekey-v<gen>-<era>. */
    private function currentRosterEra(): string
    {
        $matched = preg_match(
            '/^cachekey-v\d+-(?<era>[a-z0-9-]+)$/',
            FingerprintIdMode::CACHE_IDENTITY,
            $m
        );
        if ($matched !== 1) {
            $this->fail('CACHE_IDENTITY no longer spells cachekey-v<gen>-<era words>');
        }
        return $m['era'];
    }

    public function testStoreBumpsMustFoldTheRosterEra(): void
    {
        // Leg (ii) — the conditional law, live from the first deviation
        // onwards: a store token that has left its pre-fold stamp rides
        // this roster's fingerprint generation, so it must END WITH the
        // current roster era word ("stores fold the roster INTO their
        // own prefixed version strings", FingerprintIdMode docblock).
        // Vacuous today — leg (iii) below carries the load — and the
        // tripwire the moment a rider bumps without folding, while the
        // goldens stay byte-frozen and reveal nothing.
        $era = $this->currentRosterEra();
        $this->assertNotSame('', $era);
        $live = [
            'IndexStore'   => $this->storeToken(IndexStore::class, 'PARSER_VERSION'),
            'ClusterCache' => $this->storeToken(ClusterCache::class, 'PARSER_VERSION'),
        ];
        foreach ($live as $name => $token) {
            if ($token === self::PRE_FOLD_STORE_TOKENS[$name]) {
                continue; // still pre-fold: obligation dormant by design
            }
            $this->assertStringEndsWith(
                $era,
                $token,
                "$name left its pre-fold stamp but does not fold the roster era '$era'"
                . " — the store→roster era fold is missing; a stale-era blob would"
                . " serve pre-framing hashes and no golden diff will ever reveal it"
            );
        }
    }

    public function testStoreInventoryStillCarriesPreFoldStamps(): void
    {
        // Leg (iii) — the current-state inventory, non-vacuous partner
        // of the law above. The ClusterCache rider HAS landed: the
        // output-S30 M1 pairs-semantics bump folded the era, and the
        // sh-09 (shell-009) lean-member-rows epoch, re-bumped at fix round 1 to
        // 'cluster-cache-v7-lean-rows-lineage-framing-nul', folding the same
        // roster era (the deliberate re-pin this docblock always
        // commanded at the landing); IndexStore folded at the sh-27
        // (shell-029) per-file-frame epoch, 'parser-v7-per-file-frames-
        // framing-nul' — the rider this inventory waited for. A further
        // un-noticed move of either flips this RED immediately: re-pin
        // this expectation deliberately, and let
        // testStoreBumpsMustFoldTheRosterEra()
        // hold the folded era honest through each landing
        // (PRE_FOLD_STORE_TOKENS is the frozen anchor — do not touch it
        // here).
        $this->assertSame(
            'parser-v7-per-file-frames-framing-nul',
            $this->storeToken(IndexStore::class, 'PARSER_VERSION'),
            'IndexStore::PARSER_VERSION moved again — the sh-27 per-file-frame epoch is gone;'
            . ' re-pin this inventory and keep the fold law green'
        );
        $this->assertSame(
            'cluster-cache-v7-lean-rows-lineage-framing-nul',
            $this->storeToken(ClusterCache::class, 'PARSER_VERSION'),
            'ClusterCache::PARSER_VERSION moved again — the sh-09-r1 v7 lean-rows-lineage epoch is gone;'
            . ' re-pin this inventory and keep the fold law green'
        );
    }

    // ------------------------------------------------------------------
    // once-S95 (once-207) — one truthful statement in BOTH files, and the
    // shipping arm it depends on proven, not asserted. The .gitattributes
    // keep-note for the root token file used to claim it was "read at
    // RUNTIME by the persistence layer"; the truth (this class's docblock)
    // is the opposite: the runtime folds the compiled CACHE_IDENTITY and
    // never opens the file. Both texts now carry that one truth — and the
    // contract it states is pinned below: an archive round trip of HEAD
    // must CARRY the roster with the exact bytes rootTokenBytes() folds
    // (no silent default-fallback misclassification either way: an
    // export-ignored file and a drifted archive byte fail separately),
    // while the src/ side stays provably reader-free.
    // ------------------------------------------------------------------

    public function testRootTokenFileShipsInGitArchiveByteExactly(): void
    {
        $root = dirname(__DIR__, 3);
        if (!is_dir($root . '/.git')) {
            $this->markTestSkipped('archive round trip needs a git checkout');
        }
        [, $gitErr, $gitCode] = GitCli::run(['git', '--version']);
        if ($gitCode !== 0) {
            $this->markTestSkipped('git binary unavailable: ' . $gitErr);
        }

        $dir = $this->tmpDir();
        $tar = $dir . '/export.tar';
        [, $err, $code] = GitCli::run(['git', '-C', $root, 'archive', '-o', $tar, 'HEAD']);
        if ($code !== 0) {
            $this->fail('git archive HEAD failed (' . $code . '): ' . $err);
        }

        $extract = $dir . '/export';
        mkdir($extract);
        (new \PharData($tar))->extractTo($extract, null, true);

        $shipped = $extract . '/' . FingerprintIdMode::ROOT_TOKEN_FILE;
        $this->assertFileExists(
            $shipped,
            'the root token file left the export — .gitattributes gained an export-ignore'
            . ' rule while the roster law says it ships; downstream readers would fall back'
            . ' to a default generation and misclassify persisted blobs silently'
        );
        $this->assertSame(
            FingerprintIdMode::rootTokenBytes(),
            (string) file_get_contents($shipped),
            'the archived roster bytes drifted from what CACHE_IDENTITY folds — the ship'
            . ' and the compiled identity would name different generations (no CRLF smudge'
            . ' and no silent re-generation allowed)'
        );

        // Non-vacuity of the arm above: export-ignore must be LIVE in
        // this very archive, or "it ships" would measure nothing. The
        // dev-only trees are absent and the runtime surface is present.
        $this->assertFileDoesNotExist($extract . '/tests', 'export-ignore is not biting — the ship-proof is vacuous');
        $this->assertFileDoesNotExist($extract . '/bench', 'export-ignore is not biting — the ship-proof is vacuous');
        $this->assertFileExists($extract . '/composer.json', 'sanity: the runtime surface ships too');
    }

    public function testNoSrcPathReadsTheRootTokenFileAtRuntime(): void
    {
        // Census belt for the one truth: NOT read at runtime stays true
        // only while no executing src/ path opens the roster. Comment-
        // stripped token census (S51 grep-ban grammar): the constant NAME
        // and the file LITERAL may be mentioned in docblocks, but must
        // not appear in code outside the roster's own definition file.
        // If a runtime read is ever deliberate, re-derive the truth and
        // restate BOTH files (.gitattributes and the ROOT_TOKEN_FILE
        // docblock) together — then re-cut this pin; never let the docs
        // and a new reader diverge the way once-207 found them.
        $home = realpath(dirname(__DIR__, 3) . '/src/Fingerprint/FingerprintIdMode.php');
        $this->assertIsString($home);

        $readers = [];
        $tree = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($tree as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            if ($file->getRealPath() === $home) {
                continue; // the definition itself: const + rootTokenBytes()
            }
            $executing = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token)) {
                    if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    $executing .= $token[1];
                } else {
                    $executing .= $token;
                }
            }
            if (str_contains($executing, 'ROOT_TOKEN_FILE') || str_contains($executing, '.phpdup-cache-key.version')) {
                $readers[] = $file->getPathname();
            }
        }

        $this->assertSame(
            [],
            $readers,
            'src/ gained a runtime reader of the root token file (' . implode(', ', $readers) . ')'
            . ' — the "NOT read at runtime" truth in .gitattributes and the'
            . ' ROOT_TOKEN_FILE docblock is now false: restate both together'
        );
    }
}
