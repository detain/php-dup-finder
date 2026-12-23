<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\InitCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * once-S98 (php-dup-finder-once-123, QA-L5b): the exit-posture belt for
 * `phpdup init`. Before this lane, an init over an existing phpdup.json
 * exited 1 (<error> tag) — the acceptance line "init with nothing to do
 * → 0" pins it as an honest no-op instead, while every genuinely bad
 * state (unknown profile, unwritable target) keeps the loud exit-1 door.
 *
 * The command reads getcwd(), so each drive chdirs into a tracked
 * scratch dir and restores the previous cwd in finally — and the
 * scratch dirs themselves are pruned in tearDown (QA-L3 posture
 * dogfooded, not just preached).
 */
final class InitCommandTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            self::removeTree($dir);
        }
        $this->scratchDirs = [];
        parent::tearDown();
    }

    public function testFreshInitWritesValidJsonAndExitsZero(): void
    {
        $dir = $this->makeScratchDir();
        [$exit, $display] = $this->runInit($dir);

        self::assertSame(0, $exit, 'fresh scaffold must succeed: ' . $display);
        self::assertFileExists($dir . '/phpdup.json');
        self::assertStringContainsString('config written', $display);

        $decoded = json_decode((string) file_get_contents($dir . '/phpdup.json'), true);
        self::assertIsArray($decoded, 'generated config must be valid JSON object');
    }

    public function testExistingConfigWithoutForceIsNothingWrittenNoOpAndExitsZero(): void
    {
        $dir  = $this->makeScratchDir();
        $seed = '{"exclude": ["keep-me-marker"]}';
        file_put_contents($dir . '/phpdup.json', $seed);

        [$exit, $display] = $this->runInit($dir);

        self::assertSame(0, $exit, 'nothing-to-do init is an honest no-op, not a failure');
        self::assertStringContainsString('nothing written', $display);
        self::assertStringNotContainsString('config written', $display);
        // once-056 (E-24): the binding hint rides the write-success leg only.
        self::assertStringNotContainsString('-c phpdup.json', $display);
        self::assertSame($seed, file_get_contents($dir . '/phpdup.json'), 'bytes untouched');
    }

    public function testForceOverwritesTheExistingFileAndExitsZero(): void
    {
        $dir = $this->makeScratchDir();
        file_put_contents($dir . '/phpdup.json', '{"stale": true}');

        [$exit, $display] = $this->runInit($dir, ['--force' => true]);

        self::assertSame(0, $exit, '--force must still succeed: ' . $display);
        self::assertStringContainsString('config written', $display);
        $decoded = json_decode((string) file_get_contents($dir . '/phpdup.json'), true);
        self::assertIsArray($decoded);
        self::assertArrayNotHasKey('stale', $decoded, 'seeded content replaced under --force');
    }

    public function testUnknownProfileStillFailsLoudlyAtExitOne(): void
    {
        $dir = $this->makeScratchDir();
        [$exit, $display] = $this->runInit($dir, ['--profile' => 'nope-not-real']);

        self::assertSame(1, $exit, 'a bad profile is a genuine failure, not the cured no-op');
        self::assertStringContainsString('unknown profile', $display);
        self::assertStringContainsString('generic', $display, 'the door names what is available');
        // once-056 (E-24): the binding hint belongs to the write-success leg
        // only — a refused profile wrote nothing to bind.
        self::assertStringNotContainsString('-c phpdup.json', $display);
    }

    public function testAutoDetectedProfilePrintsRegistryCanonicalCasingAndRoundTrips(): void
    {
        // once-099 (E-24): the old strtoupper made init print 'GENERIC' — the
        // one casing its own admission door (and analyze's --profile) would
        // reject if pasted back. The printed name must be the registry-
        // canonical spelling, and the copy-paste loop must close.
        $dir = $this->makeScratchDir();
        [$exit, $display] = $this->runInit($dir);

        self::assertSame(0, $exit, $display);
        self::assertStringContainsString('auto-detected profile: generic', $display);
        self::assertStringNotContainsString('GENERIC', $display, 'init must not mint a casing the registry rejects');

        self::assertMatchesRegularExpression('/auto-detected profile: (\S+)/', $display);
        $printed = (string) preg_replace('/.*auto-detected profile: (\S+).*/s', '$1', $display);

        $roundTrip = $this->makeScratchDir();
        [$replayExit, $replayDisplay] = $this->runInit($roundTrip, ['--profile' => $printed]);
        self::assertSame(0, $replayExit, 'the name init prints must be the name init admits: ' . $replayDisplay);
    }

    public function testSuccessLegEndsWithTheConfigBindingHint(): void
    {
        // once-056 (E-24): a root phpdup.json is never auto-discovered —
        // settings reach a run only through -c/--config — so the scaffold is
        // inert until the flag carries it. The write-success leg must close
        // with that law, not stop at the write notice.
        $dir = $this->makeScratchDir();
        [$exit, $display] = $this->runInit($dir);

        self::assertSame(0, $exit, $display);
        $lines = array_values(array_filter(
            explode("\n", $display),
            static fn (string $line): bool => trim($line) !== '',
        ));
        self::assertNotEmpty($lines);
        $final = (string) end($lines);
        self::assertStringContainsString('-c phpdup.json', $final, 'the final line names the binding flag');
        self::assertStringContainsString('not auto-discovered', $final, 'the hint states the discovery rule');
    }

    /**
     * shell-S40 (php-dup-finder-shell-041): the exact bytes the pre-S40
     * direct-write path emitted for a fresh generic init (od-captured at the
     * tip before this change). The atomic temp+rename leg must publish these
     * same bytes — no formatting drift is allowed to ride the hygiene fix.
     */
    private const GENERIC_INIT_BYTES = <<<'JSON'
{
    "exclude": [
        "vendor/**",
        "node_modules/**",
        "build/**",
        "dist/**",
        "cache/**",
        "logs/**",
        "**/.phpdup-cache/**"
    ]
}

