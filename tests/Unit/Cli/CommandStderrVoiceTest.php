<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * into a JSON consumer could find refusal prose (`phpdup: ` woven INTO the
 * stdout payload, because every refusal and halt in Command wrote to the
 * same stream as the report body. Command routes the whole refusal/halt
 * voice through stderrVenue() — the E-04-agreed ConsoleOutputInterface
 * door: a real console run answers getErrorOutput(); a BufferedOutput host
 * (unit pins, CommandTester) has no second stream, so the voice stays in
 * the buffer the test already reads. Wording is byte-frozen — only the
 * STREAM moved.
 *
 * Rider J (E-15/F2) hardening: the original file pinned ONE moved voice
 * end-to-end (the path door). The suite now grew a generated roster:
 *
 *  (e) testEachStderrVoiceSpeaksOnlyOnTheErrorStream — a data-provider loop
 *      over the live refusal vocabulary (31 seats — every argv-triggerable
 *      emit site of Command.php's anchored `<error>phpdup: ` family): exit code,
 *      the E-51 jargon
 *      screen reused from UserMessageJargonBeltTest's own constants; the E-15 stream split,
 *      and the `phpdup: ` head of the spoken message — scratch paths are seeded
 *      from the row's own seat name (fix M4), so legs speak byte-identically
 *      across repeated runs;
 *  (f) testTheRefusalVoiceRosterIsClosed — a nikic/php-parser walk of
 *      src/Cli/Command.php enumerates EVERY emit site whose argument
 *      carries an `<error>phpdup: ` literal; each distinct fragment must
 *      be either a provider seat or a named NON_TRIGGERABLE exemption
 *      (signal arms, the watch-cwd const, the apply-window family) — a new
 *      refusal literal without a roster entry reddens the suite, and a
 *      stale entry reddens it too;
 *  (g) testEveryRefusalEmitSiteRoutesThroughTheStderrVenue — the same walk
 *      asserts per SITE that the emit chain reads `stderrVenue(`: a new
 *      refusal that skips the door is caught without needing a runtime leg.
 *
 * Row identity (fix round M1): the closed set binds rows to SOURCE LITERALS,
 * and every seat speaks a pairwise-distinct head (asserted in (f)), so no row
 * can collapse into a sibling. Deleting a row that owns a unique fragment
 * reddens (f) as an orphaned literal — craft-pair evidence lives in the rider
 * report. The seats sharing a bare transport fragment are ADDITIVE triggers,
 * not aliases: each owns its own argv, spoken message and exit code and is
 * runtime-proven on leg (e); the closed set deliberately pins vocabulary at
 * the literal, not at the trigger spelling, so removing one of a shared-
 * fragment pair removes its runtime proof without orphaning a literal —
 * disclosed here, not silently claimed complete at row granularity.
 *
 * The hand-listed pins (a)-(d) stay verbatim: the loop subsumes their
 * assertions, but they are the E-15 acceptance story at the real launcher,
 * the real-success parity, and both door arms — deleting them would weaken
 * the file's own provenance.
 */
final class CommandStderrVoiceTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    /** Repo root — every fixture path resolves from the test file, never the caller's cwd. */
    private const ROOT = __DIR__ . '/../../..';

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            $this->removeTree($dir);
        }
        $this->scratchDirs = [];
    }

    // ── (a)-(d) the original E-15 acceptance pins ─────────────────────────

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

    // ── (e) rider J: the generated voice roster ───────────────────────────

    /**
     * Every refusal voice Command can speak from argv. Exit codes and
     * spoken heads were probed against the real launcher (rider dossier);
     * the fragment column is pinned against the AST walk in (f) — wording
     * drift without a deliberate provider edit reddens the closed set.
     *
     * mode 'pre'  — the door fires before any report bytes: stdout EXACTLY
     *               empty (the strict E-15 posture).
     * mode 'post' — the refusal postcedes the report render (CI gate trips,
     *               the all-skipped door, the baseline gate): the report
     *               body legitimately rides stdout, so the leg asserts the
     *               refusal sentence is NOT in stdout while riding stderr.
     *
     * @return array<string, array{0: int, 1: string, 2: string, 3: string, 4: string, 5: string}>
     *         exit, source fragment, spoken head, mode, venue, seat name
     */
    public static function stderrVoiceProvider(): array
    {
        $rows = [
            'path-missing' => [
                2, '<error>phpdup: path not found: ', 'phpdup: path not found:', 'pre', 'launcher',
            ],
            'one-path' => [
                2, '<error>phpdup: at least one path is required.</error>',
                'phpdup: at least one path is required.', 'pre', 'inproc',
            ],
            'requires-value' => [
                2,
                '<error>phpdup: The "%s" option requires a value. A value that begins with "-" is only admitted attached to the flag, e.g. %s=<value></error>',
                'phpdup: The "--limit" option requires a value.', 'pre', 'inproc',
            ],
            'debug-log-unwritable' => [
                2, '<error>phpdup: --debug-log path is not writable: ',
                'phpdup: --debug-log path is not writable:', 'pre', 'inproc',
            ],
            'diff-base-mismatch' => [
                2,
                '<error>phpdup: --diff-base %s: no changed files match the named scan %s; refusing the unscoped full scan%s</error>',
                'phpdup: --diff-base ', 'pre', 'inproc',
            ],
            'scorer' => [
                2, '<error>phpdup: --scorer must be one of ', 'phpdup: --scorer must be one of', 'pre', 'inproc',
            ],
            'score-mode' => [
                2, '<error>phpdup: --score-mode must be one of %s</error>',
                'phpdup: --score-mode must be one of', 'pre', 'inproc',
            ],
            'scope-empty' => [
                2,
                '<error>phpdup: --scope must be a non-empty value (all|single|multi|intra-file|intra-package|cross-package|cross-repo|&lt;repo-label&gt;)</error>',
                'phpdup: --scope must be a non-empty value', 'pre', 'inproc',
            ],
            'optional-blocks' => [
                2, '<error>phpdup: --optional-blocks must be one of ',
                'phpdup: --optional-blocks must be one of', 'pre', 'inproc',
            ],
            'sort-bogus' => [
                2, '<error>phpdup: --sort %s.</error>', 'phpdup: --sort Invalid sort key', 'pre', 'inproc',
            ],
            'kinds-empty' => [
                2, '<error>phpdup: --kinds invalid: empty roster is not accepted. Valid: %s</error>',
                'phpdup: --kinds invalid: empty roster is not accepted.', 'pre', 'inproc',
            ],
            'kinds-bogus' => [
                2, '<error>phpdup: --kinds invalid: %s. Valid: %s</error>',
                'phpdup: --kinds invalid: boguskind.', 'pre', 'inproc',
            ],
            'stage' => [
                2, '<error>phpdup: --stage must be one of ~</error>', 'phpdup: --stage must be one of', 'pre', 'inproc',
            ],
            'theme' => [
                2, '<error>phpdup: --theme must be one of %s</error>', 'phpdup: --theme must be one of', 'pre', 'inproc',
            ],
            'tui-not-a-tty' => [
                2, '<error>phpdup: --tui needs an interactive terminal; this output is not a TTY.</error>',
                'phpdup: --tui needs an interactive terminal', 'pre', 'launcher',
            ],
            'pager' => [
                2, '<error>phpdup: --pager must be one of ', 'phpdup: --pager must be one of', 'pre', 'inproc',
            ],
            'dry-run' => [
                2, '<error>phpdup: --dry-run must be one of ', 'phpdup: --dry-run must be one of', 'pre', 'inproc',
            ],
            'ml-pair-scheme' => [
                2, '<error>phpdup: %s</error>', 'phpdup: --ml-pair-url must be an http(s) URL', 'pre', 'inproc',
            ],
            'config-type' => [
                2, '<error>phpdup: ', 'phpdup: apply must be a boolean', 'pre', 'inproc',
            ],
            'config-plugins-list' => [
                2, '<error>phpdup: ', 'phpdup: normalization.plugins must be an array', 'pre', 'inproc',
            ],
            'runtime-int' => [
                2, '<error>phpdup: ', 'phpdup: max_memory must be an integer', 'pre', 'inproc',
            ],
            'report-write-fail' => [
                1, '<error>phpdup: ', 'phpdup: creating directory ', 'post', 'inproc',
            ],
            'validate-no-config' => [
                2, '<error>phpdup: --validate-config requires --config=FILE</error>',
                'phpdup: --validate-config requires --config=FILE', 'pre', 'inproc',
            ],
            'validate-missing-file' => [
                2, '<error>phpdup: config file not found: ', 'phpdup: config file not found:', 'pre', 'inproc',
            ],
            'validate-not-regular' => [
                2, '<error>phpdup: config file could not be read (not a regular file): ',
                'phpdup: config file could not be read (not a regular file):', 'pre', 'inproc',
            ],
            'validate-broken-json' => [
                2, '<error>phpdup: config file ', 'phpdup: config file is not valid JSON', 'pre', 'inproc',
            ],
            'validate-bad-int' => [
                2, '<error>phpdup: ', 'phpdup: min_block_size must be an integer', 'pre', 'inproc',
            ],
            'fail-on-impact' => [
                3, '<error>phpdup: --fail-on-impact gate tripped — max cluster impact ',
                'phpdup: --fail-on-impact gate tripped', 'post', 'inproc',
            ],
            'max-clusters' => [
                3, '<error>phpdup: --max-clusters gate tripped — ',
                'phpdup: --max-clusters gate tripped', 'post', 'inproc',
            ],
            'scan-skipped-every-file' => [
                2, '<error>phpdup: scan skipped every file — 0 files analyzed; ',
                'phpdup: scan skipped every file', 'post', 'inproc',
            ],
            'baseline-new-clusters' => [
                4, '<error>phpdup: ~ found since baseline~ — exit 4</error>',
                'phpdup: 1 new duplicate cluster found since baseline', 'post', 'launcher-pair',
            ],
        ];

        $out = [];
        foreach ($rows as $seat => [$exit, $fragment, $spoken, $mode, $venue]) {
            $out[$seat] = [$exit, $fragment, $spoken, $mode, $venue, $seat];
        }
        return $out;
    }

    /**
     * Refusals speak the `phpdup: ` voice on stderr, never on stdout
     * (E-15), and never with build jargon (E-51 word set).
     */
    #[DataProvider('stderrVoiceProvider')]
    public function testEachStderrVoiceSpeaksOnlyOnTheErrorStream(
        int $exit,
        string $fragment,
        string $spoken,
        string $mode,
        string $venue,
        string $seat,
    ): void {
        [$code, $stdout, $stderr] = $this->speak($seat, $venue);

        self::assertSame($exit, $code, "seat {$seat}: refusal/halt verdict parity");
        self::assertNotSame('', $stderr, "seat {$seat}: the refusal voice must be spoken somewhere");
        self::assertStringStartsWith('phpdup: ', self::firstLine($stderr),
            "seat {$seat}: the error stream's head is the prefixed refusal, not decoration");
        self::assertStringContainsString($spoken, $stderr, "seat {$seat}: the spoken message lands on stderr");

        if ($mode === 'pre') {
            self::assertSame('', $stdout, "seat {$seat}: stdout carries zero bytes on a pre-report refusal");
        } else {
            self::assertStringNotContainsString($spoken, $stdout,
                "seat {$seat}: post-report doors may render the body on stdout, never the refusal sentence");
        }

        self::assertNoUnclearedJargon($stderr, $seat);
    }

    // ── (f)+(g) rider J: the closed set over the real literals ────────────

    /**
     * Voices the argv doors cannot reach. Each MUST be pinned by the named
     * venue elsewhere — that is what keeps the exemption honest: the stream
     * law for these rides test (g)'s static routing audit plus the named
     * sibling pins. A moved literal or a deleted venue file reddens (f).
     *
     * @return array<string, array{0: string, 1: string}> fragment => [family, pin venues]
     */
    private static function nonTriggerableVoices(): array
    {
        return [
            '<error>phpdup: apply refused — the apply directory ' => [
                'apply-window family',
                'tests/Integration/ApplyEndToEndTest.php + tests/Unit/Refactor/ApplyRefusalFamilyBeltTest.php',
            ],
            '<error>phpdup: real apply refused — the apply directory ' => [
                'apply-window family',
                'tests/Integration/ApplyEndToEndTest.php + tests/Unit/Refactor/ApplyRefusalFamilyBeltTest.php',
            ],
            '<error>phpdup: real apply refused — the --apply-dir target ' => [
                'apply-window family',
                'tests/Integration/ApplyEndToEndTest.php + tests/Unit/Refactor/ApplyRefusalFamilyBeltTest.php',
            ],
            '<error>phpdup: real apply refused — ' => [
                'apply-window family',
                'tests/Integration/ApplyEndToEndTest.php + tests/Unit/Refactor/ApplyRefusalFamilyBeltTest.php',
            ],
            '<error>phpdup: interrupted by user (SIGINT) during apply — every in-flight write was rolled back; already-committed clusters keep their rewrites</error>' => [
                'signal arm (exit 130)',
                'tests/Unit/Watch/WatchSignalContractTest.php + tests/Unit/Refactor/ApplyRefusalFamilyBeltTest.php',
            ],
            '<error>phpdup: watch refused — cwd is unavailable — pass an explicit path to watch</error>' => [
                'watch-cwd const (two emit sites)', 'tests/Unit/Watch/CommandWatchCwdRefusalTest.php',
            ],
        ];
    }

    public function testTheRefusalVoiceRosterIsClosed(): void
    {
        $discovered = self::discoveredFragments();
        $providerFragments = array_values(array_unique(array_column(self::stderrVoiceProvider(), 1)));
        $exemptFragments = array_keys(self::nonTriggerableVoices());

        $covered = [...$providerFragments, ...$exemptFragments];

        $orphans = array_values(array_diff($discovered, $covered));
        self::assertSame([], $orphans,
            "a '<error>phpdup: ' refusal literal in Command.php joined the vocabulary without a roster entry "
            . '(add a stderrVoiceProvider seat if argv can trigger it, or a nonTriggerableVoices exemption naming '
            . 'its pin venue): ' . implode(' || ', $orphans));

        $stale = array_values(array_diff($covered, $discovered));
        self::assertSame([], $stale,
            'the voice roster carries fragments no longer emitted by Command.php — remove or update them: '
            . implode(' || ', $stale));

        self::assertGreaterThanOrEqual(8, count($providerFragments),
            'RIDER-J (E-15/F2): the loop must keep its >= 8-voice floor (distinct provider fragments)');

        // Rider J fix (M1): per-row liveness — every seat must speak a head no other
        // seat speaks, so no row can silently collapse into a duplicate of a sibling.
        $heads = array_column(self::stderrVoiceProvider(), 2);
        self::assertCount(count($heads), array_unique($heads),
            'every provider seat must carry its own identifiable spoken head (no collapsing rows)');

        foreach (self::nonTriggerableVoices() as $family => [$familyName, $venue]) {
            unset($family);
            foreach (explode(' + ', $venue) as $path) {
                self::assertFileExists(dirname(__DIR__, 3) . '/' . $path,
                    "exemption venue {$path} for family {$familyName} must exist");
            }
        }
    }

    public function testEveryRefusalEmitSiteRoutesThroughTheStderrVenue(): void
    {
        $unrouted = [];
        foreach (self::refusalEmitSites() as $site) {
            if (!$site['routed']) {
                $unrouted[] = sprintf('Command.php:%d [%s]', $site['line'], $site['fragment']);
            }
        }
        self::assertSame([], $unrouted,
            "refusal literals must be emitted through self::stderrVenue( — an unrouted '<error>phpdup: ' site "
            . 'puts the refusal on the report stream (E-15 law): ' . implode(' || ', $unrouted));
    }

    /**
     * @return list<array{line: int, fragment: string, routed: bool}>
     */
    private static function refusalEmitSites(): array
    {
        $parser = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse((string) file_get_contents(self::ROOT . '/src/Cli/Command.php'));
        self::assertIsArray($ast, 'src/Cli/Command.php must parse — the belt reads the real AST, never a regex over prose');

        $collector = new RefusalEmitSiteCollector(new \PhpParser\PrettyPrinter\Standard());
        $traverser = new \PhpParser\NodeTraverser();
        $traverser->addVisitor($collector);
        $traverser->traverse($ast);

        return $collector->sites;
    }

    /** @return list<string> distinct anchored fragments, provider-matchable */
    private static function discoveredFragments(): array
    {
        $fragments = [];
        foreach (self::refusalEmitSites() as $site) {
            $fragments[$site['fragment']] = true;
        }
        return array_keys($fragments);
    }

    // ── seat runners ───────────────────────────────────────────────────────

    /**
     * Run one provider seat and hand back the split streams.
     *
     * @return array{0: int, 1: string, 2: string} [exit, stdout, stderr]
     */
    private function speak(string $seat, string $venue): array
    {
        if ($venue === 'launcher') {
            [$code, $streams] = $this->runLauncher($this->argvFor($seat));
            return [$code, $streams[0], $streams[1]];
        }
        if ($venue === 'launcher-pair') {
            [$first, $second] = $this->baselineRuns();
            [$code] = $this->runLauncher($first);
            self::assertSame(0, $code, 'baseline seeding (run 1) must admit and complete');
            [$code, $streams] = $this->runLauncher($second);
            return [$code, $streams[0], $streams[1]];
        }

        $console = new FakeConsoleOutput();
        $code = $this->applicationWith()->run(new ArgvInput(array_merge(['phpdup'], $this->argvFor($seat))), $console);
        return [$code, $console->getMainBuffer(), $console->errorStream->fetch()];
    }

    /**
     * The argv tail per seat, building whatever scratch the door needs.
     *
     * @return list<string>
     */
    private function argvFor(string $seat): array
    {
        $corpus = $this->smallCorpus();
        $probe = static fn (array $tail): array => array_merge(['analyze', $corpus, '--no-cache'], $tail);

        switch ($seat) {
            case 'path-missing':
                return ['analyze', sys_get_temp_dir() . '/phpdup-rj-definitely-missing-path-missing', '--no-cache'];
            case 'one-path':
                return ['analyze', '--no-cache'];
            case 'requires-value':
                return $probe(['--limit']);
            case 'debug-log-unwritable':
                return $probe(['--debug-log=' . $this->scratchDir('dbg') . '/no-such-dir/x.log']);
            case 'diff-base-mismatch':
                return ['analyze', $this->gitScratchRepo() . '/sub', '--no-cache', '--diff-base=HEAD'];
            case 'scorer':
                return $probe(['--scorer=quantum']);
            case 'score-mode':
                return $probe(['--score-mode=quantum']);
            case 'scope-empty':
                return $probe(['--scope=']);
            case 'optional-blocks':
                return $probe(['--optional-blocks=perhaps']);
            case 'sort-bogus':
                return $probe(['--sort=boguskey']);
            case 'kinds-empty':
                return $probe(['--kinds=']);
            case 'kinds-bogus':
                return $probe(['--kinds=boguskind']);
            case 'stage':
                return $probe(['--stage=quantum']);
            case 'theme':
                return $probe(['--theme=nope']);
            case 'tui-not-a-tty':
                return $probe(['--tui']);
            case 'pager':
                return $probe(['--pager=7']);
            case 'dry-run':
                return $probe(['--dry-run=perhaps']);
            case 'ml-pair-scheme':
                return $probe(['--ml-pair-url=ftp://sidecar.invalid/score-pair']);
            case 'config-type':
                return $probe(['--config=' . $this->configFile(['apply' => 'yes'])]);
            case 'config-plugins-list':
                return $probe(['--config=' . $this->configFile(['normalization' => ['plugins' => 'nope']])]);
            case 'runtime-int':
                return $probe(['--max-memory=abc']);
            case 'report-write-fail':
                // a regular file squatting on the parent directory name: the
                // sink venue refuses deterministically on every platform,
                // no root-privilege or PATH assumptions.
                $blocker = $this->scratchDir('sink') . '/blocker';
                file_put_contents($blocker, 'x');
                return $probe(['--json=' . $blocker . '/out.json']);
            case 'validate-no-config':
                return $probe(['--validate-config']);
            case 'validate-missing-file':
                return $probe(['--validate-config', '--config=' . $this->scratchDir('cfg') . '/absent.json']);
            case 'validate-not-regular':
                return $probe(['--validate-config', '--config=' . $this->scratchDir('adir')]);
            case 'validate-broken-json':
                return $probe(['--validate-config', '--config=' . $this->rawConfigFile('{ not json')]);
            case 'validate-bad-int':
                return $probe(['--validate-config', '--config=' . $this->configFile(['min_block_size' => 'abc'])]);
            case 'fail-on-impact':
                return ['analyze', self::ROOT . '/tests/Fixtures/notify', '--no-cache', '--fail-on-impact=1'];
            case 'max-clusters':
                return ['analyze', self::ROOT . '/tests/Fixtures/notify', self::ROOT . '/tests/Fixtures/optional',
                    '--no-cache', '--max-clusters=1'];
            case 'scan-skipped-every-file':
                return ['analyze', $this->escapeSymlinkDir(), '--no-cache'];
            case 'baseline-new-clusters':
                throw new \LogicException('the baseline pair seat is served by speak() via baselineRuns()');
        }

        throw new \LogicException("unknown voice seat: {$seat}");
    }

    // ── scratch builders ───────────────────────────────────────────────────

    /**
     * The baseline pair: run 1 records the corpus fingerprints, run 2 grows
     * the corpus with the notify family so exactly one cluster is new — the
     * exit-4 gate headline.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function baselineRuns(): array
    {
        $baseline = $this->scratchDir('base') . '/baseline.json';
        return [
            ['analyze', self::ROOT . '/tests/Fixtures/optional', '--no-cache', '--baseline-out=' . $baseline],
            ['analyze', self::ROOT . '/tests/Fixtures/optional', self::ROOT . '/tests/Fixtures/notify',
                '--no-cache', '--baseline=' . $baseline],
        ];
    }

    /**
     * A committed scratch git repository whose tracked sub/ directory never
     * changes: scanning it with --diff-base=HEAD yields an empty cohort, the
     * exact :986 refusal posture.
     */
    private function gitScratchRepo(): string
    {
        $repo = $this->scratchDir('repo');
        mkdir($repo . '/sub');
        file_put_contents($repo . '/sub/Inside.php', "<?php\nfunction inside(): int { return 3; }\n");
        $git = static function (string $command) use ($repo): void {
            $code = 0;
            $lines = [];
            // Rider J fix (M4): no inheritable environment leathers — HOME is boxed
            // into the scratch repo itself so a user ~/.gitconfig (or its absence)
            // can never flip these legs between runs; identity comes from the
            // repo-local config below, and every date is pinned. An exec-level
            // failure still means "git is unavailable" and skips loudly.
            $env = ['HOME' => $repo, 'GIT_AUTHOR_DATE' => '2020-01-01T00:00:00 +0000',
                'GIT_COMMITTER_DATE' => '2020-01-01T00:00:00 +0000'];
            $process = proc_open(
                ['git', '-C', $repo, ...preg_split('/\s+/', $command)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repo, $env);
            if (!is_resource($process)) {
                self::markTestSkipped('git is unavailable on this host (diff-base-mismatch seat)');
            }
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                self::markTestSkipped('git is unavailable on this host (diff-base-mismatch seat)');
            }
        };
        $git('init -q -b main');
        $git('config user.email probe@example.invalid');
        $git('config user.name probe');
        $git('add -A');
        $git('commit -qm seed');
        return $repo;
    }

    /**
     * A valid single-file PHP corpus the pre-report doors admit; the doors
     * the seat triggers fire before (or without ever reaching) scan work.
     */
    private function smallCorpus(): string
    {
        $dir = $this->scratchDir('corpus');
        file_put_contents($dir . '/a.php', "<?php\nfunction a(): int { return 1; }\n");
        return $dir;
    }

    /** @param array<string, mixed> $payload */
    private function configFile(array $payload): string
    {
        $dir = $this->scratchDir('cfgfile');
        $path = $dir . '/phpdup.json';
        file_put_contents($path, (string) json_encode($payload));
        return $path;
    }

    private function rawConfigFile(string $payload): string
    {
        $dir = $this->scratchDir('cfgraw');
        $path = $dir . '/phpdup.json';
        file_put_contents($path, $payload);
        return $path;
    }

    /**
     * A directory whose only entry is a symlink escaping the scan root:
     * FileScanner refuses it with a recorded skip note, so the walk yields
     * zero files while refusal evidence stands — the exact E-12 door. The
     * symlink posture is root-safe, unlike a chmod-000 probe.
     */
    private function escapeSymlinkDir(): string
    {
        $dir = $this->scratchDir('escape');
        if (!@symlink(\defined('PHP_WINDOWS_VERSION_MAJOR') ? 'C:\\Windows' : '/etc', $dir . '/escape')) {
            self::markTestSkipped('symlink creation is unavailable on this host (scan-skipped-every-file seat)');
        }
        return $dir;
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

    private function applicationWith(): Application
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());
        return $app;
    }

    private static function firstLine(string $text): string
    {
        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '') {
                return $line;
            }
        }
        return '';
    }

    /**
     * The E-51 word set, reused from the belt's own constants: a spoken
     * refusal may carry a covered word ONLY where the belt's dated allow
     * list already cleared the exact needle.
     */
    private static function assertNoUnclearedJargon(string $spoken, string $seat): void
    {
        $needles = array_column(UserMessageJargonBeltTest::ALLOW_LIST, 'needle');
        foreach (UserMessageJargonBeltTest::COVERED as $word => $pattern) {
            if (preg_match($pattern, $spoken) !== 1) {
                continue;
            }
            $cleared = false;
            foreach ($needles as $needle) {
                if (str_contains($spoken, $needle)) {
                    $cleared = true;
                    break;
                }
            }
            self::assertTrue($cleared,
                "seat {$seat}: spoken refusal carries jargon word '{$word}' without an E-51 allow-list needle");
        }
    }

    private function scratchDir(string $tag): string
    {
        // Rider J fix (M4): the scratch name derives deterministically from the row's
        // tag — UNIQUE across provider rows (every seat owns its own tag) and STABLE
        // across repeated runs, so a path echoed into a spoken voice never varies
        // between back-to-back runs. A leftover from a crashed run is cleared first.
        $dir = sys_get_temp_dir() . '/phpdup-rj-' . $tag;
        if (is_dir($dir)) {
            $this->removeTree($dir);
        }
        if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
            self::fail('cannot create scratch dir ' . $dir);
        }
        $this->scratchDirs[] = $dir;
        return $dir;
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
        // Rider J fix (M4): deterministic scratch names REUSE directories across runs,
        // so this sweep must clear what the legs actually leave behind — including a
        // git repo's dot-tree. The old glob() venue never descended into dot-entries,
        // so `.git` survived teardown and the next run's `commit` found nothing to do
        // (skipping the diff-base seat). Mirror of the repo's CacheBlobTest idiom,
        // plus a directory chmod so permissions cannot strand a re-run.
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @chmod($entry, 0o700);
                @rmdir($entry);
            }
        }
        @rmdir($dir);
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

