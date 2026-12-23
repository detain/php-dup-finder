<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;

/**
 * Pins the last-resort range guards of Config::__construct (output-056):
 * every [0,1] threshold field must reject out-of-range values AND the
 * non-finite trio (NAN, INF, -INF) that a bare `< / >` comparison lets
 * through — every NaN comparison is false, so an unguarded NaN silently
 * disables its threshold downstream.
 *
 * sh-11 (shell-011) added maxDocumentFrequency: it was the eighth [0,1]
 * float knob whose ctor guard never landed, and its loader-side doors
 * (assertDomain/assertFloat01) now refuse a native NaN upstream.
 */
final class ConfigTest extends TestCase
{
    /**
     * Constructor param => config key named in the guard message.
     */
    private const FLOAT_FIELDS = [
        'similarityThreshold'            => 'similarity_threshold',
        'treeThreshold'                  => 'tree_threshold',
        'optionalBlocksContainment'      => 'optional_blocks_containment',
        'optionalBlocksMinOverlap'       => 'optional_blocks_min_overlap',
        'irThreshold'                    => 'ir_threshold',
        'mlPairThreshold'                => 'ml_pair_threshold',
        'maxHoleCoverage'                => 'max_hole_coverage',
        'maxDocumentFrequency'           => 'max_df',
    ];

    /**
     * @param array<string, float> $extra
     */
    private static function configWith(array $extra): Config
    {
        return new Config(...['paths' => ['src'], 'exclude' => []] + $extra);
    }

    public function testNonFiniteThresholdsAreRejectedWithDescriptiveErrors(): void
    {
        foreach (self::FLOAT_FIELDS as $param => $key) {
            foreach ([NAN, INF, -INF] as $poison) {
                try {
                    self::configWith([$param => $poison]);
                    $this->fail("$key accepted non-finite value " . var_export($poison, true));
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString($key, $e->getMessage());
                    $this->assertStringContainsString('finite', $e->getMessage());
                }
            }
        }
    }

    public function testOutOfRangeFiniteThresholdsAreRejected(): void
    {
        foreach (self::FLOAT_FIELDS as $param => $key) {
            foreach ([-0.1, 1.5] as $poison) {
                try {
                    self::configWith([$param => $poison]);
                    $this->fail("$key accepted out-of-range value " . var_export($poison, true));
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString($key, $e->getMessage());
                }
            }
        }
    }

    public function testBoundaryThresholdsAreAccepted(): void
    {
        foreach (self::FLOAT_FIELDS as $param => $key) {
            foreach ([0.0, 1.0] as $ok) {
                $config = self::configWith([$param => $ok]);
                $this->assertSame($ok, $config->{$param}, "$key must accept boundary $ok");
            }
        }
    }

    public function testDefaultsConstructCleanly(): void
    {
        $config = Config::defaults(['src']);
        $this->assertSame(0.80, $config->similarityThreshold);
        $this->assertSame(1.0, $config->maxHoleCoverage);
    }

