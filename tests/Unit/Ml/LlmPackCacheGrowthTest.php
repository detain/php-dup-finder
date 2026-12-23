<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ml;

use PHPUnit\Framework\TestCase;
use Phpdup\Ml\LlmPackCache;
use Phpdup\Parsing\AstCache;
use Phpdup\Persistence\CacheGc;

/**
 * E-19 (php-dup-finder-once-033) — the judgment store's growth seam.
 *
 * The key is content-addressed over the pack bytes, so every content
 * change and every re-audit mints a FRESH file and the old verdict never
 * retired: unbounded growth across projects in one shared
 * cache_dir/llm-annotations — the exact class once-S36/roster-S38 fixed
 * in every sibling cache. The seam mirrors the roster-S38 posture on this
 * store's flat layout: rank own-named entries by mtime strictly AFTER the
 * trusted publish, keep the newest 512, retire the surplus, reclaim the
 * store's crash-stranded publish temps through the CacheGc own-grammar
 * arm (once-109), and swallow everything — put()'s total bool contract
 * answers for the WRITE only.
 *
 * (Separate file from LlmPackCacheTest.php by design: the E-53 lane is
 * in flight on that file's lock — disclosed as this step's deliberate
 * non-collision choice, same directory, matching the acceptance filter.)
 */
final class LlmPackCacheGrowthTest extends TestCase
{
    /** Mirrors LlmPackCache::VERDICTS_KEPT — the E-19 cap. */
    private const VERDICTS_KEPT = 512;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = (string) sys_get_temp_dir() . '/phpdup-llmgrowth-' . uniqid('', true);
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

    /** @return array<string, mixed> a legal pack verdict row */
    private function row(string $id): array
    {
        return ['finding_id' => $id, 'title' => 't', 'proposal' => 'p', 'risk' => 'low', 'effort' => 'S', 'intentional' => false];
    }

    /** Plant a mint-grammar entry directly (content irrelevant — the seam reads NAME and MTIME only). */
    private function plant(string $key, int $mtime): string
    {
        $file = $this->dir . '/' . $key . '.json';
        self::assertIsInt(file_put_contents($file, '{"finding_id":"planted"}'));
        self::assertTrue(touch($file, $mtime));
        return $file;
    }

    private function packKeyAt(int $n): string
    {
        return 'F-' . hash('sha256', 'seed-' . $n);
    }

    /** @return list<string> entry basenames present now */
    private function entries(): array
    {
        return array_values(array_filter(scandir($this->dir) ?: [], static fn (string $f): bool => $f !== '.' && $f !== '..'));
    }

    public function testRankAfterPublishRetiresBeyondCapAndKeepsTheNewest(): void
    {
        mkdir($this->dir, 0o700, true);
        for ($i = 0; $i < self::VERDICTS_KEPT; $i++) {
            $this->plant($this->packKeyAt($i), 1_600_000_000 + $i * 60);
        }
        $oldest = $this->packKeyAt(0);
        $second = $this->packKeyAt(1);

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $key   = $cache->packKey(['finding_id' => 'Ffresh']);
        self::assertTrue($cache->put($key, $this->row('Ffresh')));

        $entries = $this->entries();
        self::assertCount(self::VERDICTS_KEPT, $entries, 'the dir sits back on the cap after the over-publish');
        self::assertContains($key . '.json', $entries, 'the fresh verdict is the newest — it survives by rank');
        self::assertNotContains($oldest . '.json', $entries, 'retirement catches the stale surplus, oldest mtime first');
        self::assertContains($second . '.json', $entries, 'and only the surplus — the second-oldest was still inside the cap');
        self::assertNotNull($cache->get($key), 'the retired dir still answers the fresh entry');
    }

    public function testUnderCapPutTouchesNothing(): void
    {
        mkdir($this->dir, 0o700, true);
        $planted = [];
        for ($i = 0; $i < 5; $i++) {
            $planted[] = $this->plant($this->packKeyAt($i), 1_500_000_000 + $i);
        }

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($key = $cache->packKey(['x' => 1]), $this->row('Fx')));

