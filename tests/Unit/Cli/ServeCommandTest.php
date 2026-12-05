<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ServeCommand;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application;
use Phpdup\Server\JobQueue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

final class ServeCommandTest extends TestCase
{
    public function testIsLoopbackDetectsLoopbackAddresses(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('isLoopback');

        $this->assertTrue($method->invoke($command, '127.0.0.1'));
        $this->assertTrue($method->invoke($command, 'localhost'));
        $this->assertTrue($method->invoke($command, '::1'));
        $this->assertFalse($method->invoke($command, '0.0.0.0'));
        $this->assertFalse($method->invoke($command, '192.168.1.1'));
        $this->assertFalse($method->invoke($command, '::'));
    }

    public function testIsLoopbackRejectsNonLoopbackIpv4(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('isLoopback');

        $this->assertFalse($method->invoke($command, '10.0.0.1'));
        $this->assertFalse($method->invoke($command, '172.16.0.1'));
        $this->assertFalse($method->invoke($command, '8.8.8.8'));
    }

    public function testExtractHeadersSeparatesKeyFromValue(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('extractHeaders');

        $raw = "GET /healthz HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer secret\r\nContent-Type: application/json\r\n\r\n";
        $headers = $method->invoke($command, $raw);

        $this->assertSame('localhost', $headers['host']);
        $this->assertSame('Bearer secret', $headers['authorization']);
        $this->assertSame('application/json', $headers['content-type']);
    }

    public function testExtractHeadersHandlesMissingColon(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('extractHeaders');

        $raw = "GET /healthz HTTP/1.1\r\nInvalidHeaderNoColon\r\nHost: localhost\r\n\r\n";
        $headers = $method->invoke($command, $raw);

        $this->assertArrayNotHasKey('invalidheadernocolon', $headers);
        $this->assertSame('localhost', $headers['host']);
    }

    public function testExtractHeadersIsCaseInsensitive(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('extractHeaders');

        $raw = "GET /healthz HTTP/1.1\r\nHost: localhost\r\nX-Custom-Header: value\r\n\r\n";
        $headers = $method->invoke($command, $raw);

        $this->assertArrayHasKey('host', $headers);
        $this->assertArrayHasKey('x-custom-header', $headers);
        $this->assertSame('value', $headers['x-custom-header']);
    }

    public function testExtractHeadersHandlesEmptyValue(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('extractHeaders');

        $raw = "GET /healthz HTTP/1.1\r\nHost: localhost\r\nX-Empty: \r\n\r\n";
        $headers = $method->invoke($command, $raw);

        $this->assertArrayHasKey('x-empty', $headers);
        $this->assertSame('', $headers['x-empty']);
    }

    public function testIsAllowedRouteValidatesRouteAllowList(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('isAllowedRoute');

        $this->assertTrue($method->invoke($command, 'GET', '/healthz'));
        $this->assertTrue($method->invoke($command, 'POST', '/analyze'));
        $this->assertTrue($method->invoke($command, 'POST', '/jobs'));
        $this->assertTrue($method->invoke($command, 'GET', '/jobs/abc123'));
        $this->assertTrue($method->invoke($command, 'GET', '/jobs/0'));
        $this->assertFalse($method->invoke($command, 'GET', '/'));
        $this->assertFalse($method->invoke($command, 'DELETE', '/analyze'));
        $this->assertFalse($method->invoke($command, 'POST', '/analyze/extra'));
        $this->assertFalse($method->invoke($command, 'GET', '/jobs'));
        $this->assertFalse($method->invoke($command, 'POST', '/jobs/123'));
    }

    public function testIsAllowedRouteWithJobIdVariations(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('isAllowedRoute');

        $this->assertTrue($method->invoke($command, 'GET', '/jobs/abc123def456'));
        $this->assertTrue($method->invoke($command, 'GET', '/jobs/abc'));
        $this->assertFalse($method->invoke($command, 'GET', '/jobs/ABC123'));
        $this->assertFalse($method->invoke($command, 'GET', '/jobs/abc123extra'));
    }

    public function testIsAllowedRouteRejectsUnlistedMethods(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('isAllowedRoute');

        $this->assertFalse($method->invoke($command, 'PUT', '/analyze'));
        $this->assertFalse($method->invoke($command, 'PATCH', '/analyze'));
        $this->assertFalse($method->invoke($command, 'DELETE', '/jobs'));
        $this->assertFalse($method->invoke($command, 'OPTIONS', '/healthz'));
        $this->assertFalse($method->invoke($command, 'HEAD', '/healthz'));
    }

    public function testIsAllowedRouteArmsMcpOnlyWhenTheFlagIsSet(): void
    {
        $command = new ServeCommand();

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('isAllowedRoute');

        // Unarmed (the historic posture): /mcp is not on the allow-list.
        $this->assertFalse($method->invoke($command, 'POST', '/mcp'));

        $property = $reflection->getProperty('mcpRouteAllowed');
        $property->setValue($command, true);

        // Armed: exactly one extra pair; everything else unchanged.
        $this->assertTrue($method->invoke($command, 'POST', '/mcp'));
        $this->assertTrue($method->invoke($command, 'GET', '/healthz'));
        $this->assertFalse($method->invoke($command, 'DELETE', '/mcp'));
        $this->assertFalse($method->invoke($command, 'POST', '/mcp/extra'));
    }

    public function testBindPublicSecurityCheckRequiresToken(): void
    {
        $command = new ServeCommand();

        $error = $command->validateConfig(
            bindPublic: true,
            token: null,
            host: '0.0.0.0',
        );

        $this->assertNotNull($error);
        $this->assertStringContainsString('--bind-public', $error);
        $this->assertStringContainsString('--token', $error);
    }

    public function testNonLoopbackBindWithoutFlagIsRejected(): void
    {
        $command = new ServeCommand();

        $error = $command->validateConfig(
            bindPublic: false,
            token: null,
            host: '192.168.1.100',
        );

        $this->assertNotNull($error);
        $this->assertStringContainsString('--bind-public', $error);
    }

    public function testPublicBindWithTokenPassesFirstSecurityCheck(): void
    {
        $command = new ServeCommand();

        $error = $command->validateConfig(
            bindPublic: true,
            token: 'secret-token',
            host: '0.0.0.0',
        );

        $this->assertNull($error, 'bind-public with a valid token must pass validation');
    }

    // ------------------------------------------------------------------
    // shell-S01: worker spawn carries the serve root as a third argv token
    // ------------------------------------------------------------------

    public function testWorkerCommandPassesServeRootAsEscapedThirdToken(): void
    {
        $command = new ServeCommand();
        $method = new \ReflectionMethod($command, 'workerCommand');

        $cmd = $method->invoke(
            $command,
            '/bin/worker bin',
            '/tmp/my sock.sock',
            '/tmp/results dir',
            '/tmp/serve root'
        );

        $this->assertSame(
            escapeshellarg('/bin/worker bin') . ' '
            . escapeshellarg('/tmp/my sock.sock') . ' '
            . escapeshellarg('/tmp/results dir') . ' '
            . escapeshellarg('/tmp/serve root'),
            $cmd
        );
    }

    public function testWorkerCommandOmitsEmptyServeRoot(): void
    {
        $command = new ServeCommand();
        $method = new \ReflectionMethod($command, 'workerCommand');

        $cmd = $method->invoke($command, '/bin/worker', '/tmp/w.sock', '/tmp/results', '');

        $this->assertSame(
            escapeshellarg('/bin/worker') . ' '
            . escapeshellarg('/tmp/w.sock') . ' '
            . escapeshellarg('/tmp/results'),
            $cmd
        );
    }

    // ------------------------------------------------------------------
    // shell-002: crash-proof request handling — a throwing application
    // fails one request with a well-formed 500 instead of killing the daemon
    // ------------------------------------------------------------------

    public function testRespondConvertsApplicationThrowIntoContained500(): void
    {
        $command = new ServeCommand();
        $method = new \ReflectionMethod($command, 'respond');

        $response = $method->invoke($command, static function (): array {
            throw new \RuntimeException('boom');
        });

        $this->assertSame(500, $response['status']);
        $this->assertSame('application/json', $response['headers']['Content-Type']);
        $decoded = json_decode($response['body'], true);
        $this->assertIsArray($decoded);
        $this->assertStringContainsString('boom', $decoded['error']);
    }

    public function testRespondPassesHealthyHandlerResponseThrough(): void
    {
        $command = new ServeCommand();
        $method = new \ReflectionMethod($command, 'respond');

        $ok = ['status' => 200, 'headers' => ['Content-Type' => 'text/plain'], 'body' => 'ok'];

        $this->assertSame(
            $ok,
            $method->invoke($command, static fn(): array => $ok)
        );
    }

    // ------------------------------------------------------------------
    // shell-001 over the raw transport: a poisoned /analyze body gets a
    // 400 response (never a crash) and the same Application keeps serving.
    // ------------------------------------------------------------------

    public function testHandleClientAnswers400ForNonStringPathsAndStaysAlive(): void
    {
        $app = new Application(new JobQueue(), sys_get_temp_dir(), null);
        $method = new \ReflectionMethod(ServeCommand::class, 'handleClient');

        // Poisoned request → 400 (was: TypeError → exit 255). The request is
        // written on $client and consumed by handleClient on $peer; the
        // response flows back the other way.
        [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($client);
        self::assertNotFalse($peer);

        $body = '{"paths":[123]}';
        $request = "POST /analyze HTTP/1.1\r\nHost: x\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        self::assertNotFalse(@fwrite($client, $request));

        $method->invoke(new ServeCommand(), $peer, $app);
        fclose($peer);

        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);
        $this->assertStringStartsWith('HTTP/1.1 400', $raw);
        $this->assertStringContainsString('paths must contain only strings', $raw);

        // Daemon survived: a second request on the same Application serves.
        [$client2, $peer2] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($client2);
        self::assertNotFalse($peer2);

        self::assertNotFalse(@fwrite($client2, "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n"));
        $method->invoke(new ServeCommand(), $peer2, $app);
        fclose($peer2);

        $raw2 = stream_get_contents($client2);
        fclose($client2);
        $this->assertIsString($raw2);
        $this->assertStringStartsWith('HTTP/1.1 200', $raw2);
        $this->assertStringEndsWith('ok', $raw2);
    }

