<?php

declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use Phpdup\Cli\Command;
use Phpdup\Cli\ServeCommand;
use Phpdup\Parallel\WorkerPool;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * once-S51 (php-dup-finder-once-119): analyze's serial fallback on pcntl-less
 * hosts must speak the SAME notice serve speaks, from ONE string home, and
 * the PreprocessStage debug line must name the mode the pool will actually
 * take — never the request.
 *
 * Everything is driven through the availability-probe seam
 * ({@see WorkerPool::setAvailabilityProbe()}): the suite never asks for pcntl
 * to be absent (f126 makes the CI preflight assertive), it forces the
 * fallback arm in-process instead.
 */
final class SerialFallbackParityTest extends TestCase
{
    /**
     * The byte-stable serve rendering, copied verbatim from the block quote
     * in docs/SERVER.md ("Visible fallbacks"). If the shared home drifts
     * from the documented line, this pin fails loud.
     */
    private const SERVE_AUTO_NOTICE = 'auto (CPU-count) worker selection requested but '
        . 'ext-pcntl/pcntl_fork is unavailable — the synchronous analysis falls back to '
        . 'SERIAL in-process scanning; see the concurrency section of docs/SERVER.md.';

    private static string $microFixture;

    public static function setUpBeforeClass(): void
    {
        self::$microFixture = realpath(__DIR__ . '/../../Fixtures/micro-fixture') ?: __DIR__ . '/../../Fixtures/micro-fixture';
    }

    // --------------------------------------------------------------- string home

    public function testServeNoticeBytesUnchangedAfterMoveToSharedHome(): void
    {
        // The acceptance line "Serve path unchanged": the door ServeCommand
        // has always exposed returns the documented bytes, unchanged.
        $this->assertSame(self::SERVE_AUTO_NOTICE, ServeCommand::serialFallbackNotice(0));
        $this->assertStringContainsString(
            '--serve-workers 5 requested but ext-pcntl/pcntl_fork is unavailable',
            ServeCommand::serialFallbackNotice(5),
        );
    }

    public function testBothTransportsConsumeTheOneHome(): void
    {
        // serve's door is a delegate of the WorkerPool home (the pool owns
        // the fallback, so it owns the sentence); the only transport-specific
        // word is the flag label.
        $this->assertSame(
            self::SERVE_AUTO_NOTICE,
            WorkerPool::serialFallbackNotice(0, '--serve-workers'),
        );
        $serve5   = ServeCommand::serialFallbackNotice(5);
        $shared5  = WorkerPool::serialFallbackNotice(5, '--serve-workers');
        $analyze5 = WorkerPool::serialFallbackNotice(5, '--workers');
        $this->assertSame($serve5, $shared5);
        $this->assertSame(
            str_replace('--serve-workers', '--workers', $serve5),
            $analyze5,
        );
    }

    public function testNoticeStringHasExactlyOneHomeInSrc(): void
    {
        // grep-ban pin (once-S60 family): the notice body may be BUILT in
        // exactly one place. A second copy of the sentence — even the same
        // words via sprintf — is the drift this finding was about.
        $needle  = 'requested but ext-pcntl/pcntl_fork is unavailable';
        $hits    = [];
        $root    = dirname(__DIR__, 3) . '/src';
        $walk    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($walk as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            // comments that NAME the problem (docblocks citing the finding)
            // are not homes; only live string literals are — so the census
            // runs on comment-stripped code (php_strip_whitespace).
            $code = php_strip_whitespace($file->getPathname());
            if (str_contains($code, $needle)) {
                $hits[] = str_replace($root . '/', '', $file->getPathname());
            }
        }
        $this->assertSame(['Parallel/WorkerPool.php'], $hits, 'the notice sentence must live only in WorkerPool');
    }

    // --------------------------------------------------------------- probe seam

    public function testProbeSeamForcesSerialLegInRunStreaming(): void
    {
        WorkerPool::setAvailabilityProbe(static fn (): bool => false);
        try {
            $this->assertFalse(WorkerPool::isAvailable(), 'the seam must answer for the probe');

            $calls   = 0;
            $pool    = new WorkerPool(workers: 4);
            $records = iterator_to_array($pool->runStreaming(
                range(1, 12),
                static function (array $batch) use (&$calls): \Generator {
                    $calls++;
                    yield from $batch;
                },
            ), false);

            $this->assertSame(1, $calls, 'serial leg runs the task once, in-process, with every item');
            $this->assertSame(range(1, 12), $records);
        } finally {
            WorkerPool::setAvailabilityProbe(null);
        }
        $this->assertSame(
            function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('posix_kill'),
            WorkerPool::isAvailable(),
            'restoring the seam must hand the verdict back to the real walk',
        );
    }

