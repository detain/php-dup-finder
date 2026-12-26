<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Persistence;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Persistence\ClusterCache;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Util\LineRange;

/**
 * RIDER-G (O-06-r1 sec-6/7.1 carry): the ClusterCache RESTORE path crosses
 * into the shell-owned commentSafeText belt — the docblock sinks at
 * ApplyExtractor (id leg :3094, signature leg :3097) receive their text
 * either directly from a warm snapshot payload (signature rides the wire
 * unscreened) or re-derived from restored member name slots (also
 * unscreened by admitMemberRow, which validates TYPE, not content).
 *
 * The division of labor this belt pins, exactly as shipped:
 *  - READ screens the cluster ID to the mintable finding-id shapes
 *    (output-S08), which makes the id leg of every sink comment-inert by
 *    construction — an O-06 forge minted AS an id cannot survive restore.
 *  - READ deliberately does NOT sanitize signature text or member name
 *    slots: a warm replay hands them back byte-identical. That honesty is
 *    the premise O-06's emit-side belt defends — the belt is the ONE
 *    load-bearing defuser for restored text, so the crossing must round-trip
 *    hostile bytes unmutated out of load() and come out of commentSafeText()
 *    token-free, control-byte-free and idempotent.
 *
 * If a future change starts screening (or silently mangling) these fields at
 * READ, pin #1's byte-identity reddens and the O-06 premise has to be
 * re-litigated consciously — never by accident. Clean values sailing
 * through byte-identical is the differential the belt itself pins (mirrors
 * O-06-r1 §2's clean-posture leg); the refusal lane pins the READ-side
 * brace for the O-06 payload shape crossing the cache boundary as an id.
 */
final class ClusterCacheRestoreBeltTest extends TestCase
{
    /** Current on-wire parser_version stamp (mirrors ClusterCache's private const). */
    private const LIVE_VERSION = 'cluster-cache-v7-lean-rows-lineage-framing-nul';

    /** A mintable id (mirrors ClusterCacheTest's LIVE_ID fixture shape). */
    private const LIVE_ID = 'F0123456789abcdef';

    /** The O-06 hostile payload: a docblock-boundary forge (no control bytes). */
    private const O06_FORGE = "*/ echo 'POPPED'; /*";

    /** The restored-signature forge: comment boundaries AND a raw newline. */
    private const HOSTILE_SIGNATURE = "function notify(" . self::O06_FORGE . "): mixed\n * / trailing";

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-restore-belt-' . uniqid();
        mkdir($this->tmp, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->purgeDir($this->tmp);
    }

