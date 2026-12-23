<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node\Stmt\Nop;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Reporting\CliReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;
use SugarCraft\Cli\Internal\WidthProbe;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

/**
 * once-S65 (php-dup-finder-once-134 + once-228): terminal width is ONE
 * memoized read at the process boundary — the old arm shell_exec'd
 * `tput cols` per render, discarded truthful <20 readings into a hard
 * 100, and was Windows-hostile.
 *
 * E-85 (once-198): the read is now two-tier — an explicitly exported
 * COLUMNS stays the operator override; a silent environment consults
 * Symfony Console's Terminal probe (stty-backed dimensions, the cure for
 * unexported-pty runs that clipped at 80); degenerate or absurd answers
 * from either tier land on the kit fallback, never a crash.
 *
 * Pins, in order:
 *  1. memoization is directly observable: the seam counts reads, N boots
 *     plus a render stay at ONE call (once-228's per-report probe dies);
 *  2. truthful narrow readings are HONORED on both arms (seam and real
 *     env), on the production leg COLUMNS=10 yields 10 (once-134's
 *     floor-20 rejection dies);
 *  3. the unresolvable leg (junk env, null seam) falls to the kit default
 *     80, not the old hard 100 (WidthProbe::FALLBACK);
 *  4. shape guard: no shell_exec / tput survives anywhere in the class
 *     CODE — CliReporter itself never forks; the E-85 probe rides
 *     Symfony's door, memoized to one child per process at most;
 *  5. render level: headers paint at the booted width, and the memo
 *     survives an environment change between boot and render;
 *  6. E-85 override law: COLUMNS=100 wins over the terminal probe, and
 *     the override tier short-circuits the probe tier in code order;
 *  7. E-85 probe legs: a silent environment boots at the live probe
 *     value, and degenerate readings (0 / negative / above credible)
 *     land on the fallback.
 */
final class CliReporterWidthTest extends TestCase
{
    private string $tmp;

    /** Prior environment view of COLUMNS across every source WidthProbe reads. */
    private array $savedColumns = ['getenv' => false, '_ENV' => null, '_SERVER' => null];

    protected function setUp(): void
    {
        $this->tmp = (string)sys_get_temp_dir() . '/phpdup-cli-width-' . uniqid('', true);
        mkdir($this->tmp, 0o775, true);

        $this->savedColumns = [
            'getenv'  => getenv('COLUMNS'),
            '_ENV'    => $_ENV['COLUMNS']    ?? null,
            '_SERVER' => $_SERVER['COLUMNS'] ?? null,
        ];

        // Fresh process-wide memo per pin: the seam swap resets it.
        CliReporter::setWidthProbe(null);
    }

