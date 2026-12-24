<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Item 6.1 e2e: the `--audit-md FILE` sink on real pipeline runs. The armed
 * render carries the doc's nine sections with planted corpus evidence, the
 * OFF posture is byte-silent, and the report JSON stays byte-identical with
 * and without the flag (pure file sink — zero payload growth, schema
 * untouched, the MINE-D non-widening law proven from disk).
 */
final class AuditMdSinkTest extends TestCase
{
    private string $tmp;
    private string $root;

    protected function setUp(): void
    {
        $this->tmp = (string) sys_get_temp_dir() . '/phpdup-auditmd-e2e-' . uniqid('', true);
        $this->root = $this->tmp . '/corpus';
        mkdir($this->root . '/lib1', 0o775, true);
        mkdir($this->root . '/lib2', 0o775, true);
        // One family across twin files (drives Top findings + mirrored pairs).
        $body = "<?php\nnamespace Lib;\nclass %s {\n  public function run( \$in ) {\n"
            . "    \$v = strtoupper( trim( \$in ) );\n    if ( \$v === '' ) {\n"
            . "      throw new \\RuntimeException( 'empty-input' );\n    }\n"
            . "    return strlen( \$v );\n  }\n}\n";
        file_put_contents($this->root . '/lib1/Alpha.php', sprintf($body, 'Alpha'));
        file_put_contents($this->root . '/lib2/Alpha.php', sprintf($body, 'Alpha'));
        // A fragment idiom + a shared string literal + a call chain.
        $frag = "<?php\nfunction guard_%s( \$x, \$y ) {\n  \$z = \$x + \$y;\n"
            . "  if ( \$z > 9 ) { log_it( 'overload', \$z ); return max( \$z, 1 ); }\n"
            . "  return \$z;\n}\n";
        file_put_contents($this->root . '/lib1/guard.php', sprintf($frag, 'a'));
        file_put_contents($this->root . '/lib2/guard.php', sprintf($frag, 'b'));
    }

    protected function tearDown(): void
    {
        self::rrmdir($this->tmp);
    }

