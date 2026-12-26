<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\AuditCommand;
use Phpdup\Cli\Config;
use Phpdup\Cli\ServeCommand;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\TimeseriesReporter;
use Phpdup\Server\Application;
use Phpdup\Util\Json;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Contract of the shared JSON encoder behind every report writer
 * (php-dup-finder-output-012).
 *
 * The bug it kills: a `json_encode` that returns `false` on hostile input,
 * then flows as a `false` into a `string` report writer (a crash mid-run) or,
 * in the append-only timeseries case, a `(string)` cast that silently writes
 * an empty line. The helper must therefore never hand back `false` or an
 * empty payload — it substitutes invalid UTF-8 and throws a named exception
 * on values that no substitution can save.
 */
final class JsonTest extends TestCase
{
    public function testCleanPayloadIsByteIdenticalToNativeEncode(): void
    {
        // Goldens depend on this: adding the safety flags must not change a
        // single byte for a well-formed payload.
        $clean = [
            'phpdup_version' => '0.1.0',
            'summary'        => ['files' => 3, 'duplicated_lines' => 42],
            'clusters'       => [
                ['id' => 'abc', 'file' => 'src/Foo.php', 'similarity' => 0.95],
            ],
            'nested'         => ['slash' => 'a/b/c', 'utf8' => 'naïve ✓'],
        ];
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;

        $this->assertSame(
            json_encode($clean, $flags),
            Json::encode($clean, $flags),
            'safety flags must not perturb a clean payload',
        );
    }

    public function testCompactEncodingKeepsNativeBytesForCleanScalars(): void
    {
        // The timeseries path (JSON_UNESCAPED_SLASHES, no pretty print).
        $record = ['files' => 0, 'clusters' => 0, 'pattern_tags' => []];

        $this->assertSame(
            json_encode($record, JSON_UNESCAPED_SLASHES),
            Json::encode($record, JSON_UNESCAPED_SLASHES),
        );
    }

    public function testInvalidUtf8InAFieldIsSubstitutedNotFalseOrEmpty(): void
    {
        // "\xB1\x31" is invalid UTF-8 — the exact shape a raw FS path byte or
        // an embedded observed literal can carry. A plain encode returns false;
        // the helper must return a still-valid, non-empty record instead.
        $payload = ['file' => "src/\xB1\x31-Foo.php", 'impact' => 5];
        $encoded = Json::encode($payload, JSON_UNESCAPED_SLASHES);

        $this->assertNotSame('', $encoded);
        $this->assertNotSame('false', $encoded);

        $decoded = json_decode($encoded, true);
        $this->assertIsArray($decoded);
        // The bad byte is replaced by U+FFFD, the surrounding bytes survive.
        $this->assertStringContainsString("\u{FFFD}", (string) $decoded['file']);
        $this->assertSame(5, $decoded['impact']);
    }

    public function testTopLevelInvalidUtf8SubstitutesUnderDefaultFlags(): void
    {
        // Safety flags cannot be opted out by passing flags=0.
        $encoded = Json::encode("\xB1\x31");

        $this->assertNotSame('false', $encoded);
        $this->assertNotSame('', $encoded);
        $this->assertStringContainsString('\ufffd', $encoded);
    }

    public function testTimeseriesReportWithHostileNameEmitsSubstitutedLineNotEmpty(): void
    {
        // The real TimeseriesReporter code path (php-dup-finder-output-012's
        // worse-in-kind case): the old `(string) json_encode(...)` returned
        // an EMPTY line for a hostile commit sha, silently corrupting the
        // append-only JSONL. Through the shared encoder it must emit a
        // substituted, decodable record instead — never an empty line.
        $reporter = new TimeseriesReporter(commitSha: "\xFF\xFEhostile-machine-name", timestamp: 1700000000);
        $line     = $reporter->buildLine(new Report(10, 42, 0, [], Config::defaults([])));

        $this->assertNotSame('', $line, 'a hostile name must never collapse the row to an empty write');
        $this->assertNotSame('false', $line);

        $decoded = json_decode($line, true);
        $this->assertIsArray($decoded, 'the substituted line must still be valid JSON');
        $this->assertStringContainsString("\u{FFFD}", (string) $decoded['commit_sha']);
        $this->assertSame(10, $decoded['files']);
        $this->assertSame(42, $decoded['blocks']);
    }

