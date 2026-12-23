<?php
declare(strict_types=1);

namespace Phpdup\Cli;

use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\AtomicWriteResult;
use Phpdup\Util\Http;
use Phpdup\Util\UserPath;
use Phpdup\Util\Version;
use Phar;

/**
 * Self-update / upgrade command for the phpdup phar.
 *
 * Integrity model (once-S05, php-dup-finder-once-005 — fail closed):
 *
 *   1. Fetch the GitHub Releases JSON API for the latest tag. The HTTP
 *      status is part of the reply (once-S91): only a 2xx response body
 *      is ever decoded as a release payload — a 401/403/404/5xx error
 *      reply is surfaced as the transport failure it is, with any
 *      Retry-After guidance reported. The reply is also byte-capped
 *      (shell-S24, php-dup-finder-shell-025): a metadata body over the
 *      ceiling is refused whole — never fully read, never decoded. The
 *      decoded reply is then shape-parsed at the read (once-S80,
 *      php-dup-finder-once-186): a tag_name/published_at that is present
 *      but not a string is a malformed-metadata refusal, never a string
 *      operation downstream — and since E-21 (php-dup-finder-once-060)
 *      the same refusal voice catches a wrong-shaped assets list, asset
 *      entry, or browser_download_url slot ahead of the trust door.
 *   2. Every `browser_download_url` on the release must pass the asset
 *      trust door BEFORE anything is fetched or written (once-S44,
 *      php-dup-finder-once-112): scheme https and host exactly one of
 *      {@see self::TRUSTED_ASSET_HOSTS} — a file:// read, an internal
 *      http endpoint, or a lookalike suffix host is a refusal, not a
 *      download target. The download venue carries its own scheme
 *      front-gate on top of the door (shell-S39, php-dup-finder-shell-040):
 *      downloadFile() admits ONLY the literal lowercase https:// prefix,
 *      refused loudly and before any open, fork or write — regardless of
 *      `--dev-allow-unsigned` — so no caller, present or future, can aim
 *      the venue itself at a file://, php:// or plain http stream.
 *   3. Download `phpdup.phar`, then the signed release manifest
 *      (`phpdup.release.json`) and its HMAC-SHA256 signature
 *      (`phpdup.release.json.sig`). A download counts as complete only
 *      when the byte count agrees with the declared Content-Length, and
 *      a partial-content (206/Content-Range) reply is refused outright
 *      (once-S91, php-dup-finder-shell-017). Since once-S44
 *      (php-dup-finder-once-109) the Content-Length and the
 *      Content-Range scan read the FINAL hop of a followed redirect
 *      chain only: a header block from an intermediate hop never binds
 *      the transfer — the final reply is the one that describes bytes.
 *      Since E-23 (php-dup-finder-once-152) the chain is walked by this
 *      client itself (one hop per dial, hop ceiling stated in the
 *      refusal), and EVERY effective url re-passes both admission
 *      authorities before its stream opens — the payload's door and the
 *      venue's own scheme law — so a redirect can never aim the client
 *      at a host or scheme the caller did not admit.
 *   4. Verify the HMAC over the MANIFEST bytes against the pinned
 *      verification key (raw-string form — identical on both sides).
 *   5. Validate the manifest: schema 1, artifact name, tag binding
 *      against the API response, and a well-formed sha256.
 *   6. The downloaded artifact must hash to the sha256 pinned by the
 *      verified manifest. The plain `phpdup.phar.sha256` asset is NOT
 *      consulted — a checksum fetched from the same response as the
 *      artifact proves nothing about authenticity. It ships in GNU
 *      coreutils checksum format (`<hash>  phpdup.phar`, two spaces)
 *      so manual installs can verify it with `sha256sum --check`
 *      verbatim (once-S12); this command still ignores it.
 *   7. Land the artifact through the shared atomic venue
 *      (`Util\AtomicFileWriter`, once-S108 — the once-S102 re-home of the
 *      once-S38/shell-S38 inline rename): staged bytes are PUBLISHED by an
 *      exclusive temp + rename-only swap that never truncates the trusted
 *      name, and the mode leg runs on the temp before the handover. The
 *      previous phar is insured as a whole-file COPY, never a rename-away
 *      (the old rename is the once-215 Windows lock fatal: a loaded phar
 *      cannot be moved; the copy reads it — locked files read fine).
 *   8. Run the post-install check over the file at its FINAL path and
 *      only then discard the backup (once-S91). A failed check restores
 *      the previous phar automatically — rollback is honest because it
 *      is sequenced: the good binary outlives the check, not the other
 *      way around. A refused publish leaves the previous bytes standing
 *      at the trusted path untouched (rename-only venue), so the old
 *      binary outlives the install attempt as well.
 *
 * Target selection is gated (once-S99, php-dup-finder-once-124): stable
 * only, forward only. The former `--pre` flag was dead code — the
 * stable-only `/releases/latest` endpoint never returns a pre-release —
 * so it is removed; a pre-release-shaped reply is refused outright
 * (exit 1). A target older than the running version is refused with
 * exit 2, and a target equal to it exits 0 as "already up to date".
 * The comparison runs version_compare over the parsed tag; a tag (or a
 * source-build version string) with no numeric core is uncomparable and
 * skips the gate — the manifest, signature and hash checks still run.
 *
 * A placeholder/unset verification key REFUSES verification with an
 * explicit error on every non-dry path. Unsigned installs are possible
 * only through `--dev-allow-unsigned`, which prints a loud banner on
 * both the output and stderr, and is meant for development rigs only.
 * Since once-S44 (php-dup-finder-once-112) the flag is scoped to what
 * its name promises: when the release DOES carry the signed manifest
 * pair, verification is mandatory anyway — the flag cannot install
 * unsigned bytes over a verifiable release (it says so, and verifies);
 * a manifest without its signature pair is likewise refused.
 *
 * An offline mode (`--verify-artifact` + `--verify-manifest` +
 * `--verify-signature`) runs the same code path against local files —
 * this is what the release workflow's sign→verify round-trip gate
 * exercises before anything is published.
 *
 * Aliases registered in bin/phpdup:
 *   - `self:update`  → UpdateCommand (primary)
 *   - `upgrade`      → UpdateCommand (alias)
 *   - `self-update`  → UpdateCommand (alias)
 */
class UpdateCommand extends SymfonyCommand
{
    private const GITHUB_RELEASES_API = 'https://api.github.com/repos/detain/php-dup-finder/releases/latest';

    private const PHAR_ASSET_NAME = 'phpdup.phar';

    /** Tag-bound JSON manifest; the signature covers exactly these bytes. */
    private const MANIFEST_ASSET_NAME = 'phpdup.release.json';

    /** HMAC-SHA256 (hex) over the manifest file bytes. */
    private const MANIFEST_SIG_ASSET_NAME = 'phpdup.release.json.sig';

    /**
     * The only hosts a release asset may be downloaded from (once-S44,
     * php-dup-finder-once-112). GitHub hands out `browser_download_url`
     * values that redirect off `api.github.com` onto the CDN that stores
     * the bytes, so both ends are named; anything else — file://, an
     * internal http endpoint, a lookalike suffix host — is refused by
     * {@see self::assetUrlRefusal()} before a single byte is fetched.
     */
    private const TRUSTED_ASSET_HOSTS = [
        'objects.githubusercontent.com',
        'api.github.com',
    ];

    /** Manifest schema this client accepts. */
    private const MANIFEST_SCHEMA = 1;

    /**
     * hrtime(ns) absolute-deadline overrides for the deadline pins
     * (tests/Unit/Util/UpdateCommandTransportTest.php seam). They are
     * properties, NOT parameters, on purpose: the out-of-lock subclasses
     * in tests/Unit/Cli/UpdateCommandTest.php override fetchJson() and
     * downloadFile() with their exact original arity, so the public
     * signatures are frozen. Production never sets these; null means the
     * budget comes from the transport-bound constants just below.
     */
    protected ?int $fetchDeadlineOverride = null;
    protected ?int $downloadDeadlineOverride = null;

    /**
     * Byte-ceiling override for the shell-S24 fetch-cap pins
     * (tests/Unit/Cli/UpdateCommandFetchCapTest.php seam). A property,
     * not a parameter, for the same frozen-signature reason as the
     * deadline overrides above. Production never sets it; null means the
     * ceiling comes from self::MAX_BODY_BYTES just below.
     */
    protected ?int $fetchCapOverride = null;

    // ------------------------------------------------------------------
    // Transport bounds (php-dup-finder-once-110, landed by once-S43;
    // doctrine inherited from php-dup-finder-once-115/once-S92): the
    // stream context 'timeout' only bounds EACH socket operation —
    // connect and every individual read — never the transfer as a
    // whole. These are the wall-clock TOTAL budgets, anchored at dial
    // time and enforced in-call by the shared read loop inside the
    // consolidated transport venue (E-23: Http::streamGetDetailed /
    // Http::streamGetOpen, whose pre-8.4 arms delegate to the lazily
    // loaded helper), so a slow-drip endpoint
    // cannot hold `phpdup update` open far past its advertised budget.
    // The context 'timeout' below stays as the per-operation window
    // inside the total.
    // ------------------------------------------------------------------

    /** Total wall-clock budget for the release-metadata GET. */
    private const FETCH_DEADLINE_SEC = 30;

    /** Total wall-clock budget for one artifact download (phar, manifest, signature). */
    private const DOWNLOAD_DEADLINE_SEC = 300;

    /**
     * Byte ceiling for one streamed download write — the size defence
     * shell-017's honest-completion contract implies but never minted:
     * a lying endpoint (or a redirect to one) must not be able to fill
     * the destination filesystem. A release phar is single-digit MB, so
     * 64 MiB is generous headroom, deliberately far below any plausible
     * disk. (The metadata reply has its own, much smaller ceiling right
     * below — shell-S24 minted it once that open item landed.)
     */
    private const MAX_DOWNLOAD_BYTES = 67_108_864;

    /**
     * Hop ceiling for one artifact download's redirect chain (E-23:
     * the wrapper's old 'max_redirects' number, promoted to this
     * client's own stated policy once the hop loop became ours — the
     * web's conventional ceiling, and the same number the wrapper
     * silently honored before; ours names itself in the refusal).
     */
    private const MAX_DOWNLOAD_REDIRECTS = 5;

    /**
     * Byte ceiling for one release-metadata reply (shell-S24,
     * php-dup-finder-shell-025): a GitHub release JSON is tens of KB,
     * so 4 MiB is generous headroom while still keeping a lying or
     * hostile endpoint from streaming an unbounded body into the update
     * process over the metadata leg. Both transport arms honour it —
     * a declared-oversize reply is refused before any body byte is
     * read (>= 8.4 arm), and an undeclared (or lying) body stops after
     * cap+1 bytes and is refused whole, exactly the read-to-observe-one-
     * more doctrine of {@see Http::readStreamUntil()}.
     */
    private const MAX_BODY_BYTES = 4_194_304;

    /** Target-vs-running outcomes of the once-S99 version_compare gate. */
    private const TARGET_OLDER   = 'older';
    private const TARGET_SAME    = 'same';
    private const TARGET_NEWER   = 'newer';
    private const TARGET_UNKNOWN = 'uncomparable';

    /**
     * Build placeholder that ships in the tree. Verification REFUSES while
     * the resolved key still equals it (fail closed — php-dup-finder-once-005).
     *
     * Public so the once-S05 known-plaintext fixture (UpdateCommandTest) can
     * sign a manifest under the EXACT string the primitive must refuse —
     * a copied literal in the test could drift and re-vacuate that pin.
     */
    public const VERIFICATION_KEY_PLACEHOLDER = 'REPLACE_WITH_REAL_PUBLIC_KEY';

    /**
     * HMAC-SHA256 verification key, in its RAW string form.
     *
     * This is deliberately NOT a public key: HMAC is symmetric, so the
     * "verification key" is the release signing secret itself. The release
     * workflow HMACs with the raw `HMAC_SECRET_KEY` string — no base64
     * transform on either side ever again (the old workflow signed with
     * base64_decode(secret) while this side used the raw constant, so the
     * two could never agree).
     *
     * The placeholder must be replaced with the actual key string before
     * the first signed release (the CI round-trip gate in
     * .github/workflows/release.yml proves sign→verify agreement with the
     * real secret before the `publish` job may attach any assets).
     * Asymmetric minisign/ed25519 migration is an OPEN owner action — see
     * docs/RELEASE.md "Security notes".
     *
     * Key rotation: update this constant and tag a new release.
     *
     * @see docs/RELEASE.md
     */
    private const VERIFICATION_KEY = self::VERIFICATION_KEY_PLACEHOLDER;