    public function testRunsSeriallyMirrorsTheFallbackGate(): void
    {
        WorkerPool::setAvailabilityProbe(static fn (): bool => false);
        try {
            // pcntl-less: raised counts still run serially — this is the arm
            // the debug line used to lie about.
            $this->assertTrue(WorkerPool::runsSerially(4, 1000));
        } finally {
            WorkerPool::setAvailabilityProbe(null);
        }

        WorkerPool::setAvailabilityProbe(static fn (): bool => true);
        try {
            $this->assertTrue(WorkerPool::runsSerially(1, 1000), 'workers == 1 is the requested serial posture');
            $this->assertTrue(WorkerPool::runsSerially(4, WorkerPool::MIN_PARALLEL_ITEMS - 1), 'sub-threshold inputs stay in-process');
            $this->assertFalse(WorkerPool::runsSerially(4, WorkerPool::MIN_PARALLEL_ITEMS), 'the gate is >= MIN_PARALLEL_ITEMS forks');
        } finally {
            WorkerPool::setAvailabilityProbe(null);
        }
    }

    // --------------------------------------------------------------- analyze transport

    public function testAnalyzePrintsTheSharedNoticeOnceOnFallback(): void
    {
        WorkerPool::setAvailabilityProbe(static fn (): bool => false);
        try {
            $tester = $this->analyzeTester();
            $exit   = $tester->execute(
                ['paths' => [self::$microFixture], '--no-cache' => true],
                ['capture_stderr_separately' => true],
            );

            $this->assertSame(0, $exit, 'the fallback run still completes: ' . $tester->getDisplay());
            $display = $tester->getDisplay();
            $notice  = WorkerPool::serialFallbackNotice(0, '--workers');
            $this->assertSame(
                1,
                substr_count($display, $notice),
                'the shared notice appears exactly once, got: ' . $display,
            );
            $this->assertStringNotContainsString('--serve-workers', $display, 'analyze names its own flag');
        } finally {
            WorkerPool::setAvailabilityProbe(null);
        }
    }

    public function testRequestedSerialPostureStaysMute(): void
    {
        WorkerPool::setAvailabilityProbe(static fn (): bool => false);
        try {
            $tester = $this->analyzeTester();
            $tester->execute(
                ['paths' => [self::$microFixture], '--no-cache' => true, '--workers' => 1],
                ['capture_stderr_separately' => true],
            );
            // workers == 1 is not a substitution — same arm as serve's gate.
            $this->assertStringNotContainsString(
                'requested but ext-pcntl/pcntl_fork is unavailable',
                $tester->getDisplay(),
            );
        } finally {
            WorkerPool::setAvailabilityProbe(null);
        }
    }

    public function testNativeRunIsMuteWhenForksAreReallyAvailable(): void
    {
        // No seam at all: on a pcntl host analyze must NOT speak (the notice
        // is about the fallback, not about verbosity). On a pcntl-less host
        // the same posture would legitimately speak, so the pin is guarded
        // by the real predicate it mirrors.
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable — mute posture is not assertable here');
        }
        $tester = $this->analyzeTester();
        $tester->execute(
            ['paths' => [self::$microFixture], '--no-cache' => true],
            ['capture_stderr_separately' => true],
        );
        $this->assertStringNotContainsString(
            'requested but ext-pcntl/pcntl_fork is unavailable',
            $tester->getDisplay(),
        );
    }

    // --------------------------------------------------------------- debug line

    public function testDebugLineReadsSerialOnTheSerialLeg(): void
    {
        WorkerPool::setAvailabilityProbe(static fn (): bool => false);
        try {
            $tester  = $this->analyzeTester();
            $tester->execute(
                ['paths' => [self::$microFixture], '--no-cache' => true],
                ['verbosity' => OutputInterface::VERBOSITY_DEBUG, 'capture_stderr_separately' => true],
            );
            $line = $this->processingLine($tester->getDisplay());
            $this->assertStringContainsString('[serial]', $line, 'the serial leg must read serial: ' . $line);
            $this->assertStringNotContainsString('[fork]', $line);
            $this->assertStringNotContainsString('across', $line, 'no phantom fork-count narration on the serial leg');
        } finally {
            WorkerPool::setAvailabilityProbe(null);
        }
    }

    public function testDebugLineReadsForkOnTheForkLeg(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl unavailable — the fork leg cannot run here');
        }
        // micro-fixture carries 14 .php files (> MIN_PARALLEL_ITEMS), so with
        // real pcntl the pool forks and the same line must tell the truth.
        $tester  = $this->analyzeTester();
        $tester->execute(
            ['paths' => [self::$microFixture], '--no-cache' => true, '--workers' => 2],
            ['verbosity' => OutputInterface::VERBOSITY_DEBUG, 'capture_stderr_separately' => true],
        );
        $line = $this->processingLine($tester->getDisplay());
        $this->assertStringContainsString('[fork]', $line, 'the fork leg must read fork: ' . $line);
        $this->assertStringContainsString('across 2 workers [fork]', $line);
        $this->assertStringNotContainsString('[serial]', $line);
    }

    // --------------------------------------------------------------- helpers

    private function analyzeTester(): CommandTester
    {
        $app = new Application('phpdup', '0.1.0');
        $app->add(new Command());
        return new CommandTester($app->find('analyze'));
    }

    /**
     * The single 'preprocess: processing N files ...' debug line (fails loud
     * if it vanished or duplicated — the line is emitted once per run).
     */
    private function processingLine(string $display): string
    {
        $matches = preg_grep(
            '/^preprocess: processing \d+ files /',
            explode("\n", str_replace("\r", '', $display)),
        );
        $this->assertCount(1, $matches, 'exactly one processing debug line expected, got: ' . $display);
        return (string) reset($matches);
    }
}
