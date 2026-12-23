<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Persistence\IndexStore;

/**
 * sh-02 (php-dup-finder-shell-002, fix 2): the zero-block positive hit.
 *
 * IndexStore's save() had never been reached with an empty list from the
 * pipeline (a zero-block file produced no blocks, so the old $byFile pass
 * silently skipped it) and load()'s empty-payload arm turned any empty
 * shape into a forever-miss — the legitimately-empty file re-extracted on
 * every run. The fix splits the empty shapes by PROVENANCE, pinned here
 * arm by arm:
 *
 *  - save() of [] stamps a `zero_blocks:1` header witness AND names the
 *    section (`['blocks' => []]`); load() serves it as a positive hit
 *    (an empty array, not null) — the forever-miss loop ends;
 *  - the sectioned empty list WITHOUT the witness (an unfinished or
 *    forged entry) stays a MISS — the anti-DATA-005 arm: only the
 *    writer's own stamped claim turns emptiness into a verdict;
 *  - the bare content-free serialize([]) stays a MISS even under a
 *    forged witness header (once-S64's arm untouched);
 *  - a truncated/framed-wrong witness entry never falsely hits — the
 *    framing gate runs ahead of the serve;
 *  - every fingerprint gate (config_key, file_hash) still bounds the
 *    hit: a zero-block snapshot of edited or re-keyed bytes misses,
 *    and self-heals to a hit when the bytes return (content-keyed).
 *
 * The probe() mirror is pinned on the same entry: probe never reads the
 * payload, so its hash-match 'hit' stands and the parent load() owns the
 * serve — the WarmFork probe/load parity contract, zero-block edition.
 */
final class IndexStoreZeroBlockTest extends TestCase
{
    /** Current on-wire parser_version stamp (mirrors IndexStore's private const). */
    private const LIVE_VERSION = 'parser-v7-per-file-frames-framing-nul';