    /**
     * shell-032: the serve cache + sync-worker policy move from hard-coded to
     * operator flags. --serve-cache defaults OFF (the historic re-parse-fresh
     * posture); --serve-workers defaults to 1 (serial) so a many-core box no
     * longer forks detectCpuCount() children per request.
     */
    public function testServeCacheAndServeWorkersOptionsAreConfigured(): void
    {
        $definition = (new ServeCommand())->getDefinition();

        $cache = $definition->getOption('serve-cache');
        $this->assertFalse($cache->isValueRequired(), '--serve-cache is a flag');
        $this->assertFalse($cache->getDefault(), '--serve-cache defaults off (current behaviour)');

        $workers = $definition->getOption('serve-workers');
        $this->assertTrue($workers->isValueRequired());
        $this->assertSame('1', (string) $workers->getDefault(), 'serial by default');
    }

    /**
     * shell-032 (Fix-round-1, LOW-2): a non-numeric --serve-workers must be
     * refused by the startup gate, not cast to 0 = auto. `(int)'banana'` and
     * `(int)'-1'` both meant "auto" — the per-request fork storm the serial
     * default exists to prevent, chosen by a typo. validateConfig() is the
     * pre-bind gate, so the refusal lands before any socket or worker spawn.
     */
    public function testValidateConfigRejectsNonNumericServeWorkers(): void
    {
        $command = new ServeCommand();

        foreach (['banana', '-1', '2.5', '+3', '', '0x4'] as $raw) {
            $error = $command->validateConfig(
                bindPublic: false,
                token: null,
                host: '127.0.0.1',
                serveWorkers: $raw,
            );
            $this->assertNotNull($error, "--serve-workers '{$raw}' must not silently mean auto");
            $this->assertStringContainsString('--serve-workers', $error, "refusal must name the flag for '{$raw}'");
        }

        // A legitimate value still passes the gate unchanged (and 0 = explicit
        // auto opt-up stays admitted — this is validation, not policy).
        $this->assertNull($command->validateConfig(
            bindPublic: false,
            token: null,
            host: '127.0.0.1',
            serveWorkers: '4',
        ));
        $this->assertNull($command->validateConfig(
            bindPublic: false,
            token: null,
            host: '127.0.0.1',
            serveWorkers: '0',
        ));
    }

