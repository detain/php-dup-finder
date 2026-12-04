<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Regression pins for php-dup-finder-once-009 (plan step once-S03):
 * `--plain` has promised "no ANSI colours" in its help text since day
 * one, but the flag only ever gated the TUI leg (shouldRunTui); the CLI
 * leg kept decorating, so a PTY-backed `bin/phpdup analyze src --plain`
 * still got full ANSI (6 ESC lines in the raiser's repro; 16+ on today's
 * tree). Command::execute() now forces the Symfony stream output
 * non-decorated whenever --plain is set.
 *
 * Pins, in order:
 *  (a) the premise — a decorated analyze really does emit ANSI without
 *      the flag (guards the zero-ESC arms against vacuity: strip the
 *      execute() gate and the --plain arms go red);
 *  (b) --plain + a decorated output stream => zero ESC sequences, run
 *      still completes (visible banner/cluster text asserted, so a
 *      suppressed-run cheat cannot pass);
 *  (c) --no-ansi parity at the byte level: the --plain display equals
 *      the non-decorated display exactly (the gate lands the CLI leg in
 *      the same posture --no-ansi puts it in via configureIO);
 *  (d) "Force plain" precedence through the REAL launcher: --ansi alone
 *      decorates, --ansi --plain does not — Application::configureIO
 *      applies the flag-derived decor state strictly before execute(),
 *      so the command-level gate wins the way the help promises;
 *  (e) the TUI leg's consumer keeps its meaning: --plain --tui still
 *      answers shouldRunTui()=false — no TTY-admission refusal, and the
 *      display is byte-identical to plain alone (the gate is decor-only,
 *      not a semantic merge into --no-ansi or into TUI admission).
 */
final class PlainDecorGateTest extends TestCase
{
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

    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                @rmdir($dir);
            }
        }
        $this->scratchDirs = [];
        parent::tearDown();
    }

    public function testDecoratedAnalyzeWithoutPlainEmitsAnsiPremise(): void
    {
        $tester = $this->commandTester();
        $exit = $tester->execute(['paths' => [$this->dupCorpus()]], ['decorated' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString("\x1b[", $tester->getDisplay(),
            'a decorated analyze must actually decorate — otherwise every zero-ESC arm below is vacuous');
    }

    public function testPlainForcesNonDecoratedOutputEvenOnADecoratedStream(): void
    {
        $tester = $this->commandTester();
        $exit = $tester->execute(
            ['paths' => [$this->dupCorpus()], '--plain' => true],
            ['decorated' => true],
        );

        self::assertSame(0, $exit);
        $display = $tester->getDisplay();
        self::assertSame(0, substr_count($display, "\x1b"),
            '--plain promised no ANSI colours; the CLI leg still emitted: ' . addcslashes($display, "\x1b"));
        // Not-vacuous: the run really produced the decorated CLI report,
        // just in bare form (banner + the cluster line the reporter prints).
        self::assertStringContainsString('phpdup', $display);
        self::assertStringContainsString('cluster', $display);
    }

    public function testPlainDisplayIsByteIdenticalToTheNoAnsiPosture(): void
    {
        // Separate cold corpora per arm: a shared dir would make the
        // second run replay from the index/cluster cache and print the
        // warm-run note lines — a cache-shape diff, not a decor diff.
        $viaPlain = $this->commandTester();
        self::assertSame(0, $viaPlain->execute(['paths' => [$this->dupCorpus()], '--plain' => true], ['decorated' => true]));

        // The output-level --no-ansi posture: Application::configureIO
        // answers --no-ansi with exactly setDecorated(false) on this same
        // stream, so the non-decorated arm is the parity reference.
        $viaNoAnsi = $this->commandTester();
        self::assertSame(0, $viaNoAnsi->execute(['paths' => [$this->dupCorpus()]], ['decorated' => false]));

        self::assertSame($viaNoAnsi->getDisplay(), $viaPlain->getDisplay(),
            '--plain must land the CLI leg byte-identically to --no-ansi (decor gate only, no other divergence)');
    }

    public function testLauncherPlainBeatsAnsiOnAPlainPipe(): void
    {
        // The raiser's repro shape, taken through the REAL bin/phpdup so
        // Application::configureIO's --ansi handling is in the frame:
        // --ansi forces decoration on a non-tty pipe, --plain must still
        // win (its help says "Force"). Pre-fix, --plain was no match.
        $corpus = $this->dupCorpus();

        [$ansiExit, $ansiOut] = $this->runLauncher(['analyze', $corpus, '--ansi', '--limit', '1']);
        self::assertSame(0, $ansiExit);
        self::assertStringContainsString("\x1b[", $ansiOut,
            'premise: --ansi decorates a piped run, so the --plain arm below discriminates');

        [$plainExit, $plainOut] = $this->runLauncher(['analyze', $corpus, '--ansi', '--plain', '--limit', '1']);
        self::assertSame(0, $plainExit);
        self::assertSame(0, substr_count($plainOut, "\x1b"),
            '--plain must force the whole run non-decorated over an explicit --ansi');
    }

    public function testPlainTuiPostureUnchangedRefusalDoorNeverFires(): void
    {
        // shouldRunTui() keeps its meaning under the new gate: --plain
        // answers false BEFORE the once-S22 TTY-admission door, so a
        // non-terminal test stream neither boots the TUI nor prints the
        // "needs an interactive terminal" refusal — and the report is
        // exactly the plain run's, byte for byte.
        // Separate cold corpora per arm (warm-replay noise, see the
        // parity test).
        $plain = $this->commandTester();
        self::assertSame(0, $plain->execute(['paths' => [$this->dupCorpus()], '--plain' => true], ['decorated' => true]));

        $plainTui = $this->commandTester();
        self::assertSame(0, $plainTui->execute(
            ['paths' => [$this->dupCorpus()], '--plain' => true, '--tui' => true],
            ['decorated' => true],
        ));

        $display = $plainTui->getDisplay();
        self::assertStringNotContainsString('needs an interactive terminal', $display);
        self::assertSame(0, substr_count($display, "\x1b"));
        self::assertSame($plain->getDisplay(), $display,
            '--plain --tui must ride the identical CLI leg as --plain (TUI admission untouched)');
    }

    private function commandTester(): CommandTester
    {
        $app = new Application('phpdup', '0.1.0');
        $app->add(new Command());
        return new CommandTester($app->find('analyze'));
    }

    /** @return list{int, string} */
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

        return [$code, $stdout . $stderr];
    }

    private function dupCorpus(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s03-plain-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
            self::fail('cannot create scratch dir ' . $dir);
        }
        $this->scratchDirs[] = $dir;

        foreach (['AlphaDup', 'BetaDup'] as $class) {
            file_put_contents($dir . '/' . $class . '.php', str_replace('%CLASS%', $class, self::DUP_CLASS));
        }
        return $dir;
    }
}
