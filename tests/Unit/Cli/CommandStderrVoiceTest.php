<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * E-15 (php-dup-finder-once-085): the error voice rides stderr — one venue.
 *
 * The finding class: a script piping `bin/phpdup analyze ... --json out`
 * into a JSON consumer could find refusal prose (`phpdup: path not
 * found: ...`) woven INTO the stdout payload, because every refusal and
 * halt in Command wrote to the same stream as the report body. Command
 * now routes the whole refusal/halt voice through stderrVenue() — the
 * E-04-agreed ConsoleOutputInterface door: a real console run answers
 * getErrorOutput(); a BufferedOutput host (unit pins, CommandTester)
 * has no second stream, so the voice stays in the buffer the test
 * already reads. Wording is byte-frozen — only the STREAM moved.
 *
 * Pins, in order:
 *  (a) the acceptance split, against a REAL launcher run with the two
 *      streams captured apart: stdout is EXACTLY empty, the refusal
 *      text (message and exit 2 unchanged) is entirely on stderr — the
 *      2>/dev/null leg proves "nothing visible on stdout", the
 *      1>/dev/null leg proves "the message is still spoken";
 *  (b) the success-path parity: a real duplicate corpus reports on
 *      stdout with stderr EXACTLY empty — the move never bleeds report
 *      bytes onto the error stream;
 *  (c) the in-process door itself: a fake ConsoleOutputInterface (the
 *      shape a real terminal run carries) routes the refusal into the
 *      error buffer and leaves the main buffer untouched;
 *  (d) the fallback arm of the same door: a plain BufferedOutput host
 *      keeps the voice in its own buffer — the posture every existing
 *      refusal-roster pin reads through.
 */
final class CommandStderrVoiceTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            $this->removeTree($dir);
        }
        $this->scratchDirs = [];
    }

    /**
     * (a) The acceptance split at the launcher: refusal on stderr only.
     */
    public function testMissingPathRefusalIsSpokenEntirelyOnStderr(): void
    {
        $missing = sys_get_temp_dir() . '/definitely-missing-' . bin2hex(random_bytes(6));
        $this->assertFileDoesNotExist($missing);

        [$exit, $streams] = $this->runLauncher(['analyze', $missing, '--no-cache']);

        self::assertSame(2, $exit, 'the path door exits 2 — verdict parity');
        self::assertSame('', $streams[0], 'stdout carries zero refusal bytes (2>/dev/null leg: an empty pipe)');
        self::assertStringContainsString('phpdup: path not found:', $streams[1],
            'the message is still spoken — 1>/dev/null leg: it lands on stderr');
    }

    /**
     * (b) Success stays on stdout with a silent stderr: the venue moves
     * refusal/halt voice ONLY, never the report render.
     */
    public function testSuccessRenderStaysOnStderrFreeStdout(): void
    {
        $corpus = $this->dupCorpus();

        [$exit, $streams] = $this->runLauncher(['analyze', $corpus, '--no-cache', '--limit', '1']);

        self::assertSame(0, $exit, 'the tiny duplicate corpus admits and completes');
        self::assertStringContainsString('phpdup', $streams[0], 'the report body rides stdout');
        self::assertSame('', $streams[1], 'stderr stays silent on the success path');
    }

    /**
     * (c) The ConsoleOutputInterface arm: a console-shaped host routes the
     * refusal into getErrorOutput() and leaves the stdout buffer empty.
     */
    public function testConsoleHostRoutesRefusalIntoErrorOutput(): void
    {
        $missing = sys_get_temp_dir() . '/definitely-missing-' . bin2hex(random_bytes(6));
        $this->assertFileDoesNotExist($missing);

        $console = new FakeConsoleOutput();
        $exit = $this->applicationWith()->run(
            new ArgvInput(['phpdup', 'analyze', $missing, '--no-cache']),
            $console,
        );

        self::assertSame(2, $exit);
        self::assertStringContainsString('phpdup: path not found:', $console->errorStream->fetch());
        self::assertSame('', $console->getMainBuffer(),
            'the stdout stream of a console run carries no refusal bytes');
    }

    /**
     * (d) The fallback arm: a non-console host (BufferedOutput, as every
     * CommandTester/roster pin uses) keeps the voice in the same buffer —
     * refusal-roster tests stay green without a single edited assertion.
     */
    public function testBufferedHostKeepsRefusalVoiceInItsOwnBuffer(): void
    {
        $missing = sys_get_temp_dir() . '/definitely-missing-' . bin2hex(random_bytes(6));
        $this->assertFileDoesNotExist($missing);

        $output = new BufferedOutput();
        $exit = $this->applicationWith()->run(
            new ArgvInput(['phpdup', 'analyze', $missing, '--no-cache']),
            $output,
        );

        self::assertSame(2, $exit);
        self::assertStringContainsString('phpdup: path not found:', $output->fetch());
    }

    private function applicationWith(): Application
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());
        return $app;
    }

    /**
     * Real launcher, streams captured apart — the plainDecorGate idiom
     * with the concatenation unbundled: [$stdout, $stderr] separately,
     * because the whole point of E-15 is which stream speaks.
     *
     * @param list<string> $args
     * @return array{0: int, 1: array{0: string, 1: string}}
     */
    private function runLauncher(array $args): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../../bin/phpdup', ...$args],
            $descriptors,
            $pipes,
            dirname(__DIR__, 3),
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, [$stdout, $stderr]];
    }

    private function dupCorpus(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-e15-stderr-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
            self::fail('cannot create scratch dir ' . $dir);
        }
        $this->scratchDirs[] = $dir;

        foreach (['AlphaE15', 'BetaE15'] as $class) {
            file_put_contents($dir . '/' . $class . '.php', str_replace('%CLASS%', $class, self::DUP_CLASS));
        }
        return $dir;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }

    private const DUP_CLASS = <<<'PHP'
        <?php
        class %CLASS% {
            public function handle($x)
            {
                $a = $x + 1;
                $b = $a * 2;
                $c = $b - 3;
                $d = $c ^ 7;
                $e = $d % 5;
                $f = $e . 'z';
                $g = strlen((string) $f);
                $h = $g + $d;
                $i = $h % 11;
                $j = $i * 3 - $e;
                $k = ($j + $c) % 17;
                $l = $k ^ $b;
                $m = $l + $a - $g;
                $n = abs($m) % 29;
                return [$n, $m, $l, $k, $j, $i, $h, $g, $f, $e, $d, $c, $b, $a];
            }
        }
        PHP;
}

/**
 * The shape a real terminal run hands execute(): an OutputInterface that
 * also answers getErrorOutput() with its error stream. Built by hand (not
 * a real ConsoleOutput) so both buffers are inspectable without a stream;
 * the venue door only ever touches getErrorOutput().
 */
final class FakeConsoleOutput extends BufferedOutput implements ConsoleOutputInterface
{
    public BufferedOutput $errorStream;

    public function __construct()
    {
        parent::__construct();
        $this->errorStream = new BufferedOutput();
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->errorStream;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        self::assertInstanceOf(BufferedOutput::class, $error, 'test host only swaps buffered streams');
        /** @var BufferedOutput $error */
        $this->errorStream = $error;
    }

    public function section(): ConsoleSectionOutput
    {
        throw new \LogicException('the stderr venue door never opens console sections');
    }

    public function getMainBuffer(): string
    {
        return $this->fetch();
    }
}
