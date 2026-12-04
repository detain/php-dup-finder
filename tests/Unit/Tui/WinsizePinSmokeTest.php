<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Boot-time smoke for the once-002 vendor-pin cure (once-S112).
 *
 * The sugar-pty PTY-40 "surface honesty" sweep deleted SizeIoctl::query();
 * sugar-core's cure (76c94b2, present from head 743716b) moved the real
 * TIOCGWINSZ ioctl into PosixBackend::queryWinsize(). A stale pin pair
 * (core calling the deleted door) made every ioctl arm inside size() throw
 * an Error that was swallowed to the frozen COLUMNS/LINES fallback - the
 * exact --tui resize-blindness of finding php-dup-finder-once-002.
 *
 * These tests are a pin-consistency watchdog for the composer pair, not a
 * phpdup-source contract: they go red the moment the two vendored trees
 * disagree about who answers the size ioctl, and green when the root pin
 * resolves to the pair that agrees (owner composer re-sync / CI install).
 */
final class WinsizePinSmokeTest extends TestCase
{
    /**
     * Static half: whenever the pty door is closed, the core consumer must
     * route through the migrated equivalent - never reference the deleted
     * SizeIoctl::query(), whose Error would be swallowed by size().
     */
    public function testVendorPairAgreesOnTheWinsizeDoor(): void
    {
        if (!class_exists(\SugarCraft\Pty\SizeIoctl::class) || !class_exists(\SugarCraft\Core\Util\Tty\PosixBackend::class)) {
            $this->markTestSkipped('SugarCraft pty/core vendor trees not resolvable under this autoloader.');
        }

        $ptyHasQuery = method_exists(\SugarCraft\Pty\SizeIoctl::class, 'query');
        if ($ptyHasQuery) {
            $this->assertTrue($ptyHasQuery, 'Un-pinned era: pty still exposes SizeIoctl::query(); pair cannot be split.');
            return;
        }

        $coreSource = (string) file_get_contents(
            (new ReflectionClass(\SugarCraft\Core\Util\Tty\PosixBackend::class))->getFileName()
        );

        self::assertMatchesRegularExpression(
            '/function\s+queryWinsize\s*\(/',
            $coreSource,
            'sugar-pty PTY-40 deleted SizeIoctl::query() - the vendored sugar-core pin must expose the migrated PosixBackend::queryWinsize() door (76c94b2+, in dev-master#743716b). Bump the sugarcraft/sugar-core pin; see once-S112.'
        );

        // Comment prose legitimately memorialises the deleted door (the
        // cure's docblocks quote it); only a live call site can swallow an
        // Error, so blank every comment-leading line before matching.
        $codeOnly = (string) preg_replace('/^(\s*(\/\/|\*|\/\*)).*$/m', '', $coreSource);

        self::assertDoesNotMatchRegularExpression(
            '/SizeIoctl::query\s*\(/',
            $codeOnly,
            'The vendored sugar-core still calls the deleted SugarCraft\\Pty\\SizeIoctl::query() - the cross-package Error is swallowed in size() and the TUI falls back to the frozen COLUMNS/LINES env arm (finding once-002). Vendor tree is stale relative to the composer.json pin; run the owner composer re-sync.'
        );
    }

    /**
     * Dynamic half: on a real kernel pty the pinned pair must ANSWER live
     * resizes through sugar-core's tty surface - a frozen env fallback
     * never sees the parent's resize and fails the ordering assertion.
     */
    public function testBootSizeTracksLivePtyResize(): void
    {
        if (!function_exists('pcntl_fork') || !extension_loaded('ffi') || !class_exists(\SugarCraft\Pty\Posix\PosixPtySystem::class)) {
            $this->markTestSkipped('Kernel-pty probe needs pcntl + ffi and the sugar-pty PosixPtySystem.');
        }

        $system = new \SugarCraft\Pty\Posix\PosixPtySystem();
        $pair = $system->open(40, 14);
        $master = $pair->master();

        // A real file, not php://temp: forked file handles share one offset,
        // so interleaved append-writes would clobber each other's rows.
        $logPath = sys_get_temp_dir() . '/phpdup-winsize-smoke-' . getmypid() . '.txt';
        @unlink($logPath);

        $slavePath = $pair->slavePath();
        $pid = pcntl_fork();
        if ($pid === 0) {
            $out = fopen($logPath, 'a');
            $stream = $out === false ? false : fopen($slavePath, 'a+');
            if ($stream === false || $out === false) {
                exit(1);
            }
            $backend = new \SugarCraft\Core\Util\Tty\PosixBackend($stream);
            for ($i = 0; $i < 15; $i++) {
                $size = $backend->size();
                fwrite($out, sprintf("%dx%d\n", $size['cols'], $size['rows']));
                fflush($out);
                usleep(350000);
            }
            exit(0);
        }

        usleep(1200000);   // t~1.2: "terminal emulator" grows the pane
        $master->resize(76, 18);
        usleep(1600000);   // t~2.8: and shrinks it back
        $master->resize(40, 14);

        pcntl_waitpid($pid, $status);

        $sizes = array_values(array_filter(array_map(
            'trim',
            file($logPath, FILE_IGNORE_NEW_LINES) ?: []
        )));
        @unlink($logPath);

        self::assertNotEmpty($sizes, 'Forked size-poll child produced no readings.');

        $grew = array_keys($sizes, '76x18', true);
        self::assertNotEmpty(
            $grew,
            'size() never observed the live 76x18 resize on a kernel pty - the ioctl arm is dead and the frozen env fallback is answering (finding once-002). Readings: ' . implode(',', $sizes)
        );

        $afterShrink = array_slice($sizes, (int) end($grew) + 1);
        self::assertContains(
            '40x14',
            $afterShrink,
            'size() did not settle back to the post-resize 40x14 geometry in order. Readings: ' . implode(',', $sizes)
        );
    }
}
