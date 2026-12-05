<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use Phpdup\Ml\LlmClient;
use Phpdup\Ml\LlmPackCache;
use Phpdup\Parsing\AstCache;
use PHPUnit\Framework\TestCase;

/**
 * Item 8.2 — the judgment cache is the letter's "cache by evidence-pack
 * hash so reruns only pay for changed findings" clause. Keys bind
 * host + model + prompt version + pack content; entries hold verdicts
 * only (never pack/source bytes, never a token).
 *
 * engine-S09 (engine-009) adds the READ posture: the store's key is
 * attacker-computable and the dir normally sits inside the scanned
 * tree, so a hit is only a candidate — gate, size admission, depth
 * fence and key whitelist each turn a poisoned entry back into a cold
 * miss (the endpoint is re-queried; a wrong judgment is never replayed).
 */
final class LlmPackCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = (string) sys_get_temp_dir() . '/phpdup-llmcache-' . uniqid('', true);
        // The engine-006 gate is process-wide static (AstCacheTest/
        // TokenCacheTest isolation pattern): every test starts disarmed.
        AstCache::refuseInRootCacheReads(false);
    }

    protected function tearDown(): void
    {
        AstCache::refuseInRootCacheReads(false);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testPackKeyIsContentAddressedAndStable(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $pack  = ['finding_id' => 'Fabc', 'rank' => 1, 'members' => [['class' => 'A']]];

        $this->assertSame($cache->packKey($pack), $cache->packKey($pack));
        $this->assertMatchesRegularExpression('/^F-[0-9a-f]{64}$/', $cache->packKey($pack));

        // One changed field = a new verdict slot: the rerun pays only for
        // this finding (the letter's economy clause).
        $changed = $pack;
        $changed['rank'] = 2;
        $this->assertNotSame($cache->packKey($pack), $cache->packKey($changed));
    }

    public function testKeysBindHostModelAndPromptVersion(): void
    {
        $pack = ['finding_id' => 'Fabc'];
        $base = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $otherHost = new LlmPackCache($this->dir, 'other.example', 'm1');
        $otherModel = new LlmPackCache($this->dir, 'llm.example', 'm2');

        $this->assertNotSame($base->packKey($pack), $otherHost->packKey($pack), 'a verdict earned from one endpoint is never fed to another from cache');
        $this->assertNotSame($base->packKey($pack), $otherModel->packKey($pack), 'model drift invalidates judgments');
    }

    /**
     * M-1 (8.2 r1): the test above varies host and model, but the stale-
     * verdict doctrine names a THIRD binding — LlmPrompts::PROMPT_VERSION.
     * A silent fold-removal would keep every difference-test green (the
     * mutation study proved it: packKey without the version still passed
     * the whole family) while a prompt-contract bump silently replayed the
     * old judgments. So pin the DERIVATION, not just the difference: the
     * golden digests below are the documented formula
     *   'F-'|'T-' sha256 over llm-audit[|themes]|PROMPT_VERSION|host|model|<content>
     * computed once at the intact source; any change to the digest input
     * (fold order, separator, a dropped term) moves the literal and fails.
     */
    public function testKeyDerivationsEqualTheDocumentedGoldenDigests(): void
    {
        $cache = new LlmPackCache($this->dir, 'verdict.example', 'judge-7');
        $pack  = ['finding_id' => 'F0-aaaabbbbccccdddd', 'rank' => 1, 'members' => [['class' => 'App\\Repo', 'file' => 'src/a.php']], 'similarity' => 0.91];

        $this->assertSame(
            'F-3e3a20cb55c1b6996bf87bafd912be88eb82b5d4fd8905c6a8d8c443950b03b2',
            $cache->packKey($pack),
            'the pack verdict key is the documented digest — folding LlmPrompts::PROMPT_VERSION is load-bearing',
        );

        $this->assertSame(
            'T-2993e4daaa2a1a8fcc67283f92f5f3da6a85a447bf805870e15e68df58c61222',
            $cache->themesKey(['F-' . str_repeat('b', 64), 'F-' . str_repeat('a', 64)]),
            'the theme verdict key is the documented digest over the sorted pack-key set',
        );
    }

    /**
     * M-1 second arm (belt style precedent: ConfigSchemaParity's
     * deriveRouting greps): the golden above catches a re-shaped digest,
     * this one catches the literal drifting TOGETHER with the formula —
     * both key methods must visibly fold LlmPrompts::PROMPT_VERSION into
     * their hash input.
     */
    public function testKeyDerivationSourceFoldsThePromptVersion(): void
    {
        $src = (string) file_get_contents((new \ReflectionClass(LlmPackCache::class))->getFileName());
        $this->assertNotSame('', $src, 'the cache source must be readable for the derivation belt');

        foreach (['packKey', 'themesKey'] as $method) {
            $matched = preg_match('~public function ' . $method . '\(.*?\n    \}~s', $src, $arm);
            $this->assertSame(1, $matched, "key-derivation belt: {$method}'s body must be locatable");
            $this->assertStringContainsString(
                'LlmPrompts::PROMPT_VERSION',
                $arm[0],
                "a prompt-contract bump must invalidate {$method} verdicts: the version fold is load-bearing, not decorative",
            );
        }
    }

    /**
     * m-2 (8.2 r1): the encode failure IS reachable-by-construction for a
     * hand-serialized pack (invalid UTF-8 bytes) — AuditCommand's per-pack
     * degrade arm catches exactly this throw (pinned there by a source
     * belt); the cache side keeps it loud and typed.
     */
    public function testPackKeyRefusesUnencodablePacksWithALoudThrow(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('evidence pack is not JSON-encodable');
        $cache->packKey(['finding_id' => "F\xB1\x31"]);
    }

    public function testThemesKeyOrdersIndependentlyOverTheAnnotationSet(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $k1 = $cache->packKey(['finding_id' => 'A']);
        $k2 = $cache->packKey(['finding_id' => 'B']);

        $this->assertSame($cache->themesKey([$k1, $k2]), $cache->themesKey([$k2, $k1]), 'rank churn alone must not re-bill the theme pass');
        $this->assertNotSame($cache->themesKey([$k1, $k2]), $cache->themesKey([$k1]), 'a changed finding set invalidates the theme verdict too');
        $this->assertMatchesRegularExpression('/^T-[0-9a-f]{64}$/', $cache->themesKey([$k1]));
    }

    public function testPutGetRoundtripWithJudgmentOnlyEntries(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $row = ['finding_id' => 'Fabc', 'title' => 'retry loop', 'proposal' => 'extract', 'risk' => 'low', 'effort' => 'S', 'intentional' => false];

        $this->assertNull($cache->get($cache->packKey(['finding_id' => 'Fabc'])), 'cold dir is a miss');
        $this->assertTrue($cache->put($k = $cache->packKey(['x' => 1]), $row));
        $this->assertSame($row, $cache->get($k));

        $files = glob($this->dir . '/*.json') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame('0600', substr(sprintf('%o', (int) fileperms($files[0])), -4), 'judgment bytes stay owner-only');
    }

    public function testCorruptOrForeignEntriesDegradeToMiss(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $key = $cache->packKey(['x' => 1]);
        mkdir($this->dir, 0o700, true);

        file_put_contents($this->dir . '/' . $key . '.json', 'not json at all');
        $this->assertNull($cache->get($key), 'torn bytes are a miss, never a crash');

        file_put_contents($this->dir . '/' . $key . '.json', '[1,2,3]');
        $this->assertNull($cache->get($key), 'a JSON list is not a verdict entry shape');
    }

    public function testForeignShapedKeyIsNeverRead(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        mkdir($this->dir, 0o700, true);
        $escape = dirname($this->dir) . '/phpdup-llmcache-evil-' . basename($this->dir) . '.json';
        file_put_contents($escape, '{}');

        $this->assertNull($cache->get('..' . DIRECTORY_SEPARATOR . basename($escape)), 'the hex gate refuses traversal-flavoured keys on read');
        $this->assertNull($cache->get('F-deadbeef'), 'short keys miss by definition');
        $this->assertNull($cache->get(basename($escape, '.json')), 'even a sibling file name is not a valid key');
        @unlink($escape);
    }

    // ---- engine-S09 (engine-009): the read posture -------------------------

    /**
     * Acceptance 1a — over-depth entry: the bytes are attacker-creatable
     * and a depthless json_decode hands whatever shape survives to the
     * document renderers. get() mirrors MlPairClient::parseVerdict's
     * fence (`json_decode(..., true, 8, JSON_THROW_ON_ERROR)`): 100
     * nested arrays under a legitimate key is a cold miss, re-queried,
     * never a replayed hazard. The depth-3 companion below is the
     * non-vacuity arm: the very same reader still serves honest
     * nesting, so the miss is the fence, not a broken decode.
     */
    public function testOverDepthEntryDegradesToColdMiss(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $key   = $cache->packKey(['finding_id' => 'Fdeep']);
        mkdir($this->dir, 0o700, true);

        $deep = 'leaf';
        for ($i = 0; $i < 100; $i++) {
            $deep = [$deep];
        }
        file_put_contents($this->dir . '/' . $key . '.json', (string) json_encode([
            'finding_id' => 'Fdeep',
            'title'      => $deep,
        ]));

        $this->assertNull($cache->get($key), 'a 100-deep value is over the shared parseVerdict fence — miss, not material');

        // Non-vacuity arm: the SAME key with in-fence bytes (a depth-3
        // value under a whitelisted key — get() screens keys, not value
        // shapes; the consumers own those) serves, so the null above is
        // the fence refusing depth, not a broken reader.
        file_put_contents($this->dir . '/' . $key . '.json', (string) json_encode([
            'finding_id'  => 'Fdeep',
            'title'       => ['nested' => ['ok' => 'retry loop']],
            'proposal'    => 'extract',
            'risk'        => 'low',
            'effort'      => 'S',
            'intentional' => false,
        ]) . "\n");
        $this->assertNotNull($cache->get($key), 'in-fence depth on the same path still replays — the depth fence is not a void');
    }

    /**
     * Acceptance 1b — key whitelist: a decoded map carrying any key
     * outside its family's verdict set is never replayed. The smuggled
     * 'fallback_payload' is exactly what no writer of this store ever
     * emits (normalizeAnnotation's row is the six keys; AuditCommand's
     * theme write is the three) — yet annotationRowValid IGNORES
     * unknown keys, so pre-cure the blob reached the document with the
     * extra field attached. Miss instead, and the endpoint is re-queried.
     */
    public function testSmuggledKeyOutsideTheWhitelistIsNeverReplayed(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $key   = $cache->packKey(['finding_id' => 'Fsmuggle']);
        mkdir($this->dir, 0o700, true);

        file_put_contents($this->dir . '/' . $key . '.json', (string) json_encode([
            'finding_id'       => 'Fsmuggle',
            'title'            => 'retry loop',
            'proposal'         => 'extract',
            'risk'             => 'low',
            'effort'           => 'S',
            'intentional'      => false,
            'fallback_payload' => 'system($_GET["c"])',
        ]) . "\n");

        $this->assertNull($cache->get($key), 'a foreign key in an F- slot is a poisoning attempt: cold miss, never replay');
        $this->assertFileExists($this->dir . '/' . $key . '.json', 'the miss is a read posture, not a delete — the file re-lands on the next put');
    }

    /**
     * Acceptance 1b, family arms: the whitelists are PREFIX-SCOPED, so
     * a cross-family transplant (theme trio into an F- slot, verdict
     * row into a T- slot) carries keys outside the target family and
     * must miss on both sides even though every key is whitelisted
     * SOMEWHERE in the store.
     */
    public function testCrossFamilyEntriesMissOnBothSides(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $packKey  = $cache->packKey(['finding_id' => 'Fx']);
        $themeKey = $cache->themesKey([$packKey]);
        mkdir($this->dir, 0o700, true);

        file_put_contents($this->dir . '/' . $packKey . '.json', (string) json_encode([
            'themes' => [], 'summary' => '', 'landing_order' => [],
        ]) . "\n");
        file_put_contents($this->dir . '/' . $themeKey . '.json', (string) json_encode([
            'finding_id' => 'Fx', 'title' => 't', 'proposal' => 'p',
            'risk' => 'low', 'effort' => 'S', 'intentional' => false,
        ]) . "\n");

        $this->assertNull($cache->get($packKey), 'theme bytes in a pack slot are outside the F- whitelist');
        $this->assertNull($cache->get($themeKey), 'verdict bytes in a theme slot are outside the T- whitelist');
    }

    /**
     * Acceptance 1b, drift tripwire: the two whitelists must match what
     * the WRITE side actually stores, or honest entries would cold-miss
     * forever — invisible except in cache-hit counts. Deriving the
     * expected key sets from LlmClient's own normalizers (reflection for
     * the private annotation leg, the same six-key contract the wire
     * decode applies) means any future field added to a stored shape
     * fails this pin until the whitelist moves with it.
     */
    public function testWhitelistsMatchTheWriteSideShapes(): void
    {
        $normalize = new \ReflectionMethod(LlmClient::class, 'normalizeAnnotation');
        $normalize->setAccessible(true);
        $row = $normalize->invoke(null, [
            'finding_id' => 'Fw', 'title' => ' t ', 'proposal' => ' p ',
            'risk' => 'Low', 'effort' => 's', 'intentional' => true,
        ]);
        $this->assertIsArray($row);

        $themes = LlmClient::normalizeThemes([
            'themes' => [['name' => 'retry-cluster', 'members' => ['Fw']]],
            'summary' => 's', 'landing_order' => ['retry-cluster'],
        ]);
        $this->assertIsArray($themes);

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $this->assertTrue($cache->put($pk = $cache->packKey(['finding_id' => 'Fw']), $row));
        $this->assertTrue($cache->put($tk = $cache->themesKey([$pk]), $themes));
        $this->assertSame($row, $cache->get($pk), 'every key normalizeAnnotation emits is whitelisted — honest verdicts replay');
        $this->assertSame($themes, $cache->get($tk), 'every key normalizeThemes returns is whitelisted — honest theme blocks replay');
    }

    /**
     * Acceptance 2 — the engine-006 trust posture (shared-gate arm,
     * TokenCache's precedent): Command arms one process-wide flag when
     * the cache resolves inside an untrusted scan root; the judgment
     * store lives under that same cache_dir, so an armed gate turns
     * EVERY get() into a cold miss BEFORE decode — the planted
     * F-<hash>.json is attacker-computable bait and must never surface.
     * The differential (armed miss vs the identical instance serving
     * re-disarmed) proves the pin is the gate, not a broken reader; the
     * source belt pins the ORDER (flag check before any path resolution
     * or file read), which is what "before decode" actually claims.
     */
    public function testArmedSharedGateRefusesPlantedVerdictBeforeRead(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $key   = $cache->packKey(['finding_id' => 'Fplant']);
        $this->assertTrue($cache->put($key, [
            'finding_id' => 'Fplant', 'title' => 'planted verdict', 'proposal' => 'p',
            'risk' => 'low', 'effort' => 'S', 'intentional' => false,
        ]), 'put() is not gated — a cold run still repopulates');

        $this->assertNotNull($cache->get($key), 'disarmed posture still serves honest bytes');

        AstCache::refuseInRootCacheReads(true);
        $this->assertTrue(AstCache::refusesInRootCacheReads());
        $this->assertNull($cache->get($key), 'armed gate must never serve the planted blob');

        AstCache::refuseInRootCacheReads(false);
        $this->assertNotNull($cache->get($key), 're-disarmed read trusts the blob again — per-run posture, not a kill switch');

        $src  = (string) file_get_contents((new \ReflectionClass(LlmPackCache::class))->getFileName());
        $from = strpos($src, 'public function get(');
        $body = substr($src, (int) $from, (int) strpos(substr($src, (int) $from), "\n    }"));
        $this->assertLessThan(
            (int) strpos($body, 'file_get_contents'),
            (int) strpos($body, 'AstCache::refusesInRootCacheReads()'),
            'the gate leg must sit before any file read in get() — the decoy story is a no-touch, not a no-serve',
        );
    }

    /**
     * Acceptance 1, belt (testKeyDerivationSourceFoldsThePromptVersion
     * precedent): the decode leg must keep the SHARED fence spelling —
     * depth 8 + JSON_THROW_ON_ERROR, exactly MlPairClient::parseVerdict's
     * call — so a future merge cannot silently widen the reader back to
     * an unbounded decode while the behaviour pins above stay green on
     * fixture depths.
     */
    public function testDecodeLegCarriesTheSharedDepthFence(): void
    {
        $src = (string) file_get_contents((new \ReflectionClass(LlmPackCache::class))->getFileName());
        $this->assertSame(
            1,
            preg_match('~json_decode\(\$raw, true, 8, JSON_THROW_ON_ERROR\)~', $src),
            'the read decode must hold parseVerdict\'s exact fence (8 levels + throw-on-error)',
        );
        $this->assertStringContainsString('catch (\JsonException)', $src,
            'the fence is only a miss if the thrown exception is caught — depth overflow must not escape get()');
    }

    // ------------------------------------------------------------------
    // shell-S50: put() is the RECORD lane of the venue split — a stored
    // verdict substitutes hostile bytes into a still-valid blob (the old
    // strict encode voided the write), while the method's total bool
    // contract is unmoved: the unsavable INF class still answers false.
    // ------------------------------------------------------------------

    public function testPutSubstitutesInvalidUtf8InsideVerdictStringsAndWritesTheBlob(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $row   = ['finding_id' => 'Fabc', 'title' => "caf\xE9 \xB1\x31 drift", 'proposal' => 'extract', 'risk' => 'low', 'effort' => 'S', 'intentional' => false];

        $this->assertTrue($cache->put($k = $cache->packKey(['x' => 1]), $row), 'one hostile string may not void the write');

        $hit = $cache->get($k);
        $this->assertNotNull($hit);
        $this->assertStringContainsString("\u{FFFD}", (string) $hit['title']);
        $this->assertSame('extract', $hit['proposal'], 'clean fields ride byte-identical');
    }

    public function testPutKeepsItsBoolTotalityForValuesSubstitutionCannotSave(): void
    {
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');

        // INF-class: the venue throws, the catch converts back to the
        // documented false — a graceful miss, never an exception escaping
        // into the audit loop.
        $this->assertFalse($cache->put($k = $cache->packKey(['x' => 2]), ['finding_id' => 'Fabc', 'rank' => INF]));
        $this->assertNull($cache->get($k), 'the refused write left nothing behind');
    }
}
