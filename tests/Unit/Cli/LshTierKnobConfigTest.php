<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * once-S163 (owner ruling 2b, GAP-02): the `lsh_tier` demand knob's
 * config contract. The tier opens a second candidate door inside
 * Clusterer::generateCandidatePairs(), so its OFF posture must be
 * provably inert (byte-identical enumeration, zero index construction)
 * and its ON posture must never half-arm. Mirrors the symbols_forced
 * precedent (SymbolsKnobConfigTest) door-for-door:
 *
 *  - default OFF on every load route;
 *  - boolean-only at the validate door (no 'true'-string laundering);
 *  - NO construction precondition (the tier reads ngram bags every
 *    block already carries);
 *  - root-only: refused per-directory — the candidate pair space is
 *    global, pairs span directories (symbols_forced class);
 *  - root-carried through Config::withOverrides;
 *  - the --lsh-tier CLI flag reaches the knob through one Command flip.
 */
final class LshTierKnobConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }
        $this->tmpDirs = [];
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-lshtiercfg-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->tmpDirs[] = $dir;
        return $dir;
    }

    public function testDefaultOffOnEveryRoute(): void
    {
        $this->assertFalse((new ConfigLoader())->load([$this->tmpDir()], null)->lshTier);
        $this->assertFalse((new ConfigLoader())->load([$this->tmpDir()], null, [])->lshTier);
        $this->assertFalse(Config::defaults([$this->tmpDir()])->lshTier);
    }

    public function testConfigFileCarriesArmedStance(): void
    {
        $dir  = $this->tmpDir();
        $file = $dir . '/phpdup.json';
        file_put_contents($file, json_encode(['lsh_tier' => true]));
        $this->assertTrue((new ConfigLoader())->load([$dir], $file)->lshTier);
    }

    public function testCliOverridesCarryArmedStance(): void
    {
        $config = (new ConfigLoader())->load(
            [$this->tmpDir()],
            null,
            ['lsh_tier' => true],
        );
        $this->assertTrue($config->lshTier);
    }

    public function testNonBooleanRefusedAtTheDoor(): void
    {
        (new ConfigLoader())->validate(['lsh_tier' => true]);
        (new ConfigLoader())->validate(['lsh_tier' => false]);
        try {
            (new ConfigLoader())->validate(['lsh_tier' => 'yes']);
            $this->fail('a string must not launder the LSH tier on');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('lsh_tier must be a boolean', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        (new ConfigLoader())->validate(['lsh_tier' => 1]);
    }

    public function testArmedWithoutAnyPreconditionConstructsCleanly(): void
    {
        $config = new Config(paths: ['/nowhere'], exclude: [], lshTier: true);
        $this->assertTrue($config->lshTier);
    }

    public function testRootOnlyRefusedPerDirectory(): void
    {
        // The candidate pair space is run-wide: a subtree flipping the
        // tier would fork the candidate stream mid-report.
        $dir = $this->tmpDir();
        mkdir($dir . '/sub', 0o777, true);
        file_put_contents($dir . '/sub/.phpdup.json', json_encode(['lsh_tier' => true]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('lsh_tier');
        (new ConfigLoader())->load([$dir], null);
    }

    public function testDerivedConfigsCopyTheRootStanceNotReplaceIt(): void
    {
        $armed = new Config(paths: ['/nowhere'], exclude: [], lshTier: true);
        $derived = $armed->withOverrides(['min_block_size' => 99]);
        $this->assertTrue($derived->lshTier);
        $this->assertTrue($armed->withOverrides([])->lshTier);
    }

    public function testLshTierFlagReachesTheCommandWithoutCrashingARun(): void
    {
        // CLI-wiring smoke: --lsh-tier parses, flips the knob, and the
        // run exits 0 on a tiny corpus (stream-level tier semantics are
        // pinned by LshTierCandidateTest, not by this posture check).
        $dir = $this->tmpDir();
        file_put_contents($dir . '/k1.php', "<?php\nfunction s163_smoke_one(): int { return 1; }\n");
        file_put_contents($dir . '/k2.php', "<?php\nfunction s163_smoke_two(): int { return 2; }\n");

        $app = new Application('phpdup');
        $app->add(new \Phpdup\Cli\Command());
        $tester = new CommandTester($app->find('analyze'));

        $exit = $tester->execute(['paths' => [$dir], '--lsh-tier' => true]);
        $this->assertSame(0, $exit, 'armed command run exits 0; display was: ' . $tester->getDisplay());
    }
}
