<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\UpdateCommand;

/**
 * once-S88 (php-dup-finder-once-196, NET-09) — the token-bearing
 * self:update metadata leg must STATE its TLS verification instead of
 * inheriting the wrapper default, and the two transports must mint that
 * posture from ONE source so a future loosening cannot diverge silently.
 *
 * The pins run three ways:
 *   - array shape of the shared mint (verify_peer / verify_peer_name /
 *     verify_depth / peer_name-tracking-the-url-host);
 *   - the BUILT stream context under a deliberately loosened global
 *     default (stream_context_set_default off + control) — this is the
 *     exact silent-divergence class NET-09 named: an implicit leg loses
 *     verification the moment the ambient default is loosened, an
 *     explicit leg does not;
 *   - a source census proving neither transport keeps a private copy of
 *     the ssl options (both route through the mint) and that the fetch
 *     leg still never follows redirects (the disclosure NET-09 cited
 *     as the companion defence).
 *
 * A file:// fixture drives the REAL fetchJson through the seam to show
 * the ssl section is inert on the non-http arms (the out-of-belt
 * transports keep working), mirroring UpdateCommandTransportTest's
 * seam discipline — no network group, production signature untouched.
 */
final class UpdateCommandTlsContextTest extends TestCase
{
    private const PRODUCTION_ENDPOINT = 'https://api.github.com/repos/detain/php-dup-finder/releases/latest';

    public function testSharedMintStatesVerificationForTheTokenBearingEndpoint(): void
    {
        $seam = new S88TlsSeam();

        // The production endpoint itself, re-derived through the same
        // seam the command uses (releasesApiUrl is the test seam for it).
        self::assertSame(self::PRODUCTION_ENDPOINT, $seam->callReleasesApiUrl());

        $ssl = $seam->callTlsVerificationOptions(self::PRODUCTION_ENDPOINT);

        self::assertSame(true, $ssl['verify_peer'], 'the armoured metadata leg must state peer verification, not inherit it (once-196)');
        self::assertSame(true, $ssl['verify_peer_name'], 'the peer identity must be stated too');
        self::assertSame(5, $ssl['verify_depth'], 'the download leg ceiling stays shared');
        self::assertSame(
            'api.github.com',
            $ssl['peer_name'],
            'the verification target is named AS THE URL HOST, not left to dial-time inference',
        );
    }

    public function testPeerNameTracksTheUrlHostAndLowercases(): void
    {
        $ssl = (new S88TlsSeam())->callTlsVerificationOptions('https://Updates.Example.Test/api/releases');

        self::assertSame('updates.example.test', $ssl['peer_name']);
        self::assertSame(true, $ssl['verify_peer']);
    }

    public function testHostlessOrLiteralUrlCarriesInertPeerNameOnlyWhereApplicable(): void
    {
        $seam = new S88TlsSeam();

        // file:// seam transports must not receive a fabricated identity.
        $file = $seam->callTlsVerificationOptions('file:///tmp/phpdup-s88.json');
        self::assertArrayNotHasKey('peer_name', $file);
        self::assertSame(true, $file['verify_peer']);

        // A host-literal https URL carries its literal; the option is
        // inert there (no name to match) but never absent-by-accident.
        $literal = $seam->callTlsVerificationOptions('https://127.0.0.1:9443/releases');
        self::assertSame('127.0.0.1', $literal['peer_name']);
    }

