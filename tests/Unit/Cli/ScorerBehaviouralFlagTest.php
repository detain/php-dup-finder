<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * once-S162 — the `--scorer=behavioural` admission doors and the
 * end-to-end knob differential through the REAL launcher.
 *
 * The spelling law this file pins: the tier value is BRITISH —
 * 'behavioural' — at every surface (CLI value, config key value,
 * MatchTier case, worker constant), matching the class it wires
 * (BehaviouralSimilarity). The American spelling is refused by the
 * ONE shared grammar at every door — a misspelling must never
 * silently select a different tier lane.
 */
final class ScorerBehaviouralFlagTest extends TestCase
{
    // ------------------------------------------------------------------
    // Door 1: the argv leg (Command::parseCliOverrides)
    // ------------------------------------------------------------------

    public function testArgvAdmitsTheBehaviouralValue(): void
    {
        $this->assertSame(['scorer' => 'behavioural'], $this->parseCliOverrides(['--scorer' => 'behavioural']));
    }

    public function testArgvCaseFoldsLikeTheSiblings(): void
    {
        $this->assertSame(['scorer' => 'behavioural'], $this->parseCliOverrides(['--scorer' => 'BEHAVIOURAL']));
    }

    public function testArgvRefusesTheAmericanSpellingWithTheSharedGrammar(): void
    {
        // The null-means-refused door idiom (NN1 lineage). The message
        // itself is captured so the refusal grammar is single-sourced
        // and observable, not just the rejection.
        $command = new Command();
        $input   = new ArrayInput(['--scorer' => 'behavioral'], $command->getDefinition());
        $buffer  = new \Symfony\Component\Console\Output\BufferedOutput();

        $method = new \ReflectionMethod(Command::class, 'parseCliOverrides');
        $this->assertNull($method->invoke($command, $input, $buffer),
            'the American spelling must not be silently folded into the British value');
        $this->assertStringContainsString('--scorer must be one of default|ir|behavioural', $buffer->fetch());
    }

    // ------------------------------------------------------------------
    // Door 2: the config-file validate leg (ConfigLoader::validate)
    // ------------------------------------------------------------------

    public function testValidateAdmitsTheBehaviouralValue(): void
    {
        (new ConfigLoader())->validate(['scorer' => 'behavioural']);
        $this->addToAssertionCount(1);
    }

    public function testValidateRefusesTheAmericanSpellingWithTheSharedGrammar(): void
    {
        // ConfigLoader::validate speaks its OWN RuntimeException grammar
        // (the single-sourced enum refusal line); the Config constructor
        // door below carries the InvalidArgumentException twin — both end
        // in the same 'default|ir|behavioural' roster text.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('scorer must be one of default|ir|behavioural');
        (new ConfigLoader())->validate(['scorer' => 'behavioral']);
    }

    // ------------------------------------------------------------------
    // Door 3: the value object (Config constructor + withOverrides leg)
    // ------------------------------------------------------------------

    public function testConfigCarriesTheBehaviouralValue(): void
    {
        $config = new Config(paths: ['/x'], exclude: [], scorer: 'behavioural');
        $this->assertSame('behavioural', $config->scorer);

        $overridden = Config::defaults([])->withOverrides(['scorer' => 'behavioural']);
        $this->assertSame('behavioural', $overridden->scorer, 'the override leg must thread the new enum value unchanged');
    }

    public function testConfigRefusesTheAmericanSpellingWithTheSharedGrammar(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('scorer must be one of default|ir|behavioural');
        new Config(paths: ['/x'], exclude: [], scorer: 'behavioral');
    }

    public function testDefaultStillShipsAndSolelyDecodesToLowercase(): void
    {
        $this->assertSame('default', Config::defaults([])->scorer,
            'arming the Tier-4 door must not move the default scorer');
    }

    // ------------------------------------------------------------------
    // End-to-end: the knob changes CANDIDACY on a planted type-4 corpus
    // (real launcher, two identical trees, scorer as the only delta).
    // ------------------------------------------------------------------

    /** Corpus bodies — the same pair the serial engine test measures. */
    private const TREE = [
        'probe_if.php' => <<<'PHP'
            <?php
            function cluster_probe_if($items) {
                $total = 0;
                $count = 0;
                $label = 'probe';
                $ratio = $total / max($count, 1);
                $name = strtoupper($label);
                $items = [$total, $count, $ratio, $name];
                foreach ($items as $value) {
                    if ($value > 0) { $good[] = $value; } else { $bad[] = $value; }
                    if ($value > 10) { $hot[] = $value; }
                    if ($value > 100) { $warm[] = $value; }
                    if ($value > 1000) { $cool[] = $value; }
                }
                $total = array_sum($items);
                return [$good ?? [], $bad ?? [], $total];
            }
            PHP,
        'probe_tern.php' => <<<'PHP'
            <?php
            function cluster_probe_ternary($items) {
                $total = 0;
                $count = 0;
                $label = 'probe';
                $ratio = $total / max($count, 1);
                $name = strtoupper($label);
                $items = [$total, $count, $ratio, $name];
                $acc = [];
                foreach ($items as $k => $value) {
                    $acc[] = $value > 0 ? $value : 0 - $value;
                }
                $total = array_sum($items);
                return [$acc, $total, 0];
            }
            PHP,
    ];

