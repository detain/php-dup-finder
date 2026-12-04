<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use Phpdup\Server\AnalysisWorker;
use PHPUnit\Framework\TestCase;

/**
 * once-S73 (php-dup-finder-once-146): the worker socket must be PRIVATE
 * AT BIRTH, not made private after the fact.
 *
 * The finding's manual-spawn shape: setupSocket() bound under the
 * caller's umask and only tightened with a post-bind chmod, so a shell
 * with a permissive mask (anything umask 0-style) materialised the
 * socket group/world-writable for the whole bind→chmod window — a race
 * the daemon path never exposed because ServeCommand's spawn belt
 * (shell-S39) already ran the child under umask 0177. The cure sits at
 * the real bind site (bin/phpdup-worker itself has no bind sites):
 * AnalysisWorker::bindPrivateSocket() wraps stream_socket_server() in a
 * finally-guarded umask(0o177), and assertSocketPrivate() re-reads the
 * mode off the disk and refuses to serve unless it is exactly 0600.
 *
 * Pins (mutation-honest pairing of the birthright leg and the stat leg):
 *  - the raw bind under a hostile umask really does leak the window —
 *    the 0600-at-birth claim is non-vacuous on this filesystem;
 *  - bindPrivateSocket() under that same hostile umask creates 0600
 *    WITHOUT any chmod (stat before the belt), and restores the caller's
 *    umask exactly;
 *  - the full setupSocket() leaves exactly 0600 on disk;
 *  - a simulated post-bind mode leak trips assertSocketPrivate() loudly.
 */
final class AnalysisWorkerSocketModeTest extends TestCase
{
    /** @var list<string> socket paths created by a test */
    private array $paths = [];

    /** @var list<string> result dirs created by a test */
    private array $dirs = [];

    /** @var list<resource> bound streams to close after each test */
    private array $streams = [];

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            @fclose($stream);
        }
        $this->streams = [];
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        $this->paths = [];
        foreach ($this->dirs as $dir) {
            @rmdir($dir);
        }
        $this->dirs = [];
    }

    private function makeSocketPath(): string
    {
        $this->paths[] = $path = sys_get_temp_dir() . '/phpdup-once-s73-' . uniqid() . '.sock';
        return $path;
    }

    private function makeWorker(string $socketPath): AnalysisWorker
    {
        $this->dirs[] = $resultDir = sys_get_temp_dir() . '/phpdup-once-s73-' . uniqid() . '-results';
        mkdir($resultDir, 0700);
        return new AnalysisWorker($socketPath, $resultDir);
    }

    /**
     * Invoke one of the two bind seams or the stat check by name — same
     * posture as AnalysisWorkerTest driving handleClient(): the bind site
     * is private to the class and the belt must not widen its surface.
     */
    private function drive(AnalysisWorker $worker, string $method): void
    {
        (new \ReflectionMethod(AnalysisWorker::class, $method))->invoke($worker);
    }

    /** The bound server stream a seam stored on the worker (for cleanup). */
    private function boundStream(AnalysisWorker $worker)
    {
        $stream = (new \ReflectionProperty(AnalysisWorker::class, 'socket'))->getValue($worker);
        $this->assertIsResource($stream);
        $this->streams[] = $stream;
        return $stream;
    }

    /**
     * Permission bits off the disk, deliberately independent of the
     * umask-dependent creation path (same oracle style as the on-disk
     * size checks in AnalysisWorkerTest's publish leg).
     */
    private function diskMode(string $path): int
    {
        clearstatcache(true, $path);
        $mode = @fileperms($path);
        $this->assertNotFalse($mode, "socket {$path} must exist to read its mode");
        return $mode & 0o777;
    }

    /** Skip when the environment cannot bind a unix socket at all. */
    private function requireUnixSocketSupport(): void
    {
        $path = $this->makeSocketPath();
        $probe = @stream_socket_server('unix://' . $path, $errno, $errstr);
        if ($probe === false) {
            $this->markTestSkipped("cannot bind a unix socket on this host: {$errstr}");
        }
        // Fully release the probe: the seams under test bind THIS path
        // themselves, and a leftover listener would (correctly) trip the
        // refuse-to-steal reclaim leg instead of the pin being driven.
        fclose($probe);
        unlink($path);
    }

    /**
     * The finding's premise as a pin: on THIS filesystem a raw bind
     * under a permissive umask really does materialise group/world bits,
     * so the 0600-at-birth assertions below are not artifacts of an
     * inherited mask.
     */
    public function testRawBindUnderHostileUmaskLeaksTheWindow(): void
    {
        $path = $this->makeSocketPath();

        $restore = umask(0o000);
        try {
            $probe = @stream_socket_server('unix://' . $path, $errno, $errstr);
            if ($probe === false) {
                $this->markTestSkipped("cannot bind a unix socket on this host: {$errstr}");
            }
            $this->streams[] = $probe;

            $this->assertSame(0o777, $this->diskMode($path));
        } finally {
            umask($restore);
        }
    }

    /**
     * The birthright leg: bindPrivateSocket() alone (no belt chmod runs
     * inside it) leaves an inode that is already exactly 0600 under a
     * hostile umask, and hands the caller's umask back untouched.
     */
    public function testBindPrivateSocketIsPrivateAtBirthAndRestoresUmask(): void
    {
        $this->requireUnixSocketSupport();
        $path = $this->makeSocketPath();
        $worker = $this->makeWorker($path);

        $restore = umask(0o000);
        try {
            $this->drive($worker, 'bindPrivateSocket');
            $this->boundStream($worker);

            // Stat BEFORE any belt chmod: the window once-S73 closes is
            // this exact moment, so the mode here must already be 0600.
            $this->assertSame(0o600, $this->diskMode($path));

            // The finally-guard handed back what it was given: the value
            // the NEXT umask() call observes is still the hostile mask.
            $this->assertSame(0o000, umask($restore));
        } finally {
            umask($restore);
        }
    }

    /**
     * The composed path (probe-reclaim → birthright bind → belt chmod →
     * stat assert) ends with the on-disk mode exactly 0600 even under a
     * restrictive mask — every leg holds its own contract.
     */
    public function testSetupSocketLeavesSocketModeExactlyOwnerOnly(): void
    {
        $this->requireUnixSocketSupport();
        $path = $this->makeSocketPath();
        $worker = $this->makeWorker($path);

        $restore = umask(0o022);
        try {
            $this->drive($worker, 'setupSocket');
            $this->boundStream($worker);
            $this->assertSame(0o600, $this->diskMode($path));
        } finally {
            umask($restore);
        }
    }

    /**
     * The stat leg is load-bearing on its own: a mode that leaks after
     * the belt (external chmod, filesystem oddity) must trip the
     * refuse-to-serve check loudly — the belt's return value is not the
     * acceptance criterion, the disk is.
     */
    public function testAssertSocketPrivateRefusesToServeAfterModeLeak(): void
    {
        $this->requireUnixSocketSupport();
        $path = $this->makeSocketPath();
        $worker = $this->makeWorker($path);

        $restore = umask(0o022);
        try {
            $this->drive($worker, 'setupSocket');
            $this->boundStream($worker);

            $this->assertTrue(chmod($path, 0o644), 'simulated leak must be installable');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('not owner-only after bind');
            $this->drive($worker, 'assertSocketPrivate');
        } finally {
            umask($restore);
        }
    }
}
