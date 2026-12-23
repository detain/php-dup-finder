<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Persistence\IndexStore;
use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Util\Framing;

/**
 * sh-27 (php-dup-finder-shell-029) — the per-file envelope contract.
 *
 * The cold path now moves ONE frame per file: PreprocessWorker mints a
 * `PHPDUP-BF1:`-prefixed envelope holding the file's whole block list, and
 * IndexStore became accept-validate-persist — the RECEIVED bytes are gated
 * (class-header byte gate over the envelope, graph walk over the decoded
 * twin the caller already holds) and written VERBATIM under the existing
 * hash/config-key/version header. Disk payload == wire payload; the store
 * path never serializes or unserializes the block graph again.
 *
 * Pins here: the empty-envelope literal, byte-verbatim persist + gate
 * census, the shape refusals, the poison grammar equality between the wire
 * screen and the load arm, and the once-bust that refuses to mis-read every
 * pre-sh-27 store (parser-v6 entries miss clean, never decode).
 */
final class IndexStorePerFileFrameTest extends TestCase
{
    /** Current on-wire parser_version stamp (mirrors IndexStore's private const). */
    private const LIVE_VERSION = 'parser-v7-per-file-frames-framing-nul';
    /** The superseded epoch — these entries must NEVER be mis-read (the bust pin). */
    private const PRE_SH27_VERSION = 'parser-v6-namesentinel';

