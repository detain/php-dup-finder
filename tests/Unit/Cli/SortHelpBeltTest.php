<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\ClusterSort;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S23 (php-dup-finder-once-045 + once-046, the COPY-06/07 pair).
 *
 * Two promises, mechanically pinned:
 *
 * 1. The --sort help cell is GENERATED from ClusterSort::ALL_KEYS — the
 *    belt rebuilds the advertised key list from the description and
 *    asserts it equals the constant (order included). Hand-typed prose
 *    is how `score` and the +/- forms silently rotted out of the help;
 *    this belt makes drift fail loud instead.
 * 2. The --sort refusal line is ONE sentence: ClusterSort's exception
 *    messages are clauses that stop before the terminator, and the
 *    Command-level wrap is the sentence. The old template pasted a
 *    second "Valid keys: …" sentence behind a period-ending clause,
 *    minting the '…id.. Valid keys: …' seam.
 */
final class SortHelpBeltTest extends TestCase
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

    // ── promise 1: help generated from the constant ──────────────────────

    public function testSortHelpKeyListEqualsClusterSortAllKeys(): void
    {
        $description = (new Command())->getDefinition()->getOption('sort')->getDescription();

        self::assertSame(
            1,
            preg_match('~Keys: ([a-z|-]+)\.~', $description, $m),
            '--sort help must carry a "Keys: a|b|c." segment',
        );
        // Parity belt: the advertised vocabulary IS the constant — same
        // ten keys, same order. A hand-typed list drifts; this cannot.
        self::assertSame(
            ClusterSort::ALL_KEYS,
            explode('|', $m[1]),
            'help key list must equal ClusterSort::ALL_KEYS exactly',
        );
        self::assertCount(10, ClusterSort::ALL_KEYS);
        self::assertContains('score', explode('|', $m[1]), 'score is a real key and must be advertised');
    }

    public function testSortHelpDocumentsColonAndPlusMinusDirectionForms(): void
    {
        $description = (new Command())->getDefinition()->getOption('sort')->getDescription();

        self::assertStringContainsString('KEY:asc', $description);
        self::assertStringContainsString('KEY:desc', $description);
        self::assertStringContainsString('+KEY', $description, 'the ascending prefix must be documented');
        self::assertStringContainsString('-KEY', $description, 'the descending prefix must be documented');
    }

    public function testRenderedHelpCarriesTheSortCell(): void
    {
        [$exit, $output] = $this->runArgv(['--help']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('--sort=SORT', $output);
        self::assertStringContainsString('impact|score|members|block-size|lines|similarity|confidence|name|file|id', $output);
    }

    // ── promise 2: the refusal is one sentence, keys complete ────────────

    public function testBogusSortKeyRefusesWithOneSentenceListingEveryKey(): void
    {
        [$exit, $output] = $this->runArgv(['--sort', 'bogus']);
        self::assertSame(2, $exit, 'a usage refusal exits 2');

        $line = trim(explode("\n", trim($output))[0]);
        self::assertStringStartsWith('phpdup: --sort ', $line);
        self::assertStringContainsString('Invalid sort key "bogus"', $line);

        // Every key is listed — including score, which the old help prose
        // dropped and which the refusal must never drop again.
        foreach (ClusterSort::ALL_KEYS as $key) {
            self::assertMatchesRegularExpression(
                '/\b' . preg_quote($key, '/') . '\b/',
                $line,
                "refusal must list key '{$key}'",
            );
        }

        // ONE sentence: a single terminator, no '..' seam, and the
        // duplicated "Valid keys:" second sentence is gone.
        self::assertStringNotContainsString('..', $line, 'the clause/caller seam minted a doubled period');
        self::assertSame(1, substr_count($line, '.'), 'the refusal is exactly one sentence');
        self::assertStringNotContainsString('Valid keys:', $line, 'the second-sentence key list must not return');
    }

    public function testBogusSortDirectionRefusesWithOneSentence(): void
    {
        [$exit, $output] = $this->runArgv(['--sort', 'impact:sideways']);
        self::assertSame(2, $exit);

        $line = trim(explode("\n", trim($output))[0]);
        self::assertStringStartsWith('phpdup: --sort ', $line);
        self::assertStringContainsString("Invalid sort direction 'sideways'", $line);
        self::assertStringContainsString('+/-', $line, 'the refusal names the direction forms');
        self::assertStringNotContainsString('..', $line);
        self::assertSame(1, substr_count($line, '.'), 'the refusal is exactly one sentence');
    }

    public function testClusterSortMessagesStopBeforeEndingTheSentence(): void
    {
        // Acceptance 2: the clauses must NOT carry a terminator — the
        // caller owns the sentence end. A re-added period here re-mints
        // the seam this step cured.
        foreach ([
            ['bad', ''],   // bad key, default direction  → key clause
            ['impact', 'sideways'], // constructor direction clause
        ] as [$key, $direction]) {
            try {
                new ClusterSort($key, $direction !== '' ? $direction : 'up');
                self::fail("expected ClusterSort('{$key}', '{$direction}') to throw");
            } catch (\InvalidArgumentException $e) {
                self::assertStringEndsNotWith('.', $e->getMessage(), 'exception message must stay a clause');
            }
        }

        try {
            ClusterSort::parse('impact:sideways');
            self::fail('expected parse to throw on a bogus direction');
        } catch (\InvalidArgumentException $e) {
            self::assertStringEndsNotWith('.', $e->getMessage(), 'exception message must stay a clause');
        }
    }

    // ── vocabulary round-trip: advertised keys are parseable keys ────────

    public function testEveryAdvertisedKeyParsesInAllFourDirectionForms(): void
    {
        foreach (ClusterSort::ALL_KEYS as $key) {
            self::assertSame($key, ClusterSort::parse($key)->key);
            self::assertSame($key, ClusterSort::parse("{$key}:asc")->key);
            self::assertSame($key, ClusterSort::parse("{$key}:desc")->key);

            $plus = ClusterSort::parse("+{$key}");
            self::assertSame($key, $plus->key);
            self::assertSame(ClusterSort::DIRECTION_ASC, $plus->direction);

            $minus = ClusterSort::parse("-{$key}");
            self::assertSame($key, $minus->key);
            self::assertSame(ClusterSort::DIRECTION_DESC, $minus->direction);
        }
    }

    /**
     * Drive the real argv tokenizer in-process (Application::run with
     * auto-exit off) — same shape as NumericFlagCoercionTest: CommandTester
     * hands options through ArrayInput and can never reproduce the refusal
     * path the live CLI takes.
     *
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
        // The refusal doors all sit before pipeline work, so the positional
        // path is never scanned; the tiny corpus keeps the argv honest anyway.
        $exit = $app->run(new ArgvInput(array_merge(
            ['phpdup', 'analyze', $this->corpusDir()],
            $tail,
        )), $output);

        return [$exit, $output->fetch()];
    }

    private function corpusDir(): string
    {
        if ($this->corpusDir === null) {
            $this->corpusDir = sys_get_temp_dir() . '/phpdup-S23-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($this->corpusDir, 0o777, true);
            file_put_contents($this->corpusDir . '/a.php', "<?php\nfunction a(): int { return 1; }\n");
        }
        return $this->corpusDir;
    }
}
