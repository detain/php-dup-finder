#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * phpdup phar builder.
 *
 * Produces a self-contained `phpdup.phar` in the project root that can be
 * dropped anywhere on PATH and run without `composer install` or a vendor/
 * directory. The phar is stamped with its version from
 * src/Util/Version.php — the one constant `bin/phpdup` and every report
 * payload read, so artifact `--version`, phar metadata and the reports'
 * `phpdup_version` cannot disagree (once-S30, php-dup-finder-once-034).
 * The build-time identity stamps (built instant, commit, branch, git tag)
 * ride in the phar metadata and dist-info.json ONLY — never in the stub
 * bytes — so two checkouts of the same commit build a token-identical
 * stub. The built instant is UTC-pinned and honors SOURCE_DATE_EPOCH
 * (once-111); an unresolvable git stamp collapses to the 'unknown'
 * sentinel on every platform, never an empty string (once-204); and
 * --compress admits only the [gz,bz2] token set, refusing typos instead
 * of mislabeling the artifact (once-177). None of this makes the phar
 * byte-reproducible — the stamps exist for audit attribution, which is
 * what the release headings and docs/RELEASE.md now say out loud.
 *
 * The archive also carries the project's own root LICENSE at its top level
 * (php-dup-finder-once-209, PKG-07): a redistributable "self-contained"
 * artifact must ship its own license text, not only the bundled packages'
 * license files preserved by the vendor filter below.
 *
 * Usage:
 *   php -d phar.readonly=0 build-phar.php [--compress=gz|bz2] [--out=PATH] [--no-git]
 *
 * Stub boots the autoloader from within the phar, then dispatches to
 * Symfony Console the same way `bin/phpdup` does — INCLUDING the once-S19
 * pre-dispatch routing guard, so bare / path-positional / named-subcommand
 * invocations behave identically through the artifact (php-dup-finder-
 * once-098). The kernel-visible launcher is a createDefaultStub() stub
 * given a real `#!/usr/bin/env php` shebang (php-dup-finder-once-035), so
 * the chmod'ed 0755 artifact is directly executable, as documented.
 *
 * --------------------------------------------------------------------------
 * SIZE NOTES
 * --------------------------------------------------------------------------
 * A lean --no-dev build measures ~18 MB (baseline 17.81 MB: nikic/php-parser,
 * symfony/console and the SugarCraft TUI stack dominate — the old "5–10 MB
 * expected" claim in this header was never reproducible and contradicted
 * the release lane's own measured artifact). Bigger means `composer install`
 * ran with dev dependencies (psalm, phpstan, phpunit each weigh tens of
 * megabytes). Always run:
 *
 *   composer install --no-dev --optimize-autoloader --no-interaction
 *
 * before invoking this builder.
 *
 * The builder also strips the following well-known cruft from inside vendor/
 * to keep the phar lean:
 *
 *   - tests/, Tests/, test/, examples/, docs/, doc/
 *   - phpunit.xml*, phpstan*, psalm*, .git*, composer.lock
 *   - *.md / *.rst documentation (READMEs, CHANGELOGs) — license texts are
 *     exempt via the explicit allow-list in shouldSkipVendorPath() below
 *     (php-dup-finder-once-096), so LICENSE.md-style licenses ship with
 *     the artifact instead of being silently stripped
 *   - editorconfig / styleci / scrutinizer config noise
 *
 * and excludes the residual zero-consumer src tier listed in
 * PHAR_EXCLUDED_SRC (once-S48: ExternalSort + FuzzCorpusGenerator —
 * census-enforced; the LSH half of the original roster was lifted at
 * once-S107 once once-S163 wired `--lsh-tier`, per the OWNER_GATES #2
 * posture recorded on the constant).
 *
 * To enable phar writes, set `phar.readonly=0` in php.ini, or pass
 * `-d phar.readonly=0` on the command line.
 */

const PHAR_NAME = 'phpdup.phar';
const STUB_NAME = 'phpdup-stub.php';
const DIST_INFO = 'dist-info.json';

/**
 * Zero-consumer src tier excluded from the artifact (once-S48 /
 * php-dup-finder-once-115), narrowed by once-S107.
 *
 * The original roster was five entries: the LSH scaling tier
 * (LshIndex, plus its MinHashSignature dependency and
 * BloomCandidateIndex) and the retired-from-corpus-duty
 * FuzzCorpusGenerator. Nothing outside the tier itself referenced them
 * in code (grep-proven at the step across src/, bin/, bench/); they
 * stayed in the checkout for their unit tests, and packing them into
 * every distributed artifact shipped dead weight.
 *
 * once-S163 (the `--lsh-tier` wiring of OWNER_GATES #2 ruling b)
 * changed the LSH half of that premise: src/Clustering/Clusterer.php
 * and src/Cli/Command.php now reference the LshIndex /
 * BloomCandidateIndex / MinHashSignature classes in CODE, so the
 * builder's own census refuses an artifact that ships the wired tier
 * excluded — a `phpdup.phar --lsh-tier` whose classes are missing at
 * phar:// time is exactly the silent split the census exists to
 * prevent. once-S163's impl report explicitly routed the lift to "a
 * following lane over build-phar.php"; once-S107 is that lane, and
 * dropping MinHashSignature/LshIndex/BloomCandidateIndex from this
 * roster IS the deliberate, loud act that arms the flag in the
 * artifact.
 *
 * The remaining two entries keep once-S48's posture: still zero
 * consumers in the shipped surface (the census re-proves it on EVERY
 * build via excludedTierConsumerScan() below and REFUSES the artifact
 * the moment either gains one), still living in the checkout for their
 * unit tests.
 */
const PHAR_EXCLUDED_SRC = [
    'src/Index/ExternalSort.php',
    'src/Testing/FuzzCorpusGenerator.php',
];

// Library seam (the bench/corpora.php PHPDUP_CORPORA_LIB idiom): defining
// PHPDUP_BUILD_PHAR_LIB before requiring this file binds the constants and
// functions WITHOUT building anything — the seam tests/Unit/Build/
// PharArtifactSmokeTest.php uses to run excludedTierConsumerScan() over
// the real shipped tree (the scan is __DIR__-rooted, so requiring this
// file from the repo pins it at the repo's own src/).
if (\defined('PHPDUP_BUILD_PHAR_LIB')) {
    return;
}

$opts = getopt('', ['compress::', 'out:', 'no-git']);
$compress = $opts['compress'] ?? false;
$outPath = $opts['out'] ?? __DIR__ . '/phpdup.phar';
$skipGit = isset($opts['no-git']);

// once-177 (PKG-05): --compress used to accept ANY token. `--compress=gzip`
// (the natural spelling, while this header documents gz|bz2) matched nothing,
// fell through to the GZ branch and renamed the artifact after the bogus word
// (raw string interpolation at the old :572), a warning-free mislabel. The
// flag now admits only the two real codec tokens; anything else refuses the
// build before a single archive byte is spent. An ABSENT flag (or the bare
// valueless spelling) keeps its historical meaning: no compression. The
// explicit EMPTY request `--compress=` is refused too (E-46 fix round 1,
// reviews/exec/E-46-r1.md FINDING 1): getopt('compress::') DROPS the key
// entirely for that spelling (echo-proved in the verdict), so the argv scan
// below is the only venue that can ever see it — someone who asked for a
// codec gets a refusal naming the set, not a silent uncompressed artifact.
foreach ($_SERVER['argv'] ?? [] as $arg) {
    if ($arg === '--compress=') {
        $compress = ''; // route into the shared refusal below
        break;
    }
}
// The '' value reaching the guard exists ONLY via that argv scan — getopt
// cannot deliver '' natively — and strict in_array() then refuses it.
if ($compress !== false && !in_array($compress, ['gz', 'bz2'], true)) {
    fwrite(STDERR, sprintf(
        "build-phar: --compress=%s is not a supported token — allowed are [gz,bz2]\n",
        $compress
    ));
    exit(1);
}

// ----------------------------------------------------------------------
// 1. Bootstrap
// ----------------------------------------------------------------------
if (\Phar::running() !== '') {
    fwrite(STDERR, "build-phar: must be run from the host PHP (not from inside a phar)\n");
    exit(1);
}
if (!is_dir(__DIR__ . '/vendor') || !is_file(__DIR__ . '/vendor/autoload.php')) {
    fwrite(STDERR, "build-phar: run `composer install --no-dev --optimize-autoloader` before building\n");
    exit(1);
}
if (ini_get('phar.readonly')) {
    fwrite(STDERR, "build-phar: phar.readonly is on — run `php -d phar.readonly=0 build-phar.php`\n");
    exit(1);
}

// Detect a dev-deps install and warn (vimeo/psalm, phpstan and phpunit are
// huge — shipping them inside the phar inflates it several-fold over the
// ~18 MB lean baseline; see SIZE NOTES above).
$devMarkers = [
    'vendor/vimeo/psalm',
    'vendor/phpstan/phpstan',
    'vendor/phpunit/phpunit',
];
$foundDev = [];
foreach ($devMarkers as $marker) {
    if (is_dir(__DIR__ . '/' . $marker)) {
        $foundDev[] = $marker;
    }
}
if ($foundDev !== []) {
    fwrite(STDERR, "build-phar: WARNING — vendor/ contains dev dependencies:\n");
    foreach ($foundDev as $d) {
        fwrite(STDERR, "  - {$d}\n");
    }
    fwrite(STDERR, "  Re-run `composer install --no-dev --optimize-autoloader` for a slim phar.\n");
    fwrite(STDERR, "  Building anyway with dev deps will produce a phar several-fold over the lean baseline.\n");
    fwrite(STDERR, "  One progress line prints per vendor package; the walk is single-pass streaming (once-S107).\n\n");
}

// ----------------------------------------------------------------------
// 2. Version — single-sourced from src/Util/Version.php (once-S30)
// ----------------------------------------------------------------------
// This used to scrape the baked literal out of `new Application('phpdup',
// 'x.y.z')` in bin/phpdup and fall back to a fabricated '0.0.0' when the
// scrape missed — a silent identity split: an artifact could stamp a
// version no launcher and no report ever emits (php-dup-finder-once-034,
// REL-11 half). The honest source is the Phpdup\Util\Version::STRING
// declaration itself (output-S03 consolidated the reporters onto it), and
// a failed parse is a broken build, not an occasion for a made-up number
// — fail loud.
$versionSrc = @file_get_contents(__DIR__ . '/src/Util/Version.php');
if (
    !is_string($versionSrc)
    || !preg_match('/const\s+STRING\s*=\s*"([^"]+)"/', $versionSrc, $m)
    || $m[1] === ''
) {
    fwrite(STDERR, "build-phar: cannot extract the Phpdup\\Util\\Version::STRING literal from src/Util/Version.php — refusing to stamp a made-up version into the artifact\n");
    exit(1);
}
$version = $m[1];

// ----------------------------------------------------------------------
// 3. Git identity — capture now before we're inside the phar
// ----------------------------------------------------------------------
// once-204 (X-04): these stamps used to shell `git … 2>/dev/null` through
// exec(). The POSIX redirect is decoration under cmd.exe (git's "not
// recognized" blurb reached the build's error stream, or the redirect target
// broke the spawn), and the whole empty-output half of the story was
// platform luck. The stamps now run through gitStampOrUnknown() below —
// stdout and stderr captured on separate pipes, git's stderr never re-emitted
// (the 'unknown' stamp IS the observable outcome), and any empty stdout
// collapses to the declared 'unknown' sentinel: a git-less host, a non-repo
// directory and an off-tag build all bake 'unknown', never a bare ''.
$gitCommit = $skipGit ? 'unknown' : gitStampOrUnknown('git rev-parse --short=8 HEAD');
$gitBranch = $skipGit ? 'unknown' : gitStampOrUnknown('git rev-parse --abbrev-ref HEAD');

// once-111 (DET-03/REL-06/SUPPLY-03): the built instant rode
// setMetadata + dist-info.json as a raw date('c') — a LOCAL-timezone
// wall-clock that drifted by host TZ under the release lane's
// reproducibility headings. The stamp is now UTC-pinned, and the
// reproducible-builds.org SOURCE_DATE_EPOCH (integer seconds since the
// Unix epoch) overrides it so auditors can pin the stamp deliberately.
// SOURCE_DATE_EPOCH makes two builds' STAMPS agree; it does not make the
// artifact byte-reproducible (the stamp entry itself, and any future
// input drift, still move between builds) — which is exactly why the
// release.yml headings and docs/RELEASE.md carry their qualifier now.
// A set-but-non-integer value is an ambiguous stamp request: refuse.
$sourceEpoch = getenv('SOURCE_DATE_EPOCH');
if ($sourceEpoch === false || $sourceEpoch === '') {
    $buildTime = gmdate('c');
} elseif (ctype_digit($sourceEpoch)) {
    $buildTime = (new DateTimeImmutable('@' . $sourceEpoch))->format('c');
} else {
    fwrite(STDERR, "build-phar: SOURCE_DATE_EPOCH is set but is not an integer Unix epoch — refusing to bake an ambiguous build stamp\n");
    exit(1);
}

// once-S30 (php-dup-finder-once-034): the git tag is the build-time stamp,
// recorded in the phar metadata and dist-info.json ONLY (never in the
// stub bytes — see section 5). On a release build (tag push, as
// .github/workflows/release.yml dispatches) this is the exact tag; off a
// tag it stays 'unknown' rather than inventing one — the reported version
// stays the single-sourced Version::STRING either way.
$gitTag = $skipGit ? 'unknown' : gitStampOrUnknown('git describe --tags --exact-match');

// ----------------------------------------------------------------------
// 4. Composer lock / installed packages for attribution
// ----------------------------------------------------------------------
$installedPackages = [];
$lockFile = __DIR__ . '/composer.lock';
if (is_file($lockFile)) {
    $lock = json_decode((string)file_get_contents($lockFile), true);
    if (isset($lock['packages']) && is_array($lock['packages'])) {
        foreach ($lock['packages'] as $pkg) {
            $installedPackages[] = [
                'name'    => $pkg['name'] ?? 'unknown',
                'version' => $pkg['version'] ?? 'unknown',
                'license' => $pkg['license'] ?? [],
            ];
        }
    }
}

// ----------------------------------------------------------------------
// 5. Build the stub
// ----------------------------------------------------------------------
$stub = <<<STUB
<?php
// phpdup phar stub — generated by build-phar.php
declare(strict_types=1);

const PHPDUP_PHAR_VERSION = '{{VERSION}}';

// once-S30 (php-dup-finder-once-034): the build instant, commit, branch
// and git tag are deliberately NOT stamped into these bytes. A wall-clock
// constant here made two checkouts of the same commit produce different
// artifacts — defeating the reproducibility posture release.yml documents
// ("the timestamp never has to be baked into the artifact bytes") and
// pointlessly churning the once-S31 stub-parity surface. The stamps live
// in the phar metadata and in dist-info.json instead; the stub carries
// only the version, and that version is read from the same
// Phpdup\Util\Version::STRING the launcher and every report payload use.

// Deliberately NO Phar::interceptFileFuncs() here (shell-S35). It reroutes
// every RELATIVE file call into the phar — so `phpdup.phar analyze .` (and
// `serve` with relative paths[]) scanned the artifact's own tree and
// silently reported 0 files while the checkout found clusters. Every load
// the phar genuinely needs (autoload, profiles/) uses absolute phar://
// paths and never relied on the interception.

// Phar::running(true)  returns the phar:// stream URL ("phar:///path/foo.phar").
// Phar::running(false) returns just the on-disk filename ("/path/foo.phar").
// We want the on-disk path so we can build a clean autoload URL ourselves.
\$pharFs = \Phar::running(false);
if (\$pharFs === '') {
    fwrite(STDERR, "phpdup: must be run from inside the phar\\n");
    exit(1);
}

\$autoload = 'phar://' . \$pharFs . '/vendor/autoload.php';
if (!is_file(\$autoload)) {
    fwrite(STDERR, "phpdup: autoload not found inside phar (looked for {\$autoload})\\n");
    exit(1);
}

require \$autoload;

use Symfony\\Component\\Console\\Application;
use Phpdup\\Cli\\AuditCommand;
use Phpdup\\Cli\\Command;
use Phpdup\\Cli\\CompletionCommand;
use Phpdup\\Cli\\InitCommand;
use Phpdup\\Cli\\ServeCommand;
use Phpdup\\Cli\\UpdateCommand;

\$app = new Application('phpdup', PHPDUP_PHAR_VERSION);
\$cmd = new Command();
\$app->add(\$cmd);
// `phpdup init` — registered exactly as bin/phpdup does (shell-S35): the
// stub previously shipped the checkout command surface minus init, so
// `phpdup.phar list` lied about what the artifact can run.
\$app->add(new InitCommand());
\$app->add(new UpdateCommand());
\$app->add(new CompletionCommand());
\$app->add(new ServeCommand());
// Item 8.2 / once-S10 (php-dup-finder-once-026): `phpdup audit` — the
// checkout launcher registers AuditCommand (bin/phpdup); this stub used
// to omit it, so `phpdup.phar audit src` fell through the routing guard
// into `analyze audit` — a wrong-command SUCCESS (exit 0, report
// printed), the worst misroute class. The artifact must carry the full
// checkout command surface; the once-S10 launch-parity belt in
// tests/Unit/Cli/ pins this registration against bin/phpdup.
\$app->add(new AuditCommand());
\$app->setDefaultCommand(\$cmd->getName(), false);

// once-S31 (php-dup-finder-once-098) ported the pre-dispatch routing
// guard from bin/phpdup token-for-token; once-S10 (php-dup-finder-once-026
// / once-226) single-sources it: both launch venues now call
// Command::applyLaunchGuard(), so a verb registered in one and spliced
// into analyze in the other is structurally impossible (and verb-
// collision typos like `phpdup.phar update` refuse with did-you-mean
// instead of silently analyzing the word). The once-S31 smoke pins stay
// behavioral: same invocations, same answers through artifact and
// checkout.
\$refusal = Command::applyLaunchGuard(\$app, \$cmd->getName());
if (null !== \$refusal) {
    fwrite(STDERR, \$refusal . "\\n");
    exit(1);
}
exit(\$app->run());

__HALT_COMPILER();
STUB;

$stub = strtr($stub, ['{{VERSION}}' => $version]);
// Fail loud on template drift: a leftover token would ship literal
// '{{...}}' bytes inside the executable artifact (once-S30).
if (str_contains($stub, '{{')) {
    fwrite(STDERR, "build-phar: un-substituted stub token remains — refusing to ship a templated stub\n");
    exit(1);
}

// ----------------------------------------------------------------------
// 6. Assemble the phar — streaming, single-sign (once-S107)
// ----------------------------------------------------------------------
// once-S107 (php-dup-finder-once-229): assembly used to loop
// Phar::addFile() entry by entry. Even between startBuffering() and
// stopBuffering(), EVERY addFile re-hashes the archive that has grown so
// far, so the old build was O(n²) — measured on this host: 2000 synthetic
// entries took 205s via addFile (per-batch cost climbing linearly with n)
// against 1.8s for 4000 entries via buildFromIterator (cost climbing with
// n). The vendor+src walk of a real tree extrapolated to tens of minutes
// (the finding's QA-04 leg ran >35 min to no completion), which is why
// every artifact smoke before this step could only ever exercise
// truncated mini-builds. buildFromIterator() admits the whole file list in
// one streaming pass and the archive is signed ONCE at stopBuffering(); a
// cold build lands in minutes and the full-build smoke is now an
// honest unit leg (PharArtifactSmokeTest).
//
// Entry equivalence was measured, not assumed: for the same source files
// the per-entry name/size/content dumps of the addFile loop and of
// buildFromIterator are identical (the extension routes both through the
// same add-entry path; the difference is purely how often the growing
// archive gets re-processed). The generators below preserve the old walk
// order (vendor DFS, src DFS, then the discrete legs), the XP-09
// separator fold, the once-S98 per-package progress lines, the
// PHAR_EXCLUDED_SRC census, every refusal message verbatim, and the
// build-summary counters.
//
// Ordering note (once-S107): the tier census, profiles and root-LICENSE
// guards (6-pre) now run BEFORE the output file is unlinked and the
// archive is created — the same fail-loud refusals, raised one stage
// earlier, so a broken input tree can no longer destroy the previous
// artifact first.

// 6-pre. Fail-loud guards, raised before any archive byte is spent:
//   - PHAR_EXCLUDED_SRC zero-consumer census (the old 6b check)
//   - profiles/*.json existence (the old 6f check)
//   - root LICENSE existence (the old 6g check)
// Same messages, same exit codes, moved upstream of the unlink below —
// this reordering is disclosed in the once-S107 impl report.
$tierRefusals = excludedTierConsumerScan();
if ($tierRefusals !== []) {
    fwrite(STDERR, "build-phar: the PHAR_EXCLUDED_SRC tier is no longer zero-consumer — refusing to ship it excluded:\n");
    foreach ($tierRefusals as $refusal) {
        fwrite(STDERR, "  - {$refusal}\n");
    }
    fwrite(STDERR, "  A wired tier (e.g. --lsh-tier, once-S163 / OWNER_GATES #2) must ship in the artifact: drop the file(s) above from PHAR_EXCLUDED_SRC in build-phar.php and rebuild.\n");
    exit(1);
}
$profileFiles = glob(__DIR__ . '/profiles/*.json') ?: [];
if ($profileFiles === []) {
    fwrite(STDERR, "build-phar: profiles/*.json not found — shipping the init command without its data would make `phpdup.phar init` dead on arrival\n");
    exit(1);
}
if (!is_file(__DIR__ . '/LICENSE')) {
    fwrite(STDERR, "build-phar: root LICENSE not found — a redistributable artifact must carry its own license text (php-dup-finder-once-209)\n");
    exit(1);
}

if (file_exists($outPath)) {
    unlink($outPath);
}
$phar = new \Phar($outPath, 0, basename($outPath));
$phar->setSignatureAlgorithm(\Phar::SHA256);
$phar->startBuffering();

// Counters for the build summary. The generators below fill them while
// buildFromIterator() pulls entries; $counters is bound by reference.
$counters = [
    'vendor_added'    => 0,
    'vendor_skipped'  => 0,
    'src_added'       => 0,
    'src_excluded'    => 0,
    'profiles_added'  => 0,
    'license_added'   => 0,
    'bytes_skipped'   => 0,
];

// 6a. Stream vendor/ — filtering out test/docs/CI cruft, walking the tree
// exactly once (the generator IS the old foreach loop; buildFromIterator
// just consumes it without re-processing the growing archive).
// once-S98 (php-dup-finder-once-123, QA-L4): the walk prints one progress
// line per package boundary on STDERR and the summary carries the
// measured walk time — the feature that made the pre-once-S107 stall
// legible. DFS traversal keeps each package directory's subtree
// contiguous; an exotic split layout may print the same package twice,
// but the running totals stay honest.
$vendorEntries = (static function () use (&$counters): \Generator {
    $baseVendor = __DIR__ . '/vendor';
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($baseVendor, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::LEAVES_ONLY,
    );
    $pkgNow     = null;
    $pkgAdded   = 0;
    $pkgSkipped = 0;
    /** @var \SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->isDir()) {
            continue;
        }
        // XP-09 (php-dup-finder-once-127, once-S102): getSubPathName() joins
        // with the OS-native separator, so a Windows-built phar would mint
        // entry keys like `vendor\pkg\file.php` — literal backslash names the
        // composer PSR-4 map inside the phar cannot resolve. The published
        // artifact is safe (release.yml builds on ubuntu-latest, and the
        // once-S56 artifact-smoke job execs that same Linux build); this is
        // the belt for users who follow the README and build on Windows. On
        // POSIX DIRECTORY_SEPARATOR === '/' and the fold is a byte no-op.
        $localPath = 'vendor/' . str_replace(\DIRECTORY_SEPARATOR, '/', $iterator->getSubPathName());

        $seg = \explode('/', $localPath);
        $pkg = isset($seg[2]) ? $seg[1] . '/' . $seg[2] : '(vendor root files)';
        if ($pkg !== $pkgNow) {
            if ($pkgNow !== null) {
                \fwrite(STDERR, \sprintf("build-phar:   vendor %-28s added=%-4d skipped=%-4d  (totals %d/%d)\n", $pkgNow, $pkgAdded, $pkgSkipped, $counters['vendor_added'], $counters['vendor_skipped']));
            }
            $pkgNow     = $pkg;
            $pkgAdded   = 0;
            $pkgSkipped = 0;
        }

        if (shouldSkipVendorPath($localPath)) {
            $counters['vendor_skipped']++;
            $counters['bytes_skipped'] += $file->getSize();
            $pkgSkipped++;
            continue;
        }
        $counters['vendor_added']++;
        $pkgAdded++;
        yield $localPath => $file->getPathname();
    }

    if ($pkgNow !== null) {
        \fwrite(STDERR, \sprintf("build-phar:   vendor %-28s added=%-4d skipped=%-4d  (totals %d/%d)\n", $pkgNow, $pkgAdded, $pkgSkipped, $counters['vendor_added'], $counters['vendor_skipped']));
    }
})();
$walkStart = \microtime(true);
$phar->buildFromIterator($vendorEntries);
$vendorWalkSeconds = \microtime(true) - $walkStart;

// 6b. Stream src/ (everything PHP) except the residual zero-consumer tier
// (PHAR_EXCLUDED_SRC, once-S48, narrowed by once-S107). The exclusion's
// premise is re-proved on every build: if a remaining entry gains a
// consumer the artifact would ship the wired flag inert inside the phar
// while working in the checkout, so the builder refuses instead of
// laundering the split. Lifting an exclusion is the loud, deliberate fix
// — exactly what once-S107 did for the once-S163-wired LSH tier (see the
// constant's docblock).
// (The census runs up-front in 6-pre above: same refusal, raised before
// the first archive byte is spent.)
// 6c. bin/phpdup rides the same streaming pass right after the src walk —
// for reference (the phar uses its own stub, but shipping the original
// entrypoint helps reproducibility).
$srcEntries = (static function () use (&$counters): \Generator {
    $excludedSrc = array_fill_keys(PHAR_EXCLUDED_SRC, true);
    $srcDir = __DIR__ . '/src';
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::LEAVES_ONLY,
    );
    foreach ($iterator as $file) {
        if ($file->isDir() || !str_ends_with($file->getFilename(), '.php')) {
            continue;
        }
        $localPath = 'src/' . str_replace(\DIRECTORY_SEPARATOR, '/', $iterator->getSubPathName()); // XP-09 fold, see vendor leg above
        if (isset($excludedSrc[$localPath])) {
            $counters['src_excluded']++;
            continue;
        }
        $counters['src_added']++;
        yield $localPath => $file->getPathname();
    }
    yield 'bin/phpdup' => __DIR__ . '/bin/phpdup';
})();
$phar->buildFromIterator($srcEntries);

// 6d. Embed the stub script as an in-phar file. createDefaultStub()
// generates a launcher that includes this file via phar:// — so it must
// be inside the phar, not on disk.
$phar->addFromString(STUB_NAME, $stub);

// 6e. Embed dist-info metadata — the home of the build-time identity
// stamps once-S30 moved out of the stub (built instant, commit, branch,
// git tag). Read it without booting the artifact (stream-wrapper read —
// E-46: casting $phar["dist-info.json"] to string yields the entry's
// phar:// PATH, not its bytes; PharFileInfo has no content __toString):
//   php -r 'echo file_get_contents("phar://phpdup.phar/dist-info.json");'
$distInfo = json_encode([
    'version'   => $version,
    'built'     => $buildTime,
    'commit'    => $gitCommit,
    'branch'    => $gitBranch,
    'tag'       => $gitTag,
    'packages'  => $installedPackages,
], JSON_PRETTY_PRINT);
$phar->addFromString(DIST_INFO, (string)$distInfo);

// 6f/6g. Stream profiles/ and the root LICENSE.
//
// profiles/: the stub now ships `init`, and InitCommand reads its data at
// runtime through ProfileRegistry::bundled(), i.e. dirname(__DIR__, 2) .
// '/profiles' (shell-S35). Inside the phar that path resolves to
// <phar>/profiles, so the tree must travel with the artifact or the listed
// command would be a lie. This is the same posture as the vendor/autoload
// guard above; the emptiness refusal now lands in 6-pre.
//
// LICENSE (php-dup-finder-once-209, PKG-07): the docs advertise the
// artifact as the "self-contained PHAR binary" and the vendor filter
// already carries every bundled package's license text (once-096) — but
// the project's own MIT license was the one legal file the archive never
// shipped. .gitattributes lists LICENSE as runtime export surface
// (once-097), so a tree reaching this leg without it is broken input, not
// a license-free build posture; the refusal likewise lands in 6-pre.
$tailEntries = (static function () use (&$counters, $profileFiles): \Generator {
    foreach ($profileFiles as $profileFile) {
        $counters['profiles_added']++;
        yield 'profiles/' . basename($profileFile) => $profileFile;
    }
    $counters['license_added']++;
    yield 'LICENSE' => __DIR__ . '/LICENSE';
})();
$phar->buildFromIterator($tailEntries);

// 6h. Set the launcher stub. createDefaultStub() output begins with
// '<?php', so the artifact as written here had NO shebang: ./phpdup.phar
// died with ENOEXEC under execve even though the build chmods it 0755
// and the docs promise a PATH-droppable binary (php-dup-finder-once-035).
// PHP only skips a shebang on the PRIMARY script, so the inner
// phpdup-stub.php deliberately starts at '<?php' (a shebang in an
// INCLUDED file is echoed raw to stdout on every run).
$phar->setStub("#!/usr/bin/env php\n" . $phar->createDefaultStub(STUB_NAME));
$phar->setMetadata([
    'version' => $version,
    'built'   => $buildTime,
    'commit'  => $gitCommit,
    'branch'  => $gitBranch,
    'tag'     => $gitTag,
]);
$phar->stopBuffering();

// ----------------------------------------------------------------------
// 7. Optional compression
// ----------------------------------------------------------------------
// once-177: $compress is validated against the [gz,bz2] roster at the option
// parse (false/'' keep their historical meaning: no compression), so the
// token reaching this leg always names the codec the bytes actually carry —
// the rename suffix and the Phar:: constant cannot disagree.
if ($compress) {
    $phar->compress($compress === 'bz2' ? \Phar::BZ2 : \Phar::GZ);
    $outPath .= '.' . $compress;
}

@chmod($outPath, 0755);

$size = filesize($outPath);
fwrite(STDOUT, sprintf(
    "build-phar: %s\n  size:    %s bytes (%.2f MB)\n  version: %s\n  commit:  %s\n  vendor:  %d files added, %d skipped (%s bytes saved)\n  src:     %d files added, %d tier files excluded (once-S48 zero-consumer census clean)\n  profiles: %d files added\n  license: %d file embedded\n",
    $outPath,
    number_format((int)$size),
    $size / 1024 / 1024,
    $version,
    $gitCommit,
    $counters['vendor_added'],
    $counters['vendor_skipped'],
    number_format($counters['bytes_skipped']),
    $counters['src_added'],
    $counters['src_excluded'],
    $counters['profiles_added'],
    $counters['license_added'],
));
fwrite(STDOUT, \sprintf("  walk-time: %.1fs (vendor)\n", $vendorWalkSeconds));

if ($size > 30 * 1024 * 1024) {
    fwrite(STDERR, "\nbuild-phar: WARNING — phar exceeds 30 MB.\n");
    fwrite(STDERR, "  A lean --no-dev build measures ~18 MB; beyond 30 MB the QA stack\n");
    fwrite(STDERR, "  (psalm/phpstan/phpunit) is almost certainly riding along.\n");
    fwrite(STDERR, "  Fix:          composer install --no-dev --optimize-autoloader && rerun this script.\n");
}

exit(0);

// ======================================================================
// Excluded-tier consumer census (once-S48 / php-dup-finder-once-115)
// ======================================================================

/**
 * Re-prove the zero-consumer premise of PHAR_EXCLUDED_SRC on this tree.
 *
 * Scans every src/*.php file NOT itself in the excluded set for a
 * code-level reference to an excluded tier class basename (imported or
 * otherwise — `use`, `new`, type, static call all land). Comment-only
 * lines are admissible mentions: docblock prose about the tier must not
 * hold the packaging decision hostage. Any hit means the tier is wired
 * into the runtime surface and the exclusion is stale — returning the
 * refusal lines lets the builder die loudly rather than ship an artifact
 * whose wired flag (OWNER_GATES #2: `--lsh-tier`) finds its classes
 * missing at phar:// time.
 *
 * @return list<string> one "path:line — `Symbol`" line per code reference
 */
function excludedTierConsumerScan(): array
{
    /** @var array<string,true> $symbols tier basenames to watch */
    $symbols = [];
    foreach (PHAR_EXCLUDED_SRC as $excluded) {
        $symbols[basename($excluded, '.php')] = true;
    }
    $excludedSet = array_fill_keys(PHAR_EXCLUDED_SRC, true);

    $refusals = [];
    $srcRoot  = __DIR__ . '/src';
    if (!is_dir($srcRoot)) {
        return $refusals; // nothing to consume anything (bootstrap guards fail later)
    }
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($srcRoot, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::LEAVES_ONLY,
    );
    foreach ($files as $file) {
        /** @var \SplFileInfo $file */
        if ($file->isDir() || !str_ends_with($file->getFilename(), '.php')) {
            continue;
        }
        $rel = 'src/' . str_replace(\DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($srcRoot) + 1));
        if (isset($excludedSet[$rel])) {
            continue; // the tier referencing itself is the tier — no consumer here
        }
        $lines = @file($file->getPathname(), FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            continue;
        }
        foreach ($lines as $idx => $line) {
            $t = ltrim($line);
            // Skip comment-only lines: '//', '#' (but NOT PHP attributes,
            // which start '#['), '/*' and docblock continuation '*'.
            if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '/*')
                || str_starts_with($t, '*') || (str_starts_with($t, '#') && !str_starts_with($t, '#['))
            ) {
                continue;
            }
            foreach (array_keys($symbols) as $symbol) {
                if (preg_match('/\b' . preg_quote($symbol, '/') . '\b/', $t) === 1) {
                    $refusals[] = sprintf('%s:%d — `%s`', $rel, $idx + 1, $symbol);
                }
            }
        }
    }
    return $refusals;
}

