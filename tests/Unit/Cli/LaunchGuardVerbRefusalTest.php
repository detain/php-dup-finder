<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\AuditCommand;
use Phpdup\Cli\Command;
use Phpdup\Cli\CompletionCommand;
use Phpdup\Cli\InitCommand;
use Phpdup\Cli\ServeCommand;
use Phpdup\Cli\UpdateCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;

/**
 * once-S10 (php-dup-finder-once-026 / once-226): the default-command
 * splice must never launder a verb-shaped token into a silent analyze
 * success.
 *
 * The finding shape: `phpdup.phar audit src` ran `analyze audit` (the
 * phar stub had lost the AuditCommand registration) and exited 0 with a
 * report — a wrong-command success, the worst misroute class; in the
 * checkout, `phpdup update` ran analyze on the word "update", killing
 * Symfony's did-you-mean. Both launch venues now call the single-
 * sourced Command::applyLaunchGuard() (bin/phpdup, build-phar.php stub),
 * and the stub registers the full checkout command surface.
 *
 * Pins, in contract order:
 *   1. in-process guard contract (splice / dispatch / refuse / list-append)
 *      on a save-restored $_SERVER['argv'];
 *   2. the REAL checkout launcher (subprocess): refusal rc + no report
 *      written, the ./<verb> escape hatch stays an analyze path, audit
 *      help still reaches AuditCommand;
 *   3. the surface-parity belt: bin/phpdup, the mini-built artifact's own
 *      generated stub, and this test's app all register the same command
 *      class set, delegate to applyLaunchGuard, and carry no inline
 *      argv splice any more;
 *   4. the generated stub run BEHAVIORALLY (acceptance-1 form through the
 *      artifact): audit runs audit (not analyze) inside the phar, `update`
 *      refuses, `list` carries the full command surface, the bare path
 *      form still analyzes.
 *
 * The mini-artifact harness mirrors tests/Unit/Build/PharArtifactSmokeTest
 * (the shipped builder copied into a scratch mini-checkout, built under
 * `php -d phar.readonly=0`) with one addition: the mini vendor/autoload
 * is a shim requiring the REAL repo autoloader, so the built stub
 * dispatches the real command classes — routing is proven end to end
 * instead of grepped.
 */
final class LaunchGuardVerbRefusalTest extends TestCase
{
    /** Command classes every launch venue must register (once-S10 parity set). */
    private const COMMAND_CLASSES = [
        'Command',
        'AuditCommand',
        'CompletionCommand',
        'InitCommand',
        'ServeCommand',
        'UpdateCommand',
    ];

    /** @var list<string> */
    private array $scratchDirs = [];

    /** @var list<string> */
    private array $builtPhars = [];

    private ?string $savedArgv = null;

    protected function setUp(): void
    {
        $this->savedArgv = isset($_SERVER['argv']) && is_array($_SERVER['argv'])
            ? serialize($_SERVER['argv'])
            : null;
    }

