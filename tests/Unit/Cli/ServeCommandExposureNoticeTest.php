<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ServeCommand;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S49 (php-dup-finder-once-116): the serve confinement notice keys on
 * an EMPTY --serve-root, not on token presence.
 *
 * Pre-fix, `ServeCommand::tokenlessExposureNotice()` early-exited on ANY
 * non-empty token, so `--bind-public --token X --serve-root ''` — a public
 * bind where every token holder may scan any path the server uid can read —
 * booted in complete silence. The honesty notice exists exactly for that
 * posture: a token authenticates callers; it does not confine them.
 *
 * The pins here cover the full token×root matrix (the shipped sentence for
 * every tokenless arm is asserted BYTE-IDENTICAL, so "non-empty-root
 * behavior unchanged" is locked, not just waved at), plus the execute()
 * call-site through the repo's pre-bind output pattern (occupy a port,
 * force the bind refusal, prove the SECURITY line reached the output
 * BEFORE any route could answer — same shape as
 * tests/Unit/Server/ServeCommandSweepTest.php's tokenless startup pin).
 *
 * once-S50 (php-dup-finder-once-118) widened both tokenless sentences with
 * the enumeration consequence — reach into a tokenless daemon is READ of
 * every retained job id and its full result bytes; the byte pins and
 * testTokenlessArmsStateTheEnumerationConsequence lock that wording.
 */
final class ServeCommandExposureNoticeTest extends TestCase
{
    /** A results dir under the real temp dir created by the run-to-bind pin ('' = nothing to clean). */
    private string $realResultsDir = '';

    protected function tearDown(): void
    {
        if ($this->realResultsDir !== '') {
            foreach (glob($this->realResultsDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->realResultsDir);
            $this->realResultsDir = '';
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // the token×root matrix (pure arms)
    // ------------------------------------------------------------------

    /**
     * The only posture that stays silent: authenticated AND confined.
     * Every other corner of the matrix must print.
     *
     * @return array<string, array{0: ?string, 1: string, 2: bool}>
     */
    public static function exposureMatrix(): array
    {
        return [
            'token + confined root: silent' => ['secret', '/srv/app', false],
            'token + EMPTY root: notices' => ['secret', '', true],
            'empty token + confined root: notices' => ['', '/srv/app', true],
            'empty token + EMPTY root: notices' => ['', '', true],
            'null token + confined root: notices' => [null, '/srv/app', true],
            'null token + EMPTY root: notices' => [null, '', true],
        ];
    }

    #[DataProvider('exposureMatrix')]
    public function testMatrixSilenceFollowsPostureNotTokenPresence(?string $token, string $serveRoot, bool $expectNotice): void
    {
        $notice = ServeCommand::tokenlessExposureNotice($token, $serveRoot);

        if ($expectNotice) {
            self::assertNotSame('', $notice, "token=" . var_export($token, true) . " root='{$serveRoot}' must not boot in silence");

            return;
        }

        self::assertSame('', $notice, 'only an authenticated AND confined bind may stay silent');
    }

    /**
     * The fixed arm: a tokened bind with an empty --serve-root speaks up,
     * names the missing confinement, and never lies about a missing token.
     */
    public function testTokenedEmptyRootPrintsTheConfinementNotice(): void
    {
        $notice = ServeCommand::tokenlessExposureNotice('secret', '');

        self::assertStringContainsString('SECURITY', $notice);
        self::assertStringContainsString('serving with --token but an empty --serve-root', $notice);
        self::assertStringContainsString('authenticates callers, it does not limit what they scan', $notice);
        self::assertStringContainsString(
            'scans are NOT confined (--serve-root is empty: any path this uid can read is scannable)',
            $notice,
            'the shared disclaim clause is the same one the tokenless empty-root arm uses'
        );
        self::assertStringContainsString('Pass a non-empty --serve-root', $notice);
        self::assertStringContainsString('docs/SERVER.md', $notice);
        // Truthfulness: a token IS set, so the tokenless headline must not
        // be reused verbatim — the notice names the posture it warns about.
        self::assertStringNotContainsString('serving without --token', $notice);
        self::assertStringNotContainsString('confined to serve root', $notice);
    }

    /**
     * The shipped tokenless sentences pinned byte-identical (docs/SERVER.md
     * quotes the first one verbatim). once-S50 widened both arms with the
     * enumeration consequence (once-118): reach into a tokenless daemon is
     * read of every retained job and its full result bytes.
     */
    public function testTokenlessConfinedArmIsByteIdentical(): void
    {
        self::assertSame(
            'SECURITY: serving without --token — every user on this machine can reach this '
            . 'server unauthenticated (loopback confines the network, not the other users), '
            . 'and reach is read: GET /api/jobs enumerates every retained job id, and each '
            . 'listed id opens GET /api/jobs/{id}/result — the full result bytes this uid '
            . 'produced. scans are confined to serve root /srv/app. Pass --token to require '
            . 'a bearer header on every route, or run behind a proxy that authenticates. '
            . 'See docs/SERVER.md, "Security".',
            ServeCommand::tokenlessExposureNotice(null, '/srv/app'),
            'an empty token string is "no token" exactly like null (validateConfig treats it so)'
        );

        self::assertSame(
            ServeCommand::tokenlessExposureNotice(null, '/srv/app'),
            ServeCommand::tokenlessExposureNotice('', '/srv/app')
        );
    }

    /**
     * Tokenless + empty root keeps its disclaim wording plus the same
     * once-S50 consequence clause, byte-identical.
     */
    public function testTokenlessEmptyRootArmIsByteIdentical(): void
    {
        self::assertSame(
            'SECURITY: serving without --token — every user on this machine can reach this '
            . 'server unauthenticated (loopback confines the network, not the other users), '
            . 'and reach is read: GET /api/jobs enumerates every retained job id, and each '
            . 'listed id opens GET /api/jobs/{id}/result — the full result bytes this uid '
            . 'produced. scans are NOT confined (--serve-root is empty: any path this uid '
            . 'can read is scannable). Pass --token to require a bearer header on every '
            . 'route, or run behind a proxy that authenticates. See docs/SERVER.md, "Security".',
            ServeCommand::tokenlessExposureNotice(null, '')
        );
    }

    /**
     * The honesty acceptance criterion, asserted as content rather than
     * through the byte pins alone (once-S50, once-118): BOTH tokenless arms
     * must state the consequence — the list leg returns every job id, and
     * list + result together turn reach into read.
     */
    public function testTokenlessArmsStateTheEnumerationConsequence(): void
    {
        foreach (['/srv/app', ''] as $root) {
            $notice = ServeCommand::tokenlessExposureNotice(null, $root);
            self::assertStringContainsString('reach is read', $notice);
            self::assertStringContainsString('GET /api/jobs enumerates every retained job id', $notice);
            self::assertStringContainsString('GET /api/jobs/{id}/result', $notice);
        }
    }

    /**
     * A confined bind with a real token stays silent through the SAME arms
     * the pre-fix code used — proof the early-exit moved to posture, it did
     * not just disappear.
     */
    public function testTokenedConfinedArms(): void
    {
        self::assertSame('', ServeCommand::tokenlessExposureNotice('secret', '/srv/app'));
        self::assertSame('', ServeCommand::tokenlessExposureNotice('x', '/'));
    }

    // ------------------------------------------------------------------
    // the execute() call-site: --bind-public --token X --serve-root ''
    // must actually speak before any bind (the finding's literal posture)
    // ------------------------------------------------------------------

    /**
     * Pre-bind output pin: occupy a port so the run is forced to refuse at
     * the bind leg, then prove the SECURITY confinement line reached the
     * output BEFORE the refusal — i.e. before any route could answer. The
     * phar-posture seam (shell-S35) keeps every startup leg synchronous
     * without ever forking a worker child out of the test run.
     */
    public function testTokenedPublicEmptyRootStartupNoticeRidesExecuteBeforeTheBindRefusal(): void
    {
        $errno = 0;
        $errstr = '';
        // Port 0: the kernel picks a free one — no fixed-port collision
        // with sibling lanes, no reservation race to lose.
        $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($listener === false) {
            self::markTestSkipped("cannot occupy a local port to force the bind refusal: {$errstr}");
        }
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(0, $port, 'the occupied listener must report its port');

        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        $command->pharRunningOverride = '/tmp/anywhere/phpdup.phar';

        $output = new BufferedOutput();
        $exit = $command->run(
            new ArrayInput([
                '--bind-public' => true,
                '--host' => '127.0.0.1',
                '--port' => (string) $port,
                '--token' => 'X',
                '--serve-root' => '',
            ]),
            $output
        );
        fclose($listener);
        // execute()'s prepare leg created the real pid-named results dir;
        // tearDown unlinks its contents and removes the directory itself.
        $this->realResultsDir = ServeCommand::resultDirPath();

        $text = $output->fetch();
        self::assertSame(1, $exit, 'an occupied port must refuse startup at the bind leg');
        self::assertStringContainsString(
            'SECURITY: serving with --token but an empty --serve-root',
            $text,
            'execute() must print the confinement notice through its startup call site — pre-fix this run was silent (once-116)'
        );
        self::assertStringContainsString('scans are NOT confined', $text);
        self::assertStringContainsString('phpdup: bind failed', $text, 'the refusal itself must be reported');
        self::assertStringNotContainsString('listening on', $text, 'a refused startup must never claim a listener');
    }

    /**
     * Counterpart: the tokenless startup line is untouched by the fix
     * (same call site, same sentence) — guards against the new arm having
     * replaced the old one.
     */
    public function testTokenlessStartupNoticeStillRidesExecute(): void
    {
        $errno = 0;
        $errstr = '';
        $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($listener === false) {
            self::markTestSkipped("cannot occupy a local port to force the bind refusal: {$errstr}");
        }
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        $command->pharRunningOverride = '/tmp/anywhere/phpdup.phar';

        $output = new BufferedOutput();
        $exit = $command->run(
            new ArrayInput(['--host' => '127.0.0.1', '--port' => (string) $port]),
            $output
        );
        fclose($listener);
        $this->realResultsDir = ServeCommand::resultDirPath();

        $text = $output->fetch();
        self::assertSame(1, $exit);
        self::assertStringContainsString('SECURITY: serving without --token', $text);
        self::assertStringNotContainsString('serving with --token but an empty', $text);
    }
}
