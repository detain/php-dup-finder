<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ConfigLoader;
use Phpdup\Cli\ProfileRegistry;
use PHPUnit\Framework\TestCase;

/**
 * E-29 (once-174) — ProfileRegistry reads project-owned packs through the
 * ONE bounded, loud config-file decode.
 *
 * The old load() leg ran an unbounded file_get_contents + json_decode while
 * every sibling document door (ConfigLoader::load()'s root leg, the
 * --validate-config probe, per-directory discovery) enforced
 * ConfigLoader::MAX_CONFIG_FILE_BYTES — a gigabyte custom profile hung the
 * run before any cap could speak. Routing through ConfigLoader::decodeConfigFile
 * gives the profile door the same ceiling AND the same refusal grammar: the
 * seam's reason string is composed verbatim into the profile voice on the
 * sibling shape "Profile '<name>' <reason>: <path>", so a >1 MiB pack, a
 * broken pack, an over-nested pack and an unreadable pack each answer with
 * the IDENTICAL reason the sibling doors emit for the same bytes.
 *
 * The metadata strip (_description, once-S54/S138 law) and the unknown-name
 * refusal keep owning their own grammar — pinned here so this step's reroute
 * provably moved only the decode leg.
 */
final class ProfileRegistryTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @chmod($file, 0o644);
                @unlink($file);
            }
            @rmdir($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    private function customPackDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-e29-' . uniqid('', true);
        self::assertNotFalse(mkdir($dir, 0o777, true));
        $this->tmpDir = $dir;
        return $dir;
    }

    /**
     * The acceptance shape: a custom pack past the shared cap refuses with
     * the size-cap reason — byte-identically to what the seam hands the
     * sibling doors for the same bytes, composed into the profile voice.
     */
    public function testOversizedProjectOwnedPackRefusesWithTheSharedSizeCapReason(): void
    {
        $dir = $this->customPackDir();
        $file = $dir . '/big.json';
        self::assertNotFalse(file_put_contents($file, str_repeat(' ', 2 * ConfigLoader::MAX_CONFIG_FILE_BYTES) . '{}'));

        $registry = new ProfileRegistry($dir);
        try {
            $registry->load('big');
            $this->fail('a 2 MiB custom pack must refuse, not be slurped whole');
        } catch (\RuntimeException $e) {
            $reason = ConfigLoader::decodeConfigFile($file);
            $this->assertIsString($reason, 'the shared seam answers the oversized pack with its reason');
            $this->assertSame(
                "Profile 'big' $reason: $file",
                $e->getMessage(),
                'the profile door composes the seam reason verbatim on the sibling "<subject> <reason>: <path>" shape',
            );
            $this->assertStringContainsString(
                'exceeds the size cap of ' . ConfigLoader::MAX_CONFIG_FILE_BYTES . ' bytes',
                $e->getMessage(),
            );
        }
    }

    /**
     * A broken pack names the real JSON failure (the JSON_THROW_ON_ERROR
     * posture shell-S06 shared with every sibling door) instead of the old
     * blanket "is not valid JSON".
     */
    public function testMalformedPackNamesTheRealJsonReason(): void
    {
        $dir = $this->customPackDir();
        $file = $dir . '/broken.json';
        self::assertNotFalse(file_put_contents($file, '{oops'));

        try {
            (new ProfileRegistry($dir))->load('broken');
            $this->fail('a malformed pack must refuse');
        } catch (\RuntimeException $e) {
            $this->assertSame("Profile 'broken' is not valid JSON (Syntax error): $file", $e->getMessage());
        }
    }

    /**
     * The depth bound travels with the seam: pathological nesting answers
     * "Maximum stack depth exceeded" rather than recursing into the parser's
     * own stack exhaustion (the shell-029 sibling posture).
     */
    public function testDeepNestedPackNamesTheDepthReason(): void
    {
        $dir = $this->customPackDir();
        $file = $dir . '/deep.json';
        self::assertNotFalse(file_put_contents($file, str_repeat('[', 700) . str_repeat(']', 700)));

        try {
            (new ProfileRegistry($dir))->load('deep');
            $this->fail('an over-nested pack must refuse');
        } catch (\RuntimeException $e) {
            $this->assertSame("Profile 'deep' is not valid JSON (Maximum stack depth exceeded): $file", $e->getMessage());
        }
    }

    /**
     * A top-level scalar is a shape failure, not a syntax failure — the
     * seam's distinct reason (same grammar the root-config door shows for
     * `null`).
     */
    public function testScalarTopLevelPackRefusesAsNotAJsonObject(): void
    {
        $dir = $this->customPackDir();
        $file = $dir . '/scalar.json';
        self::assertNotFalse(file_put_contents($file, 'null'));

        try {
            (new ProfileRegistry($dir))->load('scalar');
            $this->fail('a JSON null is not a profile object');
        } catch (\RuntimeException $e) {
            $this->assertSame("Profile 'scalar' is not a JSON object (got null): $file", $e->getMessage());
        }
    }

    /**
     * A stream failure names the OS reason instead of laundering into
     * "not valid JSON" (the shell-S06 distinction the seam carries for every
     * door).
     */
    public function testUnreadablePackNamesTheOsReason(): void
    {
        $dir = $this->customPackDir();
        $file = $dir . '/locked.json';
        self::assertNotFalse(file_put_contents($file, '{}'));
        chmod($file, 0o000);
        if (is_readable($file)) {
            $this->markTestSkipped('cannot produce a real permission denial for this effective uid (root-like); refusing to fake it');
        }

        try {
            (new ProfileRegistry($dir))->load('locked');
            $this->fail('an unreadable pack must refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith("Profile 'locked' could not be read", $e->getMessage());
            $this->assertStringContainsString('Permission denied', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
            $this->assertStringNotContainsString('not valid JSON', $e->getMessage(),
                'the cannot-read refusal stays distinct from the JSON-grammar reasons');
        } finally {
            @chmod($file, 0o644);
        }
    }

    /**
     * Well under the cap the bounded read answers like the old whole-file
     * slurp — and the once-S54/S138 metadata strip keeps shedding
     * `_description` before admission, untouched by this step.
     */
    public function testSmallPackStillLoadsWithTheMetadataStripIntact(): void
    {
        $dir = $this->customPackDir();
        self::assertNotFalse(file_put_contents($dir . '/ok.json', '{"_description": "human note", "min_block_size": 8}'));

        $data = (new ProfileRegistry($dir))->load('ok');
        $this->assertSame(['min_block_size' => 8], $data, 'the document loads and the metadata key is shed');
    }

    /**
     * Every bundled pack still loads through the rerouted leg — the shipped
     * corpus is small, valid JSON objects, and none may trip the shared cap
     * or the new reasons.
     */
    public function testEveryBundledProfileStillLoads(): void
    {
        $registry = ProfileRegistry::bundled();
        $names = $registry->listAvailable();
        $this->assertNotCount(0, $names);
        foreach ($names as $name) {
            $this->assertIsArray($registry->load($name), "bundled profile '$name' loads through the bounded seam");
        }
    }

    /**
     * The missing-file door keeps its own voice (pin so the reroute proves
     * it moved ONLY the decode leg).
     */
    public function testUnknownProfileRefusesWithTheLookedAtPath(): void
    {
        $dir = $this->customPackDir();
        try {
            (new ProfileRegistry($dir))->load('nope');
            $this->fail('an absent pack must refuse');
        } catch (\RuntimeException $e) {
            $this->assertSame("Unknown profile 'nope' (looked at $dir/nope.json)", $e->getMessage());
        }
    }
}
