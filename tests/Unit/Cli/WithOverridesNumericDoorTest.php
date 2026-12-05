<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Config;
use PHPUnit\Framework\TestCase;

/**
 * shell-S34 (php-dup-finder-shell-034): Config::withOverrides() numeric door.
 *
 * The override legs used to blind-cast numerics — `(int)'banana'` landed `0`
 * (for candidate_budget that SILENTLY MEANT UNLIMITED pair generation) and a
 * decimal truncated through the same laundering. The casts are gone: raw
 * override values ride straight into Config's strict-typed constructor, so
 * the declared type (plus the ctor's range gates) is the ONE refusal door —
 * the existing backstop the plan notes name as preferred.
 *
 * Tier bookkeeping this file also pins: the CLI/config-file leg is parsed
 * upstream by ConfigLoader's NUMERIC_KEYS boundary (NumericFlagCoercionTest
 * owns that tier); nothing in this door moves it. The per-directory route
 * (effectiveFor → withOverrides) is what reaches this door with JSON-native
 * values — native int/float ride through identity, strings are refused.
 *
 * MUTATION READING: reintroducing a blind `(int)`/`(float)` cast on any
 * numeric leg makes that leg's refusal arms below receive no exception at
 * all ('banana' lands 0, '9' lands 9, 12.7 lands 12) and the arm fails —
 * the refusal, not just the value, is the contract.
 */
final class WithOverridesNumericDoorTest extends TestCase
{
    /**
     * The eight int-typed numeric legs: override key => property.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function intLegs(): array
    {
        return [
            'min_block_size'     => ['min_block_size', 'minBlockSize'],
            'max_block_size'     => ['max_block_size', 'maxBlockSize'],
            'min_cluster_impact' => ['min_cluster_impact', 'minClusterImpact'],
            'ngram_size'         => ['ngram_size', 'ngramSize'],
            'llm_max_findings'   => ['llm_max_findings', 'llmMaxFindings'],
            'fail_on_impact'     => ['fail_on_impact', 'failOnImpact'],
            'max_clusters'       => ['max_clusters', 'maxClusters'],
            'candidate_budget'   => ['candidate_budget', 'candidateBudget'],
        ];
    }

    /**
     * The five float-typed numeric legs: override key => property.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function floatLegs(): array
    {
        return [
            'similarity_threshold' => ['similarity_threshold', 'similarityThreshold'],
            'tree_threshold'       => ['tree_threshold', 'treeThreshold'],
            'max_df'               => ['max_df', 'maxDocumentFrequency'],
            'ir_threshold'         => ['ir_threshold', 'irThreshold'],
            'ml_pair_threshold'    => ['ml_pair_threshold', 'mlPairThreshold'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('intLegs')]
    public function testIntLegRefusesNonNumericStringLoudly(string $key, string $property): void
    {
        // The acceptance scenario: 'banana' must raise the loud refusal,
        // never land 0. (min_block_size itself has no ctor range gate —
        // pre-fix, (int)'banana' = 0 would have sailed through silently,
        // which is exactly what the typed door now closes.)
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be of type int');
        Config::defaults([__DIR__])->withOverrides([$key => 'banana']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('floatLegs')]
    public function testFloatLegRefusesNonNumericStringLoudly(string $key, string $property): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be of type float');
        Config::defaults([__DIR__])->withOverrides([$key => 'banana']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('intLegs')]
    public function testIntLegRefusesNumericStringsNotJustGarbage(string $key, string $property): void
    {
        // The retired policy made an explicit exception for '9' ("the cast
        // must hold"). Strict typing draws the line at the DECLARED TYPE:
        // a numeric string is still a string, and one loud door beats a
        // per-value negotiation. JSON has native number types — a config
        // file that means 9 writes 9.
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be of type int');
        Config::defaults([__DIR__])->withOverrides([$key => '9']);
    }

    public function testIntLegRefusesDecimalsInsteadOfTruncating(): void
    {
        // Old behavior: (int)12.7 truncated to 12 in silence. Typed door:
        // a float into an int param is a loud refusal under strict_types.
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be of type int');
        Config::defaults([__DIR__])->withOverrides(['candidate_budget' => 12.7]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nativeIntValues(): array
    {
        return self::intLegs();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nativeIntValues')]
    public function testNativeIntRidesThroughIdentity(string $key, string $property): void
    {
        $derived = Config::defaults([__DIR__])->withOverrides([$key => 12]);
        self::assertSame(12, $derived->{$property}, "$key must land as int(12)");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('floatLegs')]
    public function testNativeFloatRidesThroughIdentity(string $key, string $property): void
    {
        $derived = Config::defaults([__DIR__])->withOverrides([$key => 0.5]);
        self::assertSame(0.5, $derived->{$property}, "$key must land as float(0.5)");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('floatLegs')]
    public function testIntIntoFloatLegStillWidens(string $key, string $property): void
    {
        // PHP typing (unchanged by this step): an int into a float param
        // widens — json_decode("1") gives int(1), the float legs must keep
        // accepting native whole numbers exactly as the (float) cast did.
        $derived = Config::defaults([__DIR__])->withOverrides([$key => 1]);
        self::assertSame(1.0, $derived->{$property}, "$key must widen to float(1.0)");
    }

    public function testTypedValuesStillReachTheConstructorDomainGates(): void
    {
        // "Route numerics through the constructor's domain gate" — the
        // range checks fire through this door on typed values, proving the
        // refusal story is the constructor, not a second coercion table.
        $root = Config::defaults([__DIR__]);

        try {
            $root->withOverrides(['similarity_threshold' => 2.0]);
            self::fail('similarity_threshold 2.0 must trip the [0, 1] gate');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('similarity_threshold out of range', $e->getMessage());
        }

        try {
            $root->withOverrides(['llm_max_findings' => 5000]);
            self::fail('llm_max_findings 5000 must trip the 1..1000 gate');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('llm_max_findings must be within 1..1000', $e->getMessage());
        }

        try {
            $root->withOverrides(['candidate_budget' => -1]);
            self::fail('candidate_budget -1 must trip the >= 0 gate');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('candidate_budget must be >= 0', $e->getMessage());
        }
    }

    public function testUnsetLegsKeepRootValuesAndEmptyDictIsIdentity(): void
    {
        // The door moved its interior policy only: legs the dict does not
        // name still copy $this, and an empty dict derives an equal vector.
        $root = Config::defaults([__DIR__]);
        $derived = $root->withOverrides(['min_block_size' => 12]);
        self::assertSame(12, $derived->minBlockSize);
        self::assertSame($root->treeThreshold, $derived->treeThreshold);
        self::assertSame($root->candidateBudget, $derived->candidateBudget);
        self::assertSame(get_object_vars($root), get_object_vars($root->withOverrides([])));
    }
}
