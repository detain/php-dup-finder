<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline;

use PHPUnit\Framework\TestCase;
use Phpdup\Pipeline\DebugLogger;
use ReflectionProperty;

/**
 * Regression pins for php-dup-finder-shell-020: a failed fopen left
 * $handle === false, and the destructor passed that false straight to
 * fclose() — a TypeError during shutdown that turned a completed,
 * successful run into exit 255. The destructor must accept every state
 * of the handle machine (null | resource | false) and null the handle
 * after close.
 *
 * And for php-dup-finder-once-199 (once-S90): a mid-run write failure
 * (disk full, lost mount) used to evaporate silently — every later
 * entry dropped with no trace. The logger now surfaces exactly one
 * warning on its error writer and parks itself terminal.
 */
final class DebugLoggerTest extends TestCase
{
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        $this->tmpFiles = [];
    }

    public function testDestructorIsSafeWhenLastOpenFailed(): void
    {
        // Parent directory does not exist: fopen('ab') fails on every platform.
        $logger = new DebugLogger($this->missingDirPath() . '/debug.log');

        // The failed open must surface its warning (PHP's native fopen
        // diagnostic) and park the handle in the false state.
        $warnings = self::captureWarnings(static function () use ($logger): void {
            $logger->append('debug line with an unopenable log path');
        });

        $this->assertNotSame([], $warnings, 'fopen failure warning should surface');
        $this->assertStringContainsString('Failed to open stream', $warnings[0]);
        $this->assertFalse(self::handleState($logger));

        // Pre-fix this raised: TypeError fclose(): Argument #1 ($stream)
        // must be of type resource, false given — during shutdown.
        $logger->__destruct();
        $this->assertNull(self::handleState($logger), 'destructor must null the handle');
    }

    public function testDestructorClosesOpenHandleAndNextAppendReopens(): void
    {
        $path = $this->tmpFile();
        $logger = new DebugLogger($path);

        $logger->append('first');
        $this->assertIsResource(self::handleState($logger));

        // Explicit close: real resource is closed, state returns to null.
        $logger->__destruct();
        $this->assertNull(self::handleState($logger));

        // Total state machine: append after close reopens and keeps writing.
        $logger->append('second');
        $this->assertIsResource(self::handleState($logger));

        unset($logger); // implicit destructor closes the reopened handle.

        $this->assertSame("first\nsecond\n", @file_get_contents($path));
    }

    public function testDestructorIsSafeWhenNeverOpened(): void
    {
        $logger = new DebugLogger($this->tmpFile());
        // No append() call: handle stays null (plain analyze run posture).
        $logger->__destruct();
        $this->assertNull(self::handleState($logger));
    }

    public function testLoggerWithoutPathIsInert(): void
    {
        $logger = new DebugLogger(null);
        $logger->append('ignored');
        $this->assertNull(self::handleState($logger));
        $logger->__destruct(); // double-destruction must also be safe
        $logger->__destruct();
        $this->assertNull(self::handleState($logger));
    }

    // ----- once-S90 / php-dup-finder-once-199 ---------------------------

    /**
     * Hermetic ENOSPC simulation: a userland stream whose write op fails
     * (fwrite -> false). The first failed write must mint exactly ONE
     * warning on the error writer, name the path, and park the logger
     * terminal — later appends neither write nor warn again, and nothing
     * throws out of the logger.
     */
    public function testFailedWriteWarnsOnceAndSelfDisables(): void
    {
        $path = self::registerFailingStream() . '/debug.log';
        $logger = new DebugLogger($path);
        $seam = self::captureErrorStream($logger);

        self::captureWarnings(static function () use ($logger): void {
            $logger->append('entry minted as the disk broke');
        });

        $notice = self::drainNotice($seam);
        $this->assertSame(
            "phpdup: warning: debug log $path write failed — entries may be missing "
                . "(debug logging disabled for the rest of this run)\n",
            $notice,
            'exactly one full warning line naming the path'
        );
        $this->assertFalse(self::handleState($logger), 'failed write must park the handle terminal-false');
        $this->assertSame(1, FailingWriteS90Stream::$attempts, 'exactly one fwrite call before self-disabling');

        // Spam guard: five more appends stay silent — no second warning and
        // (crucially) no further write attempts on the broken stream.
        self::captureWarnings(static function () use ($logger): void {
            for ($i = 0; $i < 5; $i++) {
                $logger->append("entry after the failure #$i");
            }
        });
        $this->assertSame($notice, self::drainNotice($seam), 'later appends must not add warnings');
        $this->assertSame(1, FailingWriteS90Stream::$attempts, 'a self-disabled logger never retries writes');

        $logger->__destruct();
        $this->assertNull(self::handleState($logger), 'destruct on the terminal-false write-failure state stays safe');
    }

    /**
     * The real-kernel counterpart of the simulation above: /dev/full opens
     * fine and fails every write with errno=28 (ENOSPC) — the exact shape
     * the finding names. Gated on availability so non-Linux hosts skip.
     */
    public function testRealEnospcDeviceWarnsOnceThenStaysSilent(): void
    {
        $probe = @fopen('/dev/full', 'ab');
        if (!is_resource($probe)) {
            $this->markTestSkipped('/dev/full is not available on this host');
        }
        fclose($probe);

        $logger = new DebugLogger('/dev/full');
        $seam = self::captureErrorStream($logger);

        self::captureWarnings(static function () use ($logger): void {
            $logger->append('first entry hits the full disk');
            for ($i = 0; $i < 5; $i++) {
                $logger->append("later entry #$i evaporates silently");
            }
        });

        $notice = self::drainNotice($seam);
        $this->assertSame(1, substr_count($notice, 'phpdup: warning:'), 'one warning across a storm of ENOSPC writes');
        $this->assertStringContainsString('debug log /dev/full write failed — entries may be missing', $notice);
        $this->assertFalse(self::handleState($logger));
    }

    /**
     * Happy-path counterweight: successful writes must never touch the
     * warning writer and must keep the handle open.
     */
    public function testSuccessfulWritesStaySilentOnTheErrorWriter(): void
    {
        $path = $this->tmpFile();
        $logger = new DebugLogger($path);
        $seam = self::captureErrorStream($logger);

        $logger->append('one');
        $logger->append('two');

        $this->assertSame('', self::drainNotice($seam), 'healthy writes mint no warning');
        $this->assertIsResource(self::handleState($logger));
        $logger->__destruct();
        $this->assertSame("one\ntwo\n", @file_get_contents($path));
    }

    private static function registerFailingStream(): string
    {
        $scheme = 'phpdups90fail';
        if (!in_array($scheme, stream_get_wrappers(), true)) {
            stream_wrapper_register($scheme, FailingWriteS90Stream::class);
        }
        FailingWriteS90Stream::$attempts = 0;
        return $scheme . '://enospc';
    }

    /**
     * Redirect the write-failure warning into memory and return the buffer,
     * so pins assert on the ACTUAL writer (php://stderr in production, this
     * resource in tests) — the once-S70 capture posture in MlPairClientTest.
     *
     * @return resource
     */
    private static function captureErrorStream(DebugLogger $logger)
    {
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        $prop = new ReflectionProperty(DebugLogger::class, 'errorStream');
        $prop->setValue($logger, $stream);
        return $stream;
    }

    /** @param resource $stream */
    private static function drainNotice($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }

    private function tmpFile(): string
    {
        $path = sys_get_temp_dir() . '/phpdup-s29-' . bin2hex(random_bytes(6)) . '.log';
        $this->tmpFiles[] = $path;
        return $path;
    }

    private function missingDirPath(): string
    {
        return sys_get_temp_dir() . '/phpdup-s29-missing-' . bin2hex(random_bytes(6));
    }

    /** @return resource|false|null */
    private static function handleState(DebugLogger $logger)
    {
        $prop = new ReflectionProperty(DebugLogger::class, 'handle');
        return $prop->getValue($logger);
    }

    /**
     * Run a callback with PHP warnings collected instead of emitted — keeps
     * the run hermetic under phpunit.xml's failOnWarning="true" while still
     * asserting the warning is raised.
     *
     * @return list<string>
     */
    private static function captureWarnings(callable $fn): array
    {
        $collected = [];
        set_error_handler(static function (int $severity, string $message) use (&$collected): bool {
            $collected[] = $message;
            return true;
        });
        try {
            $fn();
        } finally {
            restore_error_handler();
        }
        return $collected;
    }
}

/**
 * Userland stream whose write op always fails (returns -1 — the stream
 * layer surfaces that as fwrite() === false, once, without retrying).
 * This is the hermetic ENOSPC/lost-mount simulator for the once-S90
 * pins: the open succeeds (admission-shaped), every byte later dropped.
 */
final class FailingWriteS90Stream
{
    /** @var resource|null */
    public $context;

    /** @var int */
    public static int $attempts = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        self::$attempts++;
        return -1;
    }

    public function stream_close(): void
    {
    }
}
