<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\UpdateCommand;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\AtomicWriteResult;
use Phpdup\Util\Version;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * shell-S36 legs: honest download completion over stream seams + the real
 * execute() download-caller leg (mock file:// transport only).
 *
 * once-S91 legs (php-dup-finder-once-114): the metadata transport is honest
 * about HTTP status (401/403/404/5xx/204/301 surfaced, never decoded as a
 * release payload, Retry-After reported) — driven end to end through the
 * REAL fetchJson against a forked loopback HTTP server; the declared-length
 * enforcement is pinned over a real reply, not just a hand-passed bound; the
 * missing-asset arm carries its positive pin (once-S12 r1 LOW-1); and the
 * previous phar is kept as a backup until the post-install check passes.
 *
 * once-S05 legs (php-dup-finder-once-005, fail-closed integrity rebuild):
 * signed release manifest + tag binding + artifact hash pinned to the
 * manifest (never to the same-response sha256 sidecar), placeholder-key
 * REFUSAL, raw-vs-base64 key-form agreement with the release.yml signing
 * formula, the confined --dev-allow-unsigned banner, and the offline
 * --verify-* round-trip code path the CI gate drives (exit 0 good /
 * exit 1 tamper).
 *
 * once-S99 legs (php-dup-finder-once-124): target selection is honest —
 * the dead --pre flag is gone (pin: the option does not exist and no
 * output ever promises it again), a pre-release-shaped reply refuses
 * (exit 1), an older target refuses with exit 2 naming both versions,
 * an equal target is an exit-0 "already up to date" no-op, an
 * uncomparable tag skips the gate while the manifest legs still decide,
 * and the whole matrix runs through the REAL execute() body with the
 * transport injected as a fake (S99UpdateCommand) — plus one leg over
 * the forked loopback server with the REAL transport.
 *
 * once-S38 legs (php-dup-finder-once-062): --out installs through a real
 * same-directory temp + final rename. Forced rename failure (directory
 * squatting the destination) must unlink the temp — no *.phar.* residue
 * in the /tmp mirror; a read-only target dir refuses with zero residue;
 * and a positive control proves the atomic rename completes, so the two
 * failure legs cannot pass on a globally broken rename. All legs drive
 * the mocked file:// transport under scratch — `phpdup update` is never
 * run against this checkout.
 *
 * once-S80 legs (php-dup-finder-once-186): the release-metadata read is
 * shape-guarded — a present-but-non-string tag_name/published_at (the
 * finding's array-body scenario, and the wider scalar family) refuses
 * gracefully as malformed metadata (exit 1) ahead of every string
 * consumer, closing the strict_types TypeError and array-to-string
 * family; absent/null fields keep their pre-existing 'unknown' fallbacks.
 *
 * shell-S38 legs (php-dup-finder-shell-039): the --output target is a write
 * sink ONLY at rename time. A manifest-leg refusal with a PRE-EXISTING
 * target leaves the user's bytes intact (file_get_contents equality); the
 * verified bytes land over an old copy on the success path; and a source
 * belt keeps the pre-fix `$tmpFile = $outPath ?? ...` clobber shape (and
 * any non-rename write onto $outPath) from returning. Cross-device rename
 * is unreachable by construction — the temp is same-directory (once-S38),
 * so there is no EXDEV fallback to exercise and no mount is faked; the
 * move-failure refusal that pins the fallback decision is the once-S38
 * dir-squat leg above (target untouched, zero residue).
 *
 * once-S102 legs (php-dup-finder-once-215): both landing legs re-home
 * through the ONE atomic venue (Util\AtomicFileWriter) behind a new
 * protected seam, publishStagedPhar() — the seam doubles as the injection
 * dial: a pre-publish crash leaves the old phar byte-intact, the Windows
 * rename-locked refusal is unit-pinned (off-Linux runtime unverifiable —
 * the raiser's own disclosed posture), the backup is a copy with its own
 * refusal branch, a refused publish leaves the old bytes standing, and a
 * refused RESTORE still leaves the good bytes on disk for the printed
 * manual-recovery move. Source belts keep the dead inline shapes (the
 * '@rename($tmpFile, $outPath)' leg, the post-rename chmod, the
 * rename-away backup sentence) from returning; the venue's genuine
 * LEG_PUBLISH record shape is proven by a direct real-filesystem call.
 */
final class UpdateCommandTest extends TestCase
{
    /** Raw-string key exactly as .github/workflows/release.yml would sign with it. */
    private const RAW_KEY = 'once-s05-raw-key-Zm9vYmFy (never base64-decoded either side)';

    private const TAG = 'v9.9.9-s05';

    private const KEY_ENV = 'PHPDUP_UPDATE_VERIFICATION_KEY';

    private ?string $s36Scratch = null;

    protected function tearDown(): void
    {
        putenv(self::KEY_ENV);
        unset($_ENV[self::KEY_ENV], $_SERVER[self::KEY_ENV]);
        if ($this->s36Scratch !== null) {
            // once-S38 legs add mirror subdirectories (one deliberately
            // read-only, one with the destination squatted by a directory):
            // lift modes, sweep one level deep, then remove all.
            foreach (glob($this->s36Scratch . '/*') ?: [] as $f) {
                if (is_dir($f)) {
                    @chmod($f, 0700);
                    foreach (glob($f . '/*') ?: [] as $inner) {
                        @unlink($inner);
                    }
                    @rmdir($f);
                    continue;
                }
                @unlink($f);
            }
            @rmdir($this->s36Scratch);
            $this->s36Scratch = null;
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // once-S05 — signed-manifest verification through the REAL code path
    // ------------------------------------------------------------------

    public function testGoodSignedReleaseInstallsThroughRealVerifyPath(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);
        $messages = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertSame(1, $command->realVerifyCalls, 'real HMAC primitive must run exactly once');
        $this->assertStringContainsString('Manifest HMAC-SHA256', $messages);
        $this->assertStringContainsString('verified', $messages);
        $this->assertStringContainsString('pinned to the signed manifest', $messages);
        $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact));
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testTamperedArtifactRefusedAgainstManifestPin(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        // Tamper AFTER signing: the manifest pins the pristine hash, the
        // served bytes no longer match — the classic release-bucket swap.
        file_put_contents($artifact, (string)file_get_contents($artifact) . "\nTAMPERED");

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('SHA-256 does not match the signed manifest', $output->fetch());
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT', 'tampered bytes must never hot-swap');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testSameResponseChecksumAssetIsNoLongerTrusted(): void
    {
        // The release response carries a sha256 sidecar with a WRONG value.
        // The old flow could fall back to it; the once-S05 flow ignores it
        // entirely and pins only what the signed manifest says — so the
        // install succeeds (manifest is authoritative) and, conversely, the
        // sidecar can never be the reason an install passes.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $sidecar = $this->scratchFile('remote.phar.sha256');
        file_put_contents($sidecar, str_repeat('d', 64));

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->releasePayload['assets'][] = [
            'name' => 'phpdup.phar.sha256',
            'browser_download_url' => 'file://' . $sidecar,
        ];

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(0, $exit, 'a mismatched same-response sidecar must not affect the outcome');
        $this->assertStringNotContainsString('Verifying checksum', $output->fetch(), 'the legacy checksum-fallback section is gone');
        $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact));
    }

    public function testPlaceholderKeyRefusesInsteadOfPassing(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        // keyOverride stays null and no env key is set → resolved key is the
        // shipped VERIFICATION_KEY placeholder → hard refusal BEFORE transfer.
        $this->assertTrue($command->keyIsPlaceholder());

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);
        $messages = $output->fetch();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('placeholder', $messages);
        $this->assertStringContainsString('VERIFICATION_KEY', $messages);
        $this->assertSame(0, $command->realVerifyCalls, 'nothing may verify with the placeholder');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'), 'refusal must happen before any download residue');
    }

    public function testPlaceholderKeyVerifyPrimitiveRefusesDirectly(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);

        // Even when driven straight (offline-style call sites), the real
        // verifySignature must REFUSE with the placeholder — never pass.
        $this->assertFalse($command->verifyDirect($manifest, trim((string)file_get_contents($sig))));

        // Fix r1 M-1(i): the pair above passes the assertFalse even with the
        // :848 placeholder arm deleted (plain HMAC mismatch). This second
        // pair is signed UNDER the publicly-known placeholder string itself —
        // the known-plaintext shape — so the raw HMAC MATCHES and only the
        // arm can refuse it. Deleting the `=== self::VERIFICATION_KEY_PLACEHOLDER`
        // check flips this assert red.
        [$plainTextManifest, $plainTextSig] = $this->makeSignedManifestPair(
            $artifact,
            'v0.0.0-known-plaintext',
            UpdateCommand::VERIFICATION_KEY_PLACEHOLDER,
        );
        $sigBytes = trim((string)file_get_contents($plainTextSig));
        $this->assertSame(
            $sigBytes,
            hash_hmac_file('sha256', $plainTextManifest, UpdateCommand::VERIFICATION_KEY_PLACEHOLDER),
            'fixture sanity: the pair must HMAC-match under the placeholder key, '
            . 'otherwise the arm below is not what refuses it (vacuity guard)',
        );
        $this->assertFalse(
            $command->verifyDirect($plainTextManifest, $sigBytes),
            'a signature that HMAC-matches under the committed placeholder string must still REFUSE',
        );
    }

    public function testRawKeyFormMatchesSigningFormulaBothSides(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $this->assertTrue(
            $command->verifyDirect($manifest, trim((string)file_get_contents($sig))),
            'raw-string key on both sides must agree (release.yml formula)',
        );
    }

    public function testBase64DecodedKeySignatureIsRefused(): void
    {
        // Old release.yml signed with base64_decode(secret) while the client
        // verified with the raw constant — the forms could never agree. Pin
        // that this lane's raw/raw contract stays broken against the old
        // one-sided decode.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, base64_decode(self::RAW_KEY, true) ?: 'x');

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not verify', $output->fetch());
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testEnvOverrideSuppliesRawKey(): void
    {
        // Exactly what the roundtrip-verify job in release.yml does: set the
        // env key, no rebuild, verification uses it raw.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);

        $command = $this->s05Command($artifact, $manifest, $sig);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('pinned to the signed manifest', $output->fetch());
    }

    // ------------------------------------------------------------------
    // once-S101 — the env key override announces itself (once-213/REL-06)
    // ------------------------------------------------------------------

    public function testEnvKeyOverridePrintsLoudNoticeAtEntry(): void
    {
        // The override used to be silent: a CI box and a dev box could
        // disagree about what verified while the bytes claimed success.
        // The banner rides the execute() entry chokepoint — the offline
        // route proves it fires even on the path that skips the phar guard.
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);
        $messages = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString(
            '*** ' . self::KEY_ENV . ' IS SET — COMPILED VERIFICATION KEY OVERRIDDEN ***',
            $messages,
        );
        $this->assertStringContainsString('not the key compiled into this build', $messages);
        $this->assertLessThan(
            (int)strpos($messages, 'Offline verification passed'),
            (int)strpos($messages, 'COMPILED VERIFICATION KEY OVERRIDDEN'),
            'the notice must precede the work it qualifies',
        );
    }

    public function testEnvKeyOverrideNoticeLandsOnErrorStream(): void
    {
        // Same convention as --dev-allow-unsigned: in-band styled lines plus
        // a raw mirror on the error stream when one is reachable.
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $stderr = new BufferedOutput();
        $output = new S05ConsoleOutput($stderr);
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);

        $this->assertSame(0, $exit);
        $errorStream = $stderr->fetch();
        $this->assertStringContainsString(
            '*** ' . self::KEY_ENV . ' IS SET — COMPILED VERIFICATION KEY OVERRIDDEN ***',
            $errorStream,
            'the override notice must hit the error stream, not only the in-band output',
        );
        $this->assertStringNotContainsString('<', $errorStream, 'stderr lines are raw, no markup tags leak');
        $this->assertStringContainsString('COMPILED VERIFICATION KEY OVERRIDDEN', $output->fetch());
    }

    public function testEnvKeyEqualToCompiledKeyStaysSilent(): void
    {
        // An override that merely repeats the compiled constant masks
        // nothing — the banner must not fire.
        putenv(self::KEY_ENV . '=' . UpdateCommand::VERIFICATION_KEY_PLACEHOLDER);
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);
        $messages = $output->fetch();

        $this->assertSame(1, $exit, 'env placeholder key cannot verify a RAW_KEY signature — refusal expected');
        $this->assertStringNotContainsString('OVERRIDDEN', $messages);
    }

    public function testNoEnvKeyStaysSilent(): void
    {
        // Zero-move belt: with no override set, the entry path must say
        // nothing about the env var.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);

        $this->assertStringNotContainsString(self::KEY_ENV, $output->fetch());
    }

    public function testManifestTagMismatchRefused(): void
    {
        // A signed manifest for another tag must not be replayed onto this
        // release: the tag is bound against the API metadata response.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, 'v0.0.0-evil', self::RAW_KEY);

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('pinned to tag v0.0.0-evil', $output->fetch());
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testMissingManifestAssetsRefuseInstall(): void
    {
        $artifact = $this->makeArtifact();
        $command = $this->s05Command($artifact, null, null);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);
        $messages = $output->fetch();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no signed manifest', $messages);
        $this->assertStringContainsString('--dev-allow-unsigned', $messages, 'the refusal must name the only (loud, dev) way through');
        $this->assertSame(0, $command->realVerifyCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'), 'the guard runs before any transfer');
    }

    public function testReleaseManifestDownloadFailureAbortsInstall(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->failManifestDownload = true;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Download of release manifest failed.', $output->fetch());
        $this->assertSame(0, $command->realVerifyCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testMalformedSignatureFileRefused(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        file_put_contents($sig, 'deadbeef-not-hex-at-all');

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Signature file is malformed', $output->fetch());
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testSignedButUnparseableManifestRefused(): void
    {
        // Signature math may PASS while the envelope is garbage: the parser
        // must still refuse — the manifest never reaches install logic in a
        // half-trusted shape (parse, don't validate downstream).
        $artifact = $this->makeArtifact();
        $manifest = $this->scratchFile('garbage.release.json');
        file_put_contents($manifest, "this is not json {\n");
        $sig = $manifest . '.sig';
        file_put_contents($sig, hash_hmac_file('sha256', $manifest, self::RAW_KEY));

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not valid JSON', $output->fetch());
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    // ------------------------------------------------------------------
    // once-S05 — --dev-allow-unsigned (the confined funnel)
    // ------------------------------------------------------------------

    public function testAllowUnsignedFlagIsGone(): void
    {
        $definition = (new UpdateCommand())->getDefinition();
        $this->assertFalse($definition->hasOption('allow-unsigned'), 'bare --allow-unsigned must no longer exist');
        $this->assertTrue($definition->hasOption('dev-allow-unsigned'));
        $this->assertStringContainsString('DEV ONLY', (string)$definition->getOption('dev-allow-unsigned')->getDescription());
    }

    public function testDevAllowUnsignedInstallsWithLoudBanner(): void
    {
        $artifact = $this->makeArtifact();
        // No manifest/sig assets AND placeholder key — dev mode must still
        // install (that is its whole, loudly-disclosed purpose) — and say so.
        $command = $this->s05Command($artifact, null, null);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);
        $messages = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('INSTALLING WITHOUT INTEGRITY VERIFICATION', $messages);
        $this->assertStringContainsString('UNVERIFIED', $messages);
        $this->assertSame(0, $command->realVerifyCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact));
    }

    public function testDevAllowUnsignedBannerLandsOnErrorStream(): void
    {
        // Fix r1 L-2: the acceptance says "loud stderr" — the existing banner
        // test drives a plain BufferedOutput, so only the in-band half is
        // asserted there. This pin drives a ConsoleOutputInterface double and
        // asserts the banner is written to the ERROR stream as well; deleting
        // the ConsoleOutputInterface branch in devUnsignedBanner flips it red.
        $artifact = $this->makeArtifact();
        $command = $this->s05Command($artifact, null, null);

        $stderr = new BufferedOutput();
        $output = new S05ConsoleOutput($stderr);
        $exit = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);

        $this->assertSame(0, $exit);

        $errorStream = $stderr->fetch();
        $this->assertStringContainsString(
            '*** --dev-allow-unsigned: INSTALLING WITHOUT INTEGRITY VERIFICATION ***',
            $errorStream,
            'the banner must hit the error stream, not only the in-band output',
        );
        $this->assertStringContainsString('never for production installs', $errorStream);
        $this->assertStringNotContainsString('<', $errorStream, 'stderr lines are raw, no markup tags leak');

        // The in-band half is still present (S05ConsoleOutput is itself a
        // BufferedOutput; SymfonyStyle writes go to its main buffer).
        $this->assertStringContainsString('INSTALLING WITHOUT INTEGRITY VERIFICATION', $output->fetch());
    }

    // ------------------------------------------------------------------
    // once-S05 — offline --verify-* mode (CI round-trip code path)
    // ------------------------------------------------------------------

    public function testOfflineVerifyGoodArtifactExitsZero(): void
    {
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        // Plain command: offline mode runs before the phar guard, so a source
        // tree (phpunit context, Phar::running() === '') is enough.
        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);
        $messages = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Offline verification passed', $messages);
        $this->assertStringContainsString('not bound to a live release', $messages, 'offline mode must disclose the unbound tag');
    }

    public function testOfflineVerifyTamperedArtifactExitsOne(): void
    {
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        file_put_contents($artifact, (string)file_get_contents($artifact) . "\nTAMPERED");

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);

        $this->assertSame(1, $exit, 'tamper after signing must exit 1 (round-trip gate leg)');
        $this->assertStringContainsString('SHA-256 does not match the signed manifest', $output->fetch());
    }

    public function testOfflineVerifyPlaceholderKeyExitsOne(): void
    {
        // No env key: the third round-trip leg — placeholder must REFUSE.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);

        $this->assertSame(1, $exit);
        $messages = $output->fetch();
        $this->assertStringContainsString('placeholder', $messages);
        $this->assertStringContainsString('VERIFICATION_KEY', $messages);
    }

    public function testOfflineVerifyRequiresAllThreeOptions(): void
    {
        $artifact = $this->makeArtifact();
        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput(['--verify-artifact' => $artifact]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('together', $output->fetch());
    }

    /**
     * Fix r1 M-1(ii): the four post-HMAC validateManifest arms. Each case is
     * a manifest signed with the REAL key (the HMAC leg PASSES — the refusal
     * must come from the arm itself, never from a signature mismatch), then
     * driven through the offline --verify-* path exactly as release.yml's
     * round-trip job does. Deleting any single arm lets its case fall
     * through to a different message or exit 0 — flipping that case red.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function malformedSignedManifestCases(): array
    {
        return [
            'schema arm'  => [['schema' => 2], 'schema 2 is not supported'],
            'file arm'    => [['file' => 'phpdup.evil.phar'], 'unexpected artifact: phpdup.evil.phar'],
            'tag arm'     => [['tag' => ''], 'carries no tag'],
            'sha arm'     => [['sha256' => 'nothex'], 'no well-formed sha256'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedSignedManifestCases')]
    public function testOfflineVerifyMalformedSignedManifestExitsOne(array $fieldOverrides, string $expectedMessage): void
    {
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY, $fieldOverrides);

        // Positive control: the envelope is genuinely HMAC-valid under
        // RAW_KEY — so any refusal below is the arm, not the signature.
        $this->assertSame(
            trim((string)file_get_contents($sig)),
            hash_hmac_file('sha256', $manifest, self::RAW_KEY),
        );

        $command = new UpdateCommand();
        $app = new Application('phpdup', '0.0.0');
        $app->add($command);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([
            '--verify-artifact' => $artifact,
            '--verify-manifest' => $manifest,
            '--verify-signature' => $sig,
        ]), $output);

        $this->assertSame(1, $exit, 'malformed signed manifest (' . $expectedMessage . ') must exit 1');
        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch(),
            'each validateManifest arm must speak its own distinct message',
        );
    }

    // ------------------------------------------------------------------
    // once-S05 — dry-run honesty (reports, never verifies, never writes)
    // ------------------------------------------------------------------

    public function testDryRunReportsPlaceholderAndMissingAssets(): void
    {
        $artifact = $this->makeArtifact();
        $command = $this->s05Command($artifact, null, null);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput(['--dry-run' => true]), $output);
        $messages = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('PLACEHOLDER', $messages);
        $this->assertStringContainsString('MISSING', $messages);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testDryRunKeyLineDisclosesEnvOverride(): void
    {
        // once-S101: the dry-run asset table must not claim 'configured'
        // without disclosing the configured key came from the env, not
        // from this build.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        putenv(self::KEY_ENV . '=' . self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput(['--dry-run' => true]), $output);
        $messages = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString(
            'COMPILED VERIFICATION KEY OVERRIDDEN',
            $messages,
            'the entry banner fires on the dry-run route too',
        );
        $this->assertStringContainsString('configured (raw-string form)', $messages);
        $this->assertStringContainsString(
            '[via ' . self::KEY_ENV . ' override — compiled key masked]',
            $messages,
        );
    }

    // ------------------------------------------------------------------
    // shell-S36 — honest download completion (php-dup-finder-shell-017)
    // ------------------------------------------------------------------

    public function testReadFailureBeforeEofFailsDownload(): void
    {
        S36FalseReadStream::$nextPayload = str_repeat('a', 600);
        $in = self::openWrapper('s36-false-read://x');
        $dest = $this->scratchFile('torn.bin');
        $out = $this->openOut($dest);
        $io = $this->style($buffer);

        $result = (new TestUpdateCommand(TestUpdateCommand::MODE_S36))->pipe($in, $out, null, $io);
        fclose($in);

        $this->assertFalse($result, 'fread === false before EOF must fail the download');
        $this->assertStringContainsString('read failed before end of stream', $buffer->fetch());
        // Torn partial bytes may linger; the caller unlinks $dest. Success is never claimed.
        $this->assertLessThan(1000, strlen((string)file_get_contents($dest)));
    }

    public function testStalledEmptyReadFailsDownloadWithoutSpinning(): void
    {
        $in = self::openWrapper('s36-stalled-read://x');
        $out = $this->openOut($this->scratchFile('stall.bin'));
        $io = $this->style($buffer);
        $start = microtime(true);

        $result = (new TestUpdateCommand(TestUpdateCommand::MODE_S36))->pipe($in, $out, null, $io);
        fclose($in);

        $this->assertFalse($result, 'a stalled empty read must fail, not loop forever');
        $this->assertLessThan(5.0, microtime(true) - $start, 'stall detection must be immediate');
        $this->assertStringContainsString('read failed before end of stream', $buffer->fetch());
    }

    public function testContentLengthMismatchFailsDownload(): void
    {
        $in = $this->tempStream(str_repeat('b', 500));
        $out = $this->openOut($this->scratchFile('cl.bin'));
        $io = $this->style($buffer);

        $result = (new TestUpdateCommand(TestUpdateCommand::MODE_S36))->pipe($in, $out, 1000, $io);
        fclose($in);

        $this->assertFalse($result);
        $messages = $buffer->fetch();
        $this->assertStringContainsString('Download incomplete', $messages);
        $this->assertStringContainsString('expected 1,000 bytes, received 500', $messages);
    }

    public function testPartialWriteFailsDownload(): void
    {
        // Non-blocking unix socketpair with a shrunken send buffer and no
        // reader: once full, fwrite() accepts fewer bytes than given — the
        // real short-write shape fwrite can exhibit on a stalling sink.
        // Pinned lane choice (shell-S36): refuse, do NOT resume-loop.
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair unavailable');
        }
        [$reader, $writer] = $pair;
        $sock = socket_import_stream($writer);
        if ($sock !== false) {
            @socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 4096);
        }
        stream_set_blocking($writer, false);
        $filler = str_repeat('x', 65536);
        for ($i = 0; $i < 50; $i++) {
            if (@fwrite($writer, $filler) === 0) {
                break; // send buffer is full
            }
        }

        $in = $this->tempStream($filler);
        $io = $this->style($buffer);

        $result = (new TestUpdateCommand(TestUpdateCommand::MODE_S36))->pipe($in, $writer, null, $io);
        fclose($in);
        fclose($reader);
        // $writer was closed by pipeStream itself.

        $this->assertFalse($result, 'a short fwrite (< chunk length) must fail the download');
        $this->assertStringContainsString('could not write all received bytes', $buffer->fetch());
    }

    public function testHappyPathWritesExactBytesWithProgress(): void
    {
        $payload = str_repeat('c', 131072); // two 64 KiB reads -> a 50 % tick
        $in = $this->tempStream($payload);
        $dest = $this->scratchFile('happy.bin');
        $out = $this->openOut($dest);
        $io = $this->style($buffer);

        $result = (new TestUpdateCommand(TestUpdateCommand::MODE_S36))->pipe($in, $out, 131072, $io);
        fclose($in);

        $this->assertTrue($result);
        $this->assertSame($payload, file_get_contents($dest), 'happy-path bytes unchanged');
        $messages = $buffer->fetch();
        $this->assertStringContainsString('50%', $messages, 'progress reporting kept');
        $this->assertStringContainsString('/ 131,072', $messages);
    }

    public function testFlushFailureFailsDownload(): void
    {
        // Destination sink whose stream_flush returns false while every
        // fwrite succeeds — the deferred write-error shape the final
        // flush/close guard exists to catch. (The fclose half of that
        // guard is seam-unreachable by PHP wrapper semantics: fclose()
        // reports true even when stream_close fails; see the best-effort
        // note on the guard in UpdateCommand::pipeStream.)
        $in = $this->tempStream(str_repeat('d', 500));
        $out = self::openWriteWrapper('s36-failing-flush://out.bin');
        $io = $this->style($buffer);

        $result = (new TestUpdateCommand(TestUpdateCommand::MODE_S36))->pipe($in, $out, null, $io);
        fclose($in); // $out was closed by pipeStream itself — never fclose twice

        $this->assertFalse($result, 'a failing flush must fail the download');
        $this->assertStringContainsString('could not flush the downloaded file to disk', $buffer->fetch());
    }

    public function testTornDownloadRefusesSignatureAndHotSwap(): void
    {
        $command = $this->s36Command(failPharDownload: true);
        $output = new BufferedOutput();

        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Download of phar failed.', $output->fetch());
        $this->assertSame(0, $command->verifySignatureCalls, 'signature check must not run on a torn download');
        $this->assertSame(
            'OLD-PHAR-CONTENT',
            file_get_contents($this->fakePharPath()),
            'the running (fake) phar must never be renamed onto a torn download',
        );
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testSignatureDownloadFailureAbortsInstall(): void
    {
        $command = $this->s36Command(failSigDownload: true);
        $output = new BufferedOutput();

        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Download of signature file failed.', $output->fetch());
        $this->assertSame(0, $command->verifySignatureCalls);
        $this->assertSame('OLD-PHAR-CONTENT', file_get_contents($this->fakePharPath()));
        $this->assertSame([], $this->scratchGlob('*.tmp.*'), 'downloaded phar must be discarded');
    }

    public function testRealTransportHappyPathHotSwapsViaMockFileServer(): void
    {
        // Mock transport only: file:// URLs backed by scratch files. Never
        // point this at the network or at the checkout's own binaries.
        $command = $this->s36Command();
        $output = new BufferedOutput();

        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $command->verifySignatureCalls);
        $this->assertStringContainsString('verified', $output->fetch());
        $this->assertStringContainsString(
            'NEW-PHAR-BYTES',
            file_get_contents($this->fakePharPath()),
            'hot-swap replaces the phar only after a complete download',
        );
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
        $this->assertSame([], $this->scratchGlob('*.backup.*'));
    }

    // ------------------------------------------------------------------
    // once-S91 — status-honest metadata transport (php-dup-finder-once-114)
    // ------------------------------------------------------------------

    /**
     * The whole finding in one table: api.github.com answers EVERY failure
     * with a JSON *error body*, and the old status-blind leg handed those
     * bodies to the release logic — the once-S12 r1 probe watched a live
     * rate-limit reply surface as "Asset phpdup.phar not found in release
     * unknown". Each case drives the REAL fetchJson + REAL execute() against
     * a forked loopback HTTP server on an ephemeral port (house harness
     * mirrored from tests/Unit/Util/HttpTest.php): no seam substitutes the
     * fetch, no external network, no network group.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: list<string>, 4: list<string>}>
     */
    public static function apiReplyCases(): array
    {
        $rateLimitBody = '{"message":"API rate limit exceeded for 203.0.113.7.'
            . ' (But here\'s the good news: Authenticated requests get a higher rate limit.'
            . ' Check out the documentation for more details.)",'
            . '"documentation_url":"https://docs.github.com/rest/overview/resources-in-the-rest-api#rate-limiting"}';
        $notFoundBody = '{"message":"Not Found","documentation_url":"https://docs.github.com/'
            . 'rest/releases/releases#get-the-latest-release","status":"404"}';

        return [
            'rate limit 403' => [
                self::httpReply('403 Forbidden', ['Retry-After' => '61', 'Content-Type' => 'application/json'], $rateLimitBody),
                [],
                1,
                ['HTTP 403', 'rate limit', 'Retry after 61s', 'not read as release data'],
                ['not found in release', 'unknown'],
            ],
            'unauthorized 401' => [
                self::httpReply('401 Unauthorized', ['Content-Type' => 'application/json'], '{"message":"Bad credentials","status":"401"}'),
                [],
                1,
                ['HTTP 401', 'GITHUB_TOKEN', 'not read'],
                ['not found in release'],
            ],
            'not found 404' => [
                self::httpReply('404 Not Found', ['Content-Type' => 'application/json'], $notFoundBody),
                [],
                1,
                ['No releases have been published', 'No release available to install'],
                ['did not complete', 'not found in release'],
            ],
            'not found 404 under --dry-run' => [
                self::httpReply('404 Not Found', ['Content-Type' => 'application/json'], $notFoundBody),
                ['--dry-run' => true],
                0,
                ['No releases have been published', 'no release available yet'],
                ['No release available to install'],
            ],
            'bad gateway 502' => [
                self::httpReply('502 Bad Gateway', ['Retry-After' => '3', 'Content-Type' => 'application/json'], '{"message":"Bad gateway"}'),
                [],
                1,
                ['HTTP 502', 'unavailable', 'Retry after 3s'],
                ['not found in release'],
            ],
            'no content 204' => [
                self::httpReply('204 No Content', [], ''),
                [],
                1,
                ['HTTP 204', 'without a usable JSON release body'],
                ['did not complete', 'not found in release'],
            ],
            'redirect 301 refused not followed' => [
                self::httpReply('301 Moved Permanently', ['Location' => 'https://api.github.com/repositories/1/releases/latest'], ''),
                [],
                1,
                ['HTTP 301', 'does not follow redirects'],
                ['not found in release'],
            ],
            'not-found error body behind a rewritten 200' => [
                self::httpReply('200 OK', ['Content-Type' => 'application/json'], $notFoundBody),
                [],
                1,
                ['No releases have been published'],
                ['not found in release'],
            ],
            'malformed success body' => [
                self::httpReply('200 OK', ['Content-Type' => 'application/json'], "not json at all {\n"),
                [],
                1,
                ['HTTP 200', 'without a usable JSON release body'],
                ['not found in release'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('apiReplyCases')]
    public function testApiErrorRepliesAreSurfacedNeverParsedAsRelease(
        string $reply,
        array $input,
        int $expectedExit,
        array $expectedSubstrings,
        array $forbiddenSubstrings,
    ): void {
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $request): string => $reply);
        try {
            $command = $this->s91Command(
                "http://127.0.0.1:$port/repos/detain/php-dup-finder/releases/latest"
            );

            $output = new BufferedOutput();
            $exit = $command->run(new ArrayInput($input), $output);
            $flat = self::flatten($output->fetch());

            $this->assertSame($expectedExit, $exit);
            foreach ($expectedSubstrings as $needle) {
                $this->assertStringContainsString($needle, $flat, 'the transport must surface: ' . $needle);
            }
            foreach ($forbiddenSubstrings as $banned) {
                $this->assertStringNotContainsString($banned, $flat, 'an error reply may never talk like release data: ' . $banned);
            }
            $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT', 'a refused metadata reply installs nothing');
            $this->assertSame([], $this->scratchGlob('*.tmp.*'));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testNoReplyAtAllIsTheNetworkStoryNotAnInventedReleaseFailure(): void
    {
        // Bind, take the port, close the listener: a connect now is refused,
        // so the transport gets NO reply at all. The old leg's single generic
        // message blamed "API rate limits" for a dead socket; the honest
        // posture is the network story — and never a release-shaped failure
        // conjured out of nothing.
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("loopback bind unavailable: $errstr");
        }
        $name = (string)stream_socket_get_name($server, false);
        $port = (int)substr($name, (int)strrpos($name, ':') + 1);
        fclose($server);

        $command = $this->s91Command("http://127.0.0.1:$port/repos/detain/php-dup-finder/releases/latest");
        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);
        $flat = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('did not complete', $flat);
        $this->assertStringNotContainsString('rate limit', $flat, 'a dead socket is not a rate limit');
        $this->assertStringNotContainsString('not found in release', $flat);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testReleaseJsonServedOverLoopbackDrivesARealVerifiedInstall(): void
    {
        // The other half of status honesty: a genuine 2xx must still run the
        // whole flow — REAL transport for the metadata, real HMAC over the
        // manifest, real swap — from a served payload. Without this, the
        // refusal arms could "pass" behind a transport that accepts nothing.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $payload = self::releasePayloadJson('file://' . $artifact, $manifest, $sig);
        $reply = self::httpReply('200 OK', ['Content-Type' => 'application/json'], $payload);

        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $request): string => $reply);
        try {
            $command = $this->s91Command(
                "http://127.0.0.1:$port/repos/detain/php-dup-finder/releases/latest"
            );
            $command->keyOverride = self::RAW_KEY;

            $output = new BufferedOutput();
            $exit = $command->run(new ArrayInput([]), $output);

            $this->assertSame(0, $exit, 'a served 2xx release must install through the real path');
            $this->assertStringContainsString('pinned to the signed manifest', $output->fetch());
            $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact));
            $this->assertSame([], $this->scratchGlob('*.tmp.*'));
            $this->assertSame([], $this->scratchGlob('*.backup.*'), 'the backup is removed only after the post-install check passed');
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testGithubTokenRidesTheApiRequestOnlyAndItsValueIsNeverEchoed(): void
    {
        // once-S91 documented-or-absent leg, pinned at the half that IS
        // shipped: GITHUB_TOKEN goes on the metadata request. The server
        // plays the release JSON only when the Authorization header arrived,
        // so a transport that dropped the token fails the install case. The
        // asset legs are file:// and carry no auth at all — private-repo
        // downloads stay documented-ABSSENT (docs/RELEASE.md); nothing here
        // ever prints the secret's value.
        $secret = 's91-secret-never-print';
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $payload = self::releasePayloadJson('file://' . $artifact, $manifest, $sig);

        $responder = static function (string $request) use ($secret, $payload): string {
            if (str_contains($request, 'Authorization: Bearer ' . $secret)) {
                return self::httpReply('200 OK', ['Content-Type' => 'application/json'], $payload);
            }
            return self::httpReply(
                '401 Unauthorized',
                ['Content-Type' => 'application/json'],
                '{"message":"Bad credentials","status":"401"}'
            );
        };
        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 2);
        $url = "http://127.0.0.1:$port/repos/detain/php-dup-finder/releases/latest";
        try {
            $withToken = $this->s91Command($url);
            $withToken->keyOverride = self::RAW_KEY;
            $withToken->tokenValue  = $secret;

            $out1 = new BufferedOutput();
            $this->assertSame(0, $withToken->run(new ArrayInput([]), $out1), 'GITHUB_TOKEN must ride the metadata request');
            $this->assertStringNotContainsString($secret, $out1->fetch(), 'names printed, never values');

            $noToken = $this->s91Command($url);
            $out2 = new BufferedOutput();
            $this->assertSame(1, $noToken->run(new ArrayInput([]), $out2), 'an unauthenticated dial of an auth-gated API must refuse');
            $this->assertStringContainsString('HTTP 401', self::flatten($out2->fetch()));
            $this->assertStringNotContainsString($secret, $out2->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    // ------------------------------------------------------------------
    // once-S91 — declared length enforced over a REAL reply (fake server)
    // ------------------------------------------------------------------

    public function testShortBodyUnderDeclaredContentLengthFailsOverTheWire(): void
    {
        // shell-S36's pipeStream legs pass the bound by hand; the once-S91
        // acceptance asks for the truncation failure path against a fake
        // server — proof that downloadFile PARSES the declared Content-Length
        // from an HTTP reply and ENFORCES it end to end (stream-socket
        // harness, no network group).
        $raw = "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
            . "Content-Length: 5000\r\n\r\n" . str_repeat('p', 1200);

        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $request): string => $raw);
        $command = $this->s91Command('http://127.0.0.1:' . $port . '/phpdup.phar');
        $dest = $this->scratchFile('torn-over-the-wire.bin');
        $io = $this->style($buffer);
        try {
            $ok = $command->download('http://127.0.0.1:' . $port . '/phpdup.phar', $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a body shorter than its declared Content-Length is never a completed download');
        $this->assertStringContainsString('Download incomplete', $messages);
        $this->assertStringContainsString('expected 5,000 bytes, received 1,200', $messages);
        $this->assertSame(1200, strlen((string)file_get_contents($dest)), 'torn residue exists for the caller to unlink — success was not claimed');
    }

    /**
     * once-S91 r1 LOW-1: the 206/Content-Range refusal is a two-term OR, so
     * each term gets a fixture that carries ONLY that signal. One fixture
     * with both signals lets a refactor drop either leg and stay green; with
     * the split, removing the status term reddens the 206-without-header case
     * (and the header phrase the both-signals case's message assertion
     * expects), and removing the header term reddens the 200-laundering case.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function partialContentReplyCases(): array
    {
        return [
            // The realistic laundering shape: a range slice served behind a
            // plain 200 with an honest length — only the header term can see it.
            'range slice laundered behind a plain 200' => [
                "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
                . "Content-Length: 1200\r\nContent-Range: bytes 0-1199/5000\r\n\r\n" . str_repeat('r', 1200),
                'a Content-Range header',
                'partial-200-with-range-header.bin',
            ],
            // The status term alone: a bare 206 with an honest range length
            // and no Content-Range header to lean on.
            'bare 206 with no Content-Range header' => [
                "HTTP/1.1 206 Partial Content\r\nContent-Type: application/octet-stream\r\n"
                . "Content-Length: 1200\r\n\r\n" . str_repeat('r', 1200),
                'HTTP 206',
                'partial-206-without-range-header.bin',
            ],
            // The original both-signals fixture, kept for its refusal-message
            // precedence pin (a surviving 206 must be named HTTP 206).
            '206 with an honest-length Content-Range slice' => [
                "HTTP/1.1 206 Partial Content\r\nContent-Type: application/octet-stream\r\n"
                . "Content-Length: 1200\r\nContent-Range: bytes 0-1199/5000\r\n\r\n" . str_repeat('r', 1200),
                'HTTP 206',
                'partial-over-the-wire.bin',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('partialContentReplyCases')]
    public function testPartialContentReplyIsRefusedEvenWithAHonestLength(
        string $raw,
        string $expectedTrigger,
        string $destName,
    ): void {
        // The declared-length trap in its lying form: a partial reply whose
        // Content-Length matches the served RANGE completes a slice of the
        // artifact. This client never sends a Range request, so the partial
        // reply is refused on sight — before the destination file is even
        // opened (asserted by the file never existing).
        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $request): string => $raw);
        try {
            $command = $this->s91Command('http://127.0.0.1:' . $port . '/phpdup.phar');
            $dest = $this->scratchFile($destName);
            $io = $this->style($buffer);

            $ok = $command->download('http://127.0.0.1:' . $port . '/phpdup.phar', $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'a partial-content reply must never count as the whole artifact');
        $this->assertStringContainsString('Download refused', $messages);
        $this->assertStringContainsString($expectedTrigger, $messages);
        $this->assertStringContainsString('partial content', $messages);
        $this->assertFileDoesNotExist($dest, 'refusal happens before any bytes are written to the destination');
    }

    public function testCompleteTransferOverTheWireMatchesDeclaredLength(): void
    {
        // Positive control for the same leg: an honest reply transfers whole.
        $body = str_repeat('q', 3000);
        $raw = "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;

        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $request): string => $raw);
        try {
            $command = $this->s91Command('http://127.0.0.1:' . $port . '/phpdup.phar');
            $dest = $this->scratchFile('whole-over-the-wire.bin');
            $io = $this->style($buffer);

            $ok = $command->download('http://127.0.0.1:' . $port . '/phpdup.phar', $dest, $io);
            $messages = $buffer->fetch();
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertTrue($ok);
        $this->assertSame($body, (string)file_get_contents($dest));
        $this->assertStringNotContainsString('Download incomplete', $messages);
        $this->assertStringNotContainsString('Download refused', $messages);
    }

    // ------------------------------------------------------------------
    // once-S91 — the previous phar outlives the post-install check
    // ------------------------------------------------------------------

    public function testMissingPharAssetNamesTheTagAndRefuses(): void
    {
        // once-S12 r1 LOW-1 (delivered to this step as a banked leg): the
        // $pharUrl === null arm had no positive pin anywhere. A release
        // payload WITHOUT a phpdup.phar asset must exit 1 and name the tag
        // it looked in — the interpolation is the promise, so it is locked.
        $artifact = $this->makeArtifact();
        $command = $this->s05Command($artifact, null, null);
        $command->releasePayload['assets'] = [];   // tag present, phar absent

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);
        $flat = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not found in release ' . self::TAG, $flat, 'the refusal must interpolate the real tag');
        $this->assertStringContainsString('phpdup.phar', $flat);
        $this->assertStringContainsString('A tag published outside that workflow carries no assets.', $flat, 'the once-S12 workflow-truth sentence is part of the promise');
        $this->assertStringNotContainsString('phpdup release', $flat, 'the purged phantom command must never come back');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT', 'a missing asset refuses before any transfer');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testPostInstallCheckFailureRestoresThePreviousPhar(): void
    {
        // The finding's inverted order: the swap used to delete the backup
        // the instant the rename succeeded — whatever the installed bytes
        // were, which made "rollback is automatic" a promise the code only
        // kept for half the failure shapes. Now a failed post-install check
        // puts the previous binary back, and the reason is on the output.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->smokeFailure = 'simulated post-install failure (once-S91 pin)';

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);
        $flat = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('failed its post-install check', $flat);
        $this->assertStringContainsString('simulated post-install failure (once-S91 pin)', $flat, 'the reason must reach the user, not only the exit code');
        $this->assertStringContainsString('previous phar was restored', $flat);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT', 'a bad install must not replace the working binary');
        $this->assertSame([], $this->scratchGlob('*.backup.*'), 'the backup is consumed by the restore, not left behind');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testGoodInstallDiscardsTheBackupOnlyAfterTheCheckPasses(): void
    {
        // Positive control on the same ordering: the REAL smoke (a re-hash at
        // the final path against the manifest pin) passes, so the backup is
        // gone and the new bytes stand. A smokeInstalledPhar() that always
        // refused would fail this and pass the test above only by luck of
        // steering — see the primitive pin below for the other direction.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput([]), $output);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Post-install check passed', self::flatten($output->fetch()));
        $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact));
        $this->assertSame([], $this->scratchGlob('*.backup.*'));
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testSmokeArmRefusesBytesThatDriftedAtTheFinalPath(): void
    {
        // The primitive itself (no steering): sound bytes pass; bytes that no
        // longer hash to the manifest pin, an empty file, and a missing file
        // each refuse with their own reason. Vacuity guard for the ordering
        // legs above — a smokeInstalledPhar() that only ever returned null
        // would pass them all.
        $path = $this->scratchFile('smoke.phar');
        file_put_contents($path, 'SMOKE-BYTES');
        $hash = hash_file('sha256', $path);
        $this->assertIsString($hash);

        $command = new S91UpdateCommand();
        $this->assertNull($command->smokePublic($path, $hash), 'sound bytes at the final path must pass their own check');
        $this->assertStringContainsString('SHA-256', (string)$command->smokePublic($path, str_repeat('0', 64)), 'a drifted pin must refuse');

        $empty = $this->scratchFile('smoke-empty.phar');
        file_put_contents($empty, '');
        $this->assertStringContainsString('empty', (string)$command->smokePublic($empty, null), 'a zero-byte install must refuse even without a pin (dev-unsigned leg)');

        $this->assertStringContainsString('not readable', (string)$command->smokePublic($this->scratchFile('never-created.phar'), null));
    }

    // ------------------------------------------------------------------
    // once-S99 — target selection truth (php-dup-finder-once-124):
    // --pre removed, pre-release reply refused, downgrade gate, honest
    // up-to-date no-op. All legs drive the REAL execute() body.
    // ------------------------------------------------------------------

    public function testPreOptionIsGoneAndNothingEverPromisesItAgain(): void
    {
        // The finding's dead-flag half: `--pre` was consumed but the
        // stable-only /releases/latest endpoint never returns pre-releases,
        // so the flag could never change an outcome — while the old skip
        // arm printed "To install anyway: phpdup self:update --pre", a
        // promise no flag could keep. Owner ruling: remove (default).
        $command    = new UpdateCommand();
        $definition = $command->getDefinition();
        $this->assertFalse($definition->hasOption('pre'), 'the dead --pre option must no longer exist');

        $help = $command->getHelp();
        $this->assertStringNotContainsString('To install anyway', $help, 'the unfollowable promise must never come back');
        $this->assertStringNotContainsString('phpdup self:update --pre', $help, 'help may only narrate the removal, never offer the flag');
        $this->assertStringContainsString('stable', strtolower($help), 'help discloses the stable-only posture');
    }

    public function testPrereleaseShapedReplyRefusesWithoutTheDeadEscape(): void
    {
        // A stable-only endpoint that nevertheless answers with a
        // pre-release shape is a proxy/mirror lie: fail closed with exit 1,
        // name the tag honestly, and offer no way through.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->releasePayload['prerelease'] = true;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'a pre-release-shaped reply on a stable-only endpoint is a refusal, not a skip');
        $this->assertStringContainsString('as a pre-release', $flat);
        $this->assertStringContainsString(self::TAG, $flat, 'the refusal names the tag it saw');
        $this->assertStringNotContainsString('install anyway', $flat, 'the dead promise must never come back');
        $this->assertStringNotContainsString('--pre', $flat, 'no output path may suggest the removed flag');
        $this->assertSame(0, $command->realVerifyCalls, 'nothing verifies when the target itself is refused');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    /**
     * The version_compare gate's four steerable outcomes, each driven
     * through the real execute() body with the transport injected as a
     * fake (the S99 double returns the payload as a trusted 2xx reply —
     * the sibling real-transport leg below pins the forked-server shape).
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: int, 4: list<string>}>
     *         [current version, target tag, input, expected exit, expected substrings]
     */
    public static function targetGateCases(): array
    {
        return [
            'older stable refused' => [
                '9.9.9', 'v9.9.8', [], 2,
                ['Refusing to downgrade', 'v9.9.8', '9.9.9', 'gh release download v9.9.8'],
            ],
            'release-candidate behind stable refused' => [
                '1.0.0', 'v1.0.0-RC1', [], 2,
                ['Refusing to downgrade', 'v1.0.0-RC1', '1.0.0'],
            ],
            'equal target is an honest no-op' => [
                '9.9.9', 'v9.9.9', [], 0,
                ['Already up to date', 'Nothing was downloaded or replaced'],
            ],
            'dry-run mirrors the refusal instead of bypassing it' => [
                '9.9.9', 'v9.9.8', ['--dry-run' => true], 2,
                ['Refusing to downgrade'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('targetGateCases')]
    public function testTargetGateDrivesTheRealExecuteBody(
        string $running,
        string $tag,
        array $input,
        int $expectedExit,
        array $expectedSubstrings,
    ): void {
        // No assets at all in the payload: a refusal that reached asset
        // resolution would die on the missing-pharm arm with exit 1 — the
        // expected exits below (2 / 0) prove the gate decides FIRST.
        $command       = $this->s99Command($tag, $running);
        $output        = new BufferedOutput();
        $exit          = $command->run(new ArrayInput($input), $output);
        $flat          = self::flatten($output->fetch());

        $this->assertSame($expectedExit, $exit);
        foreach ($expectedSubstrings as $needle) {
            $this->assertStringContainsString($needle, $flat, 'the gate must echo: ' . $needle);
        }
        $this->assertStringNotContainsString('Downloading', $flat, 'a gated target is decided before any transfer');
        $this->assertSame(0, $command->downloadCalls, 'the gate must short-circuit every download leg');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testUncomparableTagSkipsTheGateWhileTheManifestLegsStillDecide(): void
    {
        // The parse-don't-guess arm, pinned in its SAFE direction: a tag
        // with no numeric core (GitHub's placeholder 'unknown' compares as
        // LOWER than every real version — a raw version_compare would
        // "refuse" it as a phantom downgrade) is not gated by a number
        // game. The signed-manifest path below is what actually decides —
        // a gate that refused here would be fabricating a verdict.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, 'nightly-bolt-37', self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig, 'nightly-bolt-37');
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(0, $exit, 'an uncomparable tag must proceed to the integrity legs, not exit on a guess');
        $this->assertStringNotContainsString('Refusing to downgrade', $flat, 'the gate must stay silent when it cannot parse');
        $this->assertStringContainsString('pinned to the signed manifest', $flat, 'the manifest, not the version parser, carries this install');
        $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact), 'the verified install hot-swaps normally');
    }

    // ------------------------------------------------------------------
    // once-S80 — metadata shape guards at the read (php-dup-finder-once-186, INTEG-08)
    // ------------------------------------------------------------------

    /**
     * The finding's two named slots (:346 tag_name, :394 published_at at
     * raiser time) poisoned with non-string bodies — the array is the
     * scenario the acceptance names; the integer pins the wider family
     * (every non-string shape, not just the one the finding saw).
     *
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     *         [field to poison, poison value, observed type the refusal must name]
     */
    public static function malformedMetadataCases(): array
    {
        return [
            'tag_name array'     => ['tag_name', ['v1.0.0', 'v2.0.0'], 'array'],
            'tag_name integer'   => ['tag_name', 42, 'int'],
            'published_at array' => ['published_at', ['2026-01-01T00:00:00Z'], 'array'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedMetadataCases')]
    public function testNonStringMetadataFieldRefusesAsMalformedMetadata(string $field, mixed $poison, string $expectedType): void
    {
        // The TypeError family the finding recorded was a FATAL: an array
        // in tag_name reached compareTagToRunning(string $tagName) under
        // strict_types, and an array in published_at reached string
        // concatenation. Every poisoned slot now dies at the read: exit 1,
        // the refusal names the field and the observed shape honestly,
        // and no downstream string consumer (pre-release wording, the
        // downgrade gate, the Published display, the asset-not-found text,
        // the manifest tag binding) is ever handed the lie. The guard
        // sits ahead of the once-S99 gate, so the published_at case —
        // whose tag alone is perfectly comparable — proves boundary
        // placement, not gate precedence.
        $command = $this->s99Command('v9.9.9-poison', '0.0.0');
        $command->releasePayload[$field] = $poison;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('malformed metadata', $flat, 'the graceful refusal of the acceptance');
        $this->assertStringContainsString($field, $flat, 'the refusal names the poisoned field');
        $this->assertStringContainsString($expectedType, $flat, 'the refusal names the observed shape');
        $this->assertStringContainsString('Nothing was downloaded or installed', $flat);
        $this->assertStringNotContainsString('Downloading', $flat, 'the refusal short-circuits every transfer leg');
        $this->assertStringNotContainsString('Latest tag', $flat, 'the display stage never sees a malformed reply');
        $this->assertSame(0, $command->downloadCalls, 'no download leg may be dialed');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testAbsentMetadataFieldsKeepTheirUnknownFallbacks(): void
    {
        // The guards tighten the shape of what is PRESENT; they must not
        // invent refusals for what is ABSENT. The missing-tag 'unknown'
        // placeholder (once-S91 wording, once-S99 skip-gate) and the
        // missing-published_at 'unknown' display are existing policy,
        // unchanged — degrading a null-valued key through ?? is exactly
        // what the pre-guard code did and still does.
        $command = $this->s99Command('v9.9.9-absent', '0.0.0');
        unset($command->releasePayload['published_at']);

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'an assets-less release is still the pre-existing missing-asset refusal');
        $this->assertStringNotContainsString('malformed metadata', $flat, 'an absent field is the existing fallback, never a new refusal');
        $this->assertStringContainsString('Published: unknown', $flat, 'the display falls back to the placeholder it always used');
        $this->assertStringContainsString('not found in release v9.9.9-absent', $flat);
    }

    public function testNullMetadataFieldDegradesThroughTheFallbackNotTheRefusal(): void
    {
        // A present-but-null key still coalesces to 'unknown' through
        // ??, so the shape guard must never fire on null — pinning the
        // exact boundary between the existing degrade policy (absent or
        // null) and the new refusal (present with a non-string body).
        $command = $this->s99Command('v9.9.9-null', '0.0.0');
        $command->releasePayload['published_at'] = null;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'still the pre-existing missing-asset refusal down the road');
        $this->assertStringNotContainsString('malformed metadata', $flat);
        $this->assertStringContainsString('Published: unknown', $flat);
    }

    public function testBracketBearingTagNameReachesDecoratedOutputAsLiteralBytes(): void
    {
        // shell-S09 (php-dup-finder-shell-038): release metadata is remote
        // bytes; a tag carrying formatter markup must never edit the
        // terminal's style state. Pre-escape, the '</error>' inside the
        // value closed the error block early on the decorated channel —
        // Symfony swallowed the brackets, so the literal tag never appeared
        // (true regression pin). Post-escape every display leg (:565-style
        // Latest tag line and the asset-not-found refusal) renders the tag
        // verbatim, the wrapper stays intact, and nothing throws.
        $command = $this->s99Command('v9.9.9-evil</error>tag', '0.0.0');

        $output = new BufferedOutput();
        $output->setDecorated(true);
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'still the pre-existing missing-asset refusal');
        $this->assertStringContainsString(
            'v9.9.9-evil</error>tag',
            $flat,
            'the remote tag must reach the terminal as literal bytes',
        );
        $this->assertStringContainsString('not found in release', $flat);
        $this->assertStringContainsString('Latest tag', $flat, 'the display leg runs before the refusal');
        $this->assertSame(0, $command->downloadCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testDowngradeRefusalRunsOverTheRealLoopbackTransport(): void
    {
        // The same gate observed through the REAL fetchJson + REAL
        // downloadFile stack (no substituted transport): the forked
        // loopback server serves a well-formed OLDER release, and the
        // refusal still lands before a single asset byte is requested.
        $payload = (string)json_encode([
            'tag_name'     => 'v9.9.8',
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [['name' => 'phpdup.phar', 'browser_download_url' => 'file://' . $this->makeArtifact('s99-unreached.phar')]],
        ], JSON_UNESCAPED_SLASHES);
        $reply = self::httpReply('200 OK', ['Content-Type' => 'application/json'], $payload);

        [$pid, $port, $server] = $this->forkHttpServer(static fn(string $request): string => $reply);
        try {
            $command             = $this->s99Command('v9.9.8', '9.9.9');
            $command->releasePayload = null; // inject NOTHING: the real transport dial is the fake server
            $command->apiUrl     = "http://127.0.0.1:$port/repos/detain/php-dup-finder/releases/latest";

            $output = new BufferedOutput();
            $exit   = $command->run(new ArrayInput([]), $output);
            $flat   = self::flatten($output->fetch());

            $this->assertSame(2, $exit, 'the gate must hold on the real transport path too');
            $this->assertStringContainsString('Refusing to downgrade', $flat);
            $this->assertStringContainsString('v9.9.8', $flat, 'the echo names the target tag honestly');
            $this->assertStringContainsString('9.9.9', $flat, 'the echo names the running version honestly');
            $this->assertSame(0, $command->downloadCalls, 'not even the served asset URL may be dialed for a gated target');
            $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
            $this->assertSame([], $this->scratchGlob('*.tmp.*'));
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }
    }

    public function testPlaceholderTagIsNotAFabricatedDowngrade(): void
    {
        // Probe-recorded trap: version_compare('unknown', <real version>)
        // returns -1, so a gate that fed the tag_name-missing placeholder
        // straight into the comparison would "refuse" every reply as a
        // phantom downgrade (exit 2). The honest shape is the EXISTING
        // missing-asset refusal (exit 1) — the exit code proves the parse
        // guard, not an invented verdict.
        $command = $this->s99Command('irrelevant', '9.9.9');
        unset($command->releasePayload['tag_name']);

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'an unparseable tag must reach the asset arm, not a fabricated downgrade gate');
        $this->assertStringContainsString('not found in release unknown', $flat);
        $this->assertStringNotContainsString('Refusing to downgrade', $flat);
        $this->assertSame(0, $command->downloadCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    /**
     * once-S55 (php-dup-finder-once-124): the equal-target no-op driven
     * with the REAL production identity instead of the 9.9.9 fixtures
     * above. Before the parity law the constant (`0.1.0`) and the sole
     * tag (`v1.0.0`) could never meet, so "Already up to date" was
     * machinery no real install could ever reach — provably dead outside
     * tests. Now Version::STRING equals the tag core (pinned by the CI
     * version-parity job against `git describe`), which makes this exact
     * input pair what a current build sees from GitHub's releases/latest:
     * exit 0, the honest no-op echo, zero transfer, untouched phar bytes.
     * The pin is written against the constants, so it re-proves itself
     * on every future bump instead of rotting into a baked literal.
     */
    public function testUpToDateLegIsReachableWithTheRealTagBoundIdentity(): void
    {
        $command = $this->s99Command(Version::expectedReleaseTag(), Version::STRING);

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(0, $exit, 'a tag-bound identity meets its own release: the no-op must fire');
        $this->assertStringContainsString('Already up to date', $flat);
        $this->assertStringContainsString('Nothing was downloaded or replaced', $flat);
        $this->assertStringNotContainsString('Refusing to downgrade', $flat);
        $this->assertSame(0, $command->downloadCalls, 'the no-op must short-circuit every download leg');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    /**
     * The forward leg of the same identity: from the real running
     * constant, a clearly-newer tag must pass the gate (no refusal, no
     * false "up to date") and proceed to asset resolution, where the
     * empty fake payload ends the run at the missing-asset arm — the
     * exit code and message prove the gate decided NEWER, not a guess.
     */
    public function testForwardUpdateFromTheRealIdentityPassesTheGate(): void
    {
        $command = $this->s99Command('v999.0.0', Version::STRING);

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'a newer target advances past the gate to the asset arms');
        $this->assertStringNotContainsString('Refusing to downgrade', $flat);
        $this->assertStringNotContainsString('Already up to date', $flat);
        $this->assertStringContainsString('not found in release v999.0.0', $flat, 'the refusal is the honest missing-asset one, naming the newer tag');
        $this->assertStringContainsString('phpdup.phar', $flat);
        $this->assertSame(0, $command->downloadCalls);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testRunningVersionIdentityStaysSingleSourced(): void
    {
        // once-S30 §7.3 routed here: the no-Application fallback must
        // return the declared Version::STRING — never a fabricated
        // '0.0.0' (the old shape that shipped onto the wire as the
        // User-Agent and would anchor the downgrade gate to a fiction).
        $command = new S99UpdateCommand();
        $this->assertSame(Version::STRING, $command->runningVersionViaParent(), 'bare command: the declared constant is the identity');

        $withApp = new S99UpdateCommand();
        $app     = new Application('phpdup', '7.7.7');
        $app->add($withApp);
        $this->assertSame('7.7.7', $withApp->runningVersionViaParent(), 'under an Application its version wins');
    }

    // ------------------------------------------------------------------
    // once-S38 — --out atomic install: the failure branch consumes its
    // own temp (php-dup-finder-once-062). Real-filesystem legs under the
    // /tmp scratch mirror only; `phpdup update` is NEVER run against this
    // checkout and no leg touches the network (file:// transport).
    // ------------------------------------------------------------------

    public function testOutInstallCompletesThroughARealRenameAndLeavesNoTemp(): void
    {
        // Positive control for the two failure legs below: with --out the
        // download must land in a same-directory temp and the final rename
        // must complete onto the target. Were the rename itself broken, the
        // "no residue" assertions below would pass vacuously.
        $outDir   = $this->outMirror('s38-good');
        $out      = $outDir . '/phpdup.phar';
        $artifact = $this->makeArtifact('s38-good-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('written to:', self::flatten($output->fetch()));
        $this->assertStringEqualsFile($out, (string)file_get_contents($artifact), 'the renamed temp carries the verified bytes');
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'a completed install leaves no temp behind');
    }

    public function testOutRenameFailureUnlinksThePharTemp(): void
    {
        // The :554-556 pin itself, forced on a REAL filesystem: the download
        // temp sits in a writable mirror dir, while the destination path is
        // squatted by an existing DIRECTORY — rename(file → dir) fails
        // (EISDIR/ENOTDIR), and the refusal branch must consume its own
        // temp. Before once-S38 it returned straight to failed(), stranding
        // phpdup.phar.tmp.<hex> next to the target: deleting the @unlink
        // turns the glob pin red.
        $outDir   = $this->outMirror('s38-locked');
        $out      = $outDir . '/phpdup.phar';
        mkdir($out);
        $artifact = $this->makeArtifact('s38-locked-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Could not move downloaded phar to', self::flatten($output->fetch()));
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'the failed rename branch must leave NO *.phar.* temp (once-S38)');
        $this->assertDirectoryExists($out, 'the squatted destination is the user\'s own, never consumed by the cleanup');
    }

    public function testOutReadOnlyTargetDirRefusesWithNoPharResidue(): void
    {
        // The acceptance's read-only-target mirror in /tmp: with the target
        // dir unwritable there is nowhere to create the temp, so the honest
        // refusal is the download failure — and once the lock is lifted the
        // mirror is provably swept of any *.phar.* residue.
        $outDir = $this->outMirror('s38-readonly', 0500);
        if (@file_put_contents($outDir . '/probe', 'x') !== false) {
            @unlink($outDir . '/probe');
            $this->markTestSkipped('environment bypasses directory write permissions (root); read-only leg is not observable');
        }
        $out      = $outDir . '/phpdup.phar';
        $artifact = $this->makeArtifact('s38-readonly-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Download of phar failed.', self::flatten($output->fetch()));
        @chmod($outDir, 0700);
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'a locked target dir never sees a *.phar.* temp');
        $this->assertFileDoesNotExist($out, 'nothing lands at the final path when the temp cannot exist');
    }

    // ------------------------------------------------------------------
    // shell-S38 (php-dup-finder-shell-039) — the acceptance pins for the
    // clobber class: with --output, the user's target is only ever opened
    // as a write sink by the post-verification rename. Reusing the once-S38
    // /tmp mirror idiom: file:// transport only, the checkout is never a
    // target, and no leg needs a second mount (the same-directory temp
    // makes EXDEV unreachable — see the belt's (e) clause).
    // ------------------------------------------------------------------

    public function testOutPreexistingTargetBytesSurviveManifestLegFailure(): void
    {
        // The finding itself, forced on a REAL filesystem: a target that
        // already holds the user's bytes, and a release that dies at the
        // manifest hash pin AFTER the download. Pre-fix the download opened
        // $out itself 'wb' — the bytes were gone before this refusal was
        // even computed, and the leg's @unlink then deleted the user's file.
        $outDir   = $this->outMirror('s38-clobber');
        $out      = $outDir . '/phpdup.phar';
        $original = 'USER-OWNED-BEFORE-THE-UPDATE-' . str_repeat('t', 400);
        file_put_contents($out, $original);

        $artifact = $this->makeArtifact('s38-clobber-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        // Tamper AFTER signing: the download completes, the manifest pin is
        // what refuses — verification is asked to decide over a full copy of
        // the candidate bytes while the target stays untouched.
        file_put_contents($artifact, (string)file_get_contents($artifact) . "\nTAMPERED");

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('SHA-256 does not match the signed manifest', self::flatten($output->fetch()));
        $this->assertSame(
            $original,
            file_get_contents($out),
            'shell-039: a refusal at the manifest leg must leave the pre-existing target byte-intact',
        );
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'the refused download temp never survives the manifest leg');
    }

    public function testOutVerifiedBytesReplacePreexistingTargetAtomically(): void
    {
        // The success counterpart over the SAME pre-existing shape: only a
        // fully verified artifact may land, and it lands over the old copy
        // (rename replaces). Without this positive leg, a blanket "rename to
        // an existing target fails" mutation would pass the preservation pin
        // above on a different error text alone.
        $outDir = $this->outMirror('s38-replace');
        $out    = $outDir . '/phpdup.phar';
        file_put_contents($out, 'OLD-USER-COPY-OF-PHPDUP');

        $artifact = $this->makeArtifact('s38-replace-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('written to:', self::flatten($output->fetch()));
        $this->assertStringEqualsFile($out, (string)file_get_contents($artifact), 'the verified bytes land over the old copy');
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'the completed install leaves no temp behind');
    }

    public function testTargetIsOpenedForWritingOnlyByThePostVerificationRename(): void
    {
        // Source belt (the shell-S35 read-idiom): pins the tmpFile decision
        // itself so the clobber shape cannot return under a future fold, and
        // pins WHERE $outPath may be touched on the write side.
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/UpdateCommand.php');
        self::assertIsString($source);

        // (a) The decision shape: $outPath rides INSIDE the concatenation —
        // the temp is always <target>.tmp.<hex> regardless of --output.
        self::assertStringContainsString(
            "\$tmpFile = (\$outPath ?? \$pharPath) . '.tmp.' . bin2hex(random_bytes(8));",
            $source,
        );
        // (b) The pre-fix shape ($tmpFile IS the output when given) never returns.
        self::assertStringNotContainsString('$tmpFile = $outPath ?? ', $source);

        // (c) The download dial takes the temp, never the visible path.
        self::assertStringContainsString('$this->downloadFile($pharUrl, $tmpFile, $io)', $source);
        self::assertStringNotContainsString('downloadFile($pharUrl, $outPath', $source);

        // (d) No other write sink ever names $outPath: the only landing dial
        // on the user-visible path is the venue publish itself (once-S102: the
        // mode rides the venue's temp-before-final leg — no chmod call site
        // remains, and none may open $outPath; once-S38 posture preserved).
        self::assertStringNotContainsString('fopen($outPath', $source);
        self::assertStringNotContainsString('file_put_contents($outPath', $source);

        // (e) Ordering: the manifest-hash refusal text precedes the landing
        // dial — verification decides before the target is touched. The
        // once-S102 re-home moved the '@rename($tmpFile, $outPath)' inline leg
        // INTO the venue; the caller-side dial replaces the pin, and the dead
        // inline shape must not return (the same-dir temp placement inside the
        // venue keeps a cross-device EXDEV fallback unobservable — the belt
        // pins placement, it does not fake a second mount).
        $verifyPos  = strpos($source, 'does not match the signed manifest');
        $publishPos = strpos($source, '$this->publishStagedPhar($tmpFile, $outPath)');
        self::assertIsInt($verifyPos);
        self::assertIsInt($publishPos);
        self::assertLessThan($publishPos, $verifyPos, 'the target is moved onto only after the verification legs');
        self::assertSame(1, substr_count($source, '$this->publishStagedPhar($tmpFile, $outPath)'), 'one install dial onto the visible path, exactly');
        self::assertStringNotContainsString('@rename($tmpFile', $source, 'the inline rename leg stays re-homed through the venue');
    }

    // ------------------------------------------------------------------
    // once-S102 (php-dup-finder-once-215) — the landing re-home through the
    // ONE atomic venue (Util\AtomicFileWriter, once-S108) behind the new
    // publishStagedPhar() seam: the crash window between staging and publish
    // never touches the running phar, the Windows rename-locked case is a
    // captured REFUSAL instead of a raw fatal (its off-Linux runtime is
    // disclosed-unverifiable — the raiser's own posture — and the branch is
    // unit-pinned through the seam), the backup is a copy that never vacates
    // $pharPath, and every refusal grammar keeps its S12 discipline (venue
    // owns the mechanism, the caller owns the sentence).
    // ------------------------------------------------------------------

    public function testCrashBetweenStagingAndPublishLeavesTheOldPharByteIntact(): void
    {
        // Acceptance-1 pin #1: staged + verified, then the process dies at
        // the landing boundary BEFORE the venue swaps. The running phar must
        // still hold its exact old bytes — the old inline flow could only
        // claim that by renaming the binary out and back; the venue flow
        // never opens the trusted name as a sink at all.
        $artifact = $this->makeArtifact('s102-crash-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s102Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->throwPublishAt = 1; // the install dial dies after the backup leg

        $this->expectException(\RuntimeException::class);
        try {
            $command->run(new ArrayInput([]), new BufferedOutput());
        } finally {
            $this->assertStringEqualsFile(
                $this->fakePharPath(),
                'OLD-PHAR-CONTENT',
                'once-S102: a crash at the publish boundary never disturbs the running phar',
            );
        }
    }

    public function testLockedPublishRefusesWithTheOldPharUntouchedAndNoResidue(): void
    {
        // Acceptance-2 pin: the once-215 Windows branch. rename() of the
        // staged bytes onto a LOADED/MAPPED phar answers 'Access is denied'
        // on that platform; here the seam returns exactly that venue-shaped
        // refusal (a genuine AtomicWriteResult with failedLeg=publish). The
        // raiser's own disclosure travels with the pin: the runtime
        // experience of a locked target is UNVERIFIABLE off-Windows — this
        // unit pin replaces the missing platform, it does not fake one.
        $artifact = $this->makeArtifact('s102-locked-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s102Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->refusePublishAt[2] = new AtomicWriteResult(
            contentOk: false,
            failedLeg: AtomicWriteResult::LEG_PUBLISH,
            diagnostic: 'rename(/tmp/…/phpdup-running.phar.9.00112233aabb.tmp -> …): Access is denied',
        );

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Failed to install the new phar', $flat);
        $this->assertStringContainsString('the old phar is untouched', $flat, 'the rename-only venue never displaced the trusted name');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'), 'the staged download is consumed by the refusal');
        $this->assertSame([], $this->scratchGlob('*.backup.*'), 'surplus insurance does not litter a refused install');
        $this->assertSame([], $this->scratchGlob('*.phar.*.tmp'), 'no venue temp survives the refused publish');
    }

    public function testVenueMintsTheGenuineRefusedPublishRecordTheSeamSimulates(): void
    {
        // Anti-vacuity for the seam injection above: the record the lock
        // simulation returns is the SAME shape the real venue mints when
        // rename() refuses the handover — driven here on a real filesystem
        // (a directory squatting the target, the once-S38 trick). The venue
        // cleans its own temp; the trusted name is never opened.
        $dir = $this->outMirror('s102-venue-record');
        $target = $dir . '/squatted.phar';
        mkdir($target);

        $result = AtomicFileWriter::writeTempAtomic($target, 'VENUE-BYTES', 0755);

        $this->assertFalse($result->contentOk);
        $this->assertSame(AtomicWriteResult::LEG_PUBLISH, $result->failedLeg);
        $this->assertStringContainsString('rename', $result->diagnostic, 'the venue names the leg that refused');
        $this->assertNotSame('', $result->temp);
        $this->assertFileDoesNotExist($result->temp, 'the venue removes its own temp on a refused publish');
        $this->assertSame([], glob($dir . '/*.phar.*'), 'zero residue around a venue-leg refusal');
    }

    public function testPublishRefusalLeavesPreexistingTargetBytesUntouched(): void
    {
        // Acceptance-1 on the --output surface: the user's owned file stands
        // byte-identical when the landing refuses; the S12 refusal sentence
        // ('Could not move downloaded phar to: …') survives the re-home
        // verbatim; the staged temp is consumed.
        $outDir   = $this->outMirror('s102-out-refuse');
        $out      = $outDir . '/phpdup.phar';
        $original = 'USER-OWNED-BEFORE-THE-REFUSAL-' . str_repeat('u', 300);
        file_put_contents($out, $original);

        $artifact = $this->makeArtifact('s102-out-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s102Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->refusePublishAt[1] = new AtomicWriteResult(
            contentOk: false,
            failedLeg: AtomicWriteResult::LEG_PUBLISH,
            diagnostic: 'rename(...): Access is denied',
        );

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Could not move downloaded phar to: ' . $out, self::flatten($output->fetch()));
        $this->assertStringEqualsFile($out, $original);
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'the refused dial leaves zero *.phar.* residue beside the target');
    }

    public function testThePublishWindowIsOnlyEverFullyOldOrFullyNew(): void
    {
        // Acceptance-1 pin #2, REAL venue on /tmp (no seam injection): the
        // observable states of the trusted name around the swap are exactly
        // two. Before: the old bytes whole. After the rename-only publish:
        // the new bytes whole (hash-verified at the final path by the real
        // smoke). No third state exists because no leg opens the target.
        $artifact = $this->makeArtifact('s102-window-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT', 'fully old before the run');

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);

        $this->assertSame(0, $exit);
        $landed = (string)file_get_contents($this->fakePharPath());
        $this->assertSame(hash('sha256', (string)file_get_contents($artifact)), hash('sha256', $landed), 'fully new after the run');
        $this->assertSame(0755 & ~umask(), fileperms($this->fakePharPath()) & 0777, 'the venue mode leg lands the same bits the old post-rename chmod set');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
        $this->assertSame([], $this->scratchGlob('*.backup.*'));
        $this->assertSame([], $this->scratchGlob('*.phar.*.tmp'), 'the venue mint leaves nothing after the swap');
    }

    public function testRefusedRestoreStillLeavesTheBackupBytesForManualRecovery(): void
    {
        // The restore leg of the same venue: the install passes the swap but
        // fails the smoke, the backup is published back, and THAT dial is
        // refused (a locked target on restore). The once-S91 grammar holds —
        // 'Could not restore old phar either.' + a manual recovery that names
        // a backup which really exists with the old bytes.
        $artifact = $this->makeArtifact('s102-restore-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s102Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->smokeFailure = 'simulated post-install failure (once-S102 restore pin)';
        $command->refusePublishAt[3] = new AtomicWriteResult(
            contentOk: false,
            failedLeg: AtomicWriteResult::LEG_PUBLISH,
            diagnostic: 'rename(...): Access is denied',
        );

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $flat   = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('failed its post-install check', $flat);
        $this->assertStringContainsString('Automatic restore FAILED.', $flat);
        $this->assertStringContainsString('Could not restore old phar either.', $flat);
        $this->assertStringContainsString('Manual recovery: move', $flat);
        $backups = $this->scratchGlob('*.backup.*');
        $this->assertCount(1, $backups, 'the refused restore keeps the good bytes where the printed recovery can reach them');
        $this->assertStringEqualsFile($backups[0], 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testBackupCopyRefusalIsCapturedAndRefusesHonestly(): void
    {
        // The insurance leg, injected as a genuine venue create refusal
        // (LEG_CREATE: the target dir is unwritable). Pre-fix this position
        // was the UNSUPPRESSED rename that fatal-flooded the once-215
        // Windows path; now it is a captured record and one honest sentence,
        // and the dead 'Could not rename old phar to' wording must not
        // return to the source.
        $artifact = $this->makeArtifact('s102-backup-remote.phar');
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s102Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;
        $command->refusePublishAt[1] = new AtomicWriteResult(
            contentOk: false,
            failedLeg: AtomicWriteResult::LEG_CREATE,
            diagnostic: 'fopen(/tmp/…): Failed to open stream: Permission denied',
        );

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);

        $this->assertSame(1, $exit);
        $flat = self::flatten($output->fetch());
        $this->assertStringContainsString('Could not back up the old phar to:', $flat);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
        $this->assertSame([], $this->scratchGlob('*.backup.*'));

        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/UpdateCommand.php');
        self::assertIsString($source);
        // Statement-level pins (not raw substrings): the re-home narrative
        // comments quote the dead shapes as history, so the belt asserts no
        // CALL SITE carries them any more.
        self::assertStringNotContainsString('rename($pharPath, $backupPath);', $source, 'the rename-away backup never returns');
        self::assertStringNotContainsString('@rename($tmpFile, $outPath);', $source, 'the inline --out rename never returns');
        self::assertStringNotContainsString('Could not rename old phar', $source, 'the superseded sentence stays dead');
        self::assertStringNotContainsString('old phar has been restored', $source, 'no leg displaces the old bytes before the swap — nothing to restore');
        self::assertStringNotContainsString('chmod($outPath', $source, 'the post-rename chmod rides the venue mode leg');
        self::assertStringNotContainsString('chmod($pharPath', $source);
        self::assertSame(4, substr_count($source, '$this->publishStagedPhar('), 'exactly four landing dials: --out, backup, install, restore');
        self::assertStringNotContainsString('temp rename', strtolower((new UpdateCommand())->getHelp()), 'help states the venue posture, not the dead inline mechanism');
    }

    // ------------------------------------------------------------------
    // once-S44 — final-hop Content-Length, asset trust door, dev-leg binding
    // (php-dup-finder-once-109 + php-dup-finder-once-112)
    // ------------------------------------------------------------------

    public function testUnderstatedIntermediateHopCannotRefuseACompleteArtifact(): void
    {
        // once-109 hostile direction #1: a redirect whose 3xx block carries
        // a SMALLER Content-Length than the final reply. The old first-match
        // scan took the intermediate lie as the completion bound, so an
        // honest 3000-byte artifact could never "complete" — a hostile hop
        // weaponises the client's own honesty check into a truncation
        // refusal (or, flipped, an admission). Final-hop binding admits the
        // whole transfer and checks it against the FINAL reply's 3000.
        $finalBody = str_repeat('w', 3000);
        $responder = static function (string $request) use ($finalBody): string {
            if (str_contains($request, 'GET /final')) {
                return "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
                    . 'Content-Length: 3000' . "\r\n\r\n" . $finalBody;
            }
            return "HTTP/1.1 301 Moved Permanently\r\nLocation: /final\r\n"
                . "Content-Length: 40\r\n\r\n" . str_repeat('R', 40);
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 2);
        $command = $this->s91Command('http://127.0.0.1:' . $port . '/phpdup.phar');
        $dest = $this->scratchFile('understated-intermediate.bin');
        $io = $this->style($buffer);
        try {
            $ok = $command->download('http://127.0.0.1:' . $port . '/start', $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertTrue($ok, 'an intermediate hop that understates the length cannot complete-refuse the final reply');
        $this->assertSame($finalBody, (string)file_get_contents($dest), 'the bytes carried are exactly the final hop\'s body');
        $this->assertStringNotContainsString('Download incomplete', $messages);
        $this->assertStringNotContainsString('40', $messages, 'the intermediate declaration never surfaces');
    }

    public function testOverstatedIntermediateHopNeverAdmitsGarbagePastTheFinalCap(): void
    {
        // once-109 hostile direction #2: the intermediate hop OVERSTATES,
        // the final reply honestly declares 100, and 130 bytes ride the
        // stream before close. Under the old scan the 130 bound looked
        // "complete" — trailing attacker bytes got installed with a green
        // check. Final-hop binding makes the 100-byte declaration govern:
        // the excess is caught as the incomplete/disagreeing transfer.
        $finalBody = str_repeat('v', 100) . str_repeat('X', 30);
        $responder = static function (string $request) use ($finalBody): string {
            if (str_contains($request, 'GET /final')) {
                return "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
                    . "Content-Length: 100\r\n\r\n" . $finalBody;
            }
            return "HTTP/1.1 301 Moved Permanently\r\nLocation: /final\r\n"
                . "Content-Length: 130\r\n\r\n" . str_repeat('R', 130);
        };

        [$pid, $port, $server] = $this->forkHttpServer($responder, 5, 2);
        $command = $this->s91Command('http://127.0.0.1:' . $port . '/phpdup.phar');
        $dest = $this->scratchFile('overstated-intermediate.bin');
        $io = $this->style($buffer);
        try {
            $ok = $command->download('http://127.0.0.1:' . $port . '/start', $dest, $io);
            $messages = self::flatten($buffer->fetch());
        } finally {
            fclose($server);
            $this->reapForkedHttpServer($pid);
        }

        $this->assertFalse($ok, 'bytes beyond the final reply\'s declared length never complete a download');
        $this->assertStringContainsString('Download incomplete', $messages);
        $this->assertStringContainsString('expected 100 bytes, received 130', $messages,
            'the FINAL hop\'s declaration is the bound — the intermediate 130 never governs');
    }

    /** @return array<string, array{0: string}> */
    public static function untrustedAssetUrlCases(): array
    {
        return [
            'file:// path read'            => ['file:///etc/shadow'],
            'plain http on a trusted host' => ['http://objects.githubusercontent.com/x/phpdup.phar'],
            'https on an attacker host'    => ['https://evil.example/phpdup.phar'],
            'lookalike suffix host'        => ['https://objects.githubusercontent.com.evil.example/phpdup.phar'],
            'trusted-name prefix with port' => ['https://api.github.com.evil.example:8443/x'],
            'no scheme at all'             => ['phpdup.phar'],
            'unparseable'                  => ["https://exa\nmple/x"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('untrustedAssetUrlCases')]
    public function testAssetDoorRefusesEveryUntrustedShape(string $url): void
    {
        $verdict = (new S44DoorProbeCommand())->doorVerdict($url);
        $this->assertIsString($verdict, 'the door admits nothing outside https on the exact trusted hosts');
        $this->assertStringContainsString('not a trusted release-asset target', self::flatten($verdict));
    }

    /** @return array<string, array{0: string}> */
    public static function trustedAssetUrlCases(): array
    {
        return [
            'CDN signed url'   => ['https://objects.githubusercontent.com/github-production-release-asset/x/phpdup.phar?SHA256=abc&token=def'],
            'api host'         => ['https://api.github.com/repos/detain/php-dup-finder/releases/assets/1'],
            'uppercase shape'  => ['HTTPS://Objects.GitHubUserContent.COM/x'],
            'default port'     => ['https://api.github.com:443/x'],
            // parse_url keeps the dial host exact — userinfo never moves it
            // (the connection goes to the allowlisted authority regardless).
            'userinfo decoration' => ['https://evil@objects.githubusercontent.com/x'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trustedAssetUrlCases')]
    public function testAssetDoorAdmitsTheRealReleaseShapes(string $url): void
    {
        $this->assertNull((new S44DoorProbeCommand())->doorVerdict($url));
    }

    public function testUntrustedPharAssetIsRefusedBeforeAnyFetch(): void
    {
        // once-112 end-to-end: the door binds inside execute() ahead of
        // every download dial — the counting seam proves zero fetches, the
        // untouched phar + zero temps prove zero writes.
        $command = $this->s99Command('v9.9.9', '0.0.0');
        $command->releasePayload = [
            'tag_name'     => 'v9.9.9',
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [
                ['name' => 'phpdup.phar', 'browser_download_url' => 'https://evil.example/phpdup.phar'],
            ],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('phpdup.phar', $messages);
        $this->assertStringContainsString('not a trusted release-asset target', $messages);
        $this->assertStringContainsString('Nothing was fetched or written', $messages);
        $this->assertStringNotContainsString('https://evil.example/phpdup.phar', $messages,
            'only the normalized scheme://host is echoed — the raw payload URL never reaches the terminal');
        $this->assertSame(0, $command->downloadCalls, 'refusal happens before any download dial');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'), 'a door refusal leaves no temp residue');
    }

    public function testUntrustedManifestAssetIsRefusedBeforeAnyFetch(): void
    {
        // The phar URL alone is never enough: the pair rides the same door.
        // Phar here is a trusted file:// fixture seam — the manifest is the
        // hostile one, and the whole run (including the honest phar) stays
        // undialed because admission covers every advertised asset.
        $command = $this->s99Command('v9.9.9', '0.0.0');
        $command->releasePayload = [
            'tag_name'     => 'v9.9.9',
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [
                ['name' => 'phpdup.phar', 'browser_download_url' => 'file://' . $this->makeArtifact('door-phar.phar')],
                ['name' => 'phpdup.release.json', 'browser_download_url' => 'http://objects.githubusercontent.com/m'],
            ],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput([]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('phpdup.release.json', $messages);
        $this->assertStringContainsString('not a trusted release-asset target', $messages);
        $this->assertSame(0, $command->downloadCalls, 'no asset of a refused release is fetched at all');
    }

    // -- shell-S39: venue scheme front-gate (php-dup-finder-shell-040) ----

    /**
     * Scheme matrix on the REAL venue grammar (no fixture seam). Note the
     * deliberate asymmetry beside the once-S44 door: 'HTTPS:// shapes are
     * ADMITTED by the door (parse_url + strtolower) and REFUSED here —
     * the venue law is the literal lowercase prefix, strictly.
     *
     * @return array<string, array{0: string, 1: ?string}> url => expected refusal sentence tail (null = admitted)
     */
    public static function venueSchemeMatrixCases(): array
    {
        return [
            'https admitted'        => ['https://objects.githubusercontent.com/x/phpdup.phar', null],
            'https with token'      => ['https://api.github.com/x?token=abc', null],
            'plain http refused'    => ['http://objects.githubusercontent.com/x/phpdup.phar', 'scheme "http" given'],
            'file read refused'     => ['file:///etc/shadow', 'scheme "file" given'],
            'php stream refused'    => ['php://filter/read=convert.base64-encode/resource=x', 'scheme "php" given'],
            'uppercase refused'     => ['HTTPS://objects.githubusercontent.com/x', 'scheme "HTTPS" given'],
            'mixed case refused'    => ['HtTpS://api.github.com/x', 'scheme "HtTpS" given'],
            'no scheme refused'     => ['phpdup.phar', 'no scheme prefix given'],
            'leading space refused' => [' https://api.github.com/x', 'no scheme prefix given'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('venueSchemeMatrixCases')]
    public function testVenueSchemeGateMatrix(string $url, ?string $expectedTail): void
    {
        $verdict = (new S39VenueProbeCommand())->venueVerdict($url);
        if ($expectedTail === null) {
            $this->assertNull($verdict, 'the literal lowercase https:// prefix is admitted');
            return;
        }
        $this->assertIsString($verdict);
        $this->assertStringContainsString(
            'this venue downloads only over the literal lowercase https:// scheme',
            $verdict,
        );
        $this->assertStringContainsString($expectedTail, $verdict,
            'the refusal names the offending scheme as written');
    }

    public function testVenueSchemeRefusalOpensNothingWritesNothing(): void
    {
        // Refusal-BEFORE-OPEN, observably: a file:// destination carrying a
        // sentinel keeps its bytes (the venue's fopen($dest,'wb') would have
        // truncated it); a fresh destination is never created; and an
        // http:// refusal on a port nothing listens on still carries the
        // scheme sentence — a leg that reached the open would fail silently
        // (fopen false, no venue error), so the message alone proves the
        // gate fired ahead of the dial. Structural ordering is the next pin.
        $sentinelPath = $this->scratchFile('s39-sentinel-dest');
        file_put_contents($sentinelPath, 'SENTINEL-BYTES');
        $freshPath = $this->scratchDir() . '/s39-fresh-dest';
        clearstatcache();
        $this->assertFileDoesNotExist($freshPath);

        $ioBuffer = new BufferedOutput();
        $io = $this->style($ioBuffer);
        $probe = new S39VenueProbeCommand();

        foreach ([
            'file://' . $sentinelPath,
            'file://' . $freshPath,
            'php://memory',
            'http://127.0.0.1:1/phpdup.phar',
        ] as $url) {
            $this->assertFalse(
                $probe->driveDownload($url, $freshPath, $io),
                "the venue refuses {$url} with false",
            );
        }

        $messages = self::flatten($ioBuffer->fetch());
        $this->assertStringContainsString('Download refused:', $messages);
        $this->assertStringContainsString('scheme "file"', $messages);
        $this->assertStringContainsString('scheme "php"', $messages);
        $this->assertStringContainsString('scheme "http"', $messages);
        $this->assertStringContainsString('Nothing was opened or written', $messages);
        $this->assertStringNotContainsString('not a trusted release-asset target', $messages,
            'the venue grammar is distinct from the door grammar');
        $this->assertFileDoesNotExist($freshPath, 'no destination was created by a refused leg');
        $this->assertStringEqualsFile($sentinelPath, 'SENTINEL-BYTES',
            'a pre-existing destination is never truncated by a refused leg');
    }

    public function testVenueGateAnchoredAheadOfEveryOpenInRealSource(): void
    {
        // The refusal-before-open promise is a code-ORDER property of the
        // real venue (downloadFile is overridden wholesale by the out-of-
        // lock subclasses, so runtime pins cannot see inside it): the gate
        // must sit ahead of every stream touch in the function body, the
        // flag must have no line in it, and the grammar must have exactly
        // the one definition + the venue's dial call sites in src.
        // E-23 strengthened the raw-touch half of this pin: the venue's
        // hand-rolled arms are consolidated onto Util/Http, so the raw
        // context/open tokens must NOT appear anywhere in the file any
        // more — and the gate now has to precede the consolidated dial
        // AND the first hop refusal, both.
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Cli/UpdateCommand.php');
        $this->assertIsString($source);

        $start = strpos($source, 'protected function downloadFile');
        $this->assertIsInt($start, 'expected the downloadFile declaration');
        $rest = substr($source, $start + strlen('protected function downloadFile'));
        $tail = strpos($rest, "\n    protected function ");
        $this->assertIsInt($tail, 'expected the next declaration after downloadFile');
        $arm = substr($rest, 0, $tail);

        $gateAt   = strpos($arm, '$this->downloadSchemeRefusal($url)');
        $dialAt   = strpos($arm, 'Http::streamGetOpen');
        $hopRefAt = strpos($arm, '$this->redirectHopRefusal(');
        $this->assertIsInt($gateAt);
        $this->assertIsInt($dialAt);
        $this->assertIsInt($hopRefAt);
        $this->assertLessThan($dialAt, $gateAt, 'the scheme gate precedes the consolidated dial');
        $this->assertLessThan($hopRefAt, $gateAt,
            'the entry gate leads the redirect-hop gate too — verdict order gate -> dial -> hop gate');
        // E-23: the venue owns NO raw stream transport any more — the
        // forbidden tokens are absent from the WHOLE file, the strongest
        // possible shape of "refused before any open".
        $this->assertStringNotContainsString('stream_context_create', $source,
            'no raw context build may survive in the update venue (E-23)');
        $this->assertStringNotContainsString('LegacyStreamPost', $source,
            'no legacy arm bypass: every version split lives in Util/Http now (E-23)');
        $this->assertStringNotContainsString('http_get_last_response_headers(', $arm,
            'the venue does not read wrapper headers itself — the Http leg owns it (E-23)');
        $this->assertSame(1, substr_count($arm, 'downloadSchemeRefusal'),
            'one gate call in the venue body — the grammar stays single-minted');
        $this->assertSame(3, substr_count($source, 'downloadSchemeRefusal('),
            'one definition + the entry call + the redirect-hop call — no fourth dial may adopt the gate silently (E-23 re-pin: the hop call is the plan\'s effective-url re-check)');
        $this->assertStringNotContainsString('$devAllowUnsigned', $arm,
            'the dev flag has no variable line in the venue: there is nothing to bypass');
        $this->assertStringNotContainsString('getOption', $arm,
            'the venue never re-reads input options — scheme law holds regardless');
    }

    public function testDevAllowUnsignedCannotCarryFileUrlPastVenueGate(): void
    {
        // --dev-allow-unsigned removes the MANIFEST requirement, not the
        // venue scheme law. The door seam admits the file:// fixture (as
        // in every mock-transport leg) and the flag admits the unsigned
        // phar leg — yet the REAL venue grammar (venueGateRereal) still
        // refuses at downloadFile: one dial entered, zero bytes moved, no
        // temp residue, the old phar byte-intact, and the refusal sentence
        // names the scheme (venue grammar, not the door's).
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $command = new S99UpdateCommand();
        $command->fakePharPath    = $this->fakePharPath();
        $command->versionValue    = '0.0.0';
        $command->venueGateRereal = true;
        $command->releasePayload = [
            'tag_name'     => 'v9.9.9',
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [
                ['name' => 'phpdup.phar', 'browser_download_url' => 'file://' . $this->makeArtifact('s39-unsigned.phar')],
            ],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Download refused:', $messages);
        $this->assertStringContainsString('scheme "file"', $messages,
            'the flag carries the leg past the door seam, never past the venue scheme law');
        $this->assertStringContainsString('Download of phar failed.', $messages);
        $this->assertSame(1, $command->downloadCalls,
            'the phar leg reached the venue exactly once (the refusal is the venue verdict, not a skipped dial)');
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'), 'a venue refusal leaves no temp residue');
    }

    public function testDevFlagOverSignedPairStillVerifies(): void
    {
        // once-112 second half: --dev-allow-unsigned means "this release has
        // nothing to verify", NOT "skip what is there to verify". With the
        // full signed pair present, verification runs, the pin is minted,
        // and the flag's inertness is disclosed — never silently honoured.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(0, $exit);
        $this->assertSame(1, $command->realVerifyCalls, 'the signed pair is verified despite the dev flag');
        $this->assertStringContainsString('--dev-allow-unsigned IGNORED', $messages);
        $this->assertStringNotContainsString('INSTALLING WITHOUT INTEGRITY VERIFICATION', $messages,
            'the unsigned banner is reserved for genuinely unsigned releases');
        $this->assertStringEqualsFile($this->fakePharPath(), (string)file_get_contents($artifact));
    }

    public function testDevFlagCannotPushATamperedArtifactPastAPresentManifest(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        file_put_contents($artifact, 'ATTACKER-EXCESS', FILE_APPEND);

        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(1, $exit, 'a manifest-pinned hash mismatch refuses even under the dev flag');
        $this->assertStringContainsString('does not match the signed manifest', $messages);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testDevFlagWithPlaceholderKeyOverSignedPairRefuses(): void
    {
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = UpdateCommand::VERIFICATION_KEY_PLACEHOLDER;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not bypass signature verification', $messages);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
    }

    public function testPartialManifestPairRefusedEvenWithDevFlag(): void
    {
        // Half an integrity claim is a corrupt release shape, not an
        // unsigned one: the flag's contract covers releases with NO
        // manifest, and this leg is the manifest-without-signature arm.
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        unset($sig);
        $command = $this->s05Command($artifact, $manifest, null);

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--dev-allow-unsigned' => true]), $output);
        $messages = self::flatten($output->fetch());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('without its signature', $messages);
        $this->assertStringEqualsFile($this->fakePharPath(), 'OLD-PHAR-CONTENT');
        $this->assertSame([], $this->scratchGlob('*.tmp.*'));
    }

    public function testUntrustedAssetRefusalLeavesNoOutputResidue(): void
    {
        // Acceptance leg 3's refusal half: with --output the door fires
        // before ANY write — the visible target never exists, the out dir
        // stays empty (S38 tmp discipline plus once-S44 admission).
        $outDir = $this->outMirror('s44-door-out');
        $out    = $outDir . '/phpdup.phar';

        $command = $this->s99Command('v9.9.9', '0.0.0');
        $command->releasePayload = [
            'tag_name'     => 'v9.9.9',
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [
                ['name' => 'phpdup.phar', 'browser_download_url' => 'https://evil.example/phpdup.phar'],
            ],
        ];

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--output' => $out]), $output);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not a trusted release-asset target', self::flatten($output->fetch()));
        $this->assertFileDoesNotExist($out);
        $this->assertSame([], glob($outDir . '/*'), 'zero residue of any kind before the target dir');
        $this->assertSame(0, $command->downloadCalls);
    }

    public function testDevOverSignedPairCompletesOutputInstallThroughRealRename(): void
    {
        // The once-109 evidence note "--output leg also never
        // smoke-tested" extended to its once-S44 shape: the dev-flag-over-
        // pair leg must complete the FULL round trip — verify, same-dir
        // temp, real rename onto the visible path — with zero residue.
        $outDir   = $this->outMirror('s44-verified-out');
        $out      = $outDir . '/phpdup.phar';
        $artifact = $this->makeArtifact();
        [$manifest, $sig] = $this->makeSignedManifestPair($artifact, self::TAG, self::RAW_KEY);
        $command = $this->s05Command($artifact, $manifest, $sig);
        $command->keyOverride = self::RAW_KEY;

        $output = new BufferedOutput();
        $exit   = $command->run(new ArrayInput(['--dev-allow-unsigned' => true, '--output' => $out]), $output);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $command->realVerifyCalls);
        $this->assertStringContainsString('written to:', self::flatten($output->fetch()));
        $this->assertStringEqualsFile($out, (string)file_get_contents($artifact));
        $this->assertSame([], glob($outDir . '/*.phar.*'), 'the completed install leaves no temp behind');
    }

    // -- helpers ---------------------------------------------------------

    private function scratchDir(): string
    {
        if ($this->s36Scratch === null) {
            $this->s36Scratch = sys_get_temp_dir() . '/phpdup-s36-' . bin2hex(random_bytes(6));
            mkdir($this->s36Scratch, 0700);
        }
        return $this->s36Scratch;
    }

    private function scratchFile(string $name): string
    {
        return $this->scratchDir() . '/' . $name;
    }

    /**
     * Writable mirror directory for the once-S38 --out legs — always under
     * the /tmp scratch root, never the checkout. $mode lets a leg lock the
     * dir down (0500) to force the refusal shape it pins.
     */
    private function outMirror(string $name, int $mode = 0700): string
    {
        $dir = $this->scratchFile($name);
        $this->assertNotFalse(mkdir($dir, $mode));
        return $dir;
    }

    /** @return list<string> */
    private function scratchGlob(string $pattern): array
    {
        return glob($this->scratchDir() . '/' . $pattern) ?: [];
    }

    /** @return resource */
    private function tempStream(string $contents)
    {
        $h = fopen('php://temp', 'r+b');
        $this->assertIsResource($h);
        $this->assertGreaterThan(0, fwrite($h, $contents));
        rewind($h);
        return $h;
    }

    /** @return resource */
    private function openOut(string $path)
    {
        $h = fopen($path, 'wb');
        $this->assertIsResource($h);
        return $h;
    }

    private function style(BufferedOutput &$buffer = null): SymfonyStyle
    {
        $buffer ??= new BufferedOutput();
        return new SymfonyStyle(new ArrayInput([]), $buffer);
    }

    private function fakePharPath(): string
    {
        return $this->scratchFile('phpdup-running.phar');
    }

    // -- once-S05 fixture builders ----------------------------------------

    private function makeArtifact(string $name = 'remote.phar'): string
    {
        $path = $this->scratchFile($name);
        file_put_contents($path, 'S05-PHAR-BYTES-' . str_repeat('q', 5000));
        return $path;
    }

    /**
     * Build + sign a manifest for the artifact, byte-for-byte the release.yml
     * formula: JSON envelope (schema 1, tag, file, sha256) and
     * hash_hmac_file over the manifest FILE bytes with the RAW key string.
     *
     * $fieldOverrides (fix r1 M-1; replaces the previously-unused raw
     * $shaOverride knob) lets one builder mint MALFORMED envelopes — e.g.
     * ['schema' => 2] or ['sha256' => 'nothex'] — still signed so the HMAC
     * leg passes and validateManifest arms are what refuses.
     *
     * @param array<string, mixed>|null $fieldOverrides
     * @return array{0: string, 1: string} [manifestPath, signaturePath]
     */
    private function makeSignedManifestPair(string $artifactPath, string $tag, string $key, ?array $fieldOverrides = null): array
    {
        $manifest = $this->scratchFile(($fieldOverrides === null ? '' : 'malformed-') . $tag . '.release.json');
        $sha = hash_file('sha256', $artifactPath);
        if ($sha === false) {
            $this->fail('cannot hash artifact');
        }
        file_put_contents($manifest, json_encode(array_merge([
            'schema' => 1,
            'tag'    => $tag,
            'file'   => 'phpdup.phar',
            'sha256' => $sha,
        ], $fieldOverrides ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $sig = $this->scratchFile($tag . '.release.json.sig');
        file_put_contents($sig, hash_hmac_file('sha256', $manifest, $key));
        return [$manifest, $sig];
    }

    private function s05Command(
        string $artifactPath,
        ?string $manifestPath,
        ?string $sigPath,
        string $tag = self::TAG,
    ): S05UpdateCommand {
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');

        $command = new S05UpdateCommand();
        $command->fakePharPath = $this->fakePharPath();

        $assets = [['name' => 'phpdup.phar', 'browser_download_url' => 'file://' . $artifactPath]];
        if ($manifestPath !== null) {
            $command->manifestUrl = 'file://' . $manifestPath;
            $assets[] = ['name' => 'phpdup.release.json', 'browser_download_url' => $command->manifestUrl];
        }
        if ($sigPath !== null) {
            $assets[] = ['name' => 'phpdup.release.json.sig', 'browser_download_url' => 'file://' . $sigPath];
        }
        $command->releasePayload = [
            'tag_name'     => $tag,
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => $assets,
        ];

        $app = new Application('phpdup', '0.0.0');
        $app->add($command);
        return $command;
    }

    /**
     * once-S102 harness: same real-verify transport as s05Command, with the
     * landing seam's dial steered per call position (see S102UpdateCommand).
     */
    private function s102Command(
        string $artifactPath,
        ?string $manifestPath,
        ?string $sigPath,
        string $tag = self::TAG,
    ): S102UpdateCommand {
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');

        $command = new S102UpdateCommand();
        $command->fakePharPath = $this->fakePharPath();

        $assets = [['name' => 'phpdup.phar', 'browser_download_url' => 'file://' . $artifactPath]];
        if ($manifestPath !== null) {
            $command->manifestUrl = 'file://' . $manifestPath;
            $assets[] = ['name' => 'phpdup.release.json', 'browser_download_url' => $command->manifestUrl];
        }
        if ($sigPath !== null) {
            $assets[] = ['name' => 'phpdup.release.json.sig', 'browser_download_url' => 'file://' . $sigPath];
        }
        $command->releasePayload = [
            'tag_name'     => $tag,
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => $assets,
        ];

        $app = new Application('phpdup', '0.0.0');
        $app->add($command);
        return $command;
    }

    // -- shell-S36 fixture builder -----------------------------------------

    private function s36Command(bool $failPharDownload = false, bool $failSigDownload = false): TestUpdateCommand
    {
        $pharSrc = $this->scratchFile('remote.phar');
        $sigSrc = $this->scratchFile('remote.phar.sig');
        $manifestSrc = $this->scratchFile('remote.release.json');
        $pharBytes = 'NEW-PHAR-BYTES-' . str_repeat('z', 70000);
        file_put_contents($pharSrc, $pharBytes);
        // once-S05 asset model: a well-formed manifest (its sha256 matches
        // the served bytes — validateManifest + the hash pin are REAL in
        // this leg too) and a 64-hex signature file (the format guard is
        // real; the HMAC check itself stays mocked via the seam).
        file_put_contents($manifestSrc, json_encode([
            'schema' => 1,
            'tag'    => 'v9.9.9-s36',
            'file'   => 'phpdup.phar',
            'sha256' => hash('sha256', $pharBytes),
        ], JSON_PRETTY_PRINT) . "\n");
        file_put_contents($sigSrc, str_repeat('ab', 32));
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');

        $command = new TestUpdateCommand(TestUpdateCommand::MODE_S36);
        $command->fakePharPath = $this->fakePharPath();
        $command->pharUrl = 'file://' . $pharSrc;
        $command->sigUrl = 'file://' . $sigSrc;
        $command->failPharDownload = $failPharDownload;
        $command->failSigDownload = $failSigDownload;
        $command->releasePayload = [
            'tag_name'     => 'v9.9.9-s36',
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [
                ['name' => 'phpdup.phar', 'browser_download_url' => $command->pharUrl],
                ['name' => 'phpdup.release.json', 'browser_download_url' => 'file://' . $manifestSrc],
                ['name' => 'phpdup.release.json.sig', 'browser_download_url' => $command->sigUrl],
            ],
        ];

        $app = new Application('phpdup', '0.0.0');
        $app->add($command);
        return $command;
    }

    /** @return resource */
    private static function openWrapper(string $url)
    {
        if (!in_array('s36-false-read', stream_get_wrappers(), true)) {
            stream_wrapper_register('s36-false-read', S36FalseReadStream::class);
        }
        if (!in_array('s36-stalled-read', stream_get_wrappers(), true)) {
            stream_wrapper_register('s36-stalled-read', S36StalledReadStream::class);
        }
        $h = fopen($url, 'rb');
        if ($h === false) {
            throw new \RuntimeException('cannot open test wrapper ' . $url);
        }
        return $h;
    }

    /**
     * Write-mode counterpart of openWrapper() for sinks that steer the
     * destination handle itself (the failing-flush seam).
     *
     * @return resource
     */
    private static function openWriteWrapper(string $url)
    {
        if (!in_array('s36-failing-flush', stream_get_wrappers(), true)) {
            stream_wrapper_register('s36-failing-flush', S36FailingFlushStream::class);
        }
        $h = fopen($url, 'wb');
        if ($h === false) {
            throw new \RuntimeException('cannot open test write wrapper ' . $url);
        }
        return $h;
    }

    // -- once-S91 harness -------------------------------------------------

    /**
     * A well-formed release payload pointing every asset at a local path —
     * served over the fake server so the REAL transport reads it off a
     * socket instead of a substituted seam.
     */
    private static function releasePayloadJson(string $pharUrl, string $manifestPath, string $sigPath): string
    {
        return (string)json_encode([
            'tag_name'     => self::TAG,
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [
                ['name' => 'phpdup.phar', 'browser_download_url' => $pharUrl],
                ['name' => 'phpdup.release.json', 'browser_download_url' => 'file://' . $manifestPath],
                ['name' => 'phpdup.release.json.sig', 'browser_download_url' => 'file://' . $sigPath],
            ],
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Build a wire reply with an honest Content-Length for the given body
     * (pass the raw string yourself when the case needs a LYING length —
     * that is the truncation pin's whole point).
     *
     * @param array<string, string> $headers
     */
    private static function httpReply(string $statusLine, array $headers, string $body): string
    {
        $lines = ['HTTP/1.1 ' . $statusLine];
        $headers['Content-Length'] = (string)strlen($body);
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /**
     * SymfonyStyle wraps error blocks at the terminal width; flatten the
     * whitespace so a promise can be pinned as a whole sentence (the words
     * are the contract, the line breaks are decoration).
     */
    private static function flatten(string $messages): string
    {
        return (string)preg_replace('/\s+/', ' ', $messages);
    }

    /** @param string $apiUrl loopback fake-server URL the REAL transport dials */
    private function s91Command(string $apiUrl): S91UpdateCommand
    {
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');

        $command = new S91UpdateCommand();
        $command->fakePharPath = $this->fakePharPath();
        $command->apiUrl       = $apiUrl;

        $app = new Application('phpdup', '0.0.0');
        $app->add($command);
        return $command;
    }

    /**
     * once-S99 harness: drives the REAL execute() body with a steerable
     * running version and — in fake-transport mode — an injected 2xx
     * release payload; with releasePayload null the REAL fetchJson dials
     * apiUrl (forked loopback server only, never anything else). Every
     * downloadFile call is counted so the gate's short-circuit promise is
     * observable, not inferred from absence of output.
     */
    private function s99Command(string $tag, string $running): S99UpdateCommand
    {
        file_put_contents($this->fakePharPath(), 'OLD-PHAR-CONTENT');

        $command = new S99UpdateCommand();
        $command->fakePharPath = $this->fakePharPath();
        $command->versionValue = $running;
        $command->releasePayload = [
            'tag_name'     => $tag,
            'prerelease'   => false,
            'draft'        => false,
            'published_at' => '2026-01-01T00:00:00Z',
            'assets'       => [],
        ];
        return $command;
    }

    /**
     * Forked one-shot loopback HTTP server — the house harness, mirrored
     * from tests/Unit/Util/HttpTest.php (ephemeral port, poll-until-deadline
     * reaping, no fixed sleeps, no resolver traffic, no external network).
     *
     * @param callable(string): string $responseFor
     * @return array{0: int, 1: int, 2: resource} [pid, port, listener]
     */
    private function forkHttpServer(callable $responseFor, int $acceptTimeoutSec = 5, int $serveCount = 1): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('forked HTTP server requires pcntl_fork/pcntl_waitpid');
        }
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('forked HTTP server reaper requires posix_kill');
        }
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("loopback bind unavailable: $errstr");
        }
        $name = (string)stream_socket_get_name($server, false);
        $port = (int)substr($name, (int)strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($server);
            $this->markTestSkipped('pcntl_fork failed');
        }
        if ($pid === 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $served = 0;
            for ($i = 0; $i < $serveCount; $i++) {
                $conn = @stream_socket_accept($server, $acceptTimeoutSec);
                if ($conn === false) {
                    break;
                }
                $served++;
                stream_set_timeout($conn, $acceptTimeoutSec);
                $request = '';
                while (!str_contains($request, "\r\n\r\n")) {
                    $chunk = fread($conn, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $request .= $chunk;
                }
                if (preg_match('/^Content-Length: (\d+)$/mi', $request, $m) === 1) {
                    $remaining = (int)$m[1];
                    while ($remaining > 0) {
                        $chunk = fread($conn, min(8192, $remaining));
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        $remaining -= strlen($chunk);
                    }
                }
                @fwrite($conn, $responseFor($request));
                fclose($conn);
            }
            fclose($server);
            exit($served > 0 ? 0 : 1);
        }
        return [$pid, $port, $server];
    }

    /**
     * Bounded reap (poll-until-deadline, house discipline): the child
     * finishes by serving or by accept-timeout. Anything else is a hung
     * transport — kill and fail loudly.
     */
    private function reapForkedHttpServer(int $pid): void
    {
        $status   = 0;
        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            $reaped = pcntl_waitpid($pid, $status, WNOHANG);
            if ($reaped === $pid) {
                return;
            }
            if ($reaped === -1) {
                $this->fail("pcntl_waitpid failed for forked server $pid");
            }
            usleep(20_000);
        }
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        $this->fail("forked HTTP server $pid never finished — client stalled or never connected");
    }
}

/**
 * once-S91 harness: drives the REAL metadata transport (fetchJson) and the
 * REAL download leg against the forked loopback server above. Only the
 * environment seams are steered — phar path, API URL, verification key,
 * GITHUB_TOKEN. Nothing here dials anything but 127.0.0.1.
 */
class S91UpdateCommand extends UpdateCommand
{
    public string $fakePharPath = '';

    public string $apiUrl = '';

    public ?string $keyOverride = null;

    public string $tokenValue = '';

    /** Public pass-through so the wire legs can drive the real downloadFile. */
    public function download(string $url, string $dest, SymfonyStyle $io): bool
    {
        return $this->downloadFile($url, $dest, $io);
    }

    /** Public pass-through for the post-install check primitive. */
    public function smokePublic(string $pharPath, ?string $pinnedSha256): ?string
    {
        return $this->smokeInstalledPhar($pharPath, $pinnedSha256);
    }

    #[\Override]
    protected function releasesApiUrl(): string
    {
        return $this->apiUrl;
    }

    #[\Override]
    protected function runningPharPath(): string
    {
        return $this->fakePharPath;
    }

    #[\Override]
    protected function runningVersion(): string
    {
        return '0.0.0';
    }

    #[\Override]
    protected function githubToken(): string
    {
        return $this->tokenValue;
    }

    /**
     * once-S44 test seam: file:// is the mock-transport fixture idiom (the
     * same perimeter seam as releasesApiUrl()); every other URL is judged
     * by the REAL door grammar.
     */
    #[\Override]
    protected function assetUrlRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') ? null : parent::assetUrlRefusal($url);
    }

    /**
     * shell-S39 test seam (mirrors the door seam above): the file://
     * mock-transport fixture idiom and the forked-loopback http wire legs
     * pass; every other URL faces the REAL venue scheme grammar.
     */
    #[\Override]
    protected function downloadSchemeRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') || str_starts_with($url, 'http://127.0.0.1:')
            ? null
            : parent::downloadSchemeRefusal($url);
    }

    #[\Override]
    protected function resolveVerificationKey(): string
    {
        return $this->keyOverride ?? parent::resolveVerificationKey();
    }
}

/**
 * once-S05 harness: real UpdateCommand::execute() + real verifySignature
 * over mock file:// transport; only the environment seams (phar path,
 * release metadata, key, manifest-download failure) are steered.
 */
class S05UpdateCommand extends UpdateCommand
{
    public string $fakePharPath = '';

    /** @var array<string, mixed> */
    public array $releasePayload = [];

    public ?string $keyOverride = null;

    public string $manifestUrl = '';

    public bool $failManifestDownload = false;

    public int $realVerifyCalls = 0;

    /**
     * once-S91: steer the post-install check's outcome without faking the
     * swap itself (the reason string flows into the honest refusal text).
     */
    public ?string $smokeFailure = null;

    public function keyIsPlaceholder(): bool
    {
        return $this->verificationKeyIsPlaceholder();
    }

    public function verifyDirect(string $payloadFile, string $expectedSig): bool
    {
        return $this->verifySignature($payloadFile, $expectedSig);
    }

    #[\Override]
    protected function runningPharPath(): string
    {
        return $this->fakePharPath;
    }

    #[\Override]
    protected function runningVersion(): string
    {
        return '0.0.0';
    }

    #[\Override]
    protected function githubToken(): string
    {
        return '';
    }

    #[\Override]
    protected function fetchJson(string $url, array $headers): array
    {
        // once-S91 struct contract: a mocked payload is a trusted HTTP 2xx
        // reply (the honest-status legs drive the REAL transport instead —
        // see S91UpdateCommand).
        return ['status' => 200, 'json' => $this->releasePayload, 'retryAfter' => null];
    }

    #[\Override]
    protected function smokeInstalledPhar(string $pharPath, ?string $pinnedSha256): ?string
    {
        return $this->smokeFailure ?? parent::smokeInstalledPhar($pharPath, $pinnedSha256);
    }

    #[\Override]
    protected function resolveVerificationKey(): string
    {
        return $this->keyOverride ?? parent::resolveVerificationKey();
    }

    #[\Override]
    protected function verifySignature(string $payloadFile, string $expectedSig): bool
    {
        $this->realVerifyCalls++;
        return parent::verifySignature($payloadFile, $expectedSig);
    }

    /**
     * once-S44 test seam (see S91UpdateCommand): the file:// fixture idiom
     * passes, everything else faces the REAL door grammar.
     */
    #[\Override]
    protected function assetUrlRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') ? null : parent::assetUrlRefusal($url);
    }

    /**
     * shell-S39 test seam (see S91UpdateCommand): the file:// fixture
     * idiom and the loopback http legs pass, everything else faces the
     * REAL venue scheme grammar.
     */
    #[\Override]
    protected function downloadSchemeRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') || str_starts_with($url, 'http://127.0.0.1:')
            ? null
            : parent::downloadSchemeRefusal($url);
    }

    #[\Override]
    protected function downloadFile(string $url, string $dest, SymfonyStyle $io): bool
    {
        if ($this->failManifestDownload && $url === $this->manifestUrl) {
            return false;
        }
        return parent::downloadFile($url, $dest, $io);
    }
}

/**
 * once-S102 harness: the landing seam as a pure dial. Overrides
 * publishStagedPhar() per CALL POSITION (the flow's dials are 1=backup copy
 * / install publish, 2=install publish / restore publish, 3=restore
 * publish), so the Windows rename-locked refusal and the crash window can
 * be simulated at the filesystem boundary WITHOUT Windows (php-dup-
 * finder-once-215, runtime-unverifiable — disclosed). A steered call moves
 * no bytes: the venue is never reached, exactly the property the pins
 * verify. Everything else rides the real S05 execute()/verify path.
 */
class S102UpdateCommand extends S05UpdateCommand
{
    /** @var array<int,AtomicWriteResult> refusal record keyed by 1-based call index */
    public array $refusePublishAt = [];

    public ?int $throwPublishAt = null;

    /** @var list<string> target paths the seam was dialed with, in order */
    public array $publishTargets = [];

    #[\Override]
    protected function publishStagedPhar(string $sourcePath, string $targetPath): AtomicWriteResult
    {
        $index = count($this->publishTargets) + 1;
        $this->publishTargets[] = $targetPath;

        if ($this->throwPublishAt === $index) {
            throw new \RuntimeException('simulated landing-boundary crash (once-S102 pin)');
        }
        if (isset($this->refusePublishAt[$index])) {
            return $this->refusePublishAt[$index];
        }

        return parent::publishStagedPhar($sourcePath, $targetPath);
    }
}

/**
 * once-S05 fix r1 (L-2) harness: a ConsoleOutputInterface double so the
 * error-stream half of the dev-unsigned banner becomes assertable. The main
 * stream is this object's own BufferedOutput buffer (SymfonyStyle writes
 * land there); getErrorOutput() returns the separate stderr buffer.
 */
class S05ConsoleOutput extends BufferedOutput implements ConsoleOutputInterface
{
    public function __construct(private OutputInterface $error)
    {
        parent::__construct();
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->error;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        $this->error = $error;
    }

    public function section(): ConsoleSectionOutput
    {
        throw new \LogicException('section() is not modeled by the S05 console-output double');
    }
}

class TestUpdateCommand extends UpdateCommand
{
    public const MODE_S36 = 's36';

    private string $mode;

    // shell-S36 controls (only consulted in MODE_S36)
    public ?string $fakePharPath = null;

    /** @var array<string, mixed>|null */
    public ?array $releasePayload = null;
    public string $pharUrl = '';
    public string $sigUrl = '';
    public bool $failPharDownload = false;
    public bool $failSigDownload = false;
    public int $verifySignatureCalls = 0;
    public bool $verifyResult = true;

    public function __construct(string $mode)
    {
        parent::__construct();
        $this->mode = $mode;
    }

    /**
     * Public pass-through onto the download seam (pipeStream) so unit
     * tests can drive stream resources directly.
     *
     * @param resource $in
     * @param resource $out
     */
    public function pipe($in, $out, ?int $expectedBytes, SymfonyStyle $io): bool
    {
        return $this->pipeStream($in, $out, $expectedBytes, $io);
    }

    protected function verifySignature(string $pharFile, string $expectedSig): bool
    {
        if ($this->mode === self::MODE_S36) {
            $this->verifySignatureCalls++;
            return $this->verifyResult;
        }
        return parent::verifySignature($pharFile, $expectedSig);
    }

    /**
     * once-S05 asset model: execute() refuses on a placeholder key before
     * any download — the S36 legs supply a test key through this seam.
     */
    protected function resolveVerificationKey(): string
    {
        return 's36-raw-test-key';
    }

    protected function githubToken(): string
    {
        return '';
    }

    protected function runningVersion(): string
    {
        return '0.0.0';
    }

    protected function runningPharPath(): string
    {
        return $this->mode === self::MODE_S36 ? (string)$this->fakePharPath : parent::runningPharPath();
    }

    protected function fetchJson(string $url, array $headers): array
    {
        if ($this->mode === self::MODE_S36 && $this->releasePayload !== null) {
            // once-S91 struct contract: the S36 mock is a trusted 2xx reply.
            return ['status' => 200, 'json' => $this->releasePayload, 'retryAfter' => null];
        }
        return parent::fetchJson($url, $headers);
    }

    /**
     * once-S44 test seam (see S91UpdateCommand): the file:// fixture idiom
     * passes, everything else faces the REAL door grammar.
     */
    protected function assetUrlRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') ? null : parent::assetUrlRefusal($url);
    }

    /**
     * shell-S39 test seam (see S91UpdateCommand): the file:// fixture
     * idiom and the loopback http legs pass, everything else faces the
     * REAL venue scheme grammar.
     */
    protected function downloadSchemeRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') || str_starts_with($url, 'http://127.0.0.1:')
            ? null
            : parent::downloadSchemeRefusal($url);
    }

    protected function downloadFile(string $url, string $dest, SymfonyStyle $io): bool
    {
        if ($this->mode === self::MODE_S36) {
            if ($this->failPharDownload && $url === $this->pharUrl) {
                // A torn transfer leaves partial bytes at $dest and the
                // caller owns cleanup (@unlink in execute()'s phar leg).
                // Writing real bytes makes the test's '*.tmp.*' glob
                // pin load-bearing: dropping that unlink surfaces the
                // residue and turns the assertion red (symmetry with the
                // sig-leg test, whose tmp phar carries real bytes).
                file_put_contents($dest, 'TORN-PARTIAL');
                return false;
            }
            if ($this->failSigDownload && $url === $this->sigUrl) {
                return false;
            }
        }
        return parent::downloadFile($url, $dest, $io);
    }
}

/**
 * once-S99 harness: steerable running version + counted download seam +
 * optional injected release payload (fake transport). With
 * $releasePayload = null the REAL fetchJson runs against $apiUrl — the
 * downgrade legs use that mode to watch the gate short-circuit a
 * genuine 2xx reply served by the forked loopback server.
 * runningVersionViaParent() exposes the untouched parent identity chain
 * for the once-S30 fallback pin (Application-less → Version::STRING).
 */
class S99UpdateCommand extends UpdateCommand
{
    public string $fakePharPath = '';

    public string $versionValue = '0.0.0';

    public string $apiUrl = '';

    /** @var array<string, mixed>|null non-null = injected trusted 2xx reply */
    public ?array $releasePayload = null;

    public int $downloadCalls = 0;

    /** shell-S39: run the REAL venue scheme grammar (see the seam below). */
    public bool $venueGateRereal = false;

    public function runningVersionViaParent(): string
    {
        return parent::runningVersion();
    }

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
        return $this->apiUrl;
    }

    #[\Override]
    protected function githubToken(): string
    {
        return '';
    }

    #[\Override]
    protected function fetchJson(string $url, array $headers): array
    {
        if ($this->releasePayload !== null) {
            return ['status' => 200, 'json' => $this->releasePayload, 'retryAfter' => null];
        }
        return parent::fetchJson($url, $headers);
    }

    /**
     * once-S44 test seam (see S91UpdateCommand): the file:// fixture idiom
     * passes, everything else faces the REAL door grammar.
     */
    #[\Override]
    protected function assetUrlRefusal(string $url): ?string
    {
        return str_starts_with($url, 'file://') ? null : parent::assetUrlRefusal($url);
    }

    /**
     * shell-S39 test seam (see S91UpdateCommand): the file:// fixture
     * idiom and the loopback http legs pass, everything else faces the
     * REAL venue scheme grammar. $venueGateRereal re-laws the venue for
     * the --dev-allow-unsigned refusal pin: the flag must not carry a
     * file:// asset past the scheme gate, so that leg runs the REAL
     * grammar through the same harness.
     */
    #[\Override]
    protected function downloadSchemeRefusal(string $url): ?string
    {
        if ($this->venueGateRereal) {
            return parent::downloadSchemeRefusal($url);
        }
        return str_starts_with($url, 'file://') || str_starts_with($url, 'http://127.0.0.1:')
            ? null
            : parent::downloadSchemeRefusal($url);
    }

    #[\Override]
    protected function downloadFile(string $url, string $dest, SymfonyStyle $io): bool
    {
        $this->downloadCalls++;
        return parent::downloadFile($url, $dest, $io);
    }
}

/**
 * once-S44 harness: exposes the REAL door grammar with NO file:// seam —
 * the widened doubles would swallow exactly the refusal shapes this pin
 * exercises, and the admission verdict itself must be observable apart
 * from the transport.
 */
class S44DoorProbeCommand extends UpdateCommand
{
    public function doorVerdict(string $url): ?string
    {
        return $this->assetUrlRefusal($url);
    }
}

/**
 * shell-S39 harness: exposes the REAL venue scheme grammar + the real
 * downloadFile() entry with NO file:// seam — the widened doubles would
 * swallow exactly the refusal shapes this pin exercises, and the venue
 * verdict must be observable apart from the transport.
 */
class S39VenueProbeCommand extends UpdateCommand
{
    public function venueVerdict(string $url): ?string
    {
        return $this->downloadSchemeRefusal($url);
    }

    public function driveDownload(string $url, string $dest, SymfonyStyle $io): bool
    {
        return $this->downloadFile($url, $dest, $io);
    }
}

/**
 * User-space read stream: yields a payload, then stream_read returns false,
 * which PHP surfaces to the consumer as `fread() === false` with feof()
 * still false — the mid-read abort of php-dup-finder-shell-017.
 */
class S36FalseReadStream
{
    public static string $nextPayload = '';

    /** @var mixed */
    public $context;

    private int $pos = 0;
    private string $payload = '';

    public function stream_open($path, $mode, $options, &$opened_path)
    {
        $this->payload = self::$nextPayload;
        $this->pos = 0;
        return true;
    }

    public function stream_read($count)
    {
        if ($this->pos < strlen($this->payload)) {
            $out = substr($this->payload, $this->pos, (int)$count);
            $this->pos += strlen($out);
            return $out;
        }
        return false; // -> fread() === false
    }

    public function stream_eof()
    {
        return false; // never reaches EOF: the false read must be what fails it
    }

    public function stream_stat()
    {
        return false;
    }
}

/**
 * User-space read stream that stalls forever: fread() returns '' while
 * feof() stays false. The old loop spun on this forever; pipeStream must
 * classify it as a read failure.
 */
class S36StalledReadStream
{
    /** @var mixed */
    public $context;

    public function stream_open($path, $mode, $options, &$opened_path)
    {
        return true;
    }

    public function stream_read($count)
    {
        return '';
    }

    public function stream_eof()
    {
        return false;
    }

    public function stream_stat()
    {
        return false;
    }
}

/**
 * User-space write-only sink (shell-S36 fix round, issue 1): every
 * stream_write is fully accepted, but stream_flush reports failure. This
 * makes fflush($handle) return false in userland — the only reachable
 * seam for the flush/close guard in pipeStream, whose fclose arm is not
 * provable (fclose returns true on a wrapper stream even when
 * stream_close fails).
 */
class S36FailingFlushStream
{
    /** @var mixed */
    public $context;

    /** Write-mode wrappers require a public data property; unused sink. @var string */
    public $data = '';

    public function stream_open($path, $mode, $options, &$opened_path)
    {
        $this->data = '';
        return true;
    }

    public function stream_write($data)
    {
        $this->data .= $data;
        return strlen($data); // full acceptance: the failure is flush-time
    }

    public function stream_flush()
    {
        return false; // -> fflush() === false
    }

    public function stream_close()
    {
        // Best-effort cleanup; its return value does not reach fclose().
    }
}
