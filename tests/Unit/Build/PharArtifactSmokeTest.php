<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;

/**
 * once-S97 (php-dup-finder-once-209, PKG-07): the self-contained phar must
 * carry the project's OWN root LICENSE — the vendor filter (once-096) has
 * long shipped every bundled package's license text, but the archive
 * redistributing MIT code omitted its own license file entirely.
 *
 * The mini-checkout builds stay the default harness shape: they are
 * hand-fulls of bytes, hermetic, and pin the refusal grammar exactly.
 * Before once-S107 they were ALSO the only feasible shape — the shipped
 * builder's per-entry addFile loop re-processed the growing archive and
 * made a full-tree build quadratic (php-dup-finder-once-229: >35 min to
 * no completion). With the streaming single-sign assembly landed, this
 * file additionally runs the REAL builder over the REAL checkout in
 * testFullCheckoutBuildCarriesTheCompleteShippedSurface — the full
 * artifact smoke once-229 said could never run as a unit leg. The
 * once-S30/once-S31/once-S10 stub laws (shebang, version splicing,
 * stamps kept out of stub bytes, the applyLaunchGuard verb-gate) are
 * pinned there on the genuinely-shipped artifact, not a truncated proxy.
 *
 * phar WRITING needs phar.readonly=0, which is NOT ini_set-able
 * (changeable would have to be PHP_INI_ALL; it is not, verified on the
 * host), so the write legs run under `php -d phar.readonly=0` while this
 * process only ever OPENS archives for reading (always permitted).
 */
final class PharArtifactSmokeTest extends TestCase
{
    private const MINI_VERSION = '0.0.0-artifact-smoke';

    /** @var list<string> */
    private array $scratchDirs = [];

    /** @var list<string> */
    private array $builtPhars = [];

    protected function tearDown(): void
    {
        foreach ($this->builtPhars as $pharPath) {
            // Phar::unlinkArchive() is the extension's own unload+delete
            // path; plain unlink on a loaded archive is refused by design.
            if (is_file($pharPath)) {
                \Phar::unlinkArchive($pharPath);
            }
        }
        $this->builtPhars = [];

        foreach ($this->scratchDirs as $dir) {
            $this->deleteTree($dir);
        }
        $this->scratchDirs = [];

        parent::tearDown();
    }

    public function testBuiltPharCarriesRootLicenseByteIdentical(): void
    {
        $root = $this->makeMiniCheckout();
        $out  = $root . '/phpdup-mini.phar';

        [$code, $stdout, $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(0, $code, "builder refused the mini tree — stderr was:\n{$stderr}");
        $this->assertFileExists($out);
        $this->assertStringContainsString('license: 1 file embedded', $stdout, 'the build summary must disclose the license leg');

        $phar = new \Phar($out);
        $this->builtPhars[] = $out;

        $this->assertTrue(
            isset($phar['LICENSE']),
            'the phar list must contain LICENSE (AGENTS/docs/RELEASE.md promise a self-contained artifact; php-dup-finder-once-209)',
        );
        $this->assertStringEqualsFile(
            $root . '/LICENSE',
            (string) file_get_contents('phar://' . $out . '/LICENSE'),
            'the embedded LICENSE must be the root license byte-for-byte, not a stamp or summary',
        );
    }

    public function testPharListingCarriesTheFullRuntimeSurfaceAndUntouchedStubLaws(): void
    {
        $root = $this->makeMiniCheckout();
        $out  = $root . '/phpdup-mini.phar';

        [$code, , $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(0, $code, "builder refused the mini tree — stderr was:\n{$stderr}");

        $phar = new \Phar($out);
        $this->builtPhars[] = $out;

        $listing = [];
        $iterator = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::LEAVES_ONLY);
        $prefix = 'phar://' . $out . '/';
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $relative = str_starts_with($entry->getPathname(), $prefix)
                ? substr($entry->getPathname(), strlen($prefix))
                : $entry->getPathname();
            $listing[] = str_replace(\DIRECTORY_SEPARATOR, '/', $relative); // XP-09 fold, mirrors the builder
        }
        sort($listing);

        // LICENSE now rides the complete shipped surface; every other entry
        // pins that the new leg displaced nothing (once-S107's byte-compare
        // baseline). A new file appearing here without a step that owns it
        // fails exactly as a vanished one does.
        $this->assertSame([
            'LICENSE',
            'bin/phpdup',
            'dist-info.json',
            'phpdup-stub.php',
            'profiles/mini.json',
            'src/Example.php',
            'src/Util/Version.php',
            'vendor/autoload.php',
        ], $listing);

        // f30/once-035 belt: kernel-visible launcher keeps its shebang and
        // still delegates to the embedded inner stub — the license leg must
        // not have nudged the setStub wiring.
        $stub = $phar->getStub();
        $this->assertStringStartsWith("#!/usr/bin/env php\n<?php", $stub);
        $this->assertStringContainsString('phpdup-stub.php', $stub);

        // once-S30 belt, re-verified post-S97: the inner stub carries the
        // single-sourced version and NOTHING else identity-shaped — the
        // build stamps ('unknown' under --no-git) stay in metadata and
        // dist-info.json, never in stub bytes; no unsubstituted token ships.
        $innerStub = (string) file_get_contents('phar://' . $out . '/phpdup-stub.php');
        $this->assertStringContainsString("PHPDUP_PHAR_VERSION = '" . self::MINI_VERSION . "'", $innerStub);
        $this->assertStringNotContainsString('unknown', $innerStub);
        $this->assertStringNotContainsString('{{', $innerStub);

        $distInfo = json_decode((string) file_get_contents('phar://' . $out . '/dist-info.json'), true);
        $this->assertIsArray($distInfo);
        $this->assertSame(self::MINI_VERSION, $distInfo['version'] ?? null);
        $this->assertSame('unknown', $distInfo['commit'] ?? null, '--no-git stamps ride dist-info, not the stub');

        $metadata = $phar->getMetadata();
        $this->assertIsArray($metadata);
        $this->assertSame(self::MINI_VERSION, $metadata['version'] ?? null);
    }

