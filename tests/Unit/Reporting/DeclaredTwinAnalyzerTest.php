<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use PhpParser\Node\Stmt\Nop;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Reporting\DeclaredTwinAnalyzer;
use Phpdup\Reporting\SourceTextStore;
use Phpdup\Util\LineRange;

/**
 * Item 4.3 — declared-twin checker. Fixture corpus is REAL parseable
 * files (the header-comment trap only bites when comments are read off
 * whole-file statements) paired with a synthetic BlockIndex carrying
 * the retained bags the measurement runs on.
 */
final class DeclaredTwinAnalyzerTest extends TestCase
{
    private string $tmp;

    /** 10 shared grams + one unique each => Jaccard 10/12 ≈ 0.833 ≥ .8 */
    private const NEAR_A = ['g1','g2','g3','g4','g5','g6','g7','g8','g9','g10','ua1'];
    private const NEAR_B = ['g1','g2','g3','g4','g5','g6','g7','g8','g9','g10','ub1'];
    /** disjoint-ish: Jaccard 2/20 = 0.1 < .8 */
    private const FAR = ['d1','d2','d3','d4','d5','d6','d7','d8','d9','d10'];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-decltwin-' . uniqid();
        mkdir($this->tmp, 0o775, true);

        $nearBody = "<?php\n%s\nfunction %s(array \$rows): float\n{\n    \$sum = 0.0;\n    foreach (\$rows as \$row) {\n        \$sum += \$row['amount'] * \$row['rate'];\n    }\n    return round(\$sum, 2);\n}\n";

