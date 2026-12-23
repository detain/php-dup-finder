<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\UpdateCommand;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * E-21 legs (php-dup-finder-once-060, INTEG-01): the release-asset roster
 * is shape-parsed at the read, exactly like the once-S80 tag_name/
 * published_at pair.
 *
 * The finding recorded three wrong shapes each with a CRASH voice instead
 * of the honest refusal one:
 *   - an array/int/object `browser_download_url` reached
 *     assetUrlRefusal(string $url) under strict_types as an uncaught
 *     TypeError — exit 255 plus a stack trace, outside the documented
 *     0/1/2 ladder, never rendering the door's "Nothing was fetched or
 *     written." promise (the /tmp/integ-repro.php shape: what json_decode
 *     hands back for a browser_download_url that is a JSON object);
 *   - a string (or any non-array) `assets` field made the resolution
 *     foreach emit a raw PHP Warning and degrade silently into the
 *     "asset not found" text;
 *   - a scalar asset ENTRY is inert under ?? today — it is refused too
 *     rather than silently skipped, because a poisoned list is the same
 *     upstream anomaly as a poisoned slot (fail-loud; a silently-skipped
 *     check is the defect class once-S43 refused to ship).
 *
 * Every leg drives the REAL execute() body with the transport injected as
 * a fake (E21AssetSeamCommand) — zero network, zero real downloads. The
 * corrupted-asset fixtures are built inside this test venue: hand-rolled
 * payloads, and JSON wire bodies decoded OFFLINE through the same
 * json_decode(..., true) the real transport uses, so the repro's exact
 * post-decode shapes are what the guards admit or refuse.
 *
 * Boundary pins mirror the once-S80 posture: absent keys and present-but-
 * null values keep the pre-existing null-means-absent refusals (the
 * missing-asset and missing-pair texts are unchanged policy), and
 * well-formed bytes sail through the guards to the next pre-transfer
 * refusal untouched.
 */
final class UpdateCommandAssetTest extends TestCase
{
    private const TAG = 'v9.9.9-e21';

    private ?string $scratch = null;