    /**
     * House post-order teardown (ApplyEndToEndTest idiom, 6+ siblings). The
     * previous stack-walk rmdir'd at push time and again at pop-end, so the
     * depth-3 corpus skeleton always leaked (r1 m-1: 19 residue dirs).
     */
    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::rrmdir($path);
            } else {
                @chmod($path, 0o644);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testTearDownIdiomLeavesZeroResidueOnPartialTrees(): void
    {
        // m-1 leak pin: an early failure mid-run leaves arbitrary partial
        // trees (dirs at every depth, files, an announced sink artifact);
        // the house rrmdir must drain it ALL, root included.
        mkdir($this->tmp . '/deep/deeper/deepest', 0o775, true);
        file_put_contents($this->tmp . '/deep/deeper/partial.md', '# half-written');
        file_put_contents($this->tmp . '/corpus/lib1/loose.php', '<?php' . "\n" . 'function q($x){return 1;}' . "\n");
        mkdir($this->tmp . '/empty-branch', 0o775, true);
        $victim = $this->tmp;
        self::rrmdir($victim);
        $this->assertDirectoryDoesNotExist($victim, 'post-order teardown drains files, nested dirs and the root itself');
        mkdir($this->tmp, 0o775, true); // re-arm; later tests keep their own fresh tmp
    }

    public function testOffPostureWritesNothingAndJsonIsByteIdentical(): void
    {
        $plain = $this->tmp . '/plain.json';
        [$rc, $out] = $this->phpdup(['analyze', $this->root, '--json', $plain, '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental']);
        $this->assertSame(0, $rc, $out);
        $this->assertStringNotContainsString('audit markdown', $out, 'the announce line rides only when the sink is armed');
        $this->assertFileDoesNotExist($this->tmp . '/audit.md', 'OFF means zero writes byte-proven (no file at all)');

        $armed = $this->tmp . '/armed.json';
        $mdPath = $this->tmp . '/audit.md';
        [$rc2, $out2] = $this->phpdup([
            'analyze', $this->root, '--json', $armed, '--audit-md', $mdPath,
            '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental',
        ]);
        $this->assertSame(0, $rc2, $out2);
        $this->assertStringContainsString('audit markdown → ' . $mdPath, $out2);
        $this->assertStringEqualsFile($plain, (string) file_get_contents($armed),
            'the JSON report is byte-identical with and without the sink (zero payload growth)');
        $this->assertFileExists($mdPath);

        $md = (string) file_get_contents($mdPath);
        foreach ([
            '## Scope and method', '## Summary', '## Top findings',
            '## Mirrored directories and files', '## Skeleton families',
            '## Fragments and idioms with adoption counts', '## Literal census',
            '## Divergence register', '## Accepted divergences',
        ] as $heading) {
            $this->assertStringContainsString($heading . "\n", $md, 'doc-letter heading missing: ' . $heading);
        }
        $this->assertStringContainsString('Alpha.php', $md, 'planted twin files are cited in the render');
        $this->assertMatchesRegularExpression('/\| 1 \| F[0-9a-f]/', $md, 'top-N table row keyed by the durable finding id');
        $this->assertStringContainsString('- **Locations**:', $md);
        $this->assertStringContainsString('- **Evidence**:', $md);
        $this->assertStringContainsString('- **Proposal**:', $md);
        $this->assertStringContainsString('- **Risk / divergence**:', $md);
        // Unarmed producer sections must say Pending honestly, never fabricate.
        $this->assertStringContainsString('Pending — corpus rollups unarmed', $md);
        $this->assertStringContainsString('Pending — history sidecar unarmed', $md);
        // E-37: internal plan citations and lazy paren plurals never reach the
        // shipped human artifact through the real pipeline either.
        foreach (['(2.2)', '(3.1)', '(3.2)', '(3.3)', '(3.5)', '(4.1)', '(5.1)', '(5.2)',
            '(6.4)', '(item 8.2)', 'improve_logic', '§', '(s)'] as $banned) {
            $this->assertStringNotContainsString($banned, $md,
                'internal plan provenance / lazy plural reached the shipped digest: ' . $banned);
        }
        // O-21 honesty belt through the real pipeline: the skeleton section
        // never sits orphaned under its heading — whatever the corpus shape,
        // the heading is followed by family rows, the honest "none" footer,
        // or (once families cross the detail cap) the truncation disclosure.
        $this->assertNotSame('', $this->sectionBody($md, '## Skeleton families'),
            'an orphaned "## Skeleton families" heading means a boundary family was silently dropped');
    }

    /**
     * Body text between a `## ` heading and the next section heading
     * (trimmed); empty means the heading sat there alone. Slice AFTER the
     * heading line's own newline (the `\n+` lead) — an orphaned render joins
     * sections on a single \n, so eating one newline here would hand back
     * the whole document remainder and the belt could never fire (r1 MAJOR).
     */
    private function sectionBody(string $md, string $heading): string
    {
        $hit = preg_match('/^' . preg_quote($heading, '/') . '\n+(.*?)(?=^## |\z)/ms', $md, $m);
        $this->assertSame(1, $hit, 'section heading missing from the render: ' . $heading);

        return trim((string) ($m[1] ?? ''));
    }

    public function testSkeletonFamilyBeyondTheDetailCapIsDisclosedEndToEnd(): void
    {
        // O-21 r1-MAJOR fix: a corpus that actually reaches the boundary.
        // 25 twin-pad function clusters form a strictly descending impact
        // ladder (ranks 0..24, no ties by construction) and the class-kind
        // family lands at rank 25 — exactly the TOP_DETAIL edge. The old
        // ordering orphaned the heading here; the repaired belt reddens on
        // that render (mutation-proven), this one must carry the disclosure.
        $root = $this->tmp . '/wide';
        mkdir($root . '/lib1', 0o775, true);
        mkdir($root . '/lib2', 0o775, true);
        for ($i = 1; $i <= 25; $i++) {
            $body = "function pad$i(\$x) {\n";
            for ($k = 0; $k < $i + 3; $k++) {
                $body .= "  \$y$k = strlen(\$x);\n";
            }
            $body .= "  return \$y0;\n}\n";
            $php = "<?php\nnamespace P$i;\n" . $body;
            file_put_contents($root . '/lib1/pad' . $i . '.php', $php);
            file_put_contents($root . '/lib2/pad' . $i . '.php', $php);
        }
        $class = "<?php\nnamespace K;\nclass Shape {\n  public function go(\$in) {\n"
            . "    \$o = trim(\$in);\n    return \$o;\n  }\n}\n";
        file_put_contents($root . '/lib1/K.php', $class);
        file_put_contents($root . '/lib2/K.php', $class);
        $config = $this->tmp . '/wide.json';
        file_put_contents($config, (string) json_encode([
            'kinds' => ['function', 'class'],
            'min_block_size' => 2,
            'min_cluster_impact' => 0,
        ]));

        $mdPath = $this->tmp . '/wide.md';
        [$rc, $out] = $this->phpdup([
            'analyze', $root, '--config', $config, '--audit-md', $mdPath,
            '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental',
        ]);
        $this->assertSame(0, $rc, $out);
        $md = (string) file_get_contents($mdPath);

        $this->assertMatchesRegularExpression(
            '/_Skeleton families truncated at cluster rank 25; \d+ further famil(?:y|ies) cluster/',
            $md,
            'the beyond-cap family must surface through the truncation disclosure end-to-end'
        );
        $this->assertNotSame('', $this->sectionBody($md, '## Skeleton families'),
            'boundary heading must never render alone between section headings');
    }

    public function testArmedConfigSectionsLightUpMonotonically(): void
    {
        $config = $this->tmp . '/phpdup.json';
        file_put_contents($config, (string) json_encode([
            'kinds' => ['method', 'function', 'fragment'],
            'min_block_size' => 2,
            'min_cluster_impact' => 0,
            'idiom_mining' => true,
            'helper_adoption' => true,
            'call_sequence' => true,
            'literal_census' => true,
            'corpus_rollups' => true,
            'themes' => true,
            'drift_flags' => ['predicates' => ['guard-drift']],
            'cache_dir' => $this->tmp . '/cache',
        ]));
        $mdPath = $this->tmp . '/armed.md';
        [$rc, $out] = $this->phpdup([
            'analyze', $this->root, '--config', $config, '--audit-md', $mdPath,
            '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental',
        ]);
        $this->assertSame(0, $rc, $out);
        $this->assertFileExists($mdPath);
        $md = (string) file_get_contents($mdPath);

        $this->assertStringContainsString('fragment-tier clusters:', $md, 'the fragment kind mined');
        $this->assertStringNotContainsString('Pending — idiom mining unarmed', $md);
        $this->assertStringNotContainsString('Pending — literal census unarmed', $md);
        $this->assertStringNotContainsString('Pending — corpus rollups unarmed', $md,
            'armed rollups must produce real tables on the twin-directory corpus');
        $this->assertMatchesRegularExpression('/lib1\/Alpha\.php ↔ lib2\/Alpha\.php/', $md,
            'the planted twin pair surfaces in the mirrored-files table');
        $this->assertStringContainsString('overload', $md, 'the shared literal surfaces in the census');
        $this->assertStringContainsString('log\_it → max', $md,
            'the call protocol chain surfaces; the venue now escapes the identifier underscore byte (the CommonMark render is unchanged)');
        $this->assertStringContainsString('themes:', $md);
        foreach (['(2.2)', '(3.1)', '(3.2)', '(3.3)', '(3.5)', '(4.1)', '(4.2)', '(5.1)', '(6.4)', '§'] as $banned) {
            $this->assertStringNotContainsString($banned, $md,
                'a plan citation reached the armed end-to-end digest: ' . $banned);
        }
        // Method bodies planted identical in both twins — exact-tier entry.
        $this->assertStringContainsString('exact-tier clone', $md);
    }

    public function testPlantedEmphasisIdentifierRendersInertEndToEnd(): void
    {
        // E-37 leg 3 through the real pipeline: `class __x__` is a valid PHP
        // identifier — exactly the scanned name that used to open strong
        // emphasis (or strikethrough for ~bytes) in the shipped digest.
        $root = $this->tmp . '/emphasis';
        mkdir($root . '/lib1', 0o775, true);
        mkdir($root . '/lib2', 0o775, true);
        $php = "<?php\nnamespace E;\nclass __x__ {\n  public function go(\$in) {\n"
            . "    \$o = trim(\$in);\n    return \$o;\n  }\n}\n";
        file_put_contents($root . '/lib1/U.php', $php);
        file_put_contents($root . '/lib2/U.php', $php);
        $config = $this->tmp . '/emphasis.json';
        file_put_contents($config, (string) json_encode([
            'kinds' => ['function', 'class', 'method'],
            'min_block_size' => 2,
            'min_cluster_impact' => 0,
        ]));
        $mdPath = $this->tmp . '/emphasis.md';
        [$rc, $out] = $this->phpdup([
            'analyze', $root, '--config', $config, '--audit-md', $mdPath,
            '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental',
        ]);
        $this->assertSame(0, $rc, $out);
        $md = (string) file_get_contents($mdPath);
        $this->assertStringContainsString('\_\_x\_\_', $md, 'the scanned identifier renders escaped (inert)');

        // Outside a code fence (fence interiors stay literal by law — a code
        // block carries no markup), no bare emphasis pair may survive.
        $outside = '';
        $inFence = false;
        foreach (explode("\n", $md) as $line) {
            if (preg_match('/^\s*```/', $line) === 1) {
                $inFence = !$inFence;
                continue;
            }
            if (!$inFence) {
                $outside .= $line . "\n";
            }
        }
        $this->assertStringNotContainsString('__x__', $outside,
            'a bare __pair outside a fence would reformat the digest');
    }

    public function testDeterministicRenderAcrossRuns(): void
    {
        $a = $this->tmp . '/a.md';
        $b = $this->tmp . '/b.md';
        [$rc1, $out1] = $this->phpdup(['analyze', $this->root, '--audit-md', $a, '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental']);
        [$rc2, $out2] = $this->phpdup(['analyze', $this->root, '--audit-md', $b, '--min-impact', '0', '--workers', '1', '--no-cache', '--no-incremental']);
        $this->assertSame(0, $rc1, $out1);
        $this->assertSame(0, $rc2, $out2);
        // The scan window is Report-carried wall clock (legitimately
        // per-run); every other byte must be identical — strip that one line
        // before comparing.
        $strip = static fn (string $s): string => preg_replace('/^- scan window: .*$/m', '', $s) ?? $s;
        $this->assertSame(
            $strip((string) file_get_contents($a)),
            $strip((string) file_get_contents($b)),
            'two runs over an identical corpus render byte-identical markdown (no clock in the render path, no LLM)'
        );
    }

    /**
     * @param list<string> $args
     * @return array{0:int,1:string}
     */
    private function phpdup(array $args): array
    {
        $repo = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/bin/phpdup');
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }
        $lines = [];
        $rc = 0;
        exec($cmd . ' 2>&1', $lines, $rc);

        return [$rc, implode("\n", $lines)];
    }
}