    /** Dev/CI override for the verification key (raw string, never a path). */
    private const VERIFICATION_KEY_ENV = 'PHPDUP_UPDATE_VERIFICATION_KEY';

    /** once-S101: the override announcement fires at most once per run. */
    private bool $envKeyOverrideNoticed = false;

    #[\Override]
    protected function configure(): void
    {
        $this->setName('self:update')
            // Aliases — the three conventional self-update names.
            ->setAliases(['upgrade', 'self-update'])
            ->setDescription('Replace this phpdup phar with the latest release from GitHub')
            ->setHelp(
                <<<'HELP'
Downloads the latest tagged release from
<fg=cyan>https://github.com/detain/php-dup-finder</> and replaces the
running phar with it.

Steps performed:
  1. Fetch the GitHub Releases JSON API for the latest tag. The HTTP
     status is checked: a 401/403/404/5xx reply is reported as itself
     (with any Retry-After guidance) and never parsed as release data.
  2. Download <fg=yellow>phpdup.phar</>, the signed release manifest
     <fg=yellow>phpdup.release.json</> and its HMAC-SHA256 signature
     <fg=yellow>phpdup.release.json.sig</>. A download is complete only
     when the bytes received agree with the declared Content-Length; a
     partial-content reply is refused on sight.
  3. Verify the HMAC over the manifest bytes against the pinned
     verification key, then pin the artifact's SHA-256 to the value the
     verified manifest declares. The plain <fg=yellow>phpdup.phar.sha256</>
     asset is never trusted for verification (same-response checksums
     prove nothing). It ships in <fg=yellow>sha256sum --check</> format
     ("<hash>  phpdup.phar", two spaces) for manual spot-checks only.
  4. Land the artifact through the shared atomic replace venue
     (<fg=yellow>Util\AtomicFileWriter</>): a staged exclusive temp, the
     executable mode set before the handover, and a rename-only publish
     that never truncates the target — a refused landing leaves the
     previous bytes standing untouched. The previous phar is insured as a
     whole-file COPY, never a rename-away (a locked Windows phar can be
     read, never moved — php-dup-finder-once-215).
  5. Check the installed file at its final path (readable, non-empty,
     and on a verified install still hashing to the manifest pin) —
     only then is the backup removed. If the check fails, the previous
     phar is restored automatically; if that restore fails too, manual
     recovery steps are printed.

Target selection is honest (once-S99):
  - Stable releases only, forward only. The former <fg=yellow>--pre</> flag
    was dead — the stable-only /releases/latest endpoint never returns
    pre-releases — so it is removed, and a reply that nevertheless names
    a pre-release is refused (exit 1) rather than skipped with a promise
    no flag could keep.
  - A release older than the running version is REFUSED with exit 2
    (the echo names both tags honestly); one equal to it exits 0 as
    "already up to date". To install an older build deliberately,
    fetch the release by hand (gh release download) and check the
    bytes with the offline --verify-* mode below.

Private repositories: the <fg=yellow>GITHUB_TOKEN</> environment
variable, when set, is sent on the release-API request only. Release
asset downloads carry no authentication of any kind, so self:update
does NOT support private releases — download through an authenticated
client instead (see docs/RELEASE.md).

A placeholder/unset verification key refuses to verify (exit 1) instead
of passing. There is no flag that turns that "pass" back on: the only
unchecked path is <fg=yellow>--dev-allow-unsigned</>, which is confined to
development rigs and prints a loud warning on stderr.

Offline verification of already-downloaded files (the release workflow
round-trip gate drives this exact code path):
  phpdup self:update --verify-artifact=phpdup.phar \
      --verify-manifest=phpdup.release.json --verify-signature=phpdup.release.json.sig
Exit 0 on a verified pair, exit 1 on tamper or placeholder key.

Requires: <fg=yellow>ext-hash</>, and network access.
Does NOT require composer or vendor/ — works with the standalone phar.

<fg=yellow>NOTE:</> Installation only works when phpdup is running as a phar.
When invoked from a git clone (bin/phpdup) it will print a helpful message
pointing to the upgrade path for source-based installs — except in the
offline --verify-* mode above, which runs fine from a source tree.
HELP
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Fetch release info and print what would be downloaded, but do not replace anything',
            )
            // once-S99 (php-dup-finder-once-124): the `pre` option is GONE.
            // It was consumed but meaningless — /releases/latest never lists
            // pre-releases, so nothing was ever "also considered", and the
            // hint the old arm printed promised a path that did not exist.
            ->addOption(
                'output',
                'o',
                InputOption::VALUE_REQUIRED,
                'Write the downloaded phar to this path instead of replacing the running one',
            )
            ->addOption(
                'dev-allow-unsigned',
                null,
                InputOption::VALUE_NONE,
                'DEV ONLY — install without integrity verification (loud stderr banner; never for production)',
            )
            // Offline-verification trio (once-S05 CI round-trip gate):
            // local files in, exit 0/1 out, no network and no phar required.
            // (Kept visible: the installed symfony/console predates the 7.1
            // hidden-option support, and these flags are user-facing audit
            // tools per docs/RELEASE.md anyway.)
            ->addOption(
                'verify-artifact',
                null,
                InputOption::VALUE_REQUIRED,
                'Offline verify: path to the artifact (phar) to check',
            )
            ->addOption(
                'verify-manifest',
                null,
                InputOption::VALUE_REQUIRED,
                'Offline verify: path to the release manifest JSON',
            )
            ->addOption(
                'verify-signature',
                null,
                InputOption::VALUE_REQUIRED,
                'Offline verify: path to the manifest signature file',
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // -----------------------------------------------------------------
        // -1. Key-source announcement (once-S101, fixes once-213/REL-06):
        //     an environment key that masks this build's compiled key says
        //     so here — the entry chokepoint every route below passes
        //     (offline verify, phar guard, dry-run, live install), so no
        //     display site can be spliced or skipped to silence it.
        // -----------------------------------------------------------------
        $this->noticeVerificationKeyOverride($io, $output);

        // -----------------------------------------------------------------
        // 0. Offline verify mode (release-workflow round-trip gate): runs
        //    the same manifest-signature + artifact-hash code path against
        //    local files, before the phar guard, without any network.
        // -----------------------------------------------------------------
        if (
            $input->getOption('verify-artifact') !== null
            || $input->getOption('verify-manifest') !== null
            || $input->getOption('verify-signature') !== null
        ) {
            return $this->executeOfflineVerify($input, $io);
        }

        // -----------------------------------------------------------------
        // Guard: must be running from inside a phar
        // -----------------------------------------------------------------
        $pharPath = $this->runningPharPath();
        if ($pharPath === '') {
            $io->note(
                'phpdup was not invoked from a phar. ' .
                'To upgrade a source-based install, run: <fg=yellow>git pull && composer update</>',
            );
            $io->text(
                'To build a fresh phar from source: <fg=yellow>php -d phar.readonly=0 build-phar.php</>',
            );
            return 0;
        }

        $dryRun   = (bool)$input->getOption('dry-run');
        $outPath  = $input->getOption('output');

        $io->title('phpdup self-update');

        // -----------------------------------------------------------------
        // 1. Fetch latest release metadata
        // -----------------------------------------------------------------
        $io->section('Fetching release metadata…');
        $token = $this->githubToken();
        $headers = [
            'Accept'               => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent'           => 'phpdup/' . $this->runningVersion(),
        ];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        // once-S91 (php-dup-finder-once-114): the transport reports the HTTP
        // status next to the body, and only a TRUSTED reply — an HTTP 2xx,
        // or a seam transport with no HTTP layer at all — is ever handed to
        // the release logic as a payload. The status-blind leg used to feed
        // an api.github.com error body (rate limit, 404, 5xx) straight into
        // the release shape, so a rate-limited caller saw the misleading
        // "Asset phpdup.phar not found in release unknown" instead of the
        // honest refusal the live once-S12 r1 probe recorded.
        $response = $this->fetchJson($this->releasesApiUrl(), $headers);

        // shell-S24 (php-dup-finder-shell-025): an over-cap reply is a
        // size breach, not a status failure — it surfaces first, and
        // loudly. The ?? guard keeps the out-of-lock 3-key subclass
        // overrides (UpdateCommandTest harnesses) flowing through as
        // they were: no refusal key, no behaviour change.
        $refusal = $response['refusal'] ?? null;
        if ($refusal !== null) {
            return $this->failed($io, $refusal);
        }

        $release  = $response['json'];

        if ($release === null) {
            $status = $response['status'];
            if ($status === null) {
                return $this->failed($io, 'Could not fetch release info from GitHub: the API request did not complete (no HTTP reply from api.github.com).');
            }
            if ($status === 404) {
                return $this->noReleaseYet($io, $dryRun);
            }
            if ($status >= 200 && $status < 300) {
                return $this->failed($io, "GitHub release API replied HTTP {$status} without a usable JSON release body." . $this->retryHint($response['retryAfter']));
            }
            return $this->failed($io, $this->apiStatusMessage($status, $response['retryAfter']));
        }

        // A 2xx reply that nevertheless carries GitHub's "Not Found" error
        // shape ({"message":"Not Found","status":"404"}) — a proxy or mirror
        // rewriting the status — stays refused: the body itself says there
        // is no release, the same check once-S05 shipped, now as the second
        // line of defence behind the honest status.
        if (
            !isset($release['tag_name'])
            && (
                ($release['status'] ?? '') === '404'
                || ($release['message'] ?? '') === 'Not Found'
            )
        ) {
            return $this->noReleaseYet($io, $dryRun);
        }

        $tagName     = $release['tag_name']     ?? 'unknown';
        $publishedAt = $release['published_at'] ?? 'unknown';
        $prerelease  = (bool)($release['prerelease'] ?? false);
        $draft       = (bool)($release['draft']      ?? false);

        // once-S80 (php-dup-finder-once-186, INTEG-08): parse at the
        // boundary, not downstream. GitHub's real shape is string-valued
        // tag_name/published_at, but a proxy or mirror lying about the
        // body can carry an array (or any scalar) in either slot — and
        // those slots feed string operations: the once-S99 gate calls
        // compareTagToRunning(string $tagName) (a strict_types TypeError
        // on an array), the manifest binding casts (string)$tagName, and
        // the display legs interpolate or concatenate. The finding's
        // :346/:394 pair is exactly these two reads. A field that is
        // PRESENT but not a string refuses the reply whole as malformed
        // metadata; a field that is ABSENT keeps its existing 'unknown'
        // fallback untouched (the placeholder-tag flows — asset-not-found
        // wording, uncomparable gate skip — are once-S91/S99 policy).
        if (!is_string($tagName)) {
            return $this->failed($io, self::malformedMetadataMessage('tag_name', $tagName));
        }
        if (!is_string($publishedAt)) {
            return $this->failed($io, self::malformedMetadataMessage('published_at', $publishedAt));
        }

        // once-S99 (php-dup-finder-once-124): the pre-release skip arm used
        // to print "To install anyway: self:update --pre" — a promise no
        // flag could ever keep, because the stable-only /releases/latest
        // endpoint this command reads never returns a pre-release. If a
        // reply nevertheless carries that shape, a proxy or mirror is
        // rewriting the endpoint: refuse it as the anomaly it is. The
        // refusal text names the flag's absence — it offers no way through.
        if ($prerelease) {
            return $this->failed(
                $io,
                // shell-S09 (php-dup-finder-shell-038): tag_name/published_at are
                // remote metadata bytes — every display leg below escapes AT the
                // interpolation, never upstream: the gate still compares, binds
                // and hashes the RAW tag (escape() is applied only to what the
                // formatter is about to render). Ints (HTTP status, retry-after),
                // class constants, regex-validated 64-hex digests and the code-
                // literal smoke reasons stay raw — they carry no markup channel.
                "Release metadata names " . OutputFormatter::escape($tagName) . " as a pre-release; this client installs stable releases"
                . ' only. The stable-only release endpoint never offers pre-releases, so a reply that does'
                . ' is an upstream anomaly and is refused — no flag re-enables it.'
            );
        }
        if ($draft) {
            return $this->failed($io, "Latest release is a draft and cannot be installed.");
        }

        // once-S99 (php-dup-finder-once-124): the version_compare gate —
        // self:update only moves forward. Checked before any asset is
        // resolved or transferred; an older target exits 2 naming BOTH
        // versions honestly, an equal one is an informational no-op.
        $currentVersion = $this->runningVersion();
        $comparison     = $this->compareTagToRunning($tagName, $currentVersion);
        if ($comparison === self::TARGET_OLDER) {
            $io->error([
                "Refusing to downgrade: the release tagged " . OutputFormatter::escape($tagName) . " is older than the running {$currentVersion}.",
                '  self:update only moves forward. To install an older build deliberately,',
                "  fetch it by hand (gh release download " . OutputFormatter::escape($tagName) . ") and check the bytes",
                '  with the offline --verify-* mode (docs/RELEASE.md).',
            ]);
            return 2;
        }
        if ($comparison === self::TARGET_SAME) {
            $io->success([
                "Already up to date: the latest release is " . OutputFormatter::escape($tagName) . ", matching the running {$currentVersion}.",
                '  Nothing was downloaded or replaced.',
            ]);
            return 0;
        }

        $io->text([
            "  Latest tag:  <fg=green>" . OutputFormatter::escape($tagName) . "</>",
            '  Published:  ' . OutputFormatter::escape($publishedAt),
        ]);

        // -----------------------------------------------------------------
        // 2. Resolve asset URLs
        // -----------------------------------------------------------------
        // once-060 (E-21), the INTEG-01 family: the once-S80 parse-at-the-
        // read doctrine now covers the whole asset roster. GitHub's real
        // shape is a list of asset objects carrying a string
        // `browser_download_url`, but a proxy or mirror lying about the
        // body can poison every layer of it — and each poison had a
        // downstream crash voice, not the honest refusal one: a non-array
        // `assets` made the foreach emit a raw PHP Warning and degrade
        // silently into the "asset not found" text, and an array/int/
        // object `browser_download_url` reached
        // assetUrlRefusal(string $url) under strict_types as an uncaught
        // TypeError (exit 255 + stack trace, OUTSIDE the 0/1/2 ladder,
        // never rendering the door's "Nothing was fetched or written."
        // promise). Every wrong shape now refuses the reply whole through
        // the shared malformed-metadata voice, ahead of the door and
        // ahead of any dial; the ABSENT/null arms keep their pre-existing
        // null-means-absent policy (the missing-asset and missing-pair
        // refusals are unchanged), and a scalar asset ENTRY — inert under
        // ?? today — is refused too rather than silently skipped: a
        // poisoned list is the same anomaly as a poisoned slot.
        $assets = $release['assets'] ?? [];
        if (!is_array($assets)) {
            return $this->failed($io, self::malformedMetadataMessage('assets', $assets, 'array', 'Nothing was fetched or written.'));
        }
        $pharUrl      = null;
        $manifestUrl  = null;
        $signatureUrl = null;
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                return $this->failed($io, self::malformedMetadataMessage('assets[]', $asset, 'array', 'Nothing was fetched or written.'));
            }
            $downloadUrl = $asset['browser_download_url'] ?? null;
            if ($downloadUrl !== null && !is_string($downloadUrl)) {
                return $this->failed($io, self::malformedMetadataMessage('browser_download_url', $downloadUrl, 'string', 'Nothing was fetched or written.'));
            }
            if (($asset['name'] ?? '') === self::PHAR_ASSET_NAME) {
                $pharUrl = $downloadUrl;
            }
            if (($asset['name'] ?? '') === self::MANIFEST_ASSET_NAME) {
                $manifestUrl = $downloadUrl;
            }
            if (($asset['name'] ?? '') === self::MANIFEST_SIG_ASSET_NAME) {
                $signatureUrl = $downloadUrl;
            }
        }