// ======================================================================
// Git identity stamp runner (once-204 / php-dup-finder-once-204)
// ======================================================================

/**
 * Run a git identity-stamp command and return its trimmed stdout, or the
 * declared 'unknown' sentinel when there is nothing to stamp.
 *
 * stdout and stderr are captured on SEPARATE pipes: git's error output
 * (missing binary, non-repository, no exact-match tag) never reaches the
 * build's own stream on any platform — the POSIX `2>/dev/null` inside the
 * old exec() string did that only on sh, silently under cmd.exe it did not
 * (php-dup-finder-once-204). A failed spawn, a non-zero exit or an empty
 * stdout all collapse to 'unknown', the sentinel every downstream reader
 * and the builder's own prose already treat as the missing-data answer.
 * The captured stderr is deliberately discarded — the 'unknown' stamp IS
 * the observable outcome; the capture exists only to keep it off STDERR.
 */
function gitStampOrUnknown(string $command): string
{
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return 'unknown';
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]); // captured, never re-emitted
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    unset($stderr);
    $stamp = trim($stdout);
    return $stamp === '' ? 'unknown' : $stamp;
}

// ======================================================================
// verify:phar staleness gate (once-159 / php-dup-finder-once-159)
// ======================================================================

/**
 * Refuse to verify a phar that is not the build of the CURRENT HEAD.
 *
 * The composer `verify:phar` script used to run sha256sum + `--version`
 * against whatever phpdup.phar happened to be lying in the working
 * directory — a gitignored artifact built hours before the last pull passed
 * its own verify leg green while carrying code that is not in the tree it is
 * being verified against (the finding measured a real 2-hour gap). The gate
 * compares the builder's own embedded identity stamp — dist-info.json's
 * `commit`, written by section 3 above, which is `git rev-parse --short=8
 * HEAD` at build time — against the CURRENT short-8 HEAD and refuses on any
 * mismatch. Every refusal names both stamps so the fix reads off the line:
 * a stale phar, a foreign phar, an --no-git/git-less build ('unknown' vs a
 * real HEAD), an unbuilt working dir, or nowhere to compare against (no git
 * HEAD). exit 0 = the artifact is this tree's build, 1 = refused.
 *
 * @return int 0 fresh / 1 refused (process exit code for the composer leg)
 */
