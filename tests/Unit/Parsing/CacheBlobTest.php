<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Parsing;

use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\Framing;
use PHPUnit\Framework\TestCase;

/**
 * engine-S16 (engine-018): read() admits on the STAT, never on the
 * buffered bytes — a planted blob past {@see CacheBlob::MAX_BLOB_BYTES}
 * is refused without allocating it, mirroring how the forked-wire drain
 * (Framing/WorkerPool) refuses an announced length before buffering.
 */
final class CacheBlobTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup-blob-' . uniqid('', true);
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testCapIsTheWireCap(): void
    {
        // One-truth doctrine (once-S166/UP-07): the disk admission
        // ceiling IS the frame ceiling — no second number to drift.
        self::assertSame(Framing::MAX_FRAME_BYTES, CacheBlob::MAX_BLOB_BYTES);
    }

    public function testGiantFrameValidBlobIsRefusedBySizeNotByShape(): void
    {
        $file = $this->dir . '/giant.cache';
        // A genuinely valid frame (so the pre-step code would have read
        // it successfully after slurping the whole thing): payload at the
        // cap, framed total is cap + header > cap.
        $payload = str_repeat('A', Framing::MAX_FRAME_BYTES);
        $framed = CacheBlob::frame($payload);
        self::assertGreaterThan(CacheBlob::MAX_BLOB_BYTES, strlen($framed));
        file_put_contents($file, $framed);

        self::assertNull(CacheBlob::read($file));
        // The blob itself framables fine — proof the refusal is the
        // size admission, not the integrity screen.
        self::assertNotNull(CacheBlob::unframe($framed));
    }

    public function testSparseTruncatedGiantIsRefusedWithoutBuffering(): void
    {
        $file = $this->dir . '/sparse.cache';
        $handle = fopen($file, 'wb');
        self::assertIsResource($handle);
        // 4 GiB sparse: no data blocks allocated, stat-only admission.
        self::assertTrue(ftruncate($handle, 4 * 1024 * 1024 * 1024));
        fclose($handle);

        $before = memory_get_usage();
        self::assertNull(CacheBlob::read($file));
        $after = memory_get_usage();
        // Refusing must not buffer: a slurp attempt would have needed a
        // gigabyte-scale allocation (and tripped the memory limit).
        self::assertLessThan(1024 * 1024, $after - $before);
    }

    public function testExactlyAtCapBlobStillReads(): void
    {
        $file = $this->dir . '/exact.cache';
        // Header '16777207:' is 9 chars -> framed total is exactly the cap.
        $payload = str_repeat('B', Framing::MAX_FRAME_BYTES - 9);
        $framed = CacheBlob::frame($payload);
        self::assertSame(CacheBlob::MAX_BLOB_BYTES, strlen($framed));
        file_put_contents($file, $framed);

        self::assertSame($payload, CacheBlob::read($file));
    }

    public function testOneBytePastCapBlobIsRefused(): void
    {
        $file = $this->dir . '/over.cache';
        // Header '16777208:' is 9 chars -> framed total is cap + 1.
        $payload = str_repeat('C', Framing::MAX_FRAME_BYTES - 8);
        $framed = CacheBlob::frame($payload);
        self::assertSame(CacheBlob::MAX_BLOB_BYTES + 1, strlen($framed));
        file_put_contents($file, $framed);

        self::assertNull(CacheBlob::read($file));
    }

    public function testSmallBlobRoundTripIsUnchanged(): void
    {
        $file = $this->dir . '/small.cache';
        file_put_contents($file, CacheBlob::frame('hello'));

        self::assertSame('hello', CacheBlob::read($file));
    }

    public function testMissingFileStillReturnsNull(): void
    {
        self::assertNull(CacheBlob::read($this->dir . '/absent.cache'));
    }
}
