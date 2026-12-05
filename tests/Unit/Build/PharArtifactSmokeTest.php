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
 * Why a mini-checkout build in a subprocess instead of inspecting the real
 * artifact: build-phar.php is pinned to its own __DIR__ (the checkout
 * root), and until once-S107 lands its O(n) assembly the per-entry
 * re-sign makes a full-tree build quadratic — far too slow for a unit
 * gate. And phar WRITING needs phar.readonly=0, which is NOT ini_set-able
 * (changeable would have to be PHP_INI_ALL; it is not, verified on the
 * host), so the write leg runs under `php -d phar.readonly=0` while this
 * process only ever OPENS archives for reading (always permitted).
 *
 * The harness copies the shipped builder itself into a scratch mini-tree,
 * so the assertions run against the real build code end to end. The
 * once-S30/once-S31 stub laws (shebang, version splicing, stamps kept out
 * of stub bytes) are pinned in the same listing so once-S107's
 * "re-verify f30's stub registration and f209's LICENSE leg post-change"
 * acceptance starts from a green baseline.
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
     * Stand-ins for the excluded tier at the REAL manifest paths, so the
     * exclusion leg of the shipped builder runs against exactly the
     * checkout-relative paths PHAR_EXCLUDED_SRC lists. The LshIndex body
     * mirrors the tier-internal import the planter census tolerates
     * (LshIndex.php:7 pulls in MinHashSignature — inside the excluded set
     * that is the tier referencing itself, never a consumer).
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
        // The exclusion PIN on the artifact file list: with every tier file
        // present on disk at its real path, the built artifact must carry
        // exactly the baseline surface — the five tier paths dropped,
        // nothing else displaced.
        $root = $this->makeMiniCheckout();
        $this->plantTierFiles($root);
        $out = $root . '/phpdup-mini.phar';

        [$code, $stdout, $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(0, $code, "census-clean tier build must stay green — stderr was:\n{$stderr}");
        $this->assertStringContainsString('5 tier files excluded', $stdout, 'the summary must disclose the exclusion count');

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
            'src/Util/Version.php',
            'vendor/autoload.php',
        ], $listing, 'the excluded tier must vanish from the artifact while every other entry rides unchanged');
    }

    public function testWiredTierRefusesTheBuildInsteadOfShippingAnInertFlag(): void
    {
        // Defect-shape pin for the OWNER_GATES #2 posture: once a src file
        // references the tier in CODE (the once-S163 --lsh-tier wiring
        // shape), the exclusion is stale and the builder must die loudly —
        // shipping the artifact anyway would leave the wired flag finding
        // its classes missing at phar:// time.
        $root = $this->makeMiniCheckout();
        $this->plantTierFiles($root);
        $this->writeOrDie(
            $root . '/src/Wired.php',
            "<?php\ndeclare(strict_types=1);\n\nnamespace Phpdup;\n\nuse Phpdup\\Index\\LshIndex;\n\nfinal class Wired\n{\n    public function __construct(private readonly LshIndex \$index)\n    {\n    }\n}\n",
        );
        $out = $root . '/phpdup-mini.phar';

        [$code, , $stderr] = $this->runBuilder($root, $out);
        $this->assertSame(1, $code, 'a tier with a code consumer must refuse exclusion — silent inert flags are the once-115 disease');
        $this->assertStringContainsString('src/Wired.php', $stderr, 'the refusal names the consuming file and line');
        $this->assertStringContainsString('LshIndex', $stderr);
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
