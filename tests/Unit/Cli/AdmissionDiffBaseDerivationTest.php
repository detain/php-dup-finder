<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Config;
use PHPUnit\Framework\TestCase;

/**
 * sh-05 (php-dup-finder-shell-005): admission derives the pipeline config
 * from the already-loaded Config through Config::withoutDiffBase() instead
 * of running a SECOND full ConfigLoader::load() (with a fresh per-directory
 * discovery walk) purely to strip diff_base.
 *
 * Two families of pins:
 *  • the shell-S33 named-copy belt pair (sentinel roster + replace-only
 *    completeness) for the new venue, mirroring the ConfigTest guards on
 *    withNormalizationPlugins() — a ctor param forgotten from the copy
 *    list resets to its default here and fails the belt;
 *  • child-process CLI legs over a git corpus carrying a broken
 *    per-directory .phpdup.json: the discovery skip note must reach
 *    STDERR EXACTLY ONCE for both sources of diff_base (CLI flag and
 *    config file). Pre-fix each note echoed twice — once per load.
 */
final class AdmissionDiffBaseDerivationTest extends TestCase
{
    /**
     * Constructor-distinct value for EVERY Config ctor param — the same
     * table shape ConfigTest pins for the sibling venue. The roster belt
     * below pins that this table covers the constructor exactly, so a new
     * ctor param must join it (and the venue's copy list) or CI reddens.
     *
     * @var array<string, mixed>
     */
    private const SENTINEL = [
        'paths' => ['/sh05/src'],
        'exclude' => ['**/sh05-exclude/**'],
        'minBlockSize' => 7,
        'maxBlockSize' => 401,
        'normalizationMode' => 'strict',
        'similarityThreshold' => 0.55,
        'treeThreshold' => 0.66,
        'minClusterImpact' => 21,
        'maxDocumentFrequency' => 0.02,
        'ngramSize' => 6,
        'fingerprintIdMode' => 'un-numbered',
        'cacheDir' => '.sh05-cache',
        'parallelism' => '2',
        'htmlReportDir' => '/sh05/html',
        'jsonReportFile' => '/sh05/report.json',
        'workers' => 3,
        'incremental' => false,
        'lazyAst' => false,
        'allowedKinds' => ['function', 'fragment'],
        'optionalBlocksEnabled' => false,
        'optionalBlocksContainment' => 0.57,
        'optionalBlocksMinOverlap' => 0.58,
        'optionalBlocksMaxPerCluster' => 4,
        'optionalBlocksMinSegmentLength' => 2,
        'sort' => 'members:desc',
        'tedWeights' => 'semantic',
        'normalizationPlugins' => ['Original\\Plugin'],
        'perDirectoryOverrides' => ['/sh05/dir' => ['min_block_size' => 9]],
        'dbAware' => true,
        'trinityCollapse' => true,
        'dbSymbolsMethods' => ['save' => 'db.write'],
        'dbSymbolsFunctions' => ['fetch' => 'db.read'],
        'scorer' => 'ir',
        'irThreshold' => 0.59,
        'mlPairUrl' => 'http://pair.invalid:9090',
        'mlPairThreshold' => 0.6,
        'debugLog' => '/sh05/debug.log',
        'lowMemory' => true,
        'failOnImpact' => 11,
        'maxClusters' => 12,
        'baselineFile' => '/sh05/baseline.json',
        'baselineOutFile' => '/sh05/baseline-out.json',
        'diffBase' => 'HEAD~1',
        'apply' => true,
        'applyDir' => '/sh05/apply',
        'candidateBudget' => 1234,
        'candidateMassFilter' => false,
        'scope' => 'single',
        'scoreMode' => 'per-repo',
        'maxTedSize' => 456,
        'windowOversized' => false,
        'honorGitignore' => true,
        'maxHoleCoverage' => 0.61,
        'mlPairAllowPrivate' => true,
        'llmUrl' => 'http://judge.invalid',
        'llmModel' => 'sh05-model',
        'llmMaxFindings' => 222,
        'llmAllowPrivate' => true,
        'idiomMining' => true,
        'symbolsForced' => true,
        'helperAdoption' => true,
        'callSequence' => true,
        'literalCensus' => true,
        'accepted' => ['PD-SH05'],
        'driftVocabulary' => ['predicates' => ['sh05_predicate']],
        'history' => true,
        'historyWindowMonths' => 6,
        'corpusRollups' => true,
        'themes' => true,
        'scopeLabels' => true,
        'lshTier' => true,
        'maxFileSize' => 4096,
    ];