    public function testKnobChangesCandidacyEndToEndThroughTheRealLauncher(): void
    {
        // TWO identical-content trees, one per leg. The in-tree
        // .phpdup-cache is the lesson: both legs share block shapes, and
        // although every cache key binds the scorer VALUE (shell-019
        // five-knob closure), the differential must measure SCORING, not
        // cache arithmetic — separate roots make the legs cache-isolated
        // by construction. --workers 1 pins the serial window lane;
        // --no-incremental vacates the cluster cache outright.
        $treeOff = $this->makeScratchDir();
        $treeOn  = $this->makeScratchDir();
        foreach (self::TREE as $name => $body) {
            file_put_contents($treeOff . '/' . $name, $body . "\n");
            file_put_contents($treeOn . '/' . $name, $body . "\n");
        }

        // --max-df 1.0 on BOTH legs: in a two-file corpus every shared
        // n-gram sits at df 1.0, above the 0.01 default hot-key cap —
        // without the relaxation neither run has a candidate to judge
        // and the differential would measure nothing. --min-impact 0
        // on both legs likewise: the report gate counts shared LINES,
        // and a type-4 clone by definition shares few — measured at
        // this tip, the armed corpus lands under the default 20-line
        // gate, so an ungated leg would measure the gate, not the
        // knob (documented on the --scorer row of CLI.md). The scorer
        // value stays the ONLY delta between the legs.
        $gate = ['--max-df', '1.0', '--min-impact', '0', '--workers', '1', '--no-incremental'];
        [$codeOff, , $errOff, $reportOff] = $this->runPhpDup($treeOff, $gate, 'default');
        $this->assertSame(0, $codeOff, 'default-scorer run must exit clean; stderr: ' . $errOff);

        [$codeOn, , $errOn, $reportOn] = $this->runPhpDup(
            $treeOn,
            ['--scorer', 'behavioural', ...$gate],
            'behavioural',
        );
        $this->assertSame(0, $codeOn, 'armed run must exit clean; stderr: ' . $errOn);

        /** @param array<string,mixed> $report @return list<string> */
        $tiers = static function (array $report): array {
            $seen = [];
            foreach (($report['clusters'] ?? []) as $cluster) {
                foreach (($cluster['pairs'] ?? []) as $pair) {
                    $seen[] = (string) ($pair['matchTier'] ?? '?');
                }
            }
            return $seen;
        };

        $tiersOff = $tiers($reportOff);
        $tiersOn  = $tiers($reportOn);

        $this->assertSame([], array_values(array_filter($tiersOff, static fn(string $t): bool => $t === 'behavioural')),
            'the default tier stack must mint no behavioural pair — it never reaches the lens');
        $this->assertGreaterThanOrEqual(1, count(array_filter($tiersOn, static fn(string $t): bool => $t === 'behavioural')),
            'arming the Tier-4 knob must mint at least one behavioural pair on the same corpus');
        $this->assertGreaterThan(count($tiersOff) - 0, count($tiersOn) - 0,
            'the armed leg must find strictly more pairs than the unarmed leg');
        $this->assertGreaterThan((int) ($reportOff['summary']['clusters'] ?? 0), (int) ($reportOn['summary']['clusters'] ?? 0),
            'the armed leg must report strictly more clusters');
        $this->assertFalse(str_contains(json_encode($reportOff), 'behavioural'),
            'the default payload must not mention the tier at all');
    }

    /** @param list<string> $extra @return array{0:int,1:string,2:string,3:array<string,mixed>} */
    private function runPhpDup(string $tree, array $extra, string $label): array
    {
        $json = $tree . '/' . $label . '.json';
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/phpdup', $tree, '--json', $json, ...$extra],
            $descriptors,
            $pipes,
            $tree,
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $report = json_decode((string) file_get_contents($json), true);
        $this->assertIsArray($report, "the {$label} run must write a decodable JSON report");
        return [$code, $stdout, $stderr, $report];
    }

    /** @return array<string,mixed>|null */
    private function parseCliOverrides(array $params): ?array
    {
        $command = new Command();
        $input   = new ArrayInput($params, $command->getDefinition());
        $method  = new \ReflectionMethod(Command::class, 'parseCliOverrides');
        /** @var array<string,mixed>|null $overrides */
        $overrides = $method->invoke($command, $input, new NullOutput());
        return $overrides;
    }

    private function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-s162-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
            $this->fail('cannot create scratch dir ' . $dir);
        }
        $this->scratchDirs[] = $dir;
        return $dir;
    }

    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($dir);
        }
        $this->scratchDirs = [];
        parent::tearDown();
    }
}
