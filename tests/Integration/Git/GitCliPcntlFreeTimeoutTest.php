<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use PHPUnit\Framework\TestCase;

/**
 * roster-S24 (php-dup-finder-roster-006) — the timeout kill is PCNTL-INDEPENDENT,
 * proved on a pcntl-less host shape, not just asserted in source.
 *
 * Completes the once-232/once-S109 arc (fix shipped inside once-S16's fold
 * 65adf9a as the documented honest absorption; once-S66 b7707c6 rewrote the
 * deadline legs per-read-iteration on top and left this subject untouched by
 * design — 'S24 keeps its pcntl-less-host firing-pin subject', S66 impl §5).
 *
 * The crash chain the finding documented, re-derived on current numbering:
 *  • the bare-constant hazard lived at GitCli.php :98/:138 in the da9f006-era
 *    file (`proc_terminate($proc, SIGKILL)` — ext-pcntl defines the constant,
 *    composer.json never requires ext-pcntl, so a pcntl-less build fatals);
 *  • the fatal site is the TIMEOUT arm — the one leg that runs exactly when a
 *    git child exceeds the deadline;
 *  • the history sidecar is fail-open by CONTRACT only
 *    (ClusterHistoryAnalyzer.php class docblock :15-19 — degrade via the code
 *    taxonomy, `$code === GitCli::CODE_TIMEOUT` at :523/:563). The consumer
 *    leg in ReportStage.php (HEAD-era :570-584: `correlate()` :579 +
 *    `annotateClusters()` :580) carries NO try/catch — an `Error: Undefined
 *    constant` thrown inside GitCli::run propagates through correlate and
 *    aborts the whole report: the fail-open sidecar becomes a fail-the-run
 *    fatal at precisely the moment it is supposed to degrade.
 *
 * Emulation mechanism (disclosed honestly): on THIS build pcntl is compiled
 * into the binary (`PHP_INI_SCAN_DIR= php -n` still loads it), so the SIGKILL
 * CONSTANT cannot be removed at runtime here. What a pcntl-less build IS
 * observably — every `pcntl_*` function absent — is emulated for real:
 * `php -d disable_functions=<all pcntl funcs>` flips `function_exists()` to
 * false and turns any pcntl call into `Error: Call to undefined function`.
 * A kill leg gated on (or calling) pcntl therefore dies HERE loudly, and a
 * kill leg dereferencing the bare constant is caught by the source belt below
 * (mutation-proven both ways). The pcntl-loaded constant arm's true runtime
 * firing needs a pcntl-less PHP binary — CI emulation is a REPORT ROW
 * (workflows are outside this step's locks).
 *
 * Pins (hermetic children named exactly `git` on a test-scoped PATH —
 * the roster-S25 guard made the transport git-only, so the fixture-binary
 * shape replaced the old raw `php -r` argv while keeping these children
 * git-free by construction, per the DeadlineTest venue law):
 *  1. source belt — comment-stripped: zero bare SIG* constants, zero
 *     'pcntl'/'posix_kill' tokens in live code, all four watchdog arms numeric;
 *  2. emulated-host behavior — a well-behaved child completes (code 0) AND a
 *     sleeping child past a test-shortened deadline returns CODE_TIMEOUT with
 *     the exact grammar and NO fatal, reaped inside the wall bound (a skipped
 *     kill would leave proc_close blocked on the 20 s sleeper).
 */
final class GitCliPcntlFreeTimeoutTest extends TestCase
{
    /** Inner deadline the emulated host drives the timeout leg against. */
    private const INNER_DEADLINE_SECONDS = 1.5;

    /** Sleep the grandchild child sits in — far past the inner deadline. */
    private const SLEEPER_MICROSECONDS = 20_000_000;

    /**
     * Wall ceiling for the whole emulation child (boot + one completed run +
     * one deadline cut ≈ 2 s real). A kill leg that fails to fire parks the
     * child's proc_close on the 20 s sleeper — this bound reddens that shape.
     */
    private const CHILD_WALL_SECONDS = 15.0;

    /**
     * Acceptance 1 (belt) — the transport's live code must not reference the
     * pcntl-provided signal constants, gate on pcntl functions, or swap to
     * the equally-optional ext-posix venue. Comments are stripped first: the
     * docblocks TALK about SIGKILL on purpose (the SIGNAL_KILL rationale),
     * the code must never USE it. Mutation reading: replacing
     * `self::SIGNAL_KILL` with bare `SIGKILL` on any of the four watchdog
     * arms reddens this pin (verified at lane time, roster-S24).
     */
    public function testWatchdogKillLegsCarryNoOptionalExtensionSymbolsInLiveCode(): void
    {
        $source = self::gitCliSource();
        $live = self::stripComments($source);

        self::assertSame(
            [],
            self::matchAll('/\bSIG(KILL|TERM|INT|QUIT|STOP|HUP)\b/', $live),
            'bare pcntl-provided signal constants must not appear in live code '
                . '(ext-pcntl is not a composer requirement — a pcntl-less build fatals on the deref)'
        );
        self::assertSame([], self::matchAll('/pcntl/i', $live),
            'no pcntl function may be called or function_exists-gated in the transport');
        self::assertSame([], self::matchAll('/posix_kill/', $live),
            'the reap rides core proc_terminate, not the equally-optional ext-posix venue');

        // Every kill arm rides the numeric constant; the one bare leg is the
        // stdout-pipe-unavailable launch cleanup (core-default SIGTERM, no
        // constant — preserved verbatim from the f27053f-era shape).
        self::assertMatchesRegularExpression('/private const SIGNAL_KILL = 9;/m', $live,
            'the ServeCommand.php:313-315 numeric convention stays declared');
        self::assertSame(4, substr_count($live, 'proc_terminate($proc, self::SIGNAL_KILL)'),
            'all four watchdog arms (run() timeout reap, run() cap reap, '
            . 'deadline arm, cap arm) reference the numeric constant');
        self::assertSame(1, substr_count($live, 'proc_terminate($proc)'),
            'the default-TERM launch-cleanup leg is preserved, and is the ONLY bare leg');
    }

