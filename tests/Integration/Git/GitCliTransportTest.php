<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * once-S16 (php-dup-finder-once-231/232) — the transport SHAPE of the
 * single git venue.
 *
 * The stdin leg used to hard-wire `0 => ['file', '/dev/null', 'r']`:
 * Windows has no '/dev/null' path to open, so EVERY git child died as
 * CODE_NO_LAUNCH there even when git itself was perfectly launchable
 * (once-231). The portable posture is a stdin pipe whose write end is
 * closed before anything reads — the child sees EOF the instant it
 * looks, exactly the semantics /dev/null meant. These pins exercise the
 * pipe+close leg hermetically and belt the retired shapes:
 *  • no `['file', ...]` stdin descriptor anywhere in src/Git (the only
 *    descriptor file-redirect left is the stderr scratch sink, which is
 *    portable and deliberate);
 *  • the timeout kill rides the repo-standard numeric signal, not the
 *    pcntl-only bare `SIGKILL` constant (once-232, folded here while the
 *    transport legs were open; the pcntl-less-host firing pin lands with
 *    roster-S24 — GitCliPcntlFreeTimeoutTest).
 */
final class GitCliTransportTest extends TestCase
{
    /** The empty blob: what `git hash-object --stdin` prints on EOF stdin. */
    private const EMPTY_BLOB_SHA = 'e69de29bb2d1d6434b8b29ae775ad8c2e48c5391';

    private string $tmp = '';

    protected function setUp(): void
    {
        if (!$this->gitAvailable()) {
            $this->markTestSkipped('git binary unavailable');
        }
        $this->tmp = sys_get_temp_dir() . '/phpdup_git_transport_' . uniqid('t', true);
        mkdir($this->tmp, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
    }

    /**
     * The load-bearing behavior pin: a git child that READS stdin must be
     * fed EOF, not an open pipe. `git hash-object --stdin` withholds its
     * answer until stdin closes, so this call only returns code 0 within
     * the deadline when the write end was closed ahead of the read.
     * Mutation cover: leaving the stdin write end open (or reopening the
     * /dev/null leg on a host without it) reddens this pin — the child
     * blocks and GitCli's deadline answers CODE_TIMEOUT instead.
     */
    public function testStdinRidesClosedPipeEofNotAnOpenHandle(): void
    {
        $repo = $this->makeRepo();

        [$stdout, $stderr, $code] = GitCli::run(['git', '-C', $repo, 'hash-object', '--stdin']);

        self::assertNotSame(GitCli::CODE_TIMEOUT, $code,
            'a stdin-blocking child must never reach the deadline: ' . $stderr);
        self::assertSame(0, $code, 'the closed-pipe stdin leg launches and completes');
        self::assertSame(
            self::EMPTY_BLOB_SHA,
            trim($stdout),
            'stdin is at EOF from the child\'s side — git hashed the empty input'
        );
    }

    /**
     * Contract belt (acceptance 2): the only proc_open file-redirect
     * descriptor left in src/Git is GitCli's stderr scratch sink. The
     * retired shape — a `['file', ...]` descriptor bound to stdin — must
     * be gone, and '/dev/null' must not survive inside any transport
     * leg that opens a path.
     */
    public function testNoTransportNamesADevNullStdinLeg(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Git/GitCli.php');

        self::assertStringNotContainsString(
            "0 => ['file'",
            $source,
            'stdin must not ride a file descriptor (the once-231 /dev/null leg)'
        );
        self::assertStringNotContainsString(
            "'/dev/null'",
            $source,
            'no openable /dev/null path literal survives in the transport'
        );
        self::assertStringContainsString(
            "0 => ['pipe', 'r']",
            $source,
            'the portable closed-pipe stdin leg is present'
        );

        // No sibling file in src/Git carries its own descriptor-table
        // transport: the single-helper posture, disk-checked. (Data keys
        // like `$member['file']` are not descriptors; the descriptor
        // shape is always `['file', <path>, <mode>]`.)
        foreach (glob(dirname(__DIR__, 3) . '/src/Git/*.php') ?: [] as $file) {
            if (basename($file) === 'GitCli.php') {
                continue;
            }
            $sibling = (string) file_get_contents($file);
            self::assertStringNotContainsString(
                "['file', ",
                $sibling,
                basename($file) . ' must not spawn children with a private transport'
            );
        }
    }

    /**
     * Fold evidence for once-232 (structural arm; the pcntl-less-host
     * behavioral firing pin is roster-S24's GitCliPcntlFreeTimeoutTest):
     * the timeout kill legs ride the repo-standard numeric signal constant,
     * never the pcntl-only bare `SIGKILL`.
     */
    public function testTimeoutKillLegsUseTheNumericSignal(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Git/GitCli.php');

        self::assertStringNotContainsString(
            'proc_terminate($proc, SIGKILL)',
            $source,
            'the pcntl-only bare constant must not remain on any kill leg'
        );
        self::assertStringContainsString(
            'private const SIGNAL_KILL = 9;',
            $source,
            'the ServeCommand.php:313-315 numeric convention is in place'
        );
        self::assertGreaterThanOrEqual(2, substr_count($source, 'proc_terminate($proc, self::SIGNAL_KILL)'),
            'both timeout kill legs (run + readWithDeadline) reference the numeric constant');
    }

    private function makeRepo(): string
    {
        $dir = $this->tmp . '/repo';
        mkdir($dir, 0o777, true);
        [, , $code] = GitCli::run(['git', '-c', 'init.defaultBranch=main', '-C', $dir, 'init', '-q']);
        self::assertSame(0, $code);
        file_put_contents($dir . '/f.php', "<?php\n// transport fixture\n");
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.name', 'Transport Test']);
        self::assertSame(0, $code);
        [, , $code] = GitCli::run(['git', '-C', $dir, 'config', 'user.email', 'transport@t']);
        self::assertSame(0, $code);
        foreach ([['add', 'f.php'], ['commit', '-m', 'seed']] as $argv) {
            [, , $code] = GitCli::run(array_merge(['git', '-C', $dir], $argv));
            self::assertSame(0, $code, 'commit ' . implode(' ', $argv));
        }
        return realpath($dir);
    }

    private function gitAvailable(): bool
    {
        $proc = proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($proc) === 0;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
