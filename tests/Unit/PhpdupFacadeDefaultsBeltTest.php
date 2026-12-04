<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Phpdup;

/**
 * Drift belt for once-S46 (php-dup-finder-once-113).
 *
 * The src/Phpdup.php facade used to re-copy the Config default set as
 * property initialisers, so a Config-side default change would silently
 * give embedders different detection results than the CLI. The facade now
 * delegates: unset knobs resolve at run() time from Config::defaults().
 *
 * Belt 1 (this file's first test): with NO knob set, every public field of
 * the Report's Config must equal the Config::defaults() instance for the
 * same paths — compared exhaustively via reflection, so a NEW Config field
 * is covered the day it lands (it must arrive unchanged through the
 * facade). If the facade ever re-introduces a copied literal, this fails.
 *
 * Belt 2: every fluent knob the caller DOES set must still reach the
 * Config — the null-sentinel refactor must not swallow explicit values.
 */
final class PhpdupFacadeDefaultsBeltTest extends TestCase
{
    /** @var list<string> */
    private const PATHS = [__DIR__ . '/../Fixtures/unique'];

    public function testUnsetKnobsResolveToConfigDefaultsAcrossEveryField(): void
    {
        $expected = Config::defaults(self::PATHS);
        $report = (new Phpdup())->paths(self::PATHS)->run();
        $actual = $report->config;

        // Reflection walk over ALL public fields of Config: neither the
        // facade's enumerated legs nor an omitted leg may shift any value.
        $checked = 0;
        foreach ((new \ReflectionClass(Config::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue; // class constants-as-props (FINGERPRINT_ID_MODES etc.) are rosters, not values
            }
            $checked++;
            self::assertEquals(
                $property->getValue($expected),
                $property->getValue($actual),
                "facade default drifted from Config::defaults() on Config::\${$property->getName()}"
            );
        }
        self::assertGreaterThan(40, $checked, 'reflection walk must cover the full Config surface');
    }

    public function testExplicitKnobsStillReachConfig(): void
    {
        $report = (new Phpdup())
            ->paths(self::PATHS)
            ->minBlockSize(3)
            ->maxBlockSize(400)
            ->normalization('strict')
            ->similarity(0.55)
            ->treeThreshold(0.65)
            ->minImpact(7)
            ->workers(2)
            ->noLazyAst()
            ->run();
        $config = $report->config;

        self::assertSame(3, $config->minBlockSize);
        self::assertSame(400, $config->maxBlockSize);
        self::assertSame('strict', $config->normalizationMode);
        self::assertSame(0.55, $config->similarityThreshold);
        self::assertSame(0.65, $config->treeThreshold);
        self::assertSame(7, $config->minClusterImpact);
        self::assertSame(2, $config->workers);
        self::assertFalse($config->lazyAst, 'noLazyAst() must still reach the Config');
        // Untouched legs keep riding the defaults instance alongside them.
        self::assertSame(
            Config::defaults(self::PATHS)->exclude,
            $config->exclude,
            'exclude stays delegated even when other knobs are set'
        );
    }

    public function testForkedConfigurationsDoNotLeakSetters(): void
    {
        $base = (new Phpdup())->paths(self::PATHS)->minBlockSize(3);
        $fork = $base->minBlockSize(9);

        $baseReport = $base->run();
        $forkReport = $fork->run();

        self::assertSame(3, $baseReport->config->minBlockSize);
        self::assertSame(9, $forkReport->config->minBlockSize, 'immutable builder: forked setter must not mutate the shared base');
    }
}
