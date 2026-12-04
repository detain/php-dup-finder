<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Clusterer;
use PHPUnit\Framework\TestCase;

/**
 * once-S24 (php-dup-finder-once-047): first-order CLI detection knobs
 * state their defaults in the help text.
 *
 * The copy is no longer hand-typed: configure() interpolates every
 * advertised default from the live Config defaults (Config::defaults(),
 * i.e. the constructor's default arguments / constants), so help and code
 * share one source of truth. This belt closes the loop from the other
 * side — it rebuilds each advertised string FROM Config::defaults() and
 * asserts it is present in the option description. Changing a default
 * without refreshing the help (or deleting an advertisement) fails here,
 * instead of silently misleading a CI author about what is on by default.
 */
final class ConfigDefaultHelpBeltTest extends TestCase
{
    public function testEveryFirstOrderDetectionKnobAdvertisesItsConfigDefault(): void
    {
        $defaults = Config::defaults([]);
        $options = (new Command())->getDefinition()->getOptions();

        // knob => [option name, substring the help must contain — built
        // from the SAME source configure() interpolates from]. The
        // candidate-budget/CI-gate knobs keep their established prose
        // shape ("Default N;" / "N = disabled."); the rest carry the
        // canonical "(default: N)" suffix.
        $advertised = [
            '--min-block-size' => ['min-block-size', '(default: ' . $defaults->minBlockSize . ')'],
            '--mode' => ['mode', '(default: ' . $defaults->normalizationMode . ')'],
            '--similarity' => ['similarity', '(default: ' . self::twoDecimals($defaults->similarityThreshold) . ')'],
            '--max-df' => ['max-df', '(default: ' . self::twoDecimals($defaults->maxDocumentFrequency) . ')'],
            '--candidate-budget' => ['candidate-budget', 'Default ' . number_format($defaults->candidateBudget) . ';'],
            '--optional-blocks' => ['optional-blocks', '(default: ' . ($defaults->optionalBlocksEnabled ? 'on' : 'off') . ')'],
            '--optional-blocks-containment' => ['optional-blocks-containment', '(default: ' . self::twoDecimals($defaults->optionalBlocksContainment) . ')'],
            '--min-impact' => ['min-impact', '(default: ' . $defaults->minClusterImpact . ')'],
            '--score-mode' => ['score-mode', '(default: ' . $defaults->scoreMode . ')'],
            '--max-hole-coverage' => ['max-hole-coverage', '(default: ' . number_format($defaults->maxHoleCoverage, 1) . ' '],
            '--ted-weights' => ['ted-weights', '(default: ' . $defaults->tedWeights . ')'],
            '--scorer' => ['scorer', '(default: ' . $defaults->scorer . ')'],
            '--ir-threshold' => ['ir-threshold', '(default: ' . self::twoDecimals($defaults->irThreshold) . ')'],
            '--ml-pair-threshold' => ['ml-pair-threshold', '(default: ' . self::twoDecimals($defaults->mlPairThreshold) . ')'],
            '--fail-on-impact' => ['fail-on-impact', $defaults->failOnImpact . ' = disabled.'],
            '--max-clusters' => ['max-clusters', $defaults->maxClusters . ' = disabled.'],
        ];

        foreach ($advertised as $flag => [$name, $needle]) {
            self::assertArrayHasKey($name, $options, "{$flag} must be registered on the analyze command");
            self::assertStringContainsString(
                $needle,
                $options[$name]->getDescription(),
                "{$flag} help must advertise the live Config default ({$needle})"
            );
        }
    }

    public function testCandidateBudgetConfigDefaultMatchesClustererCeiling(): void
    {
        // The help prints the Config default; AGENTS.md documents it as
        // "default Clusterer::MAX_CANDIDATE_PAIRS". Keep the two literals
        // in lockstep so the advertised number stays the real ceiling.
        self::assertSame(Clusterer::MAX_CANDIDATE_PAIRS, Config::defaults([])->candidateBudget);
    }

    public function testAdvertisedDefaultsRenderTheirConcreteShape(): void
    {
        // Non-vacuity arm: the needles above are derived from Config, so a
        // formatting collapse (e.g. every value stringifying to '') could
        // still pass a contains-check. Pin today's literal renderings.
        $options = (new Command())->getDefinition()->getOptions();

        self::assertStringContainsString('(default: 8)', $options['min-block-size']->getDescription());
        self::assertStringContainsString('(default: aggressive)', $options['mode']->getDescription());
        self::assertStringContainsString('(default: 0.80)', $options['similarity']->getDescription());
        self::assertStringContainsString('(default: 0.01)', $options['max-df']->getDescription());
        self::assertStringContainsString('Default 60,000,000;', $options['candidate-budget']->getDescription());
        self::assertStringContainsString('(default: on)', $options['optional-blocks']->getDescription());
        self::assertStringContainsString('(default: 0.85)', $options['optional-blocks-containment']->getDescription());
        self::assertStringContainsString('(default: 20)', $options['min-impact']->getDescription());
        self::assertStringContainsString('(default: global)', $options['score-mode']->getDescription());
        self::assertStringContainsString('(default: 1.0', $options['max-hole-coverage']->getDescription());
    }

    private static function twoDecimals(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