    /**
     * The refusal is an exit-1 startup posture with a readable message — the
     * serve never begins, so nothing binds and no worker spawns. (The
     * validation-before-bind ordering is the same one the bind-public
     * rejection pins above hold: run() returns 1 before the socket.)
     */
    public function testServeExitsOneBeforeBindOnNonNumericServeWorkers(): void
    {
        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));

        $input = new ArrayInput([
            '--host' => '127.0.0.1',
            '--port' => '18998',
            '--serve-workers' => 'banana',
        ]);
        $output = new BufferedOutput();

        $this->assertSame(1, $command->run($input, $output), 'a typo must refuse startup, not mean auto');
        $this->assertStringContainsString('--serve-workers', $output->fetch());

        // Socket-proven "before serve starts": if the gate ever regresses to
        // bind-then-complain (or accept-loop forever), this connect flips the
        // test red instead of hanging the suite — no listener was ever
        // opened on the port we passed to the refused command.
        $errno = 0;
        $errstr = '';
        $probe = @stream_socket_client('tcp://127.0.0.1:18998', $errno, $errstr, 2.0);
        if ($probe !== false) {
            fclose($probe);
            $this->fail('a refused serve must never open the listener');
        }
        $this->assertStringContainsStringIgnoringCase('refused', $errstr);
    }

    // ------------------------------------------------------------------
    // shell-035: --port raw-string admission (gate mirrors the --serve-
    // workers posture above; the OLD-era 52a126e subject-stole of the
    // step token for the phar/shell-045 row is disclosed in the commit
    // body and reviews/exec/shell-S35.impl.md — these tests are the
    // finding's)
    // ------------------------------------------------------------------

    /**
     * shell-035: a non-numeric or out-of-range --port must be refused by
     * the startup gate, not blind-cast. `(int)'banana'`, `(int)'-1'` and
     * a plain `(int)'0'` all meant port 0 — an ephemeral bind on a
     * kernel-chosen address; '65536'/'70000' died at the socket under a
     * generic bind error that never named the typo. validateConfig() is
     * the pre-bind gate, and every refusal echoes the typed value (same
     * grammar family as --serve-workers, same exit-1 posture).
     */
    public function testValidateConfigRejectsBadPortAndEchoesTheValue(): void
    {
        $command = new ServeCommand();

        foreach (['banana', '-1', '0', '12abc', '2.5', '+3', '', '0x4', '65536', '70000'] as $raw) {
            $error = $command->validateConfig(
                bindPublic: false,
                token: null,
                host: '127.0.0.1',
                port: $raw,
            );
            $this->assertNotNull($error, "--port '{$raw}' must not silently bind an ephemeral port");
            $this->assertStringContainsString('--port', $error, "refusal must name the flag for '{$raw}'");
            $this->assertStringContainsString(
                "(got '{$raw}'",
                $error,
                "refusal must echo the typed value for '{$raw}'"
            );
        }
    }

    /**
     * The admission is digits-only-and-in-range, nothing stricter: the
     * workers leg's treatment is the family law, so leading zeros stay
     * digits ('012' names 12) and the TCP boundaries themselves (1,
     * 65535) pass. A valid port still has to clear the bind — this is
     * validation, not an availability check.
     */
    public function testValidateConfigAcceptsInRangePorts(): void
    {
        $command = new ServeCommand();

        foreach (['1', '1024', '8080', '65535', '012'] as $raw) {
            $this->assertNull($command->validateConfig(
                bindPublic: false,
                token: null,
                host: '127.0.0.1',
                port: $raw,
            ), "--port '{$raw}' is a legitimate bind request and must pass the gate");
        }
    }

    /**
     * Structural belt (pattern: testSignalWiringRidesTheRealCallSites).
     * The blind cast is restored WHOLESALE — gate out of validateConfig,
     * `(int)$input->getOption('port')` back at the read — the raw-string
     * matrix above reddens on the gate half; this closes the cast half
     * deterministically, with zero socket and zero hang risk: execute()
     * reads the option as a string, rides the pre-bind gate with it, and
     * only the validated raw value may reach an `(int)`. Declared BEFORE
     * the run-level posture test on purpose: PHP's socket layer masks
     * the port into a uint16 (probe: -1 BINDS 65535, 65536 binds an
     * ephemeral, 0 binds an ephemeral), so a gate-restore probe parks on
     * that accept loop once it reaches run() — the socket-free reds here
     * and in the matrix are the mutation's recorded verdict, and they
     * land in the output before any such park.
     */
    public function testPortAdmissionSitsBeforeTheOnlyPortCast(): void
    {
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );

        // (1) inside execute(): raw string read, no blind cast at the
        // option site, and the cast that DOES exist rides only $portRaw.
        $execStart = strpos($src, 'protected function execute(InputInterface');
        $loopStart = strpos($src, 'while (is_resource($server))');
        $this->assertIsInt($execStart, 'execute() must exist');
        $this->assertIsInt($loopStart, 'the accept loop must exist');
        $upToLoop = substr($src, $execStart, $loopStart - $execStart);
        $this->assertStringNotContainsString(
            "(int)\$input->getOption('port')",
            $upToLoop,
            'the blind (int) cast at the option read is the shell-035 bug'
        );
        $this->assertStringContainsString(
            "(string)\$input->getOption('port')",
            $upToLoop,
            'execute() must read --port as the raw string'
        );
        $this->assertStringNotContainsString(
            '(int)$input->getOption(',
            substr($upToLoop, (int)strpos($upToLoop, '$port = (int)$portRaw;')),
            'nothing may cast an option read after the gate — the only post-gate port cast rides $portRaw'
        );

        // (2) the raw value rides the gate call, and the gate call sits
        // BEFORE the post-gate cast in the execute() body.
        $gateCall = strpos($upToLoop, '$this->validateConfig($bindPublic, $token, $host, $serveWorkersRaw, $trustedProxyRaw, $portRaw)');
        $cast = strpos($upToLoop, '$port = (int)$portRaw;');
        $this->assertIsInt($gateCall, 'execute() must pass the raw port to validateConfig()');
        $this->assertIsInt($cast, 'the in-range cast of the raw port must exist after the gate');
        $this->assertLessThan($cast, $gateCall, 'the admission gate must run before any port cast');

        // (3) the gate itself: ctype_digit + BOTH range arms inside
        // validateConfig()'s body — the digits-only leniency of the
        // workers leg plus an explicit 1..65535 screen (0 refused).
        $gateStart = strpos($src, 'public function validateConfig(');
        $this->assertIsInt($gateStart);
        $gateBody = substr($src, $gateStart, (int)strpos($src, "\n    }", $gateStart) - $gateStart);
        $this->assertMatchesRegularExpression('/ctype_digit\(\$port\)/', $gateBody);
        $this->assertMatchesRegularExpression('/\(int\)\$port < 1/', $gateBody);
        $this->assertMatchesRegularExpression('/\(int\)\$port > 65535/', $gateBody);
    }

    /**
     * Exit-1 startup posture for the typed --port: the refusal names the
     * flag and echoes the typed value BEFORE the bind leg (the operator
     * never reads a socket error for a typo). The cases are the plan's
     * matrix that casts destructively — 'banana'/'-1'/'0' all meant
     * ephemeral, '65536' dies at the socket — every one refused in
     * digits-and-range at the gate. Mutation reading is deliberately NOT
     * carried here (the uint16 masking probe above: a gate-restore parks
     * in an ephemeral accept loop); the socket-free matrix + belt carry
     * it, declared ahead of this test. The full walk of a VALID port
     * through execute() to the bind leg stays pinned by Server/
     * ServeCommandSweepTest's occupied-port test — no unit here ever
     * leaves a listener open or binds for real.
     */
    public function testServeExitsOneNamingThePortBeforeTheBindLeg(): void
    {
        foreach (['banana', '-1', '0', '65536'] as $raw) {
            $command = new ServeCommand();
            $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));

            $output = new BufferedOutput();
            $this->assertSame(
                1,
                $command->run(new ArrayInput(['--host' => '127.0.0.1', '--port' => $raw]), $output),
                "--port '{$raw}' must refuse startup with exit 1"
            );
            $text = $output->fetch();
            $this->assertStringContainsString('--port must be an integer in 1..65535', $text);
            $this->assertStringContainsString("(got '{$raw}'", $text, "startup must echo the typed value for '{$raw}'");
            $this->assertStringNotContainsString('bind failed', $text, "the gate must fire before the bind for '{$raw}'");
            $this->assertStringNotContainsString('listening on', $text, 'a refused startup must never claim a listener');
        }
    }

    // ------------------------------------------------------------------
    // shell-S35: the phar build is sync-only — a Unix spawn can never exec
    // the worker from inside the artifact (shell: rc 127 on a phar://
    // program path; php: refuses to open a phar:// main script), so the
    // posture is announced up front instead of surfacing as a socket timeout
    // ------------------------------------------------------------------

    public function testPharPostureWarnsAndRefusesWorkerSpawn(): void
    {
        $command = new ServeCommand();
        $command->pharRunningOverride = '/tmp/anywhere/phpdup.phar';
        $output = new BufferedOutput();

        $method = new \ReflectionMethod($command, 'spawnWorker');

        // null pid means execute() falls through to the sync-mode
        // Application; the spawn never reaches the socket wait, the
        // results-dir leg, or proc_open at all.
        $this->assertNull($method->invoke($command, $output, sys_get_temp_dir()));

        $printed = $output->fetch();
        $this->assertStringContainsString('phar build', $printed);
        $this->assertStringContainsString('cannot be spawned', $printed);
        $this->assertStringContainsString('running in sync mode', $printed);
    }

    public function testCheckoutPostureStillReachesTheWorkerBinaryLegs(): void
    {
        $command = new ServeCommand();
        // '' pins the checkout posture verbatim: the phar branch must stay
        // invisible when the daemon runs from the tree.
        $command->pharRunningOverride = '';
        $output = new BufferedOutput();

        $method = new \ReflectionMethod($command, 'spawnWorker');

        // Called directly without a prepared results dir, the documented
        // checkout leg answers with ITS notice — proving control passed the
        // phar short-circuit and the worker-binary existence check (real
        // bin/phpdup-worker on this checkout) untouched.
        $this->assertNull($method->invoke($command, $output, sys_get_temp_dir()));

        $printed = $output->fetch();
        $this->assertStringNotContainsString('phar', $printed);
        $this->assertStringContainsString('result dir not prepared', $printed);
    }
    // ═══════════════════════════════════════════════════════════════════
    // once-S98 (php-dup-finder-once-123, TEST-011): merged verbatim from
    // tests/Unit/Server/ServeCommandTest.php — both files targeted
    // Phpdup\Cli\ServeCommand (one per facet; src/Server/ServeCommand.php
    // never existed). Console Application call sites ride the
    // ConsoleApplication alias above.
    // ═══════════════════════════════════════════════════════════════════
    public function testBindPublicWithoutTokenIsRejected(): void
    {
        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));

        $input = new ArrayInput([
            '--host' => '0.0.0.0',
            '--port' => '8080',
            '--bind-public' => true,
            // no --token
        ]);

        $output = new NullOutput();
        $exitCode = $command->run($input, $output);

        $this->assertSame(1, $exitCode);
    }

    public function testNonLoopbackWithoutBindPublicIsRejected(): void
    {
        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));

        $input = new ArrayInput([
            '--host' => '0.0.0.0',
            '--port' => '18082',
            // no --bind-public
        ]);

        $output = new NullOutput();
        $exitCode = $command->run($input, $output);

        $this->assertSame(1, $exitCode);
    }

    /**
     * Verify that --serve-root and --token options are properly configured.
     */
    public function testServeRootOptionIsConfigured(): void
    {
        $command = new ServeCommand();
        $definition = $command->getDefinition();

        $serveRootOption = $definition->getOption('serve-root');
        $this->assertNotNull($serveRootOption);
        $this->assertTrue($serveRootOption->isValueRequired());
        $this->assertSame(getcwd() ?: '.', $serveRootOption->getDefault());
    }

    /**
     * Verify that --token option is properly configured.
     */
    public function testTokenOptionIsConfigured(): void
    {
        $command = new ServeCommand();
        $definition = $command->getDefinition();

        $tokenOption = $definition->getOption('token');
        $this->assertNotNull($tokenOption);
        $this->assertTrue($tokenOption->isValueRequired());
        $this->assertNull($tokenOption->getDefault());
    }

    /**
     * Verify that --bind-public option description mentions token requirement.
     */
    public function testBindPublicOptionDescriptionMentionsToken(): void
    {
        $command = new ServeCommand();
        $definition = $command->getDefinition();

        $bindPublicOption = $definition->getOption('bind-public');
        $this->assertNotNull($bindPublicOption);
        $this->assertStringContainsString('token', $bindPublicOption->getDescription());
    }

    // ------------------------------------------------------------------
    // shell-S02 (shell-021): the results dir is private from birth —
    // created 0700, foreign-owned leftovers refuse startup (exit 1),
    // and the shutdown handler sweeps it so results never outlive serve.
    // ------------------------------------------------------------------

    /** Path of a results dir prepared by the running test, or '' (cleanup). */
    private string $s02ResultsDir = '';

    protected function tearDown(): void
    {
        if ($this->s02ResultsDir !== '' && is_dir($this->s02ResultsDir)) {
            foreach (glob($this->s02ResultsDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->s02ResultsDir);
        }
        $this->s02ResultsDir = '';
        parent::tearDown();
    }

    public function testPrepareResultsDirCreatesPrivate0700Directory(): void
    {
        $command = new ServeCommand();

        $dir = $command->prepareResultsDir();

        $this->assertNotNull($dir);
        $this->s02ResultsDir = $dir;
        $this->assertSame(ServeCommand::resultDirPath(), $dir);
        clearstatcache(true, $dir);
        $this->assertSame('700', substr(sprintf('%o', (int)fileperms($dir)), -3));
        $this->assertSame('', $command->resultsDirRefusal());
    }

    public function testPrepareResultsDirTightensOwnedWorldReadableLeftover(): void
    {
        // An older release created the dir 0755; a leftover of our own must
        // be adopted AND hardened, not refused (the pid-derived path is ours).
        $dir = ServeCommand::resultDirPath();
        if (!is_dir($dir)) {
            mkdir($dir, 0755);
        }
        chmod($dir, 0755);
        $this->s02ResultsDir = $dir;

        $command = new ServeCommand();
        $prepared = $command->prepareResultsDir();

        $this->assertSame($dir, $prepared);
        clearstatcache(true, $dir);
        $this->assertSame('700', substr(sprintf('%o', (int)fileperms($dir)), -3));
    }

    public function testPrepareResultsDirRefusesForeignOwnedDirectory(): void
    {
        // The seam below feeds only the OWNER uid — the real comparison and
        // its refusal message (the load-bearing arm) run unseamed. The dir
        // starts genuinely ours, so a plain prepare must accept it first;
        // then a probe claiming uid 4242 (unit tests cannot chown without
        // root) forces the very same path through the foreign branch.
        $command = new ServeCommand();
        $created = $command->prepareResultsDir();
        $this->assertNotNull($created);
        $this->s02ResultsDir = $created;

        // Left world-readable, the exact state an adoption would "fix":
        // a refusal must leave it byte-for-byte untouched.
        chmod($created, 0755);
        clearstatcache(true, $created);

        $foreign = new ServeCommand();
        $foreign->ownerProbe = static fn (string $dir): int => 4242;

        $this->assertNull($foreign->prepareResultsDir());
        $this->assertStringContainsString('owned by uid 4242', $foreign->resultsDirRefusal());
        // Refusal must not delete or re-permission the foreign tree.
        $this->assertDirectoryExists($created);
        clearstatcache(true, $created);
        $this->assertSame('755', substr(sprintf('%o', (int)fileperms($created)), -3));
    }

    public function testPrepareResultsDirFailClosedOnUnstatableOwner(): void
    {
        // The other half of the unseamed check: an owner that cannot be
        // stat'ed counts as foreign — startup refuses instead of adopting
        // blindly (real-world example: a stale NFS mount dying mid-stat).
        $command = new ServeCommand();
        $created = $command->prepareResultsDir();
        $this->assertNotNull($created);
        $this->s02ResultsDir = $created;

        $unstatable = new ServeCommand();
        $unstatable->ownerProbe = static fn (string $dir): false => false;

        $this->assertNull($unstatable->prepareResultsDir());
        $this->assertStringContainsString('cannot stat the owner', $unstatable->resultsDirRefusal());
        $this->assertDirectoryExists($created);
    }

    public function testServeExitsOneWhenTheResultsDirIsForeignOwned(): void
    {
        // Startup posture (exit 1, runtime): the refusal happens after config
        // validation and before the bind — no silent adoption, no listener.
        $command = new ServeCommand();
        $command->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        $created = $command->prepareResultsDir();
        $this->assertNotNull($created);
        $this->s02ResultsDir = $created;

        $serve = new ServeCommand();
        $serve->setApplication(new ConsoleApplication('phpdup', '1.0.0'));
        $serve->ownerProbe = static fn (string $dir): int => 4242;

        $exitCode = $serve->run(
            new ArrayInput(['--host' => '127.0.0.1', '--port' => '18999']),
            new NullOutput()
        );

        $this->assertSame(1, $exitCode);

        // If the refusal block ever regresses (returns 1 but still binds, or
        // the guard is removed so execute() accept-loops forever), this
        // connect flips red instead of hanging the suite: no listener was
        // ever opened on the port we passed to the refused command.
        $errno = 0;
        $errstr = '';
        $probe = @stream_socket_client('tcp://127.0.0.1:18999', $errno, $errstr, 2.0);
        if ($probe !== false) {
            fclose($probe);
            $this->fail('a refused serve must never open the listener');
        }
        $this->assertStringContainsStringIgnoringCase('refused', $errstr);
    }

    public function testCleanupWorkerSweepsTheResultsDirectory(): void
    {
        // The registered shutdown handler is this cleanupWorker(); after it
        // runs the results dir (with its job files) is gone.
        $command = new ServeCommand();
        $dir = $command->prepareResultsDir();
        $this->assertNotNull($dir);
        $this->s02ResultsDir = $dir;
        file_put_contents($dir . '/0123456789abcdef.json', '{"clusters":[]}');

        $resultDirProp = new \ReflectionProperty(ServeCommand::class, 'resultDir');
        $resultDirProp->setValue($command, $dir);

        $cleanup = new \ReflectionMethod(ServeCommand::class, 'cleanupWorker');
        $cleanup->invoke($command);

        $this->assertDirectoryDoesNotExist($dir);
        $this->s02ResultsDir = '';

        // Second call is a no-op (idempotent shutdown posture).
        $cleanup->invoke($command);
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function testCleanupWorkerNeverSweepsAForeignPath(): void
    {
        // Belt behind the ownership check: even with the property hijacked to
        // an unrelated directory, the sweep only touches the pid-derived path.
        $stray = sys_get_temp_dir() . '/phpdup-s02-stray-' . uniqid();
        mkdir($stray, 0700);
        file_put_contents($stray . '/keep.json', '{}');

        $command = new ServeCommand();
        $resultDirProp = new \ReflectionProperty(ServeCommand::class, 'resultDir');
        $resultDirProp->setValue($command, $stray);

        $cleanup = new \ReflectionMethod(ServeCommand::class, 'cleanupWorker');
        $cleanup->invoke($command);

        $this->assertDirectoryExists($stray);
        $this->assertFileExists($stray . '/keep.json');

        @unlink($stray . '/keep.json');
        @rmdir($stray);
    }

    // ------------------------------------------------------------------
    // shell-S03 (shell-016): SIGINT/SIGTERM turn a kill into a clean
    // shutdown — handlers installed at startup, dispatched at the TOP of
    // every accept-loop iteration (the 30 s timeout `continue` can no
    // longer run past one), worker reaped + /tmp swept before exit 130.
    // The worker likewise self-exits once its parent dies; the run-loop
    // lifecycle pins live here (not ApplicationTest) because this file is
    // the step's locked surface and the loop is serve-lifecycle, not
    // wire-protocol.
    // ------------------------------------------------------------------

    public function testDispatchRunsBeforeTheAcceptTimeoutContinueLeg(): void
    {
        // Code inspection pin demanded by the acceptance: the dispatch
        // call must sit ABOVE both the accept and its timeout `continue`,
        // so every iteration — including a wake-up from the 30 s timeout —
        // actions a queued signal before looping back into the block.
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $loopStart = strpos($src, 'while (is_resource($server))');
        $this->assertIsInt($loopStart, 'serve accept loop must exist');
        $loopEnd = strpos($src, 'return 0;', $loopStart);
        $this->assertIsInt($loopEnd);
        $loop = substr($src, $loopStart, $loopEnd - $loopStart);

        $dispatch = strpos($loop, 'pcntl_signal_dispatch();');
        $accept = strpos($loop, 'stream_socket_accept($server');
        $continue = strpos($loop, 'continue;');

        $this->assertIsInt($dispatch, 'the loop must dispatch queued signals');
        $this->assertIsInt($accept);
        $this->assertIsInt($continue);
        $this->assertLessThan($accept, $dispatch, 'dispatch must precede the blocking accept');
        $this->assertLessThan($continue, $dispatch, 'dispatch must precede the timeout continue');
    }

    public function testInstallSignalHandlersRefusesToInstallWithoutPcntl(): void
    {
        // The graceful no-op arm cannot be executed on a pcntl build, so
        // it is pinned by structure: the guard must return before any
        // pcntl_* call is reachable.
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function installSignalHandlers(): void');
        $this->assertIsInt($start);
        $method = substr($src, $start, strpos($src, "\n    }", $start) - $start);

        $guard = strpos($method, "if (!function_exists('pcntl_signal')");
        $firstPcntlCall = strpos($method, 'pcntl_async_signals(');
        $this->assertIsInt($guard, 'install must guard on pcntl availability');
        $this->assertStringContainsString('return;', substr($method, $guard, $firstPcntlCall - $guard));
        $this->assertIsInt($firstPcntlCall);
        // SIGINT and SIGTERM must both be claimed, and the pcntl_signal
        // registrations must sit after the guard.
        $sigInt = strpos($method, 'pcntl_signal(SIGINT,');
        $sigTerm = strpos($method, 'pcntl_signal(SIGTERM,');
        $this->assertIsInt($sigInt);
        $this->assertIsInt($sigTerm);
        $this->assertGreaterThan($guard, $sigInt);
        $this->assertGreaterThan($guard, $sigTerm);
    }

    public function testSignalWiringRidesTheRealCallSites(): void
    {
        // shell-S03 r1 (n-3): the install/spawn-env/exit-literal legs were
        // probe-only. Same pattern as the dispatch pin — positional
        // inspection of ServeCommand.php, deterministic even where killing
        // a live daemon is impractical. The live probes stay as the
        // behavioral half; this closes them at unit level.
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );

        // (1) execute() installs the handlers BEFORE the worker spawn: a
        // Ctrl-C during the socket wait must already ride the reap path.
        $execStart = strpos($src, 'protected function execute(InputInterface');
        $loopStart = strpos($src, 'while (is_resource($server))');
        $this->assertIsInt($execStart, 'execute() must exist');
        $this->assertIsInt($loopStart, 'the accept loop must exist');
        $upToLoop = substr($src, $execStart, $loopStart - $execStart);
        $install = strpos($upToLoop, '$this->installSignalHandlers();');
        $spawn = strpos($upToLoop, '$this->spawnWorker(');
        $this->assertIsInt($install, 'execute() must call installSignalHandlers()');
        $this->assertIsInt($spawn, 'execute() must spawn the worker');
        $this->assertLessThan($spawn, $install, 'handlers must be installed before the spawn');

        // (2) the spawn hands proc_open the merged worker environment — the
        // PHPDUP_SERVE_PID token's ONLY route to the worker.
        $spawnStart = strpos($src, 'private function spawnWorker(');
        $this->assertIsInt($spawnStart);
        $spawnBody = substr($src, $spawnStart, (int)strpos($src, "\n    }", $spawnStart) - $spawnStart);
        $procOpen = strpos($spawnBody, 'proc_open(');
        $envArg = strpos($spawnBody, 'self::workerEnvironment()');
        $this->assertIsInt($procOpen, 'spawnWorker must proc_open the worker');
        $this->assertIsInt($envArg, 'the spawn must pass self::workerEnvironment()');
        $this->assertGreaterThan($procOpen, $envArg, 'the environment must ride the proc_open call');

        // (3) the documented number itself: SIGNAL_EXIT_CODE is literally
        // 130, and the handler exits THROUGH the constant — the seam-based
        // assertSame against the same constant alone is a tautology that
        // survives a value change, so the literal is pinned in source.
        $this->assertMatchesRegularExpression(
            '/const SIGNAL_EXIT_CODE = 130;/',
            $src,
            'signal death must exit 130 (128+SIGINT) for both signals'
        );
        $termStart = strpos($src, 'private function terminateOnSignal(');
        $this->assertIsInt($termStart);
        $termBody = substr($src, $termStart, (int)strpos($src, "\n    }", $termStart) - $termStart);
        $this->assertStringContainsString(
            'exit(self::SIGNAL_EXIT_CODE);',
            $termBody,
            'the unseamed handler must exit through the pinned constant'
        );
        $this->assertStringContainsString(
            '$terminator(self::SIGNAL_EXIT_CODE)',
            $termBody,
            'the test seam must receive the same pinned code as the real exit'
        );
    }

    public function testInstalledHandlersTerminateSelfSentSignalsWith130(): void
    {
        // End-to-end for the install leg itself: after
        // installSignalHandlers(), a real posix_kill of our own pid is
        // routed through the real pcntl dispatch into terminateOnSignal — the
        // terminator seam captures 130 in-process, so cleanup runs while
        // phpunit survives.
        if (!function_exists('pcntl_signal') || !function_exists('posix_kill')
            || !defined('SIGINT') || !defined('SIGTERM')) {
            $this->markTestSkipped('pcntl/posix required to exercise signal delivery');
        }

        $codes = [];
        $command = new ServeCommand();
        $command->signalTerminator = static function (int $code) use (&$codes): void {
            $codes[] = $code;
        };

        $install = new \ReflectionMethod(ServeCommand::class, 'installSignalHandlers');
        $install->invoke($command);
        try {
            posix_kill(getmypid(), SIGINT);
            pcntl_signal_dispatch();
            posix_kill(getmypid(), SIGTERM);
            pcntl_signal_dispatch();
        } finally {
            // Leave the test process exactly as we found it.
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(false);
            }
        }

        $this->assertSame(
            [ServeCommand::SIGNAL_EXIT_CODE, ServeCommand::SIGNAL_EXIT_CODE],
            $codes,
            'both SIGINT and SIGTERM must route through the installed handler to exit 130'
        );
    }

    public function testHandleSignalReapsSeededWorkerAndTerminatesWith130(): void
    {
        // The full cleanup posture runs unseamed — only the exit itself
        // is intercepted: live worker child terminated, socket file
        // removed, results dir swept, exit code 130 captured.
        $command = new ServeCommand();

        $dir = $command->prepareResultsDir();
        $this->assertNotNull($dir);
        $this->s02ResultsDir = $dir;
        file_put_contents($dir . '/0123456789abcdef.json', '{"clusters":[]}');
        (new \ReflectionProperty(ServeCommand::class, 'resultDir'))->setValue($command, $dir);

        $socketPath = sys_get_temp_dir() . '/phpdup-s03-seeded-' . uniqid() . '.sock';
        file_put_contents($socketPath, '');
        (new \ReflectionProperty(ServeCommand::class, 'workerSocket'))->setValue($command, $socketPath);

        // A real worker TREE stands in for the spawn (shell-S03 r1, m-2):
        // string spawn puts an sh wrapper in front — the production shape
        // — and a FOREGROUND non-last command keeps the wrapper WAITING
        // on a live child, so cleanupWorker's workerTreePids leg is
        // genuinely hunted. Foreground matters: POSIX (and dash obeys)
        // forces SIG_IGN on INT/QUIT for `&`-backgrounded jobs, which
        // would vaccine the child against the very leg pinned here —
        // the production worker rides the foreground, default
        // disposition. The barrier pins the child's existence BEFORE the
        // signal lands: racing it is exactly what let the old childless
        // fixture pass without exercising the loop.
        $proc = proc_open('sleep 20; true', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $workerPid = proc_get_status($proc)['pid'];
        $childPid = $this->waitChildSpawned($workerPid, ['sleep', '20']);
        (new \ReflectionProperty(ServeCommand::class, 'workerProcess'))->setValue($command, $proc);

        $codes = [];
        $command->signalTerminator = static function (int $code) use (&$codes): void {
            $codes[] = $code;
        };

        $handle = new \ReflectionMethod(ServeCommand::class, 'terminateOnSignal');
        $handle->invoke($command, 2); // SIGINT's number; the handler's code is signal-agnostic

        $this->assertSame([ServeCommand::SIGNAL_EXIT_CODE], $codes);
        $this->assertFileDoesNotExist($socketPath);
        $this->assertDirectoryDoesNotExist($dir);
        $this->s02ResultsDir = '';
        // No fclose($pipes): cleanupWorker's proc_close() already closed the
        // parent-side descriptors — a second close would only double-free.

        // Wrapper reaped by proc_close, and the REAL child gone too: the
        // tree hunt is the only leg that kills the child before the
        // wrapper dies, so with the workerTreePids SIGINT loop removed,
        // the orphaned sleep outlives cleanup and the second assertion
        // goes red — in every run order (M-1/m-2).
        $this->assertTreePidReaped($workerPid, 'the wrapper holding the worker');
        if ($childPid !== null) {
            $this->assertTreePidReaped($childPid, 'the worker child behind the wrapper');
        }
    }

    public function testWorkerSelfExitsWhenItsParentIsReparented(): void
    {
        // Real run()-loop exit: the probe says "spawn parent 100", then
        // the kernel-equivalent reparent to 1 → run() returns on the very
        // first poll (no blocking accept) and unlinks the socket file the
        // dead parent's cleanup could never remove. The probe
        // self-destructs the test if a dead verdict INSIDE
        // parentHasDied() is ever ignored; removing the run-loop call
        // site instead surfaces as a plain harness timeout, not a
        // self-destruct (shell-S03 r1, n-4 honesty).
        $socketPath = sys_get_temp_dir() . '/phpdup-s03-orphan-' . uniqid() . '.sock';
        $calls = 0;
        $pids = [100, 1];
        $worker = new AnalysisWorker($socketPath, sys_get_temp_dir(), null);
        $worker->parentPidProbe = function () use (&$calls, $pids): int {
            $calls++;
            if ($calls > count($pids)) {
                $this->fail('worker loop did not self-exit after the parent died');
            }
            return $pids[$calls - 1];
        };

        $worker->run();

        $this->assertSame(2, $calls, 'exit must land on the first post-spawn poll');
        clearstatcache(true, $socketPath);
        $this->assertFileDoesNotExist($socketPath, 'orphan exit must remove the worker socket');
    }

    public function testWorkerParentPollArms(): void
    {
        // The comparison runs unseamed against a fed ppid. The three
        // fail-open arms (unresolvable read, unrecorded start, spawned
        // under init) must NEVER vote for self-exit — WorkerPool-style
        // graceful no-op over speculation.
        $died = new \ReflectionMethod(AnalysisWorker::class, 'parentHasDied');
        $spawnProp = new \ReflectionProperty(AnalysisWorker::class, 'spawnParentPid');

        // A pid the OS will not hand out before pid_max cycles — dead for
        // all practical purposes (guarded below in case this box differs).
        $deadPid = $this->unusedPid();

        $worker = new AnalysisWorker(
            sys_get_temp_dir() . '/phpdup-s03-arm-' . uniqid() . '.sock',
            sys_get_temp_dir()
        );

        $spawnProp->setValue($worker, null);
        $worker->parentPidProbe = static fn (): ?int => 4242;
        $this->assertFalse($died->invoke($worker), 'unrecorded start must disable the check');

        $spawnProp->setValue($worker, 100);
        $worker->parentPidProbe = static fn (): ?int => null;
        $this->assertFalse($died->invoke($worker), 'an unresolvable read must disable the check');

        $spawnProp->setValue($worker, 1);
        $worker->parentPidProbe = static fn (): ?int => 1;
        $this->assertFalse($died->invoke($worker), 'a worker spawned under init cannot observe reparenting');

        // And the live arm: same ppid → alive.
        $spawnProp->setValue($worker, 100);
        $worker->parentPidProbe = static fn (): ?int => 100;
        $this->assertFalse($died->invoke($worker), 'an unchanged parent pid means the parent lives');

        // Different ppid → reparented → the direct parent died.
        $spawnProp->setValue($worker, 100);
        $worker->parentPidProbe = static fn (): ?int => 1;
        $this->assertTrue($died->invoke($worker), 'a changed parent pid is the orphan signal');

        // The daemon-pid leg (the one that fires through the real
        // sh-wrapped chain, where the wrapper keeps the worker's ppid
        // stable): dead serve pid → death, even with ppid unchanged.
        if ($deadPid !== null) {
            $wrapped = new AnalysisWorker(
                sys_get_temp_dir() . '/phpdup-s03-arm2-' . uniqid() . '.sock',
                sys_get_temp_dir(),
                null,
                null,
                $deadPid
            );
            $spawnProp->setValue($wrapped, 100);
            $wrapped->parentPidProbe = static fn (): ?int => 100;
            $this->assertTrue(
                $died->invoke($wrapped),
                'a vanished daemon pid must fire even when the wrapper parent is unchanged'
            );

            // No env token (manual spawn posture) → that leg is simply
            // absent; the ppid arms above govern alone.
            $plain = new AnalysisWorker(
                sys_get_temp_dir() . '/phpdup-s03-arm3-' . uniqid() . '.sock',
                sys_get_temp_dir(),
                null,
                null,
                -5 // non-positive = absent
            );
            $spawnProp->setValue($plain, 100);
            $plain->parentPidProbe = static fn (): ?int => 100;
            $this->assertFalse($died->invoke($plain), 'a junk serve pid must disable the leg, never fire it');
        }
    }

    /**
     * A pid very unlikely to be alive/reused during the test, or null
     * when this box offers no such candidate (then the leg is simply
     * not pinned here — never a hang).
     */
    private function unusedPid(): ?int
    {
        if (!function_exists('posix_kill')) {
            return null;
        }
        $max = (int)@file_get_contents('/proc/sys/kernel/pid_max');
        if ($max <= 2) {
            return null;
        }
        $candidate = $max - 1;
        return @posix_kill($candidate, 0) ? null : $candidate;
    }

    // ------------------------------------------------------------------
    // shell-S03 r1 (M-1/m-2): spawn barriers + liveness helpers for the
    // reap fixtures. A signal sent before dash finishes installing its
    // trap (or before the wrapper forks its child) lands on a default
    // disposition and the reap passes VACUOUSLY — the race the r1 review
    // measured (0.26 s warm-vacuous vs 1.23 s pinned stubborn path). The
    // barriers read /proc and block until the fixture has really settled
    // into the shape the reap is meant to hunt; liveness checks treat a
    // not-yet-adopted zombie as dead (a reaped grandchild is inherited
    // and reaped by init, not by this test — kill(pid,0) still succeeds
    // on the zombie, so raw liveness would race adoption).
    // ------------------------------------------------------------------

    /**
     * Exact argv list of a pid per /proc, or null when unreadable.
     *
     * @return list<string>|null
     */
    private function procArgv(int $pid): ?array
    {
        $raw = @file_get_contents("/proc/{$pid}/cmdline");
        if ($raw === false) {
            return null;
        }

        return $raw === '' ? [] : explode("\0", rtrim($raw, "\0"));
    }

    /**
     * Block until /proc reports $pid carrying exactly $argv. `trap ""
     * INT; exec sleep 30` only ignores SIGINT once the exec has replaced
     * dash (ignored dispositions survive execve), so observing argv
     * [sleep, 30] is the deterministic proof the stubborn path is armed.
     * Linux fails loud when the exec never settles; a box without /proc
     * degrades to a short grace (macOS posture, best-effort).
     *
     * @param list<string> $argv
     */
    private function waitSpawnSettled(int $pid, array $argv, float $timeoutSeconds = 5.0): bool
    {
        if (!is_dir('/proc')) {
            usleep(200000);
            return false;
        }
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            if ($this->procArgv($pid) === $argv) {
                return true;
            }
            usleep(10000);
        }
        $this->fail('spawn barrier: pid ' . $pid . ' never became [' . implode(' ', $argv)
            . '] — the reap fixture would pass vacuously');
    }

    /**
     * Direct children of $ppid per the Linux task-children file.
     *
     * @return list<int>
     */
    private function procChildren(int $ppid): array
    {
        $listed = @file_get_contents("/proc/{$ppid}/task/{$ppid}/children");
        if ($listed === false) {
            return [];
        }
        $pids = [];
        foreach (preg_split('/\s+/', trim($listed)) ?: [] as $token) {
            if ($token !== '' && ctype_digit($token)) {
                $pids[] = (int)$token;
            }
        }

        return $pids;
    }

    /**
     * Block until the wrapper $ppid has a DIRECT child with exactly
     * $argv, and return that child's pid (m-2: the workerTreePids SIGINT
     * leg needs a real child to hunt). Linux fails loud when the child
     * never appears; without /proc there is nothing to pin — null lets
     * the caller run the wrapper-only shape.
     *
     * @param list<string> $argv
     */
    private function waitChildSpawned(int $ppid, array $argv, float $timeoutSeconds = 5.0): ?int
    {
        if (!is_dir('/proc')) {
            usleep(200000);
            return null;
        }
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            foreach ($this->procChildren($ppid) as $pid) {
                if ($this->procArgv($pid) === $argv) {
                    return $pid;
                }
            }
            usleep(10000);
        }
        $this->fail('spawn barrier: wrapper ' . $ppid . ' never forked [' . implode(' ', $argv)
            . '] — the tree hunt would pass vacuously');
    }

    /**
     * Dead = the pid is gone, or only a zombie awaiting its (init-side)
     * reaper remains.
     */
    private function pidIsDead(int $pid): bool
    {
        if (!@posix_kill($pid, 0)) {
            return true;
        }
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if ($stat === false) {
            return true;
        }
        $close = strrpos($stat, ')');
        if ($close === false) {
            return false;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1))) ?: [];

        return ($fields[0] ?? '') === 'Z';
    }

    /**
     * Pid-liveness assertion after cleanup, bounded poll until the tree
     * member is dead-or-reaped (never a blocking wait).
     */
    private function assertTreePidReaped(int $pid, string $what): void
    {
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline && !$this->pidIsDead($pid)) {
            usleep(20000);
        }
        $this->assertTrue($this->pidIsDead($pid), 'signal shutdown must reap ' . $what);
    }

    public function testWorkerRunsThroughEnvTokenAndSelfExitsOnDaemonDeath(): void
    {
        // The full production signal for the -9 acceptance leg: a dead
        // daemon pid (env token, real read — no ppid change) makes run()
        // return on its first poll and unlink the socket. This is the
        // chain shape the sh wrapper actually creates: the wrapper never
        // dies from the daemon's death, only the pid check can see it.
        $deadPid = $this->unusedPid();
        if ($deadPid === null) {
            $this->markTestSkipped('no unused pid available to simulate daemon death');
        }

        $socketPath = sys_get_temp_dir() . '/phpdup-s03-env-' . uniqid() . '.sock';
        $calls = 0;
        $worker = new AnalysisWorker($socketPath, sys_get_temp_dir(), null, null, $deadPid);
        $worker->parentPidProbe = function () use (&$calls): int {
            $calls++;
            if ($calls > 3) {
                $this->fail('run() ignored the dead daemon pid');
            }
            // ppid never changes — only the serve-pid leg can exit.
            return 100;
        };

        $worker->run();

        $this->assertSame(1, $calls, 'the dead daemon must stop run() before any ppid second read');
        clearstatcache(true, $socketPath);
        $this->assertFileDoesNotExist($socketPath, 'orphan exit must remove the worker socket');
    }

    public function testWorkerEnvironmentCarriesDaemonPidWithoutLosingTheParentEnv(): void
    {
        // proc_open REPLACES environments when given an array — a merge
        // bug here would strip PATH and break the /usr/bin/env shebang
        // of every spawn. Both halves pinned: token present, inheritance
        // intact.
        $env = ServeCommand::workerEnvironment();

        $this->assertSame((string)getmypid(), $env[ServeCommand::WORKER_PID_ENV]);
        $parent = getenv();
        foreach (['PATH', 'HOME'] as $essential) {
            if (isset($parent[$essential])) {
                $this->assertArrayHasKey($essential, $env);
                $this->assertSame((string)$parent[$essential], $env[$essential]);
            }
        }
        $this->assertNotEmpty($env['PATH'] ?? null, 'the spawn must not run childless of PATH');
    }

    public function testReapIsBoundedEvenWhenTheWrapperIgnoresSIGINT(): void
    {
        // The hang the live probe caught: a shell that waits on a child
        // survives SIGINT, and the old bare proc_close blocked forever —
        // inside the signal handler. A stubborn direct child (trapped
        // INT, exec'd sleep) must still be fully reaped, bounded by the
        // two graces, with the handler completing and code 130 hit.
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix needed to observe the reaped pid');
        }
        $proc = proc_open('trap "" INT; exec sleep 30', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $pid = proc_get_status($proc)['pid'];

        // M-1 race fix: block until the exec has landed. Before that, the
        // wrapper still owns a DEFAULT SIGINT disposition — a signal sent
        // that early dies instantly and the test would pass WITHOUT ever
        // reaching the SIGKILL escalation (measured: 0.26 s vacuous in
        // combined runs vs 1.23 s on the pinned stubborn path). argv
        // [sleep, 30] proves the SIG_IGN trap is in force (ignored
        // dispositions survive execve), so the INT grace MUST expire and
        // the escalation arm is exercised deterministically in every
        // run order. The elapsed lower bound below is the anti-vacuity
        // assertion itself: <1 s can only mean the stubborn path skipped.
        $this->waitSpawnSettled($pid, ['sleep', '30']);

        $command = new ServeCommand();
        $captured = null;
        $command->signalTerminator = static function (int $code) use (&$captured): void {
            $captured = $code;
        };
        (new \ReflectionProperty(ServeCommand::class, 'workerProcess'))->setValue($command, $proc);

        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'terminateOnSignal'))->invoke($command, 2); // SIGINT number
        $elapsed = microtime(true) - $start;

        $this->assertSame(ServeCommand::SIGNAL_EXIT_CODE, $captured);
        $this->assertGreaterThanOrEqual(
            1.0,
            $elapsed,
            'the pinned stubborn path must spend the full SIGINT grace — a faster cleanup means the escalation was never reached'
        );
        $this->assertLessThan(
            4.0,
            $elapsed,
            'cleanup must escalate to SIGKILL instead of blocking proc_close forever'
        );
        $this->assertTreePidReaped($pid, 'the stubborn worker tree');
    }

    public function testStoppedWrapperWithIntImmuneChildIsNeverOrphanedByTheKillRung(): void
    {
        // once-S135's tree-scope pin. Two stacked hostilities make the OLD
        // wrapper-only escalation demonstrably orphaning: the wrapper is
        // SIGSTOPped (its INT/TERM/9 stay pending until the 9 destroys it)
        // and the child traps INT to SIG_IGN BEFORE forking, so the
        // foreground sleep inherits the ignore (dispositions survive
        // fork/exec — the trap settling is the same barrier the sibling
        // pin above relies on, read here through the child's existence).
        // Pre-fix, the tree was hunted once with SIGINT only; when the
        // graces expired, proc_terminate's 9 rung reached JUST the wrapper
        // — the immune sleep was reparented to init and outlived the
        // cleanup. The consolidated ladder re-enumerates the tree on EVERY
        // rung, so the 9 reaches the child before the wrapper dies and
        // both pids end up dead-and-accounted-for.
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix needed to stop the wrapper and census the tree');
        }
        $proc = proc_open('trap "" INT; sleep 20; true', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $workerPid = proc_get_status($proc)['pid'];
        $childPid  = $this->waitChildSpawned($workerPid, ['sleep', '20']);
        $this->assertNotNull($childPid, 'the barrier child must exist before the stop lands');

        // Stop the wrapper AFTER the immune child exists: the cleanup's
        // first census still sees it (a T-state parent's children stay
        // enumerable), and every signal aimed at the wrapper is pending.
        $this->assertTrue(@posix_kill($workerPid, SIGSTOP), 'stopping our own wrapper child must succeed');

        $command = new ServeCommand();
        $captured = null;
        $command->signalTerminator = static function (int $code) use (&$captured): void {
            $captured = $code;
        };
        (new \ReflectionProperty(ServeCommand::class, 'workerProcess'))->setValue($command, $proc);

        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'cleanupWorker'))->invoke($command);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(
            15.0,
            $elapsed,
            'cleanup must bound through the vendored ladder, never block on the stopped wrapper'
        );
        // No fclose($pipes): cleanupWorker's proc_close() already closed
        // the parent-side descriptors (sibling-pin convention).
        $this->assertNull(
            (new \ReflectionProperty(ServeCommand::class, 'workerProcess'))->getValue($command),
            'the cleanup leg must retire the process handle as it always did'
        );
        $this->assertTreePidReaped($workerPid, 'the stopped wrapper the 9-rung finally destroys');
        // THE once-135 assertion: the INT-immune child must be dead too.
        // Only a tree-targeted KILL rung can produce this outcome — a
        // wrapper-only 9 strands the sleep alive under init and reddens
        // exactly this line.
        $this->assertTreePidReaped($childPid, 'the INT-immune child behind the stopped wrapper (once-135)');
        $this->assertNull($captured, 'cleanupWorker itself never exits — terminateOnSignal owns the 130');
    }

    // ------------------------------------------------------------------
    // shell-S04 (shell-007): one stalled client must not freeze the
    // daemon. handleClient installs a per-client read deadline and
    // checks stream_get_meta_data()['timed_out'] in BOTH raw-read loops
    // (header and body); the silent client is answered 408 Request
    // Timeout (that is the pinned choice over a bare close) and the
    // accept loop moves on to the next connection.
    // ------------------------------------------------------------------

    /**
     * Drive one handleClient() call over a real socketpair whose far end
     * stays OPEN after $request was written — the exact stall the finding
     * describes: bytes arrived, the request never completed, the client
     * never closes. Returns the raw response and the wall-clock seconds
     * handleClient needed (hermetic via the deadline seam: the stalled
     * legs cost about one seam second each, never the real 5 s default).
     *
     * @param \Phpdup\Server\Application $app
     * @return array{0:string,1:float}
     */
    private function driveClient(ServeCommand $command, string $request, object $app): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$client, $peer] = $pair;

        $this->assertNotFalse(@fwrite($client, $request));

        $start = microtime(true);
        (new \ReflectionMethod(ServeCommand::class, 'handleClient'))->invoke($command, $peer, $app);
        $elapsed = microtime(true) - $start;

        // handleClient has returned and its response is buffered on the
        // socket; closing the daemon end delivers it to EOF on $client.
        fclose($peer);
        $raw = stream_get_contents($client);
        fclose($client);
        $this->assertIsString($raw);

        return [$raw, $elapsed];
    }

    public function testStalledHeaderLegIsAnswered408AtTheDeadline(): void
    {
        // Client A sends a partial request line + headers (no terminating
        // blank line) and then goes silent with the socket open. Before
        // shell-007 this blocked the serial loop until A closed; now the
        // first silent read releases at the deadline with 408.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        // Bounded, not instant: far enough below 2 s to keep CI honest,
        // far enough above 0 to prove the deadline really fired (an
        // immediate-break mutant would answer 400 in microseconds).
        $this->assertGreaterThanOrEqual(0.5, $elapsed);
        $this->assertLessThan(2.0, $elapsed, 'a stalled header read must release at the deadline, not at close');
    }

    public function testStalledBodyLegIsAnswered408AtTheDeadline(): void
    {
        // The other loop the finding names: complete headers claim a 500-byte
        // body, the client sends a partial body and stalls. The header loop
        // exits happily on \r\n\r\n; the stall surfaces mid body-loop and
        // must take the same 408 road.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nContent-Length: 500\r\n\r\n{\"paths\":[",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 408 Request Timeout', $raw);
        $this->assertGreaterThanOrEqual(0.5, $elapsed);
        $this->assertLessThan(2.0, $elapsed, 'a stalled body read must release at the deadline, not at close');
    }

    public function testCompletedRequestNeverWaitsOnTheDeadline(): void
    {
        // Belt for honest framing: the deadline arms per READ, so a request
        // that arrives complete is answered immediately and the 408 leg
        // never fires on healthy traffic.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 200', $raw);
        $this->assertStringEndsWith('ok', $raw);
        $this->assertLessThan(0.5, $elapsed, 'a completed request must never spend the read deadline');
    }

    public function testNextClientIsServedAfterATimedOutOne(): void
    {
        // "the loop continues" acceptance at the request layer: the SAME
        // command instance that 408'd a stalled client serves a fresh
        // healthz immediately — no wedged state survives handleClient.
        // (The accept loop itself is the S03-pinned top-dispatch shape;
        // it simply calls handleClient per accepted connection.)
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$stalled] = $this->driveClient($command, "GET /healthz HTTP/1.1\r\nHost: x\r\n", $app);
        $this->assertStringStartsWith('HTTP/1.1 408', $stalled);

        [$next, $nextElapsed] = $this->driveClient(
            $command,
            "GET /healthz HTTP/1.1\r\nHost: x\r\n\r\n",
            $app
        );
        $this->assertStringStartsWith('HTTP/1.1 200', $next);
        $this->assertLessThan(0.5, $nextElapsed);
    }

    public function testDeadlineIsArmedAndCheckedInBothRawReadLoops(): void
    {
        // Code-inspection pin for the acceptance wording: stream_set_timeout
        // must be installed before the first read, and the timed_out check
        // must live inside BOTH the header loop and the body loop — not
        // just one of them.
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function handleClient($client, Application $app): void');
        $this->assertIsInt($start, 'handleClient must exist');
        $method = substr($src, $start, strpos($src, "\n    }", $start) - $start);

        $arm = strpos($method, 'stream_set_timeout($client,');
        $headerLoop = strpos($method, 'while (!feof($client))');
        $bodyLoop = strpos($method, 'while (strlen($body) < $expected');
        $this->assertIsInt($arm, 'the deadline must be armed in handleClient');
        $this->assertIsInt($headerLoop);
        $this->assertIsInt($bodyLoop);
        $this->assertLessThan($headerLoop, $arm, 'the deadline must be armed before the first read');

        $headerRegion = substr($method, $headerLoop, $bodyLoop - $headerLoop);
        $bodyRegion = substr($method, $bodyLoop);
        $this->assertStringContainsString('self::readTimedOut($client)', $headerRegion);
        $this->assertStringContainsString('self::readTimedOut($client)', $bodyRegion);
        $this->assertStringContainsString('408', $headerRegion);
        $this->assertStringContainsString('408', $bodyRegion);

        // The 408 reason phrase is the one pinned by the stream tests.
        $this->assertStringContainsString("408 => 'Request Timeout',", $src);
    }

    public function testReadDeadlineConstantIsTheUnseamedDefault(): void
    {
        // The number shell-S09 documents in docs/SERVER.md, and the seam's
        // fallback: only $readTimeoutSeconds may override the constant;
        // the default is unconditionally the class constant itself.
        $this->assertSame(5, ServeCommand::CLIENT_READ_TIMEOUT_SECONDS);

        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $this->assertStringContainsString(
            '$this->readTimeoutSeconds ?? self::CLIENT_READ_TIMEOUT_SECONDS',
            $src,
            'handleClient must fall back to the documented constant'
        );
    }

    // ------------------------------------------------------------------
    // shell-S05 (shell-033 + shell-047): HTTP framing hardened at the
    // one place the body size is read. The size gate is fed ONLY by
    // anchored, exact-name Content-Length lines (an `X-Content-Length:`
    // decoy cannot hijack the 413 gate, `Content-Lengthings:` never
    // matches, conflicting duplicates refuse with 400 instead of the
    // gate and extractHeaders each following their own first-vs-last
    // winner). Transfer-Encoding — this server never decodes chunked —
    // is answered 400 with an explanatory body before a body byte is
    // awaited, and the header section terminates on the RFC 7230
    // bare-LF pair as well as CRLF CRLF, so a piped LF-only client is
    // served immediately rather than hanging until it closes.
    // ------------------------------------------------------------------

    public function testDecoyContentLengthAheadCannotHijackThe413Gate(): void
    {
        // The FUZZ proof shape: `X-Content-Length: 999999999` rides the
        // wire AHEAD of the real `Content-Length: 12`. The old unanchored
        // first-substring regex grabbed the decoy and answered 413; the
        // anchored gate uses the real value, reads exactly the 12-byte
        // body, and the application's own admission verdict answers.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nHost: x\r\nX-Content-Length: 999999999\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringNotContainsString('413', $raw, 'the decoy must never drive the size gate');
        $this->assertStringContainsString('paths must be a non-empty array', $raw);
        $this->assertLessThan(0.5, $elapsed, 'the anchored 12-byte gate must consume the real body, not stall');
    }

    public function testSmallDecoyAheadCannotBypassAnOversizedRealGate(): void
    {
        // The mirror image of the hijack: a decoy SMALLER than the cap in
        // front of a genuinely oversize real value must not smuggle the
        // request past the 413 the real number owes it.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nX-Content-Length: 5\r\nContent-Length: 20000000\r\n\r\n",
            $app
        );

        // 20000000 > Application::MAX_BODY_BYTES (16777216) — the gate
        // answers before awaiting a single body byte.
        $this->assertStringStartsWith('HTTP/1.1 413 Payload Too Large', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    public function testConflictingContentLengthValuesAreRefused400(): void
    {
        // Two anchored occurrences, two DIFFERENT values: no first-vs-last
        // guess is made — the request is refused with an explanatory body
        // (RFC 7230 3.3.3 point). Content sits behind the headers; none of
        // it is ever read.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nContent-Length: 12\r\nContent-Length: 13\r\n\r\n{\"paths\":[]}x",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('conflicting Content-Length headers', $raw);
        $this->assertStringNotContainsString('paths must be a non-empty array', $raw);
        $this->assertLessThan(0.5, $elapsed);
    }

    public function testAgreeingDuplicateContentLengthActsAsOneField(): void
    {
        // Repeats that ALL say the same thing are one field, not a
        // conflict: the body is consumed and the application answers.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nContent-Length: 12\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringNotContainsString('conflicting Content-Length headers', $raw);
        $this->assertStringContainsString('paths must be a non-empty array', $raw);
    }

    public function testBareLfTerminatedRequestIsAnsweredWithoutTheClientClosing(): void
    {
        // The FUZZ hang (shell-047): driveClient keeps the socket OPEN
        // after writing, exactly like `printf 'GET /healthz HTTP/1.1\n\n'
        // | nc host port` whose sender stays connected. Pre-fix the CRLF-
        // only loop never saw a terminator and rode the read deadline to
        // a 408 (or, before S04, to close). The LF pair now ends the
        // header section and healthz answers immediately.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient($command, "GET /healthz HTTP/1.1\n\n", $app);

        $this->assertStringStartsWith('HTTP/1.1 200', $raw);
        $this->assertStringEndsWith('ok', $raw);
        $this->assertLessThan(0.5, $elapsed, 'a bare-LF request must be served, never waited on');
    }

    public function testBareLfFramingCarriesHeadersAndBody(): void
    {
        // Leniency is not crippled: an all-LF request WITH a Content-Length
        // and headers still gates its body and still authenticates from
        // the extracted header map.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue(), null, 'sekrit');

        [$stalled] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\nContent-Length: 12\n\n{\"paths\":[]}",
            $app
        );
        $this->assertStringStartsWith('HTTP/1.1 401', $stalled, 'LF headers must reach Authorization extraction');

        [$ok] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\nAuthorization: Bearer sekrit\nContent-Length: 12\n\n{\"paths\":[]}",
            $app
        );
        $this->assertStringStartsWith('HTTP/1.1 400', $ok);
        $this->assertStringContainsString('paths must be a non-empty array', $ok);
    }

    public function testChunkedTransferEncodingIsRefusedWithExplanation(): void
    {
        // The parser never decodes chunked. The framed-looking request
        // carries NO Content-Length, so pre-fix it sailed to the
        // application with an empty body (and the old extractHeaders
        // would have fed the app a garbage one-liner map). Post-fix the
        // refusal names the framing problem itself.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw, $elapsed] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n24\r\n{\"paths\":[\"src\"]}\r\n0\r\n\r\n",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringContainsString('Transfer-Encoding is not supported; send Content-Length', $raw);
        $this->assertStringNotContainsString('invalid JSON', $raw);
        $this->assertLessThan(0.5, $elapsed, 'the refusal must land before any chunk bytes are awaited');

        // The explanation travels as JSON: the refusal picked up its
        // Content-Type where the bodyless arms keep the old byte shape.
        $this->assertStringContainsString("Content-Type: application/json\r\n", $raw);
    }

    public function testTransferEncodingDecoyNameIsNotRefused(): void
    {
        // The TE refusal is anchored too: a benign `X-Transfer-Encoding:`
        // header must sail through to the application verdict.
        $command = new ServeCommand();
        $command->readTimeoutSeconds = 1;
        $app = new \Phpdup\Server\Application(new \Phpdup\Server\JobQueue());

        [$raw] = $this->driveClient(
            $command,
            "POST /analyze HTTP/1.1\r\nX-Transfer-Encoding: chunked\r\nContent-Length: 12\r\n\r\n{\"paths\":[]}",
            $app
        );

        $this->assertStringStartsWith('HTTP/1.1 400 Bad Request', $raw);
        $this->assertStringNotContainsString('Transfer-Encoding is not supported', $raw);
        $this->assertStringContainsString('paths must be a non-empty array', $raw);
    }

    public function testAnchoredContentLengthCollectorSeesOnlyExactFieldNames(): void
    {
        // Unit half of the acceptance line `Content-Lengthings: does not
        // match the anchored regex` — plus the decoy name, and the case-
        // and padding-tolerant real matches. shell-S23 (shell-024) then
        // retired the old third arm — a malformed value is no longer
        // "simply not counted" but poisons the block with a refusal
        // verdict (null); see the assertNull below and the wire tests in
        // tests/Unit/Server/ServeCommandContentLengthGateTest.php.
        $collect = new \ReflectionMethod(ServeCommand::class, 'contentLengths');

        $lengths = $collect->invoke(null, implode("\n", [
            'Content-Lengthings: 12',
            'X-Content-Length: 999999999',
            'content-LENGTH: 12',
            'Content-Length:   7 ',
            "Content-Length:\t8",
        ]));
        $this->assertSame([12, 7, 8], $lengths);

        $this->assertNull($collect->invoke(null, implode("\n", [
            'Content-Lengthings: 12',
            'X-Content-Length: 999999999',
            'Content-Length: 12x',
        ])), 'shell-024: a non-digit remainder refuses the block, it is never demoted to absent');

        // A tab-indented obs-fold line is not a field at its own name:
        // `^` must not fire mid-line.
        $this->assertSame([], $collect->invoke(null, "\tContent-Length: 5"));

        // No separators, no matches, no crash.
        $this->assertSame([], $collect->invoke(null, 'Host: x\nContent-Length: 9'));
    }

    public function testExtractHeadersDuplicatePolicyIsDocumentedLastWins(): void
    {
        // shell-033 acceptance: LAST-WINS is the extraction posture for
        // every header (Authorization keeps the final line); the Content-
        // Length special case is a REJECTION, and it happens upstream in
        // handleClient — so whatever reaches this extractor has already
        // passed the distinct-values gate. The LF split is shell-047's:
        // an all-LF header block extracts per-line, never one garbage
        // "line" spanning the request.
        $extract = new \ReflectionMethod(ServeCommand::class, 'extractHeaders');
        $command = new ServeCommand();

        $headers = $extract->invoke($command, implode("\n", [
            'GET /healthz HTTP/1.1',
            'Authorization: Bearer first',
            'Authorization: Bearer last',
            'Host: example',
            'Content-Length: 5',
            'Content-Length: 9',
        ]));

        $this->assertSame(['authorization' => 'Bearer last', 'host' => 'example', 'content-length' => '9'], $headers);
    }

    public function testAnchoredFramingReplacedTheLooseSubstringMatch(): void
    {
        // Anti-regression inspection pin (the same style as the S03/S04
        // structural pins): the old unanchored first-substring scan is
        // gone from the source, and every new framing arm is wired into
        // handleClient itself — not merely defined beside it.
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function handleClient($client, Application $app): void');
        $this->assertIsInt($start, 'handleClient must exist');
        $method = substr($src, $start, strpos($src, "\n    }", $start) - $start);

        $this->assertStringNotContainsString("'Content-Length:\\s*(\\d+)/i'", $src);
        $this->assertStringNotContainsString('strpos($raw, "\r\n\r\n")', $method);
        $this->assertStringContainsString('self::headerEnd($raw)', $method);
        $this->assertStringContainsString('self::contentLengths($headerBlock)', $method);
        $this->assertStringContainsString('count(array_unique($lengths)) > 1', $method);
        $this->assertStringContainsString('/^Transfer-Encoding:/mi', $method);
        $this->assertStringContainsString('HTTP/1\.[01](?:\n|$)', $method);
    }
    // ── once-S98 (php-dup-finder-once-123, QA-L2): worker crash output ──────

    public function testWorkerLogPathIsTheResultsDirWorkerLog(): void
    {
        $method = new \ReflectionMethod(ServeCommand::class, 'workerLogPath');
        $method->setAccessible(true);

        $this->assertSame(
            '/tmp/whatever-1234/worker.log',
            $method->invoke(new ServeCommand(), '/tmp/whatever-1234'),
            'the worker log must live inside the swept private results dir'
        );
    }

    public function testSpawnRoutesWorkerStdoutStderrToTheLogFileNotDiscardedPipes(): void
    {
        // Shape pin (same family as the dispatch-order pin above): the
        // old descriptors made stdout/stderr pipes that were @fclose'd
        // outright after proc_open, so a boot-crashed worker wrote its
        // last words into a void. The cure is structural: 1/2 must be
        // file descriptors onto workerLogPath(), and the method must
        // be consulted before the spawn itself.
        $src = (string)file_get_contents(
            (new \ReflectionClass(ServeCommand::class))->getFileName()
        );
        $start = strpos($src, 'private function spawnWorker(');
        $this->assertIsInt($start, 'spawnWorker() must exist');
        $body = substr($src, $start, strpos($src, "\n    }", $start) - $start);

        $logArg = "'file', \$this->workerLogPath(\$resultDir), 'a'";
        $this->assertSame(2, substr_count($body, $logArg), 'stdout AND stderr must ride the log file');
        $this->assertSame(0, substr_count($body, "['pipe', 'w']"), 'no write-pipe descriptor may remain: nothing is left to discard');
        $logPos = strpos($body, '$this->workerLogPath($resultDir)');
        $procPos = strpos($body, 'proc_open(');
        $this->assertIsInt($logPos);
        $this->assertIsInt($procPos);
        $this->assertLessThan($procPos, $logPos, 'the log path must be resolved before the spawn');
    }
}