    /**
     * Acceptance 2 — the forced-deadline regression on a pcntl-less host
     * SHAPE: a child process whose PHP has every pcntl function disabled
     * drives GitCli::run twice — once to completion (the emulated host must
     * not be blanket-broken), once against a sleeper past a test-shortened
     * deadline. The deadline leg must answer [partial stdout '', 'git timed
     * out after 1.5s', 124] with no Error surfacing, and return inside the
     * wall bound (proof the KILL fired: a skipped kill parks proc_close on
     * the 20 s sleeper). The child self-verifies its emulation is in effect
     * before anything runs (non-vacuity). Mutation reading: a pcntl call
     * injected on the timeout arm reddens this pin LOUDLY on this host
     * (verified at lane time, roster-S24); the disabled-function host is
     * exactly the shape that makes such a gate unreachable.
     */
    public function testTimeoutLegSurvivesAPcntlFunctionsDisabledHost(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup_s24_' . uniqid('t', true);
        mkdir($tmp, 0o777, true);
        $script = $tmp . '/emulated-child.php';

        file_put_contents($script, $this->emulationChildScript());

        $argv = ['php', '-d', 'disable_functions=' . self::pcntlDisableList(), $script];
        $start = microtime(true);
        $proc = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp);
        if (!is_resource($proc)) {
            $this->fail('could not spawn the emulation child: ' . implode(' ', $argv));
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $elapsed = microtime(true) - $start;
        self::cleanupDir($tmp);

        self::assertStringContainsString('EMULATED_OK', $stdout,
            'the child host really has zero pcntl functions (non-vacuity): ' . $stdout . $stderr);
        self::assertStringContainsString('ALL_OK', $stdout,
            'completion + forced-deadline legs both answered honestly on the emulated host: '
            . $stdout . $stderr);
        self::assertStringNotContainsString('FAIL', $stdout);
        foreach ([$stdout, $stderr] as $stream) {
            self::assertStringNotContainsString('Fatal error', $stream);
            self::assertStringNotContainsString('Undefined constant', $stream,
                'the roster-006 fatal shape must not surface on any stream: ' . $stream);
            self::assertStringNotContainsString('Call to undefined function pcntl', $stream);
        }
        self::assertSame(0, $code, 'the emulation child exits clean: ' . $stdout . $stderr);
        self::assertLessThan(self::CHILD_WALL_SECONDS, $elapsed,
            'the deadline kill reaped the sleeper inside the bound (' . round($elapsed, 2)
            . 's) — a skipped kill would park proc_close on the '
            . (self::SLEEPER_MICROSECONDS / 1_000_000) . ' s child');
    }

    /** The shipped transport source, read from the repo, never from a fixture copy. */
    private static function gitCliSource(): string
    {
        $path = dirname(__DIR__, 3) . '/src/Git/GitCli.php';
        $source = @file_get_contents($path);
        if ($source === false) {
            self::fail('GitCli source unreadable at ' . $path);
        }
        return $source;
    }