        self::assertCount(6, $this->entries(), 'under the cap the seam is a pure no-op');
        foreach ($planted as $file) {
            self::assertFileExists($file);
        }
        self::assertNotNull($cache->get($key));
    }

    public function testSeamNeverEatsTheJustPublishedEntry(): void
    {
        // The belt arm: every kept entry is NEWER than this publish
        // (future mtimes), so the published file alone sits past the cut
        // — and the seam still never deletes its own write's answer.
        mkdir($this->dir, 0o700, true);
        for ($i = 0; $i < self::VERDICTS_KEPT; $i++) {
            $this->plant($this->packKeyAt($i), time() + 10_000 + $i);
        }

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        $key   = $cache->packKey(['finding_id' => 'Fbelt']);
        self::assertTrue($cache->put($key, $this->row('Fbelt')));
        self::assertFileExists($this->dir . '/' . $key . '.json', 'belt: this write\'s own answer survives the sweep even as the oldest');
        self::assertNotNull($cache->get($key), 'and it still replays');
    }

    public function testUnattributableNamesSurviveTheSweep(): void
    {
        // Only names inside the MINT grammar are counted and deleted;
        // foreign material in a shared dir is not this seam's business
        // (deletion by guess). The over-cap seed forces an actual
        // retirement round so survival is proved against a sweeping
        // seam, not an idle one.
        mkdir($this->dir, 0o700, true);
        for ($i = 0; $i < self::VERDICTS_KEPT + 1; $i++) {
            $this->plant($this->packKeyAt($i), 1_600_000_000 + $i);
        }
        $stray   = $this->dir . '/README.md';
        $plain   = $this->dir . '/evil.json';
        $badPre  = $this->dir . '/X-' . str_repeat('a', 64) . '.json';
        $badHex  = $this->dir . '/F-' . str_repeat('z', 64) . '.json';
        $shortHx = $this->dir . '/F-' . str_repeat('a', 63) . '.json';
        foreach ([$stray, $plain, $badPre, $badHex, $shortHx] as $file) {
            file_put_contents($file, 'x');
            touch($file, 1_000); // ancient: a rank-by-age sweep would delete it if it were attributed
        }

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($cache->packKey(['x' => 2]), $this->row('Fy')));

        foreach ([$stray, $plain, $badPre, $badHex, $shortHx] as $file) {
            self::assertFileExists($file, basename($file) . ' wears no mint name — the seam never deletes by guess');
        }
    }

    public function testEntryPositionLinkIsSkippedNotFollowed(): void
    {
        // An entry-shaped name replaced by a symlink sits in the
        // retirement window (oldest mtime); the link is skipped and the
        // file behind it survives.
        mkdir($this->dir, 0o700, true);
        for ($i = 1; $i < self::VERDICTS_KEPT + 1; $i++) {
            $this->plant($this->packKeyAt($i), 1_600_000_000 + $i);
        }
        $linkKey  = $this->packKeyAt(0);
        $outside  = $this->dir . '-outside.json';
        file_put_contents($outside, 'not-cache-data');
        self::assertTrue(symlink($outside, $this->dir . '/' . $linkKey . '.json'));

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($cache->packKey(['x' => 3]), $this->row('Fz')));
        self::assertFileExists($outside, 'content behind an entry link is never unlinked');
        @unlink($this->dir . '/' . $linkKey . '.json');
        @unlink($outside);
    }

    public function testStaleOwnGrammarTmpIsReapedAndFreshOneSpared(): void
    {
        // once-109 wiring: a killed put() strands '<key>.json.<pid>.tmp';
        // a key that never repeats never self-heals. The seam reaps the
        // MINTED shape aged past the publish-window horizon, spares a
        // fresh one (a live publisher's geometry), and leaves anything
        // outside the store's entry pattern standing.
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($cache->packKey(['x' => 4]), $this->row('Fa')), 'the first publish mints the dir and runs the seam');

        $stale   = $this->dir . '/' . $this->packKeyAt(900) . '.json.4242.tmp';
        $fresh   = $this->dir . '/F-' . str_repeat('e', 64) . '.json.4243.tmp';
        $foreign = $this->dir . '/evil.json.4244.tmp';
        foreach ([$stale, $fresh, $foreign] as $file) {
            file_put_contents($file, 'x');
        }
        $old = time() - CacheGc::TMP_HORIZON_DAYS * 86400 - 3600;
        touch($stale, $old);
        touch($foreign, $old);

        // The seam already ran once (the put above) — but the store's tmp
        // arm rides that same once-per-instance sweep, so drive a SECOND
        // instance to reproduce the next run's posture (a real audit is
        // one process = one instance; this plants, then re-sweeps).
        $cache2 = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache2->put($cache2->packKey(['x' => 5]), $this->row('Fb')));

        self::assertFileDoesNotExist($stale, 'a stale MINTED temp is provably abandoned — age alone is the proof');
        self::assertFileExists($fresh, 'a fresh temp may be an in-flight publish — the horizon spares it');
        self::assertFileExists($foreign, 'a temp shadowing a name this store never mints is foreign litter');
    }

    public function testStrangerWritableDirStopsTheSweepButNotTheWrite(): void
    {
        // Trust first for DELETES (the EnforcesPrivateCacheDir posture the
        // dir is minted under, re-checked here because pruning is
        // deletion); writes stay ungated — put() still answers true.
        mkdir($this->dir, 0o700, true);
        for ($i = 0; $i < self::VERDICTS_KEPT + 1; $i++) {
            $this->plant($this->packKeyAt($i), 1_600_000_000 + $i);
        }
        chmod($this->dir, 0o777); // stranger-writable level

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($cache->packKey(['x' => 6]), $this->row('Fc')), 'the write door is ungated (the family law)');
        self::assertCount(self::VERDICTS_KEPT + 2, $this->entries(), 'the gc never plays shredder in a stranger-writable dir');
    }

    public function testLinkedDirStopsTheSweepAndSwallowSurfacesNothing(): void
    {
        // The swallowed-failure arm: log/-style dir-level hostility (the
        // verdict dir replaced by a link) must not throw out of put() and
        // must not flip its bool contract — the sweep hands off silently.
        $elsewhere = $this->dir . '-elsewhere';
        self::assertTrue(mkdir($elsewhere, 0o700, true));
        $real = $this->dir;
        @rmdir($real);
        self::assertTrue(symlink($elsewhere, $real));

        $cache = new LlmPackCache($real, 'llm.example', 'm1');
        $key   = $cache->packKey(['x' => 7]);
        self::assertTrue($cache->put($key, $this->row('Fd')), 'the link at the dir name is the write path\'s geometry, not the sweep\'s error');
        self::assertFileExists($elsewhere . '/' . $key . '.json', 'the write followed its own door; only the sweep had to hand off');

        foreach (glob($elsewhere . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($real);
        @rmdir($elsewhere);
    }

    public function testSeamRunsAtMostOncePerInstance(): void
    {
        // Cheapness contract, twin side: one prune per instance. After the
        // first publish spent the sweep, later publishes do NOT re-sweep —
        // mid-run growth beyond the cap is left for the NEXT run. (The
        // first put mints the dir itself — no bare mkdir after it: the
        // warning-as-failure posture bans one.)
        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($cache->packKey(['x' => 8]), $this->row('Fe')));

        for ($i = 0; $i < self::VERDICTS_KEPT + 2; $i++) {
            $this->plant($this->packKeyAt(1000 + $i), 1_550_000_000 + $i);
        }
        $afterGrowth = count($this->entries());

        self::assertTrue($cache->put($cache->packKey(['x' => 9]), $this->row('Ff')));
        self::assertSame($afterGrowth + 1, count($this->entries()), 'the instance already spent its one sweep');
    }

    public function testDeterministicRetirementOnEqualMtimes(): void
    {
        // The tied pair must cut by NAME BYTES, not scandir luck (the
        // roster-S38 tie-break law). cap-2 newer entries + the fresh
        // publish = cap-1 kept above the tie; the two ancient tied
        // entries land exactly on the cut: total = cap+1, retire = 1,
        // and the byte-SMALLER name is below the line.
        mkdir($this->dir, 0o700, true);
        for ($i = 0; $i < self::VERDICTS_KEPT - 2; $i++) {
            $this->plant($this->packKeyAt($i), 1_700_000_000 + $i);
        }
        $tied    = 1_600_000_000;
        $loser   = 'F-' . str_repeat('a', 64);
        $winner  = 'F-' . str_repeat('b', 64);
        $this->plant($loser, $tied);
        $this->plant($winner, $tied);

        $cache = new LlmPackCache($this->dir, 'llm.example', 'm1');
        self::assertTrue($cache->put($cache->packKey(['x' => 10]), $this->row('Fg')));

        self::assertFileDoesNotExist($this->dir . '/' . $loser . '.json', 'the byte-smaller tied name sits below the cut (deterministic DESC-name rank)');
        self::assertFileExists($this->dir . '/' . $winner . '.json', 'the tie winner is stable across runs, not scandir luck');
    }
}