    // ── named-copy belt for Config::withoutDiffBase() ───────────────────

    /**
     * Roster belt: SENTINEL covers the constructor exactly — a new ctor
     * param must join the sentinel table (so the completeness belt below
     * actually exercises it), a removed one must leave with it.
     */
    public function testSentinelRosterCoversTheConstructorExactly(): void
    {
        $expected = [];
        foreach ((new \ReflectionClass(Config::class))->getConstructor()?->getParameters() ?? [] as $param) {
            $expected[] = $param->getName();
        }
        sort($expected);
        $actual = array_keys(self::SENTINEL);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * Vacuity fence: every sentinel must differ from the value a dropped
     * copy line would produce (the constructor default), otherwise the
     * belt below is blind to that field. paths/exclude are exempt —
     * required params, an omission throws instead of resetting silently.
     */
    public function testSentinelValuesActuallyDifferFromConstructorDefaults(): void
    {
        $plain = get_object_vars(new Config(paths: self::SENTINEL['paths'], exclude: self::SENTINEL['exclude']));
        foreach (self::SENTINEL as $name => $value) {
            if ($name === 'paths' || $name === 'exclude') {
                continue;
            }
            $this->assertNotSame(
                $value,
                $plain[$name],
                "sentinel '$name' equals the constructor default — the completeness belt would be blind to a copy line dropped for this field",
            );
        }
    }

    /**
     * Field-completeness belt: starting from a config where EVERY field
     * carries a distinctive non-default value, withoutDiffBase() must move
     * exactly one field — diffBase to null — and carry all others verbatim.
     * A ctor param forgotten from the named-copy list resets to its
     * constructor default here and fails this belt.
     */
    public function testWithoutDiffBaseReplacesOnlyThatField(): void
    {
        $original = new Config(...self::SENTINEL);

        $copy = $original->withoutDiffBase();

        $before = get_object_vars($original);
        $after  = get_object_vars($copy);
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertNull($after['diffBase'], 'the named field is the one the door vacates');
        unset($before['diffBase'], $after['diffBase']);
        foreach ($before as $name => $value) {
            $this->assertSame(
                $value,
                $after[$name],
                "field '$name' must survive withoutDiffBase() verbatim — a ctor param missing from the named-copy list would silently reset to its default in the pipeline config",
            );
        }
    }

    /**
     * The venue is copy, not mutate: Config is fully readonly and the
     * source keeps its diffBase (admission still holds the value it
     * consumed while building the cohort).
     */
    public function testWithoutDiffBaseLeavesTheSourceUntouched(): void
    {
        $original = new Config(...self::SENTINEL);
        $copy     = $original->withoutDiffBase();

        $this->assertSame('HEAD~1', $original->diffBase, 'the source never mutates');
        $this->assertNull($copy->diffBase);
    }

    /**
     * Idempotent vacation: applying the door to an already-vacated config
     * is the identity on every field (the config-file tier passes through
     * the same null; a re-clear must not disturb anything else).
     */
    public function testWithoutDiffBaseIsIdempotent(): void
    {
        $once  = (new Config(...self::SENTINEL))->withoutDiffBase();
        $twice = $once->withoutDiffBase();

        $this->assertEquals(get_object_vars($once), get_object_vars($twice));
    }

    // ── CLI admission legs — the note prints EXACTLY ONCE ───────────────

    public function testDiffBaseFlagAdmissionPrintsSkipNoteOnce(): void
    {
        $tmp = self::tmpRoot();
        try {
            $repo = $tmp . '/repo';
            self::makeGitCorpus($repo);

            $run = self::runBin(['analyze', $repo, '--diff-base', 'HEAD~1'], $tmp);

            self::assertSame(0, $run['exit'], 'the run continues past the unusable config: ' . $run['err']);
            self::assertSame(
                1,
                substr_count($run['out'], 'diff-base HEAD~1:'),
                'the truthful count line rides stdout exactly once',
            );
            self::assertSame(
                1,
                substr_count($run['err'], 'skipped unusable per-directory config'),
                'the per-directory discovery note must echo exactly once across a --diff-base run (pre-fix it echoed twice — once per load)',
            );
        } finally {
            self::rmTree($tmp);
        }
    }

    public function testConfigFileDiffBaseAdmissionPrintsSkipNoteOnce(): void
    {
        $tmp = self::tmpRoot();
        try {
            $repo = $tmp . '/repo';
            self::makeGitCorpus($repo);
            $configFile = $repo . '/phpdup.json';
            file_put_contents($configFile, json_encode(['diff_base' => 'HEAD~1']));

            $run = self::runBin(['analyze', $repo, '--config', $configFile], $tmp);

            self::assertSame(0, $run['exit'], 'the run continues past the unusable config: ' . $run['err']);
            self::assertSame(
                1,
                substr_count($run['out'], 'diff-base HEAD~1:'),
                'the config-file source arms the same single admission count line',
            );
            self::assertSame(
                1,
                substr_count($run['err'], 'skipped unusable per-directory config'),
                'the per-directory discovery note must echo exactly once for the config-file source too',
            );
        } finally {
            self::rmTree($tmp);
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function tmpRoot(): string
    {
        $path = sys_get_temp_dir() . '/phpdup-sh05-' . bin2hex(random_bytes(6));
        if (!mkdir($path, 0777, true)) {
            throw new \RuntimeException("cannot create $path");
        }
        return $path;
    }

    /**
     * A git repo whose HEAD~1..HEAD cohort is exactly two on-disk paths
     * (a.php modified, pkg/b.php added), carrying a broken per-directory
     * config pkg/.phpdup.json that discovery must note — deliberately
     * left UNTRACKED so the cohort count stays deterministic while the
     * skip note still fires on every walk of the tree.
     */
    private static function makeGitCorpus(string $repo): void
    {
        if (!mkdir($repo . '/pkg', 0777, true)) {
            throw new \RuntimeException("cannot create $repo/pkg");
        }
        self::write($repo . '/a.php', "<?php\nfunction alpha(): int\n{\n    return 1;\n}\n");
        self::git(['-C', $repo, 'init', '-q']);
        self::git(['-C', $repo, 'config', 'user.email', 'sh05@example.invalid']);
        self::git(['-C', $repo, 'config', 'user.name', 'sh05']);
        self::git(['-C', $repo, 'add', 'a.php']);
        self::git(['-C', $repo, 'commit', '-qm', 'base']);

        self::write($repo . '/a.php', "<?php\nfunction alpha(): int\n{\n    return 2;\n}\n");
        self::write($repo . '/pkg/b.php', "<?php\nfunction beta(): string\n{\n    return 'b';\n}\n");
        self::write($repo . '/pkg/.phpdup.json', '{oops');
        self::git(['-C', $repo, 'add', 'a.php', 'pkg/b.php']);
        self::git(['-C', $repo, 'commit', '-qm', 'move']);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, out: string, err: string}
     */
    private static function runBin(array $args, string $cwd): array
    {
        $bin = dirname(__DIR__, 3) . '/bin/phpdup';
        $proc = proc_open(
            [PHP_BINARY, $bin, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd
        );
        if (!is_resource($proc)) {
            self::markTestSkipped('cannot spawn a PHP child process on this runner');
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'out' => $out, 'err' => $err];
    }

    /**
     * @param list<string> $args
     */
    private static function git(array $args): void
    {
        $quoted = array_map('escapeshellarg', $args);
        exec('git ' . implode(' ', $quoted) . ' 2>&1', $output, $status);
        if ($status !== 0) {
            throw new \RuntimeException('git ' . implode(' ', $args) . ' failed: ' . implode("\n", $output));
        }
    }

    private static function write(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            throw new \RuntimeException("cannot write $path");
        }
    }

    private static function rmTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