/**
 * Rider J (E-15/F2): AST collector for the closed voice set. Every
 * writeln/write emit whose argument subtree carries an `<error>phpdup: `
 * literal is a refusal voice; its fragment (the exact source string that
 * opens the refusal, with `~` standing in for runtime interpolations) and
 * its routing through self::stderrVenue() are what the belt asserts.
 */
final class RefusalEmitSiteCollector extends \PhpParser\NodeVisitorAbstract
{
    /** @var list<array{line: int, fragment: string, routed: bool}> */
    public array $sites = [];

    public function __construct(private readonly \PhpParser\PrettyPrinter\Standard $printer)
    {
    }

    #[\Override]
    public function enterNode(\PhpParser\Node $node)
    {
        if (!$node instanceof \PhpParser\Node\Expr\MethodCall) {
            return null;
        }
        if (!($node->name instanceof \PhpParser\Node\Identifier)
            || !in_array($node->name->toString(), ['writeln', 'write'], true)) {
            return null;
        }
        $args = $node->getArgs();
        if ($args === []) {
            return null;
        }
        $fragment = self::anchorFragment($args[0]->value);
        if ($fragment === null) {
            return null;
        }
        $this->sites[] = [
            'line' => $node->getStartLine(),
            'fragment' => $fragment,
            'routed' => str_contains($this->printer->prettyPrintExpr($node->var), 'stderrVenue'),
        ];
        return null;
    }

