<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\BaselineStaleDoorException;
use Phpdup\Reporting\BaselineStore;

/**
 * sh-19 (php-dup-finder-shell-019): the baseline stale-door is a TYPE,
 * not a magic code. Every door-level arm of BaselineStore's two readers
 * raises BaselineStaleDoorException (still code 2 for the CLI exit
 * contract), both mid-REPAIR call sites catch that type, and an unrelated
 * RuntimeException carrying code 2 is NOT the door.
 *
 * Pre-fix anti-vacuity (parent commit 3581193e): the class did not exist
 * and both catch sites keyed on getCode() === 2, so every assertion in
 * this file fails at the parent — pins the fix, not the fixture.
 */
final class BaselineStaleDoorTypeTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup-door-type-test-' . uniqid();
        mkdir($this->tmpDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir);
    }

    public function testTheDoorIsAFinalSubclassOfTheRuntimeExceptionItReplaced(): void
    {
        $door = new \ReflectionClass(BaselineStaleDoorException::class);
        self::assertTrue($door->isFinal(), 'the door type must not accrete subclasses');
        $parent = $door->getParentClass();
        self::assertNotFalse($parent);
        self::assertSame(\RuntimeException::class, $parent->getName(),
            'extending \RuntimeException keeps the historical catch-all posture of the class');
        self::assertSame(2, (new BaselineStaleDoorException('x'))->getCode(),
            'the CLI exit-2 contract is baked in, never re-minted per throw site');
    }

    public function testReadBaselineDoorArmsRaiseTheTypeNotABareCode(): void
    {
        $store = new BaselineStore();

        $empty = $this->tmpDir . '/empty.json';
        file_put_contents($empty, '');
        $this->assertDoorArm(fn(): mixed => $store->readBaseline($empty), 'Baseline file is empty');

        $truncated = $this->tmpDir . '/truncated.json';
        file_put_contents($truncated, '{"version": 4, "clu');
        $this->assertDoorArm(fn(): mixed => $store->readBaseline($truncated), 'not valid JSON');

        $emptyDoc = $this->tmpDir . '/empty-doc.json';
        file_put_contents($emptyDoc, '[]');
        $this->assertDoorArm(fn(): mixed => $store->readBaseline($emptyDoc), 'empty JSON document');
    }

    public function testReadDispositionsDoorArmsRaiseTheTypeNotABareCode(): void
    {
        $store = new BaselineStore();

        $empty = $this->tmpDir . '/empty.json';
        file_put_contents($empty, '   ');
        $this->assertDoorArm(fn(): mixed => $store->readDispositions($empty), 'Baseline file is empty');

        $truncated = $this->tmpDir . '/truncated.json';
        file_put_contents($truncated, '{"version"');
        $this->assertDoorArm(fn(): mixed => $store->readDispositions($truncated), 'not valid JSON');

        $emptyDoc = $this->tmpDir . '/empty-doc.json';
        file_put_contents($emptyDoc, '{}');
        $this->assertDoorArm(fn(): mixed => $store->readDispositions($emptyDoc), 'empty JSON document');
    }

    /**
     * The finding's whole point: identity by code is laundering waiting to
     * happen. A foreign code-2 RuntimeException must never satisfy the
     * door contract, and the shipped door must satisfy it by EXACT class,
     * not merely by instanceof.
     */
    public function testAnUnrelatedCodeTwoRuntimeExceptionIsNotTheDoor(): void
    {
        $stranger = new \RuntimeException('x', 2);
        self::assertSame(2, $stranger->getCode(), 'the stranger carries the old magic code');
        self::assertNotInstanceOf(BaselineStaleDoorException::class, $stranger,
            'code 2 alone must never pass as the stale-door identity');

        // ...and the door itself matches EXACTLY, never as a widened type:
        $store = new BaselineStore();
        $empty = $this->tmpDir . '/empty.json';
        file_put_contents($empty, '');
        try {
            $store->readDispositions($empty);
            self::fail('the empty door arm must refuse');
        } catch (BaselineStaleDoorException $e) {
            self::assertSame(BaselineStaleDoorException::class, get_class($e),
                'the shipped door must arrive as the exact class, not a widened subtype');
        } catch (\RuntimeException $e) {
            self::fail('the door must arrive as its typed class, got ' . get_class($e));
        }
    }

    /**
     * Source-shape belt at the two mid-REPAIR call sites: the door is
     * caught by TYPE and the `getCode() === 2` screen is gone from the
     * code of both files (the phrase may only survive in commentary).
     * At the parent commit the catch needle is absent and the code-line
     * screen still exists, so this leg is red pre-fix by construction.
     */
    public function testBothCallSitesCatchTheTypeAndNeverTheCode(): void
    {
        $root = dirname(__DIR__, 3);
        $needle = '} catch (BaselineStaleDoorException $e) {';
        $sites  = ['src/Cli/Command.php', 'src/Pipeline/Stages/ReportStage.php'];

        foreach ($sites as $relative) {
            $path = $root . '/' . $relative;
            self::assertFileExists($path);
            $lines = file($path);
            self::assertIsArray($lines);

            $catchHits = 0;
            $codeScreenOnLiveCode = false;
            foreach ($lines as $line) {
                $trimmed = ltrim($line);
                if ($trimmed === $needle . "\n") {
                    $catchHits++;
                }
                if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*')) {
                    continue; // commentary never counts as code
                }
                if (str_contains($line, 'getCode() !== 2')) {
                    $codeScreenOnLiveCode = true;
                }
            }

            self::assertSame(1, $catchHits,
                "$relative must catch the door type exactly once");
            self::assertFalse($codeScreenOnLiveCode,
                "$relative still screens the door on getCode() !== 2 — the laundering grammar shell-019 bans");
        }
    }

    /**
     * @param \Closure(): mixed $arm
     */
    private function assertDoorArm(\Closure $arm, string $messageNeedle): void
    {
        try {
            $arm();
            self::fail("door arm expected: {$messageNeedle}");
        } catch (BaselineStaleDoorException $e) {
            self::assertSame(BaselineStaleDoorException::class, get_class($e),
                'the door must arrive as its exact typed class');
            self::assertSame(2, $e->getCode(),
                'the typed door keeps the CLI exit-2 code contract');
            self::assertStringContainsString($messageNeedle, $e->getMessage());
        } catch (\RuntimeException $e) {
            self::fail("door arm must not surface as bare RuntimeException: {$messageNeedle}");
        }
    }
}
