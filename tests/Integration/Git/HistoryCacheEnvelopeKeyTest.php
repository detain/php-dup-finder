<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S41 (fixes roster-010) — the blame key's THIRD leg: the envelope
 * scope digest. A run map answers only for the blame window it was
 * captured under; the store-and-verify posture of roster-S35 composes
 * with it (this widens the mint, it replaces nothing), and the legacy
 * two-leg domain stays byte-identical so every pre-S41 name, payload and
 * caller replays exactly as before.
 */
final class HistoryCacheEnvelopeKeyTest extends TestCase
{
    private string $cacheBase = '';

    private const HEAD = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    protected function setUp(): void
    {
        $this->cacheBase = '/dev/shm/phpdup_s41_key_' . uniqid('c', true);
        mkdir($this->cacheBase, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->cacheBase, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($this->cacheBase);
    }

    private function cache(): HistoryCache
    {
        return new HistoryCache($this->cacheBase);
    }

    /** @param list<array{start: int, count: int, sha: string|null}> $runs */
    private function storeScoped(HistoryCache $cache, string $key, array $runs): void
    {
        $sha = str_repeat('be', 20);
        $cache->storeBlame(
            $key,
            self::HEAD,
            'src/A.php',
            sha1('<?php // A.php' . "\n"),
            $runs,
            [$sha => ['author' => 'A', 'time' => 5, 'msg' => 'm']],
            ['src/Old.php'],
        );
    }

    private function windowRuns(): array
    {
        return [['start' => 5, 'count' => 4, 'sha' => str_repeat('be', 20)]];
    }

    // ------------------------------------------------------------------ mint

    public function testThreeKeyShapeIsHeadPathAndScope(): void
    {
        $cache  = $this->cache();
        $digest = hash('sha256', '5,8');
        $key    = $cache->blameKey(self::HEAD, '/proj/src/A.php', $digest);
        self::assertSame(
            substr(self::HEAD, 0, 8) . '-' . hash('sha256', '/proj/src/A.php') . '-' . $digest,
            $key,
            'the mint is head8 + path digest + envelope digest, in order',
        );
    }

    public function testTwoArgumentKeyIsByteIdenticalToTheLegacyForm(): void
    {
        $cache = $this->cache();
        self::assertSame(
            substr(self::HEAD, 0, 8) . '-' . hash('sha256', '/proj/src/A.php'),
            $cache->blameKey(self::HEAD, '/proj/src/A.php'),
            'roster-S41 widens the domain optionally — the pre-S41 name is untouched',
        );
    }

    public function testMalformedScopeFailsFastAtTheMint(): void
    {
        $cache = $this->cache();
        $this->expectException(\InvalidArgumentException::class);
        $cache->blameKey(self::HEAD, '/proj/src/A.php', 'not-a-digest');
    }

    public function testSixtyThreeHexScopeFailsFastAtTheMint(): void
    {
        $cache = $this->cache();
        $this->expectException(\InvalidArgumentException::class);
        $cache->blameKey(self::HEAD, '/proj/src/A.php', str_repeat('a', 63));
    }

    // ------------------------------------------------------------------ replay

    public function testScopedEntryRoundTripsUnderItsOwnEnvelopeKey(): void
    {
        $cache  = $this->cache();
        $key    = $cache->blameKey(self::HEAD, '/proj/src/A.php', hash('sha256', '5,8'));
        $this->storeScoped($cache, $key, $this->windowRuns());

        self::assertNotNull(
            $cache->loadBlame($key, self::HEAD, 'src/A.php', sha1('<?php // A.php' . "\n")),
            'the scoped capture answers for its scoped key',
        );
    }

    public function testForeignScopeLegIsASilentMiss(): void
    {
        $cache  = $this->cache();
        $keyA   = $cache->blameKey(self::HEAD, '/proj/src/A.php', hash('sha256', '5,8'));
        $keyB   = $cache->blameKey(self::HEAD, '/proj/src/A.php', hash('sha256', '5,20'));
        $this->storeScoped($cache, $keyA, $this->windowRuns());

        // FORGED-ENVELOPE PIN: copy the scope-A payload under the scope-B
        // name — the answer the envelope never captured must not replay.
        $pathA = $this->cacheBase . '/history/blame/' . $keyA . '.json';
        $pathB = $this->cacheBase . '/history/blame/' . $keyB . '.json';
        self::assertFileExists($pathA);
        copy($pathA, $pathB);

        $reader = $this->cache();
        self::assertNull(
            $reader->loadBlame($keyB, self::HEAD, 'src/A.php', sha1('<?php // A.php' . "\n")),
            'a run map captured under one envelope can never answer another (stale-slice lie refused)',
        );
        self::assertSame([], $reader->replayNotes(), 'the scope leg rides the SILENT chain, like the content leg');
    }

    public function testPayloadWithoutScopeLegRefusesAScopedKeyAndReplaysLegacy(): void
    {
        $cache = $this->cache();
        $key   = $cache->blameKey(self::HEAD, '/proj/src/A.php', hash('sha256', '5,8'));
        $this->storeScoped($cache, $key, $this->windowRuns());

        $path    = $this->cacheBase . '/history/blame/' . $key . '.json';
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);
        unset($decoded['scope']); // hand-strip the leg (the pre-S41 payload shape)
        file_put_contents($path, (string) json_encode($decoded));

        $reader = $this->cache();
        self::assertNull(
            $reader->loadBlame($key, self::HEAD, 'src/A.php', sha1('<?php // A.php' . "\n")),
            'a scopeless payload may not answer a scoped key',
        );

        // And the inverse: a legacy payload under a legacy (two-leg) key
        // still replays — '' compares to ''.
        $legacy = $cache->blameKey(self::HEAD, '/proj/src/A.php');
        $this->storeScoped($cache, $legacy, $this->windowRuns());
        $decodedLegacyPath = $this->cacheBase . '/history/blame/' . $legacy . '.json';
        $dl                = json_decode((string) file_get_contents($decodedLegacyPath), true);
        self::assertSame('', $dl['scope'], 'a whole-file capture carries the empty scope leg');
        self::assertNotNull(
            $this->cache()->loadBlame($legacy, self::HEAD, 'src/A.php', sha1('<?php // A.php' . "\n")),
            'the legacy door stays open, byte-for-byte',
        );
    }