    public function testMissingRootLicenseRefusesTheBuild(): void
    {
        // The fail-loud arm IS the defect-shape pin: drop the is_file guard
        // (or make it a silent skip) and a license-free artifact ships green.
        $root = $this->makeMiniCheckout();
        $out  = $root . '/phpdup-mini.phar';
        $this->assertTrue(unlink($root . '/LICENSE'));

        [$code, , $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(1, $code, 'a checkout without the runtime-surface LICENSE is broken input — the builder must refuse, not ship license-free');
        $this->assertStringContainsString('LICENSE', $stderr);
        $this->assertStringContainsString('php-dup-finder-once-209', $stderr, 'the refusal must name its finding');
    }

    // ------------------------------------------------------------------
    // once-S48 (php-dup-finder-once-115): zero-consumer tier exclusion
    // ------------------------------------------------------------------

    /**
     * Stand-ins for the once-S48 tier paths at their REAL manifest paths so
     * both legs of the exclusion roster run against checkout-relative
     * paths: the two entries still in PHAR_EXCLUDED_SRC (ExternalSort,
     * FuzzCorpusGenerator) must vanish from the artifact, and the three
     * LSH-tier entries lifted at once-S107 (once once-S163 wired
     * `--lsh-tier` in code) must now SHIP — the lift is pinned from both
     * sides here. The LshIndex body mirrors the real file's tier-internal
     * import of MinHashSignature (LshIndex.php:7), which since the lift is
     * an ordinary shipped-src reference, never a census consumer of an
     * excluded entry.
     *
     * @var array<string,string>
     */
    private const TIER_SOURCES = [
        'src/Fingerprint/MinHashSignature.php' =>
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Fingerprint;\n\nfinal class MinHashSignature\n{\n}\n",
        'src/Index/LshIndex.php' =>
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Index;\n\nuse Phpdup\\Fingerprint\\MinHashSignature;\n\nfinal class LshIndex\n{\n    public function __construct(private readonly MinHashSignature \$sig)\n    {\n    }\n}\n",
        'src/Index/BloomCandidateIndex.php' =>
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Index;\n\nfinal class BloomCandidateIndex\n{\n}\n",
        'src/Index/ExternalSort.php' =>
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Index;\n\nfinal class ExternalSort\n{\n}\n",
        'src/Testing/FuzzCorpusGenerator.php' =>
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Testing;\n\nfinal class FuzzCorpusGenerator\n{\n}\n",
    ];

    public function testZeroConsumerTierIsExcludedFromTheArtifactFileList(): void
    {
        // The exclusion PIN on the artifact file list, post-once-S107: with
        // every old-tier file present on disk at its real path, the built
        // artifact must carry the residual two entries dropped (the
        // still-zero-consumer ExternalSort + FuzzCorpusGenerator) and the
        // three lifted LSH-tier entries SHIPPED (once-S163 wired the flag
        // in code; the lift makes the artifact match the checkout).
        $root = $this->makeMiniCheckout();
        $this->plantTierFiles($root);
        $out = $root . '/phpdup-mini.phar';

        [$code, $stdout, $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(0, $code, "census-clean tier build must stay green — stderr was:\n{$stderr}");
        $this->assertStringContainsString('2 tier files excluded', $stdout, 'the summary must disclose the exclusion count');

        $phar = new \Phar($out);
        $this->builtPhars[] = $out;
        $listing = $this->collectListing($phar, $out);

        $this->assertSame([
            'LICENSE',
            'bin/phpdup',
            'dist-info.json',
            'phpdup-stub.php',
            'profiles/mini.json',
            'src/Example.php',
            'src/Fingerprint/MinHashSignature.php',
            'src/Index/BloomCandidateIndex.php',
            'src/Index/LshIndex.php',
            'src/Util/Version.php',
            'vendor/autoload.php',
        ], $listing, 'the residual excluded entries must vanish while the lifted LSH tier rides the artifact and nothing else is displaced');
    }

    public function testWiredTierRefusesTheBuildInsteadOfShippingAnInertFlag(): void
    {
        // Defect-shape pin for the OWNER_GATES #2 posture (re-aimed at the
        // residual roster by once-S107 — the doctrine is unchanged, only
        // its live subject): once a src file references a STILL-EXCLUDED
        // entry in CODE, the exclusion is stale and the builder must die
        // loudly — shipping the artifact anyway would leave the wired
        // consumer finding its class missing at phar:// time. LshIndex is
        // no longer a valid subject for this arm (once-S163 wired it and
        // once-S107 lifted it into the artifact); ExternalSort is the
        // excluded entry with the real class shape.
        $root = $this->makeMiniCheckout();
        $this->plantTierFiles($root);
        $this->writeOrDie(
            $root . '/src/Wired.php',
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup;\n\nuse Phpdup\\Index\\ExternalSort;\n\nfinal class Wired\n{\n    public function __construct(private readonly ExternalSort \$sort)\n    {\n    }\n}\n",
        );
        $out = $root . '/phpdup-mini.phar';

        [$code, , $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(1, $code, 'an excluded entry with a code consumer must refuse exclusion — silent inert flags are the once-115 disease');
        $this->assertStringContainsString('src/Wired.php', $stderr, 'the refusal names the consuming file and line');
        $this->assertStringContainsString('ExternalSort', $stderr);
        $this->assertStringContainsString('PHAR_EXCLUDED_SRC', $stderr, 'the refusal must state the lift-the-exclusion remedy');
    }

    public function testCommentMentionsOfTheTierNeverTripTheCensus(): void
    {
        // The census discriminates code from prose: WritesReportFile.php:13
        // docblocks about FuzzCorpusGenerator in the real tree; a prose
        // mention in the mini tree must NOT refuse the build (the
        // exclusion leg cannot hold documentation hostage).
        $root = $this->makeMiniCheckout();
        $this->plantTierFiles($root);
        $this->writeOrDie(
            $root . '/src/Prose.php',
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup;\n\n/**\n * A venue (FuzzCorpusGenerator, LshIndex) mentioned in prose only.\n */\nfinal class Prose\n{\n    // the LshIndex note is still prose\n}\n",
        );
        $out = $root . '/phpdup-mini.phar';

        [$code, , $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(0, $code, "comment-only mentions must not refuse the build — stderr was:\n{$stderr}");
    }

    public function testShippedTreeCarriesNoCodeConsumerOfTheExcludedTier(): void
    {
        // Today's fact, kept enforced (once-S48): the five PHAR_EXCLUDED_SRC
        // paths exist in the real checkout and the shipped builder's own
        // census finds zero code-level consumers for them across src/. The
        // lib seam binds the real excludedTierConsumerScan() at the real
        // repo root (__DIR__-pinned builder, same as its 6b walk) without
        // building anything.
        $repoRoot = \dirname(__DIR__, 3);
        $builder  = $repoRoot . '/build-phar.php';
        $this->assertFileExists($builder, 'the census source is the shipped builder itself');
        if (!\defined('PHPDUP_BUILD_PHAR_LIB')) {
            \define('PHPDUP_BUILD_PHAR_LIB', true);
        }
        // The builder is a shebang-prefixed script: the seam return aborts
        // it before any build, but the raw shebang line still echoes on
        // include — swallow it so the suite gains no stray output.
        \ob_start();
        require_once $builder;
        \ob_end_clean();
        $this->assertTrue(\defined('PHAR_EXCLUDED_SRC'), 'the seam must leave the exclusion manifest bound');

        foreach (PHAR_EXCLUDED_SRC as $rel) {
            $this->assertFileExists($repoRoot . '/' . $rel, "stale exclusion manifest: {$rel} is gone — retire its PHAR_EXCLUDED_SRC row in the same step");
        }
        $this->assertSame([], excludedTierConsumerScan(), 'the grep-proven zero-consumer premise behind the exclusion must stay machine-checked');
    }

    // ------------------------------------------------------------------
    // once-S107 (php-dup-finder-once-229): the FULL-CHECKOUT artifact smoke
    // ------------------------------------------------------------------

    public function testFullCheckoutBuildCarriesTheCompleteShippedSurface(): void
    {
        // The leg once-229 declared impossible as a unit gate: with the
        // builder's streaming single-sign assembly landed, the REAL
        // builder runs over the REAL checkout in seconds-to-a-minute, so
        // the shipped-surface invariants are finally pinned against a
        // genuine full artifact instead of only truncated mini-builds.
        // Vendor contents legitimately vary with the local composer shape
        // (--no-dev vs dev), so this asserts the INVARIANT surface —
        // license, stub legs, tier roster, version identity — never the
        // vendor inventory.
        $repoRoot = \dirname(__DIR__, 3);
        if (!is_file($repoRoot . '/vendor/autoload.php')) {
            self::markTestSkipped('full-build smoke needs an installed vendor tree');
        }
        $scratch = sys_get_temp_dir() . '/phpdup-s107-full-' . bin2hex(random_bytes(6));
        if (!mkdir($scratch, 0o777, true) && !is_dir($scratch)) {
            $this->fail('cannot create scratch dir ' . $scratch);
        }
        $this->scratchDirs[] = $scratch;
        $out = $scratch . '/phpdup-full.phar';

        [$code, $stdout, $stderr] = $this->runBuilder($repoRoot, $out);
        $this->assertSame(0, $code, "the shipped builder refused the real checkout — stderr was:\n{$stderr}");
        $this->assertStringContainsString('license: 1 file embedded', $stdout);
        $this->assertStringContainsString('2 tier files excluded', $stdout, 'the residual roster (ExternalSort + FuzzCorpusGenerator) is what the real build must report');

        $phar = new \Phar($out);
        $this->builtPhars[] = $out;
        $listing = $this->collectListing($phar, $out);

        // f209/once-209 LICENSE leg on the real artifact, byte-exact.
        $this->assertContains('LICENSE', $listing, 'the full build must carry the root LICENSE (PKG-07 leg, re-verified post-once-S107)');
        $this->assertStringEqualsFile(
            $repoRoot . '/LICENSE',
            (string) file_get_contents('phar://' . $out . '/LICENSE'),
            'the embedded LICENSE must be the checkout root license byte-for-byte',
        );

        // f30-era stub registration + the once-S10 verb-gate, on the real
        // artifact (prior smokes could only ever see truncated builds).
        $this->assertContains('phpdup-stub.php', $listing, 'the inner stub entry must ride the full artifact');
        $innerStub = (string) file_get_contents('phar://' . $out . '/phpdup-stub.php');
        foreach (['AuditCommand', 'CompletionCommand', 'InitCommand', 'ServeCommand', 'UpdateCommand'] as $command) {
            $this->assertStringContainsString('new ' . $command . '()', $innerStub, "the full-build stub must register {$command} exactly as bin/phpdup does (once-S10 parity)");
        }
        $this->assertStringContainsString('Command::applyLaunchGuard(', $innerStub, 'the once-S10 launch guard rides the stub — the streaming rewrite must never drop the verb-gate leg');
        $kernelStub = $phar->getStub();
        $this->assertStringStartsWith("#!/usr/bin/env php\n<?php", $kernelStub, 'f30-era shebang law (once-035) on the full artifact');
        $this->assertStringContainsString('phpdup-stub.php', $kernelStub);

        // Version identity (once-S30): stub, dist-info and metadata all
        // agree with the single-sourced Version::STRING.
        $versionSrc = (string) file_get_contents($repoRoot . '/src/Util/Version.php');
        $this->assertSame(1, preg_match('/const\s+STRING\s*=\s*"([^"]+)"/', $versionSrc, $m));
        $this->assertStringContainsString("PHPDUP_PHAR_VERSION = '" . $m[1] . "'", $innerStub);
        $this->assertStringNotContainsString('{{', $innerStub);
        $distInfo = json_decode((string) file_get_contents('phar://' . $out . '/dist-info.json'), true);
        $this->assertSame($m[1], $distInfo['version'] ?? null);
        $this->assertSame('unknown', $distInfo['commit'] ?? null, '--no-git stamps ride dist-info');

        // once-S107 lift, pinned on the real build: the once-S163-wired LSH
        // tier SHIPS (the flag works inside the artifact), while the two
        // residual excluded entries do not.
        foreach (['src/Index/LshIndex.php', 'src/Index/BloomCandidateIndex.php', 'src/Fingerprint/MinHashSignature.php'] as $shipped) {
            $this->assertContains($shipped, $listing, "the lifted tier entry {$shipped} must ship now that once-S163 wired it");
        }
        foreach (PHAR_EXCLUDED_SRC as $excluded) {
            $this->assertNotContains($excluded, $listing, "the residual excluded entry {$excluded} must stay out of the artifact");
        }

        // The phar:// runtime actually resolves inside the artifact: boot
        // the kernel with --version (read-only exec, no -d needed) and pin
        // the identity line.
        $version = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($out) . ' --version 2>/dev/null'));
        $this->assertSame('phpdup ' . $m[1], $version, 'the full artifact must boot and answer --version');
    }

    // ------------------------------------------------------------------
    // once-S189 C1 (php-dup-finder-once-184 family): the shipped DEFAULT
    // posture under the phar — relative scan root, relative cache_dir,
    // relative -c — must RUN, not just boot.
    // ------------------------------------------------------------------

    /**
     * A run that FINDS CLUSTERS under the shipped default configuration is
     * exactly what the phar used to break on: a relative cache_dir of
     * `.phpdup-cache` hits the phar-wrapper stat asymmetry (is_dir false /
     * mkdir EEXIST) on the non-empty-payload clusters.list write leg, and a
     * relative `-c phpdup.json` reads as "Config file not found" even with
     * the file in the real cwd. Both are invisible to every prior CI leg
     * because each pinned an ABSOLUTE cache_dir and/or passed --no-cache,
     * and the extracted-code path is not the shipped execution path. This
     * cell builds the real artifact and drives it with a planted duplicate
     * from a FRESH temp cwd, asserting rc=0 + the cache write landed — the
     * cure is {@see \Phpdup\Util\UserPath} absolutization at materialization.
     */
    public function testFullCheckoutArtifactRunsDefaultRelativePostureFromFreshCwd(): void
    {
        $repoRoot = \dirname(__DIR__, 3);
        if (!is_file($repoRoot . '/vendor/autoload.php')) {
            self::markTestSkipped('full-build posture smoke needs an installed vendor tree');
        }

        // Build once, drive two postures from it.
        $buildScratch = sys_get_temp_dir() . '/phpdup-s189-build-' . bin2hex(random_bytes(6));
        if (!mkdir($buildScratch, 0o777, true) && !is_dir($buildScratch)) {
            $this->fail('cannot create build scratch dir ' . $buildScratch);
        }
        $this->scratchDirs[] = $buildScratch;
        $phar = $buildScratch . '/phpdup-posture.phar';

        [$buildCode, , $buildErr] = $this->runBuilder($repoRoot, $phar);
        $this->assertSame(0, $buildCode, "the shipped builder refused the real checkout — stderr was:\n{$buildErr}");

        // Cell 1: DEFAULT relative cache_dir (no -c, no --no-cache, no cache
        // override). Fresh cwd OUTSIDE the repo holds only a planted clone
        // family; a relative scan root makes the run exercise the wrapper
        // stat on `.phpdup-cache/clusters.list`.
        $cwdA = sys_get_temp_dir() . '/phpdup-s189-cwda-' . bin2hex(random_bytes(6));
        $this->makeFreshCwdWithDups($cwdA);
        [$codeA, $outA, $errA] = $this->runArtifact($phar, $cwdA, ['analyze', 'corpus']);
        $this->assertSame(0, $codeA, "default-posture analyze with clusters>0 must exit 0 under the phar — stdout:\n{$outA}\nstderr:\n{$errA}");
        $this->assertStringNotContainsString('mkdir(): File exists', $errA . $outA, 'the phar cache-write stat asymmetry must not resurface');
        $this->assertFileExists($cwdA . '/.phpdup-cache/clusters.list', 'the clusters.list write leg must land in the relative cache dir of the real cwd');
        $this->assertNotSame('', (string) file_get_contents($cwdA . '/.phpdup-cache/clusters.list'), 'a cluster-bearing run must actually record ids (the non-empty payload gate)');

        // Cell 2: relative `-c phpdup.json` from a fresh cwd — the file is
        // PRESENT in cwd; a bare-relative miss under phar once returned the
        // exit-2 "Config file not found" refusal. The config is a no-op body
        // so the run posture matches Cell 1; only the -c stat path is new.
        $cwdB = sys_get_temp_dir() . '/phpdup-s189-cwdb-' . bin2hex(random_bytes(6));
        $this->makeFreshCwdWithDups($cwdB);
        $this->writeOrDie($cwdB . '/phpdup.json', "{\"min_block_size\":12}\n");
        [$codeB, $outB, $errB] = $this->runArtifact($phar, $cwdB, ['analyze', 'corpus', '-c', 'phpdup.json']);
        $this->assertSame(0, $codeB, "relative -c must load under the phar — stdout:\n{$outB}\nstderr:\n{$errB}");
        $this->assertStringNotContainsString('Config file not found', $outB . $errB, 'the relative -c stat miss under phar must not read as not-found');
        $this->assertFileExists($cwdB . '/.phpdup-cache/clusters.list', 'the -c run reaches the same cache write leg end to end');
    }

    /**
     * A fresh cwd OUTSIDE the repo containing `corpus/` with a duplicate
     * family that clears the default detection thresholds (so the run has a
     * non-empty payload and drives the clusters.list write — the exact leg
     * that broke). Kept tiny and hermetic.
     */
    private function makeFreshCwdWithDups(string $dir): void
    {
        if (!mkdir($dir . '/corpus', 0o777, true) && !is_dir($dir . '/corpus')) {
            $this->fail('cannot create fresh cwd scratch ' . $dir);
        }
        $this->scratchDirs[] = $dir;

        // Two same-shape functions cleared of the default min_block_size
        // floor (12 statements) so the run has a NON-EMPTY payload — the
        // clusters.list write only happens on cluster-bearing runs (the
        // zero-dup content-skip is exactly what hid C1 from every prior
        // phar smoke).
        $body = "    \$out = [];\n    \$seen = [];\n    foreach (\$rows as \$row) {\n        \$id = (int) \$row['id'];\n        \$label = trim((string) \$row['label']);\n        \$note = (string) (\$row['note'] ?? '');\n        if (\$id <= 0 || \$label === '') {\n            continue;\n        }\n        if (isset(\$seen[\$id])) {\n            \$note .= ' (dup)';\n        }\n        \$seen[\$id] = true;\n        \$out[\$id] = strtoupper(\$label) . '|' . \$note;\n    }\n    ksort(\$out);\n    \$count = count(\$out);\n    if (\$count > 100) {\n        \$out = array_slice(\$out, 0, 100, true);\n    }\n    return \$out;\n";
        $fn = "<?php\ndeclare(strict_types=1);\n\nfunction s189_dup_%d(array \$rows): array\n{\n" . $body . "}\n";
        $this->writeOrDie($dir . '/corpus/a.php', sprintf($fn, 1));
        $this->writeOrDie($dir . '/corpus/b.php', sprintf($fn, 2));
    }

    /**
     * Drive the built artifact as a child process with the real cwd set to
     * $cwd, arguments passed through verbatim. phar READING needs no ini
     * override; only writing does, so this runs under plain PHP_BINARY —
     * matching how a cold terminal invokes the downloaded phar.
     *
     * @param list<string> $args
     *
     * @return array{0:int,1:string,2:string} [exit code, stdout, stderr]
     */
    private function runArtifact(string $phar, string $cwd, array $args): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            array_merge([PHP_BINARY, $phar], $args),
            $descriptors,
            $pipes,
            $cwd,
        );
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, $stdout, $stderr];
    }