    private string $cacheDir;
    private string $sourceFile;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phpdup-pff-' . uniqid();
        $this->sourceFile = sys_get_temp_dir() . '/phpdup-pff-src-' . uniqid() . '.php';
        file_put_contents(
            $this->sourceFile,
            '<?php class A { public function f($x) { if ($x > 10) { return "a"; } return "b"; } public function g($y) { return strlen($y); } }',
        );
    }

    protected function tearDown(): void
    {
        @unlink($this->sourceFile);
        $this->purgeDir($this->cacheDir);
    }

    private function purgeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------------
    // the codec itself
    // ------------------------------------------------------------------

    public function testEmptyEnvelopeIsThePinnedLiteral(): void
    {
        $this->assertSame(
            'PHPDUP-BF1:a:1:{s:6:"blocks";a:0:{}}',
            Framing::encodeBlockFilePayload([]),
            'the zero-block envelope is constant bytes — the skipped-file leg never re-serializes anything',
        );
        $this->assertTrue(Framing::isBlockFilePayload(Framing::encodeBlockFilePayload([])));
        $this->assertSame(
            'a:1:{s:6:"blocks";a:0:{}}',
            Framing::unwrapBlockFilePayload(Framing::encodeBlockFilePayload([])),
        );
        $this->assertNull(Framing::unwrapBlockFilePayload(serialize(['blocks' => []])), 'bare bytes carry no envelope prefix');
        $this->assertFalse(Framing::isBlockFilePayload('nonsense'), 'foreign bytes never claim the envelope');
    }

    public function testEnvelopeRowSurvivesPlainWireRoundTrip(): void
    {
        // The Socketpair law: the row holding the envelope must survive a
        // plain serialize round trip — the payload is a scalar string.
        $blocks = $this->extract();
        $row = ['type' => Framing::ROW_BLOCK_FILE, 'file' => $this->sourceFile, 'payload' => Framing::encodeBlockFilePayload($blocks)];
        $this->assertSame($row, unserialize(serialize($row)));
    }

    // ------------------------------------------------------------------
    // accept-validate-persist: disk bytes are the RECEIVED bytes
    // ------------------------------------------------------------------

    public function testSaveBlobPersistsReceivedBytesVerbatimAndCountsOneGatePass(): void
    {
        $blocks = $this->extract();
        $this->assertNotEmpty($blocks);
        $blob = Framing::encodeBlockFilePayload($blocks);

        $store = new IndexStore($this->cacheDir, 'cfg-pff');
        SerializedClassAllowList::resetSeamCounters();
        $store->saveBlob($this->sourceFile, $blob, $blocks);
        $counters = SerializedClassAllowList::seamCounters();

        // The store-path census: ONE byte-gate pass over the received
        // bytes, ZERO graph walks (a gate-cleared envelope is persisted
        // without touching the object graph) — and the byte identity below
        // is the proof that no (un)serialize of the block list ran.
        $this->assertSame(1, $counters['headerGate'], 'the accept screen runs the byte gate once per envelope');
        $this->assertSame(0, $counters['graphWalk'], 'a gate-cleared envelope needs no walk on the store path');

        $framed = CacheBlob::frame($blob);
        $raw = (string) file_get_contents($this->entryPath());
        $this->assertSame($framed, substr($raw, -strlen($framed)),
            'disk payload == wire payload: the received bytes are stored verbatim under the header');

        $loaded = $store->load($this->sourceFile);
        $this->assertNotNull($loaded, 'the envelope persists into a warm hit');
        $this->assertCount(count($blocks), $loaded);
        $this->assertSame(serialize($blocks), serialize($loaded), 'round-trip verdicts are byte-identical');
    }

    public function testSaveBlobRefusesBytesWithoutTheEnvelopePrefix(): void
    {
        $store = new IndexStore($this->cacheDir, 'cfg-pff');
        try {
            $store->saveBlob($this->sourceFile, serialize(['blocks' => []]), []);
            $this->fail('a bare payload must never be persisted under the per-file header');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing corrupt block-index cache entry', $e->getMessage());
            $this->assertStringContainsString('a per-file block envelope is the only shape this writer persists', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->entryPath(), 'the refusal never writes');
    }

    public function testSaveBlobRefusesPoisonWithTheStoreGrammar(): void
    {
        // A smuggled stdClass inside the envelope bytes: the byte gate
        // flags the spelled header, the decoded twin hands the walk its
        // verdict — refuse, and never persist the unchecked bytes.
        $envelope = Framing::BLOCK_FILE_PREFIX . $this->poisonBody();
        $twin = $this->decodedPoisonTwin();

        $store = new IndexStore($this->cacheDir, 'cfg-pff');
        SerializedClassAllowList::resetSeamCounters();
        try {
            $store->saveBlob($this->sourceFile, $envelope, $twin);
            $this->fail('a poisoned envelope must not reach the disk');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('a "stdClass" object hides inside the decoded graph', $e->getMessage());
        }
        $counters = SerializedClassAllowList::seamCounters();
        $this->assertSame(1, $counters['headerGate'], 'the accept screen ran the byte gate');
        $this->assertSame(1, $counters['graphWalk'], 'the doubt the gate flagged was routed to the walk');
        $this->assertFileDoesNotExist($this->entryPath(), 'a refused envelope is never persisted');
    }

    // ------------------------------------------------------------------
    // the wire screen: decodeBlockFileBlob
    // ------------------------------------------------------------------

    public function testDecodeScreenRefusesPoisonWithTheLoadArmsGrammar(): void
    {
        // Same poison bytes, two venues — the wire screen and the disk
        // load arm must speak the EXACT same grammar (shell-S12 family):
        // template and detail are byte-identical modulo the entry slot.
        $envelope = Framing::BLOCK_FILE_PREFIX . $this->poisonBody();
        $wireMessage = $this->captureRefusal(
            fn (): array => IndexStore::decodeBlockFileBlob($envelope, $this->sourceFile),
        );
        $this->assertNotNull($wireMessage, 'the wire screen must refuse the poison');

        $this->forgeEntry($envelope, self::LIVE_VERSION, 'cfg-forge');
        $store = new IndexStore($this->cacheDir, 'cfg-forge');
        $diskMessage = $this->captureRefusal(fn (): mixed => $store->load($this->sourceFile));
        $this->assertNotNull($diskMessage, 'the load arm must refuse the poison');

        $this->assertSame($this->grammarTail($diskMessage), $this->grammarTail($wireMessage),
            'refusal grammar byte-identical between the wire screen and the load arm');
        $this->assertStringContainsString('a "stdClass" object hides inside the decoded graph', $wireMessage);
    }

    public function testDecodeScreenShapeRefusalsAreLoud(): void
    {
        // The screen never serves unchecked data and never degrades a
        // structural breach into a silent skip: every shape error throws.
        $cases = [
            'non-string row field' => [null, 'the received bytes carry no prefix'],
            'bare payload smuggled as envelope' => [serialize(['blocks' => []]), 'the received bytes carry no prefix'],
            'prefix with junk body' => [Framing::BLOCK_FILE_PREFIX . 'not-serialized', 'failed to decode'],
            'foreign section' => [Framing::BLOCK_FILE_PREFIX . serialize(['written-by-something-else' => true]), 'carries no "blocks" section'],
            'blocks section not a list' => [Framing::BLOCK_FILE_PREFIX . serialize(['blocks' => 'x']), 'not a list'],
            'non-block element' => [Framing::BLOCK_FILE_PREFIX . serialize(['blocks' => ['string-not-a-block']]), 'not a Block snapshot'],
        ];
        foreach ($cases as $label => [$bytes, $needle]) {
            $message = $this->captureRefusal(fn (): array => IndexStore::decodeBlockFileBlob($bytes, '/wired/context.php'));
            $this->assertNotNull($message, "shape breach must throw ({$label})");
            $this->assertStringContainsString('refusing corrupt block-index cache entry', (string) $message, $label);
            $this->assertStringContainsString($needle, (string) $message, $label);
        }
    }

    public function testDecodeScreenServesTheHonestEnvelope(): void
    {
        $blocks = $this->extract();
        $decoded = IndexStore::decodeBlockFileBlob(Framing::encodeBlockFilePayload($blocks), $this->sourceFile);
        $this->assertCount(count($blocks), $decoded);
        $this->assertSame(serialize($blocks), serialize($decoded), 'the screen round-trips honest bytes exactly');
    }

    // ------------------------------------------------------------------
    // the once-bust: pre-sh-27 stores are never mis-read
    // ------------------------------------------------------------------

    public function testPreSh27StoreMissesCleanlyAndProbesCold(): void
    {
        $blocks = $this->extract();
        // The historic disk shape verbatim: bare serialize under the v6
        // parser stamp. sh-27 moved the epoch; this entry must miss like
        // any stale entry — never decode, never poison the run.
        $this->forgeEntry(serialize(['blocks' => $blocks]), self::PRE_SH27_VERSION, 'cfg-pff');

        $store = new IndexStore($this->cacheDir, 'cfg-pff');
        $this->assertNull($store->load($this->sourceFile), 'a pre-sh-27 snapshot must miss, never mis-read');
        $this->assertSame(['v' => 'cold'], $store->probe($this->sourceFile), 'the probe lane reports the stale epoch cold');

        // And the bust is once-per-entry: the reprocess rewrites the slot.
        $store->save($this->sourceFile, $blocks);
        $healed = $store->load($this->sourceFile);
        $this->assertNotNull($healed, 'the new-shape write serves again');
        $this->assertCount(count($blocks), $healed);
    }

    public function testBarePayloadUnderLiveHeaderStillFollowsTheHistoricChain(): void
    {
        // Every shell-S12/S19 forge pin (IndexStoreTest, CacheLoadGateTest,
        // ClusterCacheTest twin) plants BARE payloads under a live header.
        // The load arm must keep screening them with the original grammar —
        // the envelope unwrap is additive, never a re-route.
        $this->forgeEntry($this->poisonBody(), self::LIVE_VERSION, 'cfg-forge');
        $store = new IndexStore($this->cacheDir, 'cfg-forge');
        $message = $this->captureRefusal(fn (): mixed => $store->load($this->sourceFile));
        $this->assertNotNull($message, 'bare poison under a live header still refuses');
        $this->assertStringContainsString('a "stdClass" object hides inside the decoded graph', (string) $message);
    }

    public function testLegacySaveAndReceivedBlobAgreeOnWarmVerdicts(): void
    {
        // Parity arm of the acceptance: the SAME blocks through the legacy
        // mint (save serializes) and through saveBlob (received bytes) land
        // byte-equivalent snapshots; their warm replays are verdict-equal.
        $blocks = $this->extract();
        $blob = Framing::encodeBlockFilePayload($blocks);

        $legacyDir = $this->cacheDir . '/legacy';
        $wireDir = $this->cacheDir . '/wire';
        (new IndexStore($legacyDir, 'cfg-parity'))->save($this->sourceFile, $blocks);
        (new IndexStore($wireDir, 'cfg-parity'))->saveBlob($this->sourceFile, $blob, $blocks);

        $fromLegacy = (new IndexStore($legacyDir, 'cfg-parity'))->load($this->sourceFile);
        $fromWire = (new IndexStore($wireDir, 'cfg-parity'))->load($this->sourceFile);
        $this->assertNotNull($fromLegacy);
        $this->assertNotNull($fromWire);
        $this->assertSame(
            array_map(static fn (Block $b): string => $b->structuralHash, $fromLegacy),
            array_map(static fn (Block $b): string => $b->structuralHash, $fromWire),
            'structural hashes verdict-equal across the two writers',
        );
        $this->assertSame(serialize($fromLegacy), serialize($fromWire), 'the replays are byte-identical graphs');
        $framed = CacheBlob::frame($blob);
        $this->assertSame(
            $framed,
            substr((string) file_get_contents($legacyDir . '/' . sha1($this->sourceFile) . '.idx'), -strlen($framed)),
            'the legacy save mints the identical envelope saveBlob receives on the wire path',
        );
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** @return list<Block> */
    private function extract(): array
    {
        $stmts = (new AstParser())->parseFile($this->sourceFile);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract($this->sourceFile, $stmts);
        $normalizer = new Normalizer('aggressive');
        foreach ($blocks as $b) {
            $normalizer->normalize($b);
            $b->structuralHash = sha1(spl_object_hash($b->canonical));
        }
        return $blocks;
    }

    /** The raw historic wire spelling of the poison: a spelled stdClass header. */
    private function poisonBody(): string
    {
        return serialize(['blocks' => [new \stdClass()]]);
    }

    /**
     * What the screen's unserialize(allowed_classes:false) yields for the
     * poison bytes — the decoded twin the accept walk renders verdicts from.
     *
     * @return list<\__PHP_Incomplete_Class>
     */
    private function decodedPoisonTwin(): array
    {
        $decoded = @unserialize($this->poisonBody(), ['allowed_classes' => false]);
        $this->assertIsArray($decoded);
        /** @var list<\__PHP_Incomplete_Class> $list */
        $list = $decoded['blocks'];
        return $list;
    }

    private function entryPath(): string
    {
        return $this->cacheDir . '/' . sha1($this->sourceFile) . '.idx';
    }

    /** Plant raw entry bytes (header + CacheBlob frame) at the slot. */
    private function forgeEntry(string $payload, string $version, string $configKey): void
    {
        @mkdir($this->cacheDir, 0o775, true);
        $header = "PHPDUP-IDX1\n"
            . 'file_hash:' . sha1_file($this->sourceFile) . "\n"
            . 'parser_version:' . $version . "\n"
            . 'config_key:' . $configKey . "\n"
            . 'source_path_b64:' . base64_encode($this->sourceFile) . "\n\n";
        file_put_contents($this->entryPath(), $header . CacheBlob::frame($payload));
    }

    /** Run a callable that must refuse, returning the message or null. */
    private function captureRefusal(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /** The corrupt() tail after the quoted entry slot (template-normalised). */
    private function grammarTail(string $message): string
    {
        $this->assertMatchesRegularExpression(
            '/^phpdup: refusing corrupt block-index cache entry "[^"]*"/',
            $message,
            'refusals ride the one corrupt() template',
        );
        return substr($message, strpos($message, '": ') + 3);
    }
}