    public function testKeyOutsideTheWidenedDomainStillRefusesAtFenceOne(): void
    {
        $reader = $this->cache();
        $bogus  = self::HEAD . '-' . str_repeat('1', 64) . '-' . str_repeat('2', 64) . '-x';
        self::assertNull(
            $reader->loadBlame($bogus, self::HEAD, 'src/A.php', sha1('x')),
            'a fourth leg is outside the mint — fence 1 keeps its exact note',
        );
        $notes = $reader->replayNotes();
        self::assertNotEmpty($notes);
        self::assertStringContainsString('outside the mint domain', (string) $notes[0]);
    }

    // ------------------------------------------------------------------ growth seam

    public function testGrowthSeamAttributesAndSweepsScopedNames(): void
    {
        // roster-S38 GrowthTest idiom: plant 24 three-leg buckets on an
        // ascending mtime ladder, then publish a 25th head — the sweep
        // must ATTRIBUTE the scoped names (head8 leads the match) and
        // retire the oldest one entirely.
        $dir = $this->cacheBase . '/history/blame';
        mkdir($dir, 0o700, true);
        $sha = str_repeat('be', 20);
        for ($i = 0; $i < 24; $i++) {
            $head8   = sprintf('%08x', $i);
            $key     = $head8 . '-' . hash('sha256', '/proj/src/A.php') . '-' . hash('sha256', '5,8');
            $payload = [
                'v'        => 2,
                'head'     => $head8 . str_repeat('0', 32),
                'rel'      => 'src/A.php',
                'content'  => 'x',
                'scope'    => hash('sha256', '5,8'),
                'runs'     => [['start' => 1, 'count' => 1, 'sha' => $sha]],
                'commits'  => [$sha => ['author' => 'S', 'time' => 1, 'msg' => 'seed']],
                'previous' => [],
            ];
            $file = $dir . '/' . $key . '.json';
            self::assertIsInt(file_put_contents($file, json_encode($payload, JSON_UNESCAPED_SLASHES) ?: ''));
            self::assertTrue(touch($file, 1_700_000_000 + $i * 60));
        }

        $cache = $this->cache();
        $head  = str_repeat('e7', 20);
        $key   = $cache->blameKey($head, '/proj/src/Fresh.php', hash('sha256', '5,8'));
        $cache->storeBlame($key, $head, 'src/Fresh.php', sha1('fresh'), [['start' => 1, 'count' => 1, 'sha' => $sha]], [$sha => ['author' => 'F', 'time' => 9, 'msg' => 'f']], []);

        $entries = array_values(array_filter(scandir($dir) ?: [], static fn (string $f): bool => $f !== '.' && $f !== '..'));
        self::assertContains($key . '.json', $entries, 'the fresh scoped publish survives its own sweep');
        $oldest = glob($dir . '/00000000-*.json') ?: [];
        self::assertSame([], $oldest, 'a three-leg name is attributable to its head8: the oldest bucket retired');
        self::assertGreaterThan(0, count(glob($dir . '/00000017-*.json') ?: []), 'the newest planted bucket sits inside the keep');
        $heads = [];
        foreach ($entries as $entry) {
            if (preg_match('/^([0-9a-f]{8})-/', $entry, $m) === 1) {
                $heads[$m[1]] = true;
            }
        }
        self::assertCount(24, $heads, 'the dir sits back inside the cap with the widened grammar');
    }
}