    protected function tearDown(): void
    {
        if ($this->scratch !== null) {
            foreach (glob($this->scratch . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->scratch);
            $this->scratch = null;
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // the /tmp/integ-repro shapes: wrong-typed browser_download_url
    // ------------------------------------------------------------------

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function malformedDownloadUrlCases(): array
    {
        return [
            'array body'  => [['nested' => 'object'], 'array'],
            'integer body' => [42, 'int'],
            'object body' => [new stdClass(), 'stdClass'],
            'float body'  => [1.5, 'float'],
            'boolean body' => [true, 'bool'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedDownloadUrlCases')]
    public function testNonStringBrowserDownloadUrlRefusesAsMalformedMetadata(mixed $poison, string $expectedType): void
    {
        // The TypeError family: before this step the poisoned slot rode
        // straight into assetUrlRefusal(string $url) and the command died
        // at exit 255 with a stack trace. Now the read itself refuses the
        // reply whole: exit 1, the shared malformed-metadata voice naming
        // the field and the observed shape honestly, the door-leg's own
        // "Nothing was fetched or written." guarantee, zero dial calls,
        // and the running phar byte-intact. The guard sits ahead of the
        // trust door, so the door text itself must never render here.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            ['name' => 'phpdup.phar', 'browser_download_url' => $poison],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'the refusal rides the documented exit ladder, never 255');
        $this->assertStringContainsString('malformed metadata', $flat, 'the graceful refusal of the acceptance');
        $this->assertStringContainsString('browser_download_url', $flat, 'the refusal names the poisoned field');
        $this->assertStringContainsString('must be a string', $flat);
        $this->assertStringContainsString('(' . $expectedType . ' given)', $flat, 'the refusal names the observed shape');
        $this->assertStringContainsString('Nothing was fetched or written.', $flat, 'the door-leg guarantee renders');
        $this->assertStringNotContainsString('not a trusted release-asset target', $flat, 'the read refuses ahead of the door');
        $this->assertStringNotContainsString('TypeError', $flat);
        $this->assertStringNotContainsString('Fatal', $flat);
        $this->assertStringNotContainsString('Downloading', $flat, 'the refusal short-circuits every transfer leg');
        $this->assertSame(0, $command->downloadCalls, 'no download leg may be dialed');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp*'), 'a malformed read leaves no temp residue');
    }

    public function testReproWireBodyDecodedOfflineRefusesThroughTheSameGuard(): void
    {
        // /tmp/integ-repro.php verbatim mechanism, OFFLINE: a release JSON
        // whose browser_download_url is a JSON object, run through the
        // real transport's decode call json_decode(..., true) — the exact
        // post-decode array shape that TypeErrored the door.
        $wire = '{"name":"phpdup.phar","browser_download_url":{"a":1}}';
        $asset = json_decode($wire, true);
        $this->assertIsArray($asset, 'decode premise: the wire object is an array after the transport decode');
        $this->assertIsArray($asset['browser_download_url'], 'repro premise: the URL slot carries an array body');

        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [$asset];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('field "browser_download_url" must be a string (array given)', $flat);
        $this->assertStringContainsString('Nothing was fetched or written.', $flat);
        $this->assertSame(0, $command->downloadCalls);
    }

    public function testPoisonedManifestSlotRefusesBeforeAnyDial(): void
    {
        // The guard rides EVERY advertised URL, not just the phar: a
        // perfectly trusted phar plus a poisoned manifest slot still
        // refuses the reply whole, ahead of the pair check and ahead of
        // any transfer.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            ['name' => 'phpdup.phar', 'browser_download_url' => 'file:///tmp/never-dialed.phar'],
            ['name' => 'phpdup.release.json', 'browser_download_url' => ['s3://attacked/bucket']],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('browser_download_url', $flat);
        $this->assertStringContainsString('Nothing was fetched or written.', $flat);
        $this->assertStringNotContainsString('no signed manifest', $flat, 'the read refuses ahead of the pair check');
        $this->assertSame(0, $command->downloadCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testPoisonedUrlOnUnrelatedAssetRefusesTheReplyWhole(): void
    {
        // Parse-at-the-read, not filter-what-matches: a wrong-typed URL on
        // an asset this client never downloads (source.zip) is still a
        // lying reply — refused whole ahead of the door rather than
        // silently dropped because its name does not match.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            ['name' => 'source.zip', 'browser_download_url' => 7],
            ['name' => 'phpdup.phar', 'browser_download_url' => 'file:///tmp/never-dialed.phar'],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('(int given)', $flat);
        $this->assertStringContainsString('Nothing was fetched or written.', $flat);
        $this->assertSame(0, $command->downloadCalls);
    }

    // ------------------------------------------------------------------
    // the string-assets shape: raw Warning replaced by the honest voice
    // ------------------------------------------------------------------

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function malformedAssetsCases(): array
    {
        return [
            'string body'  => ['phpdup.phar', 'string'],
            'integer body' => [42, 'int'],
            'boolean body' => [true, 'bool'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedAssetsCases')]
    public function testNonArrayAssetsRefusesAsMalformedNotSilentDegradation(mixed $poison, string $expectedType): void
    {
        // Before the guard a string `assets` emitted a raw PHP Warning
        // from the foreach and fell through to the "Asset phpdup.phar not
        // found" text — warning noise masking a lying reply as an honest
        // missing-asset story. Now the roster slot refuses whole, through
        // the malformed voice, with the not-found degradation never
        // rendered.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = $poison;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('field "assets" must be an array (' . $expectedType . ' given)', $flat);
        $this->assertStringContainsString('Nothing was fetched or written.', $flat);
        $this->assertStringNotContainsString('not found in release', $flat, 'the warning-noise degradation must not render');
        $this->assertStringNotContainsString('foreach()', $flat, 'zero raw PHP warning noise');
        $this->assertStringNotContainsString('TypeError', $flat);
        $this->assertSame(0, $command->downloadCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function malformedAssetEntryCases(): array
    {
        return [
            'string entry' => ['phpdup.phar', 'string'],
            'integer entry' => [42, 'int'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedAssetEntryCases')]
    public function testScalarAssetEntryRefusesLoudNotSilentlySkipped(mixed $entry, string $expectedType): void
    {
        // The finding verified a scalar entry is inert under ?? (it never
        // crashes). It is refused anyway: an entries list carrying raw
        // scalars is the same anomaly class, and the guard silently
        // skipping it would be the defect once-S43 refused to ship —
        // refusing the reply whole is the loud voice the doctrine names.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            $entry,
            ['name' => 'phpdup.phar', 'browser_download_url' => 'file:///tmp/never-dialed.phar'],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('field "assets[]" must be an array (' . $expectedType . ' given)', $flat);
        $this->assertStringContainsString('Nothing was fetched or written.', $flat);
        $this->assertStringNotContainsString('not found in release', $flat, 'the poisoned list refuses, never degrades');
        $this->assertSame(0, $command->downloadCalls);
    }

    // ------------------------------------------------------------------
    // boundary pins: absent/null keep the pre-existing degrade policy,
    // well-formed bytes keep the pre-existing downstream refusals
    // ------------------------------------------------------------------

    public function testNullBrowserDownloadUrlKeepsTheAbsentSemantics(): void
    {
        // Present-but-null coalesces through ?? to the same null-means-
        // absent policy as a missing key — pinning the exact boundary
        // between the degrade (absent or null) and the refusal (present
        // with a wrong-shaped body), mirroring the once-S80 null pin.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            ['name' => 'phpdup.phar', 'browser_download_url' => null],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('malformed metadata', $flat, 'null is the existing fallback, never a new refusal');
        $this->assertStringContainsString('not found in release ' . self::TAG, $flat);
        $this->assertSame(0, $command->downloadCalls);
    }

    public function testMissingBrowserDownloadUrlKeyKeepsTheAbsentSemantics(): void
    {
        // An asset object without the URL key at all is the well-formed
        // shape the policy already answers: the phar-not-found refusal,
        // untouched by the guard.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            ['name' => 'phpdup.phar'],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('not found in release ' . self::TAG, $flat);
        $this->assertSame(0, $command->downloadCalls);
    }

    public function testWellFormedAssetsSailThroughTheGuardsToTheNextRefusal(): void
    {
        // Positive control: the guards must not widen. A well-formed
        // phar asset (trusted through the test door seam) with no
        // manifest pair still lands on the PRE-EXISTING fail-closed pair
        // refusal, byte-for-byte the old voice, zero malformed-metadata
        // text, zero dial calls.
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = [
            ['name' => 'phpdup.phar', 'browser_download_url' => 'file:///tmp/never-dialed.phar'],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('Release carries no signed manifest', $flat, 'the pre-existing pair refusal is unchanged');
        $this->assertSame(0, $command->downloadCalls);
    }

    public function testEmptyAndNullAssetsRosterKeepThePreExistingRefusal(): void
    {
        // The two historically-valid roster shapes — an empty list and an
        // explicit null — coalesce past the is_array guard into the same
        // "not found" text they always produced (the empty-array case is
        // what testMissingPharAssetNamesTheTagAndRefuses pins in
        // UpdateCommandTest; this pins the null sibling without touching
        // that file).
        $command = $this->seamCommand();
        $command->releasePayload['assets'] = null;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('not found in release ' . self::TAG, $flat);
        $this->assertSame(0, $command->downloadCalls);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * Build the harness: the REAL execute() body over an injected trusted
     * 2xx reply (the once-S80/once-S99 fake-transport idiom), running
     * version '0.0.0' against a v9.9.9 tag so the target gate always
     * proceeds, and a scratch fake phar so "nothing was written" is
     * observable as byte equality, not inferred from silence.
     */
    private function seamCommand(): E21AssetSeamCommand
    {
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');

        $command = new E21AssetSeamCommand();
        $command->fakePharPath  = $this->fakePharPath();
        $command->versionValue  = '0.0.0';
        $command->releasePayload = [
            'tag_name'     => self::TAG,
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [],
        ];
        return $command;
    }

    private function scratchDir(): string
    {
        if ($this->scratch === null) {
            $this->scratch = sys_get_temp_dir() . '/phpdup-e21-' . bin2hex(random_bytes(6));
            mkdir($this->scratch, 0700);
        }
        return $this->scratch;
    }

    /** @return list<string> */
    private function scratchGlob(string $pattern): array
    {
        return glob($this->scratchDir() . '/' . $pattern) ?: [];
    }

    private function fakePharPath(): string
    {
        return $this->scratchDir() . '/phpdup-running.phar';
    }

    private static function flatten(string $messages): string
    {
        return (string)preg_replace('/\s+/', ' ', $messages);
    }
}

/**
 * E-21 harness (mirrors the S99UpdateCommand fake-transport idiom): the
 * release reply is injected, never dialed; file:// asset URLs pass the
 * test door seam so well-formed roster shapes reach the downstream
 * pre-existing refusals; every downloadFile call is counted so the
 * short-circuit promise is observable, not inferred from absence of
 * output (it must never be reached — every leg here refuses at the read
 * or at the pair check, both ahead of any dial).
 */
class E21AssetSeamCommand extends UpdateCommand
{
    public string $fakePharPath = '';

    public string $versionValue = '0.0.0';

    /** @var array<string, mixed>|null injected trusted 2xx reply */
    public ?array $releasePayload = null;

    public int $downloadCalls = 0;

    #[\Override]
    protected function runningPharPath(): string
    {
        return $this->fakePharPath;
    }

    #[\Override]
    protected function runningVersion(): string
    {
        return $this->versionValue;
    }

    #[\Override]
    protected function releasesApiUrl(): string
    {
        return '';
    }

    #[\Override]
    protected function githubToken(): string
    {
        return '';
    }

    #[\Override]
    protected function fetchJson(string $url, array $headers): array
    {
        return ['status' => 200, 'json' => $this->releasePayload, 'retryAfter' => null];
    }

    /** once-S44 test seam (see S99UpdateCommand): file:// passes, the REAL grammar judges all else. */
    #[\Override]
    protected function assetUrlRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') ? null : parent::assetUrlRefusal($url);
    }

    #[\Override]
    protected function downloadFile(string $url, string $dest, SymfonyStyle $io): bool
    {
        $this->downloadCalls++;
        return false;
    }
}