    private string $cacheDir;
    private string $sourceFile;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phpdup-zb-' . uniqid() . '-cache';
        $this->sourceFile = sys_get_temp_dir() . '/phpdup-zb-' . uniqid() . '.php';
        // A const-only class: the canonical zero-comparable-block shape
        // (the store itself never parses — save()/load() take the list
        // the pipeline hands them; the bytes only carry the fingerprint).
        file_put_contents($this->sourceFile, "<?php final class ZbConsts { public const K = 1; }\n");
        mkdir($this->cacheDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->sourceFile);
        $this->purgeDir($this->cacheDir);
    }

    public function testSavedEmptyListIsAPositiveHitUnderTheWitness(): void
    {
        $store = new IndexStore($this->cacheDir, 'cfg-zb');
        $store->save($this->sourceFile, []);

        $hit = $store->load($this->sourceFile);
        $this->assertNotNull($hit, 'a legitimately-zero-block entry must be a HIT, not a forever-miss');
        $this->assertSame([], $hit, 'the served shape is the empty block list');

        // The witness rides the header; the section stays named.
        $bytes = (string) file_get_contents($this->cacheFilePath());
        $this->assertMatchesRegularExpression('/^zero_blocks:1$/m', $bytes,
            'save() of an empty list stamps the zero_blocks header witness');
        [$header] = explode("\n\n", $bytes, 2);
        $this->assertStringNotContainsString('PHPDUP-IDX2', $header, 'format generation unchanged');

        // Fresh instance (no hash memo): the hit survives the full gate walk.
        $this->assertSame([], (new IndexStore($this->cacheDir, 'cfg-zb'))->load($this->sourceFile));
    }

    public function testNonEmptySnapshotsCarryNoWitnessLine(): void
    {
        $src = sys_get_temp_dir() . '/phpdup-zb-nonempty-' . uniqid() . '.php';
        file_put_contents($src, "<?php class ZbBody { public function m(\$x) { if (\$x > 1) { return 'a'; } return 'b'; } }\n");
        try {
            $stmts = (new \Phpdup\Parsing\AstParser())->parseFile($src);
            $blocks = (new \Phpdup\Extraction\BlockExtractor(minSize: 1))->extract($src, $stmts);
            $this->assertNotEmpty($blocks, 'precondition: the body file yields blocks');

            $store = new IndexStore($this->cacheDir, 'cfg-zb');
            $store->save($src, $blocks);

            $bytes = (string) file_get_contents($this->cacheFilePathOf($src));
            $this->assertStringNotContainsString('zero_blocks', $bytes,
                'the witness marks emptiness ONLY — non-empty snapshots stay byte-unchanged for pre-sh-02 readers');
            $replayed = $store->load($src);
            $this->assertNotNull($replayed);
            $this->assertCount(count($blocks), $replayed);
        } finally {
            @unlink($src);
        }
    }

    public function testEmptyListWithoutWitnessStaysAMiss(): void
    {
        // Forged unfinished entry: honest header (no witness), sectioned
        // empty payload — every gate passes, yet the empty list is NOT
        // this build's positive claim. Recompute, never trust.
        $meta = $this->liveMeta();
        unset($meta['zero_blocks']);
        $payload = serialize(['blocks' => []]);
        file_put_contents(
            $this->cacheFilePath(),
            $this->headerBytes($meta) . strlen($payload) . ':' . $payload,
        );

        $this->assertNull((new IndexStore($this->cacheDir, 'cfg-zb'))->load($this->sourceFile),
            'an empty blocks list without the header witness is the unfinished/forged arm — anti-DATA-005 keeps it a MISS');
    }

    public function testBareContentFreePayloadStaysAMissEvenWithWitness(): void
    {
        // once-S64's arm, untouched by sh-02: a payload with NO section at
        // all cannot earn a hit by naming a witness in the header.
        $meta = $this->liveMeta();
        $payload = serialize([]);
        file_put_contents(
            $this->cacheFilePath(),
            $this->headerBytes($meta) . strlen($payload) . ':' . $payload,
        );

        $this->assertNull((new IndexStore($this->cacheDir, 'cfg-zb'))->load($this->sourceFile),
            'the bare content-free payload stays a MISS regardless of any header claim');
    }

    public function testTruncatedWitnessEntryNeverFalselyHits(): void
    {
        $store = new IndexStore($this->cacheDir, 'cfg-zb');
        $store->save($this->sourceFile, []);

        $entry = $this->cacheFilePath();
        $bytes = (string) file_get_contents($entry);
        // Chop the framed tail to zero declared bytes: framing owns the
        // verdict ahead of any serve decision.
        $sep = strpos($bytes, "\n\n");
        $this->assertIsInt($sep);
        file_put_contents($entry, substr($bytes, 0, $sep + 2) . '99:short');

        $this->assertNull((new IndexStore($this->cacheDir, 'cfg-zb'))->load($this->sourceFile),
            'a truncated/length-lying payload misses — the witness never outruns the frame check');
    }

    public function testWitnessHitIsFingerprintBounded(): void
    {
        $store = new IndexStore($this->cacheDir, 'cfg-zb');
        $store->save($this->sourceFile, []);

        // Re-keyed: the snapshot belongs to another config generation.
        $this->assertNull((new IndexStore($this->cacheDir, 'cfg-other'))->load($this->sourceFile),
            'a zero-block snapshot never serves under a foreign config_key');

        // Edited source: the empty claim is about THESE bytes only.
        $original = (string) file_get_contents($this->sourceFile);
        file_put_contents($this->sourceFile, $original . "\nclass ZbLater { public function m() { \$q = 1; if (\$q) { return 2; } return 3; } }\n");
        $this->assertNull((new IndexStore($this->cacheDir, 'cfg-zb'))->load($this->sourceFile),
            'the claim dies with the content fingerprint');

        // Bytes back: content-keyed, the hit returns with the fingerprint.
        file_put_contents($this->sourceFile, $original);
        $this->assertSame([], (new IndexStore($this->cacheDir, 'cfg-zb'))->load($this->sourceFile));
    }

    public function testProbeAgreesWithTheZeroBlockServe(): void
    {
        $store = new IndexStore($this->cacheDir, 'cfg-zb');
        $store->save($this->sourceFile, []);

        $verdict = $store->probe($this->sourceFile);
        $this->assertSame('hit', $verdict['v'],
            'probe mirrors load() through the hash gate: a zero-block snapshot is a serve candidate');
        $this->assertSame([], $store->load($this->sourceFile, $verdict['hash']),
            'the seeded replay serves the positive empty hit');
    }

    // ------------------------------------------------------------------
    // helpers (IndexStoreTest idioms)
    // ------------------------------------------------------------------

    private function cacheFilePathOf(string $sourceFile): string
    {
        return $this->cacheDir . '/' . sha1($sourceFile) . '.idx';
    }

    /** @return array<string,string> */
    private function liveMeta(): array
    {
        return [
            'file_hash'      => (string) sha1_file($this->sourceFile),
            'parser_version' => self::LIVE_VERSION,
            'config_key'     => 'cfg-zb',
            'zero_blocks'    => '1',
        ];
    }

    /** @param array<string,string> $meta */
    private function headerBytes(array $meta): string
    {
        $lines = ['PHPDUP-IDX1'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ':' . $value;
        }
        return implode("\n", $lines) . "\n\n";
    }

    private function cacheFilePath(): string
    {
        return $this->cacheDir . '/' . sha1($this->sourceFile) . '.idx';
    }

    private function purgeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