        if ($pharUrl === null) {
            return $this->failed(
                $io,
                "Asset <fg=yellow>" . self::PHAR_ASSET_NAME . "</> not found in release " . OutputFormatter::escape($tagName) . ". " .
                'Release assets are attached by the release workflow ' .
                '(.github/workflows/release.yml, triggered on a v* tag push) — see docs/RELEASE.md. ' .
                'A tag published outside that workflow carries no assets.',
            );
        }

        // -----------------------------------------------------------------
        // 2a'. Asset trust door (once-S44, php-dup-finder-once-112): every
        //      browser_download_url the release advertises must pass
        //      https + trusted-host admission BEFORE anything dials it —
        //      including before the dry-run table, so a hostile payload is
        //      refused loudly rather than previewed. The manifest/signature
        //      pair would still be caught at verification; the phar-only
        //      `--dev-allow-unsigned` leg has no downstream check to fail,
        //      so admission cannot ride on fetched bytes. Zero fetches and
        //      zero writes happen before a refusal.
        // -----------------------------------------------------------------
        foreach ([
            self::PHAR_ASSET_NAME         => $pharUrl,
            self::MANIFEST_ASSET_NAME     => $manifestUrl,
            self::MANIFEST_SIG_ASSET_NAME => $signatureUrl,
        ] as $assetName => $assetUrl) {
            if ($assetUrl === null) {
                continue;
            }
            $doorRefusal = $this->assetUrlRefusal($assetUrl);
            if ($doorRefusal !== null) {
                return $this->failed(
                    $io,
                    "Asset <fg=yellow>{$assetName}</> " . OutputFormatter::escape($doorRefusal) . " Nothing was fetched or written.",
                );
            }
        }

        if ($dryRun) {
            $io->section('Dry-run — release assets');
            $io->text([
                '  phar:     present',
                '  manifest: ' . ($manifestUrl !== null ? 'present' : 'MISSING — a live install would be refused'),
                '  sig:      ' . ($signatureUrl !== null ? 'present' : 'MISSING — a live install would be refused'),
                '  key:      ' . ($this->verificationKeyIsPlaceholder()
                    ? 'PLACEHOLDER — a live install would be refused'
                    : 'configured (raw-string form)')
                    . ($this->verificationKeyIsEnvOverridden()
                        ? ' [via ' . self::VERIFICATION_KEY_ENV . ' override — compiled key masked]'
                        : ''),
            ]);
            $io->success('Dry-run complete — no files were written.');
            return 0;
        }

        $devAllowUnsigned = (bool)$input->getOption('dev-allow-unsigned');

        // -----------------------------------------------------------------
        // 2b. Fail closed BEFORE transferring anything: a verified install
        //     needs the signed manifest pair and a real (non-placeholder)
        //     key. --dev-allow-unsigned is the only way past either check,
        //     and it says so loudly — but since once-S44
        //     (php-dup-finder-once-112) only PAST THE ABSENCE of integrity
        //     data: when the release carries a verifiable manifest the flag
        //     does not exempt bytes from verification, it has nothing to
        //     say about them.
        // -----------------------------------------------------------------
        $manifestPairPresent = $manifestUrl !== null && $signatureUrl !== null;

        if (!$devAllowUnsigned) {
            if ($manifestUrl === null || $signatureUrl === null) {
                return $this->failed(
                    $io,
                    'Release carries no signed manifest (' . self::MANIFEST_ASSET_NAME . ' + '
                    . self::MANIFEST_SIG_ASSET_NAME . '). Refusing to install unverifiable bytes. '
                    . 'For a development-only unverified install: --dev-allow-unsigned.',
                );
            }
            if ($this->verificationKeyIsPlaceholder()) {
                return $this->failed($io, $this->placeholderKeyMessage());
            }
        } elseif ($manifestPairPresent) {
            // Dev flag + full pair: verification still runs (step 4 binds
            // on the pair, not on the flag), so a placeholder key would be
            // a silent HMAC-leg rubber-stamp. Refuse exactly like the
            // non-dev arm — with the honest note that the flag cannot
            // carry them past it.
            if ($this->verificationKeyIsPlaceholder()) {
                return $this->failed(
                    $io,
                    'The release carries its signed manifest (' . self::MANIFEST_ASSET_NAME . ' + '
                    . self::MANIFEST_SIG_ASSET_NAME . '), so verification is mandatory — '
                    . '--dev-allow-unsigned does not bypass signature verification while a '
                    . 'manifest is present, and the pinned verification key is a placeholder. '
                    . 'Refusing to install. Export ' . self::VERIFICATION_KEY_ENV
                    . ' or delete the manifest assets from the release for a development-only unsigned install.',
                );
            }
        } elseif ($manifestUrl !== null || $signatureUrl !== null) {
            // Half a pair: the release advertises integrity data it cannot
            // honour. An unverifiable manifest is a corrupt/contested
            // release shape, not an unsigned one — the flag's name does
            // not cover it, so refuse rather than quietly skip checks.
            return $this->failed(
                $io,
                'The release carries '
                . ($manifestUrl !== null ? self::MANIFEST_ASSET_NAME : self::MANIFEST_SIG_ASSET_NAME)
                . ' without its '
                . ($manifestUrl !== null
                    ? 'signature (' . self::MANIFEST_SIG_ASSET_NAME . ')'
                    : 'manifest (' . self::MANIFEST_ASSET_NAME . ')')
                . '. An incomplete signed-manifest pair cannot be verified, and '
                . '--dev-allow-unsigned does not install bytes past an integrity claim '
                . 'this client cannot check. Refusing to install.',
            );
        }

        // -----------------------------------------------------------------
        // 3. Download phar to a temp file
        // -----------------------------------------------------------------
        $io->section("Downloading " . OutputFormatter::escape($tagName) . "…");
        // once-S38 (php-dup-finder-once-062) / shell-S38 (php-dup-finder-shell-039):
        // --out used to download straight onto the final path — downloadFile's
        // fopen('wb') truncated a user-owned target BEFORE any signature or
        // manifest check, and every later refusal leg then @unlink'd it (the
        // clobber shell-039 names; the self-rename stranding is once-062). The
        // download now always lands in a same-directory RANDOM temp: the
        // user-visible path is opened as a write sink only by the rename below,
        // after signature/manifest/hash verification has passed. Same directory
        // means same filesystem, so the final move stays a real atomic replace
        // and a cross-device EXDEV fallback is unreachable by construction (no
        // copy-and-truncate leg may ever be added here — it would reintroduce
        // the clobber this law forbids). Every failure branch, the rename one
        // included, unlinks the temp.
        $tmpFile = ($outPath ?? $pharPath) . '.tmp.' . bin2hex(random_bytes(8));

        $ok = $this->downloadFile($pharUrl, $tmpFile, $io);
        if (!$ok) {
            @unlink($tmpFile);
            return $this->failed($io, 'Download of phar failed.');
        }

        // -----------------------------------------------------------------
        // 4. Integrity verification: HMAC over the signed manifest, then
        //    the artifact hash pinned by that manifest (once-S05).
        // -----------------------------------------------------------------
        // The pin the post-install check (step 5, once-S91) re-verifies at
        // the FINAL path. It stays null only on the TRUE unsigned leg —
        // --dev-allow-unsigned over a release that carries no manifest pair
        // at all (once-S44: with a pair present this branch verifies and
        // pins regardless of the flag). The weaker smoke on that leg is
        // disclosed in the help text and docs/RELEASE.md.
        $pinnedSha256 = null;

        if (!$devAllowUnsigned || $manifestPairPresent) {
            if ($devAllowUnsigned) {
                // once-S44 honesty: the flag is inert while a verifiable
                // pair exists — say so instead of letting the banner-less
                // flow imply it was honoured.
                $io->text('  <fg=yellow>--dev-allow-unsigned IGNORED:</> the release carries '
                    . self::MANIFEST_ASSET_NAME . ' — verification is mandatory and runs.');
            }
            $io->section('Verifying signed release manifest…');

            $tmpManifest = $tmpFile . '.manifest.json';
            if (!$this->downloadFile($manifestUrl, $tmpManifest, $io)) {
                @unlink($tmpManifest);
                @unlink($tmpFile);
                return $this->failed($io, 'Download of release manifest failed.');
            }

            $tmpSig = $tmpFile . '.manifest.sig';
            $sigOk = $this->downloadFile($signatureUrl, $tmpSig, $io);
            if (!$sigOk) {
                @unlink($tmpSig);
                @unlink($tmpManifest);
                @unlink($tmpFile);
                return $this->failed($io, 'Download of signature file failed.');
            }
            $expectedSig = trim((string)@file_get_contents($tmpSig));
            @unlink($tmpSig);

            if ($expectedSig === '' || !preg_match('/^[0-9a-f]{64}$/', $expectedSig)) {
                @unlink($tmpManifest);
                @unlink($tmpFile);
                return $this->failed($io, 'Signature file is malformed (expected 64-hex HMAC-SHA256).');
            }

            if (!$this->verifySignature($tmpManifest, $expectedSig)) {
                @unlink($tmpManifest);
                @unlink($tmpFile);
                return $this->failed(
                    $io,
                    'HMAC-SHA256 signature over the release manifest does not verify '
                    . 'against the pinned key. Refusing to install.',
                );
            }
            $io->text('  Manifest HMAC-SHA256: <fg=green>verified</>  ✓');

            $manifestBytes = @file_get_contents($tmpManifest);
            @unlink($tmpManifest);
            $decoded = is_string($manifestBytes) ? json_decode($manifestBytes, true) : null;
            $expectedSha256 = $this->validateManifest(is_array($decoded) ? $decoded : null, $tagName, $io);
            if ($expectedSha256 === null) {
                @unlink($tmpFile);
                return 1;
            }

            $actualSha256 = hash_file('sha256', $tmpFile);
            if ($actualSha256 === false || !hash_equals($expectedSha256, $actualSha256)) {
                @unlink($tmpFile);
                return $this->failed($io, sprintf(
                    "SHA-256 does not match the signed manifest.\n  Manifest pins: %s\n  Downloaded:    %s",
                    $expectedSha256,
                    $actualSha256 === false ? 'unreadable' : $actualSha256,
                ));
            }
            $io->text("  SHA-256: <fg=green>{$actualSha256}</>  ✓  (pinned to the signed manifest)");
            $pinnedSha256 = $expectedSha256;
        } else {
            $this->devUnsignedBanner($io, $output);
            $actualSha256 = hash_file('sha256', $tmpFile);
            $io->text('  SHA-256 (informational, UNVERIFIED): '
                . ($actualSha256 === false ? 'unreadable' : $actualSha256));
        }