function verifyPharStaleness(string $pharPath = 'phpdup.phar'): int
{
    if (!is_file($pharPath)) {
        fwrite(STDERR, "verify:phar: {$pharPath} not found — run `composer run-script build:phar` first\n");
        return 1;
    }
    try {
        $phar = new Phar($pharPath); // also admits the signature check — a corrupt phar throws
        if (!isset($phar[DIST_INFO])) {
            fwrite(STDERR, "verify:phar: {$pharPath} carries no " . DIST_INFO . " — not built by this builder; refusing to verify an anonymous artifact\n");
            return 1;
        }
        // Read the entry as CONTENTS through the phar:// stream wrapper.
        // A direct (string) cast of $phar[DIST_INFO] would stringify to the
        // entry's phar:// path (PharFileInfo extends the filesystem
        // iterator, it has no content __toString) — the same trap the
        // section 6e recipe comment above used to carry; E-46 caught it
        // live on the verify leg and fixed both venues.
        $raw = @file_get_contents('phar://' . $phar->getPath() . '/' . DIST_INFO);
        if (!is_string($raw)) {
            fwrite(STDERR, "verify:phar: cannot read " . DIST_INFO . " out of {$pharPath}\n");
            return 1;
        }
        $info = json_decode($raw, true);
    } catch (\Throwable $e) {
        fwrite(STDERR, "verify:phar: cannot read {$pharPath}: {$e->getMessage()}\n");
        return 1;
    }
    if (!is_array($info) || !isset($info['commit']) || !is_string($info['commit']) || $info['commit'] === '') {
        fwrite(STDERR, "verify:phar: {$pharPath} has no readable commit stamp in its " . DIST_INFO . " — refusing to verify an unattributable artifact\n");
        return 1;
    }
    $head = gitStampOrUnknown('git rev-parse --short=8 HEAD');
    if ($head === 'unknown') {
        fwrite(STDERR, "verify:phar: no git HEAD to compare against (phar commit stamp '{$info['commit']}') — cannot prove the artifact is this tree's build; refusing\n");
        return 1;
    }
    if ($info['commit'] !== $head) {
        fwrite(STDERR, sprintf(
            "verify:phar: phar commit stamp '%s' does not match HEAD '%s' — the binary is stale or foreign. Rebuild with `composer run-script build:phar`.\n",
            $info['commit'],
            $head
        ));
        return 1;
    }
    fwrite(STDOUT, "verify:phar: phar commit stamp '{$head}' matches HEAD — artifact is this tree's build\n");
    return 0;
}

