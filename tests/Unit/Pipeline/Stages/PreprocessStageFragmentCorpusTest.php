<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use Phpdup\Cli\Config;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * engine-S30 (engine-032) — the END-STATE EQUIVALENCE pin of the fragment
 * mint pre-filter.
 *
 * The miner no longer materialises every 3..40-statement window of a list:
 * FRAGMENT_MAX_MINTED_WINDOW (17 = the largest run size observed to survive
 * §5c suppression on the pinned corpora + one S-max witness tier) caps the
 * minted sizes. The law this pin guards is "mint less, suppress the SAME":
 * the final block set that SURVIVES PreprocessStage suppression with the
 * fragment kind enabled over tests/Fixtures is byte-identical to the set
 * the full doc-space minting produced — captured on master BEFORE the cap
 * landed (pre-change probe, same two-stage cold path, same roster) and
 * recorded verbatim below.
 *
 * Why the cap is equivalence-safe by construction (documented in the
 * constant): every suppression input of a surviving run of size s <= 16 is
 * minted at size <= 17 — support is keyed by the run's own structuralHash
 * (which fixes its size), and the one-step witnesses live at s+1 <= 17;
 * above the horizon, nothing on these corpora ever survived. The
 * corpus-side belt for the same claim at the CLUSTER level is
 * MicroFixtureAuditTest (its fragment rows must not move), and the
 * minting-side belt is BlockExtractorFragmentTest's horizon arithmetic.
 */
final class PreprocessStageFragmentCorpusTest extends TestCase
{
    /**
     * Survivor tuples captured on pre-cap master: file (relative to
     * tests/Fixtures)|fragmentPos|fragmentSize|structuralHash|W-or-dash,
     * sorted. 20 rows; sizes present {3, 6, 8, 9, 16}; the 16-tier drift
     * e2e rows are the observed-survival evidence the horizon constant
     * encodes.
     */
    private const PRE_CAP_SURVIVORS = [
        'drift/e2e/E2eGuardedOne.php|1|16|ff82f16d5dac3f0e2d4e025fc1a9ff6d|-',
        'drift/e2e/E2eGuardedOne.php|1|3|f245898ba908c76bad3bb6fc2a2af086|-',
        'drift/e2e/E2eGuardedThree.php|1|16|ff82f16d5dac3f0e2d4e025fc1a9ff6d|-',
        'drift/e2e/E2eGuardedThree.php|1|3|f245898ba908c76bad3bb6fc2a2af086|-',
        'drift/e2e/E2eGuardedTwo.php|1|16|ff82f16d5dac3f0e2d4e025fc1a9ff6d|-',
        'drift/e2e/E2eGuardedTwo.php|1|3|f245898ba908c76bad3bb6fc2a2af086|-',
        'drift/guard_five/FiveDropOne.php|1|3|48dec52e457bbca16f6ee9c58ade823c|-',
        'drift/guard_five/FiveDropTwo.php|1|3|48dec52e457bbca16f6ee9c58ade823c|-',
        'drift/guard_five/FiveFull.php|2|3|48dec52e457bbca16f6ee9c58ade823c|-',
        'micro-fixture/preamble_0.php|0|8|63e932b0e59a9fc1fec1afead72e01ad|-',
        'micro-fixture/preamble_0.php|0|9|75d3caaff58a9d9a0dd2b95bfd5c0d0b|-',
        'micro-fixture/preamble_1.php|0|8|63e932b0e59a9fc1fec1afead72e01ad|-',
        'micro-fixture/preamble_2.php|0|8|63e932b0e59a9fc1fec1afead72e01ad|-',
        'micro-fixture/preamble_2.php|0|9|75d3caaff58a9d9a0dd2b95bfd5c0d0b|-',
        'micro-fixture/preamble_3.php|0|8|63e932b0e59a9fc1fec1afead72e01ad|-',
        'micro-fixture/preamble_4.php|0|8|63e932b0e59a9fc1fec1afead72e01ad|-',
        'micro-fixture/preamble_4.php|0|9|75d3caaff58a9d9a0dd2b95bfd5c0d0b|-',
        'micro-fixture/scripts_0.php|0|6|1a93a150a2cb4b25dfecb4030e3b875b|-',
        'micro-fixture/scripts_1.php|0|6|1a93a150a2cb4b25dfecb4030e3b875b|-',
        'micro-fixture/scripts_2.php|0|6|1a93a150a2cb4b25dfecb4030e3b875b|-',
    ];