        // -----------------------------------------------------------------
        // 5. Replace running phar
        // -----------------------------------------------------------------
        $io->section('Installing…');

        // once-S102 (php-dup-finder-once-215): both landing legs used to be
        // inline rename()/@rename() twins (once-S38 e174bcf, shell-S38
        // db15c50) predating the shared atomic venue. They now route through
        // publishStagedPhar() → Util\AtomicFileWriter (once-S108 2205222):
        // exclusive temp minted in the TARGET's own directory, the executable
        // mode leg run on the TEMP before the handover (final bits match the
        // old post-rename chmod), rename-only publish, every filesystem
        // diagnostic captured under a scoped handler. The venue never
        // truncates the trusted name: contentOk=false means the previous
        // bytes stand there UNTOUCHED, so no failure mode half-writes the
        // target. The shell-S38 decision below still holds verbatim — the
        // same-directory mint keeps EXDEV unreachable by construction and the
        // venue carries the same refuse-only posture (no copy/link fallback
        // exists, or may be added). This is also the Windows half of once-215
        // (php-dup-finder-once-215, REL-08/XPLAT-08: 'self:update in-place
        // rename of the running phar is POSIX-only (Windows: rename-locked-
        // file fatal; runtime-unverifiable, disclosed)'): the old UNSUPPRESSED
        // rename of a loaded/mapped phar emitted a raw warning — fatal under
        // error-handler conversion — and had already moved the running binary
        // out from under itself. The venue's publish leg simply REFUSES, and
        // the previous phar is now insured as a whole-file COPY (reading is
        // exactly what a locked phar still allows) instead of a rename-away,
        // so $pharPath keeps valid bytes through the whole install window —
        // either fully old or fully new at every observable moment. The
        // off-Linux runtime experience stays DISCLOSED-UNVERIFIABLE here,
        // the raiser's own posture; the locked-publish branch is unit-pinned
        // through the seam instead (once-S102 acceptance 2).
        if ($outPath !== null) {
            $landing = $this->publishStagedPhar($tmpFile, $outPath);
            @unlink($tmpFile); // once-S38: a refused install leaves no *.phar.* temp
            if (!$landing->contentOk) {
                // shell-S38 fallback decision, now enforced by the venue:
                // a failed move REFUSES and leaves the existing target
                // byte-intact. The refusal below is the user-facing signal —
                // the raw PHP warning the old inline leg @-suppressed can no
                // longer surface (the venue captures diagnostics itself).
                return $this->failed($io, "Could not move downloaded phar to: " . OutputFormatter::escape($outPath));
            }
            if ($landing->modeRefused) {
                $io->warning('The written file could not be made executable — fix its mode by hand before running it.');
            }
            $io->success("phpdup " . OutputFormatter::escape($tagName) . " written to: " . OutputFormatter::escape($outPath));
            $io->text("  Run: <fg=yellow>" . OutputFormatter::escape($outPath) . " --version</>  to verify.");
            return 0;
        }

        $backupPath = $pharPath . '.backup.' . bin2hex(random_bytes(4));

        // Insurance first: the previous bytes are COPIED (read + venue
        // publish to a fresh name) instead of renamed away. The superseded
        // move-failure branch dies with the rename-away — the copy fails
        // honestly (unreadable source / refused publish) and the staged temp
        // is unlinked exactly as before.
        $backed = $this->publishStagedPhar($pharPath, $backupPath);
        if (!$backed->contentOk) {
            @unlink($tmpFile);
            return $this->failed($io, "Could not back up the old phar to: " . OutputFormatter::escape($backupPath));
        }

        $installed = $this->publishStagedPhar($tmpFile, $pharPath);
        @unlink($tmpFile); // once-S38: a refused install leaves no *.phar.* temp
        if (!$installed->contentOk) {
            // Rename-only publish refused ⇒ $pharPath was never opened as a
            // sink; the old bytes stand. Nothing to restore (the old flow
            // had renamed the running phar away first and renamed it back —
            // its "restored" promise is superseded by the honest, stronger
            // fact), and the backup copy is surplus insurance, so
            // it goes — the once-S91 residue law holds (zero *.backup.*).
            @unlink($backupPath);
            $io->error([
                'Failed to install the new phar — the old phar is untouched.',
                'Recovery: check permissions / disk space.',
            ]);
            return 1;
        }
        if ($installed->modeRefused) {
            $io->warning('The installed phar could not be made executable — fix its mode by hand before running it.');
        }

        // once-S91 (php-dup-finder-once-114): the previous phar is STILL on
        // disk at $backupPath and stays there until the freshly installed
        // one passes a post-install check at its final path. The old order
        // deleted the backup the instant the rename succeeded — whatever the
        // result — so its restore promise held only for
        // the rename failure above, never for a bad-but-installed artifact
        // (the finding's inverted-rollback complaint). Now the sequence makes
        // the promise true: check first, then discard or restore. The restore
        // itself rides the SAME venue (backup published back over $pharPath
        // by rename — once-S102 re-home of the inline rename($backupPath, …)).
        $smokeFailure = $this->smokeInstalledPhar($pharPath, $pinnedSha256);
        if ($smokeFailure !== null) {
            @unlink($pharPath);
            $restored = $this->publishStagedPhar($backupPath, $pharPath)->contentOk;
            if ($restored) {
                @unlink($backupPath); // the venue read it; the caller retires it
            }
            $io->error([
                "The installed phar failed its post-install check ({$smokeFailure}).",
                $restored
                    ? '  The previous phar was restored from the backup — nothing was lost.'
                    : '  Automatic restore FAILED.',
            ]);
            if (!$restored) {
                $io->error([
                    "Could not restore old phar either.",
                    "  Manual recovery: move " . OutputFormatter::escape($backupPath) . " → " . OutputFormatter::escape($pharPath),
                ]);
            }
            return 1;
        }

        @unlink($backupPath);

        $io->success([
            "phpdup updated to " . OutputFormatter::escape($tagName),
            "  New version:  <fg=yellow>" . OutputFormatter::escape($tagName) . "</>",
            '  Run: <fg=yellow>phpdup --version</>  to verify.',
        ]);
        $io->text('  Post-install check passed — the previous-phar backup was removed.');