    private static function anchorFragment(\PhpParser\Node\Expr $expr): ?string
    {
        foreach (self::stringParts($expr) as $part) {
            if (str_contains($part, '<error>phpdup: ')) {
                return $part;
            }
        }
        return null;
    }

    /** @return list<string> */
    private static function stringParts(\PhpParser\Node $expr): array
    {
        if ($expr instanceof \PhpParser\Node\Scalar\String_) {
            return [$expr->value];
        }
        if ($expr instanceof \PhpParser\Node\Scalar\InterpolatedString) {
            $text = '';
            foreach ($expr->parts as $part) {
                $text .= $part instanceof \PhpParser\Node\InterpolatedStringPart ? $part->value : '~';
            }
            return [$text];
        }
        if ($expr instanceof \PhpParser\Node\Expr\ClassConstFetch && $expr->name instanceof \PhpParser\Node\Identifier) {
            $value = (new \ReflectionClass(Command::class))->getConstant($expr->name->toString());
            return is_string($value) ? [$value] : [];
        }
        if ($expr instanceof \PhpParser\Node\Expr\BinaryOp\Concat) {
            return [...self::stringParts($expr->left), ...self::stringParts($expr->right)];
        }
        if ($expr instanceof \PhpParser\Node\Expr\FuncCall
            && $expr->name instanceof \PhpParser\Node\Name
            && strtolower($expr->name->toString()) === 'sprintf'
            && $expr->getArgs() !== []) {
            return self::stringParts($expr->getArgs()[0]->value);
        }
        return [];
    }
}