    /** @return list<string> */
    private function survivors(array $allowedKinds): array
    {
        $root = realpath(__DIR__ . '/../../../Fixtures');
        $this->assertNotFalse($root, 'tests/Fixtures missing');

        $config = new Config(
            paths: [$root],
            exclude: Config::defaults([])->exclude,
            maxDocumentFrequency: 0.9,
            minClusterImpact: 1,
            workers: 1,
            lazyAst: false,
            allowedKinds: $allowedKinds,
            // Cold, unique cacheDir: shared warm caches (sibling CLI/make
            // runs) must never replay stale fragment rows into the pin.
            cacheDir: sys_get_temp_dir() . '/phpdup-es30-corpus-' . getmypid() . '-' . (string) getmyuid(),
        );
        $state = new PipelineState($config);
        $out = new NullOutput();
        (new ScanningStage())->run($state, $out);
        (new PreprocessStage(useCache: false))->run($state, $out);
        $this->assertSame(0, $state->parseErrors, 'the fixture corpora must parse cleanly');

        $tuples = [];
        foreach ($state->blocks as $b) {
            if ($b->kind !== BlockExtractor::FRAGMENT_KIND) {
                continue;
            }
            $tuples[] = str_replace($root . '/', '', $b->file)
                . '|' . $b->fragmentPos
                . '|' . $b->fragmentSize
                . '|' . $b->structuralHash
                . '|' . ($b->fragmentWhole ? 'W' : '-');
        }
        sort($tuples);

        return $tuples;
    }

    public function testSurvivorsOverFixturesUnchangedByTheMintCap(): void
    {
        $actual = $this->survivors([
            'function', 'method', 'closure', 'arrow', 'if', 'for', 'foreach', 'while', 'do',
            'try', 'switch', 'match', BlockExtractor::FRAGMENT_KIND, 'class',
        ]);

        $this->assertSame(
            self::PRE_CAP_SURVIVORS,
            $actual,
            'engine-S30 law "mint less, suppress the SAME": the fragment survivor set over tests/Fixtures moved under the window-size cap — either the cap ate a witness (raise FRAGMENT_MAX_MINTED_WINDOW with a new benchmark note) or the corpora gained fragment-bearing files (re-capture deliberately, never silently)',
        );
    }

    public function testNoCapSurvivorExceedsTheMintHorizon(): void
    {
        // Belt on the constant itself: with the horizon minting sizes up to
        // 17, a survivor AT the horizon would be the maintenance trigger to
        // revisit FRAGMENT_MAX_MINTED_WINDOW (the cap's boundary witness
        // tier is only honest because today's corpora top out at 16).
        foreach ($this->survivors([
            'function', 'method', 'closure', 'arrow', 'if', 'for', 'foreach', 'while', 'do',
            'try', 'switch', 'match', BlockExtractor::FRAGMENT_KIND, 'class',
        ]) as $tuple) {
            $parts = explode('|', $tuple);
            $this->assertLessThan(
                BlockExtractor::FRAGMENT_MAX_MINTED_WINDOW,
                (int) $parts[2],
                'a fragment survived AT the mint horizon — the cap boundary now depends on unminted witnesses: ' . $tuple,
            );
        }
    }

    public function testDefaultRosterNeverMintsFragmentsOnTheCorpora(): void
    {
        // The demand-gate half of the law: without 'fragment' named, the
        // corpora carry ZERO fragment blocks — the pre-filter is a no-op
        // on every default run (byte-identical posture, item 2.1).
        $tuples = $this->survivors([
            'function', 'method', 'closure', 'arrow', 'if', 'for', 'foreach', 'while', 'do',
            'try', 'switch', 'match',
        ]);
        $this->assertSame([], $tuples);
    }
}
