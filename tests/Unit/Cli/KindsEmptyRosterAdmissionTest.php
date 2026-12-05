<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Extraction\BlockExtractor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * shell-S07 (php-dup-finder-shell-008).
 *
 * `--kinds=` (and its comma/whitespace twins) used to collapse under
 * trim+filter to an EMPTY roster, sail through the array_diff gate below
 * it — nothing inside `[]` can be invalid — and land on Config as
 * `allowedKinds=[]`, whose CONSTRUCTION doctrine "empty list = accept all
 * kinds" then silently WIDENED the run to every kind. Asking for no kinds
 * was the same command as asking for all of them.
 *
 * Pinned here:
 *  (a) the empty roster refuses at admission with the existing refusal
 *      shape: exit 2, the line names the flag, names the empty refusal,
 *      and carries the Valid vocabulary;
 *  (b) non-empty rosters behave exactly as before — valid entries admit,
 *      trailing-comma empty ARMS still filter away, bogus entries keep
 *      the pre-existing invalid-entry refusal untouched;
 *  (c) absent --kinds still runs all-kinds as before;
 *  (d) the construction rule itself STANDS (Config empty-list-means-all
 *      was not moved — only CLI admission tightened, per the step).
 *
 * The argv tokenizer is driven in-process (Application::run, auto-exit
 * off) exactly like SortHelpBeltTest/NumericFlagCoercionTest: this step
 * IS the argv admission door, so ArrayInput/CommandTester would test a
 * shape the live CLI never takes.
 */
final class KindsEmptyRosterAdmissionTest extends TestCase
{
    private ?string $corpusDir = null;

    protected function tearDown(): void
    {
        if ($this->corpusDir !== null) {
            @unlink($this->corpusDir . '/a.php');
            @rmdir($this->corpusDir);
            $this->corpusDir = null;
        }
        parent::tearDown();
    }

    // ── (a) empty-roster refusals at admission ───────────────────────────

    /** @dataProvider emptyRosterSpellingProvider */
    public function testEveryEmptySpellingSharesOneRefusalShape(string $argvToken): void
    {
        $this->assertEmptyRosterRefusal($argvToken);
    }

    // ── (b) non-empty rosters keep their pre-step behavior ───────────────

    public function testValidRosterAdmitsExactlyAsBefore(): void
    {
        [$exit, $output] = $this->runArgv(['--kinds=method,function']);
        self::assertSame(0, $exit, 'a valid two-entry roster admits (behavior unchanged)');
        self::assertStringNotContainsString('--kinds invalid', $output);
    }

    public function testTrailingCommaEmptyArmStillFiltersAway(): void
    {
        // 'method,' filtered to ['method'] before the step and must still
        // do so — the guard sits AFTER trim/filter, so an empty ARM is not
        // an empty ROSTER.
        [$exit, $output] = $this->runArgv(['--kinds=method,']);
        self::assertSame(0, $exit);
        self::assertStringNotContainsString('--kinds invalid', $output);
    }

    public function testBogusEntryKeepsThePreexistingInvalidEntryRefusal(): void
    {
        [$exit, $output] = $this->runArgv(['--kinds=bogus']);
        self::assertSame(2, $exit);
        $line = self::firstLine($output);
        self::assertStringStartsWith('phpdup: --kinds invalid: bogus.', $line,
            'the empty guard must not swallow the invalid-entry arm');
        self::assertStringContainsString('Valid: ' . implode(',', BlockExtractor::ALL_KINDS), $line);
    }

    // ── (c) absent flag unchanged ────────────────────────────────────────

    public function testAbsentKindsBehavesAsBefore(): void
    {
        [$exit, $output] = $this->runArgv([]);
        self::assertSame(0, $exit);
        self::assertStringNotContainsString('--kinds invalid', $output);
    }

    // ── (d) construction doctrine stands — only admission tightened ──────

    public function testConfigEmptyListMeansAllConstructionRuleIsUntouched(): void
    {
        $config = new Config(...['paths' => [$this->corpusDir()], 'exclude' => [], 'allowedKinds' => []]);
        self::assertSame([], $config->allowedKinds,
            'Config still accepts an empty roster meaning all kinds — the widening was never a Config bug');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function assertEmptyRosterRefusal(string $argvToken): void
    {
        [$exit, $output] = $this->runArgv([$argvToken]);
        self::assertSame(2, $exit, "'{$argvToken}' must refuse at admission (exit 2), never widen silently");

        $line = self::firstLine($output);
        self::assertStringStartsWith('phpdup: --kinds invalid:', $line,
            'the refusal keeps the existing flag-naming shape');
        self::assertStringContainsString('empty', $line, 'the refusal must name the empty roster');
        self::assertStringContainsString('not accepted', $line, 'the refusal must say empty is not accepted');
        self::assertStringContainsString('Valid: ' . implode(',', BlockExtractor::ALL_KINDS), $line,
            'the refusal carries the valid vocabulary like the invalid-entry arm');
        // The pipeline never ran: the refusal line is the WHOLE output.
        self::assertSame($line, trim($output), 'nothing may follow a usage refusal — the run must not start');
    }

    /** @return array<string, array{0: string}> */
    public static function emptyRosterSpellingProvider(): array
    {
        return [
            'empty'         => ['--kinds='],
            'single comma'  => ['--kinds=,'],
            'triple comma'  => ['--kinds=,,,'],
            'space'         => ['--kinds= '],
            'spaced commas' => ['--kinds= , ,'],
        ];
    }

    private static function firstLine(string $output): string
    {
        return trim(explode("\n", trim($output))[0]);
    }

    /**
     * @param list<string> $tail
     * @return array{0: int, 1: string}
     */
    private function runArgv(array $tail): array
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());

        $output = new BufferedOutput();
        // ArgvInput strips argv[0] as the script name (the bin/phpdup shape).
        // Refusal doors sit before pipeline work; the tiny single-function
        // corpus keeps the admitted arms honest (and cluster-free: exit 0).
        $exit = $app->run(new ArgvInput(array_merge(
            ['phpdup', 'analyze', $this->corpusDir(), '--no-cache'],
            $tail,
        )), $output);

        return [$exit, $output->fetch()];
    }

    private function corpusDir(): string
    {
        if ($this->corpusDir === null) {
            $this->corpusDir = sys_get_temp_dir() . '/phpdup-S07-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($this->corpusDir, 0o777, true);
            file_put_contents($this->corpusDir . '/a.php', "<?php\nfunction a(): int { return 1; }\n");
        }
        return $this->corpusDir;
    }
}