    public function testBuiltContextKeepsVerificationDespiteLoosenedGlobalDefaults(): void
    {
        $ssl = (new S88TlsSeam())->callTlsVerificationOptions(self::PRODUCTION_ENDPOINT);

        // The NET-09 divergence class itself: the ambient default is
        // loosened first, then BOTH shapes are built under it — the
        // implicit shape (what the metadata leg used to be) loses
        // verification, the explicit mint cannot.
        stream_context_set_default(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        try {
            $implicitShape = stream_context_create(['http' => ['method' => 'GET']]);
            $implicit = stream_context_get_options($implicitShape);
            self::assertArrayNotHasKey(
                'ssl',
                $implicit,
                'control: the optionless shape carries NO posture of its own — which is exactly why a '
                . 'loosened ambient default silently governed the metadata leg before once-S88',
            );

            $explicit = stream_context_get_options(stream_context_create([
                'http' => ['method' => 'GET'],
                'ssl'  => $ssl,
            ]));
            self::assertSame(true, $explicit['ssl']['verify_peer'], 'the explicit true must win over a loosened default');
            self::assertSame(true, $explicit['ssl']['verify_peer_name'], 'same for the peer name arm');
            self::assertSame(5, $explicit['ssl']['verify_depth']);
            self::assertSame('api.github.com', $explicit['ssl']['peer_name']);
        } finally {
            stream_context_set_default([]);
        }
    }

    public function testFetchJsonDialsThroughTheMintAndTheFileSeamStillFlows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 's88fetch') . '.json';
        self::assertNotFalse(file_put_contents($path, '{"tag_name":"v9.9.9"}'));
        try {
            // Real fetchJson on the production code path — the ssl
            // section is now always built; a file:// dial must stay
            // unharmed by it (status-less trusted reply).
            $result = (new S88TlsSeam())->callFetchJson('file://' . $path, []);
            self::assertNull($result['status']);
            self::assertSame(['tag_name' => 'v9.9.9'], $result['json']);
            self::assertNull($result['retryAfter']);
        } finally {
            @unlink($path);
        }
    }

    public function testBothTransportsRouteThroughTheSingleMint(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/UpdateCommand.php');
        self::assertIsString($source);

        $fetchArm   = self::sliceToNextFunction($source, 'protected function fetchJson');
        $downloadArm = self::sliceToNextFunction($source, 'protected function downloadFile');

        // One mint, two users, zero private copies: neither transport
        // may inline an ssl array again, and both must pass the URL so
        // peer_name tracks the endpoint (closes the NET-09 divergence).
        self::assertStringContainsString("'ssl' => \$this->tlsVerificationOptions(\$url)", $fetchArm);
        self::assertStringContainsString("'ssl' => \$this->tlsVerificationOptions(\$url)", $downloadArm);
        self::assertStringNotContainsString("'ssl' => [", $fetchArm);
        self::assertStringNotContainsString("'ssl' => [", $downloadArm);
        self::assertStringNotContainsString('verify_peer', $fetchArm);
        self::assertStringNotContainsString('verify_peer', $downloadArm);

        // The mint is used nowhere else in the class (the census keeps
        // it exactly the two transports).
        self::assertSame(
            3,
            substr_count($source, 'tlsVerificationOptions($url)') + substr_count($source, 'tlsVerificationOptions(string $url)'),
            'one definition + two call sites — no third dial may adopt it silently',
        );

        // Companion disclosure (NET-09): the fetch leg stays non-redirecting.
        self::assertStringContainsString("'follow_location'  => 0", $fetchArm);
        self::assertStringContainsString("'ignore_errors'    => true", $fetchArm);
    }

    /**
     * @param string $source
     * @param string $lead
     * @return string the body slice from $lead to the next function declaration
     */
    private static function sliceToNextFunction(string $source, string $lead): string
    {
        $start = strpos($source, $lead);
        self::assertIsInt($start, "expected a {$lead} declaration");
        $rest   = substr($source, $start + strlen($lead));
        $tail   = strpos($rest, "\n    protected function ");
        $public = strpos($rest, "\n    public function ");
        if ($tail === false || ($public !== false && $public < $tail)) {
            $tail = $public === false ? strlen($rest) : $public;
        }
        return substr($rest, 0, $tail);
    }
}

final class S88TlsSeam extends UpdateCommand
{
    public function callReleasesApiUrl(): string
    {
        return $this->releasesApiUrl();
    }

    /**
     * @return array<string, mixed>
     */
    public function callTlsVerificationOptions(string $url): array
    {
        return $this->tlsVerificationOptions($url);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int|null, json: array<string, mixed>|null, retryAfter: int|null}
     */
    public function callFetchJson(string $url, array $headers = []): array
    {
        return $this->fetchJson($url, $headers);
    }
}