        return 0;
    }

    // ------------------------------------------------------------------
    // Offline verification (once-S05 round-trip gate code path)
    // ------------------------------------------------------------------

    /**
     * Verify a local artifact against a local manifest + signature using
     * the same primitives as the install flow. No network, no phar.
     * Exit 0 = verified, 1 = refusal (tamper, malformed input, or the
     * placeholder key).
     */
    private function executeOfflineVerify(InputInterface $input, SymfonyStyle $io): int
    {
        $artifactPath  = $input->getOption('verify-artifact');
        $manifestPath  = $input->getOption('verify-manifest');
        $signaturePath = $input->getOption('verify-signature');

        if (!is_string($artifactPath) || !is_string($manifestPath) || !is_string($signaturePath)) {
            return $this->failed(
                $io,
                'Offline verification requires --verify-artifact, --verify-manifest and '
                . '--verify-signature together.',
            );
        }
        // once-S189 C1: the offline trio is read-side user input and this
        // command is a phar-context venue by design — every stat/open/hash
        // below runs on UserPath-absolutized spellings so a bare-relative
        // phar miss cannot read as "not readable"; display lines and the
        // refusal messages keep the RAW argv bytes (shell-S09 sink rule).
        $artifactIo = UserPath::toAbsolute($artifactPath);
        $manifestIo = UserPath::toAbsolute($manifestPath);
        $signatureIo = UserPath::toAbsolute($signaturePath);
        foreach ([
            'artifact' => [$artifactPath, $artifactIo],
            'manifest' => [$manifestPath, $manifestIo],
            'signature' => [$signaturePath, $signatureIo],
        ] as $label => [$raw, $ioPath]) {
            if (!is_file($ioPath) || !is_readable($ioPath)) {
                return $this->failed($io, "Offline verify: {$label} file is not readable: " . OutputFormatter::escape($raw));
            }
        }

        $io->title('phpdup offline artifact verification');
        $io->text([
            // shell-S09: the offline trio arrives straight from argv — escape
            // each at its display leg (the is_file/is_readable logic above ran
            // on the raw bytes and stays untouched).
            "  Artifact:   " . OutputFormatter::escape($artifactPath),
            "  Manifest:   " . OutputFormatter::escape($manifestPath),
            "  Signature:  " . OutputFormatter::escape($signaturePath),
        ]);

        if ($this->verificationKeyIsPlaceholder()) {
            return $this->failed($io, $this->placeholderKeyMessage());
        }

        $expectedSig = trim((string)@file_get_contents($signatureIo));
        if ($expectedSig === '' || !preg_match('/^[0-9a-f]{64}$/', $expectedSig)) {
            return $this->failed($io, 'Signature file is malformed (expected 64-hex HMAC-SHA256).');
        }

        if (!$this->verifySignature($manifestIo, $expectedSig)) {
            return $this->failed(
                $io,
                'HMAC-SHA256 signature over the release manifest does not verify '
                . 'against the pinned key.',
            );
        }
        $io->text('  Manifest HMAC-SHA256: <fg=green>verified</>  ✓');

        $manifestBytes = @file_get_contents($manifestIo);
        $decoded = is_string($manifestBytes) ? json_decode($manifestBytes, true) : null;
        $expectedSha256 = $this->validateManifest(is_array($decoded) ? $decoded : null, null, $io);
        if ($expectedSha256 === null) {
            return 1;
        }

        $actualSha256 = hash_file('sha256', $artifactIo);
        if ($actualSha256 === false || !hash_equals($expectedSha256, $actualSha256)) {
            return $this->failed($io, sprintf(
                "SHA-256 does not match the signed manifest.\n  Manifest pins: %s\n  Artifact:      %s",
                $expectedSha256,
                $actualSha256 === false ? 'unreadable' : $actualSha256,
            ));
        }
        $io->text("  SHA-256: <fg=green>{$actualSha256}</>  ✓  (matches the signed manifest)");

        $io->success('Offline verification passed — artifact matches the signed manifest.');
        return 0;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Endpoint the release metadata is read from. Seam for tests (once-S91):
     * the status-honesty pins point it at a forked loopback HTTP server and
     * drive the REAL transport — no network group, no substituted fetch.
     */
    protected function releasesApiUrl(): string
    {
        return self::GITHUB_RELEASES_API;
    }

    /**
     * The ONE ssl block both update transports dial with — minted here
     * because the token-bearing metadata leg (php-dup-finder-once-196,
     * NET-09) used to state no TLS posture at all while the download leg
     * carried its own literal copy: the inverse of the intended
     * belt-and-braces split, and a divergence that only ever grows.
     *
     * PHP's wrapper defaults verification ON, so every key below names a
     * default — that exactness is the point: the belt stops being the
     * global context default and becomes THIS array. Pins in
     * tests/Unit/Cli/UpdateCommandTlsContextTest.php assert the built
     * context keeps the explicit values even with a loosened global
     * default in place — a stream_context_set_default that turned
     * verification off can then still not silently loosen a leg that
     * dials through this helper.
     *
     *   - verify_peer + verify_peer_name: the handshake is judged against
     *     the real CA path and the peer identity — on the fetch leg this
     *     is the armoured (GITHUB_TOKEN) endpoint; a MITM presenting a
     *     foreign cert chain must fail the dial, not merely be unusual;
     *   - peer_name: names the verification target AS THE URL HOST rather
     *     than leaving it to the wrapper's dial-time inference — inert
     *     for a host-literal or plaintext URL (the option only steers TLS
     *     handshakes), load-bearing for a future connect-by-IP of a
     *     named endpoint (same derivation as the ml transports'
     *     ssl.peer_name in Util\Http);
     *   - verify_depth 5: the download leg's existing ceiling, shared.
     *
     * @return array{verify_peer: true, verify_peer_name: true, verify_depth: int, peer_name?: string}
     */
    protected function tlsVerificationOptions(string $url): array
    {
        $ssl = [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'verify_depth'     => 5,
        ];

        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            // parse_url preserves the host's written case; TLS identity
            // is case-insensitive (RFC 6066 lower-cases SNI), so the
            // named target is canonicalised here. A bracketed IPv6
            // literal keeps its brackets — verification never applies
            // there, and the option is inert, so no unwrapping.
            $ssl['peer_name'] = strtolower($host);
        }

        return $ssl;
    }

    /**
     * Fetch and decode a JSON URL, honest about the HTTP status layer
     * (once-S91, php-dup-finder-once-114).
     *
     * The old leg ran with ignore_errors and handed back whatever decoded,
     * so api.github.com's error replies — which ARE JSON bodies — reached the
     * release logic as plausible payloads: a rate-limited caller watched a
     * 403 error object flow into asset resolution and surface as
     * "Asset phpdup.phar not found in release unknown" (recorded live by the
     * once-S12 r1 probe). A transport must never launder a failure into a
     * plausible success (once-S46 doctrine). The contract now:
     *
     *   - `json` is non-null ONLY for a trusted reply: an HTTP 2xx, or a
     *     seam transport with no HTTP layer at all (file://; `status` stays
     *     null there);
     *   - `status` is the reply's HTTP status (0 when an http(s) reply
     *     carried no parsable status line — refused), null when no HTTP
     *     reply arrived at all (connect/timeout/TLS) or the scheme has none;
     *   - `retryAfter` carries the Retry-After guidance in whole seconds
     *     (delta-seconds or HTTP-date form); honored by REPORTING it —
     *     self:update is a one-shot command and never re-dials on its own;
     *   - the request never follows redirects: an `Authorization` header
     *     (GITHUB_TOKEN) must not be replayed onto a host the caller did not
     *     choose, so a 3xx surfaces as a refusal instead (once-S91);
     *   - the reply must also arrive inside one wall-clock TOTAL deadline
     *     anchored at dial time (php-dup-finder-once-110, once-S43): the
     *     context 'timeout' is only a per-operation window, so the budget
     *     is enforced in-call by the shared read loop and a late completion
     *     is refused by the post-arm net — a drip can never surface as
     *     plausible release data (once-S46 doctrine, same contract as
     *     {@see Http::streamPost()}).
     *   - the reply is byte-capped (shell-S24, php-dup-finder-shell-025):
     *     a `Content-Length` beyond the ceiling is refused without reading
     *     the body, and an undeclared (or lying) body stops at cap+1 bytes
     *     and is refused whole — over-cap never decodes, never truncates,
     *     and never allocates past the cap. `refusal` carries the loud
     *     reason on that path only; every other reply keeps it null.
     *   - the dial states its TLS posture explicitly (once-S88,
     *     php-dup-finder-once-196): this is the only leg that carries
     *     `Authorization`, so verification is never left to context
     *     defaults — see {@see self::tlsVerificationOptions()}.
     *
     * @param array<string, string> $headers
     * @return array{status: int|null, json: array<string, mixed>|null, retryAfter: int|null, refusal?: string|null}
     */
    protected function fetchJson(string $url, array $headers): array
    {
        $refused = ['status' => null, 'json' => null, 'retryAfter' => null];

        // once-S43 (php-dup-finder-once-110): the deadline starts at dial
        // time, before the fopen/header phase, so a sidecar that dribbles
        // response headers cannot stack its dribble on a budget it has
        // already spent (same anchor discipline as Util\Http::streamPost).
        // The seam property (never set in production) exists because the
        // out-of-lock test subclasses freeze this signature's arity.
        $deadlineNs = $this->fetchDeadlineOverride
            ?? ((int) hrtime(true) + self::FETCH_DEADLINE_SEC * 1_000_000_000);

        // shell-S24 (php-dup-finder-shell-025): the byte ceiling for the
        // reply. A seam property, not a parameter — the signature just
        // below is frozen against the out-of-lock test subclasses (same
        // discipline as the deadline above).
        $cap = $this->fetchCapOverride ?? self::MAX_BODY_BYTES;

        // once-S88 (php-dup-finder-once-196, NET-09): the ssl block was
        // absent here — the ONE token-bearing leg (Authorization:
        // GITHUB_TOKEN rides this request) and the one leg relying on
        // implicit TLS defaults. Verification is now stated explicitly
        // and shared with the download leg through a single mint
        // ({@see self::tlsVerificationOptions()}).
        $ctxOpts = [
            'http' => [
                'method'           => 'GET',
                'header'           => implode("\r\n", array_map(
                    static fn($k, $v) => "{$k}: {$v}",
                    array_keys($headers),
                    array_values($headers),
                )),
                // Per-operation window inside the total; the total itself
                // lives in the read loop below (once-110 doctrine).
                'timeout'          => self::FETCH_DEADLINE_SEC,
                'ignore_errors'    => true,
                'follow_location'  => 0,
            ],
            'ssl' => $this->tlsVerificationOptions($url),
        ];
        $isHttp = preg_match('#^https?://#i', $url) === 1;
        // E-23 (php-dup-finder-once-083/152/154/163): the version-split
        // raw dial arms that lived here (the 8.4+ context-build-and-
        // fopen leg / the pre-8.4 helper leg) are consolidated onto
        // Http::streamGetDetailed — the arm granularities are unchanged
        // (header phase completes inside fopen on 8.4+, so a declared
        // over-cap body is refused BEFORE the drip; the pre-8.4 arm
        // cannot peek and collapses that refusal into the bounded read —
        // Http documents the same asymmetry this file used to carry).
        $reply = Http::streamGetDetailed($url, $ctxOpts, $cap, $deadlineNs, $isHttp);
        if ($reply['declaredOverCap']) {
            // shell-S24 (php-dup-finder-shell-025): the endpoint
            // announced a body bigger than the ceiling — refused whole
            // without ever waiting on the drip it advertised.
            return self::capRefusal($cap, $reply['headers'], $isHttp,
                sprintf('the endpoint declares a %s-byte body',
                    number_format((int) $reply['declaredLength'], 0, '.', ',')));
        }
        $respHeaders = $reply['headers'];
        $body        = $reply['body'];
        if ($body === null) {
            return $refused; // open failed, stalled, or deadline-overrun read: no trustworthy body
        }
        if ((int) hrtime(true) >= $deadlineNs) {
            // Late-but-complete net: both arms refused in-call already;
            // this catches a transfer finishing at the EOF boundary just
            // as the deadline passed.
            return $refused;
        }
        if (strlen($body) > $cap) {
            // shell-S24 (php-dup-finder-shell-025): undeclared or lying
            // over-cap reply — both arms read one byte past the ceiling
            // to know the difference, then stop. Nothing beyond the cap
            // was buffered, and the whole reply is refused (never a
            // truncated "best effort" decode).
            return self::capRefusal($cap, $respHeaders, $isHttp,
                'the body passed the ceiling before the stream ended');
        }

        $status = $isHttp ? Http::parseStatusCode($respHeaders) : null;

        $decoded = json_decode($body, true);
        $trusted = $status === null || ($status >= 200 && $status < 300);

        return [
            'status'     => $status,
            // A non-2xx (or a reply with no parsable status line) never
            // yields a body the caller may treat as data.
            'json'       => $trusted && is_array($decoded) ? $decoded : null,
            'retryAfter' => Http::parseRetryAfter($respHeaders),
            'refusal'    => null,
        ];
    }

    /**
     * The loud over-cap verdict (shell-S24, php-dup-finder-shell-025):
     * refusal carries the ceiling in bytes, names the constant, and
     * states the whole-refusal contract — the user never has to wonder
     * whether a truncation happened.
     *
     * @param array<array-key, mixed> $headers
     * @return array{status: int|null, json: null, retryAfter: int|null, refusal: string}
     */
    private static function capRefusal(int $cap, array $headers, bool $isHttp, string $observed): array
    {
        return [
            'status'     => $isHttp ? Http::parseStatusCode($headers) : null,
            'json'       => null,
            'retryAfter' => Http::parseRetryAfter($headers),
            'refusal'    => sprintf(
                'Could not fetch release info from GitHub: the reply exceeds the %s-byte metadata'
                . ' ceiling (UpdateCommand::MAX_BODY_BYTES) — %s. An oversized metadata body is'
                . ' refused whole; it is never fully read, truncated, or decoded.',
                number_format($cap, 0, '.', ','),
                $observed,
            ),
        ];
    }

    /**
     * Compare a release tag against the running version for the install
     * gate (once-S99, php-dup-finder-once-124).
     *
     * Parse, don't guess: BOTH sides must yield a numeric version core or
     * the outcome is TARGET_UNKNOWN. That arm is load-bearing — plain
     * `version_compare('unknown', Version::STRING)` returns -1, so
     * feeding the placeholder tag straight in would "refuse" every
     * release-less reply as a phantom downgrade, and a source build
     * reporting 'dev-master' must not be gated by a number game either.
     * Uncomparable targets are not waved through trustingly: the
     * signature, manifest-tag binding and hash checks downstream still
     * decide the install.
     *
     * Since once-S55 (php-dup-finder-once-124) the two sides are the
     * same identity language: Version::STRING is bound to the release
     * tag by the version-parity CI job, so the TARGET_SAME leg — the
     * honest "already up to date" no-op — is provable in real installs,
     * not an artifact of fake test versions.
     *
     * @return self::TARGET_OLDER|self::TARGET_SAME|self::TARGET_NEWER|self::TARGET_UNKNOWN
     */
    private function compareTagToRunning(string $tagName, string $runningVersion): string
    {
        $target  = self::tagVersion($tagName);
        $current = self::tagVersion($runningVersion);
        if ($target === null || $current === null) {
            return self::TARGET_UNKNOWN;
        }

        $cmp = version_compare($target, $current);
        if ($cmp < 0) {
            return self::TARGET_OLDER;
        }
        return $cmp === 0 ? self::TARGET_SAME : self::TARGET_NEWER;
    }

    /**
     * The comparable version core of a tag or version string: `v1.2.3-RC1`
     * parses to `1.2.3-RC1` (the v-prefix is decoration; version_compare
     * orders suffixed releases correctly: RC1 before the stable release).
     * Anything without a numeric core — 'unknown', 'dev-master', a
     * hand-named tag — is null: no comparison, no fabricated verdict.
     */
    private static function tagVersion(string $tag): ?string
    {
        $core = ltrim($tag, 'vV');
        return preg_match('/^\d+(\.\d+)*(?:[-.+][0-9A-Za-z][0-9A-Za-z.]*)?$/', $core) === 1
            ? $core
            : null;
    }

    /**
     * The repository has no published, installable release yet — either a
     * genuine HTTP 404 from the API (once-S91) or a success reply carrying
     * GitHub's "Not Found" error shape. Dry-run treats it as informational;
     * an install refuses.
     */
    private function noReleaseYet(SymfonyStyle $io, bool $dryRun): int
    {
        $io->warning([
            'No releases have been published for this repository yet.',
            '  Repository: https://github.com/detain/php-dup-finder',
            '  Once a tag is pushed and the release workflow publishes',
            '  phpdup.phar + phpdup.release.json + phpdup.release.json.sig',
            '  as assets, this command will be able to update.',
        ]);
        // Dry-run treats this as informational, not an error.
        if ($dryRun) {
            $io->success('Dry-run complete — no release available yet, nothing to do.');
            return 0;
        }
        return $this->failed($io, 'No release available to install.');
    }

    /**
     * Honest wording for a non-2xx API reply (once-S91). The reply body is
     * never interpreted — the status is the whole story, plus whatever
     * Retry-After guidance the service sent.
     */
    private function apiStatusMessage(int $status, ?int $retryAfter): string
    {
        if ($status === 401) {
            return 'GitHub release API refused the request with HTTP 401 (bad or missing credentials).'
                . $this->retryHint($retryAfter)
                . ' The error reply was not read as release data. GITHUB_TOKEN, when set, is sent on'
                . ' this API request only; release asset downloads are never authenticated'
                . ' (see docs/RELEASE.md).';
        }
        if ($status === 403) {
            return 'GitHub release API refused the request with HTTP 403 (rate limit or permission).'
                . $this->retryHint($retryAfter)
                . ' The error reply was not read as release data.';
        }
        if ($status >= 500) {
            return "GitHub release API is unavailable (HTTP {$status}); try again later."
                . $this->retryHint($retryAfter)
                . ' The error reply was not read as release data.';
        }
        if ($status >= 300 && $status < 400) {
            return "GitHub release API replied HTTP {$status}; this transport does not follow redirects"
                . ' on a token-bearing request.' . $this->retryHint($retryAfter)
                . ' The reply was not read as release data.';
        }
        return "GitHub release API replied an unexpected HTTP {$status}."
            . $this->retryHint($retryAfter)
            . ' The reply was not read as release data.';
    }

    /**
     * Retry-After guidance phrased as a trailing sentence ('' when absent).
     */
    private function retryHint(?int $retryAfter): string
    {
        return $retryAfter === null ? '' : " Retry after {$retryAfter}s as the API asked.";
    }

    /**
     * The one refusal sentence for a release-metadata field that arrives
     * in a shape the payload contract never promises (php-dup-finder-
     * once-186, landed by once-S80): names the field, names the observed
     * type honestly, and states that nothing landed — the reply is refused
     * whole at the read, never coerced downstream into a string operation.
     *
     * E-21 (php-dup-finder-once-060) widened the venue from the two
     * string slots to the whole shape family: the expected-shape word and
     * the closing guarantee are now named at each call site (article
     * grammar folded in), while the two original call sites keep their
     * byte-identical defaults.
     */
    private static function malformedMetadataMessage(
        string $field,
        mixed $observed,
        string $expectedShape = 'string',
        string $guarantee = 'Nothing was downloaded or installed.'
    ): string {
        $article = preg_match('/^[aeiou]/i', $expectedShape) === 1 ? 'an' : 'a';
        return sprintf(
            'The release API reply is malformed metadata: field "%s" must be %s %s (%s given). %s',
            $field,
            $article,
            $expectedShape,
            get_debug_type($observed),
            $guarantee,
        );
    }


    /**
     * Download a file with progress reporting.
     *
     * Returns true ONLY on a complete, honest transfer (php-dup-finder-
     * shell-017): a read that fails before the stream reaches EOF, a
     * rejected/short write, or a byte count that disagrees with a known
     * Content-Length all return false and surface a specific error via
     * $io — never a silent "success" over a torn download.
     *
     * Since php-dup-finder-once-110 (once-S43) the transfer is additionally
     * bound by a wall-clock TOTAL deadline anchored at dial time and a byte
     * ceiling ({@see self::MAX_DOWNLOAD_BYTES}), both enforced inside
     * {@see self::pipeStream()} — the context 'timeout' is only the
     * per-operation window they subdivide.
     *
     * Since php-dup-finder-once-109 (once-S44) the declared Content-Length
     * and the range-header scan are read from the FINAL hop of a followed
     * redirect chain ({@see self::finalHopHeaders()}): only the reply that
     * carries the bytes may describe them.
     *
     * Since E-23 (php-dup-finder-once-152) the chain is no longer followed
     * by the wrapper at all: this venue dials ONE hop per request
     * (follow_location=0), and every EFFECTIVE url the reply points at
     * re-passes the venue scheme gate and the asset trust door
     * ({@see self::redirectHopRefusal()}) BEFORE its stream is opened —
     * a redirect to file://, to another host, or to a plain-http endpoint
     * is refused with zero bytes requested from the target, the same
     * no-chase law the token-bearing metadata GET has always held
     * (once-S91). A non-2xx terminal reply is named by its HTTP status
     * (plus Retry-After), mirroring {@see self::apiStatusMessage()}.
     */
    protected function downloadFile(string $url, string $dest, SymfonyStyle $io): bool
    {
        // shell-S39 (php-dup-finder-shell-040): venue scheme front-gate —
        // this venue opens ONLY the literal lowercase https:// scheme, and
        // the verdict lands before the deadline anchor, before any open,
        // fork or write. There is nothing to bypass: --dev-allow-unsigned
        // has no line in this venue (belt-pinned structurally), so the
        // scheme law holds under the flag. Defense-in-depth beside the
        // once-S44 trust door — the door is payload-stage admission
        // (https + exact trusted host); this gate is the venue's own scheme
        // law for every caller of the download leg itself.
        $schemeRefusal = $this->downloadSchemeRefusal($url);
        if ($schemeRefusal !== null) {
            $io->error('Download refused: ' . $schemeRefusal . ' Nothing was opened or written.');
            return false;
        }

        // once-S43: deadline anchored before the dial (same discipline as
        // Util\Http::streamPost's once-S92 anchor); property seam for the
        // pins because the out-of-lock subclasses freeze this signature.
        // Since E-23 the chain shares ONE budget: the anchor stands here,
        // outside the hop loop, so a redirect ladder can never stack a
        // fresh total per hop.
        $deadlineNs = $this->downloadDeadlineOverride
            ?? ((int) hrtime(true) + self::DOWNLOAD_DEADLINE_SEC * 1_000_000_000);

        // E-23 (php-dup-finder-once-152): redirect following moved out of
        // the wrapper and into this loop. The wrapper's auto-follow
        // (follow_location=true) re-dialed whatever Location said WITHOUT
        // re-running this venue's admission, and the transport's history
        // showed exactly why that is the wrong shape: the token-bearing
        // metadata GET has always refused to follow (once-S91) because a
        // replayed Authorization must not chase a host the caller never
        // chose — the artifact leg now enforces the same law on its own,
        // ONE hop per dial, with every EFFECTIVE url re-passing the door
        // and the venue scheme gate BEFORE its stream is opened. The
        // ceiling (once the wrapper's max_redirects number, honored
        // silently) is this client's own policy now, stated in the
        // refusal. ignore_errors=true is what makes the posture sound:
        // every reply (3xx and 4xx/5xx included) surfaces as headers for
        // the gates below to judge, instead of a wrapper-side open-fail
        // that hid the status the caller must name.
        $hops = 0;
        while (true) {
            if ((int) hrtime(true) >= $deadlineNs) {
                // E-23 fix 1 (r1 F1): the chain budget covers the DIAL
                // phase too. pipeStream enforces the total once bytes
                // flow; this consult makes a hop that completed as the
                // total expired stop BEFORE another per-operation window
                // is spent dialing the next one. No handle is open here:
                // the previous hop closed at its decision, and no target
                // has been dialed yet — nothing to write, nothing to
                // close. Grammar mirrors the hop refusals (state the
                // refusal, then the nothing-fetched guarantee).
                $io->error('Download refused: the redirect chain passed its wall-clock deadline'
                    . ' before the next hop was dialed. Nothing further was fetched or written.');
                return false;
            }
            $ctxOpts = [
                'http' => [
                    'method'        => 'GET',
                    // Per-operation window inside the total budget (once-110).
                    'timeout'       => self::DOWNLOAD_DEADLINE_SEC,
                    'follow_location' => 0,
                    'ignore_errors'   => true,
                ],
                // once-S88: the former inline literal gains the peer-identity
                // arms from the shared mint — every value here is still a
                // named wrapper default (both verification arms are on by
                // default; depth was already 5), so the handshake verdicts
                // do not change. Re-minted per hop (E-23): the peer
                // identity belongs to the URL being dialed, never to the
                // URL the payload first named.
                'ssl' => $this->tlsVerificationOptions($url),
            ];

            // E-23: the raw dial arms that lived here are consolidated
            // onto Http::streamGetOpen; only for the http(s) schemes the
            // wrapper sets headers for — a local-path open leaves them
            // empty (the seam shape the out-of-lock tests pin).
            $isHttp = preg_match('#^https?://#i', $url) === 1;
            $dial   = Http::streamGetOpen($url, $ctxOpts, $isHttp);
            $handle = $dial['handle'];
            if ($handle === null) {
                return false; // no reply at all — there is nothing to be honest about
            }
            $respHeaders = $dial['headers'];

            // Content-Length is parsed from the FINAL hop's block only
            // (once-S44, php-dup-finder-once-109 — the accumulation
            // hazard the wrapper's chain used to carry) and kept as a
            // hard completion bound, not just progress input. With the
            // chain walked hop-by-hop this is the block of the ONE reply
            // that carries the bytes by construction; finalHopHeaders()
            // stays as the multi-status-line guard for trimmed or
            // hand-minted blocks. Duplicate-label "trust none" rides the
            // shared Http::declaredBodyLength() venue (shell-S24).
            $finalHeaders  = self::finalHopHeaders($respHeaders);
            $expectedBytes = Http::declaredBodyLength($finalHeaders);
            $finalStatus   = self::parseFinalStatusCode($respHeaders);

            if ($finalStatus !== null && $finalStatus >= 300 && $finalStatus < 400) {
                $target = $this->redirectTarget($url, $finalHeaders);
                if ($target === null) {
                    fclose($handle);
                    $io->error('Download refused: the server answered HTTP ' . $finalStatus
                        . ' without a usable Location; no target exists to admit.'
                        . ' Nothing further was fetched or written.');
                    return false;
                }
                if (++$hops > self::MAX_DOWNLOAD_REDIRECTS) {
                    fclose($handle);
                    $io->error('Download refused: the redirect chain passed '
                        . self::MAX_DOWNLOAD_REDIRECTS . ' hops; this client stops at its'
                        . ' own redirect ceiling. Nothing further was fetched or written.');
                    return false;
                }
                $hopRefusal = $this->redirectHopRefusal($url, $target);
                if ($hopRefusal !== null) {
                    // THE E-23 SPINE: the EFFECTIVE url re-passes the
                    // venue scheme gate and the asset trust door BEFORE
                    // its stream opens — redirect-to-file://, protocol
                    // downgrade, and the localhost/internal-host hop are
                    // refused here, with zero bytes requested from the
                    // redirected target and nothing written.
                    fclose($handle);
                    $io->error('Download refused: redirect hop ' . $hopRefusal
                        . ' Nothing further was fetched or written.');
                    return false;
                }
                fclose($handle);
                $url = $target;
                continue;
            }

            // once-S91 (php-dup-finder-once-114): a 206/Content-Range
            // reply is a lie about completeness — this client never
            // sends a Range request, and a range's Content-Length
            // describes the RANGE, not the artifact, so the honest-
            // looking length check above would "complete" a torn
            // download. Refuse the partial reply on sight.
            if (
                $finalStatus === 206
                || preg_match('/^Content-Range:/im', implode("\n", $finalHeaders)) === 1
            ) {
                fclose($handle);
                $io->error(sprintf(
                    'Download refused: the server answered %s (partial content); this client never requests ranges.',
                    $finalStatus === 206 ? 'HTTP 206' : 'a Content-Range header',
                ));
                return false;
            }

            if ($finalStatus !== null && ($finalStatus < 200 || $finalStatus >= 300)) {
                // E-23 (once-163 cure): a non-2xx reply is named by its
                // HTTP status (+Retry-After), mirroring the metadata
                // leg's apiStatusMessage() posture — before the wrapper
                // owned the open this shape surfaced as a silent
                // fopen-failure with no status to report. The error
                // reply is never read as artifact bytes.
                fclose($handle);
                $io->error(sprintf(
                    'Download refused: the server answered HTTP %d; the release asset was not delivered.%s'
                    . ' The reply was not read as artifact bytes, and none of it was written.',
                    $finalStatus,
                    $this->retryHint(Http::parseRetryAfter($finalHeaders)),
                ));
                return false;
            }

            // 2xx on an http(s) dial — or any reply on a scheme that
            // carries no HTTP layer (the out-of-lock file:// seam):
            // this hop's stream is the bytes, admission is spent,
            // the destination may be opened.
            break;
        }

        // @-suppressed once-S38: an unwritable destination (e.g. a locked
        // --out dir) yields false below and the caller prints the honest
        // refusal — the bare fopen warning over a handled failure was
        // exactly what the read-only-target leg exposed.
        $outHandle = @fopen($dest, 'wb');
        if ($outHandle === false) {
            fclose($handle);
            return false;
        }

        $ok = $this->pipeStream($handle, $outHandle, $expectedBytes, $io, $deadlineNs, self::MAX_DOWNLOAD_BYTES);

        fclose($handle);

        return $ok;
    }

    /**
     * The absolute target of a redirect reply (E-23). One hop's header
     * block goes in (the loop dials with follow_location=0, so there is
     * never a chain to disambiguate); a Location whose shape this
     * client cannot honestly resolve — absent, repeated, control-byte
     * contaminated, scheme-relative, or based on an unparseable URL —
     * answers null: "no usable target", never a guessed dial.
     *
     * @param array<array-key, mixed> $finalHeaders
     */
    protected function redirectTarget(string $from, array $finalHeaders): ?string
    {
        $locations = [];
        foreach ($finalHeaders as $header) {
            if (is_string($header) && preg_match('/^Location:\s*(.+)$/i', trim($header), $m) === 1) {
                $locations[] = trim($m[1]);
            }
        }
        if (count($locations) !== 1) {
            return null; // absent or repeated — the reply does not name one honest target
        }
        $location = $locations[0];
        if (preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
            return null; // control bytes survive trim() — never feed a framing-contaminated target to a dial
        }
        if (preg_match('/[\x00-\x20\x7f]/', $from) === 1) {
            return null; // a contaminated BASE is resolved against only in appearance (parse_url
            // silently underscores control bytes in the host) — refuse, never dial a mangled
            // authority the payload never literally named
        }
        $base = parse_url($from);
        if (!is_array($base)) {
            return null; // no honest way to resolve anything against an unparseable base
        }
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $location) === 1) {
            return $location; // absolute in another-or-same scheme: gates judge it, never repair it
        }
        $scheme = strtolower((string) ($base['scheme'] ?? ''));
        if ($scheme === '') {
            return null;
        }
        $authority = '//' . (string) ($base['host'] ?? '');
        if (($base['port'] ?? null) !== null) {
            $authority .= ':' . $base['port'];
        }
        if (str_starts_with($location, '//')) {
            return null; // protocol-relative: the target scheme is not this client's to guess
        }
        if (str_starts_with($location, '/')) {
            return $scheme . ':' . $authority . $location;
        }
        $dir = (string) ($base['path'] ?? '');
        $slash = strrpos($dir, '/');
        $dir = $slash === false ? '' : substr($dir, 0, $slash + 1);
        return $scheme . ':' . $authority . ($dir === '' ? '/' : $dir) . $location;
    }

    /**
     * The admission of ONE redirect hop (E-23, php-dup-finder-once-152):
     * the EFFECTIVE url — the address the client is about to dial next —
     * re-passes the same two authorities every payload-named url passes:
     * the venue scheme gate ({@see self::downloadSchemeRefusal}) and
     * the asset trust door ({@see self::assetUrlRefusal}). Same-
     * authority continuations (identical lowercased scheme:host, which
     * is how the wrapper itself scopes a redirect) are followed without
     * re-asking the door: the payload already admitted that authority,
     * and a path-only hop inside the trusted host is how GitHub's own
     * signed-URL redirects are shaped. Anything else — scheme move
     * (file://, http downgrade), host move (the localhost/internal hop),
     * port move — is judged by the full gates and refused with their
     * own wording. An unparseable FROM answers conservatively: re-gate,
     * never wave through. Returns the refusal sentence, or null when
     * the hop may be dialed.
     */
    protected function redirectHopRefusal(string $from, string $to): ?string
    {
        $fromParts = parse_url($from);
        if (is_array($fromParts)) {
            $same = strtolower((string) ($fromParts['scheme'] ?? '')) . ':'
                . trim(strtolower((string) ($fromParts['host'] ?? '')), '[]')
                . ':' . (string) ($fromParts['port'] ?? '');
            $toParts = parse_url($to);
            if (is_array($toParts)) {
                $toAuthority = strtolower((string) ($toParts['scheme'] ?? '')) . ':'
                    . trim(strtolower((string) ($toParts['host'] ?? '')), '[]')
                    . ':' . (string) ($toParts['port'] ?? '');
                if ($same === $toAuthority) {
                    return null; // same authority: admission already covers it
                }
            }
        }
        return $this->downloadSchemeRefusal($to)
            ?? $this->assetUrlRefusal($to);
    }

    /**
     * The LAST HTTP status line in a wrapper reply list (once-S91). A
     * followed redirect chain carries one status line per hop — the final
     * reply is the one that describes the bytes, unlike the metadata GET
     * (which follows nothing and reads the single status line via
     * {@see Http::parseStatusCode()}). null when no HTTP layer replied.
     *
     * @param array<array-key, mixed> $headers
     */
    private static function parseFinalStatusCode(array $headers): ?int
    {
        $status = null;
        foreach ($headers as $header) {
            if (is_string($header) && preg_match('#^HTTP/[\d.]+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return $status;
    }

    /**
     * The header block of the FINAL hop of a followed reply chain
     * (once-S44, php-dup-finder-once-109). The wrapper keeps one status
     * line per hop in dial order and the block after the LAST status line
     * is the one that describes the bytes on the stream. An input with no
     * status line — a trimmed final-only reply (the 8.4+
     * header-function arm), a local file:// open, an
     * empty list — is returned unchanged, so every single-hop verdict is
     * byte-identical to the old whole-list read.
     *
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    private static function finalHopHeaders(array $headers): array
    {
        $lastStatusLine = null;
        foreach ($headers as $index => $header) {
            if (is_string($header) && preg_match('#^HTTP/[\d.]+\s+\d{3}#', $header) === 1) {
                $lastStatusLine = $index;
            }
        }

        return $lastStatusLine === null ? $headers : array_slice($headers, $lastStatusLine);
    }

    /**
     * The asset trust door (once-S44, php-dup-finder-once-112). A release
     * `browser_download_url` is an instruction to fetch bytes from wherever
     * the payload says, and payloads are attacker-adjacent: before this
     * door a forged/MITM'd release JSON could aim the client at file://
     * paths or internal http endpoints, and the phar-only
     * `--dev-allow-unsigned` leg installed whatever came back with no
     * check downstream to fail. Admission normalizes scheme + host the same
     * way the {@see \Phpdup\Ml\MlClient} gate does (parse_url, lowercase,
     * bracket-trim) and admits ONLY https on
     * {@see self::TRUSTED_ASSET_HOSTS}, compared as exact parsed
     * authorities — userinfo and path games never move the dial target,
     * and a lookalike suffix host fails exact equality. Only the
     * NORMALIZED scheme://host is ever echoed (never the raw URL: it is
     * untrusted payload text and gets no closer to the terminal than a
     * parse), and unparseable input admits only the bare fact that it did
     * not parse. Returns the refusal sentence, or null when trusted.
     */
    protected function assetUrlRefusal(string $url): ?string
    {
        $parts  = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $host   = is_array($parts) ? strtolower(trim((string)($parts['host'] ?? ''), '[]')) : '';

        if (
            !is_array($parts)
            || $scheme !== 'https'
            || !in_array($host, self::TRUSTED_ASSET_HOSTS, true)
        ) {
            return sprintf(
                'is not a trusted release-asset target: this client downloads only https URLs '
                . 'whose host is exactly %s — this asset points at %s.',
                implode(' or ', self::TRUSTED_ASSET_HOSTS),
                !is_array($parts)
                    ? 'an unparseable URL'
                    : ($scheme === '' ? 'no-scheme' : $scheme) . '://' . ($host === '' ? 'no-host' : $host),
            );
        }

        return null;
    }

    /**
     * The venue scheme gate (shell-S39, php-dup-finder-shell-040). A URL
     * handed to the download leg is an instruction to open a stream — the
     * wrapper is selected by SCHEME, not just dialed: before this gate the
     * venue itself would fopen a file:// path read, a php:// stream, or a
     * plain http endpoint if anything upstream ever let one through. The
     * once-S44 door is payload-stage admission for the release-assets
     * roster; a venue-level finding names a venue-level law, and the
     * download venue must hold its own line for every caller, present and
     * future — the two gates compose ahead-of-dial (door first, at the
     * flow; venue second, at entry) and neither weakens the other: the
     * door's grammar names the untrusted host, this gate's grammar names
     * the untrusted scheme.
     *
     * Admission is the literal byte prefix https:// — deliberately STRICTER
     * than the RFC's case-insensitive scheme rule: an HTTPS:// spelling is
     * refused, because this client's policy is one exact spelling and no
     * GitHub asset payload ever carries the uppercase variant. parse_url
     * is not consulted at the venue (the door already did the authority
     * work; this gate answers only "which stream wrapper am I about to
     * trust"), and only the matched scheme token — a charset-bounded
     * fragment of the untrusted input — is ever echoed. Returns the
     * refusal sentence, or null when the scheme is admitted.
     */
    protected function downloadSchemeRefusal(string $url): ?string
    {
        if (preg_match('#\Ahttps://#', $url) === 1) {
            return null;
        }

        return sprintf(
            'this venue downloads only over the literal lowercase https:// scheme — %s.',
            preg_match('#\A([a-zA-Z][a-zA-Z0-9+.\-]*):#', $url, $m) === 1
                ? 'scheme "' . $m[1] . '" given'
                : 'no scheme prefix given',
        );
    }

    /**
     * Copy an open input stream into an open output stream with honest
     * completion semantics (shell-S36 test seam over stream resources).
     *
     * Fails (returns false, emits a specific $io error) when:
     *   - fread returns false, or stalls at '' without EOF, mid-stream;
     *   - fwrite accepts fewer bytes than given (or fails outright) —
     *     the pinned lane choice is refusal, not a resume loop;
     *   - flushing or closing the destination stream fails (a deferred
     *     write error surfacing on the file at the end of the transfer);
     *   - $expectedBytes (a known Content-Length) does not match the
     *     number of bytes actually written;
     *   - since php-dup-finder-once-110 (once-S43): $deadlineNs (an
     *     absolute hrtime(ns) instant) has passed — checked before every
     *     read, which also narrows each read's own socket window to the
     *     remaining budget, so a stalled or slow-drip transfer aborts
     *     in-call instead of stacking per-operation windows into an
     *     unbounded total (same core shape as {@see Http::readStreamUntil()});
     *   - the stream would carry more than $maxBytes into the destination
     *     (refused whole — the excess chunk is never written).
     *
     * The output stream is flushed and closed here on every path; the
     * caller retains ownership of the input stream.
     *
     * @param resource $inHandle
     * @param resource $outHandle
     * @param int|null $deadlineNs absolute hrtime(ns) total-transfer deadline, or null (seam keeps the pre-once-S43 4-arg shape)
     * @param int|null $maxBytes byte ceiling for the copy, or null
     */
    protected function pipeStream($inHandle, $outHandle, ?int $expectedBytes, SymfonyStyle $io, ?int $deadlineNs = null, ?int $maxBytes = null): bool
    {
        $start = microtime(true);
        $size  = 0;
        $lastPct = -1;

        while (!feof($inHandle)) {
            if ($deadlineNs !== null) {
                $remainingNs = $deadlineNs - (int) hrtime(true);
                if ($remainingNs <= 0) {
                    fclose($outHandle);
                    $io->error(sprintf(
                        'Download aborted: the transfer exceeded its wall-clock deadline (received %s bytes so far).',
                        number_format($size),
                    ));
                    return false;
                }
                // Shrink this read's window to what is left of the total,
                // so per-operation timeouts can never outlive the budget.
                stream_set_timeout($inHandle, intdiv($remainingNs, 1_000_000_000), intdiv($remainingNs % 1_000_000_000, 1_000));
            }
            $chunk = fread($inHandle, 65536);
            if ($chunk === false || ($chunk === '' && !feof($inHandle))) {
                fclose($outHandle);
                if ($deadlineNs !== null && (int) hrtime(true) >= $deadlineNs) {
                    // The read's window WAS the remaining budget, so an
                    // aborted read at this instant is the deadline firing,
                    // not a genuine stream fault (once-110 attribution).
                    $io->error(sprintf(
                        'Download aborted: the transfer exceeded its wall-clock deadline (received %s bytes so far).',
                        number_format($size),
                    ));
                    return false;
                }
                $io->error(sprintf(
                    'Download interrupted: read failed before end of stream (received %s bytes so far).',
                    number_format($size),
                ));
                return false;
            }
            if ($chunk === '') {
                continue; // EOF race: feof() is set, loop exits next tick
            }

            if ($maxBytes !== null && $size + strlen($chunk) > $maxBytes) {
                // Ceiling crossed: refuse whole, write nothing of the
                // excess (once-110 size defence — a lying endpoint must
                // not fill the destination filesystem).
                fclose($outHandle);
                $io->error(sprintf(
                    'Download refused: the stream exceeds the %s-byte ceiling (received %s bytes so far).',
                    number_format($maxBytes),
                    number_format($size),
                ));
                return false;
            }

            $written = fwrite($outHandle, $chunk);
            if ($written === false || $written < strlen($chunk)) {
                fclose($outHandle);
                $io->error(sprintf(
                    'Download failed: could not write all received bytes to disk (%s of %s written).',
                    number_format($size + max(0, (int)$written)),
                    number_format($size + strlen($chunk)),
                ));
                return false;
            }
            $size += $written;

            // Progress every 10 %
            if ($expectedBytes !== null && $expectedBytes > 0) {
                $pct = (int)(($size / $expectedBytes) * 100 / 10) * 10;
                if ($pct !== $lastPct && $pct < 100) {
                    $elapsed = microtime(true) - $start;
                    $rate = $elapsed > 0 ? $size / $elapsed / 1024 / 1024 : 0;
                    $io->text(sprintf(
                        "  %3d%%  %s / %s  (%.1f MB/s)",
                        $pct,
                        number_format($size),
                        number_format($expectedBytes),
                        $rate,
                    ));
                    $lastPct = $pct;
                }
            }
        }

        // The fclose arm catches deferred write errors that surface at
        // close(2) on a regular destination file (e.g. ENOSPC on delayed
        // allocation). It stays as best-effort defence: PHP reports
        // fclose() true on a userland wrapper stream even when the
        // wrapper's stream_close fails, so no seam can flip that arm —
        // the regression test pins the fflush arm, which makes the
        // whole guard load-bearing; this note keeps the promise honest
        // about the seam-unreachable half.
        $flushed = fflush($outHandle);
        $closed  = fclose($outHandle);
        if ($flushed === false || $closed === false) {
            $io->error('Download failed: could not flush the downloaded file to disk.');
            return false;
        }

        if ($expectedBytes !== null && $size !== $expectedBytes) {
            $io->error(sprintf(
                'Download incomplete: expected %s bytes, received %s.',
                number_format($expectedBytes),
                number_format($size),
            ));
            return false;
        }

        return true;
    }

    /**
     * Post-install check on the path the new phar now lives at (once-S91,
     * php-dup-finder-once-114).
     *
     * Returns null when the install looks sound, or a short reason naming
     * what failed. On a verified install the bar is the strongest cheap one
     * available: the bytes AT THE FINAL PATH must still hash to what the
     * signed manifest pinned — a torn copy across a filesystem boundary, or
     * anything that disturbs the file between the rename and its use, is
     * caught HERE, while the previous phar still exists to fall back to. On
     * a --dev-allow-unsigned install no pin exists, so the bar is
     * deliberately weaker (present, readable, non-empty) — exactly as loud
     * as the mode itself.
     *
     * Override in tests to steer the outcome (the seam mirrors
     * downloadFile()/verifySignature()).
     */
    protected function smokeInstalledPhar(string $pharPath, ?string $pinnedSha256): ?string
    {
        if (!is_file($pharPath) || !is_readable($pharPath)) {
            return 'the installed file is not readable';
        }
        $size = @filesize($pharPath);
        if ($size === false || $size === 0) {
            return 'the installed file is empty';
        }
        if ($pinnedSha256 === null) {
            return null;
        }
        $hash = hash_file('sha256', $pharPath);
        if ($hash === false || !hash_equals($pinnedSha256, $hash)) {
            return 'its SHA-256 no longer matches the signed manifest';
        }
        return null;
    }

    /**
     * The landing seam (once-S102, php-dup-finder-once-215): publish the
     * whole file at $sourcePath onto $targetPath through the ONE atomic
     * venue — {@see AtomicFileWriter::writeTempAtomic()} (once-S108). The
     * venue mints its exclusive temp in the target's own directory (the
     * shell-S38 same-directory law: EXDEV unreachable, refuse-only), sets
     * `0755 & ~umask()` on the TEMP before the handover (the final bits are
     * exactly the old post-rename chmod's), and publishes by rename alone —
     * a refused publish leaves the previous bytes standing under the trusted
     * name UNTOUCHED and cleans (or reports) its own temp. The venue also
     * captures every filesystem diagnostic under a scoped error handler, so
     * no raw PHP warning ever surfaces from a refused landing: this is the
     * leg where the Windows locked-target case stops being a fatal and
     * becomes a refusal the caller renders in its own grammar (the venue/
     * caller split, shell-S12 433c2f1 discipline).
     *
     * The staged source is READ, never renamed — the venue writes fresh
     * bytes — so the caller keeps ownership of $sourcePath and unlinks it
     * itself. The read is bounded by the MAX_DOWNLOAD_BYTES download cap
     * (or, for the backup leg, by whatever phar this client could have
     * installed in the first place).
     *
     * Protected seam (the downloadFile()/smokeInstalledPhar() discipline):
     * tests steer the publish outcome — including the once-215 Windows
     * rename-locked refusal — by returning a venue-shaped AtomicWriteResult
     * without needing Windows. The off-Linux runtime experience of that
     * branch is disclosed-unverifiable here, the raiser's own posture; the
     * branch is unit-pinned through this seam instead (once-S102,
     * acceptance 2).
     */
    protected function publishStagedPhar(string $sourcePath, string $targetPath): AtomicWriteResult
    {
        $bytes = @file_get_contents($sourcePath);
        if ($bytes === false) {
            return new AtomicWriteResult(
                contentOk: false,
                failedLeg: AtomicWriteResult::LEG_STREAM,
                diagnostic: "could not read {$sourcePath}",
            );
        }

        return AtomicFileWriter::writeTempAtomic($targetPath, $bytes, 0755 & ~umask());
    }

    /**
     * Absolute path of the running phar, '' when executing from a source
     * tree (shell-S36 seam: lets tests drive the real execute() download
     * caller leg against a fake phar path without ever touching the
     * checkout or the network — mock transport only, hard rule).
     */
    protected function runningPharPath(): string
    {
        return Phar::running();
    }

    protected function runningVersion(): string
    {
        $app = $this->getApplication();
        if ($app !== null) {
            return $app->getVersion();
        }
        // once-S30 (php-dup-finder-once-034, REL-11 half): the no-Application
        // fallback used to fabricate '0.0.0' — a version that exists nowhere,
        // shipped out onto the wire as the User-Agent. It joins the
        // single-source family now: the declared Phpdup\Util\Version::STRING
        // is exactly what a bare-instantiated command of this build is.
        return Version::STRING;
    }

    /** Read GITHUB_TOKEN from env, ignoring the logged-in gh CLI token. */
    protected function githubToken(): string
    {
        return (string)($_ENV['GITHUB_TOKEN'] ?? getenv('GITHUB_TOKEN') ?: '');
    }

    /**
     * Resolve the HMAC verification key: raw-string env override wins,
     * otherwise the compiled-in constant (once-S05). When the override is
     * actually masking a different compiled key, it announces itself once
     * per run at the execute() entry (once-S101) — never silently.
     */
    protected function resolveVerificationKey(): string
    {
        $env = getenv(self::VERIFICATION_KEY_ENV);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return self::VERIFICATION_KEY;
    }

    /**
     * True when the env key is set to something OTHER than the compiled
     * constant — i.e. it masks a key choice this build did not make
     * (once-S101). An override equal to the compiled key masks nothing
     * and stays silent.
     */
    private function verificationKeyIsEnvOverridden(): bool
    {
        $env = getenv(self::VERIFICATION_KEY_ENV);
        return is_string($env) && $env !== '' && $env !== self::VERIFICATION_KEY;
    }

    /** True while the resolved key is the build placeholder or empty. */
    protected function verificationKeyIsPlaceholder(): bool
    {
        $key = $this->resolveVerificationKey();
        return $key === '' || $key === self::VERIFICATION_KEY_PLACEHOLDER;
    }

    private function placeholderKeyMessage(): string
    {
        return "Verification refused: this phpdup build carries the placeholder VERIFICATION_KEY ('"
            . self::VERIFICATION_KEY_PLACEHOLDER . "').\n"
            . '  No signature can be trusted until the release manager replaces it with the real '
            . "key (see docs/RELEASE.md; the raw secret also stays out of the phar only after the "
            . 'asymmetric-key owner action lands).\n'
            . '  For a development-only unverified install: --dev-allow-unsigned.';
    }

    /**
     * Loud stderr + output banner for --dev-allow-unsigned: this flag is
     * confined to development rigs and must be impossible to miss.
     */
    private function devUnsignedBanner(SymfonyStyle $io, OutputInterface $output): void
    {
        $lines = [
            '*** --dev-allow-unsigned: INSTALLING WITHOUT INTEGRITY VERIFICATION ***',
            'The artifact was NOT checked against a signed release manifest.',
            'A hostile or corrupted release would be installed verbatim.',
            'This flag is for development rigs only — never for production installs.',
        ];
        foreach ($lines as $line) {
            $io->writeln('<bg=red;fg=white>' . $line . '</>');
        }
        if ($output instanceof ConsoleOutputInterface) {
            $stderr = $output->getErrorOutput();
            foreach ($lines as $line) {
                $stderr->writeln($line);
            }
        }
    }

    /**
     * Loud banner for PHPDUP_UPDATE_VERIFICATION_KEY (once-S101, fixes
     * once-213/REL-06): the env override silently replaced this build's
     * compiled key, so a CI box and a dev box could disagree about what
     * verified while the bytes claimed success. Same announce convention
     * as devUnsignedBanner(): in-band styled lines plus raw mirror on the
     * error stream when one is reachable. Fires at most once per run and
     * stays silent when the env key merely repeats the compiled constant.
     */
    private function noticeVerificationKeyOverride(SymfonyStyle $io, OutputInterface $output): void
    {
        if ($this->envKeyOverrideNoticed) {
            return;
        }
        if (!$this->verificationKeyIsEnvOverridden()) {
            return;
        }
        $this->envKeyOverrideNoticed = true;

        $lines = [
            '*** ' . self::VERIFICATION_KEY_ENV . ' IS SET — COMPILED VERIFICATION KEY OVERRIDDEN ***',
            'This run verifies signatures against the environment-supplied key,',
            'not the key compiled into this build. Without the override a',
            'different verdict is possible (CI/dev divergence). See docs/RELEASE.md.',
        ];
        foreach ($lines as $line) {
            $io->writeln('<bg=red;fg=white>' . $line . '</>');
        }
        if ($output instanceof ConsoleOutputInterface) {
            $stderr = $output->getErrorOutput();
            foreach ($lines as $line) {
                $stderr->writeln($line);
            }
        }
    }

    /**
     * Verify the HMAC-SHA256 signature of a payload file (the release
     * manifest — once-S05 signs the manifest, not the phar, so the phar's
     * hash travels inside the signed envelope).
     *
     * Raw-string key contract: release.yml computes
     *   hash_hmac_file('sha256', 'phpdup.release.json', $HMAC_SECRET_KEY)
     * with NO base64 transform; this side must use the same raw key. Any
     * one-sided encoding silently guarantees a mismatch — that drift is
     * pinned by tests/Unit/Cli/UpdateCommandTest.php.
     *
     * A placeholder/empty key REFUSES (returns false), never passes.
     *
     * Override in tests to control verification outcome.
     */
    protected function verifySignature(string $payloadFile, string $expectedSig): bool
    {
        $key = $this->resolveVerificationKey();
        if ($key === '' || $key === self::VERIFICATION_KEY_PLACEHOLDER) {
            return false;
        }
        $actualSig = @hash_hmac_file('sha256', $payloadFile, $key);
        return is_string($actualSig) && hash_equals($expectedSig, $actualSig);
    }

    /**
     * Parse (don't validate downstream) the verified manifest envelope.
     * Returns the pinned artifact sha256, or null after emitting a
     * specific $io error — the manifest never reaches install logic in a
     * half-trusted shape.
     *
     * @param array<string, mixed>|null $manifest
     * @param string|null $releaseTag tag from the API response; null in
     *                                offline mode (binding noted instead)
     */
    private function validateManifest(?array $manifest, ?string $releaseTag, SymfonyStyle $io): ?string
    {
        if ($manifest === null) {
            $io->error('Release manifest is not valid JSON.');
            return null;
        }
        $schema = $manifest['schema'] ?? null;
        if ($schema !== self::MANIFEST_SCHEMA) {
            $io->error(sprintf(
                'Release manifest schema %s is not supported (this phpdup accepts schema %d only).',
                is_scalar($schema) ? (string)$schema : 'missing',
                self::MANIFEST_SCHEMA,
            ));
            return null;
        }
        if (($manifest['file'] ?? null) !== self::PHAR_ASSET_NAME) {
            $io->error(sprintf(
                'Release manifest pins an unexpected artifact: %s',
                is_string($manifest['file'] ?? null) ? $manifest['file'] : '(missing)',
            ));
            return null;
        }
        $tag = $manifest['tag'] ?? null;
        if (!is_string($tag) || $tag === '') {
            $io->error('Release manifest carries no tag.');
            return null;
        }
        if ($releaseTag !== null && $tag !== $releaseTag) {
            // Bind the manifest to THIS release metadata response: a signed
            // manifest for another tag must not be replayed onto this one.
            $io->error(sprintf(
                "Release manifest is pinned to tag %s but the release metadata names %s.",
                $tag,
                $releaseTag,
            ));
            return null;
        }
        if ($releaseTag === null) {
            $io->text("  Manifest tag: " . OutputFormatter::escape($tag) . "  (offline mode — not bound to a live release)");
        }
        $sha = $manifest['sha256'] ?? null;
        if (!is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha)) {
            $io->error('Release manifest carries no well-formed sha256 (64-hex required).');
            return null;
        }
        return $sha;
    }

    private function failed(SymfonyStyle $io, string $message): int
    {
        $io->error($message);
        return 1;
    }
}