    public function testUnencodableValueThrowsNamedException(): void
    {
        // A resource has no JSON representation and substitution cannot save
        // it — the encoder must fail loudly with a named exception rather
        // than return a value that would TypeError a report writer.
        $handle = fopen('php://memory', 'rb');
        $this->assertNotFalse($handle);
        try {
            $thrown = null;
            try {
                Json::encode(['report' => ['handle' => $handle]], JSON_UNESCAPED_SLASHES);
            } catch (\JsonException $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(\JsonException::class, $thrown);
            // RIDER-B (E-52 CARRYOF): the bake is retired — the audit door
            // and the TUI toast prepend the house lead themselves, so the
            // message must stay bare exactly like the shared ControlText
            // law (E-52): one 'phpdup: ' per rendered surface, never two.
            $message = (string) $thrown?->getMessage();
            $this->assertStringContainsString('report payload could not be encoded to JSON (', $message);
            $this->assertStringNotContainsString('phpdup:', $message, 'E-52: the refusal grammar must not bake the house prefix');
        } finally {
            fclose($handle);
        }
    }

    public function testThrowsAreSelfDocumentingAndChainTheNativeReason(): void
    {
        $handle = fopen('php://temp', 'rb');
        $this->assertNotFalse($handle);
        try {
            Json::encode($handle);
            $this->fail('expected JsonException for an unencodable resource');
        } catch (\JsonException $e) {
            $this->assertNotSame('', $e->getMessage());
            $this->assertStringContainsString('no JSON representation', $e->getMessage());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        } finally {
            fclose($handle);
        }
    }

    // ------------------------------------------------------------------
    // shell-S50: the WIRE voice — encodeWire() for identity lanes. Same
    // throwing posture as encode(), deliberately WITHOUT the substitution
    // (a U+FFFD on a digest/cache-key/dispatch-frame lane would fold
    // distinct payloads onto one fingerprint), and the native reason
    // passes through UNWRAPPED so wire callers keep their documented 400 /
    // ERR / belt grammars byte-identical.
    // ------------------------------------------------------------------

    public function testEncodeWireCleanPayloadIsByteIdenticalToNativeStrictEncode(): void
    {
        // Acceptance-3 (identity direction): routing a wire frame through
        // the venue must not move a single byte — the digest a queue
        // descriptor keeps equals the native strict frame.
        $payload = ['paths' => ['src/A.php'], 'note' => 'a/b', 'limit' => 1, 'rank' => 0.5];

        $this->assertSame(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            Json::encodeWire($payload, JSON_UNESCAPED_SLASHES)
        );
        $this->assertSame(
            json_encode($payload, JSON_THROW_ON_ERROR),
            Json::encodeWire($payload)
        );
    }

    public function testEncodeWireRefusesInvalidUtf8WithoutSubstituting(): void
    {
        // The identity-lane refusal: malformed UTF-8 is corruption to
        // REFUSE, not a record to degrade — where encode() would emit
        // U+FFFD, encodeWire() must throw with the native reason unwrapped
        // (the byte-identity direction the JobQueue/pack-key belts pin).
        $this->assertSame(
            '{"f":"src\/\ufffd1.php"}',
            Json::encode(['f' => "src/\xB1\x31.php"])
        ); // record voice substitutes (control)

        try {
            Json::encodeWire(['f' => "src/\xB1\x31.php"]);
            $this->fail('wire voice must refuse, not substitute, malformed UTF-8');
        } catch (\JsonException $e) {
            $this->assertSame('Malformed UTF-8 characters, possibly incorrectly encoded', $e->getMessage());
        }
    }

    public function testEncodeWireRefusesInfAndCyclesWithNativeUnwrappedReasons(): void
    {
        try {
            Json::encodeWire(['limit' => INF]);
            $this->fail('INF must throw through the wire voice');
        } catch (\JsonException $e) {
            $this->assertSame('Inf and NaN cannot be JSON encoded', $e->getMessage());
        }

        $cyclic = ['paths' => ['src']];
        $cyclic['mirror'] = &$cyclic;
        try {
            Json::encodeWire($cyclic);
            $this->fail('a by-ref cycle must throw through the wire voice, not partial-encode');
        } catch (\JsonException $e) {
            $this->assertSame('Recursion detected', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // sh-34: the src/ sweep that retired the last hand-rolled json_encode
    // sites. Four mined-row/plugin-note frames (Parallel\PreprocessWorker),
    // the pack-sizing and audit-document arms (Cli\AuditCommand), and the
    // serve 500 body (Cli\ServeCommand) now ride the two voices above —
    // these pins lock the byte-parity of that routing and the corrected
    // refusal grammar of the sizing arm (the one site that could actually
    // corrupt output: no throw flag, false->""->"0 B").
    // ------------------------------------------------------------------

    public function testSh34WireFramesMatchTheRetiredHandRolledFlags(): void
    {
        // The retired mined-row encoder was exactly
        // `json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)`.
        // encodeWire composes WIRE_FLAGS (throw only) with the caller's
        // UNESCAPED_SLASHES — the same set, so representative frames (slash
        // paths, UTF-8 names, floats, nested rows) must come out identical,
        // and a hostile name must throw the SAME unwrapped native reason the
        // per-file error-row grammar has always carried (roster-S23 legs and
        // the shell-S11/S12 pins stay untouched).
        $frames = [
            ['type' => 'mined', 'file' => 'src/A/B.php', 'flavor' => 'stmtseq',
             'payload' => [['hash' => 'a1b2', 'lines' => [3, 17], 'naïve' => 'a/b/c']]],
            ['type' => 'mined', 'file' => 'bin/phpdup', 'flavor' => 'idiom',
             'payload' => ['sites' => [['digest' => 'ff00', 'weight' => 0.5]], 'empty' => []]],
            ['type' => 'mined', 'file' => 'x', 'flavor' => 'calls', 'payload' => [true, null, 0]],
            ['type' => 'mined', 'file' => 'x', 'flavor' => 'literal', 'payload' => [['k' => "\u{1F600}"]]],
        ];
        foreach ($frames as $frame) {
            $this->assertSame(
                json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                Json::encodeWire($frame, JSON_UNESCAPED_SLASHES),
                'routed wire frames must be byte-identical to the retired hand-roll',
            );
        }

        $hostile = ['file' => "src/\xB1\x31.php", 'payload' => [[]]];
        try {
            json_encode($hostile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->fail('control: the hand-rolled flags must throw on malformed UTF-8');
        } catch (\JsonException $native) {
            try {
                Json::encodeWire($hostile, JSON_UNESCAPED_SLASHES);
                $this->fail('routed wire frames must refuse, not substitute');
            } catch (\JsonException $routed) {
                $this->assertSame(
                    $native->getMessage(),
                    $routed->getMessage(),
                    'the refusal reason passes through unwrapped — error-row grammar byte-identical',
                );
            }
        }

        // The plugin-note frame's retired flags were THROW|UNESCAPED_SLASHES|
        // SUBSTITUTE — exactly what the RECORD voice forces, so the routing
        // composes the same set (the E-05 substitute-never-die doctrine).
        $notes = ['Normalizer\Skip: bad \xF0\x28 message', 'plain/note'];
        $this->assertSame(
            json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            Json::encode($notes, JSON_UNESCAPED_SLASHES),
        );
    }

    public function testSh34AuditPackSizingArmThrowsInsteadOfLyingZero(): void
    {
        // THE corruption fix: the dry-run inventory sized each pack with a
        // raw encode WITHOUT JSON_THROW_ON_ERROR — a resource-bearing pack
        // collapsed to false->""->strlen 0 and the operator silently saw a
        // truthful-looking "0 B" row for a pack that could never ship. At
        // the parent commit this expectation is RED (no exception surfaces,
        // the arm prints the lie and returns); routed through the record
        // voice the same payload raises the named, self-documenting refusal.
        $command = new AuditCommand();
        $method = new \ReflectionMethod($command, 'renderPackInventory');
        $method->setAccessible(true);

        $resource = fopen('php://memory', 'rb');
        $this->assertIsResource($resource);
        try {
            $this->expectException(\JsonException::class);
            $this->expectExceptionMessage('Type is not supported');
            $method->invoke(
                $command,
                new NullOutput(),
                [['rank' => 1, 'finding_id' => 'F-1', 'body' => $resource]],
                1,
                Config::defaults(['src']),
                false,
            );
            $this->fail('the sizing arm must throw on an unencodable pack, never mint a "0 B" row');
        } finally {
            fclose($resource);
        }
    }

    public function testSh34AuditDocumentArmKeepsItsGracefulRefusalUnderTheVenue(): void
    {
        // Preservation pin (green at parent and landing): routing the audit-
        // document writer keeps the command's documented exit-1 family — a
        // loud <error> line, a false verdict, and no half-written file —
        // only the reason text moves from the last-error string to the
        // venue's self-documenting message.
        $command = new AuditCommand();
        $method = new \ReflectionMethod($command, 'writeAuditDocument');
        $method->setAccessible(true);

        $path = sys_get_temp_dir() . '/sh-34-audit-doc-' . getmypid() . '.json';
        $resource = fopen('php://memory', 'rb');
        $this->assertIsResource($resource);
        try {
            $buffer = new BufferedOutput();
            $this->assertFalse($method->invoke($command, $buffer, $path, ['body' => $resource]));
            $this->assertStringContainsString('the audit document is not JSON-encodable', $buffer->fetch());
            $this->assertFileDoesNotExist($path);
        } finally {
            fclose($resource);
            @unlink($path);
        }
    }

    public function testSh34ServeErrorBodyIsByteIdenticalThroughTheVenue(): void
    {
        // Preservation pin (green at parent and landing): the routed 500 body
        // serializes the exact same bytes as the retired hand-roll — invalid
        // UTF-8 in a hostile exception message still lands substituted, the
        // path redaction (once-S97) still runs first, and the daemon's never-
        // throws contract is carried by the venue's typed refusal feeding the
        // unchanged static fallback arm.
        $command = new ServeCommand();
        $method = new \ReflectionMethod($command, 'safeErrorBody');
        $method->setAccessible(true);

        $message = "boom \xF0\x28 inside /home/secret/deep/App.php";
        $body = $method->invoke($command, new \RuntimeException($message));

        $this->assertSame(
            json_encode(
                ['error' => 'internal server error: ' . Application::redactMessagePaths($message)],
                JSON_INVALID_UTF8_SUBSTITUTE,
            ),
            $body,
        );
    }

    public function testSh34CallSiteSourceBeltPinsTheVenueVoices(): void
    {
        // The sweep's claim is about the SHIPPED call sites, not just the
        // venue's flag math: src/ outside the venue carries zero native
        // encodes, and every routed site speaks its chosen voice — the four
        // mined-row frames on the WIRE voice (a flip to the record voice
        // would smuggle U+FFFD onto an identity lane even while data stays
        // UTF-8-screened upstream), the note frame, both audit arms and the
        // serve 500 body on the RECORD voice.
        $root = \dirname(__DIR__, 3) . '/src/';
        $texts = [
            'PreprocessWorker' => (string) file_get_contents($root . 'Parallel/PreprocessWorker.php'),
            'AuditCommand' => (string) file_get_contents($root . 'Cli/AuditCommand.php'),
            'ServeCommand' => (string) file_get_contents($root . 'Cli/ServeCommand.php'),
        ];
        foreach ($texts as $name => $text) {
            $this->assertStringNotContainsString('json_encode(', $text, $name . ' must not call the native encoder');
        }

        $this->assertSame(4, substr_count($texts['PreprocessWorker'], 'Json::encodeWire('), 'four mined-row frames on the wire voice');
        $this->assertSame(1, substr_count($texts['PreprocessWorker'], 'Json::encode('), 'the plugin-note frame on the record voice');
        $this->assertSame(2, substr_count($texts['AuditCommand'], 'Json::encode('), 'sizing arm + audit document on the record voice');
        $this->assertSame(1, substr_count($texts['ServeCommand'], 'Json::encode('), 'the 500 body on the record voice');
    }
}
