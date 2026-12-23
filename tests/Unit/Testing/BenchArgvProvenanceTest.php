<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;

/**
 * once-069 / E-98 — the knobs a measurement ran under are part of the
 * measurement's meaning. bench/run.php's phpdup row dials
 * `--min-impact 0 --max-df 0.5`, not the shipping defaults, and until
 * now nothing in the artifact or the detection-rate footer said so.
 *
 * This belt pins the two halves of the cure in-process through the
 * PHPDUP_BENCH_RUN_LIB / PHPDUP_BENCH_SCORE_LIB seams:
 *   - every row runTool() writes carries its EFFECTIVE argv (poisoned
 *     rows included — argv is provenance, not a measurement, so the
 *     L-2 nulling law that empties wall/peak/clusters never touches it);
 *   - collectRunKnobs() filters the rows to the scored corpus and
 *     distinguishes recorded argv from pre-E-98 rows that recorded
 *     none;
 *   - buildProvenanceBlock() renders the knobs block into the footer,
 *     with the honest "not recorded" disclosures for pre-E-98
 *     artifacts — never a silently reconstructed default posture.
 *
 * The cross-venue law this enforces is once-170's: the fuzz harness
 * runs minBlockSize 4 while bench's CLI row runs 0/0.5 under one
 * published metric name; the footer is where a reader can no longer
 * be fooled about which posture produced which number.
 */
