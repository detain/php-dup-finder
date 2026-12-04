<?php

declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * once-S110 / PD-BENCH-05 — belt for bench/run.php's vacuous-run refusal.
 *
 * A sweep whose corpus resolves to zero analyzable files (typo'd --corpus,
 * empty directory under bench/corpora/) must exit 2 with a [refuse] line
 * naming the cause — never run zero legs to a vacuous-green exit 0, and
 * never silently fall through to the tests/Fixtures fallback corpus.
 *
 *  1. zero-file corpus  -> exit 2, "[refuse] ... zero analyzable files",
 *     no "[run]" lines, no results JSON written (subprocess, pinned);
 *  2. typo'd --corpus   -> exit 2, "[refuse]" naming the corpus, no
 *     "[fallback]" echo, no results JSON written (subprocess, pinned);
 *  3. every adapter declares a callable files_for and the pair is
 *     consistent: whenever skip_for passes, the files_for belt must not
 *     flag the adapter starved (in-process via PHPDUP_BENCH_RUN_LIB);
 *  4. the predicates fire exactly on starved input: corpusIsVacuous truth
 *     table, files_for drift (<=0 with text files waiting) trips the belt,
 *     and a missing files_for fails closed.
 *
 * No network, no tool install required. Probe corpora live under
 * bench/corpora/ (gitignored) and results probes use unique labels; all
 * artifacts are removed in tearDown. refuse() exits the process, so it is
 * exercised only through subprocess runs — never in-process.
 */
final class BenchVacuousRefusalTest extends TestCase
{
    private string $root;

    /** @var list<string> corpus dirs / result files created by a test */
    private array $probes = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->probes as $probe) {
            if (is_dir($probe)) {
                @rmdir($probe);
            } elseif (is_file($probe)) {
                @unlink($probe);
            }
        }
        $this->probes = [];
    }

    public function testZeroFileCorpusExits2WithNamedRefusal(): void
    {
        $name  = 'vacuous-empty-' . bin2hex(random_bytes(4));
        $label = 'vacuous-probe-' . bin2hex(random_bytes(4));
        $dir   = $this->root . '/bench/corpora/' . $name;
        mkdir($dir, 0o777, true);
        $this->probes[] = $dir;
        $this->probes[] = $this->root . '/bench/results/' . $label . '.json';

        [$rc, $out] = $this->runBench($name, $label);

        self::assertSame(2, $rc, 'zero-file corpus must exit 2, got rc=' . $rc . "\nout:\n" . $out);
        self::assertStringContainsString('[refuse]', $out);
        self::assertStringContainsString($name, $out, 'refusal must name the offending corpus');
        self::assertStringContainsString('zero analyzable files', $out);
        self::assertStringNotContainsString('[run]', $out, 'a refused sweep must not score any leg');
        self::assertFileDoesNotExist($this->root . '/bench/results/' . $label . '.json');
    }

    public function testTypoCorpusNameRefusesInsteadOfFallingBack(): void
    {
        $name  = 'no-such-corpus-' . bin2hex(random_bytes(4));
        $label = 'vacuous-probe-' . bin2hex(random_bytes(4));
        $this->probes[] = $this->root . '/bench/results/' . $label . '.json';

        [$rc, $out] = $this->runBench($name, $label);

        self::assertSame(2, $rc, 'typo\'d --corpus must exit 2, got rc=' . $rc . "\nout:\n" . $out);
        self::assertStringContainsString('[refuse]', $out);
        self::assertStringContainsString($name, $out, 'refusal must name the requested corpus');
        self::assertStringNotContainsString('[fallback]', $out, 'a typo must not silently bench tests/Fixtures');
        self::assertStringNotContainsString('[run]', $out);
        self::assertFileDoesNotExist($this->root . '/bench/results/' . $label . '.json');
    }

    public function testEveryAdapterDeclaresFilesForAndGuardsConsistent(): void
    {
        $tools = $this->loadRunLib();

        self::assertNotEmpty($tools, 'discoverTools() must list at least the reference adapters');
        $names = array_column($tools, 'name');
        self::assertContains('phpdup', $names);
        self::assertContains('phpdup-text', $names);

        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool['name']] = $tool;
            self::assertArrayHasKey('files_for', $tool, "adapter '{$tool['name']}' must declare files_for (once-S110)");
            self::assertIsCallable($tool['files_for']);
        }

        // Consistency belt: whatever skip_for admits, files_for must vouch for.
        $shapes = [[0, 0], [1, 0], [0, 1], [1, 1]];
        foreach ($tools as $tool) {
            foreach ($shapes as [$php, $text]) {
                if (!($tool['skip_for'])($php, $text)) {
                    self::assertFalse(
                        \adapterIsVacuous($tool, $php, $text),
                        "adapter '{$tool['name']}' admitted at ({$php},{$text}) but files_for starves it — skip_for/files_for drift",
                    );
                }
            }
        }

        self::assertSame(3, ($byName['phpdup']['files_for'])(3, 5));
        self::assertSame(5, ($byName['phpdup-text']['files_for'])(3, 5));
    }

    public function testPredicatesFireExactlyOnStarvedInput(): void
    {
        $this->loadRunLib();

        self::assertTrue(\corpusIsVacuous(0, 0));
        self::assertFalse(\corpusIsVacuous(1, 0));
        self::assertFalse(\corpusIsVacuous(0, 1));
        self::assertFalse(\corpusIsVacuous(2, 3));

        // A drifted adapter: skip_for admits a text corpus but files_for
        // (wrongly) counts only PHP — the belt must catch exactly that.
        $drifted = [
            'name'      => 'drifted',
            'skip_for'  => static fn(int $php, int $text): bool => $php === 0 && $text === 0,
            'files_for' => static fn(int $php, int $text): int => $php,
        ];
        self::assertTrue(\adapterIsVacuous($drifted, 0, 4), 'starved files_for must trip the belt');
        self::assertFalse(\adapterIsVacuous($drifted, 2, 4));

        // Missing/non-callable files_for fails closed.
        self::assertTrue(\adapterIsVacuous(['name' => 'bare'], 1, 1));
        self::assertTrue(\adapterIsVacuous(['name' => 'broken', 'files_for' => 'not-a-function'], 1, 1));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRunLib(): array
    {
        if (!defined('PHPDUP_BENCH_RUN_LIB')) {
            define('PHPDUP_BENCH_RUN_LIB', true);
        }
        require_once $this->root . '/bench/run.php';

        return \discoverTools(
            $this->root,
            $this->root . '/bench/tools',
            $this->root . '/bench/tools/node_modules/.bin',
        );
    }

    /**
     * @return array{0:int, 1:string}
     */
    private function runBench(string $corpus, string $label): array
    {
        $cmd = sprintf(
            '%s %s --corpus=%s --label=%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->root . '/bench/run.php'),
            escapeshellarg($corpus),
            escapeshellarg($label),
        );
        $out = [];
        $rc  = 0;
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    }
}