// ======================================================================
// Vendor cruft filter
// ======================================================================

/**
 * Decide whether a `vendor/...` path is build-time / dev-only cruft that
 * does not belong in the runtime phar.
 *
 * Conservative: only skip well-known noise. When in doubt, keep the file.
 */
function shouldSkipVendorPath(string $localPath): bool
{
    // Path components for fast membership checks.
    $parts = explode('/', $localPath);
    $basename = $parts[array_key_last($parts)] ?? '';
    $lcBase = strtolower($basename);

    // Drop entire test / example / docs trees from any package.
    foreach ($parts as $segment) {
        $lc = strtolower($segment);
        if (in_array($lc, ['tests', 'test', 'examples', 'example', 'docs', 'doc'], true)) {
            return true;
        }
    }

    // Drop CI / static-analysis configuration files at any level.
    static $skipBasenames = [
        'phpunit.xml', 'phpunit.xml.dist',
        'phpstan.neon', 'phpstan.neon.dist', 'phpstan-baseline.neon',
        'psalm.xml', 'psalm.xml.dist', 'psalm-baseline.xml',
        'phpcs.xml', 'phpcs.xml.dist', '.php-cs-fixer.php', '.php-cs-fixer.dist.php',
        '.scrutinizer.yml', '.styleci.yml', '.travis.yml', '.editorconfig',
        '.gitignore', '.gitattributes', '.gitmodules',
        'composer.lock', 'package.json', 'package-lock.json',
        'codecov.yml', '.codecov.yml', 'sonar-project.properties',
    ];
    if (in_array($lcBase, $skipBasenames, true)) {
        return true;
    }

    // Drop Markdown / reStructuredText documentation (README, CHANGELOG,
    // UPGRADE, ...) — but keep license texts (php-dup-finder-once-096):
    // a redistributable artifact must carry every bundled package's
    // license, and several packages publish it ONLY as LICENSE.md /
    // LICENCE.md (fidry/cpu-core-counter and spatie/array-to-xml do in
    // this repo's dev tree; today's lean runtime tree ships plain LICENSE
    // files only, so this allow-list is the belt for the next addition).
    // Match the legal basename exactly; every other .md/.rst stays cruft.
    static $licenseDocs = [
        'license.md', 'licence.md', 'license.rst', 'licence.rst',
        'copying.md', 'copying.rst', 'copyright.md', 'copyright.rst',
        'notice.md', 'notice.rst',
    ];
    if (str_ends_with($lcBase, '.md') || str_ends_with($lcBase, '.rst')) {
        return !in_array($lcBase, $licenseDocs, true);
    }

    // Drop hidden GitHub workflow / CI dirs (`.github/`, `.gitlab/`).
    foreach ($parts as $segment) {
        if ($segment === '.github' || $segment === '.gitlab') {
            return true;
        }
    }

    return false;
}