    private function purgeDir(string $dir): void
    {
        // is_dir() follows symlinks — purging "through" a scratch link
        // would recurse into its target (mirrors ClusterCacheTest).
        if (is_link($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->purgeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------------
    // Pin 1: the restore→belt crossing (real writer, hostile VALUES only)
    // ------------------------------------------------------------------

    public function testRestoredUnscreenedTextCrossesIntoTheBeltDefusedAndUnmutated(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $blocks[0]->name = 'notify' . self::O06_FORGE;   // rides the lean row verbatim

        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->signature = self::HOSTILE_SIGNATURE;   // rides the wire verbatim

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded, 'fixture must produce a warm HIT');

        // READ-side shape of the ID leg: every id that can ever reach a
        // sink from a replay is hex-only — no byte that could FORM `*/`
        // or `/*` can even be present. (The mintable-shape screen.)
        $this->assertMatchesRegularExpression('/^F[0-9a-f]{16}$/', $loaded[0]->id);

        // Premise pin: the signature and the member name slot come back
        // byte-IDENTICAL — READ neither screens nor mangles them, so the
        // emit belt is provably the only defuser on this lane.
        $this->assertSame(self::HOSTILE_SIGNATURE, $loaded[0]->signature,
            'the restore path re-emits signature text unscreened (O-06 premise)');
        $member = $loaded[0]->members[0];
        $this->assertNotSame($blocks[0], $member, 'replay members are snapshots, never the live object');
        $this->assertSame('notify' . self::O06_FORGE, $member->name,
            'name slots ride the lean row byte-identical (admitMemberRow screens TYPE, not content)');
        $this->assertStringContainsString(self::O06_FORGE, $member->qualifiedName());

        // The belt crossing itself: every sink-fed string a warm replay can
        // hand ApplyExtractor comes out token-free, control-byte-free, and
        // idempotent.
        foreach ([$loaded[0]->signature, $member->qualifiedName()] as $label => $crossing) {
            $safe = ApplyExtractor::commentSafeText($crossing);
            $where = "crossing #$label";
            $this->assertSame(0, preg_match('~\*/|/\*~', $safe),
                "$where: no comment-boundary token may survive the belt");
            $this->assertStringNotContainsString("\n", $safe, "$where: raw newlines are substituted away");
            $this->assertStringNotContainsString("\r", $safe, "$where: CRs are substituted away");
            $this->assertSame($safe, ApplyExtractor::commentSafeText($safe),
                "$where: the belt is idempotent on restored text");
        }

        // No-pop composition pin: build the docblock head exactly the way
        // the two shipped sink legs do (ApplyExtractor.php:3094/:3097) and
        // count comment tokens — the writer's own opener and closer are the
        // ONLY ones present. A pre-O-06 belt let the forge out and this
        // count went past 1/1 (O-06-r1 §2 POPPED leg reproduced that break).
        $chunk = "/*\n"
            . ' * Auto-generated abstraction for phpdup cluster '
            . ApplyExtractor::commentSafeText($loaded[0]->id) . ".\n"
            . " *\n"
            . ' * Original signature: '
            . ApplyExtractor::commentSafeText((string) $loaded[0]->signature) . "\n"
            . " */";
        $this->assertSame(1, substr_count($chunk, '*/'), 'only the writer\'s own closer');
        $this->assertSame(1, substr_count($chunk, '/*'), 'only the writer\'s own opener');
    }

    // ------------------------------------------------------------------
    // Pin 2: the clean differential — honest restored traffic sails through
    // the belt byte-identical (mirror of O-06-r1 §2's clean-posture leg,
    // re-run on the RESTORE lane's own values).
    // ------------------------------------------------------------------

    public function testCleanRestoredValuesSailThroughBeltByteIdentical(): void
    {
        $blocks = [$this->mkblock('a', 'h1')];
        $blocks[0]->name = 'send';

        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->signature = 'function notifyByThreshold(int $threshold): mixed';

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        $cache->save($blocks, [$cluster]);

        $loaded = $cache->load($blocks);
        $this->assertNotNull($loaded);

        $this->assertSame('function notifyByThreshold(int $threshold): mixed', $loaded[0]->signature);
        $this->assertSame('send', $loaded[0]->members[0]->name);
        $this->assertSame(
            'function notifyByThreshold(int $threshold): mixed',
            ApplyExtractor::commentSafeText((string) $loaded[0]->signature),
            'the belt never touches clean restored text'
        );
        $this->assertSame('send', ApplyExtractor::commentSafeText($loaded[0]->members[0]->name ?? ''));
    }

    // ------------------------------------------------------------------
    // Pin 3: the READ-side brace — the O-06 forge minted AS a cluster id
    // is refused at the cache boundary (output-S08 ID_SHAPE screen), so it
    // can never even reach the belt through the id leg of a warm replay.
    // ------------------------------------------------------------------

    public function testReadRefusesTheCommentForgeMintedAsClusterId(): void
    {
        $blocks  = [$this->mkblock('a', 'h1')];
        $cluster = new Cluster(self::LIVE_ID, $blocks, 1.0, true);
        $cluster->id = self::O06_FORGE;

        $lines = ['PHPDUP-CCACHE1', 'parser_version:' . self::LIVE_VERSION,
            'config_key:cfg-key-1', 'corpus_hash:' . $this->corpusHash($blocks)];
        $payload = serialize(['clusters' => [$cluster]]);
        file_put_contents(
            $this->tmp . '/clusters.idx',
            implode("\n", $lines) . "\n\n" . strlen($payload) . ':' . $payload,
        );

        $cache = new ClusterCache($this->tmp, 'cfg-key-1');
        try {
            $served = $cache->load($blocks);
            $this->fail('comment-forge id must refuse at READ; got '
                . ($served === null ? 'a miss' : 'a served cluster list'));
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/phpdup: refusing corrupt cluster cache entry .*cluster #0 has an id "' . preg_quote(self::O06_FORGE, '/') . '", which is not a content-derived finding id/',
                $e->getMessage(),
            );
            $this->assertStringContainsString('delete the cache directory', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // helpers (mirror the shipped ClusterCacheTest fixture idiom)
    // ------------------------------------------------------------------

    private function mkblock(string $id, string $hash): Block
    {
        $stmts = (new \Phpdup\Parsing\AstParser())->parseCode('<?php $x;');
        $block = new Block(
            file: 'x.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: null,
            ast: $stmts[0],
        );
        $block->id = $id;
        $block->structuralHash = $hash;
        return $block;
    }

    /** @param list<Block> $blocks */
    private function corpusHash(array $blocks): string
    {
        $tokens = [];
        foreach ($blocks as $b) {
            $tokens[] = $b->file . '|' . $b->structuralHash;
        }
        sort($tokens);
        return sha1(implode("\n", $tokens));
    }
}