JSON;

    public function testSymlinkedConfigPathIsRefusedWithLinkAndTargetIntact(): void
    {
        $dir = $this->makeScratchDir();
        $target = $dir . '/precious.json';
        $seed = '{"precious": "bytes"}';
        file_put_contents($target, $seed);
        self::assertTrue(symlink($target, $dir . '/phpdup.json'));

        // --force skips the "already exists" no-op so the drive reaches the
        // write leg — which is exactly where the old code wrote THROUGH the
        // link onto the user's other file.
        [$exit, $display] = $this->runInit($dir, ['--force' => true]);

        self::assertSame(1, $exit, 'a symlinked config path is a refusal, not a write-through');
        self::assertStringContainsString('refusing to write through symlinked config path', $display);
        self::assertStringNotContainsString('config written', $display);
        self::assertTrue(is_link($dir . '/phpdup.json'), 'the refusal leaves the link itself in place');
        self::assertSame($seed, file_get_contents($target), 'the link target survives byte-intact');
    }

    public function testDanglingSymlinkIsRefusedBeforeAnyWrite(): void
    {
        $dir = $this->makeScratchDir();
        $ghost = $dir . '/no-such-target.json';
        self::assertTrue(symlink($ghost, $dir . '/phpdup.json'));

        // No --force needed: is_file() is false on a dangling link, so the
        // old shape reached file_put_contents and CREATED the ghost target.
        [$exit, $display] = $this->runInit($dir);

        self::assertSame(1, $exit, 'the dangling link is refused at the door');
        self::assertStringContainsString('refusing to write through symlinked config path', $display);
        self::assertFalse(file_exists($ghost), 'the refusal never materialises the link target');
        self::assertTrue(is_link($dir . '/phpdup.json'), 'the link itself is left as found');
    }

    public function testAtomicPublishEmitsByteIdenticalJsonAndPreservesCreationMode(): void
    {
        $dir = $this->makeScratchDir();
        [$exit] = $this->runInit($dir);
        self::assertSame(0, $exit);

        $configPath = $dir . '/phpdup.json';
        self::assertSame(
            self::GENERIC_INIT_BYTES,
            file_get_contents($configPath),
            'temp+rename publishes the same bytes the old direct write produced'
        );
        // Fresh creation: rename carries the temp's mode, created in the same
        // directory by the same file_put_contents call — identical to the old
        // direct write (0666 & ~umask).
        self::assertSame(0o666 & ~umask(), fileperms($configPath) & 0o777, 'creation mode preserved');
        self::assertSame(['.', '..', 'phpdup.json'], scandir($dir), 'the success leg leaves zero temp residue');
    }

    public function testForceReplacementPreservesExistingFileMode(): void
    {
        $dir = $this->makeScratchDir();
        $configPath = $dir . '/phpdup.json';
        file_put_contents($configPath, '{"stale": true}');
        chmod($configPath, 0o600);

        [$exit, $display] = $this->runInit($dir, ['--force' => true]);

        self::assertSame(0, $exit, '--force replacement must succeed: ' . $display);
        self::assertSame(self::GENERIC_INIT_BYTES, file_get_contents($configPath), 'content is the fresh scaffold');
        // A direct write onto an existing file never re-modded it; the rename
        // publishes the temp's mode, so the leg must carry the target's over.
        self::assertSame(0o600, fileperms($configPath) & 0o777, 'replacement must not silently widen the user mode');
        self::assertSame(['.', '..', 'phpdup.json'], scandir($dir), 'no temp residue after replacement');
    }

    public function testUnwritableDirectoryLeavesNothingAtFinalPathOrTempResidue(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores directory mode; the read-only seam needs an unprivileged user');
        }
        $dir = $this->makeScratchDir();
        chmod($dir, 0o555);
        try {
            [$exit, $display] = $this->runInit($dir);
        } finally {
            chmod($dir, 0o777); // restore for teardown's removeTree
        }

        self::assertSame(1, $exit, 'a failed publish is a loud failure');
        self::assertStringContainsString('failed to write', $display);
        self::assertStringNotContainsString('config written', $display);
        self::assertFalse(file_exists($dir . '/phpdup.json'), 'no half-written config lands at the final path');
        self::assertSame(['.', '..'], scandir($dir), 'the failed leg leaves zero temp residue');
    }

    public function testRefusedRenameCleansUpItsTempAndLeavesTheFinalPathAlone(): void
    {
        // An empty DIRECTORY at the final path makes the temp write succeed
        // and the publish rename fail (rename(2) answers EISDIR), so this is
        // the window where a leaked @unlink would strand a .tmp.<hex> file.
        $dir = $this->makeScratchDir();
        mkdir($dir . '/phpdup.json');

        [$exit, $display] = $this->runInit($dir);

        self::assertSame(1, $exit, 'a refused rename is a loud failure');
        self::assertStringContainsString('failed to write', $display);
        self::assertStringNotContainsString('config written', $display);
        self::assertSame(['.', '..'], scandir($dir . '/phpdup.json'), 'the directory target is not filled in');
        self::assertSame(
            ['.', '..', 'phpdup.json'],
            scandir($dir),
            'the failed publish unlinks its temp — zero residue beside the target'
        );
    }

    public function testWriteLegIsTempThenRenameOnly(): void
    {
        // Source belt (shell-S38/S35 read idiom): the tmp-as-final mutation
        // stays green to a behavioral eye on a small single write with no
        // concurrent reader, so the one-sink-to-the-final-path law is pinned
        // at source level — the clobber shape cannot return under a future fold.
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/InitCommand.php');
        self::assertIsString($source);

        // (a) No write sink may name the final path; rename is the one dial.
        self::assertStringNotContainsString('file_put_contents($path', $source);
        self::assertStringNotContainsString('fopen($path', $source);

        // (b) The temp shape: same directory as the target, unique hex suffix
        // (the shell-S38 precedent), and the write lands on the temp.
        self::assertStringContainsString(
            "\$tmpPath = \$path . '.tmp.' . bin2hex(random_bytes(8));",
            $source,
            'the temp rides beside its target with a unique name'
        );
        self::assertStringContainsString('file_put_contents($tmpPath', $source);

        // (c) Ordering: the symlink refusal precedes the write leg, and the
        // full-length verification precedes the single publish rename.
        $guardPos = strpos($source, 'if (is_link($path))');
        $verifyPos = strpos($source, '=== strlen($bytes)');
        $renamePos = strpos($source, '@rename($tmpPath, $path)');
        self::assertIsInt($guardPos);
        self::assertIsInt($verifyPos);
        self::assertIsInt($renamePos);
        self::assertLessThan($verifyPos, $guardPos, 'the refusal gates the path before anything opens or writes');
        self::assertLessThan($renamePos, $verifyPos, 'the temp is verified in full before the target is touched');
        self::assertSame(1, substr_count($source, '@rename($tmpPath, $path)'), 'one publish dial onto the final path, exactly');

        // (d) Failure posture: a refused publish cleans its temp up.
        self::assertStringContainsString('@unlink($tmpPath)', $source);
    }

    public function testBracketBearingProfileValueReachesTheTerminalAsLiteralBytes(): void
    {
        // shell-S09 (php-dup-finder-shell-038): the --profile argv value is
        // untrusted bytes; on the decorated formatter channel a markup
        // payload must render as its literal, never as a style instruction.
        // Pre-escape the '</error>' inside the value closed the error block
        // early — Symfony swallowed it, so the literal 'evil</error>name'
        // never appeared in the display (true regression pin). Post-escape
        // the value arrives verbatim and nothing throws.
        $dir     = $this->makeScratchDir();
        $profile = 'evil</error>name';

        [$exit, $display] = $this->runInit($dir, ['--profile' => $profile], ['decorated' => true]);

        self::assertSame(1, $exit, 'an unknown profile still fails loudly');
        self::assertStringContainsString(
            $profile,
            $display,
            'the profile value must reach the terminal as literal bytes',
        );
        self::assertStringContainsString('unknown profile', $display);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $executeOptions
     * @return array{0: int, 1: string}
     */
    private function runInit(string $dir, array $options = [], array $executeOptions = []): array
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new InitCommand());
        $tester = new CommandTester($app->find('init'));

        $previous = getcwd();
        chdir($dir);
        try {
            $exit = $tester->execute($options, $executeOptions);
        } finally {
            if ($previous !== false) {
                chdir($previous);
            }
        }

        return [$exit, $tester->getDisplay()];
    }

    private function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup-init-s98-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o777, true);
        $this->scratchDirs[] = $dir;
        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeTree($path);
            } else {
                @chmod($path, 0o644);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