    /**
     * @param array<string,string> $sources checkout-relative path => body
     */
    private function plantFiles(string $root, array $sources): void
    {
        foreach ($sources as $rel => $body) {
            $dir = $root . '/' . \dirname($rel);
            if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
                $this->fail('cannot create scratch dir ' . $dir);
            }
            $this->writeOrDie($root . '/' . $rel, $body);
        }
    }

    private function plantTierFiles(string $root): void
    {
        $this->plantFiles($root, self::TIER_SOURCES);
    }

    /** @return list<string> sorted artifact entry paths, XP-09 folded */
    private function collectListing(\Phar $phar, string $out): array
    {
        $listing = [];
        $iterator = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::LEAVES_ONLY);
        $prefix = 'phar://' . $out . '/';
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $relative = str_starts_with($entry->getPathname(), $prefix)
                ? substr($entry->getPathname(), strlen($prefix))
                : $entry->getPathname();
            $listing[] = str_replace(\DIRECTORY_SEPARATOR, '/', $relative);
        }
        sort($listing);
        return $listing;
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * Materialise a minimal checkout that satisfies every bootstrap guard
     * of build-phar.php (vendor/autoload, Version::STRING scrape, bin
     * entrypoint, profiles glob, LICENSE) so the REAL builder script runs
     * end to end over hand-fulls of bytes instead of the quadratic
     * ~thousand-package vendor walk.
     */
    private function makeMiniCheckout(): string
    {
        $root = sys_get_temp_dir() . '/phpdup-s97-' . bin2hex(random_bytes(6));
        if (!mkdir($root . '/vendor', 0o777, true) && !is_dir($root . '/vendor')) {
            $this->fail('cannot create scratch tree ' . $root);
        }
        if (!mkdir($root . '/src/Util', 0o777, true) && !is_dir($root . '/src/Util')) {
            $this->fail('cannot create scratch src tree under ' . $root);
        }
        if (!mkdir($root . '/bin', 0o777, true) && !is_dir($root . '/bin')) {
            $this->fail('cannot create scratch bin dir under ' . $root);
        }
        if (!mkdir($root . '/profiles', 0o777, true) && !is_dir($root . '/profiles')) {
            $this->fail('cannot create scratch profiles dir under ' . $root);
        }
        $this->scratchDirs[] = $root;

        $builderSrc = @file_get_contents(\dirname(__DIR__, 3) . '/build-phar.php');
        $this->assertIsString($builderSrc, 'the shipped builder is the code under test — it must be readable');
        $this->assertNotFalse(file_put_contents($root . '/build-phar.php', $builderSrc));

        $this->writeOrDie($root . '/vendor/autoload.php', "<?php\ndeclare(strict_types=1);\n// smoke autoload carrier\n");
        $this->writeOrDie(
            $root . '/src/Util/Version.php',
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup\\Util;\n\nclass Version\n{\n    public const STRING = \"" . self::MINI_VERSION . "\";\n}\n",
        );
        $this->writeOrDie($root . '/src/Example.php', "<?php\ndeclare(strict_types=1);\n\n// smoke src carrier\n");
        $this->writeOrDie($root . '/bin/phpdup', "#!/usr/bin/env php\n<?php\ndeclare(strict_types=1);\n// smoke launcher carrier\n");
        $this->writeOrDie($root . '/profiles/mini.json', "{}\n");
        $this->writeOrDie(
            $root . '/LICENSE',
            "MIT License\n\nCopyright (c) 2026 phpdup artifact smoke canary " . bin2hex(random_bytes(8)) . "\n",
        );

        return $root;
    }

    private function writeOrDie(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            $this->fail('cannot write scratch file ' . $path);
        }
    }

    /**
     * Run the copied builder the way release.yml does — the only leg that
     * needs phar.readonly=0 is the WRITE; exec legs never do.
     *
     * @return array{0:int,1:string,2:string} [exit code, stdout, stderr]
     */
    private function runBuilder(string $root, string $out): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            [PHP_BINARY, '-d', 'phar.readonly=0', $root . '/build-phar.php', '--no-git', '--out=' . $out],
            $descriptors,
            $pipes,
            $root,
        );
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, $stdout, $stderr];
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