final class BenchArgvProvenanceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        if (!defined('PHPDUP_BENCH_RUN_LIB')) {
            define('PHPDUP_BENCH_RUN_LIB', true);
        }
        if (!defined('PHPDUP_BENCH_SCORE_LIB')) {
            define('PHPDUP_BENCH_SCORE_LIB', true);
        }
        require_once $this->root . '/bench/run.php';
        require_once $this->root . '/bench/score.php';
    }

    /**
     * Shape a minimal adapter: runTool() consumes name/ok_rc/cmd_for/
     * parse only (skip_for/files_for are the driver's admission gate,
     * not part of a row's mint).
     *
     * @param list<string> $argv
     * @return array<string, mixed>
     */
    private static function noopTool(array $argv, int $okRc = 0): array
    {
        return [
            'name'    => 'noop',
            'ok_rc'   => [$okRc],
            'cmd_for' => static fn (string $corpusPath, string $tmpDir): array
                => ['argv' => $argv, 'json_out' => null],
            'parse'   => static fn (string $stdout, ?string $jsonOut, array $extra): array
                => ['clusters' => 0, 'extra' => []],
        ];
    }

    /**
     * @param array<string, mixed> $tool
     * @return array{name:string, path:string}
     */
    private static function scratchCorpus(): array
    {
        return ['name' => 'argv-provenance-scratch', 'path' => sys_get_temp_dir()];
    }

    public function testCleanRowCarriesItsEffectiveArgv(): void
    {
        $argv = [PHP_BINARY, '-r', 'echo 1;'];
        $row  = runTool(self::noopTool($argv), self::scratchCorpus(), 10);

        self::assertNull($row['error'], 'a rc-0 row must not be poisoned: ' . var_export($row, true));
        self::assertSame($argv, $row['argv'], 'the row must echo the exact argv the adapter produced');
        self::assertSame(0, $row['clusters']);
    }

    public function testPoisonedRowStillCarriesTheAttemptedArgv(): void
    {
        $argv = [PHP_BINARY, '-r', 'exit(3);'];
        $row  = runTool(self::noopTool($argv), self::scratchCorpus(), 10);

        self::assertSame('exit-3', $row['error']);
        // The L-2 nulling law: nothing measurable survives a poison…
        self::assertNull($row['wall_s']);
        self::assertNull($row['peak_mb']);
        self::assertNull($row['clusters']);
        // …but the attempted knobs are provenance and must remain visible,
        // otherwise an exit-3 row tells a reader nothing about what crashed.
        self::assertSame($argv, $row['argv']);
    }

    public function testCollectRunKnobsFiltersCorpusAndDisclosesMissingArgv(): void
    {
        $rows = [
            ['corpus' => 'synthetic-fuzz', 'tool' => 'phpdup', 'argv' => ['bin/phpdup', 'analyze', '--min-impact', '0']],
            ['corpus' => 'text-twins', 'tool' => 'phpdup', 'argv' => ['bin/phpdup', 'analyze']],
            ['corpus' => 'synthetic-fuzz', 'tool' => 'phpcpd'], // pre-E-98 row: no argv key at all
            ['corpus' => 'synthetic-fuzz', 'tool' => 'jscpd', 'argv' => 'not-an-array'], // corrupt: disclose as null
        ];

        self::assertSame(
            [
                ['tool' => 'phpdup', 'argv' => ['bin/phpdup', 'analyze', '--min-impact', '0']],
                ['tool' => 'phpcpd', 'argv' => null],
                ['tool' => 'jscpd', 'argv' => null],
            ],
            collectRunKnobs($rows, 'synthetic-fuzz'),
            'knobs must cover exactly the scored corpus, recorded argv echoed and unrecorded disclosed as null'
        );
    }

    /**
     * @param list<array{tool:string, argv:?list<string>}> $knobs
     * @return string
     */
    private function footer(array $knobs): string
    {
        $prov = provenanceOf('/tmp/run-generation.json', [
            'generated_at' => '2026-12-23T00:00:00+00:00',
            'phpdup_sha'   => 'deadbeef',
            'host'         => 'bench-host',
            'php_version'  => '8.3',
            'rows'         => [],
        ]);
        return implode("\n", buildProvenanceBlock(
            $prov,
            [],
            '.ground-truth.json',
            true,
            5,
            'tree-sha',
            1700000000,
            $knobs
        ));
    }

    public function testFooterRendersRecordedKnobsPerTool(): void
    {
        $knobs = [
            ['tool' => 'phpdup', 'argv' => ['bin/phpdup', 'analyze', '--min-impact', '0', '--max-df', '0.5']],
        ];
        $footer = $this->footer($knobs);

        self::assertStringContainsString('- Run knobs (effective argv per scored row):', $footer);
        self::assertStringContainsString(
            '  - `phpdup`: `' . implode(' ', array_map('escapeshellarg', $knobs[0]['argv'])) . '`',
            $footer,
            'the argv must be echoed shell-quoted verbatim, never reformatted'
        );
        self::assertStringNotContainsString('pre-E-98', $footer);
    }

    public function testFooterDisclosesUnrecordedRowsInsteadOfAssumingDefaults(): void
    {
        $footer = $this->footer([
            ['tool' => 'phpdup', 'argv' => ['bin/phpdup', 'analyze']],
            ['tool' => 'phpcpd', 'argv' => null],
        ]);

        self::assertStringContainsString(
            '  - `phpcpd`: argv not recorded by the writer (pre-E-98 run artifact)',
            $footer,
            'a row with no argv is disclosed as unrecorded, never quietly defaulted'
        );
    }

    public function testFooterDisclosesPreE98WriterWhenWholeRunLacksKnobs(): void
    {
        $footer = $this->footer([]);

        self::assertStringContainsString(
            '  - none — this run generation recorded no per-row argv (pre-E-98 writer)',
            $footer
        );
    }

    public function testFooterCarriesNoKnobsBlockWhenNothingIsScored(): void
    {
        $lines = buildProvenanceBlock(
            null,
            [],
            '.ground-truth.json',
            true,
            5,
            'tree-sha',
            1700000000,
            [['tool' => 'phpdup', 'argv' => ['x']]]
        );
        $footer = implode("\n", $lines);

        self::assertStringContainsString('- Source run: none', $footer);
        self::assertStringNotContainsString('Run knobs', $footer, 'with no scored generation there is no measurement whose knobs to name');
    }
}