    protected function tearDown(): void
    {
        if ($this->savedArgv !== null) {
            /** @var list<string> $restored */
            $restored = unserialize($this->savedArgv);
            $_SERVER['argv'] = $restored;
        }

        foreach ($this->builtPhars as $pharPath) {
            if (is_file($pharPath)) {
                \Phar::unlinkArchive($pharPath);
            }
        }
        $this->builtPhars = [];

        foreach ($this->scratchDirs as $dir) {
            $this->deleteTree($dir);
        }
        $this->scratchDirs = [];

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 1. In-process guard contract
    // ------------------------------------------------------------------

    public function testBareInvocationAppendsListAndContinues(): void
    {
        $_SERVER['argv'] = ['phpdup'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', 'list'], $_SERVER['argv'], 'the bare form must show the command listing, never analyze\'s exit-2 door');
    }

    public function testRegisteredVerbDispatchesUntouched(): void
    {
        $_SERVER['argv'] = ['phpdup', 'audit', 'src'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', 'audit', 'src'], $_SERVER['argv'], 'a registered verb must reach normal dispatch untouched');
    }

    public function testPathFormStillSplicesTheAnalyzeVerb(): void
    {
        $_SERVER['argv'] = ['phpdup', 'src', '--json', 'out.json'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', 'analyze', 'src', '--json', 'out.json'], $_SERVER['argv'], 'the once-S19 path-as-positional form must survive the hardening');
    }

    public function testVerbCollisionRefusesWithDidYouMeanAndKeepsArgvUntouched(): void
    {
        $_SERVER['argv'] = ['phpdup', 'update'];

        $refusal = Command::applyLaunchGuard($this->makeApp(), 'analyze');

        $this->assertIsString($refusal, 'once-226: "update" names the self:update family — the splice must refuse, not run analyze on the word');
        $this->assertStringContainsString('"update" is not a command', $refusal);
        $this->assertStringContainsString('self:update', $refusal, 'the refusal must carry the did-you-mean from the console resolver');
        $this->assertStringContainsString('known commands:', $refusal, 'acceptance 2: the refusal speaks against the KNOWN COMMAND LIST');
        $this->assertStringContainsString('audit', $refusal, 'the known list must surface the full checkout verb roster');
        $this->assertStringContainsString('./update', $refusal, 'the refusal must name the path escape hatch');
        $this->assertSame(['phpdup', 'update'], $_SERVER['argv'], 'a refused verb must never be spliced into analyze');
    }

    public function testFlagOnlyInvocationStaysOnTheAdmissionDoorPath(): void
    {
        // shell-S24 posture, untouched by the guard: flag-only runs are
        // neither spliced nor refused here — analyze's exit-2 door answers.
        $_SERVER['argv'] = ['phpdup', '--exact-only'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', '--exact-only'], $_SERVER['argv']);
    }

    public function testUniqueAbbreviationKeepsThePathFirstDiscipline(): void
    {
        // 'ini' would resolve to init via Symfony abbreviation, but the
        // registration-free token reads as a path in this build's shape
        // (a directory named 'ini' is legitimate): only the thrown-and-
        // suggested class refuses, so the splice still happens.
        $_SERVER['argv'] = ['phpdup', 'ini'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', 'analyze', 'ini'], $_SERVER['argv']);
    }

    public function testPathSeparatedTokensAreStructurallyExemptFromTheRefusal(): void
    {
        // The ./ escape hatch the refusal names must never itself be
        // refused: Symfony's fuzzy resolver fires on './init' (levenshtein
        // within strlen/3) — a separator-bearing token is a path, full stop.
        $_SERVER['argv'] = ['phpdup', './init'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', 'analyze', './init'], $_SERVER['argv']);

        $_SERVER['argv'] = ['phpdup', 'src/init'];

        $this->assertNull(Command::applyLaunchGuard($this->makeApp(), 'analyze'));
        $this->assertSame(['phpdup', 'analyze', 'src/init'], $_SERVER['argv']);
    }

    // ------------------------------------------------------------------
    // 2. The real checkout launcher (subprocess)
    // ------------------------------------------------------------------

    public function testCheckoutUpdateVerbRefusesWithoutRunningAnalyze(): void
    {
        $cwd = $this->makeScratchDir();

        [$code, $stdout, $stderr] = $this->runLauncher(['update', '--json', $cwd . '/leak.json'], $cwd);

        $this->assertSame(1, $code, 'once-226: `phpdup update` must die loudly, never as a (misrouted) analyze run');
        $this->assertStringContainsString('"update" is not a command', $stderr);
        $this->assertStringContainsString('self:update', $stderr);
        $this->assertStringNotContainsString('document written', $stdout . $stderr);
        $this->assertFileDoesNotExist($cwd . '/leak.json', 'the refusal must precede any analyze side effect');
    }

    public function testDirectoryNamedUpdateIsStillAnalyzableViaExplicitPathForm(): void
    {
        $root = $this->makeScratchDir();
        mkdir($root . '/update/src', 0o777, true);
        foreach (['AlphaDup', 'BetaDup'] as $class) {
            file_put_contents($root . '/update/src/' . $class . '.php', str_replace('%CLASS%', $class, self::DUP_CLASS));
        }
        $json = $root . '/escape.json';

        [$code, , $stderr] = $this->runLauncher(['./update', '--json', $json, '--no-cache', '--workers', '1', '--min-impact', '0'], $root);

        $this->assertSame(0, $code, 'the ./-prefixed escape hatch the refusal names must really work: ' . $stderr);
        $this->assertFileExists($json);
        $report = json_decode((string) file_get_contents($json), true);
        $this->assertIsArray($report);
        $this->assertGreaterThanOrEqual(1, (int) $report['summary']['clusters'], 'the collision-named directory was scanned by analyze');
    }

    public function testCheckoutAuditVerbStillReachesAuditCommand(): void
    {
        $cwd = $this->makeScratchDir();

        [$code, $stdout] = $this->runLauncher(['audit', '--help'], $cwd);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('--dry-run-packs', $stdout, 'audit help (not analyze help) must answer the registered verb');
    }

    // ------------------------------------------------------------------
    // 3. Surface-parity belt (launcher source <-> generated stub <-> test app)
    // ------------------------------------------------------------------

    public function testBothLaunchVenuesCarryTheIdenticalCommandSurfaceAndDelegation(): void
    {
        $launcher = (string) file_get_contents(\dirname(__DIR__, 3) . '/bin/phpdup');
        $stub = $this->renderedStub();

        foreach (['launcher' => $launcher, 'generated stub' => $stub] as $venue => $source) {
            $expected = self::COMMAND_CLASSES;
            sort($expected);
            $registered = $this->registeredCommandClasses($source);
            sort($registered);
            $this->assertSame(
                $expected,
                $registered,
                "{$venue} must register exactly the shared command class set — a verb in one venue spliced into analyze in the other is the once-026 misroute"
            );
            $this->assertStringContainsString('Command::applyLaunchGuard(', $source, "{$venue} must delegate to the single-sourced guard (once-S10)");
            $this->assertStringNotContainsString('array_splice($_SERVER[\'argv\']', $source, "{$venue} must not carry an inline splice any more");
        }

        // The test app mirrors the same set (the in-process pins above are
        // only representative if the roster here matches the launchers).
        $appClasses = [];
        foreach ($this->makeApp()->all() as $command) {
            $class = new \ReflectionClass($command);
            if ($class->getNamespaceName() === 'Phpdup\\Cli') {
                $appClasses[] = $class->getShortName();
            }
        }
        $appClasses = array_values(array_unique($appClasses));
        sort($appClasses);
        $expected = self::COMMAND_CLASSES;
        sort($expected);
        $this->assertSame($expected, $appClasses);
    }

    // ------------------------------------------------------------------
    // 4. The generated stub, run behaviorally (once-S10 acceptance 1 in
    //    the artifact: audit runs audit; update refuses; the surface pins)
    // ------------------------------------------------------------------

    public function testBuiltPharStubRunsAuditRegistersSurfaceAndRefusesUpdateVerb(): void
    {
        $phar = $this->buildMiniPhar();
        $tree = $this->makeScratchDir();
        mkdir($tree . '/src', 0o777, true);
        foreach (['AlphaDup', 'BetaDup'] as $class) {
            file_put_contents($tree . '/src/' . $class . '.php', str_replace('%CLASS%', $class, self::DUP_CLASS));
        }

        // (a) command-list pin through the artifact itself: `list` may
        // never lie about the surface (shell-S35 law) — audit rides.
        [$listCode, $listOut] = $this->runPhp([$phar, 'list']);
        $this->assertSame(0, $listCode);
        foreach (['analyze', 'audit', 'init', 'serve', 'self:update', 'completion'] as $verb) {
            $this->assertStringContainsString($verb, $listOut, "the artifact's own listing must surface '{$verb}'");
        }

        // (b) acceptance 1, phar leg: `phpdup.phar audit <paths>` RUNS
        // audit — the audit document ships, which analyze can never emit.
        $doc = $tree . '/audit.json';
        [$auditCode, $auditOut] = $this->runPhp([$phar, 'audit', $tree, '--audit', $doc, '--no-cache', '--workers', '1', '--min-impact', '0']);
        $this->assertSame(0, $auditCode, 'the phar leg of acceptance 1: audit must run through the artifact: ' . $auditOut);
        $this->assertFileExists($doc, 'the audit document is the structural proof audit ran (a misrouted analyze never writes the phpdup-audit schema)');
        $decoded = json_decode((string) file_get_contents($doc), true);
        $this->assertSame('phpdup-audit', $decoded['schema'] ?? null);

        // (c) acceptance 1 second form + once-226 leg, phar venue: the
        // `update` misroute refuses with did-you-mean, exit 1, no report.
        [$updateCode, $updateOut, $updateErr] = $this->runPhp([$phar, 'update', '--json', $tree . '/leak.json']);
        $this->assertSame(1, $updateCode);
        $this->assertStringContainsString('"update" is not a command', $updateErr);
        $this->assertStringContainsString('self:update', $updateErr, 'the artifact refusal carries the same did-you-mean as the checkout');
        $this->assertStringNotContainsString('document written', $updateOut . $updateErr);
        $this->assertFileDoesNotExist($tree . '/leak.json');

        // (d) guard parity, path leg: the bare path form still analyzes
        // through the artifact (the once-S31 smoke contract, re-pinned on
        // the delegated guard).
        $json = $tree . '/analyze.json';
        [$pathCode] = $this->runPhp([$phar, $tree, '--json', $json, '--no-cache', '--workers', '1', '--min-impact', '0']);
        $this->assertSame(0, $pathCode, 'the path-as-positional form must survive single-sourcing in the artifact too');
        $this->assertFileExists($json);
        $report = json_decode((string) file_get_contents($json), true);
        $this->assertGreaterThanOrEqual(1, (int) ($report['summary']['clusters'] ?? 0));
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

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
                $o = $n + 1;
                $p = $o * 2 % 37;
                return [$p, $o, $n, $m, $l, $k, $j, $i, $h, $g, $f, $e, $d, $c, $b, $a];
            }
        }
        PHP;

    /**
     * The launcher-shaped application: the exact command set bin/phpdup
     * registers (the parity belt pins launcher/stub against the same list).
     */
    private function makeApp(): Application
    {
        $app = new Application('phpdup', 'test');
        $app->add(new Command());
        $app->add(new InitCommand());
        $app->add(new UpdateCommand());
        $app->add(new CompletionCommand());
        $app->add(new ServeCommand());
        $app->add(new AuditCommand());
        $app->setDefaultCommand('analyze', false);

        return $app;
    }

    /** @return array{0:int,1:string,2:string} */
    private function runLauncher(array $args, string $cwd): array
    {
        return $this->runPhp([__DIR__ . '/../../../bin/phpdup', ...$args], $cwd);
    }

    /**
     * Run PHP on a script with args, stdin from /dev/null, separated streams.
     *
     * @param list<string> $args
     *
     * @return array{0:int,1:string,2:string} [exit code, stdout, stderr]
     */
    private function runPhp(array $args, ?string $cwd = null): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open([PHP_BINARY, '-d', 'phar.readonly=0', ...$args], $descriptors, $pipes, $cwd ?? getcwd() ?: null);
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, $stdout, $stderr];
    }

    /** @return list<string> command class short names a launch source registers, in source order */
    private function registeredCommandClasses(string $source): array
    {
        preg_match_all('/new\s+(?:Phpdup\\\\Cli\\\\)?(\w*Command)\s*\(\s*\)/', $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The stub the shipped builder GENERATES, read from a mini-tree build
     * (the heredoc de-escaped through the real code path — belt against
     * the bytes that ship, not against a re-parsed literal).
     */
    private function renderedStub(): string
    {
        $phar = $this->buildMiniPhar();

        return (string) file_get_contents('phar://' . $phar . '/phpdup-stub.php');
    }

    /**
     * Mini checkout + real builder (mirrors PharArtifactSmokeTest). The
     * embedded vendor/autoload.php is a shim onto the REAL repo autoloader,
     * so executing the generated stub dispatches the genuine command
     * classes and the routing proof is behavioural, not textual.
     */
    private function buildMiniPhar(): string
    {
        static $built = null;
        if (is_string($built) && is_file($built)) {
            return $built;
        }

        $repoRoot = \dirname(__DIR__, 3);
        $root = $this->makeScratchDir();
        if (!mkdir($root . '/vendor', 0o777, true) && !is_dir($root . '/vendor')) {
            $this->fail('cannot create scratch tree under ' . $root);
        }
        mkdir($root . '/src/Util', 0o777, true);
        mkdir($root . '/bin', 0o777, true);
        mkdir($root . '/profiles', 0o777, true);

        $builderSrc = @file_get_contents($repoRoot . '/build-phar.php');
        $this->assertIsString($builderSrc, 'the shipped builder is the code under test — it must be readable');
        $this->assertNotFalse(file_put_contents($root . '/build-phar.php', $builderSrc));

        $this->writeOrDie(
            $root . '/vendor/autoload.php',
            "<?php\ndeclare(strict_types=1);\nrequire '" . $repoRoot . "/vendor/autoload.php';\n"
        );
        $this->writeOrDie(
            $root . '/src/Util/Version.php',
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Util;\n\nclass Version\n{\n    public const STRING = \"0.0.0-s10-launch-guard\";\n}\n"
        );
        $this->writeOrDie($root . '/src/Example.php', "<?php\ndeclare(strict_types=1);\n// smoke src carrier\n");
        $this->writeOrDie($root . '/bin/phpdup', "#!/usr/bin/env php\n<?php\ndeclare(strict_types=1);\n// smoke launcher carrier\n");
        $this->writeOrDie($root . '/profiles/mini.json', "{}\n");
        $this->writeOrDie($root . '/LICENSE', "MIT License\n\nCopyright (c) 2026 phpdup launch-guard canary " . bin2hex(random_bytes(8)) . "\n");

        $out = $root . '/phpdup-s10-mini.phar';
        [$code, , $stderr] = $this->runPhp([$root . '/build-phar.php', '--no-git', '--out=' . $out], $root);
        $this->assertSame(0, $code, "the builder refused the mini tree — stderr was:\n{$stderr}");
        $this->assertFileExists($out);
        $this->builtPhars[] = $out;

        // Re-arm for unlinkability despite opcache: the runs above only
        // ever OPEN the archive (phar.readonly=0 stays harmless — writing
        // never happens on the exec legs).
        return $built = $out;
    }

    private function writeOrDie(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            $this->fail('cannot write scratch file ' . $path);
        }
    }

    private function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s10-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
            $this->fail('cannot create scratch dir ' . $dir);
        }
        $this->scratchDirs[] = $dir;

        return $dir;
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
