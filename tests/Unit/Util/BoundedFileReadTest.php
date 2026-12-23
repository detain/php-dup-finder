<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\BoundedFileRead;
use Phpdup\Util\BoundedReadResult;

/**
 * shell-007 — the bounded manifest-read venue shared by the two
 * repo-label doors. Boundary arms (exactly-at-cap admits, cap+1
 * refuses), the distinguishable failure legs, and the memory-bounded
 * posture the finding demanded (a giant plant is refused on its stat,
 * never absorbed). The doors' own budget notes (pinned in
 * RepoLabelsTest/VendorMarkerTest) ride these three outcomes.
 */
final class BoundedFileReadTest extends TestCase
{
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $path) {
            @chmod($path, 0o644);
            @unlink($path);
        }
        $this->tmpFiles = [];
    }

    public function testSmallFileReadsWholeByteIdentically(): void
    {
        $path = $this->tmpFile('{"name":"belt/small","x":"' . str_repeat('y', 4096) . '"}');

        $read = BoundedFileRead::readManifest($path);

        self::assertTrue($read->ok());
        self::assertSame('', $read->failedLeg);
        self::assertSame(file_get_contents($path), $read->contents, 'admitted bytes are the whole file, byte-identical');
    }

    public function testExactlyAtTheCeilingIsAdmitted(): void
    {
        // The cap is `size > MAX`, not `>=`: a file of exactly
        // MAX_MANIFEST_BYTES still rides the read leg.
        $path = $this->tmpFile(str_repeat('a', BoundedFileRead::MAX_MANIFEST_BYTES));

        $read = BoundedFileRead::readManifest($path);

        self::assertTrue($read->ok(), 'exactly-at-cap admits — the boundary is the door contract');
        self::assertSame(BoundedFileRead::MAX_MANIFEST_BYTES, strlen($read->contents));
    }

    public function testOneByteOverTheCeilingIsRefusedOnItsStat(): void
    {
        $path = $this->tmpFile(str_repeat('a', BoundedFileRead::MAX_MANIFEST_BYTES + 1));

        $before = memory_get_usage();
        $read   = BoundedFileRead::readManifest($path);
        $delta  = memory_get_usage() - $before;

        self::assertFalse($read->ok());
        self::assertSame(BoundedReadResult::LEG_BUDGET, $read->failedLeg);
        self::assertSame('', $read->contents, 'an over-budget file is not present to the caller — never half-read');
        self::assertLessThan(1_000_000, $delta, 'the refusal allocates, it does not absorb');
    }

    public function testMultiMegabytePlantRefusedWithoutAbsorption(): void
    {
        // The finding's shape in miniature: a 3 MiB manifest (a real
        // door would once have slurped it whole). Cap exceeded → the
        // live heap never grows anywhere near the plant's size.
        $pad  = str_repeat('x', 3 * 1024 * 1024);
        $path = $this->tmpFile((string) json_encode(['name' => 'belt/huge', 'description' => $pad]));
        unset($pad);

        $before = memory_get_usage();
        $read   = BoundedFileRead::readManifest($path);
        $delta  = memory_get_usage() - $before;

        self::assertSame(BoundedReadResult::LEG_BUDGET, $read->failedLeg);
        self::assertLessThan(100_000, $delta);
    }

    public function testMissingPathRefusesThroughTheStatLeg(): void
    {
        // The race the doors cannot pre-gate away (is_file said yes,
        // the file said otherwise): an honest refusal leg, never a
        // warning, never a throw.
        $read = BoundedFileRead::readManifest($this->tmpPath());

        self::assertFalse($read->ok());
        self::assertSame(BoundedReadResult::LEG_STAT, $read->failedLeg);
    }

    public function testUnreadableFileRefusesThroughTheReadLeg(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('chmod-000 is not a gate for root');
        }
        $path = $this->tmpFile('{"name":"belt/locked"}');
        chmod($path, 0o000);

        $read = BoundedFileRead::readManifest($path);

        self::assertFalse($read->ok());
        // stat answers fine for a 0o000 file (only the dir needs
        // traversal), the stream leg owns the refusal — the door
        // renders it with its historical "unreadable" sentence.
        self::assertSame(BoundedReadResult::LEG_READ, $read->failedLeg);
    }

    public function testBothManifestDoorsShareTheOneCeilingConstant(): void
    {
        // Belt for "one number, two call sites": the venue exposes the
        // cap as internal truth (no CLI knob anywhere) and it stays the
        // documented 2 MiB the doors' notes interpolate.
        self::assertSame(2 * 1024 * 1024, BoundedFileRead::MAX_MANIFEST_BYTES);

        $reflection = new \ReflectionClass(BoundedFileRead::class);
        $publicNames = array_map(
            static fn (\ReflectionClassConstant $c): string => $c->getName(),
            $reflection->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC),
        );
        self::assertSame(['MAX_MANIFEST_BYTES'], $publicNames, 'the venue ships exactly one public constant — the shared ceiling');
    }

    private function tmpPath(): string
    {
        return sys_get_temp_dir() . '/phpdup-boundedread-' . getmypid() . '-' . bin2hex(random_bytes(4));
    }

    private function tmpFile(string $bytes): string
    {
        $path = $this->tmpPath();
        file_put_contents($path, $bytes);
        $this->tmpFiles[] = $path;
        return $path;
    }
}
