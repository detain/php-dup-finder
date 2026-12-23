<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Cli\Pager;
use Phpdup\Cli\ProfileRegistry;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Pipeline\Stage;
use Phpdup\Reporting\ClusterSort;
use Phpdup\Tui\TuiRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * E-49 (php-dup-finder-once-029): refusal text derives from the accepted
 * value roster.
 *
 * The finding class: a hand-maintained "must be X|Y" string drifts from the
 * set the parser actually admits — `--optional-blocks must be on|off` while
 * eight spellings sail through, the `--dry-run` refusal naming an incomplete
 * value set. A user obeying the error picks a spelling it forbids and cannot
 * understand the second rejection. The fix is single-sourcing (const/enum
 * join into the message); THIS test is the belt that keeps it true:
 *
 *  Tier A — roster equality: for every option with a parser-enforced
 *      accepted set, probe a rejected spelling through the real argv door
 *      (exit 2), extract the roster the refusal prints, and compare it
 *      SET-EQUAL to the authoritative parser-side source (a Command const
 *      read by reflection, a public shared const, or the enum's own
 *      values). Missing spellings AND invented spellings both fail.
 *  Tier B — advert honesty: every spelling the refusal advertises really
 *      admits (no 'must be'/'invalid'/'use one of' door named for the flag,
 *      never exit 2). The once-029 bug lived in this direction: the printed
 *      set was a strict subset of the accepted one.
 *
 * Exemptions (documented, not silent):
 *  - `--scope` has NO closed CLI parser set (open set: ladder words plus
 *    any repo label; only the empty string is refused) — its inline list is
 *    advisory vocabulary and the belt's equality has no parser side to
 *    compare against.
 *  - `--pager=always` is skipped in Tier B: "always" is an honored user
 *    request that SPAWNS the pager (Pager::send enforces spawn-time
 *    honesty), which a non-TTY unit lane must not do. Admission itself is
 *    proven by Tier A; the mode's spawn behavior has its own PagerTest.
 *  - Config-file-side grammars ("… must be a boolean" throws inside
 *    Config/ConfigLoader) live outside src/Cli/Command.php and outside
 *    this step's locks; this belt covers the argv refusal doors.
 *
 * The argv tokenizer is driven in-process (Application::run, auto-exit
 * off) exactly like KindsEmptyRosterAdmissionTest/SortHelpBeltTest: these
 * doors ARE the argv admission path, so ArrayInput/CommandTester would
 * test a shape the live CLI never takes.
 */
final class CommandRefusalRosterTest extends TestCase
{
    // ── Tier A: printed roster == parser set ─────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: list<string>}>
     */
    public static function rosterSeatProvider(): array
    {
        $boolRoster = [...self::commandConst('BOOL_FLAG_TRUE_SPELLINGS'), ...self::commandConst('BOOL_FLAG_FALSE_SPELLINGS')];

        return [
            'optional-blocks' => ['--optional-blocks', 'perhaps', 'must be one of ', '|', $boolRoster],
            'dry-run'         => ['--dry-run', 'perhaps', 'must be one of ', '|', $boolRoster],
            'scorer'          => ['--scorer', 'quantum', 'must be one of ', '|', self::commandConst('SCORERS')],
            'score-mode'      => ['--score-mode', 'quantum', 'must be one of ', '|', Config::SCORE_MODES],
            'kinds'           => ['--kinds', 'boguskind', 'Valid: ', ',', BlockExtractor::ALL_KINDS],
            'profile'         => ['--profile', 'nope', 'must be one of ', '|', [...ProfileRegistry::bundled()->listAvailable(), 'auto']],
            'stage'           => ['--stage', 'quantum', 'must be one of ', '|', array_map(static fn (Stage $s): string => $s->value, Stage::ordered())],
            'theme'           => ['--theme', 'nope', 'must be one of ', '|', TuiRunner::knownThemes()],
            'pager'           => ['--pager', '7', 'must be one of ', '|', Pager::MODES],
            'sort'            => ['--sort', 'boguskey', 'use one of: ', ', ', ClusterSort::ALL_KEYS],
        ];
    }

    /**
     * @param list<string> $accepted
     */
    #[DataProvider('rosterSeatProvider')]
    public function testRefusalRosterEqualsTheParserSet(string $flag, string $bogus, string $marker, string $delimiter, array $accepted): void
    {
        [$exit, $output] = $this->runArgv(["{$flag}={$bogus}"]);
        self::assertSame(2, $exit, "{$flag}={$bogus} must refuse at admission (exit 2)");

        $line = self::refusalLine($output, $flag);
        self::assertStringContainsString($marker, $line,
            "the {$flag} refusal must print its roster after '{$marker}': {$line}");

        $printed = self::printedRoster($line, $marker, $delimiter);
        $expected = $accepted;
        sort($expected);
        sort($printed);
        self::assertSame($expected, $printed,
            "the {$flag} refusal roster must equal the parser's accepted set — once-029's drift class is a printed set that is not the parsed set");
    }

