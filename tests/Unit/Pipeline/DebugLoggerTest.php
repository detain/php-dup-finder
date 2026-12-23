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
 *
 * And for the E-54 pair: php-dup-finder-once-164 (entries carried no
 * wall-clock stamp and the shared multi-run file no separator — every
 * line is now UTC ISO-8601 stamped and every fresh open writes a
 * `── run @ <iso> pid=<pid> ──` banner) and php-dup-finder-once-110
 * (a daemon's log grew forever — the sink now stops at its byte ceiling,
 * marker in the file plus exactly one warning).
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

        $lines = explode("\n", (string) @file_get_contents($path));
        $this->assertCount(5, $lines, 'two banners and two stamped entries plus the trailing newline');
        $this->assertSame('', $lines[4], 'the sink ends on a line boundary');
        $this->assertMatchesRegularExpression(self::bannerPattern(), $lines[0]);
        $this->assertMatchesRegularExpression(self::stampedLinePattern('first'), $lines[1]);
        $this->assertMatchesRegularExpression(self::bannerPattern(), $lines[2], 'the reopen is its own attributed run');
        $this->assertMatchesRegularExpression(self::stampedLinePattern('second'), $lines[3]);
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
     * throws out of the logger. Under E-54 the very first fwrite through
     * this sink is the fresh-open run banner, so the honest park still
     * happens after exactly one attempt — the same warning line, minted
     * one message earlier in the lifecycle than before.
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
     * warning writer and must keep the handle open. E-54 reshaped the
     * bytes (banner + stamps) but the silence contract stands.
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

        $contents = (string) @file_get_contents($path);
        $this->assertSame(1, substr_count($contents, '── run @ '), 'one attributed run under a single open');
        $this->assertSame(1, preg_match(self::stampedLinePattern('one'), $contents));
        $this->assertSame(1, preg_match(self::stampedLinePattern('two'), $contents));
    }

    // ----- E-54 / php-dup-finder-once-164: stamps + run banner ----------

    /**
     * Every fresh open begins with the `── run @ <iso> pid=<pid> ──`
     * banner (once-164): the file names the run that wrote what follows.
     */
    public function testFreshOpenWritesRunBanner(): void
    {
        $path = $this->tmpFile();
        $logger = new DebugLogger($path);

        $logger->append('payload');
        $logger->__destruct();

        $contents = (string) @file_get_contents($path);
        $this->assertMatchesRegularExpression(self::bannerPattern(), (string) strtok($contents, "\n"));
        $this->assertStringContainsString('pid=' . (string) getmypid(), $contents);
        $this->assertStringStartsWith('── run @ ', $contents);
        $this->assertSame(1, preg_match(self::stampedLinePattern('payload'), $contents));
    }

    /**
     * Cross-run attribution in one shared file: the append-across-two-runs
     * posture (a nightly daemon pointed at one path) shows two distinct
     * banners and every entry individually stamped.
     */
    public function testTwoRunsOnOnePathGetDistinctBannersAndStampedLines(): void
    {
        $path = $this->tmpFile();

        $runA = new DebugLogger($path);
        $runA->append('run-a-entry-one');
        $runA->append('run-a-entry-two');
        $runA->__destruct();

        $runB = new DebugLogger($path);
        $runB->append('run-b-entry');
        $runB->__destruct();

        $lines = explode("\n", rtrim((string) @file_get_contents($path), "\n"));
        $this->assertCount(5, $lines);
        $this->assertMatchesRegularExpression(self::bannerPattern(), $lines[0]);
        $this->assertMatchesRegularExpression(self::stampedLinePattern('run-a-entry-one'), $lines[1]);
        $this->assertMatchesRegularExpression(self::stampedLinePattern('run-a-entry-two'), $lines[2]);
        $this->assertMatchesRegularExpression(self::bannerPattern(), $lines[3]);
        $this->assertMatchesRegularExpression(self::stampedLinePattern('run-b-entry'), $lines[4]);
    }

    /**
     * The stamp is UTC-pinned (the TimeseriesReporter lesson — host-local
     * offsets make one instant look different on different machines), so
     * the forensic artifact survives timezone drift.
     */
    public function testPerLineStampIsUtcPinnedIso8601(): void
    {
        $path = $this->tmpFile();
        $logger = new DebugLogger($path);

        $logger->append('utc please');
        $logger->__destruct();

        $contents = (string) @file_get_contents($path);
        $this->assertSame(
            1,
            preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):\d{2}Z utc please$/m', $contents, $m),
            'entry line carries a full ISO-8601 UTC stamp',
        );
        $stamped = $m[1] . $m[2] . $m[3] . $m[4] . $m[5];
        $this->assertContains(
            $stamped,
            [gmdate('YmdHi'), gmdate('YmdHi', time() - 60)],
            'the stamped minute is the UTC wall clock at append time (host-local zone cannot shift it)',
        );
    }

    /**
     * A bare analyze run never constructs debug bytes on disk beyond what
     * it appends: the admission probe (DebugLogger::admissionProbe) does
     * NOT banner — the banner belongs to the sink's first real write, so
     * the probe's materialized file still starts empty.
     */
    public function testAdmissionProbeStaysBannerless(): void
    {
        $path = $this->tmpFile();

        $this->assertNull(DebugLogger::admissionProbe($path));
        $this->assertSame('', (string) @file_get_contents($path));
    }

    // ----- E-54 / php-dup-finder-once-110: the size ceiling -------------

    /**
     * Stop-and-warn-once (once-110): the append that finds the meter at or
     * over the ceiling writes a final marker line, surfaces exactly one
     * warning naming the path and the ceiling, parks the handle terminal,
     * and never eats what is already on disk. The entry that trips the
     * stop is dropped whole — partial lines would themselves be the
     * misleading truncation the once-S90 law fights.
     */
    public function testCeilingStopMarksFileWarnsOnceAndDropsTheLine(): void
    {
        $path = $this->tmpFile();
        $logger = new DebugLogger($path, 40);
        $seam = self::captureErrorStream($logger);

        // The run banner alone (~42-50 bytes) crosses a 40-byte ceiling, so
        // the very first entry lands on a meter already at ceiling.
        $logger->append('entry that never lands');

        $contents = (string) @file_get_contents($path);
        $this->assertStringStartsWith('── run @ ', $contents, 'the run is still attributed at the bounded file');
        $this->assertStringContainsString('── size ceiling (40 bytes) reached; later entries dropped ──', $contents);
        $this->assertStringNotContainsString('entry that never lands', $contents, 'the crossing line is dropped whole');

        $notice = self::drainNotice($seam);
        $this->assertSame(
            "phpdup: warning: debug log $path reached its size ceiling of 40 bytes — later entries dropped "
                . "(debug logging disabled for the rest of this run)\n",
            $notice,
        );
        $this->assertFalse(self::handleState($logger), 'the ceiling stop parks the handle terminal');

        // Spam guard: five more appends neither write nor warn again.
        for ($i = 0; $i < 5; $i++) {
            $logger->append("drop attempt #$i");
        }
        $this->assertSame($notice, self::drainNotice($seam), 'exactly one ceiling warning');
        $this->assertSame($contents, (string) @file_get_contents($path), 'the stopped file is frozen');

        $logger->__destruct();
        $this->assertNull(self::handleState($logger), 'destruct on the terminal-false ceiling state stays safe');
    }

    /**
     * Ceiling accumulation within one run: entries land and are metered
     * while there is room, and the append that would carry the file past
     * the ceiling is the one that stops the sink. The ceiling is sized so
     * the boundary is pid-digit independent: banner (42-48 B) admits the
     * first entry (25 B, meter 67-73), which then carries the file past 64.
     */
    public function testCeilingStopsMidRunAfterTheMeteredEntriesLand(): void
    {
        $path = $this->tmpFile();
        $logger = new DebugLogger($path, 64);
        $seam = self::captureErrorStream($logger);

        $logger->append('one');
        $logger->append('two');
        $logger->append('three');

        $contents = (string) @file_get_contents($path);
        $this->assertMatchesRegularExpression(self::stampedLinePattern('one'), $contents, 'the entry that fits still lands');
        $this->assertStringNotContainsString(' two', $contents);
        $this->assertStringNotContainsString(' three', $contents);
        $this->assertStringContainsString('── size ceiling (64 bytes) reached; later entries dropped ──', $contents);
        $this->assertStringContainsString('reached its size ceiling of 64 bytes', self::drainNotice($seam));
        $this->assertFalse(self::handleState($logger));
    }

    /**
     * Cross-open metering: the ceiling guards the FILE, not one handle's
     * tenure. A file already at the shipped default ceiling gets this
     * run's attribution banner, then the stop — no entry bytes land.
     */
    public function testDefaultCeilingPrefilledFileStopsAtFirstAppend(): void
    {
        $path = $this->tmpFile();
        $fill = DebugLogger::MAX_LOG_BYTES;
        file_put_contents($path, str_repeat('x', $fill));

        $logger = new DebugLogger($path);
        $seam = self::captureErrorStream($logger);

        $logger->append('entry into a daemon-grown file');

        $contents = (string) @file_get_contents($path);
        $this->assertStringStartsWith(str_repeat('x', 100), $contents, 'existing evidence is never eaten');
        $this->assertStringNotContainsString('entry into a daemon-grown file', $contents);
        $this->assertStringContainsString("── size ceiling ($fill bytes) reached; later entries dropped ──", $contents);

        $notice = self::drainNotice($seam);
        $this->assertSame(1, substr_count($notice, 'phpdup: warning:'));
        $this->assertStringContainsString("reached its size ceiling of $fill bytes", $notice);
        $this->assertFalse(self::handleState($logger));
    }

    /**
     * Constructor guard: a ceiling of zero or less is a programming error,
     * not a "log nothing" posture — fail loud at the door (the house
     * range-validate-in-ctor law).
     */
    public function testConstructorRejectsAnUnusableCeiling(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DebugLogger('/tmp/phpdup-e54-never-opened.log', 0);
    }

    // ----- helpers -------------------------------------------------------

    /** Pattern for the once-164 fresh-open run banner. */
    private static function bannerPattern(): string
    {
        return '/^── run @ \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z pid=\d+ ──$/';
    }

    /** Pattern for an E-54 stamped entry line carrying $message verbatim (multiline-safe). */
    private static function stampedLinePattern(string $message): string
    {
        return '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z ' . preg_quote($message, '/') . '$/m';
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