    /** Rebuild the file without T_COMMENT / T_DOC_COMMENT — the belt reads CODE only. */
    private static function stripComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
                continue;
            }
            $out .= $token;
        }
        return $out;
    }

    /** @return list<string> */
    private static function matchAll(string $pattern, string $subject): array
    {
        return preg_match_all($pattern, $subject, $m) === false ? [] : $m[0];
    }

    /**
     * Every pcntl_* function this PHP knows, comma-joined — the exact
     * disable_functions list. On a host whose pcntl is already absent
     * (get_extension_funcs false) the list degrades to a literal roster:
     * disabling nothing that is not there is harmless, and the child's
     * function_exists non-vacuity arm still holds.
     */
    private static function pcntlDisableList(): string
    {
        $funcs = get_extension_funcs('pcntl');
        if ($funcs === false) {
            $funcs = [
                'pcntl_alarm', 'pcntl_async_signals', 'pcntl_errno', 'pcntl_exec',
                'pcntl_fork', 'pcntl_get_last_error', 'pcntl_getpriority',
                'pcntl_setpriority', 'pcntl_signal', 'pcntl_signal_dispatch',
                'pcntl_signal_get_handler', 'pcntl_sigprocmask', 'pcntl_sigtimedwait',
                'pcntl_sigwaitinfo', 'pcntl_strerror', 'pcntl_unshare', 'pcntl_wait',
                'pcntl_waitid', 'pcntl_waitpid', 'pcntl_wexitstatus', 'pcntl_wifcontinued',
                'pcntl_wifexited', 'pcntl_wifsignaled', 'pcntl_wifstopped', 'pcntl_wstopsig',
                'pcntl_wtermsig',
            ];
        }
        sort($funcs);
        return implode(',', $funcs);
    }

    /**
     * The child runs the REAL venue (require autoload, call GitCli::run) on a
     * host with every pcntl function disabled, and speaks one protocol line
     * per leg. All paths/values are baked by the parent at write time.
     */
    private function emulationChildScript(): string
    {
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $deadline = var_export(self::INNER_DEADLINE_SECONDS, true);
        $sleeper = (string) self::SLEEPER_MICROSECONDS;
        $grammar = 'git timed out after ' . self::INNER_DEADLINE_SECONDS . 's';
        // roster-S25 (roster-048): the transport refuses any argv[0] that is
        // not 'git', so both legs drive the real venue with a fixture binary
        // named exactly 'git' (shebang + PHP_BINARY) on this child's PATH.
        // The pin's subject — kill legs on a pcntl-less host shape — is
        // untouched; a real git stays uninvoked on this host.
        $fakeEcho = var_export('#!' . PHP_BINARY . "\n<?php\n echo 'hi';\n", true);
        $fakeSleep = var_export(
            '#!' . PHP_BINARY . "\n<?php\n usleep(" . self::SLEEPER_MICROSECONDS . ");\n",
            true
        );

        return strtr(<<<'PHP'
<?php
declare(strict_types=1);
require <AUTOLOAD>;

$fail = static function (string $why): void {
    echo 'FAIL: ', $why, "\n";
    exit(1);
};

// Non-vacuity: this host shape must really have zero pcntl functions.
foreach (['pcntl_signal_dispatch', 'pcntl_fork', 'pcntl_waitpid', 'pcntl_alarm'] as $fn) {
    if (function_exists($fn)) {
        $fail("emulation inert: {$fn} still exists");
    }
}
echo "EMULATED_OK\n";

$gb = __DIR__ . '/gb';
if (!is_dir($gb) && !mkdir($gb, 0o777, true)) {
    $fail('cannot create fixture bin dir');
}
putenv('PATH=' . $gb);

// Leg A — control: a well-behaved child completes normally here too.
file_put_contents($gb . '/git', <FAKE_ECHO>);
chmod($gb . '/git', 0o755);
try {
    [$out, $err, $code] = Phpdup\Git\GitCli::run(['git', '--s24-a'], 8.0);
} catch (\Throwable $e) {
    $fail('completion leg: ' . get_class($e) . ': ' . $e->getMessage());
}
if ($code !== 0 || $out !== 'hi') {
    $fail("completion leg answer: code={$code} stdout=" . var_export($out, true) . " stderr={$err}");
}
echo "COMPLETE_OK\n";

// Leg B — the forced deadline: sleeper far past a test-shortened deadline.
// MUST answer the code-124 taxonomy with its exact grammar, no Error
// surfacing, and return promptly (the numeric KILL reaps; a skipped kill
// parks proc_close on the sleeper until it finishes sleeping).
file_put_contents($gb . '/git', <FAKE_SLEEP>);
chmod($gb . '/git', 0o755);
$t0 = microtime(true);
try {
    [$out, $err, $code] = Phpdup\Git\GitCli::run(['git', '--s24-b'], <DEADLINE>);
} catch (\Throwable $e) {
    $fail('deadline leg: ' . get_class($e) . ': ' . $e->getMessage());
}
if ($code !== Phpdup\Git\GitCli::CODE_TIMEOUT) {
    $fail("deadline leg code: got {$code}, stderr={$err}");
}
if ($err !== '<GRAMMAR>') {
    $fail('deadline leg grammar drift: ' . $err);
}
if ($out !== '') {
    $fail('deadline leg leaked stdout: ' . $out);
}
if (microtime(true) - $t0 > 10.0) {
    $fail('deadline leg did not reap promptly (kill skipped?)');
}
echo "TIMEOUT_OK code=124\n";
echo "ALL_OK\n";
PHP
            ,
            [
                '<AUTOLOAD>' => $autoload,
                '<SLEEPER>' => $sleeper,
                '<DEADLINE>' => $deadline,
                '<GRAMMAR>' => $grammar,
                '<FAKE_ECHO>' => $fakeEcho,
                '<FAKE_SLEEP>' => $fakeSleep,
            ]
        );
    }

    private static function cleanupDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_dir($file)) {
                // the child's fixture-bin dir (roster-S25 shape) rides one level deep
                foreach (glob($file . '/*') ?: [] as $nested) {
                    @unlink($nested);
                }
                @rmdir($file);
                continue;
            }
            @unlink($file);
        }
        @rmdir($dir);
    }
}