    /**
     * The zip contract behind the boolean display roster: the truthy and
     * falsy halves are parallel arrays (each truthy printed next to its
     * falsy twin). A length drift would silently truncate the roster.
     */
    public function testBooleanSpellingsHalvesStayParallel(): void
    {
        $truthy = self::commandConst('BOOL_FLAG_TRUE_SPELLINGS');
        $falsy  = self::commandConst('BOOL_FLAG_FALSE_SPELLINGS');
        self::assertSameSize($falsy, $truthy, 'the bool-spelling halves must stay the same length (zip precondition)');
        $merge = [...$truthy, ...$falsy];
        self::assertCount(\count($merge), array_unique($merge), 'the accepted spellings must be distinct');
    }

    // ── Tier B: every advertised spelling really admits ──────────────────

    /**
     * Seats whose full accepted set is small enough to probe; the rest get
     * head/tail (or an explicitly curated list) via advertisedProbes().
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function fullRosterProbeProvider(): array
    {
        $boolRoster = [...self::commandConst('BOOL_FLAG_TRUE_SPELLINGS'), ...self::commandConst('BOOL_FLAG_FALSE_SPELLINGS')];

        return [
            'optional-blocks' => ['--optional-blocks', $boolRoster],
            'dry-run'         => ['--dry-run', $boolRoster],
            'scorer'          => ['--scorer', self::commandConst('SCORERS')],
            'score-mode'      => ['--score-mode', Config::SCORE_MODES],
            'stage'           => ['--stage', array_map(static fn (Stage $s): string => $s->value, Stage::ordered())],
            'pager'           => ['--pager', ['auto', 'never']], // 'always' spawns — see class docblock
        ];
    }

    /**
     * @param list<string> $spellings
     */
    #[DataProvider('fullRosterProbeProvider')]
    public function testEveryAdvertisedSpellingAdmits(string $flag, array $spellings): void
    {
        foreach ($spellings as $spelling) {
            $this->assertAdvertisedSpellingAdmits($flag, $spelling);
        }
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function edgeSpellingProbeProvider(): array
    {
        $kinds = BlockExtractor::ALL_KINDS;
        $themes = TuiRunner::knownThemes();
        $keys = ClusterSort::ALL_KEYS;
        $profiles = [...ProfileRegistry::bundled()->listAvailable(), 'auto'];

        return [
            'kinds-edges'   => ['--kinds', [$kinds[0], $kinds[\count($kinds) - 1]]],
            'profile-edges' => ['--profile', [$profiles[0], 'auto']],
            'theme-edges'   => ['--theme', [$themes[0], $themes[\count($themes) - 1]]],
            'sort-edges'    => ['--sort', [$keys[0], $keys[\count($keys) - 1]]],
        ];
    }

    /**
     * @param list<string> $spellings
     */
    #[DataProvider('edgeSpellingProbeProvider')]
    public function testAdvertisedEdgeSpellingsAdmit(string $flag, array $spellings): void
    {
        foreach ($spellings as $spelling) {
            $this->assertAdvertisedSpellingAdmits($flag, $spelling);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function assertAdvertisedSpellingAdmits(string $flag, string $spelling): void
    {
        [$exit, $output] = $this->runArgv(["{$flag}={$spelling}"]);

        $doorLines = array_values(array_filter(
            explode("\n", $output),
            static fn (string $l): bool => str_contains($l, 'must be') || str_contains($l, 'invalid') || str_contains($l, 'use one of'),
        ));
        foreach ($doorLines as $line) {
            self::assertStringNotContainsString($flag, $line,
                "{$flag}={$spelling} is on the refusal's own roster — it must not be refused (advert line: {$line})");
        }
        self::assertNotSame(2, $exit,
            "{$flag}={$spelling} is on the refusal's own roster — admission must not answer exit 2:\n{$output}");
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

    /**
     * The refusal line for a flag: the first line carrying the phpdup
     * error voice AND the flag name. Usage refusals print before any
     * report body, so at most one line can qualify.
     */
    private static function refusalLine(string $output, string $flag): string
    {
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, 'phpdup: ') && str_contains($line, $flag)) {
                return trim($line);
            }
        }
        self::fail("no phpdup refusal line naming {$flag} in output:\n{$output}");
    }

    /**
     * @return list<string>
     */
    private static function printedRoster(string $line, string $marker, string $delimiter): array
    {
        $pos = strpos($line, $marker);
        self::assertIsInt($pos);
        $segment = substr($line, $pos + \strlen($marker));
        // The --sort wrap terminates the clause with '.', the sentence's
        // own; strip only the trailing terminator so 'name.' never beats
        // the equality against the parser's bare key.
        $segment = rtrim(trim($segment), '.');
        $tokens = array_values(array_filter(array_map('trim', explode($delimiter, $segment)), static fn (string $t): bool => $t !== ''));
        return $tokens;
    }

    /**
     * Parser-side source for the single-sourced Command consts (private by
     * design — the class owns the grammar; the belt reads it by reflection).
     *
     * @return list<string>
     */
    private static function commandConst(string $name): array
    {
        $value = (new \ReflectionClass(Command::class))->getConstant($name);
        self::assertIsArray($value, "Command::{$name} must exist — the refusal text is required to derive from it");
        /** @var list<string> $value */
        return $value;
    }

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

    private function corpusDir(): string
    {
        if ($this->corpusDir === null) {
            $this->corpusDir = sys_get_temp_dir() . '/phpdup-E49-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($this->corpusDir, 0o777, true);
            file_put_contents($this->corpusDir . '/a.php', "<?php\nfunction a(): int { return 1; }\n");
        }
        return $this->corpusDir;
    }
}