    /**
     * The CLI/config-file choke point must surface the refusal at the
     * parsing door itself (sh-11): a native NAN float no longer rides
     * coerceNumerics() untouched — assertDomain's NaN door throws and
     * Command's catch turns that into exit 2. Config's constructor
     * remains the last-resort backstop for direct construction (the
     * guard family pinned above).
     */
    public function testLoaderSurfacesNonFiniteOverrideRejection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('similarity_threshold');
        (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['similarity_threshold' => NAN],
            profileExclude: null,
        );
    }

    public function testLoaderRejectsNonNumericStringBeforeTheBackstop(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('similarity_threshold must be a number');
        (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['similarity_threshold' => 'NAN'],
            profileExclude: null,
        );
    }

    // ── shell-S33 (php-dup-finder-shell-033) — reflection seam retired ───

    /**
     * Constructor-distinct, gate-passing value for EVERY Config ctor param.
     * paths/exclude carry their own (also distinct-per-field) values; the
     * roster belt below pins that this table covers the constructor exactly.
     *
     * @var array<string, mixed>
     */
    private const SENTINEL = [
        'paths' => ['/s33/src'],
        'exclude' => ['**/s33-exclude/**'],
        'minBlockSize' => 7,
        'maxBlockSize' => 401,
        'normalizationMode' => 'strict',
        'similarityThreshold' => 0.55,
        'treeThreshold' => 0.65,
        'minClusterImpact' => 21,
        'maxDocumentFrequency' => 0.02,
        'ngramSize' => 6,
        'fingerprintIdMode' => 'un-numbered',
        'cacheDir' => '.s33-cache',
        'parallelism' => '2',
        'htmlReportDir' => '/s33/html',
        'jsonReportFile' => '/s33/report.json',
        'workers' => 3,
        'incremental' => false,
        'lazyAst' => false,
        'allowedKinds' => ['function', 'fragment'],
        'optionalBlocksEnabled' => false,
        'optionalBlocksContainment' => 0.57,
        'optionalBlocksMinOverlap' => 0.58,
        'optionalBlocksMaxPerCluster' => 4,
        'optionalBlocksMinSegmentLength' => 2,
        'sort' => 'members:desc',
        'tedWeights' => 'semantic',
        'normalizationPlugins' => ['Original\\Plugin'],
        'perDirectoryOverrides' => ['/s33/dir' => ['min_block_size' => 9]],
        'dbAware' => true,
        'trinityCollapse' => true,
        'dbSymbolsMethods' => ['save' => 'db.write'],
        'dbSymbolsFunctions' => ['fetch' => 'db.read'],
        'scorer' => 'ir',
        'irThreshold' => 0.59,
        'mlPairUrl' => 'http://pair.invalid:9090',
        'mlPairThreshold' => 0.6,
        'debugLog' => '/s33/debug.log',
        'lowMemory' => true,
        'failOnImpact' => 11,
        'maxClusters' => 12,
        'baselineFile' => '/s33/baseline.json',
        'baselineOutFile' => '/s33/baseline-out.json',
        'diffBase' => 'HEAD~1',
        'apply' => true,
        // once-S199 d612f93 added applyDir to the ctor; the roster re-synced
        // 2026-12-14 (guard-drift cure) — '/s33/apply' is a clean non-null
        // path, so it differs from the null default and passes the ctor gates.
        'applyDir' => '/s33/apply',
        'candidateBudget' => 1234,
        'candidateMassFilter' => false,
        'scope' => 'single',
        'scoreMode' => 'per-repo',
        'maxTedSize' => 456,
        'windowOversized' => false,
        'honorGitignore' => true,
        'maxHoleCoverage' => 0.61,
        'mlPairAllowPrivate' => true,
        'llmUrl' => 'http://judge.invalid',
        'llmModel' => 's33-model',
        'llmMaxFindings' => 222,
        'llmAllowPrivate' => true,
        'idiomMining' => true,
        'symbolsForced' => true,
        'helperAdoption' => true,
        'callSequence' => true,
        'literalCensus' => true,
        'accepted' => ['PD-S33'],
        'driftVocabulary' => ['predicates' => ['s33_predicate']],
        'history' => true,
        'historyWindowMonths' => 6,
        'corpusRollups' => true,
        'themes' => true,
        'scopeLabels' => true,
        'lshTier' => true,
        'maxFileSize' => 4096,
    ];

    /**
     * @return list<string>
     */
    private static function ctorParamNames(): array
    {
        $params = [];
        foreach ((new \ReflectionClass(Config::class))->getConstructor()?->getParameters() ?? [] as $param) {
            $params[] = $param->getName();
        }
        return $params;
    }

    /**
     * shell-S33 acceptance 2 — the promotion pin. The retired Command-side
     * reflection seam (once-S66) read `$config->{$name}` for every ctor
     * param and TRUSTED each to be a public promoted property; the guard
     * first landed as the once-S66 fix1 r1 L-1 fold (PluginRegistryTest).
     * Config::withNormalizationPlugins() now rebuilds by explicitly naming
     * every param at the constructor, so the same invariant guards the new
     * seam's premise — and stays asserted, never assumed, for any future
     * reflection caller too. One loop; drift fails in CI, not in the field.
     */
    public function testEveryConfigCtorParamIsAPublicPromotedProperty(): void
    {
        $reflection = new \ReflectionClass(Config::class);
        $ctor = $reflection->getConstructor();
        $this->assertNotNull($ctor, 'Config must keep a constructor for the named-copy seam');

        $publicProperties = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $publicProperties[] = $property->getName();
        }

        // once-S189 C1 expectation move (disclosed): cacheDir is the ONE
        // declared-not-promoted surface. The constructor body must assign
        // it AFTER every guard has spoken the user's raw spelling (the
        // 433c2f1 refusal-venue law), and a promoted param is initialized
        // before the body runs — so the materialization
        // (UserPath::toAbsolute) cannot ride promotion. The invariant this
        // belt actually protects — every ctor param lands on a same-named
        // public property for the named-copy door and the reflection
        // family — still holds for cacheDir; it is merely initialized in
        // the body instead of the signature. Re-promoting it would bypass
        // the absolutization and is pinned against HERE.
        foreach ($ctor->getParameters() as $param) {
            if ($param->getName() === 'cacheDir') {
                $this->assertFalse(
                    $param->isPromoted(),
                    'cacheDir is deliberately declared-not-promoted (once-S189 C1 materialization seam) — do not re-promote without preserving the UserPath absolutization',
                );
                $this->assertContains(
                    $param->getName(),
                    $publicProperties,
                    'the declared property must still be public for the reflection-family readers (shell-S33 pin)',
                );
                continue;
            }
            $this->assertTrue(
                $param->isPromoted(),
                "Config ctor param \${$param->getName()} is not constructor-promoted — the named-copy door in Config::withNormalizationPlugins() declares the same field at the same door; a demoted param breaks that contract",
            );
            $this->assertContains(
                $param->getName(),
                $publicProperties,
                "Config ctor param \${$param->getName()} has no same-named public property — Config::withNormalizationPlugins()'s named copy reads it off \$this and every reflection-family reader leans on this invariant (shell-S33 pin)",
            );
        }
    }

    /**
     * Roster belt: SENTINEL covers the constructor exactly — a new ctor
     * param must join the sentinel table (making the completeness belt
     * below actually exercise it), a removed one must leave with it.
     */
    public function testSentinelRosterCoversTheConstructorExactly(): void
    {
        $expected = self::ctorParamNames();
        sort($expected);
        $actual = array_keys(self::SENTINEL);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * Field-completeness belt for Config::withNormalizationPlugins():
     * starting from a config where EVERY field carries a distinctive
     * non-default value, the copy must move exactly one field — the
     * surviving plugin roster — and carry all others verbatim. A ctor
     * param forgotten from the named-copy list resets to its constructor
     * default here and fails this belt (the hazard the roster-free
     * reflection seam could never hit, paid back for its static-analysis
     * blindness).
     */
    public function testWithNormalizationPluginsReplacesOnlyThatField(): void
    {
        $original = new Config(...self::SENTINEL);
        $survivors = ['Survivor\\Plugin'];

        $copy = $original->withNormalizationPlugins($survivors);

        $before = get_object_vars($original);
        $after = get_object_vars($copy);
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertSame($survivors, $after['normalizationPlugins'], 'the named field is the one the door replaces');
        unset($before['normalizationPlugins'], $after['normalizationPlugins']);
        foreach ($before as $name => $value) {
            $this->assertSame(
                $value,
                $after[$name],
                "field '$name' must survive withNormalizationPlugins() verbatim — a ctor param missing from the named-copy list would silently reset to its default in a degraded run",
            );
        }
    }

    /**
     * Vacuity fence: the belt above is only discriminating if every
     * sentinel actually differs from the value a forgotten copy line
     * would produce (the constructor default). paths/exclude are exempt —
     * they are required params, so an omission throws ArgumentCountError
     * instead of resetting silently.
     */
    public function testSentinelValuesActuallyDifferFromConstructorDefaults(): void
    {
        $plain = get_object_vars(new Config(paths: self::SENTINEL['paths'], exclude: self::SENTINEL['exclude']));
        foreach (self::SENTINEL as $name => $value) {
            if ($name === 'paths' || $name === 'exclude') {
                continue;
            }
            $this->assertNotSame(
                $value,
                $plain[$name],
                "sentinel '$name' equals the constructor default — the completeness belt would be blind to a copy line dropped for this field",
            );
        }
    }

    /**
     * The degraded run keeps riding the constructor's own gates: a copy
     * whose replaced roster is well-formed passes, and the source object
     * is untouched (Config is fully readonly — the seam is copy, not mutate).
     */
    public function testWithNormalizationPluginsLeavesTheSourceUntouched(): void
    {
        $original = new Config(...self::SENTINEL);
        $copy = $original->withNormalizationPlugins([]);

        $this->assertSame(['Original\\Plugin'], $original->normalizationPlugins, 'the source roster never mutates');
        $this->assertSame([], $copy->normalizationPlugins);
    }

    // ── E-27 (once-071 / once-171) — numeric ctor integrity ───────────────

    /**
     * Floor gates: every extraction-shape knob boundary shape (negative,
     * zero-where-positive-required) must refuse at construction in the
     * guard-family voice; a hand-built Config used to carry these silently
     * and zero the corpus downstream.
     */
    public function testCtorFloorGatesRefuseBadShapesPerKnob(): void
    {
        $refusals = [
            ['minBlockSize', -5, 'min_block_size must be >= 1'],
            ['minBlockSize', 0, 'min_block_size must be >= 1'],
            ['maxBlockSize', -5, 'max_block_size must be >= 1'],
            ['maxBlockSize', 0, 'max_block_size must be >= 1'],
            ['ngramSize', -1, 'ngram_size must be >= 2'],
            ['ngramSize', 0, 'ngram_size must be >= 2'],
            ['ngramSize', 1, 'ngram_size must be >= 2'],
            ['minClusterImpact', -1, 'min_cluster_impact must be >= 0'],
        ];
        foreach ($refusals as [$param, $poison, $stem]) {
            try {
                self::configWith([$param => $poison]);
                $this->fail("$param accepted " . var_export($poison, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($stem, $e->getMessage());
            }
        }
    }

    /**
     * The at-limit shape of each floor passes — the gates refuse typos,
     * not documented postures (impact 0 = "report every cluster",
     * ngram 2, and a degenerate-but-consistent 1..1 window).
     */
    public function testCtorFloorGatesAcceptEveryAtLimitShape(): void
    {
        $config = self::configWith([
            'minBlockSize'     => 1,
            'maxBlockSize'     => 1,
            'ngramSize'        => 2,
            'minClusterImpact' => 0,
        ]);
        $this->assertSame(1, $config->minBlockSize);
        $this->assertSame(1, $config->maxBlockSize);
        $this->assertSame(2, $config->ngramSize);
        $this->assertSame(0, $config->minClusterImpact);
    }

    /**
     * The root pair gate: 50 > 10 survives each single-knob floor, so the
     * window itself is the misconfiguration — and it admits no block at
     * all. Same stem as the ConfigLoader same-file door.
     */
    public function testCtorRefusesImpossibleRootWindow(): void
    {
        try {
            self::configWith(['minBlockSize' => 50, 'maxBlockSize' => 10]);
            $this->fail('root window 50 > 10 was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('min_block_size must be <= max_block_size', $e->getMessage());
            $this->assertStringContainsString('got 50 > 10', $e->getMessage());
        }
    }

    /**
     * The layered door (once-171): root min 50 under one .phpdup.json
     * ceiling of 10 — both layers are individually legal, the COMPOSED
     * window kills every block extraction under the subtree. The census
     * must speak at root construction (exit-2 venue), never launder into
     * a per-file worker row.
     */
    public function testCtorRefusesLayeredImpossibleWindowAtRootConstruction(): void
    {
        try {
            self::configWith([
                'minBlockSize'          => 50,
                'perDirectoryOverrides' => ['/sub' => ['max_block_size' => 10]],
            ]);
            $this->fail('composed layered window 50 > 10 was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('min_block_size must be <= max_block_size', $e->getMessage());
            $this->assertStringContainsString('in the override chain for /sub', $e->getMessage());
            $this->assertStringContainsString('composed 50 > 10', $e->getMessage());
        }
    }

    /**
     * Chain-direction pin: the fold is deeper-wins, so a deep re-widening
     * under a shallow ceiling constructs cleanly while a deep floor that
     * crosses that ceiling refuses — naming the DEEPEST probed dir whose
     * own chain is dead.
     */
    public function testCensusFoldsDeepestWinsAcrossNestedChains(): void
    {
        $ok = self::configWith([
            'minBlockSize'          => 8,
            'perDirectoryOverrides' => [
                '/a'   => ['max_block_size' => 20],
                '/a/b' => ['min_block_size' => 15],
            ],
        ]);
        $this->assertSame(8, $ok->minBlockSize, 'the root scalars stay untouched by the map');

        try {
            self::configWith([
                'minBlockSize'          => 8,
                'perDirectoryOverrides' => [
                    '/a'   => ['max_block_size' => 20],
                    '/a/b' => ['min_block_size' => 30],
                ],
            ]);
            $this->fail('layered window min 30 > max 20 was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('in the override chain for /a/b', $e->getMessage());
            $this->assertStringContainsString('composed 30 > 20', $e->getMessage());
        }
    }

    /**
     * False-positive regression for the census design: sibling one-side
     * narrowings (/a ceilings at 20, /b floors at 40) are legal — no file
     * is under both. That only stays true because withOverrides() hands
     * the derived config a TERMINAL (empty) map: re-threading the root
     * map would let a second derivation fold /b's floor onto /a's
     * already-merged ceiling and mint an impossible window no real file
     * ever sees. The pin also proves derived scalars and the no-op
     * re-derivation.
     */
    public function testDerivedConfigsAreTerminalAndSiblingNarrowingNeverReCensuses(): void
    {
        $root = self::configWith([
            'minBlockSize'          => 8,
            'maxBlockSize'          => 800,
            'perDirectoryOverrides' => [
                '/a' => ['max_block_size' => 20],
                '/b' => ['min_block_size' => 40],
            ],
        ]);
        $this->assertCount(2, $root->perDirectoryOverrides, 'the root keeps the full map');

        $derivedA = $root->effectiveFor('/a/file.php');
        $this->assertSame(8, $derivedA->minBlockSize);
        $this->assertSame(20, $derivedA->maxBlockSize);
        $this->assertSame([], $derivedA->perDirectoryOverrides, 'E-27: a derived config is terminal for the layered map');

        // Double derivation is the correct no-op, not a bogus re-merge:
        // /b's floor must NOT collide with /a's already-materialized
        // ceiling (40 > 20 would refuse — or break append-keys — for a
        // window no file can observe).
        $this->assertSame($derivedA, $derivedA->effectiveFor('/b/file.php'));
    }
}