        file_put_contents($this->tmp . '/alpha.php', sprintf($nearBody, "/**\n * Mirror of beta.php - a true twin.\n */", 'report_alpha'));
        file_put_contents($this->tmp . '/beta.php', "<?php\nfunction report_beta(array \$rows): float\n{\n    \$sum = 0.0;\n    foreach (\$rows as \$row) {\n        \$sum += \$row['amount'] * \$row['rate'];\n    }\n    return round(\$sum, 2);\n}\n");
        file_put_contents($this->tmp . '/gamma.php', sprintf($nearBody, "/**\n * Keep in sync with alpha.php\n */", 'report_gamma') . "\n/* d1 d2 d3 d4 d5 d6 d7 d8 d9 d10 unique */");
        file_put_contents($this->tmp . '/delta.php', sprintf($nearBody, "/**\n * Ported from ghost/nowhere.php\n */", 'report_delta'));
        file_put_contents($this->tmp . '/epsilon.php', sprintf($nearBody, "/**\n * This loosely mirrors the CSS box model semantics.\n */", 'report_epsilon'));
        file_put_contents($this->tmp . '/zeta.php', sprintf($nearBody, "/**\n * @phpdup-ignore Fabc1234567890ab vendored copy, divergence accepted\n */", 'report_zeta'));
        file_put_contents($this->tmp . '/eta.php', sprintf($nearBody, "//\n// Twin of report_beta() — a symbol-anchored claim.\n//", 'report_eta'));
        file_put_contents($this->tmp . '/theta.php', sprintf($nearBody, "/**\n * Byte-identical to beta.php\n */", 'report_theta'));
        // output-055: the same directive text twice in one comment — an
        // occurrence-aware line calc must number the two rows 3 and 4,
        // not 3 and 3.
        file_put_contents($this->tmp . '/iota.php', sprintf($nearBody, "/**\n * @phpdup-ignore Fdup1234567890ab vendored copy\n * @phpdup-ignore Fdup1234567890ab vendored copy\n */", 'report_iota'));
        // output-S34 (output-017): the harvest is token-level, so a claim
        // inside a function body is reached too — while a string LITERAL
        // wearing the same shape must never mint a row.
        file_put_contents($this->tmp . '/kappa.php', "<?php\nfunction report_kappa(array \$rows): float\n{\n    // Mirror of beta.php - a body-level claim.\n    \$note = 'Mirror of nowhere.php';\n    \$sum = 0.0;\n    foreach (\$rows as \$row) {\n        \$sum += \$row['amount'] * \$row['rate'];\n    }\n    return round(\$sum, 2);\n}\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*.php') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }

    /** @param list<string> $grams */
    private function block(string $file, string $name, array $grams, string $hash = ''): Block
    {
        $b = new Block(
            file: $this->tmp . '/' . $file,
            range: new LineRange(1, 10),
            kind: 'function',
            namespace: null,
            class: null,
            name: $name,
            ast: new Nop(),
        );
        $b->id = $file . '.b1';
        $b->structuralHash = $hash;
        $b->canonical = $b->ast;
        $b->ngramBag = array_fill_keys($grams, 1);
        return $b;
    }

    private function index(): BlockIndex
    {
        $index = new BlockIndex();
        // theta shares beta's structuralHash: the exact-twin fast path.
        $theta = $this->block('theta.php', 'report_theta', self::FAR, 'hash-beta-exact');
        $beta  = $this->block('beta.php',  'report_beta',  self::NEAR_B, 'hash-beta-exact');
        foreach ([
            $this->block('alpha.php', 'report_alpha', self::NEAR_A),
            $beta,
            $this->block('gamma.php', 'report_gamma', self::FAR),
            $this->block('delta.php', 'report_delta', self::FAR),
            $this->block('epsilon.php', 'report_epsilon', self::FAR),
            $this->block('zeta.php', 'report_zeta', self::FAR),
            $this->block('eta.php', 'report_eta', self::NEAR_A),
            $theta,
            $this->block('iota.php', 'report_iota', self::FAR),
            $this->block('kappa.php', 'report_kappa', self::NEAR_A),
        ] as $b) {
            $index->add($b);
        }
        return $index;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private function rowFor(array $rows, string $fileBasename): ?array
    {
        foreach ($rows as $row) {
            if (basename((string) $row['file']) === $fileBasename) {
                return $row;
            }
        }
        return null;
    }

    private function analyzeNoClusters(): array
    {
        return (new DeclaredTwinAnalyzer($this->index()))->analyze([]);
    }

    public function testTrueMirrorClaimHoldsAgainstMeasuredBags(): void
    {
        $rows = $this->analyzeNoClusters();
        $row = $this->rowFor($rows, 'alpha.php');

        $this->assertNotNull($row, 'the "Mirror of beta.php" header must be harvested');
        $this->assertSame('claim', $row['kind']);
        $this->assertSame('beta.php', $row['reference']);
        $this->assertStringEndsWith('/beta.php', (string) $row['target_file'], 'target resolves to the corpus file');
        $this->assertIsFloat($row['similarity']);
        $this->assertGreaterThanOrEqual(0.8, (float) $row['similarity']);
        $this->assertSame('holds', $row['verdict']);
    }

    public function testExactHashTwinReportsSimilarityOne(): void
    {
        $rows = $this->analyzeNoClusters();
        $row = $this->rowFor($rows, 'theta.php');

        $this->assertNotNull($row);
        // Num::json collapses whole values to int bytes (version-invariant
        // rendering): an exact twin reports similarity as int 1, not float 1.0.
        $this->assertSame(1, $row['similarity']);
        $this->assertSame('holds', $row['verdict'], 'structuralHash equality is the byte-identical truth');
    }

    public function testSymbolAnchoredClaimResolvesAndHolds(): void
    {
        $rows = $this->analyzeNoClusters();
        $row = $this->rowFor($rows, 'eta.php');

        $this->assertNotNull($row, 'line comments are harvested too, not only doc blocks');
        $this->assertSame('report_beta()', $row['reference']);
        $this->assertStringEndsWith('beta.php', (string) $row['target_file']);
        $this->assertSame('holds', $row['verdict']);
    }

    public function testDriftedClaimIsFlaggedFalse(): void
    {
        $rows = $this->analyzeNoClusters();
        $row = $this->rowFor($rows, 'gamma.php');

        $this->assertNotNull($row);
        $this->assertLessThan(0.8, (float) $row['similarity']);
        $this->assertSame('drifted', $row['verdict'], 'FALSE claims are the point of item 4.3');
    }

    public function testUnresolvableReferenceStaysHonest(): void
    {
        $rows = $this->analyzeNoClusters();
        $row = $this->rowFor($rows, 'delta.php');

        $this->assertNotNull($row);
        $this->assertNull($row['target_file']);
        $this->assertNull($row['similarity']);
        $this->assertSame('unresolved', $row['verdict']);
    }

    public function testKeywordWithoutReferenceDeclaresNothing(): void
    {
        foreach ($this->analyzeNoClusters() as $row) {
            $this->assertNotSame('epsilon.php', basename((string) $row['file']),
                'prose that merely contains the keyword must not mint a row (reference required)');
        }
    }

    public function testIgnoreDirectiveIsHarvestedNotApplied(): void
    {
        $rows = $this->analyzeNoClusters();
        $row = $this->rowFor($rows, 'zeta.php');

        $this->assertNotNull($row);
        $this->assertSame('directive', $row['kind']);
        $this->assertSame('Fabc1234567890ab', $row['finding_id']);
        $this->assertSame('harvested', $row['verdict'], 'application is banked for the Config/Command leg (HANDOFF)');
    }

    public function testDuplicateIgnoreDirectivesGetDistinctCorrectLines(): void
    {
        $lines = [];
        foreach ($this->analyzeNoClusters() as $row) {
            if (basename((string) $row['file']) !== 'iota.php') {
                continue;
            }
            $this->assertSame('directive', $row['kind']);
            $this->assertSame('@phpdup-ignore', $row['keyword']);
            $this->assertSame('Fdup1234567890ab', $row['finding_id']);
            $this->assertSame('harvested', $row['verdict']);
            $lines[] = $row['line'];
        }

        $this->assertCount(2, $lines, 'both identical directive lines are harvested');
        $this->assertSame([3, 4], $lines,
            'occurrence-aware calc: the first is on line 3, the copy on line 4 — '
            . 'strpos-of-first-occurrence used to number both 3 (output-055)');
    }

    public function testRowsAreSortedByFileAndLine(): void
    {
        $keys = array_map(static fn (array $r): string => $r['file'] . ':' . $r['line'], $this->analyzeNoClusters());
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys, 'the table is byte-stable across scan orders');
    }

    public function testDriftedClaimantClusterGainsWarningFinding(): void
    {
        $index = $this->index();
        $analyzer = new DeclaredTwinAnalyzer($index);

        $gamma = null;
        foreach ($index->all() as $b) {
            if (basename($b->file) === 'gamma.php') {
                $gamma = $b;
            }
        }
        $this->assertNotNull($gamma);

        $cluster = new Cluster('F01234567890abcd', [$gamma], 0.9, false);
        $rows = $analyzer->analyze([$cluster]);
        $analyzer->annotateClusters([$cluster], $rows);

        $codes = array_map(static fn ($f): string => $f->code, $cluster->architecturalFindings);
        $this->assertContains('declared-twin-drift', $codes,
            'drift must be visible where reviewers already see findings');

        // A holds-claim cluster is untouched.
        $alpha = null;
        foreach ($index->all() as $b) {
            if (basename($b->file) === 'alpha.php') {
                $alpha = $b;
            }
        }
        $this->assertNotNull($alpha);
        $quiet = new Cluster('Fffffffffffffffff', [$alpha], 0.9, false);
        $rows2 = $analyzer->analyze([$quiet]);
        $analyzer->annotateClusters([$quiet], $rows2);
        $this->assertSame([], $quiet->architecturalFindings);
    }

    public function testClusterIdLinksOnClaimRows(): void
    {
        $index = $this->index();
        $analyzer = new DeclaredTwinAnalyzer($index);
        $gamma = null;
        foreach ($index->all() as $b) {
            if (basename($b->file) === 'gamma.php') {
                $gamma = $b;
            }
        }
        $cluster = new Cluster('F01234567890abcd', [$gamma], 0.9, false);
        $rows = $analyzer->analyze([$cluster]);
        $row = $this->rowFor($rows, 'gamma.php');

        $this->assertNotNull($row);
        $this->assertSame('F01234567890abcd', $row['cluster_id']);
    }

    /**
     * output-S34 (php-dup-finder-output-017): the claim harvest reads
     * comments off the token stream, so a claim inside a function body
     * is reached — and a string literal wearing the claim shape is NOT,
     * because it is no comment. (The old statement-tree read missed the
     * former and the naive raw-text read would mint the latter.)
     */
    public function testBodyCommentClaimIsHarvestedAndStringLiteralIsNot(): void
    {
        $kappa = array_values(array_filter(
            $this->analyzeNoClusters(),
            static fn (array $row): bool => basename((string) $row['file']) === 'kappa.php',
        ));

        $this->assertCount(1, $kappa, 'the body comment mints one row; the mirrored string literal mints none');
        $row = $kappa[0];
        $this->assertSame('claim', $row['kind']);
        $this->assertSame('beta.php', $row['reference']);
        $this->assertSame(4, $row['line'], 'token start line of the body comment');
        $this->assertStringEndsWith('/beta.php', (string) $row['target_file']);
        $this->assertSame('holds', $row['verdict']);
    }

    /**
     * The --no-cache witness for php-dup-finder-output-017, pinned
     * structurally because the parse path is not merely skipped on cold
     * runs — it is gone: the analyzer carries no cache input and its
     * source contains no whole-file parse or tree-deserialize call sites
     * at all (a counting subclass could only prove one run; this pin
     * proves every run and fails loud if a tree load ever returns).
     */
    public function testAnalyzerCarriesNoTreeLoadOrCachePath(): void
    {
        $reflection = new \ReflectionClass(DeclaredTwinAnalyzer::class);
        $source = (string) file_get_contents((string) $reflection->getFileName());

        foreach (['parseFile', 'AstParser', 'AstCache', 'loadStatements'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                "the token-level harvest must never regain a whole-file tree load via '$forbidden' (output-017)");
        }

        foreach ($reflection->getConstructor()->getParameters() as $param) {
            $this->assertNotSame('cacheDir', $param->getName(),
                'no disk-cache input: a cold run is the only run (output-017)');
        }
    }

    /**
     * output-S34 (php-dup-finder-output-028): reference resolution reads
     * shared per-run maps — one index pass lives in analyze(), and the
     * resolvers themselves scan no corpus.
     */
    public function testReferenceResolutionIsMapLookupNotPerClaimScan(): void
    {
        $file = (string) (new \ReflectionClass(DeclaredTwinAnalyzer::class))->getFileName();
        $source = (string) file_get_contents($file);
        $this->assertSame(1, substr_count($source, '$this->index->all()'),
            'exactly one corpus pass per run (the fileBlocks grouping)');

        $method = new \ReflectionMethod(DeclaredTwinAnalyzer::class, 'resolveReference');
        $body = implode('', array_slice(
            (array) file($file),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
        $this->assertStringNotContainsString('$this->index->all()', $body,
            'the resolver answers from the shared maps, never by rescanning the index (output-028)');
    }

    /**
     * output-S11 acceptance 1: a zero-claim corpus produces the same
     * empty result while NEVER lexing any file — the seam counter pins
     * that token_get_all never fires on a store-confirmed no-vocabulary
     * file. The read itself still rides the store (the pre-gate needs
     * the text), pinned by readCount: one slurp per file, zero lexes.
     */
    public function testVocabularyFreeCorpusNeverReachesTheTokenizer(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup-decltwin-quiet-' . uniqid();
        mkdir($dir, 0o775, true);
        try {
            // Deliberately word-free against every CLAIM_PRE_GATE stem:
            // no copyright header ('copy'), no clone/keep/byte/twin.
            file_put_contents($dir . '/plain.php', "<?php\nfunction sum(array \$xs): int\n{\n    \$t = 0;\n    foreach (\$xs as \$x) {\n        \$t += \$x;\n    }\n    return \$t;\n}\n");
            file_put_contents($dir . '/other.php', "<?php\nfunction prod(array \$xs): int\n{\n    \$r = 1;\n    foreach (\$xs as \$x) {\n        \$r *= \$x;\n    }\n    return \$r;\n}\n");

            $index = new BlockIndex();
            foreach ([['plain.php', 'sum', self::NEAR_A], ['other.php', 'prod', self::NEAR_B]] as [$f, $n, $g]) {
                $b = new Block(
                    file: $dir . '/' . $f,
                    range: new LineRange(1, 8),
                    kind: 'function',
                    namespace: null,
                    class: null,
                    name: $n,
                    ast: new Nop(),
                );
                $b->id = $f . '.b1';
                $b->ngramBag = array_fill_keys($g, 1);
                $index->add($b);
            }

            $store = new SourceTextStore([$dir]);
            $lexBefore = DeclaredTwinAnalyzer::lexPasses();
            $rows = (new DeclaredTwinAnalyzer($index, store: $store))->analyze([]);

            $this->assertSame([], $rows, 'a word-free corpus claims nothing, before and after the gate');
            $this->assertSame(0, DeclaredTwinAnalyzer::lexPasses() - $lexBefore,
                'the pre-gate must skip token_get_all for every file (acceptance 1)');
            $this->assertSame(2, $store->readCount(),
                'the gate still rides the store read: one slurp per file, zero lexes');
        } finally {
            @unlink($dir . '/plain.php');
            @unlink($dir . '/other.php');
            @rmdir($dir);
        }
    }

    /**
     * output-S11 acceptance 1+2+3: on the claim corpus the store-wired
     * analyzer is byte-identical to the legacy one, reads each corpus
     * file exactly once through the store, and a re-run over unchanged
     * store content adds zero reads (store stamp cache) and zero lexes
     * (content-hash memo).
     */
    public function testStoreWiredRowsMatchLegacyAndRerunIsMemoized(): void
    {
        $rowsLegacy = $this->analyzeNoClusters();
        $this->assertNotEmpty($rowsLegacy, 'the claim corpus must mint rows for the comparison to bite');

        $store = new SourceTextStore([$this->tmp]);
        $analyzer = new DeclaredTwinAnalyzer($this->index(), store: $store);
        $rowsStore = $analyzer->analyze([]);

        $this->assertSame($rowsLegacy, $rowsStore,
            'twin-claim rows must be byte-identical through either read path (acceptance 1)');
        $this->assertSame(10, $store->readCount(),
            'every corpus file read exactly once through the store (acceptance 2)');

        $lexBefore = DeclaredTwinAnalyzer::lexPasses();
        $rowsAgain = $analyzer->analyze([]);

        $this->assertSame($rowsStore, $rowsAgain);
        $this->assertSame(10, $store->readCount(),
            'unchanged content adds zero re-reads (acceptance 3)');
        $this->assertSame(0, DeclaredTwinAnalyzer::lexPasses() - $lexBefore,
            'the content-hash memo serves the re-run (acceptance 3)');
    }

    /**
     * output-S11 acceptance 1 (soundness arm): the pre-gate stems must
     * catch inflected spellings the literal phrase list would miss —
     * "keeps in sync", the space-dialect "byte identical" — and the
     * store's LF-normalised reconstruction of a CRLF file must not move
     * a single row versus the raw legacy bytes.
     */
    public function testInflectedPhrasesAndCrlfReconstructionKeepTheirClaims(): void
    {
        file_put_contents($this->tmp . '/lambda.php', "<?php\n/**\n * Keeps in sync with beta.php\n */\nfunction report_lambda(): int\n{\n    return 1;\n}\n");
        file_put_contents($this->tmp . '/mu.php', "<?php\n/**\n * byte identical to beta.php\n */\nfunction report_mu(): int\n{\n    return 2;\n}\n");
        file_put_contents($this->tmp . '/nu.php', "<?php\r\n//\r\n// Mirror of beta.php - CRLF header.\r\n//\r\nfunction report_nu(): int\r\n{\r\n    return 3;\r\n}\r\n");

        $index = new BlockIndex();
        foreach ([['lambda.php', 'report_lambda'], ['mu.php', 'report_mu'], ['nu.php', 'report_nu']] as [$f, $n]) {
            $index->add($this->block($f, $n, self::FAR));
        }
        $index->add($this->block('beta.php', 'report_beta', self::NEAR_B));

        $rowsLegacy = (new DeclaredTwinAnalyzer($index))->analyze([]);
        $store = new SourceTextStore([$this->tmp]);
        $rowsStore = (new DeclaredTwinAnalyzer($index, store: $store))->analyze([]);

        $this->assertCount(3, $rowsLegacy, 'inflected and dialect claim words must still be harvested');
        $keywords = array_column($rowsLegacy, 'keyword');
        $this->assertContains('keeps in sync with', $keywords);
        $this->assertContains('byte identical to', $keywords);
        $this->assertContains('mirror', $keywords);
        foreach ($rowsLegacy as $row) {
            $this->assertSame('beta.php', $row['reference']);
            $this->assertStringEndsWith('/beta.php', (string) $row['target_file'],
                'the reconstructed read must still resolve the target');
        }
        $this->assertSame($rowsLegacy, $rowsStore,
            'the store LF reconstruction must not move a single row (acceptance 1)');
    }

    /**
     * output-S11 acceptance 2 (grep-gone): the analyze/harvest legs
     * reach file bytes only through the store seam — the single direct
     * read that survives is sourceText()'s documented legacy fallback.
     */
    public function testReadFlowIsStoreRoutedInAnalyzeAndHarvestLegs(): void
    {
        $file = (string) (new \ReflectionClass(DeclaredTwinAnalyzer::class))->getFileName();
        $lines = (array) file($file);

        foreach (['analyze', 'harvestClaims', 'commentTokens'] as $method) {
            $m = new \ReflectionMethod(DeclaredTwinAnalyzer::class, $method);
            $body = implode('', array_slice(
                $lines,
                $m->getStartLine() - 1,
                $m->getEndLine() - $m->getStartLine() + 1,
            ));
            $this->assertStringNotContainsString('file_get_contents', $body,
                "the $method leg must read only through the store seam (sourceText), never bare (output-S11)");
        }

        $this->assertSame(1, substr_count(implode('', $lines), 'file_get_contents'),
            'exactly one direct-read site remains: the documented legacy fallback (output-S11)');
    }

    /**
     * output-S11 fix M1 (mutation pin): the pre-gate must ride the SAME
     * PCRE2 /iu folding engine as CLAIM_PATTERN. stripos is byte-wise and
     * does not fold U+212A KELVIN to 'k', so a Kelvin-spelled "keeps in
     * sync" claim passed the claim regex but tripped the old gate and was
     * silently dropped — a row the pre-gate parent bb2e54b minted. Reverting
     * the gate to a stripos loop reddens exactly this test.
     */
    public function testKelvinFoldedClaimKeepsItsRowOnBothReadPaths(): void
    {
        file_put_contents($this->tmp . '/xi.php', "<?php\n/**\n * \u{212A}eeps in sync with beta.php\n */\nfunction report_xi(): int\n{\n    return 7;\n}\n");

        $index = new BlockIndex();
        $index->add($this->block('xi.php', 'report_xi', self::FAR));
        $index->add($this->block('beta.php', 'report_beta', self::NEAR_B));

        $rowsLegacy = (new DeclaredTwinAnalyzer($index))->analyze([]);
        $store = new SourceTextStore([$this->tmp]);
        $rowsStore = (new DeclaredTwinAnalyzer($index, store: $store))->analyze([]);

        $this->assertSame($rowsLegacy, $rowsStore,
            'the store path must mint the identical Kelvin-folded row');
        $this->assertCount(1, $rowsLegacy,
            'the Kelvin claim must survive the vocabulary pre-gate (output-S11 M1)');

        $row = $this->rowFor($rowsLegacy, 'xi.php');
        $this->assertNotNull($row);
        $this->assertSame('claim', $row['kind']);
        $this->assertSame("\u{212A}eeps in sync with", $row['keyword'],
            'the harvested phrase keeps its unfolded Kelvin head byte');
        $this->assertSame('beta.php', $row['reference']);
        $this->assertSame(3, $row['line']);
        $this->assertStringEndsWith('/beta.php', (string) $row['target_file']);
        $this->assertSame('drifted', $row['verdict']);
    }

    /**
     * output-S11 fix M2 (mutation pin): the pre-gate runs on the WHOLE raw
     * file, so a lone non-UTF-8 byte before the first stem (classic latin-1
     * mojibake: 0xE9 inside a string literal) aborts the /iu scan with
     * PREG_BAD_UTF8_ERROR — preg_match returns false, and the bare `=== 1`
     * posture read that abort as "no vocabulary", silently dropping the
     * clean ASCII claim that follows: a row the un-gated parent minted on
     * both read paths (rows=1 legacy + rows=1 store pre-fix, rows=0 + rows=0
     * post-fold-fix, r2-probe-reproduced). The gate now FAILS OPEN on that
     * error; the claim regex still decides per comment token on clean byte
     * slices. Reverting the fail-open arm reddens exactly this test.
     */
    public function testMalformedUtf8BeforeCleanClaimKeepsItsRowOnBothReadPaths(): void
    {
        // "caf\xE9" is latin-1 é — invalid UTF-8 on line 2, BEFORE the first
        // harvest stem; the docblock claim on line 4 is plain valid ASCII.
        file_put_contents($this->tmp . '/mu.php', "<?php\n\$label = \"caf\xE9\";\n/**\n * Keeps in sync with beta.php\n */\nfunction report_mu(): int\n{\n    return 7;\n}\n");

        $index = new BlockIndex();
        $index->add($this->block('mu.php', 'report_mu', self::FAR));
        $index->add($this->block('beta.php', 'report_beta', self::NEAR_B));

        $rowsLegacy = (new DeclaredTwinAnalyzer($index))->analyze([]);
        $store = new SourceTextStore([$this->tmp]);
        $rowsStore = (new DeclaredTwinAnalyzer($index, store: $store))->analyze([]);

        $this->assertSame($rowsLegacy, $rowsStore,
            'the store path must mint the identical row on a malformed-UTF-8 file');
        $this->assertCount(1, $rowsLegacy,
            'a gate abort on the invalid head byte must not drop the clean claim (output-S11 M2)');

        $row = $this->rowFor($rowsLegacy, 'mu.php');
        $this->assertNotNull($row);
        $this->assertSame('claim', $row['kind']);
        $this->assertSame('keeps in sync with', $row['keyword']);
        $this->assertSame('beta.php', $row['reference']);
        $this->assertSame(4, $row['line']);
        $this->assertStringEndsWith('/beta.php', (string) $row['target_file']);
        $this->assertSame('drifted', $row['verdict']);
    }

    /**
     * output-033 (O-29): the store-less direct read is memoized per file.
     * Two claims in one source mint exactly ONE read; the second run
     * warms the stamp memo (the content-hash check still demands the
     * bytes once); a third run over unchanged bytes adds zero reads and
     * zero lexes with byte-identical rows; and a vanished source is
     * caught by the stat gate BEFORE any read attempt — the memo never
     * resurfaces claims for a file that is gone, and the surviving
     * claimant's rows ride the memo untouched.
     */
    public function testStoreLessClaimSourcesReplayFromTheStampMemo(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup-decltwin-stampmemo-' . uniqid();
        mkdir($dir, 0o775, true);
        try {
            $body = static fn (string $claims, string $name): string =>
                "<?php\n/**\n * $claims\n */\nfunction $name(array \$rows): float\n{\n    \$sum = 0.0;\n    foreach (\$rows as \$row) {\n        \$sum += \$row['amount'] * \$row['rate'];\n    }\n    return round(\$sum, 2);\n}\n";

            // two.php carries TWO claims in one docblock (lines 3 and 4);
            // beta.php claims back at it — both sources are claim-bearing.
            file_put_contents($dir . '/two.php', $body("Mirror of beta.php - first claim.\n * Twin of beta.php - second claim.", 'report_two'));
            file_put_contents($dir . '/beta.php', $body('Mirror of two.php - the twin answers back.', 'report_beta'));

            $index = new BlockIndex();
            foreach ([['two.php', 'report_two', self::NEAR_A], ['beta.php', 'report_beta', self::NEAR_B]] as [$f, $n, $g]) {
                $b = new Block(
                    file: $dir . '/' . $f,
                    range: new LineRange(1, 8),
                    kind: 'function',
                    namespace: null,
                    class: null,
                    name: $n,
                    ast: new Nop(),
                );
                $b->id = $f . '.b1';
                $b->ngramBag = array_fill_keys($g, 1);
                $index->add($b);
            }

            $reads0 = DeclaredTwinAnalyzer::directReads();
            $lex0   = DeclaredTwinAnalyzer::lexPasses();

            $rows1 = (new DeclaredTwinAnalyzer($index))->analyze([]);
            $this->assertCount(3, $rows1, 'both claims in two.php plus beta.php\'s claim back');
            $twoRows = array_values(array_filter(
                $rows1,
                static fn (array $r): bool => basename((string) $r['file']) === 'two.php',
            ));
            $this->assertCount(2, $twoRows);
            $this->assertSame([3, 4], array_column($twoRows, 'line'));

            $reads1 = DeclaredTwinAnalyzer::directReads();
            $this->assertSame(2, $reads1 - $reads0,
                'run 1: one direct read per claim SOURCE — two claims in one file mint one read (acceptance)');
            $this->assertSame(2, DeclaredTwinAnalyzer::lexPasses() - $lex0,
                'run 1 lexes each claim source once');

            $rows2 = (new DeclaredTwinAnalyzer($index))->analyze([]);
            $reads2 = DeclaredTwinAnalyzer::directReads();
            $this->assertSame($rows1, $rows2, 'identical rows through the hash memo');
            $this->assertSame(2, $reads2 - $reads1,
                'run 2 warms the stamp memo: the hash check needs the bytes once more, then the stamp rides along');
            $this->assertSame(0, DeclaredTwinAnalyzer::lexPasses() - $lex0 - 2,
                'run 2 re-lexes nothing (content-hash memo)');

            $rows3 = (new DeclaredTwinAnalyzer($index))->analyze([]);
            $this->assertSame($rows1, $rows3, 'identical rows through the stamp memo — output unchanged');
            $this->assertSame(0, DeclaredTwinAnalyzer::directReads() - $reads2,
                'run 3 over unchanged bytes: zero reads, one stat per source (output-033)');
            $this->assertSame(0, DeclaredTwinAnalyzer::lexPasses() - $lex0 - 2,
                'run 3 re-lexes nothing either');

            @unlink($dir . '/two.php');
            clearstatcache();
            $rows4 = (new DeclaredTwinAnalyzer($index))->analyze([]);
            $this->assertSame(0, DeclaredTwinAnalyzer::directReads() - $reads2,
                'the vanished source is caught by the stat gate BEFORE any read attempt — the memo never serves it');
            $this->assertCount(1, $rows4, 'two.php\'s claims are gone with its bytes; beta.php answers from the memo');
            $this->assertSame('beta.php', basename((string) $rows4[0]['file']));
        } finally {
            @unlink($dir . '/two.php');
            @unlink($dir . '/beta.php');
            @rmdir($dir);
        }
    }
}