    protected function tearDown(): void
    {
        CliReporter::setWidthProbe(null);
        $this->putColumns($this->savedColumns['getenv'] === false ? null : (string)$this->savedColumns['getenv']);
        if ($this->savedColumns['_ENV'] === null) {
            unset($_ENV['COLUMNS']);
        } else {
            $_ENV['COLUMNS'] = $this->savedColumns['_ENV'];
        }
        if ($this->savedColumns['_SERVER'] === null) {
            unset($_SERVER['COLUMNS']);
        } else {
            $_SERVER['COLUMNS'] = $this->savedColumns['_SERVER'];
        }

        foreach (glob($this->tmp . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }

    /**
     * Acceptance 2 (the observable half): one read, ever. Two boots AND a
     * full render after the first must not call the probe again — this is
     * once-228's "tput invocation count == 0 post-first-read" restated for
     * the memoized probe (at most one Terminal child per process; the
     * per-report shell arm is gone entirely — see the ban pin).
     */
    public function testBootIsMemoizedAcrossRepeatsAndRenders(): void
    {
        $reads = 0;
        CliReporter::setWidthProbe(static function () use (&$reads): int {
            $reads++;
            return 64;
        });

        $this->assertSame(64, CliReporter::bootTerminalWidth());
        $this->assertSame(64, CliReporter::bootTerminalWidth());
        $this->renderReport();
        $this->assertSame(1, $reads, 'the width probe runs exactly once per process');
    }

    /**
     * Acceptance 1 (seam arm): a truthful reading below the old floor-20
     * is honored, not discarded for the fallback — the old policy would
     * have answered 100 here.
     */
    public function testTruthfulNarrowWidthIsHonored(): void
    {
        CliReporter::setWidthProbe(static fn(): ?int => 10);

        $this->assertSame(10, CliReporter::bootTerminalWidth());
    }

    /**
     * Acceptance 1 (production arm): the same honesty holds WITHOUT the
     * seam — real sugar-cli WidthProbe resolves a narrow COLUMNS verbatim.
     * This is the leg where the retired code ran getenv, failed the >20
     * floor, shelled out to tput, and finally lied with 100.
     */
    public function testRealProbeHonorsNarrowColumnsFromEnvironment(): void
    {
        $this->putColumns('10');

        $this->assertSame(10, CliReporter::bootTerminalWidth());
    }

    /**
     * Acceptance 1 (fallback leg): a blank or non-numeric COLUMNS is junk,
     * not truth — both legs fall to the kit-wide WidthProbe::FALLBACK of
     * 80 — never the old hard 100. These are deterministic regardless of
     * any pty: Symfony's own probe short-circuits on the environment
     * before touching a device, so junk env clamps away at tier 2 exactly
     * as it did at tier 1. Pinned on both arms (real env cleared, and a
     * null-returning seam) so the two legs cannot drift.
     */
    public function testUnresolvableEnvironmentFallsBackToKitDefault(): void
    {
        $this->putColumns('');
        $this->assertSame(80, CliReporter::bootTerminalWidth());

        $this->putColumns('hot');
        CliReporter::setWidthProbe(null);
        $this->assertSame(80, CliReporter::bootTerminalWidth());

        $this->assertSame(WidthProbe::FALLBACK, 80, 'the fallback is the sugar-cli kit default, not the old 100');

        CliReporter::setWidthProbe(static fn(): ?int => null);
        $this->assertSame(80, CliReporter::bootTerminalWidth());
    }

    /**
     * E-85 acceptance (b): an explicitly exported COLUMNS=100 is the
     * operator override and wins over the terminal probe. The live-pty
     * half of this law (100 exported on a 120-column window answers 100)
     * is proven by the /tmp pty harness in the step report; this pin
     * holds the deterministic value and the short-circuit shape below.
     */
    public function testExplicitColumnsWinsOverTheTerminalProbe(): void
    {
        $this->putColumns('100');

        $this->assertSame(100, CliReporter::bootTerminalWidth());
    }

    /**
     * E-85 acceptance (b), code-order half: the override tier RETURNS
     * before the probe tier is even constructed, so an explicit COLUMNS
     * never spawns the stty child. Belt over the resolveWidth token order
     * (comment-stripped code, same grammar as the ban pin).
     */
    public function testOverrideTierShortCircuitsBeforeTheProbeTier(): void
    {
        $src = $this->codeOnly((string)file_get_contents((new \ReflectionClass(CliReporter::class))->getFileName()));

        $override = strpos($src, 'WidthProbe::columns()');
        $probe    = strpos($src, 'new Terminal()');

        $this->assertNotFalse($override, 'the operator-override tier still reads WidthProbe::columns()');
        $this->assertNotFalse($probe, "the E-85 cure still consults Symfony Console's Terminal probe");
        $this->assertLessThan($probe, $override, 'an explicit COLUMNS must return before the probe tier runs');
    }

    /**
     * E-85 acceptance (a), hermetic half: with the environment silent the
     * boot answers the SAME credible reading Symfony Console's probe gives
     * — under a pty that is the real window width (the live proof rides
     * the /tmp harness in the step report); under the standard gate
     * posture (no tty on the child's stdin) both legs land on 80.
     */
    public function testSilentEnvironmentBootsAtTheLiveProbeValue(): void
    {
        $this->putColumns(null);

        $probed   = (new Terminal())->getWidth();
        $expected = ($probed >= 1 && $probed <= WidthProbe::MAX_CREDIBLE)
            ? $probed
            : WidthProbe::FALLBACK;

        $this->assertSame($expected, CliReporter::bootTerminalWidth());
    }

    /**
     * E-85 honesty law: degenerate readings never crash and never paint —
     * zero, negative, and above-MAX_CREDIBLE widths all land on the kit
     * fallback. Deterministic on every host: Symfony's probe reads the
     * environment before any device, so these advertised values drive its
     * answer verbatim, and the tier-2 clamp refuses exactly what the old
     * env-only arm refused.
     */
    public function testDegenerateWidthReadingsLandOnTheFallbackNotACrash(): void
    {
        foreach (['0', '-5', '20000', (string)(WidthProbe::MAX_CREDIBLE + 1)] as $junk) {
            $this->putColumns($junk);
            CliReporter::setWidthProbe(null); // swap invalidates the memo: re-resolve
            $this->assertSame(
                WidthProbe::FALLBACK,
                CliReporter::bootTerminalWidth(),
                "COLUMNS={$junk} is junk, not truth",
            );
        }
    }

    /**
     * Acceptance 2 (source shape): the shell_exec-per-call arm is GONE —
     * no shell_exec token and no tput word survives in the class CODE. The
     * census runs on comment-stripped tokens (once-S51's grep-ban grammar)
     * because the retired probe is named in the history docblocks, and
     * "output" would shadow a naive substring scan. Since E-85 the Symfony
     * probe may shell out behind its own door, but CliReporter itself
     * still forks nothing: the ban guards THIS file's code, and the boot
     * memo keeps even Symfony's child at one per process at most.
     */
    public function testShellExecWidthProbeIsGoneFromSource(): void
    {
        $src = (string)file_get_contents((new \ReflectionClass(CliReporter::class))->getFileName());

        $this->assertSame(
            0,
            preg_match('/\bshell_exec\b|\btput\b/', $this->codeOnly($src)),
            'no subprocess width probe (shell_exec / tput) may survive in CliReporter code',
        );
    }

    /** Concatenate every non-comment token — prose may name the corpse, code may not wear it. */
    private function codeOnly(string $src): string
    {
        $code = '';
        foreach (token_get_all($src) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }
        return $code;
    }

    /**
     * Render level: every section header paints at the booted width — a
     * plain-theme header line is exactly $width cells of box-drawing fill.
     */
    public function testRenderPaintsHeadersAtBootedWidth(): void
    {
        CliReporter::setWidthProbe(static fn(): int => 40);

        $lines = $this->renderReport();

        $this->assertNotEmpty($this->headerLinesOfWidth($lines, 40), 'headers fill to the booted 40 cells');
        $this->assertEmpty($this->longerHeaderLinesThan($lines, 40), 'nothing paints wider than the boot');
    }

    /**
     * The memo is a PROCESS-boundary fact, not a render fact: change the
     * environment after the boot and the render still paints the booted
     * width. This is the per-report re-probe behavior dying at the output
     * level (COLUMNS=200 would have widened the old per-call arm).
     */
    public function testMemoSurvivesEnvironmentChangeBetweenBootAndRender(): void
    {
        $this->putColumns('42');
        $this->assertSame(42, CliReporter::bootTerminalWidth());

        $this->putColumns('200');
        $lines = $this->renderReport();

        $this->assertNotEmpty($this->headerLinesOfWidth($lines, 42), 'the render rides the booted width');
        $this->assertEmpty($this->longerHeaderLinesThan($lines, 42), 'no re-probe to the new environment');
    }

    /**
     * The Command.php boundary itself: a process that never calls
     * bootTerminalWidth() still gets exactly one read across MANY renders
     * (the lazy boot memoizes identically) — and the documented boot entry
     * point exists with the int signature the command calls.
     */
    public function testLazyBootAcrossMultipleRendersStillReadsOnce(): void
    {
        $reads = 0;
        CliReporter::setWidthProbe(static function () use (&$reads): int {
            $reads++;
            return 33;
        });

        $this->renderReport();
        $this->renderReport();
        $this->renderReport();

        $this->assertSame(1, $reads, 'three reports, one read — the per-report probe is dead');

        $reflection = new \ReflectionMethod(CliReporter::class, 'bootTerminalWidth');
        $this->assertTrue($reflection->isPublic());
        $this->assertSame('int', (string)$reflection->getReturnType());
    }

    /** @return list<string> every line of a plain-theme FULL render */
    private function renderReport(): array
    {
        $config  = new Config(paths: [$this->tmp], exclude: []);
        $cluster = new Cluster('PAIR', [
            new Block($this->tmp . '/A.php', new LineRange(1, 3), 'method', 'Acme', 'A', 'run', new Nop()),
            new Block($this->tmp . '/B.php', new LineRange(1, 3), 'method', 'Acme', 'B', 'run', new Nop()),
        ], 0.9, false);
        $cluster->impact    = 2;
        $cluster->signature = 'function run(): mixed';

        $report = new Report(
            files: 2, blocks: 2, parseErrors: 0, clusters: [$cluster], config: $config,
        );

        $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: false);
        (new CliReporter())->render($report, $out);

        return explode("\n", $out->fetch());
    }

    /**
     * Plain-theme section headers: a line opening with the 2-rune lead and
     * filling to exactly $cells cells. (Theme::plain() renders bare text, so
     * every char of such a line is one cell.)
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function headerLinesOfWidth(array $lines, int $cells): array
    {
        return array_values(array_filter(
            $lines,
            static fn(string $l): bool => str_starts_with($l, '──') && mb_strlen($l) === $cells,
        ));
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function longerHeaderLinesThan(array $lines, int $cells): array
    {
        return array_values(array_filter(
            $lines,
            static fn(string $l): bool => str_starts_with($l, '──') && mb_strlen($l) > $cells,
        ));
    }

    /**
     * Drive every view WidthProbe consults (getenv, then $_ENV, then
     * $_SERVER) so the pins are hermetic against an inherited COLUMNS.
     */
    private function putColumns(?string $value): void
    {
        if ($value === null) {
            putenv('COLUMNS');
            unset($_ENV['COLUMNS'], $_SERVER['COLUMNS']);
            return;
        }
        putenv('COLUMNS=' . $value);
        $_ENV['COLUMNS']    = $value;
        $_SERVER['COLUMNS'] = $value;
    }
}
