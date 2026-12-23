<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;

/**
 * sh-11 (shell-011): the NaN admission doors.
 *
 * Both float doors in ConfigLoader compared with `< / >`, and every NaN
 * comparison is false — a native NAN float sailed through assertDomain
 * and assertFloat01 as "in range" and armed its knob with a value that
 * silently disables the check downstream. These tests pin the closed
 * doors, and — just as deliberately — the verdicts that must NOT move:
 * a null-max assertDomain door keeps admitting a native +INF and keeps
 * refusing -INF through its lower-bound arm, and the bounded doors keep
 * rejecting INF/-INF through their existing messages.
 *
 * The string lane ('NAN', 'INF') never reaches either door: is_numeric
 * refuses those spellings, so coerceFloat's "must be a number" refusal
 * still owns argv/config-string poisoning (pinned in ConfigTest and
 * NumericFlagCoercionTest, untouched here).
 */
final class NanAdmissionDoorsTest extends TestCase
{
    private static function assertDomain(string $key, int|float $value, int|float $min, int|float|null $max): void
    {
        $method = new \ReflectionMethod(ConfigLoader::class, 'assertDomain');
        $method->invoke(null, $key, $value, $min, $max);
    }

    private static function assertFloat01(mixed $v, string $path, string $where): void
    {
        $method = new \ReflectionMethod(ConfigLoader::class, 'assertFloat01');
        $method->invoke(new ConfigLoader(), $v, $path, $where);
    }

    public function testNullMaxDoorRefusesNaN(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_memory must not be NaN');
        self::assertDomain('max_memory', NAN, 0.0, null);
    }

    public function testBoundedDoorRefusesNaN(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_df must not be NaN');
        self::assertDomain('max_df', NAN, 0.0, 1.0);
    }

    /**
     * The corrected claim, pinned so nobody widens the change: +INF was
     * admitted through a null-max door before sh-11 and still is (no
     * upper bound exists there to break). -INF keeps its OLD refusal
     * through the lower-bound arm, and both still die at the bounded
     * doors' range arms — every non-NaN verdict in this file's title
     * family is status-quo.
     */
    public function testNullMaxDoorKeepsAdmittingNativeInf(): void
    {
        self::assertDomain('max_memory', INF, 0.0, null);
        try {
            self::assertDomain('max_memory', -INF, 0.0, null);
            $this->fail('null-max door admitted -INF');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('max_memory must be >= 0', $e->getMessage());
        }
    }

    public function testBoundedDoorStillRejectsInfThroughTheRangeArm(): void
    {
        try {
            self::assertDomain('max_df', INF, 0.0, 1.0);
            $this->fail('bounded door admitted INF');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('max_df must be in [0, 1]', $e->getMessage());
        }
        try {
            self::assertDomain('max_df', -INF, 0.0, 1.0);
            $this->fail('bounded door admitted -INF');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('max_df must be in [0, 1]', $e->getMessage());
        }
    }

    public function testFloat01DoorRefusesNaN(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("max_df must not be NaN in phpdup.json");
        self::assertFloat01(NAN, 'max_df', ' in phpdup.json');
    }

    public function testFloat01DoorStillRejectsInfThroughTheRangeArms(): void
    {
        foreach ([INF, -INF] as $poison) {
            try {
                self::assertFloat01($poison, 'max_df', '');
                $this->fail('f01 door accepted ' . var_export($poison, true));
            } catch (\RuntimeException $e) {
                $this->assertSame('max_df must be in [0, 1]', $e->getMessage());
            }
        }
    }

    /**
     * End-to-end over the real load() lane: a programmatic NAN override
     * for max_df is refused by the door (it previously reached Config
     * through the coercion boundary and, with no ctor guard at the time,
     * armed the run with a dead prefilter).
     */
    public function testLoadRefusesNativeNaNMaxDfAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_df must not be NaN');
        (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['max_df' => NAN],
            profileExclude: null,
        );
    }

    /**
     * The named acceptance: Config(maxDocumentFrequency: NAN) and
     * out-of-[0,1] throw with the family's voice, naming 'max_df'.
     */
    public function testConfigCtorGuardRejectsNonFiniteAndOutOfRange(): void
    {
        foreach ([NAN, INF, -INF, -0.1, 1.5] as $poison) {
            try {
                new Config(paths: ['src'], exclude: [], maxDocumentFrequency: $poison);
                $this->fail('max_df accepted ' . var_export($poison, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('max_df', $e->getMessage());
                $this->assertStringContainsString('must be a finite number in [0, 1]', $e->getMessage());
            }
        }
    }
}
